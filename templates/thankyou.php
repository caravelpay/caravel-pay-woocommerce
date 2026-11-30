<?php
/**
 * Order-received / view-order payment state for Caravel Pay orders.
 * Expected variable: $order (WC_Order). Display only; never changes the order.
 *
 * The buyer often lands here straight from the hosted checkout while the payment is still
 * confirming. assets/thankyou.js polls /wp-json/caravel-pay/v1/order-status (which needs the
 * order key) and swaps the copy in place, reloading once the order is paid.
 *
 * @package CaravelPay
 */

if (!defined('ABSPATH')) {
    exit;
}
if (!isset($order) || !is_object($order) || !Caravel_Pay_Orders::is_gateway($order->get_payment_method())) {
    return;
}

$caravel_pay_state = Caravel_Pay_REST::display_state($order, !$order->is_paid());
$caravel_pay_url = Caravel_Pay_Orders::buyer_url($order, (string) $order->get_meta(Caravel_Pay_Orders::META_URL, true));
$caravel_pay_tx = (string) $order->get_transaction_id();
$caravel_pay_tx_url = (string) $order->get_meta(Caravel_Pay_Orders::META_TX_URL, true);
$caravel_pay_expires = strtotime((string) $order->get_meta(Caravel_Pay_Orders::META_EXPIRES, true));

$caravel_pay_copy = array(
    'paid' => array(__('Payment received', 'caravel-pay'), __('Thank you. Your payment is confirmed and your order is being processed.', 'caravel-pay'), ''),
    'finalising' => array(__('Payment received', 'caravel-pay'), __('Your payment is confirmed. This page updates by itself in a moment.', 'caravel-pay'), ''),
    'confirming' => array(__('Confirming your payment', 'caravel-pay'), __('Your payment was detected and is being confirmed. You can close this page; we\'ll email you when your order is confirmed.', 'caravel-pay'), ''),
    'awaiting' => array(__('Waiting for your payment', 'caravel-pay'), __('We haven\'t received your payment yet. If you didn\'t finish paying, you can continue below.', 'caravel-pay'), __('Complete payment', 'caravel-pay')),
    'underpaid' => array(__('Payment incomplete', 'caravel-pay'), __('Less than the order total arrived. The store will contact you about the difference.', 'caravel-pay'), ''),
    'review' => array(__('Payment under review', 'caravel-pay'), __('Your payment needs a manual check. The store will contact you.', 'caravel-pay'), ''),
    'expired' => array(__('Payment time ran out', 'caravel-pay'), __('This payment expired before it was completed. Place the order again to pay.', 'caravel-pay'), ''),
    'closed' => array(__('Order closed', 'caravel-pay'), __('This order is no longer awaiting payment.', 'caravel-pay'), ''),
    'test_paid' => array(__('Test payment complete', 'caravel-pay'), __('This was a test order in Caravel Pay test mode. No money moved, and the order is on hold.', 'caravel-pay'), ''),
);
$caravel_pay_poll = in_array($caravel_pay_state, array('awaiting', 'confirming', 'finalising'), true);
$caravel_pay_current = $caravel_pay_copy[$caravel_pay_state];
$caravel_pay_status_url = '';
if ($caravel_pay_poll) {
    $caravel_pay_status_url = add_query_arg(array('order' => $order->get_id(), 'key' => $order->get_order_key()), rest_url('caravel-pay/v1/order-status'));
    wp_enqueue_script('caravel-pay-thankyou', plugins_url('assets/thankyou.js', CARAVEL_PAY_FILE), array(), CARAVEL_PAY_VERSION, true);
}
$caravel_pay_json = array();
foreach ($caravel_pay_copy as $caravel_pay_key => $caravel_pay_item) {
    $caravel_pay_json[$caravel_pay_key] = array('title' => $caravel_pay_item[0], 'body' => $caravel_pay_item[1], 'action' => '' !== $caravel_pay_item[2] && '' !== $caravel_pay_url ? $caravel_pay_item[2] : '');
}
?>
<section class="caravel-pay-state caravel-pay-state--<?php echo esc_attr($caravel_pay_state); ?>" aria-labelledby="caravel-pay-state-title"
    data-state="<?php echo esc_attr($caravel_pay_state); ?>"
    <?php if ($caravel_pay_poll) : ?>
    data-status-url="<?php echo esc_url($caravel_pay_status_url); ?>"
    data-copy="<?php echo esc_attr(wp_json_encode($caravel_pay_json)); ?>"
    <?php endif; ?>>
    <div class="caravel-pay-state__body" aria-live="polite">
        <h2 class="caravel-pay-state__title" id="caravel-pay-state-title"><?php echo esc_html($caravel_pay_current[0]); ?></h2>
        <p class="caravel-pay-state__text"><?php echo esc_html($caravel_pay_current[1]); ?></p>
        <?php if (Caravel_Pay_Test::is_test_order($order)) : ?>
            <p class="caravel-pay-state__meta caravel-pay-state__test"><strong><?php esc_html_e('Test order', 'caravel-pay'); ?></strong> <?php esc_html_e('Placed in Caravel Pay test mode: no real payment.', 'caravel-pay'); ?></p>
        <?php endif; ?>
        <p class="caravel-pay-state__actions"<?php echo '' !== $caravel_pay_current[2] && '' !== $caravel_pay_url ? '' : ' hidden'; ?>>
            <a class="button wp-element-button" href="<?php echo esc_url('' !== $caravel_pay_url ? $caravel_pay_url : '#'); ?>"><?php echo esc_html('' !== $caravel_pay_current[2] ? $caravel_pay_current[2] : __('Complete payment', 'caravel-pay')); ?></a>
        </p>
        <?php if ('awaiting' === $caravel_pay_state && $caravel_pay_expires && $caravel_pay_expires > time()) : ?>
            <p class="caravel-pay-state__meta caravel-pay-state__expiry">
                <?php
                /* translators: %s: time left, for example "45 mins" */
                echo esc_html(sprintf(__('The payment page stays open for %s more.', 'caravel-pay'), human_time_diff(time(), $caravel_pay_expires)));
                ?>
            </p>
        <?php endif; ?>
        <?php if ('paid' === $caravel_pay_state && preg_match('/^0x[0-9a-fA-F]{64}$/D', $caravel_pay_tx)) : ?>
            <p class="caravel-pay-state__meta">
                <?php esc_html_e('Transaction', 'caravel-pay'); ?>
                <?php $caravel_pay_short = substr($caravel_pay_tx, 0, 8) . '…' . substr($caravel_pay_tx, -6); ?>
                <?php if (0 === strpos($caravel_pay_tx_url, 'https://')) : ?>
                    <a href="<?php echo esc_url($caravel_pay_tx_url); ?>" target="_blank" rel="noopener noreferrer"><code><?php echo esc_html($caravel_pay_short); ?></code></a>
                <?php else : ?>
                    <code><?php echo esc_html($caravel_pay_short); ?></code>
                <?php endif; ?>
            </p>
        <?php endif; ?>
    </div>
</section>
