<?php

namespace Pixeldev\SquareWooSync\Woo;

use Pixeldev\SquareWooSync\Logger\Logger;
use Pixeldev\SquareWooSync\REST\OrdersController;
use Pixeldev\SquareWooSync\Square\SquareHelper;

if (!defined('ABSPATH')) {
  exit; // Exit if accessed directly
}

/**
 * Class to handle WooCommerce product interactions.
 */
class SyncProduct
{
  private $inventory_update_in_progress = false;
  /**
   * Constructor.
   */
  public function __construct()
  {
    add_action('init', array($this, 'init_woo_product'));
  }

  /**
   * Initialize WooCommerce Product hooks.
   */
  public function init_woo_product()
  {
    if (class_exists('WooCommerce')) {
   
      add_action('sws_sync_order_after_product_sold_event', [$this, 'create_order_in_background']);
      add_action('woocommerce_order_status_changed', array($this, 'create_square_order_after_woo_order'), 20, 4);

      add_action('woocommerce_checkout_create_order', array($this, 'set_order_meta'), 10, 2);
    }
  }

  public function set_order_meta($order, $data)
  {
    // Initialize an array to store all unique locations
    $order_locations = [];

    // Loop through each line item in the order
    foreach ($order->get_items() as $item_id => $item) {
      // Get the product ID
      $product_id = $item->get_product_id();

      // Retrieve the 'square_locations' meta data for the product
      $locations = get_post_meta($product_id, 'square_locations', true);

      if (!empty($locations)) {
        // Split the comma-separated locations into an array
        $locations_array = explode(',', $locations);

        // Merge with the existing order locations, ensuring uniqueness
        $order_locations = array_unique(array_merge($order_locations, $locations_array));
      }
    }

    if (!empty($order_locations)) {
      // Save the combined, unique locations as a comma-separated string
      $order->update_meta_data('square_locations', implode(',', $order_locations));
    }
  }

  public function create_order_in_background($order_id)
  {
    $order = wc_get_order($order_id);
    $uniqueProcessId = wp_generate_uuid4();


    Logger::log('info', 'Initiating order sync to Square for order #' . $order_id, array('process_id' => $uniqueProcessId));

    $ordersController = new OrdersController();
    $square = new SquareHelper();

    try {
      // Retrieve or create Square customer ID
      $square_customer_id = $ordersController->getOrCreateSquareCustomer($order, $square);


      if (isset($square_customer_id['error'])) {
        Logger::log('error', 'Square Orders error: ' .  $square_customer_id['error'], array('parent_id' => $uniqueProcessId));
      }

      // Prepare order data for Square
      $order_data = $ordersController->prepareSquareOrderData($order, $square_customer_id);
      $response = $ordersController->createOrderInSquare($order_data, $square);

      // Check for errors in the response
      if (isset($response['error'])) {
        Logger::log('error', 'Square Orders API error: ' .  $response['error'], array('parent_id' => $uniqueProcessId));
      }

      $payReponse = $ordersController->payForOrder($response['data']['order'], $square);

      if (isset($payReponse['error'])) {
        Logger::log('error', 'Square Payment API error: ' . $payReponse['error'], array('parent_id' => $uniqueProcessId));
      }


      if (isset($response['data']['order']['id']) && isset($payReponse['data']['payment']['id'])) {
        $square_data =  ['order' => $response, 'payment' => $payReponse];

        // Save Square order ID and payment ID to WooCommerce order meta
        $order->update_meta_data('square_data', wp_json_encode($square_data));
        if (isset($response['data']['order']['id'])) {
          $order->update_meta_data('square_order_id',  $response['data']['order']['id']);
        }

        // Save changes to the order
        $order->save();
      }

      // if (!empty($current_settings) || !empty($current_settings['loyalty']) || $current_settings['loyalty']['enabled'] === true) {
      //     $loyalty = new LoyaltyProgram();
      //     $loyalty->accumulate_loylty_points($response['data']['order']['id'], $current_settings['loyalty']['program_id'], $square_customer_id);
      // }

      Logger::log('success', 'Order and Transaction created in Square, receipt: #' . $payReponse['data']['payment']['receipt_number'], array('parent_id' => $uniqueProcessId));
    } catch (\Exception $e) {
      if ($e->getMessage() == 'Square location not set') {
        Logger::log('error', 'Square location not set: ' . $e->getMessage(), array('parent_id' => $uniqueProcessId));
      }
      Logger::log('error', 'Failed to create order: ' . $e->getMessage(), array('parent_id' => $uniqueProcessId));
    }
  }


  /**
   * Handle actions on order status change.
   *
   * @param int    $order_id The order ID.
   * @param string $old_status The old order status.
   * @param string $new_status The new order status.
   * @param  $order The order object.
   */
  public function create_square_order_after_woo_order($order_id, $old_status = '', $new_status = '', $order = null)
  {
    // Check if the event is already scheduled
    $timestamp = wp_next_scheduled('sws_sync_inventory_after_product_sold_event', [$order_id]);

    if (!$timestamp) {
      // Schedule the sync_inventory_after_product_sold function to run in the background
      wp_schedule_single_event(time() + 10, 'sws_sync_inventory_after_product_sold_event', [$order_id]);
    }



    // Check if the order already has Square data to prevent duplication
    if ($order && $order->get_meta('square_data')) {
      return;
    }

    $current_settings = get_option('square-woo-sync_settings', []);
    $available_gateways = WC()->payment_gateways()->get_available_payment_gateways();


    if (empty($current_settings) || empty($current_settings['orders']) || $current_settings['orders']['enabled'] !== true && !isset($available_gateways['squaresync_credit'])) {
      return;
    }

    if (empty($current_settings) || empty($current_settings['orders']) || $current_settings['orders']['stage'] !== $new_status) {
      return;
    }

    // Check if the event is already scheduled
    $timestamp = wp_next_scheduled('sws_sync_order_after_product_sold_event', [$order_id]);

    if (!$timestamp) {
      // Schedule the sync_inventory_after_product_sold function to run in the background
      wp_schedule_single_event(time(), 'sws_sync_order_after_product_sold_event', [$order_id]);
    }
  }
}
