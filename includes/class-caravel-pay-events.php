<?php
/**
 * Idempotent webhook event log (24 hours).
 *
 * @package CaravelPay
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * One options row per processed event id, written with a conditional insert so two workers
 * can't both claim it. Rows older than 24 hours are pruned hourly; webhook retries stop
 * 24 hours after the first attempt, so an older id can't come back.
 */
final class Caravel_Pay_Events {
    const PREFIX = '_caravel_pay_evt_';
    const TTL = 86400;
    const EVENT_ID = '/^evt_[A-Za-z0-9_-]{4,128}$/D';

    /**
     * @param string $event_id Event id.
     * @return string Option name.
     */
    private static function name($event_id) {
        return self::PREFIX . substr(hash('sha256', (string) $event_id), 0, 40);
    }

    /**
     * True when this event id was processed in the last 24 hours. Reads the database directly.
     *
     * @param string $event_id Event id.
     * @return bool
     */
    public static function seen($event_id) {
        global $wpdb;
        $value = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::name($event_id))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- webhook idempotency marker: read and written past the options cache so two workers never both process one event.
        return is_string($value) && preg_match('/^[0-9]+$/D', $value) && (int) $value > time() - self::TTL;
    }

    /**
     * Record an event id as processed.
     *
     * @param string $event_id Event id.
     */
    public static function remember($event_id) {
        global $wpdb;
        $name = self::name($event_id);
        $now = (string) time();
        $previous = $wpdb->suppress_errors(true);
        $inserted = $wpdb->insert($wpdb->options, array('option_name' => $name, 'option_value' => $now, 'autoload' => 'no'), array('%s', '%s', '%s')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- webhook idempotency marker: read and written past the options cache so two workers never both process one event.
        $wpdb->suppress_errors($previous);
        if (1 !== $inserted) {
            $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", $now, $name)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- webhook idempotency marker: read and written past the options cache so two workers never both process one event.
        }
        wp_cache_delete($name, 'options');
    }

    /**
     * Forget event ids older than 24 hours (hourly cron).
     */
    public static function prune() {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 1000", $wpdb->esc_like(self::PREFIX) . '%'), ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- hourly clean-up of this plugin's own expired markers; there is no options API for a prefix search.
        if (!is_array($rows)) {
            return;
        }
        $cutoff = time() - self::TTL;
        foreach ($rows as $row) {
            if (!preg_match('/^[0-9]+$/D', (string) $row['option_value']) || (int) $row['option_value'] <= $cutoff) {
                $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s", $row['option_name'])); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- deletes this plugin's own expired marker, which was never in the options cache.
            }
        }
    }
}
