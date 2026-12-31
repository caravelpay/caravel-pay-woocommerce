<?php
/**
 * A new store's first paid order (since 1.2.15).
 *
 * - The settings page shows a short "Before your first paid order" box until the store's first paid Caravel Pay order.
 * - After at least 2 paid orders (1.3.0; no waiting time), an honest review on WordPress.org is asked for on the
 *   Caravel Pay settings page, the WooCommerce Orders list and the screen of an order paid with Caravel Pay (HPOS and
 *   legacy posts storage), only to shop managers.
 * - Passive page renders never change the stored state. State updates only on an explicit merchant action:
 *   "Write a review on WordPress.org" or "Don't ask again" permanently closes it; "Not now" or WordPress's native notice
 *   dismiss button snoozes it for 30 days, at most twice in total before closing permanently.
 * - 1.3.0: once per store, the snooze that 1.2.15 and 1.2.16 stored for a mere page view is cleared (upgrade()).
 * - 1.3.0: one quiet review link at the bottom of the Caravel Pay settings page (render_review_link()). It is a plain
 *   link: nothing is stored or counted.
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
    /** 1.3.0: asked after 2 paid orders, without a waiting time (1.2.17 to 1.2.22: 3 orders and 3 days, or 5 orders). */
    const RATING_ORDERS = 2;
    const RATING_AGAIN = 2592000; // 30 days between explicit snoozes.
    const RATING_MAX = 2;
    /** Option (autoload on, 1.3.0): set once the one-time clearing of the 1.2.15/1.2.16 view snooze has run. */
    const RATING_RESET = 'caravel_pay_rating_reset';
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
                    'status' => function_exists('wc_get_is_paid_statuses') ? wc_get_is_paid_statuses() : array('processing', 'completed'),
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
                <li><strong><?php esc_html_e('Testing with a real card? Use an order of $45 or more.', 'caravel-pay'); ?></strong>
                    <?php esc_html_e('Under $45, some payment options are hidden from your buyer.', 'caravel-pay'); ?></li>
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
     * @param string $expected Settings section: the card choice, or the Revolut choice.
     * @return bool
     */
    public static function on_settings_page($expected = Caravel_Pay_Orders::GATEWAY_ID) {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
        $section = isset($_GET['section']) ? sanitize_key(wp_unslash($_GET['section'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if ('wc-settings' !== $page || 'checkout' !== $tab || $expected !== $section) {
            return false;
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen) {
            return true;
        }
        $sid = (string) $screen->id;
        return 'woocommerce_page_wc-settings' === $sid || '_page_wc-settings' === substr($sid, -17);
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
        $hpos_screen = function_exists('wc_get_page_screen_id') ? (string) wc_get_page_screen_id('shop-order') : 'woocommerce_page_wc-orders';
        if ('woocommerce_page_wc-orders' === $id || ($hpos_screen === $id && 'shop_order' !== $id)) { // HPOS: the list, or one order with &action=edit&id=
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
     * Whether the review request is due now: at least RATING_ORDERS paid orders (1.3.0: 2, no waiting time), request
     * not finished, and either not snoozed yet or 30 days since the last explicit snooze.
     *
     * @param int|null $now Time.
     * @return bool
     */
    public static function rating_due($now = null) {
        $now = null === $now ? time() : (int) $now;
        $paid = self::paid();
        $eligible = $paid['count'] >= self::RATING_ORDERS;
        if (!$eligible || Caravel_Pay_Address::blocks_checkout()) {
            return false; // Not while Caravel Pay refuses this shop's address: first things first.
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
     * screen of an order paid with Caravel Pay (rating_screen()). Passive page renders never mutate state (1.2.17):
     * state is updated only when the merchant clicks an action or WordPress's native dismiss button.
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
        ?>
        <div class="notice notice-info is-dismissible caravel-pay-rating" data-dismiss-url="<?php echo esc_url(self::dismiss_url()); ?>">
            <p><strong><?php esc_html_e('Is Caravel Pay working for your store?', 'caravel-pay'); ?></strong>
                <?php
                // A lower bound: a store that updated from 1.2.14 or older had at most 10 orders per checkout choice counted.
                /* translators: %d: number of paid orders (2) */
                echo esc_html(sprintf(__('Your store has had %d or more paid orders through Caravel Pay.', 'caravel-pay'), self::RATING_ORDERS));
                echo ' ' . esc_html__('If you have a minute, an honest review on WordPress.org, good or bad, helps other store owners decide whether it suits them.', 'caravel-pay');
                ?>
            </p>
            <p class="caravel-pay-rating__actions">
                <a class="button button-primary caravel-pay-rating__review" href="<?php echo esc_url(self::choice_url('review', $where)); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Write a review on WordPress.org', 'caravel-pay'); ?></a>
                <?php if ($state['shown'] + 1 < self::RATING_MAX) : ?>
                    <a class="button" href="<?php echo esc_url(self::choice_url('later', $where)); ?>"><?php esc_html_e('Not now', 'caravel-pay'); ?></a>
                <?php endif; ?>
                <a class="button-link" href="<?php echo esc_url(self::choice_url('never', $where)); ?>"><?php esc_html_e('Don\'t ask again', 'caravel-pay'); ?></a>
            </p>
        </div>
        <?php
    }

    /**
     * 1.3.0: the last line of the Caravel Pay settings page. A plain link to the review page, for every store: it stores
     * nothing, counts nothing and does not depend on the review request.
     */
    public static function render_review_link() {
        echo '<p class="description caravel-pay-review-link">' . esc_html__('Enjoying Caravel Pay?', 'caravel-pay')
            . ' <a href="' . esc_url(self::REVIEW_URL) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Leave an honest review on WordPress.org', 'caravel-pay') . '</a></p>';
    }

    /**
     * admin_init, 1.3.0, once per store (its own flag, RATING_RESET): 1.2.15 and 1.2.16 counted a page view of the request
     * as an answer and stored shown = 1, which snoozed it for 30 days. That row is cleared, so the store is asked as if it
     * had never been. A real "Not now" stored the same row and is cleared too. A finished request (done) is never touched,
     * and neither is shown = 2. Never called while rendering a page's notices.
     */
    public static function upgrade() {
        if (false !== get_option(self::RATING_RESET, false)) {
            return;
        }
        $state = get_option(self::RATING, null);
        if (is_array($state) && empty($state['done']) && isset($state['shown']) && 1 === (int) $state['shown']) {
            delete_option(self::RATING);
        }
        add_option(self::RATING_RESET, '1.3.0', '', true);
    }

    /**
     * Nonce-protected AJAX endpoint called when the merchant clicks WordPress's native dismiss button on the notice.
     *
     * @return string
     */
    private static function dismiss_url() {
        return wp_nonce_url(admin_url('admin-ajax.php?action=' . self::ACTION . '&choice=later'), self::ACTION);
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
     * Record an explicit merchant action on the review request.
     *
     * @param string $choice review, later or never.
     * @return array{shown:int,last:int,done:bool}
     */
    private static function apply_choice($choice) {
        $state = self::rating_state();
        if ('later' === $choice) {
            $state['shown']++;
            $state['last'] = time();
            if ($state['shown'] >= self::RATING_MAX) {
                $state['done'] = true;
            }
        } elseif ('review' === $choice || 'never' === $choice) {
            $state['done'] = true;
        } else {
            return $state;
        }
        update_option(self::RATING, $state, false);
        return $state;
    }

    /**
     * admin-post: the answer to the review request. "review" opens the review page and finishes it, "later" snoozes it
     * for 30 days (at most RATING_MAX times, then finishes it), "never" finishes it. "later" and "never" return to the
     * screen it was shown on.
     */
    public static function handle() {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You are not allowed to do this.', 'caravel-pay'), '', array('response' => 403));
        }
        check_admin_referer(self::ACTION);
        $choice = isset($_GET['choice']) ? sanitize_key(wp_unslash($_GET['choice'])) : '';
        self::apply_choice($choice);
        if ('review' === $choice) {
            add_filter('allowed_redirect_hosts', array(__CLASS__, 'allow_review_host'));
            wp_safe_redirect(self::REVIEW_URL);
            exit;
        }
        wp_safe_redirect(self::back_url());
        exit;
    }

    /**
     * wp_ajax_caravel_pay_rating (1.2.17): lightweight nonce-verified handler for WordPress's native notice dismiss
     * button (snoozes like "Not now", max RATING_MAX times).
     */
    public static function handle_ajax() {
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => __('You are not allowed to do this.', 'caravel-pay')), 403);
        }
        check_ajax_referer(self::ACTION, '_wpnonce');
        $choice = isset($_GET['choice']) ? sanitize_key(wp_unslash($_GET['choice'])) : 'later';
        if ('' === $choice) {
            $choice = 'later';
        }
        if (!in_array($choice, array('later', 'never', 'review'), true)) {
            wp_send_json_error(array('message' => __('Invalid Caravel Pay request.', 'caravel-pay')), 400);
        }
        wp_send_json_success(self::apply_choice($choice));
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
