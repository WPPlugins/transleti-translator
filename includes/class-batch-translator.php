<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Automatic batch translator — crawls published content and translates via LibreTranslate.
 *
 * Uses WP-Cron to process pages in the background. Tracks progress per language.
 * Respects human-reviewed translations (never overwrites status=2).
 */
class Transleti_Batch_Translator {

    private array $settings;

    private const CRON_HOOK        = 'transleti_batch_translate';
    private const BATCH_SIZE       = 3;      // Pages per cron run (crawl is expensive)
    private const GETTEXT_BATCH_SIZE = 100;  // Pending gettext strings per lang per iteration. Phase A fires all langs in parallel (curl_multi), so wall time ≈ max single-lang call, not sum.
    private const GETTEXT_MAX_ATTEMPTS = 3;  // After N failed cron attempts, mark a gettext row LT_FAILED so the cursor advances and stops re-trying untranslatable strings (brand names, mixed-script tokens, etc.).
    private const CRAWL_TIMEOUT    = 90;     // Max seconds per page crawl
    private const OPTION_PROGRESS  = 'transleti_batch_progress';
    private const OPTION_ENABLED   = 'transleti_batch_enabled';
    private const CRON_API_URL     = 'https://api.transleti.com/v1/cron';
    private const CRON_TOKEN_OPT   = 'transleti_cron_token';
    private const MEMORY_SAFE_RATIO = 0.85;  // Stop once usage passes this share of memory_limit. Must be a RATIO, never a fixed MB headroom — see is_memory_exhausted().
    private const TIME_BUDGET_RATIO = 0.7;   // Share of the real execution limit a tick may spend, leaving room to persist progress before PHP is killed.
    private const TIME_BUDGET_MIN   = 5;     // Floor: below this a tick can't complete a single unit of work.
    private const TIME_BUDGET_MAX   = 50;    // Ceiling: cron fires every minute, never plan past that.
    private const MAINTENANCE_EVERY = 600;   // Seconds between self-heal / backfill passes — see run_maintenance().
    private const MAINTENANCE_THROTTLE = 'transleti_maintenance_throttle';
    private const ADMIN_STRINGS_MIN_TRACKING   = 2 * DAY_IN_SECONDS; // Evidence must have had time to accumulate before "never seen" means anything.
    private const ADMIN_STRINGS_MIN_SEEN_RATIO = 0.4;                // A crawl must have marked a real share of the table, or "unseen" just means "not reached yet".
    private const ADMIN_STRINGS_SAMPLE         = 12;                 // Examples shown before the admin confirms.
    private const BLOCKED_FAILURE_THRESHOLD = 3; // Consecutive failed translation attempts before flipping `_transleti_blocked_since_{sk}` — gives transient LT errors room to self-resolve before the admin sees a notice.
    private const SEO_MAX_ATTEMPTS = 10;         // Hard ceiling: after this many failed SEO/body attempts for a lang, stop retrying forever — accept whatever translated, keep the rest as source (untranslatable, e.g. brand-only/malformed titles) and finalize the post so it leaves the "blocked >1h" queue. Mirrors the dictionary's LT_FAILED ceiling.
    private const FOREIGN_DETECT_LIMIT = 120;    // Max LT /detect calls per cron run for the foreign-original gate (results cached, so this only bounds first-sight strings).
    private const FOREIGN_CONF_MIN     = 90.0;   // Min /detect confidence to reject an original as non-source. Short legit strings score low and are kept; only high-confidence foreign text is rejected. Matches the #137 cleanup threshold.

    /** @var array<string,array{l:string,c:float}>|null Per-run cache of /detect results, keyed by md5(original). Loaded once by reject_foreign_originals(). */
    private ?array $detect_cache = null;

    /**
     * Seconds this cron tick may spend working.
     *
     * Call AFTER attempting set_time_limit(), because the point is to find out
     * whether that attempt actually took effect: re-reading the ini value is
     * the only reliable way to tell. Many hosts disable set_time_limit() or cap
     * it, and under PHP-FPM the process can also be killed by
     * request_terminate_timeout, which PHP cannot see at all — hence the ratio,
     * which leaves headroom to persist progress before the axe falls.
     *
     * A fixed budget was the bug this replaces: it assumed 50s on every host,
     * so a site limited to 30s was killed mid-pass, every pass, and never
     * reached the code that saves progress.
     */
    private function get_time_budget(): int {
        $limit = (int) ini_get( 'max_execution_time' );

        // 0 means "no limit" (typical under WP-CLI / some CLI cron setups).
        if ( $limit <= 0 ) {
            return self::TIME_BUDGET_MAX;
        }

        $budget = (int) floor( $limit * self::TIME_BUDGET_RATIO );

        return max( self::TIME_BUDGET_MIN, min( self::TIME_BUDGET_MAX, $budget ) );
    }

    /**
     * Self-heal and backfill passes, rate-limited to one run per
     * MAINTENANCE_EVERY seconds.
     *
     * The gate/purge calls stay grouped with the propagation calls on purpose:
     * rejecting bad originals must happen before anything copies them across
     * languages. Because the whole group is throttled together, that ordering
     * still holds — propagation never runs in a tick where the gate didn't.
     * The cost of throttling is only latency: pollution captured just after a
     * pass waits for the next one instead of being cleaned within the minute,
     * and it cannot be amplified while it waits.
     */
    private function run_maintenance( array $lang_keys, $languages ): void {
        if ( get_transient( self::MAINTENANCE_THROTTLE ) ) {
            return;
        }
        set_transient( self::MAINTENANCE_THROTTLE, 1, self::MAINTENANCE_EVERY );

        // Deterministic self-heal: delete "originals" that are dominated by a
        // writing system foreign to the source language (cross-language
        // pollution captured from a native theme/plugin render). Unlike the
        // /detect gate below it needs no network call, covers EVERY status
        // (incl. premium/human that the gate deliberately leaves alone) and
        // both stores, and — by requiring the foreign script to OUTWEIGH the
        // Latin letters — it never removes legitimate mixed labels such as
        // "Beijing / 北京". Idempotent and per-table capped.
        $this->purge_foreign_dominant_originals();

        // Foreign-original gate: reject any dictionary "original" that is
        // really target-language text a theme/plugin rendered natively (see
        // reject_foreign_originals). Runs FIRST so the rejected rows are gone
        // before propagation below could amplify them and before Phase A2
        // could translate them into garbage.
        $this->reject_foreign_originals( $lang_keys, $languages );

        // Phase 0: self-heal gettext imbalance. flush_pending_originals()
        // inserts each render-time string into every CURRENTLY ACTIVE lang,
        // so a language added later (e.g. nl_NL after months of traffic)
        // misses the backlog. This pass tops up lagging tables from the
        // union of all known originals — fully autonomous, no page visits
        // required. Idempotent: when balanced, all checks pass and we exit
        // immediately on row-count parity.
        $this->normalize_exhausted_gettext_rows( $lang_keys, $languages );
        $this->sync_gettext_across_langs( $lang_keys, $languages );

        // Same autonomous backfill for the dictionary store, so low-traffic
        // locales stop stalling below 100% waiting for render-time discovery.
        // Phase 0 inserts are deliberately NOT credited as "translated": they
        // are pending rows that Phase A will translate on the next pass.
        $this->sync_dict_across_langs( $lang_keys, $languages );
    }

    /**
     * Check if memory is nearly exhausted.
     */
    private function is_memory_exhausted(): bool {
        $memory_limit = ini_get( 'memory_limit' );
        if ( empty( $memory_limit ) || $memory_limit === '-1' ) {
            return false; // No limit set
        }

        $memory_usage       = memory_get_usage( true );
        $memory_limit_bytes = $this->parse_memory_limit( $memory_limit );
        if ( $memory_limit_bytes <= 0 ) {
            return false; // Unparseable — don't block the batch on a guess.
        }

        // Headroom must be a SHARE of the limit, never a fixed number of MB.
        // This used to subtract a flat 128 MB, which on a 128M host — the most
        // common shared-hosting value — put the threshold at exactly 0 bytes.
        // memory_get_usage() is above 0 from the first line of the request, so
        // this returned true on every call and run_batch() aborted before doing
        // any work at all: the batch never translated a single string, and the
        // site owner saw a progress bar frozen at 0% forever.
        $threshold = (int) ( $memory_limit_bytes * self::MEMORY_SAFE_RATIO );

        return $memory_usage > $threshold;
    }

    /**
     * Parse memory limit string to bytes.
     */
    private function parse_memory_limit( string $limit ): int {
        $unit = strtolower( substr( $limit, -1 ) );
        $value = (int) substr( $limit, 0, -1 );

        switch ( $unit ) {
            case 'g':
                $value *= 1024;
                // fall through
            case 'm':
                $value *= 1024;
                // fall through
            case 'k':
                $value *= 1024;
        }

        return $value;
    }

    public function __construct( array $settings ) {
        // Defensive: a missing/empty default_language leaves the source
        // language null, which fatals the translation engine (TypeError,
        // "source_lang must be string, null given") on every cron tick and
        // silently halts all translation. en_US is the plugin's documented
        // default source language.
        if ( empty( $settings['default_language'] ) ) {
            $settings['default_language'] = 'en_US';
        }
        $this->settings = $settings;
    }

    /**
     * Register hooks.
     */
    public function register_hooks(): void {
        // Cron execution
        add_action( self::CRON_HOOK, [ $this, 'run_batch' ] );

        // Warm the month-name list here, on `init`, and never from inside the
        // render. Building it means switching locale once per installed language,
        // and doing that in the middle of the output buffer would fight with the
        // locale the render has forced. On `init` nothing has been rendered yet.
        // It costs one request a week; the rest read the cached list.
        add_action( 'init', [ __CLASS__, 'warm_date_words' ], 5 );

        // Invalidate stale translation hashes whenever a post is saved so the
        // cron picks up edited content automatically (no need to visit the page).
        add_action( 'save_post', [ $this, 'invalidate_stale_hashes_on_save' ], 30, 2 );
        add_action( 'edit_attachment', [ $this, 'invalidate_stale_hashes_on_attachment' ] );

        // Admin AJAX controls
        add_action( 'wp_ajax_transleti_batch_start', [ $this, 'ajax_start' ] );
        add_action( 'wp_ajax_transleti_batch_stop', [ $this, 'ajax_stop' ] );
        add_action( 'wp_ajax_transleti_batch_reset', [ $this, 'ajax_reset' ] );
        add_action( 'wp_ajax_transleti_batch_status', [ $this, 'ajax_status' ] );
        add_action( 'wp_ajax_transleti_check_cron_status', [ $this, 'ajax_cron_status' ] );
        add_action( 'wp_ajax_transleti_empty_language', [ $this, 'ajax_empty_language' ] );
        add_action( 'wp_ajax_transleti_admin_strings_report', [ $this, 'ajax_admin_strings_report' ] );
        add_action( 'wp_ajax_transleti_admin_strings_remove', [ $this, 'ajax_admin_strings_remove' ] );

        // Register custom cron interval FIRST (must be before wp_schedule_event)
        add_filter( 'cron_schedules', [ $this, 'add_cron_interval' ] );

        // Schedule cron if enabled
        if ( get_option( self::OPTION_ENABLED, false ) ) {
            if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
                wp_schedule_event( time(), 'every_minute', self::CRON_HOOK );
            }
        }
    }

    /**
     * Add 1-minute cron interval.
     */
    public function add_cron_interval( array $schedules ): array {
        $schedules['every_minute'] = [
            'interval' => 60,
            'display'  => __( 'Every Minute', 'transleti-translator' ),
        ];
        return $schedules;
    }

    /**
     * Invalidate stale content hashes when a post is saved.
     *
     * The cron's get_posts_needing_any_lang() finds posts MISSING a hash but
     * does not detect posts whose hash is stale. By deleting any stored hash
     * that no longer matches the current md5(content+title), the next cron tick
     * picks up the edited post automatically — no need to visit it first.
     */
    public function invalidate_stale_hashes_on_save( int $post_id, $post ): void {
        if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
            return;
        }
        if ( ! $post instanceof \WP_Post ) {
            $post = get_post( $post_id );
        }
        if ( ! $post || $post->post_status !== 'publish' ) {
            return;
        }
        if ( ! in_array( $post->post_type, $this->get_translatable_post_types(), true ) ) {
            return;
        }

        $core      = Transleti_Core::get_instance();
        $languages = $core->get_component( 'languages' );
        if ( ! $languages ) {
            return;
        }

        $default_lang     = $this->settings['default_language'] ?? '';
        $secondary_langs  = array_filter(
            $this->settings['translation_languages'] ?? [],
            fn( $lang ) => $lang !== $default_lang
        );
        if ( empty( $secondary_langs ) ) {
            return;
        }

        $current_hash = md5( $post->post_content . $post->post_title );

        foreach ( $secondary_langs as $lang ) {
            $hash_key = '_transleti_content_hash_' . $languages->get_storage_key( $lang );
            $stored   = get_post_meta( $post_id, $hash_key, true );
            if ( $stored && $stored !== $current_hash ) {
                delete_post_meta( $post_id, $hash_key );
            }
        }
    }

    /**
     * Invalidate hashes when an attachment (e.g. an image alt text or caption)
     * is edited. Attachments are not in get_translatable_post_types() but their
     * captions/descriptions can appear in posts, so any change should reset
     * the dependent posts. Cheapest to just clear all hashes for the attachment
     * itself in case it ever becomes translatable.
     */
    public function invalidate_stale_hashes_on_attachment( int $post_id ): void {
        $post = get_post( $post_id );
        if ( $post ) {
            $this->invalidate_stale_hashes_on_save( $post_id, $post );
        }
    }

    // ========================================================================
    // Core batch logic
    // ========================================================================

    /**
     * Run a single batch translation cycle.
     * Called by WP-Cron every minute when enabled.
     *
     * Simple approach: For each language, find posts without that language's hash
     * and translate them. Process BATCH_SIZE posts per run.
     */
    public function run_batch(): void {
        // Safety: Check memory usage before proceeding
        if ( $this->is_memory_exhausted() ) {
            $this->save_progress( [ 'status' => 'idle', 'last_run' => time(), 'error' => 'Memory limit reached' ] );
            return;
        }

        if ( ! get_option( self::OPTION_ENABLED, false ) ) {
            return;
        }

        // Check MT is configured (actual translation happens on the crawled page request)
        if ( empty( $this->settings['machine_translation'] ) || $this->settings['machine_translation'] !== 'yes' ) {
            return;
        }

        // Lock to prevent concurrent crawl runs
        if ( get_transient( 'transleti_batch_lock' ) ) {
            return;
        }
        set_transient( 'transleti_batch_lock', time(), 5 * MINUTE_IN_SECONDS );

        // Give ourselves room to run a full 50-second budget below without PHP
        // killing us at the default 30s execution cap.
        if ( function_exists( 'set_time_limit' ) ) {
            // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged
            @set_time_limit( 120 );
        }

        // Safety net: if a hanging cURL call to LT (or any other fatal) kills
        // PHP before we reach the normal save_progress + delete_transient at
        // the end of this function, the lock would stay for its 5-min TTL and
        // last_run would never advance — the monitor would flag "batch_stalled"
        // every minute. This shutdown handler nudges last_run forward and
        // releases the lock so the next cron tick can try a fresh batch.
        register_shutdown_function( function () {
            $err = error_get_last();
            if ( $err && in_array( $err['type'], [ E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ], true ) ) {
                $progress             = get_option( self::OPTION_PROGRESS, [] );
                $progress['last_run'] = time();
                $progress['status']   = 'running';
                update_option( self::OPTION_PROGRESS, $progress, false );
                delete_transient( 'transleti_batch_lock' );
            }
        } );

        $core      = Transleti_Core::get_instance();
        $query     = $core->get_component( 'query' );
        $languages = $core->get_component( 'languages' );

        $progress = $this->get_progress();
        $secondary_langs = array_filter(
            $this->settings['translation_languages'],
            fn( $lang ) => $lang !== $this->settings['default_language']
        );

        if ( empty( $secondary_langs ) ) {
            return;
        }

        $lang_keys = array_values( $secondary_langs );

        // Keep pushing work while the cron tick has budget. WP-Cron runs in a
        // spawned request separate from user traffic, so spending most of the
        // 60s interval keeps the Redis queue fed instead of idling. The budget
        // comes from the host's real execution limit, not a fixed number — see
        // get_time_budget().
        $deadline = time() + $this->get_time_budget();

        // Detect if languages changed - reset to first language
        $saved_langs = $progress['languages'] ?? [];
        $current_langs_str = implode(',', $lang_keys);
        if ( $saved_langs !== $current_langs_str ) {
            $progress = [
                'status'              => 'running',
                'lang_index'          => 0,
                'post_index'          => 0,
                'posts_translated'    => 0,
                'strings_translated'  => 0,
                'started_at'         => time(),
                'last_run'           => time(),
                'completed'          => false,
                'languages'          => $current_langs_str,
            ];
            $this->save_progress( $progress );
        }

        // Main work loop — keeps pushing work to LibreTranslate until we run
        // out of budget or memory. Each iteration services every language's
        // gettext queue and crawls BATCH_SIZE posts for the currently rotated
        // language, then advances the rotation.
        $did_any_work = false;
        // Track post IDs attempted in this cron tick so the candidate query
        // advances the cursor instead of returning the same head-of-queue
        // posts every iteration. Without this, a single lang failure on the
        // first 3 posts blocks the rest of the queue forever (the failing
        // lang keeps the posts in the "needs work" set, the ID-ASC ordering
        // keeps re-selecting them, and posts further down never get a turn).
        $attempted_ids = [];

        // Bail rather than fatal if the standalone components are missing — the
        // connector modes (WPML / Polylang / TranslatePress) have their own
        // batch classes and do not register these. An uncaught error here would
        // kill the cron tick silently, which is the failure mode this release
        // exists to remove.
        if ( ! $query || ! $languages ) {
            return;
        }

        // Make sure every language has its tables before any phase touches them.
        // Once per tick: these are CREATE TABLE IF NOT EXISTS round trips, and
        // repeating them on every loop iteration bought nothing.
        foreach ( $lang_keys as $lk ) {
            $lk_iso = $languages->get_iso_code( $lk );
            if ( ! $lk_iso ) {
                continue;
            }
            // Pass full locale so normalize_lang_code() creates es_ar for es_AR
            $query->ensure_table( $lk );
            Transleti_Activator::create_gettext_table( $lk );
        }

        // Self-heal and backfill, throttled and OUTSIDE the work loop.
        //
        // These passes used to run at the top of every loop iteration, ahead of
        // any actual translating. They scan every dictionary and gettext table
        // for every language, so on a site with several languages and a large
        // backlog they could consume the entire tick — the run was killed before
        // reaching Phase A, every single time, and not one string was ever
        // translated. Running them once per tick, and only every few minutes,
        // leaves the budget to the phases that do the visible work.
        $this->run_maintenance( $lang_keys, $languages );

        while ( time() < $deadline ) {
            if ( $this->is_memory_exhausted() ) {
                break;
            }

            // Phase A: pending gettext for EVERY secondary language, fired in
            // parallel via curl_multi. The LT proxy's Redis workers pick the
            // requests up concurrently, so total wall time ≈ max single-lang
            // call instead of sum-of-langs.
            $phase_a_total = $this->process_pending_gettext_all_langs( $lang_keys, $languages );
            if ( $phase_a_total > 0 ) {
                $progress['strings_translated'] = ( $progress['strings_translated'] ?? 0 ) + $phase_a_total;
            }

            // Phase A2: drain pending dictionary rows. The render-time output
            // buffer discovers strings (page <title>, widget text, footer text,
            // cookie banner) and registers them as NOT_TRANSLATED, but post
            // crawling (Phase B) does not cover them — they only exist in the
            // rendered HTML. Translate each language's pending queue here.
            $phase_a2_total = $this->process_pending_dict_all_langs( $lang_keys, $languages );
            if ( $phase_a2_total > 0 ) {
                $progress['strings_translated'] = ( $progress['strings_translated'] ?? 0 ) + $phase_a2_total;
            }

            // Phase B: take BATCH_SIZE posts and translate to ALL pending
            // languages in parallel via curl_multi. Scales linearly in posts
            // (not posts × langs) — critical for new installs with many langs.
            $posts_to_translate = $this->get_posts_needing_any_lang( $lang_keys, $languages, $attempted_ids );
            $phase_b_count = 0;
            if ( ! empty( $posts_to_translate ) ) {
                $posts_to_translate = array_slice( $posts_to_translate, 0, self::BATCH_SIZE );
                foreach ( $posts_to_translate as $post ) {
                    if ( time() >= $deadline ) {
                        break;
                    }
                    $attempted_ids[] = (int) $post->ID;
                    $finalized = $this->crawl_post_all_languages( $post, $lang_keys, $languages, $query );
                    foreach ( $finalized as $sk => $new_strings ) {
                        $progress['posts_translated']   = ( $progress['posts_translated'] ?? 0 ) + 1;
                        $progress['strings_translated'] = ( $progress['strings_translated'] ?? 0 ) + $new_strings;
                        $phase_b_count++;
                    }
                }
            }

            if ( $phase_a_total > 0 || $phase_a2_total > 0 || $phase_b_count > 0 ) {
                $did_any_work = true;
            } else {
                // Nothing to do anywhere this pass — don't spin; exit and let
                // the next cron tick try again in ~1 minute.
                break;
            }

            // Persist progress mid-loop so the UI updates in real time.
            $progress['status']   = 'running';
            $progress['last_run'] = time();
            $this->save_progress( $progress );
        }

        $progress['status']   = 'running';
        $progress['last_run'] = time();
        $this->save_progress( $progress );

        // Cleanup pass: copy parent translations onto orphan segments so they
        // stop being retried by the cron and disappear from the stuck-strings
        // notice. Rate-limited (1h) because it scans every dictionary table —
        // running it every tick would do redundant full-table work.
        if ( ! get_transient( 'transleti_orphan_cleanup_throttle' ) ) {
            set_transient( 'transleti_orphan_cleanup_throttle', 1, HOUR_IN_SECONDS );
            $this->cleanup_orphan_segments( $lang_keys, $languages );
        }

        delete_transient( 'transleti_batch_lock' );
    }

    /**
     * Find stuck dictionary rows (status=0, empty translation) whose `original`
     * is contained verbatim inside another row in the same table that already
     * has a translation. The orphan segment doesn't render alone — the parent
     * block carries the rendered text — so the editor cannot save it and the
     * cron keeps retrying it forever. Mark it as machine-translated with the
     * source text echoed back: that stops the retry loop without putting a
     * misleading translation in place (copying the parent translation would map
     * a short address to a whole legal paragraph in CSV exports).
     *
     * Bounded per call (200 rows / language) to keep the cron tick cheap.
     * Subsequent ticks finish the queue.
     *
     * @param array              $lang_keys  Configured secondary languages (locales).
     * @param Transleti_Languages $languages Languages component for storage_key lookups.
     */
    private function cleanup_orphan_segments( array $lang_keys, $languages ): void {
        global $wpdb;
        $per_lang_cap = 200;
        $min_len      = 10; // Substring shorter than this matches too aggressively.

        foreach ( $lang_keys as $locale ) {
            $sk = $languages ? $languages->get_storage_key( $locale ) : '';
            if ( $sk === '' || ! preg_match( '/^[a-z0-9_]+$/', $sk ) ) {
                continue;
            }
            $table = $wpdb->prefix . 'transleti_dictionary_' . $sk;

            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
            if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
                continue;
            }

            $stuck_rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT id, original FROM `{$table}`
                 WHERE status = 0
                   AND ( translated IS NULL OR translated = '' )
                   AND CHAR_LENGTH(original) >= %d
                 ORDER BY id ASC
                 LIMIT %d",
                $min_len,
                $per_lang_cap
            ) );
            if ( empty( $stuck_rows ) ) {
                continue;
            }

            $parent_rows = $wpdb->get_results(
                "SELECT original, translated FROM `{$table}`
                 WHERE translated IS NOT NULL AND translated <> ''
                 LIMIT 5000"
            );
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
            if ( empty( $parent_rows ) ) {
                continue;
            }

            foreach ( $stuck_rows as $stuck ) {
                $needle    = (string) $stuck->original;
                $needle_len = strlen( $needle );
                if ( $needle_len < $min_len ) {
                    continue;
                }
                $has_parent = false;
                foreach ( $parent_rows as $p ) {
                    if ( $p->original === $needle ) {
                        continue;
                    }
                    if ( strlen( $p->original ) > $needle_len
                         && strpos( $p->original, $needle ) !== false ) {
                        $has_parent = true;
                        break;
                    }
                }
                if ( ! $has_parent ) {
                    continue;
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $wpdb->update(
                    $table,
                    [
                        'translated' => $needle, // Echo source — see cleanup_orphan_segments() docblock.
                        'status'     => 1,        // MACHINE_TRANSLATED — exits the stuck queue.
                    ],
                    [ 'id' => (int) $stuck->id ],
                    [ '%s', '%d' ],
                    [ '%d' ]
                );
            }
        }
    }

    /**
     * Get posts that don't have a translation hash for the given language.
     * Uses storage_key (not iso) so regional variants (es_ar) have independent
     * hashes from base language (es).
     */
    private function get_posts_without_hash( string $storage_key ): array {
        global $wpdb;

        $hash_key   = '_transleti_content_hash_' . $storage_key;
        $post_types = $this->get_translatable_post_types();

        if ( empty( $post_types ) ) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($post_types), '%s'));
        $params = array_merge($post_types, [$hash_key, self::BATCH_SIZE * 3]);
        // Built with %s/%d placeholders bound below; tables are core $wpdb->posts/$wpdb->postmeta.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $post_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
             WHERE p.post_status = 'publish'
             AND p.post_type IN ({$placeholders})
             AND p.ID NOT IN (
                 SELECT post_id FROM {$wpdb->postmeta}
                 WHERE meta_key = %s
             )
             ORDER BY p.ID ASC
             LIMIT %d",
            ...$params
        ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

        if ( empty( $post_ids ) ) {
            return [];
        }

        $posts = [];
        foreach ( $post_ids as $post_id ) {
            $post = get_post($post_id);
            if ( $post ) {
                $posts[] = $post;
            }
        }

        return $posts;
    }

    /**
     * Fetch pending gettext rows for a language (status=0, translated='').
     * Kept as a helper so the parallel path below can reuse it.
     *
     * @return array{0: array, 1: array} [ $rows, $row_by_original ]
     */
    /**
     * Resolve rows from the owning plugin's own translation catalogue.
     *
     * Returns the rows that still need the engine. Stored as HUMAN_REVIEWED so a
     * later machine pass cannot overwrite an official translation with a guess.
     *
     * The locale is switched ONCE for the batch and restored immediately: leaving
     * it switched would render the rest of the request in the target language.
     */
    private function resolve_from_official_catalogues( string $table, string $iso, array $rows ): array {
        global $wpdb;

        if ( empty( $rows ) || ! function_exists( 'switch_to_locale' ) ) {
            return $rows;
        }

        $locale = $this->locale_for_iso( $iso );

        if ( '' === $locale || ! switch_to_locale( $locale ) ) {
            return $rows;
        }

        $resolved = [];

        foreach ( $rows as $row ) {
            if ( empty( $row->domain ) ) {
                continue;
            }

            // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText, WordPress.WP.I18n.NonSingularStringLiteralDomain -- text and domain come from the captured string, by design.
            $official = __( (string) $row->original, (string) $row->domain );

            // With no catalogue entry, __() returns its input unchanged.
            if ( $official === $row->original || '' === $official ) {
                continue;
            }

            $resolved[ (int) $row->id ] = $official;
        }

        restore_previous_locale();

        if ( empty( $resolved ) ) {
            return $rows;
        }

        // Direct write by design: these are the plugin's own translation tables,
        // not core data, and there is no caching layer in front of them.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        foreach ( $resolved as $id => $text ) {
            $wpdb->update(
                $table,
                [ 'translated' => $text, 'status' => Transleti_Query::HUMAN_REVIEWED, 'attempts' => 0 ],
                [ 'id' => $id ],
                [ '%s', '%d', '%d' ],
                [ '%d' ]
            );
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        $pending = [];

        foreach ( $rows as $row ) {
            if ( ! isset( $resolved[ (int) $row->id ] ) ) {
                $pending[] = $row;
            }
        }

        return $pending;
    }

    /**
     * Full locale for a language ISO code, or '' when unknown.
     *
     * The tables are keyed by ISO ("pt") but switch_to_locale() needs the full
     * locale, and the mapping is site-specific: one site serves "pt" as pt_PT and
     * another as pt_BR. Resolved through the site's own language list, not guessed.
     */
    private function locale_for_iso( string $iso ): string {
        $core      = Transleti_Core::get_instance();
        $languages = $core ? $core->get_component( 'languages' ) : null;

        if ( ! $languages || ! method_exists( $languages, 'get_iso_code' ) ) {
            return '';
        }

        foreach ( (array) ( $this->settings['translation_languages'] ?? [] ) as $locale ) {
            if ( (string) $languages->get_iso_code( $locale ) === $iso ) {
                return (string) $locale;
            }
        }

        return '';
    }

    private function fetch_pending_gettext_rows( string $iso ): array {
        global $wpdb;

        $table = $wpdb->prefix . 'transleti_gettext_' . sanitize_key( $iso );
        // $table built from $wpdb->prefix + sanitize_key($iso); existence check.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
            return [ [], [] ];
        }

        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, original, domain, attempts FROM `{$table}`
             WHERE status = %d AND attempts < %d AND (translated IS NULL OR translated = '')
             ORDER BY id ASC
             LIMIT %d",
            Transleti_Query::NOT_TRANSLATED,
            self::GETTEXT_MAX_ATTEMPTS,
            self::GETTEXT_BATCH_SIZE
        ) );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

        if ( empty( $rows ) ) {
            return [ [], [] ];
        }

        // Pre-filter: rows whose original is a date, URL or pure-number/symbol
        // never translate. Auto-resolve them in-place (translated = original,
        // status = MACHINE_TRANSLATED) so they exit the pending queue and the
        // LT batch is not wasted on them.
        $skip_ids = [];
        $remaining = [];
        foreach ( $rows as $row ) {
            if ( self::is_skippable_pattern( (string) $row->original ) ) {
                $skip_ids[] = (int) $row->id;
            } else {
                $remaining[] = $row;
            }
        }
        if ( ! empty( $skip_ids ) ) {
            $ids_csv = implode( ',', array_map( 'intval', $skip_ids ) );
            // $table built above from $wpdb->prefix + sanitize_key($iso); $ids_csv is intval-cast.
            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->query( $wpdb->prepare(
                "UPDATE `{$table}` SET translated = original, status = %d, attempts = 0 WHERE id IN ({$ids_csv})",
                Transleti_Query::MACHINE_TRANSLATED
            ) );
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        }

        // Second pre-filter: whatever the owning plugin already translates.
        //
        // Every captured string carries its text domain, so the plugin that owns
        // it can be asked directly — WooCommerce, HivePress and most others ship
        // .mo files written by human translators. Sending "Cart" to a machine
        // when WooCommerce already has "Carrito" on disk costs an API call and
        // returns a worse answer. Measured on a live site: 769 strings across
        // twelve languages resolved this way, free and instantly.
        $remaining = $this->resolve_from_official_catalogues( $table, $iso, $remaining );
        if ( empty( $remaining ) ) {
            return [ [], [] ];
        }

        $row_by_original = [];
        foreach ( $remaining as $row ) {
            $row_by_original[ $row->original ][] = $row;
        }
        return [ $remaining, $row_by_original ];
    }

    /**
     * Decide whether a string can never be meaningfully translated and should
     * be stored as-is (translated = original). Caught patterns:
     *   - empty / whitespace only
     *   - no letters at all (pure numbers, symbols, codes)
     *   - RFC 822 / ISO 8601 / YYYY-MM-DD date or timestamp
     *   - bare http(s) URL
     */
    public static function is_skippable_pattern( string $s ): bool {
        $s = trim( $s );
        if ( $s === '' ) {
            return true;
        }
        if ( ! preg_match( '/\p{L}/u', $s ) ) {
            return true;
        }
        // RFC 822: "Sun, 31 May 2026 00:41:07 +0000"
        if ( preg_match( '/^[A-Z][a-z]{2},\s+\d{1,2}\s+[A-Z][a-z]{2,}\s+\d{4}\s+\d{1,2}:\d{2}(:\d{2})?\s+[+\-]\d{4}$/', $s ) ) {
            return true;
        }
        // ISO 8601: "2026-05-31T00:41:07Z" or "...+00:00"
        if ( preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+\-]\d{2}:?\d{2})?$/', $s ) ) {
            return true;
        }
        // Date-only: 2026-05-31
        if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $s ) ) {
            return true;
        }
        // Bare URL
        if ( preg_match( '/^https?:\/\/\S+$/i', $s ) ) {
            return true;
        }
        // JWT auth token — always starts with "eyJ" (base64 of '{"') and is made
        // of dot-separated base64url segments. These appear on account/API pages
        // (e.g. the user's API key) and must never be sent to the engine.
        if ( preg_match( '/^eyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+(\.[A-Za-z0-9_-]*)?$/', $s ) ) {
            return true;
        }
        // Opaque machine token: a single whitespace-free blob from the
        // base64/base64url alphabet, long and mixing letters with digits — API
        // keys, signatures, session/intent IDs. Guarded against real words by
        // requiring no spaces, ASCII-only, a digit, and a length ordinary words
        // do not reach. Non-Latin text (Arabic, CJK…) never matches the ASCII
        // class, so it is never skipped here.
        if ( strlen( $s ) >= 16
            && ! preg_match( '/\s/', $s )
            && preg_match( '/^[A-Za-z0-9_\-+\/=]+$/', $s )
            && preg_match( '/\d/', $s )
            && preg_match( '/[A-Za-z]/', $s )
        ) {
            return true;
        }
        // Hex digest / key fragment (MD5/SHA, short tokens like "f12bc5d518"):
        // pure hex, 8+ chars, with at least one digit so all-letter words
        // (e.g. "facade", "deadbeef") are left translatable.
        if ( preg_match( '/^[0-9a-fA-F]{8,}$/', $s ) && preg_match( '/\d/', $s ) ) {
            return true;
        }
        return false;
    }

    /**
     * Sweep orphan gettext rows where attempts hit the cap but status was
     * never flipped to LT_FAILED. Legacy data from earlier plugin versions
     * (before the CASE-WHEN status flip in bump_gettext_attempts) can sit at
     * attempts=MAX with status=0, which excludes them from the pending query
     * (attempts<MAX) but also from "resolved" stats (status!=3) — pegging the
     * progress bar below 100% with no path forward.
     */
    private function normalize_exhausted_gettext_rows( array $lang_keys, $languages ): void {
        global $wpdb;
        foreach ( $lang_keys as $lang ) {
            $sk = $languages->get_storage_key( $lang );
            if ( ! $sk ) {
                continue;
            }
            foreach ( [ 'gettext', 'dictionary' ] as $kind ) {
                $table = $wpdb->prefix . 'transleti_' . $kind . '_' . sanitize_key( $sk );
                // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
                    continue;
                }
                $wpdb->query( $wpdb->prepare(
                    "UPDATE `{$table}` SET status = %d WHERE status = %d AND attempts >= %d",
                    Transleti_Query::LT_FAILED,
                    Transleti_Query::NOT_TRANSLATED,
                    self::GETTEXT_MAX_ATTEMPTS
                ) );
                // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            }
        }
    }

    /**
     * Top up under-populated gettext tables from the union of all langs'
     * originals. Self-healing: when a new language is added after the site
     * has been live, it starts with an empty gettext table because
     * flush_pending_originals() only writes to languages that were active at
     * render time. This sync runs at the start of every cron tick and brings
     * lagging tables up to parity — no page visits required.
     *
     * Cheap when balanced: row-count parity check exits in 1 query/lang.
     * Heavier on first run after adding a lang (one full DISTINCT scan), but
     * idempotent thereafter.
     *
     * @return int Total rows inserted across all langs.
     */
    private function sync_gettext_across_langs( array $lang_keys, $languages ): int {
        global $wpdb;
        if ( empty( $lang_keys ) ) {
            return 0;
        }

        // Collect storage_keys + per-lang row counts. Skip langs whose table
        // doesn't exist yet (safety; ensure_table runs above this in run_batch).
        $tables = [];
        $counts = [];
        foreach ( $lang_keys as $lang ) {
            $sk = $languages->get_storage_key( $lang );
            if ( ! $sk ) {
                continue;
            }
            $table = $wpdb->prefix . 'transleti_gettext_' . sanitize_key( $sk );
            // $table built from $wpdb->prefix + sanitize_key($sk).
            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
                continue;
            }
            $tables[ $sk ] = $table;
            $counts[ $sk ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        }

        if ( count( $tables ) < 2 ) {
            return 0;
        }

        // If all langs have identical row counts, assume balanced and exit.
        $max = max( $counts );
        $min = min( $counts );
        if ( $max === $min ) {
            return 0;
        }

        // Find the union of (original, domain) across all tables. Done with
        // one UNION query for efficiency — DBs handle DISTINCT internally.
        $union_parts = [];
        foreach ( $tables as $table ) {
            $union_parts[] = "SELECT original, domain FROM `{$table}`";
        }
        $union_sql = "SELECT DISTINCT original, domain FROM ( " . implode( ' UNION ALL ', $union_parts ) . " ) AS u";
        // Table names come from internal get_translation_tables(); no user input. Cache N/A on rolling backfill.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $all_originals = $wpdb->get_results( $union_sql );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        if ( empty( $all_originals ) ) {
            return 0;
        }

        // Build a stable lookup key for each (original, domain) pair so we
        // can detect missing rows in each lang via in-memory diff.
        $union_index = [];
        foreach ( $all_originals as $row ) {
            $key = md5( $row->original . '||' . ( $row->domain ?? '' ) );
            $union_index[ $key ] = $row;
        }

        $total_inserted = 0;
        foreach ( $tables as $sk => $table ) {
            // Skip langs already at the union size.
            if ( $counts[ $sk ] >= count( $union_index ) ) {
                continue;
            }

            // Find what's already in this lang.
            // $table is from internal $tables map (built from $wpdb->prefix + sanitize_key()).
            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $existing_rows = $wpdb->get_results( "SELECT original, domain FROM `{$table}`" );
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $existing_keys = [];
            foreach ( $existing_rows as $r ) {
                $existing_keys[ md5( $r->original . '||' . ( $r->domain ?? '' ) ) ] = true;
            }

            // Compute missing rows.
            $missing = [];
            foreach ( $union_index as $key => $row ) {
                if ( ! isset( $existing_keys[ $key ] ) ) {
                    $missing[] = $row;
                }
            }
            if ( empty( $missing ) ) {
                continue;
            }

            // Bulk insert as NOT_TRANSLATED. Phase A will pick them up on the
            // next iteration of this cron tick (and subsequent ticks).
            $chunks = array_chunk( $missing, 500 );
            foreach ( $chunks as $chunk ) {
                $values = [];
                foreach ( $chunk as $row ) {
                    $values[] = $wpdb->prepare(
                        '(%s, %s, %s, %d)',
                        $row->original,
                        '',
                        $row->domain ?? '',
                        Transleti_Query::NOT_TRANSLATED
                    );
                }
                // Each $values entry produced by $wpdb->prepare() above. Table from internal config. Cache N/A on bulk insert.
                // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $wpdb->query(
                    "INSERT INTO `{$table}` (original, translated, domain, status) VALUES " . implode( ',', $values )
                );
                // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                $total_inserted += count( $chunk );
            }
        }

        return $total_inserted;
    }

    /**
     * Cross-language propagation for the DICTIONARY store — the render-discovered
     * counterpart of sync_gettext_across_langs().
     *
     * Dictionary strings (page <title>, widget/footer/menu text, cookie banners)
     * are registered per-language ONLY when a page is rendered in that language.
     * A low-traffic locale therefore never discovers strings that busier locales
     * already know, so it stalls below 100% with English fallbacks. This pass
     * tops up every lagging dictionary from the union of strings already known
     * to OTHER languages — fully autonomous, no page visits required — so Phase
     * A2 then translates them everywhere.
     *
     * Two safeguards that gettext doesn't need (gettext originals always come
     * from __()/_e() in the source language, but dictionary strings come from
     * rendered HTML which can occasionally contain already-translated text, e.g.
     * a theme that swaps in a per-language native menu):
     *   1. Only propagate originals confirmed in >= 2 languages. A one-off
     *      foreign capture lives in a single locale and is never amplified.
     *   2. Skip dates/URLs/symbol-only originals via is_skippable_pattern().
     *
     * Throttled to once per 10 minutes: it scans every dictionary table, and
     * newly-discovered strings do not need faster propagation than that.
     *
     * @return int Rows inserted across all languages.
     */
    /**
     * Foreign-original gate — root fix for cross-language dictionary pollution.
     *
     * The plugin forces WordPress's locale to the target language on translated
     * requests (see Transleti_Core::force_target_locale), so core/WooCommerce/
     * theme .mo files render UI strings ("Prices", "Skip to content", cart
     * notices) natively in that language. The render output buffer then captures
     * that already-translated text as a NEW source "original"; the batch tries to
     * translate it (producing garbage) and propagation amplifies it to every
     * language. The source-script guard catches non-Latin cases, but Latin-script
     * languages (tr/ro/vi/pl/hu/...) are invisible to it.
     *
     * This gate closes the hole. Before translation/propagation runs, it
     * language-detects the non-ASCII dictionary originals and marks the ones that
     * are NOT the source language (high confidence) FOREIGN_REJECTED across every
     * table, clearing their translation. Effects of the terminal state:
     *   - never translated (pending query is status=NOT_TRANSLATED),
     *   - never propagated (sync selects translated <> ''),
     *   - never served (empty translation → the theme's native string passes
     *     through, which is already correct for that locale),
     *   - never re-inserted (the existing row blocks the render buffer).
     *
     * It scans NOT_TRANSLATED, MACHINE_TRANSLATED and LT_FAILED rows so garbage
     * that leaked in before this gate existed also self-heals; HUMAN_REVIEWED and
     * PREMIUM rows are never touched. Detection results are cached persistently
     * (each distinct string detected once), and calls are capped per run, so cost
     * converges to near zero. Off the render hot path; no-ops (fails safe) when
     * detection is unavailable. Runs first in the batch loop.
     *
     * @return int Rows marked FOREIGN_REJECTED this run.
     */
    private function reject_foreign_originals( array $lang_keys, $languages ): int {
        $mt = Transleti_Core::get_instance()->get_component( 'machine_translator' );
        if ( ! $mt || ! method_exists( $mt, 'detect' ) || ! $mt->can_detect() ) {
            return 0;
        }
        $src_iso = $this->source_iso();
        if ( $src_iso === '' ) {
            return 0;
        }
        $tables = $this->all_dictionary_tables();
        if ( empty( $tables ) ) {
            return 0;
        }

        if ( $this->detect_cache === null ) {
            $cached             = get_option( 'transleti_detect_cache', [] );
            $this->detect_cache = is_array( $cached ) ? $cached : [];
        }

        global $wpdb;

        // 1) Distinct non-ASCII originals in translatable states. ASCII-only
        //    originals are assumed source-language and skip the detector.
        $states  = Transleti_Query::NOT_TRANSLATED . ',' . Transleti_Query::MACHINE_TRANSLATED . ',' . Transleti_Query::LT_FAILED;
        $seen    = [];
        foreach ( $tables as $t ) {
            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $rows = $wpdb->get_col( "SELECT DISTINCT original FROM `{$t}` WHERE status IN ({$states})" );
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            foreach ( $rows as $o ) {
                $o = (string) $o;
                if ( $o === '' || isset( $seen[ $o ] ) || self::original_is_ascii( $o ) ) {
                    continue;
                }
                $seen[ $o ] = true;
            }
        }
        if ( empty( $seen ) ) {
            return 0;
        }

        // 2) Detect uncached originals up to the per-run ceiling. Skippable
        //    patterns (dates/URLs/tokens) are cached as source (never rejected).
        $calls = 0;
        foreach ( array_keys( $seen ) as $o ) {
            $k = md5( $o );
            if ( isset( $this->detect_cache[ $k ] ) ) {
                continue;
            }
            if ( self::is_skippable_pattern( $o ) ) {
                $this->detect_cache[ $k ] = [ 'l' => $src_iso, 'c' => 0.0 ];
                continue;
            }
            if ( $calls >= self::FOREIGN_DETECT_LIMIT ) {
                break;
            }
            ++$calls;
            $d = $mt->detect( $o );
            if ( ! $d ) {
                continue; // transport error — retry next run, do not cache
            }
            $this->detect_cache[ $k ] = [ 'l' => $d['lang'], 'c' => $d['conf'] ];
        }

        // 3) Foreign set from the cache.
        $foreign = [];
        foreach ( array_keys( $seen ) as $o ) {
            if ( $this->is_foreign_original( $o ) ) {
                $foreign[] = $o;
            }
        }

        $this->save_detect_cache();

        if ( empty( $foreign ) ) {
            return 0;
        }

        // 4) Reject across all tables: terminal status + cleared translation so
        //    the native locale string shows and nothing re-inserts/serves it.
        //    HUMAN_REVIEWED(2)/PREMIUM(4)/already-rejected(9) are left untouched.
        $rejected = 0;
        foreach ( $tables as $t ) {
            foreach ( array_chunk( $foreign, 200 ) as $chunk ) {
                $ph = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
                // Table name is an internal dictionary table and the status list is
                // built from integer constants; the originals are bound via prepare().
                // disable/enable (not a single-line ignore) so every line of the
                // multi-line statement — including the interpolated identifiers and
                // the placeholder list — is covered.
                // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $sql = $wpdb->prepare(
                    "UPDATE `{$t}` SET status = " . Transleti_Query::FOREIGN_REJECTED . ", translated = ''"
                    . " WHERE status IN ({$states}) AND original IN ({$ph})",
                    $chunk
                );
                $rejected += (int) $wpdb->query( $sql );
                // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            }
        }
        return $rejected;
    }

    /**
     * Delete "originals" dominated by a writing system foreign to the source
     * language, across every dictionary AND gettext table and EVERY status.
     *
     * This is the deterministic companion to reject_foreign_originals(): it needs
     * no /detect call, so it can safely sweep premium/human rows (status 4/2) that
     * the confidence gate intentionally leaves untouched — which is exactly how
     * pollution that was already machine/premium-translated (e.g. a Chinese
     * "价格" sitting in the Italian store) escapes the gate. A row is removed only
     * when the foreign-script characters OUTWEIGH the Latin letters, so legitimate
     * mixed labels like "Beijing / 北京" (Latin-dominant) are always kept. A
     * per-table 40% cap guards against a misconfigured source language.
     *
     * @return int Rows deleted this run.
     */
    private function purge_foreign_dominant_originals(): int {
        if ( self::source_foreign_ranges() === '' ) {
            return 0; // Non-Latin/degenerate source — nothing is unambiguously foreign.
        }
        global $wpdb;
        $ranges       = self::source_foreign_ranges();
        $max_fraction = 0.40;
        $deleted      = 0;

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        foreach ( $this->all_translation_tables() as $table ) {
            $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
            if ( $total === 0 ) {
                continue;
            }
            // Pre-filter in SQL to the (small) set of rows carrying any foreign
            // glyph; make the dominant-script decision in PHP so it is exact and
            // identical on MariaDB / MySQL 5.7 / 8.
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT id, original FROM `{$table}` WHERE original REGEXP %s",
                '[' . $ranges . ']'
            ) );
            $ids = [];
            foreach ( (array) $rows as $r ) {
                if ( self::is_foreign_dominant( (string) $r->original ) ) {
                    $ids[] = (int) $r->id;
                }
            }
            if ( empty( $ids ) || count( $ids ) > (int) ceil( $total * $max_fraction ) ) {
                continue;
            }
            foreach ( array_chunk( $ids, 500 ) as $chunk ) {
                $ph       = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
                // Internal dictionary table; ids are bound as integers via prepare().
                // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $deleted += (int) $wpdb->query( $wpdb->prepare(
                    "DELETE FROM `{$table}` WHERE id IN ({$ph})",
                    $chunk
                ) );
                // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            }
        }
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

        return $deleted;
    }

    /**
     * True when a string's foreign-script characters outnumber its Latin letters,
     * i.e. the text is really foreign-language content rather than a source-
     * language label that merely embeds a few foreign glyphs. Deterministic and
     * side-effect free (used by purge_foreign_dominant_originals() and covered by
     * the test suite).
     */
    public static function is_foreign_dominant( string $text ): bool {
        $ranges = self::source_foreign_ranges();
        if ( $ranges === '' ) {
            return false;
        }
        $foreign = (int) preg_match_all( '/[' . $ranges . ']/u', $text );
        if ( $foreign === 0 ) {
            return false;
        }
        $latin = (int) preg_match_all( '/[A-Za-z]/', $text );
        return $foreign > $latin;
    }

    /** All per-language dictionary AND gettext tables (excludes _originals). */
    private function all_translation_tables(): array {
        global $wpdb;
        $out = [];
        foreach ( [ 'transleti_dictionary_', 'transleti_gettext_' ] as $base ) {
            $like = $wpdb->esc_like( $wpdb->prefix . $base ) . '%';
            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) );
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            foreach ( (array) $tables as $t ) {
                if ( substr( (string) $t, -10 ) !== '_originals' && strpos( (string) $t, 'zztest' ) === false ) {
                    $out[] = (string) $t;
                }
            }
        }
        return $out;
    }

    /** Source language ISO-639 code (e.g. 'en'), from settings. */
    private function source_iso(): string {
        return substr( (string) ( $this->settings['default_language'] ?? 'en_US' ), 0, 2 );
    }

    /** True when the string has no non-ASCII bytes. */
    private static function original_is_ascii( string $s ): bool {
        return preg_match( '/[^\x00-\x7F]/', $s ) !== 1;
    }

    /**
     * Whether a dictionary original has been detected (and cached) as a language
     * other than the source with high confidence. Used by the gate and as a
     * propagation guard so garbage that slipped the per-run cap never amplifies.
     */
    private function is_foreign_original( string $original ): bool {
        if ( $this->detect_cache === null ) {
            return false;
        }
        $c = $this->detect_cache[ md5( $original ) ] ?? null;
        return $c && $c['l'] !== $this->source_iso() && $c['c'] >= self::FOREIGN_CONF_MIN;
    }

    /** All per-language dictionary tables (excludes the _originals registry). */
    private function all_dictionary_tables(): array {
        global $wpdb;
        $like = $wpdb->esc_like( $wpdb->prefix . 'transleti_dictionary_' ) . '%';
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        return array_values( array_filter( (array) $tables, static function ( $t ) {
            return substr( (string) $t, -10 ) !== '_originals' && strpos( (string) $t, 'zztest' ) === false;
        } ) );
    }

    /** Persist the detection cache, bounded to the most recent ~8000 entries. */
    private function save_detect_cache(): void {
        if ( ! is_array( $this->detect_cache ) ) {
            return;
        }
        if ( count( $this->detect_cache ) > 8000 ) {
            $this->detect_cache = array_slice( $this->detect_cache, -8000, null, true );
        }
        update_option( 'transleti_detect_cache', $this->detect_cache, false );
    }

    private function sync_dict_across_langs( array $lang_keys, $languages ): int {
        global $wpdb;
        if ( empty( $lang_keys ) ) {
            return 0;
        }

        // Throttle — this is the only gate; once past it we won't rescan for 10
        // minutes regardless of which branch returns.
        $last = (int) get_option( 'transleti_last_dict_sync', 0 );
        if ( time() - $last < 10 * MINUTE_IN_SECONDS ) {
            return 0;
        }
        update_option( 'transleti_last_dict_sync', time(), false );

        // Collect storage_keys + per-lang row counts.
        $tables = [];
        $counts = [];
        foreach ( $lang_keys as $lang ) {
            $sk = $languages->get_storage_key( $lang );
            if ( ! $sk ) {
                continue;
            }
            $table = $wpdb->prefix . 'transleti_dictionary_' . sanitize_key( $sk );
            // $table built from $wpdb->prefix + sanitize_key($sk).
            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
                continue;
            }
            $tables[ $sk ] = $table;
            $counts[ $sk ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        }

        if ( count( $tables ) < 2 ) {
            return 0;
        }
        // Fully balanced — nothing to do.
        if ( max( $counts ) === min( $counts ) ) {
            return 0;
        }

        // Build the set of originals that are PROVEN-TRANSLATABLE SOURCE: at
        // least one language has translated them into something that differs
        // from the source. This is the key pollution filter — a genuine English
        // string ("Smart Re-translation") gets distinct translations across
        // languages, whereas foreign text that leaked into the `original` column
        // (e.g. a theme's per-language native menu label like "Fiyatları", or
        // "Accueil") is never translated into anything different. Brand names
        // ("API", "TransLeti") are also excluded here, but those render on every
        // page and self-discover per-language anyway, so we lose nothing.
        $source_keys = [];
        foreach ( $tables as $table ) {
            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $rows = $wpdb->get_col( "SELECT DISTINCT original FROM `{$table}` WHERE translated <> '' AND BINARY translated <> BINARY original" );
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            foreach ( $rows as $o ) {
                $source_keys[ md5( $o ) ] = true;
            }
        }
        if ( empty( $source_keys ) ) {
            return 0;
        }

        // Confirmed source set: originals present in >= 2 languages. One UNION
        // ALL + GROUP BY HAVING gives the per-original language count.
        $union_parts = [];
        foreach ( $tables as $table ) {
            $union_parts[] = "SELECT original FROM `{$table}`";
        }
        // Table names come from internal storage keys (SHOW TABLES result); no user input.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $confirmed = $wpdb->get_col(
            "SELECT original FROM ( " . implode( ' UNION ALL ', $union_parts ) . " ) AS u GROUP BY original HAVING COUNT(*) >= 2"
        );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        if ( empty( $confirmed ) ) {
            return 0;
        }

        // Keep only confirmed originals that are proven-translatable source and
        // not a date/URL/symbol pattern.
        $union_index = [];
        foreach ( $confirmed as $original ) {
            $key = md5( $original );
            if ( ! isset( $source_keys[ $key ] ) ) {
                continue;
            }
            if ( self::is_skippable_pattern( (string) $original ) ) {
                continue;
            }
            // Never amplify a foreign-script original across languages, even if
            // one leaked into a table before the capture guard existed.
            if ( ! self::text_matches_source_script( (string) $original ) ) {
                continue;
            }
            // Latin-script foreign text (tr/ro/vi/...) is invisible to the
            // script guard; block anything the detect gate flagged as foreign so
            // garbage that slipped this run's detect cap never amplifies.
            if ( $this->is_foreign_original( (string) $original ) ) {
                continue;
            }
            $union_index[ $key ] = $original;
        }
        if ( empty( $union_index ) ) {
            return 0;
        }

        $total_inserted = 0;
        foreach ( $tables as $sk => $table ) {
            // $table from internal $tables map (built from sanitize_key()).
            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $existing      = $wpdb->get_col( "SELECT original FROM `{$table}`" );
            $existing_keys = [];
            foreach ( $existing as $o ) {
                $existing_keys[ md5( $o ) ] = true;
            }

            $missing = [];
            foreach ( $union_index as $key => $original ) {
                if ( ! isset( $existing_keys[ $key ] ) ) {
                    $missing[] = $original;
                }
            }
            if ( empty( $missing ) ) {
                continue;
            }

            // Bulk insert as NOT_TRANSLATED; Phase A2 translates them next pass.
            foreach ( array_chunk( $missing, 500 ) as $chunk ) {
                $values = [];
                foreach ( $chunk as $original ) {
                    $values[] = $wpdb->prepare( '(%s, %s, %d)', $original, '', Transleti_Query::NOT_TRANSLATED );
                }
                $wpdb->query(
                    "INSERT INTO `{$table}` (original, translated, status) VALUES " . implode( ',', $values )
                );
                $total_inserted += count( $chunk );
            }
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        }

        return $total_inserted;
    }

    /**
     * Save a translations map ([ original => translated ]) into a language's
     * gettext table. Returns number of rows updated.
     *
     * Rows whose original was NOT returned by LT (dropped by quality guards in
     * translate_multi_lang: script-check, DNT, hallucination, placeholder
     * count) get their `attempts` counter incremented. When attempts reach
     * GETTEXT_MAX_ATTEMPTS the row is promoted to LT_FAILED so the cursor
     * advances past it on the next tick — otherwise the same untranslatable
     * head-of-queue (brand names, mixed-script tokens) would be retried
     * forever and starve newly-discovered strings further down the queue.
     */
    private function save_gettext_translations( string $iso, array $row_by_original, array $translations, ?array $responded = null ): int {
        global $wpdb;
        $table = $wpdb->prefix . 'transleti_gettext_' . sanitize_key( $iso );
        $count = 0;
        foreach ( $translations as $original => $translated ) {
            if ( empty( $translated ) || ! isset( $row_by_original[ $original ] ) ) {
                continue;
            }
            foreach ( $row_by_original[ $original ] as $row ) {
                // Custom plugin table; $wpdb->update handles escaping.
                // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $wpdb->update(
                    $table,
                    [
                        'translated' => $translated,
                        'status'     => Transleti_Query::MACHINE_TRANSLATED,
                        'attempts'   => 0,
                    ],
                    [ 'id' => $row->id ],
                    [ '%s', '%d', '%d' ],
                    [ '%d' ]
                );
                // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                $count++;
            }
        }

        // Penalize originals that LT did not return a usable translation for
        // (dropped by guards). Bump attempts; once at MAX, mark LT_FAILED so
        // the next fetch skips them.
        $failed_ids = [];
        foreach ( $row_by_original as $original => $row_list ) {
            if ( isset( $translations[ $original ] ) && ! empty( $translations[ $original ] ) ) {
                continue;
            }
            // Skip rows LT never answered (request timeout / 5xx): they are
            // absent from $responded. Retry next tick instead of advancing them
            // toward a permanent LT_FAILED on a transient outage.
            if ( $responded !== null && ! isset( $responded[ $original ] ) ) {
                continue;
            }
            foreach ( $row_list as $row ) {
                $failed_ids[] = (int) $row->id;
            }
        }
        if ( ! empty( $failed_ids ) ) {
            $this->bump_gettext_attempts( $table, $failed_ids );
        }
        return $count;
    }

    /**
     * Increment `attempts` for the given gettext row IDs. Rows reaching
     * GETTEXT_MAX_ATTEMPTS get status=LT_FAILED in the same UPDATE so the
     * pending-query (status=0 AND attempts<MAX) filters them out.
     */
    private function bump_gettext_attempts( string $table, array $row_ids ): void {
        global $wpdb;
        if ( empty( $row_ids ) ) {
            return;
        }
        $ids_csv = implode( ',', array_map( 'intval', $row_ids ) );
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query( $wpdb->prepare(
            "UPDATE `{$table}`
             SET attempts = attempts + 1,
                 status = CASE WHEN attempts + 1 >= %d THEN %d ELSE status END
             WHERE id IN ({$ids_csv})",
            self::GETTEXT_MAX_ATTEMPTS,
            Transleti_Query::LT_FAILED
        ) );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    /**
     * Process pending gettext for EVERY secondary language in a single
     * parallel batch (curl_multi). The LibreTranslate proxy has a Redis
     * queue with N workers, so firing one HTTP request per language at the
     * same time lets them be serviced concurrently instead of serially —
     * ~5× faster than the sequential per-lang loop.
     *
     * @param array  $lang_keys     Secondary language locales
     * @param object $languages     Transleti_Languages
     * @return int  Total strings translated across all languages
     */
    private function process_pending_gettext_all_langs( array $lang_keys, $languages ): int {
        $mt = Transleti_Core::get_instance()->get_component( 'machine_translator' );
        if ( ! $mt || ! $mt->is_available() || empty( $lang_keys ) ) {
            return 0;
        }

        // 1. Collect rows per language.
        $plan            = []; // [ lang_locale => [ 'iso' => .., 'row_by_original' => .. ] ]
        $strings_by_lang = []; // [ lang_locale => [ originals ] ]
        foreach ( $lang_keys as $lk ) {
            // Use storage_key (not iso) so regional variants get their own
            // gettext table: es_AR→es_ar, pt_BR→pt_br. iso would collapse them.
            $iso = $languages->get_storage_key( $lk );
            if ( ! $iso ) {
                continue;
            }
            [ $rows, $row_by_original ] = $this->fetch_pending_gettext_rows( $iso );
            if ( empty( $rows ) ) {
                continue;
            }
            $plan[ $lk ]            = [ 'iso' => $iso, 'row_by_original' => $row_by_original ];
            $strings_by_lang[ $lk ] = array_keys( $row_by_original );
        }

        if ( empty( $strings_by_lang ) ) {
            return 0;
        }

        // 2. Fire all langs in parallel. $responded records which originals LT
        //    actually answered, so a transient outage never burns an attempt.
        $responded = [];
        $multi     = $mt->translate_multi_lang( $strings_by_lang, $this->settings['default_language'], $responded );

        // 3. Save per lang. Pass through even when $multi[$lk] is empty —
        // save_gettext_translations bumps `attempts` on rows that LT dropped
        // (guards rejected every string) so the queue cursor advances instead
        // of looping on the same untranslatable head forever — but only for
        // rows LT actually responded for (see $responded).
        $total = 0;
        foreach ( $plan as $lk => $info ) {
            $translations = $multi[ $lk ] ?? [];
            $total += $this->save_gettext_translations( $info['iso'], $info['row_by_original'], $translations, $responded[ $lk ] ?? [] );
        }

        return $total;
    }

    /**
     * Drain pending rows from the main dictionary tables (wp_transleti_dictionary_{iso})
     * for every secondary language in parallel. These rows originate from the
     * render-time output buffer, which discovers strings (page <title>, widgets,
     * footer text, cookie banners) that the post crawler does not see.
     *
     * @param array  $lang_keys Secondary language locales
     * @param object $languages Transleti_Languages
     * @return int   Total strings translated across all languages
     */
    private function process_pending_dict_all_langs( array $lang_keys, $languages ): int {
        $mt    = Transleti_Core::get_instance()->get_component( 'machine_translator' );
        $query = Transleti_Core::get_instance()->get_component( 'query' );
        if ( ! $mt || ! $mt->is_available() || empty( $lang_keys ) || ! $query ) {
            return 0;
        }

        // 1. Collect pending rows per language.
        // Use $lk (full locale like 'es_AR') as storage key so regional
        // variants get their own table instead of colliding with the base lang.
        $plan            = []; // [ lang_locale => [ 'storage_key' => .., 'rows_by_original' => [orig => [row, ...]] ] ]
        $strings_by_lang = []; // [ lang_locale => [ originals ] ]
        foreach ( $lang_keys as $lk ) {
            $lk_iso = $languages->get_iso_code( $lk );
            if ( ! $lk_iso ) {
                continue;
            }
            // get_pending_dict_rows expects the storage key (locale for regional variants)
            $rows = $query->get_pending_dict_rows( $lk, 50 );
            if ( empty( $rows ) ) {
                continue;
            }
            // Pre-filter dates/URLs/symbol-only originals — auto-resolve so we
            // don't burn an LT call on strings that have no meaningful target.
            $skip_ids = [];
            $rows_by_original = [];
            foreach ( $rows as $row ) {
                if ( self::is_skippable_pattern( (string) $row->original ) ) {
                    $skip_ids[] = (int) $row->id;
                    continue;
                }
                $rows_by_original[ $row->original ][] = $row;
            }
            if ( ! empty( $skip_ids ) ) {
                foreach ( $skip_ids as $rid ) {
                    $orig_row = null;
                    foreach ( $rows as $r ) {
                        if ( (int) $r->id === $rid ) { $orig_row = $r; break; }
                    }
                    if ( $orig_row ) {
                        $query->update_translation( $rid, (string) $orig_row->original, Transleti_Query::MACHINE_TRANSLATED, $lk );
                    }
                }
            }
            if ( empty( $rows_by_original ) ) {
                continue;
            }
            $plan[ $lk ]            = [ 'storage_key' => $lk, 'rows_by_original' => $rows_by_original ];
            $strings_by_lang[ $lk ] = array_keys( $rows_by_original );
        }

        if ( empty( $strings_by_lang ) ) {
            return 0;
        }

        // 2. Fire all langs in parallel via curl_multi. $responded records which
        //    originals LT actually answered, so a transient outage (timeout/5xx)
        //    never burns an attempt toward LT_FAILED.
        $responded = [];
        $multi     = $mt->translate_multi_lang( $strings_by_lang, $this->settings['default_language'], $responded );

        // 3. Save per lang and bump attempts on rows LT did not translate.
        $total = 0;
        foreach ( $plan as $lk => $info ) {
            $translated_originals = [];
            if ( ! empty( $multi[ $lk ] ) ) {
                foreach ( $multi[ $lk ] as $original => $translated ) {
                    if ( $translated === '' || $translated === null || ! isset( $info['rows_by_original'][ $original ] ) ) {
                        continue;
                    }
                    foreach ( $info['rows_by_original'][ $original ] as $row ) {
                        if ( $query->update_translation( (int) $row->id, (string) $translated, Transleti_Query::MACHINE_TRANSLATED, $info['storage_key'] ) ) {
                            $total++;
                        }
                    }
                    $translated_originals[ $original ] = true;
                }
            }
            // Originals LT silently dropped (script-check, hallucination,
            // placeholder mismatch, empty echo) — bump their attempts counter.
            // After DICT_MAX_ATTEMPTS strikes the row flips to LT_FAILED and
            // the queue moves on to newly-discovered strings further down.
            $failed_ids = [];
            foreach ( $info['rows_by_original'] as $orig => $rows ) {
                if ( isset( $translated_originals[ $orig ] ) ) {
                    continue;
                }
                // Only penalize strings LT actually responded for. Rows absent
                // from $responded mean the request itself failed (timeout/5xx) —
                // leave them pending for a clean retry instead of marching them
                // toward a permanent LT_FAILED on a transient outage.
                if ( ! isset( $responded[ $lk ][ $orig ] ) ) {
                    continue;
                }
                foreach ( $rows as $r ) {
                    $failed_ids[] = (int) $r->id;
                }
            }
            if ( ! empty( $failed_ids ) ) {
                $sk = $languages->get_storage_key( $lk );
                if ( $sk ) {
                    global $wpdb;
                    $table = $wpdb->prefix . 'transleti_dictionary_' . sanitize_key( $sk );
                    $this->bump_dict_attempts( $table, $failed_ids );
                }
            }
        }

        return $total;
    }

    /**
     * Increment `attempts` for the given dictionary row IDs. Rows reaching
     * DICT_MAX_ATTEMPTS get status=LT_FAILED in the same UPDATE so the
     * pending-query (status=0 AND attempts<MAX) filters them out — matches
     * the gettext bump logic. DICT_MAX_ATTEMPTS reuses GETTEXT_MAX_ATTEMPTS
     * because both queues face the same untranslatable patterns.
     */
    private function bump_dict_attempts( string $table, array $row_ids ): void {
        global $wpdb;
        if ( empty( $row_ids ) ) {
            return;
        }
        $ids_csv = implode( ',', array_map( 'intval', $row_ids ) );
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query( $wpdb->prepare(
            "UPDATE `{$table}`
             SET attempts = attempts + 1,
                 status = CASE WHEN attempts + 1 >= %d THEN %d ELSE status END
             WHERE id IN ({$ids_csv})",
            self::GETTEXT_MAX_ATTEMPTS,
            Transleti_Query::LT_FAILED
        ) );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    /**
     * Translate pending gettext originals (status=0, translated='') for a
     * single language. Kept for direct callers; the batch loop uses the
     * parallel path above.
     */
    private function process_pending_gettext( string $iso, string $lang_locale ): int {
        list( $rows, $row_by_original ) = $this->fetch_pending_gettext_rows( $iso );
        if ( empty( $rows ) ) {
            return 0;
        }

        $mt = Transleti_Core::get_instance()->get_component( 'machine_translator' );
        if ( ! $mt || ! $mt->is_available() ) {
            return 0;
        }

        $originals = array_keys( $row_by_original );
        $translations = $mt->translate(
            $originals,
            $lang_locale,
            $this->settings['default_language']
        );

        if ( empty( $translations ) ) {
            return 0;
        }

        return $this->save_gettext_translations( $iso, $row_by_original, $translations );
    }

    /**
     * Translate a post's strings DIRECTLY via LibreTranslate (no self-crawl).
     *
     * Extracts title + excerpt + SEO meta + rendered post_content text/attr
     * nodes, sends them to LT in batches, stores them in transleti_dictionary_{iso}.
     * Only if title AND description translate successfully do we set the
     * _transleti_content_hash_{iso} meta — that meta is what the SEO Gate checks
     * to decide whether to serve the page or return 503, so we must never
     * flip it to "ready" unless the SEO-critical fields are actually done.
     *
     * Runs entirely server-side; no wp_remote_get to the translated URL, so
     * we don't depend on translate_page doing on-the-fly work (which we've
     * disabled to protect against bot timeouts under queue load).
     */
    private function crawl_post_for_language(
        \WP_Post $post,
        string $iso,
        string $storage_key,
        string $lang_locale,
        Transleti_Query $query
    ): int {
        $mt = Transleti_Core::get_instance()->get_component( 'machine_translator' );
        if ( ! $mt || ! $mt->is_available() ) {
            return 0;
        }

        // Use storage_key for hash so regional variants (es_ar) get independent
        // hashes from base language (es). Prevents es_ES processing from
        // blocking es_AR crawl.
        $hash_key = '_transleti_content_hash_' . $storage_key;

        // Template CPTs (gp_elements, wp_block, elementor_library) render
        // through hooks/shortcodes into other pages. They have no standalone
        // public URL, so the SEO gate never applies — we can crawl body text
        // freely without worrying about serving English meta tags.
        $is_template_cpt = in_array(
            $post->post_type,
            [ 'gp_elements', 'wp_block', 'elementor_library' ],
            true
        );

        // 1. Extract the SEO-critical pair first — title + description.
        $title       = trim( (string) $post->post_title );
        $description = $this->get_seo_description( $post );

        $seo_strings = [];
        if ( ! $is_template_cpt && $title !== '' ) {
            $seo_strings['title'] = $title;
        }
        if ( ! $is_template_cpt && $description !== '' ) {
            $seo_strings['desc'] = $description;
        }
        // Proactively pull the page's REAL rendered SEO strings (composite
        // <title>, og:title, meta description) so they translate and gate the
        // hash BEFORE any visit. See fetch_rendered_seo_strings().
        if ( ! $is_template_cpt ) {
            $__ri = 0;
            foreach ( $this->fetch_rendered_seo_strings( $post ) as $rs ) {
                if ( ! in_array( $rs, $seo_strings, true ) ) {
                    $seo_strings[ 'rendered_' . $__ri++ ] = $rs;
                }
            }
        }

        $seo_ok = true;
        if ( ! empty( $seo_strings ) ) {
            $seo_translated = $mt->translate(
                array_values( $seo_strings ),
                $lang_locale,
                $this->settings['default_language']
            );
            foreach ( $seo_strings as $original ) {
                if ( empty( $seo_translated[ $original ] ) ) {
                    $seo_ok = false;
                    break;
                }
            }
            if ( $seo_ok ) {
                $this->save_translations_for_strings( $seo_translated, $iso, $query );
            }
        }

        // For public posts: if title/description failed, DO NOT mark this
        // post as ready. The SEO gate will keep returning 503 and we'll
        // retry next cron tick. Template CPTs skip this check.
        if ( ! $seo_ok && ! $is_template_cpt ) {
            $this->record_translation_failure( $post->ID, $storage_key );
            return 0;
        }

        // 2. Extract body strings (rendered text nodes + translatable attributes).
        $body_strings = $this->extract_post_strings( $post );

        $new_strings = 0;
        $body_ok     = true;
        if ( ! empty( $body_strings ) ) {
            // Skip strings we already have in the dictionary.
            $existing  = $query->get_existing_translations( $body_strings, $iso );
            $untrans   = [];
            foreach ( $body_strings as $s ) {
                if ( ! isset( $existing[ $s ] ) || empty( $existing[ $s ]->translated ) ) {
                    $untrans[] = $s;
                }
            }

            if ( ! empty( $untrans ) ) {
                $translations = $mt->translate(
                    $untrans,
                    $lang_locale,
                    $this->settings['default_language']
                );
                if ( ! empty( $translations ) ) {
                    $new_strings = $this->save_translations_for_strings( $translations, $iso, $query );
                } else {
                    // LT returned nothing — proxy unhealthy, quota, etc. Don't
                    // set the hash; retry on the next cron tick.
                    $body_ok = false;
                }
            }
        }

        if ( ! $body_ok ) {
            if ( ! $is_template_cpt ) {
                $this->record_translation_failure( $post->ID, $storage_key );
            }
            return $new_strings;
        }

        // 3. Translate slug.
        $this->maybe_translate_post_slug( $post, $iso, $lang_locale );

        // 4. Mark ready — SEO gate will now serve the page.
        $previous_hash = (string) get_post_meta( $post->ID, $hash_key, true );
        update_post_meta( $post->ID, $hash_key, md5( $post->post_content . $post->post_title ) );
        $this->clear_translation_failure( $post->ID, $storage_key );

        // 5. Tell any page cache that this URL just changed — but ONLY when this
        // is a RE-translation. On a first translation there is nothing cached to
        // purge: until this moment the URL was answering with the "translation in
        // progress" gate, which is explicitly uncacheable.
        //
        // Purging anyway is far from free. LiteSpeed can only purge a post as a
        // whole — our own REQUEST_URI rewrite makes every language of a post
        // share a single URL tag — so each language finishing would drop the
        // warm copies of all the OTHER languages, which were already correct and
        // unchanged. On a site filling 40 languages that is 40 needless cold
        // renders per post, and a cold render is the slowest thing we do.
        if ( '' !== $previous_hash ) {
            $this->purge_cached_url( $post, $lang_locale );
        }

        return $new_strings + count( $seo_strings );
    }

    /**
     * A page just became translated — drop it from whatever page cache the site runs.
     *
     * Not every site has a cache, and this must cost nothing on those that do not:
     * every call below is either a no-op action nobody listens to, or guarded by
     * function_exists. Nothing is required, nothing breaks if none is present.
     *
     * Why it matters where a cache IS present: until this point the URL was being
     * served as the "translation in progress" page, or with part of its text still
     * in the source language. A cache that stored that copy would keep serving it
     * for the whole lifetime of the entry — so the visitor would go on seeing the
     * untranslated page long after the translation was ready. That window is worst
     * on a fresh install, when every language is filling up at once, which is
     * exactly when a new customer is deciding whether the plugin works.
     *
     * Deliberately targeted at the single URL rather than a full purge: this runs
     * once per post per language, and flushing an entire site's cache that often
     * would cost far more than it saves.
     */
    private function purge_cached_url( \WP_Post $post, string $lang_locale ): void {
        $converter = Transleti_Core::get_instance()->get_component( 'url_converter' );
        if ( ! $converter || ! method_exists( $converter, 'get_url_for_language' ) ) {
            return;
        }

        $permalink = get_permalink( $post );
        if ( ! $permalink ) {
            return;
        }
        $url = (string) $converter->get_url_for_language( $lang_locale, $permalink );
        if ( $url === '' ) {
            return;
        }

        /*
         * LiteSpeed Cache — server-level on LiteSpeed/OpenLiteSpeed hosts.
         *
         * Purge by POST, not by URL. LiteSpeed tags a cached page using
         * $_SERVER['REQUEST_URI'] as it stands when the page is built, and by
         * then strip_lang_prefix_from_request() has already rewritten it to the
         * source-language path: the Spanish page at /es/caracteristicas/ is
         * stored under the tag for /features/. Purging by the translated URL
         * computes a tag that no stored entry carries, so it silently does
         * nothing — measured on a live site, the page stayed a cache hit.
         *
         * The post tag has no such problem, and it covers every language of the
         * post at once, which is what we want anyway.
         */
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache plugin hook.
        do_action( 'litespeed_purge_post', $post->ID );

        // WP Rocket.
        if ( function_exists( 'rocket_clean_files' ) ) {
            rocket_clean_files( [ $url ] );
        }

        // W3 Total Cache.
        if ( function_exists( 'w3tc_flush_url' ) ) {
            w3tc_flush_url( $url );
        }

        /**
         * Fires when a URL finishes translating, for any other cache layer.
         *
         * @param string $url         The translated URL that just became ready.
         * @param int    $post_id     Post that was translated.
         * @param string $lang_locale Target locale, e.g. 'es_ES'.
         */
        do_action( 'transleti_translation_ready', $url, $post->ID, $lang_locale );
    }

    /**
     * Record a translation failure for a (post, storage_key). Increments the
     * attempts counter and only flips `_transleti_blocked_since_{sk}` once we
     * hit the threshold — that protects the admin notice from being noisy on
     * transient LT proxy hiccups while still surfacing persistent failures.
     */
    private function record_translation_failure( int $post_id, string $storage_key ): void {
        $attempts_key = '_transleti_blocked_attempts_' . $storage_key;
        $blocked_key  = '_transleti_blocked_since_' . $storage_key;
        $attempts     = (int) get_post_meta( $post_id, $attempts_key, true ) + 1;
        update_post_meta( $post_id, $attempts_key, $attempts );
        if ( $attempts >= self::BLOCKED_FAILURE_THRESHOLD
            && ! get_post_meta( $post_id, $blocked_key, true ) ) {
            update_post_meta( $post_id, $blocked_key, time() );
        }
    }

    private function clear_translation_failure( int $post_id, string $storage_key ): void {
        delete_post_meta( $post_id, '_transleti_blocked_since_' . $storage_key );
        delete_post_meta( $post_id, '_transleti_blocked_attempts_' . $storage_key );
    }

    /**
     * Has this post/language burned through the SEO/body retry ceiling? Once it
     * has, the crawl stops retrying and finalizes the post (source-language
     * fallback for whatever stayed untranslated) so an inherently untranslatable
     * string can't keep the post in the "blocked >1h" queue forever.
     */
    private function seo_attempts_exhausted( int $post_id, string $storage_key ): bool {
        return (int) get_post_meta( $post_id, '_transleti_blocked_attempts_' . $storage_key, true ) >= self::SEO_MAX_ATTEMPTS;
    }

    /**
     * Crawl a post and translate to ALL pending languages in parallel via
     * curl_multi. Extracts strings once, then fires one parallel batch covering
     * every language. Drop-in replacement for the per-language rotation loop —
     * lets a single cron tick advance every secondary language for each post
     * instead of rotating through them one at a time.
     *
     * @return array<string,int>  storage_key => new strings translated for langs that completed
     */
    private function crawl_post_all_languages(
        \WP_Post $post,
        array $lang_keys,
        $languages,
        Transleti_Query $query
    ): array {
        $mt = Transleti_Core::get_instance()->get_component( 'machine_translator' );
        if ( ! $mt || ! $mt->is_available() ) {
            return [];
        }

        $is_template_cpt = in_array(
            $post->post_type,
            [ 'gp_elements', 'wp_block', 'elementor_library' ],
            true
        );

        // Only languages still missing a hash for this post.
        $pending = []; // lang_locale => [ 'sk' => storage_key, 'iso' => iso_code ]
        foreach ( $lang_keys as $lang ) {
            $sk = $languages->get_storage_key( $lang );
            if ( ! get_post_meta( $post->ID, '_transleti_content_hash_' . $sk, true ) ) {
                $pending[ $lang ] = [ 'sk' => $sk, 'iso' => $languages->get_iso_code( $lang ) ];
            }
        }
        if ( empty( $pending ) ) {
            return [];
        }

        // Extract source strings once — they are language-independent.
        $title       = trim( (string) $post->post_title );
        $description = $this->get_seo_description( $post );
        $body_strings = $this->extract_post_strings( $post );

        $seo_strings = [];
        if ( ! $is_template_cpt && $title !== '' ) {
            $seo_strings[] = $title;
        }
        if ( ! $is_template_cpt && $description !== '' ) {
            $seo_strings[] = $description;
        }
        // Proactively pull the page's REAL rendered SEO strings (composite
        // <title>, og:title, meta description) so they translate and gate the
        // hash BEFORE any visit. See fetch_rendered_seo_strings().
        if ( ! $is_template_cpt ) {
            foreach ( $this->fetch_rendered_seo_strings( $post ) as $rs ) {
                if ( ! in_array( $rs, $seo_strings, true ) ) {
                    $seo_strings[] = $rs;
                }
            }
        }

        // Track per-lang state through the two parallel passes.
        $state = []; // lang => [ 'sk', 'iso', 'count', 'seo_ok', 'body_ok' ]
        foreach ( $pending as $lang => $info ) {
            $state[ $lang ] = [
                'sk'      => $info['sk'],
                'iso'     => $info['iso'],
                'count'   => 0,
                'seo_ok'  => true, // optimistic; flipped below if SEO empty
                'body_ok' => true,
            ];
        }

        // Pass 1: SEO (title + description) — parallel across all pending langs.
        // Same payload to every language → one curl_multi fan-out.
        if ( ! empty( $seo_strings ) ) {
            $seo_by_lang = [];
            foreach ( $pending as $lang => $_ ) {
                $seo_by_lang[ $lang ] = $seo_strings;
            }
            $seo_translated = $mt->translate_multi_lang(
                $seo_by_lang,
                $this->settings['default_language']
            );
            foreach ( $pending as $lang => $info ) {
                $tr = $seo_translated[ $lang ] ?? [];
                // SEO must succeed for all source strings — gate logic.
                $ok = ! empty( $tr );
                foreach ( $seo_strings as $s ) {
                    if ( empty( $tr[ $s ] ) ) {
                        $ok = false;
                        break;
                    }
                }
                if ( $ok ) {
                    $saved = $this->save_translations_for_strings( $tr, $info['iso'], $query );
                    $state[ $lang ]['count'] += $saved;
                } elseif ( ! $is_template_cpt ) {
                    if ( $this->seo_attempts_exhausted( $post->ID, $info['sk'] ) ) {
                        // Retry ceiling hit: accept whatever translated and let Step 3
                        // finalize so this post stops retrying forever. The remaining
                        // untranslatable strings (e.g. a brand-only / malformed title
                        // LT can't render into this language) fall back to the source
                        // language — the same graceful give-up the dictionary does at
                        // LT_FAILED, instead of an endless "blocked >1h" retry loop.
                        $state[ $lang ]['count'] += $this->save_translations_for_strings( $tr, $info['iso'], $query );
                    } else {
                        // Non-template post with failed SEO — keep pending.
                        $state[ $lang ]['seo_ok'] = false;
                        $this->record_translation_failure( $post->ID, $info['sk'] );
                    }
                }
            }
        }

        // Pass 2: body strings — parallel across langs that passed SEO and
        // still have untranslated body strings (post-dictionary-filter).
        if ( ! empty( $body_strings ) ) {
            $body_by_lang = [];
            foreach ( $state as $lang => $info ) {
                if ( ! $info['seo_ok'] ) {
                    continue;
                }
                $existing = $query->get_existing_translations( $body_strings, $info['iso'] );
                $untrans  = [];
                foreach ( $body_strings as $s ) {
                    if ( ! isset( $existing[ $s ] ) || empty( $existing[ $s ]->translated ) ) {
                        $untrans[] = $s;
                    }
                }
                if ( ! empty( $untrans ) ) {
                    $body_by_lang[ $lang ] = $untrans;
                }
            }

            if ( ! empty( $body_by_lang ) ) {
                $body_translated = $mt->translate_multi_lang(
                    $body_by_lang,
                    $this->settings['default_language']
                );
                foreach ( $body_by_lang as $lang => $_ ) {
                    $tr = $body_translated[ $lang ] ?? [];
                    if ( ! empty( $tr ) ) {
                        $saved = $this->save_translations_for_strings( $tr, $state[ $lang ]['iso'], $query );
                        $state[ $lang ]['count'] += $saved;
                    } elseif ( ! $is_template_cpt && $this->seo_attempts_exhausted( $post->ID, $state[ $lang ]['sk'] ) ) {
                        // Retry ceiling hit: give up gracefully — leave body_ok true so
                        // Step 3 finalizes with the untranslated body strings in the
                        // source language (each also retires on its own LT_FAILED cap).
                        $state[ $lang ]['body_ok'] = true;
                    } else {
                        // LT failed for this lang — keep post pending so we retry.
                        $state[ $lang ]['body_ok'] = false;
                        if ( ! $is_template_cpt ) {
                            $this->record_translation_failure( $post->ID, $state[ $lang ]['sk'] );
                        }
                    }
                }
            }
        }

        // Step 3: finalize — translate slug + set hash for langs that succeeded.
        $finalized = [];
        foreach ( $state as $lang => $info ) {
            if ( ! $info['seo_ok'] || ! $info['body_ok'] ) {
                continue;
            }
            $this->maybe_translate_post_slug( $post, $info['iso'], $lang );
            update_post_meta(
                $post->ID,
                '_transleti_content_hash_' . $info['sk'],
                md5( $post->post_content . $post->post_title )
            );
            $this->clear_translation_failure( $post->ID, $info['sk'] );
            $finalized[ $info['sk'] ] = $info['count'];
        }
        return $finalized;
    }

    /**
     * Fetch a post's REAL rendered SEO strings — the composite <title>
     * ("Post - Site - Tagline"), og:title and meta description that the SEO
     * plugin/theme only builds inside a real front-end request (there is no
     * reliable in-process shortcut: wp_get_document_title() in cron yields WP's
     * default separator, not the plugin's). One server-side GET of the post's
     * default-language permalink (language-independent, no render) gives the
     * English source strings, which the per-language SEO pass then translates —
     * proactively, so a page is never served with an untranslated <title> and
     * no visit is needed to discover it. Result cached in post meta keyed on
     * post_modified + site name, so it refetches only when the post changes.
     *
     * @return string[]  Unique non-empty source strings, or [] on any failure
     *                   (caller simply doesn't gate on them this tick).
     */
    private function fetch_rendered_seo_strings( \WP_Post $post ): array {
        static $runtime = [];
        if ( array_key_exists( $post->ID, $runtime ) ) {
            return $runtime[ $post->ID ];
        }

        $meta_key = '_transleti_seo_rendered';
        $sig      = md5( (string) $post->post_modified_gmt . '|' . (string) get_bloginfo( 'name' ) );
        $cached   = get_post_meta( $post->ID, $meta_key, true );
        if ( is_array( $cached ) && ( $cached['sig'] ?? '' ) === $sig && isset( $cached['strings'] ) && is_array( $cached['strings'] ) ) {
            return $runtime[ $post->ID ] = $cached['strings'];
        }

        $runtime[ $post->ID ] = [];

        $url = get_permalink( $post );
        if ( ! $url ) {
            return [];
        }

        // Transleti-Batch UA makes the SEO gate skip (should_skip_gate), so the
        // fetch is never itself turned into a 503 pending page.
        $resp = wp_remote_get( $url, [
            'timeout'     => 12,
            'redirection' => 2,
            'sslverify'   => false,
            'user-agent'  => 'Transleti-Batch/1.0',
        ] );
        if ( is_wp_error( $resp ) || (int) wp_remote_retrieve_response_code( $resp ) !== 200 ) {
            return [];
        }
        $body = (string) wp_remote_retrieve_body( $resp );
        if ( $body === '' ) {
            return [];
        }

        // The page must have come back in the SOURCE language. This is the bare
        // permalink, and language auto-detection answers it according to the
        // caller: measured on this site, the same URL returns en-US with no
        // header, es-ES with "Accept-Language: es" and it-IT with "it". Harvesting
        // a page served in another language files its rendered text as new SOURCE
        // strings — which is how "Saltar al contenido" and "Utilizziamo i cookie"
        // ended up queued for translation INTO English, and then translated again,
        // feeding the loop. Discarding the whole fetch is right: a page in the
        // wrong language has nothing usable in it.
        if ( ! self::page_is_in_source_language( $body, (string) ( $this->settings['default_language'] ?? 'en_US' ) ) ) {
            return [];
        }

        $out = [];
        if ( preg_match( '/<title[^>]*>(.*?)<\/title>/is', $body, $m ) ) {
            $out[] = html_entity_decode( $m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        }
        $meta_patterns = [
            '/<meta[^>]+property=["\']og:title["\'][^>]+content=["\'](.*?)["\']/is',
            '/<meta[^>]+name=["\']description["\'][^>]+content=["\'](.*?)["\']/is',
            '/<meta[^>]+property=["\']og:description["\'][^>]+content=["\'](.*?)["\']/is',
        ];
        foreach ( $meta_patterns as $pat ) {
            if ( preg_match( $pat, $body, $mm ) ) {
                $out[] = html_entity_decode( $mm[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
            }
        }

        $out = array_values( array_unique( array_filter(
            array_map( 'trim', $out ),
            static fn( $x ) => $x !== '' && preg_match( '/\p{L}/u', $x )
        ) ) );

        update_post_meta( $post->ID, $meta_key, [ 'sig' => $sig, 'strings' => $out ] );
        return $runtime[ $post->ID ] = $out;
    }

    /**
     * Did this HTML come back in the site's source language?
     *
     * Only the base subtag is compared: en_US must accept a page announcing
     * "en-GB" or plain "en", since those are the same source text. A page with
     * no lang attribute passes — some themes omit it, and refusing those would
     * stop string discovery outright on perfectly good sites.
     */
    public static function page_is_in_source_language( string $html, string $default_locale ): bool {
        if ( ! preg_match( '/<html[^>]*\blang=["\']([A-Za-z]{2,3})/i', $html, $m ) ) {
            return true;
        }
        $esperado = strtolower( substr( $default_locale, 0, 2 ) );
        return strtolower( $m[1] ) === $esperado;
    }

    /**
     * Get posts where at least one secondary language is still missing the
     * translation hash. Replaces the per-language get_posts_without_hash() —
     * with the parallel crawler, we want any post that isn't fully done.
     *
     * @param int[] $exclude_ids  Post IDs already attempted in the current
     *                            cron tick — pass these so the cursor advances
     *                            instead of repeatedly returning the same
     *                            head-of-queue posts when one language
     *                            consistently fails to translate.
     */
    private function get_posts_needing_any_lang( array $lang_keys, $languages, array $exclude_ids = [] ): array {
        global $wpdb;

        $post_types = $this->get_translatable_post_types();
        if ( empty( $post_types ) || empty( $lang_keys ) ) {
            return [];
        }

        $hash_keys = [];
        foreach ( $lang_keys as $lang ) {
            $hash_keys[] = '_transleti_content_hash_' . $languages->get_storage_key( $lang );
        }

        $pt_ph = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );
        $hk_ph = implode( ',', array_fill( 0, count( $hash_keys ), '%s' ) );
        $needed = count( $hash_keys );

        $exclude_sql = '';
        $exclude_ids = array_values( array_unique( array_filter( array_map( 'intval', $exclude_ids ) ) ) );
        if ( ! empty( $exclude_ids ) ) {
            $ex_ph = implode( ',', array_fill( 0, count( $exclude_ids ), '%d' ) );
            $exclude_sql = " AND p.ID NOT IN ({$ex_ph})";
        }

        $params = array_merge( $post_types, $hash_keys, [ $needed ], $exclude_ids, [ self::BATCH_SIZE * 3 ] );

        // $pt_ph/$hk_ph/$ex_ph are placeholder lists; values passed to prepare(). Core $wpdb tables.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
             WHERE p.post_status='publish'
             AND p.post_type IN ({$pt_ph})
             AND (
                 SELECT COUNT(DISTINCT pm.meta_key) FROM {$wpdb->postmeta} pm
                 WHERE pm.post_id = p.ID AND pm.meta_key IN ({$hk_ph})
             ) < %d
             {$exclude_sql}
             ORDER BY p.ID ASC
             LIMIT %d",
            ...$params
        ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
        if ( empty( $ids ) ) {
            return [];
        }

        $posts = [];
        foreach ( $ids as $id ) {
            $p = get_post( $id );
            if ( $p ) {
                $posts[] = $p;
            }
        }
        return $posts;
    }

    /**
     * Pull SEO description from common SEO plugins, fall back to excerpt.
     */
    private function get_seo_description( \WP_Post $post ): string {
        $keys = [
            '_seopress_titles_desc',
            '_yoast_wpseo_metadesc',
            'rank_math_description',
            '_aioseo_description',
        ];
        foreach ( $keys as $key ) {
            $val = get_post_meta( $post->ID, $key, true );
            if ( ! empty( $val ) && ! preg_match( '/%%[a-z_]+%%|%[a-z_]+%/i', $val ) ) {
                return trim( (string) $val );
            }
        }
        $excerpt = trim( (string) $post->post_excerpt );
        if ( $excerpt !== '' && strlen( $excerpt ) > 20 ) {
            return $excerpt;
        }
        return '';
    }

    /**
     * Extract translatable strings from a post: rendered content text nodes
     * and translatable attributes (alt, title, placeholder). Applies
     * the_content filters so shortcodes and blocks are expanded.
     */
    private function extract_post_strings( \WP_Post $post ): array {
        $content = (string) $post->post_content;
        if ( $content === '' || strlen( $content ) < 10 ) {
            return [];
        }

        // Apply block + shortcode filters in case the post uses them.
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter.
        $rendered = apply_filters( 'the_content', $content );
        if ( ! is_string( $rendered ) || $rendered === '' ) {
            $rendered = $content;
        }

        $dom  = new \DOMDocument();
        $prev = libxml_use_internal_errors( true );
        $dom->loadHTML( '<?xml encoding="UTF-8">' . $rendered, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NOERROR | LIBXML_NOWARNING );
        libxml_clear_errors();
        libxml_use_internal_errors( $prev );

        $xpath   = new \DOMXPath( $dom );
        $strings = [];

        $text_nodes = $xpath->query(
            '//text()[normalize-space(.) != ""]' .
            '[not(ancestor::script)][not(ancestor::style)]' .
            '[not(ancestor::textarea)][not(ancestor::code)][not(ancestor::pre)]' .
            self::no_translate_xpath()
        );
        if ( $text_nodes ) {
            foreach ( $text_nodes as $node ) {
                $t = trim( $node->nodeValue );
                if ( $this->is_translatable_string( $t ) ) {
                    $strings[] = $t;
                }
            }
        }

        $attr_nodes = $xpath->query( '//*[@alt or @title or @placeholder]' );
        if ( $attr_nodes ) {
            foreach ( $attr_nodes as $node ) {
                foreach ( [ 'alt', 'title', 'placeholder' ] as $attr ) {
                    $v = trim( $node->getAttribute( $attr ) );
                    if ( $this->is_translatable_string( $v ) ) {
                        $strings[] = $v;
                    }
                }
            }
        }

        return array_values( array_unique( $strings ) );
    }

    /**
     * Very small heuristic — same as translation_render's is_translatable_string
     * so we don't send gibberish (numbers, URLs, pure punctuation) to LT.
     */
    private function is_translatable_string( string $text ): bool {
        if ( $text === '' || strlen( $text ) < 2 ) {
            return false;
        }
        // Never send gettext wrappers to LT — they get corrupted (< → ■).
        if ( strpos( $text, 'transleti-gettext' ) !== false ) {
            return false;
        }
        if ( is_numeric( $text ) ) {
            return false;
        }
        if ( filter_var( $text, FILTER_VALIDATE_URL ) !== false ) {
            return false;
        }
        if ( ! preg_match( '/[a-zA-Z\x{00C0}-\x{024F}\x{0400}-\x{04FF}\x{0600}-\x{06FF}\x{3000}-\x{9FFF}\x{AC00}-\x{D7AF}]/u', $text ) ) {
            return false;
        }
        // Reject text written in a script foreign to the source language —
        // prevents cross-language dictionary pollution.
        if ( ! self::text_matches_source_script( $text ) ) {
            return false;
        }
        return true;
    }

    /**
     * XPath predicate that honours the caller's "do not translate" markers.
     *
     * WHY THIS EXISTS. `translate="no"` is the standard HTML way of saying "this
     * text is an identifier, leave it alone" — Google Translate and every browser
     * respect it, and it is what any developer reaches for. We advertised it and
     * did not implement it: the node lists excluded `script`, `style`, `textarea`,
     * `code` and `pre`, and nothing else. So a licence number, a product code or a
     * reference wrapped in `translate="no"` was translated all the same.
     *
     * What that costs is not cosmetic. A tourist licence number came back from the
     * engine with six digits eaten, and dates turned into other dates — a wrong
     * administrative identifier published on a listing is worse than none at all.
     *
     * Three markers are honoured, because all three are in the wild:
     *   - `translate="no"`, the HTML standard. Matched case-insensitively: the
     *     attribute is a keyword, and `TRANSLATE="NO"` means the same thing.
     *   - `class="notranslate"`, Google's older convention, still everywhere.
     *   - `data-no-translation`, our own, kept for backwards compatibility.
     *
     * `ancestor-or-self` on element queries and `ancestor` on text nodes: a text
     * node cannot carry the attribute itself, but the element it hangs from can.
     *
     * @return string XPath predicates, ready to concatenate onto a node query.
     */
    /** Donde se guardan los nombres de meses y dias de todos los idiomas. */
    const DATE_WORDS_CACHE = 'transleti_date_words';

    /** Textos que la propia web marco como intraducibles. */
    const PROTECTED_TEXTS = 'transleti_protected_texts';

    /** Cuantos se recuerdan. Pasado ese punto, proteger deja de compensar. */
    const PROTECTED_MAX = 300;

    /**
     * Apunta un texto marcado con `translate="no"` para no traducirlo NUNCA.
     *
     * EL AGUJERO QUE TAPA. Excluir el nodo marcado basta para la pagina, pero no
     * para la META DESCRIPTION: esa se construye aparte, con las etiquetas
     * quitadas, asi que el numero de licencia acaba dentro de una frase larga:
     *
     *   Book your stay now and save money today.Licence: ESFCTU-000029029…
     *
     * Esa frase SI hay que traducirla, y al hacerlo el motor se lleva por delante
     * el numero. No se ve en la pagina —ahi el nodo esta protegido— pero es lo que
     * lee Google, que es justo donde un identificador legal tiene que estar bien.
     *
     * COMO SE RESUELVE. Lo que se marca en la pagina se recuerda y se suma a la
     * lista de «no traducir», que ya existia para marcas y que protege palabras
     * DENTRO de una frase: se sustituyen por un marcador, se traduce el resto y se
     * restituyen tal cual. Asi la frase se traduce y el numero sobrevive.
     *
     * Y el criterio es el que cabe esperar: si has dicho que un texto no se
     * traduce, no se traduce en ningun sitio, no solo donde lo marcaste.
     *
     * LOS LIMITES no son decoracion. Menos de 3 caracteres es ruido y como palabra
     * de la lista engancharia en mitad de otras. Mas de 120 ya no es un
     * identificador sino un parrafo, y protegerlo entero equivaldria a no
     * traducirlo. Y el tope total evita que una web con miles de codigos convierta
     * cada traduccion en un recorrido por una lista interminable.
     */
    public static function remember_protected_texts( array $textos ): void {
        $limpios = [];

        foreach ( $textos as $texto ) {
            $texto = trim( preg_replace( '/\s+/u', ' ', (string) $texto ) );
            $largo = mb_strlen( $texto );

            if ( $largo < 3 || $largo > 120 || ! self::worth_protecting( $texto ) ) {
                continue;
            }

            $limpios[] = $texto;
        }

        if ( ! $limpios ) {
            return;
        }

        $guardados = self::protected_texts();
        $union     = array_values( array_unique( array_merge( $guardados, $limpios ) ) );

        if ( count( $union ) > self::PROTECTED_MAX ) {
            $union = array_slice( $union, 0, self::PROTECTED_MAX );
        }

        // Solo se escribe si hay algo nuevo: esto corre en cada render y una
        // escritura por visita seria un coste que no paga nada.
        if ( $union === $guardados ) {
            return;
        }

        update_option( self::PROTECTED_TEXTS, $union, false );
    }

    /**
     * Los textos marcados como intraducibles, para la lista de «no traducir».
     */
    public static function protected_texts(): array {
        $guardados = get_option( self::PROTECTED_TEXTS, [] );

        if ( ! is_array( $guardados ) ) {
            return [];
        }

        // Filtered on READ too, so the lists that sites already saved (on one of
        // them, 263 of the 300 entries were counter figures) heal on their own.
        return array_values( array_filter( $guardados, [ self::class, 'worth_protecting' ] ) );
    }

    /**
     * ¿Merece la pena proteger este texto marcado?
     *
     * Un numero suelto de un contador («360», «1,026», «+5,000,000») no: los
     * numeros no se traducen, y como palabra protegida hacia daño, porque se
     * encontraba DENTRO de otros numeros (ES33998360J) y los rompia. Ademas
     * llenaban el tope de 300 y dejaban fuera lo que si importa: los codigos
     * de licencia, que llevan letras o son largos.
     */
    public static function worth_protecting( $texto ): bool {
        $texto = (string) $texto;
        if ( '' === trim( $texto ) ) {
            return false;
        }
        if ( preg_match( '/\p{L}/u', $texto ) ) {
            return true;
        }
        return preg_match_all( '/\p{N}/u', $texto ) >= 8;
    }

    /**
     * XPath que SELECCIONA lo marcado, al reves que no_translate_xpath().
     */
    public static function marked_elements_xpath(): string {
        return '//*[translate(@translate, "NO", "no") = "no"]'
            . ' | //*[contains(concat(" ", normalize-space(@class), " "), " notranslate ")]'
            . ' | //*[@data-no-translation]';
    }

    /** Verdadero solo mientras se construye esa lista a proposito, en `init`. */
    private static $warming = false;

    /**
     * La lista ya construida en esta peticion.
     *
     * Propiedad de clase y no `static` dentro del metodo para que el calentado
     * pueda TIRARLA. Si no, una llamada temprana en una peticion sin permiso para
     * cambiar de locale dejaba memorizada la lista corta —solo el idioma de
     * origen— y el calentado posterior devolvia esa, sin llegar a guardar nada.
     */
    private static $date_words_memo = null;

    /**
     * Construye la lista de nombres de meses si aun no esta, fuera del render.
     *
     * Se llama en `init`. Si ya hay lista guardada no hace nada, asi que el coste
     * real es una peticion a la semana.
     */
    public static function warm_date_words(): void {
        if ( get_transient( self::DATE_WORDS_CACHE ) ) {
            return;
        }

        self::$warming         = true;
        self::$date_words_memo = null;
        self::date_words();
        self::$warming         = false;
    }

    public static function no_translate_xpath( bool $self = false ): string {
        $eje = $self ? 'ancestor-or-self' : 'ancestor';

        return '[not(' . $eje . '::*[translate(@translate, "NO", "no") = "no"])]'
            . '[not(' . $eje . '::*[contains(concat(" ", normalize-space(@class), " "), " notranslate ")])]'
            . '[not(' . $eje . '::*[@data-no-translation])]';
    }

    /**
     * Is this string nothing but a date?
     *
     * WHY IT MATTERS. A date is the worst possible thing to send to a translation
     * engine. It carries no meaning to translate, it is DIFFERENT every day — so
     * it mints a new dictionary row daily and never reuses one — and the engines
     * mangle it in ways nobody would predict. Observed in production, all of them
     * from real pages:
     *
     *   9 9月 2026        -> 9月20日              (another day entirely)
     *   9 Settembre 2026  -> 9 20 Settembre26     (digits shuffled)
     *   9 9 月 2026       -> 2026年10月9日,纽约   (New York, out of nowhere)
     *   Added on …        -> «Terminado», «Publicidade em», «Am Dienstag:»
     *
     * And it is never necessary: WordPress already writes the date in the target
     * language through `date_i18n()`. The engine can only make it worse.
     *
     * HOW IT IS DECIDED, and why it is deliberately narrow. The string must
     * contain a DIGIT, and everything else in it must be a month name, a weekday
     * name, a date connector or punctuation. Requiring the digit is what keeps
     * «September» on its own translatable — a lone month name may well be a title
     * or a heading — while «9 September 2026» is not. Month and weekday names come
     * from WordPress' own locale data, so this works in every language the site
     * runs, not just the ones we happened to test.
     */
    public static function is_only_a_date( string $text ): bool {
        $text = trim( $text );

        // Hace falta un digito Y una letra. Sin digito no es una fecha («September»
        // a secas puede ser un titulo y debe traducirse); sin letra es un numero
        // pelado, que ya lo descarta el filtro de numeros y no es asunto de aqui.
        if ( $text === '' || ! preg_match( '/\d/u', $text ) || ! preg_match( '/\p{L}/u', $text ) ) {
            return false;
        }

        // Too long to be a date; a sentence that merely contains one must stay.
        if ( mb_strlen( $text ) > 40 ) {
            return false;
        }

        $resto = mb_strtolower( $text );

        foreach ( self::date_words() as $palabra ) {
            if ( $palabra === '' ) {
                continue;
            }

            $resto = str_replace( mb_strtolower( $palabra ), ' ', $resto );
        }

        // Digits, punctuation, spaces and the CJK date markers (年 month 月 day 日)
        // are all fair game inside a date.
        $resto = preg_replace( '/[\d\s\p{P}\p{S}年月日]+/u', '', $resto );

        // Bulgarian «г» (година) and Polish «r» (rok) trail their years.
        $resto = preg_replace( '/^(г|r)$/u', '', trim( (string) $resto ) );

        return trim( (string) $resto ) === '';
    }

    /**
     * Month names, weekday names and date connectors, in every locale installed.
     *
     * NOT JUST THE SOURCE LANGUAGE. The dates that poison the dictionary are
     * mostly ALREADY TRANSLATED ones: a page rendered in Spanish emits «9 de
     * septiembre de 2026», the capture stores it as an original, and the engine
     * then "translates" it into a different date. To recognise those we need the
     * month names of the TARGET languages too.
     *
     * They are read from the locales WordPress has installed rather than from the
     * plugin's language settings on purpose: the list of active languages lives in
     * a different place in each mode (TranslatePress, WPML, Polylang), and tying
     * this guard to that machinery would make it break in one mode and not the
     * others. The installed locales are exactly the ones whose dates can appear,
     * because that is what `date_i18n()` needs to localize them in the first place.
     *
     * COST, AND WHY IT IS NOT PAID DURING A PAGE RENDER. Collecting them means
     * switching locale once per language, which is not something to do in the
     * middle of building a page — the render has its own forced locale and
     * disturbing it would be a cure worse than the disease. So the full list is
     * built only from the admin, cron or WP-CLI, and cached for a week; a front-end
     * request that finds no cache falls back to the locale already loaded, which
     * still catches the source-language dates. The cron runs often enough that the
     * cache is warm within minutes of an install.
     */
    private static function date_words(): array {
        if ( self::$date_words_memo !== null ) {
            return self::$date_words_memo;
        }

        $conectores = [ 'de', 'of', 'the', 'del', 'den', 'der', 'il', 'le', 'em', 'on', 'at', 'r', 'г' ];

        $guardadas = get_transient( self::DATE_WORDS_CACHE );

        if ( is_array( $guardadas ) && $guardadas ) {
            self::$date_words_memo = $guardadas;

            return self::$date_words_memo;
        }

        $puede_cambiar_locale = self::$warming
            || is_admin()
            || wp_doing_cron()
            || ( defined( 'WP_CLI' ) && WP_CLI );

        $locales = $puede_cambiar_locale
            ? array_unique( array_merge( [ get_locale() ], (array) get_available_languages() ) )
            : [ get_locale() ];

        $palabras = $conectores;

        foreach ( $locales as $locale ) {
            $cambiado = false;

            if ( $locale !== get_locale() ) {
                $cambiado = switch_to_locale( $locale );
            }

            $palabras = array_merge( $palabras, self::locale_date_words() );

            if ( $cambiado ) {
                restore_previous_locale();
            }
        }

        $palabras = array_values( array_unique( array_filter( $palabras ) ) );

        // Las mas largas primero: si «September» se quitara despues de «Sep», el
        // resto «tember» sobreviviria y la fecha ya no se reconoceria.
        usort( $palabras, static fn( $a, $b ) => mb_strlen( (string) $b ) <=> mb_strlen( (string) $a ) );

        if ( $puede_cambiar_locale ) {
            set_transient( self::DATE_WORDS_CACHE, $palabras, WEEK_IN_SECONDS );
        }

        self::$date_words_memo = $palabras;

        return self::$date_words_memo;
    }

    /**
     * Month and weekday names of whatever locale is loaded right now.
     */
    private static function locale_date_words(): array {
        global $wp_locale;

        if ( ! $wp_locale instanceof WP_Locale ) {
            return [];
        }

        $palabras = [];

        foreach ( [ 'month', 'month_abbrev', 'month_genitive', 'weekday', 'weekday_abbrev' ] as $grupo ) {
            if ( isset( $wp_locale->$grupo ) && is_array( $wp_locale->$grupo ) ) {
                $palabras = array_merge( $palabras, array_values( $wp_locale->$grupo ) );
            }
        }

        return $palabras;
    }

    /**
     * Guard against cross-language dictionary pollution.
     *
     * A dictionary/gettext ORIGINAL must be written in the site's SOURCE
     * language. When a page is rendered in another locale, the output buffer can
     * contain text a theme/plugin emitted natively in that locale (a per-language
     * menu, WooCommerce cart labels, an already-localized SEO title) or another
     * locale's leaked capture. Registering such foreign text as an "original" is
     * harmful: it never matches the real source string on the page, and
     * sync_dict_across_langs() then amplifies it into every language, wasting
     * machine + premium translation on garbage (e.g. Chinese "共计:" → French
     * "- Oui"). This rejects any text containing letters from a writing system
     * foreign to the source language. Latin (incl. accents) is always allowed, so
     * English/European source text passes untouched.
     *
     * @return bool True if $text is a plausible source-language original.
     */
    public static function text_matches_source_script( string $text ): bool {
        $ranges = self::source_foreign_ranges();
        if ( $ranges === '' ) {
            return true; // Nothing foreign to forbid — do not block.
        }
        return ! preg_match( '/[' . $ranges . ']/u', $text );
    }

    /**
     * Character-class ranges (bracket contents, e.g. "\x{AC00}-\x{D7A3}...") of
     * every writing system FOREIGN to the site's source language. Returns '' for
     * a degenerate config. The `\x{...}` form is understood by both PHP PCRE and
     * MariaDB REGEXP, so callers can build either `/[...]/u` (PHP) or a SQL
     * `REGEXP '[...]'` from the same string. Cached per request.
     */
    public static function source_foreign_ranges(): string {
        static $ranges = null;
        if ( $ranges !== null ) {
            return $ranges;
        }
        // Hard scripts whose presence unambiguously identifies a writing system.
        // Latin (incl. accents) is intentionally absent (never forbidden).
        $scripts = [
            'cjk'        => '\x{3000}-\x{303F}\x{3400}-\x{4DBF}\x{4E00}-\x{9FFF}\x{F900}-\x{FAFF}\x{FF00}-\x{FFEF}',
            'kana'       => '\x{3040}-\x{30FF}',
            'hangul'     => '\x{1100}-\x{11FF}\x{3130}-\x{318F}\x{AC00}-\x{D7A3}',
            'cyrillic'   => '\x{0400}-\x{052F}',
            'greek'      => '\x{0370}-\x{03FF}\x{1F00}-\x{1FFF}',
            'arabic'     => '\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}',
            'hebrew'     => '\x{0590}-\x{05FF}',
            'devanagari' => '\x{0900}-\x{097F}',
            'thai'       => '\x{0E00}-\x{0E7F}',
        ];
        $settings = get_option( 'transleti_settings', [] );
        $locale   = isset( $settings['default_language'] ) ? (string) $settings['default_language'] : 'en_US';
        $lang     = strtolower( substr( $locale, 0, 2 ) );
        // Scripts the source language legitimately uses (allowed through).
        $native = [
            'zh' => [ 'cjk' ], 'ja' => [ 'cjk', 'kana' ], 'ko' => [ 'hangul' ],
            'ru' => [ 'cyrillic' ], 'uk' => [ 'cyrillic' ], 'bg' => [ 'cyrillic' ],
            'sr' => [ 'cyrillic' ], 'mk' => [ 'cyrillic' ], 'be' => [ 'cyrillic' ],
            'el' => [ 'greek' ], 'ar' => [ 'arabic' ], 'fa' => [ 'arabic' ], 'ur' => [ 'arabic' ],
            'he' => [ 'hebrew' ], 'hi' => [ 'devanagari' ], 'mr' => [ 'devanagari' ],
            'ne' => [ 'devanagari' ], 'th' => [ 'thai' ],
        ];
        $allowed = $native[ $lang ] ?? [];
        $out     = '';
        foreach ( $scripts as $name => $range ) {
            if ( ! in_array( $name, $allowed, true ) ) {
                $out .= $range;
            }
        }
        $ranges = $out;
        return $ranges;
    }

    /**
     * Save a batch of [original => translated] into the dictionary table.
     * Returns the number of new rows actually translated (non-empty).
     */
    private function save_translations_for_strings( array $translations, string $iso, Transleti_Query $query ): int {
        if ( empty( $translations ) ) {
            return 0;
        }

        $non_empty = array_filter( $translations, fn( $v ) => ! empty( $v ) );
        if ( empty( $non_empty ) ) {
            return 0;
        }

        $originals = array_keys( $non_empty );
        $query->original_strings_sync( $originals );
        // Match ANY existing row by original (regardless of status) so we UPDATE
        // instead of inserting duplicates when the same string is seen on
        // multiple pages. get_untranslated_strings() only matched NOT_TRANSLATED
        // rows, which caused duplicate inserts for previously translated strings.
        $existing = $query->get_string_ids( $originals, $iso );

        $entries = [];
        foreach ( $non_empty as $original => $translated ) {
            $entries[] = [
                'id'          => $existing[ $original ]->id ?? null,
                'original'    => $original,
                'translated'  => $translated,
                'status'      => Transleti_Query::MACHINE_TRANSLATED,
                'original_id' => null,
            ];
        }
        $query->insert_or_update_translations( $entries, $iso );

        return count( $entries );
    }

    /**
     * Build the translated URL for a post in the given language.
     * Example: post permalink https://site.com/about/ → https://site.com/es/about/
     */
    private function build_translated_url( \WP_Post $post, string $lang_locale, string $iso ): string {
        $post_url = get_permalink( $post->ID );
        if ( empty( $post_url ) || is_wp_error( $post_url ) ) {
            return '';
        }

        $home_url = trailingslashit( get_option( 'home' ) );
        $slug     = $this->settings['url_slugs'][ $lang_locale ] ?? $iso;
        $path     = str_replace( $home_url, '', $post_url );

        return $home_url . $slug . '/' . ltrim( $path, '/' );
    }

    /**
     * Count all translated strings (dictionary + gettext) for a language.
     */
    private function count_all_translated( string $iso ): int {
        global $wpdb;

        $iso = sanitize_key( $iso );

        $dict_table    = $wpdb->prefix . 'transleti_dictionary_' . $iso;
        $gettext_table = $wpdb->prefix . 'transleti_gettext_' . $iso;

        // Tables built from $wpdb->prefix + sanitize_key($iso); count queries.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $dict_count = 0;
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $dict_table ) ) === $dict_table ) {
            $dict_count = (int) $wpdb->get_var(
                "SELECT COUNT(*) FROM `{$dict_table}` WHERE translated != '' AND status > 0"
            );
        }

        $gt_count = 0;
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $gettext_table ) ) === $gettext_table ) {
            $gt_count = (int) $wpdb->get_var(
                "SELECT COUNT(*) FROM `{$gettext_table}` WHERE translated != '' AND status > 0"
            );
        }
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

        return $dict_count + $gt_count;
    }

    /**
     * Translate post slug if not already translated for this language.
     */
    private function maybe_translate_post_slug( \WP_Post $post, string $iso, string $lang_locale ): void {
        if ( ( $this->settings['translate_slugs'] ?? 'no' ) !== 'yes' ) {
            return;
        }
        if ( Transleti_Core::keeps_original_slug( $post->post_type ) ) {
            return;
        }

        $core = Transleti_Core::get_instance();
        $seo  = $core->get_component( 'seo_pack' );

        // WC system pages (cart/checkout/my-account/shop) — always use the
        // canonical slug from the map, even if a wrong/truncated value was
        // saved on a previous pass. LibreTranslate often returns "checkout"
        // unchanged or truncates "checkout" → "check" for German.
        $wc_compat = class_exists( 'WooCommerce' ) ? $core->get_component( 'wc_compat' ) : null;
        if ( $wc_compat ) {
            $forced = $wc_compat->get_forced_slug( $post->ID, $lang_locale );
            if ( $forced !== null ) {
                if ( $seo ) {
                    $seo->save_translated_slug( $post->ID, $iso, $forced );
                } else {
                    update_post_meta( $post->ID, '_transleti_slug_' . $iso, sanitize_title( $forced ) );
                }
                return;
            }
        }

        // Skip if slug already exists
        $existing = get_post_meta( $post->ID, '_transleti_slug_' . $iso, true );
        if ( ! empty( $existing ) ) {
            return;
        }

        // Translate slug via LibreTranslate
        $mt = $core->get_component( 'machine_translator' );
        if ( ! $mt || ! $mt->is_available() ) {
            return;
        }

        $translated = $mt->translate_single(
            $post->post_name,
            $lang_locale,
            $this->settings['default_language']
        );

        if ( $translated ) {
            if ( $seo ) {
                $seo->save_translated_slug( $post->ID, $iso, $translated );
            } else {
                update_post_meta( $post->ID, '_transleti_slug_' . $iso, sanitize_title( $translated ) );
            }
        }
    }

    /**
     * Get posts that need translation (new or content changed).
     * Uses content hash to detect changes.
     */
    private function get_posts_needing_translation( string $lang_iso, array $progress ): array {
        $post_index = $progress['post_index'] ?? 0;

        $args = [
            'post_type'      => $this->get_translatable_post_types(),
            'post_status'    => 'publish',
            'posts_per_page' => self::BATCH_SIZE,
            'offset'         => $post_index,
            'orderby'        => 'ID',
            'order'          => 'ASC',
            'fields'         => 'all',
            'no_found_rows'  => true,
        ];

        $all_posts = get_posts( $args );

        // Filter to only posts that need translation
        $needs_translation = [];
        $checked = 0;

        foreach ( $all_posts as $post ) {
            if ( $checked > $post_index + self::BATCH_SIZE - 1 ) {
                break; // We've checked enough for this batch
            }

            if ( $checked < $post_index ) {
                $checked++;
                continue;
            }

            // Check if content hash changed
            if ( $this->post_needs_translation( $post, $lang_iso ) ) {
                $needs_translation[] = $post;
            }

            $checked++;
        }

        return [
            'posts'   => $needs_translation,
            'checked' => $checked,
        ];
    }

    /**
     * Check if a post needs translation (new or content changed).
     */
    private function post_needs_translation( \WP_Post $post, string $lang_iso ): bool {
        $hash_key = '_transleti_content_hash_' . $lang_iso;
        $current_hash = md5( $post->post_content . $post->post_title );
        $stored_hash = get_post_meta( $post->ID, $hash_key, true );

        // No hash = never translated, needs translation
        if ( empty( $stored_hash ) ) {
            return true;
        }

        // Hash changed = content was modified, needs re-translation
        return $stored_hash !== $current_hash;
    }

    /**
     * Translate a single post if needed.
     */
    private function translate_post_if_needed(
        \WP_Post $post,
        string $iso,
        string $lang_locale,
        Transleti_Query $query,
        Transleti_Machine_Translator $mt
    ): int {
        // Check content hash
        $hash_key = '_transleti_content_hash_' . $iso;
        $current_hash = md5( $post->post_content . $post->post_title );
        $stored_hash = get_post_meta( $post->ID, $hash_key, true );

        // Skip if already translated and not changed
        if ( $stored_hash === $current_hash ) {
            return 0;
        }

        // Extract strings from post
        $strings = $this->extract_strings_from_content( $post );

        if ( empty( $strings ) ) {
            // No strings to translate, just save the hash
            update_post_meta( $post->ID, $hash_key, $current_hash );
            return 0;
        }

        // Get existing translations
        $existing = $query->get_existing_translations( $strings, $iso );

        // Filter to untranslated or changed strings
        $untranslated = [];
        foreach ( $strings as $string ) {
            if ( ! isset( $existing[ $string ] ) || empty( $existing[ $string ]->translated ) ) {
                $untranslated[] = $string;
            }
        }

        if ( empty( $untranslated ) ) {
            // All strings already translated, just update hash
            update_post_meta( $post->ID, $hash_key, $current_hash );
            return 0;
        }

        // Machine translate
        $translations = $mt->translate(
            array_values( $untranslated ),
            $lang_locale,
            $this->settings['default_language']
        );

        if ( empty( $translations ) ) {
            return 0;
        }

        // Save translations
        // Batch lookup by original (any status) — prevents duplicate inserts.
        $existing_by_original = $query->get_string_ids( array_keys( $translations ), $iso );

        $entries = [];
        foreach ( $translations as $original => $translated ) {
            $entries[] = [
                'id'          => $existing_by_original[ $original ]->id ?? null,
                'original'    => $original,
                'translated'  => $translated,
                'status'      => Transleti_Query::MACHINE_TRANSLATED,
                'original_id' => null,
            ];
        }

        $query->insert_or_update_translations( $entries, $iso );

        // Update content hash
        update_post_meta( $post->ID, $hash_key, $current_hash );

        return count( $translations );
    }

    /**
     * Extract translatable strings from a post's content.
     */
    private function extract_strings_from_content( \WP_Post $post ): array {
        $strings = [];

        // Title
        if ( ! empty( $post->post_title ) ) {
            $strings[] = $post->post_title;
        }

        // Excerpt
        if ( ! empty( $post->post_excerpt ) ) {
            $strings[] = $post->post_excerpt;
        }

        // Content — parse HTML and extract text nodes
        $content = $post->post_content;
        if ( empty( $content ) || strlen( $content ) < 10 ) {
            return $strings;
        }

        // Apply content filters to get rendered HTML.
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter.
        $content = apply_filters( 'the_content', $content );

        $dom = new \DOMDocument();
        $prev = libxml_use_internal_errors( true );
        $dom->loadHTML( '<?xml encoding="UTF-8">' . $content, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NOERROR );
        libxml_clear_errors();
        libxml_use_internal_errors( $prev );

        $xpath = new \DOMXPath( $dom );

        // Text nodes (excluding script, style, code, etc.)
        $text_nodes = $xpath->query(
            '//text()[normalize-space(.) != ""]' .
            '[not(ancestor::script)]' .
            '[not(ancestor::style)]' .
            '[not(ancestor::textarea)]' .
            '[not(ancestor::code)]' .
            '[not(ancestor::pre)]' .
            self::no_translate_xpath()
        );

        if ( $text_nodes ) {
            foreach ( $text_nodes as $node ) {
                $text = trim( $node->nodeValue );
                if ( $this->is_translatable( $text ) ) {
                    $strings[] = $text;
                }
            }
        }

        // Attributes: alt, title, placeholder
        $attr_nodes = $xpath->query( '//*[@alt or @title or @placeholder]' );
        if ( $attr_nodes ) {
            foreach ( $attr_nodes as $node ) {
                foreach ( [ 'alt', 'title', 'placeholder' ] as $attr ) {
                    $val = trim( $node->getAttribute( $attr ) );
                    if ( $this->is_translatable( $val ) ) {
                        $strings[] = $val;
                    }
                }
            }
        }

        // Deduplicate
        return array_values( array_unique( $strings ) );
    }

    /**
     * Check if a string is translatable.
     */
    private function is_translatable( string $text ): bool {
        if ( empty( $text ) || strlen( $text ) < 2 ) {
            return false;
        }
        // Never send gettext wrappers to LT — they get corrupted (< → ■).
        if ( strpos( $text, 'transleti-gettext' ) !== false ) {
            return false;
        }
        if ( is_numeric( $text ) ) {
            return false;
        }
        if ( filter_var( $text, FILTER_VALIDATE_URL ) !== false ) {
            return false;
        }
        if ( ! preg_match( '/[a-zA-Z\x{00C0}-\x{024F}]/u', $text ) ) {
            return false;
        }
        // A bare date has nothing to translate and changes every day: it would
        // mint a new row daily and come back mangled. See is_only_a_date().
        if ( self::is_only_a_date( $text ) ) {
            return false;
        }
        return true;
    }

    /**
     * Get post types that should be auto-translated.
     *
     * Includes public CPTs plus known template CPTs whose content renders
     * into the frontend via hooks/shortcodes (GP Elements, Elementor
     * templates, reusable blocks). Those are registered public=false so they
     * wouldn't be caught by the plain get_post_types() call, but their text
     * ends up in every rendered page — proactive crawling avoids waiting
     * for render-time discovery.
     */
    private function get_translatable_post_types(): array {
        $types = get_post_types( [ 'public' => true ], 'names' );
        unset( $types['attachment'] );

        // Drop internal types that are public=true but not viewable on the
        // frontend (e.g. WooCommerce support-ticket messages). They have no
        // indexable page, so crawling them only burns LT calls and — when their
        // SEO meta can't translate — flips the "blocked >1h" flag with a false
        // alarm. Mirrors the SEO gate's is_gateable_post_type() check.
        foreach ( $types as $key => $name ) {
            if ( ! is_post_type_viewable( $name ) ) {
                unset( $types[ $key ] );
            }
        }

        $template_cpts = [ 'gp_elements', 'elementor_library', 'wp_block' ];
        foreach ( $template_cpts as $cpt ) {
            if ( post_type_exists( $cpt ) && ! isset( $types[ $cpt ] ) ) {
                $types[ $cpt ] = $cpt;
            }
        }

        return array_values( $types );
    }

    // ========================================================================
    // Progress tracking
    // ========================================================================

    /**
     * Get current batch progress.
     */
    public function get_progress(): array {
        $defaults = [
            'status'              => 'idle',      // idle, running, complete, error
            'lang_index'          => 0,            // Current language index (round-robin)
            'post_index'          => 0,            // Current post index within language
            'posts_translated'    => 0,
            'strings_translated'  => 0,
            'started_at'          => 0,
            'last_run'            => 0,
            'completed'           => false,
        ];

        $saved = get_option( self::OPTION_PROGRESS, [] );
        return wp_parse_args( $saved, $defaults );
    }

    /**
     * Save progress.
     */
    private function save_progress( array $progress ): void {
        update_option( self::OPTION_PROGRESS, $progress, false );
    }

    /**
     * Get total post count across all translatable post types.
     */
    public function get_total_posts(): int {
        $types = $this->get_translatable_post_types();
        $total = 0;
        foreach ( $types as $type ) {
            $counts = wp_count_posts( $type );
            $total += (int) ( $counts->publish ?? 0 );
        }
        return $total;
    }

    // ========================================================================
    // AJAX controls
    // ========================================================================

    /**
     * Start batch translation.
     */
    public function ajax_start(): void {
        check_ajax_referer( 'transleti_settings', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized' );
        }

        update_option( self::OPTION_ENABLED, true );

        $progress = $this->get_progress();
        if ( $progress['status'] !== 'running' ) {
            $progress['status']     = 'running';
            $progress['started_at'] = time();
            if ( $progress['completed'] ) {
                // Reset if previously completed
                $progress = [
                    'status'              => 'running',
                    'lang_index'          => 0,
                    'post_index'          => 0,
                    'posts_translated'    => 0,
                    'strings_translated'  => 0,
                    'started_at'          => time(),
                    'last_run'            => 0,
                    'completed'           => false,
                ];
            }
            $this->save_progress( $progress );
        }

        // Schedule cron
        if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
            wp_schedule_event( time(), 'every_minute', self::CRON_HOOK );
        }

        wp_send_json_success( $progress );
    }

    /**
     * Auto-start batch translation if MT is enabled and not already running.
     * Called automatically by Transleti_Core on admin_init.
     * Uses transient to prevent multiple restarts in same day.
     */
    public function auto_start_if_needed(): void {
        // Use transient to prevent multiple restarts within 5 minutes
        $transient = get_transient( 'transleti_auto_start_tried' );
        if ( $transient ) {
            return;
        }
        set_transient( 'transleti_auto_start_tried', true, 5 * MINUTE_IN_SECONDS );

        // Don't start if already enabled
        if ( get_option( self::OPTION_ENABLED, false ) ) {
            return;
        }

        // Check memory before starting
        if ( $this->is_memory_exhausted() ) {
            return;
        }

        $mt = Transleti_Core::get_instance()->get_component( 'machine_translator' );
        if ( ! $mt || ! $mt->is_available() ) {
            return;
        }

        // Enable and start
        update_option( self::OPTION_ENABLED, true );

        $progress = $this->get_progress();
        if ( $progress['status'] !== 'running' ) {
            $progress = [
                'status'              => 'running',
                'lang_index'          => 0,
                'post_index'          => 0,
                'posts_translated'    => 0,
                'strings_translated'  => 0,
                'started_at'          => time(),
                'last_run'            => 0,
                'completed'           => false,
            ];
            $this->save_progress( $progress );
        }

        // Schedule cron if not already scheduled
        if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
            wp_schedule_event( time(), 'every_minute', self::CRON_HOOK );
        }
    }

    /**
     * Stop batch translation.
     */
    public function ajax_stop(): void {
        check_ajax_referer( 'transleti_settings', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized' );
        }

        $this->stop();
        $progress = $this->get_progress();
        $progress['status'] = 'idle';
        $this->save_progress( $progress );

        wp_send_json_success( $progress );
    }

    /**
     * Reset batch progress.
     */
    public function ajax_reset(): void {
        check_ajax_referer( 'transleti_settings', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized' );
        }

        $this->stop();
        delete_option( self::OPTION_PROGRESS );

        wp_send_json_success( $this->get_progress() );
    }

    /**
     * Get batch status.
     */
    public function ajax_status(): void {
        check_ajax_referer( 'transleti_settings', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized' );
        }

        $progress = $this->get_progress();
        $progress['total_posts']  = $this->get_total_posts();
        $progress['total_langs']  = count( array_filter(
            $this->settings['translation_languages'],
            fn( $l ) => $l !== $this->settings['default_language']
        ) );

        $languages = Transleti_Core::get_instance()->get_component( 'languages' );
        $secondary = array_values( array_filter(
            $this->settings['translation_languages'],
            fn( $l ) => $l !== $this->settings['default_language']
        ) );
        $idx = $progress['lang_index'] ?? 0;
        $progress['current_language'] = $secondary[ $idx % count( $secondary ) ] ?? '';
        if ( $progress['current_language'] ) {
            $names = $languages->get_language_names( $progress['current_language'] );
            $progress['current_language_name'] = $names['english_name'] ?? $progress['current_language'];
        }

        wp_send_json_success( $progress );
    }

    /**
     * Stop cron and disable.
     */
    private function stop(): void {
        update_option( self::OPTION_ENABLED, false );
        $timestamp = wp_next_scheduled( self::CRON_HOOK );
        if ( $timestamp ) {
            wp_unschedule_event( $timestamp, self::CRON_HOOK );
        }
    }

    // ========================================================================
    // External Cron Service (api.transleti.com)
    // ========================================================================

    /**
     * Register this site with the external cron service.
     *
     * @return bool True if registered successfully.
     */
    public function register_cron_service(): bool {
        $response = wp_remote_post( self::CRON_API_URL . '/register', [
            'timeout' => 30,
            'headers' => [ 'Content-Type' => 'application/json' ],
            'body'    => wp_json_encode( [
			// get_option('home') and NOT home_url(). On a translated site home_url()
			// is FILTERED and returns the language-prefixed root — measured live:
			// http://site.com/en_us instead of https://site.com. The site was
			// identifying itself to the gateway under a URL that does not exist,
			// which breaks both the diagnostic report and the cron service.
                'site_url'  => get_option( 'home' ),
                'site_name' => get_bloginfo( 'name' ),
            ] ),
        ] );

        if ( is_wp_error( $response ) ) {
            return false;
        }

        $body = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( ! empty( $body['site_token'] ) ) {
            update_option( self::CRON_TOKEN_OPT, $body['site_token'] );
            return true;
        }

        return false;
    }

    /**
     * Unregister this site from the external cron service.
     */
    public function unregister_cron_service(): void {
        $token = get_option( self::CRON_TOKEN_OPT, '' );
        if ( empty( $token ) ) {
            return;
        }

        wp_remote_post( self::CRON_API_URL . '/unregister', [
            'timeout' => 15,
            'headers' => [ 'Content-Type' => 'application/json' ],
            'body'    => wp_json_encode( [
                'site_url' => get_option( 'home' ),
                'token'    => $token,
            ] ),
        ] );

        delete_option( self::CRON_TOKEN_OPT );
    }

    /**
     * AJAX: check external cron service status.
     */

    /**
     * Empty all translations for a specific language and restart batch.
     */
    /**
     * Languages whose gettext table can be examined for admin-only strings.
     *
     * @return array<string,string> storage key => language code
     */
    private function get_gettext_storage_keys(): array {
        $core      = Transleti_Core::get_instance();
        $languages = $core ? $core->get_component( 'languages' ) : null;
        if ( ! $languages ) {
            return [];
        }

        $default = $this->settings['default_language'] ?? 'en_US';
        $out     = [];
        foreach ( (array) ( $this->settings['translation_languages'] ?? [] ) as $lang ) {
            if ( $lang === $default ) {
                continue;
            }
            $storage = $languages->get_storage_key( $lang );
            if ( $storage ) {
                $out[ $storage ] = $lang;
            }
        }

        return $out;
    }

    /**
     * Count the strings that have never appeared on a public page.
     *
     * Deliberately reports rather than deletes. Two guards decide whether the
     * answer can be trusted at all:
     *
     *  - Tracking must have been running long enough for a crawl to have swept
     *    the site. Straight after the upgrade nothing is marked yet, so every
     *    string would look admin-only and the cleanup would wipe the lot.
     *  - A useful share of the table must already be marked. If a site's crawl
     *    is broken or has not reached this language, "never seen" means "not
     *    looked at yet", which is not the same thing.
     *
     * @return array{ready:bool,reason:string,total:int,seen:int,unseen:int,samples:array,per_language:array}
     */
    private function build_admin_strings_report(): array {
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        global $wpdb;

        $out = [
            'ready'        => false,
            'reason'       => '',
            'total'        => 0,
            'seen'         => 0,
            'unseen'       => 0,
            'samples'      => [],
            'per_language' => [],
        ];

        $since = (int) get_option( 'transleti_public_seen_since', 0 );
        if ( $since === 0 ) {
            $out['reason'] = __( 'Tracking has not started yet.', 'transleti-translator' );
            return $out;
        }

        $elapsed = time() - $since;
        foreach ( $this->get_gettext_storage_keys() as $storage => $lang ) {
            $table = $wpdb->prefix . 'transleti_gettext_' . $storage;
            $row = $wpdb->get_row( "SELECT COUNT(*) total, SUM(last_public > 0) seen FROM `{$table}`", ARRAY_A );
            if ( ! $row ) {
                continue;
            }
            $total = (int) $row['total'];
            $seen  = (int) $row['seen'];
            $out['total'] += $total;
            $out['seen']  += $seen;
            $out['per_language'][ $lang ] = [ 'total' => $total, 'seen' => $seen ];
        }

        $out['unseen'] = max( 0, $out['total'] - $out['seen'] );

        if ( $elapsed < self::ADMIN_STRINGS_MIN_TRACKING ) {
            $out['reason'] = __( 'Still gathering evidence — check back once the site has been crawled again.', 'transleti-translator' );
            return $out;
        }

        if ( $out['total'] === 0 || $out['seen'] < ( $out['total'] * self::ADMIN_STRINGS_MIN_SEEN_RATIO ) ) {
            $out['reason'] = __( 'Not enough of your site has been crawled yet to tell which strings are admin-only.', 'transleti-translator' );
            return $out;
        }

        $out['ready'] = true;
        $out['samples'] = $this->get_admin_strings_samples();

        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $out;
    }

    /**
     * A handful of never-seen strings, so the admin can sanity-check the list
     * before agreeing to delete anything.
     *
     * @return array<int,array{original:string,domain:string}>
     */
    private function get_admin_strings_samples(): array {
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        global $wpdb;

        $samples = [];
        foreach ( array_keys( $this->get_gettext_storage_keys() ) as $storage ) {
            $table = $wpdb->prefix . 'transleti_gettext_' . $storage;
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT original, domain FROM `{$table}`
                 WHERE last_public = 0 AND status NOT IN ( %d, %d )
                 ORDER BY id ASC LIMIT %d",
                Transleti_Query::HUMAN_REVIEWED,
                Transleti_Query::PREMIUM_TRANSLATED,
                self::ADMIN_STRINGS_SAMPLE
            ), ARRAY_A );
            foreach ( (array) $rows as $r ) {
                $samples[] = [
                    'original' => mb_substr( (string) $r['original'], 0, 80 ),
                    'domain'   => (string) $r['domain'],
                ];
            }
            if ( count( $samples ) >= self::ADMIN_STRINGS_SAMPLE ) {
                break;
            }
        }

        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return array_slice( $samples, 0, self::ADMIN_STRINGS_SAMPLE );
    }

    /**
     * Report on admin-only strings (read-only).
     */
    public function ajax_admin_strings_report(): void {
        $nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
        if ( $nonce === '' || ! wp_verify_nonce( $nonce, 'transleti_settings' ) ) {
            wp_send_json_error( [ 'message' => __( 'Security check failed.', 'transleti-translator' ) ] );
        }
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => __( 'You do not have permission to do this.', 'transleti-translator' ) ] );
        }

        wp_send_json_success( $this->build_admin_strings_report() );
    }

    /**
     * Delete the strings that have never appeared on a public page.
     *
     * Refuses unless the report says the evidence is trustworthy, and never
     * touches a string someone has translated by hand or that the premium
     * engine produced — those are worth keeping even if a crawl never saw them.
     */
    public function ajax_admin_strings_remove(): void {
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        global $wpdb;

        $nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
        if ( $nonce === '' || ! wp_verify_nonce( $nonce, 'transleti_settings' ) ) {
            wp_send_json_error( [ 'message' => __( 'Security check failed.', 'transleti-translator' ) ] );
        }
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => __( 'You do not have permission to do this.', 'transleti-translator' ) ] );
        }

        $report = $this->build_admin_strings_report();
        if ( empty( $report['ready'] ) ) {
            wp_send_json_error( [ 'message' => $report['reason'] ] );
        }

        $deleted = 0;
        foreach ( array_keys( $this->get_gettext_storage_keys() ) as $storage ) {
            $table = $wpdb->prefix . 'transleti_gettext_' . $storage;
            $n = $wpdb->query( $wpdb->prepare(
                "DELETE FROM `{$table}` WHERE last_public = 0 AND status NOT IN ( %d, %d )",
                Transleti_Query::HUMAN_REVIEWED,
                Transleti_Query::PREMIUM_TRANSLATED
            ) );
            if ( $n ) {
                $deleted += (int) $n;
            }
        }

        wp_send_json_success( [
            'deleted' => $deleted,
            /* translators: %s: number of strings removed */
            'message' => sprintf( __( 'Removed %s interface strings that never appear on your site.', 'transleti-translator' ), number_format_i18n( $deleted ) ),
        ] );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    public function ajax_empty_language(): void {
        // Verify nonce manually (AJAX sends 'nonce' not '_wpnonce').
        // wp_verify_nonce is pluggable, so the input must be unslashed and
        // sanitised before passing it in (per WP.org Plugin Review guidelines).
        $nonce = isset( $_POST['nonce'] )
            ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) )
            : '';
        if ( $nonce === '' || ! wp_verify_nonce( $nonce, 'transleti_settings' ) ) {
            wp_send_json_error( [ 'message' => __( 'Security check failed.', 'transleti-translator' ) ] );
        }

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => __( 'You do not have permission to do this.', 'transleti-translator' ) ] );
        }

        $lang = isset( $_POST['lang'] ) ? sanitize_text_field( wp_unslash( $_POST['lang'] ) ) : '';

        if ( empty( $lang ) ) {
            wp_send_json_error( [ 'message' => __( 'Language is required.', 'transleti-translator' ) ] );
        }

        // Get storage key for this language (distinguishes es_AR from es_ES)
        $core = Transleti_Core::get_instance();
        $languages = $core->get_component( 'languages' );
        $iso = $languages->get_iso_code( $lang );
        $storage_key = $languages->get_storage_key( $lang );

        if ( empty( $iso ) ) {
            wp_send_json_error( [
                'message' => sprintf(
                    /* translators: %s: language code */
                    __( 'Could not determine ISO code for language: %s', 'transleti-translator' ),
                    $lang
                ),
            ] );
        }

        // Defense-in-depth: storage_key is used as a SQL identifier suffix
        // (table name) below. Validate it strictly against an allowlist so
        // the value is provably safe for direct interpolation regardless of
        // future changes to get_storage_key().
        if ( ! preg_match( '/^[a-z0-9_]+$/', $storage_key ) ) {
            wp_send_json_error( [ 'message' => __( 'Invalid language identifier.', 'transleti-translator' ) ] );
        }

        global $wpdb;

        // Meta key uses storage_key so es_ES and es_AR have independent content hashes.
        // Table/gettext/transient names also use storage_key so each regional variant
        // has its own storage (es_AR → wp_transleti_dictionary_es_ar).
        $meta_key = '_transleti_content_hash_' . $storage_key;

        // Count before truncate. Tables built from $wpdb->prefix + storage_key (sanitized).
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
        $table = $wpdb->prefix . 'transleti_dictionary_' . $storage_key;
        $dict_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );

        $gettext_table = $wpdb->prefix . 'transleti_gettext_' . $storage_key;
        $gettext_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$gettext_table}`" );

        $hashes_count = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM `{$wpdb->postmeta}` WHERE meta_key = %s",
            $meta_key
        ) );

        // Delete translations from dictionary table (storage_key for regional variants)
        $wpdb->query( "TRUNCATE TABLE `{$table}`" );

        // Also clear gettext table if exists
        $wpdb->query( "TRUNCATE TABLE `{$gettext_table}`" );

        // Re-queue premium home translations for this language so
        // the home page is re-done with premium quality after the wipe, while the
        // rest of the site is re-translated by LibreTranslate as usual. We reset
        // the existing queue rows for this language back to pending; the cron
        // worker resubmits them and writes the results into the (now empty)
        // dictionary. Invalidating the global home hash also lets the render-time
        // capture re-enqueue any home strings that have no queue row yet.
        $premium_table = $wpdb->prefix . 'transleti_premium_queue';
        if ( (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $premium_table ) ) === $premium_table ) {
            $wpdb->query( $wpdb->prepare(
                "UPDATE `{$premium_table}` SET status = 0, attempts = 0, batch_id = NULL WHERE lang = %s",
                $storage_key
            ) );
            delete_option( 'transleti_premium_home_hash' );
            delete_option( 'transleti_premium_menu_hash' );
        }

        // Delete all translation hashes for this language
        $hashes_deleted = (int) $wpdb->delete(
            $wpdb->postmeta,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- admin action that resets one language; deletes by meta key on purpose.
            [ 'meta_key' => $meta_key ],
            [ '%s' ]
        );

        // Clear stuck-translation timestamps and retry counters so the admin notice resets.
        $wpdb->delete(
            $wpdb->postmeta,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- admin action that resets one language; deletes by meta key on purpose.
            [ 'meta_key' => '_transleti_blocked_since_' . $storage_key ],
            [ '%s' ]
        );
        $wpdb->delete(
            $wpdb->postmeta,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- admin action that resets one language; deletes by meta key on purpose.
            [ 'meta_key' => '_transleti_blocked_attempts_' . $storage_key ],
            [ '%s' ]
        );

        // Delete per-language transients. Use storage_key so es_AR transients
        // are independent from es_ES transients.
        $transients_deleted = (int) $wpdb->query( $wpdb->prepare(
            "DELETE FROM `{$wpdb->options}` WHERE option_name LIKE %s OR option_name LIKE %s",
            '_transient_transleti_' . $storage_key . '_%',
            '_transient_timeout_transleti_' . $storage_key . '_%'
        ) );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange

        // Flush OPcache so the PHP process picks up any code changes and
        // drops any in-memory translation arrays (safe to call, no-op if disabled).
        if ( function_exists( 'opcache_reset' ) ) {
            // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_opcache_reset
            @opcache_reset();
        }

        // Clear LSCache / WP object cache if enabled.
        wp_cache_flush();
        if ( function_exists( 'do_action' ) ) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache plugin hook.
            do_action( 'litespeed_purge_all' );
        }

        // Do NOT reset the global progress option here — doing so would show
        // every language as 0/x in the UI even though only this one was wiped.
        // Just nudge status back to running so the cron picks up the emptied
        // language on its next rotation. Counters stay as they were.
        $progress = get_option( self::OPTION_PROGRESS, [] );
        if ( ! is_array( $progress ) ) {
            $progress = [];
        }
        $progress['status']    = 'running';
        $progress['completed'] = false;
        $progress['last_run']  = time();
        update_option( self::OPTION_PROGRESS, $progress );

        wp_send_json_success( [
            'message' => sprintf(
                /* translators: 1: language code, 2: ISO code, 3: dictionary rows deleted, 4: gettext rows deleted, 5: hashes cleared, 6: transients cleared */
                __( 'Language %1$s (%2$s) emptied: %3$d dictionary, %4$d gettext, %5$d hashes, %6$d transients. OPcache/WP cache flushed. Translation will restart automatically.', 'transleti-translator' ),
                $lang,
                $iso,
                $dict_count,
                $gettext_count,
                $hashes_deleted,
                $transients_deleted
            ),
        ] );
    }
    public function ajax_cron_status(): void {
        check_ajax_referer( 'transleti_cron_status', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'Unauthorized' ] );
        }

        $response = wp_remote_get(
            self::CRON_API_URL . '/status?site_url=' . urlencode( get_option( 'home' ) ),
            [ 'timeout' => 15 ]
        );

        if ( is_wp_error( $response ) ) {
            wp_send_json_error( [
                'connected' => false,
                'message'   => $response->get_error_message(),
            ] );
        }

        $body = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( ! empty( $body['registered'] ) ) {
            wp_send_json_success( [
                'connected'        => true,
                'last_ping'        => $body['last_ping'] ?? null,
                'last_ping_status' => $body['last_ping_status'] ?? null,
            ] );
        } else {
            wp_send_json_error( [
                'connected' => false,
                'message'   => $body['message'] ?? __( 'Not registered', 'transleti-translator' ),
            ] );
        }
    }

    /**
     * Handle external cron setting change (called from sanitize_settings).
     */
    public function handle_external_cron_change( bool $enabled ): void {
        if ( $enabled ) {
            $this->register_cron_service();
        } else {
            $this->unregister_cron_service();
        }
    }
}
