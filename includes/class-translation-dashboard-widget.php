<?php

if (!defined('ABSPATH')) {
    die;
}

class Transleti_Translation_Dashboard_Widget {
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB


    public function __construct() {
        add_action('wp_dashboard_setup', array($this, 'register_widget'));
    }

    public function register_widget() {
        wp_add_dashboard_widget(
            'transleti_translation_progress',
            __('Translation Progress', 'transleti-translator'),
            array($this, 'render_widget')
        );
    }

    private function get_counts() {
        global $wpdb;
        $counts = array();

        $settings = get_option('trp_settings', array());
        $default = isset($settings['default-language']) ? $settings['default-language'] : 'en_US';
        $langs = isset($settings['translation-languages']) ? $settings['translation-languages'] : array();

        $counts['per_language'] = array();

        // Total crawlable URLs: the very list the crawler walks, when it has
        // been built. Counting every public post instead included WooCommerce
        // products attached to a listing (the crawler skips them: they only
        // redirect to the listing), so a finished site showed 55 %.
        $crawl_urls = get_transient('transleti_trp_crawl_urls');
        $crawl_ids  = array();
        if (is_array($crawl_urls) && !empty($crawl_urls)) {
            foreach ($crawl_urls as $page) {
                if (isset($page['id'])) {
                    $crawl_ids[$page['id']] = true;
                }
            }
        }

        // Fallback before the first crawl: published posts + public taxonomy terms
        $post_types = get_post_types(array('public' => true), 'names');
        $placeholders = implode(",", array_fill(0, count($post_types), "%s"));
        $total_pages = (int) $wpdb->get_var(
            $wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ($placeholders) AND post_status = %s", array_merge(array_values($post_types), array("publish")))
        );
        $taxonomies = get_taxonomies(array('public' => true), 'names');
        foreach ($taxonomies as $tax) {
            $total_pages += (int) wp_count_terms(array('taxonomy' => $tax, 'hide_empty' => false));
        }
        if (!empty($crawl_ids)) {
            $total_pages = count($crawl_ids);
        }

        // Crawl state from wp_options
        $crawl_state = get_option('transleti_trp_crawl_state', array());

        foreach ($langs as $lang) {
            if ($lang === $default) continue;
            $lang_suffix = strtolower($lang); // e.g. es_es

            // Gettext table
            $gettext_table = $wpdb->prefix . 'trp_gettext_' . $lang_suffix;
            $gettext_total = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $gettext_table)) ? (int) $wpdb->get_var("SELECT COUNT(*) FROM {$gettext_table}") : 0;
            // Done = anything the pipeline has already resolved, not just the
            // human-reviewed ones. Counting only status=2 marked machine
            // translations (1) and premium ones (4) as pending FOREVER: on a
            // real site that showed "15,205 strings pending" while every table
            // was in fact at 100%, and the bar could never reach the end.
            //
            // Status 4 is PREMIUM_TRANSLATED — a finished translation from the
            // premium engine, not an echo. (An earlier version of this comment
            // said 4 meant "the engine returned the text unchanged". That is
            // wrong and it mattered: those 15.205 strings were good translations
            // that were not being shown, which is a different bug entirely. The
            // echo is LT_FAILED = 3.) New rows are no longer written as 4 — the
            // status is invisible to TranslatePress — but old ones are still
            // counted here until the migration converts them.
            $gettext_done = $gettext_total ? (int) $wpdb->get_var("SELECT COUNT(*) FROM {$gettext_table} WHERE status IN (1,2,4)") : 0;

            // Counted straight from status=0, the same way the dictionary does
            // it, instead of deriving it as total-done: a status added later
            // would otherwise show up as pending work that never finishes.
            $gettext_pending = $gettext_total ? (int) $wpdb->get_var("SELECT COUNT(*) FROM {$gettext_table} WHERE status=0") : 0;

            // Dictionary table (from default -> lang)
            $dict_table = $wpdb->prefix . 'trp_dictionary_' . strtolower($default) . '_' . $lang_suffix;
            $dict_total = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $dict_table)) ? (int) $wpdb->get_var("SELECT COUNT(*) FROM {$dict_table}") : 0;
            $dict_done = $dict_total ? (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$dict_table} WHERE status IN (1,2) AND translated IS NOT NULL AND translated != %s", '')) : 0;
            $dict_pending = $dict_total ? (int) $wpdb->get_var("SELECT COUNT(*) FROM {$dict_table} WHERE status=0") : 0;

            // Slugs (count status 1 and 2 with non-empty translation as done)
            $slug_orig_table = $wpdb->prefix . 'trp_slug_originals';
            $slug_trans_table = $wpdb->prefix . 'trp_slug_translations';
            $slug_total = 0;
            $slug_done = 0;
            if ($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $slug_orig_table))) {
                // System slugs (wp-admin, post.php...) are never translated on
                // purpose, so they are left out of both counts: otherwise the bar
                // could never reach 100%.
                list($skip_sql, $skip_args) = class_exists('Transleti_TRP_Batch_Translator')
                    ? Transleti_TRP_Batch_Translator::system_slug_exclusion('s.original')
                    : array('', array());
                $slug_total = (int) ( $skip_args
                    ? $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$slug_orig_table} s WHERE 1=1{$skip_sql}", $skip_args))
                    : $wpdb->get_var("SELECT COUNT(*) FROM {$slug_orig_table} s") );
                if ($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $slug_trans_table))) {
                    $slug_done = (int) $wpdb->get_var($wpdb->prepare(
                        "SELECT COUNT(*) FROM {$slug_trans_table} t JOIN {$slug_orig_table} s ON s.id = t.original_id
                         WHERE t.language=%s AND t.status IN (1,2) AND t.translated IS NOT NULL AND t.translated != %s{$skip_sql}",
                        array_merge(array($lang, ''), $skip_args)
                    ));
                }
            }

            // Crawl progress: count pages crawled for this language
            $crawl_done = 0;
            $crawl_last = 0;
            foreach ($crawl_state as $key => $timestamp) {
                if (strpos($key, $lang . '|') === 0) {
                    // Only pages still on the list count as done.
                    if (!empty($crawl_ids) && !isset($crawl_ids[substr($key, strlen($lang) + 1)])) {
                        continue;
                    }
                    $crawl_done++;
                    if ($timestamp > $crawl_last) $crawl_last = $timestamp;
                }
            }

            $counts['per_language'][$lang] = array(
                'gettext_total'   => $gettext_total,
                'gettext_done'    => $gettext_done,
                'gettext_pending' => $gettext_pending,
                'dict_total'    => $dict_total,
                'dict_done'     => $dict_done,
                'dict_pending'  => $dict_pending,
                'slug_total'    => $slug_total,
                'slug_done'     => $slug_done,
                'crawl_done'    => $crawl_done,
                'crawl_total'   => $total_pages,
                'crawl_last'    => $crawl_last,
            );
        }

        return $counts;
    }

    public function render_widget() {
        $c = $this->get_counts();

        if (empty($c['per_language'])) {
            echo '<p>' . esc_html__('No translation languages configured.', 'transleti-translator') . '</p>';
            return;
        }

        // Batch translation status indicator
        $this->render_batch_status($c);

        echo '<div style="display:flex;gap:18px;align-items:flex-start;flex-wrap:wrap">';
        foreach ($c['per_language'] as $lang => $data) {
            echo '<div style="flex:1;min-width:220px;padding:6px;border-radius:4px;background:#fafafa">';
            echo '<h4 style="margin-bottom:6px">' . esc_html($lang) . '</h4>';
            $this->render_bar(__('Crawl (scan)', 'transleti-translator'), $data['crawl_done'], $data['crawl_total'], 0, $data['crawl_last']);
            $this->render_bar(__('Gettext', 'transleti-translator'), $data['gettext_done'], $data['gettext_total'], $data['gettext_pending'] ?? 0);
            $this->render_bar(__('Dictionary', 'transleti-translator'), $data['dict_done'], $data['dict_total'], $data['dict_pending']);
            $this->render_bar(__('Slugs', 'transleti-translator'), $data['slug_done'], $data['slug_total']);
            echo '</div>';
        }
        echo '</div>';

        /* translators: %s: date and time */
        /* translators: %s: date and time of last update */
        echo '<div style="margin-top:8px;font-size:0.9em;color:#666">' . esc_html(sprintf(esc_html__('Updated: %s', 'transleti-translator'), gmdate('Y-m-d H:i:s'))) . '</div>';

        // Show last run telemetry when available
        $last = get_option('transleti_last_run', false);
        if ($last && is_array($last)) {
            echo '<hr style="margin-top:10px;margin-bottom:10px">';
            echo '<div style="font-size:0.9em;color:#333">';
            echo '<strong>' . esc_html__('Last run:', 'transleti-translator') . '</strong> ' . esc_html($last['time']) . '<br>';
            echo '<strong>' . esc_html__('Total processed:', 'transleti-translator') . '</strong> ' . esc_html(number_format_i18n(isset($last['total']) ? $last['total'] : 0)) . '<br>';
            echo '<strong>' . esc_html__('Batch size:', 'transleti-translator') . '</strong> ' . esc_html(isset($last['batch_size']) ? $last['batch_size'] : '-');
            if (!empty($last['processed']) && is_array($last['processed'])) {
                echo '<div style="margin-top:8px">';
                echo '<strong>' . esc_html__('Processed by language:', 'transleti-translator') . '</strong>';
                echo '<ul style="margin:6px 0 0 16px;padding:0;font-size:0.9em">';
                foreach ($last['processed'] as $l => $cnt) {
                    echo '<li>' . esc_html($l) . ': ' . esc_html(number_format_i18n($cnt)) . '</li>';
                }
                echo '</ul>';
                echo '</div>';
            }
            echo '</div>';
        }

        // Cron status indicator
        $next = wp_next_scheduled('transleti_trp_batch_translate');
        if ($next) {
            echo '<div style="margin-top:10px;padding:6px 10px;background:#d4edda;border-radius:3px;font-size:0.9em;color:#155724">';
            echo '<span class="dashicons dashicons-yes-alt" style="font-size:14px;width:14px;height:14px;margin-right:4px;vertical-align:middle"></span>';
            echo esc_html__('Automatic translation active', 'transleti-translator');
            echo '</div>';
        } else {
            echo '<div style="margin-top:10px;padding:6px 10px;background:#f8d7da;border-radius:3px;font-size:0.9em;color:#721c24">';
            echo '<span class="dashicons dashicons-warning" style="font-size:14px;width:14px;height:14px;margin-right:4px;vertical-align:middle"></span>';
            echo esc_html__('Automatic translation not scheduled', 'transleti-translator');
            echo '</div>';
        }
    }

    /**
     * Render batch translation status banner.
     */
    private function render_batch_status($counts) {
        $lock = get_transient('transleti_trp_batch_lock');
        $last = get_option('transleti_last_run', array());
        $last_time = isset($last['time']) ? strtotime($last['time']) : 0;

        // Count total pending strings across all languages
        $total_pending = 0;
        $total_gettext_pending = 0;
        $total_dict_pending = 0;
        foreach ($counts['per_language'] as $data) {
            $total_gettext_pending += isset($data['gettext_pending'])
                ? (int) $data['gettext_pending']
                : max(0, $data['gettext_total'] - $data['gettext_done']);
            $total_dict_pending += $data['dict_pending'];
        }
        $total_pending = $total_gettext_pending + $total_dict_pending;

        if ($lock) {
            // Batch is running right now
            echo '<div style="background:#fff3cd;border-left:4px solid #f0ad4e;padding:8px 12px;margin-bottom:12px;border-radius:2px">';
            echo '<strong>' . esc_html__('Batch translation in progress', 'transleti-translator') . '</strong>';
            if ($total_pending > 0) {
                echo '<br>';
                /* translators: %s: number of pending strings */
                echo esc_html(sprintf(__('%s strings pending', 'transleti-translator'), number_format_i18n($total_pending)));
            }
            echo '</div>';
        } elseif ($total_pending > 0 && $last_time > 0 && (time() - $last_time) < 300) {
            // Batch ran recently and there are still strings to translate
            echo '<div style="background:#d1ecf1;border-left:4px solid #17a2b8;padding:8px 12px;margin-bottom:12px;border-radius:2px">';
            echo '<strong>' . esc_html__('Translation in progress', 'transleti-translator') . '</strong><br>';
            /* translators: %s: number of pending strings */
            echo esc_html(sprintf(__('%s strings pending', 'transleti-translator'), number_format_i18n($total_pending)));
            if (isset($last['total']) && $last['total'] > 0) {
                /* translators: %s: number of strings translated in last run */
                echo ' — ' . esc_html(sprintf(__('%s translated last run', 'transleti-translator'), number_format_i18n($last['total'])));
            }
            echo '</div>';
        }
    }

    private function render_bar($label, $done, $total, $pending = 0, $last_timestamp = 0) {
        $pct = $total > 0 ? round(($done / $total) * 100, 1) : 100;
        $color = $pct >= 80 ? '#2ecc71' : ($pct >= 40 ? '#f1c40f' : '#e74c3c');
        $done_text = number_format_i18n($done);
        $total_text = number_format_i18n($total);
        $extra = '';
        if ($pending > 0) {
            /* translators: %s: number of pending items */
            /* translators: %s: number of pending translations */
            $extra .= ' — ' . sprintf(esc_html__('%s pending', 'transleti-translator'), number_format_i18n($pending));
        }
        if ($last_timestamp > 0) {
            $ago = human_time_diff($last_timestamp, time());
            /* translators: %s: human-readable time difference */
            /* translators: %s: human-readable time difference */
            $extra .= ' — ' . sprintf(esc_html__('%s ago', 'transleti-translator'), $ago);
        }

        echo '<div style="margin-bottom:12px">';
        echo '<strong>' . esc_html($label) . '</strong> — ' . esc_html("$done_text / $total_text") . ' (' . esc_html("$pct%") . ')' . wp_kses_post($extra);
        echo '<div style="background:#e6e6e6;border-radius:4px;height:14px;margin-top:6px;overflow:hidden">';
        echo '<div style="width:' . esc_attr($pct) . '%;height:14px;background:' . esc_attr($color) . '"></div>';
        echo '</div>';
        echo '</div>';
    }
// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB
}

