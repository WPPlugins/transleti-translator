<?php
/**
 * TranslatePress Batch Translator
 *
 * Handles batch translation of TranslatePress content via WP-Cron.
 * Translates gettext strings, slugs, and dictionary strings automatically
 * every minute, triggered by the external cron-ping service.
 *
 * @package Transleti_Connector
 */

if (!defined('ABSPATH')) {
    die;
}

class Transleti_TRP_Batch_Translator {
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB


    /** WP-Cron hook name */
    const CRON_HOOK = 'transleti_trp_batch_translate';

    /** Strings per cron run (Redis queue handles concurrency) */
    const BATCH_SIZE = 300;

    /** Slugs per cron run */
    const SLUG_BATCH_SIZE = 40;

    /** Minimum dictionary strings reserved per run */
    const DICT_MIN_PER_RUN = 10;

    /** Pages to crawl per cron run (string discovery) */
    const CRAWL_BATCH_SIZE = 50;
    const MAX_CRAWL_FAILS = 3;
    const MAX_ECOS    = 3;                              // Reintentos antes de aceptar que una frase se escribe igual — ver es_eco_sospechoso().
    const OPCION_ECOS = 'transleti_trp_ecos_motor';     // Contador de ecos por cadena e idioma; las entradas se borran solas al resolverse.   // Tries before a page stops blocking the queue — see crawl_pages().

    /** Max seconds for crawl phase */
    const CRAWL_TIME_BUDGET = 60;

    /**
     * Safety-net recrawl interval in seconds (60 days).
     *
     * A page is recrawled as soon as it CHANGES (post_modified after its last
     * crawl). This interval only catches changes that do not touch the post
     * (theme, menus, widgets). It used to be 7 days for every page: a site with
     * 9,000 URLs in 17 languages needed ~1,500 crawls an hour just to keep up,
     * crawled non-stop and was always behind.
     */
        const CRAWL_INTERVAL = 5184000;

    /** Max characters before chunking long text */
    const CHUNK_MAX_CHARS = 4000;

    /** Max seconds for entire cron run (translation phases) */
    const CRON_TIME_LIMIT = 120;

    /** @var Transleti_Engine_Adapter|null Direct API for retries */
    private $api = null;

    public function __construct() {
        add_action(self::CRON_HOOK, array($this, 'auto_translate'));
        add_action('init', array($this, 'ensure_cron_scheduled'));
        add_action('init', array($this, 'check_overdue_batch'));
        add_action('wp_loaded', array($this, 'ensure_cron_scheduled'));
        add_filter('cron_schedules', array($this, 'add_cron_interval'));

        // The crawlable-URL list is cached for an hour. Without invalidating it,
        // a page published (or a term created) after the cache was built stays
        // invisible to the crawler for up to an hour — it is never rendered in the
        // target languages, so its strings are never recorded, it never gets
        // translated and the 503 gate holds it indefinitely, while the progress
        // bar reads 100% because every page IT knows about is done.
        add_action('save_post', array($this, 'invalidate_crawl_urls'), 20);
        add_action('deleted_post', array($this, 'invalidate_crawl_urls'), 20);
        add_action('created_term', array($this, 'invalidate_crawl_urls'), 20);
        add_action('delete_term', array($this, 'invalidate_crawl_urls'), 20);
    }

    /**
     * Ensure cron is scheduled.
     */
    public function ensure_cron_scheduled() {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time(), 'every_minute', self::CRON_HOOK);
        }
    }

    /**
     * Check if the batch is overdue and spawn cron if needed.
     * This ensures translations continue even without external cron or site traffic.
     */
    public function check_overdue_batch() {
        if (defined('DOING_CRON') && DOING_CRON) {
            return;
        }
        if (!self::may_wake_batch()) {
            return;
        }
        $last_run = get_option('transleti_last_run', array());
        $last_time = isset($last_run['time']) ? strtotime($last_run['time']) : 0;
        if ($last_time > 0 && (time() - $last_time) > 300) {
            // At most one wake-up every 5 minutes, never one per visit: on a
            // busy site every page view was firing its own wp-cron request.
            if (get_transient('transleti_trp_wake')) {
                return;
            }
            set_transient('transleti_trp_wake', 1, 300);
            $this->spawn_next_run();
        }
    }

    /**
     * Is it worth waking the batch with an extra wp-cron request?
     *
     * Not when the site runs WP-Cron from a system cron (DISABLE_WP_CRON): that
     * cron already runs it every minute. Not when the API rejected the last run
     * (expired licence, invalid key): the batch would return at once and the
     * wake-up would repeat on every visit — on one site, dozens of wp-cron
     * requests a minute, one stuck for 33 minutes. The scheduled event still
     * runs normally, and the first run after the licence is fixed clears the
     * error and the wake-up comes back on its own.
     *
     * @return bool
     */
    public static function may_wake_batch() {
        if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) {
            return false;
        }
        if (get_option('transleti_api_last_error')) {
            return false;
        }
        return true;
    }

    /**
     * Spawn a non-blocking request to wp-cron.php to trigger the next batch run.
     */
    private function spawn_next_run() {
        if (!self::may_wake_batch()) {
            return;
        }
        $cron_url = site_url('/wp-cron.php?doing_wp_cron=' . time());
        wp_remote_post($cron_url, array(
            'timeout'   => 0.01,
            'blocking'  => false,
            'sslverify' => false,
        ));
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

    /**
     * Main entry point (called by WP-Cron or shutdown hook).
     */
    public function auto_translate() {
        // Prevent overlapping runs — lock stores timestamp for stale detection
        $lock = get_transient('transleti_trp_batch_lock');
        if ($lock) {
            // Detect stale lock: if older than 10 minutes, the previous process died
            if (is_numeric($lock) && $lock > 1 && (time() - (int) $lock) > 600) {
                transleti_log('[Transleti-TRP-Batch] Stale lock detected (' . (time() - (int) $lock) . 's old), clearing');
                delete_transient('transleti_trp_batch_lock');
            } else {
                return;
            }
        }

        $lock_time = time();
        set_transient('transleti_trp_batch_lock', $lock_time, 900);

        // Safety net: register shutdown function to clean lock on fatal errors
        register_shutdown_function(function () use ($lock_time) {
            $current = get_transient('transleti_trp_batch_lock');
            if ($current == $lock_time) {
                delete_transient('transleti_trp_batch_lock');
            }
        });

        try {
            $this->run_batch();
        } catch (Exception $e) {
            transleti_log('[Transleti-TRP-Batch] Error: ' . $e->getMessage());
        }

        delete_transient('transleti_trp_batch_lock');

        // Defensive re-schedule: guarantee next run even if WP cron array
        // was corrupted by a race condition or DB lock during this run.
        $this->ensure_cron_scheduled();

        // Self-sustaining chain: spawn the next cron run immediately
        $this->spawn_next_run();
    }

    /**
     * Run the batch translation process.
     */
    private function run_batch() {
        if (!class_exists('TRP_Translate_Press')) {
            return;
        }
        // Validate API key before batch run
        if (!class_exists('Transleti_Engine_Adapter')) {
            require_once __DIR__ . '/class-engine-adapter.php';
        }
        $this->api = Transleti_Engine_Adapter::from_settings('translatepress');
        $api_status = $this->api->check_api_status();
        if (!$api_status['valid']) {
            transleti_log('[Transleti-TRP-Batch] Blocked - API: ' . $api_status['message']);
            update_option('transleti_api_last_error', $api_status, false);
            return;
        }
        delete_option('transleti_api_last_error');

        $trp = TRP_Translate_Press::get_trp_instance();

        // Force machine translation initialization (TRP initializes it on
        // plugins_loaded priority 2, which may not fire in wp-cron.php context)
        $machine_translator = $trp->get_component('machine_translator');
        if (empty($machine_translator)) {
            if (method_exists($trp, 'init_machine_translation')) {
                $trp->init_machine_translation();
            }
            $machine_translator = $trp->get_component('machine_translator');
        }
        if (empty($machine_translator)) {
            return;
        }

        // Ensure we have our LibreTranslate translator, not the TRP base class.
        // In wp-cron context, TRP may return the base TRP_Machine_Translator
        // which lacks get_engine_specific_language_codes() and translate_array().
        if (!($machine_translator instanceof Transleti_LibreTranslate_Translator)) {
            if (!class_exists('Transleti_LibreTranslate_Translator')) {
                require_once __DIR__ . '/class-libretranslate-translator.php';
            }
            // TRP_Machine_Translator constructor needs both machine translation
            // settings AND general TRP settings (translation-languages, etc.)
            $mt_settings = get_option('trp_machine_translation_settings', array());
            $trp_settings = get_option('trp_settings', array());
            $merged_settings = array_merge($trp_settings, $mt_settings);
            $machine_translator = new Transleti_LibreTranslate_Translator($merged_settings);
        }

        global $wpdb;

        $lt_opts = get_option('transleti_settings', array());
        $batch = isset($lt_opts['batch_size']) ? max(1, intval($lt_opts['batch_size'])) : self::BATCH_SIZE;
        $dict_min = isset($lt_opts['dict_min_per_run']) ? max(0, intval($lt_opts['dict_min_per_run'])) : self::DICT_MIN_PER_RUN;

        $settings = get_option('trp_settings', array());
        $default = isset($settings['default-language']) ? $settings['default-language'] : 'en_US';
        $langs = isset($settings['translation-languages']) ? $settings['translation-languages'] : array();

        if (empty($langs)) {
            return;
        }

        $processed = 0;
        $start_time = microtime(true);
        $run_stats = array('time' => current_time('mysql'), 'processed' => array(), 'total' => 0);

        // Phase 0: Crawl pages FIRST to discover strings (TRP needs this before translating)
        $this->crawl_pages($default, $langs, $settings);

        // Phase 0.1: Clean duplicates in dictionary tables
        $this->clean_duplicates($wpdb, $default, $langs);

        // Phase 0.2: Promote untranslated dictionary strings (status=1 with empty translation)
        $this->promote_untranslated($wpdb, $default, $langs);

        // Reserve capacity: slugs are small, process first to avoid starvation.
        // Then gettext gets the bulk, and dict gets its guaranteed minimum.
        $slug_batch = isset($lt_opts['slug_batch']) ? max(1, intval($lt_opts['slug_batch'])) : self::SLUG_BATCH_SIZE;

        // Phase 1: Slugs (quick, small batches — process first)
        //
        // ONLY when TranslatePress can actually serve translated slugs. Slug
        // translation lives in its SEO Pack add-on, which owns the
        // `trp_slug_translation` table and the routing that maps an incoming
        // /es-es/contacto/ back to the "contact" page. Without the add-on that
        // table does not exist: translating slugs anyway makes the menu link to
        // /es-es/contacto/ while routing still expects /contact/, so every
        // translated menu link 404s. Skipping keeps the original slug, which
        // resolves correctly in every language.
        if (!$this->trp_slug_translation_available()) {
            $slug_batch = 0;
        }

        if ($slug_batch > 0 && (microtime(true) - $start_time) < self::CRON_TIME_LIMIT) {
            $remaining = min($slug_batch, max(0, $batch - $processed - $dict_min));
            if ($remaining > 0) {
                $count = $this->translate_slugs($wpdb, $machine_translator, $default, $langs, $remaining, $run_stats, $start_time);
                $processed += $count;
            }
        }

        // Phase 2: Gettext strings (bulk — uses most of the batch)
        if ((microtime(true) - $start_time) < self::CRON_TIME_LIMIT) {
            $remaining = max(0, $batch - $processed - $dict_min);
            if ($remaining > 0) {
                $count = $this->translate_gettext($wpdb, $machine_translator, $default, $langs, $remaining, $run_stats, $start_time);
                $processed += $count;
            }
        }

        // Phase 3: Dictionary strings (guaranteed dict_min slots)
        if ((microtime(true) - $start_time) < self::CRON_TIME_LIMIT) {
            $remaining = max(0, $batch - $processed);
            if ($remaining > 0) {
                $count = $this->translate_dictionary($wpdb, $machine_translator, $default, $langs, $remaining, $lt_opts, $run_stats, $start_time);
                $processed += $count;
            }
        }

        // Save telemetry
        $run_stats['total'] = $processed;
        $run_stats['batch_size'] = $batch;
        update_option('transleti_last_run', $run_stats);

        if ($processed > 0) {
            transleti_log(sprintf('[Transleti-TRP-Batch] Translated %d strings: %s', $processed, wp_json_encode($run_stats['processed'])));
        }
    }

    /**
     * Clean duplicate dictionary entries.
     */
    private function clean_duplicates($wpdb, $default, $langs) {
        foreach ($langs as $lang) {
            if ($lang === $default) continue;
            $dict_table = $wpdb->prefix . 'trp_dictionary_' . strtolower($default) . '_' . strtolower($lang);
            if (!$wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $dict_table))) continue;

            $duplicates = $wpdb->get_results(
                "SELECT original_id, COUNT(*) as cnt FROM {$dict_table} GROUP BY original_id HAVING cnt > 1",
                ARRAY_A
            );
            if (empty($duplicates)) continue;

            foreach ($duplicates as $dup) {
                $entries = $wpdb->get_results($wpdb->prepare(
                    "SELECT id FROM {$dict_table} WHERE original_id = %d ORDER BY status DESC, id ASC",
                    $dup['original_id']
                ), ARRAY_A);
                if (count($entries) <= 1) continue;

                $ids_to_delete = array();
                for ($i = 1; $i < count($entries); $i++) {
                    $ids_to_delete[] = $entries[$i]['id'];
                }
                if (!empty($ids_to_delete)) {
                    $placeholders = implode(',', array_fill(0, count($ids_to_delete), '%d'));
                    // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders contains %d markers built with array_fill
                    $wpdb->query($wpdb->prepare(
                        "DELETE FROM {$dict_table} WHERE id IN ($placeholders)",
                        $ids_to_delete
                    ));
                }
            }
        }
    }

    /**
     * Promote dictionary strings that were detected but never translated.
     */
    private function promote_untranslated($wpdb, $default, $langs) {
        $os_table = $wpdb->prefix . 'trp_original_strings';
        foreach ($langs as $lang) {
            if ($lang === $default) continue;
            $ptable = $wpdb->prefix . 'trp_dictionary_' . strtolower($default) . '_' . strtolower($lang);
            if (!$wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $ptable))) continue;

            // Promote stuck status=1 entries with empty translations back to status=0
            $wpdb->query($wpdb->prepare(
                "UPDATE {$ptable} d LEFT JOIN {$os_table} o ON d.original_id = o.id
                 SET d.status = 0
                 WHERE d.status = 1
                   AND (d.translated IS NULL OR d.translated = %s OR d.translated = d.original OR d.translated = o.original)
                   AND COALESCE(NULLIF(d.original, %s), o.original, %s) NOT LIKE %s
                   AND COALESCE(NULLIF(d.original, %s), o.original, %s) NOT LIKE %s
                   AND CHAR_LENGTH(COALESCE(NULLIF(d.original, %s), o.original, %s)) > 3",
                '', '', '', 'http%', '', '', '[%]', '', ''
            ));

            // Auto-resolve numeric-only entries (numbers are the same in all languages)
            $wpdb->query($wpdb->prepare(
                "UPDATE {$ptable} d LEFT JOIN {$os_table} o ON d.original_id = o.id
                 SET d.translated = COALESCE(NULLIF(d.original, %s), o.original),
                     d.status = 2
                 WHERE d.status IN (0, 1)
                   AND (d.translated IS NULL OR d.translated = %s)
                   AND COALESCE(NULLIF(d.original, %s), o.original, %s) REGEXP %s",
                '', '', '', '', '^[0-9]+$'
            ));

            // Promote status=1 entries that already have valid translations to status=2
            $wpdb->query($wpdb->prepare(
                "UPDATE {$ptable}
                 SET status = 2
                 WHERE status = 1
                   AND translated IS NOT NULL
                   AND translated != %s
                   AND translated != original",
                ''
            ));

            // Remove bogus entries: empty original with no real original_id source
            $wpdb->query($wpdb->prepare(
                "DELETE d FROM {$ptable} d
                 LEFT JOIN {$os_table} o ON d.original_id = o.id
                 WHERE (d.original IS NULL OR d.original = %s)
                   AND (o.original IS NULL OR o.original = %s)",
                '', ''
            ));

            // Gettext: promote status=1 with empty translations to status=2 (translated=original)
            // These are icon names, brand names, templates with % placeholders that LT can't translate.
            // Leaving them at status=1 empty causes TRP to retry on every page load → slow.
            $gt = $wpdb->prefix . 'trp_gettext_' . strtolower($lang);
            if ($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $gt))) {
                $wpdb->query($wpdb->prepare(
                    "UPDATE {$gt} SET translated = original, status = 2
                     WHERE status = 1 AND (translated IS NULL OR translated = %s)",
                    ''
                ));
            }
        }
    }

    /**
     * Translate gettext strings with interleaved round-robin.
     *
     * Processes one mini-batch (LT_BATCH_SIZE = 10) per language in rotation
     * so all languages advance equally, regardless of the time limit.
     */
    /**
     * ¿La "traduccion" es sospechosamente el mismo texto que entro?
     *
     * Muchisimos textos se escriben igual en los dos idiomas y eso es correcto:
     * "HTML", "PayPal", "kg", "Euro", nombres de marca, simbolos. Reintentarlos
     * seria gastar el motor para siempre sin obtener nada distinto.
     *
     * Lo que si delata un fallo del motor es que se repita una FRASE: dos o mas
     * palabras separadas por espacios y con letras de verdad. "Sign in to see
     * the price" no puede quedarse igual en espanol, y de hecho al reintentarla
     * el motor la tradujo a la primera.
     *
     * @param string $original   Texto de partida.
     * @param string $traducido  Lo que devolvio el motor.
     */
    private function es_eco_sospechoso($original, $traducido) {
        if ((string) $original !== (string) $traducido) {
            return false;
        }

        $limpio = trim(wp_strip_all_tags((string) $original));

        if (strpos($limpio, ' ') === false) {
            // Palabra suelta. La mayoria son marcas, siglas o unidades donde
            // repetir es lo CORRECTO ("PayPal", "HTML", "kg"), pero tambien hay
            // etiquetas normales de interfaz: "Accommodation" volvio en ingles
            // para español y frances mientras el aleman y el bulgaro si se
            // tradujeron, o sea que era el motor fallando, no la palabra.
            //
            // Se reintenta solo si parece una palabra corriente: unicamente
            // letras, de cinco en adelante, y sin mayusculas por dentro ni toda
            // en mayusculas. Asi entran "Accommodation" o "Alojamiento" y
            // quedan fuera "PayPal", "HTML" o "kg".
            if (!preg_match('/^\p{L}{5,}$/u', $limpio)) {
                return false;
            }
            if ($limpio === mb_strtoupper($limpio)) {
                return false;
            }
            if (preg_match('/\p{Lu}/u', mb_substr($limpio, 1))) {
                return false;
            }

            return true;
        }

        // Tiene que haber al menos dos palabras con letras. Asi quedan fuera
        // cosas como "%1$s / %2$s" o "10 x 20", donde repetir es lo correcto.
        if (preg_match_all('/\p{L}{2,}/u', $limpio) < 2) {
            return false;
        }

        return true;
    }

    /**
     * Fill in whatever the owning plugin already translates, and return the rest.
     *
     * The gettext table stores the text domain of every captured string, so we can
     * load that plugin's own catalogue for the target language and read the
     * translation straight off disk. It is free, instant, and written by a human
     * translator rather than a model.
     *
     * Rows resolved here are stored as status 2 (reviewed) on purpose: an official
     * catalogue entry should not be overwritten later by a machine guess.
     *
     * The locale switch is done ONCE per chunk, not per string, and restored right
     * after — leaving it switched would translate the rest of the request into the
     * target language.
     *
     * @return array Rows still needing the engine.
     */
    private function resolve_from_official_catalogues($wpdb, $table, $lang, array $rows): array {
        $con_dominio = array();

        foreach ($rows as $row) {
            if (!empty($row['domain'])) {
                $con_dominio[] = $row;
            }
        }

        if (empty($con_dominio) || !function_exists('switch_to_locale')) {
            return $rows;
        }

        if (!switch_to_locale($lang)) {
            return $rows;
        }

        $resueltas = array();

        foreach ($con_dominio as $row) {
            $oficial = __($row['original'], $row['domain']); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText, WordPress.WP.I18n.NonSingularStringLiteralDomain -- domain and text come from the captured string, by design.

            // No entry in the catalogue: __() hands back what it was given.
            if ($oficial === $row['original'] || '' === $oficial) {
                continue;
            }

            $resueltas[(int) $row['id']] = $oficial;
        }

        restore_previous_locale();

        if (empty($resueltas)) {
            return $rows;
        }

        foreach ($resueltas as $id => $texto) {
            $wpdb->update($table, array('translated' => $texto, 'status' => 2), array('id' => $id), array('%s', '%d'), array('%d'));
        }

        // Hand back only what still needs translating.
        $pendientes = array();

        foreach ($rows as $row) {
            if (!isset($resueltas[(int) $row['id']])) {
                $pendientes[] = $row;
            }
        }

        return $pendientes;
    }

    private function translate_gettext($wpdb, $machine_translator, $default, $langs, $remaining, &$run_stats, $start_time = 0) {
        // Discover which languages have pending gettext entries
        $lang_list = array();
        foreach ($langs as $lang) {
            if ($lang === $default) continue;
            $table = $wpdb->prefix . 'trp_gettext_' . strtolower($lang);
            if (!$wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table))) continue;
            $cnt = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE (translated IS NULL OR translated = %s)", ''
            ));
            if ($cnt > 0) {
                $lang_list[] = $lang;
            }
        }
        if (empty($lang_list)) return 0;

        $n = count($lang_list);
        $start_idx = (int) get_option('transleti_rr_index', 0) % $n;
        $source_code = substr($default, 0, 2);
        $processed = 0;
        $chunk = 10; // LT max batch size — one API call per language per round

        // Interleaved loop: rotate through languages, one chunk each
        $idx = $start_idx;
        $empty_streak = 0; // consecutive languages with nothing left
        while ($processed < $remaining && $empty_streak < $n) {
            if ($start_time > 0 && (microtime(true) - $start_time) >= self::CRON_TIME_LIMIT) break;

            $lang = $lang_list[$idx];
            $table = $wpdb->prefix . 'trp_gettext_' . strtolower($lang);

            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT id, original, domain FROM {$table} WHERE (translated IS NULL OR translated = %s) ORDER BY id LIMIT %d",
                '', $chunk
            ), ARRAY_A);

            if (empty($rows)) {
                $empty_streak++;
                $idx = ($idx + 1) % $n;
                continue;
            }
            $empty_streak = 0;

            // Ask the plugin that owns the string before asking the engine.
            //
            // Most plugins ship their own translations: WooCommerce, HivePress and
            // the rest carry .mo files for dozens of languages, written by humans.
            // Sending "Book Now" to a machine when WooCommerce already has
            // "Reservar ahora" sitting on disk costs an API call and gives a worse
            // result. Measured on a live site: 769 strings across twelve languages
            // resolved this way, free and instantly.
            //
            // Only strings that carry a domain qualify, and only when the official
            // translation actually differs from the original — if the catalogue has
            // no entry, __() echoes the input back and that tells us nothing.
            $rows = $this->resolve_from_official_catalogues($wpdb, $table, $lang, $rows);

            if (empty($rows)) {
                // Every string in this chunk was covered by an official catalogue.
                // Move on without touching the engine.
                $idx = ($idx + 1) % $n;
                continue;
            }

            $originals = wp_list_pluck($rows, 'original');
            $codes = method_exists($machine_translator, 'get_engine_specific_language_codes') ? $machine_translator->get_engine_specific_language_codes(array($lang)) : array();
            $target_code = !empty($codes) ? $codes[0] : substr($lang, 0, 2);

            // Separate untranslatable strings (placeholders, numbers) — copy as-is
            $skip_indices = array();
            foreach ($originals as $i => $text) {
                if ($this->is_untranslatable_string($text)) {
                    $skip_indices[$i] = $text;
                }
            }

            // Build arrays for LT (only translatable strings)
            $to_translate = array();
            $to_translate_map = array();
            foreach ($originals as $i => $text) {
                if (isset($skip_indices[$i])) continue;
                $to_translate_map[count($to_translate)] = $i;
                $to_translate[] = $text;
            }

            // Protect HTML entities, shortcodes, and DNT words
            $sc_maps = array();
            $dnt_maps = array();
            foreach ($to_translate as $j => $text) {
                list($to_translate[$j], $sc_maps[$j]) = $this->protect_special_content($text);
                list($to_translate[$j], $dnt_maps[$j]) = $this->protect_dnt_words($text);
            }

            $lt_translations = array();
            if (!empty($to_translate)) {
                $lt_translations = $machine_translator->translate_array($to_translate, $target_code, $source_code);
                $lt_translations = $this->post_process_translations($to_translate, $lt_translations, $source_code, $target_code);

                if (is_array($lt_translations)) {
                    foreach ($lt_translations as $j => $text) {
                        if ($text === null) continue;
                        if (!empty($dnt_maps[$j])) {
                            $lt_translations[$j] = $this->restore_dnt_words($lt_translations[$j], $dnt_maps[$j]);
                        }
                        if (!empty($sc_maps[$j])) {
                            $lt_translations[$j] = $this->restore_special_content($lt_translations[$j], $sc_maps[$j]);
                        }
                    }
                }
            }

            // Merge: skipped strings (copy original) + LT translations
            $translations = array();
            foreach ($skip_indices as $i => $text) {
                $translations[$i] = $text;
            }
            if (is_array($lt_translations)) {
                foreach ($lt_translations as $j => $text) {
                    $translations[$to_translate_map[$j]] = $text;
                }
            }

            $lang_count = 0;
            $ecos = get_option(self::OPCION_ECOS, array());
            if (!is_array($ecos)) {
                $ecos = array();
            }
            $ecos_tocados = false;

            foreach ($rows as $i => $r) {
                if (!isset($translations[$i]) || empty($translations[$i])) continue;

                // El motor devuelve a veces el texto TAL CUAL entro: cuando esta
                // saturado, cuando la peticion falla, o cuando simplemente no
                // sabe. Guardar eso como traduccion definitiva congelaba la
                // cadena en el idioma de origen PARA SIEMPRE, porque la unica
                // consulta que busca trabajo pendiente pide traducciones vacias
                // y esta ya no lo estaba. Un tropiezo pasajero se convertia en
                // respuesta final, y nada volvia a mirarla nunca.
                if ($this->es_eco_sospechoso($r['original'], $translations[$i])) {
                    $clave = md5($lang . '|' . $r['original']);
                    $veces = isset($ecos[$clave]) ? (int) $ecos[$clave] + 1 : 1;

                    if ($veces < self::MAX_ECOS) {
                        // Se deja pendiente para que la proxima pasada reintente.
                        $ecos[$clave]  = $veces;
                        $ecos_tocados  = true;
                        continue;
                    }

                    // Agotados los intentos se acepta: hay textos que de verdad
                    // se escriben igual en los dos idiomas, y reintentarlos sin
                    // fin gastaria el motor para nada.
                    unset($ecos[$clave]);
                    $ecos_tocados = true;
                }

                $wpdb->update($table, array('translated' => $translations[$i], 'status' => 2), array('id' => $r['id']));
                $processed++;
                $lang_count++;
            }

            if ($ecos_tocados) {
                update_option(self::OPCION_ECOS, $ecos, false);
            }
            if (!isset($run_stats['processed'][$lang])) $run_stats['processed'][$lang] = 0;
            $run_stats['processed'][$lang] += $lang_count;

            $idx = ($idx + 1) % $n;
        }

        // Advance RR index so next cron run starts with a different language
        update_option('transleti_rr_index', ($start_idx + 1) % $n);

        return $processed;
    }

    /**
     * Can TranslatePress actually SERVE translated slugs?
     *
     * Slug translation belongs to TranslatePress's SEO Pack add-on: it owns the
     * slug tables and the routing that resolves an incoming translated slug back
     * to the original post. Translating slugs without it produces menu links
     * that 404. Cached per request; re-checked on each run, so enabling the
     * add-on turns slug translation back on automatically.
     *
     * The tables are `trp_slug_originals` + `trp_slug_translations` (plural).
     * TranslatePress renamed them from the singular names, and checking for the
     * old `trp_slug_translation` silently switched slug translation off on every
     * site with the current add-on. The table alone is not enough either: it
     * stays behind when the add-on is deactivated, so the add-on's query class
     * must be loaded too.
     *
     * @return bool
     */
    private function trp_slug_translation_available() {
        static $available = null;
        if (null !== $available) {
            return $available;
        }

        global $wpdb;
        $table     = $wpdb->prefix . 'trp_slug_translations';
        $available = class_exists('TRP_Slug_Query')
            && ( $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table );

        if (!$available) {
            transleti_log('[Transleti-TRP] Slug translation skipped: TranslatePress SEO Pack (slug translation) is not active.');
        }

        return $available;
    }

    /**
     * SQL condition that leaves system slugs out of slug translation.
     *
     * TranslatePress also records path pieces it sees in links (wp-admin,
     * post.php, wp-cron.php, sitemap.xml...). Translating them rewrites links
     * to admin screens and files that only exist under their real name.
     *
     * @param string $column Column holding the original slug.
     * @return array{0:string,1:array} SQL fragment starting with " AND " and its values.
     */
    public static function system_slug_exclusion($column) {
        global $wpdb;
        $sql = " AND {$column} NOT LIKE %s AND {$column} NOT LIKE %s AND {$column} NOT IN (%s, %s, %s)";
        return array($sql, array(
            '%' . $wpdb->esc_like('.') . '%',
            $wpdb->esc_like('wp-') . '%',
            'feed',
            'xmlrpc',
            'authenticate',
        ));
    }

    /**
     * Ensure published post/page and public term slugs exist in trp_slug_originals.
     *
     * TranslatePress only discovers slugs during page visits (via the SEO Pack
     * addon hooks). This method pre-populates the table from the database so
     * the batch translator can translate slugs without requiring page visits.
     */
    /**
     * Take out of a slug batch the ones whose content type keeps its address,
     * storing each as its own translation. Returns the rest.
     */
    private function keep_original_slugs($wpdb, array $slugs, $lang, &$processed, &$run_stats) {
        $settings = get_option('transleti_settings', array());
        $keep     = (is_array($settings) && is_array($settings['keep_original_slugs'] ?? null)) ? array_values($settings['keep_original_slugs']) : array();
        if (empty($keep)) {
            return $slugs;
        }
        $names = array_values(array_unique(wp_list_pluck($slugs, 'original')));
        $ph_n  = implode(',', array_fill(0, count($names), '%s'));
        $ph_t  = implode(',', array_fill(0, count($keep), '%s'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one indexed lookup per batch; placeholders built above.
        $kept = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT post_name FROM {$wpdb->posts} WHERE post_name IN ($ph_n) AND post_type IN ($ph_t) AND post_status = 'publish'",
            array_merge($names, $keep)
        ));
        if (empty($kept)) {
            return $slugs;
        }
        $kept = array_flip($kept);
        $rest = array();
        foreach ($slugs as $s) {
            if (!isset($kept[$s['original']])) {
                $rest[] = $s;
                continue;
            }
            $ok = $wpdb->insert($wpdb->prefix . 'trp_slug_translations', array(
                'original_id' => $s['original_id'],
                'translated'  => $s['original'],
                'language'    => $lang,
                'status'      => 2,
            ));
            if (!$ok) continue;
            $processed++;
            if (!isset($run_stats['processed'][$lang])) $run_stats['processed'][$lang] = 0;
            $run_stats['processed'][$lang]++;
        }
        return $rest;
    }

    /**
     * A slug made only of numbers ("2", "17", "3-2").
     *
     * The engine sometimes answers a slug with a bare number: "vals-2" came back
     * as "2" in Polish. TranslatePress then reads that number as a slug in every
     * address of the language, so page 2 of a listing (/listy/strona/2/) was
     * taken for the term "vals-2" and answered 404. A slug is never allowed to
     * become only a number unless it already was one.
     *
     * @param string $slug Slug, raw or URL-encoded.
     * @return bool
     */
    public static function is_numeric_slug($slug) {
        return (bool) preg_match('/^[0-9]+(?:-[0-9]+)*$/', rawurldecode((string) $slug));
    }

    /**
     * Put back the original slug wherever a translation is only a number.
     *
     * Covers the slugs translated before 1.9.59 and the ones TranslatePress
     * translates by itself while pages are visited, which do not go through
     * this class. Runs at most every few hours.
     *
     * @param string|null $translations_table Defaults to {prefix}trp_slug_translations.
     * @param string|null $originals_table    Defaults to {prefix}trp_slug_originals.
     * @return int Rows repaired.
     */
    public static function repair_numeric_slugs($translations_table = null, $originals_table = null) {
        global $wpdb;
        $t = $translations_table ? $translations_table : $wpdb->prefix . 'trp_slug_translations';
        $o = $originals_table ? $originals_table : $wpdb->prefix . 'trp_slug_originals';
        $regexp = '^[0-9]+(-[0-9]+)*$';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names built from the prefix above; values prepared.
        $rows = $wpdb->query($wpdb->prepare(
            "UPDATE `{$t}` t JOIN `{$o}` s ON s.id = t.original_id
             SET t.translated = s.original, t.status = 2
             WHERE t.translated REGEXP %s AND s.original NOT REGEXP %s",
            $regexp,
            $regexp
        ));
        $rows = (int) $rows;
        if ($rows > 0) {
            transleti_log('[Transleti-TRP] Repaired ' . $rows . ' slug translation(s) that were only a number.');
        }
        return $rows;
    }

    private function ensure_slug_originals($wpdb) {
        $slug_table = $wpdb->prefix . 'trp_slug_originals';
        if (!$wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $slug_table))) {
            return;
        }

        // Get published post/page slugs not yet in trp_slug_originals
        $post_types = get_post_types(array('public' => true), 'names');
        if (empty($post_types)) return;

        $placeholders = implode(',', array_fill(0, count($post_types), '%s'));
        $args = array_merge(array_values($post_types), array('publish'));

        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $slugs = $wpdb->get_results($wpdb->prepare(
            "SELECT p.post_name FROM {$wpdb->posts} p
             LEFT JOIN {$slug_table} s ON s.original = p.post_name
             WHERE p.post_type IN ($placeholders)
               AND p.post_status = %s
               AND p.post_name != ''
               AND s.id IS NULL
             LIMIT 200",
            $args
        ), ARRAY_A);

        foreach ($slugs as $row) {
            $wpdb->insert($slug_table, array(
                'original' => $row['post_name'],
                'type'     => 'post',
            ));
        }

        // Also add public taxonomy term slugs. Anti-join, like the posts above:
        // get_terms(number=200) returned the SAME first 200 terms every run, so
        // a taxonomy with more terms than that never got the rest registered.
        $taxonomies = array_values(get_taxonomies(array('public' => true), 'names'));
        if (empty($taxonomies)) return;
        $tax_placeholders = implode(',', array_fill(0, count($taxonomies), '%s'));
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $terms = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT t.slug FROM {$wpdb->terms} t
             JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
             LEFT JOIN {$slug_table} s ON s.original = t.slug
             WHERE tt.taxonomy IN ($tax_placeholders)
               AND t.slug != ''
               AND s.id IS NULL
             LIMIT 200",
            $taxonomies
        ));

        foreach ($terms as $slug) {
            $wpdb->insert($slug_table, array(
                'original' => $slug,
                'type'     => 'term',
            ));
        }
    }

    /**
     * Translate slugs with proportional allocation.
     */
    private function translate_slugs($wpdb, $machine_translator, $default, $langs, $to_process, &$run_stats, $start_time = 0) {
        // Ensure slug originals are populated before attempting translation
        $this->ensure_slug_originals($wpdb);

        // Slugs that became a bare number break pagination (1.9.59).
        if (false === get_transient('transleti_numeric_slugs_checked')) {
            self::repair_numeric_slugs();
            set_transient('transleti_numeric_slugs_checked', 1, 6 * HOUR_IN_SECONDS);
        }

        $pending = array();
        $total_pending = 0;
        list($skip_sql, $skip_args) = self::system_slug_exclusion('s.original');
        foreach ($langs as $lang) {
            if ($lang === $default) continue;
            $cnt = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}trp_slug_originals s
                 LEFT JOIN {$wpdb->prefix}trp_slug_translations t ON (t.original_id = s.id AND t.language = %s)
                 WHERE t.id IS NULL{$skip_sql}",
                array_merge(array($lang), $skip_args)
            ));
            $pending[$lang] = $cnt;
            $total_pending += $cnt;
        }
        if ($total_pending === 0) return 0;

        // Proportional allocation
        $alloc = array();
        foreach ($pending as $lang => $cnt) {
            $alloc[$lang] = ($cnt > 0) ? max(1, (int) floor($to_process * ($cnt / $total_pending))) : 0;
        }
        // Cap total
        $assigned = array_sum($alloc);
        if ($assigned > $to_process) {
            $ratio = $to_process / $assigned;
            foreach ($alloc as $lang => $v) { $alloc[$lang] = max(1, (int) floor($v * $ratio)); }
        }

        $processed = 0;
        $source_code = substr($default, 0, 2);
        foreach ($alloc as $lang => $num) {
            if ($num <= 0) continue;
            if ($start_time > 0 && (microtime(true) - $start_time) >= self::CRON_TIME_LIMIT) break;

            $slugs = $wpdb->get_results($wpdb->prepare(
                "SELECT s.id AS original_id, s.original FROM {$wpdb->prefix}trp_slug_originals s
                 LEFT JOIN {$wpdb->prefix}trp_slug_translations t ON (t.original_id = s.id AND t.language = %s)
                 WHERE t.id IS NULL{$skip_sql} LIMIT %d",
                array_merge(array($lang), $skip_args, array($num))
            ), ARRAY_A);
            if (empty($slugs)) continue;

            // Content types set to keep their address: store the original as
            // the translation (status 2, like a reviewed one) instead of sending
            // it to the engine. TranslatePress then serves the same address in
            // every language and never overwrites it.
            $slugs = $this->keep_original_slugs($wpdb, $slugs, $lang, $processed, $run_stats);
            if (empty($slugs)) continue;

            $originals = wp_list_pluck($slugs, 'original');
            $codes = method_exists($machine_translator, 'get_engine_specific_language_codes') ? $machine_translator->get_engine_specific_language_codes(array($lang)) : array();
            $target_code = !empty($codes) ? $codes[0] : substr($lang, 0, 2);

            // Protect HTML entities, shortcodes, and DNT words
            $sc_maps = array();
            $dnt_maps = array();
            foreach ($originals as $i => $text) {
                list($originals[$i], $sc_maps[$i]) = $this->protect_special_content($text);
                list($originals[$i], $dnt_maps[$i]) = $this->protect_dnt_words($text);
            }

            $translations = $machine_translator->translate_array($originals, $target_code, $source_code);

            // Post-process: retry failures, handle ##SAME##, retry untranslated
            $translations = $this->post_process_translations($originals, $translations, $source_code, $target_code);

            // Restore all protections
            if (is_array($translations)) {
                foreach ($translations as $i => $text) {
                    if ($text === null) continue;
                    if (!empty($dnt_maps[$i])) {
                        $translations[$i] = $this->restore_dnt_words($translations[$i], $dnt_maps[$i]);
                    }
                    if (!empty($sc_maps[$i])) {
                        $translations[$i] = $this->restore_special_content($translations[$i], $sc_maps[$i]);
                    }
                }
            }

            $lang_count = 0;
            foreach ($slugs as $i => $s) {
                if (!isset($translations[$i]) || empty($translations[$i])) continue;
                $translated_slug = sanitize_title($translations[$i]);
                // Never a bare number: it would be read as a page number (1.9.59).
                if (self::is_numeric_slug($translated_slug) && !self::is_numeric_slug($s['original'])) {
                    $translated_slug = $s['original'];
                }
                $wpdb->insert($wpdb->prefix . 'trp_slug_translations', array(
                    'original_id' => $s['original_id'],
                    'translated'  => $translated_slug,
                    'language'    => $lang,
                    'status'      => 2,
                ));
                $processed++;
                $lang_count++;
            }
            if (!isset($run_stats['processed'][$lang])) $run_stats['processed'][$lang] = 0;
            $run_stats['processed'][$lang] += $lang_count;
        }
        return $processed;
    }

    /**
     * Translate dictionary strings with interleaved round-robin.
     *
     * Same interleaving strategy as translate_gettext(): one mini-batch
     * per language per round so all languages advance equally.
     */
    private function translate_dictionary($wpdb, $machine_translator, $default, $langs, $remaining, $lt_opts, &$run_stats, $start_time = 0) {
        $os_table = $wpdb->prefix . 'trp_original_strings';

        // Discover which languages have pending dictionary entries
        $lang_list = array();
        foreach ($langs as $lang) {
            if ($lang === $default) continue;
            $table = $wpdb->prefix . 'trp_dictionary_' . strtolower($default) . '_' . strtolower($lang);
            if (!$wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table))) continue;
            $cnt = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status = 0");
            if ($cnt > 0) {
                $lang_list[] = $lang;
            }
        }
        if (empty($lang_list)) return 0;

        $n = count($lang_list);
        $start_idx = (int) get_option('transleti_dict_rr_index', 0) % $n;
        $source_code = substr($default, 0, 2);
        $processed = 0;
        $chunk = 10; // LT max batch size

        // Interleaved loop: rotate through languages, one chunk each
        $idx = $start_idx;
        $empty_streak = 0;
        while ($processed < $remaining && $empty_streak < $n) {
            if ($start_time > 0 && (microtime(true) - $start_time) >= self::CRON_TIME_LIMIT) break;

            $lang = $lang_list[$idx];
            $table = $wpdb->prefix . 'trp_dictionary_' . strtolower($default) . '_' . strtolower($lang);

            $dict = $wpdb->get_results($wpdb->prepare(
                "SELECT d.id, CASE WHEN d.original != %s THEN d.original ELSE COALESCE(o.original, %s) END AS original
                 FROM {$table} d LEFT JOIN {$os_table} o ON d.original_id = o.id
                 WHERE d.status = 0 ORDER BY d.id LIMIT %d",
                '', '', $chunk
            ), ARRAY_A);

            if (empty($dict)) {
                $empty_streak++;
                $idx = ($idx + 1) % $n;
                continue;
            }
            $empty_streak = 0;

            $originals = wp_list_pluck($dict, 'original');
            $codes = method_exists($machine_translator, 'get_engine_specific_language_codes') ? $machine_translator->get_engine_specific_language_codes(array($lang)) : array();
            $target_code = !empty($codes) ? $codes[0] : substr($lang, 0, 2);

            // Separate untranslatable strings
            $skip_indices = array();
            foreach ($originals as $i => $text) {
                if ($this->is_untranslatable_string($text)) {
                    $skip_indices[$i] = $text;
                }
            }

            $to_translate = array();
            $to_translate_map = array();
            foreach ($originals as $i => $text) {
                if (isset($skip_indices[$i])) continue;
                $to_translate_map[count($to_translate)] = $i;
                $to_translate[] = $text;
            }

            $sc_maps = array();
            $dnt_maps = array();
            foreach ($to_translate as $j => $text) {
                list($to_translate[$j], $sc_maps[$j]) = $this->protect_special_content($text);
                list($to_translate[$j], $dnt_maps[$j]) = $this->protect_dnt_words($text);
            }

            $lt_translations = array();
            if (!empty($to_translate)) {
                $lt_translations = $machine_translator->translate_array($to_translate, $target_code, $source_code);
                $lt_translations = $this->post_process_translations($to_translate, $lt_translations, $source_code, $target_code);

                if (is_array($lt_translations)) {
                    foreach ($lt_translations as $j => $text) {
                        if ($text === null) continue;
                        if (!empty($dnt_maps[$j])) {
                            $lt_translations[$j] = $this->restore_dnt_words($lt_translations[$j], $dnt_maps[$j]);
                        }
                        if (!empty($sc_maps[$j])) {
                            $lt_translations[$j] = $this->restore_special_content($lt_translations[$j], $sc_maps[$j]);
                        }
                    }
                }
            }

            $translations = array();
            foreach ($skip_indices as $i => $text) {
                $translations[$i] = $text;
            }
            if (is_array($lt_translations)) {
                foreach ($lt_translations as $j => $text) {
                    $translations[$to_translate_map[$j]] = $text;
                }
            }

            $lang_count = 0;
            foreach ($dict as $i => $s) {
                if (!isset($translations[$i]) || empty($translations[$i])) continue;
                $wpdb->update($table, array('translated' => $translations[$i], 'status' => 2), array('id' => $s['id']));
                $processed++;
                $lang_count++;
            }
            if (!isset($run_stats['processed'][$lang])) $run_stats['processed'][$lang] = 0;
            $run_stats['processed'][$lang] += $lang_count;

            $idx = ($idx + 1) % $n;
        }

        update_option('transleti_dict_rr_index', ($start_idx + 1) % $n);

        return $processed;
    }

    /**
     * Crawl pages to trigger TranslatePress string discovery.
     *
     * Visits translated URLs via HTTP so TranslatePress detects translatable strings.
     * State is stored in wp_options for portability (no file system dependency).
     * Crawls CRAWL_BATCH_SIZE pages per run, round-robin across languages.
     */
    /**
     * True when TranslatePress has no strings recorded for this language yet.
     *
     * Used to force a crawl regardless of CRAWL_INTERVAL: with an empty
     * dictionary there is nothing to translate, and only rendering pages puts
     * strings there, so waiting out the interval would leave the language
     * permanently untranslated after a wipe or when it is newly added.
     *
     * @param string $default Default language code (e.g. en_US).
     * @param string $lang    Target language code.
     * @return bool
     */
    private function language_has_no_strings($default, $lang) {
        global $wpdb;
        $table = $wpdb->prefix . 'trp_dictionary_' . strtolower($default) . '_' . strtolower($lang);
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
            return true; // table not created yet → definitely needs crawling
        }
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$table}`") === 0;
    }

    /**
     * Build the URL to crawl for one page in one language.
     *
     * Derives scheme and host from the stored URL itself instead of calling
     * home_url(). That call is FILTERED by TranslatePress, so it can return the
     * current language's home ("http://example.com/en_us") while the stored
     * permalinks were normalised to https and carry no language prefix. The old
     * code did str_replace(home_url(), '', $url) and, when the two disagreed,
     * the replacement silently did nothing: the "path" ended up being the whole
     * URL and the crawler requested "https://site/es_es" + "https://site/page/",
     * which 404s. Every page failed, nothing was ever marked, and the crawl
     * stopped dead while still looking busy.
     *
     * Any language prefix already present is stripped before the target one is
     * added, so the result is correct whether or not the default language has a
     * prefix of its own — and a stale cached URL list can no longer produce a
     * double prefix.
     *
     * @param string   $url       Stored absolute permalink.
     * @param string   $lang_slug URL slug of the language to crawl.
     * @param string[] $url_slugs All configured language slugs.
     * @return string Absolute URL, or '' if the stored URL is unusable.
     */
    private function build_crawl_url($url, $lang_slug, $url_slugs) {
        $parts = wp_parse_url($url);
        if (empty($parts['host'])) {
            return '';
        }

        $scheme = isset($parts['scheme']) ? $parts['scheme'] : 'https';
        $base   = $scheme . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $path   = isset($parts['path']) ? $parts['path'] : '/';

        // Drop a leading language segment, whichever language it belongs to.
        foreach ($url_slugs as $slug) {
            $slug = trim((string) $slug, '/');
            if ($slug === '') {
                continue;
            }
            if (preg_match('#^/' . preg_quote($slug, '#') . '(/|$)#i', $path)) {
                $path = substr($path, strlen($slug) + 1);
                break;
            }
        }

        $path = '/' . ltrim($path, '/');
        $tail = isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '';

        return $base . '/' . trim($lang_slug, '/') . $path . $tail;
    }

    private function crawl_pages($default, $langs, $settings) {
        $crawl_state = get_option('transleti_trp_crawl_state', array());
        $url_slugs = isset($settings['url-slugs']) ? $settings['url-slugs'] : array();
        $now = time();

        // Build list of target languages
        $target_langs = array();
        foreach ($langs as $lang) {
            if ($lang !== $default) {
                $target_langs[] = $lang;
            }
        }
        if (empty($target_langs)) return;

        // Get all crawlable URLs (cached in transient for 1 hour)
        $urls = get_transient('transleti_trp_crawl_urls');
        if ($urls === false) {
            $urls = $this->get_crawlable_urls();
            set_transient('transleti_trp_crawl_urls', $urls, 3600);
            // Each time the list is rebuilt, forget pages and languages that no
            // longer exist: the state only ever grew (246,517 keys on one site).
            if (!empty($urls)) {
                $crawl_state = self::prune_crawl_state($crawl_state, $urls, $target_langs);
                update_option('transleti_trp_crawl_state', $crawl_state, false);
                $fails = get_option('transleti_trp_crawl_fails', array());
                if (is_array($fails) && $fails) {
                    update_option('transleti_trp_crawl_fails', self::prune_crawl_state($fails, $urls, $target_langs), false);
                }
            }
        }
        if (empty($urls)) return;

        // A language whose dictionary is empty has nothing discovered yet: either
        // it was just added, or the translations were wiped. Crawling is what
        // discovers strings (TranslatePress only records them while a page is
        // rendered), so such a language MUST be crawled now — otherwise the
        // 7-day CRAWL_INTERVAL keeps skipping pages that were crawled before the
        // wipe and the site never re-translates on its own. Self-healing: no
        // manual "clear crawl state" needed.
        $force_crawl = array();
        foreach ($target_langs as $lang) {
            $force_crawl[$lang] = $this->language_has_no_strings($default, $lang);
        }

        // Round-robin: start from last crawl language index
        $crawl_lang_idx = (int) get_option('transleti_trp_crawl_lang_idx', 0);
        $n_langs = count($target_langs);

        // Decide WHAT to crawl first, then crawl it. See plan_crawl().
        $queue = self::plan_crawl($urls, $target_langs, $crawl_state, $force_crawl, $crawl_lang_idx, $now, self::CRAWL_BATCH_SIZE, self::CRAWL_INTERVAL);
        if (empty($queue)) return;

        $crawled = 0;
        $crawl_fails = get_option('transleti_trp_crawl_fails', array());
        if (!is_array($crawl_fails)) {
            $crawl_fails = array();
        }
        $state_dirty = false;

        $crawl_start = microtime(true);
        foreach ($queue as $item) {
            if ((microtime(true) - $crawl_start) >= self::CRAWL_TIME_BUDGET) break;

            $lang = $item[0];
            $page = $item[1];
            $key  = $lang . '|' . $page['id'];

            $lang_slug = isset($url_slugs[$lang]) ? $url_slugs[$lang] : strtolower($lang);
            $translated_url = $this->build_crawl_url($page['url'], $lang_slug, $url_slugs);
            if ($translated_url === '') {
                continue;
            }

            $response = wp_remote_get($translated_url, array(
                // Filterable, 30 s by default. Where the site's own domain goes
                // through a proxy or a slow uplink, an uncached page can take
                // well over 5 s to render, and every timeout counted as a failed
                // crawl: the queue stopped advancing and pages stayed behind 503.
                'timeout'     => max(5, (int) apply_filters('transleti_crawl_timeout', 30)),
                'sslverify'   => false,
                'user-agent'  => 'TRP-Crawler/1.0 (internal string discovery)',
                // The gates let the crawler through by this header, not by IP:
                // behind a proxy or CDN the request comes back with a public IP.
                'headers'     => Transleti_Crawl_Auth::headers(),
                'blocking'    => true,
            ));

            if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) < 400) {
                $crawl_state[$key] = $now;
                $crawled++;
                unset($crawl_fails[$key]);
                $state_dirty = true;
            } else {
                // A page that cannot be fetched must NOT be retried forever.
                // After MAX_CRAWL_FAILS tries it is marked as visited so the
                // queue moves on; the normal CRAWL_INTERVAL brings it back later.
                $crawl_fails[$key] = (isset($crawl_fails[$key]) ? (int) $crawl_fails[$key] : 0) + 1;
                if ($crawl_fails[$key] >= self::MAX_CRAWL_FAILS) {
                    $crawl_state[$key] = $now;
                    unset($crawl_fails[$key]);
                }
                $state_dirty = true;
            }

            usleep(10000); // 10ms between requests
        }

        if ($state_dirty) {
            update_option('transleti_trp_crawl_state', $crawl_state, false);
            update_option('transleti_trp_crawl_fails', $crawl_fails, false);
        }

        // Rotate the language on EVERY run, not only on a successful one. This
        // used to sit inside "if ($crawled > 0)", so a language whose pages all
        // failed kept the index pinned to itself: it was picked first again on
        // the next run, burned the whole time budget failing again, and the
        // languages behind it never got a turn.
        update_option('transleti_trp_crawl_lang_idx', ($crawl_lang_idx + 1) % $n_langs, false);

        if ($crawled > 0) {
            transleti_log(sprintf('[Transleti-TRP-Batch] Crawled %d pages for string discovery', $crawled));
        }
    }

    /**
     * Pick the pages to crawl in this run, in order.
     *
     * NEW PAGES FIRST. A page that was never crawled in a language is served
     * behind the pending-translation page (503) until it is; a page crawled
     * more than CRAWL_INTERVAL ago is already live and only being refreshed.
     * Both used to share one queue walked in a fixed order, so on a large site
     * the weekly refresh of thousands of live pages sat in front of a listing
     * published today, and a newly added language waited days for its home
     * page. Now every run spends its budget on never-crawled pages first, and
     * only what is left on refreshes.
     *
     * Within each phase the budget is shared round-robin between languages,
     * starting at $lang_idx, exactly as before. Pure function: no I/O.
     *
     * @return array List of array( $lang, $page ).
     */
    public static function plan_crawl(array $urls, array $langs, array $state, array $force, $lang_idx, $now, $batch, $interval) {
        $queue  = array();
        $n      = count($langs);
        if ($n === 0 || $batch <= 0) {
            return $queue;
        }

        $phases = array(
            // Never crawled (or the language must be rediscovered).
            function ($lang, $key, $page) use ($state, $force) {
                return !empty($force[$lang]) || !isset($state[$key]);
            },
            // Crawled, but changed since (or past the safety-net interval).
            function ($lang, $key, $page) use ($state, $force, $now, $interval) {
                if (!empty($force[$lang]) || !isset($state[$key])) {
                    return false;
                }
                $modified = isset($page['modified']) ? (int) $page['modified'] : 0;
                return $modified > (int) $state[$key] || ($now - $state[$key]) > $interval;
            },
        );

        $taken = array();
        foreach ($phases as $wanted) {
            for ($attempt = 0; $attempt < $n && count($queue) < $batch; $attempt++) {
                $lang     = $langs[((int) $lang_idx + $attempt) % $n];
                $per_lang = max(1, (int) ceil(($batch - count($queue)) / max(1, $n - $attempt)));
                $got      = 0;
                foreach ($urls as $page) {
                    if ($got >= $per_lang) break;
                    $key = $lang . '|' . $page['id'];
                    if (isset($taken[$key]) || !$wanted($lang, $key, $page)) continue;
                    $queue[] = array($lang, $page);
                    $taken[$key] = true;
                    $got++;
                }
            }
            if (count($queue) >= $batch) break;
        }

        return $queue;
    }

    /**
     * Keep only the crawl-state keys ("lang|page_id") of pages that still exist,
     * in languages that are still configured. Pure function: no I/O.
     *
     * @param array $state Crawl state or fail counters keyed by "lang|page_id".
     * @param array $urls  Current crawlable URL list (items with 'id').
     * @param array $langs Current target languages.
     * @return array
     */
    public static function prune_crawl_state(array $state, array $urls, array $langs) {
        $ids = array();
        foreach ($urls as $page) {
            if (isset($page['id'])) {
                $ids[$page['id']] = true;
            }
        }
        $langs = array_flip($langs);
        foreach ($state as $key => $value) {
            $parts = explode('|', (string) $key, 2);
            if (count($parts) !== 2 || !isset($langs[$parts[0]]) || !isset($ids[$parts[1]])) {
                unset($state[$key]);
            }
        }
        return $state;
    }

    /**
     * Drop the cached crawlable-URL list so the next cron run rebuilds it and
     * picks up newly published pages/terms immediately.
     */
    public function invalidate_crawl_urls() {
        delete_transient('transleti_trp_crawl_urls');
    }

    /**
     * Is this a WooCommerce product that belongs to another post (e.g. the
     * checkout product HivePress attaches to each listing)?
     */
    private function is_child_product($pid) {
        if (get_post_type($pid) !== 'product') return false;
        $parent = (int) wp_get_post_parent_id($pid);
        return $parent > 0 && get_post_type($parent) !== 'product';
    }

    private function get_crawlable_urls() {
        $urls = array();

        $post_types = get_post_types(array('public' => true), 'names');
        $posts = get_posts(array(
            'post_type'      => array_values($post_types),
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'fields'         => 'ids',
        ));

        // Last change of each post, in one query, so plan_crawl() can recrawl a
        // page as soon as it changes instead of on a blind timer.
        $modified = array();
        if (!empty($posts)) {
            global $wpdb;
            foreach (array_chunk($posts, 1000) as $chunk) {
                $in = implode(',', array_map('intval', $chunk));
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- integer IDs only.
                foreach ($wpdb->get_results("SELECT ID, post_modified_gmt FROM {$wpdb->posts} WHERE ID IN ($in)") as $row) {
                    $modified[(int) $row->ID] = (int) strtotime($row->post_modified_gmt . ' UTC');
                }
            }
        }

        $front = (int) get_option('page_on_front');
        $first = array();
        foreach ($posts as $pid) {
            // A WooCommerce product attached to another content item (HivePress
            // creates one per listing for checkout) redirects to that item:
            // crawling it only renders the parent page again. On a listings
            // site this was half of all crawl work.
            if (apply_filters('transleti_skip_crawl_post', $this->is_child_product($pid), $pid)) continue;

            $permalink = get_permalink($pid);
            if (!$permalink) continue;
            $permalink = str_replace('http://', 'https://', $permalink);
            $item = array('id' => 'post_' . $pid, 'url' => $permalink, 'modified' => isset($modified[$pid]) ? $modified[$pid] : 0);

            // Home page and regular pages first: they are what a visitor of a
            // newly added language lands on.
            if ((int) $pid === $front || get_post_type($pid) === 'page') {
                if ((int) $pid === $front) {
                    array_unshift($first, $item);
                } else {
                    $first[] = $item;
                }
            } else {
                $urls[] = $item;
            }
        }
        $urls = array_merge($first, $urls);

        $taxonomies = get_taxonomies(array('public' => true), 'names');
        foreach ($taxonomies as $tax) {
            $terms = get_terms(array('taxonomy' => $tax, 'hide_empty' => false));
            if (is_wp_error($terms) || empty($terms)) continue;
            foreach ($terms as $term) {
                $link = get_term_link($term);
                if (is_wp_error($link)) continue;
                $link = str_replace('http://', 'https://', $link);
                $urls[] = array('id' => 'term_' . $term->term_id, 'url' => $link);
            }
        }

        return $urls;
    }

    /**
     * Post-process translations: strip ##SAME##, retry failures individually,
     * chunk long texts, and retry untranslated segments.
     *
     * @param array  $originals   Original texts sent for translation.
     * @param mixed  $translations Array of translations (or null/false on total failure).
     * @param string $source_code 2-letter source language code.
     * @param string $target_code 2-letter target language code.
     * @return array Cleaned array of translations.
     */
    private function post_process_translations($originals, $translations, $source_code, $target_code) {
        if (!is_array($translations)) {
            $translations = array_fill(0, count($originals), null);
        }

        // Ensure array has same size as originals
        foreach ($originals as $i => $text) {
            if (!isset($translations[$i])) {
                $translations[$i] = null;
            }
        }

        // Strip ##SAME## prefix
        foreach ($translations as $i => $val) {
            if ($val !== null && strpos($val, '##SAME##') === 0) {
                $translations[$i] = substr($val, 8);
            }
        }

        // Retry null translations (batch failures) individually via direct API
        if ($this->api) {
            foreach ($translations as $i => $val) {
                if ($val === null && !empty($originals[$i])) {
                    // Protect entities before individual retry
                    list($protected, $retry_sc_map) = $this->protect_special_content($originals[$i]);
                    if (strlen($protected) > self::CHUNK_MAX_CHARS) {
                        $result = $this->translate_long_text($protected, $source_code, $target_code);
                    } else {
                        $result = $this->api->translate($protected, $source_code, $target_code);
                    }
                    if ($result !== false) {
                        $translations[$i] = $this->restore_special_content($result, $retry_sc_map);
                    }
                }
            }
        }

        // Detect untranslated segments (LT returned same text) and retry
        if ($this->api) {
            foreach ($translations as $i => $val) {
                if ($val !== null && $this->is_same_text($originals[$i], $val)) {
                    // Only retry phrases with 3+ words (skip short terms)
                    // Also skip Latin placeholder text (lorem ipsum), and codes such as
                    // registration numbers: the engine is right to leave those unchanged.
                    if (str_word_count($originals[$i]) >= 3
                        && !Transleti_Retry_Casing::is_code_like($originals[$i])
                        && !preg_match('/\b(lorem|ipsum|mollis|vivamus|senectus|pretium|primis|habitasse|ultricies|tortor|fusce|morbi|volutpat|risus|curae|malesuada|lacus|convallis|eleifend|facilisi|blandit|cursus|gravida|sociis|dapibus|feugiat|suscipit|taciti|sagittis|euismod|aptent|nullam|netus)\b/i', $originals[$i])) {
                        $retry = $this->retry_untranslated_segment($originals[$i], $source_code, $target_code);
                        if ($retry !== null) {
                            $translations[$i] = $retry;
                        }
                    }
                }
            }
        }

        return $translations;
    }

    /**
     * Check if two texts are effectively the same (translation unchanged).
     * Normalizes HTML entities, case, and trailing punctuation.
     *
     * @param string $a Original text.
     * @param string $b Translated text.
     * @return bool True if texts are effectively identical.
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
     * Uses two strategies:
     * 1. Normalize (& → and, lowercase, add period) → translate → restore casing
     * 2. Split at connectors (and, &, or, to, for, with) → translate parts → reassemble
     *
     * @param string $text   Original text.
     * @param string $source 2-letter source language code.
     * @param string $target 2-letter target language code.
     * @return string|null Translated text, or null if all retries failed.
     */
    private function retry_untranslated_segment($text, $source, $target) {
        if (!$this->api) return null;

        // Casing style is read from the source as written, before any token replaces
        // part of it (see Transleti_Retry_Casing::detect for why the old "two capitals
        // anywhere" rule title-cased plain sentences).
        $style = Transleti_Retry_Casing::detect($text);

        // Protect HTML entities and shortcodes before normalization, then the format
        // placeholders (%1$s...) so the lowercasing and casing restore cannot alter them.
        list($text, $sc_map) = $this->protect_special_content($text);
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
                // Restore entities and shortcodes
                $result = $this->restore_special_content($result, $sc_map);
                transleti_log(sprintf(
                    '[Transleti-TRP] Retry success (normalize): "%s" -> "%s"',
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
                    // Translate content part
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
                // Restore entities and shortcodes
                $reassembled = $this->restore_special_content($reassembled, $sc_map);
                transleti_log(sprintf(
                    '[Transleti-TRP] Retry success (split): "%s" -> "%s"',
                    mb_substr($text, 0, 60), mb_substr($reassembled, 0, 60)
                ));
                return $reassembled;
            }
        }

        return null;
    }

    /**
     * Translate long text by chunking into pieces under CHUNK_MAX_CHARS.
     * Three-phase splitting: double newlines → single newlines → HTML block tags.
     *
     * @param string $text   Full text to translate.
     * @param string $source 2-letter source language code.
     * @param string $target 2-letter target language code.
     * @return string|false Translated text or false on failure.
     */
    private function translate_long_text($text, $source, $target) {
        if (!$this->api) return false;

        if (strlen($text) <= self::CHUNK_MAX_CHARS) {
            return $this->api->translate($text, $source, $target);
        }

        // Phase 1: Split on double newlines (paragraph breaks)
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

        // Phase 2: Split oversized chunks on single newlines
        $final_chunks = array();
        foreach ($chunks as $chunk) {
            if (strlen($chunk) <= self::CHUNK_MAX_CHARS) {
                $final_chunks[] = $chunk;
                continue;
            }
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

        // Phase 3: Split on HTML block closing tags
        $safe_chunks = array();
        foreach ($final_chunks as $chunk) {
            if (strlen($chunk) <= self::CHUNK_MAX_CHARS) {
                $safe_chunks[] = $chunk;
                continue;
            }
            $block_parts = preg_split('/(<\/(?:p|li|ul|ol|div|h[1-6]|tr|td|th|section|article|blockquote)>)/i', $chunk, -1, PREG_SPLIT_DELIM_CAPTURE);
            $sub = '';
            foreach ($block_parts as $piece) {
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

        // Translate each chunk
        $translated_parts = array();
        foreach ($safe_chunks as $i => $chunk) {
            if (empty(trim($chunk))) {
                $translated_parts[] = $chunk;
                continue;
            }
            $result = $this->api->translate($chunk, $source, $target);
            if ($result === false) {
                transleti_log(sprintf(
                    '[Transleti-TRP] Chunk %d/%d failed (length: %d) - aborting',
                    $i + 1, count($safe_chunks), strlen($chunk)
                ));
                return false;
            }
            $translated_parts[] = $result;
        }

        return implode('', $translated_parts);
    }

    /**
     * Protect HTML entities and WordPress shortcodes from translation.
     *
     * Replaces &entity; / &#nnnn; / &#xHH; patterns and [shortcode ...] patterns
     * with numbered placeholders that LibreTranslate will pass through unchanged.
     *
     * @param string $text Text to protect.
     * @return array Array of (protected text, placeholder map).
     */
    /**
     * Check if a string is a pure placeholder/template that should not be translated.
     * These strings are copied as-is since they have no real translatable text.
     */
    private function is_untranslatable_string($text) {
        $text = trim($text);
        if ($text === '') return true;

        // Pure numeric (already handled by promote_untranslated, but catch here too)
        if (preg_match('/^[0-9]+$/', $text)) return true;

        // Template placeholders: %astra%, %theme_name%, etc.
        if (preg_match('/^%[a-zA-Z_][a-zA-Z0-9_-]*%$/', $text)) return true;

        // Double-percent template tags: %%post_title%%, %%sep%%, etc.
        if (preg_match('/^%%[a-zA-Z_][a-zA-Z0-9_-]*%%$/', $text)) return true;

        // Printf format specifiers alone: %s, %d, %1$s, %2$d, etc.
        if (preg_match('/^%[0-9]*\$?[sdfbcoeEgGhHuUxX]$/', $text)) return true;

        // File paths and media URLs — translating these breaks images/assets
        if (preg_match('/\.(jpg|jpeg|png|gif|svg|webp|ico|bmp|tiff|avif|mp4|mp3|pdf|zip|css|js|woff2?|ttf|eot)(\?[^\s]*)?$/i', $text)) return true;

        // Paths starting with /wp-content/ or /uploads/
        if (preg_match('#^/?(wp-content|uploads|wp-includes|wp-admin)/#i', $text)) return true;

        // Full URLs (http/https) — not translatable text
        if (preg_match('#^https?://#i', $text)) return true;

        // Data URIs
        if (preg_match('/^data:/i', $text)) return true;

        // CSS values: hex colors, rgba, var(), calc(), etc.
        if (preg_match('/^(#[0-9a-fA-F]{3,8}|rgba?\(|var\(|calc\(|url\()/i', $text)) return true;

        // Pure HTML tags without text content (img, br, hr, input, etc.)
        if (preg_match('/^<(img|br|hr|input|meta|link|source|track|wbr|embed|area)\b[^>]*\/?>$/i', $text)) return true;

        return false;
    }

    private function protect_special_content($text) {
        $map = array();
        $idx = 0;

        // 1. Protect HTML entities: &copy; &#8217; &#x200B; &amp; &hellip; etc.
        $text = preg_replace_callback('/&(?:#(?:x[0-9a-fA-F]+|[0-9]+)|[a-zA-Z][a-zA-Z0-9]*);/', function ($m) use (&$map, &$idx) {
            $ph = 'HTEPH' . $idx++;
            $map[$ph] = $m[0];
            return $ph;
        }, $text);

        // 2. Protect WordPress shortcodes: [tag], [tag attr="val"], [/tag]
        //    Runs AFTER entity protection so [&hellip;] becomes [HTEPH0] first.
        $text = preg_replace_callback('/\[(\/?[a-zA-Z_][a-zA-Z0-9_-]*)(?:\s[^\]]*)?\]/', function ($m) use (&$map, &$idx) {
            $ph = 'SCPH' . $idx++;
            $map[$ph] = $m[0];
            return $ph;
        }, $text);

        return array($text, $map);
    }

    /**
     * Restore HTML entities and shortcodes from placeholders.
     *
     * Restores SCPH (shortcode) placeholders first because their stored values
     * may contain HTEPH (entity) placeholders from the protection phase.
     *
     * @param string $text Text with placeholders.
     * @param array  $map  Placeholder-to-original map.
     * @return string Restored text.
     */
    private function restore_special_content($text, $map) {
        if (empty($map)) return $text;

        // Restore shortcodes first (SCPH values may contain HTEPH references)
        foreach ($map as $ph => $orig) {
            if (strpos($ph, 'SCPH') === 0) {
                $text = str_replace($ph, $orig, $text);
            }
        }
        // Then restore HTML entities
        foreach ($map as $ph => $orig) {
            if (strpos($ph, 'HTEPH') === 0) {
                $text = str_replace($ph, $orig, $text);
            }
        }
        return $text;
    }

    /**
     * Replace "Do Not Translate" words with numbered placeholders.
     *
     * @param string $text Text to protect.
     * @return array Array of (protected text, placeholder map).
     */
    private function protect_dnt_words($text) {
        static $words = null;
        if ($words === null) {
            $opts = get_option('transleti_settings', array());
            $raw  = isset($opts['do_not_translate']) ? $opts['do_not_translate'] : '';
            $words = array_filter(array_map('trim', explode("\n", $raw)));
            usort($words, function($a, $b) { return strlen($b) - strlen($a); });
        }
        if (empty($words)) return array($text, array());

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
     * @param string $text  Text with placeholders.
     * @param array  $map   Placeholder-to-word map.
     * @return string Restored text.
     */
    private function restore_dnt_words($text, $map) {
        foreach ($map as $placeholder => $word) {
            $text = str_replace($placeholder, $word, $text);
        }
        return $text;
    }
// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB
}
