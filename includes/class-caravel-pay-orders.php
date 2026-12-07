<?php
/**
 * Order lookups and the checkout-status → WooCommerce order mapping.
 *
 * @package CaravelPay
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Applies a checkout's verified status to its order.
 *
 * | Checkout status            | WooCommerce order                                             |
 * |----------------------------|---------------------------------------------------------------|
 * | awaiting_payment, confirming | Pending payment (unchanged)                                 |
 * | paid                       | payment_complete(tx_hash): Processing, or Completed for virtual + downloadable; note with the payout |
 * | underpaid                  | Failed. A note says how much arrived. When the payout is confirmed, a second note names the wallet transfer. Never paid. |
 * | review                     | On hold, note                                                 |
 * | expired                    | Cancelled (a later paid still completes the order)            |
 *
 * The status always comes from a signed GET /v1/checkouts/{id}, never from the webhook body.
 */
final class Caravel_Pay_Orders {
    const GATEWAY_ID = 'caravel_pay';
    /** The separate "Revolut" checkout choice (since 1.2.6): the same checkout, its payment page opened on Revolut. */
    const REVOLUT_ID = 'caravel_pay_revolut';

    const META_REQUEST = '_caravel_pay_request';
    const META_ATTEMPT = '_caravel_pay_attempt';
    const META_CHECKOUT = '_caravel_pay_checkout_id';
    const META_CHECKOUT_REF = '_caravel_pay_checkout_ref';
    const META_CHECKOUTS = '_caravel_pay_checkouts';
    const META_URL = '_caravel_pay_checkout_url';
    const META_EXPIRES = '_caravel_pay_expires_at';
    const META_MERCHANT = '_caravel_pay_merchant_id';
    const META_STATUS = '_caravel_pay_status';
    /** Every checkout of the order that was paid (since 1.2.9), so a second paid checkout is noted as a double payment. */
    const META_PAID_CHECKOUTS = '_caravel_pay_paid_checkouts';
    const META_PAID_AMOUNT = '_caravel_pay_paid_amount';
    const META_PAYOUT = '_caravel_pay_payout';
    const META_TX_URL = '_caravel_pay_tx_url';
    const META_EVENTS = '_caravel_pay_events';
    const META_SESSION = '_caravel_pay_session_id';
    /** The checkout choice that saved the request (since 1.2.6; older orders were always caravel_pay). */
    const META_GATEWAY = '_caravel_pay_gateway';

    /** Statuses an unpaid order may be completed from (WooCommerce's own list, made explicit). */
    const COMPLETABLE = array('pending', 'failed', 'on-hold', 'cancelled');
    /** Statuses still waiting for this payment. */
    const OPEN = array('pending', 'failed');

    /**
     * The checkout choices this plugin registers.
     *
     * @return string[]
     */
    public static function gateway_ids() {
        return array(self::GATEWAY_ID, self::REVOLUT_ID);
    }

    /**
     * True for a payment method of this plugin.
     *
     * @param mixed $id Payment method id.
     * @return bool
     */
    public static function is_gateway($id) {
        return is_string($id) && in_array($id, self::gateway_ids(), true);
    }

    /**
     * The checkout choice an order's saved request belongs to: the saved one, else caravel_pay (requests made before 1.2.6).
     *
     * @param WC_Order $order Order.
     * @return string
     */
    public static function request_gateway($order) {
        $saved = $order->get_meta(self::META_GATEWAY, true);
        return self::is_gateway($saved) ? $saved : self::GATEWAY_ID;
    }

    /**
     * Where to send the buyer for a checkout URL of this order: the URL itself, or for the Revolut choice the same
     * payment page opened on Revolut only.
     *
     * @param WC_Order $order Order.
     * @param string   $url   Checkout URL as Caravel Pay returned it.
     * @return string
     */
    public static function buyer_url($order, $url) {
        $url = (string) $url;
        if ('' === $url || !is_object($order) || self::REVOLUT_ID !== $order->get_payment_method()) {
            return $url;
        }
        return Caravel_Pay_Revolut::pin_url($url);
    }

    /**
     * The order a checkout id belongs to (any attempt), or 0. Exactly one order must carry it.
     *
     * @param string $checkout_id Checkout id.
     * @return int
     */
    public static function find_order_id($checkout_id) {
        if (!is_string($checkout_id) || !preg_match(Caravel_Pay_API::CHECKOUT_ID, $checkout_id) || !function_exists('wc_get_order_statuses')) {
            return 0;
        }
        $ids = self::order_ids_with_meta(self::META_CHECKOUT_REF, $checkout_id, array_keys(wc_get_order_statuses()), 2);
        return 1 === count($ids) ? (int) $ids[0] : 0;
    }

    /**
     * Whether orders live in the HPOS tables (the authoritative store; with "compatibility mode" the posts copy is only
     * a mirror). False on stores with legacy (posts) order storage and when WooCommerce is too old to know HPOS.
     *
     * @return bool
     */
    public static function uses_hpos() {
        return class_exists('Automattic\\WooCommerce\\Utilities\\OrderUtil') && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
    }

    /**
     * Ids of the orders (at most $limit) that have this exact meta value.
     *
     * 1.2.14: wc_get_orders() honours meta_query only on HPOS. The legacy posts data store silently drops it
     * (WC_Data_Store_WP::get_wp_query_args skips the key), so there the query returned the newest orders and the lookup
     * never matched. Legacy storage is therefore queried as posts.
     *
     * @param string   $key      Meta key.
     * @param string   $value    Meta value.
     * @param string[] $statuses Order statuses.
     * @param int      $limit    Most ids to return.
     * @return int[]
     */
    public static function order_ids_with_meta($key, $value, array $statuses, $limit) {
        if (self::uses_hpos()) {
            if (!function_exists('wc_get_orders')) {
                return array();
            }
            $ids = wc_get_orders(array(
                'limit' => $limit,
                'return' => 'ids',
                'type' => 'shop_order',
                'status' => $statuses,
                'meta_query' => array(array('key' => $key, 'value' => $value, 'compare' => '=')), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- lookup by checkout id.
            ));
        } else {
            if (!function_exists('get_posts')) {
                return array();
            }
            $post_statuses = array();
            foreach ($statuses as $status) {
                $post_statuses[] = 0 === strpos($status, 'wc-') ? $status : 'wc-' . $status;
            }
            // phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
            $ids = get_posts(array(
                'post_type' => 'shop_order',
                'post_status' => $post_statuses,
                'meta_key' => $key,
                'meta_value' => $value,
                'fields' => 'ids',
                'posts_per_page' => $limit,
                'orderby' => 'ID',
                'order' => 'ASC',
                'no_found_rows' => true, // get_posts() already suppresses filters by default.
            ));
            // phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
        }
        return is_array($ids) ? array_map('intval', $ids) : array();
    }

    /**
     * Every checkout id issued for an order.
     *
     * @param WC_Order $order Order.
     * @return string[]
     */
    public static function checkout_ids($order) {
        $ids = array();
        foreach ($order->get_meta(self::META_CHECKOUT_REF, false) as $meta) {
            $value = is_object($meta) && isset($meta->value) ? $meta->value : $meta;
            if (is_string($value) && preg_match(Caravel_Pay_API::CHECKOUT_ID, $value)) {
                $ids[] = $value;
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * The merchant id that created a checkout of this order ('' when unknown). Its webhooks are
     * signed with that merchant's secret, and re-fetches use the same credentials.
     *
     * @param WC_Order $order       Order.
     * @param string   $checkout_id Checkout id.
     * @return string
     */
    public static function checkout_merchant($order, $checkout_id) {
        $map = $order->get_meta(self::META_CHECKOUTS, true);
        if (is_array($map) && isset($map[$checkout_id]) && is_string($map[$checkout_id]) && preg_match(Caravel_Pay_API::MERCHANT_ID, $map[$checkout_id])) {
            return $map[$checkout_id];
        }
        return '';
    }

    /**
     * Bind a checkout to its order and the merchant that created it.
     *
     * @param WC_Order $order       Order.
     * @param string   $checkout_id Checkout id.
     * @param string   $merchant    Merchant id.
     */
    public static function link_checkout($order, $checkout_id, $merchant) {
        if (!in_array($checkout_id, self::checkout_ids($order), true)) {
            $order->add_meta_data(self::META_CHECKOUT_REF, $checkout_id, false);
        }
        $map = $order->get_meta(self::META_CHECKOUTS, true);
        $map = is_array($map) ? $map : array();
        $map[$checkout_id] = $merchant;
        $order->update_meta_data(self::META_CHECKOUTS, $map);
    }

    /**
     * Apply a verified checkout to its order. Caller holds the order lease and saves nothing else.
     *
     * @param WC_Order $order    Order (freshly read).
     * @param array    $checkout Validated checkout from GET /v1/checkouts/{id}.
     * @return array{result:string,status:int,message:string}
     */
    public static function apply($order, array $checkout) {
        $checkout_id = $checkout['id'];
        if (!self::is_gateway($order->get_payment_method()) || !in_array($checkout_id, self::checkout_ids($order), true)) {
            return self::outcome('mismatch', 409, 'The checkout does not belong to this order.');
        }
        $request = $order->get_meta(self::META_REQUEST, true);
        // What this store asked to be paid, in the order's own currency (requests from before 1.2.0 were always US dollars).
        // The same currency on both sides: amounts in different currencies are never compared.
        $asked = is_array($request) && isset($request['currency']) && is_string($request['currency']) ? $request['currency'] : Caravel_Pay_Currency::USD;
        $expected = is_array($request) && isset($request['amount']) ? Caravel_Pay_Currency::amount((string) $request['amount'], $asked) : null;
        if (null === $expected || $checkout['amount'] !== $expected || $checkout['currency'] !== $asked) {
            return self::outcome('mismatch', 409, 'The checkout amount does not match this order.');
        }
        $current = (string) $order->get_meta(self::META_CHECKOUT, true);
        $is_current = $current === $checkout_id;
        // Test mode (1.2.11): a test checkout never completes an order (Caravel_Pay_Test::apply).
        if (!empty($checkout['test'])) {
            return Caravel_Pay_Test::apply($order, $checkout, $is_current);
        }
        $status = $checkout['status'];
        $previous = (string) $order->get_meta(self::META_STATUS, true);
        $order_status = $order->get_status();
        $changed = $previous !== $status . ($is_current ? '' : '@' . $checkout_id);

        if ('paid' === $status) {
            return self::paid($order, $checkout, $expected, $asked);
        }
        if (!$is_current && in_array($status, array('awaiting_payment', 'confirming', 'expired'), true)) {
            // An older attempt that was replaced by a newer checkout: nothing to change.
            return self::outcome('ignored', 200, 'Older checkout; the order follows its newest checkout.');
        }
        if ($order->is_paid() || !in_array($order_status, array('pending', 'failed', 'on-hold', 'cancelled'), true)) {
            if ($changed && in_array($status, array('underpaid', 'review'), true)) {
                /* translators: 1: checkout id, 2: status */
                $order->add_order_note(sprintf(__('Caravel Pay checkout %1$s is now "%2$s". The order status was left unchanged; please review the payment.', 'caravel-pay'), $checkout_id, $status));
                self::remember_status($order, $status, $is_current, $checkout_id);
            }
            return self::outcome('unchanged', 200, 'Order already settled.');
        }
        switch ($status) {
            case 'underpaid':
                $paid = isset($checkout['paid_amount']) ? $checkout['paid_amount'] : '';
                $paid_before = (string) $order->get_meta(self::META_PAID_AMOUNT, true);
                $order->update_meta_data(self::META_PAID_AMOUNT, $paid);
                // paid_amount is in US dollars and counts up to what the buyer was charged: the fee-inclusive total
                // when the buyer pays a fee, else the order total in US dollars (converted for another currency,
                // whose own total is shown beside it).
                $target = isset($checkout['buyer_total_estimate']) ? $checkout['buyer_total_estimate'] : (Caravel_Pay_Currency::USD === $asked ? $expected : (isset($checkout['usd_amount']) ? $checkout['usd_amount'] : '?'));
                if (Caravel_Pay_Currency::USD !== $asked) {
                    $target .= ' (' . $expected . ' ' . $asked . ')';
                }
                $payout = isset($checkout['payout']) && is_array($checkout['payout']) ? $checkout['payout'] : null;
                $tx = is_array($payout) && isset($payout['tx_hash']) ? (string) $payout['tx_hash'] : '';
                $known = $order->get_meta(self::META_PAYOUT, true);
                $known_tx = is_array($known) && isset($known['tx_hash']) ? (string) $known['tx_hash'] : '';
                $amount = '' !== $paid ? $paid : '0.00';
                if ('' !== $tx && isset($payout['amount'], $payout['asset'])) {
                    // The same transfer again (checkout.underpaid, then checkout.shortfall, then a retry) adds nothing.
                    if ($tx === $known_tx) {
                        break;
                    }
                    /* translators: 1: US dollars received, 2: US dollars to pay (for another currency followed by the order total in it), 3: checkout id, 4: payout amount, 5: payout asset, 6: transaction hash */
                    $note = sprintf(__('Caravel Pay: underpaid. $%1$s of $%2$s arrived (checkout %3$s). %4$s %5$s was paid to your wallet (tx %6$s). Ask the buyer for the difference, or refund them from your own wallet.', 'caravel-pay'), $amount, $target, $checkout_id, $payout['amount'], $payout['asset'], $tx);
                    $order->update_meta_data(self::META_PAYOUT, $payout);
                    $tx_url = Caravel_Pay_API::explorer_url($tx, $payout['asset']);
                    if ('' !== $tx_url) {
                        $order->update_meta_data(self::META_TX_URL, $tx_url);
                    }
                } elseif ($changed || $paid !== $paid_before || 'failed' !== $order_status) {
                    /* translators: 1: US dollars received, 2: US dollars to pay (for another currency followed by the order total in it), 3: checkout id */
                    $note = sprintf(__('Caravel Pay: underpaid. $%1$s of $%2$s arrived (checkout %3$s). The order is marked failed. If $0.50 or more arrived ($5 on Ethereum), it is paid to your wallet minus the 2%% fee; smaller amounts are not paid out. Ask the buyer for the difference, or refund them from your own wallet.', 'caravel-pay'), $amount, $target, $checkout_id);
                } else {
                    break;
                }
                // Below the acceptance line the order is Failed, never paid. A later top-up that meets the line still completes (Failed is completable).
                self::fail($order, $note, $order_status);
                break;
            case 'review':
                if ($changed || 'on-hold' !== $order_status) {
                    /* translators: %s: checkout id */
                    $note = sprintf(__('Caravel Pay: the payment for checkout %s needs a manual review (for example a payment after expiry or in a token that is not credited automatically). Keep the order on hold; a follow-up webhook arrives if it is resolved.', 'caravel-pay'), $checkout_id);
                    self::hold($order, $note, $order_status);
                }
                break;
            case 'expired':
                if (in_array($order_status, self::OPEN, true)) {
                    /**
                     * Filters whether an unpaid order is cancelled when its Caravel Pay checkout expires.
                     *
                     * Return false to leave the order pending, like most other payment methods: WooCommerce's
                     * "Hold stock" setting then cancels unpaid orders, and a buyer who pays the order again gets a
                     * new checkout. A payment that still reaches the expired checkout completes the order either way.
                     *
                     * @since 1.2.5
                     * @param bool     $cancel      Cancel now (default true).
                     * @param WC_Order $order       The order.
                     * @param string   $checkout_id The expired checkout.
                     */
                    if (apply_filters('caravel_pay_cancel_expired_order', true, $order, $checkout_id)) {
                        /* translators: %s: checkout id */
                        $order->update_status('cancelled', sprintf(__('Caravel Pay checkout %s expired without payment.', 'caravel-pay'), $checkout_id));
                    } elseif ($changed) {
                        /* translators: %s: checkout id */
                        $order->add_order_note(sprintf(__('Caravel Pay checkout %s expired without payment. The order was left pending: if the buyer pays it again, a new checkout starts.', 'caravel-pay'), $checkout_id));
                    }
                } elseif ($changed && 'cancelled' !== $order_status) {
                    /* translators: %s: checkout id */
                    $order->add_order_note(sprintf(__('Caravel Pay checkout %s expired. The order is on hold, so it was not cancelled.', 'caravel-pay'), $checkout_id));
                }
                break;
            case 'confirming':
                if ($changed) {
                    $order->add_order_note(__('Caravel Pay detected a payment and is waiting for confirmation. Don\'t ship yet.', 'caravel-pay'));
                }
                break;
            default:
                break;
        }
        self::remember_status($order, $status, $is_current, $checkout_id);
        return self::outcome('applied', 200, $status);
    }

    /**
     * paid: complete the order once, from pending, failed, on-hold or cancelled (expired → paid).
     *
     * @param WC_Order $order    Order.
     * @param array    $checkout Checkout.
     * @param string   $expected Checkout amount.
     * @return array
     */
    private static function paid($order, array $checkout, $expected, $asked = Caravel_Pay_Currency::USD) {
        $checkout_id = $checkout['id'];
        $payout = isset($checkout['payout']) ? $checkout['payout'] : null;
        $tx_hash = is_array($payout) ? $payout['tx_hash'] : '';
        $tx_url = Caravel_Pay_API::explorer_url($tx_hash, is_array($payout) ? $payout['asset'] : '');
        $previous = (string) $order->get_meta(self::META_STATUS, true);
        $paid_before = self::paid_checkouts($order);
        // An order paid or held before 1.2.9 has no list of paid checkouts. 1.2.10: the checkout it had then, its newest,
        // stands for the one that paid it, so another checkout is told apart even without a transaction id.
        $current = (string) $order->get_meta(self::META_CHECKOUT, true);
        $legacy = !$paid_before && 'paid' === $previous && '' !== $current;
        $double_note = function () use ($checkout_id, $payout, $tx_url, $checkout) {
            /* translators: 1: checkout id, 2: payout note */
            return sprintf(__('Caravel Pay checkout %1$s was paid, but this order was already paid. Check for a double payment. %2$s', 'caravel-pay'), $checkout_id, self::payout_note($payout, $tx_url, isset($checkout['payouts']) ? $checkout['payouts'] : array()));
        };
        if ($order->is_paid()) {
            $transaction = (string) $order->get_transaction_id();
            // The same payment again: a checkout already recorded as paid, or the transaction that completed the order.
            // Orders paid before 1.2.9 have no list; without a transaction id, only the order's own checkout is the same.
            $known = in_array($checkout_id, $paid_before, true) || ('' !== $tx_hash && $transaction === $tx_hash)
                || (!$paid_before && ('paid@' . $checkout_id === $previous || ('paid' === $previous && '' === $transaction && $checkout_id === $current)));
            if (!$known) {
                $order->add_order_note($double_note());
                self::remember_status($order, 'paid', true, $checkout_id);
                if ($legacy && '' === $transaction) {
                    self::remember_paid($order, $current);
                }
            }
            self::remember_paid($order, $checkout_id);
            return self::outcome('unchanged', 200, 'Order already paid.');
        }
        $order_status = $order->get_status();
        if (!in_array($order_status, self::COMPLETABLE, true)) {
            /* translators: 1: checkout id, 2: order status, 3: payout note */
            $order->add_order_note(sprintf(__('Caravel Pay checkout %1$s was paid while the order is "%2$s". The status was left unchanged; please review. %3$s', 'caravel-pay'), $checkout_id, $order_status, self::payout_note($payout, $tx_url, isset($checkout['payouts']) ? $checkout['payouts'] : array())));
            self::remember_status($order, 'paid', true, $checkout_id);
            self::remember_paid($order, $checkout_id);
            return self::outcome('unchanged', 200, 'Order not completable.');
        }
        // 1.2.10: another checkout of this order has paid already, while the order waits (held for a changed total, for
        // example). This one is a second payment: the order is not completed on top of it, it is held with the
        // double-payment note, once.
        if (array_diff($paid_before, array($checkout_id)) || ($legacy && $checkout_id !== $current)) {
            if (in_array($checkout_id, $paid_before, true)) {
                return self::outcome('unchanged', 200, 'Second payment for this order, already noted.');
            }
            self::hold($order, $double_note(), $order_status);
            self::remember_status($order, 'paid', true, $checkout_id);
            if ($legacy) {
                self::remember_paid($order, $current);
            }
            self::remember_paid($order, $checkout_id);
            return self::outcome('held', 200, 'Second payment for this order.');
        }
        $total = Caravel_Pay_Currency::amount((string) $order->get_total(), $asked);
        if ($total !== $expected || strtoupper((string) $order->get_currency()) !== $asked) {
            /* translators: 1: amount paid, 2: order total, 3: payout note */
            $note = sprintf(__('Caravel Pay received $%1$s, but the order total is now %2$s. The order was put on hold instead of being completed; check it before shipping. %3$s', 'caravel-pay'), Caravel_Pay_Currency::USD === $asked ? $expected : (isset($checkout['usd_amount']) ? $checkout['usd_amount'] : '?') . ' (' . $expected . ' ' . $asked . ')', (string) $order->get_total() . ' ' . $order->get_currency(), self::payout_note($payout, $tx_url, isset($checkout['payouts']) ? $checkout['payouts'] : array()));
            self::hold($order, $note, $order_status);
            self::remember_status($order, 'paid', true, $checkout_id);
            self::remember_paid($order, $checkout_id);
            return self::outcome('held', 200, 'Order total changed.');
        }
        if (is_array($payout)) {
            $order->update_meta_data(self::META_PAYOUT, $payout);
        }
        if ('' !== $tx_url) {
            $order->update_meta_data(self::META_TX_URL, $tx_url);
        }
        self::remember_status($order, 'paid', true, $checkout_id);
        self::remember_paid($order, $checkout_id);
        $order->save();
        // WooCommerce completes payment from pending, failed, on-hold and cancelled; make sure a
        // filtered list can't silently skip an expired → paid order.
        $allow = function ($statuses, $candidate = null) use ($order) {
            if (is_object($candidate) && method_exists($candidate, 'get_id') && $candidate->get_id() === $order->get_id()) {
                $statuses = array_values(array_unique(array_merge((array) $statuses, self::COMPLETABLE)));
            }
            return $statuses;
        };
        add_filter('woocommerce_valid_order_statuses_for_payment_complete', $allow, PHP_INT_MAX, 2);
        try {
            $completed = $order->payment_complete($tx_hash);
        } finally {
            remove_filter('woocommerce_valid_order_statuses_for_payment_complete', $allow, PHP_INT_MAX);
        }
        if (!$completed || !$order->is_paid()) {
            return self::outcome('failed', 503, 'WooCommerce could not complete the payment.');
        }
        /* translators: 1: checkout id, 2: payout note */
        $order->add_order_note(sprintf(__('Caravel Pay payment confirmed (checkout %1$s). %2$s', 'caravel-pay'), $checkout_id, self::payout_note($payout, $tx_url, isset($checkout['payouts']) ? $checkout['payouts'] : array())));
        if ('cancelled' === $order_status) {
            $order->add_order_note(__('This order had been cancelled after its checkout expired; the payment arrived late and completed it.', 'caravel-pay'));
        }
        // 1.2.15: the settings page's first-order box and review request count the store's paid orders.
        Caravel_Pay_Onboarding::record_paid($order);
        return self::outcome('completed', 200, 'paid');
    }

    /**
     * @param array|null $payout Payout object.
     * @param string     $tx_url Explorer link.
     * @return string HTML-safe note text.
     */
    public static function payout_note($payout, $tx_url, $all = array()) {
        if (!is_array($payout)) {
            return __('Payout details are not available yet.', 'caravel-pay');
        }
        $notes = array();
        foreach (count($all) > 1 ? $all : array($payout) as $item) {
            $url = Caravel_Pay_API::explorer_url($item['tx_hash'], $item['asset']);
            /* translators: 1: amount, 2: asset */
            $text = sprintf(__('Payout: %1$s %2$s to your wallet.', 'caravel-pay'), esc_html($item['amount']), esc_html($item['asset']));
            $link = '' !== $url ? '<a href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">' . esc_html($item['tx_hash']) . '</a>' : esc_html($item['tx_hash']);
            /* translators: %s: transaction link */
            $notes[] = $text . ' ' . sprintf(__('Transaction: %s', 'caravel-pay'), $link);
        }
        return implode(' ', $notes);
    }

    /**
     * @param WC_Order $order        Order.
     * @param string   $note         Note.
     * @param string   $order_status Current status.
     */
    private static function hold($order, $note, $order_status) {
        if ('on-hold' === $order_status) {
            $order->add_order_note($note);
        } else {
            $order->update_status('on-hold', $note);
        }
    }

    /**
     * Underpaid below the acceptance line: Failed, with a note. Already Failed: the note only.
     *
     * @param WC_Order $order        Order.
     * @param string   $note         Note.
     * @param string   $order_status Current status.
     */
    private static function fail($order, $note, $order_status) {
        if ('failed' === $order_status) {
            $order->add_order_note($note);
        } else {
            $order->update_status('failed', $note);
        }
    }

    /**
     * @param WC_Order $order       Order.
     * @param string   $status      Checkout status.
     * @param bool     $is_current  Whether it is the order's newest checkout.
     * @param string   $checkout_id Checkout id.
     */
    private static function remember_status($order, $status, $is_current, $checkout_id) {
        $order->update_meta_data(self::META_STATUS, $status . ($is_current ? '' : '@' . $checkout_id));
    }

    /**
     * The checkouts of this order that were paid (empty for orders paid before 1.2.9).
     *
     * @param WC_Order $order Order.
     * @return string[]
     */
    private static function paid_checkouts($order) {
        $ids = $order->get_meta(self::META_PAID_CHECKOUTS, true);
        return is_array($ids) ? array_values(array_filter($ids, 'is_string')) : array();
    }

    /**
     * @param WC_Order $order       Order.
     * @param string   $checkout_id A paid checkout of this order.
     */
    private static function remember_paid($order, $checkout_id) {
        $ids = self::paid_checkouts($order);
        if (!in_array($checkout_id, $ids, true)) {
            $ids[] = $checkout_id;
            $order->update_meta_data(self::META_PAID_CHECKOUTS, $ids);
        }
    }

    /**
     * @param string $result  Result.
     * @param int    $status  HTTP status for the webhook response.
     * @param string $message Log text.
     * @return array
     */
    private static function outcome($result, $status, $message) {
        return array('result' => $result, 'status' => $status, 'message' => $message);
    }

    /**
     * Keep the last few event ids on the order for support.
     *
     * @param WC_Order $order    Order.
     * @param string   $event_id Event id.
     * @param string   $type     Event type.
     */
    public static function record_event($order, $event_id, $type) {
        $events = $order->get_meta(self::META_EVENTS, true);
        $events = is_array($events) ? $events : array();
        $events[$event_id] = array('type' => $type, 'at' => gmdate('Y-m-d\TH:i:s\Z'));
        if (count($events) > 20) {
            $events = array_slice($events, -20, null, true);
        }
        $order->update_meta_data(self::META_EVENTS, $events);
    }
}
