<?php
/**
 * WooCommerce logger wrapper (source `caravel-pay`).
 *
 * @package CaravelPay
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Logs to WooCommerce › Status › Logs under the `caravel-pay` source.
 * Callers never pass credentials; every line is also redacted as a second line of defence.
 */
final class Caravel_Pay_Log {
    const SOURCE = 'caravel-pay';

    /**
     * @param string $message Plain-text message.
     */
    public static function info($message) {
        self::write('info', $message);
    }

    /**
     * @param string $message Plain-text message.
     */
    public static function warning($message) {
        self::write('warning', $message);
    }

    /**
     * @param string $message Plain-text message.
     */
    public static function error($message) {
        self::write('error', $message);
    }

    /**
     * Remove known secrets and anything shaped like a credential.
     *
     * @param string $message Message.
     * @return string
     */
    public static function redact($message) {
        $message = (string) $message;
        foreach (Caravel_Pay_Connection::known_secrets() as $secret) {
            if (is_string($secret) && strlen($secret) >= 16) {
                $message = str_replace($secret, '[redacted]', $message);
            }
        }
        // Raw 32-byte hex values (secret-shaped). Transaction hashes carry a 0x prefix and are kept.
        $message = preg_replace('/(?<![0-9a-fA-Fx])[0-9a-fA-F]{64}(?![0-9a-fA-F])/', '[redacted]', $message);
        $message = preg_replace('/("?(?:secret|connect_token)"?\s*[:=]\s*)"?[^",\s}]+"?/i', '$1[redacted]', $message);
        return (string) $message;
    }

    /**
     * @param string $level   Log level.
     * @param string $message Message.
     */
    private static function write($level, $message) {
        $message = self::redact($message);
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->log($level, $message, array('source' => self::SOURCE));
        }
        /**
         * Fires after a Caravel Pay log line is written (already redacted).
         *
         * @param string $level   Log level.
         * @param string $message Redacted message.
         */
        do_action('caravel_pay_logged', $level, $message);
    }
}
