/**
 * Caravel Pay settings: "Use this wallet" copies a wallet found in another card-to-crypto plugin's
 * settings (one of the plugins the import reads) into the Payout wallet field.
 * Nothing is saved until the merchant clicks Save.
 * 1.2.15: hides the review request once its review link is clicked.
 * 1.2.17: persists WordPress's native notice dismiss button via the nonce-verified AJAX snooze URL (1.2.22: also for
 * the notice about a changed shop address).
 */
(function () {
  'use strict';
  document.addEventListener('click', function (event) {
    var button = event.target && event.target.closest ? event.target.closest('.caravel-pay-use-wallet') : null;
    if (!button) return;
    event.preventDefault();
    var field = document.getElementById('woocommerce_caravel_pay_payout_address');
    var wallet = button.getAttribute('data-wallet') || '';
    if (!field || !/^0x[0-9a-fA-F]{40}$/.test(wallet)) return;
    field.value = wallet;
    field.dispatchEvent(new Event('change', { bubbles: true }));
    field.focus();
  });
  // 1.2.15: the review link opens WordPress.org in a new tab and records the answer; hide the request here too.
  document.addEventListener('click', function (event) {
    var link = event.target && event.target.closest ? event.target.closest('.caravel-pay-rating__review') : null;
    var notice = link && link.closest ? link.closest('.caravel-pay-rating') : null;
    if (notice) {
      window.setTimeout(function () { notice.style.display = 'none'; }, 0);
    }
  });
  // 1.2.17: closing the review notice via WordPress's native dismiss button records a snooze ("Not now").
  document.addEventListener('click', function (event) {
    var button = event.target && event.target.closest ? event.target.closest('.caravel-pay-rating .notice-dismiss, .caravel-pay-address .notice-dismiss') : null;
    var notice = button && button.closest ? button.closest('.caravel-pay-rating, .caravel-pay-address') : null;
    var url = notice ? notice.getAttribute('data-dismiss-url') : '';
    if (!url || !window.fetch) return;
    window.fetch(url, { method: 'GET', credentials: 'same-origin', keepalive: true }).catch(function () {});
  });
})();
