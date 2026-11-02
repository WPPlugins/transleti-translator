<?php
/**
 * Guards for the "untranslated segment" retry shared by the connector batch
 * translators (TranslatePress and WPML).
 *
 * When the engine returns a segment unchanged, the connectors retry it lowercased
 * with a trailing period and then try to restore the original casing. That retry
 * had three ways of damaging text:
 *
 * 1. Codes were "translated". A licence or registration number such as
 *    "ESFCTU0000040190012609750000000000000000VUT/AL/143084" comes back unchanged
 *    because unchanged is correct, but it counted as three or more words, so it was
 *    retried and the engine returned it with digits dropped and spaces added.
 * 2. Ordinary sentences were title-cased. Two capitalised words anywhere ("Discover
 *    ... in Rodalquilar ... We improve ...") were enough to treat the source as a
 *    title, so the whole translation went through MB_CASE_TITLE.
 * 3. Placeholders were broken by the case changes: "%1$s" became "%1$S" (no longer
 *    replaced, so it showed literally in meta descriptions) and the protection
 *    tokens became "hteph0", which the restore step no longer recognised.
 *
 * @package Transleti
 */

defined( 'ABSPATH' ) || exit;

final class Transleti_Retry_Casing {

    /** Prefix of the tokens used here to shield format placeholders. */
    const TOKEN = 'RCPH';

    /**
     * A code token: uppercase letters, digits and / . _ - mixing letters AND digits,
     * eight characters or more, starting and ending with a letter or digit
     * ("VUT/AL/143084", "HUTB-012345", "LU-P-5202").
     */
    const CODE_TOKEN = '/(?<![\p{L}\p{N}])(?=[\p{Lu}\p{N}\/._-]*\p{N})(?=[\p{Lu}\p{N}\/._-]*\p{Lu})[\p{Lu}\p{N}][\p{Lu}\p{N}\/._-]{6,}[\p{Lu}\p{N}](?![\p{L}\p{N}])/u';

    /**
     * Does the segment look like a code (registration number, reference, SKU) rather
     * than words? The engine is right to leave these alone, so they are not retried.
     *
     * Either it has digits and no lowercase letter at all, or it is a code token with
     * at most a short label ("Licence: HUTB-012345"). A sentence or an address that
     * merely CONTAINS a code ("Rúa do Porto 5, LU-P-5202, Ribadeo, Spain") is text: it
     * is retried, with the code shielded by protect() so the engine cannot touch it.
     *
     * HTML entities are decoded first: "&#039;" counted as digits, so an all-caps name
     * with an apostrophe ("VILLA D&#039;ORO") passed for a code.
     */
    public static function is_code_like( string $text ): bool {
        $text = trim( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
        if ( '' === $text ) {
            return false;
        }
        if ( preg_match( '/\d/', $text ) && ! preg_match( '/\p{Ll}/u', $text ) ) {
            return true;
        }
        if ( ! preg_match( self::CODE_TOKEN, $text ) ) {
            return false;
        }
        preg_match_all( '/\p{L}{2,}/u', (string) preg_replace( self::CODE_TOKEN, ' ', $text ), $words );
        return count( $words[0] ) < 3;
    }

    /**
     * Casing style of the source: 'upper', 'title', 'sentence' or 'none'.
     *
     * Title case needs the text to start with a capital and at least 60% of its
     * words of four letters or more to be capitalised, with two such words at least.
     * Short words are ignored because titles often keep them lowercase ("Pool and
     * Garden"). Any other text that starts with a capital is a 'sentence': the retry
     * lowercased it, so its first letter and each one after . ! ? get their capital
     * back. Text starting in lowercase stays 'none'.
     */
    public static function detect( string $text ): string {
        if ( ! preg_match( '/\p{L}/u', $text ) ) {
            return 'none';
        }
        if ( mb_strtoupper( $text, 'UTF-8' ) === $text ) {
            return 'upper';
        }
        if ( ! preg_match( '/^\P{L}*\p{Lu}/u', $text ) ) {
            return 'none';
        }
        preg_match_all( '/\p{L}[\p{L}\'’-]*/u', $text, $m );
        $long = 0;
        $caps = 0;
        foreach ( $m[0] as $word ) {
            if ( mb_strlen( $word ) < 4 ) {
                continue;
            }
            $long++;
            if ( preg_match( '/^\p{Lu}/u', $word ) ) {
                $caps++;
            }
        }
        return ( $long >= 2 && $caps / $long >= 0.6 ) ? 'title' : 'sentence';
    }

    /**
     * Style to apply to each piece when the retry translates a text in parts.
     * Sentence capitals belong to the reassembled whole, not to every piece.
     */
    public static function part_style( string $style ): string {
        return 'sentence' === $style ? 'none' : $style;
    }

    /**
     * Give back the capital to names the engine passed through unchanged.
     *
     * The retry lowercases the source, so a place name such as "Rodalquilar" comes
     * back as "rodalquilar". Every word capitalised in the source (four letters or
     * more, not the first word, which is capitalised anyway in a sentence) that
     * appears in the translation as the same word in lowercase gets its capital back.
     * Only whole words are touched, and only exact matches, so translated words are
     * never altered.
     */
    private static function restore_proper_nouns( string $translated, string $source ): string {
        preg_match_all( '/(?<=[\s,;:(«"“\'])\p{Lu}[\p{L}\'’-]{3,}/u', $source, $m );
        foreach ( array_unique( $m[0] ) as $name ) {
            $lower = mb_strtolower( $name, 'UTF-8' );
            if ( $lower === $name ) {
                continue;
            }
            $translated = preg_replace(
                '/(?<![\p{L}\p{N}])' . preg_quote( $lower, '/' ) . '(?![\p{L}\p{N}])/u',
                $name,
                $translated
            );
        }
        return $translated;
    }

    /** Style to apply to the reassembled text after a translation in parts. */
    public static function whole_style( string $style ): string {
        return 'sentence' === $style ? 'sentence' : 'none';
    }

    /**
     * Shield the placeholders WordPress text uses (%s, %d, %f, positional %1$s,
     * precision %.2f, and %%) behind tokens, so the lowercasing and the casing
     * restore cannot touch them.
     *
     * Deliberately narrow: no flags or widths, so ordinary text such as "50% off"
     * ("% o") or "100% sure" is never mistaken for a placeholder.
     *
     * Code tokens inside text ("LU-P-5202" in an address) are shielded the same way:
     * the engine dropped digits and added spaces to them.
     *
     * @return array [ protected text, token => placeholder map ]
     */
    public static function protect( string $text ): array {
        $map = array();
        $idx = 0;
        $shield = function ( $m ) use ( &$map, &$idx ) {
            $token         = self::TOKEN . $idx++;
            $map[ $token ] = $m[0];
            return $token;
        };
        // Codes first: once a placeholder is a token, "100%d" reads "100RCPH0",
        // which looks like a code itself and would be shielded twice.
        $text = preg_replace_callback( self::CODE_TOKEN, $shield, $text );
        $text = preg_replace_callback( '/%(?:\d+\$)?(?:\.\d+)?[sdf]|%%/', $shield, $text );
        return array( $text, $map );
    }

    /**
     * Apply the source casing to a retried translation, then put the placeholders
     * back. Token matching ignores case, because the retry lowercases everything
     * before translating. The connectors' own HTEPH/SCPH tokens are uppercased again
     * so their restore step still finds them.
     *
     * Returns null if a placeholder did not survive the engine (token dropped or
     * mangled): the caller treats that as a failed retry and keeps the source text,
     * which is better than a translation that silently lost "%1$s".
     */
    public static function finish( string $translated, string $style, array $map, string $source = '' ): ?string {
        if ( '' !== $source && ( 'sentence' === $style || 'none' === $style ) ) {
            $translated = self::restore_proper_nouns( $translated, $source );
        }
        if ( 'upper' === $style ) {
            $translated = mb_strtoupper( $translated, 'UTF-8' );
        } elseif ( 'title' === $style ) {
            $translated = mb_convert_case( $translated, MB_CASE_TITLE, 'UTF-8' );
        } elseif ( 'sentence' === $style ) {
            // First letter of the text and first letter after . ! ? (scripts without
            // case, such as Chinese or Japanese, are left as they are).
            $translated = preg_replace_callback(
                '/(^|[.!?]\s+)(\P{L}*)(\p{Ll})/u',
                function ( $m ) {
                    return $m[1] . $m[2] . mb_strtoupper( $m[3], 'UTF-8' );
                },
                $translated
            );
        }

        // Tokens can sit right against digits or CJK text ("100RCPH0", "订下rcph0"),
        // so they are found by "no letter before, no digit after", not by \b.
        $translated = preg_replace_callback(
            '/(?<![a-z])(hteph|scph)(\d+)(?!\d)/i',
            function ( $m ) {
                return strtoupper( $m[1] ) . $m[2];
            },
            $translated
        );

        if ( $map ) {
            $restored   = array();
            $translated = preg_replace_callback(
                '/(?<![a-z])' . self::TOKEN . '(\d+)(?!\d)/i',
                function ( $m ) use ( $map, &$restored ) {
                    $token = self::TOKEN . $m[1];
                    if ( ! isset( $map[ $token ] ) ) {
                        return $m[0];
                    }
                    $restored[ $token ] = true;
                    return $map[ $token ];
                },
                $translated
            );
            if ( count( $restored ) !== count( $map ) ) {
                return null;
            }
        }
        return $translated;
    }
}
