<?php
/**
 * WPML Translation Dashboard Widget
 *
 * Shows translation progress per language when running in WPML mode.
 *
 * @package Transleti
 */

if (!defined('ABSPATH')) {
    die;
}

// This file integrates with WPML at the API and database level. Plugin Check
// flags two unavoidable, intentional patterns here:
//  1. It invokes WPML's own hooks (wpml_object_id, wpml_element_language_code,
//     wpml_default_language, …) which must be called by their exact, unprefixed
//     names — they are WPML's public API, not hooks this plugin defines.
//  2. It queries WPML's custom tables (icl_translations, icl_strings,
//     icl_string_translations, icl_languages) directly, as WordPress exposes no
//     API for them.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching

class Transleti_WPML_Dashboard_Widget {
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB


    public function __construct() {
        add_action('wp_dashboard_setup', array($this, 'register_widget'));
    }

    public function register_widget() {
        wp_add_dashboard_widget(
            'transleti_wpml_translation_progress',
            __('Translation Progress (WPML)', 'transleti-translator'),
            array($this, 'render_widget')
        );
    }

    /**
     * Get translation counts per language from WPML tables.
     */
    private function get_counts() {
        global $wpdb;

        // Cache for 5 minutes to avoid slowing down the dashboard
        $cached = get_transient('transleti_wpml_dashboard_counts');
        if ($cached !== false) {
            return $cached;
        }

        if (!class_exists('Transleti_Multilingual_Detector')) {
            require_once __DIR__ . '/class-multilingual-detector.php';
        }
        $detector = Transleti_Multilingual_Detector::get_instance();
        $targets  = $detector->get_target_languages();
        $default  = $detector->get_default_language();

        $default_code = $detector->locale_to_wpml_code($default);

        // Translatable post types: use WPML's own config, exclude technical types
        $exclude_types = array('custom_css', 'customize_changeset', 'wp_global_styles', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_font_family', 'wp_font_face', 'oembed_cache', 'user_request', 'nav_menu_item', 'wp_block', 'product_variation', 'cookielawinfo', 'jt-product-table');
        $wpml_settings = get_option('icl_sitepress_settings', array());
        $sync = isset($wpml_settings['custom_posts_sync_option']) ? $wpml_settings['custom_posts_sync_option'] : array();
        $post_types = array('post', 'page');
        foreach ($sync as $pt => $mode) {
            if ((int) $mode > 0 && !in_array($pt, $post_types, true)) {
                $post_types[] = $pt;
            }
        }
        $post_types = array_diff($post_types, $exclude_types);

        // Build element_type list for filtering (post_page, post_post, etc.)
        $element_type_list = array();
        foreach ($post_types as $pt) {
            $element_type_list[] = "'" . esc_sql('post_' . $pt) . "'";
        }
        $element_type_in = implode(',', $element_type_list);

        // Total published posts in default language
        $total_posts = (int) $wpdb->get_var( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter
            "SELECT COUNT(DISTINCT t.element_id)
             FROM {$wpdb->prefix}icl_translations t
             INNER JOIN {$wpdb->posts} p ON p.ID = t.element_id
             WHERE t.language_code = '" . esc_sql($default_code) . "'
               AND t.element_type IN ({$element_type_in})
               AND p.post_status = 'publish'"
        );

        $counts = array();

        foreach ($targets as $locale) {
            $lang_code = $detector->locale_to_wpml_code($locale);

            // Count translated posts for this language (same post types as total)
            $translated = (int) $wpdb->get_var($wpdb->prepare( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter
                "SELECT COUNT(DISTINCT t2.element_id)
                 FROM {$wpdb->prefix}icl_translations t1
                 INNER JOIN {$wpdb->prefix}icl_translations t2
                     ON t2.trid = t1.trid AND t2.language_code = %s
                 INNER JOIN {$wpdb->posts} p ON p.ID = t1.element_id
                 WHERE t1.language_code = %s
                   AND t1.element_type IN ({$element_type_in})
                   AND p.post_status = 'publish'",
                $lang_code,
                $default_code
            ));

            // Count strings translated via icl_strings / icl_string_translations
            $string_total = 0;
            $string_done  = 0;

            $strings_table = $wpdb->prefix . 'icl_strings';
            $st_table      = $wpdb->prefix . 'icl_string_translations';

            if ($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $strings_table))
                && $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $st_table))) {
                // Count only translatable strings (exclude URLs, colors, booleans, emails, numbers, and untranslatable/admin-only contexts)
                $string_total = (int) $wpdb->get_var(
                    "SELECT COUNT(*) FROM {$strings_table}
                     WHERE LENGTH(value) > 1
                       AND value NOT REGEXP '^https?://'
                       AND value NOT REGEXP '^[0-9.,[:space:]%]+$'
                       AND value NOT IN ('0','1','true','false','yes','no')
                       AND value NOT REGEXP '^#[0-9a-fA-F]{3,8}$'
                       AND value NOT REGEXP '^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\\\\.[a-zA-Z]{2,}$'
                       AND value REGEXP '[a-zA-Z]{2,}'
                       AND context NOT LIKE 'gutenberg-%'
                       AND context NOT LIKE 'admin_texts_%'
                       AND context != 'WP Endpoints'
                       AND context NOT LIKE 'sitepress-%'
                       AND context NOT LIKE 'wpml-%'
                       AND context NOT LIKE '%wc-admin%'
                       AND context NOT LIKE '%\\_stripe\\_admin%'
                       AND context NOT LIKE '%\\_stripe\\_%\\_page%'
                       AND context NOT LIKE 'advanced-database-cleaner%'
                       AND context NOT LIKE 'default-wp-edit-%'
                       AND context NOT LIKE 'default-wp-block-editor'
                       AND context NOT LIKE 'default-wp-editor'
                       AND context NOT LIKE 'default-wp-components'
                       AND context NOT LIKE 'default-post'
                       AND context != 'icon-picker'
                       AND context NOT LIKE '%-editor-script'
                       AND context NOT LIKE '%-editor-script-%'
                       AND context != 'csf'
                       AND context NOT LIKE 'default-wp-block-library'"
                );
                $string_done  = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$st_table} st
                     INNER JOIN {$strings_table} s ON s.id = st.string_id
                     WHERE st.language = %s AND st.status = 10
                       AND LENGTH(s.value) > 1
                       AND s.value NOT REGEXP '^https?://'
                       AND s.value NOT REGEXP '^[0-9.,[:space:]%%]+$'
                       AND s.value NOT IN ('0','1','true','false','yes','no')
                       AND s.value NOT REGEXP '^#[0-9a-fA-F]{3,8}$'
                       AND s.value NOT REGEXP '^[a-zA-Z0-9.%%+-]+@[a-zA-Z0-9.-]+\\\\.[a-zA-Z]{2,}$'
                       AND s.value REGEXP '[a-zA-Z]{2,}'
                       AND s.context NOT LIKE 'gutenberg-%%'
                       AND s.context NOT LIKE 'admin_texts_%%'
                       AND s.context != 'WP Endpoints'
                       AND s.context NOT LIKE 'sitepress-%%'
                       AND s.context NOT LIKE 'wpml-%%'
                       AND s.context NOT LIKE '%%wc-admin%%'
                       AND s.context NOT LIKE '%%\\_stripe\\_admin%%'
                       AND s.context NOT LIKE '%%\\_stripe\\_%%\\_page%%'
                       AND s.context NOT LIKE 'advanced-database-cleaner%%'
                       AND s.context NOT LIKE 'default-wp-edit-%%'
                       AND s.context NOT LIKE 'default-wp-block-editor'
                       AND s.context NOT LIKE 'default-wp-editor'
                       AND s.context NOT LIKE 'default-wp-components'
                       AND s.context NOT LIKE 'default-post'
                       AND s.context != 'icon-picker'
                       AND s.context NOT LIKE '%%-editor-script'
                       AND s.context NOT LIKE '%%-editor-script-%%'
                       AND s.context != 'csf'
                       AND s.context NOT LIKE 'default-wp-block-library'",
                    $lang_code
                ));
            }

            // Count slug translations: total = translated posts, done = those with a different slug
            // Exclude posts already processed by Transleti — if slug is still the same, it's an international word
            $slug_total = $translated;
            $slug_untranslated = (int) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter
                "SELECT COUNT(*)
                 FROM {$wpdb->prefix}icl_translations t_orig
                 INNER JOIN {$wpdb->prefix}icl_translations t_trans
                    ON t_trans.trid = t_orig.trid AND t_trans.language_code = %s
                 INNER JOIN {$wpdb->posts} p_orig
                    ON p_orig.ID = t_orig.element_id AND p_orig.post_status = 'publish'
                 INNER JOIN {$wpdb->posts} p_trans
                    ON p_trans.ID = t_trans.element_id AND p_trans.post_status = 'publish'
                 WHERE t_orig.language_code = %s
                   AND t_orig.element_type IN ({$element_type_in})
                   AND (
                       p_trans.post_name = p_orig.post_name
                       OR p_trans.post_name REGEXP CONCAT('^', p_orig.post_name, '-[0-9]+$')
                   )
                   AND NOT EXISTS (
                       SELECT 1 FROM {$wpdb->postmeta} pm
                       WHERE pm.post_id = p_trans.ID
                         AND pm.meta_key = '_transleti_translated'
                   )",
                $lang_code,
                $default_code
            ));
            $slug_done = $slug_total - $slug_untranslated;

            $counts[$locale] = array(
                'posts_total'      => $total_posts,
                'posts_translated' => $translated,
                'string_total'     => $string_total,
                'string_done'      => $string_done,
                'slug_total'       => $slug_total,
                'slug_done'        => $slug_done,
            );
        }

        set_transient('transleti_wpml_dashboard_counts', $counts, 300);
        return $counts;
    }

    public function render_widget() {
        $counts = $this->get_counts();

        if (empty($counts)) {
            echo '<p>' . esc_html__('No translation languages configured.', 'transleti-translator') . '</p>';
            return;
        }

        // Batch queue status
        if (class_exists('Transleti_WPML_Batch_Translator')) {
            $batch = new Transleti_WPML_Batch_Translator();
            $queue = $batch->get_queue();
            $pending = 0;
            foreach ($queue['items'] as $item) {
                if ($item['status'] === 'pending' || $item['status'] === 'processing') {
                    $pending++;
                }
            }
            if ($pending > 0) {
                echo '<div style="background:#fff3cd;border-left:4px solid #f0ad4e;padding:8px 12px;margin-bottom:12px;border-radius:2px">';
                echo '<strong>' . esc_html__('Batch translation in progress', 'transleti-translator') . '</strong><br>';
                /* translators: %d: number of pending items */
                /* translators: %d: number of items in translation queue */
                echo esc_html(sprintf(esc_html__('%d items remaining in queue', 'transleti-translator'), $pending));
                echo '</div>';
            }
        }

        echo '<div style="display:flex;gap:18px;align-items:flex-start;flex-wrap:wrap">';
        foreach ($counts as $locale => $data) {
            echo '<div style="flex:1;min-width:220px;padding:6px;border-radius:4px;background:#fafafa">';
            echo '<h4 style="margin-bottom:6px">' . esc_html($locale) . '</h4>';
            $this->render_bar(__('Posts', 'transleti-translator'), $data['posts_translated'], $data['posts_total']);
            $this->render_bar(__('Strings', 'transleti-translator'), $data['string_done'], $data['string_total']);
            $this->render_bar(__('Slugs', 'transleti-translator'), $data['slug_done'], $data['slug_total']);
            echo '</div>';
        }
        echo '</div>';

        // Cron status indicator
        $next = wp_next_scheduled('transleti_wpml_batch_translate');
        if ($next) {
            echo '<div style="margin-top:10px;padding:6px 10px;background:#d4edda;border-radius:3px;font-size:0.9em;color:#155724">';
            echo '<span class="dashicons dashicons-yes-alt" style="font-size:14px;width:14px;height:14px;margin-right:4px;vertical-align:middle"></span>';
            echo esc_html__('Automatic translation active', 'transleti-translator');
            echo '</div>';
        }

        echo '<div style="margin-top:8px;font-size:0.9em;color:#666">';
        /* translators: %s: date and time */
        /* translators: %s: date and time of last update */
        echo esc_html(sprintf(esc_html__('Updated: %s', 'transleti-translator'), gmdate('Y-m-d H:i:s')));
        echo '</div>';
    }

    private function render_bar($label, $done, $total) {
        $pct = $total > 0 ? round(($done / $total) * 100, 1) : 100;
        $pct = min($pct, 100); // Safety cap
        $done = min($done, $total); // Cap display value
        $color = $pct >= 80 ? '#2ecc71' : ($pct >= 40 ? '#f1c40f' : '#e74c3c');

        echo '<div style="margin-bottom:12px">';
        echo '<strong>' . esc_html($label) . '</strong> — ';
        echo esc_html(number_format_i18n($done) . ' / ' . number_format_i18n($total));
        echo ' (' . esc_html($pct . '%') . ')';
        echo '<div style="background:#e6e6e6;border-radius:4px;height:14px;margin-top:6px;overflow:hidden">';
        echo '<div style="width:' . esc_attr($pct) . '%;height:14px;background:' . esc_attr($color) . '"></div>';
        echo '</div>';
        echo '</div>';
    }
// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB
}

