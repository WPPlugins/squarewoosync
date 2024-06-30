<?php

namespace Pixeldev\SquareWooSync\Woo;

use Pixeldev\SquareWooSync\Square\SquareHelper;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Class to handle WooCommerce import to Square.
 */
class WooImport
{

    /**
     * Imports products from WooCommerce to Square in batches of 50 and uses the Square API helper function.
     *
     * @param array $products Array of products to import.
     * @param bool $exportSynced Whether to export synced products or not.
     * @return array Aggregate of API responses.
     */
    public function import_products($products = [], $exportSynced = 1)
    {
        // Check for WooCommerce dependency
        if (!class_exists('WooCommerce')) {
            return new \WP_Error('missing_dependency', __('WooCommerce must be installed and activated.', 'pixeldev'));
        }

        $responses = [];
        $square = new SquareHelper();

        try {
            // Synchronize categories between WooCommerce and Square
            $category_map = $this->create_square_categories_from_woocommerce();

            // Fetch all products if $products array is empty
            if (empty($products)) {
                $per_page = 50;
                $page = 1;

                do {
                    $args = array(
                        'status' => 'publish',
                        'limit' => $per_page,
                        'paginate' => true,
                        'page' => $page,
                        'return' => 'objects',
                    );

                    // Add meta query if exportSynced is false
                    // if (!$exportSynced) {
                    //     $args['meta_query'] = array(
                    //         array(
                    //             'key'     => 'square_product_id',
                    //             'compare' => 'NOT EXISTS',
                    //         ),
                    //     );
                    // }

                    $result = wc_get_products($args);
                    $products = $result->products;
                    $responses = array_merge($responses, $this->process_products($products, $square, $exportSynced, $category_map));

                    $page++;
                } while ($page <= $result->max_num_pages);
            } else {
                // Process the provided products array directly
                $responses = $this->process_products($products, $square, $exportSynced, $category_map);
            }

            return $responses;
        } catch (\Exception $e) {
            $existing_options = get_option('square-woo-sync_settings', array());
            $existing_options['exportStatus'] = 0;
            $existing_options['exportResults'] = array('error' => $e->getMessage());
            update_option('square-woo-sync_settings', $existing_options);
            return new \WP_Error('import_failed', __('Failed to import products: ', 'pixeldev') . $e->getMessage());
        }
    }


    private function process_products($products, $square, $exportSynced, $category_map)
    {
        $square_options = $this->fetch_square_item_options($square);

        $square_data = [
            'idempotency_key' => wp_generate_uuid4(),
            'batches' => []
        ];

        $batch = [
            'objects' => []
        ];

        foreach ($products as $product) {
            // Check if exportSynced is false and the product has a Square product ID
            if ($exportSynced === 0 && get_post_meta($product->get_id(), 'square_product_id', true)) {
                continue; // Skip this product
            }

            $batch['objects'][] = $this->format_product_for_square($product, $square_options, $square, $category_map);
        }

        $square_data['batches'][] = $batch;

        $response = $square->square_api_request('/catalog/batch-upsert', 'POST', $square_data);

        $this->update_wc_product_with_square_ids($response);

        return [$response];
    }


    private function fetch_square_item_options($square)
    {
        $response = $square->square_api_request('/catalog/list?types=ITEM_OPTION');
        if (isset($response['data']['objects'])) {
            return $response['data']['objects'];
        }
        return [];
    }


    public function update_square_inventory_counts($products)
    {
        $changes = [];
        $settings = get_option('square-woo-sync_settings', []);
        $location = $settings['location'] ?? null;

        foreach ($products as $product) {
            $wc_product_id = $product->get_id();
            $quantity = $product->get_stock_quantity();

            if ($product->is_type('simple')) {
                $square_product_id = get_post_meta($wc_product_id, 'square_product_id', true);
                $square_helper = new SquareHelper();
                $res = $square_helper->get_square_item_details($square_product_id);
                if (!empty($res) && isset($res['object']['item_data']['variations'][0]['id'])) {
                    $square_product_id = $res['object']['item_data']['variations'][0]['id'];
                    $this->prepare_inventory_change($changes, $square_product_id, $quantity, $location);
                }
            } elseif ($product->is_type('variable')) {
                $variations = $product->get_children();
                foreach ($variations as $variation_id) {
                    $variation = wc_get_product($variation_id);
                    $variation_square_id = $variation->get_meta('square_product_id', true);
                    $variation_quantity = $variation->get_stock_quantity();
                    $this->prepare_inventory_change($changes, $variation_square_id, $variation_quantity, $location);
                }
            }
        }
        if (!empty($changes)) {
            $this->send_inventory_updates_to_square($changes);
        }
    }

    private function prepare_inventory_change(&$changes, $square_product_id, $quantity, $location)
    {
        if ($square_product_id && $quantity !== null) {
            $changes[] = [
                'physical_count' => [
                    'catalog_object_id' => $square_product_id,
                    'location_id' => $location,
                    'occurred_at' => gmdate('Y-m-d\TH:i:s\Z'),
                    'state' => 'IN_STOCK',
                    'quantity' => (string) $quantity
                ],
                'type' => 'PHYSICAL_COUNT'
            ];
        }
    }


    private function send_inventory_updates_to_square($changes)
    {
        $endpoint = '/inventory/changes/batch-create';
        $batch_size = 100; // Square API limit
        $square = new SquareHelper();

        // Break changes into smaller batches
        $chunks = array_chunk($changes, $batch_size);

        foreach ($chunks as $chunk) {
            $data = [
                'idempotency_key' => uniqid('sq_', true),
                'changes' => $chunk
            ];

            $response = $square->square_api_request($endpoint, 'POST', $data);

            // Log or handle the response
            if ($response['success']) {
                error_log('Successfully updated inventory in Square.');
            } else {
                error_log('Failed to update inventory in Square: ' . $response['error']);
            }
        }
    }




    /**
     * Formats a WooCommerce product to match the structure required by the Square API.
     *
     * @param \WC_Product $product The WooCommerce product object.
     * @param array $square_options The Square item options.
     * @param SquareHelper $square The Square API helper instance.
     * @param array $category_map The map of WooCommerce category IDs to Square category IDs.
     * @return array The product data formatted for Square.
     */
    private function format_product_for_square(\WC_Product $product, &$square_options, $square, $category_map)
    {
        $settings = get_option('square-woo-sync_settings', []);
        $location = isset($settings['location']) ? $settings['location'] : null;

        $productId = $product->get_id() ? '#' . $product->get_id() : '#temp_' . wp_generate_uuid4();

        // Set temporary ID for the product
        update_post_meta($product->get_id(), '_temporary_square_id', $productId);

        // Ensure the description does not exceed 4096 characters
        $description = $product->get_description();
        if (strlen($description) > 4096) {
            $description = substr($description, 0, 4095);
        }

        // Get product categories and map to Square category IDs
        $wc_category_ids = $product->get_category_ids();
        $square_category_ids = array_map(function ($wc_category_id) use ($category_map) {
            return $category_map[$wc_category_id] ?? null;
        }, $wc_category_ids);
        $square_category_ids = array_filter($square_category_ids); // Remove null values

        $product_data = [
            'type' => 'ITEM',
            'id' => $productId,
            'present_at_all_locations' => false,
            'present_at_location_ids' => $location ? [$location] : [],
            'item_data' => [
                'name' => $product->get_name(),
                'description' => $description,
                'variations' => [],
                'item_options' => [],
                'category_id' => !empty($square_category_ids) ? $square_category_ids[0] : null, // Use the first category for simplicity
            ],
        ];

        $item_options_map = [];
        $item_options = [];

        if ($product->is_type('simple')) {
            $simple_price = (float) $product->get_price();
            $product_data['item_data']['variations'][] = [
                'type' => 'ITEM_VARIATION',
                'id' => $productId . '_var',
                'item_variation_data' => [
                    'sku' => $product->get_sku(),
                    'name' => $product->get_name(),
                    'pricing_type' => 'FIXED_PRICING',
                    'price_money' => [
                        'amount' => intval($simple_price * 100),
                        'currency' => get_woocommerce_currency()
                    ],
                ],
                'present_at_all_locations' => false,
                'present_at_location_ids' => $location ? [$location] : [],
            ];
        } elseif ($product->is_type('variable')) {
            foreach ($product->get_children() as $child_id) {
                $variation = wc_get_product($child_id);
                $var_price = (float) $variation->get_price();

                $variation_temp_id = '#' . $child_id;
                update_post_meta($child_id, '_temporary_square_id', $variation_temp_id); // Set temporary ID for the variation

                $variation_options = [];
                $attributes = [];
                foreach ($variation->get_variation_attributes() as $attr_key => $attr_value) {
                    $taxonomy = str_replace('attribute_', '', $attr_key);
                    $term = get_term_by('slug', $attr_value, $taxonomy);

                    if (!$term) {
                        // Handle local (product-specific) attributes
                        $attr_name = wc_attribute_label($taxonomy);
                        $attr_value_name = $attr_value;

                        if (!isset($item_options_map[$attr_name])) {
                            $square_option_id = $this->get_square_option_id($attr_name, $square_options, $square, $attr_value_name);
                            if (!$square_option_id) {
                                error_log("Failed to retrieve or create Square option ID for attribute: $attr_name with value: $attr_value_name");
                                continue; // Skip if the Square option ID could not be retrieved or created
                            }
                            $item_options_map[$attr_name] = $square_option_id;
                            $item_options[] = [
                                'item_option_id' => $square_option_id
                            ];
                        } else {
                            $square_option_id = $item_options_map[$attr_name];
                        }

                        $attributes[] = "{$attr_name}: {$attr_value_name}";

                        $item_option_value_id = $this->get_square_option_value_id($square_option_id, $attr_value_name, $square_options, $square);

                        if (!$item_option_value_id) {
                            error_log("Failed to retrieve or create Square option value ID for attribute: $attr_name with value: $attr_value_name");
                            continue; // Skip if the Square option value ID could not be retrieved or created
                        }
                        $variation_options[] = [
                            'item_option_id' => $square_option_id,
                            'item_option_value_id' => $item_option_value_id
                        ];
                    } else {
                        $attr_name = wc_attribute_label($taxonomy);
                        $attr_value_slug = $term->slug;

                        if (!isset($item_options_map[$attr_name])) {
                            $square_option_id = $this->get_square_option_id($attr_name, $square_options, $square, $attr_value_slug);
                            if (!$square_option_id) {
                                error_log("Failed to retrieve or create Square option ID for attribute: $attr_name with slug: $attr_value_slug");
                                continue; // Skip if the Square option ID could not be retrieved or created
                            }
                            $item_options_map[$attr_name] = $square_option_id;
                            $item_options[] = [
                                'item_option_id' => $square_option_id
                            ];
                        } else {
                            $square_option_id = $item_options_map[$attr_name];
                        }

                        $attributes[] = "{$attr_name}: {$attr_value_slug}";

                        $item_option_value_id = $this->get_square_option_value_id($square_option_id, $attr_value_slug, $square_options, $square);

                        if (!$item_option_value_id) {
                            error_log("Failed to retrieve or create Square option value ID for attribute: $attr_name with slug: $attr_value_slug");
                            continue; // Skip if the Square option value ID could not be retrieved or created
                        }
                        $variation_options[] = [
                            'item_option_id' => $square_option_id,
                            'item_option_value_id' => $item_option_value_id
                        ];
                    }
                }

                $variation_name = implode(", ", $attributes);

                $product_data['item_data']['variations'][] = [
                    'type' => 'ITEM_VARIATION',
                    'id' => $variation_temp_id,
                    'item_variation_data' => [
                        'sku' => $variation->get_sku(),
                        'name' => $variation_name,
                        'pricing_type' => 'FIXED_PRICING',
                        'price_money' => [
                            'amount' => intval($var_price * 100),
                            'currency' => get_woocommerce_currency()
                        ],
                        'item_option_values' => $variation_options,
                        'ordinal' => $variation->get_menu_order(),
                        'track_inventory' => $variation->managing_stock(),
                        'sellable' => true,
                        'stockable' => true
                    ],
                    'present_at_all_locations' => false,
                    'present_at_location_ids' => $location ? [$location] : [],
                ];

                if (count($item_options) > 6) {
                    error_log('Square API limitation: An item can have at most 6 item options.');
                    break; // Avoid exceeding the limit
                }
            }
        }

        $product_data['item_data']['item_options'] = array_slice($item_options, 0, 6); // Limit to 6 item options

        return $product_data;
    }


    private function get_square_option_id($attr_name, &$square_options, $square, $attr_value_slug)
    {
        foreach ($square_options as $option) {
            if (is_array($option) && isset($option['item_option_data']['name']) && strtolower($option['item_option_data']['name']) === strtolower($attr_name)) {
                return $option['id'];
            }
        }

        // Create the option with an initial placeholder value
        $new_option_id = '#' . wp_generate_uuid4();
        $new_value_id = '#' . wp_generate_uuid4();
        $new_option = [
            'type' => 'ITEM_OPTION',
            'id' => $new_option_id,
            'item_option_data' => [
                'name' => $attr_name,
                'show_colors' => false,
                'values' => [
                    [
                        'type' => 'ITEM_OPTION_VAL',
                        'id' => $new_value_id,
                        'item_option_value_data' => [
                            'item_option_id' => $new_option_id,
                            'name' => $attr_value_slug
                        ]
                    ]
                ]
            ]
        ];

        $response = $square->square_api_request('/catalog/object', 'POST', [
            'idempotency_key' => wp_generate_uuid4(),
            'object' => $new_option
        ]);

        if (isset($response['data']['catalog_object'])) {
            $square_options[] = $response['data']['catalog_object'];
            return $response['data']['catalog_object']['id'];
        } else {
            error_log("Square API request failed when creating new item option. Response: " . json_encode($response));
            return null;
        }
    }


    private function get_square_option_value_id($square_option_id, $attr_value_slug, &$square_options, $square)
    {
        foreach ($square_options as &$option) {
            if (is_array($option) && $option['id'] === $square_option_id) {
                foreach ($option['item_option_data']['values'] as $value) {
                    if (strtolower($value['item_option_value_data']['name']) === strtolower($attr_value_slug)) {
                        return $value['id'];
                    }
                }

                // Create the value and link it to the existing option
                $new_value_id = '#' . wp_generate_uuid4();
                $new_value = [
                    'type' => 'ITEM_OPTION_VAL',
                    'id' => $new_value_id,
                    'item_option_value_data' => [
                        'item_option_id' => $square_option_id,
                        'name' => $attr_value_slug
                    ]
                ];

                $response = $square->square_api_request('/catalog/object', 'POST', [
                    'idempotency_key' => wp_generate_uuid4(),
                    'object' => $new_value
                ]);

                if (isset($response['data']['catalog_object'])) {
                    $option['item_option_data']['values'][] = $response['data']['catalog_object']; // Update local options array
                    return $response['data']['catalog_object']['id'];
                } else {
                    error_log("Square API request failed when creating new item option value. Response: " . json_encode($response));
                    return null;
                }
            }
        }

        error_log("Failed to find or create Square option value ID for option ID: $square_option_id with slug: $attr_value_slug");
        return null;
    }


    public function update_wc_product_with_square_ids($square_response)
    {
        if ($square_response['success'] && !empty($square_response['data']['id_mappings'])) {
            foreach ($square_response['data']['id_mappings'] as $id_map) {
                $wc_product_id = $this->wc_get_product_id_by_temp_id($id_map['client_object_id']);
                if ($wc_product_id) {
                    $product = wc_get_product($wc_product_id);
                    if ($product) {
                        if ($product->is_type('variable')) {
                            // Set the Square ID for the main variable product
                            if ($id_map['client_object_id'] === '#' . $product->get_id()) {
                                update_post_meta($product->get_id(), 'square_product_id', $id_map['object_id']);
                            }
                            // For variable products, map the variations
                            $variations = $product->get_children();
                            foreach ($variations as $variation_id) {
                                $variation = wc_get_product($variation_id);
                                $variation_temp_id = '#' . $variation_id;
                                if ($variation && $variation_temp_id === $id_map['client_object_id']) {
                                    update_post_meta($variation_id, 'square_product_id', $id_map['object_id']);
                                }
                            }
                        } else {
                            // For simple products, map directly
                            if ($id_map['client_object_id'] === '#' . $product->get_id()) {
                                update_post_meta($product->get_id(), 'square_product_id', $id_map['object_id']);
                            }
                        }
                    }
                }
            }
        } else {
            error_log("Invalid square response or no id_mappings");
        }
    }

    private function wc_get_product_id_by_temp_id($temp_id)
    {
        global $wpdb;
        // Find a product or variation with the matching temporary ID
        $query = "SELECT pm.post_id 
                  FROM {$wpdb->postmeta} pm
                  INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
                  WHERE pm.meta_key = '_temporary_square_id' 
                  AND pm.meta_value = %s 
                  AND (p.post_type = 'product' OR p.post_type = 'product_variation')";

        return $wpdb->get_var($wpdb->prepare($query, $temp_id));
    }

    /**
     * Creates Square categories based on WooCommerce categories and returns the Square category IDs.
     *
     * @return array Associative array of WooCommerce category IDs and their corresponding Square category IDs.
     */
    public function create_square_categories_from_woocommerce()
    {
        // Retrieve all WooCommerce categories
        $wc_categories = get_terms([
            'taxonomy' => 'product_cat',
            'hide_empty' => false,
        ]);

        if (is_wp_error($wc_categories)) {
            return new \WP_Error('category_retrieval_failed', __('Failed to retrieve WooCommerce categories.', 'pixeldev'));
        }

        $square_helper = new SquareHelper();
        $square_category_ids = [];
        $existing_square_categories = $this->fetch_square_categories($square_helper);

        foreach ($wc_categories as $wc_category) {
            $wc_category_name = $wc_category->name;

            // Check if category already exists in Square
            $square_category_id = $this->find_square_category_id($existing_square_categories, $wc_category_name);

            // If category does not exist in Square, create it
            if (!$square_category_id) {
                $square_category_id = $this->create_square_category($square_helper, $wc_category_name);
            }

            if ($square_category_id) {
                $square_category_ids[$wc_category->term_id] = $square_category_id;
            }
        }

        return $square_category_ids;
    }

    /**
     * Fetches existing Square categories.
     *
     * @param SquareHelper $square_helper The Square API helper instance.
     * @return array List of existing Square categories.
     */
    private function fetch_square_categories($square_helper)
    {
        $response = $square_helper->square_api_request('/catalog/list?types=CATEGORY');
        if (isset($response['data']['objects'])) {
            return $response['data']['objects'];
        }
        return [];
    }

    /**
     * Finds a Square category ID by name.
     *
     * @param array $existing_square_categories List of existing Square categories.
     * @param string $category_name The name of the category to find.
     * @return string|null The Square category ID if found, null otherwise.
     */
    private function find_square_category_id($existing_square_categories, $category_name)
    {
        foreach ($existing_square_categories as $category) {
            if (isset($category['category_data']['name']) && strtolower($category['category_data']['name']) === strtolower($category_name)) {
                return $category['id'];
            }
        }
        return null;
    }

    /**
     * Creates a new Square category.
     *
     * @param SquareHelper $square_helper The Square API helper instance.
     * @param string $category_name The name of the category to create.
     * @return string|null The ID of the newly created Square category, null if creation failed.
     */
    private function create_square_category($square_helper, $category_name)
    {
        $new_category_id = '#' . wp_generate_uuid4();
        $new_category = [
            'type' => 'CATEGORY',
            'id' => $new_category_id,
            'category_data' => [
                'name' => $category_name,
            ],
        ];

        $response = $square_helper->square_api_request('/catalog/object', 'POST', [
            'idempotency_key' => wp_generate_uuid4(),
            'object' => $new_category,
        ]);

        if (isset($response['data']['catalog_object'])) {
            return $response['data']['catalog_object']['id'];
        } else {
            error_log("Square API request failed when creating new category. Response: " . json_encode($response));
            return null;
        }
    }
};
