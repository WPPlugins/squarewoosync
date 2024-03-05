<?php

namespace Pixeldev\SquareWooSync\REST;

use Pixeldev\SquareWooSync\Abstracts\RESTController;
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
     * Handles GET requests for inventory.
     *
     * @return WP_REST_Response
     */
    public function get_square_inventory()
    {
        $token = $this->get_token_and_validate();
        $woocommerceInstalled = $this->check_woocommerce();
        if (!$woocommerceInstalled) return rest_ensure_response(new WP_Error(424, 'Woocommerce not installed or activated'));
        if (is_wp_error($token)) {
            return rest_ensure_response(new WP_Error(401, 'Invalid access token'));
        }

        try {
            $squareInv = new SquareInventory();
            if ($token) {
                $inventory = $squareInv->retrieve_inventory();
                unset($woocommerceProducts);
                $woocommerceProducts = $this->get_woocommerce_products();
                $matches = $this->compare_skus($inventory, $woocommerceProducts, $squareInv);
                return rest_ensure_response($matches);
            } else {
                return rest_ensure_response(new WP_Error(401, 'Access token not set'));
            }
        } catch (\Exception $e) {
            // Error handling logic
            return rest_ensure_response(new WP_Error(500, 'square_inventory_error', $e->getMessage()));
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

        $product =  $request->get_param('product');
        $dataToImport =  $request->get_param('datatoimport');


        $squareImport = new SquareImport();

        if ($token) {
            $wooProduct = $squareImport->import_products($product, $dataToImport);
            return rest_ensure_response($wooProduct);
        } else {
            return rest_ensure_response(new WP_Error(401, 'Access token not set'));
        }
        return rest_ensure_response(new WP_Error(401, 'Cant find access token'));
    }
}
