<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// This file makes intentional direct database queries (custom tables and
// performance-sensitive lookups) for which no caching-friendly WordPress API
// fits the plugin's needs. Plugin Check's DirectDatabaseQuery notices are
// acknowledged for the whole file; SQL is still built with $wpdb->prepare().
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Trial purge — empties the stored translations when a free trial ends WITHOUT
 * any payment, so the 7-day trial cannot be used to translate a whole site and
 * keep it for free.
 *
 * Two independent locks make this safe to run on customer sites:
 *
 *   1. PERMANENT local lock (`transleti_paid_once`). The first time the gateway
 *      confirms a real payment (`paid_ever`), we set this option forever. Once
 *      set, the purge code path is dead — a paying customer can never be purged,
 *      no matter what the API later reports (even a bug or outage).
 *
 *   2. SERVER-AUTHORITATIVE signal (`purge_eligible`). The purge only fires on a
 *      positive flag from api.transleti.com, which is true ONLY when the trial
 *      ended (+ grace window) AND no real payment ever existed. Anything we can't
 *      confirm — gateway unreachable, missing key, still in trial, within grace —
 *      defaults to false → no purge (fail-safe, same posture as the API gate).
 *
 * Originals registries (transleti_original_strings / transleti_gettext_originals)
 * are kept: they are source strings, not translations. Only the per-language
 * dictionary/gettext tables and image translations are emptied.
 *
 * Kill-switch (wp-config.php): define('TRANSLETI_TRIAL_PURGE_ENABLED', false);
 */
class Transleti_Trial_Purge {

    /** Minimum gap between evaluations (cheap, but no point hammering the gateway). */
    private const CHECK_THROTTLE = 6 * HOUR_IN_SECONDS;

    private array $settings;

    public function __construct( array $settings ) {
        $this->settings = $settings;
    }

    private static function enabled(): bool {
        // Trial retired 2026-07-17 (replaced by a 14-day money-back guarantee).
        // The translation-purge feature is permanently DISABLED: a user's
        // translations are always theirs (see public FAQ/Terms). The gateway
        // also no longer emits purge_eligible, so this is belt-and-suspenders.
        // The class is kept inert for now and will be removed in a later cleanup.
        return false;
    }

    /**
     * Throttled entry point. Hooked on the batch cron tick and admin_init so it
     * runs whether or not wp-cron is healthy, but at most once every few hours.
     */
    public function maybe_run(): void {
        if ( ! self::enabled() ) {
            return;
        }
        // Fast permanent exit before doing anything else.
        if ( get_option( 'transleti_paid_once' ) ) {
            return;
        }
        if ( get_transient( 'transleti_trial_purge_check' ) ) {
            return;
        }
        set_transient( 'transleti_trial_purge_check', 1, self::CHECK_THROTTLE );
        $this->run();
    }

    /**
     * Evaluate the gateway flags and purge once if (and only if) the trial has
     * lapsed unpaid. Safe to call directly (used by tests).
     */
    public function run(): void {
        if ( ! self::enabled() || get_option( 'transleti_paid_once' ) ) {
            return;
        }

        $api_key = trim( (string) ( $this->settings['api_key'] ?? '' ) );
        if ( $api_key === '' ) {
            return; // no key → nothing we can assert.
        }

        $status = ( new Transleti_Api_Client( $api_key ) )->check_status();

        // A confirmed real payment arms the permanent lock and stops forever.
        if ( ! empty( $status['paid_ever'] ) ) {
            update_option( 'transleti_paid_once', time(), true );
            delete_option( 'transleti_trial_purged' );
            return;
        }

        // Only act on a positive, gateway-authoritative purge signal.
        if ( empty( $status['purge_eligible'] ) ) {
            return;
        }

        // Already purged for this lapsed trial — don't re-run DELETE/log each tick.
        if ( get_option( 'transleti_trial_purged' ) ) {
            return;
        }

        $rows = $this->purge_translations();
        update_option( 'transleti_trial_purged', time(), true );
        $this->log( sprintf( 'Trial ended unpaid — emptied %d translation rows.', $rows ) );
    }

    /**
     * Empty the per-language dictionary + gettext tables and the image
     * translations table. Returns the number of rows removed.
     *
     * Uses DELETE (not TRUNCATE) because some managed-MySQL hosts deny the DROP
     * privilege that TRUNCATE requires.
     */
    public function purge_translations(): int {
        global $wpdb;

        $total           = 0;
        $gettext_keep    = $wpdb->prefix . 'transleti_gettext_originals'; // source strings, keep.

        // Direct queries on the plugin's own custom tables. Table names are not
        // valid query placeholders and are built only from $wpdb->prefix plus a
        // hardcoded base (or returned by SHOW TABLES) — never from user input —
        // so interpolation is safe. There is no object cache to invalidate here.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        foreach ( [ 'transleti_dictionary_', 'transleti_gettext_' ] as $base ) {
            $like   = $wpdb->esc_like( $wpdb->prefix . $base ) . '%';
            $tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) );
            foreach ( (array) $tables as $table ) {
                if ( $table === $gettext_keep ) {
                    continue; // never wipe the originals registry.
                }
                $total += (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
                $wpdb->query( "DELETE FROM `{$table}`" );
            }
        }

        $images = $wpdb->prefix . 'transleti_image_translations';
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $images ) ) === $images ) {
            $total += (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$images}`" );
            $wpdb->query( "DELETE FROM `{$images}`" );
        }
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter

        return $total;
    }

    private function log( string $msg ): void {
        $entry = '[' . gmdate( 'Y-m-d H:i:s' ) . '] ' . $msg;
        update_option( 'transleti_trial_purge_log', $entry, false );
        if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- diagnostic only, gated behind WP_DEBUG.
            error_log( 'transleti-trial-purge: ' . $msg );
        }
    }
}
