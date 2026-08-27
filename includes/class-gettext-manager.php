<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Gettext interception — captures __(), _e(), _n() strings from themes/plugins.
 *
 * TranslatePress-style wrapper strategy (restored):
 *
 *   resolve() wraps every gettext output in <transleti-gettext data-tlt="..."> markers.
 *   After sprintf fills placeholders, the wrapper travels with the filled text
 *   into the page. The DOM output buffer then strips wrappers and replaces with
 *   the cached translation (see process_gettext_in_html + translation-render
 *   XPath exclusion of ancestor::transleti-gettext).
 *
 *   This makes WooCommerce my-account templates, notices, placeholders and
 *   every other __() / _e() string translatable the same way TranslatePress
 *   does — independent of whether LibreTranslate could translate the template.
 *
 * Safeguards against wrapper leakage:
 *   - Wrapping only happens when $GLOBALS['transleti_output_buffer_started'] === true
 *     so gettext calls in admin / AJAX / CLI / cron never produce wrappers.
 *   - Callstack blacklist (debug_backtrace): never wrap when called from
 *     wp_enqueue_script, esc_url, sanitize_title, wp_get_document_title, etc.
 *   - Filters on sanitize_title / esc_url / date_i18n strip any wrapper that
 *     slipped through before WordPress processes the value.
 *   - translation-render excludes attributes containing 'transleti-gettext'.
 */
class Transleti_Gettext_Manager {

    private array $settings;

    /**
     * Domains to exclude from interception.
     */
    private array $excluded_domains = [
        'default',
    ];

    /**
     * Cache of gettext translations for the current language.
     * Key: md5(original . '|' . domain), Value: translated string (or '' if
     * the row exists but is not yet translated).
     */
    private array $cache = [];

    /**
     * Set of originals already known in the DB (any status). Prevents
     * re-registering the same strings every request.
     */
    private array $known_keys = [];

    private bool $cache_loaded = false;

    /**
     * Per-request memoisation of resolve() output. gettext filters fire many
     * thousands of times on a WP page; most calls repeat the same text. Keyed
     * by md5(original|domain) => final wrapped string.
     */
    private array $resolved_cache = [];

    /**
     * Originals seen this request that have no translation yet.
     * Flushed to DB at shutdown so the batch translator can pick them up.
     */
    private array $pending_register = [];
    private bool $shutdown_registered = false;

    /**
     * Functions whose output must not contain wrapper markers. Wrapping inside
     * these would break URL escaping, slug sanitisation, script enqueueing,
     * document titles, etc. Matched against debug_backtrace() frames.
     */
    private array $blacklist_functions = [
        'wp_enqueue_script',
        'wp_enqueue_scripts',
        'wp_register_script',
        'wp_print_scripts',
        'wp_localize_script',
        'wp_enqueue_media',
        'wp_editor',
        'wp_print_media_templates',
        'get_bloginfo',
        'wp_get_document_title',
        'wp_title',
        'wp_trim_words',
        'sanitize_title',
        'sanitize_title_with_dashes',
        'esc_url',
        'esc_url_raw',
        'wc_get_permalink_structure',
    ];

    /** Per-request memo for is_staff_request(). */
    private ?bool $staff_request = null;

    /** Per-request memo for is_crawler_request(). */
    private ?bool $crawler_request = null;

    /** Keys seen on a public page this request, flushed at shutdown. */
    private array $pending_seen = [];

    public function __construct( array $settings ) {
        $this->settings = $settings;
    }

    /**
     * Whether this frontend request belongs to someone who can edit the site.
     *
     * Staff see interface that visitors never do: the admin bar, "Edit" links,
     * and the toolbars that SEO, cache and security plugins render only for
     * them — Rank Math alone contributes "Google PageSpeed Insights",
     * "Redirection Settings" and "Content AI Tools". Those __() calls happen on
     * the frontend, so is_admin() is false and they used to be filed as site
     * content and queued for translation into every language: invisible to
     * visitors, pure noise in the dictionary, and an inflated string count that
     * makes the progress bar look stalled.
     *
     * Only REGISTRATION is skipped, never serving — a logged-in editor must
     * still read the site in the language they picked. And nothing is lost:
     * the crawler fetches pages over plain HTTP with no session, so genuinely
     * public strings are still discovered.
     *
     * Guarded on init because capability checks need the resolved user.
     */
    private function is_staff_request(): bool {
        if ( $this->staff_request !== null ) {
            return $this->staff_request;
        }

        if ( ! did_action( 'init' ) || ! function_exists( 'current_user_can' ) ) {
            return false; // Too early to tell — don't memoise this answer.
        }

        $this->staff_request = current_user_can( 'edit_posts' );

        return $this->staff_request;
    }

    /**
     * Whether gettext interception is active for the current request.
     */
    private function is_active(): bool {
        if ( is_admin() ) {
            return false;
        }

        global $transleti_current_language;
        $default = $this->settings['default_language'] ?? 'en_US';

        return ! empty( $transleti_current_language ) && $transleti_current_language !== $default;
    }

    /**
     * Load cached translations for the current language.
     */
    private function load_cache(): void {
        if ( $this->cache_loaded ) {
            return;
        }
        $this->cache_loaded = true;

        global $transleti_current_language;
        if ( ! $transleti_current_language ) {
            return;
        }

        $core          = Transleti_Core::get_instance();
        $query         = $core->get_component( 'query' );
        $languages_obj = $core->get_component( 'languages' );

        if ( ! $query || ! $languages_obj ) {
            return;
        }

        $iso = $languages_obj->get_storage_key( $transleti_current_language );
        if ( ! $iso ) {
            return;
        }

        $translations = $query->get_all_gettext_translations( $iso );
        foreach ( $translations as $row ) {
            if ( ! empty( $row->translated ) ) {
                $key                 = md5( $row->original . '|' . ( $row->domain ?? '' ) );
                $this->cache[ $key ] = $row->translated;
            }
        }

        $known = $query->get_known_gettext_keys( $iso );
        if ( is_array( $known ) ) {
            $this->known_keys = $known;
        }
    }

    /**
     * Core resolver shared by every filter variant.
     */
    private function resolve( string $translation, string $original, string $domain ): string {
        if ( ! $this->is_active() ) {
            return $translation;
        }

        if ( in_array( $domain, $this->excluded_domains, true ) ) {
            return $translation;
        }

        // Another filter (e.g. a mu-plugin replacing the WooCommerce dashboard
        // string with a custom welcome) may have substituted $translation with
        // text already produced by an inner __() call — that text carries our
        // wrapper, whose payload is keyed on the *real* source string. If we
        // strip and re-wrap here we'd cache against the outer $original (the
        // WC text) and serve its translation instead. Preserve the inner
        // wrapper.
        if ( strpos( $translation, '<transleti-gettext' ) !== false ) {
            return $translation;
        }

        // Strip any wrapper remnants that snuck into $original / $translation
        // from a nested __() call — only the outermost layer should wrap.
        $original    = self::strip_gettext_tags( $original );
        $translation = self::strip_gettext_tags( $translation );

        $trimmed = trim( $original );
        if ( $trimmed === '' ) {
            return $translation;
        }

        // Very common symbols / separators — never translate.
        static $excluded_chars = [ '', ' ', '&hellip;', '&nbsp;', '&raquo;', '&laquo;', '·', '|', '/' ];
        if ( in_array( $trimmed, $excluded_chars, true ) ) {
            return $translation;
        }

        // Skip strings that are pure structure: only placeholders + whitespace +
        // separators, no translatable text. Example: "%1$s / %2$s" (WC subscription
        // price template). Translation would always equal the original — registering
        // it just produces dictionary noise and surfaces the raw template on the page
        // when sprintf is bypassed by some upstream caller.
        if ( self::is_pure_placeholder_string( $trimmed ) ) {
            return $translation;
        }

        $key = md5( $original . '|' . $domain );

        // Memoise per-request (gettext fires thousands of times, mostly repeats).
        if ( isset( $this->resolved_cache[ $key ] ) ) {
            return $this->resolved_cache[ $key ];
        }

        $this->load_cache();

        // Decide what the final visible text should be:
        //   cached machine translation > the .mo-file translation > original
        $final = $translation;
        if ( isset( $this->cache[ $key ] ) && $this->cache[ $key ] !== '' && $this->cache[ $key ] !== $original ) {
            $final = $this->cache[ $key ];
        }

        // Register unknown originals for batch translation — but never from a
        // staff request, whose page is full of admin-only interface strings.
        if ( ! isset( $this->known_keys[ $key ] ) && ! isset( $this->cache[ $key ] ) && ! $this->is_staff_request() ) {
            $this->register_if_unknown( $original, $domain );
        }

        // Record that this string really does appear on the public site. Only
        // counts during a crawl, which renders exactly what a visitor sees.
        $this->mark_seen_publicly( $key );

        // Wrap only when the page output buffer is active AND we're not inside
        // a blacklisted call frame. Otherwise return the plain final text.
        if ( empty( $GLOBALS['transleti_output_buffer_started'] ) || $this->is_in_blacklist_callstack() ) {
            $this->resolved_cache[ $key ] = $final;
            return $final;
        }

        $payload = base64_encode( wp_json_encode( [ 'o' => $original, 'd' => $domain ] ) );
        $wrapped = '<transleti-gettext data-tlt="' . $payload . '">' . $final . '</transleti-gettext>';

        $this->resolved_cache[ $key ] = $wrapped;
        return $wrapped;
    }

    /**
     * Inspect the current call stack; return true if any frame is in the
     * blacklist. Capped at 15 frames for performance.
     */
    private function is_in_blacklist_callstack(): bool {
        // Inspecting the call stack is the only reliable way to detect
        // gettext invocations from blacklisted contexts (payment gateways,
        // REST routes, etc.). This is feature logic, not debug output.
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
        $frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 15 );
        foreach ( $frames as $frame ) {
            $func  = $frame['function'] ?? '';
            $class = $frame['class'] ?? '';

            if ( $func !== '' && in_array( $func, $this->blacklist_functions, true ) ) {
                return true;
            }

            // WC Stripe process_payment does a wp_remote_post() with localised
            // parameters — wrappers would be sent to Stripe's API.
            if ( $func === 'process_payment' && $class === 'WC_Gateway_Stripe' ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Register a string for batch translation if not already known.
     */
    private function register_if_unknown( string $original, string $domain ): void {
        $key = md5( $original . '|' . $domain );
        if ( ! isset( $this->pending_register[ $key ] ) && ! isset( $this->known_keys[ $key ] ) ) {
            $this->pending_register[ $key ] = [
                'o' => $original,
                'd' => $domain,
            ];
            $this->ensure_shutdown_flush();
        }
    }

    /**
     * Hook: gettext filter.
     */
    public function process_gettext( string $translation, string $text, string $domain ): string {
        return $this->resolve( $translation, $text, $domain );
    }

    /**
     * Hook: gettext_with_context filter.
     */
    public function process_gettext_with_context( string $translation, string $text, string $context, string $domain ): string {
        return $this->resolve( $translation, $text, $domain );
    }

    /**
     * Hook: ngettext filter.
     */
    public function process_ngettext( string $translation, string $single, string $plural, int $number, string $domain ): string {
        $original = ( $number === 1 ) ? $single : $plural;
        return $this->resolve( $translation, $original, $domain );
    }

    /**
     * WooCommerce-only variant of process_gettext. Registered on wp_loaded @19
     * (earlier than the general filter) to catch WC ajax strings that render
     * before wp_head. Ignores any non-WC domains.
     */
    public function process_gettext_wc( string $translation, string $text, string $domain ): string {
        if ( $domain !== 'woocommerce' ) {
            return $translation;
        }
        return $this->resolve( $translation, $text, $domain );
    }

    public function process_gettext_with_context_wc( string $translation, string $text, string $context, string $domain ): string {
        if ( $domain !== 'woocommerce' ) {
            return $translation;
        }
        return $this->resolve( $translation, $text, $domain );
    }

    public function process_ngettext_wc( string $translation, string $single, string $plural, int $number, string $domain ): string {
        if ( $domain !== 'woocommerce' ) {
            return $translation;
        }
        $original = ( $number === 1 ) ? $single : $plural;
        return $this->resolve( $translation, $original, $domain );
    }

    /**
     * Whether this request is the plugin's own crawler fetching a public page.
     *
     * The crawler asks for pages over plain HTTP with no cookies, so what it
     * renders is exactly what an anonymous visitor sees. That makes it the one
     * reliable witness to whether a string belongs to the public site: text
     * that only ever appears for a logged-in editor — the toolbars that SEO,
     * cache and security plugins add — is never emitted during a crawl.
     *
     * Recognised by the user agent the crawler sets on its own requests.
     */
    private function is_crawler_request(): bool {
        if ( $this->crawler_request !== null ) {
            return $this->crawler_request;
        }

        $agent = isset( $_SERVER['HTTP_USER_AGENT'] )
            ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) )
            : '';

        $this->crawler_request = ( $agent !== '' && (
            strpos( $agent, 'Transleti-Batch/' ) !== false
            || strpos( $agent, 'TRP-Crawler/' ) !== false
        ) );

        return $this->crawler_request;
    }

    /**
     * Note that a string was rendered on a public page, for later cleanup of
     * the interface text that never is. Batched: gettext fires thousands of
     * times per page, so the keys are collected here and written in one
     * statement at shutdown.
     */
    private function mark_seen_publicly( string $key ): void {
        if ( isset( $this->pending_seen[ $key ] ) || ! $this->is_crawler_request() ) {
            return;
        }
        $this->pending_seen[ $key ] = true;
        $this->ensure_shutdown_flush();
    }

    /**
     * Register a shutdown hook once per request to flush pending gettext originals.
     */
    private function ensure_shutdown_flush(): void {
        if ( $this->shutdown_registered ) {
            return;
        }
        $this->shutdown_registered = true;
        add_action( 'shutdown', [ $this, 'flush_pending_originals' ] );
        add_action( 'shutdown', [ $this, 'flush_seen_publicly' ] );
    }

    /**
     * Write the "seen on a public page" stamps collected during this request.
     *
     * One UPDATE per language table, never one per string. Only stamps rows
     * whose mark is already older than a day, so a busy crawl does not rewrite
     * the same rows over and over.
     */
    public function flush_seen_publicly(): void {
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        if ( empty( $this->pending_seen ) ) {
            return;
        }

        global $wpdb;
        $core          = Transleti_Core::get_instance();
        $languages_obj = $core ? $core->get_component( 'languages' ) : null;
        if ( ! $languages_obj ) {
            return;
        }

        global $transleti_current_language;
        $storage = $transleti_current_language ? $languages_obj->get_storage_key( $transleti_current_language ) : '';
        if ( ! $storage ) {
            return;
        }

        $table = $wpdb->prefix . 'transleti_gettext_' . $storage;
        $keys  = array_keys( $this->pending_seen );
        $this->pending_seen = [];

        // Keys are md5 hashes of original|domain, but the table stores the text,
        // so match on the same expression the cache is keyed by.
        $now         = time();
        $cutoff      = $now - DAY_IN_SECONDS;
        $placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
        $params      = array_merge( [ $now ], $keys, [ $cutoff ] );

        $wpdb->query( $wpdb->prepare(
            "UPDATE `{$table}` SET last_public = %d
             WHERE MD5(CONCAT(original, '|', domain)) IN ({$placeholders})
             AND last_public < %d",
            ...$params
        ) );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
    }

    /**
     * Persist unknown gettext originals so the batch translator sees them.
     */
    public function flush_pending_originals(): void {
        if ( empty( $this->pending_register ) ) {
            return;
        }

        $core          = Transleti_Core::get_instance();
        $query         = $core->get_component( 'query' );
        $languages_obj = $core->get_component( 'languages' );

        if ( ! $query || ! $languages_obj ) {
            return;
        }

        $default = $this->settings['default_language'] ?? 'en_US';
        $target_langs = array_filter(
            $this->settings['translation_languages'] ?? [],
            fn( $lang ) => $lang !== $default
        );

        foreach ( $target_langs as $lang ) {
            $iso = $languages_obj->get_storage_key( $lang );
            if ( ! $iso ) {
                continue;
            }
            Transleti_Activator::create_gettext_table( $iso );
            foreach ( $this->pending_register as $item ) {
                $query->save_gettext_translation(
                    $item['o'],
                    '',
                    $item['d'] ?? '',
                    Transleti_Query::NOT_TRANSLATED,
                    $iso
                );
            }
        }

        $this->pending_register = [];
    }

    /**
     * Resolve every <transleti-gettext> wrapper in an HTML blob, replacing each with
     * its translated (or original) inner text stripped of the wrapper.
     *
     * Called from translation-render BEFORE DOM parse (so that wrappers which
     * escaped the XPath pipeline don't leak into the final HTML) and AFTER
     * DOM processing (to clean up any residue).
     */
    public function process_gettext_in_html( string $html ): string {
        if ( strpos( $html, 'transleti-gettext' ) === false ) {
            return $html;
        }

        // Raw wrappers: <transleti-gettext data-tlt="...">inner</transleti-gettext>
        $html = preg_replace_callback(
            '/<transleti-gettext\s+data-tlt="([^"]*)">(.*?)<\/transleti-gettext>/s',
            function ( $m ) {
                $data = json_decode( base64_decode( $m[1] ), true );
                return $this->resolve_from_payload( $data, $m[2] );
            },
            $html
        );

        // Escaped wrappers inside HTML attribute values. Plugins use mixed
        // escaping styles: some call esc_attr (&lt;, &quot;, &gt;), some use
        // htmlspecialchars with ENT_NOQUOTES (&lt; and &gt; but raw "), some
        // concatenate without escaping at all. Accept any combination so a
        // wrapper emitted inside a double-quoted attribute is always cleaned.
        //
        // Distinguish attr context from `esc_html__()` + sprintf body context:
        // when sprintf injects raw HTML (`<strong>`) into a translation already
        // escaped by esc_html, the wrapper boundaries are entity-encoded but
        // the inner content carries raw tags. Attribute values can never hold
        // raw `<` — if we see one in $m[2], we're in body context, so skip the
        // esc_attr re-encode that would otherwise convert `<strong>` to
        // `&lt;strong&gt;` and surface literal tag text on the page.
        $html = preg_replace_callback(
            '/&lt;transleti-gettext\s+data-tlt=(?:"|&quot;)([A-Za-z0-9+\/=]+)(?:"|&quot;)(?:>|&gt;)(.*?)&lt;\/transleti-gettext(?:>|&gt;)/s',
            function ( $m ) {
                $data  = json_decode( base64_decode( $m[1] ), true );
                $value = $this->resolve_from_payload( $data, $m[2] );
                if ( strpos( $m[2], '<' ) !== false ) {
                    return $value;
                }
                return esc_attr( $value );
            },
            $html
        );

        // JSON-encoded wrappers (inside inline <script> via wp_localize_script):
        //   "\u003Ctransleti-gettext data-tlt=\"XXX\"\u003EView cart\u003C\/transleti-gettext\u003E"
        // Slash before transleti-gettext in the closing tag may or may not be
        // backslash-escaped depending on wp_json_encode flags.
        // Use \x5c hex escape to match one literal backslash — keeps this
        // regex readable instead of the 4-slash-per-backslash mess.
        $html = preg_replace_callback(
            '/\x5cu003Ctransleti-gettext\s+data-tlt=\x5c"([A-Za-z0-9+\/=]+)\x5c"\x5cu003E(.*?)\x5cu003C\x5c?\/transleti-gettext\x5cu003E/s',
            function ( $m ) {
                $data = json_decode( base64_decode( $m[1] ), true );
                // $m[2] is JSON-escaped (lives inside a JSON string). Decode it
                // before passing to resolve_from_payload so the fallback isn't
                // double-escaped on the way back out (e.g. \u00f3 → \\u00f3,
                // which JSON.parse then renders as literal "\u00f3").
                $decoded_inner = json_decode( '"' . $m[2] . '"' );
                $fallback      = is_string( $decoded_inner ) ? $decoded_inner : $m[2];
                $value         = $this->resolve_from_payload( $data, $fallback );
                return str_replace(
                    [ '\\', '"', "\n", "\r", "\t" ],
                    [ '\\\\', '\\"', '\\n', '\\r', '\\t' ],
                    $value
                );
            },
            $html
        );

        // Double-JSON-encoded wrappers: JSON string inside a JSON string
        // (WooCommerce localized params do this for the country/state map —
        // `wc_country_select_params.countries` is a JSON blob stuffed into
        // another JSON string). Every backslash is doubled:
        //   "\\u003Ctransleti-gettext data-tlt=\\\"XXX\\\"\\u003EBerat\\u003C/transleti-gettext\\u003E"
        $html = preg_replace_callback(
            '/\x5c\x5cu003Ctransleti-gettext\s+data-tlt=\x5c\x5c\x5c"([A-Za-z0-9+\/=]+)\x5c\x5c\x5c"\x5c\x5cu003E(.*?)\x5c\x5cu003C\x5c?\/transleti-gettext\x5c\x5cu003E/s',
            function ( $m ) {
                $data  = json_decode( base64_decode( $m[1] ), true );
                $value = $this->resolve_from_payload( $data, $m[2] );
                // Re-escape for double-JSON context: every backslash doubled,
                // every quote becomes \\".
                return str_replace(
                    [ '\\', '"', "\n", "\r", "\t" ],
                    [ '\\\\\\\\', '\\\\"', '\\\\n', '\\\\r', '\\\\t' ],
                    $value
                );
            },
            $html
        );

        // URL-encoded wrappers (e.g. WooCommerce Blocks wcSettings which are
        // emitted as `JSON.parse( decodeURIComponent( '%7B...%7D' ) )`).
        // Wrapper after URL-encoding + JSON-escaping:
        //   %3Ctransleti-gettext%20data-tlt%3D%5C%22...%5C%22%3E...%3C%5C%2Ftransleti-gettext%3E
        // Base64 padding `==` is URL-encoded as `%3D%3D`.
        $html = preg_replace_callback(
            '/%3Ctransleti-gettext%20data-tlt%3D%5C%22([A-Za-z0-9+\/]+(?:%3D)*)%5C%22%3E(.*?)%3C%5C%2Ftransleti-gettext%3E/s',
            function ( $m ) {
                $data = json_decode( base64_decode( $m[1] ), true );
                // After URL-decode, $m[2] is still in JSON-escape form (it sat
                // inside a JSON string). Decode JSON escapes (e.g. \u00f3, \",
                // \/) so the fallback text is plain UTF-8; otherwise re-encoding
                // via wp_json_encode doubles the backslashes (\u00f3 → \\u00f3),
                // which JSON.parse renders as literal "\u00f3" client-side.
                $url_decoded   = rawurldecode( $m[2] );
                $decoded_inner = json_decode( '"' . $url_decoded . '"' );
                $fallback      = is_string( $decoded_inner ) ? $decoded_inner : $url_decoded;
                $value         = $this->resolve_from_payload( $data, $fallback );
                // Re-encode: JSON-escape the value, then URL-encode the result
                // (WC Blocks re-derives the final string by decodeURIComponent
                // then JSON.parse, so both escapes must be applied).
                $json = wp_json_encode( $value );
                if ( ! is_string( $json ) ) {
                    return $m[0];
                }
                return rawurlencode( substr( $json, 1, -1 ) );
            },
            $html
        );

        // URL-encoded HTML-entity-escaped wrappers. Two source pipelines emit
        // this same boundary form:
        //   (a) esc_attr(__('...')) — HTML-attribute context, inner HTML chars
        //       are themselves HTML-entity-escaped (`<` → `&lt;`).
        //   (b) esc_html__('...%1$s...') + sprintf(raw_html_args) — `esc_html`
        //       encodes the wrapper boundaries, then sprintf injects raw `<a>`
        //       tags AFTER the escape. WC AssetDataRegistry then wp_json_encode +
        //       rawurlencode the whole struct, so the inner content arrives
        //       JSON-escaped (`\"`, `\/`) but the wrapper boundaries stay
        //       HTML-entity-encoded. Re-applying esc_attr in this case yields
        //       `\&quot;` which is invalid JSON and aborts JSON.parse client-side.
        // Distinguish by inspecting the raw-decoded inner content.
        // Closing slash may be URL-encoded (`%5C%2F`) or raw (`%2F`).
        $html = preg_replace_callback(
            '/%26lt%3Btransleti-gettext%20data-tlt%3D%26quot%3B([A-Za-z0-9+\/]+(?:%3D)*)%26quot%3B%26gt%3B(.*?)%26lt%3B(?:%5C)?%2Ftransleti-gettext%26gt%3B/s',
            function ( $m ) {
                $data         = json_decode( base64_decode( $m[1] ), true );
                $inner_decoded = rawurldecode( $m[2] );
                $is_json_ctx   = preg_match( '#\\\\["\\\\/]#', $inner_decoded ) === 1;

                if ( $is_json_ctx ) {
                    // Properly decode JSON escapes (handles \", \\, \/, \uXXXX,
                    // \n, etc.). stripslashes is too aggressive — it would also
                    // strip the backslash from \u00e1 leaving "u00e1".
                    $decoded  = json_decode( '"' . $inner_decoded . '"' );
                    $fallback = is_string( $decoded ) ? $decoded : $inner_decoded;
                } else {
                    $fallback = $inner_decoded;
                }

                $value = $this->resolve_from_payload( $data, $fallback );

                if ( $is_json_ctx ) {
                    // JSON-encode for inline-script context: inner content sits
                    // inside a JSON string that will be JSON.parsed client-side.
                    $json = wp_json_encode( $value );
                    if ( ! is_string( $json ) ) {
                        return $m[0];
                    }
                    return rawurlencode( substr( $json, 1, -1 ) );
                }
                // Re-encode for HTML-attribute context: esc_attr then rawurlencode.
                return rawurlencode( esc_attr( $value ) );
            },
            $html
        );

        // Corrupted wrapper fragments (LT mangling): ■transleti-gettext ...
        $html = preg_replace_callback(
            '/[■]transleti-gettext\s+data-tlt="([^"]*)"[^<]{0,500}?\/transleti-gettext[^<]{0,40}/s',
            function ( $m ) {
                $data = json_decode( base64_decode( $m[1] ), true );
                if ( is_array( $data ) && isset( $data['o'] ) ) {
                    return $this->resolve_from_payload( $data, $data['o'] );
                }
                return '';
            },
            $html
        );

        // Final safety net: strip any remaining wrapper markers (raw, escaped,
        // or JSON-escaped) so no wrapper ever reaches the browser even if a
        // pattern above missed.
        if ( strpos( $html, 'transleti-gettext' ) !== false ) {
            $html = preg_replace( '/<transleti-gettext\s+data-tlt="[^"]*">/', '', $html );
            $html = str_replace( '</transleti-gettext>', '', $html );
            // Mixed-encoding escaped opening: tolerate either "/&quot; for the
            // inner quote and either >/&gt; for the closing bracket.
            $html = preg_replace( '/&lt;transleti-gettext\s+data-tlt=(?:"|&quot;)[^"&]*(?:"|&quot;)(?:>|&gt;)/', '', $html );
            $html = preg_replace( '/&lt;\/transleti-gettext(?:>|&gt;)/', '', $html );
            $html = preg_replace( '/\\\\u003Ctransleti-gettext\s+data-tlt=\\\\"[A-Za-z0-9+\/=]+\\\\"\\\\u003E/', '', $html );
            $html = str_replace( '\\u003C\\/transleti-gettext\\u003E', '', $html );
        }

        return $html;
    }

    /**
     * Given a decoded wrapper payload and the inner text, return the best
     * translation we can.
     *
     * The wrapper inner starts life as the cached translation (set in
     * resolve()). User-side code can then post-process it — typically sprintf
     * via printf(__('%1$s out of %2$s'), 1, 5), or do_shortcode at content
     * filter time. By the time we see it as $fallback, those substitutions
     * have already been applied to the *translated* text. So when fallback
     * differs from the cached translation, the fallback IS the correctly
     * formed final output — use it. Reverse-engineering values out of it and
     * re-applying them to the cache would only re-introduce raw placeholders
     * (the cache still has %1$s etc. that have not been substituted).
     */
    private function resolve_from_payload( $data, string $fallback ): string {
        if ( ! is_array( $data ) || empty( $data['o'] ) ) {
            return $this->maybe_do_shortcode( $fallback );
        }
        $this->load_cache();
        $key    = md5( $data['o'] . '|' . ( $data['d'] ?? '' ) );
        $cached = $this->cache[ $key ] ?? '';

        if ( $cached === '' ) {
            return $this->maybe_do_shortcode( $fallback );
        }

        // Fallback diverged from both the cache and the original → user-side
        // post-processing produced the final text. Trust it.
        if ( $fallback !== $cached && $fallback !== $data['o'] ) {
            return $this->maybe_do_shortcode( $fallback );
        }

        // No user-side processing (or processing reverted to the original);
        // return the cached translation, expanding any shortcodes that
        // survived translation.
        return $this->maybe_do_shortcode( $cached );
    }

    /**
     * Run do_shortcode() on $text only if it actually contains a shortcode.
     */
    private function maybe_do_shortcode( string $text ): string {
        if ( strpos( $text, '[' ) !== false &&
             preg_match( '/\[\/?[a-zA-Z_][\w-]*(?:\s[^\[\]]*)?\/?\]/', $text ) ) {
            return do_shortcode( $text );
        }
        return $text;
    }

    /**
     * Strip wrapper markers from a string. Safe to call on any input; only
     * touches strings that actually contain the marker substring.
     *
     * Used to:
     *   - Clean URLs / slugs / titles / date formats before WP processes them.
     *   - Peel nested wrappers off $text inside process_gettext before adding
     *     the outer wrapper (keeps output from accumulating layers).
     */
    /**
     * True when the string is made up exclusively of format placeholders,
     * separators and whitespace — i.e. nothing for LibreTranslate to actually
     * translate. Recognised placeholders: %1$s, %s, %%foo%%, %foo%, {{var}},
     * {{{var}}}. Recognised separators: / | · - – — , ; : and whitespace.
     */
    private static function is_pure_placeholder_string( string $text ): bool {
        // Order: most specific first. %%word%% must run before bare %s, otherwise
        // "%s" matches inside "%%sitename%%" and a stray "%" is left behind.
        $stripped = preg_replace(
            [
                '/\{\{\{\s*[a-zA-Z_][\w.-]*\s*\}\}\}/',
                '/\{\{\s*[a-zA-Z_][\w.-]*\s*\}\}/',
                '/%%[a-zA-Z_][\w-]*%%/',
                '/%\d+\$[-+0-9.\' ]*[bcdeEfFgGhHosuxX]/',
                '/%[a-zA-Z_][\w-]*%/',
                '/%[-+0-9.\' ]*[bcdeEfFgGhHosuxX]/',
            ],
            '',
            $text
        );
        // After removing placeholders, anything left must be only structural
        // characters for the string to be untranslatable.
        return preg_match( '/[^\s\/|·\-–—,;:()\[\]]/u', $stripped ) === 0
            && preg_match( '/%(?:\d+\$)?[-+0-9.\' ]*[bcdeEfFgGhHosuxX]|%%[a-zA-Z_][\w-]*%%|%[a-zA-Z_][\w-]*%|\{\{/', $text ) === 1;
    }

    public static function strip_gettext_tags( $string ) {
        if ( ! is_string( $string ) || strpos( $string, 'transleti-gettext' ) === false ) {
            return $string;
        }

        // Raw tags.
        $string = preg_replace( '/<transleti-gettext\s+data-tlt="[^"]*">/i', '', $string );
        $string = str_ireplace( '</transleti-gettext>', '', $string );

        // HTML-escaped tags (inside attributes).
        $string = preg_replace( '/&lt;transleti-gettext\s+data-tlt=&quot;[^&]*&quot;&gt;/i', '', $string );
        $string = str_ireplace( '&lt;/transleti-gettext&gt;', '', $string );

        return $string;
    }

    // ----- Filter callbacks for wrapper stripping ---------------------------

    /**
     * Strip wrappers from sanitize_title() input so URL slugs remain clean.
     */
    public function filter_sanitize_title( $title, $raw_title = '', $context = '' ) {
        return self::strip_gettext_tags( $title );
    }

    /**
     * Strip wrappers from esc_url() output. esc_url runs urlencode-style
     * transformation on spaces and would otherwise encode our markers.
     */
    public function filter_clean_url( $good_protocol_url, $original_url = '', $_context = '' ) {
        return self::strip_gettext_tags( $good_protocol_url );
    }

    /**
     * Strip wrappers from date_i18n() format strings; a wrapper inside a date
     * format would produce invalid output after PHP's date() substitution.
     */
    public function filter_date_i18n_format( $dateformatstring ) {
        return self::strip_gettext_tags( $dateformatstring );
    }

    /**
     * Strip gettext wrappers from outgoing wp_mail() args. Form plugins
     * (WPForms, CF7, Gravity, etc.) build email subject and body via __()/_e()
     * calls during a translated frontend request — our gettext filter wraps
     * those strings in <transleti-gettext> tags. The output buffer normally unwraps
     * them on page render, but emails skip the buffer, so the raw tags reach
     * the recipient. This filter cleans subject and body before send.
     */
    public function filter_wp_mail( $args ) {
        if ( ! is_array( $args ) ) {
            return $args;
        }
        if ( isset( $args['subject'] ) ) {
            $args['subject'] = self::strip_gettext_tags( $args['subject'] );
        }
        if ( isset( $args['message'] ) ) {
            if ( is_string( $args['message'] ) ) {
                $args['message'] = self::strip_gettext_tags( $args['message'] );
            } elseif ( is_array( $args['message'] ) ) {
                foreach ( $args['message'] as $k => $v ) {
                    if ( is_string( $v ) ) {
                        $args['message'][ $k ] = self::strip_gettext_tags( $v );
                    }
                }
            }
        }
        return $args;
    }

    // ----- WooCommerce compat -----------------------------------------------

    /**
     * Strip wrappers from a string passed straight from a WC filter
     * (`woocommerce_order_item_display_meta_key`,
     * `woocommerce_order_item_get_method_title`, etc.). These get serialized
     * into order data and later render in emails / PDFs / admin where our
     * output buffer never runs, so wrappers would leak through raw.
     */
    public function filter_strip_wc_string( $value ) {
        if ( is_string( $value ) ) {
            return self::strip_gettext_tags( $value );
        }
        return $value;
    }

    /**
     * Strip wrappers from the `content` field of a WC order note, whether the
     * filter passes it as an object (`woocommerce_get_order_note`) or as an
     * array (`woocommerce_new_order_note_data`).
     */
    public function filter_strip_wc_order_note( $note ) {
        if ( is_object( $note ) && isset( $note->content ) && is_string( $note->content ) ) {
            $note->content = self::strip_gettext_tags( $note->content );
        } elseif ( is_array( $note ) && isset( $note['content'] ) && is_string( $note['content'] ) ) {
            $note['content'] = self::strip_gettext_tags( $note['content'] );
        }
        return $note;
    }
}
