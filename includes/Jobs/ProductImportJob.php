<?php

namespace Pixeldev\SquareWooSync\Jobs;

use Pixeldev\SquareWooSync\Logger\Logger;
use Pixeldev\SquareWooSync\Logger\DebugLogger;
use Pixeldev\SquareWooSync\Square\SquareImport;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Product Import Job
 *
 * Runs a chunk of the bulk product import via Action Scheduler.
 *
 * @since 7.7.0
 */
class ProductImportJob extends AbstractJob {
    
    /**
     * Product items to import (from chunk)
     *
     * @var array
     */
    public $productItems;
    
    /**
     * Data types to import
     *
     * @var array
     */
    public $dataToImport;
    
    /**
     * Chunk index for progress tracking
     *
     * @var int
     */
    public $chunk_index;
    
    /**
     * Total chunks for progress calculation
     *
     * @var int
     */
    public $total_chunks;
    
    /**
     * Constructor - matches the args structure from Action Scheduler
     *
     * @param array $productItems Product items chunk
     * @param array $dataToImport Data types to import
     * @param int $chunk_index Current chunk index  
     * @param int $total_chunks Total number of chunks
     */
    public function __construct($productItems, $dataToImport, $chunk_index = 0, $total_chunks = 1) {
        $this->productItems = $productItems;
        $this->dataToImport = $dataToImport;
        $this->chunk_index = $chunk_index;
        $this->total_chunks = $total_chunks;
        
        DebugLogger::init();
    }
    
    /**
     * Handle the job execution - uses the existing SquareImport logic
     */
    public function handle() {
        // Set import lock to prevent real-time sync from triggering during import.
        // Store timestamp so SyncProduct can detect stale locks from crashed jobs.
        set_transient('sws_import_running', time(), 30 * MINUTE_IN_SECONDS);

        // Register shutdown handler to clean up the transient on fatal errors
        // (max_execution_time, OOM). finally{} does NOT run on PHP fatal errors.
        register_shutdown_function(function () {
            $error = error_get_last();
            if ($error && in_array($error['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE], true)) {
                delete_transient('sws_import_running');
            }
        });

        // Generate parent process ID for hierarchical logging
        $parent_process_id = wp_generate_uuid4();
        $product_count = count($this->productItems);
        
        // Get product names for preview
        $product_names = [];
        foreach (array_slice($this->productItems, 0, 3) as $item) {
            if (isset($item['item_data']['name'])) {
                $product_names[] = $item['item_data']['name'];
            }
        }
        $product_preview = !empty($product_names) ? implode(', ', $product_names) : 'Products';
        if ($product_count > 3) {
            $product_preview .= sprintf(' and %d more', $product_count - 3);
        }
        
        // Parent log entry - main import chunk operation (1-based indexing for display)
        Logger::log('info', sprintf('Importing products from Square (Chunk %d/%d with %d products)',
            $this->chunk_index + 1, $this->total_chunks, $product_count), [
            'process_id' => $parent_process_id,
            'sync_direction' => 'from_square',
            'item_type' => 'product',
            'item_count' => $product_count,
            'chunk_index' => $this->chunk_index + 1,
            'total_chunks' => $this->total_chunks,
            'products' => $product_preview,
            'data_types' => $this->dataToImport
        ]);
        
        // Also log to DebugLogger for detailed tracking
        DebugLogger::log('IMPORT', "Product import chunk started", [
            'chunk_index' => $this->chunk_index,
            'total_chunks' => $this->total_chunks,
            'products_in_chunk' => $product_count
        ], 'info');
        
        // Check if import was stopped
        $settings = get_option('square-woo-sync_settings', []);
        if (isset($settings['inventory']['isImporting']) && !$settings['inventory']['isImporting']) {
            Logger::log('warning', 'Import stopped by user', [
                'parent_id' => $parent_process_id,
                'chunk_index' => $this->chunk_index + 1
            ]);
            DebugLogger::log('IMPORT', 'Import was stopped by user', [], 'warning');
            return;
        }
        
        // Update progress to indicate this chunk is processing
        $this->updateProgress('processing', 0);
        
        try {
            // Log processing start as child
            Logger::log('info', sprintf('Processing %d product(s) in chunk', $product_count), [
                'parent_id' => $parent_process_id,
                'chunk_index' => $this->chunk_index + 1
            ]);
            
            // Use the existing SquareImport class to handle the import
            $square_import = new SquareImport();
            
            // Call the existing handle_import_cron method which processes the chunk
            $results = $square_import->handle_import_cron(
                $this->productItems,
                $this->dataToImport,
                $this->chunk_index
            );
            
            // Process results and update progress
            $imported = 0;
            $failed = 0;
            $skipped = 0;
            
            if (is_array($results)) {
                foreach ($results as $result) {
                    if (isset($result['status'])) {
                        if ($result['status'] === 'success') {
                            $imported++;
                        } elseif ($result['status'] === 'deleted' || $result['status'] === 'error') {
                            $failed++;
                        } else {
                            $skipped++;
                        }
                    }
                }
            }
            
            // Update chunk completion progress
            $this->updateProgress('completed', count($this->productItems), [
                'imported' => $imported,
                'failed' => $failed,
                'skipped' => $skipped
            ]);
            
            // Success log as child (1-based indexing for display)
            Logger::log('success', sprintf('Chunk %d/%d completed: %d imported, %d failed, %d skipped', 
                $this->chunk_index + 1, $this->total_chunks, $imported, $failed, $skipped), [
                'parent_id' => $parent_process_id,
                'chunk_index' => $this->chunk_index + 1,
                'imported' => $imported,
                'failed' => $failed,
                'skipped' => $skipped,
                'sync_direction' => 'from_square'
            ]);
            
            DebugLogger::log('IMPORT', "Product import chunk completed", [
                'chunk_index' => $this->chunk_index,
                'imported' => $imported,
                'failed' => $failed,
                'skipped' => $skipped
            ], 'success');
            
        } catch (\Exception $e) {
            // Error log as child (1-based indexing for display)
            Logger::log('error', sprintf('Import chunk %d failed: %s', $this->chunk_index + 1, $e->getMessage()), [
                'parent_id' => $parent_process_id,
                'chunk_index' => $this->chunk_index + 1,
                'error' => $e->getMessage(),
                'sync_direction' => 'from_square'
            ]);

            DebugLogger::log('IMPORT', 'Product import chunk failed', [
                'chunk_index' => $this->chunk_index,
                'error' => $e->getMessage(),
                'attempt' => $this->attempts()
            ], 'error');

            // Check if this is a retryable error
            $is_retryable = $this->is_retryable_error($e->getMessage());

            // If this is the last attempt OR non-retryable, update progress to count failed items
            // This prevents the import from getting stuck waiting for failed chunks
            if (!$is_retryable || $this->attempts() >= 2) {
                // Count this chunk as processed (but failed) so progress can complete
                $this->updateProgress('failed', count($this->productItems), [
                    'imported' => 0,
                    'failed' => count($this->productItems),
                    'skipped' => 0
                ]);

                DebugLogger::log('IMPORT', 'Chunk marked as failed - progress updated', [
                    'chunk_index' => $this->chunk_index,
                    'products_in_chunk' => count($this->productItems),
                    'will_retry' => false
                ], 'error');

                // Don't re-throw - job completes with failures counted
                return;
            } else {
                // Will retry, don't update processed count yet
                DebugLogger::log('IMPORT', 'Chunk will retry - progress not updated', [
                    'chunk_index' => $this->chunk_index,
                    'attempt' => $this->attempts(),
                    'will_retry' => true
                ], 'warning');

                // Re-throw to trigger retry
                throw $e;
            }
        } finally {
            // Release import lock so real-time Woo→Square sync is not blocked
            delete_transient('sws_import_running');
        }
    }
    
    
    
    
    
    
    /**
     * Update import progress - compatible with existing frontend
     * Uses atomic updates to prevent race conditions
     *
     * @param string $status
     * @param int $processed_in_chunk
     * @param array $stats Additional statistics
     */
    private function updateProgress($status, $processed_in_chunk = 0, $stats = []) {
        // Use a transient lock to prevent concurrent updates
        $lock_key = 'sws_import_progress_lock';
        $lock_timeout = 5; // 5 seconds max lock time
        $lock_acquired = false;
        $max_attempts = 10;
        $attempt = 0;

        // Try to acquire lock
        while (!$lock_acquired && $attempt < $max_attempts) {
            $lock_acquired = add_option($lock_key, time(), '', 'no');
            if (!$lock_acquired) {
                // Check if existing lock is stale
                $lock_time = get_option($lock_key, 0);
                if (time() - $lock_time > $lock_timeout) {
                    delete_option($lock_key);
                    $lock_acquired = add_option($lock_key, time(), '', 'no');
                }
            }
            if (!$lock_acquired) {
                usleep(100000); // Wait 100ms before retry
                $attempt++;
            }
        }

        try {
            // Get fresh settings
            $settings = get_option('square-woo-sync_settings', []);

            if (!isset($settings['inventory']['importProgress'])) {
                $settings['inventory']['importProgress'] = [
                    'total' => 0,
                    'processed' => 0,
                    'imported' => 0,
                    'failed' => 0,
                    'skipped' => 0,
                    'results' => [],
                    'finished' => false,
                    'completed_chunks' => [] // Track which chunks have completed
                ];
            }

            $progress = &$settings['inventory']['importProgress'];

            // Initialize completed_chunks array if not exists
            if (!isset($progress['completed_chunks'])) {
                $progress['completed_chunks'] = [];
            }

            // Check if this chunk has been successfully completed before
            // We track chunks as objects with index and status to handle retries properly
            $chunk_already_completed = false;
            foreach ($progress['completed_chunks'] as $completed_chunk) {
                if (is_array($completed_chunk)) {
                    // New format: {index: X, status: 'completed'}
                    if ($completed_chunk['index'] === $this->chunk_index && $completed_chunk['status'] === 'completed') {
                        $chunk_already_completed = true;
                        break;
                    }
                } elseif ($completed_chunk === $this->chunk_index) {
                    // Old format: just the index number (backward compatibility)
                    // Consider it completed to avoid re-processing old imports
                    $chunk_already_completed = true;
                    break;
                }
            }

            if (!$chunk_already_completed) {
                // Update processed count - use the actual number from results
                // NOTE: We count ACTUAL items processed, not just the chunk size
                // This prevents race conditions where chunks complete but progress isn't reflected
                $progress['processed'] = ($progress['processed'] ?? 0) + $processed_in_chunk;

                // Update stats if provided
                if (isset($stats['imported'])) {
                    $progress['imported'] = ($progress['imported'] ?? 0) + $stats['imported'];
                }
                if (isset($stats['failed'])) {
                    $progress['failed'] = ($progress['failed'] ?? 0) + $stats['failed'];
                }
                if (isset($stats['skipped'])) {
                    $progress['skipped'] = ($progress['skipped'] ?? 0) + $stats['skipped'];
                }

                // Remove any existing entry for this chunk (in case of retry)
                $progress['completed_chunks'] = array_filter($progress['completed_chunks'], function($chunk) {
                    if (is_array($chunk)) {
                        return $chunk['index'] !== $this->chunk_index;
                    }
                    return $chunk !== $this->chunk_index;
                });

                // Mark this chunk as completed with status
                $progress['completed_chunks'][] = [
                    'index' => $this->chunk_index,
                    'status' => $status,
                    'completed_at' => current_time('mysql')
                ];
            } else {
                DebugLogger::log('IMPORT', 'Chunk already completed - skipping duplicate update', [
                    'chunk_index' => $this->chunk_index,
                    'completed_chunks' => $progress['completed_chunks'],
                    'attempted_to_add' => $processed_in_chunk,
                    'stats' => $stats
                ], 'warning');
            }

            // Update last activity timestamp
            $progress['last_chunk_completed_at'] = current_time('mysql');

            // Check if this is the last chunk (by index)
            $is_last_chunk = ($this->chunk_index >= ($this->total_chunks - 1));

            // Check if ALL chunks have completed (handles out-of-order completion)
            $all_chunks_complete = count($progress['completed_chunks']) >= $this->total_chunks;

            // DON'T set finished here - let the status endpoint do it when queue is empty
            // This prevents the race condition where frontend sees finished before results are saved
            // Use all_chunks_complete instead of is_last_chunk to handle out-of-order completion
            if ($all_chunks_complete && $status === 'completed') {
                // Mark that all chunks have completed, but let status endpoint mark as finished
                $progress['last_chunk_completed'] = true;
                // Keep isImporting true until status endpoint confirms queue is empty
            }

            // Save progress atomically
            update_option('square-woo-sync_settings', $settings);

            // Also update the chunk-level progress tracking
            $import_progress = get_option('sws_product_import_progress', []);

            // Calculate percentage based on completed chunks, not current chunk index
            // This handles out-of-order completion properly
            $chunks_completed = count($progress['completed_chunks']);
            $import_progress['chunks_completed'] = $chunks_completed;
            $import_progress['total_chunks'] = $this->total_chunks;
            $import_progress['status'] = $status;
            $import_progress['percentage'] = round(($chunks_completed / $this->total_chunks) * 100, 2);
            $import_progress['last_activity'] = current_time('mysql');
            $import_progress['all_chunks_complete'] = $all_chunks_complete;
            update_option('sws_product_import_progress', $import_progress);

            // Log progress update
            DebugLogger::log('IMPORT', 'Progress updated', [
                'chunk_index' => $this->chunk_index,
                'chunks_completed' => $chunks_completed,
                'total_chunks' => $this->total_chunks,
                'processed_in_chunk' => $processed_in_chunk,
                'total_processed' => $progress['processed'],
                'all_chunks_complete' => $all_chunks_complete,
                'status' => $status
            ], 'info');

        } finally {
            // Always release the lock
            if ($lock_acquired) {
                delete_option($lock_key);
            }
        }
    }
    
    /**
     * Handle permanent job failure
     * This ensures failed jobs are counted in progress to prevent stuck imports
     */
    public function failed(\Exception $exception = null) {
        // Check if this chunk was already marked as successfully completed
        // This handles the case where failed() is called after success
        $settings = get_option('square-woo-sync_settings', []);
        $progress = $settings['inventory']['importProgress'] ?? [];
        $completed_chunks = $progress['completed_chunks'] ?? [];

        $chunk_was_successful = false;
        foreach ($completed_chunks as $completed_chunk) {
            if (is_array($completed_chunk)) {
                if ($completed_chunk['index'] === $this->chunk_index && $completed_chunk['status'] === 'completed') {
                    $chunk_was_successful = true;
                    break;
                }
            } elseif ($completed_chunk === $this->chunk_index) {
                $chunk_was_successful = true;
                break;
            }
        }

        if ($chunk_was_successful) {
            // Chunk already completed successfully - this is a spurious failure call
            // Log as info, not error, to avoid alarming users
            DebugLogger::log('IMPORT', 'Chunk marked as failed but was already completed successfully (ignoring)', [
                'chunk_index' => $this->chunk_index,
                'total_chunks' => $this->total_chunks,
                'products_in_chunk' => count($this->productItems)
            ], 'info');
            return; // Don't double-count or log errors
        }

        // This is a genuine failure
        DebugLogger::log('IMPORT', 'Product import chunk permanently failed', [
            'chunk_index' => $this->chunk_index,
            'total_chunks' => $this->total_chunks,
            'products_in_chunk' => count($this->productItems),
            'exception' => $exception ? $exception->getMessage() : 'Unknown error'
        ], 'error');

        // Update progress to count these products as failed
        // This ensures the import can complete even with failed chunks
        $this->updateProgress('failed', count($this->productItems), [
            'imported' => 0,
            'failed' => count($this->productItems),
            'skipped' => 0
        ]);

        Logger::log('error', sprintf('Chunk %d permanently failed after max retries',
            $this->chunk_index + 1), [
            'chunk_index' => $this->chunk_index + 1,
            'total_chunks' => $this->total_chunks,
            'products_affected' => count($this->productItems),
            'error' => $exception ? $exception->getMessage() : 'Max attempts exceeded'
        ]);
    }

    /**
     * Determine if an error is retryable
     *
     * @param string $error
     * @return bool
     */
    private function is_retryable_error($error) {
        $retryable_patterns = [
            'timeout',
            'connection',
            'network',
            'temporary',
            'rate limit',
            'server error',
            '5xx'
        ];

        $error_lower = strtolower($error);
        foreach ($retryable_patterns as $pattern) {
            if (strpos($error_lower, $pattern) !== false) {
                return true;
            }
        }

        return false;
    }
}