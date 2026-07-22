<?php

namespace Pixeldev\SquareWooSync\Woo;

use Pixeldev\SquareWooSync\Logger\Logger;
use Pixeldev\SquareWooSync\Logger\DebugLogger;
use Pixeldev\SquareWooSync\Square\SquareHelper;
use Pixeldev\SquareWooSync\Woo\ValidateWooProduct;  // your custom validator
use Pixeldev\SquareWooSync\Common\Helpers;

use Automattic\WooCommerce\Utilities\NumberUtil;

if (!defined('ABSPATH')) {
  exit; // Exit if accessed directly
}

class WooImport
{
  private $square_categories = [];

  /**
   * True once the full (paginated) Square category list has been loaded for
   * this instance. Lets us load once and then append created categories to the
   * local cache instead of re-fetching — avoids both pagination misses and
   * eventual-consistency duplicates.
   *
   * @var bool
   */
  private $categories_loaded = false;

  public function __construct() {}

  public function init()
  {
    add_action('pmxi_after_xml_import', [$this, 'wp_all_import_completed'], 10, 1);
    add_action('pmxi_saved_post', [$this, 'wp_all_import_add_meta'], 10, 3);
  }

  public function wp_all_import_add_meta($post_id, $xml_node, $is_update)
  {
    // Only run for products.
    if ('product' !== get_post_type($post_id)) {
      return;
    }

    // If _pmxi_import_id is not set, add it.
    if (empty(get_post_meta($post_id, '_pmxi_import_id', true))) {
      if (function_exists('wp_all_import_get_import_id')) {
        $import_id = wp_all_import_get_import_id();
        update_post_meta($post_id, '_pmxi_import_id', $import_id);
      }
    }
  }

  /**
   * Fires after WP All Import completes an import.
   *
   * @param int $import_id The ID of the completed import.
   */
  public function wp_all_import_completed($import_id)
  {
    $settings = get_option('square-woo-sync_settings', []);


    if (empty($settings['wooAuto']['autoCreateProduct']) || !$settings['wooAuto']['autoCreateProduct']) {
      return;
    }

    // 1) Fetch all product IDs that have _pmxi_import_id = this import.
    $args = [
      'post_type' => 'product',
      'post_status' => 'any',
      'fields' => 'ids',
      'posts_per_page' => -1,
      'meta_query' => [
        [
          'key' => '_pmxi_import_id',
          'value' => $import_id,
        ]
      ],
    ];
    $query = new \WP_Query($args);
    $product_ids = $query->posts;


    // 2) If no products found, nothing to do.
    if (empty($product_ids)) {
      return;
    }

    // 3) Filter out products that already have a square_product_id.
    $filtered_ids = array_filter($product_ids, function ($pid) {
      return empty(get_post_meta($pid, 'square_product_id', true));
    });


    if (empty($filtered_ids)) {
      return;
    }

    // 4) Schedule the export job.
    $this->schedule_export_job($filtered_ids);
  }




  /**
   * -----------------------------------------------------------------
   * (C) SCHEDULE EXPORT (CHUNK + ACTION SCHEDULER)
   * -----------------------------------------------------------------
   */
  private function schedule_export_job(array $post_ids)
  {
    if (empty($post_ids)) {
      return;
    }

    // Master process ID for logging
    $masterProcessId = wp_generate_uuid4();

    // Process in batches of 5 for export
    $chunks = array_chunk($post_ids, 5);
    $batch_index = 0;

    foreach ($chunks as $batch) {
      $batch_index++;
      $batchProcessId = wp_generate_uuid4();

      // Add to queue immediately without delay
      as_enqueue_async_action('sws_run_product_export_chunk', [$batchProcessId, $batch], 'square_exports');

      // Log scheduling
      Logger::log(
        'info',
        sprintf(
          'Queued export batch #%d with %d product(s). Master Process: %s',
          $batch_index,
          count($batch),
          $masterProcessId
        ),
        [
          'batch_index' => $batch_index,
          'process_id' => $batchProcessId,
          'master_process_id' => $masterProcessId
        ]
      );
    }

    // Final log
    Logger::log(
      'success',
      sprintf(
        'All %d product(s) queued in %d batch(es) for export. Master Process: %s',
        count($post_ids),
        $batch_index,
        $masterProcessId
      ),
      [
        'master_process_id' => $masterProcessId,
        'total_batches' => $batch_index,
        'batch_size' => 5
      ]
    );
  }


  /**
   * -----------------------------------------------------------------
   * (F) CRON JOB CALLBACK FOR EXPORT
   * -----------------------------------------------------------------
   */
  public function squarewoosync_export_products($process_id, $post_ids)
  {
    if (!isset($process_id) || !isset($post_ids)) {
      return;
    }

    set_transient('squarewoosync_export_running', true, 15 * MINUTE_IN_SECONDS);

    $products = [];
    foreach ($post_ids as $post_id) {
      $p = wc_get_product($post_id);
      if ($p) {
        $products[] = $p;
      }
    }

    if (!empty($products)) {
      Logger::log(
        'success',
        'Started exporting products to Square',
        [
          'parent_id' => $process_id,
          'product_count' => count($products)
        ]
      );

      $response = $this->import_products($process_id, $products, 1, 50);
      $inventoryResult = $this->update_square_inventory_counts($products);

      if (is_wp_error($response)) {
        $error_message = $response->get_error_message();
        Logger::log('error', 'Error during product export: ' . $error_message, ['parent_id' => $process_id]);

        // Clean the meta for every product in this batch so we can try again later
        foreach ($products as $product) {
          $this->remove_square_meta($product);
        }

        delete_transient('squarewoosync_export_running');
        return;
      } else {
        // partial success/fail
        if (!empty($response['failures'])) {
          foreach ($response['failures'] as $fail) {
            $pid = $fail['product_id'];
            $name = $fail['title'];
            $errs = implode('; ', $fail['errors']);
            Logger::log(
              'error',
              "Failed to export product ID {$pid} ({$name}): {$errs}",
              ['parent_id' => $process_id]
            );

            // Remove stale meta, the export definitely failed for this product
            $this->remove_square_meta(wc_get_product($pid));
          }
        }

        if (!empty($response['square_responses'])) {
          foreach ($response['square_responses'] as $resp) {
            if (!empty($resp['success']) && !empty($resp['data']['objects'])) {
              foreach ($resp['data']['objects'] as $object) {
                if ($object['type'] === 'ITEM' && isset($object['item_data']['name'])) {
                  $product_name = $object['item_data']['name'];
                  Logger::log(
                    'success',
                    'Product "' . $product_name . '" exported to Square successfully.',
                    ['parent_id' => $process_id]
                  );
                }
              }
            } else {
              // Whole batch failed – wipe for safety
              foreach ($products as $product) {
                $this->remove_square_meta($product);
              }
              Logger::log('error', 'Export may have failed or no objects returned.', ['parent_id' => $process_id]);
            }
          }
        } else {
          // Unrecognised response – wipe for safety
          foreach ($products as $product) {
            $this->remove_square_meta($product);
          }
          Logger::log('error', 'Unexpected response format or no Square responses.', ['parent_id' => $process_id]);
        }
      }
    } else {
      Logger::log('info', 'No products found to export', ['parent_id' => $process_id]);
    }

    delete_transient('squarewoosync_export_running');
  }

  /**
   * -----------------------------------------------------------------
   * (G) CRON JOB CALLBACK FOR SYNC (PLACEHOLDER EXAMPLE)
   * -----------------------------------------------------------------
   */
  public function squarewoosync_sync_products($process_id, $post_ids)
  {
    if (!isset($process_id) || !isset($post_ids)) {
      return;
    }

    // This is just an example.  
    Logger::log('info', "Syncing from Square (placeholder) for process: {$process_id}", [
      'product_count' => count($post_ids)
    ]);

    // You could implement your own logic to fetch each product from Square
    // and update WooCommerce accordingly.
  }

  /**
   * @param string $process_id
   * @param \WC_Product[] $products
   * @param int $exportSynced
   * @param int $per_batch
   * @param array $fields_to_export e.g. ['images' => true, 'categories' => true]
   */
  public function import_products($process_id, $products = [], $exportSynced = 1, $per_batch = 50, $fields_to_export = [])
  {
    if (!class_exists('WooCommerce')) {
      return new \WP_Error('missing_dependency', __('WooCommerce must be installed.', 'squarewoosync'));
    }

    $default_fields = [
      'images' => true,
      'categories' => true,
    ];
    $fields_to_export = array_merge($default_fields, $fields_to_export);

    $allResults = [
      'square_responses' => [],
      'failures' => [],
    ];

    $square = new SquareHelper();

    try {
      if (empty($products)) {
        // If no product array is given, fetch published products in pages
        $page = 1;
        $has_more = true;

        while ($has_more) {
          $result = wc_get_products([
            'status' => 'publish',
            'limit' => $per_batch,
            'page' => $page,
            'paginate' => true,
          ]);

          $page_products = $result->products;
          $has_more = ($page < $result->max_num_pages);

          $chunk_result = $this->process_products($page_products, $square, $exportSynced, $process_id, $fields_to_export);
          if (is_wp_error($chunk_result)) {
            return $chunk_result;
          }
          $allResults['square_responses'] = array_merge($allResults['square_responses'], $chunk_result['square_responses']);
          $allResults['failures'] = array_merge($allResults['failures'], $chunk_result['failures']);
          $page++;
        }
      } else {
        // We already have an array of products
        $chunks = array_chunk($products, $per_batch);
        foreach ($chunks as $chunk) {
          $chunk_result = $this->process_products($chunk, $square, $exportSynced, $process_id, $fields_to_export);
          if (is_wp_error($chunk_result)) {
            return $chunk_result;
          }
          $allResults['square_responses'] = array_merge($allResults['square_responses'], $chunk_result['square_responses']);
          $allResults['failures'] = array_merge($allResults['failures'], $chunk_result['failures']);
        }
      }

      return $allResults;
    } catch (\Exception $e) {
      $opts = get_option('square-woo-sync_settings', []);
      $opts['exportStatus'] = 0;
      $opts['exportResults'] = ['error' => $e->getMessage()];
      update_option('square-woo-sync_settings', $opts);

      return new \WP_Error(
        'import_failed',
        __('Failed to import products: ', 'squarewoosync') . $e->getMessage()
      );
    }
  }

  private function process_products($products, $square, $exportSynced, $process_id, $fields_to_export = [])
  {
    DebugLogger::log('EXPORT', 'process_products started', [
      'products_count' => count($products),
      'exportSynced' => $exportSynced,
      'process_id' => $process_id,
      'fields_to_export' => $fields_to_export,
    ], 'info');

    $results = [
      'square_responses' => [],
      'failures' => [],
    ];

    try {
      DebugLogger::log('EXPORT', 'Fetching Square item options...', [], 'info');
      $square_item_options = $this->fetch_square_item_options($square);
      DebugLogger::log('EXPORT', 'Square item options fetched', [
        'options_count' => count($square_item_options),
      ], 'info');

      $square_data = [
        'idempotency_key' => wp_generate_uuid4(),
        'batches' => [],
      ];
      $batch = [
        'objects' => []
      ];

      // Use your custom validator
      $validator = new ValidateWooProduct();

      foreach ($products as $product) {
        $product_id = $product->get_id();
        $product_name = $product->get_name();

        DebugLogger::log('EXPORT', 'Processing product', [
          'product_id' => $product_id,
          'product_name' => $product_name,
          'product_type' => $product->get_type(),
          'product_sku' => $product->get_sku(),
        ], 'info');

        // If not re-exporting synced products, skip them
        if (!$exportSynced && get_post_meta($product_id, 'square_product_id', true)) {
          DebugLogger::log('EXPORT', 'Skipping already synced product', [
            'product_id' => $product_id,
          ], 'info');
          continue;
        }

        // Validate
        $fields_core      = array_diff_key($fields_to_export, ['images' => true]);
        $image_only_field = ['images' => true];

        DebugLogger::log('EXPORT', 'Validating product', [
          'product_id' => $product_id,
          'fields_core' => $fields_core,
        ], 'info');

        $check_core  = $validator->validateProduct($product_id, $fields_core);
        $image_check = $validator->validateProduct($product_id, $image_only_field);

        DebugLogger::log('EXPORT', 'Validation results', [
          'product_id' => $product_id,
          'core_success' => $check_core['success'],
          'core_reasons' => $check_core['reasons'] ?? [],
          'image_success' => $image_check['success'],
          'image_reasons' => $image_check['reasons'] ?? [],
        ], $check_core['success'] ? 'info' : 'warning');

        if (!$check_core['success']) {               // critical data failed → skip
          DebugLogger::log('EXPORT', 'Product validation failed - skipping', [
            'product_id' => $product_id,
            'reasons' => $check_core['reasons'],
          ], 'error');
          $results['failures'][] = [
            'product_id' => $product_id,
            'title'      => $product_name,
            'errors'     => $check_core['reasons'],
          ];
          continue;
        }

        // Image issues are warnings; keep going.
        foreach ($image_check['reasons'] as $warn) {
          Logger::log('warning', "{$product_name}: {$warn}", ['parent_id' => $process_id]);
        }

        // Format for Square
        try {
          DebugLogger::log('EXPORT', 'Formatting product for Square', [
            'product_id' => $product_id,
          ], 'info');

          $formatted = $this->format_product_for_square($product, $square_item_options, $square, $process_id, $fields_to_export);

          if ($formatted === null) {
            DebugLogger::log('EXPORT', 'format_product_for_square returned null', [
              'product_id' => $product_id,
            ], 'error');
            $results['failures'][] = [
              'product_id' => $product_id,
              'title' => $product_name,
              'errors' => ['Formatting product returned null or was skipped.'],
            ];
            continue;
          }

          DebugLogger::log('EXPORT', 'Product formatted successfully', [
            'product_id' => $product_id,
            'formatted_type' => $formatted['type'] ?? 'unknown',
            'formatted_id' => $formatted['id'] ?? 'N/A',
            'has_variations' => isset($formatted['item_data']['variations']) ? count($formatted['item_data']['variations']) : 0,
          ], 'success');

          $batch['objects'][] = $formatted;
        } catch (\Exception $ex) {
          DebugLogger::log('EXPORT', 'Exception during formatting', [
            'product_id' => $product_id,
            'exception_message' => $ex->getMessage(),
            'exception_file' => $ex->getFile(),
            'exception_line' => $ex->getLine(),
          ], 'error');
          $results['failures'][] = [
            'product_id' => $product_id,
            'title' => $product_name,
            'errors' => [$ex->getMessage()],
          ];
          continue;
        }
      }

      if (!empty($batch['objects'])) {
        DebugLogger::log('EXPORT', 'Preparing batch for Square API', [
          'objects_count' => count($batch['objects']),
        ], 'info');

        // Clean duplicate custom attributes before adding to square_data
        foreach ($batch['objects'] as $idx => &$obj) {
          // Check for custom_attribute_values inside item_data for ITEM objects
          if ($obj['type'] === 'ITEM' && isset($obj['item_data']['custom_attribute_values']) && is_array($obj['item_data']['custom_attribute_values'])) {
            $seen_defs = [];
            $filtered_attrs = [];

            foreach ($obj['item_data']['custom_attribute_values'] as $attr) {
              $def_id = $attr['custom_attribute_definition_id'] ?? '';
              if ($def_id && !isset($seen_defs[$def_id])) {
                $filtered_attrs[] = $attr;
                $seen_defs[$def_id] = true;
              }
            }

            // Always set the filtered attributes to ensure no duplicates
            $obj['item_data']['custom_attribute_values'] = $filtered_attrs;
          }
        }
        unset($obj); // Break the reference

        $square_data['batches'][] = $batch;

        DebugLogger::log('EXPORT', 'Sending batch-upsert to Square API', [
          'idempotency_key' => $square_data['idempotency_key'],
          'batches_count' => count($square_data['batches']),
          'total_objects' => count($batch['objects']),
        ], 'info');

        $response = $square->square_api_request('/catalog/batch-upsert', 'POST', $square_data);

        DebugLogger::log('EXPORT', 'Square API response received', [
          'success' => $response['success'] ?? false,
          'has_error' => isset($response['error']),
          'error' => $response['error'] ?? null,
          'has_data' => isset($response['data']),
          'response_keys' => is_array($response) ? array_keys($response) : 'not_array',
        ], $response['success'] ? 'success' : 'error');

        if ($response['success'] === false) {
          DebugLogger::log('EXPORT', 'Square batch-upsert failed', [
            'error' => $response['error'],
            'full_response' => $response,
          ], 'error');
          return new \WP_Error(
            'process_failed',
            __('Square batch-upsert failed: ', 'squarewoosync') . $response['error']
          );
        }

        // Update local meta
        DebugLogger::log('EXPORT', 'Updating WC product with Square IDs', [], 'info');
        $this->update_wc_product_with_square_ids($response);
        DebugLogger::log('EXPORT', 'WC product meta updated', [], 'success');

        $results['square_responses'][] = $response;
      } else {
        DebugLogger::log('EXPORT', 'No objects in batch to send', [], 'warning');
      }

      DebugLogger::log('EXPORT', 'process_products completed', [
        'failures_count' => count($results['failures']),
        'responses_count' => count($results['square_responses']),
      ], 'info');

      return $results;
    } catch (\Exception $e) {
      DebugLogger::log('EXPORT', 'Exception in process_products', [
        'exception_message' => $e->getMessage(),
        'exception_file' => $e->getFile(),
        'exception_line' => $e->getLine(),
        'trace' => $e->getTraceAsString(),
      ], 'error');
      return new \WP_Error(
        'process_failed',
        __('Failed to process products: ', 'squarewoosync') . $e->getMessage()
      );
    }
  }

  /**
   * Fetch every ITEM_OPTION from Square – follows the pagination cursor.
   *
   * @return array
   */
  public function fetch_square_item_options(SquareHelper $square): array
  {
    $cursor = null;
    $options = [];

    do {
      $endpoint = '/catalog/list?types=ITEM_OPTION';
      if ($cursor) {
        $endpoint .= '&cursor=' . rawurlencode($cursor);
      }

      $resp = $square->square_api_request($endpoint, 'GET');
      $options = array_merge($options, $resp['data']['objects'] ?? []);
      $cursor = $resp['data']['cursor'] ?? null;
    } while ($cursor);

    return $options;
  }

  /* ------------------------------------------------------------------------------------------------
   * HELPER : Remove stale Square meta when a product fails to export
   * ------------------------------------------------------------------------------------------------*/
  private function remove_square_meta($product)
  {
    if (!$product) {
      return;
    }

    // Remove from parent (simple product OR variable parent)
    delete_post_meta($product->get_id(), 'square_product_id');
    delete_post_meta($product->get_id(), 'square_variation_id');

    // If variable, also wipe the variations
    if ($product->is_type('variable')) {
      foreach ($product->get_children() as $var_id) {
        delete_post_meta($var_id, 'square_product_id');
        delete_post_meta($var_id, 'square_variation_id');
      }
    }
  }

  public function update_square_inventory_counts($products)
  {
    $settings = get_option('square-woo-sync_settings', []);
    $location = $settings['location'] ?? null;
    $changes = [];

    $square = new SquareHelper();

    foreach ($products as $product) {
      if (!$location) {
        continue;
      }

      if ($product->is_type('simple')) {
        $qty = $product->get_stock_quantity();
        $square_product_id = get_post_meta($product->get_id(), 'square_product_id', true);

        if ($square_product_id !== '') {
          $res = $square->get_square_item_details($square_product_id);
          if (!empty($res['object']['item_data']['variations'][0]['id'])) {
            $variation_id = $res['object']['item_data']['variations'][0]['id'];
            if ($qty !== null) {
              $changes[] = [
                'type' => 'PHYSICAL_COUNT',
                'physical_count' => [
                  'catalog_object_id' => $variation_id,
                  'location_id' => $location,
                  'occurred_at' => gmdate('Y-m-d\TH:i:s\Z'),
                  'state' => 'IN_STOCK',
                  'quantity' => (string) $qty,
                ],
              ];
            }
          }
        }
      } elseif ($product->is_type('variable')) {
        $variation_ids = $product->get_children();
        $synced_variations = 0;
        $skipped_variations = 0;

        foreach ($variation_ids as $var_id) {
          $var_obj = wc_get_product($var_id);
          if (!$var_obj) {
            continue;
          }

          $qty = $var_obj->get_stock_quantity();
          $sq_prod_id = $var_obj->get_meta('square_product_id', true);
          $manages_stock = $var_obj->managing_stock();

          // Log variation details for debugging
          if (!$sq_prod_id) {
            error_log(sprintf(
              'Skipping inventory sync for variation %d (%s): No Square ID found',
              $var_id,
              $var_obj->get_name()
            ));
            $skipped_variations++;
            continue;
          }

          if (!$manages_stock) {
            error_log(sprintf(
              'Skipping inventory sync for variation %d (%s): Stock management not enabled',
              $var_id,
              $var_obj->get_name()
            ));
            $skipped_variations++;
            continue;
          }

          // Allow syncing variations with qty=0 if stock management is enabled
          if ($qty === null || $qty === '') {
            error_log(sprintf(
              'Skipping inventory sync for variation %d (%s): Stock quantity is null/empty (Square ID: %s)',
              $var_id,
              $var_obj->get_name(),
              $sq_prod_id
            ));
            $skipped_variations++;
            continue;
          }

          // Add to batch
          $changes[] = [
            'type' => 'PHYSICAL_COUNT',
            'physical_count' => [
              'catalog_object_id' => $sq_prod_id,
              'location_id' => $location,
              'occurred_at' => gmdate('Y-m-d\TH:i:s\Z'),
              'state' => 'IN_STOCK',
              'quantity' => (string) $qty,
            ],
          ];

          error_log(sprintf(
            'Queuing inventory sync for variation %d (%s): Square ID=%s, Qty=%s',
            $var_id,
            $var_obj->get_name(),
            $sq_prod_id,
            $qty
          ));

          $synced_variations++;
        }

        error_log(sprintf(
          'Inventory sync summary for product %d (%s): %d variations queued, %d skipped',
          $product->get_id(),
          $product->get_name(),
          $synced_variations,
          $skipped_variations
        ));
      }
    }

    if (!empty($changes)) {
      $this->send_inventory_updates_to_square($square, $changes);
    }
  }

  private function send_inventory_updates_to_square(SquareHelper $square, $changes)
  {
    // When "Available" mode is on, $changes[].physical_count.quantity is in Available
    // units (Woo's stock_quantity). Add the current Square RESERVED_FOR_SALE per
    // (catalog, location) so the new IN_STOCK preserves Available semantics.
    if (Helpers::is_available_stock_enabled() && !empty($changes)) {
      $catalog_ids = [];
      $location_ids = [];
      foreach ($changes as $c) {
        $pc = $c['physical_count'] ?? [];
        if (!empty($pc['catalog_object_id'])) {
          $catalog_ids[] = $pc['catalog_object_id'];
        }
        if (!empty($pc['location_id'])) {
          $location_ids[] = $pc['location_id'];
        }
      }
      $reserved_map = Helpers::fetch_reserved_for_sale_map($square, $catalog_ids, $location_ids);
      foreach ($changes as &$c) {
        $cid = $c['physical_count']['catalog_object_id'] ?? null;
        $lid = $c['physical_count']['location_id'] ?? null;
        if (!$cid || !$lid) {
          continue;
        }
        $reserved = $reserved_map[$cid][$lid] ?? 0;
        if ($reserved > 0) {
          $c['physical_count']['quantity'] = (string) ((float) $c['physical_count']['quantity'] + $reserved);
        }
      }
      unset($c);
    }

    $endpoint = '/inventory/changes/batch-create';
    $batch_size = 99;
    $chunks = array_chunk($changes, $batch_size);

    error_log(sprintf(
      'Sending %d inventory change(s) to Square in %d batch(es)',
      count($changes),
      count($chunks)
    ));

    foreach ($chunks as $batch_index => $chunk) {
      // Mark these items as originating from WooCommerce so the returning
      // Square webhook is skipped (prevents redundant round-trips).
      foreach ($chunk as $change) {
        $catalogObjectId = $change['physical_count']['catalog_object_id'] ?? null;
        if ($catalogObjectId) {
          set_transient('_from_woo_' . $catalogObjectId, true, 120);
        }
      }

      $payload = [
        'idempotency_key' => wp_generate_uuid4(),
        'changes' => $chunk
      ];

      error_log(sprintf(
        'Sending inventory batch %d/%d with %d change(s)',
        $batch_index + 1,
        count($chunks),
        count($chunk)
      ));

      $resp = $square->square_api_request($endpoint, 'POST', $payload);
      if ($resp['success']) {
        error_log(sprintf(
          'Successfully updated inventory batch %d/%d in Square',
          $batch_index + 1,
          count($chunks)
        ));
      } else {
        error_log(sprintf(
          'Failed to update inventory batch %d/%d in Square: %s',
          $batch_index + 1,
          count($chunks),
          $resp['error'] ?? 'Unknown error'
        ));
        // Log the specific variations that failed
        if (isset($resp['data']['errors'])) {
          error_log('Square API errors: ' . json_encode($resp['data']['errors']));
        }
      }
    }
  }

  public function format_product_for_square(\WC_Product $product, &$square_options, $square, $process_id, $fields_to_export = [])
  {
    try {
      $settings = get_option('square-woo-sync_settings', []);
      $location = $settings['location'] ?? null;
      // Check if we already have a temporary Square ID from a previous attempt
      $existing_temp_id = get_post_meta($product->get_id(), '_temporary_square_id', true);
      $product_id = $product->get_id();

      // Validate the existing temp ID actually belongs to this product
      // (prevents issues when products are duplicated and carry over old temp IDs)
      $expected_prefix = '#woo_product_' . $product_id . '_';
      $temp_id_valid = $existing_temp_id && strpos($existing_temp_id, $expected_prefix) === 0;

      if ($temp_id_valid) {
        $unique_id = $existing_temp_id;
      } else {
        // Generate new temp ID (or replace invalid one from duplicated product)
        $unique_id = '#woo_product_' . $product_id . '_' . wp_generate_uuid4();
        update_post_meta($product_id, '_temporary_square_id', $unique_id);

        if ($existing_temp_id && !$temp_id_valid) {
          DebugLogger::log('EXPORT', 'Replaced invalid temp ID (likely from duplicated product)', [
            'product_id' => $product_id,
            'old_temp_id' => $existing_temp_id,
            'new_temp_id' => $unique_id,
          ], 'warning');
        }
      }
      
      $description = $product->get_description();

      if (strlen($description) > 4096) {
        $description = substr(esc_html($description), 0, 4095);
      }

      // Build custom attributes for parent product
      $parent_custom_attrs = $this->build_square_custom_attribute_values($product, $square);

      $product_data = [

        'type' => 'ITEM',
        'id' => $unique_id,
        'present_at_all_locations' => true,
        'item_data' => [
          'name' => $product->get_name(),
          'description' => $description,
          'variations' => [],
          'item_options' => [],
        ],
      ];

      // Only add custom attributes if we have any valid ones
      if (!empty($parent_custom_attrs)) {
        $product_data['item_data']['custom_attribute_values'] = $parent_custom_attrs;
      }

      if (!empty($fields_to_export['images'])) {
        // Upload images
        try {
          $parent_image_ids = $this->upload_product_images_to_square($product, $square);
          if (!empty($parent_image_ids)) {
            $product_data['item_data']['image_ids'] = $parent_image_ids;
          }
        } catch (\Exception $ex) {
          error_log('Image upload failed: ' . $ex->getMessage());
        }
      }

      // If simple product
      if ($product->is_type('simple')) {
        $decimals   = wc_get_price_decimals();                 // 0 for JPY, 2 for AUD …
        $factor     = (int) pow(10, $decimals);
        $price_unit = (int) round((float) $product->get_price() * $factor);

        // Check for existing variation temp ID or generate new one
        $existing_var_temp_id = get_post_meta($product_id, '_temporary_square_variation_id', true);
        $expected_var_prefix = '#woo_var_' . $product_id . '_';
        $var_temp_id_valid = $existing_var_temp_id && strpos($existing_var_temp_id, $expected_var_prefix) === 0;

        if ($var_temp_id_valid) {
          $variation_id = $existing_var_temp_id;
        } else {
          $variation_id = '#woo_var_' . $product_id . '_' . wp_generate_uuid4();
          update_post_meta($product_id, '_temporary_square_variation_id', $variation_id);
        }

        $product_data['item_data']['variations'][] = [
          'type' => 'ITEM_VARIATION',
          'id' => $variation_id,
          'item_variation_data' => [
            'sku' => $product->get_sku(),
            'name' => 'Regular',
            'pricing_type' => 'FIXED_PRICING',
            'price_money' => [
              'amount' => $price_unit,
              'currency' => get_woocommerce_currency(),
            ],
            'upc' => $this->get_product_gtin($product),
          ],
          'present_at_all_locations' => true,
        ];
      }
      // If variable product
      elseif ($product->is_type('variable')) {
        $item_options_map = [];
        $item_options_array = [];
        $variation_combinations = [];

        foreach ($product->get_children() as $child_id) {
          $variation_obj = wc_get_product($child_id);
          if (!$variation_obj) {
            continue;
          }

          /**
           * Get raw “skip sync” meta.
           *
           * @var string|null $raw_skip_meta 'yes' if user checked “Do not sync/export to Square”, otherwise 'no' or null.
           */
          $raw_skip_meta = get_post_meta($child_id, 'square_skip_sync', true);
          $skip_by_meta = ($raw_skip_meta === 'yes');

          /**
           * Allow external code to override skip logic.
           *
           * @param bool       $skip_by_meta Whether skip is true based on meta.
           * @param int        $variation_id Variation ID.
           * @param WC_Product $variation    Variation product object (may be null; use ID to fetch if needed).
           */
          $should_skip = apply_filters('squarewoosync_skip_variation_sync', $skip_by_meta, $child_id, $variation_obj);

          if ($should_skip) {
            DebugLogger::log('EXPORT', 'Skipping variation (skip_sync enabled)', [
              'variation_id' => $child_id,
              'sku' => $variation_obj->get_sku(),
            ], 'info');
            continue;
          }

          DebugLogger::log('EXPORT', 'Processing variation', [
            'variation_id' => $child_id,
            'sku' => $variation_obj->get_sku(),
            'attributes' => $variation_obj->get_variation_attributes(),
          ], 'info');

          $decimals   = wc_get_price_decimals();                 // 0 for JPY, 2 for AUD …
          $factor     = (int) pow(10, $decimals);
          $price_unit = (int) round((float) $variation_obj->get_price() * $factor);

          $variation_temp_id = '#woo_var_' . $child_id . '_' . wp_generate_uuid4();
          update_post_meta($child_id, '_temporary_square_id', $variation_temp_id);

          $variation_options = [];
          $attr_strings = [];

          if (!empty($fields_to_export['images'])) {
            // Variation image
            $var_image_ids = [];
            $main_img_id = $variation_obj->get_image_id();
            if ($main_img_id && $this->is_valid_image($main_img_id, true, $variation_obj)) { // ⇠ NEW check
              $sq_img_id = $this->upload_image_to_square($main_img_id, $square, false);
              if ($sq_img_id) {
                $var_image_ids[] = $sq_img_id;
              }
            }
          }

          // Variation attributes => Square item options
          foreach ($variation_obj->get_variation_attributes() as $attr_key => $attr_value) {
            $taxonomy = str_replace('attribute_', '', $attr_key);
            $term = get_term_by('slug', $attr_value, $taxonomy);
            $attr_label = wc_attribute_label($taxonomy);
            $attr_slug = $term ? $term->slug : $attr_value;

            $term_name = $term ? $term->name : $attr_value;

            DebugLogger::log('EXPORT', 'Getting Square option ID for attribute', [
              'variation_id' => $child_id,
              'attr_key' => $attr_key,
              'attr_label' => $attr_label,
              'term_name' => $term_name,
              'attr_value_raw' => $attr_value,
            ], 'info');

            $sq_option_id = $this->get_square_option_id($attr_label, $square_options, $square, $term_name);
            if (!isset($item_options_map[$attr_label])) {
              $item_options_map[$attr_label] = $sq_option_id;
              $item_options_array[] = [
                'item_option_id' => $sq_option_id,
              ];
            }

            $sq_option_val_id = $this->get_square_option_value_id($sq_option_id, $term_name, $square_options, $square);

            $variation_options[] = [
              'item_option_id' => $sq_option_id,
              'item_option_value_id' => $sq_option_val_id
            ];
            $attr_strings[] = "{$attr_label}: {$term_name}";
          }

          $combination_key = implode('|', array_map(
            fn($o) => $o['item_option_id'] . ':' . $o['item_option_value_id'],
            $variation_options
          ));
          if (isset($variation_combinations[$combination_key])) {
            DebugLogger::log('EXPORT', 'Duplicate variation combination detected', [
              'product_id' => $product->get_id(),
              'variation_id' => $child_id,
              'combination_key' => $combination_key,
              'variation_options' => $variation_options,
            ], 'error');
            throw new \Exception("Duplicate variation combination detected for variation ID {$child_id}. Two variations cannot have identical attribute values.");
          }
          $variation_combinations[$combination_key] = true;

          $var_name = implode(', ', $attr_strings);

          // Build custom attribute values for this variation
          $variation_custom_attrs = $this->build_square_custom_attribute_values($variation_obj, $square);

          $variation_data = [
            'type' => 'ITEM_VARIATION',
            'id' => $variation_temp_id,
            'item_variation_data' => [
              'sku' => $variation_obj->get_sku(),
              'name' => $var_name,
              'pricing_type' => 'FIXED_PRICING',
              'price_money' => [
                'amount' => $price_unit,
                'currency' => get_woocommerce_currency(),
              ],
              'item_option_values' => $variation_options,
              // Cast to a real boolean: WC_Product_Variation::managing_stock()
              // returns the string 'parent' (not a bool) when the variation
              // inherits stock management from its parent product, and Square's
              // batch-upsert rejects a non-boolean track_inventory with
              // EXPECTED_BOOLEAN. (bool) maps 'parent'/true → true, false → false.
              'track_inventory' => (bool) $variation_obj->managing_stock(),
              'sellable' => true,
              'stockable' => true,
              'upc' => $this->get_product_gtin($variation_obj),
            ],
            'present_at_all_locations' => true
          ];

          // Add custom attributes if variation has any
          if (!empty($variation_custom_attrs)) {
            $variation_data['custom_attribute_values'] = $variation_custom_attrs;
          }

          $product_data['item_data']['variations'][] = $variation_data;

          // 2. Figure out which array index we just appended.
          $last = array_key_last($product_data['item_data']['variations']);

          if (! empty($var_image_ids)) {
            $product_data['item_data']['variations'][$last]['item_variation_data']['image_ids'] = $var_image_ids;
          }
        }

        // Check if all variations were skipped (e.g., all marked skip_sync)
        if (empty($product_data['item_data']['variations'])) {
          DebugLogger::log('EXPORT', 'No valid variations to export - all may be marked skip_sync', [
            'product_id' => $product->get_id(),
            'product_name' => $product->get_name(),
            'total_children' => count($product->get_children()),
          ], 'error');
          throw new \Exception('No valid variations to export. All variations may be marked as "skip sync" or have no attributes.');
        }

        // Square supports up to 6 item_options
        $product_data['item_data']['item_options'] = array_slice($item_options_array, 0, 6);
      }

      if (!empty($fields_to_export['categories'])) {
        // Attach categories (all)
        $terms = get_the_terms($product->get_id(), 'product_cat');
        $categories_arr = [];
        $primary_square_cat_id = null;
        if (!empty($terms) && !is_wp_error($terms)) {
          // Set primary as deepest category (most specific, or only)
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
          $primary_square_cat_id = $this->find_square_category_by_term($primary_term);
          // fallback: create if not found
          if (!$primary_square_cat_id) {
            $primary_square_cat_id = $this->get_or_create_square_category($primary_term, $square);
          }
          $seen_cat_ids = [];
          foreach ($terms as $t) {
            $cat_id = $this->get_or_create_square_category($t, $square);
            if ($cat_id && !isset($seen_cat_ids[$cat_id])) {
              $categories_arr[] = ['id' => $cat_id];
              $seen_cat_ids[$cat_id] = true;
            }
          }
        }
        if (!empty($categories_arr)) {
          $product_data['item_data']['categories'] = $categories_arr;
        }
        // Set reporting category to primary (Square expects 'reporting_category_id')
        if (!empty($primary_square_cat_id)) {
          $product_data['item_data']['reporting_category']['id'] = $primary_square_cat_id;
        }
      }

      // Unset empty custom_attribute_values inside item_data
      if (isset($product_data['item_data']['custom_attribute_values']) && empty($product_data['item_data']['custom_attribute_values'])) {
        unset($product_data['item_data']['custom_attribute_values']);
      }
      return $product_data;
    } catch (\Exception $e) {
      DebugLogger::log('EXPORT', 'Exception in format_product_for_square', [
        'product_id' => $product->get_id(),
        'message' => $e->getMessage(),
      ], 'error');
      throw $e; // Re-throw to be caught by outer handler
    }
  }

  public function upload_product_images_to_square(\WC_Product $product, SquareHelper $square)
  {
    $all_image_ids = [];

    // Featured + gallery.
    $featured_id   = $product->get_image_id();
    $gallery_ids   = $product->get_gallery_image_ids();
    $all_image_ids = array_unique(array_merge(
      $featured_id ? [$featured_id] : [],
      $gallery_ids
    ));

    DebugLogger::log('EXPORT', 'Collecting product images', [
      'product_id' => $product->get_id(),
      'featured_id' => $featured_id,
      'gallery_ids' => $gallery_ids,
      'merged_unique_ids' => $all_image_ids,
    ], 'info');

    $square_image_ids = [];

    foreach ($all_image_ids as $wp_attach_id) {
      // ⇢ NEW: validate first
      if (!$this->is_valid_image($wp_attach_id, true, $product)) {
        DebugLogger::log('EXPORT', 'Skipping invalid image', [
          'wp_attach_id' => $wp_attach_id,
          'image_description' => Helpers::get_image_description($wp_attach_id, $product),
        ], 'warning');
        continue; // simply ignore bad images
      }

      $is_primary = ($wp_attach_id === $featured_id);
      DebugLogger::log('EXPORT', 'Uploading image to Square', [
        'wp_attach_id' => $wp_attach_id,
        'is_primary' => $is_primary,
      ], 'info');

      $sq_id = $this->upload_image_to_square($wp_attach_id, $square, $is_primary);

      DebugLogger::log('EXPORT', 'Image upload result', [
        'wp_attach_id' => $wp_attach_id,
        'square_image_id' => $sq_id,
        'already_in_list' => in_array($sq_id, $square_image_ids, true),
      ], $sq_id ? 'success' : 'warning');

      if ($sq_id && !in_array($sq_id, $square_image_ids, true)) {
        $square_image_ids[] = $sq_id;
      }
    }

    DebugLogger::log('EXPORT', 'Final image IDs for product', [
      'product_id' => $product->get_id(),
      'square_image_ids' => $square_image_ids,
      'count' => count($square_image_ids),
    ], 'info');

    // Ensure no duplicate Square image IDs
    return array_values(array_unique($square_image_ids));
  }

  public function upload_image_to_square($image_id, SquareHelper $square, $is_primary = false)
  {
    if (!$this->is_valid_image($image_id, /*log*/ false)) {
      return null;
    }

    global $wp_filesystem;

    if (empty($wp_filesystem)) {
      require_once ABSPATH . 'wp-admin/includes/file.php';
      WP_Filesystem();
    }

    $file_path = get_attached_file($image_id);
    $image_name = basename($file_path);

    if (!$file_path || !$wp_filesystem->exists($file_path)) {
      error_log("File does not exist for image ID {$image_id}: {$file_path}");
      return null;
    }

    // Check image cache: skip upload if file hasn't changed since last upload
    $file_fingerprint = @filemtime($file_path) . '_' . @filesize($file_path);
    $cached = get_post_meta($image_id, '_sws_square_image_cache', true);
    if (
      !empty($cached)
      && is_array($cached)
      && ($cached['fingerprint'] ?? '') === $file_fingerprint
      && !empty($cached['square_image_id'])
    ) {
      return $cached['square_image_id'];
    }

    $idempotency_key = wp_generate_uuid4();
    $token = $square->get_active_token();
    $settings = get_option('square-woo-sync_settings', []);
    $url = (isset($settings['environment']) && $settings['environment'] === 'sandbox')
      ? 'https://connect.squareupsandbox.com/v2/catalog/images'
      : 'https://connect.squareup.com/v2/catalog/images';

    $request_data = json_encode([
      'idempotency_key' => $idempotency_key,
      'image' => [
        'id' => '#img_' . wp_generate_uuid4(),
        'type' => 'IMAGE',
        'image_data' => [
          'caption' => 'Uploaded from Woo',
          'is_primary' => $is_primary
        ]
      ]
    ]);

    $post_fields = [
      'file' => new \CURLFile($file_path, mime_content_type($file_path), $image_name),
      'request' => $request_data
    ];

    $ch = curl_init();
    curl_setopt_array($ch, [
      CURLOPT_URL => $url,
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_POST => true,
      CURLOPT_POSTFIELDS => $post_fields,
      CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . esc_attr($token),
        'Accept: application/json',
        'Square-Version: 2024-09-19',
      ],
    ]);

    $response = curl_exec($ch);
    $error = curl_error($ch);
    curl_close($ch);

    if ($response === false) {
      error_log("Square image upload cURL error: $error");
      return null;
    }

    $decoded = json_decode($response, true);
    if (isset($decoded['image']['id'])) {
      $square_image_id = $decoded['image']['id'];

      // Cache the upload result keyed by file fingerprint
      update_post_meta($image_id, '_sws_square_image_cache', [
        'square_image_id' => $square_image_id,
        'fingerprint'     => $file_fingerprint,
        'uploaded_at'     => time(),
      ]);

      return $square_image_id;
    } else {
      error_log("Square image upload failed: " . $response);
    }
    return null;
  }

  private function load_square_categories(SquareHelper $square, $force_refresh = false)
  {
    // Reuse the cached list unless explicitly told to refresh. The cache is
    // kept warm by appending categories we create (see
    // get_or_create_square_category), so a single load per run is enough.
    if (!$force_refresh && $this->categories_loaded) {
      return $this->square_categories;
    }

    // Square's /catalog/list is paginated — it returns ~100 objects per page
    // plus a `cursor` when more exist. Fetching only the first page (the old
    // behaviour) made categories beyond page 1 invisible to name matching,
    // causing get_or_create_square_category to create duplicates. Walk every
    // page so the lookup table is complete.
    $all    = [];
    $cursor = null;
    do {
      $endpoint = '/catalog/list?types=CATEGORY' . ($cursor ? '&cursor=' . rawurlencode($cursor) : '');
      $resp = $square->square_api_request($endpoint, 'GET');

      if (empty($resp['success'])) {
        // Don't poison the cache or mark it loaded on a failed page — keep
        // whatever we had so callers can still match against it.
        error_log('[SquareWooSync] load_square_categories failed: ' . ($resp['error'] ?? 'unknown error'));
        return $this->square_categories;
      }

      foreach (($resp['data']['objects'] ?? []) as $object) {
        if (($object['type'] ?? '') !== 'CATEGORY') {
          continue;
        }
        // Menu categories aren't product categories — skip them so they can't
        // shadow a real product category during name matching.
        $category_type = $object['category_data']['category_type'] ?? 'REGULAR_CATEGORY';
        if ($category_type === 'MENU_CATEGORY') {
          continue;
        }
        $all[] = $object;
      }

      $cursor = $resp['data']['cursor'] ?? null;
    } while ($cursor);

    $this->square_categories = $all;
    $this->categories_loaded = true;
    return $this->square_categories;
  }

  private function build_ancestor_chain(\WP_Term $term, $taxonomy = 'product_cat')
  {
    $chain = [$term];
    $current = $term;
    while ($current->parent) {
      $parent = get_term($current->parent, $taxonomy);
      if ($parent && !is_wp_error($parent)) {
        array_unshift($chain, $parent);
        $current = $parent;
      } else {
        break;
      }
    }
    return $chain;
  }

  public function find_square_category_by_term(\WP_Term $term)
  {
    // Normalize the term name for comparison (trim and lowercase)
    $normalized_term = mb_strtolower(trim($term->name), 'UTF-8');
    
    foreach ($this->square_categories as $obj) {
      if ($obj['type'] === 'CATEGORY' && !empty($obj['category_data']['name'])) {
        // Normalize the Square category name for comparison
        $square_cat_name = mb_strtolower(trim($obj['category_data']['name']), 'UTF-8');
        
        // Check for exact match after normalization
        if ($square_cat_name === $normalized_term) {
          return $obj['id'];
        }
      }
    }
    return null;
  }

  public function get_or_create_square_category(\WP_Term $term, SquareHelper $square)
  {
    // Load the full category list once (paginated). We deliberately do NOT
    // force-refresh on every call: Square's catalog is eventually consistent,
    // so a category we just created may not appear in an immediately-following
    // list call — re-fetching here would drop it from the cache and create a
    // duplicate. Instead we append created categories to the cache below.
    $this->load_square_categories($square);
    $chain = $this->build_ancestor_chain($term);
    $parentSquareId = null;
    $finalSquareId = null;
    $count = count($chain);

    foreach ($chain as $i => $currentTerm) {
      // Check if category already exists in Square
      $found = $this->find_square_category_by_term($currentTerm);
      if ($found) {
        $parentSquareId = $found;
        if ($i === $count - 1) {
          $finalSquareId = $found;
        }
        continue;
      }

      $tempId = '#cat_' . wp_generate_uuid4();
      $isTopLevel = ($i === 0);
      $newCat = [
        'id' => $tempId,
        'type' => 'CATEGORY',
        'is_deleted' => false,
        'present_at_all_locations' => true,
        'category_data' => [
          'name' => $currentTerm->name,
          'is_top_level' => $isTopLevel,
          'category_type' => 'REGULAR_CATEGORY',
          'online_visibility' => true,
        ],
      ];
      if (!$isTopLevel && $parentSquareId) {
        $newCat['category_data']['parent_category'] = ['id' => $parentSquareId];
      }

      $resp = $square->square_api_request('/catalog/object', 'POST', [
        'idempotency_key' => wp_generate_uuid4(),
        'object' => $newCat,
      ]);
      if (!empty($resp['success']) && !empty($resp['data']['catalog_object'])) {
        $createdCat = $resp['data']['catalog_object'];
        $createdCatId = $createdCat['id'];
        $this->square_categories[] = $createdCat;
        $parentSquareId = $createdCatId;
        if ($i === $count - 1) {
          $finalSquareId = $createdCatId;
        }
      } else {
        error_log("Failed to create Square category for term: {$currentTerm->name}");
        return null;
      }
    }
    return $finalSquareId;
  }

  public function get_square_option_id($attr_name, &$square_options, $square, $attr_value_name)
  {
    // Strip pa_ prefix if present
    if (strpos($attr_name, 'pa_') === 0) {
      $attr_name = substr($attr_name, 3);
    }
    
    // Decode the attribute name if it's URL-encoded
    $attr_name = $this->decode_if_encoded($attr_name);
    
    // For multibyte string comparison, use mb_strtolower
    $attr_name_lower = function_exists('mb_strtolower') ? mb_strtolower($attr_name, 'UTF-8') : strtolower($attr_name);
    
    foreach ($square_options as $opt) {
      if (
        isset($opt['type']) &&
        $opt['type'] === 'ITEM_OPTION' &&
        !empty($opt['item_option_data']['name'])
      ) {
        $square_name = $opt['item_option_data']['name'];
        $decoded_name = $this->decode_if_encoded($square_name);
        $existing_name_lower = function_exists('mb_strtolower') ? mb_strtolower($decoded_name, 'UTF-8') : strtolower($decoded_name);
        
        if ($existing_name_lower === $attr_name_lower) {
          return $opt['id'];
        }
      }
    }
    
    $temp_option_id = '#opt_' . wp_generate_uuid4();
    $temp_value_id = '#optval_' . wp_generate_uuid4();

    $new_option = [
      'type' => 'ITEM_OPTION',
      'id' => $temp_option_id,
      'item_option_data' => [
        'name' => $attr_name,
        'show_colors' => false,
        'values' => [
          [
            'type' => 'ITEM_OPTION_VAL',
            'id' => $temp_value_id,
            'item_option_value_data' => [
              'item_option_id' => $temp_option_id,
              'name' => $attr_value_name,
            ]
          ]
        ]
      ]
    ];

    $resp = $square->square_api_request('/catalog/object', 'POST', [
      'idempotency_key' => wp_generate_uuid4(),
      'object' => $new_option
    ]);
    if (!empty($resp['data']['catalog_object'])) {
      $square_options[] = $resp['data']['catalog_object'];
      DebugLogger::log('EXPORT', 'Created new Square item option', [
        'attr_name' => $attr_name,
        'square_option_id' => $resp['data']['catalog_object']['id'],
      ], 'success');
      return $resp['data']['catalog_object']['id'];
    }
    $error_msg = $resp['error'] ?? 'Unknown error creating item option';
    DebugLogger::log('EXPORT', 'Square API failed to create item option', [
      'attr_name' => $attr_name,
      'attr_value_name' => $attr_value_name,
      'response' => $resp,
    ], 'error');
    throw new \Exception("Failed to create Square option '{$attr_name}': {$error_msg}");
  }

  /**
   * Return the Square ID for a value inside an Item Option, creating it only
   * when the value definitely doesn't exist.
   *
   * @param string        $square_option_id
   * @param string        $term_name
   * @param array<string> &$square_options  Cached options array (updated in-place)
   * @param SquareHelper  $square
   * @return string|null  Value ID or null on failure
   */
  public function get_square_option_value_id(
    string $square_option_id,
    string $term_name,
    array &$square_options,
    SquareHelper $square
  ): ?string {
    $needle = mb_strtolower(trim($term_name));

    // ── 1. Look for the value in our current cache ───────────────────────────
    foreach ($square_options as &$opt) {
      if ($opt['id'] !== $square_option_id) {
        continue;
      }

      foreach ($opt['item_option_data']['values'] ?? [] as $v) {
        $name = mb_strtolower(trim($v['item_option_value_data']['name'] ?? ''));
        if ($name === $needle) {
          return $v['id'];           // ← we already have it
        }
      }

      // ── 2. Refresh the option from Square (in case pagination hid values) ─
      $fresh = $square->square_api_request("/catalog/object/{$square_option_id}", 'GET');
      if (!empty($fresh['success']) && !empty($fresh['data']['object'])) {
        $opt = $fresh['data']['object']; // update the local cache

        foreach ($opt['item_option_data']['values'] ?? [] as $v) {
          $name = mb_strtolower(trim($v['item_option_value_data']['name'] ?? ''));
          if ($name === $needle) {
            return $v['id'];       // ← found after refresh
          }
        }
      }

      // ── 3. Create the value because it really does not exist ──────────────
      $temp_value_id = '#optval_' . wp_generate_uuid4();
      $new_value = [
        'type' => 'ITEM_OPTION_VAL',
        'id' => $temp_value_id,
        'item_option_value_data' => [
          'item_option_id' => $square_option_id,
          'name' => $term_name,
        ],
      ];

      $resp = $square->square_api_request(
        '/catalog/object',
        'POST',
        [
          'idempotency_key' => wp_generate_uuid4(),
          'object' => $new_value,
        ]
      );

      if (!empty($resp['success']) && !empty($resp['data']['catalog_object'])) {
        // push into the cache so subsequent calls see it
        $opt['item_option_data']['values'][] = $resp['data']['catalog_object'];
        DebugLogger::log('EXPORT', 'Created new Square option value', [
          'square_option_id' => $square_option_id,
          'term_name' => $term_name,
          'new_value_id' => $resp['data']['catalog_object']['id'],
        ], 'success');
        return $resp['data']['catalog_object']['id'];
      }

      $error_msg = $resp['error'] ?? 'Unknown error creating option value';
      DebugLogger::log('EXPORT', 'Square API failed to create option value', [
        'square_option_id' => $square_option_id,
        'term_name' => $term_name,
        'response' => $resp,
      ], 'error');
      throw new \Exception("Failed to create option value '{$term_name}': {$error_msg}");
    }

    DebugLogger::log('EXPORT', 'Option not found in local cache', [
      'square_option_id' => $square_option_id,
      'term_name' => $term_name,
      'cached_option_ids' => array_column($square_options, 'id'),
    ], 'error');
    throw new \Exception("Square option ID '{$square_option_id}' not found in cache for value '{$term_name}'");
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
    
    // Check if text contains URL-encoded pattern
    return preg_match('/%[0-9A-Fa-f]{2}/', $text)
      ? urldecode($text)
      : $text;
  }

  public function getSquareObjectById($data, $id)
  {
    if (!$data['success'] || empty($data['data']['objects']) || empty($data['data']['id_mappings'])) {
      return null;
    }
    $objectId = null;
    foreach ($data['data']['id_mappings'] as $mapping) {
      if ($mapping['client_object_id'] === $id || $mapping['object_id'] === $id) {
        $objectId = $mapping['object_id'];
        break;
      }
    }
    if (!$objectId) {
      return null;
    }
    foreach ($data['data']['objects'] as $obj) {
      if ($obj['id'] === $objectId) {
        return $obj;
      }
      if (!empty($obj['item_data']['variations'])) {
        foreach ($obj['item_data']['variations'] as $var) {
          if ($var['id'] === $objectId) {
            return $var;
          }
        }
      }
    }
    return null;
  }

  public function update_wc_product_with_square_ids($square_response)
  {
    DebugLogger::log('EXPORT', 'update_wc_product_with_square_ids called', [
      'success' => $square_response['success'] ?? false,
      'has_id_mappings' => !empty($square_response['data']['id_mappings']),
      'id_mappings_count' => isset($square_response['data']['id_mappings']) ? count($square_response['data']['id_mappings']) : 0,
      'has_objects' => !empty($square_response['data']['objects']),
      'objects_count' => isset($square_response['data']['objects']) ? count($square_response['data']['objects']) : 0,
      'data_keys' => isset($square_response['data']) ? array_keys($square_response['data']) : [],
    ], 'info');

    if ($square_response['success'] && !empty($square_response['data']['id_mappings'])) {
      foreach ($square_response['data']['id_mappings'] as $map) {
        DebugLogger::log('EXPORT', 'Processing id_mapping', [
          'client_object_id' => $map['client_object_id'] ?? 'N/A',
          'object_id' => $map['object_id'] ?? 'N/A',
        ], 'info');

        $wc_id = $this->wc_get_product_id_by_temp_id($map['client_object_id']);
        DebugLogger::log('EXPORT', 'Looked up WC product by temp ID', [
          'client_object_id' => $map['client_object_id'],
          'found_wc_id' => $wc_id,
        ], $wc_id ? 'info' : 'warning');

        if (!$wc_id) {
          continue;
        }
        $wc_product = wc_get_product($wc_id);
        if (!$wc_product) {
          DebugLogger::log('EXPORT', 'wc_get_product returned null', ['wc_id' => $wc_id], 'warning');
          continue;
        }

        $stored_temp_id = get_post_meta($wc_id, '_temporary_square_id', true);
        DebugLogger::log('EXPORT', 'Comparing temp IDs', [
          'wc_id' => $wc_id,
          'product_type' => $wc_product->get_type(),
          'stored_temp_id' => $stored_temp_id,
          'client_object_id' => $map['client_object_id'],
          'match' => ($stored_temp_id === $map['client_object_id']),
        ], 'info');

        if ($wc_product->is_type('variable')) {
          // main variable product
          if ($map['client_object_id'] === $stored_temp_id) {
            update_post_meta($wc_id, 'square_product_id', $map['object_id']);
            DebugLogger::log('EXPORT', 'Updated square_product_id for variable product', [
              'wc_id' => $wc_id,
              'square_product_id' => $map['object_id'],
            ], 'success');
          }
          // Check variations
          foreach ($wc_product->get_children() as $var_id) {
            $temp_id_var = get_post_meta($var_id, '_temporary_square_id', true);
            if ($temp_id_var === $map['client_object_id']) {
              update_post_meta($var_id, 'square_product_id', $map['object_id']);
              DebugLogger::log('EXPORT', 'Updated square_product_id for variation', [
                'var_id' => $var_id,
                'square_product_id' => $map['object_id'],
              ], 'success');
            }
          }
        } else {
          // Simple product
          // Check if this is the ITEM mapping (product temp ID)
          if ($map['client_object_id'] === $stored_temp_id) {
            update_post_meta($wc_id, 'square_product_id', $map['object_id']);
            DebugLogger::log('EXPORT', 'Updated square_product_id for simple product', [
              'wc_id' => $wc_id,
              'square_product_id' => $map['object_id'],
            ], 'success');

            // For a simple item, check if we can find the single variation ID
            $variation_obj = $this->getSquareObjectById($square_response, $map['object_id']);
            if (!empty($variation_obj['item_data']['variations'][0]['id'])) {
              $var_id = $variation_obj['item_data']['variations'][0]['id'];
              update_post_meta($wc_id, 'square_variation_id', $var_id);
              DebugLogger::log('EXPORT', 'Updated square_variation_id for simple product (from ITEM)', [
                'wc_id' => $wc_id,
                'square_variation_id' => $var_id,
              ], 'success');
            }
          }

          // Check if this is the ITEM_VARIATION mapping (variation temp ID)
          $stored_var_temp_id = get_post_meta($wc_id, '_temporary_square_variation_id', true);
          if ($stored_var_temp_id && $map['client_object_id'] === $stored_var_temp_id) {
            update_post_meta($wc_id, 'square_variation_id', $map['object_id']);
            DebugLogger::log('EXPORT', 'Updated square_variation_id for simple product (from variation mapping)', [
              'wc_id' => $wc_id,
              'square_variation_id' => $map['object_id'],
            ], 'success');
          }
        }
      }
    } else {
      DebugLogger::log('EXPORT', 'No id_mappings in Square response - cannot update product meta', [
        'success' => $square_response['success'] ?? false,
        'data_keys' => isset($square_response['data']) ? array_keys($square_response['data']) : [],
        'full_data' => $square_response['data'] ?? null,
      ], 'error');
      error_log("No valid id_mappings in the Square response to update local products.");
    }
  }

  private function wc_get_product_id_by_temp_id($temp_id)
  {
    global $wpdb;

    // First check _temporary_square_id (for products and variations)
    $sql = "
      SELECT pm.post_id
      FROM {$wpdb->postmeta} pm
      INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
      WHERE pm.meta_key = '_temporary_square_id'
        AND pm.meta_value = %s
        AND (p.post_type = 'product' OR p.post_type = 'product_variation')
      LIMIT 1
    ";
    $result = $wpdb->get_var($wpdb->prepare($sql, $temp_id));

    if ($result) {
      return $result;
    }

    // Also check _temporary_square_variation_id (for simple product variations)
    $sql = "
      SELECT pm.post_id
      FROM {$wpdb->postmeta} pm
      INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
      WHERE pm.meta_key = '_temporary_square_variation_id'
        AND pm.meta_value = %s
        AND p.post_type = 'product'
      LIMIT 1
    ";
    return $wpdb->get_var($wpdb->prepare($sql, $temp_id));
  }

  /**
   * Check whether a WordPress attachment can be sent to Square.
   *
   * @param  int              $image_id     Attachment ID.
   * @param  bool             $log_failure  Write a warning via Logger when invalid.
   * @param  \WC_Product|null $product      Optional product for context in log messages.
   * @return bool                           True = safe to upload.
   *
   * @phpstan-return bool
   */
  private function is_valid_image(int $image_id, bool $log_failure = true, $product = null): bool
  {
    $image_desc = Helpers::get_image_description($image_id, $product);
    $file = get_attached_file($image_id);
    if (!$file || !file_exists($file)) {
      $log_failure && Logger::log('warning', "Image {$image_desc} skipped – file missing.");
      return false;
    }

    // 250 MB in bytes.
    if (filesize($file) > 250 * 1024 * 1024) {
      $log_failure && Logger::log('warning', "Image {$image_desc} skipped – exceeds 250 MB.");
      return false;
    }

    $mime = wp_check_filetype($file)['type'] ?? '';
    $allowed = ['image/jpeg', 'image/pjpeg', 'image/png', 'image/gif'];
    if (!in_array($mime, $allowed, true)) {
      $log_failure && Logger::log('warning', "Image {$image_desc} skipped – unsupported type {$mime}.");
      return false;
    }

    return true;
  }
  
  /**
   * Build an array of Square-compatible custom_attribute_values for a Woo product.
   *
   * Custom attribute (metafield) mapping is a Pro feature; the free version
   * exports no custom attribute values.
   *
   * @param \WC_Product   $product
   * @param SquareHelper   $square   Square helper (used for cached definitions)
   * @return array<int,array<string,mixed>>
   */
  public function build_square_custom_attribute_values(\WC_Product $product, SquareHelper $square): array
  {
    return [];
  }

  /**
   * Get GTIN/UPC from WooCommerce product with fallback priority.
   *
   * Priority: get_global_unique_id() (WC native) → _wpm_gtin_code (Product GTIN plugin)
   *
   * @param \WC_Product $product Product or variation object.
   * @return string GTIN/UPC value or empty string if not found.
   */
  private function get_product_gtin(\WC_Product $product): string
  {
    // Priority 1: WooCommerce native getter method (WC 3.2+)
    if (method_exists($product, 'get_global_unique_id')) {
      $gtin = $product->get_global_unique_id();
      if (!empty($gtin)) {
        return (string) $gtin;
      }
    }

    // Priority 2: Product GTIN plugin compatibility field
    $gtin = $product->get_meta('_wpm_gtin_code', true);

    // Return empty string if no GTIN found
    return !empty($gtin) ? (string) $gtin : '';
  }
}

