<?php

namespace Pixeldev\SquareWooSync\Woo;

if (!defined('ABSPATH')) {
  exit; // Exit if accessed directly.
}

/**
 * Class to handle WooCommerce product creation.
 */
class CreateProduct
{

  /**
   * Entry point for creating or updating a WooCommerce product.
   *
   * @param array $wc_product_data Data for the WooCommerce product.
   * @param array $data_to_import Data indicating what should be imported.
   * @param bool $update_only Flag indicating whether to only update existing products.
   * @return int|false Product ID on success, or false on failure.
   */
  public function create_or_update_product($wc_product_data, $data_to_import, $update_only)
  {
    try {
      $product = $this->get_or_create_product_by_square_id($wc_product_data, $update_only);

      if ($update_only && !$product) {
        return false;
      }

      $this->update_common_product_properties($product, $wc_product_data, $data_to_import);

      if ('variable' === $wc_product_data['type']) {
        $this->handle_variable_product($product, $wc_product_data, $data_to_import);
      } else {
        $this->handle_simple_product($product, $wc_product_data, $data_to_import);
      }

      $product->set_status('publish');


      return $product->get_id();
    } catch (\Exception $e) {
      error_log('Error creating/updating product: ' . $e->getMessage());
      return ['status' => 'failed', 'product_id' => null, 'square_id' => $wc_product_data['square_product_id'], 'message' => $e->getMessage()];
    }
  }

  /**
   * Retrieves or creates a product based on Square product ID.
   *
   * @param array $wc_product_data Data for the WooCommerce product.
   * @param bool $update_only Indicates whether to update existing products only.
   * @return \WC_Product|false WooCommerce product object or false if not found and update_only is true.
   */
  private function get_or_create_product_by_square_id($wc_product_data, $update_only)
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

    return $product_id ? wc_get_product($product_id) : ($wc_product_data['type'] === 'simple' ? new \WC_Product_Simple() : new \WC_Product_Variable());
  }

  /**
   * Updates common properties of a WooCommerce product.
   *
   * @param \WC_Product $product WooCommerce product object.
   * @param array $wc_product_data Data for the WooCommerce product.
   * @param array $data_to_import Data indicating what should be imported.
   */
  private function update_common_product_properties($product, $wc_product_data, $data_to_import)
  {
    // Set common product properties
    if (isset($data_to_import['title']) && $data_to_import['title']) {
      $product->set_name($wc_product_data['name']);
    }
    if ($wc_product_data['type'] === 'simple') {
      if (isset($data_to_import['sku']) && $data_to_import['sku'] && isset($wc_product_data['sku'])) {
        $product->set_sku($wc_product_data['sku']);
      }
    }

    $product->update_meta_data('square_product_id', $wc_product_data['square_product_id']);

    if (isset($data_to_import['description']) && $data_to_import['description'] && isset($wc_product_data['description'])) {
      $product->set_description($wc_product_data['description']);
    }
  }

  /**
   * Handles variable products.
   *
   * @param \WC_Product_Variable $product WooCommerce variable product object.
   * @param array $wc_product_data Data for the WooCommerce product.
   * @param array $data_to_import Data indicating what should be imported.
   */
  private function handle_variable_product($product, $wc_product_data, $data_to_import)
  {
    global $wpdb;
    $product_id = $product->get_id();

    // Get the product meta data
    $square_product_id = get_post_meta($product_id, 'square_product_id', true);
    $update_only = false;
    // Output the square_product_id
    if (!empty($square_product_id)) {
      $update_only = true;
    }

    if (!$update_only) {

      $all_attribute_options = [];

      foreach ($wc_product_data['variations'] as $variation) {
        if (empty($variation['attributes'])) {
          // Fallback attribute name, assuming 'type' is a valid attribute
          $fallbackAttributeName = 'option';
          // Use variation's name as the option for the fallback attribute
          $all_attribute_options[$fallbackAttributeName][] = $variation['name'];
        } else {
          foreach ($variation['attributes'] as $attribute) {
            $all_attribute_options[$attribute['name']][] = $attribute['option'];
          }
        }
      }

      // Make sure options are unique and set them for product-level attributes
      $variation_attributes = [];
      foreach ($all_attribute_options as $name => $options) {
        $attribute_id = $this->get_or_create_global_attribute($name);

        if ($attribute_id !== false) {
          $attribute = new \WC_Product_Attribute();
          $attribute->set_id($attribute_id);
          $attribute->set_name('pa_' . wc_sanitize_taxonomy_name($name));

          $term_ids = array();
          foreach ($options as $option) {
            $term_id = $this->get_or_create_attribute_term($name, $option);

            if ($term_id !== false) {
              $term_ids[] = $term_id;
            }
          }

          $attribute->set_options($term_ids);
          $attribute->set_visible(true);
          $attribute->set_variation(true);
          $variation_attributes[] = $attribute;
        }
      }

      // Get existing attributes and merge them with the new variation attributes
      $existing_attributes = $product->get_attributes();
      foreach ($existing_attributes as $name => $existing_attribute) {
        if (!$existing_attribute->get_variation()) {
          $variation_attributes[] = $existing_attribute; // Preserve non-variation attributes
        }
      }

      $product->set_attributes($variation_attributes);
      $product->save(); // Save to get ID for variations
    }

    // Direct SQL to get variation IDs and their square_product_id
    $sql = "SELECT post_id, meta_value as square_product_id FROM {$wpdb->postmeta} 
    WHERE post_id IN (
        SELECT ID FROM {$wpdb->posts} 
        WHERE post_parent = %d AND post_type = 'product_variation'
    ) AND meta_key = 'square_product_id'";

    $current_variations = $wpdb->get_results($wpdb->prepare($sql, $product_id), ARRAY_A);

    // Extract square_product_ids and their corresponding post IDs
    $current_square_ids = array_column($current_variations, 'square_product_id', 'post_id');

    // Unset the original variations array as it's no longer needed
    unset($current_variations);

    $imported_square_ids = array_column($wc_product_data['variations'], 'variation_square_id');

    foreach ($current_square_ids as $variation_id => $square_id) {
      if (!in_array($square_id, $imported_square_ids)) {
        wp_delete_post($variation_id, true);
      }
    }

    // Retrieve the parent product ID and parent SKU
    $parent_product_id = $product->get_id();
    $parent_sku = $product->get_sku();

    // Collect all SKUs from the provided variations data
    $provided_variation_skus = [];
    foreach ($wc_product_data['variations'] as $variation_data) {
      if (!empty($variation_data['sku'])) {
        $provided_variation_skus[] = $variation_data['sku'];
      }
    }

    foreach ($wc_product_data['variations'] as $variation_data) {
      $existing_variation_id = null;

      // Query for existing variations of this product with the same square_product_id
      $args = array(
        'post_type' => 'product_variation',
        'post_status' => 'publish',
        'posts_per_page' => -1,
        'post_parent' => $parent_product_id, // Limit search to variations of this product
        'meta_query' => array(
          array(
            'key' => 'square_product_id',
            'value' => $variation_data['variation_square_id'],
          ),
        ),
        'fields' => 'ids',
      );

      $existing_variations = get_posts($args);

      if (!empty($existing_variations)) {
        $existing_variation_id = $existing_variations[0]; // Assuming there's only one match
      }

      // Use the existing variation ID if found, or create a new variation
      $variation = $existing_variation_id ? wc_get_product($existing_variation_id) : new \WC_Product_Variation();

      $variation->set_parent_id($parent_product_id);

      // Set SKU for variation if it doesn't match parent's SKU or any other variation SKU
      if (!empty($variation_data['sku'])) {
        if ($variation_data['sku'] !== $parent_sku && count(array_keys($provided_variation_skus, $variation_data['sku'])) === 1) {
          $variation->set_sku($variation_data['sku']);
          error_log('Set SKU for variation: ' . $variation_data['sku']);
        } else {
          error_log('Variation SKU matches parent SKU or another variation SKU, not setting SKU for variation.');
        }
      }

      if (isset($data_to_import['stock']) && $data_to_import['stock'] && isset($variation_data['stock'])) {
        $variation->set_manage_stock(true);
        $variation->set_stock_quantity($variation_data['stock']);
      }

      if (isset($data_to_import['price']) && $data_to_import['price'] && isset($variation_data['price'])) {
        $variation->set_regular_price($variation_data['price']);
      }

      if (!$update_only) {
        $variation_attributes = [];

        if (empty($variation_data['attributes'])) {
          $default_attr_slug = 'attribute_pa_option';
          $variation_attributes[$default_attr_slug] = sanitize_title($variation_data['name']);
        } else {
          foreach ($variation_data['attributes'] as $attribute) {
            $attr_slug = 'attribute_pa_' . sanitize_title($attribute['name']);
            $variation_attributes[$attr_slug] = sanitize_title($attribute['option']);
          }
        }

        $variation->set_attributes($variation_attributes);
      }

      $variation->update_meta_data('square_product_id', $variation_data['variation_square_id']);
      $variation->save();

      // Add the new variation SKU to the list to ensure uniqueness across iterations
      if ($variation->get_sku()) {
        $provided_variation_skus[] = $variation->get_sku();
      }
    }


    $product->save();
  }


  /**
   * Handles simple products.
   *
   * @param \WC_Product_Simple $product WooCommerce simple product object.
   * @param array $wc_product_data Data for the WooCommerce product.
   * @param array $data_to_import Data indicating what should be imported.
   */
  private function handle_simple_product($product, $wc_product_data, $data_to_import)
  {
    // For simple products
    if (isset($data_to_import['price']) && $data_to_import['price'] && isset($wc_product_data['price'])) {
      $product->set_regular_price($wc_product_data['price']);
    }

    if (isset($data_to_import['stock']) && $data_to_import['stock'] && isset($wc_product_data['stock'])) {
      $product->set_manage_stock(true);
      $product->set_stock_quantity($wc_product_data['stock']);
    }

    // Handle attributes for simple products (if any)
    $attributes = [];
    if (isset($wc_product_data['attributes'])) {
      foreach ($wc_product_data['attributes'] as $name => $value) {
        $attribute_id = $this->get_or_create_global_attribute($name);
        if ($attribute_id !== false) {
          $attribute = new \WC_Product_Attribute();
          $attribute->set_id($attribute_id);
          $attribute->set_name('pa_' . wc_sanitize_taxonomy_name($name));

          $term_id = $this->get_or_create_attribute_term($name, $value);
          $attribute->set_options($term_id ? [$term_id] : []);
          $attribute->set_visible(true);
          $attributes[] = $attribute;
        }
      }
      $product->set_attributes($attributes);
    }
    $product->save();
  }

  private function ensure_taxonomy_exists($attribute_name)
  {
    $taxonomy = 'pa_' . wc_sanitize_taxonomy_name($attribute_name);
    if (!taxonomy_exists($taxonomy)) {
      // Register the taxonomy
      register_taxonomy($taxonomy, 'product', array(
        'label' => $attribute_name,
        'public' => true,
        'show_ui' => true,
        'show_in_quick_edit' => false,
        'show_admin_column' => true,
        'hierarchical' => false,
        'show_in_menu' => true,
      ));

      // Clear the cache to ensure the new taxonomy is immediately available
      delete_option('woocommerce_attribute_taxonomies');
      wp_cache_flush();
    }
  }

  /**
   * Retrieves or creates a global WooCommerce attribute.
   *
   * @param string $attribute_name The name of the attribute.
   * @return int|bool The attribute ID if successful, or false on failure.
   */
  private function get_or_create_global_attribute($attribute_name)
  {
    $taxonomy = 'pa_' . wc_sanitize_taxonomy_name($attribute_name);

    if (!taxonomy_exists($taxonomy)) {
      // Create the attribute if it doesn't exist
      $args = array(
        'name' => $attribute_name,
        'slug' => wc_sanitize_taxonomy_name($attribute_name),
        'type' => 'select',
        'order_by' => 'menu_order',
        'has_archives' => true,
      );
      $result = wc_create_attribute($args);

      if (is_wp_error($result)) {
        error_log('Error creating attribute: ' . $result->get_error_message());
        return false;
      }

      // Get the ID of the created attribute
      $attribute_id = $result;
    } else {
      $attribute_id = wc_attribute_taxonomy_id_by_name($taxonomy);
    }

    return $attribute_id;
  }

  /**
   * Retrieves or creates a WooCommerce attribute term.
   *
   * @param string $attribute_name The name of the attribute.
   * @param string $term_slug The slug of the term.
   * @return int|bool The term ID if successful, or false on failure.
   */
  private function get_or_create_attribute_term($attribute_name, $term_slug)
  {
    $this->ensure_taxonomy_exists($attribute_name);
    $taxonomy = 'pa_' . wc_sanitize_taxonomy_name($attribute_name);

    $term = get_term_by('slug', $term_slug, $taxonomy);
    if (!$term) {
      $result = wp_insert_term($term_slug, $taxonomy, array('slug' => $term_slug));
      if (is_wp_error($result)) {
        error_log('Error creating term: ' . $result->get_error_message());
        return false;
      }
      $term_id = $result['term_id'];
    } else {
      $term_id = $term->term_id;
    }

    return $term_id;
  }

}
