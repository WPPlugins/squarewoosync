<?php

namespace Pixeldev\SquareWooSync\Woo;

use Pixeldev\SquareWooSync\Logger\Logger;
use Pixeldev\SquareWooSync\Logger\DebugLogger;
use Pixeldev\SquareWooSync\Square\SquareHelper;
use Pixeldev\SquareWooSync\Woo\WooImport;
use Pixeldev\SquareWooSync\Common\Helpers;

if (!defined('ABSPATH')) {
  exit; // Exit if accessed directly
}

/**
 * Class to handle WooCommerce product interactions.
 */
class SyncProduct
{
  private $square_categories = [];

  /**
   * True once the full (paginated) Square category list has been loaded for
   * this instance. See WooImport for the rationale — avoids pagination misses
   * and eventual-consistency duplicates when matching/creating categories.
   *
   * @var bool
   */
  private $categories_loaded = false;

  /**
   * In-memory cache for wc_get_product() calls during a single sync operation.
   * Prevents loading the same variation product 3-4 times across the flow.
   *
   * @var array<int, \WC_Product|null>
   */
  private $product_cache = [];

  /**
   * Get a WooCommerce product with in-memory caching.
   *
   * @param int $id Product/variation ID.
   * @return \WC_Product|null
   */
  private function get_cached_product(int $id): ?\WC_Product
  {
    if (!array_key_exists($id, $this->product_cache)) {
      $product = wc_get_product($id);
      $this->product_cache[$id] = $product ?: null;
    }
    return $this->product_cache[$id];
  }

  /**
   * Register all WordPress / WooCommerce hooks used by this class.
   *
   * @return void
   */
  public function init()
  {
    if (class_exists('WooCommerce')) {

      // Single product syncing and exporting meta box & functions
      add_action('add_meta_boxes', array($this, 'add_sync_meta_box'));
      add_action('edit_form_after_title', array($this, 'render_after_title_meta_boxes'));
      add_action('admin_post_sync_to_square', array($this, 'handle_sync_to_square'));
      add_action('admin_post_export_to_square', array($this, 'handle_export_to_square'));
      add_action('admin_footer', array($this, 'add_ajax_script'));
      add_action('wp_ajax_sync_to_square', array($this, 'handle_ajax_sync_to_square'));
      add_action('wp_ajax_export_to_square', array($this, 'handle_ajax_export_to_square'));
      add_action('wp_ajax_sws_view_square_product', array($this, 'handle_ajax_view_square_product'));
      add_action('wp_ajax_sws_unlink_square_product', array($this, 'handle_ajax_unlink_square_product'));
      add_action('wp_ajax_sws_search_square_matches', array($this, 'handle_ajax_search_square_matches'));
      add_action('wp_ajax_sws_link_square_match', array($this, 'handle_ajax_link_square_match'));

      // Public action hook for programmatic product sync to Square
      add_action('squarewoosync_sync_product_to_square', array($this, 'handle_programmatic_sync'), 10, 2);
    }
  }

  /**
   * Handle programmatic product sync to Square.
   *
   * This is a public action hook that developers can use to trigger a sync
   * for a specific product programmatically.
   *
   * Usage:
   *   do_action('squarewoosync_sync_product_to_square', $product_id);
   *   do_action('squarewoosync_sync_product_to_square', $product_id, ['stock' => true, 'price' => true]);
   *
   * @param int   $product_id     WooCommerce product ID to sync.
   * @param array $fields_to_sync Optional. Specific fields to sync. Default syncs all fields.
   *                              Supported keys: stock, title, description, price, sku, images, categories, metafields
   * @return void
   */
  public function handle_programmatic_sync($product_id, $fields_to_sync = [])
  {
    $product_id = absint($product_id);

    if (!$product_id) {
      DebugLogger::log('PROGRAMMATIC_SYNC', 'Invalid product ID provided', [
        'product_id' => $product_id,
      ], 'error');
      return;
    }

    $product = wc_get_product($product_id);

    if (!$product instanceof \WC_Product) {
      DebugLogger::log('PROGRAMMATIC_SYNC', 'Product not found', [
        'product_id' => $product_id,
      ], 'error');
      return;
    }

    $square_product_id = get_post_meta($product_id, 'square_product_id', true);

    if (!$square_product_id) {
      DebugLogger::log('PROGRAMMATIC_SYNC', 'Product not linked to Square - cannot sync', [
        'product_id' => $product_id,
        'product_name' => $product->get_name(),
      ], 'warning');
      return;
    }

    // Default: sync all fields
    $data_to_import = [
      'stock'       => true,
      'title'       => true,
      'description' => true,
      'price'       => true,
      'sku'         => true,
      'images'      => true,
      'categories'  => true,
      'metafields'  => true,
    ];

    // If specific fields provided, use only those
    if (!empty($fields_to_sync)) {
      $data_to_import = array_merge(
        array_fill_keys(array_keys($data_to_import), false),
        array_intersect_key($fields_to_sync, $data_to_import)
      );
    }

    DebugLogger::log('PROGRAMMATIC_SYNC', 'Syncing product to Square', [
      'product_id' => $product_id,
      'product_name' => $product->get_name(),
      'square_product_id' => $square_product_id,
      'fields' => array_keys(array_filter($data_to_import)),
    ], 'info');

    $result = $this->on_product_update($product_id, $data_to_import, true);

    if (is_wp_error($result)) {
      DebugLogger::log('PROGRAMMATIC_SYNC', 'Sync failed', [
        'product_id' => $product_id,
        'error' => $result->get_error_message(),
      ], 'error');
    } else {
      DebugLogger::log('PROGRAMMATIC_SYNC', 'Sync completed', [
        'product_id' => $product_id,
        'result' => $result,
      ], 'info');
    }
  }

  /**
   * Lazily fetch and cache the full list of Square categories for the account.
   *
   * @param \Pixeldev\SquareWooSync\Square\SquareHelper $square  Square API helper instance.
   * @param bool $force_refresh                            Force refresh the cache from Square API.
   * @return array<array<string,mixed>>                    Array of raw Square CATEGORY objects.
   */
  private function load_square_categories($square, $force_refresh = false)
  {
    // Reuse the cached list unless explicitly told to refresh. The cache is
    // kept warm by appending categories we create (see
    // get_or_create_square_category), so a single load per run is enough.
    if (!$force_refresh && $this->categories_loaded) {
      return $this->square_categories;
    }

    // Square's /catalog/list is paginated — it returns ~100 objects per page
    // plus a `cursor` when more exist. Fetching only the first page made
    // categories beyond page 1 invisible to name matching, causing
    // get_or_create_square_category to create duplicates. Walk every page.
    $all    = [];
    $cursor = null;
    do {
      $endpoint = '/catalog/list?types=CATEGORY' . ($cursor ? '&cursor=' . rawurlencode($cursor) : '');
      $response = $square->square_api_request($endpoint, 'GET');

      if (empty($response['success'])) {
        error_log('[SquareWooSync] load_square_categories failed: ' . ($response['error'] ?? 'unknown error'));
        return $this->square_categories;
      }

      foreach (($response['data']['objects'] ?? []) as $object) {
        if (($object['type'] ?? '') !== 'CATEGORY') {
          continue;
        }
        $category_type = $object['category_data']['category_type'] ?? 'REGULAR_CATEGORY';
        if ($category_type === 'MENU_CATEGORY') {
          continue;
        }
        $all[] = $object;
      }

      $cursor = $response['data']['cursor'] ?? null;
    } while ($cursor);

    $this->square_categories = $all;
    $this->categories_loaded = true;
    return $this->square_categories;
  }

  /**
   * Locate an existing Square category whose name matches the given Woo term.
   *
   * @param \WP_Term $term  WooCommerce product category term.
   * @return string|null    Square category ID on success, null when not found.
   */
  private function find_square_category_by_term(\WP_Term $term)
  {
    // Normalize the term name for comparison (trim and lowercase)
    $normalized_term = mb_strtolower(trim($term->name), 'UTF-8');
    
    foreach ($this->square_categories as $catObj) {
      if ($catObj['type'] === 'CATEGORY' && !empty($catObj['category_data']['name'])) {
        // Normalize the Square category name for comparison
        $square_cat_name = mb_strtolower(trim($catObj['category_data']['name']), 'UTF-8');
        
        // Check for exact match after normalization
        if ($square_cat_name === $normalized_term) {
          return $catObj['id']; // Return just the category ID
        }
      }
    }
    return null;
  }

  /**
   * Build an ordered list of ancestors for a taxonomy term, starting from
   * the root parent down to the supplied term.
   *
   * @param \WP_Term $term           Starting term.
   * @param string   $taxonomy       Taxonomy slug; defaults to 'product_cat'.
   * @return array<\WP_Term>         Ordered term chain (root → child).
   */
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

  /**
   * Ensure a given Woo category exists in Square and return its Square ID.
   *
   * @param \WP_Term                                               $term    Woo category term.
   * @param \Pixeldev\SquareWooSync\Square\SquareHelper         $square  Square API helper.
   * @return string|null                                                   Square category ID or null on failure.
   */
  private function get_or_create_square_category(\WP_Term $term, $square)
  {
    // Load the full category list once (paginated). We deliberately do NOT
    // force-refresh on every call: Square's catalog is eventually consistent,
    // so a category we just created may not appear in an immediately-following
    // list call — re-fetching here would drop it and create a duplicate.
    $this->load_square_categories($square);
    $chain = $this->build_ancestor_chain($term);

    $parentSquareId = null;
    $finalSquareId  = null;

    foreach ($chain as $index => $currentTerm) {
      // Check if category already exists in Square
      $foundId = $this->find_square_category_by_term($currentTerm);
      if ($foundId) {
        // Already exists
        $parentSquareId = $foundId;
        $finalSquareId = $foundId;
        continue;
      }

      // Create a new category
      $tempId = '#cat_' . wp_generate_uuid4();
      $isTopLevel = ($index === 0);

      $newCategoryObject = [
        'id'                        => $tempId,
        'type'                      => 'CATEGORY',
        'is_deleted'               => false,
        'present_at_all_locations' => true,
        'category_data'            => [
          'name'          => $currentTerm->name,
          'is_top_level'  => $isTopLevel,
          'category_type' => 'REGULAR_CATEGORY',
          'online_visibility' => true,
        ]
      ];

      if (!$isTopLevel && $parentSquareId) {
        $newCategoryObject['category_data']['parent_category'] = [
          'id' => $parentSquareId
        ];
      }

      $createResponse = $square->square_api_request('/catalog/object', 'POST', [
        'idempotency_key' => wp_generate_uuid4(),
        'object'          => $newCategoryObject
      ]);

      if (!empty($createResponse['success']) && !empty($createResponse['data']['catalog_object'])) {
        $createdCat = $createResponse['data']['catalog_object'];
        $createdCatId = $createdCat['id'];
        $this->square_categories[] = $createdCat; // push to local cache
        $parentSquareId = $createdCatId;
        $finalSquareId  = $createdCatId;
      } else {
        error_log("Failed to create Square category for term: {$currentTerm->name}");
        return null;
      }
    }

    return $finalSquareId;
  }


  /**
   * Upload a WordPress attachment to Square's catalog as an IMAGE object.
   * Delegates to WooImport::upload_image_to_square() which includes caching.
   *
   * @param int|string                                             $image_id    Attachment ID.
   * @param \Pixeldev\SquareWooSync\Square\SquareHelper         $square      Square API helper.
   * @param bool                                                   $is_primary  Mark as primary image for an item.
   * @return string|null                                                         New Square image ID on success.
   */
  public function upload_image_to_square($image_id, $square, $is_primary = false)
  {
    $woo_import = new WooImport();
    return $woo_import->upload_image_to_square($image_id, $square, $is_primary);
  }

  /**
   * Upload the featured image and any gallery images for a product to Square.
   *
   * @param \WC_Product                                             $product  WooCommerce product.
   * @param \Pixeldev\SquareWooSync\Square\SquareHelper          $square   Square API helper.
   * @return array<string>                                                    List of Square image IDs (may be empty).
   */
  public function upload_product_images_to_square(\WC_Product $product, $square)
  {
    $image_ids = [];

    // featured (main) image
    $main_id = $product->get_image_id();
    if ($main_id) {
      // Check if image format is supported before uploading
      $file = get_attached_file($main_id);
      if ($file && file_exists($file)) {
        $mime = wp_check_filetype($file)['type'];
        if (in_array($mime, ['image/jpeg', 'image/pjpeg', 'image/png', 'image/gif'], true)) {
          $square_image_id = $this->upload_image_to_square($main_id, $square, true);
          if ($square_image_id) {
            $image_ids[] = $square_image_id;
          }
        } else {
          $image_desc = Helpers::get_image_description($main_id, $product);
          Logger::log('warning', "Skipping main image {$image_desc} – unsupported format: {$mime}");
        }
      }
    }

    // gallery
    $gallery_ids = $product->get_gallery_image_ids();
    foreach ($gallery_ids as $gallery_id) {
      // Check if image format is supported before uploading
      $file = get_attached_file($gallery_id);
      if ($file && file_exists($file)) {
        $mime = wp_check_filetype($file)['type'];
        if (in_array($mime, ['image/jpeg', 'image/pjpeg', 'image/png', 'image/gif'], true)) {
          $square_gal_id = $this->upload_image_to_square($gallery_id, $square, false);
          if ($square_gal_id) {
            $image_ids[] = $square_gal_id;
          }
        } else {
          $image_desc = Helpers::get_image_description($gallery_id, $product);
          Logger::log('warning', "Skipping gallery image {$image_desc} – unsupported format: {$mime}");
        }
      }
    }

    return $image_ids;
  }

  /**
   * Convert Woo category assignments into Square’s `item_data.categories` format.
   *
   * @param \WC_Product                                             $product  Woo product.
   * @param \Pixeldev\SquareWooSync\Square\SquareHelper          $square   Square helper.
   * @return array<int,array{id:string,ordinal:int}>                         Square category mapping.
   */
  public function build_square_category_array(\WC_Product $product, $square)
  {
    $cats = get_the_terms($product->get_id(), 'product_cat');
    if (empty($cats) || is_wp_error($cats)) {
      return [];
    }

    $categoryEntries = [];
    $ordinal = 1;
    foreach ($cats as $term) {
      $squareCatId = $this->get_or_create_square_category($term, $square);
      if ($squareCatId) {
        $categoryEntries[] = [
          'id' => $squareCatId,
          'ordinal' => $ordinal++
        ];
      }
    }

    return $categoryEntries;
  }

  /**
   * Add “Sync with Square” metabox on the single product edit screen.
   *
   * @return void
   */
  public function add_sync_meta_box()
  {
    add_meta_box(
      'sws_sync_square',
      'Sync with Square',
      array($this, 'sync_meta_box_html'),
      'product',
      'side',
      'high'
    );

    add_meta_box(
      'sws_square_link_status',
      'Square Link Status',
      array($this, 'square_link_status_html'),
      'product',
      'after_title',
      'high'
    );
  }

  /**
   * Output metaboxes registered in the custom 'after_title' context
   * so they render directly below the post title field.
   *
   * @param \WP_Post $post Current post object.
   * @return void
   */
  public function render_after_title_meta_boxes($post)
  {
    if ('product' !== $post->post_type) {
      return;
    }
    do_meta_boxes(get_current_screen(), 'after_title', $post);
  }

  /**
   * Enqueue the metabox JavaScript that powers AJAX export & sync actions.
   *
   * @return void
   */
  public function add_ajax_script()
  {
    $screen = get_current_screen();
    if ('product' !== $screen->id) {
      return;
    }

    $js_file_path = plugin_dir_path(SQUAREWOOSYNC_FILE) . 'assets/js/sync-metabox.js';
    $js_file_url  = plugins_url('', SQUAREWOOSYNC_FILE) . '/assets/js/sync-metabox.js';
    $js_version   = file_exists($js_file_path) ? filemtime($js_file_path) : \SquareWooSync::VERSION;

    wp_enqueue_script('sws-custom-script', $js_file_url, array('jquery'), $js_version, true);
    wp_localize_script('sws-custom-script', 'swsAjax', array(
      'ajaxurl' => admin_url('admin-ajax.php'),
      'nonce'   => wp_create_nonce('sws_ajax_nonce'),
    ));
  }

  /**
   * AJAX handler: export a single WooCommerce product to Square.
   * Sends a JSON response and terminates execution.
   *
   * @return void
   */
  public function handle_ajax_export_to_square()
  {
    DebugLogger::log('EXPORT', '=== Single Product Export Started ===', [], 'info');

    check_ajax_referer('sws_ajax_nonce', 'nonce');

    $product_id = isset($_POST['product_id']) ? intval($_POST['product_id']) : 0;
    $product    = wc_get_product($product_id);

    // Grab which fields to export
    $export_fields = isset($_POST['export_fields']) ? (array) $_POST['export_fields'] : [];

    DebugLogger::log('EXPORT', 'Export request received', [
      'product_id' => $product_id,
      'export_fields' => $export_fields,
      'product_exists' => $product ? 'yes' : 'no',
      'product_name' => $product ? $product->get_name() : 'N/A',
      'product_type' => $product ? $product->get_type() : 'N/A',
    ], 'info');

    // If not provided, or empty, default to "images" and "categories" = true
    $include_images     = (empty($export_fields) || in_array('images', $export_fields, true));
    $include_categories = (empty($export_fields) || in_array('categories', $export_fields, true));

    $uniqueProcessId = wp_generate_uuid4();

    if (!$product_id || !$product) {
      DebugLogger::log('EXPORT', 'Invalid product ID or product not found', [
        'product_id' => $product_id,
      ], 'error');
      wp_send_json_error(['message' => 'Invalid product ID.']);
    }

    // Create an instance of your exporter
    $exporter = new WooImport();

    // Pass an array or object describing which fields to export
    // The '1' in your code means $exportSynced = 1 (that's your existing param).
    // We'll add a new 5th param: $fields_to_export
    $fields_to_export = [
      'images'     => $include_images,
      'categories' => $include_categories,
    ];

    DebugLogger::log('EXPORT', 'Calling import_products', [
      'process_id' => $uniqueProcessId,
      'fields_to_export' => $fields_to_export,
      'include_images' => $include_images,
      'include_categories' => $include_categories,
    ], 'info');

    // Modify import_products() to accept $fields_to_export
    $result = $exporter->import_products($uniqueProcessId, [$product], 1, 50, $fields_to_export);

    DebugLogger::log('EXPORT', 'import_products completed', [
      'is_wp_error' => is_wp_error($result) ? 'yes' : 'no',
      'result_type' => gettype($result),
      'has_failures' => is_array($result) && !empty($result['failures']) ? 'yes' : 'no',
      'has_responses' => is_array($result) && !empty($result['square_responses']) ? 'yes' : 'no',
      'failures_count' => is_array($result) && isset($result['failures']) ? count($result['failures']) : 0,
      'responses_count' => is_array($result) && isset($result['square_responses']) ? count($result['square_responses']) : 0,
    ], 'info');

    // Attempt to sync inventory
    DebugLogger::log('EXPORT', 'Attempting inventory sync', [], 'info');
    $exporter->update_square_inventory_counts([$product]);
    DebugLogger::log('EXPORT', 'Inventory sync completed', [], 'info');

    if (is_wp_error($result)) {
      DebugLogger::log('EXPORT', 'Export failed with WP_Error', [
        'error_code' => $result->get_error_code(),
        'error_message' => $result->get_error_message(),
        'error_data' => $result->get_error_data(),
      ], 'error');
      wp_send_json_error([
        'message' => $result->get_error_message()
      ]);
    }

    // Now $result is an array with 'failures' + 'square_responses'
    if (!empty($result['failures'])) {
      $fail = $result['failures'][0]; // single product, so handle the first
      $errors_str = implode('; ', $fail['errors']);
      DebugLogger::log('EXPORT', 'Export failed with validation/formatting errors', [
        'product_id' => $fail['product_id'] ?? $product_id,
        'title' => $fail['title'] ?? 'N/A',
        'errors' => $fail['errors'],
      ], 'error');
      wp_send_json_error([
        'message' => "Failed to export: {$errors_str}"
      ]);
    }

    // Check square_responses
    if (!empty($result['square_responses'])) {
      DebugLogger::log('EXPORT', 'Processing Square responses', [
        'response_count' => count($result['square_responses']),
      ], 'info');

      foreach ($result['square_responses'] as $respIdx => $resp) {
        DebugLogger::log('EXPORT', 'Square response details', [
          'response_index' => $respIdx,
          'success' => $resp['success'] ?? false,
          'has_objects' => !empty($resp['data']['objects']),
          'objects_count' => isset($resp['data']['objects']) ? count($resp['data']['objects']) : 0,
          'error' => $resp['error'] ?? null,
          'raw_response_keys' => is_array($resp) ? array_keys($resp) : 'not_array',
        ], 'debug');

        if (!empty($resp['success']) && !empty($resp['data']['objects'])) {
          foreach ($resp['data']['objects'] as $object) {
            DebugLogger::log('EXPORT', 'Processing object', [
              'object_type' => $object['type'] ?? 'unknown',
              'object_id' => $object['id'] ?? 'N/A',
              'has_item_data' => isset($object['item_data']) ? 'yes' : 'no',
              'item_name' => $object['item_data']['name'] ?? 'N/A',
            ], 'debug');

            if ($object['type'] === 'ITEM' && isset($object['item_data']['name'])) {
              DebugLogger::log('EXPORT', 'Export successful!', [
                'product_id' => $product_id,
                'product_name' => $product->get_title(),
                'square_item_id' => $object['id'] ?? 'N/A',
              ], 'success');
              Logger::log(
                'success',
                'Product exported and linked to Square: ' . $product->get_title(),
                ['product_id' => $product_id]
              );
              wp_send_json_success([
                'message' => 'Successfully exported and linked product to Square.'
              ]);
            }
          }
        }
      }
      // If we never found a success
      DebugLogger::log('EXPORT', 'No valid ITEM object found in responses', [
        'full_responses' => $result['square_responses'],
      ], 'error');
      wp_send_json_error([
        'message' => 'Failed to export: no valid ITEM object found.'
      ]);
    }

    // If we got here, no responses
    DebugLogger::log('EXPORT', 'No Square responses received', [
      'full_result' => $result,
    ], 'error');
    wp_send_json_error([
      'message' => 'Unexpected response format or no Square responses.'
    ]);
  }

  /**
   * AJAX: search Square's live catalog for potential matches by title and SKU.
   *
   * Returns a flat list of unique Square ITEM objects with summarised variation
   * data ready for the match dialog to render.
   *
   * @return void
   */
  public function handle_ajax_search_square_matches()
  {
    check_ajax_referer('sws_ajax_nonce', 'nonce');

    if (!current_user_can('edit_products')) {
      wp_send_json_error(['message' => 'Insufficient permissions.'], 403);
    }

    $product_id = isset($_POST['product_id']) ? intval($_POST['product_id']) : 0;
    $product    = $product_id ? wc_get_product($product_id) : null;

    if (!$product) {
      wp_send_json_error(['message' => 'Invalid product.']);
    }

    // Build search terms from product title + SKU(s)
    $title = trim((string) $product->get_name());
    $skus  = [];
    $primary_sku = trim((string) $product->get_sku());
    if ($primary_sku !== '') {
      $skus[] = $primary_sku;
    }
    if ($product->is_type('variable')) {
      foreach ($product->get_children() as $child_id) {
        $child = wc_get_product($child_id);
        if ($child) {
          $child_sku = trim((string) $child->get_sku());
          if ($child_sku !== '') {
            $skus[] = $child_sku;
          }
        }
      }
    }
    $skus = array_values(array_unique($skus));

    $square = new \Pixeldev\SquareWooSync\Square\SquareInventory();

    $by_id   = [];
    $matched = function ($item, $reason) use (&$by_id) {
      if (empty($item['id']) || ($item['type'] ?? '') !== 'ITEM') {
        return;
      }
      $id = $item['id'];
      if (!isset($by_id[$id])) {
        $by_id[$id] = ['item' => $item, 'reasons' => []];
      }
      if (!in_array($reason, $by_id[$id]['reasons'], true)) {
        $by_id[$id]['reasons'][] = $reason;
      }
    };

    // 1) Search by title text_filter
    if ($title !== '') {
      $resp = $square->square_api_request('/catalog/search-catalog-items', 'POST', [
        'text_filter'   => $title,
        'limit'         => 25,
        'product_types' => ['REGULAR'],
      ]);
      if (!empty($resp['success']) && !empty($resp['data']['items'])) {
        foreach ($resp['data']['items'] as $item) {
          $matched($item, 'title');
        }
      }
    }

    // 2) Search by SKU. text_filter matches both names and variation SKUs.
    foreach ($skus as $sku_term) {
      $resp = $square->square_api_request('/catalog/search-catalog-items', 'POST', [
        'text_filter'   => $sku_term,
        'limit'         => 25,
        'product_types' => ['REGULAR'],
      ]);
      if (!empty($resp['success']) && !empty($resp['data']['items'])) {
        foreach ($resp['data']['items'] as $item) {
          $matched($item, 'sku');
        }
      }
    }

    // Format results for the UI
    $results = [];
    foreach ($by_id as $id => $entry) {
      $item       = $entry['item'];
      $item_data  = $item['item_data'] ?? [];
      $variations = [];
      if (!empty($item_data['variations']) && is_array($item_data['variations'])) {
        foreach ($item_data['variations'] as $v) {
          $vd = $v['item_variation_data'] ?? [];
          $price = '';
          if (!empty($vd['price_money']['amount'])) {
            $price = number_format(((int) $vd['price_money']['amount']) / 100, 2);
          }
          $variations[] = [
            'id'    => $v['id'] ?? '',
            'name'  => $vd['name'] ?? '',
            'sku'   => $vd['sku'] ?? '',
            'price' => $price,
          ];
        }
      }
      $results[] = [
        'id'              => $id,
        'name'            => $item_data['name'] ?? '(unnamed)',
        'description'     => isset($item_data['description']) ? wp_strip_all_tags((string) $item_data['description']) : '',
        'variation_count' => count($variations),
        'variations'      => $variations,
        'matched_by'      => $entry['reasons'],
        'is_archived'     => !empty($item_data['is_archived']),
      ];
    }

    // Filter out items already linked to ANY Woo product so users don't double-link
    $linked_ids = [];
    if (!empty($results)) {
      global $wpdb;
      $ids = array_map(function ($r) {
        return $r['id'];
      }, $results);
      $placeholders = implode(',', array_fill(0, count($ids), '%s'));
      $sql = $wpdb->prepare(
        "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = 'square_product_id' AND meta_value IN ($placeholders)",
        $ids
      );
      $linked_ids = array_flip((array) $wpdb->get_col($sql));
    }
    foreach ($results as &$r) {
      $r['already_linked'] = isset($linked_ids[$r['id']]);
    }
    unset($r);

    wp_send_json_success([
      'query'   => ['title' => $title, 'skus' => $skus],
      'count'   => count($results),
      'results' => $results,
    ]);
  }

  /**
   * AJAX: link a WooCommerce product to an existing Square catalog item.
   *
   * Sets the same meta keys used by the import flow:
   *   - simple product: square_product_id (ITEM id) + square_variation_id
   *
   * Variable products are rejected — that's a Pro feature.
   *
   * @return void
   */
  public function handle_ajax_link_square_match()
  {
    check_ajax_referer('sws_ajax_nonce', 'nonce');

    if (!current_user_can('edit_products')) {
      wp_send_json_error(['message' => 'Insufficient permissions.'], 403);
    }

    $product_id      = isset($_POST['product_id']) ? intval($_POST['product_id']) : 0;
    $square_item_id  = isset($_POST['square_item_id']) ? sanitize_text_field(wp_unslash($_POST['square_item_id'])) : '';
    $product         = $product_id ? wc_get_product($product_id) : null;

    if (!$product || $square_item_id === '') {
      wp_send_json_error(['message' => 'Invalid product or Square item id.']);
    }

    if ($product->is_type('variable') || $product->is_type('variation')) {
      wp_send_json_error(['message' => 'Variable products require SquareSync Pro']);
    }

    if (!empty(get_post_meta($product_id, 'square_product_id', true))) {
      wp_send_json_error(['message' => 'This product is already linked to a Square item.']);
    }

    $helper = new SquareHelper();
    $resp   = $helper->get_square_item_details($square_item_id);

    // get_square_item_details returns the raw API "data" envelope on success
    // ({"object": {...}, ...}), or an array with success=false on failure.
    if (isset($resp['success']) && $resp['success'] === false) {
      wp_send_json_error(['message' => 'Could not load Square item: ' . ($resp['error'] ?? 'unknown')]);
    }

    $square_object = $resp['object'] ?? null;
    if (!$square_object || ($square_object['type'] ?? '') !== 'ITEM') {
      wp_send_json_error(['message' => 'Square item not found or not an ITEM type.']);
    }

    $square_variations = $square_object['item_data']['variations'] ?? [];
    if (empty($square_variations)) {
      wp_send_json_error(['message' => 'Square item has no variations.']);
    }

    // Simple product: ITEM id + first matching ITEM_VARIATION id
    $simple_sku = (string) $product->get_sku();
    $variation_id = '';
    if ($simple_sku !== '') {
      foreach ($square_variations as $sv) {
        if (($sv['item_variation_data']['sku'] ?? '') === $simple_sku) {
          $variation_id = $sv['id'] ?? '';
          break;
        }
      }
    }
    if ($variation_id === '') {
      $variation_id = $square_variations[0]['id'] ?? '';
    }

    update_post_meta($product_id, 'square_product_id', $square_item_id);
    if ($variation_id !== '') {
      update_post_meta($product_id, 'square_variation_id', $variation_id);
    }

    Logger::log('success', 'Product matched to existing Square item: ' . $product->get_title(), [
      'product_id'         => $product_id,
      'square_item_id'     => $square_item_id,
      'square_variation_id' => $variation_id,
    ]);

    wp_send_json_success([
      'message' => 'Linked to Square item.',
    ]);
  }

  /**
   * Delete the linked Square item/variation when a Woo product is deleted,
   * if the plugin setting `wooAuto.autoDeleteProduct` is enabled.
   *
   * @param int $post_id  WordPress post (product) ID being deleted.
   * @return void
   */
  public function delete_square_product($post_id)
  {
    // Check if the post type is 'product'
    if (get_post_type($post_id) === 'product') {

      // Get the current settings
      $current_settings = get_option('square-woo-sync_settings', []);

      // Check if auto product deletion is enabled in the settings
      if (!empty($current_settings) && !empty($current_settings['wooAuto']['autoDeleteProduct']) && $current_settings['wooAuto']['autoDeleteProduct'] === true) {

        // Get the square_product_id from post meta
        $square_product_id = get_post_meta($post_id, 'square_product_id', true);

        if ($square_product_id) {
          $product = wc_get_product($post_id);
          $product_name = $product ? $product->get_name() : 'Unknown Product';


          $square_helper = new SquareHelper();
          $uniqueProcessId = wp_generate_uuid4();

          try {
            // Log the initiation of the deletion process
            Logger::log('info', 'Initiating deletion of Square product ' . $product_name, array(
              'product_id' => $post_id,
              'product_name' => $product_name,
              'square_product_id' => $square_product_id,
              'process_id' => $uniqueProcessId
            ));

            // Send a request to the Square API to delete the product
            $response = $square_helper->square_api_request("/catalog/object/" . $square_product_id, 'DELETE');

            if (!$response['success']) {
              // Log the error if the deletion failed
              Logger::log('error', 'Failed to delete ' . $product_name . ' from Square library', array(
                'product_id' => $post_id,
                'product_name' => $product_name,
                'square_product_id' => $square_product_id,
                'error_message' => $response['error'],
                'parent_id' => $uniqueProcessId
              ));
            } else {
              // Log the success if the deletion was successful
              Logger::log('success', 'Successfully deleted ' . $product_name . ' from Square library', array(
                'product_id' => $post_id,
                'product_name' => $product_name,
                'square_product_id' => $square_product_id,
                'parent_id' => $uniqueProcessId
              ));
            }
          } catch (\Exception $e) {
            // Log the exception if an error occurred during the deletion process
            Logger::log('error', 'Exception occurred while deleting Square product', array(
              'product_id' => $post_id,
              'product_name' => $product_name,
              'square_product_id' => $square_product_id,
              'error_message' => $e->getMessage(),
              'process_id' => $uniqueProcessId
            ));
          }
        }
      }
    }
  }

  /**
   * AJAX handler: push selected fields of a Woo product to its linked Square item.
   * Returns JSON success/error via wp_send_json_*.
   *
   * @return void
   */
  public function handle_ajax_sync_to_square()
  {
    check_ajax_referer('sws_ajax_nonce', 'nonce');

    $product_id  = isset($_POST['product_id']) ? intval($_POST['product_id']) : 0;
    $sync_fields = isset($_POST['sync_fields']) ? (array) $_POST['sync_fields'] : array();

    if ($product_id) {
      $product = wc_get_product($product_id);

      // Dynamically build data_to_import based on the selected checkboxes
      $data_to_import = array(
        'stock'       => in_array('stock', $sync_fields, true),
        'title'       => in_array('title', $sync_fields, true),
        'description' => in_array('description', $sync_fields, true),
        'price'       => in_array('price', $sync_fields, true),
        'sku'         => in_array('sku', $sync_fields, true),
        'images'      => in_array('images', $sync_fields, true),
        'categories'  => in_array('categories', $sync_fields, true),
        'metafields'  => true, // Always sync custom attributes
      );

      // Call your sync function
      $result = $this->on_product_update($product_id, $data_to_import, true);

      if ($result && $this->is_sync_successful($result)) {
        Logger::log(
          'success',
          'Successfully synced: ' . $product->get_title() . ' to Square',
          array('product_id' => $product_id)
        );
        wp_send_json_success(array('message' => 'Product synced successfully with Square.'));
      } else {
        // Get the specific error message from the result
        $error_msg = 'Sync failed';

        if (isset($result['productUpdateStatus']['error'])) {
          $error_msg = 'Product update failed: ' . $result['productUpdateStatus']['error'];
        } elseif (isset($result['inventoryUpdateStatus']['error'])) {
          $error_msg = 'Inventory update failed: ' . $result['inventoryUpdateStatus']['error'];
        } elseif (isset($result['error'])) {
          $error_msg = $result['error'];
        } else {
          $error_msg = 'Unknown error occurred during sync.';
        }

        Logger::log(
          'error',
          'Failed to sync: ' . $product->get_title() . ' to Square. Error: ' . $error_msg,
          array('product_id' => $product_id, 'result' => $result)
        );

        wp_send_json_error(array('message' => $error_msg));
      }
    } else {
      wp_send_json_error(array('message' => 'Invalid product ID.'));
    }
  }

  /**
   * Determine whether a sync operation was reported as successful.
   *
   * @param array<string,mixed> $result  Response array from sync helpers.
   * @return bool                        True when at least one part succeeded.
   */
  private function is_sync_successful($result)
  {
    // Check if product update was attempted and failed
    if (isset($result['productUpdateStatus']['success']) && $result['productUpdateStatus']['success'] === false) {
      return false; // Product update failed
    }

    // Check if inventory update was attempted and failed
    if (isset($result['inventoryUpdateStatus']['success']) && $result['inventoryUpdateStatus']['success'] === false) {
      return false; // Inventory update failed
    }

    // At least one operation must have succeeded
    return (isset($result['inventoryUpdateStatus']['success']) && $result['inventoryUpdateStatus']['success'] === true) ||
      (isset($result['productUpdateStatus']['success']) && $result['productUpdateStatus']['success'] === true);
  }

  /**
   * Render the HTML contents of the Square sync/export metabox.
   *
   * @param \WP_Post $post  Current product post object.
   * @return void
   */
  public function sync_meta_box_html($post)
  {
?>
    <div class="inside">
      <style type="text/css">
        .o-upsell li {
          display: flex;
          align-items: center;
        }

        .o-upsell li::before {
          content: "\f147";
          /* Dashicons yes/check */
          font-family: 'Dashicons';
          color: #2271B1;
          font-size: 16px;
          margin-right: 5px;
        }
      </style>

      <div class="clear o-upsell">
        <p>
          <?php echo esc_html__('Unlock the full power of SquareSync for Woo with Pro:', 'squarewoosync'); ?>
        </p>

        <ul>
          <li><?php echo esc_html__('Real-time, two-way product & stock sync', 'squarewoosync'); ?></li>
          <li><?php echo esc_html__('Location-aware inventory & taxes', 'squarewoosync'); ?></li>
          <li><?php echo esc_html__('Square Loyalty earn & redeem at checkout', 'squarewoosync'); ?></li>
          <li><?php echo esc_html__('Automatic POS ↔ WooCommerce order sync', 'squarewoosync'); ?></li>
          <li><?php echo esc_html__('Priority support & self-healing scheduler', 'squarewoosync'); ?></li>
        </ul>

        <a href="https://squaresyncforwoo.com/pricing"
          target="_blank"
          class="button button-primary">
          <?php echo esc_html__('Go Pro', 'squarewoosync'); ?>
        </a>
      </div>
    </div>
<?php
  }

  /**
   * Render the hidden modal that lets the user choose between creating a new
   * Square product or matching to an existing one.
   *
   * @param int $product_id  WooCommerce product ID.
   * @return void
   */
  protected function render_export_match_dialog($product_id)
  {
    $product_id = (int) $product_id;
    ?>
    <div id="sws-export-modal" class="sws-modal" style="display:none;" aria-hidden="true" role="dialog" aria-labelledby="sws-export-modal-title">
      <div class="sws-modal__backdrop" data-sws-close></div>
      <div class="sws-modal__panel" role="document">
        <button type="button" class="sws-modal__close" data-sws-close aria-label="<?php echo esc_attr__('Close', 'squarewoosync'); ?>">&times;</button>
        <h2 id="sws-export-modal-title"><?php echo esc_html__('Export to Square', 'squarewoosync'); ?></h2>
        <p>
          <?php echo esc_html__('Continuing will create a brand new product in Square. If this product already exists in your Square catalog, link them instead so they stay in sync.', 'squarewoosync'); ?>
        </p>

        <div class="sws-modal__actions">
          <button type="button" class="button" id="sws-find-matches-btn" data-product-id="<?php echo esc_attr($product_id); ?>">
            <?php echo esc_html__('Find Square Matches', 'squarewoosync'); ?>
          </button>
          <button type="button" class="button button-primary" id="sws-confirm-export-btn" data-product-id="<?php echo esc_attr($product_id); ?>">
            <?php echo esc_html__('Create New in Square', 'squarewoosync'); ?>
          </button>
          <button type="button" class="button-link" data-sws-close>
            <?php echo esc_html__('Cancel', 'squarewoosync'); ?>
          </button>
        </div>

        <div id="sws-match-results" class="sws-match-results" style="display:none;">
          <h3><?php echo esc_html__('Potential matches', 'squarewoosync'); ?></h3>
          <p class="description sws-match-summary"></p>
          <ul class="sws-match-list"></ul>
          <div class="sws-modal__actions">
            <button type="button" class="button button-primary" id="sws-link-match-btn" disabled>
              <?php echo esc_html__('Link Selected Match', 'squarewoosync'); ?>
            </button>
          </div>
        </div>

        <div id="sws-modal-feedback" class="sws-modal__feedback" aria-live="polite"></div>
      </div>
    </div>
    <style>
      .sws-modal{position:fixed;inset:0;z-index:100050;display:flex;align-items:center;justify-content:center;}
      .sws-modal__backdrop{position:absolute;inset:0;background:rgba(0,0,0,0.55);}
      .sws-modal__panel{position:relative;background:#fff;border-radius:6px;box-shadow:0 10px 40px rgba(0,0,0,0.3);width:min(640px,92vw);max-height:85vh;overflow-y:auto;padding:24px 28px;}
      .sws-modal__close{position:absolute;top:8px;right:12px;background:none;border:0;font-size:24px;line-height:1;cursor:pointer;color:#555;}
      .sws-modal__panel h2{margin:0 0 8px;}
      .sws-modal__actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:16px;}
      .sws-match-results{margin-top:18px;padding-top:16px;border-top:1px solid #eee;}
      .sws-match-results h3{margin:0 0 8px;}
      .sws-match-list{list-style:none;margin:0;padding:0;}
      .sws-match-list li{border:1px solid #dcdcde;border-radius:4px;padding:10px 12px;margin-bottom:8px;cursor:pointer;background:#fafafa;}
      .sws-match-list li.selected{border-color:#2271b1;background:#f0f6fc;box-shadow:0 0 0 1px #2271b1;}
      .sws-match-list li.disabled{opacity:0.55;cursor:not-allowed;}
      .sws-match-list label{display:flex;gap:10px;align-items:flex-start;cursor:inherit;}
      .sws-match-list input[type=radio]{margin-top:4px;}
      .sws-match-list .sws-match-name{font-weight:600;}
      .sws-match-list .sws-match-meta{font-size:12px;color:#646970;margin-top:2px;}
      .sws-match-list .sws-match-vars{margin:6px 0 0;padding:0;list-style:none;font-size:12px;color:#3c434a;}
      .sws-match-list .sws-match-vars li{border:0;background:transparent;padding:2px 0;margin:0;cursor:default;}
      .sws-match-list .sws-match-tag{display:inline-block;background:#e8e8ea;color:#3c434a;font-size:11px;padding:1px 6px;border-radius:10px;margin-left:6px;}
      .sws-match-list .sws-match-tag.sws-match-tag-warn{background:#fcf0e0;color:#996800;}
      .sws-modal__feedback{margin-top:12px;font-size:13px;}
      .sws-modal__feedback .error{color:#b32d2e;}
      .sws-modal__feedback .success{color:#007a3d;}
    </style>
    <?php
  }

  /**
   * Triggered from hook or AJAX: update Square with data from a Woo product.
   *
   * @param int   $product_id     Woo product ID.
   * @param array $data_to_import Map of boolean flags indicating which fields
   *                              to import (e.g. ['price'=>true]).
   * @param bool  $force          Skip settings checks and force sync.
   * @return array<string,mixed>|null|\WP_Error  Result details or null when skipped.
   */
  public function on_product_update($product_id, $data_to_import, $force = false)
  {

    $settings = get_option('square-woo-sync_settings', []);

    if (empty($settings['wooAuto']) && !$force) {
      return null;
    }

    $product = wc_get_product($product_id);


    if (!$product instanceof \WC_Product) {
      return null; // Optionally log this error.
    }

    $square_product_id = get_post_meta($product_id, 'square_product_id', true);
    $woo_data = $this->get_woo_product_data($product, $square_product_id, $data_to_import);

    if ($square_product_id && !empty($woo_data)) {
      return $this->update_square_product($square_product_id, $woo_data, $data_to_import);
    }
  }

  /**
   * Build a structured array representing Woo product and variation data
   * ready for consumption by Square update helpers.
   *
   * @param \WC_Product $product           WooCommerce product.
   * @param string|null $square_product_id Linked Square item ID.
   * @param array       $data_to_import    Boolean map of desired fields.
   * @return array<string,mixed>           Normalised product data.
   */
  public function get_woo_product_data(\WC_Product $product, $square_product_id,  array $data_to_import = [])
  {
    $defaults = [
      'stock'       => true,
      'title'       => true,
      'description' => true,
      'price'       => true,
      'sku'         => true,
      'images'      => true,
      'categories'  => true,
    ];
    // Merge user-supplied with defaults
    $data_to_import = array_merge($defaults, $data_to_import);

    $woo_data = [
      'name'        => $product->get_name(),
      'description' => $product->get_description(),
      'variation_id' =>  get_post_meta($product->get_id(), 'square_variation_id', true),
      'variations'  => [],
      'id' => $product->get_id()
    ];

    if ($product->is_type('variable')) {
      $var_result = $this->create_or_update_square_variations($product, $data_to_import);
      $uploaded_image_map = $var_result['_uploaded_image_map'] ?? [];

      // Pass the post-upsert Square object to avoid a redundant API fetch downstream
      if (!empty($var_result['_upserted_square_obj'])) {
        $woo_data['_upserted_square_obj'] = $var_result['_upserted_square_obj'];
      }

      $validator = new ValidateWooProduct();

      foreach ($product->get_children() as $variation_id) {
        $variation = $this->get_cached_product($variation_id);
        if (!$variation) {
          continue;
        }

        // Validate non-image fields first (price, stock, attributes)
        $validation_result = $validator->validateVariation($variation_id, false);

        // Check image validation separately if images are being synced
        $image_validation_failed = false;
        $image_validation_reasons = [];
        if (!empty($data_to_import['images'])) {
          $image_validation = $validator->validateVariation($variation_id, true);
          // Extract image-specific errors by comparing with non-image validation
          $image_validation_reasons = array_diff(
            $image_validation['reasons'] ?? [],
            $validation_result['reasons'] ?? []
          );
          $image_validation_failed = !empty($image_validation_reasons);
        }

        // If core validation fails (price, stock, attributes), mark variation as invalid
        if (empty($validation_result['success'])) {
          $variation_product_id = get_post_meta($variation_id, 'square_product_id', true);
          if ($variation_product_id) {
            // Include invalid variation anyway — but mark as invalid
            $variation_data = $this->format_variation_data($variation, $variation_product_id);
            $variation_data['is_valid'] = false;
            $variation_data['validation_reasons'] = $validation_result['reasons'] ?? [];
            $woo_data['variations'][] = $variation_data;
          }
          continue;
        }

        // If only image validation failed, variation is still valid for stock/price/SKU sync
        // but images will be skipped
        if ($image_validation_failed) {
          Logger::log('warning', sprintf(
            "Variation '%s' (ID: %d) has image validation issues but will sync stock/price/SKU: %s",
            $variation->get_name(),
            $variation_id,
            implode('; ', $image_validation_reasons)
          ));
        }


        /**
         * Get raw “skip sync” meta.
         *
         * @var string|null $raw_skip_meta 'yes' if user checked “Do not sync/export to Square”, otherwise 'no' or null.
         */
        $raw_skip_meta = get_post_meta($variation_id, 'square_skip_sync', true);
        $skip_by_meta  = ($raw_skip_meta === 'yes');

        /**
         * Allow external code to override skip logic.
         *
         * @param bool       $skip_by_meta Whether skip is true based on meta.
         * @param int        $variation_id Variation ID.
         * @param WC_Product $variation    Variation product object (may be null; use ID to fetch if needed).
         */
        $should_skip = apply_filters('squarewoosync_skip_variation_sync', $skip_by_meta, $variation_id, $variation);

        if ($should_skip) {
          continue;
        }

        $variation_product_id = get_post_meta($variation->get_id(), 'square_product_id', true);

        $variation_data = $this->format_variation_data($variation, $variation_product_id);

        // Attach pre-uploaded image IDs to avoid duplicate uploads downstream
        if (!empty($uploaded_image_map[$variation_id])) {
          $variation_data['_square_image_ids'] = $uploaded_image_map[$variation_id];
        }

        // Flag to skip images if image validation failed
        if ($image_validation_failed) {
          $variation_data['skip_images'] = true;
          $variation_data['image_validation_reasons'] = $image_validation_reasons;
        }

        $woo_data['variations'][] = $variation_data;
      }
    } else {
      // For simple products, get the variation ID from the first variation in the Square item
      $variation_square_id = $square_product_id; // Default to item ID as fallback

      // Fetch Square object to get the actual variation ID
      $square_helper = new SquareHelper();
      $square_data = $square_helper->get_square_item_details($square_product_id);

      if (!empty($square_data['object']['item_data']['variations'][0]['id'])) {
        $variation_square_id = $square_data['object']['item_data']['variations'][0]['id'];
      }

      $woo_data['variations'][] = $this->format_variation_data($product, $variation_square_id);
    }

    return $woo_data;
  }

  /**
   * Produce a lightweight array representation of a single variation or simple product.
   *
   * @param \WC_Product   $product           Product/variation object.
   * @param string|null   $square_product_id Linked Square variation/item ID.
   * @return array<string,mixed>             Formatted variation data.
   */
  private function format_variation_data(\WC_Product $product, $square_product_id)
  {
    // For variations, square_product_id is the Square catalog object ID (ITEM_VARIATION ID)
    // This is what we need for inventory updates and variation matching
    return [
      'price'     => $product->get_price(),
      'sku'       => $product->get_sku(),
      'stock'     => $product->get_stock_quantity(),
      'square_id' => $square_product_id,
      // Use square_product_id as the primary variation_id since that's the catalog object ID
      // Fall back to square_variation_id meta if square_product_id is empty
      'variation_id' => $square_product_id ?: get_post_meta($product->get_id(), 'square_variation_id', true),
      'id' => $product->get_id(),
      'upc' => $this->get_product_gtin($product),
    ];
  }

  /**
   * Push Woo product data (and optionally images / categories) into an existing
   * Square item or variation.
   *
   * @param string $square_product_id  Square item/variation ID.
   * @param array  $woo_data           Structured Woo data from {@see get_woo_product_data()}.
   * @param array  $data_to_import     Boolean map of fields to overwrite.
   * @return array<string,mixed>|\WP_Error  Square API response or WP_Error on failure.
   */
  public function update_square_product($square_product_id, $woo_data, $data_to_import)
  {
    $square_helper = new SquareHelper();
    $woo_import = new WooImport();

    // 1) Use cached Square object from batch-upsert if available, otherwise fetch
    if (!empty($woo_data['_upserted_square_obj'])) {
      $square_obj = $woo_data['_upserted_square_obj'];
    } else {
      $square_product_data = $square_helper->get_square_item_details($square_product_id);

      if (!isset($square_product_data['object']) || !isset($square_product_data['object']['type'])) {
        return $square_product_data;
      }

      $square_obj = $square_product_data['object'];
    }

    $product_id = $woo_data['id'] ?? null;
    if ($product_id) {
      $product = wc_get_product($product_id);
      if ($product && $square_obj['type'] === 'ITEM') {
        // === Add categories ===
        if (!empty($data_to_import['categories'])) {
          $terms = get_the_terms($product_id, 'product_cat');
          $categories_arr = [];

          if (!empty($terms) && !is_wp_error($terms)) {
            foreach ($terms as $t) {
              $cat_id = $woo_import->get_or_create_square_category($t, $square_helper);
              if ($cat_id) {
                $categories_arr[] = ['id' => $cat_id];
              }
            }
          }

          if (!empty($categories_arr)) {
            $square_obj['item_data']['categories'] = $categories_arr;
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
            $primary_square_cat_id = $woo_import->find_square_category_by_term($primary_term);
            if (!$primary_square_cat_id) {
              $primary_square_cat_id = $woo_import->get_or_create_square_category($primary_term, $square_helper);
            }
            if (!empty($primary_square_cat_id)) {
              $square_obj['item_data']['reporting_category']['id'] = $primary_square_cat_id;
            }
          }
        }

        // === Add images ===
        if (!empty($data_to_import['images'])) {
          $square_image_ids = $this->upload_product_images_to_square($product, $square_helper);
          // Always set image_ids when images sync is enabled (even if empty)
          $square_obj['item_data']['image_ids'] = $square_image_ids ?: [];
          // Pass to downstream to avoid duplicate uploads in SquareHelper
          $woo_data['_parent_image_ids'] = $square_image_ids ?: [];
        }
      }
    }

    // === Filter and preserve variations ===
    if (
      $square_obj['type'] === 'ITEM' &&
      isset($square_obj['item_data']['variations']) &&
      is_array($square_obj['item_data']['variations'])
    ) {
      $existing_variations = $square_obj['item_data']['variations'];
      $final_variations = [];

      foreach ($woo_data['variations'] as $woo_var) {
        $is_valid = $woo_var['is_valid'] ?? true;

        if (!empty($woo_var['variation_id'])) {
          $square_id = $woo_var['variation_id'];
        } else {
          $square_id = $woo_var['square_id'];
        }


        if ($is_valid) {
          // Find and retain matching variation from existing
          foreach ($existing_variations as $existing_var) {
            if ($existing_var['id'] === $square_id) {
              $final_variations[] = $existing_var;
              continue 2;
            }
          }

          // If not found in existing, fallback to creating minimal stub
          if ($square_id) {
            $final_variations[] = [
              'id' => $square_id,
              'type' => 'ITEM_VARIATION',
              'present_at_all_locations' => true,
            ];
          }
        } elseif ($square_id) {
          // Variation is invalid but already in Square → retain as-is
          foreach ($existing_variations as $existing_var) {
            if ($existing_var['id'] === $square_id) {
              $final_variations[] = $existing_var;
              continue 2;
            }
          }
        }
        // If variation is invalid and has no Square link, skip entirely
      }

      $square_obj['item_data']['variations'] = $final_variations;
    }

    // === Add custom attributes ===
    // Custom attributes can be at both ITEM and ITEM_VARIATION level
    // Only sync if metafields are enabled in settings
    if (!empty($data_to_import['metafields']) && $product_id) {
      $product = wc_get_product($product_id);
      if ($product) {
        // Get custom attribute definitions to know the keys and types
        $defsResp = $square_helper->get_all_custom_attributes(true);
        $def_info = [];

        if (!empty($defsResp['success']) && !empty($defsResp['data']['data']['objects'])) {
          foreach ($defsResp['data']['data']['objects'] as $defObj) {
            if (isset($defObj['custom_attribute_definition_data'])) {
              $def_data = $defObj['custom_attribute_definition_data'];
              $def_info[$defObj['id']] = [
                'key' => $def_data['key'] ?? null,
                'type' => $def_data['type'] ?? 'STRING'
              ];
            }
          }
        }

        $custom_attr_values = $woo_import->build_square_custom_attribute_values($product, $square_helper);

        if (!empty($custom_attr_values)) {
          // Apply to ITEM level
          if ($square_obj['type'] === 'ITEM') {
            $custom_attrs_obj = [];

            foreach ($custom_attr_values as $attr) {
              $def_id = $attr['custom_attribute_definition_id'];
              $info = $def_info[$def_id] ?? null;

              if (!$info || !$info['key']) {
                continue; // Skip if we don't have the definition info
              }

              $key = $info['key'];
              $type = $info['type'];

              // Build the attribute object with all required fields
              $value_obj = [
                'key' => $key,
                'custom_attribute_definition_id' => $def_id,
                'type' => $type
              ];

              // Add the appropriate value field
              if (isset($attr['string_value'])) {
                $value_obj['string_value'] = $attr['string_value'];
              } elseif (isset($attr['boolean_value'])) {
                $value_obj['boolean_value'] = $attr['boolean_value'];
              } elseif (isset($attr['number_value'])) {
                $value_obj['number_value'] = $attr['number_value'];
              } elseif (isset($attr['selection_uid_values'])) {
                $value_obj['selection_uid_values'] = $attr['selection_uid_values'];
              } else {
                continue; // Skip if no value
              }

              // Use the key as the map key
              $custom_attrs_obj[$key] = $value_obj;
            }

            if (!empty($custom_attrs_obj)) {
              $square_obj['custom_attribute_values'] = $custom_attrs_obj;
            }
          }

          // Also apply to variations if it's an ITEM with variations
          // Read custom attributes from each variation individually
          if ($square_obj['type'] === 'ITEM' && isset($square_obj['item_data']['variations']) && $product->is_type('variable')) {
            // Build lookup map: square_product_id => WC variation object (avoids O(n²) inner loop)
            $sq_id_to_wc_var = [];
            foreach ($product->get_children() as $var_id) {
              $var_obj = $this->get_cached_product($var_id);
              if ($var_obj) {
                $sq_id = $var_obj->get_meta('square_product_id', true);
                if ($sq_id) {
                  $sq_id_to_wc_var[$sq_id] = $var_obj;
                }
              }
            }

            foreach ($square_obj['item_data']['variations'] as $var_idx => &$variation) {
              // Find the corresponding WooCommerce variation by Square ID
              $square_var_id = $variation['id'] ?? null;
              if (!$square_var_id) {
                continue;
              }

              $wc_variation = $sq_id_to_wc_var[$square_var_id] ?? null;
              if (!$wc_variation) {
                continue;
              }

              // Build custom attributes specifically for this variation
              $variation_custom_attrs = $woo_import->build_square_custom_attribute_values($wc_variation, $square_helper);

              if (empty($variation_custom_attrs)) {
                continue;
              }

              $custom_attrs_obj = [];

              foreach ($variation_custom_attrs as $attr) {
                $def_id = $attr['custom_attribute_definition_id'];
                $info = $def_info[$def_id] ?? null;

                if (!$info || !$info['key']) {
                  continue; // Skip if we don't have the definition info
                }

                $key = $info['key'];
                $type = $info['type'];

                $value_obj = [
                  'key' => $key,
                  'custom_attribute_definition_id' => $def_id,
                  'type' => $type
                ];

                // Add the appropriate value field
                if (isset($attr['string_value'])) {
                  $value_obj['string_value'] = $attr['string_value'];
                } elseif (isset($attr['boolean_value'])) {
                  $value_obj['boolean_value'] = $attr['boolean_value'];
                } elseif (isset($attr['number_value'])) {
                  $value_obj['number_value'] = $attr['number_value'];
                } elseif (isset($attr['selection_uid_values'])) {
                  $value_obj['selection_uid_values'] = $attr['selection_uid_values'];
                } else {
                  continue;
                }

                $custom_attrs_obj[$key] = $value_obj;
              }

              if (!empty($custom_attrs_obj)) {
                $variation['custom_attribute_values'] = $custom_attrs_obj;
              }
            }
          }
        }
      }
    }

    // === Single variation ID fallback
    if ($square_obj['type'] === 'ITEM' && count($woo_data['variations']) === 1) {
      $woo_data['variations'][0]['square_id'] = $square_obj['item_data']['variations'][0]['id'] ?? null;
    } elseif ($square_obj['type'] === 'ITEM_VARIATION' && count($woo_data['variations']) === 1) {
      $woo_data['variations'][0]['square_id'] = $square_obj['item_variation_data']['id'] ?? null;
    }

    return $square_helper->update_square_product($woo_data, $square_obj, $data_to_import);
  }

  /**
   * Cron/Action-Scheduler job: iterate over an array of products and push
   * each one to Square, logging successes and failures.
   *
   * @param string $process_id  Unique process identifier.
   * @param array<int> $post_ids  Array of product post IDs to sync.
   * @return void
   */
  public function squarewoosync_sync_products($process_id, $post_ids)
  {
    error_log('SYNC FUNCTION - Process ID: ' . $process_id . ', Post IDs: ' . json_encode($post_ids));
    
    // Validate parameters
    if (empty($process_id) || !is_array($post_ids)) {
      error_log('Invalid arguments passed to sync function');
      return;
    }

    // Set a transient to indicate the job is running
    set_transient('squarewoosync_sync_running', true, 15 * MINUTE_IN_SECONDS);

    $products = array();
    foreach ($post_ids as $post_id) {
      $product = wc_get_product($post_id);
      if ($product) {
        $products[] = $product;
      }
    }

    if (!empty($products)) {
      Logger::log('info', 'Started syncing products to Square', array('parent_id' => $process_id, 'product_count' => count($products)));

      $synced_count = 0;
      $error_count = 0;

      foreach ($products as $product) {
        $product_id = $product->get_id();

        // Get wooAuto settings to determine which fields to sync
        $settings = get_option('square-woo-sync_settings', []);
        $woo_auto = $settings['wooAuto'] ?? [];

        $data_to_import = array(
          'stock'       => !empty($woo_auto['stock']),
          'title'       => !empty($woo_auto['title']),
          'description' => !empty($woo_auto['description']),
          'price'       => !empty($woo_auto['price']),
          'sku'         => !empty($woo_auto['sku']),
          'images'      => !empty($woo_auto['images']),
          'categories'  => !empty($woo_auto['category']),
          'metafields'  => !empty($woo_auto['metafields']),
        );

        $result = $this->on_product_update($product_id, $data_to_import, true);

        if ($result && $this->is_sync_successful($result)) {
          Logger::log('success', 'Successfully synced: ' . $product->get_name() . ' to Square', array('product_id' => $product_id, 'parent_id' => $process_id));
          $synced_count++;
        } else {
          Logger::log('error', 'Failed to sync: ' . $product->get_name() . ' to Square: ' . json_encode($result), array('product_id' => $product_id, 'parent_id' => $process_id));
          $error_count++;
        }
      }

      // Log the summary
      Logger::log('info', 'Product sync to Square completed', array('parent_id' => $process_id, 'synced_count' => $synced_count, 'error_count' => $error_count));
    } else {
      Logger::log('info', 'No products found to sync', array('parent_id' => $process_id));
    }

    // Job finished, delete the transient
    delete_transient('squarewoosync_sync_running');
  }

  /**
   * Convert a WooCommerce price to Square's expected integer amount.
   *
   * Square wants the price in the smallest currency unit:
   *   • AUD 12.34   → 1234  (2-decimal currency)
   *   • JPY  799    → 799   (zero-decimal currency)
   *
   * @param float $price Woo price in major units.
   * @return int  Integer amount for Square.
   */
  private function square_amount_from_price(float $price): int
  {
      $decimals = wc_get_price_decimals();           // 0 for JPY, 2 for AUD, etc.
      $factor   = (int) pow(10, $decimals);

      return (int) round($price * $factor);
  }

  /**
   * Ensure all variations for a variable product exist (and are current) in Square.
   *
   * @param \WC_Product $product         Parent variable product.
   * @param array       $data_to_import  Field flags (price, sku, images, …).
   * @return array{success:bool,message:string}  Operation result.
   */
  public function create_or_update_square_variations(\WC_Product $product, array $data_to_import = [])
  {
    // Provide defaults if not passed
    $defaults = [
      'stock'       => true,
      'title'       => true,
      'description' => true,
      'price'       => true,
      'sku'         => true,
      'images'      => true,
      'categories'  => true,
    ];
    $data_to_import = array_merge($defaults, $data_to_import);

    // Must be variable
    if (!$product->is_type('variable')) {
      return ['success' => false, 'message' => 'Not a variable product'];
    }

    $square_helper = new SquareHelper();
    $parent_sq_id  = $product->get_meta('square_product_id');
    if (!$parent_sq_id) {
      return ['success' => false, 'message' => 'Parent item not linked to Square'];
    }

    // 2) Fetch existing parent ITEM from Square
    $resp = $square_helper->square_api_request(
      '/catalog/batch-retrieve',
      'POST',
      ['object_ids' => [$parent_sq_id], 'include_related_objects' => true]
    );
    if (empty($resp['success']) || empty($resp['data']['objects'][0])) {
      return ['success' => false, 'message' => 'Failed retrieving square item'];
    }

    $square_item    = $resp['data']['objects'][0];
    $square_version = $square_item['version'] ?? null;
    if ($square_item['type'] !== 'ITEM') {
      return ['success' => false, 'message' => 'Square object is not an ITEM type'];
    }

    // Gather existing variations + item options
    $existing_variations   = $square_item['item_data']['variations']   ?? [];
    $existing_item_options = $square_item['item_data']['item_options'] ?? [];

    // Log any variations missing item_variation_data so we can diagnose the root cause
    foreach ($existing_variations as $ev) {
      if (empty($ev['item_variation_data'])) {
        error_log(sprintf(
          '[SWS DEBUG] Square variation missing item_variation_data — ID: %s, type: %s, keys: %s',
          $ev['id'] ?? 'unknown',
          $ev['type'] ?? 'unknown',
          implode(', ', array_keys($ev))
        ));
      }
    }

    $final_variations = [];

    // Possibly fetch item_options
    $woo_import            = new WooImport();
    $square_options_catalog = $woo_import->fetch_square_item_options($square_helper);

    // Fetch location once before the loop
    $sws_settings = get_option('square-woo-sync_settings', []);
    $location_id  = $sws_settings['location'] ?? null;

    // Track uploaded image IDs to avoid duplicate uploads downstream
    $uploaded_image_map = [];

    // Loop over WC children
    $validator = new ValidateWooProduct();
    $variation_ids = $product->get_children();
    foreach ($variation_ids as $child_id) {
      $child_var  = $this->get_cached_product($child_id);
      if (!$child_var) {
        continue;
      }

      $validation_result = $validator->validateVariation($child_id, !empty($data_to_import['images']));

      if (empty($validation_result['success'])) {
        // Check if variation already exists in Square
        $existing_square_id = $child_var->get_meta('square_product_id', true);
        if ($existing_square_id) {
          // Try to find this variation in Square's current catalog snapshot
          foreach ($existing_variations as $existing_var) {
            if (!empty($existing_var['id']) && $existing_var['id'] === $existing_square_id) {
              // Ensure item_variation_data exists — batch-retrieve can omit it
              if (empty($existing_var['item_variation_data'])) {
                $existing_var['item_variation_data'] = [
                  'pricing_type' => 'FIXED_PRICING',
                ];
              }
              $final_variations[] = $existing_var; // Retain untouched
              break;
            }
          }
        }
        continue; // skip invalid variation logic
      }

      /**
       * Get raw “skip sync” meta.
       *
       * @var string|null $raw_skip_meta 'yes' if user checked “Do not sync/export to Square”, otherwise 'no' or null.
       */
      $raw_skip_meta = get_post_meta($child_id, 'square_skip_sync', true);
      $skip_by_meta  = ($raw_skip_meta === 'yes');

      /**
       * Allow external code to override skip logic.
       *
       * @param bool       $skip_by_meta Whether skip is true based on meta.
       * @param int        $variation_id Variation ID.
       * @param WC_Product $variation    Variation product object (may be null; use ID to fetch if needed).
       */
      $should_skip = apply_filters('squarewoosync_skip_variation_sync', $skip_by_meta, $child_id, $child_var);

      if ($should_skip) {
        continue;
      }

      $child_sq_id = $child_var->get_meta('square_product_id', true);

      // Build item_option_values (always needed)
      $item_option_values = [];
      foreach ($child_var->get_variation_attributes() as $attr_key => $attr_value) {
        $taxonomy   = str_replace('attribute_', '', $attr_key);
        $attr_label = wc_attribute_label($taxonomy);
        $term_obj   = get_term_by('slug', $attr_value, $taxonomy);
        $attr_slug  = $term_obj ? $term_obj->slug : $attr_value;
        $term_name  = $term_obj ? $term_obj->name : $attr_value;


        $option_id = $woo_import->get_square_option_id($attr_label, $square_options_catalog, $square_helper, $term_name);
        if (!$option_id) {
          // skip this variation entirely if we can't map/create the option
          continue 2;
        }

        // Make sure parent references option
        if (!in_array($option_id, array_column($existing_item_options, 'item_option_id'))) {
          $existing_item_options[] = ['item_option_id' => $option_id];
        }

        $option_val_id = $woo_import->get_square_option_value_id($option_id, $term_name, $square_options_catalog, $square_helper);
        if (!$option_val_id) {
          continue 2;
        }

        $item_option_values[] = [
          'item_option_id'       => $option_id,
          'item_option_value_id' => $option_val_id,
        ];
      }

      // Variation name for Square display
      $att_values = [];
      foreach ($child_var->get_variation_attributes() as $attr_key => $attr_value) {
        $taxonomy   = str_replace('attribute_', '', $attr_key);
        $term_obj   = get_term_by('slug', $attr_value, $taxonomy);
        $attr_label = wc_attribute_label($taxonomy);
        $val_name   = $term_obj ? $term_obj->name : $attr_value;
        $att_values[] = "{$attr_label}: {$val_name}";
      }
      // $variation_name = !empty($att_values) ? implode(', ', $att_values) : 'Variation ' . $child_id;

      // Price in cents if we want it (or 0 if new variation)
      $price_amount = $this->square_amount_from_price((float) $child_var->get_price());

      // Sku
      $sku = $child_var->get_sku();

      // Variation image(s)
      $variation_image_ids = [];
      if ($child_var->get_image_id()) {
        // We'll upload only if new variation or $data_to_import['images'] => true (if existing)
        // but let's do the upload logic once, then decide to set it or not below
        // Check if image format is supported before attempting upload
        $image_file = get_attached_file($child_var->get_image_id());
        if ($image_file && file_exists($image_file)) {
          $mime = wp_check_filetype($image_file)['type'];
          // Only upload if format is supported by Square
          if (in_array($mime, ['image/jpeg', 'image/pjpeg', 'image/png', 'image/gif'], true)) {
            $sq_img_id = $woo_import->upload_image_to_square($child_var->get_image_id(), $square_helper, false);
            if ($sq_img_id) {
              $variation_image_ids[] = $sq_img_id;
              // Track for downstream use to avoid duplicate uploads
              $uploaded_image_map[$child_id] = $variation_image_ids;
            }
          } else {
            // Log that image was skipped due to unsupported format
            $image_desc = Helpers::get_image_description($child_var->get_image_id(), $child_var);
            Logger::log('warning', "Skipping variation image {$image_desc} – unsupported format: {$mime}");
          }
        }
      }

      // == CASE A: Brand-new variation in Square ==
      // (no square_product_id => we push everything unconditionally)
      if (empty($child_sq_id)) {
        $temp_id = '#var_' . $child_id . '_' . wp_generate_uuid4();
        update_post_meta($child_id, '_tmp_square_var_id', $temp_id);

        // Always set all fields for new variation
        $newVar = [
          'id'   => $temp_id,
          'type' => 'ITEM_VARIATION',
          'present_at_all_locations' => true,
          'item_variation_data' => [
            'sku'  => $sku,            // always use Woo SKU
            'upc'  => $this->get_product_gtin($child_var),
            'pricing_type' => 'FIXED_PRICING',
            'price_money' => [
              'amount'   => $price_amount,
              'currency' => get_woocommerce_currency(),
            ],
            'track_inventory' => $child_var->managing_stock(),
            'sellable'  => true,
            'stockable' => true,
            'image_ids' => $variation_image_ids,
            'item_option_values' => $item_option_values,
          ]
        ];
        $final_variations[] = $newVar;
      }

      // == CASE B: Existing variation in Square ==
      else {
        // Find the existing variation object
        $found_existing = null;
        foreach ($existing_variations as $sqv) {
          if (!empty($sqv['id']) && $sqv['id'] === $child_sq_id) {
            $found_existing = $sqv;
            break;
          }
        }

        if ($found_existing) {
          // Ensure item_variation_data exists — batch-retrieve can omit it
          if (empty($found_existing['item_variation_data'])) {
            $found_existing['item_variation_data'] = [
              'pricing_type' => 'FIXED_PRICING',
            ];
          }
          // Conditionals: only update if $data_to_import[...] is true. Otherwise, do not overwrite Square's existing value.

          if (!empty($data_to_import['price'])) {
            $found_existing['item_variation_data'] = SquareHelper::apply_outbound_price(
                $found_existing['item_variation_data'],
                $price_amount,
                get_woocommerce_currency(),
                $location_id
            );
          }
          if (!empty($data_to_import['sku'])) {
            $found_existing['item_variation_data']['sku'] = $sku;
            // Sync UPC when SKU sync is enabled
            $upc = $this->get_product_gtin($child_var);
            if (!empty($upc)) {
              $found_existing['item_variation_data']['upc'] = $upc;
            }
          }
          if (!empty($data_to_import['images'])) {
            // Always set image_ids when images sync is enabled (even if empty)
            $found_existing['item_variation_data']['image_ids'] = $variation_image_ids ?: [];
          }
          if (!empty($data_to_import['stock'])) {
            $found_existing['item_variation_data']['track_inventory'] = $child_var->managing_stock();
          }

          // item_option_values = always updated to reflect current attribute mapping
          $found_existing['item_variation_data']['item_option_values'] = $item_option_values;

          $final_variations[] = $found_existing;
        } else {
          // Possibly treat it as new, or skip if we can't find it
        }
      }
    }

    // Optionally remove old variations that no longer exist in Woo

    // Filter item_options for only used options
    $used_option_ids = [];
    foreach ($final_variations as $var_data) {
      $ovals = ($var_data['item_variation_data'] ?? [])['item_option_values'] ?? [];
      foreach ($ovals as $o) {
        $used_option_ids[] = $o['item_option_id'];
      }
    }
    $filtered_item_options = [];
    foreach ($existing_item_options as $opt_entry) {
      if (
        !empty($opt_entry['item_option_id']) &&
        in_array($opt_entry['item_option_id'], $used_option_ids, true)
      ) {
        $filtered_item_options[] = $opt_entry;
      }
    }
    // Limit to 6
    $filtered_item_options = array_slice($filtered_item_options, 0, 6);

    // Remove any variations missing item_variation_data — Square rejects them
    $final_variations = array_values(array_filter(
      $final_variations,
      fn($v) => !empty($v['item_variation_data'])
    ));

    // Assign final arrays
    $square_item['item_data']['item_options'] = $filtered_item_options;
    $square_item['item_data']['variations']   = $final_variations;

    // If $data_to_import['categories'], assign categories; otherwise skip
    if (!empty($data_to_import['categories'])) {
      $terms = get_the_terms($product->get_id(), 'product_cat');
      $categories_arr = [];
      if (!empty($terms) && !is_wp_error($terms)) {
        foreach ($terms as $t) {
          $cat_id = $woo_import->get_or_create_square_category($t, $square_helper);
          if ($cat_id) {
            $categories_arr[] = ['id' => $cat_id];
          }
        }
      }
      if (!empty($categories_arr)) {
        $square_item['item_data']['categories'] = $categories_arr;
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
        $primary_square_cat_id = $woo_import->find_square_category_by_term($primary_term);
        if (!$primary_square_cat_id) {
          $primary_square_cat_id = $woo_import->get_or_create_square_category($primary_term, $square_helper);
        }
        if (!empty($primary_square_cat_id)) {
          $square_item['item_data']['reporting_category']['id'] = $primary_square_cat_id;
        }
      }
    } else {
      // Remove existing categories if we're not updating?
      if (isset($square_item['item_data']['categories'])) {
        unset($square_item['item_data']['categories']);
      }
    }

    // Upsert final
    $payload = [
      'idempotency_key' => wp_generate_uuid4(),
      'batches' => [
        [
          'objects' => [
            [
              'id'      => $square_item['id'],
              'type'    => 'ITEM',
              'version' => $square_version,
              'item_data' => $square_item['item_data'],
            ]
          ]
        ]
      ]
    ];

    $upsert = $square_helper->square_api_request('/catalog/batch-upsert', 'POST', $payload);
    if (empty($upsert['success'])) {
      return ['success' => false, 'message' => 'Upsert failed: ' . ($upsert['error'] ?? '')];
    }

    // Map #temp IDs to real IDs if new variations were created
    if (!empty($upsert['data']['id_mappings'])) {
      foreach ($upsert['data']['id_mappings'] as $map) {
        $client_id = $map['client_object_id'];
        if (strpos($client_id, '#var_') === 0) {
          $real_id  = $map['object_id'];
          $child_id = $this->wc_find_variation_by_temp_id($client_id);
          if ($child_id) {
            update_post_meta($child_id, 'square_product_id', $real_id);
            delete_post_meta($child_id, '_tmp_square_var_id');
          }
        }
      }
    }

    // Extract the updated Square object from the batch-upsert response
    // This contains the new version number needed for subsequent upserts
    $upserted_square_obj = $upsert['data']['objects'][0] ?? null;

    return [
      'success'              => true,
      'message'              => 'Successfully updated item + variations in Square',
      '_uploaded_image_map'  => $uploaded_image_map ?? [],
      '_upserted_square_obj' => $upserted_square_obj,
    ];
  }

  /**
   * Look up a Woo variation ID that is temporarily linked to the given
   * client-generated placeholder (#var_…) Square ID.
   *
   * @param string $temp_id  Temporary client object ID stored in post-meta.
   * @return int             Variation post ID, or 0 when not found.
   */
  private function wc_find_variation_by_temp_id($temp_id)
  {
    global $wpdb;
    return (int) $wpdb->get_var($wpdb->prepare("
        SELECT post_id
        FROM {$wpdb->postmeta}
        WHERE meta_key = '_tmp_square_var_id'
        AND meta_value = %s
        LIMIT 1
    ", $temp_id));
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

  /**
   * Render the Square Link Status metabox HTML.
   *
   * @param \WP_Post $post Current product post object.
   * @return void
   */
  public function square_link_status_html($post)
  {
    $square_product_id = get_post_meta($post->ID, 'square_product_id', true);
    $product = wc_get_product($post->ID);
    ?>
    <style>
      .sws-link-status-card {
        padding: 18px 20px;
        border: 1px solid #c3c4c7;
        border-radius: 6px;
        background: #fff;
        box-shadow: 0 2px 8px rgba(0, 0, 0, 0.08);
      }
      .sws-link-status-card--linked {
        border-left: 4px solid #00a32a;
      }
      .sws-link-status-card--unlinked {
        border-left: 4px solid #c3c4c7;
      }
      .sws-link-status-badge {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        font-size: 15px;
        font-weight: 600;
        margin-bottom: 14px;
      }
      .sws-link-status-badge .sws-dot {
        display: inline-block;
        width: 12px;
        height: 12px;
        border-radius: 50%;
        box-shadow: 0 0 0 3px rgba(0, 0, 0, 0.06);
      }
      .sws-dot--linked {
        background: #00a32a;
        box-shadow: 0 0 0 3px rgba(0, 163, 42, 0.15);
      }
      .sws-dot--unlinked {
        background: #999;
        box-shadow: 0 0 0 3px rgba(153, 153, 153, 0.15);
      }
      .sws-link-status-id {
        font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
        font-size: 13px;
        background: #f6f7f7;
        border: 1px solid #dcdcde;
        border-radius: 4px;
        padding: 10px 12px;
        margin: 8px 0 14px;
        word-break: break-all;
        color: #1d2327;
        letter-spacing: 0.3px;
      }
      .sws-link-status-label {
        font-size: 11px;
        font-weight: 600;
        color: #787c82;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        margin-bottom: 4px;
      }
      .sws-link-status-actions {
        display: flex;
        gap: 8px;
        margin-bottom: 12px;
      }
      .sws-link-status-actions .button-destructive {
        color: #b32d2e;
        border-color: #b32d2e;
      }
      .sws-link-status-actions .button-destructive:hover {
        background: #b32d2e;
        border-color: #b32d2e;
        color: #fff;
      }
      .sws-link-status-unlinked-msg {
        color: #787c82;
        font-size: 13px;
        margin: 0;
        line-height: 1.6;
      }
      #sws-square-product-details {
        margin-top: 14px;
      }
      #sws-square-product-details table {
        width: 100%;
        border-collapse: collapse;
        font-size: 13px;
      }
      #sws-square-product-details table th {
        text-align: left;
        padding: 8px 10px;
        background: #f0f0f1;
        border: 1px solid #dcdcde;
        font-weight: 600;
        white-space: nowrap;
      }
      #sws-square-product-details table td {
        padding: 8px 10px;
        border: 1px solid #dcdcde;
        background: #fff;
      }
      .sws-variations-count {
        font-size: 12px;
        color: #787c82;
        margin: 4px 0 8px;
      }
      .sws-duplicate-warning {
        border: 1px solid #d63638;
        border-left: 4px solid #d63638;
        background: #fcf0f1;
        border-radius: 4px;
        padding: 12px 14px;
        margin: 0 0 14px;
      }
      .sws-duplicate-warning__title {
        font-size: 13px;
        font-weight: 600;
        color: #d63638;
        margin: 0 0 6px;
        display: flex;
        align-items: center;
        gap: 6px;
      }
      .sws-duplicate-warning__desc {
        font-size: 12px;
        color: #50575e;
        margin: 0 0 8px;
        line-height: 1.5;
      }
      .sws-duplicate-warning__list {
        margin: 0 0 8px;
        padding: 0 0 0 18px;
        font-size: 12px;
        line-height: 1.6;
      }
      .sws-duplicate-warning__list li {
        margin-bottom: 2px;
      }
      .sws-duplicate-warning__list a {
        color: #d63638;
        text-decoration: underline;
      }
      .sws-duplicate-warning__help {
        font-size: 11px;
        color: #787c82;
        margin: 0;
        line-height: 1.5;
        font-style: italic;
      }
    </style>
    <div class="sws-link-status-card <?php echo !empty($square_product_id) ? 'sws-link-status-card--linked' : 'sws-link-status-card--unlinked'; ?>">
    <?php if (!empty($square_product_id)) : ?>
      <div class="sws-link-status-badge">
        <span class="sws-dot sws-dot--linked"></span>
        <?php esc_html_e('Linked to Square', 'squarewoosync'); ?>
      </div>
      <div class="sws-link-status-label"><?php esc_html_e('Square Product ID', 'squarewoosync'); ?></div>
      <div class="sws-link-status-id"><?php echo esc_html($square_product_id); ?></div>
      <?php
      $duplicate_entries = $this->get_duplicate_square_product_entries($post->ID, $square_product_id);
      if (!empty($duplicate_entries)) :
        $dup_count = count($duplicate_entries);
      ?>
      <div class="sws-duplicate-warning">
        <p class="sws-duplicate-warning__title">
          &#9888;
          <?php
          printf(
            esc_html(_n(
              'Duplicate Square Link Detected (%d other product)',
              'Duplicate Square Link Detected (%d other products)',
              $dup_count,
              'squarewoosync'
            )),
            $dup_count
          );
          ?>
        </p>
        <p class="sws-duplicate-warning__desc">
          <?php esc_html_e('The following products share the same Square Product ID. This causes sync conflicts — inventory, price, and data updates from Square will be applied unpredictably.', 'squarewoosync'); ?>
        </p>
        <ul class="sws-duplicate-warning__list">
          <?php foreach ($duplicate_entries as $dup) :
            $dup_title = !empty($dup->post_title) ? $dup->post_title : __('(no title)', 'squarewoosync');
            $is_variation = ($dup->post_type === 'product_variation');
            if ($is_variation) {
              $parent_title = get_the_title($dup->post_parent);
              $parent_title = !empty($parent_title) ? $parent_title : __('(no title)', 'squarewoosync');
              $edit_url = get_edit_post_link($dup->post_parent, 'raw');
              $label = sprintf(
                /* translators: 1: variation ID, 2: parent product name */
                __('Variation #%1$d of "%2$s"', 'squarewoosync'),
                $dup->ID,
                $parent_title
              );
            } else {
              $edit_url = get_edit_post_link($dup->ID, 'raw');
              $label = sprintf('%s (#%d)', $dup_title, $dup->ID);
            }
          ?>
            <li><a href="<?php echo esc_url($edit_url); ?>"><?php echo esc_html($label); ?></a></li>
          <?php endforeach; ?>
        </ul>
        <p class="sws-duplicate-warning__help">
          <?php esc_html_e('To fix: use "Remove Link" on the duplicate products, then re-import or re-export to re-establish the correct link.', 'squarewoosync'); ?>
        </p>
      </div>
      <?php endif; ?>
      <?php
      if ($product && $product->is_type('variable')) {
        $children = $product->get_children();
        $linked_count = 0;
        foreach ($children as $child_id) {
          if (get_post_meta($child_id, 'square_variation_id', true)) {
            $linked_count++;
          }
        }
        if ($linked_count > 0) {
          echo '<p class="sws-variations-count">';
          printf(
            esc_html__('%d of %d variations linked to Square', 'squarewoosync'),
            $linked_count,
            count($children)
          );
          echo '</p>';
        }
      }
      ?>
      <div class="sws-link-status-actions">
        <button type="button" class="button" id="sws_view_square_product" data-product-id="<?php echo esc_attr($post->ID); ?>">
          <?php esc_html_e('View Square Product', 'squarewoosync'); ?>
        </button>
        <button type="button" class="button button-destructive" id="sws_unlink_square_product" data-product-id="<?php echo esc_attr($post->ID); ?>">
          <?php esc_html_e('Remove Link', 'squarewoosync'); ?>
        </button>
      </div>
      <div id="sws-square-product-details"></div>
    <?php else : ?>
      <div class="sws-link-status-badge">
        <span class="sws-dot sws-dot--unlinked"></span>
        <?php esc_html_e('Not Linked to Square', 'squarewoosync'); ?>
      </div>
      <p class="sws-link-status-unlinked-msg">
        <?php esc_html_e('This product is not linked to any Square catalog item. Use the "Sync with Square" box to export it.', 'squarewoosync'); ?>
      </p>
    <?php endif; ?>
    </div>
    <?php
  }

  /**
   * Find other products/variations that share the same square_product_id.
   *
   * @param int    $current_post_id   The current product post ID.
   * @param string $square_product_id The Square catalog object ID to check.
   * @return array Array of objects with ID, post_title, post_type, post_parent.
   */
  private function get_duplicate_square_product_entries($current_post_id, $square_product_id)
  {
    global $wpdb;

    if (empty($square_product_id)) {
      return [];
    }

    $results = $wpdb->get_results($wpdb->prepare(
      "SELECT p.ID, p.post_title, p.post_type, p.post_parent
       FROM {$wpdb->postmeta} pm
       INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
       WHERE pm.meta_key = 'square_product_id'
         AND pm.meta_value = %s
         AND pm.post_id != %d
         AND p.post_parent != %d
         AND p.post_status != 'trash'
         AND p.post_type IN ('product', 'product_variation')
       ORDER BY p.ID ASC",
      $square_product_id,
      $current_post_id,
      $current_post_id
    ));

    return is_array($results) ? $results : [];
  }

  /**
   * AJAX handler: fetch Square product details for display.
   *
   * @return void
   */
  public function handle_ajax_view_square_product()
  {
    check_ajax_referer('sws_ajax_nonce', 'nonce');

    $product_id = isset($_POST['product_id']) ? intval($_POST['product_id']) : 0;
    if (!$product_id) {
      wp_send_json_error(['message' => 'Invalid product ID.']);
    }

    $square_product_id = get_post_meta($product_id, 'square_product_id', true);
    if (empty($square_product_id)) {
      wp_send_json_error(['message' => 'This product is not linked to Square.']);
    }

    $square_helper = new SquareHelper();
    $result = $square_helper->get_square_item_details($square_product_id);

    if (isset($result['success']) && $result['success'] === false) {
      wp_send_json_error(['message' => $result['error'] ?? 'Failed to fetch Square product details.']);
    }

    $object = $result['object'] ?? $result;
    $item_data = $object['item_data'] ?? [];
    $variations = $item_data['variations'] ?? [];

    // Collect variation IDs for inventory lookup
    $variation_ids = [];
    foreach ($variations as $v) {
      if (!empty($v['id'])) {
        $variation_ids[] = $v['id'];
      }
    }

    // Fetch inventory counts from Square for configured location
    $settings = get_option('square-woo-sync_settings', []);
    $location_id = $settings['location'] ?? '';
    $inventory_counts = [];
    $location_name = '';

    if (!empty($variation_ids) && !empty($location_id)) {
      // Get location name from cached locations
      $cached_locations = get_transient('sws_square_locations');
      if ($cached_locations && !empty($cached_locations['data']['locations'])) {
        foreach ($cached_locations['data']['locations'] as $loc) {
          if (($loc['id'] ?? '') === $location_id) {
            $location_name = $loc['name'] ?? '';
            break;
          }
        }
      }

      // Fetch inventory in chunks of 100
      $tracked_states = Helpers::is_available_stock_enabled()
        ? array_merge(Helpers::available_stock_states()['positive'], Helpers::available_stock_states()['negative'])
        : ['IN_STOCK'];

      foreach (array_chunk($variation_ids, 100) as $chunk) {
        $inv_response = $square_helper->square_api_request('/inventory/counts/batch-retrieve', 'POST', [
          'catalog_object_ids' => $chunk,
          'location_ids'       => [$location_id],
          'states'             => Helpers::inventory_request_states(),
        ]);

        if (!empty($inv_response['success']) && !empty($inv_response['data']['counts'])) {
          $buckets = [];
          foreach ($inv_response['data']['counts'] as $count) {
            $obj_id = $count['catalog_object_id'] ?? '';
            $state = $count['state'] ?? '';
            if (!$obj_id || !in_array($state, $tracked_states, true)) {
              continue;
            }
            $buckets[$obj_id][] = $count;
          }
          foreach ($buckets as $obj_id => $rows) {
            $inventory_counts[$obj_id] = (float) Helpers::compute_stock_from_counts($rows);
          }
        }
      }
    }

    $variation_details = [];
    foreach ($variations as $v) {
      $v_data = $v['item_variation_data'] ?? [];
      $price_money = $v_data['price_money'] ?? null;
      $price = $price_money ? number_format($price_money['amount'] / 100, 2) : 'N/A';
      $currency = $price_money['currency'] ?? '';
      $v_id = $v['id'] ?? '';

      $variation_details[] = [
        'name' => $v_data['name'] ?? 'Unnamed',
        'sku' => $v_data['sku'] ?? '',
        'price' => $price !== 'N/A' ? $currency . ' ' . $price : 'N/A',
        'square_id' => $v_id,
        'stock' => isset($inventory_counts[$v_id]) ? $inventory_counts[$v_id] : null,
        'track_inventory' => $v_data['location_overrides'][0]['track_inventory'] ?? ($v_data['track_inventory'] ?? null),
      ];
    }

    $summary = [
      'name' => $item_data['name'] ?? 'Unknown',
      'type' => $object['type'] ?? 'ITEM',
      'is_present' => !($object['is_deleted'] ?? false),
      'updated_at' => $object['updated_at'] ?? '',
      'variation_count' => count($variations),
      'variations' => $variation_details,
      'location_id' => $location_id,
      'location_name' => $location_name,
    ];

    wp_send_json_success($summary);
  }

  /**
   * AJAX handler: remove Square link from a WooCommerce product.
   *
   * @return void
   */
  public function handle_ajax_unlink_square_product()
  {
    check_ajax_referer('sws_ajax_nonce', 'nonce');

    if (!current_user_can('manage_woocommerce')) {
      wp_send_json_error(['message' => 'You do not have permission to perform this action.']);
    }

    $product_id = isset($_POST['product_id']) ? intval($_POST['product_id']) : 0;
    if (!$product_id) {
      wp_send_json_error(['message' => 'Invalid product ID.']);
    }

    $product = wc_get_product($product_id);
    if (!$product) {
      wp_send_json_error(['message' => 'Product not found.']);
    }

    $meta_keys = ['square_product_id', 'square_variation_id', 'square_locations', 'square_absent_locations'];
    foreach ($meta_keys as $key) {
      delete_post_meta($product_id, $key);
    }

    if ($product->is_type('variable')) {
      $children = $product->get_children();
      foreach ($children as $child_id) {
        delete_post_meta($child_id, 'square_product_id');
        delete_post_meta($child_id, 'square_variation_id');
      }
    }

    wp_send_json_success(['message' => 'Square link has been removed from this product.']);
  }
}

// Display the WooCommerce notice
add_action('admin_notices', function () {
  if ($message = get_transient('square_sync_success')) {
    echo '<div class="notice notice-success is-dismissible">';
    echo '<p>' . esc_html($message) . '</p>';
    echo '</div>';
    delete_transient('square_sync_success');
  }
});
