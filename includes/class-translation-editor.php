<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Visual Translation Editor — sidebar + iframe layout.
 * Intercepts template when ?transleti-edit=true and loads the editor.
 * In preview mode (?transleti-edit=preview), adds data attributes to translatable strings.
 */
class Transleti_Translation_Editor {

    private array $settings;

    public function __construct( array $settings ) {
        $this->settings = $settings;
    }

    /**
     * Register hooks.
     */
    public function register_hooks(): void {
        // Override template for editor mode
        add_filter( 'template_include', [ $this, 'maybe_load_editor' ], 99999 );

        // Admin bar link to open editor
        add_action( 'admin_bar_menu', [ $this, 'add_admin_bar_button' ], 100 );

        // Enqueue the iframe preview script when ?transleti-edit=preview is present.
        // Doing this through wp_enqueue_scripts (instead of injecting inline
        // from the output-buffer callback) keeps script handling compliant
        // with WordPress.org review guidelines.
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_preview_script' ] );
    }

    /**
     * Enqueue the DOM-change observer script used by the preview iframe.
     */
    public function enqueue_preview_script(): void {
        if ( ! self::is_preview_mode() ) {
            return;
        }
        wp_enqueue_script(
            'transleti-translate-dom-changes',
            TRANSLETI_PLUGIN_URL . 'assets/js/translate-dom-changes.js',
            [],
            TRANSLETI_VERSION,
            true
        );
    }

    /**
     * Load editor template if ?transleti-edit=true.
     */
    public function maybe_load_editor( string $template ): string {
        // Read-only mode flag from URL; capability check (current_user_can_translate)
        // below gates access. No nonce is required because this endpoint is
        // idempotent (template loader, no state change).
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $mode = isset( $_GET['transleti-edit'] ) ? sanitize_text_field( wp_unslash( $_GET['transleti-edit'] ) ) : '';
        if ( $mode !== 'true' ) {
            return $template;
        }

        if ( ! Transleti_User_Roles::current_user_can_translate() ) {
            return $template;
        }

        // Enqueue editor assets
        $this->enqueue_editor_assets();

        return TRANSLETI_PLUGIN_DIR . 'partials/translation-editor.php';
    }

    /**
     * Enqueue editor CSS and JS.
     */
    private function enqueue_editor_assets(): void {
        wp_enqueue_style(
            'transleti-translation-editor',
            TRANSLETI_PLUGIN_URL . 'assets/css/translation-editor.css',
            [],
            TRANSLETI_VERSION
        );

        wp_enqueue_script(
            'transleti-translation-editor',
            TRANSLETI_PLUGIN_URL . 'assets/js/translation-editor.js',
            [],
            TRANSLETI_VERSION,
            true
        );

        $languages_obj = Transleti_Core::get_instance()->get_component( 'languages' );
        $secondary_langs = array_filter(
            $this->settings['translation_languages'],
            fn( $lang ) => $lang !== $this->settings['default_language']
        );

        $lang_data = [];
        foreach ( $this->settings['translation_languages'] as $lang ) {
            $names = $languages_obj->get_language_names( $lang );
            $lang_data[ $lang ] = [
                'english_name' => $names['english_name'] ?? $lang,
                'native_name'  => $names['native_name'] ?? $lang,
                'iso'          => $languages_obj->get_iso_code( $lang ),
                                'flag_emoji'   => $languages_obj->get_flag_emoji( $lang ),
            ];
        }

        // Default target = language detected from the URL the user came from
        // (set by strip_lang_prefix_from_request). Fallback to first secondary
        // so the editor still opens if the admin opens it from the root URL.
        global $transleti_current_language;
        $default_lang_code = $this->settings['default_language'];
        $first_secondary   = array_values( $secondary_langs )[0] ?? '';
        $initial_language  = ( ! empty( $transleti_current_language ) && $transleti_current_language !== $default_lang_code )
            ? $transleti_current_language
            : $first_secondary;

        // Build preview URL from the REAL request path the user landed on, so
        // the iframe opens the same page they clicked from (admin notice, admin
        // bar) instead of always defaulting to the home of the first secondary
        // language. Use get_original_path() — it preserves the language prefix
        // that strip_lang_prefix_from_request() removed from REQUEST_URI.
        // CRITICAL: do NOT pass the prefixed path through home_url() — the
        // home_url filter adds the current language prefix again, producing
        // /ar/ar/. Build scheme+host from home_url('/') and append path raw.
        $url_converter = Transleti_Core::get_instance()->get_component( 'url_converter' );
        $original_path = $url_converter ? $url_converter->get_original_path() : '';
        if ( $original_path === '' ) {
            $slug          = $this->settings['url_slugs'][ $initial_language ] ?? '';
            $original_path = '/' . trim( $slug, '/' ) . '/';
        }
        $home          = home_url( '/' );
        $scheme        = wp_parse_url( $home, PHP_URL_SCHEME );
        $host          = wp_parse_url( $home, PHP_URL_HOST );
        $preview_url   = add_query_arg( 'transleti-edit', 'preview', $scheme . '://' . $host . $original_path );

        // Optional: deep-link to a specific string (set by the stuck-strings admin
        // notice). Read-only navigation hint forwarded to the editor JS; no DB
        // write happens here, so a nonce isn't appropriate (the link is shared
        // across admin sessions and may outlive a single nonce TTL).
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $target_string = isset( $_GET['transleti-string'] )
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            ? sanitize_text_field( wp_unslash( $_GET['transleti-string'] ) )
            : '';

        wp_localize_script( 'transleti-translation-editor', 'transletiEditor', [
            'ajaxUrl'           => admin_url( 'admin-ajax.php' ),
            'nonce'             => wp_create_nonce( 'transleti_editor' ),
            'defaultLanguage'   => $default_lang_code,
            'initialLanguage'   => $initial_language,
            'targetString'      => $target_string,
            'secondaryLanguages' => array_values( $secondary_langs ),
            'languages'         => $lang_data,
            'urlSlugs'          => $this->settings['url_slugs'] ?? [],
            'previewUrl'        => $preview_url,
            'homeUrl'           => home_url( '/' ),
            'strings'           => [
                'save'             => __( 'Save', 'transleti-translator' ),
                'saving'           => __( 'Saving...', 'transleti-translator' ),
                'saved'            => __( 'Saved!', 'transleti-translator' ),
                'discard'          => __( 'Discard', 'transleti-translator' ),
                'original'         => __( 'Original', 'transleti-translator' ),
                'translation'      => __( 'Translation', 'transleti-translator' ),
                'selectString'     => __( 'Click on any text in the preview to translate it.', 'transleti-translator' ),
                'noStrings'        => __( 'No translatable strings found on this page.', 'transleti-translator' ),
                'machineTranslate' => __( 'Auto-translate', 'transleti-translator' ),
                'close'            => __( 'Close Editor', 'transleti-translator' ),
                'nextString'       => __( 'Next', 'transleti-translator' ),
                'prevString'       => __( 'Previous', 'transleti-translator' ),
                'stringList'       => __( 'String List', 'transleti-translator' ),
                'browseAsDropdown' => __( 'Browse as:', 'transleti-translator' ),
            ],
        ] );
    }

    /**
     * Add "Translate Page" button to admin bar.
     *
     * Visible on both frontend and wp-admin so the editor is one click away
     * regardless of where the admin is working. On a translated frontend
     * page the link points to the current page; everywhere else it falls
     * back to the first secondary language home (the editor needs a
     * translated URL to surface DOM strings).
     */
    public function add_admin_bar_button( \WP_Admin_Bar $admin_bar ): void {
        if ( ! Transleti_User_Roles::current_user_can_translate() ) {
            return;
        }

        $admin_bar->add_node( [
            'id'    => 'transleti-translate-page',
            'title' => __( 'Translate Page', 'transleti-translator' ),
            'href'  => $this->build_editor_url(),
            'meta'  => [ 'class' => 'transleti-admin-bar-translate' ],
        ] );
    }

    /**
     * Build the URL that opens the visual editor.
     *
     * The editor only activates string collection on a non-default-language
     * URL (the DOM marker hooks gate on $is_translated). So:
     *   - On a translated frontend page → current URL + ?transleti-edit=true
     *   - On wp-admin or default-language frontend → first secondary lang home
     */
    public function build_editor_url(): string {
        $default_lang = $this->settings['default_language'] ?? '';
        $secondaries  = array_values( array_filter(
            $this->settings['translation_languages'] ?? [],
            fn( $l ) => $l !== $default_lang
        ) );
        $first_secondary      = $secondaries[0] ?? '';
        $first_secondary_slug = $this->settings['url_slugs'][ $first_secondary ] ?? '';

        $home   = home_url( '/' );
        $scheme = wp_parse_url( $home, PHP_URL_SCHEME );
        $host   = wp_parse_url( $home, PHP_URL_HOST );

        $base = '';
        if ( ! is_admin() ) {
            global $transleti_current_language;
            if ( ! empty( $transleti_current_language ) && $transleti_current_language !== $default_lang ) {
                $url_converter = Transleti_Core::get_instance()->get_component( 'url_converter' );
                $path          = $url_converter ? $url_converter->get_original_path() : '';
                if ( $path !== '' ) {
                    $base = $scheme . '://' . $host . $path;
                }
            }
        }

        if ( $base === '' && $first_secondary_slug !== '' ) {
            $base = $scheme . '://' . $host . '/' . trim( $first_secondary_slug, '/' ) . '/';
        }

        if ( $base === '' ) {
            $base = $home;
        }

        return add_query_arg( 'transleti-edit', 'true', $base );
    }

    /**
     * Check if current request is editor preview mode.
     */
    public static function is_preview_mode(): bool {
        // Read-only mode flag for the editor preview iframe. Capability is
        // enforced upstream in maybe_load_editor() / enqueue_preview_script().
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        if ( ! isset( $_GET['transleti-edit'] ) ) {
            return false;
        }
        return sanitize_text_field( wp_unslash( $_GET['transleti-edit'] ) ) === 'preview';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
    }

    /**
     * Get the next translate-id counter value.
     */
    private static int $id_counter = 0;

    public static function next_translate_id(): int {
        return ++self::$id_counter;
    }
}
