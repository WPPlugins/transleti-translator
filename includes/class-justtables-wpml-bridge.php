<?php
/**
 * JustTables Pro <-> WPML String Translation Bridge
 *
 * Registers JustTables UI strings (column headings, button texts, status labels)
 * with WPML String Translation and applies translations when the table renders.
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

class Transleti_JustTables_WPML_Bridge {
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB


    /** WPML string context for JustTables strings */
    const CONTEXT = 'JustTables Pro';

    /** Post meta key where JustTables stores table config */
    const META_KEY = '_jt_product_table_options';

    /** Text setting keys that contain translatable strings */
    private static $text_keys = array(
        'view-product-button-text',
        'select-all-checkbox-label',
        'matc-button-text',
        'large-atc-button-text',
        'in-stock-status-text',
        'in-stock-with-quantity-status-text',
        'in-stock-with-quantity-and-backorder-status-text',
        'out-of-stock-status-text',
        'available-for-backorder-status-text',
        'select-variation-text',
        'select-variation-all-options-text',
        'variation-not-available-text',
        'products-not-found-text',
        'paginate-info-text',
        'search-box-placeholder-text',
        'filter-options-label',
        'filter-options-reset-button-text',
    );

    /** Cached translations for the current request */
    private $translation_cache = null;

    public function __construct() {
        // Register strings with WPML (runs once daily via transient)
        add_action('init', array($this, 'maybe_register_strings'));

        // Apply translations when JustTables reads its config
        add_filter('get_post_metadata', array($this, 'filter_table_options'), 10, 4);
    }

    /**
     * Register strings once daily (idempotent but avoids repeated DB queries).
     */
    public function maybe_register_strings() {
        if (get_transient('transleti_jt_strings_ok')) {
            return;
        }
        $this->register_strings();
        set_transient('transleti_jt_strings_ok', 1, DAY_IN_SECONDS);
    }

    /**
     * Register all JustTables UI strings with WPML String Translation.
     */
    public function register_strings() {
        if (!function_exists('icl_register_string')) {
            return;
        }

        // Only register strings when on the default language to prevent
        // saving non-English values as source strings (e.g. if admin
        // configured the table while browsing in another language).
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
        $current_lang = apply_filters('wpml_current_language', null);
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
        $default_lang = apply_filters('wpml_default_language', null);
        if ($current_lang && $default_lang && $current_lang !== $default_lang) {
            return;
        }

        $tables = get_posts(array(
            'post_type'      => 'jt-product-table',
            'posts_per_page' => -1,
            'post_status'    => 'any',
        ));

        foreach ($tables as $table) {
            $opts = get_post_meta($table->ID, self::META_KEY, true);
            if (empty($opts) || !is_array($opts)) {
                continue;
            }

            $prefix = 'table-' . $table->ID;

            // Column headings
            if (isset($opts['columns']) && is_array($opts['columns'])) {
                foreach ($opts['columns'] as $col_id => $col) {
                    if (!empty($col['heading'])) {
                        icl_register_string(
                            self::CONTEXT,
                            $prefix . '-col-' . $col_id,
                            $col['heading']
                        );
                    }
                }
            }

            // Text settings
            foreach (self::$text_keys as $key) {
                if (isset($opts[$key]) && $opts[$key] !== '') {
                    icl_register_string(
                        self::CONTEXT,
                        $prefix . '-' . $key,
                        $opts[$key]
                    );
                }
            }
        }
    }

    /**
     * Load all translations for a given language from the DB.
     *
     * Uses a single query to fetch all translations for the JustTables Pro
     * context, then caches them for the request. Much more reliable than
     * icl_t() which can fail in CLI/cron/AJAX contexts.
     *
     * @param string $lang WPML language code (e.g. 'es').
     * @return array Map of string name => translated value.
     */
    private function get_translations($lang) {
        if ($this->translation_cache !== null && isset($this->translation_cache[$lang])) {
            return $this->translation_cache[$lang];
        }

        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT s.name, st.value
             FROM {$wpdb->prefix}icl_strings s
             JOIN {$wpdb->prefix}icl_string_translations st
                ON s.id = st.string_id AND st.language = %s AND st.status = 10
             WHERE s.context = %s AND st.value IS NOT NULL AND st.value != ''",
            $lang,
            self::CONTEXT
        ));

        $map = array();
        foreach ($rows as $row) {
            $map[$row->name] = $row->value;
        }

        if ($this->translation_cache === null) {
            $this->translation_cache = array();
        }
        $this->translation_cache[$lang] = $map;

        return $map;
    }

    /**
     * Filter JustTables config meta to return translated values.
     *
     * @param mixed  $value     Null to use default, or filtered value.
     * @param int    $object_id Post ID.
     * @param string $meta_key  Meta key being read.
     * @param bool   $single    Whether to return a single value.
     * @return mixed
     */
    public function filter_table_options($value, $object_id, $meta_key, $single) {
        if ($meta_key !== self::META_KEY) {
            return $value;
        }

        // Only translate on the frontend (allow AJAX through)
        if (is_admin() && !(defined('DOING_AJAX') && DOING_AJAX)) {
            return $value;
        }

        // Get current language
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
        $current_lang = apply_filters('wpml_current_language', null);
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
        $default_lang = apply_filters('wpml_default_language', null);

        // Don't translate if we're on the default language or no WPML
        if (!$current_lang || !$default_lang || $current_lang === $default_lang) {
            return $value;
        }

        // Prevent infinite recursion
        static $filtering = false;
        if ($filtering) {
            return $value;
        }
        $filtering = true;

        $opts = get_post_meta($object_id, self::META_KEY, true);
        $filtering = false;

        if (empty($opts) || !is_array($opts)) {
            return $value;
        }

        // Load all translations for this language in one query
        $translations = $this->get_translations($current_lang);
        if (empty($translations)) {
            return $value;
        }

        $prefix = 'table-' . $object_id;

        // Translate column headings
        if (isset($opts['columns']) && is_array($opts['columns'])) {
            foreach ($opts['columns'] as $col_id => &$col) {
                $name = $prefix . '-col-' . $col_id;
                if (!empty($col['heading']) && isset($translations[$name])) {
                    $col['heading'] = $translations[$name];
                }
            }
            unset($col);
        }

        // Translate text settings
        foreach (self::$text_keys as $key) {
            $name = $prefix . '-' . $key;
            if (isset($opts[$key]) && $opts[$key] !== '' && isset($translations[$name])) {
                $opts[$key] = $translations[$name];
            }
        }

        // Return in the format get_post_metadata expects
        if ($single) {
            return array($opts);
        }
        return array(array($opts));
    }
// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB
}
