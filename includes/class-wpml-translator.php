<?php
/**
 * WPML Translator
 *
 * Translates posts and strings using the WPML API + LibreTranslate.
 * Since WPML does not support custom translation engines, this class
 * works as a parallel system that reads untranslated content from WPML
 * tables and writes translations back via WPML API functions.
 *
 * For page builder content (Elementor, WPBakery, etc.), WPML registers
 * individual strings via its page-builders addon. This class translates
 * those strings in batch, letting WPML handle runtime replacement.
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

class Transleti_WPML_Translator {
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB


    /** @var Transleti_Engine_Adapter */
    private $api;

    /** @var Transleti_Multilingual_Detector */
    private $detector;

    /** @var array|null Auto-translated segments from last translate_gutenberg_content() call */
    private $last_auto_segments = null;

    /** Max characters per chunk sent to LibreTranslate */
    const CHUNK_MAX_CHARS = 4000;

    /**
     * How many times to re-attempt a taxonomy term whose machine translation
     * comes back identical to the source (e.g. "Uncategorized", brand names,
     * words that are the same in the target language) before accepting it as
     * final. Without this cap the batch re-picks such terms on every cron run
     * forever (Case B in get_untranslated_taxonomy_terms matches name == source),
     * burning one LibreTranslate call per term per minute for no benefit. This
     * mirrors the standalone engine's graceful give-up for dictionary entries.
     */
    const MAX_TERM_SAME_ATTEMPTS = 3;

    /** Term meta: attempts so far where the translation equalled the source. */
    const TERM_ATTEMPTS_META = '_transleti_term_attempts';

    /** Term meta: MD5 of the source name once the term is accepted as final. */
    const TERM_FINALIZED_META = '_transleti_term_finalized';

    /**
     * How many times translate_post() may fail for the same (source post,
     * language) before the discovery queries stop re-picking it. Posts that
     * keep failing (a corrupt block, an oversized field LibreTranslate rejects
     * every time, a persistently unreachable engine) otherwise loop forever:
     * the queue retries MAX_RETRIES, drops the item "to be re-discovered", and
     * enqueue_all_untranslated() immediately re-adds it. This persistent per-
     * language counter, stored on the SOURCE post, breaks that outer loop. A
     * successful translation clears it; editing the source (which clears
     * _transleti_translated) also lets it be retried. Kept generous so a brief
     * engine outage does not permanently abandon a page.
     */
    const MAX_POST_ATTEMPTS = 6;

    /** Source-post meta prefix (＋ WPML target code) for failed-attempt counts. */
    const POST_ATTEMPTS_META_PREFIX = '_transleti_post_attempts_';

    /**
     * Meta on a TRANSLATED post: its slug is final for the current source slug
     * (translating it yields the same slug, e.g. a brand name or a word that does
     * not change). Stops get_untranslated_slugs() from re-picking it every run.
     * Value is md5() of the source slug, so a rename re-opens it.
     */
    const SLUG_FINAL_META = '_transleti_slug_final';

    /**
     * Meta key that records failed translate_post() attempts for one target.
     *
     * @param string $target_locale WP locale, e.g. 'es_ES'.
     * @return string
     */
    public function post_attempts_meta_key($target_locale) {
        return self::POST_ATTEMPTS_META_PREFIX . $this->detector->locale_to_wpml_code($target_locale);
    }

    /**
     * Record a failed translate_post() attempt for (source post, language).
     * Once it reaches MAX_POST_ATTEMPTS the discovery queries skip this pair.
     *
     * @param int    $source_id     Source (default-language) post ID.
     * @param string $target_locale WP locale.
     */
    public function record_post_failure($source_id, $target_locale) {
        $key = $this->post_attempts_meta_key($target_locale);
        $n   = (int) get_post_meta($source_id, $key, true) + 1;
        update_post_meta($source_id, $key, $n);
    }

    /**
     * Clear the failed-attempt counter after a successful translation (or when
     * the pair should be retried from scratch).
     *
     * @param int    $source_id     Source (default-language) post ID.
     * @param string $target_locale WP locale.
     */
    public function clear_post_failure($source_id, $target_locale) {
        delete_post_meta($source_id, $this->post_attempts_meta_key($target_locale));
    }

    /**
     * Invalidate WPML's cached language switcher.
     *
     * WPML caches the rendered language switcher (which languages/links to show)
     * in DB options. When we create translations programmatically — especially
     * for a language added AFTER other pages were already translated — WPML does
     * not invalidate that cache, so the switcher keeps hiding the new language on
     * the older pages (e.g. Turkish missing from the switcher on /es/, /fr/…).
     * Deleting these options forces WPML to rebuild the switcher on the next
     * render. Runs at most once per request (creating N translations only clears
     * once). WPML's own do_action('wpml_cache_clear') does NOT clear these.
     */
    public static function flush_wpml_ls_cache(): void {
        static $done = false;
        if ( $done ) {
            return;
        }
        $done = true;
        delete_option( 'wpml_language_switcher_template_objects' );
        delete_option( '_icl_cache' );
    }

    /**
     * @param Transleti_Engine_Adapter|null    $api
     * @param Transleti_Multilingual_Detector|null $detector
     */
    public function __construct($api = null, $detector = null) {
        if (!class_exists('Transleti_Engine_Adapter')) {
            require_once __DIR__ . '/class-engine-adapter.php';
        }
        if (!class_exists('Transleti_Multilingual_Detector')) {
            require_once __DIR__ . '/class-multilingual-detector.php';
        }

        $this->api      = $api ?: Transleti_Engine_Adapter::from_settings('wpml');
        $this->detector = $detector ?: Transleti_Multilingual_Detector::get_instance();
    }

    /**
     * Get the API client instance.
     *
     * @return Transleti_Engine_Adapter
     */
    public function get_api() {
        return $this->api;
    }

    /**
     * Verify the API key is valid before translating.
     *
     * @return bool True if API is valid and translations can proceed
     */
    private function ensure_api_valid() {
        $status = $this->api->check_api_status();
        if (!$status['valid']) {
            transleti_log('[Transleti-WPML] API blocked: ' . $status['message']);
            update_option('transleti_api_last_error', $status, false);
            return false;
        }
        delete_option('transleti_api_last_error');
        return true;
    }

    // ------------------------------------------------------------------
    // WPML hook management
    // ------------------------------------------------------------------

    /**
     * Temporarily remove WPML's post-save hooks to prevent
     * sync_with_duplicates() from overwriting translated content.
     *
     * Only removes save_post and wp_after_insert_post hooks (priority >= 100).
     * Shutdown hooks are left intact — WPML needs them for media, links,
     * string registration, etc. Instead, we use register_shutdown_function()
     * to re-save correct content AFTER all WPML hooks have completed.
     */
    private $wpml_saved_hooks = array();

    /**
     * Public wrapper for unhooking WPML save_post hooks.
     * Used by the batch translator when saving content with SVGs.
     */
    public function unhook_wpml_for_save() {
        $this->unhook_wpml_save_post();
    }

    /**
     * Public wrapper for re-adding WPML save_post hooks.
     */
    public function rehook_wpml_for_save() {
        $this->rehook_wpml_save_post();
    }

    /**
     * Public wrapper for queuing a shutdown re-save.
     *
     * @param int    $post_id  The post ID
     * @param string $content  The correct post_content
     */
    public static function queue_shutdown_resave_public($post_id, $content) {
        self::queue_shutdown_resave($post_id, $content);
    }

    private function unhook_wpml_save_post() {
        $this->wpml_saved_hooks = array();
        global $wp_filter;
        $hook_names = array('save_post', 'wp_after_insert_post');
        foreach ($hook_names as $hook_name) {
            if (!isset($wp_filter[$hook_name])) {
                continue;
            }
            // Collect first, then remove (avoid modifying array during iteration)
            $to_remove = array();
            foreach ($wp_filter[$hook_name]->callbacks as $priority => $callbacks) {
                if ($priority < 100) {
                    continue;
                }
                foreach ($callbacks as $key => $cb) {
                    if (!is_array($cb['function'])) {
                        continue;
                    }
                    $class = is_object($cb['function'][0]) ? get_class($cb['function'][0]) : $cb['function'][0];
                    if (stripos($class, 'WPML') !== false) {
                        $to_remove[] = array(
                            'hook'     => $hook_name,
                            'priority' => $priority,
                            'callback' => $cb['function'],
                            'args'     => $cb['accepted_args'],
                        );
                    }
                }
            }
            foreach ($to_remove as $item) {
                $this->wpml_saved_hooks[] = $item;
                remove_action($item['hook'], $item['callback'], $item['priority']);
            }
        }
    }

    /**
     * Re-add WPML's post-save hooks after our translation save is complete.
     */
    private function rehook_wpml_save_post() {
        foreach ($this->wpml_saved_hooks as $hook) {
            add_action($hook['hook'], $hook['callback'], $hook['priority'], $hook['args']);
        }
        $this->wpml_saved_hooks = array();
    }

    // ------------------------------------------------------------------
    // Shutdown re-save: guarantees translated content survives WPML hooks
    // ------------------------------------------------------------------

    /**
     * Content cache for shutdown re-save.
     *
     * WPML's shutdown hooks (save_translations_to_post, shutdown_action, etc.)
     * run AFTER translate_post() returns and may overwrite translated content
     * with English source. PHP's register_shutdown_function() runs AFTER all
     * WordPress hooks (including shutdown), giving us the last word.
     *
     * @var array  post_id => post_content
     */
    private static $shutdown_resave = array();

    /** @var bool Whether the shutdown function has been registered */
    private static $shutdown_registered = false;

    /**
     * Queue translated content for re-save at PHP shutdown.
     *
     * @param int    $post_id  The translated post ID
     * @param string $content  The correct translated post_content
     */
    private static function queue_shutdown_resave($post_id, $content) {
        self::$shutdown_resave[$post_id] = $content;
        if (!self::$shutdown_registered) {
            register_shutdown_function(array(__CLASS__, 'resave_translated_content'));
            self::$shutdown_registered = true;
        }
    }

    /**
     * Re-save all queued translated content directly via $wpdb.
     *
     * Runs at PHP shutdown AFTER all WordPress hooks (including WPML's
     * shutdown hooks). This ensures translated content (including SVGs)
     * is exactly what we translated, regardless of what WPML did.
     */
    public static function resave_translated_content() {
        if (empty(self::$shutdown_resave)) {
            return;
        }
        global $wpdb;
        $count = count(self::$shutdown_resave);
        foreach (self::$shutdown_resave as $post_id => $content) {
            $wpdb->update(
                $wpdb->posts,
                array('post_content' => $content),
                array('ID' => $post_id),
                array('%s'),
                array('%d')
            );
            clean_post_cache($post_id);
        }
        if (function_exists('transleti_log')) {
            transleti_log("[Transleti-WPML] Shutdown re-save: restored content for {$count} translated post(s)");
        }
        self::$shutdown_resave = array();
    }

    // ------------------------------------------------------------------
    // Post translation
    // ------------------------------------------------------------------

    /**
     * Translate a post into the given target language.
     *
     * Creates a translated duplicate via WPML's API if one does not exist yet,
     * then translates title, content, and excerpt via LibreTranslate and updates
     * the duplicate post.
     *
     * Page builder content (Elementor, etc.) is handled separately via WPML's
     * string translation system — see translate_strings_batch().
     *
     * @param int    $post_id        Original post ID (in default language)
     * @param string $target_locale  WP locale, e.g. 'es_ES'
     * @return int|false             Translated post ID or false on failure
     */
    public function translate_post($post_id, $target_locale) {
        if (!$this->ensure_api_valid()) {
            return false;
        }

        $post = get_post($post_id);
        if (!$post) {
            return false;
        }

        $source_locale = $this->detector->get_default_language();
        $source_code   = $this->detector->locale_to_libretranslate_code($source_locale);
        $target_code   = $this->detector->locale_to_libretranslate_code($target_locale);
        $wpml_target   = $this->detector->locale_to_wpml_code($target_locale);

        if ($source_code === $target_code) {
            return false;
        }

        // Check if translation already exists
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
        $translated_id = apply_filters('wpml_object_id', $post_id, $post->post_type, false, $wpml_target);

        // SAFETY — never overwrite the source post. For post types WPML only
        // started treating as translatable at runtime (e.g. sureforms_form), a
        // scrambled icl_translations can make wpml_object_id() return the SOURCE
        // id itself, or a post that is actually in the source language. Writing
        // the translation onto it corrupts the original — and because every other
        // language is translated FROM the source, that one bad write cascades to
        // all languages (the SureForms "everything shows Portuguese" bug). If the
        // resolved id is the source, or is not in the target language, drop it so
        // the code below creates a fresh, correct duplicate instead.
        if ($translated_id) {
            $bad = ((int) $translated_id === (int) $post_id);
            if (!$bad) {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
                $tid_lang = apply_filters('wpml_element_language_code', null, array(
                    'element_id'   => (int) $translated_id,
                    'element_type' => 'post_' . $post->post_type,
                ));
                $bad = ($tid_lang && $tid_lang !== $wpml_target);
            }
            if ($bad) {
                transleti_log("[Transleti-WPML] translate_post: refusing to write onto #{$translated_id} for {$wpml_target} (source #{$post_id}); creating a fresh duplicate");
                $translated_id = null;
            }
        }

        // Batch short fields (title + excerpt) in a single API call
        $translated_data = array();

        // 1. Translate title + excerpt — batch first, individual retry on failure
        $short_fields = array();
        if (!empty($post->post_title)) {
            $short_fields['post_title'] = $post->post_title;
        }
        if (!empty($post->post_excerpt)) {
            $short_fields['post_excerpt'] = $post->post_excerpt;
        }

        if (!empty($short_fields)) {
            $short_texts = array_values($short_fields);
            $short_keys  = array_keys($short_fields);

            // Protect "Do Not Translate" words
            $dnt_short = array();
            foreach ($short_texts as $i => $text) {
                list($short_texts[$i], $dnt_short[$i]) = $this->protect_dnt_words($text);
            }

            $results = $this->api->translate_batch($short_texts, $source_code, $target_code);
            if ($results === false) {
                // Batch failed — retry each field individually
                transleti_log("[Transleti-WPML] Batch title/excerpt failed for #{$post_id} -> {$target_locale}, retrying individually");
                foreach ($short_texts as $i => $text) {
                    $single = $this->api->translate($text, $source_code, $target_code);
                    if ($single !== false && !empty(trim($single))) {
                        if (!empty($dnt_short[$i])) {
                            $single = $this->restore_dnt_words($single, $dnt_short[$i]);
                        }
                        $translated_data[$short_keys[$i]] = $single;
                    }
                }
            } else {
                // Restore "Do Not Translate" words
                foreach ($results as $i => $val) {
                    if (isset($dnt_short[$i]) && !empty($dnt_short[$i])) {
                        $results[$i] = $this->restore_dnt_words($val, $dnt_short[$i]);
                    }
                }
                foreach ($short_keys as $i => $key) {
                    if (isset($results[$i])) {
                        $translated_data[$key] = $results[$i];
                    }
                }
            }

            // Decode HTML entities in title/excerpt — LibreTranslate may return
            // &amp; instead of & since it processes input as HTML.
            foreach (array('post_title', 'post_excerpt') as $field) {
                if (isset($translated_data[$field])) {
                    $translated_data[$field] = wp_specialchars_decode($translated_data[$field], ENT_QUOTES);
                }
            }
        }

        // 1b. Translate SEO meta fields (title + description) if present.
        // Supports SEOPress, Yoast, AIOSEO, and RankMath.
        $seo_meta = $this->get_seo_meta_fields($post_id);
        $translated_seo = array();
        if (!empty($seo_meta)) {
            $seo_texts = array_values($seo_meta);
            $seo_keys  = array_keys($seo_meta);

            // Protect DNT words
            $dnt_seo = array();
            foreach ($seo_texts as $i => $text) {
                list($seo_texts[$i], $dnt_seo[$i]) = $this->protect_dnt_words($text);
            }

            $seo_results = $this->api->translate_batch($seo_texts, $source_code, $target_code);
            if ($seo_results === false) {
                // Retry individually
                foreach ($seo_texts as $i => $text) {
                    $single = $this->api->translate($text, $source_code, $target_code);
                    if ($single !== false && !empty(trim($single))) {
                        if (!empty($dnt_seo[$i])) {
                            $single = $this->restore_dnt_words($single, $dnt_seo[$i]);
                        }
                        $translated_seo[$seo_keys[$i]] = $single;
                    }
                }
            } else {
                foreach ($seo_results as $i => $val) {
                    if (isset($val) && !empty(trim($val))) {
                        if (!empty($dnt_seo[$i])) {
                            $val = $this->restore_dnt_words($val, $dnt_seo[$i]);
                        }
                        $translated_seo[$seo_keys[$i]] = $val;
                    }
                }
            }

            // Decode HTML entities in SEO meta
            foreach ($translated_seo as $key => $val) {
                $translated_seo[$key] = wp_specialchars_decode($val, ENT_QUOTES);
            }
        }

        // 2. Content translation — strategy depends on page builder used.
        $is_elementor = get_post_meta($post_id, '_elementor_edit_mode', true) === 'builder';

        if ($is_elementor) {
            // Elementor: translate _elementor_data JSON directly.
            // post_content is just a fallback — Elementor renders from its JSON data.
            $elementor_data = get_post_meta($post_id, '_elementor_data', true);
            if (!empty($elementor_data)) {
                $result = $this->translate_elementor_data($elementor_data, $source_code, $target_code);
                if ($result !== false) {
                    $translated_data['_elementor_data'] = $result;
                } else {
                    transleti_log("[Transleti-WPML] Elementor data translation failed for #{$post_id} -> {$target_locale}");
                }
            }
        } elseif (!empty($post->post_content)) {
            // Gutenberg or classic content
            if (function_exists('has_blocks') && has_blocks($post->post_content)) {
                // Detect manual edits only on re-translation path (post already translated by Transleti).
                // Skip for WPML-duplicated posts that haven't been translated yet — their English
                // content would be falsely detected as "manual edits" and preserved.
                $manual_overrides = null;
                if ($translated_id && get_post_meta($translated_id, '_transleti_translated', true)) {
                    $manual_overrides = $this->detect_manual_edits($translated_id, $post->post_content);
                }
                $result = $this->translate_gutenberg_content($post->post_content, $source_code, $target_code, $manual_overrides);
            } else {
                $result = $this->translate_classic_html($post->post_content, $source_code, $target_code);
            }
            if ($result === false) {
                transleti_log("[Transleti-WPML] Content translation failed for #{$post_id} -> {$target_locale}");
                return false;
            }
            $translated_data['post_content'] = $result;
        }

        if (empty($translated_data)) {
            transleti_log("[Transleti-WPML] translate_post failed for #{$post_id} -> {$target_locale}: no fields to translate");
            return false;
        }

        // 3. Fix internal links: replace URLs of original posts with their
        //    translated equivalents so that /about-us/ becomes /es/sobre-nosotros/.
        if (isset($translated_data['post_content'])) {
            $translated_data['post_content'] = $this->fix_translated_links(
                $translated_data['post_content'],
                $wpml_target
            );
        }

        // Create or update the translated post
        // Temporarily disable kses filters to preserve SVG in block content
        // (wp_kses_post strips SVG tags, but they are safe in Gutenberg blocks)
        kses_remove_filters();

        // Prevent WPML's save_post hooks from re-syncing/duplicating the
        // original English content over our translated content.  WPML's
        // after_save_post() calls sync_with_duplicates() which runs
        // make_duplicate() — overwriting translated content with the master
        // post's English content and stripping SVGs in the process.
        $this->unhook_wpml_save_post();

        // Protect manually translated titles: if LT returned the same text as
        // English (e.g., "Home", "FAQ") but the existing translation already has
        // a properly translated title, keep the manual title instead.
        if ($translated_id && isset($translated_data['post_title'])) {
            $existing_trans = get_post($translated_id);
            if ($existing_trans
                && $translated_data['post_title'] === $post->post_title          // LT returned same as English
                && $existing_trans->post_title !== $post->post_title             // current title differs from English
            ) {
                unset($translated_data['post_title']);
            }
        }

        if ($translated_id) {
            $update = array('ID' => $translated_id);
            if (isset($translated_data['post_title']))   $update['post_title']   = $translated_data['post_title'];
            if (isset($translated_data['post_content'])) $update['post_content'] = $translated_data['post_content'];
            if (isset($translated_data['post_excerpt'])) $update['post_excerpt'] = $translated_data['post_excerpt'];

            wp_update_post($update);

            // Immediate SVG preservation via direct DB write.
            // Also queue for shutdown re-save in case WPML's shutdown hooks
            // overwrite the content later in this request.
            if (isset($translated_data['post_content'])) {
                global $wpdb;
                $wpdb->update(
                    $wpdb->posts,
                    array('post_content' => $translated_data['post_content']),
                    array('ID' => $translated_id),
                    array('%s'),
                    array('%d')
                );
                clean_post_cache($translated_id);
                self::queue_shutdown_resave($translated_id, $translated_data['post_content']);
            }

            // Save translated Elementor data
            if (isset($translated_data['_elementor_data'])) {
                update_post_meta($translated_id, '_elementor_data', wp_slash($translated_data['_elementor_data']));
                update_post_meta($translated_id, '_elementor_edit_mode', 'builder');
                $this->clear_elementor_cache($translated_id);
            }

            // Save translated SEO meta fields
            foreach ($translated_seo as $meta_key => $meta_value) {
                update_post_meta($translated_id, $meta_key, $meta_value);
            }

            // Form plugins keep the submit button label and the confirmation
            // message in post meta, which WPML duplicates verbatim — translate them
            // too, or a fully translated form still says "Send".
            Transleti_Core::translate_form_settings_meta(
                $this->api, $post_id, $translated_id, $source_code, $target_code
            );

            // Store auto-translated segments for manual edit detection
            if (!empty($this->last_auto_segments)) {
                update_post_meta($translated_id, '_transleti_auto_segments', wp_json_encode($this->last_auto_segments));
                $this->last_auto_segments = null;
            }

            // Mark as translated by Transleti (used to detect WPML-duplicated but untranslated posts)
            update_post_meta($translated_id, '_transleti_translated', time());

            // Store source content hash for change detection (re-translation on edit)
            update_post_meta($post_id, '_transleti_content_md5',
                md5($post->post_title . '|' . $post->post_content . '|' . $post->post_excerpt));

            // Update WPML translation status so the page is shown as available
            $this->update_wpml_translation_complete($translated_id, $post->post_type, $wpml_target);

            kses_init_filters();
            $this->rehook_wpml_save_post();
            return $translated_id;
        }

        // Create new translated post
        $translated_content = isset($translated_data['post_content']) ? $translated_data['post_content'] : $post->post_content;
        $new_post = array(
            'post_type'    => $post->post_type,
            'post_status'  => $post->post_status,
            'post_author'  => $post->post_author,
            'post_title'   => isset($translated_data['post_title']) ? $translated_data['post_title'] : $post->post_title,
            'post_content' => $translated_content,
            'post_excerpt' => isset($translated_data['post_excerpt']) ? $translated_data['post_excerpt'] : $post->post_excerpt,
        );

        if (isset($translated_data['post_title'])) {
            $new_post['post_name'] = sanitize_title($translated_data['post_title']);
        }

        $new_id = wp_insert_post($new_post, true);
        kses_init_filters();
        $this->rehook_wpml_save_post();

        if (is_wp_error($new_id)) {
            transleti_log("[Transleti-WPML] wp_insert_post error: " . $new_id->get_error_message());
            return false;
        }

        // Immediate SVG preservation + queue for shutdown re-save
        global $wpdb;
        $wpdb->update(
            $wpdb->posts,
            array('post_content' => $translated_content),
            array('ID' => $new_id),
            array('%s'),
            array('%d')
        );
        clean_post_cache($new_id);
        self::queue_shutdown_resave($new_id, $translated_content);

        // Link the translation to the original via WPML
        $this->set_wpml_translation_link($post_id, $new_id, $post->post_type, $wpml_target);

        // Copy taxonomy terms
        $this->copy_taxonomy_terms($post_id, $new_id, $post->post_type);

        // Copy post meta
        $this->copy_post_meta($post_id, $new_id);

        // Save translated Elementor data (after copy_post_meta to override the copied original)
        if (isset($translated_data['_elementor_data'])) {
            update_post_meta($new_id, '_elementor_data', wp_slash($translated_data['_elementor_data']));
            update_post_meta($new_id, '_elementor_edit_mode', 'builder');
            $this->clear_elementor_cache($new_id);
        }

        // Save translated SEO meta fields (after copy_post_meta to override the English originals)
        foreach ($translated_seo as $meta_key => $meta_value) {
            update_post_meta($new_id, $meta_key, $meta_value);
        }

        // Store auto-translated segments for manual edit detection
        if (!empty($this->last_auto_segments)) {
            update_post_meta($new_id, '_transleti_auto_segments', wp_json_encode($this->last_auto_segments));
            $this->last_auto_segments = null;
        }

        // Mark as translated by Transleti (used to detect WPML-duplicated but untranslated posts)
        update_post_meta($new_id, '_transleti_translated', time());

        // Store source content hash for change detection (re-translation on edit)
        update_post_meta($post_id, '_transleti_content_md5',
            md5($post->post_title . '|' . $post->post_content . '|' . $post->post_excerpt));

        // Update WPML translation status so the page is shown as available
        $this->update_wpml_translation_complete($new_id, $post->post_type, $wpml_target);

        // A brand-new translation was created — invalidate WPML's cached language
        // switcher so the (possibly newly-added) target language appears in the
        // switcher on pages that were translated before it existed. See method.
        self::flush_wpml_ls_cache();

        return $new_id;
    }

    // ------------------------------------------------------------------
    // WPML String translation
    // ------------------------------------------------------------------

    /**
     * Translate a single WPML registered string.
     *
     * @param string $string   Original string value
     * @param string $context  WPML string context
     * @param string $name     String name/key
     * @param string $target_locale WP locale
     * @return string|false
     */
    public function translate_string($string, $context, $name, $target_locale) {
        $source_locale = $this->detector->get_default_language();
        $source_code   = $this->detector->locale_to_libretranslate_code($source_locale);
        $target_code   = $this->detector->locale_to_libretranslate_code($target_locale);
        $wpml_target   = $this->detector->locale_to_wpml_code($target_locale);

        // Protect "Do Not Translate" words
        list($string, $dnt_map) = $this->protect_dnt_words($string);

        $result = $this->api->translate($string, $source_code, $target_code);
        if ($result === false) {
            return false;
        }

        // Restore "Do Not Translate" words
        if (!empty($dnt_map)) {
            $result = $this->restore_dnt_words($result, $dnt_map);
        }

        if (function_exists('icl_add_string_translation')) {
            $string_id = $this->get_wpml_string_id($string, $context, $name);
            if ($string_id) {
                icl_add_string_translation($string_id, $wpml_target, $result, ICL_TM_COMPLETE);
            }
        }

        return $result;
    }

    /**
     * Get untranslated WPML strings for a target language.
     *
     * Covers strings registered by any source: page builders (Elementor,
     * WPBakery, Divi, etc.), Gutenberg blocks, widgets, admin texts, etc.
     * Filters out non-translatable values (URLs, numbers, template patterns).
     *
     * @param string $target_locale WP locale
     * @param int    $limit         Max results
     * @return array Array of ['id' => int, 'value' => string, 'context' => string, 'name' => string]
     */
    public function get_untranslated_strings($target_locale, $limit = 100) {
        global $wpdb;

        $wpml_target = $this->detector->locale_to_wpml_code($target_locale);
        $table_s     = $wpdb->prefix . 'icl_strings';
        $table_st    = $wpdb->prefix . 'icl_string_translations';

        // Fetch more rows than needed since many get filtered out.
        // Use REGEXP for ordering to avoid $wpdb->prepare % placeholder issues.
        // Skip gutenberg-* (handled by Phase 1). Skip admin_texts_* too (SEO
        // templates with %%variables%%, date/time formats…) EXCEPT
        // admin_texts_woocommerce_* — those are real customer-facing texts
        // (checkout privacy notice, email footer/subjects/headings) that WCML
        // registers and that must be translated. is_string_translatable() still
        // drops any pure-template values that slip through.
        $sql_limit = max($limit * 5, 500);

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT s.id, s.value, s.context, s.name
             FROM {$table_s} s
             LEFT JOIN {$table_st} st ON s.id = st.string_id AND st.language = %s AND st.status = 10
             WHERE st.id IS NULL
             AND LENGTH(s.value) > 1
             AND s.context != 'WP Endpoints'
             AND s.context NOT REGEXP %s
             AND ( s.context NOT LIKE %s OR s.context LIKE %s )
             ORDER BY
                CASE WHEN s.context REGEXP %s THEN 0
                     WHEN s.context REGEXP %s THEN 1
                     ELSE 2 END,
                s.id ASC
             LIMIT %d",
            $wpml_target,
            '^gutenberg-',
            'admin_texts_%',
            'admin_texts_woocommerce_%',
            '^elementor-',
            '^(widget-|block-widget)',
            $sql_limit
        ));

        if (empty($rows)) {
            return array();
        }

        $results = array();
        foreach ($rows as $row) {
            if (!$this->is_string_translatable($row->value, $row->context, $row->name)) {
                continue;
            }
            $results[] = array(
                'id'      => (int) $row->id,
                'value'   => $row->value,
                'context' => $row->context,
                'name'    => $row->name,
            );
            if (count($results) >= $limit) {
                break;
            }
        }

        return $results;
    }

    /**
     * Get untranslated strings from small custom-registered contexts.
     *
     * Targets contexts with ≤50 total strings that are NOT page-builder
     * or admin contexts. These are typically user-facing strings registered
     * by mu-plugins, themes, or small custom plugins that should be
     * translated with high priority.
     *
     * @param string $target_locale WP locale
     * @param int    $limit         Max results
     * @return array Same format as get_untranslated_strings()
     */
    public function get_untranslated_custom_strings($target_locale, $limit = 100) {
        global $wpdb;

        $wpml_target = $this->detector->locale_to_wpml_code($target_locale);
        $table_s     = $wpdb->prefix . 'icl_strings';
        $table_st    = $wpdb->prefix . 'icl_string_translations';

        // Find small contexts (≤50 strings) that have untranslated entries,
        // excluding page-builder, widget, admin, and gettext plugin domains.
        // Build excluded prefixes via NOT REGEXP to avoid $wpdb->prepare % issues.
        $excluded_re = '^(elementor-|gutenberg-|widget-|block-widget|admin_texts_|default-)';

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT s.id, s.value, s.context, s.name
             FROM {$table_s} s
             LEFT JOIN {$table_st} st ON s.id = st.string_id AND st.language = %s AND st.status = 10
             WHERE st.id IS NULL
             AND LENGTH(s.value) > 1
             AND s.context != 'WP Endpoints'
             AND s.context NOT REGEXP %s
             AND s.context IN (
                 SELECT ctx FROM (
                     SELECT context AS ctx, COUNT(*) AS total
                     FROM {$table_s}
                     GROUP BY context
                     HAVING total <= 50
                 ) small_ctx
             )
             ORDER BY s.id DESC
             LIMIT %d",
            $wpml_target,
            $excluded_re,
            $limit * 3
        ));

        if (empty($rows)) {
            return array();
        }

        $results = array();
        foreach ($rows as $row) {
            if (!$this->is_string_translatable($row->value, $row->context, $row->name)) {
                continue;
            }
            $results[] = array(
                'id'      => (int) $row->id,
                'value'   => $row->value,
                'context' => $row->context,
                'name'    => $row->name,
            );
            if (count($results) >= $limit) {
                break;
            }
        }

        return $results;
    }

    /**
     * Translate a batch of WPML strings and save them.
     *
     * Handles partial failures gracefully — if one API call fails,
     * already-translated strings are still saved.
     *
     * @param array  $strings       Array from get_untranslated_strings()
     * @param string $target_locale WP locale
     * @return int Number of successfully translated strings
     */
    public function translate_strings_batch($strings, $target_locale) {
        if (!$this->ensure_api_valid()) {
            return 0;
        }

        if (empty($strings)) {
            return 0;
        }

        $source_locale = $this->detector->get_default_language();
        $source_code   = $this->detector->locale_to_libretranslate_code($source_locale);
        $target_code   = $this->detector->locale_to_libretranslate_code($target_locale);
        $wpml_target   = $this->detector->locale_to_wpml_code($target_locale);

        // Reuse existing translations for duplicate string values.
        // Many strings (e.g. "Settings", "Cancel") appear in multiple contexts.
        // Instead of translating them again via LibreTranslate, copy the existing translation.
        $strings = $this->reuse_existing_translations($strings, $wpml_target);

        // Protect sprintf/template placeholders (%s, %d, %1$s, %name%, etc.)
        // and shortcodes ([woocommerce_my_account], [contact-form-7 ...], etc.)
        // before sending to LibreTranslate, then restore after translation.
        $placeholder_maps = array(); // per-string-index map of placeholder => original
        foreach ($strings as $i => $s) {
            $val = $s['value'];
            $placeholder_maps[$i] = array();
            $ph_counter = 0;

            // Shortcodes: [shortcode_name ...] and [/shortcode_name]
            if (preg_match_all('/\[[^\]]+\]/', $val, $m)) {
                foreach ($m[0] as $sc) {
                    $token = 'SCPH' . $ph_counter++;
                    $placeholder_maps[$i][$token] = $sc;
                    $strings[$i]['value'] = str_replace($sc, $token, $strings[$i]['value']);
                }
            }

            // sprintf: %s, %d, %f, %1$s, %2$d, %name%, %symbol%, %%post_title%%
            $val = $strings[$i]['value'];
            if (preg_match_all('/(%%[a-z_]+%%|%\d+\$[sdf]|%[sdf]|%[a-z_]+%)/', $val, $m)) {
                foreach ($m[0] as $ph) {
                    $token = 'SPFPH' . $ph_counter++;
                    $placeholder_maps[$i][$token] = $ph;
                    $strings[$i]['value'] = str_replace($ph, $token, $strings[$i]['value']);
                }
            }

            if (empty($placeholder_maps[$i])) {
                unset($placeholder_maps[$i]);
            }
        }

        // Protect "Do Not Translate" words
        foreach ($strings as $i => $s) {
            list($strings[$i]['value'], $dnt_map) = $this->protect_dnt_words($strings[$i]['value']);
            if (!empty($dnt_map)) {
                $placeholder_maps[$i] = array_merge(
                    isset($placeholder_maps[$i]) ? $placeholder_maps[$i] : array(),
                    $dnt_map
                );
            }
        }

        // Separate HTML strings from plain text; very long strings handled individually
        $html_strings  = array();
        $text_strings  = array();
        $html_indices  = array();
        $text_indices  = array();
        $long_indices  = array();
        $long_strings  = array();

        foreach ($strings as $i => $s) {
            if (strlen($s['value']) > self::CHUNK_MAX_CHARS) {
                // Very long strings — translate individually with chunking
                $long_indices[] = $i;
                $long_strings[] = $s['value'];
            } elseif (preg_match('/<[a-z][^>]*>/i', $s['value'])) {
                $html_indices[] = $i;
                $html_strings[] = $s['value'];
            } else {
                $text_indices[] = $i;
                $text_strings[] = $s['value'];
            }
        }

        $translated = array();

        // Translate plain text batch (partial failure OK)
        if (!empty($text_strings)) {
            $results = $this->api->translate_batch($text_strings, $source_code, $target_code, 'text');
            if ($results !== false) {
                foreach ($text_indices as $batch_i => $orig_i) {
                    if (isset($results[$batch_i])) {
                        $translated[$orig_i] = $results[$batch_i];
                    }
                }
            }
        }

        // Translate HTML batch (with individual fallback on batch failure)
        if (!empty($html_strings)) {
            $results = $this->api->translate_batch($html_strings, $source_code, $target_code, 'html');
            if ($results !== false) {
                foreach ($html_indices as $batch_i => $orig_i) {
                    if (isset($results[$batch_i])) {
                        $translated[$orig_i] = $results[$batch_i];
                    }
                }
            } else {
                // Batch failed — retry each HTML string individually
                foreach ($html_indices as $batch_i => $orig_i) {
                    $result = $this->api->translate($html_strings[$batch_i], $source_code, $target_code);
                    if ($result !== false) {
                        $translated[$orig_i] = $result;
                    }
                }
            }
        }

        // Translate very long strings individually with chunking
        if (!empty($long_strings)) {
            foreach ($long_indices as $batch_i => $orig_i) {
                $format = preg_match('/<[a-z][^>]*>/i', $long_strings[$batch_i]) ? 'html' : 'text';
                $result = $this->translate_long_text($long_strings[$batch_i], $source_code, $target_code, $format);
                if ($result !== false) {
                    $translated[$orig_i] = $result;
                }
            }
        }

        // Restore sprintf/template placeholders in translated text
        foreach ($placeholder_maps as $i => $map) {
            if (isset($translated[$i])) {
                foreach ($map as $token => $original_ph) {
                    $translated[$i] = str_replace($token, $original_ph, $translated[$i]);
                }
            }
        }

        // Save translations in WPML. NOTE on why strings never loop forever: the
        // engine adapter's translate_batch() always returns a full array, filling
        // any string it could not translate with the ORIGINAL text (see
        // Transleti_Engine_Adapter::translate_batch). So every string here is
        // saved as ICL_TM_COMPLETE — a real translation, or the source as a
        // graceful fallback — and get_untranslated_strings() (which keys off a
        // missing status=10 row) stops re-picking it. No per-string give-up
        // counter is needed; an untranslatable string simply shows in the source
        // language, which is the relaxed, SEO-safe behaviour we want.
        $saved = 0;
        foreach ($translated as $i => $text) {
            $string_id = (int) $strings[$i]['id'];
            if (function_exists('icl_add_string_translation')) {
                icl_add_string_translation($string_id, $wpml_target, $text, ICL_TM_COMPLETE);
                $saved++;
            }
        }

        return $saved;
    }

    /**
     * Reuse existing translations for strings that have the same value
     * already translated in another context.
     *
     * Removes reused strings from the array (so they are not sent to
     * LibreTranslate) and saves them directly in WPML.
     *
     * @param array  $strings     Array from get_untranslated_strings()
     * @param string $wpml_target WPML language code
     * @return array Remaining strings that still need translation
     */
    private function reuse_existing_translations($strings, $wpml_target) {
        if (empty($strings)) {
            return $strings;
        }

        global $wpdb;
        $table_s  = $wpdb->prefix . 'icl_strings';
        $table_st = $wpdb->prefix . 'icl_string_translations';

        // Collect unique values to look up in a single query
        $values = array();
        foreach ($strings as $s) {
            $values[$s['value']] = true;
        }

        // Batch lookup: one query to find all existing translations for these values
        $placeholders = implode(',', array_fill(0, count($values), '%s'));
        $args = array_keys($values);
        $args[] = $wpml_target; // language parameter

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT s2.value AS source_value, st.value AS translated_value
             FROM {$table_s} s2
             JOIN {$table_st} st ON s2.id = st.string_id
             WHERE s2.value IN ({$placeholders})
               AND st.language = %s AND st.status = 10
             GROUP BY s2.value, st.language",
            $args
        ));

        // Build lookup map: source_value => translated_value
        $cache = array();
        foreach ($rows as $row) {
            $cache[$row->source_value] = $row->translated_value;
        }

        $remaining = array();
        foreach ($strings as $s) {
            if (isset($cache[$s['value']])) {
                // Reuse: save translation directly without calling LibreTranslate
                if (function_exists('icl_add_string_translation')) {
                    icl_add_string_translation((int) $s['id'], $wpml_target, $cache[$s['value']], ICL_TM_COMPLETE);
                }
            } else {
                $remaining[] = $s;
            }
        }

        return $remaining;
    }

    /**
     * Check if a WPML string is translatable.
     *
     * Skips URLs, numbers, template patterns, CSS values, and other
     * non-translatable content that page builders and plugins register.
     *
     * @param string $value   String value
     * @param string $context String context
     * @param string $name    String name
     * @return bool
     */
    private function is_string_translatable($value, $context, $name) {
        $val = trim($value);
        if (strlen($val) < 2) return false;

        // Skip gutenberg-* strings: Phase 1 (translate_post) already handles
        // Gutenberg content with proper SVG/CSS protection. Translating them
        // again via format=html corrupts HTML tags and attributes.
        if (strpos($context, 'gutenberg-') === 0) return false;

        // Skip WooCommerce URL endpoints (lost-password, edit-account, etc.)
        // These are registered via add_rewrite_endpoint() and must remain URL-safe.
        if ($context === 'WP Endpoints') return false;

        if (preg_match('/^https?:\/\//', $val)) return false;
        if (preg_match('/^[0-9.,\s%]+$/', $val)) return false;
        if (in_array($val, array('0', '1', 'true', 'false', 'yes', 'no'), true)) return false;
        // Template patterns (SEO plugins: %%post_title%%, %sitename%, etc.)
        if (preg_match('/^%%[a-z_]+%%(\s*%%[a-z_]+%%\s*)*$/i', $val)) return false;
        if (preg_match('/^%[a-z_]+%(\s*%[a-z_]+%\s*)*$/i', $val)) return false;
        if (filter_var($val, FILTER_VALIDATE_EMAIL)) return false;
        // CSS/config tokens
        if (preg_match('/^(#[0-9a-f]{3,8}|rgba?\(|left|right|center|top|bottom|none|auto|inherit|default)$/i', $val)) return false;
        // Single separator characters
        if (strlen($val) <= 2 && preg_match('/^[-|\/,.:;]$/', $val)) return false;
        // Must contain alphabetic characters
        if (!preg_match('/[a-zA-Z\p{L}]{2,}/u', $val)) return false;

        return true;
    }

    // ------------------------------------------------------------------
    // Bulk helpers
    // ------------------------------------------------------------------

    /**
     * Get posts that need translation for a given language.
     *
     * @param string $target_locale WP locale
     * @param string $post_type     Post type
     * @param int    $limit         Max results
     * @return array Array of post IDs
     */
    public function get_untranslated_posts($target_locale, $post_type = 'post', $limit = 50) {
        global $wpdb;

        $wpml_target = $this->detector->locale_to_wpml_code($target_locale);
        $source_lang = $this->detector->locale_to_wpml_code($this->detector->get_default_language());


        $attempts_key = self::POST_ATTEMPTS_META_PREFIX . $wpml_target;

        $results = $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->prefix}icl_translations t
                ON t.element_id = p.ID
                AND t.element_type = CONCAT('post_', p.post_type)
             WHERE p.post_type = %s
               AND p.post_status = 'publish'
               AND t.language_code = %s
               -- Does THIS translation group already have the target language?
               -- Asked through the outer row trid on purpose. The previous version
               -- built a list of element_ids that had a translation and excluded
               -- them with NOT IN, but element_id is only unique WITHIN an
               -- element_type: post 1, category 1, comment 1 and package_block 1 all
               -- coexist. The translated Uncategorized category (element_id 1) put 1
               -- into that exclusion list, so post 1 was invisible to discovery
               -- permanently and silently. Any post whose id collided with a
               -- translated term hit the same wall.
               AND NOT EXISTS (
                   SELECT 1 FROM {$wpdb->prefix}icl_translations tt
                   WHERE tt.trid = t.trid AND tt.language_code = %s
               )
               AND NOT EXISTS (
                   SELECT 1 FROM {$wpdb->postmeta} pmatt
                   WHERE pmatt.post_id = p.ID AND pmatt.meta_key = %s
                     AND CAST(pmatt.meta_value AS UNSIGNED) >= %d
               )
             ORDER BY p.ID ASC
             LIMIT %d",
            $post_type,
            $source_lang,
            $wpml_target,
            $attempts_key,
            self::MAX_POST_ATTEMPTS,
            $limit
        ));

        return $results ?: array();
    }

    /**
     * Get source posts whose WPML translation exists but was never
     * translated by Transleti (no _transleti_translated meta on the
     * translated post). This catches posts duplicated by WPML before
     * Transleti was active or before any cron run.
     *
     * @param string $target_locale WP locale
     * @param string $post_type     Post type
     * @param int    $limit         Max results
     * @return array Array of source post IDs
     */
    public function get_duplicated_untranslated_posts($target_locale, $post_type = 'post', $limit = 50) {
        global $wpdb;

        $wpml_target = $this->detector->locale_to_wpml_code($target_locale);
        $source_lang = $this->detector->locale_to_wpml_code($this->detector->get_default_language());


        $attempts_key = self::POST_ATTEMPTS_META_PREFIX . $wpml_target;

        $results = $wpdb->get_col($wpdb->prepare(
            "SELECT p_orig.ID
             FROM {$wpdb->prefix}icl_translations t_orig
             INNER JOIN {$wpdb->prefix}icl_translations t_trans
                ON t_trans.trid = t_orig.trid AND t_trans.element_type = t_orig.element_type AND t_trans.language_code = %s
             INNER JOIN {$wpdb->posts} p_orig
                ON p_orig.ID = t_orig.element_id AND p_orig.post_status = 'publish'
             INNER JOIN {$wpdb->posts} p_trans
                ON p_trans.ID = t_trans.element_id AND p_trans.post_status = 'publish'
             LEFT JOIN {$wpdb->postmeta} pm
                ON pm.post_id = p_trans.ID AND pm.meta_key = '_transleti_translated'
             WHERE t_orig.language_code = %s
               AND t_orig.element_type = CONCAT('post_', p_orig.post_type)
               AND p_orig.post_type = %s
               AND pm.meta_id IS NULL
               AND NOT EXISTS (
                   SELECT 1 FROM {$wpdb->postmeta} pmatt
                   WHERE pmatt.post_id = p_orig.ID AND pmatt.meta_key = %s
                     AND CAST(pmatt.meta_value AS UNSIGNED) >= %d
               )
             ORDER BY p_orig.ID ASC
             LIMIT %d",
            $wpml_target,
            $source_lang,
            $post_type,
            $attempts_key,
            self::MAX_POST_ATTEMPTS,
            $limit
        ));

        return $results ?: array();
    }

    /**
     * Count untranslated posts per language.
     *
     * @param string $post_type
     * @return array ['es_ES' => 42, ...]
     */
    public function count_untranslated($post_type = 'post') {
        $counts  = array();
        $targets = $this->detector->get_target_languages();

        foreach ($targets as $locale) {
            $counts[$locale] = count($this->get_untranslated_posts($locale, $post_type, PHP_INT_MAX));
        }

        return $counts;
    }

    // ------------------------------------------------------------------
    // Slug translation
    // ------------------------------------------------------------------

    /**
     * Translate the slug of a translated post.
     *
     * Takes the original post's slug, translates it via LibreTranslate,
     * sanitizes it, and updates the translated post's post_name.
     *
     * @param int    $original_post_id  Original (default-language) post ID
     * @param string $target_locale     WP locale, e.g. 'es_ES'
     * @return string|false             New slug or false on failure
     */
    public function translate_post_slug($original_post_id, $target_locale) {
        $original = get_post($original_post_id);
        if (!$original) {
            return false;
        }

        $wpml_target = $this->detector->locale_to_wpml_code($target_locale);
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
        $translated_id = apply_filters('wpml_object_id', $original_post_id, $original->post_type, false, $wpml_target);
        if (!$translated_id || $translated_id === $original_post_id) {
            return false;
        }

        $source_code = $this->detector->locale_to_libretranslate_code($this->detector->get_default_language());
        $target_code = $this->detector->locale_to_libretranslate_code($target_locale);

        if (Transleti_Core::keeps_original_slug($original->post_type)) {
            // Content type set to keep its address: same slug as the original
            // (WPML allows the same slug in different languages).
            $new_slug = $original->post_name;
        } else {
        // Translate the human-readable title (better results than translating the slug directly)
        $text_to_translate = $original->post_title;
        if (empty($text_to_translate)) {
            // Fallback: convert slug to readable text
            $text_to_translate = str_replace('-', ' ', $original->post_name);
        }

        $translated_text = $this->api->translate($text_to_translate, $source_code, $target_code);
        if ($translated_text === false || empty(trim($translated_text))) {
            return false;
        }

        $new_slug = sanitize_title($translated_text);
        }
        if (empty($new_slug)) {
            return false;
        }

        // If translation produces the same slug as original, still use it
        // (it removes the -2 suffix that WPML auto-generates)
        $translated_post = get_post($translated_id);
        if ($new_slug === $translated_post->post_name) {
            // Already correct — and mark it so, otherwise get_untranslated_slugs()
            // keeps matching this post (its slug still equals the original's, which
            // is exactly what that query looks for) and the batch re-translates the
            // same slugs on EVERY cron run, forever, burning one engine call each.
            // Keyed to the source slug so renaming the original re-opens it.
            update_post_meta($translated_id, self::SLUG_FINAL_META, md5($original->post_name));
            return false;
        }

        // Update the translated post's slug
        wp_update_post(array(
            'ID'        => $translated_id,
            'post_name' => $new_slug,
        ));

        // WordPress enforces unique slugs per post type, so if the translated slug
        // collides (typically with the source post — "linkedin" already taken) it
        // silently stores "linkedin-2". The discovery query treats a "-N" slug as
        // untranslated, so without this the same post is retried on every run,
        // forever. Accept what WordPress actually stored: if it is not what we
        // asked for, this is as good as it gets, so mark it final.
        clean_post_cache($translated_id);
        $stored = get_post_field('post_name', $translated_id);
        if ($stored !== $new_slug) {
            update_post_meta($translated_id, self::SLUG_FINAL_META, md5($original->post_name));
            transleti_log(sprintf(
                '[Transleti-WPML] Slug collision for #%d: wanted "%s", WordPress kept "%s" — marked final',
                $translated_id, $new_slug, $stored
            ));
        }

        return $new_slug;
    }

    /**
     * Get translated posts that have untranslated slugs.
     *
     * A slug is considered untranslated if it:
     * - Is identical to the original post's slug
     * - Ends with -2, -3, etc. (WPML/WP auto-generated suffix)
     * - Is the original slug with a numeric suffix
     *
     * @param string $target_locale WP locale
     * @param int    $limit         Max results
     * @return array Array of ['original_id' => int, 'translated_id' => int, 'original_slug' => string, 'translated_slug' => string, 'title' => string]
     */
    public function get_untranslated_slugs($target_locale, $limit = 50) {
        global $wpdb;

        $wpml_target = $this->detector->locale_to_wpml_code($target_locale);
        $source_lang = $this->detector->locale_to_wpml_code($this->detector->get_default_language());


        // Find translated posts whose slug matches the original or has -N suffix
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT
                p_orig.ID as original_id,
                p_trans.ID as translated_id,
                p_orig.post_name as original_slug,
                p_trans.post_name as translated_slug,
                p_orig.post_title as title
             FROM {$wpdb->prefix}icl_translations t_orig
             INNER JOIN {$wpdb->prefix}icl_translations t_trans
                ON t_trans.trid = t_orig.trid AND t_trans.element_type = t_orig.element_type
                AND t_trans.language_code = %s
             INNER JOIN {$wpdb->posts} p_orig
                ON p_orig.ID = t_orig.element_id
                AND p_orig.post_status = 'publish'
             INNER JOIN {$wpdb->posts} p_trans
                ON p_trans.ID = t_trans.element_id
                AND p_trans.post_status = 'publish'
             LEFT JOIN {$wpdb->postmeta} pm_final
                ON pm_final.post_id = p_trans.ID
                AND pm_final.meta_key = %s
             WHERE t_orig.language_code = %s
               AND t_orig.element_type LIKE %s
               AND (
                   p_trans.post_name = p_orig.post_name
                   OR p_trans.post_name REGEXP CONCAT('^', p_orig.post_name, '-[0-9]+$')
               )
               AND NOT ( pm_final.meta_value IS NOT NULL AND pm_final.meta_value = MD5(p_orig.post_name) )
             ORDER BY p_orig.ID ASC
             LIMIT %d",
            $wpml_target,
            self::SLUG_FINAL_META,
            $source_lang,
            $wpdb->esc_like("post_") . "%",
            $limit
        ));

        if (empty($rows)) {
            return array();
        }

        $results = array();
        foreach ($rows as $row) {
            $results[] = array(
                'original_id'     => (int) $row->original_id,
                'translated_id'   => (int) $row->translated_id,
                'original_slug'   => $row->original_slug,
                'translated_slug' => $row->translated_slug,
                'title'           => $row->title,
            );
        }

        return $results;
    }

    // ------------------------------------------------------------------
    // Taxonomy term translation (categories, tags, etc.)
    // ------------------------------------------------------------------

    /**
     * Taxonomies to skip (internal, handled elsewhere, or should not be translated).
     */
    private static $skip_taxonomies = array(
        'nav_menu', 'translation_priority', 'product_visibility',
        'product_type', 'wp_theme', 'link_category', 'post_format',
    );

    /**
     * Get taxonomy terms that need translation for a target language.
     *
     * Returns terms that either:
     * - Have no translation entry in icl_translations for the target language
     * - Have a translation but its slug is still identical to the English original
     *
     * @param string $target_locale WP locale
     * @param int    $limit         Max results
     * @return array Array of ['original_term_id', 'translated_term_id', 'taxonomy', 'original_name', 'original_slug']
     */
    public function get_untranslated_taxonomy_terms($target_locale, $limit = 50) {
        global $wpdb;

        $wpml_target = $this->detector->locale_to_wpml_code($target_locale);
        $source_lang = $this->detector->locale_to_wpml_code($this->detector->get_default_language());

        $results = array();

        // Get all public taxonomies (skip internal ones)
        $taxonomies = get_taxonomies(array('public' => true), 'names');
        foreach (self::$skip_taxonomies as $skip) {
            unset($taxonomies[$skip]);
        }

        foreach ($taxonomies as $taxonomy) {
            $element_type = 'tax_' . $taxonomy;

            // Case A: Terms with NO translation for target language
            $no_translation = $wpdb->get_results($wpdb->prepare(
                "SELECT t_orig.element_id AS original_term_id,
                        term.name AS original_name,
                        term.slug AS original_slug
                 FROM {$wpdb->prefix}icl_translations t_orig
                 INNER JOIN {$wpdb->terms} term ON term.term_id = t_orig.element_id
                 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = term.term_id AND tt.taxonomy = %s
                 LEFT JOIN {$wpdb->prefix}icl_translations t_trans
                    ON t_trans.trid = t_orig.trid AND t_trans.element_type = t_orig.element_type
                    AND t_trans.language_code = %s
                 WHERE t_orig.language_code = %s
                   AND t_orig.element_type = %s
                   AND t_trans.element_id IS NULL
                 ORDER BY term.term_id ASC
                 LIMIT %d",
                $taxonomy,
                $wpml_target,
                $source_lang,
                $element_type,
                $limit - count($results)
            ));

            foreach ($no_translation as $row) {
                $results[] = array(
                    'original_term_id'  => (int) $row->original_term_id,
                    'translated_term_id' => null,
                    'taxonomy'          => $taxonomy,
                    'original_name'     => $row->original_name,
                    'original_slug'     => $row->original_slug,
                );
            }

            // Case B: Terms with translation but untranslated slug
            $untranslated_slug = $wpdb->get_results($wpdb->prepare(
                "SELECT t_orig.element_id AS original_term_id,
                        t_trans.element_id AS translated_term_id,
                        term_orig.name AS original_name,
                        term_orig.slug AS original_slug,
                        term_trans.name AS translated_name,
                        term_trans.slug AS translated_slug
                 FROM {$wpdb->prefix}icl_translations t_orig
                 INNER JOIN {$wpdb->terms} term_orig ON term_orig.term_id = t_orig.element_id
                 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = term_orig.term_id AND tt.taxonomy = %s
                 INNER JOIN {$wpdb->prefix}icl_translations t_trans
                    ON t_trans.trid = t_orig.trid AND t_trans.element_type = t_orig.element_type
                    AND t_trans.language_code = %s
                 INNER JOIN {$wpdb->terms} term_trans ON term_trans.term_id = t_trans.element_id
                 LEFT JOIN {$wpdb->termmeta} tm_fin
                    ON tm_fin.term_id = t_trans.element_id
                    AND tm_fin.meta_key = %s
                 WHERE t_orig.language_code = %s
                   AND t_orig.element_type = %s
                   AND (
                       term_trans.slug = term_orig.slug
                       OR term_trans.slug REGEXP CONCAT('^', term_orig.slug, '-[0-9]+$')
                       OR term_trans.name = term_orig.name
                   )
                   AND NOT ( tm_fin.meta_value IS NOT NULL AND tm_fin.meta_value = MD5(term_orig.name) )
                 ORDER BY term_orig.term_id ASC
                 LIMIT %d",
                $taxonomy,
                self::TERM_FINALIZED_META,
                $wpml_target,
                $source_lang,
                $element_type,
                $limit - count($results)
            ));

            foreach ($untranslated_slug as $row) {
                $results[] = array(
                    'original_term_id'   => (int) $row->original_term_id,
                    'translated_term_id' => (int) $row->translated_term_id,
                    'taxonomy'           => $taxonomy,
                    'original_name'      => $row->original_name,
                    'original_slug'      => $row->original_slug,
                );
            }

            if (count($results) >= $limit) {
                break;
            }
        }

        return $results;
    }

    /**
     * Translate a taxonomy term for a target language.
     *
     * If the translated term doesn't exist, creates it and registers it
     * in WPML's icl_translations table. If it exists, updates name + slug.
     *
     * @param int    $original_term_id Original (default-language) term ID
     * @param string $taxonomy         Taxonomy name (category, post_tag, etc.)
     * @param string $target_locale    WP locale, e.g. 'es_ES'
     * @return int|false               Translated term ID or false on failure
     */
    public function translate_taxonomy_term($original_term_id, $taxonomy, $target_locale) {
        global $wpdb;

        $original_term = get_term($original_term_id, $taxonomy);
        if (!$original_term || is_wp_error($original_term)) {
            return false;
        }

        $wpml_target = $this->detector->locale_to_wpml_code($target_locale);
        $source_lang = $this->detector->locale_to_wpml_code($this->detector->get_default_language());
        $source_code = $this->detector->locale_to_libretranslate_code($this->detector->get_default_language());
        $target_code = $this->detector->locale_to_libretranslate_code($target_locale);

        // Translate the term name
        $translated_name = $this->api->translate($original_term->name, $source_code, $target_code);
        if ($translated_name === false || empty(trim($translated_name))) {
            return false;
        }

        // Generate translated slug from translated name
        $translated_slug = sanitize_title($translated_name);
        if (empty($translated_slug)) {
            $translated_slug = sanitize_title($original_term->name);
        }

        // Check if translated term already exists
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
        $existing_id = apply_filters('wpml_object_id', $original_term_id, $taxonomy, false, $wpml_target);

        if ($existing_id && $existing_id !== $original_term_id) {
            // Translation exists — update ONLY its visible name, via a direct query.
            // Going through wp_update_term triggers core's global per-taxonomy
            // slug-uniqueness check (and WCML's slug-from-name sync), which errors
            // because WPML lets a translated term share the source slug. WPML/WCML
            // manage translated term slugs on their own, so here we only need the
            // translated name — bypassing the slug machinery avoids the collision
            // that was leaving every WooCommerce category/tag untranslated.
            if ($translated_name !== $original_term->name) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $wpdb->update(
                    $wpdb->terms,
                    array('name' => $translated_name),
                    array('term_id' => (int) $existing_id)
                );
                clean_term_cache((int) $existing_id, $taxonomy);
                // Real translation landed — clear any give-up bookkeeping so a
                // later source rename can be retranslated cleanly.
                delete_term_meta((int) $existing_id, self::TERM_ATTEMPTS_META);
                delete_term_meta((int) $existing_id, self::TERM_FINALIZED_META);
            } else {
                // LibreTranslate returned the same text as the source. Count the
                // attempt; after MAX_TERM_SAME_ATTEMPTS, stamp the term as final
                // (keyed to the source name so a rename re-opens it) so the batch
                // stops re-picking it every minute. See MAX_TERM_SAME_ATTEMPTS.
                $attempts = (int) get_term_meta((int) $existing_id, self::TERM_ATTEMPTS_META, true) + 1;
                if ($attempts >= self::MAX_TERM_SAME_ATTEMPTS) {
                    update_term_meta((int) $existing_id, self::TERM_FINALIZED_META, md5($original_term->name));
                    delete_term_meta((int) $existing_id, self::TERM_ATTEMPTS_META);
                } else {
                    update_term_meta((int) $existing_id, self::TERM_ATTEMPTS_META, $attempts);
                }
            }

            return $existing_id;
        }

        // Translation doesn't exist — create new term
        // Switch language context for WPML
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
        do_action('wpml_switch_language', $wpml_target);

        $result = wp_insert_term($translated_name, $taxonomy, array(
            'slug' => $translated_slug,
        ));

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
        do_action('wpml_switch_language', $source_lang);

        if (is_wp_error($result)) {
            // Term might already exist with this name/slug — try to find it
            $existing = get_term_by('slug', $translated_slug, $taxonomy);
            if (!$existing) {
                $existing = get_term_by('name', $translated_name, $taxonomy);
            }
            if ($existing) {
                $new_term_id = $existing->term_id;
            } else {
                return false;
            }
        } else {
            $new_term_id = $result['term_id'];
        }

        // If the new term is the same as the original, don't create a self-reference
        if ((int) $new_term_id === (int) $original_term_id) {
            return false;
        }

        // Register in WPML's icl_translations table
        $element_type = 'tax_' . $taxonomy;
        $trid = $wpdb->get_var($wpdb->prepare(
            "SELECT trid FROM {$wpdb->prefix}icl_translations
             WHERE element_id = %d AND element_type = %s",
            $original_term_id, $element_type
        ));

        if (!$trid) {
            // Original term not registered in WPML — register it first
            $max_trid = (int) $wpdb->get_var("SELECT MAX(trid) FROM {$wpdb->prefix}icl_translations");
            $trid = $max_trid + 1;
            $wpdb->insert(
                $wpdb->prefix . 'icl_translations',
                array(
                    'element_id'           => $original_term_id,
                    'element_type'         => $element_type,
                    'trid'                 => $trid,
                    'language_code'        => $source_lang,
                    'source_language_code' => null,
                ),
                array('%d', '%s', '%d', '%s', null)
            );
        }

        // Remove any auto-created WPML record for the new term
        $wpdb->delete(
            $wpdb->prefix . 'icl_translations',
            array('element_id' => $new_term_id, 'element_type' => $element_type),
            array('%d', '%s')
        );

        // Remove any duplicate for this trid+language
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->prefix}icl_translations
             WHERE trid = %d AND element_type = %s AND language_code = %s AND element_id != %d",
            $trid, $element_type, $wpml_target, $new_term_id
        ));

        // Insert the translation record
        $wpdb->insert(
            $wpdb->prefix . 'icl_translations',
            array(
                'element_id'           => $new_term_id,
                'element_type'         => $element_type,
                'trid'                 => $trid,
                'language_code'        => $wpml_target,
                'source_language_code' => $source_lang,
            ),
            array('%d', '%s', '%d', '%s', '%s')
        );

        // Copy term description if present
        if (!empty($original_term->description)) {
            $translated_desc = $this->api->translate($original_term->description, $source_code, $target_code);
            if ($translated_desc !== false) {
                wp_update_term($new_term_id, $taxonomy, array(
                    'description' => $translated_desc,
                ));
            }
        }

        return $new_term_id;
    }

    // ------------------------------------------------------------------
    // Post title translation
    // ------------------------------------------------------------------

    /**
     * Translate the title of an already-translated post.
     *
     * Used to fix translated posts that were duplicated by WPML without
     * translating the post_title field (common with WPML's auto-duplicate
     * feature or posts created before the translator was active).
     *
     * @param int    $original_post_id Original (default-language) post ID
     * @param string $target_locale    WP locale, e.g. 'es_ES'
     * @return string|false            Translated title or false on failure
     */
    public function translate_post_title($original_post_id, $target_locale) {
        $original = get_post($original_post_id);
        if (!$original || empty($original->post_title)) {
            return false;
        }

        $wpml_target   = $this->detector->locale_to_wpml_code($target_locale);
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
        $translated_id = apply_filters('wpml_object_id', $original_post_id, $original->post_type, false, $wpml_target);
        if (!$translated_id || $translated_id === $original_post_id) {
            return false;
        }

        $source_code = $this->detector->locale_to_libretranslate_code($this->detector->get_default_language());
        $target_code = $this->detector->locale_to_libretranslate_code($target_locale);
        $translated_post = get_post($translated_id);
        $updated = false;

        // --- Title ---
        $translated_title = $this->api->translate($original->post_title, $source_code, $target_code);
        if ($translated_title !== false && !empty(trim($translated_title))) {
            $translated_title = wp_specialchars_decode($translated_title, ENT_QUOTES);
            if ($translated_title !== $original->post_title) {
                wp_update_post(array(
                    'ID'         => $translated_id,
                    'post_title' => $translated_title,
                ));
                $updated = true;
            }
        }

        // --- Excerpt ---
        if (!empty($original->post_excerpt) && $translated_post
            && $translated_post->post_excerpt === $original->post_excerpt) {
            $translated_excerpt = $this->api->translate($original->post_excerpt, $source_code, $target_code);
            if ($translated_excerpt !== false && !empty(trim($translated_excerpt))) {
                $translated_excerpt = wp_specialchars_decode($translated_excerpt, ENT_QUOTES);
                if ($translated_excerpt !== $original->post_excerpt) {
                    wp_update_post(array(
                        'ID'           => $translated_id,
                        'post_excerpt' => $translated_excerpt,
                    ));
                    $updated = true;
                }
            }
        }

        // --- SEO meta fields ---
        $seo_meta = $this->get_seo_meta_fields($original_post_id);
        foreach ($seo_meta as $meta_key => $orig_value) {
            $current = get_post_meta($translated_id, $meta_key, true);
            // Translate if the translation still has the English value OR is empty
            // (empty = WPML duplicated without SEO, or global template not yet applied)
            if (!empty($current) && $current !== $orig_value) {
                continue;
            }
            $translated_meta = $this->api->translate($orig_value, $source_code, $target_code);
            if ($translated_meta !== false && !empty(trim($translated_meta))) {
                $translated_meta = wp_specialchars_decode($translated_meta, ENT_QUOTES);
                if ($translated_meta !== $orig_value) {
                    update_post_meta($translated_id, $meta_key, $translated_meta);
                    $updated = true;
                }
            }
        }

        // Mark as processed (both title and SEO passes)
        update_post_meta($translated_id, '_transleti_title_checked', $wpml_target);
        update_post_meta($translated_id, '_transleti_seo_checked', $wpml_target);

        return $updated ? ($translated_title ?: true) : false;
    }

    /**
     * Get translated posts that have untranslated titles.
     *
     * A title is considered untranslated if it is identical to the
     * original post's title.
     *
     * @param string $target_locale WP locale
     * @param int    $limit         Max results
     * @return array Array of ['original_id' => int, 'translated_id' => int, 'title' => string]
     */
    public function get_untranslated_titles($target_locale, $limit = 50) {
        global $wpdb;

        $wpml_target = $this->detector->locale_to_wpml_code($target_locale);
        $source_lang = $this->detector->locale_to_wpml_code($this->detector->get_default_language());

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT
                p_orig.ID as original_id,
                p_trans.ID as translated_id,
                p_orig.post_title as title
             FROM {$wpdb->prefix}icl_translations t_orig
             INNER JOIN {$wpdb->prefix}icl_translations t_trans
                ON t_trans.trid = t_orig.trid AND t_trans.element_type = t_orig.element_type
                AND t_trans.language_code = %s
             INNER JOIN {$wpdb->posts} p_orig
                ON p_orig.ID = t_orig.element_id
                AND p_orig.post_status = 'publish'
             INNER JOIN {$wpdb->posts} p_trans
                ON p_trans.ID = t_trans.element_id
                AND p_trans.post_status = 'publish'
             LEFT JOIN {$wpdb->postmeta} pm
                ON pm.post_id = p_trans.ID
                AND pm.meta_key = '_transleti_title_checked'
             WHERE t_orig.language_code = %s
               AND t_orig.element_type LIKE %s
               AND p_trans.post_title = p_orig.post_title
               AND LENGTH(p_orig.post_title) > 0
               AND pm.meta_id IS NULL
             ORDER BY p_orig.ID ASC
             LIMIT %d",
            $wpml_target,
            $source_lang,
            $wpdb->esc_like("post_") . "%",
            $limit
        ));

        if (empty($rows)) {
            return array();
        }

        $results = array();
        foreach ($rows as $row) {
            $results[] = array(
                'original_id'   => (int) $row->original_id,
                'translated_id' => (int) $row->translated_id,
                'title'         => $row->title,
            );
        }

        return $results;
    }

    // ------------------------------------------------------------------
    // SEO meta translation (Phase 6 catch-all)
    // ------------------------------------------------------------------

    /**
     * Find translated posts with untranslated SEO meta fields.
     *
     * Returns posts where the translated post's SEO meta description or
     * title is identical to the original English value. Excludes posts
     * already processed by the title checker.
     *
     * @param string $target_locale WP locale
     * @param int    $limit         Max results
     * @return array Array of ['original_id' => int, 'translated_id' => int]
     */
    public function get_posts_with_untranslated_seo($target_locale, $limit = 20) {
        global $wpdb;

        $wpml_target = $this->detector->locale_to_wpml_code($target_locale);
        $source_lang = $this->detector->locale_to_wpml_code($this->detector->get_default_language());

        // Get all translated post pairs for this language
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT p_orig.ID as original_id, p_trans.ID as translated_id
             FROM {$wpdb->prefix}icl_translations t_orig
             INNER JOIN {$wpdb->prefix}icl_translations t_trans
                ON t_trans.trid = t_orig.trid AND t_trans.element_type = t_orig.element_type AND t_trans.language_code = %s
             INNER JOIN {$wpdb->posts} p_orig
                ON p_orig.ID = t_orig.element_id AND p_orig.post_status = 'publish'
             INNER JOIN {$wpdb->posts} p_trans
                ON p_trans.ID = t_trans.element_id AND p_trans.post_status = 'publish'
             LEFT JOIN {$wpdb->postmeta} pm
                ON pm.post_id = p_trans.ID AND pm.meta_key = '_transleti_seo_checked'
             WHERE t_orig.language_code = %s
               AND t_orig.element_type LIKE %s
               AND pm.meta_id IS NULL
             ORDER BY p_orig.ID ASC
             LIMIT %d",
            $wpml_target,
            $source_lang,
            $wpdb->esc_like("post_") . "%",
            $limit * 3
        ));

        $results = array();
        $all_seo_keys = array_merge(self::$seo_title_keys, self::$seo_desc_keys);
        $front_page_id = (int) get_option('page_on_front');

        foreach ($rows as $row) {
            // For the front page, get_seo_meta_fields() may auto-populate from
            // global SEO settings. Call it once to ensure source meta is set.
            if ((int) $row->original_id === $front_page_id) {
                $seo_fields = $this->get_seo_meta_fields($row->original_id);
                foreach ($seo_fields as $key => $orig_val) {
                    $trans_val = get_post_meta($row->translated_id, $key, true);
                    // Needs translation if translation is empty or same as English
                    if (empty($trans_val) || $trans_val === $orig_val) {
                        $results[] = array(
                            'original_id'   => (int) $row->original_id,
                            'translated_id' => (int) $row->translated_id,
                        );
                        break;
                    }
                }
            } else {
                foreach ($all_seo_keys as $key) {
                    $orig_val  = get_post_meta($row->original_id, $key, true);
                    $trans_val = get_post_meta($row->translated_id, $key, true);
                    // Needs translation if source has value and translation matches or is empty
                    if (!empty($orig_val)
                        && !$this->is_seo_template($key, $orig_val)
                        && (empty($trans_val) || $trans_val === $orig_val)) {
                        $results[] = array(
                            'original_id'   => (int) $row->original_id,
                            'translated_id' => (int) $row->translated_id,
                        );
                        break; // One untranslated SEO field is enough to include this post
                    }
                }
            }
            if (count($results) >= $limit) {
                break;
            }
        }

        return $results;
    }

    /**
     * SEO meta keys to translate, in priority order.
     * Supports SEOPress, Yoast, AIOSEO, and RankMath.
     */
    private static $seo_title_keys = array(
        '_seopress_titles_title',   // SEOPress
        '_yoast_wpseo_title',       // Yoast
        'rank_math_title',          // RankMath
        '_aioseo_title',            // AIOSEO
    );

    private static $seo_desc_keys = array(
        '_seopress_titles_desc',    // SEOPress
        '_yoast_wpseo_metadesc',    // Yoast
        'rank_math_description',    // RankMath
        '_aioseo_description',      // AIOSEO
    );

    /**
     * Get SEO meta fields that have custom values and need translation.
     *
     * Skips template patterns like %%post_title%% or %title% that are
     * dynamically resolved by the SEO plugin (no need to translate those).
     *
     * If the post has no per-post SEO meta but is the front page, falls back
     * to the global SEO plugin homepage template (e.g. SEOPress, Yoast).
     * When a global value is found, it is saved as per-post meta on the
     * source post so that subsequent runs use the standard per-post flow.
     *
     * @param int $post_id Original post ID
     * @return array  meta_key => value (only non-empty, non-template values)
     */
    private function get_seo_meta_fields($post_id) {
        $fields = array();

        foreach (array_merge(self::$seo_title_keys, self::$seo_desc_keys) as $key) {
            $value = get_post_meta($post_id, $key, true);
            if (empty($value)) {
                continue;
            }
            // Skip SEO templates — resolved at runtime by the SEO plugin.
            // SEOPress/Yoast: %%var%%, RankMath: %var%, AIOSEO: #tag_name
            if ($this->is_seo_template($key, $value)) {
                continue;
            }
            $fields[$key] = $value;
        }

        // If no per-post SEO fields found, check global SEO plugin settings
        // for the front page (homepage). Global templates with actual text
        // need translation but are not stored as post meta by default.
        if (empty($fields) && (int) get_option('page_on_front') === (int) $post_id) {
            $global_fields = $this->get_global_homepage_seo();
            foreach ($global_fields as $key => $value) {
                // Save to source post meta so standard flow handles future runs
                update_post_meta($post_id, $key, $value);
                $fields[$key] = $value;
            }
        }

        return $fields;
    }

    /**
     * Check if a SEO meta value is a template (not translatable text).
     *
     * @param string $meta_key The post meta key (e.g. _seopress_titles_desc)
     * @param string $value    The meta value
     * @return bool True if the value contains template variables
     */
    private function is_seo_template($meta_key, $value) {
        // SEOPress (%%var%%) and Yoast (%%var%%)
        if (preg_match('/%%[a-z_]+%%/', $value)) {
            return true;
        }
        // RankMath (%var%) — single percent wrapping a word
        if (preg_match('/%[a-z_]+%/', $value)) {
            return true;
        }
        // AIOSEO (#tag_name) — only check on AIOSEO-specific meta keys
        if (strpos($meta_key, '_aioseo_') === 0 && preg_match('/#[a-z_]+/', $value)) {
            return true;
        }
        return false;
    }

    /**
     * Get translatable SEO fields from global SEO plugin homepage settings.
     *
     * Checks SEOPress, Yoast, RankMath, and AIOSEO global options for the
     * homepage title/description. Returns only fields with actual text
     * (skips template variables).
     *
     * Template variable syntax per plugin:
     *   SEOPress / Yoast: %%variable%%
     *   RankMath:         %variable%
     *   AIOSEO:           #variable
     *
     * @return array meta_key => value
     */
    private function get_global_homepage_seo() {
        $fields = array();

        // Pattern that matches SEOPress/Yoast (%%var%%) and RankMath (%var%)
        $pct_pattern = '/%%[a-z_]+%%|%[a-z_]+%/';
        // Pattern that matches AIOSEO (#tag_name)
        $hash_pattern = '/#[a-z_]+/';

        // SEOPress
        $sp = get_option('seopress_titles_option_name');
        if ($sp) {
            if (!empty($sp['seopress_titles_home_site_title'])
                && !preg_match($pct_pattern, $sp['seopress_titles_home_site_title'])) {
                $fields['_seopress_titles_title'] = $sp['seopress_titles_home_site_title'];
            }
            if (!empty($sp['seopress_titles_home_site_desc'])
                && !preg_match($pct_pattern, $sp['seopress_titles_home_site_desc'])) {
                $fields['_seopress_titles_desc'] = $sp['seopress_titles_home_site_desc'];
            }
        }

        // Yoast SEO
        if (empty($fields)) {
            $yoast = get_option('wpseo_titles');
            if ($yoast) {
                if (!empty($yoast['title-home-wpseo'])
                    && !preg_match($pct_pattern, $yoast['title-home-wpseo'])) {
                    $fields['_yoast_wpseo_title'] = $yoast['title-home-wpseo'];
                }
                if (!empty($yoast['metadesc-home-wpseo'])
                    && !preg_match($pct_pattern, $yoast['metadesc-home-wpseo'])) {
                    $fields['_yoast_wpseo_metadesc'] = $yoast['metadesc-home-wpseo'];
                }
            }
        }

        // RankMath (uses %var% — single percent)
        if (empty($fields)) {
            $rm = get_option('rank-math-options-titles');
            if ($rm) {
                if (!empty($rm['homepage_title'])
                    && !preg_match($pct_pattern, $rm['homepage_title'])) {
                    $fields['rank_math_title'] = $rm['homepage_title'];
                }
                if (!empty($rm['homepage_description'])
                    && !preg_match($pct_pattern, $rm['homepage_description'])) {
                    $fields['rank_math_description'] = $rm['homepage_description'];
                }
            }
        }

        // AIOSEO (JSON option, uses #tag_name)
        if (empty($fields)) {
            $aioseo = get_option('aioseo_options');
            if (is_string($aioseo)) {
                $aioseo = json_decode($aioseo, true);
            }
            if (is_array($aioseo) && !empty($aioseo['searchAppearance']['global'])) {
                $g = $aioseo['searchAppearance']['global'];
                if (!empty($g['siteTitle'])
                    && !preg_match($hash_pattern, $g['siteTitle'])) {
                    $fields['_aioseo_title'] = $g['siteTitle'];
                }
                if (!empty($g['metaDescription'])
                    && !preg_match($hash_pattern, $g['metaDescription'])) {
                    $fields['_aioseo_description'] = $g['metaDescription'];
                }
            }
        }

        return $fields;
    }

    // ------------------------------------------------------------------
    // Test
    // ------------------------------------------------------------------

    /**
     * @return array ['error' => bool, 'message' => string]
     */
    public function test_connection() {
        return $this->api->test_connection();
    }

    // ------------------------------------------------------------------
    // Long text translation (chunking)
    // ------------------------------------------------------------------

    /**
     * Translate long text by splitting into chunks.
     *
     * @param string $text   Full text (may be HTML)
     * @param string $source 2-letter source lang
     * @param string $target 2-letter target lang
     * @param string $format 'text' or 'html'
     * @return string|false
     */

    /**
     * Translate a short text (title, excerpt) with retry strategies.
     *
     * LibreTranslate often returns title-case or short phrases unchanged
     * (e.g. "Home" → "Home", "Blog Header" → "Blog Header"). This method
     * applies normalization strategies when the first attempt returns the
     * same text:
     *   1. Lowercase + add period → translate → restore casing
     *   2. Wrap in sentence context → translate → extract
     *
     * @param string $text   Short text to translate
     * @param string $source 2-letter source lang code
     * @param string $target 2-letter target lang code
     * @return string|false  Translated text or false on failure
     */
    private function translate_short_text($text, $source, $target) {
        // First try: normal translation
        $result = $this->api->translate($text, $source, $target);
        if ($result === false) {
            return false;
        }

        // Decode HTML entities
        $result = wp_specialchars_decode($result, ENT_QUOTES);

        // Check if translation is actually different
        if (mb_strtolower(trim($result)) !== mb_strtolower(trim($text))) {
            return $result;
        }

        // Strategy 1: Lowercase + add period to trigger sentence-mode translation
        $normalized = mb_strtolower($text) . '.';
        $retry1 = $this->api->translate($normalized, $source, $target);
        if ($retry1 !== false) {
            $retry1 = wp_specialchars_decode($retry1, ENT_QUOTES);
            $retry1 = rtrim($retry1, '.');
            // Capitalize first letter to match title format
            $retry1 = mb_strtoupper(mb_substr($retry1, 0, 1)) . mb_substr($retry1, 1);
            if (mb_strtolower(trim($retry1)) !== mb_strtolower(trim($text))) {
                return $retry1;
            }
        }

        // Strategy 2: Wrap in sentence context for better translation
        $context = "The title is: $text";
        $retry2 = $this->api->translate($context, $source, $target);
        if ($retry2 !== false) {
            $retry2 = wp_specialchars_decode($retry2, ENT_QUOTES);
            // Try to extract the translated title after the colon
            if (preg_match('/:\s*(.+)$/u', $retry2, $match)) {
                $extracted = trim($match[1]);
                if (!empty($extracted) && mb_strtolower($extracted) !== mb_strtolower($text)) {
                    return $extracted;
                }
            }
        }

        // All strategies failed — LT genuinely can't translate this differently
        return $result;
    }

    /**
     * Translate classic HTML content by extracting text segments,
     * translating them individually, and reconstructing the HTML.
     *
     * This avoids sending raw HTML to LibreTranslate which corrupts tags
     * (e.g., <li> becomes "■li", <h2> becomes "> > >").
     *
     * @param string $html   HTML content.
     * @param string $source Source language code.
     * @param string $target Target language code.
     * @return string|false  Translated HTML or false on failure.
     */
    private function translate_classic_html($html, $source, $target) {
        if (empty(trim($html))) {
            return $html;
        }

        // Split HTML into tags and text segments
        // This regex captures HTML tags as delimiters, keeping them in the result
        $parts = preg_split('/(<[^>]+>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);

        if (empty($parts)) {
            return $this->api->translate($html, $source, $target);
        }

        // Separate text segments from tags
        $text_segments = array();
        $text_indices  = array();

        foreach ($parts as $i => $part) {
            // Skip HTML tags and whitespace-only segments
            if (preg_match('/^<[^>]+>$/', $part) || trim($part) === '') {
                continue;
            }
            $text_segments[] = $part;
            $text_indices[]  = $i;
        }

        if (empty($text_segments)) {
            return $html; // No text to translate
        }

        // Translate all text segments in batch
        $translated = $this->api->translate_batch($text_segments, $source, $target);
        if ($translated === false) {
            transleti_log('[Transleti-WPML] translate_classic_html batch failed, trying individually');
            // Fallback: translate one by one
            $translated = array();
            foreach ($text_segments as $seg) {
                $result = $this->api->translate(trim($seg), $source, $target);
                $translated[] = ($result !== false) ? $result : $seg;
            }
        }

        // Reconstruct: replace text segments with translations, keep tags intact
        foreach ($text_indices as $j => $part_index) {
            if (isset($translated[$j])) {
                // Preserve leading/trailing whitespace from original
                $original = $parts[$part_index];
                $leading  = '';
                $trailing = '';
                if (preg_match('/^(\s+)/', $original, $m)) {
                    $leading = $m[1];
                }
                if (preg_match('/(\s+)$/', $original, $m)) {
                    $trailing = $m[1];
                }
                $parts[$part_index] = $leading . trim($translated[$j]) . $trailing;
            }
        }

        return implode('', $parts);
    }

    private function translate_long_text($text, $source, $target, $format = 'text') {
        if (strlen($text) <= self::CHUNK_MAX_CHARS) {
            return $this->api->translate($text, $source, $target);
        }

        $parts = preg_split('/(\n\n|\r\n\r\n)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);

        $chunks = array();
        $current = '';

        foreach ($parts as $part) {
            if (strlen($current) + strlen($part) > self::CHUNK_MAX_CHARS && !empty($current)) {
                $chunks[] = $current;
                $current = $part;
            } else {
                $current .= $part;
            }
        }
        if (!empty($current)) {
            $chunks[] = $current;
        }

        $final_chunks = array();
        foreach ($chunks as $chunk) {
            if (strlen($chunk) <= self::CHUNK_MAX_CHARS) {
                $final_chunks[] = $chunk;
                continue;
            }
            // Try splitting by single newlines
            $lines = preg_split('/(\n|\r\n)/', $chunk, -1, PREG_SPLIT_DELIM_CAPTURE);
            $sub = '';
            foreach ($lines as $line) {
                if (strlen($sub) + strlen($line) > self::CHUNK_MAX_CHARS && !empty($sub)) {
                    $final_chunks[] = $sub;
                    $sub = $line;
                } else {
                    $sub .= $line;
                }
            }
            if (!empty($sub)) {
                $final_chunks[] = $sub;
            }
        }

        // Final pass: split oversized chunks on HTML block boundaries
        $safe_chunks = array();
        foreach ($final_chunks as $chunk) {
            if (strlen($chunk) <= self::CHUNK_MAX_CHARS) {
                $safe_chunks[] = $chunk;
                continue;
            }
            // Split after closing block tags
            $parts = preg_split('/(<\/(?:p|li|ul|ol|div|h[1-6]|tr|td|th|section|article|blockquote)>)/i', $chunk, -1, PREG_SPLIT_DELIM_CAPTURE);
            $sub = '';
            for ($j = 0; $j < count($parts); $j++) {
                $piece = $parts[$j];
                if (strlen($sub) + strlen($piece) > self::CHUNK_MAX_CHARS && !empty($sub)) {
                    $safe_chunks[] = $sub;
                    $sub = $piece;
                } else {
                    $sub .= $piece;
                }
            }
            if (!empty($sub)) {
                $safe_chunks[] = $sub;
            }
        }
        $final_chunks = $safe_chunks;

        $translated_parts = array();
        foreach ($final_chunks as $i => $chunk) {
            if (empty(trim($chunk))) {
                $translated_parts[] = $chunk;
                continue;
            }
            $result = $this->api->translate($chunk, $source, $target);
            if ($result === false) {
                transleti_log(sprintf(
                    '[Transleti-WPML] Chunk %d/%d failed (length: %d) - aborting text translation',
                    $i + 1, count($final_chunks), strlen($chunk)
                ));
                return false;
            }
            $translated_parts[] = $result;
        }

        return implode('', $translated_parts);
    }

    // ------------------------------------------------------------------
    // Elementor data translation
    // ------------------------------------------------------------------

    /**
     * Check if an Elementor setting key contains translatable text.
     *
     * Uses a blacklist approach: any string-valued key that passes the
     * filters is considered translatable. This works across all Elementor
     * addons (ElementsKit, Sassico, JetEngine, etc.) without needing
     * a hardcoded list of keys.
     *
     * @param string $key   Setting key name
     * @param string $value Setting value
     * @return bool
     */
    private function is_elementor_text_key($key, $value) {
        if (!is_string($value) || strlen($value) < 2) return false;

        // --- Key-level blacklist ---

        // Internal/private keys
        if ($key === '_id' || strpos($key, '__') === 0 || strpos($key, '_css') === 0) return false;
        if (strpos($key, '_element') === 0 || strpos($key, '_animation') === 0) return false;

        // Skip keys that end with config suffixes
        if (preg_match('/(_(typography|font_family|font_weight|font_size|shadow|radius|padding|margin|width|height|gap|size|color|border|hover|responsive|transition|position|display|opacity|overflow|rotate|offset|condition|dynamic|motion|sticky|entrance|iteration_count|direction|background|spacing|vertical|horizontal|style|icon|type|link|source|shape|transform|weight|speed|duration|delay|repeat|count|breakpoint|stretch|device))$/i', $key)) return false;

        // Skip keys that start with layout/CSS prefixes
        if (preg_match('/^(background_|border_|typography_|animation|parallax_|hide_|lazy_|show_image|carousel_|css_)/i', $key)) return false;

        // Skip known single-word config keys
        if (preg_match('/^(navigation|image_size|content_position|link_type|link_to|shape|height|color|align|icon_align|ekit_we_|ekit_tab_style|ekit_tab_header|ekit_tab_body|ekit_tab_title_background)$/i', $key)) return false;

        // Skip effect/animation keys from ElementsKit
        if (preg_match('/^ekit_we_/', $key)) return false;

        // --- Value-level checks ---

        $stripped = trim(wp_strip_all_tags($value));

        // Must carry real words. Counted over the whole string rather than as a
        // run of three letters: a phrase built from one- and two-letter words —
        // "Hi. I am a", "I do", "Yes we can" — has no such run and was being
        // discarded as if it were a code, leaving it in the source language.
        if (preg_match_all('/\p{L}/u', $stripped) < 3) return false;

        // Skip hex colors
        if (preg_match('/^#[0-9a-fA-F]{3,8}$/', $stripped)) return false;

        // Skip URLs
        if (preg_match('/^https?:\/\//', $stripped)) return false;

        // Skip Elementor template IDs / hashes
        if (preg_match('/^[0-9a-f]{5,}\*{3}/', $stripped)) return false;

        // Skip short values that are CSS/enum identifiers (not human text)
        if (strlen($stripped) <= 25 && preg_match('/^(left|right|center|top|bottom|none|yes|no|custom|classic|gradient|normal|reverse|solid|dashed|dotted|double|hidden|auto|inherit|unset|initial|block|inline|flex|grid|absolute|relative|fixed|static|horizontal|vertical|before_title|after_title|text_center|text_left|text_right|onscroll|mousemove|image|video|icon|button|slide|fade|cube|coverflow|flip|translateX|translateY|translateZ|rotateX|rotateY|rotateZ|scale|swing|bounce|flash|pulse|rubber|angle|min-height|max-width|ekit-fade|css|contain|cover)$/i', $stripped)) return false;

        // Skip font family names
        if (preg_match('/^(Roboto|Arial|Helvetica|Inter|Open Sans|Lato|Montserrat|Poppins|Nunito|Raleway|Ubuntu|Oswald|Merriweather|Playfair Display|Source Sans|PT Sans|Noto Sans|Work Sans|DM Sans|Josefin Sans|Barlow|Rubik|Fira Sans|Mukta|Karla|Libre Baskerville|Space Grotesk|Manrope|Plus Jakarta Sans)$/i', $stripped)) return false;

        return true;
    }

    /**
     * Drop Elementor's rendered caches for a post we just re-translated.
     *
     * Elementor keeps the finished HTML of every element in the
     * `_elementor_element_cache` meta and serves THAT instead of re-rendering
     * from `_elementor_data`. Writing new translations without clearing it means
     * the work is stored correctly and never appears: the page keeps showing the
     * previous translation for as long as the cache lives. It is only noticeable
     * on a SECOND pass — the first translation happens before any cache exists —
     * which is exactly the re-translation flow (content edited, or the premium
     * engine improving the home).
     *
     * The generated CSS file is dropped too: it is keyed by element ids and goes
     * stale the same way when the layout changes with the text.
     *
     * @param int $post_id Translated post.
     */
    /** Invalidate and immediately rebuild Elementor's caches. Shared with Polylang mode. */
    private function clear_elementor_cache($post_id) {
        Transleti_Core::refresh_elementor_cache((int) $post_id);
    }

    /**
     * Translate Elementor _elementor_data JSON.
     *
     * Walks the element tree, extracts all translatable text from widget
     * settings, batch-translates them, and applies translations back.
     * Also handles repeater fields (arrays of items within settings).
     *
     * @param string $json_data   Raw _elementor_data JSON string
     * @param string $source      2-letter source language
     * @param string $target      2-letter target language
     * @return string|false       Translated JSON string, or false on failure
     */
    private function translate_elementor_data($json_data, $source, $target) {
        $elements = json_decode($json_data, true);
        if (!is_array($elements)) {
            transleti_log('[Transleti-WPML] Elementor JSON decode failed');
            return false;
        }

        // Phase 1: Collect all translatable text segments
        $all_texts = array();
        $this->collect_elementor_texts($elements, $all_texts);

        if (empty($all_texts)) {
            return $json_data;
        }

        transleti_log('[Transleti-WPML] Elementor: ' . count($all_texts) . ' text segments to translate');

        // Phase 2: Batch translate
        $translated = $this->batch_translate_segments($all_texts, $source, $target);

        // Phase 3: Apply translations back
        $idx = 0;
        $this->apply_elementor_texts($elements, $translated, $idx);

        $result = wp_json_encode($elements, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($result === false) {
            transleti_log('[Transleti-WPML] Elementor JSON encode failed');
            return false;
        }

        return $result;
    }

    /**
     * Recursively collect translatable text from Elementor elements.
     *
     * @param array $elements    Elementor element tree
     * @param array &$all_texts  Flat list of text segments
     */
    private function collect_elementor_texts($elements, &$all_texts) {
        foreach ($elements as $element) {
            if (!empty($element['settings'])) {
                $this->collect_elementor_setting_texts($element['settings'], $all_texts);
            }
            if (!empty($element['elements'])) {
                $this->collect_elementor_texts($element['elements'], $all_texts);
            }
        }
    }

    /**
     * Collect translatable text from a single element's settings.
     * Handles both direct keys and repeater fields.
     */
    private function collect_elementor_setting_texts($settings, &$all_texts) {
        $keys = array_keys($settings);
        sort($keys);
        foreach ($keys as $key) {
            $val = $settings[$key];
            if (is_array($val)) {
                foreach ($val as $item) {
                    if (!is_array($item)) continue;
                    $this->collect_elementor_setting_texts($item, $all_texts);
                }
                continue;
            }
            if ($this->is_elementor_text_key($key, $val)) {
                $all_texts[] = $val;
            }
        }
    }

    /**
     * Recursively apply translated text back into Elementor elements.
     * Must traverse in the EXACT same order as collect_elementor_texts().
     *
     * @param array &$elements   Elementor element tree (modified in place)
     * @param array  $translated Flat list of translated segments
     * @param int   &$idx        Current position in $translated
     */
    private function apply_elementor_texts(&$elements, $translated, &$idx) {
        foreach ($elements as &$element) {
            if (!empty($element['settings'])) {
                $this->apply_elementor_setting_texts($element['settings'], $translated, $idx);
            }
            if (!empty($element['elements'])) {
                $this->apply_elementor_texts($element['elements'], $translated, $idx);
            }
        }
    }

    /**
     * Apply translated text to a single element's settings.
     */
    private function apply_elementor_setting_texts(&$settings, $translated, &$idx) {
        $keys = array_keys($settings);
        sort($keys);
        foreach ($keys as $key) {
            $val = $settings[$key];
            if (is_array($val)) {
                foreach ($settings[$key] as &$item) {
                    if (!is_array($item)) continue;
                    $this->apply_elementor_setting_texts($item, $translated, $idx);
                }
                continue;
            }
            if ($this->is_elementor_text_key($key, $val)) {
                if (isset($translated[$idx])) {
                    $settings[$key] = $translated[$idx];
                }
                $idx++;
            }
        }
    }

    // ------------------------------------------------------------------
    // Gutenberg block-aware translation
    // ------------------------------------------------------------------

    /**
     * Detect manually edited segments in an existing translated post.
     *
     * Compares the current translated content's text segments with the stored
     * auto-translated segments (_transleti_auto_segments). Segments that differ
     * were manually edited by the user and should be preserved during re-translation.
     *
     * @param int    $translated_id  ID of the existing translated post
     * @param string $source_content Source (original language) post_content — used to
     *                               collect segments in the same block order
     * @return array|null  Array of manual overrides keyed by segment index, or null
     */
    private function detect_manual_edits($translated_id, $source_content) {
        $stored_json = get_post_meta($translated_id, '_transleti_auto_segments', true);
        if (empty($stored_json)) {
            return null; // No stored segments — first translation or pre-upgrade
        }

        $stored_auto = json_decode($stored_json, true);
        if (!is_array($stored_auto) || empty($stored_auto)) {
            return null;
        }

        // Collect current text segments from the translated post
        $translated_post = get_post($translated_id);
        if (!$translated_post || empty($translated_post->post_content)) {
            return null;
        }

        if (!function_exists('parse_blocks')) {
            return null;
        }

        $current_blocks = parse_blocks($translated_post->post_content);
        $current_segments = array();
        $this->collect_text_segments($current_blocks, $current_segments);

        // Collect source (original) segments for reversion detection
        $source_blocks = parse_blocks($source_content);
        $source_segments = array();
        $this->collect_text_segments($source_blocks, $source_segments);

        // Safety: if segment counts differ too much, structure changed — skip detection
        if (empty($current_segments) || count($current_segments) !== count($stored_auto)) {
            if (!empty($current_segments) && count($current_segments) !== count($stored_auto)) {
                transleti_log(sprintf(
                    '[Transleti-WPML] Manual edit detection skipped for post #%d: segment count mismatch (current=%d, stored=%d)',
                    $translated_id, count($current_segments), count($stored_auto)
                ));
            }
            return null;
        }

        // Normalize function for fuzzy comparison (handles entities, whitespace, case)
        $normalize = function ($s) {
            $s = html_entity_decode($s, ENT_QUOTES, 'UTF-8');
            $s = str_replace(array('&amp;', "\xc2\xa0"), array('&', ' '), $s);
            $s = preg_replace('/\s+/', ' ', trim($s));
            return $s;
        };

        // Compare each segment: if current differs from stored auto → potential manual edit
        $overrides = array();
        $reverted = 0;
        $count = count($stored_auto);
        for ($i = 0; $i < $count; $i++) {
            if (isset($current_segments[$i]) && isset($stored_auto[$i])) {
                if ($current_segments[$i] !== $stored_auto[$i]) {
                    // Check if this segment was reverted to the source language (English).
                    // Use normalized comparison to catch minor HTML entity / whitespace differences.
                    // If the current text matches ANY source segment, it's not a manual edit —
                    // it's WPML overwriting the translation with the original content.
                    $current_norm = $normalize($current_segments[$i]);
                    $is_reversion = false;

                    // Check exact position first
                    if (isset($source_segments[$i]) && $normalize($source_segments[$i]) === $current_norm) {
                        $is_reversion = true;
                    }

                    // Also check all source segments (WPML may reorder or shift segments)
                    if (!$is_reversion) {
                        foreach ($source_segments as $src_seg) {
                            if ($normalize($src_seg) === $current_norm) {
                                $is_reversion = true;
                                break;
                            }
                        }
                    }

                    if ($is_reversion) {
                        $reverted++;
                        continue; // Skip — this is source language content, not a manual edit
                    }
                    $overrides[$i] = $current_segments[$i];
                }
            }
        }

        if ($reverted > 0) {
            transleti_log(sprintf(
                '[Transleti-WPML] Detected %d reverted-to-source segment(s) in post #%d — will re-translate',
                $reverted, $translated_id
            ));
        }

        if (empty($overrides)) {
            return null;
        }

        // Safety: if most segments differ, this is likely content replacement
        // (e.g., WPML re-duplication), not manual editing. A human would edit
        // a few segments, not 80%+ of them.
        if (count($overrides) > $count * 0.8) {
            transleti_log(sprintf(
                '[Transleti-WPML] Manual edit detection skipped for post #%d: %d/%d segments differ (likely content replacement)',
                $translated_id, count($overrides), $count
            ));
            return null;
        }

        transleti_log(sprintf(
            '[Transleti-WPML] Detected %d manually edited segment(s) in post #%d — preserving',
            count($overrides), $translated_id
        ));

        return $overrides;
    }

    /**
     * Translate Gutenberg block content, preserving block structure AND
     * all HTML tags within blocks.
     *
     * Strategy:
     * 1. parse_blocks() to extract the block tree
     * 2. For each block's innerHTML, split on HTML tags (regex)
     * 3. Collect ONLY the text segments (never send HTML tags to LT)
     * 4. Batch-translate all text segments with format=text (safe)
     * 5. Reassemble each innerHTML from original tags + translated text
     * 6. serialize_blocks() to reconstruct the full post_content
     *
     * This prevents LibreTranslate from corrupting both Gutenberg block
     * comment delimiters AND HTML tags inside blocks.
     *
     * @param string $content Full post_content with Gutenberg blocks
     * @param string $source  2-letter source language code
     * @param string $target  2-letter target language code
     * @return string|false   Translated content or false on total failure
     */
    private function translate_gutenberg_content($content, $source, $target, $manual_overrides = null) {
        if (!function_exists('parse_blocks') || !function_exists('serialize_blocks')) {
            $this->last_auto_segments = null;
            return $this->translate_long_text($content, $source, $target, 'html');
        }

        $blocks = parse_blocks($content);

        // Verify we actually have Gutenberg blocks (not just classic content)
        $has_blocks = false;
        foreach ($blocks as $block) {
            if (!empty($block['blockName'])) {
                $has_blocks = true;
                break;
            }
        }
        if (!$has_blocks) {
            $this->last_auto_segments = null;
            return $this->translate_long_text($content, $source, $target, 'text');
        }

        // Phase 1: Walk all blocks, split each innerHTML into tags + text,
        //          collect only the text segments for translation.
        $all_texts = array();
        $this->collect_text_segments($blocks, $all_texts);

        if (empty($all_texts)) {
            $this->last_auto_segments = null;
            return serialize_blocks($blocks);
        }

        // Phase 2: Batch translate all text segments (format=text, no HTML)
        $translated = $this->batch_translate_segments($all_texts, $source, $target);

        // Store the pure auto-translations (before manual overrides) for future
        // manual edit detection. This allows us to compare later and know which
        // segments the user manually changed vs. what the auto-translator produced.
        $this->last_auto_segments = $translated;

        // Apply manual overrides: segments that the user manually edited should
        // NOT be overwritten by the new auto-translation.
        if (!empty($manual_overrides)) {
            foreach ($manual_overrides as $i => $override) {
                if ($override !== null && isset($translated[$i])) {
                    $translated[$i] = $override;
                }
            }
        }

        // Phase 3: Walk blocks again (same order), replace text segments
        $idx = 0;
        $this->apply_text_segments($blocks, $translated, $idx);

        return serialize_blocks($blocks);
    }

    /** Block attribute keys that contain translatable text. */
    private static $translatable_attrs = array(
        'text', 'title', 'description', 'label', 'placeholder',
        'caption', 'content', 'heading', 'subHeading', 'buttonText', 'ctaText',
    );

    /**
     * Recursively collect text segments from all blocks.
     *
     * Collects text from two sources:
     * 1. innerHTML/innerContent (standard Gutenberg blocks like core/paragraph)
     * 2. Block attributes (Spectra, Kadence, GenerateBlocks store text in attrs)
     *
     * @param array $blocks    Parsed blocks
     * @param array &$all_texts  Text segments appended here (flat list)
     */
    private function collect_text_segments($blocks, &$all_texts) {
        foreach ($blocks as $block) {
            // Freeform blocks (classic editor or whitespace)
            if (empty($block['blockName'])) {
                if (!empty($block['innerHTML'])) {
                    $text_only = trim(wp_strip_all_tags($block['innerHTML']));
                    if (strlen($text_only) >= 2 && preg_match('/[a-zA-Z\p{L}]{2,}/u', $text_only)) {
                        $parts = preg_split('/(<[^>]+>)/s', $block['innerHTML'], -1, PREG_SPLIT_DELIM_CAPTURE);
                        foreach ($parts as $part) {
                            if (preg_match('/^</', $part)) continue;
                            if (!preg_match('/[a-zA-Z\p{L}]{2,}/u', $part)) continue;
                            $all_texts[] = $part;
                        }
                    }
                }
                continue;
            }

            // Skip shape/SVG-only blocks (no translatable text)
            if ($block['blockName'] === 'generateblocks/shape') {
                continue;
            }

            // Skip shortcode blocks — shortcodes must not be translated
            if ($block['blockName'] === 'core/shortcode') {
                continue;
            }

            // Regular Gutenberg blocks — innerHTML/innerContent
            if (!empty($block['innerContent'])) {
                foreach ($block['innerContent'] as $ic) {
                    if ($ic === null) continue;

                    // Strip SVG content before checking for translatable text
                    $ic_no_svg = preg_replace('/<svg[\s>].*?<\/svg>/s', '', $ic);
                    $text_only = trim(wp_strip_all_tags($ic_no_svg));
                    if (strlen($text_only) < 2) continue;
                    if (!preg_match('/[a-zA-Z\p{L}]{2,}/u', $text_only)) continue;

                    // Split on HTML tags but preserve SVG as a single unit
                    $ic_protected = preg_replace('/<svg[\s>].*?<\/svg>/s', '<!--SVG_PLACEHOLDER-->', $ic);
                    $parts = preg_split('/(<[^>]+>|<!--SVG_PLACEHOLDER-->)/s', $ic_protected, -1, PREG_SPLIT_DELIM_CAPTURE);
                    foreach ($parts as $part) {
                        if (preg_match('/^</', $part) || $part === '<!--SVG_PLACEHOLDER-->') continue;
                        if (!preg_match('/[a-zA-Z\p{L}]{2,}/u', $part)) continue;
                        $all_texts[] = $part;
                    }
                }
            }

            // Block attributes — Spectra/Kadence/GenerateBlocks store text here
            if (!empty($block['attrs'])) {
                foreach (self::$translatable_attrs as $attr_key) {
                    if (!isset($block['attrs'][$attr_key])) continue;
                    $val = $block['attrs'][$attr_key];
                    if (!is_string($val) || strlen($val) < 2) continue;
                    $text_only = trim(wp_strip_all_tags($val));
                    if (!preg_match('/[a-zA-Z\p{L}]{2,}/u', $text_only)) continue;
                    $all_texts[] = $val;
                }
            }

            // Recurse into inner blocks (columns, groups, etc.)
            if (!empty($block['innerBlocks'])) {
                $this->collect_text_segments($block['innerBlocks'], $all_texts);
            }
        }
    }

    /**
     * Batch translate an array of text segments using format=text.
     *
     * Handles short texts in batches and long texts individually with chunking.
     *
     * @param array  $texts   Text segments to translate
     * @param string $source  2-letter source lang
     * @param string $target  2-letter target lang
     * @return array          Translated texts (same indices as input)
     */
    private function batch_translate_segments($texts, $source, $target) {
        $translated = array_fill(0, count($texts), null);

        // Protect dynamic tags like {{post_title}}, {{featured_image key:url}}, etc.
        // Replace with numbered placeholders before translation, restore after.
        $tag_maps = array(); // per-text-index map of placeholder => original tag
        foreach ($texts as $i => $text) {
            if (preg_match_all('/\{\{[^}]+\}\}/', $text, $m)) {
                $tag_maps[$i] = array();
                foreach ($m[0] as $j => $tag) {
                    $placeholder = 'DYNTAGPH' . $j;
                    $tag_maps[$i][$placeholder] = $tag;
                    $texts[$i] = str_replace($tag, $placeholder, $texts[$i]);
                }
            }
        }

        // Protect "Do Not Translate" words with numbered placeholders
        $dnt_maps = array();
        foreach ($texts as $i => $text) {
            list($texts[$i], $dnt_maps[$i]) = $this->protect_dnt_words($text);
        }

        $short_map  = array();
        $short_vals = array();
        $long_indices = array();

        foreach ($texts as $i => $text) {
            if (strlen($text) > self::CHUNK_MAX_CHARS) {
                $long_indices[] = $i;
            } else {
                $short_map[$i] = count($short_vals);
                $short_vals[]  = $text;
            }
        }

        // Batch-translate short texts (format=text, safe)
        if (!empty($short_vals)) {
            $results = $this->api->translate_batch($short_vals, $source, $target, 'text');
            if ($results !== false) {
                foreach ($short_map as $orig_i => $batch_i) {
                    if (isset($results[$batch_i])) {
                        $translated[$orig_i] = $results[$batch_i];
                    }
                }
            } else {
                // Batch failed — try individually
                foreach ($short_map as $orig_i => $batch_i) {
                    $result = $this->api->translate($short_vals[$batch_i], $source, $target);
                    if ($result !== false) {
                        $translated[$orig_i] = $result;
                    }
                }
            }
        }

        // Long texts individually with chunking
        foreach ($long_indices as $i) {
            $result = $this->translate_long_text($texts[$i], $source, $target, 'text');
            if ($result !== false) {
                $translated[$i] = $result;
            }
        }

        // Fill nulls with originals
        foreach ($translated as $i => $val) {
            if ($val === null) {
                $translated[$i] = $texts[$i];
            }
        }

        // Detect untranslated segments (LT returned same text) and retry
        foreach ($translated as $i => $val) {
            if ($this->is_same_text($texts[$i], $val)) {
                // Only retry phrases with 3+ words (skip technical terms like "Link Building")
                // Also skip Latin placeholder text (lorem ipsum) — not real content —
                // and codes such as registration numbers: unchanged is correct for those.
                if (str_word_count($texts[$i]) >= 3
                    && !Transleti_Retry_Casing::is_code_like($texts[$i])
                    && !preg_match('/\b(lorem|ipsum|mollis|vivamus|senectus|pretium|primis|habitasse|ultricies|tortor|fusce|morbi|volutpat|risus|curae|malesuada|lacus|convallis|eleifend|facilisi|blandit|cursus|gravida|sociis|dapibus|feugiat|suscipit|taciti|sagittis|euismod|aptent|nullam|netus)\b/i', $texts[$i])) {
                    $retry = $this->retry_untranslated_segment($texts[$i], $source, $target);
                    if ($retry !== null) {
                        $translated[$i] = $retry;
                    }
                }
            }
        }

        // Restore dynamic tag placeholders with originals
        foreach ($tag_maps as $i => $map) {
            if (isset($translated[$i])) {
                foreach ($map as $placeholder => $original_tag) {
                    $translated[$i] = str_replace($placeholder, $original_tag, $translated[$i]);
                }
            }
        }

        // Restore "Do Not Translate" words
        foreach ($dnt_maps as $i => $map) {
            if (isset($translated[$i]) && !empty($map)) {
                $translated[$i] = $this->restore_dnt_words($translated[$i], $map);
            }
        }

        return $translated;
    }

    /**
     * Check if two texts are effectively identical (ignoring case, punctuation, entities).
     *
     * @param string $a
     * @param string $b
     * @return bool
     */
    private function is_same_text($a, $b) {
        $normalize = function ($s) {
            $s = html_entity_decode($s, ENT_QUOTES, 'UTF-8');
            $s = str_replace('&amp;', '&', $s);
            $s = mb_strtolower(trim($s), 'UTF-8');
            $s = rtrim($s, '.,;:!? ');
            return $s;
        };
        return $normalize($a) === $normalize($b);
    }

    /**
     * Retry translating a segment that LibreTranslate returned unchanged.
     *
     * Tries multiple strategies to coax a translation out of LT:
     * 1. Normalize (& → and, lowercase, add period) to make it look like a sentence
     * 2. Split at connectors (and, &, to, for, with) and translate parts individually
     *
     * @param string $text    Original text that was not translated
     * @param string $source  Source language code
     * @param string $target  Target language code
     * @return string|null    Translated text or null if all strategies failed
     */

    // ------------------------------------------------------------------
    // "Do Not Translate" word protection
    // ------------------------------------------------------------------

    /**
     * Replace "Do Not Translate" words with numbered placeholders.
     *
     * Words are read from the plugin settings (one per line).
     * Longer phrases are matched first to avoid partial replacements.
     *
     * @param string $text Input text
     * @return array [protected_text, map_of_placeholder => original_word]
     */
    private function protect_dnt_words($text) {
        static $words = null;
        if ($words === null) {
            $opts = get_option('transleti_settings', array());
            $raw = isset($opts['do_not_translate']) ? $opts['do_not_translate'] : '';
            $words = array_filter(array_map('trim', explode("\n", $raw)));
            // Sort by length descending so longer phrases match first
            usort($words, function($a, $b) { return strlen($b) - strlen($a); });
        }

        if (empty($words)) {
            return array($text, array());
        }

        $map = array();
        $idx = 0;
        foreach ($words as $word) {
            if (empty($word)) continue;
            // Whole tokens only: see Transleti_Machine_Translator::dnt_pattern().
            if (Transleti_Machine_Translator::has_dnt_word($text, $word)) {
                // Numeric token: letter tokens are rewritten by the low-resource
                // models (vi/th/ur turn "DNTPH0" into "DNPH0", "FEPH0"...) and the
                // word can then never be restored. See dnt_placeholder().
                $placeholder = Transleti_Machine_Translator::dnt_placeholder($idx, $text, $map);
                $map[$placeholder] = $word;
                $text = Transleti_Machine_Translator::replace_dnt_word($text, $word, $placeholder);
                $idx++;
            }
        }
        return array($text, $map);
    }

    /**
     * Restore original words from DNT placeholders.
     *
     * @param string $text Translated text with placeholders
     * @param array  $map  Placeholder => original word
     * @return string Text with original words restored
     */
    private function restore_dnt_words($text, $map) {
        foreach ($map as $placeholder => $word) {
            $text = str_replace($placeholder, $word, $text);
        }
        return $text;
    }

    private function retry_untranslated_segment($text, $source, $target) {
        // Casing style of the source as written (see Transleti_Retry_Casing::detect for
        // why the old "two capitals anywhere" rule title-cased plain sentences), then
        // shield format placeholders (%1$s...) from the lowercasing and casing restore.
        $style = Transleti_Retry_Casing::detect($text);
        list($text, $fmt_map) = Transleti_Retry_Casing::protect($text);

        // --- Strategy 1: Normalize & contextualize ---
        $normalized = str_replace(array('&amp;', '&'), 'and', $text);
        $normalized = mb_strtolower(trim($normalized), 'UTF-8') . '.';
        $result = $this->api->translate($normalized, $source, $target);
        if ($result !== false) {
            $result = rtrim($result, '. ');
            if (!$this->is_same_text($text, $result) && mb_strlen($result) > 2) {
                $result = Transleti_Retry_Casing::finish($result, $style, $fmt_map, $text);
            } else {
                $result = null;
            }
            // Casing and placeholders restored; null if unchanged or a placeholder was lost.
            if ($result !== null) {
                transleti_log(sprintf(
                    '[Transleti-WPML] Retry success (normalize): "%s" -> "%s"',
                    mb_substr($text, 0, 60), mb_substr($result, 0, 60)
                ));
                return $result;
            }
        }

        // --- Strategy 2: Split at connectors, translate parts individually ---
        $connector_pattern = '/(\s+(?:&amp;|&|and|or|to|for|with)\s+)/i';
        $parts = preg_split($connector_pattern, $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (count($parts) >= 3) {
            $translated_parts = array();
            $any_different = false;
            foreach ($parts as $part) {
                $trimmed = trim($part);
                if (preg_match('/^(&amp;|&|and|or|to|for|with)$/i', $trimmed)) {
                    // Translate connector word alone
                    $r = $this->api->translate($trimmed, $source, $target);
                    $translated_parts[] = ' ' . ($r !== false ? trim($r) : $trimmed) . ' ';
                } else {
                    // Translate content part (try lowercase+period trick too)
                    $r = $this->api->translate($part, $source, $target);
                    if ($r !== false && !$this->is_same_text($part, $r)) {
                        $translated_parts[] = $r;
                        $any_different = true;
                    } else {
                        // Sub-part also failed — try lowercase+period
                        $lc = mb_strtolower(trim($part), 'UTF-8') . '.';
                        $r2 = $this->api->translate($lc, $source, $target);
                        if ($r2 !== false && !$this->is_same_text($part, $r2)) {
                            // Casing only here; placeholders are restored once, below.
                            $translated_parts[] = Transleti_Retry_Casing::finish(rtrim($r2, '. '), Transleti_Retry_Casing::part_style($style), array());
                            $any_different = true;
                        } else {
                            $translated_parts[] = $part;
                        }
                    }
                }
            }
            if ($any_different) {
                $reassembled = trim(preg_replace('/\s{2,}/', ' ', implode('', $translated_parts)));
                $reassembled = Transleti_Retry_Casing::finish($reassembled, Transleti_Retry_Casing::whole_style($style), $fmt_map, $text);
                if ($reassembled === null) {
                    return null; // A placeholder was lost: keep the source text.
                }
                transleti_log(sprintf(
                    '[Transleti-WPML] Retry success (split): "%s" -> "%s"',
                    mb_substr($text, 0, 60), mb_substr($reassembled, 0, 60)
                ));
                return $reassembled;
            }
        }

        // All strategies failed
        transleti_log(sprintf(
            '[Transleti-WPML] Untranslated segment (all retries failed): "%s"',
            mb_substr($text, 0, 100)
        ));
        return null;
    }

    /**
     * Recursively apply translated text segments back into the block tree.
     *
     * Must traverse in the EXACT same order as collect_text_segments()
     * so the sequential $idx stays synchronized.
     *
     * @param array &$blocks      Parsed blocks (modified in place)
     * @param array  $translated  Flat array of translated text segments
     * @param int   &$idx         Current position in $translated
     */
    private function apply_text_segments(&$blocks, $translated, &$idx) {
        foreach ($blocks as &$block) {
            // Freeform blocks
            if (empty($block['blockName'])) {
                if (!empty($block['innerHTML'])) {
                    $text_only = trim(wp_strip_all_tags($block['innerHTML']));
                    if (strlen($text_only) >= 2 && preg_match('/[a-zA-Z\p{L}]{2,}/u', $text_only)) {
                        $parts = preg_split('/(<[^>]+>)/s', $block['innerHTML'], -1, PREG_SPLIT_DELIM_CAPTURE);
                        foreach ($parts as $pi => $part) {
                            if (preg_match('/^</', $part)) continue;
                            if (!preg_match('/[a-zA-Z\p{L}]{2,}/u', $part)) continue;
                            if (isset($translated[$idx])) {
                                $parts[$pi] = $translated[$idx];
                            }
                            $idx++;
                        }
                        $block['innerHTML']    = implode('', $parts);
                        $block['innerContent'] = array($block['innerHTML']);
                    }
                }
                continue;
            }

            // Skip shape/SVG-only blocks (must match collect_text_segments order)
            if ($block['blockName'] === 'generateblocks/shape') {
                continue;
            }

            // Skip shortcode blocks (must match collect_text_segments order)
            if ($block['blockName'] === 'core/shortcode') {
                continue;
            }

            // Regular blocks — innerHTML/innerContent
            if (!empty($block['innerContent'])) {
                foreach ($block['innerContent'] as $ci => $ic) {
                    if ($ic === null) continue;

                    // Collect SVG fragments from THIS specific entry
                    $entry_svgs = array();
                    if (preg_match_all('/<svg[\s>].*?<\/svg>/s', $ic, $m)) {
                        $entry_svgs = $m[0];
                    }

                    // Strip SVG before checking (must match collect logic)
                    $ic_no_svg = preg_replace('/<svg[\s>].*?<\/svg>/s', '', $ic);
                    $text_only = trim(wp_strip_all_tags($ic_no_svg));
                    if (strlen($text_only) < 2) continue;
                    if (!preg_match('/[a-zA-Z\p{L}]{2,}/u', $text_only)) continue;

                    // Protect SVG, split, replace text, then restore SVG
                    $svg_idx = 0;
                    $ic_protected = preg_replace_callback('/<svg[\s>].*?<\/svg>/s', function($m) use (&$svg_idx) {
                        return '<!--SVG_PLACEHOLDER_' . ($svg_idx++) . '-->';
                    }, $ic);

                    $parts = preg_split('/(<[^>]+>|<!--SVG_PLACEHOLDER_\d+-->)/s', $ic_protected, -1, PREG_SPLIT_DELIM_CAPTURE);
                    foreach ($parts as $pi => $part) {
                        if (preg_match('/^</', $part) || preg_match('/^<!--SVG_PLACEHOLDER_\d+-->$/', $part)) continue;
                        if (!preg_match('/[a-zA-Z\p{L}]{2,}/u', $part)) continue;
                        if (isset($translated[$idx])) {
                            $parts[$pi] = $translated[$idx];
                        }
                        $idx++;
                    }
                    $result = implode('', $parts);

                    // Restore SVG placeholders with original SVG from this entry
                    $result = preg_replace_callback('/<!--SVG_PLACEHOLDER_(\d+)-->/', function($m) use ($entry_svgs) {
                        $i = intval($m[1]);
                        return isset($entry_svgs[$i]) ? $entry_svgs[$i] : '';
                    }, $result);

                    $block['innerContent'][$ci] = $result;
                }

                // Rebuild innerHTML from innerContent
                $html_parts = array();
                foreach ($block['innerContent'] as $c) {
                    if ($c !== null) {
                        $html_parts[] = $c;
                    }
                }
                $block['innerHTML'] = implode('', $html_parts);
            }

            // Block attributes — same order as collect_text_segments()
            if (!empty($block['attrs'])) {
                foreach (self::$translatable_attrs as $attr_key) {
                    if (!isset($block['attrs'][$attr_key])) continue;
                    $val = $block['attrs'][$attr_key];
                    if (!is_string($val) || strlen($val) < 2) continue;
                    $text_only = trim(wp_strip_all_tags($val));
                    if (!preg_match('/[a-zA-Z\p{L}]{2,}/u', $text_only)) continue;
                    if (isset($translated[$idx])) {
                        $block['attrs'][$attr_key] = $translated[$idx];
                    }
                    $idx++;
                }
            }

            // Recurse into inner blocks
            if (!empty($block['innerBlocks'])) {
                $this->apply_text_segments($block['innerBlocks'], $translated, $idx);
            }
        }
    }

    // ------------------------------------------------------------------
    // Internal link fixing
    // ------------------------------------------------------------------

    /**
     * Replace internal links in translated content with their translated URLs.
     *
     * Scans post_content for href/src attributes pointing to the same site
     * and replaces each URL with its WPML-translated equivalent.  This ensures
     * that a Spanish page links to /es/contacto/ instead of /contact-us/.
     *
     * @param string $content     Translated post_content
     * @param string $target_lang WPML language code (e.g. 'es')
     * @return string             Content with fixed links
     */
    public function fix_translated_links($content, $target_lang) {
        $site_url = untrailingslashit(get_option('siteurl'));
        $escaped  = preg_quote($site_url, '/');

        // Build list of all WPML language codes for detection
        $detector   = $this->detector;
        $all_langs  = array();
        foreach ($detector->get_target_languages() as $loc) {
            $all_langs[] = $detector->locale_to_wpml_code($loc);
        }

        // Match href="..." and src="..." pointing to this site.
        // Handles both absolute URLs (https://site.com/slug/) and
        // relative URLs (/slug/) used in GP Elements, Gutenberg, etc.
        return preg_replace_callback(
            '/((?:href|src)\s*=\s*["\'])(' . $escaped . '\/[^"\']*?|\/[^"\']*?)(["\'])/i',
            function ($match) use ($target_lang, $site_url, $all_langs) {
                $prefix       = $match[1];
                $original_url = $match[2];
                $suffix       = $match[3];
                $is_relative  = (strpos($original_url, '/') === 0 && strpos($original_url, '//') !== 0);

                // Convert relative URL to absolute for processing
                $working_url = $is_relative ? $site_url . $original_url : $original_url;

                // Skip anchors, empty, hash-only, or external links
                if ($is_relative && (strlen($original_url) <= 1 || $original_url === '#')) {
                    return $match[0];
                }

                // Skip asset URLs (images, CSS, JS, fonts, uploads)
                if (preg_match('/\.(jpg|jpeg|png|gif|svg|webp|ico|css|js|woff2?|ttf|eot|pdf|mp4|mp3|zip)(\?|$)/i', $working_url)) {
                    return $match[0];
                }
                // Skip wp-content/wp-admin/wp-includes URLs
                if (preg_match('/\/wp-(content|admin|includes)\//i', $working_url)) {
                    return $match[0];
                }

                // Strip existing language prefix from URL for clean matching
                // e.g. https://site.com/fr/slug/ → https://site.com/slug/
                $clean_url = $working_url;
                foreach ($all_langs as $lang) {
                    $lang_prefix = $site_url . '/' . $lang . '/';
                    if (strpos($clean_url, $lang_prefix) === 0) {
                        $clean_url = $site_url . '/' . substr($clean_url, strlen($lang_prefix));
                        break;
                    }
                }

                // Try to find the post ID for this URL
                $post_id = url_to_postid($clean_url);

                // Fallback 1: try extracting path and using get_page_by_path
                if (!$post_id) {
                    $path = wp_parse_url($clean_url, PHP_URL_PATH);
                    if ($path) {
                        $path = trim($path, '/');
                        if (!empty($path)) {
                            $page = get_page_by_path($path, OBJECT, array('page', 'post'));
                            if ($page) {
                                $post_id = $page->ID;
                            }
                        }
                    }
                }

                // Fallback 2: fuzzy slug match (handles prefixed slugs from
                // demo imports where post_name has a prefix like "15c42-")
                if (!$post_id) {
                    $path = wp_parse_url($clean_url, PHP_URL_PATH);
                    if ($path) {
                        $slug = basename(untrailingslashit($path));
                        if (!empty($slug) && strlen($slug) > 3) {
                            global $wpdb;
                            $post_id = (int) $wpdb->get_var($wpdb->prepare(
                                "SELECT ID FROM {$wpdb->posts}
                                 WHERE post_name LIKE %s
                                   AND post_status = 'publish'
                                   AND post_type IN ('page','post','product')
                                 LIMIT 1",
                                '%' . $wpdb->esc_like($slug)
                            ));
                        }
                    }
                }

                if (!$post_id) {
                    // No post found — add language prefix if not already present
                    if ($clean_url === $working_url) {
                        if ($is_relative) {
                            return $prefix . '/' . $target_lang . $original_url . $suffix;
                        }
                        $lang_url = str_replace(
                            $site_url . '/',
                            $site_url . '/' . $target_lang . '/',
                            $original_url
                        );
                        return $prefix . $lang_url . $suffix;
                    }
                    // Already had a language prefix, leave as-is
                    return $match[0];
                }

                // Get the post to determine its type
                $post = get_post($post_id);
                if (!$post) {
                    return $match[0];
                }

                // Find the translated post ID via WPML
                $translated_id = apply_filters(
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
                    'wpml_object_id',
                    $post_id,
                    $post->post_type,
                    false,
                    $target_lang
                );

                if ($translated_id && $translated_id !== $post_id) {
                    // Switch WPML language context so get_permalink returns
                    // the translated URL with the correct language prefix
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
                    do_action('wpml_switch_language', $target_lang);
                    $translated_url = get_permalink($translated_id);
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
                    do_action('wpml_switch_language', null);

                    if ($translated_url) {
                        return $prefix . $translated_url . $suffix;
                    }
                }

                // No translation exists yet — add language prefix if not already present
                if ($clean_url === $working_url) {
                    if ($is_relative) {
                        return $prefix . '/' . $target_lang . $original_url . $suffix;
                    }
                    $lang_url = str_replace(
                        $site_url . '/',
                        $site_url . '/' . $target_lang . '/',
                        $original_url
                    );
                    return $prefix . $lang_url . $suffix;
                }
                return $match[0];
            },
            $content
        );
    }

    // ------------------------------------------------------------------
    // Internal helpers
    // ------------------------------------------------------------------

    /**
     * Update WPML translation status to ICL_TM_COMPLETE (10).
     *
     * Without this, WPML shows "Page not yet available" even when the
     * content is fully translated, because it checks icl_translation_status.
     */
    private function update_wpml_translation_complete($translated_id, $post_type, $language_code) {
        global $wpdb;

        $translation = $wpdb->get_row($wpdb->prepare(
            "SELECT translation_id FROM {$wpdb->prefix}icl_translations
             WHERE element_id = %d AND element_type = %s AND language_code = %s LIMIT 1",
            $translated_id, 'post_' . $post_type, $language_code
        ));

        if (!$translation) {
            return;
        }

        $translation_id = (int) $translation->translation_id;

        // Check if status record already exists
        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT rid FROM {$wpdb->prefix}icl_translation_status WHERE translation_id = %d",
            $translation_id
        ));

        $status_data = array(
            'translation_id'      => $translation_id,
            'status'              => 10, // ICL_TM_COMPLETE
            'needs_update'        => 0,
            'translation_service'  => 'local',
        );

        if ($existing) {
            $wpdb->update(
                $wpdb->prefix . 'icl_translation_status',
                $status_data,
                array('rid' => $existing)
            );
        } else {
            $wpdb->insert(
                $wpdb->prefix . 'icl_translation_status',
                $status_data
            );
        }
    }

    private function set_wpml_translation_link($original_id, $translated_id, $post_type, $language_code) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
        $trid = apply_filters('wpml_element_trid', null, $original_id, 'post_' . $post_type);
        if (!$trid) {
            return;
        }

        $source_lang = $this->detector->locale_to_wpml_code($this->detector->get_default_language());

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
        do_action('wpml_set_element_language_details', array(
            'element_id'           => $translated_id,
            'element_type'         => 'post_' . $post_type,
            'trid'                 => $trid,
            'language_code'        => $language_code,
            'source_language_code' => $source_lang,
        ));
    }

    private function copy_taxonomy_terms($source_id, $target_id, $post_type) {
        global $wpdb;

        // Get the target post's WPML language code
        $target_lang = $wpdb->get_var($wpdb->prepare(
            "SELECT language_code FROM {$wpdb->prefix}icl_translations
             WHERE element_id = %d AND element_type LIKE %s LIMIT 1",
            $target_id,
            $wpdb->esc_like('post_') . '%'
        ));

        $taxonomies = get_object_taxonomies($post_type);
        foreach ($taxonomies as $taxonomy) {
            $terms = wp_get_object_terms($source_id, $taxonomy, array('fields' => 'ids'));
            if (!is_wp_error($terms) && !empty($terms)) {
                if ($target_lang) {
                    // Use translated term IDs if available
                    $translated_terms = array();
                    foreach ($terms as $term_id) {
                        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
                        $trans = apply_filters('wpml_object_id', $term_id, $taxonomy, false, $target_lang);
                        $translated_terms[] = $trans ? (int) $trans : (int) $term_id;
                    }
                    wp_set_object_terms($target_id, $translated_terms, $taxonomy);
                } else {
                    // Fallback: copy English term IDs
                    wp_set_object_terms($target_id, $terms, $taxonomy);
                }
            }
        }
    }

    private function copy_post_meta($source_id, $target_id) {
        $meta = get_post_meta($source_id);
        $skip = array('_wpml_', '_icl_', '_edit_lock', '_edit_last');

        foreach ($meta as $key => $values) {
            $should_skip = false;
            foreach ($skip as $prefix) {
                if (strpos($key, $prefix) === 0) {
                    $should_skip = true;
                    break;
                }
            }
            if ($should_skip) continue;

            foreach ($values as $value) {
                update_post_meta($target_id, $key, maybe_unserialize($value));
            }
        }
    }

    private function get_wpml_string_id($string, $context, $name) {
        global $wpdb;

        $table = $wpdb->prefix . 'icl_strings';
        if (!$wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table))) {
            return false;
        }

        return $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$table} WHERE context = %s AND name = %s LIMIT 1",
            $context,
            $name
        ));
    }
// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB
}
