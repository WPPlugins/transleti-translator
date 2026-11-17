<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Automatic language detection from browser Accept-Language header.
 * Redirects first-time visitors to their preferred language.
 */
class Transleti_Language_Detection {

    private array $settings;
    private const COOKIE_NAME = 'transleti_lang_redirect';
    /** Remembers the language the visitor was actually browsing, not just that we redirected once. */
    private const PREF_COOKIE = 'transleti_lang';

    /** Query flag the switcher adds to its link to the default language. */
    public const CHOICE_ARG = 'transleti_choice';

    /**
     * Switcher link for a language.
     *
     * The default language has no prefix, so its link is the plain address —
     * the same one a currency switcher or a "home" link lands on, where the
     * remembered language is honoured. Without a mark, choosing the default
     * language from the switcher looked exactly like that and sent the visitor
     * straight back to the language they were leaving. The flag only appears
     * when visitor-language detection is on (otherwise nothing redirects) and
     * is removed again by a redirect before the page is served.
     */
    public static function switcher_url( string $url, string $lang, array $settings ): string {
        if ( ( $settings['auto_detect_language'] ?? 'no' ) !== 'yes' ) {
            return $url;
        }
        if ( $lang !== ( $settings['default_language'] ?? '' ) ) {
            return $url;
        }
        if ( ( $settings['add_subdirectory_to_default'] ?? 'no' ) === 'yes' ) {
            return $url; // the default language has its own prefix: already explicit
        }
        return add_query_arg( self::CHOICE_ARG, '1', $url );
    }

    public function __construct( array $settings ) {
        $this->settings = $settings;
    }

    /**
     * Tell page caches not to store the bare root while detection is enabled.
     *
     * Only the root is protected: every language URL is stable per visitor and
     * should absolutely stay cacheable — that is where the speed comes from.
     */
    public function keep_root_uncached(): void {
        if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
            return;
        }

        // Ask the URL converter, never the path — the same trap maybe_redirect()
        // documents above. By the time this runs, strip_lang_prefix_from_request()
        // has rewritten REQUEST_URI from /es/ to /, so a language page looks
        // exactly like the bare root. Reading the path directly made this method
        // flag EVERY translated page as uncacheable, which threw away the whole
        // benefit: /es/ stopped being cached at all. get_original_path() is
        // non-empty only when a prefix was really stripped, which is the question.
        $url_converter = Transleti_Core::get_instance()->get_component( 'url_converter' );
        if ( ! $url_converter || '' !== $url_converter->get_original_path() ) {
            return;
        }

        // Ecosystem-wide constant, not a name this plugin owns: every cache plugin
        // looks for this exact spelling, so prefixing it would mean none of them
        // sees it and the entry page gets cached anyway.
        if ( ! defined( 'DONOTCACHEPAGE' ) ) {
            define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Ecosystem-wide constant read by third-party cache plugins.
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache plugin hook.
        do_action( 'litespeed_control_set_nocache', 'Transleti: language auto-detection on root' );
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WP Rocket plugin hook.
        do_action( 'wp_rocket_no_cache' );
    }

    /**
     * Register hooks.
     */
    public function register_hooks(): void {
        if ( $this->settings['auto_detect_language'] !== 'yes' ) {
            return;
        }

        // Priority 0: BEFORE Transleti_Url_Converter::maybe_redirect() (priority 1),
        // which sends a bare / to the default language's prefix when
        // add_subdirectory_to_default is on. Running after it meant detection never
        // saw the bare root — it only ever ran on the already-prefixed URL, where a
        // visitor has by definition already stated a language. Detect where there is
        // no preference yet, and nowhere else.
        add_action( 'template_redirect', [ $this, 'maybe_redirect' ], 0 );

        // Never let a page cache store the bare root while detection is on.
        //
        // Detection answers the same URL differently for each visitor, so a cached
        // copy freezes whichever language the first visitor happened to get: every
        // later visitor is handed that one and detection silently stops working.
        // Reproduced with LiteSpeed: first visitor (Spanish) was redirected to
        // /es/, and from then on a German visitor got the stored copy instead of
        // /de/. The site owner would have no way of knowing.
        //
        // Declared here rather than left to documentation: most people run a cache
        // without configuring exclusions, and this must be right by default.
        add_action( 'template_redirect', [ $this, 'keep_root_uncached' ], 1 );
    }

    /**
     * Redirect to detected language if first visit.
     */
    public function maybe_redirect(): void {
        // Skip admin, AJAX, cron, REST API, robots.txt, sitemaps
        if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
            return;
        }

        // Mark the root uncacheable HERE, before anything below can redirect and
        // exit. The same guard is also hooked at priority 1, but this method runs
        // at priority 0 and ends in wp_redirect() + exit, so on the root — the one
        // URL that must never be cached — priority 1 was never reached. Measured
        // on a live LiteSpeed site: the redirect went out advertising
        // "public, max-age=604800", which would freeze the first visitor's
        // language for everyone. The call is self-guarding: it returns
        // immediately on anything that is not the bare root.
        $this->keep_root_uncached();

        // The visitor chose the default language in the switcher: remember it
        // and serve the clean address. Done before the bot check so the flag
        // never stays in an address that could be indexed.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only flag; it only stores the visitor's own language choice.
        if ( isset( $_GET[ self::CHOICE_ARG ] ) ) {
            $default = (string) ( $this->settings['default_language'] ?? '' );
            if ( '' !== $default && ! headers_sent() ) {
                setcookie( self::PREF_COOKIE, $default, time() + 30 * DAY_IN_SECONDS, '/', '', is_ssl(), true );
                $this->set_cookie();
                nocache_headers();
                $request_uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
                $clean       = remove_query_arg( self::CHOICE_ARG, home_url( Transleti_Url_Converter::strip_home_path( (string) $request_uri ) ) );
                wp_safe_redirect( $clean, 302 );
                exit;
            }
        }

        // Skip search engine bots and crawlers. They don't carry cookies between
        // requests, so without this they'd hit the redirect on every crawl of /
        // — and could see different destinations depending on Accept-Language,
        // which Google flags as inconsistent canonical behavior. Letting bots
        // see the default language directly (no redirect) is the SEO-safe path.
        if ( $this->is_bot() ) {
            return;
        }

        $request_uri = isset( $_SERVER['REQUEST_URI'] )
            ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) )
            : '/';

        $url_converter = Transleti_Core::get_instance()->get_component( 'url_converter' );

        // A language prefix in the URL is a stated preference. Never override it.
        //
        // This has to be asked of the URL converter, not of the path: by the time
        // we run, strip_lang_prefix_from_request() has already rewritten
        // REQUEST_URI from /en/ to /, so an explicit /en/ is indistinguishable
        // from a bare / down below. get_original_path() is non-empty ONLY when a
        // prefix was actually stripped, which is precisely the question.
        //
        // The guard below this one only catches NON-default languages, so with
        // add_subdirectory_to_default = yes the default language's own prefix fell
        // through: a visitor who deliberately clicked English landed on /en/ and
        // was bounced straight to their browser's language. Choosing a language
        // and being ignored is worse than not offering the choice.
        if ( $url_converter && '' !== $url_converter->get_original_path() ) {
            $this->remember_language();
            $this->set_cookie();
            return;
        }

        // Bare root, and the visitor has browsed a language before: honour THAT,
        // never the browser header.
        //
        // Without this, anything that drops someone back on / turns a deliberate
        // choice into a fresh guess. Seen with a currency switcher whose script
        // navigates to the site root: the visitor was reading /en/, clicked a
        // currency, and landed in Spanish because that is what their browser asks
        // for. The old cookie only recorded THAT we had redirected, not WHERE to,
        // so it could not answer this question.
        $path_now = Transleti_Url_Converter::strip_home_path( (string) wp_parse_url( $request_uri, PHP_URL_PATH ) );
        if ( ( $path_now === '/' || $path_now === '' ) && ! empty( $_COOKIE[ self::PREF_COOKIE ] ) ) {
            $pref = sanitize_text_field( wp_unslash( $_COOKIE[ self::PREF_COOKIE ] ) );
            $langs = (array) ( $this->settings['translation_languages'] ?? [] );
            if ( in_array( $pref, $langs, true ) && $pref !== $this->settings['default_language'] ) {
                $slug = $this->settings['url_slugs'][ $pref ] ?? '';
                if ( '' !== $slug && $url_converter ) {
                    $this->set_cookie();
                    if ( ! headers_sent() ) {
                        header( 'Vary: Accept-Language', false );
                    }
                    wp_safe_redirect(
                        $url_converter->get_url_for_language( $pref, trailingslashit( $url_converter->get_abs_home() ) ),
                        302
                    );
                    exit;
                }
            }
            if ( in_array( $pref, $langs, true ) ) {
                // Preference IS the default language: stay put, do not detect.
                $this->set_cookie();
                return;
            }
        }

        // Skip if the visitor is already on a non-default language page.
        //
        // We read the current language from the global that
        // strip_lang_prefix_from_request() set on init, NOT from REQUEST_URI:
        // by the time template_redirect fires, that function has already
        // rewritten $_SERVER['REQUEST_URI'] from /es/ to / (stripping the
        // language prefix). Re-parsing the stripped URI would always return the
        // default language, so the detector would treat /es/ as the default
        // homepage and redirect it to /es/ again — an infinite loop that was
        // only broken by the redirect cookie. That cookie is unreliable across
        // the www → non-www 301 (different cookie host), which is why
        // www.transleti.com looped. The global is host-agnostic and accurate.
        global $transleti_current_language;
        if (
            ! empty( $transleti_current_language )
            && $transleti_current_language !== $this->settings['default_language']
        ) {
            $this->set_cookie();
            return;
        }

        // Only redirect on the homepage or if no specific page is requested
        $path = Transleti_Url_Converter::strip_home_path( (string) wp_parse_url( $request_uri, PHP_URL_PATH ) ); // Root of a subdirectory install counts as the homepage.
        if ( $path !== '/' && $path !== '' ) {
            // Only redirect from homepage by default
            return;
        }

        // Only now: if we already sent this visitor somewhere once and they have
        // no stored preference, don't do it again. Checked AFTER the preference
        // block on purpose — a stored choice must win over "already redirected",
        // or someone who picked Spanish and gets dropped on / ends up in the
        // default language instead of their own.
        if ( isset( $_COOKIE[ self::COOKIE_NAME ] ) ) {
            return;
        }

        // Detect browser language
        $detected = $this->detect_browser_language();
        if ( ! $detected || $detected === $this->settings['default_language'] ) {
            $this->set_cookie();
            return;
        }

        // Set cookie to prevent redirect loop
        $this->set_cookie();

        // Redirect to detected language homepage
        $slug = $this->settings['url_slugs'][ $detected ] ?? '';
        if ( ! empty( $slug ) ) {
            // Build the target through the URL converter rather than home_url().
            // home_url() is filtered by add_language_to_home_url(), which prefixes
            // the CURRENT language's slug. When add_subdirectory_to_default = yes,
            // the default-language prefix (e.g. /en/) gets prepended to our path,
            // turning home_url('/es/') into /en/es/. get_url_for_language() uses the
            // raw home option (get_abs_home) and strips any existing language slug,
            // so it returns the correct /es/ regardless of the subdirectory setting.
            if ( $url_converter ) {
                $redirect_url = $url_converter->get_url_for_language(
                    $detected,
                    trailingslashit( $url_converter->get_abs_home() )
                );
            } else {
                $redirect_url = home_url( '/' . $slug . '/' );
            }
            // Tell caches/CDNs the response varies by browser language, so
            // they don't serve a 302 → /en/ to a user whose browser is /fr/.
            if ( ! headers_sent() ) {
                header( 'Vary: Accept-Language', false );
            }
            wp_safe_redirect( $redirect_url, 302 );
            exit;
        }
    }

    /**
     * Detect search engine bots and crawlers via User-Agent.
     *
     * This is not anti-cloaking: we serve the same content to bots and humans,
     * we just skip the redirect step so the bot indexes the default-language
     * homepage at "/" consistently.
     */
    private function is_bot(): bool {
        $ua = isset( $_SERVER['HTTP_USER_AGENT'] )
            ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) )
            : '';
        if ( $ua === '' ) {
            return false;
        }
        // Common search/SEO/social crawlers. Case-insensitive.
        return (bool) preg_match(
            '/bot|crawl|spider|slurp|googlebot|bingbot|yandex|baidu|duckduck|ahrefs|semrush|mj12|facebookexternalhit|twitterbot|linkedinbot|applebot/i',
            $ua
        );
    }

    /**
     * Parse browser Accept-Language and find best match.
     *
     * @return string|null WP locale or null
     */
    public function detect_browser_language(): ?string {
        $accept = isset( $_SERVER['HTTP_ACCEPT_LANGUAGE'] )
            ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) )
            : '';
        if ( $accept === '' ) {
            return null;
        }

        // Parse Accept-Language header: en-US,en;q=0.9,es;q=0.8
        $browser_langs = [];
        $parts = explode( ',', $accept );
        foreach ( $parts as $part ) {
            $part = trim( $part );
            $q    = 1.0;

            if ( preg_match( '/;q=([0-9.]+)/', $part, $m ) ) {
                $q    = (float) $m[1];
                $part = preg_replace( '/;q=.*$/', '', $part );
            }

            $browser_langs[ trim( $part ) ] = $q;
        }

        // Sort by quality descending
        arsort( $browser_langs, SORT_NUMERIC );

        $languages = Transleti_Core::get_instance()->get_component( 'languages' );
        $available = $this->settings['translation_languages'];

        foreach ( $browser_langs as $browser_code => $quality ) {
            $match = $this->match_language( $browser_code, $available, $languages );
            if ( $match ) {
                return $match;
            }
        }

        return null;
    }

    /**
     * Match a browser language code to available languages.
     *
     * @param string $browser_code e.g. "es-ES", "fr", "pt-BR"
     * @param array  $available    Array of WP locales
     */
    private function match_language( string $browser_code, array $available, Transleti_Languages $languages ): ?string {
        // Normalize: es-ES → es_ES
        $normalized = str_replace( '-', '_', $browser_code );

        // Exact match: es_ES → es_ES
        if ( in_array( $normalized, $available, true ) ) {
            return $normalized;
        }

        // Short code match: es → es_ES
        $short = strtolower( substr( $normalized, 0, 2 ) );
        foreach ( $available as $locale ) {
            $iso = $languages->get_iso_code( $locale );
            if ( $iso === $short ) {
                return $locale;
            }
        }

        return null;
    }

    /**
     * Set the redirect cookie (24h expiry).
     */
    /** Store the language the visitor is actually reading, for 30 days. */
    private function remember_language(): void {
        global $transleti_current_language;
        if ( empty( $transleti_current_language ) || headers_sent() ) {
            return;
        }
        $stored = isset( $_COOKIE[ self::PREF_COOKIE ] )
            ? sanitize_text_field( wp_unslash( $_COOKIE[ self::PREF_COOKIE ] ) )
            : '';
        if ( $stored === $transleti_current_language ) {
            return;
        }
        setcookie( self::PREF_COOKIE, $transleti_current_language, time() + 30 * DAY_IN_SECONDS, '/', '', is_ssl(), true );
    }

    private function set_cookie(): void {
        if ( headers_sent() ) {
            return;
        }

        // Only if the visitor does not already carry it.
        //
        // Re-sending it on every page view made every translated page
        // uncacheable: a page cache cannot store a response that sets a cookie,
        // since the cookie is specific to that visitor. Measured on transleti.com
        // with LiteSpeed — every page came back uncached and the site was no
        // faster with caching enabled than without it, because this one header
        // was on every single response. The cookie only records "this visitor has
        // been redirected once", so writing it again adds nothing.
        if ( isset( $_COOKIE[ self::COOKIE_NAME ] ) ) {
            return;
        }

        setcookie( self::COOKIE_NAME, '1', time() + 86400, '/', '', is_ssl(), true );
        // Keep this request consistent with what the browser will now hold.
        $_COOKIE[ self::COOKIE_NAME ] = '1';
    }
}
