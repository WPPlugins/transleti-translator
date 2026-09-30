<?php

if (!defined('ABSPATH')) {
    die;
}

class Transleti_LibreTranslate_Translator extends TRP_Machine_Translator {
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB


    // Batch size for API requests (LibreTranslate proxy limit is 10)
    const BATCH_SIZE = 10;

    /** @var Transleti_Engine_Adapter|null Shared API client */
    private $api_client = null;

    /**
     * Get or create the shared API client.
     *
     * @return Transleti_Engine_Adapter
     */
    private function get_api_client() {
        if (null === $this->api_client) {
            if (!class_exists('Transleti_Engine_Adapter')) {
                require_once __DIR__ . '/class-engine-adapter.php';
            }
            $this->api_client = Transleti_Engine_Adapter::from_settings('translatepress');
        }
        return $this->api_client;
    }

    public function translate_array($strings_array, $target_language_code, $source_language_code = 'en') {
        if (empty($strings_array)) {
            return array();
        }

        // Skip unsupported target languages (cached for 24h)
        if ($this->is_unsupported_language($target_language_code)) {
            return array();
        }

        // Validate API key before translating
        $api_client = $this->get_api_client();
        if ($api_client) {
            $status = $api_client->check_api_status();
            if (!$status['valid']) {
                transleti_log('[Transleti-TRP] API blocked: ' . $status['message']);
                update_option('transleti_api_last_error', $status, false);
                return array();
            }
        }

        $is_ajax_request = (defined('DOING_AJAX') && DOING_AJAX) || (defined('REST_REQUEST') && REST_REQUEST) || (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower(sanitize_text_field(wp_unslash($_SERVER['HTTP_X_REQUESTED_WITH']))) === 'xmlhttprequest');
        $is_background_cli = (php_sapi_name() === 'cli' || defined('WP_CLI'));

        // ON-THE-FLY OFF BY DEFAULT. Transleti principle: never HTTP-to-LT on a
        // frontend page render (blocking the render is bad for UX/SEO). The cron
        // batch fills TRP's tables proactively via the Redis queue; strings not
        // yet translated fall back to the source language until the next batch
        // tick. Filterable for a per-site override. CLI/batch and AJAX (below)
        // keep translating -- the batch does the real work, the editor is explicit.
        $max_translations_on_render = (int) apply_filters( 'transleti_max_render_translations', 0 );
        $max_translations_on_ajax = 200;    // AJAX can handle more

        // CLI/batch mode: no limit - translate everything
        if ($is_background_cli) {
            $limit = PHP_INT_MAX;
        } else {
            $limit = $is_ajax_request ? $max_translations_on_ajax : $max_translations_on_render;
        }

        // Server URL and API key are NOT read from TranslatePress: the engine
        // adapter resolves them from Transleti's own settings. Kept as empty
        // placeholders because send_batch_request() still accepts (and ignores)
        // them for call-site compatibility.
        $url     = '';
        $api_key = '';

        $translated = array();

        // Separate empty strings and strings to translate
        $to_translate = array();
        $indices = array();

        foreach ($strings_array as $index => $string) {
            if (empty(trim($string))) {
                $translated[$index] = $string;
            } else {
                $to_translate[] = $string;
                $indices[] = $index;
            }
        }

        // Apply limit
        if (count($to_translate) > $limit) {
            // Return originals for strings beyond limit
            for ($i = $limit; $i < count($to_translate); $i++) {
                $translated[$indices[$i]] = $to_translate[$i];
            }
            $to_translate = array_slice($to_translate, 0, $limit);
            $indices = array_slice($indices, 0, $limit);
        }

        // If limit is 0, try to get from DB cache
        if ($limit === 0) {
            foreach ($strings_array as $index => $string) {
                if (!isset($translated[$index])) {
                    $translated[$index] = $this->get_from_cache($string, $target_language_code);
                }
            }
            ksort($translated);
            return $translated;
        }

        // Protect HTML entities and shortcodes before sending to LibreTranslate
        $sc_maps = array();
        foreach ($to_translate as $i => $text) {
            list($to_translate[$i], $sc_maps[$i]) = $this->protect_special_content($text);
            if (!empty($sc_maps[$i])) {
            }
        }

        // Batch translate using LibreTranslate batch API
        if (!empty($to_translate)) {
            $batches = array_chunk($to_translate, self::BATCH_SIZE);
            $batch_indices = array_chunk($indices, self::BATCH_SIZE);

            foreach ($batches as $batch_num => $batch) {
                $results = $this->send_batch_request($url, $batch, $source_language_code, $target_language_code, $api_key);

                if ($results !== false && is_array($results)) {
                    foreach ($results as $i => $result) {
                        $original_index = $batch_indices[$batch_num][$i];
                        $original_string = $batch[$i];

                        // Restore HTML entities and shortcodes in the result
                        $sc_idx = array_search($original_index, $indices);
                        if ($result !== null && $sc_idx !== false && !empty($sc_maps[$sc_idx])) {
                            $result = $this->restore_special_content($result, $sc_maps[$sc_idx]);
                            // Also restore in original_string for same-text comparison
                            $original_string = $this->restore_special_content($original_string, $sc_maps[$sc_idx]);
                        }

                        if ($result !== null && $result !== $original_string) {
                            $translated[$original_index] = $result;
                            if ($this->machine_translator_logger) {
                                $this->machine_translator_logger->count_towards_quota($original_string);
                            }
                        } elseif ($result === $original_string) {
                            // The engine returned the source text unchanged (brand
                            // name, already-target-language string, or a failure the
                            // adapter absorbed). Return it PLAIN.
                            //
                            // The connector used to prefix a '##SAME##' marker here
                            // for its batch cron to detect. That is deliberately gone:
                            // TranslatePress also calls this method directly to
                            // translate a page on the fly and stores whatever we
                            // return, so the marker leaked into trp_dictionary and
                            // visitors saw literal "##SAME##Text" on the page. The
                            // batch does not need it — post_process_translations()
                            // already detects "translation == original" via
                            // is_same_text() and retries those segments.
                            $translated[$original_index] = $original_string;
                        } else {
                            $translated[$original_index] = null;
                        }
                    }
                } else {
                    // Batch failed - mark all as null
                    foreach ($batch_indices[$batch_num] as $idx) {
                        $translated[$idx] = null;
                    }
                    transleti_log("[LibreTranslate] Batch request failed");
                }

                // Small delay between batches
                if ($batch_num < count($batches) - 1) {
                    usleep(10000); // 10ms between batches
                }
            }
        }

        ksort($translated);
        return $translated;
    }

    /**
     * Send batch request to LibreTranslate API
     *
     * @param string $url LibreTranslate URL
     * @param array $texts Array of texts to translate
     * @param string $source Source language code
     * @param string $target Target language code
     * @param string $api_key Optional API key
     * @return array|false Array of translated texts or false on error
     */
    /**
     * Send a batch to the translation engine.
     *
     * The connector version posted straight to the LibreTranslate endpoint stored
     * in TranslatePress's own settings. That is deliberately gone: everything now
     * goes through Transleti_Engine_Adapter, so this path gets the same billing
     * gate, "do not translate" list, target-script guard and gateway routing as
     * the rest of the plugin — and the server URL / API key live in Transleti's
     * settings instead of being asked for a second time inside TranslatePress.
     *
     * $url and $api_key are kept in the signature for call-site compatibility and
     * are intentionally unused.
     *
     * @param string $url    Unused (kept for signature compatibility).
     * @param array  $texts  Strings to translate.
     * @param string $source Source language code.
     * @param string $target Target language code.
     * @param string $api_key Unused (kept for signature compatibility).
     * @return array|false Aligned array of translations, or false on failure.
     */
    private function send_batch_request($url, $texts, $source, $target, $api_key = '') {
        unset($url, $api_key);

        if (empty($texts)) {
            return array();
        }

        $result = $this->get_api_client()->translate_batch(array_values($texts), $source, $target, 'text');

        if (!is_array($result)) {
            transleti_log('[Transleti-TRP] Batch translation failed for ' . $source . '->' . $target);
            return false;
        }

        // The adapter returns the array aligned with the input keys, filling any
        // string it could not translate with the ORIGINAL text. The caller treats
        // "same as original" as untranslated (##SAME##), so failures degrade into
        // "not translated yet" instead of storing a wrong value.
        return array_values($result);
    }

    /**
     * Single request for backwards compatibility
     */
    private function send_request($url, $text, $source, $target, $api_key = '') {
        $result = $this->send_batch_request($url, array($text), $source, $target, $api_key);
        return ($result !== false && isset($result[0])) ? $result[0] : false;
    }

    /**
     * Try to get translation from DB cache
     */
    private function get_from_cache($string, $target_language_code) {
        global $wpdb;

        $map = array(
            'en' => 'en_us', 'es' => 'es_es', 'fr' => 'fr_fr',
            'de' => 'de_de', 'it' => 'it_it', 'pt' => 'pt_pt',
            'ru' => 'ru_ru', 'tr' => 'tr_tr', 'pl' => 'pl_pl',
            'nl' => 'nl_nl', 'bg' => 'bg_bg', 'da' => 'da_dk',
            'ro' => 'ro_ro', 'nb' => 'nb_no', 'sv' => 'sv_se',
            'hu' => 'hu_hu', 'cs' => 'cs_cz',
        );

        // For pt_BR locale, TRP uses pt_br table (not pt_pt)
        // The target_language_code here is the 2-letter LT code ('pt'),
        // but we need context to know if it's pt_PT or pt_BR.
        // Check the TRP settings for the actual locale.
        $trp_locale = isset($map[$target_language_code]) ? $map[$target_language_code] : $target_language_code . '_' . $target_language_code;
        $table = $wpdb->prefix . 'trp_gettext_' . $trp_locale;

        $original_id = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}trp_original_strings WHERE original = %s LIMIT 1",
            $string
        ));

        if ($original_id) {
            $table_exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
            if ($table_exists) {
                $translated_db = $wpdb->get_var($wpdb->prepare(
                    "SELECT translated FROM {$table} WHERE original_id = %d AND status = 2 LIMIT 1",
                    $original_id
                ));
                if (!empty($translated_db)) {
                    return $translated_db;
                }
            }
        }

        return $string;
    }

    public function translate($strings, $target_language_code, $source_language_code = null) {
        if (!is_array($strings)) {
            $strings = array($strings);
        }

        if (empty($strings)) {
            return array();
        }

        if ($source_language_code === null) {
            $source_language_code = $this->settings['default-language'] ?? 'en_US';
        }

        $source_code = $this->get_engine_specific_language_codes(array($source_language_code));
        $target_code = $this->get_engine_specific_language_codes(array($target_language_code));

        $source_lang = !empty($source_code) ? $source_code[0] : 'en';
        $target_lang = !empty($target_code) ? $target_code[0] : 'es';

        return $this->translate_array($strings, $target_lang, $source_lang);
    }

    /**
     * TranslatePress expects array( 'error' => bool, 'message' => string ).
     *
     * The connector's old API client returned exactly that shape, but the new
     * Transleti_Engine_Adapter::test_connection() returns a plain bool (it only
     * reports whether the engine is configured). So we build TRP's shape here:
     * first the billing/API-key gate (the actionable failure for a customer),
     * then a real round-trip translation as the definitive proof.
     */
    /**
     * Validate the connection. This is what TranslatePress's "Test API
     * Credentials" button calls (wp_ajax test_api_key).
     *
     * TranslatePress's contract for that button is: return a WP_Error to report
     * a failure — anything else is treated as success and printed in the result
     * popup. So failures MUST be WP_Error, otherwise a wrong API key would still
     * be reported as "verification was successful". On success we return an
     * HTTP-response-shaped array so the popup shows something meaningful.
     *
     * Our own callers (check_api_key / automatic_translate_error_check) handle
     * both shapes.
     *
     * @return array|WP_Error
     */
    public function test_request() {
        $api = $this->get_api_client();

        $status = $api->check_api_status();
        if ( empty( $status['valid'] ) ) {
            return new WP_Error(
                'transleti_api_key',
                ! empty( $status['message'] )
                    ? $status['message']
                    : __( 'The Transleti API key is missing or not active for this site.', 'transleti-translator' ),
                $status
            );
        }

        if ( ! $api->test_connection() ) {
            return new WP_Error(
                'transleti_engine_off',
                __( 'Automatic translation is turned off in Transleti → Machine Translation.', 'transleti-translator' )
            );
        }

        $result = $api->translate( 'Hello World', 'en', 'es' );
        if ( ! is_string( $result ) || '' === trim( $result ) || strtolower( trim( $result ) ) === 'hello world' ) {
            return new WP_Error(
                'transleti_no_translation',
                __( 'The translation server did not return a translation. Please try again in a moment.', 'transleti-translator' )
            );
        }

        return array(
            'response' => array(
                'code'    => 200,
                'message' => 'OK',
            ),
            'body'     => wp_json_encode(
                array(
                    'engine'         => 'TransLeti',
                    'test'           => 'Hello World (en → es)',
                    'translatedText' => $result,
                )
            ),
        );
    }

    /**
     * Language codes we can translate into. The old client asked the LibreTranslate
     * server directly; the plugin now routes through the Transleti gateway, so we
     * report the languages the plugin itself supports (single source of truth,
     * and no extra HTTP request on an admin screen).
     */
    public function get_supported_languages() {
        $languages = Transleti_Core::get_instance()->get_component( 'languages' );
        if ( ! $languages ) {
            return array( 'en' );
        }

        $codes = array();
        foreach ( array_keys( $languages->get_all_languages() ) as $locale ) {
            $iso = $languages->get_iso_code( $locale );
            if ( $iso !== '' ) {
                $codes[ $iso ] = true;
            }
        }

        return $codes ? array_keys( $codes ) : array( 'en' );
    }

    public function get_engine_specific_language_codes($languages) {
        $codes = array();

        $map = array(
            'en_US' => 'en', 'en_GB' => 'en',
            'es_ES' => 'es', 'es_AR' => 'es', 'es_MX' => 'es',
            'fr_FR' => 'fr',
            'de_DE' => 'de',
            'it_IT' => 'it',
            'pt_PT' => 'pt', 'pt_BR' => 'pt',
            'ru_RU' => 'ru',
            'ja' => 'ja',
            'zh_CN' => 'zh', 'zh_TW' => 'zh',
            'ar' => 'ar',
            'tr_TR' => 'tr',
            'pl_PL' => 'pl',
            'nl_NL' => 'nl',
            'bg_BG' => 'bg',
            'da_DK' => 'da',
            'et' => 'et',
            'fi' => 'fi',
            'nb_NO' => 'nb',
            'ro_RO' => 'ro',
            'el' => 'el',
            'hu_HU' => 'hu',
            'sv_SE' => 'sv',
            'cs_CZ' => 'cs',
            'uk' => 'uk',
            'vi' => 'vi',
            'th' => 'th',
            'id_ID' => 'id',
            'ko_KR' => 'ko',
            'hi_IN' => 'hi',
        );

        foreach ($languages as $language) {
            if (isset($map[$language])) {
                $codes[] = $map[$language];
            } else {
                $codes[] = substr($language, 0, 2);
            }
        }

        return $codes;
    }

    public function check_api_key() {
        return ! is_wp_error( $this->test_request() );
    }

    /**
     * TranslatePress calls this to decide whether the engine is configured (it
     * refuses to translate when the key is empty). The key lives in Transleti's
     * own settings, so the customer configures it once, in one place.
     */
    public function get_api_key() {
        $settings = get_option('transleti_settings', array());
        return is_array($settings) && isset($settings['api_key']) ? (string) $settings['api_key'] : '';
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

    public function automatic_translate_error_check($machine_translator, $translation_engine, $api_key) {
        if ($translation_engine !== 'libretranslate') {
            return array('message' => '', 'error' => false);
        }

        // The server URL is configured in Transleti (Settings → Transleti →
        // Machine Translation), not here, so point the user at the right screen
        // instead of asking for a URL TranslatePress no longer owns.
        if ( '' === trim( (string) $this->get_api_key() ) ) {
            return array(
                'message' => sprintf(
                    /* translators: %s: link to the Transleti settings screen */
                    __( 'Add your Transleti API key in %s to enable automatic translation.', 'transleti-translator' ),
                    '<a href="' . esc_url( admin_url( 'admin.php?page=transleti-translator&tab=translation' ) ) . '">'
                        . esc_html__( 'Transleti → Machine Translation', 'transleti-translator' ) . '</a>'
                ),
                'error' => true,
            );
        }

        $test = $this->test_request();

        if ( is_wp_error( $test ) ) {
            return array(
                'message' => $test->get_error_message(),
                'error'   => true,
            );
        }

        return array(
            'message' => '',
            'error'   => false,
        );
    }
    /**
     * Check if a language code is unsupported by LibreTranslate.
     *
     * Fetches the list of supported languages from the LT API,
     * caches it for 24 hours, and returns true if the target code
     * is not in the list.
     *
     * @param string $lang_code Target language code (e.g. 'hr', 'ro')
     * @return bool True if unsupported (should be skipped)
     */
    private function is_unsupported_language($lang_code) {
        // Ask the plugin which languages it supports instead of querying a
        // LibreTranslate server directly: requests now go through the Transleti
        // gateway, and the plugin's own language list is the single source of
        // truth. Cached so this stays cheap on render.
        $supported = get_transient('transleti_lt_supported_langs');
        if ($supported === false) {
            $supported = $this->get_supported_languages();
            if (!is_array($supported) || empty($supported)) {
                return false; // Can't check → don't block translation.
            }
            set_transient('transleti_lt_supported_langs', $supported, DAY_IN_SECONDS);
        }
        // Normalize: 'zh-Hans' variations, 'pt-br' → 'pt', etc.
        $code = strtolower(substr($lang_code, 0, 2));
        return !in_array($code, $supported, true) && !in_array($lang_code, $supported, true);
    }
// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB
}
