<?php

/**
 * Plugin Name:       Square Sync for WooCommerce
 * Requires Plugins:  woocommerce
 * Plugin URI:        https://squaresyncforwoo.com
 * Description:       Easily Sync your WooCommerce Square data in real-time with the SquareSync for Woo. Stock, titles, descriptions, orders and more.
 * Author:            SquareSync for Woo
 * Author URI:        https://squaresyncforwoo.com
 * Text Domain:       squarewoosync
 * Domain Path:       /languages
 *
 * Version:           7.1.3
 * Requires at least: 6.1
 * Tested up to:      7.2
 * Requires PHP:      7.4
 *
 * WC requires at least: 7.9
 * WC tested up to:      9.6
 *
 * License:           GPLv2 or later
 * License URI:       http://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package SquareWooSync
 */

if (!defined('ABSPATH')) {
  exit; // Exit if accessed directly
}

// -----------------------------------------------------------------------------
// HPOS compatibility declaration (works regardless of load order)
// -----------------------------------------------------------------------------
add_action('before_woocommerce_init', 'squarewoosync_hpos_compatibility');

function squarewoosync_hpos_compatibility()
{
  if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
    \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
      'custom_order_tables',
      __FILE__,
      true
    );
  }
}

// -----------------------------------------------------------------------------
// Main plugin bootstrap class
// -----------------------------------------------------------------------------

/**
 * Core loader for Square Sync for WooCommerce.
 */
final class SquareWooSync
{

  /** Plugin version string. */
  public const VERSION = '7.1.3';

  /** Plugin slug / text-domain. */
  public const SLUG = 'squarewoosync';

  /** Lazy-loaded service container. */
  private array $container = [];

  /* ---------------------------------------------------------------------- */
  /* Singleton constructor / bootstrap                                      */
  /* ---------------------------------------------------------------------- */

  private function __construct()
  {

    require_once __DIR__ . '/vendor/autoload.php';

    $this->define_constants();

    register_activation_hook(__FILE__, [$this, 'activate']);
    register_deactivation_hook(__FILE__, [$this, 'deactivate']);

    add_action('plugins_loaded', [$this, 'boot']);
    add_action('plugins_loaded', [$this, 'load_textdomain']);
  }

  /**
   * Retrieve the single plugin instance.
   *
   * @return self
   */
  public static function init(): self
  {
    static $instance;

    return $instance ??= new self();
  }

  /* ---------------------------------------------------------------------- */
  /* Magic accessors                                                        */
  /* ---------------------------------------------------------------------- */

  /**
   * Proxy read-only access to lazily stored services.
   *
   * @param  string $prop Property name.
   * @return mixed
   */
  public function __get(string $prop)
  {
    return $this->container[$prop] ?? null;
  }

  /** @inheritDoc */
  public function __isset(string $prop): bool
  {
    return isset($this->container[$prop]);
  }

  /* ---------------------------------------------------------------------- */
  /* Life-cycle hooks                                                       */
  /* ---------------------------------------------------------------------- */

  /**
   * Runs on `plugins_loaded` (after all other plugins are bootstrapped).
   *
   * @return void
   */
  public function boot(): void
  {

    if (! class_exists('woocommerce')) {
      add_action('admin_notices', [$this, 'woocommerce_missing_notice']);
      return;
    }

    $this->includes();
    $this->register_hooks();
    $this->maybe_register_auth_notice();

    // Purge stale WP-Cron events left behind by older builds (runs once per
    // version bump — guarded internally by the sws_version option).
    (new \Pixeldev\SquareWooSync\Setup\Installer())->cleanup_cron();

    add_filter('woocommerce_payment_gateways', [$this, 'register_gateway'], 5);
    add_action(
      'woocommerce_blocks_payment_method_type_registration',
      [$this, 'register_block_gateway'],
      5,
      1
    );

    /**
     * Fires once the plugin is fully loaded.
     *
     * @since 7.0.0
     */
    do_action('SQUARE_WOO_SYNC_loaded');
  }

  /**
   * Load translation files.
   *
   * @return void
   */
  public function load_textdomain(): void
  {
    load_plugin_textdomain(
      'squarewoosync',
      false,
      dirname(plugin_basename(__FILE__)) . '/languages'
    );
  }

  /**
   * Activate callback – runs installer.
   *
   * @return void
   */
  public function activate(): void
  {
    $this->run_installer();
  }

  /**
   * Deactivate callback.
   *
   * @return void
   */
  public function deactivate(): void {}

  /* ---------------------------------------------------------------------- */
  /* Notices                                                                 */
  /* ---------------------------------------------------------------------- */

  /**
   * Render a WooCommerce-missing notice.
   *
   * @return void
   */
  public function woocommerce_missing_notice(): void
  {
    printf(
      '<div class="notice notice-error"><p>%s</p></div>',
      esc_html__(
        'Square Sync for WooCommerce requires WooCommerce to be installed and activated.',
        'squarewoosync'
      )
    );
  }

  /**
   * Display a “connect Square” notice if no access-token is stored.
   *
   * @return void
   */
  public function show_auth_notice_if_needed(): void
  {

    if (\Pixeldev\SquareWooSync\Security\SquareTokenManager::get()) {
      return; // Already connected.
    }

    $url = esc_url(admin_url('admin.php?page=squarewoosync#/'));

    printf(
      '<div class="notice notice-error is-dismissible"><p>%1$s<br>
			<a href="%2$s" class="button button-primary">%3$s</a></p></div>',
      esc_html__(
        'SquareSync for Woo is not yet connected to your Square account. Connect now to start syncing products and accepting payments.',
        'squarewoosync'
      ),
      $url,
      esc_html__('Connect Square', 'squarewoosync')
    );
  }

  /**
   * Register auth-notice only for shop-managers in admin.
   *
   * @return void
   */
  private function maybe_register_auth_notice(): void
  {
    if (is_admin() && current_user_can('manage_woocommerce')) {
      add_action('admin_notices', [$this, 'show_auth_notice_if_needed']);
    }
  }

  /* ---------------------------------------------------------------------- */
  /* Internal utilities                                                      */
  /* ---------------------------------------------------------------------- */

  /**
   * Define global constants.
   *
   * @return void
   */
  private function define_constants(): void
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
   * Include class files and instantiate service objects.
   *
   * @return void
   */
  private function includes(): void
  {

    // Admin-only menu.
    if (is_admin()) {
      $this->container['admin_menu'] = new \Pixeldev\SquareWooSync\Admin\Menu();
    }

    /* Core services – order matters for dependencies. */
    $this->container['assets']        = new \Pixeldev\SquareWooSync\Assets\Manager();
    $this->container['logger']        = \Pixeldev\SquareWooSync\Logger\Logger::init();
    \Pixeldev\SquareWooSync\Logger\DebugLogger::init();
    $this->container['rest_api']      = new \Pixeldev\SquareWooSync\REST\Api();
    $this->container['sync_product']  = new \Pixeldev\SquareWooSync\Woo\SyncProduct();
    $this->container['sync_product']->init();
    $this->container['sync_orders']  = new \Pixeldev\SquareWooSync\Woo\SyncOrder();
    $this->container['sync_orders']->init();
    $this->container['square_import'] = new \Pixeldev\SquareWooSync\Square\SquareImport();

    $this->container['woo_validator']  = new \Pixeldev\SquareWooSync\Woo\ValidateWooProduct();
    $this->container['woo_validator']->init();
    $this->container['woo_import'] = new \Pixeldev\SquareWooSync\Woo\WooImport();
    $this->container['woo_import']->init();

    $this->container['token_manager'] = new \Pixeldev\SquareWooSync\Security\SquareTokenManager();
    $this->container['token_manager']->init();

    $this->container['admin_helpers'] = new \Pixeldev\SquareWooSync\Admin\Helpers\LegacyAdminHelpers();
    \Pixeldev\SquareWooSync\Admin\Helpers\BulkMatchProductsJob::register();

    // Customer import chunk handler.
    add_action(
      'sws_import_customers_chunk',
      [\Pixeldev\SquareWooSync\REST\CustomersController::class, 'process_customers_chunk'],
      10,
      2
    );

    // Reset helper.
    add_action(
      'sws_reset_is_fetching',
      [\Pixeldev\SquareWooSync\REST\SquareController::class, 'reset_is_fetching_failsafe']
    );
  }

  /**
   * Register run-time hooks that rely on instantiated services.
   *
   * @return void
   */
  private function register_hooks(): void
  {

    add_filter(
      'plugin_action_links_' . plugin_basename(__FILE__),
      [$this, 'plugin_action_links']
    );

    // Health-check ping fired by the Tools → WP-Cron Test page. Records the
    // moment WP-Cron actually executes the hook so the UI can confirm cron
    // is alive on this site.
    add_action('sws_cron_health_check', static function () {
      $state = get_option('sws_cron_health_state', []);
      if (!is_array($state)) {
        $state = [];
      }
      $state['fired_at'] = time();
      update_option('sws_cron_health_state', $state, false);
    });

    $settings = new \Pixeldev\SquareWooSync\REST\SettingsController();
    add_action('export_products_to_square', [$settings, 'handle_export_to_square']);

    $square = new \Pixeldev\SquareWooSync\REST\SquareController();
    add_action('update_square_inventory_cron', [$square, 'update_square_inventory_function']);

    $woo = $this->container['sync_product'];
    add_action('wp_trash_post', [$woo, 'delete_square_product']);

    \Pixeldev\SquareWooSync\Orders\WooOrder::init_hooks();

    \Pixeldev\SquareWooSync\Jobs\JobRunner::register();
  }

  /**
   * Run the plugin installer.
   *
   * @return void
   */
  private function run_installer(): void
  {
    (new \Pixeldev\SquareWooSync\Setup\Installer())->run();
  }

  /* ---------------------------------------------------------------------- */
  /* WooCommerce – gateway & blocks                                          */
  /* ---------------------------------------------------------------------- */

  /**
   * Add (and lazily initialise) our payment gateway.
   *
   * @param  array $gateways Gateway class list.
   * @return array Modified list.
   */
  public function register_gateway(array $gateways): array
  {

    if (empty($this->container['gateway'])) {
      $this->container['gateway'] = new \Pixeldev\SquareWooSync\Payments\WC_SquareSync_Gateway(
        'squaresync_credit',
        'Square Payments by SquareSync for Woo',
        'Pay securely via Square: credit-cards, Google Pay, Apple Pay.'
      );
    }

    if (! in_array($this->container['gateway'], $gateways, true)) {
      $gateways[] = $this->container['gateway'];
    }

    // Add Cash App Pay gateway (separate from credit card gateway)
    if (empty($this->container['cashapp_gateway'])) {
      $this->container['cashapp_gateway'] = new \Pixeldev\SquareWooSync\Payments\WC_SquareSync_CashApp_Gateway();
    }
    if (! in_array($this->container['cashapp_gateway'], $gateways, true)) {
      $gateways[] = $this->container['cashapp_gateway'];
    }

    return $gateways;
  }

  /**
   * Register Blocks checkout gateway integration.
   *
   * @param \Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $registry Blocks registry.
   * @return void
   */
  public function register_block_gateway($registry): void
  {
    if (class_exists('\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType')) {
      $registry->register(
        new \Pixeldev\SquareWooSync\Payments\Blocks\WC_SquareSync_Gateway_Blocks_Support()
      );

      // Register Cash App Pay blocks support
      $registry->register(
        new \Pixeldev\SquareWooSync\Payments\Blocks\WC_SquareSync_CashApp_Gateway_Blocks_Support()
      );
    }
  }

  /* ---------------------------------------------------------------------- */
  /* Misc helper methods                                                     */
  /* ---------------------------------------------------------------------- */


  /**
   * Add "Settings", "Documentation" & "Upgrade to Pro" links on the Plugins
   * list table.
   *
   * @param  array $links Existing links.
   * @return array Modified links.
   */
  public function plugin_action_links(array $links): array
  {

    $links[] = sprintf(
      '<a href="%1$s">%2$s</a>',
      esc_url(admin_url('admin.php?page=squarewoosync#/settings/general')),
      esc_html__('Settings', 'squarewoosync')
    );

    $links[] = sprintf(
      '<a href="%1$s" target="_blank" rel="noopener">%2$s</a>',
      esc_url('https://squaresyncforwoo.com/docs'),
      esc_html__('Documentation', 'squarewoosync')
    );

    $links[] = sprintf(
      '<a href="%1$s" target="_blank" rel="noopener" style="color:#2e7d32;font-weight:bold">%2$s</a>',
      esc_url('https://squaresyncforwoo.com/pricing'),
      esc_html__('Upgrade to Pro', 'squarewoosync')
    );

    return $links;
  }

  /* ---------------------------------------------------------------------- */
  /* Uninstall                                                               */
  /* ---------------------------------------------------------------------- */

  /**
   * Cleanup callback – runs via `register_uninstall_hook`.
   *
   * @return void
   */
  public static function square_woo_sync_uninstall(): void
  {
    global $wpdb;

    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}square_woo_sync_logs");
    delete_option('square-woo-sync_settings');
    delete_option('square-woo-sync_installed');
    delete_option('square-woo-sync_version');

    wp_clear_scheduled_hook('update_square_inventory_cron');
    wp_clear_scheduled_hook('sws_reset_is_fetching');
    wp_clear_scheduled_hook('export_products_to_square');
    wp_clear_scheduled_hook('sws_cron_health_check');
    wp_clear_scheduled_hook('squarewoosync_get_customers');

    if (function_exists('as_unschedule_all_actions')) {
      foreach (['square_imports', 'square_customers_import', 'square_exports', 'sws_orders', 'squarewoosync_bulk_match'] as $group) {
        as_unschedule_all_actions('', [], $group);
      }
    }
  }
}

/* -------------------------------------------------------------------------- */
/* Initialise plugin                                                          */
/* -------------------------------------------------------------------------- */
function squarewoosync_init()
{
  return SquareWooSync::init();
}

if (class_exists(SquareWooSync::class)) {
  squarewoosync_init();
  register_uninstall_hook(__FILE__, [SquareWooSync::class, 'square_woo_sync_uninstall']);
}
