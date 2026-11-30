<?php
/**
 * Caravel Pay API client: base URL, request signing and transport.
 *
 * @package CaravelPay
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Talks to the Caravel Pay API. The base URL comes from code only (default, the
 * CARAVEL_PAY_API_BASE constant, or the `caravel_pay_api_base` filter), never from a browser.
 */
final class Caravel_Pay_API {
    const DEFAULT_BASE = 'https://api.caravelpay.app';
    const MAX_RESPONSE = 65536;
    const CHECKOUT_ID = '/^chk_[A-Za-z0-9_-]{4,128}$/D';
    const MERCHANT_ID = '/^mch_[A-Za-z0-9]{4,64}$/D';

    /**
     * The API origin, or '' when the configured value is unsafe.
     *
     * @return string
     */
    public static function base() {
        $base = defined('CARAVEL_PAY_API_BASE') ? (string) constant('CARAVEL_PAY_API_BASE') : self::DEFAULT_BASE;
        /**
         * Filters the Caravel Pay API origin (for staging). HTTPS only, except loopback.
         *
         * @param string $base API origin, for example https://api.caravelpay.app.
         */
        $base = rtrim(trim((string) apply_filters('caravel_pay_api_base', $base)), '/');
        return self::valid_base($base) ? $base : '';
    }

    /**
     * An origin only: https, or http on loopback for local staging. No path, credentials, query or fragment.
     *
     * @param string $base Candidate origin.
     * @return bool
     */
    public static function valid_base($base) {
        $parts = wp_parse_url((string) $base);
        if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return false;
        }
        if (isset($parts['path']) && '' !== $parts['path'] && '/' !== $parts['path']) {
            return false;
        }
        $scheme = strtolower(isset($parts['scheme']) ? $parts['scheme'] : '');
        return 'https' === $scheme || ('http' === $scheme && self::is_loopback($parts['host']));
    }

    /**
     * @param string $host Host name.
     * @return bool
     */
    public static function is_loopback($host) {
        return in_array(strtolower((string) $host), array('localhost', '127.0.0.1', '[::1]', '::1'), true);
    }

    /**
     * Lowercase hex HMAC-SHA256 over "timestamp\nMETHOD\npath\nbody", keyed with the secret as ASCII.
     * `path` is the request path plus its query string, if any.
     *
     * @param string $secret    Merchant secret.
     * @param string $timestamp Unix seconds.
     * @param string $method    HTTP method.
     * @param string $path      Path (and query).
     * @param string $body      Raw body ('' for GET).
     * @return string
     */
    public static function signature($secret, $timestamp, $method, $path, $body) {
        return hash_hmac('sha256', (string) $timestamp . "\n" . strtoupper((string) $method) . "\n" . (string) $path . "\n" . (string) $body, (string) $secret);
    }

    /**
     * Signed request with the stored credentials.
     *
     * @param string     $method  GET or POST.
     * @param string     $path    API path such as /v1/checkouts.
     * @param array|null $data     JSON body.
     * @param int        $timeout  Seconds.
     * @param string     $merchant Merchant id whose credentials sign the request ('' = the current one).
     *                             Checkouts keep using the merchant that created them, within its 7 days.
     * @return array|WP_Error Decoded JSON object, or an error carrying {status, code, param, retry_after}.
     */
    public static function signed($method, $path, $data = null, $timeout = 15, $merchant = '') {
        $merchant = '' === $merchant ? Caravel_Pay_Connection::merchant_id() : (string) $merchant;
        $secret = Caravel_Pay_Connection::secret_for($merchant);
        if ('' === $merchant || '' === $secret) {
            return new WP_Error('caravel_pay_not_connected', __('This store is not connected to Caravel Pay yet.', 'caravel-pay'), array('status' => 0, 'code' => 'not_connected'));
        }
        // A plain path under /v1/. The one query this plugin sends is the exchange-rate quote; its query string is signed with it.
        if (!preg_match('#^/v1/(?:[A-Za-z0-9_./-]+|fx-quote\?currency=[A-Z]{3})$#D', (string) $path)) {
            return new WP_Error('caravel_pay_invalid_request', __('Invalid Caravel Pay request.', 'caravel-pay'), array('status' => 0, 'code' => 'invalid_path'));
        }
        $body = null === $data ? '' : wp_json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (false === $body) {
            return new WP_Error('caravel_pay_invalid_request', __('The Caravel Pay request could not be encoded.', 'caravel-pay'), array('status' => 0, 'code' => 'encoding'));
        }
        $timestamp = (string) time();
        $headers = array(
            'Caravel-Merchant' => $merchant,
            'Caravel-Timestamp' => $timestamp,
            'Caravel-Signature' => self::signature($secret, $timestamp, $method, $path, $body),
        );
        return self::send($method, $path, $body, $headers, $timeout);
    }

    /**
     * Unsigned POST /v1/connect.
     *
     * @param array $payload Connect request.
     * @param int   $timeout Seconds.
     * @return array|WP_Error
     */
    public static function connect(array $payload, $timeout = 30) {
        $body = wp_json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (false === $body) {
            return new WP_Error('caravel_pay_invalid_request', __('The Caravel Pay request could not be encoded.', 'caravel-pay'), array('status' => 0, 'code' => 'encoding'));
        }
        return self::send('POST', '/v1/connect', $body, array(), $timeout);
    }

    /**
     * @param string $method  Method.
     * @param string $path    Path.
     * @param string $body    Raw body.
     * @param array  $headers Extra headers.
     * @param int    $timeout Seconds.
     * @return array|WP_Error
     */
    private static function send($method, $path, $body, array $headers, $timeout) {
        $base = self::base();
        if ('' === $base) {
            return new WP_Error('caravel_pay_not_configured', __('The Caravel Pay API address is not valid.', 'caravel-pay'), array('status' => 0, 'code' => 'invalid_api_base'));
        }
        $headers['Accept'] = 'application/json';
        $headers['User-Agent'] = 'CaravelPay-WooCommerce/' . (defined('CARAVEL_PAY_VERSION') ? CARAVEL_PAY_VERSION : '1');
        if ('' !== $body) {
            $headers['Content-Type'] = 'application/json';
        }
        $response = wp_remote_request($base . $path, array(
            'method' => strtoupper($method),
            'headers' => $headers,
            'body' => '' === $body ? null : $body,
            'timeout' => $timeout,
            'redirection' => 0,
            'limit_response_size' => self::MAX_RESPONSE,
            'sslverify' => true,
        ));
        if (is_wp_error($response)) {
            return new WP_Error('caravel_pay_unreachable', __('Caravel Pay could not be reached. Please try again.', 'caravel-pay'), array('status' => 0, 'code' => 'network'));
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        $raw = wp_remote_retrieve_body($response);
        $decoded = is_string($raw) && strlen($raw) <= self::MAX_RESPONSE ? json_decode($raw, true) : null;
        if ($status >= 200 && $status < 300 && is_array($decoded)) {
            return $decoded;
        }
        $error = is_array($decoded) && isset($decoded['error']) && is_array($decoded['error']) ? $decoded['error'] : array();
        $code = isset($error['code']) && is_string($error['code']) && preg_match('/^[a-z0-9_]{1,64}$/D', $error['code']) ? $error['code'] : ($status >= 500 ? 'server_error' : 'http_' . $status);
        $message = isset($error['message']) && is_string($error['message']) ? self::clean_text($error['message']) : '';
        $param = isset($error['param']) && is_string($error['param']) ? self::clean_text($error['param']) : '';
        $retry = wp_remote_retrieve_header($response, 'retry-after');
        return new WP_Error('caravel_pay_api_error', '' !== $message ? $message : sprintf(/* translators: %s: error code */ __('Caravel Pay returned an error (%s).', 'caravel-pay'), $code), array(
            'status' => $status,
            'code' => $code,
            'param' => $param,
            'retry_after' => is_string($retry) && preg_match('/^[0-9]{1,6}$/D', $retry) ? (int) $retry : null,
        ));
    }

    /**
     * Service text shown to the merchant: plain, single line, bounded.
     *
     * @param string $text Text.
     * @return string
     */
    private static function clean_text($text) {
        $text = trim(preg_replace('/\s+/', ' ', wp_strip_all_tags($text)));
        return function_exists('mb_substr') ? mb_substr($text, 0, 300) : substr($text, 0, 300);
    }

    /**
     * The `{error: {code}}` code of a failed call, 'network' for transport failures.
     *
     * @param WP_Error $error Error.
     * @return string
     */
    public static function error_code($error) {
        $data = is_wp_error($error) ? $error->get_error_data() : null;
        return is_array($data) && isset($data['code']) ? (string) $data['code'] : 'unknown';
    }

    /**
     * @param WP_Error $error Error.
     * @return int HTTP status, 0 for transport failures.
     */
    public static function error_status($error) {
        $data = is_wp_error($error) ? $error->get_error_data() : null;
        return is_array($data) && isset($data['status']) ? (int) $data['status'] : 0;
    }

    /**
     * Exact cents as a digit string, without floating point.
     *
     * @param string $amount Decimal amount.
     * @return string|null
     */
    public static function cents($amount) {
        if (!is_string($amount) || !preg_match('/^(0|[1-9][0-9]{0,12})(?:\.([0-9]{1,2}))?$/D', $amount, $matches)) {
            return null;
        }
        return $matches[1] . str_pad(isset($matches[2]) ? $matches[2] : '', 2, '0');
    }

    /**
     * A WooCommerce total as a two-decimal USD string ("49.9" → "49.90").
     *
     * @param string $amount Amount.
     * @return string|null
     */
    public static function normalize_usd($amount) {
        $cents = self::cents((string) $amount);
        if (null === $cents) {
            return null;
        }
        $cents = str_pad(ltrim($cents, '0'), 3, '0', STR_PAD_LEFT);
        return substr($cents, 0, -2) . '.' . substr($cents, -2);
    }

    /**
     * A Polygon/EVM address, as entered (the API checks its checksum). Null when malformed or zero.
     *
     * @param mixed $value Candidate.
     * @return string|null
     */
    public static function address($value) {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        return preg_match('/^0x[a-fA-F0-9]{40}$/D', $value) && !preg_match('/^0x0{40}$/iD', $value) ? $value : null;
    }

    /**
     * A checkout object from the API, validated. Null when malformed.
     *
     * @param mixed $value Decoded JSON.
     * @return array|null
     */
    public static function checkout($value) {
        $statuses = array('awaiting_payment', 'confirming', 'paid', 'underpaid', 'expired', 'review');
        if (!is_array($value) || !is_string(isset($value['id']) ? $value['id'] : null) || !preg_match(self::CHECKOUT_ID, $value['id'])
            || !in_array(isset($value['status']) ? $value['status'] : null, $statuses, true)
            || !is_string(isset($value['amount']) ? $value['amount'] : null) || !is_string(isset($value['currency']) ? $value['currency'] : null)
            || !Caravel_Pay_Currency::supported($value['currency']) || Caravel_Pay_Currency::amount($value['amount'], $value['currency']) !== $value['amount']) {
            return null;
        }
        $checkout = array('id' => $value['id'], 'status' => $value['status'], 'amount' => $value['amount'], 'currency' => $value['currency']);
        // Another currency: the order total in US dollars and the rate, both fixed when the checkout was created.
        // A US dollar checkout carries neither; a converted one always carries both.
        $converted = Caravel_Pay_Currency::USD !== $value['currency'];
        $usd = isset($value['usd_amount']) && is_string($value['usd_amount']) && preg_match('/^[0-9]{1,13}\.[0-9]{2}$/D', $value['usd_amount']) ? $value['usd_amount'] : null;
        $rate = isset($value['fx_rate']) && is_string($value['fx_rate']) && preg_match('/^[0-9]{1,9}\.[0-9]{1,18}$/D', $value['fx_rate']) ? $value['fx_rate'] : null;
        if ($converted !== (null !== $usd) || $converted !== (null !== $rate) || (!$converted && (isset($value['usd_amount']) || isset($value['fx_rate'])))) {
            return null;
        }
        if ($converted) {
            $checkout['usd_amount'] = $usd;
            $checkout['fx_rate'] = $rate;
        }
        if (isset($value['checkout_url']) && is_string($value['checkout_url'])) {
            $checkout['checkout_url'] = $value['checkout_url'];
        }
        if (isset($value['expires_at']) && is_string($value['expires_at']) && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,3})?Z$/D', $value['expires_at'])) {
            $checkout['expires_at'] = $value['expires_at'];
        }
        if (isset($value['paid_amount']) && is_string($value['paid_amount']) && preg_match('/^[0-9]{1,13}\.[0-9]{2}$/D', $value['paid_amount'])) {
            $checkout['paid_amount'] = $value['paid_amount'];
        }
        // Who pays the fees: present only when the buyer pays a fee (split or buyer). Absent means seller.
        if (isset($value['fee_mode']) && in_array($value['fee_mode'], array('split', 'buyer'), true)) {
            $checkout['fee_mode'] = $value['fee_mode'];
            if (isset($value['buyer_total_estimate']) && is_string($value['buyer_total_estimate']) && preg_match('/^[0-9]{1,13}\.[0-9]{2}$/D', $value['buyer_total_estimate'])) {
                $checkout['buyer_total_estimate'] = $value['buyer_total_estimate'];
            }
        }
        // Test mode (1.2.11): a test checkout says so; a real one never carries the field.
        if (isset($value['test']) && true === $value['test']) {
            $checkout['test'] = true;
        }
        $payout = self::payout(isset($value['payout']) ? $value['payout'] : null);
        if (null !== $payout) {
            $checkout['payout'] = $payout;
            // Additive: several transfers (for example after a top-up), oldest first.
            $payouts = array();
            if (isset($value['payouts']) && is_array($value['payouts'])) {
                foreach (array_slice(array_values($value['payouts']), 0, 10) as $item) {
                    $item = self::payout($item);
                    if (null !== $item) {
                        $payouts[] = $item;
                    }
                }
            }
            if (count($payouts) > 1) {
                $checkout['payouts'] = $payouts;
            }
        }
        return $checkout;
    }

    /**
     * @param mixed $payout Payout object.
     * @return array|null {amount, asset, tx_hash}
     */
    private static function payout($payout) {
        if (is_array($payout) && is_string(isset($payout['amount']) ? $payout['amount'] : null) && preg_match('/^[0-9]{1,30}(?:\.[0-9]{1,18})?$/D', $payout['amount'])
            && is_string(isset($payout['asset']) ? $payout['asset'] : null) && preg_match('/^[A-Za-z][A-Za-z0-9.]{0,15}$/D', $payout['asset'])
            && is_string(isset($payout['tx_hash']) ? $payout['tx_hash'] : null) && preg_match('/^0x[0-9a-fA-F]{64}$/D', $payout['tx_hash'])) {
            return array('amount' => $payout['amount'], 'asset' => $payout['asset'], 'tx_hash' => strtolower($payout['tx_hash']));
        }
        return null;
    }

    /**
     * GET /v1/checkouts/{id}, validated.
     *
     * @param string $checkout_id Checkout id.
     * @param int    $timeout     Seconds.
     * @param string $merchant    Merchant id that created the checkout ('' = current).
     * @return array|WP_Error
     */
    public static function get_checkout($checkout_id, $timeout = 10, $merchant = '') {
        if (!is_string($checkout_id) || !preg_match(self::CHECKOUT_ID, $checkout_id)) {
            return new WP_Error('caravel_pay_invalid_checkout', __('Invalid checkout id.', 'caravel-pay'), array('status' => 0, 'code' => 'invalid_checkout'));
        }
        $response = self::signed('GET', '/v1/checkouts/' . rawurlencode($checkout_id), null, $timeout, $merchant);
        if (is_wp_error($response)) {
            return $response;
        }
        $checkout = self::checkout($response);
        if (null === $checkout || $checkout['id'] !== $checkout_id) {
            return new WP_Error('caravel_pay_invalid_checkout', __('Caravel Pay returned an invalid checkout.', 'caravel-pay'), array('status' => 0, 'code' => 'invalid_response'));
        }
        return $checkout;
    }

    /**
     * Block-explorer link for a Polygon transaction.
     *
     * @param string $tx_hash Transaction hash.
     * @return string
     */
    public static function explorer_url($tx_hash, $asset = '') {
        if (!is_string($tx_hash) || !preg_match('/^0x[0-9a-fA-F]{64}$/D', $tx_hash)) {
            return '';
        }
        // Payouts in PYUSD, USDT or ETH are on Ethereum; every other payout is on Polygon.
        $default = in_array($asset, array('PYUSD', 'USDT', 'ETH'), true) ? 'https://etherscan.io/tx/' : 'https://polygonscan.com/tx/';
        /**
         * Filters the explorer URL prefix for payout transactions.
         *
         * @param string $prefix URL prefix the transaction hash is appended to.
         * @param string $asset  Payout asset (since 1.2.5; '' when unknown). Since 1.2.7 USDT and ETH default to Etherscan too.
         */
        $prefix = (string) apply_filters('caravel_pay_explorer_tx_url', $default, (string) $asset);
        return $prefix . strtolower($tx_hash);
    }
}
