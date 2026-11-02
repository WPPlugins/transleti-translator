<?php
/**
 * Plugin Name: Transleti Translator – Multilingual & Automatic Translation
 * Description: Free multilingual WordPress plugin — translate manually for free, or unlock unlimited automatic translation with a flat-rate API (14-day money-back guarantee). Works standalone or as a translation engine behind WPML, Polylang and TranslatePress.
 * Version: 1.9.54
 * Author: Transleti
 * Author URI: https://transleti.com
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: transleti-translator
 * Domain Path: /languages
 * Requires at least: 6.0
 * Tested up to: 7.1
 * Requires PHP: 8.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Plugin constants
define( 'TRANSLETI_VERSION', '1.9.54' );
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

// Our own crawler identifies itself with a header (see Transleti_Crawl_Auth).
Transleti_Crawl_Auth::boot();

/**
 * Lightweight debug logger used by the WPML connector-mode classes.
 * No-op unless WP_DEBUG is on. Guarded so it never collides with the legacy
 * connector plugin if both are ever present.
 */
if ( ! function_exists( 'transleti_log' ) ) {
    function transleti_log( $message ) {
        if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
            error_log( is_scalar( $message ) ? (string) $message : wp_json_encode( $message ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
    }
}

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

// Load deploy + l10n tools in admin — DEV ENVIRONMENTS ONLY.
//
// Two independent guards so end users never see the deploy tool (it registers
// an admin page + AJAX handlers that run SVN/shell commands on the server):
//   1) TRANSLETI_DEV must be defined & true in wp-config.php (our machines only);
//   2) the deploy/ folder must physically exist (it is excluded from the SVN
//      build, so it is absent on every WordPress.org install).
// Either guard alone stops the tool from loading, so even an accidental ship of
// deploy/ stays inert on a normal install that has no TRANSLETI_DEV constant.
if ( is_admin() && defined( 'TRANSLETI_DEV' ) && TRANSLETI_DEV ) {
    if ( file_exists( TRANSLETI_PLUGIN_DIR . 'deploy/class-deploy-tool.php' ) ) {
        require_once TRANSLETI_PLUGIN_DIR . 'deploy/class-deploy-tool.php';
    }
    if ( file_exists( TRANSLETI_PLUGIN_DIR . 'deploy/class-l10n-tool.php' ) ) {
        require_once TRANSLETI_PLUGIN_DIR . 'deploy/class-l10n-tool.php';
    }
}
