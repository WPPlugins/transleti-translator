<?php
if (!defined('ABSPATH')) die;

class Transleti_Auto_Slug {
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB

    public function __construct() {
        add_action('save_post', array($this, 'maybe_register_slug'), 20, 3);
    }

    public function maybe_register_slug($post_ID, $post, $update) {
        // Only on publish
        if ($post->post_status !== 'publish') return;
        // Only on public post types (filterable)
        $post_types = apply_filters('transleti_auto_slug_post_types',
            get_post_types(array('public' => true), 'names'));
        if (!in_array($post->post_type, $post_types, true)) return;

        global $wpdb;
        $slug = $post->post_name;
        if (empty($slug)) return;

        // Ensure table exists
        $orig_table = $wpdb->prefix . 'trp_slug_originals';
        $exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $orig_table));
        if (!$exists) return;

        $orig_id = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$orig_table} WHERE original = %s", $slug));
        if ($orig_id) return; // already registered

        // Insert original slug row so batch can pick it up
        $wpdb->insert($orig_table, array('original' => $slug));
    }
// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB
}

