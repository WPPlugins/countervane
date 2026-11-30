<?php
/**
 * Removes plugin data on uninstall.
 *
 * @package Countervane
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'countervane_settings' );
delete_option( 'countervane_last_sync' );
delete_option( 'countervane_log' );
delete_option( 'countervane_known_variations' );
delete_metadata( 'user', 0, 'countervane_setup_dismissed', '', true );
delete_option( 'countervane_quick_since' );
delete_option( 'countervane_pro_schedule' );
delete_transient( 'countervane_locations' );
