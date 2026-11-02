<?php
/**
 * How Transleti's own crawler proves who it is.
 *
 * The crawler renders every page in every language so TranslatePress records its
 * strings. The "translation pending" gates must let it through, and used to do it
 * by IP (127.0.0.1 or SERVER_ADDR). Behind a proxy, a CDN or a front server the
 * request comes back with a public IP, gets the 503 page, and the page's strings
 * are never recorded — so they are never translated either.
 *
 * Now the crawler sends a per-site secret in a header (headers survive the 301 of
 * a translated slug), and any request carrying it is treated as a crawl: the
 * gates let it through and no page cache keeps the response.
 *
 * @package Transleti
 */

defined( 'ABSPATH' ) || exit;

final class Transleti_Crawl_Auth {

    /** Request header carrying the secret. */
    const HEADER = 'X-Transleti-Crawl-Key';

    /** Option holding the secret (it existed before, but was never filled in). */
    const OPTION = 'transleti_crawl_secret';

    /** @var bool|null Cached answer for this request. */
    private static $is_crawler = null;

    /**
     * The site's crawl secret, created on first use.
     *
     * @return string
     */
    public static function secret() {
        $secret = (string) get_option( self::OPTION, '' );
        if ( strlen( $secret ) < 32 ) {
            $secret = wp_generate_password( 40, false, false );
            update_option( self::OPTION, $secret, true );
        }
        return $secret;
    }

    /**
     * Headers the crawler adds to its requests.
     *
     * @return array
     */
    public static function headers() {
        return array( self::HEADER => self::secret() );
    }

    /**
     * Does this request come from our crawler?
     *
     * @return bool
     */
    public static function is_crawler() {
        if ( null !== self::$is_crawler ) {
            return self::$is_crawler;
        }
        self::$is_crawler = false;

        $key = 'HTTP_' . strtoupper( str_replace( '-', '_', self::HEADER ) );
        if ( empty( $_SERVER[ $key ] ) ) {
            return false;
        }
        $sent   = sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) );
        $secret = (string) get_option( self::OPTION, '' );

        self::$is_crawler = strlen( $secret ) >= 32 && hash_equals( $secret, $sent );
        return self::$is_crawler;
    }

    /**
     * Runs on every request; does nothing unless the crawler header is present.
     */
    public static function boot() {
        if ( ! self::is_crawler() ) {
            return;
        }
        if ( ! defined( 'TRP_CRAWL_REQUEST' ) ) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- TranslatePress's own crawl flag, read by its code and by our gates.
            define( 'TRP_CRAWL_REQUEST', true );
        }
        // A crawl renders pages that may still be untranslated. No page cache
        // may keep that copy and serve it to visitors.
        if ( ! defined( 'DONOTCACHEPAGE' ) ) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress-wide convention honoured by page cache plugins.
            define( 'DONOTCACHEPAGE', true );
        }
        add_action( 'template_redirect', array( __CLASS__, 'no_cache' ), 0 );
    }

    /**
     * Tell LiteSpeed Cache and the browser/proxies not to store this response.
     */
    public static function no_cache() {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's public hook.
        do_action( 'litespeed_control_set_nocache', 'transleti crawl' );
        nocache_headers();
    }
}
