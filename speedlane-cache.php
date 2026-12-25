<?php
/**
 * Plugin Name: Speedlane Cache
 * Description: Makes your site load faster by saving ready-made copies of your pages. Also shrinks files, loads images only when needed, and works with Elementor on Apache, LiteSpeed and Nginx.
 * Version: 1.80.39
 * Requires PHP: 7.4
 * Requires at least: 5.8
 * Author: Imagint
 * License: GPL-2.0-or-later
 * Text Domain: speedlane-cache
 * Domain Path: /languages
 */

defined( 'ABSPATH' ) || exit;

define( 'SLC_VERSION', '1.80.39' );
define( 'SLC_FILE', __FILE__ );
define( 'SLC_PATH', plugin_dir_path( __FILE__ ) );
define( 'SLC_CACHE_DIR', WP_CONTENT_DIR . '/cache/speedlane' );
define( 'SLC_PAGES_DIR', SLC_CACHE_DIR . '/pages' );
define( 'SLC_MIN_DIR', SLC_CACHE_DIR . '/min' );
define( 'SLC_FONTS_DIR', SLC_CACHE_DIR . '/fonts' );
define( 'SLC_LOCK_DIR', SLC_CACHE_DIR . '/locks' );
define( 'SLC_CRITICAL_DIR', SLC_CACHE_DIR . '/critical' );
define( 'SLC_UNUSED_DIR', SLC_CACHE_DIR . '/unused' );

if ( is_multisite() ) {
	add_action(
		'admin_notices',
		function () {
			echo '<div class="notice notice-error"><p><strong>Speedlane Cache</strong> does not support multisite yet, so it is inactive.</p></div>';
		}
	);
	return;
}

// Each class is read the first time something uses it, so a visitor's request only loads what it needs.
require_once SLC_PATH . 'includes/class-slc-loader.php';
spl_autoload_register( 'slc_load_class' );
require_once SLC_PATH . 'includes/class-slc-plugin.php'; // Also holds SLC_CLI, which has no file of its own.

register_activation_hook( __FILE__, array( 'SLC_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'SLC_Plugin', 'deactivate' ) );

// Serve a cached copy as early as possible (fallback when .htaccess rules are not active).
SLC_Cache::maybe_serve();

SLC_Plugin::boot();
