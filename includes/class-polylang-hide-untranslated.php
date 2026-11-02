<?php
/**
 * Polylang connector — "translation in progress" gate.
 *
 * Holds a page back until it is genuinely ready in that language, instead of
 * serving something half in the source language. What matters is search
 * engines: a page indexed with an English title and description in the Spanish
 * results is damage that outlives the translation, and Google has nothing to
 * de-index afterwards because the URL stays valid.
 *
 * Same policy as the other two connectors, on purpose — the minimum to go live
 * is the content plus the SEO title and description. Odd leftover interface
 * strings are fine: they fill in on the next tick and never affect indexing.
 *
 * @package Transleti
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Transleti_Polylang_Hide_Untranslated {

    public function __construct() {
        add_action( 'template_redirect', [ $this, 'maybe_show_pending_page' ], 5 );
    }

    public function maybe_show_pending_page(): void {
        if ( is_admin() || ! function_exists( 'pll_current_language' ) ) {
            return;
        }

        // Listings (blog index, archives) have no single post to inspect, so they
        // are gated on the language as a whole. They were the first thing many
        // visitors and crawlers land on, and they are not is_singular().
        $is_listing = ( is_home() || is_archive() || is_post_type_archive() ) && ! is_singular();
        if ( ! is_singular() && ! $is_listing ) {
            return;
        }

        if ( php_sapi_name() === 'cli' || defined( 'WP_CLI' ) ) {
            return;
        }
        if ( ( defined( 'DOING_AJAX' ) && DOING_AJAX ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
            return;
        }
        // Form submissions must go through: holding a POST at a 503 loses the
        // visitor's data and looks like the site is broken.
        if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] ) {
            return;
        }
        if ( Transleti_Crawl_Auth::is_crawler() ) {
            return;
        }
        // Our own crawler and health checks come from the box itself.
        $remote = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
        $server = isset( $_SERVER['SERVER_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_ADDR'] ) ) : '';
        if ( in_array( $remote, [ '127.0.0.1', '::1', $server ], true ) ) {
            return;
        }

        $current = pll_current_language();
        $default = pll_default_language();
        if ( ! $current || ! $default || $current === $default ) {
            return;
        }

        if ( $is_listing ) {
            if ( $this->language_has_translated_posts( $current ) ) {
                return;
            }
            transleti_log( sprintf( '[Transleti-PLL-503] blocked listing lang=%s', $current ) );
            Transleti_WPML_Hide_Untranslated::render_pending_page( null, $current, $default );
            exit;
        }

        global $post;
        if ( ! $post ) {
            return;
        }

        $protected = apply_filters( 'transleti_protected_post_types', [ 'page', 'post', 'product' ] );
        if ( ! in_array( $post->post_type, (array) $protected, true ) ) {
            return;
        }
        // Manually curated pages opt out.
        if ( get_post_meta( $post->ID, '_transleti_lock_translation', true ) ) {
            return;
        }

        // Only gate real translations: a post that IS the source, or one with no
        // source behind it, is not ours to hold.
        $translations = pll_get_post_translations( $post->ID );
        $source_id    = isset( $translations[ $default ] ) ? (int) $translations[ $default ] : 0;
        if ( ! $source_id || $source_id === (int) $post->ID ) {
            return;
        }

        // Check 1 — has the translator actually run on this post? Without the
        // marker it is an untouched copy of the source.
        $ready = (bool) get_post_meta( $post->ID, Transleti_Polylang_Translator::TRANSLATED_META, true );

        // Check 2 — the SEO title and description, which is the whole point.
        if ( $ready && $this->has_untranslated_seo( (int) $post->ID, $source_id ) ) {
            $ready = false;
        }

        if ( $ready ) {
            return;
        }

        transleti_log( sprintf( '[Transleti-PLL-503] blocked #%d lang=%s', $post->ID, $current ) );
        Transleti_WPML_Hide_Untranslated::render_pending_page( $post, $current, $default );
        exit;
    }

    /**
     * Has anything at all been translated into this language yet?
     *
     * Readiness signal for listings. Cached briefly so archive hits stay cheap.
     */
    private function language_has_translated_posts( string $lang ): bool {
        $key    = 'transleti_pll_lang_ready_' . sanitize_key( $lang );
        $cached = get_transient( $key );
        if ( false !== $cached ) {
            return 'yes' === $cached;
        }

        $ids = get_posts( [
            'post_type'        => [ 'post', 'page' ],
            'post_status'      => 'publish',
            'numberposts'      => 1,
            'fields'           => 'ids',
            'lang'             => $lang,
            'meta_key'         => Transleti_Polylang_Translator::TRANSLATED_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            'suppress_filters' => false,
        ] );

        $ready = ! empty( $ids );
        set_transient( $key, $ready ? 'yes' : 'no', MINUTE_IN_SECONDS );
        return $ready;
    }

    /**
     * Does this translation still carry the source language's SEO fields?
     *
     * Only values the author actually set count. A post using its SEO plugin's
     * global template has empty meta, and the template resolves from the post
     * title — already translated — so it must never hold the page back.
     */
    private function has_untranslated_seo( int $post_id, int $source_id ): bool {
        $keys = [
            '_yoast_wpseo_title', '_yoast_wpseo_metadesc',
            'rank_math_title', 'rank_math_description',
            '_seopress_titles_title', '_seopress_titles_desc',
            '_aioseo_title', '_aioseo_description',
        ];

        foreach ( $keys as $key ) {
            $source = (string) get_post_meta( $source_id, $key, true );
            if ( '' === trim( $source ) || $this->is_template( $source ) ) {
                continue;
            }
            $mine = (string) get_post_meta( $post_id, $key, true );
            if ( '' === trim( $mine ) || $mine === $source ) {
                return true;
            }
        }

        return $this->aioseo_row_untranslated( $post_id, $source_id );
    }

    /** All in One SEO 4.x keeps per-post SEO in its own table, not in post meta. */
    private function aioseo_row_untranslated( int $post_id, int $source_id ): bool {
        global $wpdb;

        $table = $wpdb->prefix . 'aioseo_posts';
        // Fixed prefix plus AIOSEO's own table name; all values are bound.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        if ( (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
            return false;
        }
        $src = $wpdb->get_row( $wpdb->prepare(
            "SELECT title, description FROM `{$table}` WHERE post_id = %d LIMIT 1", $source_id ) );
        if ( ! $src ) {
            return false;
        }
        $mine = $wpdb->get_row( $wpdb->prepare(
            "SELECT title, description FROM `{$table}` WHERE post_id = %d LIMIT 1", $post_id ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

        foreach ( [ 'title', 'description' ] as $field ) {
            $source_value = (string) ( $src->$field ?? '' );
            if ( '' === trim( $source_value ) || $this->is_template( $source_value ) ) {
                continue;
            }
            $my_value = (string) ( $mine->$field ?? '' );
            if ( '' === trim( $my_value ) || $my_value === $source_value ) {
                return true;
            }
        }
        return false;
    }

    /** An SEO plugin template rather than literal text the author wrote. */
    private function is_template( string $value ): bool {
        return (bool) preg_match( '/%%[a-z_]+%%|%[a-z_]+%|#[a-z_]+/i', $value );
    }
}
