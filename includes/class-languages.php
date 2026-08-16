<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Language data: names, codes, flags for all supported languages.
 */
class Transleti_Languages {

    /**
     * Complete list of supported languages.
     * Keys are WordPress locale codes.
     */
    private array $languages = [
        'en_US' => [ 'english_name' => 'English',           'native_name' => 'English',          'iso' => 'en', 'country' => 'US' ],
        'en_GB' => [ 'english_name' => 'English (UK)',       'native_name' => 'English (UK)',     'iso' => 'en', 'country' => 'GB' ],
        'en_AU' => [ 'english_name' => 'English (Australia)', 'native_name' => 'English (Australia)', 'iso' => 'en', 'country' => 'AU' ],
        'en_CA' => [ 'english_name' => 'English (Canada)',      'native_name' => 'English (Canada)',      'iso' => 'en', 'country' => 'CA' ],
        'en_IE' => [ 'english_name' => 'English (Ireland)',     'native_name' => 'English (Ireland)',     'iso' => 'en', 'country' => 'IE' ],
        'en_NZ' => [ 'english_name' => 'English (New Zealand)', 'native_name' => 'English (New Zealand)', 'iso' => 'en', 'country' => 'NZ' ],
        'en_SG' => [ 'english_name' => 'English (Singapore)',   'native_name' => 'English (Singapore)',   'iso' => 'en', 'country' => 'SG' ],
        'sq'    => [ 'english_name' => 'Albanian',           'native_name' => 'Shqip',            'iso' => 'sq', 'country' => 'AL' ],
        'ar'    => [ 'english_name' => 'Arabic',             'native_name' => 'العربية',           'iso' => 'ar', 'country' => 'SA', 'rtl' => true ],
        'az'    => [ 'english_name' => 'Azerbaijani',        'native_name' => 'Azərbaycan',       'iso' => 'az', 'country' => 'AZ' ],
        'eu'    => [ 'english_name' => 'Basque',             'native_name' => 'Euskara',          'iso' => 'eu', 'country' => 'ES' ],
        'bn_BD' => [ 'english_name' => 'Bengali',            'native_name' => 'বাংলা',             'iso' => 'bn', 'country' => 'BD' ],
        'bg_BG' => [ 'english_name' => 'Bulgarian',          'native_name' => 'Български',        'iso' => 'bg', 'country' => 'BG' ],
        'ca'    => [ 'english_name' => 'Catalan',            'native_name' => 'Català',           'iso' => 'ca', 'country' => 'ES' ],
        'zh_CN' => [ 'english_name' => 'Chinese (Simplified)',  'native_name' => '简体中文',          'iso' => 'zh', 'country' => 'CN' ],
        'zh_TW' => [ 'english_name' => 'Chinese (Traditional)', 'native_name' => '繁體中文',          'iso' => 'zt', 'country' => 'TW' ],
        'cs_CZ' => [ 'english_name' => 'Czech',              'native_name' => 'Čeština',          'iso' => 'cs', 'country' => 'CZ' ],
        'da_DK' => [ 'english_name' => 'Danish',             'native_name' => 'Dansk',            'iso' => 'da', 'country' => 'DK' ],
        'nl_NL' => [ 'english_name' => 'Dutch',              'native_name' => 'Nederlands',       'iso' => 'nl', 'country' => 'NL' ],
        'eo'    => [ 'english_name' => 'Esperanto',          'native_name' => 'Esperanto',        'iso' => 'eo', 'country' => '' ],
        'et'    => [ 'english_name' => 'Estonian',           'native_name' => 'Eesti',            'iso' => 'et', 'country' => 'EE' ],
        'fi'    => [ 'english_name' => 'Finnish',            'native_name' => 'Suomi',            'iso' => 'fi', 'country' => 'FI' ],
        'fr_FR' => [ 'english_name' => 'French',             'native_name' => 'Français',         'iso' => 'fr', 'country' => 'FR' ],
        'gl_ES' => [ 'english_name' => 'Galician',           'native_name' => 'Galego',           'iso' => 'gl', 'country' => 'ES' ],
        'de_DE' => [ 'english_name' => 'German',             'native_name' => 'Deutsch',          'iso' => 'de', 'country' => 'DE' ],
        'el'    => [ 'english_name' => 'Greek',              'native_name' => 'Ελληνικά',         'iso' => 'el', 'country' => 'GR' ],
        'he_IL' => [ 'english_name' => 'Hebrew',             'native_name' => 'עברית',             'iso' => 'he', 'country' => 'IL', 'rtl' => true ],
        'hi_IN' => [ 'english_name' => 'Hindi',              'native_name' => 'हिन्दी',            'iso' => 'hi', 'country' => 'IN' ],
        'hu_HU' => [ 'english_name' => 'Hungarian',          'native_name' => 'Magyar',           'iso' => 'hu', 'country' => 'HU' ],
        'id_ID' => [ 'english_name' => 'Indonesian',         'native_name' => 'Bahasa Indonesia', 'iso' => 'id', 'country' => 'ID' ],
        'ga'    => [ 'english_name' => 'Irish',              'native_name' => 'Gaeilge',          'iso' => 'ga', 'country' => 'IE' ],
        'it_IT' => [ 'english_name' => 'Italian',            'native_name' => 'Italiano',         'iso' => 'it', 'country' => 'IT' ],
        'ja'    => [ 'english_name' => 'Japanese',           'native_name' => '日本語',             'iso' => 'ja', 'country' => 'JP' ],
        'ko_KR' => [ 'english_name' => 'Korean',             'native_name' => '한국어',             'iso' => 'ko', 'country' => 'KR' ],
        'ky_KG' => [ 'english_name' => 'Kyrgyz',             'native_name' => 'Кыргызча',         'iso' => 'ky', 'country' => 'KG' ],
        'lv'    => [ 'english_name' => 'Latvian',            'native_name' => 'Latviešu',         'iso' => 'lv', 'country' => 'LV' ],
        'lt_LT' => [ 'english_name' => 'Lithuanian',         'native_name' => 'Lietuvių',         'iso' => 'lt', 'country' => 'LT' ],
        'ms_MY' => [ 'english_name' => 'Malay',              'native_name' => 'Bahasa Melayu',    'iso' => 'ms', 'country' => 'MY' ],
        'nb_NO' => [ 'english_name' => 'Norwegian Bokmål',   'native_name' => 'Norsk bokmål',     'iso' => 'nb', 'country' => 'NO' ],
        'fa_IR' => [ 'english_name' => 'Persian',            'native_name' => 'فارسی',             'iso' => 'fa', 'country' => 'IR', 'rtl' => true ],
        'pl_PL' => [ 'english_name' => 'Polish',             'native_name' => 'Polski',           'iso' => 'pl', 'country' => 'PL' ],
        'pt_PT' => [ 'english_name' => 'Portuguese',         'native_name' => 'Português',        'iso' => 'pt', 'country' => 'PT' ],
        'pt_BR' => [ 'english_name' => 'Portuguese (Brazil)', 'native_name' => 'Português (Brasil)', 'iso' => 'pt', 'country' => 'BR' ],
        'ro_RO' => [ 'english_name' => 'Romanian',           'native_name' => 'Română',           'iso' => 'ro', 'country' => 'RO' ],
        'ru_RU' => [ 'english_name' => 'Russian',            'native_name' => 'Русский',          'iso' => 'ru', 'country' => 'RU' ],
        'sk_SK' => [ 'english_name' => 'Slovak',             'native_name' => 'Slovenčina',       'iso' => 'sk', 'country' => 'SK' ],
        'sl_SI' => [ 'english_name' => 'Slovenian',          'native_name' => 'Slovenščina',      'iso' => 'sl', 'country' => 'SI' ],
        'es_ES' => [ 'english_name' => 'Spanish',            'native_name' => 'Español',          'iso' => 'es', 'country' => 'ES' ],
        'es_AR' => [ 'english_name' => 'Spanish (Argentina)', 'native_name' => 'Español (Argentina)', 'iso' => 'es', 'country' => 'AR' ],
        'es_MX' => [ 'english_name' => 'Spanish (Mexico)',    'native_name' => 'Español (México)',    'iso' => 'es', 'country' => 'MX' ],
        'sv_SE' => [ 'english_name' => 'Swedish',            'native_name' => 'Svenska',          'iso' => 'sv', 'country' => 'SE' ],
        'tl'    => [ 'english_name' => 'Tagalog',            'native_name' => 'Tagalog',          'iso' => 'tl', 'country' => 'PH' ],
        'th'    => [ 'english_name' => 'Thai',               'native_name' => 'ไทย',               'iso' => 'th', 'country' => 'TH' ],
        'tr_TR' => [ 'english_name' => 'Turkish',            'native_name' => 'Türkçe',           'iso' => 'tr', 'country' => 'TR' ],
        'uk'    => [ 'english_name' => 'Ukrainian',          'native_name' => 'Українська',       'iso' => 'uk', 'country' => 'UA' ],
        'ur'    => [ 'english_name' => 'Urdu',               'native_name' => 'اردو',              'iso' => 'ur', 'country' => 'PK', 'rtl' => true ],
        'vi'    => [ 'english_name' => 'Vietnamese',         'native_name' => 'Tiếng Việt',       'iso' => 'vi', 'country' => 'VN' ],
    ];

    /**
     * Get all available languages.
     */
    public function get_languages(): array {
        return $this->languages;
    }

    /**
     * Get all supported languages.
     */
    public function get_all_languages(): array {
        return $this->languages;
    }

    /**
     * Get language data by locale code.
     */
    public function get_language( string $locale ): ?array {
        return $this->languages[ $locale ] ?? null;
    }

    /**
     * Get language names for a single locale or array of locales.
     *
     * @param string|array $language_codes Single locale string or array of locales
     * @param string       $name_type      'english_name' or 'native_name'
     * @return array|null  For single: full language data array. For array: names indexed by code.
     */
    public function get_language_names( string|array $language_codes, string $name_type = 'english_name' ): array|null {
        // Single locale: return full language data
        if ( is_string( $language_codes ) ) {
            return $this->languages[ $language_codes ] ?? null;
        }

        // Array: return names indexed by code
        $names = [];
        foreach ( $language_codes as $code ) {
            if ( isset( $this->languages[ $code ] ) ) {
                $names[ $code ] = $this->languages[ $code ][ $name_type ];
            } else {
                $names[ $code ] = $code;
            }
        }
        return $names;
    }

    /**
     * Get ISO 639-1 code for a locale.
     */
    public function get_iso_code( string $locale ): string {
        if ( isset( $this->languages[ $locale ] ) ) {
            return $this->languages[ $locale ]['iso'];
        }
        // Fallback: take first two chars
        return strtolower( substr( $locale, 0, 2 ) );
    }

    /**
     * Get ISO codes for multiple locales.
     */
    public function get_iso_codes( array $locales ): array {
        $codes = [];
        foreach ( $locales as $locale ) {
            $codes[ $locale ] = $this->get_iso_code( $locale );
        }
        return $codes;
    }

    /**
     * Get URL slug for a locale.
     * Prefers short unique code (e.g. 'en', 'es', 'pt-br').
     */
    public function get_default_url_slug( string $locale ): string {
        $iso = $this->get_iso_code( $locale );

        // For regional variants, append region
        $regional = [ 'en_GB', 'en_AU', 'en_CA', 'en_IE', 'en_NZ', 'en_SG', 'pt_BR', 'zh_TW', 'es_AR', 'es_MX' ];
        if ( in_array( $locale, $regional, true ) ) {
            $parts = explode( '_', $locale );
            if ( isset( $parts[1] ) ) {
                return $iso . '-' . strtolower( $parts[1] );
            }
        }

        return $iso;
    }

    /**
     * Get a locale-specific storage key for database table names.
     *
     * Unlike get_iso_code() which returns just the language part (e.g. 'es' for
     * both es_ES and es_AR), this method distinguishes regional variants so
     * each locale gets its own dictionary table: es_ES → 'es', es_AR → 'es_ar'.
     *
     * @param string $locale  Full locale, e.g. 'es_AR', 'pt_BR', 'en_US'
     * @return string         Storage key, e.g. 'es', 'es_ar', 'pt_br'
     */
    public function get_storage_key( string $locale ): string {
        $iso = $this->get_iso_code( $locale );

        // Regional variants get their own table to avoid collisions.
        // es_AR and es_ES both map to ISO 'es' but must be separate.
        // Use strtolower on regional array for case-insensitive comparison.
        $regional = [ 'en_GB', 'en_AU', 'en_CA', 'en_IE', 'en_NZ', 'en_SG', 'pt_BR', 'zh_TW', 'es_AR', 'es_MX', 'zh_CN', 'zh_HK' ];
        if ( in_array( strtolower( $locale ), array_map( 'strtolower', $regional ), true ) ) {
            $parts = explode( '_', $locale );
            if ( isset( $parts[1] ) ) {
                return $iso . '_' . strtolower( $parts[1] );
            }
        }

        return $iso;
    }

    /**
     * Get the hreflang code for a locale.
     *
     * Returns ISO 639-1 alone for primary locales (es, fr, de) and
     * ISO + region for regional variants (es-ar, pt-br, en-gb). Used in
     * both <head> alternates and XML sitemap entries — they MUST match
     * exactly or Google rejects the bidirectional confirmation.
     */
    public function get_hreflang_code( string $locale ): string {
        return $this->get_default_url_slug( $locale );
    }

    /**
     * Check if a language is RTL.
     */
    public function is_rtl( string $locale ): bool {
        return ! empty( $this->languages[ $locale ]['rtl'] );
    }

    /**
     * Validate that a locale code is known.
     */
    public function is_valid_language( string $locale ): bool {
        return isset( $this->languages[ $locale ] );
    }

    /**
     * Get flag emoji for a locale.
     * Uses Unicode Regional Indicator symbols (U+1F1E6–U+1F1FF).
     *
     * @param string $locale The locale code (e.g. 'en_US', 'es_MX')
     * @return string Emoji flag like 🇺🇸 or 🇬🇧
     */
    public function get_flag_emoji( string $locale ): string {
        $country = $this->languages[ $locale ]['country'] ?? '';
        if ( empty( $country ) || strlen( $country ) !== 2 ) {
            return '🌐';
        }

        // Regional Indicator symbols: A-Z (0x41) -> U+1F1E6 (0x1F1E6)
        $ord_a = ord( 'A' );
        $ri_base = 0x1F1E6; // Regional Indicator capital A

        $c1 = ord( strtoupper( $country[0] ) );
        $c2 = ord( strtoupper( $country[1] ) );

        if ( $c1 < $ord_a || $c1 > $ord_a + 25 || $c2 < $ord_a || $c2 > $ord_a + 25 ) {
            return '🌐';
        }

        $emoji = pack( 'N', $ri_base + ( $c1 - $ord_a ) ) . pack( 'N', $ri_base + ( $c2 - $ord_a ) );
        return mb_convert_encoding( $emoji, 'UTF-8', 'UTF-32BE' );
    }

    /**
     * Get flag image URL for a locale.
     * @deprecated Use get_flag_emoji() instead — PNG flags are no longer bundled.
     */
    public function get_flag_url( string $locale ): string {
        return '';
    }
}
