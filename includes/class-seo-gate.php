<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// This file makes intentional direct database queries (custom tables and
// performance-sensitive lookups) for which no caching-friendly WordPress API
// fits the plugin's needs. Plugin Check's DirectDatabaseQuery notices are
// acknowledged for the whole file; SQL is still built with $wpdb->prepare().
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * SEO Gate — prevents untranslated content from being served in secondary
 * languages so bots never index English strings on /es/, /fr/, /pt/ etc.
 *
 * Two layers:
 *   1. Singular pages without _transleti_content_hash_{iso} meta → HTTP 503 +
 *      Retry-After + noindex + friendly static page.
 *   2. Archives / home / search / taxonomy → pre_get_posts filters out posts
 *      that don't have the hash meta yet, so listings never show untranslated
 *      titles.
 */
class Transleti_Seo_Gate {

    private array $settings;

    public function __construct( array $settings ) {
        $this->settings = $settings;
    }

    public function register_hooks(): void {
        add_action( 'template_redirect', [ $this, 'maybe_block_untranslated' ], 2 );
        add_action( 'pre_get_posts', [ $this, 'filter_archive_query' ] );
    }

    public function filter_archive_query( \WP_Query $query ): void {
        global $transleti_current_language;

        if ( is_admin() ) {
            return;
        }
        if ( empty( $transleti_current_language ) || $transleti_current_language === $this->settings['default_language'] ) {
            return;
        }
        if ( ! $query->is_main_query() ) {
            return;
        }
        if ( $query->is_singular() ) {
            return;
        }
        if ( $this->is_manual_mode() ) {
            return;
        }

        $storage_key = $this->get_storage_key( $transleti_current_language );
        if ( ! $storage_key ) {
            return;
        }

        $meta_key = '_transleti_content_hash_' . $storage_key;
        $existing = $query->get( 'meta_query' );
        if ( ! is_array( $existing ) ) {
            $existing = [];
        }
        $existing[] = [
            'key'     => $meta_key,
            'compare' => 'EXISTS',
        ];
        $query->set( 'meta_query', $existing );
    }

    public function maybe_block_untranslated(): void {
        global $transleti_current_language;

        if ( is_admin() ) {
            return;
        }
        if ( empty( $transleti_current_language ) || $transleti_current_language === $this->settings['default_language'] ) {
            return;
        }
        if ( $this->should_skip_gate() ) {
            return;
        }

        $storage_key = $this->get_storage_key( $transleti_current_language );
        if ( ! $storage_key ) {
            return;
        }

        if ( is_singular() ) {
            global $post;
            if ( ! $post ) {
                return;
            }
            if ( $this->is_wc_system_page( $post->ID ) ) {
                return;
            }
            if ( ! $this->is_gateable_post_type( $post->post_type ) ) {
                return;
            }
            $hash = get_post_meta( $post->ID, '_transleti_content_hash_' . $storage_key, true );
            if ( ! empty( $hash ) ) {
                return;
            }
            $this->render_pending_page( $post, $transleti_current_language, $this->settings['default_language'] );
            exit;
        }

        // Non-singular routes (home, archives, search, taxonomy): gate when
        // the language has no translated posts yet so visitors don't see
        // English chrome (titles, menus, footer) before the dictionary has
        // been drained for this language.
        if ( is_home() || is_front_page() || is_archive() || is_search() ) {
            if ( ! $this->language_has_translations( $storage_key ) ) {
                $this->render_pending_page( null, $transleti_current_language, $this->settings['default_language'] );
                exit;
            }
            // Premium engine out of credit: hold the HOME at the pending page rather
            // than serve a lower-quality machine fallback. Self-healing — the flag is
            // a 2h transient the next successful premium submit clears, and the page
            // serves normally again as soon as the home's premium strings complete.
            // Guarded by the transient first, so there is zero added cost in normal
            // operation (the COUNT runs only while a billing hold is active).
            if ( is_front_page()
                && get_transient( 'transleti_premium_billing_blocked' )
                && $this->home_premium_pending( $storage_key ) ) {
                $this->render_pending_page( null, $transleti_current_language, $this->settings['default_language'] );
                exit;
            }
        }
    }

    /**
     * Are there premium home strings still awaiting translation for this language?
     * Only consulted while a billing hold is active (see maybe_block_untranslated),
     * so the COUNT is off the hot path. Cached 60s so a recharge lifts the gate
     * promptly without re-counting on every home hit.
     */
    private function home_premium_pending( string $iso ): bool {
        $cache_key = 'transleti_home_prem_pending_' . $iso;
        $cached    = wp_cache_get( $cache_key, 'transleti' );
        if ( $cached !== false ) {
            return $cached === '1';
        }

        global $wpdb;
        $table = $wpdb->prefix . 'transleti_premium_queue';
        // Existence probe, result cached below; $table is an internal fixed name; $iso is bound.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $exists = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT 1 FROM `{$table}` WHERE lang = %s AND status IN ( 0, 1 ) LIMIT 1", // 0=pending, 1=submitted
                $iso
            )
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter

        $result = ! empty( $exists );
        wp_cache_set( $cache_key, $result ? '1' : '0', 'transleti', MINUTE_IN_SECONDS );
        return $result;
    }

    private function language_has_translations( string $iso ): bool {
        $cache_key = 'transleti_lang_has_trans_' . $iso;
        $cached    = wp_cache_get( $cache_key, 'transleti' );
        if ( $cached !== false ) {
            return $cached === '1';
        }

        global $wpdb;
        // Existence probe by plugin-specific meta_key on core postmeta. WP_Query
        // would load full post objects per call on every front-of-archive hit;
        // a one-row LIMIT probe via $wpdb->prepare() is the only sub-millisecond
        // option. Result cached for 5 minutes (above) so repeat probes within a
        // batch cron window are served from cache.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- justified above; caching handled.
        $exists = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT 1",
                '_transleti_content_hash_' . $iso
            )
        );

        $result = ! empty( $exists );
        wp_cache_set( $cache_key, $result ? '1' : '0', 'transleti', 5 * MINUTE_IN_SECONDS );
        return $result;
    }

    private function render_pending_page( ?\WP_Post $post, string $current_lang, string $default_lang ): void {
        // Ask the caches to skip this page BEFORE tearing the buffers down.
        // Closing a cache plugin's output buffer makes it finalise its caching
        // decision there and then; asked for afterwards, the answer arrives too
        // late and the 503 gets stored. Reproduced live on LiteSpeed, where the
        // pending page came back "public, max-age=3600" and then served as a hit.
        self::mark_pending_page_uncacheable();

        while ( ob_get_level() > 0 ) {
            ob_end_clean();
        }
        $this->send_pending_headers();
        // build_pending_page() returns a complete HTML document whose every dynamic
        // value is escaped at build time (esc_html()/esc_attr()); running the whole
        // document through an escaper here would corrupt the markup.
        echo $this->build_pending_page( $post, $current_lang, $default_lang ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    }

    /**
     * Emit the 503 pending-page response headers. Public so the render layer
     * (which detects an untranslated <title> mid-output-buffer) reuses the exact
     * same headers instead of duplicating them.
     */
    public function send_pending_headers(): void {
        status_header( 503 );
        header( 'Retry-After: 3600' );
        header( 'Content-Type: text/html; charset=utf-8' );
        header( 'X-Robots-Tag: noindex, nofollow' );

        self::mark_pending_page_uncacheable();
    }

    /**
     * Keep the "translation pending" page out of every cache layer.
     *
     * Static and public on purpose: the SAME page is served by four routes — this
     * gate in standalone mode, the shared WPML renderer (used by both the WPML and
     * the Polylang connector) and the TranslatePress listings gate. Only standalone
     * had these headers, so on a connector site with a cache the pending page could
     * be stored and served to everyone. Keeping one copy here means the three
     * connector routes cannot drift away from it again.
     *
     * Most caching plugins skip non-200 responses, so a 503 is usually safe — but
     * "usually" is not good enough. If any layer did store it, the visitor would be
     * shown "translation in progress" for as long as that entry lived, even after
     * the translation was finished and the real page was ready. The page is by
     * definition temporary, so say so explicitly rather than relying on defaults.
     */
    public static function mark_pending_page_uncacheable(): void {
        // These three constants are a long-standing convention of the WordPress
        // caching ecosystem, not names this plugin owns: W3 Total Cache, WP Super
        // Cache, LiteSpeed, WP Rocket and others all look for these exact spellings.
        // Prefixing them, as the sniff suggests, would mean no cache plugin ever
        // sees them and the pending page would be stored — the bug this method
        // exists to prevent.
        if ( ! defined( 'DONOTCACHEPAGE' ) ) {
            define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Ecosystem-wide constant read by third-party cache plugins.
        }
        if ( ! defined( 'DONOTCACHEOBJECT' ) ) {
            define( 'DONOTCACHEOBJECT', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Ecosystem-wide constant read by third-party cache plugins.
        }
        if ( ! defined( 'DONOTCACHEDB' ) ) {
            define( 'DONOTCACHEDB', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Ecosystem-wide constant read by third-party cache plugins.
        }

        if ( ! headers_sent() ) {
            header( 'Cache-Control: no-cache, no-store, must-revalidate, max-age=0' );
            header( 'Pragma: no-cache' );
        }

        // LiteSpeed and WP Rocket also listen on their own hooks; firing them is
        // cheap and covers setups where the constants alone are not honoured.
        // Both are those plugins' public API and must be called by their exact,
        // unprefixed names — they are not hooks this plugin defines.
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache plugin hook.
        do_action( 'litespeed_control_set_nocache', 'Transleti: translation pending' );
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WP Rocket plugin hook.
        do_action( 'wp_rocket_no_cache' );
    }

    /**
     * Whether the current request is one the gate protects: secondary language,
     * not a skip case (CLI/AJAX/POST/editor/localhost/batch), and either a
     * singular non-WC/non-template page or a home/archive/search route. The
     * render layer calls this to decide whether an untranslated <title> should
     * convert the response into the 503 pending page.
     */
    public function is_gateable_request(): bool {
        global $transleti_current_language;
        if ( is_admin() ) {
            return false;
        }
        if ( empty( $transleti_current_language ) || $transleti_current_language === $this->settings['default_language'] ) {
            return false;
        }
        if ( $this->should_skip_gate() ) {
            return false;
        }
        if ( is_singular() ) {
            global $post;
            if ( ! $post ) {
                return false;
            }
            if ( $this->is_wc_system_page( $post->ID ) ) {
                return false;
            }
            if ( in_array( $post->post_type, [ 'gp_elements', 'wp_block', 'elementor_library' ], true ) ) {
                return false;
            }
            if ( ! $this->is_gateable_post_type( $post->post_type ) ) {
                return false;
            }
            return true;
        }
        return is_home() || is_front_page() || is_archive() || is_search();
    }

    /**
     * Whether a post type is worth gating for SEO. Internal types (e.g.
     * WooCommerce support-ticket messages: public=true but not viewable on the
     * frontend) have no organic search value and aren't served as standalone
     * indexable pages, so blocking them with a 503 only produces false "blocked
     * for >1h" warnings while the title/description never translates.
     *
     * Uses is_post_type_viewable() — NOT publicly_queryable — because core's
     * `page` type is publicly_queryable=false yet is absolutely a front-end,
     * indexable type. is_post_type_viewable() correctly returns true for
     * post/page/product and false for internal CPTs.
     */
    private function is_gateable_post_type( string $post_type ): bool {
        $obj = get_post_type_object( $post_type );
        if ( ! $obj ) {
            return true; // Unknown type — be conservative and gate as before.
        }
        return is_post_type_viewable( $obj );
    }

    /**
     * Emit pending headers and RETURN the pending-page HTML (no buffer teardown,
     * no exit) so the render output-buffer callback can return it as the body.
     */
    public function pending_response_html( ?\WP_Post $post ): string {
        global $transleti_current_language;
        $this->send_pending_headers();
        return $this->build_pending_page( $post, $transleti_current_language, $this->settings['default_language'] );
    }

    /**
     * Build the pending-page HTML as a string. Extracted from render_pending_page
     * so the template_redirect gate and the render layer emit an identical page.
     */
    public function build_pending_page( ?\WP_Post $post, string $current_lang, string $default_lang ): string {
        $current_request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
        // Subdirectory install: drop the install path here, re-add it to the base.
        $current_request_uri = Transleti_Url_Converter::strip_home_path( $current_request_uri );

        $site_base = site_url();
        if ( empty( $site_base ) ) {
            $site_base = get_option( 'siteurl' );
        }
        $parsed = wp_parse_url( $site_base );
        if ( isset( $parsed['scheme'], $parsed['host'] ) ) {
            $site_base = $parsed['scheme'] . '://' . $parsed['host'];
            if ( isset( $parsed['port'] ) ) {
                $site_base .= ':' . $parsed['port'];
            }
        }
        $site_base .= Transleti_Url_Converter::home_path();

        $url_slugs         = $this->settings['url_slugs'] ?? [];
        $current_lang_slug = $url_slugs[ $current_lang ] ?? strtolower( substr( $current_lang, 0, 2 ) );
        $default_lang_slug = $url_slugs[ $default_lang ] ?? strtolower( substr( $default_lang, 0, 2 ) );

        $home_url = $site_base . '/' . $current_lang_slug . '/';

        $all_slugs = array_map( 'preg_quote', array_values( $url_slugs ) );
        if ( ! empty( $all_slugs ) ) {
            $slugs_pattern = '#^/(' . implode( '|', $all_slugs ) . ')/#i';
            $original_path = preg_replace( $slugs_pattern, '/', $current_request_uri );
        } else {
            $original_path = preg_replace( '#^/[a-z]{2}(?:[-_][a-z]{2})?/#i', '/', $current_request_uri );
        }

        $default_has_slug = ( $this->settings['add_subdirectory_to_default'] ?? 'no' ) === 'yes';
        if ( $default_has_slug ) {
            $original_url = $site_base . '/' . $default_lang_slug . $original_path;
        } else {
            $original_url = $site_base . $original_path;
        }

        $lang_names        = $this->lang_names();
        $default_lang_name = $lang_names[ $default_lang ] ?? $default_lang;

        $strings      = $this->pending_page_strings( $current_lang );
        $title        = $strings['title'];
        $message      = $strings['message'];
        $btn_home     = $strings['btn_home'];
        $btn_original = sprintf( $strings['btn_original'], $default_lang_name );

        $site_name = get_bloginfo( 'name' );

        $lang_prefix = strtolower( substr( $current_lang, 0, 2 ) );
        $is_rtl      = in_array( $lang_prefix, [ 'he', 'ar', 'fa', 'ur' ], true );
        $dir         = $is_rtl ? ' dir="rtl"' : '';

        // Inline the 503 CSS/JS instead of linking external assets: this page is
        // a self-contained holding response (full document, HTTP 503) that must
        // render even if asset requests are themselves gated/slow, and inline
        // resources avoid the WordPress.WP.EnqueuedResources rule (wp_enqueue_*
        // does not apply to a standalone interstitial built outside the_content).
        $css_path = TRANSLETI_PLUGIN_DIR . 'assets/css/transleti-503.css';
        $js_path  = TRANSLETI_PLUGIN_DIR . 'assets/js/transleti-503.js';
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        $css_inline = file_exists( $css_path ) ? file_get_contents( $css_path ) : '';
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        $js_inline = file_exists( $js_path ) ? file_get_contents( $js_path ) : '';
        $js_data = wp_json_encode( [
            'currentLang' => $current_lang,
            'defaultLang' => $default_lang,
            'homeUrl'     => $home_url,
            'originalUrl' => $original_url,
        ] );

        $icon = '<svg viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path d="M12.87 15.07l-2.54-2.51.03-.03c1.74-1.94 2.98-4.17 3.71-6.53H17V4h-7V2H8v2H1v2h11.17C11.5 7.92 10.44 9.75 9 11.35 8.07 10.32 7.3 9.19 6.69 8h-2c.73 1.63 1.73 3.17 2.98 4.56l-5.09 5.02L4 19l5-5 3.11 3.11.76-2.04zM18.5 10h-2L12 22h2l1.12-3h4.75L21 22h2l-4.5-12zm-2.62 7l1.62-4.33L19.12 17h-3.24z"/></svg>';

        // Built as a plain string (no output buffering). This method can be
        // called from inside the render output-buffer callback, where starting
        // a new buffer is illegal ("Cannot use output buffering in output
        // buffering display handlers") and previously fataled, serving a raw
        // 503 instead of this template. String building works in both contexts.
        $html  = "<!DOCTYPE html>\n";
        $html .= '<html lang="' . esc_attr( $lang_prefix ) . '"' . $dir . ' translate="no" class="notranslate">' . "\n";
        $html .= "<head>\n";
        $html .= '<meta charset="UTF-8">' . "\n";
        $html .= '<meta name="viewport" content="width=device-width, initial-scale=1.0">' . "\n";
        $html .= '<meta name="robots" content="noindex, nofollow">' . "\n";
        $html .= '<meta name="google" content="notranslate">' . "\n";
        $html .= '<title>' . esc_html( $title . ' - ' . $site_name ) . "</title>\n";
        if ( $css_inline !== '' ) {
            $html .= '<style>' . $css_inline . "</style>\n";
        }
        $html .= "</head>\n";
        $html .= '<body class="notranslate" translate="no">' . "\n";
        $html .= '<div class="container" data-no-translation data-transleti-skip>' . "\n";
        $html .= '<div class="icon">' . $icon . "</div>\n";
        $html .= '<h1>' . esc_html( $title ) . "</h1>\n";
        $html .= '<p>' . esc_html( $message ) . "</p>\n";
        $html .= '<div class="buttons">' . "\n";
        $html .= '<a href="' . esc_url( $home_url ) . '" class="btn btn-primary" rel="nofollow noopener" data-transleti-skip id="btn-home">' . esc_html( $btn_home ) . "</a>\n";
        $html .= '<a href="' . esc_url( $original_url ) . '" class="btn btn-secondary" rel="nofollow noopener" data-transleti-skip id="btn-original">' . esc_html( $btn_original ) . "</a>\n";
        $html .= "</div>\n";
        $html .= '<div class="footer">' . esc_html( $site_name ) . "</div>\n";
        $html .= "</div>\n";
        $html .= '<script>window.transleti503 = ' . $js_data . ';</script>' . "\n";
        if ( $js_inline !== '' ) {
            $html .= '<script>' . $js_inline . "</script>\n";
        }
        $html .= "</body>\n</html>";

        return $html;
    }

    /**
     * Manual mode: no API key has ever been entered.
     *
     * The gate waits for the marker that only automatic translation sets, so
     * without a key it never lifted: every page in every other language stayed
     * on the "translation in progress" page for good, however much of it the
     * owner had translated by hand. In manual mode the owner decides when a
     * language goes live (the published languages), so pages are served with
     * whatever has been translated and the original text for the rest.
     *
     * A key that has expired or been suspended is NOT manual mode: that site
     * was translating automatically and keeps the protection, so pages still
     * waiting for their translation are not shown half done.
     */
    private function is_manual_mode(): bool {
        return '' === trim( (string) ( $this->settings['api_key'] ?? '' ) );
    }

    private function should_skip_gate(): bool {
        if ( $this->is_manual_mode() ) {
            return true;
        }
        if ( php_sapi_name() === 'cli' || defined( 'WP_CLI' ) ) {
            return true;
        }
        if ( defined( 'DOING_AJAX' ) && DOING_AJAX ) {
            return true;
        }
        if ( isset( $_SERVER['REQUEST_METHOD'] ) && strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) === 'POST' ) {
            return true;
        }
        // Read-only existence check on a URL flag — gate decision only, no
        // state change or data consumption.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ( isset( $_REQUEST['transleti-edit'] ) ) {
            return true;
        }
        if ( isset( $_SERVER['HTTP_USER_AGENT'] ) && strpos( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 'Transleti-Batch' ) !== false ) {
            return true;
        }
        if ( Transleti_Crawl_Auth::is_crawler() ) {
            return true;
        }
        $remote_ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
        $server_ip = isset( $_SERVER['SERVER_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_ADDR'] ) ) : '';
        if ( in_array( $remote_ip, [ '127.0.0.1', '::1', $server_ip ], true ) ) {
            return true;
        }
        return false;
    }

    private function is_wc_system_page( int $post_id ): bool {
        if ( ! function_exists( 'wc_get_page_id' ) ) {
            return false;
        }
        $wc_ids = array_filter( [
            wc_get_page_id( 'cart' ),
            wc_get_page_id( 'checkout' ),
            wc_get_page_id( 'myaccount' ),
            wc_get_page_id( 'shop' ),
        ], fn( $id ) => $id > 0 );
        return in_array( $post_id, $wc_ids, true );
    }

    private function get_iso( string $locale ): string {
        $languages = Transleti_Core::get_instance()->get_component( 'languages' );
        if ( $languages ) {
            $iso = $languages->get_iso_code( $locale );
            if ( $iso ) {
                return sanitize_key( $iso );
            }
        }
        return sanitize_key( substr( $locale, 0, 2 ) );
    }

    /**
     * Get storage key for a locale — used for hash keys so regional variants
     * (es_ar) get independent hashes from base language (es).
     */
    private function get_storage_key( string $locale ): string {
        $languages = Transleti_Core::get_instance()->get_component( 'languages' );
        if ( $languages && method_exists( $languages, 'get_storage_key' ) ) {
            return sanitize_key( $languages->get_storage_key( $locale ) );
        }
        // Fallback to iso code
        return $this->get_iso( $locale );
    }

    private function pending_page_strings( string $current_lang ): array {
        $prefix = strtolower( substr( $current_lang, 0, 2 ) );
        $map = [
            'en' => [ 'title' => 'Page Not Yet Available', 'message' => 'This page is not available in this language yet, but it will be available shortly.', 'btn_home' => 'Go to Homepage', 'btn_original' => 'View in %s' ],
            'es' => [ 'title' => 'Página aún no disponible', 'message' => 'Esta página aún no está disponible en este idioma, pero estará disponible en breve.', 'btn_home' => 'Ir al inicio', 'btn_original' => 'Ver en %s' ],
            'pt' => [ 'title' => 'Página ainda não disponível', 'message' => 'Esta página ainda não está disponível neste idioma, mas estará disponível em breve.', 'btn_home' => 'Ir para o início', 'btn_original' => 'Ver em %s' ],
            'fr' => [ 'title' => 'Page pas encore disponible', 'message' => 'Cette page n\'est pas encore disponible dans cette langue, mais elle le sera bientôt.', 'btn_home' => 'Aller à l\'accueil', 'btn_original' => 'Voir en %s' ],
            'de' => [ 'title' => 'Seite noch nicht verfügbar', 'message' => 'Diese Seite ist in dieser Sprache noch nicht verfügbar, wird aber in Kürze verfügbar sein.', 'btn_home' => 'Zur Startseite', 'btn_original' => 'Auf %s ansehen' ],
            'it' => [ 'title' => 'Pagina non ancora disponibile', 'message' => 'Questa pagina non è ancora disponibile in questa lingua, ma sarà disponibile a breve.', 'btn_home' => 'Vai alla home', 'btn_original' => 'Visualizza in %s' ],
            'nl' => [ 'title' => 'Pagina nog niet beschikbaar', 'message' => 'Deze pagina is nog niet beschikbaar in deze taal, maar zal binnenkort beschikbaar zijn.', 'btn_home' => 'Naar de homepage', 'btn_original' => 'Bekijk in %s' ],
            'ru' => [ 'title' => 'Страница пока недоступна', 'message' => 'Эта страница пока недоступна на этом языке, но скоро будет доступна.', 'btn_home' => 'На главную', 'btn_original' => 'Просмотреть на %s' ],
            'ja' => [ 'title' => 'ページはまだ利用できません', 'message' => 'このページはまだこの言語では利用できませんが、まもなく利用可能になります。', 'btn_home' => 'ホームページへ', 'btn_original' => '%sで見る' ],
            'zh' => [ 'title' => '页面尚未可用', 'message' => '此页面目前尚未提供此语言版本，但很快就会提供。', 'btn_home' => '返回首页', 'btn_original' => '查看%s版本' ],
            'ar' => [ 'title' => 'الصفحة غير متوفرة بعد', 'message' => 'هذه الصفحة غير متوفرة بهذه اللغة حتى الآن، لكنها ستكون متاحة قريباً.', 'btn_home' => 'الذهاب للرئيسية', 'btn_original' => 'عرض بـ %s' ],
            'ko' => [ 'title' => '페이지를 아직 사용할 수 없습니다', 'message' => '이 페이지는 아직 이 언어로 제공되지 않지만 곧 제공될 예정입니다.', 'btn_home' => '홈페이지로 이동', 'btn_original' => '%s로 보기' ],
            'pl' => [ 'title' => 'Strona jeszcze niedostępna', 'message' => 'Ta strona nie jest jeszcze dostępna w tym języku, ale wkrótce będzie.', 'btn_home' => 'Przejdź do strony głównej', 'btn_original' => 'Zobacz w %s' ],
            'tr' => [ 'title' => 'Sayfa henüz mevcut değil', 'message' => 'Bu sayfa henüz bu dilde mevcut değil, ancak yakında mevcut olacak.', 'btn_home' => 'Ana sayfaya git', 'btn_original' => '%s dilinde görüntüle' ],
            'sv' => [ 'title' => 'Sidan är inte tillgänglig än', 'message' => 'Den här sidan är inte tillgänglig på detta språk ännu, men kommer snart att vara det.', 'btn_home' => 'Gå till startsidan', 'btn_original' => 'Visa på %s' ],
            'da' => [ 'title' => 'Siden er ikke tilgængelig endnu', 'message' => 'Denne side er ikke tilgængelig på dette sprog endnu, men vil snart være det.', 'btn_home' => 'Gå til forsiden', 'btn_original' => 'Se på %s' ],
            'fi' => [ 'title' => 'Sivu ei ole vielä saatavilla', 'message' => 'Tämä sivu ei ole vielä saatavilla tällä kielellä, mutta se tulee pian.', 'btn_home' => 'Siirry etusivulle', 'btn_original' => 'Näytä kielellä %s' ],
            'nb' => [ 'title' => 'Siden er ikke tilgjengelig ennå', 'message' => 'Denne siden er ikke tilgjengelig på dette språket ennå, men vil snart være det.', 'btn_home' => 'Gå til forsiden', 'btn_original' => 'Se på %s' ],
            'el' => [ 'title' => 'Η σελίδα δεν είναι διαθέσιμη ακόμα', 'message' => 'Αυτή η σελίδα δεν είναι διαθέσιμη σε αυτή τη γλώσσα ακόμα, αλλά θα είναι σύντομα.', 'btn_home' => 'Μετάβαση στην αρχική', 'btn_original' => 'Προβολή στα %s' ],
            'hu' => [ 'title' => 'Az oldal még nem érhető el', 'message' => 'Ez az oldal még nem érhető el ezen a nyelven, de hamarosan elérhető lesz.', 'btn_home' => 'Ugrás a kezdőlapra', 'btn_original' => 'Megtekintés %s nyelven' ],
            'cs' => [ 'title' => 'Stránka zatím není k dispozici', 'message' => 'Tato stránka zatím není k dispozici v tomto jazyce, ale brzy bude.', 'btn_home' => 'Přejít na úvodní stránku', 'btn_original' => 'Zobrazit v %s' ],
            'ro' => [ 'title' => 'Pagina nu este încă disponibilă', 'message' => 'Această pagină nu este încă disponibilă în această limbă, dar va fi în curând.', 'btn_home' => 'Mergi la pagina principală', 'btn_original' => 'Vezi în %s' ],
            'uk' => [ 'title' => 'Сторінка ще не доступна', 'message' => 'Ця сторінка ще не доступна цією мовою, але незабаром буде.', 'btn_home' => 'На головну', 'btn_original' => 'Переглянути на %s' ],
            'vi' => [ 'title' => 'Trang chưa có sẵn', 'message' => 'Trang này chưa có sẵn bằng ngôn ngữ này, nhưng sẽ sớm có.', 'btn_home' => 'Về trang chủ', 'btn_original' => 'Xem bằng %s' ],
            'th' => [ 'title' => 'หน้านี้ยังไม่พร้อมใช้งาน', 'message' => 'หน้านี้ยังไม่พร้อมใช้งานในภาษานี้ แต่จะพร้อมใช้งานเร็วๆ นี้', 'btn_home' => 'ไปที่หน้าแรก', 'btn_original' => 'ดูใน %s' ],
            'id' => [ 'title' => 'Halaman belum tersedia', 'message' => 'Halaman ini belum tersedia dalam bahasa ini, tetapi akan segera tersedia.', 'btn_home' => 'Ke beranda', 'btn_original' => 'Lihat dalam %s' ],
            'hi' => [ 'title' => 'पृष्ठ अभी उपलब्ध नहीं है', 'message' => 'यह पृष्ठ अभी इस भाषा में उपलब्ध नहीं है, लेकिन जल्द ही उपलब्ध होगा।', 'btn_home' => 'होमपेज पर जाएं', 'btn_original' => '%s में देखें' ],
            'bg' => [ 'title' => 'Страницата все още не е налична', 'message' => 'Тази страница все още не е налична на този език, но скоро ще бъде.', 'btn_home' => 'Към началото', 'btn_original' => 'Виж на %s' ],
            'et' => [ 'title' => 'Lehekülg ei ole veel saadaval', 'message' => 'See lehekülg ei ole veel selles keeles saadaval, kuid on peagi saadaval.', 'btn_home' => 'Mine avalehele', 'btn_original' => 'Vaata keeles %s' ],
            'he' => [ 'title' => 'הדף עדיין אינו זמין', 'message' => 'דף זה אינו זמין עדיין בשפה זו, אך יהיה זמין בקרוב.', 'btn_home' => 'לדף הבית', 'btn_original' => 'צפה ב-%s' ],
            'sk' => [ 'title' => 'Stránka zatiaľ nie je k dispozícii', 'message' => 'Táto stránka zatiaľ nie je k dispozícii v tomto jazyku, ale čoskoro bude.', 'btn_home' => 'Prejsť na úvodnú stránku', 'btn_original' => 'Zobraziť v %s' ],
            'lt' => [ 'title' => 'Puslapis dar nepasiekiamas', 'message' => 'Šis puslapis šia kalba dar nepasiekiamas, bet netrukus bus prieinamas.', 'btn_home' => 'Eiti į pradžios puslapį', 'btn_original' => 'Žiūrėti %s kalba' ],
            'sq' => [ 'title' => 'Faqja nuk është ende e disponueshme', 'message' => 'Kjo faqe nuk është ende e disponueshme në këtë gjuhë, por do të jetë në dispozicion shumë shpejt.', 'btn_home' => 'Shko në faqen kryesore', 'btn_original' => 'Shiko në %s' ],
            'az' => [ 'title' => 'Səhifə hələ mövcud deyil', 'message' => 'Bu səhifə bu dildə hələ mövcud deyil, lakin tezliklə əlçatan olacaq.', 'btn_home' => 'Ana səhifəyə keç', 'btn_original' => '%s dilində bax' ],
            'eu' => [ 'title' => 'Orria ez dago oraindik eskuragarri', 'message' => 'Orri hau ez dago oraindik hizkuntza honetan eskuragarri, baina laster egongo da eskuragarri.', 'btn_home' => 'Hasierara joan', 'btn_original' => '%s-en ikusi' ],
            'bn' => [ 'title' => 'পৃষ্ঠাটি এখনও উপলব্ধ নয়', 'message' => 'এই পৃষ্ঠাটি এখনও এই ভাষায় উপলব্ধ নয়, তবে শীঘ্রই উপলব্ধ হবে।', 'btn_home' => 'হোমপেজে যান', 'btn_original' => '%s-এ দেখুন' ],
            'ca' => [ 'title' => 'Pàgina encara no disponible', 'message' => 'Aquesta pàgina encara no està disponible en aquest idioma, però estarà disponible aviat.', 'btn_home' => 'Anar a l\'inici', 'btn_original' => 'Veure en %s' ],
            'eo' => [ 'title' => 'Paĝo ankoraŭ ne disponebla', 'message' => 'Ĉi tiu paĝo ankoraŭ ne disponeblas en ĉi tiu lingvo, sed baldaŭ disponeblos.', 'btn_home' => 'Iri al hejmpaĝo', 'btn_original' => 'Vidi en %s' ],
            'gl' => [ 'title' => 'Páxina aínda non dispoñible', 'message' => 'Esta páxina aínda non está dispoñible neste idioma, pero estará dispoñible en breve.', 'btn_home' => 'Ir ao inicio', 'btn_original' => 'Ver en %s' ],
            'ga' => [ 'title' => 'Leathanach gan a bheith ar fáil go fóill', 'message' => 'Níl an leathanach seo ar fáil sa teanga seo go fóill, ach beidh sé ar fáil go luath.', 'btn_home' => 'Téigh go dtí an leathanach baile', 'btn_original' => 'Féach i %s' ],
            'ky' => [ 'title' => 'Барак азырынча жеткиликтүү эмес', 'message' => 'Бул барак бул тилде азырынча жеткиликтүү эмес, бирок жакында жеткиликтүү болот.', 'btn_home' => 'Башкы баракка өтүү', 'btn_original' => '%s тилинде көрүү' ],
            'lv' => [ 'title' => 'Lapa vēl nav pieejama', 'message' => 'Šī lapa vēl nav pieejama šajā valodā, bet drīzumā būs pieejama.', 'btn_home' => 'Doties uz sākumlapu', 'btn_original' => 'Skatīt %s valodā' ],
            'ms' => [ 'title' => 'Halaman belum tersedia', 'message' => 'Halaman ini belum tersedia dalam bahasa ini, tetapi akan tersedia tidak lama lagi.', 'btn_home' => 'Pergi ke laman utama', 'btn_original' => 'Lihat dalam %s' ],
            'fa' => [ 'title' => 'صفحه هنوز در دسترس نیست', 'message' => 'این صفحه هنوز به این زبان در دسترس نیست، اما به زودی در دسترس خواهد بود.', 'btn_home' => 'رفتن به صفحه اصلی', 'btn_original' => 'مشاهده در %s' ],
            'sl' => [ 'title' => 'Stran še ni na voljo', 'message' => 'Ta stran še ni na voljo v tem jeziku, vendar bo kmalu na voljo.', 'btn_home' => 'Pojdi na domačo stran', 'btn_original' => 'Ogled v %s' ],
            'tl' => [ 'title' => 'Hindi pa magagamit ang pahina', 'message' => 'Hindi pa magagamit ang pahinang ito sa wikang ito, ngunit magiging available na ito sa lalong madaling panahon.', 'btn_home' => 'Pumunta sa homepage', 'btn_original' => 'Tingnan sa %s' ],
            'ur' => [ 'title' => 'صفحہ ابھی دستیاب نہیں ہے', 'message' => 'یہ صفحہ ابھی اس زبان میں دستیاب نہیں ہے، لیکن جلد ہی دستیاب ہو جائے گا۔', 'btn_home' => 'ہوم پیج پر جائیں', 'btn_original' => '%s میں دیکھیں' ],
        ];
        return $map[ $prefix ] ?? $map['en'];
    }

    private function lang_names(): array {
        return [
            'en_US' => 'English', 'en_GB' => 'English', 'en_AU' => 'English',
            'en_CA' => 'English', 'en_IE' => 'English', 'en_NZ' => 'English', 'en_SG' => 'English',
            'es_ES' => 'Español', 'es_MX' => 'Español',
            'pt_PT' => 'Português', 'pt_BR' => 'Português',
            'fr_FR' => 'Français', 'fr_CA' => 'Français',
            'de_DE' => 'Deutsch', 'de_AT' => 'Deutsch',
            'it_IT' => 'Italiano',
            'nl_NL' => 'Nederlands', 'nl_BE' => 'Nederlands',
            'ru_RU' => 'Русский',
            'ja' => '日本語',
            'zh_CN' => '中文', 'zh_TW' => '中文',
            'ar' => 'العربية',
            'ko_KR' => '한국어',
            'pl_PL' => 'Polski',
            'tr_TR' => 'Türkçe',
            'vi' => 'Tiếng Việt',
            'th' => 'ไทย',
            'sv_SE' => 'Svenska',
            'da_DK' => 'Dansk',
            'fi' => 'Suomi',
            'nb_NO' => 'Norsk',
            'el' => 'Ελληνικά',
            'hi_IN' => 'हिन्दी',
            'id_ID' => 'Bahasa Indonesia',
            'ro_RO' => 'Română',
            'hu_HU' => 'Magyar',
            'cs_CZ' => 'Čeština',
            'uk' => 'Українська',
            'bg_BG' => 'Български',
            'ca' => 'Català',
            'et' => 'Eesti', 'et_EE' => 'Eesti',
            'he' => 'עברית', 'he_IL' => 'עברית',
            'sk' => 'Slovenčina', 'sk_SK' => 'Slovenčina',
            'lt' => 'Lietuvių', 'lt_LT' => 'Lietuvių',
            'sq' => 'Shqip',
            'az' => 'Azərbaycan',
            'eu' => 'Euskara',
            'bn' => 'বাংলা', 'bn_BD' => 'বাংলা',
            'eo' => 'Esperanto',
            'gl' => 'Galego', 'gl_ES' => 'Galego',
            'ga' => 'Gaeilge',
            'ky' => 'Кыргызча', 'ky_KG' => 'Кыргызча',
            'lv' => 'Latviešu',
            'ms' => 'Bahasa Melayu', 'ms_MY' => 'Bahasa Melayu',
            'fa' => 'فارسی', 'fa_IR' => 'فارسی',
            'sl' => 'Slovenščina', 'sl_SI' => 'Slovenščina',
            'tl' => 'Tagalog',
            'ur' => 'اردو',
        ];
    }
}
