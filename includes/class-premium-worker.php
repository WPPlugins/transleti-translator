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

    /**
     * Above this length, an echoed answer is treated as a failure rather than a
     * legitimate untranslatable string. Brands, addresses, menu labels and SEO
     * titles all sit comfortably below it; the cookie banner that triggered this
     * was 261 characters.
     */
    const ECHO_MAX_LEN = 120;

    const ST_PENDING   = 0;
    const ST_SUBMITTED = 1;
    const ST_DONE      = 2;
    const ST_FAILED    = 3;

    const MAX_ATTEMPTS      = 3;
    const MAX_SUBMIT_PER_RUN = 1000;

    /** Safety cap on how many home strings we premium-translate (per capture). */
    const MAX_HOME_STRINGS = 400;

    /**
     * Below this, the fetched home is treated as not ready rather than as a very
     * small home: even a one-section page carries menu, headings and footer.
     */
    const MIN_HOME_STRINGS = 10;

    /** Strings packed into a single premium request (amortizes the system prompt). */
    const CHUNK_SIZE = 25;

    /**
     * How long premium stays quiet after the gateway rejects the key (seconds).
     *
     * A key that is invalid, expired, not activated or bound to another domain
     * will not start working on its own a minute later, yet the worker used to
     * retry on every cron run: about 1,400 refused calls a day from one site.
     * Changing the key in the settings lifts the pause at once (the pause is
     * tied to the key that was refused), so a renewal is never held back.
     */
    const AUTH_PAUSE_SECONDS = 21600;

    /** Gateway codes that mean "this key/domain is not allowed", not "try again". */
    const AUTH_REJECTION_CODES = [ 'MISSING_KEY', 'INVALID_KEY', 'SUBSCRIPTION_EXPIRED', 'NOT_ACTIVATED', 'DOMAIN_MISMATCH' ];

    private array $settings;
    private string $table;

    /**
     * Per-request cache of the premium map, by language.
     *
     * Static so every adapter instance in the request shares it — the connector
     * builds a fresh adapter per translation pass and the map would otherwise be
     * re-queried dozens of times. Cleared as soon as new results are written, so
     * a translation later in the SAME request cannot keep using a map from before
     * this run's premium landed.
     */
    private static array $map_cache = [];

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
     * Did the gateway refuse the current key within the last AUTH_PAUSE_SECONDS?
     *
     * The pause stores a fingerprint of the refused key, so entering a new or
     * renewed key resumes premium on the next run without waiting it out.
     */
    public function auth_paused(): bool {
        $paused = get_transient( 'transleti_premium_auth_paused' );
        return is_string( $paused ) && $paused !== '' && hash_equals( $paused, $this->key_fingerprint() );
    }

    /** Short, non-reversible fingerprint of the configured key (never the key itself). */
    private function key_fingerprint(): string {
        $settings = get_option( 'transleti_settings', [] );
        $key      = is_array( $settings ) ? trim( (string) ( $settings['api_key'] ?? '' ) ) : '';
        return substr( hash( 'sha256', 'transleti-premium|' . $key ), 0, 32 );
    }

    /**
     * Is a failed gateway answer a refusal of the key/domain (as opposed to a
     * temporary problem such as a timeout, rate limit or the engine being busy)?
     *
     * @param array $res Result of Transleti_Premium_Client::submit()/status().
     */
    public static function is_auth_rejection( array $res ): bool {
        if ( ! empty( $res['ok'] ) ) {
            return false;
        }
        if ( in_array( (string) ( $res['code'] ?? '' ), self::AUTH_REJECTION_CODES, true ) ) {
            return true;
        }
        $http = (int) ( $res['http'] ?? 0 );
        return 401 === $http || 403 === $http;
    }

    /**
     * Detect "chatter": the model commenting/refusing/acknowledging instead of
     * just translating (e.g. "I notice you've sent text in Arabic, but my
     * instructions are to translate from English..."). Such output must never be
     * written as a translation. High-precision markers only — a false positive
     * merely falls back to LibreTranslate, a false negative leaks English onto
     * the page, so we err toward catching the known failure shapes.
     */
    /**
     * Does the translation look cut off mid-string?
     *
     * Judged by delimiter balance, not by length. The Lithuanian case that
     * prompted this — "Išverskite „WordPress" be apribojimų" arriving as
     * "Išverskite „WordPress" — is 62% of the original, well inside any sane
     * length ratio. Only the dangling opening quote gives it away.
     *
     * Balance is compared against the original, so a source string that is
     * itself unbalanced (a lone parenthesis in a heading) never trips the guard.
     */
    public static function looks_truncated( string $original, string $text ): bool {
        $pares = [
            '„' => [ '“', '”', '"' ],
            '“' => [ '”', '"' ],
            '«' => [ '»' ],
            '‘' => [ '’' ],
            '(' => [ ')' ],
            '[' => [ ']' ],
        ];

        foreach ( $pares as $abre => $cierres ) {
            // “ opens in English but CLOSES in Lithuanian, German and Czech, which
            // open with „. When the low quote is present the text follows that
            // convention, so counting “ as an opener too would flag every correctly
            // quoted string as truncated.
            if ( $abre === '“' && mb_strpos( $text, '„' ) !== false ) {
                continue;
            }

            $saldo = static function ( string $t ) use ( $abre, $cierres ): int {
                $n = mb_substr_count( $t, $abre );
                foreach ( $cierres as $c ) {
                    $n -= mb_substr_count( $t, $c );
                }
                return $n;
            };
            if ( $saldo( $text ) > 0 && $saldo( $original ) <= 0 ) {
                return true;
            }
        }

        // Straight quotes open and close with the same glyph, so only parity
        // helps: an odd count where the source had an even one means one was
        // swallowed by the JSON parse.
        if ( mb_substr_count( $text, '"' ) % 2 === 1 && mb_substr_count( $original, '"' ) % 2 === 0 ) {
            return true;
        }

        return false;
    }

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
            // An amount of money anywhere in the text ("You save 27,84 €",
            // "from $120"): prices change with every listing, so they are not the
            // home's own copy and must not drive (or spend) premium.
            if ( preg_match( '/[€$£¥₹]\s?\d|\d\s?(?:[€$£¥₹]|(?:EUR|USD|GBP|CHF)\b)/u', $s ) ) {
                return true;
            }
            // A postal address ending in "…, 38650 Los Cristianos, Spain",
            // "…, FL 33179, United States", "…, W8 4DE, United Kingdom",
            // "8200-261 Albufeira, Portugal" or "851 07, Lindos, Greece": shown on
            // listing cards, never home copy. The postal code has to open the text
            // or follow a comma, and the text has to end in ", <country>".
            $postcode = '(?:\p{Lu}{1,3}[\s-]?)?\d{4,6}(?:[\s-]\d{3,4})?'
                . '|\d{3}\s\d{2}'
                . '|\p{Lu}{1,2}\d[\p{Lu}\d]?\s\d\p{Lu}{2}';
            if ( preg_match( '/(?:^|,)\s*(?:' . $postcode . ')(?:\s+\p{L}[^,]*)?,(?:[^,]*,)?\s*\p{L}[\p{L}\s.\'-]{1,40}$/u', $s ) ) {
                return true;
            }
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
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        foreach ( $this->target_storage_keys() as $lang ) {
            // INSERT IGNORE: skips if the (store,lang,orig_hash) row already exists,
            // so we never re-queue a string that was already translated or is in flight.
            $wpdb->query( $wpdb->prepare(
                "INSERT IGNORE INTO `{$this->table}` (store, lang, original, orig_hash, domain, status, attempts)
                 VALUES (%s, %s, %s, %s, %s, %d, 0)",
                $store, $lang, $original, $hash, $domain, self::ST_PENDING
            ) );
        }
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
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

        // Last-resort spend guard: however much a home is edited, never exceed the
        // month's budget. Counted in translations, so the ceiling does not depend
        // on how big the home is or how many languages the site runs.
        if ( ! $this->consume_monthly_string_allowance( $this->count_new_translations( $unique ) ) ) {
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

        // The page shows titles after WordPress has "prettified" them (" - " becomes
        // " – ", quotes become curly), while the database keeps what the author
        // typed, sometimes as an HTML entity (&#8211;). Look each string up under
        // all those spellings, or a listing title with a dash is never recognised.
        $variant_of = [];
        foreach ( $strings as $s ) {
            foreach ( self::title_spellings( (string) $s ) as $v ) {
                $variant_of[ $v ][] = (string) $s;
            }
        }
        $lookup = array_keys( $variant_of );

        $cache_key = 'transleti_premium_titles_' . md5( implode( "\x1f", $lookup ) );
        $titles    = get_transient( $cache_key );

        if ( ! is_array( $titles ) ) {
            $placeholders = implode( ',', array_fill( 0, count( $lookup ), '%s' ) );
            // $placeholders is a generated list of %s tokens (one per string) and every
            // value is bound through $wpdb->prepare below — the interpolation carries no
            // data. Direct query + no cache: this runs inside a capture that is already
            // throttled by a content hash and cached in a transient right after.
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
            $titles = $wpdb->get_col( $wpdb->prepare(
                "SELECT DISTINCT post_title
                   FROM {$wpdb->posts}
                  WHERE post_status = 'publish'
                    AND post_type NOT IN ('page', 'attachment', 'revision', 'nav_menu_item')
                    AND post_title IN ({$placeholders})",
                $lookup
            ) );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
            $titles = is_array( $titles ) ? $titles : [];
            set_transient( $cache_key, $titles, 5 * MINUTE_IN_SECONDS );
        }

        if ( empty( $titles ) ) {
            return $strings;
        }

        $drop = [];
        foreach ( $titles as $t ) {
            foreach ( $variant_of[ (string) $t ] ?? [ (string) $t ] as $original ) {
                $drop[ $original ] = true;
            }
        }
        return array_values( array_filter( $strings, static function ( $s ) use ( $drop ) {
            return ! isset( $drop[ $s ] );
        } ) );
    }

    /**
     * The spellings a displayed title may have in the database.
     *
     * @param string $s Text as shown on the page.
     * @return string[] Unique spellings, the text itself first.
     */
    public static function title_spellings( string $s ): array {
        $out   = [ $s ];
        $plain = strtr( $s, [
            '–' => '-', '—' => '-', '‘' => "'", '’' => "'", '“' => '"', '”' => '"',
            '″' => '"', '′' => "'", '…' => '...', '×' => 'x', "\u{00A0}" => ' ',
        ] );
        $out[] = $plain;
        $out[] = strtr( $s, [
            '–' => '&#8211;', '—' => '&#8212;', '‘' => '&#8216;', '’' => '&#8217;',
            '“' => '&#8220;', '”' => '&#8221;', '…' => '&#8230;', '×' => '&#215;',
        ] );
        // "&" is stored as &amp; by some editors.
        foreach ( [ $s, $plain ] as $base ) {
            if ( strpos( $base, '&' ) !== false ) {
                $out[] = str_replace( '&', '&amp;', $base );
            }
        }
        return array_values( array_unique( $out ) );
    }

    /**
     * Spend guard: cap the premium translations a site may buy per calendar month.
     *
     * The string-set hash already stops repeat spending on unchanged content, but a
     * home that is genuinely edited over and over would bill every time.
     *
     * The budget is counted in TRANSLATIONS (one string into one language), not in
     * batches, because a batch is not a fixed amount of money: a 63-string home in
     * one language and a 400-string home in 39 languages are both "one batch" and
     * differ by two orders of magnitude in cost. Counting translations makes the
     * monthly ceiling the same for every site regardless of home size and language
     * count, which is the number that actually has to stay below the subscription.
     *
     * A capture is never cut in half — half a premium home is worse than none — so
     * it is allowed only when it fits in what is left. The one exception is the
     * first capture of the month, which always goes through however big it is:
     * otherwise a site with a large home in many languages would never get any
     * premium at all, which is precisely the site that most needs it.
     *
     * @param int $count Translations this capture would buy (strings × languages).
     */
    private function count_new_translations( array $strings ): int {
        global $wpdb;

        $langs = $this->target_storage_keys();
        if ( empty( $strings ) || empty( $langs ) ) {
            return 0;
        }

        $total = count( $strings ) * count( $langs );

        // enqueue_string() is INSERT IGNORE on (store, lang, orig_hash), so a
        // string already in the queue costs nothing. Charging the budget for the
        // whole home on every capture would let a single edited headline burn a
        // month's allowance while buying one translation — and then block the next
        // genuine change. Only the rows that will really be created are counted.
        $hashes = array_map( 'md5', $strings );
        $existing = 0;

        // Chunked: a 400-string home across 49 languages is a very large IN list.
        foreach ( array_chunk( $hashes, 200 ) as $chunk ) {
            $ph_hash = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
            $ph_lang = implode( ',', array_fill( 0, count( $langs ), '%s' ) );
            // $this->table is an internal, fixed name; every value is bound below.
            // The %s placeholders are built above to match the number of values, so
            // the sniff sees variables instead of literal placeholders in the query.
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
            $existing += (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM `{$this->table}`
                  WHERE orig_hash IN ({$ph_hash}) AND lang IN ({$ph_lang})",
                array_merge( $chunk, $langs )
            ) );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
        }

        return max( 0, $total - $existing );
    }

    private function consume_monthly_string_allowance( int $count ): bool {
        $option = 'transleti_premium_home_strings';
        $month  = gmdate( 'Y-m' );
        $state  = get_option( $option, [] );

        if ( ! is_array( $state ) || ( $state['month'] ?? '' ) !== $month ) {
            $state = [ 'month' => $month, 'count' => 0 ];
        }

        /**
         * Filter: how many premium translations (string × language) a site may buy
         * per month.
         *
         * Default 12000. At current premium pricing that is roughly one euro a
         * month at the very worst — a 400-string home across 39 languages exhausts
         * it in a single capture, while a small home gets several re-captures.
         *
         * @param int $max Default 12000.
         */
        $max = (int) apply_filters( 'transleti_premium_strings_per_month', 12000 );

        $spent = (int) $state['count'];
        $count = max( 0, $count );

        // Anything after the first capture has to fit in the remaining budget.
        if ( $spent > 0 && $spent + $count > $max ) {
            return false;
        }

        $state['count'] = $spent + $count;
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

        // Menu labels are cheap (a handful of words) but they are still paid work,
        // so they come out of the same monthly budget. If it is exhausted, the menu
        // stays on the normal engine until next month, like the home.
        if ( ! $this->consume_monthly_string_allowance( $this->count_new_translations( $labels ) ) ) {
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
        // The gateway refused this key recently: do not call it again until the
        // pause runs out or the key changes. Home strings keep being queued
        // locally, so nothing is lost once the subscription is valid again.
        if ( $this->auth_paused() ) {
            return;
        }
        // Connector mode has no output buffer to capture the home from, so fetch
        // it here (hourly at most). Standalone captures it while rendering.
        if ( $this->is_connector() ) {
            $this->capture_home_for_connector();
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
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $batch_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT batch_id FROM `{$this->table}` WHERE status = %d AND batch_id IS NOT NULL",
            self::ST_SUBMITTED
        ) );
        if ( empty( $batch_ids ) ) {
            return;
        }

        $client       = $this->client();
        $is_connector = $this->is_connector();
        $query        = $is_connector ? null : $this->query();
        $touched      = [];   // connector mode: languages that received premium text.

        // The `translated` column arrived with connector support. Writing to a
        // column that is not there yet would fail the whole update, leaving the
        // row stuck as "submitted" and re-polled forever — so check once and, if
        // it is missing, still mark the row done (Standalone has already stored
        // the text in its dictionary anyway).
        $has_translated_col = $this->has_translated_column();

        foreach ( $batch_ids as $batch_id ) {
            $st = $client->status( (string) $batch_id );
            if ( empty( $st['ok'] ) && self::is_auth_rejection( $st ) ) {
                set_transient( 'transleti_premium_auth_paused', $this->key_fingerprint(), self::AUTH_PAUSE_SECONDS );
                return; // Every other batch would be refused the same way.
            }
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

                    // "Echo": the premium engine returned the string unchanged. That
                    // is an answer, not a failure — plenty of words are identical in
                    // the target language ("Contact" in French), and brand names,
                    // people and addresses must never change ("Behance", "Dribbble",
                    // "hello@example.com"). Handing those to the normal engine is
                    // what produced "Personne à contacter" for a menu item and turned
                    // Behance into "Débrouillement", so the home keeps what premium
                    // says. It is only tracked here to skip the wrong-language guard
                    // below, which would otherwise flag an unchanged Latin word on a
                    // non-Latin page.
                    // Echo detection is deliberately NOT a similarity score.
                    // Similarity is fooled by the site name: "Feed para … TransLeti
                    // - Unlimited translation plugin for WordPress »" scores 93%
                    // against its perfectly good French translation, because the
                    // brand is most of the string. Equality after normalising
                    // (case, punctuation, entities, whitespace) has no such blind
                    // spot — it answers "is this the same sentence?", which is the
                    // actual question.
                    $is_echo = ( $text !== '' && ! self::is_volatile( $text )
                        && ( $text === (string) $row->original
                            || self::is_near_echo( $text, (string) $row->original ) ) );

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

                    // Accept the premium answer; reject only empties, chatter and
                    // foreign/wrong-language script — the cases where the output is
                    // not a translation at all.
                    // A long text that comes back unchanged is never a correct
                    // answer. Short echoes often ARE right — a brand, an address,
                    // "Contact" in French — so those keep the retry-then-accept
                    // path below. But a whole paragraph echoed back is the engine
                    // giving up, and accepting it freezes that text in the source
                    // language forever: premium rows outrank LibreTranslate, so LT
                    // can never repair them. This is what left the cookie-consent
                    // banner in English on the Spanish, German, Italian and
                    // Brazilian home pages. Reject it and let LT do the work.
                    $long_echo = ( $is_echo && mb_strlen( (string) $row->original ) > self::ECHO_MAX_LEN );

                    // The grouped response is a JSON array, so a raw double quote inside
                    // a translation ends its string early and everything after it is
                    // lost. Lithuanian writes quotes as „…" and its home headline reached
                    // production as "Išverskite „WordPress" — the rest gone. Truncated
                    // text is worse than a clumsy translation: it is visibly broken, and
                    // premium rows outrank LibreTranslate, so nothing repairs it later.
                    $truncated = self::looks_truncated( (string) $row->original, $text );

                    $good = ( $text !== '' && ! self::is_chatter( $text ) && ! $foreign && ! $wrong_lang && ! $long_echo && ! $truncated );

                    // An echo can be the right answer ("Contact" in French, a brand,
                    // an address) or the model being lazy — and it is not
                    // deterministic: the same home <title> came back as "Inicio -
                    // TransLeti" one run and unchanged the next. So ask once more
                    // before believing it. A string that comes back unchanged twice
                    // really is unchanged in that language; one that does not was
                    // just a lazy first answer, and the retry rescues it. Only the
                    // premium engine is ever consulted — the normal engine does not
                    // get a say on home copy.
                    if ( $good && $is_echo && (int) $row->attempts < 1 ) {
                        $wpdb->update(
                            $this->table,
                            [ 'status' => self::ST_PENDING, 'attempts' => 1, 'batch_id' => null, 'chunk_cid' => null, 'chunk_pos' => null ],
                            [ 'id' => (int) $row->id ],
                            [ '%d', '%d', '%s', '%s', '%s' ],
                            [ '%d' ]
                        );
                    } elseif ( $good ) {
                        // Standalone owns its dictionary/gettext tables, so the
                        // premium text goes straight in. Connector mode has none:
                        // the text stays on the queue row and Engine_Adapter hands
                        // it to WPML/TranslatePress at translation time.
                        if ( $is_connector ) {
                            $this->push_premium_to_connector( (string) $row->lang, (string) $row->original, $text, $touched );
                        } elseif ( $row->store === 'gettext' ) {
                            $query->save_premium_gettext( $row->original, $text, (string) $row->domain, $row->lang );
                        } else {
                            $query->save_premium_dictionary( $row->original, $text, $row->lang );
                        }
                        $done = [ 'status' => self::ST_DONE ];
                        $fmt  = [ '%d' ];
                        if ( $has_translated_col ) {
                            $done['translated'] = $text;
                            $fmt[]              = '%s';
                        }
                        $wpdb->update( $this->table, $done, [ 'id' => (int) $row->id ], $fmt, [ '%d' ] );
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
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter

        if ( ! empty( $touched ) ) {
            // New premium text landed in this request: anything translated from
            // here on must see it, so drop the cached map before continuing.
            self::$map_cache = [];
        }

        if ( $is_connector && ! empty( $touched ) ) {
            $this->after_connector_premium( array_keys( $touched ) );
        }
    }

    /**
     * Same sentence, trivially different rendering?
     *
     * The premium engine sometimes returns the input with a curly quote swapped,
     * an HTML entity decoded or the spacing changed. That is an echo, but the
     * exact comparison missed it, so it skipped the retry and was stored as a
     * real translation.
     *
     * Compares on letters and digits only, case-folded — so punctuation, quotes,
     * entities and whitespace cannot disguise an echo, while a genuine
     * translation never collapses to the same string.
     */
    public static function is_near_echo( string $a, string $b ): bool {
        $norm = static function ( string $t ): string {
            $t = html_entity_decode( $t, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
            $t = preg_replace( '/[^\p{L}\p{N}]+/u', '', $t );
            return mb_strtolower( (string) $t, 'UTF-8' );
        };
        $na = $norm( $a );
        $nb = $norm( $b );
        return $na !== '' && $na === $nb;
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
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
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
            if ( self::is_auth_rejection( $res ) ) {
                set_transient( 'transleti_premium_auth_paused', $this->key_fingerprint(), self::AUTH_PAUSE_SECONDS );
            }
            return; // Leave rows pending; retry next run.
        }
        // Submission succeeded — credit is fine; lift any standing billing hold.
        delete_transient( 'transleti_premium_billing_blocked' );
        delete_transient( 'transleti_premium_auth_paused' );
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
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
    }

    /* ---------------------------------------------------------------------
     * Language helpers
     * ------------------------------------------------------------------- */

    /** Target language storage keys (all configured languages except the default). */
    private function target_storage_keys(): array {
        // Connector mode: the language list belongs to WPML / TranslatePress, not
        // to our settings (which stay empty there). Key the rows by the SAME
        // LibreTranslate code the connector passes to Transleti_Engine_Adapter, so
        // the lookup at translation time is an exact match with no mapping step.
        if ( $this->is_connector() ) {
            return $this->connector_target_codes();
        }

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
        if ( $this->is_connector() ) {
            return $this->connector_name_map();
        }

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
        $default   = $this->is_connector()
            ? (string) Transleti_Mode::detector()->get_default_language()
            : (string) ( $this->settings['default_language'] ?? 'en_US' );
        if ( $languages ) {
            $name = $languages->get_language_names( $default, 'english_name' );
            $name = is_array( $name ) ? reset( $name ) : (string) $name;
            if ( $name ) {
                return $name;
            }
        }
        return 'English';
    }

    /* ==================================================================
     * Connector mode (WPML / TranslatePress)
     *
     * Premium works exactly as in Standalone — same capture, same throttle,
     * same spend guard, same quality guards — with two differences:
     *
     *   1) the language list comes from WPML/TranslatePress instead of our
     *      settings, keyed by the LibreTranslate code the connector already
     *      passes to Transleti_Engine_Adapter;
     *   2) the finished text is NOT written into our dictionary/gettext tables
     *      (they are not used in connector mode — the external plugin owns the
     *      storage). It stays on the queue row, and Transleti_Engine_Adapter
     *      serves it instead of calling LibreTranslate. The connector then
     *      stores that premium text in its own tables as if it came from the
     *      engine, so nothing else in WPML/TranslatePress needs to change.
     * ================================================================== */

    private function is_connector(): bool {
        return class_exists( 'Transleti_Mode' ) && Transleti_Mode::is_connector();
    }

    /**
     * Does the queue table have the `translated` column yet?
     *
     * Creates it on the spot if the migration has not run (a site can be on new
     * code with the old schema until the version option is refreshed). Cached for
     * a day so this is not a SHOW COLUMNS on every cron tick.
     */
    private function has_translated_column(): bool {
        static $has = null;
        if ( null !== $has ) {
            return $has;
        }
        if ( get_transient( 'transleti_premium_has_translated_col' ) ) {
            $has = true;
            return $has;
        }

        global $wpdb;
        // $this->table is an internal, fixed name; no user input.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $cols = (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$this->table}`" );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter

        if ( ! in_array( 'translated', $cols, true ) ) {
            Transleti_Activator::add_translated_column_to_premium_queue();
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
            $cols = (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$this->table}`" );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
        }

        $has = in_array( 'translated', $cols, true );
        if ( $has ) {
            set_transient( 'transleti_premium_has_translated_col', 1, DAY_IN_SECONDS );
        }
        return $has;
    }

    /**
     * Target languages as LibreTranslate codes, taken from the active connector.
     *
     * @return string[]
     */
    private function connector_target_codes(): array {
        $detector = Transleti_Mode::detector();
        $out      = [];
        foreach ( (array) $detector->get_target_languages() as $locale ) {
            $code = (string) $detector->locale_to_libretranslate_code( $locale );
            if ( '' !== $code ) {
                $out[] = $code;
            }
        }
        return array_values( array_unique( $out ) );
    }

    /** Map LibreTranslate code => English language name, for the premium prompt. */
    private function connector_name_map(): array {
        $detector  = Transleti_Mode::detector();
        $languages = Transleti_Core::get_instance()->get_component( 'languages' );
        $map       = [];
        foreach ( (array) $detector->get_target_languages() as $locale ) {
            $code = (string) $detector->locale_to_libretranslate_code( $locale );
            if ( '' === $code || isset( $map[ $code ] ) ) {
                continue;
            }
            $name = $languages ? $languages->get_language_names( $locale, 'english_name' ) : '';
            $name = is_array( $name ) ? reset( $name ) : (string) $name;
            $map[ $code ] = $name !== '' ? $name : $code;
        }
        return $map;
    }

    /**
     * Capture the home page's source strings in connector mode.
     *
     * Standalone captures them from its own output buffer while rendering the
     * home. Connector mode has no output buffer (the external plugin owns the
     * front end), so we fetch the home page over HTTP in the default language
     * and run the SAME extractor the render layer uses. That is what makes the
     * result identical to Standalone: the captured set is the rendered page —
     * body copy, menu labels, the <title> and the meta description — not just
     * the post content.
     *
     * Throttled twice over: capture_home_strings() only enqueues when the home
     * copy actually changed, and this fetch itself runs at most once an hour.
     */
    public function capture_home_for_connector(): void {
        if ( ! $this->is_active() || get_transient( 'transleti_premium_home_fetch' ) ) {
            return;
        }
        // Short throttle first, so a fetch that dies (timeout, fatal) cannot be
        // retried on the very next cron minute. It is extended to the full hour
        // only once the page has proved to be a real, complete home.
        set_transient( 'transleti_premium_home_fetch', 1, 5 * MINUTE_IN_SECONDS );

        $url      = home_url( '/' );
        $response = wp_remote_get( $url, [
            'timeout'    => 20,
            'redirection' => 3,
            'sslverify'  => false,
            // Identify ourselves so the crawl is attributable in access logs, and
            // so caching layers can be told apart from real visitors.
            'user-agent' => 'Transleti-Premium/' . TRANSLETI_VERSION . '; ' . home_url( '/' ),
            'headers'    => [ 'X-Transleti-Crawl' => '1' ],
        ] );

        if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) !== 200 ) {
            return;
        }
        $html = (string) wp_remote_retrieve_body( $response );
        if ( '' === $html ) {
            return;
        }

        $render  = new Transleti_Translation_Render( $this->settings );
        $strings = $render->extract_source_strings( $html );

        // Do not pay for a snapshot of a home that was not really there. Right
        // after activation (or during a cache warm-up, a maintenance screen or a
        // half-built page) the fetch can come back with almost nothing. Capturing
        // that would burn one of the month's batches on a handful of strings AND
        // store its hash, so the real home would look "already captured".
        //
        // Bailing out without extending the throttle means the next cron minute
        // tries again, and the home is captured properly as soon as it is up.
        if ( count( $strings ) < self::MIN_HOME_STRINGS || $this->looks_like_holding_page( $html ) ) {
            transleti_log( '[Transleti-Premium] Home fetch looked incomplete (' . count( $strings ) . ' strings) — not capturing yet.' );
            return;
        }

        set_transient( 'transleti_premium_home_fetch', 1, HOUR_IN_SECONDS );
        $this->capture_home_strings( $strings );
    }

    /**
     * Is this our own "translation in progress" page, or a maintenance screen,
     * rather than the site's real home? Those render fine and would otherwise
     * pass the string-count check on a wordy template.
     */
    private function looks_like_holding_page( string $html ): bool {
        foreach ( [ 'transleti-503', 'transleti_503', 'translation in progress', 'briefly unavailable for scheduled maintenance' ] as $marker ) {
            if ( stripos( $html, $marker ) !== false ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Push one finished premium string into the active connector's own storage.
     *
     * Interception in Transleti_Engine_Adapter only covers strings the connector
     * has NOT translated yet — once WPML/TranslatePress holds a translation it
     * never asks the engine again. So a home string that LibreTranslate reached
     * first would keep its weaker version forever (this is exactly how the home
     * <title> ended up as "Casa - Transleti"). Standalone solves it by overwriting
     * the dictionary row; each connector gets the equivalent here.
     *
     * @param string $lang    LibreTranslate code of the target language.
     * @param string $original Source string.
     * @param string $text    Premium translation.
     * @param array  $touched Collects languages that changed (by reference).
     */
    private function push_premium_to_connector( string $lang, string $original, string $text, array &$touched ): void {
        $detector = Transleti_Mode::detector();

        if ( $detector->is_translatepress() ) {
            if ( $this->push_premium_to_trp( $lang, $original, $text ) ) {
                $touched[ $lang ] = true;
            }
            return;
        }

        // WPML and Polylang both store translations as duplicated posts and menu
        // items, not as per-string rows, so there is nothing to overwrite one
        // string at a time. Note the language instead and, once the batch is
        // written, ask them to re-translate the home — which routes back through
        // the adapter and now gets the premium text.
        if ( $detector->is_wpml() || $detector->is_polylang() ) {
            $touched[ $lang ] = true;
        }
    }

    /**
     * Overwrite a TranslatePress dictionary row with the premium translation.
     *
     * Existing rows only. A missing row is left alone on purpose: TranslatePress
     * links rows to trp_original_strings via original_id, and a row inserted
     * without that link is not served. Those strings are covered by the adapter
     * instead, which hands TranslatePress the premium text the first time it asks
     * and lets it create a properly linked row.
     *
     * @return bool True if at least one row was updated.
     */
    private function push_premium_to_trp( string $lang, string $original, string $text ): bool {
        global $wpdb;

        $settings = get_option( 'trp_settings', [] );
        $default  = (string) ( $settings['default-language'] ?? '' );
        $targets  = (array) ( $settings['translation-languages'] ?? [] );
        if ( '' === $default ) {
            return false;
        }

        $detector = Transleti_Mode::detector();
        $updated  = false;

        foreach ( $targets as $locale ) {
            if ( $locale === $default || $detector->locale_to_libretranslate_code( $locale ) !== $lang ) {
                continue;
            }

            $table = $wpdb->prefix . 'trp_dictionary_' . strtolower( $default ) . '_' . strtolower( $locale );
            // Table name is built from TranslatePress's own configured locales, not
            // from user input, and a table name cannot be a prepared placeholder.
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
            if ( (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
                continue;
            }
            // status 2 = machine translated, the value TranslatePress itself writes.
            // Keeping it means the string still behaves like any other automatic
            // translation (editable, re-translatable) — we only improve the text.
            $rows = $wpdb->query( $wpdb->prepare(
                "UPDATE `{$table}` SET translated = %s, status = 2 WHERE original = %s AND translated <> %s",
                $text, $original, $text
            ) );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
            if ( $rows > 0 ) {
                $updated = true;
            }
        }

        return $updated;
    }

    /**
     * Follow-up work after a connector batch has been written.
     *
     * TranslatePress needs its per-language caches dropped so visitors stop being
     * served the previous text. WPML needs the home page flagged for
     * re-translation and its menu labels refreshed, since neither is stored as
     * individual strings.
     *
     * @param string[] $langs LibreTranslate codes that received premium text.
     */
    private function after_connector_premium( array $langs ): void {
        $detector = Transleti_Mode::detector();

        if ( $detector->is_translatepress() ) {
            // TranslatePress caches rendered translations; without this the old
            // text keeps being served until the cache expires on its own.
            if ( function_exists( 'trp_clear_trp_cache' ) ) {
                trp_clear_trp_cache();
            }
            wp_cache_flush();
            return;
        }

        if ( $detector->is_wpml() ) {
            $this->flag_wpml_home_for_retranslation();
            $this->refresh_wpml_menu_labels( $langs );
            return;
        }

        if ( $detector->is_polylang() ) {
            $this->flag_polylang_home_for_retranslation();
        }
    }

    /**
     * Ask the Polylang connector to redo the home now that premium text exists.
     *
     * Marking the source stale is all that is needed: the batch translator's
     * re-translation phase picks it up on the next tick and runs it back through
     * Transleti_Engine_Adapter, which now serves the premium strings for the
     * home, its SEO fields and the menu labels that came from it.
     */
    private function flag_polylang_home_for_retranslation(): void {
        if ( ! function_exists( 'pll_get_post_translations' ) ) {
            return;
        }
        $front = (int) get_option( 'page_on_front' );
        if ( ! $front ) {
            return;
        }
        update_post_meta( $front, '_transleti_pll_stale', 1 );
        // The re-translation phase is gated by a content hash; clearing it makes
        // the home eligible again without the owner having to edit the page.
        delete_post_meta( $front, Transleti_Polylang_Translator::SOURCE_HASH_META );

        // Menus are rebuilt from the source labels, so dropping the stored
        // per-language mapping makes the next tick regenerate them with the
        // premium wording instead of leaving the first-pass text in place.
        $options = get_option( 'polylang', [] );
        if ( isset( $options['nav_menus'] ) ) {
            unset( $options['nav_menus'] );
            update_option( 'polylang', $options );
        }
    }

    /**
     * Mark the front page's WPML translations as needing an update, so the
     * connector's re-translation phase rebuilds them through the adapter — which
     * now serves the premium text for the home's strings, title and SEO fields.
     */
    private function flag_wpml_home_for_retranslation(): void {
        global $wpdb;

        $front_id = (int) get_option( 'page_on_front' );
        if ( ! $front_id ) {
            return;
        }

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
        $trid = apply_filters( 'wpml_element_trid', null, $front_id, 'post_' . get_post_type( $front_id ) );
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
        $source = apply_filters( 'wpml_default_language', null );
        if ( ! $trid || ! $source ) {
            return;
        }

        $ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT translation_id FROM {$wpdb->prefix}icl_translations
             WHERE trid = %d AND language_code != %s AND source_language_code IS NOT NULL",
            $trid,
            $source
        ) );

        foreach ( (array) $ids as $translation_id ) {
            $exists = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT rid FROM {$wpdb->prefix}icl_translation_status WHERE translation_id = %d",
                (int) $translation_id
            ) );
            if ( $exists ) {
                $wpdb->update(
                    $wpdb->prefix . 'icl_translation_status',
                    [ 'needs_update' => 1 ],
                    [ 'translation_id' => (int) $translation_id ],
                    [ '%d' ],
                    [ '%d' ]
                );
            }
        }

        // The re-translation phase is gated by a content hash; clearing it makes
        // the home eligible again without having to edit the page.
        delete_post_meta( $front_id, '_transleti_content_md5' );
    }

    /**
     * Rewrite the labels of already-translated WPML menus with the premium text.
     *
     * WPML translates a menu once and never revisits it, so the labels would keep
     * whatever LibreTranslate produced. Source and translated menus hold their
     * items in the same order (the connector duplicates them one by one), so the
     * source label of each translated item is its counterpart at the same
     * position. Anything that does not line up is skipped rather than guessed.
     *
     * @param string[] $langs LibreTranslate codes that received premium text.
     */
    private function refresh_wpml_menu_labels( array $langs ): void {
        if ( ! function_exists( 'wp_get_nav_menu_items' ) ) {
            return;
        }

        $detector = Transleti_Mode::detector();
        $menu_ids = array_filter( array_map( 'intval', (array) get_nav_menu_locations() ) );
        $menu_ids = array_values( array_unique( $menu_ids ) );
        if ( empty( $menu_ids ) ) {
            return;
        }

        foreach ( (array) $detector->get_target_languages() as $locale ) {
            $code = (string) $detector->locale_to_libretranslate_code( $locale );
            if ( ! in_array( $code, $langs, true ) ) {
                continue;
            }
            $map = $this->get_premium_map( $code );
            if ( empty( $map ) ) {
                continue;
            }
            // WPML identifies languages by its own code, not by the WP locale.
            $wpml_code = $this->wpml_code_for_locale( $locale );

            foreach ( $menu_ids as $menu_id ) {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
                $translated_menu = apply_filters( 'wpml_object_id', $menu_id, 'nav_menu', false, $wpml_code );
                if ( ! $translated_menu || (int) $translated_menu === (int) $menu_id ) {
                    continue;
                }

                $source_items = wp_get_nav_menu_items( $menu_id, [ 'update_post_term_cache' => false ] );
                $target_items = wp_get_nav_menu_items( (int) $translated_menu, [ 'update_post_term_cache' => false ] );
                if ( empty( $source_items ) || empty( $target_items )
                    || count( $source_items ) !== count( $target_items ) ) {
                    continue; // Structures differ — do not guess which label is which.
                }

                foreach ( $source_items as $i => $source_item ) {
                    $label = trim( (string) $source_item->title );
                    if ( '' === $label || ! isset( $map[ $label ] ) ) {
                        continue;
                    }
                    $target_item = $target_items[ $i ];
                    if ( (string) $target_item->title === $map[ $label ] ) {
                        continue;
                    }
                    wp_update_post( [
                        'ID'         => (int) $target_item->ID,
                        'post_title' => $map[ $label ],
                    ] );
                }
            }
        }
    }

    /** WPML language code for a WP locale (WPML keys everything by code, not locale). */
    private function wpml_code_for_locale( string $locale ): string {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
        $languages = apply_filters( 'wpml_active_languages', null, [ 'skip_missing' => 0 ] );
        if ( is_array( $languages ) ) {
            foreach ( $languages as $code => $lang ) {
                if ( isset( $lang['default_locale'] ) && $lang['default_locale'] === $locale ) {
                    return (string) $code;
                }
            }
        }
        return strtolower( substr( $locale, 0, 2 ) );
    }

    /**
     * Premium translations ready for a language, as [ original => translated ].
     *
     * Used by Transleti_Engine_Adapter to serve premium text instead of calling
     * LibreTranslate. Cached per request: the adapter is called many times during
     * one cron run and the set is small (a home page's worth of strings).
     *
     * @param string $lang LibreTranslate code (as passed to the adapter).
     */
    public function get_premium_map( string $lang ): array {
        $lang = strtolower( trim( $lang ) );
        if ( '' === $lang ) {
            return [];
        }
        if ( isset( self::$map_cache[ $lang ] ) ) {
            return self::$map_cache[ $lang ];
        }

        global $wpdb;
        // $this->table is an internal, fixed name; values are bound via $wpdb->prepare.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT original, translated FROM `{$this->table}`
             WHERE lang = %s AND status = %d AND translated IS NOT NULL AND translated <> ''",
            $lang, self::ST_DONE
        ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter

        $map = [];
        foreach ( (array) $rows as $row ) {
            $map[ (string) $row->original ] = (string) $row->translated;
        }

        self::$map_cache[ $lang ] = $map;
        return $map;
    }
}
