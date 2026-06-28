<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Settings page and option management.
 */
class Transleti_Settings {

    private array $settings;
    private string $option_name = 'transleti_settings';
    private string $page_slug = 'transleti-translator';

    public function __construct( array $settings ) {
        $this->settings = $settings;
    }

    /**
     * Register admin menu page.
     */
    public function register_menu_page(): void {
        add_menu_page(
            __( 'Transleti Translator', 'transleti-translator' ),
            __( 'Transleti', 'transleti-translator' ),
            'manage_options',
            $this->page_slug,
            [ $this, 'render_settings_page' ],
            TRANSLETI_PLUGIN_URL . 'assets/images/transleti-icon.png',
            58
        );
    }

    /**
     * Render the Images tab — a per-language replacement table for images
     * discovered while rendering translated pages.
     */
    private function render_images_tab(): void {
        // Make sure the WP media uploader is available for the picker.
        wp_enqueue_media();

        $core      = Transleti_Core::get_instance();
        $languages = $core->get_component( 'languages' );
        $images    = Transleti_Image_Translation::get_instance()->get_all_grouped();

        $default_lang = (string) ( $this->settings['default_language'] ?? '' );
        $target_langs = array_values( array_filter(
            (array) ( $this->settings['translation_languages'] ?? [] ),
            static fn( $l ) => $l !== $default_lang
        ) );

        // Read-only success/error flag echoed after a redirect from save handler;
        // value is only used for the i18n message lookup below.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $msg = isset( $_GET['transleti_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['transleti_msg'] ) ) : '';
        ?>
        <h3 class="transleti-section-title"><?php esc_html_e( 'Image Translation', 'transleti-translator' ); ?></h3>
        <p>
            <?php esc_html_e( 'Replace images on translated pages with localized versions. Useful for logos with embedded text, screenshots, infographics, or any image whose content is language-specific.', 'transleti-translator' ); ?>
        </p>
        <p style="color:#666;font-size:12px;">
            <?php esc_html_e( 'New images are auto-discovered as visitors browse translated pages. Pick a replacement from the media library or paste a URL — leave empty to keep the original image for that language.', 'transleti-translator' ); ?>
        </p>

        <?php if ( $msg === 'saved' ) : ?>
            <div class="notice notice-success is-dismissible" style="margin:10px 0;">
                <p><?php esc_html_e( 'Image translations saved.', 'transleti-translator' ); ?></p>
            </div>
        <?php elseif ( $msg === 'deleted' ) : ?>
            <div class="notice notice-success is-dismissible" style="margin:10px 0;">
                <p><?php esc_html_e( 'Image entry removed.', 'transleti-translator' ); ?></p>
            </div>
        <?php endif; ?>

        <?php if ( empty( $target_langs ) ) : ?>
            <p><em><?php esc_html_e( 'Add at least one translation language under the Languages tab to enable image translation.', 'transleti-translator' ); ?></em></p>
            <?php return; ?>
        <?php endif; ?>

        <?php if ( empty( $images ) ) : ?>
            <p><em><?php esc_html_e( 'No images discovered yet. Browse a translated page on the front-end and the images on it will appear here.', 'transleti-translator' ); ?></em></p>
            <?php return; ?>
        <?php endif; ?>

        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="transleti-images-form">
            <input type="hidden" name="action" value="transleti_save_image_translations" />
            <?php wp_nonce_field( 'transleti_save_image_translations' ); ?>

            <?php $names_map = $languages ? (array) $languages->get_language_names( $target_langs, 'native_name' ) : []; ?>
            <div class="transleti-images-list">
                <?php foreach ( $images as $url => $row ) : ?>
                    <div class="transleti-image-card">
                        <div class="transleti-image-card-header">
                            <img src="<?php echo esc_url( $url ); ?>" alt="" class="transleti-image-preview" loading="lazy" decoding="async" onerror="this.classList.add('transleti-image-broken');this.alt='<?php echo esc_js( __( 'Image not available', 'transleti-translator' ) ); ?>';" />
                            <code class="transleti-image-url"><?php echo esc_html( $url ); ?></code>
                            <button type="submit" form="transleti-image-delete-<?php echo esc_attr( md5( $url ) ); ?>" class="button button-link-delete transleti-image-delete-btn" title="<?php esc_attr_e( 'Remove this image entry', 'transleti-translator' ); ?>">
                                <span class="dashicons dashicons-trash"></span>
                            </button>
                        </div>
                        <div class="transleti-image-langs">
                            <?php foreach ( $target_langs as $lang ) :
                                $current = $row['translations'][ $lang ]['translated_url'] ?? '';
                                $native  = $names_map[ $lang ] ?? $lang;
                                $name    = 'transleti_img[' . esc_attr( $url ) . '][' . esc_attr( $lang ) . ']';
                                ?>
                                <div class="transleti-image-lang">
                                    <label><?php echo esc_html( $native ); ?></label>
                                    <div class="transleti-image-input-row">
                                        <input type="text" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $current ); ?>" class="transleti-image-url-input" placeholder="<?php esc_attr_e( 'URL or pick from library', 'transleti-translator' ); ?>" />
                                        <button type="button" class="button transleti-image-pick-btn" title="<?php esc_attr_e( 'Choose from media library', 'transleti-translator' ); ?>">
                                            <span class="dashicons dashicons-format-image"></span>
                                        </button>
                                    </div>
                                    <?php if ( $current !== '' ) : ?>
                                        <img src="<?php echo esc_url( $current ); ?>" alt="" class="transleti-image-current" loading="lazy" decoding="async" onerror="this.style.display='none';" />
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <p class="submit" style="margin-top:16px;">
                <button type="submit" class="button button-primary">
                    <?php esc_html_e( 'Save image translations', 'transleti-translator' ); ?>
                </button>
            </p>
        </form>

        <?php /* Per-row delete forms (kept outside the main form to avoid nested forms). */ ?>
        <?php foreach ( $images as $url => $_row ) : ?>
            <form method="post" id="transleti-image-delete-<?php echo esc_attr( md5( $url ) ); ?>" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:none;">
                <input type="hidden" name="action" value="transleti_delete_image_translation" />
                <input type="hidden" name="original_url" value="<?php echo esc_attr( $url ); ?>" />
                <?php wp_nonce_field( 'transleti_delete_image_translation' ); ?>
            </form>
        <?php endforeach; ?>

        <?php
        // The WP media picker that wires the "Choose from media library" buttons
        // is enqueued from enqueue_admin_scripts() (assets/js/admin-images.js).
    }

    /**
     * Render the Support tab: textarea for note, optional post URL/ID, and a
     * "Send Diagnostic Report" button that POSTs the snapshot to the gateway.
     */
    private function render_support_tab(): void {
        ?>
        <h3 class="transleti-section-title"><?php esc_html_e( 'Support', 'transleti-translator' ); ?></h3>
        <p>
            <?php esc_html_e( 'Send a diagnostic report to Transleti support. This helps us identify and fix translation issues on your site (theme/plugin conflicts, Elementor/Gutenberg parsing, missing translations, etc.).', 'transleti-translator' ); ?>
        </p>
        <p style="color:#666;font-size:12px;">
            <?php esc_html_e( 'The report includes: WP/PHP version, theme, active plugins, your Transleti settings (no secrets), translation counts, LibreTranslate connectivity test and the last lines of debug.log filtered to Transleti/LibreTranslate. No post content or visitor data is sent unless you provide a post URL/ID below.', 'transleti-translator' ); ?>
        </p>

        <table class="form-table">
            <tr>
                <th scope="row"><label for="transleti-diagnostic-note"><?php esc_html_e( 'Describe the issue', 'transleti-translator' ); ?></label></th>
                <td>
                    <textarea id="transleti-diagnostic-note" rows="4" class="large-text" placeholder="<?php esc_attr_e( 'What are you experiencing? Which page or language is affected?', 'transleti-translator' ); ?>"></textarea>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="transleti-diagnostic-post"><?php esc_html_e( 'Inspect a specific post (optional)', 'transleti-translator' ); ?></label></th>
                <td>
                    <input type="text" id="transleti-diagnostic-post" class="regular-text" style="width:100%;max-width:500px;" placeholder="<?php esc_attr_e( 'Post URL or ID, e.g. https://example.com/my-page or 1234', 'transleti-translator' ); ?>" />
                    <p class="description"><?php esc_html_e( 'If a particular page is broken, paste its URL here. Transleti will include its content/structure (Elementor widgets or Gutenberg blocks) in the report.', 'transleti-translator' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row">&nbsp;</th>
                <td>
                    <button type="button" id="transleti-send-diagnostic-btn" class="button button-primary" style="display:inline-flex;align-items:center;gap:6px;">
                        <span class="dashicons dashicons-sos" style="line-height:1;font-size:18px;width:18px;height:18px;"></span>
                        <?php esc_html_e( 'Send Diagnostic Report', 'transleti-translator' ); ?>
                    </button>
                    <span id="transleti-diagnostic-result" style="margin-left:10px;font-weight:500;"></span>
                </td>
            </tr>
        </table>

        <?php
        // The diagnostic-report sender is enqueued from enqueue_admin_scripts()
        // (assets/js/admin-diagnostic.js) when the Support tab is active.
    }

    /**
     * Enqueue the admin-wide stylesheet that scales the menu icon down
     * (image is 250x273; menu icons should be 20x20). Registered without
     * a src so wp_add_inline_style() carries the rules — keeps the CSS
     * out of inline <style> blocks for WP.org review compliance.
     */
    public function enqueue_menu_icon_css(): void {
        wp_register_style( 'transleti-admin-menu-icon', false, [], TRANSLETI_VERSION );
        wp_enqueue_style( 'transleti-admin-menu-icon' );

        $slug = sanitize_html_class( $this->page_slug );
        $css  = sprintf(
            '#toplevel_page_%1$s .wp-menu-image img{width:20px;height:20px;padding:7px 0 0 0;opacity:.85}'
            . '#toplevel_page_%1$s:hover .wp-menu-image img,'
            . '#toplevel_page_%1$s.current .wp-menu-image img,'
            . '#toplevel_page_%1$s.wp-has-current-submenu .wp-menu-image img{opacity:1}',
            $slug
        );
        wp_add_inline_style( 'transleti-admin-menu-icon', $css );
    }

    /**
     * Register settings.
     */
    public function register_setting(): void {
        register_setting( $this->page_slug, $this->option_name, [
            'sanitize_callback' => [ $this, 'sanitize_settings' ],
        ] );
    }

    /**
     * Enqueue admin scripts/styles.
     */
    public function enqueue_admin_scripts( string $hook ): void {
        if ( $hook !== 'toplevel_page_' . $this->page_slug ) {
            return;
        }

        wp_enqueue_style(
            'transleti-admin-settings',
            TRANSLETI_PLUGIN_URL . 'assets/css/admin-settings.css',
            [],
            TRANSLETI_VERSION
        );

        wp_enqueue_script(
            'transleti-admin-settings',
            TRANSLETI_PLUGIN_URL . 'assets/js/admin-settings.js',
            [ 'jquery', 'jquery-ui-sortable' ],
            TRANSLETI_VERSION,
            true
        );

        // Translations tab: load its inline-editing assets + localized config.
        $current_tab = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab selector, no state change
        if ( $current_tab === 'translations' ) {
            $string_manager = Transleti_Core::get_instance()->get_component( 'string_manager' );
            if ( $string_manager ) {
                $string_manager->enqueue_tab_assets();
            }
        }

        // Images tab: media-library picker for translated image URLs.
        if ( $current_tab === 'images' ) {
            wp_enqueue_media();
            wp_enqueue_script(
                'transleti-admin-images',
                TRANSLETI_PLUGIN_URL . 'assets/js/admin-images.js',
                [],
                TRANSLETI_VERSION,
                true
            );
            wp_localize_script( 'transleti-admin-images', 'transletiImagesL10n', [
                'pickTitle'  => __( 'Choose translated image', 'transleti-translator' ),
                'pickButton' => __( 'Use this image', 'transleti-translator' ),
            ] );
        }

        // Support tab: diagnostic-report sender.
        if ( $current_tab === 'support' ) {
            wp_enqueue_script(
                'transleti-admin-diagnostic',
                TRANSLETI_PLUGIN_URL . 'assets/js/admin-diagnostic.js',
                [],
                TRANSLETI_VERSION,
                true
            );
            wp_localize_script( 'transleti-admin-diagnostic', 'transletiDiagnosticL10n', [
                'collecting'   => __( 'Collecting and sending…', 'transleti-translator' ),
                'sent'         => __( 'Sent.', 'transleti-translator' ),
                'failed'       => __( 'Failed.', 'transleti-translator' ),
                'networkError' => __( 'Network error.', 'transleti-translator' ),
            ] );
        }

        $languages_obj = Transleti_Core::get_instance()->get_component( 'languages' );
        wp_localize_script( 'transleti-admin-settings', 'transletiSettings', [
            'allLanguages'       => $languages_obj->get_all_languages(),
            'settings'           => $this->settings,
            'nonce'              => wp_create_nonce( 'transleti_settings' ),
            'ajaxUrl'            => admin_url( 'admin-ajax.php' ),
            'testTranslateNonce' => wp_create_nonce( 'transleti_test_translate' ),
            'cronStatusNonce'    => wp_create_nonce( 'transleti_cron_status' ),
            'diagnosticNonce'    => wp_create_nonce( 'transleti_send_diagnostic' ),
        ] );
    }

    /**
     * Sanitize settings on save.
     * Tab-aware: only updates fields belonging to the submitted tab,
     * preserving all other tabs' settings.
     */
    public function sanitize_settings( array $input ): array {
        // Start with existing saved settings to preserve other tabs
        $saved     = get_option( 'transleti_settings', [] );
        $sanitized = is_array( $saved ) ? $saved : [];
        $tab       = sanitize_text_field( $input['_active_tab'] ?? 'general' );

        switch ( $tab ) {
            case 'general':
                $this->sanitize_general_tab( $input, $sanitized );
                break;
            case 'languages':
                $this->sanitize_languages_tab( $input, $sanitized );
                break;
            case 'translation':
                $this->sanitize_translation_tab( $input, $sanitized );
                break;
            case 'switcher':
                $this->sanitize_switcher_tab( $input, $sanitized );
                break;
        }

        return $sanitized;
    }

    private function sanitize_general_tab( array $input, array &$s ): void {
        $s['default_language']            = sanitize_text_field( $input['default_language'] ?? ( $s['default_language'] ?? 'en_US' ) );
        $s['add_subdirectory_to_default'] = ( $input['add_subdirectory_to_default'] ?? 'no' ) === 'yes' ? 'yes' : 'no';
        $s['force_language_to_links']     = ( $input['force_language_to_links'] ?? 'no' ) === 'yes' ? 'yes' : 'no';
        $s['seo_hreflang']               = ( $input['seo_hreflang'] ?? 'no' ) === 'yes' ? 'yes' : 'no';
        $s['translate_slugs']            = ( $input['translate_slugs'] ?? 'no' ) === 'yes' ? 'yes' : 'no';
        $s['auto_detect_language']       = ( $input['auto_detect_language'] ?? 'no' ) === 'yes' ? 'yes' : 'no';

        // External cron
        $old_cron = ! empty( $s['external_cron_enabled'] );
        $new_cron = ! empty( $input['external_cron_enabled'] );
        $s['external_cron_enabled'] = $new_cron ? 1 : 0;

        if ( $new_cron !== $old_cron ) {
            $batch = Transleti_Core::get_instance()->get_component( 'batch_translator' );
            if ( $batch ) {
                $batch->handle_external_cron_change( $new_cron );
            }
        }
    }

    private function sanitize_languages_tab( array $input, array &$s ): void {
        $s['translation_languages'] = [];
        if ( ! empty( $input['translation_languages'] ) && is_array( $input['translation_languages'] ) ) {
            $s['translation_languages'] = array_map( 'sanitize_text_field', $input['translation_languages'] );
        }

        $default = $s['default_language'] ?? 'en_US';
        if ( ! in_array( $default, $s['translation_languages'], true ) ) {
            array_unshift( $s['translation_languages'], $default );
        }

        $s['publish_languages'] = [];
        if ( ! empty( $input['publish_languages'] ) && is_array( $input['publish_languages'] ) ) {
            $s['publish_languages'] = array_map( 'sanitize_text_field', $input['publish_languages'] );
        }

        $s['url_slugs'] = [];
        if ( ! empty( $input['url_slugs'] ) && is_array( $input['url_slugs'] ) ) {
            foreach ( $input['url_slugs'] as $lang => $slug ) {
                $s['url_slugs'][ sanitize_text_field( $lang ) ] = sanitize_title( $slug );
            }
        }

        $this->maybe_create_tables( $s['translation_languages'] );
    }

    private function sanitize_translation_tab( array $input, array &$s ): void {
        $s['machine_translation'] = ( $input['machine_translation'] ?? 'no' ) === 'yes' ? 'yes' : 'no';

        $s['libretranslate_url'] = esc_url_raw( $input['libretranslate_url'] ?? 'https://sv1.transleti.com' );
        if ( empty( $s['libretranslate_url'] ) ) {
            $s['libretranslate_url'] = 'https://sv1.transleti.com';
        }

        $prev_key      = $s['api_key'] ?? '';
        $s['api_key']  = sanitize_text_field( $input['api_key'] ?? '' );
        $s['do_not_translate'] = sanitize_textarea_field( $input['do_not_translate'] ?? '' );

        // If the key was just entered or changed, auto-activate the domain
        // against the gateway so the user doesn't have to click a second
        // button. Mirrors the flow used by transleti-connector on transleti.com.
        if ( ! empty( $s['api_key'] ) && $s['api_key'] !== $prev_key ) {
            $client = new Transleti_Api_Client( $s['api_key'] );
            $client->activate();
            // Drop any cached failure so the new key is re-validated on the
            // next translate call.
            delete_transient( 'transleti_api_status_' . md5( $s['api_key'] . '|' . $client->get_domain() ) );
            delete_option( 'transleti_api_last_error' );
        }
    }

    private function sanitize_switcher_tab( array $input, array &$s ): void {
        $s['floater_enabled'] = ( $input['floater_enabled'] ?? 'no' ) === 'yes' ? 'yes' : 'no';

        $valid_positions = [ 'bottom-right', 'bottom-left', 'top-right', 'top-left' ];
        $s['floater_position'] = in_array( $input['floater_position'] ?? '', $valid_positions, true )
            ? $input['floater_position'] : 'bottom-right';

        $valid_colors = [ 'dark', 'light', 'blue', 'red', 'green', 'custom' ];
        $s['floater_color'] = in_array( $input['floater_color'] ?? '', $valid_colors, true )
            ? $input['floater_color'] : 'dark';

        $valid_styles = [ 'flags-full-names', 'flags-short-names', 'full-names', 'short-names', 'flags-only' ];
        $s['floater_style'] = in_array( $input['floater_style'] ?? '', $valid_styles, true )
            ? $input['floater_style'] : 'flags-full-names';
        $s['shortcode_style'] = in_array( $input['shortcode_style'] ?? '', $valid_styles, true )
            ? $input['shortcode_style'] : 'flags-full-names';
        $s['menu_style'] = in_array( $input['menu_style'] ?? '', $valid_styles, true )
            ? $input['menu_style'] : 'flags-full-names';
    }

    /**
     * Create dictionary tables for any new languages.
     */
    private function maybe_create_tables( array $languages ): void {
        $activator = new Transleti_Activator();

        $languages_obj = Transleti_Core::get_instance()->get_component( 'languages' );
        foreach ( $languages as $lang ) {
            // Use get_storage_key() so es_AR gets its own table (es_ar), not shared with es_ES (es)
            $storage_key = $languages_obj->get_storage_key( $lang );
            if ( $storage_key ) {
                $activator->create_dictionary_table( $storage_key );
                $activator->create_gettext_table( $storage_key );
            }
        }
    }

    /**
     * Render the settings page.
     */
    public function render_settings_page(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $active_tab = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : 'general'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab selector, no state change
        $languages_obj = Transleti_Core::get_instance()->get_component( 'languages' );
        $settings = $this->settings;
        ?>
        <div class="wrap transleti-settings-wrap">

            <div class="transleti-header">
                <div class="transleti-header-left">
                    <div class="transleti-header-icon">
                        <img src="<?php echo esc_url( TRANSLETI_PLUGIN_URL . 'assets/images/transleti-icon.png?v=' . TRANSLETI_VERSION ); ?>" alt="Transleti" />
                    </div>
                    <div>
                        <h1>Transleti Translator</h1>
                        <span class="transleti-version">v<?php echo esc_html( TRANSLETI_VERSION ); ?></span>
                    </div>
                </div>
            </div>

            <?php /* Tells WP "place admin_notices HERE" instead of inside our header */ ?>
            <hr class="wp-header-end" />

            <nav class="nav-tab-wrapper transleti-tabs">
                <a href="?page=<?php echo esc_attr( $this->page_slug ); ?>&tab=general"
                   class="nav-tab <?php echo $active_tab === 'general' ? 'nav-tab-active' : ''; ?>">
                    <span class="dashicons dashicons-admin-settings"></span>
                    <?php esc_html_e( 'General', 'transleti-translator' ); ?>
                </a>
                <a href="?page=<?php echo esc_attr( $this->page_slug ); ?>&tab=languages"
                   class="nav-tab <?php echo $active_tab === 'languages' ? 'nav-tab-active' : ''; ?>">
                    <span class="dashicons dashicons-translation"></span>
                    <?php esc_html_e( 'Languages', 'transleti-translator' ); ?>
                </a>
                <a href="?page=<?php echo esc_attr( $this->page_slug ); ?>&tab=translation"
                   class="nav-tab <?php echo $active_tab === 'translation' ? 'nav-tab-active' : ''; ?>">
                    <span class="dashicons dashicons-cloud"></span>
                    <?php esc_html_e( 'Machine Translation', 'transleti-translator' ); ?>
                </a>
                <a href="?page=<?php echo esc_attr( $this->page_slug ); ?>&tab=switcher"
                   class="nav-tab <?php echo $active_tab === 'switcher' ? 'nav-tab-active' : ''; ?>">
                    <span class="dashicons dashicons-menu-alt3"></span>
                    <?php esc_html_e( 'Language Switcher', 'transleti-translator' ); ?>
                </a>
                <a href="?page=<?php echo esc_attr( $this->page_slug ); ?>&tab=process"
                   class="nav-tab <?php echo $active_tab === 'process' ? 'nav-tab-active' : ''; ?>">
                    <span class="dashicons dashicons-update"></span>
                    <?php esc_html_e( 'Translation Process', 'transleti-translator' ); ?>
                </a>
                <a href="?page=<?php echo esc_attr( $this->page_slug ); ?>&tab=translations"
                   class="nav-tab <?php echo $active_tab === 'translations' ? 'nav-tab-active' : ''; ?>">
                    <span class="dashicons dashicons-edit"></span>
                    <?php esc_html_e( 'Translations', 'transleti-translator' ); ?>
                </a>
                <a href="?page=<?php echo esc_attr( $this->page_slug ); ?>&tab=images"
                   class="nav-tab <?php echo $active_tab === 'images' ? 'nav-tab-active' : ''; ?>">
                    <span class="dashicons dashicons-format-image"></span>
                    <?php esc_html_e( 'Images', 'transleti-translator' ); ?>
                </a>
                <a href="?page=<?php echo esc_attr( $this->page_slug ); ?>&tab=support"
                   class="nav-tab <?php echo $active_tab === 'support' ? 'nav-tab-active' : ''; ?>">
                    <span class="dashicons dashicons-sos"></span>
                    <?php esc_html_e( 'Support', 'transleti-translator' ); ?>
                </a>
                <?php
                if ( Transleti_User_Roles::current_user_can_translate() ) :
                    $editor     = Transleti_Core::get_instance()->get_component( 'translation_editor' );
                    $editor_url = $editor ? $editor->build_editor_url() : add_query_arg( 'transleti-edit', 'true', home_url( '/' ) );
                ?>
                    <a href="<?php echo esc_url( $editor_url ); ?>"
                       class="nav-tab transleti-tab-editor"
                       target="_blank" rel="noopener">
                        <span class="dashicons dashicons-edit"></span>
                        <?php esc_html_e( 'Visual Editor', 'transleti-translator' ); ?>
                        <span class="dashicons dashicons-external" aria-hidden="true"></span>
                    </a>
                <?php endif; ?>
            </nav>

            <?php if ( $active_tab === 'translations' ) : ?>
                <div class="transleti-form-card">
                    <?php
                    $string_manager = Transleti_Core::get_instance()->get_component( 'string_manager' );
                    if ( $string_manager ) {
                        $string_manager->render_translations_tab();
                    } else {
                        echo '<p>' . esc_html__( 'Translations module not available.', 'transleti-translator' ) . '</p>';
                    }
                    ?>
                </div>
            <?php elseif ( $active_tab === 'images' ) : ?>
                <div class="transleti-form-card">
                    <?php $this->render_images_tab(); ?>
                </div>
            <?php elseif ( $active_tab === 'support' ) : ?>
                <div class="transleti-form-card">
                    <?php $this->render_support_tab(); ?>
                </div>
            <?php else : ?>
                <form method="post" action="options.php" id="transleti-settings-form">
                    <?php settings_fields( $this->page_slug ); ?>
                    <input type="hidden" name="transleti_settings[_active_tab]" value="<?php echo esc_attr( $active_tab ); ?>" />

                    <div class="transleti-form-card">
                        <?php
                        switch ( $active_tab ) {
                            case 'languages':
                                $this->render_languages_tab( $settings, $languages_obj );
                                break;
                            case 'translation':
                                $this->render_translation_tab( $settings );
                                break;
                            case 'switcher':
                                $this->render_switcher_tab( $settings );
                                break;
                            case 'process':
                                $this->render_process_tab( $settings );
                                break;
                            default:
                                $this->render_general_tab( $settings );
                                break;
                        }
                        ?>

                        <?php submit_button( __( 'Save Changes', 'transleti-translator' ) ); ?>
                    </div>
                </form>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Render the API key status panel shown under the API key field.
     * Green when the gateway confirms the (key, domain) pair is active,
     * red otherwise with the specific reason.
     */
    private function render_api_status_panel( array $settings ): void {
        $api_key = (string) ( $settings['api_key'] ?? '' );
        if ( $api_key === '' ) {
            ?>
            <div class="transleti-api-status transleti-api-status--muted" style="margin-top:10px;padding:10px 12px;border-left:4px solid #999;background:#f6f6f6;">
                <strong><?php esc_html_e( 'Manual mode', 'transleti-translator' ); ?></strong>
                —
                <?php esc_html_e( 'No API key set. You can still translate every string by hand from the post editor or the visual editor.', 'transleti-translator' ); ?>
                <?php printf(
                    /* translators: %s: registration URL */
                    esc_html__( 'To enable automatic translation, get an optional API key at %s (7-day free trial, no card required).', 'transleti-translator' ),
                    '<a href="https://transleti.com" target="_blank">transleti.com</a>'
                ); ?>
            </div>
            <?php
            return;
        }

        $client = new Transleti_Api_Client( $api_key );
        $status = $client->check_status();
        $domain = $client->get_domain();

        if ( $status['valid'] ) {
            ?>
            <div class="transleti-api-status transleti-api-status--ok" style="margin-top:10px;padding:10px 12px;border-left:4px solid #46b450;background:#ecf7ed;">
                <strong style="color:#2a7a2a;">✓ <?php esc_html_e( 'API key active', 'transleti-translator' ); ?></strong>
                <table style="margin-top:6px;border-collapse:collapse;">
                    <tr><td style="padding:2px 10px 2px 0;"><?php esc_html_e( 'Domain', 'transleti-translator' ); ?></td><td><code><?php echo esc_html( $domain ); ?></code></td></tr>
                    <?php if ( ! empty( $status['server'] ) ) : ?>
                        <tr><td style="padding:2px 10px 2px 0;"><?php esc_html_e( 'Server', 'transleti-translator' ); ?></td><td><code><?php echo esc_html( $status['server'] ); ?></code></td></tr>
                    <?php endif; ?>
                    <?php if ( ! empty( $status['expires'] ) ) : ?>
                        <tr><td style="padding:2px 10px 2px 0;"><?php esc_html_e( 'Expires', 'transleti-translator' ); ?></td><td><code><?php echo esc_html( $status['expires'] ); ?></code></td></tr>
                    <?php endif; ?>
                </table>
            </div>
            <?php
            return;
        }

        ?>
        <div class="transleti-api-status transleti-api-status--err" style="margin-top:10px;padding:10px 12px;border-left:4px solid #dc3232;background:#fbeaea;">
            <strong style="color:#8a1f11;">✗ <?php esc_html_e( 'API key not active', 'transleti-translator' ); ?></strong>
            <div style="margin-top:4px;"><?php echo esc_html( $status['message'] ); ?></div>
            <div style="margin-top:4px;font-size:12px;color:#555;">
                <?php esc_html_e( 'Code:', 'transleti-translator' ); ?> <code><?php echo esc_html( $status['code'] ); ?></code>
                · <?php esc_html_e( 'Domain:', 'transleti-translator' ); ?> <code><?php echo esc_html( $domain ); ?></code>
            </div>
            <div style="margin-top:6px;">
                <?php printf(
                    /* translators: %s: subscriptions URL */
                    esc_html__( 'Manage your subscription at %s.', 'transleti-translator' ),
                    '<a href="https://transleti.com/my-account/subscriptions/" target="_blank">transleti.com</a>'
                ); ?>
            </div>
        </div>
        <?php
    }

    /**
     * Persistent admin notice shown on every admin page whenever the gateway
     * has rejected a recent translate call. Cleared automatically as soon as
     * the key becomes valid again.
     */
    /**
     * Show posts that have been blocked by the SEO gate for more than 1h —
     * usually because LibreTranslate keeps returning hallucinated output
     * for the title or description, so the SEO-strict gate refuses to set
     * the content hash. The 1h threshold filters out genuinely transient
     * LT failures (proxy hiccup, queue saturation) — by then the cron has
     * retried ~60 times. SEO is already protected by the 503, this notice
     * is purely to flag the post for manual fix via the Translation Editor.
     */
    public function render_stuck_posts_notice(): void {
        global $wpdb;

        $threshold = time() - HOUR_IN_SECONDS;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta}
             WHERE meta_key LIKE %s
               AND CAST(meta_value AS UNSIGNED) > 0
               AND CAST(meta_value AS UNSIGNED) < %d
             ORDER BY CAST(meta_value AS UNSIGNED) ASC
             LIMIT 25",
            $wpdb->esc_like( '_transleti_blocked_since_' ) . '%',
            $threshold
        ) );

        $languages_obj = Transleti_Core::get_instance()->get_component( 'languages' );
        $url_converter = Transleti_Core::get_instance()->get_component( 'url_converter' );

        // Pre-build storage_key → locale map from configured translation_languages.
        $sk_to_locale = [];
        if ( $languages_obj && ! empty( $this->settings['translation_languages'] ) ) {
            foreach ( (array) $this->settings['translation_languages'] as $loc ) {
                $sk_to_locale[ $languages_obj->get_storage_key( $loc ) ] = $loc;
            }
        }

        $items = [];
        foreach ( (array) $rows as $r ) {
            $storage_key = substr( $r->meta_key, strlen( '_transleti_blocked_since_' ) );
            $post        = get_post( (int) $r->post_id );
            if ( ! $post ) {
                continue;
            }
            // Internal / non-viewable post types (e.g. WooCommerce support-ticket
            // messages) have no indexable page and are no longer crawled, so a
            // leftover block from before that exclusion is stale noise — drop the
            // metas and skip instead of nagging about an unvisitable page (and
            // mislabelling it, since these often have no title).
            if ( ! is_post_type_viewable( $post->post_type ) ) {
                delete_post_meta( $post->ID, '_transleti_blocked_since_' . $storage_key );
                delete_post_meta( $post->ID, '_transleti_blocked_attempts_' . $storage_key );
                continue;
            }
            $stuck_secs = max( 0, time() - (int) $r->meta_value );
            $hours      = (int) floor( $stuck_secs / 3600 );
            $title      = $post->post_title !== '' ? $post->post_title : ( '#' . $post->ID . ' (' . $post->post_type . ')' );
            $url   = get_permalink( $post );
            $locale = $sk_to_locale[ $storage_key ] ?? '';
            if ( $url_converter && $locale ) {
                $translated = $url_converter->get_url_for_language( $locale, $url );
                if ( $translated ) {
                    $url = $translated;
                }
            }
            $url = add_query_arg( 'transleti-edit', 'true', $url );
            $items[] = [
                'title'  => $title,
                'lang'   => strtoupper( $storage_key ),
                'hours'  => (int) $hours,
                'url'    => $url,
            ];
        }
        // Also gather stuck dictionary strings — runtime renderer strings that
        // sit at status=0 because the validator keeps rejecting hallucinations.
        // These won't trigger the SEO gate (they affect bloginfo, widgets, etc.
        // — not per-post hashes) so without this section the admin has no way
        // to know which dictionary entries need manual translation.
        $stuck_strings = $this->get_stuck_dictionary_strings( $sk_to_locale, $url_converter );

        if ( empty( $items ) && empty( $stuck_strings ) ) {
            return;
        }
        ?>
        <div class="notice notice-warning">
            <?php if ( ! empty( $items ) ) : ?>
                <p>
                    <strong><?php esc_html_e( 'Transleti Translator:', 'transleti-translator' ); ?></strong>
                    <?php
                    printf(
                        /* translators: %d: number of posts */
                        esc_html( _n(
                            '%d post has been blocked from translation for more than 1 hour. The SEO title or description could not be translated automatically — open the Translation Editor to fix it manually:',
                            '%d posts have been blocked from translation for more than 1 hour. The SEO title or description could not be translated automatically — open the Translation Editor to fix them manually:',
                            count( $items ),
                            'transleti-translator'
                        ) ),
                        count( $items )
                    );
                    ?>
                </p>
                <ul style="list-style:disc;margin-left:24px">
                    <?php foreach ( $items as $i ) : ?>
                        <li>
                            <a href="<?php echo esc_url( $i['url'] ); ?>" target="_blank" rel="noopener">
                                <?php echo esc_html( $i['title'] ); ?>
                            </a>
                            — <code><?php echo esc_html( $i['lang'] ); ?></code>
                            <?php
                            printf(
                                /* translators: %d: hours stuck */
                                esc_html__( '(stuck %dh)', 'transleti-translator' ),
                                (int) $i['hours']
                            );
                            ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <?php if ( ! empty( $stuck_strings ) ) : ?>
                <p>
                    <strong><?php esc_html_e( 'Transleti Translator:', 'transleti-translator' ); ?></strong>
                    <?php
                    printf(
                        /* translators: %d: number of strings */
                        esc_html( _n(
                            '%d translation string has been pending for more than 1 hour — usually a hallucination rejected by the script validator (common with Arabic and other non-Latin scripts). Open the Translation Editor in the corresponding language to translate it manually:',
                            '%d translation strings have been pending for more than 1 hour — usually hallucinations rejected by the script validator (common with Arabic and other non-Latin scripts). Open the Translation Editor in the corresponding language to translate them manually:',
                            count( $stuck_strings ),
                            'transleti-translator'
                        ) ),
                        count( $stuck_strings )
                    );
                    ?>
                </p>
                <ul style="list-style:disc;margin-left:24px">
                    <?php foreach ( $stuck_strings as $s ) : ?>
                        <li>
                            <a href="<?php echo esc_url( $s['url'] ); ?>" target="_blank" rel="noopener">
                                <code><?php echo esc_html( $s['lang'] ); ?></code>
                            </a>
                            — <?php echo esc_html( $s['preview'] ); ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Find dictionary rows that have been status=0 for more than 1 hour.
     * Returns at most 25 entries across all configured languages.
     *
     * @param array<string,string>          $sk_to_locale  storage_key => locale
     * @param ?Transleti_Url_Converter      $url_converter For building editor URLs
     * @return array<int,array{lang:string,preview:string,url:string}>
     */
    private function get_stuck_dictionary_strings( array $sk_to_locale, $url_converter ): array {
        global $wpdb;
        if ( empty( $sk_to_locale ) ) {
            return [];
        }
        $home_url = home_url( '/' );
        $items    = [];
        foreach ( $sk_to_locale as $sk => $locale ) {
            // Validate storage_key (used directly in table name).
            if ( ! preg_match( '/^[a-z0-9_]+$/', $sk ) ) {
                continue;
            }
            // $sk is validated by the regex above, so $table is a safe identifier.
            $table = $wpdb->prefix . 'transleti_dictionary_' . $sk;
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT id, original FROM `{$table}`
                 WHERE status = 0
                   AND created_at IS NOT NULL
                   AND created_at < ( NOW() - INTERVAL 1 HOUR )
                 ORDER BY created_at ASC
                 LIMIT %d",
                25
            ) );
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
            if ( empty( $rows ) ) {
                continue;
            }
            // Pre-load translated originals from the same table so we can drop
            // orphan segments — stuck rows whose `original` is a substring of an
            // already-translated parent row. Those segments don't render alone
            // (the parent block carries the only rendered text), so the editor's
            // deep-link can never bind to them. Capped at 5000 rows: dictionaries
            // beyond that size are already saturated with parent translations.
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
            $translated_originals = $wpdb->get_col(
                "SELECT original FROM `{$table}`
                 WHERE translated IS NOT NULL AND translated <> ''
                 LIMIT 5000"
            );
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
            $home_editor_url = $home_url;
            if ( $url_converter ) {
                $translated_home = $url_converter->get_url_for_language( $locale, $home_url );
                if ( $translated_home ) {
                    $home_editor_url = $translated_home;
                }
            }
            $target_script_re = $this->script_regex_for_locale( $locale );
            foreach ( $rows as $r ) {
                // Skip phantom rows: when the "source" string already contains
                // target-script characters (e.g. HE row with original
                // "SEO meta & Scug תרגום"), the crawler captured an already-
                // translated fragment from a /he/ page as if it were new source
                // text. These never appear in any frontend HTML, so the deep-
                // link can never find them, and LT can't translate a string
                // that's already half in the target language. Filter them out
                // of the notice so admins only see actionable entries.
                if ( $target_script_re !== '' && preg_match( $target_script_re, (string) $r->original ) ) {
                    continue;
                }
                // Skip SEO/breadcrumb concatenation residue: strings whose
                // original begins or ends with a separator token (` - `, ` | `,
                // ` » `, ` / `, leading `: `). These come from the crawler
                // capturing dynamic title constructions like "{Brand} - " or
                // "/ {Page}" — they never exist verbatim in any post body, so
                // locate_string_source_url() always falls back to home and the
                // JS deep-link can't find them in the page's string list.
                // Admins can't act on them, so hide rather than show dead links.
                // Normalize all Unicode whitespace (incl. NBSP \xC2\xA0 which
                // appears in SEO concatenations) to a regular space before
                // matching, otherwise trim() and \s skip these rows.
                $norm_o = preg_replace( '/\p{Z}+/u', ' ', (string) $r->original );
                $trim_o = trim( (string) $norm_o );
                if ( $trim_o !== '' && preg_match( '#^[:\-|»/]\s|\s[\-|»/]$|^\s*[\-|»/]\s*$#u', $trim_o ) ) {
                    continue;
                }
                // Skip RSS feed timestamps: RFC 822 (`Thu, 14 May 2026 21:28:56 +0000`)
                // and ISO 8601 (`2026-05-14T21:28:56+00:00`) only exist inside
                // <pubDate>/<lastBuildDate> in /feed/ XML — they never appear in
                // any rendered HTML page, so the editor's deep-link can't locate
                // them and the admin can't act on them.
                if ( $trim_o !== '' && preg_match( '#^(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun),\s+\d{1,2}\s+(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)\s+\d{4}\s+\d{2}:\d{2}:\d{2}\s+(?:[+\-]\d{4}|[A-Z]{2,4})$#', $trim_o ) ) {
                    continue;
                }
                if ( $trim_o !== '' && preg_match( '#^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+\-]\d{2}:?\d{2})$#', $trim_o ) ) {
                    continue;
                }
                // Skip orphan segments: rows whose `original` is contained
                // verbatim inside another row that already has a translation in
                // the same dictionary table. The editor cannot save these — the
                // page's renderer only exposes the parent block's text, so a
                // manual save in the editor updates the parent row and the
                // orphan stays at status=0 forever. The cleanup job in the batch
                // translator copies the parent translation onto these rows.
                $needle_for_orphan = (string) $r->original;
                if ( $needle_for_orphan !== '' && mb_strlen( $needle_for_orphan ) >= 10 ) {
                    $is_orphan = false;
                    foreach ( $translated_originals as $parent_original ) {
                        if ( $parent_original === $needle_for_orphan ) {
                            continue;
                        }
                        if ( strlen( $parent_original ) > strlen( $needle_for_orphan )
                             && strpos( $parent_original, $needle_for_orphan ) !== false ) {
                            $is_orphan = true;
                            break;
                        }
                    }
                    if ( $is_orphan ) {
                        continue;
                    }
                }
                // Unwrap RSS/feed CDATA sections before stripping tags — otherwise
                // wp_strip_all_tags() eats the whole <![CDATA[...]]> and leaves a
                // blank preview that gives the admin nothing to act on.
                $raw = (string) $r->original;
                $raw = preg_replace( '/<!\[CDATA\[(.*?)\]\]>/s', '$1', $raw );
                $raw = preg_replace( '/<!\[CDATA\[/', '', $raw );
                $preview = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $raw ) ) );
                if ( $preview === '' ) {
                    $preview = '[' . esc_html__( 'empty / markup only', 'transleti-translator' ) . ']';
                }
                if ( mb_strlen( $preview ) > 80 ) {
                    $preview = mb_substr( $preview, 0, 80 ) . '…';
                }
                // Try to find a real page where this string appears so the
                // editor iframe loads with the string visible in the dropdown.
                // Without this we always opened /he/ even when the string was
                // on /he/legal-information/, and the JS deep-link silently
                // failed because findStringIndexByOriginal returned -1.
                $source_url = $this->locate_string_source_url( (string) $r->original, $locale, $url_converter );
                $editor_url = $source_url !== '' ? $source_url : $home_editor_url;
                $editor_url = add_query_arg( 'transleti-edit', 'true', $editor_url );
                $row_url    = add_query_arg( 'transleti-string', rawurlencode( $r->original ), $editor_url );
                $items[] = [
                    'lang'    => strtoupper( $sk ),
                    'preview' => $preview,
                    'url'     => $row_url,
                ];
                if ( count( $items ) >= 25 ) {
                    return $items;
                }
            }
        }
        return $items;
    }

    /**
     * Regex matching one character of the target locale's script. Used to
     * detect phantom dictionary rows whose "source" string already contains
     * target-script characters (i.e. the crawler captured an already-
     * translated fragment). Returns '' for Latin-script targets where the
     * check is meaningless. Kept inline rather than reused from the
     * Machine_Translator class because that one is private and the notice
     * code path should not have to instantiate the translator.
     */
    private function script_regex_for_locale( string $locale ): string {
        static $ranges = [
            'ar' => '/[\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}]/u',
            'fa' => '/[\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}]/u',
            'ur' => '/[\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}]/u',
            'he' => '/[\x{0590}-\x{05FF}\x{FB1D}-\x{FB4F}]/u',
            'zh' => '/[\x{4E00}-\x{9FFF}\x{3400}-\x{4DBF}]/u',
            'ja' => '/[\x{3040}-\x{309F}\x{30A0}-\x{30FF}\x{4E00}-\x{9FFF}]/u',
            'ko' => '/[\x{AC00}-\x{D7AF}\x{1100}-\x{11FF}\x{3130}-\x{318F}]/u',
            'th' => '/[\x{0E00}-\x{0E7F}]/u',
            'hi' => '/[\x{0900}-\x{097F}]/u',
            'el' => '/[\x{0370}-\x{03FF}\x{1F00}-\x{1FFF}]/u',
            'ru' => '/[\x{0400}-\x{04FF}]/u',
            'uk' => '/[\x{0400}-\x{04FF}]/u',
            'bg' => '/[\x{0400}-\x{04FF}]/u',
            'sr' => '/[\x{0400}-\x{04FF}]/u',
            'be' => '/[\x{0400}-\x{04FF}]/u',
            'mk' => '/[\x{0400}-\x{04FF}]/u',
            'ka' => '/[\x{10A0}-\x{10FF}\x{2D00}-\x{2D2F}]/u',
            'hy' => '/[\x{0530}-\x{058F}]/u',
            'am' => '/[\x{1200}-\x{137F}]/u',
        ];
        $iso = strtolower( substr( $locale, 0, 2 ) );
        return $ranges[ $iso ] ?? '';
    }

    /**
     * Best-effort: find a permalink where $original appears so the stuck-string
     * notice can deep-link the editor straight to that page. Returns '' when
     * unknown — caller falls back to home.
     *
     * Cached per (original, locale) in a 6h transient. The notice fires on
     * every wp-admin page load, so without caching this would run a LIKE on
     * wp_posts for each stuck row on every request.
     */
    private function locate_string_source_url( string $original, string $locale, $url_converter ): string {
        $original = trim( $original );
        if ( $original === '' ) {
            return '';
        }
        $needle_for_match = $original;
        // CDATA-wrapped strings get matched on their inner contents.
        if ( preg_match( '/<!\[CDATA\[(.*?)\]\]>/s', $needle_for_match, $m ) ) {
            $needle_for_match = trim( $m[1] );
        }
        if ( $needle_for_match === '' || mb_strlen( $needle_for_match ) < 4 ) {
            return '';
        }
        $cache_key = 'transleti_src_' . md5( $locale . '|' . $needle_for_match );
        $cached    = get_transient( $cache_key );
        if ( $cached !== false ) {
            return is_string( $cached ) ? $cached : '';
        }
        global $wpdb;
        $like     = '%' . $wpdb->esc_like( $needle_for_match ) . '%';
        // Result is cached for 6 hours via the surrounding transient (see set_transient below).
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $post_id  = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts}
              WHERE post_status = 'publish'
                AND post_type   IN ('post','page')
                AND post_content LIKE %s
              ORDER BY post_modified DESC
              LIMIT 1",
            $like
        ) );
        if ( ! $post_id ) {
            // Fall back to postmeta (Elementor data, custom fields). Same transient cache.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $post_id = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT pm.post_id
                   FROM {$wpdb->postmeta} pm
                   JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                  WHERE pm.meta_value LIKE %s
                    AND p.post_status = 'publish'
                    AND p.post_type IN ('post','page')
                  ORDER BY p.post_modified DESC
                  LIMIT 1",
                $like
            ) );
        }
        $url = '';
        if ( $post_id ) {
            $permalink = get_permalink( $post_id );
            if ( $permalink && $url_converter ) {
                $translated = $url_converter->get_url_for_language( $locale, $permalink );
                if ( $translated ) {
                    $url = $translated;
                }
            }
        }
        set_transient( $cache_key, $url, 6 * HOUR_IN_SECONDS );
        return $url;
    }

    /**
     * ISO codes whose translation models are known to produce more
     * hallucinations on short strings than the others. Used by the languages
     * tab "heads-up" notice and by the weekly digest to set expectations.
     *
     * @return string[]
     */
    public static function low_quality_isos(): array {
        return [ 'ar', 'fa', 'ur', 'he', 'zh', 'ja', 'ko', 'th', 'hi' ];
    }

    /**
     * Convert Transleti's default_language (full WP locale like "es_ES" or
     * "en_US") to the value WordPress stores in the WPLANG option. WP uses
     * an empty string for en_US and the locale string for anything else.
     */
    private function locked_wplang_value(): string {
        $default = (string) ( $this->settings['default_language'] ?? 'en_US' );
        return $default === 'en_US' ? '' : $default;
    }

    /**
     * Force the WPLANG option to always equal Transleti's default_language.
     * Filter on pre_option_WPLANG short-circuits get_option() — runs both
     * front-end (where WP uses WPLANG for site locale) and back-end (where
     * determine_locale() prefers the per-user locale, so admin language
     * selector in profile.php keeps working).
     *
     * @param mixed $pre Default pre-filter value.
     * @return string Locked WPLANG value.
     */
    public function filter_wplang_option( $pre ): string {
        return $this->locked_wplang_value();
    }

    /**
     * Reject writes to the WPLANG option. If somebody saves Settings →
     * General with a different language, we discard the new value and
     * keep the locked one. Reason: WooCommerce + other plugins cache
     * locale-derived data (currency labels, email templates, shipping zone
     * names, taxonomy slugs) and break when site locale changes mid-flight.
     *
     * @param mixed $new New value being saved.
     * @param mixed $old Previously stored value.
     * @return mixed Locked value (ignoring the attempted change).
     */
    public function reject_wplang_update( $new, $old ) {
        $locked = $this->locked_wplang_value();
        return $locked === '' ? '' : $locked;
    }

    /**
     * Strip WPLANG from the General Settings allowed_options list so the
     * form save never even attempts to write it. Belt-and-suspenders with
     * reject_wplang_update(): this prevents WP from showing the misleading
     * "Settings saved" message for a field that was actually ignored.
     */
    public function strip_wplang_from_allowed_options( array $allowed ): array {
        if ( isset( $allowed['general'] ) && is_array( $allowed['general'] ) ) {
            $allowed['general'] = array_values( array_filter(
                $allowed['general'],
                static fn( $opt ) => $opt !== 'WPLANG'
            ) );
        }
        return $allowed;
    }

    /**
     * Inline notice on Settings → General explaining why the language
     * dropdown is locked, and where to change the admin UI language
     * (per-user profile, not site-wide).
     */
    public function render_wplang_lock_notice(): void {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen || $screen->id !== 'options-general' ) {
            return;
        }

        $languages_obj = Transleti_Core::get_instance()->get_component( 'languages' );
        $default       = (string) ( $this->settings['default_language'] ?? 'en_US' );
        $lang_name     = $default;
        if ( $languages_obj ) {
            $info = $languages_obj->get_language_names( $default );
            if ( is_array( $info ) && ! empty( $info['english_name'] ) ) {
                $lang_name = $info['english_name'];
            }
        }

        $transleti_url = admin_url( 'admin.php?page=transleti-translator' );
        $profile_url   = admin_url( 'profile.php#language' );
        ?>
        <div class="notice notice-info">
            <p>
                <strong><?php esc_html_e( 'Transleti Translator', 'transleti-translator' ); ?>:</strong>
                <?php
                printf(
                    /* translators: %s: language name */
                    esc_html__( 'The site language is locked to %s because it must match Transleti\'s default translation source. Changing it would break WooCommerce, email templates, taxonomy slugs and other locale-derived plugin data.', 'transleti-translator' ),
                    '<strong>' . esc_html( $lang_name ) . '</strong>'
                );
                ?>
            </p>
            <p>
                <?php
                printf(
                    wp_kses(
                        /* translators: 1: profile page URL, 2: Transleti settings URL */
                        __( 'To use a different language for your admin interface, change it on your <a href="%1$s">profile page</a>. To change the site\'s default translation language, edit it under <a href="%2$s">Transleti → General</a>.', 'transleti-translator' ),
                        [ 'a' => [ 'href' => [] ] ]
                    ),
                    esc_url( $profile_url ),
                    esc_url( $transleti_url )
                );
                ?>
            </p>
        </div>
        <?php
    }

    /**
     * Collect the same items render_stuck_posts_notice() shows, then email a
     * digest to the admin. Fired weekly via WP-Cron. No-op when nothing is
     * stuck so we never send empty emails.
     */
    public function send_weekly_digest(): void {
        global $wpdb;

        $threshold = time() - HOUR_IN_SECONDS;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta}
             WHERE meta_key LIKE %s
               AND CAST(meta_value AS UNSIGNED) > 0
               AND CAST(meta_value AS UNSIGNED) < %d
             ORDER BY CAST(meta_value AS UNSIGNED) ASC
             LIMIT 50",
            $wpdb->esc_like( '_transleti_blocked_since_' ) . '%',
            $threshold
        ) );

        $languages_obj = Transleti_Core::get_instance()->get_component( 'languages' );
        $url_converter = Transleti_Core::get_instance()->get_component( 'url_converter' );

        $sk_to_locale = [];
        if ( $languages_obj && ! empty( $this->settings['translation_languages'] ) ) {
            foreach ( (array) $this->settings['translation_languages'] as $loc ) {
                $sk_to_locale[ $languages_obj->get_storage_key( $loc ) ] = $loc;
            }
        }

        $post_items = [];
        foreach ( (array) $rows as $r ) {
            $post = get_post( (int) $r->post_id );
            if ( ! $post ) {
                continue;
            }
            $sk     = substr( $r->meta_key, strlen( '_transleti_blocked_since_' ) );
            // Skip + clean stale blocks on internal / non-viewable post types (no
            // indexable page, no longer crawled) so the digest doesn't email about
            // unvisitable, often title-less posts.
            if ( ! is_post_type_viewable( $post->post_type ) ) {
                delete_post_meta( $post->ID, '_transleti_blocked_since_' . $sk );
                delete_post_meta( $post->ID, '_transleti_blocked_attempts_' . $sk );
                continue;
            }
            $locale = $sk_to_locale[ $sk ] ?? '';
            $url    = get_permalink( $post );
            if ( $url_converter && $locale ) {
                $translated = $url_converter->get_url_for_language( $locale, $url );
                if ( $translated ) {
                    $url = $translated;
                }
            }
            $url            = add_query_arg( 'transleti-edit', 'true', $url );
            $post_items[]   = [
                'title' => $post->post_title !== '' ? $post->post_title : ( '#' . $post->ID . ' (' . $post->post_type . ')' ),
                'lang'  => strtoupper( $sk ),
                'url'   => $url,
                'hours' => (int) floor( max( 0, time() - (int) $r->meta_value ) / 3600 ),
            ];
        }

        $string_items = $this->get_stuck_dictionary_strings( $sk_to_locale, $url_converter );

        if ( empty( $post_items ) && empty( $string_items ) ) {
            return;
        }

        $to      = get_option( 'admin_email' );
        $site    = wp_parse_url( home_url(), PHP_URL_HOST );
        $subject = sprintf(
            /* translators: %s: site host */
            __( '[Transleti] Weekly digest — translations needing manual review on %s', 'transleti-translator' ),
            $site
        );

        $lines = [];
        $lines[] = __( 'Transleti Translator weekly digest', 'transleti-translator' );
        $lines[] = str_repeat( '=', 60 );
        $lines[] = '';

        if ( ! empty( $post_items ) ) {
            $lines[] = sprintf(
                /* translators: %d: number of posts */
                _n( '%d post is blocked from translation (stuck more than 1 hour):',
                    '%d posts are blocked from translation (stuck more than 1 hour):',
                    count( $post_items ),
                    'transleti-translator'
                ),
                count( $post_items )
            );
            $lines[] = '';
            foreach ( $post_items as $p ) {
                $lines[] = sprintf( '  [%s] %s  (stuck %dh)', $p['lang'], $p['title'], $p['hours'] );
                $lines[] = '    ' . $p['url'];
            }
            $lines[] = '';
        }

        if ( ! empty( $string_items ) ) {
            $lines[] = sprintf(
                /* translators: %d: number of strings */
                _n( '%d translation string is pending manual review:',
                    '%d translation strings are pending manual review:',
                    count( $string_items ),
                    'transleti-translator'
                ),
                count( $string_items )
            );
            $lines[] = '';
            foreach ( $string_items as $s ) {
                $lines[] = sprintf( '  [%s] %s', $s['lang'], $s['preview'] );
                $lines[] = '    ' . $s['url'];
            }
            $lines[] = '';
        }

        $lines[] = __( 'Open the WordPress admin to see this notice and click any link above to fix items in the Translation Editor.', 'transleti-translator' );

        wp_mail( $to, $subject, implode( "\n", $lines ) );
    }

    public function render_api_error_notice(): void {
        $err = get_option( 'transleti_api_last_error' );
        if ( ! is_array( $err ) || empty( $err['message'] ) ) {
            return;
        }
        // Fresh check — if the key is valid now, drop the stale error.
        $client = new Transleti_Api_Client( $this->settings['api_key'] ?? '' );
        if ( $client->check_status()['valid'] ) {
            delete_option( 'transleti_api_last_error' );
            return;
        }
        $settings_url = admin_url( 'admin.php?page=' . $this->page_slug . '&tab=translation' );
        ?>
        <div class="notice notice-error">
            <p>
                <strong><?php esc_html_e( 'Transleti Translator:', 'transleti-translator' ); ?></strong>
                <?php echo esc_html( $err['message'] ); ?>
                <code><?php echo esc_html( $err['code'] ?? '' ); ?></code>
                —
                <a href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Open settings', 'transleti-translator' ); ?></a>
            </p>
        </div>
        <?php
    }

    /**
     * Render a toggle switch.
     */
    private function render_toggle( string $name, string $value, bool $checked, string $label, string $description = '' ): void {
        $id = 'transleti-' . sanitize_title( $name );
        ?>
        <label class="transleti-toggle" for="<?php echo esc_attr( $id ); ?>">
            <input type="checkbox" name="transleti_settings[<?php echo esc_attr( $name ); ?>]"
                   id="<?php echo esc_attr( $id ); ?>" value="<?php echo esc_attr( $value ); ?>"
                   <?php checked( $checked ); ?> />
            <span class="transleti-toggle-track"></span>
            <span class="transleti-toggle-label"><?php echo esc_html( $label ); ?></span>
        </label>
        <?php if ( $description ) : ?>
            <p class="description"><?php echo esc_html( $description ); ?></p>
        <?php endif;
    }

    /**
     * General tab.
     */
    private function render_general_tab( array $settings ): void {
        $languages_obj = Transleti_Core::get_instance()->get_component( 'languages' );
        ?>
        <h3 class="transleti-section-title"><?php esc_html_e( 'Site Language', 'transleti-translator' ); ?></h3>
        <p class="transleti-section-desc"><?php esc_html_e( 'Configure the default language and URL structure for your site.', 'transleti-translator' ); ?></p>

        <table class="form-table">
            <tr>
                <th scope="row"><?php esc_html_e( 'Default Language', 'transleti-translator' ); ?></th>
                <td>
                    <select name="transleti_settings[default_language]" id="transleti-default-language">
                        <?php foreach ( $settings['translation_languages'] as $lang ) :
                            $names = $languages_obj->get_language_names( $lang );
                            ?>
                            <option value="<?php echo esc_attr( $lang ); ?>"
                                <?php selected( $settings['default_language'], $lang ); ?>>
                                <?php echo esc_html( $names['english_name'] ?? $lang ); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <p class="description"><?php esc_html_e( 'The original language of your site content.', 'transleti-translator' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Default language subdirectory', 'transleti-translator' ); ?></th>
                <td>
                    <?php $this->render_toggle(
                        'add_subdirectory_to_default', 'yes',
                        $settings['add_subdirectory_to_default'] === 'yes',
                        __( 'Use /en/ prefix for default language', 'transleti-translator' ),
                        __( 'Adds the language slug to URLs even for the default language (e.g. example.com/en/page).', 'transleti-translator' )
                    ); ?>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Force language in links', 'transleti-translator' ); ?></th>
                <td>
                    <?php $this->render_toggle(
                        'force_language_to_links', 'yes',
                        $settings['force_language_to_links'] === 'yes',
                        __( 'Add language prefix to all internal links', 'transleti-translator' )
                    ); ?>
                </td>
            </tr>
        </table>

        <hr class="transleti-section-divider" />

        <h3 class="transleti-section-title"><?php esc_html_e( 'SEO & URLs', 'transleti-translator' ); ?></h3>
        <p class="transleti-section-desc"><?php esc_html_e( 'Optimize your multilingual site for search engines.', 'transleti-translator' ); ?></p>

        <table class="form-table">
            <tr>
                <th scope="row"><?php esc_html_e( 'Hreflang tags', 'transleti-translator' ); ?></th>
                <td>
                    <?php $this->render_toggle(
                        'seo_hreflang', 'yes',
                        $settings['seo_hreflang'] === 'yes',
                        __( 'Add hreflang alternate tags to &lt;head&gt;', 'transleti-translator' ),
                        __( 'Helps search engines serve the correct language version of your pages.', 'transleti-translator' )
                    ); ?>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Translate URL slugs', 'transleti-translator' ); ?></th>
                <td>
                    <?php $this->render_toggle(
                        'translate_slugs', 'yes',
                        $settings['translate_slugs'] === 'yes',
                        __( 'Translate post and page slugs', 'transleti-translator' ),
                        __( 'Translated slugs improve SEO (e.g. /es/contacto/ instead of /es/contact/).', 'transleti-translator' )
                    ); ?>
                </td>
            </tr>
        </table>

        <hr class="transleti-section-divider" />

        <h3 class="transleti-section-title"><?php esc_html_e( 'Advanced', 'transleti-translator' ); ?></h3>

        <table class="form-table">
            <tr>
                <th scope="row"><?php esc_html_e( 'Browser language detection', 'transleti-translator' ); ?></th>
                <td>
                    <?php $this->render_toggle(
                        'auto_detect_language', 'yes',
                        $settings['auto_detect_language'] === 'yes',
                        __( 'Redirect visitors to their browser language', 'transleti-translator' ),
                        __( 'Uses Accept-Language header. A cookie prevents redirect loops (24h expiry).', 'transleti-translator' )
                    ); ?>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'External Cron Service', 'transleti-translator' ); ?></th>
                <td>
                    <?php $cron_enabled = ! empty( $settings['external_cron_enabled'] ); ?>
                    <label class="transleti-toggle" for="transleti-external-cron">
                        <input type="checkbox" name="transleti_settings[external_cron_enabled]" value="1"
                            id="transleti-external-cron" <?php checked( $cron_enabled ); ?> />
                        <span class="transleti-toggle-track"></span>
                        <span class="transleti-toggle-label"><?php esc_html_e( 'Enable Transleti cron service', 'transleti-translator' ); ?></span>
                    </label>
                    <p class="description"><?php esc_html_e( 'Pings wp-cron.php every minute to ensure translations run on time.', 'transleti-translator' ); ?></p>
                    <div id="transleti-cron-status" style="margin-top: 12px; padding: 10px 14px; display: <?php echo $cron_enabled ? 'block' : 'none'; ?>;">
                        <span class="dashicons" style="margin-right: 8px; vertical-align: middle;"></span>
                        <span class="status-text" style="vertical-align: middle;"></span>
                        <span class="status-details" style="display: block; margin-top: 4px; font-size: 12px; color: #666;"></span>
                    </div>
                </td>
            </tr>
        </table>
        <?php
    }

    /**
     * Languages tab.
     */
    private function render_languages_tab( array $settings, Transleti_Languages $languages_obj ): void {
        $all_languages = $languages_obj->get_all_languages();

        // Identify configured languages whose translation models are known to
        // produce hallucinations on short strings. The validator catches and
        // rejects them, but the user will see more stuck items in the admin
        // notice for these languages and may need manual corrections.
        $configured_low_quality = [];
        foreach ( (array) ( $settings['translation_languages'] ?? [] ) as $loc ) {
            $iso = strtolower( substr( $loc, 0, 2 ) );
            if ( in_array( $iso, self::low_quality_isos(), true ) ) {
                $names = $languages_obj->get_language_names( $loc );
                $configured_low_quality[] = $names['english_name'] ?? $loc;
            }
        }
        ?>
        <h3 class="transleti-section-title"><?php esc_html_e( 'Active Languages', 'transleti-translator' ); ?></h3>
        <p class="transleti-section-desc"><?php esc_html_e( 'Manage the languages available on your site. The default language is your original content language.', 'transleti-translator' ); ?></p>

        <?php if ( ! empty( $configured_low_quality ) ) : ?>
            <div class="notice notice-info inline" style="margin:12px 0;padding:10px 12px">
                <p style="margin:0">
                    <strong><?php esc_html_e( 'Heads up:', 'transleti-translator' ); ?></strong>
                    <?php
                    printf(
                        /* translators: %s: comma-separated language names */
                        esc_html__( 'The translation models for %s have weaker short-string accuracy than other languages. Short headings, menus and brand-prefixed titles may need manual correction in the Translation Editor — the dashboard notice will flag any items stuck for more than 1 hour.', 'transleti-translator' ),
                        esc_html( implode( ', ', $configured_low_quality ) )
                    );
                    ?>
                </p>
            </div>
        <?php endif; ?>

        <table class="transleti-languages-table" id="transleti-active-languages">
            <thead>
                <tr>
                    <th class="transleti-col-handle" aria-hidden="true"></th>
                    <th><?php esc_html_e( 'Language', 'transleti-translator' ); ?></th>
                    <th><?php esc_html_e( 'Slug', 'transleti-translator' ); ?></th>
                    <th><?php esc_html_e( 'Published', 'transleti-translator' ); ?></th>
                    <th><?php esc_html_e( 'Actions', 'transleti-translator' ); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ( $settings['translation_languages'] as $lang ) :
                    $names = $languages_obj->get_language_names( $lang );
                    $slug = $settings['url_slugs'][ $lang ] ?? $languages_obj->get_default_url_slug( $lang );
                    $is_default = $lang === $settings['default_language'];
                    $is_published = in_array( $lang, $settings['publish_languages'] ?? [], true );
                    ?>
                    <tr data-lang="<?php echo esc_attr( $lang ); ?>" class="<?php echo $is_default ? 'transleti-default-lang' : ''; ?>">
                        <td class="transleti-drag-handle" title="<?php esc_attr_e( 'Drag to reorder', 'transleti-translator' ); ?>" aria-label="<?php esc_attr_e( 'Drag to reorder', 'transleti-translator' ); ?>">
                            <span class="dashicons dashicons-menu"></span>
                        </td>
                        <td>
                            <strong><?php echo esc_html( $names['english_name'] ?? $lang ); ?></strong>
                            <span class="transleti-native-name">(<?php echo esc_html( $names['native_name'] ?? '' ); ?>)</span>
                            <?php if ( $is_default ) : ?>
                                <span class="transleti-default-badge"><?php esc_html_e( 'Default', 'transleti-translator' ); ?></span>
                            <?php endif; ?>
                            <input type="hidden" name="transleti_settings[translation_languages][]" value="<?php echo esc_attr( $lang ); ?>" />
                        </td>
                        <td>
                            <input type="text" name="transleti_settings[url_slugs][<?php echo esc_attr( $lang ); ?>]"
                                   value="<?php echo esc_attr( $slug ); ?>" class="small-text" />
                        </td>
                        <td>
                            <label class="transleti-toggle">
                                <input type="checkbox" name="transleti_settings[publish_languages][]"
                                       value="<?php echo esc_attr( $lang ); ?>"
                                    <?php checked( $is_published || $is_default ); ?>
                                    <?php disabled( $is_default ); ?> />
                                <span class="transleti-toggle-track"></span>
                            </label>
                        </td>
                        <td>
                            <?php if ( ! $is_default ) : ?>
                                <button type="button" class="button transleti-remove-lang" data-lang="<?php echo esc_attr( $lang ); ?>">
                                    <?php esc_html_e( 'Remove', 'transleti-translator' ); ?>
                                </button>
                                <button type="button" class="button button-secondary transleti-empty-lang" data-lang="<?php echo esc_attr( $lang ); ?>" style="margin-left: 5px;" onclick="var lang=this.getAttribute('data-lang');if(!confirm('Empty translations for '+this.closest('tr').querySelector('strong').textContent+' ('+lang+')?'))return;this.disabled=true;this.textContent='Working...';var xhr=new XMLHttpRequest();xhr.open('POST',transletiSettings.ajaxUrl,true);xhr.setRequestHeader('Content-Type','application/x-www-form-urlencoded');xhr.onload=function(){if(xhr.status===200){var r=JSON.parse(xhr.responseText);alert(r.success?'Success: '+r.data.message:'Error: '+r.data.message);location.reload();}else{alert('Error: '+xhr.status)};this.disabled=false;this.textContent='Empty';};xhr.send('action=transleti_empty_language&nonce='+transletiSettings.nonce+'&lang='+lang);">
                                    <?php esc_html_e( 'Empty', 'transleti-translator' ); ?>
                                </button>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <hr class="transleti-section-divider" />

        <h3 class="transleti-section-title"><?php esc_html_e( 'Add Language', 'transleti-translator' ); ?></h3>
        <div class="transleti-add-language">
            <select id="transleti-add-language-select">
                <option value=""><?php esc_html_e( '-- Select a language --', 'transleti-translator' ); ?></option>
                <?php foreach ( $all_languages as $code => $data ) :
                    if ( in_array( $code, $settings['translation_languages'], true ) ) {
                        continue;
                    }
                    ?>
                    <option value="<?php echo esc_attr( $code ); ?>"
                            data-slug="<?php echo esc_attr( $languages_obj->get_default_url_slug( $code ) ); ?>"
                            data-native="<?php echo esc_attr( $data['native_name'] ?? '' ); ?>">
                        <?php
                        $native_label = $data['native_name'] ?? '';
                        $label        = ( $native_label !== '' && $native_label !== $data['english_name'] )
                            ? $data['english_name'] . ' (' . $native_label . ')'
                            : $data['english_name'];
                        echo esc_html( $label );
                        ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <button type="button" class="button button-primary" id="transleti-add-language-btn">
                <span class="dashicons dashicons-plus-alt2" style="margin-right: 4px; vertical-align: -4px;"></span>
                <?php esc_html_e( 'Add Language', 'transleti-translator' ); ?>
            </button>
        </div>
        <?php
    }

    /**
     * Machine Translation tab.
     */
    private function render_translation_tab( array $settings ): void {
        ?>
        <h3 class="transleti-section-title"><?php esc_html_e( 'Translation Engine', 'transleti-translator' ); ?></h3>
        <p class="transleti-section-desc"><?php esc_html_e( 'Configure the LibreTranslate server for automatic translation.', 'transleti-translator' ); ?></p>

        <table class="form-table">
            <tr>
                <th scope="row"><?php esc_html_e( 'Machine Translation', 'transleti-translator' ); ?></th>
                <td>
                    <?php $this->render_toggle(
                        'machine_translation', 'yes',
                        $settings['machine_translation'] === 'yes',
                        __( 'Automatically translate new strings', 'transleti-translator' ),
                        __( 'When enabled, new strings detected on page load will be translated via LibreTranslate.', 'transleti-translator' )
                    ); ?>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Server URL', 'transleti-translator' ); ?></th>
                <td>
                    <input type="url" name="transleti_settings[libretranslate_url]"
                           value="<?php echo esc_url( $settings['libretranslate_url'] ); ?>"
                           placeholder="https://sv1.transleti.com" />
                    <p class="description"><?php esc_html_e( 'URL of the LibreTranslate server.', 'transleti-translator' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'API Key', 'transleti-translator' ); ?></th>
                <td>
                    <input type="text" name="transleti_settings[api_key]"
                           value="<?php echo esc_attr( $settings['api_key'] ); ?>"
                           placeholder="<?php esc_attr_e( 'Enter your Transleti API key', 'transleti-translator' ); ?>" />
                    <p class="description">
                        <?php printf(
                            /* translators: %s: URL to get API key */
                            esc_html__( 'Optional — only needed for automatic translation. Get a key at %s (7-day free trial, no card required). Leave empty to translate everything by hand.', 'transleti-translator' ),
                            '<a href="https://transleti.com" target="_blank" style="color: var(--transleti-primary);">transleti.com</a>'
                        ); ?>
                    </p>
                    <?php $this->render_api_status_panel( $settings ); ?>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Connection', 'transleti-translator' ); ?></th>
                <td>
                    <div class="transleti-test-row">
                        <button type="button" class="button" id="transleti-test-connection">
                            <span class="dashicons dashicons-cloud" style="margin-right: 4px; vertical-align: -4px;"></span>
                            <?php esc_html_e( 'Test Connection', 'transleti-translator' ); ?>
                        </button>
                        <span id="transleti-test-result"></span>
                    </div>
                </td>
            </tr>
        </table>

        <hr class="transleti-section-divider" />

        <h3 class="transleti-section-title"><?php esc_html_e( 'Translation Rules', 'transleti-translator' ); ?></h3>
        <p class="transleti-section-desc"><?php esc_html_e( 'Control which content should not be translated.', 'transleti-translator' ); ?></p>

        <table class="form-table">
            <tr>
                <th scope="row"><?php esc_html_e( 'Do Not Translate', 'transleti-translator' ); ?></th>
                <td>
                    <textarea name="transleti_settings[do_not_translate]" rows="5" style="max-width: 100%;"
                              placeholder="<?php esc_attr_e( 'One word or phrase per line', 'transleti-translator' ); ?>"
                    ><?php echo esc_textarea( $settings['do_not_translate'] ?? '' ); ?></textarea>
                    <p class="description"><?php esc_html_e( 'Words or phrases to keep untranslated. One per line, case-sensitive. Longer phrases first.', 'transleti-translator' ); ?></p>
                </td>
            </tr>
        </table>
        <?php
    }

    /**
     * Language Switcher tab.
     */
    private function render_switcher_tab( array $settings ): void {
        ?>
        <h3 class="transleti-section-title"><?php esc_html_e( 'Floating Language Switcher', 'transleti-translator' ); ?></h3>
        <p class="transleti-section-desc"><?php esc_html_e( 'A floating button that lets visitors switch languages from any page.', 'transleti-translator' ); ?></p>

        <table class="form-table">
            <tr>
                <th scope="row"><?php esc_html_e( 'Floating Switcher', 'transleti-translator' ); ?></th>
                <td>
                    <?php $this->render_toggle(
                        'floater_enabled', 'yes',
                        $settings['floater_enabled'] === 'yes',
                        __( 'Show floating language selector on frontend', 'transleti-translator' )
                    ); ?>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Position', 'transleti-translator' ); ?></th>
                <td>
                    <select name="transleti_settings[floater_position]">
                        <option value="bottom-right" <?php selected( $settings['floater_position'], 'bottom-right' ); ?>><?php esc_html_e( 'Bottom Right', 'transleti-translator' ); ?></option>
                        <option value="bottom-left" <?php selected( $settings['floater_position'], 'bottom-left' ); ?>><?php esc_html_e( 'Bottom Left', 'transleti-translator' ); ?></option>
                        <option value="top-right" <?php selected( $settings['floater_position'], 'top-right' ); ?>><?php esc_html_e( 'Top Right', 'transleti-translator' ); ?></option>
                        <option value="top-left" <?php selected( $settings['floater_position'], 'top-left' ); ?>><?php esc_html_e( 'Top Left', 'transleti-translator' ); ?></option>
                    </select>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Color Scheme', 'transleti-translator' ); ?></th>
                <td>
                    <select name="transleti_settings[floater_color]">
                        <option value="dark" <?php selected( $settings['floater_color'], 'dark' ); ?>><?php esc_html_e( 'Dark', 'transleti-translator' ); ?></option>
                        <option value="light" <?php selected( $settings['floater_color'], 'light' ); ?>><?php esc_html_e( 'Light', 'transleti-translator' ); ?></option>
                        <option value="blue" <?php selected( $settings['floater_color'], 'blue' ); ?>><?php esc_html_e( 'Blue', 'transleti-translator' ); ?></option>
                        <option value="red" <?php selected( $settings['floater_color'], 'red' ); ?>><?php esc_html_e( 'Red', 'transleti-translator' ); ?></option>
                        <option value="green" <?php selected( $settings['floater_color'], 'green' ); ?>><?php esc_html_e( 'Green', 'transleti-translator' ); ?></option>
                    </select>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Display Style', 'transleti-translator' ); ?></th>
                <td>
                    <?php $this->render_style_select( 'floater_style', $settings['floater_style'] ); ?>
                </td>
            </tr>
        </table>

        <hr class="transleti-section-divider" />

        <h3 class="transleti-section-title"><?php esc_html_e( 'Shortcode', 'transleti-translator' ); ?></h3>
        <p class="transleti-section-desc">
            <?php esc_html_e( 'Use the shortcode to place a language switcher anywhere in your content.', 'transleti-translator' ); ?>
        </p>

        <div class="transleti-info">
            <span class="dashicons dashicons-editor-code"></span>
            <span><code>[transleti-switcher]</code></span>
        </div>

        <table class="form-table" style="margin-top: 8px;">
            <tr>
                <th scope="row"><?php esc_html_e( 'Shortcode Style', 'transleti-translator' ); ?></th>
                <td>
                    <?php $this->render_style_select( 'shortcode_style', $settings['shortcode_style'] ); ?>
                </td>
            </tr>
        </table>

        <hr class="transleti-section-divider" />

        <h3 class="transleti-section-title"><?php esc_html_e( 'Navigation Menu', 'transleti-translator' ); ?></h3>
        <p class="transleti-section-desc">
            <?php esc_html_e( 'Automatically adds a language switcher to your navigation menus.', 'transleti-translator' ); ?>
        </p>

        <table class="form-table">
            <tr>
                <th scope="row"><?php esc_html_e( 'Menu Style', 'transleti-translator' ); ?></th>
                <td>
                    <?php $this->render_style_select( 'menu_style', $settings['menu_style'] ); ?>
                </td>
            </tr>
        </table>
        <?php
    }

    /**
     * Helper: render style select dropdown.
     */
    private function render_style_select( string $name, string $current ): void {
        ?>
        <select name="transleti_settings[<?php echo esc_attr( $name ); ?>]">
            <option value="flags-full-names" <?php selected( $current, 'flags-full-names' ); ?>>
                <?php esc_html_e( 'Flags with full names', 'transleti-translator' ); ?>
            </option>
            <option value="flags-short-names" <?php selected( $current, 'flags-short-names' ); ?>>
                <?php esc_html_e( 'Flags with short names', 'transleti-translator' ); ?>
            </option>
            <option value="full-names" <?php selected( $current, 'full-names' ); ?>>
                <?php esc_html_e( 'Full names only', 'transleti-translator' ); ?>
            </option>
            <option value="short-names" <?php selected( $current, 'short-names' ); ?>>
                <?php esc_html_e( 'Short names only', 'transleti-translator' ); ?>
            </option>
            <option value="flags-only" <?php selected( $current, 'flags-only' ); ?>>
                <?php esc_html_e( 'Flags only', 'transleti-translator' ); ?>
            </option>
        </select>
        <?php
    }

    /**
     * Translation Process tab — shows translation progress per language.
     */
    private function render_process_tab( array $settings ): void {
        $batch = Transleti_Core::get_instance()->get_component( 'batch_translator' );
        $query = Transleti_Core::get_instance()->get_component( 'query' );
        $progress = $batch ? $batch->get_progress() : [];
        $lang_stats = $query ? $query->get_translation_stats_per_language() : [];

        $total_posts = $batch ? $batch->get_total_posts() : 0;
        // Get translatable post types directly
        $types = get_post_types( [ 'public' => true ], 'names' );
        unset( $types['attachment'] );
        $types = array_values( $types );

        $status_labels = [
            'idle'    => __( 'Idle', 'transleti-translator' ),
            'running' => __( 'Running', 'transleti-translator' ),
            'complete' => __( 'Complete', 'transleti-translator' ),
            'error'   => __( 'Error', 'transleti-translator' ),
        ];
        ?>
        <h2><?php esc_html_e( 'Translation Process', 'transleti-translator' ); ?></h2>
        <p class="description">
            <?php esc_html_e( 'Monitor the translation progress of your content across different languages.', 'transleti-translator' ); ?>
        </p>

        <table class="widefat transleti-process-table" style="margin-top: 20px;">
            <thead>
                <tr>
                    <th><?php esc_html_e( 'Language', 'transleti-translator' ); ?></th>
                    <th style="width: 30%;"><?php esc_html_e( 'Progress', 'transleti-translator' ); ?></th>
                    <th style="text-align: right;"><?php esc_html_e( 'Translated', 'transleti-translator' ); ?></th>
                    <th style="text-align: right;"><?php esc_html_e( 'Machine', 'transleti-translator' ); ?></th>
                    <th style="text-align: right;"><?php esc_html_e( 'Human', 'transleti-translator' ); ?></th>
                    <th style="text-align: right;"><?php esc_html_e( 'Total Strings', 'transleti-translator' ); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if ( empty( $lang_stats ) ) : ?>
                <tr>
                    <td colspan="6" style="text-align: center; padding: 40px;">
                        <?php esc_html_e( 'No translation data available yet. Visit your website to start translating content.', 'transleti-translator' ); ?>
                    </td>
                </tr>
                <?php else : ?>
                <?php foreach ( $lang_stats as $stat ) : ?>
                <tr>
                    <td>
                        <strong><?php echo esc_html( $stat['lang_name'] ); ?></strong>
                        <small style="color: #666;"><?php echo esc_html( strtoupper( $stat['lang_code'] ) ); ?></small>
                    </td>
                    <td>
                        <div class="transleti-progress-bar">
                            <div class="transleti-progress-fill" style="width: <?php echo esc_attr( $stat['percentage'] ); ?>%"></div>
                            <span class="transleti-progress-label"><?php echo esc_html( $stat['percentage'] ); ?>%</span>
                        </div>
                    </td>
                    <td style="text-align: right;"><?php echo esc_html( number_format( $stat['translated'] ) ); ?></td>
                    <td style="text-align: right; color: #f0ad4e;">
                        <?php if ( $stat['machine'] > 0 ) : ?>
                            <span class="transleti-icon" title="<?php esc_attr_e( 'Machine translated', 'transleti-translator' ); ?>">⚙</span><?php echo esc_html( number_format( $stat['machine'] ) ); ?>
                        <?php else : ?>
                            <span style="color: #999;">—</span>
                        <?php endif; ?>
                    </td>
                    <td style="text-align: right; color: #5cb85c;">
                        <?php if ( $stat['human'] > 0 ) : ?>
                            <span class="transleti-icon" title="<?php esc_attr_e( 'Human reviewed', 'transleti-translator' ); ?>">✓</span><?php echo esc_html( number_format( $stat['human'] ) ); ?>
                        <?php else : ?>
                            <span style="color: #999;">—</span>
                        <?php endif; ?>
                    </td>
                    <td style="text-align: right;"><?php echo esc_html( number_format( $stat['total'] ) ); ?></td>
                </tr>
                <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>

        <h3 style="margin-top: 30px;"><?php esc_html_e( 'Batch Translation Status', 'transleti-translator' ); ?></h3>
        <table style="width: 100%; border-collapse: collapse;">
            <tr>
                <th style="width: 180px;"><?php esc_html_e( 'Status', 'transleti-translator' ); ?>:</th>
                <td>
                    <?php
                    $status = $progress['status'] ?? 'idle';
                    $status_class = $status === 'running' ? 'transleti-status-running' : ( $status === 'error' ? 'transleti-status-error' : 'transleti-status-' . $status );
                    printf(
                        '<span class="transleti-status %s">%s</span>',
                        esc_attr( $status_class ),
                        esc_html( $status_labels[ $status ] ?? ucfirst( $status ) )
                    );
                    if ( $status === 'running' ) {
                        echo ' <span class="transleti-status-hint">' . esc_html__( 'Running continuously in the background.', 'transleti-translator' ) . '</span>';
                    }
                    ?>
                </td>
            </tr>
            <tr>
                <th><?php esc_html_e( 'Posts to translate', 'transleti-translator' ); ?>:</th>
                <td><?php echo esc_html( number_format( $total_posts ) ); ?> (<?php echo esc_html( implode( ', ', $types ) ); ?>)</td>
            </tr>
            <tr>
                <th><?php esc_html_e( 'Posts translated', 'transleti-translator' ); ?>:</th>
                <td><?php echo esc_html( number_format( $progress['posts_translated'] ?? 0 ) ); ?></td>
            </tr>
            <tr>
                <th><?php esc_html_e( 'Strings translated', 'transleti-translator' ); ?>:</th>
                <td><?php echo esc_html( number_format( $progress['strings_translated'] ?? 0 ) ); ?></td>
            </tr>
            <?php if ( ! empty( $progress['started_at'] ) ) : ?>
            <tr>
                <th><?php esc_html_e( 'Started at', 'transleti-translator' ); ?>:</th>
                <td><?php echo esc_html( date_i18n( 'Y-m-d H:i:s', $progress['started_at'] ) ); ?></td>
            </tr>
            <?php endif; ?>
            <?php if ( ! empty( $progress['last_run'] ) ) : ?>
            <tr>
                <th><?php esc_html_e( 'Last run', 'transleti-translator' ); ?>:</th>
                <td><?php echo esc_html( date_i18n( 'Y-m-d H:i:s', $progress['last_run'] ) ); ?></td>
            </tr>
            <?php endif; ?>
        </table>

        <?php
    }
}
