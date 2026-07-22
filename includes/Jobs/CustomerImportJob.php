<?php

namespace Pixeldev\SquareWooSync\Jobs;

use Pixeldev\SquareWooSync\Logger\DebugLogger;
use Pixeldev\SquareWooSync\REST\CustomersController;

/**
 * Job class for processing customer imports in batches
 */
class CustomerImportJob extends AbstractJob {
    
    /**
     * @var array Customer IDs to import
     */
    protected $customerIds;
    
    /**
     * @var array Import configuration
     */
    protected $importData;
    
    /**
     * @var int Current chunk index
     */
    protected $chunk_index;
    
    /**
     * @var int Total number of chunks
     */
    protected $total_chunks;
    
    /**
     * Constructor
     *
     * @param array $customerIds Customer IDs to import in this batch
     * @param array $importData Import configuration
     * @param int $chunk_index Current chunk index
     * @param int $total_chunks Total number of chunks
     */
    public function __construct($customerIds, $importData = [], $chunk_index = 0, $total_chunks = 1) {
        $this->customerIds = $customerIds;
        $this->importData = $importData;
        $this->chunk_index = $chunk_index;
        $this->total_chunks = $total_chunks;
    }
    
    /**
     * Handle the job
     *
     * @return void
     */
    public function handle() {
        DebugLogger::log('IMPORT', "=== CUSTOMER IMPORT JOB STARTED ===", [
            'chunk_index' => $this->chunk_index,
            'customer_count' => count($this->customerIds),
            'import_options' => $this->importData
        ], 'info');
        
        // Check if import was stopped
        $state = CustomersController::get_import_state();
        if (empty($state['isImporting'])) {
            DebugLogger::log('IMPORT', 'Customer import was stopped by user', [], 'info');
            return;
        }
        
        // Update progress to indicate this chunk is processing
        $this->updateProgress('processing', 0);
        
        try {
            // Process customers using the existing logic.
            // match_customers() scans the entire WP user base, so only run it
            // on the first chunk (once per import) instead of on every chunk.
            $controller = new CustomersController();
            $run_match = ($this->chunk_index === 0);
            $result = $controller->process_customers($this->customerIds, $this->importData, $run_match);
            
            // Extract results
            $successNames = $result['success'] ?? [];
            $failures = $result['failed'] ?? [];
            
            $imported = count($successNames);
            $failed = count($failures);
            
            // Update progress with results
            $progress_results = [];
            
            // Add success entries
            foreach ($successNames as $name) {
                $progress_results[] = [
                    'status' => 'success',
                    'message' => "Synced customer: {$name}"
                ];
            }
            
            // Add failure entries
            foreach ($failures as $failure) {
                $error_msg = is_wp_error($failure) ? $failure->get_error_message() : (string)$failure;
                $progress_results[] = [
                    'status' => 'failed',
                    'message' => "Failed: {$error_msg}"
                ];
            }
            
            // Update chunk completion progress
            $this->updateProgress('completed', count($this->customerIds), [
                'imported' => $imported,
                'failed' => $failed,
                'results' => $progress_results
            ]);
            
            DebugLogger::log('IMPORT', "=== CUSTOMER IMPORT CHUNK COMPLETED ===", [
                'chunk_index' => $this->chunk_index,
                'imported' => $imported,
                'failed' => $failed
            ], 'success');
            
        } catch (\Exception $e) {
            DebugLogger::log('IMPORT', 'Customer import chunk failed', [
                'chunk_index' => $this->chunk_index,
                'error' => $e->getMessage()
            ], 'error');
            
            // Update progress as failed
            $this->updateProgress('failed', 0, [
                'error' => $e->getMessage()
            ]);
            
            // Check if this is a retryable error
            if ($this->is_retryable_error($e->getMessage())) {
                $this->release();
            }
        }
    }
    
    /**
     * Update import progress
     *
     * @param string $status
     * @param int $processed_in_chunk
     * @param array $stats Additional statistics
     */
    private function updateProgress($status, $processed_in_chunk = 0, $stats = []) {
        $state = CustomersController::get_import_state();
        $progress = &$state['progress'];

        // Update processed count
        $progress['processed'] = ($progress['processed'] ?? 0) + $processed_in_chunk;

        // Update stats if provided
        if (isset($stats['imported'])) {
            $progress['imported'] = ($progress['imported'] ?? 0) + $stats['imported'];
        }
        if (isset($stats['failed'])) {
            $progress['failed'] = ($progress['failed'] ?? 0) + $stats['failed'];
        }
        if (isset($stats['results']) && is_array($stats['results'])) {
            foreach ($stats['results'] as $result) {
                $progress['results'][] = $result;
            }
        }
        if (isset($stats['error'])) {
            $progress['error'] = $stats['error'];
        }

        // Check if all chunks are done
        if ($this->chunk_index >= ($this->total_chunks - 1) && $status === 'completed') {
            $progress['finished'] = true;
            $progress['finished_at'] = current_time('mysql');
            $state['isImporting'] = false;
        }

        // Save progress (capped + non-autoloaded inside the helper)
        CustomersController::save_import_state($state);
    }
    
    /**
     * Check if error is retryable
     *
     * @param string $error_message
     * @return bool
     */
    private function is_retryable_error($error_message) {
        $retryable_patterns = [
            'timeout',
            'connection',
            'temporary',
            'rate limit',
            'too many requests'
        ];
        
        $lower_message = strtolower($error_message);
        foreach ($retryable_patterns as $pattern) {
            if (strpos($lower_message, $pattern) !== false) {
                return true;
            }
        }
        
        return false;
    }
}