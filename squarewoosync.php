<?php

/**
 * Plugin Name:     Square Sync for Woocommerce
 * Requires Plugins: woocommerce
 * Plugin URI:      https://squaresyncforwoo.com
 * Description:     Easily Sync your WooCommerce and Square data in real-time with the Square Sync for WooCommerce. Stock, titles, descriptions, orders and more. 
 * Author:          Pixeldev
 * Author URI:      https://pixeldev.com.au
 * Text Domain:     squarewoosync
 * License:         GPLv2 or later
 * License URI:     http://www.gnu.org/licenses/gpl-2.0.html
 * Domain Path:     /languages
 * Version:         2.0.15
 * Requires at least: 5.4
 * Requires PHP:      7.4
 *
 * @package         SquareWooSync
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}



/**
 * SquareWooSync class.
 *
 * @class SquareWooSync The class that holds the entire SquareWooSync plugin
 */
final class SquareWooSync
{
    /**
     * Plugin version.
     *
     * @var string
     */
    const VERSION = '2.0.15';

    /**
     * Plugin slug.
     *
     * @var string
     *
     * @since 0.2.0
     */
    const SLUG = 'squarewoosync';

    /**
     * Holds various class instances.
     *
     * @var array
     *
     * @since 0.2.0
     */
    private $container = [];

    /**
     * Constructor for the JobPlace class.
     *
     * Sets up all the appropriate hooks and actions within our plugin.
     *
     * @since 0.2.0
     */
    private function __construct()
    {
        require_once __DIR__ . '/vendor/autoload.php';


        $this->define_constants();

        register_activation_hook(__FILE__, [$this, 'activate']);
        register_deactivation_hook(__FILE__, [$this, 'deactivate']);

        add_action('wp_loaded', [$this, 'flush_rewrite_rules']);
        add_action('woocommerce_loaded', [$this, 'remove_woocommerce_notice']);

        $this->init_plugin();
    }



    /**
     * Initializes the SquareWooSync() class.
     *
     * Checks for an existing Wp_React_Kit() instance
     * and if it doesn't find one, creates it.
     *
     * @since 0.0.1
     *
     * @return SquareWooSync|bool
     */
    public static function init()
    {
        static $instance = false;

        if (!$instance) {
            $instance = new SquareWooSync();
        }

        return $instance;
    }

    /**
     * Magic getter to bypass referencing plugin.
     *
     * @since 0.0.1
     *
     * @param $prop
     *
     * @return mixed
     */
    public function __get($prop)
    {
        if (array_key_exists($prop, $this->container)) {
            return $this->container[$prop];
        }

        return $this->{$prop};
    }

    /**
     * Magic isset to bypass referencing plugin.
     *
     * @since 0.0.1
     *
     * @param $prop
     *
     * @return mixed
     */
    public function __isset($prop)
    {
        return isset($this->{$prop}) || isset($this->container[$prop]);
    }

    /**
     * Define the constants.
     *
     * @since 0.0.1
     *
     * @return void
     */
    public function define_constants()
    {
        define('SQUAREWOOSYNC_VERSION', self::VERSION);
        define('SQUAREWOOSYNC_SLUG', self::SLUG);
        define('SQUAREWOOSYNC_FILE', __FILE__);
        define('SQUAREWOOSYNC_DIR', __DIR__);
        define('SQUAREWOOSYNC_PATH', dirname(SQUAREWOOSYNC_FILE));
        define('SQUAREWOOSYNC_INCLUDES', SQUAREWOOSYNC_PATH . '/includes');
        define('SQUAREWOOSYNC_TEMPLATE_PATH', SQUAREWOOSYNC_PATH . '/templates');
        define('SQUAREWOOSYNC_URL', plugins_url('', SQUAREWOOSYNC_FILE));
        define('SQUAREWOOSYNC_BUILD', SQUAREWOOSYNC_URL . '/build');
        define('SQUAREWOOSYNC_ASSETS', SQUAREWOOSYNC_URL . '/assets');
    }


    /**
     * Load the plugin after all plugins are loaded.
     *
     * @since 0.0.1
     *
     * @return void
     */
    public function init_plugin()
    {
        if (!class_exists('WooCommerce')) {
            add_action('admin_notices', [$this, 'woocommerce_missing_notice']);
        }

        $this->includes();
        $this->init_hooks();

        /**
         * Fires after the plugin is loaded.
         *
         * @since 0.0.1
         */
        do_action('SQUARE_WOO_SYNC_loaded');
    }

    /**
     * Activating the plugin.
     *
     * @since 0.0.1
     *
     * @return void
     */
    public function activate()
    {
        $this->install();
    }


    /**
     * Placeholder for deactivation function.
     *
     * @since 0.0.1
     *
     * @return void
     */
    public function deactivate()
    {
        //
    }

    /**
     * Notice for Woocommerce not being installed
     *
     * @since 0.0.1
     *
     * @return void
     */
    public function woocommerce_missing_notice()
    {
        echo '<div class="notice notice-error"><p>';
        echo 'SquareWooSync requires WooCommerce to be installed and activated.';
        echo '</p></div>';
    }

    /**
     * Remove Woocommerce Notice if installed
     *
     * @since 0.0.1
     *
     * @return void
     */
    public function remove_woocommerce_notice()
    {
        // Remove the action that adds the admin notice
        remove_action('admin_notices', [$this, 'woocommerce_missing_notice']);
    }


    /**
     * Flush rewrite rules after plugin is activated.
     *
     * Nothing being added here yet.
     *
     * @since 0.0.1
     */
    public function flush_rewrite_rules()
    {
        // fix rewrite rules
    }


    /**
     * Run the installer to create necessary migrations and seeders.
     *
     * @since 0.3.0
     *
     * @return void
     */
    private function install()
    {

        add_filter('woocommerce_payment_gateways', [$this, 'add_payment_gateway']);

        $installer = new \Pixeldev\SquareWooSync\Setup\Installer();
        $installer->run();
    }


    /**
     * Include the required files.
     *
     * @since 0.0.1
     *
     * @return void
     */
    public function includes()
    {
        if ($this->is_request('admin')) {
            $this->container['admin_menu'] = new Pixeldev\SquareWooSync\Admin\Menu();
        }
        // Common classes
        $this->container['assets']   = new  Pixeldev\SquareWooSync\Assets\Manager();
        $this->container['rest_api'] = new  Pixeldev\SquareWooSync\REST\Api();
        $this->container['sync_product'] = new Pixeldev\SquareWooSync\Woo\SyncProduct();
    }

    /**
     * Initialize the hooks.
     *
     * @since 0.0.1
     *
     * @return void
     */
    public function init_hooks()
    {
        // Add the plugin page links
        add_filter('plugin_action_links_' . plugin_basename(__FILE__), [$this, 'plugin_action_links']);
    }


    /**
     * What type of request is this.
     *
     * @since 0.0.1
     *
     * @param string $type admin, ajax, cron or frontend
     *
     * @return bool
     */
    private function is_request($type)
    {
        switch ($type) {
            case 'admin':
                return is_admin();

            case 'ajax':
                return defined('DOING_AJAX');

            case 'rest':
                return defined('REST_REQUEST');

            case 'cron':
                return defined('DOING_CRON');

            case 'frontend':
                return (!is_admin() || defined('DOING_AJAX')) && !defined('DOING_CRON');
        }
    }

    /**
     * Plugin action links
     *
     * @param array $links
     *
     * @since 0.0.1
     *
     * @return array
     */
    public function plugin_action_links($links)
    {
        $links[] = '<a href="' . admin_url('admin.php?page=squarewoosync#/settings/general') . '">' . __('Settings', 'squarewoosync') . '</a>';
        $links[] = '<a href="https://squaresyncforwoo.com/documentation" target="_blank">' . __('Documentation', 'squarewoosync') . '</a>';
        $links[] = '<a href="https://squaresyncforwoo.com" target="_blank" style="color: #008002; font-weight: 700;">' . __('Go PRO', 'squarewoosync') . '</a>';

        return $links;
    }


    /**
     * Uninstall tables and data
     *
     * @since 0.0.1
     *
     * @return void
     */
    static function square_woo_sync_uninstall()
    {
        global $wpdb;
        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}square_woo_sync_logs");
        // Delete options
        delete_option('square-woo-sync_settings');
        delete_option('square-woo-sync_installed');
        delete_option('square-woo-sync_version');
    }
}


if (class_exists('SquareWooSync')) {
    SquareWooSync::init();
    register_uninstall_hook(__FILE__, 'SquareWooSync::square_woo_sync_uninstall');
}
