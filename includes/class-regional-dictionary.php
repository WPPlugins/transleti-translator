<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Regional vocabulary post-processor.
 *
 * LibreTranslate ships a single model per ISO base (one `pt`, one `en`), so
 * pt_BR and pt_PT — or en_US and en_GB — return identical text. Google then
 * collapses the regional pages under a single canonical and stops indexing
 * the variant, hurting regional SEO.
 *
 * We close that gap by applying locale-specific substitution dictionaries
 * after translation. The "default" variant (whichever the LT model emits —
 * typically pt_BR / en_US, the largest training corpus) gets no transform;
 * the regional variants pick up the words that actually distinguish them
 * for both readers and search engines.
 *
 * Dictionaries ship with the plugin so new installs benefit automatically.
 * Site owners can extend or override via the `transleti_regional_dictionary` filter.
 */
class Transleti_Regional_Dictionary {

    /**
     * Substitute regional vocabulary in a single translated string.
     *
     * @param string $text          Translated text returned by LT.
     * @param string $target_locale Full locale (e.g. 'pt_PT', 'en_GB').
     */
    public static function apply( string $text, string $target_locale ): string {
        if ( $text === '' ) {
            return $text;
        }

        $dictionary = self::get_dictionary( $target_locale );
        if ( empty( $dictionary ) ) {
            return $text;
        }

        // Need at least one letter to be worth scanning.
        if ( ! preg_match( '/\p{L}/u', $text ) ) {
            return $text;
        }

        // Walk the text in HTML-aware chunks so we never touch tag innards
        // (attribute names, URLs in href, class names, etc.).
        $parts = preg_split( '/(<[^>]+>)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
        if ( $parts === false ) {
            return $text;
        }

        foreach ( $parts as $i => $part ) {
            if ( $part === '' || ( isset( $part[0] ) && $part[0] === '<' ) ) {
                continue;
            }
            $parts[ $i ] = self::substitute( $part, $dictionary );
        }

        return implode( '', $parts );
    }

    /**
     * Substitute regional vocabulary across a [original => translated] map.
     */
    public static function apply_array( array $translations, string $target_locale ): array {
        if ( empty( $translations ) ) {
            return $translations;
        }
        $dictionary = self::get_dictionary( $target_locale );
        if ( empty( $dictionary ) ) {
            return $translations;
        }
        foreach ( $translations as $original => $translated ) {
            $translations[ $original ] = self::apply( $translated, $target_locale );
        }
        return $translations;
    }

    /**
     * Apply the dictionary to a piece of text. Word-boundary aware (so
     * "color" matches but "colorectal" doesn't), case-preserving so
     * "Color" → "Colour" and "COLOR" → "COLOUR" stay natural.
     */
    private static function substitute( string $text, array $dictionary ): string {
        foreach ( $dictionary as $from => $to ) {
            // Skip our own protection placeholders if any leaked through.
            if ( preg_match( '/^(HTEPH|SCPH|DNTPH)\d+$/', $from ) ) {
                continue;
            }
            // Unicode-aware word boundary: the lookarounds reject letters/numbers
            // on either side so we don't mangle "centerpiece" when matching "center".
            $pattern = '/(?<![\p{L}\p{N}])' . preg_quote( $from, '/' ) . '(?![\p{L}\p{N}])/iu';
            $text    = preg_replace_callback(
                $pattern,
                static function ( $m ) use ( $to ) {
                    return self::match_case( $m[0], $to );
                },
                $text
            );
        }
        return $text;
    }

    /**
     * Preserve the source's casing pattern (UPPER / Title / lower) on the
     * replacement so substitutions don't break the visual flow.
     */
    private static function match_case( string $source, string $replacement ): string {
        $upper = mb_strtoupper( $source, 'UTF-8' );
        $lower = mb_strtolower( $source, 'UTF-8' );

        // ALL CAPS (and contains at least one cased letter)
        if ( $source === $upper && $source !== $lower ) {
            return mb_strtoupper( $replacement, 'UTF-8' );
        }

        // Title case: first letter uppercase, rest as-is
        $first       = mb_substr( $source, 0, 1, 'UTF-8' );
        $first_upper = mb_strtoupper( $first, 'UTF-8' );
        $first_lower = mb_strtolower( $first, 'UTF-8' );
        if ( $first === $first_upper && $first_upper !== $first_lower ) {
            return mb_strtoupper( mb_substr( $replacement, 0, 1, 'UTF-8' ), 'UTF-8' )
                 . mb_substr( $replacement, 1, null, 'UTF-8' );
        }

        return $replacement;
    }

    /**
     * Return the active dictionary for a locale, sorted longest-key first
     * (so multi-word entries like "café da manhã" match before "café").
     */
    public static function get_dictionary( string $locale ): array {
        static $cache = [];
        if ( isset( $cache[ $locale ] ) ) {
            return $cache[ $locale ];
        }

        $raw = self::get_raw_dictionary( $locale );

        /**
         * Filter: extend or override the regional dictionary.
         *
         * @param array  $dictionary [ from => to ] map.
         * @param string $locale     Full locale string (e.g. 'pt_PT').
         */
        $raw = (array) apply_filters( 'transleti_regional_dictionary', $raw, $locale );

        uksort(
            $raw,
            static function ( $a, $b ) {
                return mb_strlen( (string) $b ) - mb_strlen( (string) $a );
            }
        );

        $cache[ $locale ] = $raw;
        return $raw;
    }

    private static function get_raw_dictionary( string $locale ): array {
        switch ( $locale ) {
            case 'pt_PT':
                return self::dict_pt_pt();
            case 'en_GB':
            case 'en_AU':
            case 'en_NZ':
            case 'en_IE':
            case 'en_ZA':
            case 'en_SG':
                return self::dict_en_gb();
            case 'en_CA':
                return self::dict_en_ca();
            case 'es_AR':
                return self::dict_es_ar();
            case 'es_MX':
                return self::dict_es_mx();
            default:
                return [];
        }
    }

    /**
     * pt_BR (LT default) → pt_PT.
     *
     * Conservative list: only words whose meaning doesn't drift in tech /
     * web contexts. We're optimising for SEO differentiation, not full
     * linguistic conversion — a few dozen recurring tokens are enough to
     * break duplicate-content collapsing.
     */
    private static function dict_pt_pt(): array {
        return [
            // Tech / everyday
            'celular'         => 'telemóvel',
            'celulares'       => 'telemóveis',
            'arquivo'         => 'ficheiro',
            'arquivos'        => 'ficheiros',
            'tela'            => 'ecrã',
            'telas'           => 'ecrãs',
            'mouse'           => 'rato',
            'fone de ouvido'  => 'auscultadores',
            'fones de ouvido' => 'auscultadores',
            // Transport
            'ônibus'          => 'autocarro',
            'trem'            => 'comboio',
            'trens'           => 'comboios',
            'caminhão'        => 'camião',
            'caminhões'       => 'camiões',
            'aeromoça'        => 'hospedeira',
            // Food / household
            'geladeira'       => 'frigorífico',
            'geladeiras'      => 'frigoríficos',
            'café da manhã'   => 'pequeno-almoço',
            'banheiro'        => 'casa de banho',
            'banheiros'       => 'casas de banho',
            'açougue'         => 'talho',
            'sanduíche'       => 'sandes',
            'sanduíches'      => 'sandes',
            'sorvete'         => 'gelado',
            'sorvetes'        => 'gelados',
            'suco'            => 'sumo',
            'sucos'           => 'sumos',
            'abacaxi'         => 'ananás',
            'presunto'        => 'fiambre',
            // Clothing
            'meias'           => 'peúgas',
            'terno'           => 'fato',
            'ternos'          => 'fatos',
            // Sport
            'time'            => 'equipa',
            'times'           => 'equipas',
            'esporte'         => 'desporto',
            'esportes'        => 'desportos',
            'esportivo'       => 'desportivo',
            'esportiva'       => 'desportiva',
        ];
    }

    /**
     * en_US (LT default) → en_CA.
     *
     * Canada is not plain British English: it follows British spelling for
     * -our (colour), -re (centre), doubled l (travelled) and -ce nouns
     * (defence, licence), but keeps the American -ize/-yze endings —
     * "organize", "realize", "analyze". Applying the full British list would
     * produce "organise", which is wrong in Canadian copy.
     *
     * Derived from the British list rather than duplicated, so that any word
     * added there is inherited here too, minus the -ise conversions.
     */
    private static function dict_en_ca(): array {
        $dict = self::dict_en_gb();
        foreach ( $dict as $from => $to ) {
            if ( preg_match( '/(iz|yz)(e|es|ed|ing|ation|ations)$/', $from )
                && preg_match( '/(is|ys)(e|es|ed|ing|ation|ations)$/', $to ) ) {
                unset( $dict[ $from ] );
            }
        }
        return $dict;
    }

    /**
     * en_US (LT default) → en_GB.
     *
     * Spelling-only swaps that are safe across contexts (tech, e-commerce,
     * editorial). Lexical differences like "truck/lorry" or "cookie/biscuit"
     * are deliberately omitted — they collide with web/tech vocabulary
     * (HTTP cookies, etc.) and would do more harm than good.
     */
    private static function dict_en_gb(): array {
        return [
            // -or → -our
            'color'         => 'colour',
            'colors'        => 'colours',
            'colored'       => 'coloured',
            'coloring'      => 'colouring',
            'favorite'      => 'favourite',
            'favorites'     => 'favourites',
            'favorited'     => 'favourited',
            'flavor'        => 'flavour',
            'flavors'       => 'flavours',
            'flavored'      => 'flavoured',
            'honor'         => 'honour',
            'honors'        => 'honours',
            'honored'       => 'honoured',
            'humor'         => 'humour',
            'humors'        => 'humours',
            'labor'         => 'labour',
            'labors'        => 'labours',
            'neighbor'      => 'neighbour',
            'neighbors'     => 'neighbours',
            'neighborhood'  => 'neighbourhood',
            'behavior'      => 'behaviour',
            'behaviors'     => 'behaviours',
            // -ize → -ise
            'organize'      => 'organise',
            'organized'     => 'organised',
            'organizing'    => 'organising',
            'organization'  => 'organisation',
            'organizations' => 'organisations',
            'realize'       => 'realise',
            'realized'      => 'realised',
            'realizing'     => 'realising',
            'recognize'     => 'recognise',
            'recognized'    => 'recognised',
            'recognizing'   => 'recognising',
            'analyze'       => 'analyse',
            'analyzed'      => 'analysed',
            'analyzing'     => 'analysing',
            'apologize'     => 'apologise',
            'apologized'    => 'apologised',
            'specialize'    => 'specialise',
            'specialized'   => 'specialised',
            'customize'     => 'customise',
            'customized'    => 'customised',
            'optimize'      => 'optimise',
            'optimized'     => 'optimised',
            'optimizing'    => 'optimising',
            'prioritize'    => 'prioritise',
            'minimize'      => 'minimise',
            'maximize'      => 'maximise',
            // -er → -re
            'center'        => 'centre',
            'centers'       => 'centres',
            'centered'      => 'centred',
            'theater'       => 'theatre',
            'theaters'      => 'theatres',
            'meter'         => 'metre',
            'meters'        => 'metres',
            'liter'         => 'litre',
            'liters'        => 'litres',
            'fiber'         => 'fibre',
            'fibers'        => 'fibres',
            // doubled-l in -ed/-ing
            'traveled'      => 'travelled',
            'traveling'     => 'travelling',
            'traveler'      => 'traveller',
            'travelers'     => 'travellers',
            'canceled'      => 'cancelled',
            'canceling'     => 'cancelling',
            'modeled'       => 'modelled',
            'modeling'      => 'modelling',
            'labeled'       => 'labelled',
            'labeling'      => 'labelling',
            // misc spelling
            'defense'       => 'defence',
            'offense'       => 'offence',
            'license'       => 'licence', // noun — safe in most ecommerce/legal copy
            'licenses'      => 'licences',
            'practiced'     => 'practised',
            'practicing'    => 'practising',
            'catalog'       => 'catalogue',
            'catalogs'      => 'catalogues',
            'dialog'        => 'dialogue',
            'dialogs'       => 'dialogues',
            'gray'          => 'grey',
            'grays'         => 'greys',
            'jewelry'       => 'jewellery',
        ];
    }

    /**
     * Argentinian Spanish.
     */
    private static function dict_es_ar(): array {
        return [
            'ordenador'  => 'computadora',
            'ordenadores'=> 'computadoras',
            'móvil'      => 'celular',
            'móviles'    => 'celulares',
            'coche'      => 'auto',
            'coches'     => 'autos',
            'autobús'    => 'colectivo',
            'autobuses'  => 'colectivos',
            'piso'       => 'departamento',
            'pisos'      => 'departamentos',
            'patata'     => 'papa',
            'patatas'    => 'papas',
        ];
    }

    /**
     * Mexican Spanish.
     */
    private static function dict_es_mx(): array {
        return [
            'ordenador'  => 'computadora',
            'ordenadores'=> 'computadoras',
            'móvil'      => 'celular',
            'móviles'    => 'celulares',
            'coche'      => 'carro',
            'coches'     => 'carros',
            'piso'       => 'departamento',
            'pisos'      => 'departamentos',
            'patata'     => 'papa',
            'patatas'    => 'papas',
            'judías'     => 'frijoles',
        ];
    }
}
