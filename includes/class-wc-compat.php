<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * WooCommerce compatibility layer.
 *
 *   1. Strip <transleti-gettext> wrappers from strings WC persists or serializes
 *      (order notes, item meta, method titles).
 *   2. Translate Store API REST responses (cart/checkout block UI reads
 *      product names, prices, error messages from JSON, not HTML — the
 *      HTML output buffer cannot reach those values).
 *   3. Force known-good translations for the 4 WC system page slugs
 *      (cart/checkout/my-account/shop) which the machine translator either
 *      truncates or returns identically.
 *   4. Save the customer's language on the order at checkout, then switch
 *      locale before each transactional email is dispatched so customers
 *      receive notifications in the language they bought in.
 */
class Transleti_WC_Compat {

    private array $settings;
    private bool $email_locale_switched = false;
    private ?array $lang_currency_map = null;

    /**
     * Forced translated slugs for the four WC system pages.
     * Keyed by the canonical English slug, then by ISO 639-1 code.
     * Entries here override anything LibreTranslate produces — these are
     * the slugs every Spanish/French/etc. WC store actually uses on the web.
     */
    private const WC_SLUG_MAP = [
        'cart' => [
            'es' => 'carrito',
            'pt' => 'carrinho',
            'fr' => 'panier',
            'de' => 'warenkorb',
            'it' => 'carrello',
            'nl' => 'winkelmandje',
            'pl' => 'koszyk',
            'ro' => 'cos',
            'fi' => 'ostoskori',
        ],
        'checkout' => [
            'es' => 'finalizar-compra',
            'pt' => 'finalizar-compra',
            'fr' => 'commande',
            'de' => 'kasse',
            'it' => 'pagamento',
            'nl' => 'afrekenen',
            'pl' => 'zamowienie',
            'ro' => 'finalizare-comanda',
            'fi' => 'kassa',
        ],
        'my-account' => [
            'es' => 'mi-cuenta',
            'pt' => 'minha-conta',
            'fr' => 'mon-compte',
            'de' => 'mein-konto',
            'it' => 'il-mio-account',
            'nl' => 'mijn-account',
            'pl' => 'moje-konto',
            'ro' => 'contul-meu',
            'fi' => 'tili',
        ],
        'shop' => [
            'es' => 'tienda',
            'pt' => 'loja',
            'fr' => 'boutique',
            'de' => 'shop',
            'it' => 'negozio',
            'nl' => 'winkel',
            'pl' => 'sklep',
            'ro' => 'magazin',
            'fi' => 'kauppa',
        ],
    ];

    /**
     * WC actions that fire to send transactional emails tied to an order.
     * Each receives the order ID as its single argument.
     */
    private const ORDER_EMAIL_ACTIONS = [
        'woocommerce_order_status_pending_to_processing_notification',
        'woocommerce_order_status_pending_to_completed_notification',
        'woocommerce_order_status_pending_to_on-hold_notification',
        'woocommerce_order_status_failed_to_processing_notification',
        'woocommerce_order_status_failed_to_completed_notification',
        'woocommerce_order_status_failed_to_on-hold_notification',
        'woocommerce_order_status_cancelled_to_processing_notification',
        'woocommerce_order_status_cancelled_to_completed_notification',
        'woocommerce_order_status_cancelled_to_on-hold_notification',
        'woocommerce_order_status_on-hold_to_processing_notification',
        'woocommerce_order_status_on-hold_to_cancelled_notification',
        'woocommerce_order_status_on-hold_to_failed_notification',
        'woocommerce_order_status_completed_notification',
        'woocommerce_order_fully_refunded_notification',
        'woocommerce_order_partially_refunded_notification',

        // WC Subscriptions order-based emails (renewal / switch). Pass order_id.
        'woocommerce_order_status_completed_renewal_notification',
        'woocommerce_order_status_failed_renewal_notification',
        'woocommerce_generated_manual_renewal_order_renewal_notification',
        'woocommerce_order_status_pending_to_processing_renewal_notification',
        'woocommerce_order_status_pending_to_completed_renewal_notification',
        'woocommerce_order_status_failed_to_processing_renewal_notification',
        'woocommerce_order_status_failed_to_completed_renewal_notification',
        'woocommerce_order_status_cancelled_to_processing_renewal_notification',
        'woocommerce_order_status_cancelled_to_completed_renewal_notification',
        'woocommerce_subscriptions_switch_completed_switch_notification',
    ];

    /**
     * WC Subscriptions scheduled customer notifications. Each passes a
     * subscription_id, not an order_id, so they need their own resolver.
     */
    private const SUBSCRIPTION_NOTIFICATION_ACTIONS = [
        'woocommerce_scheduled_subscription_customer_notification_renewal',
        'woocommerce_scheduled_subscription_customer_notification_trial_expiration',
        'woocommerce_scheduled_subscription_customer_notification_expiration',
    ];

    public function __construct( array $settings ) {
        $this->settings = $settings;
    }

    public function register_hooks(): void {
        if ( ! class_exists( 'WooCommerce' ) ) {
            return;
        }

        $gettext = Transleti_Core::get_instance()->get_component( 'gettext_manager' );
        if ( $gettext ) {
            // Order notes — saved to DB before render, strip wrappers before persistence.
            add_filter( 'woocommerce_get_order_note',      [ $gettext, 'filter_strip_wc_order_note' ], 10, 1 );
            add_filter( 'woocommerce_new_order_note_data', [ $gettext, 'filter_strip_wc_order_note' ], 10, 1 );

            // Order item meta — serialized on save, used in emails / PDFs.
            add_filter( 'woocommerce_order_item_display_meta_key',  [ $gettext, 'filter_strip_wc_string' ], 10, 1 );
            add_filter( 'woocommerce_order_item_get_method_title',  [ $gettext, 'filter_strip_wc_string' ], 10, 1 );
        }

        // Store API REST responses — translate user-facing strings before
        // they reach the React-rendered cart / checkout UI.
        add_filter( 'rest_post_dispatch', [ $this, 'translate_rest_response' ], 10, 3 );

        // WC Blocks pre-renders the cart server-side and embeds the JSON in
        // the page HTML via Hydration::get_response_from_controller(), which
        // calls the route handler directly and bypasses rest_post_dispatch.
        // This filter is WC's own equivalent of rest_request_after_callbacks
        // for hydrated responses — without it, the checkout's order summary
        // (product name, short description, etc.) stays in source language
        // even though follow-up REST calls translate correctly.
        add_filter( 'woocommerce_hydration_request_after_callbacks', [ $this, 'translate_rest_response' ], 10, 3 );

        // Defensive fix for WC Blocks product description truncation: the
        // Summary component (cart.js / checkout.js) compares
        // `wordCountType === 'words'` in the browser to decide word- vs
        // character-based truncation. The string comes from
        // _x('words', 'Word count type. Do not translate!', ...).
        // Several locales (e.g. pt_BR → 'palavras') mistranslate it despite
        // the "Do not translate!" hint; any non-literal value falls into
        // the character branch and clips short_description to ~15 chars
        // (e.g. "Esta licença de a…").
        //
        // WC Blocks reads this value two ways, so both must be guarded:
        //   1. Server-side via _x() in AbstractBlock::get_settings_data()
        //      → 'woocommerce' domain. Caught by gettext_with_context.
        //   2. Client-side via @wordpress/i18n in scripts that ship their
        //      own translation .json under wp-content/languages/
        //      → 'default' / 'woocommerce' domains. Caught by stripping
        //      the entry from the JSON before wp.i18n.setLocaleData().
        add_filter( 'gettext_with_context', [ $this, 'force_valid_word_count_type_gettext' ], 999, 4 );
        add_filter( 'load_script_translations', [ $this, 'force_valid_word_count_type_json' ], 10, 4 );

        // Save the visitor's current language onto the order so transactional
        // emails (sent later, possibly from cron) can switch locale to it.
        add_action( 'woocommerce_checkout_create_order',                              [ $this, 'save_order_language' ], 10, 2 );
        add_action( 'woocommerce_store_api_checkout_update_order_from_request',       [ $this, 'save_order_language_blocks' ], 10, 2 );

        // Disable WC's default site-locale switch on emails — we'll switch to
        // the *order* locale instead, which can differ from the site's.
        add_filter( 'woocommerce_email_setup_locale', '__return_false' );

        foreach ( self::ORDER_EMAIL_ACTIONS as $action ) {
            add_action( $action, [ $this, 'switch_to_order_locale' ], 1, 1 );
            add_action( $action, [ $this, 'restore_email_locale' ], 999, 1 );
        }

        // WC Subscriptions scheduled notifications run from Action Scheduler
        // without a frontend session — resolve locale via the subscription's
        // customer user_meta.
        foreach ( self::SUBSCRIPTION_NOTIFICATION_ACTIONS as $action ) {
            add_action( $action, [ $this, 'switch_to_subscription_locale' ], 1, 1 );
            add_action( $action, [ $this, 'restore_email_locale' ], 999, 1 );
        }

        // Customer note: passes an array { order_id, customer_note }.
        add_action( 'woocommerce_new_customer_note_notification', [ $this, 'switch_to_customer_note_locale' ], 1, 1 );
        add_action( 'woocommerce_new_customer_note_notification', [ $this, 'restore_email_locale' ], 999, 1 );

        // New customer account email — passes user_id (and optionally a generated
        // password). Uses the visitor's current $transleti_current_language if set, falling back
        // to the user_meta we save below.
        add_action( 'woocommerce_created_customer_notification', [ $this, 'switch_to_user_locale' ], 1, 1 );
        add_action( 'woocommerce_created_customer_notification', [ $this, 'restore_email_locale' ], 999, 1 );

        // Password reset email — happens with no active session, so we rely on
        // the user_meta saved during prior browsing.
        add_action( 'woocommerce_reset_password_notification', [ $this, 'switch_to_username_locale' ], 1, 1 );
        add_action( 'woocommerce_reset_password_notification', [ $this, 'restore_email_locale' ], 999, 1 );

        // Persist the visitor's language on their user record so email-only
        // flows (password reset, admin-triggered notifications) can resolve it.
        add_action( 'user_register',                [ $this, 'save_user_language_on_register' ], 10, 1 );
        add_action( 'wp',                           [ $this, 'save_user_language_for_logged_in' ], 10, 0 );
        add_action( 'wp_login',                     [ $this, 'save_user_language_on_login' ], 10, 2 );
        add_action( 'woocommerce_save_account_details', [ $this, 'save_user_language_on_account_save' ], 10, 1 );

        // Explicit email-language picker on the My Account > Account details
        // page. Lets the user override auto-detection so password resets,
        // subscription renewals and other off-session emails arrive in the
        // language they choose, not the language of their last browsing session.
        add_action( 'woocommerce_edit_account_form',    [ $this, 'render_email_language_field' ] );
        add_action( 'woocommerce_save_account_details', [ $this, 'save_email_language_field' ], 10, 1 );

        // WC Subscriptions builds trial strings as "a 7-day free trial".
        // The hyphen between number and unit degrades MT quality on many
        // language pairs, so we strip it here. The filter runs before any
        // string registration / gettext capture, so translations see
        // "a 7 day free trial" — readable English, clean for the translator.
        add_filter( 'woocommerce_subscription_trial_periods', [ $this, 'strip_trial_period_hyphen' ], 10, 1 );

        // Theme-agnostic email translation: any wp_mail call gets passed
        // through translate_email_args, which resolves the recipient's saved
        // language and runs the subject + body through the dictionary. This is
        // what makes contact-form / theme / non-WC plugin emails come out in
        // the customer's language without per-plugin integration.
        add_filter( 'wp_mail', [ $this, 'translate_email_args' ], 5 );

        // One-shot migration: apply the forced WC slug map to existing
        // pages once per plugin upgrade. Runs in admin only so frontend
        // requests pay nothing.
        add_action( 'admin_init', [ $this, 'maybe_apply_wc_slug_map' ] );

        // Preserve the language prefix on login/register/logout redirects. The
        // URL converter strips /{lang}/ from REQUEST_URI so WP routing works,
        // which in turn leaks into _wp_http_referer. Without this filter users
        // sign in on /es/my-account/ and bounce to /my-account/ (English).
        $core = Transleti_Core::get_instance();
        add_filter( 'woocommerce_login_redirect',                 [ $core, 'add_lang_prefix_to_url' ], 10, 1 );
        add_filter( 'woocommerce_registration_redirect',          [ $core, 'add_lang_prefix_to_url' ], 10, 1 );
        add_filter( 'woocommerce_logout_default_redirect_url',    [ $core, 'add_lang_prefix_to_url' ], 10, 1 );

        // Restore the language prefix on REQUEST_URI right before WC's password
        // reset link handler reads it (template_redirect priority 10). Without
        // this, the wp-resetpass-* cookie gets scoped to /my-account/lost-password/
        // while the redirect target is /{lang}/my-account/lost-password/ — the
        // browser drops the cookie, the reset form never appears, and the user
        // is bounced back to the "request password" form in an infinite loop.
        add_action( 'template_redirect', [ $this, 'fix_password_reset_cookie_path' ], 9 );

        // Auto-switch currency to match the active language using WCMC's
        // configured language→currency mappings.
        if ( get_option( 'wcmc_currency_options' ) ) {
            // Sync WCMC's cookie when the language changes — needed so the
            // currency selector menu (which reads Customer::get_currency()
            // directly, not the woocommerce_currency filter) shows the
            // correct active currency.
            add_action( 'init', [ $this, 'sync_currency_with_language' ], 1 );
            // Filter is a safety net for any code path that asks WC for the
            // currency before our cookie sync runs.
            add_filter( 'woocommerce_currency', [ $this, 'force_currency_for_language' ], 100, 1 );
        }
    }

    /**
     * Restore the language prefix on $_SERVER['REQUEST_URI'] for the WC password
     * reset link handler. Matches WC's own preconditions (is_account_page + key +
     * id/login) so we only touch REQUEST_URI when WC is about to read it for the
     * cookie path. WC exits after its redirect, so the modified REQUEST_URI never
     * leaks downstream in the success path; if WC's edge-case "different user
     * account" branch returns without exiting, REQUEST_URI is left restored —
     * harmless, since the page is about to render the my-account shortcode which
     * doesn't depend on the stripped form.
     */
    public function fix_password_reset_cookie_path(): void {
        if ( ! function_exists( 'is_account_page' ) || ! is_account_page() ) {
            return;
        }
        // Read-only isset() checks for WC's own GET parameters; nonce
        // verification is WC's responsibility on its handler. We never mutate
        // these values, only mirror them onto REQUEST_URI.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ( ! isset( $_GET['key'] ) || ( ! isset( $_GET['id'] ) && ! isset( $_GET['login'] ) ) ) {
            return;
        }

        $url_converter = Transleti_Core::get_instance()->get_component( 'url_converter' );
        if ( ! $url_converter ) {
            return;
        }
        $original_path = $url_converter->get_original_path();
        if ( empty( $original_path ) ) {
            return;
        }

        $query = isset( $_SERVER['QUERY_STRING'] ) ? sanitize_text_field( wp_unslash( $_SERVER['QUERY_STRING'] ) ) : '';
        $_SERVER['REQUEST_URI'] = $original_path . ( $query !== '' ? '?' . $query : '' );
    }

    // ========================================================================
    // 1. WC system page slug enforcement
    // ========================================================================

    /**
     * Return the forced translated slug for a post in a given locale, or
     * null if this post isn't a WC system page (or no map entry exists).
     */
    public function get_forced_slug( int $post_id, string $lang_locale ): ?string {
        if ( ! function_exists( 'wc_get_page_id' ) ) {
            return null;
        }

        $page_map = [
            (int) wc_get_page_id( 'cart' )      => 'cart',
            (int) wc_get_page_id( 'checkout' )  => 'checkout',
            (int) wc_get_page_id( 'myaccount' ) => 'my-account',
            (int) wc_get_page_id( 'shop' )      => 'shop',
        ];
        unset( $page_map[0], $page_map[-1] );

        $key = $page_map[ $post_id ] ?? null;
        if ( $key === null ) {
            return null;
        }

        $languages = Transleti_Core::get_instance()->get_component( 'languages' );
        if ( ! $languages ) {
            return null;
        }
        $iso = $languages->get_iso_code( $lang_locale );

        return self::WC_SLUG_MAP[ $key ][ $iso ] ?? null;
    }

    /**
     * Force-write known-good translated slugs to the WC system pages,
     * overwriting whatever LibreTranslate previously produced. Runs once
     * per plugin version (option `transleti_wc_slug_map_v` carries the marker).
     */
    public function maybe_apply_wc_slug_map(): void {
        if ( ! function_exists( 'wc_get_page_id' ) ) {
            return;
        }
        // Bumped whenever WC_SLUG_MAP changes; older marker → re-apply.
        $current = '1';
        if ( get_option( 'transleti_wc_slug_map_v' ) === $current ) {
            return;
        }

        $seo = Transleti_Core::get_instance()->get_component( 'seo_pack' );
        if ( ! $seo ) {
            return;
        }

        $page_ids = array_filter( [
            (int) wc_get_page_id( 'cart' ),
            (int) wc_get_page_id( 'checkout' ),
            (int) wc_get_page_id( 'myaccount' ),
            (int) wc_get_page_id( 'shop' ),
        ], fn( $id ) => $id > 0 );

        $languages = Transleti_Core::get_instance()->get_component( 'languages' );
        if ( ! $languages ) {
            return;
        }

        $secondary = array_filter(
            $this->settings['translation_languages'] ?? [],
            fn( $lang ) => $lang !== ( $this->settings['default_language'] ?? '' )
        );

        foreach ( $page_ids as $page_id ) {
            foreach ( $secondary as $lang_locale ) {
                $forced = $this->get_forced_slug( $page_id, $lang_locale );
                if ( $forced === null ) {
                    continue;
                }
                $iso = $languages->get_iso_code( $lang_locale );
                $seo->save_translated_slug( $page_id, $iso, $forced );
            }
        }

        update_option( 'transleti_wc_slug_map_v', $current, false );
    }

    // ========================================================================
    // 2. Store API REST translation
    // ========================================================================

    /**
     * Translate user-facing strings in `/wc/store/v1/*` responses before they
     * reach the React-rendered cart / checkout UI. Uses the dictionary only
     * (no MT calls) — unknown strings stay in the source language and get
     * registered for the next batch translation pass.
     */
    public function translate_rest_response( $response, $server, $request ) {
        global $transleti_current_language;

        if ( ! $response instanceof WP_REST_Response ) {
            return $response;
        }

        $route = is_object( $request ) && method_exists( $request, 'get_route' ) ? (string) $request->get_route() : '';
        if ( strpos( $route, '/wc/store/v1/' ) !== 0 ) {
            return $response;
        }

        // WC Blocks (cart / checkout) calls /wp-json/wc/store/v1/* via
        // wpApiSettings.root, which has no language prefix even when the
        // visitor is on /pt-br/finalizar-compra/. strip_lang_prefix_from_request()
        // only fires when the REST URL itself carries the prefix, so on those
        // calls $transleti_current_language is empty and the response would go
        // back in source language. Resolve it from HTTP_REFERER, mirroring
        // start_ajax_output_buffer() in class-translation-render.php.
        if ( empty( $transleti_current_language ) ) {
            $referer = isset( $_SERVER['HTTP_REFERER'] )
                ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) )
                : '';
            if ( $referer !== '' && strpos( $referer, '/wp-admin/' ) === false ) {
                $url_converter = Transleti_Core::get_instance()->get_component( 'url_converter' );
                if ( $url_converter ) {
                    $lang = $url_converter->get_lang_from_url_string( $referer );
                    if ( ! empty( $lang ) ) {
                        $transleti_current_language = $lang;
                    }
                }
            }
        }

        if ( empty( $transleti_current_language ) || $transleti_current_language === ( $this->settings['default_language'] ?? '' ) ) {
            return $response;
        }

        $data = $response->get_data();
        if ( ! is_array( $data ) ) {
            return $response;
        }

        $core    = Transleti_Core::get_instance();
        $render  = $core->get_component( 'translation_render' );
        $gettext = $core->get_component( 'gettext_manager' );
        if ( ! $render ) {
            return $response;
        }

        // Pass 1 — collect candidate strings.
        $candidates = [];
        $this->walk_collect( $data, '', $candidates, $gettext );

        if ( ! empty( $candidates ) ) {
            $list       = array_keys( $candidates );
            $translated = $render->process_strings( $list, $transleti_current_language );

            $map = [];
            foreach ( $list as $i => $source ) {
                if ( ! empty( $translated[ $i ] ) && $translated[ $i ] !== $source ) {
                    $map[ $source ] = $translated[ $i ];
                }
            }

            // Pass 2 — apply translations + strip any wrapper residue.
            $this->walk_replace( $data, '', $map, $gettext );
        } else {
            // Even with nothing to translate, strip any wrapper residue that
            // leaked through from gettext filters. Wrappers in JSON would
            // render as raw "<transleti-gettext>" text in the React UI.
            $this->walk_replace( $data, '', [], $gettext );
        }

        $response->set_data( $data );
        return $response;
    }

    /**
     * Server-side guard: WC Blocks calls _x('words', 'Word count type. Do not
     * translate!', 'woocommerce') in AbstractBlock::get_settings_data() and
     * passes the result as 'wordCountType' to the JS Summary component.
     */
    public function force_valid_word_count_type_gettext( $translation, $text, $context, $domain ) {
        if ( 'Word count type. Do not translate!' !== $context ) {
            return $translation;
        }
        if ( 'words' !== $text ) {
            return $translation;
        }
        if ( ! in_array( $translation, [ 'words', 'characters_excluding_spaces', 'characters_including_spaces' ], true ) ) {
            return 'words';
        }
        return $translation;
    }

    /**
     * Client-side guard: some WC Blocks bundles read 'words' directly via
     * @wordpress/i18n _x() from a per-locale .json file. Strip the bad entry
     * so wp.i18n.setLocaleData() never receives it and JS falls back to the
     * source key 'words'.
     */
    public function force_valid_word_count_type_json( $translations, $file, $handle, $domain ) {
        if ( ! is_string( $translations ) || $translations === '' ) {
            return $translations;
        }
        // Quick pre-check on the raw JSON: \u0004 here is the literal six-char
        // escape sequence as stored on disk by WP's script-translation writer.
        if ( strpos( $translations, 'Word count type. Do not translate!\u0004words' ) === false ) {
            return $translations;
        }
        $data = json_decode( $translations, true );
        if ( ! is_array( $data ) || ! isset( $data['locale_data'] ) || ! is_array( $data['locale_data'] ) ) {
            return $translations;
        }
        // After json_decode the escape becomes an actual EOT byte (0x04).
        $key     = "Word count type. Do not translate!\x04words";
        $allowed = [ 'words', 'characters_excluding_spaces', 'characters_including_spaces' ];
        foreach ( $data['locale_data'] as $messages_domain => &$messages ) {
            if ( ! is_array( $messages ) || ! isset( $messages[ $key ] ) ) {
                continue;
            }
            $value = $messages[ $key ];
            $first = is_array( $value ) ? reset( $value ) : $value;
            if ( ! in_array( $first, $allowed, true ) ) {
                unset( $messages[ $key ] );
            }
        }
        unset( $messages );
        $encoded = wp_json_encode( $data );
        return ( false === $encoded ) ? $translations : $encoded;
    }

    /**
     * Keys whose values are machine identifiers (slugs, IDs, codes), URLs,
     * numeric strings, or user-supplied form data. Translating any of these
     * breaks WC functionality:
     *
     *   - `payment_requirements:["products"]` → `["productos"]` makes WC
     *     conclude no gateway can charge the cart, surfacing
     *     "There are no payment methods available" at checkout.
     *   - `type:"subscription"` → `"suscripción"` breaks downstream cart-item
     *     dispatch (WC compares against the slug, not the localized label).
     *   - Image `src` / `srcset` / `permalink` are URLs.
     *   - `currency_code`, `country`, `state`, `billing_period`, `sku` are
     *     codes/slugs.
     *   - Price fields and counts arrive as numeric strings.
     *
     * Anything under one of these keys (including nested arrays of strings,
     * e.g. `payment_requirements: [0 => "products"]`) is skipped entirely.
     */
    private const SKIP_KEYS = [
        // Machine identifiers
        'type', 'key', 'id', 'slug', 'sku', 'permalink',
        'src', 'srcset', 'thumbnail',
        'catalog_visibility', 'switch_type', 'synchronization',
        'payment_requirements', 'payment_methods',
        // Codes / locale machine values
        'currency_code', 'currency_symbol', 'currency_prefix', 'currency_suffix',
        'currency_decimal_separator', 'currency_thousand_separator',
        'currency_minor_unit',
        'country', 'state', 'postcode', 'phone',
        'billing_period', 'trial_period',
        // Numeric fields (often delivered as strings)
        'price', 'regular_price', 'sale_price', 'price_range',
        'line_subtotal', 'line_subtotal_tax', 'line_total', 'line_total_tax',
        'total_items', 'total_items_tax', 'total_fees', 'total_fees_tax',
        'total_discount', 'total_discount_tax', 'total_shipping',
        'total_shipping_tax', 'total_price', 'total_tax',
        'sign_up_fees', 'sign_up_fees_tax',
        'precision', 'multiple_of', 'minimum', 'maximum', 'quantity',
        'billing_interval', 'subscription_length', 'trial_length',
        'raw_prices', 'next_payment_date',
        // Customer form data
        'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city',
        'email',
    ];

    /**
     * Recursive collect — knows the parent key so we can skip arrays/strings
     * whose key is in SKIP_KEYS. For numerically-keyed entries (list items)
     * the parent_key is propagated, so a `payment_requirements: ["products"]`
     * list never has its strings translated.
     */
    private function walk_collect( $data, string $parent_key, array &$candidates, $gettext ): void {
        if ( $parent_key !== '' && in_array( $parent_key, self::SKIP_KEYS, true ) ) {
            return;
        }
        if ( is_array( $data ) ) {
            foreach ( $data as $k => $v ) {
                $next_key = is_int( $k ) ? $parent_key : (string) $k;
                $this->walk_collect( $v, $next_key, $candidates, $gettext );
            }
            return;
        }
        if ( ! is_string( $data ) || $data === '' ) {
            return;
        }
        if ( $gettext && strpos( $data, 'transleti-gettext' ) !== false ) {
            $data = $gettext->process_gettext_in_html( $data );
        }
        if ( ! $this->is_translatable_rest_value( $data ) ) {
            return;
        }
        if ( $this->is_html_fragment( $data ) ) {
            $text = trim( wp_strip_all_tags( $data ) );
            if ( $text !== '' && $this->is_translatable_rest_value( $text ) ) {
                $candidates[ $text ] = true;
            }
            return;
        }
        $candidates[ $data ] = true;
    }

    /**
     * Recursive replace — same key-skipping rules as walk_collect.
     */
    private function walk_replace( &$data, string $parent_key, array $map, $gettext ): void {
        if ( $parent_key !== '' && in_array( $parent_key, self::SKIP_KEYS, true ) ) {
            return;
        }
        if ( is_array( $data ) ) {
            foreach ( $data as $k => &$v ) {
                $next_key = is_int( $k ) ? $parent_key : (string) $k;
                $this->walk_replace( $v, $next_key, $map, $gettext );
            }
            unset( $v );
            return;
        }
        if ( ! is_string( $data ) || $data === '' ) {
            return;
        }
        if ( $gettext && strpos( $data, 'transleti-gettext' ) !== false ) {
            $data = $gettext->process_gettext_in_html( $data );
        }
        if ( empty( $map ) ) {
            return;
        }
        if ( isset( $map[ $data ] ) ) {
            $data = $map[ $data ];
            return;
        }
        if ( $this->is_html_fragment( $data ) ) {
            $text = trim( wp_strip_all_tags( $data ) );
            if ( $text !== '' && isset( $map[ $text ] ) ) {
                $data = str_replace( $text, $map[ $text ], $data );
            }
        }
    }

    /**
     * Reject values that are clearly not display text: URLs, IDs, hashes,
     * single tokens, JSON, and anything too long to be worth running
     * through the dictionary on a per-request basis.
     */
    private function is_translatable_rest_value( string $value ): bool {
        $len = strlen( $value );
        if ( $len < 2 || $len > 5000 ) {
            return false;
        }
        if ( ! preg_match( '/[a-zA-Z]/', $value ) ) {
            return false;
        }
        if ( filter_var( $value, FILTER_VALIDATE_URL ) ) {
            return false;
        }
        if ( filter_var( $value, FILTER_VALIDATE_EMAIL ) ) {
            return false;
        }
        // ID / hash heuristic: long alphanumeric run without any separator.
        if ( $len > 12 && ! preg_match( '/[\s\.,!?;:\(\)<>"\']/', $value ) ) {
            return false;
        }
        // URL slug.
        if ( preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)+$/', $value ) ) {
            return false;
        }
        // Currency / country / language code.
        if ( $len <= 3 && preg_match( '/^[A-Z]+$/', $value ) ) {
            return false;
        }
        return true;
    }

    private function is_html_fragment( string $value ): bool {
        return preg_match( '/<[a-z][a-z0-9]*(?:\s[^>]*)?>/i', $value ) === 1;
    }

    // ========================================================================
    // 3. Order language tracking
    // ========================================================================

    /**
     * Classic checkout: save the visitor's language on the order.
     */
    public function save_order_language( $order, $data ): void {
        global $transleti_current_language;
        if ( empty( $transleti_current_language ) ) {
            return;
        }
        if ( ! is_object( $order ) || ! method_exists( $order, 'update_meta_data' ) ) {
            return;
        }
        $order->update_meta_data( '_transleti_lang', $transleti_current_language );
    }

    /**
     * Blocks-based (Store API) checkout: same job, different hook signature.
     */
    public function save_order_language_blocks( $order, $request ): void {
        global $transleti_current_language;
        if ( empty( $transleti_current_language ) ) {
            // Try to recover language from the request's referer if the
            // global wasn't set (depends on hook ordering with url_converter).
            $referer = is_object( $request ) && method_exists( $request, 'get_header' )
                ? (string) $request->get_header( 'referer' )
                : '';
            if ( $referer === '' ) {
                return;
            }
            $url_converter = Transleti_Core::get_instance()->get_component( 'url_converter' );
            if ( ! $url_converter ) {
                return;
            }
            $lang = $url_converter->get_lang_from_url_string( $referer );
            if ( empty( $lang ) ) {
                return;
            }
            $transleti_current_language = $lang;
        }
        if ( ! is_object( $order ) || ! method_exists( $order, 'update_meta_data' ) ) {
            return;
        }
        $order->update_meta_data( '_transleti_lang', $transleti_current_language );
    }

    // ========================================================================
    // 4. Email locale switching
    // ========================================================================

    /**
     * Switch WP locale to the language the customer ordered in. Hooked at
     * priority 1 on every order email action so the switch is in place when
     * WC_Email::trigger() builds the email body at priority 10.
     */
    public function switch_to_order_locale( $order_id ): void {
        $order_id = (int) $order_id;
        if ( $order_id <= 0 ) {
            return;
        }
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }
        $this->switch_locale_for_order( $order );
    }

    public function switch_to_customer_note_locale( $args ): void {
        $order_id = is_array( $args ) && isset( $args['order_id'] ) ? (int) $args['order_id'] : 0;
        if ( $order_id > 0 ) {
            $this->switch_to_order_locale( $order_id );
        }
    }

    private function switch_locale_for_order( \WC_Order $order ): void {
        $lang = (string) $order->get_meta( '_transleti_lang' );
        // Renewal orders created by Action Scheduler have no order meta — fall
        // back to the customer's saved language preference.
        if ( $lang === '' ) {
            $customer_id = (int) $order->get_customer_id();
            if ( $customer_id > 0 ) {
                $lang = $this->resolve_user_language( $customer_id );
            }
        }
        if ( $lang === '' || $lang === ( $this->settings['default_language'] ?? '' ) ) {
            return;
        }

        if ( switch_to_locale( $lang ) ) {
            $this->email_locale_switched = true;
            // Force WC to reload its textdomain in the new locale on the
            // next __() call (otherwise the previously-loaded MO sticks).
            unload_textdomain( 'woocommerce' );
            unload_textdomain( 'default' );
            // Tell the gettext_manager which language the email body should
            // resolve from in our dictionary, even when called from cron
            // where $transleti_current_language wasn't set by URL routing.
            global $transleti_current_language;
            $this->prev_language = $transleti_current_language;
            $transleti_current_language            = $lang;
        }
    }

    private ?string $prev_language = null;

    public function restore_email_locale( $arg = null ): void {
        if ( ! $this->email_locale_switched ) {
            return;
        }
        restore_previous_locale();
        unload_textdomain( 'woocommerce' );
        unload_textdomain( 'default' );
        global $transleti_current_language;
        $transleti_current_language                 = $this->prev_language;
        $this->prev_language      = null;
        $this->email_locale_switched  = false;
    }

    /**
     * Switch locale for WC Subscriptions scheduled customer notifications
     * (trial-expiration, upcoming-renewal, expiration). Action Scheduler runs
     * these from cron with no frontend session, so we resolve via the
     * subscription's customer user_meta preference.
     */
    public function switch_to_subscription_locale( $subscription_id ): void {
        $subscription_id = (int) $subscription_id;
        if ( $subscription_id <= 0 || ! function_exists( 'wcs_get_subscription' ) ) {
            return;
        }
        $subscription = wcs_get_subscription( $subscription_id );
        if ( ! $subscription ) {
            return;
        }
        $lang = $this->resolve_user_language( (int) $subscription->get_user_id() );
        if ( $lang === '' ) {
            return;
        }
        $this->switch_email_locale_to( $lang );
    }

    /**
     * Switch locale for user-targeted emails (new account, etc.) — uses the
     * recipient's saved language (user_meta `_transleti_lang`), falling back
     * to the visitor's current $transleti_current_language when registration just happened.
     */
    public function switch_to_user_locale( $user_id ): void {
        $lang = $this->resolve_user_language( (int) $user_id );
        if ( $lang === '' ) {
            return;
        }
        $this->switch_email_locale_to( $lang );
    }

    /**
     * Same flow as switch_to_user_locale but for the password-reset action,
     * which receives a username string instead of an ID.
     */
    public function switch_to_username_locale( $user_login ): void {
        $user = is_string( $user_login ) ? get_user_by( 'login', $user_login ) : null;
        if ( ! $user ) {
            return;
        }
        $lang = $this->resolve_user_language( (int) $user->ID );
        if ( $lang === '' ) {
            return;
        }
        $this->switch_email_locale_to( $lang );
    }

    private function switch_email_locale_to( string $lang ): void {
        if ( $lang === ( $this->settings['default_language'] ?? '' ) ) {
            return;
        }
        if ( switch_to_locale( $lang ) ) {
            $this->email_locale_switched = true;
            unload_textdomain( 'woocommerce' );
            unload_textdomain( 'default' );
            global $transleti_current_language;
            $this->prev_language = $transleti_current_language;
            $transleti_current_language            = $lang;
        }
    }

    /**
     * Look up a saved language for a user — first their explicit email-language
     * preference, then `_transleti_lang` meta, then the language of their most
     * recent order, finally the visitor's current $transleti_current_language.
     */
    private function resolve_user_language( int $user_id ): string {
        if ( $user_id <= 0 ) {
            return '';
        }
        $pref = (string) get_user_meta( $user_id, '_transleti_email_lang_preference', true );
        if ( $pref !== '' ) {
            return $pref;
        }
        $lang = (string) get_user_meta( $user_id, '_transleti_lang', true );
        if ( $lang !== '' ) {
            return $lang;
        }
        if ( function_exists( 'wc_get_orders' ) ) {
            $orders = wc_get_orders( [
                'customer_id' => $user_id,
                'limit'       => 1,
                'orderby'     => 'date',
                'order'       => 'DESC',
                'return'      => 'objects',
            ] );
            if ( ! empty( $orders ) && is_object( $orders[0] ) ) {
                $lang = (string) $orders[0]->get_meta( '_transleti_lang' );
                if ( $lang !== '' ) {
                    return $lang;
                }
            }
        }
        global $transleti_current_language;
        return (string) ( $transleti_current_language ?? '' );
    }

    // ========================================================================
    // 5. User language persistence (for off-session emails)
    // ========================================================================

    /**
     * On registration, capture the visitor's current language so we can use
     * it for all future emails to this user.
     */
    public function save_user_language_on_register( $user_id ): void {
        global $transleti_current_language;
        $user_id = (int) $user_id;
        if ( $user_id <= 0 || empty( $transleti_current_language ) ) {
            return;
        }
        update_user_meta( $user_id, '_transleti_lang', $transleti_current_language );
    }

    /**
     * On login, refresh the user's stored language (auto-detect may have
     * changed it across sessions / devices).
     */
    public function save_user_language_on_login( $user_login, $user = null ): void {
        global $transleti_current_language;
        if ( empty( $transleti_current_language ) ) {
            return;
        }
        if ( ! ( $user instanceof \WP_User ) ) {
            return;
        }
        $current = (string) get_user_meta( $user->ID, '_transleti_lang', true );
        if ( $current === $transleti_current_language ) {
            return;
        }
        update_user_meta( $user->ID, '_transleti_lang', $transleti_current_language );
    }

    /**
     * Update saved language on every authenticated frontend page load — only
     * writes to the DB when the language actually changed. Cheap when stable.
     */
    public function save_user_language_for_logged_in(): void {
        global $transleti_current_language;
        if ( empty( $transleti_current_language ) || is_admin() || ! is_user_logged_in() ) {
            return;
        }
        $user_id = get_current_user_id();
        if ( $user_id <= 0 ) {
            return;
        }
        $current = (string) get_user_meta( $user_id, '_transleti_lang', true );
        if ( $current === $transleti_current_language ) {
            return;
        }
        update_user_meta( $user_id, '_transleti_lang', $transleti_current_language );
    }

    public function save_user_language_on_account_save( $user_id ): void {
        $this->save_user_language_on_register( $user_id );
    }

    /**
     * Render the "Email language" dropdown on My Account > Account details.
     * Empty value means auto-detect (existing behaviour); any other value is
     * the user's explicit choice for emails we send them.
     */
    public function render_email_language_field(): void {
        $user_id = get_current_user_id();
        if ( $user_id <= 0 ) {
            return;
        }
        $languages_obj = Transleti_Core::get_instance()->get_component( 'languages' );
        $enabled       = $this->settings['translation_languages'] ?? [];
        if ( empty( $enabled ) || ! $languages_obj ) {
            return;
        }
        $current = (string) get_user_meta( $user_id, '_transleti_email_lang_preference', true );

        $options = [ '' => __( 'Auto-detect (match my browsing language)', 'transleti-translator' ) ];
        foreach ( $enabled as $locale ) {
            $data            = $languages_obj->get_language( $locale );
            $options[ $locale ] = $data ? $data['native_name'] : $locale;
        }

        $description = __( 'Choose the language for emails we send you (order confirmations, password resets, subscription renewals, etc.).', 'transleti-translator' );
        ?>
        <p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">
            <label for="transleti_email_language"><?php echo esc_html__( 'Email language', 'transleti-translator' ); ?></label>
            <span class="woocommerce-input-wrapper">
                <select name="transleti_email_language" id="transleti_email_language" class="select">
                    <?php foreach ( $options as $value => $label ) : ?>
                        <option value="<?php echo esc_attr( $value ); ?>" <?php selected( $current, $value ); ?>><?php echo esc_html( $label ); ?></option>
                    <?php endforeach; ?>
                </select>
            </span>
            <span class="description" style="display:block;margin-top:6px;font-size:.9em;opacity:.8;"><?php echo esc_html( $description ); ?></span>
        </p>
        <?php
    }

    /**
     * Save the user's explicit email-language preference. Empty string clears
     * it (auto-detect mode). Other values must be one of the configured
     * translation languages — anything else is dropped silently.
     */
    public function save_email_language_field( $user_id ): void {
        $user_id = (int) $user_id;
        // Nonce verification is handled by WC's save_account_details() before
        // this hook fires; this isset() is just gating early.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        if ( $user_id <= 0 || ! isset( $_POST['transleti_email_language'] ) ) {
            return;
        }
        // Nonce verification is handled by WC's save_account_details() before
        // this hook fires.
        $value   = sanitize_text_field( wp_unslash( $_POST['transleti_email_language'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $allowed = $this->settings['translation_languages'] ?? [];

        if ( $value === '' ) {
            delete_user_meta( $user_id, '_transleti_email_lang_preference' );
            return;
        }
        if ( in_array( $value, $allowed, true ) ) {
            update_user_meta( $user_id, '_transleti_email_lang_preference', $value );
        }
    }

    /**
     * Normalise WC Subscriptions trial period strings for MT. The defaults
     * ("a 7-day", "a 3-week", ...) carry both a hyphen and a leading article
     * that confuse the translator. Output becomes "7 day", "3 week", which
     * lets the surrounding sentence translate cleanly.
     *
     * @param array<string,string> $periods Locale-formatted period strings.
     * @return array<string,string>
     */
    public function strip_trial_period_hyphen( $periods ) {
        if ( ! is_array( $periods ) ) {
            return $periods;
        }
        foreach ( $periods as $key => $value ) {
            if ( ! is_string( $value ) ) {
                continue;
            }
            $value = str_replace( '-', ' ', $value );
            $value = preg_replace( '/^a\s+(\d)/', '$1', $value );
            $periods[ $key ] = $value;
        }
        return $periods;
    }

    // ========================================================================
    // 6. Theme-agnostic email translation (wp_mail filter)
    // ========================================================================

    /**
     * Translate email subject + body via the dictionary. Resolves recipient
     * language from user_meta or recent order; if the email is HTML, runs the
     * full body through translate_page (DOM-based extraction). Plain-text
     * bodies are translated line-by-line.
     */
    public function translate_email_args( $args ) {
        if ( ! is_array( $args ) ) {
            return $args;
        }

        $lang = $this->resolve_recipient_language( $args['to'] ?? '' );
        if ( $lang === '' || $lang === ( $this->settings['default_language'] ?? '' ) ) {
            return $args;
        }

        $render = Transleti_Core::get_instance()->get_component( 'translation_render' );
        if ( ! $render ) {
            return $args;
        }

        global $transleti_current_language;
        $prev_lang    = $transleti_current_language;
        $transleti_current_language = $lang;

        try {
            // Subject — single-string lookup.
            if ( ! empty( $args['subject'] ) && is_string( $args['subject'] ) ) {
                $out = $render->process_strings( [ $args['subject'] ], $lang );
                if ( ! empty( $out[0] ) && $out[0] !== $args['subject'] ) {
                    $args['subject'] = $out[0];
                }
            }

            // Body — HTML or plain text.
            if ( ! empty( $args['message'] ) && is_string( $args['message'] ) ) {
                if ( $this->is_html_email( $args, $args['message'] ) ) {
                    $translated = $render->translate_page( $args['message'] );
                    if ( ! empty( $translated ) ) {
                        $args['message'] = $translated;
                    }
                } else {
                    $args['message'] = $this->translate_plain_text( $args['message'], $lang, $render );
                }
            }
        } finally {
            $transleti_current_language = $prev_lang;
        }

        return $args;
    }

    /**
     * First recipient's saved language. `to` may be a string (single or
     * comma-separated) or an array. We stop at the first match.
     */
    private function resolve_recipient_language( $to ): string {
        $emails = [];
        if ( is_array( $to ) ) {
            $emails = array_filter( array_map( 'trim', $to ) );
        } elseif ( is_string( $to ) ) {
            $emails = array_filter( array_map( 'trim', explode( ',', $to ) ) );
        }
        if ( empty( $emails ) ) {
            return '';
        }

        $admin_email = strtolower( (string) get_option( 'admin_email' ) );

        $emails = array_slice( $emails, 0, 5 );
        foreach ( $emails as $email ) {
            $email = strtolower( $this->extract_email_address( $email ) );
            if ( $email === '' || ! is_email( $email ) ) {
                continue;
            }
            // Don't translate admin notifications — admin reads in site default.
            if ( $email === $admin_email ) {
                return '';
            }
            $user = get_user_by( 'email', $email );
            if ( $user ) {
                $pref = (string) get_user_meta( $user->ID, '_transleti_email_lang_preference', true );
                if ( $pref !== '' ) {
                    return $pref;
                }
                $lang = (string) get_user_meta( $user->ID, '_transleti_lang', true );
                if ( $lang !== '' ) {
                    return $lang;
                }
            }
            if ( function_exists( 'wc_get_orders' ) ) {
                $orders = wc_get_orders( [
                    'billing_email' => $email,
                    'limit'         => 1,
                    'orderby'       => 'date',
                    'order'         => 'DESC',
                    'return'        => 'objects',
                ] );
                if ( ! empty( $orders ) && is_object( $orders[0] ) ) {
                    $lang = (string) $orders[0]->get_meta( '_transleti_lang' );
                    if ( $lang !== '' ) {
                        return $lang;
                    }
                }
            }
        }

        // Last resort: use the visitor's current language. Useful when an
        // email is sent for a guest who's still on the site (e.g. contact
        // form confirmation back to the sender).
        global $transleti_current_language;
        return (string) ( $transleti_current_language ?? '' );
    }

    /**
     * Pull the bare email out of an "Name <addr@host>" header.
     */
    private function extract_email_address( string $raw ): string {
        if ( preg_match( '/<([^>]+)>/', $raw, $m ) ) {
            return trim( $m[1] );
        }
        return trim( $raw );
    }

    private function is_html_email( array $args, string $body ): bool {
        $headers = $args['headers'] ?? '';
        $h = is_array( $headers ) ? implode( "\n", $headers ) : (string) $headers;
        if ( stripos( $h, 'text/html' ) !== false ) {
            return true;
        }
        // Heuristic: presence of a real HTML tag (<p>, <div>, <a>, <table>...)
        return (bool) preg_match( '/<(?:html|body|p|div|a|table|h[1-6]|br|img|span)\b/i', $body );
    }

    /**
     * Plain-text translation: split by newlines, translate each non-empty
     * line via dictionary, reassemble. Cache-only; unknown lines stay in
     * source language and get registered for the next batch run.
     */
    private function translate_plain_text( string $text, string $lang, Transleti_Translation_Render $render ): string {
        $lines = preg_split( '/(\r\n|\r|\n)/', $text );
        if ( ! is_array( $lines ) || empty( $lines ) ) {
            return $text;
        }
        $candidates = [];
        foreach ( $lines as $line ) {
            $trim = trim( $line );
            if ( $trim !== '' && preg_match( '/[a-zA-Z]/', $trim ) ) {
                $candidates[ $trim ] = true;
            }
        }
        if ( empty( $candidates ) ) {
            return $text;
        }
        $list        = array_keys( $candidates );
        $translations = $render->process_strings( $list, $lang );
        $map          = [];
        foreach ( $list as $i => $orig ) {
            if ( ! empty( $translations[ $i ] ) && $translations[ $i ] !== $orig ) {
                $map[ $orig ] = $translations[ $i ];
            }
        }
        if ( empty( $map ) ) {
            return $text;
        }
        foreach ( $lines as &$line ) {
            $trim = trim( $line );
            if ( $trim !== '' && isset( $map[ $trim ] ) ) {
                $line = str_replace( $trim, $map[ $trim ], $line );
            }
        }
        unset( $line );
        return implode( "\n", $lines );
    }

    // ========================================================================
    // 7. Currency auto-switching for translation language
    // ========================================================================

    /**
     * Force WC currency to match the active translation language. Reads
     * mappings from WCMC's `currency_data → available_for_language` so the
     * site admin can manage the mapping in WCMC's settings UI.
     */
    public function force_currency_for_language( $currency ) {
        global $transleti_current_language;
        if ( empty( $transleti_current_language ) ) {
            return $currency;
        }
        $map = $this->get_lang_currency_map();
        if ( empty( $map ) ) {
            return $currency;
        }
        // TLT stores locales as `pt_BR`; WCMC stores `pt-br`.
        $code = strtolower( str_replace( '_', '-', (string) $transleti_current_language ) );
        return $map[ $code ] ?? $currency;
    }

    /**
     * On language change, write WCMC's `wcmc_currency` cookie so the
     * currency selector menu (and any WCMC widget that reads the cookie
     * directly) reflects the language-mapped currency. Manual ?currency=X
     * picks are honored — they update the lang tracker but skip the
     * currency overwrite, so subsequent same-language requests keep the
     * user's selection.
     */
    public function sync_currency_with_language(): void {
        global $transleti_current_language;
        if ( empty( $transleti_current_language ) ) {
            return;
        }
        if ( headers_sent() ) {
            return;
        }

        $code      = strtolower( str_replace( '_', '-', (string) $transleti_current_language ) );
        $prev_lang = isset( $_COOKIE['wcmc_lang'] )
            ? sanitize_text_field( wp_unslash( $_COOKIE['wcmc_lang'] ) )
            : '';
        $prev_curr = isset( $_COOKIE['wcmc_currency'] )
            ? sanitize_text_field( wp_unslash( $_COOKIE['wcmc_currency'] ) )
            : '';

        $map      = $this->get_lang_currency_map();
        $expected = $map[ $code ] ?? '';

        // Skip only if the lang cookie is up-to-date AND the currency cookie
        // already matches what this language should map to. Otherwise a
        // stale currency cookie (e.g. EUR set before this language got a
        // mapping) would persist forever.
        if ( $prev_lang === $code && $prev_curr === $expected ) {
            return;
        }

        $_COOKIE['wcmc_lang'] = $code;
        setcookie( 'wcmc_lang', $code, time() + 30 * DAY_IN_SECONDS, '/' );

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check on a public URL param.
        if ( isset( $_GET['currency'] ) ) {
            return;
        }

        if ( $expected !== '' ) {
            $_COOKIE['wcmc_currency'] = $expected;
            setcookie( 'wcmc_currency', $expected, time() + 30 * DAY_IN_SECONDS, '/' );
        } else {
            // No mapping for this language — drop any stale currency cookie
            // from a previous mapped language so WCMC falls back to its base.
            unset( $_COOKIE['wcmc_currency'] );
            setcookie( 'wcmc_currency', '', time() - 3600, '/' );
        }
    }

    private function get_lang_currency_map(): array {
        if ( $this->lang_currency_map !== null ) {
            return $this->lang_currency_map;
        }
        $opts = get_option( 'wcmc_currency_options' );
        $data = is_array( $opts ) && isset( $opts['currency_data'] ) ? $opts['currency_data'] : [];
        $map  = [];
        foreach ( (array) $data as $currency_code => $cfg ) {
            if ( ! is_array( $cfg ) || empty( $cfg['available_for_language'] ) ) {
                continue;
            }
            foreach ( (array) $cfg['available_for_language'] as $lang ) {
                $map[ strtolower( (string) $lang ) ] = (string) $currency_code;
            }
        }
        $this->lang_currency_map = $map;
        return $map;
    }
}
