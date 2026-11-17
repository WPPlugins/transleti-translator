<?php
/**
 * Polylang connector — post translation.
 *
 * Polylang is architecturally close to WPML: every language keeps its own post,
 * and the posts are tied together in a translation group. It is NOT like
 * TranslatePress, which stores strings in its own tables and leaves a single
 * post. So this mirrors the WPML adapter, not the TranslatePress one.
 *
 * Where it differs from WPML, and why the code is much smaller: Polylang exposes
 * a small, documented API (`pll_*`) and stores the whole group as one serialised
 * term, so there is no need to write to its tables, no MO files to regenerate,
 * and no "translate everything" mode fighting us for control.
 *
 * Everything goes through Transleti_Engine_Adapter, so the billing gate, the
 * do-not-translate list, the script guards and the premium (home) translations
 * apply here exactly as they do in the other two connectors.
 *
 * @package Transleti
 */

// All in One SEO 4.x keeps per-post SEO in its own table, which WordPress
// exposes no API for, so this file queries it directly. The table name is a
// fixed prefix + AIOSEO's own name and every value is bound with prepare().
// Disabled at FILE level on purpose: a local disable/enable pair re-enables the
// sniff for the rest of the file, which is exactly what left the queries below
// unprotected and produced 11 Plugin Check warnings.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Transleti_Polylang_Translator {

    /** Post meta marking a translation this plugin produced (and when). */
    const TRANSLATED_META = '_transleti_translated';

    /** Hash of the source content the current translation was made from. */
    const SOURCE_HASH_META = '_transleti_content_md5';

    /** Meta keys that must never be copied onto the translated post. */
    private const SKIP_META = [
        '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date',
        self::TRANSLATED_META, self::SOURCE_HASH_META,
    ];

    /** @var Transleti_Engine_Adapter */
    private $api;

    public function __construct( $api = null ) {
        $this->api = $api ?: Transleti_Engine_Adapter::from_settings( 'polylang' );
    }

    /* =====================================================================
     * Discovery
     * ================================================================== */

    /**
     * Source posts that still have no translation in the given language.
     *
     * Asks Polylang which post types it is set to translate rather than assuming
     * a list, so the site owner's configuration decides — including custom post
     * types and, once enabled, WooCommerce products.
     *
     * @param string $target_slug Polylang language slug ('es').
     * @param int    $limit
     * @return int[] Source post IDs.
     */
    public function get_untranslated_posts( string $target_slug, int $limit = 20 ): array {
        $source_slug = pll_default_language();
        if ( ! $source_slug || $source_slug === $target_slug ) {
            return [];
        }

        $types = array_keys( (array) PLL()->model->get_translated_post_types() );
        // Polylang lists internal types (templates, navigation, reusable blocks)
        // as translatable. Those are site plumbing, not content anyone reads, and
        // translating them wastes the engine and pollutes the progress count.
        $types = array_values( array_diff( $types, [
            'wp_block', 'wp_navigation', 'wp_template', 'wp_template_part',
            'wp_global_styles', 'attachment', 'elementor_library', 'elementor-hf',
        ] ) );
        if ( empty( $types ) ) {
            return [];
        }

        // Walk the source posts in pages until enough untranslated ones are found.
        // Taking a single window of "limit × N" and filtering it looks equivalent
        // and is not: once the first posts in that window are translated, the
        // window returns nothing while later posts are still pending, and the
        // language stalls at a number that never goes down.
        $out    = [];
        $offset = 0;
        $page   = 100;
        $guard  = 0;

        while ( count( $out ) < $limit && $guard++ < 200 ) {
            $ids = get_posts( [
                'post_type'        => $types,
                'post_status'      => 'publish',
                'numberposts'      => $page,
                'offset'           => $offset,
                'fields'           => 'ids',
                'orderby'          => 'ID',
                'order'            => 'ASC',
                'lang'             => $source_slug, // Polylang query arg
                'suppress_filters' => false,
            ] );
            if ( empty( $ids ) ) {
                break; // No more source content.
            }
            $offset += $page;

            foreach ( $ids as $id ) {
                $translations = pll_get_post_translations( (int) $id );
                if ( empty( $translations[ $target_slug ] ) ) {
                    $out[] = (int) $id;
                    if ( count( $out ) >= $limit ) {
                        break 2;
                    }
                }
            }
        }
        return $out;
    }

    /** How many source posts are still missing a translation in this language. */
    public function count_untranslated( string $target_slug ): int {
        return count( $this->get_untranslated_posts( $target_slug, PHP_INT_MAX > 0 ? 10000 : 100 ) );
    }

    /* =====================================================================
     * Translation
     * ================================================================== */

    /**
     * Translate one source post into one language, creating and linking the
     * translated post. Returns the translated post ID, or null on failure.
     *
     * @param int    $source_id
     * @param string $target_slug Polylang language slug.
     */
    public function translate_post( int $source_id, string $target_slug ): ?int {
        $source = get_post( $source_id );
        if ( ! $source ) {
            return null;
        }

        $source_slug = pll_default_language();
        if ( ! $source_slug || $source_slug === $target_slug ) {
            return null;
        }

        // Never translate a post into its own language, and never let a
        // translation act as a source — that is how translated text ends up
        // stored as an original.
        $post_lang = pll_get_post_language( $source_id );
        if ( $post_lang && $post_lang !== $source_slug ) {
            return null;
        }

        $src_code = $this->lt_code( $source_slug );
        $tgt_code = $this->lt_code( $target_slug );
        if ( '' === $src_code || '' === $tgt_code || $src_code === $tgt_code ) {
            return null;
        }

        $existing = pll_get_post_translations( $source_id );
        $target_id = isset( $existing[ $target_slug ] ) ? (int) $existing[ $target_slug ] : 0;

        // --- text ---------------------------------------------------------
        $title   = (string) $source->post_title;
        $excerpt = (string) $source->post_excerpt;

        $short = [];
        if ( '' !== trim( $title ) ) {
            $short['title'] = $title;
        }
        if ( '' !== trim( $excerpt ) ) {
            $short['excerpt'] = $excerpt;
        }
        $short_out = $short ? $this->api->translate_batch( $short, $src_code, $tgt_code ) : [];

        $new_title   = isset( $short_out['title'] ) && '' !== trim( (string) $short_out['title'] )
            ? (string) $short_out['title'] : $title;
        $new_excerpt = isset( $short_out['excerpt'] ) ? (string) $short_out['excerpt'] : $excerpt;

        $is_elementor = 'builder' === get_post_meta( $source_id, '_elementor_edit_mode', true );
        $new_content  = $this->translate_content( (string) $source->post_content, $src_code, $tgt_code );

        // --- create or update ---------------------------------------------
        $data = [
            'post_title'   => $new_title,
            'post_content' => $new_content,
            'post_excerpt' => $new_excerpt,
            'post_status'  => $source->post_status,
            'post_type'    => $source->post_type,
            'post_author'  => $source->post_author,
            'post_parent'  => $this->translated_parent( (int) $source->post_parent, $target_slug ),
            'menu_order'   => $source->menu_order,
        ];

        if ( ! $target_id && Transleti_Core::keeps_original_slug( (string) $source->post_type ) ) {
            // Content type set to keep its address. Polylang only accepts the
            // same slug in two languages with its "share slugs" option;
            // otherwise WordPress appends a number.
            $data['post_name'] = $source->post_name;
        }

        if ( $target_id ) {
            $data['ID'] = $target_id;
            wp_update_post( wp_slash( $data ) );
        } else {
            $target_id = (int) wp_insert_post( wp_slash( $data ), true );
            if ( ! $target_id || is_wp_error( $target_id ) ) {
                transleti_log( '[Transleti-PLL] Could not create translation for #' . $source_id );
                return null;
            }
            pll_set_post_language( $target_id, $target_slug );
            // Rebuild the whole group so existing sibling languages are kept.
            $group = $existing;
            $group[ $source_slug ] = $source_id;
            $group[ $target_slug ] = $target_id;
            pll_save_post_translations( $group );
        }

        $this->copy_meta( $source_id, $target_id );

        // --- Elementor ------------------------------------------------------
        if ( $is_elementor ) {
            $data_json = (string) get_post_meta( $source_id, '_elementor_data', true );
            $translated_json = $this->translate_elementor_data( $data_json, $src_code, $tgt_code );
            if ( $translated_json ) {
                update_post_meta( $target_id, '_elementor_data', wp_slash( $translated_json ) );
                update_post_meta( $target_id, '_elementor_edit_mode', 'builder' );
                $this->clear_elementor_cache( $target_id );
            }
        }

        $this->translate_settings_meta( $source_id, $target_id, $src_code, $tgt_code );
        $this->translate_seo_meta( $source_id, $target_id, $src_code, $tgt_code );

        update_post_meta( $target_id, self::TRANSLATED_META, time() );
        update_post_meta( $source_id, self::SOURCE_HASH_META, $this->source_hash( $source ) );

        return $target_id;
    }

    /* =====================================================================
     * Settings stored in post meta
     * ================================================================== */

    /**
     * Translate the user-facing text a form plugin keeps in post meta (submit
     * button label, confirmation message, …). Shared with the WPML mode.
     */
    private function translate_settings_meta( int $source_id, int $target_id, string $src, string $tgt ): void {
        Transleti_Core::translate_form_settings_meta( $this->api, $source_id, $target_id, $src, $tgt );
    }

    /* =====================================================================
     * SEO meta
     * ================================================================== */

    /**
     * Translate the SEO title and description a post overrides.
     *
     * Only values the author actually set are touched. Most posts inherit their
     * SEO plugin's global template (`%%title%% %%sep%% %%sitename%%`), and those
     * are resolved at render time from the translated post title, so they must be
     * left alone — translating a template would break the placeholders.
     */
    private function translate_seo_meta( int $source_id, int $target_id, string $src, string $tgt ): void {
        // Plugins that keep SEO fields in post meta.
        $pairs = [
            '_yoast_wpseo_title'      => '_yoast_wpseo_title',
            '_yoast_wpseo_metadesc'   => '_yoast_wpseo_metadesc',
            'rank_math_title'         => 'rank_math_title',
            'rank_math_description'   => 'rank_math_description',
            '_seopress_titles_title'  => '_seopress_titles_title',
            '_seopress_titles_desc'   => '_seopress_titles_desc',
            '_aioseo_title'           => '_aioseo_title',
            '_aioseo_description'     => '_aioseo_description',
        ];

        $todo = [];
        foreach ( $pairs as $key => $_ ) {
            $value = (string) get_post_meta( $source_id, $key, true );
            if ( '' !== trim( $value ) && ! $this->is_seo_template( $value ) ) {
                $todo[ $key ] = $value;
            }
        }
        if ( $todo ) {
            $out = $this->api->translate_batch( $todo, $src, $tgt );
            foreach ( $todo as $key => $original ) {
                $new = isset( $out[ $key ] ) ? trim( (string) $out[ $key ] ) : '';
                if ( '' !== $new ) {
                    update_post_meta( $target_id, $key, $new );
                }
            }
        }

        $this->translate_aioseo_row( $source_id, $target_id, $src, $tgt );
    }

    /**
     * All in One SEO 4.x keeps per-post SEO in its own table, not in post meta,
     * so copying meta across never reaches it.
     */
    private function translate_aioseo_row( int $source_id, int $target_id, string $src, string $tgt ): void {
        global $wpdb;

        $table = $wpdb->prefix . 'aioseo_posts';
        // Table name is a fixed prefix + AIOSEO's own name; values are bound.
        if ( (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
            return;
        }

        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT title, description FROM `{$table}` WHERE post_id = %d LIMIT 1", $source_id ) );
        if ( ! $row ) {
            return;
        }

        $todo = [];
        foreach ( [ 'title', 'description' ] as $field ) {
            $value = (string) ( $row->$field ?? '' );
            if ( '' !== trim( $value ) && ! $this->is_seo_template( $value ) ) {
                $todo[ $field ] = $value;
            }
        }
        if ( empty( $todo ) ) {
            return;
        }

        $out  = $this->api->translate_batch( $todo, $src, $tgt );
        $data = [];
        foreach ( $todo as $field => $original ) {
            $new = isset( $out[ $field ] ) ? trim( (string) $out[ $field ] ) : '';
            if ( '' !== $new ) {
                $data[ $field ] = $new;
            }
        }
        if ( empty( $data ) ) {
            return;
        }

        $exists = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM `{$table}` WHERE post_id = %d", $target_id ) );
        if ( $exists ) {
            $wpdb->update( $table, $data, [ 'post_id' => $target_id ] );
        } else {
            $wpdb->insert( $table, array_merge( $data, [ 'post_id' => $target_id ] ) );
        }
    }

    /** Is this an SEO plugin template rather than literal text the author wrote? */
    private function is_seo_template( string $value ): bool {
        return (bool) preg_match( '/%%[a-z_]+%%|%[a-z_]+%|#[a-z_]+/i', $value );
    }

    /* =====================================================================
     * Taxonomy terms
     * ================================================================== */

    /**
     * Terms in the source language that have no translation yet.
     *
     * @return int[] Term IDs.
     */
    public function get_untranslated_terms( string $target_slug, int $limit = 10 ): array {
        $source_slug = pll_default_language();
        if ( ! $source_slug || $source_slug === $target_slug ) {
            return [];
        }

        // Polylang's list can carry numeric keys that are not real taxonomies;
        // asking WordPress keeps a bogus entry from blowing up get_terms().
        $taxes = array_filter(
            array_keys( (array) PLL()->model->get_translated_taxonomies() ),
            static function ( $tax ) {
                return is_string( $tax ) && taxonomy_exists( $tax );
            }
        );
        $taxes = array_values( array_diff( $taxes, [ 'post_translations', 'term_translations', 'language', 'term_language' ] ) );
        if ( empty( $taxes ) ) {
            return [];
        }

        $ids = get_terms( [
            'taxonomy'   => $taxes,
            'hide_empty' => false,
            'fields'     => 'ids',
            'lang'       => $source_slug,
            'number'     => 0,
        ] );
        if ( is_wp_error( $ids ) ) {
            return [];
        }

        $out = [];
        foreach ( (array) $ids as $tid ) {
            if ( pll_get_term_language( (int) $tid ) !== $source_slug ) {
                continue;
            }
            $t = pll_get_term_translations( (int) $tid );
            if ( empty( $t[ $target_slug ] ) ) {
                $out[] = (int) $tid;
                if ( count( $out ) >= $limit ) {
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * Translate one term (name and description) and link it to its source.
     *
     * @return int|null New term ID.
     */
    public function translate_term( int $term_id, string $target_slug ): ?int {
        $term = get_term( $term_id );
        if ( ! $term || is_wp_error( $term ) ) {
            return null;
        }
        $source_slug = pll_default_language();
        $src = $this->lt_code( $source_slug );
        $tgt = $this->lt_code( $target_slug );
        if ( '' === $src || '' === $tgt || $src === $tgt ) {
            return null;
        }

        $todo = [ 'name' => $term->name ];
        if ( '' !== trim( (string) $term->description ) ) {
            $todo['description'] = $term->description;
        }
        $out = $this->api->translate_batch( $todo, $src, $tgt );

        $name = isset( $out['name'] ) && '' !== trim( (string) $out['name'] ) ? (string) $out['name'] : $term->name;
        $desc = isset( $out['description'] ) ? (string) $out['description'] : (string) $term->description;

        // Parent first, so a child term lands under the translated parent.
        $parent = 0;
        if ( $term->parent ) {
            $pt = pll_get_term_translations( (int) $term->parent );
            $parent = isset( $pt[ $target_slug ] ) ? (int) $pt[ $target_slug ] : 0;
        }

        $created = wp_insert_term( $name, $term->taxonomy, [
            'description' => $desc,
            'parent'      => $parent,
        ] );
        if ( is_wp_error( $created ) ) {
            // A term with that name already exists in this taxonomy: reuse it
            // rather than failing, so the languages still end up linked.
            $existing = $created->get_error_data( 'term_exists' );
            if ( ! $existing ) {
                transleti_log( '[Transleti-PLL] Term translation failed for #' . $term_id . ': ' . $created->get_error_message() );
                return null;
            }
            $created = [ 'term_id' => (int) $existing ];
        }

        $new_id = (int) $created['term_id'];
        pll_set_term_language( $new_id, $target_slug );

        $group = pll_get_term_translations( $term_id );
        $group[ $source_slug ] = $term_id;
        $group[ $target_slug ] = $new_id;
        pll_save_term_translations( $group );

        return $new_id;
    }

    /* =====================================================================
     * Content helpers
     * ================================================================== */

    /**
     * Translate post_content. Gutenberg content is walked block by block so the
     * block markup and attributes survive; anything else is sent as HTML.
     */
    private function translate_content( string $content, string $src, string $tgt ): string {
        if ( '' === trim( $content ) ) {
            return $content;
        }

        if ( function_exists( 'has_blocks' ) && has_blocks( $content ) ) {
            $blocks = parse_blocks( $content );
            $this->translate_blocks( $blocks, $src, $tgt );
            return serialize_blocks( $blocks );
        }

        $out = $this->api->translate_batch( [ $content ], $src, $tgt, 'html' );
        return isset( $out[0] ) && '' !== trim( (string) $out[0] ) ? (string) $out[0] : $content;
    }

    /**
     * Block attributes that hold text a visitor reads.
     *
     * A whitelist, not a blacklist: attributes are free-form and mostly hold
     * configuration (ids, colours, widths, alignments). Guessing wrong here does
     * not merely waste a translation, it corrupts the block. Form builders keep
     * their field labels here rather than in the markup, which is why a
     * translated SureForms form still showed "Name" and "Subject" until these
     * were covered.
     */
    private const TEXT_ATTRS = [
        'label', 'placeholder', 'title', 'description', 'text', 'content',
        'heading', 'caption', 'buttonText', 'helpText', 'errorMsg', 'successMsg',
        'submitButtonText', 'subHeading', 'linkText', 'altText', 'value',
        'required_text', 'confirmationMessage', 'emptyText', 'infoText',
    ];

    /** Walk Gutenberg blocks, translating the visible HTML and text attributes. */
    private function translate_blocks( array &$blocks, string $src, string $tgt ): void {
        foreach ( $blocks as &$block ) {
            if ( ! empty( $block['attrs'] ) && is_array( $block['attrs'] ) ) {
                $todo = [];
                foreach ( self::TEXT_ATTRS as $attr ) {
                    $value = $block['attrs'][ $attr ] ?? null;
                    if ( is_string( $value ) && preg_match_all( '/\p{L}/u', wp_strip_all_tags( $value ) ) >= 3 ) {
                        $todo[ $attr ] = $value;
                    }
                }
                if ( $todo ) {
                    $out = $this->api->translate_batch( $todo, $src, $tgt );
                    foreach ( $todo as $attr => $original ) {
                        $new = isset( $out[ $attr ] ) ? trim( (string) $out[ $attr ] ) : '';
                        if ( '' !== $new ) {
                            $block['attrs'][ $attr ] = $new;
                        }
                    }
                }
            }
            if ( ! empty( $block['innerHTML'] ) && '' !== trim( wp_strip_all_tags( $block['innerHTML'] ) ) ) {
                $out = $this->api->translate_batch( [ $block['innerHTML'] ], $src, $tgt, 'html' );
                if ( isset( $out[0] ) && '' !== trim( (string) $out[0] ) ) {
                    $translated = (string) $out[0];
                    // innerContent mirrors innerHTML for simple blocks; keeping them
                    // in step is what stops the block from rendering empty.
                    foreach ( (array) ( $block['innerContent'] ?? [] ) as $i => $chunk ) {
                        if ( is_string( $chunk ) && $chunk === $block['innerHTML'] ) {
                            $block['innerContent'][ $i ] = $translated;
                        }
                    }
                    $block['innerHTML'] = $translated;
                }
            }
            if ( ! empty( $block['innerBlocks'] ) ) {
                $this->translate_blocks( $block['innerBlocks'], $src, $tgt );
            }
        }
        unset( $block );
    }

    /**
     * Translate the Elementor page tree.
     *
     * Elementor keeps the whole page in the `_elementor_data` JSON; post_content
     * is only a simplified fallback, so translating post_content alone leaves the
     * page in the source language.
     */
    private function translate_elementor_data( string $json, string $src, string $tgt ): ?string {
        $tree = json_decode( $json, true );
        if ( ! is_array( $tree ) ) {
            return null;
        }

        $texts = [];
        $this->collect_elementor( $tree, $texts );
        if ( empty( $texts ) ) {
            return null;
        }

        $translated = [];
        foreach ( array_chunk( $texts, 10, true ) as $chunk ) {
            $out = $this->api->translate_batch( $chunk, $src, $tgt );
            foreach ( $chunk as $k => $original ) {
                $translated[ $k ] = isset( $out[ $k ] ) && '' !== trim( (string) $out[ $k ] )
                    ? (string) $out[ $k ] : $original;
            }
        }

        $i = 0;
        $this->apply_elementor( $tree, $translated, $i );
        return wp_json_encode( $tree, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
    }

    /** Collect translatable widget settings, in a deterministic order. */
    private function collect_elementor( array $nodes, array &$texts ): void {
        foreach ( $nodes as $node ) {
            if ( ! empty( $node['settings'] ) && is_array( $node['settings'] ) ) {
                $keys = array_keys( $node['settings'] );
                sort( $keys );
                foreach ( $keys as $k ) {
                    $v = $node['settings'][ $k ];
                    if ( is_array( $v ) ) {
                        foreach ( $v as $item ) {
                            if ( is_array( $item ) ) {
                                $this->collect_elementor( [ [ 'settings' => $item ] ], $texts );
                            }
                        }
                        continue;
                    }
                    if ( self::is_elementor_text( (string) $k, $v ) ) {
                        $texts[] = (string) $v;
                    }
                }
            }
            if ( ! empty( $node['elements'] ) && is_array( $node['elements'] ) ) {
                $this->collect_elementor( $node['elements'], $texts );
            }
        }
    }

    /** Apply translations back, walking in exactly the same order. */
    private function apply_elementor( array &$nodes, array $translated, int &$i ): void {
        foreach ( $nodes as &$node ) {
            if ( ! empty( $node['settings'] ) && is_array( $node['settings'] ) ) {
                $keys = array_keys( $node['settings'] );
                sort( $keys );
                foreach ( $keys as $k ) {
                    $v = $node['settings'][ $k ];
                    if ( is_array( $v ) ) {
                        foreach ( $node['settings'][ $k ] as $idx => $item ) {
                            if ( is_array( $item ) ) {
                                $wrapper = [ [ 'settings' => $item ] ];
                                $this->apply_elementor( $wrapper, $translated, $i );
                                $node['settings'][ $k ][ $idx ] = $wrapper[0]['settings'];
                            }
                        }
                        continue;
                    }
                    if ( self::is_elementor_text( (string) $k, $v ) ) {
                        if ( isset( $translated[ $i ] ) ) {
                            $node['settings'][ $k ] = $translated[ $i ];
                        }
                        $i++;
                    }
                }
            }
            if ( ! empty( $node['elements'] ) && is_array( $node['elements'] ) ) {
                $this->apply_elementor( $node['elements'], $translated, $i );
            }
        }
        unset( $node );
    }

    /**
     * Is this Elementor setting human-readable text?
     *
     * Blacklist of config keys rather than a whitelist of widget names, so it
     * keeps working with third-party widgets we have never seen.
     */
    private static function is_elementor_text( string $key, $value ): bool {
        if ( ! is_string( $value ) || strlen( $value ) < 2 ) {
            return false;
        }
        if ( '_id' === $key || 0 === strpos( $key, '__' ) || 0 === strpos( $key, '_css' ) ) {
            return false;
        }
        if ( preg_match( '/(_(typography|font_family|font_weight|font_size|shadow|radius|padding|margin|width|height|gap|size|color|border|hover|responsive|transition|position|display|opacity|overflow|rotate|offset|condition|dynamic|motion|sticky|entrance|direction|background|spacing|vertical|horizontal|style|icon|type|link|source|shape|transform|weight|speed|duration|delay|repeat|count|breakpoint|stretch|device))$/i', $key ) ) {
            return false;
        }
        if ( preg_match( '/^(background_|border_|typography_|animation|parallax_|hide_|lazy_|carousel_|css_)/i', $key ) ) {
            return false;
        }

        $stripped = trim( wp_strip_all_tags( (string) $value ) );
        // Count letters overall rather than a run of three, so short phrases made
        // of one- and two-letter words are not mistaken for codes.
        if ( preg_match_all( '/\p{L}/u', $stripped ) < 3 ) {
            return false;
        }
        if ( preg_match( '#^https?://#', $stripped ) || preg_match( '/^#[0-9a-f]{3,8}$/i', $stripped ) ) {
            return false;
        }
        return true;
    }

    /**
     * Drop Elementor's rendered caches after writing new data.
     *
     * Elementor serves the stored HTML of every element from post meta instead of
     * re-rendering, so without this the new translation is saved correctly and
     * never appears on the page.
     */
    /** Invalidate and immediately rebuild Elementor's caches. Shared with WPML mode. */
    private function clear_elementor_cache( int $post_id ): void {
        Transleti_Core::refresh_elementor_cache( $post_id );
    }

    /* =====================================================================
     * Small helpers
     * ================================================================== */

    /** Copy the source post's meta across, skipping Polylang's own and ours. */
    private function copy_meta( int $source_id, int $target_id ): void {
        foreach ( (array) get_post_meta( $source_id ) as $key => $values ) {
            if ( in_array( $key, self::SKIP_META, true ) || 0 === strpos( $key, '_pll' ) ) {
                continue;
            }
            // Elementor data is translated separately; copying it here would put
            // the source language back over the translation.
            if ( '_elementor_data' === $key ) {
                continue;
            }
            foreach ( (array) $values as $value ) {
                update_post_meta( $target_id, $key, maybe_unserialize( $value ) );
            }
        }
    }

    /** Keep the page hierarchy: a child's parent should be the parent's translation. */
    private function translated_parent( int $source_parent, string $target_slug ): int {
        if ( ! $source_parent ) {
            return 0;
        }
        $t = pll_get_post_translations( $source_parent );
        return isset( $t[ $target_slug ] ) ? (int) $t[ $target_slug ] : 0;
    }

    /* =====================================================================
     * Navigation menus
     * ================================================================== */

    /**
     * Give each theme menu location a menu in the target language.
     *
     * Polylang does not put a language on a menu. It maps location → language →
     * menu id in its own option, and the front end picks the menu from there. So
     * translating a menu means: duplicate it, translate the labels, point each
     * item at the translated object, and register the copy for that language.
     *
     * Item labels come from two places and both must be handled: an item with
     * its own title stores that text on the menu item, while an item with an
     * empty title falls back to the linked post or term — which Polylang already
     * resolves per language, so it needs no translation, only re-pointing.
     *
     * @return int Menus created or refreshed.
     */
    public function translate_menus( string $target_slug ): int {
        $source_slug = pll_default_language();
        if ( ! $source_slug || $source_slug === $target_slug ) {
            return 0;
        }
        $src = $this->lt_code( $source_slug );
        $tgt = $this->lt_code( $target_slug );
        if ( '' === $src || '' === $tgt || $src === $tgt ) {
            return 0;
        }

        $locations = get_nav_menu_locations();
        if ( empty( $locations ) ) {
            return 0; // Theme uses no menu locations (an Elementor header, say).
        }

        $options = get_option( 'polylang', [] );
        $theme   = get_stylesheet();
        $done    = 0;

        foreach ( $locations as $location => $menu_id ) {
            $menu_id = (int) $menu_id;
            if ( ! $menu_id ) {
                continue;
            }
            // Already registered for this language and still exists? Leave it —
            // the site owner may have adjusted it by hand.
            $known = $options['nav_menus'][ $theme ][ $location ][ $target_slug ] ?? 0;
            if ( $known && term_exists( (int) $known, 'nav_menu' ) ) {
                continue;
            }

            $source_menu = wp_get_nav_menu_object( $menu_id );
            if ( ! $source_menu ) {
                continue;
            }

            $new_menu_id = $this->build_translated_menu( $source_menu, $target_slug, $src, $tgt );
            if ( ! $new_menu_id ) {
                continue;
            }

            $options['nav_menus'][ $theme ][ $location ][ $source_slug ] = $menu_id;
            $options['nav_menus'][ $theme ][ $location ][ $target_slug ] = $new_menu_id;
            $done++;
        }

        if ( $done ) {
            update_option( 'polylang', $options );
        }
        return $done;
    }

    /**
     * Duplicate one menu into the target language.
     *
     * @return int New menu (term) id, or 0.
     */
    private function build_translated_menu( $source_menu, string $target_slug, string $src, string $tgt ): int {
        $name = $source_menu->name . ' (' . strtoupper( $target_slug ) . ')';

        $existing = wp_get_nav_menu_object( $name );
        $new_menu_id = $existing ? (int) $existing->term_id : (int) wp_create_nav_menu( $name );
        if ( ! $new_menu_id || is_wp_error( $new_menu_id ) ) {
            return 0;
        }

        // Start from a clean copy so a re-run cannot pile up duplicate items.
        foreach ( (array) wp_get_nav_menu_items( $new_menu_id ) as $old ) {
            wp_delete_post( (int) $old->ID, true );
        }

        $items = wp_get_nav_menu_items( $source_menu->term_id );
        if ( empty( $items ) ) {
            return $new_menu_id;
        }

        // Translate the labels that are stored on the items themselves.
        $titles = [];
        foreach ( $items as $item ) {
            $title = (string) $item->title;
            if ( '' !== trim( $title ) ) {
                $titles[ $item->ID ] = $title;
            }
        }
        $translated_titles = $titles ? $this->api->translate_batch( $titles, $src, $tgt ) : [];

        $map = []; // source item id => new item id, so children keep their parent.
        foreach ( $items as $item ) {
            $object_id = (int) $item->object_id;

            // Point the item at the translated target where one exists. Where it
            // does not (a taxonomy the site has not set as translatable, for
            // instance) the original is kept: a menu entry that still works in
            // the source language beats a broken link.
            if ( 'post_type' === $item->type ) {
                $t = pll_get_post_translations( $object_id );
                $object_id = isset( $t[ $target_slug ] ) ? (int) $t[ $target_slug ] : $object_id;
            } elseif ( 'taxonomy' === $item->type ) {
                $t = pll_get_term_translations( $object_id );
                $object_id = isset( $t[ $target_slug ] ) ? (int) $t[ $target_slug ] : $object_id;
            }

            $title = isset( $translated_titles[ $item->ID ] ) && '' !== trim( (string) $translated_titles[ $item->ID ] )
                ? (string) $translated_titles[ $item->ID ]
                : (string) $item->title;

            $new_id = wp_update_nav_menu_item( $new_menu_id, 0, [
                'menu-item-title'      => $title,
                'menu-item-url'        => $item->url,
                'menu-item-object'     => $item->object,
                'menu-item-object-id'  => $object_id,
                'menu-item-type'       => $item->type,
                'menu-item-status'     => 'publish',
                'menu-item-parent-id'  => isset( $map[ (int) $item->menu_item_parent ] ) ? $map[ (int) $item->menu_item_parent ] : 0,
                'menu-item-position'   => $item->menu_order,
                'menu-item-target'     => $item->target,
                'menu-item-classes'    => implode( ' ', (array) $item->classes ),
                'menu-item-attr-title' => $item->attr_title,
                'menu-item-description' => $item->description,
                'menu-item-xfn'        => $item->xfn,
            ] );
            if ( ! is_wp_error( $new_id ) ) {
                $map[ (int) $item->ID ] = (int) $new_id;
            }
        }

        return $new_menu_id;
    }

    /* =====================================================================
     * Interface strings
     * ================================================================== */

    /**
     * Translate the strings plugins and themes register with Polylang.
     *
     * These are the bits that never live in a post: widget titles, theme labels,
     * WooCommerce notices, the site title and tagline. Polylang keeps them in a
     * gettext catalogue stored as one `polylang_mo` post per language, which is
     * what PLL_MO reads and writes — writing that catalogue is the only way the
     * strings actually reach the front end.
     *
     * @param string $target_slug
     * @param int    $limit How many untranslated strings to do in this pass.
     * @return int Number translated.
     */
    public function translate_strings( string $target_slug, int $limit = 20 ): int {
        if ( ! class_exists( 'PLL_MO' ) || ! class_exists( 'PLL_Admin_Strings' ) ) {
            return 0;
        }
        $language = PLL()->model->get_language( $target_slug );
        if ( ! $language ) {
            return 0;
        }

        $source_slug = pll_default_language();
        $src = $this->lt_code( $source_slug );
        $tgt = $this->lt_code( $target_slug );
        if ( '' === $src || '' === $tgt || $src === $tgt ) {
            return 0;
        }

        $mo = new PLL_MO();
        $mo->import_from_db( $language );

        $pending = [];
        foreach ( (array) PLL_Admin_Strings::get_strings() as $entry ) {
            $string = (string) ( $entry['string'] ?? '' );
            if ( '' === trim( $string ) || ! self::is_translatable_string( $string ) ) {
                continue;
            }
            // PLL_MO::translate_if_any() returns an EMPTY string when the
            // catalogue has no entry — not the source, as one might expect. Both
            // shapes mean "not translated yet", and treating empty as "done" is
            // what made a first attempt skip every single string.
            $current = (string) $mo->translate_if_any( $string );
            if ( '' !== $current && $current !== $string ) {
                continue;
            }
            $pending[ $string ] = $string;
            if ( count( $pending ) >= $limit ) {
                break;
            }
        }
        if ( empty( $pending ) ) {
            return 0;
        }

        $done = 0;
        foreach ( array_chunk( $pending, 10, true ) as $chunk ) {
            $out = $this->api->translate_batch( $chunk, $src, $tgt );
            foreach ( $chunk as $original ) {
                $translated = isset( $out[ $original ] ) ? trim( (string) $out[ $original ] ) : '';
                if ( '' === $translated || $translated === $original ) {
                    continue;
                }
                $mo->add_entry( $mo->make_entry( $original, $translated ) );
                $done++;
            }
        }

        if ( $done ) {
            $mo->export_to_db( $language );
        }
        return $done;
    }

    /** How many registered strings still have no translation in this language. */
    public function count_untranslated_strings( string $target_slug ): int {
        if ( ! class_exists( 'PLL_MO' ) || ! class_exists( 'PLL_Admin_Strings' ) ) {
            return 0;
        }
        $language = PLL()->model->get_language( $target_slug );
        if ( ! $language ) {
            return 0;
        }
        $mo = new PLL_MO();
        $mo->import_from_db( $language );

        $n = 0;
        foreach ( (array) PLL_Admin_Strings::get_strings() as $entry ) {
            $string = (string) ( $entry['string'] ?? '' );
            if ( '' === trim( $string ) || ! self::is_translatable_string( $string ) ) {
                continue;
            }
            $current = (string) $mo->translate_if_any( $string );
            if ( '' === $current || $current === $string ) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * Worth sending to the engine?
     *
     * Themes register plenty of things that are not prose — image tags, URLs,
     * colour codes, single symbols. Translating those wastes the engine and can
     * corrupt markup the theme then prints raw.
     */
    private static function is_translatable_string( string $s ): bool {
        $s = trim( $s );
        if ( '' === $s || mb_strlen( $s ) > 5000 ) {
            return false;
        }
        if ( preg_match( '#^https?://#i', $s ) || preg_match( '/^#[0-9a-f]{3,8}$/i', $s ) ) {
            return false;
        }
        // Markup-only blobs (a theme's placeholder <img>, an embedded shortcode).
        if ( preg_match( '/^\s*<[a-z]/i', $s ) && '' === trim( wp_strip_all_tags( $s ) ) ) {
            return false;
        }
        return preg_match_all( '/\p{L}/u', wp_strip_all_tags( $s ) ) >= 3;
    }

    /** Hash of the fields a re-translation would care about. */
    public function source_hash( WP_Post $post ): string {
        return md5( $post->post_title . '|' . $post->post_content . '|' . $post->post_excerpt );
    }

    /** Polylang slug ('es') → engine code, via the shared detector mapping. */
    private function lt_code( string $slug ): string {
        $detector = Transleti_Mode::detector();
        $locales  = pll_languages_list( [ 'fields' => 'locale' ] );
        $slugs    = pll_languages_list( [ 'fields' => 'slug' ] );
        $idx      = array_search( $slug, (array) $slugs, true );
        $locale   = false !== $idx && isset( $locales[ $idx ] ) ? $locales[ $idx ] : $slug;
        return (string) $detector->locale_to_libretranslate_code( $locale );
    }
}
