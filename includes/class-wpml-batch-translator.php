<?php
/**
 * WPML Batch Translator
 *
 * Handles batch translation of WPML content via WP-Cron and AJAX.
 * Provides a queue-based approach: posts are queued, then translated
 * in small batches by cron or on-demand via AJAX.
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

class Transleti_WPML_Batch_Translator {
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound


    /** WP option key for the translation queue */
    const QUEUE_OPTION = 'transleti_wpml_queue';

    /** WP-Cron hook name */
    const CRON_HOOK = 'transleti_wpml_batch_translate';

    /** Posts per cron run */
    const BATCH_SIZE = 10;

    /** WPML strings per cron run (across all languages) */
    const STRING_BATCH_SIZE = 120;

    /** Posts to scan for page builder strings per cron run */
    const PB_SCAN_BATCH_SIZE = 40;

    /** Slugs to translate per cron run */
    const SLUG_BATCH_SIZE = 40;

    /** Post titles to translate per cron run */
    const TITLE_BATCH_SIZE = 40;

    /** WP option key for tracking scanned post IDs */
    const PB_SCANNED_OPTION = 'transleti_wpml_pb_scanned';

    /** Seconds before retrying a failed item */
    const RETRY_DELAY = 300; // 5 minutes

    /** Maximum retry attempts per item */
    const MAX_RETRIES = 3;

    /** @var Transleti_WPML_Translator|null */
    private $translator = null;

    /** @var float Cron run start time for time budget tracking */
    private $cron_start_time = 0;

    /** @var int Max seconds per cron run */
    private $cron_time_limit = 50;

    /** Fallback post types when WPML config is unavailable */
    const DEFAULT_TRANSLATE_TYPES = array('page', 'post', 'product');

    /** Re-translations per cron run */
    const RETRANSLATE_BATCH_SIZE = 8;

    public function __construct() {
        // Register cron hook - auto-detects and translates
        add_action(self::CRON_HOOK, array($this, 'auto_translate'));

        // Detect changes in source-language posts
        add_action('save_post', array($this, 'detect_source_post_change'), 20, 2);

        // AJAX handlers
        add_action('wp_ajax_transleti_wpml_start_batch', array($this, 'ajax_start_batch'));
        add_action('wp_ajax_transleti_wpml_batch_status', array($this, 'ajax_batch_status'));
        add_action('wp_ajax_transleti_wpml_stop_batch', array($this, 'ajax_stop_batch'));

        // Meta box: "Lock translation" on translated posts
        add_action('add_meta_boxes', array($this, 'register_lock_meta_box'));
        add_action('save_post', array($this, 'save_lock_meta_box'), 10, 2);

        // Always keep cron scheduled when WPML mode is active
        add_action('init', array($this, 'ensure_cron_scheduled'));
        add_action('wp_loaded', array($this, 'ensure_cron_scheduled'));

        // Register custom cron interval
        add_filter('cron_schedules', array($this, 'add_cron_interval'));
    }

    /**
     * Get the post types configured for translation in WPML.
     *
     * Reads WPML's custom_posts_sync_option where value > 0 means translatable.
     * Falls back to DEFAULT_TRANSLATE_TYPES if WPML config is unavailable.
     *
     * @return array
     */
    private function get_translatable_post_types() {
        $settings = get_option('icl_sitepress_settings', array());
        $sync     = isset($settings['custom_posts_sync_option']) ? $settings['custom_posts_sync_option'] : array();

        if (empty($sync)) {
            return self::DEFAULT_TRANSLATE_TYPES;
        }

        $types = array();

        // Always include built-in post and page
        $types[] = 'post';
        $types[] = 'page';

        foreach ($sync as $post_type => $mode) {
            // mode 1 = translate, mode 2 = translate with fallback
            if ((int) $mode > 0 && !in_array($post_type, $types, true)) {
                $types[] = $post_type;
            }
        }

        return apply_filters('transleti_wpml_auto_translate_types', $types);
    }

    /**
     * Get or create the WPML translator instance.
     */
    private function get_translator() {
        if (null === $this->translator) {
            if (!class_exists('Transleti_WPML_Translator')) {
                require_once __DIR__ . '/class-wpml-translator.php';
            }
            $this->translator = new Transleti_WPML_Translator();
        }
        return $this->translator;
    }

    // ------------------------------------------------------------------
    // Automatic translation (called by cron every minute)
    // ------------------------------------------------------------------

    /**
     * Main cron entry point: detect untranslated content, enqueue, and process.
     * This runs automatically every minute via the external cron service,
     * so no manual intervention is needed.
     */
    public function auto_translate() {
        // Prevent overlapping runs — lock stores timestamp for stale detection
        $lock = get_transient('transleti_wpml_running');
        if ($lock) {
            // Detect stale lock: if older than 10 minutes, the previous process died
            if (is_numeric($lock) && $lock > 1 && (time() - (int) $lock) > 600) {
                transleti_log('[Transleti-WPML] Stale lock detected (' . (time() - (int) $lock) . 's old), clearing');
                delete_transient('transleti_wpml_running');
            } else {
                return;
            }
        }
        $lock_time = time();
        set_transient('transleti_wpml_running', $lock_time, 900);

        // Track execution time to prevent PHP timeout
        $start_time = microtime(true);
        $time_limit = 120; // seconds — PHP has no execution limit; 120s balances throughput vs responsiveness
        $this->cron_start_time = $start_time;
        $this->cron_time_limit = $time_limit;

        // Safety net: register shutdown function to clean lock on fatal errors
        register_shutdown_function(function () use ($lock_time) {
            $current = get_transient('transleti_wpml_running');
            if ($current == $lock_time) {
                delete_transient('transleti_wpml_running');
            }
        });

        // Note: WPML shutdown hooks are left intact — they handle media,
        // link translation, string registration, etc. The translator uses
        // register_shutdown_function() to re-save correct translated content
        // AFTER all WPML hooks complete.

        // Validate API key before running any translations
        $translator = $this->get_translator();
        $api_status = $translator->get_api()->check_api_status();
        if (!$api_status['valid']) {
            transleti_log('[Transleti-WPML] Batch blocked - API: ' . $api_status['message']);
            update_option('transleti_api_last_error', $api_status, false);
            delete_transient('transleti_wpml_running');
            return;
        }
        delete_option('transleti_api_last_error');

        // Safety: remove any WP Endpoints translations created by WCML or WPML auto-translate.
        // These endpoint slugs (lost-password, order-pay, etc.) must remain as URL-safe slugs
        // and should never be translated, as that breaks WooCommerce URL routing.
        $this->cleanup_endpoint_translations();

        // Fix Portuguese language code: WooCommerce/WPML String Translation create
        // translations under "pt" but WPML uses "pt-pt" for Portuguese (Portugal).
        $this->fix_pt_language_code();

        // Housekeeping: retry failed items after cooldown, remove completed items
        $this->cleanup_queue();

        // Priority: translate SEO-critical strings (blogname, tagline) immediately
        // These cannot wait for Phase 3 — an untranslated site title damages SEO indexing.
        $this->translate_critical_strings();

        // Auto-enqueue untranslated posts for all WPML-configured types
        $types = $this->get_translatable_post_types();
        foreach ($types as $post_type) {
            $this->enqueue_all_untranslated($post_type);
        }

        // Process the post queue
        $result = $this->process_queue();

        // Log progress
        if ($result['translated'] > 0 || $result['failed'] > 0) {
            transleti_log(sprintf(
                '[Transleti-WPML] Auto-translate posts: %d translated, %d failed, %d remaining',
                $result['translated'],
                $result['failed'],
                $result['remaining']
            ));
        }

        // After post queue is processed, handle page builder strings
        if ($result['remaining'] === 0) {
            // Phase 2: Trigger WPML's string registration for unscanned posts
            if ((microtime(true) - $start_time) < $time_limit) {
                $scanned = $this->register_page_builder_strings();
                if ($scanned > 0) {
                    transleti_log(sprintf(
                        '[Transleti-WPML] Registered PB strings for %d posts',
                        $scanned
                    ));
                }
            }

            // Phase 3: Translate registered but untranslated strings
            if ((microtime(true) - $start_time) < $time_limit) {
                $strings_result = $this->process_string_translations();
                if ($strings_result > 0) {
                    transleti_log(sprintf(
                        '[Transleti-WPML] Auto-translate strings: %d translated',
                        $strings_result
                    ));
                    // Flush WPML MO file queue so translations are available immediately
                    do_action('wpml_st_translation_files_process_queue');
                }
            }

            // Phase 4: Translate post slugs
            if ((microtime(true) - $start_time) < $time_limit) {
                $slugs_result = $this->process_slug_translations();
                if ($slugs_result > 0) {
                    transleti_log(sprintf(
                        '[Transleti-WPML] Auto-translate slugs: %d translated',
                        $slugs_result
                    ));
                }
            }

            // Phase 5: Translate navigation menus
            if ((microtime(true) - $start_time) < $time_limit) {
                $menus_result = $this->process_menu_translations();
                if ($menus_result > 0) {
                    transleti_log(sprintf(
                        '[Transleti-WPML] Auto-translate menus: %d translated',
                        $menus_result
                    ));
                }
            }

            // Phase 6: Translate post titles (fixes posts duplicated without title translation)
            if ((microtime(true) - $start_time) < $time_limit) {
                $titles_result = $this->process_title_translations();
                if ($titles_result > 0) {
                    transleti_log(sprintf(
                        '[Transleti-WPML] Auto-translate titles: %d translated',
                        $titles_result
                    ));
                }
            }

            // Phase 7: Re-translate modified posts
            if ((microtime(true) - $start_time) < $time_limit) {
                $retranslate_result = $this->process_retranslations();
                if ($retranslate_result > 0) {
                    transleti_log(sprintf(
                        '[Transleti-WPML] Re-translated modified posts: %d updated',
                        $retranslate_result
                    ));
                }
            }

            // Phase 8: Fix internal links in translated posts
            if ((microtime(true) - $start_time) < $time_limit) {
                $links_result = $this->process_link_translations();
                if ($links_result > 0) {
                    transleti_log(sprintf(
                        '[Transleti-WPML] Fixed internal links: %d posts updated',
                        $links_result
                    ));
                }
            }

            // Phase 9: Translate taxonomy terms (categories, tags, slugs)
            if ((microtime(true) - $start_time) < $time_limit) {
                $tax_result = $this->process_taxonomy_translations();
                if ($tax_result > 0) {
                    transleti_log(sprintf(
                        '[Transleti-WPML] Auto-translate taxonomies: %d translated',
                        $tax_result
                    ));
                }
            }

            // Log if time budget was exceeded
            $elapsed = round(microtime(true) - $start_time, 1);
            if ($elapsed >= $time_limit) {
                transleti_log(sprintf(
                    '[Transleti-WPML] Time budget reached (%.1fs), deferring remaining phases to next cron',
                    $elapsed
                ));
            }

        } else if ($result['remaining'] > 0) {
            transleti_log(sprintf(
                '[Transleti-WPML] Phase 1 pending: %d remaining (phases 2-9 skipped)',
                $result['remaining']
            ));
        }

        // Ensure WPML MO files exist for all domains with translations.
        // MO files can be missing after language re-activation, fresh installs,
        // or if the shutdown hook failed to process them in a previous cron run.
        $this->ensure_wpml_mo_files();

        delete_transient('transleti_wpml_running');

        // Defensive re-schedule: guarantee next run even if WP cron array
        // was corrupted by a race condition or DB lock during this run.
        $this->ensure_cron_scheduled();
    }

    /**
     * Housekeeping: retry failed items after cooldown, remove completed items.
     */
    private function cleanup_queue() {
        $queue   = $this->get_queue();
        $changed = false;
        $now     = time();

        foreach ($queue['items'] as $key => $item) {
            // Remove completed items immediately - they are no longer needed
            if ($item['status'] === 'done') {
                unset($queue['items'][$key]);
                $changed = true;
                continue;
            }

            // Retry failed items after cooldown (up to MAX_RETRIES)
            if ($item['status'] === 'failed') {
                $retries   = isset($item['retries']) ? (int) $item['retries'] : 0;
                $failed_at = isset($item['failed_at']) ? (int) $item['failed_at'] : 0;

                if ($retries >= self::MAX_RETRIES) {
                    // Max retries reached - remove from queue so it can be re-discovered
                    unset($queue['items'][$key]);
                    $changed = true;
                } elseif ($failed_at > 0 && ($now - $failed_at) >= self::RETRY_DELAY) {
                    // Cooldown passed - reset to pending for retry
                    $queue['items'][$key]['status']  = 'pending';
                    $queue['items'][$key]['error']   = '';
                    $queue['items'][$key]['retries'] = $retries + 1;
                    $changed = true;
                }
            }

            // Reset stale "processing" items (stuck for more than 5 minutes)
            if ($item['status'] === 'processing') {
                $started = isset($item['processing_started']) ? (int) $item['processing_started'] : 0;
                if ($started > 0 && ($now - $started) < 300) {
                    continue; // Still within 5-minute window, let it finish
                }
                $retries = isset($item['retries']) ? (int) $item['retries'] : 0;
                if ($retries + 1 >= self::MAX_RETRIES) {
                    unset($queue['items'][$key]);
                } else {
                    $queue['items'][$key]['status']  = 'pending';
                    $queue['items'][$key]['retries'] = $retries + 1;
                }
                $changed = true;
            }
        }

        if ($changed) {
            $queue['total'] = count($queue['items']);
            $this->save_queue($queue);
        }
    }

    /**
     * Remove any translated WP Endpoints strings from the WPML string translations table.
     *
     * WooCommerce Multilingual (WCML) registers WooCommerce endpoint slugs (lost-password,
     * order-pay, etc.) as WPML strings in the 'WP Endpoints' context. If these get translated
     * (by WPML auto-translate, WCML, or any other mechanism), the translated slugs contain
     * spaces/accents that break WooCommerce URL routing.
     *
     * This runs at the start of each cron cycle to catch and clean up any rogue translations.
     */
    private function cleanup_endpoint_translations() {
        global $wpdb;

        $deleted = $wpdb->query("
            DELETE st FROM {$wpdb->prefix}icl_string_translations st
            INNER JOIN {$wpdb->prefix}icl_strings s ON st.string_id = s.id
            WHERE s.context = 'WP Endpoints'
            AND st.value != s.value
        ");

        if ($deleted > 0) {
            transleti_log(sprintf(
                '[Transleti-WPML] Cleaned up %d corrupted WP Endpoint translations',
                $deleted
            ));

            // Clear WPML MO cache so the cleanup takes effect immediately
            $mo_dir = WP_CONTENT_DIR . '/languages/wpml/';
            if (is_dir($mo_dir)) {
                $files = glob($mo_dir . '*.mo');
                if ($files) {
                    foreach ($files as $f) {
                        wp_delete_file($f);
                    }
                }
            }
        }
    }

    /**
     * Fix Portuguese language code mismatch.
     *
     * WooCommerce and WPML String Translation create string translations under
     * language code "pt", but WPML's active language for Portuguese (Portugal) is
     * "pt-pt". This mismatch makes those translations invisible to our Phase 3
     * queries. Migrate any "pt" translations to "pt-pt" when no duplicate exists.
     */
    private function fix_pt_language_code() {
        global $wpdb;

        // Only run if pt-pt is an active WPML language
        $active = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}icl_languages WHERE code = 'pt-pt' AND active = 1");
        if (!$active) {
            return;
        }

        // Migrate pt -> pt-pt, skipping any that already have a pt-pt translation
        $migrated = $wpdb->query("
            UPDATE {$wpdb->prefix}icl_string_translations st1
            SET st1.language = 'pt-pt'
            WHERE st1.language = 'pt'
            AND NOT EXISTS (
                SELECT 1 FROM (
                    SELECT string_id FROM {$wpdb->prefix}icl_string_translations WHERE language = 'pt-pt'
                ) st2 WHERE st2.string_id = st1.string_id
            )
        ");

        if ($migrated > 0) {
            transleti_log(sprintf(
                '[Transleti-WPML] Fixed PT language code: migrated %d translations from "pt" to "pt-pt"',
                $migrated
            ));
        }
    }

    /**
     * Ensure cron is always scheduled when in WPML mode.
     * The external cron service pings wp-cron.php every minute,
     * which triggers this scheduled event.
     *
     * Multiple safeguards:
     * - Runs on 'init' (every page load / wp-cron ping)
     * - Also runs on 'wp_loaded' as fallback
     * - auto_translate() itself re-schedules at the end of each run
     */
    public function ensure_cron_scheduled() {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time(), 'every_minute', self::CRON_HOOK);
        }
    }

    /**
     * Verify that WPML MO files exist for every domain/locale that has
     * completed translations in the database.  Regenerate any that are missing.
     *
     * This handles edge cases where MO files disappear: language deleted and
     * re-added, fresh installs, shutdown hook failures, etc.
     */
    /**
     * Translate SEO-critical WPML strings (blogname, tagline) for any language
     * that is missing them. Runs before Phase 1 so these are never delayed.
     */
    private function translate_critical_strings() {
        global $wpdb;

        $critical_names = array('Blog Title', 'Tagline');
        $context = 'WP';

        // Get critical string IDs and their original values
        $placeholders = implode(',', array_fill(0, count($critical_names), '%s'));
        $query = $wpdb->prepare(
            "SELECT id, name, value FROM {$wpdb->prefix}icl_strings WHERE context = %s AND name IN ($placeholders)",
            array_merge(array($context), $critical_names)
        );
        $critical = $wpdb->get_results($query);

        if (empty($critical)) {
            return;
        }

        // Get all active secondary languages
        $default_lang = apply_filters('wpml_default_language', 'en');
        $active_langs = apply_filters('wpml_active_languages', array(), array('skip_missing' => 0));
        $target_langs = array();
        foreach ($active_langs as $lang) {
            if ($lang['code'] !== $default_lang) {
                $target_langs[] = $lang['code'];
            }
        }

        if (empty($target_langs)) {
            return;
        }

        $translator = $this->get_translator();
        $api = $translator->get_api();
        $translated_count = 0;

        foreach ($critical as $string) {
            foreach ($target_langs as $lang) {
                // Check if translation exists and is complete
                $existing = $wpdb->get_var($wpdb->prepare(
                    "SELECT value FROM {$wpdb->prefix}icl_string_translations
                     WHERE string_id = %d AND language = %s AND status = 10",
                    $string->id, $lang
                ));

                if (!empty($existing)) {
                    continue; // Already translated
                }

                // Translate via LibreTranslate
                $source_code = substr($default_lang, 0, 2);
                $target_code = substr($lang, 0, 2);
                if ($target_code === $source_code) {
                    continue;
                }

                $result = $api->translate($string->value, $source_code, $target_code);
                if ($result === false || empty(trim($result))) {
                    continue;
                }

                $result = wp_specialchars_decode($result, ENT_QUOTES);

                // Insert or update
                $row_exists = $wpdb->get_var($wpdb->prepare(
                    "SELECT id FROM {$wpdb->prefix}icl_string_translations WHERE string_id = %d AND language = %s",
                    $string->id, $lang
                ));

                if ($row_exists) {
                    $wpdb->update(
                        $wpdb->prefix . 'icl_string_translations',
                        array('value' => $result, 'status' => 10),
                        array('id' => $row_exists),
                        array('%s', '%d'),
                        array('%d')
                    );
                } else {
                    $wpdb->insert(
                        $wpdb->prefix . 'icl_string_translations',
                        array('string_id' => $string->id, 'language' => $lang, 'status' => 10, 'value' => $result),
                        array('%d', '%s', '%d', '%s')
                    );
                }

                $translated_count++;
            }
        }

        if ($translated_count > 0) {
            // Generate MO files immediately for the WP domain
            $locale_map = array();
            $langs = $wpdb->get_results("SELECT code, default_locale FROM {$wpdb->prefix}icl_languages WHERE default_locale != ''");
            foreach ($langs as $l) {
                $locale_map[$l->code] = $l->default_locale;
            }

            $mo_dir = WP_CONTENT_DIR . '/languages/wpml/';
            foreach ($target_langs as $lang) {
                $locale = isset($locale_map[$lang]) ? $locale_map[$lang] : '';
                if (!$locale) continue;
                $filepath = $mo_dir . $context . '-' . $locale . '.mo';
                $this->generate_mo_file($context, $lang, $locale, $filepath);
            }

            transleti_log(sprintf(
                '[Transleti-WPML] Translated %d critical SEO strings (blogname/tagline)',
                $translated_count
            ));
        }
    }

    private function ensure_wpml_mo_files() {
        global $wpdb;

        // Get every domain + language pair that has at least one completed translation
        $pairs = $wpdb->get_results(
            "SELECT DISTINCT s.context AS domain, st.language
             FROM {$wpdb->prefix}icl_string_translations st
             JOIN {$wpdb->prefix}icl_strings s ON st.string_id = s.id
             WHERE st.status = 10"
        );

        if (empty($pairs)) {
            return;
        }

        $mo_dir = WP_CONTENT_DIR . '/languages/wpml/';
        $use_wpml_manager = class_exists('WPML\ST\MO\File\Manager') && class_exists('WPML_Language_Records');
        $manager = null;
        $lang_rec = null;

        if ($use_wpml_manager) {
            try {
                $manager  = \WPML\Container\make(\WPML\ST\MO\File\Manager::class);
                $lang_rec = \WPML\Container\make(\WPML_Language_Records::class);
            } catch (\Exception $e) {
                $use_wpml_manager = false;
            }
        }

        // Build locale map from WPML languages table
        $locale_map = array();
        $langs = $wpdb->get_results("SELECT code, default_locale FROM {$wpdb->prefix}icl_languages WHERE default_locale != ''");
        foreach ($langs as $l) {
            $locale_map[$l->code] = $l->default_locale;
        }

        $regenerated = 0;

        foreach ($pairs as $pair) {
            $locale = '';
            if ($use_wpml_manager && $lang_rec) {
                $locale = $lang_rec->get_locale($pair->language);
            }
            if (!$locale && isset($locale_map[$pair->language])) {
                $locale = $locale_map[$pair->language];
            }
            if (!$locale) {
                continue;
            }

            $filepath = $mo_dir . $pair->domain . '-' . $locale . '.mo';

            // Try WPML manager first if the file is missing
            if ($use_wpml_manager && $manager && !file_exists($filepath)) {
                try {
                    $manager->add($pair->domain, $locale);
                } catch (\Exception $e) {
                    // Fall through to direct generation
                }
            }

            // If still missing, generate directly using WP MO class
            if (!file_exists($filepath)) {
                $generated = $this->generate_mo_file($pair->domain, $pair->language, $locale, $filepath);
                if ($generated) {
                    $regenerated++;
                }
            }
        }

        if ($regenerated > 0) {
            transleti_log(sprintf(
                '[Transleti-WPML] Regenerated %d missing WPML MO files',
                $regenerated
            ));
        }
    }

    /**
     * Generate a MO file directly using WordPress MO class.
     * Fallback when WPML's Manager::add() is unavailable or fails.
     */
    private function generate_mo_file($domain, $language, $locale, $filepath) {
        global $wpdb;

        $strings = $wpdb->get_results($wpdb->prepare(
            "SELECT s.value AS original, st.value AS translation
             FROM {$wpdb->prefix}icl_string_translations st
             JOIN {$wpdb->prefix}icl_strings s ON s.id = st.string_id
             WHERE s.context = %s AND st.language = %s AND st.status = 10
             AND st.value IS NOT NULL AND st.value != ''",
            $domain, $language
        ));

        if (empty($strings)) {
            return false;
        }

        if (!class_exists('MO')) {
            require_once ABSPATH . WPINC . '/pomo/mo.php';
        }

        $mo = new \MO();
        foreach ($strings as $s) {
            $entry = new \Translation_Entry(array(
                'singular'     => $s->original,
                'translations' => array($s->translation),
            ));
            $mo->add_entry($entry);
        }

        // Ensure directory exists
        $dir = dirname($filepath);
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }

        $result = $mo->export_to_file($filepath);
        if ($result) {
            transleti_log(sprintf(
                '[Transleti-WPML] Generated MO file: %s-%s.mo (%d strings)',
                $domain, $locale, count($strings)
            ));
        }
        return $result;
    }

    /**
     * Register the 'every_minute' cron interval if not already available.
     */
    public function add_cron_interval($schedules) {
        if (!isset($schedules['every_minute'])) {
            $schedules['every_minute'] = array(
                'interval' => 60,
                'display'  => __('Every minute', 'transleti-translator'),
            );
        }
        return $schedules;
    }

    // ------------------------------------------------------------------
    // Queue management
    // ------------------------------------------------------------------

    /**
     * Add posts to the translation queue.
     *
     * @param array  $post_ids       Array of post IDs
     * @param array  $target_locales Array of target WP locales
     * @return int   Number of items added
     */
    public function enqueue($post_ids, $target_locales) {
        $queue = $this->get_queue();
        $added = 0;

        foreach ($post_ids as $pid) {
            foreach ($target_locales as $locale) {
                $key = $pid . ':' . $locale;
                if (!isset($queue['items'][$key])) {
                    $queue['items'][$key] = array(
                        'post_id' => (int) $pid,
                        'locale'  => $locale,
                        'status'  => 'pending',
                        'added'   => time(),
                    );
                    $added++;
                }
            }
        }

        if ($added > 0) {
            $queue['total'] = count($queue['items']);
            $this->save_queue($queue);
            $this->schedule_cron();
        }

        return $added;
    }

    /**
     * Enqueue all untranslated posts of a given type.
     *
     * @param string $post_type
     * @return int Number of items added
     */
    public function enqueue_all_untranslated($post_type = 'post') {
        $translator = $this->get_translator();
        if (!class_exists('Transleti_Multilingual_Detector')) {
            require_once __DIR__ . '/class-multilingual-detector.php';
        }
        $detector = Transleti_Multilingual_Detector::get_instance();
        $targets  = $detector->get_target_languages();

        $all_ids = array();
        foreach ($targets as $locale) {
            // Posts without any translation entry
            $ids = $translator->get_untranslated_posts($locale, $post_type, PHP_INT_MAX);
            foreach ($ids as $pid) {
                $all_ids[$pid] = true;
            }

            // Posts duplicated by WPML but never translated by Transleti
            $dup_ids = $translator->get_duplicated_untranslated_posts($locale, $post_type, self::BATCH_SIZE);
            foreach ($dup_ids as $pid) {
                $all_ids[$pid] = true;
            }
        }

        if (empty($all_ids)) {
            return 0;
        }

        return $this->enqueue(array_keys($all_ids), $targets);
    }

    /**
     * Get the current queue data.
     *
     * @return array
     */
    public function get_queue() {
        $default = array(
            'items'     => array(),
            'total'     => 0,
            'completed' => 0,
            'failed'    => 0,
            'running'   => false,
            'started'   => 0,
        );

        $queue = get_option(self::QUEUE_OPTION, $default);
        return wp_parse_args($queue, $default);
    }

    /**
     * Save queue data.
     */
    private function save_queue($queue) {
        update_option(self::QUEUE_OPTION, $queue, false);
    }

    /**
     * Clear the queue entirely.
     */
    public function clear_queue() {
        delete_option(self::QUEUE_OPTION);
    }

    // ------------------------------------------------------------------
    // Processing
    // ------------------------------------------------------------------

    /**
     * Process the next batch from the queue.
     *
     * Called by WP-Cron or directly.
     *
     * @return array ['translated' => int, 'failed' => int, 'remaining' => int]
     */
    public function process_queue() {
        $queue = $this->get_queue();

        if (empty($queue['items'])) {
            return array('translated' => 0, 'failed' => 0, 'remaining' => 0);
        }

        $queue['running'] = true;
        if (empty($queue['started'])) {
            $queue['started'] = time();
        }
        $this->save_queue($queue);

        $translator = $this->get_translator();
        $processed  = 0;
        $translated = 0;
        $failed     = 0;
        $failed_pairs = array(); // [post_id, locale] pairs to charge only if engine proved alive this run
        $queue_start = microtime(true);

        foreach ($queue['items'] as $key => &$item) {
            if ($item['status'] !== 'pending') {
                continue;
            }

            if ($processed >= self::BATCH_SIZE) {
                break;
            }

            // Time budget: stop if approaching limit
            if ($processed > 0 && (microtime(true) - $queue_start) > 110) {
                break;
            }

            $item['status'] = 'processing';
            $item['processing_started'] = time();
            $this->save_queue($queue);

            try {
                $result = $translator->translate_post($item['post_id'], $item['locale']);
            } catch (\Exception $e) {
                $result = false;
                transleti_log('Transleti: translate_post() exception for post ' . $item['post_id'] . ' (' . $item['locale'] . '): ' . $e->getMessage());
            } catch (\Error $e) {
                $result = false;
                transleti_log('Transleti: translate_post() fatal error for post ' . $item['post_id'] . ' (' . $item['locale'] . '): ' . $e->getMessage());
            }

            if ($result !== false) {
                $item['status']       = 'done';
                $item['translated_id'] = $result;
                $item['completed_at'] = time();
                $translated++;
                $queue['completed']++;
                // Success — reset the persistent give-up counter for this pair.
                $translator->clear_post_failure($item['post_id'], $item['locale']);
            } else {
                $retries = isset($item['retries']) ? (int) $item['retries'] : 0;
                $item['status']    = 'failed';
                $item['error']     = 'Translation failed';
                $item['failed_at'] = time();
                $item['retries']   = $retries;
                $failed++;
                $queue['failed']++;
                // Defer the persistent give-up count until after the run — we only
                // apply it if the engine proved alive this run (see below), so a
                // LibreTranslate outage (every post fails) can never permanently
                // drop posts from discovery.
                $failed_pairs[] = array($item['post_id'], $item['locale']);
            }

            $processed++;
        }
        unset($item);

        // Persistently record failures ONLY when at least one post translated this
        // run ($translated > 0 = engine is alive now). A post that keeps failing
        // while others succeed is dropped from discovery after MAX_POST_ATTEMPTS
        // instead of being re-queued forever by enqueue_all_untranslated(); an
        // engine outage records nothing, so nothing is frozen.
        if ($translated > 0 && !empty($failed_pairs)) {
            foreach ($failed_pairs as $fp) {
                $translator->record_post_failure($fp[0], $fp[1]);
            }
        }

        // Count remaining pending items
        $remaining = 0;
        foreach ($queue['items'] as $item) {
            if ($item['status'] === 'pending') {
                $remaining++;
            }
        }

        if ($remaining === 0) {
            $queue['running'] = false;
        }

        $queue['total'] = count($queue['items']);
        $this->save_queue($queue);

        return array(
            'translated' => $translated,
            'failed'     => $failed,
            'remaining'  => $remaining,
        );
    }

    // ------------------------------------------------------------------
    // Page builder string registration
    // ------------------------------------------------------------------

    /**
     * Trigger WPML's page builder string registration for posts that haven't
     * been scanned yet. Works with any page builder WPML supports (Elementor,
     * WPBakery, Divi, Gutenberg, etc.) — WPML internally checks which posts
     * have page builder content and registers translatable strings.
     *
     * Processes PB_SCAN_BATCH_SIZE posts per cron run.
     *
     * @return int Number of posts scanned
     */
    private function register_page_builder_strings() {
        global $wpdb;

        // Get already-scanned post IDs
        $scanned = get_option(self::PB_SCANNED_OPTION, array());
        if (!is_array($scanned)) {
            $scanned = array();
        }

        // Get source language
        if (!class_exists('Transleti_Multilingual_Detector')) {
            require_once __DIR__ . '/class-multilingual-detector.php';
        }
        $detector    = Transleti_Multilingual_Detector::get_instance();
        $source_lang = $detector->locale_to_wpml_code($detector->get_default_language());

        // Find original-language published posts that haven't been scanned
        $types       = $this->get_translatable_post_types();
        $type_in     = "'" . implode("','", array_map('esc_sql', $types)) . "'";
        $scanned_in  = !empty($scanned) ? implode(',', array_map('intval', $scanned)) : '0';

        $post_ids = $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->prefix}icl_translations t
                ON t.element_id = p.ID
                AND t.element_type = CONCAT('post_', p.post_type)
                AND t.language_code = %s
             WHERE p.post_type IN ({$type_in})
               AND p.post_status = 'publish'
               AND p.ID NOT IN ({$scanned_in})
             ORDER BY p.ID ASC
             LIMIT %d",
            $source_lang,
            self::PB_SCAN_BATCH_SIZE
        ));

        if (empty($post_ids)) {
            return 0;
        }

        $count = 0;
        foreach ($post_ids as $post_id) {
            $post = get_post((int) $post_id);
            if (!$post) {
                $scanned[] = (int) $post_id;
                continue;
            }

            // Fire WPML's page builder string registration action.
            // WPML internally checks if the post has PB content and registers
            // translatable strings. For non-PB posts this is a no-op.
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
            do_action('wpml_pb_register_all_strings_for_translation', $post);

            $scanned[] = (int) $post_id;
            $count++;
        }

        update_option(self::PB_SCANNED_OPTION, $scanned, false);
        return $count;
    }

    // ------------------------------------------------------------------
    // WPML String translations
    // ------------------------------------------------------------------

    /**
     * Translate a batch of WPML registered strings (Elementor, Gutenberg, etc.).
     *
     * Called after the post queue is empty. Fetches untranslated strings
     * for each target language and translates them via LibreTranslate.
     *
     * @return int Total strings translated across all languages
     */
    private function process_string_translations() {
        $translator = $this->get_translator();

        if (!class_exists('Transleti_Multilingual_Detector')) {
            require_once __DIR__ . '/class-multilingual-detector.php';
        }
        $detector = Transleti_Multilingual_Detector::get_instance();
        $targets  = $detector->get_target_languages();

        $total_translated = 0;

        foreach ($targets as $locale) {
            // Check time budget before each language
            if ($this->cron_start_time > 0 && (microtime(true) - $this->cron_start_time) >= $this->cron_time_limit) {
                break;
            }

            // Priority pass: translate small custom-registered contexts first.
            // These are user-facing strings (mu-plugins, themes) that should
            // never be delayed by the large pool of admin/editor strings.
            $custom = $translator->get_untranslated_custom_strings($locale, self::STRING_BATCH_SIZE);
            if (!empty($custom)) {
                $count = $translator->translate_strings_batch($custom, $locale);
                $total_translated += $count;
            }

            // Check time budget after custom strings
            if ($this->cron_start_time > 0 && (microtime(true) - $this->cron_start_time) >= $this->cron_time_limit) {
                break;
            }

            // General pass: translate remaining strings (all contexts)
            $strings = $translator->get_untranslated_strings($locale, self::STRING_BATCH_SIZE);
            if (empty($strings)) {
                continue;
            }

            $count = $translator->translate_strings_batch($strings, $locale);
            $total_translated += $count;
        }

        return $total_translated;
    }

    // ------------------------------------------------------------------
    // Slug translations
    // ------------------------------------------------------------------

    /**
     * Translate slugs for posts that have untranslated slugs.
     *
     * Detects translated posts whose slug is identical to the original
     * or has a -N suffix (auto-generated by WP/WPML), translates the
     * slug via LibreTranslate, and updates the post.
     *
     * @return int Total slugs translated across all languages
     */
    private function process_slug_translations() {
        $translator = $this->get_translator();

        if (!class_exists('Transleti_Multilingual_Detector')) {
            require_once __DIR__ . '/class-multilingual-detector.php';
        }
        $detector = Transleti_Multilingual_Detector::get_instance();
        $targets  = $detector->get_target_languages();

        $total_translated = 0;

        foreach ($targets as $locale) {
            if ($this->cron_start_time > 0 && (microtime(true) - $this->cron_start_time) >= $this->cron_time_limit) {
                break;
            }

            $slugs = $translator->get_untranslated_slugs($locale, self::SLUG_BATCH_SIZE);
            if (empty($slugs)) {
                continue;
            }

            foreach ($slugs as $item) {
                $new_slug = $translator->translate_post_slug($item['original_id'], $locale);
                if ($new_slug !== false) {
                    $total_translated++;
                }
            }
        }

        return $total_translated;
    }

    // ------------------------------------------------------------------
    // Taxonomy term translations (categories, tags, etc.)
    // ------------------------------------------------------------------

    /**
     * Translate taxonomy terms (categories, tags, product_cat, etc.)
     * for all target languages.
     *
     * Creates translated terms with translated names and slugs,
     * and registers them in WPML's icl_translations table.
     *
     * @return int Total terms translated across all languages
     */
    private function process_taxonomy_translations() {
        $translator = $this->get_translator();

        if (!class_exists('Transleti_Multilingual_Detector')) {
            require_once __DIR__ . '/class-multilingual-detector.php';
        }
        $detector = Transleti_Multilingual_Detector::get_instance();
        $targets  = $detector->get_target_languages();

        $total_translated = 0;

        foreach ($targets as $locale) {
            if ($this->cron_start_time > 0 && (microtime(true) - $this->cron_start_time) >= $this->cron_time_limit) {
                break;
            }

            $terms = $translator->get_untranslated_taxonomy_terms($locale, self::SLUG_BATCH_SIZE);
            if (empty($terms)) {
                continue;
            }

            foreach ($terms as $item) {
                if ($this->cron_start_time > 0 && (microtime(true) - $this->cron_start_time) >= $this->cron_time_limit) {
                    break 2;
                }

                $new_term_id = $translator->translate_taxonomy_term(
                    $item['original_term_id'],
                    $item['taxonomy'],
                    $locale
                );
                if ($new_term_id !== false) {
                    $total_translated++;
                }
            }
        }

        return $total_translated;
    }

    // ------------------------------------------------------------------
    // Menu translations
    // ------------------------------------------------------------------

    /**
     * Translate navigation menus for all target languages.
     *
     * Creates translated copies of all WordPress nav menus with
     * translated labels and links to translated posts/pages.
     *
     * @return int Total menus translated across all languages
     */
    private function process_menu_translations() {
        if (!class_exists('Transleti_WPML_Menu_Translator')) {
            require_once __DIR__ . '/class-wpml-menu-translator.php';
        }
        if (!class_exists('Transleti_Multilingual_Detector')) {
            require_once __DIR__ . '/class-multilingual-detector.php';
        }

        $menu_translator = new Transleti_WPML_Menu_Translator();
        $detector = Transleti_Multilingual_Detector::get_instance();
        $targets  = $detector->get_target_languages();

        $total = 0;
        foreach ($targets as $locale) {
            if ($menu_translator->are_menus_translated($locale)) {
                continue;
            }
            $count = $menu_translator->translate_menus($locale);
            $total += $count;
        }

        return $total;
    }

    // ------------------------------------------------------------------
    // Post title translations
    // ------------------------------------------------------------------

    /**
     * Translate titles, excerpts, and SEO meta for translated posts.
     *
     * Phase 6 acts as a catch-all for SEO-critical fields:
     * - post_title (used by SEO plugins via %%post_title%% templates)
     * - post_excerpt (used as fallback meta description)
     * - SEO meta (custom titles and descriptions from SEOPress/Yoast/AIOSEO/RankMath)
     *
     * Fixes translated posts whose fields are still in the source language.
     * This commonly happens when WPML duplicates posts, when the batch API
     * call fails during translate_post(), or when posts were created before
     * the translator was active.
     *
     * @return int Total posts processed across all languages
     */
    private function process_title_translations() {
        $translator = $this->get_translator();

        if (!class_exists('Transleti_Multilingual_Detector')) {
            require_once __DIR__ . '/class-multilingual-detector.php';
        }
        $detector = Transleti_Multilingual_Detector::get_instance();
        $targets  = $detector->get_target_languages();

        $total_translated = 0;

        foreach ($targets as $locale) {
            if ($this->cron_start_time > 0 && (microtime(true) - $this->cron_start_time) >= $this->cron_time_limit) {
                break;
            }

            // Pass 1: posts with untranslated titles
            $titles = $translator->get_untranslated_titles($locale, self::TITLE_BATCH_SIZE);
            foreach ($titles as $item) {
                $result = $translator->translate_post_title($item['original_id'], $locale);
                if ($result !== false) {
                    $total_translated++;
                }
            }

            // Pass 2: posts with untranslated SEO meta (title already translated)
            $seo_posts = $translator->get_posts_with_untranslated_seo($locale, self::TITLE_BATCH_SIZE);
            foreach ($seo_posts as $item) {
                $result = $translator->translate_post_title($item['original_id'], $locale);
                if ($result !== false) {
                    $total_translated++;
                }
            }
        }

        return $total_translated;
    }

    // ------------------------------------------------------------------
    // Internal link fixing (Phase 8)
    // ------------------------------------------------------------------

    /** Links to fix per cron run */
    const LINK_FIX_BATCH_SIZE = 10;

    /**
     * Fix internal links in all translated posts.
     *
     * Runs AFTER all posts, slugs, and menus are translated so that
     * url_to_postid() and wpml_object_id can resolve all targets.
     * Replaces hardcoded English URLs with their translated equivalents.
     *
     * @return int Number of posts whose links were fixed
     */
    private function process_link_translations() {
        global $wpdb;

        if (!class_exists('Transleti_Multilingual_Detector')) {
            require_once __DIR__ . '/class-multilingual-detector.php';
        }
        $detector    = Transleti_Multilingual_Detector::get_instance();
        $source_lang = $detector->locale_to_wpml_code($detector->get_default_language());
        $targets     = $detector->get_target_languages();

        $translator = $this->get_translator();
        $total_fixed = 0;

        foreach ($targets as $locale) {
            if ($this->cron_start_time > 0 && (microtime(true) - $this->cron_start_time) >= $this->cron_time_limit) {
                break;
            }

            $lang_code = $detector->locale_to_wpml_code($locale);

            // Find translated posts not yet processed by link fixer
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT p_trans.ID, p_trans.post_content, t_trans.language_code
                 FROM {$wpdb->prefix}icl_translations t_orig
                 INNER JOIN {$wpdb->prefix}icl_translations t_trans
                    ON t_trans.trid = t_orig.trid AND t_trans.language_code = %s
                 INNER JOIN {$wpdb->posts} p_orig
                    ON p_orig.ID = t_orig.element_id AND p_orig.post_status = 'publish'
                 INNER JOIN {$wpdb->posts} p_trans
                    ON p_trans.ID = t_trans.element_id AND p_trans.post_status = 'publish'
                 LEFT JOIN {$wpdb->postmeta} pm
                    ON pm.post_id = p_trans.ID AND pm.meta_key = '_transleti_links_fixed'
                 WHERE t_orig.language_code = %s
                   AND t_orig.element_type LIKE %s
                   AND pm.meta_id IS NULL
                 ORDER BY p_trans.ID ASC
                 LIMIT %d",
                $lang_code,
                $source_lang,
                $wpdb->esc_like("post_") . "%",
                self::LINK_FIX_BATCH_SIZE
            ));

            if (empty($rows)) {
                continue;
            }

            foreach ($rows as $row) {
                $fixed_content = $translator->fix_translated_links(
                    $row->post_content,
                    $row->language_code
                );

                if ($fixed_content !== $row->post_content) {
                    // Unhook WPML save_post hooks to prevent SVG stripping
                    $translator->unhook_wpml_for_save();

                    kses_remove_filters();
                    wp_update_post(array(
                        'ID'           => $row->ID,
                        'post_content' => $fixed_content,
                    ));
                    kses_init_filters();

                    // Immediate DB write to bypass any remaining hooks
                    $wpdb->update(
                        $wpdb->posts,
                        array('post_content' => $fixed_content),
                        array('ID' => $row->ID),
                        array('%s'),
                        array('%d')
                    );
                    clean_post_cache($row->ID);

                    // Re-add WPML hooks
                    $translator->rehook_wpml_for_save();

                    // Queue shutdown re-save as final protection against WPML shutdown hooks
                    Transleti_WPML_Translator::queue_shutdown_resave_public($row->ID, $fixed_content);

                    $total_fixed++;
                }

                // Mark as processed (even if no changes, to avoid re-scanning)
                update_post_meta($row->ID, '_transleti_links_fixed', time());
            }
        }

        return $total_fixed;
    }

    // ------------------------------------------------------------------
    // Change detection & re-translation
    // ------------------------------------------------------------------

    /**
     * Detect when a source-language post is modified and flag its
     * translations for re-translation.
     *
     * Hooked to save_post at priority 20 (after WPML's own hooks).
     * Computes an MD5 of the translatable content and compares it with
     * the stored hash. If changed, sets needs_update = 1 on the WPML
     * translation status records.
     *
     * @param int      $post_id
     * @param \WP_Post $post
     */
    public function detect_source_post_change($post_id, $post) {
        // Skip revisions, autosaves, non-publish
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }
        if ($post->post_status !== 'publish') {
            return;
        }

        // Only process translatable post types
        $types = $this->get_translatable_post_types();
        if (!in_array($post->post_type, $types, true)) {
            return;
        }

        // Only process source-language posts
        if (!class_exists('Transleti_Multilingual_Detector')) {
            require_once __DIR__ . '/class-multilingual-detector.php';
        }
        $detector    = Transleti_Multilingual_Detector::get_instance();
        $source_lang = $detector->locale_to_wpml_code($detector->get_default_language());

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
        $post_lang = apply_filters('wpml_element_language_code', null, array(
            'element_id'   => $post_id,
            'element_type' => 'post_' . $post->post_type,
        ));
        if ($post_lang !== $source_lang) {
            return;
        }

        // Compute content hash
        $content_hash = md5($post->post_title . '|' . $post->post_content . '|' . $post->post_excerpt);
        $stored_hash  = get_post_meta($post_id, '_transleti_content_md5', true);

        if ($stored_hash === $content_hash) {
            return; // No change
        }

        // Store new hash
        update_post_meta($post_id, '_transleti_content_md5', $content_hash);

        // If no previous hash, this is the first save after plugin activation — don't flag
        if (empty($stored_hash)) {
            return;
        }

        // Flag all translations as needing update
        global $wpdb;
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
        $trid = apply_filters('wpml_element_trid', null, $post_id, 'post_' . $post->post_type);
        if (!$trid) {
            return;
        }

        // Get all translations for this trid (except source)
        $translations = $wpdb->get_results($wpdb->prepare(
            "SELECT translation_id, element_id FROM {$wpdb->prefix}icl_translations
             WHERE trid = %d AND language_code != %s AND source_language_code IS NOT NULL",
            $trid,
            $source_lang
        ));

        foreach ($translations as $tr) {
            $exists = $wpdb->get_var($wpdb->prepare(
                "SELECT rid FROM {$wpdb->prefix}icl_translation_status WHERE translation_id = %d",
                $tr->translation_id
            ));
            if ($exists) {
                $wpdb->update(
                    $wpdb->prefix . 'icl_translation_status',
                    array('needs_update' => 1),
                    array('translation_id' => $tr->translation_id)
                );
            } else {
                // Create status record if it doesn't exist
                $wpdb->insert(
                    $wpdb->prefix . 'icl_translation_status',
                    array(
                        'translation_id' => $tr->translation_id,
                        'status'         => 10,
                        'needs_update'   => 1,
                        'md5'            => $content_hash,
                    )
                );
            }

            // Reset Transleti meta so re-translation is clean (no manual edit detection).
            // This ensures translate_post() does a full fresh translation instead of
            // trying to preserve segments from the old (now outdated) translation.
            if ($tr->element_id) {
                delete_post_meta($tr->element_id, '_transleti_translated');
                delete_post_meta($tr->element_id, '_transleti_auto_segments');
                delete_post_meta($tr->element_id, '_transleti_title_checked');
                delete_post_meta($tr->element_id, '_transleti_seo_checked');
            }
        }

        // Prevent WPML hooks from running sync_with_duplicates() / make_duplicate()
        // which would overwrite existing translated content with English source.
        // Must block both save_post AND wp_after_insert_post (WPML uses both).
        // Transleti re-translates via Phase 7 on the next cron run.
        // Hooks are re-registered by WPML on the next request.
        $this->remove_wpml_post_save_hooks();

        transleti_log(sprintf(
            '[Transleti-WPML] Source post #%d modified, flagged %d translations for clean re-translation',
            $post_id,
            count($translations)
        ));
    }

    /**
     * Remove WPML hooks from specific hook names to prevent content overwrite.
     *
     * Detects WPML callbacks by class name (array callbacks with priority >= 100).
     *
     * @param array $hook_names  Hook names to clean (e.g. ['save_post', 'wp_after_insert_post'])
     */
    private function remove_wpml_hooks_from(array $hook_names) {
        global $wp_filter;
        foreach ($hook_names as $hook_name) {
            if (!isset($wp_filter[$hook_name])) {
                continue;
            }
            $to_remove = array();
            foreach ($wp_filter[$hook_name]->callbacks as $priority => $callbacks) {
                if ($priority < 100) {
                    continue;
                }
                foreach ($callbacks as $key => $cb) {
                    if (!is_array($cb['function']) || !isset($cb['function'][0])) {
                        continue;
                    }
                    $class = is_object($cb['function'][0]) ? get_class($cb['function'][0]) : $cb['function'][0];
                    if (stripos($class, 'WPML') !== false) {
                        $to_remove[] = array('hook' => $hook_name, 'cb' => $cb['function'], 'pri' => $priority);
                    }
                }
            }
            foreach ($to_remove as $item) {
                remove_action($item['hook'], $item['cb'], $item['pri']);
            }
        }
    }

    /**
     * Remove WPML's post-save hooks to prevent sync_with_duplicates()
     * from overwriting translated content with the English source.
     *
     * Only removes save_post and wp_after_insert_post hooks (priority >= 100).
     * Shutdown hooks are left intact — WPML needs them for media handling,
     * link translation, and string registration.
     *
     * Used in detect_source_post_change() when the user modifies the original.
     */
    private function remove_wpml_post_save_hooks() {
        $this->remove_wpml_hooks_from(array('save_post', 'wp_after_insert_post'));
    }

    /**
     * Re-translate posts that have been modified since their last translation.
     *
     * Finds translations where needs_update = 1 in WPML's translation status
     * table and re-translates them.
     *
     * @return int Number of posts re-translated
     */
    private function process_retranslations() {
        global $wpdb;

        if (!class_exists('Transleti_Multilingual_Detector')) {
            require_once __DIR__ . '/class-multilingual-detector.php';
        }
        $detector    = Transleti_Multilingual_Detector::get_instance();
        $source_lang = $detector->locale_to_wpml_code($detector->get_default_language());

        // Find translations needing update
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT t.element_id as translated_id, t.element_type, t.language_code, t.trid,
                    t_orig.element_id as original_id, ts.rid
             FROM {$wpdb->prefix}icl_translation_status ts
             JOIN {$wpdb->prefix}icl_translations t ON t.translation_id = ts.translation_id
             JOIN {$wpdb->prefix}icl_translations t_orig ON t_orig.trid = t.trid AND t_orig.language_code = %s
             WHERE ts.needs_update = 1
             ORDER BY ts.rid ASC
             LIMIT %d",
            $source_lang,
            self::RETRANSLATE_BATCH_SIZE
        ));

        if (empty($rows)) {
            return 0;
        }

        $translator = $this->get_translator();
        $count = 0;

        foreach ($rows as $row) {
            $original = get_post($row->original_id);
            $translated = get_post($row->translated_id);
            if (!$original || !$translated) {
                // Clear the flag if posts don't exist
                $wpdb->update(
                    $wpdb->prefix . 'icl_translation_status',
                    array('needs_update' => 0),
                    array('rid' => $row->rid)
                );
                continue;
            }

            $target_locale = $detector->wpml_code_to_locale($row->language_code);
            if (!$target_locale) {
                continue;
            }


            // Skip if translation is locked (manually edited by user)
            if (get_post_meta($row->translated_id, '_transleti_lock_translation', true)) {
                $wpdb->update(
                    $wpdb->prefix . 'icl_translation_status',
                    array('needs_update' => 0),
                    array('rid' => $row->rid)
                );
                transleti_log(sprintf(
                    '[Transleti-WPML] Skipping re-translation of post #%d (%s) — locked by user',
                    $row->translated_id,
                    $row->language_code
                ));
                continue;
            }

            // Re-translate using translate_post (it handles existing translations)
            $result = $translator->translate_post($row->original_id, $target_locale);

            if ($result !== false) {
                // Reset link-fix flag so Phase 8 re-processes this post
                delete_post_meta($row->translated_id, '_transleti_links_fixed');


                // Clear needs_update flag and update md5
                $new_md5 = md5($original->post_title . '|' . $original->post_content . '|' . $original->post_excerpt);
                $wpdb->update(
                    $wpdb->prefix . 'icl_translation_status',
                    array('needs_update' => 0, 'md5' => $new_md5),
                    array('rid' => $row->rid)
                );
                $count++;
            }
        }

        return $count;
    }

    // ------------------------------------------------------------------
    // Lock Translation meta box
    // ------------------------------------------------------------------

    /**
     * Register the "Lock Translation" meta box on translated posts.
     * Only shown when editing a post that is NOT in the default language.
     */
    public function register_lock_meta_box() {
        if (!is_admin()) return;

        $screen = get_current_screen();
        if (!$screen || empty($screen->post_type)) return;

        $types = $this->get_translatable_post_types();
        if (!in_array($screen->post_type, $types, true)) return;

        // Only show on translated posts (non-default language)
        global $post;
        if (!$post) return;

        $detector    = Transleti_Multilingual_Detector::get_instance();
        $source_lang = $detector->locale_to_wpml_code($detector->get_default_language());
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
        $post_lang   = apply_filters('wpml_element_language_code', null, array(
            'element_id'   => $post->ID,
            'element_type' => 'post_' . $post->post_type,
        ));

        if ($post_lang === $source_lang) return;

        add_meta_box(
            'transleti_lock_translation',
            __('Transleti — Translation Lock', 'transleti-translator'),
            array($this, 'render_lock_meta_box'),
            $screen->post_type,
            'side',
            'default'
        );
    }

    /**
     * Render the lock translation checkbox.
     *
     * @param \WP_Post $post
     */
    public function render_lock_meta_box($post) {
        $locked = get_post_meta($post->ID, '_transleti_lock_translation', true);
        wp_nonce_field('transleti_lock_translation', '_transleti_lock_nonce');
        ?>
        <label>
            <input type="checkbox"
                   name="_transleti_lock_translation"
                   value="1"
                   <?php checked($locked, '1'); ?> />
            <?php esc_html_e('Lock this translation (prevent automatic re-translation)', 'transleti-translator'); ?>
        </label>
        <p class="description">
            <?php esc_html_e('Enable this if you have manually edited this translation and want to prevent it from being overwritten when the original post is updated.', 'transleti-translator'); ?>
        </p>
        <?php
    }

    /**
     * Save the lock translation checkbox value.
     *
     * @param int      $post_id
     * @param \WP_Post $post
     */
    public function save_lock_meta_box($post_id, $post) {
        if (!isset($_POST['_transleti_lock_nonce'])) return;
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_transleti_lock_nonce'])), 'transleti_lock_translation')) return;
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (!current_user_can('edit_post', $post_id)) return;

        if (!empty($_POST['_transleti_lock_translation'])) {
            update_post_meta($post_id, '_transleti_lock_translation', '1');
        } else {
            delete_post_meta($post_id, '_transleti_lock_translation');
        }
    }

    // ------------------------------------------------------------------
    // WP-Cron
    // ------------------------------------------------------------------

    private function schedule_cron() {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time(), 'every_minute', self::CRON_HOOK);
        }
    }

    // ------------------------------------------------------------------
    // AJAX handlers
    // ------------------------------------------------------------------

    /**
     * AJAX: Start batch translation.
     */
    public function ajax_start_batch() {
        check_ajax_referer('transleti_wpml_batch', '_wpnonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Unauthorized'));
        }

        $post_type = isset($_POST['post_type']) ? sanitize_key($_POST['post_type']) : 'post';
        $added = $this->enqueue_all_untranslated($post_type);

        // Process first batch immediately
        $result = $this->process_queue();

        wp_send_json_success(array(
            'queued'     => $added,
            'translated' => $result['translated'],
            'failed'     => $result['failed'],
            'remaining'  => $result['remaining'],
        ));
    }

    /**
     * AJAX: Get batch status.
     */
    public function ajax_batch_status() {
        check_ajax_referer('transleti_wpml_batch', '_wpnonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Unauthorized'));
        }

        $queue = $this->get_queue();
        $pending = 0;
        $done    = 0;
        $failed  = 0;

        foreach ($queue['items'] as $item) {
            switch ($item['status']) {
                case 'pending':
                case 'processing':
                    $pending++;
                    break;
                case 'done':
                    $done++;
                    break;
                case 'failed':
                    $failed++;
                    break;
            }
        }

        wp_send_json_success(array(
            'running'   => $queue['running'],
            'total'     => $pending + $done + $failed,
            'completed' => $done,
            'failed'    => $failed,
            'remaining' => $pending,
            'started'   => $queue['started'],
        ));
    }

    /**
     * AJAX: Stop batch and clear queue.
     */
    public function ajax_stop_batch() {
        check_ajax_referer('transleti_wpml_batch', '_wpnonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Unauthorized'));
        }

        $this->clear_queue();
        wp_send_json_success(array('message' => 'Queue cleared'));
    }
// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB
}
