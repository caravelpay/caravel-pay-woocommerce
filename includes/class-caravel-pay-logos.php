<?php
/**
 * Checkout logos (since 1.2.7): the card and wallet logos next to the "Card, Apple Pay or Google Pay" title.
 *
 * @package CaravelPay
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The logos are 40x26 tiles drawn from each brand's own artwork (assets/tile-*.svg), shown at 32x21. They share one
 * slot and fade into each other: Visa, Mastercard, Apple Pay, Google Pay, about 3 s each (assets/checkout.css). Buyers
 * whose device asks for less motion see Visa and Mastercard side by side instead.
 *
 * WooCommerce redraws the payment list on every method click and address change, which would restart the animation
 * on Visa. assets/paytiles.js pins every logo animation to the page's own clock, so a redrawn row carries on.
 */
final class Caravel_Pay_Logos {
    const CAROUSEL = 'carousel';
    const CARDS = 'cards';
    const ICON = 'icon';
    const SCRIPT = 'caravel-pay-paytiles';

    /**
     * The "Checkout logos" setting.
     *
     * @return array<string,string>
     */
    public static function options() {
        return array(
            self::CAROUSEL => __('Visa, Mastercard, Apple Pay and Google Pay, one after another', 'caravel-pay'),
            self::CARDS => __('Visa and Mastercard, one after another', 'caravel-pay'),
            self::ICON => __('A plain card icon', 'caravel-pay'),
        );
    }

    /**
     * A saved value, or the default for anything else (also for stores that saved their settings before 1.2.7).
     *
     * @param mixed $value Saved value.
     * @return string
     */
    public static function mode($value) {
        $value = is_string($value) ? $value : '';
        return array_key_exists($value, self::options()) ? $value : self::CAROUSEL;
    }

    /**
     * Brand => tile file and its name (the image's alt text).
     *
     * @return array<string,array{0:string,1:string}>
     */
    private static function catalogue() {
        return array(
            'visa' => array('tile-visa.svg', 'Visa'),
            'mastercard' => array('tile-mastercard.svg', 'Mastercard'),
            'apple_pay' => array('tile-applepay.svg', 'Apple Pay'),
            'google_pay' => array('tile-googlepay.svg', 'Google Pay'),
        );
    }

    /**
     * The tiles for a mode, in display order. Empty for the plain icon.
     *
     * @param string $mode One of the modes.
     * @return array<int,array{brand:string,src:string,alt:string}>
     */
    public static function tiles($mode) {
        $mode = self::mode($mode);
        if (self::ICON === $mode) {
            return array();
        }
        $brands = self::CARDS === $mode ? array('visa', 'mastercard') : array('visa', 'mastercard', 'apple_pay', 'google_pay');
        /**
         * Filters which logos are shown with the card choice, in order. Known brands: visa, mastercard, apple_pay,
         * google_pay. Four logos fade into each other in 12 s, two in 8 s; one or three are shown side by side,
         * without animation. An empty list shows the plain card icon.
         *
         * @param string[] $brands Brands.
         * @param string   $mode   The "Checkout logos" setting.
         */
        $brands = apply_filters('caravel_pay_checkout_logos', $brands, $mode);
        $catalogue = self::catalogue();
        $tiles = array();
        foreach (is_array($brands) ? $brands : array() as $brand) {
            if (!is_string($brand) || !isset($catalogue[$brand]) || isset($tiles[$brand])) {
                continue;
            }
            $tiles[$brand] = array(
                'brand' => $brand,
                'src' => add_query_arg('ver', CARAVEL_PAY_VERSION, plugins_url('assets/' . $catalogue[$brand][0], CARAVEL_PAY_FILE)),
                'alt' => $catalogue[$brand][1],
            );
        }
        return array_values($tiles);
    }

    /**
     * The markup for the classic checkout row (the Checkout block draws the same in assets/blocks.js).
     *
     * @param array $tiles From tiles().
     * @return string
     */
    public static function html(array $tiles) {
        if (!$tiles) {
            return '';
        }
        $images = '';
        foreach ($tiles as $tile) {
            $images .= '<img src="' . esc_url($tile['src']) . '" alt="' . esc_attr($tile['alt']) . '" width="32" height="21" />';
        }
        return '<span class="' . esc_attr(self::css_class(count($tiles))) . '">' . $images . '</span>';
    }

    /**
     * @param int $count Number of tiles.
     * @return string
     */
    public static function css_class($count) {
        if (4 === $count) {
            return 'caravel-paytiles caravel-paytiles--fade caravel-paytiles--fade4';
        }
        return 2 === $count ? 'caravel-paytiles caravel-paytiles--fade' : 'caravel-paytiles';
    }

    /**
     * Loads the clock script (assets/paytiles.js) in the footer.
     */
    public static function enqueue_clock() {
        wp_enqueue_script(self::SCRIPT, plugins_url('assets/paytiles.js', CARAVEL_PAY_FILE), array(), CARAVEL_PAY_VERSION, true);
    }

    /**
     * WP Rocket's "Delay JavaScript execution" would start the clock only after the buyer's first click, too late for
     * that click's redraw. Keep it out of the delay.
     *
     * @param mixed $excluded Patterns.
     * @return array
     */
    public static function rocket_delay_exclusions($excluded) {
        $excluded = is_array($excluded) ? $excluded : array();
        $excluded[] = 'caravel-pay/assets/paytiles.js';
        return $excluded;
    }
}
