<?php

namespace Pixeldev\SquareWooSync\Setup;

use Pixeldev\SquareWooSync\Common\Keys;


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
        if (get_option('square-woo-sync_settings') === false) { // Check if option does not exist.
            update_option('square-woo-sync_settings', [
                "location" => "",
                "squareAuto" => [
                    "isActive" => false,
                    "stock" => true,
                    "sku" => true,
                    "title" => true,
                    "description" => true,
                    "images" => true,
                    "category" => true,
                    "price" => true,
                ],
                "wooAuto" =>  [
                    "isActive" => false,
                    "stock" => false,
                    "title" => false,
                    "sku" => false,
                    "description" => false,
                    "images" => false,
                    "category" => false,
                    "price" => false,
                ],
            ]);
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
        $table_name = $wpdb->prefix . 'square_woo_sync_logs';
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE IF NOT EXISTS `$table_name` (
            id INT(11) NOT NULL AUTO_INCREMENT,
            timestamp DATETIME NOT NULL,
            log_level VARCHAR(255) NOT NULL,
            message TEXT NOT NULL,
            context TEXT,
            PRIMARY KEY  (id)
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);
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
