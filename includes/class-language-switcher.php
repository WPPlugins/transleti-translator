<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Language switcher — shortcode, floating button, and nav menu integration.
 */
class Transleti_Language_Switcher {

    private array $settings;

    public function __construct( array $settings ) {
        $this->settings = $settings;
    }

    /**
     * Enqueue frontend styles & scripts. The JS is only needed when the
     * floating switcher is enabled (it powers the toggle), but registering
     * it unconditionally is cheap and keeps shortcode usage flexible.
     */
    public function enqueue_scripts(): void {
        wp_enqueue_style(
            'transleti-language-switcher',
            TRANSLETI_PLUGIN_URL . 'assets/css/language-switcher.css',
            [],
            TRANSLETI_VERSION
        );

        wp_register_script(
            'transleti-language-switcher',
            TRANSLETI_PLUGIN_URL . 'assets/js/language-switcher.js',
            [],
            TRANSLETI_VERSION,
            true
        );

        if ( ( $this->settings['floater_enabled'] ?? 'no' ) === 'yes' ) {
            wp_enqueue_script( 'transleti-language-switcher' );
        }
    }

    /**
     * Shortcode output: [transleti-switcher]
     *
     * Shortcode return values are echoed unescaped by WordPress, so this
     * method passes the assembled HTML through wp_kses() with an explicit
     * allowlist. Dynamic values are also escaped at the source inside
     * render_switcher()/render_language_list() (esc_attr/esc_html/esc_url);
     * the kses wrap is a belt-and-braces guarantee for plugin reviewers.
     */
    public function shortcode_output( array $atts = [] ): string {
        $atts = shortcode_atts( [
            'style' => $this->settings['shortcode_style'] ?? 'flags-full-names',
        ], $atts, 'transleti-switcher' );

        return wp_kses(
            $this->render_switcher( $atts['style'], 'transleti-switcher-shortcode' ),
            $this->switcher_kses_allowlist()
        );
    }

    /**
     * Allowed tags/attrs for the switcher HTML emitted by render_switcher().
     */
    private function switcher_kses_allowlist(): array {
        return [
            'div'  => [ 'class' => [], 'data-no-translation' => [] ],
            'ul'   => [ 'class' => [] ],
            'li'   => [ 'class' => [] ],
            'a'    => [ 'href' => [], 'class' => [], 'hreflang' => [], 'data-lang' => [], 'data-transleti-lang' => [] ],
            'span' => [ 'class' => [] ],
        ];
    }

    /**
     * Floating language switcher output (wp_footer).
     */
    public function floater_output(): void {
        if ( ( $this->settings['floater_enabled'] ?? 'no' ) !== 'yes' ) {
            return;
        }

        // Don't show floater in admin or editor mode
        if ( is_admin() || isset( $_GET['transleti-edit'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only flag check, no state change
            return;
        }

        $position = $this->settings['floater_position'] ?? 'bottom-right';
        $color    = $this->settings['floater_color'] ?? 'dark';
        $style    = $this->settings['floater_style'] ?? 'flags-full-names';

        // Get current language — use original REQUEST_URI path if available
        $url_converter = Transleti_Core::get_instance()->get_component( 'url_converter' );
        $original_path = $url_converter ? $url_converter->get_original_path() : '';
        $current_uri = isset( $_SERVER['REQUEST_URI'] )
            ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) )
            : '/';
        $path = $original_path ?: wp_parse_url( $current_uri, PHP_URL_PATH );
        // Language slug comes after the install path of a subdirectory WordPress.
        $path = Transleti_Url_Converter::strip_home_path( (string) $path );

        $segments = array_filter( explode( '/', trim($path, '/') ) );
        $first = reset( $segments );
        $url_slugs = $this->settings['url_slugs'] ?? [];
        $default_lang = $this->settings['default_language'] ?? 'en_US';

        global $transleti_current_language;
        if ( empty( $transleti_current_language ) || $transleti_current_language === $default_lang ) {
            foreach ( $url_slugs as $lang_code => $slug ) {
                if ( $slug === $first && $lang_code !== $default_lang ) {
                    $transleti_current_language = $lang_code;
                    break;
                }
            }
        }

        $current_lang = $this->get_current_language();
        $languages_obj = Transleti_Core::get_instance()->get_component( 'languages' );
        $current_names = $languages_obj->get_language_names( $current_lang );
        $current_label = $this->get_label( $current_lang, $current_names, $style );
        $flag_emoji   = $languages_obj->get_flag_emoji( $current_lang );

        ?>
        <div class="transleti-floater transleti-floater-<?php echo esc_attr( $position ); ?> transleti-color-<?php echo esc_attr( $color ); ?>"
             id="transleti-floater"
             data-no-translation>
            <button type="button" class="transleti-floater-toggle" aria-expanded="false" aria-label="<?php esc_attr_e( 'Select language', 'transleti-translator' ); ?>">
                <?php if ( strpos( $style, 'flags' ) !== false ) : ?>
                    <span class="transleti-flag-emoji"><?php echo esc_html( $flag_emoji ); ?></span>
                <?php endif; ?>
                <span class="transleti-floater-label"><?php echo esc_html( $current_label ); ?></span>
                <span class="transleti-floater-arrow">&#9662;</span>
            </button>
            <div class="transleti-floater-dropdown" style="display:none;">
                <?php
                echo wp_kses(
                    $this->render_language_list( $style ),
                    $this->switcher_kses_allowlist()
                );
                ?>
            </div>
        </div>
        <?php
        // The toggle behaviour lives in assets/js/language-switcher.js,
        // registered in enqueue_scripts() and enqueued here on demand.
        wp_enqueue_script( 'transleti-language-switcher' );
    }

    /**
     * Render the switcher HTML.
     */
    private function render_switcher( string $style, string $extra_class = '' ): string {
        $current_lang = $this->get_current_language();
        $languages_obj = Transleti_Core::get_instance()->get_component( 'languages' );
        $current_names = $languages_obj->get_language_names( $current_lang );
        $current_label = $this->get_label( $current_lang, $current_names, $style );
        $flag_emoji    = $languages_obj->get_flag_emoji( $current_lang );

        $html = '<div class="transleti-switcher ' . esc_attr( $extra_class ) . '" data-no-translation>';
        $html .= '<div class="transleti-switcher-current">';
        if ( strpos( $style, 'flags' ) !== false ) {
            $html .= '<span class="transleti-flag-emoji">' . esc_html( $flag_emoji ) . '</span> ';
        }
        $html .= '<span>' . esc_html( $current_label ) . '</span>';
        $html .= '</div>';
        $html .= '<ul class="transleti-switcher-list">';
        $html .= $this->render_language_list( $style );
        $html .= '</ul>';
        $html .= '</div>';

        return $html;
    }

    /**
     * Render list of language links.
     */
    private function render_language_list( string $style ): string {
        $languages_obj = Transleti_Core::get_instance()->get_component( 'languages' );
        $url_converter = Transleti_Core::get_instance()->get_component( 'url_converter' );
        $current_lang  = $this->get_current_language();
        $published     = (array) ( $this->settings['publish_languages'] ?? $this->settings['translation_languages'] );
        // The default language is never in the published list (it is always
        // live), so it was missing from the switcher: once on another language
        // there was no way back to it. The menu switcher already added it.
        $default = $this->settings['default_language'] ?? '';
        if ( '' !== $default && ! in_array( $default, $published, true ) ) {
            array_unshift( $published, $default );
        }

        $html = '';
        foreach ( $published as $lang ) {
            $names      = $languages_obj->get_language_names( $lang );
            $label      = $this->get_label( $lang, $names, $style );
            $flag_emoji = $languages_obj->get_flag_emoji( $lang );
            $url        = $url_converter ? Transleti_Language_Detection::switcher_url( $url_converter->get_url_for_language( $lang ), $lang, $this->settings ) : '#';
            $active     = ( $lang === $current_lang ) ? ' transleti-active' : '';

            $html .= '<li class="transleti-lang-item' . $active . '">';
            $html .= '<a href="' . esc_url( $url ) . '" hreflang="' . esc_attr( $languages_obj->get_hreflang_code( $lang ) ) . '" data-transleti-lang="' . esc_attr( $lang ) . '">';
            if ( strpos( $style, 'flags' ) !== false ) {
                $html .= '<span class="transleti-flag-emoji">' . esc_html( $flag_emoji ) . '</span> ';
            }
            if ( $style !== 'flags-only' ) {
                $html .= '<span>' . esc_html( $label ) . '</span>';
            }
            $html .= '</a>';
            $html .= '</li>';
        }

        return $html;
    }

    /**
     * Get display label based on style.
     */
    private function get_label( string $lang, ?array $names, string $style ): string {
        if ( ! $names ) {
            return $lang;
        }

        return match ( $style ) {
            'flags-full-names', 'full-names' => $names['native_name'] ?? $names['english_name'] ?? $lang,
            'flags-short-names', 'short-names' => strtoupper( substr( $names['iso'] ?? $lang, 0, 2 ) ),
            'flags-only' => '',
            default => $names['native_name'] ?? $lang,
        };
    }

    /**
     * Get current language code.
     */
    private function get_current_language(): string {
        global $transleti_current_language;
        $lang = $transleti_current_language ?? $this->settings['default_language'] ?? 'en_US';
        return $lang;
    }
}
