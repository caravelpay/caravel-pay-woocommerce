<?php
/**
 * Stores that don't price in US dollars.
 *
 * @package CaravelPay
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The store's own currency goes to Caravel Pay as it is. Caravel Pay converts the order to US dollars once, when the
 * checkout is created, and fixes that amount for the checkout: buyers are charged in US dollars and the store is
 * paid in USDC. The checkout keeps the order's own amount and currency and adds `usd_amount` and `fx_rate`.
 *
 * Orders are marked paid from the checkout status. The amount check compares the checkout's `amount` and `currency`
 * with what this store sent, in the store's own currency; amounts in different currencies are never compared.
 * A US dollar store sends exactly what it sent before.
 */
final class Caravel_Pay_Currency {
    const USD = 'USD';
    const MAX_BUFFER_BPS = 500;
    const RATE_TTL = 600;
    const RATE_RETRY = 120;

    /**
     * Supported currencies and their decimals.
     *
     * @return array<string,int>
     */
    public static function decimals_map() {
        return array(
            'USD' => 2, 'EUR' => 2, 'GBP' => 2, 'CAD' => 2, 'AUD' => 2, 'NZD' => 2, 'SEK' => 2, 'NOK' => 2, 'DKK' => 2, 'CHF' => 2,
            'PLN' => 2, 'CZK' => 2, 'HUF' => 2, 'RON' => 2, 'HKD' => 2, 'SGD' => 2, 'MXN' => 2, 'BRL' => 2, 'ZAR' => 2, 'ILS' => 2,
            'INR' => 2, 'THB' => 2, 'MYR' => 2, 'PHP' => 2, 'TRY' => 2, 'JPY' => 0, 'KRW' => 0,
        );
    }

    /**
     * @param mixed $currency Currency code.
     * @return bool True when checkouts can be priced in it.
     */
    public static function supported($currency) {
        $map = self::decimals_map();
        return is_string($currency) && isset($map[$currency]);
    }

    /**
     * The store's currency, upper case.
     *
     * @return string
     */
    public static function store() {
        return strtoupper((string) get_woocommerce_currency());
    }

    /**
     * An order total as the API's amount in the currency's own decimals: "49.9" → "49.90", and "5000" or "5000.00"
     * → "5000" for a currency without decimals. Null when it can't be written exactly (or the currency isn't supported).
     *
     * @param mixed  $total    Order total.
     * @param string $currency Currency code.
     * @return string|null
     */
    public static function amount($total, $currency) {
        $map = self::decimals_map();
        if (!isset($map[$currency])) {
            return null;
        }
        if (0 !== $map[$currency]) {
            return Caravel_Pay_API::normalize_usd((string) $total);
        }
        if (!preg_match('/^(0|[1-9][0-9]{0,11})(?:\.0{1,2})?$/D', (string) $total, $matches)) {
            return null;
        }
        return $matches[1];
    }

    /**
     * True for an amount that is zero in either notation.
     *
     * @param string $amount API amount.
     * @return bool
     */
    public static function is_zero($amount) {
        return '' === trim((string) $amount, '0.');
    }

    /**
     * The saved "Exchange-rate buffer" setting (a percentage) as whole basis points, 0 to 500.
     *
     * @param WC_Order|null $order Order being paid, when known.
     * @return int
     */
    public static function buffer_bps($order = null) {
        $settings = get_option('woocommerce_caravel_pay_settings', array());
        $percent = is_array($settings) && isset($settings['fx_buffer']) ? str_replace(',', '.', trim((string) $settings['fx_buffer'])) : '';
        $bps = is_numeric($percent) ? (int) round(((float) $percent) * 100) : 0;
        /**
         * Filters the exchange-rate buffer for an order, in basis points (100 is 1%).
         *
         * @param int           $bps   The saved setting.
         * @param WC_Order|null $order The order, when known.
         */
        $bps = (int) apply_filters('caravel_pay_fx_buffer_bps', $bps, $order);
        return max(0, min(self::MAX_BUFFER_BPS, $bps));
    }

    /**
     * Add the buffer to a new checkout request. Nothing is added for a US dollar order or a buffer of 0.
     *
     * @param array         $body  Request body (with `currency`).
     * @param WC_Order|null $order Order.
     * @return array
     */
    public static function apply(array $body, $order = null) {
        $bps = self::buffer_bps($order);
        if ($bps > 0 && isset($body['currency']) && self::USD !== $body['currency']) {
            $body['fx_buffer_bps'] = $bps;
        }
        return $body;
    }

    /**
     * True when the checkout the API returned is for the amount and currency the request asked for.
     *
     * @param array $body     The request that was sent.
     * @param array $checkout Validated checkout (Caravel_Pay_API::checkout()).
     * @return bool
     */
    public static function matches(array $body, array $checkout) {
        return isset($body['amount'], $body['currency'], $checkout['amount'], $checkout['currency'])
            && $body['amount'] === $checkout['amount'] && $body['currency'] === $checkout['currency'];
    }

    /**
     * US dollars for one unit of a currency, from Caravel Pay, cached for ten minutes. '' when none is at hand
     * (not connected, no confirmed rate): the buyer line then leaves the estimate out.
     *
     * @param string $currency Currency code.
     * @return string
     */
    public static function rate($currency) {
        if (!self::supported($currency) || self::USD === $currency) {
            return '';
        }
        $key = 'caravel_pay_fx_' . strtolower($currency);
        $cached = get_transient($key);
        if (is_string($cached)) {
            return 'none' === $cached ? '' : $cached;
        }
        $rate = '';
        if ('' !== Caravel_Pay_Connection::merchant_id()) {
            $quote = Caravel_Pay_API::signed('GET', '/v1/fx-quote?currency=' . $currency, null, 5);
            if (!is_wp_error($quote) && is_array($quote) && isset($quote['currency'], $quote['fx_rate']) && $quote['currency'] === $currency
                && is_string($quote['fx_rate']) && preg_match('/^[0-9]{1,9}\.[0-9]{1,18}$/D', $quote['fx_rate']) && (float) $quote['fx_rate'] > 0) {
                $rate = $quote['fx_rate'];
            }
        }
        // A missing rate is remembered briefly too, so a checkout page never waits for it on every load.
        set_transient($key, '' === $rate ? 'none' : $rate, '' === $rate ? self::RATE_RETRY : self::RATE_TTL);
        return $rate;
    }

    /**
     * About what a total is in US dollars right now ("48.60"), or '' without a rate. An estimate for the buyer line;
     * the exact amount is fixed when the checkout is created.
     *
     * @param mixed         $total    Total in the store currency.
     * @param string        $currency Currency code.
     * @param WC_Order|null $order    Order, when known.
     * @return string
     */
    public static function estimate($total, $currency, $order = null) {
        $rate = self::rate($currency);
        if ('' === $rate || !is_numeric($total) || (float) $total <= 0) {
            return '';
        }
        $usd = (float) $total * (float) $rate * (1 + self::buffer_bps($order) / 10000);
        return is_finite($usd) && $usd > 0 ? number_format(round($usd, 2), 2, '.', '') : '';
    }

    /**
     * The line buyers see under the payment method in a store that doesn't price in US dollars. '' for a US dollar store.
     *
     * @param string|null $currency Currency; the store currency when null.
     * @param mixed       $total    Cart or order total in that currency, when known.
     * @return string
     */
    public static function buyer_notice($currency = null, $total = null) {
        $currency = null === $currency ? self::store() : $currency;
        $text = '';
        if (self::USD !== $currency && self::supported($currency)) {
            $estimate = null === $total ? '' : self::estimate($total, $currency);
            $text = '' !== $estimate
                /* translators: %s: amount in US dollars */
                ? sprintf(__('You\'ll be charged in US dollars: about $%s. You see the exact amount before you pay.', 'caravel-pay'), $estimate)
                : __('You\'ll be charged in US dollars. You see the exact amount before you pay.', 'caravel-pay');
        }
        /**
         * Filters the currency line shown to buyers at checkout ('' to show none).
         *
         * @param string $text     Notice text.
         * @param string $currency Store currency.
         */
        return (string) apply_filters('caravel_pay_currency_notice', $text, $currency);
    }

    /**
     * A sentence for the order note written when a checkout is created. '' for a US dollar checkout.
     *
     * @param array $checkout Validated checkout.
     * @return string
     */
    public static function order_note(array $checkout) {
        if (!isset($checkout['currency'], $checkout['usd_amount'], $checkout['fx_rate']) || self::USD === $checkout['currency']) {
            return '';
        }
        /* translators: 1: order amount, 2: currency code, 3: amount in US dollars, 4: exchange rate */
        return sprintf(__('Currency: %1$s %2$s is charged as $%3$s (1 %2$s = %4$s USD, fixed for this checkout).', 'caravel-pay'), $checkout['amount'], $checkout['currency'], $checkout['usd_amount'], $checkout['fx_rate']);
    }

    /**
     * The total at checkout, for the estimate: the order being paid on the pay-for-order page, else the cart.
     *
     * @return string|null
     */
    public static function checkout_total() {
        if (function_exists('WC') && WC() && isset(WC()->cart) && WC()->cart && is_callable(array(WC()->cart, 'get_total'))) {
            $total = WC()->cart->get_total('edit');
            if (is_numeric($total) && (float) $total > 0) {
                return (string) $total;
            }
        }
        return null;
    }
}
