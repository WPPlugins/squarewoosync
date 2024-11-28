<?php

namespace Pixeldev\SquareWooSync\REST;

use Pixeldev\SquareWooSync\Abstracts\RESTController;
use Pixeldev\SquareWooSync\Customer\Customers;
use Pixeldev\SquareWooSync\Logger\Logger;
use Pixeldev\SquareWooSync\Square\SquareInventory;
use Pixeldev\SquareWooSync\Square\SquareHelper;
use Pixeldev\SquareWooSync\Square\SquareImport;
use ActionScheduler;
use Pixeldev\SquareWooSync\Woo\CreateOrder;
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
      ['/saved-inventory', WP_REST_Server::READABLE, 'get_saved_inventory', 'check_permission'],
    ];

    foreach ($routes as $route) {
      $args = [
        'methods' => $route[1],
        'callback' => [$this, $route[2]],
        'permission_callback' => [$this, $route[3]],
      ];

      register_rest_route($this->namespace, '/' . $this->base . $route[0], $args);
    }
  }

  private function get_token_and_validate()
  {
    $square = new SquareHelper();
    $token = $square->get_access_token();

    if (!$token) {
      return new WP_Error(401, 'Access token not set');
    }

    if (!$square->is_token_valid()) {
      return new WP_Error(401, 'Invalid access token');
    }

    return $token;
  }

  /**
   * Retrieve WooCommerce product data with minimal memory usage, only for products with a specified square_product_id.
   *
   * @param string $squareProductId1 First Square product ID to filter by.
   * @param string $squareProductId2 Second Square product ID to filter by.
   * @return array Array of products with matching Square product IDs, including square_variation_id.
   */
  public function get_woocommerce_products_square($squareProductId1, $squareProductId2)
  {
    global $wpdb;

    $squareProductId1 = sanitize_text_field($squareProductId1);
    $squareProductId2 = sanitize_text_field($squareProductId2);

    // Execute the query directly and return results
    $results = $wpdb->get_results($wpdb->prepare("
        SELECT 
            p.ID, 
            p.post_title AS name, 
            meta1.meta_value AS sku, 
            meta2.meta_value AS square_product_id, 
            meta3.meta_value AS square_variation_id
        FROM {$wpdb->prefix}posts AS p
        LEFT JOIN {$wpdb->prefix}postmeta AS meta1 ON (p.ID = meta1.post_id AND meta1.meta_key = '_sku')
        LEFT JOIN {$wpdb->prefix}postmeta AS meta2 ON (p.ID = meta2.post_id AND meta2.meta_key = 'square_product_id')
        LEFT JOIN {$wpdb->prefix}postmeta AS meta3 ON (p.ID = meta3.post_id AND meta3.meta_key = 'square_variation_id')
        WHERE p.post_type IN ('product', 'product_variation')
        AND meta2.meta_value IN (%s, %s)
        ORDER BY p.ID", $squareProductId1, $squareProductId2), ARRAY_A);

    return $results;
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
    AND p.post_status = 'publish'
    ORDER BY p.ID", ARRAY_A);

    return $results;
  }

  /**
   * Compares Square SKU with WooCommerce SKU for matching purposes and updates the import status.
   *
   * @param array $squareInventory
   * @param array $woocommerceProducts
   * @param object $square
   * @return array
   */
  public function compare_skus($squareInventory, $woocommerceProducts, $square)
  {
    $categories = $square->get_all_square_categories();
    $result = [];

    // Create a mapping of WooCommerce square_product_id to WooCommerce product IDs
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

      if (isset($itemData['item_data']['categories'])) {
        // Create an associative array for easy lookup
        $lookup = [];
        foreach ($categories as $item) {
          $lookup[$item['id']] = $item;
        }

        // Merge the arrays
        foreach ($itemData['item_data']['categories'] as &$item) {
          if (isset($lookup[$item['id']])) {
            $item['name'] = $lookup[$item['id']]['name'];
            $item['parent_id'] = $lookup[$item['id']]['parent_id'];
          }
        }
        unset($item); // break the reference with the last element

        $itemData['item_data']['categories'] = $itemData['item_data']['categories'];
      }

      $squareProductId = $itemData['id'] ?? null;

      // Check if the Square product ID is in the matched square_product_id and add WooCommerce product ID
      $itemData['imported'] = false;
      if ($squareProductId && isset($squareProductIdMapping[$squareProductId])) {
        $itemData['imported'] = true;
        $itemData['woocommerce_product_id'] = $squareProductIdMapping[$squareProductId];
      }

      if (isset($itemData['item_data']['variations'])) {
        foreach ($itemData['item_data']['variations'] as &$variation) {
          $variationId = $variation['id'] ?? null;

          // Check if the Square variation ID is in the matched square_product_id and add WooCommerce product ID
          $variation['imported'] = false;
          if ($variationId && isset($squareProductIdMapping[$variationId])) {
            $variation['imported'] = true;
            $variation['woocommerce_product_id'] = $squareProductIdMapping[$variationId];
          }
        }
        unset($variation); // Break the reference with the last element
      }

      // Additional check for simple products with square_variation_id in WooCommerce products
      foreach ($woocommerceProducts as $wcProduct) {
        if (isset($wcProduct['square_variation_id'])) {
          $squareVariationId = $wcProduct['square_variation_id'];
          if ($squareVariationId && in_array($squareVariationId, array_column($itemData['item_data']['variations'], 'id'))) {
            $itemData['imported'] = true;
            $itemData['woocommerce_product_id'] = $wcProduct['ID'];
          }
        }
      }

      $result[] = $itemData;
    }

    return $result;
  }


  public function get_square_inventory(WP_REST_Request $request)
  {
    global $wpdb;
    try {
      $token = $this->get_token_and_validate();
      $woocommerceInstalled = $this->check_woocommerce();
      if (!$woocommerceInstalled) {
        return rest_ensure_response(new WP_Error(424, 'Woocommerce not installed or activated'));
      }
      if (is_wp_error($token)) {
        return rest_ensure_response(new WP_Error(401, 'Invalid access token'));
      }

      $force = $request->get_param('force') === 'true';
      $table_name = $wpdb->prefix . 'square_inventory';
      $cron_option = 'update_square_inventory_cron';

      if ($force) {
        // Clear the table and set the cron status to running
        $result = $wpdb->query("TRUNCATE TABLE $table_name");
        if ($result === false) {
          throw new \Exception('Failed to truncate table.');
        }

        wp_schedule_single_event(time(), $cron_option);

        // Ensure settings exist
        $settings = get_option('square-woo-sync_settings', []);
        if (!isset($settings['inventory'])) {
          $settings['inventory'] = [];
        }
        $settings['inventory']['isFetching'] = 1;

        update_option('square-woo-sync_settings', $settings);

        return new WP_REST_Response(['message' => 'Fetching data, please wait...', 'loading' => true, 'data' => []], 200);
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

        // Fetch saved data from the database
        $saved_data = $wpdb->get_results("SELECT * FROM $table_name", ARRAY_A);

        $inventory = array();
        foreach ($saved_data as $row) {
          $inventory[] = maybe_unserialize($row['product_data']);
        }

        if ($inventory === null) {
          throw new \Exception('Failed to fetch saved data.');
        }

        return new WP_REST_Response(['message' => 'Data has been fetched', 'loading' => false, 'data' => $inventory], 200);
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
      // Fetch the current settings
      $settings = get_option('square-woo-sync_settings', []);

      // Ensure the inventory key exists
      if (!isset($settings['inventory'])) {
        $settings['inventory'] = [];
      }

      // Set fetching status to true
      $settings['inventory']['isFetching'] = 1;
      update_option('square-woo-sync_settings', $settings);

      $squareInv = new SquareInventory();
      $instance = new self();
      $token = $instance->get_token_and_validate();
      if ($token) {
        // Set transient to indicate the cron job is running
        set_transient('update_square_inventory_cron', true, 3600);

        $inventory = $squareInv->retrieve_inventory();
        unset($woocommerceProducts);
        $woocommerceProducts = $instance->get_woocommerce_products();
        $matches = $instance->compare_skus($inventory, $woocommerceProducts, $squareInv);
        $instance->save_inventory_to_db($matches); // Save the inventory to the database

        // Delete the transient when the job is finished
        delete_transient('update_square_inventory_cron');

        // Set fetching status to false
        $settings['inventory']['isFetching'] = 0;
        update_option('square-woo-sync_settings', $settings);
      } else {
        // Set fetching status to false if token validation fails
        $settings['inventory']['isFetching'] = 0;
        update_option('square-woo-sync_settings', $settings);
        throw new \Exception('Access token not set');
      }
    } catch (\Exception $e) {
      // Set fetching status to false if an error occurs
      $settings['inventory']['isFetching'] = 0;
      update_option('square-woo-sync_settings', $settings);
      error_log('Error in update_square_inventory_function: ' . $e->getMessage());
    }
  }


  /**
   * Fetches saved inventory data from the database.
   *
   * @return WP_REST_Response
   */
  public function get_saved_inventory()
  {
    // Check if the cron job is already running
    if (get_transient('update_square_inventory_cron')) {
      return new WP_Error('update_square_inventory_cron', 'The cron job is currently running', array('status' => 503));
    }

    global $wpdb;
    $table_name = $wpdb->prefix . 'square_inventory';
    $results = $wpdb->get_results("SELECT * FROM $table_name", ARRAY_A);



    $inventory = array();
    foreach ($results as $row) {
      $inventory[] = maybe_unserialize($row['product_data']);
    }


    return rest_ensure_response($inventory);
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
          $wpdb->replace(
            $table_name,
            array(
              'product_id' => $product['id'],
              'product_data' => maybe_serialize($product)
            ),
            array(
              '%s',
              '%s'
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
   * Handles GET requests for inventory.
   *
   * @return WP_REST_Response
   */
  public function import_to_woocommerce(WP_REST_Request $request): WP_REST_Response
  {
    $token = $this->get_token_and_validate();
    if (is_wp_error($token)) {
      return rest_ensure_response(new WP_Error(401, 'Invalid access token'));
    }

    $product = $request->get_param('product');
    $dataToImport = $request->get_param('datatoimport');

    $squareImport = new SquareImport();

    if ($token) {
      $wooProduct = $squareImport->import_products($product, $dataToImport);
      return rest_ensure_response($wooProduct);
    } else {
      return rest_ensure_response(new WP_Error(401, 'Access token not set'));
    }
  }
}
