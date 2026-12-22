<?php
/**
 * REST routes: webhook and the order-received status poll.
 *
 * @package CaravelPay
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * POST /wp-json/caravel-pay/v1/webhook        signed webhooks from Caravel Pay
 * GET  /wp-json/caravel-pay/v1/order-status   display-only status for the order-received page (needs the order key)
 */
final class Caravel_Pay_REST {
    const NAMESPACE_V1 = 'caravel-pay/v1';
    const EVENT_TYPES = array('checkout.paid', 'checkout.underpaid', 'checkout.expired', 'checkout.review', 'checkout.shortfall');
    /**
     * 1.2.15: Caravel Pay proves a store's web address with small test webhooks of this type, some signed wrongly on
     * purpose. They get exactly the answer any webhook gets (200 when correctly signed, the usual error otherwise),
     * but write no log line and change nothing.
     */
    const SITE_CHECK = 'caravel.site_check';
    const MAX_BODY = 262144;
    const WINDOW = 300;
    /** Caravel Pay counts a webhook as delivered on a 2xx within 10 seconds; the re-fetch must leave room for that. */
    const REFETCH_TIMEOUT = 6;

    public static function register() {
        register_rest_route(self::NAMESPACE_V1, '/webhook', array(
            'methods' => 'POST',
            'callback' => array(__CLASS__, 'webhook'),
            'permission_callback' => '__return_true', // Authenticated below by the HMAC over the raw request.
        ));
        register_rest_route(self::NAMESPACE_V1, '/order-status', array(
            'methods' => 'GET',
            'callback' => array(__CLASS__, 'order_status'),
            'permission_callback' => '__return_true', // Requires the order key, like the order-received page.
            'args' => array(
                'order' => array('required' => true, 'type' => 'integer', 'minimum' => 1),
                'key' => array('required' => true, 'type' => 'string'),
            ),
        ));
    }

    /**
     * The path (with query) Caravel Pay signs for our callback URL, for each way WordPress may expose it.
     * Derived from our own configuration, never from request headers.
     *
     * @return string[]
     */
    public static function webhook_paths() {
        $urls = array(
            Caravel_Pay_Checkout::callback_url(),
            untrailingslashit(home_url()) . '/wp-json/' . self::NAMESPACE_V1 . '/webhook',
            trailingslashit(home_url()) . 'index.php?rest_route=/' . self::NAMESPACE_V1 . '/webhook',
        );
        $paths = array();
        foreach ($urls as $url) {
            $parts = wp_parse_url($url);
            if (!is_array($parts)) {
                continue;
            }
            $path = isset($parts['path']) && '' !== $parts['path'] ? $parts['path'] : '/';
            if (isset($parts['query']) && '' !== $parts['query']) {
                $path .= '?' . $parts['query'];
            }
            $paths[] = $path;
        }
        return array_values(array_unique($paths));
    }

    /**
     * Verify the Caravel-* signature: lowercase hex HMAC-SHA256 over
     * "timestamp\nPOST\n<callback path + query>\n<raw body>", within ±300 seconds, keyed with the
     * secret of the merchant named in Caravel-Merchant (the current one, or a replaced one within its 7 days).
     *
     * @param string $body      Raw body.
     * @param string $timestamp Caravel-Timestamp.
     * @param string $signature Caravel-Signature.
     * @param string $merchant  Caravel-Merchant.
     * @return string '' when valid, otherwise the reason (for the log).
     */
    public static function authenticate($body, $timestamp, $signature, $merchant) {
        if (!Caravel_Pay_Connection::is_connected() && '' === Caravel_Pay_Connection::secret_for((string) $merchant)) {
            return 'not_connected';
        }
        if (!is_string($body) || strlen($body) > self::MAX_BODY) {
            return 'body_too_large';
        }
        $secret = is_string($merchant) && preg_match(Caravel_Pay_API::MERCHANT_ID, $merchant) ? Caravel_Pay_Connection::secret_for($merchant) : '';
        if ('' === $secret) {
            return 'unknown_merchant';
        }
        if (!is_string($timestamp) || !preg_match('/^[0-9]{1,12}$/D', $timestamp) || abs(time() - (int) $timestamp) > self::WINDOW) {
            return 'timestamp_expired';
        }
        if (!is_string($signature) || !preg_match('/^[a-f0-9]{64}$/D', $signature)) {
            return 'invalid_signature';
        }
        $valid = false;
        foreach (self::webhook_paths() as $path) {
            // Compare every candidate so timing doesn't reveal which one matched.
            if (hash_equals(Caravel_Pay_API::signature($secret, $timestamp, 'POST', $path, $body), $signature)) {
                $valid = true;
            }
        }
        return $valid ? '' : 'invalid_signature';
    }

    /**
     * POST /webhook. Verify, deduplicate, re-fetch the checkout, then update the order.
     *
     * @param WP_REST_Request $request Request.
     * @return WP_REST_Response
     */
    public static function webhook($request) {
        $body = $request->get_body();
        $quiet = self::is_site_check($body);
        $merchant = (string) $request->get_header('caravel_merchant');
        $reason = self::authenticate(
            $body,
            (string) $request->get_header('caravel_timestamp'),
            (string) $request->get_header('caravel_signature'),
            $merchant
        );
        if ('not_connected' === $reason) {
            if (!$quiet) {
                Caravel_Pay_Log::warning('Webhook received while the store is not connected; answered 503 so it is retried.');
            }
            return self::reply(array('error' => 'not_connected'), 503);
        }
        if ('' !== $reason) {
            if (!$quiet) {
                Caravel_Pay_Log::warning('Webhook rejected: ' . $reason . '.');
            }
            return self::reply(array('error' => $reason), 401);
        }
        $event = json_decode($body, true);
        $event_id = is_array($event) && isset($event['id']) && is_string($event['id']) ? $event['id'] : '';
        $type = is_array($event) && isset($event['type']) && is_string($event['type']) ? $event['type'] : '';
        $checkout_id = is_array($event) && isset($event['data']['id']) && is_string($event['data']['id']) ? $event['data']['id'] : '';
        $header_event = (string) $request->get_header('caravel_event');
        if (!preg_match(Caravel_Pay_Events::EVENT_ID, $event_id) || !preg_match('/^[a-z_]{1,32}\.[a-z_]{1,32}$/D', $type) || !preg_match(Caravel_Pay_API::CHECKOUT_ID, $checkout_id)
            || ('' !== $header_event && $header_event !== $event_id)) {
            if (!$quiet) {
                Caravel_Pay_Log::warning('Webhook rejected: malformed event.');
            }
            return self::reply(array('error' => 'invalid_event'), 400);
        }
        $label = 'Webhook ' . $event_id . ' (' . $type . ', ' . $checkout_id . ')';
        if (!in_array($type, self::EVENT_TYPES, true)) {
            if (!$quiet) {
                Caravel_Pay_Log::info($label . ': event type not handled by this version; acknowledged.');
            }
            return self::reply(array('received' => true, 'ignored' => true), 200);
        }
        if (Caravel_Pay_Events::seen($event_id)) {
            Caravel_Pay_Log::info($label . ': duplicate, already processed.');
            return self::reply(array('received' => true, 'duplicate' => true), 200);
        }
        $order_id = Caravel_Pay_Orders::find_order_id($checkout_id);
        if (!$order_id && 'checkout.paid' === $type) {
            // 1.2.18: a paid checkout that matches no order here is never acknowledged. 422 (signed and well formed, but
            // nothing here to apply it to) and the event is not remembered, so Caravel Pay retries it for 24 hours, its
            // webhook state shows the failure, and a retry completes the order if it shows up meanwhile.
            Caravel_Pay_Log::error($label . ': paid, but no single order on this store uses this checkout; answered 422 so Caravel Pay retries it and shows the delivery as failed.');
            return self::reply(array('error' => 'order_not_found'), 422);
        }
        if (!$order_id) {
            Caravel_Pay_Log::warning($label . ': no order uses this checkout; acknowledged without changes.');
            Caravel_Pay_Events::remember($event_id);
            return self::reply(array('received' => true, 'ignored' => true), 200);
        }
        $lease = Caravel_Pay_Lock::acquire($order_id);
        if (!$lease) {
            Caravel_Pay_Log::info($label . ': order ' . $order_id . ' is busy; answered 503 so it is retried.');
            return self::reply(array('error' => 'order_busy'), 503);
        }
        try {
            if (Caravel_Pay_Events::seen($event_id)) {
                return self::reply(array('received' => true, 'duplicate' => true), 200);
            }
            $order = Caravel_Pay_Lock::refresh_order($order_id);
            $owner = $order ? Caravel_Pay_Orders::checkout_merchant($order, $checkout_id) : '';
            if ('' === $owner || !hash_equals($owner, $merchant)) {
                // Signed by a merchant of this store, but not the one that created this checkout.
                Caravel_Pay_Log::warning($label . ': signed by ' . $merchant . ', but the checkout belongs to ' . ('' !== $owner ? $owner : 'no known merchant') . '; ignored.');
                return self::reply(array('error' => 'merchant_mismatch'), 409);
            }
            // The webhook says what to look at; the signed API says what is true.
            $checkout = Caravel_Pay_API::get_checkout($checkout_id, self::REFETCH_TIMEOUT, $owner);
            if (is_wp_error($checkout)) {
                Caravel_Pay_Log::warning($label . ': re-fetching the checkout failed (' . Caravel_Pay_API::error_code($checkout) . '); answered 503 so it is retried.');
                return self::reply(array('error' => 'verification_pending'), 503);
            }
            $order = Caravel_Pay_Lock::refresh_order($order_id);
            if (!$order) {
                return self::reply(array('error' => 'order_unavailable'), 503);
            }
            $outcome = Caravel_Pay_Orders::apply($order, $checkout);
            if ($outcome['status'] >= 200 && $outcome['status'] < 300) {
                Caravel_Pay_Orders::record_event($order, $event_id, $type);
                $order->save();
                Caravel_Pay_Events::remember($event_id);
                if ('test' === $outcome['result'] && !empty($checkout['test'])) {
                    Caravel_Pay_Diagnostics::record_test_receipt($owner);
                }
            } elseif (503 === $outcome['status']) {
                $order->save();
            }
            Caravel_Pay_Log::info($label . ': order ' . $order_id . ' ' . $outcome['result'] . ' (checkout status ' . $checkout['status'] . '). ' . $outcome['message']);
            return self::reply(array('received' => $outcome['status'] < 300, 'result' => $outcome['result']), $outcome['status']);
        } catch (Throwable $error) {
            Caravel_Pay_Log::error($label . ': processing failed (' . get_class($error) . '); answered 503 so it is retried.');
            return self::reply(array('error' => 'processing_failed'), 503);
        } finally {
            Caravel_Pay_Lock::release($lease);
        }
    }

    /**
     * Whether a webhook body (signed or not) is a caravel.site_check test webhook.
     *
     * @param mixed $body Raw body.
     * @return bool
     */
    public static function is_site_check($body) {
        if (!is_string($body) || strlen($body) > self::MAX_BODY || false === strpos($body, self::SITE_CHECK)) {
            return false;
        }
        $event = json_decode($body, true);
        return is_array($event) && isset($event['type']) && self::SITE_CHECK === $event['type'];
    }

    /**
     * GET /order-status. Display only: never changes the order.
     *
     * @param WP_REST_Request $request Request.
     * @return WP_REST_Response
     */
    public static function order_status($request) {
        $order = function_exists('wc_get_order') ? wc_get_order(absint($request->get_param('order'))) : false;
        $key = (string) $request->get_param('key');
        if (!$order || !Caravel_Pay_Orders::is_gateway($order->get_payment_method()) || '' === $key || !hash_equals((string) $order->get_order_key(), $key)) {
            return self::reply(array('code' => 'not_found'), 404);
        }
        return self::reply(array('state' => self::display_state($order, true)), 200);
    }

    /**
     * The buyer-facing state of an order: paid, finalising, confirming, awaiting, underpaid, review, expired or closed.
     *
     * @param WC_Order $order Order.
     * @param bool     $live  Also read the live checkout status (cached 5 seconds).
     * @return string
     */
    public static function display_state($order, $live) {
        if ($order->is_paid()) {
            return 'paid';
        }
        $status = $order->get_status();
        $last = (string) $order->get_meta(Caravel_Pay_Orders::META_STATUS, true);
        if ('cancelled' === $status) {
            return 'expired' === $last ? 'expired' : 'closed';
        }
        // 1.2.13: an underpaid order is Failed, and the buyer still sees "underpaid" (they can top up, or the store asks for the difference).
        // A refunded order, and any other Failed order, stays closed.
        if ('failed' === $status && 'underpaid' === $last) {
            return 'underpaid';
        }
        if (in_array($status, array('refunded', 'failed'), true)) {
            return 'closed';
        }
        if ('on-hold' === $status) {
            if (Caravel_Pay_Test::is_test_order($order) && 'paid' === $last) {
                return 'test_paid';
            }
            return 'underpaid' === $last ? 'underpaid' : 'review';
        }
        $checkout_id = (string) $order->get_meta(Caravel_Pay_Orders::META_CHECKOUT, true);
        $signal = $last;
        if ($live && '' !== $checkout_id) {
            $cache = 'caravel_pay_live_' . substr(hash('sha256', $checkout_id), 0, 32);
            $cached = get_transient($cache);
            if (is_string($cached) && '' !== $cached) {
                $signal = $cached;
            } else {
                $checkout = Caravel_Pay_API::get_checkout($checkout_id, 3, Caravel_Pay_Orders::checkout_merchant($order, $checkout_id));
                if (!is_wp_error($checkout)) {
                    $signal = $checkout['status'];
                    set_transient($cache, $signal, 5);
                }
            }
        }
        $map = array('paid' => 'finalising', 'confirming' => 'confirming', 'underpaid' => 'underpaid', 'review' => 'review', 'expired' => 'expired', 'awaiting_payment' => 'awaiting');
        if (isset($map[$signal])) {
            return $map[$signal];
        }
        $expires = strtotime((string) $order->get_meta(Caravel_Pay_Orders::META_EXPIRES, true));
        return $expires && $expires < time() ? 'expired' : 'awaiting';
    }

    /**
     * JSON response that no cache may store.
     *
     * @param array $data   Body.
     * @param int   $status HTTP status.
     * @return WP_REST_Response
     */
    private static function reply(array $data, $status) {
        $response = new WP_REST_Response($data, $status);
        $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        return $response;
    }
}
