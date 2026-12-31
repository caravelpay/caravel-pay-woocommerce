<?php
/**
 * Uninstall: remove Caravel Pay's settings, credentials and housekeeping rows.
 * Order notes and order meta are kept as part of each order's history.
 *
 * @package CaravelPay
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

$caravel_pay_options = array(
    'woocommerce_caravel_pay_settings',
    'woocommerce_caravel_pay_revolut_settings',
    'caravel_pay_merchant_id',
    'caravel_pay_secret',
    'caravel_pay_retired_credentials',
    'caravel_pay_connection',
    'caravel_pay_merchant_state',
    'caravel_pay_connect_error',
    'caravel_pay_address_refusals',
    'caravel_pay_payout_options',
    'caravel_pay_ethereum_payouts',
    'caravel_pay_version',
    'caravel_pay_paid_orders',
    'caravel_pay_rating_request',
    'caravel_pay_rating_reset',
);
foreach ($caravel_pay_options as $caravel_pay_option) {
    delete_option($caravel_pay_option);
}

global $wpdb;
foreach (array('_caravel_pay_evt_', '_caravel_pay_lock_', '_transient_caravel_pay_', '_transient_timeout_caravel_pay_') as $caravel_pay_prefix) {
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like($caravel_pay_prefix) . '%')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time cleanup of this plugin's rows.
}
wp_clear_scheduled_hook('caravel_pay_prune_events');
