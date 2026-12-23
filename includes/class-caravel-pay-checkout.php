<?php
/**
 * Checkout creation for an order (POST /v1/checkouts).
 *
 * @package CaravelPay
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Creates (or resumes) the hosted checkout for an order.
 *
 * The request body is saved on the order before the HTTP call, so a timeout or an ambiguous
 * failure is retried with the identical body: the API returns the same checkout for the same
 * order_id instead of creating a second one. A new order_id (suffix -2, -3…) is used only after
 * the previous checkout is confirmed expired.
 */
final class Caravel_Pay_Checkout {
    /** Grace after expires_at before a new attempt is considered, seconds. */
    const EXPIRY_GRACE = 30;

    /**
     * @param int    $order_id   Order id.
     * @param string $return_url Where the buyer returns after paying.
     * @param string $cancel_url Where the buyer goes when they back out.
     * @return array{redirect:string}|WP_Error Buyer-safe error message.
     */
    public static function start($order_id, $return_url, $cancel_url) {
        $lease = Caravel_Pay_Lock::acquire($order_id);
        if (!$lease) {
            return self::error(__('This order is already being prepared. Please try again in a moment.', 'caravel-pay'));
        }
        try {
            return self::start_locked((int) $order_id, (string) $return_url, (string) $cancel_url, $lease);
        } finally {
            Caravel_Pay_Lock::release($lease);
        }
    }

    /**
     * @param int    $order_id   Order id.
     * @param string $return_url Return URL.
     * @param string $cancel_url Cancel URL.
     * @param array  $lease      Order lease.
     * @return array|WP_Error
     */
    private static function start_locked($order_id, $return_url, $cancel_url, $lease) {
        $order = Caravel_Pay_Lock::refresh_order($order_id);
        if (!$order || !Caravel_Pay_Orders::is_gateway($order->get_payment_method()) || $order->is_paid() || !in_array($order->get_status(), Caravel_Pay_Orders::OPEN, true)) {
            return self::error(__('This order can no longer be paid. Please go back to checkout.', 'caravel-pay'));
        }
        $method = $order->get_payment_method();
        // The order's own currency and amount go out as they are; Caravel Pay converts to US dollars when it creates the checkout.
        $currency = strtoupper((string) $order->get_currency());
        $amount = Caravel_Pay_Currency::amount((string) $order->get_total(), $currency);
        if (null === $amount || Caravel_Pay_Currency::is_zero($amount)) {
            return self::error(Caravel_Pay_Currency::supported($currency)
                ? __('Caravel Pay can\'t take this order amount. Please choose another payment method.', 'caravel-pay')
                : __('Caravel Pay can\'t take orders in this currency. Please choose another payment method.', 'caravel-pay'));
        }
        $merchant = Caravel_Pay_Connection::merchant_id();
        if ('' === $merchant) {
            return self::error(__('This payment method is temporarily unavailable. Please choose another one.', 'caravel-pay'));
        }

        $saved = $order->get_meta(Caravel_Pay_Orders::META_REQUEST, true);
        $saved = is_array($saved) && !empty($saved) ? $saved : null;
        // Test mode (1.2.11): an order keeps the mode it was started in; a test order never becomes a real one or back.
        $test = Caravel_Pay_Test::enabled();
        $started = null !== $saved || '' !== (string) $order->get_meta(Caravel_Pay_Orders::META_CHECKOUT, true);
        if ($started && Caravel_Pay_Test::is_test_order($order) !== $test) {
            return self::error($test ? __('This order was started outside test mode. Place a new order to test.', 'caravel-pay')
                : __('This was a test order. Please place a new order.', 'caravel-pay'));
        }
        if (null !== $saved && Caravel_Pay_Orders::request_gateway($order) !== $method) {
            // A payment was started with the other Caravel Pay choice: the order stays with it (checkout places a new order).
            return self::error(__('A payment for this order was started with another payment method. Please go back to checkout to place a new order.', 'caravel-pay'));
        }
        $current = (string) $order->get_meta(Caravel_Pay_Orders::META_CHECKOUT, true);
        $attempt = max(1, (int) $order->get_meta(Caravel_Pay_Orders::META_ATTEMPT, true));
        if (null !== $saved && ((isset($saved['amount']) ? $saved['amount'] : '') !== $amount || (isset($saved['currency']) ? $saved['currency'] : '') !== $currency)) {
            if ('' !== $current) {
                return self::error(__('This order changed after its payment was started. Please contact the store.', 'caravel-pay'));
            }
            // Nothing was issued for the old total, but its order_id may be held: use a new one.
            $saved = null;
            $attempt++;
        }

        if (null !== $saved && '' !== $current) {
            $expires = strtotime((string) $order->get_meta(Caravel_Pay_Orders::META_EXPIRES, true));
            $url = (string) $order->get_meta(Caravel_Pay_Orders::META_URL, true);
            if ($expires && $expires + self::EXPIRY_GRACE > time() && '' !== $url) {
                // Still open, even if the store has since reconnected: orders already started keep their checkout.
                return array('redirect' => Caravel_Pay_Orders::buyer_url($order, $url));
            }
            // Past its expiry: confirm before starting a new checkout, so a payment in flight is never doubled.
            $owner = Caravel_Pay_Orders::checkout_merchant($order, $current);
            if ('' === Caravel_Pay_Connection::secret_for($owner) && $expires && $expires + DAY_IN_SECONDS < time()) {
                $status = 'expired'; // Its credentials were retired days after it expired.
            } else {
                $checkout = Caravel_Pay_API::get_checkout($current, 10, $owner);
                if (is_wp_error($checkout)) {
                    return self::error(__('Caravel Pay is temporarily unavailable. Please try again.', 'caravel-pay'));
                }
                $status = $checkout['status'];
            }
            if ('awaiting_payment' === $status && '' !== $url) {
                return array('redirect' => Caravel_Pay_Orders::buyer_url($order, $url));
            }
            if ('expired' !== $status) {
                return self::error(__('A payment for this order is already in progress. Please wait for it to finish or contact the store.', 'caravel-pay'));
            }
            $saved = null;
            $attempt++;
        }
        if (null !== $saved && (string) $order->get_meta(Caravel_Pay_Orders::META_MERCHANT, true) !== $merchant) {
            // An unanswered request made before the store reconnected: start over under the current merchant.
            $saved = null;
            $attempt++;
        }

        if (null === $saved) {
            $body = array(
                'order_id' => self::order_reference($order, $attempt),
                'amount' => $amount,
                'currency' => $currency,
                'return_url' => $return_url,
                'cancel_url' => $cancel_url,
                'callback_url' => self::callback_url(),
            );
            $email = $order->get_billing_email();
            if (is_string($email) && '' !== $email && is_email($email)) {
                $body['customer_email'] = $email;
            }
            // Who pays the fees: nothing is added for the default, so a default store sends the same bytes as before.
            $body = Caravel_Pay_Fees::apply($body, $order);
            // A store that doesn't price in US dollars may add a margin to the converted amount (default 0: nothing is added).
            $body = Caravel_Pay_Currency::apply($body, $order);
            // Test mode: a test checkout. Outside test mode nothing is added, so a store sends the same bytes as before.
            if ($test) {
                $body['test'] = true;
                $order->update_meta_data(Caravel_Pay_Test::META, 'yes');
            }
            Caravel_Pay_Cart::remember($order);
            $order->update_meta_data(Caravel_Pay_Orders::META_REQUEST, $body);
            $order->update_meta_data(Caravel_Pay_Orders::META_ATTEMPT, $attempt);
            $order->update_meta_data(Caravel_Pay_Orders::META_MERCHANT, $merchant);
            $order->update_meta_data(Caravel_Pay_Orders::META_GATEWAY, $method);
            $order->save(); // Persist the request before a possibly ambiguous network call.
        } else {
            $body = $saved;
        }

        $response = Caravel_Pay_API::signed('POST', '/v1/checkouts', $body, 20, $merchant);
        if (is_wp_error($response)) {
            Caravel_Pay_Address::order_refused($body, $response, $merchant);
            return self::refused($order_id, $body, $response);
        }
        Caravel_Pay_Address::order_accepted($body);
        $checkout = Caravel_Pay_API::checkout($response);
        $url = is_array($checkout) && isset($checkout['checkout_url']) ? $checkout['checkout_url'] : '';
        if (null === $checkout || !self::valid_checkout_url($url, $checkout['id']) || !Caravel_Pay_Currency::matches($body, $checkout) || $checkout['amount'] !== $amount || empty($checkout['expires_at'])) {
            Caravel_Pay_Log::error('Order ' . $order_id . ': Caravel Pay returned an invalid checkout.');
            return self::error(__('Caravel Pay returned an unexpected answer. Please try again.', 'caravel-pay'));
        }
        if (!empty($body['test']) !== !empty($checkout['test'])) {
            // Never send a buyer to a test checkout outside test mode, or the other way round.
            Caravel_Pay_Log::error('Order ' . $order_id . ': the checkout was not created in the requested mode (test or real).');
            return self::error(__('Caravel Pay returned an unexpected answer. Please try again.', 'caravel-pay'));
        }
        if (!Caravel_Pay_Fees::matches($body, $checkout)) {
            // Never send the buyer to a checkout that charges fees differently from what the store asked for.
            Caravel_Pay_Log::error('Order ' . $order_id . ': the checkout was not created with the requested "Who pays the fees" setting.');
            return self::error(__('Caravel Pay returned an unexpected answer. Please try again.', 'caravel-pay'));
        }
        $order = Caravel_Pay_Lock::refresh_order($order_id);
        if (!$order || $order->get_meta(Caravel_Pay_Orders::META_REQUEST, true) !== $body || !Caravel_Pay_Lock::owns($lease)) {
            return self::error(__('This order changed while its payment was being prepared. Please contact the store.', 'caravel-pay'));
        }
        Caravel_Pay_Orders::link_checkout($order, $checkout['id'], $merchant);
        $is_new = (string) $order->get_meta(Caravel_Pay_Orders::META_CHECKOUT, true) !== $checkout['id'];
        $order->update_meta_data(Caravel_Pay_Orders::META_CHECKOUT, $checkout['id']);
        $order->update_meta_data(Caravel_Pay_Orders::META_URL, $url);
        $order->update_meta_data(Caravel_Pay_Orders::META_EXPIRES, $checkout['expires_at']);
        if ($is_new) {
            $order->delete_meta_data(Caravel_Pay_Orders::META_STATUS);
            /* translators: %s: checkout id */
            $order->add_order_note(implode(' ', array_filter(array(!empty($checkout['test']) ? __('TEST — test mode, no real payment.', 'caravel-pay') : '', sprintf(__('Caravel Pay checkout %s created. The order updates when the payment is confirmed.', 'caravel-pay'), $checkout['id']), Caravel_Pay_Revolut::order_note($order), Caravel_Pay_Fees::order_note($checkout), Caravel_Pay_Currency::order_note($checkout)), 'strlen')));
        }
        $order->save();
        Caravel_Pay_Log::info('Order ' . $order_id . ': checkout ' . $checkout['id'] . ($is_new ? ' created.' : ' resumed.'));
        return array('redirect' => Caravel_Pay_Orders::buyer_url($order, $url));
    }

    /**
     * Map an API refusal to a buyer message. Drops the saved request only when the API proves nothing was created.
     *
     * @param int      $order_id Order id.
     * @param array    $body     Request body.
     * @param WP_Error $error    Error.
     * @return WP_Error
     */
    private static function refused($order_id, array $body, $error) {
        $code = Caravel_Pay_API::error_code($error);
        $status = Caravel_Pay_API::error_status($error);
        Caravel_Pay_Log::warning('Order ' . $order_id . ': creating the checkout failed: ' . $code . ' (HTTP ' . $status . ').');
        Caravel_Pay_Connection::note_refusal($code);
        if (in_array($status, array(400, 401, 403), true)) {
            // Validation and authorization failures create nothing; a later attempt rebuilds the request.
            $order = Caravel_Pay_Lock::refresh_order($order_id);
            if ($order && !$order->get_meta(Caravel_Pay_Orders::META_CHECKOUT, true) && $order->get_meta(Caravel_Pay_Orders::META_REQUEST, true) === $body) {
                $order->delete_meta_data(Caravel_Pay_Orders::META_REQUEST);
                $order->save();
            }
        }
        if (in_array($code, array('merchant_paused', 'merchant_pending_review', 'unknown_merchant', 'invalid_signature', 'timestamp_expired', 'not_connected'), true)) {
            return self::error(__('This payment method is temporarily unavailable. Please choose another one.', 'caravel-pay'));
        }
        if ('order_id_conflict' === $code) {
            return self::error(__('This order changed after its payment was started. Please contact the store.', 'caravel-pay'));
        }
        if ('limit_exceeded' === $code) {
            return self::error(__('This order can\'t be paid with Caravel Pay right now. Please choose another payment method.', 'caravel-pay'));
        }
        if (in_array($code, array('invalid_amount', 'unsupported_currency'), true)) {
            return self::error(__('Caravel Pay can\'t take this order amount. Please choose another payment method.', 'caravel-pay'));
        }
        if (400 === $status) {
            return self::error(__('This payment method is not set up correctly. Please choose another one or contact the store.', 'caravel-pay'));
        }
        return self::error(__('Caravel Pay is temporarily unavailable. Please try again.', 'caravel-pay'));
    }

    /**
     * The order reference sent as order_id: the order id plus a slice of its random order key, so a
     * restored database or a reinstalled shop can never collide with a checkout made for an older order.
     *
     * @param WC_Order $order   Order.
     * @param int      $attempt Attempt number.
     * @return string
     */
    public static function order_reference($order, $attempt) {
        $key = preg_replace('/^wc_order_/', '', (string) $order->get_order_key());
        $key = substr(preg_replace('/[^A-Za-z0-9]/', '', $key), 0, 6);
        $reference = (string) $order->get_id() . ('' !== $key ? '-' . $key : '');
        return $attempt > 1 ? $reference . '-' . (int) $attempt : $reference;
    }

    /**
     * The webhook URL registered with each checkout.
     *
     * @return string
     */
    public static function callback_url() {
        return rest_url('caravel-pay/v1/webhook');
    }

    /**
     * An absolute https URL (http only on loopback staging) whose path ends with the checkout id.
     *
     * @param string $url         Checkout URL.
     * @param string $checkout_id Checkout id.
     * @return bool
     */
    public static function valid_checkout_url($url, $checkout_id) {
        $parts = is_string($url) && strlen($url) <= 2048 ? wp_parse_url($url) : false;
        if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $scheme = strtolower(isset($parts['scheme']) ? $parts['scheme'] : '');
        if ('https' !== $scheme && !('http' === $scheme && Caravel_Pay_API::is_loopback($parts['host']))) {
            return false;
        }
        $path = isset($parts['path']) ? $parts['path'] : '';
        $suffix = '/' . $checkout_id;
        return strlen($path) > strlen($suffix) && substr($path, -strlen($suffix)) === $suffix;
    }

    /**
     * @param string $message Buyer-facing message.
     * @return WP_Error
     */
    private static function error($message) {
        return new WP_Error('caravel_pay_checkout', $message);
    }
}
