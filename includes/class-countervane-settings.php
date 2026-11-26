<?php
/**
 * Settings storage.
 *
 * @package Countervane
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the plugin's settings. Tokens are stored but never printed.
 */
class Countervane_Settings {

	/**
	 * Default values.
	 *
	 * @var array
	 */
	private static $defaults = array(
		'environment'       => 'sandbox',
		'auth_type'         => '',      // '', 'token' (pasted) or 'oauth' (Connect button).
		'access_token'      => '',
		'refresh_token'     => '',
		'expires_at'        => 0,
		'merchant_id'       => '',
		'needs_reconnect'   => '',
		'location_id'       => '',
		'auto_sync'         => '',
		'new_items'         => 'draft',
		'price_sync'        => 'missing',
		'app_id_sandbox'    => '',
		'app_id_production' => '',
		'relay_url'         => '',
	);

	/**
	 * Returns all settings merged with defaults.
	 *
	 * @return array
	 */
	public static function all() {
		$saved = get_option( COUNTERVANE_OPTION, array() );
		$all   = wp_parse_args( is_array( $saved ) ? $saved : array(), self::$defaults );
		if ( '' === $all['auth_type'] && '' !== $all['access_token'] ) {
			$all['auth_type'] = 'token'; // Saved before the Connect button existed.
		}
		return $all;
	}

	/**
	 * Returns one setting.
	 *
	 * @param string $key Setting key.
	 * @return string
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? (string) $all[ $key ] : '';
	}

	/**
	 * Merges values into the stored settings.
	 *
	 * @param array $values Values to change.
	 */
	public static function update( array $values ) {
		update_option( COUNTERVANE_OPTION, array_merge( self::all(), $values ), false );
	}

	/**
	 * Saves the settings form. An empty token field keeps the stored token.
	 *
	 * @param array $input Raw values.
	 */
	public static function save( array $input ) {
		$current = self::all();
		$values  = array();

		if ( 'oauth' !== $current['auth_type'] && isset( $input['environment'] ) ) {
			$environment           = sanitize_key( $input['environment'] );
			$values['environment'] = in_array( $environment, array( 'sandbox', 'production' ), true ) ? $environment : 'sandbox';
		}

		$token = isset( $input['access_token'] ) ? trim( sanitize_text_field( $input['access_token'] ) ) : '';
		if ( '' !== $token ) {
			$values = array_merge(
				$values,
				array(
					'auth_type'       => 'token',
					'access_token'    => $token,
					'refresh_token'   => '',
					'expires_at'      => 0,
					'merchant_id'     => '',
					'needs_reconnect' => '',
				)
			);
		}

		if ( isset( $input['location_id'] ) ) {
			$values['location_id'] = sanitize_text_field( $input['location_id'] );
		}
		$values['auto_sync']  = empty( $input['auto_sync'] ) ? '' : '1';
		$values['price_sync'] = isset( $input['price_sync'] ) && in_array( $input['price_sync'], array( 'off', 'missing', 'always' ), true ) ? $input['price_sync'] : 'missing';
		$values['new_items']  = isset( $input['new_items'] ) && in_array( $input['new_items'], array( 'ignore', 'draft', 'publish' ), true ) ? $input['new_items'] : 'draft';

		foreach ( array( 'app_id_sandbox', 'app_id_production' ) as $key ) {
			if ( isset( $input[ $key ] ) ) {
				$values[ $key ] = sanitize_text_field( $input[ $key ] );
			}
		}
		if ( isset( $input['relay_url'] ) ) {
			$values['relay_url'] = esc_url_raw( trim( $input['relay_url'] ), array( 'https' ) );
		}

		self::update( $values );
		delete_transient( 'countervane_locations' );
	}

	/**
	 * Stores tokens from Square OAuth.
	 *
	 * @param string $environment sandbox or production.
	 * @param array  $data        Token response from Square.
	 */
	public static function set_oauth( $environment, array $data ) {
		$values = array(
			'auth_type'       => 'oauth',
			'environment'     => $environment,
			'access_token'    => (string) $data['access_token'],
			'expires_at'      => isset( $data['expires_at'] ) ? (int) strtotime( $data['expires_at'] ) : time() + 30 * DAY_IN_SECONDS,
			'needs_reconnect' => '',
		);
		if ( ! empty( $data['refresh_token'] ) ) {
			$values['refresh_token'] = (string) $data['refresh_token'];
		}
		if ( ! empty( $data['merchant_id'] ) ) {
			$values['merchant_id'] = (string) $data['merchant_id'];
		}
		self::update( $values );
		delete_transient( 'countervane_locations' );
	}

	/**
	 * Forgets all credentials.
	 */
	public static function clear_auth() {
		self::update(
			array(
				'auth_type'       => '',
				'access_token'    => '',
				'refresh_token'   => '',
				'expires_at'      => 0,
				'merchant_id'     => '',
				'needs_reconnect' => '',
			)
		);
		delete_transient( 'countervane_locations' );
	}

	/**
	 * Whether a usable token is stored.
	 *
	 * @return bool
	 */
	public static function has_token() {
		return '' !== self::get( 'access_token' ) && '1' !== self::get( 'needs_reconnect' );
	}

	/**
	 * Builds an API client, renewing an OAuth token first if it is close to expiry.
	 *
	 * @return Countervane_Square_Client
	 */
	public static function client() {
		if ( 'oauth' === self::get( 'auth_type' ) ) {
			Countervane_OAuth::refresh();
		}
		return new Countervane_Square_Client( self::get( 'environment' ), self::get( 'access_token' ) );
	}
}
