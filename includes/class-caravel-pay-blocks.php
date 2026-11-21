<?php
/**
 * WooCommerce Blocks checkout integration.
 *
 * @package CaravelPay
 */

if (!defined('ABSPATH')) {
    exit;
}

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Registers Caravel Pay with the Checkout block. Payment itself runs through the gateway's
 * process_payment(), the same path as classic checkout.
 */
class Caravel_Pay_Blocks extends AbstractPaymentMethodType {
    /** @var string */
    protected $name = 'caravel_pay';

    public function initialize() {
        $settings = get_option('woocommerce_' . $this->name . '_settings', array());
        $this->settings = is_array($settings) ? $settings : array();
    }

    /**
     * @return string
     */
    protected function default_title() {
        return Caravel_Pay_Gateway::default_title();
    }

    /**
     * @return WC_Payment_Gateway|null
     */
    private function gateway() {
        $gateways = WC()->payment_gateways()->payment_gateways();
        return isset($gateways[$this->name]) ? $gateways[$this->name] : null;
    }

    /**
     * @return bool
     */
    public function is_active() {
        $gateway = $this->gateway();
        return $gateway && $gateway->is_available();
    }

    /**
     * @return string[]
     */
    public function get_payment_method_script_handles() {
        wp_register_script(
            'caravel-pay-blocks',
            plugins_url('assets/blocks.js', CARAVEL_PAY_FILE),
            array('wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities'),
            CARAVEL_PAY_VERSION,
            true
        );
        return array('caravel-pay-blocks');
    }

    /**
     * @return array
     */
    public function get_payment_method_data() {
        $gateway = $this->gateway();
        return array(
            'title' => $gateway ? $gateway->get_title() : $this->default_title(),
            'description' => $gateway ? $gateway->checkout_description() : '',
            'icon_url' => $gateway ? (string) $gateway->icon : '',
            // Since 1.2.7: the checkout logos (the Revolut choice has none and keeps its icon).
            'logos' => $gateway instanceof Caravel_Pay_Gateway ? array_map(function ($tile) {
                return array('src' => $tile['src'], 'alt' => $tile['alt']);
            }, $gateway->checkout_logos()) : array(),
            'supports' => array('products'),
        );
    }
}

/**
 * The Revolut choice (since 1.2.6): the same script, its own data (caravel_pay_revolut_data).
 */
final class Caravel_Pay_Revolut_Blocks extends Caravel_Pay_Blocks {
    /** @var string */
    protected $name = 'caravel_pay_revolut';

    /**
     * @return string
     */
    protected function default_title() {
        return Caravel_Pay_Revolut_Gateway::default_title();
    }
}
