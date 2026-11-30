<?php
/**
 * Admin screen: connection settings and catalog preview.
 *
 * @package Countervane
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers and renders WooCommerce → Countervane.
 */
class Countervane_Admin {

	const PAGE = 'countervane';

	/**
	 * Hooks into WordPress admin.
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ), 60 );
		add_action( 'admin_post_countervane_save_settings', array( $this, 'handle_save' ) );
		add_action( 'admin_post_countervane_save_links', array( $this, 'handle_save_links' ) );
		add_action( 'admin_post_countervane_sync', array( $this, 'handle_sync' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_notices', array( $this, 'setup_notice' ) );
		add_action( 'admin_post_countervane_dismiss_setup', array( $this, 'dismiss_setup' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( COUNTERVANE_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Loads WooCommerce's product search box on the Countervane page.
	 *
	 * @param string $hook Admin page hook.
	 */
	public function enqueue( $hook ) {
		if ( 'woocommerce_page_' . self::PAGE === $hook ) {
			wp_enqueue_script( 'wc-enhanced-select' );
			wp_enqueue_style( 'woocommerce_admin_styles' );
		}
	}

	/**
	 * Adds the submenu under WooCommerce.
	 */
	public function add_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Countervane', 'countervane' ),
			__( 'Countervane', 'countervane' ),
			'manage_woocommerce',
			self::PAGE,
			array( $this, 'render' )
		);
	}

	/**
	 * URL of the settings page.
	 *
	 * @param array $args Extra query args.
	 * @return string
	 */
	private function page_url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * One-time "connect Square" notice until the store is connected or the notice is dismissed.
	 */
	public function setup_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) || Countervane_Settings::has_token() || get_user_meta( get_current_user_id(), 'countervane_setup_dismissed', true ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'dashboard', 'plugins', 'woocommerce_page_wc-admin', 'edit-product' ), true ) ) {
			return;
		}
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=countervane_dismiss_setup' ), 'countervane_dismiss_setup' );
		echo '<div class="notice notice-info"><p><strong>' . esc_html__( 'Countervane is installed.', 'countervane' ) . '</strong> '
			. esc_html__( 'Connect your Square account to start keeping stock in sync. It takes about two minutes.', 'countervane' ) . '</p><p>'
			. '<a class="button button-primary" href="' . esc_url( $this->page_url() ) . '">' . esc_html__( 'Connect Square', 'countervane' ) . '</a> '
			. '<a class="button-link" style="margin-left:10px" href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Dismiss', 'countervane' ) . '</a></p></div>';
	}

	/**
	 * Hides the setup notice for the current user.
	 */
	public function dismiss_setup() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'countervane' ) );
		}
		check_admin_referer( 'countervane_dismiss_setup' );
		update_user_meta( get_current_user_id(), 'countervane_setup_dismissed', 1 );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Settings link (and, without Pro, a link to learn about Pro) on the Plugins screen.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public function action_links( $links ) {
		$extra = array( '<a href="' . esc_url( $this->page_url() ) . '">' . esc_html__( 'Settings', 'countervane' ) . '</a>' );
		if ( ! class_exists( 'Countervane_Pro' ) ) {
			$extra[] = '<a href="' . esc_url( COUNTERVANE_PRO_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Go Pro', 'countervane' ) . '</a>';
		}
		return array_merge( $extra, $links );
	}

	/**
	 * URL that reopens the catalog preview.
	 *
	 * @param array $args Extra query args.
	 * @return string
	 */
	private function preview_url( array $args = array() ) {
		return $this->page_url(
			array_merge(
				array(
					'countervane_preview' => 1,
					'_wpnonce'            => wp_create_nonce( 'countervane_preview' ),
				),
				$args
			)
		);
	}

	/**
	 * Stops unless the user may manage WooCommerce and the nonce is valid.
	 *
	 * @param string $action Nonce action.
	 */
	private function guard( $action ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'countervane' ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Saves the product links chosen in the preview table.
	 */
	public function handle_save_links() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'countervane' ) );
		}
		check_admin_referer( 'countervane_save_links' );

		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized per value below.
		$present = isset( $_POST['countervane_present'] ) && is_array( $_POST['countervane_present'] ) ? wp_unslash( $_POST['countervane_present'] ) : array();
		$links   = isset( $_POST['countervane_link'] ) && is_array( $_POST['countervane_link'] ) ? wp_unslash( $_POST['countervane_link'] ) : array();
		$current = isset( $_POST['countervane_current'] ) && is_array( $_POST['countervane_current'] ) ? wp_unslash( $_POST['countervane_current'] ) : array();
		$create  = isset( $_POST['countervane_create'] ) && is_array( $_POST['countervane_create'] ) ? wp_unslash( $_POST['countervane_create'] ) : array();
		// phpcs:enable
		$rows    = $this->cached_rows();
		$by_vid  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$by_vid[ $row['variation_id'] ] = $row;
		}
		$changed = 0;

		foreach ( array_keys( $present ) as $variation_id ) {
			$variation_id = sanitize_text_field( $variation_id );
			if ( '' === $variation_id ) {
				continue;
			}
			if ( ! empty( $create[ $variation_id ] ) && isset( $by_vid[ $variation_id ] ) ) {
				$row  = $by_vid[ $variation_id ];
				$name = $row['item_name'] . ( $row['has_variations'] ? ' – ' . $row['variation_name'] : '' );
				if ( Countervane_Sync::create_product( $variation_id, $name, $row['price'], $row['stock'] ) ) {
					++$changed;
				}
				continue;
			}
			$product_id = isset( $links[ $variation_id ] ) ? absint( $links[ $variation_id ] ) : 0;
			$before     = isset( $current[ $variation_id ] ) ? absint( $current[ $variation_id ] ) : 0;
			if ( $product_id === $before ) {
				continue;
			}
			if ( $product_id ) {
				Countervane_Sync::link( $variation_id, $product_id );
			} else {
				Countervane_Sync::unlink( $variation_id );
			}
			Countervane_Sync::remember( array( $variation_id ) );
			++$changed;
		}

		$back = array( 'countervane_links_saved' => $changed );
		foreach ( array( 'sb_page', 'sb_filter' ) as $key ) {
			if ( isset( $_POST[ $key ] ) ) {
				$back[ $key ] = sanitize_key( wp_unslash( $_POST[ $key ] ) );
			}
		}
		wp_safe_redirect( $this->preview_url( $back ) );
		exit;
	}

	/**
	 * Square catalog rows for the preview, cached for 15 minutes per user so paging is fast.
	 *
	 * @param bool $refresh Fetch from Square again.
	 * @return array|WP_Error|null Null when nothing is cached and no refresh was asked.
	 */
	private function cached_rows( $refresh = false ) {
		$key  = 'countervane_rows_' . get_current_user_id();
		$rows = $refresh ? false : get_transient( $key );
		if ( false === $rows ) {
			if ( ! $refresh ) {
				return null;
			}
			$location_id = Countervane_Settings::get( 'location_id' );
			$rows        = Countervane_Catalog::preview( Countervane_Settings::client(), $location_id );
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}
			set_transient( $key, $rows, 15 * MINUTE_IN_SECONDS );
		}
		Countervane_Catalog::match_all( $rows ); // Links may have changed since caching.
		return $rows;
	}

	/**
	 * Copies Square stock to WooCommerce now.
	 */
	public function handle_sync() {
		$this->guard( 'countervane_sync' );

		$location_id = Countervane_Settings::get( 'location_id' );
		$rows        = '' === $location_id
			? new WP_Error( 'countervane_no_location', __( 'Choose and save a location first.', 'countervane' ) )
			: Countervane_Catalog::preview( Countervane_Settings::client(), $location_id );

		$report = is_wp_error( $rows ) ? array( 'error' => $rows->get_error_message() ) : Countervane_Sync::run( $rows );
		Countervane_Sync::record( $report, 'manual' );
		set_transient( 'countervane_report_' . get_current_user_id(), $report, 5 * MINUTE_IN_SECONDS );

		wp_safe_redirect( $this->preview_url( array( 'countervane_synced' => 1 ) ) );
		exit;
	}

	/**
	 * Warns when the official "WooCommerce Square" plugin is also syncing products, since two
	 * syncs would overwrite each other's stock.
	 */
	private function render_conflict_warning() {
		$square = get_option( 'wc_square_settings', array() );
		$sor    = is_array( $square ) && isset( $square['system_of_record'] ) ? (string) $square['system_of_record'] : '';
		if ( ! class_exists( 'WooCommerce\\Square\\Plugin' ) || '' === $sor || 'disabled' === $sor || ! taxonomy_exists( 'wc_square_synced' ) ) {
			return;
		}

		// Only a problem for products both plugins manage: linked here AND marked "Sync with Square" there.
		global $wpdb;
		$linked  = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", COUNTERVANE_META_VARIATION_ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$parents = array();
		foreach ( $linked as $id ) {
			$parent    = (int) wp_get_post_parent_id( (int) $id );
			$parents[] = $parent ? $parent : (int) $id;
		}
		$both = array();
		foreach ( array_unique( $parents ) as $id ) {
			if ( has_term( 'yes', 'wc_square_synced', $id ) ) {
				$both[] = $id;
			}
		}
		if ( ! $both ) {
			return;
		}

		$names = array_map( 'get_the_title', array_slice( $both, 0, 5 ) );
		echo '<div class="notice notice-error inline"><p><strong>' . esc_html__( 'Two plugins are syncing the same products.', 'countervane' ) . '</strong> ';
		printf(
			/* translators: 1: number of products, 2: product names */
			esc_html__( '%1$d product(s) are also marked "Sync with Square" in the WooCommerce Square plugin (%2$s). Both plugins would overwrite each other\'s stock. Untick "Sync with Square" on these products, or turn that plugin\'s sync off in WooCommerce → Settings → Square.', 'countervane' ),
			count( $both ),
			esc_html( implode( ', ', $names ) . ( count( $both ) > 5 ? ', …' : '' ) )
		);
		echo '</p></div>';
	}

	/**
	 * Connect / connected / reconnect box.
	 *
	 * @param array $settings Settings.
	 * @param bool  $is_oauth Connected with the Connect button.
	 */
	private function render_connect_box( array $settings, $is_oauth ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only flags.
		if ( isset( $_GET['countervane_oauth_error'] ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Could not connect to Square:', 'countervane' ) . ' ' . esc_html( sanitize_text_field( wp_unslash( $_GET['countervane_oauth_error'] ) ) ) . '</p></div>';
		}
		if ( isset( $_GET['countervane_connected'] ) ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Connected to Square. Now choose your location below and save.', 'countervane' ) . '</p></div>';
		}
		if ( isset( $_GET['countervane_disconnected'] ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Disconnected. To also remove access on Square\'s side, open Square Dashboard → Account & Settings → App integrations.', 'countervane' ) . '</p></div>';
		}
		// phpcs:enable

		echo '<div class="card" style="max-width:780px;margin:1em 0;padding:12px 16px">';
		if ( '1' === $settings['needs_reconnect'] ) {
			echo '<p style="color:#b32d2e"><strong>' . esc_html__( 'Square access has expired. Click Connect with Square to reconnect. Syncing is paused until then.', 'countervane' ) . '</strong></p>';
		}

		if ( $is_oauth && '1' !== $settings['needs_reconnect'] ) {
			echo '<p><span class="dashicons dashicons-yes-alt" style="color:#008a20"></span> ';
			printf(
				/* translators: 1: environment, 2: merchant ID */
				esc_html__( 'Connected with Square (%1$s), account %2$s.', 'countervane' ),
				esc_html( $settings['environment'] ),
				'<code>' . esc_html( $settings['merchant_id'] ) . '</code>'
			);
			echo '<br /><small>';
			printf(
				/* translators: %s: date */
				esc_html__( 'Access renews automatically. Current access valid until %s.', 'countervane' ),
				esc_html( wp_date( get_option( 'date_format' ), (int) $settings['expires_at'] ) )
			);
			echo '</small></p>';
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Disconnect from Square? Syncing stops until you connect again.', 'countervane' ) ); ?>');">
				<input type="hidden" name="action" value="countervane_disconnect" />
				<?php wp_nonce_field( 'countervane_disconnect' ); ?>
				<?php submit_button( __( 'Disconnect', 'countervane' ), 'secondary small', 'submit', false ); ?>
			</form>
			<?php
		} else {
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="countervane_oauth_start" />
				<?php wp_nonce_field( 'countervane_oauth_start' ); ?>
				<p><?php esc_html_e( 'Connect your Square account. You will approve access on Square and come straight back here.', 'countervane' ); ?></p>
				<p>
					<select name="environment">
						<option value="production" <?php selected( $settings['environment'], 'production' ); ?>><?php esc_html_e( 'Live Square account', 'countervane' ); ?></option>
						<option value="sandbox" <?php selected( $settings['environment'], 'sandbox' ); ?>><?php esc_html_e( 'Square sandbox (testing)', 'countervane' ); ?></option>
					</select>
					<?php submit_button( __( 'Connect with Square', 'countervane' ), 'primary', 'submit', false ); ?>
				</p>
				<?php if ( 'token' === $settings['auth_type'] ) : ?>
					<p class="description"><?php esc_html_e( 'Currently using a pasted access token (Advanced). Connecting replaces it.', 'countervane' ); ?></p>
				<?php endif; ?>
			</form>
			<?php
		}
		echo '</div>';
	}

	/**
	 * One-line status of the most recent sync.
	 */
	private function render_last_sync() {
		$last = get_option( 'countervane_last_sync' );
		if ( ! is_array( $last ) || empty( $last['time'] ) ) {
			echo '<p class="description">' . esc_html__( 'No sync has run yet.', 'countervane' ) . '</p>';
			return;
		}
		$ago    = human_time_diff( (int) $last['time'] );
		$source = 'auto' === $last['source'] ? __( 'automatic', 'countervane' ) : __( 'manual', 'countervane' );
		$report = isset( $last['report'] ) ? $last['report'] : array();

		if ( isset( $report['error'] ) ) {
			/* translators: 1: automatic/manual, 2: time ago, 3: error */
			$text = sprintf( __( 'Last %1$s sync %2$s ago failed: %3$s', 'countervane' ), $source, $ago, $report['error'] );
		} else {
			/* translators: 1: automatic/manual, 2: time ago, 3: updated count, 4: skipped count */
			$text = sprintf( __( 'Last %1$s sync %2$s ago: %3$d updated, %4$d skipped.', 'countervane' ), $source, $ago, count( $report['updated'] ), count( $report['skipped'] ) );
		}
		$next = function_exists( 'as_next_scheduled_action' ) ? as_next_scheduled_action( Countervane_Sync::HOOK, array(), Countervane_Sync::GROUP ) : false;
		if ( is_int( $next ) ) {
			/* translators: %s: time until next run */
			$text .= ' ' . sprintf( __( 'Next run in about %s.', 'countervane' ), human_time_diff( time(), max( time(), $next ) ) );
		}
		echo '<p class="description">' . esc_html( $text ) . ' <a href="#countervane-history">' . esc_html__( 'See details', 'countervane' ) . '</a></p>';
	}

	/**
	 * Sync history table: what each run changed or skipped, and why.
	 */
	private function render_history() {
		$log = Countervane_Sync::history();
		$types = array(
			'auto'   => __( 'Automatic sync', 'countervane' ),
			'manual' => __( 'Manual sync', 'countervane' ),
			'create' => __( 'Product created', 'countervane' ),
			'push'   => __( 'WooCommerce → Square', 'countervane' ),
			'auth'   => __( 'Square connection', 'countervane' ),
		);
		?>
		<h2 id="countervane-history"><?php esc_html_e( '4. Sync history', 'countervane' ); ?></h2>
		<?php if ( ! $log ) : ?>
			<p><?php esc_html_e( 'Nothing has run yet.', 'countervane' ); ?></p>
			<?php return; ?>
		<?php endif; ?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th style="width:160px"><?php esc_html_e( 'When', 'countervane' ); ?></th>
					<th style="width:140px"><?php esc_html_e( 'Type', 'countervane' ); ?></th>
					<th style="width:220px"><?php esc_html_e( 'Result', 'countervane' ); ?></th>
					<th><?php esc_html_e( 'Details', 'countervane' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $log as $entry ) : ?>
				<?php
				$report  = isset( $entry['report'] ) && is_array( $entry['report'] ) ? $entry['report'] : array();
				$updated = isset( $report['updated'] ) ? (array) $report['updated'] : array();
				$skipped = isset( $report['skipped'] ) ? (array) $report['skipped'] : array();
				$type    = isset( $types[ $entry['source'] ] ) ? $types[ $entry['source'] ] : $entry['source'];
				?>
				<tr>
					<td>
						<?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $entry['time'] ) ); ?>
						<br /><small>
						<?php
						/* translators: %s: time ago */
						printf( esc_html__( '%s ago', 'countervane' ), esc_html( human_time_diff( (int) $entry['time'] ) ) );
						?>
						</small>
					</td>
					<td><?php echo esc_html( $type ); ?></td>
					<td>
						<?php if ( isset( $report['error'] ) ) : ?>
							<span style="color:#b32d2e"><?php esc_html_e( 'Failed', 'countervane' ); ?></span>
						<?php elseif ( in_array( $entry['source'], array( 'create', 'push' ), true ) ) : ?>
							<span style="color:#008a20"><?php esc_html_e( 'Done', 'countervane' ); ?></span>
						<?php elseif ( Countervane_Sync::is_no_change( $entry ) ) : ?>
							<?php esc_html_e( 'Up to date', 'countervane' ); ?>
						<?php else : ?>
							<?php
							/* translators: 1: updated, 2: already correct, 3: skipped */
							printf( esc_html__( '%1$d updated, %2$d already correct, %3$d skipped', 'countervane' ), count( $updated ), isset( $report['unchanged'] ) ? (int) $report['unchanged'] : 0, count( $skipped ) );
							?>
						<?php endif; ?>
					</td>
					<td>
						<?php if ( isset( $report['error'] ) ) : ?>
							<?php echo esc_html( $report['error'] ); ?>
						<?php elseif ( Countervane_Sync::is_no_change( $entry ) ) : ?>
							<span style="color:#646970">
							<?php
							if ( empty( $report['unchanged'] ) ) {
								esc_html_e( 'No changes – no linked items to sync.', 'countervane' );
							} else {
								/* translators: %d: number of items */
								printf( esc_html( _n( 'No changes – %d item already in sync.', 'No changes – all %d items already in sync.', (int) $report['unchanged'], 'countervane' ) ), (int) $report['unchanged'] );
							}
							if ( ! empty( $entry['repeats'] ) && $entry['repeats'] > 1 ) {
								echo ' ';
								/* translators: 1: number of checks, 2: time since first check */
								printf( esc_html__( '(checked %1$d times over the last %2$s)', 'countervane' ), (int) $entry['repeats'], esc_html( human_time_diff( (int) $entry['since'] ) ) );
							}
							?>
							</span>
						<?php else : ?>
							<?php $this->render_lines( $updated, $skipped ); ?>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Report lines: the first 10, the rest folded away.
	 *
	 * @param string[] $updated Changes.
	 * @param string[] $skipped Skips and warnings.
	 */
	private function render_lines( array $updated, array $skipped ) {
		$lines = array();
		foreach ( $updated as $line ) {
			$lines[] = '<div>✅ ' . esc_html( $line ) . '</div>';
		}
		foreach ( $skipped as $line ) {
			$lines[] = '<div style="color:#996800">⚠️ ' . esc_html( $line ) . '</div>';
		}
		echo implode( '', array_slice( $lines, 0, 10 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		if ( count( $lines ) > 10 ) {
			/* translators: %d: number of hidden lines */
			echo '<details><summary style="cursor:pointer;color:#2271b1">' . esc_html( sprintf( __( 'Show %d more', 'countervane' ), count( $lines ) - 10 ) ) . '</summary>';
			echo implode( '', array_slice( $lines, 10 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			echo '</details>';
		}
	}

	/**
	 * Shows the result of the last sync, once.
	 */
	private function render_sync_report() {
		if ( empty( $_GET['countervane_synced'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$key    = 'countervane_report_' . get_current_user_id();
		$report = get_transient( $key );
		delete_transient( $key );
		if ( ! is_array( $report ) ) {
			return;
		}
		if ( isset( $report['error'] ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $report['error'] ) . '</p></div>';
			return;
		}
		echo '<div class="notice notice-success inline"><p><strong>';
		/* translators: 1: updated count, 2: unchanged count, 3: skipped count */
		printf( esc_html__( 'Sync finished: %1$d updated, %2$d already correct, %3$d skipped.', 'countervane' ), count( $report['updated'] ), (int) $report['unchanged'], count( $report['skipped'] ) );
		echo '</strong></p>';
		if ( $report['updated'] || $report['skipped'] ) {
			$this->render_lines( $report['updated'], $report['skipped'] );
		}
		echo '</div>';
	}

	/**
	 * Saves the connection form.
	 */
	public function handle_save() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'countervane' ) );
		}
		check_admin_referer( 'countervane_save_settings' );

		$input = isset( $_POST['countervane'] ) && is_array( $_POST['countervane'] )
			? wp_unslash( $_POST['countervane'] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in Countervane_Settings::save().
			: array();

		Countervane_Settings::save( $input );
		Countervane_Sync::reschedule();

		wp_safe_redirect( $this->page_url( array( 'countervane_saved' => 1 ) ) );
		exit;
	}

	/**
	 * Returns locations, cached for 10 minutes.
	 *
	 * @return array|WP_Error
	 */
	private function locations() {
		$cached = get_transient( 'countervane_locations' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$locations = Countervane_Settings::client()->list_locations();
		if ( ! is_wp_error( $locations ) ) {
			set_transient( 'countervane_locations', $locations, 10 * MINUTE_IN_SECONDS );
		}
		return $locations;
	}

	/**
	 * Renders the page.
	 */
	public function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$settings  = Countervane_Settings::all();
		$has_token = Countervane_Settings::has_token();
		$is_oauth  = 'oauth' === $settings['auth_type'];
		$locations = $has_token ? $this->locations() : array();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Countervane', 'countervane' ); ?></h1>

			<?php if ( isset( $_GET['countervane_saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'countervane' ); ?></p></div>
			<?php endif; ?>

			<?php $this->render_conflict_warning(); ?>

			<h2><?php esc_html_e( '1. Connection', 'countervane' ); ?></h2>

			<?php if ( $has_token ) : ?>
				<?php if ( is_wp_error( $locations ) ) : ?>
					<div class="notice notice-error inline"><p>
						<?php
						/* translators: %s: error message from Square */
						printf( esc_html__( 'Could not reach Square: %s', 'countervane' ), esc_html( $locations->get_error_message() ) );
						?>
					</p></div>
				<?php else : ?>
					<div class="notice notice-success inline"><p>
						<?php
						/* translators: 1: environment, 2: number of locations */
						printf( esc_html__( 'Connected to Square (%1$s). %2$d location(s) found.', 'countervane' ), esc_html( $settings['environment'] ), count( $locations ) );
						?>
					</p></div>
				<?php endif; ?>
			<?php endif; ?>

			<?php $this->render_connect_box( $settings, $is_oauth ); ?>
			<?php
			if ( class_exists( 'Countervane_Dev_Tools' ) ) {
				Countervane_Dev_Tools::render();
			}
			?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="countervane_save_settings" />
				<?php wp_nonce_field( 'countervane_save_settings' ); ?>
				<table class="form-table" role="presentation">
					<?php if ( $has_token && ! is_wp_error( $locations ) && $locations ) : ?>
					<tr>
						<th scope="row"><label for="countervane-location"><?php esc_html_e( 'Location', 'countervane' ); ?></label></th>
						<td>
							<select id="countervane-location" name="countervane[location_id]">
								<option value=""><?php esc_html_e( 'Choose a location', 'countervane' ); ?></option>
								<?php foreach ( $locations as $location ) : ?>
									<option value="<?php echo esc_attr( $location['id'] ); ?>" <?php selected( $settings['location_id'], $location['id'] ); ?>>
										<?php echo esc_html( isset( $location['name'] ) ? $location['name'] : $location['id'] ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Stock is read from this location.', 'countervane' ); ?></p>
						</td>
					</tr>
					<?php endif; ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Automatic sync', 'countervane' ); ?></th>
						<td>
							<?php if ( class_exists( 'Countervane_Pro' ) ) : ?>
							<label>
								<input type="checkbox" name="countervane[auto_sync]" value="1" <?php checked( $settings['auto_sync'], '1' ); ?> />
								<?php esc_html_e( 'Copy Square stock to WooCommerce automatically (usually within a minute or two)', 'countervane' ); ?>
							</label>
							<?php else : ?>
							<p><?php esc_html_e( 'Sales in WooCommerce reach Square straight away. Sales in your Square store reach WooCommerce when you click "Sync stock now".', 'countervane' ); ?>
								<br /><span class="description"><?php esc_html_e( 'Countervane Pro does this automatically, usually within a minute or two.', 'countervane' ); ?>
								<a href="<?php echo esc_url( COUNTERVANE_PRO_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Learn more – free 30-day trial, no card needed', 'countervane' ); ?></a></span></p>
							<?php endif; ?>
							<?php $this->render_last_sync(); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="countervane-price-sync"><?php esc_html_e( 'Prices', 'countervane' ); ?></label></th>
						<td>
							<select id="countervane-price-sync" name="countervane[price_sync]">
								<option value="missing" <?php selected( $settings['price_sync'], 'missing' ); ?>><?php esc_html_e( 'Fill in missing WooCommerce prices from Square (recommended)', 'countervane' ); ?></option>
								<option value="always" <?php selected( $settings['price_sync'], 'always' ); ?>><?php esc_html_e( 'Always copy the Square price to WooCommerce', 'countervane' ); ?></option>
								<option value="off" <?php selected( $settings['price_sync'], 'off' ); ?>><?php esc_html_e( 'Do not change WooCommerce prices', 'countervane' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Sets the regular price only; sale prices are never changed.', 'countervane' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="countervane-new-items"><?php esc_html_e( 'New Square items', 'countervane' ); ?></label></th>
						<td>
							<select id="countervane-new-items" name="countervane[new_items]">
								<option value="draft" <?php selected( $settings['new_items'], 'draft' ); ?>><?php esc_html_e( 'Create in WooCommerce as draft (recommended)', 'countervane' ); ?></option>
								<option value="publish" <?php selected( $settings['new_items'], 'publish' ); ?>><?php esc_html_e( 'Create in WooCommerce and publish', 'countervane' ); ?></option>
								<option value="ignore" <?php selected( $settings['new_items'], 'ignore' ); ?>><?php esc_html_e( 'Do nothing – I will link them myself', 'countervane' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Applied on each sync. A product with the same name is linked instead of duplicated. Each Square item is handled once, so deleted or unlinked products are not recreated.', 'countervane' ); ?></p>
						</td>
					</tr>
				</table>

				<details style="margin:1em 0">
					<summary style="cursor:pointer"><?php esc_html_e( 'Advanced: access token and developer settings', 'countervane' ); ?></summary>
					<table class="form-table" role="presentation">
						<?php if ( ! $is_oauth ) : ?>
						<tr>
							<th scope="row"><label for="countervane-environment"><?php esc_html_e( 'Environment', 'countervane' ); ?></label></th>
							<td>
								<select id="countervane-environment" name="countervane[environment]">
									<option value="sandbox" <?php selected( $settings['environment'], 'sandbox' ); ?>><?php esc_html_e( 'Sandbox (testing)', 'countervane' ); ?></option>
									<option value="production" <?php selected( $settings['environment'], 'production' ); ?>><?php esc_html_e( 'Production (live)', 'countervane' ); ?></option>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="countervane-token"><?php esc_html_e( 'Access token', 'countervane' ); ?></label></th>
							<td>
								<input type="password" id="countervane-token" name="countervane[access_token]" class="regular-text" autocomplete="off"
									placeholder="<?php echo esc_attr( 'token' === $settings['auth_type'] ? __( 'Saved – leave blank to keep', 'countervane' ) : '' ); ?>" />
								<p class="description"><?php esc_html_e( 'Only if you cannot use Connect with Square, e.g. a personal access token for testing.', 'countervane' ); ?></p>
							</td>
						</tr>
						<?php endif; ?>
						<?php if ( ! ( defined( 'COUNTERVANE_SQUARE_APP_ID' ) && COUNTERVANE_SQUARE_APP_ID && defined( 'COUNTERVANE_OAUTH_RELAY' ) && COUNTERVANE_OAUTH_RELAY ) ) : ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Square app (developer)', 'countervane' ); ?></th>
							<td>
								<p><label><?php esc_html_e( 'Sandbox Application ID', 'countervane' ); ?><br />
									<input type="text" class="regular-text" name="countervane[app_id_sandbox]" value="<?php echo esc_attr( $settings['app_id_sandbox'] ); ?>" placeholder="sandbox-sq0idb-…" /></label></p>
								<p><label><?php esc_html_e( 'Production Application ID', 'countervane' ); ?><br />
									<input type="text" class="regular-text" name="countervane[app_id_production]" value="<?php echo esc_attr( $settings['app_id_production'] ); ?>" placeholder="sq0idp-…" /></label></p>
								<p><label><?php esc_html_e( 'OAuth relay URL (the Redirect URL registered in the Square app)', 'countervane' ); ?><br />
									<input type="url" class="regular-text" name="countervane[relay_url]" value="<?php echo esc_attr( $settings['relay_url'] ); ?>" placeholder="https://…/" /></label></p>
								<p class="description"><?php esc_html_e( 'Set once by the plugin developer; in the released plugin these are built in.', 'countervane' ); ?></p>
							</td>
						</tr>
						<?php endif; ?>
					</table>
				</details>

				<?php submit_button( __( 'Save settings', 'countervane' ) ); ?>
			</form>

			<?php if ( $has_token && ! is_wp_error( $locations ) ) : ?>
				<h2><?php esc_html_e( '2. Catalog preview', 'countervane' ); ?></h2>
				<p><?php esc_html_e( 'Reads your Square items and stock and shows which WooCommerce product each one matches. Nothing is changed until you save links or sync.', 'countervane' ); ?></p>
				<p>
					<a class="button button-secondary" href="<?php echo esc_url( wp_nonce_url( $this->page_url( array( 'countervane_preview' => 1, 'sb_refresh' => 1 ) ), 'countervane_preview' ) ); ?>">
						<?php esc_html_e( 'Load Square catalog', 'countervane' ); ?>
					</a>
				</p>
				<?php $this->render_sync_report(); ?>
				<?php $this->maybe_render_preview( $settings['location_id'] ); ?>
				<?php $this->render_history(); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Renders the preview table when requested.
	 *
	 * @param string $location_id Selected location.
	 */
	private function maybe_render_preview( $location_id ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view; refresh is nonce-checked below.
		if ( empty( $_GET['countervane_preview'] ) ) {
			return;
		}
		if ( '' === $location_id ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Choose and save a location first, so stock can be read.', 'countervane' ) . '</p></div>';
		}

		$refresh = ! empty( $_GET['sb_refresh'] ) && isset( $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'countervane_preview' );
		$rows    = $this->cached_rows( $refresh );
		if ( null === $rows ) {
			$rows = $this->cached_rows( true );
		}
		if ( is_wp_error( $rows ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $rows->get_error_message() ) . '</p></div>';
			return;
		}
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No items found in Square.', 'countervane' ) . '</p>';
			return;
		}

		// Stock per linked product, for the "differs" filter and the table.
		$stock_of = array();
		$counts   = array(
			'all'       => count( $rows ),
			'unlinked'  => 0,
			'different' => 0,
		);
		foreach ( $rows as $i => $row ) {
			$product        = $row['match']['product_id'] ? wc_get_product( $row['match']['product_id'] ) : null;
			$stock_of[ $i ] = $product;
			if ( ! $product ) {
				++$counts['unlinked'];
			} elseif ( null !== $row['stock'] && ( ! $product->managing_stock() || wc_stock_amount( $product->get_stock_quantity() ) !== wc_stock_amount( $row['stock'] ) ) ) {
				++$counts['different'];
			}
		}

		$filter = isset( $_GET['sb_filter'] ) ? sanitize_key( wp_unslash( $_GET['sb_filter'] ) ) : 'all';
		$filter = isset( $counts[ $filter ] ) ? $filter : 'all';
		$search = isset( $_GET['sb_s'] ) ? sanitize_text_field( wp_unslash( $_GET['sb_s'] ) ) : '';
		// phpcs:enable

		$shown = array();
		foreach ( $rows as $i => $row ) {
			$product = $stock_of[ $i ];
			if ( 'unlinked' === $filter && $product ) {
				continue;
			}
			if ( 'different' === $filter && ( ! $product || null === $row['stock'] || ( $product->managing_stock() && wc_stock_amount( $product->get_stock_quantity() ) === wc_stock_amount( $row['stock'] ) ) ) ) {
				continue;
			}
			if ( '' !== $search && false === stripos( $row['item_name'] . ' ' . $row['variation_name'] . ' ' . $row['sku'], $search ) ) {
				continue;
			}
			$shown[] = $i;
		}

		$per_page = 50;
		$pages    = max( 1, (int) ceil( count( $shown ) / $per_page ) );
		$page     = isset( $_GET['sb_page'] ) ? min( $pages, max( 1, absint( $_GET['sb_page'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$shown    = array_slice( $shown, ( $page - 1 ) * $per_page, $per_page );

		$labels = array(
			'linked' => __( 'Linked', 'countervane' ),
			'sku'    => __( 'Matched by SKU', 'countervane' ),
			'none'   => __( 'Not linked yet', 'countervane' ),
		);
		$names  = array(
			'all'       => __( 'All', 'countervane' ),
			'unlinked'  => __( 'Not linked', 'countervane' ),
			'different' => __( 'Stock differs', 'countervane' ),
		);

		if ( isset( $_GET['countervane_links_saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			/* translators: %d: number of links changed */
			echo '<div class="notice notice-success inline"><p>' . esc_html( sprintf( __( 'Links saved (%d changed).', 'countervane' ), absint( $_GET['countervane_links_saved'] ) ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		?>
		<ul class="subsubsub" style="float:none;margin:8px 0">
			<?php
			$links = array();
			foreach ( $names as $key => $label ) {
				$links[] = sprintf(
					'<li><a href="%s" %s>%s <span class="count">(%d)</span></a>',
					esc_url( $this->preview_url( array( 'sb_filter' => $key ) ) ),
					$filter === $key ? 'class="current" aria-current="page"' : '',
					esc_html( $label ),
					(int) $counts[ $key ]
				);
			}
			echo implode( ' | </li>', $links ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			?>
		</ul>
		<form method="get" style="margin:0 0 8px">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>" />
			<input type="hidden" name="countervane_preview" value="1" />
			<input type="hidden" name="sb_filter" value="<?php echo esc_attr( $filter ); ?>" />
			<input type="search" name="sb_s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search name or SKU', 'countervane' ); ?>" />
			<?php submit_button( __( 'Search', 'countervane' ), 'secondary', '', false ); ?>
		</form>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="countervane_save_links" />
		<input type="hidden" name="sb_page" value="<?php echo esc_attr( $page ); ?>" />
		<input type="hidden" name="sb_filter" value="<?php echo esc_attr( $filter ); ?>" />
		<?php wp_nonce_field( 'countervane_save_links' ); ?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Square item', 'countervane' ); ?></th>
					<th><?php esc_html_e( 'Variation', 'countervane' ); ?></th>
					<th><?php esc_html_e( 'SKU', 'countervane' ); ?></th>
					<th><?php esc_html_e( 'Price', 'countervane' ); ?></th>
					<th><?php esc_html_e( 'Square stock', 'countervane' ); ?></th>
					<th style="width:320px"><?php esc_html_e( 'WooCommerce product', 'countervane' ); ?></th>
					<th><?php esc_html_e( 'WooCommerce stock', 'countervane' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php if ( ! $shown ) : ?>
				<tr><td colspan="7"><?php esc_html_e( 'Nothing to show for this filter.', 'countervane' ); ?></td></tr>
			<?php endif; ?>
			<?php
			$suggested_ids = array(); // Products already shown as a match are never suggested again.
			foreach ( $stock_of as $matched ) {
				if ( $matched ) {
					$suggested_ids[ $matched->get_id() ] = true;
				}
			}
			?>
			<?php foreach ( $shown as $i ) : ?>
				<?php
				$row        = $rows[ $i ];
				$product    = $stock_of[ $i ];
				$vid        = $row['variation_id'];
				$current_id = $product ? $product->get_id() : 0;
				// Unlinked item with a same-name product: pre-select it so one click on "Save links" links it.
				$suggested = null;
				if ( ! $product && ! $row['has_variations'] ) {
					$suggest_id = Countervane_Sync::find_by_name( $row['item_name'] );
					if ( $suggest_id && ! isset( $suggested_ids[ $suggest_id ] ) ) {
						$suggested                    = wc_get_product( $suggest_id );
						$suggested_ids[ $suggest_id ] = true;
					}
				}
				?>
				<tr>
					<td><?php echo esc_html( $row['item_name'] ); ?></td>
					<td><?php echo esc_html( $row['has_variations'] ? $row['variation_name'] : '—' ); ?></td>
					<td><?php echo '' !== $row['sku'] ? esc_html( $row['sku'] ) : '<em>' . esc_html__( 'none', 'countervane' ) . '</em>'; ?></td>
					<td><?php echo null === $row['price'] ? '—' : esc_html( number_format_i18n( $row['price'], 2 ) . ' ' . $row['currency'] ); ?></td>
					<td><?php echo null === $row['stock'] ? '<em>' . esc_html__( 'not tracked', 'countervane' ) . '</em>' : esc_html( wc_stock_amount( $row['stock'] ) ); ?></td>
					<td>
						<input type="hidden" name="countervane_present[<?php echo esc_attr( $vid ); ?>]" value="1" />
						<input type="hidden" name="countervane_current[<?php echo esc_attr( $vid ); ?>]" value="<?php echo esc_attr( 'linked' === $row['match']['method'] ? $current_id : 0 ); ?>" />
						<select class="wc-product-search" style="width:300px" name="countervane_link[<?php echo esc_attr( $vid ); ?>]"
							data-placeholder="<?php esc_attr_e( 'Search for a product…', 'countervane' ); ?>"
							data-action="woocommerce_json_search_products_and_variations" data-allow_clear="true">
							<?php if ( $product ) : ?>
								<option value="<?php echo esc_attr( $current_id ); ?>" selected="selected"><?php echo esc_html( wp_strip_all_tags( $product->get_formatted_name() ) ); ?></option>
							<?php elseif ( $suggested ) : ?>
								<option value="<?php echo esc_attr( $suggested->get_id() ); ?>" selected="selected"><?php echo esc_html( wp_strip_all_tags( $suggested->get_formatted_name() ) ); ?></option>
							<?php endif; ?>
						</select>
						<br /><small>
						<?php if ( $product ) : ?>
							<?php echo esc_html( $labels[ $row['match']['method'] ] ); ?> ·
							<a href="<?php echo esc_url( get_edit_post_link( $product->get_parent_id() ? $product->get_parent_id() : $product->get_id() ) ); ?>"><?php esc_html_e( 'edit product', 'countervane' ); ?></a>
						<?php elseif ( $suggested ) : ?>
							<span style="color:#996800"><?php esc_html_e( 'Same name found – click "Save links on this page" to link it', 'countervane' ); ?></span>
						<?php else : ?>
							<label><input type="checkbox" name="countervane_create[<?php echo esc_attr( $vid ); ?>]" value="1" /> <?php esc_html_e( 'Create a new WooCommerce product', 'countervane' ); ?></label>
						<?php endif; ?>
						</small>
					</td>
					<td>
						<?php
						if ( ! $product ) {
							echo '—';
						} elseif ( $product->managing_stock() ) {
							$wc_qty = wc_stock_amount( $product->get_stock_quantity() );
							$differ = null !== $row['stock'] && wc_stock_amount( $row['stock'] ) !== $wc_qty;
							echo $differ ? '<strong style="color:#b32d2e">' . esc_html( $wc_qty ) . '</strong>' : esc_html( $wc_qty );
						} else {
							echo '<em>' . esc_html( $product->get_stock_status() ) . '</em>';
						}
						?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<div class="tablenav bottom">
			<div class="alignleft actions"><?php submit_button( __( 'Save links on this page', 'countervane' ), 'secondary', 'submit', false ); ?></div>
			<?php if ( $pages > 1 ) : ?>
				<div class="tablenav-pages">
					<?php
					echo wp_kses_post(
						paginate_links(
							array(
								'base'    => esc_url_raw( add_query_arg( 'sb_page', '%#%', $this->preview_url( array( 'sb_filter' => $filter, 'sb_s' => $search ) ) ) ),
								'format'  => '',
								'current' => $page,
								'total'   => $pages,
							)
						)
					);
					?>
				</div>
			<?php endif; ?>
		</div>
		</form>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="countervane_sync" />
			<?php wp_nonce_field( 'countervane_sync' ); ?>
			<h2><?php esc_html_e( '3. Sync stock', 'countervane' ); ?></h2>
			<p><?php esc_html_e( 'Copies Square stock to every linked WooCommerce product. Stock changes in WooCommerce (orders, cancellations, refunds, edits) are sent to Square automatically.', 'countervane' ); ?></p>
			<?php submit_button( __( 'Sync stock now (Square → WooCommerce)', 'countervane' ), 'primary', 'submit', false ); ?>
		</form>
		<p class="description">
			<?php
			/* translators: %d: number of variations */
			printf( esc_html__( '%d Square variation(s) read. The list is kept for 15 minutes; click "Load Square catalog" to read Square again.', 'countervane' ), count( $rows ) );
			?>
		</p>
		<?php
	}
}
