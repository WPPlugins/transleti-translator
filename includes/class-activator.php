<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Handles plugin activation — creates database tables.
 */
class Transleti_Activator {

    public static function activate(): void {
        $settings = get_option( 'transleti_settings', [] );

        // Set defaults if first activation
        if ( empty( $settings ) ) {
            $default_language = get_locale() ?: 'en_US';
            $settings = [
                'default_language'            => $default_language,
                'translation_languages'       => [ $default_language ],
                'publish_languages'           => [ $default_language ],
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
                'auto_detect_language'        => 'no',
                'seo_hreflang'               => 'yes',
                'do_not_translate'            => '',
            ];
            update_option( 'transleti_settings', $settings );
        }

        // Create original strings table
        self::create_original_strings_table();

        // Create gettext originals table
        self::create_gettext_originals_table();

        // Create image translations table
        self::create_image_translations_table();

        // Create dictionary and gettext tables for each translation language (using ISO codes)
        if ( ! empty( $settings['translation_languages'] ) ) {
            $languages_obj = class_exists( 'Transleti_Languages' ) ? new Transleti_Languages() : null;
            foreach ( $settings['translation_languages'] as $lang_code ) {
                if ( $lang_code !== $settings['default_language'] ) {
                    $iso = $languages_obj ? $languages_obj->get_iso_code( $lang_code ) : strtolower( substr( $lang_code, 0, 2 ) );
                    self::create_dictionary_table( $iso );
                    self::create_gettext_table( $iso );
                }
            }
        }

        // Create premium home-translation queue.
        self::create_premium_queue_table();

        // Flush rewrite rules
        flush_rewrite_rules();

        // Set version
        update_option( 'transleti_version', TRANSLETI_VERSION );
    }

    /**
     * Create the premium home-translation queue table.
     *
     * Holds the home page's strings that should be (re)translated with the premium
     * engine via the central gateway. One row per (store, language, string).
     * Queue status: 0 = pending, 1 = submitted (batch in flight), 2 = done,
     * 3 = failed. The row id doubles as the premium batch custom_id.
     */
    public static function create_premium_queue_table(): void {
        global $wpdb;
        $table_name = $wpdb->prefix . 'transleti_premium_queue';

        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) === $table_name ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            return;
        }

        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE `{$table_name}` (
            id bigint(20) AUTO_INCREMENT NOT NULL,
            store varchar(16) NOT NULL,
            lang varchar(12) NOT NULL,
            original longtext NOT NULL,
            orig_hash char(32) NOT NULL,
            domain varchar(190) NOT NULL DEFAULT '',
            translated longtext NULL,
            status tinyint(2) NOT NULL DEFAULT 0,
            attempts tinyint(2) NOT NULL DEFAULT 0,
            batch_id varchar(64) DEFAULT NULL,
            chunk_cid varchar(64) DEFAULT NULL,
            chunk_pos smallint(5) DEFAULT NULL,
            created_at timestamp DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_item (store, lang, orig_hash),
            INDEX idx_status (status),
            INDEX idx_batch (batch_id),
            INDEX idx_chunk (chunk_cid)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );
    }

    /**
     * Add chunk columns to an existing premium queue table (installs created
     * before grouping was introduced).
     */
    public static function add_chunk_columns_to_premium_queue(): void {
        global $wpdb;
        $table = $wpdb->prefix . 'transleti_premium_queue';
        if ( (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            return;
        }
        // $table is an internal, fixed name ($wpdb->prefix . 'transleti_premium_queue'); no user input.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $cols = (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" );
        if ( ! in_array( 'chunk_cid', $cols, true ) ) {
            $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN chunk_cid varchar(64) DEFAULT NULL, ADD COLUMN chunk_pos smallint(5) DEFAULT NULL, ADD INDEX idx_chunk (chunk_cid)" );
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
    }

    /**
     * Add the `translated` column to an existing premium queue table.
     *
     * Standalone mode writes the finished premium text straight into the
     * dictionary/gettext tables, so the queue never needed to keep it. Connector
     * mode (WPML / TranslatePress) has no such tables — the external plugin owns
     * the storage — so the queue row itself is where the premium translation
     * lives until the connector asks for it.
     */
    public static function add_translated_column_to_premium_queue(): void {
        global $wpdb;
        $table = $wpdb->prefix . 'transleti_premium_queue';
        if ( (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            return;
        }
        // $table is an internal, fixed name ($wpdb->prefix . 'transleti_premium_queue'); no user input.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $cols = (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" );
        if ( ! in_array( 'translated', $cols, true ) ) {
            $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN translated longtext NULL AFTER domain" );
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
    }

    /**
     * Create dictionary table for a language.
     */
    public static function create_dictionary_table( string $lang_code ): void {
        global $wpdb;
        $languages  = Transleti_Core::get_instance()->get_component( 'languages' );
        $storage    = $languages ? $languages->get_storage_key( $lang_code ) : sanitize_key( $lang_code );
        $table_name = $wpdb->prefix . 'transleti_dictionary_' . $storage;

        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) === $table_name ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            return;
        }

        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE `{$table_name}` (
            id bigint(20) AUTO_INCREMENT NOT NULL,
            original longtext NOT NULL,
            translated longtext,
            status tinyint(2) DEFAULT 0,
            attempts tinyint(2) NOT NULL DEFAULT 0,
            block_type tinyint(2) DEFAULT 0,
            original_id bigint(20) DEFAULT NULL,
            created_at timestamp DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            INDEX idx_original (original(100)),
            INDEX idx_status_attempts (status, attempts),
            INDEX idx_block_type (block_type)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );

        // Add fulltext index separately (dbDelta doesn't handle it well).
        // Table name is built from $wpdb->prefix + a hard-coded prefix and a
        // sanitised storage key; no untrusted input is interpolated.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
        $wpdb->query( "CREATE FULLTEXT INDEX ft_original ON `{$table_name}` (original)" );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
    }

    /**
     * Create original strings table.
     */
    public static function create_original_strings_table(): void {
        global $wpdb;
        $table_name = $wpdb->prefix . 'transleti_original_strings';

        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) === $table_name ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            return;
        }

        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE `{$table_name}` (
            id bigint(20) AUTO_INCREMENT NOT NULL,
            original text NOT NULL,
            PRIMARY KEY (id),
            INDEX idx_original (original(100))
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );
    }

    /**
     * Create gettext table for a language.
     */
    public static function create_gettext_table( string $lang_code ): void {
        global $wpdb;
        $languages  = Transleti_Core::get_instance()->get_component( 'languages' );
        $storage    = $languages ? $languages->get_storage_key( $lang_code ) : sanitize_key( $lang_code );
        $table_name = $wpdb->prefix . 'transleti_gettext_' . $storage;

        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) === $table_name ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            return;
        }

        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE `{$table_name}` (
            id bigint(20) AUTO_INCREMENT NOT NULL,
            original longtext NOT NULL,
            translated longtext,
            domain varchar(191) DEFAULT '',
            status tinyint(2) DEFAULT 0,
            attempts tinyint(2) NOT NULL DEFAULT 0,
            original_id bigint(20) DEFAULT NULL,
            last_public int(10) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            INDEX idx_domain (domain),
            INDEX idx_original (original(100)),
            INDEX idx_status_attempts (status, attempts),
            INDEX idx_last_public (last_public)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );
    }

    /**
     * Add the `last_public` column to existing gettext tables (created before
     * v1.9.49). Idempotent — skips tables that already have the column.
     *
     * The column records the last time a string was served while the plugin's
     * own crawler was rendering a public page with no session. That is the only
     * dependable evidence that a string belongs to the visible site: interface
     * text added by SEO, cache or security plugins is only ever emitted for a
     * logged-in editor, so it never gets stamped. Strings collected before
     * v1.9.47 (which stopped capturing them in the first place) can then be
     * identified and removed instead of padding the outstanding count forever.
     *
     * Stamps the moment tracking starts, so the cleanup can refuse to run until
     * a full crawl has had time to mark the genuinely public strings.
     */
    public static function add_last_public_column_to_gettext_tables(): void {
        global $wpdb;
        // Idempotent migration run only on plugin upgrade — schema changes here are intentional.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
        $tables = $wpdb->get_col(
            $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'transleti_gettext_%' )
        );
        $changed = false;
        foreach ( $tables as $table ) {
            if ( substr( $table, -10 ) === '_originals' ) {
                continue; // Different schema.
            }
            $has = $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE 'last_public'" );
            if ( $has ) {
                continue;
            }
            $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN last_public int(10) unsigned NOT NULL DEFAULT 0, ADD INDEX idx_last_public (last_public)" );
            $changed = true;
        }
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

        if ( $changed && ! get_option( 'transleti_public_seen_since' ) ) {
            update_option( 'transleti_public_seen_since', time(), false );
        }
    }

    /**
     * Add the `attempts` column to existing gettext tables (created before
     * v1.9.17). Idempotent — skips tables that already have the column.
     */
    public static function add_attempts_column_to_gettext_tables(): void {
        global $wpdb;
        // Idempotent migration run only on plugin upgrade — schema changes here are intentional.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
        $tables = $wpdb->get_col(
            $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'transleti_gettext_%' )
        );
        foreach ( $tables as $table ) {
            if ( substr( $table, -10 ) === '_originals' ) {
                continue; // Different schema.
            }
            $has = $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE 'attempts'" );
            if ( $has ) {
                continue;
            }
            $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN attempts tinyint(2) NOT NULL DEFAULT 0, ADD INDEX idx_status_attempts (status, attempts)" );
        }
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
    }

    /**
     * Add the `attempts` column to existing dictionary tables (created before
     * v1.9.22). Idempotent — skips tables that already have the column.
     */
    public static function add_attempts_column_to_dictionary_tables(): void {
        global $wpdb;
        // Idempotent migration run only on plugin upgrade — schema changes here are intentional.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
        $tables = $wpdb->get_col(
            $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'transleti_dictionary_%' )
        );
        foreach ( $tables as $table ) {
            $has = $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE 'attempts'" );
            if ( $has ) {
                continue;
            }
            $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN attempts tinyint(2) NOT NULL DEFAULT 0 AFTER status, ADD INDEX idx_status_attempts (status, attempts)" );
        }
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
    }

    /**
     * One-time requeue of strings stuck at LT_FAILED.
     *
     * Before v1.9.27 a translation-engine outage (connection timeout / 5xx)
     * counted toward a string's retry limit, so a few minutes of downtime could
     * permanently flag pending strings (e.g. SEO titles/descriptions) as
     * LT_FAILED, leaving them in the source language even after the engine
     * recovered. v1.9.27 fixed the root cause (transient failures no longer burn
     * an attempt), but rows already flipped to LT_FAILED stay excluded from the
     * pending query (status=0 AND attempts<MAX) and never retry on their own.
     *
     * This resets those rows (empty translation only) back to NOT_TRANSLATED so
     * the batch picks them up again. Genuinely untranslatable strings simply
     * re-settle to LT_FAILED after MAX attempts — no harm. Guarded by an option
     * flag so it runs exactly once, regardless of how many upgrades follow.
     */
    public static function requeue_failed_translations(): void {
        if ( get_option( 'transleti_lt_failed_requeue_done' ) ) {
            return;
        }

        global $wpdb;
        // One-time data migration on plugin upgrade — intentional direct writes.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $patterns = [
            $wpdb->prefix . 'transleti_dictionary_%',
            $wpdb->prefix . 'transleti_gettext_%',
        ];
        foreach ( $patterns as $pattern ) {
            $tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $pattern ) );
            foreach ( $tables as $table ) {
                if ( substr( $table, -10 ) === '_originals' ) {
                    continue; // Different schema (originals store).
                }
                $wpdb->query(
                    $wpdb->prepare(
                        "UPDATE `{$table}` SET status = %d, attempts = 0
                         WHERE status = %d AND ( translated IS NULL OR translated = '' )",
                        0, // Transleti_Query::NOT_TRANSLATED
                        3  // Transleti_Query::LT_FAILED
                    )
                );
            }
        }
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

        update_option( 'transleti_lt_failed_requeue_done', '1', true );
    }

    /**
     * One-time de-duplication of the dictionary / gettext tables.
     *
     * These tables have only an INDEX on `original` (no UNIQUE — a longtext
     * column can't be uniquely indexed without a prefix length that would
     * collide on long strings). Strings that render on every page (menu items,
     * footer labels) can therefore race two concurrent inserts and end up with
     * duplicate rows for the same original — typically one premium
     * row and one LibreTranslate row. The render lookup keys results by
     * `original`, so a stray LibreTranslate duplicate could shadow the premium
     * translation (symptom: a menu translates well, then "reverts" to lower
     * quality).
     *
     * The render queries now prefer premium/human via ORDER BY, so this is
     * hygiene rather than a correctness fix, but it also stops wasted rows from
     * accumulating. Per duplicate group we keep the best row — premium (4) >
     * human (2) > machine (1) > failed (3) > untranslated (0), then a non-empty
     * translation, then the lowest id — and delete the rest. Dictionary groups
     * by `original`; gettext by (`original`, `domain`). Guarded by an option so
     * it runs exactly once.
     */
    public static function dedupe_translation_tables(): void {
        if ( get_option( 'transleti_dedupe_dict_done' ) ) {
            return;
        }

        global $wpdb;
        // One-time data migration on plugin upgrade — intentional direct writes.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $plan = [
            $wpdb->prefix . 'transleti_dictionary_%' => [ 'original' ],
            $wpdb->prefix . 'transleti_gettext_%'    => [ 'original', 'domain' ],
        ];
        // Quality priority: premium(4) > human(2) > machine(1) > failed(3) > none(0).
        $order = 'FIELD(status,4,2,1,3,0) ASC, (translated <> \'\') DESC, id ASC';

        foreach ( $plan as $pattern => $group_cols ) {
            $tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $pattern ) );
            foreach ( $tables as $table ) {
                if ( substr( $table, -10 ) === '_originals' ) {
                    continue; // Different schema (originals store).
                }
                $gc   = implode( ',', array_map( static fn( $c ) => "`{$c}`", $group_cols ) );
                $dups = $wpdb->get_results( "SELECT {$gc} FROM `{$table}` GROUP BY {$gc} HAVING COUNT(*) > 1" );
                foreach ( $dups as $d ) {
                    $where = [];
                    foreach ( $group_cols as $c ) {
                        $where[] = $wpdb->prepare( "`{$c}` = %s", $d->$c );
                    }
                    $w    = implode( ' AND ', $where );
                    $rows = $wpdb->get_col( "SELECT id FROM `{$table}` WHERE {$w} ORDER BY {$order}" );
                    if ( count( $rows ) < 2 ) {
                        continue;
                    }
                    array_shift( $rows ); // keep the best row
                    $ids = implode( ',', array_map( 'intval', $rows ) );
                    $wpdb->query( "DELETE FROM `{$table}` WHERE id IN ({$ids})" );
                }
            }
        }
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

        update_option( 'transleti_dedupe_dict_done', '1', true );
    }

    /**
     * One-time cleanup of cross-language pollution: dictionary/gettext rows whose
     * `original` is written in a script FOREIGN to the site's source language.
     *
     * These leak in when a translated page's buffer contains text a theme/plugin
     * emitted natively in another locale; older builds captured it as a source
     * "original" and amplified it into every language (wasting machine + premium
     * translation and producing nonsense rows). The capture + propagation guards
     * (Transleti_Batch_Translator::text_matches_source_script) stop new leaks;
     * this clears any that already accumulated. It is source-language aware (a
     * non-Latin source site, e.g. Japanese, keeps its own script and only loses
     * genuinely foreign rows) and PORTABLE: the script test runs in PHP, never via
     * a server-side REGEXP, so it behaves identically on MySQL 5.7 / 8 and MariaDB
     * (MySQL 5.7's POSIX REGEXP does not understand \x{...} ranges). A per-table
     * safety cap and a "source language must be known" guard make it safe by
     * construction. Guarded to run once.
     */
    public static function purge_cross_language_pollution(): void {
        if ( get_option( 'transleti_xlang_purge_done' ) ) {
            return;
        }

        // Without a known source language we cannot tell foreign text from
        // legitimate content — skip WITHOUT marking done, so a correctly
        // configured later upgrade can still clean up.
        $settings = get_option( 'transleti_settings', [] );
        if ( empty( $settings['default_language'] ) ) {
            return;
        }

        // Degenerate config (nothing is "foreign" for this source) — mark done.
        if ( ! class_exists( 'Transleti_Batch_Translator' )
            || Transleti_Batch_Translator::source_foreign_ranges() === '' ) {
            update_option( 'transleti_xlang_purge_done', '1', true );
            return;
        }

        global $wpdb;
        // Never delete an implausible share of a table — protects against a
        // misconfigured source language or any future bug in the script check.
        $max_fraction = 0.40;

        // One-time data migration on plugin upgrade — intentional direct writes.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        foreach ( [ 'transleti_dictionary_%', 'transleti_gettext_%' ] as $pattern ) {
            $tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . $pattern ) );
            foreach ( (array) $tables as $table ) {
                if ( substr( $table, -10 ) === '_originals' ) {
                    continue; // Source registry — never touch.
                }
                $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
                if ( $total === 0 ) {
                    continue;
                }

                // Page through the table and test each original in PHP.
                $foreign = [];
                $offset  = 0;
                $page    = 2000;
                do {
                    $rows = $wpdb->get_results( $wpdb->prepare(
                        "SELECT id, original FROM `{$table}` ORDER BY id LIMIT %d OFFSET %d",
                        $page,
                        $offset
                    ) );
                    foreach ( (array) $rows as $r ) {
                        if ( ! Transleti_Batch_Translator::text_matches_source_script( (string) $r->original ) ) {
                            $foreign[] = (int) $r->id;
                        }
                    }
                    $offset += $page;
                } while ( is_array( $rows ) && count( $rows ) === $page );

                if ( empty( $foreign ) ) {
                    continue;
                }
                // Safety cap: if this looks like too much of the table, leave it
                // alone rather than risk deleting legitimate content.
                if ( count( $foreign ) > (int) ceil( $total * $max_fraction ) ) {
                    continue;
                }
                foreach ( array_chunk( $foreign, 500 ) as $chunk ) {
                    $ids = implode( ',', array_map( 'intval', $chunk ) );
                    $wpdb->query( "DELETE FROM `{$table}` WHERE id IN ({$ids})" );
                }
            }
        }
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

        update_option( 'transleti_xlang_purge_done', '1', true );
    }

    /**
     * Create the image translations table.
     */
    public static function create_image_translations_table(): void {
        global $wpdb;
        $table_name = $wpdb->prefix . 'transleti_image_translations';

        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) === $table_name ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            return;
        }

        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE `{$table_name}` (
            id bigint(20) AUTO_INCREMENT NOT NULL,
            url_hash char(32) NOT NULL,
            original_url text NOT NULL,
            lang varchar(20) NOT NULL,
            translated_url text NOT NULL,
            created_at timestamp DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_hash_lang (url_hash, lang),
            INDEX idx_lang (lang)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );
    }

    /**
     * Create gettext originals table.
     */
    public static function create_gettext_originals_table(): void {
        global $wpdb;
        $table_name = $wpdb->prefix . 'transleti_gettext_originals';

        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) === $table_name ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            return;
        }

        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE `{$table_name}` (
            id bigint(20) AUTO_INCREMENT NOT NULL,
            original longtext NOT NULL,
            domain varchar(191) DEFAULT '',
            PRIMARY KEY (id),
            INDEX idx_original (original(100)),
            INDEX idx_domain (domain)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );
    }

	/**
	 * Un eco marcado como revisado deja una cadena congelada en su idioma original.
	 *
	 * The bug that produced these rows was fixed in 1.9.49, but the fix only stops
	 * NEW ones: every site that already ran an affected version keeps its poisoned
	 * rows, and they are worse than they look. A row where `translated = original`
	 * with `status = 2` (human-reviewed) is never retried AND takes precedence over
	 * a correct translation that may already exist elsewhere. Measured on a live
	 * site: "Canceled" was sitting translated as "Cancelado" in the dictionary while
	 * the frozen gettext echo kept showing "Canceled" on screen. Nearly 18.000 such
	 * rows across twelve languages, all invisible to the customer.
	 *
	 * Which echoes are reset — same rule the batch translator uses when deciding
	 * whether an echo is worth retrying:
	 *   - any string containing a space (a phrase is never legitimately identical),
	 *   - single words of 5+ letters with no internal capital.
	 * That deliberately preserves the legitimate ones: "HTML", "PayPal", "Euro",
	 * "Sol", "kg", "g" — verified against a real table, 1.747 rows kept untouched.
	 *
	 * Nothing is deleted: rows are only set back to untranslated so the normal
	 * pipeline picks them up again. Work is chunked and resumable, because a large
	 * site can carry tens of thousands of rows and this runs on an admin request.
	 */
	public static function unfreeze_echo_translations(): void {
		global $wpdb;

		if ( get_option( 'transleti_echoes_unfrozen' ) ) {
			return;
		}

		$inicio    = microtime( true );
		$presupuesto = 10.0; // seconds; the rest resumes on the next admin load.
		$lote      = 500;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$tables = array();

		// Own tables and connector (TranslatePress) tables: a site running in
		// connector mode has trp_* and would otherwise be skipped entirely.
		foreach ( array( 'transleti_gettext_%', 'trp_gettext_%' ) as $patron ) {
			$found = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . $patron ) );
			$tables = array_merge( $tables, is_array( $found ) ? $found : array() );
		}

		foreach ( $tables as $table ) {
			if ( substr( $table, -10 ) === '_originals' ) {
				continue; // Different schema.
			}

			$tiene_intentos = (bool) $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE 'attempts'" );

			do {
				if ( ( microtime( true ) - $inicio ) >= $presupuesto ) {
					return; // Resume on the next request; the option stays unset.
				}

				$rows = $wpdb->get_results(
					"SELECT id, original FROM `{$table}`
					  WHERE translated = original AND translated <> '' AND status = 2
					  LIMIT {$lote}"
				);

				foreach ( $rows as $row ) {
					if ( ! self::echo_worth_retrying( (string) $row->original ) ) {
						// Legitimately identical. Move it out of the scanned set so
						// the next chunk does not read the same rows forever.
						$wpdb->update( $table, array( 'status' => 1 ), array( 'id' => (int) $row->id ), array( '%d' ), array( '%d' ) );
						continue;
					}

					$datos = array( 'translated' => '', 'status' => 0 );
					$formato = array( '%s', '%d' );

					if ( $tiene_intentos ) {
						$datos['attempts'] = 0;
						$formato[]         = '%d';
					}

					$wpdb->update( $table, $datos, array( 'id' => (int) $row->id ), $formato, array( '%d' ) );
				}
			} while ( ! empty( $rows ) );
		}
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		update_option( 'transleti_echoes_unfrozen', time(), false );
	}

	/**
	 * Make already-paid premium translations visible again.
	 *
	 * WHAT WENT WRONG. Premium gettext rows were saved with status
	 * PREMIUM_TRANSLATED (4). In connector mode the gettext table is not ours —
	 * TranslatePress reads it with its own query, and that query only accepts
	 * MACHINE_TRANSLATED (1) or HUMAN_REVIEWED (2). A 4 was therefore INVISIBLE:
	 * TranslatePress left the English in place and marked the node
	 * `data-no-translation`, a mark that then makes our own render skip it too.
	 * The string froze in English for good, with the correct translation sitting
	 * right beside it, already paid for. On one real site: 29.101 rows across 12
	 * languages.
	 *
	 * The code no longer writes 4 (see Transleti_Query::save_premium_gettext),
	 * but that only helps from now on. This converts the rows already stored.
	 *
	 * NOTHING IS DELETED AND NOTHING IS RE-TRANSLATED. The only change is the
	 * status number, from 4 to 2 — the translated text is untouched. Status 2 is
	 * protected against LibreTranslate exactly as 4 was, so no protection is
	 * lost; what is lost is only knowing at a glance that the row came from
	 * premium, which is a poor trade against a string nobody can read.
	 *
	 * WHY IT RUNS IN SLICES. A site can have dozens of language tables. Doing
	 * this in one sweep on upgrade is how you take a server down: we did exactly
	 * that with another migration and drove the load average to 102, which killed
	 * the translation workers. So it runs on `admin_init` with a time budget,
	 * does what fits and returns; the flag stays unset and the next admin page
	 * load carries on where it left off.
	 */
	public static function restore_invisible_premium(): void {
		global $wpdb;

		if ( get_option( 'transleti_premium_status_fixed' ) ) {
			return;
		}

		$inicio      = microtime( true );
		$presupuesto = 5.0; // seconds per pass; the rest resumes on the next load.
		$lote        = 1000;

		// One-time data migration on plugin upgrade — intentional direct writes.
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$tables = array();

		// Our own tables AND TranslatePress's: a site in connector mode keeps its
		// rows in `trp_gettext_*`, and that is precisely where the invisible ones
		// are — skipping them would fix nobody.
		foreach ( array( 'transleti_gettext_%', 'trp_gettext_%' ) as $patron ) {
			$found  = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . $patron ) );
			$tables = array_merge( $tables, is_array( $found ) ? $found : array() );
		}

		foreach ( $tables as $table ) {
			// The pattern `trp_gettext_%` also catches TranslatePress's registry
			// tables — `trp_gettext_original_strings`, `trp_gettext_original_meta` —
			// which have no `status` column at all. Matching on the name was not
			// enough: `_originals` does not match `_original_meta`. Ask the schema
			// instead, which cannot be fooled by a naming convention we do not own.
			if ( ! $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE 'status'" ) ) {
				continue;
			}

			do {
				if ( ( microtime( true ) - $inicio ) >= $presupuesto ) {
					return; // Resume next time; the flag stays unset on purpose.
				}

				// `translated <> ''` on purpose: a status 4 with no text is not a
				// lost translation, it is an empty row, and promoting it to 2
				// would tell the engine never to try it again.
				$hechas = $wpdb->query(
					"UPDATE `{$table}` SET status = 2
					  WHERE status = 4 AND translated <> '' AND translated IS NOT NULL
					  LIMIT {$lote}"
				);
			} while ( $hechas > 0 );
		}
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		update_option( 'transleti_premium_status_fixed', time(), false );
	}

	/**
	 * Whether an echo is suspicious enough to be worth asking the engine again.
	 *
	 * Kept deliberately conservative: when in doubt, leave the row alone. A wrong
	 * "yes" only costs one engine call, but a wrong "no" would leave a string stuck
	 * in English forever — and that is the failure we are here to undo.
	 */
	private static function echo_worth_retrying( string $text ): bool {
		$text = trim( $text );

		if ( '' === $text ) {
			return false;
		}

		// A phrase is never legitimately identical across languages.
		if ( false !== strpos( $text, ' ' ) ) {
			return true;
		}

		// Single token: only letters, and long enough to be a real word.
		if ( ! preg_match( '/^\p{L}{5,}$/u', $text ) ) {
			return false; // Codes, units, symbols, short tokens: "kg", "HTML", "%s".
		}

		// An internal capital marks a brand rather than a word: "PayPal", "WooCommerce".
		return ! preg_match( '/.[A-Z]/u', $text );
	}

}
