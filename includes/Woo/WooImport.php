<?php

namespace Pixeldev\SquareWooSync\Woo;

use Pixeldev\SquareWooSync\Logger\Logger;
use Pixeldev\SquareWooSync\Square\SquareHelper;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Class to handle WooCommerce import to Square.
 */
class WooImport
{

    public function __construct()
    {
        // Register hooks for bulk actions
        add_filter('bulk_actions-edit-product', [$this, 'register_bulk_actions']);
        add_filter('handle_bulk_actions-edit-product', [$this, 'handle_bulk_action'], 10, 3);

        // Hook for displaying admin notices
        add_action('admin_notices', [$this, 'bulk_action_notices']);

        // Cron job setup
        add_action('squarewoosync_export_bulk_products', [$this, 'squarewoosync_export_products']);
    }

    public function register_bulk_actions($bulk_actions)
    {
        // Add a new custom bulk action to export products to Square
        $bulk_actions['squarewoosync_schedule_import_to_square'] = __('Export to Square', 'squarewoosync');
        return $bulk_actions;
    }

    /**
     * Register custom bulk action for starting the cron job to import products to Square.
     */
    public function bulk_action_notices()
    {
        // Check if a cron job was successfully scheduled
        if (!empty($_REQUEST['squarewoosync_cron_scheduled'])) {
            echo '<div class="notice notice-success is-dismissible"><p>' . __('Export to Square initiated.', 'squarewoosync') . '</p></div>';
        }

        // Check if a cron job is already scheduled
        if (!empty($_REQUEST['squarewoosync_cron_already_scheduled'])) {
            echo '<div class="notice notice-warning is-dismissible"><p>' . __('A export job is already running. Please wait until the current job finishes.', 'squarewoosync') . '</p></div>';
        }
    }

    /**
     * Handle the custom bulk action to start the cron job for importing products to Square.
     */
    public function handle_bulk_action($redirect_to, $doaction, $post_ids)
    {
        if ($doaction !== 'squarewoosync_schedule_import_to_square') {
            return $redirect_to;
        }

        // Check if the cron job is already scheduled
        $next_scheduled = wp_next_scheduled('squarewoosync_export_bulk_products');

        if ($next_scheduled) {
            // Cron job is already scheduled, so display a notice and do not schedule a new one
            $redirect_to = add_query_arg('squarewoosync_cron_already_scheduled', '1', $redirect_to);
            return $redirect_to;
        }


        $uniqueProcessId = wp_generate_uuid4();

        // Schedule the cron job if no other job is scheduled
        wp_schedule_single_event(time() + 10, 'squarewoosync_export_bulk_products', [['process_id' => $uniqueProcessId, 'post_ids' => $post_ids]]);

        Logger::log('info', 'Product export to Square initiated', ['process_id' => $uniqueProcessId]);

        // Add a success notice for the user by redirecting with a query parameter
        $redirect_to = add_query_arg('squarewoosync_cron_scheduled', '1', $redirect_to);

        return $redirect_to;
    }

    /**
     * Run the product import via the cron job.
     */
    public function squarewoosync_export_products($args)
    {
        // Ensure the argument is an array and contains the expected keys
        if (!is_array($args) || !isset($args['process_id']) || !isset($args['post_ids'])) {
            // Handle error or return early if arguments are incorrect
            return;
        }

        $process_id = $args['process_id'];
        $post_ids = $args['post_ids'];
        // Set a transient to indicate the job is running
        set_transient('squarewoosync_export_running', true, 15 * MINUTE_IN_SECONDS);



        // Get all published WooCommerce products
        $products = [];
        foreach ($post_ids as $post_id) {
            $product = wc_get_product($post_id);
            if ($product) {
                $products[] = $product;
            }
        }

        if (!empty($products)) {
            Logger::log('success', 'Started exporting products to Square', ['parent_id' => $process_id, 'product_count' => count($products)]);

            // Call the import_products method to process the products
            $response = $this->import_products($process_id, $products, 1, 1);
            $inventoryResult = $this->update_square_inventory_counts($products);
            // Log the response
            if (is_wp_error($response)) {
                $error_message = $response->get_error_message();
                Logger::log('error', 'Error during product export: ' . $error_message, ['parent_id' => $process_id]);
            } else {
                if (is_array($response)) {
                    foreach ($response as $resp) {
                        if (!empty($resp['success']) && !empty($resp['data']['objects'])) {
                            foreach ($resp['data']['objects'] as $object) {
                                // Check if the object is an ITEM type
                                if ($object['type'] === 'ITEM' && isset($object['item_data']['name'])) {
                                    $product_name = $object['item_data']['name'];
                                    Logger::log('success', 'Product "' . $product_name . '" exported to Square successfully.', ['parent_id' => $process_id]);
                                }
                            }
                        } else {
                            Logger::log('error', 'No products found in the export response or export failed.', ['parent_id' => $process_id]);
                        }
                    }
                } else {
                    Logger::log('error', 'Unexpected response format.', ['parent_id' => $process_id]);
                }
            }
        } else {
            Logger::log('info', 'No products found to export', ['parent_id' => $process_id]);
        }

        // Job finished, delete the transient
        delete_transient('squarewoosync_export_running');
    }


    /**
     * Import products from WooCommerce to Square in batches of 50.
     *
     * @param array $products Array of product objects to import.
     * @param bool $exportSynced Whether to export already synced products.
     * @param string $process_id The unique process ID for the batch.
     * @return array|WP_Error Aggregate of API responses or WP_Error on failure.
     */
    public function import_products($process_id, $products = [], $exportSynced = 1, $per_batch = 50)
    {
        // Check for WooCommerce dependency
        if (!class_exists('WooCommerce')) {
            return new \WP_Error('missing_dependency', esc_html__('WooCommerce must be installed and activated.', 'squarewoosync'));
        }

        $responses = [];
        $square = new SquareHelper();

        try {
            // Fetch all products if $products array is empty
            if (empty($products)) {
                $per_page = $per_batch;
                $page = 1;

                do {
                    $args = array(
                        'status' => 'publish',
                        'limit' => $per_page,
                        'paginate' => true,
                        'page' => $page,
                        'return' => 'objects',
                    );

                    $result = wc_get_products($args);
                    $products = $result->products;
                    $process_result = $this->process_products($products, $square, $exportSynced, $process_id);

                    // Check if the process_products returned an error
                    if (is_wp_error($process_result)) {
                        continue;
                    }

                    $responses = array_merge($responses, $process_result);

                    $page++;
                } while ($page <= $result->max_num_pages);
            } else {
                // Process the provided products array in batches
                $chunks = array_chunk($products, $per_batch); // Split products into batches
            
                foreach ($chunks as $chunk) {
                    $process_result = $this->process_products($chunk, $square, $exportSynced, $process_id);
            
                    // Check if the process_products returned an error
                    if (is_wp_error($process_result)) {
                        continue;
                    }
            
                    $responses = array_merge($responses, $process_result);
                }
            }

            return $responses;
        } catch (\Exception $e) {
            $existing_options = get_option('square-woo-sync_settings', array());
            $existing_options['exportStatus'] = 0;
            $existing_options['exportResults'] = array('error' => $e->getMessage());
            update_option('square-woo-sync_settings', $existing_options);
            return new \WP_Error('import_failed', esc_html__('Failed to import products: ', 'squarewoosync') . esc_html($e->getMessage()));
        }
    }


    private function process_products($products, $square, $exportSynced, $process_id)
    {
        try {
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

                $formatted_product = $this->format_product_for_square($product, $square_options, $square, $process_id);

                // Only add the product if it has valid data
                if ($formatted_product !== null) {
                    $batch['objects'][] = $formatted_product;
                }
            }

            // Only add the batch if there are objects to upsert
            if (!empty($batch['objects'])) {
                $square_data['batches'][] = $batch;

                $response = $square->square_api_request('/catalog/batch-upsert', 'POST', $square_data);
                if ($response['success'] === false) {
                    return new \WP_Error('process_failed', __('Failed to process batch: ', 'squarewoosync') . $response['error']);
                }

                $this->update_wc_product_with_square_ids($response);

                return [$response];
            }

            return [];
        } catch (\Exception $e) {
            // Log and handle the exception
            return new \WP_Error('process_failed', __('Failed to process products: ', 'squarewoosync') . $e->getMessage());
        }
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
     * @return array The product data formatted for Square.
     */
    private function format_product_for_square(\WC_Product $product, &$square_options, $square, $process_id)
    {
        try {
            $settings = get_option('square-woo-sync_settings', []);
            $location = isset($settings['location']) ? $settings['location'] : null;

            $productId = $product->get_id() ? '#' . $product->get_id() : '#temp_' . wp_generate_uuid4();

            // Set temporary ID for the product
            update_post_meta($product->get_id(), '_temporary_square_id', $productId);

            // Ensure the description does not exceed 4096 characters
            $description = $product->get_description();
            if (strlen($description) > 4096) {
                $description = substr(esc_html($description), 0, 4095);
            }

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
                ],
            ];

            $item_options_map = [];
            $item_options = [];
            $variation_combinations = [];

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
                $skip_product = false;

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
                                    $skip_product = true;
                                    break; // Exit the loop if the Square option ID could not be retrieved or created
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
                                $skip_product = true;
                                break; // Exit the loop if the Square option value ID could not be retrieved or created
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
                                    $skip_product = true;
                                    break; // Exit the loop if the Square option ID could not be retrieved or created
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
                                $skip_product = true;
                                break; // Exit the loop if the Square option value ID could not be retrieved or created
                            }
                            $variation_options[] = [
                                'item_option_id' => $square_option_id,
                                'item_option_value_id' => $item_option_value_id
                            ];
                        }
                    }


                    // Check if the variation has fewer than 2 item options
                    // if (count($variation_options) < 2) {
                    //     error_log("Skipping product {$product->get_name()} (ID: {$productId}) because it has a variation with fewer than 2 item option values.");
                    //     $skip_product = true;
                    //     break; // Exit the loop and skip the entire product
                    // }

                    // Check for duplicate item option value combinations
                    $combination_key = implode('|', array_map(function ($option) {
                        return $option['item_option_id'] . ':' . $option['item_option_value_id'];
                    }, $variation_options));

                    if (isset($variation_combinations[$combination_key])) {
                        error_log("Skipping product {$product->get_name()} (ID: {$productId}) because it has duplicate variation option combinations.");
                        $skip_product = true;
                        break; // Exit the loop and skip the entire product
                    }

                    $variation_combinations[$combination_key] = true;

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

                if ($skip_product) {
                    error_log("Product {$product->get_name()} (ID: {$productId}) is being skipped due to invalid variations.");
                    // Ensure this Logger class is defined
                    Logger::log('error', "Product {$product->get_name()} is being skipped because it contains invalid variations. Each variation must have at least two options selected.", array('parent_id' => $process_id));
                    return null; // Skip the entire product if any variation is invalid
                }
            }

            $product_data['item_data']['item_options'] = array_slice($item_options, 0, 6); // Limit to 6 item options


            try {
                // Retrieve and upload product images
                $image_ids = $this->upload_product_images_to_square($product, $square);
                
                // If image upload was successful, add image IDs to product data
                if (!empty($image_ids)) {
                    $product_data['item_data']['image_ids'] = $image_ids;
                }
            } catch (\Exception $e) {
                // Log the error but allow the code to continue
                error_log('Image upload failed for product: ' . $product->get_name() . ' - ' . $e->getMessage());
            }

            return $product_data;
        } catch (\Exception $e) {
            // Log and handle the exception
            error_log('process_failed', __('Failed to process products: ', 'squarewoosync') . $e->getMessage());
            return null;
        }
    }

    private function upload_product_images_to_square(\WC_Product $product, $square)
    {
        $image_ids = [];

        // Get the main product image (featured image)
        $main_image_id = $product->get_image_id();
        if ($main_image_id) {
            $main_image_square_id = $this->upload_image_to_square($main_image_id, $square, true);  // Set as primary
            if ($main_image_square_id) {
                $image_ids[] = $main_image_square_id;
            }
        }

        // Get the gallery images
        $gallery_image_ids = $product->get_gallery_image_ids();
        foreach ($gallery_image_ids as $gallery_image_id) {
            $gallery_image_square_id = $this->upload_image_to_square($gallery_image_id, $square, false);  // Not primary
            if ($gallery_image_square_id) {
                $image_ids[] = $gallery_image_square_id;
            }
        }

        return $image_ids;
    }


    private function upload_image_to_square($image_id, $square, $is_primary = false)
    {
        global $wp_filesystem;
        $settings = get_option('square-woo-sync_settings', []);
        $token = $square->get_access_token(); // Fetch the valid token

        // Initialize WP_Filesystem if not already initialized
        if (empty($wp_filesystem)) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            WP_Filesystem();
        }

        // Get the file path for the image from the attachment ID
        $file_path = get_attached_file($image_id);
        $image_name = basename($file_path);

        // Check if the file exists and is accessible
        if ($wp_filesystem->exists($file_path)) {
            // Create idempotency key
            $idempotency_key = wp_generate_uuid4();

            // Prepare the request JSON data
            $request_data = json_encode([
                'idempotency_key' => $idempotency_key,
                'image' => [
                    'id' => '#TEMP_ID',            // Temporary image ID
                    'type' => 'IMAGE',
                    'image_data' => [
                        'caption' => 'Your image caption here',  // Customize your caption
                        'is_primary' => $is_primary              // Set if this is the primary image
                    ]
                ]
            ]);

            // Set the API endpoint based on environment
            $url = isset($settings['environment']) && $settings['environment'] === 'sandbox'
                ? 'https://connect.squareupsandbox.com/v2/catalog/images'
                : 'https://connect.squareup.com/v2/catalog/images';

            // Initialize cURL
            $curl = curl_init();

            // Prepare the fields for the form-data
            $post_fields = [
                'file' => new \CURLFile($file_path, mime_content_type($file_path), $image_name),  // The image file
                'request' => $request_data  // The JSON request data
            ];

            curl_setopt_array($curl, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $post_fields,  // Send the file and JSON data as multipart form-data
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer ' . esc_attr($token),  // Properly apply Bearer token
                    'Accept: application/json',
                    'Square-Version: 2024-09-19',                // Use the correct API version
                ],
            ]);

            // Execute the cURL request
            $response = curl_exec($curl);
            $error = curl_error($curl);

            // Close the cURL session
            curl_close($curl);

            // Check for any cURL errors
            if ($response === false) {
                error_log("Failed to upload image to Square: " . $error);
                return null;
            }

            // Decode the response from Square
            $response_data = json_decode($response, true);

            // Check for a successful response from Square
            if (isset($response_data['image']['id'])) {
                return $response_data['image']['id']; // Return the Square image ID
            } else {
                error_log("Failed to upload image to Square: " . json_encode($response_data));
            }
        } else {
            error_log("File does not exist: $file_path");
        }

        return null;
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
                'name' => strtolower($attr_name),
                'show_colors' => false,
                'values' => [
                    [
                        'type' => 'ITEM_OPTION_VAL',
                        'id' => $new_value_id,
                        'item_option_value_data' => [
                            'item_option_id' => $new_option_id,
                            'name' => strtolower($attr_value_slug)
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
                        'name' => strtolower($attr_value_slug)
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
};
