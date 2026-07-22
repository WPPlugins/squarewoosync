<?php

namespace Pixeldev\SquareWooSync\Logger;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Debug Logger for immediate file-based logging
 * 
 * Writes logs directly to a debug.log file for real-time debugging
 * Especially useful for tracking queue processing issues
 * 
 * @since 3.0.0
 */
class DebugLogger {
    
    /**
     * Log file path
     */
    private static $log_file;
    
    /**
     * Whether debug logging is enabled
     * Only enable in debug mode to avoid performance issues on production
     */
    private static $enabled = null;

    /**
     * Check if logging is enabled
     */
    private static function isEnabled() {
        if (self::$enabled === null) {
            // Only enable if WP_DEBUG is true OR explicitly enabled via filter
            self::$enabled = (defined('WP_DEBUG') && WP_DEBUG) || apply_filters('squarewoosync_debug_logging_enabled', false);
        }
        return self::$enabled;
    }

    /**
     * Maximum log file size in bytes (default: 5MB)
     */
    private static $max_file_size = 5242880; // 5MB

    /**
     * Initialize the debug logger
     */
    public static function init() {
        // Use plugin root directory instead of wp-content
        self::$log_file = dirname(dirname(__DIR__)) . '/square-woo-sync-debug.log';

        // Create log file if it doesn't exist
        if (!file_exists(self::$log_file)) {
            @touch(self::$log_file);
        }

        // Check file size and rotate if needed
        self::rotate_if_needed();
    }

    /**
     * Rotate log file if it exceeds max size
     */
    private static function rotate_if_needed() {
        if (!file_exists(self::$log_file)) {
            return;
        }

        $file_size = @filesize(self::$log_file);

        if ($file_size && $file_size > self::$max_file_size) {
            // Keep last 1000 lines when rotating
            $lines = @file(self::$log_file);
            if ($lines && count($lines) > 1000) {
                $lines = array_slice($lines, -1000);
                @file_put_contents(self::$log_file, implode('', $lines), LOCK_EX);

                // Add rotation notice
                $notice = sprintf(
                    "[%s] ℹ [SYSTEM] INFO: Log rotated - kept last 1000 lines (previous size: %.2fMB)" . PHP_EOL,
                    date('Y-m-d H:i:s'),
                    $file_size / 1024 / 1024
                );
                @file_put_contents(self::$log_file, $notice, FILE_APPEND | LOCK_EX);
            }
        }
    }
    
    /**
     * Log a debug message with full context
     * 
     * @param string $category Category/prefix for the log entry (QUEUE, IMPORT, ERROR, etc.)
     * @param string $message The log message
     * @param array $context Additional context data
     * @param string $level Log level (info, error, warning, success)
     */
    public static function log($category, $message, $context = [], $level = 'info') {
        if (!self::isEnabled()) {
            return;
        }
        
        if (!self::$log_file) {
            self::init();
        }
        
        // Format timestamp
        $timestamp = date('Y-m-d H:i:s');
        $microtime = microtime(true);
        $milliseconds = sprintf("%03d", ($microtime - floor($microtime)) * 1000);
        
        // Get memory usage
        $memory = round(memory_get_usage() / 1024 / 1024, 2) . 'MB';
        $peak_memory = round(memory_get_peak_usage() / 1024 / 1024, 2) . 'MB';
        
        // Format level indicator
        $level_indicators = [
            'error'   => '✗',
            'warning' => '⚠',
            'success' => '✓',
            'debug'   => '⚙',
        ];
        $level_indicator = isset($level_indicators[$level]) ? $level_indicators[$level] : 'ℹ';
        
        // Build the log entry
        $log_entry = sprintf(
            "[%s.%s] %s [%s] %s: %s",
            $timestamp,
            $milliseconds,
            $level_indicator,
            strtoupper($category),
            strtoupper($level),
            $message
        );
        
        // Add context if provided
        if (!empty($context)) {
            $log_entry .= " | Context: " . json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        
        // Add system info for important events
        if (in_array($level, ['error', 'warning'])) {
            $log_entry .= sprintf(" | Memory: %s (Peak: %s)", $memory, $peak_memory);
        }
        
        $log_entry .= PHP_EOL;
        
        // Write to file
        @file_put_contents(self::$log_file, $log_entry, FILE_APPEND | LOCK_EX);
        
        // Also write to error log for critical errors
        if ($level === 'error') {
            error_log("Square Woo Sync - " . $log_entry);
        }
    }
    
    /**
     * Clear the debug log
     */
    public static function clear() {
        if (self::$log_file && file_exists(self::$log_file)) {
            @file_put_contents(self::$log_file, '');
            self::log('SYSTEM', 'Debug log cleared', [], 'info');
        }
    }
    
    /**
     * Get the log file path
     * 
     * @return string
     */
    public static function get_log_path() {
        if (!self::$log_file) {
            self::init();
        }
        return self::$log_file;
    }
    
    /**
     * Log queue dispatch event
     */
    public static function logQueueDispatch($process_name, $items_count, $job_id = null) {
        $context = [
            'process' => $process_name,
            'items_count' => $items_count
        ];
        
        if ($job_id) {
            $context['job_id'] = $job_id;
        }
        
        self::log('QUEUE', "Dispatching {$items_count} items to {$process_name} queue", $context, 'info');
    }
    
    /**
     * Log task processing start
     */
    public static function logTaskStart($process_name, $task_data) {
        $context = [
            'process' => $process_name
        ];
        
        if (is_array($task_data)) {
            if (isset($task_data['job_id'])) $context['job_id'] = $task_data['job_id'];
            if (isset($task_data['chunk_index'])) $context['chunk'] = $task_data['chunk_index'] + 1;
            if (isset($task_data['total_chunks'])) $context['total_chunks'] = $task_data['total_chunks'];
            if (isset($task_data['order_ids']) && is_array($task_data['order_ids'])) {
                $context['orders_count'] = count($task_data['order_ids']);
                $context['order_ids'] = array_slice($task_data['order_ids'], 0, 5); // First 5 IDs
            }
        }
        
        self::log('TASK', "Starting task processing for {$process_name}", $context, 'info');
    }
    
    /**
     * Log task processing completion
     */
    public static function logTaskComplete($process_name, $success = true, $details = []) {
        $level = $success ? 'success' : 'error';
        $message = $success ? "Task completed successfully" : "Task failed";
        
        self::log('TASK', "{$message} for {$process_name}", $details, $level);
    }
    
    /**
     * Log import progress
     */
    public static function logImportProgress($job_id, $processed, $imported, $failed, $total) {
        $percentage = $total > 0 ? round(($processed / $total) * 100, 2) : 0;
        
        self::log('IMPORT', "Progress: {$processed}/{$total} ({$percentage}%)", [
            'job_id' => $job_id,
            'imported' => $imported,
            'failed' => $failed,
            'remaining' => $total - $processed
        ], 'info');
    }
    
    /**
     * Log queue status check
     */
    public static function logQueueStatus($queue_depth, $processing_queues = [], $idle_queues = []) {
        self::log('QUEUE', "Queue status check", [
            'total_depth' => $queue_depth,
            'processing' => $processing_queues,
            'idle' => $idle_queues
        ], 'debug');
    }
    
    /**
     * Enable/disable debug logging
     * This overrides the automatic WP_DEBUG detection
     */
    public static function setEnabled($enabled) {
        self::$enabled = (bool) $enabled;
    }

    /**
     * Check if debug logging is currently enabled
     */
    public static function isLoggingEnabled() {
        return self::isEnabled();
    }

    /**
     * Set maximum log file size in MB
     *
     * @param int $size_in_mb Maximum file size in megabytes
     */
    public static function setMaxFileSize($size_in_mb) {
        self::$max_file_size = $size_in_mb * 1024 * 1024;
    }

    /**
     * Get current log file size in MB
     *
     * @return float File size in MB
     */
    public static function getFileSize() {
        if (!self::$log_file) {
            self::init();
        }

        if (file_exists(self::$log_file)) {
            return round(filesize(self::$log_file) / 1024 / 1024, 2);
        }

        return 0;
    }
}