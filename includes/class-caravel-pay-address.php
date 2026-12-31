<?php
/**
 * The shop's address and the connected address (since 1.2.22).
 *
 * Caravel Pay creates a checkout only when its return, cancel and webhook URLs are on the address the store connected with
 * (https, with or without www; the path doesn't matter). A shop that moved, went from https to http, runs as a staging
 * copy or sells on a second domain gets `invalid_url` for every order there.
 *
 * - Only that refusal hides Caravel Pay, never a comparison made here.
 * - Refusals are kept per address: a refused language domain, staging copy or forged Host header never hides the shop on
 *   its connected address.
 * - An order accepted on an address, an answer of Caravel Pay that lists it, or a new connection clears it.
 *
 * @package CaravelPay
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Caravel_Pay_Address {
    /** Option: refused origin => {merchant, at, dismissed: user ids}. Absent on a store without a refusal. */
    const OPTION = 'caravel_pay_address_refusals';
    const ACTION = 'caravel_pay_address';
    /** 1.3.0 (W2): the close link's own nonce action. It is a GET address that can end up in a server log, so it must
     * never carry a nonce that Reconnect or Check again would accept. */
    const DISMISS = 'caravel_pay_address_dismiss';
    /** The checkout fields Caravel Pay checks, in its order. */
    const FIELDS = array('return_url', 'cancel_url', 'callback_url');
    const KEEP = 5;

    /**
     * scheme://host[:port] of an http(s) URL, in lowercase ASCII without a default port; '' for anything else.
     *
     * @param mixed $url URL.
     * @return string
     */
    public static function origin($url) {
        $parts = is_string($url) && strlen($url) <= 2048 ? wp_parse_url(trim($url)) : false;
        if (!is_array($parts) || empty($parts['host']) || empty($parts['scheme'])) {
            return '';
        }
        $scheme = strtolower($parts['scheme']);
        if ('https' !== $scheme && 'http' !== $scheme) {
            return '';
        }
        $host = strtolower($parts['host']);
        if (preg_match('/[^\x00-\x7f]/', $host) && class_exists('WpOrg\\Requests\\IdnaEncoder')) {
            try {
                $host = strtolower(\WpOrg\Requests\IdnaEncoder::encode(function_exists('mb_strtolower') ? mb_strtolower($host, 'UTF-8') : $host));
            } catch (Exception $e) {
                return '';
            }
        }
        $port = isset($parts['port']) && ('https' === $scheme ? 443 : 80) !== (int) $parts['port'] ? ':' . (int) $parts['port'] : '';
        return $scheme . '://' . $host . $port;
    }

    /**
     * The `origins` of GET /v1/merchant, cleaned.
     *
     * @param mixed $origins Decoded JSON.
     * @return string[]
     */
    public static function clean($origins) {
        return is_array($origins) ? array_slice(array_values(array_unique(array_filter(array_map(array(__CLASS__, 'origin'), $origins), 'strlen'))), 0, 20) : array();
    }

    /**
     * The addresses Caravel Pay accepts for this store: its own list, or until it was read the connected site address
     * with and without www, which is how Caravel Pay makes that list. Empty when neither is known.
     *
     * @return string[]
     */
    public static function accepted_origins() {
        $state = Caravel_Pay_Connection::state();
        if (!empty($state['origins']) && is_array($state['origins'])) {
            return $state['origins'];
        }
        $connection = Caravel_Pay_Connection::connection();
        $origin = self::origin(isset($connection['site_url']) ? $connection['site_url'] : '');
        if ('' === $origin) {
            return array();
        }
        $bare = preg_replace('#^(https?://)www\.#', '$1', $origin);
        return array($bare, str_replace('://', '://www.', $bare));
    }

    /**
     * @param string $origin Origin.
     * @return bool
     */
    private static function accepts($origin) {
        return in_array($origin, self::accepted_origins(), true);
    }

    /**
     * Refused addresses of the current connection.
     *
     * @return array<string,array{merchant:string,at:int,dismissed:int[]}>
     */
    private static function refusals() {
        $stored = get_option(self::OPTION, array());
        $merchant = Caravel_Pay_Connection::merchant_id();
        $valid = array();
        foreach (is_array($stored) && '' !== $merchant ? $stored : array() as $origin => $entry) {
            if (is_string($origin) && is_array($entry) && isset($entry['merchant'], $entry['at']) && $merchant === $entry['merchant']) {
                $valid[$origin] = array('merchant' => $merchant, 'at' => (int) $entry['at'], 'dismissed' => isset($entry['dismissed']) && is_array($entry['dismissed']) ? $entry['dismissed'] : array());
            }
        }
        return $valid;
    }

    /**
     * @param array $refusals Refused addresses.
     */
    private static function save(array $refusals) {
        if ($refusals) {
            update_option(self::OPTION, $refusals, true); // Read on every checkout page while there is a refusal.
        } else {
            delete_option(self::OPTION);
        }
    }

    /**
     * Forget refused addresses: these, or all of them.
     *
     * @param string[]|null $origins Origins; null for all.
     */
    public static function clear($origins = null) {
        if (false === get_option(self::OPTION, false)) {
            return;
        }
        $refusals = self::refusals();
        $left = null === $origins ? array() : array_diff_key($refusals, array_flip($origins));
        if ($left && count($left) === count($refusals)) {
            return;
        }
        if ($refusals) {
            Caravel_Pay_Log::info('No longer refused: ' . implode(', ', array_keys(array_diff_key($refusals, $left))) . '.');
        }
        self::save($left);
    }

    /** After GET /v1/merchant: an address on Caravel Pay's own list is accepted. */
    public static function recheck() {
        self::clear(self::accepted_origins());
    }

    /**
     * Caravel Pay created a checkout for this request: its addresses are accepted.
     *
     * @param array $body Checkout request.
     */
    public static function order_accepted(array $body) {
        if (self::refusals()) {
            self::clear(self::clean(array_values(array_intersect_key($body, array_flip(self::FIELDS)))));
        }
    }

    /**
     * Caravel Pay refused a checkout. Remember the address when it is the reason: `invalid_url` for a URL that is not on
     * a connected address. An `invalid_url` for another reason (a fragment another plugin added, for example) is not.
     *
     * @param array    $body     Checkout request.
     * @param WP_Error $error    Refusal.
     * @param string   $merchant Merchant the request was signed for.
     */
    public static function order_refused(array $body, $error, $merchant) {
        if ('invalid_url' !== Caravel_Pay_API::error_code($error) || 400 !== Caravel_Pay_API::error_status($error) || $merchant !== Caravel_Pay_Connection::merchant_id()) {
            return;
        }
        $data = $error->get_error_data();
        $param = isset($data['param']) ? (string) $data['param'] : '';
        $origin = '';
        foreach ('' === $param ? self::FIELDS : array_intersect(self::FIELDS, array($param)) as $field) {
            $origin = self::origin(isset($body[$field]) ? $body[$field] : '');
            if ('' !== $origin && !self::accepts($origin)) {
                break;
            }
            $origin = '';
        }
        if ('' === $origin) {
            Caravel_Pay_Log::warning('Caravel Pay refused ' . ('' === $param ? 'a URL' : $param) . ' of this order, but not because of the shop address.');
            return;
        }
        $refusals = self::refusals();
        if (!isset($refusals[$origin])) {
            // First refusal here: compare with Caravel Pay's own list before anything is hidden.
            Caravel_Pay_Connection::refresh_state(3);
            if ($merchant !== Caravel_Pay_Connection::merchant_id() || !self::accepted_origins() || self::accepts($origin)) {
                return;
            }
        }
        $entry = array('merchant' => $merchant, 'at' => time(), 'dismissed' => isset($refusals[$origin]) ? $refusals[$origin]['dismissed'] : array());
        self::save(array_slice(array($origin => $entry) + $refusals, 0, self::KEEP, true)); // Newest first.
        Caravel_Pay_Log::warning('Caravel Pay refuses orders on ' . $origin . ': this store is connected as ' . self::connected() . '. Caravel Pay is hidden at the checkout of that address until the store reconnects.');
    }

    /**
     * Whether the checkout or the webhook now uses an address Caravel Pay refused.
     *
     * @return bool
     */
    public static function blocks_checkout() {
        $refusals = self::refusals();
        return $refusals && array() !== array_intersect(self::used(), array_keys($refusals));
    }

    /**
     * The addresses an order placed in this request would send: checkout (cancel), order received (return, 1.3.0: W3)
     * and webhook.
     *
     * @return string[]
     */
    private static function used() {
        $checkout = function_exists('wc_get_checkout_url') ? (string) wc_get_checkout_url() : '';
        return array_values(array_unique(array(self::origin($checkout), self::return_origin($checkout), self::origin(Caravel_Pay_Checkout::callback_url()))));
    }

    /**
     * Where the buyer returns after paying, as WooCommerce's get_return_url() builds it without an order: the order-received
     * page, then the woocommerce_get_return_url filter, which another plugin may use to send buyers elsewhere.
     *
     * @param string $checkout Checkout page URL.
     * @return string Origin, or '' when unknown.
     */
    private static function return_origin($checkout) {
        if ('' === $checkout) {
            return '';
        }
        $url = function_exists('wc_get_endpoint_url') ? (string) wc_get_endpoint_url('order-received', '', $checkout) : $checkout;
        try {
            $url = (string) apply_filters('woocommerce_get_return_url', $url, null); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        } catch (Throwable $e) {
            // A filter that needs a real order: keep the order-received page.
        }
        return self::origin($url);
    }

    /**
     * The connected address, for display.
     *
     * @return string
     */
    public static function connected() {
        $connection = Caravel_Pay_Connection::connection();
        $origin = self::origin(isset($connection['site_url']) ? $connection['site_url'] : '');
        $origins = self::accepted_origins();
        return in_array($origin, $origins, true) ? $origin : (string) reset($origins);
    }

    /**
     * This shop's address, as Reconnect would send it, for display.
     *
     * @return string
     */
    public static function shop() {
        return self::origin(Caravel_Pay_Connection::site_url());
    }

    /**
     * True when this shop's own address was refused, so reconnecting repairs it. A language or second domain is not: the
     * main address in WordPress is still the connected one, and reconnecting from there would break it.
     *
     * 1.3.0 (W4): the https form counts too. An http address whose https form is the connected one did not move:
     * checkouts on https still work, and Reconnect can't help (Caravel Pay connects https addresses only). It is shown as
     * a refused address, with the advice to use https.
     *
     * @return bool
     */
    public static function shop_refused() {
        $refusals = self::refusals();
        $shop = self::shop();
        return isset($refusals[$shop]) && !self::accepts_either($shop) && !self::accepts_either(self::origin(get_option('home', '')));
    }

    /**
     * The https form of an origin.
     *
     * @param string $origin Origin.
     * @return string
     */
    private static function secure($origin) {
        return 0 === strpos($origin, 'http://') ? 'https://' . substr($origin, 7) : $origin;
    }

    /**
     * Whether the origin itself or its https form is a connected address (1.3.0, W4).
     *
     * @param string $origin Origin.
     * @return bool
     */
    private static function accepts_either($origin) {
        return self::accepts($origin) || self::accepts(self::secure($origin));
    }

    /**
     * Refused addresses that are not this shop's own.
     *
     * @return string[]
     */
    public static function others_refused() {
        $refusals = self::refusals();
        if (self::shop_refused()) {
            unset($refusals[self::shop()]);
        }
        return array_keys($refusals);
    }

    /**
     * @return string
     */
    public static function changed_text() {
        return __('Your shop\'s address has changed since you connected Caravel Pay. Reconnect to accept payments again.', 'caravel-pay');
    }

    /**
     * Both addresses in one line.
     *
     * @param string $shop Address in use now.
     * @return string
     */
    public static function both_text($shop) {
        /* translators: 1: address the store was connected with, 2: address of the shop now */
        return sprintf(__('Connected address: %1$s. This shop\'s address: %2$s.', 'caravel-pay'), self::connected(), $shop);
    }

    /**
     * @param string $origin Refused origin.
     * @return string
     */
    public static function other_text($origin) {
        /* translators: %s: address of the shop */
        return sprintf(__('Caravel Pay refused an order that used the address %s.', 'caravel-pay'), $origin);
    }

    /**
     * The self-check line: both addresses, and whether they match. Compares what an order would send: site, checkout and
     * webhook address. Display only, this never hides anything.
     *
     * @return string
     */
    public static function check_text() {
        foreach (array_merge(array(self::shop()), self::used()) as $origin) {
            if ('' !== $origin && !self::accepts($origin)) {
                return self::both_text($origin) . ' ' . __('They differ. Caravel Pay accepts orders only on the connected address, with or without www. Click Reconnect if this shop moved.', 'caravel-pay');
            }
        }
        return self::both_text(self::shop()) . ' ' . __('They match.', 'caravel-pay');
    }

    /**
     * Whether this admin page may show the notice: the plugins list and Caravel Pay's own settings pages.
     *
     * @return bool
     */
    private static function own_screen() {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        return (is_object($screen) && isset($screen->id) && 'plugins' === $screen->id)
            || Caravel_Pay_Onboarding::on_settings_page() || Caravel_Pay_Onboarding::on_settings_page(Caravel_Pay_Orders::REVOLUT_ID);
    }

    /**
     * The refused address to tell this user about now: the shop's own first, then the newest other one; '' for none.
     *
     * @return string
     */
    public static function notice_origin() {
        if (!current_user_can('manage_woocommerce') || !self::own_screen()) {
            return '';
        }
        $refusals = self::refusals();
        foreach (array_merge(self::shop_refused() ? array(self::shop()) : array(), self::others_refused()) as $origin) {
            if (!in_array(get_current_user_id(), $refusals[$origin]['dismissed'], true)) {
                return $origin;
            }
        }
        return '';
    }

    /** The notice, with one-click Reconnect (only for the shop's own address) and Check again. */
    public static function admin_notice() {
        $origin = self::notice_origin();
        if ('' === $origin) {
            return;
        }
        $own = self::shop_refused() && self::shop() === $origin;
        add_action('admin_footer', array(__CLASS__, 'form'));
        $dismiss = add_query_arg('_wpnonce', wp_create_nonce(self::DISMISS), add_query_arg('address', rawurlencode($origin), admin_url('admin-ajax.php?action=caravel_pay_address')));
        echo '<div class="notice notice-error is-dismissible caravel-pay-address" data-dismiss-url="' . esc_url($dismiss) . '">';
        echo '<p><strong>' . esc_html($own ? self::changed_text() : self::other_text($origin)) . '</strong></p><p>';
        if ($own) {
            echo esc_html(self::both_text(self::shop()) . ' ' . __('Caravel Pay is hidden at checkout until this is fixed.', 'caravel-pay'));
            echo ' ' . esc_html__('On a test copy of your shop with its own database, reconnecting connects only the copy; your live shop keeps its connection. If this copy shares your live shop\'s database, reconnecting here moves the live shop\'s connection to this address.', 'caravel-pay');
        } else {
            /* translators: %s: address the store was connected with */
            echo esc_html(sprintf(__('This shop is connected as %s. Orders are accepted only there, with or without www, so Caravel Pay is hidden where the checkout uses the refused address. Keep the checkout on the connected address, also when each language has its own domain. If this shop no longer uses the refused address, dismiss this notice.', 'caravel-pay'), self::connected()));
        }
        if (0 === strpos($origin, 'http://')) {
            echo '</p><p>' . esc_html(Caravel_Pay_Connection::hint('invalid_url'));
        }
        echo '</p><p class="caravel-pay-address__actions">';
        if ($own) {
            echo '<button type="submit" form="caravel-pay-address" name="run" value="reconnect" class="button button-primary">' . esc_html__('Reconnect', 'caravel-pay') . '</button> ';
        }
        echo '<button type="submit" form="caravel-pay-address" name="run" value="check" class="button">' . esc_html__('Check again', 'caravel-pay') . '</button></p></div>';
    }

    /** Outside every other form on the page, so a click cannot save or send anything else. */
    public static function form() {
        echo '<form method="post" id="caravel-pay-address" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="caravel_pay_address">';
        wp_nonce_field(self::ACTION);
        echo '</form>';
    }

    /** The notice's buttons. Reconnect does what the button on the settings page does, with the saved wallet. */
    public static function handle() {
        $method = isset($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
        if (!current_user_can('manage_woocommerce') || 'POST' !== $method) {
            wp_die(esc_html__('You are not allowed to do this.', 'caravel-pay'), '', array('response' => 403));
        }
        check_admin_referer(self::ACTION);
        $run = isset($_POST['run']) ? sanitize_key(wp_unslash($_POST['run'])) : '';
        $messages = 'reconnect' === $run && class_exists('Caravel_Pay_Gateway') ? Caravel_Pay_Gateway::reconnect() : array(self::check());
        set_transient(self::result_key(), $messages, 120);
        // WordPress allows redirects to the site address only; after a move wp-admin can be on another one.
        add_filter('allowed_redirect_hosts', function ($hosts) {
            $hosts[] = (string) wp_parse_url(admin_url(), PHP_URL_HOST);
            return $hosts;
        });
        wp_safe_redirect(admin_url('admin.php?page=wc-settings&tab=checkout&section=caravel_pay'));
        exit;
    }

    /**
     * Ask Caravel Pay again which addresses it accepts.
     *
     * @return array{0:string,1:string} 'success' or 'error', and the message.
     */
    private static function check() {
        $state = Caravel_Pay_Connection::refresh_state(5);
        if (!empty($state['error'])) {
            return array('error', __('The status could not be refreshed just now; this is the last known status.', 'caravel-pay'));
        }
        if (empty($state['origins'])) {
            self::clear(); // Caravel Pay named no addresses: let the next order decide.
        }
        $left = array_keys(self::refusals());
        if (!$left) {
            return array('success', __('Caravel Pay accepts this shop\'s address. The payment method can be shown at checkout again.', 'caravel-pay'));
        }
        /* translators: %s: address of the shop */
        return array('error', sprintf(__('Caravel Pay still doesn\'t accept orders on %s.', 'caravel-pay'), implode(', ', $left)));
    }

    /**
     * @return string
     */
    private static function result_key() {
        return 'caravel_pay_address_' . get_current_user_id();
    }

    /** On the settings page: the outcome of the button, once. */
    public static function render_result() {
        $messages = get_transient(self::result_key());
        if (!is_array($messages)) {
            return;
        }
        delete_transient(self::result_key());
        foreach ($messages as $message) {
            echo '<div class="notice notice-' . esc_attr($message[0]) . ' inline"><p>' . esc_html($message[1]) . '</p></div>';
        }
    }

    /** The notice's close button: this user has read about this address. */
    public static function dismiss() {
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => __('You are not allowed to do this.', 'caravel-pay')), 403);
        }
        check_ajax_referer(self::DISMISS, '_wpnonce');
        $origin = isset($_GET['address']) ? self::origin(sanitize_text_field(wp_unslash($_GET['address']))) : '';
        $refusals = self::refusals();
        if (isset($refusals[$origin]) && !in_array(get_current_user_id(), $refusals[$origin]['dismissed'], true)) {
            $refusals[$origin]['dismissed'][] = get_current_user_id();
            self::save($refusals);
        }
        wp_send_json_success();
    }
}
