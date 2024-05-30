<?php

namespace Pixeldev\SquareWooSync\REST;

use Pixeldev\SquareWooSync\Abstracts\RESTController;
use Pixeldev\SquareWooSync\Logger\Logger;
use Pixeldev\SquareWooSync\Square\SquareHelper;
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
                    'methods' => WP_REST_Server::READABLE,
                    'callback' => [$this, 'get_orders'],
                    'permission_callback' => [$this, 'check_permission'],
                ],
                [
                    'methods' => WP_REST_Server::EDITABLE,
                    'callback' => [$this, 'create_square_order'],
                    'permission_callback' => [$this, 'check_permission'],
                ]
            ]
        );
    }

    /**
     * Create an order in Square based on WooCommerce order data.
     *
     * @param WP_REST_Request $request Full details about the request.
     * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
     */
    public function create_square_order(WP_REST_Request $request): WP_REST_Response
    {
        // Initialize SquareHelper
        $square = new SquareHelper();
        $order_id = $request->get_param('order_id');
        $order = wc_get_order($order_id);
    

        if (!$order) {
            return new WP_REST_Response(['error' => 'Order not found'], 404);
        }

        $logger = new Logger();

        try {
            // Retrieve or create Square customer ID
            $square_customer_id = $this->getOrCreateSquareCustomer($order, $square);


            if (isset($square_customer_id['error'])) {
                $logger->log('error', 'Square Orders error: ' .  $square_customer_id['error']);
                // Return the detailed error message in the response
                return new WP_REST_Response(['error' =>  $square_customer_id['error']], 400);
            }          
            
            // Prepare order data for Square
            $order_data = $this->prepareSquareOrderData($order, $square_customer_id);
            $response = $this->createOrderInSquare($order_data, $square);

   

            // Check for errors in the response
            if (isset($response['error'])) {
                $logger->log('error', 'Square Orders API error: ' . $response['error']);
                // Log this error appropriately
                return new WP_REST_Response(['error' => 'Square API error: ' . $response['error']], 502);
            }

            $payReponse = $this->payForOrder($response['data']['order'],$square);

            if (isset($payReponse['error'])) {
                $logger->log('error', 'Square Payment API error: ' . $payReponse['error']);
                // Log this error appropriately
                return new WP_REST_Response(['error' => 'Square API error: ' . $payReponse['error']], 502);
            }


            if (isset($response['data']['order']['id']) && isset($payReponse['data']['payment']['id'])) {
                $square_data =  ['order' => $response, 'payment' => $payReponse];
            
                // Save Square order ID and payment ID to WooCommerce order meta
                $order->update_meta_data('square_data', wp_json_encode($square_data));
            
                // Save changes to the order
                $order->save();
            }

            $logger->log('success', 'Order and Transaction created in Square, receipt: #' . $payReponse['data']['payment']['receipt_number']);
            // Assuming the response contains the created order data or a confirmation
            return new WP_REST_Response(['data' => ['order' => $response, 'payment' => $payReponse]], 200);
        } catch (\Exception $e) {
            if ($e->getMessage() == 'Square location not set') {
                return new WP_REST_Response(['error' => $e->getMessage()], 401);
            }
            $logger->log('error', 'Failed to create order: ' . $e->getMessage());
            return new WP_REST_Response(['error' => $e->getMessage()], 500);
        }
    }

    protected function payForOrder(array $order_data, $square): array
    {
        $settings = get_option('square-woo-sync_settings', []);
        $location = isset($settings['location']) ? $settings['location'] : null;
        // The endpoint for creating an order in Square
        $endpoint = '/payments';

        $payment_data = [];
        $payment_data['idempotency_key'] = uniqid();
        $payment_data['amount_money'] = [
            'amount' => (int)$order_data['total_money']['amount'], // Ensure this is an integer in the smallest currency unit
            'currency' => $order_data['total_money']['currency'], // e.g., 'USD'
        ];
        $payment_data['location_id'] = $location;
        $payment_data['source_id'] = 'EXTERNAL'; // Make sure this is appropriate for your payment method
        $payment_data['order_id'] = $order_data['id'];
        $payment_data['external_details'] = ['source' => 'Website Order', 'type' => 'OTHER'];

        // Making the API request to Square to create the order
        $response = $square->square_api_request($endpoint, 'POST', $payment_data);

        return $response;
    }

    protected function createOrderInSquare(array $order_data, $square): array
    {

        // The endpoint for creating an order in Square
        $endpoint = '/orders';

        // Making the API request to Square to create the order
        $response = $square->square_api_request($endpoint, 'POST', $order_data);

        return $response;
    }


    protected function getOrCreateSquareCustomer($order, $square) {
        $woo_customer_email = $order->get_billing_email();
        $search_customer_result = $square->square_api_request('/customers/search', 'POST', [
            'query' => ['filter' => ['email_address' => ["exact" => $woo_customer_email]]]
        ]);
    
        // If customer already exists, return the ID
        if (!empty($search_customer_result['data']['customers'])) {
            return $search_customer_result['data']['customers'][0]['id'];
        }
    
        // Customer doesn't exist, attempt to create a new one
        $new_customer_data = $this->formatNewCustomerData($order);
        $create_customer_result = $square->square_api_request('/customers', 'POST', $new_customer_data);

    
        if (!empty($create_customer_result['data']['customer']['id'])) {
            // Return new customer ID if retries to fetch the customer fail
            return $create_customer_result['data']['customer']['id'];
        }
    
        // Handle cases where customer creation failed
        return $create_customer_result;
    }
    

    protected function calculateTotalOrderTaxDetails($order) {
        // Total tax collected
        $total_tax = $order->get_total_tax(); 
    
        // Calculate the taxable amount: include order items subtotal, shipping costs, and any fees
        $items_subtotal = $order->get_subtotal(); // Subtotal before taxes
        $shipping_total = $order->get_shipping_total(); // Shipping total
        // If there are additional fees, add them to the taxable amount as well
        $fees_total = array_sum(array_map(function($item) {
            return $item->get_total(); // Total fee amount
        }, $order->get_fees()));
    
        // Total taxable amount = items' subtotal + shipping total + fees total - total discounts
        $taxable_amount = $items_subtotal + $shipping_total + $fees_total - $order->get_total_discount();
    
        // Ensure conversion to the smallest currency unit, like cents
        $total_tax_cents = round($total_tax * 100);
    
        // Calculate the effective tax rate as a percentage
        $effective_tax_rate = $taxable_amount > 0 ? ($total_tax / $taxable_amount) * 100 : 0;
        // Format the effective tax rate as a string with two decimal places
        $effective_tax_rate_str = sprintf("%.2f", $effective_tax_rate); // This formats the tax rate as "10.00" for 10%
    
        return [
            'amount' => $total_tax_cents,
            'percentage' => $effective_tax_rate_str, // Correctly formatted as a string
            'currency' => $order->get_currency(),
        ];
    }
   
    
    

    protected function prepareSquareOrderData($order, string $square_customer_id): array
    {
        $settings = get_option('square-woo-sync_settings', []);
        if (!isset($settings['location'])) {
            throw new \Exception('Square location not set', 401); 
        }


        $line_items = $this->getOrderLineItems($order); // Updated to pass common tax rate
        $tax_details = $this->calculateTotalOrderTaxDetails($order); // Calculate total order tax

    


        // Add additional fees as line items
        $fee_line_items = $this->addFeeLineItems($order);
        if (!empty($fee_line_items)) {
            $line_items = array_merge($line_items, $fee_line_items);
        }

        // Add shipping as a line item
        $shipping_line_item = $this->addShippingLineItem($order);
        if (!empty($shipping_line_item)) {
            $line_items[] = $shipping_line_item; // Ensure this line correctly appends the shipping line item
        }

        $order_data = [
            'order' => [
                'location_id' => $settings['location'],
                'customer_id' => $square_customer_id,
                'metadata' => ['woo_order_id' => strval($order->get_id())],
                'state' => $this->mapOrderStatus($order->get_status()),
                'ticket_name' => 'Website Order - #' . $order->get_id(),
                'line_items' => $line_items,
                'taxes' => [[
                    'name' => 'Tax',
                    'applied_money' => [
                        'amount' => $tax_details['amount'],
                        'currency' => $tax_details['currency'],
                    ],
                    'percentage' => $tax_details['percentage'],
                ]],
            ]
        ];




        // // Add discounts if applicable
        // $discounts = $this->getOrderDiscounts($order);

        // $order_data['order']['discounts'] = $discounts;

        // Add fulfillments if applicable
        $fulfillments = $this->getOrderFulfillments($order);
        // This is a basic check; you may need more sophisticated logic depending on your data structure and requirements
        if (!empty($fulfillments) && !empty($fulfillments[0]['shipment_details']['recipient']['address']['address_line_1'])) {
            $order_data['order']['fulfillments'] = $fulfillments;
        }

        return $order_data;
    }



    protected function formatNewCustomerData($order): array
    {
        // Initialize the base structure with potentially always available data
        $customerData = [
            "address" => [], // Ensures the address is structured correctly
        ];

        // Define a helper function to safely add data if not empty
        $addIfNotEmpty = function ($key, $value) use (&$customerData) {
            if (!empty($value)) {
                // Check if the key is related to the address
                if (strpos($key, 'address_') === 0) { // Address-related key
                    // Remove the first occurrence of 'address_' from the key
                    // This is done by replacing 'address_' with '', but only for the first occurrence
                    $adjustedKey = preg_replace('/^address_/', '', $key, 1);
                    // Add to the 'address' array with the correctly formatted key
                    $customerData['address'][$adjustedKey] = $value;
                } else {
                    $customerData[$key] = $value;
                }
            }
        };

        // Add address details with correct key formatting
        $addIfNotEmpty('address_address_line_1', $order->get_billing_address_1());
        $addIfNotEmpty('address_address_line_2', $order->get_billing_address_2());
        $addIfNotEmpty('address_country', $order->get_billing_country());
        $addIfNotEmpty('address_administrative_district_level_1', $order->get_billing_state());
        $addIfNotEmpty('address_locality', $order->get_billing_city());
        $addIfNotEmpty('address_postal_code', $order->get_billing_postcode());
        $addIfNotEmpty('address_first_name', $order->get_billing_first_name());
        $addIfNotEmpty('address_last_name', $order->get_billing_last_name());

        // Add other details
        $addIfNotEmpty('company_name', $order->get_billing_company());
        $addIfNotEmpty('email_address', $order->get_billing_email());
        $addIfNotEmpty('family_name', $order->get_billing_last_name());
        $addIfNotEmpty('given_name', $order->get_billing_first_name());

        return $customerData;
    }



    protected function mapOrderStatus(string $status): string
    {
        $statusMap = [
            'pending' => 'DRAFT',
            'processing' => 'OPEN',
            'on-hold' => 'OPEN',
            'completed' => 'OPEN',
            'cancelled' => 'CANCELLED',
            'refunded' => 'CANCELLED',
            'failed' => 'CANCELLED',
        ];

        return $statusMap[$status] ?? 'DRAFT';
    }

    protected function getOrderLineItems($order): array
    {
        $line_items = [];
        $order_subtotal = $order->get_subtotal(); // Get the order subtotal before any discounts
        $order_discount = $order->get_total_discount(); // Total discount amount for the order
    
        foreach ($order->get_items() as $item_id => $item) {
            $product = $item->get_product();
            $quantity = strval($item->get_quantity());
            $currency = $order->get_currency(); // ISO 4217 currency code
    
            // Calculate the item's proportional discount based on its contribution to the subtotal
            $item_subtotal = $item->get_subtotal(); // Item subtotal before discount
            $discount_share = 0;
            if ($order_subtotal > 0) { // Avoid division by zero
                $discount_share = ($item_subtotal / $order_subtotal) * $order_discount; // Proportional share of the discount
            }
    
            // Adjust item subtotal after discount
            $item_subtotal_after_discount = $item_subtotal - $discount_share;
    
            // Prepare the line item for Square, adjusting for discounts
            $line_item = [
                'name' => $item->get_name(),
                'quantity' => $quantity,
                'base_price_money' => [
                    'amount' => round($item_subtotal_after_discount * 100 / $item->get_quantity()), // Calculate the price per item after discount
                    'currency' => $currency,
                ],
                'item_type' => 'ITEM'
            ];
    
            $line_items[] = $line_item;
        }
    
        return $line_items;
    }

    protected function getCommonProductTaxRate($order) {
        foreach ($order->get_items() as $item_id => $item) {
            $_product = $item->get_product();
            if (!$_product) continue;
    
            $tax_class = $_product->get_tax_class();
            $tax_rates = \WC_Tax::get_base_tax_rates($tax_class); // Retrieve tax rates based on product's tax class
    
            $rate = !empty($tax_rates) ? reset($tax_rates) : null;
            return $rate ? $rate['rate'] : 0; // Return the first product's tax rate, or 0 if not applicable
        }
    
        return 0; // Default to 0 if no products found
    }
    

    protected function addShippingLineItem($order): array {
        $shipping_total = $order->get_shipping_total(); // Total shipping cost
        $currency = $order->get_currency(); // Order currency
    
        if ($shipping_total > 0) {
            return [
                'name' => 'Shipping',
                'quantity' => '1',
                'base_price_money' => [
                    'amount' => round($shipping_total * 100), // Square expects the amount in cents
                    'currency' => $currency,
                ],
                'item_type' => 'ITEM',
            ];
        }
    
        return [];
    }

    protected function addFeeLineItems($order): array {
        $line_items = [];
        $currency = $order->get_currency(); // Order currency
    
        foreach ($order->get_fees() as $fee_key => $fee) {
            $fee_amount = $fee->get_amount(); // Fee amount
            if ($fee_amount != 0) {
                $line_items[] = [
                    'name' => $fee->get_name() ?: 'Additional Fee',
                    'quantity' => '1',
                    'base_price_money' => [
                        'amount' => round($fee_amount * 100), // Convert to cents
                        'currency' => $currency,
                    ],
                    'item_type' => 'ITEM',
                ];
            }
        }
    
        return $line_items;
    }


   
    
    
    protected function getProductTaxRate($_product) {
        if (!$_product) return 0;
    
        $tax_class = $_product->get_tax_class();
        $tax_rates = \WC_Tax::get_base_tax_rates($tax_class); // Retrieve tax rates based on product's tax class
    
        // Assuming single tax rate per class for simplicity, otherwise, you'd need to handle multiple rates
        $rate = !empty($tax_rates) ? reset($tax_rates) : null;
    
        return $rate ? $rate['rate'] : 0; // Return the tax rate, or 0 if not applicable
    }       

    protected function getOrderDiscounts($order): array
    {
        $discounts = [];
        if ($order->get_total_discount() > 0) {
            $discounts[] = [
                'name' => 'Total Discount',
                'amount_money' => [
                    'amount' => round($order->get_total_discount() * 100),
                    'currency' => $order->get_currency(),
                ],
                'scope' => 'ORDER',
            ];
        }
        return $discounts;
    }

    protected function getOrderFulfillments($order): array
    {
        return [
            [
                'type' => 'SHIPMENT',
                'state' => 'PROPOSED',
                'shipment_details' => [
                    'recipient' => [
                        'address' => [
                            'address_line_1' => $order->get_shipping_address_1(),
                            'address_line_2' => $order->get_shipping_address_2(),
                            'administrative_district_level_1' => $order->get_shipping_state(),
                            'locality' => $order->get_shipping_city(),
                            'postal_code' => $order->get_shipping_postcode(),
                            'country' => $order->get_shipping_country(),
                            'first_name' => $order->get_shipping_first_name(), // Adjust if needed
                            'last_name' => $order->get_shipping_last_name(), // Adjust if needed
                        ],
                        'display_name' => $order->get_formatted_billing_full_name(),
                        'email_address' => $order->get_billing_email(), // Adjust if needed
                    ],
                    'carrier' => '', // Optionally specify
                    'shipping_note' => '', // Optionally specify
                    'tracking_number' => '', // Optionally specify
                    'tracking_url' => '', // Optionally specify
                ]
            ]
        ];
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
            if (!($order instanceof \WC_Order)) {
                // Handle non-WC_Order objects, such as WC_Order_Refund, or simply skip them
                return null; // or continue with some other logic
            }

              // Directly retrieving customer information from the order if available
            $customer_id = method_exists($order, 'get_customer_id') ? $order->get_customer_id() : '';
            $customer_data = [];
            if ($customer_id) {
                $customer_data = [
                    'id' => $customer_id,
                    'email' => $order->get_billing_email(),
                    'company' => $order->get_billing_company(),
                    'first_name' => $order->get_billing_first_name(),
                    'last_name' => $order->get_billing_last_name(),
                    // Include additional customer details as necessary
                ];
            }

            // Line items
            $line_items_data = array_map(function ($item) {
                // Get the product object
                $product = $item->get_product();
            
                // Check if $product is not false
                if (!$product) {
                    return [
                        'product_name' => $item->get_name(),
                        'product_id' => $item->get_product_id(),
                        'sku' => '',
                        'image' => '',
                        'quantity' => $item->get_quantity(),
                        'price' => '',
                        'square_product_id' => '',
                        'total' => $item->get_total(),
                        // Optionally, include a notice that the product is not found or similar
                    ];
                }
            
                $product_id = $product->get_id(); // Get the product ID
                $image_id = get_post_thumbnail_id($product_id);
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
                    'square_product_id' => $square_product_id,
                    'total' => $item->get_total(),
                    // Extend with additional line item details as needed
                ];
            }, $order->get_items());

            $square_data = $order->get_meta('square_data', true);

            return [
                'id' => $order->get_id(),
                'status' => $order->get_status(),
                'total' => $order->get_total(),
                'order_total' => $order->get_total(), // Total amount of the order.
                'order_subtotal' => $order->get_subtotal(), // Total amount before taxes and shipping.
                'total_tax' => $order->get_total_tax(), // Total tax amount for the order.
                'shipping_total' => $order->get_shipping_total(), // Total shipping amount for the order.
                'discount_total' => $order->get_total_discount(), // Total discount amount applied to the order.
                'date' => get_date_from_gmt($order->get_date_created(), 'M jS Y, g:ia'),
                'customer' => $customer_data,
                'line_items' => array_values($line_items_data), // Ensure the array is reindexed
                'square_data' => !empty($square_data) ? $square_data : null,
            ];
        }, $orders);

        return new WP_REST_Response([
            'orders' => $orders_data,
            'total' => count($orders),
            'max_num_pages' => ceil(count($orders) / $per_page),
        ], 200);
    }
}
