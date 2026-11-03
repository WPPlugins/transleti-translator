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
 * SEO Pack — slug translation, SEO meta, XML sitemap, hreflang.
 *
 * Slug storage: post meta _transleti_slug_{iso} per translated language.
 * URL resolution: early request filter converts translated slugs back to default.
 * Sitemap: hooks into major SEO plugins (SEOPress, Yoast, RankMath, AIOSEO).
 */
class Transleti_Seo_Pack {

    private array $settings;

    public function __construct( array $settings ) {
        $this->settings = $settings;
    }

    /**
     * Register all SEO pack hooks.
     */
    public function register_hooks(): void {
        if ( $this->settings['translate_slugs'] !== 'yes' ) {
            return;
        }

        // Early URL conversion: translated slug → default slug (before WP routing)
        add_action( 'plugins_loaded', [ $this, 'translate_request_uri' ], 3 );

        // Rewrite post permalinks to use translated slugs
        add_filter( 'post_link', [ $this, 'translate_permalink' ], 10, 2 );
        add_filter( 'page_link', [ $this, 'translate_page_link' ], 10, 2 );
        add_filter( 'post_type_link', [ $this, 'translate_permalink' ], 10, 2 );

        // Auto-translate slugs when a post is saved
        add_action( 'save_post', [ $this, 'maybe_translate_slug' ], 20, 2 );
    }

    // ========================================================================
    // Slug Translation — Storage
    // ========================================================================

    /**
     * Get translated slug for a post in a specific language.
     */
    public function get_translated_slug( int $post_id, string $lang_iso ): string {
        $slug = get_post_meta( $post_id, '_transleti_slug_' . $lang_iso, true );
        return is_string( $slug ) ? $slug : '';
    }

    /**
     * Save translated slug for a post in a specific language.
     */
    public function save_translated_slug( int $post_id, string $lang_iso, string $slug ): void {
        $slug = sanitize_title( $slug );
        $slug = $this->ensure_unique_slug( $slug, $post_id, $lang_iso );
        update_post_meta( $post_id, '_transleti_slug_' . $lang_iso, $slug );
    }

    /**
     * Ensure slug is unique for the language (avoid collisions).
     */
    private function ensure_unique_slug( string $slug, int $post_id, string $lang_iso ): string {
        global $wpdb;

        $original = $slug;
        $counter  = 2;
        $meta_key = '_transleti_slug_' . $lang_iso;

        while ( true ) {
            // Slug collision check across plugin meta + native posts; values bound via prepare().
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $existing = $wpdb->get_var( $wpdb->prepare(
                "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s AND post_id != %d LIMIT 1",
                $meta_key,
                $slug,
                $post_id
            ) );

            // Also check native WP slugs to avoid collisions
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wp_existing = $wpdb->get_var( $wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND ID != %d AND post_status IN ('publish','draft','pending') LIMIT 1",
                $slug,
                $post_id
            ) );

            if ( ! $existing && ! $wp_existing ) {
                break;
            }

            $slug = $original . '-' . $counter;
            $counter++;
        }

        return $slug;
    }

    /**
     * Auto-translate slug when post is saved (if MT is available).
     */
    public function maybe_translate_slug( int $post_id, \WP_Post $post ): void {
        // Skip auto-saves, revisions
        if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
            return;
        }

        if ( $post->post_status !== 'publish' ) {
            return;
        }

        $core      = Transleti_Core::get_instance();
        $languages = $core->get_component( 'languages' );
        $wc_compat = class_exists( 'WooCommerce' ) ? $core->get_component( 'wc_compat' ) : null;

        $secondary = array_filter(
            $this->settings['translation_languages'],
            fn( $lang ) => $lang !== $this->settings['default_language']
        );

        // Resolve MT lazily — WC system pages don't need it.
        $mt = null;

        foreach ( $secondary as $lang ) {
            $iso = $languages->get_iso_code( $lang );

            // WC system pages always take the forced slug, overwriting any
            // wrong value (LT returns "checkout" unchanged for Spanish, etc.).
            if ( $wc_compat ) {
                $forced = $wc_compat->get_forced_slug( $post_id, $lang );
                if ( $forced !== null ) {
                    $this->save_translated_slug( $post_id, $iso, $forced );
                    continue;
                }
            }

            $existing = $this->get_translated_slug( $post_id, $iso );

            // Only auto-translate if no slug exists yet
            if ( ! empty( $existing ) ) {
                continue;
            }

            if ( $mt === null ) {
                $mt = $core->get_component( 'machine_translator' );
                if ( ! $mt || ! $mt->is_available() ) {
                    return;
                }
            }

            $translated = $mt->translate_single(
                $post->post_name,
                $lang,
                $this->settings['default_language']
            );

            if ( $translated ) {
                $this->save_translated_slug( $post_id, $iso, $translated );
            }
        }
    }

    // ========================================================================
    // Slug Translation — URL Resolution
    // ========================================================================

    /**
     * Convert translated slugs back to default language slugs for WP routing.
     * Runs at plugins_loaded priority 3 (AFTER strip_lang_prefix_from_request at priority 1).
     *
     * At this point REQUEST_URI has already been stripped of the language prefix.
     * Example: visitor requests /es/acerca-de/ → REQUEST_URI is now /acerca-de/
     * We need to convert it to /about/ so WordPress finds the correct post.
     */
    public function translate_request_uri(): void {
        if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
            return;
        }

        global $transleti_current_language;
        if ( empty( $transleti_current_language ) || $transleti_current_language === $this->settings['default_language'] ) {
            return;
        }

        $languages = Transleti_Core::get_instance()->get_component( 'languages' );
        if ( ! $languages ) {
            return;
        }
        $iso = $languages->get_iso_code( $transleti_current_language );

        // Read current REQUEST_URI (already stripped of language prefix by strip_lang_prefix_from_request)
        $request_uri = isset( $_SERVER['REQUEST_URI'] )
            ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) )
            : '/';
        $path = wp_parse_url( $request_uri, PHP_URL_PATH );
        if ( empty( $path ) || $path === '/' ) {
            return;
        }
        // Leave the install path of a subdirectory WordPress out of the slug
        // lookup and put it back when writing the request.
        $base = Transleti_Url_Converter::home_path();
        $path = Transleti_Url_Converter::strip_home_path( $path );

        $segments = array_filter( explode( '/', trim( $path, '/' ) ) );
        if ( empty( $segments ) ) {
            return;
        }

        // Check each segment for translated slugs (supports hierarchical pages)
        $changed = false;
        foreach ( $segments as $idx => $segment ) {
            $original_slug = $this->find_original_slug( $segment, $iso );
            if ( $original_slug && $original_slug !== $segment ) {
                $segments[ $idx ] = $original_slug;
                $changed = true;
            }
        }

        if ( $changed ) {
            // Write back without language prefix (strip_lang_prefix already removed it)
            $new_path = $base . '/' . implode( '/', $segments ) . '/';
            $query = wp_parse_url( $request_uri, PHP_URL_QUERY );
            $_SERVER['REQUEST_URI'] = $new_path . ( $query ? '?' . $query : '' );
            if ( isset( $_SERVER['REDIRECT_URL'] ) ) {
                $_SERVER['REDIRECT_URL'] = $new_path;
            }
            // Keep PATH_INFO in sync — WP::parse_request prefers it over
            // REQUEST_URI, so leaving it stale leads to 404 on translated
            // slugs (especially when canonical slug starts with the lang
            // code, e.g. "free-translation" + lang "fr").
            if ( isset( $_SERVER['PATH_INFO'] ) ) {
                $_SERVER['PATH_INFO'] = $new_path;
            }
        }
    }

    /**
     * Find the original (default language) slug from a translated slug.
     */
    private function find_original_slug( string $translated_slug, string $lang_iso ): ?string {
        global $wpdb;

        $meta_key = '_transleti_slug_' . $lang_iso;
        // Reverse slug lookup; values bound via prepare().
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $post_id = $wpdb->get_var( $wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1",
            $meta_key,
            $translated_slug
        ) );

        if ( $post_id ) {
            $post = get_post( $post_id );
            return $post ? $post->post_name : null;
        }

        return null;
    }

    /**
     * Translate post permalink to use translated slug.
     */
    public function translate_permalink( string $permalink, int|\WP_Post $post ): string {
        global $transleti_current_language;

        if ( empty( $transleti_current_language ) || $transleti_current_language === $this->settings['default_language'] ) {
            return $permalink;
        }

        $post_id = is_int( $post ) ? $post : $post->ID;
        $languages = Transleti_Core::get_instance()->get_component( 'languages' );
        $iso       = $languages->get_iso_code( $transleti_current_language );

        $translated_slug = $this->get_translated_slug( $post_id, $iso );
        if ( empty( $translated_slug ) ) {
            return $permalink;
        }

        $post_obj = get_post( $post_id );
        if ( ! $post_obj ) {
            return $permalink;
        }

        // Replace original slug with translated slug in the URL
        return str_replace( '/' . $post_obj->post_name . '/', '/' . $translated_slug . '/', $permalink );
    }

    /**
     * Translate page permalink.
     */
    public function translate_page_link( string $link, int $post_id ): string {
        global $transleti_current_language;

        if ( empty( $transleti_current_language ) || $transleti_current_language === $this->settings['default_language'] ) {
            return $link;
        }

        $languages = Transleti_Core::get_instance()->get_component( 'languages' );
        $iso       = $languages->get_iso_code( $transleti_current_language );

        $translated_slug = $this->get_translated_slug( $post_id, $iso );
        if ( empty( $translated_slug ) ) {
            return $link;
        }

        $post = get_post( $post_id );
        if ( ! $post ) {
            return $link;
        }

        return str_replace( '/' . $post->post_name . '/', '/' . $translated_slug . '/', $link );
    }

    // ========================================================================
    // XML Sitemap — Hreflang entries
    // ========================================================================

    /**
     * Register hooks for major SEO plugin sitemaps.
     *
     * Public so it can be registered independently of register_hooks() — the
     * root sitemap (/sitemaps.xml) is fetched by Google in the default-language
     * context, so its hreflang filters must run even when $is_translated is
     * false. Hreflang doesn't depend on slug translation either.
     */
    public function register_sitemap_hooks(): void {
        // Yoast SEO
        add_filter( 'wpseo_sitemap_url', [ $this, 'yoast_sitemap_url' ], 10, 2 );

        // RankMath
        add_filter( 'rank_math/sitemap/url', [ $this, 'rankmath_sitemap_url' ], 10, 2 );

        // SEOPress
        add_filter( 'seopress_sitemaps_url', [ $this, 'seopress_sitemap_url' ], 10, 2 );

        // WordPress native sitemap (WP 5.5+)
        add_filter( 'wp_sitemaps_posts_entry', [ $this, 'wp_sitemap_entry' ], 10, 3 );

        // AIOSEO — uses a native `languages` key in the entry array. The XML
        // view iterates it and emits xhtml:link alternates automatically.
        add_filter( 'aioseo_sitemap_post', [ $this, 'aioseo_sitemap_entry' ], 10 );
        add_filter( 'aioseo_sitemap_term', [ $this, 'aioseo_sitemap_entry' ], 10 );
        add_filter( 'aioseo_sitemap_archive_entry', [ $this, 'aioseo_sitemap_entry' ], 10 );
        add_filter( 'aioseo_sitemap_addl_pages', [ $this, 'aioseo_sitemap_addl_pages' ], 10 );

        // Most SEO plugins (SEOPress, Yoast, RankMath) emit a <urlset> without
        // declaring xmlns:xhtml, so the <xhtml:link> alternates we inject are
        // technically invalid XML and Google's parser silently ignores them.
        // Buffer the response and inject the namespace into <urlset>.
        // Note: SEOPress emits at pre_get_posts pri 1 and exits — must buffer
        // earlier than template_redirect.
        add_action( 'init', [ $this, 'maybe_buffer_sitemap' ], 0 );
    }

    /**
     * Detect a sitemap request and start output buffering so we can inject the
     * xhtml namespace into <urlset>. Runs at template_redirect priority 0 to
     * wrap the entire SEO-plugin output.
     */
    public function maybe_buffer_sitemap(): void {
        $uri = isset( $_SERVER['REQUEST_URI'] )
            ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) )
            : '';
        if ( $uri === '' ) {
            return;
        }
        // Match common sitemap URL patterns from Yoast/RankMath/SEOPress/AIOSEO/WP-core.
        if ( ! preg_match( '#(?:^|/)(?:[a-z0-9_-]+-)?sitemap[a-z0-9_.-]*\.xml(?:[?]|$)#i', $uri ) ) {
            return;
        }
        // Matching close lives in the shutdown function below; ob_end_flush
        // triggers inject_xhtml_namespace() with the buffered sitemap XML.
        $start_level = ob_get_level();
        ob_start( [ $this, 'inject_xhtml_namespace' ] );
        register_shutdown_function( static function () use ( $start_level ) {
            while ( ob_get_level() > $start_level ) {
                ob_end_flush();
            }
        } );
    }

    /**
     * Output-buffer callback: add xmlns:xhtml to the <urlset> opening tag.
     */
    public function inject_xhtml_namespace( string $buffer ): string {
        if ( strpos( $buffer, '<xhtml:link' ) === false ) {
            return $buffer;
        }
        if ( strpos( $buffer, 'xmlns:xhtml=' ) !== false ) {
            return $buffer;
        }
        return preg_replace(
            '/<urlset\b([^>]*)>/i',
            '<urlset$1 xmlns:xhtml="http://www.w3.org/1999/xhtml">',
            $buffer,
            1
        );
    }

    /**
     * Build hreflang entries for a given URL.
     *
     * @return array Array of ['hreflang' => 'es', 'href' => 'https://...']
     */
    public function get_hreflang_entries( string $url ): array {
        $entries       = [];
        $url_converter = Transleti_Core::get_instance()->get_component( 'url_converter' );
        $languages     = Transleti_Core::get_instance()->get_component( 'languages' );
        if ( ! $url_converter || ! $languages ) {
            return $entries;
        }

        // Build the union of default language + every published language so
        // each URL is bidirectionally confirmed (Google requires self-reference).
        $all_locales = array_unique( array_merge(
            [ $this->settings['default_language'] ],
            $this->settings['translation_languages'] ?? [],
            $this->settings['publish_languages'] ?? []
        ) );

        foreach ( $all_locales as $lang ) {
            $entries[] = [
                'hreflang' => $languages->get_hreflang_code( $lang ),
                'href'     => $url_converter->get_url_for_language( $lang, $url ),
            ];
        }

        // x-default points to the default language URL.
        $entries[] = [
            'hreflang' => 'x-default',
            'href'     => $url_converter->get_url_for_language( $this->settings['default_language'], $url ),
        ];

        return $entries;
    }

    /**
     * Generate xhtml:link elements for hreflang.
     */
    public function get_hreflang_xml( string $url ): string {
        $entries = $this->get_hreflang_entries( $url );
        $xml = '';

        foreach ( $entries as $entry ) {
            $xml .= sprintf(
                '    <xhtml:link rel="alternate" hreflang="%s" href="%s" />' . "\n",
                esc_attr( $entry['hreflang'] ),
                esc_url( $entry['href'] )
            );
        }

        return $xml;
    }

    /**
     * Yoast SEO / RankMath / SEOPress: emit one <url> block per language.
     *
     * Google's docs explicitly show separate <url> elements for each language
     * version, each carrying the same xhtml:link alternates. Listing only the
     * canonical URL with alternates is the second-class pattern — Google may
     * still parse alternates, but the documented shape is one <url> per lang.
     *
     * We also rewrite <loc> to the default-language canonical URL when
     * `add_subdirectory_to_default=yes`, since WordPress permalinks return
     * the unprefixed URL which 302s to the prefixed one.
     */
    public function yoast_sitemap_url( string $output, string $url ): string {
        $canonical = $this->get_canonical_loc_url( $url );
        if ( $canonical !== $url ) {
            $output = str_replace(
                '<loc>' . $url . '</loc>',
                '<loc>' . $canonical . '</loc>',
                $output
            );
        }

        $hreflang_xml = $this->get_hreflang_xml( $canonical );
        if ( empty( $hreflang_xml ) ) {
            return $output;
        }

        // Inject hreflang alternates inside the canonical <url> block.
        $base_block = str_replace( '</url>', $hreflang_xml . '</url>', $output );

        // Duplicate the whole block for every other language URL, swapping
        // only <loc>. Image/lastmod metadata is shared across language
        // versions of the same post, so reusing the block is safe.
        $entries = $this->get_hreflang_entries( $canonical );
        $extra   = '';
        foreach ( $entries as $entry ) {
            if ( $entry['hreflang'] === 'x-default' ) {
                continue;
            }
            if ( $entry['href'] === $canonical ) {
                continue;
            }
            $extra .= str_replace(
                '<loc>' . $canonical . '</loc>',
                '<loc>' . $entry['href'] . '</loc>',
                $base_block
            );
        }

        return $base_block . $extra;
    }

    /**
     * Resolve the canonical <loc> URL for a sitemap entry.
     *
     * If `add_subdirectory_to_default=yes`, the default-language URL has the
     * language prefix (e.g. "/en/blog/"), so we rewrite "/blog/" to that.
     */
    private function get_canonical_loc_url( string $url ): string {
        if ( ( $this->settings['add_subdirectory_to_default'] ?? 'no' ) !== 'yes' ) {
            return $url;
        }
        $url_converter = Transleti_Core::get_instance()->get_component( 'url_converter' );
        if ( ! $url_converter ) {
            return $url;
        }
        $default = $this->settings['default_language'] ?? '';
        if ( empty( $default ) ) {
            return $url;
        }
        return $url_converter->get_url_for_language( $default, $url );
    }

    /**
     * RankMath: add hreflang to sitemap URLs.
     */
    public function rankmath_sitemap_url( string $output, $url ): string {
        // RankMath passes the second arg as an array on recent versions
        // (loc/url keys); older versions passed a string. Accept both, like
        // seopress_sitemap_url() — declaring `string $url` here caused a fatal
        // TypeError ("array given") that broke the RankMath sitemap.
        if ( is_array( $url ) ) {
            $url = (string) ( $url['loc'] ?? $url['url'] ?? '' );
        }
        if ( ! is_string( $url ) || $url === '' ) {
            return $output;
        }
        return $this->yoast_sitemap_url( $output, $url ); // Same format
    }

    /**
     * SEOPress: add hreflang to sitemap URLs.
     *
     * SEOPress passes the second arg as an array (with `loc`/`url` keys) on
     * recent versions; older versions passed it as a string. Accept both.
     */
    public function seopress_sitemap_url( string $output, $url ): string {
        if ( is_array( $url ) ) {
            $url = (string) ( $url['loc'] ?? $url['url'] ?? '' );
        }
        if ( ! is_string( $url ) || $url === '' ) {
            return $output;
        }
        return $this->yoast_sitemap_url( $output, $url );
    }

    /**
     * WordPress native sitemap: add alternate language URLs.
     */
    public function wp_sitemap_entry( array $entry, \WP_Post $post, string $post_type ): array {
        $url = $entry['loc'] ?? '';
        if ( empty( $url ) ) {
            return $entry;
        }

        // Use the default-language canonical URL as <loc>.
        $canonical = $this->get_canonical_loc_url( $url );
        if ( $canonical !== $url ) {
            $entry['loc'] = $canonical;
            $url          = $canonical;
        }

        $entries = $this->get_hreflang_entries( $url );
        $links = [];

        foreach ( $entries as $e ) {
            $links[] = [
                'rel'      => 'alternate',
                'hreflang' => $e['hreflang'],
                'href'     => $e['href'],
            ];
        }

        if ( ! empty( $links ) ) {
            $entry['links'] = $links;
        }

        return $entry;
    }

    /**
     * AIOSEO sitemap entry (post / term / archive): inject `languages` key.
     *
     * AIOSEO's XML view iterates `$entry['languages']` and emits one
     * <xhtml:link rel="alternate" hreflang="..." href="..." /> per entry, the
     * same shape the official WPML/Weglot localizers use.
     */
    public function aioseo_sitemap_entry( $entry ) {
        if ( ! is_array( $entry ) ) {
            return $entry;
        }
        $url = $entry['loc'] ?? '';
        if ( ! is_string( $url ) || $url === '' ) {
            return $entry;
        }
        $canonical = $this->get_canonical_loc_url( $url );
        if ( $canonical !== $url ) {
            $entry['loc'] = $canonical;
            $url          = $canonical;
        }
        $languages = $this->get_aioseo_languages( $url );
        if ( ! empty( $languages ) ) {
            $entry['languages'] = $languages;
        }
        return $entry;
    }

    /**
     * AIOSEO additional pages (homepage, archive index, etc.): same treatment
     * applied to every entry in the array.
     */
    public function aioseo_sitemap_addl_pages( $pages ) {
        if ( ! is_array( $pages ) ) {
            return $pages;
        }
        foreach ( $pages as $i => $page ) {
            $pages[ $i ] = $this->aioseo_sitemap_entry( $page );
        }
        return $pages;
    }

    /**
     * Build the `languages` array AIOSEO expects: each item has `language`
     * (hreflang code) and `location` (full URL) keys.
     */
    private function get_aioseo_languages( string $url ): array {
        $out = [];
        foreach ( $this->get_hreflang_entries( $url ) as $e ) {
            $out[] = [
                'language' => $e['hreflang'],
                'location' => $e['href'],
            ];
        }
        return $out;
    }

    // ========================================================================
    // SEO Meta Translation
    // ========================================================================

    /**
     * Get supported SEO meta keys for a given plugin.
     *
     * @return array Array of ['title_key' => '...', 'desc_key' => '...']
     */
    public static function get_seo_meta_keys(): array {
        $keys = [];

        // SEOPress
        if ( defined( 'SEOPRESS_VERSION' ) || metadata_exists( 'post', 0, '_seopress_titles_title' ) ) {
            $keys[] = [ 'title_key' => '_seopress_titles_title', 'desc_key' => '_seopress_titles_desc' ];
        }

        // Yoast SEO
        if ( defined( 'WPSEO_VERSION' ) ) {
            $keys[] = [ 'title_key' => '_yoast_wpseo_title', 'desc_key' => '_yoast_wpseo_metadesc' ];
        }

        // AIOSEO
        if ( defined( 'AIOSEO_VERSION' ) ) {
            $keys[] = [ 'title_key' => '_aioseo_title', 'desc_key' => '_aioseo_description' ];
        }

        // RankMath
        if ( defined( 'RANK_MATH_VERSION' ) ) {
            $keys[] = [ 'title_key' => 'rank_math_title', 'desc_key' => 'rank_math_description' ];
        }

        return $keys;
    }

    /**
     * Get SEO meta for a post (title and description).
     */
    public static function get_post_seo_meta( int $post_id ): array {
        $result = [ 'title' => '', 'description' => '' ];
        $keys = self::get_seo_meta_keys();

        foreach ( $keys as $meta ) {
            $title = get_post_meta( $post_id, $meta['title_key'], true );
            $desc  = get_post_meta( $post_id, $meta['desc_key'], true );

            // Skip template patterns (%%post_title%%, %title%, etc.)
            if ( $title && ! preg_match( '/%%?\w+%%?/', $title ) ) {
                $result['title'] = $title;
            }
            if ( $desc && ! preg_match( '/%%?\w+%%?/', $desc ) ) {
                $result['description'] = $desc;
            }

            if ( $result['title'] || $result['description'] ) {
                break;
            }
        }

        return $result;
    }
}
