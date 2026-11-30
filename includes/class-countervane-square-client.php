<?php
/**
 * Minimal Square API client using the WordPress HTTP API.
 *
 * @package Countervane
 */

defined( 'ABSPATH' ) || exit;

/**
 * Calls the Square REST API. Read-only in version 0.1.
 */
class Countervane_Square_Client {

	const API_VERSION = '2025-01-23';

	/**
	 * Environment: sandbox or production.
	 *
	 * @var string
	 */
	private $environment;

	/**
	 * Access token.
	 *
	 * @var string
	 */
	private $token;

	/**
	 * Constructor.
	 *
	 * @param string $environment Sandbox or production.
	 * @param string $token       Access token.
	 */
	public function __construct( $environment, $token ) {
		$this->environment = 'production' === $environment ? 'production' : 'sandbox';
		$this->token       = (string) $token;
	}

	/**
	 * Base URL for the selected environment.
	 *
	 * @return string
	 */
	private function base_url() {
		return Countervane_OAuth::host( $this->environment ) . '/v2';
	}

	/**
	 * Sends one request.
	 *
	 * @param string     $method HTTP method.
	 * @param string     $path   Path after /v2.
	 * @param array      $query  Query parameters.
	 * @param array|null $body   JSON body.
	 * @return array|WP_Error Decoded response or error.
	 */
	private function request( $method, $path, array $query = array(), $body = null ) {
		if ( '' === $this->token ) {
			return new WP_Error( 'countervane_no_token', __( 'No access token saved.', 'countervane' ) );
		}

		$url = $this->base_url() . $path;
		if ( $query ) {
			$url = add_query_arg( array_map( 'rawurlencode', $query ), $url );
		}

		$args = array(
			'method'  => $method,
			'timeout' => 20,
			'headers' => array(
				'Authorization'  => 'Bearer ' . $this->token,
				'Square-Version' => self::API_VERSION,
				'Content-Type'   => 'application/json',
				'Accept'         => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code >= 400 ) {
			$detail = isset( $data['errors'][0]['detail'] ) ? $data['errors'][0]['detail'] : sprintf( 'HTTP %d', $code );
			return new WP_Error( 'countervane_square_api', $detail, array( 'status' => $code ) );
		}

		return is_array( $data ) ? $data : array();
	}

	/**
	 * Lists the seller's locations.
	 *
	 * @return array|WP_Error
	 */
	public function list_locations() {
		$data = $this->request( 'GET', '/locations' );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		return isset( $data['locations'] ) ? $data['locations'] : array();
	}

	/**
	 * Lists all catalog items, following pagination.
	 *
	 * @return array|WP_Error Catalog objects of type ITEM.
	 */
	public function list_items() {
		$items  = array();
		$cursor = '';
		$pages  = 0;

		do {
			$query = array( 'types' => 'ITEM' );
			if ( '' !== $cursor ) {
				$query['cursor'] = $cursor;
			}
			$data = $this->request( 'GET', '/catalog/list', $query );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			if ( ! empty( $data['objects'] ) ) {
				$items = array_merge( $items, $data['objects'] );
			}
			$cursor = isset( $data['cursor'] ) ? (string) $data['cursor'] : '';
			++$pages;
		} while ( '' !== $cursor && $pages < 100 );

		return $items;
	}

	/**
	 * Returns in-stock quantities for variations at one location.
	 *
	 * @param string[] $variation_ids Catalog object IDs of item variations.
	 * @param string   $location_id   Location ID.
	 * @return array|WP_Error Map of variation ID => quantity (float). Untracked IDs are absent.
	 */
	public function inventory_counts( array $variation_ids, $location_id ) {
		$counts = array();

		foreach ( array_chunk( array_values( array_unique( $variation_ids ) ), 100 ) as $chunk ) {
			$cursor = '';
			do {
				$body = array(
					'catalog_object_ids' => $chunk,
					'location_ids'       => array( $location_id ),
					'states'             => array( 'IN_STOCK' ),
				);
				if ( '' !== $cursor ) {
					$body['cursor'] = $cursor;
				}
				$data = $this->request( 'POST', '/inventory/counts/batch-retrieve', array(), $body );
				if ( is_wp_error( $data ) ) {
					return $data;
				}
				foreach ( isset( $data['counts'] ) ? $data['counts'] : array() as $count ) {
					if ( isset( $count['catalog_object_id'], $count['quantity'] ) ) {
						$counts[ $count['catalog_object_id'] ] = (float) $count['quantity'];
					}
				}
				$cursor = isset( $data['cursor'] ) ? (string) $data['cursor'] : '';
			} while ( '' !== $cursor );
		}

		return $counts;
	}

	/**
	 * Stock counts at a location that changed after a given time (all items, paginated).
	 *
	 * @param string $location_id Location ID.
	 * @param int    $since       Unix timestamp.
	 * @return array|WP_Error Map of variation ID => quantity.
	 */
	public function inventory_changed_since( $location_id, $since ) {
		$counts = array();
		$cursor = '';
		do {
			$body = array(
				'location_ids'  => array( $location_id ),
				'states'        => array( 'IN_STOCK' ),
				'updated_after' => gmdate( 'Y-m-d\TH:i:s\Z', (int) $since ),
			);
			if ( '' !== $cursor ) {
				$body['cursor'] = $cursor;
			}
			$data = $this->request( 'POST', '/inventory/counts/batch-retrieve', array(), $body );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			foreach ( isset( $data['counts'] ) ? $data['counts'] : array() as $count ) {
				if ( isset( $count['catalog_object_id'], $count['quantity'] ) ) {
					$counts[ $count['catalog_object_id'] ] = (float) $count['quantity'];
				}
			}
			$cursor = isset( $data['cursor'] ) ? (string) $data['cursor'] : '';
		} while ( '' !== $cursor );

		return $counts;
	}

	/**
	 * Adjusts stock in Square by a delta (negative = sold, positive = added).
	 *
	 * @param string $variation_id Square variation ID.
	 * @param string $location_id  Location ID.
	 * @param float  $delta        Change in quantity.
	 * @param string $key          Idempotency key, so a retried request is applied once.
	 * @param string $occurred_at  When the change happened (RFC 3339); must be identical on retries.
	 * @return true|WP_Error
	 */
	public function adjust_inventory( $variation_id, $location_id, $delta, $key, $occurred_at = '' ) {
		$occurred_at = '' !== $occurred_at ? $occurred_at : gmdate( 'Y-m-d\\TH:i:s\\Z' );
		$quantity = rtrim( rtrim( number_format( abs( (float) $delta ), 5, '.', '' ), '0' ), '.' );
		$data     = $this->request(
			'POST',
			'/inventory/changes/batch-create',
			array(),
			array(
				'idempotency_key' => $key,
				'changes'         => array(
					array(
						'type'       => 'ADJUSTMENT',
						'adjustment' => array(
							'catalog_object_id' => $variation_id,
							'location_id'       => $location_id,
							'from_state'        => $delta < 0 ? 'IN_STOCK' : 'NONE',
							'to_state'          => $delta < 0 ? 'SOLD' : 'IN_STOCK',
							'quantity'          => $quantity,
							'occurred_at'       => $occurred_at,
						),
					),
				),
			)
		);
		return is_wp_error( $data ) ? $data : true;
	}

	/**
	 * Creates or updates catalog objects (developer test tool).
	 *
	 * @param array $objects Catalog objects (client IDs start with #).
	 * @return array|WP_Error Map of client ID => Square ID.
	 */
	public function upsert_catalog( array $objects ) {
		$data = $this->request(
			'POST',
			'/catalog/batch-upsert',
			array(),
			array(
				'idempotency_key' => wp_generate_uuid4(),
				'batches'         => array( array( 'objects' => $objects ) ),
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$map = array();
		foreach ( isset( $data['id_mappings'] ) ? $data['id_mappings'] : array() as $m ) {
			$map[ $m['client_object_id'] ] = $m['object_id'];
		}
		return $map;
	}

	/**
	 * Sets absolute stock counts (developer test tool).
	 *
	 * @param array  $counts      Variation ID => quantity.
	 * @param string $location_id Location.
	 * @return true|WP_Error
	 */
	public function set_counts( array $counts, $location_id ) {
		foreach ( array_chunk( $counts, 100, true ) as $chunk ) {
			$changes = array();
			foreach ( $chunk as $id => $qty ) {
				$changes[] = array(
					'type'           => 'PHYSICAL_COUNT',
					'physical_count' => array(
						'catalog_object_id' => $id,
						'location_id'       => $location_id,
						'state'             => 'IN_STOCK',
						'quantity'          => (string) $qty,
						'occurred_at'       => gmdate( 'Y-m-d\TH:i:s\Z' ),
					),
				);
			}
			$data = $this->request( 'POST', '/inventory/changes/batch-create', array(), array( 'idempotency_key' => wp_generate_uuid4(), 'changes' => $changes ) );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
		}
		return true;
	}

	/**
	 * Deletes catalog objects (developer test tool).
	 *
	 * @param string[] $ids Object IDs.
	 * @return true|WP_Error
	 */
	public function delete_objects( array $ids ) {
		foreach ( array_chunk( $ids, 200 ) as $chunk ) {
			$data = $this->request( 'POST', '/catalog/batch-delete', array(), array( 'object_ids' => array_values( $chunk ) ) );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
		}
		return true;
	}
}
