<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Image translation — swap <img src> / srcset per language.
 *
 * Lets admins replace images on translated pages with localized versions
 * (e.g. a Spanish logo, a French screenshot). On render, we walk the DOM,
 * look up each image URL in the DB, and substitute the translated URL.
 *
 * Auto-discovery: any image URL we see during a translated render that isn't
 * yet known gets registered with an empty translation so the admin can fill
 * it in later. The render itself is read-only and cache-warm — no inline
 * inserts on hot path; discovery is queued and flushed once at end of request.
 */
class Transleti_Image_Translation {

    private static ?self $instance = null;

    /** @var array<string, array<string, string|null>> [original_url][lang] => translated_url|''|null  (null = unknown) */
    private array $lookup_cache = [];

    /** @var array<string, true> URLs to insert as discovered (deferred to shutdown) */
    private array $pending_discovery = [];

    /** @var array<string,true> Hashes already inserted this request, to avoid retrying. */
    private array $inserted_hashes = [];

    /** Whether the shutdown discovery flush has been hooked yet. */
    private bool $shutdown_hooked = false;

    public static function get_instance(): self {
        if ( self::$instance === null ) {
            self::$instance = new self();
            self::$instance->ensure_shutdown_hook();
        }
        return self::$instance;
    }

    /**
     * Hook a shutdown handler that flushes discovered URLs into the DB once
     * the page has finished rendering. Idempotent.
     */
    private function ensure_shutdown_hook(): void {
        if ( $this->shutdown_hooked ) {
            return;
        }
        $this->shutdown_hooked = true;
        add_action( 'shutdown', function (): void {
            if ( empty( $this->pending_discovery ) ) {
                return;
            }
            $core = Transleti_Core::get_instance();
            $settings = $core ? $core->get_settings() : [];
            $target_langs = (array) ( $settings['translation_languages'] ?? [] );
            $default_lang = (string) ( $settings['default_language'] ?? '' );
            // Drop the default language — we never want to translate the source.
            $target_langs = array_values( array_filter( $target_langs, static fn( $l ) => $l !== $default_lang ) );

            global $transleti_current_language;
            $current_lang = (string) ( $transleti_current_language ?? '' );
            $this->flush_discoveries( $target_langs, $current_lang );
        }, 100 );
    }

    public static function table_name(): string {
        global $wpdb;
        return $wpdb->prefix . 'transleti_image_translations';
    }

    /** md5(url) — used as compound key (URL too long for unique index). */
    public static function hash_url( string $url ): string {
        return md5( $url );
    }

    /**
     * Look up a translated URL. Returns the replacement URL if set, or null
     * if not translated yet (or unknown). Read-only — never inserts.
     */
    public function get_translation( string $url, string $lang ): ?string {
        if ( $url === '' || $lang === '' ) {
            return null;
        }

        if ( isset( $this->lookup_cache[ $url ][ $lang ] ) ) {
            $cached = $this->lookup_cache[ $url ][ $lang ];
            return ( $cached === '' || $cached === null ) ? null : $cached;
        }

        global $wpdb;
        $table = self::table_name();
        $hash  = self::hash_url( $url );

        // Table name from self::table_name() ($wpdb->prefix + hard-coded suffix); read query, no caching.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT translated_url FROM `{$table}` WHERE url_hash = %s AND lang = %s LIMIT 1",
            $hash,
            $lang
        ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

        $value = $row ? (string) $row->translated_url : '';
        $this->lookup_cache[ $url ][ $lang ] = $value;

        return $value !== '' ? $value : null;
    }

    /**
     * Bulk-fetch translations for many URLs at once. Returns
     * [url => translated_url] for URLs that have a non-empty translation.
     * Also primes the lookup cache.
     */
    public function get_translations_bulk( array $urls, string $lang ): array {
        $urls = array_values( array_unique( array_filter( $urls ) ) );
        if ( empty( $urls ) || $lang === '' ) {
            return [];
        }

        // Use cache where available
        $missing = [];
        $result  = [];
        foreach ( $urls as $u ) {
            if ( isset( $this->lookup_cache[ $u ][ $lang ] ) ) {
                $cached = $this->lookup_cache[ $u ][ $lang ];
                if ( ! empty( $cached ) ) {
                    $result[ $u ] = $cached;
                }
            } else {
                $missing[] = $u;
            }
        }

        if ( empty( $missing ) ) {
            return $result;
        }

        global $wpdb;
        $table  = self::table_name();
        $hashes = array_map( [ self::class, 'hash_url' ], $missing );

        $hash_to_url = [];
        foreach ( $missing as $i => $u ) {
            $hash_to_url[ $hashes[ $i ] ] = $u;
        }

        $placeholders = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
        $params       = $hashes;
        $params[]     = $lang;

        // Table name from self::table_name(); placeholders are %s tokens; values bound via prepare().
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT url_hash, translated_url FROM `{$table}` WHERE url_hash IN ({$placeholders}) AND lang = %s",
            $params
        ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

        $found = [];
        if ( $rows ) {
            foreach ( $rows as $r ) {
                if ( isset( $hash_to_url[ $r->url_hash ] ) ) {
                    $url     = $hash_to_url[ $r->url_hash ];
                    $tr      = (string) $r->translated_url;
                    $this->lookup_cache[ $url ][ $lang ] = $tr;
                    $found[ $url ] = true;
                    if ( $tr !== '' ) {
                        $result[ $url ] = $tr;
                    }
                }
            }
        }

        // Prime cache as empty for URLs we queried but didn't find — and queue
        // them for discovery so the admin sees them in the UI on next page load.
        foreach ( $missing as $u ) {
            if ( ! isset( $found[ $u ] ) ) {
                $this->lookup_cache[ $u ][ $lang ] = '';
                $this->pending_discovery[ $u ] = true;
            }
        }

        return $result;
    }

    /**
     * Insert any newly-seen URLs into the DB with empty translations across
     * all configured target languages. Called once at shutdown to avoid
     * inline writes during render.
     */
    public function flush_discoveries( array $target_langs, string $current_lang ): void {
        if ( empty( $this->pending_discovery ) || empty( $target_langs ) ) {
            return;
        }

        global $wpdb;
        $table = self::table_name();
        $now   = current_time( 'mysql' );

        $rows = [];
        foreach ( array_keys( $this->pending_discovery ) as $url ) {
            $hash = self::hash_url( $url );
            // Skip if we've already inserted this request
            $key = $hash . ':' . $current_lang;
            if ( isset( $this->inserted_hashes[ $key ] ) ) {
                continue;
            }
            foreach ( $target_langs as $lang ) {
                $rows[] = [
                    'url_hash'       => $hash,
                    'original_url'   => $url,
                    'lang'           => $lang,
                    'translated_url' => '',
                    'created_at'     => $now,
                ];
            }
            $this->inserted_hashes[ $key ] = true;
        }

        $this->pending_discovery = [];

        if ( empty( $rows ) ) {
            return;
        }

        // Use INSERT IGNORE to skip duplicates (compound UNIQUE on url_hash+lang).
        $values = [];
        $params = [];
        foreach ( $rows as $r ) {
            $values[] = '(%s,%s,%s,%s,%s)';
            $params[] = $r['url_hash'];
            $params[] = $r['original_url'];
            $params[] = $r['lang'];
            $params[] = $r['translated_url'];
            $params[] = $r['created_at'];
        }

        // Table name comes from self::table_name() which uses $wpdb->prefix
        // and a hard-coded suffix; no untrusted input flows into the table
        // identifier. Values are bound through $wpdb->prepare() below.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO `{$table}` (url_hash, original_url, lang, translated_url, created_at) VALUES " . implode( ',', $values ), $params ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
    }

    /**
     * Set the translated URL for a (original_url, lang) pair. Inserts if missing.
     */
    public function set_translation( string $original_url, string $lang, string $translated_url ): bool {
        if ( $original_url === '' || $lang === '' ) {
            return false;
        }

        global $wpdb;
        $table = self::table_name();
        $hash  = self::hash_url( $original_url );

        // Table name from self::table_name(); read query.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $existing = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM `{$table}` WHERE url_hash = %s AND lang = %s LIMIT 1",
            $hash,
            $lang
        ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

        // Custom plugin table; $wpdb->update/insert handle escaping internally.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        if ( $existing ) {
            $ok = (bool) $wpdb->update(
                $table,
                [ 'translated_url' => $translated_url ],
                [ 'id' => (int) $existing ],
                [ '%s' ],
                [ '%d' ]
            );
        } else {
            $ok = (bool) $wpdb->insert(
                $table,
                [
                    'url_hash'       => $hash,
                    'original_url'   => $original_url,
                    'lang'           => $lang,
                    'translated_url' => $translated_url,
                ],
                [ '%s', '%s', '%s', '%s' ]
            );
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

        // Invalidate cache
        unset( $this->lookup_cache[ $original_url ][ $lang ] );

        return $ok;
    }

    public function delete( int $id ): bool {
        global $wpdb;
        $table = self::table_name();
        // Clear cache entry
        // Table name from self::table_name(); read query.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT original_url, lang FROM `{$table}` WHERE id = %d",
            $id
        ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        if ( $row ) {
            unset( $this->lookup_cache[ $row->original_url ][ $row->lang ] );
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (bool) $wpdb->delete( $table, [ 'id' => $id ], [ '%d' ] );
    }

    /**
     * Delete every row for a given original URL across all languages.
     */
    public function delete_url( string $original_url ): bool {
        if ( $original_url === '' ) {
            return false;
        }
        global $wpdb;
        $table = self::table_name();
        unset( $this->lookup_cache[ $original_url ] );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return false !== $wpdb->delete( $table, [ 'url_hash' => self::hash_url( $original_url ) ], [ '%s' ] );
    }

    /**
     * Return all known images grouped by URL, with each language's translation.
     * Output: [
     *   url => [ 'original' => url, 'translations' => [ lang => [ 'id' => 1, 'translated_url' => '...' ] ] ]
     * ]
     */
    public function get_all_grouped(): array {
        global $wpdb;
        $table = self::table_name();
        // Table name from self::table_name(); admin tab read; no params, no caching.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows  = $wpdb->get_results( "SELECT id, original_url, lang, translated_url FROM `{$table}` ORDER BY original_url ASC, lang ASC" );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        $grouped = [];
        foreach ( (array) $rows as $r ) {
            $u = (string) $r->original_url;
            if ( ! isset( $grouped[ $u ] ) ) {
                $grouped[ $u ] = [
                    'original'     => $u,
                    'translations' => [],
                ];
            }
            $grouped[ $u ]['translations'][ (string) $r->lang ] = [
                'id'             => (int) $r->id,
                'translated_url' => (string) $r->translated_url,
            ];
        }

        return $grouped;
    }

    /**
     * One page of discovered images, optionally filtered by URL or file name.
     *
     * get_all_grouped() loads every row and every language at once, which is
     * fine for a handful of images and unusable once a site has hundreds: the
     * admin page would build thousands of inputs and scroll forever. This reads
     * only the images on the requested page.
     *
     * The search matches anywhere in the original URL, so both a file name
     * ("logo") and a path fragment ("/2026/07/") find what the user means.
     *
     * @param string $search   Free text; empty for no filter.
     * @param int    $page     1-based page number.
     * @param int    $per_page Images per page.
     * @return array{rows: array, total: int}
     */
    public function get_grouped_page( string $search = '', int $page = 1, int $per_page = 10 ): array {
        global $wpdb;

        $table    = self::table_name();
        $page     = max( 1, $page );
        $per_page = max( 1, $per_page );
        $offset   = ( $page - 1 ) * $per_page;
        $search   = trim( $search );

        // Table name comes from self::table_name(); every value is bound below.
        // UnfinishedPrepare: the %s placeholders for the IN () list are built from
        // the number of URLs on the page, so the sniff sees a variable where it
        // expects literal placeholders in the query string.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        if ( '' !== $search ) {
            $like  = '%' . $wpdb->esc_like( $search ) . '%';
            $total = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(DISTINCT original_url) FROM `{$table}` WHERE original_url LIKE %s",
                $like
            ) );
            $urls = $wpdb->get_col( $wpdb->prepare(
                "SELECT DISTINCT original_url FROM `{$table}` WHERE original_url LIKE %s
                  ORDER BY original_url ASC LIMIT %d OFFSET %d",
                $like,
                $per_page,
                $offset
            ) );
        } else {
            $total = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT original_url) FROM `{$table}`" );
            $urls  = $wpdb->get_col( $wpdb->prepare(
                "SELECT DISTINCT original_url FROM `{$table}`
                  ORDER BY original_url ASC LIMIT %d OFFSET %d",
                $per_page,
                $offset
            ) );
        }

        $grouped = [];
        if ( ! empty( $urls ) ) {
            $ph   = implode( ',', array_fill( 0, count( $urls ), '%s' ) );
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT id, original_url, lang, translated_url FROM `{$table}`
                  WHERE original_url IN ({$ph}) ORDER BY original_url ASC, lang ASC",
                $urls
            ) );
            // Seed in page order so the table keeps the ORDER BY above.
            foreach ( $urls as $u ) {
                $grouped[ (string) $u ] = [ 'original' => (string) $u, 'translations' => [] ];
            }
            foreach ( (array) $rows as $r ) {
                $grouped[ (string) $r->original_url ]['translations'][ (string) $r->lang ] = [
                    'id'             => (int) $r->id,
                    'translated_url' => (string) $r->translated_url,
                ];
            }
        }
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        return [ 'rows' => $grouped, 'total' => $total ];
    }

    public function count_total(): int {
        global $wpdb;
        $table = self::table_name();
        // Table name from self::table_name(); count query, no params.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $count_distinct = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT url_hash) FROM `{$table}`" );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $count_distinct;
    }

    public function count_translated_for_lang( string $lang ): int {
        global $wpdb;
        $table = self::table_name();
        // Table name from self::table_name(); count with bound %s.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM `{$table}` WHERE lang = %s AND translated_url <> ''",
            $lang
        ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    /**
     * Register admin-post handlers for the Image Translations tab.
     * Idempotent — safe to call from multiple places.
     */
    public static function register_admin_hooks(): void {
        static $registered = false;
        if ( $registered ) {
            return;
        }
        $registered = true;

        add_action( 'admin_post_transleti_save_image_translations', [ self::class, 'handle_save' ] );
        add_action( 'admin_post_transleti_delete_image_translation', [ self::class, 'handle_delete' ] );
    }

    /**
     * Bulk-save handler for the Images tab. Each row in the form posts
     * transleti_img[<original_url>][<lang>] = <translated_url>.
     */
    /**
     * Search term and page number the admin was on, so saving or deleting an
     * image returns to the same spot in the list instead of jumping back to
     * page one — which is unusable when you are working through hundreds.
     *
     * @return array<string,string>
     */
    private static function listing_state(): array {
        $out = [];
        // Read-only navigation state; the surrounding handlers already verify
        // the nonce and capability for the action itself.
        // phpcs:disable WordPress.Security.NonceVerification.Missing
        if ( ! empty( $_POST['transleti_s'] ) ) {
            $out['transleti_s'] = sanitize_text_field( wp_unslash( $_POST['transleti_s'] ) );
        }
        if ( ! empty( $_POST['transleti_paged'] ) ) {
            $out['transleti_paged'] = (string) max( 1, (int) $_POST['transleti_paged'] );
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        return $out;
    }

    public static function handle_save(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Unauthorized.', 'transleti-translator' ) );
        }
        check_admin_referer( 'transleti_save_image_translations' );

        // Multidimensional input: keys (URLs/lang codes) and values (URLs) are
        // each sanitised individually inside the loop with esc_url_raw() and
        // sanitize_text_field(). The outer wp_unslash() removes magic-quotes
        // slashes from the entire structure before per-leaf sanitisation.
        // phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $posted = isset( $_POST['transleti_img'] ) && is_array( $_POST['transleti_img'] )
            ? wp_unslash( $_POST['transleti_img'] )
            : [];
        // phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        if ( is_array( $posted ) ) {
            $self = self::get_instance();
            foreach ( $posted as $original_url => $by_lang ) {
                $original_url = esc_url_raw( (string) $original_url );
                if ( ! is_array( $by_lang ) || $original_url === '' ) {
                    continue;
                }
                foreach ( $by_lang as $lang => $translated_url ) {
                    $lang           = sanitize_text_field( (string) $lang );
                    $translated_url = esc_url_raw( trim( (string) $translated_url ) );
                    // Translated URL is optional — empty just means "no replacement"
                    // and we still want to keep the row so the admin can fill it later.
                    $self->set_translation( $original_url, $lang, $translated_url );
                }
            }
        }

        $redirect = add_query_arg(
            array_merge(
                [ 'page' => 'transleti-translator', 'tab' => 'images', 'transleti_msg' => 'saved' ],
                self::listing_state()
            ),
            admin_url( 'admin.php' )
        );
        wp_safe_redirect( $redirect );
        exit;
    }

    public static function handle_delete(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Unauthorized.', 'transleti-translator' ) );
        }
        check_admin_referer( 'transleti_delete_image_translation' );

        $url = isset( $_POST['original_url'] ) ? esc_url_raw( wp_unslash( $_POST['original_url'] ) ) : '';
        if ( $url !== '' ) {
            self::get_instance()->delete_url( $url );
        }

        $redirect = add_query_arg(
            array_merge(
                [ 'page' => 'transleti-translator', 'tab' => 'images', 'transleti_msg' => 'deleted' ],
                self::listing_state()
            ),
            admin_url( 'admin.php' )
        );
        wp_safe_redirect( $redirect );
        exit;
    }

    /**
     * Walk the DOM and replace image URLs with their translations.
     *
     * Hits: <img src>, <img srcset>, <img data-src>, <source src>, <source srcset>,
     * <a href> if it points directly at an image, inline style="background-image:..."
     *
     * Also discovers new image URLs and queues them for shutdown insertion.
     */
    public function process_dom( DOMXPath $xpath, string $lang ): void {
        if ( $lang === '' ) {
            return;
        }

        // First pass: collect all candidate URLs
        $candidates = [];

        // <img src>, <source src>, etc.
        $simple_attrs = [
            [ 'query' => '//img[@src]',           'attr' => 'src' ],
            [ 'query' => '//img[@data-src]',      'attr' => 'data-src' ],
            [ 'query' => '//img[@data-lazy-src]', 'attr' => 'data-lazy-src' ],
            [ 'query' => '//source[@src]',        'attr' => 'src' ],
        ];

        $simple_nodes = [];
        foreach ( $simple_attrs as $sa ) {
            $nodes = $xpath->query( $sa['query'] );
            if ( $nodes === false ) {
                continue;
            }
            foreach ( $nodes as $node ) {
                if ( $node->hasAttribute( 'data-no-translation' ) ) {
                    continue;
                }
                $val = trim( $node->getAttribute( $sa['attr'] ) );
                if ( $val === '' || ! $this->looks_like_image_url( $val ) ) {
                    continue;
                }
                $candidates[ $val ] = true;
                $simple_nodes[]     = [ 'node' => $node, 'attr' => $sa['attr'] ];
            }
        }

        // srcset attributes (img, source)
        $srcset_nodes = [];
        foreach ( [ 'img', 'source' ] as $tag ) {
            $nodes = $xpath->query( "//{$tag}[@srcset]" );
            if ( $nodes === false ) {
                continue;
            }
            foreach ( $nodes as $node ) {
                if ( $node->hasAttribute( 'data-no-translation' ) ) {
                    continue;
                }
                $srcset = trim( $node->getAttribute( 'srcset' ) );
                if ( $srcset === '' ) {
                    continue;
                }
                foreach ( $this->parse_srcset_urls( $srcset ) as $u ) {
                    if ( $this->looks_like_image_url( $u ) ) {
                        $candidates[ $u ] = true;
                    }
                }
                $srcset_nodes[] = [ 'node' => $node, 'attr' => 'srcset' ];
            }
        }

        // <a href="...image.jpg"> linking direct to images (lightbox patterns)
        $href_nodes = [];
        $a_nodes    = $xpath->query( '//a[@href]' );
        if ( $a_nodes !== false ) {
            foreach ( $a_nodes as $node ) {
                $href = trim( $node->getAttribute( 'href' ) );
                if ( $href === '' || ! $this->looks_like_image_url( $href ) ) {
                    continue;
                }
                $candidates[ $href ] = true;
                $href_nodes[]        = [ 'node' => $node, 'attr' => 'href' ];
            }
        }

        if ( empty( $candidates ) ) {
            return;
        }

        // One bulk lookup for everything
        $translations = $this->get_translations_bulk( array_keys( $candidates ), $lang );

        if ( empty( $translations ) ) {
            return; // nothing to swap (URLs registered for discovery but no replacement set)
        }

        // Apply: simple attrs
        foreach ( $simple_nodes as $info ) {
            $val = trim( $info['node']->getAttribute( $info['attr'] ) );
            if ( isset( $translations[ $val ] ) ) {
                $info['node']->setAttribute( $info['attr'], $translations[ $val ] );
            }
        }

        // Apply: srcset (URL-by-URL replacement, preserve descriptors)
        foreach ( $srcset_nodes as $info ) {
            $original = trim( $info['node']->getAttribute( 'srcset' ) );
            $rebuilt  = $this->rewrite_srcset( $original, $translations );
            if ( $rebuilt !== $original ) {
                $info['node']->setAttribute( 'srcset', $rebuilt );
            }
        }

        // Apply: <a href> direct image links
        foreach ( $href_nodes as $info ) {
            $val = trim( $info['node']->getAttribute( 'href' ) );
            if ( isset( $translations[ $val ] ) ) {
                $info['node']->setAttribute( 'href', $translations[ $val ] );
            }
        }
    }

    /** Heuristic: is this a URL that points at an image asset? */
    private function looks_like_image_url( string $url ): bool {
        if ( $url === '' || strpos( $url, 'data:' ) === 0 ) {
            return false;
        }
        // Strip query string and fragment for extension check
        $clean = $url;
        if ( ( $q = strpos( $clean, '?' ) ) !== false ) {
            $clean = substr( $clean, 0, $q );
        }
        if ( ( $h = strpos( $clean, '#' ) ) !== false ) {
            $clean = substr( $clean, 0, $h );
        }
        $clean = strtolower( $clean );
        return (bool) preg_match( '/\.(jpe?g|png|gif|webp|svg|avif|bmp|tiff?|ico)$/i', $clean );
    }

    /**
     * Parse `srcset="urlA 1x, urlB 2x, urlC 800w"` and return just the URLs.
     */
    private function parse_srcset_urls( string $srcset ): array {
        $urls  = [];
        $parts = explode( ',', $srcset );
        foreach ( $parts as $p ) {
            $p = trim( $p );
            if ( $p === '' ) {
                continue;
            }
            // First token is the URL; rest is the descriptor (1x, 800w, …)
            $segments = preg_split( '/\s+/', $p, 2 );
            if ( ! empty( $segments[0] ) ) {
                $urls[] = $segments[0];
            }
        }
        return $urls;
    }

    /**
     * Rewrite a srcset string, swapping any URL that has a translation.
     */
    private function rewrite_srcset( string $srcset, array $translations ): string {
        $parts = explode( ',', $srcset );
        $out   = [];
        foreach ( $parts as $p ) {
            $p_trim = trim( $p );
            if ( $p_trim === '' ) {
                continue;
            }
            $segments = preg_split( '/\s+/', $p_trim, 2 );
            $url      = $segments[0] ?? '';
            $desc     = isset( $segments[1] ) ? ' ' . $segments[1] : '';
            if ( $url !== '' && isset( $translations[ $url ] ) ) {
                $out[] = $translations[ $url ] . $desc;
            } else {
                $out[] = $p_trim;
            }
        }
        return implode( ', ', $out );
    }
}
