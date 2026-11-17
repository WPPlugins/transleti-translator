<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Navigation menu translation — translates menu item labels and URLs per language.
 * Uses the same dictionary tables as regular page content.
 */
class Transleti_Menu_Translator {

    private array $settings;

    public function __construct( array $settings ) {
        $this->settings = $settings;
    }

    /**
     * Register hooks.
     */
    public function register_hooks(): void {
        // Translate menu items on frontend
        add_filter( 'wp_nav_menu_objects', [ $this, 'translate_menu_items' ], 10, 2 );

        // Expand the "Language Switcher" placeholder menu item into one item per language.
        // Runs AFTER translation (priority 20) so generated language labels keep their native form.
        add_filter( 'wp_nav_menu_objects', [ $this, 'expand_language_switcher_items' ], 20, 2 );

        // Translate menu item URLs (language prefix)
        add_filter( 'nav_menu_link_attributes', [ $this, 'translate_menu_link' ], 10, 4 );

        // Admin: register the "Language Switcher" meta box on Appearance > Menus.
        // Must use `load-nav-menus.php` (not `admin_head-...`) so the meta box
        // is registered before WordPress renders the column.
        add_action( 'load-nav-menus.php', [ $this, 'register_admin_metabox' ] );

        // Make the meta box visible by default (WP hides new ones in Screen Options).
        add_filter( 'hidden_meta_boxes', [ $this, 'unhide_admin_metabox' ], 10, 2 );
    }

    /**
     * Register the meta box that lets admins drop a language switcher into a nav menu.
     */
    public function register_admin_metabox(): void {
        add_meta_box(
            'transleti-language-switcher-box',
            __( 'Language Switcher', 'transleti-translator' ),
            [ $this, 'render_admin_metabox' ],
            'nav-menus',
            'side',
            'default'
        );
    }

    /**
     * Remove our meta box from the per-user hidden list on the nav-menus screen
     * so it appears in the left column the first time a user visits.
     */
    public function unhide_admin_metabox( array $hidden, $screen ): array {
        if ( isset( $screen->id ) && $screen->id === 'nav-menus' ) {
            $hidden = array_values( array_diff( $hidden, [ 'transleti-language-switcher-box' ] ) );
        }
        return $hidden;
    }

    /**
     * Render the meta box content. Mirrors WP's "Custom Links" pattern so the
     * standard nav-menu.js handler picks up the submit button automatically.
     */
    public function render_admin_metabox(): void {
        global $nav_menu_selected_id;
        $title = __( 'Language Switcher', 'transleti-translator' );
        ?>
        <div id="posttype-transleti-lang-switcher" class="posttypediv">
            <div id="tabs-panel-transleti-lang-switcher-all" class="tabs-panel tabs-panel-view-all tabs-panel-active">
                <ul id="transleti-lang-switcher-checklist" class="categorychecklist form-no-clear">
                    <li>
                        <label class="menu-item-title">
                            <input type="checkbox" class="menu-item-checkbox" name="menu-item[-1][menu-item-object-id]" value="-1"> <?php echo esc_html( $title ); ?>
                        </label>
                        <input type="hidden" class="menu-item-type" name="menu-item[-1][menu-item-type]" value="custom">
                        <input type="hidden" class="menu-item-title" name="menu-item[-1][menu-item-title]" value="<?php echo esc_attr( $title ); ?>">
                        <input type="hidden" class="menu-item-url" name="menu-item[-1][menu-item-url]" value="#transleti-languages">
                        <input type="hidden" class="menu-item-classes" name="menu-item[-1][menu-item-classes]" value="transleti-lang-switcher">
                    </li>
                </ul>
            </div>
            <p class="description"><?php esc_html_e( 'On the frontend this item expands into one entry per published language, using the style configured in the Language Switcher tab.', 'transleti-translator' ); ?></p>
            <p class="button-controls wp-clearfix">
                <span class="add-to-menu">
                    <input type="submit" <?php disabled( $nav_menu_selected_id, 0 ); ?> class="button submit-add-to-menu right" value="<?php esc_attr_e( 'Add to Menu', 'transleti-translator' ); ?>" name="add-post-type-menu-item" id="submit-posttype-transleti-lang-switcher">
                    <span class="spinner"></span>
                </span>
            </p>
        </div>
        <?php
    }

    /**
     * Replace placeholder menu items (URL `#transleti-languages`) with one item per
     * published language. The placeholder becomes the parent (current language),
     * and the other languages render as siblings/children.
     */
    public function expand_language_switcher_items( array $items, object $args ): array {
        if ( empty( $items ) ) {
            return $items;
        }

        // Detect placeholder items first; bail early if none.
        $placeholder_keys = [];
        foreach ( $items as $key => $item ) {
            if ( $this->is_lang_switcher_placeholder( $item ) ) {
                $placeholder_keys[] = $key;
            }
        }
        if ( empty( $placeholder_keys ) ) {
            return $items;
        }

        $core          = Transleti_Core::get_instance();
        $languages_obj = $core->get_component( 'languages' );
        $url_converter = $core->get_component( 'url_converter' );
        if ( ! $languages_obj || ! $url_converter ) {
            return $items;
        }

        global $transleti_current_language;
        $default   = $this->settings['default_language'] ?? 'en_US';
        $current   = ! empty( $transleti_current_language ) ? $transleti_current_language : $default;
        $published = $this->settings['publish_languages'] ?? $this->settings['translation_languages'] ?? [];
        if ( ! in_array( $default, $published, true ) ) {
            array_unshift( $published, $default );
        }
        if ( empty( $published ) ) {
            return $items;
        }

        $style = $this->settings['menu_style'] ?? 'flags-full-names';

        // Generate fresh IDs for synthetic child items, well above any existing ID.
        $max_id = 0;
        foreach ( $items as $i ) {
            $max_id = max( $max_id, (int) $i->ID );
        }
        $next_id = $max_id + 1000;

        $new_items = [];
        foreach ( $items as $key => $item ) {
            if ( ! in_array( $key, $placeholder_keys, true ) ) {
                $new_items[] = $item;
                continue;
            }

            // Convert the placeholder into the current-language parent item.
            $parent_id     = (int) $item->ID;
            $current_names = $languages_obj->get_language_names( $current );
            $current_flag  = $languages_obj->get_flag_emoji( $current );
            $item->title   = $this->format_language_label( $current, $current_names, $current_flag, $style );
            $item->url     = '#';
            $item->classes = is_array( $item->classes ) ? $item->classes : [];
            if ( ! in_array( 'transleti-lang-switcher-current', $item->classes, true ) ) {
                $item->classes[] = 'transleti-lang-switcher-current';
            }
            // WordPress adds `menu-item-has-children` before this filter runs,
            // so the placeholder — which had no children then — never got it.
            // Themes such as Neve build the dropdown (and its arrow) from that
            // class; without it the other languages were laid out as plain
            // items next to or below the current one.
            if ( count( array_diff( $published, [ $current ] ) ) > 0
                && ! in_array( 'menu-item-has-children', $item->classes, true ) ) {
                $item->classes[] = 'menu-item-has-children';
            }
            $new_items[] = $item;
            $child_order = (int) $item->menu_order;

            // Append one child per other published language.
            foreach ( $published as $lang ) {
                if ( $lang === $current ) {
                    continue;
                }
                $names = $languages_obj->get_language_names( $lang );
                $flag  = $languages_obj->get_flag_emoji( $lang );
                $url   = Transleti_Language_Detection::switcher_url( $url_converter->get_url_for_language( $lang ), $lang, $this->settings );

                $child                   = clone $item;
                $child->ID               = $next_id;
                $child->db_id            = $next_id;
                $child->object_id        = $next_id;
                $child->menu_item_parent = (string) $parent_id;
                $child->menu_order       = ++$child_order;
                $child->title            = $this->format_language_label( $lang, $names, $flag, $style );
                $child->url              = $url;
                $child->attr_title       = $names['native_name'] ?? $lang;
                $child->transleti_lang   = $lang;
                $child->classes          = [ 'menu-item', 'menu-item-type-custom', 'menu-item-object-custom', 'transleti-lang-switcher-item' ];
                $child->current          = false;
                $child->current_item_ancestor = false;
                $child->current_item_parent   = false;

                $new_items[] = $child;
                $next_id++;
            }
        }

        return $new_items;
    }

    /**
     * Detect a placeholder added via the meta box.
     */
    private function is_lang_switcher_placeholder( object $item ): bool {
        if ( isset( $item->url ) && $item->url === '#transleti-languages' ) {
            return true;
        }
        if ( ! empty( $item->classes ) && is_array( $item->classes ) && in_array( 'transleti-lang-switcher', $item->classes, true ) ) {
            return true;
        }
        return false;
    }

    /**
     * Format a language label according to the configured menu style.
     */
    private function format_language_label( string $lang, ?array $names, string $flag, string $style ): string {
        $native = $names['native_name'] ?? $names['english_name'] ?? $lang;
        $iso    = strtoupper( substr( $names['iso'] ?? $lang, 0, 2 ) );

        return match ( $style ) {
            'flags-full-names'  => trim( $flag . ' ' . $native ),
            'flags-short-names' => trim( $flag . ' ' . $iso ),
            'full-names'        => $native,
            'short-names'       => $iso,
            'flags-only'        => $flag,
            default             => trim( $flag . ' ' . $native ),
        };
    }

    /**
     * Translate menu item labels via LibreTranslate.
     *
     * @param array $items Menu items
     * @param object $args Menu arguments
     */
    public function translate_menu_items( array $items, object $args ): array {
        global $transleti_current_language;

        if ( empty( $transleti_current_language ) || $transleti_current_language === $this->settings['default_language'] ) {
            return $items;
        }

        if ( empty( $items ) ) {
            return $items;
        }

        // In editor preview mode, return the source titles unchanged so the
        // output-buffer renderer can mark them with data-transleti-translate-id
        // and replace via the dictionary. Pre-translating here would leave the
        // menu's <a> text in the target language, where is_translatable_string()
        // rejects scripts outside the Latin/Cyrillic/Arabic/CJK ranges (Hebrew,
        // Greek, Hindi, Thai…), so no marker would be added and the visual
        // editor couldn't see the menu items at all.
        if ( class_exists( 'Transleti_Translation_Editor' ) && Transleti_Translation_Editor::is_preview_mode() ) {
            return $items;
        }

        $core  = Transleti_Core::get_instance();
        $query = $core->get_component( 'query' );
        $mt    = $core->get_component( 'machine_translator' );
        $languages = $core->get_component( 'languages' );
        $iso   = $languages->get_iso_code( $transleti_current_language );

        // Collect all menu item titles for batch translation.
        // Skip titles that contain HTML — LibreTranslate corrupts complex
        // HTML (e.g. WooCommerce Multi-Currency items embed <span> flag icons
        // in $item->title, which LT returns as 256 "#" chars). The output
        // buffer's DOM text-node pass picks up plain-text labels inside those
        // items safely.
        $titles = [];
        foreach ( $items as $key => $item ) {
            $title = trim( $item->title );
            if ( $title === '' || is_numeric( $title ) ) {
                continue;
            }
            if ( strpos( $title, '<' ) !== false || strpos( $title, '>' ) !== false ) {
                continue;
            }
            $titles[ $key ] = $title;
        }

        if ( empty( $titles ) ) {
            return $items;
        }

        // Look up existing translations
        $query->ensure_table( $iso );
        $existing = $query->get_existing_translations( array_values( $titles ), $iso );

        // Collect untranslated
        $untranslated = [];
        foreach ( $titles as $key => $title ) {
            if ( ! isset( $existing[ $title ] ) || empty( $existing[ $title ]->translated ) ) {
                $untranslated[ $key ] = $title;
            }
        }

        // Machine translate untranslated titles
        $new_translations = [];
        if ( ! empty( $untranslated ) && $mt && $mt->is_available() ) {
            $new_translations = $mt->translate(
                $untranslated,
                $transleti_current_language,
                $this->settings['default_language']
            );

            // Save to DB. Look up existing rows by original (any status) so we
            // UPDATE instead of inserting duplicates when the row was previously
            // registered (e.g. NOT_TRANSLATED placeholder from the render path).
            if ( ! empty( $new_translations ) ) {
                $existing_ids = $query->get_string_ids( array_keys( $new_translations ), $iso );
                $entries = [];
                foreach ( $new_translations as $original => $translated ) {
                    $entries[] = [
                        'id'          => $existing_ids[ $original ]->id ?? null,
                        'original'    => $original,
                        'translated'  => $translated,
                        'status'      => Transleti_Query::MACHINE_TRANSLATED,
                        'original_id' => null,
                    ];
                }
                $query->insert_or_update_translations( $entries, $iso );
            }
        }

        // Apply translations to menu items
        foreach ( $titles as $key => $title ) {
            $translated = null;

            if ( isset( $existing[ $title ] ) && ! empty( $existing[ $title ]->translated ) ) {
                $translated = $existing[ $title ]->translated;
            } elseif ( isset( $new_translations[ $title ] ) ) {
                $translated = $new_translations[ $title ];
            }

            if ( $translated ) {
                $items[ $key ]->title = $translated;

                // Also translate attr_title if it matches the original title
                if ( $items[ $key ]->attr_title === $title ) {
                    $items[ $key ]->attr_title = $translated;
                }
            }
        }

        return $items;
    }

    /**
     * Translate menu item URLs to include language prefix.
     */
    public function translate_menu_link( array $atts, $menu_item, $args, int $depth ): array {
        global $transleti_current_language;

        // Language switcher entries already point at their own language. The
        // one for the default language has no prefix, so adding the current
        // one sent "back to the default language" to the page being read.
        // They are also marked so the page-wide link pass leaves them alone.
        if ( is_object( $menu_item ) && ! empty( $menu_item->transleti_lang ) ) {
            $languages_obj = Transleti_Core::get_instance()->get_component( 'languages' );
            $atts['data-transleti-lang'] = (string) $menu_item->transleti_lang;
            if ( $languages_obj ) {
                $atts['hreflang'] = $languages_obj->get_hreflang_code( (string) $menu_item->transleti_lang );
            }
            return $atts;
        }

        if ( empty( $transleti_current_language ) || $transleti_current_language === $this->settings['default_language'] ) {
            return $atts;
        }

        $href = $atts['href'] ?? '';
        if ( empty( $href ) || $href === '#' ) {
            return $atts;
        }

        // Skip external links
        $url_converter = Transleti_Core::get_instance()->get_component( 'url_converter' );
        if ( $url_converter && $url_converter->is_external_link( $href ) ) {
            return $atts;
        }

        // Skip if already has language prefix
        if ( $url_converter ) {
            $lang_in_url = $url_converter->get_lang_from_url_string( $href );
            if ( $lang_in_url !== null ) {
                return $atts;
            }

            // Add language prefix
            $atts['href'] = $url_converter->get_url_for_language( $transleti_current_language, $href );
        }

        return $atts;
    }
}
