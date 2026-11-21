/**
 * Caravel Pay: keeps the checkout logos on one clock.
 * WooCommerce redraws the payment list on every method click, address change and coupon, and a redrawn logo would
 * start its fade again on Visa. Every logo animation is pinned to the page's own timeline instead (startTime 0), so a
 * redrawn row carries on where the old one was. The observer runs before the next paint, so the restart is never seen.
 * No animation (reduced motion, an older browser): nothing to do.
 */
(function () {
  'use strict';
  if (!('getAnimations' in Element.prototype) || !window.MutationObserver) return;

  function pin() {
    var tiles = document.querySelectorAll('.caravel-paytiles--fade > img');
    for (var i = 0; i < tiles.length; i++) {
      var running = tiles[i].getAnimations();
      for (var j = 0; j < running.length; j++) {
        if (String(running[j].animationName).indexOf('caravel-paytile-') === 0 && running[j].startTime !== 0) {
          running[j].startTime = 0;
        }
      }
    }
  }

  pin();
  new MutationObserver(function (records) {
    for (var k = 0; k < records.length; k++) {
      if (records[k].addedNodes.length) {
        pin();
        return;
      }
    }
  }).observe(document.documentElement, { childList: true, subtree: true });
})();
