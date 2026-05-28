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

    public function __construct( array $settings ) {
        $this->settings = $settings;
    }

    /**
     * Register hooks.
     */
    public function register_hooks(): void {
        if ( $this->settings['auto_detect_language'] !== 'yes' ) {
            return;
        }

        add_action( 'template_redirect', [ $this, 'maybe_redirect' ], 2 );
    }

    /**
     * Redirect to detected language if first visit.
     */
    public function maybe_redirect(): void {
        // Skip admin, AJAX, cron, REST API, robots.txt, sitemaps
        if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
            return;
        }

        // Skip search engine bots and crawlers. They don't carry cookies between
        // requests, so without this they'd hit the redirect on every crawl of /
        // — and could see different destinations depending on Accept-Language,
        // which Google flags as inconsistent canonical behavior. Letting bots
        // see the default language directly (no redirect) is the SEO-safe path.
        if ( $this->is_bot() ) {
            return;
        }

        // Skip if already redirected (cookie set)
        if ( isset( $_COOKIE[ self::COOKIE_NAME ] ) ) {
            return;
        }

        $request_uri = isset( $_SERVER['REQUEST_URI'] )
            ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) )
            : '/';

        // Skip if user is already on a non-default language page
        $url_converter = Transleti_Core::get_instance()->get_component( 'url_converter' );
        if ( $url_converter ) {
            $current_lang = $url_converter->get_lang_from_url_string( $request_uri );
            if ( $current_lang && $current_lang !== $this->settings['default_language'] ) {
                $this->set_cookie();
                return;
            }
        }

        // Only redirect on the homepage or if no specific page is requested
        $path = wp_parse_url( $request_uri, PHP_URL_PATH );
        if ( $path !== '/' && $path !== '' ) {
            // Only redirect from homepage by default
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
            $redirect_url = home_url( '/' . $slug . '/' );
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
    private function set_cookie(): void {
        if ( headers_sent() ) {
            return;
        }
        setcookie( self::COOKIE_NAME, '1', time() + 86400, '/', '', is_ssl(), true );
    }
}
