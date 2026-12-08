<?php
/**
 * Plugin Name:       Dr Wallet
 * Description:       Batch-based multi-currency wallet for WooCommerce. Replaces the legacy wallet plugin and keeps its data.
 * Version:           0.1.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Gamezawy
 * License:           Proprietary
 * Text Domain:       dr-wallet
 * Domain Path:       /languages
 * WC requires at least: 8.0
 * WC tested up to:   9.4
 *
 * @package DrWallet
 */

defined( 'ABSPATH' ) || exit;

define( 'DR_WALLET_VERSION', '0.1.0' );
define( 'DR_WALLET_FILE', __FILE__ );
define( 'DR_WALLET_DIR', plugin_dir_path( __FILE__ ) );

// PSR-4 autoloader (vendor/ is not shipped; composer is only needed for tests).
spl_autoload_register(
	static function ( $class ) {
		$prefix = 'DrWallet\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}
		$file = DR_WALLET_DIR . 'includes/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

// Public functions for a connector plugin on the same site (drwallet_credit() and friends).
require_once DR_WALLET_DIR . 'includes/functions.php';

register_activation_hook( __FILE__, array( 'DrWallet\\Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'DrWallet\\Installer', 'deactivate' ) );

// Multisite: a new site of the network gets its tables at once; a deleted site drops them.
add_action( 'wp_initialize_site', array( 'DrWallet\\Installer', 'new_site' ), 900, 1 ); // After WordPress has built the site.
add_filter( 'wpmu_drop_tables', array( 'DrWallet\\Installer', 'drop_site_tables' ), 10, 2 );

// WooCommerce HPOS (custom order tables) compatibility: orders are only touched through the CRUD API.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', DR_WALLET_FILE, true );
		}
	}
);

// Priority 20: WooCommerce and the legacy wallet plugin (if present) have loaded their files by now.
add_action( 'plugins_loaded', array( 'DrWallet\\Plugin', 'boot' ), 20 );
