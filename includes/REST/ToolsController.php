<?php

namespace Pixeldev\SquareWooSync\REST;

use Pixeldev\SquareWooSync\Abstracts\RESTController;
use Pixeldev\SquareWooSync\Admin\Helpers\LegacyAdminHelpers;
use Pixeldev\SquareWooSync\Logger\DebugLogger;
use Pixeldev\SquareWooSync\Security\SquareTokenManager;
use Pixeldev\SquareWooSync\Tools\ApiTester;
use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST endpoints powering the React Tools page (and its subpages).
 *
 * Most actions are thin proxies onto existing helper code in
 * LegacyAdminHelpers / DebugLogger / ApiTester so the
 * logic isn't duplicated.
 */
class ToolsController extends RESTController
{
	protected $namespace = 'sws/v1';
	protected $base      = 'tools';

	public function register_routes()
	{
		$ns = $this->namespace;
		$b  = $this->base;

		// ── Cleanup actions
		register_rest_route( $ns, "/{$b}/cleanup-customer-meta", [ [
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => [ $this, 'cleanup_customer_meta' ],
			'permission_callback' => [ $this, 'check_permission' ],
		] ] );
		register_rest_route( $ns, "/{$b}/cleanup-product-meta", [ [
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => [ $this, 'cleanup_product_meta' ],
			'permission_callback' => [ $this, 'check_permission' ],
		] ] );
		register_rest_route( $ns, "/{$b}/regenerate-slugs", [ [
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => [ $this, 'regenerate_slugs' ],
			'permission_callback' => [ $this, 'check_permission' ],
		] ] );

		// ── Diagnostics
		register_rest_route( $ns, "/{$b}/scan-duplicates", [ [
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => [ $this, 'scan_duplicates' ],
			'permission_callback' => [ $this, 'check_permission' ],
		] ] );
		register_rest_route( $ns, "/{$b}/fix-duplicate", [ [
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => [ $this, 'fix_duplicate' ],
			'permission_callback' => [ $this, 'check_permission' ],
			'args'                => [
				'square_id'    => [ 'type' => 'string',  'required' => true ],
				'keep_id'      => [ 'type' => 'integer', 'default' => 0 ],
				'force_delete' => [ 'type' => 'boolean', 'default' => false ],
			],
		] ] );
		register_rest_route( $ns, "/{$b}/scan-orphaned-square", [ [
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => [ $this, 'scan_orphaned_square' ],
			'permission_callback' => [ $this, 'check_permission' ],
			'args'                => [
				'offset'     => [ 'type' => 'integer', 'default' => 0 ],
				'batch_size' => [ 'type' => 'integer', 'default' => 200 ],
			],
		] ] );
		register_rest_route( $ns, "/{$b}/re-export-orphaned", [ [
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => [ $this, 're_export_orphaned' ],
			'permission_callback' => [ $this, 'check_permission' ],
			'args'                => [
				'product_id'                 => [ 'type' => 'integer', 'required' => true ],
				'orphaned_woo_ids'           => [ 'type' => 'array',   'default' => [], 'items' => [ 'type' => 'integer' ] ],
				'ensure_manage_stock'        => [ 'type' => 'boolean', 'default' => true ],
				'default_stock_count'        => [ 'type' => 'integer', 'default' => 0 ],
				'include_images'             => [ 'type' => 'boolean', 'default' => true ],
				'include_categories'         => [ 'type' => 'boolean', 'default' => true ],
				'preserve_square_variations' => [ 'type' => 'boolean', 'default' => true ],
			],
		] ] );
		register_rest_route( $ns, "/{$b}/api-test", [ [
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => [ $this, 'api_test' ],
			'permission_callback' => [ $this, 'check_permission' ],
		] ] );
		register_rest_route( $ns, "/{$b}/token-refresh-test", [ [
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => [ $this, 'token_refresh_test' ],
			'permission_callback' => [ $this, 'check_permission' ],
		] ] );

		register_rest_route( $ns, "/{$b}/cron-test", [
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'cron_test_status' ],
				'permission_callback' => [ $this, 'check_permission' ],
			],
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'cron_test_run' ],
				'permission_callback' => [ $this, 'check_permission' ],
			],
		] );

		// ── Debug log
		register_rest_route( $ns, "/{$b}/log", [
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'log_read' ],
				'permission_callback' => [ $this, 'check_permission' ],
			],
			[
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => [ $this, 'log_clear' ],
				'permission_callback' => [ $this, 'check_permission' ],
			],
		] );

		// ── Misc settings (display line item metadata)
		register_rest_route( $ns, "/{$b}/display-meta", [
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'display_meta_get' ],
				'permission_callback' => [ $this, 'check_permission' ],
			],
			[
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => [ $this, 'display_meta_set' ],
				'permission_callback' => [ $this, 'check_permission' ],
			],
		] );
	}

	/* ------------------------------------------------------------------ *
	 * Cleanup
	 * ------------------------------------------------------------------ */

	public function cleanup_customer_meta(): WP_REST_Response
	{
		( new LegacyAdminHelpers() )->remove_customer_meta();
		return new WP_REST_Response( [ 'success' => true, 'message' => 'All customer metadata removed.' ] );
	}

	public function cleanup_product_meta(): WP_REST_Response
	{
		$deleted = ( new LegacyAdminHelpers() )->remove_product_meta();
		return new WP_REST_Response( [
			'success' => true,
			'message' => sprintf(
				'Removed %d Square metadata entr%s from products and variations.',
				$deleted,
				1 === $deleted ? 'y' : 'ies'
			),
		] );
	}

	public function regenerate_slugs(): WP_REST_Response
	{
		$updated = ( new LegacyAdminHelpers() )->regenerate_product_slugs();
		return new WP_REST_Response( [
			'success' => true,
			'updated' => (int) $updated,
			'message' => sprintf( 'Updated %d product slugs.', (int) $updated ),
		] );
	}

	/* ------------------------------------------------------------------ *
	 * Diagnostics
	 * ------------------------------------------------------------------ */

	public function scan_duplicates(): WP_REST_Response
	{
		$groups = ( new LegacyAdminHelpers() )->scan_duplicate_square_links();
		// Add edit links for the UI.
		foreach ( $groups as &$g ) {
			foreach ( $g['products'] as &$p ) {
				$p['edit_link'] = get_edit_post_link(
					'product_variation' === $p['type'] ? (int) ( $p['parent'] ?: $p['id'] ) : (int) $p['id'],
					'raw'
				);
			}
		}
		unset( $g, $p );
		return new WP_REST_Response( [ 'groups' => $groups ] );
	}

	/**
	 * Resolve a single duplicate group: keep the richest product (highest data
	 * score; ties broken at random) and remove the rest. Called once per group
	 * by the frontend so it can show per-group progress when fixing in bulk.
	 *
	 * Always returns 200 — per-item failures are reported in the JSON body so
	 * the frontend can keep iterating over the remaining groups.
	 */
	public function fix_duplicate( WP_REST_Request $request ): WP_REST_Response
	{
		$square_id = (string) $request->get_param( 'square_id' );
		if ( '' === trim( $square_id ) ) {
			return new WP_REST_Response( [
				'success' => false,
				'message' => 'A square_id is required.',
			], 400 );
		}

		$keep_id      = max( 0, (int) $request->get_param( 'keep_id' ) );
		$force_delete = (bool) $request->get_param( 'force_delete' );

		$result = ( new LegacyAdminHelpers() )->fix_duplicate_square_link( $square_id, $keep_id, $force_delete );

		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * Verify a chunk of Woo→Square links against Square's catalog/batch-retrieve.
	 * The frontend calls this repeatedly with the returned `next_offset` until
	 * it is null, accumulating any `missing` rows as it goes.
	 */
	public function scan_orphaned_square( WP_REST_Request $request ): WP_REST_Response
	{
		$offset     = max( 0, (int) $request->get_param( 'offset' ) );
		$batch_size = (int) ( $request->get_param( 'batch_size' ) ?: 200 );
		$batch_size = max( 10, min( 500, $batch_size ) );

		$result = ( new LegacyAdminHelpers() )->scan_orphaned_square_links( $offset, $batch_size );
		return new WP_REST_Response( $result );
	}

	/**
	 * Re-export a single orphaned Woo product to Square: clears the stale
	 * `square_product_id` meta, optionally normalises variation stock-tracking
	 * (the most common pre-export failure mode), then runs the existing
	 * WooImport export path for just that product. Frontend calls this once
	 * per selected product so it can show per-product progress.
	 */
	public function re_export_orphaned( WP_REST_Request $request ): WP_REST_Response
	{
		$product_id = (int) $request->get_param( 'product_id' );
		if ( $product_id <= 0 ) {
			return new WP_REST_Response( [
				'success' => false,
				'message' => 'A valid product_id is required.',
			], 400 );
		}

		$orphaned_ids = (array) $request->get_param( 'orphaned_woo_ids' );
		$orphaned_ids = array_values( array_unique( array_map( 'intval', $orphaned_ids ) ) );

		$opts = [
			'ensure_manage_stock'        => (bool) $request->get_param( 'ensure_manage_stock' ),
			'default_stock_count'        => max( 0, (int) $request->get_param( 'default_stock_count' ) ),
			'include_images'             => (bool) $request->get_param( 'include_images' ),
			'include_categories'         => (bool) $request->get_param( 'include_categories' ),
			'orphaned_woo_ids'           => $orphaned_ids,
			'preserve_square_variations' => (bool) $request->get_param( 'preserve_square_variations' ),
		];

		$result = ( new LegacyAdminHelpers() )->re_export_orphaned_product( $product_id, $opts );

		// Always 200 — failures are surfaced in the JSON body so the frontend
		// can keep iterating over the remaining selection.
		return new WP_REST_Response( $result, 200 );
	}

	public function api_test( WP_REST_Request $request ): WP_REST_Response
	{
		$endpoint = (string) $request->get_param( 'endpoint' );
		$method   = strtoupper( (string) ( $request->get_param( 'method' ) ?: 'GET' ) );
		$body     = $request->get_param( 'body' );
		$body     = is_string( $body ) ? $body : null;

		if ( '' === $endpoint ) {
			return new WP_REST_Response( [ 'success' => false, 'message' => 'Endpoint required.' ], 400 );
		}

		$tester = new ApiTester();
		$result = $tester->run_request( $endpoint, $method, $body );
		return new WP_REST_Response( $result );
	}

	public function token_refresh_test(): WP_REST_Response
	{
		$refresh = SquareTokenManager::get_refresh();
		if ( ! $refresh ) {
			return new WP_REST_Response( [ 'success' => false, 'error' => 'No refresh token found' ] );
		}

		$settings = get_option( 'square-woo-sync_settings', [] );
		$env      = ( ( $settings['environment'] ?? 'live' ) === 'sandbox' ) ? 'sandbox' : 'live';

		$response = wp_remote_post(
			SquareTokenManager::get_remote_endpoint(),
			[
				'headers' => [ 'Content-Type' => 'application/json' ],
				'body'    => wp_json_encode( [ 'env' => $env, 'refresh_token' => $refresh ] ),
				'timeout' => 20,
			]
		);

		if ( is_wp_error( $response ) ) {
			return new WP_REST_Response( [ 'success' => false, 'error' => $response->get_error_message() ] );
		}

		$code = wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 === $code && isset( $data['access_token'], $data['refresh_token'] ) ) {
			SquareTokenManager::save( $data['access_token'], $data['refresh_token'] );
			return new WP_REST_Response( [
				'success' => true,
				'message' => 'Token refreshed successfully',
				'data'    => [ 'env' => $env, 'response_code' => $code ],
			] );
		}

		return new WP_REST_Response( [
			'success' => false,
			'error'   => $data['error'] ?? 'Unknown error',
			'data'    => [ 'env' => $env, 'response_code' => $code, 'response' => $data ],
		] );
	}

	/* ------------------------------------------------------------------ *
	 * WP-Cron health check
	 * ------------------------------------------------------------------ */

	private const CRON_TEST_HOOK   = 'sws_cron_health_check';
	private const CRON_TEST_OPTION = 'sws_cron_health_state';

	/**
	 * Snapshot of the current WP-Cron state. Doesn't schedule anything — use
	 * `cron_test_run` to kick off a fresh ping.
	 */
	public function cron_test_status(): WP_REST_Response
	{
		return new WP_REST_Response( $this->cron_test_payload(), 200 );
	}

	/**
	 * Schedule a one-off event 30 seconds in the future and return state so
	 * the UI can poll for completion. If WP-Cron is healthy the hook will
	 * fire and update the option.
	 */
	public function cron_test_run(): WP_REST_Response
	{
		$now      = time();
		$run_at   = $now + 30;
		$state    = [
			'started_at'  => $now,
			'scheduled_for' => $run_at,
			'fired_at'    => 0,
		];
		update_option( self::CRON_TEST_OPTION, $state, false );

		// Make sure we don't have a stale event blocking a new schedule.
		wp_clear_scheduled_hook( self::CRON_TEST_HOOK );

		$scheduled = wp_schedule_single_event( $run_at, self::CRON_TEST_HOOK );

		return new WP_REST_Response(
			array_merge(
				$this->cron_test_payload(),
				[
					'just_scheduled' => true,
					'schedule_ok'    => false !== $scheduled,
				]
			),
			200
		);
	}

	/**
	 * Build the payload returned by both GET and POST. Includes the most
	 * useful diagnostics: whether DISABLE_WP_CRON is set, when the last
	 * test fired, and a list of upcoming SquareWooSync-related events so we
	 * can confirm the scheduler has actual work queued.
	 */
	private function cron_test_payload(): array
	{
		$state = get_option( self::CRON_TEST_OPTION, [] );
		if ( ! is_array( $state ) ) {
			$state = [];
		}

		$now            = time();
		$started_at     = (int) ( $state['started_at'] ?? 0 );
		$scheduled_for  = (int) ( $state['scheduled_for'] ?? 0 );
		$fired_at       = (int) ( $state['fired_at'] ?? 0 );
		$next_scheduled = wp_next_scheduled( self::CRON_TEST_HOOK );

		$status = 'idle';
		if ( $started_at && ! $fired_at ) {
			if ( $scheduled_for && $now < $scheduled_for ) {
				$status = 'pending';
			} elseif ( $scheduled_for && ( $now - $scheduled_for ) > 600 ) {
				// Hook was due 10+ minutes ago and hasn't fired — likely WP-Cron is broken.
				$status = 'failed';
			} else {
				$status = 'waiting';
			}
		} elseif ( $fired_at && $started_at ) {
			$status = 'success';
		}

		return [
			'status'             => $status,
			'started_at'         => $started_at,
			'scheduled_for'      => $scheduled_for,
			'fired_at'           => $fired_at,
			'next_scheduled'     => $next_scheduled ? (int) $next_scheduled : 0,
			'now'                => $now,
			'disable_wp_cron'    => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'alternate_wp_cron'  => defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON,
			'plugin_events'      => $this->upcoming_plugin_events(),
		];
	}

	/**
	 * Upcoming WP-Cron events whose hook name starts with our prefix or
	 * Action Scheduler's group prefix, so we can show the user we're not
	 * just relying on a one-off test.
	 */
	private function upcoming_plugin_events(): array
	{
		$cron = _get_cron_array();
		if ( ! is_array( $cron ) ) {
			return [];
		}

		$prefixes = [ 'square-woo-sync', 'sws_', 'squarewoosync', 'action_scheduler' ];
		$out      = [];

		foreach ( $cron as $timestamp => $hooks ) {
			if ( ! is_array( $hooks ) ) {
				continue;
			}
			foreach ( $hooks as $hook => $events ) {
				$matched = false;
				foreach ( $prefixes as $p ) {
					if ( 0 === strpos( $hook, $p ) ) {
						$matched = true;
						break;
					}
				}
				if ( ! $matched ) {
					continue;
				}
				$out[] = [
					'hook'      => (string) $hook,
					'timestamp' => (int) $timestamp,
				];
				if ( count( $out ) >= 25 ) {
					return $out;
				}
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ *
	 * Debug log
	 * ------------------------------------------------------------------ */

	public function log_read( WP_REST_Request $request ): WP_REST_Response
	{
		$lines    = max( 50, min( 5000, (int) ( $request->get_param( 'lines' ) ?: 200 ) ) );
		$category = strtoupper( (string) $request->get_param( 'category' ) );

		$path = DebugLogger::get_log_path();
		$raw  = self::tail( $path, $lines * 4 );

		// Build category list across the unfiltered tail.
		$categories = [];
		foreach ( $raw as $l ) {
			if ( preg_match( '/\]\s+\S+\s+\[([A-Z0-9_]+)\]/', $l, $m ) ) {
				$categories[ $m[1] ] = true;
			}
		}
		ksort( $categories );

		$out = $raw;
		if ( '' !== $category ) {
			$out = array_values( array_filter( $out, function ( $l ) use ( $category ) {
				return false !== stripos( $l, '[' . $category . ']' );
			} ) );
		}
		$out = array_slice( $out, -$lines );

		return new WP_REST_Response( [
			'lines'      => $out,
			'categories' => array_keys( $categories ),
			'size_kb'    => file_exists( $path ) ? round( filesize( $path ) / 1024, 1 ) : 0,
			'path'       => $path,
			'enabled'    => DebugLogger::isLoggingEnabled(),
		] );
	}

	public function log_clear(): WP_REST_Response
	{
		DebugLogger::clear();
		return new WP_REST_Response( [ 'success' => true, 'message' => 'Debug log cleared.' ] );
	}

	/* ------------------------------------------------------------------ *
	 * Display line item metadata toggle
	 * ------------------------------------------------------------------ */

	public function display_meta_get(): WP_REST_Response
	{
		return new WP_REST_Response( [ 'enabled' => 'yes' === get_option( 'squarewoosync_display_metadata', 'no' ) ] );
	}

	public function display_meta_set( WP_REST_Request $request ): WP_REST_Response
	{
		$enabled = (bool) $request->get_param( 'enabled' );
		update_option( 'squarewoosync_display_metadata', $enabled ? 'yes' : 'no' );
		return new WP_REST_Response( [ 'success' => true, 'enabled' => $enabled ] );
	}

	/* ------------------------------------------------------------------ *
	 * Helpers
	 * ------------------------------------------------------------------ */

	/**
	 * Read the last N lines of a (potentially large) file.
	 *
	 * @return string[]
	 */
	private static function tail( string $path, int $line_count ): array
	{
		if ( ! file_exists( $path ) || ! is_readable( $path ) ) {
			return [];
		}
		$fh = @fopen( $path, 'rb' );
		if ( ! $fh ) {
			return [];
		}
		$buffer = '';
		$chunk  = 8192;
		$pos    = -1;
		$lines  = 0;
		fseek( $fh, 0, SEEK_END );
		$size   = ftell( $fh );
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
		if ( '' === end( $arr ) ) {
			array_pop( $arr );
		}
		return array_slice( $arr, -$line_count );
	}
}
