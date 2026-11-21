/**
 * Caravel Pay: Checkout block payment methods.
 * Data comes from PHP (`caravel_pay_data`, and `caravel_pay_revolut_data` for the Revolut choice). No payment logic or
 * credentials live here: the order is created server-side and the buyer is redirected to the hosted checkout.
 */
(function () {
  'use strict';

  var wc = window.wc || {};
  var wp = window.wp || {};
  if (!wc.wcBlocksRegistry || !wc.wcSettings || !wp.element) return;

  var h = wp.element.createElement;
  var decode = (wp.htmlEntities && wp.htmlEntities.decodeEntities) || function (s) { return s; };

  // Same classes as the classic checkout row (Caravel_Pay_Logos::css_class), styled and timed by checkout.css and
  // kept on one clock by paytiles.js.
  function logosClass(count) {
    if (count === 4) return 'caravel-paytiles caravel-paytiles--fade caravel-paytiles--fade4';
    return count === 2 ? 'caravel-paytiles caravel-paytiles--fade' : 'caravel-paytiles';
  }

  function register(name, fallbackTitle) {
    var data = wc.wcSettings.getSetting(name + '_data', null);
    if (!data || typeof data !== 'object') return;

    var title = decode(typeof data.title === 'string' && data.title !== '' ? data.title : fallbackTitle);
    var description = decode(typeof data.description === 'string' ? data.description : '');
    var iconUrl = typeof data.icon_url === 'string' ? data.icon_url : '';
    var logos = (Array.isArray(data.logos) ? data.logos : []).filter(function (logo) {
      return logo && typeof logo.src === 'string' && logo.src !== '' && typeof logo.alt === 'string';
    });

    function Label(props) {
      var C = (props && props.components) || {};
      var text = C.PaymentMethodLabel ? h(C.PaymentMethodLabel, { text: title }) : h('span', null, title);
      if (logos.length) {
        return h(
          'span',
          { className: 'caravel-pay-label' },
          text,
          h.apply(null, ['span', { className: logosClass(logos.length) }].concat(logos.map(function (logo) {
            return h('img', { key: logo.src, src: logo.src, alt: logo.alt, width: 32, height: 21 });
          })))
        );
      }
      if (!iconUrl) return text;
      return h(
        'span',
        { className: 'caravel-pay-label' },
        text,
        h('img', { src: iconUrl, alt: '', className: 'caravel-pay-label__icon', 'aria-hidden': 'true' })
      );
    }

    function Content() {
      return description ? h('div', { className: 'caravel-pay-description' }, description) : null;
    }

    wc.wcBlocksRegistry.registerPaymentMethod({
      name: name,
      paymentMethodId: name,
      label: h(Label),
      content: h(Content),
      edit: h(Content),
      canMakePayment: function () { return true; },
      ariaLabel: title,
      supports: { features: Array.isArray(data.supports) ? data.supports : ['products'] }
    });
  }

  register('caravel_pay', 'Card, Apple Pay or Google Pay');
  register('caravel_pay_revolut', 'Revolut');
})();
