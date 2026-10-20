<?php
/**
 * Polylang connector — background translation.
 *
 * Runs on its own cron tick and translates whatever Polylang is still missing,
 * so the site translates itself instead of waiting for someone to open each
 * post in each language.
 *
 * Deliberately conservative about time: a tick stops as soon as it has used its
 * budget, and the next one picks up where it left off. The server has to hold a
 * hundred sites doing this at once, so a run that never overruns matters more
 * than a run that finishes fast.
 *
 * @package Transleti
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Transleti_Polylang_Batch_Translator {

    /** WP-Cron hook name. */
    const CRON_HOOK = 'transleti_polylang_batch_translate';

    /** Posts translated per language per tick. */
    const BATCH_SIZE = 3;

    /** Taxonomy terms translated per language per tick (cheap: a name each). */
    const TERM_BATCH_SIZE = 5;

    /** Interface strings per language per tick. */
    const STRING_BATCH_SIZE = 20;

    /** Seconds a single tick may spend translating. */
    const TIME_BUDGET = 100;

    /** Lock so two overlapping ticks cannot translate the same post twice. */
    const LOCK_KEY = 'transleti_pll_batch_lock';

    /** @var Transleti_Polylang_Translator|null */
    private $translator = null;

    public function __construct() {
        add_action( self::CRON_HOOK, [ $this, 'auto_translate' ] );
        add_action( 'init', [ $this, 'ensure_cron_scheduled' ] );
        add_action( 'wp_loaded', [ $this, 'ensure_cron_scheduled' ] );
        add_filter( 'cron_schedules', [ $this, 'add_cron_interval' ] );

        // Editing the source must invalidate its translations, otherwise the
        // Spanish version silently drifts away from the English one.
        add_action( 'save_post', [ $this, 'flag_source_changed' ], 20, 2 );
    }

    private function translator(): Transleti_Polylang_Translator {
        if ( null === $this->translator ) {
            $this->translator = new Transleti_Polylang_Translator();
        }
        return $this->translator;
    }

    /* =====================================================================
     * Scheduling
     * ================================================================== */

    public function add_cron_interval( $schedules ) {
        if ( ! isset( $schedules['every_minute'] ) ) {
            $schedules['every_minute'] = [
                'interval' => 60,
                'display'  => __( 'Every Minute', 'transleti-translator' ),
            ];
        }
        return $schedules;
    }

    public function ensure_cron_scheduled(): void {
        if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
            wp_schedule_event( time(), 'every_minute', self::CRON_HOOK );
        }
    }

    /* =====================================================================
     * The tick
     * ================================================================== */

    public function auto_translate(): void {
        if ( ! Transleti_Mode::detector()->is_polylang() ) {
            return;
        }
        // A tick that is still running holds the lock; skipping is correct, the
        // next minute will carry on.
        if ( get_transient( self::LOCK_KEY ) ) {
            return;
        }
        set_transient( self::LOCK_KEY, time(), 10 * MINUTE_IN_SECONDS );

        $started   = time();
        $default   = pll_default_language();
        $targets   = array_values( array_diff( (array) pll_languages_list( [ 'fields' => 'slug' ] ), [ $default ] ) );
        $done      = 0;
        $retrans   = 0;
        $terms     = 0;
        $strings   = 0;
        $menus     = 0;

        try {
            foreach ( $targets as $slug ) {
                if ( ( time() - $started ) > self::TIME_BUDGET ) {
                    break;
                }

                // Phase 1 — content that has no translation yet.
                foreach ( $this->translator()->get_untranslated_posts( $slug, self::BATCH_SIZE ) as $source_id ) {
                    if ( ( time() - $started ) > self::TIME_BUDGET ) {
                        break 2;
                    }
                    if ( $this->translator()->translate_post( (int) $source_id, $slug ) ) {
                        $done++;
                    }
                }

                // Phase 2 — taxonomy terms. Before the stale pass, because a post
                // assigned to an untranslated category shows the source-language
                // term on the translated page, which is very visible.
                foreach ( $this->translator()->get_untranslated_terms( $slug, self::TERM_BATCH_SIZE ) as $term_id ) {
                    if ( ( time() - $started ) > self::TIME_BUDGET ) {
                        break 2;
                    }
                    if ( $this->translator()->translate_term( (int) $term_id, $slug ) ) {
                        $terms++;
                    }
                }

                // Phase 3 — navigation menus. One pass: once a language has its
                // menu registered for a location, it is left alone.
                if ( ( time() - $started ) <= self::TIME_BUDGET ) {
                    $menus += $this->translator()->translate_menus( $slug );
                }

                // Phase 4 — interface strings (theme and plugin labels). Cheap and
                // very visible: they are the buttons and notices around the content.
                if ( ( time() - $started ) <= self::TIME_BUDGET ) {
                    $strings += $this->translator()->translate_strings( $slug, self::STRING_BATCH_SIZE );
                }

                // Phase 5 — sources edited since their translation was made.
                foreach ( $this->get_stale_posts( $slug, self::BATCH_SIZE ) as $source_id ) {
                    if ( ( time() - $started ) > self::TIME_BUDGET ) {
                        break 2;
                    }
                    if ( $this->translator()->translate_post( (int) $source_id, $slug ) ) {
                        delete_post_meta( (int) $source_id, '_transleti_pll_stale' );
                        $retrans++;
                    }
                }
            }
        } finally {
            delete_transient( self::LOCK_KEY );
        }

        update_option( 'transleti_pll_last_run', [
            'time'         => current_time( 'mysql' ),
            'new'          => $done,
            'terms'        => $terms,
            'strings'      => $strings,
            'menus'        => $menus,
            'retranslated' => $retrans,
            'seconds'      => time() - $started,
        ], false );

        if ( $done || $retrans || $terms || $strings || $menus ) {
            transleti_log( sprintf(
                '[Transleti-PLL] Tick: %d new, %d terms, %d strings, %d menus, %d re-translated in %ds',
                $done, $terms, $strings, $menus, $retrans, time() - $started
            ) );
        }
    }

    /* =====================================================================
     * Re-translation
     * ================================================================== */

    /**
     * Mark a source post as needing re-translation when its text changes.
     *
     * Compares against the hash stored when it was last translated, so merely
     * opening and saving a post without editing it does not queue paid work.
     */
    public function flag_source_changed( $post_id, $post ): void {
        if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
            return;
        }
        if ( ! Transleti_Mode::detector()->is_polylang() || ! function_exists( 'pll_get_post_language' ) ) {
            return;
        }
        if ( pll_get_post_language( (int) $post_id ) !== pll_default_language() ) {
            return; // Only the source language drives re-translation.
        }

        $stored = (string) get_post_meta( $post_id, Transleti_Polylang_Translator::SOURCE_HASH_META, true );
        if ( '' === $stored ) {
            return; // Never translated yet — Phase 1 will pick it up.
        }
        if ( $stored !== $this->translator()->source_hash( $post ) ) {
            update_post_meta( $post_id, '_transleti_pll_stale', 1 );
        }
    }

    /**
     * Sources whose text changed after their translation was produced.
     *
     * @return int[]
     */
    private function get_stale_posts( string $target_slug, int $limit ): array {
        $ids = get_posts( [
            'post_type'        => 'any',
            'post_status'      => 'publish',
            'numberposts'      => $limit * 3,
            'fields'           => 'ids',
            'lang'             => pll_default_language(),
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- single lookup by an internal meta key, run in the background, not on page views.
            'meta_key'         => '_transleti_pll_stale',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- single lookup by an internal meta key, run in the background, not on page views.
            'meta_value'       => '1',
            'suppress_filters' => false,
        ] );

        $out = [];
        foreach ( $ids as $id ) {
            $t = pll_get_post_translations( (int) $id );
            if ( ! empty( $t[ $target_slug ] ) ) {
                $out[] = (int) $id;
                if ( count( $out ) >= $limit ) {
                    break;
                }
            }
        }
        return $out;
    }

    /* =====================================================================
     * Progress (used by the settings panel)
     * ================================================================== */

    /**
     * Per-language counts of translated vs total source content.
     *
     * @return array
     */
    public function get_progress(): array {
        $default = pll_default_language();
        $out     = [ 'total' => 0, 'per_language' => [] ];
        if ( ! $default ) {
            return $out;
        }

        $translator = $this->translator();
        $names      = pll_languages_list( [ 'fields' => 'name' ] );
        $slugs      = pll_languages_list( [ 'fields' => 'slug' ] );

        foreach ( (array) $slugs as $i => $slug ) {
            if ( $slug === $default ) {
                continue;
            }
            $pending = $translator->count_untranslated( $slug );
            $out['per_language'][ $slug ] = [
                'name'    => $names[ $i ] ?? $slug,
                'pending' => $pending,
            ];
        }
        return $out;
    }
}
