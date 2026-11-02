<?php
/**
 * WPML Hide Untranslated Pages
 *
 * Intercepts pages that haven't been translated yet by Transleti and shows
 * a friendly 503 "translation pending" page instead of partially translated
 * content. This prevents SEO damage from mixed-language pages and provides
 * a better user experience.
 *
 * Detection: checks _transleti_translated post meta. Posts that have been
 * locked via the "Lock translation" meta box are also allowed through.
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
// Every query below interpolates only WPML's fixed table names (built from
// $wpdb->prefix); a table name cannot be a prepared placeholder, and no user
// input reaches the SQL — all values go through $wpdb->prepare(). Disabled at
// file level ON PURPOSE: a local disable/enable pair would re-enable the sniff
// for the REST of the file, which is what flagged the queries further down.
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter

class Transleti_WPML_Hide_Untranslated {
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL

    /**
     * In-memory cache for language string readiness check.
     *
     * @var array Language code => bool
     */
    private static $lang_ready_cache = array();

    public function __construct() {
        add_action('template_redirect', array($this, 'maybe_show_translation_pending_page'), 5);
    }

    /**
     * Check if the current page has been translated. If not, show a 503 page.
     */
    public function maybe_show_translation_pending_page() {
        if (is_admin()) return;

        // Protected contexts: single post/page/product AND the blog listing and
        // archives (previously skipped — only is_singular() was allowed).
        $is_listing = (is_home() || is_archive() || is_post_type_archive()) && !is_singular();
        if (!is_singular() && !$is_listing) return;
        if (php_sapi_name() === 'cli' || defined('WP_CLI')) return;
        if (defined('DOING_AJAX') && DOING_AJAX) return;
        if (defined('DOING_CRON') && DOING_CRON) return;

        // Skip POST requests — these are form submissions (contact form, etc.)
        // that should not trigger the 503 untranslated page
        if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') return;

        if (Transleti_Crawl_Auth::is_crawler()) return;

        // Allow internal requests from localhost (cron pings, health checks)
        $remote_ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (in_array($remote_ip, array('127.0.0.1', '::1', isset($_SERVER['SERVER_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['SERVER_ADDR'])) : ''), true)) return;

        // Get current and default WPML languages
        $current_lang = apply_filters('wpml_current_language', null);
        $default_lang = apply_filters('wpml_default_language', null);

        if (!$current_lang || !$default_lang || $current_lang === $default_lang) return;

        // Blog listing / archives: no single post to inspect, so gate on the
        // language itself — hold it until at least one post has actually been
        // translated into it. Without this the blog index and category/tag/author
        // archives were served fully in the source language (they are not
        // is_singular(), so they never reached this gate), which is the first page
        // many visitors and crawlers land on. Mirrors the Standalone gate.
        if ($is_listing) {
            if ($this->language_has_translated_posts($current_lang)) {
                return;
            }
            transleti_log(sprintf('[Transleti-WPML-503] blocked listing lang=%s', $current_lang));
            $this->render_pending_page(null, $current_lang, $default_lang);
            exit;
        }

        global $post;
        if (!$post) return;

        // Only protect configured post types
        $protected_types = apply_filters('transleti_protected_post_types', array('page', 'post', 'product'));
        if (!in_array($post->post_type, $protected_types, true)) return;

        // Allow locked posts (manually translated or excluded)
        if (get_post_meta($post->ID, '_transleti_lock_translation', true)) return;

        // Verify this is actually a WPML translation (has a source post)
        $source_id = apply_filters('wpml_object_id', $post->ID, $post->post_type, false, $default_lang);
        if (!$source_id || (int) $source_id === $post->ID) return;

        // GATE PHILOSOPHY (deliberately SEO-first, everything else relaxed):
        // the ONLY reason to hold a translated page back is to avoid Google
        // indexing it with an English SEO title/description. A handful of not-yet
        // translated UI strings or a bit of residual English body text is fine to
        // show — it fills in on the next cron pass and never hurts indexing. So we
        // gate on exactly two things:
        //
        //   Check 1 — translate_post() has run for this page (otherwise it is a
        //             raw WPML English duplicate and must stay hidden), and
        //   Check 2 — the SEO title/description are translated (the real point).
        //
        // The former string-readiness and rendered-content comparisons were
        // removed: they produced false 503s (e.g. a language sitting one
        // untranslatable date-format string below the leader) without protecting
        // SEO. The helper methods are kept for diagnostics but no longer gate.

        // Check 1: post not yet processed by translate_post() → raw English → block.
        $is_translated = (bool) get_post_meta($post->ID, '_transleti_translated', true);

        // Check 2: SEO title/description must be translated. Serving a page with an
        // English SEO title/description harms multilingual indexing, so keep it in
        // 503 until the explicitly-set SEO fields are translated. Template-based SEO
        // (empty meta) is derived from the post title, which translate_post() has
        // already translated, so it never causes a false 503.
        if ($is_translated && $this->has_untranslated_seo($post, $source_id)) {
            $is_translated = false;
        }

        if ($is_translated) return;

        // Show the 503 pending page
        $this->render_pending_page($post, $current_lang, $default_lang);
        exit;
    }

    /**
     * Has anything actually been translated into this language yet?
     *
     * Readiness signal for the blog listing and archives, where there is no
     * single post to inspect: at least one post carries the _transleti_translated
     * marker in this language. Cached 60s so archive hits stay cheap.
     *
     * @param string $lang WPML language code.
     * @return bool
     */
    private function language_has_translated_posts($lang) {
        $key    = 'transleti_wpml_lang_ready_' . sanitize_key($lang);
        $cached = get_transient($key);
        if ($cached !== false) {
            return $cached === 'yes';
        }

        global $wpdb;

        // WPML freshly installed (or its tables wiped): nothing to check against.
        // Return "ready" so a site mid-setup is never held at a 503 by us — WPML
        // itself is not serving translations yet either.
        $icl = $wpdb->prefix . 'icl_translations';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $icl)) !== $icl) {
            return true;
        }

        $count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*)
               FROM {$icl} t
               JOIN {$wpdb->postmeta} pm ON pm.post_id = t.element_id AND pm.meta_key = '_transleti_translated'
               JOIN {$wpdb->posts} p ON p.ID = t.element_id AND p.post_status = 'publish'
              WHERE t.language_code = %s AND t.element_type LIKE %s
              LIMIT 1",
            $lang,
            'post_%'
        ));

        $ready = $count > 0;
        set_transient($key, $ready ? 'yes' : 'no', MINUTE_IN_SECONDS);
        return $ready;
    }

    /**
     * Check if a post ID is a WooCommerce system page (cart, checkout, my-account, terms).
     * These pages use WC blocks that render via React — post_content comparison is unreliable.
     *
     * @param int $post_id Post ID to check
     * @return bool True if this is a WC system page
     */
    private function is_woocommerce_page($post_id) {
        if (!function_exists('wc_get_page_id')) return false;
        $wc_pages = array('cart', 'checkout', 'myaccount', 'shop', 'terms');
        foreach ($wc_pages as $page) {
            $wc_id = wc_get_page_id($page);
            if ($wc_id > 0) {
                // Check both the WC page itself and any WPML translation of it
                if ((int) $post_id === (int) $wc_id) return true;
                $source_id = apply_filters('wpml_object_id', $post_id, 'page', false, apply_filters('wpml_default_language', null));
                if ($source_id && (int) $source_id === (int) $wc_id) return true;
            }
        }
        return false;
    }

    /**
     * Check if a language has enough WPML string translations to be considered
     * "ready" for public display. Compares against the best-translated language.
     *
     * A language with very few string translations (e.g., after DB cleanup or
     * newly added) will show pages with mixed translated content and English
     * strings from widgets, block attributes, and menus. This check prevents
     * that by blocking the entire language until Phase 3 catches up.
     *
     * Result is cached in a transient (30 minutes) and in-memory per request.
     *
     * @param string $lang WPML language code (e.g., 'pt-br')
     * @return bool True if the language has enough string translations
     */
    private function is_language_strings_ready($lang) {
        // In-memory cache for multiple calls in same request
        if (isset(self::$lang_ready_cache[$lang])) {
            return self::$lang_ready_cache[$lang];
        }

        // Check transient cache (avoid DB query on every page load)
        $transient_key = 'transleti_lang_ready_' . sanitize_key($lang);
        $cached = get_transient($transient_key);
        if ($cached !== false) {
            $ready = ($cached === 'yes');
            self::$lang_ready_cache[$lang] = $ready;
            return $ready;
        }

        global $wpdb;

        // Count UI string translations for this language. IMPORTANT: exclude
        // page-builder contexts (gutenberg-*, elementor-*) — those strings are
        // rendered from the translated POST, not from WPML String Translation, so
        // they don't affect the page and must not count toward "string readiness".
        // Including them made newly-added languages sit at 503 forever: a fresh
        // language has the same UI strings as others but lacks the builder-context
        // rows, dragging its total below the relative threshold. (Same reason the
        // standalone engine shows a new language fine — it has no such gate.)
        // The count must mirror the SAME string universe the engine actually
        // translates (Transleti_WPML_Translator::get_untranslated_strings). Beyond
        // the page-builder contexts above, the engine skips 'WP Endpoints' and all
        // admin_texts_* EXCEPT admin_texts_woocommerce_* — that group holds
        // WordPress date/time formats (admin_texts_date_format 'F j, Y',
        // admin_texts_time_format 'g:i a') and SEO templates with %%variables%%,
        // which are never machine-translated. If we counted them, a language would
        // sit at 503 forever whenever another language happens to carry those rows:
        // it can never "catch up" on strings the engine will never produce for it.
        $lang_count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*)
               FROM {$wpdb->prefix}icl_string_translations t
               JOIN {$wpdb->prefix}icl_strings s ON s.id = t.string_id
              WHERE t.language = %s AND t.status = 10
                AND s.context NOT LIKE %s AND s.context NOT LIKE %s
                AND s.context != 'WP Endpoints'
                AND ( s.context NOT LIKE %s OR s.context LIKE %s )",
            $lang, 'gutenberg-%', 'elementor-%', 'admin_texts_%', 'admin_texts_woocommerce_%'
        ));

        // Reference count: the best-translated language, counted the same way.
        $max_count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT MAX(cnt) FROM (
                SELECT COUNT(*) AS cnt
                  FROM {$wpdb->prefix}icl_string_translations t
                  JOIN {$wpdb->prefix}icl_strings s ON s.id = t.string_id
                 WHERE t.status = 10
                   AND s.context NOT LIKE %s AND s.context NOT LIKE %s
                   AND s.context != 'WP Endpoints'
                   AND ( s.context NOT LIKE %s OR s.context LIKE %s )
                 GROUP BY t.language
            ) AS counts",
            'gutenberg-%', 'elementor-%', 'admin_texts_%', 'admin_texts_woocommerce_%'
        ));

        // Ready when this language has caught up to (most of) the best-translated
        // language. Using a RELATIVE threshold (share of the leader) instead of an
        // absolute floor makes it work on any site size: a big site with ~59,000
        // strings and a tiny test site with a handful behave the same. A newly
        // added or DB-cleaned language sits far below the leader and stays blocked;
        // a language that has matched the leader is shown.
        if ($max_count <= 0) {
            // No string translations anywhere to compare against — don't block on
            // strings; Check 3 (post content) still guards the actual page.
            $ready = true;
        } else {
            $threshold = (int) ceil($max_count * 0.85);
            $ready = ($lang_count >= $threshold);
        }

        // Cache for 30 minutes — Phase 3 processes strings gradually,
        // so re-check periodically
        set_transient($transient_key, $ready ? 'yes' : 'no', 30 * MINUTE_IN_SECONDS);
        self::$lang_ready_cache[$lang] = $ready;

        return $ready;
    }

    /**
     * True when the translation still carries an untranslated SEO title or
     * description that was explicitly set on the source post. Empty values
     * (resolved by the SEO plugin from a template / the post title, which is
     * already translated) and template placeholders (%%var%%, %title%) are
     * skipped so template-based SEO never triggers a false 503. Covers Rank
     * Math, Yoast, SEOPress and AIOSEO meta keys.
     *
     * @param WP_Post $post      Translated post.
     * @param int     $source_id Source (default-language) post ID.
     * @return bool
     */
    private function has_untranslated_seo($post, $source_id) {
        $seo_keys = array(
            'rank_math_title', 'rank_math_description',
            '_yoast_wpseo_title', '_yoast_wpseo_metadesc',
            '_seopress_titles_title', '_seopress_titles_desc',
            '_aioseo_title', '_aioseo_description',
        );

        foreach ($seo_keys as $key) {
            $src = (string) get_post_meta($source_id, $key, true);
            if ($src === '' || strpos($src, '%') !== false) {
                continue; // empty (template) or placeholder template — nothing to compare
            }
            $trans = (string) get_post_meta($post->ID, $key, true);
            if ($trans === '' || $trans === $src) {
                return true; // set on source but missing or identical (untranslated) here
            }
        }

        return false;
    }

    private function has_untranslated_content($post, $source_id, $trans_lang, $src_lang) {
        $source_post = get_post($source_id);
        if (!$source_post) {
            return false;
        }

        // If the post title was translated (differs from source), trust translate_post().
        if ($post->post_title !== $source_post->post_title) {
            return false;
        }

        // Title is same as English — allow known international titles (brand names, etc.)
        $international_titles = array('Blog', 'Api Shop');
        if (in_array($post->post_title, $international_titles, true)) {
            return false;
        }

        // For Elementor pages, post_content is just a simplified HTML fallback
        // and does NOT reflect the actual translated content in _elementor_data.
        // Comparing post_content would give false positives. Trust translate_post()
        // which translates _elementor_data directly.
        if (get_post_meta($post->ID, '_elementor_edit_mode', true) === 'builder') {
            // Title matches English and it's not an international title — untranslated
            return true;
        }

        // For non-Elementor pages, compare rendered content
        do_action('wpml_switch_language', $src_lang);
        $source_html = do_shortcode($source_post->post_content);
        do_action('wpml_switch_language', $trans_lang);
        $trans_html = do_shortcode($post->post_content);

        $source_text = $this->extract_text($source_html);
        $trans_text  = $this->extract_text($trans_html);

        // If either is too short, skip comparison (shortcode-only page with no output)
        if (strlen($source_text) < 30 && strlen($trans_text) < 30) {
            return false;
        }

        // If both texts are identical, content is clearly untranslated
        if ($source_text === $trans_text) {
            return true;
        }

        // Calculate similarity — if > 85% similar, it's essentially untranslated
        similar_text($source_text, $trans_text, $percent);
        if ($percent > 85) {
            return true;
        }

        return false;
    }

    /**
     * Extract visible text from HTML, normalizing whitespace.
     *
     * @param string $html HTML content
     * @return string Normalized plain text
     */
    private function extract_text($html) {
        // Remove script/style content
        $html = preg_replace('/<(script|style)[^>]*>.*?<\/\1>/si', '', $html);
        // Strip tags
        $text = wp_strip_all_tags($html);
        // Normalize whitespace
        $text = preg_replace('/\s+/', ' ', trim($text));
        return $text;
    }

    /**
     * Render the "translation pending" page with 503 status.
     *
     * @param WP_Post $post         Current post object
     * @param string  $current_lang Current WPML language code (e.g., 'es')
     * @param string  $default_lang Default WPML language code (e.g., 'en')
     */
    /**
     * Render the "translation in progress" page.
     *
     * Shared with the Polylang connector: the page itself has nothing to do with
     * WPML — same markup, same 503 + Retry-After, same UI strings in 16 languages
     * — so both gates render it from here instead of keeping two copies that
     * would drift apart.
     */
    public static function render_pending_page($post, $current_lang, $default_lang) {
        // Ask the caches to skip this page BEFORE the buffers are torn down.
        // Order matters and it cost a live test to find out: closing a cache
        // plugin's output buffer makes it finalise its caching decision there and
        // then, so a "do not cache" asked for afterwards arrives too late. Called
        // after the ob_end_clean() loop, LiteSpeed still answered
        // "public, max-age=3600" and happily cached the 503.
        Transleti_Seo_Gate::mark_pending_page_uncacheable();

        // Clear any output buffers
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        // Set 503 status with Retry-After header (1 hour)
        status_header(503);
        header('Retry-After: 3600');
        header('Content-Type: text/html; charset=utf-8');
        header('X-Robots-Tag: noindex, nofollow');

        // Build URLs for buttons
        $home_url = apply_filters('wpml_home_url', home_url('/'));

        // Original post URL (source language)
        do_action('wpml_switch_language', $default_lang);
        $source_id = apply_filters('wpml_object_id', $post->ID, $post->post_type, false, $default_lang);
        $original_url = $source_id ? get_permalink($source_id) : home_url('/');
        do_action('wpml_switch_language', $current_lang);

        // Language display names
        $lang_names = self::get_language_names();
        $current_lang_name = isset($lang_names[$current_lang]) ? $lang_names[$current_lang] : strtoupper($current_lang);
        $default_lang_name = isset($lang_names[$default_lang]) ? $lang_names[$default_lang] : strtoupper($default_lang);

        // Get translated UI strings for the pending page
        $lang_prefix = strtolower(substr($current_lang, 0, 2));
        $translations = self::get_ui_translations();
        $strings = isset($translations[$lang_prefix]) ? $translations[$lang_prefix] : $translations['en'];

        $title       = $strings['title'];
        $message     = $strings['message'];
        $btn_home    = $strings['btn_home'];
        $btn_original = sprintf($strings['btn_original'], $default_lang_name);
        $site_name   = get_bloginfo('name');

        // Enqueue CSS via WordPress API (current plugin path: assets/css/).
        wp_register_style('transleti-503', TRANSLETI_PLUGIN_URL . 'assets/css/transleti-503.css', array(), TRANSLETI_VERSION);

        ?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr(substr($current_lang, 0, 2)); ?>" translate="no" class="notranslate">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="google" content="notranslate">
    <title><?php echo esc_html($title . ' - ' . $site_name); ?></title>
    <?php wp_print_styles('transleti-503'); ?>
</head>
<body class="notranslate" translate="no">
    <div class="container">
        <div class="icon">
            <svg viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg">
                <path d="M12.87 15.07l-2.54-2.51.03-.03c1.74-1.94 2.98-4.17 3.71-6.53H17V4h-7V2H8v2H1v2h11.17C11.5 7.92 10.44 9.75 9 11.35 8.07 10.32 7.3 9.19 6.69 8h-2c.73 1.63 1.73 3.17 2.98 4.56l-5.09 5.02L4 19l5-5 3.11 3.11.76-2.04zM18.5 10h-2L12 22h2l1.12-3h4.75L21 22h2l-4.5-12zm-2.62 7l1.62-4.33L19.12 17h-3.24z"/>
            </svg>
        </div>
        <h1><?php echo esc_html($title); ?></h1>
        <p><?php echo esc_html($message); ?></p>
        <div class="buttons">
            <a href="<?php echo esc_url($home_url); ?>" class="btn btn-primary" rel="nofollow noopener">
                <?php echo esc_html($btn_home); ?>
            </a>
            <a href="<?php echo esc_url($original_url); ?>" class="btn btn-secondary" rel="nofollow noopener">
                <?php echo esc_html($btn_original); ?>
            </a>
        </div>
        <div class="footer">
            <?php echo esc_html($site_name); ?>
        </div>
    </div>
</body>
</html>
        <?php
    }

    /**
     * Get language display names.
     *
     * @return array Language code => display name
     */
    public static function get_language_names() {
        return apply_filters('transleti_language_names', array(
            'en' => 'English',
            'es' => 'Español',
            'es-ar' => 'Español (Argentina)',
            'pt-pt' => 'Português',
            'pt-br' => 'Português',
            'fr' => 'Français',
            'de' => 'Deutsch',
            'it' => 'Italiano',
            'nl' => 'Nederlands',
            'ru' => 'Русский',
            'ja' => '日本語',
            'zh-hans' => '中文',
            'zh-hant' => '中文',
            'ar' => 'العربية',
            'ko' => '한국어',
            'pl' => 'Polski',
            'tr' => 'Türkçe',
            'vi' => 'Tiếng Việt',
            'th' => 'ไทย',
            'sv' => 'Svenska',
            'da' => 'Dansk',
            'fi' => 'Suomi',
            'nb' => 'Norsk',
            'el' => 'Ελληνικά',
            'hi' => 'हिन्दी',
            'id' => 'Bahasa Indonesia',
            'ro' => 'Română',
            'hu' => 'Magyar',
            'cs' => 'Čeština',
            'uk' => 'Українська',
            'bg' => 'Български',
            'et' => 'Eesti',
        ));
    }

    /**
     * Get UI translations for the 503 pending page.
     *
     * @return array Language prefix => translated strings
     */
    public static function get_ui_translations() {
        return apply_filters('transleti_pending_page_translations', array(
            'en' => array(
                'title' => 'Page Not Yet Available',
                'message' => 'This page is not available in this language yet, but it will be available shortly.',
                'btn_home' => 'Go to Homepage',
                'btn_original' => 'View in %s',
            ),
            'es' => array(
                'title' => 'Página aún no disponible',
                'message' => 'Esta página aún no está disponible en este idioma, pero estará disponible en breve.',
                'btn_home' => 'Ir al inicio',
                'btn_original' => 'Ver en %s',
            ),
            'pt' => array(
                'title' => 'Página ainda não disponível',
                'message' => 'Esta página ainda não está disponível neste idioma, mas estará disponível em breve.',
                'btn_home' => 'Ir para o início',
                'btn_original' => 'Ver em %s',
            ),
            'fr' => array(
                'title' => 'Page pas encore disponible',
                'message' => 'Cette page n\'est pas encore disponible dans cette langue, mais elle le sera bientôt.',
                'btn_home' => 'Aller à l\'accueil',
                'btn_original' => 'Voir en %s',
            ),
            'de' => array(
                'title' => 'Seite noch nicht verfügbar',
                'message' => 'Diese Seite ist in dieser Sprache noch nicht verfügbar, wird aber in Kürze verfügbar sein.',
                'btn_home' => 'Zur Startseite',
                'btn_original' => 'Auf %s ansehen',
            ),
            'it' => array(
                'title' => 'Pagina non ancora disponibile',
                'message' => 'Questa pagina non è ancora disponibile in questa lingua, ma sarà disponibile a breve.',
                'btn_home' => 'Vai alla home',
                'btn_original' => 'Visualizza in %s',
            ),
            'nl' => array(
                'title' => 'Pagina nog niet beschikbaar',
                'message' => 'Deze pagina is nog niet beschikbaar in deze taal, maar zal binnenkort beschikbaar zijn.',
                'btn_home' => 'Naar de homepage',
                'btn_original' => 'Bekijk in %s',
            ),
            'ru' => array(
                'title' => 'Страница пока недоступна',
                'message' => 'Эта страница пока недоступна на этом языке, но скоро будет доступна.',
                'btn_home' => 'На главную',
                'btn_original' => 'Просмотреть на %s',
            ),
            'ja' => array(
                'title' => 'ページはまだ利用できません',
                'message' => 'このページはまだこの言語では利用できませんが、まもなく利用可能になります。',
                'btn_home' => 'ホームページへ',
                'btn_original' => '%sで見る',
            ),
            'zh' => array(
                'title' => '页面尚未可用',
                'message' => '此页面目前尚未提供此语言版本，但很快就会提供。',
                'btn_home' => '返回首页',
                'btn_original' => '查看%s版本',
            ),
            'ar' => array(
                'title' => 'الصفحة غير متوفرة بعد',
                'message' => 'هذه الصفحة غير متوفرة بهذه اللغة حتى الآن، لكنها ستكون متاحة قريباً.',
                'btn_home' => 'الذهاب للرئيسية',
                'btn_original' => 'عرض بـ %s',
            ),
            'ko' => array(
                'title' => '페이지를 아직 사용할 수 없습니다',
                'message' => '이 페이지는 아직 이 언어로 제공되지 않지만 곧 제공될 예정입니다.',
                'btn_home' => '홈페이지로 이동',
                'btn_original' => '%s로 보기',
            ),
            'pl' => array(
                'title' => 'Strona jeszcze niedostępna',
                'message' => 'Ta strona nie jest jeszcze dostępna w tym języku, ale wkrótce będzie.',
                'btn_home' => 'Przejdź do strony głównej',
                'btn_original' => 'Zobacz w %s',
            ),
            'tr' => array(
                'title' => 'Sayfa henüz mevcut değil',
                'message' => 'Bu sayfa henüz bu dilde mevcut değil, ancak yakında mevcut olacak.',
                'btn_home' => 'Ana sayfaya git',
                'btn_original' => '%s dilinde görüntüle',
            ),
            'sv' => array(
                'title' => 'Sidan är inte tillgänglig än',
                'message' => 'Den här sidan är inte tillgänglig på detta språk ännu, men kommer snart att vara det.',
                'btn_home' => 'Gå till startsidan',
                'btn_original' => 'Visa på %s',
            ),
            'da' => array(
                'title' => 'Siden er ikke tilgængelig endnu',
                'message' => 'Denne side er ikke tilgængelig på dette sprog endnu, men vil snart være det.',
                'btn_home' => 'Gå til forsiden',
                'btn_original' => 'Se på %s',
            ),
            'fi' => array(
                'title' => 'Sivu ei ole vielä saatavilla',
                'message' => 'Tämä sivu ei ole vielä saatavilla tällä kielellä, mutta se tulee pian.',
                'btn_home' => 'Siirry etusivulle',
                'btn_original' => 'Näytä kielellä %s',
            ),
            'nb' => array(
                'title' => 'Siden er ikke tilgjengelig ennå',
                'message' => 'Denne siden er ikke tilgjengelig på dette språket ennå, men vil snart være det.',
                'btn_home' => 'Gå til forsiden',
                'btn_original' => 'Se på %s',
            ),
            'el' => array(
                'title' => 'Η σελίδα δεν είναι διαθέσιμη ακόμα',
                'message' => 'Αυτή η σελίδα δεν είναι διαθέσιμη σε αυτή τη γλώσσα ακόμα, αλλά θα είναι σύντομα.',
                'btn_home' => 'Μετάβαση στην αρχική',
                'btn_original' => 'Προβολή στα %s',
            ),
            'hi' => array(
                'title' => 'पृष्ठ अभी उपलब्ध नहीं है',
                'message' => 'यह पृष्ठ अभी इस भाषा में उपलब्ध नहीं है, लेकिन जल्द ही उपलब्ध होगा।',
                'btn_home' => 'होमपेज पर जाएं',
                'btn_original' => '%s में देखें',
            ),
            'th' => array(
                'title' => 'หน้านี้ยังไม่พร้อมใช้งาน',
                'message' => 'หน้านี้ยังไม่พร้อมใช้งานในภาษานี้ แต่จะพร้อมใช้งานเร็วๆ นี้',
                'btn_home' => 'ไปที่หน้าแรก',
                'btn_original' => 'ดูใน %s',
            ),
            'vi' => array(
                'title' => 'Trang chưa có sẵn',
                'message' => 'Trang này chưa có sẵn bằng ngôn ngữ này, nhưng sẽ sớm có.',
                'btn_home' => 'Về trang chủ',
                'btn_original' => 'Xem bằng %s',
            ),
            'id' => array(
                'title' => 'Halaman belum tersedia',
                'message' => 'Halaman ini belum tersedia dalam bahasa ini, tetapi akan segera tersedia.',
                'btn_home' => 'Ke beranda',
                'btn_original' => 'Lihat dalam %s',
            ),
            'uk' => array(
                'title' => 'Сторінка ще не доступна',
                'message' => 'Ця сторінка ще не доступна цією мовою, але незабаром буде.',
                'btn_home' => 'На головну',
                'btn_original' => 'Переглянути на %s',
            ),
            'cs' => array(
                'title' => 'Stránka zatím není k dispozici',
                'message' => 'Tato stránka zatím není k dispozici v tomto jazyce, ale brzy bude.',
                'btn_home' => 'Přejít na úvodní stránku',
                'btn_original' => 'Zobrazit v %s',
            ),
            'ro' => array(
                'title' => 'Pagina nu este încă disponibilă',
                'message' => 'Această pagină nu este încă disponibilă în această limbă, dar va fi în curând.',
                'btn_home' => 'Mergi la pagina principală',
                'btn_original' => 'Vezi în %s',
            ),
            'hu' => array(
                'title' => 'Az oldal még nem érhető el',
                'message' => 'Ez az oldal még nem érhető el ezen a nyelven, de hamarosan elérhető lesz.',
                'btn_home' => 'Ugrás a kezdőlapra',
                'btn_original' => 'Megtekintés %s nyelven',
            ),
            'ca' => array(
                'title' => 'Pàgina encara no disponible',
                'message' => 'Aquesta pàgina encara no està disponible en aquest idioma, però ho estarà aviat.',
                'btn_home' => 'Anar a l\'inici',
                'btn_original' => 'Veure en %s',
            ),
            'bg' => array(
                'title' => 'Страницата все още не е налична',
                'message' => 'Тази страница все още не е налична на този език, но скоро ще бъде.',
                'btn_home' => 'Към началната страница',
                'btn_original' => 'Вижте на %s',
            ),
            'et' => array(
                'title' => 'Leht pole veel saadaval',
                'message' => 'See leht pole veel selles keeles saadaval, kuid on peagi saadaval.',
                'btn_home' => 'Mine avalehele',
                'btn_original' => 'Vaata %s keeles',
            ),
        ));
    }
}

