<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Loads a script-appropriate webfont on non-Latin translated pages.
 *
 * Most themes ship a Latin-only body font (e.g. Source Sans Pro), which has no
 * glyphs for Devanagari, CJK, Arabic, Thai or Hebrew. On a device without those
 * system fonts the translated text then renders as empty "tofu" boxes — the page
 * IS translated, but unreadable. This pulls the matching Google Noto family for
 * the current language and points the body font-family at it, so the translation
 * is actually visible.
 *
 * Design:
 *  - Only fires for the active NON-LATIN target language (Latin/Greek/Cyrillic
 *    are already covered by typical theme fonts, so we never touch them).
 *  - The override targets the body, structural containers, form controls and
 *    headings and lets inheritance carry the font to inline text. It does NOT
 *    blanket every span/a/i, so icon fonts (.dashicons, FontAwesome, WooCommerce)
 *    keep their own font-family and are not broken.
 *  - Off-switch: setting `load_webfonts` = 'no', or filter `transleti_load_webfonts`.
 *    The Noto family can be swapped via the `transleti_webfont` filter.
 */
class Transleti_Webfonts {

    /**
     * lang (2-letter) => [ Google Fonts family query, CSS family name ].
     * Chinese variants are resolved by full locale in family_for().
     */
    private const FONTS = [
        'hi' => [ 'Noto+Sans+Devanagari:wght@400;500;600;700', 'Noto Sans Devanagari' ],
        'mr' => [ 'Noto+Sans+Devanagari:wght@400;500;600;700', 'Noto Sans Devanagari' ],
        'ne' => [ 'Noto+Sans+Devanagari:wght@400;500;600;700', 'Noto Sans Devanagari' ],
        'bn' => [ 'Noto+Sans+Bengali:wght@400;500;600;700', 'Noto Sans Bengali' ],
        'ta' => [ 'Noto+Sans+Tamil:wght@400;500;600;700', 'Noto Sans Tamil' ],
        'te' => [ 'Noto+Sans+Telugu:wght@400;500;600;700', 'Noto Sans Telugu' ],
        'kn' => [ 'Noto+Sans+Kannada:wght@400;500;600;700', 'Noto Sans Kannada' ],
        'ml' => [ 'Noto+Sans+Malayalam:wght@400;500;600;700', 'Noto Sans Malayalam' ],
        'gu' => [ 'Noto+Sans+Gujarati:wght@400;500;600;700', 'Noto Sans Gujarati' ],
        'pa' => [ 'Noto+Sans+Gurmukhi:wght@400;500;600;700', 'Noto Sans Gurmukhi' ],
        'si' => [ 'Noto+Sans+Sinhala:wght@400;500;600;700', 'Noto Sans Sinhala' ],
        'km' => [ 'Noto+Sans+Khmer:wght@400;500;600;700', 'Noto Sans Khmer' ],
        'my' => [ 'Noto+Sans+Myanmar:wght@400;500;600;700', 'Noto Sans Myanmar' ],
        'th' => [ 'Noto+Sans+Thai:wght@400;500;600;700', 'Noto Sans Thai' ],
        'lo' => [ 'Noto+Sans+Lao:wght@400;500;600;700', 'Noto Sans Lao' ],
        'ka' => [ 'Noto+Sans+Georgian:wght@400;500;600;700', 'Noto Sans Georgian' ],
        'am' => [ 'Noto+Sans+Ethiopic:wght@400;500;600;700', 'Noto Sans Ethiopic' ],
        'he' => [ 'Noto+Sans+Hebrew:wght@400;500;600;700', 'Noto Sans Hebrew' ],
        'iw' => [ 'Noto+Sans+Hebrew:wght@400;500;600;700', 'Noto Sans Hebrew' ],
        'ar' => [ 'Noto+Sans+Arabic:wght@400;500;600;700', 'Noto Sans Arabic' ],
        'fa' => [ 'Noto+Sans+Arabic:wght@400;500;600;700', 'Noto Sans Arabic' ],
        'ur' => [ 'Noto+Sans+Arabic:wght@400;500;600;700', 'Noto Sans Arabic' ],
        'ja' => [ 'Noto+Sans+JP:wght@400;500;600;700', 'Noto Sans JP' ],
        'ko' => [ 'Noto+Sans+KR:wght@400;500;600;700', 'Noto Sans KR' ],
        'zh' => [ 'Noto+Sans+SC:wght@400;500;600;700', 'Noto Sans SC' ],
    ];

    /** Chinese/regional families resolved by full normalised locale. */
    private const FONTS_BY_LOCALE = [
        'zh-tw' => [ 'Noto+Sans+TC:wght@400;500;600;700', 'Noto Sans TC' ],
        'zh-hk' => [ 'Noto+Sans+HK:wght@400;500;600;700', 'Noto Sans HK' ],
        'zh-hant' => [ 'Noto+Sans+TC:wght@400;500;600;700', 'Noto Sans TC' ],
    ];

    /** Resolve the [ family-query, family-name ] for a locale, or null. */
    private static function family_for( string $locale ): ?array {
        $norm  = strtolower( str_replace( '_', '-', $locale ) );
        $lang2 = substr( $norm, 0, 2 );
        if ( isset( self::FONTS_BY_LOCALE[ $norm ] ) ) {
            return self::FONTS_BY_LOCALE[ $norm ];
        }
        return self::FONTS[ $lang2 ] ?? null;
    }

    /**
     * wp_head callback. Prints the font <link> + a scoped override for the active
     * non-Latin language. No-op for the source language and for Latin scripts.
     */
    public static function render_head(): void {
        global $transleti_current_language;

        $settings = get_option( 'transleti_settings', [] );
        $enabled  = ! isset( $settings['load_webfonts'] ) || $settings['load_webfonts'] !== 'no';

        // Flag font — emit on every frontend page (independent of the current
        // language). The language switcher renders country flags as emoji, which
        // platforms whose system fonts omit them (Windows, minimal Linux) draw as
        // empty boxes/letters. Scoped by unicode-range to flag code points only,
        // so it never touches any other text.
        /** Filter: return false to skip the switcher flag webfont. */
        if ( apply_filters( 'transleti_load_flag_font', $enabled ) ) {
            self::render_flag_font();
        }

        $locale = is_string( $transleti_current_language ?? null ) ? $transleti_current_language : '';
        if ( $locale === '' ) {
            return;
        }

        /** Filter: return false to disable webfont loading entirely. */
        if ( ! apply_filters( 'transleti_load_webfonts', $enabled, $locale ) ) {
            return;
        }

        $font = self::family_for( $locale );
        if ( $font === null ) {
            return; // Latin/Greek/Cyrillic — theme font already covers it.
        }
        list( $family, $name ) = $font;

        /** Filter: override the CSS font-family name for this locale. */
        $name = (string) apply_filters( 'transleti_webfont', $name, $locale );

        $href = 'https://fonts.googleapis.com/css2?family=' . $family . '&display=swap';

        echo "\n<link rel=\"preconnect\" href=\"https://fonts.gstatic.com\" crossorigin>\n";
        // Emitted into the translated-page output buffer after wp_head has already
        // run, so wp_enqueue_style() is no longer available; href is escaped via esc_url().
        // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet
        echo '<link rel="stylesheet" href="' . esc_url( $href ) . "\">\n";
        // Override body + containers + form controls + headings only; inheritance
        // carries the font to inline text. Icon elements keep their own family.
        printf(
            "<style id=\"transleti-webfont\">html body,"
            . "body button,body input,body select,body textarea,body optgroup,"
            . "body h1,body h2,body h3,body h4,body h5,body h6,"
            . ".entry-title,.entry-content,.main-navigation,.site-info,.widget,"
            . ".site-content,.wp-block-button__link,.button,.gb-headline,.gb-text"
            . "{font-family:\"%s\",-apple-system,BlinkMacSystemFont,\"Segoe UI\",system-ui,sans-serif !important;}</style>\n",
            esc_attr( $name )
        );
    }

    /**
     * Print a bundled flag webfont limited (via unicode-range) to the regional-
     * indicator and subdivision-flag code points, applied to the switcher's flag
     * spans. Makes emoji flags render on platforms whose system fonts lack them,
     * without affecting any other glyph on the page.
     */
    private static function render_flag_font(): void {
        $url = plugins_url( 'assets/fonts/TwemojiCountryFlags.woff2', dirname( __DIR__ ) . '/transleti-translator.php' );
        printf(
            "\n<style id=\"transleti-flag-font\">"
            . "@font-face{font-family:'Twemoji Country Flags';"
            . "unicode-range:U+1F1E6-1F1FF,U+1F3F4,U+E0062-E007F;"
            . "src:url('%s') format('woff2');font-display:swap;}"
            . ".transleti-flag-emoji,.transleti-current-flag"
            . "{font-family:'Twemoji Country Flags','Noto Color Emoji','Apple Color Emoji','Segoe UI Emoji',sans-serif;}"
            . "</style>\n",
            esc_url( $url )
        );
    }
}
