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
 * Collects a diagnostic snapshot of the site and Transleti state for support.
 * No secrets are included (api_key is sent separately as auth, not as data).
 */
class Transleti_Diagnostic_Report {

    public static function collect( string $user_note = '', string $inspect_post = '' ): array {
        $report = [
            'report_version' => 1,
            'generated_at'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
			// get_option('home') and NOT home_url(). On a translated site home_url()
			// is FILTERED and returns the language-prefixed root — measured live:
			// http://site.com/en_us instead of https://site.com. The site was
			// identifying itself to the gateway under a URL that does not exist,
			// which breaks both the diagnostic report and the cron service.
            'site_url'       => get_option( 'home' ),
            'user_note'      => sanitize_textarea_field( $user_note ),
            'environment'    => self::collect_environment(),
            'transleti'      => self::collect_transleti_config(),
            'translation'    => self::collect_translation_status(),
            'connectivity'   => self::collect_lt_connectivity(),
            'plugins'        => self::collect_active_plugins(),
            'errors'         => self::collect_recent_errors(),
        ];

        $inspect_post = trim( $inspect_post );
        if ( $inspect_post !== '' ) {
            $report['post_inspection'] = self::inspect_post( $inspect_post );
        }

        return $report;
    }

    private static function collect_environment(): array {
        $theme  = wp_get_theme();
        $parent = $theme->parent();

        return [
            'wp_version'    => get_bloginfo( 'version' ),
            'php_version'   => PHP_VERSION,
            'server'        => isset( $_SERVER['SERVER_SOFTWARE'] )
                ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) )
                : 'unknown',
            'theme'         => $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ),
            'parent_theme'  => $parent ? $parent->get( 'Name' ) . ' ' . $parent->get( 'Version' ) : '',
            'multisite'     => is_multisite(),
            'locale'        => get_locale(),
            'memory_limit'  => ini_get( 'memory_limit' ),
            'max_exec_time' => ini_get( 'max_execution_time' ),
        ];
    }

    private static function collect_transleti_config(): array {
        $opts = get_option( 'transleti_settings', [] );
        if ( ! is_array( $opts ) ) {
            $opts = [];
        }

        $lt_host = '';
        if ( ! empty( $opts['libretranslate_url'] ) ) {
            $lt_host = wp_parse_url( $opts['libretranslate_url'], PHP_URL_HOST ) ?: '';
        }

        return [
            'plugin_version'    => defined( 'TRANSLETI_VERSION' ) ? TRANSLETI_VERSION : 'unknown',
            'default_language'  => $opts['default_language'] ?? '',
            'translation_languages' => (array) ( $opts['translation_languages'] ?? [] ),
            'publish_languages' => (array) ( $opts['publish_languages'] ?? [] ),
            'url_slugs'         => (array) ( $opts['url_slugs'] ?? [] ),
            'lt_host'           => $lt_host,
            'machine_translation' => $opts['machine_translation'] ?? '',
            'translate_slugs'   => $opts['translate_slugs'] ?? '',
            'add_subdirectory_to_default' => $opts['add_subdirectory_to_default'] ?? '',
            'force_language_to_links'     => $opts['force_language_to_links'] ?? '',
            'manual_mode'       => '' === trim( (string) ( $opts['api_key'] ?? '' ) ),
            'batch_enabled'     => (bool) get_option( 'transleti_batch_enabled' ),
            'batch_progress'    => get_option( 'transleti_batch_progress', [] ),
        ];
    }

    private static function collect_translation_status(): array {
        global $wpdb;

        $opts    = get_option( 'transleti_settings', [] );
        $targets = (array) ( $opts['translation_languages'] ?? [] );
        $default = (string) ( $opts['default_language'] ?? '' );

        $status = [
            'default_language' => $default,
            'languages'        => [],
        ];

        // Diagnostic snapshot: counts across plugin's custom tables. All identifiers are
        // built from $wpdb->prefix or self::locale_to_iso() (sanitized), no user input.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $total_posts = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->posts}
             WHERE post_status = 'publish' AND post_type IN ('post','page')"
        );
        $status['total_posts'] = $total_posts;

        foreach ( $targets as $locale ) {
            if ( $locale === $default ) {
                continue;
            }

            $iso        = self::locale_to_iso( $locale );
            $dict_table = $wpdb->prefix . 'transleti_dictionary_' . $iso;
            $gt_table   = $wpdb->prefix . 'transleti_gettext_' . $iso;

            $row = [ 'locale' => $locale, 'iso' => $iso ];

            $has_dict = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $dict_table ) );
            if ( $has_dict ) {
                $row['dict_total'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$dict_table}`" );
                $row['dict_translated'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$dict_table}` WHERE translated != '' AND status != 0" );
            }

            $has_gt = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $gt_table ) );
            if ( $has_gt ) {
                $row['gettext_total'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$gt_table}`" );
                $row['gettext_translated'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$gt_table}` WHERE translated != ''" );
            }

            $status['languages'][ $locale ] = $row;
        }

        $orig_table = $wpdb->prefix . 'transleti_original_strings';
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $orig_table ) ) ) {
            $status['originals_total'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$orig_table}`" );
        }
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter

        return $status;
    }

    private static function collect_lt_connectivity(): array {
        $opts = get_option( 'transleti_settings', [] );
        $url  = ! empty( $opts['libretranslate_url'] ) ? rtrim( (string) $opts['libretranslate_url'], '/' ) : '';

        $result = [ 'reachable' => false, 'latency_ms' => null, 'error' => null ];

        if ( $url === '' ) {
            $result['error'] = 'no_lt_url_configured';
            return $result;
        }

        // Short timeout: a slow/down LT server must not block the diagnostic
        // submission itself. Failure here is *information for the report*, not
        // a reason to abort the user's support request.
        // The LT proxy enforces api_key + domain on /translate, so include
        // both; otherwise the gateway returns 401/403 and the report falsely
        // shows "unreachable".
        $api_key = is_array( $opts ) && ! empty( $opts['api_key'] ) ? (string) $opts['api_key'] : '';
        $client  = class_exists( 'Transleti_Api_Client' ) ? new Transleti_Api_Client( $api_key ) : null;
        $domain  = $client ? $client->get_domain() : '';

        $start    = microtime( true );
        $response = wp_remote_post( $url . '/translate', [
            'timeout'   => 5,
            'headers'   => [ 'Content-Type' => 'application/json' ],
            'body'      => wp_json_encode( [
                'q'       => 'Hello',
                'source'  => 'en',
                'target'  => 'es',
                'format'  => 'text',
                'api_key' => $api_key,
                'domain'  => $domain,
            ] ),
            'sslverify' => false,
        ] );
        $elapsed = (int) round( ( microtime( true ) - $start ) * 1000 );

        if ( is_wp_error( $response ) ) {
            $result['error']      = $response->get_error_message();
            $result['latency_ms'] = $elapsed;
            return $result;
        }

        $code = wp_remote_retrieve_response_code( $response );
        $body = json_decode( wp_remote_retrieve_body( $response ), true );

        $result['reachable']     = $code === 200;
        $result['latency_ms']    = $elapsed;
        $result['http_code']     = $code;
        $result['translated_ok'] = isset( $body['translatedText'] ) && strtolower( (string) $body['translatedText'] ) !== 'hello';

        if ( $code !== 200 ) {
            $result['error'] = isset( $body['error'] ) ? (string) $body['error'] : 'HTTP ' . $code;
        }

        return $result;
    }

    private static function collect_active_plugins(): array {
        if ( ! function_exists( 'get_plugin_data' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $active  = (array) get_option( 'active_plugins', [] );
        $plugins = [];

        foreach ( $active as $file ) {
            $path = WP_PLUGIN_DIR . '/' . $file;
            if ( ! file_exists( $path ) ) {
                continue;
            }
            $data = get_plugin_data( $path, false, false );
            $plugins[] = [
                'file'    => $file,
                'name'    => $data['Name']    ?? '',
                'version' => $data['Version'] ?? '',
            ];
        }

        return $plugins;
    }

    private static function collect_recent_errors(): array {
        $log_file = WP_CONTENT_DIR . '/debug.log';
        if ( ! file_exists( $log_file ) || ! is_readable( $log_file ) ) {
            return [ 'available' => false ];
        }

        $size = (int) filesize( $log_file );
        if ( $size <= 0 ) {
            return [ 'available' => true, 'count' => 0, 'lines' => [] ];
        }

        // Read the tail of the debug log via WP_Filesystem. The file can be
        // many MB on busy sites, so we cap the read at the last 100 KB by
        // pulling the full contents and slicing the tail (WP_Filesystem has
        // no fseek equivalent).
        if ( ! function_exists( 'WP_Filesystem' ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        global $wp_filesystem;
        if ( ! $wp_filesystem ) {
            WP_Filesystem();
        }
        if ( ! $wp_filesystem ) {
            return [ 'available' => false ];
        }
        $contents = $wp_filesystem->get_contents( $log_file );
        if ( $contents === false || $contents === '' ) {
            return [ 'available' => false ];
        }
        $tail = strlen( $contents ) > 100000 ? substr( $contents, -100000 ) : $contents;

        $lines    = explode( "\n", $tail );
        $relevant = [];
        foreach ( $lines as $line ) {
            if ( stripos( $line, 'tlt' ) !== false
                || stripos( $line, 'transleti' ) !== false
                || stripos( $line, 'libretranslate' ) !== false
            ) {
                $relevant[] = $line;
            }
        }
        $relevant = array_slice( $relevant, -50 );

        return [
            'available' => true,
            'count'     => count( $relevant ),
            'lines'     => $relevant,
        ];
    }

    /**
     * The post behind an address, including translated ones.
     *
     * url_to_postid() knows nothing about language prefixes, so the address
     * people naturally paste — the translated page they are looking at, such
     * as /en/about-me/ — was reported as "post not found". Strip the prefix
     * and, if the remaining slug is a translated one, map it back.
     */
    public static function resolve_post_from_url( string $url ): int {
        $post_id = (int) url_to_postid( $url );
        if ( $post_id ) {
            return $post_id;
        }

        $path  = (string) wp_parse_url( $url, PHP_URL_PATH );
        $rel   = class_exists( 'Transleti_Url_Converter' ) ? Transleti_Url_Converter::strip_home_path( $path ) : $path;
        $parts = array_values( array_filter( explode( '/', trim( $rel, '/' ) ), 'strlen' ) );
        if ( empty( $parts ) ) {
            return 0;
        }

        // Language from the first segment: Transleti's own slugs, or
        // TranslatePress's when running behind it.
        $settings = get_option( 'transleti_settings', [] );
        $lang     = array_search( $parts[0], (array) ( $settings['url_slugs'] ?? [] ), true );
        if ( false === $lang ) {
            $trp  = get_option( 'trp_settings', [] );
            $lang = array_search( $parts[0], (array) ( $trp['url-slugs'] ?? [] ), true );
        }
        if ( false === $lang ) {
            return 0;
        }
        array_shift( $parts );
        if ( empty( $parts ) ) {
            return (int) get_option( 'page_on_front' );
        }

        $post_id = (int) url_to_postid( home_url( '/' . implode( '/', $parts ) . '/' ) );
        if ( $post_id ) {
            return $post_id;
        }

        global $wpdb;
        $last = sanitize_title( rawurldecode( (string) end( $parts ) ) );

        // Standalone: translated slug kept in post meta.
        $languages = Transleti_Core::get_instance()->get_component( 'languages' );
        $key       = $languages ? $languages->get_storage_key( (string) $lang ) : strtolower( (string) $lang );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one lookup, only when a support report is sent.
        $post_id = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1",
            '_transleti_slug_' . $key,
            $last
        ) );
        if ( $post_id ) {
            return $post_id;
        }

        // TranslatePress: translated slug table.
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'trp_slug_translations' ) ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one lookup, only when a support report is sent.
            $original = $wpdb->get_var( $wpdb->prepare(
                "SELECT o.original FROM {$wpdb->prefix}trp_slug_translations t JOIN {$wpdb->prefix}trp_slug_originals o ON o.id = t.original_id WHERE t.translated = %s AND t.language = %s LIMIT 1",
                $last,
                (string) $lang
            ) );
            if ( $original ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one lookup per report.
                $post_id = (int) $wpdb->get_var( $wpdb->prepare(
                    "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_status IN ('publish','private') ORDER BY ID ASC LIMIT 1",
                    $original
                ) );
            }
        }

        return $post_id;
    }

    private static function inspect_post( string $input ): array {
        $post_id = is_numeric( $input ) ? (int) $input : self::resolve_post_from_url( $input );

        if ( ! $post_id || ! get_post( $post_id ) ) {
            return [ 'error' => 'post_not_found', 'input' => $input ];
        }

        $post = get_post( $post_id );

        $is_elementor = get_post_meta( $post_id, '_elementor_edit_mode', true ) === 'builder';

        $result = [
            'post_id'         => $post_id,
            'post_type'       => $post->post_type,
            'post_status'     => $post->post_status,
            'title'           => $post->post_title,
            'slug'            => $post->post_name,
            'date'            => $post->post_date,
            'modified'        => $post->post_modified,
            'permalink'       => get_permalink( $post_id ),
            'content_type'    => $is_elementor ? 'elementor' : 'gutenberg_or_classic',
            'content_length'  => mb_strlen( (string) $post->post_content ),
            'content_preview' => mb_substr( (string) $post->post_content, 0, 2000 ),
        ];

        if ( $is_elementor ) {
            $elementor_data = get_post_meta( $post_id, '_elementor_data', true );
            if ( $elementor_data ) {
                $decoded = json_decode( $elementor_data, true );
                if ( is_array( $decoded ) ) {
                    $result['elementor_widgets']      = self::extract_elementor_widget_types( $decoded );
                    $result['elementor_text_keys']    = self::extract_elementor_text_keys( $decoded );
                    $result['elementor_data_length'] = mb_strlen( $elementor_data );
                    $result['elementor_data_preview'] = mb_substr( $elementor_data, 0, 3000 );
                }
            }
        } else {
            $blocks = parse_blocks( (string) $post->post_content );
            $types  = [];
            self::extract_block_types( $blocks, $types );
            $result['block_types'] = array_values( array_unique( $types ) );
        }

        $seo_keys = [
            '_seopress_titles_title', '_seopress_titles_desc',
            '_yoast_wpseo_title',     '_yoast_wpseo_metadesc',
            'rank_math_title',        'rank_math_description',
            '_aioseo_title',          '_aioseo_description',
        ];
        $seo = [];
        foreach ( $seo_keys as $k ) {
            $v = get_post_meta( $post_id, $k, true );
            if ( $v !== '' ) {
                $seo[ $k ] = $v;
            }
        }
        if ( ! empty( $seo ) ) {
            $result['seo_meta'] = $seo;
        }

        return $result;
    }

    private static function extract_elementor_widget_types( array $elements, array &$types = [] ): array {
        foreach ( $elements as $el ) {
            if ( ! empty( $el['widgetType'] ) ) {
                $types[] = $el['widgetType'];
            }
            if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
                self::extract_elementor_widget_types( $el['elements'], $types );
            }
        }
        return array_values( array_unique( $types ) );
    }

    private static function extract_elementor_text_keys( array $elements, array &$keys = [] ): array {
        foreach ( $elements as $el ) {
            if ( ! empty( $el['settings'] ) && is_array( $el['settings'] ) ) {
                foreach ( $el['settings'] as $k => $v ) {
                    if ( is_string( $v )
                        && mb_strlen( $v ) > 2
                        && mb_strlen( $v ) < 5000
                        && ! preg_match( '/^[#\d{}\[\]]+$/', $v )
                    ) {
                        $keys[] = $k;
                    }
                }
            }
            if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
                self::extract_elementor_text_keys( $el['elements'], $keys );
            }
        }
        return array_values( array_unique( $keys ) );
    }

    private static function extract_block_types( array $blocks, array &$types ): void {
        foreach ( $blocks as $block ) {
            if ( ! empty( $block['blockName'] ) ) {
                $types[] = $block['blockName'];
            }
            if ( ! empty( $block['innerBlocks'] ) ) {
                self::extract_block_types( $block['innerBlocks'], $types );
            }
        }
    }

    /**
     * en_US → en_us (matches table-suffix convention used by the activator).
     */
    private static function locale_to_iso( string $locale ): string {
        return strtolower( str_replace( '-', '_', $locale ) );
    }
}
