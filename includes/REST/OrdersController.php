<?php

namespace Pixeldev\SquareWooSync\REST;

use Pixeldev\SquareWooSync\Abstracts\RESTController;
use Pixeldev\SquareWooSync\Logger\Logger;
use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * API SettingsController class for plugin settings.
 *
 * @since 0.5.0
 */
class OrdersController extends RESTController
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
    protected $base = 'orders';

    /**
     * Register routes for settings.
     *
     * @return void
     */
    public function register_routes()
    {
        register_rest_route(
            $this->namespace,
            '/' . $this->base,
            [
                [
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => [$this, 'get_orders'],
                    'permission_callback' => [$this, 'check_permission'],
                ]
            ]
        );
    }



    /**
     * Retrieves orders from WooCommerce with pagination.
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response Response object on success, or a response object encapsulating WP_Error on failure.
     */
    public function get_orders(WP_REST_Request $request): WP_REST_Response
    {
        $woocommerceInstalled = $this->check_woocommerce();
        if (!$woocommerceInstalled) {
            // Consistently create a WP_REST_Response object for the error
            return new WP_REST_Response([
                'error' => 'Woocommerce not installed or activated'
            ], 424);
        }
    

        $page = $request->get_param('page') ? intval($request->get_param('page')) : 1;
        $per_page = $request->get_param('per_page') ? intval($request->get_param('per_page')) : 10;

        $args = [
            'limit' => $per_page ? $per_page : -1,
            'pagination' => true,
            'page' => $page ? $page : 0,
        ];

        $orders = wc_get_orders($args);

        if (is_wp_error($orders)) {
            $error_message = $orders->get_error_message();
            $error_data = $orders->get_error_data();
            $status = isset($error_data['status']) ? $error_data['status'] : 500;
            // Return a consistent error object
            return new WP_REST_Response([
                'error' => $error_message
            ], $status);
        }
    
        if (empty($orders)) {
            return new WP_REST_Response([], 200);
        }

        $orders_data = array_map(function ($order) {
            // Directly retrieving customer information from the order
            $customer_data = [
                'id' => $order->get_customer_id(),
                'email' => $order->get_billing_email(),
                'phone' => $order->get_billing_phone(),
                'first_name' => $order->get_billing_first_name(),
                'last_name' => $order->get_billing_last_name(),
                // Include additional customer details as necessary
            ];

            // Line items
            $line_items_data = array_map(function ($item) {
            // Get the product object
                $product = $item->get_product();
                $product_id = $product->get_id(); // Get the product ID
                $image_id =  get_post_thumbnail_id($product_id);
                $featured_image_url = wp_get_attachment_image_url($image_id, 'thumbnail');
                // Retrieve the square_product_id meta value for the product
                $square_product_id = $product ? $product->get_meta('square_product_id') : '';

                return [
                    'product_name' => $item->get_name(),
                    'product_id' => $item->get_product_id(),
                    'sku' => $product->get_sku(),
                    'image' => $featured_image_url,
                    'quantity' => $item->get_quantity(),
                    'price' => $product->get_price(),
                    'square_product_id' => $square_product_id, // Include the square product ID
                    'total' => $item->get_total(),
                    // Extend with additional line item details as needed
                ];
            }, $order->get_items());

            return [
                'id' => $order->get_id(),
                'status' => $order->get_status(),
                'total' => $order->get_total(),
                'order_total'     => $order->get_total(), // Total amount of the order.
                'order_subtotal'  => $order->get_subtotal(), // Total amount before taxes and shipping.
                'total_tax'       => $order->get_total_tax(), // Total tax amount for the order.
                'shipping_total'  => $order->get_shipping_total(), // Total shipping amount for the order.
                'discount_total'  => $order->get_total_discount(), // Total discount amount applied to the order.
                'date' =>  get_date_from_gmt($order->get_date_created(), 'M jS Y, g:ia'),
                'customer' => $customer_data,
                'line_items' => array_values($line_items_data), // Ensure the array is reindexed
            ];
        }, $orders);

        return new WP_REST_Response([
            'orders' => $orders_data,
            'total' => count($orders),
            'max_num_pages' => ceil(count($orders) / $per_page),
        ], 200);
    }
}
