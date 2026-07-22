<?php

namespace Pixeldev\SquareWooSync\REST;

use Pixeldev\SquareWooSync\Abstracts\RESTController;
use Pixeldev\SquareWooSync\Logger\Logger;
use Pixeldev\SquareWooSync\Square\SquareInventory;
use Pixeldev\SquareWooSync\Square\SquareHelper;
use WP_REST_Server;
use WP_REST_Response;
use WP_REST_Request;
use WP_Error;

if (!defined('ABSPATH')) {
  exit; // Exit if accessed directly
}

class SquareController extends RESTController
{
  /**
   * Endpoint namespace.
   *
   * @var string
   */
  protected $namespace = 'sws/v1';

  /**
   * Route base.
   *
   * @var string
   */
  protected $base = 'square-inventory';

  /**
   * Registers the routes for handling inventory.
   *
   * @return void
   */

  public function register_routes()
  {
    $routes = [
      ['', WP_REST_Server::READABLE, 'get_square_inventory', 'check_permission'],
      ['/import', WP_REST_Server::EDITABLE, 'import_to_woocommerce', 'check_permission'],
      ['/import/count', WP_REST_Server::READABLE, 'get_import_all_count', 'check_permission'],
      ['/restore-backup', WP_REST_Server::EDITABLE, 'import_inventory_csv', 'check_permission'],
      ['/saved-inventory', WP_REST_Server::READABLE, 'get_saved_inventory', 'check_permission'],
      ['/saved-inventory/search', WP_REST_Server::READABLE, 'search_inventory', 'check_permission'],
      ['/categories', WP_REST_Server::READABLE, 'get_square_categories', 'check_permission'],
      ['/import/status', WP_REST_Server::READABLE, 'get_import_status', 'check_permission'],
      ['/import/stop', WP_REST_Server::EDITABLE, 'stop_import', 'check_permission'],
      ['/clear-stuck', WP_REST_Server::EDITABLE, 'clear_stuck_inventory_sync', 'check_permission'],
      ['/export', WP_REST_Server::READABLE, 'export_inventory', 'check_permission'],
      ['/unlinked-count', WP_REST_Server::READABLE, 'get_unlinked_count', 'check_permission'],
      ['/delete-unlinked', WP_REST_Server::EDITABLE, 'delete_unlinked_products', 'check_permission'],

    ];

    foreach ($routes as $route) {
      $args = [
        'methods' => $route[1],
        'callback' => [$this, $route[2]],
        'permission_callback' => [$this, $route[3]],
      ];

      if ($route[0] === '/saved-inventory/search') {
        $args[] = array(
          'search' => array(
            'description' => __('Search query for products (name, sku, or square product id).', 'squarewoosync'),
            'type'        => 'string',
            'required'    => false,
          ),
          'category' => array(
            'description' => __('Category filter.', 'squarewoosync'),
            'type'        => 'string',
            'required'    => false,
          ),
          'status' => array(
            'description' => __('Status filter.', 'squarewoosync'),
            'type'        => 'string',
            'required'    => false,
          ),
          'page' => array(
            'description' => __('Page number.', 'squarewoosync'),
            'type'        => 'integer',
            'required'    => false,
            'default'     => 1,
          ),
          'per_page' => array(
            'description' => __('Number of items per page.', 'squarewoosync'),
            'type'        => 'integer',
            'required'    => false,
            'default'     => 20,
          ),
        );
      }
      register_rest_route($this->namespace, '/' . $this->base . $route[0], $args);
    }
  }

  /**
   * Retrieves Square categories, with transient caching and optional force refresh.
   *
   * @param WP_REST_Request $request
   * @return WP_REST_Response|WP_Error
   */
  public function get_square_categories(WP_REST_Request $request)
  {
    $cache_key = 'sws_square_categories';
    $force_refresh = $request->get_param('force');

    if (!$force_refresh && ($cached = get_transient($cache_key)) !== false) {
      return new WP_REST_Response([
        'categories' => $cached,
        'cached' => true,
      ], 200);
    }

    try {
      $squareInventory = new \Pixeldev\SquareWooSync\Square\SquareInventory();
      $categories = $squareInventory->get_all_square_categories();

      if (!is_wp_error($categories)) {
        set_transient($cache_key, $categories, 600); // Cache for 10 minutes
      }

      return new WP_REST_Response([
        'categories' => $categories,
        'cached' => false,
      ], 200);
    } catch (\Exception $e) {
      return new WP_Error(
        'categories_error',
        'Failed to get categories: ' . $e->getMessage(),
        ['status' => 500]
      );
    }
  }

  /**
   * Retrieve WooCommerce product data with minimal memory usage.
   *
   * @return array
   */
  public function get_woocommerce_products()
  {
    global $wpdb;

    // Execute the query directly and return results
    $results = $wpdb->get_results("
    SELECT p.ID, p.post_title AS name, meta1.meta_value AS sku, meta2.meta_value AS square_product_id, meta3.meta_value AS square_variation_id
    FROM {$wpdb->prefix}posts AS p
    LEFT JOIN {$wpdb->prefix}postmeta AS meta1 ON (p.ID = meta1.post_id AND meta1.meta_key = '_sku')
    LEFT JOIN {$wpdb->prefix}postmeta AS meta2 ON (p.ID = meta2.post_id AND meta2.meta_key = 'square_product_id')
    LEFT JOIN {$wpdb->prefix}postmeta AS meta3 ON (p.ID = meta3.post_id AND meta3.meta_key = 'square_variation_id')
    WHERE p.post_type IN ('product', 'product_variation')
    ORDER BY p.ID", ARRAY_A);

    return $results;
  }

  /**
   * Compares Square SKU with WooCommerce SKU for matching purposes and updates the import status.
   *
   * @param array  $squareInventory   Inventory data from Square.
   * @param array  $woocommerceProducts WooCommerce products data.
   * @param object $square            Square helper object.
   * @return array                    Updated inventory data.
   */
  public function compare_skus($squareInventory, $woocommerceProducts, $square)
  {
    $categories = $square->get_all_square_categories();
    $result = [];

    // Create a mapping of WooCommerce square_product_id to WooCommerce product IDs.
    $squareProductIdMapping = [];
    foreach ($woocommerceProducts as $wcProduct) {
      $wcSquareProductId = $wcProduct['square_product_id'] ?? null;
      $wcSquareVariationId = $wcProduct['square_variation_id'] ?? null;
      $wcProductId = $wcProduct['ID'] ?? null;

      if ($wcSquareProductId && $wcProductId) {
        $squareProductIdMapping[$wcSquareProductId] = $wcProductId;
      }

      if ($wcSquareVariationId && $wcProductId) {
        $squareProductIdMapping[$wcSquareVariationId] = $wcProductId;
      }
    }

    foreach ($squareInventory as $squareItem) {
      $itemData = $squareItem;

      // Process categories if present.
      if (isset($itemData['item_data']['categories'])) {
        // Create a lookup array.
        $lookup = [];
        foreach ($categories as $item) {
          $lookup[$item['id']] = $item;
        }

        // Merge category details.
        foreach ($itemData['item_data']['categories'] as &$item) {
          if (isset($lookup[$item['id']])) {
            $item['name'] = $lookup[$item['id']]['name'];
            $item['parent_id'] = $lookup[$item['id']]['parent_id'];
          }
        }
        unset($item); // Break the reference.
      }

      $squareProductId = $itemData['id'] ?? null;
      // Default imported status is false.
      $itemData['imported'] = false;
      if ($squareProductId && isset($squareProductIdMapping[$squareProductId])) {
        $itemData['imported'] = true;
        $itemData['woocommerce_product_id'] = $squareProductIdMapping[$squareProductId];
      }

      // Process variations for SKU matching.
      if (isset($itemData['item_data']['variations'])) {
        foreach ($itemData['item_data']['variations'] as &$variation) {
          $variationId = $variation['id'] ?? null;
          $variation['imported'] = false;
          if ($variationId && isset($squareProductIdMapping[$variationId])) {
            $variation['imported'] = true;
            $variation['woocommerce_product_id'] = $squareProductIdMapping[$variationId];
          }
        }
        unset($variation); // Break the reference.
      }

      // Additional check for simple products with square_variation_id in WooCommerce products.
      foreach ($woocommerceProducts as $wcProduct) {
        if (isset($wcProduct['square_variation_id'])) {
          $squareVariationId = $wcProduct['square_variation_id'];
          if (
            $squareVariationId &&
            in_array($squareVariationId, array_column($itemData['item_data']['variations'], 'id'))
          ) {
            $itemData['imported'] = true;
            $itemData['woocommerce_product_id'] = $wcProduct['ID'];
          }
        }
      }


      // --- Determine product type based on variation count ---
      if (isset($itemData['item_data']['variations']) && is_array($itemData['item_data']['variations'])) {
        if (count($itemData['item_data']['variations']) > 1) {
          $itemData['type'] = 'variable';
          // Note: Products without item_option_values are now supported via fallback attribute
        } else {
          $itemData['type'] = 'simple';
        }
      } else {
        $itemData['type'] = 'simple';
      }

      // ------------------------------------------------------------------------

      $result[] = $itemData;
    }

    return $result;
  }

  public function get_square_inventory(WP_REST_Request $request)
  {
    global $wpdb;
    try {

      $woocommerceInstalled = $this->check_woocommerce();
      if (!$woocommerceInstalled) {
        return rest_ensure_response(new WP_Error(424, 'Woocommerce not installed or activated'));
      }
      $squareHelper = new SquareHelper();

      if ($squareHelper->get_active_token() === null) {
        return rest_ensure_response(new WP_Error(401, 'Invalid access token'));
      }

      $force = $request->get_param('force') === 'true';
      $table_name = $wpdb->prefix . 'square_inventory';
      $cron_option = 'update_square_inventory_cron';
      
      // Ensure table exists
      $this->ensure_inventory_table_exists();

      if ($force) {
        self::clear_inventory_table();

        // Ensure settings exist
        $settings = get_option('square-woo-sync_settings', []);
        if (!isset($settings['inventory'])) {
          $settings['inventory'] = [];
        }
        $settings['inventory']['isFetching'] = 1;
        update_option('square-woo-sync_settings', $settings);

        // Run the sync in the background via a single cron event so the
        // REST request returns immediately.
        if (!wp_next_scheduled($cron_option)) {
          wp_schedule_single_event(time(), $cron_option);
        }

        // Failsafe: if the cron event never executes (WP-Cron broken), make
        // sure the isFetching flag still gets cleared eventually.
        if (!wp_next_scheduled('sws_reset_is_fetching')) {
          wp_schedule_single_event(time() + 900, 'sws_reset_is_fetching');
        }

        return new WP_REST_Response(['message' => 'Fetching data, please wait...', 'loading' => true, 'data' => ['finished' => false]], 200);
      } else {
        // Ensure settings exist
        $settings = get_option('square-woo-sync_settings', []);
        if (!isset($settings['inventory'])) {
          $settings['inventory'] = [];
        }
        $isRunning = isset($settings['inventory']['isFetching']) ? $settings['inventory']['isFetching'] : 0;

        if (wp_next_scheduled($cron_option) || $isRunning === 1) {
          return new WP_REST_Response(['message' => 'Data is being fetched, please wait...', 'loading' => true, 'data' => []], 200);
        }

        $per_page = $request->get_param('page_size') ?? 10;

        // 1. Get total count of records (no LIMIT)
        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table_name}");

        // 2. Query the first $per_page rows
        $results = $wpdb->get_results(
          $wpdb->prepare(
            "SELECT * FROM {$table_name} LIMIT %d",
            $per_page
          ),
          ARRAY_A
        );

        // 3. Unserialize the data
        $inventory = array();
        foreach ($results as $row) {
          $inventory[] = json_decode($row['product_data'], true);
        }

        $filteredTotal = $total; // The total count from the database (assumes LIKE filtering is sufficient)
        $response = rest_ensure_response(['message' => 'Data has been fetched', 'loading' => false, 'data' => $inventory]);
        $response->header('X-WP-Total', $filteredTotal);
        $response->header('X-WP-TotalPages', ceil($filteredTotal / $per_page));


        return $response;
      }
    } catch (\Exception $e) {
      error_log('Error in get_square_inventory: ' . $e->getMessage());
      return new WP_REST_Response(['message' => 'An error occurred: ' . $e->getMessage(), 'loading' => false, 'data' => []], 500);
    }
  }

  /**
   * Updates the Square inventory and saves it to the database.
   *
   * @return void
   */
  public static function update_square_inventory_function()
  {
    try {
      \Pixeldev\SquareWooSync\Logger\DebugLogger::log('INVENTORY_SYNC', 'update_square_inventory_function called', [], 'info');

      // Check if already running
      $settings = get_option('square-woo-sync_settings', []);
      if (!isset($settings['inventory'])) {
        $settings['inventory'] = [];
      }
      if (!empty($settings['inventory']['isFetching'])) {
        // Check if it's been stuck for more than 30 minutes
        $last_started = get_option('sws_inventory_sync_started', 0);
        $stuck_time = time() - $last_started;

        if ($stuck_time > 1800) { // 30 minutes
          Logger::log('warning', 'Inventory sync was stuck, clearing and restarting', [
            'stuck_for_seconds' => $stuck_time
          ]);
          \Pixeldev\SquareWooSync\Logger\DebugLogger::log('INVENTORY_SYNC', 'Clearing stuck sync', [
            'stuck_for_seconds' => $stuck_time
          ], 'warning');

          // Clear the stuck flag
          $settings['inventory']['isFetching'] = 0;
          update_option('square-woo-sync_settings', $settings);
          delete_option('sws_inventory_sync_started');
        } else {
          Logger::log('info', 'Inventory sync already in progress, skipping', [
            'running_for_seconds' => $stuck_time
          ]);
          \Pixeldev\SquareWooSync\Logger\DebugLogger::log('INVENTORY_SYNC', 'Sync already in progress', [
            'running_for_seconds' => $stuck_time
          ], 'info');
          return;
        }
      }

      // Failsafe: make sure the isFetching flag can never stay stuck forever.
      if (!wp_next_scheduled('sws_reset_is_fetching')) {
        wp_schedule_single_event(time() + 900, 'sws_reset_is_fetching');
      }

      // Mark as started
      update_option('sws_inventory_sync_started', time());

      // Set isFetching flag
      $settings['inventory']['isFetching'] = 1;
      update_option('square-woo-sync_settings', $settings);
      \Pixeldev\SquareWooSync\Logger\DebugLogger::log('INVENTORY_SYNC', 'Set isFetching flag', [], 'info');

      // Validate token
      $squareHelper = new SquareHelper();
      if ($squareHelper->get_active_token() === null) {
        throw new \Exception('Access token not set or invalid.');
      }

      Logger::log('info', 'Starting inventory sync');
      \Pixeldev\SquareWooSync\Logger\DebugLogger::log('INVENTORY_SYNC', 'Token validated, starting sync', [], 'info');

      // Clear table and mark the sync as running for the polling endpoints.
      self::clear_inventory_table();
      set_transient('update_square_inventory_cron', true, 0);

      $squareInv = new SquareInventory();
      $instance  = new self();

      // Get all WC products once in memory (usually smaller than the entire Square catalog).
      $woocommerceProducts = $instance->get_woocommerce_products();

      // Fetch items chunk-by-chunk, compare, then immediately save each chunk.
      $squareInv->retrieve_inventory_in_batches(function ($squareProductsChunk) use ($instance, $squareInv, $woocommerceProducts) {
        // Compare SKUs
        $matched = $instance->compare_skus($squareProductsChunk, $woocommerceProducts, $squareInv);

        // Save chunk to DB
        $instance->save_inventory_to_db($matched);

        // Release memory
        unset($matched, $squareProductsChunk);
      });

      // Done. Clean up.
      delete_transient('update_square_inventory_cron');

      // Mark fetching done
      $settings['inventory']['isFetching'] = 0;
      update_option('square-woo-sync_settings', $settings);
      delete_option('sws_inventory_sync_started');

      // Attempt to remove the failsafe scheduled event, if it exists
      $timestamp = wp_next_scheduled('sws_reset_is_fetching');
      if ($timestamp) {
        wp_unschedule_event($timestamp, 'sws_reset_is_fetching');
      }

      Logger::log('success', 'Inventory sync completed');

    } catch (\Exception $e) {
      Logger::log('error', 'Inventory sync failed', [
        'error' => $e->getMessage()
      ]);

      // Reset status if something fails
      $settings = get_option('square-woo-sync_settings', []);
      if (!isset($settings['inventory'])) {
        $settings['inventory'] = [];
      }
      $settings['inventory']['isFetching'] = 0;
      update_option('square-woo-sync_settings', $settings);
      delete_option('sws_inventory_sync_started');
      delete_transient('update_square_inventory_cron');
    }
  }

  public static function reset_is_fetching_failsafe()
  {
    // We only do this if isFetching is still 1
    $settings = get_option('square-woo-sync_settings', []);
    if (!isset($settings['inventory'])) {
      $settings['inventory'] = [];
    }

    if (!empty($settings['inventory']['isFetching'])) {
      $settings['inventory']['isFetching'] = 0;
      update_option('square-woo-sync_settings', $settings);
    }
  }
  
  /**
   * SQL WHERE fragment that matches "unlinked" rows in the square_inventory
   * table — Square items that are NOT imported/linked to a WooCommerce product.
   *
   * An item is considered unlinked when its top-level `imported` flag is absent
   * or false. This mirrors the `not_imported` status filter used by the table
   * search query so the count/delete operations stay in lockstep with what the
   * user sees in the inventory table.
   *
   * @return string
   */
  private function unlinked_where_clause()
  {
    return "(JSON_EXTRACT(product_data, '$.imported') IS NULL OR LOWER(JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.imported'))) = 'false')";
  }

  /**
   * Return how many Square products in the local inventory table are NOT
   * linked to a WooCommerce product. Used by the frontend to warn the user
   * before they trigger a destructive delete.
   *
   * @param WP_REST_Request $request
   * @return WP_REST_Response
   */
  public function get_unlinked_count(WP_REST_Request $request)
  {
    global $wpdb;

    try {
      $this->ensure_inventory_table_exists();
      $table_name = $wpdb->prefix . 'square_inventory';

      $where = $this->unlinked_where_clause();
      $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table_name}");
      $unlinked = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table_name} WHERE {$where}");

      return rest_ensure_response([
        'success'  => true,
        'unlinked' => $unlinked,
        'total'    => $total,
      ]);
    } catch (\Throwable $e) {
      return rest_ensure_response(new WP_Error('unlinked_count_failed', $e->getMessage(), ['status' => 500]));
    }
  }

  /**
   * Delete every Square catalog item that is NOT linked/imported to a
   * WooCommerce product, based on the local inventory table data.
   *
   * IMPORTANT: this operates on the cached inventory table, so the frontend
   * must make clear the user should refresh the table first to avoid deleting
   * products that were imported since the last sync.
   *
   * Flow:
   *   1. Collect the Square catalog object IDs of all unlinked rows.
   *   2. Delete them from Square via /catalog/batch-delete (chunks of 200).
   *   3. Remove the successfully-deleted rows from the local inventory table.
   *
   * @param WP_REST_Request $request
   * @return WP_REST_Response
   */
  public function delete_unlinked_products(WP_REST_Request $request)
  {
    global $wpdb;

    try {
      $woocommerceInstalled = $this->check_woocommerce();
      if (!$woocommerceInstalled) {
        return rest_ensure_response(new WP_Error(424, 'Woocommerce not installed or activated'));
      }

      $squareHelper = new SquareHelper();
      if ($squareHelper->get_active_token() === null) {
        return rest_ensure_response(new WP_Error(401, 'Invalid access token'));
      }

      $this->ensure_inventory_table_exists();
      $table_name = $wpdb->prefix . 'square_inventory';
      $where      = $this->unlinked_where_clause();

      // Collect Square catalog object IDs of all unlinked products.
      $ids = $wpdb->get_col("SELECT product_id FROM {$table_name} WHERE {$where}");
      $ids = array_values(array_filter(array_map('strval', (array) $ids)));

      if (empty($ids)) {
        return rest_ensure_response([
          'success' => true,
          'deleted' => 0,
          'failed'  => 0,
          'message' => 'No unlinked Square products to delete.',
        ]);
      }

      $deleted_ids = [];
      $errors      = [];

      // Square's batch-delete accepts up to 200 object IDs per request.
      foreach (array_chunk($ids, 200) as $chunk) {
        $response = $squareHelper->square_api_request(
          '/catalog/batch-delete',
          'POST',
          ['object_ids' => array_values($chunk)]
        );

        if (!empty($response['success'])) {
          // Square returns the actual deleted object IDs (items + their
          // child variations). Match back to the item IDs we requested so
          // we only prune rows we know were removed.
          $returned = $response['data']['deleted_object_ids'] ?? [];
          $returned_set = array_flip(array_map('strval', (array) $returned));

          foreach ($chunk as $id) {
            if (isset($returned_set[$id])) {
              $deleted_ids[] = $id;
            }
          }
        } else {
          $errors[] = $response['error'] ?? 'Unknown Square API error';
        }
      }

      // Remove successfully-deleted rows from the local inventory table so the
      // table reflects the change without a full Square resync.
      if (!empty($deleted_ids)) {
        foreach (array_chunk($deleted_ids, 200) as $del_chunk) {
          $placeholders = implode(',', array_fill(0, count($del_chunk), '%s'));
          $wpdb->query(
            $wpdb->prepare(
              "DELETE FROM {$table_name} WHERE product_id IN ({$placeholders})",
              $del_chunk
            )
          );
        }
      }

      $deleted_count = count($deleted_ids);
      $failed_count  = count($ids) - $deleted_count;

      Logger::log(
        'info',
        'Deleted unlinked Square products',
        ['requested' => count($ids), 'deleted' => $deleted_count, 'failed' => $failed_count]
      );

      $payload = [
        'success' => empty($errors),
        'deleted' => $deleted_count,
        'failed'  => $failed_count,
        'message' => sprintf('Deleted %d unlinked Square product(s).', $deleted_count),
      ];

      if (!empty($errors)) {
        $payload['errors']  = $errors;
        $payload['message'] = sprintf(
          'Deleted %d unlinked Square product(s), but %d could not be deleted.',
          $deleted_count,
          $failed_count
        );
      }

      return rest_ensure_response($payload);
    } catch (\Throwable $e) {
      return rest_ensure_response(new WP_Error('delete_unlinked_failed', $e->getMessage(), ['status' => 500]));
    }
  }

  /**
   * Ensure the inventory table exists
   * Creates the table if it doesn't exist
   *
   * @return void
   */
  private function ensure_inventory_table_exists()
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

      \Pixeldev\SquareWooSync\Logger\DebugLogger::log('INVENTORY_SYNC', 'Created inventory table', [], 'info');
    }
  }
  
  /**
   * Clear stuck inventory sync status
   * This endpoint can be called to manually clear stuck inventory sync
   *
   * @param WP_REST_Request $request
   * @return WP_REST_Response
   */
  public function clear_stuck_inventory_sync(WP_REST_Request $request)
  {
    try {
      // Clear the inventory fetching flag
      $settings = get_option('square-woo-sync_settings', []);
      $was_stuck = false;
      
      if (!empty($settings['inventory']['isFetching'])) {
        $was_stuck = true;
        $settings['inventory']['isFetching'] = 0;
        update_option('square-woo-sync_settings', $settings);
      }
      
      // Clear any transients
      delete_transient('update_square_inventory_cron');
      delete_option('sws_inventory_sync_started');

      // Clear any scheduled events
      $timestamp = wp_next_scheduled('update_square_inventory_cron');
      if ($timestamp) {
        wp_unschedule_event($timestamp, 'update_square_inventory_cron');
      }
      
      // Remove the failsafe scheduled event
      $timestamp = wp_next_scheduled('sws_reset_is_fetching');
      if ($timestamp) {
        wp_unschedule_event($timestamp, 'sws_reset_is_fetching');
      }
      
      Logger::log('info', 'Cleared stuck inventory sync status', [
        'was_stuck' => $was_stuck
      ]);
      
      return new WP_REST_Response([
        'success' => true,
        'message' => $was_stuck ? 'Stuck inventory sync cleared successfully' : 'No stuck inventory sync found',
        'was_stuck' => $was_stuck
      ], 200);
      
    } catch (\Exception $e) {
      Logger::log('error', 'Failed to clear stuck inventory sync', [
        'error' => $e->getMessage()
      ]);
      
      return new WP_REST_Response([
        'success' => false,
        'message' => 'Failed to clear stuck inventory sync: ' . $e->getMessage()
      ], 500);
    }
  }
  
  /**
   * Check if a variation exists in WooCommerce by Square ID
   * 
   * @param string $square_variation_id
   * @return bool
   */
  private function check_variation_exists_by_square_id($square_variation_id)
  {
    // Check both possible meta keys that might be used
    $args = [
      'post_type' => ['product', 'product_variation'],
      'post_status' => 'any',
      'meta_query' => [
        'relation' => 'OR',
        [
          'key' => 'square_variation_id',
          'value' => $square_variation_id,
          'compare' => '='
        ],
        [
          'key' => 'square_product_id',
          'value' => $square_variation_id,
          'compare' => '='
        ]
      ],
      'posts_per_page' => 1,
      'fields' => 'ids'
    ];
    
    $product_ids = get_posts($args);
    return !empty($product_ids);
  }



  /**
   * Retrieves saved inventory items based on a search query.
   *
   * Searches for the term in:
   *   - The top–level product id (from the JSON)
   *   - The product name (item_data['name'])
   *   - Any SKU in the product’s variations (item_data['variations'][…]['item_variation_data']['sku'])
   *
   * Also supports pagination and server‐side sorting.
   *
   * Expected GET parameters:
   *   - search: the search term
   *   - page: current page (1-based)
   *   - per_page: items per page
   *   - orderby: (optional) the field to sort on (allowed: id, name, sku, price)
   *   - order: (optional) "asc" or "desc" (default asc)
   *
   * @param WP_REST_Request $request Full details about the request.
   * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
   */
  public function search_inventory(WP_REST_Request $request)
  {
    try {
      global $wpdb;
      $table_name = $wpdb->prefix . 'square_inventory';
      
      // Ensure table exists
      $this->ensure_inventory_table_exists();

      // 1) Get parameters
      $search   = trim($request->get_param('search') ?? '');
      $page     = max(1, (int) $request->get_param('page', 1));
      $per_page = max(1, min(100, (int) $request->get_param('per_page', 10)));
      $offset   = ($page - 1) * $per_page;

      // Sorting parameters
      $sortBy         = sanitize_text_field($request->get_param('orderby'));
      $sortOrderInput = strtoupper(sanitize_text_field($request->get_param('order')));
      $sortOrder      = ($sortOrderInput === 'DESC') ? 'DESC' : 'ASC';

      // Filter parameters
      $categoryFilter = trim($request->get_param('category') ?? '');
      $statusFilter   = trim($request->get_param('status') ?? '');
      $ecomFilter   = trim($request->get_param('ecom') ?? '');
      $archiveFilter   = trim($request->get_param('archive') ?? '');
      $locationParam  = $request->get_param('location') ?? '';

      // Retrieve settings for default location if needed
      $pluginSettings = get_option('square-woo-sync_settings', []);
      $defaultLocation = '';
      if (isset($pluginSettings['location'])) {
        $defaultLocation = strtolower($pluginSettings['location']);
      }

      // Allowed sort keys mapping (using JSON extraction)
      $allowedSort = array(
        'id'     => "JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.id'))",
        'name'   => "JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.item_data.name'))",
        'sku'    => "JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.item_data.variations[0].item_variation_data.sku'))",
        'price'  => "CAST(JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.item_data.variations[0].item_variation_data.price_money.amount')) AS UNSIGNED)",
        'status' => "JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.imported'))",
        'stock'  => "CAST(JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.item_data.variations[0].inventory_count')) AS UNSIGNED)",
        'type'   => "CASE WHEN JSON_LENGTH(JSON_EXTRACT(product_data, '$.item_data.variations')) > 1 THEN 'variable' ELSE 'simple' END"
      );

      $orderByClause = '';
      if ($sortBy && array_key_exists($sortBy, $allowedSort)) {
        $orderByClause = " ORDER BY " . $allowedSort[$sortBy] . " " . $sortOrder;
      }

      // 2) Build the WHERE clause and collect parameters.
      // We'll use LOWER() for case-insensitive matching.
      $clauses = array();
      $where_params = array();

      // Search filter: match against product_id or product_data (converted to lowercase)
      if ($search !== '') {
        $search_lower = strtolower($wpdb->esc_like($search));
        $like = '%' . $search_lower . '%';
        $clauses[] = "(LOWER(product_id) LIKE %s OR LOWER(product_data) LIKE %s)";
        $where_params[] = $like;
        $where_params[] = $like;
      }

      // Category filter
      if ($categoryFilter !== '') {
        $cat_lower = strtolower($categoryFilter);
        $clauses[] = "JSON_SEARCH(LOWER(JSON_EXTRACT(product_data, '$.item_data.categories')), 'one', %s, NULL, '$[*].name') IS NOT NULL";
        $where_params[] = $cat_lower;
      }

      // Status filter
      if ($statusFilter === 'imported') {
        $clauses[] = "LOWER(JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.imported'))) = 'true'";
      } elseif ($statusFilter === 'not_imported') {
        $clauses[] = "(JSON_EXTRACT(product_data, '$.imported') IS NULL OR LOWER(JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.imported'))) = 'false')";
      }

      // Ecom filter: 'ecom' = only products available on Square's online store.
      // Keys off Square's ecom_visibility field (VISIBLE), not location presence.
      // Null (Square omitted the field) is treated as visible to avoid filtering
      // pre-resync caches / non-Retail accounts down to nothing.
      if ($ecomFilter === 'ecom') {
        $clauses[] = "(JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.item_data.ecom_visibility')) = 'VISIBLE' OR JSON_EXTRACT(product_data, '$.item_data.ecom_visibility') IS NULL)";
      }

      // Archive filter: if set to 'hide', exclude products with is_archived=true.
      if ($archiveFilter === 'hide') {
        $clauses[] = "(JSON_EXTRACT(product_data, '$.is_archived') IS NULL OR LOWER(JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.is_archived'))) != 'true')";
      }

      // Location filter: only add if the parameter is provided (even as empty string, we treat that as "reset")
      if (!empty($locationParam)) {
        // only if $locationParam is non-empty, then apply the filter
        if (!empty($defaultLocation)) {
          $loc = strtolower($defaultLocation);
          $clauses[] = "JSON_CONTAINS(LOWER(JSON_EXTRACT(product_data, '$.present_at_location_ids')), %s) = 1";
          $where_params[] = json_encode($defaultLocation);
        }
      }

      // Combine the clauses into one WHERE clause if any conditions exist.
      $where_sql = '';
      if (!empty($clauses)) {
        $where_sql = 'WHERE ' . implode(' AND ', $clauses);
      }

      // Debug: Log the prepared COUNT SQL query.
      $preparedCountSql = $wpdb->prepare("SELECT COUNT(*) FROM {$table_name} {$where_sql}", $where_params);

      // 3) Count matching rows.
      $count_sql = "SELECT COUNT(*) FROM {$table_name} {$where_sql}";
      $total = (int) $wpdb->get_var($wpdb->prepare($count_sql, $where_params));

      // Debug: Log the prepared data query.
      $data_sql = "SELECT * FROM {$table_name} {$where_sql} {$orderByClause} LIMIT %d OFFSET %d";
      $all_params = array_merge($where_params, array($per_page, $offset));
      $preparedDataSql = $wpdb->prepare($data_sql, $all_params);

      // 4) Execute the data query.
      $results = $wpdb->get_results($preparedDataSql, ARRAY_A);

      $inventory = array();
      foreach ($results as $row) {
        $decoded = json_decode($row['product_data'], true);
        if ($decoded) {
          // Fix variation import status if needed
          if (isset($decoded['item_data']['variations']) && is_array($decoded['item_data']['variations'])) {
            $needs_update = false;
            foreach ($decoded['item_data']['variations'] as &$variation) {
              // Ensure imported flag exists at root level for frontend compatibility
              if (!isset($variation['imported'])) {
                // Check nested level first
                if (isset($variation['item_variation_data']['imported'])) {
                  $variation['imported'] = $variation['item_variation_data']['imported'];
                  $needs_update = true;
                } else {
                  // Check if variation exists in WooCommerce by meta query
                  $variation_exists = $this->check_variation_exists_by_square_id($variation['id']);
                  $variation['imported'] = $variation_exists;
                  if (isset($variation['item_variation_data'])) {
                    $variation['item_variation_data']['imported'] = $variation_exists;
                  }
                  $needs_update = true;
                }
              }
              
              // Also ensure woocommerce_product_id is at root if it exists nested
              if (!isset($variation['woocommerce_product_id']) && isset($variation['item_variation_data']['woocommerce_product_id'])) {
                $variation['woocommerce_product_id'] = $variation['item_variation_data']['woocommerce_product_id'];
                $needs_update = true;
              }
            }
            
            // Update database if we made changes
            if ($needs_update) {
              $wpdb->update(
                $table_name,
                ['product_data' => json_encode($decoded)],
                ['product_id' => $decoded['id']],
                ['%s'],
                ['%s']
              );
            }
          }
          
          $inventory[] = $decoded;
        }
      }

      // 5) Return the response with pagination headers.
      $response = rest_ensure_response($inventory);
      $response->header('X-WP-Total', $total);
      $response->header('X-WP-TotalPages', ceil($total / $per_page));


      return $response;
    } catch (\Exception $e) {
      return new WP_Error(
        'search_inventory_error',
        'An error occurred while searching inventory: ' . $e->getMessage(),
        array('status' => 500)
      );
    }
  }



  /**
   * Fetches saved inventory data from the database (limited to 10).
   *
   * @return WP_REST_Response|WP_Error
   */
  public function get_saved_inventory(WP_REST_Request $request)
  {
    $settings = get_option('square-woo-sync_settings', []);

    // Check if the cron job is already running
    if (isset($settings['inventory']['isFetching']) && $settings['inventory']['isFetching'] === 1) {
      return new WP_REST_Response(['message' => 'Inventory loading', 'finished' => false], 200);
    }

    global $wpdb;
    $table_name = $wpdb->prefix . 'square_inventory';
    
    // Ensure table exists
    $this->ensure_inventory_table_exists();

    // We'll define per_page = 10 for this "first 10" scenario.
    $per_page = $request->get_param('page_size') ?? 10;

    // 1. Get total count of records (no LIMIT)
    $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table_name}");

    // 2. Query the first $per_page rows
    $results = $wpdb->get_results(
      $wpdb->prepare(
        "SELECT * FROM {$table_name} LIMIT %d",
        $per_page
      ),
      ARRAY_A
    );

    // 3. Unserialize the data and fix variation import status
    $inventory = array();
    foreach ($results as $row) {
      $product_data = json_decode($row['product_data'], true);
      
      // Fix variation import status if needed
      if ($product_data && isset($product_data['item_data']['variations']) && is_array($product_data['item_data']['variations'])) {
        $needs_update = false;
        foreach ($product_data['item_data']['variations'] as &$variation) {
          // Ensure imported flag exists at root level for frontend compatibility
          if (!isset($variation['imported'])) {
            // Check nested level first
            if (isset($variation['item_variation_data']['imported'])) {
              $variation['imported'] = $variation['item_variation_data']['imported'];
              $needs_update = true;
            } else {
              // Check if variation exists in WooCommerce by meta query
              $variation_exists = $this->check_variation_exists_by_square_id($variation['id']);
              $variation['imported'] = $variation_exists;
              if (isset($variation['item_variation_data'])) {
                $variation['item_variation_data']['imported'] = $variation_exists;
              }
              $needs_update = true;
            }
          }
          
          // Also ensure woocommerce_product_id is at root if it exists nested
          if (!isset($variation['woocommerce_product_id']) && isset($variation['item_variation_data']['woocommerce_product_id'])) {
            $variation['woocommerce_product_id'] = $variation['item_variation_data']['woocommerce_product_id'];
            $needs_update = true;
          }
        }
        
        // Update database if we made changes
        if ($needs_update) {
          $wpdb->update(
            $table_name,
            ['product_data' => json_encode($product_data)],
            ['product_id' => $product_data['id']],
            ['%s'],
            ['%s']
          );
        }
      }
      
      $inventory[] = $product_data;
    }

    // 4. Prepare REST response
    $response = rest_ensure_response(['inventory' => $inventory, 'finished' => true]);

    // 5. Calculate total pages (in this fixed scenario, there's only one page shown in the response, 
    //    but let's still provide the headers for consistency)
    $total_pages = ceil($total / $per_page);

    $response->header('X-WP-Total', $total);
    $response->header('X-WP-TotalPages', $total_pages);

    return $response;
  }

  /**
   * Saves the inventory data to the database.
   *
   * @param array $inventory Inventory data.
   * @return void
   */
  private function save_inventory_to_db($inventory)
  {
    global $wpdb;
    $table_name = $wpdb->prefix . 'square_inventory';
    $batchSize = 30; // Define the size of each batch
    $batches = array_chunk($inventory, $batchSize);

    foreach ($batches as $batch) {
      $wpdb->query('START TRANSACTION');
      try {
        foreach ($batch as $product) {
          // Convert the product array to a JSON string.
          $jsonProduct = json_encode($product);
          if ($jsonProduct === false) {
            throw new \Exception('Failed to encode product to JSON: ' . print_r($product, true));
          }

          $wpdb->replace(
            $table_name,
            array(
              'product_id'   => $product['id'],
              'product_data' => $jsonProduct,
            ),
            array(
              '%s',
              '%s',
            )
          );
        }
        $wpdb->query('COMMIT');
      } catch (\Exception $e) {
        $wpdb->query('ROLLBACK');
        error_log('Error saving batch to database: ' . $e->getMessage());
      }
    }
  }

  /**
   * Clears the inventory table.
   */
  private static function clear_inventory_table()
  {
    global $wpdb;
    $table_name = $wpdb->prefix . 'square_inventory';

    $wpdb->query("DROP TABLE IF EXISTS $table_name");

    // Check if the table exists
    if ($wpdb->get_var("SHOW TABLES LIKE '$table_name'") != $table_name) {
      // If the table doesn't exist, create it
      // Always use utf8mb4 charset and matching collation
      // JSON columns require utf8mb4, and mismatched charset/collation (e.g. latin1 + utf8mb4_unicode_ci) causes CREATE TABLE to fail
      $charset = 'utf8mb4';
      $collate = 'utf8mb4_unicode_ci';

      $sql = "CREATE TABLE $table_name (
            id INT NOT NULL AUTO_INCREMENT,
            product_id VARCHAR(255) NOT NULL,
            product_data JSON NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY (product_id)
        ) DEFAULT CHARACTER SET $charset COLLATE $collate;";

      require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
      dbDelta($sql);
    }
  }


  /**
   * Build the WHERE criteria used by the "Import All" flow.
   *
   * Returns [$clauses, $where_params, $variable_condition] where
   * $variable_condition matches variable Square items (more than one
   * variation) that are not already linked to a WooCommerce product —
   * the items the free version skips.
   *
   * @param string $searchFilter   Optional search filter.
   * @param string $categoryFilter Optional category name filter.
   * @param string $statusFilter   Optional imported/not_imported filter.
   * @return array{0: string[], 1: array, 2: string}
   */
  private function build_import_all_criteria(string $searchFilter, string $categoryFilter, string $statusFilter): array
  {
    global $wpdb;

    $clauses      = [];
    $where_params = [];

    // Lowercase search filter
    if (!empty($searchFilter)) {
      $search_lower = strtolower($wpdb->esc_like($searchFilter));
      $like = '%' . $search_lower . '%';
      $clauses[] = "(LOWER(product_id) LIKE %s OR LOWER(product_data) LIKE %s)";
      $where_params[] = $like;
      $where_params[] = $like;
    }

    if (!empty($categoryFilter)) {
      $cat_lower = strtolower($categoryFilter);
      $clauses[] = "JSON_SEARCH(LOWER(JSON_EXTRACT(product_data, '$.item_data.categories')), 'one', %s, NULL, '$[*].name') IS NOT NULL";
      $where_params[] = $cat_lower;
    }

    if ($statusFilter === 'imported') {
      $clauses[] = "LOWER(JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.imported'))) = 'true'";
    } elseif ($statusFilter === 'not_imported') {
      $clauses[] = "(JSON_EXTRACT(product_data, '$.imported') IS NULL OR LOWER(JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.imported'))) = 'false')";
    }

    $clauses[] = "(
      JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.invalid_variable_product')) IS NULL
      OR JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.invalid_variable_product')) != 'true'
    )";

    // Free version: exclude variable Square items (more than one variation)
    // unless they are already linked to a WooCommerce product.
    $variable_condition = "(
      JSON_LENGTH(JSON_EXTRACT(product_data, '$.item_data.variations')) > 1
      AND (JSON_EXTRACT(product_data, '$.imported') IS NULL OR LOWER(JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.imported'))) != 'true')
    )";

    return [$clauses, $where_params, $variable_condition];
  }

  /**
   * Count how many products an "Import All" would actually import with the
   * given filters, and how many variable items would be skipped — so the
   * import dialog can show accurate numbers before the user confirms.
   */
  public function get_import_all_count(\WP_REST_Request $request): \WP_REST_Response
  {
    global $wpdb;
    $table_name = $wpdb->prefix . 'square_inventory';

    $searchFilter   = trim((string) $request->get_param('searchFilter'));
    $categoryFilter = trim((string) $request->get_param('categoryFilter'));
    $statusFilter   = trim((string) $request->get_param('statusFilter'));

    list($clauses, $where_params, $variable_condition) =
      $this->build_import_all_criteria($searchFilter, $categoryFilter, $statusFilter);

    $skipped_where    = 'WHERE ' . implode(' AND ', array_merge($clauses, [$variable_condition]));
    $importable_where = 'WHERE ' . implode(' AND ', array_merge($clauses, ["NOT {$variable_condition}"]));

    $skipped_query    = "SELECT COUNT(DISTINCT product_id) FROM {$table_name} {$skipped_where}";
    $importable_query = "SELECT COUNT(DISTINCT product_id) FROM {$table_name} {$importable_where}";

    if (!empty($where_params)) {
      $skipped    = (int) $wpdb->get_var($wpdb->prepare($skipped_query, $where_params));
      $importable = (int) $wpdb->get_var($wpdb->prepare($importable_query, $where_params));
    } else {
      $skipped    = (int) $wpdb->get_var($skipped_query);
      $importable = (int) $wpdb->get_var($importable_query);
    }

    return new \WP_REST_Response([
      'success'          => true,
      'total_importable' => $importable,
      'skipped_variable' => $skipped,
    ], 200);
  }

  public function import_to_woocommerce(\WP_REST_Request $request): \WP_REST_Response
  {
    // 1) Validate Square token
    $squareHelper = new SquareHelper();

    if ($squareHelper->get_active_token() === null) {
      return new \WP_REST_Response(['error' => 'Invalid access token'], 401);
    }

    // 2) Parse request
    $productParams = $request->get_param('product');     // array or null
    $dataToImport  = $request->get_param('datatoimport'); // e.g. {title,sku,price,etc.}

    if (!is_array($dataToImport)) {
      $dataToImport = [];
    }

    // Free version: images, categories and modifiers are never imported.
    $dataToImport['image']      = false;
    $dataToImport['categories'] = false;
    $dataToImport['modifiers']  = false;

    // Get batch size with improved validation
    $batchSize = (int) $request->get_param('batchSize');
    if ($batchSize < 5 || $batchSize > 100) {
      $batchSize = 30; // Default to 30 if invalid or not provided
    }

    // Log the batch size for debugging
    \Pixeldev\SquareWooSync\Logger\DebugLogger::init();
    \Pixeldev\SquareWooSync\Logger\DebugLogger::log('IMPORT', 'Import requested with batch size', [
      'batch_size' => $batchSize,
      'requested_batch_size' => $request->get_param('batchSize')
    ], 'info');

    global $wpdb;
    $table_name = $wpdb->prefix . 'square_inventory';
    $productItems = [];
    $skipped_variable = 0;

    // 4) If no products => "Import All" but possibly *filtered* by search, category, status
    if (empty($productParams)) {
      // We read optional filter params from the request:
      $searchFilter    = trim($request->get_param('searchFilter'));
      $categoryFilter  = trim($request->get_param('categoryFilter'));
      $statusFilter    = trim($request->get_param('statusFilter'));

      list($clauses, $where_params, $variable_condition) =
        $this->build_import_all_criteria($searchFilter, $categoryFilter, $statusFilter);

      // Count the variable items being skipped so the UI can surface them.
      $skipped_where = 'WHERE ' . implode(' AND ', array_merge($clauses, [$variable_condition]));
      $skipped_query = "SELECT COUNT(DISTINCT product_id) FROM {$table_name} {$skipped_where}";
      if (!empty($where_params)) {
        $skipped_variable = (int) $wpdb->get_var($wpdb->prepare($skipped_query, $where_params));
      } else {
        $skipped_variable = (int) $wpdb->get_var($skipped_query);
      }

      $clauses[] = "NOT {$variable_condition}";

      $where_sql = '';
      if (!empty($clauses)) {
        $where_sql = 'WHERE ' . implode(' AND ', $clauses);
      }

      // Now query only the matching product_ids:
      // Use DISTINCT to avoid duplicates in case the table has multiple entries per product
      $query = "SELECT DISTINCT product_id FROM {$table_name} {$where_sql}";
      // Prepare the statement with the $where_params
      if (!empty($where_params)) {
        $prepared_sql = $wpdb->prepare($query, $where_params);
      } else {
        $prepared_sql = $query;
      }
      $rows = $wpdb->get_results($prepared_sql, ARRAY_A);

      if (!$rows) {
        return new \WP_REST_Response([
          'error' => 'No inventory rows found matching your filters.',
          'skipped_variable' => $skipped_variable,
        ], 404);
      }

      foreach ($rows as $row) {
        $productItems[] = [
          'parent_id'           => $row['product_id'],
          'selected_variations' => [],
        ];
      }
    } else {
      // 5) If specific products were sent => build a minimal structure
      $productItems = $this->prepareProductsMinimal($productParams, $table_name, $skipped_variable);
      if (empty($productItems)) {
        return new \WP_REST_Response([
          'error' => 'No matching products found in DB.',
          'skipped_variable' => $skipped_variable,
        ], 404);
      }
    }

    // 6) Mark import as "in progress"
    $settings = get_option('square-woo-sync_settings', []);
    if (! isset($settings['inventory'])) {
      $settings['inventory'] = [];
    }

    $settings['inventory']['isImporting'] = true;
    $settings['inventory']['importProgress'] = [
      'total'      => count($productItems),
      'processed'  => 0,
      'imported'   => 0,
      'failed'     => 0,
      'skipped'    => 0,
      'results'    => [],
      'started_at' => current_time('mysql'),
      'finished'   => false,
      'error'      => '',
      'completed_chunks' => [],
    ];
    update_option('square-woo-sync_settings', $settings);

    // 7) Break into chunks and queue via Action Scheduler
    $chunks = array_chunk($productItems, $batchSize);
    $total_chunks = count($chunks);

    // Log chunking details for verification
    \Pixeldev\SquareWooSync\Logger\DebugLogger::log('IMPORT', 'Products chunked for import', [
      'total_products' => count($productItems),
      'batch_size' => $batchSize,
      'total_chunks' => $total_chunks,
      'chunk_sizes' => array_map('count', $chunks) // Log size of each chunk
    ], 'info');

    // Initialize additional progress tracking for the background queue
    $queue_progress = [
      'total_products' => count($productItems),
      'total_chunks' => $total_chunks,
      'current_chunk' => 0,
      'batch_size' => $batchSize,
      'status' => 'queuing',
      'started_at' => current_time('mysql')
    ];
    update_option('sws_product_import_progress', $queue_progress);

    // Queue product import chunks via Action Scheduler
    try {
      if (!function_exists('as_enqueue_async_action')) {
        return $this->abortImport('Action Scheduler is not available.', $settings);
      }

      $queued_count = 0;

      foreach ($chunks as $index => $chunk) {
        $action_id = as_enqueue_async_action(
          'sws_run_product_import_chunk',
          [
            $chunk,           // productItems chunk
            $dataToImport,    // data types to import
            $index,           // chunk index
            $total_chunks     // total chunks for progress
          ],
          'square_imports'
        );

        if ($action_id) {
          $queued_count++;
        } else {
          \Pixeldev\SquareWooSync\Logger\Logger::log('error', "Failed to queue chunk #{$index}", [
            'chunk_index' => $index,
            'chunk_size' => count($chunk)
          ]);
        }
      }

      // Log the import start
      \Pixeldev\SquareWooSync\Logger\DebugLogger::init();
      \Pixeldev\SquareWooSync\Logger\DebugLogger::log('IMPORT', 'Product import started with Action Scheduler', [
        'total_products' => count($productItems),
        'batch_size' => $batchSize,
        'total_chunks' => $total_chunks,
        'queued_chunks' => $queued_count
      ], 'info');

      if ($queued_count === 0) {
        return $this->abortImport('Failed to queue any import jobs.', $settings);
      }

    } catch (\Exception $e) {
      return $this->abortImport('Failed to queue import jobs: ' . $e->getMessage(), $settings);
    }

    return new \WP_REST_Response([
      'status'  => 'import scheduled',
      'total'   => count($productItems),
      'batch_size' => $batchSize,
      'total_chunks' => $total_chunks,
      'queued_chunks' => $queued_count,
      'skipped_variable' => $skipped_variable,
      'message' => 'Import is now running in the background',
    ], 200);
  }

  /**
   * A helper that returns minimal parent ID + variation IDs
   * rather than full product data. If subRows exist, we only
   * keep the selected variation IDs. We'll fetch full data in the chunk action.
   *
   * Free version: variable Square items (more than one variation) that are
   * not already linked to a WooCommerce product are skipped and counted in
   * $skippedVariable so the UI can surface them.
   */
  private function prepareProductsMinimal(array $productParams, string $table_name, int &$skippedVariable): array
  {
    global $wpdb;
    $importList = [];

    foreach ($productParams as $parent) {
      if (empty($parent['id'])) {
        continue; // skip
      }
      $parentId = sanitize_text_field($parent['id']);

      // Fetch the stored row so we can inspect the variation count
      $row = $wpdb->get_var(
        $wpdb->prepare(
          "SELECT product_data FROM {$table_name} WHERE product_id = %s",
          $parentId
        )
      );
      if (! $row) {
        continue; // no DB match
      }

      $productData = json_decode($row, true);
      $variations  = $productData['item_data']['variations'] ?? [];
      $isLinked    = ! empty($productData['imported']);

      if (is_array($variations) && count($variations) > 1 && ! $isLinked) {
        $skippedVariable++;
        continue;
      }

      // Gather subRows for partial variations if subRows is an array
      $subRows = (! empty($parent['subRows']) && is_array($parent['subRows']))
        ? $parent['subRows']
        : [];

      // If subRows => user selected specific variation IDs
      $variationIds = [];
      if (! empty($subRows)) {
        $variationIds = array_map('sanitize_text_field', array_column($subRows, 'id'));
      }

      $importList[] = [
        'parent_id'           => $parentId,
        'selected_variations' => $variationIds,
      ];
    }

    return $importList;
  }

  /**
   * If scheduling fails or an error occurs, update plugin settings to
   * indicate the import was aborted with an error. Then return a WP_REST_Response.
   */
  private function abortImport(string $errorMessage, array $originalSettings): \WP_REST_Response
  {
    $originalSettings['inventory']['isImporting'] = false;
    $originalSettings['inventory']['importProgress']['finished'] = true;
    $originalSettings['inventory']['importProgress']['finished_at'] = current_time('mysql');
    $originalSettings['inventory']['importProgress']['error'] = $errorMessage;

    update_option('square-woo-sync_settings', $originalSettings);

    return new \WP_REST_Response([
      'error'   => $errorMessage,
      'message' => 'Import aborted due to error.',
    ], 500);
  }


  /**
   * Check import status so the front end can poll.
   */
  public function get_import_status(WP_REST_Request $request): WP_REST_Response
  {
    $settings = get_option('square-woo-sync_settings', []);
    if (!isset($settings['inventory'])) {
      $settings['inventory'] = [];
    }
    $inv = $settings['inventory'];

    $isImporting = !empty($inv['isImporting']) ? true : false;

    // gather progress info
    $progress = $inv['importProgress'] ?? [];

    // Sanity check: If imported/failed/skipped add up but processed is wrong, fix it
    if (!empty($progress)) {
      $imported = $progress['imported'] ?? 0;
      $failed = $progress['failed'] ?? 0;
      $skipped = $progress['skipped'] ?? 0;
      $processed = $progress['processed'] ?? 0;
      $total = $progress['total'] ?? 0;
      $results = $progress['results'] ?? [];
      $completed_chunks = $progress['completed_chunks'] ?? [];

      $actual_processed = $imported + $failed + $skipped;
      $results_count = is_array($results) ? count($results) : 0;

      // Use the highest value as the best estimate
      $best_estimate = max($actual_processed, $results_count, $processed);

      // Auto-correct if there's a mismatch
      if ($best_estimate > 0 && $processed != $best_estimate && $best_estimate <= $total) {
        $progress['processed'] = $best_estimate;

        // If results count is higher than individual counters, recount from results
        if ($results_count > $actual_processed && is_array($results)) {
          $success_count = 0;
          $error_count = 0;
          $other_count = 0;

          foreach ($results as $result) {
            if (isset($result['status'])) {
              if ($result['status'] === 'success') {
                $success_count++;
              } elseif ($result['status'] === 'error' || $result['status'] === 'deleted') {
                $error_count++;
              } else {
                $other_count++;
              }
            }
          }

          $progress['imported'] = $success_count;
          $progress['failed'] = $error_count;
          $progress['skipped'] = $other_count;
        }

        $inv['importProgress'] = $progress;
        $settings['inventory'] = $inv;
        update_option('square-woo-sync_settings', $settings);

        \Pixeldev\SquareWooSync\Logger\DebugLogger::init();
        \Pixeldev\SquareWooSync\Logger\DebugLogger::log('IMPORT', 'Auto-corrected processed count mismatch', [
          'old_processed' => $processed,
          'new_processed' => $best_estimate,
          'imported' => $progress['imported'],
          'failed' => $progress['failed'],
          'skipped' => $progress['skipped'],
          'results_count' => $results_count,
          'actual_processed_sum' => $actual_processed,
          'completed_chunks_count' => count($completed_chunks)
        ], 'warning');
      }
    }

    // Also check Action Scheduler for actual job status
    $queue_depth = 0;
    $connection_type = 'action_scheduler';

    try {
      if (function_exists('as_get_scheduled_actions')) {
        $pending_jobs = as_get_scheduled_actions([
          'hook'     => 'sws_run_product_import_chunk',
          'group'    => 'square_imports',
          'status'   => \ActionScheduler_Store::STATUS_PENDING,
          'per_page' => -1,
        ], 'ids');
        $processing_jobs = as_get_scheduled_actions([
          'hook'     => 'sws_run_product_import_chunk',
          'group'    => 'square_imports',
          'status'   => \ActionScheduler_Store::STATUS_RUNNING,
          'per_page' => -1,
        ], 'ids');
        $queue_depth = count($pending_jobs) + count($processing_jobs);
      }

      // Add queue info to progress
      $progress['queue_info'] = [
        'queue_depth' => $queue_depth,
        'connection' => $connection_type
      ];

      // Fix race condition: Mark as finished when queue is empty AND either:
      // 1. All products have been processed (processed >= total), OR
      // 2. All chunks have completed (handles out-of-order completion)
      if ($isImporting && $queue_depth == 0) {
        $total = isset($progress['total']) ? (int)$progress['total'] : 0;
        $processed = isset($progress['processed']) ? (int)$progress['processed'] : 0;
        $last_chunk_completed = !empty($progress['last_chunk_completed']);

        // Get queue progress to check completed chunks count
        $queue_progress = get_option('sws_product_import_progress', []);
        $all_chunks_complete = !empty($queue_progress['all_chunks_complete']);

        // Mark finished if either condition is met:
        // - All items processed (normal completion)
        // - All chunks completed (handles out-of-order completion)
        if (($processed >= $total && $total > 0) || $last_chunk_completed || $all_chunks_complete) {
          if (!isset($progress['finished']) || !$progress['finished']) {
            $progress['finished'] = true;
            $progress['finished_at'] = current_time('mysql');
            $inv['isImporting'] = false;
            $inv['importProgress'] = $progress;
            $settings['inventory'] = $inv;
            update_option('square-woo-sync_settings', $settings);
            $isImporting = false;

            // Log completion
            \Pixeldev\SquareWooSync\Logger\DebugLogger::init();
            \Pixeldev\SquareWooSync\Logger\DebugLogger::log('IMPORT', 'Import marked as finished', [
              'total' => $total,
              'processed' => $processed,
              'queue_depth' => $queue_depth,
              'last_chunk_completed' => $last_chunk_completed,
              'all_chunks_complete' => $all_chunks_complete,
              'completion_reason' => $all_chunks_complete ? 'all_chunks_complete' : ($last_chunk_completed ? 'last_chunk_flag' : 'all_processed')
            ], 'success');
          }
        } else {
          // Queue is empty but not all items processed and chunks not complete
          // This shouldn't happen often, but log it for debugging
          \Pixeldev\SquareWooSync\Logger\DebugLogger::init();
          \Pixeldev\SquareWooSync\Logger\DebugLogger::log('IMPORT', 'Queue empty but waiting for final results', [
            'total' => $total,
            'processed' => $processed,
            'queue_depth' => $queue_depth,
            'last_chunk_completed' => $last_chunk_completed,
            'all_chunks_complete' => $all_chunks_complete
          ], 'warning');

          // If queue has been empty for more than 10 seconds, force completion
          $last_activity = $progress['last_chunk_completed_at'] ?? '';
          if ($last_activity && (strtotime('now') - strtotime($last_activity)) > 10) {
            $progress['finished'] = true;
            $progress['finished_at'] = current_time('mysql');
            $inv['isImporting'] = false;
            $inv['importProgress'] = $progress;
            $settings['inventory'] = $inv;
            update_option('square-woo-sync_settings', $settings);
            $isImporting = false;

            \Pixeldev\SquareWooSync\Logger\DebugLogger::log('IMPORT', 'Import force-completed after timeout', [
              'total' => $total,
              'processed' => $processed
            ], 'warning');
          }
        }
      }
    } catch (\Exception $e) {
      // Silently continue if there's an error checking queue
    }


    // you could limit 'results' if it's large
    return new WP_REST_Response([
      'isImporting' => $isImporting,
      'progress'    => $progress,
      'queue_depth' => $queue_depth,
      'connection_display' => 'Action Scheduler',
    ], 200);
  }

  /**
   * POST /sws/v1/square-inventory/import/stop
   *
   * Cancels any ongoing import by marking isImporting=false and unscheduling
   * any pending chunk actions. The front-end can call this to forcibly stop.
   */
  public function stop_import(\WP_REST_Request $request): \WP_REST_Response
  {
    $settings = get_option('square-woo-sync_settings', []);
    if (!isset($settings['inventory'])) {
      $settings['inventory'] = [];
    }
    $inv = $settings['inventory'];

    // If not importing, just return a message
    if (empty($inv['isImporting'])) {
      return new \WP_REST_Response([
        'message' => 'No import in progress to stop.',
        'success' => false,
      ], 200);
    }

    // Mark isImporting = false and finished
    $inv['isImporting'] = false;
    if (!isset($inv['importProgress'])) {
      $inv['importProgress'] = [];
    }
    $inv['importProgress']['finished'] = true;
    $inv['importProgress']['finished_at'] = current_time('mysql');
    $inv['importProgress']['error'] = 'Import stopped by user';

    // Save back to DB
    $settings['inventory'] = $inv;
    update_option('square-woo-sync_settings', $settings);

    // Clear pending product import chunks from Action Scheduler
    try {
      if (function_exists('as_unschedule_all_actions')) {
        as_unschedule_all_actions('sws_run_product_import_chunk', [], 'square_imports');
        // Legacy hook used by older versions — unschedule for safety.
        as_unschedule_all_actions('sws_import_chunk');
      }

      // Also update the queue progress
      $queue_progress = get_option('sws_product_import_progress', []);
      $queue_progress['status'] = 'stopped';
      $queue_progress['stopped_at'] = current_time('mysql');
      update_option('sws_product_import_progress', $queue_progress);

      \Pixeldev\SquareWooSync\Logger\DebugLogger::init();
      \Pixeldev\SquareWooSync\Logger\DebugLogger::log('IMPORT', 'Product import stopped by user', [], 'warning');

    } catch (\Exception $e) {
      error_log('Error clearing product import queue: ' . $e->getMessage());
    }

    return new \WP_REST_Response([
      'message' => 'Import stopped successfully.',
      'success' => true,
    ], 200);
  }

  /**
   * Export Square inventory data to CSV format.
   *
   * Supports the same filters as search_inventory for consistent data export.
   *
   * @param WP_REST_Request $request The REST request object.
   * @return WP_REST_Response|WP_Error
   */
  public function export_inventory(WP_REST_Request $request)
  {
    try {
      global $wpdb;
      $table_name = $wpdb->prefix . 'square_inventory';

      // Ensure table exists
      $this->ensure_inventory_table_exists();

      // Get filter parameters (same as search_inventory)
      $search         = trim($request->get_param('search') ?? '');
      $categoryFilter = trim($request->get_param('category') ?? '');
      $statusFilter   = trim($request->get_param('status') ?? '');
      $ecomFilter     = trim($request->get_param('ecom') ?? '');
      $archiveFilter  = trim($request->get_param('archive') ?? '');
      $locationParam  = $request->get_param('location') ?? '';
      $format         = trim($request->get_param('format') ?? 'csv');

      // Retrieve settings for default location if needed
      $pluginSettings = get_option('square-woo-sync_settings', []);
      $defaultLocation = '';
      if (isset($pluginSettings['location'])) {
        $defaultLocation = strtolower($pluginSettings['location']);
      }

      // Build the WHERE clause
      $clauses = array();
      $where_params = array();

      // Search filter
      if ($search !== '') {
        $search_lower = strtolower($wpdb->esc_like($search));
        $like = '%' . $search_lower . '%';
        $clauses[] = "(LOWER(product_id) LIKE %s OR LOWER(product_data) LIKE %s)";
        $where_params[] = $like;
        $where_params[] = $like;
      }

      // Category filter
      if ($categoryFilter !== '') {
        $cat_lower = strtolower($categoryFilter);
        $clauses[] = "JSON_SEARCH(LOWER(JSON_EXTRACT(product_data, '$.item_data.categories')), 'one', %s, NULL, '$[*].name') IS NOT NULL";
        $where_params[] = $cat_lower;
      }

      // Status filter
      if ($statusFilter === 'imported') {
        $clauses[] = "LOWER(JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.imported'))) = 'true'";
      } elseif ($statusFilter === 'not_imported') {
        $clauses[] = "(JSON_EXTRACT(product_data, '$.imported') IS NULL OR LOWER(JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.imported'))) = 'false')";
      }

      // Ecom filter (see search_inventory): keys off Square's ecom_visibility
      // field (VISIBLE), treating null as visible.
      if ($ecomFilter === 'ecom') {
        $clauses[] = "(JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.item_data.ecom_visibility')) = 'VISIBLE' OR JSON_EXTRACT(product_data, '$.item_data.ecom_visibility') IS NULL)";
      }

      // Archive filter
      if ($archiveFilter === 'hide') {
        $clauses[] = "(JSON_EXTRACT(product_data, '$.is_archived') IS NULL OR LOWER(JSON_UNQUOTE(JSON_EXTRACT(product_data, '$.is_archived'))) != 'true')";
      }

      // Location filter
      if (!empty($locationParam) && !empty($defaultLocation)) {
        $clauses[] = "JSON_CONTAINS(LOWER(JSON_EXTRACT(product_data, '$.present_at_location_ids')), %s) = 1";
        $where_params[] = json_encode($defaultLocation);
      }

      // Combine WHERE clause
      $where_sql = '';
      if (!empty($clauses)) {
        $where_sql = 'WHERE ' . implode(' AND ', $clauses);
      }

      // Execute query (no pagination for export - get all matching records)
      $data_sql = "SELECT * FROM {$table_name} {$where_sql} ORDER BY id ASC";

      if (!empty($where_params)) {
        $results = $wpdb->get_results($wpdb->prepare($data_sql, $where_params), ARRAY_A);
      } else {
        $results = $wpdb->get_results($data_sql, ARRAY_A);
      }

      // Process results into flat export format
      $export_data = array();

      foreach ($results as $row) {
        $decoded = json_decode($row['product_data'], true);
        if (!$decoded) {
          continue;
        }

        $item_data = $decoded['item_data'] ?? [];
        $variations = $item_data['variations'] ?? [];

        // Determine product type
        $product_type = count($variations) > 1 ? 'variable' : 'simple';

        // Get categories as comma-separated string
        $categories = [];
        if (isset($item_data['categories']) && is_array($item_data['categories'])) {
          foreach ($item_data['categories'] as $cat) {
            if (isset($cat['name'])) {
              $categories[] = $cat['name'];
            }
          }
        }
        $categories_str = implode(', ', $categories);

        // For simple products or variable parent
        if ($product_type === 'simple' && !empty($variations)) {
          // Single variation product
          $variation = $variations[0];
          $var_data = $variation['item_variation_data'] ?? [];

          $export_data[] = $this->build_export_row(
            $decoded['id'],
            $item_data['name'] ?? '',
            $var_data['sku'] ?? '',
            $item_data['description'] ?? '',
            $this->format_price($var_data['price_money']['amount'] ?? 0),
            $variation['inventory_count'] ?? 0,
            $categories_str,
            $product_type,
            '',
            $decoded['imported'] ?? false,
            $decoded['woocommerce_product_id'] ?? '',
            $item_data['visibility'] ?? 'PUBLIC',
            $decoded['is_archived'] ?? false
          );
        } else {
          // Variable product - create parent row
          $export_data[] = $this->build_export_row(
            $decoded['id'],
            $item_data['name'] ?? '',
            '',
            $item_data['description'] ?? '',
            '',
            '',
            $categories_str,
            $product_type,
            '',
            $decoded['imported'] ?? false,
            $decoded['woocommerce_product_id'] ?? '',
            $item_data['visibility'] ?? 'PUBLIC',
            $decoded['is_archived'] ?? false
          );

          // Add variation rows
          foreach ($variations as $variation) {
            $var_data = $variation['item_variation_data'] ?? [];
            $var_name = $var_data['name'] ?? '';

            $export_data[] = $this->build_export_row(
              $variation['id'],
              ($item_data['name'] ?? '') . ' - ' . $var_name,
              $var_data['sku'] ?? '',
              '',
              $this->format_price($var_data['price_money']['amount'] ?? 0),
              $variation['inventory_count'] ?? 0,
              $categories_str,
              'variation',
              $decoded['id'],
              $variation['imported'] ?? false,
              $variation['woocommerce_product_id'] ?? '',
              $item_data['visibility'] ?? 'PUBLIC',
              $decoded['is_archived'] ?? false
            );
          }
        }
      }

      // Return based on format
      if ($format === 'json') {
        return new WP_REST_Response([
          'success' => true,
          'total'   => count($export_data),
          'data'    => $export_data,
        ], 200);
      }

      // Raw format - returns product_data as stored in database (for import/backup)
      if ($format === 'raw') {
        $raw_data = [];
        foreach ($results as $row) {
          $decoded = json_decode($row['product_data'], true);
          if ($decoded) {
            $raw_data[] = $decoded;
          }
        }

        return new WP_REST_Response([
          'success'  => true,
          'total'    => count($raw_data),
          'products' => $raw_data,
          'filename' => 'square-inventory-backup-' . date('Y-m-d-His') . '.json',
        ], 200);
      }

      // Default: CSV format
      $csv_content = $this->generate_csv($export_data);

      return new WP_REST_Response([
        'success'  => true,
        'total'    => count($export_data),
        'csv'      => $csv_content,
        'filename' => 'square-inventory-export-' . date('Y-m-d-His') . '.csv',
      ], 200);

    } catch (\Exception $e) {
      return new WP_Error(
        'export_inventory_error',
        'An error occurred while exporting inventory: ' . $e->getMessage(),
        array('status' => 500)
      );
    }
  }

  /**
   * Build a single export row array.
   *
   * @param string $id Square product/variation ID
   * @param string $name Product name
   * @param string $sku SKU
   * @param string $description Description
   * @param string $price Formatted price
   * @param mixed $stock Stock quantity
   * @param string $categories Categories string
   * @param string $type Product type
   * @param string $parent_id Parent ID for variations
   * @param bool $imported Import status
   * @param string $woo_id WooCommerce product ID
   * @param string $visibility Visibility status
   * @param bool $archived Archive status
   * @return array
   */
  private function build_export_row($id, $name, $sku, $description, $price, $stock, $categories, $type, $parent_id, $imported, $woo_id, $visibility, $archived)
  {
    return [
      'square_id'              => $id,
      'name'                   => $name,
      'sku'                    => $sku,
      'description'            => wp_strip_all_tags($description),
      'price'                  => $price,
      'stock'                  => $stock,
      'categories'             => $categories,
      'type'                   => $type,
      'parent_square_id'       => $parent_id,
      'imported'               => $imported ? 'Yes' : 'No',
      'woocommerce_product_id' => $woo_id,
      'visibility'             => $visibility,
      'archived'               => $archived ? 'Yes' : 'No',
    ];
  }

  /**
   * Format price from cents to decimal string.
   *
   * @param int $amount Amount in cents
   * @return string Formatted price
   */
  private function format_price($amount)
  {
    if (empty($amount) || !is_numeric($amount)) {
      return '';
    }
    return number_format($amount / 100, 2, '.', '');
  }

  /**
   * Generate CSV content from export data.
   *
   * @param array $data Export data rows
   * @return string CSV content
   */
  private function generate_csv($data)
  {
    if (empty($data)) {
      return '';
    }

    $output = fopen('php://temp', 'r+');

    // Write headers
    $headers = array_keys($data[0]);
    fputcsv($output, $headers);

    // Write data rows
    foreach ($data as $row) {
      fputcsv($output, $row);
    }

    rewind($output);
    $csv = stream_get_contents($output);
    fclose($output);

    return $csv;
  }

  /**
   * Import inventory data from CSV - drops table and replaces with CSV data.
   *
   * @param WP_REST_Request $request The REST request object.
   * @return WP_REST_Response|WP_Error
   */
  public function import_inventory_csv(WP_REST_Request $request)
  {
    global $wpdb;

    try {
      $products = $request->get_param('products');

      if (empty($products) || !is_array($products)) {
        return new WP_Error(
          'invalid_data',
          'No products provided for import',
          ['status' => 400]
        );
      }

      // Clear and recreate the table
      self::clear_inventory_table();

      $table_name = $wpdb->prefix . 'square_inventory';
      $inserted = 0;

      // Insert each product
      foreach ($products as $product) {
        if (empty($product['id'])) {
          continue;
        }

        $result = $wpdb->replace(
          $table_name,
          [
            'product_id' => $product['id'],
            'product_data' => json_encode($product),
          ],
          ['%s', '%s']
        );

        if ($result !== false) {
          $inserted++;
        }
      }

      Logger::log('info', 'CSV inventory import completed', [
        'total' => count($products),
        'inserted' => $inserted
      ]);

      return new WP_REST_Response([
        'success' => true,
        'total' => count($products),
        'inserted' => $inserted
      ], 200);

    } catch (\Exception $e) {
      Logger::log('error', 'CSV inventory import failed', [
        'error' => $e->getMessage()
      ]);

      return new WP_Error(
        'import_error',
        'An error occurred while importing inventory: ' . $e->getMessage(),
        ['status' => 500]
      );
    }
  }
}
