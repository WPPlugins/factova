<?php
/**
 * Plugin Name:          Factova – VeriFactu: AEAT invoices for WooCommerce
 * Plugin URI:           https://wordpress.org/plugins/factova/
 * Description:          Issues VeriFactu invoices (facturas) from WooCommerce with a chained billing record, the tax QR code and automatic submission to the Spanish Tax Agency (AEAT). Block checkout and HPOS compatible.
 * Version:              0.2.10
 * Requires at least:    6.7
 * Requires PHP:         8.2
 * Requires Plugins:     woocommerce
 * Author:               alvaroalon96
 * Author URI:           https://github.com/alvaroalonsoparrondo-a11y
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          factova
 * Domain Path:          /languages
 * WC requires at least: 10.0
 * WC tested up to:      11.3
 *
 * @package Factova
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

define( 'FACTOVA_VERSION', '0.2.10' );
define( 'FACTOVA_API_VERSION', '1.0' );
define( 'FACTOVA_DB_VERSION', '5' );
define( 'FACTOVA_MIN_PHP', '8.2' );
define( 'FACTOVA_MIN_WP', '6.7' );
define( 'FACTOVA_MIN_WC', '10.0' );
define( 'FACTOVA_FILE', __FILE__ );
define( 'FACTOVA_PATH', plugin_dir_path( __FILE__ ) );
define( 'FACTOVA_URL', plugin_dir_url( __FILE__ ) );
define( 'FACTOVA_BASENAME', plugin_basename( __FILE__ ) );

/*
 * PSR-4 autoloader for the Factova\ namespace (src/). Third-party libraries, when there are any,
 * live in vendor-prefixed/ under Factova\Vendor\ (PHP-Scoper) with their own class map.
 */
spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'Factova\\';
		if ( ! str_starts_with( $class_name, $prefix ) || str_starts_with( $class_name, 'Factova\\Vendor\\' ) ) {
			return;
		}
		$relative = substr( $class_name, strlen( $prefix ) );
		$file     = FACTOVA_PATH . 'src/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

if ( is_readable( FACTOVA_PATH . 'vendor-prefixed/autoload.php' ) ) {
	require_once FACTOVA_PATH . 'vendor-prefixed/autoload.php';
}

/**
 * Returns the plugin instance.
 *
 * @since 0.1.0
 *
 * @return \Factova\Plugin
 */
function factova(): \Factova\Plugin {
	return \Factova\Plugin::instance();
}

// Declare compatibility with HPOS (custom order tables) and the Cart & Checkout blocks.
add_action( 'before_woocommerce_init', array( \Factova\Compat\Features::class, 'declare_compatibility' ) );

register_activation_hook( __FILE__, array( \Factova\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \Factova\Plugin::class, 'deactivate' ) );

// Multisite: install on sites created while the plugin is network-active.
add_action( 'wp_initialize_site', array( \Factova\Persistence\Installer::class, 'on_initialize_site' ), 200 );

add_action( 'plugins_loaded', array( \Factova\Plugin::class, 'bootstrap' ), 10 );
