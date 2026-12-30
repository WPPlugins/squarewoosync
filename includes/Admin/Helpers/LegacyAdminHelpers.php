<?php
/**
 * LegacyAdminHelpers
 * ------------------------------------------------------------------------
 * Wraps the historical procedural helpers that live in the plugin root:
 *   • product-list “Square Product ID” filter
 *   • extra user-role check-boxes on profile screens
 *   • Tools › SquareSync page (metadata cleaners, settings)
 *   • order-item meta dump (dev aid)
 *   • DB table (re)installer after plugin update
 *
 * @package SquareWooSync\Admin\Helpers
 * @since   7.2.7
 */

namespace Pixeldev\SquareWooSync\Admin\Helpers;

use WP_Query;
use WP_User;
use Pixeldev\SquareWooSync\Square\SquareHelper;
use Pixeldev\SquareWooSync\Square\SquareImport;
use Pixeldev\SquareWooSync\Square\SquareInventory;
use Pixeldev\SquareWooSync\Tools\ApiTester;
use Pixeldev\SquareWooSync\Logger\DebugLogger;
use Pixeldev\SquareWooSync\Woo\WooImport;

defined( 'ABSPATH' ) || exit;

class LegacyAdminHelpers {

       /** Last API request data. */
       private array $api_request  = [
               'endpoint' => '',
               'method'   => 'GET',
               'body'     => '',
       ];

       /** Response from API tester. */
       private array $api_response = [];

       /** Response from refresh token test. */
       private array $refresh_test_response = [];

       /** Results from duplicate Square link scan. */
       private array $duplicate_scan_results = [];

	/**
	 * Instantiate and wire up all hooks.
	 */
	public function __construct() {

		/* ───── Products list filter + Square column ───── */
		add_action( 'restrict_manage_posts', [ $this, 'render_product_id_filter' ] );
		add_filter( 'pre_get_posts',        [ $this, 'apply_product_id_filter' ] );
		add_filter( 'manage_edit-product_columns',        [ $this, 'add_square_column' ] );
		add_action( 'manage_product_posts_custom_column', [ $this, 'render_square_column' ], 10, 2 );
		add_action( 'admin_head-edit.php',                [ $this, 'print_square_column_css' ] );

		/* ───── Orders list "Square" column (HPOS + legacy) ───── */
		add_filter( 'manage_woocommerce_page_wc-orders_columns',       [ $this, 'add_order_square_column' ] );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', [ $this, 'render_order_square_column_hpos' ], 10, 2 );
		add_filter( 'manage_edit-shop_order_columns',                  [ $this, 'add_order_square_column' ] );
		add_action( 'manage_shop_order_posts_custom_column',           [ $this, 'render_order_square_column_legacy' ], 10, 2 );
		add_action( 'admin_head',                                      [ $this, 'print_order_square_column_css' ] );

		/* ───── User-profile: additional roles ───── */
		add_action( 'show_user_profile',            [ $this, 'render_extra_roles' ] );
		add_action( 'edit_user_profile',            [ $this, 'render_extra_roles' ] );
		add_action( 'personal_options_update',      [ $this, 'save_extra_roles' ] );
		add_action( 'edit_user_profile_update',     [ $this, 'save_extra_roles' ] );

		/* ───── User-profile: Square Customer ID ───── */
		add_action( 'show_user_profile',            [ $this, 'render_square_customer_id' ] );
		add_action( 'edit_user_profile',            [ $this, 'render_square_customer_id' ] );
		add_action( 'personal_options_update',      [ $this, 'save_square_customer_id' ] );
		add_action( 'edit_user_profile_update',     [ $this, 'save_square_customer_id' ] );

		/* ───── Tools › SquareSync screen ───── */
		add_action( 'admin_menu', [ $this, 'register_tools_page' ] );

		/* ───── Dev helper: raw order-item meta ───── */
		add_action( 'woocommerce_before_order_itemmeta', [ $this, 'render_order_item_meta' ], 10, 3 );

		/* ───── Table (re)create after plugin update ───── */
		add_action( 'upgrader_process_complete', [ $this, 'after_plugin_update' ], 10, 2 );
	}

	/* --------------------------------------------------------------------- *
	 * Products list filter
	 * --------------------------------------------------------------------- */

	/**
	 * Add a “Square Product ID” dropdown to the Products admin list.
	 *
	 * @return void
	 */
	public function render_product_id_filter(): void {
		global $typenow;

		if ( 'product' !== $typenow ) {
			return;
		}

		$current = isset( $_GET['square_product_id'] ) ? sanitize_text_field( wp_unslash( $_GET['square_product_id'] ) ) : '';
		?>
		<select name="square_product_id">
			<option value=""><?php esc_html_e( 'All Square link states', 'squarewoosync' ); ?></option>
			<option value="linked" <?php selected( $current, 'linked' ); ?>>
				<?php esc_html_e( 'Linked to Square', 'squarewoosync' ); ?>
			</option>
			<option value="no_square_id" <?php selected( $current, 'no_square_id' ); ?>>
				<?php esc_html_e( 'Not linked to Square', 'squarewoosync' ); ?>
			</option>
		</select>
		<?php
	}

	/**
	 * Modify the product query based on the Square link-state filter.
	 *
	 * @param WP_Query $q .
	 * @return void
	 */
	public function apply_product_id_filter( $q ): void {
		global $typenow, $pagenow;

		if (
			! is_admin()
			|| 'product' !== $typenow
			|| 'edit.php' !== $pagenow
			|| empty( $_GET['square_product_id'] )
		) {
			return;
		}

		$state = sanitize_text_field( wp_unslash( $_GET['square_product_id'] ) );

		if ( 'no_square_id' === $state ) {
			$q->set( 'meta_query', [
				'relation' => 'OR',
				[
					'key'     => 'square_product_id',
					'compare' => 'NOT EXISTS',
				],
				[
					'key'     => 'square_product_id',
					'value'   => '',
					'compare' => '=',
				],
			] );
		} elseif ( 'linked' === $state ) {
			$q->set( 'meta_query', [
				[
					'key'     => 'square_product_id',
					'compare' => 'EXISTS',
				],
				[
					'key'     => 'square_product_id',
					'value'   => '',
					'compare' => '!=',
				],
			] );
		}
	}

	/* --------------------------------------------------------------------- *
	 * Products list "Square" column
	 * --------------------------------------------------------------------- */

	/**
	 * Inject a "Square" column into the products list table.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public function add_square_column( $columns ): array {
		$label = esc_html__( 'Square', 'squarewoosync' );
		$new   = [];
		foreach ( $columns as $key => $col_label ) {
			$new[ $key ] = $col_label;
			if ( 'sku' === $key ) {
				$new['sws_square_state'] = $label;
			}
		}
		if ( ! isset( $new['sws_square_state'] ) ) {
			$new['sws_square_state'] = $label;
		}
		return $new;
	}

	/**
	 * Print column-width CSS for the products list. The list table is
	 * `widefat fixed` (table-layout:fixed), so without an explicit width the
	 * Square column gets distributed a tiny share when many plugins add
	 * columns — and the unbreakable Square ID then wraps per character.
	 */
	public function print_square_column_css(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'edit-product' !== $screen->id ) {
			return;
		}
		echo '<style id="sws-square-col-css">
			.wp-list-table th.column-sws_square_state,
			.wp-list-table td.column-sws_square_state { width: 180px; }
			.wp-list-table td.column-sws_square_state code { word-break: keep-all; }
		</style>';
	}

	/**
	 * Render the cell for the "Square" column.
	 *
	 * @param string $column  Column slug.
	 * @param int    $post_id Product ID.
	 */
	public function render_square_column( $column, $post_id ): void {
		if ( 'sws_square_state' !== $column ) {
			return;
		}
		$square_id = get_post_meta( (int) $post_id, 'square_product_id', true );
		if ( empty( $square_id ) ) {
			echo '<span title="' . esc_attr__( 'Not linked', 'squarewoosync' ) . '" style="display:inline-block;width:10px;height:10px;border-radius:50%;background:#c3c4c7;"></span> <span style="color:#646970;">' . esc_html__( 'Not linked', 'squarewoosync' ) . '</span>';
			return;
		}

		// For variable products, count how many variations are also linked.
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( (int) $post_id ) : null;
		$detail  = '';
		$dot     = '#00a32a';
		$label   = esc_html__( 'Linked', 'squarewoosync' );

		if ( $product && $product->is_type( 'variable' ) ) {
			$children = $product->get_children();
			$total    = count( $children );
			$linked   = 0;
			foreach ( $children as $child_id ) {
				if ( ! empty( get_post_meta( (int) $child_id, 'square_product_id', true ) ) ) {
					$linked++;
				}
			}
			$detail = sprintf( ' (%d/%d)', $linked, $total );
			if ( $total > 0 && $linked < $total ) {
				$dot   = '#dba617';
				$label = esc_html__( 'Partial', 'squarewoosync' );
			}
		}

		// Build a deep link to the item in the Square Dashboard item library,
		// using the correct host for the configured environment.
		$settings  = get_option( 'square-woo-sync_settings', [] );
		$is_sandbox = is_array( $settings ) && ( $settings['environment'] ?? 'live' ) === 'sandbox';
		$dash_host  = $is_sandbox ? 'https://app.squareupsandbox.com' : 'https://app.squareup.com';
		$item_url   = $dash_host . '/dashboard/items/library/' . rawurlencode( $square_id );

		printf(
			'<span title="%1$s" style="display:inline-block;width:10px;height:10px;border-radius:50%%;background:%2$s;vertical-align:middle;"></span> <span>%3$s%4$s</span><br><a href="%5$s" target="_blank" rel="noopener noreferrer" title="%6$s"><code style="font-size:10px;color:#2271b1;">%7$s</code></a>',
			esc_attr( $square_id ),
			esc_attr( $dot ),
			esc_html( $label ),
			esc_html( $detail ),
			esc_url( $item_url ),
			esc_attr__( 'View in Square Dashboard', 'squarewoosync' ),
			esc_html( $square_id )
		);
	}

	/* --------------------------------------------------------------------- *
	 * Orders list "Square" column (HPOS + legacy post storage)
	 * --------------------------------------------------------------------- */

	/**
	 * Inject a "Square" column into the orders list table. The same filter
	 * shape is used for both HPOS (`wc-orders`) and legacy (`shop_order`)
	 * screens, so a single callback serves both.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public function add_order_square_column( $columns ): array {
		$label = esc_html__( 'Square', 'squarewoosync' );
		$new   = [];
		foreach ( $columns as $key => $col_label ) {
			$new[ $key ] = $col_label;
			// Slot the Square column right after the order total.
			if ( 'order_total' === $key ) {
				$new['sws_square_order'] = $label;
			}
		}
		if ( ! isset( $new['sws_square_order'] ) ) {
			$new['sws_square_order'] = $label;
		}
		return $new;
	}

	/**
	 * Print column-width CSS for the orders list. Mirrors the products list
	 * table which is `widefat fixed` (table-layout:fixed): without an explicit
	 * width the Square column gets a tiny share and the unbreakable Square
	 * order ID then wraps per character.
	 */
	public function print_order_square_column_css(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, [ 'edit-shop_order', 'woocommerce_page_wc-orders' ], true ) ) {
			return;
		}
		echo '<style id="sws-square-order-col-css">
			.wp-list-table th.column-sws_square_order,
			.wp-list-table td.column-sws_square_order { width: 180px; }
			.wp-list-table td.column-sws_square_order code { word-break: keep-all; }
		</style>';
	}

	/**
	 * Render the "Square" column on HPOS order screens.
	 *
	 * @param string $column Column slug.
	 * @param mixed  $order  WC_Order (or order ID on some setups).
	 */
	public function render_order_square_column_hpos( $column, $order ): void {
		if ( 'sws_square_order' !== $column ) {
			return;
		}
		if ( ! $order instanceof \WC_Order && function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( $order );
		}
		$this->render_order_square_cell( $order );
	}

	/**
	 * Render the "Square" column on legacy (post-based) order screens.
	 *
	 * @param string $column  Column slug.
	 * @param int    $post_id Order ID.
	 */
	public function render_order_square_column_legacy( $column, $post_id ): void {
		if ( 'sws_square_order' !== $column ) {
			return;
		}
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $post_id ) : null;
		$this->render_order_square_cell( $order );
	}

	/**
	 * Render the Square sync-state cell for a single order. Mirrors the tri-state
	 * dot + label + Square ID markup used by the products "Square" column.
	 *
	 * @param mixed $order WC_Order or null.
	 */
	private function render_order_square_cell( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			echo '&mdash;';
			return;
		}

		$square_order_id = $order->get_meta( 'square_order_id' );

		if ( empty( $square_order_id ) ) {
			// Not yet in Square. A recorded error takes precedence over the
			// "queued" guard (which is set before the attempt and is otherwise
			// left in place on failure), so a failed sync reads as "Failed"
			// with the reason on hover — not a stuck "Queued".
			$sync_error = $order->get_meta( '_square_sync_error' );
			if ( ! empty( $sync_error ) ) {
				printf(
					'<span title="%1$s" style="display:inline-block;width:10px;height:10px;border-radius:50%%;background:#d63638;vertical-align:middle;"></span> <span style="color:#646970;" title="%1$s">%2$s</span>',
					esc_attr( $sync_error ),
					esc_html__( 'Failed', 'squarewoosync' )
				);
			} elseif ( $order->get_meta( '_square_sync_queued' ) ) {
				echo '<span title="' . esc_attr__( 'Queued for Square sync', 'squarewoosync' ) . '" style="display:inline-block;width:10px;height:10px;border-radius:50%;background:#dba617;vertical-align:middle;"></span> <span style="color:#646970;">' . esc_html__( 'Queued', 'squarewoosync' ) . '</span>';
			} else {
				echo '<span title="' . esc_attr__( 'Not synced', 'squarewoosync' ) . '" style="display:inline-block;width:10px;height:10px;border-radius:50%;background:#c3c4c7;vertical-align:middle;"></span> <span style="color:#646970;">' . esc_html__( 'Not synced', 'squarewoosync' ) . '</span>';
			}
			return;
		}

		// Build a deep link to the order in the Square Dashboard, using the
		// correct host for the configured environment.
		$settings   = get_option( 'square-woo-sync_settings', [] );
		$is_sandbox = is_array( $settings ) && ( $settings['environment'] ?? 'live' ) === 'sandbox';
		$dash_host  = $is_sandbox ? 'https://squareupsandbox.com' : 'https://squareup.com';
		$order_url  = $dash_host . '/dashboard/sales/transactions/' . rawurlencode( $square_order_id );

		printf(
			'<span title="%1$s" style="display:inline-block;width:10px;height:10px;border-radius:50%%;background:#00a32a;vertical-align:middle;"></span> <span>%2$s</span><br><a href="%3$s" target="_blank" rel="noopener noreferrer" title="%4$s"><code style="font-size:10px;color:#2271b1;">%5$s</code></a>',
			esc_attr( $square_order_id ),
			esc_html__( 'Synced', 'squarewoosync' ),
			esc_url( $order_url ),
			esc_attr__( 'View in Square Dashboard', 'squarewoosync' ),
			esc_html( $square_order_id )
		);
	}

	/* --------------------------------------------------------------------- *
	 * Extra user roles on profile screen
	 * --------------------------------------------------------------------- */

	/**
	 * Render a check-box list of *additional* roles on the user profile page.
	 *
	 * @param WP_User $user Current user object.
	 * @return void
	 */
	public function render_extra_roles( WP_User $user ): void {

		if ( ! current_user_can( 'promote_users' ) || ! current_user_can( 'edit_user', $user->ID ) ) {
			return;
		}

		if ( ! function_exists( 'get_editable_roles' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}

		$all_roles  = get_editable_roles();
		$user_roles = $user->roles;
		$primary    = $user_roles ? (string) reset( $user_roles ) : '';
		?>
		<h2><?php esc_html_e( 'Additional Roles', 'squarewoosync' ); ?></h2>
		<table class="form-table">
			<tr>
				<th><label><?php esc_html_e( 'Roles', 'squarewoosync' ); ?></label></th>
				<td>
					<?php
					// Keeps the key present when every box is unchecked, so the
					// handler can tell "cleared" from "not on this form".
					?>
					<input type="hidden" name="squarewoosync_additional_roles[]" value="">
					<?php
					foreach ( $all_roles as $role_key => $role ) {
						if ( $role_key === $primary ) {
							continue;
						}
						$checked = in_array( $role_key, $user_roles, true );
						printf(
							'<label><input type="checkbox" name="squarewoosync_additional_roles[]" value="%1$s" %2$s> %3$s</label><br>',
							esc_attr( $role_key ),
							checked( $checked, true, false ),
							esc_html( $role['name'] )
						);
					}
					?>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Persist the additional roles after profile update.
	 *
	 * @param int $user_id User being saved.
	 */
	public function save_extra_roles( int $user_id ): void {

		// `edit_user` is satisfied by any user editing their own profile, so it
		// cannot stand alone here — role assignment needs `promote_users` too.
		if ( ! current_user_can( 'promote_users' ) || ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}

		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce(
			sanitize_key( wp_unslash( $_POST['_wpnonce'] ) ),
			'update-user_' . $user_id
		) ) {
			return;
		}

		// Absent field means the check-boxes were never rendered for this
		// request; leave the existing roles alone rather than clearing them.
		if ( ! isset( $_POST['squarewoosync_additional_roles'] ) ) {
			return;
		}

		if ( ! function_exists( 'get_editable_roles' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}

		$extra = array_intersect(
			array_map( 'sanitize_key', (array) wp_unslash( $_POST['squarewoosync_additional_roles'] ) ),
			array_keys( get_editable_roles() )
		);

		$user    = new WP_User( $user_id );
		$primary = $user->roles ? (string) reset( $user->roles ) : '';

		foreach ( $user->roles as $role ) {
			if ( $role !== $primary && ! in_array( $role, $extra, true ) ) {
				$user->remove_role( $role );
			}
		}

		foreach ( $extra as $role ) {
			if ( $role !== $primary ) {
				$user->add_role( $role );
			}
		}
	}

	/* --------------------------------------------------------------------- *
	 * Square Customer ID field
	 * --------------------------------------------------------------------- */

	/**
	 * Render the Square Customer ID field on the user profile page.
	 *
	 * @param WP_User $user Current user object.
	 * @return void
	 */
	public function render_square_customer_id( WP_User $user ): void {

		if ( ! current_user_can( 'edit_users' ) ) {
			return;
		}

		$square_customer_id = get_user_meta( $user->ID, 'square_customer_id', true );
		?>
		<h2><?php esc_html_e( 'Square Integration', 'squarewoosync' ); ?></h2>
		<table class="form-table">
			<tr>
				<th><label for="square_customer_id"><?php esc_html_e( 'Square Customer ID', 'squarewoosync' ); ?></label></th>
				<td>
					<input type="text" 
					       name="square_customer_id" 
					       id="square_customer_id" 
					       value="<?php echo esc_attr( $square_customer_id ); ?>" 
					       class="regular-text" />
					<p class="description">
						<?php esc_html_e( 'The Square Customer ID associated with this user. Leave blank to remove the association.', 'squarewoosync' ); ?>
					</p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Save or delete the Square Customer ID after profile update.
	 *
	 * @param int $user_id User being saved.
	 * @return void
	 */
	public function save_square_customer_id( int $user_id ): void {

		// Matches the render gate. `edit_user` alone would let any user rebind
		// their own account to an arbitrary Square customer record.
		if ( ! current_user_can( 'edit_users' ) || ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}

		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce(
			sanitize_key( wp_unslash( $_POST['_wpnonce'] ) ),
			'update-user_' . $user_id
		) ) {
			return;
		}

		if ( ! isset( $_POST['square_customer_id'] ) ) {
			return;
		}

		$square_customer_id = sanitize_text_field( wp_unslash( $_POST['square_customer_id'] ) );

		if ( empty( $square_customer_id ) ) {
			// Delete the meta if the field is empty
			delete_user_meta( $user_id, 'square_customer_id' );
		} else {
			// Update the meta with the new value
			update_user_meta( $user_id, 'square_customer_id', $square_customer_id );
		}
	}

	/* --------------------------------------------------------------------- *
	 * Tools › SquareSync page
	 * --------------------------------------------------------------------- */

	/** Tools-page slug. */
	private const TOOLS_SLUG = 'squarewoosync-tools';

	/**
	 * Add the Tools sub-page under “Tools”.
	 */
	public function register_tools_page(): void {
		add_management_page(
			__( 'SquareSync for Woo', 'squarewoosync' ),
			__( 'SquareSync for Woo', 'squarewoosync' ),
			'manage_options',
			self::TOOLS_SLUG,
			[ $this, 'render_tools_page' ]
		);
	}

	/**
	 * Render the tools screen.
	 *
	 * @return void
	 */
	public function render_tools_page(): void {

		$this->handle_tools_post();

		$display = get_option( 'squarewoosync_display_metadata', 'no' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'SquareSync for Woo', 'squarewoosync' ); ?></h1>

			<div class="notice notice-info inline" style="padding:12px 14px;margin:10px 0 18px;">
				<p style="margin:0;">
					<strong><?php esc_html_e( 'These tools have moved.', 'squarewoosync' ); ?></strong>
					<?php
					printf(
						/* translators: %s: link to new React Tools page */
						' ' . esc_html__( 'Find the same actions (and more) on the new %s page in the SquareSync for Woo navigation. The legacy form below stays as a fallback.', 'squarewoosync' ),
						'<a href="' . esc_url( admin_url( 'admin.php?page=' . SQUAREWOOSYNC_SLUG . '#/tools' ) ) . '">' . esc_html__( 'Tools', 'squarewoosync' ) . '</a>'
					);
					?>
				</p>
			</div>

			<form method="post">
				<?php wp_nonce_field( 'squarewoosync_tools', 'squarewoosync_nonce' ); ?>

				<label>
					<input type="checkbox" name="display_meta" value="yes" <?php checked( $display, 'yes' ); ?>>
					<?php esc_html_e( 'Display line item metadata', 'squarewoosync' ); ?>
				</label>
				<?php submit_button(); ?>

				<hr>
				<h2><?php esc_html_e( 'Remove Square Customer Metadata', 'squarewoosync' ); ?></h2>
				<p><?php esc_html_e( 'Remove all users’ square_customer_id.', 'squarewoosync' ); ?></p>
				<?php submit_button( __( 'Remove Customer Metadata', 'squarewoosync' ), 'secondary', 'remove_customer_meta' ); ?>

				<hr>
				<h2><?php esc_html_e( 'Remove Square Product Metadata', 'squarewoosync' ); ?></h2>
				<p><?php esc_html_e( 'Remove square_product_id, square_variation_id, square_locations from ALL products.', 'squarewoosync' ); ?></p>
                                <?php submit_button( __( 'Remove Product Metadata', 'squarewoosync' ), 'secondary', 'remove_product_meta' ); ?>

								<hr>
								<h2><?php esc_html_e( 'Regenerate Product Slugs', 'squarewoosync' ); ?></h2>
								<p><?php esc_html_e( 'Generate product permalinks from product titles for items that still use default slugs like “product-123”.', 'squarewoosync' ); ?></p>
								<?php submit_button( __( 'Regenerate Product Slugs', 'squarewoosync' ), 'secondary', 'regenerate_product_slugs' ); ?>

								<hr>
								<h2><?php esc_html_e( 'Reset Square Image Hashes', 'squarewoosync' ); ?></h2>
								<p><?php esc_html_e( 'Remove the cached _square_images_hash from every product. The next Square→Woo sync of each product will re-evaluate the image order and re-apply Square’s current image_ids to the WooCommerce featured image and gallery. Use this if a primary image change in Square is not propagating to WooCommerce.', 'squarewoosync' ); ?></p>
								<p class="description"><?php esc_html_e( 'No image files are re-downloaded — attachments are resolved from the existing media library by Square image ID.', 'squarewoosync' ); ?></p>
								<?php submit_button( __( 'Reset Image Hashes', 'squarewoosync' ), 'secondary', 'reset_square_image_hashes' ); ?>

                                <hr>
                                <h2><?php esc_html_e( 'Square API Request', 'squarewoosync' ); ?></h2>
                                <p><?php esc_html_e( 'Run any request against the Square API using your saved token.', 'squarewoosync' ); ?></p>

                                <table class="form-table" role="presentation">
                                        <tr>
                                                <th scope="row"><label for="api_endpoint"><?php esc_html_e( 'Endpoint', 'squarewoosync' ); ?></label></th>
                                                <td><input type="text" class="regular-text" id="api_endpoint" name="api_endpoint" value="<?php echo esc_attr( $this->api_request['endpoint'] ); ?>" placeholder="/v2/..." /></td>
                                        </tr>
                                        <tr>
                                                <th scope="row"><label for="api_method"><?php esc_html_e( 'Method', 'squarewoosync' ); ?></label></th>
                                                <td>
                                                        <select id="api_method" name="api_method">
                                                                <?php foreach ( [ 'GET', 'POST', 'PUT', 'DELETE' ] as $m ) : ?>
                                                                        <option value="<?php echo esc_attr( $m ); ?>" <?php selected( $this->api_request['method'], $m ); ?>><?php echo esc_html( $m ); ?></option>
                                                                <?php endforeach; ?>
                                                        </select>
                                                </td>
                                        </tr>
                                        <tr>
                                                <th scope="row"><label for="api_body"><?php esc_html_e( 'JSON Body', 'squarewoosync' ); ?></label></th>
                                                <td><textarea id="api_body" name="api_body" rows="5" cols="50" class="large-text code"><?php echo esc_textarea( $this->api_request['body'] ); ?></textarea></td>
                                        </tr>
                                </table>
                                <?php submit_button( __( 'Run API Request', 'squarewoosync' ), 'secondary', 'run_square_api' ); ?>

                                <?php if ( ! empty( $this->api_response ) ) : ?>
                                        <h3><?php esc_html_e( 'Response', 'squarewoosync' ); ?></h3>
                                        <pre style="background:#f9f9f9;padding:10px;max-height:400px;overflow:auto;">
<?php echo esc_html( wp_json_encode( $this->api_response, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); ?>
                                        </pre>
                                <?php endif; ?>

                                <hr>
                                <h2><?php esc_html_e( 'Test Token Refresh', 'squarewoosync' ); ?></h2>
                                <p class="description"><?php esc_html_e( 'Test the token refresh implementation. This will check the token status and attempt to refresh it if needed.', 'squarewoosync' ); ?></p>
                                
                                <?php
                                $refresh_token = \Pixeldev\SquareWooSync\Security\SquareTokenManager::get_refresh();
                                $token_data = get_option('squarewoosync_tokens', []);
                                $last_saved = isset($token_data['saved']) ? wp_date('Y-m-d H:i:s', $token_data['saved']) : 'Never';
                                
                                if ($refresh_token): ?>
                                    <table class="widefat" style="max-width:600px;margin:10px 0;">
                                        <tr>
                                            <td><strong><?php esc_html_e('Refresh Token Status:', 'squarewoosync'); ?></strong></td>
                                            <td><span style="color:green;">✓ <?php esc_html_e('Present', 'squarewoosync'); ?></span></td>
                                        </tr>
                                        <tr>
                                            <td><strong><?php esc_html_e('Last Updated:', 'squarewoosync'); ?></strong></td>
                                            <td><?php echo esc_html($last_saved); ?></td>
                                        </tr>
                                    </table>
                                <?php else: ?>
                                    <p><em><?php esc_html_e('No refresh token currently stored.', 'squarewoosync'); ?></em></p>
                                <?php endif; ?>

                                <?php submit_button( __( 'Test Token Refresh', 'squarewoosync' ), 'secondary', 'test_token_refresh' ); ?>

                                <?php if ( ! empty( $this->refresh_test_response ) ) : ?>
                                    <h3><?php esc_html_e( 'Refresh Test Response', 'squarewoosync' ); ?></h3>
                                    <pre style="background:#f9f9f9;padding:10px;max-height:400px;overflow:auto;">
<?php echo esc_html( wp_json_encode( $this->refresh_test_response, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); ?>
                                    </pre>
                                <?php endif; ?>

                                <hr>
                                <h2><?php esc_html_e( 'Scan for Duplicate Square Links', 'squarewoosync' ); ?></h2>
                                <p><?php esc_html_e( 'Scan your entire catalog for products that share the same Square Product ID. Duplicates can cause sync conflicts, inventory miscounts, and unexpected overwrites.', 'squarewoosync' ); ?></p>
                                <?php submit_button( __( 'Scan for Duplicates', 'squarewoosync' ), 'secondary', 'scan_duplicate_links' ); ?>

                                <?php if ( ! empty( $this->duplicate_scan_results ) ) : ?>
                                    <?php
                                    $total_groups   = count( $this->duplicate_scan_results );
                                    $total_products = 0;
                                    foreach ( $this->duplicate_scan_results as $g ) {
                                        $total_products += count( $g['products'] );
                                    }
                                    ?>
                                    <div class="notice notice-warning inline" style="padding:10px;margin:10px 0;">
                                        <p><strong>
                                            <?php
                                            printf(
                                                /* translators: 1: number of groups, 2: number of products */
                                                esc_html__( 'Found %1$d duplicate group(s) affecting %2$d products.', 'squarewoosync' ),
                                                $total_groups,
                                                $total_products
                                            );
                                            ?>
                                        </strong></p>
                                    </div>

                                    <?php foreach ( $this->duplicate_scan_results as $idx => $group ) : ?>
                                        <h3>
                                            <?php
                                            printf(
                                                /* translators: 1: group number, 2: total groups */
                                                esc_html__( 'Group %1$d of %2$d', 'squarewoosync' ),
                                                $idx + 1,
                                                $total_groups
                                            );
                                            ?>
                                            &mdash; <code><?php echo esc_html( $group['square_id'] ); ?></code>
                                            (<?php
                                            printf(
                                                /* translators: %d: number of products */
                                                esc_html( _n( '%d product', '%d products', count( $group['products'] ), 'squarewoosync' ) ),
                                                count( $group['products'] )
                                            );
                                            ?>)
                                        </h3>
                                        <table class="widefat striped" style="max-width:800px;margin-bottom:20px;">
                                            <thead>
                                                <tr>
                                                    <th><?php esc_html_e( 'Product', 'squarewoosync' ); ?></th>
                                                    <th><?php esc_html_e( 'Type', 'squarewoosync' ); ?></th>
                                                    <th><?php esc_html_e( 'ID', 'squarewoosync' ); ?></th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ( $group['products'] as $product ) : ?>
                                                    <tr>
                                                        <td>
                                                            <?php if ( 'product_variation' === $product['type'] ) : ?>
                                                                <?php
                                                                $parent_title = $product['parent'] ? get_the_title( $product['parent'] ) : __( 'Unknown', 'squarewoosync' );
                                                                $parent_url   = $product['parent'] ? get_edit_post_link( $product['parent'] ) : '';
                                                                ?>
                                                                <?php if ( $parent_url ) : ?>
                                                                    <?php
                                                                    printf(
                                                                        /* translators: 1: variation ID, 2: link open tag, 3: parent title, 4: link close tag */
                                                                        esc_html__( 'Variation #%1$d of %2$s%3$s%4$s', 'squarewoosync' ),
                                                                        $product['id'],
                                                                        '<a href="' . esc_url( $parent_url ) . '">',
                                                                        esc_html( $parent_title ),
                                                                        '</a>'
                                                                    );
                                                                    ?>
                                                                <?php else : ?>
                                                                    <?php
                                                                    printf(
                                                                        /* translators: 1: variation ID, 2: parent title */
                                                                        esc_html__( 'Variation #%1$d of "%2$s"', 'squarewoosync' ),
                                                                        $product['id'],
                                                                        esc_html( $parent_title )
                                                                    );
                                                                    ?>
                                                                <?php endif; ?>
                                                            <?php else : ?>
                                                                <a href="<?php echo esc_url( get_edit_post_link( $product['id'] ) ); ?>">
                                                                    <?php echo esc_html( $product['title'] ?: __( '(no title)', 'squarewoosync' ) ); ?>
                                                                </a>
                                                            <?php endif; ?>
                                                        </td>
                                                        <td><?php echo esc_html( 'product_variation' === $product['type'] ? __( 'Variation', 'squarewoosync' ) : __( 'Product', 'squarewoosync' ) ); ?></td>
                                                        <td><?php echo esc_html( $product['id'] ); ?></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    <?php endforeach; ?>

                                    <div class="notice notice-info inline" style="padding:10px;margin:10px 0;">
                                        <p>
                                            <strong><?php esc_html_e( 'How to fix:', 'squarewoosync' ); ?></strong>
                                            <?php esc_html_e( 'Edit the duplicate products and use "Remove Square Link" on the ones that should not be linked, then re-import or re-export to establish the correct link.', 'squarewoosync' ); ?>
                                        </p>
                                    </div>
                                <?php endif; ?>
                        </form>

                        <hr>
                        <h2><?php esc_html_e( 'Debug Log Viewer', 'squarewoosync' ); ?></h2>
                        <p><?php esc_html_e( 'Read the most recent entries from square-woo-sync-debug.log without FTP. Filter by event category, copy a slice for support, or clear the log entirely.', 'squarewoosync' ); ?></p>
                        <?php $this->render_debug_log_viewer(); ?>
                </div>
                <?php
        }

	/**
	 * Handle POST actions from the tools page.
	 *
	 * @return void
	 */
        private function handle_tools_post(): void {

                if ( empty( $_POST['squarewoosync_nonce'] ) || ! wp_verify_nonce( wp_unslash( $_POST['squarewoosync_nonce'] ), 'squarewoosync_tools' ) ) {
                        return;
                }

		// Save display-meta setting.
		$display = isset( $_POST['display_meta'] ) ? 'yes' : 'no';
		update_option( 'squarewoosync_display_metadata', $display );

		// Remove metadata actions.
		if ( isset( $_POST['remove_customer_meta'] ) ) {
			$this->remove_customer_meta();
			add_settings_error( 'squarewoosync', 'cust_removed', __( 'All customer metadata removed.', 'squarewoosync' ), 'updated' );
		}

                if ( isset( $_POST['remove_product_meta'] ) ) {
                        $this->remove_product_meta();
                        add_settings_error( 'squarewoosync', 'prod_removed', __( 'All product metadata removed.', 'squarewoosync' ), 'updated' );
                }

				if ( isset( $_POST['regenerate_product_slugs'] ) ) {
					$updated = $this->regenerate_product_slugs();
					add_settings_error( 'squarewoosync', 'slugs_regenerated', sprintf( __( 'Updated %d product slugs.', 'squarewoosync' ), (int) $updated ), 'updated' );
				}

				if ( isset( $_POST['reset_square_image_hashes'] ) ) {
					global $wpdb;
					$deleted = $wpdb->delete( $wpdb->postmeta, [ 'meta_key' => '_square_images_hash' ] );
					if ( false === $deleted ) {
						add_settings_error(
							'squarewoosync',
							'image_hashes_reset_failed',
							sprintf(
								/* translators: %s: database error message */
								__( 'Failed to reset image hashes: %s', 'squarewoosync' ),
								esc_html( $wpdb->last_error ?: __( 'unknown error', 'squarewoosync' ) )
							),
							'error'
						);
					} else {
						add_settings_error(
							'squarewoosync',
							'image_hashes_reset',
							sprintf(
								/* translators: %d: number of products whose image hash was cleared */
								__( 'Cleared the cached image hash on %d product(s). Re-sync them from Square to refresh the featured image and gallery order.', 'squarewoosync' ),
								(int) $deleted
							),
							'updated'
						);
					}
				}

				if ( isset( $_POST['clear_debug_log'] ) ) {
					DebugLogger::clear();
					add_settings_error( 'squarewoosync', 'log_cleared', __( 'Debug log cleared.', 'squarewoosync' ), 'updated' );
				}

                if ( isset( $_POST['run_square_api'] ) ) {
                        $this->api_request['endpoint'] = sanitize_text_field( wp_unslash( $_POST['api_endpoint'] ?? '' ) );
                        $this->api_request['method']   = strtoupper( sanitize_text_field( wp_unslash( $_POST['api_method'] ?? 'GET' ) ) );
                        $this->api_request['body']     = wp_unslash( $_POST['api_body'] ?? '' );

                        $tester              = new ApiTester();
                        $this->api_response  = $tester->run_request(
                                $this->api_request['endpoint'],
                                $this->api_request['method'],
                                $this->api_request['body']
                        );
                }

                if ( isset( $_POST['scan_duplicate_links'] ) ) {
                        $this->duplicate_scan_results = $this->scan_duplicate_square_links();
                        if ( empty( $this->duplicate_scan_results ) ) {
                                add_settings_error( 'squarewoosync', 'no_duplicates', __( 'No duplicate Square links found. Every product has a unique Square Product ID.', 'squarewoosync' ), 'updated' );
                        } else {
                                $group_count   = count( $this->duplicate_scan_results );
                                $product_count = 0;
                                foreach ( $this->duplicate_scan_results as $group ) {
                                        $product_count += count( $group['products'] );
                                }
                                add_settings_error(
                                        'squarewoosync',
                                        'duplicates_found',
                                        sprintf(
                                                /* translators: 1: number of groups, 2: number of products */
                                                __( 'Found %1$d duplicate group(s) affecting %2$d products. See details below.', 'squarewoosync' ),
                                                $group_count,
                                                $product_count
                                        ),
                                        'error'
                                );
                        }
                }

                if ( isset( $_POST['test_token_refresh'] ) ) {
                        $refresh_token = \Pixeldev\SquareWooSync\Security\SquareTokenManager::get_refresh();
                        if (!$refresh_token) {
                            $this->refresh_test_response = [
                                'success' => false,
                                'error' => 'No refresh token found'
                            ];
                        } else {
                            // Get environment setting
                            $settings = get_option('square-woo-sync_settings', []);
                            $env = ($settings['environment'] ?? 'live') === 'sandbox' ? 'sandbox' : 'live';
                            
                            // Make the refresh request
                            $response = wp_remote_post(
                                \Pixeldev\SquareWooSync\Security\SquareTokenManager::get_remote_endpoint(),
                                [
                                    'headers' => ['Content-Type' => 'application/json'],
                                    'body' => wp_json_encode(['env' => $env, 'refresh_token' => $refresh_token]),
                                    'timeout' => 20,
                                ]
                            );

                            if (is_wp_error($response)) {
                                $this->refresh_test_response = [
                                    'success' => false,
                                    'error' => $response->get_error_message()
                                ];
                            } else {
                                $code = wp_remote_retrieve_response_code($response);
                                $data = json_decode(wp_remote_retrieve_body($response), true);

                                if ($code === 200 && isset($data['access_token'], $data['refresh_token'])) {
                                    \Pixeldev\SquareWooSync\Security\SquareTokenManager::save($data['access_token'], $data['refresh_token']);
                                    $this->refresh_test_response = [
                                        'success' => true,
                                        'message' => 'Token refresh successful',
                                        'new_access_token' => substr($data['access_token'], 0, 10) . '...',
                                        'new_refresh_token' => substr($data['refresh_token'], 0, 10) . '...'
                                    ];
                                } else {
                                    $this->refresh_test_response = [
                                        'success' => false,
                                        'error' => 'Refresh failed',
                                        'code' => $code,
                                        'response' => $data
                                    ];
                                }
                            }
                        }
                }

                settings_errors( 'squarewoosync' );
        }

	/**
	 * Delete all users’ square_customer_id.
	 */
	public function remove_customer_meta(): void {

		foreach ( get_users( [ 'fields' => 'ID' ] ) as $user_id ) {
			update_user_meta( (int) $user_id, 'square_customer_id', '' );
		}
	}

	/**
	 * Delete square_* product meta keys.
	 */
	public function remove_product_meta(): int {
		global $wpdb;

		$keys  = [ 'square_product_id', 'square_variation_id', 'square_locations' ];
		$in    = "'" . implode( "','", array_map( 'esc_sql', $keys ) ) . "'";
		$table = $wpdb->postmeta;

		// Variations are stored as the `product_variation` post type and carry
		// their own square_product_id / square_variation_id meta (see
		// WooImport::* where both parent and each variation get these keys).
		// Filtering on 'product' alone left every variation's Square link behind.
		$deleted = $wpdb->query(
			"DELETE pm FROM $table pm
		     JOIN {$wpdb->posts} p ON p.ID = pm.post_id
		     WHERE p.post_type IN ('product', 'product_variation')
		       AND pm.meta_key IN ($in)"
		);

		return (int) $deleted;
	}

	/* --------------------------------------------------------------------- *
	 * Debug Log Viewer
	 * --------------------------------------------------------------------- */

	/**
	 * Render an in-page tail of the debug log with category filter and clear.
	 */
	private function render_debug_log_viewer(): void {
		$log_path     = DebugLogger::get_log_path();
		$category     = isset( $_GET['sws_log_category'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_GET['sws_log_category'] ) ) ) : '';
		$tail_lines   = isset( $_GET['sws_log_lines'] ) ? max( 50, min( 2000, (int) $_GET['sws_log_lines'] ) ) : 200;
		$lines        = self::tail_log_lines( $log_path, $tail_lines * 4 ); // grab extra to allow filtering
		$categories   = self::extract_log_categories( $lines );
		if ( '' !== $category ) {
			$lines = array_values( array_filter( $lines, function ( $line ) use ( $category ) {
				return false !== stripos( $line, '[' . $category . ']' );
			} ) );
		}
		$lines = array_slice( $lines, -$tail_lines );
		$size  = file_exists( $log_path ) ? round( filesize( $log_path ) / 1024, 1 ) : 0;
		?>
		<div class="sws-log-viewer" style="margin-top:10px;max-width:1100px;">
			<form method="get" style="margin-bottom:8px;">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::TOOLS_SLUG ); ?>">
				<label><?php esc_html_e( 'Category:', 'squarewoosync' ); ?>
					<select name="sws_log_category">
						<option value=""><?php esc_html_e( 'All', 'squarewoosync' ); ?></option>
						<?php foreach ( $categories as $cat ) : ?>
							<option value="<?php echo esc_attr( $cat ); ?>" <?php selected( $category, $cat ); ?>><?php echo esc_html( $cat ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label style="margin-left:12px;"><?php esc_html_e( 'Lines:', 'squarewoosync' ); ?>
					<select name="sws_log_lines">
						<?php foreach ( [ 100, 200, 500, 1000, 2000 ] as $n ) : ?>
							<option value="<?php echo (int) $n; ?>" <?php selected( $tail_lines, $n ); ?>><?php echo (int) $n; ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<?php submit_button( __( 'Filter', 'squarewoosync' ), 'secondary', '', false ); ?>
				<span style="margin-left:12px;color:#646970;"><?php printf( esc_html__( 'log file: %s KB', 'squarewoosync' ), esc_html( (string) $size ) ); ?></span>
			</form>

			<div style="display:flex;gap:8px;margin-bottom:8px;">
				<button type="button" class="button" id="sws-log-copy"><?php esc_html_e( 'Copy visible log', 'squarewoosync' ); ?></button>
				<button type="submit" class="button button-link-delete" name="clear_debug_log" form="sws-log-clear-form" onclick="return confirm('<?php echo esc_js( __( 'Clear the entire debug log? This cannot be undone.', 'squarewoosync' ) ); ?>');">
					<?php esc_html_e( 'Clear log', 'squarewoosync' ); ?>
				</button>
				<span class="sws-log-copy-feedback" style="align-self:center;font-size:12px;color:#007a3d;"></span>
			</div>

			<pre id="sws-log-output" style="background:#1e1e1e;color:#dcdcdc;padding:12px;max-height:480px;overflow:auto;font-size:12px;line-height:1.45;border-radius:3px;"><?php
				if ( empty( $lines ) ) {
					echo esc_html__( '(log is empty or unreadable)', 'squarewoosync' );
				} else {
					echo esc_html( implode( '', $lines ) );
				}
			?></pre>
		</div>
		<form id="sws-log-clear-form" method="post" style="display:none;">
			<?php wp_nonce_field( 'squarewoosync_tools', 'squarewoosync_nonce' ); ?>
		</form>
		<script>
		(function () {
			var btn = document.getElementById('sws-log-copy');
			if (!btn) return;
			btn.addEventListener('click', function () {
				var pre = document.getElementById('sws-log-output');
				if (!pre) return;
				var text = pre.innerText || pre.textContent || '';
				if (navigator.clipboard) {
					navigator.clipboard.writeText(text);
				} else {
					var ta = document.createElement('textarea');
					ta.value = text; document.body.appendChild(ta); ta.select();
					try { document.execCommand('copy'); } catch (e) {}
					document.body.removeChild(ta);
				}
				var fb = document.querySelector('.sws-log-copy-feedback');
				if (fb) {
					fb.textContent = '<?php echo esc_js( __( 'Copied to clipboard.', 'squarewoosync' ) ); ?>';
					setTimeout(function () { fb.textContent = ''; }, 2500);
				}
			});
		})();
		</script>
		<?php
	}

	/**
	 * Read the last N lines of a (potentially large) log file efficiently.
	 *
	 * @return string[]
	 */
	private static function tail_log_lines( string $path, int $line_count ): array {
		if ( ! file_exists( $path ) || ! is_readable( $path ) ) {
			return [];
		}
		$fh = @fopen( $path, 'rb' );
		if ( ! $fh ) {
			return [];
		}
		$buffer    = '';
		$chunk     = 8192;
		$pos       = -1;
		$lines     = 0;
		fseek( $fh, 0, SEEK_END );
		$size      = ftell( $fh );
		while ( -$pos < $size && $lines <= $line_count ) {
			$read_size = min( $chunk, $size + $pos + 1 );
			fseek( $fh, max( 0, $size + $pos - $read_size + 1 ), SEEK_SET );
			$data    = fread( $fh, $read_size );
			$buffer  = $data . $buffer;
			$lines   = substr_count( $buffer, "\n" );
			$pos    -= $read_size;
		}
		fclose( $fh );
		$arr = preg_split( "/(?<=\n)/", $buffer );
		if ( ! is_array( $arr ) ) {
			return [];
		}
		// Drop empty trailing element if present.
		if ( '' === end( $arr ) ) {
			array_pop( $arr );
		}
		return array_slice( $arr, -$line_count );
	}

	/**
	 * Pull distinct [CATEGORY] tokens from a list of log lines.
	 *
	 * @param string[] $lines
	 * @return string[]
	 */
	private static function extract_log_categories( array $lines ): array {
		$cats = [];
		foreach ( $lines as $line ) {
			if ( preg_match( '/\]\s+\S+\s+\[([A-Z0-9_]+)\]/', $line, $m ) ) {
				$cats[ $m[1] ] = true;
			}
		}
		ksort( $cats );
		return array_keys( $cats );
	}

	/**
	 * Scan for products sharing the same square_product_id.
	 *
	 * Returns an array of groups, each containing the Square Product ID
	 * and the WooCommerce products that share it. Every product is annotated
	 * with a data-richness `score` (see {@see score_product_data()}) and a
	 * `keep` flag marking the member the bulk fixer would preserve (the richest
	 * one; ties broken at random).
	 *
	 * @return array<int, array{square_id: string, products: array<int, array{id: int, title: string, type: string, parent: int, score: int, score_summary: string, keep: bool}>}>
	 */
	public function scan_duplicate_square_links(): array {
		global $wpdb;

		// Single aggregated query — DB does all the heavy lifting.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			"SELECT
				pm.meta_value AS square_id,
				GROUP_CONCAT(p.ID ORDER BY p.ID) AS post_ids,
				GROUP_CONCAT(p.post_title ORDER BY p.ID SEPARATOR '||') AS post_titles,
				GROUP_CONCAT(p.post_type ORDER BY p.ID) AS post_types,
				GROUP_CONCAT(p.post_parent ORDER BY p.ID) AS post_parents,
				COUNT(*) AS dup_count
			FROM {$wpdb->postmeta} pm
			INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			WHERE pm.meta_key = 'square_product_id'
			  AND pm.meta_value != ''
			  AND p.post_status != 'trash'
			  AND p.post_type IN ('product', 'product_variation')
			GROUP BY pm.meta_value
			HAVING dup_count > 1
			ORDER BY dup_count DESC, square_id ASC
			LIMIT 100"
		);

		if ( empty( $rows ) ) {
			return [];
		}

		$groups = [];

		foreach ( $rows as $row ) {
			$ids      = explode( ',', $row->post_ids );
			$titles   = explode( '||', $row->post_titles );
			$types    = explode( ',', $row->post_types );
			$parents  = explode( ',', $row->post_parents );
			$products = [];

			foreach ( $ids as $i => $id ) {
				$id    = (int) $id;
				$score = $this->score_product_data( $id );
				$products[] = [
					'id'            => $id,
					'title'         => $titles[ $i ] ?? '',
					'type'          => $types[ $i ] ?? '',
					'parent'        => (int) ( $parents[ $i ] ?? 0 ),
					'score'         => $score['score'],
					'score_summary' => $score['summary'],
				];
			}

			// Flag the member the bulk fixer would keep so the UI can preview
			// the keep/delete decision before the user commits to it.
			$keep_id = $this->decide_keeper( $products );
			foreach ( $products as &$product ) {
				$product['keep'] = ( (int) $product['id'] === $keep_id );
			}
			unset( $product );

			$groups[] = [
				'square_id' => $row->square_id,
				'products'  => $products,
			];
		}

		return $groups;
	}

	/**
	 * Heuristic "amount of data" score for a product or variation. Higher means
	 * a richer record. Used by the duplicate-link fixer to decide which member
	 * of a duplicate group to keep (the highest score) and which to remove.
	 *
	 * Sales and reviews are weighted heavily so a product with real order
	 * history is never discarded in favour of an emptier duplicate.
	 *
	 * @param int $id Product or variation post ID.
	 * @return array{score:int, summary:string}
	 */
	public function score_product_data( int $id ): array {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;

		if ( ! $product ) {
			// WooCommerce can't load it (deleted mid-scan, or not a WC product).
			// Fall back to a crude richness proxy: how many meta rows it has.
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$meta_count = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d",
				$id
			) );
			return [ 'score' => $meta_count, 'summary' => $meta_count . ' meta fields' ];
		}

		$score = 0;

		// Title.
		$title = (string) $product->get_name();
		if ( '' !== $title ) {
			$score += 1;
			if ( mb_strlen( $title ) > 3 ) {
				$score += 1;
			}
		}

		// Descriptions — longer copy contributes more, capped.
		$desc     = (string) $product->get_description();
		$has_desc = '' !== $desc;
		if ( $has_desc ) {
			$score += (int) min( 20, (int) ceil( mb_strlen( $desc ) / 50 ) );
		}
		$short = (string) $product->get_short_description();
		if ( '' !== $short ) {
			$score += (int) min( 10, (int) ceil( mb_strlen( $short ) / 50 ) );
		}

		// Images (featured + gallery).
		$img_count  = $product->get_image_id() ? 1 : 0;
		$img_count += count( (array) $product->get_gallery_image_ids() );
		$score     += (int) min( 18, $img_count * 3 );

		// SKU.
		$has_sku = '' !== (string) $product->get_sku();
		if ( $has_sku ) {
			$score += 3;
		}

		// Pricing.
		$has_price = '' !== (string) $product->get_regular_price();
		if ( $has_price ) {
			$score += 3;
		}
		if ( '' !== (string) $product->get_sale_price() ) {
			$score += 2;
		}

		// Stock management.
		if ( $product->get_manage_stock() ) {
			$score += 2;
			if ( null !== $product->get_stock_quantity() ) {
				$score += 1;
			}
		}

		// Taxonomy (products only — variations report none of their own).
		$cat_count = count( (array) $product->get_category_ids() );
		$score    += (int) min( 10, $cat_count * 2 );
		$score    += (int) min( 5, count( (array) $product->get_tag_ids() ) );

		// Attributes.
		$score += (int) min( 5, count( (array) $product->get_attributes() ) );

		// Variations — a populated variable product is much richer.
		$var_count = 0;
		if ( $product->is_type( 'variable' ) && method_exists( $product, 'get_children' ) ) {
			$var_count = count( (array) $product->get_children() );
			$score    += (int) min( 50, $var_count * 5 );
		}

		// Sales — weighted heavily so real order history wins ties decisively.
		$sales  = (int) $product->get_total_sales();
		$score += (int) min( 50, $sales );

		// Reviews.
		$reviews = (int) $product->get_review_count();
		$score  += (int) min( 20, $reviews * 2 );

		// A published product outranks a draft/pending duplicate.
		if ( 'publish' === $product->get_status() ) {
			$score += 5;
		}

		// Short human-readable summary of the strongest signals.
		$parts = [];
		if ( $img_count ) {
			$parts[] = $img_count . ' image' . ( 1 === $img_count ? '' : 's' );
		}
		if ( $var_count ) {
			$parts[] = $var_count . ' variations';
		}
		if ( $sales ) {
			$parts[] = $sales . ' sold';
		}
		if ( $reviews ) {
			$parts[] = $reviews . ' review' . ( 1 === $reviews ? '' : 's' );
		}
		if ( $cat_count ) {
			$parts[] = $cat_count . ' categor' . ( 1 === $cat_count ? 'y' : 'ies' );
		}
		if ( $has_sku ) {
			$parts[] = 'SKU';
		}
		if ( $has_price ) {
			$parts[] = 'price';
		}
		if ( $has_desc ) {
			$parts[] = 'description';
		}
		$summary = $parts ? implode( ' · ', $parts ) : 'no extra data';

		return [ 'score' => (int) $score, 'summary' => $summary ];
	}

	/**
	 * Pick which member of a duplicate group to keep: the highest data score,
	 * breaking ties at random (the "if identical, one at random" rule).
	 *
	 * @param array<int, array{id:int, score?:int}> $products
	 * @return int Post ID to keep (0 when the list is empty).
	 */
	private function decide_keeper( array $products ): int {
		if ( empty( $products ) ) {
			return 0;
		}

		$max = null;
		foreach ( $products as $p ) {
			$s = (int) ( $p['score'] ?? 0 );
			if ( null === $max || $s > $max ) {
				$max = $s;
			}
		}

		$tied = array_values( array_filter(
			$products,
			static function ( $p ) use ( $max ) {
				return (int) ( $p['score'] ?? 0 ) === $max;
			}
		) );

		if ( 1 === count( $tied ) ) {
			return (int) $tied[0]['id'];
		}

		// Identical richness — keep one at random.
		return (int) $tied[ random_int( 0, count( $tied ) - 1 ) ]['id'];
	}

	/**
	 * Resolve one duplicate Square link by keeping the richest member and
	 * removing the rest.
	 *
	 * "Remove" is either a move to Trash (recoverable, the default) or a
	 * permanent force-delete. The keeper is the member with the highest data
	 * score; identical scores are broken at random. The caller may pass an
	 * explicit `$keep_id` (e.g. the one previewed in the UI) — it is honoured
	 * only when it really belongs to the group, otherwise the keeper is
	 * recomputed server-side.
	 *
	 * @param string $square_id    The shared square_product_id.
	 * @param int    $keep_id      Member to keep (0 = decide automatically).
	 * @param bool   $force_delete True = permanently delete, false = move to Trash.
	 * @return array{
	 *   success:bool,
	 *   square_id:string,
	 *   message:string,
	 *   kept:?array{id:int,title:string,type:string,score:int},
	 *   deleted:array<int,array{id:int,title:string,type:string,score:int}>,
	 *   failed:array<int,array{id:int,title:string,message:string}>
	 * }
	 */
	public function fix_duplicate_square_link( string $square_id, int $keep_id = 0, bool $force_delete = false ): array {
		global $wpdb;

		$square_id = trim( $square_id );

		$result = [
			'success'   => false,
			'square_id' => $square_id,
			'message'   => '',
			'kept'      => null,
			'deleted'   => [],
			'failed'    => [],
		];

		if ( '' === $square_id ) {
			$result['message'] = 'A Square Product ID is required.';
			return $result;
		}

		// Re-read the live members of this group (mirror the scan's filters) so
		// we never act on a stale client-side snapshot.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT p.ID, p.post_title, p.post_type
			 FROM {$wpdb->postmeta} pm
			 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			 WHERE pm.meta_key = 'square_product_id'
			   AND pm.meta_value = %s
			   AND p.post_status != 'trash'
			   AND p.post_type IN ('product', 'product_variation')
			 ORDER BY p.ID ASC",
			$square_id
		) );

		if ( count( $rows ) < 2 ) {
			$result['success'] = true;
			$result['message'] = 'Already resolved — fewer than two products share this Square ID.';
			return $result;
		}

		$members = [];
		foreach ( $rows as $row ) {
			$score     = $this->score_product_data( (int) $row->ID );
			$members[] = [
				'id'    => (int) $row->ID,
				'title' => (string) $row->post_title,
				'type'  => (string) $row->post_type,
				'score' => (int) $score['score'],
			];
		}

		// Honour an explicit keep_id only if it is genuinely in this group.
		$member_ids = array_map( static fn( $m ) => (int) $m['id'], $members );
		if ( $keep_id <= 0 || ! in_array( $keep_id, $member_ids, true ) ) {
			$keep_id = $this->decide_keeper( $members );
		}

		foreach ( $members as $m ) {
			if ( $m['id'] === $keep_id ) {
				$result['kept'] = $m;
				continue;
			}

			if ( $this->delete_product_or_variation( $m['id'], $force_delete ) ) {
				$result['deleted'][] = $m;
			} else {
				$result['failed'][] = [
					'id'      => $m['id'],
					'title'   => $m['title'],
					'message' => 'WordPress refused to ' . ( $force_delete ? 'delete' : 'trash' ) . ' this item.',
				];
			}
		}

		$result['success'] = empty( $result['failed'] );
		$result['message'] = sprintf(
			'Kept "%s" (#%d); %s %d duplicate(s).',
			$result['kept']['title'] ?? ( '#' . $keep_id ),
			$keep_id,
			$force_delete ? 'deleted' : 'trashed',
			count( $result['deleted'] )
		);

		DebugLogger::log(
			'DUPLICATE_FIX',
			'Resolved duplicate Square link',
			[
				'square_id' => $square_id,
				'kept'      => $keep_id,
				'removed'   => array_column( $result['deleted'], 'id' ),
				'mode'      => $force_delete ? 'force_delete' : 'trash',
				'failed'    => array_column( $result['failed'], 'id' ),
			]
		);

		return $result;
	}

	/**
	 * Delete a product or variation, preferring WooCommerce's own delete (which
	 * clears caches and lookup tables) and falling back to core for non-WC
	 * posts. `WC_Product::delete( true )` force-deletes; `delete( false )`
	 * moves to Trash.
	 *
	 * @param int  $id           Product/variation post ID.
	 * @param bool $force_delete True to permanently delete, false to Trash.
	 * @return bool True on success.
	 */
	private function delete_product_or_variation( int $id, bool $force_delete ): bool {
		if ( function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $id );
			if ( $product ) {
				return (bool) $product->delete( $force_delete );
			}
		}

		if ( $force_delete ) {
			return (bool) wp_delete_post( $id, true );
		}
		return (bool) wp_trash_post( $id );
	}

	/**
	 * Scan a chunk of WooCommerce products/variations whose `square_product_id`
	 * no longer resolves to a real Square catalog object (deleted, archived in a
	 * way the API treats as gone, or otherwise unreachable).
	 *
	 * Paged so the UI can iterate over large stores without timing out a single
	 * request. Square's batch-retrieve accepts up to 1000 IDs per call but we
	 * cap lower so the round-trip stays snappy.
	 *
	 * @param int $offset     Starting row offset into the linked set.
	 * @param int $batch_size Max rows to fetch + verify in this call (1–1000).
	 * @return array{
	 *   missing:array<int,array{id:int,title:string,type:string,parent:int,square_id:string,edit_link:string|null}>,
	 *   checked:int,
	 *   offset:int,
	 *   next_offset:int|null,
	 *   total:int,
	 *   error:string|null
	 * }
	 */
	public function scan_orphaned_square_links( int $offset = 0, int $batch_size = 200 ): array {
		global $wpdb;

		$offset     = max( 0, $offset );
		$batch_size = max( 1, min( 1000, $batch_size ) );

		// Restrict to published products only — drafts, trash, pending, etc.
		// shouldn't appear in the scan. For variations, the parent must also be
		// published (a variation under a draft/trash parent isn't customer-facing).
		$where = "pm.meta_key = 'square_product_id'
			   AND pm.meta_value != ''
			   AND (
			       ( p.post_type = 'product' AND p.post_status = 'publish' )
			    OR ( p.post_type = 'product_variation' AND p.post_status = 'publish' AND parent.post_status = 'publish' )
			   )";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$total = (int) $wpdb->get_var(
			"SELECT COUNT(*)
			 FROM {$wpdb->postmeta} pm
			 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			 LEFT JOIN {$wpdb->posts} parent ON parent.ID = p.post_parent
			 WHERE {$where}"
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT p.ID, p.post_title, p.post_type, p.post_parent, pm.meta_value AS square_id
			 FROM {$wpdb->postmeta} pm
			 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			 LEFT JOIN {$wpdb->posts} parent ON parent.ID = p.post_parent
			 WHERE {$where}
			 ORDER BY p.ID ASC
			 LIMIT %d OFFSET %d",
			$batch_size,
			$offset
		) );

		$base = [
			'missing'     => [],
			'checked'     => 0,
			'offset'      => $offset,
			'next_offset' => null,
			'total'       => $total,
			'error'       => null,
		];

		if ( empty( $rows ) ) {
			return $base;
		}

		$base['checked'] = count( $rows );

		$unique_ids = array_values( array_unique( array_map(
			static fn( $r ) => (string) $r->square_id,
			$rows
		) ) );

		$helper   = new SquareHelper();
		$response = $helper->square_api_request(
			'/catalog/batch-retrieve',
			'POST',
			[ 'object_ids' => $unique_ids ]
		);

		$advanced_offset = $offset + count( $rows );
		$base['next_offset'] = $advanced_offset >= $total ? null : $advanced_offset;

		if ( empty( $response['success'] ) ) {
			$base['error'] = (string) ( $response['error'] ?? 'Square batch-retrieve failed.' );
			return $base;
		}

		$data  = is_array( $response['data'] ?? null ) ? $response['data'] : [];
		$found = [];
		foreach ( ( $data['objects'] ?? [] ) as $obj ) {
			if ( ! empty( $obj['id'] ) ) {
				$found[ (string) $obj['id'] ] = true;
			}
		}

		$missing = [];
		foreach ( $rows as $r ) {
			$sid = (string) $r->square_id;
			if ( isset( $found[ $sid ] ) ) {
				continue;
			}
			$is_var    = 'product_variation' === $r->post_type;
			$parent_id = (int) ( $r->post_parent ?: 0 );
			$edit_id   = $is_var ? ( $parent_id ?: (int) $r->ID ) : (int) $r->ID;

			// A variation's post_title is just the parent product name, which
			// isn't useful for telling variations apart. Resolve a readable
			// label (attribute summary, e.g. "Large, Blue") and surface the
			// parent's name separately so the UI can label the group header
			// even when only variations are orphaned.
			$title        = (string) $r->post_title;
			$parent_title = '';
			if ( $is_var ) {
				$parent_title = $parent_id ? (string) get_the_title( $parent_id ) : '';
				$variation    = function_exists( 'wc_get_product' ) ? wc_get_product( (int) $r->ID ) : null;
				if ( $variation && method_exists( $variation, 'get_attribute_summary' ) ) {
					$summary = trim( (string) $variation->get_attribute_summary() );
					if ( '' !== $summary ) {
						$title = $summary;
					}
				}
			}

			$missing[] = [
				'id'           => (int) $r->ID,
				'title'        => $title,
				'parent_title' => $parent_title,
				'type'         => (string) $r->post_type,
				'parent'       => $parent_id,
				'square_id'    => $sid,
				'edit_link'    => get_edit_post_link( $edit_id, 'raw' ),
			];
		}

		$base['missing'] = $missing;
		return $base;
	}

	/**
	 * Re-export a single Woo product (or variation's parent) to Square after
	 * clearing the stale `square_product_id` meta so the existing export path
	 * treats it as a fresh product.
	 *
	 * Optionally normalises common pre-export failure modes before exporting:
	 *   • For variable products: forces `manage_stock=true` on each variation
	 *     that isn't already managing stock, and seeds a default stock count
	 *     for any variation whose quantity is null. This is the recurring
	 *     "variation tracks stock but no quantity set" failure.
	 *   • For simple products: same normalisation on the product itself.
	 *
	 * Caller passes the Woo product id. If it points to a `product_variation`,
	 * we hop to the parent — we always re-export the whole product.
	 *
	 * @param int   $woo_id Woo product id (parent or variation).
	 * @param array $opts {
	 *     @type bool      $ensure_manage_stock True to apply the normalisation above.
	 *     @type int       $default_stock_count Seed stock for variations missing a count.
	 *     @type bool      $include_images
	 *     @type bool      $include_categories
	 *     @type int[]     $orphaned_woo_ids    Woo IDs (parent and/or variations) the
	 *                                          caller has confirmed are orphaned. Used
	 *                                          to choose between partial-update and
	 *                                          full-recreate paths.
	 * }
	 * @return array{
	 *   success:bool,
	 *   woo_id:int,
	 *   message:string,
	 *   mode:string,
	 *   new_square_id:?string,
	 *   updated_variations:int,
	 *   created_variations:int,
	 *   deleted_variations:int,
	 *   skipped_variable:int,
	 *   normalized:array<int,array{id:int,manage_stock:bool,stock:int}>
	 * }
	 */
	public function re_export_orphaned_product( int $woo_id, array $opts = [] ): array {
		$opts = array_merge( [
			'ensure_manage_stock'         => true,
			'default_stock_count'         => 0,
			'include_images'              => true,
			'include_categories'          => true,
			'orphaned_woo_ids'            => [],
			// When true, any Square variation that exists under the parent
			// Square item but isn't linked to a Woo variation is first
			// mirrored back into Woo, so the subsequent partial-update
			// payload includes it and Square's UPDATE contract doesn't
			// implicitly delete it. Only meaningful in the partial-update
			// path (full-recreate has no Square state to preserve).
			'preserve_square_variations'  => true,
		], $opts );

		$result = [
			'success'              => false,
			'woo_id'               => $woo_id,
			'message'              => '',
			'mode'                 => '',
			'new_square_id'        => null,
			'updated_variations'   => 0,
			'created_variations'   => 0,
			'deleted_variations'   => 0,
			'preserved_variations' => 0,
			'skipped_variable'     => 0,
			'normalized'           => [],
		];

		if ( ! function_exists( 'wc_get_product' ) ) {
			$result['message'] = 'WooCommerce is not active.';
			return $result;
		}

		$product = wc_get_product( $woo_id );
		if ( ! $product ) {
			$result['message'] = 'Product not found.';
			return $result;
		}

		// If a variation was passed, hop to the parent (Woo→Square upsert
		// operates on the whole item).
		if ( $product->is_type( 'variation' ) ) {
			$parent_id = (int) $product->get_parent_id();
			$parent    = $parent_id ? wc_get_product( $parent_id ) : null;
			if ( ! $parent ) {
				$result['message'] = 'Parent product not found for variation.';
				return $result;
			}
			$product          = $parent;
			$result['woo_id'] = (int) $parent->get_id();
		}

		// Free version guard: the export pipeline is simple-only, so re-exporting
		// a multi-variation product would rebuild it from a single variation and
		// Square's upsert contract would delete the rest. Skip it entirely —
		// before any normalisation writes.
		if ( $product->is_type( 'variable' ) && count( $product->get_children() ) > 1 ) {
			$result['mode']             = 'skipped_variable';
			$result['skipped_variable'] = 1;
			$result['message']          = 'Skipped: products with multiple variations require SquareSync Pro.';
			return $result;
		}

		// Apply pre-export normalisation.
		if ( ! empty( $opts['ensure_manage_stock'] ) ) {
			$default              = max( 0, (int) $opts['default_stock_count'] );
			$result['normalized'] = $this->ensure_stock_managed( $product, $default );
			// Refresh after writes so subsequent getters see the changes.
			$product = wc_get_product( (int) $product->get_id() );
		}

		$orphaned_woo_ids = array_values( array_unique( array_map(
			'intval',
			(array) ( $opts['orphaned_woo_ids'] ?? [] )
		) ) );

		// Decide which path to take:
		//   * Partial UPDATE  — parent still has a valid Square item and the
		//     orphan set covers only variations.  Use Square's
		//     /catalog/batch-upsert with real parent + variation IDs so the
		//     existing item is updated in place and only the orphan
		//     variations are CREATED.  Variations Square has but Woo no
		//     longer ships get DELETED automatically (Square's contract
		//     when you upsert an ITEM with a variations array).
		//   * Full CREATE     — parent's `square_product_id` no longer
		//     resolves in Square, so we have nothing valid to preserve.
		//     Best-effort delete any leftover Square objects we still have
		//     IDs for, clear the meta and run the standard exporter to
		//     create a fresh item.
		$parent_square_id = (string) get_post_meta( (int) $product->get_id(), 'square_product_id', true );
		$parent_orphaned  = in_array( (int) $product->get_id(), $orphaned_woo_ids, true );

		$square         = new SquareHelper();
		$existing_state = null;
		if ( ! $parent_orphaned && $parent_square_id !== '' ) {
			$existing_state = $this->fetch_square_item_state( $square, $parent_square_id );
		}

		// Free version guard: when the linked Square item carries multiple
		// variations, the simple-only payload below would contain just one and
		// Square's UPDATE contract would implicitly delete the others. Skip.
		if ( $existing_state && count( $existing_state['variations'] ) > 1 ) {
			$result['mode']             = 'skipped_variable';
			$result['skipped_variable'] = 1;
			$result['message']          = 'Skipped: the linked Square item has multiple variations, which require SquareSync Pro.';
			return $result;
		}

		if ( $existing_state ) {
			$partial = $this->partial_update_existing_square_item(
				$product,
				$existing_state,
				$orphaned_woo_ids,
				$opts,
				$square
			);
			$result['mode']                 = 'partial_update';
			$result['success']              = (bool) ( $partial['success'] ?? false );
			$result['message']              = (string) ( $partial['message'] ?? '' );
			$result['new_square_id']        = $partial['new_square_id'] ?? $parent_square_id;
			$result['updated_variations']   = (int) ( $partial['updated_variations'] ?? 0 );
			$result['created_variations']   = (int) ( $partial['created_variations'] ?? 0 );
			$result['deleted_variations']   = (int) ( $partial['deleted_variations'] ?? 0 );
			$result['preserved_variations'] = (int) ( $partial['preserved_variations'] ?? 0 );

			if ( $result['success'] ) {
				try {
					( new WooImport() )->update_square_inventory_counts( [ wc_get_product( (int) $product->get_id() ) ] );
				} catch ( \Throwable $e ) {
					$result['message'] .= ( $result['message'] !== '' ? ' ' : '' )
						. 'Inventory sync warning: ' . $e->getMessage();
				}
			}

			return $result;
		}

		// FULL CREATE path. Best-effort delete any Square objects we still
		// have IDs for so the next-step exporter doesn't leave duplicates.
		$result['mode'] = 'full_recreate';
		$this->best_effort_delete_stale_square_objects( $product, $square );

		// Clear all link meta on the product + every variation.
		$ids_to_clear = [ (int) $product->get_id() ];
		if ( $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $cid ) {
				$ids_to_clear[] = (int) $cid;
			}
		}
		foreach ( $ids_to_clear as $cid ) {
			delete_post_meta( $cid, 'square_product_id' );
			delete_post_meta( $cid, 'square_variation_id' );
		}
		$product = wc_get_product( (int) $product->get_id() );

		$exporter         = new WooImport();
		$unique_process   = wp_generate_uuid4();
		$fields_to_export = [
			'images'     => (bool) $opts['include_images'],
			'categories' => (bool) $opts['include_categories'],
		];

		try {
			$export = $exporter->import_products(
				$unique_process,
				[ $product ],
				1,
				50,
				$fields_to_export
			);
		} catch ( \Throwable $e ) {
			$result['message'] = 'Export threw an exception: ' . $e->getMessage();
			return $result;
		}

		if ( is_wp_error( $export ) ) {
			$result['message'] = $export->get_error_message();
			return $result;
		}

		if ( ! empty( $export['failures'] ) ) {
			$fail              = $export['failures'][0];
			$errors            = isset( $fail['errors'] ) && is_array( $fail['errors'] )
				? implode( '; ', $fail['errors'] )
				: 'Unknown export failure.';
			$result['message'] = $errors;
			return $result;
		}

		// Inventory pass mirrors the existing single-product export flow.
		try {
			$exporter->update_square_inventory_counts( [ $product ] );
		} catch ( \Throwable $e ) {
			$result['message'] = 'Product re-exported, but inventory sync failed: ' . $e->getMessage();
		}

		$new_sid = get_post_meta( (int) $product->get_id(), 'square_product_id', true );
		$result['success']       = true;
		$result['new_square_id'] = is_string( $new_sid ) && $new_sid !== '' ? $new_sid : null;

		// Count variations created from scratch (everything under the
		// freshly-exported parent now has a Square link).
		if ( $product->is_type( 'variable' ) ) {
			$result['created_variations'] = count( array_filter(
				$product->get_children(),
				static fn( $cid ) => (string) get_post_meta( (int) $cid, 'square_product_id', true ) !== ''
			) );
		} else {
			$result['created_variations'] = $result['new_square_id'] ? 1 : 0;
		}

		if ( $result['message'] === '' ) {
			$result['message'] = $result['new_square_id']
				? 'Re-created from scratch.'
				: 'Re-export completed (no Square ID returned).';
		}

		return $result;
	}

	/**
	 * Fetch a Square ITEM by ID and pull the bits we need to perform an
	 * authoritative UPDATE (parent version + per-variation versions). Returns
	 * null if the item can't be retrieved — caller treats that as "orphaned
	 * in Square, fall through to full recreate".
	 *
	 * @return array{
	 *   object:array<string,mixed>,
	 *   version:int,
	 *   variations:array<string,array{id:string,version:int,sku:string}>
	 * }|null
	 */
	private function fetch_square_item_state( SquareHelper $square, string $square_item_id ): ?array {
		$resp = $square->square_api_request(
			'/catalog/batch-retrieve',
			'POST',
			[ 'object_ids' => [ $square_item_id ], 'include_related_objects' => false ]
		);
		if ( empty( $resp['success'] ) || empty( $resp['data']['objects'][0] ) ) {
			return null;
		}
		$item = $resp['data']['objects'][0];
		if ( ( $item['type'] ?? '' ) !== 'ITEM' ) {
			return null;
		}

		$variations = [];
		foreach ( (array) ( $item['item_data']['variations'] ?? [] ) as $v ) {
			if ( empty( $v['id'] ) ) {
				continue;
			}
			$variations[ (string) $v['id'] ] = [
				'id'      => (string) $v['id'],
				'version' => (int) ( $v['version'] ?? 0 ),
				'sku'     => (string) ( $v['item_variation_data']['sku'] ?? '' ),
			];
		}

		return [
			'object'     => $item,
			'version'    => (int) ( $item['version'] ?? 0 ),
			'variations' => $variations,
		];
	}

	/**
	 * Rewrite the WooImport-built payload so kept items use their real Square
	 * IDs + versions, orphaned ones stay as `#temp_` (CREATE), and anything
	 * not in Woo gets dropped (Square's UPDATE-an-ITEM contract auto-deletes
	 * variations missing from the payload). Sends a single `/catalog/batch-upsert`
	 * — one round-trip, no duplicates.
	 *
	 * @param array<string,mixed> $existing_state Output of `fetch_square_item_state`.
	 * @param int[]               $orphaned_woo_ids Confirmed-orphan Woo IDs (parent + variations).
	 * @param array<string,mixed> $opts             Fields-to-export flags.
	 */
	private function partial_update_existing_square_item(
		\WC_Product $product,
		array $existing_state,
		array $orphaned_woo_ids,
		array $opts,
		SquareHelper $square
	): array {
		$out = [
			'success'              => false,
			'message'              => '',
			'new_square_id'        => $existing_state['object']['id'] ?? null,
			'updated_variations'   => 0,
			'created_variations'   => 0,
			'deleted_variations'   => 0,
			'preserved_variations' => 0,
		];

		// === Optional mirror-back step ===
		// When preserve_square_variations is on, any Square variation under
		// this parent that isn't linked to a Woo variation is first imported
		// into Woo. That way the payload builder below picks them up with a
		// real Square ID and they survive Square's UPDATE-implicit-delete.
		if ( ! empty( $opts['preserve_square_variations'] ) ) {
			$preserved             = $this->mirror_missing_square_variations( $product, $existing_state );
			$out['preserved_variations'] = $preserved;
			if ( $preserved > 0 ) {
				// Reload Woo product so newly-created variations are visible
				// to format_product_for_square below.
				$reloaded = wc_get_product( (int) $product->get_id() );
				if ( $reloaded ) {
					$product = $reloaded;
				}
			}
		}

		$exporter         = new WooImport();
		$process_id       = wp_generate_uuid4();
		$fields_to_export = [
			'images'     => (bool) ( $opts['include_images'] ?? true ),
			'categories' => (bool) ( $opts['include_categories'] ?? true ),
		];

		try {
			$square_options = $exporter->fetch_square_item_options( $square );
			$payload        = $exporter->format_product_for_square(
				$product,
				$square_options,
				$square,
				$process_id,
				$fields_to_export
			);
		} catch ( \Throwable $e ) {
			$out['message'] = 'Format failed: ' . $e->getMessage();
			return $out;
		}

		if ( ! is_array( $payload ) || ( $payload['type'] ?? '' ) !== 'ITEM' ) {
			$out['message'] = 'WooImport did not return an ITEM payload.';
			return $out;
		}

		// Rewrite parent ID/version so Square treats it as UPDATE.
		$real_parent_id  = (string) $existing_state['object']['id'];
		$payload['id']      = $real_parent_id;
		$payload['version'] = (int) $existing_state['version'];

		// Walk the variation list and rewrite IDs where Woo has a kept link.
		$kept_real_ids = [];
		$updated       = 0;
		$created       = 0;

		foreach ( (array) ( $payload['item_data']['variations'] ?? [] ) as $idx => $var ) {
			$temp_id = (string) ( $var['id'] ?? '' );
			$wc_var_id = 0;
			if ( preg_match( '/^#woo_(?:var|product)_(\d+)_/', $temp_id, $m ) ) {
				$wc_var_id = (int) $m[1];
			}
			if ( $wc_var_id <= 0 ) {
				continue;
			}

			// If Woo flagged this Woo ID as orphan, force CREATE (leave temp).
			$is_orphan = in_array( $wc_var_id, $orphaned_woo_ids, true );

			$real_var_id = (string) get_post_meta( $wc_var_id, 'square_product_id', true );
			$exists_in_square = $real_var_id !== '' && isset( $existing_state['variations'][ $real_var_id ] );

			if ( ! $is_orphan && $exists_in_square ) {
				$payload['item_data']['variations'][ $idx ]['id']      = $real_var_id;
				$payload['item_data']['variations'][ $idx ]['version'] = (int) $existing_state['variations'][ $real_var_id ]['version'];
				$kept_real_ids[ $real_var_id ] = true;
				$updated++;
			} else {
				$created++;
			}
		}

		// Variations Square has but Woo no longer includes get implicitly
		// deleted by Square's contract. Compute the count for the report.
		$out['deleted_variations'] = max(
			0,
			count( $existing_state['variations'] ) - count( $kept_real_ids )
		);

		// Submit. Retry once on version conflict with a freshly-fetched state.
		$req = [
			'idempotency_key' => wp_generate_uuid4(),
			'batches'         => [ [ 'objects' => [ $payload ] ] ],
		];

		$resp = $square->square_api_request( '/catalog/batch-upsert', 'POST', $req );

		if ( empty( $resp['success'] ) && $this->looks_like_version_conflict( $resp ) ) {
			$fresh = $this->fetch_square_item_state( $square, $real_parent_id );
			if ( $fresh ) {
				$payload['version'] = (int) $fresh['version'];
				foreach ( $payload['item_data']['variations'] as &$var ) {
					$vid = (string) $var['id'];
					if ( isset( $fresh['variations'][ $vid ] ) ) {
						$var['version'] = (int) $fresh['variations'][ $vid ]['version'];
					}
				}
				unset( $var );
				$req['idempotency_key'] = wp_generate_uuid4();
				$req['batches'][0]['objects'][0] = $payload;
				$resp = $square->square_api_request( '/catalog/batch-upsert', 'POST', $req );
			}
		}

		if ( empty( $resp['success'] ) ) {
			$out['message'] = 'Square upsert failed: ' . ( $resp['error'] ?? 'unknown' );
			return $out;
		}

		// Map newly-created variation IDs back into Woo meta.
		$exporter->update_wc_product_with_square_ids( $resp );

		$out['success']            = true;
		$out['updated_variations'] = $updated;
		$out['created_variations'] = $created;
		$out['message']            = sprintf(
			'Updated existing Square item — %d updated, %d created, %d removed.',
			$updated,
			$created,
			$out['deleted_variations']
		);
		if ( $out['preserved_variations'] > 0 ) {
			$out['message'] .= sprintf( ' Preserved %d from Square.', $out['preserved_variations'] );
		}
		return $out;
	}

	/**
	 * Mirror any Square variations under this parent that aren't linked to a
	 * Woo variation back into Woo. Reuses the standard `SquareImport` flow so
	 * attribute/term resolution, SKU/price seeding and stock setup go through
	 * the same battle-tested code as a full re-import. We pass `update_only`
	 * so the parent stays put and only the missing children are created;
	 * `data_to_import` flags are minimal so already-matched variations don't
	 * have images / categories / tax mapping refreshed as a side-effect.
	 *
	 * The Square item cached on `$existing_state` came from a `batch-retrieve`
	 * call with `include_related_objects=false`, so each variation's
	 * `item_option_values` carry only IDs. `SquareImport` expects them to
	 * carry the resolved `option_name` / `option_value` strings, so we enrich
	 * them here using the same options / values maps the normal import uses
	 * (via `SquareInventory`).
	 *
	 * @return int Number of Square variation IDs that ended up linked to a
	 *             Woo variation as a result of this call.
	 */
	private function mirror_missing_square_variations(
		\WC_Product $product,
		array $existing_state
	): int {
		if ( ! $product->is_type( 'variable' ) ) {
			return 0;
		}

		$square_variations = (array) ( $existing_state['variations'] ?? [] );
		if ( empty( $square_variations ) ) {
			return 0;
		}

		// Free version guard: SquareImport resolves every item to a single
		// simple product, so mirroring a multi-variation item back into Woo
		// would stomp the product with the first variation's data. The caller
		// already skips multi-variation items — this is defence in depth.
		if ( count( $square_variations ) > 1 ) {
			return 0;
		}

		// Square variation IDs already linked to a Woo variation under
		// this parent — these need no mirror, just an UPDATE in the payload.
		$linked_square_ids = [];
		foreach ( $product->get_children() as $cid ) {
			$sid = (string) get_post_meta( (int) $cid, 'square_product_id', true );
			if ( $sid !== '' ) {
				$linked_square_ids[ $sid ] = true;
			}
		}

		$missing = array_filter(
			array_keys( $square_variations ),
			static fn( $sid ) => ! isset( $linked_square_ids[ (string) $sid ] )
		);
		if ( empty( $missing ) ) {
			return 0;
		}

		// Enrich the cached Square item so item_option_values carry the
		// option_name / option_value strings SquareImport expects.
		$inventory          = new SquareInventory();
		$options_map        = $inventory->fetch_square_item_options();
		$option_values_map  = $inventory->fetch_square_item_option_values();

		$square_item = $existing_state['object'] ?? [];
		if ( ! empty( $square_item['item_data']['variations'] ) ) {
			foreach ( $square_item['item_data']['variations'] as &$variation ) {
				if ( empty( $variation['item_variation_data']['item_option_values'] ) ) {
					continue;
				}
				foreach ( $variation['item_variation_data']['item_option_values'] as &$option ) {
					$oid  = $option['item_option_id']       ?? null;
					$ovid = $option['item_option_value_id'] ?? null;
					if ( $oid && isset( $options_map[ $oid ] ) ) {
						$option['option_name'] = $options_map[ $oid ];
					}
					if ( $oid && $ovid && isset( $option_values_map[ $oid ][ $ovid ] ) ) {
						$option['option_value'] = $option_values_map[ $oid ][ $ovid ];
					}
				}
				unset( $option );
			}
			unset( $variation );
		}

		try {
			( new SquareImport() )->import_products(
				[ $square_item ],
				[
					'images'     => false,
					'categories' => false,
					'tax_status' => false,
					'modifiers'  => false,
				],
				true
			);
		} catch ( \Throwable $e ) {
			DebugLogger::log(
				'MISSING_SQUARE_PRESERVE',
				'mirror_missing_square_variations import threw',
				[ 'woo_id' => (int) $product->get_id(), 'error' => $e->getMessage() ],
				'warning'
			);
			return 0;
		}

		// Recount which previously-missing Square variation IDs are now linked.
		$fresh = wc_get_product( (int) $product->get_id() );
		if ( ! $fresh || ! $fresh->is_type( 'variable' ) ) {
			return 0;
		}
		$now_linked      = [];
		foreach ( $fresh->get_children() as $cid ) {
			$sid = (string) get_post_meta( (int) $cid, 'square_product_id', true );
			if ( $sid !== '' ) {
				$now_linked[ $sid ] = true;
			}
		}
		$preserved = 0;
		foreach ( $missing as $sid ) {
			if ( isset( $now_linked[ (string) $sid ] ) ) {
				$preserved++;
			}
		}
		return $preserved;
	}

	/**
	 * Match Square error responses that indicate a stale version. Square
	 * returns either a `VERSION_MISMATCH` error code or a 409 in the message.
	 */
	private function looks_like_version_conflict( array $resp ): bool {
		$err = (string) ( $resp['error'] ?? '' );
		if ( $err === '' ) {
			return false;
		}
		return stripos( $err, 'VERSION_MISMATCH' ) !== false
			|| stripos( $err, 'OPTIMISTIC_CONCURRENCY' ) !== false
			|| stripos( $err, 'Status: 409' ) !== false;
	}

	/**
	 * For the full-recreate path, best-effort delete any Square objects we
	 * still have IDs for. Most of the time these will already be gone (that's
	 * why we're in full-recreate), but if any survived in Square's catalog
	 * we'd leave a duplicate behind without this step. Errors are swallowed —
	 * the goal is to avoid orphans, not to block the re-export.
	 */
	private function best_effort_delete_stale_square_objects( \WC_Product $product, SquareHelper $square ): void {
		$ids = [];
		$parent_sid = (string) get_post_meta( (int) $product->get_id(), 'square_product_id', true );
		if ( $parent_sid !== '' ) {
			$ids[] = $parent_sid;
		}
		if ( $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $cid ) {
				$sid = (string) get_post_meta( (int) $cid, 'square_product_id', true );
				if ( $sid !== '' ) {
					$ids[] = $sid;
				}
			}
		}
		foreach ( array_unique( $ids ) as $sid ) {
			try {
				$square->square_api_request( '/catalog/object/' . rawurlencode( $sid ), 'DELETE' );
			} catch ( \Throwable $e ) {
				// Intentionally ignored — endpoint returns 404 for already-gone
				// objects, and any other error is non-blocking.
			}
		}
	}

	/**
	 * For variable products, force each variation to manage stock and have a
	 * non-null quantity (using `$default` when no value is set). For simple
	 * products, apply the same to the product itself. Variations that already
	 * manage stock with a real number are left alone.
	 *
	 * @return array<int,array{id:int,manage_stock:bool,stock:int}> Touched items.
	 */
	private function ensure_stock_managed( \WC_Product $product, int $default ): array {
		$touched = [];

		$normalise = function ( \WC_Product $p ) use ( $default, &$touched ): void {
			// Use the raw stored prop ('edit' context) rather than
			// managing_stock(): for a variation that inherits stock management
			// from its parent, managing_stock() returns the string 'parent',
			// which is truthy and would make us skip normalisation — leaving
			// the variation without its own definite manage_stock flag/count.
			// We want this option to force explicit per-variation management.
			$needs_manage = ( true !== $p->get_manage_stock( 'edit' ) );
			$needs_stock  = is_null( $p->get_stock_quantity() );
			if ( ! $needs_manage && ! $needs_stock ) {
				return;
			}
			$p->set_manage_stock( true );
			if ( $needs_stock ) {
				$p->set_stock_quantity( $default );
			}
			// Ensure stock_status follows the count so Woo doesn't override
			// to outofstock when the variation gets saved with 0.
			$qty = (int) $p->get_stock_quantity();
			$p->set_stock_status( $qty > 0 ? 'instock' : 'outofstock' );
			$p->save();
			$touched[] = [
				'id'           => (int) $p->get_id(),
				'manage_stock' => true,
				'stock'        => $qty,
			];
		};

		if ( $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $cid ) {
				$variation = wc_get_product( (int) $cid );
				if ( $variation ) {
					$normalise( $variation );
				}
			}
		} else {
			$normalise( $product );
		}

		return $touched;
	}

	/**
	 * Regenerate slugs for products that still have default slugs like "product" or "product-123".
	 *
	 * @return int Number of products updated.
	 */
	public function regenerate_product_slugs(): int {
		$args = [
			'post_type'      => 'product',
			'post_status'    => [ 'publish', 'draft', 'pending', 'private', 'future' ],
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		];

		$ids     = get_posts( $args );
		$updated = 0;

		foreach ( $ids as $post_id ) {
			$post = get_post( (int) $post_id );
			if ( ! $post ) {
				continue;
			}

			$slug = (string) $post->post_name;
			// Match default slugs like "product", "product-5", "product-5-6", etc.
			if ( $slug === '' || $slug === 'product' || preg_match( '/^product(?:-\\d+)+$/', $slug ) ) {
				$title = get_the_title( (int) $post_id );
				$title = is_string( $title ) ? trim( $title ) : '';
				if ( $title === '' ) {
					continue;
				}

				$desired = sanitize_title( $title );
				$unique  = wp_unique_post_slug( $desired, (int) $post_id, $post->post_status, $post->post_type, (int) $post->post_parent );
				$result  = wp_update_post( [
					'ID'        => (int) $post_id,
					'post_name' => $unique,
				], true );

				if ( ! is_wp_error( $result ) ) {
					$updated++;
				}
			}
		}

		return $updated;
	}

	/* --------------------------------------------------------------------- *
	 * Order-item metadata display helper
	 * --------------------------------------------------------------------- */

	/**
	 * Render raw meta rows on the admin order screen if dev-display enabled.
	 */
	public function render_order_item_meta( $item_id, $item, $order ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter

		if ( 'yes' !== get_option( 'squarewoosync_display_metadata', 'no' ) ) {
			return;
		}

		$meta = $item->get_meta_data();
		if ( empty( $meta ) ) {
			return;
		}

		echo '<div class="admin-order-item-meta" style="margin-top:10px; background:#f9f9f9; padding:10px">';
		echo '<h4>' . esc_html__( 'Item Meta (Development)', 'squarewoosync' ) . '</h4>';
		echo '<table style="width:100%;border-collapse:collapse">';
		echo '<thead><tr><th style="border:1px solid #ddd;padding:8px;text-align:left">Key</th><th style="border:1px solid #ddd;padding:8px;text-align:left">Value</th></tr></thead><tbody>';

		foreach ( $meta as $m ) {
			printf(
				'<tr><td style="border:1px solid #ddd;padding:8px">%1$s</td><td style="border:1px solid #ddd;padding:8px"><pre style="margin:0">%2$s</pre></td></tr>',
				esc_html( $m->key ),
				esc_html( print_r( $m->value, true ) )
			);
		}

		echo '</tbody></table></div>';
	}

	/* --------------------------------------------------------------------- *
	 * DB table installer + upgrader hook
	 * --------------------------------------------------------------------- */

	/**
	 * Drop/create custom table immediately after plugin update.
	 */
	public function after_plugin_update( $upgrader, $options ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( 'plugin' === ( $options['type'] ?? '' ) && isset( $options['plugins'] ) ) {
			foreach ( (array) $options['plugins'] as $plugin ) {
				if ( false !== strpos( $plugin, 'squarewoosync.php' ) ) {
					$this->create_inventory_table();
				}
			}
		}
	}

	/**
	 * Create (or recreate) the `wp_square_inventory` table.
	 */
	private function create_inventory_table(): void {
		global $wpdb;

		$table = "{$wpdb->prefix}square_inventory";
		$wpdb->query( "DROP TABLE IF EXISTS $table" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		// Always use utf8mb4 - mismatched charset/collation (e.g. latin1 + utf8mb4_unicode_ci) causes CREATE TABLE to fail
		$charset = 'utf8mb4';
		$collate = 'utf8mb4_unicode_ci';

		$sql = "CREATE TABLE $table (
			id          INT NOT NULL AUTO_INCREMENT,
			product_id  VARCHAR(255) NOT NULL,
			product_data JSON NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY  (product_id)
		) DEFAULT CHARACTER SET $charset COLLATE $collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/* ------------------------------------------------------------------ *
	 * Duplicate Square category cleanup
	 * ------------------------------------------------------------------ *
	 * Remediates the duplicate Square categories created by the old
	 * "Missing Square Products" re-export bug (categories beyond the first
	 * catalogue page were not matched, so a fresh copy was created). The scan
	 * groups same-named categories, keeps the OLDEST in each group, re-assigns
	 * every product (and child category) onto it, then deletes the newer
	 * duplicates. Read-only scan first; nothing is written until apply.
	 */

	/** Max objects per Square batch request (Square allows up to 1000). */
	private const DEDUPE_BATCH = 200;

	/**
	 * Dry-run: list every Square category, group by name (optionally by full
	 * ancestor name-path), and report which would be kept vs deleted plus how
	 * many products / child categories reference each.
	 *
	 * @param bool $hierarchy_aware When true, only categories sharing the full
	 *                              root→leaf name-path are grouped (safe). When
	 *                              false, all categories sharing a leaf name are
	 *                              grouped regardless of parent (aggressive).
	 * @return array{success:bool,message?:string,groups?:array,total_categories?:int,total_items?:int,total_duplicates?:int,total_reassign_items?:int}
	 */
	public function scan_duplicate_square_categories( bool $hierarchy_aware = true ): array {
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 );
		}

		try {
			$square = new SquareHelper();
			$plan   = $this->dedupe_build_plan( $square, $hierarchy_aware );
		} catch ( \Throwable $e ) {
			return [ 'success' => false, 'message' => $e->getMessage() ];
		}

		$groups           = array_values( $plan['groups'] );
		$total_duplicates = 0;
		$total_reassign   = 0;
		foreach ( $groups as $g ) {
			$total_duplicates += count( $g['duplicate_ids'] );
			$total_reassign   += $g['reassign_items'];
		}

		// Strip internal-only keys from the wire payload.
		$wire = array_map( static function ( $g ) {
			return [
				'key'              => $g['key'],
				'label'            => $g['label'],
				'keep'             => $g['keep'],
				'duplicates'       => $g['duplicates'],
				'reassign_items'   => $g['reassign_items'],
				'child_categories' => $g['child_categories'],
				'warning'          => $g['warning'],
			];
		}, $groups );

		return [
			'success'              => true,
			'groups'               => $wire,
			'total_categories'     => $plan['total_categories'],
			'total_items'          => $plan['total_items'],
			'total_duplicates'     => $total_duplicates,
			'total_reassign_items' => $total_reassign,
		];
	}

	/**
	 * Execute the approved subset of the plan: re-point items + child
	 * categories onto the kept category, then delete the duplicates. The plan
	 * is recomputed server-side from fresh data — only the approved group keys
	 * are taken from the client. Deletions are skipped if any re-assignment
	 * write fails, so nothing is left orphaned.
	 *
	 * @param string[] $approved_keys   Group keys (from the scan) to act on.
	 * @param bool     $hierarchy_aware  Must match the value used for the scan.
	 * @return array{success:bool,message?:string,items_reassigned?:int,categories_reparented?:int,categories_deleted?:int,errors?:array}
	 */
	public function apply_duplicate_square_categories( array $approved_keys, bool $hierarchy_aware = true ): array {
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 );
		}

		$approved = array_fill_keys( array_map( 'strval', $approved_keys ), true );
		if ( empty( $approved ) ) {
			return [ 'success' => false, 'message' => 'No groups were selected.' ];
		}

		try {
			$square = new SquareHelper();
			// Recompute from fresh data — never trust the client's keep/delete
			// decision, only which group keys it approved.
			$plan = $this->dedupe_build_plan( $square, $hierarchy_aware );

			// Global replacement map: duplicate id => kept id.
			$replace    = [];
			$delete_ids = [];
			foreach ( $plan['groups'] as $key => $g ) {
				if ( ! isset( $approved[ $key ] ) ) {
					continue;
				}
				foreach ( $g['duplicate_ids'] as $did ) {
					$replace[ $did ] = $g['keep_id'];
					$delete_ids[]    = $did;
				}
			}

			if ( empty( $replace ) ) {
				return [ 'success' => false, 'message' => 'None of the selected groups are still duplicated. Re-run the scan.' ];
			}

			$buffer        = [];
			$errors        = [];
			$items_changed = 0;
			$cats_changed  = 0;

			$flush = function () use ( &$buffer, &$errors, $square ) {
				if ( empty( $buffer ) ) {
					return;
				}
				$res    = $this->dedupe_batch_upsert( $square, $buffer );
				$errors = array_merge( $errors, $res['errors'] );
				$buffer = [];
			};

			// Items (streamed + flushed in batches to stay memory-flat).
			$this->dedupe_each_object( $square, 'ITEM', function ( array $it ) use ( &$buffer, &$items_changed, $replace, $flush ) {
				if ( ( $it['type'] ?? '' ) !== 'ITEM' ) {
					return;
				}
				$rewritten = $this->dedupe_rewrite_item_categories( $it, $replace );
				if ( $rewritten !== null ) {
					$buffer[] = $rewritten;
					$items_changed++;
					if ( count( $buffer ) >= self::DEDUPE_BATCH ) {
						$flush();
					}
				}
			} );

			// Child categories whose parent was a duplicate (small set).
			$categories = $this->dedupe_list_objects( $square, 'CATEGORY' );
			foreach ( $categories as $cat ) {
				if ( ( $cat['type'] ?? '' ) !== 'CATEGORY' ) {
					continue;
				}
				// Skip categories that are themselves being deleted.
				if ( isset( $replace[ (string) ( $cat['id'] ?? '' ) ] ) ) {
					continue;
				}
				$pid = $cat['category_data']['parent_category']['id'] ?? null;
				if ( $pid && isset( $replace[ $pid ] ) ) {
					$cat['category_data']['parent_category'] = [ 'id' => $replace[ $pid ] ];
					// Drop Square-computed hierarchy fields so a stale ancestor
					// reference can't collide on upsert; Square recomputes them.
					unset(
						$cat['category_data']['path_to_root'],
						$cat['category_data']['root_category']
					);
					$buffer[] = $cat;
					$cats_changed++;
					if ( count( $buffer ) >= self::DEDUPE_BATCH ) {
						$flush();
					}
				}
			}

			$flush();

			// Only delete if every re-assignment succeeded — otherwise an item
			// could be left pointing at a category we're about to remove.
			$deleted = 0;
			if ( empty( $errors ) ) {
				$del     = $this->dedupe_batch_delete( $square, $delete_ids );
				$deleted = $del['deleted'];
				$errors  = array_merge( $errors, $del['errors'] );
			} else {
				$errors[] = 'Re-assignment reported errors, so duplicate categories were NOT deleted. Re-run after resolving the above.';
			}

			return [
				'success'               => true,
				'items_reassigned'      => $items_changed,
				'categories_reparented' => $cats_changed,
				'categories_deleted'    => $deleted,
				'errors'                => $errors,
			];
		} catch ( \Throwable $e ) {
			return [ 'success' => false, 'message' => $e->getMessage() ];
		}
	}

	/**
	 * Fetch all categories + items and compute the duplicate groups.
	 *
	 * @return array{groups:array<string,array>,total_categories:int,total_items:int}
	 */
	private function dedupe_build_plan( SquareHelper $square, bool $hierarchy_aware ): array {
		// Categories are a small set — load fully (we need parent ids, versions
		// and names). Items can be huge, so stream those and keep only each
		// item's referenced category ids.
		$categories = $this->dedupe_list_objects( $square, 'CATEGORY' );

		$by_id = [];
		foreach ( $categories as $c ) {
			if ( ( $c['type'] ?? '' ) !== 'CATEGORY' || empty( $c['id'] ) ) {
				continue;
			}
			$ctype = $c['category_data']['category_type'] ?? 'REGULAR_CATEGORY';
			if ( $ctype === 'MENU_CATEGORY' ) {
				continue;
			}
			$by_id[ $c['id'] ] = $c;
		}

		$item_count   = []; // category id => item reference count
		$item_cat_ids = []; // per item: list of referenced category ids
		$total_items  = 0;
		$this->dedupe_each_object( $square, 'ITEM', function ( array $it ) use ( &$item_count, &$item_cat_ids, &$total_items ) {
			if ( ( $it['type'] ?? '' ) !== 'ITEM' ) {
				return;
			}
			$total_items++;
			$cids = $this->dedupe_item_category_ids( $it );
			if ( $cids ) {
				$item_cat_ids[] = $cids;
				foreach ( $cids as $cid ) {
					$item_count[ $cid ] = ( $item_count[ $cid ] ?? 0 ) + 1;
				}
			}
		} );

		// Group categories by their name (or full name-path).
		$groups_raw = [];
		foreach ( $by_id as $id => $cat ) {
			$key                  = $this->dedupe_path_key( (string) $id, $by_id, $hierarchy_aware );
			$groups_raw[ $key ][] = $cat;
		}

		$groups = [];
		foreach ( $groups_raw as $key => $members ) {
			if ( count( $members ) < 2 ) {
				continue;
			}

			// Oldest = lowest Square version. Keep it; delete the rest.
			usort( $members, static function ( $a, $b ) {
				return (int) ( $a['version'] ?? 0 ) <=> (int) ( $b['version'] ?? 0 );
			} );
			$keep = array_shift( $members );
			$dups = $members;

			$dup_ids = array_map( static fn( $c ) => (string) $c['id'], $dups );
			$dup_set = array_fill_keys( $dup_ids, true );

			// Distinct items referencing any duplicate in this group.
			$reassign = 0;
			foreach ( $item_cat_ids as $cids ) {
				foreach ( $cids as $cid ) {
					if ( isset( $dup_set[ $cid ] ) ) {
						$reassign++;
						break;
					}
				}
			}

			// Child categories whose parent is one of the duplicates.
			$child = 0;
			foreach ( $by_id as $maybe_child ) {
				$pid = $maybe_child['category_data']['parent_category']['id'] ?? null;
				if ( $pid && in_array( (string) $pid, $dup_ids, true ) ) {
					$child++;
				}
			}

			$keep_count = (int) ( $item_count[ $keep['id'] ] ?? 0 );
			$max_dup    = 0;
			foreach ( $dup_ids as $did ) {
				$max_dup = max( $max_dup, (int) ( $item_count[ $did ] ?? 0 ) );
			}

			$groups[ $key ] = [
				'key'              => $key,
				'label'            => $this->dedupe_path_label( (string) $keep['id'], $by_id ),
				'keep'             => $this->dedupe_cat_summary( $keep, $item_count, $by_id ),
				'keep_id'          => (string) $keep['id'],
				'duplicate_ids'    => $dup_ids,
				'duplicates'       => array_map( fn( $c ) => $this->dedupe_cat_summary( $c, $item_count, $by_id ), $dups ),
				'reassign_items'   => $reassign,
				'child_categories' => $child,
				'warning'          => $keep_count < $max_dup,
			];
		}

		return [
			'groups'           => $groups,
			'total_categories' => count( $by_id ),
			'total_items'      => $total_items,
		];
	}

	/** Walk every page of /catalog/list for a type, returning all objects. */
	private function dedupe_list_objects( SquareHelper $square, string $type ): array {
		$out    = [];
		$cursor = null;
		do {
			$endpoint = '/catalog/list?types=' . rawurlencode( $type )
				. ( $cursor ? '&cursor=' . rawurlencode( $cursor ) : '' );
			$resp = $square->square_api_request( $endpoint, 'GET' );
			if ( empty( $resp['success'] ) ) {
				throw new \RuntimeException( 'Square list (' . $type . ') failed: ' . ( $resp['error'] ?? 'unknown error' ) );
			}
			foreach ( ( $resp['data']['objects'] ?? [] ) as $obj ) {
				$out[] = $obj;
			}
			$cursor = $resp['data']['cursor'] ?? null;
		} while ( $cursor );

		return $out;
	}

	/** Stream every page of /catalog/list, invoking $cb per object (memory-flat). */
	private function dedupe_each_object( SquareHelper $square, string $type, callable $cb ): void {
		$cursor = null;
		do {
			$endpoint = '/catalog/list?types=' . rawurlencode( $type )
				. ( $cursor ? '&cursor=' . rawurlencode( $cursor ) : '' );
			$resp = $square->square_api_request( $endpoint, 'GET' );
			if ( empty( $resp['success'] ) ) {
				throw new \RuntimeException( 'Square list (' . $type . ') failed: ' . ( $resp['error'] ?? 'unknown error' ) );
			}
			foreach ( ( $resp['data']['objects'] ?? [] ) as $obj ) {
				$cb( $obj );
			}
			$cursor = $resp['data']['cursor'] ?? null;
			unset( $resp );
		} while ( $cursor );
	}

	/**
	 * Upsert objects in chunks. Returns ['ok'=>int,'errors'=>string[]].
	 *
	 * Square's batch-upsert is atomic, so one invalid object fails the whole
	 * batch. On failure we retry that batch one object at a time: valid objects
	 * still apply, and each failure is reported with the exact category payload
	 * we sent so the offending structure is visible.
	 */
	private function dedupe_batch_upsert( SquareHelper $square, array $objects ): array {
		$ok     = 0;
		$errors = [];
		foreach ( array_chunk( $objects, self::DEDUPE_BATCH ) as $chunk ) {
			$resp = $square->square_api_request( '/catalog/batch-upsert', 'POST', [
				'idempotency_key' => wp_generate_uuid4(),
				'batches'         => [ [ 'objects' => array_values( $chunk ) ] ],
			] );
			if ( ! empty( $resp['success'] ) ) {
				$ok += count( $chunk );
				continue;
			}

			// Isolate the bad object(s) so the good ones still apply.
			foreach ( $chunk as $obj ) {
				$one = $square->square_api_request( '/catalog/batch-upsert', 'POST', [
					'idempotency_key' => wp_generate_uuid4(),
					'batches'         => [ [ 'objects' => [ $obj ] ] ],
				] );
				if ( ! empty( $one['success'] ) ) {
					$ok++;
				} elseif ( count( $errors ) < 20 ) {
					$errors[] = $this->dedupe_diagnose_failure( $obj, $one );
				}
			}
		}
		return [ 'ok' => $ok, 'errors' => $errors ];
	}

	/** Build a diagnostic string showing the category payload we sent. */
	private function dedupe_diagnose_failure( array $obj, array $resp ): string {
		$id   = (string) ( $obj['id'] ?? '?' );
		$type = (string) ( $obj['type'] ?? '?' );
		$sent = [];

		if ( $type === 'ITEM' ) {
			$d                       = $obj['item_data'] ?? [];
			$sent['categories']      = array_values( array_filter( array_map(
				static fn( $c ) => $c['id'] ?? null,
				$d['categories'] ?? []
			) ) );
			$sent['reporting']       = $d['reporting_category']['id'] ?? null;
			$sent['legacy_category'] = $d['category_id'] ?? null; // expect null
		} elseif ( $type === 'CATEGORY' ) {
			$cd             = $obj['category_data'] ?? [];
			$sent['name']   = $cd['name'] ?? null;
			$sent['parent'] = $cd['parent_category']['id'] ?? null;
		}

		return sprintf(
			'%s %s — %s | sent: %s',
			$type,
			$id,
			$this->dedupe_error_text( $resp ),
			wp_json_encode( $sent )
		);
	}

	/** Delete objects in chunks. Returns ['deleted'=>int,'errors'=>string[]]. */
	private function dedupe_batch_delete( SquareHelper $square, array $ids ): array {
		$ids     = array_values( array_unique( array_map( 'strval', $ids ) ) );
		$deleted = 0;
		$errors  = [];
		foreach ( array_chunk( $ids, self::DEDUPE_BATCH ) as $chunk ) {
			$resp = $square->square_api_request( '/catalog/batch-delete', 'POST', [
				'object_ids' => $chunk,
			] );
			if ( empty( $resp['success'] ) ) {
				$errors[] = 'Batch delete failed: ' . $this->dedupe_error_text( $resp );
			} else {
				$deleted += count( $resp['data']['deleted_object_ids'] ?? $chunk );
			}
		}
		return [ 'deleted' => $deleted, 'errors' => $errors ];
	}

	private function dedupe_error_text( array $resp ): string {
		if ( ! empty( $resp['error'] ) ) {
			return is_string( $resp['error'] ) ? $resp['error'] : wp_json_encode( $resp['error'] );
		}
		if ( ! empty( $resp['data']['errors'] ) ) {
			return wp_json_encode( $resp['data']['errors'] );
		}
		return 'unknown error';
	}

	/** All category ids an item references (categories[], reporting + legacy). */
	private function dedupe_item_category_ids( array $item ): array {
		$d   = $item['item_data'] ?? [];
		$ids = [];
		foreach ( ( $d['categories'] ?? [] ) as $c ) {
			if ( ! empty( $c['id'] ) ) {
				$ids[ (string) $c['id'] ] = true;
			}
		}
		if ( ! empty( $d['reporting_category']['id'] ) ) {
			$ids[ (string) $d['reporting_category']['id'] ] = true;
		}
		if ( ! empty( $d['category_id'] ) ) { // deprecated single-category field
			$ids[ (string) $d['category_id'] ] = true;
		}
		return array_keys( $ids );
	}

	/**
	 * Rewrite an item's category references through the replacement map.
	 * Returns the modified full item (ready for upsert) or null if the item
	 * referenced none of the duplicates.
	 *
	 * Square's model: `reporting_category` is the item's PRIMARY category and
	 * `categories[]` holds the ADDITIONAL (non-primary) categories. The
	 * reporting id must NOT also appear in `categories[]`, or Square rejects the
	 * object with a "duplicate ... for attribute category_id / additional_category"
	 * error. So we build categories[] as the deduped additional set excluding the
	 * reporting id, and drop the deprecated `item_data.category_id` mirror field.
	 */
	private function dedupe_rewrite_item_categories( array $item, array $replace ): ?array {
		$d        = $item['item_data'] ?? [];
		$replaced = false; // a duplicate id was actually remapped

		// Resolve the (remapped) reporting category first.
		$rid = '';
		if ( ! empty( $d['reporting_category']['id'] ) ) {
			$rid = (string) $d['reporting_category']['id'];
			if ( isset( $replace[ $rid ] ) ) {
				$rid      = $replace[ $rid ];
				$replaced = true;
			}
		}

		// Build the deduped ADDITIONAL category list (everything except the
		// reporting category).
		$seen = [ '' => true ];
		if ( $rid !== '' ) {
			$seen[ $rid ] = true; // never list the reporting id as additional
		}
		$additional = [];
		$consider   = function ( $cid ) use ( &$seen, &$additional, &$replaced, $replace ) {
			$cid = (string) $cid;
			if ( isset( $replace[ $cid ] ) ) {
				$cid      = $replace[ $cid ];
				$replaced = true;
			}
			if ( ! isset( $seen[ $cid ] ) ) {
				$seen[ $cid ]  = true;
				$additional[] = [ 'id' => $cid ];
			}
		};

		if ( ! empty( $d['categories'] ) && is_array( $d['categories'] ) ) {
			foreach ( $d['categories'] as $c ) {
				if ( ! empty( $c['id'] ) ) {
					$consider( $c['id'] );
				}
			}
		}
		// Fold the deprecated single field into the same set.
		if ( ! empty( $d['category_id'] ) ) {
			$consider( $d['category_id'] );
		}

		// Only touch items that actually referenced a duplicate.
		if ( ! $replaced ) {
			return null;
		}

		if ( $rid !== '' ) {
			$d['reporting_category'] = [ 'id' => $rid ];
		}
		if ( $additional ) {
			$d['categories'] = $additional;
		} else {
			unset( $d['categories'] );
		}
		// Drop the deprecated mirror field so it can't collide with the above.
		unset( $d['category_id'] );

		$item['item_data'] = $d;
		return $item;
	}

	private function dedupe_norm( string $name ): string {
		return function_exists( 'mb_strtolower' )
			? mb_strtolower( trim( $name ), 'UTF-8' )
			: strtolower( trim( $name ) );
	}

	/**
	 * Grouping key. Hierarchy-aware mode uses the full ancestor name-path so
	 * same-named categories in different branches stay separate; otherwise the
	 * key is just the normalised leaf name.
	 */
	private function dedupe_path_key( string $id, array $by_id, bool $hierarchy_aware ): string {
		if ( ! $hierarchy_aware ) {
			return isset( $by_id[ $id ] )
				? $this->dedupe_norm( (string) ( $by_id[ $id ]['category_data']['name'] ?? '' ) )
				: '';
		}
		$names = [];
		$cur   = $id;
		$guard = 0;
		while ( $cur && isset( $by_id[ $cur ] ) && $guard++ < 50 ) {
			$names[] = $this->dedupe_norm( (string) ( $by_id[ $cur ]['category_data']['name'] ?? '' ) );
			$cur     = $by_id[ $cur ]['category_data']['parent_category']['id'] ?? null;
		}
		return implode( "\x1f", array_reverse( $names ) );
	}

	/** Human-readable ancestor path (root › leaf) for the UI. */
	private function dedupe_path_label( string $id, array $by_id ): string {
		$names = [];
		$cur   = $id;
		$guard = 0;
		while ( $cur && isset( $by_id[ $cur ] ) && $guard++ < 50 ) {
			$names[] = (string) ( $by_id[ $cur ]['category_data']['name'] ?? '(unnamed)' );
			$cur     = $by_id[ $cur ]['category_data']['parent_category']['id'] ?? null;
		}
		return implode( ' › ', array_reverse( $names ) );
	}

	private function dedupe_cat_summary( array $cat, array $item_count, array $by_id ): array {
		$id = (string) $cat['id'];
		return [
			'id'         => $id,
			'name'       => (string) ( $cat['category_data']['name'] ?? '(unnamed)' ),
			'path'       => $this->dedupe_path_label( $id, $by_id ),
			'version'    => (int) ( $cat['version'] ?? 0 ),
			'updated_at' => (string) ( $cat['updated_at'] ?? '' ),
			'item_count' => (int) ( $item_count[ $id ] ?? 0 ),
		];
	}
}
