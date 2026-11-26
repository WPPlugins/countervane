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
delete_transient( 'countervane_locations' );
