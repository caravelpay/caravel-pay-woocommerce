<?php
/**
 * Test mode (since 1.2.11): test checkouts in Caravel Pay's sandbox. No real payment, no funds move.
 *
 * While "Test mode" is on:
 * - every new checkout is created with "test": true. Its payment page shows a test panel instead of payment options;
 *   you pick the outcome (pay in full, pay part, pay after expiry, let it expire) and the same signed webhooks arrive;
 * - Caravel Pay is shown at checkout only to logged-in shop managers and administrators (capability
 *   manage_woocommerce), so a real buyer never reaches a test checkout. The filter caravel_pay_test_mode_public can
 *   change that for a staging site;
 * - a notice in the dashboard says test mode is on.
 *
 * A test order is never paid: a test checkout that reaches "paid" puts the order on hold with a "TEST — not paid" note
 * (never Processing or Completed, so nothing ships). Test webhooks are applied only while test mode is on, and only to
 * orders created in test mode; a real order never takes a test checkout. The test flag is read from the signed
 * GET /v1/checkouts/{id}, never from the webhook body.
 *
 * @package CaravelPay
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Caravel_Pay_Test {
    /** Order meta: 'yes' for an order whose checkouts are test checkouts (set with its first request); absent on a real order. */
    const META = '_caravel_pay_test';
    const FIELD = 'test_mode';

    /**
     * Whether the store is in test mode.
     *
     * @return bool
     */
    public static function enabled() {
        $settings = get_option('woocommerce_caravel_pay_settings', array());
        return is_array($settings) && isset($settings[self::FIELD]) && 'yes' === $settings[self::FIELD];
    }

    /**
     * Whether the current visitor may see Caravel Pay at checkout while test mode is on: shop managers and administrators.
     *
     * @return bool
     */
    public static function visible() {
        $manager = function_exists('current_user_can') && current_user_can('manage_woocommerce');
        /**
         * Filters who sees Caravel Pay at checkout while test mode is on.
         *
         * Default: logged-in users with the manage_woocommerce capability only, so real buyers never reach a test
         * checkout. Return true only on a staging site that real buyers can't reach.
         *
         * @since 1.2.11
         * @param bool $visible Whether the current visitor sees it.
         */
        return (bool) apply_filters('caravel_pay_test_mode_public', $manager);
    }

    /**
     * Gateway availability in test mode: false hides Caravel Pay. Outside test mode always true (nothing changes).
     *
     * @return bool
     */
    public static function allows_checkout() {
        return !self::enabled() || self::visible();
    }

    /**
     * In test mode a merchant that is waiting for approval or paused can still test (no money can move).
     *
     * @return bool
     */
    public static function connection_ready() {
        if (!self::enabled() || '' === Caravel_Pay_API::base() || !Caravel_Pay_Connection::is_connected()) {
            return false;
        }
        $state = Caravel_Pay_Connection::state();
        return isset($state['status']) && in_array($state['status'], array('active', 'pending_review', 'paused'), true);
    }

    /**
     * Whether an order is a test order.
     *
     * @param WC_Order $order Order.
     * @return bool
     */
    public static function is_test_order($order) {
        return is_object($order) && 'yes' === $order->get_meta(self::META, true);
    }

    /**
     * Apply a verified TEST checkout to its order. Never completes the order.
     *
     * @param WC_Order $order    Order (freshly read, caller holds the lease).
     * @param array    $checkout Validated checkout with test = true.
     * @param bool     $current  Whether it is the order's newest checkout.
     * @return array{result:string,status:int,message:string}
     */
    public static function apply($order, array $checkout, $current) {
        $checkout_id = $checkout['id'];
        if (!self::enabled()) {
            if ((string) $order->get_meta(Caravel_Pay_Orders::META_STATUS, true) !== 'test-ignored') {
                /* translators: %s: checkout id */
                $order->add_order_note(sprintf(__('Caravel Pay: an update for test checkout %s was ignored because test mode is off.', 'caravel-pay'), $checkout_id));
                $order->update_meta_data(Caravel_Pay_Orders::META_STATUS, 'test-ignored');
            }
            return array('result' => 'ignored', 'status' => 200, 'message' => 'Test checkout ignored: test mode is off.');
        }
        if (!self::is_test_order($order)) {
            return array('result' => 'ignored', 'status' => 200, 'message' => 'Test checkout ignored: the order is not a test order.');
        }
        $status = $checkout['status'];
        $previous = (string) $order->get_meta(Caravel_Pay_Orders::META_STATUS, true);
        $changed = $previous !== $status . ($current ? '' : '@' . $checkout_id);
        $order_status = $order->get_status();
        if (!$current && in_array($status, array('awaiting_payment', 'confirming', 'expired'), true)) {
            return array('result' => 'ignored', 'status' => 200, 'message' => 'Older test checkout; the order follows its newest checkout.');
        }
        /* translators: 1: checkout id, 2: checkout status */
        $prefix = sprintf(__('TEST — not paid. Caravel Pay test checkout %1$s is now "%2$s" (test mode, no real payment).', 'caravel-pay'), $checkout_id, $status);
        switch ($status) {
            case 'paid':
            case 'underpaid':
            case 'review':
                if ($changed || 'on-hold' !== $order_status) {
                    $detail = 'paid' === $status ? __('No money moved: don\'t ship this order.', 'caravel-pay')
                        /* translators: %s: amount */
                        : ('underpaid' === $status ? sprintf(__('Test amount that arrived: $%s.', 'caravel-pay'), isset($checkout['paid_amount']) ? $checkout['paid_amount'] : '0.00') : '');
                    $note = trim($prefix . ' ' . $detail);
                    if ('on-hold' === $order_status || !in_array($order_status, array('pending', 'failed', 'cancelled', 'on-hold'), true)) {
                        $order->add_order_note($note);
                    } else {
                        $order->update_status('on-hold', $note);
                    }
                }
                break;
            case 'expired':
                if (in_array($order_status, Caravel_Pay_Orders::OPEN, true) && apply_filters('caravel_pay_cancel_expired_order', true, $order, $checkout_id)) {
                    $order->update_status('cancelled', $prefix);
                } elseif ($changed) {
                    $order->add_order_note($prefix);
                }
                break;
            case 'confirming':
                if ($changed) {
                    $order->add_order_note($prefix);
                }
                break;
            default:
                break;
        }
        $order->update_meta_data(Caravel_Pay_Orders::META_STATUS, $status . ($current ? '' : '@' . $checkout_id));
        return array('result' => 'test', 'status' => 200, 'message' => 'test ' . $status);
    }

    /**
     * Dashboard notice while test mode is on (shop managers only).
     */
    public static function admin_notice() {
        if (!self::enabled() || !current_user_can('manage_woocommerce')) {
            return;
        }
        $url = admin_url('admin.php?page=wc-settings&tab=checkout&section=' . Caravel_Pay_Orders::GATEWAY_ID);
        echo '<div class="notice notice-warning caravel-pay-test-notice"><p><strong>' . esc_html__('Caravel Pay is in test mode.', 'caravel-pay') . '</strong> '
            . esc_html__('Only shop managers see it at checkout, and its orders are test orders that are never paid. Turn test mode off before taking real orders.', 'caravel-pay')
            . ' <a href="' . esc_url($url) . '">' . esc_html__('Caravel Pay settings', 'caravel-pay') . '</a></p></div>';
    }

    /**
     * On a test order's edit screen.
     *
     * @param WC_Order $order Order.
     */
    public static function order_notice($order) {
        if (self::is_test_order($order)) {
            echo '<p class="form-field form-field-wide caravel-pay-test-order"><strong>' . esc_html__('TEST — not paid.', 'caravel-pay') . '</strong> '
                . esc_html__('This order was placed in Caravel Pay test mode. No money moved.', 'caravel-pay') . '</p>';
        }
    }
}
