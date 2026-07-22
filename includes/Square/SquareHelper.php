<?php

/**
 * SquareHelper
 *
 * Handles every direct request to the Square API for SquareSync for Woo.
 * --------------------------------------------------------------------------
 *  • **Token precedence**
 *      1. AES-256-GCM token stored by {@see Pixeldev\SquareWooSync\Security\SquareTokenManager}.
 *      2. Legacy AES-256-CBC token saved in the plugin settings (for older installs).
 *
 *  • **Reliability**
 *      – Exponential back-off with jitter (429 / 500 / 503).  
 *      – FIFO queue with 200 ms spacing to evade rate limits.
 *
 *  • **Feature surface**
 *      – Webhook subscription helpers.  
 *      – Inventory & product synchronisation.  
 *      – Variation / image upload utilities.
 *
 * @package Pixeldev\SquareWooSync\Square
 */

namespace Pixeldev\SquareWooSync\Square;

use Pixeldev\SquareWooSync\Security\SquareTokenManager;
use Pixeldev\SquareWooSync\Woo\WooImport;
use Pixeldev\SquareWooSync\Logger\Logger;
use Pixeldev\SquareWooSync\Common\Helpers;

defined('ABSPATH') || exit;

/**
 * Class SquareHelper
 */
class SquareHelper
{

  /** @var string|null Decrypted token chosen during instantiation */
  private $access_token;

  /** @var string Legacy static CBC key (kept until all sites migrate) */
  private $encryption_key = 'EE8E1E71AA6E692DB5B7C6E2AEB7D';

  /** @var array<int,array<string,mixed>> Simple FIFO queue */
  private static $request_queue = [];

  /** @var bool Processing flag */
  private static $processing = false;

  /** @var array<string> Mapping of Woo→Square categories created in-flight */
  private $square_categories = [];

  /* ─────────────────────────────────────────────────────────────────────
	 *  ── Lifecycle ──
	 * ─────────────────────────────────────────────────────────────────── */

  /**
   * Constructor.
   * Resolves the correct access token and caches it.
   */
  public function __construct()
  {
    $this->access_token = $this->resolve_access_token();
  }

  /**
   * Choose the best available access token.
   *
   * Order: new OAuth token → legacy encrypted token → null.
   *
   * @return string|null Plain token or null when none exists.
   */
  private function resolve_access_token(): ?string
  {
    // 1. Preferred AES-GCM token.
    $oauth_token = SquareTokenManager::get();
    if ($oauth_token) {
      return $oauth_token;
    }

    // 2. Fallback to legacy AES-CBC token (settings option).
    $settings         = get_option('square-woo-sync_settings', []);
    $legacy_encrypted = $settings['access_token'] ?? null;

    return $legacy_encrypted
      ? $this->decrypt_access_token($legacy_encrypted)
      : null;
  }

  /* ─────────────────────────────────────────────────────────────────────
	 *  ── Core Request Logic ──
	 * ─────────────────────────────────────────────────────────────────── */

  /**
   * Perform a Square API call with automatic retries.
   *
   * @param string      $endpoint     Endpoint beginning with `/`.
   * @param string      $method       HTTP verb (`GET`, `POST`, …).
   * @param array|null  $body         Payload (will be json-encoded).
   * @param string|null $op_token     Override bearer token for one request.
   * @param bool        $use_backoff  Retry on 429/500/503?
   *
   * @return array{success:bool, data?:mixed, error?:string}
   */
  public function square_api_request(
    string $endpoint,
    string $method      = 'GET',
    $body               = null,
    ?string $op_token   = null,
    bool $use_backoff   = true
  ): array {

    $settings  = get_option('square-woo-sync_settings', []);
    $token     = $op_token ?? $this->access_token;
    
    // Log the request for debugging
    if (class_exists('\Pixeldev\SquareWooSync\Logger\DebugLogger') && $endpoint === '/orders/search') {
      \Pixeldev\SquareWooSync\Logger\DebugLogger::log('SQUARE_API', 'Making Square API request', [
        'endpoint' => $endpoint,
        'method' => $method,
        'body' => $body,
        'has_token' => !empty($token)
      ], 'debug');
    }

    $base_url  = (isset($settings['environment']) && 'sandbox' === $settings['environment'])
      ? 'https://connect.squareupsandbox.com/v2'
      : 'https://connect.squareup.com/v2';

    $url  = $base_url . $endpoint;
    $args = [
      'method'      => $method,
      'headers'     => [
        'Authorization' => 'Bearer ' . esc_attr($token),
        'Content-Type'  => 'application/json',
        'Accept'        => 'application/json',
      ],
      'body'        => $body ? wp_json_encode($body) : '',
      'data_format' => 'body',
      'timeout'     => 30, // Increase timeout for complex requests (e.g., product exports with images)
    ];

    // Exponential back-off variables.
    $backoff_factor       = 2;
    $retry_interval       = 1;          // seconds
    $status_codes_retry   = [429, 500, 503];
    $max_retry_wait_time  = 60;         // seconds
    $max_retries          = 5;
    $retry_count          = 0;

    do {
      $response = wp_remote_request(esc_url_raw($url), $args);
      $code     = wp_remote_retrieve_response_code($response);

      if (in_array($code, $status_codes_retry, true) && $use_backoff) {
        $wait   = min(pow($backoff_factor, $retry_count) * $retry_interval, $max_retry_wait_time);
        $jitter = rand(0, 1000) / 1000;
        sleep($wait + $jitter);
        $retry_count++;
      } else {
        break;
      }
    } while ($retry_count <= $max_retries);

    $body_raw = wp_remote_retrieve_body($response);

    if (is_wp_error($response)) {
      error_log('[Square] WP_Error: ' . $response->get_error_message());
      return ['success' => false, 'error' => $response->get_error_message()];
    }

    $decoded = json_decode($body_raw, true);

    // Handle expired/invalid tokens
    if ($code === 401 && isset($decoded['errors'][0]['code']) && 
        in_array($decoded['errors'][0]['code'], ['UNAUTHORIZED', 'ACCESS_TOKEN_EXPIRED'], true)) {
        
        error_log('[Square] Token expired or unauthorized, attempting refresh...');
        
        // Try to refresh the token
        SquareTokenManager::refresh_tokens_job();
        
        // Get the new token
        $new_token = SquareTokenManager::get();
        if ($new_token && $new_token !== $token) {
            error_log('[Square] Token refreshed successfully, retrying request...');
            
            // Update the token for future requests
            $this->access_token = $new_token;
            
            // Retry the request with the new token
            $args['headers']['Authorization'] = 'Bearer ' . esc_attr($new_token);
            $response = wp_remote_request(esc_url_raw($url), $args);
            $code = wp_remote_retrieve_response_code($response);
            $body_raw = wp_remote_retrieve_body($response);
            $decoded = json_decode($body_raw, true);
        } else {
            error_log('[Square] Token refresh failed or returned same token');
        }
    }

    if ($code >= 200 && $code < 300) {
      // Log successful response for orders endpoint
      if (class_exists('\Pixeldev\SquareWooSync\Logger\DebugLogger') && $endpoint === '/orders/search') {
        $orders_count = 0;
        if (isset($decoded['order_entries'])) {
          $orders_count = count($decoded['order_entries']);
        } elseif (isset($decoded['orders'])) {
          $orders_count = count($decoded['orders']);
        }
        
        $cursor = isset($decoded['cursor']) ? 'present' : 'none';
        
        \Pixeldev\SquareWooSync\Logger\DebugLogger::log('SQUARE_API', 'Square API response success', [
          'endpoint' => $endpoint,
          'orders_count' => $orders_count,
          'order_entries_count' => isset($decoded['order_entries']) ? count($decoded['order_entries']) : 'N/A',
          'cursor' => $cursor,
          'has_orders_key' => isset($decoded['orders']) ? 'yes' : 'no',
          'has_order_entries_key' => isset($decoded['order_entries']) ? 'yes' : 'no',
          'response_keys' => array_keys($decoded ?? [])
        ], 'success');
      }
      
      return ['success' => true, 'data' => $decoded];
    }

    // Non-2xx response → extract detailed error information if present.
    $error_message = sprintf(
      'Square API request failed. Status: %s. Response: %s',
      $code,
      $body_raw
    );

    // If Square returned structured errors, format them nicely
    if (isset($decoded['errors']) && is_array($decoded['errors'])) {
      $error_details = [];
      foreach ($decoded['errors'] as $error) {
        $detail_parts = [];
        if (isset($error['code'])) {
          $detail_parts[] = '[' . $error['code'] . ']';
        }
        if (isset($error['detail'])) {
          $detail_parts[] = $error['detail'];
        }
        if (isset($error['field'])) {
          $detail_parts[] = '(Field: ' . $error['field'] . ')';
        }
        if (!empty($detail_parts)) {
          $error_details[] = implode(' ', $detail_parts);
        }
      }

      if (!empty($error_details)) {
        $error_message = implode('; ', $error_details);
      }
    }

    return ['success' => false, 'error' => $error_message];
  }

  /* ─────────────────────────────────────────────────────────────────────
	 *  ── Request Queue ──
	 * ─────────────────────────────────────────────────────────────────── */

  /**
   * Push a request into the queue.
   *
   * @param string         $endpoint Endpoint.
   * @param string         $method   HTTP verb.
   * @param array|null     $body     Payload.
   * @param string|null    $op_token Override token.
   * @param callable|null  $callback Callback that receives the response.
   *
   * @return void
   */
  public static function queue_request(
    string $endpoint,
    string $method       = 'GET',
    $body                = null,
    ?string $op_token    = null,
    ?callable $callback  = null
  ): void {
    self::$request_queue[] = compact('endpoint', 'method', 'body', 'op_token', 'callback');
    self::process_queue();
  }

  /**
   * Drain the FIFO queue with 200 ms spacing.
   *
   * @return void
   */
  private static function process_queue(): void
  {
    if (self::$processing) {
      return;
    }
    self::$processing = true;

    while (! empty(self::$request_queue)) {
      $req           = array_shift(self::$request_queue);
      $square_helper = new self();

      $response = $square_helper->square_api_request(
        $req['endpoint'],
        $req['method'],
        $req['body'],
        $req['op_token']
      );

      if (is_callable($req['callback'])) {
        call_user_func($req['callback'], $response);
      }
      usleep(200_000); // 200 ms.
    }

    self::$processing = false;
  }

  /* ─────────────────────────────────────────────────────────────────────
	 *  ── Webhooks & Token Tests ──
	 * ─────────────────────────────────────────────────────────────────── */

  /**
   * Get all webhook subscriptions (enabled + disabled).
   *
   * @return array<string,mixed>
   * @throws \Exception On API failure.
   */
  public function get_webhook_subscriptions(): array
  {
    $token = $this->get_access_token();

    if (isset($token)) {
      $response = $this->square_api_request('/webhooks/subscriptions?include_disabled=true', 'GET', null, $token);

      if (isset($response['errors'])) {
        throw new \Exception('Failed to retrieve webhook subscriptions: ' . json_encode($response['errors']));
      }

      return $response['data']['subscriptions'] ?? [];
    }

    return [];
  }

  /**
   * Enable or disable a specific webhook subscription.
   *
   * @param string $subscription_id UUID.
   * @param bool   $enabled         Desired state.
   *
   * @return array<string,mixed>
   * @throws \Exception On API failure.
   */
  public function update_webhook_subscription_status(string $subscription_id, bool $enabled): array
  {

    $token = $this->get_access_token();

    if (isset($token)) {

      // Free version: webhooks are a Pro feature — this helper only ever
      // DISABLES leftover subscriptions (e.g. after a Pro downgrade).
      $enabled = false;

      $body     = ['subscription' => ['enabled' => $enabled]];
      $response = $this->square_api_request("/webhooks/subscriptions/{$subscription_id}", 'PUT', $body, $token);

      if (isset($response['errors'])) {
        throw new \Exception('Failed to update webhook subscription: ' . json_encode($response['errors']));
      }

      return $response;
    }

    return  [];
  }

  /**
   * Quick validation – can the token list locations?
   *
   * @param string|null $op_token Token to test instead of default.
   * @return bool True when request succeeds.
   */
  public function is_token_valid(?string $op_token = null): bool
  {
    $response = $this->square_api_request('/locations', 'GET', null, $op_token);
    return $response['success'] && ! empty($response['data']);
  }

  /**
   * Resolve *whichever* Square token exists (OAuth → legacy) and
   * make sure it actually works by pinging `/locations`.
   *
   * @return string|\WP_Error  The valid token string **or** a WP_Error.
   */
  public function get_token_and_validate()
  {
    // 2. Ask for the token it chose.
    $token  = $this->get_active_token();

    if (empty($token)) {
      return new \WP_Error(401, 'Square access token not set.');
    }

    // 3. Quick sanity-check (lists locations); pass the token explicitly
    //    so any future internal changes don’t affect this call.
    if (!$this->is_token_valid($token)) {
      return new \WP_Error(401, 'Invalid or expired Square access token.');
    }

    return $token;
  }


  /* ─────────────────────────────────────────────────────────────────────
	 *  ── Legacy AES-CBC Encryption (for backward compatibility) ──
	 * ─────────────────────────────────────────────────────────────────── */

  /**
   * Encrypt a token using AES-256-CBC (legacy path).
   *
   * @param string $token Plain text token.
   * @return string|false `hex(cipher)::hex(iv)` or false on failure.
   */
  public function encrypt_access_token(string $token)
  {
    $iv        = openssl_random_pseudo_bytes(openssl_cipher_iv_length('aes-256-cbc'));
    $encrypted = openssl_encrypt($token, 'aes-256-cbc', $this->encryption_key, 0, $iv);

    if (false === $encrypted) {
      error_log('[Square] Encryption failed.');
      return false;
    }
    return bin2hex($encrypted) . '::' . bin2hex($iv);
  }

  /**
   * Decrypt a legacy AES-CBC token.
   *
   * @param string $encrypted_token `hex(cipher)::hex(iv)`.
   * @return string|false Plain token or false on failure.
   */
  public function decrypt_access_token(string $encrypted_token)
  {
    [$hex_cipher, $hex_iv] = explode('::', $encrypted_token, 2);

    $cipher = hex2bin($hex_cipher);
    $iv     = hex2bin($hex_iv);

    if (false === $cipher || false === $iv) {
      error_log('[Square] Decryption setup failed.');
      return false;
    }

    $plain = openssl_decrypt($cipher, 'aes-256-cbc', $this->encryption_key, 0, $iv);
    if (false === $plain) {
      error_log('[Square] Decryption failed.');
    }
    return $plain;
  }

  /**
   * Retrieve the legacy token from plugin settings.
   * **Deprecated** – use {@see SquareTokenManager} for modern storage.
   *
   * @return string|null Plain token or null when absent.
   */
  public function get_access_token(): ?string
  {
    $settings = get_option('square-woo-sync_settings', []);
    $token    = $settings['access_token'] ?? null;
    return $token ? $this->decrypt_access_token($token) : null;
  }

  /* ─────────────────────────────────────────────────────────────────────
	 *  ── Product & Inventory Helpers ──
	 * ─────────────────────────────────────────────────────────────────── */

  /**
   * Fetch a single Square catalog object’s details.
   *
   * @param string $catalog_object_id Square catalog ID.
   * @return array{success:bool, data?:mixed, error?:string}
   */
  public function get_square_item_details(string $catalog_object_id): array
  {
    $response = $this->square_api_request("/catalog/object/{$catalog_object_id}");

    if ($response['success']) {
      return $response['data'];
    }

    error_log('[Square] Failed to fetch item: ' . $response['error']);
    return ['success' => false, 'error' => $response['error']];
  }

  /**
   * Update (or create) a product in Square based on Woo data.
   *
   * @param array $woo_data      Normalised WooCommerce product array.
   * @param array $square_data   Existing Square catalog object to update.
   * @param array $data_to_import Flags specifying which fields to sync.
   *
   * @return array{inventoryUpdateStatus?:mixed, productUpdateStatus:mixed}
   */
  public function update_square_product(
    array $woo_data,
    array $square_data,
    array $data_to_import
  ): array {

    $idempotency_key = uniqid('sq_', true);
    $wooExporter     = new WooImport();

    /* ---- text / description ---- */
    if (($data_to_import['title'] ?? false)) {
      if (($square_data['type'] ?? '') === 'ITEM') {
        $square_data['item_data']['name'] = $woo_data['name'];
      } else {
        $square_data['item_variation_data']['name'] = $woo_data['name'];
      }
    }
    if (($data_to_import['description'] ?? false)) {
      if (($square_data['type'] ?? '') === 'ITEM') {
        $square_data['item_data']['description'] = $woo_data['description'];
      } else {
        $square_data['item_variation_data']['description'] = $woo_data['description'];
      }
    }

    /* ---- stock ---- */
    $inventory_update_status = null;
    if ($data_to_import['stock'] ?? false) {
      $inventory  = $this->get_inventory($woo_data);
      $settings   = get_option('square-woo-sync_settings', []);
      $location   = $settings['location'];
      $inv_data   = [];

      if (! empty($inventory['data']['counts'])) {
        $inv_data = $this->updated_inventory_data($inventory['data']['counts'], $woo_data);
      } elseif (isset($woo_data['variations']) && is_array($woo_data['variations'])) {
        $synced_count = 0;
        $skipped_count = 0;

        foreach ($woo_data['variations'] as $variation) {
          $catalog_id = $variation['variation_id'] ?? $variation['square_id'] ?? null;
          $wc_id = $variation['id'] ?? null;
          $stock_qty = $variation['stock'] ?? null;

          // Debug: Log variation data structure
          error_log(sprintf(
            'DEBUG: Processing variation for inventory: WC ID=%d, variation_id=%s, square_id=%s, stock=%s',
            $wc_id ?? 0,
            $variation['variation_id'] ?? 'null',
            $variation['square_id'] ?? 'null',
            $stock_qty ?? 'null'
          ));

          if (! $catalog_id) {
            error_log(sprintf(
              'Skipping inventory sync for variation (WC ID: %d): No Square catalog ID found',
              $wc_id ?? 0
            ));
            $skipped_count++;
            continue;
          }

          if ($stock_qty === null || $stock_qty === '') {
            error_log(sprintf(
              'Skipping inventory sync for variation (WC ID: %d, Square ID: %s): Stock quantity is null/empty',
              $wc_id ?? 0,
              $catalog_id
            ));
            $skipped_count++;
            continue;
          }

          $inv_data[] = [
            'catalog_object_id' => $catalog_id,
            'location_id'       => $location,
            'quantity'          => $stock_qty,
            'state'             => 'IN_STOCK',
          ];

          error_log(sprintf(
            'Queuing inventory update for variation (WC ID: %d, Square ID: %s): Qty=%s',
            $wc_id ?? 0,
            $catalog_id,
            $stock_qty
          ));

          $synced_count++;
        }

        if ($synced_count > 0 || $skipped_count > 0) {
          error_log(sprintf(
            'Inventory update summary: %d variation(s) queued, %d skipped',
            $synced_count,
            $skipped_count
          ));
        }
      }

      if ($inv_data) {
        error_log(sprintf(
          'Sending %d inventory update(s) to Square for location %s',
          count($inv_data),
          $location ?? 'unknown'
        ));
        $inventory_update_status = $this->update_inventory($inv_data);

        if (isset($inventory_update_status['success']) && $inventory_update_status['success']) {
          error_log('Inventory update to Square completed successfully');
        } else {
          error_log(sprintf(
            'Inventory update to Square failed: %s',
            $inventory_update_status['error'] ?? 'Unknown error'
          ));
        }
      } else {
        error_log('No inventory data to sync to Square (inv_data is empty)');
      }
    }

    /* ---- images ---- */
    $wc_product = wc_get_product($woo_data['id'] ?? 0);
    if ($wc_product && ($data_to_import['images'] ?? false) && ($square_data['type'] ?? '') === 'ITEM') {
      // Use pre-uploaded parent image IDs if available (avoids duplicate uploads)
      if (isset($woo_data['_parent_image_ids'])) {
        $image_ids = $woo_data['_parent_image_ids'];
      } else {
        $image_ids = $wooExporter->upload_product_images_to_square($wc_product, $this);
      }
      // Always set image_ids when images sync is enabled (even if empty)
      $square_data['item_data']['image_ids'] = $image_ids ?: [];
    }

    /* ---- custom attributes ---- */
    // Custom attributes should only be at the ITEM level per Square's API
    // Only build custom attributes if they weren't already set (e.g., from SyncProduct)
    if ($wc_product && ($square_data['type'] ?? '') === 'ITEM' && !isset($square_data['custom_attribute_values'])) {
      $custom_attr_values = $wooExporter->build_square_custom_attribute_values($wc_product, $this);
      if (!empty($custom_attr_values)) {
        // Convert array format to object/map format for Square API
        $custom_attrs_obj = [];
        foreach ($custom_attr_values as $attr) {
          $value_obj = [];

          // Add the appropriate value type
          if (isset($attr['string_value'])) {
            $value_obj['string_value'] = $attr['string_value'];
          } elseif (isset($attr['boolean_value'])) {
            $value_obj['boolean_value'] = $attr['boolean_value'];
          } elseif (isset($attr['number_value'])) {
            $value_obj['number_value'] = $attr['number_value'];
          } elseif (isset($attr['selection_uid_values'])) {
            $value_obj['selection_uid_values'] = $attr['selection_uid_values'];
          }

          if (!empty($value_obj)) {
            $custom_attrs_obj[$attr['custom_attribute_definition_id']] = $value_obj;
          }
        }

        if (!empty($custom_attrs_obj)) {
          $square_data['custom_attribute_values'] = $custom_attrs_obj;
        }
      }
    }

    /* ---- categories ---- */
    if ($wc_product && ($data_to_import['categories'] ?? false)) {
      $terms = get_the_terms($wc_product->get_id(), 'product_cat');
      if ($terms && ! is_wp_error($terms)) {
        $cats = [];
        $seen_cat_ids = [];
        foreach ($terms as $t) {
          $cat_id = $wooExporter->get_or_create_square_category($t, $this);
          if ($cat_id && !isset($seen_cat_ids[$cat_id])) {
            $cats[] = ['id' => $cat_id];
            $seen_cat_ids[$cat_id] = true;
          }
        }
        if ($cats) {
          $square_data['item_data']['categories'] = $cats;
          // Set reporting category to the deepest WooCommerce category (or only)
          $primary_term = $terms[0];
          if (count($terms) > 1) {
            $max_depth = 0;
            foreach ($terms as $term) {
              $depth = 0;
              $parent = $term->parent;
              while ($parent) {
                $parent_term = get_term($parent, 'product_cat');
                if (is_wp_error($parent_term) || !$parent_term) break;
                $depth++;
                $parent = $parent_term->parent;
              }
              if ($depth > $max_depth) {
                $max_depth = $depth;
                $primary_term = $term;
              }
            }
          }
          // Always attempt to set reporting category, even if only one category
          $primary_square_cat_id = $wooExporter->find_square_category_by_term($primary_term);
          if (empty($primary_square_cat_id)) {
            $primary_square_cat_id = $wooExporter->get_or_create_square_category($primary_term, $this);
          }
          // Set reporting category if we have a term and a Square category ID
          if (!empty($primary_term) && !empty($primary_square_cat_id)) {
            $square_data['item_data']['reporting_category']['id'] = $primary_square_cat_id;
          }
        }
      }
    }

    /* ---- variations + inventory ---- */
    $this->update_variations($square_data, $woo_data, $data_to_import);

    // Remove any variations missing item_variation_data — Square rejects them
    if (($square_data['type'] ?? '') === 'ITEM' && !empty($square_data['item_data']['variations'])) {
      $square_data['item_data']['variations'] = array_values(array_filter(
        $square_data['item_data']['variations'],
        fn($v) => !empty($v['item_variation_data'])
      ));
    }

    /* ---- final upsert ---- */
    $body = [
      'idempotency_key' => $idempotency_key,
      'object'          => $square_data,
    ];

    $product_update_status = $this->square_api_request('/catalog/object', 'POST', $body);

    return [
      'inventoryUpdateStatus' => $inventory_update_status,
      'productUpdateStatus'   => $product_update_status,
    ];
  }

  /**
   * Update variations within a variable product object.
   *
   * @param array &$square_data Square catalog object (modified in-place).
   * @param array $woo_data     WooCommerce product normalised array.
   * @param array $data_to_import Flags specifying which fields to sync.
   *
   * @return void
   */
  private function update_variations(
    array &$square_data,
    array  $woo_data,
    array  $data_to_import
  ): void {
    if (($square_data['type'] ?? '') === 'ITEM') {
      // ── grab the inner array *by reference* ──
      $variations = &$square_data['item_data']['variations'];
      $this->update_variable_product_variations(
        $variations,
        $woo_data,
        $data_to_import
      );
    } else {
      // single-variation catalog object
      $this->update_variable_product_variations(
        $square_data,
        $woo_data,
        $data_to_import
      );
    }
  }

  /**
   * Update each Square variation against the matching Woo variation.
   *
   * @param array &$square_variations Array of Square variation objects.
   * @param array $woo_data           WooCommerce product array.
   * @param array $data_to_import     Field flags.
   *
   * @return void
   */
  private function update_variable_product_variations(array &$square_variations, array $woo_data, array $data_to_import): void
  {

    $woo_variations = $woo_data['variations'] ?? [];
    if (! $woo_variations) {
      return;
    }

    // Guarantee we always iterate over an array of variations.
    if (! isset($square_variations[0]) || ! is_array($square_variations[0])) {
      $square_variations = [$square_variations];
    }

    foreach ($square_variations as &$variation) {
      // Skip non-ITEM_VARIATION objects (e.g. IMAGE) that Square may include in the array
      if (($variation['type'] ?? '') !== 'ITEM_VARIATION') {
        continue;
      }

      if (isset($woo_data['variation_id']) && $variation['id'] === $woo_data['variation_id']) {
        $this->update_simple_product_variation($variation, $this->getVariationById($woo_data, $woo_data['variation_id']), $data_to_import);
        continue;
      }

      $matched_woo_var = $this->getVariationByParentId($woo_data, $variation['id']);
      if ($matched_woo_var) {
        $this->update_simple_product_variation($variation, $matched_woo_var, $data_to_import);
      }
    }
  }

  /**
   * Helper – find Woo variation by its Woo variation ID.
   *
   * @param array  $product      Woo product array.
   * @param string $variation_id Woo variation ID.
   * @return array|null Matched variation or null.
   */
  public function getVariationById(array $product, string $variation_id): ?array
  {
    foreach ($product['variations'] as $variation) {
      if ($variation['square_id'] === $variation_id) {
        return $variation;
      }
    }
    return null;
  }

  /**
   * Helper – find Woo variation by its parent Square ID.
   *
   * @param array  $product   Woo product array.
   * @param string $parent_id Square parent ID.
   * @return array|null Matched variation or null.
   */
  public function getVariationByParentId(array $product, string $parent_id): ?array
  {
    foreach ($product['variations'] as $variation) {
      if ($variation['square_id'] === $parent_id) {
        return $variation;
      }
    }
    return null;
  }

  private function square_amount_from_price(float $price): int {
    $factor = pow(10, wc_get_price_decimals());
    return (int) round($price * $factor);
  }

  /**
   * Apply an outbound price to the correct place in a Square variation.
   *
   * If the configured location already has a price override in Square,
   * update that override. Otherwise write to the base price_money.
   */
  public static function apply_outbound_price(
      array   $item_variation_data,
      int     $amount_minor_units,
      string  $currency,
      ?string $location_id = null
  ): array {
      $price_money = [
          'amount'   => $amount_minor_units,
          'currency' => $currency,
      ];

      if ($location_id) {
          $overrides = $item_variation_data['location_overrides'] ?? [];
          if (is_array($overrides)) {
              foreach ($overrides as $i => $override) {
                  if (!is_array($override)) continue;
                  if (($override['location_id'] ?? null) === $location_id
                      && isset($override['price_money'])) {
                      $item_variation_data['location_overrides'][$i]['price_money'] = $price_money;
                      $item_variation_data['location_overrides'][$i]['pricing_type'] = 'FIXED_PRICING';
                      return $item_variation_data;
                  }
              }
          }
      }

      $item_variation_data['price_money'] = $price_money;
      return $item_variation_data;
  }

  /**
   * Merge fields into a location override entry without destroying existing data.
   */
  public static function merge_location_override(
      array  $existing_overrides,
      string $location_id,
      array  $fields_to_merge
  ): array {
      if (!is_array($existing_overrides)) {
          $existing_overrides = [];
      }
      foreach ($existing_overrides as $i => $override) {
          if (!is_array($override)) continue;
          if (($override['location_id'] ?? null) === $location_id) {
              $existing_overrides[$i] = array_merge($override, $fields_to_merge);
              return $existing_overrides;
          }
      }
      $existing_overrides[] = array_merge(['location_id' => $location_id], $fields_to_merge);
      return $existing_overrides;
  }

  /**
   * Update simple-product variation fields before sending to Square.
   *
   * @param array &$square_variation Square variation object (passed by reference).
   * @param array $woo_variation     WooCommerce variation data.
   * @param array $data_to_import    Which fields are being synced (price, sku, images…).
   */
  private function update_simple_product_variation(
      array &$square_variation,
      array $woo_variation,
      array $data_to_import
  ): void {
    if (!isset($square_variation['item_variation_data'])) {
      return;
    }

    $wooExporter = new WooImport();

    /* ---------- price ---------- */
    if (!empty($data_to_import['price'])) {
        // Convert Woo price (major units) → smallest currency unit expected by Square.
        $decimals  = wc_get_price_decimals();          // 0 for JPY, 2 for AUD, 3 for KWD …
        $factor    = (int) pow(10, $decimals);         // 1, 100, 1000 …
        $amountInt = (int) round((float) $woo_variation['price'] * $factor);
        $currency  = get_woocommerce_currency();
        $settings    = get_option('square-woo-sync_settings', []);
        $location_id = $settings['location'] ?? null;

        $square_variation['item_variation_data'] = self::apply_outbound_price(
            $square_variation['item_variation_data'],
            $amountInt,
            $currency,
            $location_id
        );
    }

    /* ---------- SKU ---------- */
    if (!empty($data_to_import['sku'])) {
        $square_variation['item_variation_data']['sku'] = $woo_variation['sku'];

        // Also sync UPC when SKU sync is enabled
        if (!empty($woo_variation['upc'])) {
            $square_variation['item_variation_data']['upc'] = $woo_variation['upc'];
        }
    }

    /* ---------- Images ---------- */
    $variation_obj = !empty($woo_variation['id']) ? wc_get_product($woo_variation['id']) : null;
    $skip_images = !empty($woo_variation['skip_images']);

    // Use pre-uploaded image IDs if available (avoids duplicate uploads)
    if (!empty($woo_variation['_square_image_ids']) && !empty($data_to_import['images']) && !$skip_images) {
        $square_variation['item_variation_data']['image_ids'] = $woo_variation['_square_image_ids'];
    } elseif (!empty($data_to_import['images']) && !$skip_images) {
        if ($variation_obj) {
            $img_id = $variation_obj->get_image_id();
            if ($img_id) {
                $sq_img_id = $wooExporter->upload_image_to_square($img_id, $this, false);
                if ($sq_img_id) {
                    $square_variation['item_variation_data']['image_ids'] = [$sq_img_id];
                }
            }
        }
    } elseif ($skip_images && !empty($woo_variation['image_validation_reasons'])) {
        // Log that images are being skipped for this variation
        $var_name = $variation_obj ? $variation_obj->get_name() : 'Unknown';
        Logger::log('warning', sprintf(
            "Skipping image upload for variation '%s' (ID: %d): %s",
            $var_name,
            $woo_variation['id'] ?? 0,
            implode('; ', $woo_variation['image_validation_reasons'])
        ));
    }

    /* ---------- Stock Management ---------- */
    if (!empty($data_to_import['stock'])) {
        // Get the variation product object if not already loaded
        if (!$variation_obj && !empty($woo_variation['id'])) {
            $variation_obj = wc_get_product($woo_variation['id']);
        }

        if ($variation_obj) {
            // Cast to a real boolean: managing_stock() returns the string
            // 'parent' when a variation inherits stock management from its
            // parent, and Square rejects a non-boolean track_inventory with
            // EXPECTED_BOOLEAN. (bool) maps 'parent'/true → true, false → false.
            $manages_stock = (bool) $variation_obj->managing_stock();

            // Set track_inventory based on WooCommerce stock management setting
            $square_variation['item_variation_data']['track_inventory'] = $manages_stock;
            $square_variation['item_variation_data']['sellable'] = true;
            $square_variation['item_variation_data']['stockable'] = true;

            // CRITICAL: Set location-level tracking to prevent "sold out" when tracking is enabled
            // Square requires track_inventory at BOTH catalog level AND location level
            $settings = get_option('square-woo-sync_settings', []);
            $location_id = $settings['location'] ?? null;

            if ($location_id && $manages_stock) {
                $existing_overrides = $square_variation['item_variation_data']['location_overrides'] ?? [];
                $square_variation['item_variation_data']['location_overrides'] = self::merge_location_override(
                    $existing_overrides,
                    $location_id,
                    ['track_inventory' => true, 'sold_out' => false]
                );
            }
        }
    }

    /* ---------- Custom attributes ---------- */
    // Note: Custom attributes should only be at the ITEM level, not ITEM_VARIATION level
    // per Square's API requirements. Removing this to prevent duplicate attribute errors.
  }

  /* ─────────────────────────────────────────────────────────────────────
	 *  ── Inventory Calls ──
	 * ─────────────────────────────────────────────────────────────────── */

  /**
   * Batch-create physical-count changes, chunking to Square’s 100-item limit.
   *
   * @param array<int,array<string,mixed>> $inventory List of inventory rows.
   * @return array{success:bool,data?:array,error?:string}
   */
  public function update_inventory(array $inventory): array
  {
    // Keep only IN_STOCK rows.
    $filtered = array_values(
      array_filter(
        $inventory,
        static fn($inv) => $inv['state'] === 'IN_STOCK'
      )
    );

    if (!$filtered) {
      return ['success' => true, 'data' => []]; // Nothing to do.
    }

    // When "Available" mode is on, the incoming `quantity` is in Available units
    // (i.e. Woo's stock_quantity reflects IN_STOCK − RESERVED_FOR_SALE). To preserve
    // the buffer of items reserved by Square POS / open Square orders, we add the
    // current RESERVED_FOR_SALE back in before pushing as the new IN_STOCK.
    if (Helpers::is_available_stock_enabled()) {
      $catalog_ids = array_values(array_unique(array_map(
        static fn($inv) => $inv['catalog_object_id'],
        $filtered
      )));
      $location_ids = array_values(array_unique(array_map(
        static fn($inv) => $inv['location_id'],
        $filtered
      )));
      $reserved_map = Helpers::fetch_reserved_for_sale_map($this, $catalog_ids, $location_ids);

      foreach ($filtered as &$row) {
        $cid = $row['catalog_object_id'];
        $lid = $row['location_id'];
        $reserved = $reserved_map[$cid][$lid] ?? 0;
        if ($reserved > 0) {
          $row['quantity'] = (string) ((float) $row['quantity'] + $reserved);
        }
      }
      unset($row);
    }

    $occurred_at = date('Y-m-d\TH:i:s.')
      . sprintf('%03d', (microtime(true) - floor(microtime(true))) * 1000)
      . 'Z';

    $all_counts = [];

    foreach (array_chunk($filtered, 100) as $idx => $chunk) {
      $changes = array_map(
        static function ($inv) use ($occurred_at) {
          return [
            'type'           => 'PHYSICAL_COUNT',
            'physical_count' => [
              'catalog_object_id' => $inv['catalog_object_id'],
              'location_id'       => $inv['location_id'],
              'occurred_at'       => $occurred_at,
              'state'             => 'IN_STOCK',
              'quantity'          => (string) $inv['quantity'],
            ],
          ];
        },
        $chunk
      );

      // Mark these items as originating from WooCommerce so the returning
      // Square webhook is skipped (prevents redundant round-trips).
      foreach ($chunk as $inv) {
        set_transient('_from_woo_' . $inv['catalog_object_id'], true, 120);
      }

      $response = $this->square_api_request(
        '/inventory/changes/batch-create',
        'POST',
        [
          'idempotency_key' => uniqid('sq_' . $idx . '_', true),
          'changes'         => $changes,
        ]
      );

      // Short-circuit on error but return the ones that succeeded.
      if (!$response['success']) {
        return [
          'success' => false,
          'error'   => $response['error'] ?? 'Unknown error',
          'data'    => $all_counts,
        ];
      }

      $returned_counts = $response['data']['counts'] ?? [];
      $all_counts = array_merge($all_counts, $returned_counts);
    }

    return ['success' => true, 'data' => $all_counts];
  }

  /**
   * Fetch inventory counts for each Woo variation or product.
   *
   * @param array $woo_data Woo product array.
   * @return array{success:bool,data?:mixed,error?:string}
   */
  public function get_inventory(array $woo_data): array
  {
    $settings    = get_option('square-woo-sync_settings', []);
    $location_id = $settings['location'];

    $body = [
      'catalog_object_ids' => [],
      'location_ids'       => [$location_id],
    ];

    if (isset($woo_data['variations']) && is_array($woo_data['variations'])) {
      foreach ($woo_data['variations'] as $variation) {
        $body['catalog_object_ids'][] =
          $variation['variation_id'] ?? $variation['square_id'] ?? null;
      }
    } elseif (isset($woo_data['square_id'])) {
      $body['catalog_object_ids'][] = $woo_data['square_id'];
    }

    $body['catalog_object_ids'] = array_filter($body['catalog_object_ids']);

    return $this->square_api_request('/inventory/counts/batch-retrieve', 'POST', $body);
  }

  /**
   * Map Woo quantities onto an existing Square inventory array.
   *
   * @param array $inventory Existing `counts` array from Square.
   * @param array $woo_data  Woo product array with variations.
   *
   * @return array Updated counts array.
   */
  public function updated_inventory_data(array $inventory, array $woo_data): array
  {

    if (empty($woo_data['variations'])) {
      return $inventory;
    }

    $settings    = get_option('square-woo-sync_settings', []);
    $location_id = $settings['location'];

    // Track which variation IDs we've matched
    $matched_variation_ids = [];

    // Update existing inventory records
    foreach ($inventory as &$inv) {
      if ($inv['location_id'] !== $location_id) {
        continue;
      }

      $matched = false;
      foreach ($woo_data['variations'] as $variation) {
        $match_id = $variation['variation_id'] ?? $variation['square_id'] ?? '';
        if ($match_id === $inv['catalog_object_id']) {
          $inv['quantity'] = $variation['stock'];
          $matched = true;
          $matched_variation_ids[] = $match_id;
          break;
        }
      }
    }
    unset($inv);

    // Add inventory records for variations that don't have inventory in Square yet
    foreach ($woo_data['variations'] as $variation) {
      $catalog_id = $variation['variation_id'] ?? $variation['square_id'] ?? null;
      $stock_qty = $variation['stock'] ?? null;

      if (!$catalog_id || in_array($catalog_id, $matched_variation_ids, true)) {
        continue;
      }

      if ($stock_qty === null || $stock_qty === '') {
        continue;
      }

      $inventory[] = [
        'catalog_object_id' => $catalog_id,
        'location_id' => $location_id,
        'quantity' => $stock_qty,
        'state' => 'IN_STOCK',
      ];
    }

    return $inventory;
  }

  /**
   * Return the access-token that was resolved in the constructor
   * (OAuth first, legacy CBC token as fallback).
   *
   * @phpstan-return non-empty-string|null
   */
  public function get_active_token(): ?string
  {
    return $this->access_token;
  }


  /**
   * Pull every CUSTOM_ATTRIBUTE_DEFINITION from Square, follow
   * the cursor, cache for 10 min, and seed default mappings.
   *
   * @param bool $force Bypass transient cache.
   * @return array|WP_Error
   */

  public function get_all_custom_attributes(bool $force = false)
  {

    $cache_key = 'sws_square_custom_attrs';

    /* ── serve from transient unless force ───────────── */
    if (! $force && ($cached = get_transient($cache_key)) !== false) {
      // still seed mappings even when cached
      $this->maybe_seed_default_meta_mappings($cached['data']['objects'] ?? []);

      return [
        'success' => true,
        'data'    => $cached,
        'cached'  => true,
      ];
    }

    $cursor      = null;
    $responseAcc = null;

    do {
      $endpoint = '/catalog/list?types=CUSTOM_ATTRIBUTE_DEFINITION';
      if ($cursor) {
        $endpoint .= '&cursor=' . rawurlencode($cursor);
      }

      $page = $this->square_api_request($endpoint);

      if (is_wp_error($page) || empty($page['success'])) {
        return $page; // bubble up error; nothing cached
      }

      if (null === $responseAcc) {
        $responseAcc = $page;
      } else {
        $responseAcc['data']['objects'] = array_merge(
          $responseAcc['data']['objects'] ?? [],
          $page['data']['objects']        ?? []
        );
      }

      $cursor = $page['data']['cursor'] ?? null;
    } while ($cursor);

    unset($responseAcc['data']['cursor']);
    set_transient($cache_key, $responseAcc, 600);

    /* ➜ seed mapping table with sensible defaults */
    $this->maybe_seed_default_meta_mappings($responseAcc['data']['objects'] ?? []);

    return [
      'success' => true,
      'data'    => $responseAcc,
      'cached'  => false,
    ];
  }

  /* ──────────────────────────────────────────────────────────
	 *  NEW: helper to create default mapping rows
	 * ──────────────────────────────────────────────────────── */

  /**
   * Add mapping rows for any Square attribute definitions
   * that don’t yet exist in option `square-woo-sync_settings`.
   *
   * @param array $objects Raw CUSTOM_ATTRIBUTE_DEFINITION objects.
   */
  private function maybe_seed_default_meta_mappings(array $objects)
  {

    if (empty($objects)) {
      return;
    }

    $settings = get_option('square-woo-sync_settings', []);
    $mappings = isset($settings['metafieldMappings']) && is_array($settings['metafieldMappings'])
      ? $settings['metafieldMappings']
      : [];

    // quick lookup of existing definition-IDs
    $seen = [];
    foreach ($mappings as $row) {
      if (! empty($row['attrId'])) {
        $seen[$row['attrId']] = true;
      }
    }

    $added = false;

    foreach ($objects as $obj) {
      $d   = $obj['custom_attribute_definition_data'] ?? [];
      $id  = $obj['id'] ?? '';
      if (! $id || isset($seen[$id])) {
        continue; // already mapped or malformed
      }

      $name = $d['name'] ?? $d['key'] ?? $id;

      $mappings[] = [
        'attrId'    => $id,
        'attrName'  => $name,
        'wpMetaKey' => $this->make_wp_meta_key($name),
      ];
      $added = true;
    }

    if ($added) {
      $settings['metafieldMappings'] = $mappings;
      update_option('square-woo-sync_settings', $settings);
    }
  }

  /**
   * Convert a display name into a WP-safe meta key
   *     “Bottle Size (ml)”  →  "bottle_size_ml"
   * (no leading underscore – unprotected meta.)
   */
  private function make_wp_meta_key(string $name): string
  {
    $key = strtolower($name);
    $key = preg_replace('/\s+/', '_', $key);     // spaces → _
    $key = preg_replace('/[^a-z0-9_]/', '', $key); // strip non-alphanumerics
    return ltrim($key, '_');                     // ensure no leading "_"
  }
}
