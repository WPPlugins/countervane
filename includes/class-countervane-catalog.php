<?php
/**
 * Builds a flat view of the Square catalog and matches it to WooCommerce products.
 *
 * @package Countervane
 */

defined( 'ABSPATH' ) || exit;

/**
 * Catalog preview and matching. Matching order: saved link, then SKU. Items without a SKU are kept.
 */
class Countervane_Catalog {

	/**
	 * Fetches items and stock from Square and returns one row per variation.
	 *
	 * @param Countervane_Square_Client $client      API client.
	 * @param string                    $location_id Location used for stock.
	 * @return array|WP_Error
	 */
	public static function preview( Countervane_Square_Client $client, $location_id ) {
		$items = $client->list_items();
		if ( is_wp_error( $items ) ) {
			return $items;
		}

		$variation_ids = array();
		foreach ( $items as $item ) {
			foreach ( self::variations( $item ) as $variation ) {
				if ( ! empty( $variation['id'] ) ) {
					$variation_ids[] = $variation['id'];
				}
			}
		}

		$counts = array();
		if ( $variation_ids && '' !== $location_id ) {
			$counts = $client->inventory_counts( $variation_ids, $location_id );
			if ( is_wp_error( $counts ) ) {
				return $counts;
			}
		}

		$rows = array();
		foreach ( $items as $item ) {
			$item_name  = isset( $item['item_data']['name'] ) ? $item['item_data']['name'] : '';
			$variations = self::variations( $item );

			foreach ( $variations as $variation ) {
				$data    = isset( $variation['item_variation_data'] ) ? $variation['item_variation_data'] : array();
				$id      = isset( $variation['id'] ) ? $variation['id'] : '';
				$sku     = isset( $data['sku'] ) ? trim( (string) $data['sku'] ) : '';
				$tracked = ! empty( $data['track_inventory'] ) || isset( $counts[ $id ] );

				$rows[] = array(
					'item_id'        => isset( $item['id'] ) ? $item['id'] : '',
					'item_name'      => $item_name,
					'variation_name' => isset( $data['name'] ) ? $data['name'] : '',
					'variation_id'   => $id,
					'has_variations' => count( $variations ) > 1,
					'sku'            => $sku,
					'price'          => isset( $data['price_money']['amount'] ) ? $data['price_money']['amount'] / 100 : null,
					'currency'       => isset( $data['price_money']['currency'] ) ? $data['price_money']['currency'] : '',
					'stock'          => $tracked ? ( isset( $counts[ $id ] ) ? $counts[ $id ] : 0.0 ) : null,
					'match'          => array(
						'product_id' => 0,
						'method'     => 'none',
					),
				);
			}
		}

		self::match_all( $rows );
		return $rows;
	}

	/**
	 * Fills in 'match' for all rows with two queries in total, and warms the product caches.
	 *
	 * @param array $rows Rows, changed in place.
	 */
	public static function match_all( array &$rows ) {
		global $wpdb;

		$links = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", COUNTERVANE_META_VARIATION_ID ) ) as $link ) {
			$links[ $link->meta_value ] = (int) $link->post_id;
		}

		$skus = array();
		foreach ( $rows as $row ) {
			if ( '' !== $row['sku'] && ! isset( $links[ $row['variation_id'] ] ) ) {
				$skus[] = $row['sku'];
			}
		}
		$by_sku = array();
		if ( $skus ) {
			$skus = array_values( array_unique( $skus ) );
			foreach ( array_chunk( $skus, 500 ) as $chunk ) {
				$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
				$found        = $wpdb->get_results( $wpdb->prepare( "SELECT l.product_id, l.sku FROM {$wpdb->prefix}wc_product_meta_lookup l INNER JOIN {$wpdb->posts} p ON p.ID = l.product_id AND p.post_status != 'trash' WHERE l.sku IN ($placeholders)", $chunk ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one %s per SKU; live stock data must not be cached.
				foreach ( $found as $hit ) {
					$by_sku[ $hit->sku ] = (int) $hit->product_id;
				}
			}
		}

		$ids = array();
		foreach ( $rows as &$row ) {
			if ( isset( $links[ $row['variation_id'] ] ) ) {
				$row['match'] = array(
					'product_id' => $links[ $row['variation_id'] ],
					'method'     => 'linked',
				);
			} elseif ( '' !== $row['sku'] && isset( $by_sku[ $row['sku'] ] ) ) {
				$row['match'] = array(
					'product_id' => $by_sku[ $row['sku'] ],
					'method'     => 'sku',
				);
			}
			if ( $row['match']['product_id'] ) {
				$ids[] = $row['match']['product_id'];
			}
		}
		unset( $row );

		if ( $ids ) {
			_prime_post_caches( array_unique( $ids ), false, true );
		}
	}

	/**
	 * Returns an item's variations.
	 *
	 * @param array $item Catalog object.
	 * @return array
	 */
	private static function variations( array $item ) {
		return isset( $item['item_data']['variations'] ) && is_array( $item['item_data']['variations'] )
			? $item['item_data']['variations']
			: array();
	}

	/**
	 * Finds the WooCommerce product or variation for one Square variation.
	 *
	 * @param string $variation_id Square variation ID.
	 * @param string $sku          Square SKU, may be empty.
	 * @return array{product_id:int, method:string}
	 */
	public static function find_match( $variation_id, $sku ) {
		$rows = array(
			array(
				'variation_id' => $variation_id,
				'sku'          => (string) $sku,
				'match'        => array(
					'product_id' => 0,
					'method'     => 'none',
				),
			),
		);
		self::match_all( $rows );
		return $rows[0]['match'];
	}
}
