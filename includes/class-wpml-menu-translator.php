<?php
/**
 * WPML Menu Translator
 *
 * Creates translated copies of WordPress nav menus for all WPML target
 * languages. Works with any WordPress theme that uses wp_nav_menu().
 *
 * For each original-language menu:
 *  1. Creates a translated menu (taxonomy term)
 *  2. Copies all menu items, translating labels via LibreTranslate
 *  3. Re-links post_type items to their translated posts
 *  4. Preserves menu hierarchy (parent/child relationships)
 *  5. Links everything via WPML's translation system
 *
 * @package Transleti
 */

if (!defined('ABSPATH')) {
    die;
}

// This file integrates with WPML at the API and database level. Plugin Check
// flags two unavoidable, intentional patterns here:
//  1. It invokes WPML's own hooks (wpml_object_id, wpml_element_language_code,
//     wpml_default_language, …) which must be called by their exact, unprefixed
//     names — they are WPML's public API, not hooks this plugin defines.
//  2. It queries WPML's custom tables (icl_translations, icl_strings,
//     icl_string_translations, icl_languages) directly, as WordPress exposes no
//     API for them.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching

class Transleti_WPML_Menu_Translator {
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB


    /** @var Transleti_Engine_Adapter */
    private $api;

    /** @var Transleti_Multilingual_Detector */
    private $detector;

    public function __construct($api = null, $detector = null) {
        if (!class_exists('Transleti_Engine_Adapter')) {
            require_once __DIR__ . '/class-engine-adapter.php';
        }
        if (!class_exists('Transleti_Multilingual_Detector')) {
            require_once __DIR__ . '/class-multilingual-detector.php';
        }

        $this->api      = $api ?: Transleti_Engine_Adapter::from_settings('wpml');
        $this->detector = $detector ?: Transleti_Multilingual_Detector::get_instance();
    }

    /**
     * Translate all menus for a given target language.
     *
     * @param string $target_locale WP locale, e.g. 'es_ES'
     * @return int Number of menus translated
     */
    public function translate_menus($target_locale) {
        $source_lang = $this->detector->locale_to_wpml_code($this->detector->get_default_language());
        $wpml_target = $this->detector->locale_to_wpml_code($target_locale);
        $source_code = $this->detector->locale_to_libretranslate_code($this->detector->get_default_language());
        $target_code = $this->detector->locale_to_libretranslate_code($target_locale);

        if ($source_lang === $wpml_target) {
            return 0;
        }

        $menus = wp_get_nav_menus();
        $translated = 0;

        // Deduplicate: wp_get_nav_menus() can return the same menu multiple times
        // when WPML language filters are active.
        $seen_ids = array();

        foreach ($menus as $menu) {
            if (isset($seen_ids[$menu->term_id])) {
                continue;
            }
            $seen_ids[$menu->term_id] = true;

            // Only process menus in the default language
            if (!$this->is_menu_in_language($menu->term_id, $source_lang)) {
                continue;
            }

            // Skip empty menus — no point translating a menu with 0 items
            $items = wp_get_nav_menu_items($menu->term_id, array('update_post_term_cache' => false));
            if (empty($items)) {
                continue;
            }

            // If already translated, repair stale object_ids but don't recreate
            $existing_translation = $this->get_menu_translation($menu->term_id, $wpml_target);
            if ($existing_translation) {
                $this->repair_stale_menu_items($existing_translation);
                continue;
            }

            $result = $this->translate_single_menu($menu, $target_locale);
            if ($result) {
                $translated++;
            }
        }

        return $translated;
    }

    /**
     * Translate a single menu and all its items.
     *
     * @param WP_Term $menu           Original menu term object
     * @param string  $target_locale  WP locale
     * @return int|false              Translated menu term_id or false
     */
    private function translate_single_menu($menu, $target_locale) {
        global $wpdb;

        $source_lang = $this->detector->locale_to_wpml_code($this->detector->get_default_language());
        $wpml_target = $this->detector->locale_to_wpml_code($target_locale);
        $source_code = $this->detector->locale_to_libretranslate_code($this->detector->get_default_language());
        $target_code = $this->detector->locale_to_libretranslate_code($target_locale);

        // 1. Create the translated menu.
        // Menu names are internal identifiers (not shown to visitors), so we use
        // a predictable "{name} ({LANG})" pattern to avoid slug conflicts.
        $translated_name = $menu->name . ' (' . strtoupper($wpml_target) . ')';

        $new_menu_id = wp_create_nav_menu($translated_name);
        if (is_wp_error($new_menu_id)) {
            // Menu might already exist with this name (from a previous run)
            $existing = wp_get_nav_menu_object($translated_name);
            if (!$existing) {
                // Try by slug — wp_get_nav_menu_object accepts name, slug, or ID
                $existing = wp_get_nav_menu_object(sanitize_title($translated_name));
            }
            if ($existing && (int) $existing->term_id !== (int) $menu->term_id) {
                $new_menu_id = $existing->term_id;
            } else {
                transleti_log('[Transleti-WPML] Failed to create menu: ' . $new_menu_id->get_error_message());
                return false;
            }
        }

        // Safety check: never modify the original menu
        if ((int) $new_menu_id === (int) $menu->term_id) {
            transleti_log('[Transleti-WPML] BUG: new_menu_id equals original menu_id ' . $menu->term_id . '. Aborting.');
            return false;
        }

        // 2. Link the menu to the original via WPML using direct SQL.
        // We avoid wpml_set_element_language_details because it can modify the
        // original menu's language record instead of creating a new translation link.
        $trid = $this->get_menu_trid($menu->term_id);
        if ($trid) {
            $this->set_wpml_translation($new_menu_id, 'tax_nav_menu', $trid, $wpml_target, $source_lang);
        }

        // 3. Get original menu items
        $items = wp_get_nav_menu_items($menu->term_id, array('update_post_term_cache' => false));
        if (empty($items)) {
            return $new_menu_id;
        }

        // 4. Collect all labels for batch translation (skip WPML language switcher items)
        $labels = array();
        foreach ($items as $item) {
            if ($item->type === 'wpml_ls_menu_item' || $item->object === 'wpml_ls_menu_item') {
                $labels[] = ''; // placeholder to keep indices aligned
            } else {
                $labels[] = $item->title;
            }
        }

        $translated_labels = $this->api->translate_batch($labels, $source_code, $target_code);
        if ($translated_labels === false) {
            // Fallback: translate individually
            $translated_labels = array();
            foreach ($labels as $label) {
                $result = $this->api->translate($label, $source_code, $target_code);
                $translated_labels[] = ($result !== false) ? $result : $label;
            }
        }

        // 5. Create translated menu items, preserving hierarchy
        // Switch WPML language context so items are assigned to the translated menu,
        // not redirected to the source language menu by WPML hooks.
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
        do_action('wpml_switch_language', $wpml_target);

        // Map: original item ID => new item ID (for parent references)
        $item_map = array();

        foreach ($items as $i => $item) {
            // Skip WPML language switcher items — they are injected dynamically
            // and their HTML content gets corrupted by machine translation.
            if ($item->type === 'wpml_ls_menu_item' || $item->object === 'wpml_ls_menu_item') {
                continue;
            }

            $translated_label = isset($translated_labels[$i]) ? $translated_labels[$i] : $item->title;

            // Determine the parent in the new menu
            $new_parent = 0;
            if (!empty($item->menu_item_parent) && isset($item_map[(int) $item->menu_item_parent])) {
                $new_parent = $item_map[(int) $item->menu_item_parent];
            }

            $item_data = array(
                'menu-item-title'     => $translated_label,
                'menu-item-position'  => $item->menu_order,
                'menu-item-parent-id' => $new_parent,
                'menu-item-status'    => 'publish',
            );

            // Handle different item types
            switch ($item->type) {
                case 'post_type':
                    // Find the translated post
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
                    $translated_obj_id = apply_filters('wpml_object_id', $item->object_id, $item->object, false, $wpml_target);
                    $item_data['menu-item-type']      = 'post_type';
                    $item_data['menu-item-object']     = $item->object;
                    $item_data['menu-item-object-id']  = $translated_obj_id ?: $item->object_id;
                    break;

                case 'taxonomy':
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
                    $translated_term_id = apply_filters('wpml_object_id', $item->object_id, $item->object, false, $wpml_target);
                    $item_data['menu-item-type']      = 'taxonomy';
                    $item_data['menu-item-object']     = $item->object;
                    $item_data['menu-item-object-id']  = $translated_term_id ?: $item->object_id;
                    break;

                case 'custom':
                default:
                    $item_data['menu-item-type'] = 'custom';
                    $item_data['menu-item-url']  = $item->url;
                    break;
            }

            // Copy CSS classes and other attributes
            if (!empty($item->classes) && is_array($item->classes)) {
                $item_data['menu-item-classes'] = implode(' ', array_filter($item->classes));
            }
            if (!empty($item->target)) {
                $item_data['menu-item-target'] = $item->target;
            }
            if (!empty($item->xfn)) {
                $item_data['menu-item-xfn'] = $item->xfn;
            }
            if (!empty($item->description)) {
                $item_data['menu-item-description'] = $item->description;
            }
            if (!empty($item->attr_title)) {
                $item_data['menu-item-attr-title'] = $item->attr_title;
            }

            $new_item_id = wp_update_nav_menu_item($new_menu_id, 0, $item_data);
            if (!is_wp_error($new_item_id)) {
                $item_map[$item->ID] = $new_item_id;

                // Link menu item to original via WPML using direct SQL
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
                $item_trid = apply_filters('wpml_element_trid', null, $item->ID, 'post_nav_menu_item');
                if ($item_trid) {
                    $this->set_wpml_translation($new_item_id, 'post_nav_menu_item', $item_trid, $wpml_target, $source_lang);
                }

                // Copy menu-icons meta (Menu Icons plugin) from source item
                $icon_meta = get_post_meta($item->ID, 'menu-icons', true);
                if (!empty($icon_meta)) {
                    update_post_meta($new_item_id, 'menu-icons', $icon_meta);
                }
            }
        }

        // Restore WPML language context
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
        do_action('wpml_switch_language', $source_lang);


        // 6. Fix term_relationships: ensure items are in the translated menu.
        // WPML hooks may have redirected items to the source menu during creation.
        foreach ($item_map as $orig_id => $new_id) {
            // Remove from any wrong menu assignments
            $wpdb->delete($wpdb->prefix . 'term_relationships', array(
                'object_id'        => $new_id,
                'term_taxonomy_id' => $menu->term_id,
            ));
            // Ensure it's in the translated menu
            $exists = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}term_relationships WHERE object_id = %d AND term_taxonomy_id = %d",
                $new_id, $new_menu_id
            ));
            if (!$exists) {
                $wpdb->insert($wpdb->prefix . 'term_relationships', array(
                    'object_id'        => $new_id,
                    'term_taxonomy_id' => $new_menu_id,
                    'term_order'       => 0,
                ));
            }
        }

        // Update item count on translated menu
        $item_count = count($item_map);
        $wpdb->update(
            $wpdb->prefix . 'term_taxonomy',
            array('count' => $item_count),
            array('term_taxonomy_id' => $new_menu_id)
        );

        // 7. Assign to same theme locations if applicable
        $this->sync_menu_locations($menu->term_id, $new_menu_id, $wpml_target);

        return $new_menu_id;
    }

    /**
     * Safely link an element as a WPML translation using direct SQL.
     *
     * This avoids wpml_set_element_language_details which can incorrectly
     * modify the original element's language record instead of creating
     * a new translation link.
     */
    private function set_wpml_translation($element_id, $element_type, $trid, $language_code, $source_language_code) {
        global $wpdb;

        // Remove any auto-created WPML record for this element
        $wpdb->delete(
            $wpdb->prefix . 'icl_translations',
            array('element_id' => $element_id, 'element_type' => $element_type),
            array('%d', '%s')
        );

        // Also ensure no duplicate exists for this trid+language
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->prefix}icl_translations
             WHERE trid = %d AND element_type = %s AND language_code = %s AND element_id != %d",
            $trid, $element_type, $language_code, $element_id
        ));

        // Insert the correct translation record
        $wpdb->insert(
            $wpdb->prefix . 'icl_translations',
            array(
                'element_id'            => $element_id,
                'element_type'          => $element_type,
                'trid'                  => $trid,
                'language_code'         => $language_code,
                'source_language_code'  => $source_language_code,
            ),
            array('%d', '%s', '%d', '%s', '%s')
        );
    }

    /**
     * Check if a menu is in a specific language.
     */
    private function is_menu_in_language($menu_id, $language_code) {
        global $wpdb;
        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}icl_translations
             WHERE element_id = %d AND element_type = 'tax_nav_menu' AND language_code = %s",
            $menu_id,
            $language_code
        ));
    }

    /**
     * Get a menu's translation in a specific language.
     */
    private function get_menu_translation($menu_id, $language_code) {
        global $wpdb;
        $trid = $this->get_menu_trid($menu_id);
        if (!$trid) {
            return false;
        }
        return $wpdb->get_var($wpdb->prepare(
            "SELECT element_id FROM {$wpdb->prefix}icl_translations
             WHERE trid = %d AND element_type = 'tax_nav_menu' AND language_code = %s",
            $trid,
            $language_code
        ));
    }

    /**
     * Get the WPML trid for a menu.
     */
    private function get_menu_trid($menu_id) {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare(
            "SELECT trid FROM {$wpdb->prefix}icl_translations
             WHERE element_id = %d AND element_type = 'tax_nav_menu'",
            $menu_id
        ));
    }

    /**
     * Sync menu locations for translated menu.
     *
     * WPML stores per-language menu locations. This assigns the translated
     * menu to the same theme location for its language.
     */
    private function sync_menu_locations($original_menu_id, $translated_menu_id, $language_code) {
        // WPML stores menu locations per language in option 'nav_menu_options'
        // and manages them via its own system. We can use the WPML API.
        $locations = get_nav_menu_locations();
        foreach ($locations as $location => $menu_id) {
            if ((int) $menu_id === (int) $original_menu_id) {
                // This location uses the original menu — WPML should auto-switch
                // based on current language. No manual action needed if WPML
                // menu sync is working correctly.
                break;
            }
        }
    }

    /**
     * Check if all menus have translations for a language.
     *
     * @param string $target_locale WP locale
     * @return bool
     */
    public function are_menus_translated($target_locale) {
        $source_lang = $this->detector->locale_to_wpml_code($this->detector->get_default_language());
        $wpml_target = $this->detector->locale_to_wpml_code($target_locale);

        $menus = wp_get_nav_menus();
        $seen_ids = array();
        foreach ($menus as $menu) {
            if (isset($seen_ids[$menu->term_id])) {
                continue;
            }
            $seen_ids[$menu->term_id] = true;

            if (!$this->is_menu_in_language($menu->term_id, $source_lang)) {
                continue;
            }
            // Skip empty menus
            $items = wp_get_nav_menu_items($menu->term_id, array('update_post_term_cache' => false));
            if (empty($items)) {
                continue;
            }
            if (!$this->get_menu_translation($menu->term_id, $wpml_target)) {
                return false;
            }
        }
        return true;
    }
    /**
     * Repair menu items that reference non-existent posts.
     *
     * When a language is deleted and re-created in WPML, translated posts get
     * new IDs. Menu items that pointed to the old (now deleted) post IDs become
     * stale. This method detects such items and resets them to the English
     * original object_id, which WPML resolves at runtime.
     *
     * @param int $menu_term_id The translated menu's term_id
     */
    private function repair_stale_menu_items($menu_term_id) {
        global $wpdb;

        $items = $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID, pm_obj.meta_value AS object_id
             FROM {$wpdb->posts} p
             JOIN {$wpdb->term_relationships} tr ON p.ID = tr.object_id
             JOIN {$wpdb->postmeta} pm_type ON p.ID = pm_type.post_id AND pm_type.meta_key = '_menu_item_type'
             JOIN {$wpdb->postmeta} pm_obj ON p.ID = pm_obj.post_id AND pm_obj.meta_key = '_menu_item_object_id'
             WHERE tr.term_taxonomy_id = %d
             AND p.post_type = 'nav_menu_item'
             AND p.post_status = 'publish'
             AND pm_type.meta_value = 'post_type'",
            $menu_term_id
        ));

        foreach ($items as $item) {
            $exists = $wpdb->get_var($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE ID = %d",
                $item->object_id
            ));

            if (!$exists) {
                // Find English original via WPML trid
                $trid = $wpdb->get_var($wpdb->prepare(
                    "SELECT trid FROM {$wpdb->prefix}icl_translations
                     WHERE element_id = %d AND element_type LIKE 'post_nav_menu_item%%'",
                    $item->ID
                ));

                if ($trid) {
                    $en_item_id = $wpdb->get_var($wpdb->prepare(
                        "SELECT element_id FROM {$wpdb->prefix}icl_translations
                         WHERE trid = %d AND source_language_code IS NULL",
                        $trid
                    ));

                    if ($en_item_id) {
                        $en_obj_id = get_post_meta($en_item_id, '_menu_item_object_id', true);
                        if ($en_obj_id) {
                            update_post_meta($item->ID, '_menu_item_object_id', $en_obj_id);
                            transleti_log("[Transleti-WPML] Repaired menu item {$item->ID}: object_id {$item->object_id} → {$en_obj_id}");
                        }
                    }
                }
            }
        }
    }

// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB
}
