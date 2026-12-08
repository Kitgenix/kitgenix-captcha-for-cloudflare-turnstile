/**
 * Kitgenix CAPTCHA for Cloudflare Turnstile – 2.3.0 admin panels
 * (Cloudflare dashboard loader, confirmations).
 */
(function () {
  'use strict';

  var cfg = window.KitgenixTurnstileSecurityAdmin || {};
  var range = '24h';
  var loadedOnce = false;
  var busy = false;

  function box() { return document.querySelector('[data-kitgenix-cf-dashboard]'); }

  function isVisible(el) {
    if (!el) return false;
    var panel = el.closest('[data-kitgenix-tab-panel]');
    return !(panel && (panel.hidden || panel.getAttribute('aria-hidden') === 'true' || panel.offsetParent === null));
  }

  function load(force) {
    var el = box();
    if (!el || busy) return;
    busy = true;
    el.setAttribute('aria-busy', 'true');
    el.innerHTML = '<p class="description">' + (cfg.loading || 'Loading…') + '</p>';
    var body = new URLSearchParams();
    body.append('action', 'kitgenix_ts_cf_dashboard');
    body.append('nonce', cfg.nonce || '');
    body.append('range', range);
    if (force) body.append('force', '1');
    fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        // Server-rendered, fully escaped HTML.
        el.innerHTML = (res && res.success && res.data) ? res.data.html : '<div class="notice notice-error inline"><p>' + (cfg.error || 'Error') + '</p></div>';
        loadedOnce = true;
      })
      .catch(function () {
        el.innerHTML = '<div class="notice notice-error inline"><p>' + (cfg.error || 'Error') + '</p></div>';
      })
      .then(function () { busy = false; el.removeAttribute('aria-busy'); });
  }

  function maybeLoad() {
    if (!loadedOnce && isVisible(box())) load(false);
  }

  document.addEventListener('click', function (e) {
    var t = e.target;
    if (!t || !t.closest) return;

    var r = t.closest('[data-kitgenix-cf-range]');
    if (r) {
      e.preventDefault();
      range = r.getAttribute('data-kitgenix-cf-range') || '24h';
      document.querySelectorAll('[data-kitgenix-cf-range]').forEach(function (b) {
        b.classList.toggle('button-primary', b === r);
      });
      load(false);
      return;
    }
    if (t.closest('[data-kitgenix-cf-refresh]')) {
      e.preventDefault();
      load(true);
      return;
    }
    var c = t.closest('[data-kitgenix-confirm]');
    if (c && !window.confirm(cfg.confirm || 'Are you sure?')) {
      e.preventDefault();
      return;
    }
    if (t.closest('[data-kitgenix-tab]')) {
      setTimeout(maybeLoad, 60);
    }
  });

  window.addEventListener('hashchange', function () { setTimeout(maybeLoad, 60); });
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () { setTimeout(maybeLoad, 120); });
  } else {
    setTimeout(maybeLoad, 120);
  }
})();
