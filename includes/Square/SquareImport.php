<?php

namespace Pixeldev\SquareWooSync\Square;

use Pixeldev\SquareWooSync\Square\SquareHelper;
use Pixeldev\SquareWooSync\Woo\CreateProduct;
use Pixeldev\SquareWooSync\Common\Helpers;

if (!defined('ABSPATH')) {
  exit; // Exit if accessed directly
}

/**
 * Class responsible for importing products from Square to WooCommerce.
 */
class SquareImport extends SquareHelper
{

  /**
   * Constructor.
   */
  public function __construct()
  {
    parent::__construct();
  }
  /**
   * Imports products from Square to WooCommerce.
   *
   * @param array $square_products Products to import.
   * @param array $data_to_import Data to be imported.
   * @param bool $update_only Flag to update existing products only.
   * @return array Results of the import process.
   */
  public function import_products($square_products, $data_to_import, $update_only = false)
  {
    global $wpdb;
    $results = [];
    $table_name = $wpdb->prefix . 'square_inventory';

    $modifiers = [];
    if (isset($data_to_import['modifiers']) && $data_to_import['modifiers'] === true) {
      $square = new SquareHelper();

      // Fetch ALL modifier lists with pagination support
      $cursor = null;
      $page = 1;
      do {
        $endpoint = '/catalog/list?types=MODIFIER_LIST';
        if ($cursor) {
          $endpoint .= '&cursor=' . urlencode($cursor);
        }

        $modifiersResponse = $square->square_api_request($endpoint);

        if (isset($modifiersResponse['success']) && $modifiersResponse['success'] === true) {
          if (isset($modifiersResponse['data']['objects'])) {
            $page_modifiers = $modifiersResponse['data']['objects'];
            $modifiers = array_merge($modifiers, $page_modifiers);

            \Pixeldev\SquareWooSync\Logger\DebugLogger::log('MODIFIERS', 'Fetched modifier lists page from Square', [
              'page' => $page,
              'count_this_page' => count($page_modifiers),
              'cumulative_count' => count($modifiers),
              'has_more' => isset($modifiersResponse['data']['cursor'])
            ], 'info');
          }

          // Get cursor for next page
          $cursor = $modifiersResponse['data']['cursor'] ?? null;
          $page++;
        } else {
          \Pixeldev\SquareWooSync\Logger\DebugLogger::log('MODIFIERS', 'Failed to fetch modifier lists from Square API', [
            'page' => $page,
            'response' => $modifiersResponse
          ], 'error');
          break;
        }
      } while ($cursor); // Continue while there's a cursor (more pages)

      if (!empty($modifiers)) {
        \Pixeldev\SquareWooSync\Logger\DebugLogger::log('MODIFIERS', 'Completed fetching all modifier lists', [
          'total_count' => count($modifiers),
          'total_pages' => $page - 1,
          'all_modifier_list_ids' => array_map(fn($m) => $m['id'] ?? 'unknown', $modifiers)
        ], 'info');
      } else {
        \Pixeldev\SquareWooSync\Logger\DebugLogger::log('MODIFIERS', 'No modifier lists found in API response', [], 'warning');
      }
    } else {
      \Pixeldev\SquareWooSync\Logger\DebugLogger::log('MODIFIERS', 'Modifier import is disabled', [
        'data_to_import' => $data_to_import
      ], 'info');
    }

    // Pre-fetch Square TAX catalog objects so we can resolve item tax_ids to actual rates.
    // This enables accurate WooCommerce tax class mapping (e.g., 20% VAT → standard, 0% → zero-rate).
    $tax_objects = [];
    if (isset($data_to_import['tax_status']) && $data_to_import['tax_status'] === true) {
      $squareInventoryForTax = new SquareInventory();
      $tax_objects = $squareInventoryForTax->fetch_square_tax_objects();

      if (!empty($tax_objects)) {
        \Pixeldev\SquareWooSync\Logger\DebugLogger::log('TAX', 'Pre-fetched Square tax objects for rate resolution', [
          'total_count' => count($tax_objects),
          'taxes' => array_map(fn($t) => $t['name'] . ' (' . $t['percentage'] . '%)', $tax_objects),
        ], 'info');
      }

    }

    // Pre-fetch full Square category catalog for hierarchy resolution.
    // Products only include their leaf category with a parent_id reference.
    // Intermediate categories (e.g., "Pantry" between "Food & Drink" and "Breads & Wraps")
    // are never in product data. We fetch the complete catalog so we can walk up the
    // parent chain and enrich each product's categories with the full ancestor path.
    // Skip if "Preserve WooCommerce category hierarchy" is enabled — in that mode
    // we only assign/create categories by name without touching hierarchy.
    $category_catalog = [];
    $settings = get_option('square-woo-sync_settings', []);
    $preserve_woo_hierarchy = !empty($settings['preserveWooCategoryHierarchy']);

    if (isset($data_to_import['categories']) && $data_to_import['categories'] === true && !$preserve_woo_hierarchy) {
      $squareInventory = new SquareInventory();
      $all_categories = $squareInventory->get_all_square_categories();
      if (is_array($all_categories) && !isset($all_categories['error'])) {
        foreach ($all_categories as $cat) {
          $category_catalog[$cat['id']] = $cat;
        }
        \Pixeldev\SquareWooSync\Logger\DebugLogger::log('CATEGORIES', 'Pre-fetched Square category catalog for hierarchy resolution', [
          'total_categories' => count($category_catalog),
        ], 'info');
      } else {
        \Pixeldev\SquareWooSync\Logger\DebugLogger::log('CATEGORIES', 'Failed to pre-fetch category catalog — hierarchy may be incomplete', [
          'error' => $all_categories['error'] ?? 'unknown',
        ], 'warning');
      }
    }

    foreach ($square_products as $square_product) {

      try {
        // Allow external developers to control product status (trash/untrash/skip/sync)
        // This filter runs BEFORE the skip filter to allow trash/untrash for products
        $create_product_temp = new CreateProduct();
        $existing_products_temp = $create_product_temp->get_product_by_square_id($square_product['id']);
        $woo_product_id = null;

        if ($existing_products_temp && !empty($existing_products_temp)) {
          $woo_product_id = $existing_products_temp[0]->get_id();
        }

        /**
         * Filter to control WooCommerce product status based on Square scheduled/bulk import.
         * Separate from webhook filter for independent control.
         *
         * @since 9.1.0
         * @param string   $action         The action to take: 'sync' (default), 'skip', 'trash', 'untrash'
         * @param array    $square_product Square product data
         * @param int|null $woo_product_id Linked WooCommerce product ID, or null if not found
         * @return string The action to take
         */
        $import_action = apply_filters('squarewoosync_import_product_action', 'sync', $square_product, $woo_product_id);
        $import_action = is_string($import_action) ? strtolower(trim($import_action)) : 'sync';

        // Handle import filter actions
        switch ($import_action) {
          case 'trash':
            if ($woo_product_id) {
              wp_trash_post($woo_product_id);
              \Pixeldev\SquareWooSync\Logger\DebugLogger::log('IMPORT', 'Product trashed by import filter', [
                'square_id' => $square_product['id'] ?? 'unknown',
                'product_name' => $square_product['item_data']['name'] ?? 'unknown',
                'woo_product_id' => $woo_product_id,
                'action' => 'trash'
              ], 'info');
            }
            $results[] = [
              'status' => 'trashed',
              'product_id' => $woo_product_id,
              'square_id' => $square_product['id'] ?? 'unknown',
              'message' => esc_html__('Product trashed by filter', 'squarewoosync')
            ];
            continue 2;

          case 'untrash':
            if ($woo_product_id && get_post_status($woo_product_id) === 'trash') {
              wp_untrash_post($woo_product_id);
              wp_update_post(['ID' => $woo_product_id, 'post_status' => 'publish']);
              \Pixeldev\SquareWooSync\Logger\DebugLogger::log('IMPORT', 'Product untrashed by import filter', [
                'square_id' => $square_product['id'] ?? 'unknown',
                'product_name' => $square_product['item_data']['name'] ?? 'unknown',
                'woo_product_id' => $woo_product_id,
                'action' => 'untrash'
              ], 'info');
            }
            // Continue to normal sync after untrashing
            break;

          case 'skip':
            $results[] = [
              'status' => 'skipped',
              'product_id' => $woo_product_id,
              'square_id' => $square_product['id'] ?? 'unknown',
              'message' => esc_html__('Product skipped by filter', 'squarewoosync')
            ];
            continue 2;

          case 'sync':
          default:
            // Continue to normal processing
            break;
        }

        // Allow external developers to skip importing specific Square products
        $skip_import = apply_filters('squarewoosync_skip_square_product_import', false, $square_product);

        if ($skip_import) {
          $results[] = [
            'status' => 'skipped',
            'product_id' => null,
            'square_id' => $square_product['id'] ?? 'unknown',
            'message' => esc_html__('Product import skipped by filter', 'squarewoosync')
          ];
          continue;
        }

        $settings = get_option('square-woo-sync_settings', []);

        if (isset($square_product['created_at'])) {
          $created_at = new \DateTime($square_product['created_at']);
          $is_recent = $created_at >= (new \DateTime())->modify('-15 minutes');

          if (!isset($settings['wooAuto']['autoWooCreation']) || $settings['wooAuto']['autoWooCreation'] === false) {
            $is_recent = false;
          }

          // Check if the main product or any variations were created recently
          if ($is_recent || (isset($square_product['item_data']['variations']) && is_array($square_product['item_data']['variations']))) {
            foreach ($square_product['item_data']['variations'] as $variation) {
              if (isset($variation['created_at'])) {
                $variation_created_at = new \DateTime($variation['created_at']);
                $variation_is_recent = $variation_created_at >= (new \DateTime())->modify('-15 minutes');

                if ($variation_is_recent) {
                  if (isset($settings['wooAuto']['autoWooCreation']) && $settings['wooAuto']['autoWooCreation'] === true) {
                    $is_recent = true; // Mark the product as recent if any variation is recent
                  }
                  break;
                }
              }
            }
          }



          if ($is_recent && isset($settings['wooAuto']['autoWooCreation']) && $settings['wooAuto']['autoWooCreation'] === true) {
            $update_only = false;

            // Set update_only based on additional conditions
            if (
              isset($square_product['item_data']['visibility']) && $square_product['item_data']['visibility'] === 'PRIVATE' &&
              isset($settings['wooAuto']['ecomOnly']) && $settings['wooAuto']['ecomOnly'] === true
            ) {
              $update_only = true;
            }
          }
        }



        $create_product = new CreateProduct();
        $existing_products = $create_product->get_product_by_square_id($square_product['id']);


        $product_variation_ids = [];
        $matching_product = null;

        if ($existing_products) {
          foreach ($existing_products as $product) {
            $variation_id = $product->get_meta('square_variation_id', true);
            if ($variation_id) {
              $product_variation_ids[$variation_id] = $product; // Store variation ID as key and product as value for easy lookup
            }
          }
        }

        if ($product_variation_ids) {
          foreach ($square_product['item_data']['variations'] as $variation) {
            if (isset($product_variation_ids[$variation['id']])) {
              $matching_product = $product_variation_ids[$variation['id']];
              break;
            }
          }
        }



        if (!$product_variation_ids && !empty($existing_products)) {
          $matching_product = $existing_products[0];
        }



        $wc_product_data = $this->map_square_product_to_woocommerce($square_product, $matching_product, $update_only, $modifiers, $category_catalog, $tax_objects);



        $product_id = $create_product->create_or_update_product($wc_product_data, $data_to_import, $update_only, $matching_product);

        // If create_or_update_product returned an error array or false, skip validation
        if (is_array($product_id) || $product_id === false) {
          $results[] = is_array($product_id) ? $product_id : [
            'status' => 'failed',
            'product_id' => null,
            'square_id' => $square_product['id'] ?? 'unknown',
            'message' => 'Product creation/update failed'
          ];
          continue;
        }

        // Validation Step: Check Essential Data Points
        $validation_details = [];
        if (!$this->is_product_valid($product_id, $validation_details)) {
          // Delete the invalid product
          wp_delete_post($product_id, true); // 'true' for force delete

          // Log detailed validation failure
          error_log(sprintf(
            'SQUAREWOOSYNC: Deleted invalid product #%d (Square ID: %s). Reason: %s. Details: %s',
            $product_id,
            $square_product['id'] ?? 'unknown',
            $validation_details['reason'] ?? 'Unknown',
            json_encode($validation_details)
          ));

          $results[] = [
            'status' => 'deleted',
            'product_id' => $product_id,
            'square_id' => $square_product['id'],
            'message' => sprintf(
              esc_html__('Deleted invalid product #%d: %s', 'squarewoosync'),
              $product_id,
              $validation_details['reason'] ?? 'Unknown reason'
            ),
            'validation_details' => $validation_details
          ];
          continue; // Skip further processing for this product
        }

        $existing_row = $wpdb->get_row($wpdb->prepare(
          "SELECT * FROM $table_name WHERE product_id = %s",
          $square_product['id']
        ), ARRAY_A);


        $decoded_data = [];

        if (isset($existing_row['product_data'])) {
          $decoded_data = json_decode($existing_row['product_data'], true);
        }


        if (!is_array($product_id)) {
          $product = wc_get_product($product_id);
          if ($product) {
            $name = $product->get_name();
            $result_entry = [
              'status' => 'success',
              'product_id' => $product_id,
              'square_id' => $square_product['id'],
              'message' => esc_html__('Successfully synced: ', 'squarewoosync') . esc_html($name) . esc_html__(' from Square to Woo', 'squarewoosync')
            ];

            // Initialize the variations array
            $variation_ids = [];

            // Check if the product is a variable product and handle its variations
            if ($product->is_type('variable')) {
              $variations = $product->get_children();
              foreach ($variations as $variation_id) {
                $variation_square_product_id = get_post_meta($variation_id, 'square_product_id', true);
                if ($variation_square_product_id) {
                  $variation_ids[] = ['variation_id' => $variation_id, 'square_product_id' => $variation_square_product_id];

                  if (isset($decoded_data['item_data'])) {
                    foreach ($decoded_data['item_data']['variations'] as &$variation) {
                      if ($variation['id'] === $variation_square_product_id) {
                        $variation['imported'] = true; // Set imported to true for the current variation
                        $variation['woocommerce_product_id'] = $variation_id; // Optionally, add the WooCommerce variation ID
                      }
                    }
                  }

                  unset($variation); // Break the reference with the last element
                }
              }
            }

            // Check if the product is a simple product and has the square_variation_id meta data
            if ($product->is_type('simple')) {
              $square_variation_id = get_post_meta($product->get_id(), 'square_variation_id', true);
              if ($square_variation_id) {
                $variation_ids[] = ['variation_id' => $product->get_id(), 'square_product_id' => $square_variation_id];
              }

              if (isset($decoded_data['item_data']['variations'])) {
                foreach ($decoded_data['item_data']['variations'] as &$variation) {
                  if ($variation['id'] === $square_variation_id) {
                    $variation['imported'] = true;
                    $variation['woocommerce_product_id'] = $product->get_id();
                  }
                }
              }
              unset($variation); // Break the reference with the last element
            }

            // Add variations to the result entry if there are any
            if (!empty($variation_ids)) {
              $result_entry['variations'] = $variation_ids;
            }

            $results[] = $result_entry;

            // Set the imported status and WooCommerce product ID
            $decoded_data['imported'] = true;
            $decoded_data['woocommerce_product_id'] = $product_id;

            // Serialize the updated data
            if (isset($existing_row['product_data'])) {
              $updated_data_serialized = json_encode($decoded_data);

              // Update the existing row in the database
              $update_result = $wpdb->update(
                $table_name,
                array(
                  'product_data' => $updated_data_serialized
                ),
                array('product_id' => $square_product['id']),
                array('%s'),
                array('%s')
              );

              // Log the result of the update operation
              if ($update_result === false) {
                error_log('Failed to update row for product_id: ' . $square_product['id']);
              }
            }
          }
        } else {
          $results[] = $product_id;
        }
      } catch (\Exception $e) {
        error_log('Error importing product: ' . $e->getMessage());
        $results[] = ['status' => 'failure', 'product_id' => null, 'message' => 'Exception occurred: ' . $e->getMessage()];
      }
    }

    return $results;
  }


  /**
   * Validate the WooCommerce product to ensure it has essential data.
   *
   * @param int $product_id The ID of the WooCommerce product.
   * @param array &$validation_details Reference to store validation failure details for logging.
   * @return bool True if valid, False otherwise.
   */
  private function is_product_valid($product_id, &$validation_details = [])
  {
    $product = wc_get_product($product_id);

    if (!$product) {
      $validation_details = [
        'reason' => 'Product object not found',
        'product_id' => $product_id
      ];
      return false;
    }

    // Check Title
    $title = $product->get_name();
    if (strtolower($title) === 'product') {
      $validation_details = [
        'reason' => 'Product has generic title "Product"',
        'product_id' => $product_id,
        'product_name' => $title
      ];
      return false;
    }

    // Initialize a flag to track if at least one data point is set
    $has_essential_data = false;
    $checked_fields = [];

    // Check Title is not empty
    if (!empty($title)) {
      $has_essential_data = true;
      $checked_fields['title'] = 'present';
    } else {
      $checked_fields['title'] = 'empty';
    }

    // Check Price
    $price = $product->get_price();
    if (!empty($price)) {
      $has_essential_data = true;
      $checked_fields['price'] = $price;
    } else {
      $checked_fields['price'] = 'empty';
    }

    // Check Stock Status
    if ($product->managing_stock()) {
      $stock_quantity = $product->get_stock_quantity();
      if (!is_null($stock_quantity)) { // Allow stock quantity to be zero but not null
        $has_essential_data = true;
        $checked_fields['stock'] = $stock_quantity;
      } else {
        $checked_fields['stock'] = 'null (managing stock)';
      }
    } else {
      // If not managing stock, consider it as having essential data
      $has_essential_data = true;
      $checked_fields['stock'] = 'not managing stock';
    }

    // Check Image
    $image_id = $product->get_image_id();
    if (!empty($image_id)) {
      $has_essential_data = true;
      $checked_fields['image'] = 'present (ID: ' . $image_id . ')';
    } else {
      $checked_fields['image'] = 'empty';
    }

    // Check Description
    $description = $product->get_description();
    if (!empty($description)) {
      $has_essential_data = true;
      $checked_fields['description'] = 'present (' . strlen($description) . ' chars)';
    } else {
      $checked_fields['description'] = 'empty';
    }

    // Check Category
    $categories = wp_get_post_terms($product_id, 'product_cat');
    if (!empty($categories) && !is_wp_error($categories)) {
      $has_essential_data = true;
      $checked_fields['categories'] = count($categories) . ' categories';
    } else {
      $checked_fields['categories'] = is_wp_error($categories) ? 'error' : 'empty';
    }

    // If no essential data points are set, the product is invalid
    if (!$has_essential_data) {
      $validation_details = [
        'reason' => 'No essential data found - product has no title, price, stock, image, description, or categories',
        'product_id' => $product_id,
        'product_name' => $title ?: 'No name',
        'checked_fields' => $checked_fields
      ];
      return false;
    }

    // If title is not 'Product' and at least one data point is set, the product is valid
    return true;
  }

    /**
   * Decode a string only if it looks URL-encoded.
   *
   * @param string|null $text
   * @return string|null
   */
  private function decode_if_encoded(?string $text): ?string
  {
    if ($text === null) {
        return null;
    }

    // Quick heuristic: at least one “%HH” pattern
    return preg_match('/%[0-9A-Fa-f]{2}/', $text)
        ? urldecode($text)
        : $text;
  }

  /**
   * Maps a Square product to a WooCommerce product format.
   *
   * @param array  $square_product  The Square product to map.
   * @param object $existing_product An existing WC Product object if any.
   * @param bool   $update_only     Whether we are update-only mode or can create new products.
   * @param array  $modifiers       The array of all Square modifier_list objects (optional).
   *
   * @return array The WooCommerce product data.
   */
  public function map_square_product_to_woocommerce($square_product, $existing_product, $update_only, $modifiers = [], $category_catalog = [], $tax_objects = [])
  {
    $wc_product_data = [];

    $zero_decimal_currencies = [
      'BIF',
      'CLP',
      'DJF',
      'GNF',
      'JPY',
      'KMF',
      'KRW',
      'MGA',
      'PYG',
      'RWF',
      'UGX',
      'VND',
      'VUV',
      'XAF',
      'XOF',
      'XPF'
    ];

    // Calculate actual available locations based on Square's logic
    // If present_at_all_locations = true, product is at ALL locations except absent_at_location_ids
    // If present_at_all_locations = false, product is ONLY at present_at_location_ids
    $present_at_all = $square_product['present_at_all_locations'] ?? false;
    $present_at_ids = $square_product['present_at_location_ids'] ?? [];
    $absent_at_ids = $square_product['absent_at_location_ids'] ?? [];

    if ($present_at_all) {
      // Product is at ALL locations, store special flag
      $wc_product_data['locations'] = ['*']; // Special marker for "all locations"
      $wc_product_data['absent_locations'] = $absent_at_ids;
    } else {
      // Product is only at specific locations
      $wc_product_data['locations'] = $present_at_ids;
      $wc_product_data['absent_locations'] = [];
    }

    // Per-location stock breakdown (summed across variations). Attached by
    // SquareInventory::enhance_product(); persisted so the WooCommerce product
    // editor can show stock per location instead of just the combined total.
    $wc_product_data['inventory_counts'] = $square_product['inventory_counts'] ?? [];


    // Proceed with the existing product data

    // Map basic product details from Square to WooCommerce
    $wc_product_data['name'] = apply_filters('squarewoosync_product_name', $square_product['item_data']['name'], $square_product);
    $wc_product_data['custom_attribute_values'] = $square_product['custom_attribute_values'] ?? [];
    $wc_product_data['description'] = $square_product['item_data']['description'] ?? '';
    $wc_product_data['is_taxable'] = $square_product['item_data']['is_taxable'] ?? true;
    $wc_product_data['tax_ids'] = $square_product['item_data']['tax_ids'] ?? [];

    // Resolve tax_ids to actual Square tax rates for accurate WooCommerce tax class mapping
    $wc_product_data['resolved_tax_rates'] = [];
    if (!empty($wc_product_data['tax_ids']) && !empty($tax_objects)) {
      foreach ($wc_product_data['tax_ids'] as $tax_id) {
        if (isset($tax_objects[$tax_id])) {
          $wc_product_data['resolved_tax_rates'][] = $tax_objects[$tax_id];
        }
      }
    }

    // Handle product type and variations — always resolve to a simple product
    // backed by a single Square variation.
    $all_variations = isset($square_product['item_data']['variations']) && is_array($square_product['item_data']['variations'])
      ? $square_product['item_data']['variations']
      : [];

    $selected_variation = $all_variations[0] ?? null;

    if ($existing_product && !empty($all_variations)) {
      $square_variation_id = get_post_meta($existing_product->get_id(), 'square_variation_id', true);
      if ($square_variation_id) {
        foreach ($all_variations as $candidate_variation) {
          if (($candidate_variation['id'] ?? null) === $square_variation_id) {
            $selected_variation = $candidate_variation;
            break;
          }
        }
      }
    }

    $wc_product_data['type'] = 'simple';

    if ($selected_variation) {
      $wc_product_data['variation_id'] = $selected_variation['id'];
      $square_product['item_data']['variations'] = [$selected_variation];
    }

    if ($existing_product) {

      $square_variation_id = get_post_meta($existing_product->get_id(), 'square_variation_id', true);
      if ($square_variation_id) {
        // Iterate through the variations to find the matching square_variation_id
        foreach ($square_product['item_data']['variations'] as $variation) {
          if ($variation['id'] === $square_variation_id) {
            $wc_product_data['sku'] = $variation['item_variation_data']['sku'];
            $wc_product_data['upc'] = isset($variation['item_variation_data']['upc']) ? $variation['item_variation_data']['upc'] : '';
            $inv_count = $variation['inventory_count'] ?? null;
            $wc_product_data['stock'] = ($inv_count !== null && $inv_count !== 'Not Available')
              ? Helpers::convert_quantity($inv_count)
              : null;


            $resolved = $this->resolve_variation_price($variation['item_variation_data'], $zero_decimal_currencies);
            $wc_product_data['price'] = $resolved['price'];

            break;
          }
        }
      } else {
        // Use the data from the first variation if no square_variation_id is found
        $wc_product_data['sku'] = $square_product['item_data']['variations'][0]['item_variation_data']['sku'];
        $variationData = $square_product['item_data']['variations'][0]['item_variation_data'] ?? [];
        $wc_product_data['upc'] = $variationData['upc'] ?? '';

        $inv_count = $square_product['item_data']['variations'][0]['inventory_count'] ?? null;
        $wc_product_data['stock'] = ($inv_count !== null && $inv_count !== 'Not Available')
          ? Helpers::convert_quantity($inv_count)
          : null;




        $resolved = $this->resolve_variation_price($square_product['item_data']['variations'][0]['item_variation_data'], $zero_decimal_currencies);
        $wc_product_data['price'] = $resolved['price'];
      }
    }


    $wc_product_data['square_product_id'] = $square_product['id'];

    // Handle categories
    $settings = get_option('square-woo-sync_settings', []);
    $importType = $settings['importCategoryType'] ?? 'categories';
    $fallbackEnabled = !empty($settings['categoryFallback']);

    // Debug: Log category settings and raw Square data
    \Pixeldev\SquareWooSync\Logger\DebugLogger::log('CATEGORIES', 'Starting category extraction from Square product', [
      'square_product_id' => $square_product['id'],
      'product_name' => $square_product['item_data']['name'] ?? 'Unknown',
      'import_type_setting' => $importType,
      'fallback_enabled' => $fallbackEnabled,
      'raw_categories' => $square_product['item_data']['categories'] ?? 'NOT SET',
      'raw_reporting_category' => $square_product['item_data']['reporting_category'] ?? 'NOT SET',
    ], 'debug');

    // Get categories based on import type setting
    if ($importType === 'both') {
      // Merge both regular categories and reporting category
      $categories = $square_product['item_data']['categories'] ?? [];
      if (!empty($square_product['item_data']['reporting_category'])) {
        $categories[] = $square_product['item_data']['reporting_category'];
      }
      \Pixeldev\SquareWooSync\Logger\DebugLogger::log('CATEGORIES', 'Using "both" import type', [
        'merged_categories_count' => count($categories),
      ], 'debug');
    } elseif ($importType === 'reporting') {
      $categories = !empty($square_product['item_data']['reporting_category'])
        ? [$square_product['item_data']['reporting_category']]
        : [];
      \Pixeldev\SquareWooSync\Logger\DebugLogger::log('CATEGORIES', 'Using "reporting" import type', [
        'reporting_category_found' => !empty($square_product['item_data']['reporting_category']),
      ], 'debug');
    } else {
      $categories = $square_product['item_data']['categories'] ?? [];
      \Pixeldev\SquareWooSync\Logger\DebugLogger::log('CATEGORIES', 'Using "categories" (default) import type', [
        'categories_count' => count($categories),
      ], 'debug');
    }

    // Fallback to opposite type if empty and fallback is enabled (not applicable for 'both')
    if (empty($categories) && $fallbackEnabled && $importType !== 'both') {
      \Pixeldev\SquareWooSync\Logger\DebugLogger::log('CATEGORIES', 'Categories empty, attempting fallback', [
        'original_import_type' => $importType,
      ], 'warning');
      if ($importType === 'reporting') {
        $categories = $square_product['item_data']['categories'] ?? [];
      } else {
        $categories = !empty($square_product['item_data']['reporting_category'])
          ? [$square_product['item_data']['reporting_category']]
          : [];
      }
      \Pixeldev\SquareWooSync\Logger\DebugLogger::log('CATEGORIES', 'After fallback', [
        'categories_count' => count($categories),
      ], 'debug');
    }

    // Debug: Log final categories being passed to WooCommerce
    \Pixeldev\SquareWooSync\Logger\DebugLogger::log('CATEGORIES', 'Final categories extracted for WooCommerce', [
      'square_product_id' => $square_product['id'],
      'product_name' => $square_product['item_data']['name'] ?? 'Unknown',
      'categories_count' => count($categories),
      'categories_data' => $categories,
    ], 'info');

    $wc_product_data['categories'] = $categories;

    // Enrich categories with full ancestor chain from the pre-fetched catalog.
    // This ensures intermediate categories (e.g., "Pantry" between "Food & Drink"
    // and "Breads & Wraps") are included downstream.
    if (!empty($category_catalog) && !empty($categories)) {
      $enriched = [];
      $seen_ids = [];

      // Resolve any leaf categories that arrived without a name (Square's
      // /catalog/list response only includes {id, ordinal}; nameless entries
      // get silently dropped downstream).
      foreach ($categories as &$cat) {
        if (empty($cat['name']) && !empty($cat['id']) && isset($category_catalog[$cat['id']])) {
          $cat['name'] = $category_catalog[$cat['id']]['name'] ?? $cat['name'] ?? '';
          if (!isset($cat['parent_id'])) {
            $cat['parent_id'] = $category_catalog[$cat['id']]['parent_id'] ?? false;
          }
        }
      }
      unset($cat);

      // Collect IDs already in the product's categories
      foreach ($categories as $cat) {
        if (!empty($cat['id'])) {
          $seen_ids[$cat['id']] = true;
        }
        $enriched[] = $cat;
      }

      // Walk up the parent chain for each category, adding missing ancestors
      foreach ($categories as $cat) {
        $current_parent_id = $cat['parent_id'] ?? false;
        while ($current_parent_id && !isset($seen_ids[$current_parent_id])) {
          if (isset($category_catalog[$current_parent_id])) {
            $parent = $category_catalog[$current_parent_id];
            $enriched[] = $parent;
            $seen_ids[$parent['id']] = true;
            $current_parent_id = $parent['parent_id'] ?? false;
          } else {
            break; // parent not in catalog
          }
        }
      }

      if (count($enriched) > count($categories)) {
        \Pixeldev\SquareWooSync\Logger\DebugLogger::log('CATEGORIES', 'Enriched categories with ancestor chain', [
          'product_name' => $square_product['item_data']['name'] ?? 'Unknown',
          'original_count' => count($categories),
          'enriched_count' => count($enriched),
          'enriched_names' => array_map(fn($c) => $c['name'] ?? 'unknown', $enriched),
        ], 'info');
      }

      $wc_product_data['categories'] = $enriched;
    }

    // Map variations if the product has variations
    $wc_product_data['variations'] = [];
    foreach ($square_product['item_data']['variations'] as $variation) {

      $resolved = $this->resolve_variation_price($variation['item_variation_data'], $zero_decimal_currencies);
      $amount = $resolved['price'];
      $currency = $resolved['currency'];

      // Re-anchor variation images by image_ids order — same MySQL-JSON
      // key-sorting issue applies to variation-level images map.
      $var_raw_images      = $variation['item_variation_data']['images'] ?? [];
      $var_image_ids_order = $variation['item_variation_data']['image_ids'] ?? [];
      $var_ordered_images  = [];
      foreach ($var_image_ids_order as $img_id) {
        if (isset($var_raw_images[$img_id])) {
          $var_ordered_images[$img_id] = $var_raw_images[$img_id];
        }
      }
      foreach ($var_raw_images as $img_id => $url) {
        if (!isset($var_ordered_images[$img_id])) {
          $var_ordered_images[$img_id] = $url;
        }
      }

      $variation_data = [
        'name' => $variation['item_variation_data']['name'] ?? '',
        'sku' => $variation['item_variation_data']['sku'] ?? '',
        'upc' => $variation['item_variation_data']['upc'] ?? '',
        'custom_attribute_values' => $variation['custom_attribute_values'] ?? [],
        'price'              => $amount,
        // Don't initialize 'attributes' key - only set it if Square provides data
        'variation_square_id' => $variation['id'],
        'currency'           => $currency,
        'stock' => (isset($variation['inventory_count']) && $variation['inventory_count'] !== 'Not Available')
          ? Helpers::convert_quantity($variation['inventory_count'])
          : null,
        // Per-location breakdown for this variation (location_id => qty), attached
        // by SquareInventory::enhance_product(). Persisted onto the WC variation.
        'inventory_counts' => $variation['inventory_counts'] ?? [],
        'measurement_unit_id' => $variation['item_variation_data']['measurement_unit_id'] ?? null,
        'image_ids' => $var_image_ids_order,
        'images' => $var_ordered_images,
        'track_inventory' => $variation['item_variation_data']['track_inventory'] ?? false,
        'location_overrides' => $variation['item_variation_data']['location_overrides'] ?? []
      ];

      // Handle attributes for variations
      if (isset($variation['item_variation_data']['item_option_values']) && !empty($variation['item_variation_data']['item_option_values'])) {
        // Square provides item_option_values - use them
        $variation_data['attributes'] = [];
        foreach ($variation['item_variation_data']['item_option_values'] as $option) {
          $variation_data['attributes'][] = [
            'name' =>  $this->decode_if_encoded($option['option_name']),
            'option' => $this->decode_if_encoded($option['option_value'])
          ];
        }
        \Pixeldev\SquareWooSync\Logger\DebugLogger::log('VARIATION_ATTRIBUTES', 'Using Square item_option_values', [
          'variation_id' => $variation['id'] ?? 'unknown',
          'variation_name' => $variation['item_variation_data']['name'] ?? 'unknown',
          'attributes' => $variation_data['attributes']
        ], 'debug');
      } else {
        // No item_option_values from Square. The fallback below invents an
        // attribute from the variation name to distinguish variations of a
        // variable product. It must ONLY apply when there are 2+ variations
        // to tell apart — a single-variation item is a plain simple product
        // and Square auto-names its lone variation "Regular" (or the merchant
        // names it after the item), so applying the fallback there produced
        // bogus "Option: Regular" / "Option: <product name>" attributes.
        $total_variation_count = is_array($square_product['item_data']['variations'] ?? null)
          ? count($square_product['item_data']['variations'])
          : 0;
        $variation_name = $variation['item_variation_data']['name'] ?? '';
        if ($total_variation_count > 1 && !empty($variation_name)) {
          $settings = get_option('square-woo-sync_settings', []);
          // Note: "Type" is a reserved term in WordPress/WooCommerce and cannot be used as attribute slug
        $fallback_attr_name = $settings['squareAuto']['fallbackAttributeName'] ?? 'Option';
          $variation_data['attributes'] = [
            ['name' => $fallback_attr_name, 'option' => $this->decode_if_encoded($variation_name)]
          ];
          \Pixeldev\SquareWooSync\Logger\DebugLogger::log('VARIATION_ATTRIBUTES', 'Using fallback attribute (no item_option_values)', [
            'variation_id' => $variation['id'] ?? 'unknown',
            'variation_name' => $variation_name,
            'fallback_attr_name' => $fallback_attr_name,
            'attributes' => $variation_data['attributes']
          ], 'debug');
        } else {
          \Pixeldev\SquareWooSync\Logger\DebugLogger::log('VARIATION_ATTRIBUTES', 'No fallback attribute set (single variation or empty name)', [
            'variation_id' => $variation['id'] ?? 'unknown',
            'variation_name' => $variation_name,
            'total_variation_count' => $total_variation_count
          ], 'debug');
        }
      }

      $wc_product_data['variations'][] = $variation_data;
    }


    // Handle image URLs.
    //
    // IMPORTANT: wp_square_inventory.product_data is a MySQL JSON column, and
    // MySQL's JSON type normalises object keys into a sorted order for
    // binary-search lookups. That sort breaks the intended order of the
    // images map — we write {ZHMN, RQKB, 4UTI} and read back
    // {4UTI, RQKB, ZHMN} (lexicographic ascending). JSON arrays survive
    // because they remain ordered. Re-anchor using image_ids (which is a
    // JSON array in storage) so the first key in the resulting map matches
    // image_ids[0] = Square's primary image.
    if (!empty($square_product['item_data']['images'])) {
      $raw_images      = $square_product['item_data']['images'];
      $image_ids_order = $square_product['item_data']['image_ids'] ?? [];
      if (!empty($image_ids_order)) {
        $ordered = [];
        foreach ($image_ids_order as $img_id) {
          if (isset($raw_images[$img_id])) {
            $ordered[$img_id] = $raw_images[$img_id];
          }
        }
        // Defensive: append any URL the cache has but image_ids doesn't list.
        foreach ($raw_images as $img_id => $url) {
          if (!isset($ordered[$img_id])) {
            $ordered[$img_id] = $url;
          }
        }
        $wc_product_data['images'] = $ordered;
      } else {
        $wc_product_data['images'] = $raw_images;
      }
    }

    // -------------------------------
    // 1) Map Square modifiers to WC
    // -------------------------------
    $wc_product_data['modifiers'] = [];

    \Pixeldev\SquareWooSync\Logger\DebugLogger::log('MODIFIERS', 'Processing product modifiers', [
      'product_id' => $square_product['id'] ?? 'unknown',
      'product_name' => $square_product['item_data']['name'] ?? 'unknown',
      'has_modifier_list_info' => !empty($square_product['item_data']['modifier_list_info']),
      'modifier_list_info_count' => !empty($square_product['item_data']['modifier_list_info']) ? count($square_product['item_data']['modifier_list_info']) : 0,
      'available_modifiers_count' => count($modifiers)
    ], 'info');

    if (!empty($square_product['item_data']['modifier_list_info']) && is_array($square_product['item_data']['modifier_list_info'])) {

      foreach ($square_product['item_data']['modifier_list_info'] as $ml_info) {
        $modifier_list_id = $ml_info['modifier_list_id'] ?? '';
        if (!$modifier_list_id) {
          continue;
        }

        \Pixeldev\SquareWooSync\Logger\DebugLogger::log('MODIFIERS', 'Searching for modifier list', [
          'modifier_list_id' => $modifier_list_id,
          'enabled' => $ml_info['enabled'] ?? true,
          'hidden_from_customer' => $ml_info['hidden_from_customer'] ?? false,
          'min_selected' => $ml_info['min_selected_modifiers'] ?? 'not set',
          'max_selected' => $ml_info['max_selected_modifiers'] ?? 'not set'
        ], 'info');

        // Build a map of modifier_overrides by modifier_id for quick lookup
        $modifier_overrides_map = [];
        if (!empty($ml_info['modifier_overrides']) && is_array($ml_info['modifier_overrides'])) {
          foreach ($ml_info['modifier_overrides'] as $override) {
            if (!empty($override['modifier_id'])) {
              $modifier_overrides_map[$override['modifier_id']] = $override;
            }
          }
        }

        // Find the matching modifier list in the $modifiers array
        $found_match = false;
        foreach ($modifiers as $modifier_list) {
          $current_id = $modifier_list['id'] ?? 'no_id';

          // Log each comparison attempt
          \Pixeldev\SquareWooSync\Logger\DebugLogger::log('MODIFIERS', 'Comparing modifier IDs in loop', [
            'searching_for' => $modifier_list_id,
            'current_modifier_id' => $current_id,
            'match' => ($current_id === $modifier_list_id)
          ], 'debug');

          if (!empty($modifier_list['id']) && $modifier_list['id'] === $modifier_list_id) {
            $found_match = true;

            // Prepare an array to hold each sub-modifier
            $sub_modifiers = [];
            if (!empty($modifier_list['modifier_list_data']['modifiers'])) {
              foreach ($modifier_list['modifier_list_data']['modifiers'] as $m) {
                // Make sure 'modifier_data' is set
                if (empty($m['modifier_data'])) {
                  continue;
                }

                // Price logic
                $sub_price   = $m['modifier_data']['price_money']['amount'] ?? 0;
                $sub_currency = $m['modifier_data']['price_money']['currency'] ?? 'USD';

                // Adjust if not zero-decimal
                if (!in_array($sub_currency, $zero_decimal_currencies, true)) {
                  $sub_price /= 100.0;
                }

                // Determine hidden_online status: check override first, then base value
                $hidden_online = $m['modifier_data']['hidden_online'] ?? false;
                if (isset($modifier_overrides_map[$m['id']])) {
                  $override = $modifier_overrides_map[$m['id']];
                  // hidden_online_override can be "YES", "NO", or "NOT_SET"
                  if (isset($override['hidden_online_override'])) {
                    if ($override['hidden_online_override'] === 'YES') {
                      $hidden_online = true;
                    } elseif ($override['hidden_online_override'] === 'NO') {
                      $hidden_online = false;
                    }
                    // If "NOT_SET", use the base value from modifier_data
                  }
                }

                $sub_modifiers[] = [
                  'id'       => $m['id'],
                  'name'     => $m['modifier_data']['name'],
                  'price'    => $sub_price,
                  'currency' => $sub_currency,
                  'location_overrides' => $m['modifier_data']['location_overrides'] ?? [],
                  'hidden_online' => $hidden_online
                ];
              }
            }

            // Build the final structure for this list
            // Square uses -1 to indicate "use default from modifier list", so we need to check for that
            $min_selected = $ml_info['min_selected_modifiers'] ?? 0;
            $min_selected_original = $min_selected;
            if ($min_selected === -1) {
              $min_selected = $modifier_list['modifier_list_data']['min_selected_modifiers'] ?? 0;
            }

            $max_selected = $ml_info['max_selected_modifiers'] ?? 0;
            $max_selected_original = $max_selected;
            if ($max_selected === -1) {
              $max_selected = $modifier_list['modifier_list_data']['max_selected_modifiers'] ?? 0;
            }

            \Pixeldev\SquareWooSync\Logger\DebugLogger::log('MODIFIERS', 'Matched modifier list - building WC data', [
              'modifier_list_id' => $modifier_list['id'],
              'name' => $modifier_list['modifier_list_data']['name'] ?? '',
              'selection_type' => $modifier_list['modifier_list_data']['selection_type'] ?? '',
              'enabled' => $ml_info['enabled'] ?? true,
              'min_selected_original' => $min_selected_original,
              'min_selected_final' => $min_selected,
              'max_selected_original' => $max_selected_original,
              'max_selected_final' => $max_selected,
              'sub_modifiers_count' => count($sub_modifiers),
              'sub_modifier_names' => array_map(function($m) { return $m['name'] ?? 'unknown'; }, $sub_modifiers)
            ], 'info');

            $wc_product_data['modifiers'][] = [
              'modifier_list_id'  => $modifier_list['id'],
              'name'              => $modifier_list['modifier_list_data']['name'] ?? '',
              'selection_type'    => $modifier_list['modifier_list_data']['selection_type'] ?? '',
              'enabled'           => $ml_info['enabled'] ?? true,
              // You can also capture min/max if needed:
              'min_selected_modifiers' => $min_selected,
              'max_selected_modifiers' => $max_selected,
              // And the array of sub-modifiers:
              'modifiers'         => $sub_modifiers,
            ];

            // Break once you match, assuming only one unique ID
            break;
          }
        }

        // Log if no match was found after searching all modifiers
        if (!$found_match) {
          \Pixeldev\SquareWooSync\Logger\DebugLogger::log('MODIFIERS', 'NO MATCH FOUND for modifier list', [
            'searching_for' => $modifier_list_id,
            'total_modifiers_searched' => count($modifiers),
            'enabled' => $ml_info['enabled'] ?? true,
            'hidden_from_customer' => $ml_info['hidden_from_customer'] ?? false
          ], 'warning');
        }
      }
    }
    // -------------------------------
    // End of Modifiers mapping
    // -------------------------------

    \Pixeldev\SquareWooSync\Logger\DebugLogger::log('MODIFIERS', 'Finished processing product modifiers', [
      'product_id' => $square_product['id'] ?? 'unknown',
      'product_name' => $square_product['item_data']['name'] ?? 'unknown',
      'total_modifier_lists_added' => count($wc_product_data['modifiers']),
      'modifier_list_names' => array_map(function($m) { return $m['name'] ?? 'unknown'; }, $wc_product_data['modifiers'])
    ], 'info');

    return $wc_product_data;
  }

  /**
   * Resolve the price for a variation, respecting location-specific overrides.
   *
   * Checks location_overrides for the configured Square location's price first,
   * then falls back to the base price_money.
   *
   * @param array $item_variation_data The raw item_variation_data from Square API
   * @param array $zero_decimal_currencies List of zero-decimal currency codes
   * @return array{price: float|int, currency: string} The resolved price (already converted from smallest unit) and currency code
   */
  private function resolve_variation_price(array $item_variation_data, array $zero_decimal_currencies): array
  {
    $settings = get_option('square-woo-sync_settings', []);
    $location = $settings['location'] ?? null;
    $location_overrides = $item_variation_data['location_overrides'] ?? [];

    // Check for location-specific price override
    if ($location && !empty($location_overrides) && is_array($location_overrides)) {
      foreach ($location_overrides as $override) {
        if (!is_array($override)) {
          continue;
        }
        if (($override['location_id'] ?? null) === $location) {
          $pricing_type = $override['pricing_type'] ?? null;
          $override_price = $override['price_money'] ?? null;
          if ($pricing_type !== 'VARIABLE_PRICING' && is_array($override_price) && isset($override_price['amount'])) {
            $amount = $override_price['amount'];
            $currency = $override_price['currency'] ?? 'USD';
            $price = in_array($currency, $zero_decimal_currencies, true) ? $amount : $amount / 100;
            return ['price' => $price, 'currency' => $currency];
          }
          break;
        }
      }
    }

    // Fallback to base price_money
    $base_price = $item_variation_data['price_money'] ?? null;
    if (is_array($base_price) && isset($base_price['amount'])) {
      $amount = $base_price['amount'];
      $currency = $base_price['currency'] ?? 'USD';
      $price = in_array($currency, $zero_decimal_currencies, true) ? $amount : $amount / 100;
      return ['price' => $price, 'currency' => $currency];
    }

    return ['price' => 0, 'currency' => 'USD'];
  }

  /**
   * Action Scheduler callback for processing one chunk of product items.
   *
   * @param array $productItems  Each item is [ 'parent_id'=>'...', 'selected_variations'=>[...] ]
   * @param array $dataToImport  The data to import (like [ 'title'=>true, 'price'=>true, ... ])
   * @param int   $chunkIndex    The chunk index (optional).
   */
  public function handle_import_cron($productItems, $dataToImport, $chunkIndex = 0)
  {
    $settings = get_option('square-woo-sync_settings', []);
    $inv = $settings['inventory'] ?? [];

    // If import was canceled or never started, skip
    if (empty($inv['isImporting']) || $inv['isImporting'] === false) {
      return [];
    }

    // If we want to ensure each chunk only runs once, track processedChunks
    if (!isset($inv['importProgress']['processedChunks'])) {
      $inv['importProgress']['processedChunks'] = [];
    }
    if (in_array($chunkIndex, $inv['importProgress']['processedChunks'], true)) {
      // This chunk was already processed => skip to avoid duplicates
      return [];
    }

    // De-duplicate any repeated parent_id within the same chunk
    $unique = [];
    foreach ($productItems as $item) {
      $unique[$item['parent_id']] = $item;
    }
    $productItems = array_values($unique);

    // Refresh wp_square_inventory rows for this chunk from Square BEFORE
    // reading the cache. Without this, a manual resync trusts whatever
    // catalog data was cached at the last full fetch. Refreshing per-chunk
    // makes the resync button self-healing.
    $parent_ids = array_values(array_filter(array_column($productItems, 'parent_id')));
    if (!empty($parent_ids)) {
      try {
        $this->refresh_catalog_cache_for_products($parent_ids);
      } catch (\Throwable $e) {
        // If the refresh hits a network/parse issue, fall through to the
        // existing stale-cache behaviour rather than failing the chunk.
        error_log('SquareWooSync: refresh_catalog_cache_for_products failed — '
          . $e->getMessage()
          . ' (continuing with cached data)');
      }
    }

    // Reconstruct the full product data from DB
    $reconstructed = $this->reconstruct_chunk_products($productItems);

    // If nothing could be reconstructed => record an error
    if (empty($reconstructed)) {
      $this->record_import_error($settings, 'No products could be reconstructed for this chunk.');
      return [];
    }

    // Attempt the actual import using import_products (unchanged)
    try {
      $result = $this->import_products($reconstructed, $dataToImport);
    } catch (\Exception $e) {
      $this->record_import_error($settings, 'Chunk import exception: ' . $e->getMessage());
      return [];
    }

    // If we didn't get an array => record an error
    if (! is_array($result)) {
      $this->record_import_error($settings, 'import_products() did not return an array.');
      return [];
    }

    // Update the master results (the "progress" array)
    if (!isset($inv['importProgress']) || !is_array($inv['importProgress'])) {
      $inv['importProgress'] = [];
    }
    if (!isset($inv['importProgress']['results']) || !is_array($inv['importProgress']['results'])) {
      $inv['importProgress']['results'] = [];
    }

    // Append the results from import_products
    foreach ($result as $row) {
      $inv['importProgress']['results'][] = $row;
    }

    // NOTE: The ProductImportJob already updates the 'processed' count in its updateProgress() method,
    // so we don't increment it here to avoid double-counting.
    // We only mark this chunkIndex as processed to avoid re-running
    $inv['importProgress']['processedChunks'][] = $chunkIndex;

    // Check if we've processed everything
    if ($inv['importProgress']['processed'] >= $inv['importProgress']['total']) {
      $inv['isImporting'] = false;
      $inv['importProgress']['finished'] = true;
      $inv['importProgress']['finished_at'] = current_time('mysql');
    }

    // Save the updated progress
    $settings['inventory'] = $inv;
    update_option('square-woo-sync_settings', $settings);
    
    // Return the results so ProductImportJob can count them
    return $result;
  }


  /**
   * Pull the latest catalog data for the given Square product IDs and patch
   * the cached rows in wp_square_inventory with the fresh image_ids order
   * and image URL map. Other cached fields (inventory counts, enriched
   * category names, etc.) are preserved.
   *
   * This is what makes a manual resync actually pick up image reorders
   * (or any other catalog field change) without requiring a full
   * "Fetch products from Square" run first.
   *
   * Silent on Square API failure: the existing cache row remains in place
   * so the import can still proceed with stale-but-functional data.
   */
  private function refresh_catalog_cache_for_products(array $parent_ids): void
  {
    if (empty($parent_ids)) {
      return;
    }

    $inventory = new SquareInventory();
    $fresh = $inventory->fetch_square_items_batch($parent_ids);
    if (empty($fresh)) {
      return;
    }

    // Collect every image_id (product-level + variation-level) so we can
    // resolve URLs in a single batch call.
    $image_ids = [];
    foreach ($fresh as $product) {
      if (!empty($product['item_data']['image_ids'])) {
        $image_ids = array_merge($image_ids, $product['item_data']['image_ids']);
      }
      if (!empty($product['item_data']['variations'])) {
        foreach ($product['item_data']['variations'] as $variation) {
          if (!empty($variation['item_variation_data']['image_ids'])) {
            $image_ids = array_merge($image_ids, $variation['item_variation_data']['image_ids']);
          }
        }
      }
    }
    $image_urls = !empty($image_ids)
      ? $inventory->fetch_square_image_urls(array_values(array_unique($image_ids)))
      : [];

    // Build the images map in image_ids order so the importer sees Square's
    // current primary image as the first entry.
    foreach ($fresh as &$product) {
      if (!empty($product['item_data']['image_ids'])) {
        $product['item_data']['images'] = [];
        foreach ($product['item_data']['image_ids'] as $img_id) {
          if (isset($image_urls[$img_id])) {
            $product['item_data']['images'][$img_id] = $image_urls[$img_id];
          }
        }
      }
      if (!empty($product['item_data']['variations'])) {
        foreach ($product['item_data']['variations'] as &$variation) {
          if (!empty($variation['item_variation_data']['image_ids'])) {
            $variation['item_variation_data']['images'] = [];
            foreach ($variation['item_variation_data']['image_ids'] as $img_id) {
              if (isset($image_urls[$img_id])) {
                $variation['item_variation_data']['images'][$img_id] = $image_urls[$img_id];
              }
            }
          }
        }
        unset($variation);
      }
    }
    unset($product);

    // Patch the existing cache rows. Merge fresh image fields into the
    // existing cached payload so prior enrichment (inventory counts,
    // category names, etc.) survives.
    global $wpdb;
    $table = $wpdb->prefix . 'square_inventory';

    foreach ($fresh as $product) {
      if (empty($product['id'])) {
        continue;
      }

      $existing_row = $wpdb->get_var($wpdb->prepare(
        "SELECT product_data FROM {$table} WHERE product_id = %s",
        $product['id']
      ));

      $merged = $product;
      if ($existing_row) {
        $existing = json_decode($existing_row, true);
        if (is_array($existing)) {
          $merged = $existing;
          // Overwrite the catalog-derived fields that may have changed in Square.
          $merged['item_data']['image_ids'] = $product['item_data']['image_ids'] ?? [];
          $merged['item_data']['images']    = $product['item_data']['images']    ?? [];
          if (!empty($product['item_data']['variations'])) {
            // Patch variations by id so we don't lose enrichment on variations
            // that weren't returned (shouldn't happen, but defensive).
            $fresh_by_id = [];
            foreach ($product['item_data']['variations'] as $v) {
              if (!empty($v['id'])) {
                $fresh_by_id[$v['id']] = $v;
              }
            }
            if (!empty($merged['item_data']['variations']) && is_array($merged['item_data']['variations'])) {
              foreach ($merged['item_data']['variations'] as &$existing_v) {
                $id = $existing_v['id'] ?? null;
                if ($id && isset($fresh_by_id[$id])) {
                  $existing_v['item_variation_data']['image_ids'] = $fresh_by_id[$id]['item_variation_data']['image_ids'] ?? [];
                  $existing_v['item_variation_data']['images']    = $fresh_by_id[$id]['item_variation_data']['images']    ?? [];
                }
              }
              unset($existing_v);
            }
          }
        }
      }

      $wpdb->replace(
        $table,
        [
          'product_id'   => $product['id'],
          'product_data' => wp_json_encode($merged),
        ],
        ['%s', '%s']
      );
    }
  }

  /**
   * Reconstructs product data from DB using minimal data: [ 'parent_id'=>'...', 'selected_variations'=>[] ].
   */
  public function reconstruct_chunk_products(array $productItems): array
  {
    global $wpdb;
    $table_name = $wpdb->prefix . 'square_inventory';

    $fullList = [];

    foreach ($productItems as $item) {
      $parentId = $item['parent_id'] ?? '';
      if (!$parentId) {
        continue;
      }

      // 1) Fetch the product_data JSON from DB
      $row = $wpdb->get_row(
        $wpdb->prepare("SELECT product_data FROM {$table_name} WHERE product_id = %s", $parentId),
        ARRAY_A
      );
      if (!$row) {
        continue;
      }

      // 2) Decode JSON
      $decoded = json_decode($row['product_data'], true);
      if (!$decoded || json_last_error() !== JSON_ERROR_NONE) {
        continue;
      }

      // 3) If subRows => filter variations
      $variationIds = $item['selected_variations'] ?? [];
      if (!empty($variationIds) && !empty($decoded['item_data']['variations'])) {
        $decoded['item_data']['variations'] = array_values(array_filter(
          $decoded['item_data']['variations'],
          function ($var) use ($variationIds) {
            return !empty($var['id']) && in_array($var['id'], $variationIds, true);
          }
        ));
      }

      $fullList[] = $decoded;
    }

    return $fullList;
  }

  /**
   * Called when an error occurs during chunk processing (e.g. empty result, exception).
   * This updates plugin settings, sets isImporting=false, records the error, and finishes the import.
   */
  public function record_import_error(array $allSettings, string $errorMsg): void
  {
    $inv = $allSettings['inventory'] ?? [];

    $inv['isImporting'] = false;
    if (!isset($inv['importProgress']) || !is_array($inv['importProgress'])) {
      $inv['importProgress'] = [];
    }
    $inv['importProgress']['finished'] = true;
    $inv['importProgress']['finished_at'] = current_time('mysql');
    $inv['importProgress']['error'] = $errorMsg;

    if (!isset($inv['importProgress']['results']) || !is_array($inv['importProgress']['results'])) {
      $inv['importProgress']['results'] = [];
    }
    $inv['importProgress']['results'][] = [
      'status'  => 'failed',
      'message' => $errorMsg,
    ];

    $allSettings['inventory'] = $inv;
    update_option('square-woo-sync_settings', $allSettings);
  }

}
