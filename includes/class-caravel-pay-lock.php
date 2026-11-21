<?php
/**
 * Cross-worker order lease.
 *
 * @package CaravelPay
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A five-minute lease on one order, using the unique options.option_name key and conditional
 * writes. Works on MySQL/MariaDB and the WordPress SQLite layer; no GET_LOCK dependency.
 * A crashed worker leaves an expiring lease that the next one takes over.
 */
final class Caravel_Pay_Lock {
    const PREFIX = '_caravel_pay_lock_';
    const TTL = 300;

    /**
     * @param int|string $key Order id (or another short key).
     * @return array|false Lease, or false when another worker holds it.
     */
    public static function acquire($key) {
        global $wpdb;
        $name = self::PREFIX . preg_replace('/[^a-z0-9_]/', '', strtolower((string) $key));
        $token = (time() + self::TTL) . ':' . wp_generate_uuid4();
        $previous = $wpdb->suppress_errors(true);
        $inserted = $wpdb->insert($wpdb->options, array('option_name' => $name, 'option_value' => $token, 'autoload' => 'no'), array('%s', '%s', '%s')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- atomic order lease: the database is the only arbiter, so the options cache must be bypassed.
        $wpdb->suppress_errors($previous);
        if (1 === $inserted) {
            return array($name, $token);
        }
        $old = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic order lease: the database is the only arbiter, so the options cache must be bypassed.
        if (!is_string($old) || !preg_match('/^([0-9]+):/', $old, $matches) || (int) $matches[1] >= time()) {
            return false;
        }
        $updated = $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $token, $name, $old)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic order lease: the database is the only arbiter, so the options cache must be bypassed.
        return 1 === $updated ? array($name, $token) : false;
    }

    /**
     * @param array|false $lease Lease from acquire().
     */
    public static function release($lease) {
        global $wpdb;
        if (!is_array($lease) || 2 !== count($lease)) {
            return;
        }
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $lease[0], $lease[1])); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic order lease: the database is the only arbiter, so the options cache must be bypassed.
        wp_cache_delete($lease[0], 'options');
    }

    /**
     * True while this worker still holds the lease.
     *
     * @param array|false $lease Lease.
     * @return bool
     */
    public static function owns($lease) {
        global $wpdb;
        if (!is_array($lease) || 2 !== count($lease) || !is_string($lease[0]) || !is_string($lease[1]) || !preg_match('/^([0-9]+):/', $lease[1], $matches) || (int) $matches[1] <= time()) {
            return false;
        }
        $value = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $lease[0])); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic order lease: the database is the only arbiter, so the options cache must be bypassed.
        return is_string($value) && hash_equals($lease[1], $value);
    }

    /**
     * Re-read an order from the database, bypassing in-memory copies.
     *
     * @param int $order_id Order id.
     * @return WC_Order|false
     */
    public static function refresh_order($order_id) {
        $order = wc_get_order($order_id);
        if (!$order) {
            return false;
        }
        $store = $order->get_data_store();
        if (is_object($store) && is_callable(array($store, 'clear_cached_data'))) {
            $store->clear_cached_data(array($order_id));
        }
        if (is_object($store) && is_callable(array($store, 'read'))) {
            $store->read($order);
        }
        $order->read_meta_data(true);
        return $order;
    }
}
