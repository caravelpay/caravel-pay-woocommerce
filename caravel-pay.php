<?php
/**
 * Plugin Name:          Caravel Pay – Card to Crypto Payment Gateway with USDC Payouts for WooCommerce
 * Plugin URI:           https://caravelpay.app/docs/woocommerce
 * Description:          Card payments for high-risk stores: buyers pay by card, Apple Pay or Google Pay, you get USDC in your own wallet. No application. 2% Caravel fee.
 * Version:              1.3.0
 * Requires at least:    6.6
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 9.0
 * WC tested up to:     11.4
 * Author:               Caravel Pay
 * Author URI:           https://caravelpay.app
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          caravel-pay
 * Domain Path:          /languages
 *
 * @package CaravelPay
 */

if (!defined('ABSPATH')) {
    exit;
}

define('CARAVEL_PAY_VERSION', '1.3.0');
define('CARAVEL_PAY_FILE', __FILE__);
define('CARAVEL_PAY_DIR', plugin_dir_path(__FILE__));

require_once CARAVEL_PAY_DIR . 'includes/class-caravel-pay-log.php';
require_once CARAVEL_PAY_DIR . 'includes/class-caravel-pay-api.php';
require_once CARAVEL_PAY_DIR . 'includes/class-caravel-pay-connection.php';
require_once CARAVEL_PAY_DIR . 'includes/class-caravel-pay-address.php';
require_once CARAVEL_PAY_DIR . 'includes/class-caravel-pay-lock.php';
require_once CARAVEL_PAY_DIR . 'includes/class-caravel-pay-events.php';
require_once CARAVEL_PAY_DIR . 'includes/class-caravel-pay-orders.php';
require_once CARAVEL_PAY_DIR . 'includes/class-caravel-pay-revolut.php';
require_once CARAVEL_PAY_DIR . 'includes/class-caravel-pay-fees.php';
require_once CARAVEL_PAY_DIR . 'includes/class-caravel-pay-currency.php';
require_once CARAVEL_PAY_DIR . 'includes/class-caravel-pay-checkout.php';
require_once CARAVEL_PAY_DIR . 'includes/class-caravel-pay-cart.php';
require_once CARAVEL_PAY_DIR . 'includes/class-caravel-pay-rest.php';
require_once CARAVEL_PAY_DIR . 'includes/class-caravel-pay-import.php';
require_once CARAVEL_PAY_DIR . 'includes/class-caravel-pay-logos.php';
require_once CARAVEL_PAY_DIR . 'includes/class-caravel-pay-ethereum-payouts.php';
require_once CARAVEL_PAY_DIR . 'includes/class-caravel-pay-test.php';
require_once CARAVEL_PAY_DIR . 'includes/class-caravel-pay-onboarding.php';
require_once CARAVEL_PAY_DIR . 'includes/class-caravel-pay-diagnostics.php';

// 1.2.16-1.2.18: translations bundled in languages/ (fr_FR, de_DE, es_ES; 1.2.18: nl_NL). WordPress's own just-in-time loader reads
// them the first time a string is needed (after init) and again after a locale switch; a WordPress.org language pack
// for the same locale, when there is one, is found first and wins.
add_filter('lang_dir_for_domain', 'caravel_pay_bundled_languages', 10, 3);

/**
 * lang_dir_for_domain (WordPress 6.6+): point WordPress at the bundled languages folder when it found no language pack.
 *
 * @param string|false $path   Folder WordPress found for the domain and locale, or false.
 * @param string       $domain Text domain.
 * @param string       $locale Locale.
 * @return string|false
 */
function caravel_pay_bundled_languages($path, $domain, $locale) {
    static $bundled = array();
    if ('caravel-pay' !== $domain || $path || !is_string($locale) || '' === $locale) {
        return $path;
    }
    if (!isset($bundled[$locale])) {
        $bundled[$locale] = is_readable(CARAVEL_PAY_DIR . 'languages/caravel-pay-' . $locale . '.mo');
    }
    return $bundled[$locale] ? CARAVEL_PAY_DIR . 'languages/' : $path;
}

add_action('before_woocommerce_init', function () {
    if (class_exists('Automattic\\WooCommerce\\Utilities\\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', CARAVEL_PAY_FILE, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', CARAVEL_PAY_FILE, true);
    }
});

add_action('plugins_loaded', function () {
    if (!class_exists('WC_Payment_Gateway')) {
        return;
    }
    require_once CARAVEL_PAY_DIR . 'includes/class-caravel-pay-gateway.php';
    require_once CARAVEL_PAY_DIR . 'includes/class-caravel-pay-revolut-gateway.php';
    add_filter('woocommerce_payment_gateways', function ($gateways) {
        $gateways[] = 'Caravel_Pay_Gateway';
        $gateways[] = 'Caravel_Pay_Revolut_Gateway';
        return $gateways;
    });
});

add_action('woocommerce_blocks_loaded', function () {
    if (!class_exists('Automattic\\WooCommerce\\Blocks\\Payments\\Integrations\\AbstractPaymentMethodType')) {
        return;
    }
    require_once CARAVEL_PAY_DIR . 'includes/class-caravel-pay-blocks.php';
    add_action('woocommerce_blocks_payment_method_type_registration', function ($registry) {
        $registry->register(new Caravel_Pay_Blocks());
        $registry->register(new Caravel_Pay_Revolut_Blocks());
    });
});

add_action('rest_api_init', array('Caravel_Pay_REST', 'register'));

// Cart: clear the buyer's cart only once the order is actually paid, and never resume an order bound to another method.
add_action('woocommerce_payment_complete', array('Caravel_Pay_Cart', 'paid'), 20, 1);
add_action('woocommerce_checkout_process', array('Caravel_Pay_Cart', 'release_classic'), 1, 0);
add_action('woocommerce_store_api_checkout_update_customer_from_request', array('Caravel_Pay_Cart', 'release_blocks'), 1, 2);
add_action('woocommerce_before_pay_action', array('Caravel_Pay_Cart', 'remember_pay_action'), 1, 1);
add_filter('rest_request_before_callbacks', array('Caravel_Pay_Cart', 'remember_store_api_order'), 10, 3);
add_filter('woocommerce_available_payment_gateways', array('Caravel_Pay_Cart', 'pin_existing_order'), 2000);

// Order-received and view-order payment state (display only).
add_action('woocommerce_thankyou_caravel_pay', 'caravel_pay_render_payment_state', 5);
add_action('woocommerce_thankyou_caravel_pay_revolut', 'caravel_pay_render_payment_state', 5);
add_action('woocommerce_view_order', 'caravel_pay_render_payment_state', 5);

/**
 * Render the payment state box for a Caravel Pay order.
 *
 * @param int|WC_Order $order_id Order or order id.
 */
function caravel_pay_render_payment_state($order_id) {
    $order = is_object($order_id) ? $order_id : wc_get_order($order_id);
    if (!$order || !Caravel_Pay_Orders::is_gateway($order->get_payment_method())) {
        return;
    }
    include CARAVEL_PAY_DIR . 'templates/thankyou.php';
}

add_action('wp_enqueue_scripts', function () {
    $checkout = function_exists('is_checkout') && is_checkout();
    $view_order = function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('view-order');
    if ($checkout || $view_order) {
        wp_enqueue_style('caravel-pay-checkout', plugins_url('assets/checkout.css', CARAVEL_PAY_FILE), array(), CARAVEL_PAY_VERSION);
        if (caravel_pay_shows_logos()) {
            Caravel_Pay_Logos::enqueue_clock();
        }
    }
});
add_filter('rocket_delay_js_exclusions', array('Caravel_Pay_Logos', 'rocket_delay_exclusions'));

/**
 * Whether the card choice shows the checkout logos (enabled, and no own icon or plain icon chosen).
 *
 * @return bool
 */
function caravel_pay_shows_logos() {
    if (!function_exists('WC') || !class_exists('Caravel_Pay_Gateway')) {
        return false;
    }
    $registry = WC()->payment_gateways();
    $gateways = is_object($registry) ? $registry->payment_gateways() : array();
    $gateway = isset($gateways[Caravel_Pay_Orders::GATEWAY_ID]) ? $gateways[Caravel_Pay_Orders::GATEWAY_ID] : null;
    return $gateway instanceof Caravel_Pay_Gateway && 'yes' === $gateway->enabled && array() !== $gateway->checkout_logos();
}

// Admin: settings page helpers and the read-only import from another card-to-crypto plugin (1.2.16: more plugins).
add_action('admin_post_caravel_pay_import_paygate', array('Caravel_Pay_Import', 'handle'));
// Test mode (1.2.11): a dashboard notice while it is on, and a line on each test order.
add_action('admin_notices', array('Caravel_Pay_Test', 'admin_notice'));
add_action('admin_notices', array('Caravel_Pay_Test', 'setup_notice'));
add_filter('woocommerce_admin_order_buyer_name', array('Caravel_Pay_Test', 'list_buyer_name'), 10, 2);
add_filter('woocommerce_get_order_status_labels', array('Caravel_Pay_Test', 'list_status_tip'), 10, 2);
add_action('woocommerce_admin_order_data_after_order_details', array('Caravel_Pay_Test', 'order_notice'));
// 1.2.15–1.2.17: honest review request on the Caravel Pay settings page, the WooCommerce Orders list and the screen of
// an order paid with Caravel Pay (Caravel_Pay_Onboarding::rating_screen()), plus explicit action/dismiss handlers.
// 1.3.0: once per store, clear the snooze 1.2.15/1.2.16 stored for a page view (never a finished request).
add_action('admin_init', array('Caravel_Pay_Onboarding', 'upgrade'));
add_action('admin_notices', array('Caravel_Pay_Onboarding', 'rating_notice'));
add_action('admin_post_caravel_pay_rating', array('Caravel_Pay_Onboarding', 'handle'));
// 1.2.22: Caravel Pay refused an order because the shop's address differs from the connected one.
add_action('admin_notices', array('Caravel_Pay_Address', 'admin_notice'));
add_action('admin_post_caravel_pay_address', array('Caravel_Pay_Address', 'handle'));
add_action('wp_ajax_caravel_pay_address', array('Caravel_Pay_Address', 'dismiss'));
add_action('admin_post_caravel_pay_diagnose', array('Caravel_Pay_Diagnostics', 'handle'));
add_action('wp_ajax_caravel_pay_delivery', array('Caravel_Pay_Diagnostics', 'delivery'));
add_action('woocommerce_admin_order_data_after_order_details', array('Caravel_Pay_Diagnostics', 'order_help'));
add_action('wp_ajax_caravel_pay_rating', array('Caravel_Pay_Onboarding', 'handle_ajax'));
add_action('admin_enqueue_scripts', function () {
    $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
    $section = isset($_GET['section']) ? sanitize_key(wp_unslash($_GET['section'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
    // 1.2.16: also on the order screens, only on a page load that shows the review request.
    if (('wc-settings' === $page && Caravel_Pay_Orders::GATEWAY_ID === $section) || Caravel_Pay_Onboarding::rating_assets_needed() || '' !== Caravel_Pay_Address::notice_origin()) {
        wp_enqueue_style('caravel-pay-admin', plugins_url('assets/admin.css', CARAVEL_PAY_FILE), array(), CARAVEL_PAY_VERSION);
        wp_enqueue_script('caravel-pay-admin', plugins_url('assets/admin.js', CARAVEL_PAY_FILE), array(), CARAVEL_PAY_VERSION, true);
    }
});

// Housekeeping: forget webhook event ids after 24 hours.
add_action('caravel_pay_prune_events', array('Caravel_Pay_Events', 'prune'));
add_action('init', function () {
    if (function_exists('wp_next_scheduled') && !wp_next_scheduled('caravel_pay_prune_events')) {
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', 'caravel_pay_prune_events');
    }
});
// "Allow Ethereum payouts" (1.2.8): the update to 1.2.8 owes one sync of the setting (on by default). An owed sync runs
// on the next admin page load or this hourly event, at most once an hour; its outcome is shown once to store managers.
add_action('init', array('Caravel_Pay_Ethereum_Payouts', 'upgrade'));
add_action('admin_init', array('Caravel_Pay_Ethereum_Payouts', 'admin_page'));
add_action('caravel_pay_prune_events', array('Caravel_Pay_Ethereum_Payouts', 'background'));
add_action('admin_notices', array('Caravel_Pay_Ethereum_Payouts', 'admin_notice'));
register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook('caravel_pay_prune_events');
});

add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($links) {
    $url = admin_url('admin.php?page=wc-settings&tab=checkout&section=' . Caravel_Pay_Orders::GATEWAY_ID);
    array_unshift($links, '<a href="' . esc_url($url) . '">' . esc_html__('Settings', 'caravel-pay') . '</a>');
    return $links;
});
