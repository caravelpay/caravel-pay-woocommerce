<?php
/**
 * Store setup and payment checks for shop managers.
 *
 * @package CaravelPay
 */
if (!defined('ABSPATH')) {
    exit;
}

final class Caravel_Pay_Diagnostics {
    const ACTION = 'caravel_pay_diagnose';

    /** Explain the saved gateway settings. Do not refresh, reconnect or change them here. */
    public static function blockers() {
        $settings = get_option('woocommerce_caravel_pay_settings', array());
        $state = Caravel_Pay_Connection::state();
        $messages = array();
        if (!isset($settings['enabled']) || 'yes' !== $settings['enabled']) {
            $messages[] = __('Enable Caravel Pay below and save your changes.', 'caravel-pay');
        }
        if (!Caravel_Pay_Currency::supported(Caravel_Pay_Currency::store())) {
            $messages[] = __('Choose a supported store currency in WooCommerce settings.', 'caravel-pay');
        }
        $wallet = Caravel_Pay_API::address(isset($settings['payout_address']) ? $settings['payout_address'] : '');
        $connected = Caravel_Pay_Connection::is_connected();
        if (null === $wallet) {
            $messages[] = __('Enter a valid payout wallet and save your changes.', 'caravel-pay');
        } elseif ($connected && 0 !== strcasecmp($wallet, !empty($state['payout_address']) ? $state['payout_address'] : Caravel_Pay_Connection::connected_wallet())) {
            $messages[] = __('The saved wallet differs from the connected wallet. Check the payout address before accepting orders.', 'caravel-pay');
        }
        if ('https' !== wp_parse_url(home_url(), PHP_URL_SCHEME)) {
            $messages[] = __('Use an HTTPS store address so Caravel Pay can reach your webhook.', 'caravel-pay');
        }
        if (!$connected || '' === Caravel_Pay_API::base() || empty($state['status']) || !in_array($state['status'], Caravel_Pay_Connection::STATUSES, true)) {
            $messages[] = __('Check the connection details above and reconnect after fixing any errors.', 'caravel-pay');
        } elseif ('active' !== $state['status']) {
            $messages[] = __('The connection is paused or awaiting review. Only test payments are available.', 'caravel-pay');
        } elseif (!empty($state['error'])) {
            $messages[] = __('Could not confirm the latest connection status. Run the checks again.', 'caravel-pay');
        }
        if (Caravel_Pay_Address::shop_refused()) {
            $messages[] = Caravel_Pay_Address::changed_text();
        }
        foreach (Caravel_Pay_Address::others_refused() as $origin) {
            $messages[] = Caravel_Pay_Address::other_text($origin);
        }
        if (Caravel_Pay_Connection::incompatible_fees()) {
            $messages[] = __('Checkout is hidden because this partner store cannot use Buyer pays everything. Choose Seller or Split and save.', 'caravel-pay');
        }
        if (Caravel_Pay_Test::enabled()) {
            $messages[] = __('Test mode hides Caravel Pay from shoppers. Turn it off and save after testing.', 'caravel-pay');
        }
        return $messages;
    }

    /** Test the real callback from this site with a signed, ignored site check. Never send order details. */
    public static function probe() {
        if (!Caravel_Pay_Connection::is_connected()) {
            return 'offline';
        }
        $url = Caravel_Pay_Checkout::callback_url();
        $parts = wp_parse_url($url);
        if (!is_array($parts) || empty($parts['host']) || empty($parts['scheme']) || 'https' !== $parts['scheme']
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || strtolower($parts['host']) !== strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST))
            || (int) ($parts['port'] ?? 443) !== (int) (wp_parse_url(home_url(), PHP_URL_PORT) ?: 443)) {
            return 'address';
        }
        $path = ($parts['path'] ?? '/') . (empty($parts['query']) ? '' : '?' . $parts['query']);
        $id = 'evt_' . bin2hex(random_bytes(16));
        $body = wp_json_encode(array(
            'id' => $id, 'type' => Caravel_Pay_REST::SITE_CHECK, 'created' => gmdate('c'),
            'data' => array('id' => 'chk_sitecheck_' . bin2hex(random_bytes(16)), 'object' => 'site_check'),
        ));
        $stamp = (string) time();
        $response = wp_safe_remote_post($url, array(
            'timeout' => 6, 'redirection' => 0, 'sslverify' => true, 'limit_response_size' => 4096,
            'headers' => array(
                'Content-Type' => 'application/json',
                'Caravel-Merchant' => Caravel_Pay_Connection::merchant_id(),
                'Caravel-Event' => $id,
                'Caravel-Timestamp' => $stamp,
                'Caravel-Signature' => Caravel_Pay_API::signature(Caravel_Pay_Connection::secret(), $stamp, 'POST', $path, $body),
            ),
            'body' => $body,
        ));
        if (is_wp_error($response)) {
            return 'network';
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        $reply = json_decode(wp_remote_retrieve_body($response), true);
        if (401 === $status) {
            return 'auth';
        }
        return 200 === $status && true === ($reply['received'] ?? null) && true === ($reply['ignored'] ?? null) ? 'ok' : 'blocked';
    }

    private static function receipt_key() {
        return 'caravel_pay_test_hook_' . md5(Caravel_Pay_Connection::merchant_id() . '|' . Caravel_Pay_Checkout::callback_url());
    }

    /** Only the authenticated REST handler calls this after a test order was verified and saved. */
    public static function record_test_receipt($merchant) {
        if ('' !== $merchant && $merchant === Caravel_Pay_Connection::merchant_id()) {
            set_transient(self::receipt_key(), time(), 604800);
        }
    }

    public static function last_test_receipt() {
        $at = get_transient(self::receipt_key());
        return is_int($at) && $at <= time() && $at >= time() - 604800 ? $at : 0;
    }

    private static function cache_key() {
        return 'caravel_pay_check_' . get_current_user_id() . '_' . md5(Caravel_Pay_Connection::merchant_id() . Caravel_Pay_Checkout::callback_url());
    }

    public static function handle() {
        $method = isset($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
        if (!current_user_can('manage_woocommerce') || 'POST' !== $method) {
            wp_die(esc_html__('Only a shop manager can run these checks.', 'caravel-pay'), '', array('response' => 403));
        }
        check_admin_referer(self::ACTION);
        // The settings page refreshes GET /v1/merchant on return. No settings from the checkout form are submitted.
        set_transient(self::cache_key(), self::probe(), 120);
        wp_safe_redirect(admin_url('admin.php?page=wc-settings&tab=checkout&section=caravel_pay#caravel-pay-checks'));
        exit;
    }

    /** Outside the WooCommerce settings form, so running checks cannot save an unfinished edit. */
    public static function form() {
        echo '<form method="post" id="caravel-pay-diagnose" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="caravel_pay_diagnose">';
        wp_nonce_field(self::ACTION);
        echo '</form>';
    }

    public static function render() {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }
        $messages = self::blockers();
        $result = get_transient(self::cache_key());
        $receipt = self::last_test_receipt();
        $answers = array(
            'ok' => __('This store accepted a signed test webhook from its own server. External delivery still needs a test order.', 'caravel-pay'),
            'offline' => __('Connect the store before testing the webhook.', 'caravel-pay'),
            'address' => __('Check that the webhook uses the same HTTPS host and port as the store.', 'caravel-pay'),
            'network' => __('The store could not reach itself. Check DNS, TLS and loopback access with your host.', 'caravel-pay'),
            'auth' => __('The webhook rejected its signature. Check the site clock and whether the server forwards Caravel headers.', 'caravel-pay'),
            'blocked' => __('Unexpected webhook response. Check permalinks, redirects and firewall access to the WordPress REST API.', 'caravel-pay'),
        );
        add_action('admin_footer', array(__CLASS__, 'form'));
        echo '<div id="caravel-pay-checks" class="caravel-pay-diagnostics"><h3>' . esc_html__('Checkout checks', 'caravel-pay') . '</h3>';
        if (!$messages) {
            echo '<p>' . esc_html__('Saved settings allow live checkout. If the option is missing, check WooCommerce payment restrictions and clear the checkout cache.', 'caravel-pay') . '</p>';
        } else {
            echo '<ul>';
            foreach ($messages as $message) {
                echo '<li>' . esc_html($message) . '</li>';
            }
            echo '</ul>';
        }
        if (Caravel_Pay_Connection::is_connected() && '' !== Caravel_Pay_Address::connected()) {
            echo '<p><strong>' . esc_html__('Shop address', 'caravel-pay') . '</strong><br>' . esc_html(Caravel_Pay_Address::check_text()) . '</p>';
        }
        echo '<p><strong>' . esc_html__('Test order delivery', 'caravel-pay') . '</strong><br>';
        if ($receipt) {
            /* translators: %s: date and time in UTC. */
            echo esc_html(sprintf(__('This store received and verified a test order update on %s UTC.', 'caravel-pay'), gmdate('Y-m-d H:i:s', $receipt)));
        } else {
            echo esc_html__('No verified test order update in the last seven days. In Test mode, place an order, choose Pay in full, then reload this page. No money moves.', 'caravel-pay');
        }
        echo '</p>';
        if (is_string($result) && isset($answers[$result])) {
            echo '<p role="status"><strong>' . esc_html($answers[$result]) . '</strong></p>';
        }
        echo '<p><button type="submit" form="caravel-pay-diagnose" class="button">' . esc_html__('Check connection and local webhook', 'caravel-pay') . '</button> ';
        $settings = get_option('woocommerce_caravel_pay_settings', array());
        if (!Caravel_Pay_Connection::incompatible_fees() && 'yes' === ($settings['enabled'] ?? '') && null !== Caravel_Pay_API::address($settings['payout_address'] ?? '')
            && Caravel_Pay_Currency::supported(Caravel_Pay_Currency::store()) && Caravel_Pay_Test::connection_ready()
            && Caravel_Pay_Test::visible() && function_exists('wc_get_checkout_url')) {
            echo '<a class="button" href="' . esc_url(wc_get_checkout_url()) . '">' . esc_html__('Open test checkout', 'caravel-pay') . '</a>';
        } else {
            echo '<a href="' . esc_url(Caravel_Pay_Onboarding::GUIDE_URL) . '">' . esc_html__('How to place a test order', 'caravel-pay') . '</a>';
        }
        echo '</p><p class="description">' . esc_html__('Save edits first. This local check sends a signed message from the store to itself. Only a test order checks delivery from Caravel Pay.', 'caravel-pay') . '</p></div>';
    }

    /** Read only the saved checkout of the selected order. No user-supplied merchant, endpoint or checkout ID. */
    public static function delivery() {
        $id = isset($_POST['order']) && is_string($_POST['order']) ? absint($_POST['order']) : 0;
        if (!$id || !current_user_can('manage_woocommerce') || !current_user_can('edit_shop_order', $id)) {
            wp_send_json_error(null, 403);
        }
        check_ajax_referer('caravel_pay_delivery_' . $id, 'nonce');
        $order = wc_get_order($id);
        if (!$order || !Caravel_Pay_Orders::is_gateway($order->get_payment_method()) || Caravel_Pay_Test::is_test_order($order)) {
            wp_send_json_error(null, 404);
        }
        $checkout = $order->get_meta(Caravel_Pay_Orders::META_CHECKOUT, true);
        if (!is_string($checkout) || !preg_match(Caravel_Pay_API::CHECKOUT_ID, $checkout)) {
            wp_send_json_error(null, 404);
        }
        $merchant = Caravel_Pay_Orders::checkout_merchant($order, $checkout);
        $reply = Caravel_Pay_API::signed('GET', '/v1/checkouts/' . rawurlencode($checkout), null, 6, $merchant);
        $hook = is_array($reply) && ($reply['id'] ?? '') === $checkout && empty($reply['test']) ? ($reply['webhook'] ?? null) : null;
        $states = array(
            'delivered' => __('The store accepted the latest webhook. Check the order notes for the payment result.', 'caravel-pay'),
            'retrying' => __('Delivery failed. Caravel Pay will try again. Check access to the webhook.', 'caravel-pay'),
            'given_up' => __('Delivery failed and retries have ended. Check your webhook and contact support.', 'caravel-pay'),
            'not_sent' => __('No delivery attempt yet.', 'caravel-pay'),
        );
        if (!is_array($hook) || !isset($hook['state']) || !is_string($hook['state']) || !isset($states[$hook['state']])) {
            wp_send_json_error(null, 502);
        }
        $detail = array();
        if (isset($hook['event']) && is_string($hook['event']) && preg_match('/^checkout\.[a-z_]{1,32}$/D', $hook['event'])) {
            $detail[] = $hook['event'];
        }
        $result = $hook['last_result'] ?? '';
        if (is_string($result) && preg_match('/^(http_[1-5][0-9]{2}|timeout|dns|private_address_refused|url_refused|tls|connection_refused|connection_failed|response_too_large|other)$/D', $result)) {
            $detail[] = strtoupper(str_replace('_', ' ', $result));
        }
        $stamp = $hook['last_attempt_at'] ?? '';
        if (is_string($stamp) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?Z$/D', $stamp)) {
            $detail[] = substr($stamp, 0, 10) . ' ' . substr($stamp, 11, 8) . ' UTC';
        }
        wp_send_json_success(trim($states[$hook['state']] . ' ' . implode(' · ', $detail)));
    }

    private static function delivery_button($order) {
        $id = $order->get_id();
        $checkout = $order->get_meta(Caravel_Pay_Orders::META_CHECKOUT, true);
        if (!is_string($checkout) || !preg_match(Caravel_Pay_API::CHECKOUT_ID, $checkout) || !current_user_can('edit_shop_order', $id)) {
            return;
        }
        wp_enqueue_script('caravel-pay-delivery', plugins_url('assets/delivery.js', CARAVEL_PAY_FILE), array(), CARAVEL_PAY_VERSION, true);
        echo '<p class="form-field form-field-wide"><button type="button" class="button caravel-pay-delivery" data-order="' . esc_attr($id)
            . '" data-nonce="' . esc_attr(wp_create_nonce('caravel_pay_delivery_' . $id)) . '" data-error="'
            . esc_attr(__('Delivery details unavailable. Check your connection and try again.', 'caravel-pay')) . '">'
            . esc_html__('Check latest webhook delivery', 'caravel-pay') . '</button><br><span role="status"></span></p>';
    }

    /** Last recorded status, never a new payment decision. */
    public static function order_help($order) {
        if (!current_user_can('manage_woocommerce') || !is_object($order) || !Caravel_Pay_Orders::is_gateway($order->get_payment_method()) || Caravel_Pay_Test::is_test_order($order)) {
            return;
        }
        self::delivery_button($order);
        if ($order->is_paid()) {
            return;
        }
        $tips = array(
            'new' => __('Checkout created. No status update has arrived yet. If the buyer reports payment, check webhook delivery before retrying.', 'caravel-pay'),
            'awaiting_payment' => __('Waiting for payment. If the buyer already paid, ask for a receipt or transaction ID before suggesting another attempt.', 'caravel-pay'),
            'confirming' => __('Payment is confirming. Wait for the next update before fulfilling the order.', 'caravel-pay'),
            'expired' => __('Checkout expired. If the buyer reports a payment, check the receipt with support before asking them to pay again.', 'caravel-pay'),
            'underpaid' => __('Less than the order total arrived. Review the amount and payout in the order notes.', 'caravel-pay'),
            'review' => __('Payment is under review. Check order notes and wait for confirmation before fulfilling.', 'caravel-pay'),
            'paid' => __('Caravel recorded payment. Review the order notes before changing its WooCommerce status.', 'caravel-pay'),
        );
        $status = $order->get_meta(Caravel_Pay_Orders::META_STATUS, true);
        if ('' === $status && $order->get_meta(Caravel_Pay_Orders::META_CHECKOUT, true)) {
            $status = 'new';
        }
        if (is_string($status) && isset($tips[$status])) {
            echo '<p class="form-field form-field-wide"><strong>' . esc_html__('Caravel Pay · last update', 'caravel-pay') . '</strong><br>' . esc_html($tips[$status]) . '</p>';
        }
    }
}
