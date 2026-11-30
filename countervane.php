<?php
/**
 * Plugin Name:       Countervane – Inventory Sync for Square
 * Description:       Keeps product stock in sync between a point-of-sale catalog and WooCommerce, with or without SKUs.
 * Version:           1.0.2
 * Requires at least: 6.6
 * Requires PHP:      8.0
 * Requires Plugins:  woocommerce
 * WC requires at least: 9.0
 * WC tested up to:   11.3
 * Author:            Srikrishna Duduku
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       countervane
 *
 * @package Countervane
 */

defined( 'ABSPATH' ) || exit;

define( 'COUNTERVANE_VERSION', '1.0.2' );
define( 'COUNTERVANE_FILE', __FILE__ );
define( 'COUNTERVANE_DIR', plugin_dir_path( __FILE__ ) );
define( 'COUNTERVANE_OPTION', 'countervane_settings' );
define( 'COUNTERVANE_META_VARIATION_ID', '_countervane_square_variation_id' );
define( 'COUNTERVANE_PRO_URL', 'https://countervane.github.io/#pricing' );

if ( is_readable( COUNTERVANE_DIR . 'includes/config.php' ) ) {
	require_once COUNTERVANE_DIR . 'includes/config.php'; // Square app IDs, written by bin/build-release.sh.
}
require_once COUNTERVANE_DIR . 'includes/class-countervane-settings.php';
require_once COUNTERVANE_DIR . 'includes/class-countervane-square-client.php';
require_once COUNTERVANE_DIR . 'includes/class-countervane-catalog.php';
require_once COUNTERVANE_DIR . 'includes/class-countervane-sync.php';
require_once COUNTERVANE_DIR . 'includes/class-countervane-push.php';
require_once COUNTERVANE_DIR . 'includes/class-countervane-oauth.php';
if ( is_readable( COUNTERVANE_DIR . 'includes/class-countervane-dev-tools.php' ) ) {
	require_once COUNTERVANE_DIR . 'includes/class-countervane-dev-tools.php'; // Development builds only.
}
require_once COUNTERVANE_DIR . 'includes/class-countervane-admin.php';
require_once COUNTERVANE_DIR . 'includes/class-countervane-plugin.php';

// Declare compatibility with WooCommerce High-Performance Order Storage.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', COUNTERVANE_FILE, true );
		}
	}
);

register_deactivation_hook(
	__FILE__,
	static function () {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'countervane_auto_sync', array(), 'countervane' );
			as_unschedule_all_actions( 'countervane_push_stock', array(), 'countervane' );
			as_unschedule_all_actions( 'countervane_refresh_token', array(), 'countervane' );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function () {
					echo '<div class="notice notice-error"><p>' . esc_html__( 'Countervane needs WooCommerce to be installed and active.', 'countervane' ) . '</p></div>';
				}
			);
			return;
		}
		Countervane_Plugin::instance();
	}
);
