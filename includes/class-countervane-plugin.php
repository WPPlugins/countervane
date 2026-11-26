<?php
/**
 * Plugin bootstrap.
 *
 * @package Countervane
 */

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin's parts together. One instance per request.
 */
final class Countervane_Plugin {

	/**
	 * Single instance.
	 *
	 * @var Countervane_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Returns the single instance, creating it on first call.
	 *
	 * @return Countervane_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Registers hooks.
	 */
	private function __construct() {
		add_action( Countervane_Sync::CONTINUE_HOOK, array( 'Countervane_Sync', 'run_scheduled' ) );
		Countervane_Push::register();
		Countervane_OAuth::register();
		if ( class_exists( 'Countervane_Dev_Tools' ) ) {
			Countervane_Dev_Tools::register();
		}
		if ( is_admin() ) {
			( new Countervane_Admin() )->register();
		}
	}
}
