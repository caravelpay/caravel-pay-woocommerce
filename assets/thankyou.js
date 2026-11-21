/**
 * Caravel Pay: keeps the order-received payment box current.
 * Polls this store's own /wp-json/caravel-pay/v1/order-status (same origin, order key required)
 * every 4 seconds, swaps the copy in place, and reloads once the order is paid so WooCommerce shows
 * it. Read-only GETs. Pauses in background tabs and stops after about 20 minutes.
 */
(function () {
  'use strict';
  var box = document.querySelector('.caravel-pay-state[data-status-url]');
  if (!box || !window.fetch) return;

  var copy = {};
  try { copy = JSON.parse(box.getAttribute('data-copy') || '{}'); } catch (e) { copy = {}; }
  var url = box.getAttribute('data-status-url');
  var state = box.getAttribute('data-state') || 'awaiting';
  var title = box.querySelector('.caravel-pay-state__title');
  var text = box.querySelector('.caravel-pay-state__text');
  var actions = box.querySelector('.caravel-pay-state__actions');
  var link = actions ? actions.querySelector('a') : null;
  var expiry = box.querySelector('.caravel-pay-state__expiry');
  var polls = 0;
  var failures = 0;
  var reloadKey = 'caravel-pay-reloads:' + location.pathname;

  function render(next) {
    if (!next || next === state || !copy[next]) return;
    state = next;
    box.className = box.className.replace(/caravel-pay-state--[\w-]+/, 'caravel-pay-state--' + next);
    box.setAttribute('data-state', next);
    if (title) title.textContent = copy[next].title;
    if (text) text.textContent = copy[next].body;
    if (actions) {
      actions.hidden = !copy[next].action;
      if (link && copy[next].action) link.textContent = copy[next].action;
    }
    if (expiry && next !== 'awaiting') expiry.hidden = true;
  }

  function reload() {
    var n = 0;
    try { n = parseInt(sessionStorage.getItem(reloadKey), 10) || 0; } catch (e) { n = 0; }
    if (n >= 20) return;
    try { sessionStorage.setItem(reloadKey, String(n + 1)); } catch (e) { /* storage blocked */ }
    location.reload();
  }

  function poll() {
    if (polls >= 300) return;
    setTimeout(function () {
      if (document.hidden) { poll(); return; }
      polls += 1;
      fetch(url, { credentials: 'omit', cache: 'no-store', headers: { Accept: 'application/json' } })
        .then(function (r) { if (!r.ok) throw new Error('status ' + r.status); return r.json(); })
        .then(function (data) {
          failures = 0;
          var next = data && data.state;
          if (next === 'paid') { reload(); return; }
          render(next);
          if (next === 'awaiting' || next === 'confirming' || next === 'finalising') poll();
        })
        .catch(function () {
          failures += 1;
          if (failures < 5) poll();
        });
    }, state === 'finalising' ? 3000 : 4000);
  }
  poll();
})();
