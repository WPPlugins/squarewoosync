<?php

namespace Pixeldev\SquareWooSync\Jobs;

use Pixeldev\SquareWooSync\Logger\Logger;
use Pixeldev\SquareWooSync\Woo\SyncOrder;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Order Sync Job
 *
 * Handles order synchronization after product sale event
 *
 * @since 7.7.0
 */
class OrderSyncJob extends AbstractJob {

    /**
     * WooCommerce Order ID
     *
     * @var int
     */
    public $order_id;

    
    /**
     * Constructor - matches the args structure from Action Scheduler
     *
     * @param int $order_id WooCommerce order ID
     */
    public function __construct($order_id) {
        $this->order_id = $order_id;
    }
    
    /**
     * Handle the job execution - uses the existing SyncOrder logic
     */
    public function handle() {
        // Use atomic lock to prevent duplicate processing
        $lock_key = "sws_order_sync_lock_{$this->order_id}";

        // add_option is atomic - only succeeds for the first caller
        if (!add_option($lock_key, time(), '', false)) {
            // Lock already exists - another job is processing or already processed this order
            return;
        }

        // Generate parent process ID for hierarchical logging
        $parent_process_id = wp_generate_uuid4();

        try {
            // Get order details for better logging
            $order = wc_get_order($this->order_id);

            if (!$order) {
                Logger::log('error', sprintf('Order #%d not found', $this->order_id), [
                    'process_id' => $parent_process_id,
                    'order_id' => $this->order_id
                ]);
                delete_option($lock_key); // Clean up lock
                return; // Don't throw exception for missing orders, just exit
            }

            $order_total = $order->get_total();
            $customer_name = $order->get_billing_first_name() . ' ' . $order->get_billing_last_name();
            $payment_method = $order->get_payment_method();

            // Parent log entry - main sync operation
            Logger::log('info', sprintf('Starting sync for WooCommerce Order #%d to Square', $this->order_id), [
                'process_id' => $parent_process_id,
                'sync_direction' => 'to_square',
                'item_type' => 'order',
                'order_id' => $this->order_id,
                'order_total' => $order_total,
                'customer' => trim($customer_name),
                'payment_method' => $payment_method
            ]);

            // Check if order should be synced
            // Skip orders using Square gateway (except $0 orders - WooCommerce doesn't call gateway for those)
            if ($payment_method === 'squaresync_credit' && $order_total > 0) {
                Logger::log('info', sprintf('Skipping Order #%d - using Square payment gateway (total: %s)', $this->order_id, $order_total), [
                    'parent_id' => $parent_process_id,
                    'order_id' => $this->order_id,
                    'payment_method' => $payment_method,
                    'order_total' => $order_total
                ]);
                delete_option($lock_key);
                return;
            }

            if ($order->get_meta('square_data')) {
                Logger::log('info', sprintf('Skipping Order #%d - already synced to Square', $this->order_id), [
                    'parent_id' => $parent_process_id,
                    'order_id' => $this->order_id
                ]);
                delete_option($lock_key);
                return;
            }

            // Prevent syncing orders that haven't been paid yet
            // For $0 orders, allow 'pending' status since there's nothing to pay
            $order_status = $order->get_status();
            $invalid_statuses = ['failed', 'cancelled', 'pending-payment', 'refunded'];

            // Add 'pending' to invalid statuses only for orders with a total > 0
            if ($order_total > 0) {
                $invalid_statuses[] = 'pending';
            }

            if (in_array($order_status, $invalid_statuses, true)) {
                Logger::log('info', sprintf('Skipping Order #%d - order status is "%s" (not paid)', $this->order_id, $order_status), [
                    'parent_id' => $parent_process_id,
                    'order_id' => $this->order_id,
                    'status' => $order_status,
                    'order_total' => $order_total
                ]);
                delete_option($lock_key);
                return;
            }

            // Log sync initiation as child
            Logger::log('info', 'Calling create_order_in_background method', [
                'parent_id' => $parent_process_id,
                'order_id' => $this->order_id,
                'payment_method' => $payment_method
            ]);

            // Use the existing SyncOrder class to handle the sync
            $sync_order = new SyncOrder();

            // Call the existing create_order_in_background method
            // This maintains all the existing business logic
            $sync_order->create_order_in_background($this->order_id);

            // Success log as child
            Logger::log('success', sprintf('Successfully completed sync for Order #%d to Square', $this->order_id), [
                'parent_id' => $parent_process_id,
                'order_id' => $this->order_id,
                'sync_direction' => 'to_square'
            ]);

            // Clean up lock on success
            delete_option($lock_key);

        } catch (\Throwable $e) {
            // Error log as child - catch Throwable to include all errors
            Logger::log('error', sprintf('Failed to sync Order #%d: %s', $this->order_id, $e->getMessage()), [
                'parent_id' => $parent_process_id,
                'order_id' => $this->order_id,
                'error' => $e->getMessage(),
                'error_trace' => $e->getTraceAsString(),
                'sync_direction' => 'to_square'
            ]);

            // Clean up lock on error
            delete_option($lock_key);

            // Re-throw to mark job as failed for retry
            throw $e;
        }
    }
    
    /**
     * Number of seconds to wait before retrying a failed job
     *
     * @return int
     */
    public function get_retry_delay() {
        return 60; // Retry after 1 minute
    }
}