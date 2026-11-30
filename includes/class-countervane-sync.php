<?php
/**
 * Links Square variations to WooCommerce products and copies stock from Square.
 *
 * @package Countervane
 */

defined( 'ABSPATH' ) || exit;

/**
 * Link storage and Square → WooCommerce stock sync.
 */
class Countervane_Sync {

	const HOOK     = 'countervane_auto_sync';
	const GROUP    = 'countervane';
	const INTERVAL = 300; // 5 minutes.

	const CONTINUE_HOOK = 'countervane_continue_import';
	const IMPORT_BATCH  = 40; // New Square items imported per run, to stay well inside host time limits.
	const META_ITEM     = '_countervane_square_item_id';
	const ATTRIBUTE     = 'option';

	/**
	 * Asks add-ons to start or stop scheduled syncing to match the settings.
	 */
	public static function reschedule() {
		/**
		 * Settings or connection changed: Countervane Pro (re)schedules automatic sync here.
		 */
		do_action( 'countervane_reschedule' );
	}

	/**
	 * Whether a follow-up action is already waiting in the queue.
	 *
	 * @param string $hook Hook name.
	 * @param array  $args Arguments to match; empty matches any.
	 * @return bool
	 */
	public static function is_waiting( $hook, array $args = array() ) {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return false;
		}
		// Pending only: the action running right now must be able to queue its own follow-up.
		$query = array(
			'hook'     => $hook,
			'group'    => self::GROUP,
			'status'   => ActionScheduler_Store::STATUS_PENDING,
			'per_page' => 1,
		);
		if ( $args ) {
			$query['args'] = $args;
		}
		return (bool) as_get_scheduled_actions( $query, 'ids' );
	}

	/**
	 * Background job: copies Square stock to WooCommerce and records the result.
	 */
	public static function run_scheduled() {
		$location_id = Countervane_Settings::get( 'location_id' );
		if ( ! Countervane_Settings::has_token() || '' === $location_id ) {
			return;
		}
		$rows   = Countervane_Catalog::preview( Countervane_Settings::client(), $location_id );
		$report = is_wp_error( $rows ) ? array( 'error' => $rows->get_error_message() ) : self::run( $rows );
		self::record( $report, 'auto' );
	}

	/**
	 * Stores the latest sync result for the status line.
	 *
	 * @param array  $report Result of pull_stock(), or array( 'error' => message ).
	 * @param string $source 'auto' or 'manual'.
	 */
	public static function record( array $report, $source ) {
		$entry = array(
			'time'   => time(),
			'source' => $source,
			'report' => $report,
		);
		update_option( 'countervane_last_sync', $entry, false );
		self::log( $entry );
	}

	/**
	 * Adds an entry to the sync history (newest first, last 5 kept).
	 *
	 * @param array $entry time, source, report.
	 */
	public static function log( array $entry ) {
		$log = get_option( 'countervane_log', array() );
		$log = is_array( $log ) ? $log : array();

		// Repeated "nothing changed" runs update one row instead of pushing real changes out.
		if ( self::is_no_change( $entry ) && $log && self::is_no_change( $log[0] ) ) {
			$entry['repeats'] = ( isset( $log[0]['repeats'] ) ? (int) $log[0]['repeats'] : 1 ) + 1;
			$entry['since']   = isset( $log[0]['since'] ) ? (int) $log[0]['since'] : (int) $log[0]['time'];
			$log[0]           = $entry;
			update_option( 'countervane_log', $log, false );
			return;
		}
		array_unshift( $log, $entry );
		update_option( 'countervane_log', array_slice( $log, 0, 5 ), false );
	}

	/**
	 * Whether a history entry is a sync that changed and skipped nothing.
	 *
	 * @param array $entry History entry.
	 * @return bool
	 */
	public static function is_no_change( array $entry ) {
		$report = isset( $entry['report'] ) && is_array( $entry['report'] ) ? $entry['report'] : array();
		return in_array( $entry['source'], array( 'auto', 'manual' ), true )
			&& ! isset( $report['error'] )
			&& empty( $report['updated'] )
			&& empty( $report['skipped'] );
	}

	/**
	 * Returns the sync history.
	 *
	 * @return array
	 */
	public static function history() {
		$log = get_option( 'countervane_log', array() );
		return is_array( $log ) ? $log : array();
	}

	/**
	 * Links a Square variation to a WooCommerce product or variation (one-to-one).
	 *
	 * @param string $variation_id Square variation ID.
	 * @param int    $product_id   WooCommerce product or variation ID.
	 * @return bool
	 */
	public static function link( $variation_id, $product_id ) {
		$product = wc_get_product( $product_id );
		if ( ! $product || $product->is_type( 'variable' ) ) {
			return false;
		}
		self::unlink( $variation_id );
		update_post_meta( $product->get_id(), COUNTERVANE_META_VARIATION_ID, $variation_id );
		return true;
	}

	/**
	 * Creates a published simple product from a Square variation and links it.
	 *
	 * @param string     $variation_id Square variation ID.
	 * @param string     $name         Product name.
	 * @param float|null $price        Price, or null if Square has none.
	 * @param float|null $stock        Stock, or null if not tracked in Square.
	 * @return int New product ID, or 0 on failure.
	 */
	public static function create_product( $variation_id, $name, $price, $stock, $status = 'publish', $log = true ) {
		if ( '' === trim( $name ) ) {
			return 0;
		}
		$product = new WC_Product_Simple();
		$product->set_name( $name );
		$product->set_status( in_array( $status, array( 'publish', 'draft' ), true ) ? $status : 'draft' );
		if ( null !== $price ) {
			$product->set_regular_price( wc_format_decimal( $price ) );
		}
		if ( null !== $stock ) {
			$product->set_manage_stock( true );
			$product->set_stock_quantity( wc_stock_amount( $stock ) );
		}
		$product_id = Countervane_Push::quietly( array( $product, 'save' ) );
		if ( ! $product_id ) {
			return 0;
		}
		if ( null !== $stock ) {
			Countervane_Push::remember_qty( $product_id, $stock );
		}
		self::link( $variation_id, $product_id );
		self::remember( array( $variation_id ) );
		if ( ! $log ) {
			return $product_id;
		}
		self::log(
			array(
				'time'   => time(),
				'source' => 'create',
				'report' => array(
					'updated'   => array(
						sprintf(
							/* translators: 1: product name, 2: product ID, 3: stock */
							__( 'Created WooCommerce product "%1$s" (#%2$d) from Square, stock %3$s', 'countervane' ),
							$name,
							$product_id,
							null === $stock ? __( 'not tracked', 'countervane' ) : wc_stock_amount( $stock )
						),
					),
					'unchanged' => 0,
					'skipped'   => array(),
				),
			)
		);
		return $product_id;
	}

	/**
	 * Marks Square variations as already handled, so they are never auto-created twice.
	 *
	 * @param string[] $variation_ids Square variation IDs.
	 */
	public static function remember( array $variation_ids ) {
		$known = get_option( 'countervane_known_variations', array() );
		$known = is_array( $known ) ? $known : array();
		foreach ( $variation_ids as $id ) {
			$known[ $id ] = 1;
		}
		update_option( 'countervane_known_variations', $known, false );
	}

	/**
	 * Finds a product with exactly this name: an unlinked simple product, or a variable product.
	 *
	 * @param string $name Product name.
	 * @param string $type 'simple' or 'variable'.
	 * @return int Product ID or 0.
	 */
	public static function find_by_name( $name, $type = 'simple' ) {
		$ids = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => array( 'publish', 'private', 'draft' ),
				'title'          => $name,
				'posts_per_page' => 5,
				'fields'         => 'ids',
			)
		);
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product || ! $product->is_type( $type ) ) {
				continue;
			}
			if ( 'simple' === $type && '' !== (string) get_post_meta( $id, COUNTERVANE_META_VARIATION_ID, true ) ) {
				continue;
			}
			return (int) $id;
		}
		return 0;
	}

	/**
	 * Links or creates WooCommerce products for Square items seen for the first time.
	 * At most IMPORT_BATCH Square items are handled per run; the rest continue in the background.
	 *
	 * @param array $rows   Preview rows; matches are updated in place.
	 * @param array $report Report; lines are added in place. 'pending_import' is set when items remain.
	 */
	public static function import_new( array &$rows, array &$report ) {
		$mode = Countervane_Settings::get( 'new_items' );
		if ( 'ignore' === $mode ) {
			return;
		}
		$known = get_option( 'countervane_known_variations', array() );
		$known = is_array( $known ) ? $known : array();

		$groups = array();
		foreach ( $rows as $i => $row ) {
			$vid = $row['variation_id'];
			if ( $row['match']['product_id'] ) {
				$known[ $vid ] = 1;
				continue;
			}
			if ( '' === $vid || isset( $known[ $vid ] ) ) {
				continue;
			}
			$groups[ '' !== $row['item_id'] ? $row['item_id'] : $vid ][] = $i;
		}

		$done      = 0;
		$remaining = 0;
		foreach ( $groups as $item_id => $indexes ) {
			if ( $done >= self::IMPORT_BATCH ) {
				++$remaining;
				continue;
			}
			if ( $rows[ $indexes[0] ]['has_variations'] ) {
				if ( has_action( 'countervane_import_variations' ) ) {
					/**
					 * Imports a Square item with variations (Countervane Pro).
					 *
					 * @param array  $rows    All rows (by reference).
					 * @param int[]  $indexes This item's new rows.
					 * @param string $item_id Square item ID.
					 * @param string $mode    draft or publish.
					 * @param array  $report  Report (by reference).
					 */
					do_action_ref_array( 'countervane_import_variations', array( &$rows, $indexes, (string) $item_id, $mode, &$report ) );
				} else {
					/* translators: %s: item name */
					$report['skipped'][] = sprintf( __( '%s has sizes or colours: create it in WooCommerce and link each option above (Countervane Pro imports these automatically).', 'countervane' ), $rows[ $indexes[0] ]['item_name'] );
				}
			} else {
				self::import_single( $rows[ $indexes[0] ], $mode, $report );
			}
			foreach ( $indexes as $i ) {
				$known[ $rows[ $i ]['variation_id'] ] = 1;
				$rows[ $i ]['just_imported']          = true;
			}
			++$done;
		}

		update_option( 'countervane_known_variations', $known, false );
		if ( $remaining ) {
			$report['pending_import'] = $remaining;
		}
	}

	/**
	 * Imports a Square item without variations as a simple product (or links one with the same name).
	 *
	 * @param array  $row    Preview row, changed in place.
	 * @param string $mode   'draft' or 'publish'.
	 * @param array  $report Report.
	 */
	private static function import_single( array &$row, $mode, array &$report ) {
		$vid      = $row['variation_id'];
		$name     = $row['item_name'];
		$existing = self::find_by_name( $name, 'simple' );
		if ( $existing ) {
			self::link( $vid, $existing );
			$row['match'] = array(
				'product_id' => $existing,
				'method'     => 'linked',
			);
			/* translators: 1: product name, 2: product ID */
			$report['updated'][] = sprintf( __( 'New Square item "%1$s" linked to existing WooCommerce product #%2$d (same name)', 'countervane' ), $name, $existing );
			return;
		}
		$new_id = self::create_product( $vid, $name, $row['price'], $row['stock'], $mode, false );
		if ( $new_id ) {
			$row['match'] = array(
				'product_id' => $new_id,
				'method'     => 'linked',
			);
			$report['updated'][] = sprintf(
				/* translators: 1: product name, 2: product ID, 3: draft/published */
				__( 'New Square item "%1$s" created in WooCommerce as #%2$d (%3$s)', 'countervane' ),
				$name,
				$new_id,
				'publish' === $mode ? __( 'published', 'countervane' ) : __( 'draft', 'countervane' )
			);
		}
	}

	/**
	 * Full run: import new items, then copy stock.
	 *
	 * @param array $rows Preview rows.
	 * @return array Report.
	 */
	public static function run( array $rows ) {
		$imported = array(
			'updated' => array(),
			'skipped' => array(),
		);
		self::import_new( $rows, $imported );
		$report            = self::pull_stock( $rows );
		$report['updated'] = array_merge( $imported['updated'], $report['updated'], self::handle_deleted( $rows ) );
		$report['skipped'] = array_merge( $imported['skipped'], $report['skipped'] );

		if ( ! empty( $imported['pending_import'] ) ) {
			// Not-yet-imported items are expected here; drop their "not linked" lines and say what happens next.
			$report['skipped']   = array_values( array_filter( $report['skipped'], static function ( $line ) { return false === strpos( $line, __( 'not linked to a WooCommerce product', 'countervane' ) ); } ) );
			/* translators: %d: number of Square items */
			$report['skipped'][] = sprintf( __( '%d more new Square items will be imported automatically in a moment (large imports run in batches).', 'countervane' ), $imported['pending_import'] );
			if ( function_exists( 'as_enqueue_async_action' ) && ! self::is_waiting( self::CONTINUE_HOOK ) ) {
				as_enqueue_async_action( self::CONTINUE_HOOK, array(), self::GROUP );
			}
		}
		return $report;
	}

	/**
	 * Products linked to Square variations that no longer exist are set out of stock and unlinked.
	 *
	 * @param array $rows Preview rows (current Square catalog).
	 * @return string[] Report lines.
	 */
	public static function handle_deleted( array $rows ) {
		if ( ! $rows ) {
			return array(); // Safety: an empty catalog is more likely a wrong account than everything deleted.
		}
		$current = array();
		foreach ( $rows as $row ) {
			$current[ $row['variation_id'] ] = true;
		}

		$linked = get_posts(
			array(
				'post_type'      => array( 'product', 'product_variation' ),
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_key'       => COUNTERVANE_META_VARIATION_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			)
		);

		$lines = array();
		foreach ( $linked as $product_id ) {
			$variation_id = (string) get_post_meta( $product_id, COUNTERVANE_META_VARIATION_ID, true );
			if ( '' === $variation_id || isset( $current[ $variation_id ] ) ) {
				continue;
			}
			$product = wc_get_product( $product_id );
			if ( ! $product ) {
				continue;
			}
			Countervane_Push::quietly(
				static function () use ( $product ) {
					if ( $product->managing_stock() ) {
						wc_update_product_stock( $product, 0, 'set' );
					} else {
						$product->set_stock_status( 'outofstock' );
						$product->save();
					}
				}
			);
			delete_post_meta( $product_id, COUNTERVANE_META_VARIATION_ID );
			delete_post_meta( $product_id, Countervane_Push::META_PENDING );
			delete_post_meta( $product_id, Countervane_Push::META_LAST );
			update_post_meta( $product_id, '_countervane_deleted_square_id', $variation_id );

			/* translators: %s: product name */
			$lines[] = sprintf( __( '%s: deleted in Square – set to Out of stock in WooCommerce and unlinked', 'countervane' ), $product->get_name() );
		}
		return $lines;
	}

	/**
	 * Copies the Square price to a product, depending on the price setting.
	 *
	 * @param WC_Product $product Product.
	 * @param float|null $price   Square price.
	 * @return string Report line, or '' if nothing changed.
	 */
	private static function maybe_update_price( $product, $price ) {
		$mode = Countervane_Settings::get( 'price_sync' );
		if ( 'off' === $mode || null === $price ) {
			return '';
		}
		$old = (string) $product->get_regular_price();
		$new = wc_format_decimal( $price, wc_get_price_decimals() );
		if ( 'missing' === $mode && '' !== $old ) {
			return '';
		}
		if ( '' !== $old && (float) $old === (float) $new ) {
			return '';
		}
		$product->set_regular_price( $new );
		Countervane_Push::quietly( array( $product, 'save' ) );

		return sprintf(
			/* translators: 1: product name, 2: old price, 3: new price */
			__( '%1$s: price %2$s → %3$s', 'countervane' ),
			$product->get_name(),
			'' === $old ? __( 'none', 'countervane' ) : wp_strip_all_tags( wc_price( $old ) ),
			wp_strip_all_tags( wc_price( $new ) )
		);
	}

	/**
	 * Removes any link to a Square variation.
	 *
	 * @param string $variation_id Square variation ID.
	 */
	public static function unlink( $variation_id ) {
		delete_metadata( 'post', 0, COUNTERVANE_META_VARIATION_ID, $variation_id, true );
	}

	/**
	 * Products that can be linked: simple products and variations.
	 *
	 * @return array<int,string> ID => label.
	 */
	public static function linkable_products() {
		$products = wc_get_products(
			array(
				'type'    => array( 'simple', 'variation' ),
				'status'  => array( 'publish', 'private', 'draft' ),
				'limit'   => 500,
				'orderby' => 'title',
				'order'   => 'ASC',
			)
		);
		$options = array();
		foreach ( $products as $product ) {
			$label = $product->get_name();
			if ( $product->get_sku() ) {
				$label .= ' (' . $product->get_sku() . ')';
			}
			$options[ $product->get_id() ] = $label;
		}
		return $options;
	}

	/**
	 * Copies Square stock to matched WooCommerce products.
	 *
	 * @param array $rows Rows from Countervane_Catalog::preview().
	 * @return array{updated:array, unchanged:int, skipped:array}
	 */
	public static function pull_stock( array $rows ) {
		$report = array(
			'updated'   => array(),
			'unchanged' => 0,
			'ok'        => array(),
			'skipped'   => array(),
		);

		foreach ( $rows as $row ) {
			$name = $row['item_name'] . ( $row['has_variations'] ? ' – ' . $row['variation_name'] : '' );

			if ( ! $row['match']['product_id'] ) {
				$report['skipped'][] = sprintf( /* translators: %s: item name */ __( '%s: not linked to a WooCommerce product', 'countervane' ), $name );
				continue;
			}
			if ( null === $row['stock'] ) {
				$report['skipped'][] = sprintf( /* translators: %s: item name */ __( '%s: stock is not tracked in Square', 'countervane' ), $name );
				continue;
			}

			$product = wc_get_product( $row['match']['product_id'] );
			if ( ! $product || $product->is_type( 'variable' ) ) {
				$report['skipped'][] = sprintf( /* translators: %s: item name */ __( '%s: linked product is missing or is a variable parent', 'countervane' ), $name );
				continue;
			}

			// A SKU match becomes a saved link, so WooCommerce sales of it are sent to Square too.
			if ( 'sku' === ( $row['match']['method'] ?? '' ) ) {
				$existing = (string) get_post_meta( $product->get_id(), COUNTERVANE_META_VARIATION_ID, true );
				if ( '' !== $existing && $existing !== $row['variation_id'] ) {
					$report['skipped'][] = sprintf( /* translators: %s: item name */ __( '%s: its SKU matches a WooCommerce product that is already linked to another Square item', 'countervane' ), $name );
					continue;
				}
				if ( '' === $existing ) {
					self::link( $row['variation_id'], $product->get_id() );
				}
			}

			$price_line = self::maybe_update_price( $product, $row['price'] );
			if ( '' !== $price_line ) {
				$report['updated'][] = $price_line;
			}

			if ( 0.0 !== Countervane_Push::pending( $product->get_id() ) ) {
				Countervane_Push::ensure_queued( $product->get_id() ); // restarts a send that was left without a retry
				$report['skipped'][] = sprintf( /* translators: %s: item name */ __( '%s: a WooCommerce change is still being sent to Square; will check next run', 'countervane' ), $name );
				continue;
			}

			$new = wc_stock_amount( $row['stock'] );
			$old = $product->managing_stock() ? wc_stock_amount( $product->get_stock_quantity() ) : null;

			if ( $old === $new ) {
				Countervane_Push::remember_qty( $product->get_id(), $new );
				if ( '' !== $price_line || ! empty( $row['just_imported'] ) ) {
					continue;
				}
				++$report['unchanged'];
				$report['ok'][] = sprintf( /* translators: 1: product name, 2: stock */ __( '%1$s: already %2$s', 'countervane' ), $product->get_name(), $new );
				continue;
			}

			Countervane_Push::quietly(
				static function () use ( $product, $new ) {
					if ( ! $product->managing_stock() ) {
						$product->set_manage_stock( true );
						$product->save();
					}
					wc_update_product_stock( $product, $new, 'set' );
				}
			);
			Countervane_Push::remember_qty( $product->get_id(), $new );

			$report['updated'][] = sprintf(
				/* translators: 1: product name, 2: old stock, 3: new stock */
				__( '%1$s: %2$s → %3$s', 'countervane' ),
				$product->get_name(),
				null === $old ? __( 'not managed', 'countervane' ) : $old,
				$new
			);
		}

		return $report;
	}
}
