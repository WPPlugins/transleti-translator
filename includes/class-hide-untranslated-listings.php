<?php

if (!defined('ABSPATH')) {
    die;
}

class Transleti_Hide_Untranslated_Listings {
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB


    public function __construct() {
        // Block untranslated singular pages (listings, products, posts, pages)
        add_action('template_redirect', array($this, 'maybe_show_translation_pending_page'), 5);

        // Only advertise to search engines what the gate actually serves. The
        // XML sitemap and the hreflang tags used to list every page in every
        // language, including the ones still behind the 503 "translation
        // pending" page. On a large catalogue that was most of the sitemap, and
        // a crawler that meets that many 503s slows down on the WHOLE site, the
        // translated pages included. A page now enters the sitemap and the
        // hreflang set of each language as soon as the gate lets it through.
        add_filter('trp_add_language_url_to_sitemap', array($this, 'sitemap_only_served_languages'), 10, 3);
        add_filter('trp-exclude-hreflang', array($this, 'take_over_hreflang'), 10, 2);
        add_action('wp_head', array($this, 'print_served_hreflang'), 10);
    }

    /** @var array|null Crawl registry, loaded once per request. */
    private $crawl_state = null;

    /** @var array Language-wide readiness, per language, for this request. */
    private $language_ready = array();

    /** @var array|null Slug => post ID of the published protected posts. */
    private $ids_by_slug = null;

    /**
     * Check if critical content is translated, if not show a friendly pending page
     */
    public function maybe_show_translation_pending_page() {
        if (is_admin()) return;

        // Contexts we protect: a single post/page/product, AND the blog listing
        // and archives. The listing was previously skipped (only is_singular()
        // was allowed), so /es/ on a blog-home site was served fully untranslated
        // — the visitor's first page, and the one Google reaches first.
        $is_listing = ( is_home() || is_archive() || is_post_type_archive() ) && ! is_singular();
        if (!is_singular() && !$is_listing) return;

        // Allow TranslatePress crawl/scan and editor to access pages (needed to detect strings)
        if (isset($_GET['trp-edit-translation']) || isset($_GET['trp-string-translation'])) return; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only TRP editor detection
        // TranslatePress's own form-handling round trip (?trp-form-language=xx):
        // it is how a form submitted on a translated page gets processed and the
        // user redirected back. Holding it at a 503 breaks contact/checkout forms,
        // so let TranslatePress finish its flow.
        if (isset($_GET['trp-form-language'])) return; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only TRP form flow detection
        if (defined('TRP_CRAWL_REQUEST') && TRP_CRAWL_REQUEST) return;
        if (isset($_SERVER['HTTP_USER_AGENT']) && strpos(sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])), 'TranslatePress') !== false) return; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only bot detection
        // Allow CLI processes (crawl scripts)
        if (php_sapi_name() === 'cli' || defined('WP_CLI')) return;
        // Allow TranslatePress AJAX requests
        if (defined('DOING_AJAX') && DOING_AJAX && isset($_REQUEST['action']) && strpos(sanitize_text_field(wp_unslash($_REQUEST['action'])), 'trp_') === 0) return; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only AJAX action detection
        // Allow crawl with secret parameter (for custom crawl scripts)
        $crawl_secret = get_option('transleti_crawl_secret', '');
        if (!empty($crawl_secret) && isset($_GET['trp_crawl']) && sanitize_text_field(wp_unslash($_GET['trp_crawl'])) === $crawl_secret) return; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only crawl secret check
        // Allow internal requests from localhost (crawl from same server)
        $remote_ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (in_array($remote_ip, array('127.0.0.1', '::1', isset($_SERVER['SERVER_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['SERVER_ADDR'])) : ''), true)) return;
        // Allow POST requests (form submissions, WooCommerce checkout, etc.)
        if (isset($_SERVER['REQUEST_METHOD']) && sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) === 'POST') return;

        // Skip for default language
        $lang = $this->get_current_language_code();
        $settings = get_option('trp_settings', array());
        $default = isset($settings['default-language']) ? $settings['default-language'] : 'en_US';

        // Normalize language code to match TRP's actual setting.
        // trp_get_current_language() or URL fallback may return fi_FI, uk_UA etc.
        // but TRP settings may use fi, uk (2-letter). Dictionary tables use the TRP setting code.
        $trp_languages = isset($settings['translation-languages']) ? $settings['translation-languages'] : array();
        if (!in_array($lang, $trp_languages, true)) {
            // Try lowercase match first
            $lang_lower = strtolower($lang);
            foreach ($trp_languages as $trp_lang) {
                if (strtolower($trp_lang) === $lang_lower) {
                    $lang = $trp_lang;
                    break;
                }
            }
            // If still not found, match by 2-letter prefix (fi_FI → fi, uk_UA → uk)
            if (!in_array($lang, $trp_languages, true)) {
                $prefix = strtolower(substr($lang, 0, 2));
                foreach ($trp_languages as $trp_lang) {
                    if (strtolower(substr($trp_lang, 0, 2)) === $prefix) {
                        $lang = $trp_lang;
                        break;
                    }
                }
            }
        }

        // Normalize both for comparison (lowercase, underscore)
        $lang_normalized = strtolower(str_replace('-', '_', $lang));
        $default_normalized = strtolower(str_replace('-', '_', $default));

        // Skip if current language matches default language
        if ($lang_normalized === $default_normalized) return;

        // Also skip if just the 2-letter code matches (e.g., en_US and en_GB are both English)
        // Only if the default is the base language (uncomment if needed)
        // if (substr($lang_normalized, 0, 2) === substr($default_normalized, 0, 2)) return;

        // Blog listing / archives: there is no single post to inspect, so the
        // readiness signal is the language itself — the listing was rendered and
        // crawled at least once and nothing is left pending for it. Uses the same
        // reliable measure as post bodies (see language_content_ready()).
        if ($is_listing) {
            if ($this->language_content_ready($lang)) {
                return;
            }
            transleti_log(sprintf('[Transleti-TRP-503] blocked listing lang=%s', $lang));
            $this->render_pending_page(null, $lang, $default);
            exit;
        }

        global $post;
        if (!$post) return;

        // Check what types to protect (configurable via filter)
        $protected_types = apply_filters('transleti_protected_post_types', array('hp_listing', 'product', 'post', 'page'));
        if (!in_array($post->post_type, $protected_types)) return;

        // Skip WooCommerce essential pages (cart, checkout, my-account, shop) — must remain accessible
        if (function_exists('wc_get_page_id')) {
            $wc_page_ids = array(
                wc_get_page_id('cart'),
                wc_get_page_id('checkout'),
                wc_get_page_id('myaccount'),
                wc_get_page_id('shop'),
            );
            if (in_array($post->ID, $wc_page_ids, true)) return;
        }

        // Check if this is the front page / home page
        $is_front = is_front_page() || is_home();

        // Get SEO title and description
        $title_to_check = '';
        $description = '';

        // For front page, check SEO plugin global options first
        if ($is_front) {
            // Try SEOPress
            $seopress_titles = get_option('seopress_titles_option_name', array());
            if (!empty($seopress_titles['seopress_titles_home_site_title'])) {
                $title_to_check = $seopress_titles['seopress_titles_home_site_title'];
                $site_title = get_bloginfo('name');
                $sep = !empty($seopress_titles['seopress_titles_sep']) ? $seopress_titles['seopress_titles_sep'] : '-';
                $title_to_check = str_replace('%%sitetitle%%', $site_title, $title_to_check);
                $title_to_check = str_replace('%%sep%%', $sep, $title_to_check);
                $title_to_check = str_replace('%%tagline%%', get_bloginfo('description'), $title_to_check);
                $title_to_check = trim($title_to_check);
            }
            if (!empty($seopress_titles['seopress_titles_home_site_desc'])) {
                $description = $seopress_titles['seopress_titles_home_site_desc'];
            }

            // Try Yoast SEO
            if (empty($title_to_check)) {
                $yoast_titles = get_option('wpseo_titles', array());
                if (!empty($yoast_titles['title-home-wpseo'])) {
                    $title_to_check = str_replace(
                        array('%%sitename%%', '%%sep%%', '%%sitedesc%%'),
                        array(get_bloginfo('name'), '-', get_bloginfo('description')),
                        $yoast_titles['title-home-wpseo']
                    );
                }
            }
            if (empty($description)) {
                $yoast_titles = get_option('wpseo_titles', array());
                if (!empty($yoast_titles['metadesc-home-wpseo'])) {
                    $description = $yoast_titles['metadesc-home-wpseo'];
                }
            }

            // Try Rank Math
            if (empty($title_to_check)) {
                $rm_titles = get_option('rank-math-options-titles', array());
                if (!empty($rm_titles['homepage_title'])) {
                    $title_to_check = str_replace(
                        array('%sitename%', '%sep%', '%sitedesc%'),
                        array(get_bloginfo('name'), '-', get_bloginfo('description')),
                        $rm_titles['homepage_title']
                    );
                }
            }
            if (empty($description)) {
                $rm_titles = get_option('rank-math-options-titles', array());
                if (!empty($rm_titles['homepage_description'])) {
                    $description = $rm_titles['homepage_description'];
                }
            }
        }

        // Fallback to post meta from any SEO plugin, then post title
        if (empty($title_to_check)) {
            $seo_title = $this->active_seo_meta($post->ID, 'title');
            $title_to_check = !empty($seo_title) ? $seo_title : $post->post_title;
        }

        // For front page, always also check post_title separately (SEO title may be a template)
        // A SEO *template* (e.g. "TransLeti %page% - ", "%%title%% %%sep%% %%sitename%%")
        // is never translated as a literal string: the SEO plugin resolves the
        // placeholders at render time from the post title, which we DO translate.
        // Checking it verbatim blocked every page forever. Treat it as satisfied.
        if ($this->is_seo_template($title_to_check)) {
            $title_to_check = '';
        }

        if ($is_front && !empty($post->post_title) && $title_to_check !== $post->post_title) {
            $has_title = $this->has_translation($title_to_check, $lang) && $this->has_translation($post->post_title, $lang);
        } else {
            $has_title = empty($title_to_check) || $this->has_translation($title_to_check, $lang);
        }

        // The browser <title> is a COMPOSITE string ("Page title - Site name"),
        // which TranslatePress stores and translates as its own entry — separate
        // from the bare post title. Checking only the bare title let pages through
        // with an English <title> (the composite row still empty), which is the one
        // thing this gate exists to prevent. So: if the composite row exists and is
        // not translated yet, the title is NOT ready.
        if ($has_title && !empty($post->post_title)) {
            $has_title = $this->composite_title_ready($post->post_title, $lang);
        }


        // Fallback for description: post meta from any SEO plugin, then excerpt
        // Only check explicitly set descriptions (SEO meta or excerpt)
        // Don't generate snippets from content - they won't match translation DB entries
        if (empty($description)) {
            $seo_desc = $this->active_seo_meta($post->ID, 'description');

            if (!empty($seo_desc)) {
                $description = $seo_desc;
            } elseif (!empty($post->post_excerpt) && strlen($post->post_excerpt) > 30) {
                // Only check excerpt if it's meaningful (>30 chars)
                // Skip short auto-generated excerpts (e.g., HivePress "Vendor: info.")
                $description = $post->post_excerpt;
            }
            // For front page, fall back to site tagline (shown by most themes)
            if (empty($description) && $is_front) {
                $tagline = get_bloginfo('description');
                if (!empty($tagline) && mb_strlen($tagline) > 5) {
                    $description = $tagline;
                }
            }
            // No fallback to content snippet - it won't match translations
        }
        if ($this->is_seo_template($description)) {
            $description = '';
        }
        // Only demand a translation for text TranslatePress actually tracks. Some
        // SEO values never reach its tables at all (real case: Rank Math's
        // homepage meta description, absent from trp_dictionary AND trp_gettext in
        // every language). Requiring those means waiting for something that can
        // never arrive — a permanent 503. If TranslatePress has no record of the
        // string, there is nothing to wait for.
        //
        // But "not tracked" also describes a page that simply has not been crawled
        // in this language yet: its strings are recorded by that crawl. Letting it
        // through then served the English description (and the page cache kept
        // it for days). So the exception only applies once the page has been
        // crawled in this language.
        $has_description = empty($description)
            || (!$this->string_is_tracked($description, $lang) && $this->page_was_crawled($post, $lang))
            || $this->has_translation($description, $lang);

        // Body content: decided further down by language_content_ready(). The
        // older per-segment heuristic is diagnostics only (see the log below).
        $has_content = false;

        // GATE POLICY — SEO-first, everything else relaxed.
        //
        // The only reason to hold a page back is to stop Google indexing it with
        // an untranslated SEO title/description. A few leftover strings in the
        // body do NOT justify a 503: they fill in on the next cron pass and cost
        // nothing in ranking, while a page stuck behind 503 costs traffic.
        //
        // So the gate is exactly: translated SEO title + translated SEO
        // description. The slug and body-content heuristics are still computed
        // (they are logged below, which is how a "stuck" language gets
        // diagnosed) but they no longer block — has_content_translations() in
        // particular is a ratio heuristic that reported 0 for languages whose
        // dictionary was 100% translated (real case: /fi/ at 103/103).
        // Every protected page must also have HAD ITS OWN TEXT translated, not
        // just its SEO fields. "No pending strings for this language" is not
        // enough on its own: a page that was never rendered in this language has
        // no strings recorded at all, so it looks finished while being served
        // entirely in the source language (real case: /es/about/ served in
        // English). language_content_ready() therefore also requires THIS page to
        // have been crawled in THIS language.
        if ($has_title && $has_description) {
            $has_content = $this->language_content_ready($lang, (int) $post->ID);
        }

        if ($has_title && $has_description && $has_content) {
            return;
        }

        // Why a page is still held back (useful when a language looks "stuck").
        //
        // The slug and body-content heuristics do not take part in the decision
        // (see GATE POLICY above): they only describe the page in this log line,
        // and transleti_log() writes nothing unless WP_DEBUG is on. They used to
        // be computed up front on every request regardless, and the body one is
        // expensive: an unindexed lookup per text segment, up to 30 per page,
        // each reading the whole dictionary of the language. On a catalogue with
        // 60k strings per language that was 0.1 to 4 seconds of database time on
        // every uncached view of a translated page, for a value that was then
        // thrown away. They now run only when the line is really written, and
        // produce the same values it always showed.
        if (defined('WP_DEBUG') && WP_DEBUG) {
            // Front page: the URL is just /es_es/, there is no slug to translate.
            $has_slug = $is_front ? true : $this->has_slug_translation($post->post_name, $lang);
            if (!($has_title && $has_description)) {
                $has_content = $this->has_content_translations($post, $lang);
            }
            transleti_log(sprintf(
                '[Transleti-TRP-503] blocked lang=%s post=%d title=%s slug=%s desc=%s content=%s',
                $lang, (int) $post->ID,
                $has_title ? '1' : '0', $has_slug ? '1' : '0',
                $has_description ? '1' : '0', $has_content ? '1' : '0'
            ));
        }

        // Show pending translation page
        $this->render_pending_page($post, $lang, $default);
        exit;
    }

    /**
     * Render the "translation pending" page with 503 status
     */
    /**
     * Does TranslatePress even know about this string?
     *
     * A string it never recorded can never be translated by the pipeline, so
     * blocking a page until it is translated would block it forever.
     *
     * @param string $text
     * @param string $lang
     * @return bool
     */
    private function page_was_crawled($post, $lang) {
        if (!($post instanceof WP_Post)) {
            return true;
        }
        $state = get_option('transleti_trp_crawl_state', array());
        if (!is_array($state) || empty($state)) {
            // No crawler data at all (another crawler, or none yet): keep the
            // old behaviour rather than holding every page.
            return true;
        }
        return isset($state[$lang . '|post_' . $post->ID]);
    }

    private function string_is_tracked($text, $lang) {
        global $wpdb;

        $text = trim((string) $text);
        if ($text === '') {
            return false;
        }

        $settings = get_option('trp_settings', array());
        $default  = isset($settings['default-language']) ? $settings['default-language'] : 'en_US';

        foreach (array(
            $wpdb->prefix . 'trp_dictionary_' . strtolower($default) . '_' . strtolower($lang),
            $wpdb->prefix . 'trp_gettext_' . strtolower($lang),
        ) as $table) {
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
                continue;
            }
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from language codes, verified above.
            if ((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$table}` WHERE original = %s", $text)) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Is this language's page text actually finished?
     *
     * Replaces the old segment-matching heuristic, which compared sentences taken
     * from the RAW post_content against TranslatePress's dictionary. The
     * dictionary stores strings as they appear in the RENDERED HTML (after
     * Gutenberg, shortcodes and the theme), so those rarely match: it reported
     * "no content translated" for languages whose dictionary was 100% done
     * (real case: /fi/ at 103/103).
     *
     * The reliable signal is TranslatePress's own bookkeeping: a language is
     * ready when it has strings recorded (so a page really was rendered in it)
     * and none of them is still pending. Optionally scoped to one page via the
     * crawler state, so a post is only cleared once that page was rendered in
     * this language.
     *
     * @param string $lang    Language code (e.g. es_ES).
     * @param int    $post_id Optional page to require as crawled.
     * @return bool
     */
    private function language_content_ready($lang, $post_id = 0) {
        global $wpdb;

        $settings = get_option('trp_settings', array());
        $default  = isset($settings['default-language']) ? $settings['default-language'] : 'en_US';
        $table    = $wpdb->prefix . 'trp_dictionary_' . strtolower($default) . '_' . strtolower($lang);

        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
            return false; // no table yet → nothing has been translated
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from language codes, existence verified above.
        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$table}`");
        if ($total === 0) {
            return false; // never rendered in this language
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- same as above.
        $pending = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM `{$table}` WHERE translated IS NULL OR translated = ''"
        );

        // Demand "almost everything", not "absolutely everything". The crawler is
        // always discovering new strings, so a strict pending == 0 is true only
        // for brief moments and pages would flip between 200 and 503 on reload.
        // 95% translated means the page reads correctly; the last few strings land
        // on the next pass.
        if ($total > 0 && ( ( $total - $pending ) / $total ) < 0.95) {
            return false;
        }

        // Scoped check: has this particular page been rendered in this language?
        // Without it a post could be cleared by other pages' strings alone.
        if ($post_id > 0) {
            $crawl_state = get_option('transleti_trp_crawl_state', array());
            // Keys are "{lang}|post_{id}" (see crawl_pages / get_crawlable_urls) —
            // NOT the bare id.
            if (is_array($crawl_state) && !empty($crawl_state)
                && !isset($crawl_state[$lang . '|post_' . $post_id])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Is the composite document title ready for this language?
     *
     * TranslatePress stores the rendered <title> ("Post title - Site name") as
     * its own dictionary row, independent of the bare post title. If that row
     * exists but is still empty, the page would render an English <title> — bad
     * for indexing and the exact case this gate must catch.
     *
     * Returns true when no such row exists yet (nothing to wait for) or when it
     * is already translated.
     *
     * @param string $post_title
     * @param string $lang
     * @return bool
     */
    private function composite_title_ready($post_title, $lang) {
        global $wpdb;

        $trp_settings = get_option('trp_settings', array());
        $default      = isset($trp_settings['default-language']) ? $trp_settings['default-language'] : 'en_US';
        $table        = $wpdb->prefix . 'trp_dictionary_' . strtolower($default) . '_' . strtolower($lang);
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
            return true;
        }

        // Rows that START with the post title but are longer than it: those are
        // the composite variants ("… - Site", "… | Site", "… – Site").
        $like = $wpdb->esc_like(trim($post_title)) . '%';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name derived from language codes and verified above.
        $pending = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM `{$table}`
              WHERE original LIKE %s
                AND CHAR_LENGTH(original) > %d
                AND (translated IS NULL OR translated = '')",
            $like,
            mb_strlen(trim($post_title))
        ));

        return $pending === 0;
    }

    /**
     * SEO title/description for a post, read ONLY from the SEO plugin that is
     * actually active.
     *
     * Reading every known meta key regardless of what is installed is unsafe:
     * a site that once used another SEO plugin keeps its meta rows behind, and
     * that stale text is never rendered — so it can never be translated, and the
     * gate would hold the page in 503 forever. (Real case: leftover
     * `_aioseo_description` on a site running Rank Math.)
     *
     * @param int    $post_id
     * @param string $what 'title' | 'description'
     * @return string
     */
    private function active_seo_meta($post_id, $what) {
        $map = array(
            // plugin active check                            title key                description key
            'seopress' => array(
                defined('SEOPRESS_VERSION') || function_exists('seopress_init'),
                '_seopress_titles_title', '_seopress_titles_desc',
            ),
            'yoast' => array(
                defined('WPSEO_VERSION') || class_exists('WPSEO_Options'),
                '_yoast_wpseo_title', '_yoast_wpseo_metadesc',
            ),
            'rankmath' => array(
                defined('RANK_MATH_VERSION') || class_exists('RankMath'),
                'rank_math_title', 'rank_math_description',
            ),
            'aioseo' => array(
                defined('AIOSEO_VERSION') || function_exists('aioseo'),
                '_aioseo_title', '_aioseo_description',
            ),
        );

        foreach ($map as $entry) {
            if (empty($entry[0])) {
                continue; // plugin not active → its leftover meta is not rendered
            }
            $key   = ('title' === $what) ? $entry[1] : $entry[2];
            $value = get_post_meta($post_id, $key, true);
            if (!empty($value)) {
                return (string) $value;
            }
        }

        return '';
    }

    /**
     * Is this an SEO title/description TEMPLATE rather than real text?
     *
     * SEO plugins store patterns such as "TransLeti %page% - ",
     * "%%title%% %%sep%% %%sitename%%" or "%title% | %sitename%" and resolve the
     * placeholders when the page renders — using the post title, which the plugin
     * already translates. The literal template is never translated as a string, so
     * requiring a translation for it kept every page in 503 forever.
     *
     * @param string $text
     * @return bool
     */
    private function is_seo_template($text) {
        $text = trim((string) $text);
        if ($text === '') {
            return false;
        }
        // %%var%% (Yoast/SEOPress) or %var% (SEOPress/RankMath/AIOSEO).
        if (!preg_match('/%{1,2}[a-z0-9_-]+%{1,2}/i', $text)) {
            return false;
        }
        // Strip the placeholders and separators; if barely any real words are left,
        // it is a template, not a sentence a translator would work on.
        $stripped = preg_replace('/%{1,2}[a-z0-9_-]+%{1,2}/i', '', $text);
        $stripped = trim(preg_replace('/[\s\|\-–—:»«>·,]+/u', ' ', (string) $stripped));
        return mb_strlen($stripped) < 25;
    }

    private function render_pending_page($post, $current_lang, $default_lang) {
        // Before the buffers go: closing a cache plugin's output buffer makes it
        // finalise its caching decision on the spot, so asking afterwards is too
        // late. See the shared method.
        Transleti_Seo_Gate::mark_pending_page_uncacheable();

        // Clear any output buffers to prevent TranslatePress from processing
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        // Disable TranslatePress translation for this output
        if (has_filter('trp_stop_translating_page')) {
            add_filter('trp_stop_translating_page', '__return_true', 99999);
        }

        // Set 503 status with Retry-After header (1 hour)
        status_header(503);
        header('Retry-After: 3600');
        header('Content-Type: text/html; charset=utf-8');
        header('X-Robots-Tag: noindex, nofollow');

        // Get URLs for buttons - simple approach using current URL
        $current_request_uri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';
        // Subdirectory install: drop the install path here, re-add it to the base below.
        $current_request_uri = Transleti_Url_Converter::strip_home_path( $current_request_uri );

        // Get base site URL without any language prefix
        // Use site_url() which is less likely to be modified by TranslatePress
        $site_base = site_url();

        // Also try to get from options directly as fallback
        if (empty($site_base)) {
            $site_base = get_option('siteurl');
        }

        // Aggressively remove any language prefix that might be present
        $site_base = preg_replace('#/[a-z]{2}[-_][a-z]{2}/?$#i', '', $site_base);
        $site_base = preg_replace('#/[a-z]{2}/?$#i', '', $site_base);
        // Also remove from middle of URL in case it's there
        $site_base = preg_replace('#/[a-z]{2}[-_][a-z]{2}/#i', '/', $site_base);
        $site_base = preg_replace('#/[a-z]{2}/#i', '/', $site_base);
        $site_base = rtrim($site_base, '/');

        // Ensure we have a clean base (just protocol + domain)
        $parsed = wp_parse_url($site_base);
        if (isset($parsed['scheme']) && isset($parsed['host'])) {
            $site_base = $parsed['scheme'] . '://' . $parsed['host'];
            if (isset($parsed['port'])) {
                $site_base .= ':' . $parsed['port'];
            }
        }
        $site_base .= Transleti_Url_Converter::home_path();

        // Get URL slugs from TranslatePress settings (es_ES → "es", pt_BR → "pt-br", etc.)
        $trp_settings   = get_option( 'trp_settings', array() );
        $trp_url_slugs  = isset( $trp_settings['url-slugs'] ) ? $trp_settings['url-slugs'] : array();

        $current_lang_slug = isset( $trp_url_slugs[ $current_lang ] ) ? $trp_url_slugs[ $current_lang ] : strtolower( substr( $current_lang, 0, 2 ) );
        $default_lang_slug = isset( $trp_url_slugs[ $default_lang ] ) ? $trp_url_slugs[ $default_lang ] : strtolower( substr( $default_lang, 0, 2 ) );

        // Home URL for current language
        $home_url = $site_base . '/' . $current_lang_slug . '/?trp-form-language=' . $current_lang;

        // Original URL: strip any known language slug prefix from URI, then add default
        // Build regex pattern from all configured URL slugs to match any prefix
        $all_slugs = array_map( 'preg_quote', array_values( $trp_url_slugs ) );
        if ( ! empty( $all_slugs ) ) {
            $slugs_pattern = '#^/(' . implode( '|', $all_slugs ) . ')/#i';
            $original_path = preg_replace( $slugs_pattern, '/', $current_request_uri );
        } else {
            // Fallback: strip common patterns (2-letter, 2-letter hyphen 2-letter)
            $original_path = preg_replace( '#^/[a-z]{2}[-_][a-z]{2}/#i', '/', $current_request_uri );
            $original_path = preg_replace( '#^/[a-z]{2}/#i', '/', $current_request_uri );
        }

        // Add default language prefix (unless default language has no slug in URL)
        $default_has_slug = isset( $trp_settings['add-subdirectory-to-default-language'] ) && $trp_settings['add-subdirectory-to-default-language'] === 'yes';
        if ( $default_has_slug ) {
            $original_url = $site_base . '/' . $default_lang_slug . $original_path;
        } else {
            $original_url = $site_base . $original_path;
        }

        // Get language display names (extendable via filter)
        $lang_names = apply_filters('transleti_language_names', array(
            'en_US' => 'English',
            'en_GB' => 'English',
            'en_AU' => 'English',
            'en_CA' => 'English',
            'en_IE' => 'English',
            'en_NZ' => 'English',
            'en_SG' => 'English',
            'es_ES' => 'Español',
            'es_MX' => 'Español',
            'pt_PT' => 'Português',
            'pt_BR' => 'Português',
            'fr_FR' => 'Français',
            'fr_CA' => 'Français',
            'de_DE' => 'Deutsch',
            'de_AT' => 'Deutsch',
            'it_IT' => 'Italiano',
            'nl_NL' => 'Nederlands',
            'nl_BE' => 'Nederlands',
            'ru_RU' => 'Русский',
            'ja' => '日本語',
            'zh_CN' => '中文',
            'zh_TW' => '中文',
            'ar' => 'العربية',
            'ko_KR' => '한국어',
            'pl_PL' => 'Polski',
            'tr_TR' => 'Türkçe',
            'vi' => 'Tiếng Việt',
            'th' => 'ไทย',
            'sv_SE' => 'Svenska',
            'da_DK' => 'Dansk',
            'fi' => 'Suomi',
            'nb_NO' => 'Norsk',
            'el' => 'Ελληνικά',
            'he_IL' => 'עברית',
            'hi_IN' => 'हिन्दी',
            'id_ID' => 'Bahasa Indonesia',
            'ms_MY' => 'Bahasa Melayu',
            'ro_RO' => 'Română',
            'hu_HU' => 'Magyar',
            'cs_CZ' => 'Čeština',
            'sk_SK' => 'Slovenčina',
            'uk' => 'Українська',
            'bg_BG' => 'Български',
            'hr' => 'Hrvatski',
            'sr_RS' => 'Српски',
            'sl_SI' => 'Slovenščina',
            'et' => 'Eesti',
            'lv' => 'Latviešu',
            'lt_LT' => 'Lietuvių',
            'ca' => 'Català',
            'eu' => 'Euskara',
            'gl_ES' => 'Galego',
        ));

        $current_lang_name = isset($lang_names[$current_lang]) ? $lang_names[$current_lang] : $current_lang;
        $default_lang_name = isset($lang_names[$default_lang]) ? $lang_names[$default_lang] : $default_lang;

        // Translations for the pending page (by language code prefix)
        // Extendable via filter 'transleti_pending_page_translations'
        $lang_prefix = strtolower(substr($current_lang, 0, 2));
        $translations = apply_filters('transleti_pending_page_translations', array(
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
            'he' => array(
                'title' => 'הדף עדיין לא זמין',
                'message' => 'דף זה עדיין לא זמין בשפה זו, אך יהיה זמין בקרוב.',
                'btn_home' => 'עבור לדף הבית',
                'btn_original' => 'צפה ב%s',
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
        ), $current_lang);

        // Get strings for current language, fallback to English
        // New languages can be added via filter 'transleti_pending_page_translations'
        $strings = isset($translations[$lang_prefix]) ? $translations[$lang_prefix] : $translations['en'];
        $title = $strings['title'];
        $message = $strings['message'];
        $btn_home = $strings['btn_home'];
        $btn_original = sprintf($strings['btn_original'], $default_lang_name);

        // Get site info
        $site_name = get_bloginfo('name');
        $site_icon = get_site_icon_url(32);

        // Enqueue assets via WordPress API
        $plugin_dir = dirname(dirname(__FILE__));
        wp_register_style('transleti-503', TRANSLETI_PLUGIN_URL . 'assets/css/transleti-503.css', array(), TRANSLETI_VERSION);
        wp_register_script('transleti-503', TRANSLETI_PLUGIN_URL . 'assets/js/transleti-503.js', array(), TRANSLETI_VERSION, true);
        wp_localize_script('transleti-503', 'transleti503', array(
            'currentLang' => $current_lang,
            'defaultLang' => $default_lang,
            'homeUrl'     => $home_url,
            'originalUrl' => $original_url,
        ));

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
    <div class="container" data-no-translation data-trp-skip>
        <div class="icon">
            <svg viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg">
                <path d="M12.87 15.07l-2.54-2.51.03-.03c1.74-1.94 2.98-4.17 3.71-6.53H17V4h-7V2H8v2H1v2h11.17C11.5 7.92 10.44 9.75 9 11.35 8.07 10.32 7.3 9.19 6.69 8h-2c.73 1.63 1.73 3.17 2.98 4.56l-5.09 5.02L4 19l5-5 3.11 3.11.76-2.04zM18.5 10h-2L12 22h2l1.12-3h4.75L21 22h2l-4.5-12zm-2.62 7l1.62-4.33L19.12 17h-3.24z"/>
            </svg>
        </div>
        <h1><?php echo esc_html($title); ?></h1>
        <p><?php echo esc_html($message); ?></p>
        <div class="buttons">
            <a href="<?php echo esc_url($home_url); ?>" class="btn btn-primary" rel="nofollow noopener" data-trp-skip id="btn-home">
                <?php echo esc_html($btn_home); ?>
            </a>
            <a href="<?php echo esc_url($original_url); ?>" class="btn btn-secondary" rel="nofollow noopener" data-trp-skip id="btn-original">
                <?php echo esc_html($btn_original); ?>
            </a>
        </div>
        <div class="footer">
            <?php echo esc_html($site_name); ?>
        </div>
    </div>
    <?php wp_print_scripts('transleti-503'); ?>
</body>
</html>
        <?php
    }

    /**
     * Check if the post content has sufficient translations in the dictionary.
     * Extracts visible text segments from post_content and checks what percentage
     * has translations in the TRP dictionary table.
     *
     * @param WP_Post $post The post to check.
     * @param string  $lang Target language code.
     * @return bool True if content is sufficiently translated.
     */
    private function has_content_translations($post, $lang) {
        if (empty($post->post_content)) return true;

        // Extract visible text segments from HTML content
        $content = $post->post_content;

        // Remove shortcodes (keep content between them)
        $content = strip_shortcodes($content);

        // Remove HTML comments (Gutenberg block markers, etc.)
        $content = preg_replace('/<!--.*?-->/s', ' ', $content);

        // Remove scripts and styles
        $content = preg_replace('/<(script|style)[^>]*>.*?<\/\1>/si', '', $content);

        // Remove HTML tags, keep text
        $content = wp_strip_all_tags($content);

        // Decode HTML entities
        $content = html_entity_decode($content, ENT_QUOTES, 'UTF-8');

        // Split into sentences/segments (by period, newline, or multiple spaces)
        $segments = preg_split('/[.!?\n\r]+/', $content, -1, PREG_SPLIT_NO_EMPTY);

        // Filter: only meaningful segments (>20 chars, not just numbers/symbols)
        $check_segments = array();
        foreach ($segments as $seg) {
            $seg = trim($seg);
            if (mb_strlen($seg) > 20 && preg_match('/[a-zA-ZÀ-ÿ]{3,}/', $seg)) {
                $check_segments[] = $seg;
            }
        }

        // If no meaningful segments found, consider it translated
        if (empty($check_segments)) return true;

        // Sample up to 15 segments (for better coverage during partial translation)
        if (count($check_segments) > 15) {
            // Take evenly spaced samples across the content
            $step = count($check_segments) / 15;
            $sampled = array();
            for ($i = 0; $i < 15; $i++) {
                $sampled[] = $check_segments[(int)($i * $step)];
            }
            $check_segments = $sampled;
        }

        $total = count($check_segments);
        $translated = 0;
        $has_pending = false;

        global $wpdb;
        $settings = get_option('trp_settings', array());
        $default = isset($settings['default-language']) ? $settings['default-language'] : 'en_US';
        $dict_table = $wpdb->prefix . 'trp_dictionary_' . strtolower($default) . '_' . strtolower($lang);

        // Verify table exists
        if (!$wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $dict_table))) {
            return false; // No dictionary table = no translations at all
        }

        $os_table = $wpdb->prefix . 'trp_original_strings';

        foreach ($check_segments as $seg) {
            // Check if this segment (or a substantial part) exists as translated in the dictionary
            // Use LIKE with the first 50 chars to match segments that TRP may have split differently
            $search = mb_substr($seg, 0, 50);

            // Indexed shortcut first (see dictionary_starts_with()); the full
            // lookup below only runs when it misses, so the answer is unchanged.
            $exists = $this->dictionary_starts_with($dict_table, $search, 2) ? 1 : 0;
            if (!$exists) {
                $exists = $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$dict_table} d
                     LEFT JOIN {$os_table} o ON d.original_id = o.id
                     WHERE (d.original LIKE %s OR o.original LIKE %s)
                     AND d.status = 2
                     AND d.translated IS NOT NULL
                     AND d.translated != %s
                     LIMIT 1",
                    '%' . $wpdb->esc_like($search) . '%',
                    '%' . $wpdb->esc_like($search) . '%',
                    ''
                ));
            }

            if ($exists > 0) {
                $translated++;
            } elseif (!$has_pending) {
                // Check if there's a pending (status=0) entry for this segment
                // If so, translation is still in progress for this page
                $pending = $this->dictionary_starts_with($dict_table, $search, 0) ? 1 : 0;
                if (!$pending) {
                    $pending = $wpdb->get_var($wpdb->prepare(
                        "SELECT COUNT(*) FROM {$dict_table} d
                         LEFT JOIN {$os_table} o ON d.original_id = o.id
                         WHERE (d.original LIKE %s OR o.original LIKE %s)
                         AND d.status = 0
                         LIMIT 1",
                        '%' . $wpdb->esc_like($search) . '%',
                        '%' . $wpdb->esc_like($search) . '%'
                    ));
                }
                if ($pending > 0) {
                    $has_pending = true;
                }
            }
        }

        // If any segment has a pending (status=0) entry, translation is actively in progress
        // Block the page to prevent showing mixed translated/untranslated content
        if ($has_pending) {
            return false;
        }

        // Require at least 85% of sampled segments to be translated
        $ratio = $translated / $total;
        return ($ratio >= 0.85);
    }

    /**
     * Indexed shortcut for the content-segment lookups.
     *
     * Those lookups ask whether a piece of text appears ANYWHERE inside a
     * dictionary original (LIKE '%text%', across a join). No index can serve
     * that, so every call reads the whole dictionary of the language: about
     * 60k rows and ~120 ms on a mid-sized catalogue, repeated for up to 15
     * segments on every uncached view of a translated page, and growing with
     * each page added to the site.
     *
     * Most of the time the segment is simply the beginning of a string that
     * TranslatePress stored, and "starts with" CAN use the index on `original`
     * (well under a millisecond). A row that starts with the text also contains
     * it, so a hit here is always a hit for the full lookup. On a miss the
     * caller still runs the full lookup, which keeps the outcome identical.
     *
     * @param string $dict_table Dictionary table name.
     * @param string $search     Text to look for (not escaped).
     * @param int    $status     2 = translated row, 0 = pending row.
     * @return bool
     */
    private function dictionary_starts_with($dict_table, $search, $status) {
        global $wpdb;

        $like = $wpdb->esc_like($search) . '%';

        if (2 === (int) $status) {
            return (bool) $wpdb->get_var($wpdb->prepare(
                "SELECT 1 FROM {$dict_table} d
                 WHERE d.original LIKE %s
                 AND d.status = 2
                 AND d.translated IS NOT NULL
                 AND d.translated != %s
                 LIMIT 1",
                $like, ''
            ));
        }

        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM {$dict_table} d
             WHERE d.original LIKE %s
             AND d.status = 0
             LIMIT 1",
            $like
        ));
    }

    /**
     * Check if a string has a translation in the given language
     */
    private function has_translation($text, $lang) {
        if (empty($text)) return true; // Empty strings are "translated"

        global $wpdb;
        $text = trim($text);

        // First check in dictionary table
        $settings = get_option('trp_settings', array());
        $default = isset($settings['default-language']) ? $settings['default-language'] : 'en_US';

        $dict_table = $wpdb->prefix . 'trp_dictionary_' . strtolower($default) . '_' . strtolower($lang);
        if ($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $dict_table))) {
            $os_table = $wpdb->prefix . 'trp_original_strings';

            // Check if translation exists with status=2 (approved)
            // Translation can be same as original (proper names, brand names, etc.)
            // Same idea as dictionary_starts_with(): the dictionary row normally
            // carries the original text itself, and an exact match on it can use
            // the index. The joined lookup (which also accepts a match through
            // trp_original_strings and cannot use an index because of the OR
            // across two tables) only runs when this one misses.
            $exists = $wpdb->get_var($wpdb->prepare(
                "SELECT 1 FROM {$dict_table} d
                 WHERE d.original = %s
                 AND d.status = 2
                 AND d.translated IS NOT NULL
                 AND d.translated != %s
                 LIMIT 1",
                $text, ''
            ));
            if (!$exists) {
                $exists = $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$dict_table} d
                     LEFT JOIN {$os_table} o ON d.original_id = o.id
                     WHERE (d.original = %s OR o.original = %s)
                     AND d.status = 2
                     AND d.translated IS NOT NULL
                     AND d.translated != %s
                     LIMIT 1",
                    $text, $text, ''
                ));
            }

            if ($exists > 0) {
                return true;
            }
        }

        // Also check gettext table
        $gettext_table = $wpdb->prefix . 'trp_gettext_' . strtolower($lang);
        if ($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $gettext_table))) {
            $exists = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$gettext_table}
                 WHERE original = %s
                 AND status = 2
                 AND translated IS NOT NULL
                 AND translated != %s
                 LIMIT 1",
                $text, ''
            ));

            if ($exists > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if a slug has a translation
     */
    private function has_slug_translation($slug, $lang) {
        if (empty($slug)) return true;

        global $wpdb;

        // Check slug translations table
        $orig_id = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}trp_slug_originals WHERE original = %s LIMIT 1",
            $slug
        ));

        if (!$orig_id) return false; // Slug not registered yet

        $translated = $wpdb->get_var($wpdb->prepare(
            "SELECT translated FROM {$wpdb->prefix}trp_slug_translations
             WHERE original_id = %d AND language = %s AND status IN (1, 2)
             AND translated IS NOT NULL AND translated != %s
             LIMIT 1",
            $orig_id, $lang, ''
        ));

        return !empty($translated);
    }

    /**
     * Would the gate serve this post in this language (200), or hold it (503)?
     *
     * Same conditions as maybe_show_translation_pending_page(), minus the
     * per-string title/description lookups, which are too heavy to run for
     * every URL of a sitemap: the language must be ready as a whole
     * (language_content_ready) and the post must have been crawled in it.
     * Measured on a live catalogue against what a crawler receives: it
     * matched 59 of 60 URLs; the one miss was a crawled page still waiting
     * for its SEO title, which the gate clears on the next pass.
     *
     * @param int    $post_id
     * @param string $lang TranslatePress language code.
     * @return bool
     */
    public function is_served_in_language($post_id, $lang) {
        $settings = get_option('trp_settings', array());
        $default  = isset($settings['default-language']) ? $settings['default-language'] : 'en_US';

        if (strtolower(str_replace('-', '_', $lang)) === strtolower(str_replace('-', '_', $default))) {
            return true;
        }

        $protected_types = apply_filters('transleti_protected_post_types', array('hp_listing', 'product', 'post', 'page'));
        if (!in_array(get_post_type($post_id), $protected_types, true)) {
            return true;
        }

        if (function_exists('wc_get_page_id')) {
            $wc_page_ids = array(wc_get_page_id('cart'), wc_get_page_id('checkout'), wc_get_page_id('myaccount'), wc_get_page_id('shop'));
            if (in_array((int) $post_id, $wc_page_ids, true)) {
                return true;
            }
        }

        if (!isset($this->language_ready[$lang])) {
            $this->language_ready[$lang] = $this->language_content_ready($lang);
        }
        if (!$this->language_ready[$lang]) {
            return false;
        }

        if (null === $this->crawl_state) {
            $state = get_option('transleti_trp_crawl_state', array());
            $this->crawl_state = is_array($state) ? $state : array();
        }

        // An empty registry does not block in the gate either.
        return empty($this->crawl_state) || isset($this->crawl_state[$lang . '|post_' . (int) $post_id]);
    }

    /**
     * TranslatePress SEO Pack sitemap: drop the language URLs the gate holds.
     *
     * @param bool   $add
     * @param string $lang
     * @param array  $url  Sitemap entry; 'loc' is the source-language URL.
     * @return bool
     */
    public function sitemap_only_served_languages($add, $lang, $url) {
        if (!$add || !is_array($url) || empty($url['loc'])) {
            return $add;
        }

        $post_id = $this->post_id_from_sitemap_url((string) $url['loc']);

        return $post_id ? $this->is_served_in_language($post_id, (string) $lang) : $add;
    }

    /**
     * Post behind a sitemap URL, by its slug. url_to_postid() for each of the
     * thousands of entries of a large sitemap would be far too slow, so the
     * slugs of the published protected posts are loaded once.
     */
    private function post_id_from_sitemap_url($loc) {
        $path = trim((string) wp_parse_url($loc, PHP_URL_PATH), '/');
        if ('' === $path) {
            return 0;
        }

        if (null === $this->ids_by_slug) {
            global $wpdb;
            $this->ids_by_slug = array();
            $types = apply_filters('transleti_protected_post_types', array('hp_listing', 'product', 'post', 'page'));
            $placeholders = implode(',', array_fill(0, count($types), '%s'));
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT ID, post_name FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($placeholders)",
                $types
            ));
            foreach ((array) $rows as $row) {
                $slug = rawurldecode($row->post_name);
                if (!isset($this->ids_by_slug[$slug])) {
                    $this->ids_by_slug[$slug] = (int) $row->ID;
                }
            }
        }

        $slug = rawurldecode(basename($path));

        return isset($this->ids_by_slug[$slug]) ? $this->ids_by_slug[$slug] : 0;
    }

    /**
     * The singular protected post being viewed, if any.
     */
    private function current_protected_post() {
        if (is_admin() || !is_singular()) {
            return 0;
        }

        $post_id = (int) get_queried_object_id();
        $protected_types = apply_filters('transleti_protected_post_types', array('hp_listing', 'product', 'post', 'page'));

        return ($post_id && in_array(get_post_type($post_id), $protected_types, true)) ? $post_id : 0;
    }

    /**
     * On protected posts, TranslatePress's own hreflang output is replaced by
     * print_served_hreflang(), which leaves out the held languages.
     */
    public function take_over_hreflang($exclude, $url) {
        return $exclude || (bool) $this->current_protected_post();
    }

    /**
     * The same tags TranslatePress prints (country code, bare language when it
     * does not clash, x-default), for the languages the gate serves only.
     */
    public function print_served_hreflang() {
        $post_id = $this->current_protected_post();
        if (!$post_id || !class_exists('TRP_Translate_Press')) {
            return;
        }

        $trp       = TRP_Translate_Press::get_trp_instance();
        $converter = $trp->get_component('url_converter');
        $settings  = $trp->get_component('settings')->get_settings();

        $languages = array();
        foreach ((array) $settings['publish-languages'] as $lang) {
            if ($this->is_served_in_language($post_id, (string) $lang)) {
                $languages[] = $lang;
            }
        }

        // Only the source language: there are no alternates to announce.
        if (count($languages) < 2) {
            return;
        }

        $country_tags = array();
        $bare_tags    = array();

        foreach ($languages as $lang) {
            $tag = str_replace('_', '-', $converter->strip_formality_from_language_code($lang));
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- TranslatePress's own filter, applied exactly as it does.
            $tag = apply_filters('trp_hreflang', $tag, $lang);
            $country_tags[] = $tag;
            echo '<link rel="alternate" hreflang="' . esc_attr($tag) . '" href="' . esc_url(str_replace('#TRPLINKPROCESSED', '', $converter->get_url_for_language($lang))) . '"/>' . "\n";

            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- TranslatePress's own filter, applied exactly as it does.
            $bare = apply_filters('trp_hreflang', strtok($lang, '_'), $lang);
            if (!empty($bare) && !isset($bare_tags[$bare])) {
                $bare_tags[$bare] = $lang;
            }
        }

        foreach ($bare_tags as $bare => $lang) {
            if (!in_array($bare, $country_tags, true)) {
                echo '<link rel="alternate" hreflang="' . esc_attr($bare) . '" href="' . esc_url(str_replace('#TRPLINKPROCESSED', '', $converter->get_url_for_language($lang))) . '"/>' . "\n";
            }
        }

        $x_default = isset($settings['trp_advanced_settings']['enable_hreflang_xdefault']) ? $settings['trp_advanced_settings']['enable_hreflang_xdefault'] : '';
        if (!empty($x_default) && 'disabled' !== $x_default && in_array($x_default, (array) $settings['translation-languages'], true)) {
            echo '<link rel="alternate" hreflang="x-default" href="' . esc_url(str_replace('#TRPLINKPROCESSED', '', $converter->get_url_for_language($x_default))) . '"/>' . "\n";
        }
    }

    /**
     * Get current language code
     */
    private function get_current_language_code() {
        if (function_exists('trp_get_current_language')) {
            return trp_get_current_language();
        }

        if (isset($_GET['trp-edit-translation'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only URL param
            return sanitize_text_field(wp_unslash($_GET['trp-edit-translation'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        }

        if (isset($_SERVER['REQUEST_URI'])) {
            $uri = Transleti_Url_Converter::strip_home_path( sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) );
            // Match patterns like /es_es/, /pt_pt/, /en-us/, etc.
            if (preg_match('#^/([a-z]{2}[-_][a-z]{2})/#i', $uri, $matches)) {
                return str_replace('-', '_', $matches[1]);
            }
            // Match simple 2-letter codes like /es/, /pt/
            if (preg_match('#^/([a-z]{2})/#i', $uri, $matches)) {
                $code = strtolower($matches[1]);
                $map = array('es' => 'es_ES', 'pt' => 'pt_PT', 'en' => 'en_US', 'fr' => 'fr_FR', 'de' => 'de_DE', 'it' => 'it_IT');
                return isset($map[$code]) ? $map[$code] : $code . '_' . strtoupper($code);
            }
        }

        $settings = get_option('trp_settings', array());
        return isset($settings['default-language']) ? $settings['default-language'] : 'en_US';
    }
// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB
}

// NOTE: no auto-instantiation here on purpose. The connector plugin created the
// object as soon as the file loaded; in this plugin the autoloader can pull the
// class in from anywhere, which would register the template_redirect gate even
// in Standalone mode. Transleti_Core instantiates it only in TranslatePress
// connector mode (see init_connector_components), preserving mutual exclusion.
