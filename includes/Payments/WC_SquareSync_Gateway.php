<?php

namespace Pixeldev\SquareWooSync\Payments;

use Pixeldev\SquareWooSync\Payments\Blocks\WC_SquareSync_Gateway_Blocks_Support;
use Pixeldev\SquareWooSync\REST\OrdersController;
use Pixeldev\SquareWooSync\Security\SquareTokenManager;
use Pixeldev\SquareWooSync\Square\SquareHelper;
use WC_Payment_Gateway_CC;  // Changed to extend WC_Payment_Gateway_CC
use WC_Payment_Tokens;
use WP_Error;

require_once plugin_dir_path(__FILE__) . '../../vendor/autoload.php';

// Exit if accessed directly.
if (!defined('ABSPATH')) {
  exit;
}

class WC_SquareSync_Gateway extends WC_Payment_Gateway_CC
{
  private $square_application_id;
  private $square_url;
  private $square_op_mode;
  private $location_id;
  public $page = null;
  public $total_label_suffix;

  public function __construct($paymentId = null, $paymentTitle = null, $paymentDescription = null)
  {
    $settings = get_option('square-woo-sync_settings', []);

    $this->id = 'squaresync_credit';
    $this->icon = '';
    $this->has_fields = true;
    $this->method_title = $paymentTitle ?? 'Square Payments by SquareSync for Woo';
    $this->method_description = $paymentDescription ?? 'Accept payments online using Square. Credit card, Apple Pay, and Google Pay supported';

    // Added 'tokenization' and 'refunds' to supports array
    $this->supports = [
      'products',
      'refunds',
      'tokenization',
      // Add subscription support
      'subscriptions',
      'subscription_cancellation',
      'subscription_suspension',
      'subscription_reactivation',
      'subscription_amount_changes',
      'subscription_date_changes',
      'multiple_subscriptions',
    ];

    $this->init_form_fields();
    $this->init_settings();

    $this->title = $this->get_option('title');
    $this->description = $this->get_option('description');
    $this->enabled = $this->get_option('enabled');
    $this->location_id = $settings['location'] ?? '';

    $hasStoredToken = (bool) SquareTokenManager::get();  // returns false if none

    $isSandbox = isset($settings['environment']) && $settings['environment'] === 'sandbox';

    if ($hasStoredToken) {
      // 1⃣  Use the fixed IDs when a token exists
      $this->square_application_id = $isSandbox
        ? 'sandbox-sq0idb-LMyDEf_itd9_DZukD9RGCQ'
        : 'sq0idp-HD7Og08_uCPjxkaEgoG40Q';
    } else {
      // 2⃣  Otherwise fall back to the user-supplied settings
      $this->square_application_id = $isSandbox
        ? $this->get_option('square_application_id_sandbox')
        : $this->get_option('square_application_id_live');
    }

    $this->square_op_mode = $settings['environment'] ?? 'live';

    $total_label_suffix = apply_filters('woocommerce_square_payment_request_total_label_suffix', __('via WooCommerce', 'squarewoosync'));
    $this->total_label_suffix = $total_label_suffix ? " ($total_label_suffix)" : '';

    add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
    add_action('wp_enqueue_scripts', [$this, 'enqueue_scripts'], 9);
    add_filter('woocommerce_checkout_fields', [$this, 'remove_credit_card_fields']);
    // Hook for saving the options
    add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);

    add_action('wp_ajax_squaresync_credit_card_get_token_by_id', array($this, 'get_token_by_id'));

    add_action('wp_ajax_nopriv_squaresync_credit_card_get_token_by_id', array($this, 'get_token_by_id'));

    add_action('wc_ajax_square_digital_wallet_get_payment_request', array($this, 'ajax_get_payment_request'));
    add_action('wc_ajax__nopriv_square_digital_wallet_get_payment_request', array($this, 'ajax_get_payment_request'));

    add_action('wp_ajax_get_payment_request', array($this, 'ajax_get_payment_request'));
    add_action('wp_ajax_nopriv_get_payment_request', array($this, 'ajax_get_payment_request'));

    add_action('wc_ajax_square_digital_wallet_recalculate_totals', array($this, 'ajax_recalculate_totals'));
    add_action('wp_ajax_recalculate_totals', array($this, 'ajax_recalculate_totals'));
    add_action('wp_ajax_nopriv_recalculate_totals', array($this, 'ajax_recalculate_totals'));

    add_action('wp_ajax_nopriv_get_needs_shipping', array($this, 'get_needs_shipping'));
    add_action('wp_ajax_get_needs_shipping', array($this, 'get_needs_shipping'));

    // Hook for adding payment methods from 'My Account' page
    add_action('woocommerce_add_payment_method', [$this, 'add_payment_method']);

    // Square card management AJAX endpoints
    add_action('wp_ajax_squaresync_list_saved_cards', [$this, 'ajax_list_saved_cards']);
    add_action('wp_ajax_squaresync_delete_saved_card', [$this, 'ajax_delete_saved_card']);

    // Inject Square-sourced cards into WooCommerce payment tokens for My Account display
    add_filter('woocommerce_get_customer_payment_tokens', [$this, 'inject_square_cards_as_tokens'], 10, 3);

    // Intercept card deletion to disable on Square instead (runs on init, before WC processes it)
    add_action('init', [$this, 'handle_square_card_deletion']);

    // disable auto features when gateway enabled
    add_action('update_option_woocommerce_squaresync_credit_settings', [$this, 'on_square_sync_gateway_enabled'], 10, 2);

    add_action(
      'woocommerce_scheduled_subscription_payment_' . $this->id,
      [$this, 'scheduled_subscription_payment'],
      10,
      2
    );
  }

  /**
   * Charge a scheduled subscription payment.
   *
   * @param float    $amount_to_charge The amount to charge this renewal.
   * @param \WC_Order $renewal_order    The renewal order object.
   */
  public function scheduled_subscription_payment($amount_to_charge, $renewal_order)
  {
    try {
      // 1. Get user and saved tokens
      $user_id = $renewal_order->get_user_id();
      // Get the subscription from the renewal order
      $subscriptions = wcs_get_subscriptions_for_renewal_order($renewal_order->get_id());
      if (empty($subscriptions)) {
        throw new \Exception('No subscriptions found for this renewal order.');
      }

      // Usually one subscription, but handle multiple just in case
      $subscription = reset($subscriptions);

      // 2. Get the Square card ID - try new meta first, fall back to WC token
      $square_card_id = $subscription->get_meta('_square_card_id');

      if (empty($square_card_id)) {
        // Backward compat: old subscriptions stored a WC token ID
        $token_id = $subscription->get_meta('_payment_method_token');

        if (!$token_id) {
          throw new \Exception('No valid saved token found for subscription renewal.');
        }

        // If it looks like a Square card ID already (non-numeric), use directly
        if (!is_numeric($token_id)) {
          $square_card_id = $token_id;
        } else {
          $payment_token = \WC_Payment_Tokens::get($token_id);
          if (!$payment_token) {
            throw new \Exception('Token object not found in WooCommerce.');
          }
          $square_card_id = $payment_token->get_token();
        }
      }
      $square_customer_id = get_user_meta($user_id, 'square_customer_id', true);

      // 3. Convert $amount_to_charge to the smallest currency unit (e.g. cents)
      $ordersController = new OrdersController();
      $currency = $renewal_order->get_currency();
      $multiplier = $ordersController->get_currency_multiplier($currency);
      $total_amount = intval(round($amount_to_charge * $multiplier));

      $ordersController = new OrdersController();
      $locationId = $ordersController->getLocationId($renewal_order);
      // 4. Prepare the body for the Square charge request
      // (Similar to your process_payment logic)
      $payment_data = [
        'idempotency_key' => wp_generate_uuid4(),
        'source_id' => $square_card_id,  // previously saved card ID
        'amount_money' => [
          'amount' => $total_amount,
          'currency' => $currency,
        ],
        'location_id' => $locationId,
        'customer_id' => $square_customer_id,
        'autocomplete' => true,
        'reference_id' => 'Subscription Renewal ' . $renewal_order->get_order_number(),
      ];

      // 5. Send the charge request to Square
      $squareHelper = new SquareHelper();
      $charge_response = $squareHelper->square_api_request('/payments', 'POST', $payment_data, null, false);

      if (empty($charge_response['success']) || false === $charge_response['success']) {
        $error_message = isset($charge_response['error']) ? $charge_response['error'] : 'Square renewal payment failed.';
        throw new \Exception($error_message);
      }

      // 6. Mark the renewal order as paid
      $payment_id = $charge_response['data']['payment']['id'];
      $renewal_order->payment_complete($payment_id);
      $renewal_order->add_order_note(sprintf(
        // translators: 1: formatted renewal amount; 2: Square transaction ID.
        __('Subscription renewal of %1$s via Square succeeded. Transaction ID: %2$s', 'squarewoosync'),
        wc_price($amount_to_charge),
        $payment_id
      ));
    } catch (\Exception $e) {
      // If something failed, mark the order as failed & add a note
      $renewal_order->update_status('failed', sprintf(
        // translators: %s is the error message returned by the exception.
        __('Square renewal failed: %s', 'squarewoosync'),
        $e->getMessage()
      ));
    }
  }

  public function on_square_sync_gateway_enabled($old_value, $new_value)
  {
    if (isset($new_value['enabled']) && $new_value['enabled'] === 'yes' && (!isset($old_value['enabled']) || $old_value['enabled'] !== 'yes')) {
      // Retrieve existing settings or default to an array structure
      $settings = get_option('square-woo-sync_settings', [
        'orders' => [
          'enabled' => true,
          'transactions' => true,
        ],
      ]);

      // Modify the settings
      $settings['orders']['enabled'] = false;
      $settings['orders']['transactions'] = false;

      // Update the option with the new settings
      update_option('square-woo-sync_settings', $settings);
    }
  }

  public function process_admin_options()
  {
    // Call the parent method to process and save the options
    parent::process_admin_options();

    // Now check if square_mode has changed
    $new_square_mode = $this->get_option('square_mode');
    $current_square_mode = get_option('woocommerce_squaresync_credit_square_mode');

    // Compare the new value with the current value
    if ($new_square_mode !== $current_square_mode) {
      // Update the square_mode setting in your custom option
      update_option('woocommerce_squaresync_credit_square_mode', $new_square_mode);

      // Optionally update other settings, such as Square environment
      $settings = get_option('square-woo-sync_settings', []);
      $settings['environment'] = $new_square_mode;
      update_option('square-woo-sync_settings', $settings);
    }
    // Get the new value from the submitted settings form
    $new_square_mode = isset($_POST['woocommerce_squaresync_credit_square_mode']) ? sanitize_text_field($_POST['woocommerce_squaresync_credit_square_mode']) : '';

    // Get the current value from the gateway settings
    $current_square_mode = $this->get_option('square_mode');

    // Compare the new value with the current value
    if ($new_square_mode && $new_square_mode !== $current_square_mode) {
      // Update the square_mode setting
      $this->update_option('square_mode', $new_square_mode);

      // Update other relevant settings if necessary
      $settings = get_option('square-woo-sync_settings', []);
      $settings['environment'] = $new_square_mode;
      update_option('square-woo-sync_settings', $settings);

      // Set the new operation mode
      $this->square_op_mode = $new_square_mode;
    }
  }

  /**
   * Hook for shipping check AJAX
   */
  public function get_needs_shipping()
  {
    if (WC()->cart) {
      $needs_shipping = WC()->cart->needs_shipping();
      wp_send_json_success(['needs_shipping' => $needs_shipping]);
    } else {
      wp_send_json_error('Cart not found');
    }
  }

  public function remove_credit_card_fields($fields)
  {
    unset($fields['billing']['billing_credit_card_number'], $fields['billing']['billing_credit_card_expiry'], $fields['billing']['billing_credit_card_cvc']);
    return $fields;
  }

  public function init_form_fields()
  {
    $settings = get_option('square-woo-sync_settings', []);

    $this->form_fields = [
      'enabled' => [
        'title' => 'Enable/Disable',
        'type' => 'checkbox',
        'label' => 'Enable this payment method',
        'default' => 'no',
      ],
      'title' => [
        'title' => 'Title',
        'type' => 'text',
        'description' => 'Title that the user sees during checkout.',
        'default' => 'Credit Card',
        'desc_tip' => true,
      ],
      'description' => [
        'title' => 'Description',
        'type' => 'textarea',
        'description' => 'Description that the user sees during checkout.',
        'default' => 'Pay securely using your credit card.',
      ],
      'accepted_credit_cards' => [
        'title' => 'Accepted Credit Cards',
        'type' => 'multiselect',
        'options' => [
          'visa' => 'Visa',
          'mastercard' => 'MasterCard',
          'amex' => 'American Express',
          'discover' => 'Discover',
          'jcb' => 'JCB',
          'diners' => 'Diners Club',
          'union' => 'UnionPay',
        ],
        'default' => ['visa', 'mastercard', 'amex', 'discover', 'jcb', 'diners', 'union'],
        'description' => 'Hold control and click to select multiple',
      ],
      // Digital Wallets Section
      'digital_wallets' => [
        'title' => '<legend><h2>Digital Wallets</h2></legend>',
        'type' => 'title',
      ],
      'enable_google_pay' => [
        'title' => 'Enable Google Pay',
        'type' => 'checkbox',
        'label' => 'Enable Google Pay as a payment method',
        'default' => 'no',
      ],
      'enable_apple_pay' => [
        'title' => 'Enable Apple Pay',
        'type' => 'checkbox',
        'label' => 'Enable Apple Pay as a payment method',
        'default' => 'no',
        'description' => 'Apple Pay requires domain authentication. To authorize your domain follow <a href="">this guide.</a>',
      ],
      'enable_after_pay' => [
        'title' => 'Enable Afterpay / Clearpay (Pro)',
        'type' => 'checkbox',
        'label' => 'Enable Afterpay / Clearpay as a payment method',
        'default' => 'no',
        'disabled' => true,
        'description' => 'Afterpay / Clearpay is available in <a href="https://squaresyncforwoo.com/pricing" target="_blank" rel="noopener noreferrer">SquareSync Pro</a>.',
      ],
      'wallet_collect_shipping' => [
        'title' => 'Collect Shipping in Digital Wallets',
        'type' => 'checkbox',
        'label' => 'Request shipping information from Apple Pay/Google Pay',
        'default' => 'yes',
        'description' => 'When disabled, wallet buttons only appear on the checkout page and use WooCommerce shipping fields instead.',
      ],
    ];
  }

  public function enqueue_scripts()
  {
    // Always load your shared styles or scripts here
    if ($this->square_op_mode === 'sandbox') {
      $url = 'https://sandbox.web.squarecdn.com/v1/square.js';
    } else {
      $url = 'https://web.squarecdn.com/v1/square.js';
    }

    wp_enqueue_style(
      'wc-square-payments-sdk-css',
      SQUAREWOOSYNC_URL . '/assets/styles/checkout.css',
      array(),
      SQUAREWOOSYNC_VERSION,
      'all'
    );

    wp_enqueue_script(
      'wc-square-payments-sdk',
      $url,
      array(),
      SQUAREWOOSYNC_VERSION,
      true
    );

    // Now check if it's *actually* a block-based checkout.
    $is_block_checkout = false;

    if (
      function_exists('WC') &&
      method_exists(WC()->checkout, 'is_blocks_checkout') &&
      WC()->checkout->is_blocks_checkout()
    ) {
      $is_block_checkout = true;
    } elseif (defined('WC_BLOCKS_IS_CHECKOUT_PAGE') && WC_BLOCKS_IS_CHECKOUT_PAGE) {
      // Fallback for older versions or blocks plugin usage
      $is_block_checkout = true;
    }

    if (!$is_block_checkout) {
      // Enqueue your "classic"/legacy checkout scripts
      // Use plugin version + filemtime for cache busting to ensure users get latest fixes
      $script_version = SQUAREWOOSYNC_VERSION . '.' . filemtime(SQUAREWOOSYNC_PATH . '/assets/js/utils.js');

      wp_register_script('utils-js', SQUAREWOOSYNC_URL . '/assets/js/utils.js', array('jquery'), $script_version, true);
      wp_register_script('credit-card-js', SQUAREWOOSYNC_URL . '/assets/js/credit-card.js', array('jquery'), $script_version, true);
      // wallets-js depends on utils-js for handler functions (handleShippingOptionChanged, etc.)
      wp_register_script('wallets-js', SQUAREWOOSYNC_URL . '/assets/js/wallets.js', array('jquery', 'utils-js'), $script_version, true);

      wp_enqueue_script('utils-js');
      wp_enqueue_script('credit-card-js');
      wp_enqueue_script('wallets-js');

      wp_enqueue_script(
        'squaresync-legacy',
        SQUAREWOOSYNC_URL . '/assets/js/square-gateway.js',
        null,
        $script_version,
        true
      );

      // Localize script with WooCommerce parameters
      $params = array(
        'applicationId' => $this->square_application_id,
        'locationId' => $this->location_id,
        'applePayEnabled' => $this->get_option('enable_apple_pay'),
        'googlePayEnabled' => $this->get_option('enable_google_pay'),
        'afterPayEnabled' => 'no', // Afterpay / Clearpay is a Pro feature.
        'walletCollectShipping' => $this->get_option('wallet_collect_shipping', 'yes'),
        'availableCardTypes' => $this->get_option('accepted_credit_cards'),
        'total' => 0,
        'currency' => get_woocommerce_currency(),
        'paymentRequestNonce' => wp_create_nonce('wc-square-get-payment-request'),
        'recalculate_totals_nonce' => wp_create_nonce('wc-square-recalculate-totals-legacy'),
        'context' => $this->get_current_page(),
        // Two-letter store country (e.g. "GB"), NOT a currency code. A wrong value
        // here can cause Afterpay/Clearpay to reject the payment request.
        'countryCode' => strtoupper(explode(':', get_option('woocommerce_default_country', 'AU'))[0]),
        'ajax_url' => admin_url('admin-ajax.php'),
        'wc_ajax_url' => \WC_AJAX::get_endpoint('%%endpoint%%'),
      );

      // Add billing data for pay-for-order pages
      if (is_wc_endpoint_url('order-pay')) {
        $order_id = absint(get_query_var('order-pay'));
        $order = wc_get_order($order_id);
        if ($order) {
          $params['orderBillingData'] = array(
            'familyName' => $order->get_billing_last_name(),
            'givenName' => $order->get_billing_first_name(),
            'email' => $order->get_billing_email(),
            'phone' => $order->get_billing_phone(),
            'country' => $order->get_billing_country(),
            'region' => $order->get_billing_state(),
            'city' => $order->get_billing_city(),
            'postalCode' => $order->get_billing_postcode(),
            'addressLines' => array_filter(array(
              $order->get_billing_address_1(),
              $order->get_billing_address_2(),
            )),
          );
        }
      }

      // Add customer data for My Account verification
      if (is_account_page() && is_user_logged_in()) {
        $user = wp_get_current_user();
        $params['customerData'] = array(
          'firstName' => $user->first_name,
          'lastName'  => $user->last_name,
          'email'     => $user->user_email,
        );
      }

      wp_localize_script('utils-js', 'SquareConfig', $params);
      wp_localize_script('squaresync-legacy', 'SquareConfig', $params);
    }
  }

  /**
   * Returns the current page.
   *
   * Stores the result in $this->page to avoid recalculating multiple times per request
   *
   * @since 2.3
   * @return string
   */
  public function get_current_page()
  {
    if (null === $this->page) {
      $is_cart = is_cart() && !WC()->cart->is_empty();
      $is_product = is_product() || wc_post_content_has_shortcode('product_page');
      $this->page = null;

      if ($is_cart) {
        $this->page = 'cart';
      } elseif ($is_product) {
        $this->page = 'product';
      } elseif (is_checkout() || (function_exists('has_block') && has_block('woocommerce/checkout'))) {
        $this->page = 'checkout';
      } elseif (is_account_page()) {
        return 'account';
      }
    }

    return $this->page;
  }

  /**
   * Recalculate shipping methods and cart totals and send updated PaymentRequest JSON.
   *
   * @since 2.3
   * @return void
   */
  public function ajax_recalculate_totals()
  {
    // 1) Try the first nonce, but do NOT kill on failure (3rd param = false).
    check_ajax_referer('wc-square-recalculate-totals', 'security', false);

    // 2) If it's invalid, we fallback to the legacy nonce (normal check).
    if (!wp_verify_nonce($_REQUEST['security'] ?? '', 'wc-square-recalculate-totals')) {
      // This call will kill the request if the legacy nonce is also invalid
      check_ajax_referer('wc-square-recalculate-totals-legacy', 'security');
    }

    if (!WC()->cart) {
      wp_send_json_error(__('Cart not available.', 'squarewoosync'));
      return;
    }

    $chosen_methods = WC()->session->get('chosen_shipping_methods', array());
    $shipping_address = array();
    $payment_request = array();

    $is_pay_for_order_page = isset($_POST['is_pay_for_order_page'])
      ? ('true' === sanitize_text_field(wp_unslash($_POST['is_pay_for_order_page'])))
      : is_wc_endpoint_url('order-pay');

    $order_id = isset($_POST['order_id'])
      ? (int) sanitize_text_field(wp_unslash($_POST['order_id']))
      : absint(get_query_var('order-pay'));

    // We'll only do shipping logic if the cart needs it or we are on a pay-for-order page.
    if (WC()->cart->needs_shipping() || $is_pay_for_order_page) {
      // 1) Possibly parse shipping_contact and recalc shipping.
      if (!empty($_POST['shipping_contact'])) {
        $shipping_contact = wc_clean(wp_unslash($_POST['shipping_contact']));
        $shipping_address = wp_parse_args(
          $shipping_contact,
          array(
            'countryCode' => '',
            'state' => '',
            'city' => '',
            'postalCode' => '',
            'address' => '',
            'address_2' => '',
          )
        );

        // Convert full state name to code if necessary.
        if (!empty($shipping_address['countryCode']) && !empty($shipping_address['state'])) {
          $shipping_address['state'] = self::get_state_code_by_name(
            $shipping_address['countryCode'],
            $shipping_address['state']
          );
        }

        // Recalc shipping using that address.
        $this->calculate_shipping($shipping_address);
      }

      // 2) Possibly parse shipping_option and set chosen shipping method.
      if (!empty($_POST['shipping_option'])) {
        $selected_option = wc_clean(wp_unslash($_POST['shipping_option']));
        $chosen_methods = array($selected_option);
        $this->update_shipping_method($chosen_methods);
      }

      // 3) Gather all shipping packages/rates.
      $packages = WC()->shipping->get_packages();
      $packages = array_values($packages);  // re-index if needed.

      // We want to build an array of shippingOptions.
      $payment_request['shippingOptions'] = array();

      if (!empty($packages)) {
        // Store the user's originally chosen methods for sorting purposes.
        $original_chosen_methods = $chosen_methods;

        // Single calculate_totals() call BEFORE loop - avoids multiple TaxJar API calls
        WC()->cart->calculate_totals();

        // Extract base values once - these won't change during the loop
        $base_totals = WC()->cart->get_totals();
        $base_cart_total = isset($base_totals['total']) ? (float) $base_totals['total'] : 0.0;
        $original_shipping = isset($base_totals['shipping_total']) ? (float) $base_totals['shipping_total'] : 0.0;
        // NOTE: WC()->cart->get_totals() uses the key 'shipping_tax' (NOT
      // 'shipping_tax_total'). Reading the wrong key returned 0, which made the
      // per-method total double-count shipping tax (e.g. £33.60 shown as £35.60).
      $original_ship_tax = isset($base_totals['shipping_tax']) ? (float) $base_totals['shipping_tax'] : 0.0;

        foreach ($packages as $index => $package) {
          if (empty($package['rates'])) {
            continue;
          }

          foreach ($package['rates'] as $method_key => $method) {
            // Get shipping cost + shipping tax for this rate from the rate object.
            $shipping_cost = (float) $method->cost;
            $shipping_tax = !empty($method->taxes) ? array_sum($method->taxes) : 0.0;

            // Calculate cart total mathematically - NO calculate_totals() call needed!
            // Product taxes remain constant, only shipping cost/tax changes.
            $cart_total_for_method = $this->calculate_cart_total_for_shipping_method(
              $base_cart_total,
              $original_shipping,
              $original_ship_tax,
              $shipping_cost,
              $shipping_tax
            );

            // Build shipping option structure.
            // No per-option taxLineItems: all tax is carried once in the
            // top-level taxLineItems (set below), to avoid double-counting
            // shipping tax in the Afterpay/Clearpay breakdown.
            $payment_request['shippingOptions'][] = array(
              'id' => $method->id,  // e.g., "flat_rate:5"
              'label' => $method->get_label(),  // e.g., "Flat Rate"
              'amount' => number_format($shipping_cost, 2, '.', ''),  // Shipping-only cost
              // The full cart total IF this method is chosen
              'total' => array(
                'label' => 'Total',
                'amount' => number_format($cart_total_for_method, 2, '.', ''),
              ),
            );
          }
        }

        // NO restore recalculation needed - session was never modified in the loop!

        $chosen_method_id = !empty($original_chosen_methods[0]) ? $original_chosen_methods[0] : '';

        // Pick the shipping method to charge for the recalculated total.
        // Priority: (1) the method the cart/buyer already has ($chosen_method_id
        // — an explicit wallet selection when one was sent, otherwise the cart's
        // existing choice), if it's still offered for this address; (2) the
        // CHEAPEST available option, so free shipping wins when present.
        //
        // It must NOT default to an arbitrary first entry: doing so silently
        // selected a paid method (and added its VAT) when the cart actually
        // qualified for free shipping, which is what made Apple Pay jump from
        // e.g. £54 to £75.30 on the address-change "reload" while Google Pay
        // (which doesn't fire the recalc) kept showing the correct £54.
        if (!empty($payment_request['shippingOptions'])) {
          $available_ids = wp_list_pluck($payment_request['shippingOptions'], 'id');

          if (!empty($chosen_method_id) && in_array($chosen_method_id, $available_ids, true)) {
            $selected_id = $chosen_method_id;
          } else {
            // Cheapest available rate (free shipping, at 0.00, wins when present).
            $selected_id = $payment_request['shippingOptions'][0]['id'];
            $lowest_amount = null;
            foreach ($payment_request['shippingOptions'] as $option) {
              $option_amount = (float) $option['amount'];
              if (null === $lowest_amount || $option_amount < $lowest_amount) {
                $lowest_amount = $option_amount;
                $selected_id = $option['id'];
              }
            }
          }

          $this->update_shipping_method(array($selected_id));
          WC()->cart->calculate_totals();

          // Keep the selected method first so the wallet highlights it.
          usort($payment_request['shippingOptions'], function ($a, $b) use ($selected_id) {
            if ($a['id'] === $selected_id) {
              return -1;
            }
            if ($b['id'] === $selected_id) {
              return 1;
            }
            return 0;
          });
        }
      }
    } else {
      $payment_request['shippingOptions'] = array();
    }

    // 4) Recalculate totals if not pay_for_order_page.
    if (!$is_pay_for_order_page) {
      WC()->cart->calculate_totals();
    }

    // 5) Build lineItems
    $order_data = array();
    if ($is_pay_for_order_page) {
      $order = wc_get_order($order_id);
      $order_data = array(
        'subtotal' => $order->get_subtotal(),
        'discount' => $order->get_discount_total(),
        'shipping' => $order->get_shipping_total(),
        'fees' => $order->get_total_fees(),
        'taxes' => $order->get_total_tax(),
      );
    }

    $payment_request['lineItems'] = $this->build_payment_request_line_items($order_data);

    // 6) Build total — i.e., the final cart total with the user's *actual* chosen shipping method.
    if ($is_pay_for_order_page) {
      $total_amount = (float) wc_get_order($order_id)->get_total();
    } else {
      $total_amount = (float) WC()->cart->total;  // or get_totals()['total']
    }

    $payment_request['total'] = array(
      'label' => get_bloginfo('name', 'display') . esc_html($this->total_label_suffix),
      'amount' => number_format($total_amount, 2, '.', ''),
      'pending' => false,
    );

    // Tax as a single top-level line (product + shipping tax); shipping stays in
    // shippingOptions. Matches build_payment_request() so the structure is
    // consistent when the Afterpay modal recalculates after a shipping change.
    if ($is_pay_for_order_page) {
      $order = wc_get_order($order_id);
      $tax_for_total = (float) $order->get_total_tax();
      $shipping_for_total = (float) $order->get_shipping_total();
    } else {
      $tax_for_total = (float) WC()->cart->get_total_tax();
      $shipping_for_total = (float) WC()->cart->get_shipping_total();
    }

    $payment_request['taxLineItems'] = $tax_for_total > 0
      ? array(
        array(
          'id' => 'taxItem1',
          'label' => __('Tax', 'squarewoosync'),
          'amount' => number_format($tax_for_total, 2, '.', ''),
        ),
      )
      : array();

    // Keep lineItems + tax + shipping === total.amount so Afterpay/Clearpay's
    // create-checkout doesn't reject the amount when the modal recalculates.
    $payment_request['lineItems'] = $this->reconcile_line_items_to_total(
      $payment_request['lineItems'],
      (float) $total_amount,
      $tax_for_total,
      $shipping_for_total
    );

    wp_send_json_success($payment_request);
  }

  /**
   * Returns location's state code by state name.
   *
   * @param string $country_code The country's 2 letter ISO 3166-1 alpha-2 code.
   * @param string $state_name   The full name of the state that is to be search for its code.
   *
   * @return string
   */
  public static function get_state_code_by_name($country_code = '', $state_name = '')
  {
    if (empty($country_code) || empty($state_name)) {
      return '';
    }

    $states = WC()->countries->get_states($country_code);

    /**
     * Check for valid country code that don't have list of states,
     * return state code as it is.
     */
    $countries = WC()->countries->get_countries();

    if (false === $states && isset($countries[$country_code])) {
      return $state_name;
    }

    if (is_array($states)) {
      /** Return the state code if $state_name already contains a valid state code. */
      if (isset($states[$state_name])) {
        return $state_name;
      }

      foreach ($states as $code => $name) {
        if ($name === $state_name) {
          return $code;
        }
      }
    }

    return '';
  }

  /**
   * Reset shipping and calculate the latest shipping options/package with the given address.
   *
   * If no address, use the store's base address as default.
   *
   * @since 2.3
   * @param array $address
   * @return void
   */
  public function calculate_shipping($address = array())
  {
    if (!WC()->cart) {
      throw new \Exception('Cart not available.');
    }

    WC()->shipping->reset_shipping();

    if ($address['countryCode']) {
      WC()->customer->set_location(strtoupper($address['countryCode']), $address['state'], $address['postalCode'], $address['city']);
      WC()->customer->set_shipping_location(strtoupper($address['countryCode']), $address['state'], $address['postalCode'], $address['city']);
    } else {
      WC()->customer->set_billing_address_to_base();
      WC()->customer->set_shipping_address_to_base();
    }

    WC()->customer->set_calculated_shipping(true);
    WC()->customer->save();

    $packages = array();
    $packages[0]['contents'] = WC()->cart->get_cart();
    $packages[0]['contents_cost'] = 0;
    $packages[0]['applied_coupons'] = WC()->cart->applied_coupons;
    $packages[0]['user']['ID'] = get_current_user_id();
    $packages[0]['destination']['country'] = $address['countryCode'];
    $packages[0]['destination']['state'] = $address['state'];
    $packages[0]['destination']['postcode'] = $address['postalCode'];
    $packages[0]['destination']['city'] = $address['city'];
    $packages[0]['destination']['address'] = $address['address'];
    $packages[0]['destination']['address_2'] = $address['address_2'];

    foreach (WC()->cart->get_cart() as $item) {
      if ($item['data']->needs_shipping()) {
        if (isset($item['line_total'])) {
          $packages[0]['contents_cost'] += $item['line_total'];
        }
      }
    }

    /**
     * Hook to filter shipping packages.
     *
     * @param array Array of shipping packages.
     * @since 2.3
     */
    $packages = apply_filters('woocommerce_cart_shipping_packages', $packages);

    WC()->shipping->calculate_shipping($packages);
  }

  /**
   * Updates shipping method in WC session
   *
   * @since 2.3
   * @param array $shipping_methods Array of selected shipping methods ids
   * @return void
   */
  public function update_shipping_method($shipping_methods)
  {
    $chosen_shipping_methods = WC()->session->get('chosen_shipping_methods');

    if (is_array($shipping_methods)) {
      foreach ($shipping_methods as $i => $value) {
        $chosen_shipping_methods[$i] = wc_clean($value);
      }
    }

    WC()->session->set('chosen_shipping_methods', $chosen_shipping_methods);
  }

  /**
   * Get the payment request object in an ajax request
   *
   * @since 2.3
   * @return void
   */
  public function ajax_get_payment_request()
  {
    check_ajax_referer('wc-square-get-payment-request', 'security');

    $payment_request = array();
    $context = !empty($_POST['context']) ? wc_clean(wp_unslash($_POST['context'])) : '';

    try {
      if ('product' === $context) {
        $product_id = !empty($_POST['product_id']) ? wc_clean(wp_unslash($_POST['product_id'])) : 0;
        $quantity = !empty($_POST['quantity']) ? wc_clean(wp_unslash($_POST['quantity'])) : 1;
        $attributes = !empty($_POST['attributes']) ? wc_clean(wp_unslash($_POST['attributes'])) : array();

        try {
          $payment_request = $this->get_product_payment_request($product_id, $quantity, $attributes);
        } catch (\Exception $e) {
          wp_send_json_error($e->getMessage());
        }
      } else {
        $payment_request = $this->get_payment_request_for_context($context);
      }

      if (empty($payment_request)) {
        /* translators: Context (product, cart, checkout or page) */
        throw new \Exception(sprintf(esc_html__('Empty payment request data for %s.', 'squarewoosync'), !empty($context) ? $context : 'page'));
      }
    } catch (\Exception $e) {
      wp_send_json_error($e->getMessage());
    }

    wp_send_json_success(wp_json_encode($payment_request));
  }

  /**
   * Build the payment request object for the given context (i.e. product, cart or checkout page)
   *
   * Payment request objects are used by the Payments and need to be in a specific format.
   * Reference: https://developer.squareup.com/docs/api/paymentform#paymentform-paymentrequestobjects
   *
   * @since 2.3
   * @param string $context
   * @return array
   */
  public function get_payment_request_for_context($context)
  {
    // Ignoring nonce verification checks as it is already handled in the parent function.
    $payment_request = array();

    $is_pay_for_order_page = isset($_POST['is_pay_for_order_page']) ? 'true' === sanitize_text_field(wp_unslash($_POST['is_pay_for_order_page'])) : is_wc_endpoint_url('order-pay');  // phpcs:ignore WordPress.Security.NonceVerification.Missing
    $order_id = isset($_POST['order_id']) ? (int) sanitize_text_field(wp_unslash($_POST['order_id'])) : absint(get_query_var('order-pay'));  // phpcs:ignore WordPress.Security.NonceVerification.Missing

    switch ($context) {
      case 'product':
        try {
          $payment_request = $this->get_product_payment_request(get_the_ID());
        } catch (\Exception $e) {
          error_log($e);
        }
        break;

      case 'cart':
      case 'checkout':
        if (is_wc_endpoint_url('order-pay') || $is_pay_for_order_page) {
          $order = wc_get_order($order_id);
          $payment_request = $this->build_payment_request(
            $order->get_total(),
            array(
              'order_id' => $order_id,
              'is_pay_for_order_page' => $is_pay_for_order_page,
            )
          );
        } elseif (isset(WC()->cart)) {
          WC()->cart->calculate_totals();
          $payment_request = $this->build_payment_request(WC()->cart->total);
        }

        break;
      case 'account':
        $user_id = get_current_user_id();
        if ($user_id) {
          $billing_info = array(
            'billing_address_1' => get_user_meta($user_id, 'billing_address_1', true),
            'billing_address_2' => get_user_meta($user_id, 'billing_address_2', true),
            'billing_city' => get_user_meta($user_id, 'billing_city', true),
            'billing_state' => get_user_meta($user_id, 'billing_state', true),
            'billing_postcode' => get_user_meta($user_id, 'billing_postcode', true),
            'billing_country' => get_user_meta($user_id, 'billing_country', true),
          );
          // Pass $0.01 as the amount with no additional line items or shipping options.
          $payment_request = $this->build_payment_request(0.01, array('billing_info' => $billing_info, 'context' => 'account'));
        } else {
          throw new \Exception(__('Unable to retrieve customer billing information.', 'squarewoosync'));
        }
        break;
    }

    return $payment_request;
  }

  /**
   * Checks the cart to see if Square Digital Wallets is allowed to purchase all cart items.
   *
   * @since 2.3
   * @return bool
   */
  public function allowed_for_cart()
  {
    if (!WC()->cart) {
      throw new \Exception('Cart not available.');
    }
    foreach (WC()->cart->get_cart() as $cart_item_key => $cart_item) {
      /**
       * Hook to filter cart item product.
       *
       * @param array  $cart_item['data] Product object.
       * @param array  $cart_item        Cart item.
       * @param string $cart_item_key    Cart item key.
       * @since 2.3
       */
      $_product = apply_filters('woocommerce_cart_item_product', $cart_item['data'], $cart_item, $cart_item_key);

      if (!in_array($_product->get_type(), $this->supported_product_types(), true)) {
        return false;
      }

      // Trial subscriptions with shipping are not supported
      if (class_exists('WC_Subscriptions_Cart') && class_exists('WC_Subscriptions_Product') && \WC_Subscriptions_Cart::cart_contains_subscription() && $_product->needs_shipping() && \WC_Subscriptions_Product::get_trial_length($_product) > 0) {
        return false;
      }

      // Pre Orders compatibility where we don't support charge upon release.
      if (class_exists('WC_Pre_Orders_Cart') && class_exists('WC_Pre_Orders_Product') && \WC_Pre_Orders_Cart::cart_contains_pre_order() && \WC_Pre_Orders_Product::product_is_charged_upon_release(\WC_Pre_Orders_Cart::get_pre_order_product())) {
        return false;
      }
    }

    return true;
  }

  /**
   * Returns a list the supported product types that can be used to purchase a digital wallet
   *
   * @since 2.3
   * @return array
   */
  public function supported_product_types()
  {
    /**
     * Hook to filter array of post types that can support digital wallets.
     *
     * @param array Array of supported post types.
     * @since 2.3
     */
    return apply_filters(
      'wc_square_digital_wallets_supported_product_types',
      array(
        'simple',
        'variable',
        'variation',
        'booking',
        'bundle',
        'composite',
        'mix-and-match',
      )
    );
  }

  /**
   * Build a payment request object to be sent to Payments on the product page
   *
   * Documentation: https://developer.squareup.com/docs/api/paymentform#paymentform-paymentrequestobjects
   *
   * @since 2.3
   * @param int $product_id
   * @param bool $add_to_cart - whether or not the product needs to be added to the cart before building the payment request
   * @return array
   */
  public function get_product_payment_request($product_id = 0, $quantity = 1, $attributes = array(), $add_to_cart = false)
  {
    $data = array();
    $items = array();
    $product_id = !empty($product_id) ? $product_id : get_the_ID();
    $product = wc_get_product($product_id);
    $variation_id = 0;

    if (!is_a($product, 'WC_Product')) {
      /* translators: product ID */
      throw new \Exception(sprintf(esc_html__('Product with the ID (%d) cannot be found.', 'squarewoosync'), absint($product_id)));
    }

    $quantity = $product->is_sold_individually() ? 1 : $quantity;

    if ('variable' === $product->get_type() && !empty($attributes)) {
      $data_store = \WC_Data_Store::load('product');
      $variation_id = $data_store->find_matching_product_variation($product, $attributes);

      if (!empty($variation_id)) {
        $product = wc_get_product($variation_id);
      }
    }

    if (!$product->has_enough_stock($quantity)) {
      /* translators: 1: product name 2: quantity in stock */
      throw new \Exception(sprintf(esc_html__('You cannot add that amount of "%1$s"; to the cart because there is not enough stock (%2$s remaining).', 'squarewoosync'), esc_html($product->get_name()), esc_html(wc_format_stock_quantity_for_display($product->get_stock_quantity(), $product))));
    }

    if (!$product->is_purchasable()) {
      /* translators: 1: product name */
      throw new \Exception(sprintf(esc_html__('You cannot purchase "%1$s" because it is currently not available.', 'squarewoosync'), esc_html($product->get_name())));
    }

    if ($add_to_cart) {
      WC()->cart->empty_cart();
      WC()->cart->add_to_cart($product->get_id(), $quantity, $variation_id, $attributes);

      WC()->cart->calculate_totals();
      return $this->build_payment_request(WC()->cart->total);
    }

    $amount = number_format($quantity * $product->get_price(), 2, '.', '');
    $quantity_label = 1 < $quantity ? ' x ' . $quantity : '';

    $items[] = array(
      'label' => $product->get_name() . $quantity_label,
      'amount' => $amount,
      'pending' => false,
    );

    if (wc_tax_enabled()) {
      $items[] = array(
        'label' => __('Tax', 'squarewoosync'),
        'amount' => '0.00',
        'pending' => false,
      );
    }

    $data['requestShippingContact'] = $product->needs_shipping();
    $data['lineItems'] = $items;

    return $this->build_payment_request($amount, $data);
  }

  /**
   * Build the PaymentRequest object that includes shipping, line items, and the grand total.
   *
   * @param array $data Additional data controlling how the request is built.
   * @return array
   * @throws \Exception
   */
  public function build_payment_request($data = [], $extra_data = [])
  {
    // Backwards-compatible signature handling. Historically this was called as
    // build_payment_request($amount, $data) and also build_payment_request($amount).
    // The amount is never used (totals are recomputed from the cart/order below),
    // but passing a scalar as $data previously corrupted the request via
    // wp_parse_args (producing junk keys like "33_60" => ""). Normalise here:
    //   - if $data is not an array, treat it as the legacy amount and discard it;
    //   - if a second array arg was supplied, use it as the real $data.
    if (!is_array($data)) {
      $data = is_array($extra_data) ? $extra_data : [];
    } elseif (is_array($extra_data) && !empty($extra_data)) {
      $data = array_merge($extra_data, $data);
    }

    if (!WC()->cart) {
      throw new \Exception('Cart not available.');
    }

    $is_pay_for_order_page = !empty($data['is_pay_for_order_page']) ? $data['is_pay_for_order_page'] : false;
    $order_id = !empty($data['order_id']) ? $data['order_id'] : 0;

    // Check if wallet shipping collection is enabled (default: yes)
    $wallet_collect_shipping = $this->get_option('wallet_collect_shipping', 'yes') === 'yes';

    // Check if shipping is needed.
    $request_shipping_address = false;
    if (!$is_pay_for_order_page && $wallet_collect_shipping) {
      $request_shipping_address = WC()->cart->needs_shipping();
    }

    // Base country & currency
    $default_country = get_option('woocommerce_default_country', 'AU');
    $country_bits = explode(':', $default_country);
    $country_only = strtoupper($country_bits[0]);
    $currency_code = get_woocommerce_currency() ?: 'AUD';

    // Merge defaults.
    $data = wp_parse_args(
      $data,
      [
        // For Afterpay, Apple Pay, Google Pay, etc.
        'requestShippingAddress' => $request_shipping_address,
        'requestShippingContact' => $request_shipping_address,
        'requestEmailAddress' => true,
        'requestBillingContact' => true,
        'countryCode' => $country_only,
        'currencyCode' => $currency_code,
      ]
    );

    // If shipping is needed, build out shipping options, each with:
    //  - 'amount' => Just the shipping cost
    //  - 'total.amount' => The entire cart total if that shipping method is selected
    if ($data['requestShippingAddress']) {
      $shipping_options = [];

      // Store original shipping method selection for sorting purposes only
      $original_chosen_methods = WC()->session->get('chosen_shipping_methods');

      // Single calculate_totals() call - avoids multiple TaxJar API calls
      WC()->cart->calculate_totals();

      // Extract base values once - these won't change during the loop
      $base_totals = WC()->cart->get_totals();
      $base_cart_total = isset($base_totals['total']) ? (float) $base_totals['total'] : 0.0;
      $original_shipping = isset($base_totals['shipping_total']) ? (float) $base_totals['shipping_total'] : 0.0;
      // NOTE: WC()->cart->get_totals() uses the key 'shipping_tax' (NOT
      // 'shipping_tax_total'). Reading the wrong key returned 0, which made the
      // per-method total double-count shipping tax (e.g. £33.60 shown as £35.60).
      $original_ship_tax = isset($base_totals['shipping_tax']) ? (float) $base_totals['shipping_tax'] : 0.0;

      $packages = WC()->shipping->get_packages();

      if (!empty($packages[0]['rates'])) {
        foreach ($packages[0]['rates'] as $method) {
          // Get shipping cost & taxes for this method from the rate object
          $shipping_cost = (float) $method->cost;
          $shipping_tax = !empty($method->taxes) ? array_sum($method->taxes) : 0.0;

          // Calculate cart total mathematically - NO calculate_totals() call needed!
          // Product taxes remain constant, only shipping cost/tax changes.
          $cart_total_for_method = $this->calculate_cart_total_for_shipping_method(
            $base_cart_total,
            $original_shipping,
            $original_ship_tax,
            $shipping_cost,
            $shipping_tax
          );

          // Build the shipping option array.
          // No per-option taxLineItems here: all tax (including shipping tax) is
          // carried once in the top-level taxLineItems below. Repeating shipping
          // tax here double-counted it in the Afterpay/Clearpay breakdown.
          $shipping_options[] = [
            'id' => $method->id,  // e.g. "flat_rate:1"
            'label' => $method->get_label(),
            'amount' => number_format($shipping_cost, 2, '.', ''),  // shipping-only cost
            // Show the total cart price if this shipping method is selected
            'total' => [
              'label' => 'Total',
              'amount' => number_format($cart_total_for_method, 2, '.', ''),
            ],
          ];
        }
      }

      // NO restore recalculation needed - session was never modified in the loop!

      // Pin the top-level total to a specific shipping method, mirroring
      // ajax_recalculate_totals(). Without this, the initial request's total was
      // read from whatever method WooCommerce happened to have chosen in the
      // session (for a fresh multi-rate package that defaults to the FIRST /
      // most expensive rate), while the option shown as selected could be a
      // cheaper one — so wallets that render the initial total WITHOUT firing
      // the shipping-address recalc (Google Pay) displayed an amount that
      // didn't match the selected shipping option (e.g. £84.90 against a £17.75
      // "signed" option instead of the correct £75.30), with the mismatch
      // silently absorbed by the reconcile "Adjustment" line.
      //
      // Priority: (1) the method the cart already has, if still offered;
      // otherwise (2) the CHEAPEST available option (free shipping wins).
      if (!empty($shipping_options)) {
        $available_ids = wp_list_pluck($shipping_options, 'id');
        $chosen_method_id = !empty($original_chosen_methods[0]) ? $original_chosen_methods[0] : '';

        if (!empty($chosen_method_id) && in_array($chosen_method_id, $available_ids, true)) {
          $selected_id = $chosen_method_id;
        } else {
          $selected_id = $shipping_options[0]['id'];
          $lowest_amount = null;
          foreach ($shipping_options as $option) {
            $option_amount = (float) $option['amount'];
            if (null === $lowest_amount || $option_amount < $lowest_amount) {
              $lowest_amount = $option_amount;
              $selected_id = $option['id'];
            }
          }
        }

        $this->update_shipping_method(array($selected_id));
        WC()->cart->calculate_totals();

        // Keep the selected method first so the wallet highlights it and the
        // displayed selection matches the total computed below.
        usort($shipping_options, function ($a, $b) use ($selected_id) {
          if ($a['id'] === $selected_id) {
            return -1;
          }
          if ($b['id'] === $selected_id) {
            return 1;
          }
          return 0;
        });
      }

      $data['shippingOptions'] = $shipping_options;
    }

    // Now that we've restored the original method, get the final cart total
    // which includes items, shipping, taxes, fees, discounts, etc.
    $restored_totals = WC()->cart->get_totals();
    $final_cart_total = isset($restored_totals['total']) ? (float) $restored_totals['total'] : 0.0;

    // Build the top-level PaymentRequest total
    $data['total'] = [
      // E.g. "Your Site — Total"
      'label' => get_bloginfo('name', 'display') . $this->total_label_suffix,
      'amount' => number_format($final_cart_total, 2, '.', ''),
      'pending' => false,
    ];

    // Line items = products (+ discounts/fees) only, pre-tax. Shipping comes
    // from shippingOptions, tax from taxLineItems (Square's model:
    // total = lineItems + taxLineItems + selected shipping).
    $data['lineItems'] = $this->build_payment_request_line_items();

    // All cart tax (product tax + shipping tax) as a single top-level line.
    $total_tax = (float) WC()->cart->get_total_tax();
    $data['taxLineItems'] = $total_tax > 0
      ? [
        [
          'id' => 'taxItem1',
          'label' => __('Tax', 'squarewoosync'),
          'amount' => number_format($total_tax, 2, '.', ''),
        ],
      ]
      : [];

    // Shipping amount that is part of the grand total (the currently chosen
    // method). When shipping isn't collected, this is 0.
    $shipping_for_total = (float) WC()->cart->get_shipping_total();

    // Final safety net: ensure lineItems + tax + shipping == total to the penny
    // (covers tax-inclusive rounding, discounts already baked into line totals,
    // etc.), so Afterpay/Clearpay's create-checkout amount matches exactly.
    $data['lineItems'] = $this->reconcile_line_items_to_total(
      $data['lineItems'],
      (float) $final_cart_total,
      $total_tax,
      $shipping_for_total
    );

    return $data;
  }

  /**
   * Ensure lineItems + tax + shipping exactly equals the payment request total.
   *
   * Square's BNPL (Afterpay/Clearpay) computes the checkout amount as
   *   total = sum(lineItems) + sum(taxLineItems) + selected shippingOption
   * and rejects the request if that doesn't equal total.amount. Because we now
   * carry tax in taxLineItems and shipping in shippingOptions (NOT as line
   * items), this reconciles products(+discounts/fees) + tax + shipping against
   * the authoritative WooCommerce grand total and appends a small "Adjustment"
   * line for any residual. This is intentionally tax-setting agnostic: it works
   * for tax-inclusive and tax-exclusive stores, no-tax stores (tax = 0), and
   * with or without shipping tax, because it only ever balances against
   * WC()->cart total. Any rounding from inclusive pricing lands in Adjustment.
   *
   * @param array $line_items   Product line items (pre-tax) plus discounts/fees.
   * @param float $total_amount The authoritative grand total to match.
   * @param float $tax_amount   Total tax carried in taxLineItems (default 0).
   * @param float $shipping_amount Shipping carried in shippingOptions (default 0).
   * @return array The reconciled line items.
   */
  private function reconcile_line_items_to_total($line_items, $total_amount, $tax_amount = 0.0, $shipping_amount = 0.0)
  {
    if (!is_array($line_items)) {
      return $line_items;
    }

    $sum = (float) $tax_amount + (float) $shipping_amount;
    foreach ($line_items as $item) {
      if (isset($item['amount'])) {
        $sum += (float) $item['amount'];
      }
    }

    // Compare in integer cents to avoid float comparison noise.
    $diff_cents = (int) round(($total_amount - $sum) * 100);

    if (0 !== $diff_cents) {
      $line_items[] = array(
        'label'   => __('Adjustment', 'squarewoosync'),
        'amount'  => number_format($diff_cents / 100, 2, '.', ''),
        'pending' => false,
      );
    }

    return $line_items;
  }

  /**
   * Returns cart totals in an array format
   *
   * @since 2.3
   * @throws \Exception if no cart is found
   * @return array
   */
  public function get_cart_totals()
  {
    if (!isset(WC()->cart)) {
      throw new \Exception('Cart data cannot be found.');
    }

    return array(
      'subtotal' => WC()->cart->subtotal_ex_tax,
      'discount' => WC()->cart->get_cart_discount_total(),
      'shipping' => WC()->cart->shipping_total,
      'fees' => WC()->cart->fee_total,
      'taxes' => WC()->cart->tax_total + WC()->cart->shipping_tax_total,
    );
  }

  /**
   * Calculate cart total for a shipping method without triggering calculate_totals().
   *
   * This optimization avoids triggering expensive tax API calls (e.g., TaxJar)
   * for each shipping method. Product taxes remain constant regardless of shipping
   * method, so we only need to adjust for the shipping cost/tax difference.
   *
   * @since 8.9.9
   * @param float $base_cart_total     The current cart total with original shipping.
   * @param float $original_shipping   The original shipping cost (excl. tax).
   * @param float $original_ship_tax   The original shipping tax amount.
   * @param float $new_shipping_cost   The new shipping method's cost (excl. tax).
   * @param float $new_shipping_tax    The new shipping method's tax amount.
   * @return float The computed cart total with the new shipping method.
   */
  private function calculate_cart_total_for_shipping_method(
    $base_cart_total,
    $original_shipping,
    $original_ship_tax,
    $new_shipping_cost,
    $new_shipping_tax
  ) {
    return $base_cart_total
         - $original_shipping
         - $original_ship_tax
         + $new_shipping_cost
         + $new_shipping_tax;
  }

  public function build_payment_request_line_items($totals = array())
  {
    // If no totals are provided, get them from the cart.
    $totals = empty($totals) ? $this->get_cart_totals() : $totals;
    $line_items = array();
    $order_id = isset($_POST['order_id']) ? (int) sanitize_text_field(wp_unslash($_POST['order_id'])) : absint(get_query_var('order-pay'));  // phpcs:ignore WordPress.Security.NonceVerification.Missing

    // Determine whether we are working with an order or the current cart
    if ($order_id) {
      $order = wc_get_order($order_id);
      $iterable = $order->get_items();
    } else {
      $iterable = WC()->cart->get_cart();
    }

    // Iterate through the items and build the line items array
    foreach ($iterable as $item) {
      $quantity = $order_id ? $item->get_quantity() : $item['quantity'];
      $amount = $order_id ? $item->get_total() : $item['line_total'];

      // Add a line item for each product
      $line_items[] = array(
        'label' => $order_id ? $item->get_name() : $item['data']->get_name(),
        'amount' => number_format($amount, 2, '.', ''),
        'pending' => false,
      );
    }

    // NOTE: Shipping and Tax are intentionally NOT added as line items.
    // Square's PaymentRequest model is:
    //   total = lineItems + taxLineItems + selected shippingOption
    // so shipping belongs in shippingOptions and tax belongs in the top-level
    // taxLineItems. Adding them here as well double-counted them in the
    // Afterpay/Clearpay breakdown (e.g. shipping VAT counted twice).

    // Add discount line item if applicable
    if (isset($totals['discount']) && $totals['discount'] > 0) {
      $line_items[] = array(
        'label' => __('Discount', 'squarewoosync'),
        'amount' => '-' . number_format(abs($totals['discount']), 2, '.', ''),  // Ensure discount is negative
        'pending' => false,
      );
    }

    // Add fees line item if applicable
    if (isset($totals['fees']) && $totals['fees'] > 0) {
      $line_items[] = array(
        'label' => __('Fees', 'squarewoosync'),
        'amount' => number_format($totals['fees'], 2, '.', ''),
        'pending' => false,
      );
    }

    return $line_items;
  }

  /**
   * Ajax callback to return payment token by token ID.
   *
   * @since 4.2.0
   */
  public function get_token_by_id()
  {
    $nonce = isset($_GET['nonce']) ? sanitize_text_field(wp_unslash($_GET['nonce'])) : false;

    if (!wp_verify_nonce($nonce, 'payment_token_nonce')) {
      wp_send_json_error(esc_html__('Nonce verification failed.', 'squarewoosync'));
    }

    $token_id = isset($_GET['token_id']) ? absint(wp_unslash($_GET['token_id'])) : false;

    if (!$token_id) {
      wp_send_json_error(esc_html__('Token ID missing.', 'squarewoosync'));
    }

    $token_obj = \WC_Payment_Tokens::get($token_id);

    if (is_null($token_obj)) {
      wp_send_json_error(esc_html__('No payment token exists for this ID.', 'squarewoosync'));
    }

    wp_send_json_success($token_obj->get_token());
  }

  public function payment_fields()
  {
    // Display saved cards from Square for logged-in users (checkout only)
    if ($this->supports('tokenization') && is_user_logged_in() && !is_account_page()) {
      $cardManager = new SquareCardManager();
      $cards = $cardManager->list_cards(get_current_user_id());
      if (!empty($cards)) {
        $this->render_square_saved_cards($cards);
      }
    }

    if (is_account_page()) {
      // Render Add Payment Method form on My Account page
      $this->render_add_payment_method_form();
    } else {
      // Render the credit card fields on Checkout page
      $this->render_checkout_payment_form();
      // Display the 'Save payment method' checkbox only on Checkout page
      if (
        !class_exists('WC_Subscriptions_Cart') ||
        !\WC_Subscriptions_Cart::cart_contains_subscription()
      ) {
        if ($this->supports('tokenization') && is_user_logged_in()) {
          $this->save_payment_method_checkbox();
        }
      }
    }
  }

  /**
   * Render the Add Payment Method form on My Account page.
   */
  private function render_add_payment_method_form()
  {
    $nonce_sec = wp_create_nonce('sws_add_payment_method');

?>
    <form id="add-payment-form">
      <input type="hidden" name="nonce_sec" value="<?php echo esc_attr($nonce_sec); ?>">
      <div id="square-credit-card-fields">
        <div class="wallets-container square-wallets-container" style="display: none; column-gap: 1rem; margin-bottom: 1rem; flex-wrap: wrap;">
          <div id="google-pay-button" style="display: none;"></div>
          <div id="apple-pay-button" class="apple-pay-button squaresync-wallet-buttons" role="button" style="height: 40px; width: 240px; display: none;">
            <span class="text"></span>
            <span class="logo"></span>
          </div>
        </div>

        <div id="card-container"></div>
      </div>

      <div id="payment-loader" style="display: none;">
        <div class="loader">Verifying, please wait...</div>
      </div>
      <div style="color: red;" id="payment-status-container"></div>
    </form>
  <?php
  }

  /**
   * Render the Checkout Payment Form.
   */
  private function render_checkout_payment_form()
  {
  ?>
    <div id="payment-form">
      <div class="wallets-container square-wallets-container" style="display: none; column-gap: 1rem; margin-bottom: 1rem; flex-wrap: wrap;">
        <div id="afterpay-button" style="display: none;"></div>
        <div id="google-pay-button" style="display: none;"></div>
        <div id="apple-pay-button" class="apple-pay-button squaresync-wallet-buttons" role="button" style="height: 40px; width: 240px; display: none;">
          <span class="text"></span>
          <span class="logo"></span>
        </div>
      </div>

      <div id="card-container"></div>
      </div>
    <div id="payment-loader" style="display: none;">
      <div class="loader">Verifying, please wait...</div>
    </div>
    <div style="color: red;" id="payment-status-container"></div>
<?php
  }

  public function process_payment($order_id)
  {
    error_log("[SquareSync Gateway] Starting payment processing for Order #{$order_id}");

    try {
      $order = wc_get_order($order_id);

      error_log("[SquareSync Gateway] Order #{$order_id}: Order object retrieved, total: " . $order->get_total());

      $squareHelper = new SquareHelper();
      $ordersController = new OrdersController();
      $multiplier = $ordersController->get_currency_multiplier($order->get_currency());
      $user_id = $order->get_user_id();
      $locationId = $ordersController->getLocationId($order);

      // 1) Payment token from POST if using a saved card or new token
      $token_id = isset($_POST['wc-' . $this->id . '-payment-token'])
        ? wc_clean($_POST['wc-' . $this->id . '-payment-token'])
        : '';

      /**
       * ------------------------------------------------
       * FORCE TOKENIZATION IF ORDER CONTAINS SUBSCRIPTION
       * ------------------------------------------------
       */
      if (
        class_exists('WC_Subscriptions') &&
        wcs_order_contains_subscription($order)  // If the order has a subscription
      ) {
        // If they're NOT using an existing saved token (i.e. $token_id = '' or 'new'),
        // force "save payment method" so that a new token is created.
        if (empty($token_id) || 'new' === $token_id) {
          $_POST['wc-' . $this->id . '-new-payment-method'] = 'true';
          $_POST['wc-squaresync_credit-new-payment-method'] = '1';
        }
      }

      // Gather potential tokens from POST
      $square_verification_token = sanitize_text_field(
        $_POST['square_verification_token']
          ?? ($_POST['wc-squaresync_credit-buyer-verification-token'] ?? '')
      );
      $square_payment_token = sanitize_text_field(
        $_POST['square_payment_token']
          ?? ($_POST['wc-squaresync_credit-payment-nonce'] ?? '')
      );

      // Debug logs removed - wallet payment processing

      // We'll keep a reference to the WC_Payment_Token_CC object if it exists
      $payment_token = null;
      $square_token = '';

      // 2) Determine if order total is > 0
      $total_amount = intval(round($order->get_total() * $multiplier));
      $currency = $order->get_currency();

      // If user chose an existing saved card, use it
      if ($token_id && $token_id !== 'new') {
        // New flow: token_id is a Square card ID directly (e.g. ccof:xxxx)
        if (!is_numeric($token_id)) {
          $square_token = $token_id;
        } else {
          // Backward compat: numeric token_id is a WC Payment Token ID
          $payment_token = \WC_Payment_Tokens::get($token_id);
          if (!$payment_token || $payment_token->get_user_id() !== get_current_user_id()) {
            wc_add_notice(__('Invalid payment method. Please try again.', 'squarewoosync'), 'error');
            return;
          }
          $square_token = $payment_token->get_token();
        }
      } else {
        // New payment method with square_payment_token
        $square_token = $square_payment_token;
        if (empty($square_token) && $total_amount > 0) {
          // If we have a total > 0 but no token, that's an error
          return $this->handle_error($order_id, 'Payment token is missing.');
        }
      }

      // 3) Retrieve or create the Square customer ID
      error_log("[SquareSync Gateway] Order #{$order_id}: Retrieving or creating Square customer");
      $square_customer_id = $ordersController->getOrCreateSquareCustomer($order, $squareHelper);
      if (!$square_customer_id) {
        error_log("[SquareSync Gateway] WARNING: Square customer ID not available for Order #{$order_id}");
      } else {
        error_log("[SquareSync Gateway] Order #{$order_id}: Square customer ID: {$square_customer_id}");
      }
      if ($user_id) {
        update_user_meta($user_id, 'square_customer_id', $square_customer_id);
      }

      // 4) Create the Square order immediately
      error_log("[SquareSync Gateway] Order #{$order_id}: Creating Square order");
      $square_order_response = $this->attempt_create_square_order(
        $ordersController,
        $order,
        $square_customer_id,
        $squareHelper,
        $order_id,
        $locationId
      );
      if (!$square_order_response) {
        error_log("[SquareSync Gateway] WARNING: Square order could not be created for Order #{$order_id}");
      } else {
        error_log("[SquareSync Gateway] Order #{$order_id}: Square order created successfully");
      }

      /*
       * --------------------------------------------------------------------
       *  RECONCILE  Woo (inc-tax)  ↔  Square net_amount_due (inc-tax)
       * ------------------------------------------------------------------
       */

      /* 0. Quick exit if we never got a valid $square_order_response */
      if (
        empty($square_order_response['success']) ||
        empty($square_order_response['data']['order']['id'])
      ) {
        // $total_amount = $order->get_total() in cents. Leave it alone.
      } else {  // ─────────────────────────── Square order does exist ───────────

        /* 1. Square's current net_amount_due (inclusive, in cents).
         *    Note: the previous "effective tax-factor" calc that lived here
         *    has been removed. It computed
         *      $tax_factor = 1 + (woo_tax_total / (woo_total_inc - woo_tax_total))
         *    but the result was never read anywhere — and on any order where
         *    woo_total_inc happened to equal woo_tax_total (which can occur
         *    in tax-inclusive stores when a gift card or loyalty fee covers
         *    the entire NET items value, e.g. £60 GC on a £60.13 inc-VAT
         *    cart) the denominator hits zero and PHP 8 throws
         *    DivisionByZeroError, fataling out checkout. Leaving it as
         *    dead code was a landmine.
         */
        $sq_net = (int) $square_order_response['data']['order']['net_amount_due_money']['amount'];

        /* 3. Woo's amount we expect to collect (inclusive, in cents). */
        $tip_amount_for_delta = $ordersController->extractTipAmount($order);
        $tip_amount_cents_for_delta = (int) round($tip_amount_for_delta * $multiplier);
        $woo_due_inc = (int) round($total_amount - $tip_amount_cents_for_delta);

        /* 4. Inclusive delta → applied 1-for-1 */
        $delta_inc = $woo_due_inc - $sq_net;  // +ve = Square short

        if ($delta_inc !== 0) {
          $patch = ($delta_inc > 0)
            ? ['service_charges' => [[
              'uid' => 'rounding-surcharge',
              'name' => 'Rounding Adjustment (+)',
              'scope' => 'ORDER',
              'calculation_phase' => 'TOTAL_PHASE',
              'amount_money' => [
                'amount' => $delta_inc,
                'currency' => $currency,
              ],
              'taxable' => false,
            ]]]
            : ['discounts' => [[
              'uid' => 'rounding-discount',
              'name' => 'Rounding Adjustment (-)',
              'amount_money' => [
                'amount' => abs($delta_inc),
                'currency' => $currency,
              ],
              'scope' => 'ORDER',
            ]]];

          /* Push the adjustment back to Square */
          $square_order_response = $squareHelper->square_api_request(
            '/orders/' . $square_order_response['data']['order']['id'],
            'PUT',
            [
              'idempotency_key' => wp_generate_uuid4(),
              'order' => $patch + [
                'location_id' => $locationId,
                'version' => $square_order_response['data']['order']['version'],
              ],
            ]
          );
        }

        /* 5. Fetch the authoritative total from Square */
        $sq_net = (int) ($square_order_response['data']['order']['net_amount_due_money']['amount'] ?? 0);
        $total_amount = max(0, $sq_net);
      }
      /* ───────────────────────────────────────────────────────────────────── */

      // Extract tip amount from order fees for proper tip reporting
      $tip_amount = $ordersController->extractTipAmount($order);
      $tip_amount_cents = (int) round($tip_amount * $multiplier);

      error_log("[SquareSync Gateway] Order #{$order_id}: Processing standard payment");

      // Prepare single payment data
      $payment_data = $this->prepare_payment_data(
        $square_token,
        $order_id,
        $total_amount,
        $currency,
        $square_customer_id,
        $locationId,
        $square_order_response,
        $tip_amount_cents
      );

      if (!empty($square_verification_token)) {
        $payment_data['verification_token'] = $square_verification_token;
        error_log("[SquareSync Gateway] Order #{$order_id}: Verification token included");
      }

      // Charge
      error_log("[SquareSync Gateway] Order #{$order_id}: Sending payment request to Square (Amount: {$total_amount} {$currency})");
      $payment_response = $squareHelper->square_api_request('/payments', 'POST', $payment_data, null, false);
      if (!$this->validate_payment_response($payment_response, $order_id)) {
        // if fail => handle error
        $error_message = 'Square payment failed.';
        if (isset($payment_response['error'])) {
          $error_message = $payment_response['error'];
        }

        // Cancel the Square order if it was created to prevent orphaned orders
        if (isset($square_order_response['data']['order']['id'])) {
          $square_order_id = $square_order_response['data']['order']['id'];

          // Fetch the latest version of the order before cancelling
          // The version may have changed due to rounding adjustments
          $latest_order = $squareHelper->square_api_request("/orders/{$square_order_id}", 'GET');

          if (isset($latest_order['data']['order']['version'])) {
            $current_version = $latest_order['data']['order']['version'];

            // Cancel all fulfillments first (required by Square before order can be cancelled)
            if (isset($latest_order['data']['order']['fulfillments']) && is_array($latest_order['data']['order']['fulfillments'])) {
              $fulfillments_to_cancel = [];

              foreach ($latest_order['data']['order']['fulfillments'] as $fulfillment) {
                if (isset($fulfillment['uid']) && isset($fulfillment['state']) && $fulfillment['state'] !== 'CANCELED') {
                  $fulfillments_to_cancel[] = [
                    'uid' => $fulfillment['uid'],
                    'state' => 'CANCELED'
                  ];
                }
              }

              // Cancel all fulfillments in a single request
              if (!empty($fulfillments_to_cancel)) {
                $fulfillment_cancel_result = $squareHelper->square_api_request(
                  "/orders/{$square_order_id}",
                  'PUT',
                  [
                    'idempotency_key' => wp_generate_uuid4(),
                    'order' => [
                      'version' => $current_version,
                      'location_id' => $locationId,
                      'fulfillments' => $fulfillments_to_cancel
                    ]
                  ]
                );

                // Update version after fulfillment cancellation
                if (isset($fulfillment_cancel_result['data']['order']['version'])) {
                  $current_version = $fulfillment_cancel_result['data']['order']['version'];
                }
              }
            }

            // Now cancel the order itself
            $cancel_result = $squareHelper->square_api_request(
              "/orders/{$square_order_id}",
              'PUT',
              [
                'order' => [
                  'version' => $current_version,
                  'state' => 'CANCELED',
                  'location_id' => $locationId
                ]
              ]
            );
          }
        }

        return $this->handle_error($order_id, $error_message);
      }

      // success => finalize
      $payment_id = $payment_response['data']['payment']['id'];
      error_log("[SquareSync Gateway] Order #{$order_id}: Payment successful - Square Payment ID: {$payment_id}");

      // Save new card if requested
      if (
        (isset($_POST['wc-' . $this->id . '-new-payment-method']) && 'true' === $_POST['wc-' . $this->id . '-new-payment-method']) ||
        (isset($_POST['wc-squaresync_credit-new-payment-method']) && '1' === $_POST['wc-squaresync_credit-new-payment-method'])
      ) {
        if (empty($token_id) || $token_id === 'new') {
          $card_response = $this->save_card_on_square($payment_id, $square_customer_id);
          if (!$card_response['success']) {
            wc_add_notice(__('There was a problem saving your payment method.', 'squarewoosync'), 'error');
          } else {
            $card_data = $card_response['data']['card'];
            $square_token = $card_data['id'];
            $order->update_meta_data('_square_card_id', $square_token);
            $order->save();
            // Invalidate card cache so new card appears immediately
            $cardManager = new SquareCardManager();
            $cardManager->invalidate_cache(get_current_user_id());
          }
        }
      }

      // finalize
      error_log("[SquareSync Gateway] Order #{$order_id}: Finalizing order payment");
      $this->finalize_order_payment($order, $payment_response, $square_order_response, $total_amount);

      // Handle subscriptions (attach Square card ID directly)
      if (class_exists('WC_Subscriptions') && wcs_order_contains_subscription($order)) {
        if (!empty($square_token)) {
          $subscriptions = wcs_get_subscriptions_for_order($order);

          foreach ($subscriptions as $subscription) {
            $subscription->update_meta_data('_square_card_id', $square_token);
            $subscription->update_meta_data('_payment_method_token', $square_token);
            $subscription->set_payment_method($this->id);
            $subscription->save();
          }
        }
      }

      // Clear the cart
      WC()->cart->empty_cart();

      error_log("[SquareSync Gateway] Order #{$order_id}: Payment processing completed successfully");
      return ['result' => 'success', 'redirect' => $this->get_return_url($order)];
    } catch (\Exception $e) {
      error_log("[SquareSync Gateway] Order #{$order_id}: Exception occurred during payment processing - " . $e->getMessage());
      error_log("[SquareSync Gateway] Order #{$order_id}: Stack trace: " . $e->getTraceAsString());
      return $this->handle_exception($order_id, $e);
    }
  }

  private function check_net_amount_due($square_order_response, $total_amount, $currency, $order_id)
  {
    $net_amount_due = $square_order_response['data']['order']['net_amount_due_money']['amount'] ?? 0;
    $net_currency = $square_order_response['data']['order']['net_amount_due_money']['currency'] ?? '';

    if ($net_amount_due != $total_amount || $net_currency != $currency) {
      error_log("Warning: Net amount due ($net_amount_due $net_currency) does not match the expected amount ($total_amount $currency) for Order ID: $order_id.");
    }
  }

  // Error handling function
  private function handle_error($order_id, $message)
  {
    // Recalculate the cart totals
    WC()->cart->calculate_totals();
    wc_add_notice(__('Payment error: ', 'squarewoosync') . $message, 'error');
    return ['result' => 'failure', 'redirect' => wc_get_checkout_url()];
  }

  // Attempt to create Square order, return false if unsuccessful but do not halt process
  private function attempt_create_square_order($ordersController, $order, $square_customer_id, $squareHelper, $order_id, $location_id)
  {
    error_log("[SquareSync Gateway] Order #{$order_id}: Attempting to create Square order");
    error_log("[SquareSync Gateway] Order #{$order_id}: Location ID: {$location_id}");

    // A customer_id is OPTIONAL on Square's CreateOrder API. A guest checkout —
    // or a buyer whose Square customer couldn't be created (e.g. Square rejected
    // a malformed billing email) — must NOT block the Square order from being
    // created. Drop the missing/invalid id and continue as a guest order.
    if (is_array($square_customer_id) || empty($square_customer_id)) {
      error_log("[SquareSync Gateway] Order #{$order_id}: No valid Square customer ID; creating order without a linked customer");
      $order->add_order_note(__('Square order created without a linked customer — a valid Square customer could not be created for this buyer (often a malformed billing email). The order and payment are unaffected.', 'squarewoosync'));
      $square_customer_id = null;
    }

    error_log("[SquareSync Gateway] Order #{$order_id}: Preparing Square order data");
    $order_data = $ordersController->prepareSquareOrderData($order, $square_customer_id, $location_id);

    error_log("[SquareSync Gateway] Order #{$order_id}: Sending create order request to Square API");
    $square_order_response = $ordersController->createOrderInSquare($order_data, $squareHelper);

    if (!isset($square_order_response['success']) || $square_order_response['success'] === false) {
      $error_msg = json_encode($square_order_response['error'] ?? 'Unknown error');
      error_log("[SquareSync Gateway] Order #{$order_id}: Square order creation FAILED - {$error_msg}");
      error_log("[SquareSync Gateway] Order #{$order_id}: Full Square API response: " . json_encode($square_order_response));

      // Add order note for visibility in WooCommerce admin
      $error_detail = is_array($square_order_response['error'])
        ? wp_json_encode($square_order_response['error'])
        : ($square_order_response['error'] ?? 'Unknown error');
      $order->add_order_note(
        sprintf(
          __('Square order creation failed: %s', 'squarewoosync'),
          $error_detail
        )
      );

      return false;
    }

    $square_order_id = $square_order_response['data']['order']['id'] ?? 'N/A';

    // If we had to drop stale Square catalog links to get the order through,
    // flag it so the merchant can re-sync those products with Square.
    if (!empty($square_order_response['stripped_catalog_ids'])) {
      $stripped = $square_order_response['stripped_catalog_ids'];
      error_log("[SquareSync Gateway] Order #{$order_id}: Sold " . count($stripped) . " item(s) as ad-hoc because their Square catalog object no longer exists: " . implode(', ', $stripped));
      $order->add_order_note(
        sprintf(
          /* translators: 1: number of products, 2: comma-separated Square catalog ids */
          __('Heads up: %1$d product(s) had a Square catalog link that no longer exists in Square and were sold as ad-hoc items so checkout could complete. Re-sync these products with Square to restore the link. Missing Square IDs: %2$s', 'squarewoosync'),
          count($stripped),
          implode(', ', $stripped)
        )
      );
    }

    error_log("[SquareSync Gateway] Order #{$order_id}: Square order created successfully - Square Order ID: {$square_order_id}");
    return $square_order_response;
  }

  // Prepare payment data
  private function prepare_payment_data($token, $order_id, $total_amount, $currency, $square_customer_id, $location_id, $square_order_response, $tip_amount_cents = 0)
  {
    // Note: $total_amount passed here is already the Square order's net_amount_due
    // because it's calculated from the Square order response after delta adjustments.
    $payment_amount = $total_amount;

    $payment_data = [
      'idempotency_key' => wp_generate_uuid4(),
      'source_id' => $token,
      'reference_id' => "Woo Order #$order_id",
      'autocomplete' => true,
      'amount_money' => ['amount' => $payment_amount, 'currency' => $currency],
      'location_id' => $location_id,
    ];

    // Only add customer ID if it's a valid string (not an array with error)
    if (!is_array($square_customer_id) && !empty($square_customer_id)) {
      $payment_data['customer_id'] = $square_customer_id;
    }

    // Add order ID if the order was created successfully
    if (isset($square_order_response['data']['order']['id'])) {
      $payment_data['order_id'] = $square_order_response['data']['order']['id'];

      $square_order_net_amount_due = $square_order_response['data']['order']['net_amount_due_money']['amount'] ?? 'N/A';
      error_log("[SquareSync Gateway] Order #{$order_id}: Order ID attached to payment. Square net due: {$square_order_net_amount_due}, Payment: {$payment_amount}");
    }

    return $payment_data;
  }

  // Validate payment response
  private function validate_payment_response($payment_response, $order_id)
  {
    if (!isset($payment_response['success']) || $payment_response['success'] === false) {
      $error_detail = json_encode($payment_response['error'] ?? 'Unknown error');
      error_log("[SquareSync Gateway] Order #{$order_id}: Payment validation FAILED - {$error_detail}");
      return false;
    }
    error_log("[SquareSync Gateway] Order #{$order_id}: Payment validation successful");
    return true;
  }

  // Finalize the order payment
  private function finalize_order_payment($order, $payment_response, $square_order_response, $total_amount)
  {
    $order_id = $order->get_id();
    error_log("[SquareSync Gateway] Order #{$order_id}: Finalizing order payment");

    $ordersController = new OrdersController();
    $multiplier = $ordersController->get_currency_multiplier($order->get_currency());

    $square_data = ['order' => $square_order_response, 'payment' => $payment_response];
    $order->update_meta_data('square_data', wp_json_encode($square_data));
    if (isset($square_order_response['data']['order']['id'])) {
      $square_order_id = $square_order_response['data']['order']['id'];
      $order->update_meta_data('square_order_id', $square_order_id);
      error_log("[SquareSync Gateway] Order #{$order_id}: Saved Square order ID: {$square_order_id}");

      do_action(
        'squarewoosync_square_order_created',
        $square_order_id,
        $order_id
      );
      error_log("[SquareSync Gateway] Order #{$order_id}: Fired squarewoosync_square_order_created action");
    }

    $payment_id = $payment_response['data']['payment']['id'];
    error_log("[SquareSync Gateway] Order #{$order_id}: Marking order as payment complete with Square Payment ID: {$payment_id}");
    $order->payment_complete($payment_id);

    $order->add_order_note(sprintf(
      // translators: 1: formatted payment amount; 2: Square transaction ID.
      __('Payment of %1$s via Square successfully completed (Square Transaction ID: %2$s)', 'squarewoosync'),
      wc_price($total_amount / $multiplier),
      $payment_response['data']['payment']['id']
    ));
  }

  // Handle exceptions
  private function handle_exception($order_id, $exception)
  {
    wc_add_notice(__('Payment error: An unexpected error occurred. Please try again.', 'squarewoosync'), 'error');
    error_log("Payment processing exception for Order ID: $order_id - " . $exception->getMessage());
    return ['result' => 'failure', 'redirect' => wc_get_checkout_url()];
  }

  /**
   * Handle adding a payment method from 'My Account' page.
   */
  public function add_payment_method()
  {
    // Verify nonce for security
    if (!isset($_POST['nonce_sec']) || !wp_verify_nonce($_POST['nonce_sec'], 'sws_add_payment_method')) {
      wc_add_notice(__('Nonce verification failed', 'squarewoosync'), 'error');
      wp_redirect(wc_get_account_endpoint_url('payment-methods'));
      exit;
    }

    $token = sanitize_text_field($_POST['square_payment_token'] ?? '');
    $verification_token = sanitize_text_field($_POST['square_verification_token'] ?? '');

    if (empty($token)) {
      wc_add_notice(__('Payment token is missing.', 'squarewoosync'), 'error');
      wp_redirect(wc_get_account_endpoint_url('payment-methods'));
      exit;
    }

    $user_id = get_current_user_id();
    $squareHelper = new SquareHelper();

    // Use the new method to get or create the Square customer ID
    $square_customer_id = $this->getOrCreateSquareCustomerByUser($user_id, $squareHelper);

    if (!$square_customer_id) {
      wc_add_notice(__('Could not retrieve or create Square customer.', 'squarewoosync'), 'error');
      wp_redirect(wc_get_account_endpoint_url('payment-methods'));
      exit;
    }

    // Save the card on Square and get card details
    $card_response = $this->save_card_on_square($token, $square_customer_id, $verification_token);

    if (!$card_response['success']) {
      $error_detail = isset($card_response['errors']) ? $card_response['errors'] : 'Unknown error';
      error_log('[SquareSync Gateway] Failed to save card on Square: ' . (is_string($error_detail) ? $error_detail : wp_json_encode($error_detail)));
      wc_add_notice(
        sprintf(
          __('There was a problem adding your payment method: %s', 'squarewoosync'),
          is_string($error_detail) ? $error_detail : __('Invalid card data.', 'squarewoosync')
        ),
        'error'
      );
      wp_redirect(wc_get_account_endpoint_url('payment-methods'));
      exit;
    }

    // Card saved on Square successfully - invalidate cache
    $cardManager = new SquareCardManager();
    $cardManager->invalidate_cache($user_id);

    wc_add_notice(__('Payment method added successfully.', 'squarewoosync'), 'success');

    // Redirect to the payment methods page
    wp_redirect(wc_get_account_endpoint_url('payment-methods'));
    exit;
  }

  /**
   * Save a card on Square for a customer and retrieve card details.
   *
   * @param string $token               The payment token (nonce) received from Square's payment form.
   * @param string $square_customer_id  The Square customer ID to associate the card with.
   * @return array                      An array containing 'success' and either 'data' or 'errors'.
   */
  public function save_card_on_square($payment_id, $square_customer_id, $verification_token = '')
  {
    // Generate a unique idempotency key
    $idempotency_key = uniqid('sq-', true);

    // Build the request payload according to Square's API
    $body = [
      'idempotency_key' => $idempotency_key,
      'source_id' => $payment_id,
      'card' => [
        'customer_id' => $square_customer_id,
      ],
    ];

    if (!empty($verification_token)) {
      $body['verification_token'] = $verification_token;
    }

    $squareHelper = new SquareHelper();
    // Make the API request to Square's /cards endpoint
    $response = $squareHelper->square_api_request('/cards', 'POST', $body);

    // Check for errors in the response
    if (isset($response['error'])) {
      // Handle errors
      return [
        'success' => false,
        'errors' => $response['error'],
      ];
    } else {
      // Success
      return [
        'success' => true,
        'data' => $response['data'],
      ];
    }
  }

  /**
   * Get or create Square customer without relying on order data.
   */
  public function getOrCreateSquareCustomerByUser($user_id, $squareHelper)
  {
    // Check if the user has the 'square_customer_id' meta field
    $square_customer_id = get_user_meta($user_id, 'square_customer_id', true);

    if (!empty($square_customer_id)) {
      // Return the Square customer ID from user meta
      return $square_customer_id;
    }

    // Get the user's email and name
    $user_info = get_userdata($user_id);
    $user_email = $user_info->user_email;

    // Proceed to search for the customer via Square API using the user's email
    $search_customer_result = $squareHelper->square_api_request('/customers/search', 'POST', [
      'query' => ['filter' => ['email_address' => ['exact' => $user_email]]]
    ]);

    // If customer already exists in Square, return the ID and update user meta
    if (!empty($search_customer_result['data']['customers'])) {
      $square_customer_id = $search_customer_result['data']['customers'][0]['id'];

      // Save the Square customer ID to user meta for future use
      update_user_meta($user_id, 'square_customer_id', $square_customer_id);

      return $square_customer_id;
    }

    // Customer doesn't exist in Square, attempt to create a new one
    $new_customer_data = [
      'given_name' => $user_info->first_name,
      'family_name' => $user_info->last_name,
      'email_address' => $user_email,
      // Add other fields as needed
    ];

    $create_customer_result = $squareHelper->square_api_request('/customers', 'POST', $new_customer_data);

    if (!empty($create_customer_result['data']['customer']['id'])) {
      $square_customer_id = $create_customer_result['data']['customer']['id'];

      // Save the new Square customer ID to user meta
      update_user_meta($user_id, 'square_customer_id', $square_customer_id);

      // Return the new customer ID
      return $square_customer_id;
    }

    // Handle cases where customer creation failed
    return false;
  }

  /**
   * Process a refund through Square API
   *
   * @param int $order_id Order ID
   * @param float $amount Refund amount
   * @param string $reason Refund reason
   * @return bool|WP_Error True on success, WP_Error on failure
   */
  public function process_refund($order_id, $amount = null, $reason = '')
  {
    // Validate refund amount
    if (!$amount || $amount <= 0) {
      return new WP_Error('invalid_amount', __('Refund amount must be greater than zero.', 'squarewoosync'));
    }

    $order = wc_get_order($order_id);
    if (!$order) {
      return new WP_Error('invalid_order', __('Invalid order ID.', 'squarewoosync'));
    }

    // Only process refunds for orders paid with this gateway
    if ($order->get_payment_method() !== $this->id) {
      return new WP_Error('invalid_gateway', __('This order was not paid with Square.', 'squarewoosync'));
    }

    // Get Square payment data from order meta
    $square_data = $order->get_meta('square_data');
    if (!$square_data) {
      return new WP_Error('no_square_data', __('Square payment data not found for this order.', 'squarewoosync'));
    }

    $square_data = json_decode($square_data, true);

    // Handle double-encoded JSON
    if (is_string($square_data)) {
      $square_data = json_decode($square_data, true);
    }

    // Extract payment information
    $payment_data = $square_data['payment']['data']['payment'] ?? null;
    $payment_id = $payment_data['id'] ?? null;

    // Fallback: use transaction_id if square_data structure is incomplete
    if (!$payment_id) {
      $payment_id = $order->get_transaction_id();
    }

    if (!$payment_id) {
      return new WP_Error('missing_payment_id', __('Square payment ID not found.', 'squarewoosync'));
    }

    // Get the latest payment data from Square to ensure we have the current version token
    $squareHelper = new SquareHelper();
    $payment_response = $squareHelper->square_api_request('/payments/' . $payment_id, 'GET');

    if (isset($payment_response['data']['payment'])) {
      $payment_data = $payment_response['data']['payment'];
    }

    if (!$payment_data) {
      return new WP_Error('invalid_payment_data', __('Invalid Square payment data structure.', 'squarewoosync'));
    }

    $payment_status = $payment_data['status'] ?? null;
    $original_amount = $payment_data['amount_money']['amount'] ?? 0;
    $currency = $payment_data['amount_money']['currency'] ?? $order->get_currency();
    $payment_version_token = $payment_data['version_token'] ?? null;

    // Update the stored square_data with the latest payment data
    if (is_array($square_data)) {
      $square_data['payment']['data']['payment'] = $payment_data;
      $order->update_meta_data('square_data', wp_json_encode($square_data));
      $order->save();
    }

    // Validate payment status - can only refund COMPLETED payments
    if ($payment_status !== 'COMPLETED') {
      return new WP_Error(
        'invalid_payment_status',
        sprintf(__('Cannot refund payment with status: %s. Only COMPLETED payments can be refunded.', 'squarewoosync'), $payment_status)
      );
    }

    // Check payment date (Square only allows refunds within 1 year)
    $payment_date = $payment_data['created_at'] ?? null;
    if ($payment_date) {
      $payment_timestamp = strtotime($payment_date);
      $one_year_ago = strtotime('-1 year');
      if ($payment_timestamp < $one_year_ago) {
        return new WP_Error('payment_too_old', __('Cannot refund payments older than 1 year.', 'squarewoosync'));
      }
    }

    // Validate refund amount doesn't exceed original payment
    $decimals           = wc_get_price_decimals();           // 0 for JPY, 2 for AUD, 3 for KWD …
    $factor             = (int) pow(10, $decimals);          // 1, 100, 1000 …
    $refund_amount_unit = (int) round($amount * $factor);    // integer for Square
    $original_amount_units = (int) round($original_amount * $factor);    // integer for Square

    if ($refund_amount_unit > $original_amount_units) {
      return new WP_Error('refund_too_large', __('Refund amount cannot exceed the original payment amount.', 'squarewoosync'));
    }

    // Initialize Square Helper
    $squareHelper = new SquareHelper();

    // Prepare refund data
    $refund_data = [
      'idempotency_key' => wp_generate_uuid4(),
      'payment_id' => $payment_id,
      'amount_money' => [
        'amount' => $refund_amount_unit,
        'currency' => $currency
      ]
    ];

    // Add reason if provided
    if (!empty($reason)) {
      $refund_data['reason'] = $reason;
    }

    // Add payment version token for optimistic concurrency if available
    if ($payment_version_token) {
      $refund_data['payment_version_token'] = $payment_version_token;
    }

    // Make refund API request
    $response = $squareHelper->square_api_request('/refunds', 'POST', $refund_data);

    if (isset($response['error'])) {
      $error_message = is_array($response['error'])
        ? (isset($response['error']['detail']) ? $response['error']['detail'] : json_encode($response['error']))
        : $response['error'];

      return new WP_Error(
        'refund_api_error',
        sprintf(__('Square refund failed: %s', 'squarewoosync'), $error_message)
      );
    }

    $refund_response = $response['data']['refund'] ?? null;
    if (!$refund_response) {
      return new WP_Error('invalid_refund_response', __('Invalid refund response from Square.', 'squarewoosync'));
    }

    $refund_status = $refund_response['status'] ?? null;
    $refund_id = $refund_response['id'] ?? null;

    // Check if refund was successful
    if (in_array($refund_status, ['PENDING', 'COMPLETED'])) {
      // Store refund information in order meta
      $existing_refunds = get_post_meta($order_id, 'square_refunds', true);
      if (!is_array($existing_refunds)) {
        $existing_refunds = [];
      }

      $existing_refunds[] = [
        'refund_id' => $refund_id,
        'amount' => $amount,
        'currency' => $currency,
        'status' => $refund_status,
        'reason' => $reason,
        'created_at' => current_time('mysql'),
        'square_response' => $refund_response
      ];

      update_post_meta($order_id, 'square_refunds', $existing_refunds);

      // Add order note
      $order->add_order_note(
        sprintf(
          __('Square refund processed successfully. Amount: %1$s, Status: %2$s, Refund ID: %3$s%4$s', 'squarewoosync'),
          wc_price($amount),
          $refund_status,
          $refund_id,
          !empty($reason) ? ', Reason: ' . $reason : ''
        )
      );

      // Handle inventory restocking if enabled
      $this->handle_refund_inventory_restock($order, $amount, $refund_id);

      return true;
    } else {
      return new WP_Error(
        'refund_failed',
        sprintf(__('Square refund failed with status: %s', 'squarewoosync'), $refund_status)
      );
    }
  }

  /**
   * Handle inventory restocking after a successful refund
   *
   * @param WC_Order $order The WooCommerce order
   * @param float $refund_amount The refund amount
   * @param string $refund_id Square refund ID
   * @return void
   */
  private function handle_refund_inventory_restock($order, $refund_amount, $refund_id)
  {
    try {
      // Check if restock was requested in the refund
      $restock_refunded_items = isset($_REQUEST['restock_refunded_items']) &&
        $_REQUEST['restock_refunded_items'] === 'true';

      if (!$restock_refunded_items) {
        // Add debug log
        $order->add_order_note(
          __('Square inventory restock skipped: "Restock refunded items" was not selected.', 'squarewoosync')
        );
        return;
      }

      // Get line items - prioritize refund data if available, otherwise use order data
      $refunded_line_items = [];
      // First, try to get refund data line items
      $refunds = $order->get_refunds();
      $latest_refund = !empty($refunds) ? current($refunds) : null;

      if ($latest_refund && !empty($latest_refund->get_items())) {
        foreach ($latest_refund->get_items() as $item) {
          $quantity = abs($item->get_quantity());  // Get absolute value since refund quantities are negative
          if ($quantity <= 0)
            continue;

          $refunded_line_items[] = [
            'product_id' => $item->get_product_id(),
            'variation_id' => $item->get_variation_id(),
            'quantity' => $quantity
          ];
        }
      } else {
        // Fallback to order data if no refund line items exist
        $order_items = $order->get_items();

        foreach ($order_items as $item) {
          $quantity = $item->get_quantity();
          if ($quantity <= 0)
            continue;

          $refunded_line_items[] = [
            'product_id' => $item->get_product_id(),
            'variation_id' => $item->get_variation_id(),
            'quantity' => $quantity
          ];
        }
      }

      // Add order note with restock details
      if (!empty($refunded_line_items)) {
        $order->add_order_note(
          sprintf(
            __('Square restock: Preparing to restock %d items', 'squarewoosync'),
            count($refunded_line_items)
          )
        );
      }

      if (empty($refunded_line_items)) {
        return;  // No items to restock
      }

      // Prepare inventory data for Square
      $inventory_data = $this->prepare_inventory_restock_data($refunded_line_items);

      if (empty($inventory_data)) {
        $order->add_order_note(__('Square inventory restock skipped: No valid Square catalog items found.', 'squarewoosync'));
        return;
      }

      // Initialize Square Helper and update inventory
      $squareHelper = new SquareHelper();
      $inventory_result = $squareHelper->update_inventory($inventory_data);

      if ($inventory_result['success']) {
        $order->add_order_note(
          sprintf(
            __('Square inventory restocked successfully for refund %1$s. Updated %2$d items.', 'squarewoosync'),
            $refund_id,
            count($inventory_data)
          )
        );

        // Store inventory restock information in order meta
        $existing_restocks = get_post_meta($order->get_id(), 'square_inventory_restocks', true);
        if (!is_array($existing_restocks)) {
          $existing_restocks = [];
        }

        $existing_restocks[] = [
          'refund_id' => $refund_id,
          'items_restocked' => count($inventory_data),
          'created_at' => current_time('mysql'),
          'inventory_data' => $inventory_data
        ];

        update_post_meta($order->get_id(), 'square_inventory_restocks', $existing_restocks);
      } else {
        $error_message = isset($inventory_result['error']) ? $inventory_result['error'] : 'Unknown error';
        $order->add_order_note(
          sprintf(
            __('Square inventory restock failed for refund %1$s: %2$s', 'squarewoosync'),
            $refund_id,
            $error_message
          )
        );
      }
    } catch (Exception $e) {
      $order->add_order_note(
        sprintf(
          __('Square inventory restock error for refund %1$s: %2$s', 'squarewoosync'),
          $refund_id,
          $e->getMessage()
        )
      );
    }
  }

  /**
   * Prepare inventory data for Square restocking
   *
   * @param array $refunded_items Array of refunded items with product_id, variation_id, quantity
   * @return array Formatted inventory data for Square API
   */
  private function prepare_inventory_restock_data($refunded_items)
  {
    $inventory_data = [];
    $settings = get_option('square-woo-sync_settings', []);
    $location_id = $settings['location'] ?? '';

    if (empty($location_id)) {
      return $inventory_data;  // No location configured
    }

    foreach ($refunded_items as $item) {
      $product_id = $item['variation_id'] > 0 ? $item['variation_id'] : $item['product_id'];
      $product = wc_get_product($product_id);

      if (!$product) {
        continue;
      }

      // Get Square catalog object ID from product meta
      // For simple products (variation_id = 0), use square_variation_id
      // For variations (variation_id > 0), use square_product_id
      if ($item['variation_id'] > 0) {
        $catalog_object_id = get_post_meta($product_id, 'square_product_id', true);
      } else {
        $catalog_object_id = get_post_meta($product_id, 'square_variation_id', true);
      }

      if (empty($catalog_object_id)) {
        continue;  // No Square catalog ID found
      }

      // Get current WooCommerce stock level
      $current_stock = $product->get_stock_quantity();
      if ($current_stock === null || $current_stock === '') {
        $current_stock = 0;  // Default to 0 if stock management is disabled
      }

      // Calculate total stock after restocking (current + refunded quantity)
      $total_stock_after_restock = $current_stock + $item['quantity'];

      // Format inventory data according to SquareHelper::update_inventory expectations
      // Square requires the TOTAL stock quantity, not the delta
      $inventory_data[] = [
        'catalog_object_id' => $catalog_object_id,
        'location_id' => $location_id,
        'quantity' => $total_stock_after_restock,  // Total stock quantity after restock
        'state' => 'IN_STOCK'
      ];
    }

    return $inventory_data;
  }

  /**
   * Render saved cards from Square as radio buttons (matching WooCommerce markup).
   */
  private function render_square_saved_cards(array $cards)
  {
    $card_brands = [
      'visa' => 'Visa',
      'mastercard' => 'Mastercard',
      'american_express' => 'American Express',
      'discover' => 'Discover',
      'discover_diners' => 'Discover',
      'jcb' => 'JCB',
      'square_gift_card' => 'Square Gift Card',
      'interac' => 'Interac',
      'other_brand' => 'Card',
    ];
?>
    <ul class="woocommerce-SavedPaymentMethods wc-saved-payment-methods" data-count="<?php echo esc_attr(count($cards)); ?>">
      <?php foreach ($cards as $index => $card) :
        $brand_label = $card_brands[$card['brand']] ?? ucfirst(str_replace('_', ' ', $card['brand']));
        $checked = ($index === 0) ? 'checked' : '';
      ?>
        <li class="woocommerce-SavedPaymentMethods-token">
          <input id="wc-squaresync_credit-payment-token-<?php echo esc_attr($card['id']); ?>" type="radio" name="wc-squaresync_credit-payment-token" value="<?php echo esc_attr($card['id']); ?>" style="width:auto;" class="woocommerce-SavedPaymentMethods-tokenInput" <?php echo $checked; ?> />
          <label for="wc-squaresync_credit-payment-token-<?php echo esc_attr($card['id']); ?>">
            <?php echo esc_html($brand_label); ?>
            <?php echo esc_html__('ending in', 'squarewoosync'); ?>
            <?php echo esc_html($card['last4']); ?>
            (<?php echo esc_html__('expires', 'squarewoosync'); ?> <?php echo esc_html($card['exp_month'] . '/' . $card['exp_year']); ?>)
          </label>
        </li>
      <?php endforeach; ?>
      <li class="woocommerce-SavedPaymentMethods-new">
        <input id="wc-squaresync_credit-payment-token-new" type="radio" name="wc-squaresync_credit-payment-token" value="new" style="width:auto;" class="woocommerce-SavedPaymentMethods-tokenInput" />
        <label for="wc-squaresync_credit-payment-token-new"><?php echo esc_html__('Use a new payment method', 'squarewoosync'); ?></label>
      </li>
    </ul>
<?php
  }

  /**
   * AJAX handler: list saved cards from Square.
   */
  public function ajax_list_saved_cards()
  {
    if (!is_user_logged_in()) {
      wp_send_json_error('Not logged in.');
    }

    $cardManager = new SquareCardManager();
    $cards = $cardManager->list_cards(get_current_user_id());
    wp_send_json_success($cards);
  }

  /**
   * AJAX handler: delete (disable) a saved card on Square.
   */
  public function ajax_delete_saved_card()
  {
    if (!is_user_logged_in()) {
      wp_send_json_error('Not logged in.');
    }

    $card_id = sanitize_text_field($_POST['card_id'] ?? '');
    if (empty($card_id)) {
      wp_send_json_error('Card ID is required.');
    }

    $cardManager = new SquareCardManager();
    $result = $cardManager->disable_card($card_id, get_current_user_id());

    if ($result) {
      wp_send_json_success('Card removed.');
    } else {
      wp_send_json_error('Failed to remove card.');
    }
  }

  /**
   * Filter: inject Square-sourced cards as virtual WC_Payment_Token_CC objects for My Account display.
   */
  public function inject_square_cards_as_tokens($tokens, $customer_id, $gateway_id)
  {
    if (!is_account_page() || ($gateway_id && $gateway_id !== $this->id)) {
      return $tokens;
    }

    // Remove any existing DB tokens for our gateway (we source from Square now)
    foreach ($tokens as $key => $token) {
      if ($token->get_gateway_id() === $this->id) {
        unset($tokens[$key]);
      }
    }

    $cardManager = new SquareCardManager();
    $cards = $cardManager->list_cards($customer_id);

    foreach ($cards as $card) {
      // Use a deterministic numeric ID based on the Square card ID
      $virtual_id = abs(crc32($card['id']));

      $virtual_token = new \WC_Payment_Token_CC();
      $virtual_token->set_id($virtual_id);
      $virtual_token->set_token($card['id']);
      $virtual_token->set_gateway_id($this->id);
      $virtual_token->set_card_type($card['brand']);
      $virtual_token->set_last4($card['last4']);
      $virtual_token->set_expiry_month($card['exp_month']);
      $virtual_token->set_expiry_year($card['exp_year']);
      $virtual_token->set_user_id($customer_id);

      $tokens[$virtual_id] = $virtual_token;
    }

    return $tokens;
  }

  /**
   * Intercept WooCommerce's delete-payment-method action to disable card on Square.
   * Runs on init to catch the request before WC processes it.
   */
  public function handle_square_card_deletion()
  {
    // Parse URL to detect delete-payment-method requests
    $request_uri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
    if (!preg_match('/delete-payment-method\/(\d+)\/?/', $request_uri, $matches)) {
      return;
    }

    $token_id = absint($matches[1]);
    if (!$token_id || !is_user_logged_in()) {
      return;
    }

    // Check if this is one of our virtual tokens by looking up in Square cards
    $cardManager = new SquareCardManager();
    $cards = $cardManager->list_cards(get_current_user_id());

    foreach ($cards as $card) {
      $virtual_id = abs(crc32($card['id']));
      if ($virtual_id === $token_id) {
        // Verify nonce
        if (!isset($_GET['_wpnonce']) || !wp_verify_nonce($_GET['_wpnonce'], 'delete-payment-method-' . $token_id)) {
          wc_add_notice(__('Invalid request.', 'squarewoosync'), 'error');
          wp_safe_redirect(wc_get_account_endpoint_url('payment-methods'));
          exit;
        }

        // Disable on Square
        $result = $cardManager->disable_card($card['id'], get_current_user_id());

        if ($result) {
          wc_add_notice(__('Payment method deleted.', 'squarewoosync'), 'success');
        } else {
          wc_add_notice(__('Failed to delete payment method.', 'squarewoosync'), 'error');
        }

        wp_safe_redirect(wc_get_account_endpoint_url('payment-methods'));
        exit;
      }
    }
  }
}
