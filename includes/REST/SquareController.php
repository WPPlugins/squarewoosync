<?php

namespace Pixeldev\SquareWooSync\REST;

use Pixeldev\SquareWooSync\Abstracts\RESTController;
use Pixeldev\SquareWooSync\Logger\Logger;
use Pixeldev\SquareWooSync\Square\SquareInventory;
use Pixeldev\SquareWooSync\Square\SquareHelper;
use Pixeldev\SquareWooSync\Square\SquareImport;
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
            ['', WP_REST_Server::READABLE, 'get_square_inventory'],
            ['/import', WP_REST_Server::EDITABLE, 'import_to_woocommerce'],
            ['/update', WP_REST_Server::EDITABLE, 'receive_square_update'],
            ['/saved-inventory', WP_REST_Server::READABLE, 'get_saved_inventory'],
        ];

        foreach ($routes as $route) {
            $args = [
                'methods' => $route[1],
                'callback' => [$this, $route[2]],
            ];

            // Default permission_callback to __return_true for public routes
            $args['permission_callback'] = '__return_true';

            // If the current route requires custom permission check, override the default
            if ($route[2] !== 'receive_square_update') {
                $args['permission_callback'] = [$this, 'check_permission'];
            }

            register_rest_route($this->namespace, '/' . $this->base . $route[0], $args);
        }
    }


    public function receive_square_update(WP_REST_Request $request)
    {
        $this->acknowledge_receipt();
        $body = json_decode($request->get_body(), true);
        $settings = get_option('square-woo-sync_settings', []);
        $canImport = isset($settings['squareAuto']['isActive']) ? $settings['squareAuto']['isActive'] : false;
        if (!$canImport)
            return;

        $logger = new Logger();

        $canStockUpdate = isset($settings['squareAuto']['stock']) ? $settings['squareAuto']['stock'] : false;
        // Check the event type
        $eventType = $body['type'] ?? '';
        switch ($eventType) {
            case 'inventory.count.updated':
                if ($canStockUpdate) {
                    $this->handle_inventory_count_updated($body);
                }
                break;
            case 'catalog.version.updated':
                $this->handle_catalog_version_updated($body, $settings['squareAuto']);
                break;
            default:
                // Handle unknown event type
                error_log('Received unknown event type: ' . $eventType);
                break;
        }
    }

    private function acknowledge_receipt()
    {
        status_header(200);
        echo 'Event Received';
    }

    private function handle_catalog_version_updated($data, $canImportData)
    {
        static $logger = null;
        static $square = null;
        static $squareImport = null;
        static $squareInventory = null;

        if (!$logger) {
            $logger = new Logger();
        }

        try {
            $updated_at = new \DateTime($data['data']['object']['catalog_version']['updated_at']);
            $updated_at->modify('-1 millisecond');
            $beginTime = $updated_at->format(\DateTime::ATOM);

            $requestBody = [
                'object_types' => ['ITEM'],
                'include_deleted_objects' => false,
                'include_related_objects' => false,
                'begin_time' => $beginTime
            ];

            if (!$square) {
                $square = new SquareHelper();
            }
            $response = $square->square_api_request('/catalog/search', 'POST', $requestBody);

            if (isset($response) && $response['success']) {
                if (!empty($response['data']['objects'])) {
                    if (!$squareImport) {
                        $squareImport = new SquareImport();
                    }
                    if (!$squareInventory) {
                        $squareInventory = new SquareInventory();
                    }
                    $categories = $squareInventory->get_all_square_categories();

                    $dataToImport = [
                        'sku' => $canImportData['sku'],
                        'title' => $canImportData['title'],
                        'description' => $canImportData['description'],
                        'stock' => false, // stock is handle by handle_inventory_count_updated
                        'price' => $canImportData['price'],
                        'categories' => $canImportData['category'],
                        'image' => $canImportData['images']
                    ];

                    foreach ($response['data']['objects'] as &$product) {
                        $this->processProductVariations($product, $square);

                        if (!empty($product['item_data']['image_ids'])) {
                            $product['item_data']['image_urls'] = [];
                            foreach ($product['item_data']['image_ids'] as $id) {
                                $product['item_data']['image_urls'][] = $squareInventory->fetch_image_url($id);
                            }
                        }

                        if (isset($product['item_data']['category_id']) && isset($categories[$product['item_data']['category_id']])) {
                            $product['item_data']['category_name'] = $categories[$product['item_data']['category_id']];
                        }
                    }
                    unset($product); // Cleanup reference

                    $importResults = $squareImport->import_products($response['data']['objects'], $dataToImport, true);

                    if (!empty($importResults) && $importResults[0]['status'] === 'success') {
                        $logger->log('success', 'Successfully synced product from Square update', ["product_id" => $importResults[0]['product_id']]);
                    }
                }
            } else {
                $logger->log('error', 'Square API request failed', ["error_message" => $response['error'] ?? 'Unknown error']);
            }
        } catch (\Exception $e) {
            $logger->log('error', 'Error in updating product via webhook', ["error_message" => $e->getMessage()]);
        }
    }

    private function processProductVariations(&$product, $square)
    {
        foreach ($product['item_data']['variations'] as &$variation) {
            if (isset($variation['item_variation_data']['item_option_values'])) {
                $newOptionValues = [];
                foreach ($variation['item_variation_data']['item_option_values'] as $option) {
                    $optionName = $this->fetchOptionName($square, $option['item_option_id']);
                    $optionValue = $this->fetchOptionValue($square, $option['item_option_value_id']);

                    $newOptionValues[] = [
                        "option_name" => $optionName,
                        "option_value" => $optionValue
                    ];
                }
                $variation['item_variation_data']['item_option_values'] = $newOptionValues;
            }
        }
        unset($variation);
    }

    private function fetchOptionName($square, $optionId)
    {
        $optionNameRequest = $square->square_api_request('/catalog/object/' . $optionId . '?include_related_objects=false');
        return $optionNameRequest['success'] === true ? $optionNameRequest['data']['object']['item_option_data']['name'] : null;
    }

    private function fetchOptionValue($square, $optionValueId)
    {
        $optionValueRequest = $square->square_api_request('/catalog/object/' . $optionValueId . '?include_related_objects=false');
        return $optionValueRequest['success'] === true ? $optionValueRequest['data']['object']['item_option_value_data']['name'] : null;
    }


    private function handle_inventory_count_updated($data)
    {
        static $logger = null;
        static $square = null;

        if (!$logger) {
            $logger = new Logger();
        }

        try {
            $catalogObjectId = $data['data']['object']['inventory_counts'][0]['catalog_object_id'] ?? null;
            if (!$catalogObjectId) {
                return; // No catalog object ID found, early exit
            }

            if (!$square) {
                $square = new SquareHelper();
            }
            $squareItemDetails = $square->get_square_item_details($catalogObjectId);

            if ($squareItemDetails) {
                $wooProducts = $this->get_woocommerce_products_square(
                    $squareItemDetails['object']['item_variation_data']['item_id'],
                    $squareItemDetails['object']['id']
                );

                foreach ($wooProducts as $wcProduct) {
                    $wcSquareProductId = $wcProduct['square_product_id'] ?? null;
                    $wcProductId = $wcProduct['ID'] ?? null;

                    if ($wcProductId && $wcSquareProductId) {
                        $product = wc_get_product($wcProductId);
                        $id = $product->is_type('simple') ? $squareItemDetails['object']['item_variation_data']['item_id'] : $squareItemDetails['object']['id'];

                        if ($wcSquareProductId === $id) {
                            if (is_a($product, 'WC_Product')) {
                                $newQuantity = $data['data']['object']['inventory_counts'][0]['quantity'];
                                $product->set_stock_quantity($newQuantity);
                                $product->save();
                                $uniqueProcessId = wp_generate_uuid4();
                                $logger->log('success', 'Stock for ' . $product->get_name() . ' been successfully updated to: ' . $newQuantity, ["product_id" => $product->get_id(), 'parent_id' => $uniqueProcessId]);
                            }
                            break; // Match found, exit loop
                        }
                    }
                }
            } else {
                $logger->log('error', 'Failed in updating product inventory via webhook', ["error_message" => "Square catalog object ID: " . $catalogObjectId]);
            }
        } catch (\Exception $e) {
            $logger->log('error', 'Error in updating product inventory via webhook', ["error_message" => $e->getMessage()]);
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
     * @return array Array of products with matching Square product IDs.
     */
    public function get_woocommerce_products_square($squareProductId1, $squareProductId2)
    {
        global $wpdb;

        // Execute the query directly and return results
        $results = $wpdb->get_results($wpdb->prepare("
        SELECT p.ID, p.post_title AS name, meta1.meta_value AS sku, meta2.meta_value AS square_product_id
        FROM {$wpdb->prefix}posts AS p
        LEFT JOIN {$wpdb->prefix}postmeta AS meta1 ON (p.ID = meta1.post_id AND meta1.meta_key = '_sku')
        LEFT JOIN {$wpdb->prefix}postmeta AS meta2 ON (p.ID = meta2.post_id AND meta2.meta_key = 'square_product_id')
        WHERE p.post_type IN ('product', 'product_variation')
        AND p.post_status = 'publish'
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
        SELECT p.ID, p.post_title AS name, meta1.meta_value AS sku, meta2.meta_value AS square_product_id
        FROM {$wpdb->prefix}posts AS p
        LEFT JOIN {$wpdb->prefix}postmeta AS meta1 ON (p.ID = meta1.post_id AND meta1.meta_key = '_sku')
        LEFT JOIN {$wpdb->prefix}postmeta AS meta2 ON (p.ID = meta2.post_id AND meta2.meta_key = 'square_product_id')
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
    private function compare_skus($squareInventory, $woocommerceProducts, $square)
    {

        $categories = $square->get_all_square_categories();
        $result = [];
        // Create a mapping of WooCommerce square_product_id to WooCommerce product IDs
        $squareProductIdMapping = [];
        foreach ($woocommerceProducts as $wcProduct) {
            $wcSquareProductId = $wcProduct['square_product_id'] ?? null;
            $wcProductId = $wcProduct['ID'] ?? null;

            if ($wcSquareProductId && $wcProductId) {
                $squareProductIdMapping[$wcSquareProductId] = $wcProductId;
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

            $result[] = $itemData;
        }

        return $result;
    }


    /**
     * Schedules the Square inventory update cron job.
     *
     * @return WP_REST_Response
     */
    public function get_square_inventory()
    {

        $token = $this->get_token_and_validate();
        $woocommerceInstalled = $this->check_woocommerce();
        if (!$woocommerceInstalled) {
            return rest_ensure_response(new WP_Error(424, 'Woocommerce not installed or activated'));
        }
        if (is_wp_error($token)) {
            return rest_ensure_response(new WP_Error(401, 'Invalid access token'));
        }


        // Check if the cron job is already running
        if (get_transient('update_square_inventory_cron')) {
            return new WP_Error('update_square_inventory_cron', 'The cron job is currently running', array('status' => 503));
        }

        // Clear the inventory table
        $this->clear_inventory_table();


        // Schedule the cron job
        if (!wp_next_scheduled('update_square_inventory_cron')) {
            wp_schedule_single_event(time(), 'update_square_inventory_cron');
        }

        // Return an immediate response
        return rest_ensure_response(['message' => 'Inventory update scheduled']);
    }

    /**
     * Updates the Square inventory and saves it to the database.
     *
     * @return void
     */
    public static function update_square_inventory_function()
    {
        try {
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
            } else {
                throw new \Exception('Access token not set');
            }
        } catch (\Exception $e) {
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
     * Clears the inventory table.
     */
    private function clear_inventory_table()
    {
        global $wpdb;
        $table_name = $wpdb->prefix . 'square_inventory';

        // Check if the table exists
        if ($wpdb->get_var("SHOW TABLES LIKE '$table_name'") != $table_name) {
            // If the table doesn't exist, create it
            $charset_collate = $wpdb->get_charset_collate();
            $sql = "CREATE TABLE $table_name (
            id INT NOT NULL AUTO_INCREMENT,
            product_id VARCHAR(255) NOT NULL,
            product_data LONGTEXT NOT NULL,
            PRIMARY KEY (id)
        ) $charset_collate;";

            require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
            dbDelta($sql);
        }

        // Truncate the table
        $wpdb->query("TRUNCATE TABLE $table_name");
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
