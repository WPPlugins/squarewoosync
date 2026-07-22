<?php

namespace Pixeldev\SquareWooSync\Common;

if (!defined('ABSPATH')) {
  exit; // Exit if accessed directly
}

/**
 * Helper functions for SquareSync for Woo.
 */
class Helpers
{
  /**
   * Convert quantity value based on decimal stock setting.
   *
   * @param mixed $quantity The quantity value (string or number)
   * @return float|int Returns float if decimal enabled, int otherwise
   */
  public static function convert_quantity($quantity)
  {
    $settings = get_option('square-woo-sync_settings', []);
    $enable_decimal = $settings['inventory']['enableDecimalStock'] ?? false;

    if ($enable_decimal) {
      return floatval($quantity);
    }
    return intval($quantity);
  }

  /**
   * Check if decimal stock is enabled.
   *
   * @return bool True if decimal stock is enabled, false otherwise
   */
  public static function is_decimal_stock_enabled()
  {
    $settings = get_option('square-woo-sync_settings', []);
    return $settings['inventory']['enableDecimalStock'] ?? false;
  }

  /**
   * Expand a configured list of pickup shipping-method IDs to also include the
   * sibling alias used by the alternate WooCommerce checkout. WC 8.x+ Blocks
   * "Local pickup" uses method_id `pickup_location`, while the legacy zone
   * method is `local_pickup`. Stores typically only configure one in our
   * settings UI but the actual selected rate at checkout can be the other,
   * silently breaking pickup detection.
   *
   * @param array<int,string> $pickup_methods
   * @return array<int,string>
   */
  public static function expand_pickup_method_aliases(array $pickup_methods): array
  {
    $aliases = ['local_pickup', 'pickup_location'];
    $has_alias = false;
    foreach ($pickup_methods as $pm) {
      if (in_array($pm, $aliases, true)) {
        $has_alias = true;
        break;
      }
    }
    if (!$has_alias) {
      return $pickup_methods;
    }
    foreach ($aliases as $alias) {
      if (!in_array($alias, $pickup_methods, true)) {
        $pickup_methods[] = $alias;
      }
    }
    return $pickup_methods;
  }

  /**
   * Detect whether the current frontend request is rendering a WooCommerce
   * checkout/cart in any form — the standard WC pages, a Gutenberg/FSE page
   * containing the woocommerce/checkout or woocommerce/cart block, or an
   * Elementor-built page whose widget data references a checkout/cart widget.
   *
   * `is_checkout()` alone is too narrow because it requires the page ID to
   * match `woocommerce_checkout_page_id` — Elementor users routinely build a
   * checkout on a custom page and never set it as the WC checkout page, which
   * silently breaks any block extension gated on `is_checkout()`.
   *
   * @return bool
   */
  public static function is_checkout_or_cart_request(): bool
  {
    if (function_exists('is_checkout') && is_checkout()) {
      return true;
    }
    if (function_exists('is_cart') && is_cart()) {
      return true;
    }

    if (function_exists('has_block') && (
      has_block('woocommerce/checkout') || has_block('woocommerce/cart')
    )) {
      return true;
    }

    if (function_exists('is_singular') && is_singular()) {
      $post_id = get_queried_object_id();
      if ($post_id && get_post_meta($post_id, '_elementor_edit_mode', true) === 'builder') {
        $data = (string) get_post_meta($post_id, '_elementor_data', true);
        if ('' !== $data) {
          $widget_types = [
            'woocommerce-checkout-page',
            'wc-checkout-page',
            'wc-checkout',
            'woocommerce-cart',
            'wc-cart-page',
            'wc-cart',
          ];
          foreach ($widget_types as $needle) {
            if (false !== strpos($data, '"widgetType":"' . $needle . '"')) {
              return true;
            }
          }
        }
      }
    }

    return false;
  }

  /**
   * Check if "Available" stock mode is enabled.
   *
   * When enabled, syncing treats Square's Available quantity
   * (IN_STOCK − RESERVED_FOR_SALE) as the canonical stock value
   * instead of IN_STOCK alone. Off by default for backward compatibility.
   *
   * @return bool
   */
  public static function is_available_stock_enabled(): bool
  {
    $settings = get_option('square-woo-sync_settings', []);
    return ! empty($settings['inventory']['useAvailableStock']);
  }

  /**
   * Square inventory states that count toward "Available" when enabled.
   * RESERVED_FOR_SALE is treated as a negative offset against IN_STOCK.
   *
   * @return array{positive:array<string>, negative:array<string>}
   */
  public static function available_stock_states(): array
  {
    return [
      'positive' => ['IN_STOCK'],
      'negative' => ['RESERVED_FOR_SALE'],
    ];
  }

  /**
   * Build the `states` request param for /inventory/counts/batch-retrieve.
   *
   * @return array
   */
  public static function inventory_request_states(): array
  {
    if (self::is_available_stock_enabled()) {
      $map = self::available_stock_states();
      return array_values(array_merge($map['positive'], $map['negative']));
    }
    return ['IN_STOCK'];
  }

  /**
   * Reduce a list of count rows for a single (catalog_object_id, location_id)
   * into a single quantity, respecting the Available toggle.
   *
   * Each row is expected to have at minimum `state` and `quantity`. Quantities
   * are summed within each state group, then negative-states are subtracted
   * from positive-states. Result is clamped at 0.
   *
   * @param array<int,array<string,mixed>> $rows
   * @return float|int
   */
  public static function compute_stock_from_counts(array $rows)
  {
    if (empty($rows)) {
      return self::is_decimal_stock_enabled() ? 0.0 : 0;
    }

    if (! self::is_available_stock_enabled()) {
      // Legacy behaviour: sum only IN_STOCK rows.
      $sum = 0.0;
      foreach ($rows as $row) {
        if (($row['state'] ?? '') === 'IN_STOCK') {
          $sum += (float) ($row['quantity'] ?? 0);
        }
      }
      return self::is_decimal_stock_enabled() ? $sum : (int) $sum;
    }

    $map = self::available_stock_states();
    $positive = 0.0;
    $negative = 0.0;
    foreach ($rows as $row) {
      $state = $row['state'] ?? '';
      $qty   = (float) ($row['quantity'] ?? 0);
      if (in_array($state, $map['positive'], true)) {
        $positive += $qty;
      } elseif (in_array($state, $map['negative'], true)) {
        $negative += $qty;
      }
    }
    $available = max(0.0, $positive - $negative);
    return self::is_decimal_stock_enabled() ? $available : (int) $available;
  }

  /**
   * Fetch RESERVED_FOR_SALE quantities for a set of catalog object IDs.
   *
   * Used by write-back paths: when Available mode is on, a Woo `stock_quantity`
   * is in Available units, so to write IN_STOCK back we must add the current
   * reserved buffer back in (else we'd silently drop it).
   *
   * @param \Pixeldev\SquareWooSync\Square\SquareHelper $square
   * @param array<int,string> $catalog_object_ids
   * @param array<int,string>|null $location_ids
   * @return array<string,array<string,float>> Map [catalog_id][location_id] => reserved qty
   */
  public static function fetch_reserved_for_sale_map($square, array $catalog_object_ids, ?array $location_ids = null): array
  {
    $map = [];
    $catalog_object_ids = array_values(array_unique(array_filter($catalog_object_ids)));
    if (empty($catalog_object_ids)) {
      return $map;
    }

    foreach (array_chunk($catalog_object_ids, 100) as $chunk) {
      $body = [
        'catalog_object_ids' => $chunk,
        'states'             => ['RESERVED_FOR_SALE'],
      ];
      if (!empty($location_ids)) {
        $body['location_ids'] = array_values(array_unique($location_ids));
      }

      $response = $square->square_api_request('/inventory/counts/batch-retrieve', 'POST', $body);
      if (empty($response['success']) || empty($response['data']['counts'])) {
        continue;
      }

      foreach ($response['data']['counts'] as $count) {
        if (($count['state'] ?? '') !== 'RESERVED_FOR_SALE') {
          continue;
        }
        $cid = $count['catalog_object_id'] ?? '';
        $lid = $count['location_id'] ?? '';
        if (!$cid || !$lid) {
          continue;
        }
        if (!isset($map[$cid])) {
          $map[$cid] = [];
        }
        $map[$cid][$lid] = (float) ($count['quantity'] ?? 0);
      }
    }

    return $map;
  }

  /**
   * Get descriptive information about an image attachment for user-friendly messages.
   *
   * @param int              $image_id   The WordPress attachment ID.
   * @param \WC_Product|null $product    Optional product for additional context.
   * @return string Descriptive string like "image.jpg (ID: 123) for product 'Product Name' (ID: 456)"
   */
  public static function get_image_description(int $image_id, $product = null): string
  {
    $parts = [];

    // Get the filename
    $file = get_attached_file($image_id);
    if ($file) {
      $parts[] = basename($file);
    }

    // Always include the ID
    $parts[] = "(ID: {$image_id})";

    // Add product context if available
    if ($product && is_a($product, 'WC_Product')) {
      $product_name = $product->get_name();
      $product_id = $product->get_id();
      $parts[] = "for product '{$product_name}' (ID: {$product_id})";
    }

    return implode(' ', $parts);
  }
}
