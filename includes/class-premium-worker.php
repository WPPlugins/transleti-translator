<?php
/**
 * Premium home-translation worker (plugin side).
 *
 * Runs on the normal cron tick. Two jobs:
 *   1. Submit pending home strings to the gateway as a premium batch.
 *   2. Poll in-flight batches and, once ended, write the high-quality
 *      translations into the dictionary/gettext tables (status = PREMIUM),
 *      where the render layer already reads them.
 *
 * Queue row status: 0 pending, 1 submitted, 2 done, 3 failed.
 *
 * @package Transleti
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// This file makes intentional direct database queries (custom tables and
// performance-sensitive lookups) for which no caching-friendly WordPress API
// fits the plugin's needs. Plugin Check's DirectDatabaseQuery notices are
// acknowledged for the whole file; SQL is still built with $wpdb->prepare().
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching

class Transleti_Premium_Worker {

    const ST_PENDING   = 0;
    const ST_SUBMITTED = 1;
    const ST_DONE      = 2;
    const ST_FAILED    = 3;

    const MAX_ATTEMPTS      = 3;
    const MAX_SUBMIT_PER_RUN = 1000;

    /** Safety cap on how many home strings we premium-translate (per capture). */
    const MAX_HOME_STRINGS = 400;

    /** Strings packed into a single premium request (amortizes the system prompt). */
    const CHUNK_SIZE = 25;

    private array $settings;
    private string $table;

    public function __construct( array $settings ) {
        global $wpdb;
        $this->settings = $settings;
        $this->table    = $wpdb->prefix . 'transleti_premium_queue';
    }

    private function client(): Transleti_Premium_Client {
        return new Transleti_Premium_Client();
    }

    private function query(): Transleti_Query {
        return Transleti_Core::get_instance()->get_component( 'query' );
    }

    /** Premium runs only when not paused and the site has a Transleti subscription key. */
    public function is_active(): bool {
        if ( get_option( 'transleti_premium_paused' ) ) {
            return false; // Kill-switch: stops capture, submit and result-writing.
        }
        return $this->client()->is_available();
    }

    /**
     * Detect "chatter": the model commenting/refusing/acknowledging instead of
     * just translating (e.g. "I notice you've sent text in Arabic, but my
     * instructions are to translate from English..."). Such output must never be
     * written as a translation. High-precision markers only — a false positive
     * merely falls back to LibreTranslate, a false negative leaks English onto
     * the page, so we err toward catching the known failure shapes.
     */
    public static function is_chatter( string $text ): bool {
        $t = trim( $text );
        if ( $t === '' ) {
            return true;
        }
        $low = strtolower( $t );

        // Conversational / refusal openers (must start the output).
        $openers = [
            'i notice', "i'm sorry", 'i am sorry', 'i apologize', 'i apologise',
            'i cannot', "i can't", 'i can not', 'as an ai', "i'm unable", 'i am unable',
            "i'm ready to translate", 'i am ready to translate', "i'll translate",
            'i will translate', "i'd be happy", 'i would be happy',
            "i'm ready to help", 'i am ready to help', "i'd be glad", 'i would be glad',
            'happy to help', "i'm happy to", "i'm here to", 'i am here to',
        ];
        foreach ( $openers as $o ) {
            if ( strpos( $low, $o ) === 0 ) {
                return true;
            }
        }

        // Meta-commentary phrases about the task/language (anywhere in the text).
        $phrases = [
            'my instructions', 'i can only translate', 'instructed to translate',
            "you've sent", 'you have sent', "you've provided", 'you have provided',
            'not english', 'appears to be in', 'is written in', 'no text to translate',
            'cannot translate', 'unable to translate', 'ready to translate website',
            'translate from english', 'the text you sent', 'the text you provided',
            'without providing', "you've just written", 'you have just written',
            "you've written", 'you have written', 'could you provide', 'could you please',
            'please provide', 'what would you like', "i don't see", 'there is no text',
            'no text provided', 'however, i notice', 'however i notice',
        ];
        foreach ( $phrases as $p ) {
            if ( strpos( $low, $p ) !== false ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Detect "volatile" strings that change constantly (dates, versions, counters,
     * relative times). These are not worth premium quality and would re-trigger the
     * batch on every change, so they stay on LibreTranslate. Conservative: only
     * clearly-volatile shapes; real content like "49 languages" is NOT volatile.
     */
    public static function is_volatile( string $s ): bool {
        $s = trim( $s );
        if ( $s === '' ) {
            return true;
        }
        // Pure number / numeric + symbols only (prices, counts, "1.234", "—", "★").
        if ( preg_match( '/^[\p{N}\s.,:;%·•★☆+\-–—\/\\\\()\[\]€$£¥#@°]+$/u', $s ) ) {
            return true;
        }
        // Version strings: v1.9.28 / 1.9.28
        if ( preg_match( '/^v?\d+\.\d+(?:\.\d+)*\b/u', $s ) ) {
            return true;
        }
        if ( preg_match( '/\d/u', $s ) ) {
            // Numeric dates: 2026-06-22, 22/06/2026, 22.06.26
            if ( preg_match( '#\b\d{1,4}[/.\-]\d{1,2}[/.\-]\d{1,4}\b#u', $s ) ) {
                return true;
            }
            // Month name + a digit nearby (June 22, 2026 / 22 de junio de 2026).
            if ( preg_match( '/\b(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec|ene|abr|ago|dic|enero|febrero|marzo|abril|mayo|junio|julio|agosto|septiembre|octubre|noviembre|diciembre|gennaio|febbraio|aprile|maggio|giugno|luglio|settembre|ottobre|dicembre|janvier|février|mars|avril|juin|juillet|septembre|octobre|décembre)\w*/iu', $s ) ) {
                return true;
            }
            // Relative time: "2 hours ago", "hace 3 días", "il y a 5 min", "vor 2 Tagen", "5 min".
            if ( preg_match( '/\b(ago|hace|vor|atrás|fa|há)\b/iu', $s ) || preg_match( '/^\d+\s*(min|h|hrs?|hours?|days?|d)\b/iu', $s ) ) {
                return true;
            }
        }
        return false;
    }

    /* ---------------------------------------------------------------------
     * Enqueue (called from the home-page capture)
     * ------------------------------------------------------------------- */

    /**
     * Queue one home string for premium translation into every target language.
     * Idempotent: the (store, lang, orig_hash) unique key prevents duplicates,
     * and rows already done/submitted are left untouched.
     *
     * @param string $store    'dictionary' | 'gettext'
     * @param string $original Source text.
     * @param string $domain   Text domain (gettext only).
     */
    public function enqueue_string( string $store, string $original, string $domain = '' ): void {
        global $wpdb;
        $original = (string) $original;
        if ( trim( $original ) === '' || self::is_volatile( $original ) ) {
            return;
        }
        $hash = md5( $original );

        // $this->table is an internal, fixed name; values are bound via $wpdb->prepare.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        foreach ( $this->target_storage_keys() as $lang ) {
            // INSERT IGNORE: skips if the (store,lang,orig_hash) row already exists,
            // so we never re-queue a string that was already translated or is in flight.
            $wpdb->query( $wpdb->prepare(
                "INSERT IGNORE INTO `{$this->table}` (store, lang, original, orig_hash, domain, status, attempts)
                 VALUES (%s, %s, %s, %s, %s, %d, 0)",
                $store, $lang, $original, $hash, $domain, self::ST_PENDING
            ) );
        }
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
    }

    /**
     * Capture the home page's source strings for premium translation.
     *
     * Called from the render layer when is_front_page(). Throttled by a hash of
     * the string set + target languages, so it only enqueues when the home
     * content (or the language list) actually changes — not on every visit.
     *
     * @param string[] $strings Source (untranslated) strings extracted from the home.
     */
    public function capture_home_strings( array $strings ): void {
        if ( ! $this->is_active() || empty( $strings ) ) {
            return;
        }

        $unique = [];
        foreach ( $strings as $s ) {
            $s = (string) $s;
            if ( trim( $s ) !== '' ) {
                $unique[ $s ] = true;
            }
        }
        if ( empty( $unique ) ) {
            return;
        }
        $unique = array_keys( $unique );

        // Drop volatile/dynamic strings (dates, versions, counters) so they stay
        // on LibreTranslate and don't re-trigger premium on every change.
        $unique = array_values( array_filter( $unique, static function ( $s ) {
            return ! self::is_volatile( (string) $s );
        } ) );
        sort( $unique );

        // Drop text that belongs to OTHER content, not to the home's own copy —
        // typically the titles in a "latest posts"/product block. Two reasons:
        //   * cost: those posts are already translated for free by the normal
        //     engine, so paying premium for them is paying twice;
        //   * churn: they change every time the site publishes, which changed the
        //     hash below and fired a brand-new paid batch even though the real
        //     home copy (hero, sections, menu, SEO) had not changed at all.
        // is_volatile() does not catch them: a post title is perfectly ordinary
        // text. Removing them BEFORE hashing makes the throttle track only the
        // stable home copy.
        $unique = $this->strip_listed_content_titles( $unique );

        // Safety cap against pathological, highly-dynamic home pages.
        if ( count( $unique ) > self::MAX_HOME_STRINGS ) {
            $unique = array_slice( $unique, 0, self::MAX_HOME_STRINGS );
        }
        if ( empty( $unique ) ) {
            return;
        }

        $hash = md5( implode( "\x1f", $unique ) . '||' . implode( ',', $this->target_storage_keys() ) );
        if ( (string) get_option( 'transleti_premium_home_hash', '' ) === $hash ) {
            return;
        }

        // Last-resort spend guard: however much a home is edited, never exceed a
        // handful of paid batches per site per month.
        if ( ! $this->consume_monthly_batch_allowance() ) {
            return;
        }

        foreach ( $unique as $s ) {
            $this->enqueue_string( 'dictionary', $s );
        }
        update_option( 'transleti_premium_home_hash', $hash, false );
    }

    /**
     * Remove strings that are the title of some other published post/product.
     *
     * Those come from listing blocks on the home ("latest posts", featured
     * products…). They are translated for free with the rest of that post, and
     * they change whenever the site publishes — which is what made the premium
     * throttle fire again and again. Only the home's own copy should drive it.
     *
     * One query for the whole set (no per-string lookups), result cached briefly
     * because the home capture can run several times while a page is rendered.
     *
     * @param string[] $strings
     * @return string[]
     */
    private function strip_listed_content_titles( array $strings ): array {
        if ( empty( $strings ) ) {
            return $strings;
        }

        global $wpdb;

        $cache_key = 'transleti_premium_titles_' . md5( implode( "\x1f", $strings ) );
        $titles    = get_transient( $cache_key );

        if ( ! is_array( $titles ) ) {
            $placeholders = implode( ',', array_fill( 0, count( $strings ), '%s' ) );
            // $placeholders is a generated list of %s tokens (one per string) and every
            // value is bound through $wpdb->prepare below — the interpolation carries no
            // data. Direct query + no cache: this runs inside a capture that is already
            // throttled by a content hash and cached in a transient right after.
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
            $titles = $wpdb->get_col( $wpdb->prepare(
                "SELECT DISTINCT post_title
                   FROM {$wpdb->posts}
                  WHERE post_status = 'publish'
                    AND post_type NOT IN ('page', 'attachment', 'revision', 'nav_menu_item')
                    AND post_title IN ({$placeholders})",
                $strings
            ) );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
            $titles = is_array( $titles ) ? $titles : [];
            set_transient( $cache_key, $titles, 5 * MINUTE_IN_SECONDS );
        }

        if ( empty( $titles ) ) {
            return $strings;
        }

        $drop = array_flip( $titles );
        return array_values( array_filter( $strings, static function ( $s ) use ( $drop ) {
            return ! isset( $drop[ $s ] );
        } ) );
    }

    /**
     * Spend guard: allow only a few paid home batches per site per calendar month.
     *
     * The string-set hash already stops repeat batches for unchanged content, but
     * a site whose home is genuinely edited over and over would still bill each
     * time. Returns false when the allowance is used up (the capture is skipped and
     * the hash is NOT stored, so the same content is retried next month).
     */
    private function consume_monthly_batch_allowance(): bool {
        $option = 'transleti_premium_home_batches';
        $month  = gmdate( 'Y-m' );
        $state  = get_option( $option, [] );

        if ( ! is_array( $state ) || ( $state['month'] ?? '' ) !== $month ) {
            $state = [ 'month' => $month, 'count' => 0 ];
        }

        /**
         * Filter: how many premium home batches a site may spend per month.
         *
         * @param int $max Default 6.
         */
        $max = (int) apply_filters( 'transleti_premium_home_batches_per_month', 6 );

        if ( (int) $state['count'] >= $max ) {
            return false;
        }

        $state['count'] = (int) $state['count'] + 1;
        update_option( $option, $state, false );
        return true;
    }

    /**
     * Capture navigation-menu item labels for premium translation.
     *
     * Menus are the most visible part of the home and are short labels where
     * LibreTranslate quality is weakest ("Prices" → literal mistranslations).
     * The home-render capture is unreliable for them: a label that appears ONLY
     * in the menu (not in the body) can be dropped by the size cap, and the
     * content-hash throttle means a later menu edit may not re-trigger a capture.
     * So we enqueue menu labels explicitly here, throttled by their own hash.
     */
    public function capture_menu_strings(): void {
        if ( ! $this->is_active() || ! function_exists( 'wp_get_nav_menus' ) ) {
            return;
        }

        // Only read menus assigned to THEME LOCATIONS. In this (cron) context no
        // language switch is active, so locations resolve to the source-language
        // menus — never the per-language duplicate menus a translation plugin may
        // assign on the frontend. Iterating every wp_get_nav_menus() object would
        // pull already-translated labels ("Ana Sayfa", "Accueil"…) and try to
        // premium-translate them into other languages, which fails and pollutes
        // the queue.
        $menu_ids = array_filter( array_map( 'intval', (array) get_nav_menu_locations() ) );
        $menu_ids = array_values( array_unique( $menu_ids ) );

        $labels = [];
        foreach ( $menu_ids as $menu_id ) {
            $items = wp_get_nav_menu_items( $menu_id );
            if ( empty( $items ) ) {
                continue;
            }
            foreach ( $items as $it ) {
                // Decode entities so the stored original matches the rendered
                // text node (DOMDocument hands us decoded text at lookup time).
                foreach ( [ $it->title ?? '', $it->attr_title ?? '', $it->description ?? '' ] as $raw ) {
                    $s = trim( html_entity_decode( (string) $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
                    if ( $s !== '' && ! self::is_volatile( $s ) ) {
                        $labels[ $s ] = true;
                    }
                }
            }
        }
        if ( empty( $labels ) ) {
            return;
        }
        $labels = array_keys( $labels );
        sort( $labels );

        $hash = md5( implode( "\x1f", $labels ) . '||' . implode( ',', $this->target_storage_keys() ) );
        if ( (string) get_option( 'transleti_premium_menu_hash', '' ) === $hash ) {
            return;
        }

        foreach ( $labels as $s ) {
            $this->enqueue_string( 'dictionary', $s );
        }
        update_option( 'transleti_premium_menu_hash', $hash, false );
    }

    /* ---------------------------------------------------------------------
     * Cron entry point
     * ------------------------------------------------------------------- */

    public function run(): void {
        if ( ! $this->is_active() ) {
            return;
        }
        // Capture menu labels (cheap, hash-throttled), then poll in-flight
        // batches (frees rows), then submit new pending work.
        $this->capture_menu_strings();
        $this->poll_in_flight();
        $this->submit_pending();
    }

    private function poll_in_flight(): void {
        global $wpdb;

        // $this->table is an internal, fixed name; values are bound via $wpdb->prepare / $wpdb->update.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $batch_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT batch_id FROM `{$this->table}` WHERE status = %d AND batch_id IS NOT NULL",
            self::ST_SUBMITTED
        ) );
        if ( empty( $batch_ids ) ) {
            return;
        }

        $client = $this->client();
        $query  = $this->query();

        foreach ( $batch_ids as $batch_id ) {
            $st = $client->status( (string) $batch_id );
            if ( empty( $st['ok'] ) || ( $st['processing_status'] ?? '' ) !== 'ended' ) {
                continue; // still processing, or transient error — try next run.
            }

            $results = is_array( $st['results'] ?? null ) ? $st['results'] : [];

            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT id, store, lang, original, domain, attempts, chunk_cid, chunk_pos FROM `{$this->table}`
                 WHERE batch_id = %s AND status = %d",
                $batch_id, self::ST_SUBMITTED
            ) );

            // Group the batch's rows by chunk; each chunk maps to one premium
            // result whose text is a JSON array (same order as the chunk).
            $by_chunk = [];
            foreach ( $rows as $row ) {
                $by_chunk[ (string) $row->chunk_cid ][] = $row;
            }

            foreach ( $by_chunk as $cid => $crows ) {
                $res = $results[ $cid ] ?? null;
                $arr = ( $res && ( $res['type'] ?? '' ) === 'succeeded' )
                    ? self::parse_json_array( (string) ( $res['text'] ?? '' ) )
                    : null;

                // Only trust positional mapping when the array length matches the
                // chunk exactly — otherwise retry the whole chunk (never misalign).
                $valid = is_array( $arr ) && count( $arr ) === count( $crows );

                foreach ( $crows as $row ) {
                    $text = '';
                    if ( $valid ) {
                        $pos  = (int) $row->chunk_pos;
                        $text = isset( $arr[ $pos ] ) ? trim( (string) $arr[ $pos ] ) : '';
                    }

                    // Reject "echoes": in grouped mode the premium engine sometimes returns a
                    // short string unchanged for a non-default target (e.g.
                    // "Prices" for a French page). That is worse than
                    // LibreTranslate, which renders these correctly ("Prix"), so
                    // we must not store it as premium. Only letter-bearing
                    // originals count — numbers/codes/symbols are legitimately
                    // unchanged and fine to keep.
                    $is_echo = ( $text !== '' && $text === (string) $row->original && ! self::is_volatile( $text ) );

                    $iso = substr( (string) $row->lang, 0, 2 );

                    // Foreign-script guard: the premium engine occasionally mixes
                    // a wrong script into an otherwise on-target string (e.g. a
                    // Thai title with Japanese kanji "翻訳"). Reject it so it
                    // retries and, failing that, falls back to LibreTranslate.
                    $foreign = ( $text !== '' && Transleti_Machine_Translator::contains_foreign_script( $text, $iso ) );

                    // Wrong-language guard: for a non-Latin target the result must
                    // contain that script. A non-echo Latin-only result means the
                    // engine answered in the wrong language (e.g. Vietnamese "Tài
                    // khoản của tôi" for a Thai page) — reject so LT covers it.
                    $wrong_lang = ( $text !== '' && ! $is_echo && ! Transleti_Machine_Translator::target_uses_own_script( $text, $iso ) );

                    // Accept only a real translation; reject empties + chatter + echoes + foreign/wrong-language script.
                    $good = ( $text !== '' && ! self::is_chatter( $text ) && ! $is_echo && ! $foreign && ! $wrong_lang );

                    if ( $good ) {
                        if ( $row->store === 'gettext' ) {
                            $query->save_premium_gettext( $row->original, $text, (string) $row->domain, $row->lang );
                        } else {
                            $query->save_premium_dictionary( $row->original, $text, $row->lang );
                        }
                        $wpdb->update( $this->table, [ 'status' => self::ST_DONE ], [ 'id' => (int) $row->id ], [ '%d' ], [ '%d' ] );
                    } elseif ( $is_echo ) {
                        // Deterministic — retrying would just echo again and waste
                        // a premium call. Give up now; LibreTranslate covers it.
                        $wpdb->update( $this->table, [ 'status' => self::ST_FAILED ], [ 'id' => (int) $row->id ], [ '%d' ], [ '%d' ] );
                    } else {
                        // errored / mismatch / chatter / empty — retry up to
                        // MAX_ATTEMPTS, then give up (LibreTranslate keeps it).
                        $attempts = (int) $row->attempts + 1;
                        if ( $attempts >= self::MAX_ATTEMPTS ) {
                            $wpdb->update( $this->table, [ 'status' => self::ST_FAILED, 'attempts' => $attempts ], [ 'id' => (int) $row->id ], [ '%d', '%d' ], [ '%d' ] );
                        } else {
                            $wpdb->update( $this->table, [ 'status' => self::ST_PENDING, 'attempts' => $attempts, 'batch_id' => null, 'chunk_cid' => null, 'chunk_pos' => null ], [ 'id' => (int) $row->id ], [ '%d', '%d', '%s', '%s', '%d' ], [ '%d' ] );
                        }
                    }
                }
            }
        }
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
    }

    /**
     * Parse a model response into a JSON array of strings, tolerating code
     * fences or stray text around the array. Returns null if not parseable.
     */
    public static function parse_json_array( string $text ): ?array {
        $text = trim( $text );
        if ( $text === '' ) {
            return null;
        }
        if ( strpos( $text, '```' ) !== false ) {
            $text = preg_replace( '/^```[a-zA-Z]*\s*/', '', $text );
            $text = preg_replace( '/\s*```$/', '', (string) $text );
            $text = trim( (string) $text );
        }
        if ( $text !== '' && $text[0] !== '[' ) {
            $start = strpos( $text, '[' );
            $end   = strrpos( $text, ']' );
            if ( $start !== false && $end !== false && $end > $start ) {
                $text = substr( $text, $start, $end - $start + 1 );
            }
        }
        $arr = json_decode( $text, true );
        return is_array( $arr ) ? $arr : null;
    }

    private function submit_pending(): void {
        global $wpdb;

        // $this->table is an internal, fixed name; values are bound via $wpdb->prepare / $wpdb->update.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, lang, original FROM `{$this->table}`
             WHERE status = %d ORDER BY lang ASC, id ASC LIMIT %d",
            self::ST_PENDING, self::MAX_SUBMIT_PER_RUN
        ) );
        if ( empty( $rows ) ) {
            return;
        }

        $names = $this->iso_name_map();

        // Group by language, then pack into chunks of CHUNK_SIZE so one premium
        // request (one system prompt) translates many strings at once.
        $by_lang = [];
        foreach ( $rows as $row ) {
            $by_lang[ $row->lang ][] = $row;
        }

        $items  = [];   // one gateway item per chunk
        $chunks = [];    // chunk_cid => [ ['id'=>int,'pos'=>int], ... ]
        foreach ( $by_lang as $lang => $lrows ) {
            $target = $names[ $lang ] ?? $lang;
            foreach ( array_chunk( $lrows, self::CHUNK_SIZE ) as $chunk ) {
                $cid   = 'c' . substr( md5( uniqid( '', true ) ), 0, 24 );
                $texts = [];
                foreach ( $chunk as $pos => $row ) {
                    $texts[]            = (string) $row->original;
                    $chunks[ $cid ][]   = [ 'id' => (int) $row->id, 'pos' => (int) $pos ];
                }
                $items[] = [
                    'custom_id' => $cid,
                    'texts'     => $texts,
                    'target'    => $target,
                ];
            }
        }

        if ( empty( $items ) ) {
            return;
        }

        $res = $this->client()->submit( $items );
        if ( empty( $res['ok'] ) || empty( $res['batch_id'] ) ) {
            // The premium engine is out of credit (billing). Flag it locally so the
            // SEO gate holds the home at the 503 pending page instead of serving a
            // lower-quality machine fallback. Self-healing: a 2h transient that the
            // next successful submit clears once credit is recharged.
            if ( ( $res['code'] ?? '' ) === 'PREMIUM_BILLING' ) {
                set_transient( 'transleti_premium_billing_blocked', time(), 2 * HOUR_IN_SECONDS );
            }
            return; // Leave rows pending; retry next run.
        }
        // Submission succeeded — credit is fine; lift any standing billing hold.
        delete_transient( 'transleti_premium_billing_blocked' );
        $batch_id = (string) $res['batch_id'];

        foreach ( $chunks as $cid => $members ) {
            foreach ( $members as $m ) {
                $wpdb->update(
                    $this->table,
                    [ 'status' => self::ST_SUBMITTED, 'batch_id' => $batch_id, 'chunk_cid' => $cid, 'chunk_pos' => $m['pos'] ],
                    [ 'id' => $m['id'] ],
                    [ '%d', '%s', '%s', '%d' ],
                    [ '%d' ]
                );
            }
        }
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
    }

    /* ---------------------------------------------------------------------
     * Language helpers
     * ------------------------------------------------------------------- */

    /** Target language storage keys (all configured languages except the default). */
    private function target_storage_keys(): array {
        $languages = Transleti_Core::get_instance()->get_component( 'languages' );
        $default   = (string) ( $this->settings['default_language'] ?? '' );
        $out       = [];
        foreach ( (array) ( $this->settings['translation_languages'] ?? [] ) as $locale ) {
            if ( $locale === $default ) {
                continue;
            }
            $out[] = $languages ? $languages->get_storage_key( $locale ) : strtolower( substr( $locale, 0, 2 ) );
        }
        return array_values( array_unique( $out ) );
    }

    /** Map storage key => English language name, for the translation prompt. */
    private function iso_name_map(): array {
        $languages = Transleti_Core::get_instance()->get_component( 'languages' );
        $default   = (string) ( $this->settings['default_language'] ?? '' );
        $map       = [];
        foreach ( (array) ( $this->settings['translation_languages'] ?? [] ) as $locale ) {
            if ( $locale === $default || ! $languages ) {
                continue;
            }
            $storage         = $languages->get_storage_key( $locale );
            $name            = $languages->get_language_names( $locale, 'english_name' );
            $map[ $storage ] = is_array( $name ) ? reset( $name ) : (string) $name;
        }
        return $map;
    }

    private function default_language_name(): string {
        $languages = Transleti_Core::get_instance()->get_component( 'languages' );
        $default   = (string) ( $this->settings['default_language'] ?? 'en_US' );
        if ( $languages ) {
            $name = $languages->get_language_names( $default, 'english_name' );
            $name = is_array( $name ) ? reset( $name ) : (string) $name;
            if ( $name ) {
                return $name;
            }
        }
        return 'English';
    }
}
