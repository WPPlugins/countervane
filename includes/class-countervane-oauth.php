<?php
/**
 * "Connect with Square": OAuth 2.0 with PKCE (no client secret is shipped in the plugin).
 *
 * Square only redirects to one fixed HTTPS address per app, so it redirects to a small
 * static relay page, which forwards the browser back to this site's admin-post.php.
 * The relay never sees anything secret: the code is useless without the PKCE verifier,
 * which never leaves this site.
 *
 * @package Countervane
 */

defined( 'ABSPATH' ) || exit;

/**
 * Connect, renew and disconnect.
 */
class Countervane_OAuth {

	const SCOPES       = 'MERCHANT_PROFILE_READ ITEMS_READ INVENTORY_READ INVENTORY_WRITE';
	const REFRESH_HOOK = 'countervane_refresh_token';
	const RENEW_BEFORE = 7 * DAY_IN_SECONDS;

	/**
	 * Registers hooks.
	 */
	public static function register() {
		add_action( 'admin_post_countervane_oauth_start', array( __CLASS__, 'start' ) );
		add_action( 'admin_post_countervane_oauth_callback', array( __CLASS__, 'callback' ) );
		add_action( 'admin_post_countervane_disconnect', array( __CLASS__, 'disconnect' ) );
		add_action( self::REFRESH_HOOK, array( __CLASS__, 'scheduled_refresh' ) );
	}

	/**
	 * Square host for an environment.
	 *
	 * @param string $environment sandbox or production.
	 * @return string
	 */
	public static function host( $environment ) {
		$host = 'production' === $environment ? 'https://connect.squareup.com' : 'https://connect.squareupsandbox.com';
		/**
		 * Filters the Square API host (used by automated tests to point at a fake Square).
		 *
		 * @param string $host        Host URL without trailing slash.
		 * @param string $environment sandbox or production.
		 */
		return (string) apply_filters( 'countervane_square_host', $host, $environment );
	}

	/**
	 * Square Application ID (public). A constant wins over the developer setting.
	 *
	 * @param string $environment sandbox or production.
	 * @return string
	 */
	public static function app_id( $environment ) {
		$constant = 'production' === $environment ? 'COUNTERVANE_SQUARE_APP_ID' : 'COUNTERVANE_SQUARE_APP_ID_SANDBOX';
		if ( defined( $constant ) && constant( $constant ) ) {
			return (string) constant( $constant );
		}
		return Countervane_Settings::get( 'production' === $environment ? 'app_id_production' : 'app_id_sandbox' );
	}

	/**
	 * Relay page address registered as the Redirect URL in the Square app.
	 *
	 * @return string
	 */
	public static function relay_url() {
		if ( defined( 'COUNTERVANE_OAUTH_RELAY' ) && COUNTERVANE_OAUTH_RELAY ) {
			return (string) COUNTERVANE_OAUTH_RELAY;
		}
		return Countervane_Settings::get( 'relay_url' );
	}

	/**
	 * Whether Connect can be used for an environment.
	 *
	 * @param string $environment sandbox or production.
	 * @return bool
	 */
	public static function is_configured( $environment ) {
		return '' !== self::app_id( $environment ) && '' !== self::relay_url();
	}

	/**
	 * Base64url without padding.
	 *
	 * @param string $bytes Raw bytes.
	 * @return string
	 */
	private static function b64url( $bytes ) {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Back to the settings page with a result.
	 *
	 * @param array $args Query args.
	 */
	private static function back( array $args ) {
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => 'countervane' ), $args ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Step 1: send the merchant to Square to approve access.
	 */
	public static function start() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'countervane' ) );
		}
		check_admin_referer( 'countervane_oauth_start' );

		$environment = isset( $_POST['environment'] ) && 'production' === $_POST['environment'] ? 'production' : 'sandbox';
		if ( ! self::is_configured( $environment ) ) {
			self::back( array( 'countervane_oauth_error' => __( 'Connect is not set up yet: add the Square Application ID and relay URL under Developer settings.', 'countervane' ) ) );
		}

		$verifier = self::b64url( random_bytes( 48 ) );
		$nonce    = wp_generate_password( 24, false );
		set_transient(
			'countervane_oauth_' . $nonce,
			array(
				'verifier'    => $verifier,
				'environment' => $environment,
				'user'        => get_current_user_id(),
			),
			15 * MINUTE_IN_SECONDS
		);

		$state = self::b64url(
			wp_json_encode(
				array(
					'u' => admin_url( 'admin-post.php' ),
					'n' => $nonce,
				)
			)
		);

		$url = self::host( $environment ) . '/oauth2/authorize?' . http_build_query(
			array(
				'client_id'             => self::app_id( $environment ),
				'scope'                 => self::SCOPES,
				'session'               => 'false',
				'state'                 => $state,
				'code_challenge'        => self::b64url( hash( 'sha256', $verifier, true ) ),
				'code_challenge_method' => 'S256',
				'redirect_uri'          => self::relay_url(),
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);

		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Square's own authorize page.
		exit;
	}

	/**
	 * Step 2: Square (via the relay) returns a code; exchange it for tokens.
	 */
	public static function callback() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the one-time state value is the CSRF check.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'countervane' ) );
		}
		if ( ! empty( $_GET['error'] ) ) {
			$message = isset( $_GET['error_description'] ) ? sanitize_text_field( wp_unslash( $_GET['error_description'] ) ) : sanitize_text_field( wp_unslash( $_GET['error'] ) );
			self::back( array( 'countervane_oauth_error' => $message ) );
		}

		$state   = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code    = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$decoded = json_decode( (string) base64_decode( strtr( $state, '-_', '+/' ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$nonce   = is_array( $decoded ) && isset( $decoded['n'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', (string) $decoded['n'] ) : '';
		$pending = $nonce ? get_transient( 'countervane_oauth_' . $nonce ) : false;
		// phpcs:enable

		if ( ! is_array( $pending ) || (int) $pending['user'] !== get_current_user_id() || '' === $code ) {
			self::back( array( 'countervane_oauth_error' => __( 'The connection request expired or was not started here. Click Connect with Square again.', 'countervane' ) ) );
		}
		delete_transient( 'countervane_oauth_' . $nonce );

		$data = self::token_request(
			$pending['environment'],
			array(
				'client_id'     => self::app_id( $pending['environment'] ),
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'code_verifier' => $pending['verifier'],
				'redirect_uri'  => self::relay_url(),
			)
		);
		if ( is_wp_error( $data ) ) {
			self::back( array( 'countervane_oauth_error' => $data->get_error_message() ) );
		}

		Countervane_Settings::set_oauth( $pending['environment'], $data );
		self::schedule();
		Countervane_Sync::reschedule();
		self::back( array( 'countervane_connected' => 1 ) );
	}

	/**
	 * Calls Square's token endpoint.
	 *
	 * @param string $environment sandbox or production.
	 * @param array  $body        Request body.
	 * @return array|WP_Error
	 */
	private static function token_request( $environment, array $body ) {
		$response = wp_remote_post(
			self::host( $environment ) . '/oauth2/token',
			array(
				'timeout' => 20,
				'headers' => array(
					'Content-Type'   => 'application/json',
					'Square-Version' => Countervane_Square_Client::API_VERSION,
				),
				'body'    => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $code >= 400 || ! is_array( $data ) || empty( $data['access_token'] ) ) {
			$message = __( 'Square did not return an access token.', 'countervane' );
			if ( isset( $data['errors'][0]['detail'] ) ) {
				$message = $data['errors'][0]['detail'];
			} elseif ( isset( $data['message'] ) ) {
				$message = $data['message'];
			}
			return new WP_Error( 'countervane_oauth', $message, array( 'status' => $code ) );
		}
		return $data;
	}

	/**
	 * Renews the access token when it expires within 7 days (or always, when forced).
	 * Square PKCE refresh tokens are single-use, so a lock prevents two renewals at once.
	 *
	 * @param bool $force Renew regardless of expiry.
	 * @return true|WP_Error
	 */
	public static function refresh( $force = false ) {
		$settings = Countervane_Settings::all();
		if ( 'oauth' !== $settings['auth_type'] || '' === $settings['refresh_token'] || '1' === $settings['needs_reconnect'] ) {
			return true;
		}
		if ( ! $force && (int) $settings['expires_at'] - time() > self::RENEW_BEFORE ) {
			return true;
		}
		if ( get_transient( 'countervane_refreshing' ) ) {
			return true;
		}
		set_transient( 'countervane_refreshing', 1, MINUTE_IN_SECONDS );

		$data = self::token_request(
			$settings['environment'],
			array(
				'client_id'     => self::app_id( $settings['environment'] ),
				'grant_type'    => 'refresh_token',
				'refresh_token' => $settings['refresh_token'],
			)
		);
		delete_transient( 'countervane_refreshing' );

		if ( is_wp_error( $data ) ) {
			$status = (int) ( $data->get_error_data()['status'] ?? 0 );
			if ( $status >= 400 && $status < 500 ) {
				Countervane_Settings::update( array( 'needs_reconnect' => '1' ) );
			}
			Countervane_Sync::log(
				array(
					'time'   => time(),
					'source' => 'auth',
					/* translators: %s: error */
					'report' => array( 'error' => sprintf( __( 'Could not renew Square access: %s', 'countervane' ), $data->get_error_message() ) ),
				)
			);
			return $data;
		}

		Countervane_Settings::set_oauth( $settings['environment'], $data );
		return true;
	}

	/**
	 * Daily background check, so tokens are renewed even when nothing else runs.
	 */
	public static function scheduled_refresh() {
		self::refresh();
	}

	/**
	 * Schedules the daily renewal check.
	 */
	public static function schedule() {
		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::REFRESH_HOOK, array(), Countervane_Sync::GROUP ) ) {
			as_schedule_recurring_action( time() + DAY_IN_SECONDS, DAY_IN_SECONDS, self::REFRESH_HOOK, array(), Countervane_Sync::GROUP );
		}
	}

	/**
	 * Forgets the connection (PKCE apps cannot revoke; the merchant can revoke in Square).
	 */
	public static function disconnect() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'countervane' ) );
		}
		check_admin_referer( 'countervane_disconnect' );
		Countervane_Settings::clear_auth();
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::REFRESH_HOOK, array(), Countervane_Sync::GROUP );
		}
		Countervane_Sync::reschedule();
		self::back( array( 'countervane_disconnected' => 1 ) );
	}
}
