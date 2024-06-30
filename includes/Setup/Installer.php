<?php

namespace Pixeldev\SquareWooSync\Setup;

use Pixeldev\SquareWooSync\Common\Keys;
use Pixeldev\SquareWooSync\Cron\CronManager;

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
                "location" => "",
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
        $charset_collate = $wpdb->get_charset_collate();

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
        ) $charset_collate;";

            require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
            dbDelta($sql);
        }

        // Table for Square inventory
        $inventory_table_name = $wpdb->prefix . 'square_inventory';
        $safe_inventory_table_name = esc_sql($inventory_table_name);

        if ($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $wpdb->esc_like($safe_inventory_table_name))) != $safe_inventory_table_name) {
            $sql = "CREATE TABLE IF NOT EXISTS `$safe_inventory_table_name` (
            id INT NOT NULL AUTO_INCREMENT,
            product_id VARCHAR(255) NOT NULL,
            product_data LONGTEXT NOT NULL,
            PRIMARY KEY (id)
        ) $charset_collate;";

            require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
            dbDelta($sql);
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
