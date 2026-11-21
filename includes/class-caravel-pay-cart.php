<?php
/**
 * Buyer cart handling around the hosted checkout.
 *
 * @package CaravelPay
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Keeps the buyer's cart while they are on the hosted checkout, clears only the originating
 * buyer's cart once the order is paid (the webhook runs in another session), and never lets an
 * order with an issued Caravel Pay checkout be resumed under another payment method.
 */
final class Caravel_Pay_Cart {
    /** Existing order being paid in this request (classic pay action or Store API checkout/{id}). */
    private static $paying_order_id = 0;

    /**
     * Remember the buyer's session on the order before redirecting.
     *
     * @param WC_Order $order Order.
     */
    public static function remember($order) {
        if (!is_object($order) || !Caravel_Pay_Orders::is_gateway($order->get_payment_method()) || !function_exists('WC') || !WC()->session) {
            return;
        }
        $session_id = WC()->session->get_customer_id();
        if ($session_id && !$order->get_meta(Caravel_Pay_Orders::META_SESSION, true)) {
            $order->update_meta_data(Caravel_Pay_Orders::META_SESSION, (string) $session_id);
        }
    }

    /**
     * The method an order's issued payment is bound to once a checkout request was saved (caravel_pay, or
     * caravel_pay_revolut for the Revolut choice), else null.
     *
     * @param WC_Order|false $order Order.
     * @return string|null
     */
    public static function issued_binding($order) {
        if (!is_object($order) || !method_exists($order, 'get_meta')) {
            return null;
        }
        $request = $order->get_meta(Caravel_Pay_Orders::META_REQUEST, true);
        return is_array($request) && !empty($request) ? Caravel_Pay_Orders::request_gateway($order) : null;
    }

    /**
     * @param WC_Order|false $order  Order.
     * @param string         $method Chosen method.
     * @return bool
     */
    public static function bound_elsewhere($order, $method) {
        $binding = self::issued_binding($order);
        return null !== $binding && (string) $method !== $binding;
    }

    /**
     * Classic checkout: choosing another method for a cart whose pending order already has a Caravel Pay
     * checkout starts a fresh order; the old one keeps its checkout and still completes if it is paid.
     */
    public static function release_classic() {
        if (!function_exists('WC') || !WC()->session) {
            return;
        }
        $raw = isset($_POST['payment_method']) ? wp_unslash($_POST['payment_method']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- WC_Checkout verifies the nonce; sanitized below.
        $method = is_string($raw) ? wc_clean($raw) : '';
        $order_id = absint(WC()->session->get('order_awaiting_payment'));
        if ($order_id && self::bound_elsewhere(wc_get_order($order_id), $method)) {
            WC()->session->set('order_awaiting_payment', null);
        }
    }

    /**
     * Blocks/Store API counterpart, before the draft order is reused.
     *
     * @param mixed $customer Customer.
     * @param mixed $request  Store API request.
     */
    public static function release_blocks($customer = null, $request = null) {
        if (!function_exists('WC') || !WC()->session || !is_object($request) || !($request instanceof ArrayAccess)) {
            return;
        }
        $raw = isset($request['payment_method']) ? $request['payment_method'] : '';
        $method = is_string($raw) ? wc_clean(wp_unslash($raw)) : '';
        $order_id = absint(WC()->session->get('store_api_draft_order', 0));
        if ($order_id && self::bound_elsewhere(wc_get_order($order_id), $method)) {
            WC()->session->set('store_api_draft_order', null);
        }
    }

    /**
     * @param WC_Order|null $order Order being paid.
     */
    public static function remember_pay_action($order = null) {
        self::$paying_order_id = is_object($order) && method_exists($order, 'get_id') ? (int) $order->get_id() : 0;
    }

    /**
     * @param mixed $response Response.
     * @param mixed $handler  Handler.
     * @param mixed $request  Request.
     * @return mixed
     */
    public static function remember_store_api_order($response, $handler = null, $request = null) {
        if (is_object($request) && method_exists($request, 'get_route') && method_exists($request, 'get_method') && 'POST' === $request->get_method()
            && preg_match('#^/wc/store(?:/v1)?/checkout/([0-9]+)$#D', (string) $request->get_route(), $match)) {
            self::$paying_order_id = (int) $match[1];
        }
        return $response;
    }

    /**
     * Paying an existing order that already has a Caravel Pay checkout offers only the Caravel Pay choice that
     * started it, so its checkout and webhooks stay bound to the order's payment method.
     *
     * @param array $gateways Available gateways.
     * @return array
     */
    public static function pin_existing_order($gateways) {
        if (!is_array($gateways)) {
            return $gateways;
        }
        $order_id = self::$paying_order_id;
        if (!$order_id && function_exists('is_wc_endpoint_url') && function_exists('get_query_var') && is_wc_endpoint_url('order-pay')) {
            $order_id = absint(get_query_var('order-pay'));
        }
        if (!$order_id || !function_exists('wc_get_order')) {
            return $gateways;
        }
        $binding = self::issued_binding(wc_get_order($order_id));
        if (null === $binding) {
            return $gateways;
        }
        return isset($gateways[$binding]) ? array($binding => $gateways[$binding]) : array();
    }

    /**
     * After payment: clear the originating buyer's cart (and their persistent cart).
     *
     * @param int $order_id Order id.
     */
    public static function paid($order_id) {
        $order = wc_get_order($order_id);
        if (!$order || !Caravel_Pay_Orders::is_gateway($order->get_payment_method()) || !$order->is_paid()) {
            return;
        }
        if ($order->get_customer_id()) {
            delete_user_meta($order->get_customer_id(), '_woocommerce_persistent_cart_' . get_current_blog_id());
        }
        $session_id = (string) $order->get_meta(Caravel_Pay_Orders::META_SESSION, true);
        if ('' === $session_id) {
            return;
        }
        global $wpdb;
        $table = $wpdb->prefix . 'woocommerce_sessions';
        // WooCommerce has no API to read another visitor's session, and a webhook request carries no session of its own.
        $raw = $wpdb->get_var($wpdb->prepare('SELECT session_value FROM %i WHERE session_key = %s', $table, $session_id)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one read of the buyer's own session row; the session cache entry is deleted below.
        $session = is_string($raw) ? maybe_unserialize($raw) : null;
        if (is_array($session)) {
            foreach (array('cart', 'cart_totals', 'applied_coupons', 'coupon_discount_totals', 'coupon_discount_tax_totals', 'removed_cart_contents') as $key) {
                if (array_key_exists($key, $session)) {
                    $session[$key] = maybe_serialize(array());
                }
            }
            $wpdb->update($table, array('session_value' => maybe_serialize($session)), array('session_key' => $session_id), array('%s'), array('%s')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- empties the paid buyer's cart in WooCommerce's session table; its cache entry is deleted on the next line.
            wp_cache_delete($session_id, defined('WC_SESSION_CACHE_GROUP') ? WC_SESSION_CACHE_GROUP : 'wc_session_id');
        }
        if (function_exists('WC') && WC()->session && (string) WC()->session->get_customer_id() === $session_id && WC()->cart) {
            WC()->cart->empty_cart();
        }
    }
}
