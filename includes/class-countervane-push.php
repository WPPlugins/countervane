<?php
/**
 * WooCommerce → Square: sends stock changes of linked products to Square.
 *
 * @package Countervane
 */

defined( 'ABSPATH' ) || exit;

/**
 * Turns every stock change of a linked product (orders, cancellations, refunds,
 * manual edits) into a +/- adjustment in Square, sent in the background.
 */
class Countervane_Push {

	const HOOK         = 'countervane_push_stock';
	const META_LAST    = '_countervane_last_qty';
	const META_PENDING = '_countervane_pending_delta';

	/**
	 * True while Countervane itself writes stock, so those writes are not echoed back.
	 *
	 * @var bool
	 */
	private static $suppress = false;

	/**
	 * Products to send at the end of this request.
	 *
	 * @var int[]
	 */
	private static $send_now = array();

	/**
	 * Registers hooks.
	 */
	public static function register() {
		add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'on_stock_change' ) );
		add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'on_stock_change' ) );
		add_action( self::HOOK, array( __CLASS__, 'send' ) );
	}

	/**
	 * Runs a callback without pushing the stock changes it makes.
	 *
	 * @param callable $callback Callback.
	 * @return mixed
	 */
	public static function quietly( callable $callback ) {
		$previous       = self::$suppress;
		self::$suppress = true;
		try {
			return $callback();
		} finally {
			self::$suppress = $previous;
		}
	}

	/**
	 * Records the stock level both sides agree on.
	 *
	 * @param int       $product_id Product ID.
	 * @param int|float $qty        Quantity.
	 */
	public static function remember_qty( $product_id, $qty ) {
		$qty = wc_stock_amount( $qty );
		if ( (string) get_post_meta( $product_id, self::META_LAST, true ) !== (string) $qty ) {
			update_post_meta( $product_id, self::META_LAST, $qty );
		}
	}

	/**
	 * Quantity waiting to be sent to Square for a product.
	 *
	 * @param int $product_id Product ID.
	 * @return float
	 */
	public static function pending( $product_id ) {
		return (float) get_post_meta( $product_id, self::META_PENDING, true );
	}

	/**
	 * Stock changed in WooCommerce: queue the difference for Square.
	 *
	 * @param WC_Product $product Product with its new stock.
	 */
	public static function on_stock_change( $product ) {
		if ( self::$suppress || ! $product instanceof WC_Product || ! $product->managing_stock() ) {
			return;
		}
		$product_id   = $product->get_id();
		$variation_id = (string) get_post_meta( $product_id, COUNTERVANE_META_VARIATION_ID, true );
		if ( '' === $variation_id ) {
			return;
		}

		$new  = wc_stock_amount( $product->get_stock_quantity() );
		$last = get_post_meta( $product_id, self::META_LAST, true );
		self::remember_qty( $product_id, $new );
		if ( '' === $last ) {
			return; // No known starting point yet; the next Square → WooCommerce sync sets one.
		}

		$delta = $new - wc_stock_amount( $last );
		if ( 0.0 === (float) $delta ) {
			return;
		}

		update_post_meta( $product_id, self::META_PENDING, self::pending( $product_id ) + $delta );
		self::queue( $product_id ); // Backup: retried by the background queue if sending now fails.

		// Send at the end of this request, so Square is updated within seconds even on a quiet site.
		if ( ! self::$send_now ) {
			add_action( 'shutdown', array( __CLASS__, 'send_queued_now' ), 20 );
		}
		self::$send_now[ $product_id ] = $product_id;
	}

	/**
	 * Sends this request's stock changes to Square right away.
	 */
	public static function send_queued_now() {
		$ids            = self::$send_now;
		self::$send_now = array();
		foreach ( $ids as $product_id ) {
			if ( 0.0 !== self::pending( $product_id ) ) {
				self::send( $product_id );
			}
		}
	}

	/**
	 * Makes sure a product with an unsent change has a send waiting in the queue.
	 *
	 * @param int $product_id Product ID.
	 */
	public static function ensure_queued( $product_id ) {
		if ( 0.0 !== self::pending( $product_id ) && function_exists( 'as_enqueue_async_action' ) ) {
			self::queue( $product_id );
		}
	}

	/**
	 * Queues a background send for a product, once.
	 *
	 * @param int $product_id Product ID.
	 * @param int $delay      Seconds to wait.
	 */
	private static function queue( $product_id, $delay = 0 ) {
		$args = array( (int) $product_id );
		// Only a *waiting* send counts: the running send (which failed, or left newer changes
		// behind) must still be able to queue the next one.
		$waiting = Countervane_Sync::is_waiting( self::HOOK, $args );
		if ( $waiting ) {
			return;
		}
		if ( $delay ) {
			as_schedule_single_action( time() + $delay, self::HOOK, $args, Countervane_Sync::GROUP );
		} else {
			as_enqueue_async_action( self::HOOK, $args, Countervane_Sync::GROUP );
		}
	}

	/**
	 * Background job: sends the pending change of one product to Square.
	 *
	 * @param int $product_id Product ID.
	 */
	public static function send( $product_id ) {
		$delta = self::pending( $product_id );
		if ( 0.0 === $delta ) {
			return;
		}
		$product      = wc_get_product( $product_id );
		$variation_id = (string) get_post_meta( $product_id, COUNTERVANE_META_VARIATION_ID, true );
		$location_id  = Countervane_Settings::get( 'location_id' );
		$name         = $product ? $product->get_name() : '#' . $product_id;

		if ( '' === $variation_id || '' === $location_id || ! Countervane_Settings::has_token() ) {
			delete_post_meta( $product_id, self::META_PENDING );
			return;
		}

		// One key per change: a retry reuses the key AND the exact same request (Square rejects a
		// reused key with different data), and a new change always gets a new key.
		$try = (string) get_post_meta( $product_id, '_countervane_push_try', true );
		if ( '' === $try ) {
			$try = wp_generate_uuid4();
			update_post_meta( $product_id, '_countervane_push_try', $try );
		}
		$key = 'cv-' . $product_id . '-' . md5( $delta . '|' . get_post_meta( $product_id, self::META_LAST, true ) . '|' . $try );
		$at  = (string) get_post_meta( $product_id, '_countervane_push_at', true );
		if ( get_post_meta( $product_id, '_countervane_push_key', true ) !== $key || '' === $at ) {
			$at = gmdate( 'Y-m-d\\TH:i:s\\Z' );
			update_post_meta( $product_id, '_countervane_push_key', $key );
			update_post_meta( $product_id, '_countervane_push_at', $at );
		}
		$result = Countervane_Settings::client()->adjust_inventory( $variation_id, $location_id, $delta, $key, $at );

		if ( is_wp_error( $result ) ) {
			$tries = (int) get_post_meta( $product_id, '_countervane_push_tries', true ) + 1;
			update_post_meta( $product_id, '_countervane_push_tries', $tries );
			Countervane_Sync::log(
				array(
					'time'   => time(),
					'source' => 'push',
					'report' => array(
						/* translators: 1: product name, 2: error, 3: attempt number */
						'error' => sprintf( __( '%1$s: could not send change to Square (%2$s). Retry %3$d of 10.', 'countervane' ), $name, $result->get_error_message(), $tries ),
					),
				)
			);
			if ( $tries < 10 ) {
				self::queue( $product_id, min( 3600, 60 * $tries * $tries ) );
			}
			return;
		}

		// Subtract only what was sent; changes made meanwhile stay pending.
		$left = self::pending( $product_id ) - $delta;
		if ( 0.0 === (float) $left ) {
			delete_post_meta( $product_id, self::META_PENDING );
		} else {
			update_post_meta( $product_id, self::META_PENDING, $left );
			self::queue( $product_id );
		}
		delete_post_meta( $product_id, '_countervane_push_tries' );
		delete_post_meta( $product_id, '_countervane_push_key' );
		delete_post_meta( $product_id, '_countervane_push_at' );
		update_post_meta( $product_id, '_countervane_push_try', wp_generate_uuid4() );

		Countervane_Sync::log(
			array(
				'time'   => time(),
				'source' => 'push',
				'report' => array(
					'updated'   => array(
						sprintf(
							/* translators: 1: product name, 2: signed change, 3: WooCommerce stock */
							__( '%1$s: %2$s sent to Square (WooCommerce stock now %3$s)', 'countervane' ),
							$name,
							( $delta > 0 ? '+' : '−' ) . wc_stock_amount( abs( $delta ) ),
							$product ? wc_stock_amount( $product->get_stock_quantity() ) : '?'
						),
					),
					'unchanged' => 0,
					'skipped'   => array(),
				),
			)
		);
	}
}
