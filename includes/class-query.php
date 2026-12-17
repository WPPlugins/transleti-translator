<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Database operations for translation tables.
 */
class Transleti_Query {

    const NOT_TRANSLATED    = 0;
    const MACHINE_TRANSLATED = 1;
    const HUMAN_REVIEWED    = 2;
    const LT_FAILED         = 3;
    // Premium translation of the home page. Treated like
    // HUMAN_REVIEWED for protection: LibreTranslate must never overwrite it.
    const PREMIUM_TRANSLATED = 4;
    // Terminal state for a dictionary "original" that language detection found
    // is NOT the source language (e.g. a theme/WooCommerce .mo rendered the
    // target-language string natively on a translated page, and the output
    // buffer captured it as a source original). Never translated, never
    // propagated, never served (empty translation → the native string passes
    // through unchanged, which is already correct for that locale), and the
    // existing row stops the render buffer from re-inserting it. See
    // Transleti_Batch_Translator::reject_foreign_originals().
    const FOREIGN_REJECTED  = 9;

    const BLOCK_REGULAR     = 0;
    const BLOCK_ACTIVE      = 1;
    const BLOCK_DEPRECATED  = 2;

    private \wpdb $db;
    private array $settings;

    public function __construct( array $settings ) {
        global $wpdb;
        $this->db       = $wpdb;
        $this->settings = $settings;
    }

    /**
     * Get the dictionary table name for a language.
     * Always normalizes to ISO code (e.g. 'es_ES' → 'es', 'fr_FR' → 'fr').
     */
    public function get_table_name( string $lang_code ): string {
        return $this->db->prefix . 'transleti_dictionary_' . $this->normalize_lang_code( $lang_code );
    }

    /**
     * Get the gettext table name for a language.
     */
    public function get_gettext_table_name( string $lang_code ): string {
        return $this->db->prefix . 'transleti_gettext_' . $this->normalize_lang_code( $lang_code );
    }

    /**
     * Normalize language code to storage key for table names.
     * Uses get_storage_key() so regional variants (es_AR, pt_BR) get their
     * own table rather than colliding with the base language (es, pt).
     */
    private function normalize_lang_code( string $lang_code ): string {
        // Already short (2-3 chars) — assume it's already a storage key
        if ( strlen( $lang_code ) <= 3 ) {
            return sanitize_key( $lang_code );
        }
        // Get storage key from languages component (distinguishes es_AR from es_ES)
        $languages = Transleti_Core::get_instance()->get_component( 'languages' );
        if ( $languages ) {
            return sanitize_key( $languages->get_storage_key( $lang_code ) );
        }
        // Fallback: first 2 chars lowercase
        return sanitize_key( substr( $lang_code, 0, 2 ) );
    }

    /**
     * Check and create dictionary table if not exists.
     */
    public function ensure_table( string $lang_code ): void {
        $table_name = $this->get_table_name( $lang_code );
        if ( $this->db->get_var( "SHOW TABLES LIKE '$table_name'" ) !== $table_name ) {
            Transleti_Activator::create_dictionary_table( $lang_code );
        }
    }

    /**
     * Get existing translations for an array of original strings.
     *
     * @return array<string, object> Keyed by original string. Each value has ->translated, ->status, ->id
     */
    public function get_existing_translations( array $strings, string $lang_code ): array {
        if ( empty( $strings ) || $lang_code === $this->settings['default_language'] ) {
            return [];
        }

        $table = $this->get_table_name( $lang_code );

        $placeholders = [];
        $values       = [];
        foreach ( $strings as $string ) {
            $placeholders[] = '%s';
            $values[]       = $string;
        }

        // ORDER BY FIELD(status,...) so that when duplicate rows exist for the
        // same original (the dictionary has no UNIQUE on `original`, and strings
        // that render on every page — menus, footer — can race two inserts), the
        // highest-quality row wins the OBJECT_K last-write: machine (1) < premium
        // (4) < human (2). Without this, a stray LibreTranslate row could shadow
        // a premium menu translation.
        $query = "SELECT original, id, translated, status FROM `{$table}` WHERE status != %d AND translated <> '' AND original IN (" . implode( ', ', $placeholders ) . ') ORDER BY FIELD(status, ' . self::MACHINE_TRANSLATED . ', ' . self::PREMIUM_TRANSLATED . ', ' . self::HUMAN_REVIEWED . ')';

        array_unshift( $values, self::NOT_TRANSLATED );

        $prepared = $this->db->prepare( $query, $values );
        $results  = $this->db->get_results( $prepared, OBJECT_K );

        return is_array( $results ) ? $results : [];
    }

    /**
     * Get string IDs for preview mode.
     *
     * @return array<string, object> Keyed by original string. Each value has ->id
     */
    public function get_string_ids( array $strings, string $lang_code ): array {
        if ( empty( $strings ) ) {
            return [];
        }

        $table = $this->get_table_name( $lang_code );

        $placeholders = [];
        $values       = [];
        foreach ( $strings as $string ) {
            $placeholders[] = '%s';
            $values[]       = $string;
        }

        $query    = "SELECT original, id FROM `{$table}` WHERE original IN (" . implode( ', ', $placeholders ) . ')';
        $prepared = $this->db->prepare( $query, $values );
        $results  = $this->db->get_results( $prepared, OBJECT_K );

        return is_array( $results ) ? $results : [];
    }

    /**
     * Get untranslated strings (strings already in DB but without translation).
     *
     * @return array<string, object> Keyed by original. Each has ->id
     */
    public function get_untranslated_strings( array $strings, string $lang_code ): array {
        if ( empty( $strings ) ) {
            return [];
        }

        $table = $this->get_table_name( $lang_code );

        $placeholders = [];
        $values       = [];
        foreach ( $strings as $string ) {
            $placeholders[] = '%s';
            $values[]       = $string;
        }

        $query    = "SELECT original, id FROM `{$table}` WHERE status = " . self::NOT_TRANSLATED . " AND original IN (" . implode( ', ', $placeholders ) . ')';
        $prepared = $this->db->prepare( $query, $values );
        $results  = $this->db->get_results( $prepared, OBJECT_K );

        return is_array( $results ) ? $results : [];
    }

    /**
     * Fetch the next batch of dictionary rows that have been registered by the
     * render-time output buffer but not yet translated. These are strings the
     * buffer discovered in the DOM (page <title>, widget text, footer text,
     * cookie banner labels, etc.) that crawling $post->post_content does not
     * cover — they only exist in the rendered HTML.
     *
     * @return array Rows with id, original.
     */
    public function get_pending_dict_rows( string $lang_code, int $limit = 10 ): array {
        $table = $this->get_table_name( $lang_code );
        $limit = max( 1, (int) $limit );

        // attempts < DICT_MAX_ATTEMPTS so rows that LT consistently refuses
        // (mixed-script tokens, brand names already in target language) get
        // retired to LT_FAILED via Transleti_Batch_Translator::bump_dict_attempts
        // instead of starving the queue forever.
        $query = "SELECT id, original, attempts FROM `{$table}` WHERE status = " . self::NOT_TRANSLATED
            . " AND attempts < 3"
            . " AND (translated = '' OR translated IS NULL) ORDER BY id ASC LIMIT {$limit}";

        $results = $this->db->get_results( $query );
        return is_array( $results ) ? $results : [];
    }

    /**
     * Insert new strings into dictionary.
     * Handles both new inserts and updates for existing untranslated entries.
     * Skips update if the existing row has status = HUMAN_REVIEWED to preserve
     * manually fixed translations from being overwritten by bad LibreTranslate output.
     *
     * @param array $update_strings Array of ['id'=>?, 'original'=>?, 'translated'=>?, 'status'=>?, 'original_id'=>?]
     */
    public function insert_or_update_translations( array $update_strings, string $lang_code ): void {
        if ( empty( $update_strings ) ) {
            return;
        }

        $table = $this->get_table_name( $lang_code );

        // Which of the NEW originals are actually our own output? Computed once
        // for the whole call so the lookup cost is per batch, not per string.
        $nuevos = [];
        foreach ( $update_strings as $entry ) {
            if ( empty( $entry['id'] ) && isset( $entry['original'] ) ) {
                $nuevos[] = (string) $entry['original'];
            }
        }
        $rechazadas = $nuevos ? $this->reject_own_translations( $nuevos, $lang_code ) : [];

        foreach ( $update_strings as $entry ) {
            if ( ! empty( $entry['id'] ) ) {
                // Skip update if existing row was human-reviewed to protect
                // manually fixed translations (e.g. WooCommerce endpoint labels
                // that LibreTranslate consistently mangles like "Log out" -> "A ver").
                $existing = $this->db->get_row(
                    $this->db->prepare( "SELECT status FROM `{$table}` WHERE id = %d", $entry['id'] )
                );
                if ( $existing && in_array( (int) $existing->status, [ self::HUMAN_REVIEWED, self::PREMIUM_TRANSLATED ], true ) ) {
                    continue;
                }

                // Update existing
                $this->db->update(
                    $table,
                    [
                        'translated'  => $entry['translated'],
                        'status'      => $entry['status'],
                        'original_id' => $entry['original_id'] ?? null,
                    ],
                    [ 'id' => $entry['id'] ],
                    [ '%s', '%d', '%d' ],
                    [ '%d' ]
                );
            } else {
                // Insert new — unless this text is one of our own translations
                // coming back in (see reject_own_translations).
                if ( isset( $rechazadas[ $entry['original'] ] ) ) {
                    continue;
                }
                $this->db->insert(
                    $table,
                    [
                        'original'    => $entry['original'],
                        'translated'  => $entry['translated'],
                        'status'      => $entry['status'],
                        'original_id' => $entry['original_id'] ?? null,
                    ],
                    [ '%s', '%s', '%d', '%d' ]
                );
            }
        }
    }

    /**
     * Which of these candidate originals are really our OWN translations?
     *
     * Activating a new language files text already translated into other
     * languages as fresh source strings: "Saltar al contenido" and "Ver su
     * carrito de compras" were queued for translation INTO English, translated
     * again, and the result captured once more — 267 strings on transleti.com,
     * 82% of everything the premium engine was failing on. This catches them
     * whatever path they arrive by, which matters because the capture path
     * itself resisted three attempts at reproduction.
     *
     * Two deliberate exclusions keep it from rejecting legitimate source text:
     *
     *  - Echoes (`translated = original`) don't count. "Contact" comes back
     *    unchanged in half the languages; treating that as evidence would
     *    reject the English word "Contact" outright.
     *  - Tables whose base language matches the source are skipped. en_GB really
     *    does translate "SEO Optimized" to "SEO Optimised", so without this a
     *    site legitimately using British spelling could never register it.
     *
     * @param string[] $candidatos Originals about to be inserted.
     * @param string   $lang_code  Language being written to.
     * @return array<string,true>  Set of originals to drop, keyed by text.
     */
    private function reject_own_translations( array $candidatos, string $lang_code ): array {
        $candidatos = array_values( array_unique( array_filter( $candidatos, static fn( $c ) => trim( (string) $c ) !== '' ) ) );
        if ( empty( $candidatos ) ) {
            return [];
        }

        // Two exclusions, measured against the 267 polluted strings on
        // transleti.com. Without them the guard catches 97% but rejects 3 of 194
        // legitimate English originals; with them it catches 72% and rejects
        // none. That trade is deliberate: a missed junk string wastes one
        // translation call and can be cleaned later, while a wrongly rejected
        // source string is frozen in the source language forever, silently, on a
        // customer site nobody is watching. Short words ("Name") and
        // brand-bearing titles are where the collisions were.
        $marcas = array_filter( array_map( 'trim', explode( "\n", (string) ( $this->settings['do_not_translate'] ?? '' ) ) ) );
        $marcas[] = 'WordPress';
        $marcas[] = 'WooCommerce';

        $candidatos = array_values( array_filter(
            $candidatos,
            static function ( $c ) use ( $marcas ) {
                if ( mb_strlen( (string) $c ) < 6 ) {
                    return false;
                }
                foreach ( $marcas as $m ) {
                    if ( $m !== '' && mb_stripos( (string) $c, $m ) !== false ) {
                        return false;
                    }
                }
                return true;
            }
        ) );
        if ( empty( $candidatos ) ) {
            return [];
        }

        // A text the crawler already registered as a source string of this site
        // is an original, whatever junk other tables hold. Without this, one bad
        // row anywhere (a Finnish label "translated" into English in the Hungarian
        // table: "Hinnat" -> "Prices") made the real English "Prices" look like
        // our own output, so it was never saved in any language: the menu called
        // the engine on every visit and the page heading stayed in English.
        $registradas = $this->registered_source_strings( $candidatos );
        if ( $registradas ) {
            $candidatos = array_values( array_filter(
                $candidatos,
                static fn( $c ) => ! isset( $registradas[ (string) $c ] )
            ) );
            if ( empty( $candidatos ) ) {
                return [];
            }
        }

        $origen_iso = strtolower( substr( (string) ( $this->settings['default_language'] ?? 'en_US' ), 0, 2 ) );
        $idiomas    = (array) ( $this->settings['translation_languages'] ?? [] );
        $rechazadas = [];

        foreach ( $idiomas as $otro ) {
            if ( strtolower( substr( (string) $otro, 0, 2 ) ) === $origen_iso ) {
                continue;
            }
            $tabla = $this->get_table_name( (string) $otro );
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            if ( $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $tabla ) ) !== $tabla ) {
                continue;
            }
            $marcas = implode( ',', array_fill( 0, count( $candidatos ), '%s' ) );
            $filas  = $this->db->get_col( $this->db->prepare(
                "SELECT translated FROM `{$tabla}` WHERE translated IN ({$marcas}) AND translated <> original",
                $candidatos
            ) );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            foreach ( (array) $filas as $f ) {
                // Key by the candidate, not by what the database returned: MySQL
                // collation is case-insensitive, so a differently-cased variant
                // would come back and never match when filtering.
                foreach ( $candidatos as $cand ) {
                    if ( 0 === strcasecmp( (string) $cand, (string) $f ) ) {
                        $rechazadas[ (string) $cand ] = true;
                    }
                }
            }
        }

        return $rechazadas;
    }

    /**
     * Which of these texts are registered source strings of the site?
     *
     * @param string[] $textos
     * @return array<string,true> Exact (case-sensitive) matches, keyed by text.
     */
    private function registered_source_strings( array $textos ): array {
        if ( empty( $textos ) ) {
            return [];
        }
        $tabla = $this->db->prefix . 'transleti_original_strings';
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if ( $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $tabla ) ) !== $tabla ) {
            return [];
        }
        // Plain IN uses the index; the exact comparison is done below, because
        // the collation also matches other casings and accents.
        $marcas = implode( ',', array_fill( 0, count( $textos ), '%s' ) );
        $filas  = $this->db->get_col( $this->db->prepare(
            "SELECT DISTINCT original FROM `{$tabla}` WHERE original IN ({$marcas})",
            $textos
        ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $exactas  = [];
        $buscadas = array_flip( array_map( 'strval', $textos ) );
        foreach ( (array) $filas as $f ) {
            if ( isset( $buscadas[ (string) $f ] ) ) {
                $exactas[ (string) $f ] = true;
            }
        }
        return $exactas;
    }

    /**
     * Update a single translation.
     */
    public function update_translation( int $id, string $translated, int $status, string $lang_code ): bool {
        $table = $this->get_table_name( $lang_code );

        // A machine translation must NEVER clobber a human-reviewed, premium, or
        // foreign-rejected row (e.g. LibreTranslate overwriting the premium home
        // title, or reviving a rejected foreign original). Higher-authority
        // writes (human edits, premium results) update unconditionally.
        if ( $status === self::MACHINE_TRANSLATED ) {
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $result = $this->db->query( $this->db->prepare(
                "UPDATE `{$table}` SET translated = %s, status = %d WHERE id = %d AND status NOT IN (%d, %d, %d)",
                $translated, $status, $id, self::HUMAN_REVIEWED, self::PREMIUM_TRANSLATED, self::FOREIGN_REJECTED
            ) );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            return $result !== false;
        }

        $result = $this->db->update(
            $table,
            [ 'translated' => $translated, 'status' => $status ],
            [ 'id' => $id ],
            [ '%s', '%d' ],
            [ '%d' ]
        );
        return $result !== false;
    }

    /**
     * Write a premium translation into the dictionary, matched by
     * the original text, forcing status = PREMIUM_TRANSLATED so LibreTranslate
     * never overwrites it. Inserts the row if it does not exist yet.
     */
    public function save_premium_dictionary( string $original, string $translated, string $lang_code ): bool {
        $table = $this->get_table_name( $lang_code );
        // Fetch ALL rows for this original (the table has no UNIQUE on `original`,
        // so high-traffic strings like menu items can have duplicate rows). Keep
        // the first as the canonical premium row and delete the rest, so a stray
        // LibreTranslate duplicate can never shadow the premium translation again.
        $ids = $this->db->get_col(
            $this->db->prepare( "SELECT id FROM `{$table}` WHERE original = %s ORDER BY id ASC", $original )
        );
        if ( ! empty( $ids ) ) {
            $keep = (int) array_shift( $ids );
            $ok   = false !== $this->db->update(
                $table,
                [ 'translated' => $translated, 'status' => self::PREMIUM_TRANSLATED ],
                [ 'id' => $keep ],
                [ '%s', '%d' ],
                [ '%d' ]
            );
            if ( ! empty( $ids ) ) {
                $in = implode( ',', array_map( 'intval', $ids ) );
                $this->db->query( "DELETE FROM `{$table}` WHERE id IN ({$in})" );
            }
            return $ok;
        }
        return false !== $this->db->insert(
            $table,
            [ 'original' => $original, 'translated' => $translated, 'status' => self::PREMIUM_TRANSLATED ],
            [ '%s', '%s', '%d' ]
        );
    }

    /**
     * Write a premium translation into the gettext table.
     *
     * SAVED AS HUMAN_REVIEWED, NOT PREMIUM_TRANSLATED, AND ESO NO ES UN DETALLE.
     *
     * En modo conector con TranslatePress esta tabla no es nuestra: la lee TP con
     * su propia consulta, y esa consulta solo acepta MACHINE_TRANSLATED (1) o
     * HUMAN_REVIEWED (2):
     *
     *     AND ( tt.status = HUMAN_REVIEWED OR tt.status = MACHINE_TRANSLATED )
     *
     * Escribiendo 4 la fila era INVISIBLE para TP: dejaba el ingles y marcaba el
     * nodo con `data-no-translation`, marca que ademas hace que nuestro propio
     * render lo salte despues. La cadena se congelaba en ingles **para siempre**,
     * con la traduccion correcta guardada justo al lado y ya pagada. En un sitio
     * real eran 29.101 filas en 12 idiomas.
     *
     * El 2 esta IGUAL de protegido contra LibreTranslate que el 4 —los dos se
     * comprueban juntos al guardar (ver update_translation y el guardado del
     * gettext)—, asi que no se pierde ninguna proteccion. Lo unico que se pierde
     * es poder distinguir de un vistazo que la fila vino del premium, y eso no
     * vale una cadena sin traducir.
     */
    public function save_premium_gettext( string $original, string $translated, string $domain, string $lang_code ): bool {
        $table = $this->get_gettext_table_name( $lang_code );
        // Same de-duplication as save_premium_dictionary: keep one canonical
        // premium row per (original, domain), delete any LibreTranslate shadows.
        $ids = $this->db->get_col(
            $this->db->prepare( "SELECT id FROM `{$table}` WHERE original = %s AND domain = %s ORDER BY id ASC", $original, $domain )
        );
        if ( ! empty( $ids ) ) {
            $keep = (int) array_shift( $ids );
            $ok   = false !== $this->db->update(
                $table,
                [ 'translated' => $translated, 'status' => self::HUMAN_REVIEWED ],
                [ 'id' => $keep ],
                [ '%s', '%d' ],
                [ '%d' ]
            );
            if ( ! empty( $ids ) ) {
                $in = implode( ',', array_map( 'intval', $ids ) );
                $this->db->query( "DELETE FROM `{$table}` WHERE id IN ({$in})" );
            }
            return $ok;
        }
        return false !== $this->db->insert(
            $table,
            [ 'original' => $original, 'translated' => $translated, 'domain' => $domain, 'status' => self::HUMAN_REVIEWED ],
            [ '%s', '%s', '%s', '%d' ]
        );
    }

    /**
     * Sync original strings table — insert new originals and return IDs.
     *
     * @return array<string, object> Keyed by original string, value has ->id
     */
    public function original_strings_sync( array $new_strings ): array {
        if ( empty( $new_strings ) ) {
            return [];
        }

        $originals_table = $this->db->prefix . 'transleti_original_strings';

        // Prepare strings for SQL
        $prepared_strings = [];
        foreach ( $new_strings as $string ) {
            $prepared_strings[] = $this->db->prepare( '%s', $string );
        }

        // Find existing
        $existing = $this->db->get_results(
            "SELECT id, original FROM `{$originals_table}` WHERE BINARY original IN (" . implode( ',', $prepared_strings ) . ')',
            OBJECT_K
        );

        // OBJECT_K keys the rows by id, so the originals are in the rows, not in
        // the keys. Reading the keys compared ids with texts: nothing ever
        // matched, and every call inserted the whole set again (transleti.com
        // held "Prices" 120 times).
        $existing_originals = is_array( $existing ) ? array_map( 'strval', wp_list_pluck( $existing, 'original' ) ) : [];
        $to_insert = array_diff( $new_strings, $existing_originals );

        // Insert missing
        if ( ! empty( $to_insert ) ) {
            $insert_values = [];
            foreach ( $to_insert as $string ) {
                $insert_values[] = $this->db->prepare( '(%s)', $string );
            }
            $this->db->query( "INSERT INTO `{$originals_table}` (original) VALUES " . implode( ',', $insert_values ) );
        }

        // Return all IDs
        return $this->db->get_results(
            "SELECT id, original FROM `{$originals_table}` WHERE BINARY original IN (" . implode( ',', $prepared_strings ) . ')',
            OBJECT_K
        ) ?: [];
    }

    /**
     * Get all active translation blocks for a language.
     */
    public function get_all_translation_blocks( string $lang_code ): array {
        $table = $this->get_table_name( $lang_code );

        $cache_key = 'transleti_blocks_' . md5( $lang_code );
        $cached    = wp_cache_get( $cache_key, 'tlt' );
        if ( $cached !== false ) {
            return $cached;
        }

        $results = $this->db->get_results(
            "SELECT id, original, translated, status, block_type FROM `{$table}` WHERE block_type = " . self::BLOCK_ACTIVE,
            OBJECT_K
        );

        $results = is_array( $results ) ? $results : [];
        wp_cache_set( $cache_key, $results, 'tlt' );

        return $results;
    }

    // --- Gettext operations ---

    /**
     * Get existing gettext translations for specific strings.
     *
     * @return array<string, object> Keyed by original
     */
    public function get_gettext_translations( array $strings, string $lang_code ): array {
        if ( empty( $strings ) || $lang_code === $this->settings['default_language'] ) {
            return [];
        }

        $table = $this->get_gettext_table_name( $lang_code );

        if ( $this->db->get_var( "SHOW TABLES LIKE '$table'" ) !== $table ) {
            return [];
        }

        $placeholders = [];
        $values       = [];
        foreach ( $strings as $string ) {
            $placeholders[] = '%s';
            $values[]       = $string;
        }

        // Prefer premium/human over machine when duplicate rows share an original
        // (see get_existing_translations for the rationale).
        $query    = "SELECT original, id, translated, domain, status FROM `{$table}` WHERE status != " . self::NOT_TRANSLATED . " AND translated <> '' AND original IN (" . implode( ', ', $placeholders ) . ') ORDER BY FIELD(status, ' . self::MACHINE_TRANSLATED . ', ' . self::PREMIUM_TRANSLATED . ', ' . self::HUMAN_REVIEWED . ')';
        $prepared = $this->db->prepare( $query, $values );
        $results  = $this->db->get_results( $prepared, OBJECT_K );

        return is_array( $results ) ? $results : [];
    }

    /**
     * Get ALL gettext translations for a language.
     *
     * @return array<string, object> Keyed by original
     */
    public function get_all_gettext_translations( string $lang_code ): array {
        if ( $lang_code === $this->settings['default_language'] ) {
            return [];
        }

        $table = $this->get_gettext_table_name( $lang_code );

        if ( $this->db->get_var( "SHOW TABLES LIKE '$table'" ) !== $table ) {
            return [];
        }

        $results = $this->db->get_results(
            "SELECT original, id, translated, domain, status FROM `{$table}` WHERE status != " . self::NOT_TRANSLATED . " AND translated <> '' ORDER BY FIELD(status, " . self::MACHINE_TRANSLATED . ', ' . self::PREMIUM_TRANSLATED . ', ' . self::HUMAN_REVIEWED . ')',
            OBJECT_K
        );

        return is_array( $results ) ? $results : [];
    }

    /**
     * Return a set of md5(original|domain) keys for every gettext row that
     * already exists in this language's table (any status). Used to avoid
     * repeatedly re-registering the same unknown strings.
     *
     * @return array<string, true>
     */
    public function get_known_gettext_keys( string $lang_code ): array {
        if ( $lang_code === $this->settings['default_language'] ) {
            return [];
        }

        $table = $this->get_gettext_table_name( $lang_code );
        if ( $this->db->get_var( "SHOW TABLES LIKE '$table'" ) !== $table ) {
            return [];
        }

        $rows = $this->db->get_results( "SELECT original, domain FROM `{$table}`" );
        $keys = [];
        if ( is_array( $rows ) ) {
            foreach ( $rows as $row ) {
                $keys[ md5( $row->original . '|' . ( $row->domain ?? '' ) ) ] = true;
            }
        }
        return $keys;
    }

    /**
     * Insert or update gettext translations.
     * Skips update if the existing row has status = HUMAN_REVIEWED to protect
     * manually fixed translations from being overwritten by bad LibreTranslate output.
     */
    public function save_gettext_translation( string $original, string $translated, string $domain, int $status, string $lang_code ): void {
        $table = $this->get_gettext_table_name( $lang_code );

        // Check if exists and its status
        $existing = $this->db->get_row(
            $this->db->prepare( "SELECT id, status FROM `{$table}` WHERE original = %s AND domain = %s", $original, $domain )
        );

        if ( $existing ) {
            // Skip update if human-reviewed or premium to protect those translations
            if ( in_array( (int) $existing->status, [ self::HUMAN_REVIEWED, self::PREMIUM_TRANSLATED ], true ) ) {
                return;
            }
            $this->db->update(
                $table,
                [ 'translated' => $translated, 'status' => $status ],
                [ 'id' => $existing->id ],
                [ '%s', '%d' ],
                [ '%d' ]
            );
        } else {
            $this->db->insert(
                $table,
                [
                    'original'   => $original,
                    'translated' => $translated,
                    'domain'     => $domain,
                    'status'     => $status,
                ],
                [ '%s', '%s', '%s', '%d' ]
            );
        }
    }

    /**
     * Get translation statistics per language.
     *
     * @return array{lang_code: string, total: int, translated: int, machine: int, human: int, percentage: float}[]
     */
    public function get_translation_stats_per_language(): array {
        $raw = [];
        $languages_obj = Transleti_Core::get_instance()->get_component( 'languages' );

        // Pass 1: collect per-language counts (own total).
        // Use full locale as key so es_ES and es_AR are separate entries.
        // Use get_storage_key() for table names so es_AR → wp_transleti_dictionary_es_ar.
        foreach ( $this->settings['translation_languages'] as $lang ) {
            if ( $lang === $this->settings['default_language'] ) {
                continue;
            }

            $storage_key = $languages_obj->get_storage_key( $lang );
            $iso         = $languages_obj->get_iso_code( $lang );
            $table       = $this->get_table_name( $storage_key );
            $gt_table    = $this->get_gettext_table_name( $storage_key );

            $own_total  = 0;
            $translated = 0;
            $machine    = 0;
            $human      = 0;
            $failed     = 0;
            $rejected   = 0;

            if ( $this->db->get_var( "SHOW TABLES LIKE '$table'" ) === $table ) {
                $own_total  += (int) $this->db->get_var( "SELECT COUNT(*) FROM `{$table}`" );
                $translated += (int) $this->db->get_var( "SELECT COUNT(*) FROM `{$table}` WHERE translated <> '' AND translated IS NOT NULL" );
                $machine    += (int) $this->db->get_var( "SELECT COUNT(*) FROM `{$table}` WHERE status = " . self::MACHINE_TRANSLATED . " AND translated <> ''" );
                $human      += (int) $this->db->get_var( "SELECT COUNT(*) FROM `{$table}` WHERE status = " . self::HUMAN_REVIEWED . " AND translated <> ''" );
                $failed     += (int) $this->db->get_var( "SELECT COUNT(*) FROM `{$table}` WHERE status = " . self::LT_FAILED . " AND (translated IS NULL OR translated = '')" );
                $rejected   += (int) $this->db->get_var( "SELECT COUNT(*) FROM `{$table}` WHERE status = " . self::FOREIGN_REJECTED . "" );
            }

            if ( $this->db->get_var( "SHOW TABLES LIKE '$gt_table'" ) === $gt_table ) {
                $own_total  += (int) $this->db->get_var( "SELECT COUNT(*) FROM `{$gt_table}`" );
                $translated += (int) $this->db->get_var( "SELECT COUNT(*) FROM `{$gt_table}` WHERE translated <> '' AND translated IS NOT NULL" );
                $machine    += (int) $this->db->get_var( "SELECT COUNT(*) FROM `{$gt_table}` WHERE status = " . self::MACHINE_TRANSLATED . " AND translated <> ''" );
                $human      += (int) $this->db->get_var( "SELECT COUNT(*) FROM `{$gt_table}` WHERE status = " . self::HUMAN_REVIEWED . " AND translated <> ''" );
                $failed     += (int) $this->db->get_var( "SELECT COUNT(*) FROM `{$gt_table}` WHERE status = " . self::LT_FAILED . " AND (translated IS NULL OR translated = '')" );
                $rejected   += (int) $this->db->get_var( "SELECT COUNT(*) FROM `{$gt_table}` WHERE status = " . self::FOREIGN_REJECTED . "" );
            }

            $raw[ $lang ] = [
                'lang_code'  => $iso,
                'lang_name'  => $languages_obj->get_language_names( $lang )['native_name'] ?? $lang,
                'own_total'  => $own_total,
                'translated' => $translated,
                'machine'    => $machine,
                'human'      => $human,
                'failed'     => $failed,
                'rejected'   => $rejected,
            ];
        }

        if ( empty( $raw ) ) {
            return [];
        }

        // Baseline = the "expected" number of strings a fully-discovered
        // language should know. Use a high percentile (p90) of per-language
        // totals rather than the raw maximum: a single language polluted with
        // extra strings (e.g. admin-bar labels captured while an admin browsed
        // logged-in, or stray per-language captures) would otherwise inflate
        // the bar and peg every clean language below 100% forever. p90 ignores
        // the top outlier(s) while still reflecting a well-discovered language;
        // with few languages ceil() naturally falls back to the maximum.
        $totals = [];
        foreach ( $raw as $row ) {
            if ( $row['own_total'] > 0 ) {
                $totals[] = (int) $row['own_total'];
            }
        }
        sort( $totals );
        $baseline = 0;
        if ( ! empty( $totals ) ) {
            $idx      = (int) ceil( 0.9 * ( count( $totals ) - 1 ) );
            $baseline = $totals[ $idx ];
        }

        $stats = [];
        foreach ( $raw as $lang => $row ) {
            $expected = max( $row['own_total'], $baseline );
            if ( $expected === 0 ) {
                continue;
            }
            $translated = $row['translated'];

            // Count LT_FAILED and FOREIGN_REJECTED rows as "resolved" for
            // percentage purposes. LT_FAILED: after GETTEXT_MAX_ATTEMPTS failed
            // cron attempts the row is declared untranslatable and never retried.
            // FOREIGN_REJECTED: the captured original is foreign to the source
            // language (cross-language pollution), so it is intentionally left
            // untranslated and the native/source string is served. Neither has
            // any pending work, so leaving them in the denominator would peg the
            // bar below 100% forever even when nothing more can be done.
            $resolved = $translated + ( $row['failed'] ?? 0 ) + ( $row['rejected'] ?? 0 );

            // If every string known for THIS language is resolved, the
            // language is complete from its own perspective — show 100% even
            // if another locale has discovered more strings (those will be
            // synced and translated on the next cron pass).
            if ( $row['own_total'] > 0 && $resolved >= $row['own_total'] ) {
                $pct = 100.0;
            } else {
                $pct = round( ( $resolved / $expected ) * 100, 1 );
                // Defensive cap: never display 100% while some string is still
                // pending — round-up edge cases would otherwise mislead.
                if ( $pct >= 100 ) {
                    $pct = 99.9;
                }
            }

            $stats[ $lang ] = [
                'lang_code'  => $row['lang_code'],
                'lang_name'  => $row['lang_name'],
                'total'      => $expected,
                'translated' => $translated,
                'machine'    => $row['machine'],
                'human'      => $row['human'],
                'percentage' => $pct,
            ];
        }

        return $stats;
    }
}
