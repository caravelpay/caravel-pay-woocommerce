<?php
/**
 * Read-only import from an installed PayGate gateway.
 *
 * @package CaravelPay
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Prefills Caravel Pay's title, description and icon from the PayGate plugin's saved gateway
 * settings, and shows its payout wallet so the merchant can paste it. The PayGate plugin and
 * its settings are only read, never changed, so both can run side by side.
 */
final class Caravel_Pay_Import {
    /** PayGate gateway slugs, in order of preference. */
    const SLUGS = array('hostedpaygatedotto', 'customprovider');
    const NONCE = 'caravel_pay_import_paygate';

    /**
     * Saved PayGate gateways, enabled ones first.
     *
     * @return array[] {slug, enabled, title, description, icon_url, wallet}
     */
    public static function sources() {
        $sources = array();
        foreach (self::SLUGS as $position => $slug) {
            $settings = get_option('woocommerce_paygatedotto-instant-payment-gateway-' . $slug . '_settings', null);
            if (!is_array($settings)) {
                continue;
            }
            $wallet = Caravel_Pay_API::address(isset($settings[$slug . '_wallet_address']) ? $settings[$slug . '_wallet_address'] : null);
            $sources[] = array(
                'slug' => $slug,
                'position' => $position,
                'enabled' => isset($settings['enabled']) && 'yes' === $settings['enabled'],
                'title' => isset($settings['title']) && is_string($settings['title']) ? sanitize_text_field($settings['title']) : '',
                'description' => isset($settings['description']) && is_string($settings['description']) ? wp_kses_post($settings['description']) : '',
                'icon_url' => isset($settings['icon_url']) ? self::icon_url($settings['icon_url']) : '',
                'wallet' => null !== $wallet ? $wallet : '',
            );
        }
        usort($sources, function ($a, $b) {
            return $a['enabled'] === $b['enabled'] ? $a['position'] - $b['position'] : ($a['enabled'] ? -1 : 1);
        });
        return $sources;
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
     * Copy title, description and icon from the preferred PayGate gateway into Caravel Pay's settings.
     * The payout wallet is never copied: the merchant pastes it themselves.
     *
     * @return array|WP_Error The source used.
     */
    public static function import() {
        $sources = self::sources();
        if (!$sources) {
            return new WP_Error('caravel_pay_import_none', __('No PayGate gateway settings were found.', 'caravel-pay'));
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
        Caravel_Pay_Log::info('Imported title, description and icon from the PayGate ' . $source['slug'] . ' gateway (read-only).');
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
        $url = admin_url('admin.php?page=wc-settings&tab=checkout&section=' . Caravel_Pay_Orders::GATEWAY_ID . '&caravel_pay_imported=' . (is_wp_error($result) ? '0' : '1'));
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
