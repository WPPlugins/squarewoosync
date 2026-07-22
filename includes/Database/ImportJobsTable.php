<?php

namespace Pixeldev\SquareWooSync\Database;

if (!defined('ABSPATH')) {
  exit; // Exit if accessed directly
}

/**
 * Import Jobs Database Table Manager
 * 
 * Handles the creation and management of the import jobs table
 * for reliable progress tracking.
 */
class ImportJobsTable
{
  /**
   * Table name without prefix
   */
  const TABLE_NAME = 'square_import_jobs';

  /**
   * Get the full table name with WordPress prefix
   */
  public static function get_table_name()
  {
    global $wpdb;
    return $wpdb->prefix . self::TABLE_NAME;
  }

  /**
   * Create the import jobs table
   */
  public static function create_table()
  {
    global $wpdb;

    $table_name = self::get_table_name();

    // Always use utf8mb4 - mismatched charset/collation (e.g. latin1 + utf8mb4_unicode_ci) causes CREATE TABLE to fail
    $charset = 'utf8mb4';
    $collate = 'utf8mb4_unicode_ci';

    $sql = "CREATE TABLE $table_name (
      id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
      job_id varchar(50) NOT NULL,
      type enum('orders', 'products') NOT NULL DEFAULT 'orders',
      status enum('pending', 'running', 'completed', 'failed', 'cancelled') NOT NULL DEFAULT 'pending',
      total_items int(11) NOT NULL DEFAULT 0,
      processed_items int(11) NOT NULL DEFAULT 0,
      successful_items int(11) NOT NULL DEFAULT 0,
      failed_items int(11) NOT NULL DEFAULT 0,
      progress_data longtext,
      error_message text,
      created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
      started_at datetime NULL,
      completed_at datetime NULL,
      last_activity datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (id),
      UNIQUE KEY job_id (job_id),
      KEY status (status),
      KEY type (type),
      KEY created_at (created_at),
      KEY last_activity (last_activity)
    ) DEFAULT CHARACTER SET $charset COLLATE $collate;";

    require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
    dbDelta($sql);

    // Check if table was created successfully
    if ($wpdb->get_var("SHOW TABLES LIKE '$table_name'") != $table_name) {
      error_log("Failed to create table: $table_name");
      return false;
    }

    return true;
  }

  /**
   * Drop the import jobs table
   */
  public static function drop_table()
  {
    global $wpdb;
    $table_name = self::get_table_name();
    $wpdb->query("DROP TABLE IF EXISTS $table_name");
  }

  /**
   * Check if the table exists
   */
  public static function table_exists()
  {
    global $wpdb;
    $table_name = self::get_table_name();
    return $wpdb->get_var("SHOW TABLES LIKE '$table_name'") == $table_name;
  }

  /**
   * Ensure table exists, create if it doesn't
   */
  public static function ensure_table_exists()
  {
    if (!self::table_exists()) {
      return self::create_table();
    }
    return true;
  }
}