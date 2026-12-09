<?php
/**
 * Read-only import from another card-to-crypto payment plugin installed on the site.
 *
 * @package CaravelPay
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Prefills Caravel Pay's title, description and icon from another card-to-crypto plugin's saved
 * gateway settings, and shows its payout wallet so the merchant can paste it. The other plugin and
 * its settings are only read, never changed, so both can run side by side.
 *
 * 1.2.16: besides PayGate, the import reads the other card-to-crypto WooCommerce plugins listed in
 * plugins(), including gateways that older releases of those plugins registered. Only card (on-ramp)
 * gateways are read: a crypto-coin gateway's title would describe a coin payment, not a card payment.
 * One plugin is offered at a time: the one with an enabled gateway, else the most used one.
 *
 * PayGate's crypto plugin is a wallet-only source: its texts describe a crypto checkout, so nothing is imported from it;
 * only a saved 0x payout wallet is shown for pasting, and any card plugin on the same site comes first.
 */
final class Caravel_Pay_Import {
    const NONCE = 'caravel_pay_import_paygate';
    /** Gateways listed in the box; the import always uses the first. */
    const MAX_LISTED = 5;
    /** The payout wallet key in the PayGate code base and the plugins built on it. */
    const WALLET_KEYS = '/_wallet_address$/D';
    /** Card on-ramp providers in the PayGate code base (gateway id suffixes, all releases read on 9 Dec 2026). */
    const PROVIDERS = '/^(hosted[a-z0-9_-]*|customprovider|smart-providers|alchemypay|applepay|banxa|binance|bitnovo|blockchaincom|cashapp|changenow|coinbase|cryptix|cryptocom|finchpay|googlepay|guardarian|ideal|interac|itez|kado|klarna|kryptonim|mercuryo|moonpay|particle|paypal|paypalcom|rampnetwork|revolut|robinhood|sardine|simpleswap|simplex|stripe|swipelux|switchere|topper|transak|transfi|unlimit|upi|utorg|venmo|wert|werteur)$/D';

    /**
     * The plugins read, in order of preference (WordPress.org active installs, 9 Dec 2026). Option names
     * and keys come from each plugin's public code; nothing of theirs is loaded or called.
     *
     * Per plugin: name (shown only when its settings exist here), prefixes (gateway ids; every provider),
     * ids (exact gateway ids), first (preferred gateway ids, in order), only (allowed id suffix after a
     * prefix), wallet_keys (regex over the gateway's own settings), wallet (option and key holding the
     * wallet for every gateway of the plugin), wallet_rows (a settings key holding rows with a wallet each),
     * options (a plugin that keeps its texts in separate options), wallet_only (offer the wallet, import nothing).
     * Wallet-only plugins come after every card plugin, whatever their installs.
     *
     * @return array[]
     */
    public static function plugins() {
        return array(
            'paygate' => array(
                'name' => 'PayGate',
                'prefixes' => array('paygatedotto-instant-payment-gateway-'),
                'first' => array('paygatedotto-instant-payment-gateway-hostedpaygatedotto', 'paygatedotto-instant-payment-gateway-customprovider'),
            ),
            'card2crypto' => array(
                'name' => 'Card2Crypto',
                'prefixes' => array('card2crypto-instant-payment-gateway-', 'c2cce-instant-payment-gateway-'),
                'first' => array('card2crypto-instant-payment-gateway-hostedcard2crypto', 'card2crypto-instant-payment-gateway-customprovider', 'c2cce-instant-payment-gateway-hostedcard2crypto', 'c2cce-instant-payment-gateway-customprovider'),
            ),
            'shieldclimb' => array(
                'name' => 'ShieldClimb',
                // ShieldClimb's crypto plugin uses the same prefix for its coin gateways: only card providers.
                'prefixes' => array('shieldclimb-'),
                'only' => self::PROVIDERS,
                'first' => array('shieldclimb-hostedshieldclimb', 'shieldclimb-customprovider'),
            ),
            'riskpay' => array(
                'name' => 'RiskPay',
                'prefixes' => array('riskpaydotbiz-instant-payment-gateway-'),
                'first' => array('riskpaydotbiz-instant-payment-gateway-hosted-riskpaydotbiz', 'riskpaydotbiz-instant-payment-gateway-smart-providers', 'riskpaydotbiz-instant-payment-gateway-customprovider'),
            ),
            'verified' => array(
                'name' => 'VERIFIED Crypto Checkout',
                'prefixes' => array('vccp-gateway-'),
                'first' => array('vccp-gateway-hostedpaygatedotto', 'vccp-gateway-customprovider'),
            ),
            'epayvista' => array(
                'name' => 'ePayVista',
                'ids' => array('epayvista-onramp', 'epayvista-card', 'epayvista-cardwallets', 'epayvista-coinbase', 'epayvista-banxa'),
                'first' => array('epayvista-onramp'),
                'wallet' => array('woocommerce_epayvista-onramp_settings', 'wallet_address'),
            ),
            'allpays' => array(
                'name' => 'AllPays.co',
                'options' => array(
                    'id' => 'allpaysco_gateway',
                    'enabled' => 'allpaysco_settings_enabled',
                    'title' => 'allpaysco_settings_gateway_title',
                    'description' => 'allpaysco_settings_gateway_description',
                    'wallet' => 'allpaysco_settings_polygon_wallet',
                ),
            ),
            'rampex' => array(
                'name' => 'Rampex.io',
                'prefixes' => array('rampex-gateway-'),
                'first' => array('rampex-gateway-hosted'),
            ),
            'mintage' => array(
                'name' => 'Mintage Pay',
                'ids' => array('mintage_pay', 'mintage_pay_card'),
                'first' => array('mintage_pay'),
            ),
            'rizzpay' => array(
                'name' => 'RizzPay',
                'ids' => array('rizzpay'),
            ),
            'onepaycx' => array(
                'name' => '1Pay.cx',
                'ids' => array('onepaycx'),
                'wallet_keys' => '/^evm_address$/D',
            ),
            'paygatecrypto' => array(
                'name' => 'PayGate Crypto',
                // PayGate's crypto plugin: 1.2+ keeps one wallet per coin in coin_config (dynamic gateway) or
                // multicoin_wallet_evm; 1.0-1.1 had one gateway per coin with <coin>_wallet_address. Only 0x wallets.
                'prefixes' => array('paygatedotto-crypto-payment-gateway-'),
                'first' => array('paygatedotto-crypto-payment-gateway-dynamic', 'paygatedotto-crypto-payment-gateway-multicoin'),
                'wallet_keys' => '/(_wallet_address|^multicoin_wallet_evm)$/D',
                'wallet_rows' => 'coin_config',
                'wallet_only' => true,
            ),
        );
    }

    /**
     * Saved gateways of the detected plugin, enabled ones first (a wallet-only plugin: one per distinct wallet).
     * Empty when none is found.
     *
     * @return array[] {plugin, name, id, slug, enabled, title, description, icon_url, wallet, wallet_only}
     */
    public static function sources() {
        $all = self::all_sources();
        if (!$all) {
            return array();
        }
        $plugin = $all[0]['plugin'];
        $sources = array();
        $wallets = array();
        foreach ($all as $source) {
            if ($source['plugin'] !== $plugin) {
                continue;
            }
            if ($source['wallet_only']) {
                // One line per wallet: a crypto plugin often has the same wallet on many coin gateways.
                $wallet = strtolower($source['wallet']);
                if (isset($wallets[$wallet])) {
                    continue;
                }
                $wallets[$wallet] = true;
            }
            $sources[] = $source;
        }
        return $sources;
    }

    /**
     * The detected plugin, or null.
     *
     * @return array|null {plugin, name}
     */
    public static function detected() {
        $sources = self::sources();
        return $sources ? array('plugin' => $sources[0]['plugin'], 'name' => $sources[0]['name']) : null;
    }

    /**
     * Name of a plugin from plugins(), or ''.
     *
     * @param string $plugin Key.
     * @return string
     */
    public static function name($plugin) {
        $plugins = self::plugins();
        return is_string($plugin) && isset($plugins[$plugin]) ? $plugins[$plugin]['name'] : '';
    }

    /**
     * True for a plugin whose payout wallet is offered but whose texts are never imported.
     *
     * @param string $plugin Key.
     * @return bool
     */
    public static function wallet_only($plugin) {
        $plugins = self::plugins();
        return is_string($plugin) && !empty($plugins[$plugin]['wallet_only']);
    }

    /**
     * Every saved gateway of every plugin read, best first: card plugins before wallet-only ones, enabled, plugin
     * order, preferred gateway, id. A wallet-only gateway without a 0x wallet is left out.
     *
     * @return array[]
     */
    private static function all_sources() {
        $plugins = self::plugins();
        $order = array_flip(array_keys($plugins));
        $sources = array();
        foreach (self::option_names() as $option) {
            $id = substr($option, strlen('woocommerce_'), -strlen('_settings'));
            $plugin = self::plugin_for($id);
            if (null === $plugin) {
                continue;
            }
            $settings = get_option($option, null);
            if (!is_array($settings)) {
                continue;
            }
            $source = self::source($plugin, $id, $settings);
            if ($source['wallet_only'] && '' === $source['wallet']) {
                continue;
            }
            $sources[] = $source;
        }
        foreach ($plugins as $key => $plugin) {
            if (empty($plugin['options'])) {
                continue;
            }
            $source = self::source_from_options($key, $plugin['options']);
            if (null !== $source) {
                $sources[] = $source;
            }
        }
        usort($sources, function ($a, $b) use ($order, $plugins) {
            if ($a['wallet_only'] !== $b['wallet_only']) {
                return $a['wallet_only'] ? 1 : -1;
            }
            if ($a['enabled'] !== $b['enabled']) {
                return $a['enabled'] ? -1 : 1;
            }
            if ($a['plugin'] !== $b['plugin']) {
                return $order[$a['plugin']] - $order[$b['plugin']];
            }
            $first = isset($plugins[$a['plugin']]['first']) ? $plugins[$a['plugin']]['first'] : array();
            $pa = array_search($a['id'], $first, true);
            $pb = array_search($b['id'], $first, true);
            $pa = false === $pa ? count($first) : $pa;
            $pb = false === $pb ? count($first) : $pb;
            return $pa !== $pb ? $pa - $pb : strcmp($a['id'], $b['id']);
        });
        return $sources;
    }

    /**
     * Gateway settings option names to look at: the autoloaded WooCommerce gateway settings (where
     * WooCommerce keeps them), plus every known and preferred gateway id read directly.
     *
     * @return string[]
     */
    private static function option_names() {
        $names = array();
        foreach (array_keys(wp_load_alloptions()) as $name) {
            if (is_string($name) && 0 === strpos($name, 'woocommerce_') && '_settings' === substr($name, -9)) {
                $names[] = $name;
            }
        }
        foreach (self::plugins() as $plugin) {
            foreach (array_merge(isset($plugin['ids']) ? $plugin['ids'] : array(), isset($plugin['first']) ? $plugin['first'] : array()) as $id) {
                $names[] = 'woocommerce_' . $id . '_settings';
            }
        }
        return array_values(array_unique($names));
    }

    /**
     * The plugin (key) a gateway id belongs to, or null when it is not a card gateway we read.
     *
     * @param string $id Gateway id.
     * @return string|null
     */
    private static function plugin_for($id) {
        foreach (self::plugins() as $key => $plugin) {
            if (!empty($plugin['ids']) && in_array($id, $plugin['ids'], true)) {
                return $key;
            }
            foreach (isset($plugin['prefixes']) ? $plugin['prefixes'] : array() as $prefix) {
                if (0 === strpos($id, $prefix) && strlen($id) > strlen($prefix)) {
                    $rest = substr($id, strlen($prefix));
                    if (empty($plugin['only']) || preg_match($plugin['only'], $rest)) {
                        return $key;
                    }
                }
            }
        }
        return null;
    }

    /**
     * A source from a gateway's saved settings.
     *
     * @param string $key      Plugin key.
     * @param string $id       Gateway id.
     * @param array  $settings Saved settings.
     * @return array
     */
    private static function source($key, $id, $settings) {
        $plugins = self::plugins();
        $plugin = $plugins[$key];
        $wallet = '';
        if (!empty($plugin['wallet'])) {
            $holder = get_option($plugin['wallet'][0], null);
            $wallet = is_array($holder) && isset($holder[$plugin['wallet'][1]]) ? self::wallet($holder[$plugin['wallet'][1]]) : '';
        } else {
            $pattern = isset($plugin['wallet_keys']) ? $plugin['wallet_keys'] : self::WALLET_KEYS;
            foreach ($settings as $field => $value) {
                if (is_string($field) && preg_match($pattern, $field) && '' !== self::wallet($value)) {
                    $wallet = self::wallet($value);
                    break;
                }
            }
            if ('' === $wallet && !empty($plugin['wallet_rows']) && isset($settings[$plugin['wallet_rows']]) && is_array($settings[$plugin['wallet_rows']])) {
                $wallet = self::wallet_from_rows($settings[$plugin['wallet_rows']]);
            }
        }
        $wallet_only = !empty($plugin['wallet_only']);
        return array(
            'plugin' => $key,
            'name' => $plugin['name'],
            'id' => $id,
            'slug' => $id,
            'enabled' => isset($settings['enabled']) && 'yes' === $settings['enabled'],
            'title' => isset($settings['title']) && is_string($settings['title']) ? sanitize_text_field($settings['title']) : '',
            // A wallet-only source's description and icon describe a crypto checkout: never carried.
            'description' => !$wallet_only && isset($settings['description']) && is_string($settings['description']) ? wp_kses_post($settings['description']) : '',
            'icon_url' => !$wallet_only && isset($settings['icon_url']) ? self::icon_url($settings['icon_url']) : '',
            'wallet' => $wallet,
            'wallet_only' => $wallet_only,
        );
    }

    /**
     * The first 0x wallet in a list of rows (enabled rows first), or ''.
     *
     * @param array $rows Rows, each an array with 'wallet' and maybe 'enabled'.
     * @return string
     */
    private static function wallet_from_rows($rows) {
        foreach (array(true, false) as $enabled_only) {
            foreach ($rows as $row) {
                if (!is_array($row) || !isset($row['wallet']) || ($enabled_only && (!isset($row['enabled']) || 'yes' !== $row['enabled']))) {
                    continue;
                }
                $wallet = self::wallet($row['wallet']);
                if ('' !== $wallet) {
                    return $wallet;
                }
            }
        }
        return '';
    }

    /**
     * A source from a plugin that keeps its texts and wallet in separate options, or null when none is saved.
     *
     * @param string $key     Plugin key.
     * @param array  $options Option names.
     * @return array|null
     */
    private static function source_from_options($key, $options) {
        $values = array();
        foreach (array('enabled', 'title', 'description', 'wallet') as $field) {
            $values[$field] = get_option($options[$field], null);
        }
        if (null === $values['enabled'] && null === $values['title'] && null === $values['description'] && null === $values['wallet']) {
            return null;
        }
        return array(
            'plugin' => $key,
            'name' => self::name($key),
            'id' => $options['id'],
            'slug' => $options['id'],
            'enabled' => 'yes' === $values['enabled'],
            'title' => is_string($values['title']) ? sanitize_text_field($values['title']) : '',
            'description' => is_string($values['description']) ? wp_kses_post($values['description']) : '',
            'icon_url' => '',
            'wallet' => self::wallet($values['wallet']),
            'wallet_only' => false,
        );
    }

    /**
     * A payout wallet (0x address) or ''.
     *
     * @param mixed $value Candidate.
     * @return string
     */
    private static function wallet($value) {
        $wallet = Caravel_Pay_API::address($value);
        return null !== $wallet ? $wallet : '';
    }

    /**
     * An absolute http(s) icon URL without credentials, or ''.
     *
     * @param mixed $value Candidate.
     * @return string
     */
    public static function icon_url($value) {
        if (!is_string($value) || '' === trim($value) || strlen($value) > 2048) {
            return '';
        }
        $value = trim($value);
        $parts = wp_parse_url($value);
        if (!is_array($parts) || !in_array(strtolower(isset($parts['scheme']) ? $parts['scheme'] : ''), array('https', 'http'), true) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return '';
        }
        return esc_url_raw($value, array('https', 'http'));
    }

    /**
     * Copy title, description and icon from the preferred gateway of the detected plugin into Caravel Pay's
     * settings. The payout wallet is never copied: the merchant pastes it themselves. Nothing is imported from a
     * wallet-only plugin.
     *
     * @return array|WP_Error The source used.
     */
    public static function import() {
        $sources = self::sources();
        if (!$sources || $sources[0]['wallet_only']) {
            return new WP_Error('caravel_pay_import_none', __('No settings from another payment plugin were found.', 'caravel-pay'));
        }
        $source = $sources[0];
        $settings = get_option('woocommerce_caravel_pay_settings', array());
        $settings = is_array($settings) ? $settings : array();
        foreach (array('title', 'description', 'icon_url') as $field) {
            if ('' !== $source[$field]) {
                $settings[$field] = $source[$field];
            }
        }
        update_option('woocommerce_caravel_pay_settings', $settings);
        Caravel_Pay_Log::info('Imported title, description and icon from the ' . $source['name'] . ' gateway ' . $source['id'] . ' (read-only).');
        return $source;
    }

    /**
     * admin-post.php?action=caravel_pay_import_paygate
     */
    public static function handle() {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You are not allowed to change payment settings.', 'caravel-pay'), '', array('response' => 403));
        }
        check_admin_referer(self::NONCE);
        $result = self::import();
        $url = admin_url('admin.php?page=wc-settings&tab=checkout&section=' . Caravel_Pay_Orders::GATEWAY_ID . '&caravel_pay_imported=' . (is_wp_error($result) ? '0' : rawurlencode($result['plugin'])));
        wp_safe_redirect($url);
        exit;
    }

    /**
     * URL of the import action.
     *
     * @return string
     */
    public static function action_url() {
        return wp_nonce_url(admin_url('admin-post.php?action=caravel_pay_import_paygate'), self::NONCE);
    }
}
