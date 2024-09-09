<?php
namespace Pixeldev\SquareWooSync\Payments;

use WP_Error;
use WC_Payment_Gateway;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WC_SquareSync_Gateway extends WC_Payment_Gateway {
    private $square_application_id;
    private $square_location_id;

    public function __construct() {
		$this->id = 'squaresync';
		$this->icon = ''; 
		$this->has_fields = true; 
        $this->method_title = 'Square Payments by SquareSync for Woo';
        $this->method_description = 'Accept payments online using Square. Credit card, Apple Pay and Google Pay supported';
	
		$this->supports = array('products');
	
		// Method with all the options fields
		$this->init_form_fields();
	
		// Load the settings.
		$this->init_settings();

        $this->title = $this->get_option('title');
        $this->description = $this->get_option('description');
        $this->enabled = $this->get_option('enabled');
        $this->square_application_id = $this->get_option('square_application_id');
        $this->square_location_id = $this->get_option('square_location_id');
	
		// This action hook saves the settings
		add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
	
		// Enqueue scripts
		add_action('wp_enqueue_scripts', array($this, 'enqueue_scripts'));
		
		// You can also register a webhook here
		// add_action('woocommerce_api_{webhook name}', array($this, 'webhook'));
	}

	// Define admin settings fields
	public function init_form_fields()
	{
		$settings = get_option('square-woo-sync_settings', []);
		$square_location_id = $settings['location'];

		$this->form_fields = array(
			'enabled' => array(
				'title' => 'Enable/Disable',
				'type' => 'checkbox',
				'label' => 'Enable Custom Square Gateway',
				'default' => 'yes'
			),
			'title' => array(
				'title' => 'Title',
				'type' => 'text',
				'description' => 'Title that the user sees during checkout.',
				'default' => 'Credit Card',
				'desc_tip' => true,
			),
			'description' => array(
				'title' => 'Description',
				'type' => 'textarea',
				'description' => 'Description that the user sees during checkout.',
				'default' => 'Pay securely using your credit card via Square.',
			),
			'square_application_id' => array(
				'title' => 'Square Application ID',
				'type' => 'text',
				'description' => 'Enter your Square Application ID.',
				'default' => '',
			),
			'square_location_id' => array(
				'title' => 'Square Location ID',
				'type' => 'text',
				'description' => 'Enter your Square Location ID.',
				'default' => '',
			),
		);
	}

	 // Enqueue Square payment form script
	 public function enqueue_scripts()
	 {
		 if (is_checkout() && $this->enabled === 'yes') {
			 wp_enqueue_script('square-payments-sdk', 'https://sandbox.web.squarecdn.com/v1/square.js', array(), null, true);
			 wp_enqueue_script('square-gateway', SQUAREWOOSYNC_URL . '/assets/js/square-gateway.js', array('jquery'), null, true);
 
			 // Ensure application_id and location_id are not empty
			 if (empty($this->square_application_id) || empty($this->square_location_id)) {
				 return;
			 }
 
 
			 $cart_total = WC()->cart->total;
		  
 
			 // Get store country
			 $store_country = get_option('woocommerce_default_country');
			 $country_code = substr($store_country, 0, 2);
 
			 // Localize script with WooCommerce parameters
			 $params = array(
				 'applicationId' => $this->square_application_id,
				 'locationId' => $this->square_location_id,
				 'total' => $cart_total,
				 'currency' => get_woocommerce_currency(),
				 'countryCode' => $country_code
			 );
			 wp_localize_script('square-gateway', 'SquareConfig', $params);
		 }
	 }
 
	 // Add payment fields
	 public function payment_fields()
	 {
 ?>
		 <form id="payment-form">
			 <div id="google-pay-button"></div>
			 <div id="card-container"></div>
		 </form>
		 <div id="payment-status-container"></div>
 <?php
	 }
 
	 // Validate fields
	 public function validate_fields()
	 {
		 if (empty($_POST['square_card_nonce'])) {
			 wc_add_notice('Card details are required.', 'error');
			 return false;
		 }
		 return true;
	 }
 
	 // Process the payment
	 public function process_payment($order_id)
	 {
		 $order = wc_get_order($order_id);
 
		 // Perform Square API request
		 $response = $this->capture_payment($order);
		 if (is_wp_error($response)) {
			 wc_add_notice('Payment error: ' . $response->get_error_message(), 'error');
			 return array(
				 'result' => 'fail',
				 'redirect' => '',
			 );
		 }
 
		 // Payment successful
		 $order->payment_complete();
		 $order->add_order_note('Payment successfully processed by Square.');
		 WC()->cart->empty_cart();
		 return array(
			 'result' => 'success',
			 'redirect' => $this->get_return_url($order),
		 );
	 }
 
	 // Capture payment using Square API
	 private function capture_payment($order)
	 {
		 $square_application_id = $this->square_application_id;
		 $square_location_id = $this->square_location_id;
 
		 // Set up Square API request
		 $url = 'https://connect.squareupsandbox.com/v2/payments';
		 $headers = array(
			 'Authorization: Bearer ' . $square_application_id,
			 'Content-Type: application/json',
		 );
 
		 $body = array(
			 'source_id' => sanitize_text_field($_POST['square_card_nonce']),
			 'amount_money' => array(
				 'amount' => $order->get_total() * 100, // Square expects amount in cents
				 'currency' => get_woocommerce_currency(),
			 ),
			 'idempotency_key' => uniqid(),
			 'location_id' => $square_location_id,
		 );
 
		 $response = wp_remote_post($url, array(
			 'method' => 'POST',
			 'headers' => $headers,
			 'body' => json_encode($body),
		 ));
 
		 if (is_wp_error($response)) {
			 return new WP_Error('payment_error', $response->get_error_message());
		 }
 
		 $response_body = json_decode(wp_remote_retrieve_body($response), true);
 
		 if (isset($response_body['errors'])) {
			 return new WP_Error('payment_error', $response_body['errors'][0]['detail']);
		 }
 
		 return (object) array('is_success' => true);
	 }
}
