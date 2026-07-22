<?php

namespace Pixeldev\SquareWooSync\Woo;

use Error;
use PO;
use Pixeldev\SquareWooSync\Logger\DebugLogger;

if (!defined('ABSPATH')) {
  exit;  // Exit if accessed directly.
}

/**
 * Class to handle WooCommerce product creation.
 */
class CreateProduct
{
  /**
   * Static flag indicating the plugin is currently importing/creating a product.
   * Checked by SyncProduct to prevent Woo→Square sync during plugin-initiated saves.
   */
  public static bool $is_importing = false;

  /**
   * Entry point for creating or updating a WooCommerce product.
   *
   * @param array $wc_product_data Data for the WooCommerce product.
   * @param array $data_to_import Data indicating what should be imported.
   * @param bool $update_only Flag indicating whether to only update existing products.
   * @return int|false Product ID on success, or false on failure.
   */
  public function create_or_update_product($wc_product_data, $data_to_import, $update_only, $matching_product = null)
  {
    self::$is_importing = true;
    try {
      $is_new_product = false;  // Initialize the flag

      $can_process = $this->validate_product_data($wc_product_data);

      if ($can_process['status'] === 'failed') {
        return $can_process;
      }

      if ('variable' === ($wc_product_data['type'] ?? '')) {
        $existing_simple = null;

        if ($matching_product instanceof \WC_Product && $matching_product->is_type('simple')) {
          $existing_simple = $matching_product;
        } else {
          $existing_products = $this->get_product_by_square_id($wc_product_data['square_product_id']);
          if (is_array($existing_products)) {
            foreach ($existing_products as $existing_product) {
              if ($existing_product instanceof \WC_Product && $existing_product->is_type('simple')) {
                $existing_simple = $existing_product;
                break;
              }
            }
          }
        }

        if (!$existing_simple) {
          return ['status' => 'skipped', 'product_id' => null, 'square_id' => $wc_product_data['square_product_id'], 'message' => 'Variable products require SquareSync Pro'];
        }

        $wc_product_data['type'] = 'simple';
        $matching_product = $existing_simple;
      }

      if (!$matching_product) {
        $product = $this->get_or_create_product_by_square_id($wc_product_data, $update_only, $is_new_product);
      } else {
        $product = $matching_product;
        $is_new_product = false;  // If a matching product is passed, it's not new
      }

      if ($update_only && !$product) {
        return false;
      }

      $settings = get_option('square-woo-sync_settings', []);
      $attributesDisabled = $settings['squareAuto']['attributesDisabled'] ?? false;

      $data_to_import['attributesDisabled'] = $attributesDisabled;

      $this->update_common_product_properties($product, $wc_product_data, $data_to_import);

      // Ensure an SEO-friendly slug is set only when creating a brand-new product
      if ($is_new_product && $product instanceof \WC_Product) {
        $name_for_slug = (string) $product->get_name();
        if ($name_for_slug !== '') {
          $product->set_slug(sanitize_title($name_for_slug));
        }
      }

      // Set transient BEFORE any product/variation saves to prevent
      // Woo→Square reverse sync during the entire import operation.
      if ($product->get_id()) {
        set_transient('_from_square_' . $product->get_id(), true, 60);
      }

      $this->handle_simple_product($product, $wc_product_data, $data_to_import);

      // Only update status if status flag is enabled
      if (isset($data_to_import['status']) && $data_to_import['status'] === true) {
        if ($is_new_product) {
          // Set status for new products based on settings or default to 'publish'
          $status = isset($settings['importStatus']) && $settings['importStatus']
            ? $settings['importStatus']
            : 'publish';
          $product->set_status($status);
        } else {
          // Get the current status of the product
          $current_status = $product->get_status();
          // If the current status is 'draft' and import status is set to 'publish', update the status
          if ($current_status === 'draft' && isset($settings['importStatus']) && $settings['importStatus'] === 'publish') {
            $product->set_status('publish');
          }
        }
      }
      // If status flag is false/unset, don't modify product status at all

      if (!empty($wc_product_data['modifiers']) && isset($settings['modifierSyncing']) && $settings['modifierSyncing'] === true) {
        // Replace existing modifiers with whatever came from Square.
        $this->update_product_modifiers($product, $wc_product_data);
      }

      // Refresh the transient before the final parent save (the static flag
      // handles same-request protection; transient covers deferred hooks).
      set_transient('_from_square_' . $product->get_id(), true, 60);

      $product->save();

      do_action(
        'squarewoosync_product_created',
        $product->get_id(),
        $product,
        array_merge($wc_product_data, ['is_new_product' => $is_new_product]),
        $data_to_import
    );
      return $product->get_id();
    } catch (\Exception $e) {
      DebugLogger::log('IMPORT', 'Exception during product creation/update', [
        'product_name' => $wc_product_data['name'] ?? 'unknown',
        'square_id' => $wc_product_data['square_product_id'] ?? 'unknown',
        'error' => $e->getMessage(),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
      ], 'error');
      error_log('Error creating/updating product: ' . $e->getMessage());
      return ['status' => 'failed', 'product_id' => null, 'square_id' => $wc_product_data['square_product_id'], 'message' => esc_html($e->getMessage())];
    } finally {
      self::$is_importing = false;
    }
  }

  /**
   * Validates essential product data.
   *
   * @param array $wc_product_data Data for the WooCommerce product.
   * @throws \Exception If any required data is missing or invalid.
   */
  private function validate_product_data($wc_product_data)
  {
    if (empty($wc_product_data['name'])) {
      return ['status' => 'failed', 'product_id' => null, 'square_id' => $wc_product_data['square_product_id'], 'message' => 'Product name is missing.'];
    }

    if ($wc_product_data['type'] === 'variable') {
      if (empty($wc_product_data['variations']) || !is_array($wc_product_data['variations'])) {
        return ['status' => 'failed', 'product_id' => null, 'square_id' => $wc_product_data['square_product_id'], 'message' => 'Variations data is missing for variable product.'];
      }
    }

    return ['status' => 'success'];
    // Add more validation rules as needed
  }

  /**
   * Retrieves or creates a product based on Square product ID.
   *
   * @param array $wc_product_data Data for the WooCommerce product.
   * @param bool $update_only Indicates whether to update existing products only.
   * @return \WC_Product|false WooCommerce product object or false if not found and update_only is true.
   */
  private function get_or_create_product_by_square_id($wc_product_data, $update_only, &$is_new_product)
  {
    global $wpdb;
    $meta_key = 'square_product_id';
    $meta_value = $wc_product_data['square_product_id'];

    $query = $wpdb->prepare(
      "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1",
      $meta_key,
      $meta_value
    );

    $product_id = $wpdb->get_var($query);

    // Check if the product exists. If $update_only is true and no product is found, return false
    if ($update_only && !$product_id) {
      return false;
    }

    // Create a new product if it doesn't exist
    if (!$product_id) {
      $is_new_product = true;  // Mark the product as new
      $product = new \WC_Product_Simple();
      $product->save();
      $product_id = $product->get_id();

      // Assign the square_product_id meta to the new product
      update_post_meta($product_id, $meta_key, $meta_value);
    } else {
      $is_new_product = false;  // The product already exists
      $product = wc_get_product($product_id);
    }

    return $product;
  }

  /**
   * Retrieves or creates a product based on Square product ID.
   *
   * @param array $wc_product_data Data for the WooCommerce product.
   * @param bool $update_only Indicates whether to update existing products only.
   * @return array|\WC_Product[]|false Array of WooCommerce product objects or false if not found and update_only is true.
   */
  public function get_product_by_square_id($square_product_id)
  {
    global $wpdb;
    $meta_key = 'square_product_id';
    $meta_value = $square_product_id;

    // Prepare query to get all post IDs with the same Square product ID
    $query = $wpdb->prepare(
      "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s",
      $meta_key,
      $meta_value
    );

    // Get all product IDs that match the Square product ID
    $product_ids = $wpdb->get_col($query);

    if ($product_ids) {
      // Return an array of WooCommerce products
      $products = array_map('wc_get_product', $product_ids);
      return $products;
    }

    // Return false if no products are found
    return false;
  }

  /**
   * Retrieves WooCommerce products by their SKU.
   *
   * @param string $sku The SKU to look up.
   * @return array|\WC_Product[]|false Array of WooCommerce product objects or false if not found.
   */
  public function get_product_by_sku($sku)
  {
    global $wpdb;
    $meta_key = '_sku';
    $meta_value = $sku;

    // Prepare query to get all post IDs with the matching SKU
    $query = $wpdb->prepare(
      "SELECT post_id 
       FROM {$wpdb->postmeta} 
       WHERE meta_key = %s 
         AND meta_value = %s",
      $meta_key,
      $meta_value
    );

    // Get all product IDs that match the SKU
    $product_ids = $wpdb->get_col($query);

    if (!empty($product_ids)) {
      // Return an array of WooCommerce product objects
      $products = array_map('wc_get_product', $product_ids);
      return $products;
    }

    // Return false if no products are found
    return false;
  }

  /**
   * Updates common properties of a WooCommerce product.
   *
   * @param \WC_Product $product WooCommerce product object.
   * @param array $wc_product_data Data for the WooCommerce product.
   * @param array $data_to_import Data indicating what should be imported.
   */
  private function update_common_product_properties(&$product, $wc_product_data, $data_to_import)
  {
    // Set common product properties
    if (isset($data_to_import['title']) && $data_to_import['title']) {
      $product->set_name($wc_product_data['name'] ?? '');
    }

    $product->update_meta_data('square_product_id', $wc_product_data['square_product_id']);

    // Always set square_locations (even if empty)
    if (isset($wc_product_data['locations']) && is_array($wc_product_data['locations'])) {
      $locations_list = implode(',', $wc_product_data['locations']);
      $product->update_meta_data('square_locations', $locations_list);
    } else {
      // Set empty string if no locations available
      $product->update_meta_data('square_locations', '');
    }

    // Store absent locations if present (used when square_locations = '*')
    if (isset($wc_product_data['absent_locations']) && is_array($wc_product_data['absent_locations'])) {
      $absent_list = implode(',', $wc_product_data['absent_locations']);
      $product->update_meta_data('square_absent_locations', $absent_list);
    } else {
      $product->update_meta_data('square_absent_locations', '');
    }

    if (isset($wc_product_data['variation_id'])) {
      $product->update_meta_data('square_variation_id', $wc_product_data['variation_id']);
    }

    if ($wc_product_data['type'] === 'simple') {
      $product->update_meta_data('square_variation_id', $wc_product_data['variations'][0]['variation_square_id']);
    }

    if (isset($data_to_import['description']) && $data_to_import['description'] && isset($wc_product_data['description'])) {
      $product->set_description($wc_product_data['description'] ?? '');
    }

    // Set tax status based on Square's tax data.
    // Uses resolved tax_ids rates when available, falls back to is_taxable boolean.
    if (isset($data_to_import['tax_status']) && $data_to_import['tax_status']) {
      $wc_taxes_enabled = get_option('woocommerce_calc_taxes') === 'yes';

      if ($wc_taxes_enabled) {
        $tax_status = 'taxable';
        $tax_class = ''; // Default: standard rate

        if (!empty($wc_product_data['resolved_tax_rates'])) {
          // Primary path: use resolved Square tax rates from tax_ids
          $has_positive_rate = false;
          foreach ($wc_product_data['resolved_tax_rates'] as $tax_rate) {
            if (isset($tax_rate['percentage']) && (float) $tax_rate['percentage'] > 0) {
              $has_positive_rate = true;
              break;
            }
          }

          if ($has_positive_rate) {
            $tax_class = ''; // Standard rate
          } elseif ($this->has_zero_rate_tax_class()) {
            $tax_class = 'zero-rate';
          } else {
            $tax_status = 'none';
          }
        } elseif (isset($wc_product_data['is_taxable'])) {
          // Fallback: use binary is_taxable when no tax_ids are available
          if ($wc_product_data['is_taxable'] === false) {
            if ($this->has_zero_rate_tax_class()) {
              $tax_class = 'zero-rate';
            } else {
              $tax_status = 'none';
            }
          }
        }

        /**
         * Filter the WooCommerce tax class determined from Square tax data.
         *
         * Allows developers to override tax class mapping. For example, to keep
         * standard rate when no Square tax_ids are present:
         *
         *   add_filter('squarewoosync_product_tax_class', function ($tax_class, $context) {
         *       if (empty($context['tax_ids']) && $context['is_taxable']) {
         *           return ''; // standard rate
         *       }
         *       return $tax_class;
         *   }, 10, 2);
         *
         * @param string $tax_class          The determined tax class ('' = standard, 'zero-rate', etc.).
         * @param array  $context {
         *     @type bool       $is_taxable         Square is_taxable flag.
         *     @type array      $tax_ids            Square tax_ids array.
         *     @type array      $resolved_tax_rates Resolved tax rates with name and percentage.
         *     @type WC_Product $product            The WooCommerce product being updated.
         *     @type array      $square_data        Full WooCommerce product data array from Square mapping.
         * }
         */
        $tax_class = apply_filters('squarewoosync_product_tax_class', $tax_class, [
          'is_taxable'         => $wc_product_data['is_taxable'] ?? true,
          'tax_ids'            => $wc_product_data['tax_ids'] ?? [],
          'resolved_tax_rates' => $wc_product_data['resolved_tax_rates'] ?? [],
          'product'            => $product,
          'square_data'        => $wc_product_data,
        ]);

        $product->set_tax_status($tax_status);
        $product->set_tax_class($tax_class);
      } else {
        // WooCommerce taxes disabled
        $product->set_tax_status('none');
        $product->set_tax_class('');
      }
    }
  }

  /**
   * Handles simple products.
   *
   * @param \WC_Product_Simple $product WooCommerce simple product object.
   * @param array $wc_product_data Data for the WooCommerce product.
   * @param array $data_to_import Data indicating what should be imported.
   */
  private function handle_simple_product(&$product, $wc_product_data, $data_to_import)
  {
    $variation_id = $product->get_meta('square_variation_id');


    if ($variation_id) {
      // Preserve existing variation attributes before any updates
      $preserved_attributes = $product->get_attributes();

      // Find the matching variation in wc_product_data
      foreach ($wc_product_data['variations'] as $variation) {
        if ($variation['variation_square_id'] === $variation_id) {
          // Update simple product based on matching variation data
          if (isset($variation['price']) && $data_to_import['price']) {
            $product->set_regular_price($variation['price']);
          }

          if (isset($variation['sku']) && !wc_get_product_id_by_sku($variation['sku']) && $data_to_import['sku']) {
            $product->set_sku($variation['sku']);
          }

          if (isset($variation['upc']) && !empty($variation['upc'])) {
            $upc_value = $variation['upc'];
            $gtin_set = false;

            if (method_exists($product, 'set_global_unique_id')) {
              try {
                $product->set_global_unique_id($upc_value);
                $gtin_set = true;
              } catch (\Exception $e) {
                DebugLogger::log('SIMPLE_PRODUCT', 'GTIN setter rejected value, skipping _global_unique_id entirely', [
                  'product_id' => $product->get_id(),
                  'upc' => $upc_value,
                  'error' => $e->getMessage(),
                ], 'warning');
                $product->set_global_unique_id('');
              }
            }

            if (!$gtin_set && !method_exists($product, 'set_global_unique_id')) {
              $product->update_meta_data('_global_unique_id', $upc_value);
            }

            $product->update_meta_data('_wpm_gtin_code', $upc_value);
          }

          // Determine the correct track_inventory value (location override takes precedence)
          $product_locations = $wc_product_data['locations'] ?? [];
          $track_inventory = $this->get_track_inventory_from_variation($variation, $product_locations);

          if ($track_inventory === false) {
            $product->set_manage_stock(false);
            $product->set_stock_status('instock');
          }
          // Otherwise, if stock import is enabled and stock is set, manage stock
          else if (isset($data_to_import['stock']) && $data_to_import['stock'] && isset($variation['stock'])) {
            $product->set_manage_stock(true);
            $product->set_stock_status('instock');
            $product->set_stock_quantity($variation['stock']);
          }

          // Check for sold_out status in location overrides
          $sold_out = $this->get_sold_out_from_variation($variation, $product_locations);
          if ($sold_out === true) {
            $product->set_stock_status('outofstock');
          } else if ($sold_out === false) {
            $product->set_stock_status('instock');
          }

          if (!isset($data_to_import['attributesDisabled']) || (isset($data_to_import['attributesDisabled'])) && $data_to_import['attributesDisabled'] === false) {
            if (isset($variation['attributes']) && !empty($variation['attributes'])) {
              $attributes = [];
              foreach ($variation['attributes'] as $attribute_data) {
                $attribute_name = $attribute_data['name'];
                $terms = [$attribute_data['option']];

                // Retrieve existing terms from the product's attributes
                $attribute_slug = wc_sanitize_taxonomy_name($attribute_name);
                $existing_attributes = $product->get_attributes();
                $existing_terms = [];

                // Check for local attribute
                if (isset($existing_attributes[$attribute_name])) {
                  $existing_terms = $existing_attributes[$attribute_name]->get_options();
                } else {
                  // Check for global attribute
                  $taxonomy = 'pa_' . $attribute_slug;
                  if (isset($existing_attributes[$taxonomy])) {
                    $existing_terms = $existing_attributes[$taxonomy]->get_options();
                  }
                }

                // Merge existing terms with new terms
                $merged_terms = array_unique(array_merge($existing_terms, $terms));

                // Get or create the attribute
                $attribute = $this->get_or_create_attribute($attribute_name, $merged_terms, $product);
                if ($attribute) {
                  $attributes[$attribute->get_name()] = $attribute;
                }
              }

              // Merge with existing attributes to avoid overwriting/removal
              $current_attrs = $product->get_attributes();
              $merged_attrs = array_merge($current_attrs, $attributes);
              $product->set_attributes($merged_attrs);
            } else {
              // No attributes from Square or attributes are empty - preserve existing attributes
              $product->set_attributes($preserved_attributes);
            }
          } else {
            // Attributes sync is disabled - preserve existing attributes
            $product->set_attributes($preserved_attributes);
          }

          // Save the product
          $product->save();

          // Exit loop once the matching variation is found and processed
          break;
        }
      }
    } else {
      // Preserve existing variation attributes before any updates (fallback path)
      $preserved_attributes = $product->get_attributes();

      // Fallback to processing the first variation for the simple product
      if (isset($data_to_import['price']) && $data_to_import['price'] && isset($wc_product_data['variations'][0]['price'])) {
        $product->set_regular_price($wc_product_data['variations'][0]['price']);
      }

      if (isset($data_to_import['sku']) && $data_to_import['sku'] && isset($wc_product_data['variations'][0]['sku']) && !wc_get_product_id_by_sku($wc_product_data['variations'][0]['sku'])) {
        $product->set_sku($wc_product_data['variations'][0]['sku']);
      }

      if (isset($wc_product_data['variations'][0]['upc']) && !empty($wc_product_data['variations'][0]['upc'])) {
        $upc_value = $wc_product_data['variations'][0]['upc'];
        $gtin_set = false;

        if (method_exists($product, 'set_global_unique_id')) {
          try {
            $product->set_global_unique_id($upc_value);
            $gtin_set = true;
          } catch (\Exception $e) {
            DebugLogger::log('SIMPLE_PRODUCT', 'GTIN setter rejected value, skipping _global_unique_id entirely', [
              'product_id' => $product->get_id(),
              'upc' => $upc_value,
              'error' => $e->getMessage(),
            ], 'warning');
            $product->set_global_unique_id('');
          }
        }

        if (!$gtin_set && !method_exists($product, 'set_global_unique_id')) {
          $product->update_meta_data('_global_unique_id', $upc_value);
        }

        $product->update_meta_data('_wpm_gtin_code', $upc_value);
      }

      // Determine the correct track_inventory value (location override takes precedence)
      $product_locations = $wc_product_data['locations'] ?? [];
      $track_inventory = $this->get_track_inventory_from_variation($wc_product_data['variations'][0], $product_locations);

      if ($track_inventory === false) {
        $product->set_manage_stock(false);
        $product->set_stock_status('instock');
      }
      // Otherwise, if stock import is enabled and stock is set, manage stock
      else if (isset($data_to_import['stock']) && $data_to_import['stock'] && isset($wc_product_data['variations'][0]['stock'])) {
        $product->set_manage_stock(true);
        $product->set_stock_status('instock');
        $product->set_stock_quantity($wc_product_data['variations'][0]['stock']);
      }

      // Check for sold_out status in location overrides
      $sold_out = $this->get_sold_out_from_variation($wc_product_data['variations'][0], $product_locations);
      if ($sold_out === true) {
        $product->set_stock_status('outofstock');
      } else if ($sold_out === false) {
        $product->set_stock_status('instock');
      }

      if (!isset($data_to_import['attributesDisabled']) || (isset($data_to_import['attributesDisabled'])) && $data_to_import['attributesDisabled'] === false) {
        if (isset($wc_product_data['variations'][0]['attributes']) && !empty($wc_product_data['variations'][0]['attributes'])) {
          $all_attribute_options = $wc_product_data['variations'][0]['attributes'];
          $attributes = [];

          foreach ($all_attribute_options as $attribute_data) {
            $attribute_name = $attribute_data['name'];
            $terms = [$attribute_data['option']];

            // Retrieve existing terms from the product's attributes
            $attribute_slug = wc_sanitize_taxonomy_name($attribute_name);
            $existing_attributes = $product->get_attributes();
            $existing_terms = [];

            // Check for local attribute
            if (isset($existing_attributes[$attribute_name])) {
              $existing_terms = $existing_attributes[$attribute_name]->get_options();
            } else {
              // Check for global attribute
              $taxonomy = 'pa_' . $attribute_slug;
              if (isset($existing_attributes[$taxonomy])) {
                $existing_terms = $existing_attributes[$taxonomy]->get_options();
              }
            }

            // Merge existing terms with new terms
            $merged_terms = array_unique(array_merge($existing_terms, $terms));

            // Get or create the attribute
            $attribute = $this->get_or_create_attribute($attribute_name, $merged_terms, $product);
            if ($attribute) {
              $attributes[$attribute->get_name()] = $attribute;
            }
          }

          // Merge with existing attributes to avoid overwriting/removal
          $current_attrs = $product->get_attributes();
          $merged_attrs = array_merge($current_attrs, $attributes);
          $product->set_attributes($merged_attrs);
        } else {
          // No attributes from Square or attributes are empty - preserve existing attributes
          $product->set_attributes($preserved_attributes);
        }
      } else {
        // Attributes sync is disabled - preserve existing attributes
        $product->set_attributes($preserved_attributes);
      }

      $product->save();
    }
  }

  /**
   * Normalize attribute name for consistent multibyte character handling.
   *
   * @param string $attribute_name The attribute name to normalize.
   * @return string The normalized attribute name.
   */
  private function normalize_attribute_name($attribute_name)
  {
    // Decode URL-encoded attribute names (e.g., %e3%82%b5%e3%82%a4%e3%82%ba → サイズ)
    if (strpos($attribute_name, '%') !== false) {
      $attribute_name = urldecode($attribute_name);
    }

    // Use multibyte-safe lowercase for proper handling of Japanese and other non-ASCII characters
    if (function_exists('mb_strtolower')) {
      $attribute_name = mb_strtolower($attribute_name, 'UTF-8');
    } else {
      $attribute_name = strtolower($attribute_name);
    }

    return trim($attribute_name);
  }

  /**
   * Get WooCommerce attribute ID by slug.
   *
   * @param string $slug The attribute slug (without 'pa_' prefix).
   * @return int|false The attribute ID if found, false otherwise.
   */
  private function get_attribute_id_by_slug($slug)
  {
    global $wpdb;
    
    // Query the WooCommerce attribute taxonomies table
    $attribute_id = $wpdb->get_var(
      $wpdb->prepare(
        "SELECT attribute_id FROM {$wpdb->prefix}woocommerce_attribute_taxonomies WHERE attribute_name = %s",
        $slug
      )
    );
    
    return $attribute_id ? (int) $attribute_id : false;
  }

  /**
   * Retrieves or creates a WooCommerce attribute.
   *
   * @param string $attribute_name The name of the attribute.
   * @param array $terms Array of term slugs or term IDs to associate with the attribute.
   * @param \WC_Product $product The product object for local attributes.
   * @return WC_Product_Attribute|bool The attribute object if successful, or false on failure.
   */
  private function get_or_create_attribute($attribute_name, $terms, $product)
  {
    // Store original attribute name for label purposes
    $original_attribute_name = $attribute_name;

    // Remove 'pa_' prefix if it already exists
    if (strpos($attribute_name, 'pa_') === 0) {
      $attribute_name = substr($attribute_name, 3);
    }

    // Normalize attribute name using multibyte-safe method
    $normalized_attribute_name = $this->normalize_attribute_name($attribute_name);

    // Sanitize attribute name for taxonomy (may URL-encode non-ASCII characters)
    $attribute_taxonomy = wc_sanitize_taxonomy_name($normalized_attribute_name);
    $taxonomy = 'pa_' . $attribute_taxonomy;

    // First check if the attribute already exists in WooCommerce's attribute system
    $existing_attribute_id = $this->get_attribute_id_by_slug($attribute_taxonomy);

    // If not found by sanitized name, try matching with the original/normalized name
    // This handles cases where Japanese/special characters might be stored differently
    if (!$existing_attribute_id && function_exists('wc_get_attribute_taxonomies')) {
      $all_attributes = wc_get_attribute_taxonomies();
      foreach ($all_attributes as $tax_attribute) {
        // Normalize the existing attribute name for comparison
        $existing_normalized = $this->normalize_attribute_name($tax_attribute->attribute_name);
        $existing_label_normalized = $this->normalize_attribute_name($tax_attribute->attribute_label);

        // Try multiple matching strategies
        if ($existing_normalized === $normalized_attribute_name ||
            $existing_label_normalized === $normalized_attribute_name ||
            $tax_attribute->attribute_name === $attribute_taxonomy) {
          $existing_attribute_id = $tax_attribute->attribute_id;
          // Use the actual taxonomy name from the database
          $attribute_taxonomy = $tax_attribute->attribute_name;
          $taxonomy = 'pa_' . $attribute_taxonomy;
          break;
        }
      }
    }

    // Ensure the taxonomy is registered if we found an existing attribute
    if ($existing_attribute_id && !taxonomy_exists($taxonomy)) {
      register_taxonomy(
        $taxonomy,
        'product',
        [
          'label' => ucfirst($normalized_attribute_name),
          'public' => true,
          'hierarchical' => false,
          'show_ui' => true,
          'query_var' => true,
          'rewrite' => ['slug' => $taxonomy],
        ]
      );
    }

    // Convert slugs to term IDs and keep existing IDs
    // Note: Only do this if taxonomy exists, otherwise we'll try inserting into non-existent taxonomy
    $terms_with_ids = [];
    if (taxonomy_exists($taxonomy) || $existing_attribute_id) {
      foreach ($terms as $term) {
        // Only treat as term ID if it's an actual integer or positive numeric string
        if (is_int($term) || (is_string($term) && ctype_digit($term) && intval($term) > 0)) {
          $terms_with_ids[] = $term;
        } else {
          // Ensure term is not null to prevent deprecation warnings
          $term_name = $term !== null ? (string)$term : '';
          if ($term_name !== '') {
            // WordPress slugs are always lowercase, so case-insensitive lookup
            // happens against a lowercased copy. The original casing is preserved
            // when inserting a new term so the displayed name matches Square.
            $lookup_slug = function_exists('mb_strtolower') ? mb_strtolower($term_name, 'UTF-8') : strtolower($term_name);
            $term_obj = get_term_by('slug', $lookup_slug, $taxonomy);
            if (!$term_obj) {
              // Also try matching by name (handles existing terms whose slug
              // doesn't derive cleanly from the name, e.g. manual renames).
              $term_obj = get_term_by('name', $term_name, $taxonomy);
            }
            if (!$term_obj) {
              $term_data = wp_insert_term($term_name, $taxonomy);
              if (!is_wp_error($term_data)) {
                $terms_with_ids[] = $term_data['term_id'];
                DebugLogger::log('ATTR_TERM', 'Created new term', [
                  'term_name' => $term_name,
                  'taxonomy' => $taxonomy,
                  'new_term_id' => $term_data['term_id'],
                ], 'debug');
              } else {
                // wp_insert_term failed — try to recover the existing term ID
                $existing_term_id = $term_data->get_error_data('term_exists');
                DebugLogger::log('ATTR_TERM', 'wp_insert_term failed', [
                  'term_name' => $term_name,
                  'taxonomy' => $taxonomy,
                  'error' => $term_data->get_error_message(),
                  'existing_term_id' => $existing_term_id,
                ], 'warning');
                if ($existing_term_id) {
                  $terms_with_ids[] = (int)$existing_term_id;
                }
              }
            } else {
              $terms_with_ids[] = $term_obj->term_id;
              DebugLogger::log('ATTR_TERM', 'Found existing term', [
                'term_name' => $term_name,
                'taxonomy' => $taxonomy,
                'term_id' => $term_obj->term_id,
                'matched_term_name' => $term_obj->name,
                'matched_term_slug' => $term_obj->slug,
              ], 'debug');
            }
          }
        }
      }
    }

    // Check if local attribute exists on the product
    $existing_attributes = $product->get_attributes();

    if (isset($existing_attributes[$attribute_name])) {
      $local_attribute = $existing_attributes[$attribute_name];
      $existing_terms = $local_attribute->get_options();
      $merged_terms_with_ids = array_unique(array_merge($existing_terms, $terms_with_ids));
      $local_attribute->set_options($merged_terms_with_ids);
      return $local_attribute;
    }

    // Check if the taxonomy exists globally or if we found it in the WC attribute table
    $taxonomy_exists_check = taxonomy_exists($taxonomy);
    $attribute_id = $existing_attribute_id ?: wc_attribute_taxonomy_id_by_name($taxonomy);

    DebugLogger::log('ATTRIBUTE_CREATE', 'Checking for existing global attribute', [
      'taxonomy' => $taxonomy,
      'attribute_name' => $attribute_name,
      'taxonomy_exists' => $taxonomy_exists_check,
      'existing_attribute_id_from_search' => $existing_attribute_id,
      'wc_attribute_id' => $attribute_id
    ], 'debug');

    // If we have a valid attribute ID, use the existing global attribute
    if ($attribute_id) {
      // Fetch existing terms from the product for this attribute
      $existing_terms = [];
      if (isset($existing_attributes[$taxonomy])) {
        $existing_terms = $existing_attributes[$taxonomy]->get_options();
      }

      $merged_terms_with_ids = array_unique(array_merge($existing_terms, $terms_with_ids));

      $attribute = new \WC_Product_Attribute();
      $attribute->set_id($attribute_id);
      $attribute->set_name($taxonomy);
      $attribute->set_options($merged_terms_with_ids);  // Set term IDs as options
      $attribute->set_position(0);
      $attribute->set_visible(true);
      $attribute->set_variation(true);

      DebugLogger::log('ATTRIBUTE_CREATE', 'Using existing global attribute', [
        'taxonomy' => $taxonomy,
        'attribute_id' => $attribute_id,
        'terms_count' => count($merged_terms_with_ids)
      ], 'debug');

      return $attribute;
    }

    // Taxonomy might exist but WC attribute doesn't (orphaned) - or neither exists
    // In either case, we need to create the WC attribute
    if ($taxonomy_exists_check && !$attribute_id) {
      DebugLogger::log('ATTRIBUTE_CREATE', 'Orphaned taxonomy detected - will create WC attribute', [
        'taxonomy' => $taxonomy,
        'attribute_name' => $attribute_name
      ], 'warning');
    }

    // Create the global attribute if it doesn't exist
    $attribute_data = [
      'name' => ucfirst($attribute_name),
      'slug' => $attribute_taxonomy,  // No 'pa_' prefix
      'type' => 'select',
      'order_by' => 'menu_order',
      'has_archives' => 1,  // 1 means it will be a global attribute
    ];

    DebugLogger::log('ATTRIBUTE_CREATE', 'Attempting to create global attribute', [
      'attribute_data' => $attribute_data,
      'attribute_name' => $attribute_name,
      'attribute_taxonomy' => $attribute_taxonomy
    ], 'debug');

    // Check if the attribute data is correct
    if (empty($attribute_data['name'])) {
      DebugLogger::log('ATTRIBUTE_CREATE', 'Attribute name is empty', [
        'attribute_name' => $attribute_name,
        'attribute_data' => $attribute_data
      ], 'error');
      return false;
    }

    $attribute_id = wc_create_attribute($attribute_data);

    DebugLogger::log('ATTRIBUTE_CREATE', 'wc_create_attribute result', [
      'attribute_id' => is_wp_error($attribute_id) ? 'WP_ERROR' : $attribute_id,
      'is_error' => is_wp_error($attribute_id),
      'error_message' => is_wp_error($attribute_id) ? $attribute_id->get_error_message() : null,
      'error_code' => is_wp_error($attribute_id) ? $attribute_id->get_error_code() : null
    ], is_wp_error($attribute_id) ? 'warning' : 'debug');

    if (is_wp_error($attribute_id)) {
      // Check if the error is because the slug already exists
      $error_code = $attribute_id->get_error_code();
      $error_message = $attribute_id->get_error_message();

      // Try to find the existing attribute by slug
      $existing_id = $this->get_attribute_id_by_slug($attribute_taxonomy);
      DebugLogger::log('ATTRIBUTE_CREATE', 'Trying to find existing attribute after error', [
        'attribute_taxonomy' => $attribute_taxonomy,
        'existing_id_found' => $existing_id
      ], 'debug');

      if ($existing_id) {
        $attribute_id = $existing_id;
        // Continue with the existing attribute
      } else {
        DebugLogger::log('ATTRIBUTE_CREATE', 'Failed to create or find attribute', [
          'error_code' => $error_code,
          'error_message' => $error_message,
          'attribute_taxonomy' => $attribute_taxonomy
        ], 'error');
        return false;
      }
    }

      // Register the taxonomy for the new attribute
      register_taxonomy(
        $taxonomy,
        'product',
        [
          'label' => ucfirst($attribute_name),
          'public' => true,
          'hierarchical' => false,
          'show_ui' => true,
          'query_var' => true,
          'rewrite' => ['slug' => $taxonomy],
        ]
      );

      // Add the terms to the newly created taxonomy
      foreach ($terms as $term) {
        // Only treat as term ID if it's an actual integer or positive numeric string
        $is_term_id = is_int($term) || (is_string($term) && ctype_digit($term) && intval($term) > 0);
        $term_slug = $term !== null ? (string)$term : '';

        if (!$is_term_id && $term_slug !== '' && !term_exists($term_slug, $taxonomy)) {
          wp_insert_term($term_slug, $taxonomy);
        }
      }

      // Convert slugs to term IDs again after creating the terms
      $terms_with_ids = [];
      foreach ($terms as $term) {
        // Only treat as term ID if it's an actual integer or positive numeric string
        if (is_int($term) || (is_string($term) && ctype_digit($term) && intval($term) > 0)) {
          $terms_with_ids[] = $term;
        } else {
          // Ensure term is not null to prevent deprecation warnings
          $term_slug = $term !== null ? (string)$term : '';
          if ($term_slug !== '') {
            $term_obj = get_term_by('slug', $term_slug, $taxonomy);
            if ($term_obj) {
              $terms_with_ids[] = $term_obj->term_id;
            }
          }
        }
      }

    DebugLogger::log('ATTRIBUTE_CREATE', 'Created new global attribute', [
      'taxonomy' => $taxonomy,
      'attribute_id' => $attribute_id,
      'terms_count' => count($terms_with_ids)
    ], 'debug');

    $attribute = new \WC_Product_Attribute();
    $attribute->set_id($attribute_id);
    $attribute->set_name($taxonomy);
    $attribute->set_options($terms_with_ids);  // Set term IDs as options
    $attribute->set_position(0);
    $attribute->set_visible(true);
    $attribute->set_variation(true);

    return $attribute;
  }

  /**
   * Update (replace) product modifiers based on data in wc_product_data['modifiers'].
   *
   * This DOES update the "square_mod_id" / "square_mod_list_id" fields.
   *
   * Also sets the stock to 0 ONLY if that specific modifier is sold out
   * at the current location. (No global override for all modifiers.)
   */
  private function update_product_modifiers(\WC_Product $product, array $wc_product_data)
  {
    \Pixeldev\SquareWooSync\Logger\DebugLogger::log('MODIFIERS', 'Starting update_product_modifiers', [
      'product_id' => $product->get_id(),
      'product_name' => $product->get_name(),
      'modifier_lists_count' => !empty($wc_product_data['modifiers']) ? count($wc_product_data['modifiers']) : 0,
      'has_modifiers' => !empty($wc_product_data['modifiers'])
    ], 'info');

    // Clear existing modifiers
    update_post_meta($product->get_id(), '_pws_modifier_sets', []);

    if (empty($wc_product_data['modifiers']) || !is_array($wc_product_data['modifiers'])) {
      \Pixeldev\SquareWooSync\Logger\DebugLogger::log('MODIFIERS', 'No modifiers to update - exiting early', [
        'product_id' => $product->get_id()
      ], 'info');
      return;
    }

    $settings = get_option('square-woo-sync_settings', []);
    $current_location = $settings['location'] ?? '';

    $new_sets = [];

    // Loop each modifier list
    foreach ($wc_product_data['modifiers'] as $mod_list) {
      \Pixeldev\SquareWooSync\Logger\DebugLogger::log('MODIFIERS', 'Processing modifier list', [
        'list_id' => $mod_list['modifier_list_id'] ?? 'unknown',
        'list_name' => $mod_list['name'] ?? 'unknown',
        'enabled' => $mod_list['enabled'] ?? 'not set',
        'hidden_from_customer' => $mod_list['hidden_from_customer'] ?? 'not set',
        'selection_type' => $mod_list['selection_type'] ?? 'not set',
        'sub_modifiers_count' => !empty($mod_list['modifiers']) ? count($mod_list['modifiers']) : 0
      ], 'info');

      // Skip if modifier list is disabled
      if (isset($mod_list['enabled']) && $mod_list['enabled'] === false) {
        \Pixeldev\SquareWooSync\Logger\DebugLogger::log('MODIFIERS', 'Skipping modifier list - disabled', [
          'list_id' => $mod_list['modifier_list_id'] ?? 'unknown'
        ], 'info');
        continue;
      }

      // Skip if modifier list is hidden from customers
      if (isset($mod_list['hidden_from_customer']) && $mod_list['hidden_from_customer'] === true) {
        \Pixeldev\SquareWooSync\Logger\DebugLogger::log('MODIFIERS', 'Skipping modifier list - hidden from customer', [
          'list_id' => $mod_list['modifier_list_id'] ?? 'unknown'
        ], 'info');
        continue;
      }

      $list_name = $mod_list['name'] ?? '';
      $list_id = $mod_list['modifier_list_id'] ?? '';
      $selection_type = strtoupper($mod_list['selection_type'] ?? 'SINGLE');
      $single_choice = ($selection_type === 'MULTIPLE') ? false : true;
      $max_selected_modifiers = isset($mod_list['max_selected_modifiers']) && is_numeric($mod_list['max_selected_modifiers'])
        ? intval($mod_list['max_selected_modifiers'])
        : '';

      // Possibly the entire list might have location_overrides
      // We'll store them in a var so we can apply them to *all* modifiers in this list if you prefer that logic.
      // or handle them individually if each mod has location overrides.
      $list_location_overrides = $mod_list['location_overrides'] ?? [];

      $mod_options = [];
      if (!empty($mod_list['modifiers']) && is_array($mod_list['modifiers'])) {
        foreach ($mod_list['modifiers'] as $single_modifier) {
          $mod_name = $single_modifier['name'] ?? '';
          $mod_price = isset($single_modifier['price']) ? (float) $single_modifier['price'] : 0.0;
          $square_mod_id = $single_modifier['id'] ?? '';

          // Check if the single_modifier also has location_overrides
          $modifier_overrides = $single_modifier['location_overrides'] ?? [];

          // Start with no stock limit
          $modifier_stock = '';

          // 1) If the single modifier has location_overrides, check them first
          if (!empty($modifier_overrides)) {
            foreach ($modifier_overrides as $loc_override) {
              if (!empty($loc_override['location_id']) && $loc_override['location_id'] === $current_location) {
                if (!empty($loc_override['sold_out']) && $loc_override['sold_out'] === true) {
                  $modifier_stock = 0;  // out of stock
                }
              }
            }
          }
          // 2) Otherwise, if the list has location_overrides that apply to all modifiers in that list
          elseif (!empty($list_location_overrides)) {
            foreach ($list_location_overrides as $loc_override) {
              if (!empty($loc_override['location_id']) && $loc_override['location_id'] === $current_location) {
                if (!empty($loc_override['sold_out']) && $loc_override['sold_out'] === true) {
                  $modifier_stock = 0;
                }
              }
            }
          }

          $mod_options[] = [
            'name' => $mod_name,
            'price' => $mod_price,
            'stock' => $modifier_stock,
            'square_mod_id' => $square_mod_id,
            'square_mod_list_id' => $list_id,
            'hidden_online' => $single_modifier['hidden_online'] ?? false,
          ];
        }
      }

      $new_sets[] = [
        'set_name' => $list_name,
        'single_choice' => $single_choice,
        'square_mod_list_id' => $list_id,  // Store the list ID at the set level
        'max_selected_modifiers' => $max_selected_modifiers,
        'options' => $mod_options,
      ];
    }

    \Pixeldev\SquareWooSync\Logger\DebugLogger::log('MODIFIERS', 'Completed update_product_modifiers', [
      'product_id' => $product->get_id(),
      'total_modifier_sets_saved' => count($new_sets),
      'modifier_set_names' => array_map(function($s) { return $s['set_name'] ?? 'unknown'; }, $new_sets)
    ], 'info');

    update_post_meta($product->get_id(), '_pws_modifier_sets', $new_sets);
  }

  /**
   * Check if WooCommerce has "Zero Rate" tax class enabled
   *
   * @return bool True if Zero Rate tax class exists, false otherwise
   */
  private function has_zero_rate_tax_class()
  {
    $tax_classes = \WC_Tax::get_tax_classes();
    foreach ($tax_classes as $class) {
      if (sanitize_title($class) === 'zero-rate') {
        return true;
      }
    }
    return false;
  }

  /**
   * Determine the track_inventory value from variation data, respecting location overrides.
   *
   * Square API provides track_inventory at two levels:
   * 1. variation level (item_variation_data.track_inventory)
   * 2. location override level (item_variation_data.location_overrides[].track_inventory)
   *
   * The location override takes precedence when it matches the configured location.
   *
   * @param array $variation_data The variation data from Square API
   * @return bool|null Returns true if should track inventory, false if not, null if not set
   */
  private function get_track_inventory_from_variation($variation_data, $product_locations = [])
  {
    // First check if location_overrides exists and has a matching location
    if (isset($variation_data['location_overrides']) && count($variation_data['location_overrides']) > 0) {
      $settings = get_option('square-woo-sync_settings', []);
      $location = $settings['location'] ?? null;

      // Only check primary location if product is actually present there
      $product_at_primary = empty($product_locations)
        || in_array('*', $product_locations)
        || ($location && in_array($location, $product_locations));

      if ($location && $product_at_primary) {
        foreach ($variation_data['location_overrides'] as $squareLoc) {
          if ($squareLoc['location_id'] === $location && isset($squareLoc['track_inventory'])) {
            return $squareLoc['track_inventory'];
          }
        }
      }

      // Product not at primary location — fall back to first override
      // from a location where the product IS present
      if (!$product_at_primary) {
        foreach ($variation_data['location_overrides'] as $squareLoc) {
          if (isset($squareLoc['track_inventory'])
            && (empty($product_locations) || in_array($squareLoc['location_id'], $product_locations))) {
            return $squareLoc['track_inventory'];
          }
        }
      }
    }

    // No location override found - fall back to variation-level track_inventory
    if (isset($variation_data['track_inventory'])) {
      return $variation_data['track_inventory'];
    }

    // Not set at all
    return null;
  }

  /**
   * Get the sold_out status from a variation's location overrides.
   * Location-aware: if the product isn't present at the primary location,
   * falls back to the first available location where the product IS present.
   *
   * @param array $variation_data The variation data from Square API
   * @param array $product_locations The product's present_at_location_ids
   * @return bool|null Returns true if sold out, false if not, null if not set
   */
  private function get_sold_out_from_variation($variation_data, $product_locations = [])
  {
    if (!isset($variation_data['location_overrides']) || count($variation_data['location_overrides']) === 0) {
      return null;
    }

    $settings = get_option('square-woo-sync_settings', []);
    $location = $settings['location'] ?? null;

    $product_at_primary = empty($product_locations)
      || in_array('*', $product_locations)
      || ($location && in_array($location, $product_locations));

    // Check primary location first (only if product is present there)
    if ($location && $product_at_primary) {
      foreach ($variation_data['location_overrides'] as $squareLoc) {
        if ($squareLoc['location_id'] === $location && isset($squareLoc['sold_out'])) {
          return $squareLoc['sold_out'];
        }
      }
    }

    // Product not at primary — fall back to actual location
    if (!$product_at_primary) {
      foreach ($variation_data['location_overrides'] as $squareLoc) {
        if (isset($squareLoc['sold_out'])
          && (empty($product_locations) || in_array($squareLoc['location_id'], $product_locations))) {
          return $squareLoc['sold_out'];
        }
      }
    }

    return null;
  }

}
