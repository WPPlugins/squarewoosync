<?php

namespace Pixeldev\SquareWooSync\Jobs;

use Pixeldev\SquareWooSync\Logger\Logger;
use Pixeldev\SquareWooSync\Woo\SyncOrder;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Inventory Sync After Sale Job
 *
 * Handles inventory synchronization after a product is sold
 *
 * @since 7.7.0
 */
class InventorySyncAfterSaleJob extends AbstractJob {
    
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
        // Generate parent process ID for hierarchical logging
        $parent_process_id = wp_generate_uuid4();
        
        // Get order details for context
        $order = wc_get_order($this->order_id);
        $item_count = $order ? count($order->get_items()) : 0;
        
        // Parent log entry - main inventory sync operation
        Logger::log('info', sprintf('Syncing inventory levels after Order #%d', $this->order_id), [
            'process_id' => $parent_process_id,
            'sync_direction' => 'to_square',
            'item_type' => 'inventory',
            'order_id' => $this->order_id,
            'product_count' => $item_count
        ]);
        
        try {
            // Log inventory check as child
            Logger::log('info', sprintf('Processing %d product(s) for inventory sync', $item_count), [
                'parent_id' => $parent_process_id,
                'order_id' => $this->order_id
            ]);
            
            // Use the existing SyncOrder class to handle the inventory sync
            $sync_order = new SyncOrder();
            
            // Call the existing sync_inventory_after_product_sold method
            // This maintains all the existing business logic for inventory updates
            $sync_order->sync_inventory_after_product_sold($this->order_id);
            
            // Success log as child
            Logger::log('success', 'Inventory levels synchronized with Square', [
                'parent_id' => $parent_process_id,
                'order_id' => $this->order_id,
                'sync_direction' => 'to_square',
                'product_count' => $item_count
            ]);
            
        } catch (\Exception $e) {
            // Error log as child
            Logger::log('error', sprintf('Failed to sync inventory: %s', $e->getMessage()), [
                'parent_id' => $parent_process_id,
                'order_id' => $this->order_id,
                'error' => $e->getMessage(),
                'sync_direction' => 'to_square'
            ]);
            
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
        return 30; // Retry after 30 seconds for inventory sync
    }
}