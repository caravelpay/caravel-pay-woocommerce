<?php
/**
 * The separate "Revolut" checkout choice (since 1.2.6): its settings, Caravel Pay's public list of Revolut
 * countries, and the payment-page link opened on Revolut.
 *
 * @package CaravelPay
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The Revolut choice creates the same Caravel Pay checkout as the main choice: same merchant, payout wallet, fee
 * settings, webhooks and order handling. Only the buyer's link differs: it opens the payment page on Revolut, and the
 * page then offers no other card provider.
 *
 * The choice is offered only while Caravel Pay's public list of the countries Revolut serves is current
 * (GET /api/v1/provider-country-policies: no credentials and no order or buyer data are sent; cached for 10 minutes,
 * a failed read for 1 minute) and the buyer's billing country, when it is known, is on that list. An unknown country
 * does not hide it. Caravel Pay checks the buyer's country again on the payment page.
 */
final class Caravel_Pay_Revolut {
    const OPTION = 'woocommerce_caravel_pay_revolut_settings';
    /** The payment-page route the link opens on. */
    const PROVIDER = 'revolut';
    const POLICY_PATH = '/api/v1/provider-country-policies';
    const MAX_BYTES = 16384;
    const CACHE_SECONDS = 600;
    const FAILURE_SECONDS = 60;
    /** A country list older than this is not current, whatever it says about itself. */
    const MAX_AGE = 86400;
    /** Clock skew tolerated for timestamps from the future. */
    const SKEW = 300;

    /**
     * Saved settings of the Revolut choice.
     *
     * @return array
     */
    public static function settings() {
        $settings = get_option(self::OPTION, array());
        return is_array($settings) ? $settings : array();
    }

    /**
     * A checkout URL opened on Revolut: the same URL with provider=revolut (any other provider value is replaced).
     *
     * @param string $url Checkout URL.
     * @return string
     */
    public static function pin_url($url) {
        $url = (string) $url;
        if ('' === $url) {
            return '';
        }
        $fragment = '';
        $at = strpos($url, '#');
        if (false !== $at) {
            $fragment = substr($url, $at);
            $url = substr($url, 0, $at);
        }
        $parts = explode('?', $url, 2);
        $query = array();
        foreach (isset($parts[1]) ? explode('&', $parts[1]) : array() as $pair) {
            $name = explode('=', $pair, 2);
            if ('' !== $pair && 'provider' !== strtolower(urldecode($name[0]))) {
                $query[] = $pair;
            }
        }
        $query[] = 'provider=' . self::PROVIDER;
        return $parts[0] . '?' . implode('&', $query) . $fragment;
    }

    /**
     * The sentence added to the "checkout created" order note of a Revolut order ('' for other orders).
     *
     * @param WC_Order $order Order.
     * @return string
     */
    public static function order_note($order) {
        if (!is_object($order) || Caravel_Pay_Orders::REVOLUT_ID !== $order->get_payment_method()) {
            return '';
        }
        return __('Checkout choice: Revolut (the payment page offers Revolut only).', 'caravel-pay');
    }

    /**
     * A minimum order total as entered: up to two decimals, "." or "," as the separator. '' for none or invalid.
     *
     * @param mixed $value Value.
     * @return string Two-decimal amount, or ''.
     */
    public static function parse_minimum($value) {
        $value = str_replace(',', '.', trim((string) $value));
        $cents = '' === $value ? null : Caravel_Pay_API::cents($value);
        if (null === $cents || '' === ltrim($cents, '0')) {
            return '';
        }
        return Caravel_Pay_API::normalize_usd($value);
    }

    /**
     * The saved minimum order total in the store currency ('' for none).
     *
     * @return string
     */
    public static function minimum() {
        $settings = self::settings();
        return self::parse_minimum(isset($settings['min_amount']) ? $settings['min_amount'] : '');
    }

    /**
     * Whether a total reaches the minimum. No minimum: always. An unreadable total: no.
     *
     * @param mixed       $total   Cart or order total.
     * @param string|null $minimum Minimum; the saved one when null.
     * @return bool
     */
    public static function meets_minimum($total, $minimum = null) {
        $minimum = null === $minimum ? self::minimum() : (string) $minimum;
        if ('' === $minimum) {
            return true;
        }
        if (!is_numeric($total)) {
            return false;
        }
        return (int) round((float) $total * 100) >= (int) Caravel_Pay_API::cents($minimum);
    }

    /**
     * The current Revolut country list, or null when there is none (not configured, unreachable, malformed or stale).
     *
     * @param int|null $now Unix time.
     * @return array{allowed:string[],expires_at:int}|null
     */
    public static function policy($now = null) {
        $now = null === $now ? time() : (int) $now;
        $base = Caravel_Pay_API::base();
        if ('' === $base) {
            return null;
        }
        $key = 'caravel_pay_revolut_countries_' . substr(hash('sha256', $base), 0, 24);
        $cached = get_transient($key);
        if (is_array($cached) && array_key_exists('raw', $cached)) {
            $raw = $cached['raw'];
        } else {
            $raw = self::fetch($base);
            set_transient($key, array('raw' => $raw), null === $raw ? self::FAILURE_SECONDS : self::CACHE_SECONDS);
        }
        // Freshness is checked against the clock on every read, also for a cached answer.
        return null === $raw ? null : self::parse($raw, $now);
    }

    /**
     * One unsigned read of the public list. Returns the decoded body, or null.
     *
     * @param string $base API origin.
     * @return array|null
     */
    private static function fetch($base) {
        $response = wp_remote_request($base . self::POLICY_PATH, array(
            'method' => 'GET',
            'headers' => array('Accept' => 'application/json', 'User-Agent' => 'CaravelPay-WooCommerce/' . (defined('CARAVEL_PAY_VERSION') ? CARAVEL_PAY_VERSION : '1')),
            'timeout' => 3,
            'redirection' => 0,
            'limit_response_size' => self::MAX_BYTES,
            'sslverify' => true,
        ));
        if (is_wp_error($response) || 200 !== (int) wp_remote_retrieve_response_code($response)) {
            return null;
        }
        $raw = wp_remote_retrieve_body($response);
        if (!is_string($raw) || '' === $raw || strlen($raw) > self::MAX_BYTES) {
            return null;
        }
        $json = json_decode($raw, true);
        return is_array($json) ? $json : null;
    }

    /**
     * The Revolut entry of a decoded list, if it is current. Unknown extra fields are ignored; anything malformed
     * in the fields used here rejects the list.
     *
     * @param mixed $json Decoded response.
     * @param int   $now  Unix time.
     * @return array{allowed:string[],expires_at:int}|null
     */
    public static function parse($json, $now) {
        if (!is_array($json) || !isset($json['version']) || 1 !== $json['version'] || !isset($json['revolut_policy_id']) || !is_string($json['revolut_policy_id'])
            || !isset($json['policies']) || !is_array($json['policies']) || count($json['policies']) > 32) {
            return null;
        }
        $generated = isset($json['generated_at']) ? self::time($json['generated_at']) : null;
        if (null === $generated || $generated > $now + self::SKEW || $now - $generated > self::MAX_AGE) {
            return null;
        }
        foreach ($json['policies'] as $policy) {
            if (!is_array($policy) || !isset($policy['id']) || $policy['id'] !== $json['revolut_policy_id']) {
                continue;
            }
            $verified = isset($policy['verified_at']) ? self::time($policy['verified_at']) : null;
            $expires = isset($policy['expires_at']) ? self::time($policy['expires_at']) : null;
            if (null === $verified || null === $expires || $verified > $now + self::SKEW || $now >= $expires || $now - $verified > self::MAX_AGE) {
                return null;
            }
            $allowed = isset($policy['allowed_countries']) ? $policy['allowed_countries'] : null;
            if (!is_array($allowed) || !$allowed || count($allowed) > 300) {
                return null;
            }
            foreach ($allowed as $code) {
                if (!is_string($code) || !preg_match('/^[A-Z]{2}$/D', $code)) {
                    return null;
                }
            }
            return array('allowed' => array_values(array_unique($allowed)), 'expires_at' => $expires);
        }
        return null;
    }

    /**
     * An ISO 8601 UTC timestamp ("2026-11-16T12:13:37.174Z", fractions optional) as Unix time, or null.
     *
     * @param mixed $value Value.
     * @return int|null
     */
    private static function time($value) {
        if (!is_string($value) || !preg_match('/^(\d{4})-(\d\d)-(\d\d)T(\d\d):(\d\d):(\d\d)(?:\.\d{1,6})?Z$/D', $value, $m)) {
            return null;
        }
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) $m[6] > 59) {
            return null;
        }
        return gmmktime((int) $m[4], (int) $m[5], (int) $m[6], (int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /**
     * 'available', 'mismatch' (the buyer's country is known and Revolut doesn't serve it) or 'hold' (no current list).
     *
     * @param string|null $country Buyer country (ISO 3166-1 alpha-2) or null when unknown.
     * @param int|null    $now     Unix time.
     * @return string
     */
    public static function decision($country, $now = null) {
        $policy = self::policy($now);
        if (null === $policy) {
            return 'hold';
        }
        if (!is_string($country) || !preg_match('/^[A-Z]{2}$/D', $country)) {
            return 'available';
        }
        return in_array($country, $policy['allowed'], true) ? 'available' : 'mismatch';
    }

    /**
     * The buyer's country for this check: the order's billing country when an order is being paid, else the
     * checkout's billing country. Null when unknown.
     *
     * @param WC_Order|null $order Order being paid, when known.
     * @return string|null
     */
    public static function buyer_country($order = null) {
        $country = '';
        if (is_object($order) && method_exists($order, 'get_billing_country')) {
            $country = (string) $order->get_billing_country();
        } elseif (function_exists('WC') && WC() && isset(WC()->customer) && WC()->customer && is_callable(array(WC()->customer, 'get_billing_country'))) {
            $country = (string) WC()->customer->get_billing_country();
        }
        $country = strtoupper(trim($country));
        /**
         * Filters the buyer country used to decide whether the Revolut choice is shown (null = unknown, which shows it).
         *
         * @param string|null   $country ISO 3166-1 alpha-2 code from the billing address, or null.
         * @param WC_Order|null $order   Order being paid, when known.
         */
        $country = apply_filters('caravel_pay_revolut_country', preg_match('/^[A-Z]{2}$/D', $country) ? $country : null, $order);
        return is_string($country) && preg_match('/^[A-Z]{2}$/D', $country) ? $country : null;
    }
}
