<?php

namespace Pixeldev\SquareWooSync\REST;

use WP_REST_Controller;
use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;
use Pixeldev\SquareWooSync\Square\SquareHelper;
use Pixeldev\SquareWooSync\Square\SquareInventory;
use Pixeldev\SquareWooSync\Logger\DebugLogger;
use Pixeldev\SquareWooSync\Logger\Logger;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * REST Controller for Square Inventory Synchronization
 *
 * Handles triggering, status checking, and data retrieval for inventory sync.
 *
 * The actual fetch work runs in the background on Action Scheduler: trigger_sync()
 * enqueues the `sws_run_inventory_sync` hook (group `square_imports`) and the
 * JobRunner wires that hook to run_sync() on this controller.
 *
 * @since 7.0.0
 */
class InventorySyncController extends WP_REST_Controller
{
    /**
     * Action Scheduler hook that executes run_sync().
     *
     * @var string
     */
    const SYNC_HOOK = 'sws_run_inventory_sync';

    /**
     * Action Scheduler group for the sync hook.
     *
     * @var string
     */
    const SYNC_GROUP = 'square_imports';

    /**
     * The namespace of this controller's route.
     *
     * @var string
     */
    protected $namespace = 'sws/v1';

    /**
     * The base of this controller's route.
     *
     * @var string
     */
    protected $base = 'inventory-sync';

    /**
     * Register the routes for inventory sync
     */
    public function register_routes()
    {
        // Trigger inventory sync
        register_rest_route($this->namespace, '/' . $this->base . '/trigger', [
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => [$this, 'trigger_sync'],
                'permission_callback' => [$this, 'check_permission'],
                'args' => [
                    'force' => [
                        'default' => false,
                        'sanitize_callback' => 'rest_sanitize_boolean',
                        'description' => 'Force sync even if one is in progress',
                    ],
                ],
            ],
        ]);

        // Get sync status
        register_rest_route($this->namespace, '/' . $this->base . '/status', [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [$this, 'get_status'],
                'permission_callback' => [$this, 'check_permission'],
            ],
        ]);

        // Get inventory data
        register_rest_route($this->namespace, '/' . $this->base . '/data', [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [$this, 'get_data'],
                'permission_callback' => [$this, 'check_permission'],
                'args' => [
                    'page' => [
                        'default' => 1,
                        'sanitize_callback' => 'absint',
                    ],
                    'per_page' => [
                        'default' => 20,
                        'sanitize_callback' => 'absint',
                    ],
                    'search' => [
                        'default' => '',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'category' => [
                        'default' => '',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'status' => [
                        'default' => '',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ],
        ]);

        // Clear stuck sync
        register_rest_route($this->namespace, '/' . $this->base . '/clear', [
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => [$this, 'clear_sync'],
                'permission_callback' => [$this, 'check_permission'],
            ],
        ]);
    }

    /**
     * Check if user has permission to access endpoints
     */
    public function check_permission()
    {
        return current_user_can('manage_woocommerce');
    }

    /**
     * Trigger inventory sync from Square.
     *
     * Enqueues the background run via Action Scheduler instead of the Pro
     * wp-queue job system.
     */
    public function trigger_sync(WP_REST_Request $request)
    {
        try {
            $force = $request->get_param('force');

            if (!function_exists('as_enqueue_async_action')) {
                return new WP_REST_Response([
                    'success' => false,
                    'message' => 'Action Scheduler is not available. Ensure WooCommerce is installed and active, then try again.',
                ], 500);
            }

            // Clear any queued sync runs FIRST so duplicates can't accumulate.
            if (function_exists('as_unschedule_all_actions')) {
                as_unschedule_all_actions(self::SYNC_HOOK, [], self::SYNC_GROUP);
            }

            // Get current sync status
            $sync_status = $this->get_sync_status();

            // Check if sync is already running
            if (!$force && in_array($sync_status['state'], ['queuing', 'processing', 'matching'])) {
                // Check if it's been stuck for more than 5 minutes
                $last_update = $sync_status['last_update'] ?? 0;
                $stuck_time = time() - $last_update;

                if ($stuck_time < 300) { // Less than 5 minutes
                    return new WP_REST_Response([
                        'success' => false,
                        'message' => 'Sync already in progress',
                        'status' => $sync_status,
                    ], 409);
                }

                // It's stuck, clear it
                DebugLogger::log('INVENTORY_SYNC', 'Clearing stuck sync status', [
                    'stuck_time_seconds' => $stuck_time,
                    'last_update' => $last_update,
                    'current_state' => $sync_status['state']
                ], 'warning');
                $this->clear_sync_status();
            }

            // Validate Square token
            $squareHelper = new SquareHelper();
            if ($squareHelper->get_active_token() === null) {
                return new WP_REST_Response([
                    'success' => false,
                    'message' => 'Square access token not configured',
                ], 401);
            }

            // Ensure inventory table exists
            $this->ensure_inventory_table();

            // Clear old inventory data if forcing
            if ($force) {
                $this->clear_inventory_table();
            }

            // Update sync status to queuing. Reset the resume cursor so a fresh
            // trigger never resumes from a stale cursor left by an earlier run.
            $this->update_sync_status([
                'state' => 'queuing',
                'progress' => 0,
                'total' => 0,
                'message' => 'Preparing to sync inventory...',
                'started_at' => time(),
                'last_update' => time(),
                'resume_cursor' => null,
                'products_saved' => 0,
            ]);

            DebugLogger::log('INVENTORY_SYNC', 'Triggering inventory sync', [
                'force' => $force,
            ], 'info');

            // Queue the background run via Action Scheduler
            $action_id = as_enqueue_async_action(self::SYNC_HOOK, [], self::SYNC_GROUP);

            if (!$action_id) {
                $this->update_sync_status([
                    'state' => 'failed',
                    'message' => 'Failed to queue sync job',
                ]);

                return new WP_REST_Response([
                    'success' => false,
                    'message' => 'Failed to queue sync job',
                ], 500);
            }

            // Update status to processing
            $this->update_sync_status([
                'state' => 'processing',
                'message' => 'Sync job queued, processing will begin shortly...',
            ]);

            return new WP_REST_Response([
                'success' => true,
                'message' => 'Inventory sync started',
                'job_id' => $action_id,
                'status' => $this->get_sync_status(),
            ], 200);

        } catch (\Exception $e) {
            DebugLogger::log('INVENTORY_SYNC', 'Error triggering sync', [
                'error' => $e->getMessage(),
            ], 'error');

            $this->update_sync_status([
                'state' => 'failed',
                'message' => $e->getMessage(),
            ]);

            return new WP_REST_Response([
                'success' => false,
                'message' => 'Failed to start sync: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get current sync status
     */
    public function get_status(WP_REST_Request $request)
    {
        $status = $this->get_sync_status();

        // Auto-clear if stuck for more than 30 minutes
        if (in_array($status['state'], ['queuing', 'processing', 'matching'])) {
            $last_update = $status['last_update'] ?? 0;
            if (time() - $last_update > 1800) {
                $this->clear_sync_status();
                $status = $this->get_sync_status();
            }
        }

        // Return in consistent format with success key
        return new WP_REST_Response([
            'success' => true,
            'status' => $status,
        ], 200);
    }

    /**
     * Get inventory data
     * Returns data in the same format as the original get_square_inventory endpoint
     *
     * Improvements:
     * - Search uses case-insensitive LIKE on name, description, ID and full JSON text
     *   This catches product names, SKUs in variations, and variation names
     * - Category filter uses JSON_SEARCH to search within arrays
     * - Location filter uses JSON_SEARCH for array searching
     * - Archive filter properly handles 'hide', 'show', and 'archived_only' values
     * - Ecom filter properly handles 'ecom' value and uses JSON_UNQUOTE
     * - Sorting uses JSON_UNQUOTE and CAST for proper type handling
     */
    public function get_data(WP_REST_Request $request)
    {
        global $wpdb;

        // Check sync status first - if syncing, return loading state
        $sync_status = $this->get_sync_status();
        if (in_array($sync_status['state'], ['queuing', 'processing'])) {
            return new WP_REST_Response([
                'success' => true, // Add success key for frontend compatibility
                'message' => 'Inventory loading',
                'loading' => true,
                'finished' => false,
                'data' => [],
                'inventory' => [], // Some frontend code expects this key
                'sync_status' => $sync_status,
                'total' => 0,
                'pages' => 0,
            ], 200);
        }

        // Ensure table exists
        $this->ensure_inventory_table();

        $table_name = $wpdb->prefix . 'square_inventory';

        // Get parameters - support both naming conventions for compatibility
        $page = $request->get_param('page') ?: 1;
        $per_page = $request->get_param('per_page') ?: $request->get_param('page_size') ?: 20;
        $search = $request->get_param('search') ?: '';
        $category = $request->get_param('category') ?: '';
        $status = $request->get_param('status') ?: '';
        $orderby = $request->get_param('orderby') ?: '';
        $order = strtoupper($request->get_param('order') ?: 'ASC');

        // Additional filters from original implementation
        $location = $request->get_param('location') ?: '';
        $archive = $request->get_param('archive') ?: '';
        $ecom = $request->get_param('ecom') ?: '';

        $offset = ($page - 1) * $per_page;

        // Build query with all filters
        $where_clauses = [];
        $where_values = [];

        if (!empty($search)) {
            // Search in name, description, SKU, and product ID
            // For arrays like variations, we need to search in the raw JSON or use multiple queries
            $search_like = '%' . $wpdb->esc_like($search) . '%';

            // Build a comprehensive search that checks:
            // 1. Product name (direct JSON path)
            // 2. Product description (direct JSON path)
            // 3. Product ID (direct JSON path)
            // 4. Any SKU in variations array (search in raw JSON near "sku" key)
            // 5. Any variation name (search in raw JSON)
            $search_clause = "(
                LOWER(JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.item_data.name'))) LIKE LOWER(%s) OR
                LOWER(JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.item_data.description'))) LIKE LOWER(%s) OR
                LOWER(JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.id'))) LIKE LOWER(%s) OR
                LOWER(CAST(product_data AS CHAR)) LIKE LOWER(%s)
            )";

            $where_clauses[] = $search_clause;
            $where_values[] = $search_like; // For name
            $where_values[] = $search_like; // For description
            $where_values[] = $search_like; // For ID
            $where_values[] = $search_like; // For full text search in JSON (catches SKU, variation names, etc.)
        }

        if (!empty($category)) {
            // Search for category ID or name in the categories array using JSON functions
            $where_clauses[] = "(
                JSON_SEARCH(product_data, 'one', %s, NULL, '$.item_data.categories[*].id') IS NOT NULL OR
                JSON_SEARCH(LOWER(product_data), 'one', LOWER(%s), NULL, '$.item_data.categories[*].name') IS NOT NULL
            )";
            $where_values[] = $category;
            $where_values[] = $category;
        }

        if (!empty($status)) {
            // Handle status filter (imported/not_imported)
            if ($status === 'imported' || $status === 'matched') {
                $where_clauses[] = "JSON_EXTRACT(product_data, '$.imported') = true";
            } elseif ($status === 'not_imported' || $status === 'not_matched') {
                $where_clauses[] = "(JSON_EXTRACT(product_data, '$.imported') = false OR JSON_EXTRACT(product_data, '$.imported') IS NULL)";
            }
        }

        if (!empty($archive)) {
            // Handle archive filter - 'hide' means hide archived products
            if ($archive === 'hide') {
                $where_clauses[] = "(JSON_EXTRACT(product_data, '$.is_archived') = false OR JSON_EXTRACT(product_data, '$.is_archived') IS NULL)";
            } elseif ($archive === 'show') {
                // Show all products including archived - no filter needed
            } elseif ($archive === 'archived_only') {
                $where_clauses[] = "JSON_EXTRACT(product_data, '$.is_archived') = true";
            }
        }

        if (!empty($ecom)) {
            // Ecom filter keys off Square's real ecom_visibility field
            // (VISIBLE | HIDDEN | UNINDEXED | UNAVAILABLE), NOT location presence.
            // Items where Square omits the field (null) are treated as visible so
            // pre-resync caches and non-Retail accounts aren't filtered to nothing.
            if ($ecom === 'ecom' || $ecom === 'visible' || $ecom === 'true') {
                $where_clauses[] = "(JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.item_data.ecom_visibility')) = 'VISIBLE' OR JSON_EXTRACT(product_data, '$.item_data.ecom_visibility') IS NULL)";
            } elseif ($ecom === 'hidden' || $ecom === 'false') {
                $where_clauses[] = "(JSON_EXTRACT(product_data, '$.item_data.ecom_visibility') IS NOT NULL AND JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.item_data.ecom_visibility')) != 'VISIBLE')";
            }
        }

        if (!empty($location)) {
            // Handle location filter - check if product is present at the location using JSON_SEARCH
            if ($location === 'location') {
                // Filter for products that have any location defined
                $where_clauses[] = "JSON_LENGTH(JSON_EXTRACT(product_data, '$.present_at_location_ids')) > 0";
            } else {
                // Filter for specific location ID
                $where_clauses[] = "JSON_SEARCH(product_data, 'one', %s, NULL, '$.present_at_location_ids[*]') IS NOT NULL";
                $where_values[] = $location;
            }
        }

        $where_sql = !empty($where_clauses) ? 'WHERE ' . implode(' AND ', $where_clauses) : '';

        // Build order clause
        $order_sql = '';
        if (!empty($orderby)) {
            // Map orderby fields to JSON paths - use JSON_UNQUOTE for text fields to avoid sorting issues
            $orderby_map = [
                'name' => "JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.item_data.name'))",
                'sku' => "JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.item_data.variations[0].item_variation_data.sku'))",
                'price' => "CAST(JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.item_data.variations[0].item_variation_data.price_money.amount')) AS SIGNED)",
                'inventory_count' => "CAST(JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.inventory_count')) AS SIGNED)",
                'status' => "JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.imported'))",
            ];

            if (isset($orderby_map[$orderby])) {
                $order_sql = "ORDER BY {$orderby_map[$orderby]} {$order}";
            } else {
                $order_sql = "ORDER BY id DESC"; // Default ordering
            }
        } else {
            $order_sql = "ORDER BY id DESC";
        }

        // Get total count
        $count_query = "SELECT COUNT(*) FROM {$table_name} {$where_sql}";
        if (!empty($where_values)) {
            $count_query = $wpdb->prepare($count_query, ...$where_values);
        }

        // Debug logging
        DebugLogger::log('INVENTORY_DATA', 'Executing inventory data query', [
            'count_query' => $count_query,
            'where_clauses' => $where_clauses,
            'where_values' => $where_values,
            'filters' => compact('category', 'status', 'location', 'archive', 'ecom', 'search', 'orderby', 'order'),
        ], 'debug');

        $total = (int) $wpdb->get_var($count_query);

        // Get data with ordering
        $data_query = "SELECT * FROM {$table_name} {$where_sql} {$order_sql} LIMIT %d OFFSET %d";
        $query_values = array_merge($where_values, [$per_page, $offset]);
        $results = $wpdb->get_results($wpdb->prepare($data_query, ...$query_values), ARRAY_A);

        DebugLogger::log('INVENTORY_DATA', 'Query results', [
            'total_count' => $total,
            'returned_count' => count($results),
            'page' => $page,
            'per_page' => $per_page,
        ], 'debug');

        // Decode JSON data and match with WooCommerce products if needed
        $inventory = [];
        foreach ($results as $row) {
            $product_data = json_decode($row['product_data'], true);

            // Add matching status with WooCommerce (this would need actual matching logic)
            if (!isset($product_data['is_matched'])) {
                $product_data['is_matched'] = $this->check_woo_match($product_data);
            }

            $inventory[] = $product_data;
        }

        // Return in the same format as original endpoint
        $response = new WP_REST_Response([
            'success' => true, // Add success key for frontend compatibility
            'message' => 'Data has been fetched',
            'loading' => false,
            'finished' => true,
            'data' => $inventory,
            'inventory' => $inventory, // Some frontend code expects this key
            'sync_status' => $sync_status,
            'total' => $total,
            'pages' => ceil($total / $per_page),
        ], 200);

        $response->header('X-WP-Total', $total);
        $response->header('X-WP-TotalPages', ceil($total / $per_page));

        return $response;
    }

    /**
     * Check if product is matched with WooCommerce
     * This is a placeholder - implement actual matching logic
     */
    private function check_woo_match($product_data)
    {
        // Check if SKU exists in WooCommerce
        if (!empty($product_data['item_data']['variations'])) {
            foreach ($product_data['item_data']['variations'] as $variation) {
                $sku = $variation['item_variation_data']['sku'] ?? '';
                if (!empty($sku)) {
                    global $wpdb;
                    $product_id = $wpdb->get_var($wpdb->prepare(
                        "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value = %s LIMIT 1",
                        $sku
                    ));

                    if ($product_id) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Clear stuck sync and remove any queued runs from Action Scheduler
     */
    public function clear_sync(WP_REST_Request $request)
    {
        // Clear the sync status option
        $this->clear_sync_status();

        // Clear the legacy isFetching flag in settings
        $settings = get_option('square-woo-sync_settings', []);
        if (isset($settings['inventory']['isFetching'])) {
            $settings['inventory']['isFetching'] = 0;
            update_option('square-woo-sync_settings', $settings);
        }

        // Remove any queued sync runs from Action Scheduler
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions(self::SYNC_HOOK, [], self::SYNC_GROUP);
        }

        // Clear all caches to ensure frontend gets fresh status
        $this->clear_all_caches();

        DebugLogger::log('INVENTORY_SYNC', 'Sync cancelled and queued jobs cleared', [], 'info');

        return new WP_REST_Response([
            'success' => true,
            'message' => 'Sync cancelled and jobs cleared',
            'status' => $this->get_sync_status(),
        ], 200);
    }

    /**
     * Run the inventory sync. Executed in the background by Action Scheduler
     * via the `sws_run_inventory_sync` hook (see JobRunner).
     *
     * Ported from the Pro InventorySyncJob work loop: batch-fetches the Square
     * catalog + inventory via SquareInventory, saves rows to
     * {prefix}square_inventory incrementally, and updates the sync-status
     * option as it goes. When the PHP time budget is reached the resume cursor
     * is persisted and a fresh Action Scheduler run is queued to continue.
     * After the fetch completes, rows already linked to WooCommerce products
     * are marked as imported, then the state is set to completed.
     *
     * Never lets an error escape: any failure sets state=failed with a message
     * so the UI cannot hang in a processing state.
     */
    public function run_sync()
    {
        global $wpdb;

        try {
            $start_time = microtime(true);

            // Detect the server's PHP timeout dynamically and keep a safety
            // buffer so the resume cursor can be saved and a continuation
            // queued before the process is killed.
            $max_execution_time = (int) ini_get('max_execution_time');
            $timeout_limit = ($max_execution_time > 0) ? $max_execution_time : 120;
            $safe_timeout = max(30, min(600, (int) ($timeout_limit * 0.75)));

            DebugLogger::log('INVENTORY_SYNC_JOB', 'Starting inventory sync', [
                'server_timeout' => $timeout_limit,
                'safe_timeout' => $safe_timeout,
            ], 'info');
            Logger::log('info', 'Retrieving Square Inventory');

            // Check if resuming from a previous timed-out run
            $sync_status = $this->get_sync_status();
            $resume_cursor = $sync_status['resume_cursor'] ?? null;
            $products_already_saved = $sync_status['products_saved'] ?? 0;

            // Update status to processing
            $this->update_sync_status([
                'state' => 'processing',
                'message' => $resume_cursor ? "Resuming sync... ({$products_already_saved} products saved)" : 'Initializing Square connection...',
                'progress' => $products_already_saved,
            ]);

            // Initialize Square inventory handler with error handling
            try {
                $squareInv = new SquareInventory();
            } catch (\Exception $e) {
                DebugLogger::log('INVENTORY_SYNC_JOB', 'Failed to initialize SquareInventory', [
                    'error' => $e->getMessage(),
                ], 'error');

                throw new \Exception('Failed to initialize Square connection: ' . $e->getMessage());
            }

            // Update status after successful initialization
            $this->update_sync_status([
                'message' => 'Fetching inventory from Square...',
            ]);

            // Ensure table exists before starting
            $this->ensure_inventory_table();

            $table_name = $wpdb->prefix . 'square_inventory';

            // Get ACTUAL count from database instead of relying on saved status.
            // This prevents count inflation from resumed runs.
            $cumulative_products = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table_name}");

            $chunk_count = 0;
            $total_products = 0; // Products fetched in THIS run only
            $timed_out = false;
            $continuation_cursor = null;

            // Retrieve inventory in batches, saving each chunk as it arrives
            try {
                $squareInv->retrieve_inventory_in_batches(function ($chunk, $current_cursor) use (&$chunk_count, &$total_products, &$cumulative_products, &$timed_out, &$continuation_cursor, $start_time, $safe_timeout, $table_name) {
                    global $wpdb;

                    // Plain time-budget check BEFORE processing: resuming from
                    // $current_cursor re-fetches this (unsaved) chunk.
                    if ((microtime(true) - $start_time) >= $safe_timeout) {
                        $timed_out = true;
                        $continuation_cursor = $current_cursor;
                        throw new \Exception('Inventory sync time budget reached');
                    }

                    $chunk_count++;
                    $total_products += count($chunk);

                    // IMMEDIATE SAVE: keeps memory flat and allows resuming
                    $this->save_chunk_to_db($chunk);

                    // Actual cumulative count from the database after the save
                    $cumulative_products = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table_name}");

                    // Update progress with cumulative count
                    $this->update_sync_status([
                        'message' => "Retrieved {$cumulative_products} products from Square...",
                        'progress' => $cumulative_products,
                        'total' => $cumulative_products,
                        'products_saved' => $cumulative_products, // Track cumulative for resume
                    ]);

                    // Check again AFTER the save: this chunk is already
                    // persisted; the resume re-fetches it and the REPLACE
                    // writes are idempotent.
                    if ((microtime(true) - $start_time) >= $safe_timeout) {
                        $timed_out = true;
                        $continuation_cursor = $current_cursor;
                        throw new \Exception('Inventory sync time budget reached');
                    }
                }, $resume_cursor);
            } catch (\Exception $e) {
                if (!$timed_out) {
                    DebugLogger::log('INVENTORY_SYNC_JOB', 'Failed during batch retrieval', [
                        'error' => $e->getMessage(),
                    ], 'error');

                    throw new \Exception('Failed to retrieve inventory from Square: ' . $e->getMessage());
                }
            }

            if ($timed_out) {
                // Graceful stop before the PHP limit: persist the cursor and
                // hand off to a fresh Action Scheduler run (separate process).
                $this->update_sync_status([
                    'state' => 'processing',
                    'message' => "Saved {$cumulative_products} products, continuing in background...",
                    'progress' => $cumulative_products,
                    'products_saved' => $cumulative_products,
                    'resume_cursor' => $continuation_cursor,
                ]);

                if (function_exists('as_enqueue_async_action')) {
                    as_enqueue_async_action(self::SYNC_HOOK, [], self::SYNC_GROUP);

                    DebugLogger::log('INVENTORY_SYNC_JOB', 'Time budget reached, continuation queued', [
                        'products_saved' => $cumulative_products,
                        'has_cursor' => !empty($continuation_cursor),
                    ], 'info');
                } else {
                    $this->update_sync_status([
                        'state' => 'failed',
                        'message' => 'Sync ran out of time and Action Scheduler is unavailable to continue it.',
                    ]);
                    $this->clear_all_caches();
                }

                return;
            }

            if ($total_products === 0 && $cumulative_products === 0) {
                // Only treat as "no products" if the database is also empty.
                // A continuation run may fetch 0 NEW products but the DB
                // already has everything.
                $settings_check = get_option('square-woo-sync_settings', []);
                $had_category_filter = !empty($settings_check['specificCategories']);

                $message = $had_category_filter
                    ? 'No products found in selected categories'
                    : 'No products found in Square';

                DebugLogger::log('INVENTORY_SYNC_JOB', $message, [
                    'category_filter_active' => $had_category_filter,
                ], 'warning');

                $this->update_sync_status([
                    'state' => 'completed',
                    'message' => $message,
                    'progress' => 0,
                    'total' => 0,
                    'resume_cursor' => null,
                ]);

                $this->reset_legacy_fetch_flag();
                $this->clear_all_caches();

                return;
            }

            // Mark rows already linked to WooCommerce products as imported.
            // Pro ran this as a separate InventoryMatchJob; here it runs inline
            // since matching is local database work.
            $this->update_sync_status([
                'state' => 'matching',
                'message' => "Matching {$cumulative_products} products to WooCommerce...",
                'progress' => $cumulative_products,
                'total' => $cumulative_products,
                'resume_cursor' => null,
                'products_saved' => $cumulative_products,
            ]);

            $matched = $this->mark_existing_products();

            $this->update_sync_status([
                'state' => 'completed',
                'message' => "Successfully matched {$matched} products to WooCommerce",
                'progress' => $cumulative_products,
                'total' => $cumulative_products,
                'resume_cursor' => null,
                'products_saved' => $cumulative_products,
            ]);

            $this->reset_legacy_fetch_flag();
            $this->clear_all_caches();

            DebugLogger::log('INVENTORY_SYNC_JOB', 'Inventory sync completed successfully', [
                'total_products' => $cumulative_products,
                'matched' => $matched,
                'duration' => round(microtime(true) - $start_time, 2),
            ], 'success');

            Logger::log('info', "Inventory sync completed: {$cumulative_products} products, {$matched} matched to WooCommerce");

        } catch (\Exception $e) {
            Logger::log('error', 'Inventory sync failed', [
                'error' => $e->getMessage(),
            ]);

            DebugLogger::log('INVENTORY_SYNC_JOB', 'Inventory sync failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ], 'error');

            $this->update_sync_status([
                'state' => 'failed',
                'message' => 'Sync failed: ' . $e->getMessage(),
                'error' => $e->getMessage(),
            ]);

            $this->reset_legacy_fetch_flag();
            $this->clear_all_caches();
        }
    }

    /**
     * Save a single chunk of inventory data to database immediately.
     * This allows incremental saving without holding all products in memory.
     *
     * @param array $chunk Array of product data for this chunk
     */
    private function save_chunk_to_db($chunk)
    {
        global $wpdb;
        $table_name = $wpdb->prefix . 'square_inventory';

        $wpdb->query('START TRANSACTION');

        try {
            foreach ($chunk as $product) {
                // Validate product and flag product type
                $product = $this->validate_product($product);

                // Convert the product array to JSON
                $json_product = json_encode($product);
                if ($json_product === false) {
                    throw new \Exception('Failed to encode product to JSON: ' . print_r($product, true));
                }

                // Use REPLACE to insert or update
                $wpdb->replace(
                    $table_name,
                    [
                        'product_id' => $product['id'],
                        'product_data' => $json_product,
                    ],
                    [
                        '%s',
                        '%s',
                    ]
                );
            }

            $wpdb->query('COMMIT');

        } catch (\Exception $e) {
            $wpdb->query('ROLLBACK');
            throw new \Exception('Database save failed for chunk: ' . $e->getMessage());
        }
    }

    /**
     * Determine product type from the variation count.
     *
     * @param array $product Product data from Square API
     * @return array Modified product data with the type flag
     */
    private function validate_product($product)
    {
        // Check if product has variations and determine product type
        if (isset($product['item_data']['variations']) && is_array($product['item_data']['variations'])) {
            if (count($product['item_data']['variations']) > 1) {
                $product['type'] = 'variable';
            } else {
                // Single variation = simple product
                $product['type'] = 'simple';
            }
        } else {
            // No variations = simple product
            $product['type'] = 'simple';
        }

        return $product;
    }

    /**
     * Check which Square products already exist in WooCommerce and mark them
     * as imported. Ported from the Pro InventoryMatchJob: the WC link maps are
     * built with two indexed postmeta queries, then the inventory table is
     * updated in keyset-paginated batches (WHERE id > ? ORDER BY id).
     *
     * @return int Number of products marked as imported.
     */
    private function mark_existing_products()
    {
        global $wpdb;
        $table_name = $wpdb->prefix . 'square_inventory';
        $batch_size = 500;

        $total_products = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table_name}");

        if (empty($total_products)) {
            return 0;
        }

        // Parent links: every WC product carrying a Square product id.
        $wc_product_map = [];
        $rows = $wpdb->get_results(
            "SELECT post_id, meta_value AS square_id
             FROM {$wpdb->postmeta}
             WHERE meta_key = 'square_product_id'
               AND meta_value <> ''",
            ARRAY_A
        );
        foreach ($rows as $row) {
            $wc_product_map[$row['square_id']] = $row['post_id'];
        }
        unset($rows);

        // Variation links: WC posts carrying a Square variation id, plus
        // square_product_id (covers simple products linked to Square variations).
        // Order the query by meta_key so 'square_product_id' rows are applied
        // first and 'square_variation_id' rows overwrite them — giving the
        // variation id deterministic priority on any meta_value collision.
        $variation_map = [];
        $rows = $wpdb->get_results(
            "SELECT post_id, meta_value AS square_id
             FROM {$wpdb->postmeta}
             WHERE meta_key IN ('square_variation_id', 'square_product_id')
               AND meta_value <> ''
             ORDER BY meta_key ASC",
            ARRAY_A
        );
        foreach ($rows as $row) {
            $variation_map[$row['square_id']] = $row['post_id'];
        }
        unset($rows);

        $updated_count = 0;
        $processed = 0;
        $last_id = 0;

        while (true) {
            // Keyset-paginated batch — uses the PRIMARY KEY, no deep OFFSET.
            $batch = $wpdb->get_results($wpdb->prepare(
                "SELECT id, product_id, product_data
                 FROM {$table_name}
                 WHERE id > %d
                 ORDER BY id ASC
                 LIMIT %d",
                $last_id,
                $batch_size
            ), ARRAY_A);

            if (empty($batch)) {
                break;
            }

            $updates_sql = [];
            $batch_product_ids = [];

            foreach ($batch as $row) {
                $last_id = (int) $row['id'];
                $square_id = $row['product_id'];
                $product_data = json_decode($row['product_data'], true);

                if (!$product_data) {
                    continue;
                }

                $parent_imported = isset($wc_product_map[$square_id]);
                $any_variation_imported = false;

                if ($parent_imported) {
                    $product_data['imported'] = true;
                    $product_data['woocommerce_product_id'] = $wc_product_map[$square_id];
                }

                // Always check variations regardless of parent match — this
                // handles WC simple products matched to Square variations.
                if (isset($product_data['item_data']['variations']) && is_array($product_data['item_data']['variations'])) {
                    foreach ($product_data['item_data']['variations'] as &$variation) {
                        $var_id = $variation['id'] ?? null;
                        if ($var_id && isset($variation_map[$var_id])) {
                            $variation['imported'] = true;
                            $variation['woocommerce_product_id'] = $variation_map[$var_id];
                            $any_variation_imported = true;

                            if (isset($variation['item_variation_data'])) {
                                $variation['item_variation_data']['imported'] = true;
                                $variation['item_variation_data']['woocommerce_product_id'] = $variation_map[$var_id];
                            }
                        } else {
                            $variation['imported'] = false;
                            if (isset($variation['item_variation_data'])) {
                                $variation['item_variation_data']['imported'] = false;
                            }
                        }
                    }
                    unset($variation); // break the reference
                }

                if ($parent_imported || $any_variation_imported) {
                    // Marked imported if the parent matched OR any variation
                    // matched (WC simple products → Square variations scenario).
                    $product_data['imported'] = true;
                    $updated_count++;
                } else {
                    $product_data['imported'] = false;
                }

                $json_data = $wpdb->prepare('%s', wp_json_encode($product_data));
                $escaped_id = $wpdb->prepare('%s', $square_id);
                $updates_sql[] = "WHEN {$escaped_id} THEN {$json_data}";
                $batch_product_ids[] = $escaped_id;
            }

            // ONE UPDATE for the whole batch via CASE.
            if (!empty($updates_sql)) {
                $case_sql = implode(' ', $updates_sql);
                $ids_list = implode(',', $batch_product_ids);

                $wpdb->query(
                    "UPDATE {$table_name}
                     SET product_data = CASE product_id
                         {$case_sql}
                     END
                     WHERE product_id IN ({$ids_list})"
                );
            }

            $batch_count = count($batch);
            $processed += $batch_count;

            $this->update_sync_status([
                'message' => "Matching products to WooCommerce... ({$processed}/{$total_products})",
                'progress' => min($processed, $total_products),
            ]);

            unset($batch, $updates_sql, $batch_product_ids);

            // Fewer rows than a full batch means we've reached the end.
            if ($batch_count < $batch_size) {
                break;
            }
        }

        DebugLogger::log('INVENTORY_SYNC_JOB', 'Marked existing products as imported', [
            'updated_count' => $updated_count,
            'total_checked' => $total_products,
        ], 'info');

        return $updated_count;
    }

    /**
     * Reset the legacy isFetching flag in settings.
     */
    private function reset_legacy_fetch_flag()
    {
        $settings = get_option('square-woo-sync_settings', []);
        if (isset($settings['inventory']['isFetching'])) {
            $settings['inventory']['isFetching'] = 0;
            update_option('square-woo-sync_settings', $settings);
        }
    }

    /**
     * Clear all caches to ensure frontend gets fresh data
     * Supports WordPress object cache, LiteSpeed, WP Rocket, W3 Total Cache, etc.
     */
    private function clear_all_caches()
    {
        // Clear WordPress object cache
        wp_cache_flush();

        // LiteSpeed Cache
        if (class_exists('LiteSpeed_Cache_API') && method_exists('LiteSpeed_Cache_API', 'purge_all')) {
            \LiteSpeed_Cache_API::purge_all();
        }

        // LiteSpeed Cache (newer versions)
        if (class_exists('\LiteSpeed\Purge')) {
            \LiteSpeed\Purge::purge_all();
        }

        // WP Rocket
        if (function_exists('rocket_clean_domain')) {
            rocket_clean_domain();
        }

        // W3 Total Cache
        if (function_exists('w3tc_flush_all')) {
            w3tc_flush_all();
        }

        // WP Super Cache
        if (function_exists('wp_cache_clear_cache')) {
            wp_cache_clear_cache();
        }

        // SG Optimizer (SiteGround)
        if (function_exists('sg_cachepress_purge_cache')) {
            sg_cachepress_purge_cache();
        }

        // WP Engine
        if (class_exists('WpeCommon')) {
            if (method_exists('WpeCommon', 'purge_memcached')) {
                \WpeCommon::purge_memcached();
            }
            if (method_exists('WpeCommon', 'purge_varnish_cache')) {
                \WpeCommon::purge_varnish_cache();
            }
        }

        // Generic action hook for other cache plugins
        do_action('sws_after_inventory_sync_clear_cache');
    }

    /**
     * Get sync status from options
     */
    private function get_sync_status()
    {
        $default = [
            'state' => 'idle', // idle, queuing, processing, matching, completed, failed
            'progress' => 0,
            'total' => 0,
            'message' => '',
            'started_at' => null,
            'completed_at' => null,
            'last_update' => null,
            'error' => null,
        ];

        return get_option('sws_inventory_sync_status', $default);
    }

    /**
     * Update sync status
     */
    private function update_sync_status($updates)
    {
        $status = $this->get_sync_status();
        $status = array_merge($status, $updates);
        $status['last_update'] = time();

        // Set completed_at if state is completed or failed
        if (in_array($status['state'], ['completed', 'failed']) && !isset($updates['completed_at'])) {
            $status['completed_at'] = time();
        }

        update_option('sws_inventory_sync_status', $status);
    }

    /**
     * Clear sync status
     */
    private function clear_sync_status()
    {
        // Delete the option
        delete_option('sws_inventory_sync_status');

        // Force clear any object cache for this option
        wp_cache_delete('sws_inventory_sync_status', 'options');
        wp_cache_delete('notoptions', 'options');
        wp_cache_delete('alloptions', 'options');

        // Double-check by setting to idle state instead of just deleting
        // This ensures the status is definitively cleared even with aggressive caching
        update_option('sws_inventory_sync_status', [
            'state' => 'idle',
            'progress' => 0,
            'total' => 0,
            'message' => '',
            'started_at' => null,
            'completed_at' => null,
            'last_update' => time(),
            'error' => null,
            'resume_cursor' => null,
            'products_saved' => 0,
        ]);
    }

    /**
     * Ensure inventory table exists
     */
    private function ensure_inventory_table()
    {
        global $wpdb;
        $table_name = $wpdb->prefix . 'square_inventory';

        // Always use utf8mb4 charset and matching collation
        // JSON columns require utf8mb4, and mismatched charset/collation (e.g. latin1 + utf8mb4_unicode_ci) causes CREATE TABLE to fail
        $charset = 'utf8mb4';
        $collate = 'utf8mb4_unicode_ci';

        // Check if table exists
        if ($wpdb->get_var("SHOW TABLES LIKE '$table_name'") != $table_name) {
            // Create the table with explicit charset and collation
            $sql = "CREATE TABLE IF NOT EXISTS $table_name (
                id INT NOT NULL AUTO_INCREMENT,
                product_id VARCHAR(255) NOT NULL,
                product_data JSON NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY product_id (product_id)
            ) DEFAULT CHARACTER SET $charset COLLATE $collate;";

            require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
            dbDelta($sql);
        }
    }

    /**
     * Clear inventory table
     */
    private function clear_inventory_table()
    {
        global $wpdb;
        $table_name = $wpdb->prefix . 'square_inventory';
        $wpdb->query("TRUNCATE TABLE {$table_name}");
    }
}
