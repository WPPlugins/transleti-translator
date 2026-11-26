<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * LibreTranslate integration for automatic machine translation.
 */
class Transleti_Machine_Translator {

    private array $settings;
    private ?Transleti_Api_Client $api_client = null;
    private const MAX_BATCH_SIZE  = 10;

    /**
     * Requests to the engine in flight at once. The API gateway allows 8 per key
     * and answers "503 Server busy" beyond that: sending every chunk at once got
     * more 503s than translations, all of them wasted round trips.
     */
    const MAX_PARALLEL = 6;

    /** Seconds after which no new wave is started (the batch tick allows 120). */
    const WAVE_TIME_BUDGET = 90;
    private const MAX_CHAR_LENGTH = 4000;

    public function __construct( array $settings ) {
        $this->settings = $settings;
    }

    /**
     * Check if machine translation is available.
     */
    public function is_available(): bool {
        return $this->settings['machine_translation'] === 'yes'
            && ! empty( $this->settings['libretranslate_url'] );
    }

    /**
     * Whether /detect may be called: same licence gate as translate(). Without
     * it a site with no (or an expired) API key sent every detect call to the
     * proxy, got a 401 each time and, since failures are not cached, repeated
     * the whole batch on every cron run.
     */
    public function can_detect(): bool {
        return $this->is_available() && $this->api_key_ok();
    }

    /**
     * Lazy-construct the gateway client. Kept lazy so the constructor doesn't
     * wake up during cache warmups that never reach a translate call.
     */
    private function api(): Transleti_Api_Client {
        if ( $this->api_client === null ) {
            $this->api_client = new Transleti_Api_Client( $this->settings['api_key'] ?? '' );
        }
        return $this->api_client;
    }

    /**
     * Gate: verify the configured api_key is active for this domain.
     * On failure we persist the last error so the settings screen can surface
     * it, and return false so callers can short-circuit without spending any
     * HTTP budget on requests the LT proxy would reject anyway.
     */
    private function api_key_ok(): bool {
        $status = $this->api()->check_status();
        if ( $status['valid'] ) {
            delete_option( 'transleti_api_last_error' );
            return true;
        }
        update_option( 'transleti_api_last_error', [
            'code'    => $status['code'],
            'message' => $status['message'],
            'time'    => time(),
        ], false );
        return false;
    }

    /**
     * Translate an array of strings.
     *
     * @param array  $strings     Array of strings to translate (keyed by index)
     * @param string $target_lang Target language locale (e.g. 'es', 'fr_FR')
     * @param string $source_lang Source language locale
     * @return array Translated strings keyed by original string
     */
    public function translate( array $strings, string $target_lang, string $source_lang ): array {
        if ( empty( $strings ) || ! $this->is_available() ) {
            return [];
        }
        if ( ! $this->api_key_ok() ) {
            return [];
        }

        // Currency symbols and abbreviations must never reach the engine. Given a
        // bare "kr" with no context the model invents an answer: measured on this
        // site it returned ログイン (Japanese), 한국어 (Korean), 页:1 (Chinese) and
        // "unit description in lists" (Lithuanian). The damage shows up in the
        // currency switcher, which lists every currency in every language, so a
        // Japanese visitor saw "login" where the Swedish krona should be. Symbols
        // read the same everywhere: hold them back and echo them verbatim.
        $currency_tokens = [];
        foreach ( $strings as $ct_key => $ct_string ) {
            // Codes-only strings (licences, VAT IDs) are held back the same way.
            if ( self::is_currency_token( (string) $ct_string ) || self::is_code_only( (string) $ct_string ) ) {
                $currency_tokens[ (string) $ct_string ] = (string) $ct_string;
                unset( $strings[ $ct_key ] );
            }
        }
        if ( empty( $strings ) ) {
            return $currency_tokens;
        }

        $languages  = Transleti_Core::get_instance()->get_component( 'languages' );
        $source_iso = $languages ? $languages->get_iso_code( $source_lang ) : substr( $source_lang, 0, 2 );
        $target_iso = $languages ? $languages->get_iso_code( $target_lang ) : substr( $target_lang, 0, 2 );

        // Decorative wrapping quotes (❝ ❞ « » “ ” …) make Argos echo the whole
        // string back untranslated. Peel them off, translate the core, and
        // reattach them to the result. Same idea as the ALL-CAPS handling.
        $wrap_pre = []; $wrap_suf = []; $wrap_full = [];
        foreach ( $strings as $wk => $ws ) {
            list( $wp, $wc, $wsuf ) = $this->strip_wrapping( (string) $ws );
            if ( $wp !== '' || $wsuf !== '' ) {
                $wrap_full[ $wk ] = (string) $ws;
                $wrap_pre[ $wk ]  = $wp;
                $wrap_suf[ $wk ]  = $wsuf;
                $strings[ $wk ]   = $wc;
            }
        }

        // Protect special content and prepare for API
        $protected = [];
        $texts_for_api = [];
        $shouting      = [];
        foreach ( $strings as $key => $string ) {
            // ALL-CAPS phrases defeat the engine (see is_shouting()). Send it
            // sentence case and shout the result back afterwards.
            $shouting[ $key ] = $this->is_shouting( $string );
            if ( $shouting[ $key ] ) {
                $string = $this->unshout( $string );
            }
            $p = $this->protect_special_content( $string, $target_iso );
            $protected[ $key ] = $p;
            $texts_for_api[ $key ] = $p['text'];
        }

        $results = [];
        $strings_indexed = array_values( $strings );
        $keys_indexed    = array_keys( $strings );

        // Batch translate in chunks
        $chunks = array_chunk( $texts_for_api, self::MAX_BATCH_SIZE, true );
        foreach ( $chunks as $chunk ) {
            $batch_results = $this->translate_batch( array_values( $chunk ), $source_iso, $target_iso );

            if ( $batch_results !== false ) {
                $chunk_keys = array_keys( $chunk );
                foreach ( $batch_results as $i => $translated ) {
                    $original_key    = $chunk_keys[ $i ];
                    $original_string = $strings[ $original_key ] ?? '';

                    // Shout it back BEFORE restoring: at this point the string
                    // still carries the placeholders, so the do-not-translate
                    // words, shortcodes and entities are not in it yet and cannot
                    // be uppercased. Doing this after restore would turn
                    // "TransLeti" into "TRANSLETI" and "[shortcode]" into
                    // "[SHORTCODE]", which breaks the shortcode outright.
                    if ( ! empty( $shouting[ $original_key ] ) ) {
                        $translated = mb_strtoupper( $translated, 'UTF-8' );
                    }

                    // Restore protected content
                    $translated = $this->restore_special_content( $translated, $protected[ $original_key ] );

                    // Safety: if the translation lost any printf-style or template
                    // placeholders that the original had, it can crash callers
                    // like sprintf(). Fall back to the original so we at least
                    // don't break the page.
                    if ( ! $this->placeholders_preserved( $original_string, $translated ) ) {
                        $translated = $original_string;
                    }

                    // DNT integrity: some models (notably Thai) silently mangle
                    // the placeholder ("DNTPH0" → "DNTAV0"), so restore_special_content
                    // cannot put the brand back and the result ends up with a
                    // garbage token instead. Fall through to the brand-isolation
                    // retry which translates segments around the brand instead
                    // of relying on placeholder survival.
                    $dnt_ok = $this->dnt_words_preserved( $protected[ $original_key ], $translated )
                            && $this->glossary_intact( $translated )
                            && self::numbers_preserved( $original_string, $translated );

                    // Hallucination guard: LT (Argos) sometimes returns
                    // Latin-script output for non-Latin targets. When that
                    // happens it's usually a brand-name short-circuit — the
                    // brand isolation retry (split on separators, translate
                    // segments independently) salvages the descriptive parts.
                    if ( ! $dnt_ok
                         || ! $this->translation_uses_target_script( $original_string, $translated, $target_iso )
                         || $this->translation_has_foreign_script( $translated, $target_iso ) ) {
                        $retry = $this->retry_with_brand_isolation( $original_string, $source_iso, $target_iso );
                        if ( $retry === null || $this->translation_has_foreign_script( $retry, $target_iso )
                             || ! self::numbers_preserved( $original_string, $retry ) ) {
                            // Last resort: accept the original verbatim if it
                            // is objectively untranslatable (LT echoed the
                            // input, or the string is brand-only after DNT
                            // stripping). Bad LT outputs (including foreign-script
                            // contamination) fail the signals and are dropped.
                            if ( $this->should_accept_echo( $original_string, $translated, $protected[ $original_key ] )
                                 || self::is_data_like( $original_string ) ) {
                                $rk = isset( $wrap_full[ $original_key ] ) ? $wrap_full[ $original_key ] : $original_string;
                                $results[ $rk ] = $rk;
                            }
                            continue;
                        }
                        $translated = $retry;
                    }

                    $rk = isset( $wrap_full[ $original_key ] ) ? $wrap_full[ $original_key ] : $original_string;
                    $results[ $rk ] = ( $wrap_pre[ $original_key ] ?? '' ) . $translated . ( $wrap_suf[ $original_key ] ?? '' );
                }
            }
        }

        // Regional vocabulary post-processing: LT emits one variant per ISO
        // base (one `pt`, one `en`), so pt_BR and pt_PT come back identical
        // and Google de-duplicates the regional pages. Substitute distinctive
        // regional vocabulary so each variant is genuinely its own market.
        $results = Transleti_Regional_Dictionary::apply_array( $results, $target_lang );

        // Symbols bypass the regional dictionary too — "kr" is "kr" in every market.
        return $results + $currency_tokens;
    }

    /**
     * Is the whole string nothing but a currency symbol or abbreviation?
     *
     * Whole-string only, on purpose. A substring rule for "kr" would corrupt
     * ordinary words across half the languages we support; these tokens are only
     * dangerous when they arrive alone, with no context for the model to lean on.
     *
     * Ambiguous abbreviations are deliberately absent: "lei" is a pronoun in
     * Italian, "R" is a letter, "lv" is a language code. Letting a rare symbol
     * slip through is cheaper than freezing a real word in every language.
     */
    private static function is_currency_token( string $text ): bool {
        $t = trim( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
        if ( $t === '' || mb_strlen( $t ) > 4 ) {
            return false;
        }

        static $tokens = null;
        if ( $tokens === null ) {
            $tokens = [
                '$', '€', '£', '¥', '₹', '₩', '₪', '₫', '₨', '₦', '₱', '₴', '₸', '₺', '₽', '฿', '﷼', 'лв',
                // Latin-script abbreviations the models read as words. "tl" is also
                // the Tagalog language code, and was being turned into "tul" in the
                // Tagalog dictionary.
                'kr', 'zł', 'kč', 'ft', 'rp', 'rm', 'tl', 'chf',
                'r$', 'us$', 's$', 'a$', 'c$', 'nz$', 'hk$', 'nt$',
            ];
        }

        return in_array( mb_strtolower( $t, 'UTF-8' ), $tokens, true );
    }

    /**
     * Is this a multi-word ALL-CAPS phrase?
     *
     * Buttons and headings are routinely written in caps (or the design shouts
     * them and the author typed them that way), and the engine handles them
     * badly: measured against LibreTranslate en→es, "READ MORE", "ADD TO CART"
     * and "LEARN MORE" came back untranslated, and "SEND NOW" came back as
     * "PASA AHORA" — wrong. Sentence case gave "LEER MÁS", "AÑADIR AL CARRITO",
     * "MÁS INFORMACIÓN" and "ENVÍA AHORA".
     *
     * Deliberately limited to phrases with whitespace. Single all-caps words are
     * usually acronyms (SEO, API, PDF, IVA — all measured identical either way),
     * and lowercasing a short one risks turning it into a common word the engine
     * would then happily translate ("IT" → "it" → "él").
     */
    /**
     * Peel decorative wrapping quotation marks off a phrase so the engine
     * sees plain translatable text. Argos short-circuits and echoes the input
     * when it starts with a glyph like ❝/«/“, leaving the whole phrase
     * untranslated. ASCII " ' are intentionally excluded (they appear
     * mid-sentence in ordinary copy and translate fine). Returns
     * [prefix, core, suffix]; caller translates core and reattaches.
     */
    private function strip_wrapping( string $text ): array {
        $wrap = "\u{275d}\u{275e}\u{276e}\u{276f}\u{00ab}\u{00bb}\u{201c}\u{201d}\u{201e}\u{201f}\u{2039}\u{203a}\u{2018}\u{2019}\u{300c}\u{300d}\u{300e}\u{300f}\u{301d}\u{301e}";
        $cls  = '[\\s' . preg_quote( $wrap, '/' ) . ']';
        $prefix = ''; $suffix = ''; $core = $text;
        if ( preg_match( '/^(' . $cls . '+)(.*)$/us', $core, $m ) ) { $prefix = $m[1]; $core = $m[2]; }
        if ( preg_match( '/^(.*?)(' . $cls . '+)$/us', $core, $m ) ) { $core = $m[1]; $suffix = $m[2]; }
        $has_wrap = '/[' . preg_quote( $wrap, '/' ) . ']/u';
        if ( preg_match( $has_wrap, $prefix . $suffix ) && preg_match( '/\\p{L}/u', $core ) ) {
            return [ $prefix, $core, $suffix ];
        }
        return [ '', $text, '' ];
    }

    private function is_shouting( string $text ): bool {
        if ( ! preg_match( '/\s/u', trim( $text ) ) ) {
            return false;
        }
        // At least two cased letters, and not one lowercase letter anywhere.
        return (bool) preg_match( '/\p{Lu}[\s\S]*\p{Lu}/u', $text )
            && ! preg_match( '/\p{Ll}/u', $text );
    }

    /** Sentence case, which measured as well as title case and reads naturally. */
    private function unshout( string $text ): string {
        return mb_strtoupper( mb_substr( $text, 0, 1, 'UTF-8' ), 'UTF-8' )
             . mb_strtolower( mb_substr( $text, 1, null, 'UTF-8' ), 'UTF-8' );
    }

    /**
     * Translate a single string.
     */
    public function translate_single( string $text, string $target_lang, string $source_lang ): ?string {
        $result = $this->translate( [ $text ], $target_lang, $source_lang );
        return $result[ $text ] ?? null;
    }

    /**
     * Translate strings for multiple target languages in parallel via curl_multi.
     * The LibreTranslate proxy has a Redis queue with N workers, so firing
     * several requests at once lets them be serviced concurrently instead of
     * serially — roughly turns N sequential HTTP waits into max(1) HTTP wait.
     *
     * @param array  $strings_by_lang  [ lang_locale => [ strings ] ]
     * @param string $source_lang      Source language locale
     * @return array [ lang_locale => [ original_string => translated_string ] ]
     */
    public function translate_multi_lang( array $strings_by_lang, string $source_lang, ?array &$responded = null ): array {
        if ( empty( $strings_by_lang ) || ! $this->is_available() ) {
            return [];
        }
        if ( ! $this->api_key_ok() ) {
            return [];
        }

        // Currency symbols and abbreviations must never reach the engine. Given a
        // bare "kr" with no context the model invents an answer: measured on this
        // site it returned ログイン (Japanese), 한국어 (Korean), 页:1 (Chinese) and
        // "unit description in lists" (Lithuanian). The damage shows up in the
        // currency switcher, which lists every currency in every language, so a
        // Japanese visitor saw "login" where the Swedish krona should be. Symbols
        // read the same everywhere: hold them back and echo them verbatim.
        $currency_by_lang = [];
        foreach ( $strings_by_lang as $ct_lang => $ct_strings ) {
            foreach ( (array) $ct_strings as $ct_key => $ct_string ) {
                if ( self::is_currency_token( (string) $ct_string ) || self::is_code_only( (string) $ct_string ) ) {
                    $currency_by_lang[ $ct_lang ][ (string) $ct_string ] = (string) $ct_string;
                    unset( $strings_by_lang[ $ct_lang ][ $ct_key ] );
                    // Held back, never sent: report it as answered so the caller
                    // does not count it as an engine failure and retry forever.
                    if ( $responded !== null ) {
                        $responded[ $ct_lang ][ (string) $ct_string ] = true;
                    }
                }
            }
        }

        $languages  = Transleti_Core::get_instance()->get_component( 'languages' );
        $source_iso = $languages ? $languages->get_iso_code( $source_lang ) : substr( $source_lang, 0, 2 );
        $url        = rtrim( $this->settings['libretranslate_url'], '/' ) . '/translate';
        $api_key    = $this->api()->get_api_key();
        $domain     = $this->api()->get_domain();

        // Build one parallel HTTP request per (lang, chunk).
        $http_requests = [];
        $request_meta  = [];

        foreach ( $strings_by_lang as $lang => $strings ) {
            if ( empty( $strings ) ) {
                continue;
            }
            $target_iso = $languages ? $languages->get_iso_code( $lang ) : substr( $lang, 0, 2 );

            // Protect + keep original-string order stable.
            $originals     = array_values( $strings );
            $protected     = [];
            $texts_for_api = [];
            foreach ( $originals as $i => $s ) {
                $p                = $this->protect_special_content( $s, $target_iso );
                $protected[ $i ]  = $p;
                $texts_for_api[]  = $p['text'];
            }

            $chunks = array_chunk( $texts_for_api, self::MAX_BATCH_SIZE );
            $offset = 0;
            foreach ( $chunks as $chunk ) {
                $key                   = count( $http_requests );
                $http_requests[ $key ] = [
                    'url'     => $url,
                    'type'    => 'POST',
                    'headers' => [ 'Content-Type' => 'application/json' ],
                    'data'    => wp_json_encode( [
                        'q'       => $chunk,
                        'source'  => $source_iso,
                        'target'  => $target_iso,
                        'format'  => 'text',
                        'api_key' => $api_key,
                        'domain'  => $domain,
                    ] ),
                ];
                $request_meta[ $key ] = [
                    'lang'       => $lang,
                    'originals'  => $originals,
                    'protected'  => $protected,
                    'offset'     => $offset,
                    'chunk_size' => count( $chunk ),
                ];
                $offset += count( $chunk );
            }
        }

        if ( empty( $http_requests ) ) {
            return [];
        }

        // Fan-out via WP's Requests library — preserves parallelism without
        // calling curl_* directly (Plugin Check rejects raw curl in plugins).
        // Per-request timeout must stay well below PHP's max_execution_time
        // (120s in run_batch()) so a single hanging LT call can't blow the
        // whole batch tick. 30s is enough for a healthy LT response, short
        // enough that even 3 sequential slow calls fit inside one cron tick.
        $responses = self::send_in_waves( $http_requests );

        // Collect + post-process.
        $results = [];
        foreach ( $responses as $key => $response ) {
            if ( ! isset( $request_meta[ $key ] ) ) {
                continue;
            }
            $req = $request_meta[ $key ];

            if ( $response instanceof \WpOrg\Requests\Exception ) {
                continue;
            }
            if ( ! $response->success || empty( $response->body ) ) {
                continue;
            }
            $data = json_decode( $response->body, true );
            if ( ! isset( $data['translatedText'] ) ) {
                continue;
            }

            // This chunk got a usable HTTP response: record every original it
            // covered as "responded". Lets the caller tell a real per-string
            // rejection (LT replied, string dropped by guards) from a transient
            // request failure (timeout / 5xx, where the chunk is absent here) —
            // only the former should ever count toward LT_FAILED.
            if ( $responded !== null ) {
                $r_end = $req['offset'] + $req['chunk_size'];
                for ( $r_j = $req['offset']; $r_j < $r_end; $r_j++ ) {
                    if ( isset( $req['originals'][ $r_j ] ) ) {
                        $responded[ $req['lang'] ][ $req['originals'][ $r_j ] ] = true;
                    }
                }
            }

            $translated_arr = (array) $data['translatedText'];
            foreach ( $translated_arr as $i => $translated ) {
                $idx = $req['offset'] + $i;
                if ( ! isset( $req['originals'][ $idx ] ) ) {
                    continue;
                }
                $original = $req['originals'][ $idx ];
                $t        = $this->restore_special_content( $translated, $req['protected'][ $idx ] );
                if ( ! $this->placeholders_preserved( $original, $t ) ) {
                    $t = $original;
                }
                $lang_iso = $languages ? $languages->get_iso_code( $req['lang'] ) : substr( $req['lang'], 0, 2 );
                $dnt_ok   = $this->dnt_words_preserved( $req['protected'][ $idx ], $t )
                          && $this->glossary_intact( $t )
                          && self::numbers_preserved( $original, $t );
                if ( ! $dnt_ok
                     || ! $this->translation_uses_target_script( $original, $t, $lang_iso )
                     || $this->translation_has_foreign_script( $t, $lang_iso ) ) {
                    // Brand-isolation retry: split on separators and translate
                    // segments individually. Recovers cases like Hebrew/Arabic
                    // SEO titles where a brand token short-circuits the model,
                    // and Thai which silently mangles DNT placeholders.
                    $retry = $this->retry_with_brand_isolation( $original, $source_iso, $lang_iso );
                    if ( $retry === null || $this->translation_has_foreign_script( $retry, $lang_iso )
                         || ! self::numbers_preserved( $original, $retry ) ) {
                        if ( $this->should_accept_echo( $original, $t, $req['protected'][ $idx ] )
                             || self::is_data_like( $original ) ) {
                            $results[ $req['lang'] ][ $original ] = $original;
                        }
                        continue;
                    }
                    $t = $retry;
                }
                $results[ $req['lang'] ][ $original ] = $t;
            }
        }

        // See translate(): apply regional vocabulary per target locale.
        foreach ( $results as $lang => $map ) {
            $results[ $lang ] = Transleti_Regional_Dictionary::apply_array( $map, $lang );
        }

        // Put the withheld symbols back, per language, after the regional pass.
        foreach ( $currency_by_lang as $ct_lang => $ct_map ) {
            $results[ $ct_lang ] = ( $results[ $ct_lang ] ?? [] ) + $ct_map;
        }

        return $results;
    }

    /**
     * Send a batch of strings to LibreTranslate API.
     *
     * @return array|false Array of translated strings or false on failure
     */
    /**
     * Detect the language of a single string via LibreTranslate /detect.
     * Used by the batch translator's foreign-original gate to keep text a
     * theme/plugin rendered natively in the target language from being
     * captured as a source "original".
     *
     * @return array{lang:string,conf:float}|null Null on transport error.
     */
    public function detect( string $text ): ?array {
        if ( ! $this->is_available() || trim( $text ) === '' || $this->api()->get_api_key() === '' ) {
            return null;
        }
        $url = rtrim( $this->settings['libretranslate_url'], '/' ) . '/detect';
        $response = wp_remote_post( $url, [
            'timeout' => 15,
            'headers' => [ 'Content-Type' => 'application/json' ],
            'body'    => wp_json_encode( [
                'q'       => $text,
                'api_key' => $this->api()->get_api_key(),
                'domain'  => $this->api()->get_domain(),
            ] ),
        ] );
        if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) {
            return null;
        }
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( ! is_array( $data ) || empty( $data[0]['language'] ) ) {
            return null;
        }
        return [ 'lang' => (string) $data[0]['language'], 'conf' => (float) ( $data[0]['confidence'] ?? 0 ) ];
    }

    private function translate_batch( array $strings, string $source, string $target ): array|false {
        $url = rtrim( $this->settings['libretranslate_url'], '/' ) . '/translate';

        $body = [
            'q'       => $strings,
            'source'  => $source,
            'target'  => $target,
            'format'  => 'text',
            'api_key' => $this->api()->get_api_key(),
            'domain'  => $this->api()->get_domain(),
        ];

        $response = wp_remote_post( $url, [
            'timeout' => 30,
            'headers' => [ 'Content-Type' => 'application/json' ],
            'body'    => wp_json_encode( $body ),
        ] );

        if ( is_wp_error( $response ) ) {
            return false;
        }

        $status = wp_remote_retrieve_response_code( $response );
        if ( $status !== 200 ) {
            return false;
        }

        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( ! isset( $data['translatedText'] ) ) {
            return false;
        }

        return (array) $data['translatedText'];
    }

    /**
     * Brand-isolation retry. Fires when a translation comes back failing the
     * target-script check — almost always because a proper-noun token (site
     * name, product name) inside the source string caused LT to short-circuit
     * and echo the input. Splitting on the common SEO/title separators lets us
     * translate the descriptive segments in isolation and re-assemble with the
     * brand token preserved in place.
     *
     * Returns the assembled translation, or null if the result still has no
     * target-script characters (i.e. nothing translatable was recovered) so
     * the caller can decide whether to skip the string.
     */
    private function retry_with_brand_isolation( string $original, string $source_iso, string $target_iso ): ?string {
        // Separators common in SEO titles, feed names, breadcrumbs, footers.
        // Capture the delimiter so we can re-insert it verbatim on reassembly.
        $pattern = '/(\s+[-—–»|:·]\s+)/u';
        $parts   = preg_split( $pattern, $original, -1, PREG_SPLIT_DELIM_CAPTURE );
        if ( count( $parts ) < 3 ) {
            // No SEO separator → try splitting on DNT words instead. This
            // catches phrases like "View all posts by TransLeti" where the
            // brand sits inside a sentence: split on " TransLeti ", translate
            // the surrounding fragments, and re-insert the brand verbatim.
            // Without this, the DNT-mangled path returns null and the row
            // ends up stuck in the dictionary forever.
            $dnt_words = $this->get_dnt_words();
            foreach ( $dnt_words as $word ) {
                if ( $word === '' || mb_strlen( $word ) < 3 ) {
                    continue;
                }
                if ( ! self::has_dnt_word( $original, $word ) ) {
                    continue;
                }
                $split = preg_split(
                    '/(' . substr( self::dnt_pattern( $word ), 1, -2 ) . ')/u',
                    $original,
                    -1,
                    PREG_SPLIT_DELIM_CAPTURE
                );
                if ( count( $split ) < 3 ) {
                    continue;
                }
                $parts = $split;
                break;
            }
            if ( count( $parts ) < 3 ) {
                return null;
            }
        }

        // Even indices are segments, odd indices are delimiters.
        $segments_to_translate = [];
        foreach ( $parts as $i => $part ) {
            if ( $i % 2 === 0 && trim( $part ) !== '' ) {
                $segments_to_translate[ $i ] = $part;
            }
        }
        if ( empty( $segments_to_translate ) ) {
            return null;
        }

        // Protect DNT brand words inside each segment. translate_batch() bypasses
        // protect_special_content(), so without this a brand that survived the
        // main path only to trigger this retry (e.g. "WordPress", which the Thai
        // model truncates to "WordPres") gets mangled here too.
        $dnt_words   = $this->get_dnt_words();
        $seg_values  = array_values( $segments_to_translate );
        $seg_dnt_map = [];
        foreach ( $seg_values as $k => $seg ) {
            $map = [];
            foreach ( $dnt_words as $di => $word ) {
                if ( ! self::has_dnt_word( $seg, $word ) ) {
                    continue;
                }
                $ph         = self::dnt_placeholder( $di, $seg, $map );
                $map[ $ph ] = $word;
                $seg        = self::replace_dnt_word( $seg, $word, $ph );
            }
            $seg_values[ $k ]  = $seg;
            $seg_dnt_map[ $k ] = $map;
        }

        $batch_result = $this->translate_batch( $seg_values, $source_iso, $target_iso );
        if ( $batch_result === false ) {
            return null;
        }

        // Restore protected brands, tolerating placeholder corruption.
        foreach ( $batch_result as $k => $tr ) {
            if ( ! empty( $seg_dnt_map[ $k ] ) ) {
                $batch_result[ $k ] = $this->restore_dnt_words( (string) $tr, $seg_dnt_map[ $k ] );
            }
        }

        // Map batch results back to original segment indices.
        $translated_by_idx = [];
        $i = 0;
        foreach ( $segments_to_translate as $orig_idx => $_unused ) {
            $translated_by_idx[ $orig_idx ] = $batch_result[ $i ] ?? '';
            $i++;
        }

        // Reassemble: per-segment, accept the translation if it contains the
        // target script OR is identical to the source (brand-only segment that
        // LT echoed — keep as-is). Otherwise restore the original segment.
        // Preserve leading/trailing whitespace from the source segment: LT
        // strips boundary whitespace ("by " → "by"), so when we split on a
        // DNT word the reassembled output would glue "ByTransLeti" together.
        $assembled = '';
        foreach ( $parts as $idx => $part ) {
            if ( ! isset( $translated_by_idx[ $idx ] ) ) {
                $assembled .= $part; // delimiter or empty
                continue;
            }
            $t = (string) $translated_by_idx[ $idx ];
            $is_target_script = $this->translation_uses_target_script( $part, $t, $target_iso );
            $is_echo          = strcasecmp( trim( $part ), trim( $t ) ) === 0;
            $chosen           = ( $is_target_script || $is_echo ) ? $t : $part;
            if ( preg_match( '/^(\s*)(.*?)(\s*)$/su', $part, $m ) ) {
                $chosen = $m[1] . trim( $chosen ) . $m[3];
            }
            $assembled .= $chosen;
        }

        // Final guard: the reassembled string must contain target script
        // somewhere — otherwise the retry produced nothing useful and the
        // caller should drop the result rather than store a Latin-only echo.
        if ( ! $this->translation_uses_target_script( $original, $assembled, $target_iso ) ) {
            return null;
        }

        return $assembled;
    }

    /**
     * Protect HTML entities, shortcodes, and do-not-translate words.
     *
     * DNT placeholders are applied for ALL targets (including non-Latin).
     * Empirically the Argos models for he/zh/ko/ja/hi/el/ru preserve
     * "DNTPH0"-style tokens unchanged, and isolating the brand this way
     * is the only reliable signal that prevents short-circuit when a
     * proper-noun token (site name) appears alongside translatable text
     * — without it, models like Hebrew echo the whole input in Latin.
     * Thai corrupts the placeholder ("DNTPH0" → "DNTAV0"); that case is
     * caught by placeholders_preserved() and the caller falls back to
     * the brand-isolation retry path.
     *
     * The DNT list is augmented automatically with the site's blogname
     * so the user does not need to register their own brand manually —
     * SEO titles like "BrandName - tagline" then translate cleanly to
     * "BrandName - <translated tagline>" instead of staying in English.
     *
     * @return array{text: string, entities: array, shortcodes: array, dnt: array}
     */
    private function protect_special_content( string $text, string $target_iso = '' ): array {
        $protected = [
            'text'       => $text,
            'entities'   => [],
            'shortcodes' => [],
            'dnt'        => [],
            'glossary'   => [],
            'cdata'      => null,
        ];

        // 0. Unwrap RSS/feed CDATA so LT sees plain text. Without this, models
        //    return garbage like "שם הסרטון: [CDATA]" for "<![CDATA[News]]>",
        //    leaving the row stuck forever in the dictionary. We only handle
        //    the single-wrapper case (one full <![CDATA[...]]> spanning the
        //    whole string) which covers the feed-template path that generates
        //    these entries. Multi-wrapper / nested CDATA is left alone.
        if ( preg_match( '/^\s*<!\[CDATA\[(.*?)\]\]>\s*$/s', $protected['text'], $m ) ) {
            $protected['cdata'] = true;
            $protected['text']  = $m[1];
        }

        // 1. Protect do-not-translate words (user list + auto-detected blogname).
        $dnt_words = $this->get_dnt_words();
        if ( ! empty( $dnt_words ) ) {
            foreach ( $dnt_words as $i => $word ) {
                if ( ! self::has_dnt_word( $protected['text'], $word ) ) {
                    continue;
                }
                $placeholder = self::dnt_placeholder( $i, $protected['text'], $protected['dnt'] );
                $protected['dnt'][ $placeholder ] = $word;
                $protected['text'] = self::replace_dnt_word( $protected['text'], $word, $placeholder );
            }
        }

        // 1b. Force-translate glossary terms. Low-resource Argos models
        //     mistranslate a handful of tech terms badly: Urdu rendered
        //     "cookies" as پکوان ("food dishes"), so the cookie-consent banner
        //     read as if it were about food. We isolate the term behind a
        //     GLPH placeholder (which the model passes through untouched, the
        //     same way it preserves DNTPH) and substitute the correct target
        //     word on restore, guaranteeing the right term every time instead
        //     of trusting the model. Plurals are matched before singulars via
        //     longest-key-first ordering in get_glossary().
        // 1a. UI microcopy: the whole string is a button label we know the engine
        //     gets wrong for this language. Exact match only — see get_ui_glossary().
        if ( $target_iso !== '' ) {
            $ui_terms = $this->get_ui_glossary( $target_iso );
            $label    = mb_strtolower( trim( $protected['text'] ), 'UTF-8' );
            if ( isset( $ui_terms[ $label ] ) ) {
                $protected['glossary']['GLPH0'] = $ui_terms[ $label ];
                $protected['text']              = 'GLPH0';
                return $protected;
            }
        }

        if ( $target_iso !== '' ) {
            $glossary = $this->get_glossary( $target_iso );
            if ( ! empty( $glossary ) ) {
                $gl_index = 0;
                foreach ( $glossary as $source_term => $target_term ) {
                    // Unicode word-boundary match, case-insensitive. The script
                    // these glossaries target is caseless, so casing is moot.
                    $pattern = '/(?<![\p{L}\p{N}])' . preg_quote( $source_term, '/' ) . '(?![\p{L}\p{N}])/iu';
                    if ( preg_match( $pattern, $protected['text'] ) ) {
                        $placeholder = 'GLPH' . $gl_index++;
                        $protected['glossary'][ $placeholder ] = $target_term;
                        $protected['text'] = preg_replace( $pattern, $placeholder, $protected['text'] );
                    }
                }
            }
        }

        // 2. Protect HTML entities: &amp; &#8217; &hellip; etc.
        if ( preg_match_all( '/&(?:#(?:x[0-9a-fA-F]+|[0-9]+)|[a-zA-Z][a-zA-Z0-9]*);/', $protected['text'], $matches ) ) {
            foreach ( $matches[0] as $i => $entity ) {
                $placeholder = 'HTEPH' . $i;
                $protected['entities'][ $placeholder ] = $entity;
            }
            $protected['text'] = str_replace(
                array_values( $protected['entities'] ),
                array_keys( $protected['entities'] ),
                $protected['text']
            );
        }

        // 3. Protect shortcodes, placeholders, URLs and emails.
        // Patterns are applied in order. Longer/more-specific patterns run first so
        // they are not partially consumed by shorter ones (e.g. %%foo%% before %foo%).
        $patterns = [
            // Inline HTML tags: <strong>, </strong>, <a href="...">, <br/>, <span class="x">, etc.
            // Must run before URLs so href attributes are captured with the tag.
            '/<\/?[a-zA-Z][a-zA-Z0-9]*\b(?:\s+[^>]*)?\/?>/',
            // URLs (http/https) — LibreTranslate sometimes splits domains on dots
            '/\bhttps?:\/\/[^\s<>"\'\]]+/i',
            // Email addresses
            '/[\w.+-]+@[\w.-]+\.[a-zA-Z]{2,}/',
            // WordPress shortcodes: [foo] [/foo] [foo attr="x"] [foo /] [foo attr="x" /]
            // Brace placeholders: {cart_total}, {{post_title}}, {site.name}. Themes
            // and page builders use these as runtime tokens; the engine happily
            // "translates" the words inside and turns the underscores into spaces
            // ("{cart_total_currency_symbol}" came back as "{cart total currency
            // symbol}"), which silently breaks the token wherever it is printed.
            '/\{\{[a-zA-Z_][\w.:-]{0,80}\}\}|\{[a-zA-Z_][\w.:-]{0,80}\}/',
            // The `\*?` is Contact Form 7: it marks a required field as
            // `[text* your-name …]`. Without it the tag did not match, so the engine
            // translated the field name and broke the form.
            '/\[\/?[a-zA-Z_][\w-]*\*?(?:\s+[^\[\]]*)?\/?\]/',
            // Double-percent placeholders: %%post_title%%, %%sitename%% (Yoast, SEOPress, AIOSEO)
            '/%%[a-zA-Z_][\w-]*%%/',
            // printf positional with type: %1$s, %2$d, %10$1.2f (must run before %word% and %s)
            '/%\d+\$[-+0-9.\' ]*[bcdeEfFgGhHosuxX]/',
            // printf bare specifier: %s, %d, %f, %05d, %-10s, %.2f
            '/%[-+0-9.\' ]*[bcdeEfFgGhHosuxX]/',
            // Single-percent placeholders: %site_title%, %current_year%, %astra% (Astra, themes)
            '/%[a-zA-Z_][\w-]*%/',
            // Triple-curly: {{{raw_html}}} or {{{ raw_html }}} (Mustache raw output)
            '/\{\{\{\s*[a-zA-Z_][\w.-]*\s*\}\}\}/',
            // Double-curly: {{variable}} or {{ variable }} (Handlebars, Vue, Angular, themes)
            '/\{\{\s*[a-zA-Z_][\w.-]*\s*\}\}/',
        ];

        $scph_index = 0;
        foreach ( $patterns as $pattern ) {
            $protected['text'] = preg_replace_callback(
                $pattern,
                function ( $matches ) use ( &$protected, &$scph_index ) {
                    $placeholder = 'SCPH' . $scph_index++;
                    $protected['shortcodes'][ $placeholder ] = $matches[0];
                    return $placeholder;
                },
                $protected['text']
            );
        }

        // Pad placeholders adjacent to word chars with spaces so LT tokenizes them
        // as separate words. Without this, `%2$sall%3$s` becomes `SCPH1all SCPH2`,
        // LT treats `SCPH1all` as a single token, and "all" is never translated.
        $protected['pad_left']  = [];
        $protected['pad_right'] = [];
        foreach ( array_keys( $protected['shortcodes'] ) as $key ) {
            $pos = strpos( $protected['text'], $key );
            if ( $pos === false ) {
                continue;
            }
            $klen   = strlen( $key );
            $before = $pos > 0 ? $protected['text'][ $pos - 1 ] : '';
            $after  = isset( $protected['text'][ $pos + $klen ] ) ? $protected['text'][ $pos + $klen ] : '';
            $needs_left  = $before !== '' && ! ctype_space( $before );
            $needs_right = $after  !== '' && ! ctype_space( $after );
            if ( $needs_left || $needs_right ) {
                $replacement = ( $needs_left ? ' ' : '' ) . $key . ( $needs_right ? ' ' : '' );
                $protected['text'] = substr_replace( $protected['text'], $replacement, $pos, $klen );
                if ( $needs_left ) {
                    $protected['pad_left'][ $key ] = true;
                }
                if ( $needs_right ) {
                    $protected['pad_right'][ $key ] = true;
                }
            }
        }

        return $protected;
    }

    /**
     * Restore DNT-protected brand words, tolerating placeholder corruption.
     *
     * Exact restore first ("DNTPH3" → "WordPress"). Low-resource models —
     * notably Thai — mangle the middle of the token ("DNTPH3" → "DNTIF3") but
     * keep the "DNT" prefix and the trailing index, so any residual DNT token
     * is mapped back to its word by that index. Without this, a corrupted
     * placeholder leaks verbatim into the stored translation.
     *
     * @param array<string,string> $dnt_map placeholder => original brand word.
     */
    /**
     * Build the token that stands in for a protected word during translation.
     *
     * The token has to come back from the engine untouched. The old "DNTPH0"
     * shape did not: low-resource models rewrite letter runs they do not
     * recognise, so it came back as "DNTAV0", "DNPH0", "FEPH0"… and the word
     * could no longer be restored. Measured against the engine across twelve
     * languages, a short numeric token survives every time (48/48) where the
     * letter one failed outright in Vietnamese, Thai and Urdu (0/4) — models
     * copy digits verbatim because numbers are not translated. Longer digit runs
     * are worse, not better: the model starts reformatting them.
     *
     * The index is chosen so the token cannot already occur in the text being
     * translated ("Model 909" would otherwise be restored as a brand name).
     *
     * @param int    $seed  Preferred index; moves up on collision.
     * @param string $text  Text the token will be placed into.
     * @param array  $taken Tokens already used for this text.
     */
    public static function dnt_placeholder( int $seed, string $text, array $taken = [] ): string {
        for ( $i = $seed; $i < $seed + 500; $i++ ) {
            $token = '9' . $i . '9';
            if ( strpos( $text, $token ) === false && ! isset( $taken[ $token ] ) ) {
                return $token;
            }
        }
        return '9' . $seed . '9';
    }

    /**
     * Pattern that finds a do-not-translate word only as a WHOLE token.
     *
     * WHY. The list is matched with str_replace(), i.e. as a substring. On a
     * live site the list had picked up the bare numbers of a counter ("360",
     * "399", "470"…), so "ES33998360J" was sent to the engine as
     * "ES39192928291879J": three placeholders glued into one long digit run.
     * The engine reformats long digit runs, the placeholders no longer matched
     * on the way back, and the VAT number, licence numbers and postal codes
     * came back wrong in every language (5,216 dictionary rows on that site).
     * A brand is never part of a bigger word or number, so requiring a token
     * edge costs nothing and closes the hole.
     *
     * The edge is only required where the word itself starts/ends with a
     * letter of a spaced script or a digit: Chinese and Japanese are written
     * without spaces, so "日本語" must still match inside a sentence.
     */
    public static function dnt_pattern( string $word ): string {
        $edge  = '/[\p{Latin}\p{Cyrillic}\p{Greek}\p{Arabic}\p{Hebrew}\p{N}]/u';
        $first = mb_substr( $word, 0, 1, 'UTF-8' );
        $last  = mb_substr( $word, -1, 1, 'UTF-8' );
        $left  = preg_match( $edge, $first ) ? '(?<![\p{L}\p{N}])' : '';
        $right = preg_match( $edge, $last ) ? '(?![\p{L}\p{N}])' : '';
        return '/' . $left . preg_quote( $word, '/' ) . $right . '/u';
    }

    /** Does $word occur in $text as a whole token? See dnt_pattern(). */
    public static function has_dnt_word( string $text, string $word ): bool {
        if ( $word === '' || strpos( $text, $word ) === false ) {
            return false;
        }
        return 1 === preg_match( self::dnt_pattern( $word ), $text );
    }

    /** Replace the whole-token occurrences of $word with $placeholder. */
    public static function replace_dnt_word( string $text, string $word, string $placeholder ): string {
        $out = preg_replace_callback(
            self::dnt_pattern( $word ),
            static function () use ( $placeholder ) {
                return $placeholder;
            },
            $text
        );
        return is_string( $out ) ? $out : $text;
    }

    /**
     * Codes and figures a translation must carry over byte for byte: tokens of
     * digits, capitals and / . - with at least three digits (VAT and licence
     * numbers, postal codes, phone numbers, years).
     *
     * @return string[]
     */
    public static function number_tokens( string $text ): array {
        if ( ! preg_match_all( '/(?<![\p{L}\p{N}])[\p{Lu}\p{N}](?:[\p{Lu}\p{N}\/.\-]*[\p{Lu}\p{N}])?(?![\p{L}\p{N}])/u', $text, $m ) ) {
            return [];
        }
        $out = [];
        foreach ( $m[0] as $token ) {
            if ( preg_match_all( '/\p{N}/u', $token ) >= 3 ) {
                $out[ $token ] = true;
            }
        }
        // array_keys() would turn "27780" into the integer 27780.
        return array_map( "strval", array_keys( $out ) );
    }

    /**
     * Did the translation keep every code of the original intact?
     *
     * Last line of defence: a wrong licence or VAT number is worse than an
     * untranslated sentence, so a translation that changed one is rejected.
     */
    public static function numbers_preserved( string $original, string $translated ): bool {
        foreach ( self::number_tokens( $original ) as $token ) {
            if ( strpos( $translated, $token ) === false ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Is the string nothing but codes (a licence, a VAT number)?
     *
     * Such a string has nothing to translate, and sending it costs more than
     * it gives: the Chinese model returned "058091-AFF-02535 (英语) ·
     * IT058091B46ED7XZ7Y号机车" for a pair of licence codes. Allowed besides the
     * codes: separators and ALL-CAPS place words ("· MALAGA").
     */
    public static function is_code_only( string $text ): bool {
        $tokens = self::number_tokens( $text );
        if ( empty( $tokens ) ) {
            return false;
        }
        $residue = str_replace( $tokens, ' ', $text );
        $residue = preg_replace( '/[\p{P}\p{S}\s]+/u', ' ', $residue );
        foreach ( preg_split( '/\s+/u', trim( (string) $residue ), -1, PREG_SPLIT_NO_EMPTY ) as $word ) {
            if ( mb_strtoupper( $word, 'UTF-8' ) !== $word ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Is the string a data line (an address) rather than prose?
     *
     * Used when every attempt changed one of its codes: storing the original
     * verbatim (right postal code, country left in the source language) beats
     * both a wrong postal code and a string retried forever.
     */
    public static function is_data_like( string $text ): bool {
        if ( empty( self::number_tokens( $text ) ) ) {
            return false;
        }
        if ( self::is_code_only( $text ) ) {
            return true;
        }
        return substr_count( $text, ',' ) >= 2 && ! preg_match( '/[.!?](\s|$)/u', $text );
    }

    private function restore_dnt_words( string $text, array $dnt_map ): string {
        if ( empty( $dnt_map ) ) {
            return $text;
        }
        $text = str_replace( array_keys( $dnt_map ), array_values( $dnt_map ), $text );
        if ( strpos( $text, 'DNT' ) === false ) {
            return $text;
        }
        $by_index = [];
        foreach ( $dnt_map as $ph => $word ) {
            if ( preg_match( '/(\d+)$/', $ph, $m ) ) {
                $by_index[ (int) $m[1] ] = $word;
            }
        }
        if ( empty( $by_index ) ) {
            return $text;
        }
        return (string) preg_replace_callback(
            '/DNT[A-Z]*(\d+)/',
            static function ( $m ) use ( $by_index ) {
                return $by_index[ (int) $m[1] ] ?? $m[0];
            },
            $text
        );
    }

    /**
     * Restore protected content after translation.
     */
    private function restore_special_content( string $translated, array $protected_data ): string {
        // Restore in reverse order: shortcodes first (may contain entities), then entities, then DNT
        if ( ! empty( $protected_data['shortcodes'] ) ) {
            foreach ( $protected_data['shortcodes'] as $key => $original ) {
                $pad_left  = ! empty( $protected_data['pad_left'][ $key ] );
                $pad_right = ! empty( $protected_data['pad_right'][ $key ] );
                if ( $pad_left || $pad_right ) {
                    // Strip the spaces we injected during protection (at most one on each side).
                    $pattern = '/'
                             . ( $pad_left  ? '\s?' : '' )
                             . preg_quote( $key, '/' )
                             . ( $pad_right ? '\s?' : '' )
                             . '/';
                    $translated = preg_replace_callback(
                        $pattern,
                        static function () use ( $original ) {
                            return $original;
                        },
                        $translated,
                        1
                    );
                } else {
                    $translated = str_replace( $key, $original, $translated );
                }
            }
        }

        if ( ! empty( $protected_data['entities'] ) ) {
            $translated = str_replace(
                array_keys( $protected_data['entities'] ),
                array_values( $protected_data['entities'] ),
                $translated
            );
        }

        if ( ! empty( $protected_data['dnt'] ) ) {
            $translated = $this->restore_dnt_words( $translated, $protected_data['dnt'] );
        }

        // Swap forced-glossary placeholders for the correct target-language term.
        if ( ! empty( $protected_data['glossary'] ) ) {
            $translated = str_replace(
                array_keys( $protected_data['glossary'] ),
                array_values( $protected_data['glossary'] ),
                $translated
            );
        }

        // Re-wrap CDATA if it was stripped during protection (feed entries).
        if ( ! empty( $protected_data['cdata'] ) ) {
            $translated = '<![CDATA[' . $translated . ']]>';
        }

        return $translated;
    }

    /**
     * Ensure every placeholder present in the original still appears in the
     * translation. Any mismatch means LibreTranslate corrupted it and the
     * result must not be trusted (sprintf, str_replace, icl_t() would all
     * misbehave — sometimes fatally).
     *
     * Shortcodes are checked too: LT sometimes merges adjacent bracketed
     * tokens like "[cookie_settings][cookie_button]" into a single one,
     * which silently strips the second button from the rendered banner.
     */
    /**
     * Decide whether to accept the original string as its own "translation"
     * after all automatic strategies have failed. Two acceptance signals:
     *
     *  1. LT echoed the input verbatim (modulo case/whitespace) — the model
     *     declared the string untranslatable.
     *  2. Stripping all DNT-protected words from the original leaves nothing
     *     but symbols/digits/whitespace — the string is brand-only (perhaps
     *     wrapped in "© 2026 …" or "… » Feed") and has no translatable
     *     content. LT's exact output may differ ("© 2026 X" → "2026 X")
     *     but the correct rendering for the dictionary is still the original.
     *
     * Returning true lets the caller store the original verbatim with
     * status=MACHINE_TRANSLATED so the cron stops retrying and the stuck-
     * strings notice clears for objectively untranslatable input. Real bad
     * translations (gibberish, wrong language) fail both signals and are
     * still dropped.
     */
    private function should_accept_echo( string $original, string $translated, array $protected_data ): bool {
        if ( strcasecmp( trim( $original ), trim( $translated ) ) === 0 ) {
            return true;
        }
        $residue = $original;
        foreach ( $protected_data['dnt'] ?? [] as $word ) {
            if ( is_string( $word ) && $word !== '' ) {
                $residue = str_replace( $word, '', $residue );
            }
        }
        // Strip RSS/feed CDATA wrappers and any HTML/XML tags before the
        // letter check. Without this, brand-only feed entries like
        // "<![CDATA[TransLeti]]>" leave "CDATA" letters in the residue and
        // get rejected, leaving them stuck forever in the notice (and
        // unreachable via the visual editor since they only exist in feeds).
        $residue = preg_replace( '/<!\[CDATA\[(.*?)\]\]>/s', '$1', $residue );
        $residue = preg_replace( '/<!\[CDATA\[/', '', $residue );
        $residue = preg_replace( '/<[^>]*>/s', '', $residue );
        return ! preg_match( '/\p{L}/u', $residue );
    }

    /**
     * Verify that every DNT word from the protected set ended up in the
     * restored translation. Some models (Thai is the known offender) mangle
     * the placeholder token mid-translation ("DNTPH0" → "DNTAV0"), which
     * leaves restore_special_content() unable to swap the brand back in and
     * the output ends up with a garbage placeholder where the brand should
     * be. Returning false here triggers the brand-isolation retry path.
     */
    private function dnt_words_preserved( array $protected_data, string $translated ): bool {
        $dnt = $protected_data['dnt'] ?? [];
        if ( empty( $dnt ) ) {
            return true;
        }
        foreach ( $dnt as $key => $word ) {
            if ( $word === '' ) {
                continue;
            }
            if ( strpos( $translated, $word ) === false ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Forced-translation glossary, keyed by target ISO base.
     *
     * Some Argos models mistranslate common web/tech terms so badly the
     * meaning flips — Urdu turned "cookies" into پکوان ("food dishes"),
     * making the cookie-consent banner read as if it were about food. For
     * these we override the model with the correct term. Keep the list small
     * and language-specific: only add a term once a real mistranslation is
     * confirmed for that language. Site owners can extend via the
     * `transleti_translation_glossary` filter.
     *
     * Returned longest source-term first so plurals ("cookies") are matched
     * and replaced before singulars ("cookie").
     */
    /**
     * Forced translations for UI microcopy — applied ONLY when the whole string
     * is the label, never to an occurrence inside a sentence.
     *
     * Button text is where the engine is weakest and where a miss is most
     * visible: a contact page whose button still reads "Submit" looks
     * untranslated however good the rest of the page is.
     *
     * Every entry was MEASURED against the live engine, never guessed. The first
     * six came back echoed (untranslated) for that language; the two German ones
     * came back translated but wrong — "Send" → "Bitte" ("please") and "Submit"
     * → "Einreichung", a noun where a button needs an imperative. Terms the
     * engine already handles are deliberately absent: an entry blocks the model
     * for that word, so adding one where it is not needed can only do harm.
     * Danish and Norwegian "Send" echo because "Send" IS correct in both, so
     * they are not listed.
     *
     * Whole-string only, and this is the important part. Forcing these inside
     * prose wrecks the grammar around them — measured: "Send us an email" became
     * "Senden uns eine E-Mail" (missing "Sie") and "Please submit the contact
     * form" became "Por favor Enviar el formulario de contacto". The model can
     * inflect a verb it translates itself; it cannot inflect a placeholder.
     */
    private function get_ui_glossary( string $target_iso ): array {
        $map = [
            'es' => [ 'submit' => 'Enviar' ],
            'pl' => [ 'subscribe' => 'Subskrybuj' ],
            'ar' => [
                'submit'    => 'إرسال',
                'subscribe' => 'اشترك',
            ],
            'tr' => [ 'sign up' => 'Kaydol' ],
            'hi' => [ 'read more' => 'और पढ़ें' ],
            'de' => [
                'submit' => 'Absenden',
                'send'   => 'Senden',
            ],
        ];

        /**
         * Filter: extend or override the whole-string UI glossary.
         *
         * @param array  $terms      [ lowercase source label => target label ].
         * @param string $target_iso Target ISO base (e.g. 'es').
         */
        return (array) apply_filters( 'transleti_ui_glossary', $map[ $target_iso ] ?? [], $target_iso );
    }

    private function get_glossary( string $target_iso ): array {
        static $cache = [];
        if ( isset( $cache[ $target_iso ] ) ) {
            return $cache[ $target_iso ];
        }

        $map = [
            'ur' => [
                'cookies' => 'کوکیز',
                'cookie'  => 'کوکی',
            ],
        ];

        $glossary = $map[ $target_iso ] ?? [];

        /**
         * Filter: extend or override the forced-translation glossary.
         *
         * @param array  $glossary   [ source_term => target_term ] map.
         * @param string $target_iso Target ISO base (e.g. 'ur').
         */
        $glossary = (array) apply_filters( 'transleti_translation_glossary', $glossary, $target_iso );

        uksort(
            $glossary,
            static function ( $a, $b ) {
                return mb_strlen( (string) $b ) - mb_strlen( (string) $a );
            }
        );

        $cache[ $target_iso ] = $glossary;
        return $glossary;
    }

    /**
     * Detect a mangled glossary placeholder. If LT corrupted a GLPH token
     * (as Thai does with DNTPH) restore_special_content() can't swap the
     * forced term back in, leaving a literal "GLPH3" in the output. Treat
     * that as a failed translation so the caller falls back rather than
     * rendering garbage.
     */
    private function glossary_intact( string $translated ): bool {
        return ! preg_match( '/GLPH\d+/', $translated );
    }

    private function placeholders_preserved( string $original, string $translated ): bool {
        $patterns = [
            '/%\d+\$[-+0-9.\' ]*[bcdeEfFgGhHosuxX]/',  // %1$s, %2$d
            '/%[-+0-9.\' ]*[bcdeEfFgGhHosuxX]/',       // %s, %d, %05d
            '/%%[a-zA-Z_][\w-]*%%/',                     // %%placeholder%%
            '/%[a-zA-Z_][\w-]*%/',                        // %placeholder%
            '/\{\{\{\s*[a-zA-Z_][\w.-]*\s*\}\}\}/',     // {{{var}}}
            '/\{\{\s*[a-zA-Z_][\w.-]*\s*\}\}/',          // {{var}}
            '/\[\/?[a-zA-Z_][\w-]*\*?(?:\s+[^\[\]]*)?\/?\]/', // [shortcode] [/foo] [foo attr="x"] [text* cf7]
            '/\{\{[a-zA-Z_][\w.:-]{0,80}\}\}|\{[a-zA-Z_][\w.:-]{0,80}\}/', // {token} {{token}}
        ];

        // Strip RSS/feed CDATA wrappers before counting. <![CDATA[News]]>
        // contains "[News]" which matches the shortcode pattern, but the
        // Arabic/Hebrew translation <![CDATA[الأخبار]]> has no Latin shortcode
        // → counts differ → translation gets rejected and original restored,
        // leaving the row stuck forever. The wrapper itself is preserved
        // structurally by restore_special_content(), so it's safe to remove
        // here.
        $strip_cdata = static function ( string $s ): string {
            $s = preg_replace( '/<!\[CDATA\[(.*?)\]\]>/s', '$1', $s );
            return preg_replace( '/<!\[CDATA\[/', '', $s );
        };
        $original_for_check  = $strip_cdata( $original );
        $translated_for_check = $strip_cdata( $translated );

        foreach ( $patterns as $pattern ) {
            $orig_count  = preg_match_all( $pattern, $original_for_check, $m_o );
            $trans_count = preg_match_all( $pattern, $translated_for_check, $m_t );
            if ( $orig_count !== $trans_count ) {
                return false;
            }
            if ( $orig_count > 0 ) {
                sort( $m_o[0] );
                sort( $m_t[0] );
                if ( $m_o[0] !== $m_t[0] ) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Whether this target ISO writes in a non-Latin script. Used both by
     * the post-translation validator and by protect_special_content() to
     * decide whether DNT placeholders are safe to use.
     */
    private function is_non_latin_target( string $target_iso ): bool {
        return isset( self::script_ranges()[ $target_iso ] );
    }

    /**
     * Map of ISO → regex matching one character in that script. Single
     * source of truth shared by translation_uses_target_script() and
     * is_non_latin_target().
     *
     * @return array<string,string>
     */
    private static function script_ranges(): array {
        static $ranges = [
            'ar' => '/[\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}]/u',
            'fa' => '/[\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}]/u',
            'ur' => '/[\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}]/u',
            'he' => '/[\x{0590}-\x{05FF}\x{FB1D}-\x{FB4F}]/u',
            'zh' => '/[\x{4E00}-\x{9FFF}\x{3400}-\x{4DBF}]/u',
            'ja' => '/[\x{3040}-\x{309F}\x{30A0}-\x{30FF}\x{4E00}-\x{9FFF}]/u',
            'ko' => '/[\x{AC00}-\x{D7AF}\x{1100}-\x{11FF}\x{3130}-\x{318F}]/u',
            'th' => '/[\x{0E00}-\x{0E7F}]/u',
            'hi' => '/[\x{0900}-\x{097F}]/u',
            'el' => '/[\x{0370}-\x{03FF}\x{1F00}-\x{1FFF}]/u',
            'ru' => '/[\x{0400}-\x{04FF}]/u',
            'uk' => '/[\x{0400}-\x{04FF}]/u',
            'bg' => '/[\x{0400}-\x{04FF}]/u',
            'sr' => '/[\x{0400}-\x{04FF}]/u',
            'be' => '/[\x{0400}-\x{04FF}]/u',
            'mk' => '/[\x{0400}-\x{04FF}]/u',
            'ka' => '/[\x{10A0}-\x{10FF}\x{2D00}-\x{2D2F}]/u',
            'hy' => '/[\x{0530}-\x{058F}]/u',
            'am' => '/[\x{1200}-\x{137F}]/u',
        ];
        return $ranges;
    }

    private function translation_uses_target_script( string $original, string $translated, string $target_iso ): bool {
        $script_ranges = self::script_ranges();

        if ( ! isset( $script_ranges[ $target_iso ] ) ) {
            return true;
        }

        // Need ≥3 lowercase Latin letters in source — that filters out
        // acronyms / initialisms / brand codes ("API", "SEO", "JSON", "RSD",
        // "TRANSLETI") and pure-numeric / pure-symbol strings, which all
        // legitimately come back identical in non-Latin scripts. Real
        // translatable phrases always contain lowercase letters.
        if ( preg_match_all( '/[a-z]/', $original ) < 3 ) {
            return true;
        }

        return (bool) preg_match( $script_ranges[ $target_iso ], $translated );
    }

    /**
     * Whether a translation contains characters from a hard script that is
     * FOREIGN to the target — e.g. a Thai translation with Japanese kanji (翻訳)
     * mixed in, or a Romanian word whose diacritics were mangled into Cyrillic.
     * Latin is always allowed (brand names, URLs, product codes). Languages that
     * share a script (ru/uk/bg → Cyrillic) treat that script as native.
     *
     * Complements translation_uses_target_script(), which only checks that AT
     * LEAST one target-script character is present and so cannot see foreign
     * script bleeding into an otherwise on-target string.
     */
    private function translation_has_foreign_script( string $translated, string $target_iso ): bool {
        return self::contains_foreign_script( $translated, $target_iso );
    }

    /**
     * Whether a translation is written in the target's own script when the
     * target uses a hard (non-Latin) script. Returns true for Latin-script
     * targets (no requirement) and for non-Latin targets whose translation
     * actually contains at least one character of that script. Returns false
     * only when a non-Latin target came back with NO character of its script
     * — i.e. a wrong-language or Latin-only result (e.g. premium returning
     * Vietnamese "Tài khoản của tôi" for a Thai page). Callers should treat a
     * non-echo false as a rejection and fall back / retry.
     */
    public static function target_uses_own_script( string $translated, string $target_iso ): bool {
        $ranges = self::script_ranges();
        if ( ! isset( $ranges[ $target_iso ] ) ) {
            return true; // Latin-script target — nothing to require.
        }
        return (bool) preg_match( $ranges[ $target_iso ], $translated );
    }

    /**
     * Public static form of the foreign-script check so other components (the
     * premium worker, tests) can validate a translation without an instance.
     *
     * Works on script FAMILIES (not per-language regexes) because some scripts
     * are shared: Han ideographs are native to zh, ja and ko; Cyrillic to
     * ru/uk/bg/... A translation is "foreign" when it contains a character from
     * any hard-script family the target does NOT use. Latin is always allowed
     * (brand names, URLs, product codes). Latin-script targets (fr/tr/ro/vi/...)
     * allow no hard script, so any of these ranges present flags contamination.
     */
    public static function contains_foreign_script( string $translated, string $target_iso ): bool {
        static $families = [
            'han'        => '/[\x{4E00}-\x{9FFF}\x{3400}-\x{4DBF}]/u',
            'kana'       => '/[\x{3040}-\x{30FF}]/u',
            'hangul'     => '/[\x{AC00}-\x{D7AF}\x{1100}-\x{11FF}\x{3130}-\x{318F}]/u',
            'cyrillic'   => '/[\x{0400}-\x{04FF}]/u',
            'arabic'     => '/[\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}]/u',
            'hebrew'     => '/[\x{0590}-\x{05FF}\x{FB1D}-\x{FB4F}]/u',
            'thai'       => '/[\x{0E00}-\x{0E7F}]/u',
            'devanagari' => '/[\x{0900}-\x{097F}]/u',
            'greek'      => '/[\x{0370}-\x{03FF}\x{1F00}-\x{1FFF}]/u',
            'georgian'   => '/[\x{10A0}-\x{10FF}\x{2D00}-\x{2D2F}]/u',
            'armenian'   => '/[\x{0530}-\x{058F}]/u',
            'ethiopic'   => '/[\x{1200}-\x{137F}]/u',
        ];
        static $allowed = [
            'zh' => [ 'han' ],           'ja' => [ 'han', 'kana' ], 'ko' => [ 'hangul', 'han' ],
            'ru' => [ 'cyrillic' ],      'uk' => [ 'cyrillic' ],    'bg' => [ 'cyrillic' ],
            'sr' => [ 'cyrillic' ],      'be' => [ 'cyrillic' ],    'mk' => [ 'cyrillic' ],
            'ar' => [ 'arabic' ],        'fa' => [ 'arabic' ],      'ur' => [ 'arabic' ],
            'he' => [ 'hebrew' ],        'th' => [ 'thai' ],        'hi' => [ 'devanagari' ],
            'el' => [ 'greek' ],         'ka' => [ 'georgian' ],    'hy' => [ 'armenian' ],
            'am' => [ 'ethiopic' ],
        ];
        $allow = $allowed[ $target_iso ] ?? [];
        foreach ( $families as $name => $rx ) {
            if ( in_array( $name, $allow, true ) ) {
                continue;
            }
            if ( preg_match( $rx, $translated ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Get the do-not-translate word list.
     */
    private function get_dnt_words(): array {
        static $words = null;
        if ( $words === null ) {
            $raw     = $this->settings['do_not_translate'] ?? '';
            $words   = array_filter( array_map( 'trim', explode( "\n", $raw ) ) );

            // Built-in brand names that must never be translated. "WordPress" is
            // a trademark; some low-resource models mangle it (the Thai model
            // drops the final "s": "WordPress" → "WordPres"), so protecting it as
            // a DNT token keeps it verbatim across every language.
            $words[] = 'WordPress';
            $words[] = 'WooCommerce';

            // Lo que la propia web marco con `translate="no"`. Excluir el nodo
            // basta para la pagina, pero NO para la meta description, que se arma
            // sin etiquetas: ahi el texto protegido viaja dentro de una frase que
            // si hay que traducir, y sin esto el motor se lo lleva por delante.
            // Un numero de licencia mal en lo que lee Google es exactamente el
            // sitio donde no puede estar mal.
            if ( class_exists( 'Transleti_Batch_Translator' ) ) {
                $words = array_merge( $words, Transleti_Batch_Translator::protected_texts() );
            }

            // Auto-protect the site's brand name extracted from blogname. Many
            // sites set blogname to a full SEO phrase ("Brand - Tagline" or
            // "Brand | Subtitle") — using the entire phrase as a DNT word would
            // match SEO titles whole and replace them with a single placeholder,
            // bypassing translation entirely. Take only the first segment (the
            // brand portion) and skip if it is too short to disambiguate or too
            // long to plausibly be a brand. SEO strings ("Brand - description",
            // "© 2026 Brand", "Brand » Feed") then short-circuit LT on Hebrew/
            // Arabic; isolating the brand here is what keeps those titles
            // translating cleanly across all target languages.
            $blogname = trim( (string) get_bloginfo( 'name' ) );
            if ( $blogname !== '' ) {
                $brand_parts = preg_split( '/\s+[-—–»|:·]\s+/u', $blogname, 2 );
                $brand       = trim( $brand_parts[0] ?? '' );
                if ( $brand !== '' && mb_strlen( $brand ) >= 3 && mb_strlen( $brand ) <= 40 ) {
                    $words[] = $brand;
                }
            }

            $words = array_values( array_unique( $words ) );
            // Sort by length descending (longer phrases first)
            usort( $words, fn( $a, $b ) => strlen( $b ) - strlen( $a ) );
        }
        return $words;
    }

    /**
     * Send the engine requests in waves of MAX_PARALLEL, retrying the ones the
     * gateway rejected as busy (503) up to twice, after 1 s and 2 s.
     *
     * Keys are preserved. A request that never got an answer (time budget used
     * up, or still busy after the retries) is simply absent from the result: the
     * caller already treats that as a transient failure and retries the strings
     * on a later run, without counting them as rejected.
     *
     * @param array         $requests Requests::request_multiple() input.
     * @param callable|null $sender   Sends one wave; tests pass a fake.
     * @return array Responses keyed like $requests.
     */
    public static function send_in_waves( array $requests, $sender = null ) {
        if ( null === $sender ) {
            $sender = function ( array $wave ) {
                return \WpOrg\Requests\Requests::request_multiple( $wave, [ 'timeout' => 30 ] );
            };
        }
        $max       = max( 1, (int) apply_filters( 'transleti_max_parallel_requests', self::MAX_PARALLEL ) );
        $start     = microtime( true );
        $responses = [];
        $pending   = $requests;

        for ( $attempt = 0; $attempt < 3 && $pending; $attempt++ ) {
            if ( $attempt > 0 ) {
                sleep( $attempt );
            }
            $busy = [];
            foreach ( array_chunk( $pending, $max, true ) as $wave ) {
                if ( ( microtime( true ) - $start ) > self::WAVE_TIME_BUDGET ) {
                    break 2;
                }
                foreach ( call_user_func( $sender, $wave ) as $key => $response ) {
                    if ( ! ( $response instanceof \WpOrg\Requests\Exception )
                        && isset( $response->status_code ) && 503 === (int) $response->status_code ) {
                        $busy[ $key ] = $wave[ $key ];
                        continue;
                    }
                    $responses[ $key ] = $response;
                }
            }
            $pending = $busy;
        }

        return $responses;
    }
}
