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
 * Handles URL language prefixing and detection.
 */
class Transleti_Url_Converter {

    private array $settings;
    private ?string $abs_home = null;
    private ?string $original_path = null;
    private bool $skip_home_prefix = false; // Skip prefix for home URL (prevents redirect loop)
    private bool $lang_home_request = false; // Request was /{lang}/, with or without a query string
    private bool $in_parse_request = false; // True during WP::parse_request — prevents home_path/slug clash

    /** @var string|null Store the original REQUEST_URI before any stripping */
    private ?string $raw_request_uri = null;

    public function __construct( array $settings ) {
        $this->settings = $settings;
    }

    /**
     * Add language code as subdirectory to home_url.
     * Hooked to 'home_url' filter.
     */
    public function add_language_to_home_url( $url, $path = '', $orig_scheme = null, $blog_id = null ): string {
        // Static recursion guard
        static $in_filter = false;
        if ( $in_filter ) {
            return $url;
        }

        global $transleti_current_language;

        if ( empty( $transleti_current_language ) ) {
            return $url;
        }

        // Don't add prefix to default language unless setting says so
        if ( ( $this->settings['add_subdirectory_to_default'] ?? 'no' ) === 'no' && $transleti_current_language === $this->settings['default_language'] ) {
            return $url;
        }

        // Don't modify admin, sitemap, or file URLs.
        // Also skip when the CURRENT request is a sitemap — SEOPress calls
        // get_home_url() with empty path and concatenates "/sitemaps.xml",
        // which would otherwise produce "/en/sitemaps.xml" with our prefix.
        if ( $this->is_admin_request() || $this->is_sitemap_path( $path ) || $this->url_is_file( $path ) || $this->is_sitemap_request() ) {
            return $url;
        }

        // If we stripped a language prefix from the homepage (original_path was /{lang}/),
        // skip adding the prefix here to prevent WordPress canonical redirect loop.
        // WordPress will redirect from / to /{lang}/ but we don't want that if we're already processing /{lang}/.
        // NOTE: We need to keep skip_home_prefix true because redirect_canonical uses it.
        if ( $this->skip_home_prefix && empty( $path ) ) {
            // For canonical redirect check, we need to return a URL that will NOT trigger redirect
            // When skip_home_prefix is true, REQUEST_URI is / (stripped) and we want canonical to also be /
            // So return the abs_home without prefix
            return $url; // Return original url without prefix
        }

        // During WP::parse_request, home_url() is used to compute home_path,
        // which is then stripped from REQUEST_URI/PATH_INFO. We've already
        // stripped the language prefix ourselves, so returning the prefixed
        // URL here makes WP strip a phantom "/{slug}" from the start of the
        // canonical path — corrupting any post slug that happens to begin
        // with the language slug (e.g. "free-translation..." when lang is "fr").
        if ( $this->in_parse_request && empty( $path ) ) {
            return $url;
        }

        $url_slug = $this->get_url_slug( $transleti_current_language );
        if ( empty( $url_slug ) ) {
            return $url;
        }

        $in_filter = true;
        $abs_home  = $this->get_abs_home();
        $in_filter = false;

        $new_url = trailingslashit( trailingslashit( $abs_home ) . $url_slug );

        if ( ! empty( $path ) ) {
            $new_url = trailingslashit( $new_url ) . ltrim( $path, '/' );
        }

        return $new_url;
    }

    /**
     * Redirect to correct language URL if needed.
     * Hooked to 'template_redirect'.
     */
    public function maybe_redirect(): void {
        if ( is_admin() || ( defined( 'DOING_AJAX' ) && DOING_AJAX ) || is_customize_preview() ) {
            return;
        }

        // Never add language prefix to sitemap or robots.txt — search engines
        // fetch those at the root only. /en/robots.txt is a 404.
        if ( $this->is_sitemap_request() || $this->is_robots_request() ) {
            return;
        }

        // Only requests WordPress routes through index.php are pages with a
        // language. A direct request to another PHP file must keep its
        // address: WPS Hide Login, for one, answers /wp-login.php by
        // rewriting the request to a made-up path that returns 404, and that
        // path was then "redirected to its language" as /en/-/-/-/-/…
        // instead of reaching the plugin's own redirect.
        $script = isset( $_SERVER['SCRIPT_NAME'] ) ? basename( sanitize_text_field( wp_unslash( $_SERVER['SCRIPT_NAME'] ) ) ) : 'index.php';
        if ( '' !== $script && 'index.php' !== $script ) {
            return;
        }

        global $transleti_current_language;

        // If $transleti_current_language was already set by strip_lang_prefix_from_request(), we're good.
        // No redirect needed — the language prefix was already stripped from REQUEST_URI.
        if ( ! empty( $transleti_current_language ) ) {
            return;
        }

        // $transleti_current_language not set — check URL for language slug
        $lang_from_url = $this->get_lang_from_url_string();

        if ( $lang_from_url === null ) {
            // No language in URL
            if ( $this->settings['add_subdirectory_to_default'] !== 'yes' ) {
                // Don't redirect — let WordPress handle the request as-is
                return;
            }
            $needed_language = $this->settings['default_language'];
        } else {
            // Language found in URL — set it and don't redirect
            $transleti_current_language = $lang_from_url;
            return;
        }

        // Redirect to add language prefix
        $redirect_url = $this->get_url_for_language( $needed_language );
        if ( $redirect_url ) {
            wp_safe_redirect( $redirect_url, 302 );
            exit;
        }
    }

    /**
     * Prevent WordPress canonical redirect when we've stripped the language prefix from homepage.
     * Hooked to 'redirect_canonical'.
     *
     * When visiting /es/, we strip to / and WordPress would redirect / to /es/ (canonical).
     * We intercept by returning false to prevent the redirect entirely.
     */
    public function prevent_canonical_redirect_for_homepage( string $redirect_url ): string {
        if ( ! $this->lang_home_request || empty( $this->raw_request_uri ) ) {
            return $redirect_url;
        }

        // Get the path of the redirect URL
        $parsed_redirect = wp_parse_url( $redirect_url, PHP_URL_PATH );
        $parsed_redirect = untrailingslashit( $parsed_redirect );

        // Get the path of the raw request (original URL with language prefix)
        $raw_path = wp_parse_url( $this->raw_request_uri, PHP_URL_PATH );
        $raw_path = untrailingslashit( $raw_path );

        // If redirect URL path matches our original language-prefixed path, prevent redirect
        // This means WordPress is redirecting / to /es/ (or similar)
        if ( $parsed_redirect === $raw_path ) {
            // Return false to prevent the redirect entirely
            return false;
        }

        return $redirect_url;
    }

    /**
     * Detect the current language from the URL and set the global.
     * Called early to set $transleti_current_language.
     *
     * NOTE: If $transleti_current_language is already set (by strip_lang_prefix_from_request),
     * this will NOT overwrite it. The URL detection is unreliable after the
     * REQUEST_URI has been stripped.
     */
    public function detect_language(): void {
        global $transleti_current_language;

        // Don't overwrite if already set (e.g. by strip_lang_prefix_from_request)
        if ( ! empty( $transleti_current_language ) ) {
            return;
        }

        $lang_from_url = $this->get_lang_from_url_string();

        if ( $lang_from_url !== null ) {
            $transleti_current_language = $lang_from_url;
        } else {
            $transleti_current_language = $this->settings['default_language'];
        }
    }

    /**
     * Strip language prefix from REQUEST_URI so WordPress resolves the correct page.
     * Must run very early (plugins_loaded priority 2) before WP parses the request.
     */
    public function strip_lang_prefix_from_request(): void {
        if ( is_admin() || ( defined( 'DOING_AJAX' ) && DOING_AJAX ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
            return;
        }

        $request_uri = isset( $_SERVER['REQUEST_URI'] )
            ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) )
            : '/';
        $path        = wp_parse_url( $request_uri, PHP_URL_PATH );

        if ( empty( $path ) || $path === '/' ) {
            return;
        }

        // WordPress in a subdirectory: the language slug comes after the
        // install path (/blog/en/about/), so look for it in the part below it
        // and put the install path back when rewriting the request.
        $base     = self::home_path();
        $rel_path = self::strip_home_path( $path );

        $segments = array_filter( explode( '/', $rel_path ) );
        if ( empty( $segments ) ) {
            return;
        }

        $first = reset( $segments );

        $add_subdir = ( $this->settings['add_subdirectory_to_default'] ?? 'no' ) === 'yes';

        // Check if first segment is a language slug
        foreach ( $this->settings['url_slugs'] as $lang_code => $slug ) {
            if ( $slug !== $first ) {
                continue;
            }
            // Skip default language's own slug only when subdirectory is disabled
            if ( $lang_code === $this->settings['default_language'] && ! $add_subdir ) {
                continue;
            }

            global $transleti_current_language;
            $transleti_current_language = $lang_code;

            // Store original path before stripping (for use in footer etc.).
            // It keeps the install path, so origin + original_path is the URL
            // the visitor actually requested.
            $this->original_path = $path;

            // Store raw REQUEST_URI before stripping (for redirect_canonical hook)
            $this->raw_request_uri = $request_uri;

            // If stripping leaves just '/' (i.e., original URL was /{lang}/ for homepage),
            // set flag to skip adding prefix to home_url() to prevent redirect loop
            $stripped_rel = preg_replace( '#^/' . preg_quote( $slug, '#' ) . '(/|$)#', '/', $rel_path );
            $query = wp_parse_url( $request_uri, PHP_URL_QUERY );
            if ( $stripped_rel === '/' ) {
                $this->lang_home_request = true;
                // Only the bare /{lang}/ gets the unprefixed home URL. With a
                // query string (/{lang}/?download_link=…, /{lang}/?s=…) the
                // homepage is acting as a handler, and home_url() must be the
                // same as on every other page of that language: themes that
                // encrypt or sign links with home_url() (Appyn's download
                // links) made the link on /pt-br/app/download/ with
                // ".../pt-br" and could not read it back here. The canonical
                // redirect is still stopped by
                // prevent_canonical_redirect_for_homepage().
                if ( empty( $query ) ) {
                    $this->skip_home_prefix = true;
                }
            }
            $stripped = $base . $stripped_rel;

            // Remove the language prefix from REQUEST_URI
            $_SERVER['REQUEST_URI'] = $stripped . ( $query ? '?' . $query : '' );

            if ( isset( $_SERVER['REDIRECT_URL'] ) ) {
                $_SERVER['REDIRECT_URL'] = $stripped;
            }

            // PATH_INFO is set by OLS/Apache and WP::parse_request prefers it
            // over REQUEST_URI. If we leave PATH_INFO with the lang prefix,
            // WP routes the original (untranslated) slug → 404. Strip too.
            // Bug repro: /fr/libre-traduction-plugin-for-wordpress/ → 404
            // because home_path "/fr" was stripped by WP from PATH_INFO
            // leaving the wrong slug.
            if ( isset( $_SERVER['PATH_INFO'] ) ) {
                $_SERVER['PATH_INFO'] = $stripped;
            }
            return;
        }
    }


    /**
     * Filter for `mod_rewrite_rules`: keep the language out of .htaccess.
     *
     * WordPress builds the rewrite block from home_url(), which this class
     * filters to add the current language prefix. So whenever the rules are
     * regenerated while a translated page is being served — saving permalinks,
     * activating a plugin, any flush_rewrite_rules() — the language ends up
     * baked into the file:
     *
     *     RewriteBase /pl/
     *     RewriteRule . /pl/index.php [L]
     *
     * Every pretty permalink on the site then points at a directory that does
     * not exist, and the whole site 404s except the front page. Worse, it is
     * silent: nothing is logged, and the running server keeps serving from its
     * cached rules, so the damage only surfaces at the next restart — hours or
     * weeks later, with no obvious connection to what caused it. That is exactly
     * how it happened here: written at 00:38, noticed at 14:21.
     *
     * Rather than trying to spot every context that can trigger a flush, the
     * rules are corrected on the way out. The base is rebuilt from the RAW home
     * (get_abs_home(), which bypasses our own filter), so a WordPress installed
     * in a subdirectory keeps its real base and only the language disappears.
     *
     * @param string $rules The generated mod_rewrite block.
     * @return string
     */
    public function strip_language_from_rewrite_rules( $rules ) {
        if ( ! is_string( $rules ) || '' === $rules ) {
            return $rules;
        }

        $path = wp_parse_url( $this->get_abs_home(), PHP_URL_PATH );
        $base = ( is_string( $path ) && '' !== $path ) ? trailingslashit( $path ) : '/';

        $rules = preg_replace( '#^(\s*RewriteBase\s+).*$#mi', '${1}' . $base, $rules );
        $rules = preg_replace(
            '#^(\s*RewriteRule\s+\.\s+).*index\.php(\s*\[L\])$#mi',
            '${1}' . $base . 'index.php${2}',
            $rules
        );

        return $rules;
    }

    public function get_original_path(): string {
        return $this->original_path ?? '';
    }

    /**
     * Path of a WordPress installed in a subdirectory, e.g. "/blog" for
     * http://example.com/blog. Empty string when WordPress lives at the root.
     *
     * Read from the raw "home" option so the language prefix added by our own
     * home_url filter never leaks in.
     */
    public static function home_path(): string {
        $path = wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH );
        if ( ! is_string( $path ) ) {
            return '';
        }
        $path = '/' . trim( $path, '/' );
        return '/' === $path ? '' : $path;
    }

    /**
     * Remove the subdirectory install path from the start of a URL path, so the
     * language slug is always the first segment: "/blog/en/about/" → "/en/about/".
     * Paths outside the install directory are returned unchanged.
     */
    public static function strip_home_path( string $path ): string {
        $base = self::home_path();
        if ( '' === $base || '' === $path ) {
            return $path;
        }
        $len = strlen( $base );
        if ( 0 !== strncasecmp( $path, $base, $len ) ) {
            return $path;
        }
        $rest = (string) substr( $path, $len );
        if ( '' === $rest ) {
            return '/';
        }
        return '/' === $rest[0] ? $rest : $path;
    }

    /**
     * Scheme, host and port of the site, without any path: "http://localhost:8080".
     * Append a path that already includes the install directory (such as
     * get_original_path()) to get a full URL.
     */
    public static function site_origin(): string {
        $parts = wp_parse_url( (string) get_option( 'home' ) );
        if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
            return '';
        }
        $origin = ( $parts['scheme'] ?? 'http' ) . '://' . $parts['host'];
        if ( ! empty( $parts['port'] ) ) {
            $origin .= ':' . $parts['port'];
        }
        return $origin;
    }

    /**
     * Mark that we are entering WP::parse_request. Hooked to do_parse_request
     * filter (fires at the very top of WP::parse_request, before home_url is
     * read). Returned value is unchanged — this is just a side-effect hook.
     */
    public function mark_parse_request_start( $do_parse ) {
        $this->in_parse_request = true;
        return $do_parse;
    }

    /**
     * Clear the parse-request flag. Hooked to parse_request action (fires at
     * the end of WP::parse_request after home_path stripping is done).
     */
    public function mark_parse_request_end(): void {
        $this->in_parse_request = false;
    }

    /**
     * Get language code from the current URL.
     *
     * @return string|null Language code or null if not found
     */
    public function get_lang_from_url_string( ?string $url = null ): ?string {
        if ( $url === null ) {
            $url = $this->cur_page_url();
        }

        $abs_home = $this->get_abs_home();
        $url_path = trim( $this->path_after_home( $url ), '/' );
        $path_segments = explode( '/', $url_path );

        if ( empty( $path_segments[0] ) ) {
            return null;
        }

        $first_segment = $path_segments[0];

        // Check against url_slugs
        foreach ( $this->settings['url_slugs'] as $lang_code => $slug ) {
            if ( $slug === $first_segment ) {
                return $lang_code;
            }
        }

        return null;
    }

    /**
     * Get URL for a specific language.
     */
    public function get_url_for_language( string $language, ?string $url = null ): string {
        if ( $url === null ) {
            $url = $this->cur_page_url();
        }

        $abs_home = $this->get_abs_home();

        // Remove any existing language slug
        $url_without_lang = $this->remove_lang_from_url( $url );

        // Get the path after home
        $path = trim( $this->path_after_home( $url_without_lang ), '/' );

        // Translate path segments to the target language's slugs. By the time
        // the switcher runs on /es/caracteristicas/, $_SERVER['REQUEST_URI']
        // has been rewritten by translate_request_uri() to the canonical
        // /features/ path, so $path arrives here as the default-lang slug.
        // Without this step the switcher would just prepend /pt/ → /pt/features/
        // — keeping the English slug under the PT prefix, which Google would
        // index as a duplicate of the EN version.
        $path = $this->translate_path_for_language( $path, $language );

        // Add new language slug
        if ( $language === $this->settings['default_language'] && $this->settings['add_subdirectory_to_default'] === 'no' ) {
            $new_url = trailingslashit( $abs_home );
        } else {
            $slug    = $this->get_url_slug( $language );
            $new_url = trailingslashit( $abs_home ) . $slug . '/';
        }

        if ( ! empty( $path ) ) {
            $new_url .= $path;
            // Preserve trailing slash if original had one
            if ( substr( $url, -1 ) === '/' ) {
                $new_url = trailingslashit( $new_url );
            }
        }

        return $new_url;
    }

    /**
     * Translate each segment of a default-lang path to the target language's
     * translated slug (_transleti_slug_{iso} post meta). Hierarchical pages are
     * handled because each segment is a post_name we look up independently.
     *
     * @param string $path     Unprefixed path with default-lang slugs (e.g. "features").
     * @param string $language Target language code (e.g. "pt_BR").
     */
    private function translate_path_for_language( string $path, string $language ): string {
        if ( $path === '' ) {
            return $path;
        }
        if ( ( $this->settings['translate_slugs'] ?? 'no' ) !== 'yes' ) {
            return $path;
        }
        if ( $language === ( $this->settings['default_language'] ?? '' ) ) {
            return $path; // default lang already uses canonical post_name
        }

        $languages = Transleti_Core::get_instance()->get_component( 'languages' );
        if ( ! $languages ) {
            return $path;
        }
        $iso = $languages->get_iso_code( $language );
        if ( $iso === '' ) {
            return $path;
        }

        $segments = explode( '/', trim( $path, '/' ) );
        if ( empty( $segments ) ) {
            return $path;
        }

        // Per-request cache to keep the switcher loop (one call per published
        // language) from re-querying the same segments.
        static $cache = [];
        global $wpdb;
        $changed = false;
        foreach ( $segments as $idx => $seg ) {
            if ( $seg === '' ) {
                continue;
            }
            $cache_key = $iso . '|' . $seg;
            if ( ! array_key_exists( $cache_key, $cache ) ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $post_id = (int) $wpdb->get_var( $wpdb->prepare(
                    "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_status IN ('publish','private') ORDER BY ID ASC LIMIT 1",
                    $seg
                ) );
                $translated = '';
                if ( $post_id > 0 && ! Transleti_Core::keeps_original_slug( (string) get_post_type( $post_id ) ) ) {
                    $meta = get_post_meta( $post_id, '_transleti_slug_' . $iso, true );
                    if ( is_string( $meta ) && $meta !== '' ) {
                        $translated = $meta;
                    }
                }
                $cache[ $cache_key ] = $translated;
            }
            $translated = $cache[ $cache_key ];
            if ( $translated !== '' && $translated !== $seg ) {
                $segments[ $idx ] = $translated;
                $changed = true;
            }
        }

        return $changed ? implode( '/', $segments ) : $path;
    }

    /**
     * Remove language slug from a URL.
     */
    public function remove_lang_from_url( string $url ): string {
        $abs_home = $this->get_abs_home();
        $path     = trim( $this->path_after_home( $url ), '/' );

        if ( empty( $path ) ) {
            return $url;
        }

        $segments = explode( '/', $path );

        // Check if first segment is a language slug
        foreach ( $this->settings['url_slugs'] as $slug ) {
            if ( $segments[0] === $slug ) {
                array_shift( $segments );
                break;
            }
        }

        $clean_path = implode( '/', $segments );
        return trailingslashit( $abs_home ) . $clean_path;
    }

    /**
     * Get the URL slug for a language.
     */
    public function get_url_slug( string $language ): string {
        return $this->settings['url_slugs'][ $language ] ?? '';
    }

    /**
     * Get the current page URL.
     */
    public function cur_page_url( bool $strip_query = true ): string {
        $host = isset( $_SERVER['HTTP_HOST'] )
            ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) )
            : 'localhost';
        $uri  = isset( $_SERVER['REQUEST_URI'] )
            ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) )
            : '/';
        $url  = ( is_ssl() ? 'https' : 'http' ) . '://' . $host . $uri;

        if ( $strip_query ) {
            $url = strtok( $url, '?' );
        }

        return $url;
    }

    /**
     * Part of $url that comes after the home URL.
     *
     * The home option and the requested URL can disagree on the scheme: a site
     * whose Settings > General address is still http:// but is served over
     * https:// (an SSL plugin redirects, WordPress is never told). A plain
     * str_replace() of the home URL then removes nothing and the whole URL is
     * taken as the path, so the switcher printed
     * https://example.com/https:/example.com/. The prefix is therefore matched
     * ignoring http/https and host letter case, and only on a path boundary.
     *
     * @param string $url Absolute URL on this site.
     * @return string The rest of the URL (path, query), or the URL unchanged
     *                with the old str_replace() behaviour if it is not ours.
     */
    public function path_after_home( string $url ): string {
        $abs_home = $this->get_abs_home();
        $sin      = static function ( string $u ): string {
            return (string) preg_replace( '#^https?:#i', '', $u );
        };
        $home = $sin( $abs_home );
        $rest = $sin( $url );

        if ( '' !== $home && 0 === stripos( $rest, $home ) ) {
            $after = (string) substr( $rest, strlen( $home ) );
            if ( '' === $after || in_array( $after[0], array( '/', '?', '#' ), true ) ) {
                return $after;
            }
        }

        return str_replace( $abs_home, '', $url );
    }

    /**
     * Get the absolute home URL (without any language prefix).
     */
    public function get_abs_home(): string {
        if ( $this->abs_home === null ) {
            // Remove home_url filter temporarily to get the raw URL
            $this->abs_home = rtrim( get_option( 'home' ), '/' );
        }
        return $this->abs_home;
    }

    /**
     * Add hreflang tags to <head>.
     * Hooked to 'wp_head'.
     */
    public function add_hreflang_to_head(): void {
        $lang_obj = Transleti_Core::get_instance()->get_component( 'languages' );
        if ( ! $lang_obj ) {
            return;
        }

        // Bidirectional confirmation: every page must list ALL versions
        // including itself + the default language. Same code logic as the
        // sitemap (Transleti_Seo_Pack::get_hreflang_entries) so the two sources
        // agree byte-for-byte — Google rejects mismatches.
        $all_locales = array_unique( array_merge(
            [ $this->settings['default_language'] ],
            $this->settings['translation_languages'] ?? [],
            $this->settings['publish_languages'] ?? []
        ) );

        foreach ( $all_locales as $language ) {
            $hreflang = $lang_obj->get_hreflang_code( $language );
            $url      = $this->get_url_for_language( $language );
            echo '<link rel="alternate" hreflang="' . esc_attr( $hreflang ) . '" href="' . esc_url( $url ) . '" />' . "\n";
        }

        // x-default → default language URL.
        $default_url = $this->get_url_for_language( $this->settings['default_language'] );
        echo '<link rel="alternate" hreflang="x-default" href="' . esc_url( $default_url ) . '" />' . "\n";
    }

    /**
     * Check if current request is an admin request.
     * Uses is_admin() and REQUEST_URI instead of admin_url() to avoid recursion
     * (admin_url() calls home_url() which triggers our filter again).
     */
    private function is_admin_request(): bool {
        if ( is_admin() ) {
            return true;
        }
        $uri = isset( $_SERVER['REQUEST_URI'] )
            ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) )
            : '';
        return strpos( $uri, '/wp-admin' ) !== false || strpos( $uri, '/wp-login' ) !== false;
    }

    /**
     * Check if a path looks like a sitemap.
     */
    private function is_sitemap_path( string $path ): bool {
        return strpos( $path, 'sitemap' ) !== false && strpos( $path, '.xml' ) !== false;
    }

    /**
     * Check whether the CURRENT request is for a sitemap (REQUEST_URI based).
     * Catches the SEOPress case where get_home_url() is called with no path
     * to build sub-sitemap URLs by concatenation.
     */
    private function is_sitemap_request(): bool {
        $uri = isset( $_SERVER['REQUEST_URI'] )
            ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) )
            : '';
        if ( $uri === '' ) {
            return false;
        }
        return (bool) preg_match( '#(?:^|/)(?:[a-z0-9_-]+-)?sitemap[a-z0-9_.-]*\.xml(?:[?]|$)#i', $uri );
    }

    /**
     * Check whether the CURRENT request is for /robots.txt.
     */
    private function is_robots_request(): bool {
        $uri = isset( $_SERVER['REQUEST_URI'] )
            ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) )
            : '';
        if ( $uri === '' ) {
            return false;
        }
        $path = wp_parse_url( $uri, PHP_URL_PATH );
        return $path === '/robots.txt';
    }

    /**
     * Check if URL points to a file (has extension).
     */
    public function url_is_file( string $url ): bool {
        $path = wp_parse_url( $url, PHP_URL_PATH );
        if ( ! $path ) {
            return false;
        }
        $ext = pathinfo( $path, PATHINFO_EXTENSION );
        $file_extensions = [ 'js', 'css', 'png', 'jpg', 'jpeg', 'gif', 'svg', 'webp', 'ico', 'woff', 'woff2', 'ttf', 'eot', 'pdf', 'zip', 'mp3', 'mp4', 'webm', 'map' ];
        return in_array( strtolower( $ext ), $file_extensions, true );
    }

    /**
     * Check if a URL is external.
     */
    public function is_external_link( string $url ): bool {
        $home = $this->get_abs_home();
        $home_host = wp_parse_url( $home, PHP_URL_HOST );
        $url_host  = wp_parse_url( $url, PHP_URL_HOST );

        if ( $url_host === null ) {
            return false; // relative URL
        }

        return $url_host !== $home_host;
    }
}
