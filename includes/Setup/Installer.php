<?php

namespace Pixeldev\SquareWooSync\Setup;

use Pixeldev\SquareWooSync\Common\Keys;
use Pixeldev\SquareWooSync\Database\ImportJobsTable;

/**
 * Class Installer.
 *
 * Install necessary database tables and options for the plugin.
 */
class Installer
{

  /**
   * Run the installer.
   *
   * @since 0.0.1
   *
   * @return void
   */
  public function run(): void
  {
    // Update the installed version.
    $this->add_version();

    // Create plugin settings
    $this->set_settings();

    // Register and create tables.
    $this->create_tables();

    // Ensure the import jobs table exists for background imports.
    if (class_exists(ImportJobsTable::class) && method_exists(ImportJobsTable::class, 'ensure_table_exists')) {
      ImportJobsTable::ensure_table_exists();
    }
  }

  /**
   * Run a cleanup routine to remove leftover WP-Cron events on plugin update.
   */
  public function cleanup_cron()
  {
    // 1) Check if we've already done this for the current plugin version.
    $current_version = SQUAREWOOSYNC_VERSION;
    $saved_version   = get_option('sws_version');

    // If versions match, no need to run again
    if ($saved_version === $current_version) {
      return;
    }

    wp_clear_scheduled_hook('sws_sync_inventory_after_product_sold_event');

    while ( $timestamp = wp_next_scheduled('sws_sync_inventory_after_product_sold_event') ) {
        wp_unschedule_event($timestamp, 'sws_sync_inventory_after_product_sold_event');
    }

    wp_clear_scheduled_hook('sws_sync_order_after_product_sold_event');

    while ( $timestamp = wp_next_scheduled('sws_sync_order_after_product_sold_event') ) {
        wp_unschedule_event($timestamp, 'sws_sync_order_after_product_sold_event');
    }

    // 4) Update plugin version so we don't run again until next upgrade
    update_option('sws_version', $current_version);
  }

  /**
   * Get Plugin Settings
   *
   * @since 0.0.1
   * 
   * @return void
   */
  private function set_settings(): void
  {
    $settings = get_option('square-woo-sync_settings', []);
    if (!$settings) {
      update_option('square-woo-sync_settings', array(
        'environment' => 'live',
        "location" => "",
        "modifierSyncing" => false,
        "squareAuto" => array(
          "isActive" => false,
          "stock" => true,
          "sku" => true,
          "title" => true,
          "description" => true,
          "images" => true,
          "category" => true,
          "price" => true,
        ),
        "wooAuto" =>  array(
          "autoCreateProduct" => false,
          "isActive" => false,
          "stock" => false,
          "title" => false,
          "sku" => false,
          "description" => false,
          "images" => false,
          "category" => false,
          "price" => false,
        ),
        'orders' => [
          'enabled' => false,
          'stage' => 'processing',
          'transactions' =>  false,
          'pickupMethod' =>  'local_pickup',
          'statusSync' => false,
          'orderImport' => false,
          'orderImportAllLocations' => false
        ],
        'cron' => [
          'enabled' => false,
          'source' => 'square',
          'schedule' => 'hourly',
          'batches' => 30,
          'data_to_import' => [
            'stock' => false,
            'sku' => false,
            'title' => false,
            'description' => false,
            'images' => false,
            'category' => false,
            'price' => false
          ]
        ],
        'customers' => [
          'isFetching' => 0,
          'roleMappings' => [],
          'filters' => ['group' => 0, 'segment' => 0],
          'auto' => [
            'squareWoo' => [
              'is_active' =>  false,
              'first_name' => false,
              'last_name' => false,
              'phone' => false,
              'role' => false,
              'address' => false,
            ],
            'wooSquare' => [
              'is_active' => false,
              'first_name' => false,
              'last_name' => false,
              'phone' => false,
              'role' => false,
              'address' => false,
            ]
          ]
        ],
        'exportStatus' => 0,
        'exportResults' => null,
        'exportSynced' => 1,
      ));
    }
  }


  /**
   * Create necessary database tables.
   *
   * @since 0.0.1
   *
   * @return void
   */
  private function create_tables(): void
  {
    global $wpdb;

    // Always use utf8mb4 - mismatched charset/collation (e.g. latin1 + utf8mb4_unicode_ci) causes CREATE TABLE to fail
    $charset = 'utf8mb4';
    $collate = 'utf8mb4_unicode_ci';

    // Table for sync logs
    $sync_logs_table_name = $wpdb->prefix . 'square_woo_sync_logs';
    $safe_sync_logs_table_name = esc_sql($sync_logs_table_name);

    if ($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $wpdb->esc_like($safe_sync_logs_table_name))) != $safe_sync_logs_table_name) {
      $sql = "CREATE TABLE IF NOT EXISTS `$safe_sync_logs_table_name` (
            id INT NOT NULL AUTO_INCREMENT,
            timestamp DATETIME NOT NULL,
            log_level VARCHAR(255) NOT NULL,
            message TEXT NOT NULL,
            context TEXT,
            PRIMARY KEY (id)
        ) DEFAULT CHARACTER SET $charset COLLATE $collate;";

      require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
      dbDelta($sql);
    }

    // Table for Square inventory
    $inventory_table_name = $wpdb->prefix . 'square_inventory';
    $safe_inventory_table_name = esc_sql($inventory_table_name);

    if ($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $wpdb->esc_like($safe_inventory_table_name))) != $safe_inventory_table_name) {
      $sql = "CREATE TABLE $safe_inventory_table_name (
        id INT NOT NULL AUTO_INCREMENT,
        product_id VARCHAR(255) NOT NULL,
        product_data JSON NOT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY (product_id)
    ) DEFAULT CHARACTER SET $charset COLLATE $collate;";

      require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
      dbDelta($sql);
    }

    $customers_table_name = $wpdb->prefix . 'square_woo_customers';
    $safe_customers_table_name = esc_sql($customers_table_name);

    // Check if the table exists
    $table_exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $wpdb->esc_like($safe_customers_table_name))) === $safe_customers_table_name;

    if (!$table_exists) {
      // Create the table if it does not exist
      $sql = "CREATE TABLE `$customers_table_name` (
                id INT NOT NULL AUTO_INCREMENT,
                first_name VARCHAR(255),
                last_name VARCHAR(255),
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
            ) DEFAULT CHARACTER SET $charset COLLATE $collate;";

      require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
      dbDelta($sql);
    } else {
      // Migration: Add phone column and make email nullable for existing tables
      $this->migrate_customers_table_for_phone_matching($customers_table_name);
      // Migration: Add indexes for performance
      $this->add_customers_table_indexes($customers_table_name);
    }
  }

  /**
   * Migrate customers table to support phone-based matching.
   * Adds phone column and makes email nullable.
   *
   * @param string $table_name The customers table name.
   * @return void
   */
  private function migrate_customers_table_for_phone_matching($table_name)
  {
    global $wpdb;

    // Check if phone column exists
    $phone_column_exists = $wpdb->get_var($wpdb->prepare(
      "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'phone'",
      DB_NAME,
      $table_name
    ));

    if (!$phone_column_exists) {
      // Add phone column
      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
      $wpdb->query("ALTER TABLE `$table_name` ADD COLUMN phone VARCHAR(20) DEFAULT NULL AFTER email");
    }

    // Make email nullable if it's currently NOT NULL
    $email_nullable = $wpdb->get_var($wpdb->prepare(
      "SELECT IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'email'",
      DB_NAME,
      $table_name
    ));

    if ($email_nullable === 'NO') {
      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
      $wpdb->query("ALTER TABLE `$table_name` MODIFY COLUMN email VARCHAR(100) DEFAULT NULL");
    }
  }

  /**
   * Add performance indexes to customers table.
   * These indexes significantly improve fetch and import operations.
   *
   * @param string $table_name The customers table name.
   * @return void
   */
  private function add_customers_table_indexes($table_name)
  {
    global $wpdb;

    // Get existing indexes
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    $existing_indexes = $wpdb->get_results("SHOW INDEX FROM `$table_name`", ARRAY_A);
    $index_names = array_column($existing_indexes, 'Key_name');

    // Add UNIQUE index on square_customer_id (most critical - used in every fetch)
    if (!in_array('idx_square_customer_id', $index_names)) {
      // First, clean up data to allow UNIQUE index:
      // 1. Convert empty strings to NULL (Woo-only customers don't have Square IDs)
      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
      $wpdb->query("UPDATE `$table_name` SET square_customer_id = NULL WHERE square_customer_id = ''");

      // 2. Remove duplicate square_customer_id entries (keep the one with loyalty, or lowest ID)
      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
      $wpdb->query("
        DELETE t1 FROM `$table_name` t1
        INNER JOIN `$table_name` t2
        WHERE t1.square_customer_id = t2.square_customer_id
          AND t1.square_customer_id IS NOT NULL
          AND (t1.has_loyalty < t2.has_loyalty OR (t1.has_loyalty = t2.has_loyalty AND t1.id > t2.id))
      ");

      // Now add the UNIQUE index
      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
      $wpdb->query("ALTER TABLE `$table_name` ADD UNIQUE KEY idx_square_customer_id (square_customer_id)");
    }

    // Add index on email (used for matching customers)
    if (!in_array('idx_email', $index_names)) {
      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
      $wpdb->query("ALTER TABLE `$table_name` ADD KEY idx_email (email)");
    }

    // Add index on phone (used for phone-based matching)
    if (!in_array('idx_phone', $index_names)) {
      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
      $wpdb->query("ALTER TABLE `$table_name` ADD KEY idx_phone (phone)");
    }

    // Add composite index on source + status (used in filtering queries)
    if (!in_array('idx_source_status', $index_names)) {
      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
      $wpdb->query("ALTER TABLE `$table_name` ADD KEY idx_source_status (source, status)");
    }
  }


  /**
   * Update plugin version and installation time options.
   *
   * @since 0.0.1
   *
   * @return void
   */
  public function add_version(): void
  {
    $installed = get_option(Keys::SQUAREWOOSYNC_INSTALLED);

    if (!$installed) {
      update_option(Keys::SQUAREWOOSYNC_INSTALLED, time());
    }

    update_option(Keys::SQUAREWOOSYNC_VERSION, SQUAREWOOSYNC_VERSION);
  }
}
