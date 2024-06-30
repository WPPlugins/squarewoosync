<?php

namespace Pixeldev\SquareWooSync\Woo;

use Pixeldev\SquareWooSync\Logger\Logger;
use Pixeldev\SquareWooSync\Square\SquareHelper;
use Pixeldev\SquareWooSync\Woo\WooImport;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Class to handle WooCommerce product interactions.
 */
class SyncProduct
{

    /**
     * Constructor.
     */
    public function __construct()
    {
        add_action('init', array($this, 'init_woo_product'));
    }

    /**
     * Initialize WooCommerce Product hooks.
     */
    public function init_woo_product()
    {
        if (class_exists('WooCommerce')) {
            add_action('add_meta_boxes', array($this, 'add_sync_meta_box'));
            add_action('admin_post_sync_to_square', array($this, 'handle_sync_to_square'));
            add_action('admin_post_export_to_square', array($this, 'handle_export_to_square'));
            add_action('admin_footer', array($this, 'add_ajax_script'));
            add_action('wp_ajax_sync_to_square', array($this, 'handle_ajax_sync_to_square'));
            add_action('wp_ajax_export_to_square', array($this, 'handle_ajax_export_to_square'));
        }
    }

    /**
     * Adds a meta box for syncing with Square.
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
    }

    /**
     * Adds JavaScript for AJAX synchronization.
     */
    public function add_ajax_script()
    {
        $screen = get_current_screen();
        if ('product' !== $screen->id) {
            return;
        }

        $js_file_url =  plugins_url('', SQUAREWOOSYNC_FILE) . '/assets/js/sync-metabox.js';

        wp_enqueue_script('sws-custom-script', $js_file_url, array('jquery'), '1.0', true);
        wp_localize_script('sws-custom-script', 'swsAjax', array(
            'ajaxurl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce('sws_ajax_nonce'),
        ));
    }

    /**
     * AJAX handler for exporting products to Square.
     */
    public function handle_ajax_export_to_square()
    {
        check_ajax_referer('sws_ajax_nonce', 'nonce');

        $product_id = intval($_POST['product_id']);
        $product = wc_get_product($product_id);

        if ($product_id && $product) {
            $exporter = new WooImport();

            $result = $exporter->import_products([$product]);
            $invResult = $exporter->update_square_inventory_counts([$product]);


            if (is_array($result) && isset($result[0]) && is_array($result[0]) && isset($result[0]['success']) && $result[0]['success'] === true) {
                wp_send_json_success(array('message' => 'Successfully exported and linked product to Square.'));
            } else {
                wp_send_json_error(array('message' => json_encode($result)));
            }
        } else {
            wp_send_json_error(array('message' => 'Invalid product ID.'));
        }
    }


    /**
     * AJAX handler for syncing products to Square.
     */
    public function handle_ajax_sync_to_square()
    {
        check_ajax_referer('sws_ajax_nonce', 'nonce');

        $logger = new Logger();

        $product_id = intval($_POST['product_id']);


        // $square_product_id = get_post_meta($product_id, 'square_product_id', true);

        // if ($square_product_id) {
        //     $logger->log('info', 'Initiating product sync to Square', array('product_id' => $product_id));
        // }


        if ($product_id) {

            $product = wc_get_product($product_id);
            $data_to_import = array(
                'stock' => true,
                'title' => true,
                'description' => true,
                'price' => true,
                'sku' => true,
            );



            $result = $this->on_product_update($product_id, $data_to_import);

            if ($result && $this->is_sync_successful($result)) {
                $logger->log('success', 'Successfully synced: ' .  $product->get_title() . ' to Square', array('product_id' => $product_id));
                wp_send_json_success(array('message' => 'Product synced successfully with Square.'));
            } else {

                // $logger->log('error', 'Failed to sync product: ' . $product->get_title(), array(
                //     'error_message' => $result['error'],
                //     'product_id' => $product_id
                // ));
                wp_send_json_error(array('message' => $result['error']));
            }
        } else {
            // $logger->log('error', 'Failed to sync product, invalid product ID', array(
            //     'error_message' => 'No product ID found',
            //     'product_id' => null
            // ));
            wp_send_json_error(array('message' => 'Invalid product ID.'));
        }
    }

    /**
     * Check if sync result is successful.
     * 
     * @param array $result The result array.
     * 
     * @return bool
     */
    private function is_sync_successful($result)
    {
        return (isset($result['inventoryUpdateStatus']['success']) && $result['inventoryUpdateStatus']['success'] === true) ||
            (isset($result['productUpdateStatus']['success']) && $result['productUpdateStatus']['success'] === true);
    }


    /**
     * Renders the HTML for the meta box.
     * 
     * @param WP_Post $post The post object.
     */
    public function sync_meta_box_html($post)
    {
        $product = wc_get_product($post->ID);

        // Check if the product is a variable product
        if ($product && $product->is_type('variable')) {
            echo '<p>Variations are supported in the pro version of the plugin, visit <a href="https://squaresyncforwoo.com" target="_blank">squaresyncforwoo.com</a> to learn more.</p>';
        } else {
            $square_product_id = get_post_meta($post->ID, 'square_product_id', true);

            if (!empty($square_product_id)) {
                echo '<p>Sync this product to Square</p>';
                echo '<button id="sync_to_square_button" class="update-button button button-primary button-large" data-product-id="' . esc_attr($post->ID) . '">Sync to Square</button>';
                echo '<p class="sws-notice">Update the product and then run the above sync. For a full tutorial, please read the documentation.</p>';
            } else {
                echo '<p>No Square product ID found. Unable to sync to square. Only products imported from square can be synced.</p>';
                echo '<button id="export_to_square_button" class="update-button button button-primary button-large" data-product-id="' . esc_attr($post->ID) . '">Export to Square</button>';
            }
        }
    }

    /**
     * Handles the product update process.
     * 
     * @param int $product_id The product ID.
     * @return mixed
     */
    public function on_product_update($product_id, $data_to_import)
    {


        $settings = get_option('square-woo-sync_settings', []);

        if (empty($settings['wooAuto'])) {
            return null;
        }

        $product = wc_get_product($product_id);


        if (!$product instanceof \WC_Product) {
            return null; // Optionally log this error.
        }

        $square_product_id = get_post_meta($product_id, 'square_product_id', true);
        $woo_data = $this->get_woo_product_data($product, $square_product_id);
        if ($square_product_id && !empty($woo_data)) {
            return $this->update_square_product($square_product_id, $woo_data, $data_to_import);
        }
    }

    /**
     * Retrieves WooCommerce product data.
     * 
     * @param \WC_Product $product          WooCommerce product object.
     * @param string      $square_product_id Square product ID.
     * @return array
     */
    public function get_woo_product_data(\WC_Product $product, $square_product_id)
    {
        $woo_data = [
            'name'        => $product->get_name(),
            'description' => $product->get_description(),
            'variations'  => []
        ];

        if ($product->is_type('variable')) {
            foreach ($product->get_children() as $variation_id) {
                $variation = wc_get_product($variation_id);
                if (!$variation) {
                    continue;
                }

                $variation_product_id = get_post_meta($variation->get_id(), 'square_product_id', true);
                $woo_data['variations'][] = $this->format_variation_data($variation, $variation_product_id);
            }
        } else {
            $woo_data['variations'][] = $this->format_variation_data($product, $square_product_id);
        }

        return $woo_data;
    }

    /**
     * Formats variation data for synchronization.
     * 
     * @param \WC_Product $product          WooCommerce product object.
     * @param string      $square_product_id Square product ID.
     * @return array
     */
    private function format_variation_data(\WC_Product $product, $square_product_id)
    {
        return [
            'price'     => $product->get_price(),
            'sku'       => $product->get_sku(),
            'stock'     => $product->get_stock_quantity(),
            'square_id' => $square_product_id,
        ];
    }

    /**
     * Updates the Square product with WooCommerce data.
     * 
     * @param string $square_product_id Square product ID.
     * @param array  $woo_data          WooCommerce product data.
     * @return mixed
     */
    public function update_square_product($square_product_id, $woo_data, $data_to_import)
    {
        $square_helper = new SquareHelper();
        $square_product_data = $square_helper->get_square_item_details($square_product_id);

        if (isset($square_product_data['object']) && isset($square_product_data['object']['type'])) {
            // Check if it's an ITEM or ITEM_VARIATION and proceed accordingly
            if ($square_product_data['object']['type'] === 'ITEM') {
                if (count($woo_data['variations']) === 1 && isset($square_product_data['object']['item_data']['variations'][0]['id'])) {
                    $woo_data['variations'][0]['square_id'] = $square_product_data['object']['item_data']['variations'][0]['id'];
                }
            } elseif ($square_product_data['object']['type'] === 'ITEM_VARIATION' && isset($square_product_data['object']['item_variation_data']['id'])) {
                // Assuming the structure to access the ID for an ITEM_VARIATION is correct
                // Adjust based on actual structure if needed
                if (count($woo_data['variations']) === 1) {
                    $woo_data['variations'][0]['square_id'] = $square_product_data['object']['item_variation_data']['id'];
                }
            }

            $updated_response = $square_helper->update_square_product($woo_data, $square_product_data['object'], $data_to_import);
            return $updated_response;
        } else {
            return $square_product_data; // Return the original data if 'object' or 'type' key is not set
        }
    }

    public function export_to_square($new_status, $old_status, $post)
    {
        // Ensure WooCommerce is loaded
        if (!class_exists('WooCommerce')) {
            error_log('WooCommerce not loaded.');
            return;
        }

        // Check if the post type is 'product' and the new status is 'publish'
        if ($post->post_type === 'product' && $new_status === 'publish') {
            // Get the post's published date
            $published_date = get_the_date('Y-m-d', $post);

            // Get the current date
            $current_date = current_time('Y-m-d');

            // If the post has not been previously published (published date is current date)
            if ($published_date == $current_date) {

                // Get current settings to check if auto-create is enabled
                $current_settings = get_option('square-woo-sync_settings', []);
                if (empty($current_settings) || empty($current_settings['wooAuto']['autoCreateProduct']) || !$current_settings['wooAuto']['autoCreateProduct']) {
                    return;
                }

                // Fetch the product
                $product_id = $post->ID;
                $product = wc_get_product($product_id);
                $square_product_id = get_post_meta($product_id, 'square_product_id', true);

                if (!$product || $square_product_id) {
                    return;
                }

                // Assuming WooImport is a class responsible for handling the export
                $exporter = new WooImport(); // Ensure this class is defined or included

                // Export the product
                $result = $exporter->import_products([$product]);
                $inventoryResult = $exporter->update_square_inventory_counts([$product]);

                // Handle the export result
                if (is_wp_error($result)) {
                    error_log('Error exporting product to Square');
                } else {
                    $logger = new Logger(); // Ensure this Logger class is defined
                    $uniqueProcessId = wp_generate_uuid4();
                    $logger->log('success', 'Product exported and linked to Square: ' . $product->get_name(), array('process_id' => $uniqueProcessId));

                    set_transient('square_sync_success', 'Product "' . $product->get_name() . '" was successfully created in Square and linked for automatic syncing (if enabled).', 30);
                }
            }
        }
    }
}

// Display the WooCommerce notice
add_action('admin_notices', function () {
    if ($message = get_transient('square_sync_success')) {
        echo '<div class="notice notice-success is-dismissible">';
        echo '<p>' . $message . '</p>';
        echo '</div>';
        delete_transient('square_sync_success');
    }
});
