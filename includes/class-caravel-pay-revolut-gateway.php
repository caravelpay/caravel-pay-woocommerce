<?php
/**
 * The "Revolut" checkout choice (gateway id caravel_pay_revolut), since 1.2.6.
 *
 * @package CaravelPay
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A second checkout choice for buyers who pay with Revolut. It shares the Caravel Pay connection, payout wallet, fee
 * and currency settings of the main choice, creates the same kind of checkout, and sends the buyer to the payment page
 * opened on Revolut only. Webhooks, order statuses, notes and payouts are the same as for every Caravel Pay order.
 */
class Caravel_Pay_Revolut_Gateway extends WC_Payment_Gateway {
    public function __construct() {
        $this->id = Caravel_Pay_Orders::REVOLUT_ID;
        $this->method_title = __('Caravel Pay: Revolut', 'caravel-pay');
        $this->method_description = __('A separate checkout choice for buyers who pay with their Revolut account. The payment page opens on Revolut only. It uses your Caravel Pay connection, payout wallet and "Who pays the fees" setting, and its orders are paid out and updated like every Caravel Pay order, minus the 2% Caravel fee.', 'caravel-pay');
        $this->has_fields = false;
        $this->supports = array('products');
        $this->init_form_fields();
        $this->init_settings();
        $this->enabled = $this->get_option('enabled', 'no');
        $this->title = $this->get_option('title', self::default_title());
        $this->description = $this->get_option('description', '');
        /**
         * Filters the Revolut choice's checkout icon URL ('' for none).
         *
         * @param string $icon Icon URL from the settings.
         */
        $this->icon = (string) apply_filters('caravel_pay_revolut_icon_url', Caravel_Pay_Import::icon_url($this->get_option('icon_url', '')));
        add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
    }

    /**
     * @return string
     */
    public static function default_title() {
        return __('Revolut', 'caravel-pay');
    }

    public function init_form_fields() {
        $this->form_fields = array(
            'enabled' => array(
                'title' => __('Enable', 'caravel-pay'),
                'type' => 'checkbox',
                'label' => __('Show a separate Revolut choice at checkout', 'caravel-pay'),
                'default' => 'no',
            ),
            'title' => array(
                'title' => __('Title', 'caravel-pay'),
                'type' => 'text',
                'default' => self::default_title(),
                'description' => __('What buyers see at checkout.', 'caravel-pay'),
            ),
            'description' => array(
                'title' => __('Description', 'caravel-pay'),
                'type' => 'textarea',
                'default' => '',
                'description' => __('Optional short text under the title.', 'caravel-pay'),
            ),
            'icon_url' => array(
                'title' => __('Icon URL', 'caravel-pay'),
                'type' => 'text',
                'default' => '',
                'placeholder' => 'https://',
                'description' => __('Optional: the address of an image shown next to the title. Leave it empty for no icon.', 'caravel-pay'),
                'custom_attributes' => array('autocomplete' => 'off', 'spellcheck' => 'false'),
            ),
            'min_amount' => array(
                'title' => __('Minimum order total', 'caravel-pay'),
                'type' => 'text',
                'default' => '',
                'css' => 'width: 8em;',
                'description' => __('Optional: hide Revolut for orders below this total, in your store currency (for example 7.00). Leave it empty for no minimum.', 'caravel-pay'),
            ),
        );
    }

    /**
     * @param string $key   Field key.
     * @param mixed  $value Posted value.
     * @return string
     */
    public function validate_title_field($key, $value) {
        $value = is_string($value) ? sanitize_text_field(wp_unslash($value)) : '';
        return '' === trim($value) ? self::default_title() : $value;
    }

    /**
     * @param string $key   Field key.
     * @param mixed  $value Posted value.
     * @return string
     */
    public function validate_icon_url_field($key, $value) {
        $value = is_string($value) ? trim(wp_unslash($value)) : '';
        if ('' === $value) {
            return '';
        }
        $url = Caravel_Pay_Import::icon_url($value);
        if ('' === $url) {
            self::admin_error(__('The icon URL must be a web address starting with https:// or http://. The previous icon was kept.', 'caravel-pay'));
            return (string) $this->get_option($key, '');
        }
        return $url;
    }

    /**
     * @param string $key   Field key.
     * @param mixed  $value Posted value.
     * @return string
     */
    public function validate_min_amount_field($key, $value) {
        $value = is_string($value) ? trim(wp_unslash($value)) : '';
        if ('' === $value) {
            return '';
        }
        $minimum = Caravel_Pay_Revolut::parse_minimum($value);
        if ('' === $minimum && !preg_match('/^0+(?:[.,]0{1,2})?$/D', $value)) {
            self::admin_error(__('The minimum order total must be an amount like 7.00. The previous minimum was kept.', 'caravel-pay'));
            return (string) $this->get_option($key, '');
        }
        return $minimum;
    }

    /**
     * What buyers read under the choice: the description, plus the same fee and currency lines as the main choice.
     *
     * @return string
     */
    public function checkout_description() {
        $description = (string) $this->get_description();
        $notices = array_values(array_filter(array(Caravel_Pay_Currency::buyer_notice(null, Caravel_Pay_Currency::checkout_total()), Caravel_Pay_Fees::buyer_notice()), 'strlen'));
        if (!$notices) {
            return $description;
        }
        $notice = implode("\n\n", $notices);
        return '' === trim(wp_strip_all_tags($description)) ? $notice : $description . "\n\n" . $notice;
    }

    /**
     * Shown only when enabled, Caravel Pay is connected and active with a payout wallet, the store currency is
     * supported, the total reaches the minimum, and Revolut serves the buyer's country (see Caravel_Pay_Revolut).
     *
     * @return bool
     */
    /**
     * 1.2.12: setup is unfinished while Caravel Pay itself isn't connected (this choice can't work without it).
     *
     * @return bool
     */
    public function needs_setup() {
        return !Caravel_Pay_Gateway::setup_done();
    }

    public function is_available() {
        if ('yes' !== $this->enabled || !Caravel_Pay_Currency::supported(Caravel_Pay_Currency::store())) {
            return false;
        }
        $main = get_option('woocommerce_caravel_pay_settings', array());
        if (null === Caravel_Pay_API::address(is_array($main) && isset($main['payout_address']) ? $main['payout_address'] : '')) {
            return false;
        }
        if (!Caravel_Pay_Test::allows_checkout()) {
            return false;
        }
        if ((!Caravel_Pay_Connection::checkout_ready() && !Caravel_Pay_Test::connection_ready()) || Caravel_Pay_Connection::incompatible_fees()) {
            return false;
        }
        // 1.2.22: Caravel Pay refused an order on this address. After checkout_ready(), whose refresh can clear it.
        if (Caravel_Pay_Address::blocks_checkout()) {
            return false;
        }
        if (!Caravel_Pay_Revolut::meets_minimum($this->get_order_total())) {
            return false;
        }
        if ('available' !== Caravel_Pay_Revolut::decision(Caravel_Pay_Revolut::buyer_country($this->paying_order()))) {
            return false;
        }
        return parent::is_available();
    }

    /**
     * The order on the pay-for-order page, or null.
     *
     * @return WC_Order|null
     */
    private function paying_order() {
        if (!function_exists('is_wc_endpoint_url') || !function_exists('get_query_var') || !is_wc_endpoint_url('order-pay')) {
            return null;
        }
        $order = wc_get_order(absint(get_query_var('order-pay')));
        return $order ? $order : null;
    }

    public function payment_fields() {
        $description = $this->checkout_description();
        if ('' !== trim(wp_strip_all_tags((string) $description))) {
            echo wp_kses_post(wpautop(wptexturize($description)));
        }
    }

    /**
     * @param int $order_id Order id.
     * @return array
     */
    public function process_payment($order_id) {
        $order = wc_get_order($order_id);
        if (!$order) {
            wc_add_notice(__('This order could not be found.', 'caravel-pay'), 'error');
            return array('result' => 'failure');
        }
        $started = $order->get_meta(Caravel_Pay_Orders::META_REQUEST, true);
        if ((!is_array($started) || !$started) && !Caravel_Pay_Revolut::meets_minimum((string) $order->get_total())) {
            /* translators: %s: minimum order total */
            wc_add_notice(sprintf(__('Revolut is available for orders from %s. Please choose another payment method.', 'caravel-pay'), wp_strip_all_tags(wc_price(Caravel_Pay_Revolut::minimum(), array('currency' => $order->get_currency())))), 'error');
            return array('result' => 'failure');
        }
        $result = Caravel_Pay_Checkout::start($order_id, $this->get_return_url($order), wc_get_checkout_url());
        if (is_wp_error($result)) {
            wc_add_notice($result->get_error_message(), 'error');
            return array('result' => 'failure');
        }
        return array('result' => 'success', 'redirect' => $result['redirect']);
    }

    /**
     * Settings page: what the choice depends on, then the fields.
     */
    public function admin_options() {
        $main_url = admin_url('admin.php?page=wc-settings&tab=checkout&section=' . Caravel_Pay_Orders::GATEWAY_ID);
        echo '<h2>' . esc_html($this->get_method_title());
        if (function_exists('wc_back_link')) {
            wc_back_link(__('Return to payments', 'caravel-pay'), admin_url('admin.php?page=wc-settings&tab=checkout'));
        }
        echo '</h2>';
        echo wp_kses_post(wpautop($this->get_method_description()));
        if (!Caravel_Pay_Connection::is_connected()) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__('Caravel Pay is not connected yet. Connect it first in the Caravel Pay settings (payout wallet); the Revolut choice stays hidden until then.', 'caravel-pay')
                . ' <a href="' . esc_url($main_url) . '">' . esc_html__('Caravel Pay settings', 'caravel-pay') . '</a></p></div>';
        }
        $policy = Caravel_Pay_Revolut::policy();
        if (null === $policy) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__('Caravel Pay\'s list of the countries Revolut serves can\'t be read right now, so the Revolut choice is hidden at checkout until it can. Check again in a few minutes.', 'caravel-pay') . '</p></div>';
        } else {
            /* translators: %s: comma-separated country codes */
            echo '<p class="description">' . esc_html(sprintf(__('Shown to buyers whose billing country Revolut serves: %s. Buyers without a billing country yet see it too; the payment page checks again.', 'caravel-pay'), implode(', ', $policy['allowed']))) . '</p>';
        }
        echo '<table class="form-table">' . $this->generate_settings_html($this->get_form_fields(), false) . '</table>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WooCommerce escapes each field.
    }

    /**
     * @param string $message Message.
     */
    private static function admin_error($message) {
        if (class_exists('WC_Admin_Settings')) {
            WC_Admin_Settings::add_error($message);
        }
    }
}
