<?php
/**
 * Plugin Name: Transleti Translator – Multilingual & Automatic Translation
 * Description: Free multilingual WordPress plugin — translate manually for free, or unlock unlimited automatic translation with a 7-day free trial (no card required).
 * Version: 1.9.36
 * Author: Transleti
 * Author URI: https://transleti.com
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: transleti-translator
 * Domain Path: /languages
 * Requires at least: 6.0
 * Tested up to: 7.0
 * Requires PHP: 8.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Plugin constants
define( 'TRANSLETI_VERSION', '1.9.36' );
define( 'TRANSLETI_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'TRANSLETI_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'TRANSLETI_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
define( 'TRANSLETI_PLUGIN_FILE', __FILE__ );

// Autoloader
spl_autoload_register( function ( $class ) {
    $prefix = 'Transleti_';
    if ( strpos( $class, $prefix ) !== 0 ) {
        return;
    }

    // Convert class name to file name: Transleti_Translation_Render → class-translation-render.php
    $relative_class = substr( $class, strlen( $prefix ) );
    $file_name = 'class-' . strtolower( str_replace( '_', '-', $relative_class ) ) . '.php';
    $file_path = TRANSLETI_PLUGIN_DIR . 'includes/' . $file_name;

    if ( file_exists( $file_path ) ) {
        require_once $file_path;
    }
} );

// Activation hook
register_activation_hook( __FILE__, function () {
    require_once TRANSLETI_PLUGIN_DIR . 'includes/class-activator.php';
    Transleti_Activator::activate();

    require_once TRANSLETI_PLUGIN_DIR . 'includes/class-user-roles.php';
    Transleti_User_Roles::activate();

    // Enable external cron by default and register
    $settings = get_option( 'transleti_settings', [] );
    if ( ! isset( $settings['external_cron_enabled'] ) ) {
        $settings['external_cron_enabled'] = 1;
        update_option( 'transleti_settings', $settings );
    }
    if ( ! empty( $settings['external_cron_enabled'] ) && ! get_option( 'transleti_cron_token' ) ) {
        require_once TRANSLETI_PLUGIN_DIR . 'includes/class-batch-translator.php';
        $batch = new Transleti_Batch_Translator( $settings );
        $batch->register_hooks();
        $batch->register_cron_service();
    }
} );

// Deactivation hook
register_deactivation_hook( __FILE__, function () {
    require_once TRANSLETI_PLUGIN_DIR . 'includes/class-user-roles.php';
    Transleti_User_Roles::deactivate();

    // Unregister from external cron service
    $settings = get_option( 'transleti_settings', [] );
    require_once TRANSLETI_PLUGIN_DIR . 'includes/class-batch-translator.php';
    $batch = new Transleti_Batch_Translator( $settings );
    $batch->unregister_cron_service();

    // Clear scheduled events
    wp_clear_scheduled_hook( 'transleti_batch_translate' );
    wp_clear_scheduled_hook( 'transleti_weekly_digest' );
    flush_rewrite_rules();
} );

// Initialize plugin.
add_action( 'plugins_loaded', function () {
    Transleti_Core::get_instance();
}, 1 );

// Load deploy + l10n tools in admin (dev only — deploy/ is excluded from SVN).
if ( is_admin() ) {
    if ( file_exists( TRANSLETI_PLUGIN_DIR . 'deploy/class-deploy-tool.php' ) ) {
        require_once TRANSLETI_PLUGIN_DIR . 'deploy/class-deploy-tool.php';
    }
    if ( file_exists( TRANSLETI_PLUGIN_DIR . 'deploy/class-l10n-tool.php' ) ) {
        require_once TRANSLETI_PLUGIN_DIR . 'deploy/class-l10n-tool.php';
    }
}
