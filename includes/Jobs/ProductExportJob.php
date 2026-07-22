<?php

namespace Pixeldev\SquareWooSync\Jobs;

use Pixeldev\SquareWooSync\Logger\Logger;
use Pixeldev\SquareWooSync\Woo\WooImport;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Product Export Job
 *
 * Handles bulk product export to Square
 *
 * @since 7.7.0
 */
class ProductExportJob extends AbstractJob {
    
    /**
     * Process ID for tracking
     *
     * @var string
     */
    public $process_id;
    
    /**
     * Array of product post IDs to export
     *
     * @var array
     */
    public $post_ids;
    
    /**
     * Constructor - matches the args structure from Action Scheduler
     *
     * @param string $process_id Unique process identifier
     * @param array $post_ids Array of product post IDs to export
     */
    public function __construct($process_id, $post_ids) {
        $this->process_id = $process_id;
        $this->post_ids = $post_ids;
    }
    
    /**
     * Handle the job execution - uses the existing WooImport logic
     */
    public function handle() {
        // Use process_id as parent for this batch
        $parent_process_id = $this->process_id;
        $product_count = count($this->post_ids);
        
        // Get product names for better logging
        $product_names = [];
        foreach (array_slice($this->post_ids, 0, 3) as $post_id) {
            $product = wc_get_product($post_id);
            if ($product) {
                $product_names[] = $product->get_name();
            }
        }
        $product_preview = !empty($product_names) ? implode(', ', $product_names) : 'Products';
        if ($product_count > 3) {
            $product_preview .= sprintf(' and %d more', $product_count - 3);
        }
        
        // Parent log entry - main export batch operation
        Logger::log('info', sprintf('Exporting %d product(s) to Square', $product_count), [
            'process_id' => $parent_process_id,
            'sync_direction' => 'to_square',
            'item_type' => 'product',
            'item_count' => $product_count,
            'products' => $product_preview
        ]);
        
        // Set a transient to indicate the job is running (legacy compatibility)
        set_transient('squarewoosync_export_running', true, 15 * MINUTE_IN_SECONDS);
        
        try {
            // Log export initiation as child
            Logger::log('info', 'Starting product export batch processing', [
                'parent_id' => $parent_process_id,
                'batch_size' => $product_count
            ]);
            
            // Use the existing WooImport class to handle the export
            $woo_import = new WooImport();
            
            // Call the existing squarewoosync_export_products method
            // This maintains all the existing business logic for product export
            $woo_import->squarewoosync_export_products($this->process_id, $this->post_ids);
            
            // Success log as child
            Logger::log('success', sprintf('Successfully exported %d product(s) to Square', $product_count), [
                'parent_id' => $parent_process_id,
                'sync_direction' => 'to_square',
                'product_count' => $product_count
            ]);
            
        } catch (\Exception $e) {
            // Error log as child
            Logger::log('error', sprintf('Failed to export products: %s', $e->getMessage()), [
                'parent_id' => $parent_process_id,
                'product_count' => $product_count,
                'error' => $e->getMessage(),
                'sync_direction' => 'to_square'
            ]);
            
            // Re-throw to mark job as failed for retry
            throw $e;
        } finally {
            // Job finished, delete the transient (legacy compatibility)
            delete_transient('squarewoosync_export_running');
        }
    }
    
    /**
     * Number of seconds to wait before retrying a failed job
     *
     * @return int
     */
    public function get_retry_delay() {
        return 120; // Retry after 2 minutes for export jobs
    }
}