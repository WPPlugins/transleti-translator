<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// The Connector-mode code here invokes WPML's own API hooks (e.g. wpml_object_id)
// by their exact, unprefixed names — they are WPML's public API, not hooks this
// plugin defines, so the "prefix your hooks" rule does not apply. This file also
// runs one intentional direct query (the legacy tlt_* → transleti_* meta-key
// migration, static SQL with no user input) for which no WP API exists.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared

/**
 * Core plugin class — singleton that initializes all components.
 */
class Transleti_Core {

    private static ?Transleti_Core $instance = null;

    private array $components = [];
    private array $settings = [];

    public static function get_instance(): self {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        // Make the singleton reachable before init_components/register_hooks
        // run, so any component (e.g. Transleti_WC_Compat::register_hooks) calling
        // Transleti_Core::get_instance() during boot doesn't trigger recursive
        // construction and exhaust memory.
        self::$instance = $this;

        // Must run before get_settings(): users upgrading from <= 1.8.x have
        // their config under the legacy "tlt_*" option keys; without this the
        // first load after upgrade reads empty defaults and looks like a reset.
        self::maybe_migrate_legacy_prefix();

        $this->settings = $this->get_settings();
        $this->init_components();
        $this->register_hooks();
    }

    /**
     * One-shot upgrade shim for sites that ran transleti-translator <= 1.8.x,
     * which used the legacy "tlt_*" / "_tlt_*" prefix. Copies values forward
     * to the new "transleti_*" / "_transleti_*" prefix and clears the old
     * cron event. The legacy options are intentionally NOT deleted — so that
     * if some other plugin on the site already owns the new key (the new
     * prefix is generic), we don't destroy our own data when the copy is a
     * no-op. Safe to run at every boot; guarded by a sentinel.
     */
    private static function maybe_migrate_legacy_prefix(): void {
        if ( get_option( 'transleti_legacy_prefix_migrated' ) ) {
            return;
        }

        $option_map = [
            'tlt_settings'         => 'transleti_settings',
            'tlt_version'          => 'transleti_version',
            'tlt_cron_token'       => 'transleti_cron_token',
            'tlt_api_last_error'   => 'transleti_api_last_error',
            'tlt_batch_enabled'    => 'transleti_batch_enabled',
            'tlt_batch_progress'   => 'transleti_batch_progress',
            'tlt_wc_slug_map_v'    => 'transleti_wc_slug_map_v',
            'tlt_batch_lock'       => 'transleti_batch_lock',
            'tlt_auto_start_tried' => 'transleti_auto_start_tried',
        ];

        $sentinel = '__transleti_missing__';
        $legacy_seen = false;

        foreach ( $option_map as $old => $new ) {
            $value = get_option( $old, $sentinel );
            if ( $value === $sentinel ) {
                continue;
            }
            $legacy_seen = true;

            // Only write to the new key if it's currently absent — never
            // overwrite a value some other plugin (or a fresh activation)
            // may have set there.
            if ( get_option( $new, $sentinel ) === $sentinel ) {
                update_option( $new, $value );
            }
        }

        if ( $legacy_seen ) {
            // Rename _tlt_content_hash_* / _tlt_slug_* post-meta in one query.
            // Skipped on sites that never used the legacy prefix.
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
            $wpdb->query(
                "UPDATE {$wpdb->postmeta}
                    SET meta_key = CONCAT('_transleti_', SUBSTRING(meta_key, 6))
                  WHERE meta_key LIKE '\\_tlt\\_%'"
            );

            // Old cron event no longer has a handler — drop it.
            wp_clear_scheduled_hook( 'tlt_batch_translate' );
        }

        update_option( 'transleti_legacy_prefix_migrated', '1', true );
    }

    /**
     * Get plugin settings with defaults.
     */
    public function get_settings(): array {
        if ( ! empty( $this->settings ) ) {
            return $this->settings;
        }

        $saved = get_option( 'transleti_settings', [] );
        $defaults = [
            'default_language'            => get_locale() ?: 'en_US',
            'translation_languages'       => [ get_locale() ?: 'en_US' ],
            'publish_languages'           => [ get_locale() ?: 'en_US' ],
            'url_slugs'                   => [],
            'add_subdirectory_to_default' => 'no',
            'force_language_to_links'     => 'yes',
            'machine_translation'         => 'yes',
            'libretranslate_url'          => 'https://sv1.transleti.com',
            'api_key'                     => '',
            'floater_enabled'             => 'yes',
            'floater_position'            => 'bottom-right',
            'floater_color'               => 'dark',
            'floater_style'               => 'flags-full-names',
            'shortcode_style'             => 'flags-full-names',
            'menu_style'                  => 'flags-full-names',
            'translate_slugs'             => 'yes',
            'keep_original_slugs'         => [],
            'auto_detect_language'        => 'no',
            'seo_hreflang'               => 'yes',
            'do_not_translate'            => '',
        ];

        $this->settings = wp_parse_args( $saved, $defaults );

        // Ensure default language is in translation_languages
        if ( ! in_array( $this->settings['default_language'], $this->settings['translation_languages'], true ) ) {
            array_unshift( $this->settings['translation_languages'], $this->settings['default_language'] );
        }

        // Generate url_slugs if empty
        if ( empty( $this->settings['url_slugs'] ) ) {
            $languages_obj = $this->get_component( 'languages' );
            if ( $languages_obj ) {
                foreach ( $this->settings['translation_languages'] as $lang ) {
                    $this->settings['url_slugs'][ $lang ] = $languages_obj->get_iso_code( $lang );
                }
            }
        }

        return $this->settings;
    }

    /**
     * Initialize all plugin components.
     * Lazy: only instantiate what's needed for the current context.
     */
    private function init_components(): void {
        // CONNECTOR MODE (beta, opt-in, OFF by default): an external multilingual
        // plugin (WPML/TranslatePress) owns languages, URLs and storage. Load only
        // the shared pieces and return — NONE of the standalone engine components
        // below are instantiated, guaranteeing total mutual exclusion. Resolves to
        // STANDALONE on every install where the beta flag is off, so this branch
        // is inert in production. See Transleti_Mode.
        if ( Transleti_Mode::is_connector() ) {
            $this->init_connector_components();
            return;
        }

        // Standalone: neither connector cron should exist (the site may be coming
        // back from WPML/TranslatePress).
        $this->cleanup_inactive_mode_crons();

        // Run schema migrations if the stored version is older than the running plugin.
        // Activation hook only fires on first activation, so plugin upgrades need this
        // to pick up new tables without requiring a manual deactivate/reactivate.
        $this->maybe_run_db_migrations();

        // Always needed
        $this->components['languages']          = new Transleti_Languages();
        $this->components['settings']           = new Transleti_Settings( $this->settings );
        $this->components['query']              = new Transleti_Query( $this->settings );
        $this->components['url_converter']      = new Transleti_Url_Converter( $this->settings );
        $this->components['batch_translator']   = new Transleti_Batch_Translator( $this->settings );
        $this->components['premium_worker']     = new Transleti_Premium_Worker( $this->settings );
        $this->components['user_roles']         = new Transleti_User_Roles( $this->settings );

        if ( is_admin() && ! wp_doing_ajax() ) {
            // Admin page only
            $this->components['string_manager'] = new Transleti_String_Manager( $this->settings );
            return;
        }

        if ( wp_doing_ajax() ) {
            $this->components['editor_api']     = new Transleti_Editor_Api( $this->settings );
            // String manager is needed in AJAX context too so its wp_ajax_*
            // handlers (transleti_inline_save, transleti_bulk_translate, transleti_export_translations)
            // get registered. Without this, inline saves from the Translations
            // tab silently return 0 and the UI shows "Error".
            $this->components['string_manager'] = new Transleti_String_Manager( $this->settings );
            return;
        }

        if ( wp_doing_cron() ) {
            $this->components['machine_translator'] = new Transleti_Machine_Translator( $this->settings );
            $this->components['seo_pack']           = new Transleti_Seo_Pack( $this->settings );
            return;
        }

        // Frontend: always need switcher and detection (lightweight)
        $this->components['language_switcher']  = new Transleti_Language_Switcher( $this->settings );
        $this->components['language_detection'] = new Transleti_Language_Detection( $this->settings );

        // Heavy frontend components: only instantiate on-demand via get_component()
        // They'll be created in register_hooks() only when on a translated language.
    }

    /**
     * Connector-mode component set. Deliberately minimal: the external
     * multilingual plugin does the translating/routing/storage, so we only need
     * the settings screen (API key + billing), the language helper, and user
     * roles. The standalone dictionary, output-buffer render, URL converter,
     * batch crawler, gettext interception, switcher and SEO gate are NEVER
     * created here — that is the whole point of mode separation.
     *
     * Phase 2 will additionally wire Transleti_Engine_Adapter + the ported WPML
     * adapter classes into this set.
     */
    /**
     * Unschedule the cron of whichever engine is NOT driving the site right now.
     *
     * Each batch translator schedules its own every-minute event from its
     * constructor, and that event survives when the site switches multilingual
     * plugin (or goes back to Standalone) — leaving a cron that fires forever for
     * a plugin that is no longer there. Harmless (the batch exits immediately)
     * but it is dead weight in wp-cron. Runs on every boot, so switching modes in
     * either direction self-heals: the leftover event is dropped and the active
     * mode's batch re-registers its own on init/wp_loaded.
     */
    private function cleanup_inactive_mode_crons(): void {
        $connector = Transleti_Mode::is_connector();
        $detector  = $connector ? Transleti_Mode::detector() : null;

        $active = [
            // Standalone. Its event outlives the switch to connector mode, and
            // connector mode never instantiates Transleti_Batch_Translator, so the
            // hook fires every minute with nothing listening. Leaving it out of this
            // list was the reason a fresh site that had WPML activated AFTER the
            // plugin kept a phantom transleti_batch_translate in wp-cron.
            'transleti_batch_translate'          => ! $connector,
            'transleti_trp_batch_translate'      => $connector && $detector->is_translatepress(),
            'transleti_wpml_batch_translate'     => $connector && $detector->is_wpml(),
            'transleti_polylang_batch_translate' => $connector && $detector->is_polylang(),
        ];

        foreach ( $active as $hook => $is_active ) {
            // Only touch the cron array when there is actually something to remove.
            if ( ! $is_active && wp_next_scheduled( $hook ) ) {
                wp_clear_scheduled_hook( $hook );
            }
        }
    }

    private function init_connector_components(): void {
        $this->cleanup_inactive_mode_crons();

        // Connector mode needs the schema migrations too: the premium queue table
        // (and its columns) lives on both sides. Without this, a site that has only
        // ever run in connector mode would never get the table created.
        $this->maybe_run_db_migrations();

        $this->components['languages']  = new Transleti_Languages();
        $this->components['settings']   = new Transleti_Settings( $this->settings );
        $this->components['user_roles'] = new Transleti_User_Roles( $this->settings );

        // Premium home translation, same as Standalone. It captures the home +
        // menu, submits to the gateway and keeps the finished text on its queue;
        // Transleti_Engine_Adapter then serves it to WPML / TranslatePress instead
        // of calling LibreTranslate, so the home, its SEO and the menu get the
        // higher-quality engine in every mode.
        $this->components['premium_worker'] = new Transleti_Premium_Worker( $this->settings );

        // WPML connector adapter (Phase 2). These classes self-register their own
        // hooks (cron, save_post, AJAX, meta boxes, dashboard) in their
        // constructors and route ALL translation through Transleti_Engine_Adapter
        // (current engine + billing gate). Only loaded when WPML is the detected
        // multilingual plugin — the standalone engine stays fully inert.
        if ( Transleti_Mode::detector()->is_wpml() ) {
            $this->components['wpml_batch']      = new Transleti_WPML_Batch_Translator();
            $this->components['wpml_justtables'] = new Transleti_JustTables_WPML_Bridge();
            $this->components['wpml_hide']       = new Transleti_WPML_Hide_Untranslated();
            if ( is_admin() ) {
                $this->components['wpml_dashboard'] = new Transleti_WPML_Dashboard_Widget();
            }
        }

        // TranslatePress connector adapter. The integration is inverted compared to
        // WPML: TranslatePress owns the translation flow and CALLS US as one of its
        // machine-translation engines (registered via the trp_* filters in
        // register_connector_hooks), storing everything in its own tables. On top of
        // that, the batch translator proactively fills those tables (gettext,
        // dictionary, slugs) on a cron instead of waiting for a visitor to hit an
        // untranslated page. Both routes go through Transleti_Engine_Adapter, so the
        // billing gate applies exactly as in WPML mode.
        // Polylang connector. Architecturally like WPML — one post per language,
        // tied together in a translation group — so it duplicates and translates
        // posts rather than acting as an engine TranslatePress calls into.
        if ( Transleti_Mode::detector()->is_polylang() ) {
            $this->components['pll_batch'] = new Transleti_Polylang_Batch_Translator();
            // SEO gate: serve the "translation in progress" page instead of a
            // half-translated one, same behaviour as Standalone, WPML and TRP.
            $this->components['pll_hide']  = new Transleti_Polylang_Hide_Untranslated();

            // Form plugins ship no Polylang glue, so their CPT is not translatable
            // and every language renders the same, untranslated form — a Spanish
            // contact page with an English "Submit" button. WPML mode already
            // handles this (ensure_form_cpts_translatable); this is the sibling.
            add_filter( 'pll_get_post_types', [ $this, 'pll_add_form_post_types' ], 10, 2 );
            add_action( 'init', [ $this, 'pll_backfill_form_language' ], 20 );
        }

        if ( Transleti_Mode::detector()->is_translatepress() ) {
            $this->components['trp_batch'] = new Transleti_TRP_Batch_Translator();
            // SEO gate: serve the "translation in progress" 503 page instead of a
            // half-translated one, same behaviour as Standalone and WPML mode.
            $this->components['trp_hide'] = new Transleti_Hide_Untranslated_Listings();
            // Stop TranslatePress rewriting media/file URLs into per-language URLs
            // (broken images/downloads), and register new post slugs for translation
            // as soon as a post is saved.
            $this->components['trp_media'] = new Transleti_Block_Media_Translation();
            $this->components['trp_slug']  = new Transleti_Auto_Slug();
            if ( is_admin() ) {
                $this->components['trp_dashboard'] = new Transleti_Translation_Dashboard_Widget();
            }
            // NOTE: these classes used to instantiate themselves at the bottom of
            // their own file. That was removed on purpose — the autoloader can pull
            // a class in from anywhere, which would register its hooks even in
            // Standalone mode and break connector-mode mutual exclusion.
        }
    }

    /**
     * Connector-mode hook set. Registers only the admin settings page, the
     * plugins-page settings link and user-role capabilities. No frontend output
     * buffer, gettext, switcher, cron crawler, WPLANG lock or WC compat hooks are
     * registered — the external multilingual plugin owns the front end.
     *
     * Phase 2 will add the WPML adapter's save/string/MO hooks here, all routed
     * through Transleti_Engine_Adapter (engine + billing gate).
     */
    private function register_connector_hooks(): void {
        $user_roles = $this->get_component( 'user_roles' );
        if ( $user_roles ) {
            $user_roles->register_hooks();
        }

        $settings = $this->get_component( 'settings' );

        // AJAX endpoint for the connector progress panel. Registered here at load
        // time (not in register_setting, which is hooked on admin_init) because
        // admin-ajax.php requests do not run admin_init — so the handler would be
        // missing and the panel would show 0/0.
        if ( $settings ) {
            add_action( 'wp_ajax_transleti_connector_coverage', [ $settings, 'ajax_connector_coverage' ] );
        }

        // Same reasoning as the panel above: the settings screen shows the "Test
        // connection" button in connector mode too, and without this the handler
        // simply does not exist here — admin-ajax answers "0" and the button
        // reports a connection error against a server that is up.
        $this->register_test_connection_ajax();


        // Premium rides on the ACTIVE connector's cron tick — the same tick that
        // drives its batch translator, exactly as it rides on 'transleti_batch_translate'
        // in Standalone. Only the active mode's constant is read, so the other
        // connector's class is never pulled in by the autoloader.
        $premium = $this->get_component( 'premium_worker' );
        if ( $premium ) {
            $detector = Transleti_Mode::detector();
            if ( $detector->is_wpml() ) {
                $cron_hook = Transleti_WPML_Batch_Translator::CRON_HOOK;
            } elseif ( $detector->is_polylang() ) {
                $cron_hook = Transleti_Polylang_Batch_Translator::CRON_HOOK;
            } else {
                $cron_hook = Transleti_TRP_Batch_Translator::CRON_HOOK;
            }
            // Priority 5, ahead of the connector's own translator (default 10).
            // Both run on the same tick, and the order decides what the page shows:
            // if the translator goes first, it renders the page with whatever was
            // available BEFORE this tick's premium results were written, so a home
            // whose premium had just arrived came out in the normal engine and only
            // got fixed on the next tick. Writing the results first removes that
            // one-tick flip-flop entirely.
            add_action( $cron_hook, [ $premium, 'run' ], 5 );
        }

        // --- WPML-only hooks -------------------------------------------------
        // Guarded: these read and write WPML's own settings/APIs, so they must not
        // run on a TranslatePress site (where they would touch an icl_* option
        // that does not belong to the active multilingual plugin).
        if ( Transleti_Mode::detector()->is_wpml() ) {
            // WPML omits WooCommerce (and other) translatable CPTs from its per-
            // language query filter when the CPT is registered AFTER WPML builds that
            // list (WooCommerce registers `product` on init) — so the shop/product
            // archives show products in EVERY language. Re-add any post type WPML
            // itself marks translatable (custom_posts_sync_option = 1) that it left
            // out, so its language query filter applies to them.
            add_filter( 'get_translatable_documents_all', [ $this, 'ensure_translatable_cpts' ] );

            // Form plugins have no WPML glue (unlike WooCommerce → WCML), so their
            // form CPT is never marked translatable and forms stay in one language.
            // Mark known form CPTs translatable in WPML so the engine translates them.
            add_action( 'init', [ $this, 'ensure_form_cpts_translatable' ], 20 );

        }

        // Form plugins (SureForms, etc.) embed a form via a FIXED-id shortcode, so a
        // translated form would never appear on a secondary-language page — the
        // shortcode always renders the original. Re-render it with the current
        // language's form id. Registered for WPML AND Polylang: both duplicate the
        // form per language, so both need the id swapped at render time. Falls back
        // to the original when there is no translation, so untranslated forms are
        // unaffected.
        $ml = Transleti_Mode::detector();
        if ( $ml->is_wpml() || $ml->is_polylang() ) {
            add_filter( 'do_shortcode_tag', [ $this, 'remap_form_shortcode' ], 10, 3 );
        }

        // --- TranslatePress-only hooks ---------------------------------------
        // Register Transleti as one of TranslatePress's automatic-translation
        // engines. TRP then calls Transleti_LibreTranslate_Translator whenever it
        // needs a string translated (on-demand), while our cron batch fills its
        // tables proactively. Registered at load time so the filters are in place
        // before TRP builds its machine_translator component.
        if ( Transleti_Mode::detector()->is_translatepress() ) {
            add_filter( 'trp_machine_translation_engines', [ $this, 'trp_add_engine' ] );
            add_filter( 'trp_automatic_translation_engines_classes', [ $this, 'trp_register_engine_class' ], 5 );
        }

        add_filter( 'plugin_action_links_' . TRANSLETI_PLUGIN_BASENAME, function ( $links ) {
            $settings_link = '<a href="' . admin_url( 'admin.php?page=transleti-translator' ) . '">' . __( 'Settings', 'transleti-translator' ) . '</a>';
            array_unshift( $links, $settings_link );
            return $links;
        } );

        if ( is_admin() && ! wp_doing_ajax() && $settings ) {
            add_action( 'admin_menu', [ $settings, 'register_menu_page' ] );
            add_action( 'admin_init', [ $settings, 'register_setting' ] );
            add_action( 'admin_enqueue_scripts', [ $settings, 'enqueue_admin_scripts' ] );
            add_action( 'admin_enqueue_scripts', [ $settings, 'enqueue_menu_icon_css' ] );
            add_action( 'admin_notices', [ $settings, 'render_api_error_notice' ] );
        }
    }

    /**
     * Filter for WPML's `get_translatable_documents_all`: re-add any post type
     * that WPML itself marks translatable (custom_posts_sync_option = 1, e.g.
     * WooCommerce `product`) but left out of the list — otherwise WPML's per-
     * language query filter skips it and its archive shows every language.
     *
     * @param array $types Post-type objects keyed by name.
     * @return array
     */
    /**
     * Add Transleti to TranslatePress's automatic-translation engine dropdown
     * (TranslatePress → Settings → Automatic Translation → Translation Engine).
     *
     * @param array $engines
     * @return array
     */
    public function trp_add_engine( $engines ) {
        if ( ! is_array( $engines ) ) {
            return $engines;
        }
        $engines[] = [
            'value' => 'libretranslate',
            'label' => 'TransLeti',
        ];
        return $engines;
    }

    /**
     * Map the 'libretranslate' engine slug to our TRP_Machine_Translator subclass.
     * When it is the selected engine we put it first, because TranslatePress reads
     * the head of this list when resolving the active engine class.
     *
     * @param array $classes
     * @return array
     */
    public function trp_register_engine_class( $classes ) {
        if ( ! is_array( $classes ) ) {
            return $classes;
        }
        $settings = get_option( 'trp_machine_translation_settings', [] );
        $selected = is_array( $settings ) && isset( $settings['translation-engine'] )
            ? $settings['translation-engine']
            : '';

        if ( 'libretranslate' === $selected ) {
            return [ 'libretranslate' => 'Transleti_LibreTranslate_Translator' ] + $classes;
        }
        $classes['libretranslate'] = 'Transleti_LibreTranslate_Translator';
        return $classes;
    }

    public function ensure_translatable_cpts( $types ) {
        if ( ! is_array( $types ) ) {
            return $types;
        }
        $icl  = get_option( 'icl_sitepress_settings' );
        $sync = ( is_array( $icl ) && isset( $icl['custom_posts_sync_option'] ) ) ? $icl['custom_posts_sync_option'] : [];
        if ( ! is_array( $sync ) ) {
            return $types;
        }
        global $wp_post_types;
        foreach ( $sync as $pt => $mode ) {
            if ( (int) $mode === 1 && ! isset( $types[ $pt ] ) && isset( $wp_post_types[ $pt ] ) ) {
                $types[ $pt ] = $wp_post_types[ $pt ];
            }
        }
        return $types;
    }

    /**
     * Mark known form CPTs (SureForms, …) as translatable in WPML if the site
     * owner hasn't set a preference. Form plugins ship no WPML glue, so without
     * this their forms are never registered as translatable and stay in one
     * language. Only sets the option when it is UNSET — an explicit 0 is honoured.
     */
    public function ensure_form_cpts_translatable() {
        $form_cpts = self::form_post_types();
        $icl       = get_option( 'icl_sitepress_settings' );
        if ( ! is_array( $icl ) ) {
            return;
        }
        if ( ! isset( $icl['custom_posts_sync_option'] ) || ! is_array( $icl['custom_posts_sync_option'] ) ) {
            $icl['custom_posts_sync_option'] = [];
        }
        $changed = false;
        foreach ( $form_cpts as $cpt ) {
            if ( post_type_exists( $cpt ) && ! isset( $icl['custom_posts_sync_option'][ $cpt ] ) ) {
                $icl['custom_posts_sync_option'][ $cpt ] = 1;
                $changed = true;
            }
        }
        if ( $changed ) {
            update_option( 'icl_sitepress_settings', $icl );
        }
    }

    /**
     * Filter for Polylang's `pll_get_post_types`: make form CPTs
     * translatable.
     *
     * Uses Polylang's own extension point rather than writing its option, so the
     * site owner's saved settings are never rewritten behind their back; Polylang
     * shows types added this way as enabled in its settings screen.
     *
     * @param array $types       Post types, keyed by name.
     * @param bool  $is_settings Whether Polylang is building its settings list.
     * @return array
     */
    public function pll_add_form_post_types( $types, $is_settings = false ) {
        // No post_type_exists() guard on purpose. Polylang builds (and caches)
        // this list early, while form plugins register their CPT on `init`, so the
        // guard was false at exactly the moment it was consulted and the type was
        // never added. Naming a type that does not exist is harmless — Polylang
        // only ever intersects this list with real post types.
        foreach ( self::form_post_types() as $cpt ) {
            $types[ $cpt ] = $cpt;
        }
        return $types;
    }

    /**
     * Give existing forms the default language.
     *
     * Polylang assigns a language when a post is saved while its type is
     * translatable — so forms created BEFORE we switched the type on have none,
     * and a post with no language is invisible to both Polylang and our own
     * discovery (which queries by `lang`). Without this the fix above only helps
     * forms created from now on, and the existing contact form stays English.
     *
     * Only ever fills a blank; a form the owner has assigned is left alone.
     */
    public function pll_backfill_form_language(): void {
        if ( ! function_exists( 'pll_default_language' ) || ! function_exists( 'pll_set_post_language' ) ) {
            return;
        }
        $default = pll_default_language();
        if ( ! $default ) {
            return;
        }
        $types = array_filter( self::form_post_types(), 'post_type_exists' );
        if ( empty( $types ) ) {
            return;
        }
        $ids = get_posts( [
            'post_type'        => $types,
            'post_status'      => 'any',
            'numberposts'      => 50,
            'fields'           => 'ids',
            'lang'             => '',
            'suppress_filters' => false,
        ] );
        foreach ( $ids as $id ) {
            if ( ! pll_get_post_language( $id ) ) {
                pll_set_post_language( $id, $default );
            }
        }
    }

    /**
     * Rebuild Elementor's caches for a freshly translated post, and regenerate
     * its stylesheet straight away instead of leaving that to the first visitor.
     *
     * Elementor keeps a per-post stylesheet at uploads/elementor/css/post-N.css
     * and builds it lazily on render. Translating a page invalidates it (the
     * markup changed), so it has to go — but until someone loads the page there
     * is no file for the <link> the page emits, and whoever arrives first sees
     * the page unstyled. On a translated site that first visitor is usually a
     * search-engine crawler.
     *
     * update() writes the file synchronously, so the window closes here rather
     * than on someone's screen. It is a no-op for posts Elementor does not own.
     *
     * @param int $post_id Translated post.
     */
    /**
     * Content types whose address (slug) stays the same in every language.
     *
     * For content whose slug is a name — a hotel, a product reference, a
     * person — a translated address is a different name in each language and
     * search engines no longer match it with the original. Chosen in the
     * settings; empty by default, so nothing changes unless asked.
     */
    public static function keeps_original_slug( string $post_type ): bool {
        $settings = get_option( 'transleti_settings', [] );
        $keep     = ( is_array( $settings ) && is_array( $settings['keep_original_slugs'] ?? null ) ) ? $settings['keep_original_slugs'] : [];
        return '' !== $post_type && in_array( $post_type, $keep, true );
    }

    public static function refresh_elementor_cache( int $post_id ): void {
        if ( $post_id <= 0 ) {
            return;
        }

        delete_post_meta( $post_id, '_elementor_element_cache' );
        delete_post_meta( $post_id, '_elementor_css' );
        delete_post_meta( $post_id, '_elementor_page_assets' );

        $css = WP_CONTENT_DIR . '/uploads/elementor/css/post-' . $post_id . '.css';
        if ( file_exists( $css ) ) {
            wp_delete_file( $css );
        }

        // Drop the document Elementor may hold in memory for this request, so the
        // regeneration below reads the translated content and not the stale copy.
        if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->documents ) ) {
            \Elementor\Plugin::$instance->documents->get( $post_id, false );
        }

        clean_post_cache( $post_id );

        // Pre-warm. Wrapped because it renders the document: a broken third-party
        // widget must not take down the translation run that called us.
        if ( class_exists( '\Elementor\Core\Files\CSS\Post' ) ) {
            try {
                ( new \Elementor\Core\Files\CSS\Post( $post_id ) )->update();
            } catch ( \Throwable $e ) {
                transleti_log( '[Transleti] Elementor CSS pre-warm failed for #' . $post_id . ': ' . $e->getMessage() );
            }
        }
    }

    /**
     * Form shortcodes we can remap, as `shortcode tag => form post type`.
     *
     * Only plugins that store each form as a post are listed: the remap works by
     * swapping one post ID for its translation, so a plugin keeping its forms in
     * custom tables (Gravity Forms, Fluent Forms, Ninja Forms, Formidable) cannot
     * be handled this way and is deliberately absent.
     *
     * This map is the single source of truth — adding an entry both enables the
     * remap and makes the post type translatable in WPML (see
     * ensure_form_cpts_translatable()).
     *
     * @return array<string,string>
     */
    public static function form_shortcode_map(): array {
        /**
         * Filter: form shortcodes to remap to the current language.
         *
         * @param array<string,string> $map Shortcode tag => form post type.
         */
        return (array) apply_filters( 'transleti_form_shortcodes', [
            'sureforms'       => 'sureforms_form',
            'wpforms'         => 'wpforms',
            'contact-form-7'  => 'wpcf7_contact_form',
            'forminator_form' => 'forminator_forms',
            'everest_form'    => 'everest_form',
        ] );
    }

    /**
     * Translate user-facing text that a form plugin keeps in post meta rather than
     * in the content — the submit button label, the thank-you message and friends.
     *
     * Both connector modes copy meta verbatim onto the translated form, so without
     * this a fully translated form still showed an English "Send" on its button.
     *
     * Restricted to form post types and to keys whose NAME says they hold text.
     * That is deliberate: the very same SureForms form also stores `max-content`,
     * `left`, `message` and `none` in meta — all configuration that happens to look
     * like words. A "does the value look like text?" heuristic translates those and
     * breaks the form, so the rule is the key, never the value.
     *
     * @param object $api       Engine adapter exposing translate_batch().
     * @param int    $source_id Source form post.
     * @param int    $target_id Translated form post.
     * @param string $src       Source language code.
     * @param string $tgt       Target language code.
     */
    public static function translate_form_settings_meta( $api, int $source_id, int $target_id, string $src, string $tgt ): void {
        if ( ! is_object( $api ) || ! method_exists( $api, 'translate_batch' ) ) {
            return;
        }
        if ( ! in_array( get_post_type( $source_id ), self::form_post_types(), true ) ) {
            return;
        }

        /**
         * Filter: meta-key suffixes that mark a value as reader-facing text.
         *
         * @param string[] $suffixes
         */
        $suffixes = (array) apply_filters( 'transleti_text_meta_suffixes', [
            '_text', '_message', '_msg', '_label', '_placeholder', '_heading',
        ] );

        $todo = [];
        foreach ( (array) get_post_meta( $source_id ) as $key => $values ) {
            $value = maybe_unserialize( $values[0] ?? '' );
            if ( ! is_string( $value ) || '' === trim( $value ) || mb_strlen( $value ) > 1000 ) {
                continue;
            }
            foreach ( $suffixes as $suffix ) {
                if ( substr( $key, -strlen( $suffix ) ) === $suffix ) {
                    $todo[ $key ] = $value;
                    break;
                }
            }
        }
        if ( empty( $todo ) ) {
            return;
        }

        $out = $api->translate_batch( $todo, $src, $tgt );
        if ( ! is_array( $out ) ) {
            return;
        }
        foreach ( $todo as $key => $original ) {
            $new = isset( $out[ $key ] ) ? trim( (string) $out[ $key ] ) : '';
            // translate_batch() echoes the original back when the engine dropped a
            // string; the meta is already a verbatim copy, so skip those.
            if ( '' !== $new && $new !== $original ) {
                update_post_meta( $target_id, $key, $new );
            }
        }
    }

    /**
     * The form post types, derived from form_shortcode_map() so that registering a
     * shortcode also makes its post type translatable and its settings meta (submit
     * button label, confirmation message, …) eligible for translation.
     *
     * @return string[]
     */
    public static function form_post_types(): array {
        /**
         * Filter: post types that hold user-built forms.
         *
         * @param string[] $types
         */
        return array_values( array_unique( (array) apply_filters(
            'transleti_form_post_types',
            array_values( self::form_shortcode_map() )
        ) ) );
    }

    /**
     * Filter for `do_shortcode_tag`: when a form shortcode renders, re-render it
     * with the current language's translated form.
     *
     * These plugins call shortcode_atts() without passing the shortcode name, so
     * the `shortcode_atts_*` filter never fires — intercepting the rendered tag is
     * the reliable hook.
     *
     * @param string $output Rendered shortcode output.
     * @param string $tag    Shortcode name.
     * @param array  $attr   Shortcode attributes.
     * @return string
     */
    public function remap_form_shortcode( $output, $tag = '', $attr = [] ) {
        $map = self::form_shortcode_map();
        if ( ! isset( $map[ $tag ] ) || ! is_array( $attr ) || empty( $attr['id'] ) ) {
            return $output;
        }

        $cpt  = $map[ $tag ];
        $orig = self::resolve_form_id( $attr['id'], $cpt );
        if ( ! $orig ) {
            return $output;
        }

        if ( Transleti_Mode::detector()->is_polylang() ) {
            // pll_get_post() returns the form for the language being rendered, or
            // null/false when that language has no copy yet.
            $tid = function_exists( 'pll_get_post' ) ? pll_get_post( $orig ) : 0;
        } else {
            $tid = apply_filters( 'wpml_object_id', $orig, $cpt, true );
        }
        $tid = (int) $tid;

        if ( ! $tid || $tid === $orig ) {
            return $output;
        }

        // Belt and braces against a mapping that points back at itself through a
        // third form: the re-rendered tag carries the current-language ID, so the
        // second pass normally resolves to itself and stops, but a broken
        // translation group must not spin the renderer.
        static $active = [];
        $fuse = $tag . ':' . $orig;
        if ( isset( $active[ $fuse ] ) ) {
            return $output;
        }
        $active[ $fuse ] = true;

        $rebuilt = '[' . $tag;
        foreach ( $attr as $key => $value ) {
            if ( is_int( $key ) ) {
                $rebuilt .= ' ' . (string) $value;
                continue;
            }
            $value    = ( 'id' === $key ) ? (string) $tid : (string) $value;
            $rebuilt .= ' ' . $key . '="' . esc_attr( $value ) . '"';
        }
        $rebuilt .= ']';

        $rendered = do_shortcode( $rebuilt );
        unset( $active[ $fuse ] );

        return $rendered;
    }

    /**
     * Turn a form shortcode's `id` attribute into a post ID.
     *
     * Contact Form 7 5.8+ writes a hash instead of the numeric ID
     * (`[contact-form-7 id="a1b2c3d" …]`) and keeps it in the `_hash` meta, so a
     * non-numeric id is looked up there before giving up.
     *
     * @param mixed  $raw Raw `id` attribute.
     * @param string $cpt Form post type.
     * @return int Post ID, or 0 when it cannot be resolved.
     */
    private static function resolve_form_id( $raw, string $cpt ): int {
        $raw = is_scalar( $raw ) ? (string) $raw : '';
        if ( '' === $raw ) {
            return 0;
        }
        if ( ctype_digit( $raw ) ) {
            return (int) $raw;
        }

        static $hashes = [];
        $key = $cpt . ':' . $raw;
        if ( isset( $hashes[ $key ] ) ) {
            return $hashes[ $key ];
        }

        $found = get_posts( [
            'post_type'        => $cpt,
            'post_status'      => 'any',
            'numberposts'      => 1,
            'fields'           => 'ids',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Contact Form 7 keeps the form hash only in this meta; one lookup per form, cached above.
            'meta_key'         => '_hash',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Contact Form 7 keeps the form hash only in this meta; one lookup per form, cached above.
            'meta_value'       => $raw,
            // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- the form must be found whatever language it is assigned to.
            'suppress_filters' => true,
            'no_found_rows'    => true,
        ] );

        $hashes[ $key ] = empty( $found ) ? 0 : (int) $found[0];
        return $hashes[ $key ];
    }

    /**
     * Bring the schema in sync with the running plugin version.
     */
    private function maybe_run_db_migrations(): void {
        $stored = (string) get_option( 'transleti_version', '' );
        if ( $stored === TRANSLETI_VERSION ) {
            return;
        }

        Transleti_Activator::create_image_translations_table();
        Transleti_Activator::add_attempts_column_to_gettext_tables();
        Transleti_Activator::add_attempts_column_to_dictionary_tables();
        Transleti_Activator::add_last_public_column_to_gettext_tables();
        Transleti_Activator::requeue_failed_translations();
        Transleti_Activator::create_premium_queue_table();
        Transleti_Activator::add_chunk_columns_to_premium_queue();
        Transleti_Activator::add_translated_column_to_premium_queue();
        Transleti_Activator::dedupe_translation_tables();
        Transleti_Activator::purge_cross_language_pollution();

        update_option( 'transleti_version', TRANSLETI_VERSION );
    }

    /**
     * Get a component by name, with lazy instantiation for heavy components.
     */
    public function get_component( string $name ): ?object {
        if ( isset( $this->components[ $name ] ) ) {
            return $this->components[ $name ];
        }

        // Lazy-create heavy frontend components only when requested
        $lazy_map = [
            'translation_render'  => 'Transleti_Translation_Render',
            'gettext_manager'     => 'Transleti_Gettext_Manager',
            'translation_editor'  => 'Transleti_Translation_Editor',
            'seo_pack'            => 'Transleti_Seo_Pack',
            'seo_gate'            => 'Transleti_Seo_Gate',
            'menu_translator'     => 'Transleti_Menu_Translator',
            'machine_translator'  => 'Transleti_Machine_Translator',
            'wc_compat'           => 'Transleti_WC_Compat',
            'term_translator'     => 'Transleti_Term_Translator',
        ];

        if ( isset( $lazy_map[ $name ] ) && class_exists( $lazy_map[ $name ] ) ) {
            $this->components[ $name ] = new $lazy_map[ $name ]( $this->settings );
            return $this->components[ $name ];
        }

        return null;
    }

    /**
     * Register global hooks.
     */
    /**
     * "Test connection" button on the settings screen.
     *
     * Registered from BOTH register_hooks() and register_connector_hooks(): the
     * button is shown in every mode, and connector mode still talks to the same
     * translation server, so the test is just as meaningful there. It used to be
     * registered only on the standalone path, which returns early for connectors —
     * so on a WPML/Polylang/TranslatePress site admin-ajax had no handler, replied
     * "0" with HTTP 400, and jQuery reported it as "Connection error." The button
     * looked broken while the server was perfectly reachable (verified: the same
     * request from the same site returns HTTP 200).
     */
    private function register_test_connection_ajax(): void {
        add_action( 'wp_ajax_transleti_test_connection', function () {
            check_ajax_referer( 'transleti_test_translate', 'nonce' );
            if ( ! current_user_can( 'manage_options' ) ) {
                wp_send_json_error( __( 'Unauthorized', 'transleti-translator' ) );
            }
            $url = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : '';
            if ( empty( $url ) ) {
                wp_send_json_error( __( 'No URL provided', 'transleti-translator' ) );
            }
            $response = wp_remote_get( rtrim( $url, '/' ) . '/languages', [
                'timeout'   => 8,
                'sslverify' => false,
            ] );
            if ( is_wp_error( $response ) ) {
                $msg = $response->get_error_message();
                // Translate common cURL timeout/connection messages into
                // actionable advice. The raw "Operation timed out after
                // 8001 ms" is useless to non-technical users.
                if ( stripos( $msg, 'timed out' ) !== false || stripos( $msg, 'timeout' ) !== false ) {
                    $msg = __( 'Server did not respond. Check the URL is correct and the translation server is running.', 'transleti-translator' );
                } elseif ( stripos( $msg, 'could not resolve' ) !== false || stripos( $msg, 'name or service' ) !== false ) {
                    $msg = __( 'Could not resolve hostname. Check the URL is correct.', 'transleti-translator' );
                }
                wp_send_json_error( $msg );
            }
            $code = wp_remote_retrieve_response_code( $response );
            if ( $code !== 200 ) {
                wp_send_json_error( sprintf(
                    /* translators: %d: HTTP status code returned by the LibreTranslate server. */
                    __( 'Server returned HTTP %d.', 'transleti-translator' ),
                    $code
                ) );
            }
            $body = json_decode( wp_remote_retrieve_body( $response ), true );
            if ( is_array( $body ) ) {
                wp_send_json_success( [ 'languages' => count( $body ) ] );
            }
            wp_send_json_error( __( 'Invalid response from server', 'transleti-translator' ) );
        } );
    }

    /**
     * Let `translate="no"` survive being saved into post content.
     *
     * WHY THIS IS NEEDED, and it took an end-to-end test to find it. We honour
     * `translate="no"` when rendering — but WordPress never let it get that far.
     * `wp_kses()` drops any attribute not on its allow-list, and `translate` is
     * not on it. So an author who marks a licence number the standard way saves
     * the page and the marker is silently gone:
     *
     *   escrito:  <span translate="no">ESFCTU-0000290…</span>
     *   guardado: <span>ESFCTU-0000290…</span>
     *
     * Nothing warns them. The text then gets translated, and the only clue is a
     * wrong number on the published page. `class="notranslate"` survived because
     * `class` is allowed — which is why the older Google convention appeared to
     * work while the standard one did not.
     *
     * ADDED FOR EVERY ELEMENT, on purpose: the marker is meaningful on any tag
     * that can hold text, and guessing a subset would just move the trap. It is
     * safe to allow — a global HTML attribute that carries no URL and no script,
     * so it cannot be used to smuggle anything past kses.
     *
     * @param array  $tags    Allowed tags and their attributes.
     * @param string $context The kses context.
     * @return array
     */
    public function allow_translate_attribute( $tags, $context = '' ) {
        // Only where prose lives. `pre_user_description` and friends are plain
        // text, and adding attributes there would be meaningless.
        if ( ! in_array( $context, [ 'post', 'entry' ], true ) ) {
            return $tags;
        }

        if ( ! is_array( $tags ) ) {
            return $tags;
        }

        foreach ( $tags as $etiqueta => $atributos ) {
            if ( is_array( $atributos ) ) {
                $tags[ $etiqueta ]['translate'] = true;
            }
        }

        return $tags;
    }

    private function register_hooks(): void {
        // Let `translate="no"` survive being saved. This one is registered BEFORE
        // the connector-mode early return on purpose: it is not a translation
        // hook, it is what makes the marker usable at all, and a site marks its
        // identifiers the same way whichever mode it runs in.
        add_filter( 'wp_kses_allowed_html', [ $this, 'allow_translate_attribute' ], 10, 2 );

        // CONNECTOR MODE (see init_components): register only the connector hook
        // set and return, so none of the standalone frontend/cron/gettext hooks
        // below are ever attached. Inert in production (flag off → standalone).
        if ( Transleti_Mode::is_connector() ) {
            $this->register_connector_hooks();
            return;
        }

        $is_admin = is_admin();
        $is_ajax  = wp_doing_ajax();
        $is_cron  = wp_doing_cron();

        // ---- Always register (admin + frontend + cron) ----

        // Batch translator: cron hook + AJAX controls + cron_schedules
        $batch = $this->get_component( 'batch_translator' );
        $batch->register_hooks();

        // Premium home translation (via the gateway) runs on the
        // same cron tick: submit pending home strings + poll/write finished ones.
        $premium = $this->get_component( 'premium_worker' );
        if ( $premium ) {
            add_action( 'transleti_batch_translate', [ $premium, 'run' ] );
        }

        // Weekly digest cron handler must be hooked in every request because
        // wp-cron fires during a frontend or CLI request, not in admin context.
        add_action( 'transleti_weekly_digest', [ $this->get_component( 'settings' ), 'send_weekly_digest' ] );

        // Lock the WPLANG option to Transleti's default_language so the site
        // locale stays stable for WooCommerce / SEO plugins. pre_option_WPLANG
        // makes get_option() always return the locked value (front-end + cron
        // + REST); pre_update_option_WPLANG rejects writes from the Settings
        // → General form. Per-user admin locale (profile.php) is unaffected
        // because determine_locale() prefers get_user_locale() in admin.
        $settings_component = $this->get_component( 'settings' );
        if ( $settings_component ) {
            add_filter( 'pre_option_WPLANG',        [ $settings_component, 'filter_wplang_option' ] );
            add_filter( 'pre_update_option_WPLANG', [ $settings_component, 'reject_wplang_update' ], 10, 2 );
            add_filter( 'allowed_options',          [ $settings_component, 'strip_wplang_from_allowed_options' ] );
        }

        // Auto-start batch translation when machine translation is enabled (only in admin to save memory)
        if ( is_admin() && ! empty( $this->settings['machine_translation'] ) && $this->settings['machine_translation'] === 'yes' ) {
            add_action( 'admin_init', [ $batch, 'auto_start_if_needed' ], 5 );
        }

        // User roles
        $user_roles = $this->get_component( 'user_roles' );
        $user_roles->register_hooks();

        // Menu translator — register in ALL contexts (admin + frontend) so the
        // "Language Switcher" meta box appears in Appearance > Menus AND the
        // placeholder expands on every page (including the default language).
        // The translation filters inside guard themselves on $transleti_current_language,
        // so registering globally is safe.
        $menu_translator = $this->get_component( 'menu_translator' );
        $menu_translator->register_hooks();

        // Term translator — also registered globally because its hooks span
        // both contexts: created_term / edited_term run in admin (auto-
        // translate on save), term_link / request / get_term run on the
        // frontend (rewrite URLs + names). Each handler bails on contexts
        // where it doesn't apply, so global registration is safe.
        $term_translator = $this->get_component( 'term_translator' );
        if ( $term_translator ) {
            $term_translator->register_hooks();
        }

        // Strip <transleti-gettext> wrappers from outgoing emails (subject + body).
        // Form plugins (WPForms, CF7, Gravity, etc.) call __()/_e() while
        // building the email body — wrappers leak through because emails skip
        // the output buffer that normally unwraps them. Must run BEFORE the
        // WC compat email translator (priority 5) so wrappers don't get fed
        // through LibreTranslate, which corrupts the tag delimiters.
        $gettext_manager_global = $this->get_component( 'gettext_manager' );
        if ( $gettext_manager_global ) {
            add_filter( 'wp_mail', [ $gettext_manager_global, 'filter_wp_mail' ], 1, 1 );
        }

        // WooCommerce compatibility — register everywhere WC may be active:
        // admin (slug migration), AJAX/REST (Store API + classic checkout),
        // cron (transactional emails sent from queued jobs), and frontend
        // (login redirects, order language capture).
        if ( class_exists( 'WooCommerce' ) ) {
            $wc_compat = $this->get_component( 'wc_compat' );
            if ( $wc_compat ) {
                $wc_compat->register_hooks();
            }
        }

        // Plugin settings link on plugins page
        add_filter( 'plugin_action_links_' . TRANSLETI_PLUGIN_BASENAME, function ( $links ) {
            $settings_link = '<a href="' . admin_url( 'admin.php?page=transleti-translator' ) . '">' . __( 'Settings', 'transleti-translator' ) . '</a>';
            array_unshift( $links, $settings_link );
            return $links;
        } );

        // ---- Admin AJAX handlers (register in both admin and AJAX contexts) ----
        add_action( 'wp_ajax_transleti_send_diagnostic', function () {
            check_ajax_referer( 'transleti_send_diagnostic', 'nonce' );
            if ( ! current_user_can( 'manage_options' ) ) {
                wp_send_json_error( [ 'message' => __( 'Unauthorized', 'transleti-translator' ) ] );
            }

            $note    = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
            $inspect = isset( $_POST['inspect_post'] ) ? sanitize_text_field( wp_unslash( $_POST['inspect_post'] ) ) : '';
            $report  = Transleti_Diagnostic_Report::collect( $note, $inspect );

            // Optional reply address, typed (or left pre-filled) by the admin in
            // the Support tab. Only a valid address is sent; empty means none.
            $email = isset( $_POST['contact_email'] ) ? sanitize_email( wp_unslash( $_POST['contact_email'] ) ) : '';
            if ( '' !== $email && is_email( $email ) ) {
                $report['contact_email'] = $email;
            }

            $opts    = get_option( 'transleti_settings', [] );
            $api_key = is_array( $opts ) && ! empty( $opts['api_key'] ) ? (string) $opts['api_key'] : '';

            $response = wp_remote_post( 'https://api.transleti.com/v1/diagnostic/submit', [
                'timeout'   => 30,
                'headers'   => [ 'Content-Type' => 'application/json' ],
                'sslverify' => false,
                'body'      => wp_json_encode( [
                    'api_key' => $api_key,
			// get_option('home') and NOT home_url(). On a translated site home_url()
			// is FILTERED and returns the language-prefixed root — measured live:
			// http://site.com/en_us instead of https://site.com. The site was
			// identifying itself to the gateway under a URL that does not exist,
			// which breaks both the diagnostic report and the cron service.
                    'domain'  => get_option( 'home' ),
                    'report'  => $report,
                ] ),
            ] );

            if ( is_wp_error( $response ) ) {
                wp_send_json_error( [ 'message' => $response->get_error_message() ] );
            }

            $code = wp_remote_retrieve_response_code( $response );
            $body = json_decode( wp_remote_retrieve_body( $response ), true );

            if ( $code === 200 && is_array( $body ) && ! empty( $body['received'] ) ) {
                wp_send_json_success( [
                    'message'   => __( 'Diagnostic report sent successfully. Our team will review it.', 'transleti-translator' ),
                    'report_id' => isset( $body['report_id'] ) ? (string) $body['report_id'] : '',
                ] );
            }

            $err = is_array( $body ) && isset( $body['error'] )
                ? (string) $body['error']
                : sprintf( /* translators: %d: HTTP status code */ __( 'Gateway returned HTTP %d', 'transleti-translator' ), $code );
            wp_send_json_error( [ 'message' => $err ] );
        } );

        $this->register_test_connection_ajax();

        // Un paso de la limpieza de ecos congelados por cada carga del
        // escritorio, hasta que termine. NO va en maybe_run_db_migrations()
        // porque ese metodo actualiza la version al acabar y no vuelve a
        // ejecutarse: una migracion cortada por tiempo se quedaria a medias
        // para siempre. Aqui se reintenta hasta completarse y luego la propia
        // opcion la desactiva sola.
        if ( $is_admin && ! get_option( 'transleti_echoes_unfrozen' ) ) {
            add_action( 'admin_init', array( 'Transleti_Activator', 'unfreeze_echo_translations' ) );
        }

        // Misma disciplina para las traducciones premium invisibles: en trozos,
        // desde el escritorio, y reanudando hasta que termine. NO en el arranque
        // del plugin — una migracion que recorre todas las tablas de golpe al
        // actualizar es exactamente lo que tumba un servidor.
        if ( $is_admin && ! get_option( 'transleti_premium_status_fixed' ) ) {
            add_action( 'admin_init', array( 'Transleti_Activator', 'restore_invisible_premium' ) );
        }

        // ---- Admin-only hooks (page rendering, not AJAX) ----
        if ( $is_admin && ! $is_ajax ) {
            $settings = $this->get_component( 'settings' );
            add_action( 'admin_menu', [ $settings, 'register_menu_page' ] );
            add_action( 'admin_init', [ $settings, 'register_setting' ] );
            add_action( 'admin_enqueue_scripts', [ $settings, 'enqueue_admin_scripts' ] );
            add_action( 'admin_enqueue_scripts', [ $settings, 'enqueue_menu_icon_css' ] );
            add_action( 'admin_notices', [ $settings, 'render_api_error_notice' ] );
            add_action( 'admin_notices', [ $settings, 'render_stuck_posts_notice' ] );
            add_action( 'admin_notices', [ $settings, 'render_wplang_lock_notice' ] );

            // Schedule the weekly digest if not already scheduled. We do this
            // lazily in admin context rather than on activation so existing
            // installs that miss the activation hook (e.g. upgraded via FTP)
            // still pick up the schedule.
            if ( ! wp_next_scheduled( 'transleti_weekly_digest' ) ) {
                wp_schedule_event( time() + DAY_IN_SECONDS, 'weekly', 'transleti_weekly_digest' );
            }

            $string_manager = $this->get_component( 'string_manager' );
            $string_manager->register_hooks();

            Transleti_Image_Translation::register_admin_hooks();

            return; // No frontend hooks needed in admin
        }

        // ---- AJAX hooks ----
        if ( $is_ajax ) {
            $editor_api = $this->get_component( 'editor_api' );
            if ( $editor_api ) {
                $editor_api->register_hooks();
            }

            // String manager's AJAX handlers (inline save, bulk translate, export)
            $string_manager_ajax = $this->get_component( 'string_manager' );
            if ( $string_manager_ajax ) {
                $string_manager_ajax->register_hooks();
            }

            // Translate responses to admin-ajax.php requests that originated
            // on a translated frontend page (e.g. HivePress filters, WC
            // mini-cart, comment replies). Runs on 'init' so the buffer wraps
            // the full ajax handler output.
            $render = $this->get_component( 'translation_render' );
            if ( $render ) {
                add_action( 'init', [ $render, 'start_ajax_output_buffer' ], 0 );
            }

            return; // No other frontend hooks needed in AJAX
        }

        // ---- Cron: skip frontend hooks ----
        if ( $is_cron ) {
            return;
        }

        // ---- Frontend-only hooks (below this line) ----

        // Strip language prefix from URL before WP parses the request
        $url_converter = $this->get_component( 'url_converter' );
        $url_converter->strip_lang_prefix_from_request();

        // Check if we're on a translated (non-default) language.
        // After strip_lang_prefix_from_request(), $transleti_current_language is set
        // only if a language prefix was found. If null, we're on default.
        global $transleti_current_language;
        $is_translated = ! empty( $transleti_current_language ) && $transleti_current_language !== $this->settings['default_language'];

        // Lightweight hooks — always register on frontend (minimal overhead)
        add_action( 'template_redirect', [ $url_converter, 'maybe_redirect' ], 1 );

        // Never let the language leak into .htaccess. See
        // strip_language_from_rewrite_rules() — a poisoned RewriteBase 404s the
        // entire site and does it silently.
        add_filter( 'mod_rewrite_rules', [ $url_converter, 'strip_language_from_rewrite_rules' ] );


        // Prevent WordPress canonical redirect loop when we've stripped language prefix from homepage
        add_filter( 'redirect_canonical', [ $url_converter, 'prevent_canonical_redirect_for_homepage' ] );

        // Language switcher (always visible)
        $switcher = $this->get_component( 'language_switcher' );
        add_shortcode( 'transleti-switcher', [ $switcher, 'shortcode_output' ] );
        add_action( 'wp_footer', [ $switcher, 'floater_output' ] );
        add_action( 'wp_enqueue_scripts', [ $switcher, 'enqueue_scripts' ] );

        // hreflang tags (always in <head>)
        if ( $this->settings['seo_hreflang'] === 'yes' ) {
            add_action( 'wp_head', [ $url_converter, 'add_hreflang_to_head' ] );
        }

        // Non-Latin webfont: keep translated text readable when the theme font
        // lacks glyphs for the current script (Devanagari, CJK, Arabic, ...).
        add_action( 'wp_head', [ 'Transleti_Webfonts', 'render_head' ], 6 );

        // Language detection (browser redirect — only for default lang visitors)
        $detection = $this->get_component( 'language_detection' );
        $detection->register_hooks();

        // Rewrite home_url() to include language prefix.
        // Also needed on the default language when "subdirectory for default" is enabled,
        // so menus/widgets/theme links include the /{slug}/ prefix.
        $needs_home_url_filter = ! empty( $transleti_current_language ) && (
            $transleti_current_language !== $this->settings['default_language']
            || ( $this->settings['add_subdirectory_to_default'] ?? 'no' ) === 'yes'
        );
        if ( $needs_home_url_filter ) {
            add_filter( 'home_url', [ $url_converter, 'add_language_to_home_url' ], 1, 4 );

            // Suppress home_url language prefix during WP::parse_request so
            // WP doesn't strip the language slug from the canonical permalink
            // (e.g. lang "fr" stripped from start of "free-translation-..." slug).
            add_filter( 'do_parse_request', [ $url_converter, 'mark_parse_request_start' ] );
            add_action( 'parse_request',    [ $url_converter, 'mark_parse_request_end' ] );
        }

        // Sitemap hreflang must register on EVERY frontend request — Google
        // fetches /sitemaps.xml in the default-language context, so the
        // hreflang filters need to run there too (not only on /{lang}/ URLs).
        // Lightweight: just adds <xhtml:link> entries to existing sitemap XML.
        $seo_pack_global = $this->get_component( 'seo_pack' );
        if ( $seo_pack_global ) {
            $seo_pack_global->register_sitemap_hooks();
        }

        // Translation editor — register globally so the admin-bar button and
        // ?transleti-edit=true work everywhere (wp-admin pages, default-language
        // frontend, settings panel button). The editor's own hooks are inert
        // until the query param is set, so this has no overhead.
        $editor_global = $this->get_component( 'translation_editor' );
        if ( $editor_global ) {
            $editor_global->register_hooks();
        }

        // ---- Heavy hooks — ONLY on translated language pages ----
        // These add significant overhead (gettext filters, output buffer,
        // DOMDocument parsing, menu translation) so skip on default language.
        if ( ! $is_translated ) {
            return;
        }

        // Set WordPress locale to the TARGET language (es_ES on /es/, fr_FR on
        // /fr/, etc.) so `<html lang>`, og:locale, dc.language, date/number
        // formatting, WC login redirect and the _wp_http_referer field reflect
        // the visitor's actual language. This mirrors what TranslatePress and
        // WPML do. Native Spanish MO files loaded by core/WC/themes are still
        // intercepted by the gettext wrappers below, so our dictionary stays
        // authoritative for strings we have translated ourselves.
        add_filter( 'determine_locale', [ $this, 'force_target_locale' ], PHP_INT_MAX );
        add_filter( 'locale',           [ $this, 'force_target_locale' ], PHP_INT_MAX );

        // Output buffer translation (DOMDocument parsing — memory intensive)
        $render = $this->get_component( 'translation_render' );
        add_action( 'template_redirect', [ $render, 'start_output_buffer' ], 0 );

        // Gettext interception — staged like TranslatePress:
        //   1. WC-only filter at wp_loaded @19 (catches WooCommerce strings
        //      that render before wp_head: ajax cart, mini-cart fragments,
        //      account dashboard — all the things that fire early).
        //   2. General filter at wp_head @100 (every other __() / _e() call).
        //   3. Wrapper-stripping filters on sanitize_title / esc_url / date_i18n
        //      so markers never reach URL slugs, escaped URLs, or date formats.
        $gettext = $this->get_component( 'gettext_manager' );
        $this->initialize_gettext_processing( $gettext );

        // SEO Pack (slug translation)
        $seo_pack = $this->get_component( 'seo_pack' );
        $seo_pack->register_hooks();

        // SEO Gate — 503 for untranslated singulars, pre_get_posts filter for
        // archives. Must run before translation_render's output buffer so the
        // gate can clean buffers and exit cleanly.
        $seo_gate = $this->get_component( 'seo_gate' );
        $seo_gate->register_hooks();
    }

    /**
     * Filter callback for `determine_locale` / `locale`.
     * Returns the current visitor's target language (from $transleti_current_language, set by
     * the URL converter) so WP core, WC, themes and plugins render in the
     * visitor's actual locale. Only registered on translated frontend requests,
     * so admin UI and cron keep their real locale.
     */
    public function force_target_locale( $locale ) {
        global $transleti_current_language;
        return ! empty( $transleti_current_language ) ? $transleti_current_language : $locale;
    }

    /**
     * Stage the gettext filters like TranslatePress:
     *   - Strip wrappers from sanitize_title / esc_url / date_i18n (always).
     *   - If WooCommerce is active, register WC-only gettext filters on
     *     wp_loaded @19 so strings rendered before wp_head get wrapped.
     *   - Register the full gettext filters on wp_head @100 (or
     *     template_redirect @10 for block themes, which skip wp_head).
     *   - When the full filter registers, remove the WC-only one to avoid
     *     running the filter twice on every WC string.
     */
    private function initialize_gettext_processing( Transleti_Gettext_Manager $gettext ): void {
        // Wrapper-stripping filters — always on, cheap, protect WP core output.
        add_filter( 'sanitize_title', [ $gettext, 'filter_sanitize_title' ], 1, 3 );
        add_filter( 'clean_url',      [ $gettext, 'filter_clean_url' ], 1, 3 );
        add_filter( 'date_i18n',      [ $gettext, 'filter_date_i18n_format' ], 1, 1 );

        if ( class_exists( 'WooCommerce' ) ) {
            add_action( 'wp_loaded', function () use ( $gettext ) {
                add_filter( 'gettext',               [ $gettext, 'process_gettext_wc' ], 10, 3 );
                add_filter( 'gettext_with_context',  [ $gettext, 'process_gettext_with_context_wc' ], 10, 4 );
                add_filter( 'ngettext',              [ $gettext, 'process_ngettext_wc' ], 10, 5 );
            }, 19 );
        }

        $register_full_filters = function () use ( $gettext ) {
            if ( class_exists( 'WooCommerce' ) ) {
                remove_filter( 'gettext',              [ $gettext, 'process_gettext_wc' ], 10 );
                remove_filter( 'gettext_with_context', [ $gettext, 'process_gettext_with_context_wc' ], 10 );
                remove_filter( 'ngettext',             [ $gettext, 'process_ngettext_wc' ], 10 );
            }
            add_filter( 'gettext',              [ $gettext, 'process_gettext' ], 10, 3 );
            add_filter( 'gettext_with_context', [ $gettext, 'process_gettext_with_context' ], 10, 4 );
            add_filter( 'ngettext',             [ $gettext, 'process_ngettext' ], 10, 5 );
        };

        // Register as soon as the output buffer exists, not on wp_head.
        //
        // The buffer opens on template_redirect priority 0, so with the old
        // wp_head@100 registration everything emitted in between — the whole
        // <head>, the <title>, the meta description, and any theme string that
        // renders early — reached the captured buffer WITHOUT the wrapper. The
        // DOM pass then had no way to tell that text came from gettext and filed
        // it as a brand-new source string: that is how the theme's own Spanish
        // "Saltar al contenido" got registered as an original and translated a
        // second time into "Ir al contenido".
        //
        // Registering earlier is safe by construction: resolve() only wraps when
        // $GLOBALS['transleti_output_buffer_started'] is set, and that buffer is
        // never opened for the default language, so nothing outside a buffer we
        // control can ever receive a marker. The cost is that the filter now sees
        // the head strings too — which is the point.
        add_action( 'template_redirect', $register_full_filters, 1 );
    }

    /**
     * Prepend the current language URL slug to a redirect target so WC
     * login/register/logout redirects stay on the translated page.
     */
    public function add_lang_prefix_to_url( $url ) {
        global $transleti_current_language;
        if ( empty( $transleti_current_language ) || $transleti_current_language === $this->settings['default_language'] ) {
            return $url;
        }

        $url_converter = $this->get_component( 'url_converter' );
        if ( ! $url_converter || ! method_exists( $url_converter, 'get_url_for_language' ) ) {
            return $url;
        }

        return $url_converter->get_url_for_language( $transleti_current_language, (string) $url );
    }

}
