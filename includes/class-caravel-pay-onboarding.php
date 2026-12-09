<?php
/**
 * A new store's first paid order (since 1.2.15).
 *
 * - The settings page shows a short "Before your first paid order" box until the store's first paid Caravel Pay order.
 * - After at least 3 paid orders and 7 days since the first one, an honest review on WordPress.org is asked for once:
 *   "Not now" asks once more after 30 days, "Don't ask again" never asks again. It is shown on at most two page loads in
 *   total, only to shop managers, and only on the Caravel Pay settings page, the WooCommerce Orders list and the screen
 *   of an order paid with Caravel Pay (1.2.16: the two order screens, HPOS and legacy posts storage). Every showing on
 *   any of them counts against the same two.
 *
 * Everything here is local: no remote call is made for the box or the request.
 *
 * @package CaravelPay
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Caravel_Pay_Onboarding {
    /** Option (autoload off): array{count:int,first:int} real (not test) orders Caravel Pay marked paid; count is capped. */
    const PAID = 'caravel_pay_paid_orders';
    /** Option (autoload off): array{shown:int,last:int,done:bool} the review request. */
    const RATING = 'caravel_pay_rating_request';
    const RATING_ORDERS = 3;
    const RATING_AFTER = 604800; // 7 days after the first paid order.
    const RATING_AGAIN = 2592000; // 30 days between the two times it is shown.
    const RATING_MAX = 2;
    const COUNT_CAP = 100;
    const ACTION = 'caravel_pay_rating';
    const REVIEW_URL = 'https://wordpress.org/support/plugin/caravel-pay/reviews/#new-post';
    const GUIDE_URL = 'https://caravelpay.app/docs/woocommerce#test';

    /**
     * Called once per order, when a real (not test) Caravel Pay payment has just completed it.
     *
     * @param WC_Order $order Order.
     */
    public static function record_paid($order) {
        if (!is_object($order) || Caravel_Pay_Test::is_test_order($order)) {
            return;
        }
        $state = get_option(self::PAID, null);
        if (!is_array($state)) {
            // First paid order this plugin counts (a new store, or one that updated from 1.2.14 or older): count the
            // orders already paid, this one included, so an updated store isn't treated as new.
            $state = self::count_paid_orders();
            if ($state['count'] < 1) {
                $state = array('count' => 1, 'first' => time());
            }
        } else {
            $state = self::normalize($state);
            $state['count'] = min(self::COUNT_CAP, $state['count'] + 1);
            if ($state['first'] < 1) {
                $state['first'] = time();
            }
        }
        update_option(self::PAID, $state, false);
    }

    /**
     * The store's paid Caravel Pay orders: how many (capped) and when the first was paid. Counted from the orders once,
     * the first time it is needed, then kept up to date by record_paid().
     *
     * @return array{count:int,first:int}
     */
    public static function paid() {
        $state = get_option(self::PAID, null);
        if (is_array($state)) {
            return self::normalize($state);
        }
        $state = self::count_paid_orders();
        update_option(self::PAID, $state, false);
        return $state;
    }

    /**
     * Orders already paid through Caravel Pay (either checkout choice), test orders excluded. Reads at most 10 orders
     * per choice, oldest first: enough to tell "none", "at least 3" and when the first was paid.
     *
     * @return array{count:int,first:int}
     */
    public static function count_paid_orders() {
        $count = 0;
        $first = 0;
        if (function_exists('wc_get_orders')) {
            foreach (Caravel_Pay_Orders::gateway_ids() as $gateway) {
                $orders = wc_get_orders(array(
                    'type' => 'shop_order',
                    'payment_method' => $gateway,
                    'status' => array('processing', 'completed'),
                    'limit' => 10,
                    'orderby' => 'date',
                    'order' => 'ASC',
                ));
                foreach (is_array($orders) ? $orders : array() as $order) {
                    if (!is_object($order) || Caravel_Pay_Test::is_test_order($order) || !self::paid_by_caravel($order)) {
                        continue;
                    }
                    $count++;
                    $date = method_exists($order, 'get_date_paid') ? $order->get_date_paid() : null;
                    $paid_at = is_object($date) && method_exists($date, 'getTimestamp') ? (int) $date->getTimestamp() : 0;
                    if ($paid_at > 0 && (0 === $first || $paid_at < $first)) {
                        $first = $paid_at;
                    }
                }
            }
        }
        if ($count > 0 && 0 === $first) {
            $first = time();
        }
        return array('count' => min(self::COUNT_CAP, $count), 'first' => $first);
    }

    /**
     * Whether Caravel Pay itself recorded a paid checkout on the order (not only a status set by hand).
     *
     * @param WC_Order $order Order.
     * @return bool
     */
    private static function paid_by_caravel($order) {
        $paid = $order->get_meta(Caravel_Pay_Orders::META_PAID_CHECKOUTS, true);
        return (is_array($paid) && array() !== $paid)
            || 0 === strpos((string) $order->get_meta(Caravel_Pay_Orders::META_STATUS, true), 'paid')
            || '' !== (string) $order->get_transaction_id();
    }

    /**
     * @param array $state Stored state.
     * @return array{count:int,first:int}
     */
    private static function normalize(array $state) {
        return array(
            'count' => isset($state['count']) ? max(0, min(self::COUNT_CAP, (int) $state['count'])) : 0,
            'first' => isset($state['first']) ? max(0, (int) $state['first']) : 0,
        );
    }

    /**
     * The "Before your first paid order" box on the settings page, until the store's first paid order.
     */
    public static function render_first_order_box() {
        $paid = self::paid();
        if ($paid['count'] > 0) {
            return;
        }
        ?>
        <div class="caravel-pay-first-order">
            <h3><?php esc_html_e('Before your first paid order', 'caravel-pay'); ?></h3>
            <ul>
                <li><strong><?php esc_html_e('Try it without paying.', 'caravel-pay'); ?></strong>
                    <?php esc_html_e('Tick Test mode below, save, and check out while logged in as a shop manager. The payment page shows a test panel instead of payment options, and the order follows the same webhooks a real payment sends. Nothing is charged. Turn Test mode off before taking real orders.', 'caravel-pay'); ?></li>
                <li><strong><?php esc_html_e('Testing with a real card? Use an order of $30 or more.', 'caravel-pay'); ?></strong>
                    <?php esc_html_e('Under $30, some card providers are hidden from your buyer.', 'caravel-pay'); ?></li>
                <li><strong><?php esc_html_e('What your buyer sees the first time.', 'caravel-pay'); ?></strong>
                    <?php esc_html_e('They choose a card provider on the payment page. The provider may ask them to confirm who they are, usually only the first time they use it. Then they pay, and the order updates by itself.', 'caravel-pay'); ?></li>
            </ul>
            <p class="description"><?php esc_html_e('This box goes away after your first paid order.', 'caravel-pay'); ?>
                <a href="<?php echo esc_url(self::GUIDE_URL); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Guide: place a test order', 'caravel-pay'); ?></a></p>
        </div>
        <?php
    }

    /**
     * Whether the current request is the Caravel Pay settings page (WooCommerce › Settings › Payments › Caravel Pay).
     *
     * @return bool
     */
    public static function on_settings_page() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
        $section = isset($_GET['section']) ? sanitize_key(wp_unslash($_GET['section'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if ('wc-settings' !== $page || 'checkout' !== $tab || Caravel_Pay_Orders::GATEWAY_ID !== $section) {
            return false;
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        return !$screen || 'woocommerce_page_wc-settings' === (string) $screen->id;
    }

    /**
     * 1.2.16: where the review request may show on this admin page load. 'settings' (the Caravel Pay settings page),
     * 'orders' (the WooCommerce Orders list) or 'order' (the edit screen of an order paid with Caravel Pay, not a test
     * order), each on HPOS (admin.php?page=wc-orders) and legacy posts storage (edit.php / post.php); '' anywhere else.
     *
     * @return array{screen:string,order:int}
     */
    public static function rating_screen() {
        $none = array('screen' => '', 'order' => 0);
        if (self::on_settings_page()) {
            return array('screen' => 'settings', 'order' => 0);
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $id = is_object($screen) && isset($screen->id) ? (string) $screen->id : '';
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
        $action = isset($_GET['action']) ? sanitize_key(wp_unslash($_GET['action'])) : '';
        $order_id = 0;
        if ('woocommerce_page_wc-orders' === $id) { // HPOS: the list, or one order with &action=edit&id=
            $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
            if ('wc-orders' !== $page) {
                return $none;
            }
            if ('' === $action || '-1' === $action) {
                return array('screen' => 'orders', 'order' => 0);
            }
            $order_id = 'edit' === $action && isset($_GET['id']) ? absint(wp_unslash($_GET['id'])) : 0;
        } elseif ('edit-shop_order' === $id) { // Legacy posts storage: edit.php?post_type=shop_order
            return array('screen' => 'orders', 'order' => 0);
        } elseif ('shop_order' === $id) { // Legacy posts storage: post.php?post=…&action=edit
            $order_id = 'edit' === $action && isset($_GET['post']) ? absint(wp_unslash($_GET['post'])) : 0;
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if ($order_id < 1 || !function_exists('wc_get_order') || !self::paid_with_caravel(wc_get_order($order_id))) {
            return $none;
        }
        return array('screen' => 'order', 'order' => $order_id);
    }

    /**
     * An order paid through Caravel Pay (either checkout choice) and still counted as paid: not a test order, not only
     * set to a paid status by hand, not refunded or cancelled since.
     *
     * @param WC_Order|false|null $order Order.
     * @return bool
     */
    private static function paid_with_caravel($order) {
        return is_object($order) && method_exists($order, 'get_payment_method') && method_exists($order, 'is_paid')
            && Caravel_Pay_Orders::is_gateway((string) $order->get_payment_method())
            && !Caravel_Pay_Test::is_test_order($order) && $order->is_paid() && self::paid_by_caravel($order);
    }

    /**
     * 1.2.16: whether this admin page load shows the review request (so its small stylesheet and script are needed).
     *
     * @return bool
     */
    public static function rating_assets_needed() {
        return function_exists('current_user_can') && current_user_can('manage_woocommerce') && '' !== self::rating_screen()['screen'] && self::rating_due();
    }

    /**
     * Whether the review request is due now (store paid enough, request not finished, 30 days since it was last shown).
     *
     * @param int|null $now Time.
     * @return bool
     */
    public static function rating_due($now = null) {
        $now = null === $now ? time() : (int) $now;
        $paid = self::paid();
        if ($paid['count'] < self::RATING_ORDERS || $paid['first'] < 1 || $now - $paid['first'] < self::RATING_AFTER) {
            return false;
        }
        $state = self::rating_state();
        if ($state['done'] || $state['shown'] >= self::RATING_MAX) {
            return false;
        }
        return 0 === $state['shown'] || $now - $state['last'] >= self::RATING_AGAIN;
    }

    /**
     * @return array{shown:int,last:int,done:bool}
     */
    public static function rating_state() {
        $state = get_option(self::RATING, array());
        $state = is_array($state) ? $state : array();
        return array(
            'shown' => isset($state['shown']) ? max(0, (int) $state['shown']) : 0,
            'last' => isset($state['last']) ? max(0, (int) $state['last']) : 0,
            'done' => !empty($state['done']),
        );
    }

    /**
     * admin_notices: the review request, for shop managers, on the Caravel Pay settings page, the Orders list and the
     * screen of an order paid with Caravel Pay (rating_screen()). Each time it is shown counts, on whichever of these
     * screens; after the second time it is never shown again, whatever the answer. Closing it with the notice's own
     * dismiss button therefore counts as "Not now". Showing it stamps 'last', so it is not due again in the same page
     * load: one page load counts once.
     */
    public static function rating_notice() {
        if (!function_exists('current_user_can') || !current_user_can('manage_woocommerce')) {
            return;
        }
        $where = self::rating_screen();
        if ('' === $where['screen'] || !self::rating_due()) {
            return;
        }
        $state = self::rating_state();
        $state['shown']++;
        $state['last'] = time();
        if ($state['shown'] >= self::RATING_MAX) {
            $state['done'] = true;
        }
        update_option(self::RATING, $state, false);
        ?>
        <div class="notice notice-info is-dismissible caravel-pay-rating">
            <p><strong><?php esc_html_e('Is Caravel Pay working for your store?', 'caravel-pay'); ?></strong>
                <?php
                // A lower bound: a store that updated from 1.2.14 or older had at most 10 orders per checkout choice counted.
                /* translators: %d: number of paid orders (3) */
                echo esc_html(sprintf(__('Your store has had %d or more paid orders through Caravel Pay.', 'caravel-pay'), self::RATING_ORDERS));
                echo ' ' . esc_html__('If you have a minute, an honest review on WordPress.org, good or bad, helps other store owners decide whether it suits them.', 'caravel-pay');
                ?>
            </p>
            <p class="caravel-pay-rating__actions">
                <a class="button button-primary caravel-pay-rating__review" href="<?php echo esc_url(self::choice_url('review', $where)); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Write a review on WordPress.org', 'caravel-pay'); ?></a>
                <?php if ($state['shown'] < self::RATING_MAX) : ?>
                    <a class="button" href="<?php echo esc_url(self::choice_url('later', $where)); ?>"><?php esc_html_e('Not now', 'caravel-pay'); ?></a>
                <?php endif; ?>
                <a class="button-link" href="<?php echo esc_url(self::choice_url('never', $where)); ?>"><?php esc_html_e('Don\'t ask again', 'caravel-pay'); ?></a>
            </p>
        </div>
        <?php
    }

    /**
     * @param string                          $choice review, later or never.
     * @param array{screen:string,order:int} $where  Where the request is shown (the answer returns there).
     * @return string
     */
    private static function choice_url($choice, array $where = array('screen' => 'settings', 'order' => 0)) {
        $back = '';
        if ('orders' === $where['screen']) {
            $back = '&back=orders';
        } elseif ('order' === $where['screen']) {
            $back = '&back=order&order=' . (int) $where['order'];
        }
        return wp_nonce_url(admin_url('admin-post.php?action=' . self::ACTION . '&choice=' . $choice . $back), self::ACTION);
    }

    /**
     * 1.2.16: where "Not now" and "Don't ask again" return to: the screen the request was shown on. Built here from a
     * fixed list (settings page, Orders list, an order's own edit screen), never taken from the request as a URL.
     *
     * @return string
     */
    private static function back_url() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- the nonce was checked in handle().
        $back = isset($_GET['back']) ? sanitize_key(wp_unslash($_GET['back'])) : '';
        $order_id = isset($_GET['order']) ? absint(wp_unslash($_GET['order'])) : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if ('order' === $back && $order_id > 0 && function_exists('wc_get_order')) {
            $order = wc_get_order($order_id);
            if (is_object($order) && method_exists($order, 'get_edit_order_url')) {
                return (string) $order->get_edit_order_url();
            }
        }
        if ('order' === $back || 'orders' === $back) {
            return Caravel_Pay_Orders::uses_hpos() ? admin_url('admin.php?page=wc-orders') : admin_url('edit.php?post_type=shop_order');
        }
        return admin_url('admin.php?page=wc-settings&tab=checkout&section=' . Caravel_Pay_Orders::GATEWAY_ID);
    }

    /**
     * admin-post: the answer to the review request. "review" opens the review page, "later" asks once more after 30 days
     * (if it hasn't been asked twice yet), "never" stops it. "later" and "never" return to the screen it was shown on.
     */
    public static function handle() {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You are not allowed to do this.', 'caravel-pay'), '', array('response' => 403));
        }
        check_admin_referer(self::ACTION);
        $choice = isset($_GET['choice']) ? sanitize_key(wp_unslash($_GET['choice'])) : '';
        $state = self::rating_state();
        $state['done'] = 'later' === $choice ? $state['done'] : true;
        if ('later' === $choice) {
            $state['last'] = time();
        }
        update_option(self::RATING, $state, false);
        if ('review' === $choice) {
            add_filter('allowed_redirect_hosts', array(__CLASS__, 'allow_review_host'));
            wp_safe_redirect(self::REVIEW_URL);
            exit;
        }
        wp_safe_redirect(self::back_url());
        exit;
    }

    /**
     * @param string[] $hosts Allowed redirect hosts.
     * @return string[]
     */
    public static function allow_review_host($hosts) {
        $hosts[] = 'wordpress.org';
        return $hosts;
    }
}
