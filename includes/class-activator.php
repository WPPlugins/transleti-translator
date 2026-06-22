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

        // Flush rewrite rules
        flush_rewrite_rules();

        // Set version
        update_option( 'transleti_version', TRANSLETI_VERSION );
    }

    /**
     * Create dictionary table for a language.
     */
    public static function create_dictionary_table( string $lang_code ): void {
        global $wpdb;
        $languages  = Transleti_Core::get_instance()->get_component( 'languages' );
        $storage    = $languages ? $languages->get_storage_key( $lang_code ) : sanitize_key( $lang_code );
        $table_name = $wpdb->prefix . 'transleti_dictionary_' . $storage;

        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) === $table_name ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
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
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
        $wpdb->query( "CREATE FULLTEXT INDEX ft_original ON `{$table_name}` (original)" );
    }

    /**
     * Create original strings table.
     */
    public static function create_original_strings_table(): void {
        global $wpdb;
        $table_name = $wpdb->prefix . 'transleti_original_strings';

        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) === $table_name ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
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

        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) === $table_name ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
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
            PRIMARY KEY (id),
            INDEX idx_domain (domain),
            INDEX idx_original (original(100)),
            INDEX idx_status_attempts (status, attempts)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );
    }

    /**
     * Add the `attempts` column to existing gettext tables (created before
     * v1.9.17). Idempotent — skips tables that already have the column.
     */
    public static function add_attempts_column_to_gettext_tables(): void {
        global $wpdb;
        // Idempotent migration run only on plugin upgrade — schema changes here are intentional.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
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
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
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
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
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
     * Create the image translations table.
     */
    public static function create_image_translations_table(): void {
        global $wpdb;
        $table_name = $wpdb->prefix . 'transleti_image_translations';

        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) === $table_name ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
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

        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) === $table_name ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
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
}
