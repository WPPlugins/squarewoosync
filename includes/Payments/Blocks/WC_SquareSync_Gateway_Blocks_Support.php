<?php
namespace Pixeldev\SquareWooSync\Payments\Blocks;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

final class WC_SquareSync_Gateway_Blocks_Support extends AbstractPaymentMethodType {
    
    private $gateway;
    
    protected $name = 'squaresync'; // payment gateway id

    public function initialize() {
        // get payment gateway settings
        $this->settings = get_option("woocommerce_{$this->name}_settings", array());
        
        // you can also initialize your payment gateway here
        // $gateways = WC()->payment_gateways->payment_gateways();
        // $this->gateway  = $gateways[$this->name];
    }

    public function is_active() {
        return !empty($this->settings['enabled']) && 'yes' === $this->settings['enabled'];
    }

    public function get_payment_method_script_handles() {

        wp_register_script('square-block', SQUAREWOOSYNC_URL . '/build/blocks/checkout.js', array(
            'wc-blocks-registry',
            'wc-settings',
            'wp-element',
            'wp-html-entities',
        ), null, true);

        $total = 0;
        $currency = get_woocommerce_currency();
        $countryCode = substr(get_option('woocommerce_default_country'), 0, 2);

        if (WC()->cart) {
            $total = WC()->cart->total;
        }

        wp_localize_script('square-block', 'SquareConfig', array(
            'applicationId' => $this->settings['square_application_id'],
            'locationId' => $this->settings['square_location_id'],
            'total' => $total,
            'currency' => $currency,
            'countryCode' => $countryCode,
        ));

        return array('square-block');
    }

    public function get_payment_method_data() {
        return array(
            'title' => $this->get_setting('title'),
            'description' => $this->get_setting('description'),
            'supports' => $this->get_setting('supports'),
        );
    }

    protected function get_setting($name, $default = '') {
        return isset($this->settings[$name]) ? $this->settings[$name] : $default;
    }
}
