<?php
/**
 * The WooCommerce payment gateway.
 *
 * @package CaravelPay
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Caravel Pay gateway (id `caravel_pay`) for classic checkout; Blocks uses the same process_payment().
 * Settings: Enable, Payout wallet, Title, Description. Saving connects the store.
 */
class Caravel_Pay_Gateway extends WC_Payment_Gateway {
    /**
     * True when the store shows its own icon: an imported one, or one set with the caravel_pay_icon_url filter.
     *
     * @var bool
     */
    private $own_icon = false;

    public function __construct() {
        $this->id = Caravel_Pay_Orders::GATEWAY_ID;
        $this->method_title = __('Caravel Pay', 'caravel-pay');
        $this->method_description = __('Card, Apple Pay and Google Pay. Each payment is sent to your own Polygon wallet, minus the 2% Caravel fee.', 'caravel-pay');
        if (!self::setup_done()) { // also in REST: WooCommerce's Payments page reads it from there
            $this->method_description = __('Setup needed: paste your payout wallet.', 'caravel-pay') . ' ' . $this->method_description;
        }
        $this->has_fields = false;
        $this->supports = array('products');
        $this->init_form_fields();
        $this->init_settings();
        $this->enabled = $this->get_option('enabled', 'no');
        $this->title = self::shown_title($this->get_option('title', self::default_title()));
        $this->description = $this->get_option('description', '');
        $this->icon = $this->resolve_icon();
        add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
    }

    /**
     * @return string
     */
    public static function default_title() {
        return __('Card, Apple Pay or Google Pay', 'caravel-pay');
    }

    /** The default title as stores saved it before 1.2.16 shipped translations. */
    const DEFAULT_TITLE_EN = 'Card, Apple Pay or Google Pay';

    /**
     * 1.2.16: the title buyers see. A store that saved its settings with the default title has it stored in English;
     * that exact text is shown in the site's language (the bundled French, for example). Any other title is shown as
     * the store typed it.
     *
     * @param string $title Stored title.
     * @return string
     */
    public static function shown_title($title) {
        return self::DEFAULT_TITLE_EN === $title ? self::default_title() : $title;
    }

    /**
     * An imported icon wins; otherwise the bundled card icon. Either way the URL stays in $this->icon for code that
     * reads it; the checkout row shows the logos instead unless the store has its own icon (see checkout_logos()).
     *
     * @return string
     */
    private function resolve_icon() {
        $configured = Caravel_Pay_Import::icon_url($this->get_option('icon_url', ''));
        $default = plugins_url('assets/icon.svg', CARAVEL_PAY_FILE);
        $icon = '' !== $configured ? $configured : $default;
        /**
         * Filters the checkout icon URL ('' for none). Any other URL than the bundled card icon is shown instead of
         * the checkout logos.
         *
         * @param string $icon Icon URL.
         */
        $icon = (string) apply_filters('caravel_pay_icon_url', $icon);
        $this->own_icon = '' !== $configured || $icon !== $default;
        return $icon;
    }

    /**
     * The logos for the checkout row (since 1.2.7), from the "Checkout logos" setting. Empty when the store shows its own
     * icon, or chose the plain card icon.
     *
     * @return array<int,array{brand:string,src:string,alt:string}>
     */
    public function checkout_logos() {
        if ($this->own_icon) {
            return array();
        }
        return Caravel_Pay_Logos::tiles($this->get_option('logos', Caravel_Pay_Logos::CAROUSEL));
    }

    /**
     * The checkout row's logos, or the icon as WooCommerce draws it.
     *
     * @return string
     */
    public function get_icon() {
        $logos = $this->checkout_logos();
        if (!$logos) {
            return parent::get_icon();
        }
        // WooCommerce's own filter, applied exactly as WC_Payment_Gateway::get_icon() does, so theme and store filters keep working.
        return (string) apply_filters('woocommerce_gateway_icon', Caravel_Pay_Logos::html($logos), $this->id); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
    }

    public function init_form_fields() {
        $this->form_fields = array(
            'enabled' => array(
                'title' => __('Enable', 'caravel-pay'),
                'type' => 'checkbox',
                'label' => __('Show Caravel Pay at checkout', 'caravel-pay'),
                'default' => 'no',
            ),
            'payout_address' => array(
                'title' => __('Payout wallet', 'caravel-pay'),
                'type' => 'text',
                'default' => '',
                'placeholder' => '0x…',
                'description' => __('Your Polygon address, starting with 0x. Use a wallet you control, not an exchange deposit address or a contract. Check it twice: payouts can\'t be reversed. Saving a different wallet reconnects your store; orders already started keep the previous one.', 'caravel-pay')
                    . '<br>' . __('Saving connects your store to Caravel Pay and sends your site address, this wallet and your site\'s admin email address (for operational notices only).', 'caravel-pay'),
                'custom_attributes' => array('autocomplete' => 'off', 'spellcheck' => 'false', 'pattern' => '^0x[0-9a-fA-F]{40}$'),
            ),
            'title' => array(
                'title' => __('Title', 'caravel-pay'),
                'type' => 'text',
                'default' => self::default_title(),
                'description' => __('What buyers see at checkout.', 'caravel-pay'),
            ),
            'description' => array(
                'title' => __('Description', 'caravel-pay'),
                'type' => 'textarea',
                'default' => '',
                'description' => __('Optional short line under the title.', 'caravel-pay'),
            ),
            'logos' => array(
                'title' => __('Checkout logos', 'caravel-pay'),
                'type' => 'select',
                'default' => Caravel_Pay_Logos::CAROUSEL,
                'options' => Caravel_Pay_Logos::options(),
                'description' => __('Shown next to the title, fading into each other in one small box. Buyers whose device asks for less motion see the Visa and Mastercard logos side by side.', 'caravel-pay')
                    . ' ' . __('An imported icon is shown instead while one is set.', 'caravel-pay'),
            ),
            'icon_url' => array(
                'title' => __('Icon', 'caravel-pay'),
                'type' => 'caravel_icon',
                'default' => '',
            ),
            'fee_mode' => array(
                'title' => __('Who pays the fees', 'caravel-pay'),
                'type' => 'select',
                'default' => Caravel_Pay_Fees::SELLER,
                'options' => Caravel_Pay_Fees::options(),
                'description' => __('Seller pays everything: your buyer pays the order total, and the card provider\'s fee and the 2% Caravel fee come off what you receive.', 'caravel-pay')
                    . ' ' . __('Split: the card provider\'s fee is added to your buyer\'s total, and you pay the 2% Caravel fee.', 'caravel-pay')
                    . ' ' . __('Buyer pays everything: the 2% Caravel fee is added to your buyer\'s total too, so you receive the full order total.', 'caravel-pay')
                    . ' ' . __('Buyers are told at checkout and on the payment page. Card surcharges are restricted in some countries (for example on consumer cards in the EU and the UK): check your local rules before passing fees on.', 'caravel-pay'),
            ),
            // 1.2.8: card providers that pay in USDT or ETH on Ethereum. On by default, also for stores that update; see
            // Caravel_Pay_Ethereum_Payouts for when it is sent to Caravel Pay.
            Caravel_Pay_Ethereum_Payouts::FIELD => array(
                'title' => __('Ethereum payouts', 'caravel-pay'),
                'type' => 'checkbox',
                'label' => __('Allow Ethereum payouts', 'caravel-pay'),
                'default' => 'yes',
                'description' => __('Some card providers pay in ETH or USDT on Ethereum instead of USDC on Polygon. With this on, those payments are paid out on Ethereum to the same wallet address, in the coin that arrived. Use a wallet you control, not an exchange deposit address or a contract. Untick to accept Polygon only.', 'caravel-pay'),
            ),
            // Track AP: PayPal and Venmo buyers in the US pay in PYUSD on Ethereum. Off by default; the merchant opts in.
            'pyusd_ethereum' => array(
                'title' => __('PayPal and Venmo (US buyers)', 'caravel-pay'),
                'type' => 'checkbox',
                'label' => __('Let US buyers pay from PayPal or Venmo. I accept PYUSD on Ethereum for those orders.', 'caravel-pay'),
                'default' => 'no',
                'description' => '<strong>' . __('Read this before you turn it on:', 'caravel-pay') . '</strong> '
                    . __('For orders paid with PayPal or Venmo you are paid in PYUSD (PayPal USD) on the Ethereum network, not in USDC on Polygon, minus the 2% Caravel fee. Caravel never swaps or bridges it.', 'caravel-pay')
                    . ' ' . __('Use a wallet you control, not an exchange deposit address or a contract. It must accept ERC-20 tokens on Ethereum.', 'caravel-pay')
                    . ' ' . __('Orders from 25 US dollars. New orders only: orders already started keep their settings.', 'caravel-pay')
                    . ' ' . __('If it cannot be turned on for your store, saving tells you and leaves it off.', 'caravel-pay'),
            ),
            'pyusd_payout_address' => array(
                'title' => __('Ethereum payout address for PYUSD', 'caravel-pay'),
                'type' => 'text',
                'default' => '',
                'placeholder' => __('Empty: your payout wallet above', 'caravel-pay'),
                'description' => __('Leave empty to receive PYUSD at your payout wallet above (the same 0x address, on Ethereum). Checked like your payout wallet: no exchange or contract address.', 'caravel-pay'),
                'custom_attributes' => array('autocomplete' => 'off', 'spellcheck' => 'false', 'pattern' => '^(0x[0-9a-fA-F]{40})?$'),
            ),
            // 1.2.11: test checkouts in the sandbox (no real payment); only shop managers see the gateway meanwhile.
            Caravel_Pay_Test::FIELD => array(
                'title' => __('Test mode', 'caravel-pay'),
                'type' => 'checkbox',
                'label' => __('Create test checkouts (no real payment)', 'caravel-pay'),
                'default' => 'no',
                'description' => __('Test checkouts show a test panel instead of payment options: pick pay in full, pay part, pay after expiry or let it expire, and your store gets the same signed webhooks, marked as test. Nothing is charged and no money moves.', 'caravel-pay')
                    . ' ' . __('While this is on, only logged-in shop managers see Caravel Pay at checkout, and test orders are put on hold with a "TEST — not paid" note instead of being completed. Turn it off before taking real orders.', 'caravel-pay'),
            ),
            'fx_buffer' => array(
                'title' => __('Exchange-rate buffer (%)', 'caravel-pay'),
                'type' => 'text',
                'default' => '0',
                'css' => 'width: 5em;',
                'description' => __('Only for stores that don\'t price in US dollars. Buyers are charged in US dollars at the exchange rate of the moment they check out, and you are paid in USDC.', 'caravel-pay')
                    . ' ' . __('A buffer adds a margin to the converted amount, to cover exchange-rate movement until you convert your USDC. 0 to 5. Leave it at 0 to charge the plain converted amount.', 'caravel-pay'),
                'sanitize_callback' => array(__CLASS__, 'sanitize_fx_buffer'),
            ),
        );
    }

    /**
     * The buffer as a percentage with at most two decimals, 0 to 5. Anything else is saved as 0.
     *
     * @param mixed $value Posted value.
     * @return string
     */
    public static function sanitize_fx_buffer($value) {
        $value = str_replace(',', '.', trim((string) $value));
        if (!is_numeric($value) || (float) $value <= 0) {
            return '0';
        }
        return rtrim(rtrim(number_format(min(5, (float) $value), 2, '.', ''), '0'), '.');
    }

    /**
     * WooCommerce calls this when the settings are saved.
     *
     * @param string $key   Field key.
     * @param mixed  $value Posted value.
     * @return string
     */
    public function validate_fx_buffer_field($key, $value) {
        return self::sanitize_fx_buffer($value);
    }

    /**
     * What buyers read under the payment method: your description, plus the fee line when a fee is added at payment
     * and, in a store that doesn't price in US dollars, the line saying the charge is in US dollars.
     *
     * @return string
     */
    public function checkout_description() {
        $description = (string) $this->get_description();
        $notices = array_values(array_filter(array(Caravel_Pay_Currency::buyer_notice(null, Caravel_Pay_Currency::checkout_total()), Caravel_Pay_Fees::buyer_notice()), 'strlen'));
        if (!$notices) {
            return $description;
        }
        $notice = implode("\n\n", $notices);
        return '' === trim(wp_strip_all_tags($description)) ? $notice : $description . "\n\n" . $notice;
    }

    /**
     * The imported icon row: shown only when an icon was imported, with a way back to the default.
     *
     * @param string $key  Field key.
     * @param array  $data Field data.
     * @return string
     */
    public function generate_caravel_icon_html($key, $data) {
        $value = Caravel_Pay_Import::icon_url($this->get_option($key, ''));
        if ('' === $value) {
            return '';
        }
        $field = $this->get_field_key($key);
        ob_start();
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc"><?php echo esc_html($data['title']); ?></th>
            <td class="forminp">
                <img src="<?php echo esc_url($value); ?>" alt="" class="caravel-pay-icon-preview" />
                <label for="<?php echo esc_attr($field); ?>_reset">
                    <input type="checkbox" name="<?php echo esc_attr($field); ?>_reset" id="<?php echo esc_attr($field); ?>_reset" value="1" />
                    <?php esc_html_e('Remove the imported icon and use the checkout logos above', 'caravel-pay'); ?>
                </label>
            </td>
        </tr>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * @param string $key   Field key.
     * @param mixed  $value Posted value (unused: the row has no text input).
     * @return string
     */
    public function validate_caravel_icon_field($key, $value) {
        $reset = $this->get_field_key($key) . '_reset';
        if (!empty($_POST[$reset])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the settings nonce.
            return '';
        }
        return Caravel_Pay_Import::icon_url($this->get_option($key, ''));
    }

    /**
     * @param string $key   Field key.
     * @param mixed  $value Posted value.
     * @return string
     */
    public function validate_logos_field($key, $value) {
        return Caravel_Pay_Logos::mode(is_string($value) ? sanitize_key(wp_unslash($value)) : '');
    }

    /**
     * @param string $key   Field key.
     * @param mixed  $value Posted value.
     * @return string
     */
    public function validate_payout_address_field($key, $value) {
        $value = is_string($value) ? trim($value) : '';
        if ('' === $value) {
            return '';
        }
        $address = Caravel_Pay_API::address($value);
        if (null === $address) {
            self::admin_error(__('The payout wallet must be a Polygon address: 0x followed by 40 hexadecimal characters. The previous wallet was kept.', 'caravel-pay'));
            return $this->get_option($key, '');
        }
        return $address;
    }

    /**
     * @param string $key   Field key.
     * @param mixed  $value Posted value.
     * @return string
     */
    public function validate_title_field($key, $value) {
        $value = is_string($value) ? sanitize_text_field(wp_unslash($value)) : '';
        return '' === trim($value) ? self::default_title() : $value;
    }

    /**
     * Save, then connect when needed (first save, wallet changed, or Reconnect).
     *
     * @return bool
     */
    public function process_admin_options() {
        $force = isset($_POST['save']) && 'caravel_pay_reconnect' === sanitize_text_field(wp_unslash($_POST['save'])); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the settings nonce.
        $was_test = Caravel_Pay_Test::enabled();
        $saved = parent::process_admin_options();
        if ($was_test && !Caravel_Pay_Test::enabled()) {
            self::admin_message(Caravel_Pay_Test::live_message());
        }
        $wallet = (string) $this->get_option('payout_address', '');
        if ('' === $wallet) {
            if ($force || Caravel_Pay_Connection::is_connected()) {
                self::admin_error(__('Enter your payout wallet to connect. Caravel Pay stays hidden at checkout without one.', 'caravel-pay'));
            }
            return $saved;
        }
        $result = Caravel_Pay_Connection::after_save($wallet, $force);
        if (in_array($result['result'], array('connected', 'unchanged'), true)) {
            $wanted = 'yes' === $this->get_option('pyusd_ethereum', 'no');
            if (!self::save_payout_options($wanted, (string) $this->get_option('pyusd_payout_address', ''))) {
                // Not saved remotely: the setting shows what is really on. That is the state Caravel Pay last confirmed
                // for this merchant: still on with its address (a refused or failed change), else off (for example not
                // available for this store yet).
                $confirmed = self::confirmed_pyusd('unchanged' === $result['result']);
                if (null !== $confirmed) {
                    $this->update_option('pyusd_ethereum', 'yes');
                    $this->update_option('pyusd_payout_address', $confirmed);
                    self::admin_error(__('PayPal and Venmo are still on for new orders, with the Ethereum payout address saved before.', 'caravel-pay'));
                } elseif ($wanted) {
                    $this->update_option('pyusd_ethereum', 'no');
                }
            }
        }
        if ('connected' === $result['result']) {
            if (!empty($result['changed'])) {
                /* translators: %s: wallet */
                self::admin_message(sprintf(__('Payout wallet changed. Payouts for new orders go to %s; orders already started keep the previous wallet.', 'caravel-pay'), $wallet));
            } elseif (!empty($result['first'])) {
                self::admin_message(__('Your store is connected to Caravel Pay.', 'caravel-pay'));
            } else {
                self::admin_message(__('Reconnected to Caravel Pay. New credentials were saved.', 'caravel-pay'));
            }
            if ('pending_review' === $result['status']) {
                self::admin_message(__('Caravel Pay is reviewing this store. It stays hidden at checkout until it is approved.', 'caravel-pay'));
            }
        } elseif ('failed' === $result['result']) {
            $error = $result['error'];
            $code = Caravel_Pay_API::error_code($error);
            if (!empty($result['changed'])) {
                /* translators: 1: error, 2: hint */
                self::admin_error(sprintf(__('The new payout wallet was not connected: %1$s Payouts still go to the previous wallet. %2$s', 'caravel-pay'), $error->get_error_message(), Caravel_Pay_Connection::hint($code)));
            } else {
                /* translators: 1: error, 2: hint */
                self::admin_error(sprintf(__('Could not connect to Caravel Pay: %1$s %2$s', 'caravel-pay'), $error->get_error_message(), Caravel_Pay_Connection::hint($code)));
            }
        }
        if (in_array($result['result'], array('connected', 'unchanged'), true)) {
            $this->apply_ethereum_payouts();
        }
        return $saved;
    }

    /**
     * 1.2.8: send "Allow Ethereum payouts" to Caravel Pay (only what differs) and report the outcome. After a refusal
     * the setting shows what Caravel Pay really has.
     */
    private function apply_ethereum_payouts() {
        $wanted = 'yes' === $this->get_option(Caravel_Pay_Ethereum_Payouts::FIELD, 'yes');
        $sync = Caravel_Pay_Ethereum_Payouts::sync($wanted);
        if ($sync['box'] !== $wanted) {
            $this->update_option(Caravel_Pay_Ethereum_Payouts::FIELD, $sync['box'] ? 'yes' : 'no');
        }
        if ('refused' === $sync['result']) {
            self::admin_error(Caravel_Pay_Ethereum_Payouts::message('refused', $sync['error']));
        } elseif ('unreachable' === $sync['result']) {
            self::admin_error(Caravel_Pay_Ethereum_Payouts::message($sync['retry'] ? 'unreachable' : 'gave_up', $sync['error']));
        } elseif ('synced' === $sync['result']) {
            if ($sync['on']) {
                self::admin_message(Caravel_Pay_Ethereum_Payouts::message('on'));
            } elseif ($sync['off']) {
                self::admin_message(Caravel_Pay_Ethereum_Payouts::message('off'));
            } elseif ($wanted && !$sync['offered']) {
                self::admin_message(Caravel_Pay_Ethereum_Payouts::message('not_offered'));
            }
        }
    }

    /**
     * Track AP: send the PayPal / Venmo opt-in (PYUSD on Ethereum) to Caravel Pay. Turning it on confirms the warning shown
     * under the setting. Nothing is sent while the store is not connected.
     *
     * Only a change is sent (the last state Caravel Pay confirmed is kept in the caravel_pay_payout_options option, with
     * the merchant it was confirmed for), so a store that never turns it on makes no extra request. Each connect is a new
     * merchant whose options start off (since 1.2.9 the opt-in is sent again for it).
     *
     * @param bool   $enabled Opt in.
     * @param string $address Ethereum payout address ('' = the payout wallet).
     * @return bool True when Caravel Pay has the wanted state.
     */
    private static function save_payout_options($enabled, $address) {
        if (!Caravel_Pay_Connection::is_connected()) {
            return false;
        }
        $wanted = Caravel_Pay_Connection::merchant_id() . ':' . ($enabled ? 'on:' . strtolower(trim($address)) : 'off');
        $last = (string) get_option('caravel_pay_payout_options', '');
        // Off needs no request unless it was confirmed on for this merchant, or by 1.2.8 and older (saved as "on:…",
        // without the merchant).
        if ($wanted === $last || (!$enabled && null === self::confirmed_pyusd() && 0 !== strpos($last, 'on:'))) {
            return true;
        }
        $option = array('enabled' => (bool) $enabled);
        if ($enabled) {
            $option['acknowledge'] = 'PYUSD_ON_ETHEREUM';
            if ('' !== trim($address)) {
                $option['payout_address'] = trim($address);
            }
        }
        $answer = Caravel_Pay_API::signed('POST', '/v1/merchant/payout-options', array('pyusd_ethereum' => $option));
        if (is_wp_error($answer)) {
            /* translators: %s: error */
            self::admin_error(sprintf(__('PayPal and Venmo setting not saved: %s', 'caravel-pay'), $answer->get_error_message()));
            return false;
        }
        update_option('caravel_pay_payout_options', $wanted, false);
        if ($enabled && !empty($answer['pyusd_ethereum']['enabled'])) {
            /* translators: %s: Ethereum address */
            self::admin_message(sprintf(__('PayPal and Venmo are on for new orders. PYUSD is paid on Ethereum to %s.', 'caravel-pay'), (string) $answer['pyusd_ethereum']['payout_address']));
        }
        return true;
    }

    /**
     * The PayPal and Venmo state Caravel Pay last confirmed for the current merchant: the Ethereum payout address it is on
     * with ('' = the payout wallet), or null when it is off or was confirmed for another merchant.
     *
     * 1.2.8 and older saved "on:<address>" without the merchant: that is the merchant that was connected then. It still
     * counts while that merchant is the one connected ($same_merchant: this save did not connect a new one); a new
     * merchant's options start off.
     *
     * @param bool $same_merchant The merchant is the one that was connected before this save.
     * @return string|null
     */
    private static function confirmed_pyusd($same_merchant = false) {
        $merchant = Caravel_Pay_Connection::merchant_id();
        if ('' === $merchant) {
            return null;
        }
        $last = (string) get_option('caravel_pay_payout_options', '');
        $on = $merchant . ':on:';
        if (0 === strpos($last, $on)) {
            return (string) substr($last, strlen($on));
        }
        return $same_merchant && 0 === strpos($last, 'on:') ? (string) substr($last, 3) : null;
    }

    /**
     * @param string $message Message.
     */
    private static function admin_error($message) {
        if (class_exists('WC_Admin_Settings')) {
            WC_Admin_Settings::add_error($message);
        }
    }

    /**
     * @param string $message Message.
     */
    private static function admin_message($message) {
        if (class_exists('WC_Admin_Settings')) {
            WC_Admin_Settings::add_message($message);
        }
    }

    /**
     * 1.2.12: setup is done once a payout wallet is saved and connected.
     *
     * @return bool
     */
    public static function setup_done() {
        $settings = get_option('woocommerce_' . Caravel_Pay_Orders::GATEWAY_ID . '_settings', array());
        $wallet = is_array($settings) && isset($settings['payout_address']) ? (string) $settings['payout_address'] : '';
        return null !== Caravel_Pay_API::address($wallet) && Caravel_Pay_Connection::is_connected();
    }

    /**
     * 1.2.12: WooCommerce › Payments shows that setup is unfinished (and its Enable toggle opens these settings)
     * until the store is connected, instead of a green "Active" that buyers would never see.
     *
     * @return bool
     */
    public function needs_setup() {
        return !self::setup_done();
    }

    /**
     * Read by WooCommerce's Payments settings page.
     *
     * @return bool
     */
    public function is_account_connected() {
        return self::setup_done();
    }

    /**
     * Hidden unless enabled, priced in a supported currency, connected and active.
     *
     * @return bool
     */
    public function is_available() {
        if ('yes' !== $this->enabled || !Caravel_Pay_Currency::supported(Caravel_Pay_Currency::store())) {
            return false;
        }
        if (null === Caravel_Pay_API::address($this->get_option('payout_address', ''))) {
            return false;
        }
        // Test mode (1.2.11): only shop managers see it; a merchant waiting for approval (or paused) can still test.
        if (!Caravel_Pay_Test::allows_checkout()) {
            return false;
        }
        if (!Caravel_Pay_Connection::checkout_ready() && !Caravel_Pay_Test::connection_ready()) {
            return false;
        }
        return parent::is_available();
    }

    public function payment_fields() {
        $description = $this->checkout_description();
        if ('' !== trim(wp_strip_all_tags((string) $description))) {
            echo wp_kses_post(wpautop(wptexturize($description)));
        }
    }

    /**
     * @param int $order_id Order id.
     * @return array
     */
    public function process_payment($order_id) {
        $order = wc_get_order($order_id);
        if (!$order) {
            wc_add_notice(__('This order could not be found.', 'caravel-pay'), 'error');
            return array('result' => 'failure');
        }
        $result = Caravel_Pay_Checkout::start($order_id, $this->get_return_url($order), wc_get_checkout_url());
        if (is_wp_error($result)) {
            wc_add_notice($result->get_error_message(), 'error');
            return array('result' => 'failure');
        }
        return array('result' => 'success', 'redirect' => $result['redirect']);
    }

    /**
     * Settings page: status line, Reconnect, the documented fields and the import from another card-to-crypto plugin.
     */
    public function admin_options() {
        // Fresh from the database: an owed Ethereum payouts change may have updated the setting earlier in this request.
        $this->init_settings();
        if (Caravel_Pay_Connection::is_connected()) {
            Caravel_Pay_Connection::refresh_state(5);
        }
        $view = Caravel_Pay_Connection::status_view();
        echo '<h2>' . esc_html($this->get_method_title());
        if (function_exists('wc_back_link')) {
            wc_back_link(__('Return to payments', 'caravel-pay'), admin_url('admin.php?page=wc-settings&tab=checkout'));
        }
        echo '</h2>';
        echo wp_kses_post(wpautop($this->get_method_description()));
        $this->render_notices();
        ?>
        <div class="caravel-pay-status caravel-pay-status--<?php echo esc_attr($view['state']); ?>">
            <p class="caravel-pay-status__line">
                <span class="caravel-pay-status__dot" aria-hidden="true"></span>
                <strong><?php echo esc_html($view['label']); ?></strong>
                <?php if ('' !== $view['detail']) : ?>
                    <span class="caravel-pay-status__detail"><?php echo esc_html($view['detail']); ?></span>
                <?php endif; ?>
            </p>
            <?php if (!empty($view['tokens'])) : ?>
                <p class="caravel-pay-status__tokens"><?php echo esc_html($view['tokens']); ?></p>
            <?php endif; ?>
            <?php if ('' !== $view['hint']) : ?>
                <p class="caravel-pay-status__hint"><?php echo esc_html($view['hint']); ?></p>
            <?php endif; ?>
            <?php if ('' !== (string) $this->get_option('payout_address', '')) : ?>
                <p>
                    <button type="submit" name="save" value="caravel_pay_reconnect" class="button"><?php esc_html_e('Reconnect', 'caravel-pay'); ?></button>
                    <span class="description"><?php esc_html_e('Saves the settings and asks Caravel Pay for new credentials. Use it after fixing a connection problem.', 'caravel-pay'); ?></span>
                </p>
            <?php endif; ?>
        </div>
        <?php
        Caravel_Pay_Onboarding::render_first_order_box();
        echo '<table class="form-table">' . $this->generate_settings_html($this->get_form_fields(), false) . '</table>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WooCommerce escapes each field.
        echo '<p class="description">' . esc_html__('Buyers who pay with Revolut can also get their own checkout choice, opened on Revolut only.', 'caravel-pay')
            . ' <a href="' . esc_url(admin_url('admin.php?page=wc-settings&tab=checkout&section=' . Caravel_Pay_Orders::REVOLUT_ID)) . '">' . esc_html__('Set up the Revolut choice', 'caravel-pay') . '</a></p>';
        $this->render_import();
    }

    /**
     * Environment warnings above the settings.
     */
    private function render_notices() {
        $warnings = array();
        if (Caravel_Pay_Test::enabled()) {
            $warnings[] = __('Test mode is on: checkouts are test checkouts with no real payment, and only shop managers see Caravel Pay at checkout.', 'caravel-pay');
        }
        $store_currency = Caravel_Pay_Currency::store();
        if (!Caravel_Pay_Currency::supported($store_currency)) {
            /* translators: 1: currency code, 2: list of currency codes */
            $warnings[] = sprintf(__('Your store currency (%1$s) isn\'t supported yet, so Caravel Pay is hidden at checkout. Supported: %2$s.', 'caravel-pay'), $store_currency, implode(', ', array_keys(Caravel_Pay_Currency::decimals_map())));
        } elseif (Caravel_Pay_Currency::USD !== $store_currency) {
            /* translators: %s: currency code */
            $warnings[] = sprintf(__('Your store prices in %s. Buyers are charged in US dollars at the exchange rate of the moment they check out, and you are paid in USDC. Orders keep their own total and currency.', 'caravel-pay'), $store_currency);
        }
        $scheme = wp_parse_url(home_url(), PHP_URL_SCHEME);
        $host = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        if ('https' !== $scheme && !Caravel_Pay_API::is_loopback($host)) {
            $warnings[] = __('Your site address does not use HTTPS. Caravel Pay needs HTTPS to connect and to send webhooks.', 'caravel-pay');
        }
        if ('' === Caravel_Pay_API::base()) {
            $warnings[] = Caravel_Pay_Connection::hint('invalid_api_base');
        } elseif (Caravel_Pay_API::DEFAULT_BASE !== Caravel_Pay_API::base()) {
            /* translators: %s: API address */
            $warnings[] = sprintf(__('Using the Caravel Pay API at %s (set in code).', 'caravel-pay'), Caravel_Pay_API::base());
        }
        foreach ($warnings as $warning) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html($warning) . '</p></div>';
        }
        $ethereum = Caravel_Pay_Ethereum_Payouts::settings_notice();
        if ('' !== $ethereum) {
            echo '<div class="notice notice-error inline caravel-pay-ethereum-refused"><p>' . esc_html($ethereum) . '</p></div>';
        }
        $imported = isset($_GET['caravel_pay_imported']) ? sanitize_key(wp_unslash($_GET['caravel_pay_imported'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
        // 1.2.16: the redirect names the plugin read (a key of Caravel_Pay_Import::plugins()); '1' is the 1.2.15 PayGate link.
        // The success notice shows only when that same plugin is detected on this site (it is only read, so it is still
        // there after a real import); a hand-made link for another plugin shows nothing.
        $imported_key = '1' === $imported ? 'paygate' : $imported;
        $imported_from = Caravel_Pay_Import::wallet_only($imported_key) ? '' : Caravel_Pay_Import::name($imported_key);
        if ('' !== $imported_from) {
            $detected = Caravel_Pay_Import::detected();
            if (!$detected || $detected['plugin'] !== $imported_key) {
                $imported_from = '';
            }
        }
        if ('' !== $imported_from) {
            /* translators: %s: name of the other payment plugin the settings were read from */
            echo '<div class="notice notice-success inline"><p>' . esc_html(sprintf(__('Imported the title, description and icon from %s. Paste the payout wallet below if you want payouts to go to the same wallet, then save.', 'caravel-pay'), $imported_from)) . '</p></div>';
        } elseif ('0' === $imported) {
            echo '<div class="notice notice-error inline"><p>' . esc_html__('No settings from another payment plugin were found to import.', 'caravel-pay') . '</p></div>';
        }
    }

    /**
     * "Import from … plugin": shown only when another card-to-crypto plugin's gateway settings exist on this
     * site, and only for that plugin (one at a time, see Caravel_Pay_Import::sources()).
     */
    private function render_import() {
        $sources = Caravel_Pay_Import::sources();
        if (!$sources) {
            return;
        }
        $name = $sources[0]['name'];
        $wallet_only = !empty($sources[0]['wallet_only']);
        $listed = array_slice($sources, 0, Caravel_Pay_Import::MAX_LISTED);
        $more = count($sources) - count($listed);
        $wallets = array_filter(array_column($listed, 'wallet'));
        if ($wallet_only) {
            // A crypto plugin: its texts describe a crypto checkout, so only its saved payout wallet is offered.
            /* translators: %s: name of the other payment plugin found on this site */
            $heading = sprintf(__('Payout wallet from %s plugin', 'caravel-pay'), $name);
            /* translators: %1$s: name of the other payment plugin found on this site */
            $intro = sprintf(__('A payout wallet is saved in your %1$s plugin. Its checkout title and description are for crypto payments, so only the wallet is offered here. The %1$s plugin and its settings are only read, never changed, so you can run both side by side.', 'caravel-pay'), $name);
        } else {
            /* translators: %s: name of the other payment plugin found on this site */
            $heading = sprintf(__('Import from %s plugin', 'caravel-pay'), $name);
            /* translators: %1$s: name of the other payment plugin found on this site */
            $intro = sprintf(__('Copies the title, description and icon of your %1$s checkout into Caravel Pay. The %1$s plugin and its settings are only read, never changed, so you can run both side by side while you switch.', 'caravel-pay'), $name);
        }
        /* translators: %d: number of further saved gateways of the other payment plugin */
        $more_text = sprintf(_n('and %d more saved gateway', 'and %d more saved gateways', max(1, $more), 'caravel-pay'), $more);
        /* translators: %s: name of the other payment plugin found on this site */
        $no_wallet = sprintf(__('No payout wallet was found in the %s settings on this site: paste the wallet you want payouts to go to into Payout wallet, check it, then save.', 'caravel-pay'), $name);
        ?>
        <div class="caravel-pay-import" data-plugin="<?php echo esc_attr($sources[0]['plugin']); ?>" data-wallet-only="<?php echo esc_attr($wallet_only ? '1' : '0'); ?>">
            <h3><?php echo esc_html($heading); ?></h3>
            <p><?php echo esc_html($intro); ?></p>
            <ul>
                <?php foreach ($listed as $source) : ?>
                    <li>
                        <strong><?php echo esc_html('' !== $source['title'] ? $source['title'] : $source['slug']); ?></strong>
                        (<?php echo $source['enabled'] ? esc_html__('enabled', 'caravel-pay') : esc_html__('disabled', 'caravel-pay'); ?>)
                        <?php if ('' !== $source['wallet']) : ?>
                            &middot; <?php esc_html_e('payout wallet', 'caravel-pay'); ?> <code class="caravel-pay-wallet"><?php echo esc_html($source['wallet']); ?></code>
                            <button type="button" class="button-link caravel-pay-use-wallet" data-wallet="<?php echo esc_attr($source['wallet']); ?>"><?php esc_html_e('Use this wallet', 'caravel-pay'); ?></button>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
                <?php if ($more > 0) : ?>
                    <li><?php echo esc_html($more_text); ?></li>
                <?php endif; ?>
            </ul>
            <?php if (!$wallet_only) : ?>
                <p><a class="button" href="<?php echo esc_url(Caravel_Pay_Import::action_url()); ?>"><?php esc_html_e('Import title, description and icon', 'caravel-pay'); ?></a></p>
            <?php endif; ?>
            <?php if ($wallets) : ?>
                <p class="description"><?php esc_html_e('The wallet is not copied for you: paste it into Payout wallet (or click "Use this wallet"), check it, then save.', 'caravel-pay'); ?></p>
            <?php else : ?>
                <p class="description"><?php echo esc_html($no_wallet); ?></p>
            <?php endif; ?>
        </div>
        <?php
    }
}
