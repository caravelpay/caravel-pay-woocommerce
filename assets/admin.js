/**
 * Caravel Pay settings: "Use this wallet" copies a wallet found in the PayGate plugin's settings
 * into the Payout wallet field. Nothing is saved until the merchant clicks Save.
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
})();
