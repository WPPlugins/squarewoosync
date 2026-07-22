<?php

namespace Pixeldev\SquareWooSync\Jobs;

use Pixeldev\SquareWooSync\Logger\Logger;
use Pixeldev\SquareWooSync\Orders\WooOrder;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Order Status Update Job
 *
 * Handles updating Square order status to COMPLETED
 *
 * @since 7.7.0
 */
class OrderStatusUpdateJob extends AbstractJob {
    
    /**
     * WooCommerce Order ID
     *
     * @var int
     */
    public $order_id;
    
    /**
     * Square Order ID
     *
     * @var string
     */
    public $square_order_id;
    
    /**
     * Constructor - matches the args structure from Action Scheduler
     *
     * @param int $order_id WooCommerce order ID
     * @param string $square_order_id Square order ID
     */
    public function __construct($order_id, $square_order_id) {
        $this->order_id = $order_id;
        $this->square_order_id = $square_order_id;
    }
    
    /**
     * Handle the job execution - uses the existing WooOrder logic
     */
    public function handle() {
        // Generate parent process ID for hierarchical logging
        $parent_process_id = wp_generate_uuid4();
        
        // Parent log entry - main status update operation
        Logger::log('info', sprintf('Updating Square Order %s status to COMPLETED', $this->square_order_id), [
            'process_id' => $parent_process_id,
            'sync_direction' => 'to_square',
            'item_type' => 'order_status',
            'wc_order_id' => $this->order_id,
            'square_order_id' => $this->square_order_id
        ]);
        
        try {
            // Log fetching order details as child
            Logger::log('info', 'Fetching current Square order details', [
                'parent_id' => $parent_process_id,
                'square_order_id' => $this->square_order_id
            ]);
            
            // Call the existing static method from WooOrder class
            // This maintains all the existing business logic for updating Square order status
            WooOrder::handle_scheduled_square_order_completion(
                $this->order_id, 
                $this->square_order_id
            );
            
            // Success log as child
            Logger::log('success', sprintf('Square Order %s status updated to COMPLETED', $this->square_order_id), [
                'parent_id' => $parent_process_id,
                'wc_order_id' => $this->order_id,
                'square_order_id' => $this->square_order_id,
                'sync_direction' => 'to_square'
            ]);
            
        } catch (\Exception $e) {
            // Error log as child
            Logger::log('error', sprintf('Failed to update Square order status: %s', $e->getMessage()), [
                'parent_id' => $parent_process_id,
                'wc_order_id' => $this->order_id,
                'square_order_id' => $this->square_order_id,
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
        return 60; // Retry after 1 minute
    }
}