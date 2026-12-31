<?php
/**
 * "Allow Ethereum payouts" (since 1.2.8): USDT and ETH on Ethereum, and since 1.3.0 USDC on Ethereum, applied with
 * /v1/merchant/payout-options.
 *
 * @package CaravelPay
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Some card providers pay in USDC, USDT or ETH on Ethereum instead of USDC on Polygon. With "Allow Ethereum payouts" on
 * (the default, for new installs and for stores that update: owner decision 2026-11-19), the plugin asks Caravel Pay to
 * pay those payments out on Ethereum to the store's payout wallet, in the coin that arrived. Unticking turns all three
 * off (1.3.0: USDC on Ethereum too), so the store is paid on Polygon only.
 *
 * When: on every settings save (that includes the first connection and every reconnect: each connect is a new merchant
 * whose options start as Caravel Pay sets them), once after the update to 1.2.8, and once after the update to 1.3.0 for
 * a store that has it unticked. The plugin reads Caravel Pay's options first and sends
 * only what differs, one option per call. The last confirmed state is kept (caravel_pay_ethereum_payouts), so a save
 * that changes nothing sends nothing. When Caravel Pay can't be reached the change is owed and retried at most once an
 * hour (the next admin page load or the plugin's hourly housekeeping), up to MAX_ATTEMPTS times. When Caravel Pay
 * refuses (for example the wallet has contract code on Ethereum), its reason is shown and the setting shows what is
 * really on. Nothing here is fatal.
 */
final class Caravel_Pay_Ethereum_Payouts {
    const FIELD = 'ethereum_payouts';
    const SETTINGS = 'woocommerce_caravel_pay_settings';
    const OPT_STATE = 'caravel_pay_ethereum_payouts';
    const OPT_VERSION = 'caravel_pay_version';
    const PATH = '/v1/merchant/payout-options';
    /** Caravel Pay's option key => the acknowledgement that confirms its warning. */
    const OPTIONS = array('usdt_ethereum' => 'USDT_ON_ETHEREUM', 'eth_ethereum' => 'ETH_ON_ETHEREUM', 'usdc_ethereum' => 'USDC_ON_ETHEREUM');
    /** Seconds between attempts of an owed change. */
    const RETRY_AFTER = 3600;
    /** Owed attempts before the plugin stops retrying by itself (a settings save starts again). */
    const MAX_ATTEMPTS = 24;

    /**
     * True once a notice about this setting was shown in this request, so the settings page doesn't repeat it.
     *
     * @var bool
     */
    private static $reported = false;

    /**
     * The setting as WooCommerce shows it: on when ticked, and on for a store that saved its settings before 1.2.8.
     *
     * @return bool
     */
    public static function wanted() {
        $settings = get_option(self::SETTINGS, array());
        if (!is_array($settings) || !array_key_exists(self::FIELD, $settings)) {
            return true;
        }
        return 'yes' === $settings[self::FIELD];
    }

    /**
     * Write the setting outside a settings save (the owed change, after Caravel Pay refused it).
     *
     * @param bool $on Ticked.
     */
    private static function set_wanted($on) {
        $settings = get_option(self::SETTINGS, array());
        $settings = is_array($settings) ? $settings : array();
        $settings[self::FIELD] = $on ? 'yes' : 'no';
        update_option(self::SETTINGS, $settings);
    }

    /**
     * @return array
     */
    public static function state() {
        $state = get_option(self::OPT_STATE, array());
        return is_array($state) ? $state : array();
    }

    /**
     * @param array $state State.
     */
    private static function save_state(array $state) {
        if (false === get_option(self::OPT_STATE, false)) {
            add_option(self::OPT_STATE, $state, '', false);
        } else {
            update_option(self::OPT_STATE, $state, false);
        }
    }

    /**
     * Once per plugin version (init): coming from 1.2.7 or older, or a new install, owes one sync of the setting. 1.3.0:
     * coming from an older version with the setting unticked owes one too, so USDC on Ethereum is switched off as well
     * (older versions left it as it was). A ticked store owes nothing: nothing is turned on by the update.
     */
    public static function upgrade() {
        $stored = get_option(self::OPT_VERSION, '');
        if (CARAVEL_PAY_VERSION === $stored) {
            return;
        }
        $fresh = !is_string($stored) || '' === $stored || version_compare($stored, '1.2.8', '<');
        if ($fresh || (version_compare($stored, '1.3.0', '<') && !self::wanted())) {
            $state = self::state();
            $state['pending'] = true;
            $state['attempts'] = 0;
            $state['attempt_at'] = 0;
            self::save_state($state);
        }
        update_option(self::OPT_VERSION, CARAVEL_PAY_VERSION, true);
    }

    /**
     * admin_init: an owed change runs on an admin page load by a store manager. Not on Ajax, and not on a POST (a
     * settings save applies the setting itself).
     */
    public static function admin_page() {
        if ((function_exists('wp_doing_ajax') && wp_doing_ajax()) || !current_user_can('manage_woocommerce')) {
            return;
        }
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))) : '';
        if ('GET' === $method) {
            self::background();
        }
    }

    /**
     * Run an owed change, at most once an hour. Also on the plugin's hourly housekeeping event.
     *
     * @return array|null The sync result, or null when nothing was due.
     */
    public static function background() {
        $state = self::state();
        if (empty($state['pending']) || !Caravel_Pay_Connection::is_connected()) {
            return null;
        }
        if (time() - (isset($state['attempt_at']) ? (int) $state['attempt_at'] : 0) < self::RETRY_AFTER) {
            return null;
        }
        $wanted = self::wanted();
        $result = self::sync($wanted, 5, 10);
        if ($result['box'] !== $wanted) {
            self::set_wanted($result['box']);
        }
        $notice = null;
        if ('refused' === $result['result']) {
            $notice = array('kind' => 'refused', 'reason' => $result['error']);
        } elseif ('unreachable' === $result['result'] && !$result['retry']) {
            $notice = array('kind' => 'gave_up', 'reason' => $result['error']);
        } elseif ($result['on']) {
            $notice = array('kind' => 'on', 'reason' => '');
        } elseif ($result['off']) {
            $notice = array('kind' => 'off', 'reason' => '');
        }
        if (null !== $notice) {
            $state = self::state();
            $state['notice'] = $notice;
            self::save_state($state);
        }
        return $result;
    }

    /**
     * Bring Caravel Pay in line with the setting: read its options, then send only what differs, one option per call.
     *
     * @param bool $wanted      The setting.
     * @param int  $get_timeout Seconds for the read.
     * @param int  $set_timeout Seconds for each change.
     * @return array{result:string,box:bool,on:string[],off:string[],offered:bool,error:string,retry:bool}
     *   result: not_connected | unchanged | synced | refused | unreachable | unavailable. box: what the setting should
     *   show afterwards (the merchant's choice, unless Caravel Pay refused it).
     */
    public static function sync($wanted, $get_timeout = 10, $set_timeout = 15) {
        $wanted = (bool) $wanted;
        $out = array('result' => 'not_connected', 'box' => $wanted, 'on' => array(), 'off' => array(), 'offered' => false, 'error' => '', 'retry' => false);
        if (!Caravel_Pay_Connection::is_connected()) {
            return $out;
        }
        $merchant = Caravel_Pay_Connection::merchant_id();
        $state = self::state();
        $same = isset($state['merchant']) && $merchant === $state['merchant'];
        if ($same && isset($state['wanted']) && ($wanted ? 'on' : 'off') === $state['wanted'] && empty($state['pending'])) {
            $out['result'] = 'unchanged';
            return $out;
        }
        // Counted before the request, so concurrent page loads don't all retry.
        $state['attempts'] = (!empty($state['pending']) && isset($state['attempts']) ? (int) $state['attempts'] : 0) + 1;
        $state['attempt_at'] = time();
        self::save_state($state);

        $answer = Caravel_Pay_API::signed('GET', self::PATH, null, $get_timeout);
        if (is_wp_error($answer)) {
            return self::failed($state, $merchant, $wanted, $answer, $out);
        }
        $current = self::read($answer);
        $refusal = '';
        foreach (self::OPTIONS as $key => $acknowledge) {
            $have = $current[$key];
            if ($wanted ? ($have['enabled'] || !$have['available']) : !$have['enabled']) {
                continue;
            }
            $option = $wanted ? array('enabled' => true, 'acknowledge' => $acknowledge) : array('enabled' => false);
            $reply = Caravel_Pay_API::signed('POST', self::PATH, array($key => $option), $set_timeout);
            if (is_wp_error($reply)) {
                if (self::transient($reply) || in_array(Caravel_Pay_API::error_code($reply), array('unknown_merchant', 'invalid_signature'), true)) {
                    return self::failed($state, $merchant, $wanted, $reply, $out);
                }
                // Refused: keep the reason, still try the other option.
                $refusal = $reply->get_error_message();
                Caravel_Pay_Log::warning('Caravel Pay refused ' . $key . ' ' . ($wanted ? 'on' : 'off') . ': ' . Caravel_Pay_API::error_code($reply) . ' (HTTP ' . Caravel_Pay_API::error_status($reply) . ').');
                continue;
            }
            // The answer is the whole set of options after the change.
            $current = self::read($reply);
            if ($wanted && $current[$key]['enabled']) {
                $out['on'][] = $key;
            } elseif (!$wanted && !$current[$key]['enabled']) {
                $out['off'][] = $key;
            }
        }
        $enabled = false;
        $offered = false;
        foreach ($current as $have) {
            $enabled = $enabled || $have['enabled'];
            $offered = $offered || $have['available'];
        }
        // After a refusal the setting shows what Caravel Pay really has.
        $box = '' === $refusal ? $wanted : $enabled;
        self::save_state(array(
            'merchant' => $merchant,
            'wanted' => $box ? 'on' : 'off',
            'usdt_ethereum' => $current['usdt_ethereum']['enabled'],
            'eth_ethereum' => $current['eth_ethereum']['enabled'],
            'usdc_ethereum' => $current['usdc_ethereum']['enabled'],
            'pending' => false,
            'attempts' => 0,
            'attempt_at' => time(),
            'error' => $refusal,
        ) + (isset($state['notice']) ? array('notice' => $state['notice']) : array()));
        if ($out['on'] || $out['off']) {
            Caravel_Pay_Log::info('Ethereum payouts ' . ($wanted ? 'on' : 'off') . ' at Caravel Pay: ' . implode(', ', $wanted ? $out['on'] : $out['off']) . '.');
        }
        $out['result'] = '' === $refusal ? 'synced' : 'refused';
        $out['box'] = $box;
        $out['error'] = $refusal;
        $out['offered'] = $enabled || $offered;
        if ('' !== $refusal) {
            self::$reported = true;
        }
        return $out;
    }

    /**
     * A failed read or change: owed again when Caravel Pay couldn't be reached, otherwise nothing more to try for this
     * merchant and setting. The confirmed state stays as it was, so a later save tries again.
     *
     * @param array    $state    State as stored before the request.
     * @param string   $merchant Merchant id.
     * @param bool     $wanted   The setting.
     * @param WP_Error $error    Error.
     * @param array    $out      Result so far.
     * @return array
     */
    private static function failed(array $state, $merchant, $wanted, $error, array $out) {
        $code = Caravel_Pay_API::error_code($error);
        Caravel_Pay_Log::warning('Ethereum payouts not applied: ' . $code . ' (HTTP ' . Caravel_Pay_API::error_status($error) . ').');
        if (self::transient($error)) {
            $state['pending'] = (int) $state['attempts'] < self::MAX_ATTEMPTS;
            self::save_state($state);
            $out['result'] = 'unreachable';
            $out['retry'] = $state['pending'];
            $out['error'] = $error->get_error_message();
            self::$reported = true;
            return $out;
        }
        // Not offered here (for example 404), or credentials rejected (the status line says so; a reconnect is a new
        // merchant, which syncs again).
        $state['merchant'] = $merchant;
        $state['wanted'] = $wanted ? 'on' : 'off';
        $state['pending'] = false;
        $state['attempts'] = 0;
        self::save_state($state);
        $out['result'] = 'unavailable';
        return $out;
    }

    /**
     * Caravel Pay could not be reached or answer just now (not a refusal).
     *
     * @param WP_Error $error Error.
     * @return bool
     */
    private static function transient($error) {
        $status = Caravel_Pay_API::error_status($error);
        if (0 === $status || $status >= 500 || in_array(Caravel_Pay_API::error_code($error), array('rate_limited', 'timestamp_expired'), true)) {
            return true;
        }
        // Caravel Pay couldn't run its on-chain check of the wallet just now.
        return false !== strpos($error->get_error_message(), 'payout_check_unavailable');
    }

    /**
     * The options from a payout-options answer (OPTIONS). A missing option is neither on nor offered.
     *
     * @param mixed $answer Decoded JSON.
     * @return array<string,array{enabled:bool,available:bool}>
     */
    private static function read($answer) {
        $out = array();
        foreach (array_keys(self::OPTIONS) as $key) {
            $option = is_array($answer) && isset($answer[$key]) && is_array($answer[$key]) ? $answer[$key] : array();
            $out[$key] = array(
                'enabled' => isset($option['enabled']) && true === $option['enabled'],
                'available' => isset($option['available']) && true === $option['available'],
            );
        }
        return $out;
    }

    /**
     * Mark that a notice about this setting was shown in this request (a settings save reports its own).
     */
    public static function reported() {
        self::$reported = true;
    }

    /**
     * Text for an outcome.
     *
     * @param string $kind   on | off | refused | gave_up | unreachable | not_offered.
     * @param string $reason Caravel Pay's reason, for refused, gave_up and unreachable.
     * @return string
     */
    public static function message($kind, $reason = '') {
        $reason = rtrim((string) $reason, '. ');
        switch ($kind) {
            case 'on':
                return __('Ethereum payouts are on for new orders: payments that arrive as USDC, USDT or ETH on Ethereum are paid out on Ethereum to your payout wallet, in the coin that arrived.', 'caravel-pay');
            case 'off':
                return __('Ethereum payouts are off for new orders.', 'caravel-pay');
            case 'refused':
                /* translators: %s: Caravel Pay's reason */
                return sprintf(__('Caravel Pay did not turn Ethereum payouts on: %s. Payouts stay on Polygon. Use a wallet you control (not an exchange deposit address or a contract), then tick "Allow Ethereum payouts" again and save.', 'caravel-pay'), $reason);
            case 'gave_up':
                /* translators: %s: error */
                return sprintf(__('The "Allow Ethereum payouts" setting could not be sent to Caravel Pay: %s. Save the Caravel Pay settings to try again.', 'caravel-pay'), $reason);
            case 'unreachable':
                /* translators: %s: error */
                return sprintf(__('The "Allow Ethereum payouts" setting could not be sent to Caravel Pay just now: %s. The plugin tries again later, at most once an hour.', 'caravel-pay'), $reason);
            case 'not_offered':
                return __('Caravel Pay doesn\'t offer Ethereum payouts for this store at the moment, so nothing changed.', 'caravel-pay');
        }
        return '';
    }

    /**
     * admin_notices: the outcome of an owed change, shown once to store managers.
     */
    public static function admin_notice() {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }
        $state = self::state();
        if (empty($state['notice']) || !is_array($state['notice']) || !isset($state['notice']['kind'])) {
            return;
        }
        $notice = $state['notice'];
        unset($state['notice']);
        self::save_state($state);
        $text = self::message((string) $notice['kind'], isset($notice['reason']) ? (string) $notice['reason'] : '');
        if ('' === $text) {
            return;
        }
        if ('on' === $notice['kind']) {
            $text .= ' ' . __('To accept Polygon only, untick "Allow Ethereum payouts".', 'caravel-pay');
        }
        $class = in_array($notice['kind'], array('refused', 'gave_up'), true) ? 'notice-error' : 'notice-success';
        $url = admin_url('admin.php?page=wc-settings&tab=checkout&section=' . Caravel_Pay_Orders::GATEWAY_ID);
        echo '<div class="notice ' . esc_attr($class) . ' is-dismissible caravel-pay-ethereum-notice"><p><strong>' . esc_html__('Caravel Pay:', 'caravel-pay') . '</strong> '
            . esc_html($text) . ' <a href="' . esc_url($url) . '">' . esc_html__('Caravel Pay settings', 'caravel-pay') . '</a></p></div>';
        self::$reported = true;
    }

    /**
     * The settings page: the last refusal, while it still describes the store, unless already shown in this request.
     *
     * @return string
     */
    public static function settings_notice() {
        if (self::$reported) {
            return '';
        }
        $state = self::state();
        if (empty($state['error']) || !is_string($state['error']) || !isset($state['merchant']) || Caravel_Pay_Connection::merchant_id() !== $state['merchant']) {
            return '';
        }
        if ((self::wanted() ? 'on' : 'off') !== (isset($state['wanted']) ? $state['wanted'] : '')) {
            return '';
        }
        return self::message('refused', $state['error']);
    }
}
