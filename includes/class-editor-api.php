<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * AJAX API endpoints for the visual translation editor.
 */
class Transleti_Editor_Api {

    private array $settings;

    public function __construct( array $settings ) {
        $this->settings = $settings;
    }

    /**
     * Register AJAX hooks.
     */
    public function register_hooks(): void {
        add_action( 'wp_ajax_transleti_get_translations', [ $this, 'get_translations' ] );
        add_action( 'wp_ajax_transleti_save_translation', [ $this, 'save_translation' ] );
        add_action( 'wp_ajax_transleti_get_string_list', [ $this, 'get_string_list' ] );
        add_action( 'wp_ajax_transleti_auto_translate_string', [ $this, 'auto_translate_string' ] );
    }

    /**
     * Get translations for strings on the current page.
     * POST: action=transleti_get_translations, nonce, language, originals[]
     */
    public function get_translations(): void {
        $this->verify_request();

        // Nonce verified inside verify_request() above.
        // phpcs:disable WordPress.Security.NonceVerification.Missing
        $language  = isset( $_POST['language'] ) ? sanitize_text_field( wp_unslash( $_POST['language'] ) ) : '';
        // Originals may contain HTML/markup; wp_unslash each entry but keep
        // formatting. wp_kses_post() sanitises each leaf. Storage goes through
        // $wpdb->prepare().
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
        $originals_raw = isset( $_POST['originals'] ) && is_array( $_POST['originals'] ) ? $_POST['originals'] : [];
        $originals = array_map( 'wp_kses_post', array_map( 'wp_unslash', $originals_raw ) );
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        if ( empty( $language ) || empty( $originals ) ) {
            wp_send_json_error( 'Missing parameters' );
        }

        $core      = Transleti_Core::get_instance();
        $query     = $core->get_component( 'query' );
        $languages = $core->get_component( 'languages' );
        $iso       = $languages->get_storage_key( $language );

        $query->ensure_table( $iso );
        $existing = $query->get_existing_translations( $originals, $iso );

        $result = [];
        foreach ( $originals as $original ) {
            $entry = $existing[ $original ] ?? null;
            $result[] = [
                'original'   => $original,
                'translated' => $entry->translated ?? '',
                'status'     => (int) ( $entry->status ?? Transleti_Query::NOT_TRANSLATED ),
                'id'         => (int) ( $entry->id ?? 0 ),
            ];
        }

        wp_send_json_success( $result );
    }

    /**
     * Save a single translation.
     * POST: action=transleti_save_translation, nonce, language, original, translated, type (regular|gettext), domain
     */
    public function save_translation(): void {
        $this->verify_request();

        // Nonce verified inside verify_request() above.
        // phpcs:disable WordPress.Security.NonceVerification.Missing
        $language   = isset( $_POST['language'] ) ? sanitize_text_field( wp_unslash( $_POST['language'] ) ) : '';
        // Translation source/target may contain HTML/markup (SVG paths, shortcodes,
        // line breaks). wp_kses_post() preserves formatting while stripping
        // disallowed tags; final storage goes through $wpdb->prepare() which
        // handles SQL escaping.
        $original   = isset( $_POST['original'] ) ? wp_kses_post( wp_unslash( $_POST['original'] ) ) : '';
        $translated = isset( $_POST['translated'] ) ? wp_kses_post( wp_unslash( $_POST['translated'] ) ) : '';
        // wp_kses_post() HTML-encodes bare ampersands ("Save & Accept" → "Save &amp; Accept").
        // The dictionary stores originals as raw text (extracted from DOM text nodes
        // which are already decoded), so the encoded form never matches on lookup
        // and falls through to INSERT — creating a duplicate row and leaving the
        // stuck row intact. Decode entities back so lookups match what's in storage.
        $original   = html_entity_decode( $original, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $translated = html_entity_decode( $translated, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $type       = isset( $_POST['type'] ) ? sanitize_text_field( wp_unslash( $_POST['type'] ) ) : 'regular';
        $domain     = isset( $_POST['domain'] ) ? sanitize_text_field( wp_unslash( $_POST['domain'] ) ) : '';
        $string_id  = isset( $_POST['string_id'] ) ? absint( wp_unslash( $_POST['string_id'] ) ) : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        if ( empty( $language ) || $original === '' ) {
            wp_send_json_error( 'Missing parameters' );
        }

        $core      = Transleti_Core::get_instance();
        $query     = $core->get_component( 'query' );
        $languages = $core->get_component( 'languages' );
        $iso       = $languages->get_storage_key( $language );

        if ( $type === 'gettext' ) {
            $query->save_gettext_translation(
                $original,
                $translated,
                $domain,
                Transleti_Query::HUMAN_REVIEWED,
                $iso
            );
        } else {
            // If the editor didn't carry a string_id, look the row up by original
            // before falling back to INSERT. get_existing_translations() skips
            // status=NOT_TRANSLATED rows, so stuck-string saves always arrived
            // here with id=0 and would create a duplicate — leaving the original
            // stuck row in place and the admin notice still showing.
            if ( $string_id === 0 && preg_match( '/^[a-z0-9_]+$/', $iso ) ) {
                global $wpdb;
                $table = $wpdb->prefix . 'transleti_dictionary_' . $iso;
                // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
                $string_id = (int) $wpdb->get_var( $wpdb->prepare(
                    "SELECT id FROM `{$table}` WHERE original = %s ORDER BY id ASC LIMIT 1",
                    $original
                ) );
                // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
            }

            // Phantom-edit guard: the inline/visual editor renders the page in the
            // target language, so it can post the TRANSLATED text as `original`
            // when a source node isn't tagged. The lookup above then finds nothing
            // and the code below would INSERT a phantom row (original=<translated
            // text>) that never affects rendering — the edit silently doesn't apply.
            // If the posted "original" is not a known source but uniquely matches
            // one existing row's translated value, that row is the real target;
            // update it instead of creating a phantom.
            if ( $string_id === 0 && preg_match( '/^[a-z0-9_]+$/', $iso ) ) {
                global $wpdb;
                $table = $wpdb->prefix . 'transleti_dictionary_' . $iso;
                // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
                $translated_matches = $wpdb->get_col( $wpdb->prepare(
                    "SELECT id FROM `{$table}` WHERE translated = %s AND translated <> '' LIMIT 2",
                    $original
                ) );
                // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
                if ( count( $translated_matches ) === 1 ) {
                    $string_id = (int) $translated_matches[0];
                }
            }

            if ( $string_id > 0 ) {
                // Update existing (stuck or otherwise)
                $query->update_translation( $string_id, $translated, Transleti_Query::HUMAN_REVIEWED, $iso );
            } else {
                // Truly new — insert
                $query->insert_or_update_translations( [
                    [
                        'id'          => null,
                        'original'    => $original,
                        'translated'  => $translated,
                        'status'      => Transleti_Query::HUMAN_REVIEWED,
                        'original_id' => null,
                    ],
                ], $iso );
            }
        }

        wp_send_json_success( [ 'saved' => true ] );
    }

    /**
     * Get all strings for a specific language (paginated).
     * POST: action=transleti_get_string_list, nonce, language, page, per_page, search, filter
     */
    public function get_string_list(): void {
        $this->verify_request();

        // Nonce verified inside verify_request() above.
        // phpcs:disable WordPress.Security.NonceVerification.Missing
        $language = isset( $_POST['language'] ) ? sanitize_text_field( wp_unslash( $_POST['language'] ) ) : '';
        $page     = isset( $_POST['page'] ) ? max( 1, absint( wp_unslash( $_POST['page'] ) ) ) : 1;
        $per_page = isset( $_POST['per_page'] ) ? min( 100, max( 10, absint( wp_unslash( $_POST['per_page'] ) ) ) ) : 20;
        $search   = isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '';
        $filter   = isset( $_POST['filter'] ) ? sanitize_text_field( wp_unslash( $_POST['filter'] ) ) : 'all'; // all, translated, untranslated, machine, human
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        if ( empty( $language ) ) {
            wp_send_json_error( 'Missing language' );
        }

        $core      = Transleti_Core::get_instance();
        $query     = $core->get_component( 'query' );
        $languages = $core->get_component( 'languages' );
        $iso       = $languages->get_storage_key( $language );

        global $wpdb;
        $table = $wpdb->prefix . 'transleti_dictionary_' . esc_sql( $iso );

        // Check if table exists
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table ) ) !== $table ) {
            wp_send_json_success( [ 'strings' => [], 'total' => 0, 'pages' => 0 ] );
        }

        // Build WHERE clause
        $where = '1=1';
        $params = [];

        if ( ! empty( $search ) ) {
            $where .= ' AND (original LIKE %s OR translated LIKE %s)';
            $like = '%' . $wpdb->esc_like( $search ) . '%';
            $params[] = $like;
            $params[] = $like;
        }

        switch ( $filter ) {
            case 'translated':
                $where .= " AND translated != '' AND translated IS NOT NULL";
                break;
            case 'untranslated':
                $where .= " AND (translated = '' OR translated IS NULL)";
                break;
            case 'machine':
                $where .= ' AND status = ' . Transleti_Query::MACHINE_TRANSLATED;
                break;
            case 'human':
                $where .= ' AND status = ' . Transleti_Query::HUMAN_REVIEWED;
                break;
        }

        // Count total. $table is built with esc_sql; $where contains hardcoded
        // status values from the internal switch above plus %s placeholders
        // (resolved through $wpdb->prepare when search params exist).
        // $table esc_sql'd; $where built from constants/placeholders; live admin
        // editor query so the WP object cache layer doesn't apply.
        $count_sql = "SELECT COUNT(*) FROM `{$table}` WHERE {$where}";
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $total = empty( $params )
            ? (int) $wpdb->get_var( $count_sql )
            : (int) $wpdb->get_var( $wpdb->prepare( $count_sql, ...$params ) );
        // phpcs:enable

        // Get page
        $offset = ( $page - 1 ) * $per_page;
        $query_sql = "SELECT id, original, translated, status FROM `{$table}` WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d";
        $all_params = array_merge( $params, [ $per_page, $offset ] );
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results( $wpdb->prepare( $query_sql, ...$all_params ) );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

        $strings = array_map( fn( $row ) => [
            'id'         => (int) $row->id,
            'original'   => $row->original,
            'translated' => $row->translated ?? '',
            'status'     => (int) $row->status,
        ], $rows ?: [] );

        wp_send_json_success( [
            'strings' => $strings,
            'total'   => $total,
            'pages'   => (int) ceil( $total / $per_page ),
            'page'    => $page,
        ] );
    }

    /**
     * Auto-translate a single string via LibreTranslate.
     * POST: action=transleti_auto_translate_string, nonce, language, original
     */
    public function auto_translate_string(): void {
        $this->verify_request();

        // Nonce verified inside verify_request() above.
        // phpcs:disable WordPress.Security.NonceVerification.Missing
        $language = isset( $_POST['language'] ) ? sanitize_text_field( wp_unslash( $_POST['language'] ) ) : '';
        // Original may contain HTML/markup — preserve formatting; LT call does not
        // interpret tags as code paths.
        $original = isset( $_POST['original'] ) ? wp_kses_post( wp_unslash( $_POST['original'] ) ) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        if ( empty( $language ) || empty( $original ) ) {
            wp_send_json_error( 'Missing parameters' );
        }

        $core = Transleti_Core::get_instance();
        $mt   = $core->get_component( 'machine_translator' );

        if ( ! $mt || ! $mt->is_available() ) {
            wp_send_json_error( 'Machine translation not available' );
        }

        $result = $mt->translate_single( $original, $language, $this->settings['default_language'] );

        if ( $result !== null ) {
            wp_send_json_success( [ 'translated' => $result ] );
        }

        wp_send_json_error( 'Translation failed' );
    }

    /**
     * Verify AJAX request (nonce + capability).
     */
    private function verify_request(): void {
        check_ajax_referer( 'transleti_editor', 'nonce' );

        if ( ! Transleti_User_Roles::current_user_can_translate() ) {
            wp_send_json_error( 'Unauthorized' );
        }
    }
}
