<?php
/**
 * Who pays the fees.
 *
 * @package CaravelPay
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * One store setting, sent as `fee_mode` on each new checkout:
 *  - seller (default): the buyer pays the order total; both fees come off what you receive.
 *  - split: the card provider's fee is added to the buyer's total; you pay the Caravel fee.
 *  - buyer: the Caravel fee is added to the buyer's total as well, so you receive the order total.
 * The default sends nothing at all, so a store that never changes the setting makes the same
 * requests as before. A request that names a mode must be answered in that mode.
 */
final class Caravel_Pay_Fees {
    const SELLER = 'seller';
    const SPLIT = 'split';
    const BUYER = 'buyer';

    /**
     * @return array<string,string> Mode => settings label.
     */
    public static function options() {
        return array(
            self::SELLER => __('Seller pays everything (default)', 'caravel-pay'),
            self::SPLIT => __('Split: buyer pays the card fee', 'caravel-pay'),
            self::BUYER => __('Buyer pays everything', 'caravel-pay'),
        );
    }

    /**
     * @param mixed $value Saved or posted value.
     * @return string One of the three modes; anything else is the default.
     */
    public static function normalize($value) {
        return in_array($value, array(self::SPLIT, self::BUYER), true) ? $value : self::SELLER;
    }

    /**
     * The saved setting.
     *
     * @return string
     */
    public static function saved() {
        $settings = get_option('woocommerce_caravel_pay_settings', array());
        return self::normalize(is_array($settings) && isset($settings['fee_mode']) ? $settings['fee_mode'] : self::SELLER);
    }

    /**
     * The mode for one order: the saved setting, filterable per order.
     *
     * @param WC_Order|null $order Order being paid, when known.
     * @return string
     */
    public static function mode($order = null) {
        /**
         * Filters who pays the fees for an order: 'seller', 'split' or 'buyer'.
         *
         * @param string        $mode  The saved setting.
         * @param WC_Order|null $order The order, when known.
         */
        return self::normalize(apply_filters('caravel_pay_fee_mode', self::saved(), $order));
    }

    /**
     * Add `fee_mode` to a new checkout request. Nothing is added for the default.
     *
     * @param array         $body  Request body.
     * @param WC_Order|null $order Order.
     * @return array
     */
    public static function apply(array $body, $order = null) {
        $mode = self::mode($order);
        if (self::SELLER !== $mode) {
            $body['fee_mode'] = $mode;
        }
        return $body;
    }

    /**
     * True when the checkout the API returned is in the mode the request asked for.
     *
     * @param array $body     The request that was sent.
     * @param array $checkout Validated checkout (Caravel_Pay_API::checkout()).
     * @return bool
     */
    public static function matches(array $body, array $checkout) {
        $asked = self::normalize(isset($body['fee_mode']) ? $body['fee_mode'] : self::SELLER);
        $given = self::normalize(isset($checkout['fee_mode']) ? $checkout['fee_mode'] : self::SELLER);
        return $asked === $given;
    }

    /**
     * The line buyers see under the payment method when a fee is added at payment. '' for the default.
     *
     * @param string|null $mode Mode; the saved setting when null.
     * @return string
     */
    public static function buyer_notice($mode = null) {
        $mode = null === $mode ? self::mode() : self::normalize($mode);
        $text = '';
        if (self::SPLIT === $mode) {
            $text = __('The card provider adds its fee to your total at payment. You see it before you pay.', 'caravel-pay');
        } elseif (self::BUYER === $mode) {
            $text = __('A processing fee and the card provider\'s fee are added to your total at payment. You see them before you pay.', 'caravel-pay');
        }
        /**
         * Filters the fee line shown to buyers at checkout ('' to show none).
         *
         * @param string $text Notice text.
         * @param string $mode 'seller', 'split' or 'buyer'.
         */
        return (string) apply_filters('caravel_pay_fee_notice', $text, $mode);
    }

    /**
     * A sentence for the order note written when a checkout is created. '' for the default.
     *
     * @param array $checkout Validated checkout.
     * @return string
     */
    public static function order_note(array $checkout) {
        $mode = self::normalize(isset($checkout['fee_mode']) ? $checkout['fee_mode'] : self::SELLER);
        if (self::SPLIT === $mode) {
            return __('Fees: the card provider\'s fee is added to the buyer\'s total.', 'caravel-pay');
        }
        if (self::BUYER === $mode) {
            $total = isset($checkout['buyer_total_estimate']) ? $checkout['buyer_total_estimate'] : '';
            return '' !== $total
                /* translators: %s: amount the buyer is charged before the card provider's fee */
                ? sprintf(__('Fees: the buyer pays both fees and is charged $%s before the card provider\'s fee.', 'caravel-pay'), $total)
                : __('Fees: the buyer pays both fees.', 'caravel-pay');
        }
        return '';
    }
}
