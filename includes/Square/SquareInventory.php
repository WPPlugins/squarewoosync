<?php

namespace Pixeldev\SquareWooSync\Square;

use Pixeldev\SquareWooSync\Common\Helpers;

if (!defined('ABSPATH')) {
  exit; // Exit if accessed directly
}

/**
 * Handles Square inventory management.
 */
class SquareInventory extends SquareHelper
{

  /**
   * Constructor.
   */
  public function __construct()
  {
    // Initialize parent first (parent constructor already sets access_token)
    parent::__construct();
  }

  /**
   * Retrieve inventory in batches and call a callback for each batch.
   *
   * @param callable $callback Function to call for each batch of products.
   *                           Callback signature: function($chunk, $current_cursor)
   * @param string|null $starting_cursor Optional cursor to resume from previous run
   */
  public function retrieve_inventory_in_batches(callable $callback, $starting_cursor = null)
  {
    try {

      $settings = get_option('square-woo-sync_settings', []);
      $specific_categories = $settings['specificCategories'] ?? [];

      // Log category filter status
      if (!empty($specific_categories)) {
        error_log("[SquareWooSync] SquareInventory: Category filter active - " . count($specific_categories) . " categories: " . implode(', ', array_slice($specific_categories, 0, 5)) . (count($specific_categories) > 5 ? '...' : ''));
      } else {
        error_log("[SquareWooSync] SquareInventory: No category filter configured - will fetch ALL products");
      }

      // Fetch item options, option values, categories up front if you want,
      // as you already do. (These calls can remain the same.)
      $item_options = $this->fetch_square_item_options();
      $item_option_values = $this->fetch_square_item_option_values();
      $categories = $this->get_all_square_categories();

      if ($starting_cursor) {
        error_log("[SquareWooSync] SquareInventory: Resuming from provided cursor");
      }

      $cursor = $starting_cursor; // Start from provided cursor or null
      $previous_cursor = null;
      $iteration_count = 0;
      $max_iterations = 200; // Safety limit to prevent infinite loops
      $seen_product_ids = [];

      do {
        $iteration_count++;

        // Safety check: prevent infinite loops
        if ($iteration_count > $max_iterations) {
          \Pixeldev\SquareWooSync\Logger\DebugLogger::log(
            'INVENTORY_FETCH',
            'Maximum iteration limit reached - stopping to prevent infinite loop',
            [
              'iteration_count' => $iteration_count,
              'cursor' => $cursor,
              'total_unique_products' => count($seen_product_ids)
            ],
            'error'
          );
          error_log("[SquareWooSync] SquareInventory: ✗ Maximum iteration limit ({$max_iterations}) reached - stopping");
          error_log("[SquareWooSync] SquareInventory: Retrieved " . count($seen_product_ids) . " unique products before stopping");
          break;
        }

        // Check if cursor hasn't changed (indicates same data being fetched)
        if ($cursor !== null && $cursor === $previous_cursor) {
          \Pixeldev\SquareWooSync\Logger\DebugLogger::log(
            'INVENTORY_FETCH',
            'Cursor has not changed - stopping to prevent infinite loop',
            [
              'iteration_count' => $iteration_count,
              'cursor' => $cursor,
              'total_unique_products' => count($seen_product_ids)
            ],
            'error'
          );
          error_log("[SquareWooSync] SquareInventory: ✗ Cursor not changing (iteration {$iteration_count}) - stopping");
          error_log("[SquareWooSync] SquareInventory: Retrieved " . count($seen_product_ids) . " unique products before stopping");
          break;
        }

        \Pixeldev\SquareWooSync\Logger\DebugLogger::log(
          'INVENTORY_FETCH',
          'Starting batch retrieval iteration',
          [
            'iteration' => $iteration_count,
            'cursor' => $cursor ? substr($cursor, 0, 20) . '...' : 'null',
            'total_unique_products_so_far' => count($seen_product_ids)
          ],
          'debug'
        );
        // -------------------------------------
        // 1) Prepare the search payload
        // -------------------------------------
        $searchBody = [
          'limit' => 50, // Reduced to 50 to avoid timeout with slower API calls
        ];

        // If we have a cursor, include it
        if (!empty($cursor)) {
          $searchBody['cursor'] = $cursor;
        }

        // -------------------------------------
        // 2) Optional Filters!
        // -------------------------------------
        if (!empty($specific_categories)) {
          $searchBody['category_ids'] = $specific_categories;
        }

        // Log searchBody on first iteration for debugging
        if ($iteration_count === 1) {
          error_log("[SquareWooSync] SquareInventory: First API call searchBody: " . json_encode($searchBody));
        }

        // -------------------------------------
        // 3) Call POST /catalog/search-catalog-items
        // -------------------------------------
        error_log("[SquareWooSync] SquareInventory: About to make API call (iteration {$iteration_count})");
        $api_start = microtime(true);

        $response = $this->square_api_request(
          '/catalog/search-catalog-items',
          'POST',
          $searchBody
        );

        $api_time = round((microtime(true) - $api_start) * 1000, 2);
        error_log("[SquareWooSync] SquareInventory: API call completed in {$api_time}ms (iteration {$iteration_count})");

        if (!$response['success']) {
          error_log('Error searching Square items: ' . $response['error']);
          break;
        }

        // The data returned from search-catalog-items looks like:
        // {
        //   "items": [...],
        //   "cursor": "abc123..."
        // }
        $data = $response['data'] ?? [];

        // -------------------------------------
        // 4) Convert raw objects to a minimal "filtered item data" array
        // -------------------------------------
        $chunk = [];
        $chunk_product_ids = [];
        $duplicate_count = 0;

        if (!empty($data['items'])) {
          foreach ($data['items'] as $item) {
            $filtered_item = $this->filter_item_data($item);
            $product_id = $filtered_item['id'] ?? null;

            if ($product_id) {
              $chunk_product_ids[] = $product_id;

              // Track if this is a duplicate
              if (isset($seen_product_ids[$product_id])) {
                $duplicate_count++;
              } else {
                $seen_product_ids[$product_id] = true;
              }
            }

            $chunk[] = $filtered_item;
          }
        }

        // Log duplicate detection
        if ($duplicate_count > 0) {
          \Pixeldev\SquareWooSync\Logger\DebugLogger::log(
            'INVENTORY_FETCH',
            'Duplicate products detected in batch',
            [
              'iteration' => $iteration_count,
              'chunk_size' => count($chunk),
              'duplicates' => $duplicate_count,
              'duplicate_percentage' => round(($duplicate_count / count($chunk)) * 100, 2)
            ],
            'warning'
          );

          // If ALL products in this chunk are duplicates, stop
          if ($duplicate_count === count($chunk)) {
            \Pixeldev\SquareWooSync\Logger\DebugLogger::log(
              'INVENTORY_FETCH',
              'All products in batch are duplicates - stopping to prevent infinite loop',
              [
                'iteration' => $iteration_count,
                'cursor' => $cursor,
                'total_unique_products' => count($seen_product_ids)
              ],
              'error'
            );
            error_log("[SquareWooSync] SquareInventory: ✗ All products in batch are duplicates (iteration {$iteration_count}) - stopping");
            error_log("[SquareWooSync] SquareInventory: Retrieved " . count($seen_product_ids) . " unique products total");
            break;
          }
        }

        // If no items, we're done
        if (empty($chunk)) {
          $filter_msg = !empty($specific_categories)
            ? " (category filter active with " . count($specific_categories) . " categories)"
            : " (no category filter)";

          \Pixeldev\SquareWooSync\Logger\DebugLogger::log(
            'INVENTORY_FETCH',
            'Empty chunk received - fetch complete' . $filter_msg,
            [
              'iteration' => $iteration_count,
              'total_unique_products' => count($seen_product_ids),
              'category_filter_active' => !empty($specific_categories),
              'category_count' => count($specific_categories)
            ],
            'info'
          );

          error_log("[SquareWooSync] SquareInventory: ✓ Empty chunk received{$filter_msg} - stopping after " . count($seen_product_ids) . " products");

          // Fix: Set isFetching to 0 (not 1) when done
          $settings = get_option('square-woo-sync_settings', []);
          if (!isset($settings['inventory'])) {
            $settings['inventory'] = [];
          }
          $settings['inventory']['isFetching'] = 0;
          update_option('square-woo-sync_settings', $settings);
          break;
        }

        // -------------------------------------
        // 5) Gather Variation & Image IDs
        // -------------------------------------
        $variation_ids = [];
        $image_ids = [];
        foreach ($chunk as $p) {
          if (!empty($p['item_data']['variations'])) {
            foreach ($p['item_data']['variations'] as $v) {
              if (!empty($v['id'])) {
                $variation_ids[] = $v['id'];
              }
              // Collect variation-level image IDs
              if (!empty($v['item_variation_data']['image_ids'])) {
                $image_ids = array_merge($image_ids, $v['item_variation_data']['image_ids']);
              }
            }
          }
          // Collect product-level image IDs
          if (!empty($p['item_data']['image_ids'])) {
            $image_ids = array_merge($image_ids, $p['item_data']['image_ids']);
          }
        }
        $variation_ids = array_filter(array_unique($variation_ids));
        $image_ids = array_filter(array_unique($image_ids));

        // -------------------------------------
        // 6) Fetch Sub-Data for Inventory + Images
        // -------------------------------------
        $inventory_counts = $this->fetch_inventory_counts($variation_ids);
        $image_urls = $this->fetch_square_image_urls($image_ids);

        // -------------------------------------
        // 7) Enhance each product in this chunk
        // -------------------------------------
        foreach ($chunk as &$prod) {
          // 7a) Attach Category names
          if (!empty($prod['item_data']['categories'])) {
            foreach ($prod['item_data']['categories'] as &$cat) {
              foreach ($categories as $category) {
                if (!empty($cat['id']) && $cat['id'] === $category['id']) {
                  $cat['name'] = $category['name'];
                  $cat['parent_id'] = $category['parent_id'];
                }
              }
            }
            unset($cat);
          }

          /* ─── 7b)  Product-level inventory ─────────────────────────────── */

          $settings = get_option('square-woo-sync_settings', []);
          $primaryLocation = $settings['location'] ?? null;                // saved location-id
          $combineAllLocationStock = $settings['squareAuto']['combineAllLocationStock'] ?? false;

          // Get locations where product is absent (should be excluded from inventory)
          $absentLocations = $prod['absent_at_location_ids'] ?? [];

          // Product-level inventory is calculated by summing variation inventory
          // Square API only returns inventory for variations (SKUs), not parent items
          $productLevelStockByLocation = [];
          $hasVariations = !empty($prod['item_data']['variations']);

          if ($hasVariations) {
            // Sum up all variation inventory for this product
            foreach ($prod['item_data']['variations'] as $variation) {
              $varId = $variation['id'] ?? null;
              if ($varId && isset($inventory_counts[$varId])) {
                $varStock = $inventory_counts[$varId];
                foreach ($varStock as $locationId => $quantity) {
                  // Skip locations where product is absent
                  if (in_array($locationId, $absentLocations)) {
                    continue;
                  }

                  if (!isset($productLevelStockByLocation[$locationId])) {
                    $productLevelStockByLocation[$locationId] = 0;
                  }
                  if (is_numeric($quantity)) {
                    $productLevelStockByLocation[$locationId] += Helpers::convert_quantity($quantity);
                  }
                }
              } else {
                // Debug: Log when variation inventory is not found
                \Pixeldev\SquareWooSync\Logger\DebugLogger::log(
                  'INVENTORY_MISSING',
                  'No inventory found for variation',
                  [
                    'product_id' => $prod['id'],
                    'product_name' => $prod['item_data']['name'] ?? 'unknown',
                    'variation_id' => $varId,
                    'variation_name' => $variation['item_variation_data']['name'] ?? 'unknown'
                  ],
                  'warning'
                );
              }
            }
          }

          $prod['inventory_counts'] = $productLevelStockByLocation;        // all locations summed

          if ($combineAllLocationStock && !empty($productLevelStockByLocation)) {
            // Combine stock from all locations
            $totalStock = 0;
            foreach ($productLevelStockByLocation as $locationStock) {
              if (is_numeric($locationStock)) {
                $totalStock += Helpers::convert_quantity($locationStock);
              }
            }
            $prod['inventory_count'] = $totalStock;
          } else if ($primaryLocation && isset($productLevelStockByLocation[$primaryLocation])) {
            // legacy single-location stock
            $prod['inventory_count'] = $productLevelStockByLocation[$primaryLocation];
          } else {
            $prod['inventory_count'] = 'Not Available';
          }

          /* ─── 7c)  Variation inventory + option values ────────────────── */

          if (!empty($prod['item_data']['variations'])) {
            foreach ($prod['item_data']['variations'] as &$variation) {

              $varId = $variation['id'] ?? null;

              if ($varId && isset($inventory_counts[$varId])) {
                $variationStock = $inventory_counts[$varId];

                // Filter out absent locations from variation inventory
                $filteredVariationStock = [];
                foreach ($variationStock as $locationId => $quantity) {
                  if (!in_array($locationId, $absentLocations)) {
                    $filteredVariationStock[$locationId] = $quantity;
                  }
                }

                $variation['inventory_counts'] = $filteredVariationStock;

                if ($combineAllLocationStock && !empty($filteredVariationStock)) {
                  // Combine stock from all locations for variation
                  $totalVarStock = 0;
                  foreach ($filteredVariationStock as $locStock) {
                    if (is_numeric($locStock)) {
                      $totalVarStock += Helpers::convert_quantity($locStock);
                    }
                  }
                  $variation['inventory_count'] = $totalVarStock;
                } else if ($primaryLocation && isset($filteredVariationStock[$primaryLocation])) {
                  $variation['inventory_count'] = $filteredVariationStock[$primaryLocation];
                } else {
                  $variation['inventory_count'] = 'Not Available';
                }
              } else {
                $variation['inventory_counts'] = [];
                $variation['inventory_count'] = 'Not Available';
              }

              /* ─── merge option_name / option_value ────────────────────── */
              if (!empty($variation['item_variation_data']['item_option_values'])) {
                foreach ($variation['item_variation_data']['item_option_values'] as &$option) {
                  $oid = $option['item_option_id'] ?? null;
                  $ovid = $option['item_option_value_id'] ?? null;

                  if ($oid && isset($item_options[$oid])) {
                    $option['option_name'] = $item_options[$oid];
                  }
                  if ($oid && $ovid && isset($item_option_values[$oid][$ovid])) {
                    $option['option_value'] = $item_option_values[$oid][$ovid];
                  }
                }
                unset($option);
              }
            }
            unset($variation);
          }
          // 7d) Map image IDs to actual URLs
          if (!empty($prod['item_data']['image_ids'])) {
            $prod['item_data']['images'] = [];
            foreach ($prod['item_data']['image_ids'] as $imgId) {
              if (isset($image_urls[$imgId])) {
                $prod['item_data']['images'][$imgId] = $image_urls[$imgId];
              }
            }
          }

          // 7e) Map variation-level image IDs to URLs
          if (!empty($prod['item_data']['variations'])) {
            foreach ($prod['item_data']['variations'] as &$variation) {
              if (!empty($variation['item_variation_data']['image_ids'])) {
                $variation['item_variation_data']['images'] = [];
                foreach ($variation['item_variation_data']['image_ids'] as $imgId) {
                  if (isset($image_urls[$imgId])) {
                    $variation['item_variation_data']['images'][$imgId] = $image_urls[$imgId];
                  }
                }
              }
            }
            unset($variation);
          }
        }
        unset($prod);

        // -------------------------------------
        // 8) Hand this chunk to the callback
        // -------------------------------------
        error_log("[SquareWooSync] SquareInventory: Calling callback with chunk of " . count($chunk) . " products (iteration {$iteration_count})");

        // Pass chunk AND current cursor to callback (cursor will be updated after this iteration)
        call_user_func($callback, $chunk, $cursor);

        error_log("[SquareWooSync] SquareInventory: Callback returned successfully (iteration {$iteration_count})");

        // -------------------------------------
        // 9) Cleanup memory and move to next page
        // -------------------------------------
        unset($chunk, $variation_ids, $image_ids, $inventory_counts, $image_urls);

        // Store the current cursor before updating
        $previous_cursor = $cursor;
        $cursor = $data['cursor'] ?? null;

        error_log("[SquareWooSync] SquareInventory: Loop iteration {$iteration_count} completed, cursor: " . ($cursor ? 'EXISTS' : 'NULL') . ", continuing: " . (!empty($cursor) ? 'YES' : 'NO'));

        // Log cursor progression
        \Pixeldev\SquareWooSync\Logger\DebugLogger::log(
          'INVENTORY_FETCH',
          'Batch iteration completed',
          [
            'iteration' => $iteration_count,
            'previous_cursor' => $previous_cursor ? substr($previous_cursor, 0, 20) . '...' : 'null',
            'next_cursor' => $cursor ? substr($cursor, 0, 20) . '...' : 'null',
            'cursor_changed' => $cursor !== $previous_cursor,
            'total_unique_products' => count($seen_product_ids),
            'has_more_pages' => !empty($cursor)
          ],
          'debug'
        );
      } while (!empty($cursor));

      // Log final completion
      error_log("[SquareWooSync] SquareInventory: ✓ Product retrieval completed - " . count($seen_product_ids) . " unique products in {$iteration_count} iterations");

      \Pixeldev\SquareWooSync\Logger\DebugLogger::log(
        'INVENTORY_FETCH',
        'Product retrieval completed successfully',
        [
          'total_iterations' => $iteration_count,
          'total_unique_products' => count($seen_product_ids)
        ],
        'info'
      );
    } catch (\Exception $e) {
      error_log('[SquareWooSync] SquareInventory: ✗ Exception during batch retrieval - ' . $e->getMessage());
      error_log('[SquareWooSync] SquareInventory: Stack trace: ' . $e->getTraceAsString());

      \Pixeldev\SquareWooSync\Logger\DebugLogger::log(
        'INVENTORY_FETCH',
        'Exception occurred during batch retrieval',
        [
          'error' => $e->getMessage(),
          'iteration_when_failed' => $iteration_count ?? 0,
          'total_unique_products_before_error' => isset($seen_product_ids) ? count($seen_product_ids) : 0,
          'trace' => $e->getTraceAsString()
        ],
        'error'
      );

      $settings = get_option('square-woo-sync_settings', []);
      if (!isset($settings['inventory'])) {
        $settings['inventory'] = [];
      }
      $settings['inventory']['isFetching'] = 0;
      update_option('square-woo-sync_settings', $settings);

      // Re-throw the exception so it can be handled by the caller
      throw $e;
    }
  }


  /**
   * Retrieves inventory from Square.
   *
   * @return array Inventory data or error message.
   */
  public function retrieve_inventory($batch_ids = null)
  {
    try {

      if (isset($batch_ids)) {
        $square_products = $this->fetch_square_items_batch($batch_ids);
      } else {
        $square_products = $this->fetch_square_items();
      }
      $item_options = $this->fetch_square_item_options();
      $item_option_values = $this->fetch_square_item_option_values();

      $variation_ids = [];
      $image_ids = [];

      $categories = $this->get_all_square_categories();

      foreach ($square_products as &$product) {
        if (isset($product['item_data']['categories'])) {
          foreach ($product['item_data']['categories'] as &$cat) { // Use & to reference the original array element
            foreach ($categories as $category) {
              if (isset($category['id']) && $category['id'] === $cat['id']) {
                $cat['name'] = $category['name'];  // This will now correctly update the original array
                $cat['parent_id'] = $category['parent_id'];
              }
            }
          }
          unset($cat);  // Unset the reference to avoid unexpected behavior later in the code
        }

        $product['inventory_count'] = 'Not Available';

        if (isset($product['item_data']['variations'])) {
          foreach ($product['item_data']['variations'] as &$variation) {
            $variation_id = $variation['id'] ?? null;
            $variation['inventory_count'] = 'Not Available';
            $variation_ids[] = $variation_id;
          }
          unset($variation);
        }

        if (isset($product['item_data']['image_ids'])) {
          foreach ($product['item_data']['image_ids'] as $id) {
            $image_ids[] = $id;
          }
        }
      }
      unset($product);

      $inventory_counts = !empty($variation_ids) ? $this->fetch_inventory_counts(array_unique($variation_ids)) : [];
      $image_urls = !empty($image_ids) ? $this->fetch_square_image_urls(array_unique($image_ids)) : [];

      foreach ($square_products as &$product) {
        $this->enhance_product($product, $inventory_counts, $item_options, $item_option_values, $image_urls);
      }
      unset($product);

      return $square_products;
    } catch (\Exception $e) {
      error_log('Error in SquareInventory::retrieve_inventory: ' . $e->getMessage());
      return ['error' => esc_html__('Failed to retrieve inventory from Square.', 'squarewoosync')];
    }
  }


  /**
   * Enhances product information with inventory counts, option labels, and image URLs.
   *
   * @param array &$product           Reference to the product array (Square-style).
   * @param array $inventory_counts   Nested inventory map: [catalog_object_id][location_id] => quantity.
   * @param array $item_options       Map of option-id => option name.
   * @param array $item_option_values Map of option-id => [value-id => value label].
   * @param array $image_urls         Map of image-id  => CDN / blob URL.
   */
  public function enhance_product(
    array &$product,
    array $inventory_counts,
    array $item_options,
    array $item_option_values,
    array $image_urls
  ) {
    /* ─── primary / legacy location ─────────────────────────────── */
    $settings = get_option('square-woo-sync_settings', []);
    $primaryLocation = $settings['location'] ?? null;               // may be null
    $combineAllLocationStock = $settings['squareAuto']['combineAllLocationStock'] ?? false;

    // Get locations where product is absent (should be excluded from inventory)
    $absentLocations = $product['absent_at_location_ids'] ?? [];

    /* ─── product-level inventory ───────────────────────────────── */
    // Product-level inventory is calculated by summing variation inventory
    // Square API only returns inventory for variations (SKUs), not parent items
    $productLevelStockByLocation = [];
    $hasVariations = isset($product['item_data']['variations']) && !empty($product['item_data']['variations']);

    if ($hasVariations) {
      // Sum up all variation inventory for this product
      foreach ($product['item_data']['variations'] as $variation) {
        $varId = $variation['id'] ?? null;
        if ($varId && isset($inventory_counts[$varId])) {
          $varStock = $inventory_counts[$varId];
          foreach ($varStock as $locationId => $quantity) {
            // Skip locations where product is absent
            if (in_array($locationId, $absentLocations)) {
              continue;
            }

            if (!isset($productLevelStockByLocation[$locationId])) {
              $productLevelStockByLocation[$locationId] = 0;
            }
            if (is_numeric($quantity)) {
              $productLevelStockByLocation[$locationId] += Helpers::convert_quantity($quantity);
            }
          }
        } else {
          // Debug: Log when variation inventory is not found
          \Pixeldev\SquareWooSync\Logger\DebugLogger::log(
            'INVENTORY_MISSING',
            'No inventory found for variation',
            [
              'product_id' => $product['id'] ?? 'unknown',
              'product_name' => $product['item_data']['name'] ?? 'unknown',
              'variation_id' => $varId,
              'variation_name' => $variation['item_variation_data']['name'] ?? 'unknown'
            ],
            'warning'
          );
        }
      }
    }

    $product['inventory_counts'] = $productLevelStockByLocation;    // full map (summed from variations)

    // Determine if product is actually present at the primary location
    $presentAtLocations = $product['present_at_location_ids'] ?? [];
    $productAtPrimary = empty($presentAtLocations)
      || ($product['present_at_all_locations'] ?? false)
      || ($primaryLocation && in_array($primaryLocation, $presentAtLocations));

    if ($combineAllLocationStock && !empty($productLevelStockByLocation)) {
      // Combine stock from all locations
      $totalStock = 0;
      foreach ($productLevelStockByLocation as $locationStock) {
        if (is_numeric($locationStock)) {
          $totalStock += Helpers::convert_quantity($locationStock);
        }
      }
      $product['inventory_count'] = $totalStock;
    } else if ($primaryLocation && $productAtPrimary && isset($productLevelStockByLocation[$primaryLocation])) {
      $product['inventory_count'] = $productLevelStockByLocation[$primaryLocation];
    } else if (!$productAtPrimary && !empty($productLevelStockByLocation)) {
      // Product not at primary location — use first available location's stock
      $product['inventory_count'] = reset($productLevelStockByLocation);
    } else {
      $product['inventory_count'] = 'Not Available';
    }

    /* ─── variation inventory + option labels ───────────────────── */
    if (isset($product['item_data']['variations'])) {
      foreach ($product['item_data']['variations'] as &$variation) {

        $variationId = $variation['id'] ?? null;
        $variationStockLocations = $inventory_counts[$variationId] ?? [];

        // Filter out absent locations from variation inventory
        $filteredVariationStock = [];
        foreach ($variationStockLocations as $locationId => $quantity) {
          if (!in_array($locationId, $absentLocations)) {
            $filteredVariationStock[$locationId] = $quantity;
          }
        }

        $variation['inventory_counts'] = $filteredVariationStock;

        if ($combineAllLocationStock && !empty($filteredVariationStock)) {
          // Combine stock from all locations for variation
          $totalVarStock = 0;
          foreach ($filteredVariationStock as $locStock) {
            if (is_numeric($locStock)) {
              $totalVarStock += Helpers::convert_quantity($locStock);
            }
          }
          $variation['inventory_count'] = $totalVarStock;
        } else if ($primaryLocation && $productAtPrimary && isset($filteredVariationStock[$primaryLocation])) {
          $variation['inventory_count'] = $filteredVariationStock[$primaryLocation];
        } else if (!$productAtPrimary && !empty($filteredVariationStock)) {
          // Product not at primary location — use first available location's stock
          $variation['inventory_count'] = reset($filteredVariationStock);
        } else {
          $variation['inventory_count'] = 'Not Available';
        }

        /* option_name / option_value pretty-printing */
        if (isset($variation['item_variation_data']['item_option_values'])) {
          foreach ($variation['item_variation_data']['item_option_values'] as &$option_value) {
            $oid = $option_value['item_option_id'] ?? null;
            $ovid = $option_value['item_option_value_id'] ?? null;

            $option_value['option_name'] = $this->decode_if_encoded(
              $item_options[$oid] ?? __('Unknown Option', 'squarewoosync')
            );

            $option_value['option_value'] = $this->decode_if_encoded(
              $item_option_values[$oid][$ovid] ?? __('Unknown Value', 'squarewoosync')
            );

            unset($option_value['item_option_id'], $option_value['item_option_value_id']);
          }
          unset($option_value);
        }
      }
      unset($variation);
    }

    /* ─── image URLs ─────────────────────────────────────────────── */
    if (isset($product['item_data']['image_ids'])) {
      $product['item_data']['images'] = [];
      foreach ($product['item_data']['image_ids'] as $image_id) {
        if (isset($image_urls[$image_id])) {
          $product['item_data']['images'][$image_id] = $image_urls[$image_id];
        }
      }
    }
  }


  /**
   * Fetches image URLs for a given set of Square image IDs.
   * IMPORTANT: Returns array in the same order as input image_ids to preserve featured image order.
   *
   * @param array $image_ids Array of image IDs in the order they should be displayed.
   * @return array Associative array of image URLs, preserving the order of input image_ids.
   */
  public function fetch_square_image_urls(array $image_ids)
  {
    $chunk_size = 500; // Adjust this value if needed.
    $fetched_urls = [];

    // First, fetch all image URLs from Square API (unordered)
    foreach (array_chunk($image_ids, $chunk_size) as $chunk) {
      $batch_request_data = ['object_ids' => $chunk];
      $response = $this->square_api_request('/catalog/batch-retrieve', 'POST', $batch_request_data);

      if ($response['success'] && isset($response['data']['objects'])) {
        foreach ($response['data']['objects'] as $object) {
          if (isset($object['image_data']['url'])) {
            $fetched_urls[$object['id']] = $object['image_data']['url'];
          }
        }
      } else {
        error_log('Error fetching Square images for a chunk: ' . ($response['error'] ?? 'Unknown error'));
      }
      unset($response);
    }

    // Re-order the results to match the input order
    // This ensures the first image in image_ids becomes the featured image
    $ordered_urls = [];
    foreach ($image_ids as $image_id) {
      if (isset($fetched_urls[$image_id])) {
        $ordered_urls[$image_id] = $fetched_urls[$image_id];
      }
    }

    return $ordered_urls;
  }

  /**
   * Fetches the URL of a specific image from Square.
   *
   * @param string $image_id The ID of the image.
   * @return string URL of the image.
   */
  public function fetch_image_url($image_id)
  {
    $image_url = '';
    $response = $this->square_api_request('/catalog/object/' . $image_id);

    if ($response['success'] && isset($response['data']['object'])) {
      if (isset($response['data']['object']['image_data']['url'])) {
        $image_url = $response['data']['object']['image_data']['url'];
      }
    } else {
      error_log('Error fetching Square image: ' . ($response['error'] ?? 'Unknown error'));
    }
    unset($response);
    return $image_url;
  }

  /**
   * Fetches Square items.
   *
   * @return array List of Square items.
   */
  private function fetch_square_items()
  {
    $cursor = null;
    $items = [];
    do {
      $response = $this->square_api_request('/catalog/list?types=ITEM&cursor=' . $cursor);
      if ($response['success']) {
        foreach ($response['data']['objects'] as $item) {
          $items[] = $this->filter_item_data($item);
        }
        $cursor = $response['data']['cursor'] ?? null;
      } else {
        error_log('Error fetching Square items: ' . $response['error']);
      }
    } while ($cursor);

    return $items;
  }

  /**
   * Retrieves Square catalog data
   *
   * @param array $square_ids Data from WooCommerce product.
   * @return array Response from the Square API.
   */
  public function fetch_square_items_batch($square_ids)
  {
    $items = [];
    $endpoint = "/catalog/batch-retrieve";
    $method = 'POST';
    $body = [
      'object_ids' => $square_ids
    ];
    $response = $this->square_api_request($endpoint, $method, $body);

    if ($response['success'] && isset($response['data']['objects'])) {
      foreach ($response['data']['objects'] as $item) {
        $items[] = $this->filter_item_data($item);
      }
    } else {
      error_log('Error fetching Square items: ' . ($response['error'] ?? 'No objects returned'));
    }
    return $items;
  }

  /**
   * Retrieves Square catalog data
   *
   * @param array $square_ids Data from WooCommerce product.
   * @return array Response from the Square API.
   */
  public function batch_retrieve($square_ids)
  {
    $endpoint = "/catalog/batch-retrieve";
    $method = 'POST';
    $body = [
      'object_ids' => $square_ids
    ];

    $response = $this->square_api_request($endpoint, $method, $body);
    return $response['data'];
  }

  /**
   * Incremental sync helper: collect the parent ITEM ids of every catalog
   * object (item or variation) modified after the given timestamp.
   *
   * Uses SearchCatalogObjects (POST /catalog/search) with `begin_time`, which
   * returns objects whose `updated_at` is strictly after the timestamp. We
   * search both ITEM and ITEM_VARIATION so that a variation-only edit (price,
   * SKU, …) is still resolved back to its parent item.
   *
   * NB: catalog `updated_at` does NOT change on stock-count movements — those
   * are picked up separately via fetch_inventory_changed_variation_ids().
   *
   * @param string $begin_time RFC 3339 timestamp (e.g. 2026-05-20T00:00:00Z).
   * @return array List of parent ITEM catalog object ids.
   * @throws \Exception When the Square API call fails (so the caller can avoid
   *                    advancing its watermark and retry the same window).
   */
  public function fetch_catalog_changed_item_ids(string $begin_time): array
  {
    $item_ids = [];
    $cursor   = null;

    do {
      $body = [
        'object_types' => ['ITEM', 'ITEM_VARIATION'],
        'begin_time'   => $begin_time,
        'limit'        => 1000,
      ];
      if ($cursor) {
        $body['cursor'] = $cursor;
      }

      $response = $this->square_api_request('/catalog/search', 'POST', $body);

      if (empty($response['success'])) {
        throw new \Exception('SearchCatalogObjects (begin_time) failed: ' . ($response['error'] ?? 'unknown error'));
      }

      foreach (($response['data']['objects'] ?? []) as $object) {
        $type = $object['type'] ?? '';
        if ($type === 'ITEM' && !empty($object['id'])) {
          $item_ids[$object['id']] = true;
        } elseif ($type === 'ITEM_VARIATION') {
          $parent = $object['item_variation_data']['item_id'] ?? null;
          if ($parent) {
            $item_ids[$parent] = true;
          }
        }
      }

      $cursor = $response['data']['cursor'] ?? null;
    } while ($cursor);

    return array_keys($item_ids);
  }

  /**
   * Incremental sync helper: collect the variation (catalog object) ids whose
   * inventory count changed after the given timestamp.
   *
   * Uses BatchRetrieveInventoryCounts with `updated_after`. Omitting
   * `catalog_object_ids` returns every changed count account-wide, paginated
   * via cursor — exactly the stock delta we want.
   *
   * @param string $updated_after RFC 3339 timestamp.
   * @return array List of changed variation catalog object ids.
   * @throws \Exception When the Square API call fails.
   */
  public function fetch_inventory_changed_variation_ids(string $updated_after): array
  {
    $variation_ids = [];
    $cursor        = null;

    $settings        = get_option('square-woo-sync_settings', []);
    $location_filter = $settings['location'] ?? null;
    $combineAll      = $settings['squareAuto']['combineAllLocationStock'] ?? false;
    $request_states  = Helpers::inventory_request_states();

    do {
      $body = [
        'updated_after' => $updated_after,
        'states'        => $request_states,
        'limit'         => 1000,
      ];
      if ($location_filter && !$combineAll) {
        $body['location_ids'] = [$location_filter];
      }
      if ($cursor) {
        $body['cursor'] = $cursor;
      }

      $response = $this->square_api_request('/inventory/counts/batch-retrieve', 'POST', $body);

      if (empty($response['success'])) {
        throw new \Exception('BatchRetrieveInventoryCounts (updated_after) failed: ' . ($response['error'] ?? 'unknown error'));
      }

      foreach (($response['data']['counts'] ?? []) as $count) {
        if (!empty($count['catalog_object_id'])) {
          $variation_ids[$count['catalog_object_id']] = true;
        }
      }

      $cursor = $response['data']['cursor'] ?? null;
    } while ($cursor);

    return array_keys($variation_ids);
  }

  /**
   * Incremental sync helper: resolve variation catalog object ids to their
   * parent ITEM ids via batch-retrieve.
   *
   * @param array $variation_ids Variation catalog object ids.
   * @return array List of distinct parent ITEM ids.
   * @throws \Exception When the Square API call fails.
   */
  public function resolve_variation_parent_item_ids(array $variation_ids): array
  {
    $item_ids = [];

    foreach (array_chunk($variation_ids, 1000) as $chunk) {
      $response = $this->square_api_request('/catalog/batch-retrieve', 'POST', ['object_ids' => $chunk]);

      if (empty($response['success'])) {
        throw new \Exception('Resolving variation parents (batch-retrieve) failed: ' . ($response['error'] ?? 'unknown error'));
      }

      foreach (($response['data']['objects'] ?? []) as $object) {
        if (($object['type'] ?? '') === 'ITEM_VARIATION') {
          $parent = $object['item_variation_data']['item_id'] ?? null;
          if ($parent) {
            $item_ids[$parent] = true;
          }
        }
      }
    }

    return array_keys($item_ids);
  }

  /**
   * Filters item data for relevant details.
   *
   * @param array $item The item data to filter.
   * @return array Filtered item data.
   */
  public function filter_item_data($item)
  {

    

    $filtered_item = [
      'id' => $item['id'] ?? null,
      'present_at_location_ids' => $item['present_at_location_ids'] ?? [],
      'present_at_all_locations' => $item['present_at_all_locations'] ?? false,
      'absent_at_location_ids' => $item['absent_at_location_ids'] ?? [],
      'custom_attribute_values' => $item['custom_attribute_values'] ?? [],
      'item_data' => [
        'categories' => $item['item_data']['categories'] ?? null,
        'name' => $item['item_data']['name'] ?? null,
        'description' => $item['item_data']['description'] ?? $item['item_data']['description_plaintext'] ?? null,
        'is_taxable' => $item['item_data']['is_taxable'] ?? true,
        'tax_ids' => $item['item_data']['tax_ids'] ?? [],
        'image_ids' => $item['item_data']['image_ids'] ?? [],
        'modifier_list_info' => $item['item_data']['modifier_list_info'] ?? [],
        // Square's real ecommerce-availability field (Retail subscription).
        // Enum: VISIBLE | HIDDEN | UNINDEXED | UNAVAILABLE. Used by the
        // "Ecom Only" inventory filter. Stored as-is (null when Square omits it).
        'ecom_visibility' => $item['item_data']['ecom_visibility'] ?? null,
        'variations' => []
      ],
      'version' => $item['version'],
      'visibility' => ($item['item_data']['visibility'] ?? '') !== 'PRIVATE',
      'is_archived' => isset($item['item_data']['is_archived']) ? $item['item_data']['is_archived'] : false
    ];

    $settings = get_option('square-woo-sync_settings', []);
    if (isset($settings['importCategoryType']) && $settings['importCategoryType'] === 'reporting') {
      $filtered_item['item_data']['categories'] = isset($item['item_data']['reporting_category'])
        ? [$item['item_data']['reporting_category']]
        : null;
    }

    foreach ($item['item_data']['variations'] as $variation) {

      $filtered_item['item_data']['variations'][] = [
        'id' => $variation['id'] ?? null,
        'custom_attribute_values' => $variation['custom_attribute_values'] ?? [],
        'item_variation_data' => [
          'item_id' => $variation['item_variation_data']['item_id'] ?? null,
          'name' => $variation['item_variation_data']['name'] ?? null,
          'sku' => $variation['item_variation_data']['sku'] ?? null,
          'upc' => $variation['item_variation_data']['upc'] ?? null,
          'weight' => $variation['item_variation_data']['weight'] ?? null,
          'price_money' => $variation['item_variation_data']['price_money'] ?? null,
          'item_option_values' => $variation['item_variation_data']['item_option_values'] ?? null,
          'track_inventory' => $variation['item_variation_data']['track_inventory'] ?? true,
          'image_ids' => $variation['item_variation_data']['image_ids'] ?? [],
          'location_overrides' => $variation['item_variation_data']['location_overrides'] ?? []
        ],
        'version' => $variation['version'],
        'visibility' => ($item['item_data']['visibility'] ?? '') !== 'PRIVATE',
      ];
    }

    return $filtered_item;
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
   * Fetches all ITEM_OPTION objects from Square.
   *
   * @return array<string,string> Associative array of option-ID ⇒ option-name.
   */
  public function fetch_square_item_options(): array
  {
    $cursor = null;
    $options = [];

    do {
      // Build the endpoint only once per iteration.
      $endpoint = '/catalog/list?types=ITEM_OPTION';
      if ($cursor) {
        $endpoint .= '&cursor=' . urlencode($cursor);
      }

      $response = $this->square_api_request($endpoint);

      if ($response['success'] && isset($response['data'])) {
        foreach ($response['data']['objects'] ?? [] as $option) {
          $id = $option['id'] ?? null;
          $name = $this->decode_if_encoded($option['item_option_data']['name'] ?? null);

          if ($id && $name) {
            $options[$id] = $name;
          }
        }

        $cursor = $response['data']['cursor'] ?? null;
      } else {
        // Log the first sign of trouble and stop paginating.
        error_log(
          '[SquareWooSync] Error fetching item options: ' .
          ($response['error'] ?? 'Unknown API error or malformed payload.')
        );
        $cursor = null;
      }
    } while ($cursor);

    return $options;
  }


  /**
   * Fetches all ITEM_OPTION_VAL objects from Square.
   *
   * @return array<string,array<string,string>> Option-ID ⇒ (Value-ID ⇒ Value-name).
   */
  public function fetch_square_item_option_values(): array
  {
    $cursor = null;
    $optionValues = [];

    do {
      $endpoint = '/catalog/list?types=ITEM_OPTION_VAL';
      if ($cursor) {
        $endpoint .= '&cursor=' . urlencode($cursor);
      }

      $response = $this->square_api_request($endpoint);

      if ($response['success'] && isset($response['data'])) {
        foreach ($response['data']['objects'] ?? [] as $valueObject) {
          $optionId = $valueObject['item_option_value_data']['item_option_id'] ?? null;
          $valueId = $valueObject['id'] ?? null;
          $valueName = $this->decode_if_encoded($valueObject['item_option_value_data']['name'] ?? null);

          if ($optionId && $valueId && $valueName !== null && $valueName !== '') {
            $optionValues[$optionId][$valueId] = $valueName;
          }
        }

        $cursor = $response['data']['cursor'] ?? null;
      } else {
        error_log(
          '[SquareWooSync] Error fetching item option values: ' .
          ($response['error'] ?? 'Unknown API error or malformed payload.')
        );
        $cursor = null;
      }
    } while ($cursor);

    return $optionValues;
  }

  /**
   * Fetches all Square TAX catalog objects and returns them keyed by ID.
   *
   * Each entry contains the tax name and percentage, used to resolve
   * item_data.tax_ids into actual rates for WooCommerce tax class mapping.
   *
   * @return array Associative array keyed by tax object ID: ['name' => string, 'percentage' => float]
   */
  public function fetch_square_tax_objects()
  {
    $taxes = [];
    $cursor = null;

    do {
      $endpoint = '/catalog/list?types=TAX';
      if ($cursor) {
        $endpoint .= '&cursor=' . urlencode($cursor);
      }

      $response = $this->square_api_request($endpoint);

      if (!empty($response['success']) && isset($response['data']['objects'])) {
        foreach ($response['data']['objects'] as $obj) {
          if (isset($obj['id'], $obj['tax_data'])) {
            $taxes[$obj['id']] = [
              'name' => $obj['tax_data']['name'] ?? '',
              'percentage' => (float) ($obj['tax_data']['percentage'] ?? 0),
            ];
          }
        }
        $cursor = $response['data']['cursor'] ?? null;
      } else {
        error_log(
          '[SquareWooSync] Error fetching tax objects: ' .
          ($response['error'] ?? 'Unknown API error or malformed payload.')
        );
        $cursor = null;
      }
    } while ($cursor);

    return $taxes;
  }

  /**
   * Fetches inventory counts for given catalog object IDs, grouped by location.
   *
   * @param array $catalog_object_ids Array of catalog object IDs.
   * @return array Associative array of inventory counts [catalog_object_id][location_id] => quantity.
   */
  public function fetch_inventory_counts($catalog_object_ids)
  {
    // Square API returns max 1000 results without pagination
    // When filtering by location, we can use larger batches since results = 1 per variation
    // Without location filter (combine all), keep smaller batches to avoid truncation
    $inventory_counts = [];
    $settings = get_option('square-woo-sync_settings', []);
    $location_filter = isset($settings['location']) ? $settings['location'] : null;
    $combineAllLocationStock = $settings['squareAuto']['combineAllLocationStock'] ?? false;

    // Use larger batches when filtering by specific locations (fewer results per variation)
    // Use small batches when combining all locations (many results per variation)
    $chunk_size = ($location_filter && !$combineAllLocationStock) ? 100 : 5;

    $request_states = Helpers::inventory_request_states();
    $available_mode = Helpers::is_available_stock_enabled();
    $tracked_states = $available_mode
      ? array_merge(Helpers::available_stock_states()['positive'], Helpers::available_stock_states()['negative'])
      : ['IN_STOCK'];

    foreach (array_chunk($catalog_object_ids, $chunk_size) as $chunk) {
      $post_data = [
        'catalog_object_ids' => $chunk,
        'states'             => $request_states,
      ];

      // Filter by location to reduce API response size and allow larger batches
      if ($location_filter && !$combineAllLocationStock) {
        $post_data['location_ids'] = [$location_filter];
      }

      $response = $this->square_api_request('/inventory/counts/batch-retrieve', 'POST', $post_data);

      if (!empty($response['success'])) {
        // A 200 with no `counts` key is normal — Square returns nothing when
        // none of the requested catalog IDs have inventory tracking enabled
        // or have been deleted. Treat as an empty result, not a failure.
        $counts_list    = isset($response['data']['counts']) && is_array($response['data']['counts'])
          ? $response['data']['counts']
          : [];
        $counts_received = count($counts_list);

        // Warn if we hit the API limit (indicates truncation/data loss)
        if ($counts_received >= 1000) {
          \Pixeldev\SquareWooSync\Logger\DebugLogger::log(
            'INVENTORY_FETCH',
            'WARNING: Received 1000+ inventory counts (API limit reached - data may be truncated)',
            ['chunk_size' => count($chunk), 'counts_received' => $counts_received, 'variation_ids' => $chunk],
            'warning'
          );
        } else {
          \Pixeldev\SquareWooSync\Logger\DebugLogger::log(
            'INVENTORY_FETCH',
            "Received {$counts_received} inventory counts for " . count($chunk) . " variation IDs",
            ['chunk_size' => count($chunk), 'counts_received' => $counts_received, 'available_mode' => $available_mode],
            'debug'
          );
        }

        // Bucket rows by [object_id][location_id] then collapse via Helpers::compute_stock_from_counts
        // so the same Available/IN_STOCK calculation is shared across every read path.
        $buckets = [];
        foreach ($response['data']['counts'] as $count) {
          $object_id = $count['catalog_object_id'];
          $location_id = $count['location_id'];
          $state = $count['state'] ?? 'UNKNOWN';

          if (!in_array($state, $tracked_states, true)) {
            \Pixeldev\SquareWooSync\Logger\DebugLogger::log(
              'INVENTORY_FETCH',
              "Variation has untracked inventory state",
              ['variation_id' => $object_id, 'location_id' => $location_id, 'state' => $state, 'quantity' => $count['quantity'] ?? null],
              'debug'
            );
            continue;
          }

          $buckets[$object_id][$location_id][] = $count;
        }

        foreach ($buckets as $object_id => $by_location) {
          if (!isset($inventory_counts[$object_id])) {
            $inventory_counts[$object_id] = [];
          }
          foreach ($by_location as $location_id => $rows) {
            $inventory_counts[$object_id][$location_id] = (string) Helpers::compute_stock_from_counts($rows);
          }
        }
      } else {
        $error_msg = $response['error'] ?? 'Unknown error';
        \Pixeldev\SquareWooSync\Logger\DebugLogger::log(
          'INVENTORY_FETCH',
          'Failed to fetch inventory counts',
          ['error' => $error_msg],
          'error'
        );
        // Don't set inventory for failed chunks - let them be empty instead of 'Not Available'
      }
    }

    return $inventory_counts;
  }


  /**
   * Retrieves all categories from Square with cursor-based pagination.
   *
   * @return array Array of categories or error message.
   */
  public function get_all_square_categories()
  {
    try {
      $cursor = null;
      $categories = [];

      do {
        // Append cursor if it exists
        $endpoint = '/catalog/list?types=CATEGORY' . ($cursor ? '&cursor=' . $cursor : '');
        $response = $this->square_api_request($endpoint);

        if ($response['success']) {
          if (isset($response['data']) && isset($response['data']['objects'])) {
            foreach ($response['data']['objects'] as $object) {
              if ($object['type'] === 'CATEGORY') {
                // Filter out MENU_CATEGORY items as they aren't relevant to products
                $category_type = $object['category_data']['category_type'] ?? 'REGULAR_CATEGORY';
                if ($category_type !== 'MENU_CATEGORY') {
                  $categories[] = [
                    'id' => $object['id'],
                    'name' => $object['category_data']['name'],
                    'parent_id' => $object['category_data']['parent_category']['id'] ?? false,
                  ];
                }
              }
            }
          }
          // Get the cursor for the next page
          $cursor = $response['data']['cursor'] ?? null;
        } else {
          error_log('Error fetching Square categories: ' . $response['error']);
          return ['error' => 'Error fetching Square categories: ' . $response['error']];
        }
      } while ($cursor);

      return $categories;
    } catch (\Exception $e) {
      error_log('Error in SquareInventory::get_all_square_categories: ' . $e->getMessage());
      return ['error' => 'Failed to retrieve categories from Square.'];
    }
  }

  /**
   * Batch check inventory for multiple catalog objects across locations.
   *
   * @param array $catalog_object_ids Array of Square catalog variation IDs.
   * @param array $location_ids Array of location IDs to check.
   * @return array Map of [catalog_id => [location_id => quantity]].
   */
  public function check_inventory_by_locations(array $catalog_object_ids, array $location_ids): array
  {
    if (empty($catalog_object_ids)) {
      return [];
    }

    try {
      $response = $this->square_api_request(
        '/inventory/counts/batch-retrieve',
        'POST',
        [
          'catalog_object_ids' => array_values(array_unique($catalog_object_ids)),
          'location_ids' => array_values(array_unique($location_ids)),
        ]
      );

      if (!$response['success'] || empty($response['data']['counts'])) {
        error_log('Square inventory batch retrieve failed: ' . ($response['error'] ?? 'Unknown error'));
        return [];
      }

      $inventory_map = [];

      foreach ($response['data']['counts'] as $count) {
        $catalog_id = $count['catalog_object_id'] ?? '';
        $location_id = $count['location_id'] ?? '';
        $quantity = (int) ($count['quantity'] ?? 0);

        if ($catalog_id && $location_id) {
          if (!isset($inventory_map[$catalog_id])) {
            $inventory_map[$catalog_id] = [];
          }

          $inventory_map[$catalog_id][$location_id] = $quantity;
        }
      }

      return $inventory_map;
    } catch (\Exception $e) {
      error_log('Error in SquareInventory::check_inventory_by_locations: ' . $e->getMessage());
      return [];
    }
  }
}
