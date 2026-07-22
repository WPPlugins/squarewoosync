<?php

namespace Pixeldev\SquareWooSync\REST;

use Pixeldev\SquareWooSync\Abstracts\RESTController;
use Pixeldev\SquareWooSync\Logger\Logger;
use Pixeldev\SquareWooSync\Square\SquareHelper;
use Pixeldev\SquareWooSync\Common\Helpers;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
  exit;  // Exit if accessed directly
}

/**
 * API SettingsController class for plugin settings.
 *
 * @since 0.5.0
 */
class OrdersController extends RESTController
{
  /**
   * Endpoint namespace.
   *
   * @var string
   */
  protected $namespace = 'sws/v1';

  /**
   * Route base.
   *
   * @var string
   */
  protected $base = 'orders';

  /** @var string|null  Caches the final Square location for the whole request */
  private ?string $resolved_location_id = null;

  /**
   * Register routes for settings.
   *
   * @return void
   */
  public function register_routes()
  {
    register_rest_route(
      $this->namespace,
      '/' . $this->base,
      [
        [
          'methods' => WP_REST_Server::READABLE,
          'callback' => [$this, 'get_orders'],
          'permission_callback' => [$this, 'check_permission'],
        ],
        [
          'methods' => WP_REST_Server::EDITABLE,
          'callback' => [$this, 'create_square_order'],
          'permission_callback' => [$this, 'check_permission'],
        ]
      ]
    );

    register_rest_route(
      $this->namespace,
      '/' . $this->base . '/search',
      [
        [
          'methods' => WP_REST_Server::READABLE,
          'callback' => [$this, 'search_orders'],
          'permission_callback' => [$this, 'check_permission'],
        ],
      ]
    );
  }

  /**
   * Expose the cached Square location for other classes.
   */
  public function getLocationId(?\WC_Order $order = null): string
  {
    return $this->resolveLocationId($order);  // ← the new resolver we added earlier
  }

  /**
   * Create an order in Square based on WooCommerce order data.
   *
   * @param WP_REST_Request $request Full details about the request.
   * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
   */
  public function create_square_order(WP_REST_Request $request): WP_REST_Response
  {
    // Initialize SquareHelper
    $square = new SquareHelper();
    $order_id = intval($request->get_param('order_id'));
    $order = wc_get_order($order_id);

    if (!$order) {
      return new WP_REST_Response(['error' => 'Order not found'], 404);
    }

    try {
      // Retrieve or create Square customer ID
      $square_customer_id = $this->getOrCreateSquareCustomer($order, $square);

      if (isset($square_customer_id['error'])) {
        Logger::log('error', esc_html__('Square Orders error: ', 'squarewoosync') . esc_html($square_customer_id['error']));
        // Return the detailed error message in the response
        return new WP_REST_Response(['error' => esc_html__('Square Orders error: ', 'squarewoosync') . esc_html($square_customer_id['error'])], 400);
      }

      // Prepare order data for Square
      $order_data = $this->prepareSquareOrderData($order, $square_customer_id);
      $response = $this->createOrderInSquare($order_data, $square);

      // Check for errors in the response
      if (isset($response['error'])) {
        Logger::log('error', esc_html__('Square Orders API error: ', 'squarewoosync') . esc_html($response['error']));
        // Log this error appropriately
        return new WP_REST_Response(['error' => esc_html__('Square API error: ', 'squarewoosync') . esc_html($response['error'])], 502);
      }

      $payment_gateways = WC()->payment_gateways->payment_gateways();

      $settings = get_option('square-woo-sync_settings', []);
      if ((isset($settings['orders']['transactions']) && $settings['orders']['transactions'] === true) || (isset($payment_gateways['squaresync_credit']) && $payment_gateways['squaresync_credit']->enabled === 'yes')) {
        // Extract tip amount and adjust payment amount
        $tip_amount = $this->extractTipAmount($order);
        $multiplier = $this->get_currency_multiplier($order->get_currency());
        $tip_amount_cents = (int) round($tip_amount * $multiplier);
        $order_total_cents = (int) $response['data']['order']['total_money']['amount'];
        $payment_amount = $tip_amount_cents > 0 ? $order_total_cents - $tip_amount_cents : null;

        $payResponse = $this->payForOrder($response['data']['order'], $square, $payment_amount, null, $tip_amount);

        if (isset($payResponse['error'])) {
          Logger::log('error', esc_html__('Square Payment API error: ', 'squarewoosync') . esc_html($payResponse['error']));
          // Line 93
          return new WP_REST_Response(['error' => esc_html__('Square API error: ', 'squarewoosync') . esc_html($payResponse['error'])], 502);
        }

        if (isset($response['data']['order']['id']) && isset($payResponse['data']['payment']['id'])) {
          $square_data = ['order' => $response, 'payment' => $payResponse];

          // Save Square order ID and payment ID to WooCommerce order meta
          $order->update_meta_data('square_data', wp_json_encode($square_data));
          if (isset($response['data']['order']['id'])) {
            $order->update_meta_data('square_order_id', $response['data']['order']['id']);

            do_action(
              'squarewoosync_square_order_created',
              $response['data']['order']['id'],
              $order->get_id()
            );
          }

          $order->set_transaction_id($payResponse['data']['payment']['id']);

          // Save changes to the order
          $order->save();
        }

        Logger::log('success', esc_html__('Order and Transaction created in Square, receipt: #', 'squarewoosync') . sanitize_text_field($payResponse['data']['payment']['receipt_number']));
        return new WP_REST_Response(['data' => ['order' => $response, 'payment' => $payResponse]], 200);
      } else {
        // No transaction ID, so no payment update response
        $square_data = [
          'order' => $response,
          'payment' => '',
        ];

        // Save the order details
        $order->update_meta_data('square_data', wp_json_encode($square_data));
        if (isset($response['data']['order']['id'])) {
          $order->update_meta_data('square_order_id', $response['data']['order']['id']);

          do_action(
            'squarewoosync_square_order_created',
            $response['data']['order']['id'],
            $order->get_id()
          );
        }
        $order->save();

        Logger::log('success', esc_html__('Order created in Square', 'squarewoosync'));
        return new WP_REST_Response(['data' => $square_data], 200);
      }
    } catch (\Exception $e) {
      if ($e->getMessage() == 'Square location not set') {
        return new WP_REST_Response(['error' => $e->getMessage()], 401);
      }
      Logger::log('error', esc_html__('Failed to create order: ', 'squarewoosync') . esc_html($e->getMessage()));

      return new WP_REST_Response(['error' => esc_html($e->getMessage())], 500);
    }
  }

  public function payForOrder(array $order_data, $square, $amount = null, $location_override = null, $tip_amount = 0): array
  {
    $settings = get_option('square-woo-sync_settings', []);

    if (empty($settings['location'])) {
      throw new \Exception('Square location not set', 401);
    }

    $location_id = $location_override ?: $this->resolveLocationId();

    // The endpoint for creating an order in Square
    $endpoint = '/payments';

    $currency = $order_data['total_money']['currency'];
    $payment_data = [];

    if (!isset($amount)) {
      $amount = (int) $order_data['total_money']['amount'];
    } else {
      if ($amount < (int) $order_data['total_money']['amount']) {
        $payment_data['autocomplete'] = false;
      }
    }

    $payment_data['idempotency_key'] = uniqid();
    $payment_data['location_id'] = $location_id;
    $payment_data['amount_money'] = [
      'amount' => $amount,  // Ensure this is an integer in the smallest currency unit
      'currency' => $currency,
    ];
    $payment_data['source_id'] = 'EXTERNAL';  // Make sure this is appropriate for your payment method
    $payment_data['order_id'] = $order_data['id'];
    $payment_data['external_details'] = ['source' => 'Website Order', 'type' => 'OTHER'];

    // Making the API request to Square to create the order
    $response = $square->square_api_request($endpoint, 'POST', $payment_data);

    return $response;
  }

  public function createOrderInSquare(array $order_data, $square): array
  {
    // The endpoint for creating an order in Square
    $endpoint = '/orders';

    // Log the payload being sent to Square
    $order_id = $order_data['order']['metadata']['woo_order_id'] ?? 'Unknown';
    error_log("[SquareSync] Order #{$order_id}: Sending order payload to Square API: " . json_encode($order_data));

    // Making the API request to Square to create the order
    $response = $square->square_api_request($endpoint, 'POST', $order_data);

    /*
     * Recover from stale catalog references.
     *
     * If a WooCommerce product still carries a square_product_id /
     * square_variation_id whose catalog object has since been deleted in
     * Square, Square rejects the WHOLE order with
     * "[NOT_FOUND] Item variation with catalog object id ... not found",
     * blocking checkout entirely. Rather than fail the sale, strip the missing
     * catalog_object_id references (turning those lines/modifiers into ad-hoc
     * items that keep their name + price) and resend.
     *
     * We retry a few times because Square can report missing objects in
     * batches. No idempotency_key is sent for order creation and a NOT_FOUND
     * validation error means no order was created, so resending is safe.
     */
    $max_attempts = 3;
    $stripped_ids = [];
    for ($attempt = 1; $attempt <= $max_attempts; $attempt++) {
      if (!$this->isCatalogNotFoundError($response)) {
        break;
      }

      $removed = $this->stripMissingCatalogIds($order_data, $response['error'], (string) $order_id);
      if (empty($removed)) {
        // The NOT_FOUND is for an id we don't have in this order – nothing to retry.
        break;
      }

      $stripped_ids = array_merge($stripped_ids, $removed);
      error_log("[SquareSync] Order #{$order_id}: Retrying Square order without missing catalog objects (attempt {$attempt} of {$max_attempts})");
      $response = $square->square_api_request($endpoint, 'POST', $order_data);
    }

    // Surface which catalog ids had to be dropped so callers can warn the merchant.
    if (!empty($stripped_ids) && is_array($response)) {
      $response['stripped_catalog_ids'] = array_values(array_unique($stripped_ids));
    }

    return $response;
  }

  /**
   * Detect a Square "catalog object not found" failure response.
   *
   * @param mixed $response The array returned by square_api_request().
   * @return bool
   */
  private function isCatalogNotFoundError($response): bool
  {
    if (!is_array($response) || !empty($response['success'])) {
      return false;
    }

    $error = $response['error'] ?? '';
    if (!is_string($error)) {
      $error = wp_json_encode($error);
    }

    return stripos($error, 'NOT_FOUND') !== false
      && stripos($error, 'catalog object') !== false;
  }

  /**
   * Remove catalog_object_id references that Square reported as missing.
   *
   * Matches the order's own catalog ids against the error text (Square echoes
   * the offending id in the detail message) so we only strip ids that are
   * actually gone. Stripped lines/modifiers keep their name + base_price_money
   * and are sent to Square as ad-hoc items, preserving the order total.
   *
   * @param array  $order_data Passed by reference; mutated in place.
   * @param mixed  $error      The error string/array from the Square response.
   * @param string $order_id   Woo order id, for logging.
   * @return string[] The catalog ids that were removed (empty if none matched).
   */
  private function stripMissingCatalogIds(array &$order_data, $error, string $order_id): array
  {
    $error_text = is_string($error) ? $error : wp_json_encode($error);
    if ($error_text === '' || empty($order_data['order']['line_items'])) {
      return [];
    }

    $removed = [];

    foreach ($order_data['order']['line_items'] as &$line) {
      if (!empty($line['catalog_object_id']) && strpos($error_text, $line['catalog_object_id']) !== false) {
        $removed[] = $line['catalog_object_id'];
        error_log("[SquareSync] Order #{$order_id}: Dropping missing catalog_object_id {$line['catalog_object_id']} from line item '" . ($line['name'] ?? '') . "' (selling as ad-hoc item)");
        unset($line['catalog_object_id']);
      }

      if (!empty($line['modifiers']) && is_array($line['modifiers'])) {
        foreach ($line['modifiers'] as &$mod) {
          if (!empty($mod['catalog_object_id']) && strpos($error_text, $mod['catalog_object_id']) !== false) {
            $removed[] = $mod['catalog_object_id'];
            error_log("[SquareSync] Order #{$order_id}: Dropping missing modifier catalog_object_id {$mod['catalog_object_id']} (selling as ad-hoc modifier)");
            unset($mod['catalog_object_id']);
            // Ad-hoc modifiers require a name.
            if (empty($mod['name'])) {
              $mod['name'] = $line['name'] ?? 'Modifier';
            }
          }
        }
        unset($mod);
      }
    }
    unset($line);

    return $removed;
  }

  /**
   * Attempt to retrieve an existing Square customer by billing email first, then phone;
   * if none is found, create a new customer in Square.
   *
   * @param WC_Order    $order  The WooCommerce order object.
   * @param SquareHelper $square An instance of your Square helper that can call square_api_request().
   * @return string|WP_Error The Square customer ID (string) on success, or a WP_Error/array on failure.
   */
  public function getOrCreateSquareCustomer($order, $square)
  {
    // 1) If the WP user already has a stored square_customer_id, return it immediately.
    $user_id = $order->get_user_id();
    if ($user_id) {
      $stored_id = get_user_meta($user_id, 'square_customer_id', true);
      if (!empty($stored_id)) {
        return $stored_id;
      }
    }

    // 2) Get the email from the order's billing details.
    // Square's Customers API rejects emails whose local part has a leading or
    // trailing dot (e.g. "name.@gmail.com"). Normalise the billing email so a
    // minor typo doesn't cause customer creation to fail — which would
    // otherwise abort the whole Square order for a guest checkout.
    $billing_email = $this->normalizeEmailForSquare($order->get_billing_email());

    $existing_customer_id = null;

    // 3) Attempt to search by email_address first (more unique identifier than phone)
    if (!empty($billing_email)) {
      $email_search_payload = [
        'query' => [
          'filter' => [
            'email_address' => [
              'exact' => $billing_email,
            ],
          ],
        ],
      ];

      $email_search_result = $square->square_api_request(
        '/customers/search',
        'POST',
        $email_search_payload
      );

      if (isset($email_search_result['success']) && $email_search_result['success'] === true) {
        $email_matches = $email_search_result['data']['customers'] ?? [];
        if (!empty($email_matches)) {
          // Take the first customer returned by the email search
          $existing_customer_id = $email_matches[0]['id'];
        }
      }
    }

    // 4) If we found an existing customer ID, save to user meta and return it
    if ($existing_customer_id) {
      error_log("[SquareSync] Found existing Square customer {$existing_customer_id} for order #{$order->get_id()}");
      if ($user_id) {
        update_user_meta($user_id, 'square_customer_id', $existing_customer_id);
      }
      return $existing_customer_id;
    }

    // 5) No existing customer found → create a new customer
    $new_customer_data = $this->formatNewCustomerData($order);

    // formatNewCustomerData reads the raw order email; replace it with the
    // normalised value (or drop it if it can't be made valid) so Square
    // doesn't reject the whole create request over a malformed address.
    if (!empty($billing_email)) {
      $new_customer_data['email_address'] = $billing_email;
    } else {
      unset($new_customer_data['email_address']);
    }

    // Add idempotency key to prevent duplicate customers
    $new_customer_data['idempotency_key'] = wp_generate_uuid4();

    $create_customer_result = $square->square_api_request('/customers', 'POST', $new_customer_data);

    if (isset($create_customer_result['data']['customer']['id'])) {
      $new_id = $create_customer_result['data']['customer']['id'];
      if ($user_id) {
        update_user_meta($user_id, 'square_customer_id', $new_id);
      }
      error_log("[SquareSync] Created new Square customer {$new_id} for order #{$order->get_id()}");
      return $new_id;
    }

    // 6) If creation failed, log the error and return null (not the raw result)
    $error_msg = $create_customer_result['error'] ?? 'Unknown error';
    error_log("[SquareSync] Failed to create Square customer for order #{$order->get_id()}: " . (is_array($error_msg) ? json_encode($error_msg) : $error_msg));
    return null;
  }

  /**
   * Normalise an email address so it passes Square's stricter validation.
   *
   * Square rejects addresses whose local part has a leading/trailing dot or
   * consecutive dots (e.g. "name.@gmail.com", "a..b@x.com"). WooCommerce/WP
   * `is_email()` is more lenient and lets these through, so a checkout typo can
   * make the Square customer create fail. We trim/collapse the offending dots
   * and return '' if the result still isn't a valid email.
   *
   * @param string $email Raw billing email.
   * @return string Cleaned email, or '' if it can't be made valid.
   */
  private function normalizeEmailForSquare($email): string
  {
    $email = trim((string) $email);
    if ($email === '' || strpos($email, '@') === false) {
      return '';
    }

    list($local, $domain) = explode('@', $email, 2);
    // Strip leading/trailing dots and collapse runs of dots in the local part.
    $local = trim($local, '.');
    $local = preg_replace('/\.{2,}/', '.', $local);

    if ($local === '' || $domain === '') {
      return '';
    }

    $normalized = $local . '@' . $domain;

    return is_email($normalized) ? $normalized : '';
  }

  /**
   * Work out the correct Square Location **once** and cache it.
   *
   * Runs all existing logic (settings → Orderable mapping → filter)
   * but only the first time it is called.  All subsequent calls in the
   * same request simply return the cached value, guaranteeing that
   * every part of the order workflow uses the *same* location_id.
   *
   * @throws \Exception If no location is configured.
   */
  private function resolveLocationId(?\WC_Order $order = null): string
  {
    $settings = get_option('square-woo-sync_settings', []);
    if (empty($settings['location'])) {
      throw new \Exception('Square location not set', 401);
    }

    // Free version: orders always record against the single configured
    // Square location. Per-order location routing (Orderable / pickup
    // location mapping) is a Pro feature.
    $location_id = $settings['location'];

    // Cache for the rest of the controller lifetime
    $this->resolved_location_id = $location_id;

    return $location_id;
  }

  public function prepareSquareOrderData($order, $square_customer_id = null, $location_id = null, $state = 'OPEN'): array
  {
    $settings = get_option('square-woo-sync_settings', []);

    if (empty($settings['location'])) {
      throw new \Exception('Square location not set', 401);
    }

    // If $location_id is provided (not null), use that. Otherwise, use the setting's location
    $location_id = $location_id ?: $this->resolveLocationId($order);

    // Prepare the final order data with all line items, taxes, and fulfillment details
    $order_data = [
      'order' => [
        'location_id' => $location_id,
        'metadata' => ['woo_order_id' => strval($order->get_id())],
        'state' => $state,
        'ticket_name' => 'WooCommerce - #' . $order->get_id(),
        'reference_id' => 'WooCommerce - #' . $order->get_id(),
        'source' => ['name' => 'WooCommerce - #' . $order->get_id()],
      ]
    ];

    // customer_id is optional in Square's CreateOrder API. Only attach it when
    // we have a valid id so a guest checkout (or a buyer whose Square customer
    // couldn't be created) still produces a complete order.
    if (!is_array($square_customer_id) && !empty($square_customer_id)) {
      $order_data['order']['customer_id'] = $square_customer_id;
    }

    $taxes_enabled = get_option('woocommerce_calc_taxes') === 'yes';
    $is_tax_inclusive = get_option('woocommerce_prices_include_tax') === 'yes';
    $tax_display = get_option('woocommerce_tax_total_display', 'itemized'); // 'itemized' | 'single'
    $tax_uids = [];

    // Determine tax type based on WooCommerce settings
    // INCLUSIVE = tax is already included in the price (like official Square plugin)
    // ADDITIVE = tax is added on top of the price
    $tax_type = $is_tax_inclusive ? 'INCLUSIVE' : 'ADDITIVE';

    if ($taxes_enabled) {
      // Build non-zero percentage taxes and set scope to LINE_ITEM for precise control
      $non_zero_taxes = [];
      foreach ($order->get_items('tax') as $item_id => $item) {
        $tax_rate_id = $item->get_rate_id();
        $pct_str = \WC_Tax::get_rate_percent($tax_rate_id);
        $pct = (float) rtrim((string) $pct_str, '%');
        if ($pct <= 0) {
          continue; // exclude 0% taxes
        }
        $non_zero_taxes[$tax_rate_id] = [
          'rate_id' => $tax_rate_id,
          'label' => $item->get_label(),
          'percentage' => (string) $pct,
        ];
      }

      $order_data['order']['taxes'] = $order_data['order']['taxes'] ?? [];
      if (!empty($non_zero_taxes)) {
        if ($tax_display === 'single' && count($non_zero_taxes) === 1) {
          $tax = reset($non_zero_taxes);
          $uid = 'order-tax-' . $tax['rate_id'];
          $tax_uids[] = $uid;
          $order_data['order']['taxes'][] = [
            'uid' => $uid,
            'name' => $tax['label'],
            'percentage' => $tax['percentage'],
            'scope' => 'LINE_ITEM',
            'type' => $tax_type,
          ];
        } else {
          foreach ($non_zero_taxes as $tax) {
            $uid = 'order-tax-' . $tax['rate_id'];
            $tax_uids[] = $uid;
            $order_data['order']['taxes'][] = [
              'uid' => $uid,
              'name' => $tax['label'],
              'percentage' => $tax['percentage'],
              'scope' => 'LINE_ITEM',
              'type' => $tax_type,
            ];
          }
        }
      }
    }

    // Fetch line items with updated tax handling
    // Pass $is_tax_inclusive so line items include tax in base_price when appropriate
    $line_items = $this->getOrderLineItems($order, $tax_uids, $is_tax_inclusive);
    $order_data['order']['line_items'] = $line_items;

    $customer_note = trim((string) $order->get_customer_note());

    if ($customer_note !== '' && !empty($line_items)) {
      // Square limit is 2000 chars; Woo checkout note limit is 500 by default
      $line_items[0]['note'] = mb_substr($customer_note, 0, 2000, 'UTF-8');
    }

    $order_data['order']['line_items'] = $line_items;

    // Handle discounts (ensure discounts are subtracted after tax is calculated)
    $discounts = $this->getOrderDiscounts($order);
    if (!empty($discounts)) {
      $order_data['order']['discounts'] = $discounts;
    }

    // Fulfillments
    $fulfillments = $this->getOrderFulfillments($order);
    if (!empty($fulfillments)) {
      $order_data['order']['fulfillments'] = $fulfillments;
    }

    // Add shipping as a service charge if applicable. This also returns any
    // ORDER-scoped tax definitions the shipping service charge references via
    // applied_taxes, so shipping VAT is recorded as tax in Square rather than
    // being absorbed as a "Rounding Adjustment" by the gateway delta logic.
    $shipping = $this->addShippingServiceCharge($order);
    if (!empty($shipping['service_charges'])) {
      $order_data['order']['service_charges'] = $shipping['service_charges'];
    }
    if (!empty($shipping['taxes'])) {
      $order_data['order']['taxes'] = $order_data['order']['taxes'] ?? [];
      $existing_tax_uids = array_column($order_data['order']['taxes'], 'uid');
      foreach ($shipping['taxes'] as $shipping_tax) {
        if (!in_array($shipping_tax['uid'], $existing_tax_uids, true)) {
          $order_data['order']['taxes'][] = $shipping_tax;
          $existing_tax_uids[] = $shipping_tax['uid'];
        }
      }
    }

    // Add order fees as service charges (with their VAT wired through, same as
    // shipping, so fee tax is booked as tax rather than a rounding adjustment).
    $fees = $this->addOrderFeesAsServiceCharges($order);
    if (!empty($fees['service_charges'])) {
      if (!empty($order_data['order']['service_charges'])) {
        $order_data['order']['service_charges'] = array_merge($order_data['order']['service_charges'], $fees['service_charges']);
      } else {
        $order_data['order']['service_charges'] = $fees['service_charges'];
      }
    }
    if (!empty($fees['taxes'])) {
      $order_data['order']['taxes'] = $order_data['order']['taxes'] ?? [];
      $existing_tax_uids = array_column($order_data['order']['taxes'], 'uid');
      foreach ($fees['taxes'] as $fee_tax) {
        if (!in_array($fee_tax['uid'], $existing_tax_uids, true)) {
          $order_data['order']['taxes'][] = $fee_tax;
          $existing_tax_uids[] = $fee_tax['uid'];
        }
      }
    }

    /**
     * Allow third-party customization of the full Square order payload.
     *
     * @param array      $order_data The raw data array ready to POST to Square.
     * @param \WC_Order  $order      The WooCommerce order object being converted.
     */
    $order_data = apply_filters(
      'squarewoosync_prepare_order_data',
      $order_data,
      $order
    );

    return $order_data;
  }


  public function get_currency_multiplier($currency = null)
  {
    if ($currency === null) {
      $currency = get_woocommerce_currency();
    }
    $zero_decimal_currencies = ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];

    if (in_array($currency, $zero_decimal_currencies)) {
      return 1;
    } else {
      return pow(10, wc_get_price_decimals());
    }
  }

  /**
   * Build Square service charges for WooCommerce order fees, wiring each fee's
   * VAT/tax through the same way as shipping (explicit applied_taxes referencing
   * a dedicated LINE_ITEM-scoped tax) so fee tax is recorded in Square's tax
   * total instead of being absorbed as a "Rounding Adjustment".
   *
   * @return array{service_charges: array, taxes: array}
   */
  public function addOrderFeesAsServiceCharges($order): array
  {
    $service_charges = [];
    $fee_taxes = [];
    $currency = $order->get_currency();
    $multiplier = $this->get_currency_multiplier($currency);
    $taxes_enabled = get_option('woocommerce_calc_taxes') === 'yes';
    $is_tax_inclusive = get_option('woocommerce_prices_include_tax') === 'yes';
    $tax_type = $is_tax_inclusive ? 'INCLUSIVE' : 'ADDITIVE';

    foreach ($order->get_fees() as $fee) {
      $fee_amount = (float) $fee->get_total();      // fee amount, ex-tax
      $fee_tax = (float) $fee->get_total_tax();      // fee tax amount
      $fee_name = $fee->get_name();

      // Skip gift card and tip fees - they are handled separately
      if ($fee_name === 'Gift Card' || $fee_name === 'Tip') {
        continue;
      }

      // Skip negative fees - they are handled as discounts in getOrderDiscounts()
      if ($fee_amount < 0) {
        continue;
      }

      if ($fee_amount == 0) {
        continue;
      }

      // Resolve this fee's tax rate(s) and attach them explicitly, mirroring
      // shipping. A unique 'fee-tax-<rate_id>' UID keeps it from auto-applying
      // to line items or other service charges.
      $applied = [];
      if ($taxes_enabled && $fee_tax > 0) {
        $built = $this->buildServiceChargeTaxes(
          (array) $fee->get_taxes(),
          'fee-tax-',
          $tax_type,
          'Fee Tax'
        );
        foreach ($built['taxes'] as $uid => $def) {
          if (!isset($fee_taxes[$uid])) {
            $fee_taxes[$uid] = $def;
          }
        }
        $applied = $built['applied'];
      }

      $taxable = !empty($applied);

      // For INCLUSIVE-tax stores send the tax-inclusive amount (Square extracts
      // the tax); for ADDITIVE send ex-tax (Square adds it on top).
      $fee_money = $is_tax_inclusive ? ($fee_amount + $fee_tax) : $fee_amount;

      $service_charge = [
        'name' => $fee_name ?: 'Additional fee',
        'scope' => 'ORDER',
        'calculation_phase' => $taxable ? 'SUBTOTAL_PHASE' : 'TOTAL_PHASE',
        'amount_money' => [
          'amount' => (int) round($fee_money * $multiplier),
          'currency' => $currency,
        ],
        'taxable' => $taxable,
      ];
      if ($taxable) {
        $service_charge['applied_taxes'] = $applied;
      }

      $service_charges[] = $service_charge;
    }

    return [
      'service_charges' => $service_charges,
      'taxes' => array_values($fee_taxes),
    ];
  }

  /**
   * Extract tip amount from order.
   * Free version doesn't support tips, so always returns 0.
   *
   * @param \WC_Order $order The WooCommerce order object.
   * @return float The tip amount (always 0 in free version).
   */
  public function extractTipAmount($order): float
  {
    return 0.0;
  }

  public function getOrderDiscounts($order): array
  {
    // ── 0) Feature flag ────────────────────────────────────────────────
    $plugin_settings = get_option('square-woo-sync_settings', []);
    $send_sq_discount = $plugin_settings['orders']['couponLineItem'] ?? true;

    if (!$send_sq_discount) {
      // Coupons are already baked into the line-item prices we send.
      return [];
    }
    $discounts = [];
    $currency = $order->get_currency();
    $multiplier = $this->get_currency_multiplier($currency);

    /* -------- figure out the tax-factor for this order ----------------- */
    $tax_factor = 1;
    if (wc_prices_include_tax() && get_option('woocommerce_calc_taxes') === 'yes') {
      $tax_inc = (float) $order->get_total_tax();
      $sub_inc = (float) $order->get_total();
      if ($tax_inc > 0 && $sub_inc > $tax_inc) {
        $tax_factor = 1 + ($tax_inc / ($sub_inc - $tax_inc));
      }
    }

    /* ---------- coupon discounts --------------------------------------- */
    foreach ($order->get_items('coupon') as $coupon_item) {
      $amount_exc = (float) $coupon_item->get_discount();  // ← no conversion

      if ($amount_exc > 0) {
        $discounts[] = [
          'uid' => 'order-discount-' . sanitize_title($coupon_item->get_code()),
          'name' => 'Total Discount (' . $coupon_item->get_code() . ')',
          'amount_money' => [
            'amount' => (int) round($amount_exc * $multiplier),  // cents
            'currency' => $currency,
          ],
          'scope' => 'ORDER',
        ];
      }
    }

    /* ---------- negative fees treated as discounts ---------------------- */
    foreach ($order->get_fees() as $fee) {
      $fee_name = $fee->get_name();

      // Skip fees handled separately
      if ($fee_name === 'Gift Card' || $fee_name === 'Tip') {
        continue;
      }

      $fee_amount = (float) $fee->get_total();

      // Only process negative fees as discounts
      if ($fee_amount < 0) {
        $amount_exc = abs($fee_amount);
        $discounts[] = [
          'uid' => 'fee-discount-' . sanitize_title($fee_name),
          'name' => $fee_name ?: 'Discount',
          'amount_money' => [
            'amount' => (int) round($amount_exc * $multiplier),
            'currency' => $currency,
          ],
          'scope' => 'ORDER',
        ];
      }
    }

    return $discounts;
  }

  public function formatNewCustomerData($order): array
  {
    // Initialize the base structure with potentially always available data
    $customerData = [
      'address' => [],  // Ensures the address is structured correctly
    ];

    // Define a helper function to safely add data if not empty
    $addIfNotEmpty = function ($key, $value) use (&$customerData) {
      if (!empty($value)) {
        // Check if the key is related to the address
        if (strpos($key, 'address_') === 0) {  // Address-related key
          // Remove the first occurrence of 'address_' from the key
          // This is done by replacing 'address_' with '', but only for the first occurrence
          $adjustedKey = preg_replace('/^address_/', '', $key, 1);
          // Add to the 'address' array with the correctly formatted key
          $customerData['address'][$adjustedKey] = $value;
        } else {
          $customerData[$key] = $value;
        }
      }
    };

    // Add address details with correct key formatting
    $addIfNotEmpty('address_address_line_1', $order->get_billing_address_1());
    $addIfNotEmpty('address_address_line_2', $order->get_billing_address_2());
    $addIfNotEmpty('address_country', $order->get_billing_country());
    $addIfNotEmpty('address_administrative_district_level_1', $order->get_billing_state());
    $addIfNotEmpty('address_locality', $order->get_billing_city());
    $addIfNotEmpty('address_postal_code', $order->get_billing_postcode());
    $addIfNotEmpty('address_first_name', $order->get_billing_first_name());
    $addIfNotEmpty('address_last_name', $order->get_billing_last_name());

    // Add other details
    $addIfNotEmpty('company_name', $order->get_billing_company());
    $addIfNotEmpty('email_address', $order->get_billing_email());
    $addIfNotEmpty('family_name', $order->get_billing_last_name());
    $addIfNotEmpty('given_name', $order->get_billing_first_name());

    return $customerData;
  }

  public function mapOrderStatus(string $status): string
  {
    $statusMap = [
      'pending' => 'DRAFT',
      'processing' => 'OPEN',
      'on-hold' => 'OPEN',
      'completed' => 'COMPLETED',
      'cancelled' => 'CANCELLED',
      'refunded' => 'CANCELLED',
      'failed' => 'CANCELLED',
    ];

    // return $statusMap[$status] ?? 'DRAFT';
    return 'OPEN';
  }

  private function get_modifier_price_incl_tax($modifier_id)
  {
    // Get the modifier settings
    $settings = get_option('square-woo-sync_settings', []);
    $modifier_mappings = isset($settings['modifiers']) ? $settings['modifiers'] : [];

    foreach ($modifier_mappings as $mapping) {
      foreach ($mapping['modifiers'] as $id => $modifier) {
        if ($id === $modifier_id) {
          if (isset($modifier['price'])) {
            return floatval($modifier['price']);
          } else {
            return 0;
          }
        }
      }
    }
    return 0;
  }

  /**
   * Build Square-ready line_items array for a WooCommerce order.
   * All money figures are sent *exclusive* of tax – Square adds GST via the
   * order-level tax object.
   *
   * @param \WC_Order $order
   * @param bool      $has_taxes  true if we attached an order tax (%10 GST)
   * @return array[]
   */
  public function getOrderLineItems(\WC_Order $order, array $tax_uids = [], bool $is_tax_inclusive = false): array
  {
    $items = [];
    $currency = $order->get_currency();
    $multiplier = $this->get_currency_multiplier($currency);

    /* ─── plugin settings ────────────────────────────────────────── */
    $settings = get_option('square-woo-sync_settings', []);
    $modifier_mappings = $settings['modifiers'] ?? [];
    $sync_modifiers = $settings['modifierSyncing'] ?? false;



    foreach ($order->get_items() as $item_id => $item) {
      $product = $item->get_product();
      $enable_decimal = Helpers::is_decimal_stock_enabled();
      $qty = $enable_decimal
        ? max(0.001, (float) $item->get_quantity())
        : max(1, (int) $item->get_quantity());

      /*
       * -----------------------------------------------------------
       * 1.  Get the true unit-price that the customer paid
       *     When tax is INCLUSIVE, we send the tax-inclusive amount to Square
       *     so Square knows the tax is already included (like official plugin)
       * ---------------------------------------------------------
       */
      $line_total_ex = (float) $item->get_total();      // exclusive of tax, after discounts
      $line_total_tax = (float) $item->get_total_tax(); // tax amount for this line

      // If tax-inclusive pricing, add tax to get the full amount the customer pays
      $line_total = $is_tax_inclusive ? ($line_total_ex + $line_total_tax) : $line_total_ex;
      $unit_total = $line_total / $qty;  // per-unit (tax-inclusive or exclusive based on setting)
     

      
      /*
       * -----------------------------------------------------------
       * 2.  Build Square modifiers and accumulate their ex-tax sum
       * ---------------------------------------------------------
       */
      $modifiers = [];
      $mods_ex_sum = 0.0;

      $addModifier = function (string $sq_id, float $price_ex) use (
        &$modifiers,
        &$mods_ex_sum,
        $currency,
        $multiplier
      ) {
        $mods_ex_sum += $price_ex;
        $modifiers[] = [
          'catalog_object_id' => $sq_id,
          'quantity' => '1',
          'base_price_money' => [
            'amount' => (int) round($price_ex * $multiplier),
            'currency' => $currency,
          ],
        ];
      };

      /* a) new saved modifiers ----------------------------------- */
      if ($sync_modifiers) {
        $saved = $item->get_meta('_pws_square_modifiers', true);
        if (is_array($saved)) {
          foreach ($saved as $m) {
            if (empty($m['square_mod_id']))
              continue;
            $addModifier($m['square_mod_id'], (float) ($m['price'] ?? 0));
          }
        }
      }

      /* b) legacy mapping fallback ------------------------------- */
      if (empty($modifiers) && !empty($modifier_mappings)) {
        // normalise order-item meta to lowercase array
        $flat_meta = [];
        foreach ($item->get_meta_data() as $md) {
          $flat_meta[strtolower($md->key)][] = (string) $md->value;
        }
        foreach ($modifier_mappings as $map) {
          $parent = strtolower($map['parent']);
          if (empty($flat_meta[$parent]))
            continue;

          // Text modifier – send the meta value as the modifier name
          if (isset($map['type']) && $map['type'] === 'TEXT') {
            foreach ($flat_meta[$parent] as $val) {
              $val = trim($val);
              if ($val !== '') {
                $modifiers[] = [
                  'catalog_object_id' => $map['listId'],
                  'name'              => $val,
                  'quantity'          => '1',
                  'base_price_money'  => [
                    'amount'   => 0,
                    'currency' => $currency,
                  ],
                ];
              }
            }
            continue;
          }

          foreach ($flat_meta[$parent] as $val) {
            foreach ($map['modifiers'] as $sq_id => $def) {
              if (stripos($val, $def['value']) !== false) {
                $addModifier($sq_id, (float) $def['price']);
              }
            }
          }
        }
      }

      /*
       * -----------------------------------------------------------
       * 3.  Base-unit price = unit_total − sum(modifiers)
       *     (tax-inclusive or exclusive based on WooCommerce setting)
       * ---------------------------------------------------------
       */
      $base_unit = max(0, $unit_total - $mods_ex_sum);

      /*
       * -----------------------------------------------------------
       * 4.  Assemble Square line_item
       * ---------------------------------------------------------
       */
      $line = [
        'name' => $item->get_name(),
        'quantity' => (string) $qty,
        'base_price_money' => [
          'amount' => (int) round($base_unit * $multiplier),
          'currency' => $currency,
        ],
        'item_type' => ($product && $product->get_type() === 'gift_card')
          ? 'GIFT_CARD'
          : 'ITEM',
        'metadata' => [
          'wc_item_id' => (string) $item_id,
        ],
      ];

      // Apply only the tax rates recorded for this line with non-zero amount
      $item_taxes = $item->get_taxes();
      $rate_totals = is_array($item_taxes) && isset($item_taxes['total']) ? (array) $item_taxes['total'] : [];
      $applied = [];
      foreach ($rate_totals as $rate_id => $amount) {
        if ($amount === '' || $amount === null || (float) $amount <= 0) {
          continue;
        }
        $uid = 'order-tax-' . $rate_id;
        // Only attach if the tax UID exists in the order-level tax list
        if (in_array($uid, $tax_uids, true)) {
          $applied[] = ['tax_uid' => $uid];
        }
      }
      if (!empty($applied)) {
        $line['applied_taxes'] = $applied;
      }
      if ($product) {
        $catalog_id = $product->is_type('simple')
          ? $product->get_meta('square_variation_id')
          : $product->get_meta('square_product_id');
        if ($catalog_id)
          $line['catalog_object_id'] = $catalog_id;
      }
      if ($modifiers)
        $line['modifiers'] = $modifiers;

      $items[] = $line;
    }

    return $items;
  }

  public function getCommonProductTaxRate($order)
  {
    foreach ($order->get_items() as $item_id => $item) {
      $_product = $item->get_product();
      if (!$_product)
        continue;

      $tax_class = $_product->get_tax_class();
      $tax_rates = \WC_Tax::get_base_tax_rates($tax_class);  // Retrieve tax rates based on product's tax class

      $rate = !empty($tax_rates) ? reset($tax_rates) : null;
      return $rate ? $rate['rate'] : 0;  // Return the first product's tax rate, or 0 if not applicable
    }

    return 0;  // Default to 0 if no products found
  }

  /**
   * Translate a WooCommerce tax map (['total' => [rate_id => amount]]) into the
   * Square `applied_taxes` references and the matching order-level tax
   * definitions a service charge needs to be taxed correctly.
   *
   * Square only taxes a service charge where a tax is explicitly referenced via
   * applied_taxes; the tax must NOT be ORDER-scoped (an ORDER-scoped tax would
   * auto-apply to every line item and double-tax the products), so we emit a
   * dedicated LINE_ITEM-scoped tax with a unique UID prefix and reference it
   * only from this service charge. Shared by shipping and fee service charges.
   *
   * @param array  $tax_map    WooCommerce item tax map (get_taxes()).
   * @param string $uid_prefix UID prefix, e.g. 'shipping-tax-' or 'fee-tax-'.
   * @param string $tax_type   'INCLUSIVE' | 'ADDITIVE'.
   * @param string $default_label Fallback tax label.
   * @return array{applied: array, taxes: array} applied_taxes refs + tax defs (keyed by uid)
   */
  private function buildServiceChargeTaxes(array $tax_map, string $uid_prefix, string $tax_type, string $default_label): array
  {
    $applied = [];
    $taxes = [];

    $rate_totals = isset($tax_map['total']) ? (array) $tax_map['total'] : [];
    foreach ($rate_totals as $rate_id => $amount) {
      if ($amount === '' || $amount === null || (float) $amount <= 0) {
        continue;
      }

      $pct_str = \WC_Tax::get_rate_percent($rate_id);
      $pct = (float) rtrim((string) $pct_str, '%');
      if ($pct <= 0) {
        continue; // exclude 0% rates
      }

      $uid = $uid_prefix . $rate_id;
      if (!isset($taxes[$uid])) {
        $taxes[$uid] = [
          'uid' => $uid,
          'name' => \WC_Tax::get_rate_label($rate_id) ?: $default_label,
          'percentage' => (string) $pct,
          'scope' => 'LINE_ITEM',
          'type' => $tax_type,
        ];
        $applied[] = ['tax_uid' => $uid];
      }
    }

    return ['applied' => $applied, 'taxes' => $taxes];
  }

  /**
   * Build the Square shipping service charge, wiring shipping VAT/tax through so
   * Square records it as tax instead of the gateway absorbing it as a "Rounding
   * Adjustment".
   *
   * In Square's Orders API a service charge can only be taxed by an ORDER-scoped
   * tax — the LINE_ITEM-scoped taxes the rest of the payload uses do not apply to
   * service charges. So when shipping is taxable we add a dedicated ORDER-scoped
   * tax entry for the shipping rate and reference it explicitly via applied_taxes
   * on the shipping service charge.
   *
   * Returns a structure the caller merges into the order payload:
   *   [ 'service_charges' => [...], 'taxes' => [...] ]
   *
   * @param \WC_Order $order
   * @return array{service_charges: array, taxes: array}
   */
  public function addShippingServiceCharge($order): array
  {
    $empty = ['service_charges' => [], 'taxes' => []];

    $shipping_total = (float) $order->get_shipping_total();  // shipping cost, ex-tax
    $shipping_tax = (float) $order->get_shipping_tax();       // shipping tax amount
    $currency = $order->get_currency();  // Order currency

    if ($shipping_total <= 0) {
      return $empty;
    }

    $multiplier = $this->get_currency_multiplier($currency);
    $taxes_enabled = get_option('woocommerce_calc_taxes') === 'yes';
    $is_tax_inclusive = get_option('woocommerce_prices_include_tax') === 'yes';
    $tax_type = $is_tax_inclusive ? 'INCLUSIVE' : 'ADDITIVE';

    // Mirror the line-item convention: for INCLUSIVE-tax stores Square is sent
    // the tax-inclusive amount and extracts the tax back out; for ADDITIVE
    // stores Square is sent the ex-tax amount and adds the tax on top.
    $shipping_amount = $is_tax_inclusive
      ? ($shipping_total + $shipping_tax)
      : $shipping_total;

    $applied_taxes = [];
    $shipping_taxes = [];

    if ($taxes_enabled && $shipping_tax > 0) {
      // Resolve the actual shipping tax rate(s) from the order's shipping items.
      // Each shipping item stores its taxes as ['total' => [rate_id => amount]].
      foreach ($order->get_items('shipping') as $shipping_item) {
        $built = $this->buildServiceChargeTaxes(
          (array) $shipping_item->get_taxes(),
          'shipping-tax-',
          $tax_type,
          'Shipping Tax'
        );
        foreach ($built['taxes'] as $uid => $def) {
          if (!isset($shipping_taxes[$uid])) {
            $shipping_taxes[$uid] = $def;
            $applied_taxes[] = ['tax_uid' => $uid];
          }
        }
      }
    }

    $shipping_taxable = !empty($applied_taxes);

    $service_charge = [
      'name' => 'Shipping',
      'scope' => 'ORDER',
      'calculation_phase' => $shipping_taxable ? 'SUBTOTAL_PHASE' : 'TOTAL_PHASE',
      'amount_money' => [
        'amount' => (int) wc_round_tax_total($shipping_amount * $multiplier),
        'currency' => $currency,
      ],
      'taxable' => $shipping_taxable,
    ];

    if ($shipping_taxable) {
      $service_charge['applied_taxes'] = $applied_taxes;
    }

    return [
      'service_charges' => [$service_charge],
      'taxes' => array_values($shipping_taxes),
    ];
  }

  public function addFeeLineItems($order): array
  {
    $line_items = [];
    $currency = $order->get_currency();  // Order currency
    $multiplier = $this->get_currency_multiplier($currency);

    foreach ($order->get_fees() as $fee_key => $fee) {
      $fee_amount = $fee->get_amount();  // Fee amount
      $fee_name = $fee->get_name();  // Fee name

      if ($fee_amount != 0) {
        $line_items[] = [
          'name' => $fee_name ?: 'Additional Fee',
          'quantity' => '1',
          'base_price_money' => [
            'amount' => (int) round($fee_amount * $multiplier),  // Convert to cents
            'currency' => $currency,
          ],
          'item_type' => 'ITEM',
        ];
      }
    }

    return $line_items;
  }

  public function getProductTaxRate($_product)
  {
    if (!$_product)
      return 0;

    $tax_class = $_product->get_tax_class();
    $tax_rates = \WC_Tax::get_base_tax_rates($tax_class);  // Retrieve tax rates based on product's tax class

    // Assuming single tax rate per class for simplicity, otherwise, you'd need to handle multiple rates
    $rate = !empty($tax_rates) ? reset($tax_rates) : null;

    return $rate ? $rate['rate'] : 0;  // Return the tax rate, or 0 if not applicable
  }

  public function getOrderFulfillments($order): array
  {
    // Retrieve the settings from the options table
    $settings = get_option('square-woo-sync_settings', []);
    $order_settings = $settings['orders'] ?? [];  // Corrected key

    // Default values
    $pickup_methods = $order_settings['pickupMethod'] ?? ['local_pickup'];
    // Free version: Square DELIVERY fulfillment mapping is a Pro feature.
    $delivery_methods = [];

    // Handle backward compatibility - convert string to array if needed
    if (!is_array($pickup_methods)) {
      $pickup_methods = !empty($pickup_methods) ? [$pickup_methods] : ['local_pickup'];
    }

    // Cover both legacy local_pickup and WC Blocks pickup_location method IDs.
    $pickup_methods = \Pixeldev\SquareWooSync\Common\Helpers::expand_pickup_method_aliases($pickup_methods);

    // Check if the order has shipping details
    $has_shipping = $order->get_shipping_address_1() || $order->get_shipping_address_2() || $order->get_shipping_city() || $order->get_shipping_postcode() || $order->get_shipping_country();

    // Initialize fulfillment type
    $fulfillment_type = null;

    // Check if the order is for pickup or delivery
    $shipping_lines = $order->get_shipping_methods();
    $is_pickup = false;

    foreach ($shipping_lines as $shipping_item) {
      $method_id = $shipping_item->get_method_id();
      if (in_array($method_id, $pickup_methods)) {
        $fulfillment_type = 'PICKUP';
        break;
      } elseif (in_array($method_id, $delivery_methods)) {
        $fulfillment_type = 'DELIVERY';
        break;
      }
    }

    // If not pickup, return shipment fulfillment details
    if ($fulfillment_type === 'DELIVERY' && $has_shipping) {
      // Check for delivery date/time from meta first, then fallback to orderable
      $order_date = $order->get_meta('delivery_date');
      $order_time = $order->get_meta('delivery_time');

      // Fallback to orderable if delivery meta is not present
      if (empty($order_date) || empty($order_time)) {
        $is_orderable = isset($order_settings['orderable']) && $order_settings['orderable'] === true;
        if ($is_orderable) {
          $order_date = sanitize_text_field($order->get_meta('orderable_order_date'));
          $order_time = sanitize_text_field($order->get_meta('orderable_order_time'));
        }
      }

      // Determine WordPress timezone
      $timezone = wp_timezone();

      // Build recipient data
      $recipient = [
        'address' => [
          'address_line_1' => $order->get_shipping_address_1(),
          'address_line_2' => $order->get_shipping_address_2(),
          'administrative_district_level_1' => $order->get_shipping_state(),
          'locality' => $order->get_shipping_city(),
          'postal_code' => $order->get_shipping_postcode(),
          'country' => $order->get_shipping_country(),
        ],
        'display_name' => $order->get_formatted_billing_full_name(),
        'email_address' => $order->get_billing_email(),
        'phone_number' => $order->get_billing_phone(),
      ];

      // Check if specific delivery time is provided (SCHEDULED) or use ASAP
      if (!empty($order_date) && !empty($order_time)) {
        // SCHEDULED: specific delivery time provided
        try {
          $delivery_datetime_str = $order_date . ' ' . $order_time;
          $delivery_at = new \DateTime($delivery_datetime_str, $timezone);
          $delivery_at->setTimezone(new \DateTimeZone('UTC'));
          $delivery_at_formatted = $delivery_at->format('Y-m-d\TH:i:s.v\Z');

          $delivery_fulfillment = [
            'type' => 'DELIVERY',
            'state' => 'PROPOSED',
            'delivery_details' => [
              'recipient' => $recipient,
              'schedule_type' => 'SCHEDULED',
              'deliver_at' => $delivery_at_formatted,
              'managed_delivery' => false,
              'note' => 'Your order will be delivered to your address.',
            ]
          ];

          return [$delivery_fulfillment];
        } catch (\Exception $e) {
          error_log('Error calculating delivery_at time: ' . $e->getMessage());
          return [];
        }
      } else {
        // ASAP: Square auto-calculates deliver_at from prep_time_duration
        $preparation_time = $order_settings['preparationTime'] ?? 0;
        $prep_time_duration = 'PT' . $preparation_time . 'M';

        $delivery_fulfillment = [
          'type' => 'DELIVERY',
          'state' => 'PROPOSED',
          'delivery_details' => [
            'recipient' => $recipient,
            'schedule_type' => 'ASAP',
            'prep_time_duration' => $prep_time_duration,
            'managed_delivery' => false,
            'note' => 'Your order will be delivered to your address.',
          ]
        ];

        return [$delivery_fulfillment];
      }
    }

    // Set pickup variables only if pickup is true
    if ($fulfillment_type === 'PICKUP') {
      // Check for pickup date/time from our pickup block first, then fallback to orderable
      $order_date = $order->get_meta('pickup_date');
      $order_time = $order->get_meta('pickup_time');

      // Fallback to orderable if pickup block data is not present
      if (empty($order_date) || empty($order_time)) {
        $is_orderable = isset($order_settings['orderable']) && $order_settings['orderable'] === true;
        if ($is_orderable) {
          $order_date = $order->get_meta('orderable_order_date');
          $order_time = $order->get_meta('orderable_order_time');
        }
      }

      if (!empty($order_date) && !empty($order_time)) {
        // Log the raw meta data
        \Pixeldev\SquareWooSync\Logger\DebugLogger::log(
          'PICKUP',
          'Pickup datetime from order meta',
          [
            'order_id' => $order->get_id(),
            'pickup_date' => $order_date,
            'pickup_time' => $order_time,
          ],
          'info'
        );

        // Combine date and time into a single string
        $pickup_datetime_str = $order_date . ' ' . $order_time;

        if (function_exists('wp_timezone')) {
          $timezone = wp_timezone();
          error_log('Using wp_timezone(): ' . $timezone->getName());
        } else {
          // Fallback for WordPress versions < 5.3
          $timezone_string = get_option('timezone_string');
          if (!empty($timezone_string)) {
            try {
              $timezone = new \DateTimeZone($timezone_string);
            } catch (\Exception $e) {
              error_log('Error setting timezone from timezone_string: ' . $e->getMessage());
              $timezone = new \DateTimeZone('UTC');
            }
          } else {
            $gmt_offset = get_option('gmt_offset');
            // Convert GMT offset to hours and minutes
            $hours = (int) $gmt_offset;
            $minutes = ($gmt_offset - $hours) * 60;
            $offset = sprintf('%+03d:%02d', $hours, $minutes);
            try {
              $timezone = new \DateTimeZone($offset);
            } catch (\Exception $e) {
              error_log('Error setting timezone from gmt_offset: ' . $e->getMessage());
              $timezone = new \DateTimeZone('UTC');
            }
          }
        }

        // Create DateTime object from meta values
        try {
          $pickup_at = new \DateTime($pickup_datetime_str, $timezone);

            // Log the parsed datetime
          \Pixeldev\SquareWooSync\Logger\DebugLogger::log(
            'PICKUP',
            'Parsed pickup datetime',
            [
              'order_id' => $order->get_id(),
              'input_string' => $pickup_datetime_str,
              'timezone' => $timezone->getName(),
              'parsed_result' => $pickup_at->format('Y-m-d H:i:s T (e)'),
            ],
            'info'
          );
        } catch (\Exception $e) {
          error_log('Error parsing pickup datetime: ' . $e->getMessage());
          // Fallback to default logic if parsing fails
          $preparation_time = $order_settings['preparationTime'] ?? 0;  // Default to 60 minutes
          $pickup_window_duration = $order_settings['pickupWindowDuration'] ?? 'P1D';  // Default to 1 day
          $pickup_schedule = $order_settings['pickupSchedule'] ?? [];

          // Calculate the preparation time duration in ISO 8601 format (e.g., 'PT60M' for 60 minutes)
          $prep_time_duration = 'PT' . $preparation_time . 'M';

          // Calculate the initial pickup time (current time + preparation time) using the WordPress timezone
          $pickup_at = (new \DateTime('now', $timezone))
            ->add(new \DateInterval($prep_time_duration));

          // Adjust the pickup_at time based on the pickup schedule
          if (empty($pickup_schedule)) {
            $pickup_at = (new \DateTime('now', $timezone))->add(new \DateInterval('PT30M'));
          } else {
            $pickup_at = $this->adjustPickupTime($pickup_at, $pickup_schedule, $timezone);
          }
        }

        // Convert the pickup time to UTC for the Square API
        $pickup_at_formatted = $pickup_at->setTimezone(new \DateTimeZone('UTC'))->format(\DateTime::RFC3339);

        // Log for debugging timezone conversion
        \Pixeldev\SquareWooSync\Logger\DebugLogger::log(
          'PICKUP',
          'Sending pickup time to Square',
          [
            'order_id' => $order->get_id(),
            'original_date' => $order_date,
            'original_time' => $order_time,
            'wp_timezone' => $timezone->getName(),
            'utc_for_square' => $pickup_at_formatted,
            'schedule_type' => 'SCHEDULED',
          ],
          'info'
        );

        // You might want to set an expiration based on your requirements
        $expires_at = (new \DateTime('now', new \DateTimeZone('UTC')))
          ->add(new \DateInterval('P7D'))
          ->format(\DateTime::RFC3339);

        return [
          [
            'type' => 'PICKUP',
            'state' => 'PROPOSED',
            'pickup_details' => [
              'recipient' => [
                'display_name' => $order->get_formatted_billing_full_name(),
                'email_address' => $order->get_billing_email(),
                'phone_number' => $order->get_billing_phone(),
              ],
              'schedule_type' => 'SCHEDULED',
              'pickup_at' => $pickup_at_formatted,
              'note' => 'Please pick up your order at the front desk.',
            ]
          ]
        ];
      } else {
        // Existing logic when meta keys are not present or 'orderable' is false
        $preparation_time = $order_settings['preparationTime'] ?? 0;  // Default to 60 minutes
        $pickup_window_duration = $order_settings['pickupWindowDuration'] ?? 'P1D';  // Default to 1 day
        $pickup_schedule = $order_settings['pickupSchedule'] ?? [];

        // Calculate the preparation time duration in ISO 8601 format (e.g., 'PT60M' for 60 minutes)
        $prep_time_duration = 'PT' . $preparation_time . 'M';

        // Get the timezone set in WordPress settings
        $wp_timezone_string = get_option('timezone_string') ?: 'UTC';
        try {
          $timezone = new \DateTimeZone($wp_timezone_string);
        } catch (\Exception $e) {
          error_log('Error setting timezone: ' . $e->getMessage());
          $timezone = new \DateTimeZone('UTC');
        }

        // Calculate the preparation time duration in ISO 8601 format (e.g., 'PT60M' for 60 minutes)
        $prep_time_duration = 'PT' . $preparation_time . 'M';

        if (function_exists('wp_timezone')) {
          $timezone = wp_timezone();
        } else {
          // Fallback for WordPress versions < 5.3
          $timezone_string = get_option('timezone_string');
          if (!empty($timezone_string)) {
            try {
              $timezone = new \DateTimeZone($timezone_string);
            } catch (\Exception $e) {
              error_log('Error setting timezone from timezone_string: ' . $e->getMessage());
              $timezone = new \DateTimeZone('UTC');
            }
          } else {
            $gmt_offset = get_option('gmt_offset');
            // Convert GMT offset to hours and minutes
            $hours = (int) $gmt_offset;
            $minutes = ($gmt_offset - $hours) * 60;
            $offset = sprintf('%+03d:%02d', $hours, $minutes);
            try {
              $timezone = new \DateTimeZone($offset);
            } catch (\Exception $e) {
              error_log('Error setting timezone from gmt_offset: ' . $e->getMessage());
              $timezone = new \DateTimeZone('UTC');
            }
          }
        }

        // Calculate initial pickup time (current time + preparation time) using the WordPress timezone
        $pickup_at = (new \DateTime('now', $timezone))
          ->add(new \DateInterval($prep_time_duration));

        // Adjust the pickup_at time based on the pickup schedule
        if (empty($pickup_schedule)) {
          $pickup_at = (new \DateTime('now', $timezone))->add(new \DateInterval('PT30M'));
        } else {
          $pickup_at = $this->adjustPickupTime($pickup_at, $pickup_schedule, $timezone);
        }

        // Convert the pickup time to UTC for the Square API
        $pickup_at_formatted = $pickup_at->setTimezone(new \DateTimeZone('UTC'))->format(\DateTime::RFC3339);

        $expires_at = (new \DateTime('now', new \DateTimeZone('UTC')))
          ->add(new \DateInterval('P7D'))
          ->format(\DateTime::RFC3339);

        return [
          [
            'type' => 'PICKUP',
            'state' => 'PROPOSED',
            'pickup_details' => [
              'recipient' => [
                'display_name' => $order->get_formatted_billing_full_name(),
                'email_address' => $order->get_billing_email(),
                'phone_number' => $order->get_billing_phone(),
              ],
              'schedule_type' => 'ASAP',
              'pickup_at' => $pickup_at_formatted,
              'prep_time_duration' => $prep_time_duration,
              'note' => 'Please pick up your order at the front desk.',
            ]
          ]
        ];
      }
    }

    if ($has_shipping) {
      return [
        [
          'type' => 'SHIPMENT',
          'state' => 'PROPOSED',
          'shipment_details' => [
            'recipient' => [
              'address' => [
                'address_line_1' => $order->get_shipping_address_1(),
                'address_line_2' => $order->get_shipping_address_2(),
                'administrative_district_level_1' => $order->get_shipping_state(),
                'locality' => $order->get_shipping_city(),
                'postal_code' => $order->get_shipping_postcode(),
                'country' => $order->get_shipping_country(),
              ],
              'display_name' => $order->get_formatted_billing_full_name(),
              'email_address' => $order->get_billing_email(),
              'phone_number' => $order->get_billing_phone(),
            ],
            'carrier' => '',  // Optional
            'shipping_note' => '',  // Optional
            'tracking_number' => '',  // Optional
            'tracking_url' => '',  // Optional
          ]
        ]
      ];
    }

    return [];
  }

  /**
   * Adjusts the pickup time based on the pickup schedule.
   *
   * @param \DateTime $pickup_at The initial pickup time.
   * @param array $pickup_schedule The pickup schedule from settings.
   * @param \DateTimeZone $timezone The timezone for adjustments.
   * @return \DateTime Adjusted pickup time.
   */
  private function adjustPickupTime(\DateTime $pickup_at, array $pickup_schedule, \DateTimeZone $timezone): \DateTime
  {
    $pickup_day = $pickup_at->format('l');
    $pickup_date = $pickup_at->format('Y-m-d');
    $day_schedule = $pickup_schedule[$pickup_day] ?? [];

    // Default time values
    $default_from = '09:00';
    $default_to = '17:00';

    // Get the enabled status and times from the schedule, or apply defaults.
    $enabled = $day_schedule['enabled'] ?? false;
    $from_time = $day_schedule['from'] ?? $default_from;
    $to_time = $day_schedule['to'] ?? $default_to;

    // Create DateTime objects for the start and end of the available window
    $available_start = new \DateTime("$pickup_date $from_time", $timezone);
    $available_end = new \DateTime("$pickup_date $to_time", $timezone);

    // If the pickup time falls within the available window today, use it.
    if ($enabled && $pickup_at >= $available_start && $pickup_at <= $available_end) {
      return $pickup_at;
    }

    // If the pickup time is before today's available window, adjust to the start time.
    if ($enabled && $pickup_at < $available_start) {
      return $available_start;
    }

    // If today isn't suitable, move to the next day's window.
    $pickup_at->modify('+1 day')->setTime(0, 0);
    return $this->adjustPickupTime($pickup_at, $pickup_schedule, $timezone);
  }

  public function search_orders(WP_REST_Request $request): WP_REST_Response
  {
    // Make sure WooCommerce is available
    $woocommerceInstalled = $this->check_woocommerce();
    if (!$woocommerceInstalled) {
      return new WP_REST_Response(
        ['error' => esc_html__('Woocommerce not installed or activated', 'squarewoosync')],
        424
      );
    }

    // Gather parameters
    $page = max(1, (int) $request->get_param('page'));
    $per_page = max(1, (int) $request->get_param('per_page') ?: 20);
    $search = trim((string) $request->get_param('search', ''));  // partial match
    $status = trim((string) $request->get_param('status', ''));  // e.g. "wc-completed"

    // Build the meta_query for partial matches in billing first/last/email
    $meta_query = [];
    if (!empty($search)) {
      $meta_query = [
        'relation' => 'OR',
        [
          'key' => '_billing_first_name',
          'value' => $search,
          'compare' => 'LIKE',
        ],
        [
          'key' => '_billing_last_name',
          'value' => $search,
          'compare' => 'LIKE',
        ],
        [
          'key' => '_billing_email',
          'value' => $search,
          'compare' => 'LIKE',
        ],
      ];
    }

    // Build arguments for wc_get_orders
    // We set 'paginate' => true so it returns an object with ->orders, ->max_num_pages, ->total
    // We also exclude 'wc-checkout-draft' status by adding 'status__not_in'.
    $args = [
      'limit' => $per_page,
      'page' => $page,
      'paginate' => true,
      'meta_query' => $meta_query,
    ];

    $args['status'] = ['wc-pending', 'wc-processing', 'wc-on-hold', 'wc-completed', 'wc-cancelled', 'wc-refunded', 'wc-failed'];

    // If a status param is provided (e.g., "wc-completed"), add it
    if (!empty($status)) {
      $args['status'] = $status;
    }

    // Query the orders
    $results = wc_get_orders($args);
    if (!is_object($results) || !isset($results->orders)) {
      // No orders or unexpected result
      return new WP_REST_Response([], 200);
    }

    $orders = $results->orders;
    $total_found = $results->total;
    $max_pages = $results->max_num_pages;

    // Build array of the same shape as your get_orders method
    $orders_data = [];
    foreach ($orders as $order) {
      if (!($order instanceof \WC_Order)) {
        continue;  // skip non-WC_Order results
      }

      // Build the "customer_data"
      $customer_data = [
        'email' => $order->get_billing_email(),
        'company' => $order->get_billing_company(),
        'first_name' => $order->get_billing_first_name(),
        'last_name' => $order->get_billing_last_name(),
      ];
      if (method_exists($order, 'get_customer_id') && $order->get_customer_id()) {
        $customer_data['id'] = $order->get_customer_id();
      }

      // Build line items data
      $line_items_data = [];
      foreach ($order->get_items() as $item) {
        $product = $item->get_product();
        if (!$product) {
          $line_items_data[] = [
            'product_name' => $item->get_name(),
            'product_id' => $item->get_product_id(),
            'sku' => '',
            'image' => '',
            'quantity' => $item->get_quantity(),
            'price' => '',
            'square_product_id' => '',
            'total' => $item->get_total(),
          ];
        } else {
          $image_id = get_post_thumbnail_id($product->get_id());
          $featured_image_url = wp_get_attachment_image_url($image_id, 'thumbnail');
          $square_id = $product->get_meta('square_product_id');

          $line_items_data[] = [
            'product_name' => $item->get_name(),
            'product_id' => $item->get_product_id(),
            'sku' => $product->get_sku(),
            'image' => $featured_image_url,
            'quantity' => $item->get_quantity(),
            'price' => $product->get_price(),
            'square_product_id' => $square_id ? $square_id : '',
            'total' => $item->get_total(),
          ];
        }
      }

      // Build "square_data" if stored
      $square_data = $order->get_meta('square_data', true);

      // Retrieve all order meta data
      $order_meta = [];
      $meta_data_objs = $order->get_meta_data();
      foreach ($meta_data_objs as $m) {
        $order_meta[$m->key] = $m->value;
      }

      // Build final array matching the original structure
      $orders_data[] = [
        'id' => $order->get_id(),
        'status' => $order->get_status(),
        'total' => $order->get_total(),
        'order_total' => $order->get_total(),
        'order_subtotal' => $order->get_subtotal(),
        'total_tax' => $order->get_total_tax(),
        'shipping_total' => $order->get_shipping_total(),
        'discount_total' => $order->get_total_discount(),
        'date' => $order->get_date_created()
          ? get_date_from_gmt($order->get_date_created(), 'M jS Y, g:ia')
          : null,
        'customer' => $customer_data,
        'line_items' => array_values($line_items_data),
        'square_data' => !empty($square_data) ? $square_data : null,
        'meta_data' => $order_meta,
      ];
    }

    // Return a paginated response with headers
    $response = new WP_REST_Response($orders_data, 200);
    $response->header('X-WP-Total', $total_found);
    $response->header('X-WP-TotalPages', $max_pages);

    return $response;
  }

  /**
   * Retrieves orders from WooCommerce with pagination.
   *
   * @param WP_REST_Request $request Request object.
   * @return WP_REST_Response Response object on success, or a response object encapsulating WP_Error on failure.
   */
  public function get_orders(WP_REST_Request $request): WP_REST_Response
  {
    $woocommerceInstalled = $this->check_woocommerce();
    if (!$woocommerceInstalled) {
      // Consistently create a WP_REST_Response object for the error
      return new WP_REST_Response(['error' => esc_html__('Woocommerce not installed or activated', 'squarewoosync')], 424);
    }

    $page = $request->get_param('page') ? intval($request->get_param('page')) : 1;
    $per_page = $request->get_param('per_page') ? intval($request->get_param('per_page')) : 10;

    $args = [
      'limit' => $per_page ? $per_page : -1,
      'pagination' => true,
      'page' => $page ? $page : 0,
    ];

    $orders = wc_get_orders($args);

    if (is_wp_error($orders)) {
      $error_message = $orders->get_error_message();
      $error_data = $orders->get_error_data();
      $status = isset($error_data['status']) ? $error_data['status'] : 500;
      // Return a consistent error object
      return new WP_REST_Response(['error' => esc_html($error_message)], $status);
    }

    if (empty($orders)) {
      return new WP_REST_Response([], 200);
    }

    $orders_data = array_map(function ($order) {
      if (!($order instanceof \WC_Order)) {
        // Handle non-WC_Order objects, such as WC_Order_Refund, or simply skip them
        return null;  // or continue with some other logic
      }

      // Directly retrieving customer information from the order
      $customer_data = [
        'email' => $order->get_billing_email(),
        'company' => $order->get_billing_company(),
        'first_name' => $order->get_billing_first_name(),
        'last_name' => $order->get_billing_last_name(),
        // Include additional customer details as necessary
      ];

      // Conditionally add the customer ID if it exists
      if (method_exists($order, 'get_customer_id') && $order->get_customer_id()) {
        $customer_data['id'] = $order->get_customer_id();
      }

      // Line items
      $line_items_data = array_map(function ($item) {
        // Get the product object
        $product = $item->get_product();

        // Check if $product is not false
        if (!$product) {
          return [
            'product_name' => $item->get_name(),
            'product_id' => $item->get_product_id(),
            'sku' => '',
            'image' => '',
            'quantity' => $item->get_quantity(),
            'price' => '',
            'square_product_id' => '',
            'total' => $item->get_total(),
            'meta_data' => [],  // No meta data if product is not found
          ];
        }

        $product_id = $product->get_id();  // Get the product ID
        $image_id = get_post_thumbnail_id($product_id);
        $featured_image_url = wp_get_attachment_image_url($image_id, 'thumbnail');
        // Retrieve the square_product_id meta value for the product
        $square_product_id = $product ? $product->get_meta('square_product_id') : '';

        return [
          'product_name' => $item->get_name(),
          'product_id' => $item->get_product_id(),
          'sku' => $product->get_sku(),
          'image' => $featured_image_url,
          'quantity' => $item->get_quantity(),
          'price' => $product->get_price(),
          'square_product_id' => $square_product_id,
          'total' => $item->get_total(),
        ];
      }, $order->get_items());

      $square_data = $order->get_meta('square_data', true);

      // Retrieve all order meta data
      $order_meta = [];
      $meta_data = $order->get_meta_data();
      foreach ($meta_data as $meta) {
        $order_meta[$meta->key] = $meta->value;
      }

      return [
        'id' => $order->get_id(),
        'status' => $order->get_status(),
        'total' => $order->get_total(),
        'order_total' => $order->get_total(),  // Total amount of the order.
        'order_subtotal' => $order->get_subtotal(),  // Total amount before taxes and shipping.
        'total_tax' => $order->get_total_tax(),  // Total tax amount for the order.
        'shipping_total' => $order->get_shipping_total(),  // Total shipping amount for the order.
        'discount_total' => $order->get_total_discount(),  // Total discount amount applied to the order.
        'date' => get_date_from_gmt($order->get_date_created(), 'M jS Y, g:ia'),
        'customer' => $customer_data,
        'line_items' => array_values($line_items_data),  // Ensure the array is reindexed
        'square_data' => !empty($square_data) ? $square_data : null,
        'meta_data' => $order_meta,  // Include all order meta data
      ];
    }, $orders);

    return new WP_REST_Response([
      'orders' => $orders_data,
      'total' => count($orders),
      'max_num_pages' => ceil(count($orders) / $per_page),
    ], 200);
  }
}
