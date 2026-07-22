<?php

namespace Pixeldev\SquareWooSync\Jobs;

use Pixeldev\SquareWooSync\Logger\DebugLogger;
use Pixeldev\SquareWooSync\REST\CustomersController;

/**
 * Job class for fetching customers from Square in the background
 */
class CustomerFetchJob extends AbstractJob {

    /**
     * @var bool Whether to force a fresh fetch (truncate table)
     */
    protected $force;

    /**
     * Constructor
     *
     * @param bool $force Whether to force a fresh fetch
     */
    public function __construct($force = false) {
        $this->force = $force;
    }

    /**
     * Handle the job
     *
     * @return void
     */
    public function handle() {
        DebugLogger::log('CUSTOMER_FETCH', "=== CUSTOMER FETCH JOB STARTED ===", [
            'force' => $this->force
        ], 'info');

        try {
            // Ensure table schema is correct before processing
            $this->ensure_table_schema();

            // Update status to processing
            $this->update_fetch_status([
                'state' => 'processing',
                'message' => 'Fetching customers from Square...',
                'progress' => 0,
            ]);

            // If force, truncate the table
            if ($this->force) {
                $this->clear_customers_table();
            }

            // Execute the fetch
            $this->update_fetch_status(['message' => 'Fetching customers from Square...', 'progress' => 25]);
            DebugLogger::log('CUSTOMER_FETCH', 'Starting fetch_and_store_square_customers', [], 'info');

            $controller = new CustomersController();
            $controller->fetch_and_store_square_customers();

            DebugLogger::log('CUSTOMER_FETCH', 'Completed fetch_and_store_square_customers', [], 'info');

            $this->update_fetch_status(['message' => 'Processing WordPress users...', 'progress' => 60]);
            DebugLogger::log('CUSTOMER_FETCH', 'Starting process_wp_users', [], 'info');

            $controller->process_wp_users();

            DebugLogger::log('CUSTOMER_FETCH', 'Completed process_wp_users', [], 'info');

            // Mark as completed
            $this->update_fetch_status([
                'state' => 'completed',
                'message' => 'Customer fetch completed successfully',
                'progress' => 100,
            ]);

            DebugLogger::log('CUSTOMER_FETCH', "=== CUSTOMER FETCH JOB COMPLETED ===", [], 'success');

        } catch (\Throwable $e) {
            DebugLogger::log('CUSTOMER_FETCH', "Customer fetch job failed: " . $e->getMessage(), [
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString()
            ], 'error');

            // Also log to PHP error log for visibility
            error_log('[CustomerFetchJob] FAILED: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            error_log('[CustomerFetchJob] Trace: ' . $e->getTraceAsString());

            // Mark as failed
            $this->update_fetch_status([
                'state' => 'failed',
                'message' => 'Fetch failed: ' . $e->getMessage(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Update fetch status
     */
    private function update_fetch_status($updates) {
        $status = get_option('sws_customer_fetch_status', []);
        $status = array_merge($status, $updates);
        $status['last_update'] = time();

        if (in_array($status['state'] ?? '', ['completed', 'failed']) && !isset($updates['completed_at'])) {
            $status['completed_at'] = time();
        }

        update_option('sws_customer_fetch_status', $status);
    }

    /**
     * Clear the customers table, handling potential corruption.
     * Falls back to DROP + recreate if TRUNCATE fails.
     */
    private function clear_customers_table() {
        global $wpdb;
        $table_name = $wpdb->prefix . 'square_woo_customers';

        // Try TRUNCATE first (fastest)
        $wpdb->suppress_errors(true);
        $result = $wpdb->query("TRUNCATE TABLE `{$table_name}`");
        $wpdb->suppress_errors(false);

        if ($result !== false) {
            DebugLogger::log('CUSTOMER_FETCH', 'Customer table truncated', [], 'info');
            return;
        }

        // TRUNCATE failed - likely corrupted tablespace, try DROP + recreate
        DebugLogger::log('CUSTOMER_FETCH', 'TRUNCATE failed, attempting DROP + recreate', [
            'error' => $wpdb->last_error
        ], 'warning');

        // Drop the corrupted table
        $wpdb->suppress_errors(true);
        $wpdb->query("DROP TABLE IF EXISTS `{$table_name}`");
        $wpdb->suppress_errors(false);

        // Recreate the table with proper schema
        $this->recreate_customers_table();

        DebugLogger::log('CUSTOMER_FETCH', 'Customer table recreated successfully', [], 'info');
    }

    /**
     * Recreate the customers table with the correct schema.
     */
    private function recreate_customers_table() {
        global $wpdb;
        $table_name = $wpdb->prefix . 'square_woo_customers';

        // Always use utf8mb4 - mismatched charset/collation (e.g. latin1 + utf8mb4_unicode_ci) causes CREATE TABLE to fail
        $charset = 'utf8mb4';
        $collate = 'utf8mb4_unicode_ci';

        $sql = "CREATE TABLE `{$table_name}` (
            id INT NOT NULL AUTO_INCREMENT,
            first_name VARCHAR(255) DEFAULT '',
            last_name VARCHAR(255) DEFAULT '',
            email VARCHAR(100) DEFAULT NULL,
            phone VARCHAR(20) DEFAULT NULL,
            source VARCHAR(50) NOT NULL,
            group_ids VARCHAR(100) DEFAULT 'N/A',
            group_names VARCHAR(255) DEFAULT 'N/A',
            role VARCHAR(100) DEFAULT 'N/A',
            status BOOLEAN DEFAULT 0,
            square_customer_id VARCHAR(255),
            has_loyalty TINYINT(1) NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY idx_square_customer_id (square_customer_id),
            KEY idx_email (email),
            KEY idx_phone (phone),
            KEY idx_source_status (source, status)
        ) DEFAULT CHARACTER SET {$charset} COLLATE {$collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    /**
     * Ensure the customers table has the correct schema.
     * This adds the phone column and makes email nullable if needed.
     */
    private function ensure_table_schema() {
        global $wpdb;
        $table_name = $wpdb->prefix . 'square_woo_customers';

        // Check if table exists
        $table_exists = $wpdb->get_var($wpdb->prepare(
            "SHOW TABLES LIKE %s",
            $table_name
        ));

        if (!$table_exists) {
            // Table doesn't exist, it will be created by the controller
            return;
        }

        // Check for phone column
        $phone_col = $wpdb->get_var($wpdb->prepare(
            "SHOW COLUMNS FROM `{$table_name}` LIKE %s",
            'phone'
        ));

        if (!$phone_col) {
            $wpdb->query(
                "ALTER TABLE `{$table_name}`
                 ADD COLUMN `phone` VARCHAR(20) DEFAULT NULL AFTER `email`"
            );
            DebugLogger::log('CUSTOMER_FETCH', 'Added phone column to customers table', [], 'info');
        }

        // Make email nullable if it's currently NOT NULL
        $email_nullable = $wpdb->get_var($wpdb->prepare(
            "SELECT IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'email'",
            DB_NAME,
            $table_name
        ));

        if ($email_nullable === 'NO') {
            $wpdb->query("ALTER TABLE `{$table_name}` MODIFY COLUMN `email` VARCHAR(100) DEFAULT NULL");
            DebugLogger::log('CUSTOMER_FETCH', 'Made email column nullable in customers table', [], 'info');
        }

        // Add performance indexes if missing
        $this->add_performance_indexes($table_name);
    }

    /**
     * Add performance indexes to the customers table.
     *
     * @param string $table_name The table name.
     */
    private function add_performance_indexes($table_name)
    {
        global $wpdb;

        $existing_indexes = $wpdb->get_results("SHOW INDEX FROM `{$table_name}`", ARRAY_A);
        $index_names = array_column($existing_indexes, 'Key_name');

        // Add UNIQUE index on square_customer_id (critical for batch upsert)
        if (!in_array('idx_square_customer_id', $index_names)) {
            // First, clean up data to allow UNIQUE index:
            // 1. Convert empty strings to NULL (Woo-only customers don't have Square IDs)
            $wpdb->query("UPDATE `{$table_name}` SET square_customer_id = NULL WHERE square_customer_id = ''");

            // 2. Remove duplicate square_customer_id entries (keep the one with loyalty, or lowest ID)
            $wpdb->query("
                DELETE t1 FROM `{$table_name}` t1
                INNER JOIN `{$table_name}` t2
                WHERE t1.square_customer_id = t2.square_customer_id
                  AND t1.square_customer_id IS NOT NULL
                  AND (t1.has_loyalty < t2.has_loyalty OR (t1.has_loyalty = t2.has_loyalty AND t1.id > t2.id))
            ");

            // Now add the UNIQUE index
            $wpdb->query("ALTER TABLE `{$table_name}` ADD UNIQUE KEY idx_square_customer_id (square_customer_id)");
            DebugLogger::log('CUSTOMER_FETCH', 'Added idx_square_customer_id index', [], 'info');
        }

        // Add index on email
        if (!in_array('idx_email', $index_names)) {
            $wpdb->query("ALTER TABLE `{$table_name}` ADD KEY idx_email (email)");
            DebugLogger::log('CUSTOMER_FETCH', 'Added idx_email index', [], 'info');
        }

        // Add index on phone
        if (!in_array('idx_phone', $index_names)) {
            $wpdb->query("ALTER TABLE `{$table_name}` ADD KEY idx_phone (phone)");
            DebugLogger::log('CUSTOMER_FETCH', 'Added idx_phone index', [], 'info');
        }

        // Add composite index on source + status
        if (!in_array('idx_source_status', $index_names)) {
            $wpdb->query("ALTER TABLE `{$table_name}` ADD KEY idx_source_status (source, status)");
            DebugLogger::log('CUSTOMER_FETCH', 'Added idx_source_status index', [], 'info');
        }
    }
}
