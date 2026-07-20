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
 * Term slug + name translation for taxonomies (post_tag, category).
 *
 * Mirrors the post slug translation in class-seo-pack.php but operates on
 * taxonomy terms. One canonical term in the default language with translated
 * slug + name stored as term meta per ISO code (`_transleti_term_slug_{iso}`,
 * `_transleti_term_name_{iso}`).
 *
 * Why per-term translation matters: WordPress routes /tag/foo/ to the term
 * whose slug matches "foo". Without this layer, the URL stays in English on
 * translated pages (/pt-br/tag/wordpress/) and the displayed term name also
 * stays English in archives, breadcrumbs, and tag clouds — both bad for
 * regional SEO and reader experience.
 */
class Transleti_Term_Translator {

    private array $settings;

    /**
     * Taxonomies we translate. Filterable so future taxonomies (custom CPT
     * taxonomies, WC product_tag/product_cat) can opt in.
     */
    private const DEFAULT_TAXONOMIES = [ 'post_tag', 'category' ];

    public function __construct( array $settings ) {
        $this->settings = $settings;
    }

    public function register_hooks(): void {
        if ( ( $this->settings['translate_slugs'] ?? 'no' ) !== 'yes' ) {
            return;
        }

        // Auto-translate when a term is created or edited (admin context).
        add_action( 'created_term', [ $this, 'maybe_translate_term' ], 20, 3 );
        add_action( 'edited_term',  [ $this, 'maybe_translate_term' ], 20, 3 );

        // Frontend: rewrite outgoing term URLs to translated slugs.
        add_filter( 'term_link', [ $this, 'translate_term_link' ], 10, 3 );

        // Frontend: incoming /pt-br/tag/{translated-slug}/ → original slug
        // so WP routing finds the canonical term.
        add_filter( 'request', [ $this, 'translate_incoming_request' ], 1 );

        // Frontend: substitute term name with translated version on display.
        add_filter( 'get_term', [ $this, 'translate_term_name' ], 10, 2 );
        add_filter( 'get_terms', [ $this, 'translate_term_names_collection' ], 10, 4 );

        // Frontend: 301 the original (default-lang) slug to the translated
        // slug when a translation exists. Without this, Google sees both
        // /pt-br/tag/api-translate/ and /pt-br/tag/traduzir-api/ as 200s
        // and treats the page as duplicated.
        add_action( 'template_redirect', [ $this, 'maybe_redirect_to_translated_slug' ], 5 );
    }

    /* ----------------------------------------------------------------- *
     * Storage helpers
     * ----------------------------------------------------------------- */

    public function get_translated_slug( int $term_id, string $lang_iso ): string {
        $slug = get_term_meta( $term_id, '_transleti_term_slug_' . $lang_iso, true );
        return is_string( $slug ) ? $slug : '';
    }

    public function get_translated_name( int $term_id, string $lang_iso ): string {
        $name = get_term_meta( $term_id, '_transleti_term_name_' . $lang_iso, true );
        return is_string( $name ) ? $name : '';
    }

    public function save_translated_slug( int $term_id, string $lang_iso, string $slug, string $taxonomy ): void {
        $slug = sanitize_title( $slug );
        if ( $slug === '' ) {
            return;
        }
        $slug = $this->ensure_unique_slug( $slug, $term_id, $lang_iso, $taxonomy );
        update_term_meta( $term_id, '_transleti_term_slug_' . $lang_iso, $slug );
    }

    public function save_translated_name( int $term_id, string $lang_iso, string $name ): void {
        $name = trim( wp_strip_all_tags( $name ) );
        if ( $name === '' ) {
            return;
        }
        update_term_meta( $term_id, '_transleti_term_name_' . $lang_iso, $name );
    }

    /**
     * Ensure the translated slug is unique for the given language and taxonomy.
     * Collisions are extremely rare in practice (translated slugs differ per
     * canonical term) but we still defend against them by appending -2, -3, etc.
     */
    private function ensure_unique_slug( string $slug, int $term_id, string $lang_iso, string $taxonomy ): string {
        global $wpdb;
        $original = $slug;
        $counter  = 1;
        $meta_key = '_transleti_term_slug_' . $lang_iso;

        while ( true ) {
            // Translated-slug collision check (another term in same language).
            // get_terms() can't filter on termmeta value + exclude self in a single
            // query without firing a meta_query (which is itself a JOIN of the same
            // shape). Write-path: NOT cached — a stale cache here would let two
            // terms share a translated slug and silently break per-language routing.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- justified above.
            $exists = (int) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT tm.term_id FROM {$wpdb->termmeta} tm
                     JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = tm.term_id
                     WHERE tm.meta_key = %s AND tm.meta_value = %s AND tm.term_id <> %d AND tt.taxonomy = %s
                     LIMIT 1",
                    $meta_key, $slug, $term_id, $taxonomy
                )
            );
            // Native slug collision check (would shadow the translation in routing).
            // get_term_by('slug', ...) returns one term but can't exclude $term_id
            // in the SQL, forcing a fetch-then-filter that defeats the LIMIT 1.
            // Write-path: NOT cached for the same reason as above.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- justified above.
            $native_exists = (int) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT t.term_id FROM {$wpdb->terms} t
                     JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
                     WHERE t.slug = %s AND t.term_id <> %d AND tt.taxonomy = %s
                     LIMIT 1",
                    $slug, $term_id, $taxonomy
                )
            );
            if ( ! $exists && ! $native_exists ) {
                break;
            }
            $counter++;
            $slug = $original . '-' . $counter;
        }
        return $slug;
    }

    /* ----------------------------------------------------------------- *
     * Auto-translate on save
     * ----------------------------------------------------------------- */

    public function maybe_translate_term( int $term_id, int $tt_id, string $taxonomy ): void {
        if ( ! in_array( $taxonomy, $this->get_taxonomies(), true ) ) {
            return;
        }

        $core      = Transleti_Core::get_instance();
        $mt        = $core->get_component( 'machine_translator' );
        $languages = $core->get_component( 'languages' );
        if ( ! $mt || ! $languages || ! $mt->is_available() ) {
            return;
        }

        $term = get_term( $term_id, $taxonomy );
        if ( ! $term || is_wp_error( $term ) ) {
            return;
        }

        $source_lang = $this->settings['default_language'] ?? 'en_US';
        $publish     = $this->settings['publish_languages'] ?? $this->settings['translation_languages'] ?? [];

        foreach ( $publish as $target_lang ) {
            if ( $target_lang === $source_lang ) {
                continue;
            }
            $iso      = $languages->get_iso_code( $target_lang );
            $same_key = '_transleti_term_same_' . $iso;

            // Skip if already translated.
            if ( $this->get_translated_name( $term_id, $iso ) !== '' ) {
                continue;
            }

            // Skip if we already established that the machine translation is
            // identical to the source in this language (a brand name, or a word
            // that is the same — e.g. "Uncategorized"). Keyed to the source name
            // so renaming the term re-attempts it. Without this the engine is
            // re-hit on every term edit for a result that never changes.
            if ( get_term_meta( $term_id, $same_key, true ) === md5( $term->name ) ) {
                continue;
            }

            $translated_name = $mt->translate_single( $term->name, $target_lang, $source_lang );
            if ( ! $translated_name || $translated_name === $term->name ) {
                update_term_meta( $term_id, $same_key, md5( $term->name ) );
                continue;
            }

            // Real translation landed — clear any stale "same" marker and store.
            delete_term_meta( $term_id, $same_key );
            $this->save_translated_name( $term_id, $iso, $translated_name );
            $this->save_translated_slug( $term_id, $iso, $translated_name, $taxonomy );
        }
    }

    /* ----------------------------------------------------------------- *
     * Frontend filters
     * ----------------------------------------------------------------- */

    /**
     * Replace the term slug in a term URL with its translated equivalent.
     */
    public function translate_term_link( string $url, $term, string $taxonomy ): string {
        if ( ! in_array( $taxonomy, $this->get_taxonomies(), true ) ) {
            return $url;
        }
        global $transleti_current_language;
        if ( empty( $transleti_current_language ) || $transleti_current_language === ( $this->settings['default_language'] ?? '' ) ) {
            return $url;
        }
        $term_id = is_object( $term ) ? (int) $term->term_id : (int) $term;
        if ( ! $term_id ) {
            return $url;
        }
        $iso = $this->iso_for_lang( $transleti_current_language );
        if ( $iso === '' ) {
            return $url;
        }
        $translated = $this->get_translated_slug( $term_id, $iso );
        if ( $translated === '' ) {
            return $url;
        }
        $original_slug = is_object( $term ) ? $term->slug : ( get_term( $term_id, $taxonomy )->slug ?? '' );
        if ( $original_slug === '' ) {
            return $url;
        }
        return str_replace( '/' . $original_slug . '/', '/' . $translated . '/', $url );
    }

    /**
     * Map an incoming translated slug back to the canonical term slug so WP
     * routing can find the right term object. Mirrors what SEO_Pack does for
     * post slugs.
     */
    public function translate_incoming_request( $query_vars ) {
        if ( ! is_array( $query_vars ) ) {
            return $query_vars;
        }
        if ( is_admin() ) {
            return $query_vars;
        }
        global $transleti_current_language;
        if ( empty( $transleti_current_language ) || $transleti_current_language === ( $this->settings['default_language'] ?? '' ) ) {
            return $query_vars;
        }
        $iso = $this->iso_for_lang( $transleti_current_language );
        if ( $iso === '' ) {
            return $query_vars;
        }

        // Map per-taxonomy query var → taxonomy name. WP uses 'tag' for
        // post_tag, 'category_name' for category, 'taxonomy/term' for custom.
        $map = [
            'tag'           => 'post_tag',
            'category_name' => 'category',
        ];
        foreach ( $map as $qv => $taxonomy ) {
            if ( ! empty( $query_vars[ $qv ] ) && is_string( $query_vars[ $qv ] ) ) {
                $original = $this->find_original_slug( $query_vars[ $qv ], $taxonomy, $iso );
                if ( $original !== null && $original !== $query_vars[ $qv ] ) {
                    $query_vars[ $qv ] = $original;
                }
            }
        }

        // Custom taxonomy via 'taxonomy' + 'term' query vars.
        if ( ! empty( $query_vars['taxonomy'] ) && ! empty( $query_vars['term'] )
             && in_array( $query_vars['taxonomy'], $this->get_taxonomies(), true )
             && is_string( $query_vars['term'] )
        ) {
            $original = $this->find_original_slug( $query_vars['term'], $query_vars['taxonomy'], $iso );
            if ( $original !== null && $original !== $query_vars['term'] ) {
                $query_vars['term'] = $original;
            }
        }

        return $query_vars;
    }

    /**
     * If the visitor landed on /{lang}/tag/{original-slug}/ but a translated
     * slug exists for this language, 301 them to /{lang}/tag/{translated}/.
     * Mirrors how WP's redirect_canonical handles slug normalisation.
     */
    public function maybe_redirect_to_translated_slug(): void {
        if ( is_admin() || ! is_tax() && ! is_category() && ! is_tag() ) {
            return;
        }
        global $transleti_current_language;
        if ( empty( $transleti_current_language ) || $transleti_current_language === ( $this->settings['default_language'] ?? '' ) ) {
            return;
        }
        $term = get_queried_object();
        if ( ! $term || empty( $term->term_id ) || empty( $term->taxonomy ) ) {
            return;
        }
        if ( ! in_array( $term->taxonomy, $this->get_taxonomies(), true ) ) {
            return;
        }
        $iso = $this->iso_for_lang( $transleti_current_language );
        if ( $iso === '' ) {
            return;
        }
        $translated = $this->get_translated_slug( (int) $term->term_id, $iso );
        if ( $translated === '' || $translated === $term->slug ) {
            return;
        }

        // The visitor is already on the translated slug if the last path
        // segment of REQUEST_URI matches the translated slug. url_converter
        // already stripped /{lang}/ but the trailing /tag/{slug}/ is intact,
        // so checking the slug segment is reliable (a full-path compare would
        // wrongly differ because of the stripped prefix and trigger a loop).
        $request_path = isset( $_SERVER['REQUEST_URI'] )
            ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH )
            : '';
        $segments  = array_values( array_filter( explode( '/', $request_path ) ) );
        $last_seg  = $segments ? end( $segments ) : '';
        if ( $last_seg === $translated ) {
            return;
        }

        // Use get_term_link so the URL goes through our term_link filter
        // (slug rewrite) AND home_url filter (language prefix).
        $target = get_term_link( $term );
        if ( is_wp_error( $target ) || empty( $target ) ) {
            return;
        }
        wp_safe_redirect( $target, 301 );
        exit;
    }

    /**
     * Reverse lookup: given a translated slug, return the canonical term slug
     * (or null if not found).
     */
    private function find_original_slug( string $translated_slug, string $taxonomy, string $iso ): ?string {
        $cache_key = 'transleti_term_origslug_' . md5( $iso . '|' . $taxonomy . '|' . $translated_slug );
        $cached    = wp_cache_get( $cache_key, 'transleti' );
        if ( $cached !== false ) {
            return $cached === '' ? null : $cached;
        }

        global $wpdb;
        // Reverse lookup translated-slug → term_id via plugin-specific termmeta.
        // No core API does this (get_terms with meta_query would be the same JOIN
        // and load full term objects). Result is short-cached per slug so repeat
        // hits (bots crawling category archives) skip the query.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- justified above; caching handled.
        $term_id = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT tm.term_id FROM {$wpdb->termmeta} tm
                 JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = tm.term_id
                 WHERE tm.meta_key = %s AND tm.meta_value = %s AND tt.taxonomy = %s
                 LIMIT 1",
                '_transleti_term_slug_' . $iso, $translated_slug, $taxonomy
            )
        );
        if ( ! $term_id ) {
            wp_cache_set( $cache_key, '', 'transleti', 5 * MINUTE_IN_SECONDS );
            return null;
        }
        $term = get_term( $term_id, $taxonomy );
        if ( ! $term || is_wp_error( $term ) ) {
            wp_cache_set( $cache_key, '', 'transleti', 5 * MINUTE_IN_SECONDS );
            return null;
        }
        wp_cache_set( $cache_key, $term->slug, 'transleti', 5 * MINUTE_IN_SECONDS );
        return $term->slug;
    }

    /**
     * Substitute the term name on the way out of get_term() so archives,
     * breadcrumbs, tag clouds, etc. show the translated name without each
     * caller having to know about translation.
     */
    public function translate_term_name( $term, string $taxonomy ) {
        if ( ! is_object( $term ) || empty( $term->term_id ) ) {
            return $term;
        }
        if ( ! in_array( $taxonomy, $this->get_taxonomies(), true ) ) {
            return $term;
        }
        if ( is_admin() ) {
            return $term;
        }
        global $transleti_current_language;
        if ( empty( $transleti_current_language ) || $transleti_current_language === ( $this->settings['default_language'] ?? '' ) ) {
            return $term;
        }
        $iso = $this->iso_for_lang( $transleti_current_language );
        if ( $iso === '' ) {
            return $term;
        }
        $name = $this->get_translated_name( (int) $term->term_id, $iso );
        if ( $name !== '' ) {
            $term->name = $name;
        }
        return $term;
    }

    /**
     * Same idea as translate_term_name but for collections returned by
     * get_terms() — wp_get_object_terms triggers this path for tag clouds
     * and post-meta-driven term lists.
     */
    public function translate_term_names_collection( $terms, $taxonomies, $args, $term_query ) {
        if ( ! is_array( $terms ) ) {
            return $terms;
        }
        if ( is_admin() ) {
            return $terms;
        }
        global $transleti_current_language;
        if ( empty( $transleti_current_language ) || $transleti_current_language === ( $this->settings['default_language'] ?? '' ) ) {
            return $terms;
        }
        $iso = $this->iso_for_lang( $transleti_current_language );
        if ( $iso === '' ) {
            return $terms;
        }
        $our_taxes = $this->get_taxonomies();
        foreach ( $terms as $term ) {
            if ( ! is_object( $term ) || empty( $term->term_id ) || empty( $term->taxonomy ) ) {
                continue;
            }
            if ( ! in_array( $term->taxonomy, $our_taxes, true ) ) {
                continue;
            }
            $name = $this->get_translated_name( (int) $term->term_id, $iso );
            if ( $name !== '' ) {
                $term->name = $name;
            }
        }
        return $terms;
    }

    /* ----------------------------------------------------------------- *
     * Internal helpers
     * ----------------------------------------------------------------- */

    private function get_taxonomies(): array {
        /**
         * Filter taxonomies the term translator operates on.
         *
         * @param string[] $taxonomies Default: post_tag + category.
         */
        return (array) apply_filters( 'transleti_translated_taxonomies', self::DEFAULT_TAXONOMIES );
    }

    private function iso_for_lang( string $lang ): string {
        $languages = Transleti_Core::get_instance()->get_component( 'languages' );
        if ( ! $languages ) {
            return '';
        }
        $iso = $languages->get_iso_code( $lang );
        return is_string( $iso ) ? $iso : '';
    }

    /**
     * One-shot backfill: translate every existing term across all configured
     * languages. Idempotent — skips terms already translated. Intended to be
     * called from a migration script after the plugin is updated, or by an
     * admin button.
     *
     * @return array{processed:int, translated:int, skipped:int}
     */
    public function backfill_all_terms(): array {
        $stats = [ 'processed' => 0, 'translated' => 0, 'skipped' => 0 ];
        foreach ( $this->get_taxonomies() as $taxonomy ) {
            $terms = get_terms( [
                'taxonomy'   => $taxonomy,
                'hide_empty' => false,
                'fields'     => 'ids',
            ] );
            if ( is_wp_error( $terms ) ) {
                continue;
            }
            foreach ( $terms as $term_id ) {
                $stats['processed']++;
                $term = get_term( (int) $term_id, $taxonomy );
                if ( ! $term || is_wp_error( $term ) ) {
                    $stats['skipped']++;
                    continue;
                }

                $core      = Transleti_Core::get_instance();
                $mt        = $core->get_component( 'machine_translator' );
                $languages = $core->get_component( 'languages' );
                if ( ! $mt || ! $languages || ! $mt->is_available() ) {
                    $stats['skipped']++;
                    continue;
                }

                $source_lang = $this->settings['default_language'] ?? 'en_US';
                $publish     = $this->settings['publish_languages'] ?? $this->settings['translation_languages'] ?? [];
                $did_any     = false;

                foreach ( $publish as $target_lang ) {
                    if ( $target_lang === $source_lang ) {
                        continue;
                    }
                    $iso = $languages->get_iso_code( $target_lang );
                    if ( $this->get_translated_name( (int) $term->term_id, $iso ) !== '' ) {
                        continue;
                    }
                    $translated_name = $mt->translate_single( $term->name, $target_lang, $source_lang );
                    if ( ! $translated_name || $translated_name === $term->name ) {
                        continue;
                    }
                    $this->save_translated_name( (int) $term->term_id, $iso, $translated_name );
                    $this->save_translated_slug( (int) $term->term_id, $iso, $translated_name, $taxonomy );
                    $did_any = true;
                }

                if ( $did_any ) {
                    $stats['translated']++;
                } else {
                    $stats['skipped']++;
                }
            }
        }
        return $stats;
    }
}
