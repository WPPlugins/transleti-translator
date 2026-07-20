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
 * Translations tab — view, search, filter, and edit all translations.
 * Rendered inside the main settings page as the "Translations" tab
 * (see Transleti_Settings::render_settings_page).
 */
class Transleti_String_Manager {

    private array $settings;

    public function __construct( array $settings ) {
        $this->settings = $settings;
    }

    /**
     * Register hooks. Registers AJAX handlers in both AJAX and admin contexts
     * so inline saves and bulk actions work regardless of where the request
     * originates.
     */
    public function register_hooks(): void {
        // AJAX for inline editing / bulk ops / CSV export.
        add_action( 'wp_ajax_transleti_inline_save', [ $this, 'ajax_inline_save' ] );
        add_action( 'wp_ajax_transleti_bulk_translate', [ $this, 'ajax_bulk_translate' ] );
        add_action( 'wp_ajax_transleti_export_translations', [ $this, 'ajax_export' ] );
    }

    /**
     * Enqueue translations-tab assets. Called from Transleti_Settings when rendering
     * the settings page so the JS/CSS only load where they're used.
     */
    public function enqueue_tab_assets(): void {
        wp_enqueue_style(
            'transleti-string-manager',
            TRANSLETI_PLUGIN_URL . 'assets/css/string-manager.css',
            [ 'transleti-admin-settings' ],
            TRANSLETI_VERSION
        );

        wp_enqueue_script(
            'transleti-string-manager',
            TRANSLETI_PLUGIN_URL . 'assets/js/string-manager.js',
            [ 'jquery' ],
            TRANSLETI_VERSION,
            true
        );

        $languages = Transleti_Core::get_instance()->get_component( 'languages' );
        $secondary = array_filter(
            $this->settings['translation_languages'],
            fn( $l ) => $l !== $this->settings['default_language']
        );

        $lang_options = [];
        foreach ( $secondary as $lang ) {
            $names = $languages->get_language_names( $lang );
            $lang_options[ $lang ] = [
                'name' => $names['english_name'] ?? $lang,
                'iso'  => $languages->get_iso_code( $lang ),
            ];
        }

        wp_localize_script( 'transleti-string-manager', 'transletiStringManager', [
            'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
            'nonce'     => wp_create_nonce( 'transleti_settings' ),
            'languages' => $lang_options,
            'strings'   => [
                'saving'  => __( 'Saving...', 'transleti-translator' ),
                'saved'   => __( 'Saved', 'transleti-translator' ),
                'error'   => __( 'Error', 'transleti-translator' ),
                'confirm' => __( 'Are you sure?', 'transleti-translator' ),
                'select'  => __( 'Select strings to auto-translate.', 'transleti-translator' ),
            ],
        ] );
    }

    // ========================================================================
    // Translations tab (rendered inside the main settings page)
    // ========================================================================

    /**
     * Render the translations management UI inside the Translations tab.
     * Deliberately has NO .wrap / no <h1> — it nests inside the settings
     * page's shared header.
     */
    public function render_translations_tab(): void {
        $languages = Transleti_Core::get_instance()->get_component( 'languages' );

        // Filters — read-only tab navigation, no nonce required.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $current_lang = isset( $_GET['lang'] ) ? sanitize_text_field( wp_unslash( $_GET['lang'] ) ) : '';
        $filter       = isset( $_GET['filter'] ) ? sanitize_text_field( wp_unslash( $_GET['filter'] ) ) : 'all';
        $search       = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
        $paged        = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        $per_page     = 30;

        // Default to first secondary language
        $secondary = array_values( array_filter(
            $this->settings['translation_languages'],
            fn( $l ) => $l !== $this->settings['default_language']
        ) );

        if ( empty( $current_lang ) && ! empty( $secondary ) ) {
            $current_lang = $secondary[0];
        }

        // Use storage_key so regional variants (es_AR, pt_BR) query their own tables.
        $iso = $languages ? $languages->get_storage_key( $current_lang ) : '';

        // Fetch strings + stats
        $strings = [];
        $total   = 0;
        $stats   = [ 'total' => 0, 'translated' => 0, 'untranslated' => 0, 'machine' => 0, 'human' => 0, 'percentage' => 0.0, 'crawl_running' => false ];

        if ( $iso ) {
            $result  = $this->get_strings( $iso, $filter, $search, $paged, $per_page );
            $strings = $result['strings'];
            $total   = $result['total'];
            $stats   = $this->get_stats( $iso );
        }

        $total_pages = (int) ceil( $total / $per_page );

        $base_url = admin_url( 'admin.php?page=transleti-translator&tab=translations' );
        ?>
        <h3 class="transleti-section-title"><?php esc_html_e( 'Translations', 'transleti-translator' ); ?></h3>
        <p class="transleti-section-desc">
            <?php esc_html_e( 'Review and edit every translated string. Changes here are saved as "Human reviewed" and will not be overwritten by auto-translation.', 'transleti-translator' ); ?>
        </p>

        <?php if ( empty( $secondary ) ) : ?>
            <div class="notice notice-info inline" style="margin:12px 0;">
                <p><?php esc_html_e( 'Add at least one secondary language on the Languages tab to start reviewing translations.', 'transleti-translator' ); ?></p>
            </div>
            <?php return; ?>
        <?php endif; ?>

        <!-- Language tabs -->
        <div class="transleti-lang-tabs">
            <?php foreach ( $secondary as $lang ) :
                $names = $languages->get_language_names( $lang );
                $url = add_query_arg( [ 'lang' => $lang ], $base_url );
                $active = $lang === $current_lang ? ' nav-tab-active' : '';
                ?>
                <a href="<?php echo esc_url( $url ); ?>" class="nav-tab<?php echo esc_attr( $active ); ?>">
                    <?php echo esc_html( $names['english_name'] ?? $lang ); ?>
                </a>
            <?php endforeach; ?>
        </div>

        <!-- Stats bar -->
        <?php if ( $stats['total'] > 0 ) : ?>
            <div class="transleti-stats-bar">
                <span class="transleti-stat">
                    <?php
                    /* translators: %d: total number of translatable strings */
                    echo esc_html( sprintf( __( 'Total: %d', 'transleti-translator' ), (int) $stats['total'] ) );
                    ?>
                </span>
                <span class="transleti-stat transleti-stat-translated">
                    <?php
                    /* translators: %d: number of translated strings */
                    echo esc_html( sprintf( __( 'Translated: %d', 'transleti-translator' ), (int) $stats['translated'] ) );
                    ?>
                </span>
                <span class="transleti-stat transleti-stat-untranslated">
                    <?php
                    /* translators: %d: number of untranslated strings */
                    echo esc_html( sprintf( __( 'Untranslated: %d', 'transleti-translator' ), (int) $stats['untranslated'] ) );
                    ?>
                </span>
                <span class="transleti-stat transleti-stat-progress">
                    <?php
                    /* translators: %s: completion percentage */
                    echo esc_html( sprintf( __( 'Progress: %s%%', 'transleti-translator' ), $stats['percentage'] ) );
                    ?>
                </span>
            </div>
            <?php if ( ! empty( $stats['crawl_running'] ) ) : ?>
                <p class="description" style="margin:-4px 0 12px;">
                    <?php esc_html_e( 'Auto-translation is still running in the background — new strings may keep appearing as pages are crawled. Progress is capped below 100% until the crawl completes.', 'transleti-translator' ); ?>
                </p>
            <?php endif; ?>
        <?php endif; ?>

        <!-- Filters & Search -->
        <div class="transleti-filters">
            <form method="get" action="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>">
                <input type="hidden" name="page" value="transleti-translator" />
                <input type="hidden" name="tab" value="translations" />
                <input type="hidden" name="lang" value="<?php echo esc_attr( $current_lang ); ?>" />

                <select name="filter">
                    <option value="all" <?php selected( $filter, 'all' ); ?>><?php esc_html_e( 'All strings', 'transleti-translator' ); ?></option>
                    <option value="translated" <?php selected( $filter, 'translated' ); ?>><?php esc_html_e( 'Translated', 'transleti-translator' ); ?></option>
                    <option value="untranslated" <?php selected( $filter, 'untranslated' ); ?>><?php esc_html_e( 'Untranslated', 'transleti-translator' ); ?></option>
                    <option value="machine" <?php selected( $filter, 'machine' ); ?>><?php esc_html_e( 'Machine translated', 'transleti-translator' ); ?></option>
                    <option value="human" <?php selected( $filter, 'human' ); ?>><?php esc_html_e( 'Human reviewed', 'transleti-translator' ); ?></option>
                </select>

                <input type="search" name="s" value="<?php echo esc_attr( $search ); ?>"
                       placeholder="<?php esc_attr_e( 'Search...', 'transleti-translator' ); ?>" />

                <button type="submit" class="button"><?php esc_html_e( 'Filter', 'transleti-translator' ); ?></button>

                <a href="<?php echo esc_url( wp_nonce_url( add_query_arg( [
                    'action' => 'transleti_export_translations',
                    'lang'   => $current_lang,
                ], admin_url( 'admin-ajax.php' ) ), 'transleti_export_translations' ) ); ?>" class="button" style="margin-left:auto;">
                    <?php esc_html_e( 'Export CSV', 'transleti-translator' ); ?>
                </a>
            </form>
        </div>

        <!-- Strings table -->
        <table class="wp-list-table widefat fixed striped transleti-strings-table">
            <thead>
                <tr>
                    <th class="check-column"><input type="checkbox" id="transleti-select-all" /></th>
                    <th class="column-original"><?php esc_html_e( 'Original', 'transleti-translator' ); ?></th>
                    <th class="column-translation"><?php esc_html_e( 'Translation', 'transleti-translator' ); ?></th>
                    <th class="column-status"><?php esc_html_e( 'Status', 'transleti-translator' ); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if ( empty( $strings ) ) : ?>
                    <tr>
                        <td colspan="4"><?php esc_html_e( 'No strings found.', 'transleti-translator' ); ?></td>
                    </tr>
                <?php else : ?>
                    <?php foreach ( $strings as $row ) : ?>
                        <tr data-id="<?php echo (int) $row->id; ?>" data-lang="<?php echo esc_attr( $iso ); ?>">
                            <td class="check-column">
                                <input type="checkbox" class="transleti-row-check" value="<?php echo (int) $row->id; ?>" />
                            </td>
                            <td class="column-original">
                                <div class="transleti-original-preview"><?php echo esc_html( mb_strimwidth( $row->original, 0, 150, '...' ) ); ?></div>
                            </td>
                            <td class="column-translation">
                                <div class="transleti-inline-edit" data-id="<?php echo (int) $row->id; ?>">
                                    <textarea class="transleti-inline-textarea" rows="2"><?php echo esc_textarea( $row->translated ?? '' ); ?></textarea>
                                    <div class="transleti-inline-actions">
                                        <button class="button button-small transleti-inline-save"><?php esc_html_e( 'Save', 'transleti-translator' ); ?></button>
                                        <span class="transleti-inline-status"></span>
                                    </div>
                                </div>
                            </td>
                            <td class="column-status">
                                <?php
                                $status = (int) $row->status;
                                $label = match ( $status ) {
                                    Transleti_Query::HUMAN_REVIEWED    => '<span class="transleti-status-badge transleti-status-human">' . esc_html__( 'Human', 'transleti-translator' ) . '</span>',
                                    Transleti_Query::MACHINE_TRANSLATED => '<span class="transleti-status-badge transleti-status-machine">' . esc_html__( 'Machine', 'transleti-translator' ) . '</span>',
                                    default => '<span class="transleti-status-badge transleti-status-new">' . esc_html__( 'New', 'transleti-translator' ) . '</span>',
                                };
                                echo wp_kses( $label, [ 'span' => [ 'class' => [] ] ] );
                                ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>

        <!-- Bulk actions -->
        <div class="transleti-bulk-actions">
            <button type="button" class="button" id="transleti-bulk-auto-translate">
                <?php esc_html_e( 'Auto-translate selected', 'transleti-translator' ); ?>
            </button>
        </div>

        <!-- Pagination -->
        <?php if ( $total_pages > 1 ) : ?>
            <div class="tablenav bottom">
                <div class="tablenav-pages">
                    <?php
                    echo wp_kses_post( paginate_links( [
                        'base'      => add_query_arg( 'paged', '%#%' ),
                        'format'    => '',
                        'current'   => $paged,
                        'total'     => $total_pages,
                        'prev_text' => '&laquo;',
                        'next_text' => '&raquo;',
                    ] ) );
                    ?>
                </div>
            </div>
        <?php endif; ?>
        <?php
    }

    // ========================================================================
    // Data retrieval
    // ========================================================================

    /**
     * Get strings from dictionary table with filtering.
     */
    private function get_strings( string $iso, string $filter, string $search, int $page, int $per_page ): array {
        global $wpdb;

        $table = $wpdb->prefix . 'transleti_dictionary_' . esc_sql( $iso );

        // Table name is derived from $wpdb->prefix + a hard-coded prefix +
        // an ISO code passed through esc_sql(); no untrusted input flows
        // into the identifier. WHERE fragment is built from a switch over a
        // closed set of filter strings and from $wpdb->prepare()-bound LIKE
        // clauses, never from raw user input.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
            return [ 'strings' => [], 'total' => 0 ];
        }

        $where  = '1=1';

        // Filter
        switch ( $filter ) {
            case 'translated':
                $where .= " AND translated != '' AND translated IS NOT NULL";
                break;
            case 'untranslated':
                $where .= " AND (translated = '' OR translated IS NULL)";
                break;
            case 'machine':
                $where .= ' AND status = ' . (int) Transleti_Query::MACHINE_TRANSLATED;
                break;
            case 'human':
                $where .= ' AND status = ' . (int) Transleti_Query::HUMAN_REVIEWED;
                break;
        }

        // Search
        if ( ! empty( $search ) ) {
            $like = '%' . $wpdb->esc_like( $search ) . '%';
            $where .= $wpdb->prepare( ' AND (original LIKE %s OR translated LIKE %s)', $like, $like );
        }

        // Count
        $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}` WHERE {$where}" );

        // Fetch page
        $offset = ( $page - 1 ) * $per_page;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, original, translated, status FROM `{$table}` WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d",
                $per_page,
                $offset
            )
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter

        return [ 'strings' => $rows ?: [], 'total' => $total ];
    }

    /**
     * Get translation stats for a language. Caps percentage below 100% when
     * the batch crawler is still running (new strings may still surface) or
     * when another language has more known rows than this one.
     */
    private function get_stats( string $iso ): array {
        global $wpdb;

        $table = $wpdb->prefix . 'transleti_dictionary_' . esc_sql( $iso );

        // Table name is built from $wpdb->prefix + a hard-coded prefix and an
        // ISO code through esc_sql(); no untrusted input is interpolated.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
            return [ 'total' => 0, 'translated' => 0, 'untranslated' => 0, 'machine' => 0, 'human' => 0, 'percentage' => 0.0, 'crawl_running' => false ];
        }

        $total        = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
        $translated   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}` WHERE translated != '' AND translated IS NOT NULL" );
        $machine      = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE status = %d", Transleti_Query::MACHINE_TRANSLATED ) );
        $human        = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE status = %d", Transleti_Query::HUMAN_REVIEWED ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $untranslated = $total - $translated;

        // Is the auto-translation crawl still running? If so, cap at 99% so
        // the user isn't misled into thinking everything is translated while
        // new strings are still being discovered.
        $batch = Transleti_Core::get_instance()->get_component( 'batch_translator' );
        $progress = $batch ? $batch->get_progress() : [];
        $crawl_running = ( ( $progress['status'] ?? 'idle' ) === 'running' ) || empty( $progress['completed'] );

        $percentage = 0.0;
        if ( $total > 0 ) {
            $percentage = round( ( $translated / $total ) * 100, 1 );
            if ( $percentage >= 100 && $crawl_running ) {
                $percentage = 99.9;
            }
        }

        return compact( 'total', 'translated', 'untranslated', 'machine', 'human', 'percentage', 'crawl_running' );
    }

    // ========================================================================
    // AJAX handlers
    // ========================================================================

    /**
     * Inline save a single translation.
     */
    public function ajax_inline_save(): void {
        check_ajax_referer( 'transleti_settings', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized' );
        }

        $id         = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
        // Translation may legitimately contain HTML/markup — wp_kses_post()
        // strips disallowed tags but preserves formatting that sanitize_text_field would lose.
        $translated = isset( $_POST['translated'] ) ? wp_kses_post( wp_unslash( $_POST['translated'] ) ) : '';
        $lang_iso   = isset( $_POST['lang'] ) ? sanitize_text_field( wp_unslash( $_POST['lang'] ) ) : '';

        if ( $id <= 0 || empty( $lang_iso ) ) {
            wp_send_json_error( 'Missing parameters' );
        }

        $query = Transleti_Core::get_instance()->get_component( 'query' );
        $status = empty( $translated ) ? Transleti_Query::NOT_TRANSLATED : Transleti_Query::HUMAN_REVIEWED;
        $result = $query->update_translation( $id, $translated, $status, $lang_iso );

        if ( $result ) {
            wp_send_json_success( [ 'status' => $status ] );
        }

        wp_send_json_error( 'Save failed' );
    }

    /**
     * Bulk auto-translate selected strings.
     */
    public function ajax_bulk_translate(): void {
        check_ajax_referer( 'transleti_settings', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized' );
        }

        $ids      = isset( $_POST['ids'] ) && is_array( $_POST['ids'] )
            ? array_map( 'intval', wp_unslash( $_POST['ids'] ) )
            : [];
        $lang_iso = sanitize_text_field( wp_unslash( $_POST['lang'] ?? '' ) );

        if ( empty( $ids ) || empty( $lang_iso ) ) {
            wp_send_json_error( 'Missing parameters' );
        }

        // Get locale from ISO
        $languages = Transleti_Core::get_instance()->get_component( 'languages' );
        $locale = '';
        foreach ( $this->settings['translation_languages'] as $lang ) {
            // Match by storage_key so regional variants route to their own table.
            if ( $languages->get_storage_key( $lang ) === $lang_iso ) {
                $locale = $lang;
                break;
            }
        }

        if ( empty( $locale ) ) {
            wp_send_json_error( 'Invalid language' );
        }

        global $wpdb;
        $table = $wpdb->prefix . 'transleti_dictionary_' . esc_sql( $lang_iso );

        // Get originals for selected IDs. Table name is derived from
        // $wpdb->prefix + esc_sql() ISO code; placeholders string is a
        // dynamically generated list of `%d` markers (one per int ID), then
        // each ID is bound through $wpdb->prepare()'s variadic spread.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        $rows = $wpdb->get_results(
            $wpdb->prepare( "SELECT id, original FROM `{$table}` WHERE id IN ({$placeholders})", ...$ids )
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

        if ( empty( $rows ) ) {
            wp_send_json_error( 'No strings found' );
        }

        $mt = Transleti_Core::get_instance()->get_component( 'machine_translator' );
        if ( ! $mt || ! $mt->is_available() ) {
            wp_send_json_error( 'Machine translation not available' );
        }

        $query   = Transleti_Core::get_instance()->get_component( 'query' );
        $strings = [];
        foreach ( $rows as $row ) {
            $strings[ $row->id ] = $row->original;
        }

        $translations = $mt->translate( $strings, $locale, $this->settings['default_language'] );

        $count = 0;
        foreach ( $translations as $original => $translated ) {
            // Find the ID for this original
            foreach ( $rows as $row ) {
                if ( $row->original === $original ) {
                    $query->update_translation( (int) $row->id, $translated, Transleti_Query::MACHINE_TRANSLATED, $lang_iso );
                    $count++;
                    break;
                }
            }
        }

        wp_send_json_success( [ 'translated' => $count ] );
    }

    /**
     * Export translations as CSV.
     */
    public function ajax_export(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Unauthorized' );
        }
        check_admin_referer( 'transleti_export_translations' );

        $lang = isset( $_GET['lang'] ) ? sanitize_text_field( wp_unslash( $_GET['lang'] ) ) : '';
        if ( empty( $lang ) ) {
            wp_die( 'No language specified' );
        }

        $languages = Transleti_Core::get_instance()->get_component( 'languages' );
        $iso = $languages->get_storage_key( $lang );

        global $wpdb;
        $table = $wpdb->prefix . 'transleti_dictionary_' . esc_sql( $iso );

        // Table name is derived from $wpdb->prefix + esc_sql() ISO code (safe).
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results( "SELECT original, translated, status FROM `{$table}` ORDER BY id DESC" );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        $names = $languages->get_language_names( $lang );
        $filename = 'transleti-' . $iso . '-' . gmdate( 'Y-m-d' ) . '.csv';

        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename=' . $filename );

        $csv   = $this->csv_row( [ 'Original', 'Translation (' . ( $names['english_name'] ?? $iso ) . ')', 'Status' ] );
        foreach ( $rows ?: [] as $row ) {
            $status_label = match ( (int) $row->status ) {
                Transleti_Query::HUMAN_REVIEWED     => 'human',
                Transleti_Query::MACHINE_TRANSLATED => 'machine',
                default                       => 'untranslated',
            };
            $csv .= $this->csv_row( [ $row->original, $row->translated, $status_label ] );
        }
        echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV body is built from quoted fields.
        exit;
    }

    /**
     * Build a single CSV line with RFC 4180 quoting.
     */
    private function csv_row( array $fields ): string {
        $quoted = array_map(
            static function ( $v ): string {
                return '"' . str_replace( '"', '""', (string) $v ) . '"';
            },
            $fields
        );
        return implode( ',', $quoted ) . "\r\n";
    }
}
