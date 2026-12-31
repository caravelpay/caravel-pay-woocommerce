<?php
/**
 * Store connection: connect on Save, stored credentials and merchant status.
 *
 * @package CaravelPay
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Connects the store with POST /v1/connect and keeps the credentials it returns.
 *
 * Every connect returns a NEW merchant id and secret, so the plugin connects only on the first
 * save, when the payout wallet changes, or when the merchant clicks Reconnect. The replaced
 * credentials are kept for 7 days, so webhooks and status checks for checkouts created under
 * them still verify. Secrets are stored with autoload off and are never shown or logged.
 */
final class Caravel_Pay_Connection {
    const OPT_MERCHANT = 'caravel_pay_merchant_id';
    const OPT_SECRET = 'caravel_pay_secret';
    const OPT_RETIRED = 'caravel_pay_retired_credentials';
    const OPT_CONNECTION = 'caravel_pay_connection';
    const OPT_STATE = 'caravel_pay_merchant_state';
    const OPT_ERROR = 'caravel_pay_connect_error';

    /** How long replaced credentials still verify webhooks and re-fetch their checkouts, seconds. */
    const RETIRED_TTL = 604800;
    /** Merchant status freshness for checkout availability, seconds. */
    const STATE_TTL = 600;
    /** Back-off after a failed status refresh, seconds. */
    const STATE_RETRY = 120;

    const STATUSES = array('active', 'pending_review', 'paused');
    /**
     * 1.2.18: the optional `ref` of POST /v1/connect, "where you found Caravel Pay". One fixed value: this zip is the
     * WordPress.org release (caravelpay.app and GitHub carry the same file). Every connect creates a merchant and stores it
     * with that merchant, so a wallet change or Reconnect sends it again.
     */
    const FOUND_REF = 'wporg';

    /**
     * The current merchant id ('' when not connected).
     *
     * @return string
     */
    public static function merchant_id() {
        $value = get_option(self::OPT_MERCHANT, '');
        return is_string($value) && preg_match(Caravel_Pay_API::MERCHANT_ID, $value) ? $value : '';
    }

    /**
     * The current secret ('' when not connected).
     *
     * @return string
     */
    public static function secret() {
        $value = get_option(self::OPT_SECRET, '');
        return is_string($value) && strlen($value) >= 32 ? $value : '';
    }

    /**
     * Replaced credentials still within their 7 days: merchant id => {secret, until}.
     *
     * @return array
     */
    private static function retired() {
        $retired = get_option(self::OPT_RETIRED, array());
        $valid = array();
        if (is_array($retired)) {
            foreach ($retired as $merchant_id => $entry) {
                if (is_string($merchant_id) && preg_match(Caravel_Pay_API::MERCHANT_ID, $merchant_id) && is_array($entry)
                    && isset($entry['secret'], $entry['until']) && is_string($entry['secret']) && strlen($entry['secret']) >= 32 && (int) $entry['until'] > time()) {
                    $valid[$merchant_id] = array('secret' => $entry['secret'], 'until' => (int) $entry['until']);
                }
            }
        }
        return $valid;
    }

    /**
     * The secret for a merchant id: the current one, or a replaced one within its 7 days. '' when unknown.
     *
     * @param string $merchant_id Merchant id.
     * @return string
     */
    public static function secret_for($merchant_id) {
        if (!is_string($merchant_id) || '' === $merchant_id) {
            return '';
        }
        $current = self::merchant_id();
        if ('' !== $current && hash_equals($current, $merchant_id)) {
            return self::secret();
        }
        $retired = self::retired();
        return isset($retired[$merchant_id]) ? $retired[$merchant_id]['secret'] : '';
    }

    /**
     * Every stored secret, for log redaction.
     *
     * @return string[]
     */
    public static function known_secrets() {
        $secrets = array();
        $current = get_option(self::OPT_SECRET, '');
        if (is_string($current) && '' !== $current) {
            $secrets[] = $current;
        }
        $retired = get_option(self::OPT_RETIRED, array());
        if (is_array($retired)) {
            foreach ($retired as $entry) {
                if (is_array($entry) && isset($entry['secret']) && is_string($entry['secret']) && '' !== $entry['secret']) {
                    $secrets[] = $entry['secret'];
                }
            }
        }
        return $secrets;
    }

    /**
     * @return bool
     */
    public static function is_connected() {
        return '' !== self::merchant_id() && '' !== self::secret();
    }

    /**
     * @return array
     */
    public static function connection() {
        $value = get_option(self::OPT_CONNECTION, array());
        return is_array($value) ? $value : array();
    }

    /**
     * The payout wallet the current credentials were issued for ('' when not connected).
     *
     * @return string
     */
    public static function connected_wallet() {
        $connection = self::connection();
        return isset($connection['payout_address']) && is_string($connection['payout_address']) ? $connection['payout_address'] : '';
    }

    /**
     * The site address sent with a connect. Caravel Pay allows return, cancel and webhook URLs on it.
     *
     * @return string
     */
    public static function site_url() {
        /**
         * Filters the site URL sent to Caravel Pay when connecting.
         *
         * @param string $url Home URL without a trailing slash.
         */
        return untrailingslashit((string) apply_filters('caravel_pay_site_url', home_url()));
    }

    /**
     * Run after the settings are saved: connect when there are no credentials, when the payout
     * wallet changed, or when the merchant clicked Reconnect. Never otherwise: each connect
     * creates a new merchant.
     *
     * @param string $wallet Saved payout wallet.
     * @param bool   $force  Reconnect requested.
     * @return array{result:string,changed?:bool,first?:bool,status?:string,error?:WP_Error}
     */
    public static function after_save($wallet, $force) {
        $wallet = Caravel_Pay_API::address($wallet);
        if (null === $wallet) {
            return array('result' => 'skipped');
        }
        $was_connected = self::is_connected();
        $changed = $was_connected && 0 !== strcasecmp(self::connected_wallet(), $wallet);
        if ($was_connected && !$changed && !$force) {
            return array('result' => 'unchanged');
        }
        $result = self::connect($wallet);
        if (is_wp_error($result)) {
            return array('result' => 'failed', 'error' => $result, 'changed' => $changed, 'first' => !$was_connected);
        }
        return array('result' => 'connected', 'changed' => $changed, 'first' => !$was_connected, 'status' => $result['status']);
    }

    /**
     * POST /v1/connect. On success the new credentials become current and the replaced ones are kept for 7 days.
     *
     * @param string $wallet Payout wallet.
     * @return array|WP_Error {merchant_id, status, fee_rate}
     */
    public static function connect($wallet) {
        $wallet = Caravel_Pay_API::address($wallet);
        if (null === $wallet) {
            return new WP_Error('caravel_pay_invalid_wallet', __('Enter a Polygon address that starts with 0x.', 'caravel-pay'), array('status' => 0, 'code' => 'invalid_payout_address'));
        }
        if ('' === Caravel_Pay_API::base()) {
            return self::fail(new WP_Error('caravel_pay_not_configured', __('The Caravel Pay API address is not valid.', 'caravel-pay'), array('status' => 0, 'code' => 'invalid_api_base')), $wallet);
        }
        $payload = array(
            'site_url' => self::site_url(),
            'payout_address' => $wallet,
            'platform' => 'woocommerce',
            'plugin_version' => defined('CARAVEL_PAY_VERSION') ? CARAVEL_PAY_VERSION : '1.0.0',
        );
        $email = get_option('admin_email', '');
        if (is_string($email) && is_email($email)) {
            $payload['email'] = $email;
        }
        $payload['ref'] = self::FOUND_REF;
        Caravel_Pay_Log::info('Connecting this store to Caravel Pay (' . $payload['site_url'] . ', payout wallet ' . $wallet . ').');
        $response = Caravel_Pay_API::connect($payload);
        if (is_wp_error($response) && 400 === Caravel_Pay_API::error_status($response) && 'ref' === self::error_param($response)) {
            // An API from before the found-via tag refuses the unknown field: the store connects without it, never fails over it.
            unset($payload['ref']);
            $response = Caravel_Pay_API::connect($payload);
        }
        if (is_wp_error($response)) {
            return self::fail($response, $wallet);
        }
        $merchant_id = isset($response['merchant_id']) && is_string($response['merchant_id']) && preg_match(Caravel_Pay_API::MERCHANT_ID, $response['merchant_id']) ? $response['merchant_id'] : null;
        $secret = isset($response['secret']) && is_string($response['secret']) && preg_match('/^[\x21-\x7e]{32,256}$/D', $response['secret']) ? $response['secret'] : null;
        $status = isset($response['status']) && in_array($response['status'], self::STATUSES, true) ? $response['status'] : null;
        $fee_rate = isset($response['fee_rate']) && is_string($response['fee_rate']) && preg_match('/^[0-9]{1,3}(?:\.[0-9]{1,4})?%$/D', $response['fee_rate']) ? $response['fee_rate'] : '2%';
        if (null === $merchant_id || null === $secret || null === $status) {
            return self::fail(new WP_Error('caravel_pay_invalid_response', __('Caravel Pay returned an unexpected answer. Please try again.', 'caravel-pay'), array('status' => 0, 'code' => 'invalid_response')), $wallet);
        }
        // Keep the replaced credentials: checkouts created under them still send webhooks signed with them.
        $old_merchant = self::merchant_id();
        $old_secret = self::secret();
        $retired = self::retired();
        if ('' !== $old_merchant && '' !== $old_secret && $old_merchant !== $merchant_id) {
            $retired[$old_merchant] = array('secret' => $old_secret, 'until' => time() + self::RETIRED_TTL);
        }
        unset($retired[$merchant_id]);
        self::store(self::OPT_RETIRED, $retired, false);
        self::store(self::OPT_SECRET, $secret, false);
        self::store(self::OPT_MERCHANT, $merchant_id, true);
        self::store(self::OPT_CONNECTION, array(
            'merchant_id' => $merchant_id,
            'payout_address' => $wallet,
            'fee_rate' => $fee_rate,
            'site_url' => $payload['site_url'],
            'connected_at' => time(),
        ), false);
        self::store(self::OPT_STATE, array(
            'status' => $status,
            'payout_address' => $wallet,
            'partner' => self::partner_terms($response),
            'paused_reason' => '',
            'checked_at' => time(),
            'error' => null,
        ), true);
        delete_option(self::OPT_ERROR);
        Caravel_Pay_Address::clear(); // The new connection has this site address.
        $secret = '';
        $old_secret = '';
        Caravel_Pay_Log::info('Connected to Caravel Pay as ' . $merchant_id . ' (status ' . $status . ')' . ('' !== $old_merchant && $old_merchant !== $merchant_id ? '; ' . $old_merchant . ' stays valid for open checkouts for 7 days.' : '.'));
        return array('merchant_id' => $merchant_id, 'status' => $status, 'fee_rate' => $fee_rate);
    }

    /**
     * The `param` of an API error ('' when none).
     *
     * @param WP_Error $error Error.
     * @return string
     */
    private static function error_param($error) {
        $data = $error->get_error_data();
        return is_array($data) && isset($data['param']) ? (string) $data['param'] : '';
    }

    /**
     * Record a failed connect for the status line.
     *
     * @param WP_Error $error  Error.
     * @param string   $wallet Wallet that was being connected.
     * @return WP_Error
     */
    private static function fail($error, $wallet) {
        $data = $error->get_error_data();
        self::store(self::OPT_ERROR, array(
            'code' => Caravel_Pay_API::error_code($error),
            'message' => $error->get_error_message(),
            'param' => is_array($data) && isset($data['param']) ? (string) $data['param'] : '',
            'payout_address' => $wallet,
            'at' => time(),
        ), false);
        Caravel_Pay_Log::warning('Connecting to Caravel Pay failed: ' . Caravel_Pay_API::error_code($error) . ' (HTTP ' . Caravel_Pay_API::error_status($error) . ').');
        return $error;
    }

    /**
     * The last known merchant status.
     *
     * @return array
     */
    public static function state() {
        $state = get_option(self::OPT_STATE, array());
        return is_array($state) ? $state : array();
    }

    /**
     * Signed GET /v1/merchant for the current merchant; updates the stored status.
     *
     * @param int $timeout Seconds.
     * @return array State.
     */
    public static function refresh_state($timeout = 5) {
        $state = self::state();
        if (!self::is_connected()) {
            return $state;
        }
        $response = Caravel_Pay_API::signed('GET', '/v1/merchant', null, $timeout);
        $state['checked_at'] = time();
        if (is_wp_error($response)) {
            $code = Caravel_Pay_API::error_code($response);
            $state['error'] = array('code' => $code, 'message' => $response->get_error_message());
            if (in_array($code, array('unknown_merchant', 'invalid_signature'), true)) {
                // The credentials were rejected: no checkouts until the store reconnects.
                $state['status'] = 'not_connected';
            }
            self::store(self::OPT_STATE, $state, true);
            return $state;
        }
        $status = isset($response['status']) && in_array($response['status'], self::STATUSES, true) ? $response['status'] : null;
        if (null === $status || !isset($response['id']) || $response['id'] !== self::merchant_id()) {
            $state['error'] = array('code' => 'invalid_response', 'message' => __('Caravel Pay returned an unexpected answer.', 'caravel-pay'));
            self::store(self::OPT_STATE, $state, true);
            return $state;
        }
        $reason = '';
        foreach (array('paused_reason', 'reason') as $key) {
            if (isset($response[$key]) && is_string($response[$key]) && '' !== trim($response[$key])) {
                $reason = trim(preg_replace('/\s+/', ' ', wp_strip_all_tags($response[$key])));
                break;
            }
        }
        $state = array(
            'status' => $status,
            'payout_address' => null !== Caravel_Pay_API::address(isset($response['payout_address']) ? $response['payout_address'] : null) ? $response['payout_address'] : '',
            'partner' => self::partner_terms($response),
            'paused_reason' => substr($reason, 0, 300),
            'fee_rate' => isset($response['fee_rate']) && is_string($response['fee_rate']) ? substr($response['fee_rate'], 0, 10) : '',
            'origins' => Caravel_Pay_Address::clean(isset($response['origins']) ? $response['origins'] : null),
            'checked_at' => time(),
            'error' => null,
        );
        self::store(self::OPT_STATE, $state, true);
        Caravel_Pay_Address::recheck();
        return $state;
    }

    /** Return null for direct stores. Incomplete partner disclosures still restrict buyer mode. */
    private static function partner_terms($response) {
        if (!isset($response['partner_id']) && !isset($response['partner_fee_rate']) && !isset($response['total_fee_rate'])) {
            return null;
        }
        $rates = array();
        foreach (array('fee_rate', 'partner_fee_rate', 'total_fee_rate') as $field) {
            if (!isset($response[$field]) || !is_string($response[$field]) || !preg_match('/^[0-9]{1,3}(?:[.][0-9]{1,4})?%$/D', $response[$field])) {
                return array();
            }
            $rates[] = (int) round((float) rtrim($response[$field], '%') * 10000);
        }
        if ($rates[0] + $rates[1] !== $rates[2] || $rates[2] > 1000000) {
            return array();
        }
        return array('base' => $response['fee_rate'], 'extra' => $response['partner_fee_rate'], 'total' => $response['total_fee_rate']);
    }

    /** True once merchant state carries partner status (1.2.21+; legacy 1.2.20 state has no partner key). */
    public static function partner_known($state = null) {
        $state = is_array($state) ? $state : self::state();
        return array_key_exists('partner', $state);
    }

    public static function partnered() {
        $state = self::state();
        return isset($state['partner']);
    }

    /** Never silently move a fee from the buyer to the merchant. */
    public static function incompatible_fees() {
        return self::partnered() && Caravel_Pay_Fees::BUYER === Caravel_Pay_Fees::saved();
    }

    /**
     * A refusal on checkout creation tells us the current merchant's status changed.
     *
     * @param string $code API error code.
     */
    public static function note_refusal($code) {
        $map = array('merchant_paused' => 'paused', 'merchant_pending_review' => 'pending_review', 'unknown_merchant' => 'not_connected', 'invalid_signature' => 'not_connected');
        if (!isset($map[$code])) {
            return;
        }
        $state = self::state();
        $state['status'] = $map[$code];
        $state['checked_at'] = time();
        self::store(self::OPT_STATE, $state, true);
    }

    /**
     * True when checkouts can be created: connected, and the merchant is active.
     * Refreshes a stale status at most every few minutes, with a short timeout.
     *
     * @return bool
     */
    public static function checkout_ready() {
        if ('' === Caravel_Pay_API::base() || !self::is_connected()) {
            return false;
        }
        $state = self::state();
        $checked = isset($state['checked_at']) ? (int) $state['checked_at'] : 0;
        $failed = !empty($state['error']);
        $need_partner = Caravel_Pay_Fees::BUYER === Caravel_Pay_Fees::saved() && !self::partner_known($state);
        $partner_checked = isset($state['partner_checked_at']) ? (int) $state['partner_checked_at'] : 0;
        $refresh_partner = $need_partner && time() - $partner_checked > self::STATE_RETRY;
        if (time() - $checked > ($failed ? self::STATE_RETRY : self::STATE_TTL) || $refresh_partner) {
            // Mark as checked first so concurrent requests don't all refresh.
            $now = time();
            $state['checked_at'] = $now;
            if ($need_partner) {
                $state['partner_checked_at'] = $now;
            }
            self::store(self::OPT_STATE, $state, true);
            $state = self::refresh_state(3);
        }
        if (Caravel_Pay_Fees::BUYER === Caravel_Pay_Fees::saved() && !self::partner_known($state)) {
            return false;
        }
        return isset($state['status']) && 'active' === $state['status'];
    }

    /**
     * The status line on the settings page.
     *
     * @return array{state:string,label:string,detail:string,hint:string}
     */
    public static function status_view() {
        $error = get_option(self::OPT_ERROR, array());
        $error = is_array($error) && !empty($error['code']) ? $error : null;
        if (!self::is_connected()) {
            if (null === $error) {
                return array('state' => 'not_connected', 'label' => __('Setup needed', 'caravel-pay'), 'detail' => __('Paste your payout wallet and save to connect. Until then Caravel Pay isn\'t shown at checkout.', 'caravel-pay'), 'hint' => '');
            }
            return array('state' => 'not_connected', 'label' => __('Not connected', 'caravel-pay'), 'detail' => self::error_detail($error), 'hint' => self::hint($error['code'], isset($error['param']) ? $error['param'] : ''));
        }
        $state = self::state();
        $status = isset($state['status']) ? $state['status'] : '';
        $wallet = isset($state['payout_address']) && '' !== $state['payout_address'] ? $state['payout_address'] : self::connected_wallet();
        $connection = self::connection();
        $fee = isset($connection['fee_rate']) ? $connection['fee_rate'] : '2%';
        if ('not_connected' === $status) {
            $code = isset($state['error']['code']) ? $state['error']['code'] : 'unknown_merchant';
            $message = isset($state['error']['message']) ? (string) $state['error']['message'] : '';
            return array('state' => 'not_connected', 'label' => __('Not connected', 'caravel-pay'), 'detail' => '' !== $message ? $message . ' (' . $code . ')' : $code, 'hint' => self::hint($code));
        }
        if ('paused' === $status) {
            $reason = isset($state['paused_reason']) && '' !== $state['paused_reason'] ? $state['paused_reason'] : __('no reason was given', 'caravel-pay');
            /* translators: %s: reason */
            return array('state' => 'paused', 'label' => __('Paused', 'caravel-pay'), 'detail' => sprintf(__('New checkouts are paused: %s.', 'caravel-pay'), $reason), 'hint' => __('Caravel Pay is hidden at checkout. Open checkouts and payouts still finish. Email hello@caravelpay.app with your store URL if you have questions.', 'caravel-pay'));
        }
        if ('pending_review' === $status) {
            return array('state' => 'pending_review', 'label' => __('Waiting for approval', 'caravel-pay'), 'detail' => __('Caravel Pay is reviewing this store. It stays hidden at checkout until it is approved.', 'caravel-pay'), 'hint' => '');
        }
        $connected_at = isset($connection['connected_at']) ? (int) $connection['connected_at'] : 0;
        if (Caravel_Pay_Address::shop_refused()) {
            $failed = null !== $error && isset($error['at']) && (int) $error['at'] >= $connected_at;
            return array('state' => 'address_changed', 'label' => __('Address changed', 'caravel-pay'), 'detail' => Caravel_Pay_Address::both_text(Caravel_Pay_Address::shop()),
                'hint' => $failed ? self::error_detail($error) . '. ' . self::hint($error['code'], isset($error['param']) ? $error['param'] : '') : Caravel_Pay_Address::changed_text());
        }
        /* translators: 1: wallet address, 2: fee rate, 3: merchant id */
        $detail = sprintf(__('Payouts go to %1$s, minus the %2$s Caravel fee. Merchant ID %3$s.', 'caravel-pay'), $wallet, $fee, self::merchant_id());
        if (isset($state['partner'])) {
            $rates = $state['partner'];
            if (isset($rates['base'], $rates['extra'], $rates['total'])) {
                /* translators: 1: wallet address, 2: Caravel fee rate, 3: the partner's fee rate, 4: both together, 5: merchant id */
                $detail = sprintf(__('Payouts go to %1$s. Caravel fee %2$s plus your partner’s fee %3$s totals %4$s. Merchant ID %5$s.', 'caravel-pay'), $wallet, $rates['base'], $rates['extra'], $rates['total'], self::merchant_id());
            } else {
                $detail = __('Partner fees could not be verified. Check your connection before taking orders.', 'caravel-pay');
            }
        }
        $hint = '';
        if (null !== $error && isset($error['payout_address']) && 0 !== strcasecmp((string) $error['payout_address'], self::connected_wallet())) {
            /* translators: 1: new wallet, 2: error, 3: what to do */
            $hint = sprintf(__('The new wallet %1$s is not connected yet: %2$s. Payouts still go to the wallet above. %3$s', 'caravel-pay'), $error['payout_address'], self::error_detail($error), self::hint($error['code'], isset($error['param']) ? $error['param'] : ''));
        } elseif (null !== $error && isset($error['at']) && (int) $error['at'] >= $connected_at) {
            /* translators: 1: error, 2: what to do */
            $hint = sprintf(__('The last reconnect failed: %1$s. The existing connection keeps working. %2$s', 'caravel-pay'), self::error_detail($error), self::hint($error['code'], isset($error['param']) ? $error['param'] : ''));
        } elseif (!empty($state['error']['code'])) {
            $hint = __('The status could not be refreshed just now; this is the last known status.', 'caravel-pay');
        }
        return array('state' => 'connected', 'label' => __('Connected', 'caravel-pay'), 'detail' => $detail, 'hint' => $hint,
            'tokens' => __('Most payouts arrive as USDC on Polygon. Some routes pay out POL (for example Revolut in Europe), and USDC, USDT or ETH on Ethereum if you allow Ethereum payouts.', 'caravel-pay'));
    }

    /**
     * @param array $error Stored error.
     * @return string
     */
    private static function error_detail(array $error) {
        $message = isset($error['message']) ? rtrim((string) $error['message'], '. ') : '';
        return '' !== $message ? $message . ' (' . $error['code'] . ')' : (string) $error['code'];
    }

    /**
     * What the merchant can do about an error.
     *
     * @param string $code  API error code.
     * @param string $param The field the error is about, if any.
     * @return string
     */
    public static function hint($code, $param = '') {
        switch ($code) {
            case 'invalid_url':
                return __('Your site address (WordPress › Settings › General) must be a public https:// address.', 'caravel-pay');
            case 'rate_limited':
                return __('Too many connection attempts. Wait a few minutes, then click Reconnect.', 'caravel-pay');
            case 'network':
            case 'server_error':
            case 'service_unavailable':
                return __('Caravel Pay could not be reached just now. Check that your server can make outgoing HTTPS requests, then click Reconnect.', 'caravel-pay');
            case 'unknown_merchant':
            case 'invalid_signature':
                return __('Caravel Pay did not accept this store\'s saved credentials. Click Reconnect to get new ones.', 'caravel-pay');
            case 'timestamp_expired':
                return __('Your server clock is more than 5 minutes off. Sync it with NTP, then reload this page.', 'caravel-pay');
            case 'invalid_api_base':
                return __('The CARAVEL_PAY_API_BASE setting must be an https:// address with no path.', 'caravel-pay');
            case 'limit_exceeded':
                return __('This payout wallet can\'t be connected right now. Use another wallet, or email hello@caravelpay.app with your store URL.', 'caravel-pay');
            default:
                if ('payout_address' === $param || 'invalid_payout_address' === $code) {
                    return __('Check the payout wallet: use a wallet you control, not an exchange deposit address or a contract. Then save again.', 'caravel-pay');
                }
                return __('Check the payout wallet, then click Reconnect. If it keeps failing, email hello@caravelpay.app with your store URL.', 'caravel-pay');
        }
    }

    /**
     * Add or update an option with an explicit autoload flag.
     *
     * @param string $name     Option.
     * @param mixed  $value    Value.
     * @param bool   $autoload Autoload.
     */
    private static function store($name, $value, $autoload) {
        if (false === get_option($name, false)) {
            add_option($name, $value, '', $autoload);
        } else {
            update_option($name, $value, $autoload);
        }
    }

    /**
     * Remove every stored credential and status (uninstall).
     */
    public static function forget() {
        foreach (array(self::OPT_MERCHANT, self::OPT_SECRET, self::OPT_RETIRED, self::OPT_CONNECTION, self::OPT_STATE, self::OPT_ERROR, Caravel_Pay_Address::OPTION) as $option) {
            delete_option($option);
        }
    }
}
