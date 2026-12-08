/**
 * Kitgenix CAPTCHA for Cloudflare Turnstile – Public script
 *
 * WHAT THIS DOES (high level)
 * ---------------------------------------------------------
 * - Renders Cloudflare Turnstile inside any container with `.cf-turnstile`.
 * - Writes the token to a hidden input: <input type="hidden" name="cf-turnstile-response" />
 * - Optionally disables the submit button until Turnstile succeeds.
 * - Auto-resets/refreshes the widget after a configurable freshness window.
 * - Shows a small inline message when a token expires or an error occurs.
 * - Hooks into popular form plugins to render, reset on errors, and re-render after AJAX.
 *
 * WHERE IT RENDERS (GUIDES)
 * ---------------------------------------------------------
 * - WordPress core forms (login/register/lost password/comment) – via `.cf-turnstile` containers output by PHP.
 * - Elementor forms/popups – see `renderElementorWidgets()` and elementor event hooks below.
 * - Gravity Forms – `renderGravityFormsWidgets()` + `gform_post_render`.
 * - Formidable Forms – `renderFormidableFormsWidgets()` + frm events.
 * - Forminator – `renderForminatorWidgets()` + forminator events.
 * - Jetpack Forms – `renderJetpackFormsWidgets()` after their form HTML loads.
 * - Kadence Blocks Forms – `renderKadenceFormsWidgets()` when Kadence is present.
 * - WooCommerce Blocks Checkout – `wooBlocksIntegration()` rebuilds the container
 *   client-side if WooCommerce's React re-render wipes out the PHP-injected one.
 *
 * IMPORTANT INTEGRATION HOOK
 * ---------------------------------------------------------
 * This module is exposed on `window.KitgenixCaptchaForCloudflareTurnstile`.
 * The WooCommerce Blocks fetch bridge (added via PHP) optionally calls
 *   window.KitgenixCaptchaForCloudflareTurnstile.getLastToken()
 * to attach the token to Store API requests.
 */

(function ($) {
  const KitgenixCaptchaForCloudflareTurnstile = {
    widgets: [],
    config: window.KitgenixCaptchaForCloudflareTurnstileConfig || {},
    observer: null,
    retryLimit: 20,

    // Remember the most recently set token so other scripts (e.g., Woo Blocks bridge)
    // can access it without DOM lookups.
    _lastToken: '',

    // Adaptive risk (roadmap §3): the challenge mode the server picked for this
    // visitor ({ mode: skip|invisible|managed|stepup, rt, sitekey, variant }).
    risk: null,
    _riskState: 'idle',
    _riskStarted: 0,

    _loadRisk() {
      const cfg = this.config.risk;
      if (!cfg || !cfg.endpoint || !window.fetch || this._riskState !== 'idle') {
        if (this._riskState === 'idle') this._riskState = 'done';
        return;
      }
      this._riskState = 'pending';
      this._riskStarted = Date.now();
      let controller = null;
      try { controller = new AbortController(); } catch (e) { controller = null; }
      const timer = setTimeout(() => { try { if (controller) controller.abort(); } catch (e) {} }, parseInt(cfg.timeout_ms || 2000, 10));
      fetch(cfg.endpoint, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' }, signal: controller ? controller.signal : undefined })
        .then((r) => (r.ok ? r.json() : null))
        .then((data) => {
          if (data && typeof data.mode === 'string') {
            this.risk = data;
            this._applyRiskToDom(document);
          }
        })
        .catch(() => {})
        .then(() => { clearTimeout(timer); this._riskState = 'done'; });
    },

    // Account-security forms are never skipped (the server refuses to skip them too).
    _isCriticalContainer(node) {
      try {
        const action = (node.getAttribute('data-action') || '').toLowerCase();
        if (['memberpress', 'paidmembershipspro', 'ultimatemember', 'buddypress'].indexOf(action) !== -1) return true;
        const form = node.closest ? node.closest('form') : null;
        if (!form) return true; // can't carry our hidden fields – keep the normal widget
        if (form.querySelector('input[type=password]')) return true;
        const sig = [form.id || '', form.className || '', form.getAttribute('action') || '', form.getAttribute('name') || ''].join(' ');
        return /login|log-in|signin|register|registration|signup|sign-up|lost|reset|password|account/i.test(sig);
      } catch (e) { return true; }
    },

    _isOurContainer(node, sitekey) {
      const ours = this.config.site_key || '';
      const key = sitekey || (node && node.getAttribute ? node.getAttribute('data-sitekey') : '') || '';
      return !ours || key === ours || (this.risk && this.risk.sitekey && key === this.risk.sitekey);
    },

    // Add the signed render stamp (time-to-submit) and step-up variant to the form.
    _decorateRiskForm(node, variant) {
      const r = this.risk;
      const cfg = this.config.risk || {};
      if (!r || !node || !node.closest) return;
      const form = node.closest('form');
      if (!form) return;
      const put = (name, value) => {
        if (!name) return;
        let input = form.querySelector('input[name="' + name + '"]');
        if (!input) {
          input = document.createElement('input');
          input.type = 'hidden';
          input.name = name;
          form.appendChild(input);
        }
        input.value = value || '';
      };
      if (r.rt) put(cfg.rt_field, r.rt);
      put(cfg.variant_field, variant || '');
    },

    _isRiskSkipped(el) {
      return !!(el && el.getAttribute && el.getAttribute('data-kitgenix-risk') === 'skip');
    },

    // Rewrite data-* attributes before any render path reads them, so every
    // integration-specific renderer picks up the risk decision.
    _applyRiskToDom(scope) {
      const r = this.risk;
      if (!r) return;
      try {
        (scope || document).querySelectorAll('.cf-turnstile').forEach((el) => {
          if (!this._isOurContainer(el) || el.getAttribute('data-kitgenix-risk-applied') === '1') return;
          el.setAttribute('data-kitgenix-risk-applied', '1');
          const canCarry = !!(el.closest && el.closest('form'));
          if (r.mode === 'invisible') {
            el.setAttribute('data-appearance', 'interaction-only');
          } else if (r.mode === 'stepup') {
            el.setAttribute('data-appearance', 'always');
            if (r.sitekey && canCarry) el.setAttribute('data-sitekey', r.sitekey);
          }
          this._decorateRiskForm(el, (r.mode === 'stepup' && r.sitekey && canCarry) ? r.variant : '');
        });
      } catch (e) { /* ignore */ }
    },

    // Safety net for render paths that build params themselves: wrap
    // turnstile.render() once so the risk decision applies to our widgets only.
    _patchTurnstile() {
      if (typeof turnstile === 'undefined' || !turnstile || turnstile.__kitgenixRiskPatched || !this.config.risk) return;
      const original = turnstile.render.bind(turnstile);
      const self = this;
      turnstile.render = function (target, params) {
        try {
          const node = typeof target === 'string' ? document.querySelector(target) : target;
          const r = self.risk;
          if (r && node && params && self._isOurContainer(node, params.sitekey)) {
            const canCarry = !!(node.closest && node.closest('form'));
            if (r.mode === 'skip' && !self._isCriticalContainer(node)) {
              node.setAttribute('data-kitgenix-risk', 'skip');
              node.classList.add('kitgenix-ts-risk-skip');
              const marker = document.createElement('span');
              marker.className = 'kitgenix-ts-risk-skip-marker';
              marker.hidden = true;
              node.appendChild(marker);
              self._decorateRiskForm(node, '');
              self.enableSubmit(node);
              return undefined;
            }
            params = Object.assign({}, params);
            if (r.mode === 'invisible') params.appearance = 'interaction-only';
            if (r.mode === 'stepup') {
              params.appearance = 'always';
              if (r.sitekey && canCarry) params.sitekey = r.sitekey;
            }
            self._decorateRiskForm(node, (r.mode === 'stepup' && r.sitekey && canCarry) ? r.variant : '');
          }
        } catch (e) { /* fall through to the original render */ }
        return original(target, params);
      };
      turnstile.__kitgenixRiskPatched = true;
    },
    getLastToken() {
      return this._lastToken || '';
    },

    // Timers per widget (idle freshness + token age)
    _timers: typeof WeakMap !== 'undefined' ? new WeakMap() : null,
    _getTimers(el) {
      if (this._timers) {
        if (!this._timers.get(el)) this._timers.set(el, { idle: null, age: null, reveal: null });
        return this._timers.get(el);
      }
      // Fallback without WeakMap
      let bag = el.__kitgenixcaptchaforcloudflareturnstileTimers;
      if (!bag) { bag = { idle: null, age: null, reveal: null }; el.__kitgenixcaptchaforcloudflareturnstileTimers = bag; }
      return bag;
    },
    _clearTimers(el) {
      const t = this._getTimers(el);
      if (t.idle)  { clearTimeout(t.idle);  t.idle  = null; }
      if (t.age)   { clearTimeout(t.age);   t.age   = null; }
      if (t.reveal){ clearTimeout(t.reveal);t.reveal= null; }
    },
    // After a short delay, if still no token in Interaction Only, surface the UI and optionally disable submit
    _scheduleRevealIfNoToken(el) {
      try {
        const t = this._getTimers(el);
        if (t.reveal) clearTimeout(t.reveal);
        const ms = parseInt(this.config.reveal_delay_ms || 5000, 10);
        if (!ms || ms < 1000) return;
        t.reveal = setTimeout(() => {
          try {
            const $form = $(el).closest('form');
            const token = $form.find('input[name="cf-turnstile-response"]').val() || '';
            if (token) return; // already verified invisibly
            if (el.getAttribute('data-appearance') === 'interaction-only') {
              if (el.classList.contains('kitgenix-ts-collapsed')) {
                el.classList.remove('kitgenix-ts-collapsed');
              }
              if (this.config.disable_submit) {
                this.disableSubmit(el);
              }
              try { if (typeof turnstile !== 'undefined') turnstile.reset(el); } catch (e) {}
              // Rely on Cloudflare's own UI; do not show our inline prompt here.
              try { el.scrollIntoView({ behavior: 'smooth', block: 'center' }); } catch (e) {}
            }
          } catch (e) { /* ignore */ }
        }, ms);
      } catch (e) { /* noop */ }
    },

    // Small helper to show/hide inline messages under a widget container
    _showInlineMsg(el, text, type) {
      if (!el) return;
      const cfg = (this.config && this.config.messages) || {};
      if (cfg.suppress === true) return; // allow suppression of inline notices via config
      this._clearInlineMsg(el);
      const msg = document.createElement('div');
      msg.className = 'kitgenix-captcha-for-cloudflare-turnstile-ts-inline-msg kitgenix-captcha-for-cloudflare-turnstile-type-' + (type || 'expired');
      msg.setAttribute('role', 'alert');
      msg.setAttribute('aria-live', 'polite');
      const messages = (this.config && this.config.messages) || {};
      const fallback = messages.prompt || 'Please complete the verification to continue.';
      msg.textContent = text || fallback;
      if (el.parentNode) {
        el.parentNode.insertBefore(msg, el.nextSibling);
      }
    },
    _clearInlineMsg(el) {
      if (!el || !el.parentNode) return;
      const next = el.nextSibling;
      if (next && next.classList && next.classList.contains('kitgenix-captcha-for-cloudflare-turnstile-ts-inline-msg')) {
        try { next.remove(); } catch (e) { if (window.console) console.warn(e); }
      }
    },

    // Freshness: if user never solves, reset after X ms
    _scheduleIdleReset(el) {
      if (this._isRiskSkipped(el)) return;
      const t = this._getTimers(el);
      if (t.idle) clearTimeout(t.idle);
      const ms = parseInt(this.config.freshness_ms || 150000, 10);
      if (!ms || ms < 30000) return; // min 30s
      t.idle = setTimeout(() => {
        const $form = $(el).closest('form');
        const token = $form.find('input[name="cf-turnstile-response"]').val() || '';
        if (!token) {
          this.resetWidget(el, 'expired');
        }
      }, ms);
    },

    // Freshness: if token was obtained, reset after X ms
    _scheduleTokenAgeReset(el) {
      const t = this._getTimers(el);
      if (t.age) clearTimeout(t.age);
      const ms = parseInt(this.config.freshness_ms || 150000, 10);
      if (!ms || ms < 30000) return;
      t.age = setTimeout(() => {
        this.resetWidget(el, 'expired');
      }, ms);
    },

    sizeMap: {
      small: 'compact',
      compact: 'compact',
      medium: 'normal',
      large: 'normal',
      standard: 'normal',
      normal: 'normal',
      flexible: 'flexible' // Cloudflare will stretch to 100% width
    },

    // Ensure a hidden input exists for the closest form so we can store the token.
    ensureHiddenInput: function (el) {
      try {
        const $form = jQuery(el).closest('form');
        if (!$form.length) return;
        let $input = $form.find('input[name="cf-turnstile-response"]');
        if (!$input.length) {
          $input = jQuery('<input type="hidden" name="cf-turnstile-response" />').appendTo($form);
        }
      } catch (e) { /* ignore */ }
    },

    // Lazy render (T6, see ROADMAP.md): when enabled, defer the actual
    // turnstile.render() call – the part that pulls in Cloudflare's iframe and
    // causes layout shift – until a container is within `rootMargin` of the
    // viewport, instead of mounting every widget on the page immediately.
    // Everything else about a widget's setup (hidden input, event listeners)
    // still happens right away; only the expensive mount is deferred.
    _whenNearViewport(el, cb) {
      try {
        if (!this.config.lazy_render || typeof IntersectionObserver === 'undefined') {
          cb();
          return;
        }
        if (el.dataset.kitgenixLazyVisible === '1' || el.__kitgenixLazyObserver) {
          if (el.dataset.kitgenixLazyVisible === '1') cb();
          return;
        }
        const obs = new IntersectionObserver((entries) => {
          entries.forEach((entry) => {
            if (entry.isIntersecting) {
              el.dataset.kitgenixLazyVisible = '1';
              obs.disconnect();
              delete el.__kitgenixLazyObserver;
              cb();
            }
          });
        }, { rootMargin: '200px 0px' });
        el.__kitgenixLazyObserver = obs;
        obs.observe(el);
      } catch (e) { cb(); }
    },

    // Deduplicate extra containers in Elementor popups: keep only the first per form
    _dedupeElementorContainers(scope) {
      try {
        const root = scope || document;
        const forms = root.querySelectorAll('.elementor-popup-modal .elementor-form');
        forms.forEach(function(form){
          const list = form.querySelectorAll('.cf-turnstile');
          if (list.length > 1) {
            for (let i = 1; i < list.length; i++) {
              try { list[i].remove(); } catch (e) { /* ignore */ }
            }
          }
        });
      } catch (e) { /* noop */ }
    },

    /**
     * GUIDE: Render all unrendered Turnstile containers across the page.
     * - Core & most plugin forms output a `.cf-turnstile` placeholder in PHP.
     * - We explicitly call `turnstile.render()` here and wire callbacks.
     */
    renderWidgets: function () {
      if (typeof turnstile === 'undefined') return;
      var found = $('.cf-turnstile').length;
      if (this.config.debug && window.console) {
        if (found) {
          console.log('[KitgenixTurnstile] Found ' + found + ' .cf-turnstile widgets on page');
        } else {
          console.log('[KitgenixTurnstile] No .cf-turnstile widgets found on page');
        }
      }

      $('.cf-turnstile').each((_, el) => {
        if (el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering === '1') return;
        // A "rendered" container isn't necessarily healthy: WooCommerce Blocks'
        // React tree can wipe a container's children out while leaving the
        // wrapper div itself in place — the CSS gap stays, but nothing is
        // actually rendered inside it. Detect that *conservatively*: only
        // treat it as a zombie once the container has had zero child elements
        // for a while (well past how long Turnstile normally takes to mount),
        // never immediately — checking too eagerly (or checking specifically
        // for an <iframe>, which isn't guaranteed to be a direct, queryable
        // child) wipes and restarts widgets that are still loading or already
        // solved, which repeatedly interrupts verification.
        if (el.dataset.rendered) {
          var hasContent = el.children && el.children.length > 0;
          var renderedAt = parseInt(el.dataset.kitgenixRenderedAt || '0', 10);
          var sinceRender = Date.now() - renderedAt;
          if (hasContent || !renderedAt || sinceRender < 8000) return;
        }
        $(el).find('.kitgenix-captcha-for-cloudflare-turnstile-spinner').remove();
        el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering = '1';

        // Defensive: If admin set WooCommerce Blocks to Shortcode-only,
        // do not render containers that belong to Blocks (even if present from other markup).
        try {
          var modes = (this.config && this.config.modes) || {};
          var blocksShortcodeOnly = modes.woocommerce_blocks === 'shortcode';
          var ownerAttr = el.getAttribute('data-kitgenix-captcha-for-cloudflare-turnstile-owner') || '';
          var isBlocksOwner = ownerAttr === 'woocommerce-blocks'
            || el.classList.contains('kitgenix-captcha-for-cloudflare-turnstile-wc-blocks');
          if (blocksShortcodeOnly && isBlocksOwner) {
            delete el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering;
            return; // skip rendering in Blocks when set to shortcode-only
          }
        } catch (e) { /* ignore */ }

        // Always ensure hidden input exists for this form before rendering
        // If a container requests placement at the BuddyPress Post Update button,
        // attempt to relocate it before the form submit button so it appears in the
        // expected spot rather than above the activity type box.
        try {
          var placement = el.getAttribute && el.getAttribute('data-placement');
          if (placement === 'buddypress-post-update') {
            var form = (el.closest && el.closest('form')) || document.getElementById('whats-new-form') || document.querySelector('.activity-form') || document.querySelector('.bp-activity-form');
            var moved = false;
            if (form) {
              var submitBtn = form.querySelector('button[type=submit], input[type=submit], input[type=button]');
              if (submitBtn && submitBtn.parentNode) {
                submitBtn.parentNode.insertBefore(el, submitBtn);
                moved = true;
              }
            }

            // Try to locate a BuddyPress 'Post Update' button by visible text if not found above
            if (!moved) {
              var candidates = Array.prototype.slice.call(document.querySelectorAll('button, input[type=submit], input[type=button], a.button'));
              for (var i = 0; i < candidates.length; i++) {
                try {
                  var btn = candidates[i];
                  var txt = (btn.textContent || btn.value || '').trim();
                  if (!txt) continue;
                  if (/^\s*post update\s*$/i.test(txt) || /^\s*post\s+update\s*$/i.test(txt) || (/post update/i.test(txt))) {
                    if (btn.parentNode) { btn.parentNode.insertBefore(el, btn); moved = true; break; }
                  }
                } catch (err) { /* ignore per-button errors */ }
              }
            }

            // Last-resort fallbacks: insert into common BuddyPress action containers
            if (!moved) {
              var fallback = document.querySelector('.activity-form .activity-controls, .activity-form .activity-buttons, .bp-activity .activity-actions, #whats-new-form');
              if (fallback) { try { fallback.appendChild(el); moved = true; } catch (e) {} }
            }
          }
        } catch (e) { /* ignore placement errors */ }
        this.ensureHiddenInput(el);
        // If previously hidden after success, unhide now for a fresh render
        try { el.classList.remove('kitgenix-ts-hide'); } catch (e) {}

        const params = {
          sitekey: el.getAttribute('data-sitekey'),
          theme: el.getAttribute('data-theme') || this.config.theme || 'auto',
          size: this.sizeMap[el.getAttribute('data-size')] || 'normal',
          appearance: el.getAttribute('data-appearance') || this.config.appearance || 'always',
          language: el.getAttribute('data-language') || undefined,
          callback: (token) => {
            this._clearInlineMsg(el);
            this.setResponseInput(el, token);
            this.enableSubmit(el);
            this._scheduleTokenAgeReset(el); // token age window
            // Cancel any pending reveal timer since we have a token now
            try { const t = this._getTimers(el); if (t.reveal) { clearTimeout(t.reveal); t.reveal = null; } } catch (e) {}
          },
          'expired-callback': () => {
            this.resetWidget(el, 'expired');
          },
          'error-callback': () => {
            this.resetWidget(el, 'error');
            if (el.getAttribute('data-appearance') === 'interaction-only') {
              el.classList.remove('kitgenix-ts-collapsed');
              if (this.config.disable_submit) this.disableSubmit(el);
            }
          },
          'unsupported-callback': () => {
            if (el.getAttribute('data-appearance') === 'interaction-only') {
              el.classList.remove('kitgenix-ts-collapsed');
              if (this.config.disable_submit) this.disableSubmit(el);
            }
          },
          'timeout-callback': () => {
            if (el.getAttribute('data-appearance') === 'interaction-only') {
              el.classList.remove('kitgenix-ts-collapsed');
              if (this.config.disable_submit) this.disableSubmit(el);
            }
          }
        };

        // Collapse visual gap for interaction-only until it actually renders/expands
        if (params.appearance === 'interaction-only') {
          el.classList.add('kitgenix-ts-collapsed');
        }
        const renderNow = () => {
          // Clean any stale children (defensive, in case of prior duplicate render attempts)
          KitgenixCaptchaForCloudflareTurnstile._safeRemoveWidget(el);
          try { el.innerHTML = ''; } catch (e) {}
          let renderOk = true;
          try {
            turnstile.render(el, params);
          } catch (err) {
            renderOk = false;
            if (window.console && window.console.error) {
              console.error('[KitgenixTurnstile] turnstile.render error', err);
            }
          }
          delete el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering;
          if (!renderOk) {
            // Do NOT mark as rendered: a thrown render() never mounted anything, so the
            // zombie-detector in this function (the `el.dataset.rendered` check above) must
            // keep treating this container as unrendered, or it will wait up to 8s before
            // trying again — during which the container looks "there" in the HTML but stays
            // permanently empty, which is exactly the reported "widget not rendering" symptom.
            return;
          }
          el.dataset.rendered = 'true';
          el.dataset.kitgenixRenderedAt = String(Date.now());
          try { el.setAttribute('data-rendered', 'true'); } catch (e) {}

          if (params.appearance === 'interaction-only') {
            this._scheduleRevealIfNoToken(el);
          }
        };

        // For WooCommerce Blocks, containers can live outside a traditional <form>
        // or be temporarily hidden by block rendering. Render immediately to avoid
        // missing the visibility window, else fall back to visibility guard.
        const owner = el.getAttribute('data-kitgenix-captcha-for-cloudflare-turnstile-owner') || '';
        if (owner === 'woocommerce-blocks') {
          // Always eager: Blocks Checkout's "Checkout Actions" area is already
          // the form's submit step, never meaningfully below the fold.
          renderNow();
        } else {
          const renderWhenVisible = () => {
            const style = window.getComputedStyle(el);
            const visible = style.display !== 'none' && style.visibility !== 'hidden' && el.offsetParent !== null;
            if (!visible) { setTimeout(renderWhenVisible, 120); return; }
            this._whenNearViewport(el, renderNow);
          };
          renderWhenVisible();
        }

        // If admin enabled "Disable submit until solved", enforce that up-front
        if (this.config.disable_submit && (params.appearance !== 'interaction-only')) {
          this.disableSubmit(el);
        }

        // Start idle freshness timer and bump it on user activity
        this._scheduleIdleReset(el);
        const bump = () => this._scheduleIdleReset(el);
        el.addEventListener('mousemove', bump);
        el.addEventListener('keydown', bump);
        el.addEventListener('touchstart', bump, { passive: true });
      });

      // GUIDE: Contact Form 7 – ensure submit is re-enabled after CF7 finalizes
      if (typeof wpcf7 !== 'undefined') {
        document.querySelectorAll('.wpcf7 form').forEach(function(form) {
          form.addEventListener('wpcf7submit', function() {
            form.querySelectorAll('button[type=submit], input[type=submit]').forEach(function(btn) {
              btn.disabled = false;
              btn.classList.remove('kitgenix-captcha-for-cloudflare-turnstile-disabled');
            });
          });
        });
      }
    },

    // Properly unregister a widget from Cloudflare's internal registry before
    // clearing/reusing its container. Just wiping the container's innerHTML
    // (without calling turnstile.remove() first) leaves a stale widget ID
    // behind; Cloudflare then logs "Cannot find Widget ..." and, after a few
    // such cycles, can stop mounting a fresh widget into that container at
    // all — the exact "renders once then silently stays blank" symptom.
    // Safe to call even when no widget is registered (no-op, swallowed).
    _safeRemoveWidget(el) {
      try {
        if (typeof turnstile !== 'undefined' && typeof turnstile.remove === 'function') {
          turnstile.remove(el);
        }
      } catch (e) { /* ignore: nothing registered for this container yet */ }
    },

    // Reset a widget, clear token, disable submit, and show a small inline message
    // (no message when reason is 'silent').
    resetWidget(el, reason) {
      if (this._isRiskSkipped(el)) return; // trusted visitor: no widget to reset
      try {
        if (typeof turnstile !== 'undefined' && el.dataset.rendered) {
          turnstile.reset(el);
        }
      } catch (e) { if (window.console) console.error(e); }
      this._clearTimers(el);
      this.setResponseInput(el, '');
      // Disable submit if:
      // - disable_submit is on AND
      //   - not interaction-only OR
      //   - interaction-only but UI is visible (container uncollapsed)
      var isInteractionOnly = (el.getAttribute('data-appearance') === 'interaction-only');
      var uiVisible = !el.classList.contains('kitgenix-ts-collapsed');
      if (this.config.disable_submit && (!isInteractionOnly || (isInteractionOnly && uiVisible))) {
        this.disableSubmit(el);
      }

      if (reason !== 'silent') {
        const messages = (this.config && this.config.messages) || {};
        const msg = reason === 'error'
          ? (messages.error || 'Verification failed. Please try again.')
          : (messages.expired || this.config.replay_message || 'Verification expired. Please verify to continue.');
        this._showInlineMsg(el, msg, reason === 'error' ? 'error' : 'expired');
      }

      // After reset, restart idle timer so it won’t sit forever if the user pauses
      this._scheduleIdleReset(el);
    },

    /**
     * GUIDE: WooCommerce Blocks – fresh token after every Place Order attempt.
     * Called by the Store API fetch bridge (Script_Handler) once a checkout POST has
     * completed. Cloudflare accepts each token only once and the server has already
     * verified it, so a shopper whose card was declined (or whose checkout failed for any
     * other reason) would otherwise resend the used token and get a Turnstile error on
     * their retry. Silent: WooCommerce Blocks already shows the checkout's own error notice.
     */
    resetWooBlocksWidgets() {
      const roots = document.querySelectorAll('.wp-block-woocommerce-checkout, .wc-block-checkout, form.wc-block-checkout__form');
      const seen = new Set();
      roots.forEach((root) => {
        root.querySelectorAll('.cf-turnstile').forEach((el) => {
          if (seen.has(el)) return;
          seen.add(el);
          this.resetWidget(el, 'silent');
        });
      });
      this._lastToken = '';
    },

    /**
     * GUIDE: Elementor – render inside Elementor forms & popups (AJAX and dynamic UIs).
     */
    renderElementorWidgets: function () {
      if (typeof turnstile === 'undefined') return;
      // Ensure we don't have duplicate containers per form in popups
      try { this._dedupeElementorContainers(document); } catch (e) {}
      $('.elementor-form .cf-turnstile, .elementor-popup-modal .cf-turnstile').each((_, el) => {
        if (el.dataset.rendered || el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering === '1') return;
        $(el).find('.kitgenix-captcha-for-cloudflare-turnstile-spinner').remove();
        el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering = '1';

        // Ensure hidden input exists even before first token
        this.ensureHiddenInput(el);
        // If previously hidden after success, unhide prior to rendering
        try { el.classList.remove('kitgenix-ts-hide'); } catch (e) {}
        const params = {
          sitekey: el.getAttribute('data-sitekey'),
          theme: el.getAttribute('data-theme') || this.config.theme || 'auto',
          size: this.sizeMap[el.getAttribute('data-size')] || 'normal',
          appearance: el.getAttribute('data-appearance') || this.config.appearance || 'always',
          language: el.getAttribute('data-language') || undefined,
          callback: (token) => {
            this._clearInlineMsg(el);
            this.setResponseInput(el, token);
            this.enableSubmit(el);
            this._scheduleTokenAgeReset(el);
            // Keep collapsed; watcher will uncollapse only if visible
          },
          'expired-callback': () => { this.resetWidget(el, 'expired'); },
          'error-callback': () => { this.resetWidget(el, 'error'); if (el.getAttribute('data-appearance') === 'interaction-only') { el.classList.remove('kitgenix-ts-collapsed'); if (this.config.disable_submit) this.disableSubmit(el); } },
          'unsupported-callback': () => { if (el.getAttribute('data-appearance') === 'interaction-only') { el.classList.remove('kitgenix-ts-collapsed'); if (this.config.disable_submit) this.disableSubmit(el); } },
          'timeout-callback': () => { if (el.getAttribute('data-appearance') === 'interaction-only') { el.classList.remove('kitgenix-ts-collapsed'); if (this.config.disable_submit) this.disableSubmit(el); } }
        };
        if (params.appearance === 'interaction-only') { el.classList.add('kitgenix-ts-collapsed'); }
        const renderWhenVisible = () => {
          const style = window.getComputedStyle(el);
          const visible = style.display !== 'none' && style.visibility !== 'hidden' && el.offsetParent !== null;
          if (!visible) { setTimeout(renderWhenVisible, 120); return; }

          this._whenNearViewport(el, () => {
          KitgenixCaptchaForCloudflareTurnstile._safeRemoveWidget(el);
          try { el.innerHTML = ''; } catch (e) {}
          turnstile.render(el, params);
          el.dataset.rendered = 'true';
          try { el.setAttribute('data-rendered', 'true'); } catch (e) {}
          if (this.config.disable_submit && (params.appearance !== 'interaction-only')) this.disableSubmit(el);
          this._scheduleIdleReset(el);
          delete el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering;

          if (params.appearance === 'interaction-only') {
            // Do not auto-uncollapse on size changes; only reveal explicitly on need
            KitgenixCaptchaForCloudflareTurnstile._scheduleRevealIfNoToken(el);
          }
          });
        };
        renderWhenVisible();
      });
    },

    /**
     * GUIDE: Gravity Forms – render on `.gform_wrapper` markup and refresh after GF re-renders.
     */
    renderGravityFormsWidgets: function () {
      if (typeof turnstile === 'undefined') return;
      $('.gform_wrapper .cf-turnstile').each((_, el) => {
        if (el.dataset.rendered || el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering === '1') return;
        $(el).find('.kitgenix-captcha-for-cloudflare-turnstile-spinner').remove();
        el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering = '1';
        const params = {
          sitekey: el.getAttribute('data-sitekey'),
          theme: el.getAttribute('data-theme') || this.config.theme || 'auto',
          size: this.sizeMap[el.getAttribute('data-size')] || 'normal',
          appearance: el.getAttribute('data-appearance') || this.config.appearance || 'always',
          language: el.getAttribute('data-language') || undefined,
          callback: (token) => {
            this._clearInlineMsg(el);
            this.setResponseInput(el, token);
            this.enableSubmit(el);
            this._scheduleTokenAgeReset(el);
            // Keep collapsed; watcher handles visibility
          },
          'expired-callback': () => { this.resetWidget(el, 'expired'); },
          'error-callback': () => { this.resetWidget(el, 'error'); if (el.getAttribute('data-appearance') === 'interaction-only') { el.classList.remove('kitgenix-ts-collapsed'); if (this.config.disable_submit) this.disableSubmit(el); } },
          'unsupported-callback': () => { if (el.getAttribute('data-appearance') === 'interaction-only') { el.classList.remove('kitgenix-ts-collapsed'); if (this.config.disable_submit) this.disableSubmit(el); } },
          'timeout-callback': () => { if (el.getAttribute('data-appearance') === 'interaction-only') { el.classList.remove('kitgenix-ts-collapsed'); if (this.config.disable_submit) this.disableSubmit(el); } }
        };
        if (params.appearance === 'interaction-only') { el.classList.add('kitgenix-ts-collapsed'); }
        const renderWhenVisibleF = () => {
          const style = window.getComputedStyle(el);
          const visible = style.display !== 'none' && style.visibility !== 'hidden' && el.offsetParent !== null;
          if (!visible) { setTimeout(renderWhenVisibleF, 120); return; }

          this._whenNearViewport(el, () => {
          KitgenixCaptchaForCloudflareTurnstile._safeRemoveWidget(el);
          try { el.innerHTML = ''; } catch (e) {}
          turnstile.render(el, params);
          el.dataset.rendered = 'true';
          if (this.config.disable_submit && (params.appearance !== 'interaction-only')) this.disableSubmit(el);
          this._scheduleIdleReset(el);
          delete el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering;

          if (params.appearance === 'interaction-only') {
            // Do not auto-uncollapse on size changes; only reveal explicitly on need
            KitgenixCaptchaForCloudflareTurnstile._scheduleRevealIfNoToken(el);
          }
          });
        };
        renderWhenVisibleF();
      });
    },

    /**
     * GUIDE: Formidable Forms – render near `.frm_form_fields`.
     */
    renderFormidableFormsWidgets: function () {
      if (typeof turnstile === 'undefined') return;
      $('.frm_form_fields .cf-turnstile').each((_, el) => {
        if (el.dataset.rendered || el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering === '1') return;
        $(el).find('.kitgenix-captcha-for-cloudflare-turnstile-spinner').remove();
        el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering = '1';
        const params = {
          sitekey: el.getAttribute('data-sitekey'),
          theme: el.getAttribute('data-theme') || this.config.theme || 'auto',
          size: this.sizeMap[el.getAttribute('data-size')] || 'normal',
          appearance: el.getAttribute('data-appearance') || this.config.appearance || 'always',
          language: el.getAttribute('data-language') || undefined,
          callback: (token) => {
            this._clearInlineMsg(el);
            this.setResponseInput(el, token);
            this.enableSubmit(el);
            this._scheduleTokenAgeReset(el);
            // Keep collapsed; watcher handles visibility
          },
          'expired-callback': () => { this.resetWidget(el, 'expired'); },
          'error-callback': () => { this.resetWidget(el, 'error'); if (el.getAttribute('data-appearance') === 'interaction-only') { el.classList.remove('kitgenix-ts-collapsed'); } },
          'unsupported-callback': () => { if (el.getAttribute('data-appearance') === 'interaction-only') { el.classList.remove('kitgenix-ts-collapsed'); } },
          'timeout-callback': () => { if (el.getAttribute('data-appearance') === 'interaction-only') { el.classList.remove('kitgenix-ts-collapsed'); } }
        };
        if (params.appearance === 'interaction-only') { el.classList.add('kitgenix-ts-collapsed'); }
        const renderWhenVisibleJ = () => {
          const style = window.getComputedStyle(el);
          const visible = style.display !== 'none' && style.visibility !== 'hidden' && el.offsetParent !== null;
          if (!visible) { setTimeout(renderWhenVisibleJ, 120); return; }

          this._whenNearViewport(el, () => {
          KitgenixCaptchaForCloudflareTurnstile._safeRemoveWidget(el);
          try { el.innerHTML = ''; } catch (e) {}
          turnstile.render(el, params);
          el.dataset.rendered = 'true';
          if (this.config.disable_submit && (params.appearance !== 'interaction-only')) this.disableSubmit(el);
          this._scheduleIdleReset(el);
          delete el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering;

          if (params.appearance === 'interaction-only') {
            // Do not auto-uncollapse on size changes; only reveal explicitly on need
            KitgenixCaptchaForCloudflareTurnstile._scheduleRevealIfNoToken(el);
          }
          });
        };
        renderWhenVisibleJ();
      });
    },

    /**
     * GUIDE: Forminator – render inside `.forminator-custom-form`.
     */
    renderForminatorWidgets: function () {
      if (typeof turnstile === 'undefined') return;
      $('.forminator-custom-form .cf-turnstile, .forminator-ui .cf-turnstile, form[id*="forminator_form"] .cf-turnstile').each((_, el) => {
        if (el.dataset.rendered || el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering === '1') return;
        $(el).find('.kitgenix-captcha-for-cloudflare-turnstile-spinner').remove();
        el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering = '1';
        
        // FIXED: Ensure hidden input exists before rendering
        this.ensureHiddenInput(el);
        
        const params = {
          sitekey: el.getAttribute('data-sitekey'),
          theme: el.getAttribute('data-theme') || this.config.theme || 'auto',
          size: this.sizeMap[el.getAttribute('data-size')] || 'normal',
          appearance: el.getAttribute('data-appearance') || this.config.appearance || 'always',
          language: el.getAttribute('data-language') || undefined,
          callback: (token) => {
            this._clearInlineMsg(el);
            this.setResponseInput(el, token);
            this.enableSubmit(el);
            this._scheduleTokenAgeReset(el);
          },
          'expired-callback': () => { this.resetWidget(el, 'expired'); },
          'error-callback': () => { this.resetWidget(el, 'error'); if (el.getAttribute('data-appearance') === 'interaction-only') { el.classList.remove('kitgenix-ts-collapsed'); if (this.config.disable_submit) this.disableSubmit(el); } },
          'unsupported-callback': () => { if (el.getAttribute('data-appearance') === 'interaction-only') { el.classList.remove('kitgenix-ts-collapsed'); if (this.config.disable_submit) this.disableSubmit(el); } },
          'timeout-callback': () => { if (el.getAttribute('data-appearance') === 'interaction-only') { el.classList.remove('kitgenix-ts-collapsed'); if (this.config.disable_submit) this.disableSubmit(el); } }
        };
        
        if (params.appearance === 'interaction-only') { el.classList.add('kitgenix-ts-collapsed'); }
        
        const renderWhenVisible = () => {
          const style = window.getComputedStyle(el);
          const visible = style.display !== 'none' && style.visibility !== 'hidden' && el.offsetParent !== null;
          if (!visible) { setTimeout(renderWhenVisible, 120); return; }

          this._whenNearViewport(el, () => {
          KitgenixCaptchaForCloudflareTurnstile._safeRemoveWidget(el);
          try { el.innerHTML = ''; } catch (e) {}
          try {
            turnstile.render(el, params);
          } catch (err) {
            if (window.console && window.console.error) {
              console.error('[KitgenixTurnstile] Forminator render error', err);
            }
          }
          el.dataset.rendered = 'true';
          try { el.setAttribute('data-rendered', 'true'); } catch (e) {}

          if (this.config.disable_submit && (params.appearance !== 'interaction-only')) this.disableSubmit(el);
          this._scheduleIdleReset(el);
          delete el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering;

          if (params.appearance === 'interaction-only') {
            KitgenixCaptchaForCloudflareTurnstile._scheduleRevealIfNoToken(el);
          }
          });
        };
        renderWhenVisible();
      });
    },

    /**
     * GUIDE: Jetpack Forms – render inside `.contact-form`.
     */
    renderJetpackFormsWidgets: function () {
      if (typeof turnstile === 'undefined') return;
      $('.contact-form .cf-turnstile').each((_, el) => {
        if (el.dataset.rendered || el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering === '1') return;
        $(el).find('.kitgenix-captcha-for-cloudflare-turnstile-spinner').remove();
        el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering = '1';
        const params = {
          sitekey: el.getAttribute('data-sitekey'),
          theme: el.getAttribute('data-theme') || this.config.theme || 'auto',
          size: this.sizeMap[el.getAttribute('data-size')] || 'normal',
          appearance: el.getAttribute('data-appearance') || this.config.appearance || 'always',
          language: el.getAttribute('data-language') || undefined,
          callback: (token) => {
            this._clearInlineMsg(el);
            this.setResponseInput(el, token);
            this.enableSubmit(el);
            this._scheduleTokenAgeReset(el);
          },
          'expired-callback': () => { this.resetWidget(el, 'expired'); },
          'error-callback': () => { this.resetWidget(el, 'error'); if (el.getAttribute('data-appearance') === 'interaction-only') { el.classList.remove('kitgenix-ts-collapsed'); if (this.config.disable_submit) this.disableSubmit(el); } },
          'unsupported-callback': () => { if (el.getAttribute('data-appearance') === 'interaction-only') { el.classList.remove('kitgenix-ts-collapsed'); if (this.config.disable_submit) this.disableSubmit(el); } },
          'timeout-callback': () => { if (el.getAttribute('data-appearance') === 'interaction-only') { el.classList.remove('kitgenix-ts-collapsed'); if (this.config.disable_submit) this.disableSubmit(el); } }
        };
        if (params.appearance === 'interaction-only') { el.classList.add('kitgenix-ts-collapsed'); }
        const renderWhenVisible = () => {
          const style = window.getComputedStyle(el);
          const visible = style.display !== 'none' && style.visibility !== 'hidden' && el.offsetParent !== null;
          if (!visible) { setTimeout(renderWhenVisible, 120); return; }

          this._whenNearViewport(el, () => {
          KitgenixCaptchaForCloudflareTurnstile._safeRemoveWidget(el);
          try { el.innerHTML = ''; } catch (e) {}
          turnstile.render(el, params);
          el.dataset.rendered = 'true';
          if (this.config.disable_submit && (params.appearance !== 'interaction-only')) this.disableSubmit(el);
          this._scheduleIdleReset(el);
          delete el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering;

          if (params.appearance === 'interaction-only') {
            try {
              const ro = new ResizeObserver(() => {
                if (el.classList.contains('kitgenix-ts-collapsed') && el.offsetHeight > 0) {
                  el.classList.remove('kitgenix-ts-collapsed');
                  ro.disconnect();
                }
              });
              ro.observe(el);
            } catch (e) {}
            KitgenixCaptchaForCloudflareTurnstile._scheduleRevealIfNoToken(el);
          }
          });
        };
        renderWhenVisible();
      });
    },

    // Kadence – defined only when Kadence Forms likely present
    renderKadenceFormsWidgets: null,

    /**
     * GUIDE: Boot the system
     * - If Turnstile API isn't ready yet, show a spinner and retry a few times.
     * - Once ready, render all widgets on the page.
     */
    init: function retry(attempt = 0) {
      // Wait (briefly) for the adaptive-risk decision before mounting anything.
      if (this._riskState === 'idle') this._loadRisk();
      if (this._riskState === 'pending' && (Date.now() - this._riskStarted) < parseInt((this.config.risk && this.config.risk.timeout_ms) || 2000, 10) + 200) {
        return setTimeout(() => {
          try { KitgenixCaptchaForCloudflareTurnstile.init(attempt); } catch (e) { if (window.console) console.error(e); }
        }, 80);
      }
      if (typeof turnstile === 'undefined') {
        if (attempt >= this.retryLimit) {
          if (window.console && window.console.error) {
            console.error('Cloudflare Turnstile failed to load after ' + this.retryLimit + ' attempts.');
          }
          return;
        }
        $('.cf-turnstile').each(function () {
          var $c = $(this);
          // Do not inject a visible spinner for interaction-only placeholders; keep them collapsed/empty.
          var isInteractionOnly = ($c.attr('data-appearance') === 'interaction-only');
          if (isInteractionOnly) { return; }
          if (!$c.find('.kitgenix-captcha-for-cloudflare-turnstile-spinner').length) {
            $c.html('<div class="kitgenix-captcha-for-cloudflare-turnstile-spinner" aria-label="Loading Turnstile..." role="status"></div>');
          }
        });
        return setTimeout(() => {
          try { KitgenixCaptchaForCloudflareTurnstile.init(attempt + 1); } catch (e) { if (window.console) console.error(e); }
        }, 300);
      }
      this._patchTurnstile();
      this._applyRiskToDom(document);
      this.renderWidgets();
    },

    // Keep the hidden input up to date and remember last token globally.
    setResponseInput: function (el, token) {
      const $form = $(el).closest('form');
      let $input = $form.find('input[name="cf-turnstile-response"]');
      if (!$input.length) {
        $input = $('<input type="hidden" name="cf-turnstile-response" />').appendTo($form);
      }
      let $mailpoetInput = $form.find('input[name="data[cf-turnstile-response]"]');
      if (($form.hasClass('mailpoet_form') || $mailpoetInput.length) && !$mailpoetInput.length) {
        $mailpoetInput = $('<input type="hidden" name="data[cf-turnstile-response]" />').appendTo($form);
      }
      token = token || '';
      $input.val(token);
      if ($mailpoetInput && $mailpoetInput.length) {
        $mailpoetInput.val(token);
      }
      this._lastToken = token;
    },

    disableSubmit: function (el) {
      if (this._isRiskSkipped(el)) return; // trusted visitor: nothing to solve
      const $form = $(el).closest('form');
      $form.find('button[type=submit], input[type=submit]').prop('disabled', true).addClass('kitgenix-captcha-for-cloudflare-turnstile-disabled');
    },

    enableSubmit: function (el) {
      const $form = $(el).closest('form');
      $form.find('button[type=submit], input[type=submit]').prop('disabled', false).removeClass('kitgenix-captcha-for-cloudflare-turnstile-disabled');
    },

    /**
     * GUIDE: Watch the DOM for newly added `.cf-turnstile` containers (AJAX UIs, popups, etc.)
     * and render them shortly after they're inserted.
     */
    observeDOM: function () {
      if (this.observer) return;
      let debounceTimer = null;
      this.observer = new MutationObserver((mutations) => {
        let needsInit = false;
        mutations.forEach(function (mutation) {
          mutation.addedNodes && $(mutation.addedNodes).find('.cf-turnstile').length && (needsInit = true);
        });
        if (needsInit) {
          clearTimeout(debounceTimer);
          debounceTimer = setTimeout(() => {
            try { KitgenixCaptchaForCloudflareTurnstile.init(); } catch (e) { if (window.console) console.error(e); }
          }, 100);
        }
      });
      this.observer.observe(document.body, { childList: true, subtree: true });
    },

    /**
     * GUIDE: Elementor-specific integrations (attach token to AJAX body, reset on errors, support dynamic popups).
     */
    elementorIntegration: function () {
      // FIXED: Listen on document level with proper event delegation for Elementor forms
      $(document).on('submit_success', '.elementor-form', function(e) {
        // Form submitted successfully, reset for next submission
        const $form = $(this);
        setTimeout(function() {
          $form.find('.cf-turnstile').each(function () {
            try {
              if (typeof turnstile !== 'undefined' && this.dataset.rendered) {
                turnstile.reset(this);
              }
            } catch (err) {}
          });
        }, 100);
      });

      $(document).on('elementor-pro/forms/ajax:beforeSend', (e, jqXHR, data) => {
        // e.target might be the form or an element within it
        let $form = $(e.target);
        if (!$form.hasClass('elementor-form')) {
          $form = $form.closest('.elementor-form');
        }
        if (!$form.length) {
          $form = $(e.target).closest('form');
        }
        
        const token = $form.find('input[name="cf-turnstile-response"]').val() || '';
        const nonce = $form.find('input[name="kitgenix_captcha_for_cloudflare_turnstile_nonce"]').val() || '';
        
        // FIXED: Attach both token and nonce to Elementor AJAX data
        // Elementor might use different data structures, handle both
        if (!data.data) {
          data.data = {};
        }
        if (token) {
          data.data['cf-turnstile-response'] = token;
        }
        if (nonce) {
          data.data['kitgenix_captcha_for_cloudflare_turnstile_nonce'] = nonce;
        }
        
        // Also add to form_data if that's what Elementor uses
        if (data.form_data) {
          if (token) {
            data.form_data += '&cf-turnstile-response=' + encodeURIComponent(token);
          }
          if (nonce) {
            data.form_data += '&kitgenix_captcha_for_cloudflare_turnstile_nonce=' + encodeURIComponent(nonce);
          }
        }
        
        // If no token yet and interaction-only mode, surface UI
        if (!token) {
          const $inter = $form.find('.cf-turnstile[data-appearance="interaction-only"]');
          if ($inter.length) {
            const el = $inter.get(0);
            if (el.classList.contains('kitgenix-ts-collapsed')) {
              el.classList.remove('kitgenix-ts-collapsed');
            }
            if (KitgenixCaptchaForCloudflareTurnstile.config.disable_submit) {
              KitgenixCaptchaForCloudflareTurnstile.disableSubmit(el);
            }
            try { if (typeof turnstile !== 'undefined') turnstile.reset(el); } catch (err) {}
            // Rely on Cloudflare's own UI; do not show our inline prompt here.
            try { if (jqXHR && jqXHR.abort) jqXHR.abort(); } catch (err) {}
            return false;
          }
        }
      });

      // On common error events, reset with inline message
      $(document).on('elementor-pro/forms/submit/error elementor-pro/forms/ajax:error', function (e) {
        const $form = $(e.target).closest('form');
        $form.find('.cf-turnstile').each(function () {
          KitgenixCaptchaForCloudflareTurnstile.resetWidget(this, 'error');
        });
      });

      $(document).on('elementor-pro/forms/new elementor/forms/new', function () {
        setTimeout(() => KitgenixCaptchaForCloudflareTurnstile.renderElementorWidgets(), 100);
      });
      $(window).on('elementor/popup/show', function (_e, id) {
        const reRenderInPopup = () => {
          try {
            const popup = document.querySelector('.elementor-popup-modal[data-id="' + id + '"]') || document.querySelector('.elementor-popup-modal:last-of-type');
            // Dedupe any extra containers before we render
            try { KitgenixCaptchaForCloudflareTurnstile._dedupeElementorContainers(popup || document); } catch (e) {}
            const list = popup ? popup.querySelectorAll('.cf-turnstile') : document.querySelectorAll('.elementor-popup-modal .cf-turnstile');
            list.forEach(function (el) {
              const already = !!el.dataset.rendered;
              const iframe = el.querySelector('iframe');
              const visible = iframe && iframe.offsetHeight > 0 && iframe.offsetWidth > 0;
              // Always clear a stale "rendering" flag so the renderer can retry
              if (el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering === '1') { try { delete el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering; } catch (e) {} }
              if (!already) {
                // Fresh pass, ensure hidden input exists pre-render
                try { KitgenixCaptchaForCloudflareTurnstile.ensureHiddenInput(el); } catch (e) {}
              } else if (!visible) {
                // Was rendered while hidden; force a reset + allow re-render
                try { if (typeof turnstile !== 'undefined') turnstile.reset(el); } catch (e) {}
                try { el.removeAttribute('data-rendered'); } catch (e) {}
                try { delete el.dataset.rendered; } catch (e) {}
              }
            });
            KitgenixCaptchaForCloudflareTurnstile.renderElementorWidgets();
          } catch (e) { if (window.console) console.error(e); }
        };
        requestAnimationFrame(() => setTimeout(reRenderInPopup, 60));
      });
      // IMPORTANT: Do NOT reset widgets on submit; doing so briefly expands the iframe
      // and our ResizeObserver may uncollapse the container, causing a layout bump
      // during AJAX send. Resets are handled after success or on error elsewhere.
    },
    
    /**
     * GUIDE: WooCommerce Blocks Checkout – self-healing container.
     * ---------------------------------------------------------
     * The Blocks Checkout "Checkout Actions" area is a client-rendered React tree.
     * Our PHP `render_block` filter injects a `.cf-turnstile` container into the very
     * first HTML response, but on some loads WooCommerce Blocks re-renders that same
     * area right after mount (e.g. once cart/checkout data resolves) and, because our
     * container isn't part of its component tree, that re-render wipes it out before
     * Turnstile ever gets a chance to mount into it — the widget silently never
     * appears and checkout blocks on the missing token. A reload "fixes" it only when
     * that particular re-render happens not to occur that time.
     *
     * Rather than depend on that timing, rebuild the container on the client whenever
     * it's missing (never injected, or wiped by a re-render) and render Turnstile into
     * it. Once present, subsequent React re-renders leave it alone (React only owns
     * nodes it created), so this heals the page without any flicker for the shopper.
     */
    wooBlocksIntegration: function () {
      const self = this;

      function findPlaceOrderAnchor(root) {
        root = root || document;
        return root.querySelector('.wc-block-components-checkout-place-order-button__text')
            || root.querySelector('.wc-block-components-checkout-place-order-button')
            || root.querySelector('.wc-block-components-checkout-place-order')
            || root.querySelector('.wc-block-components-checkout-actions')
            || root.querySelector('form.wc-block-checkout__form button[type="submit"]');
      }

      function buildContainer() {
        const wc = (self.config && self.config.wc_blocks) || {};
        const el = document.createElement('div');
        el.className = 'cf-turnstile';
        el.setAttribute('data-kitgenix-captcha-for-cloudflare-turnstile-owner', 'woocommerce-blocks');
        el.setAttribute('data-sitekey', self.config.site_key || '');
        el.setAttribute('data-theme', wc.theme || self.config.theme || 'auto');
        el.setAttribute('data-size', wc.size || self.config.size || 'normal');
        el.setAttribute('data-appearance', wc.appearance || self.config.appearance || 'always');
        if (wc.language) el.setAttribute('data-language', wc.language);
        return el;
      }

      function ensureWidget() {
        try {
          if (!self.config || !self.config.site_key) return;
          const modes = (self.config && self.config.modes) || {};
          if (modes.woocommerce_blocks === 'shortcode') return;

          const checkoutRoot = document.querySelector('.wp-block-woocommerce-checkout, .wc-block-checkout, form.wc-block-checkout__form');
          if (!checkoutRoot) return; // not on a Blocks Checkout page

          const existing = checkoutRoot.querySelector('.cf-turnstile');
          if (existing) {
            // Container survived (PHP or a prior heal), but a React re-render may
            // have wiped its contents out while leaving the empty wrapper div
            // behind — a "zombie": the gap is still there, nothing is rendered
            // inside it. Give renderWidgets() a chance to heal it; it only
            // actually re-renders once its own grace period confirms the
            // container is truly stuck empty, so calling it here on every
            // checkout re-render is safe and won't interrupt an in-flight or
            // already-solved widget. Throttled purely to avoid scanning the
            // page on every single DOM mutation during a busy checkout update.
            if (existing.dataset.KitgenixCaptchaForCloudflareTurnstileRendering !== '1') {
              const now = Date.now();
              const last = parseInt(existing.dataset.kitgenixLastHealAttempt || '0', 10);
              if (now - last > 1000) {
                existing.dataset.kitgenixLastHealAttempt = String(now);
                self.renderWidgets();
              }
            }
            return;
          }

          const anchor = findPlaceOrderAnchor(checkoutRoot);
          if (!anchor || !anchor.parentNode) return;

          anchor.parentNode.insertBefore(buildContainer(), anchor);
          self.renderWidgets();
        } catch (e) { if (window.console) console.error(e); }
      }

      // WC Blocks mounts asynchronously after DOMContentLoaded; poll briefly to catch it.
      let attempts = 0;
      (function poll() {
        ensureWidget();
        if (++attempts < 30) setTimeout(poll, 250); // ~7.5s window
      })();

      // Defensive: keep healing if a later re-render removes the container again.
      const target = document.querySelector('.wp-block-woocommerce-checkout, .wc-block-checkout, form.wc-block-checkout__form');
      if (target) {
        let debounce = null;
        new MutationObserver(function (mutations) {
          // React can rip our container straight out of the DOM (rather than
          // just emptying it). When that happens, tell Cloudflare so it drops
          // the now-detached widget from its registry instead of leaving a
          // stale ID behind for the rebuild to collide with later.
          mutations.forEach(function (mutation) {
            mutation.removedNodes && mutation.removedNodes.forEach(function (node) {
              if (!node || node.nodeType !== 1) return;
              if (node.classList && node.classList.contains('cf-turnstile')) {
                self._safeRemoveWidget(node);
              }
              if (node.querySelectorAll) {
                node.querySelectorAll('.cf-turnstile').forEach(function (child) {
                  self._safeRemoveWidget(child);
                });
              }
            });
          });
          clearTimeout(debounce);
          debounce = setTimeout(ensureWidget, 150);
        }).observe(target, { childList: true, subtree: true });
      }

      // Belt-and-braces: also subscribe directly to WooCommerce Blocks' own data stores.
      // The MutationObserver above only finds out a re-render happened after React has
      // already committed it to the DOM, then waits out its own debounce on top of that.
      // wp.data.subscribe fires on the store update that *causes* the re-render, so it
      // catches a wipe (and can rebuild/heal) a tick earlier — closing the small timing
      // gap where a very fast subsequent re-render could otherwise wipe our rebuilt
      // container again before the MutationObserver-driven heal has had a chance to run.
      try {
        if (typeof wp !== 'undefined' && wp.data && typeof wp.data.subscribe === 'function') {
          let storeDebounce = null;
          const onStoreChange = function () {
            clearTimeout(storeDebounce);
            storeDebounce = setTimeout(ensureWidget, 150);
          };
          // wp.data.subscribe(listener, storeName) just warns (does not throw) if the named
          // store isn't registered yet, so it's safe to call before Woo Blocks has mounted —
          // no need to (and no reliable public API to) check registration first.
          try { wp.data.subscribe(onStoreChange, 'wc/store/cart'); } catch (e) {}
          try { wp.data.subscribe(onStoreChange, 'wc/store/checkout'); } catch (e) {}
        }
      } catch (e) { if (window.console) console.error(e); }
    },

    // Global form guard: if Interaction Only has no token yet, surface UI immediately and block submit once.
    attachGlobalSubmitGuard: function () {
      if (this._globalSubmitGuardAttached) return;
      this._globalSubmitGuardAttached = true;
      $(document).on('submit', 'form', function (e) {
        try {
          const $form = $(this);
          if (!$form.find('.cf-turnstile').length) return;
          const token = $form.find('input[name="cf-turnstile-response"]').val() || '';
          if (token) return;
          const $inter = $form.find('.cf-turnstile[data-appearance="interaction-only"]');
          if (!$inter.length) return;
          const el = $inter.get(0);
          if (el.classList.contains('kitgenix-ts-collapsed')) {
            el.classList.remove('kitgenix-ts-collapsed');
          }
          if (KitgenixCaptchaForCloudflareTurnstile.config.disable_submit) {
            KitgenixCaptchaForCloudflareTurnstile.disableSubmit(el);
          }
          try { if (typeof turnstile !== 'undefined') turnstile.reset(el); } catch (err) {}
          // Rely on Cloudflare's own UI; do not show our inline prompt here.
          try { el.scrollIntoView({ behavior: 'smooth', block: 'center' }); } catch (err) {}
          e.preventDefault();
          // FIXED: Removed stopImmediatePropagation() to allow other form handlers to run
          return false;
        } catch (err) { /* ignore guard errors */ }
      });
    },

    /**
     * GUIDE: Fluent Forms – render and reset on their AJAX lifecycle events.
     */
    fluentFormsIntegration: function () {
      function renderFluentTurnstile() {
        // Fluent Forms can render before the Turnstile API finishes loading (especially with optimization plugins).
        // If we try to call `turnstile.render()` too early, we can leave a stuck "rendering" flag and the widget
        // will never be retried. Bail safely and let later events/observers retry.
        if (typeof turnstile === 'undefined') {
          return;
        }
        $('.fluentform-wrap .cf-turnstile, .fluentform .cf-turnstile').each(function () {
          const el = this;
          // If a previous attempt set a rendering flag but failed (e.g. API not ready), clear it so we can retry.
          if (!el.dataset.rendered && el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering === '1') {
            try { delete el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering; } catch (e) {}
          }
          if (el.dataset.rendered || el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering === '1') return;
          $(el).find('.kitgenix-captcha-for-cloudflare-turnstile-spinner').remove();
          el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering = '1';
          const params = {
            sitekey: el.getAttribute('data-sitekey'),
            theme: el.getAttribute('data-theme') || KitgenixCaptchaForCloudflareTurnstile.config.theme || 'auto',
            size: KitgenixCaptchaForCloudflareTurnstile.sizeMap[el.getAttribute('data-size')] || 'normal',
            appearance: el.getAttribute('data-appearance') || KitgenixCaptchaForCloudflareTurnstile.config.appearance || 'always',
          language: el.getAttribute('data-language') || undefined,
            callback: function (token) { 
              KitgenixCaptchaForCloudflareTurnstile._clearInlineMsg(el);
              KitgenixCaptchaForCloudflareTurnstile.setResponseInput(el, token); 
              KitgenixCaptchaForCloudflareTurnstile.enableSubmit(el);
              KitgenixCaptchaForCloudflareTurnstile._scheduleTokenAgeReset(el);
            },
            'expired-callback': function () { KitgenixCaptchaForCloudflareTurnstile.resetWidget(el, 'expired'); },
            'error-callback': function () { 
              KitgenixCaptchaForCloudflareTurnstile.resetWidget(el, 'error'); 
              if (el.getAttribute('data-appearance') === 'interaction-only') { 
                el.classList.remove('kitgenix-ts-collapsed'); 
                if (KitgenixCaptchaForCloudflareTurnstile.config.disable_submit) KitgenixCaptchaForCloudflareTurnstile.disableSubmit(el);
              }
            },
            'unsupported-callback': function () { 
              if (el.getAttribute('data-appearance') === 'interaction-only') { 
                el.classList.remove('kitgenix-ts-collapsed'); 
                if (KitgenixCaptchaForCloudflareTurnstile.config.disable_submit) KitgenixCaptchaForCloudflareTurnstile.disableSubmit(el);
              }
            },
            'timeout-callback': function () { 
              if (el.getAttribute('data-appearance') === 'interaction-only') { 
                el.classList.remove('kitgenix-ts-collapsed'); 
                if (KitgenixCaptchaForCloudflareTurnstile.config.disable_submit) KitgenixCaptchaForCloudflareTurnstile.disableSubmit(el);
              }
            }
          };
          if (params.appearance === 'interaction-only') { el.classList.add('kitgenix-ts-collapsed'); }
          KitgenixCaptchaForCloudflareTurnstile._safeRemoveWidget(el);
          try { el.innerHTML = ''; } catch (e) {}
          try {
            turnstile.render(el, params);
          } catch (err) {
            // If render fails, clear the in-flight flag so a later attempt can retry.
            try { delete el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering; } catch (e) {}
            if (window.console && window.console.error) {
              console.error('[KitgenixTurnstile] Fluent Forms turnstile.render error', err);
            }
            return;
          }
          el.dataset.rendered = 'true';
          if (KitgenixCaptchaForCloudflareTurnstile.config.disable_submit && (params.appearance !== 'interaction-only')) {
            KitgenixCaptchaForCloudflareTurnstile.disableSubmit(el);
          }
          KitgenixCaptchaForCloudflareTurnstile._scheduleIdleReset(el);
          delete el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering;
        });
      }

      $(document).ready(renderFluentTurnstile);
      $(document).on('fluentform_rendering_field_after fluentform_init_form fluentform_rendering_form_fields fluentform_after_form_render', function () {
        setTimeout(renderFluentTurnstile, 100);
      });

      // Reset on known Fluent failure
      $(document).on('fluentform_submission_failed', function (e) {
        const $form = $(e.target).closest('form');
        $form.find('.cf-turnstile').each(function () {
          KitgenixCaptchaForCloudflareTurnstile.resetWidget(this, 'error');
        });
      });

      document.querySelectorAll('.fluentform-wrap').forEach(function (wrap) {
        new MutationObserver(() => {
          setTimeout(renderFluentTurnstile, 100);
        }).observe(wrap, { childList: true, subtree: true });
      });
    }
  };

  // Kadence – keep parity, add freshness
  var kadenceEnabled = typeof Kadence_Blocks_Form !== 'undefined' || (window.KitgenixCaptchaForCloudflareTurnstileConfig && window.KitgenixCaptchaForCloudflareTurnstileConfig.enable_kadenceforms);
  if (kadenceEnabled) {
    KitgenixCaptchaForCloudflareTurnstile.renderKadenceFormsWidgets = function () {
      if (typeof turnstile === 'undefined') return;
      $('.kb-form .cf-turnstile').each(function () {
        const el = this;
        if (el.dataset.rendered || el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering === '1') return;
        $(el).find('.kitgenix-captcha-for-cloudflare-turnstile-spinner').remove();
        el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering = '1';
        const params = {
          sitekey: el.getAttribute('data-sitekey'),
          theme: el.getAttribute('data-theme') || KitgenixCaptchaForCloudflareTurnstile.config.theme || 'auto',
          size: KitgenixCaptchaForCloudflareTurnstile.sizeMap[el.getAttribute('data-size')] || 'normal',
          appearance: el.getAttribute('data-appearance') || KitgenixCaptchaForCloudflareTurnstile.config.appearance || 'always',
          language: el.getAttribute('data-language') || undefined,
          callback: function (token) { 
            KitgenixCaptchaForCloudflareTurnstile._clearInlineMsg(el);
            KitgenixCaptchaForCloudflareTurnstile.setResponseInput(el, token); 
            KitgenixCaptchaForCloudflareTurnstile.enableSubmit(el);
            KitgenixCaptchaForCloudflareTurnstile._scheduleTokenAgeReset(el);
              // Keep collapsed unless UI becomes visible via unsupported/timeout or actual size
          },
          'expired-callback': function () { KitgenixCaptchaForCloudflareTurnstile.resetWidget(el, 'expired'); },
          'error-callback': function () { 
            KitgenixCaptchaForCloudflareTurnstile.resetWidget(el, 'error'); 
            if (el.getAttribute('data-appearance') === 'interaction-only') { 
              el.classList.remove('kitgenix-ts-collapsed'); 
              if (KitgenixCaptchaForCloudflareTurnstile.config.disable_submit) KitgenixCaptchaForCloudflareTurnstile.disableSubmit(el);
            }
          },
          'unsupported-callback': function () { 
            if (el.getAttribute('data-appearance') === 'interaction-only') { 
              el.classList.remove('kitgenix-ts-collapsed'); 
              if (KitgenixCaptchaForCloudflareTurnstile.config.disable_submit) KitgenixCaptchaForCloudflareTurnstile.disableSubmit(el);
            }
          },
          'timeout-callback': function () { 
            if (el.getAttribute('data-appearance') === 'interaction-only') { 
              el.classList.remove('kitgenix-ts-collapsed'); 
              if (KitgenixCaptchaForCloudflareTurnstile.config.disable_submit) KitgenixCaptchaForCloudflareTurnstile.disableSubmit(el);
            }
          }
        };
          if (params.appearance === 'interaction-only') { el.classList.add('kitgenix-ts-collapsed'); }
          // Render without visibility guard here (Kadence blocks are typically visible), but keep logic consistent if needed
          KitgenixCaptchaForCloudflareTurnstile._safeRemoveWidget(el);
          try { el.innerHTML = ''; } catch (e) {}
          turnstile.render(el, params);
        el.dataset.rendered = 'true';
        if (KitgenixCaptchaForCloudflareTurnstile.config.disable_submit && (params.appearance !== 'interaction-only')) KitgenixCaptchaForCloudflareTurnstile.disableSubmit(el);
        KitgenixCaptchaForCloudflareTurnstile._scheduleIdleReset(el);
        delete el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering;
        if (params.appearance === 'interaction-only') {
          KitgenixCaptchaForCloudflareTurnstile._scheduleRevealIfNoToken(el);
        }
      });
    };
  }

  // Global: reset on common AJAX submit errors for popular plugins
  // GUIDE: CF7
  document.addEventListener('wpcf7invalid', handleCF7Error, true);
  document.addEventListener('wpcf7spam', handleCF7Error, true);
  document.addEventListener('wpcf7mailfailed', handleCF7Error, true);
  function handleCF7Error(e) {
    const form = e.target && e.target.closest ? e.target.closest('form') : null;
    if (!form) return;
    $(form).find('.cf-turnstile').each(function () {
      KitgenixCaptchaForCloudflareTurnstile.resetWidget(this, 'error');
    });
  }

  // GUIDE: CF7 – the form stays on the page after a successful send, and a
  // Turnstile token is single-use, so get a fresh one for the next message.
  document.addEventListener('wpcf7mailsent', function (e) {
    const form = e.target && e.target.closest ? e.target.closest('form') : null;
    if (!form) return;
    $(form).find('.cf-turnstile').each(function () {
      KitgenixCaptchaForCloudflareTurnstile.resetWidget(this, 'silent');
    });
  }, true);

  // GUIDE: wpDiscuz – comments post over AJAX and the form stays on the page,
  // so reset after every attempt (silently on success, with a hint on error).
  $(document.body).on('wpdiscuz_comment_post_success wpdiscuz_comment_post_error wpdiscuz_comment_post_failed', function (e, wcForm) {
    const reason = e.type === 'wpdiscuz_comment_post_success' ? 'silent' : 'error';
    $(wcForm).find('.cf-turnstile').each(function () {
      KitgenixCaptchaForCloudflareTurnstile.resetWidget(this, reason);
    });
  });

  // GUIDE: BuddyPress activity "Post Update" – BuddyPress posts the update to
  // admin-ajax (action=post_update) with only its own fields, so add the Turnstile
  // token and nonce to that request (validated server-side by BuddyPress::validate_activity_update),
  // then get a fresh token for the next update, since a token is single-use.
  var isBpPostUpdate = function (data) {
    return typeof data === 'string' && /(^|&)action=post_update(&|$)/.test(data);
  };
  $.ajaxPrefilter(function (options) {
    if (!isBpPostUpdate(options.data)) return;
    var el = document.querySelector('.cf-turnstile[data-placement="buddypress-post-update"]');
    if (!el) return;
    var token = '';
    try { if (typeof turnstile !== 'undefined') token = turnstile.getResponse(el) || ''; } catch (e) {}
    if (!token) {
      var scope = (el.closest && el.closest('form')) || el.parentNode || document;
      var input = scope.querySelector('input[name="cf-turnstile-response"]');
      token = input ? input.value : '';
    }
    var nonce = document.querySelector('input[name="kitgenix_captcha_for_cloudflare_turnstile_nonce"]');
    options.data += '&cf-turnstile-response=' + encodeURIComponent(token)
      + (nonce ? '&kitgenix_captcha_for_cloudflare_turnstile_nonce=' + encodeURIComponent(nonce.value) : '');
  });
  $(document).ajaxComplete(function (_e, _xhr, settings) {
    if (!settings || !isBpPostUpdate(settings.data)) return;
    document.querySelectorAll('.cf-turnstile[data-placement="buddypress-post-update"]').forEach(function (el) {
      KitgenixCaptchaForCloudflareTurnstile.resetWidget(el, 'silent');
    });
  });

  // GUIDE: BuddyPress activity replies. Each activity's reply form holds an inert
  // placeholder (BuddyPress::render_comment_widget); turn it into a widget only when the
  // member opens that form, rather than one Cloudflare iframe per activity in the stream.
  // Both template packs move a single reply form under whichever comment "Reply" was
  // clicked on, and moving an iframe reloads it, so a widget whose form has moved is
  // removed and rendered again in its new place.
  var BP_COMMENT_SLOT = '.kitgenix-captcha-for-cloudflare-turnstile-bp-comment';
  var bpCommentWidget = function (form) {
    if (!form) return null;
    return form.querySelector(BP_COMMENT_SLOT);
  };
  var activateBpComment = function (form) {
    var el = bpCommentWidget(form);
    if (!el || typeof turnstile === 'undefined') return;
    var T = KitgenixCaptchaForCloudflareTurnstile;
    var parent = form.parentNode;
    if (el.classList.contains('cf-turnstile')) {
      if (el.__kitgenixBpParent === parent) return; // already live where the form is now
      try { T._safeRemoveWidget(el); } catch (e) {}
      try { el.innerHTML = ''; } catch (e) {}
      delete el.dataset.rendered;
      delete el.dataset.kitgenixRenderedAt;
      el.removeAttribute('data-rendered');
      try { T.setResponseInput(el, ''); } catch (e) {}
    } else {
      // Show it just above the Post button.
      var submit = form.querySelector('[name="ac_form_submit"]');
      if (submit && submit.parentNode) submit.parentNode.insertBefore(el, submit);
      el.classList.add('cf-turnstile');
    }
    el.__kitgenixBpParent = parent;
    try { T.renderWidgets(); } catch (e) { if (window.console) console.error(e); }
  };
  // BuddyPress focuses the reply box once it has shown (and, if needed, moved) the form.
  $(document).on('focusin', 'form.ac-form', function () { activateBpComment(this); });

  var bpCommentFormOf = function (data) {
    if (typeof data !== 'string' || !/(^|&)action=new_activity_comment(&|$)/.test(data)) return null;
    var m = /(^|&)form_id=(\d+)(&|$)/.exec(data);
    return m ? document.getElementById('ac-form-' + m[2]) : null;
  };
  $.ajaxPrefilter(function (options) {
    var form = bpCommentFormOf(options.data);
    if (!form) return;
    var el = bpCommentWidget(form);
    var token = '';
    try { if (el && el.dataset.rendered && typeof turnstile !== 'undefined') token = turnstile.getResponse(el) || ''; } catch (e) {}
    if (!token) {
      var input = form.querySelector('input[name="cf-turnstile-response"]');
      token = input ? input.value : '';
    }
    var nonce = form.querySelector('input[name="kitgenix_captcha_for_cloudflare_turnstile_nonce"]')
      || document.querySelector('input[name="kitgenix_captcha_for_cloudflare_turnstile_nonce"]');
    options.data += '&cf-turnstile-response=' + encodeURIComponent(token)
      + (nonce ? '&kitgenix_captcha_for_cloudflare_turnstile_nonce=' + encodeURIComponent(nonce.value) : '');
  });
  // A token is single-use: get a fresh one after every reply attempt. Silent, because
  // BuddyPress shows its own error in the form.
  $(document).ajaxComplete(function (_e, _xhr, settings) {
    var form = settings && bpCommentFormOf(settings.data);
    var el = bpCommentWidget(form);
    if (el && el.dataset.rendered) {
      KitgenixCaptchaForCloudflareTurnstile.resetWidget(el, 'silent');
    }
  });

  // GUIDE: WPForms ajax error (if using AJAX)
  $(document).on('wpformsAjaxSubmitError', function(e, details){
    const $form = $(details && details.form || e.target).closest('form');
    $form.find('.cf-turnstile').each(function () {
      KitgenixCaptchaForCloudflareTurnstile.resetWidget(this, 'error');
    });
  });

  // GUIDE: Gravity Forms – after re-render (which happens on validation errors), reset & re-render
  $(document).on('gform_post_render', function () {
    setTimeout(() => { 
      try { 
        $('.gform_wrapper form').each(function(){
          $(this).find('.cf-turnstile').each(function(){
            KitgenixCaptchaForCloudflareTurnstile.resetWidget(this, 'expired');
          });
        });
        KitgenixCaptchaForCloudflareTurnstile.renderGravityFormsWidgets(); 
      } catch (e) { if (window.console) console.error(e); } 
    }, 100);
  });

  // GUIDE: Forminator – reset on error hooks
  $(document).on('forminator:form:submit:error forminator:form:submit:failed', function(e){
    const $form = $(e.target).closest('form');
    $form.find('.cf-turnstile').each(function () {
      KitgenixCaptchaForCloudflareTurnstile.resetWidget(this, 'error');
    });
  });

  // GUIDE: WooCommerce Classic Checkout – reset Turnstile after a failed checkout submission
  $(document.body).on('checkout_error', function () {
    $('.cf-turnstile[data-kitgenix-captcha-for-cloudflare-turnstile-owner="woocommerce"]').each(function () {
      KitgenixCaptchaForCloudflareTurnstile.resetWidget(this, 'error');
    });
  });

  // GUIDE: WooCommerce Classic Checkout – re-run init after checkout fragments are refreshed
  // (covers cases where WooCommerce replaces the checkout form HTML via AJAX)
  $(document.body).on('updated_checkout', function () {
    KitgenixCaptchaForCloudflareTurnstile.init();
  });

  // GUIDE: Back/forward-cache (bfcache) restore – e.g. a shopper places an order, then hits the
  // browser Back button to return to Checkout for a second order. The browser can restore that
  // page instantly from bfcache instead of re-requesting it: no PHP runs again, so every widget
  // is exactly as it was at the moment of navigating away – already solved, and (for the ones
  // that were actually submitted) already consumed server-side. Nothing else in this file
  // listens for that restore, so previously nothing ever gave those containers a fresh token;
  // the container looks "there" but never becomes usable again without a manual page refresh.
  $(window).on('pageshow', function (e) {
    var persisted = !!(e.originalEvent && e.originalEvent.persisted);
    if (!persisted) return;
    $('.cf-turnstile').each(function () {
      var el = this;
      try {
        if (typeof turnstile !== 'undefined' && el.dataset.rendered) {
          turnstile.reset(el);
          KitgenixCaptchaForCloudflareTurnstile.setResponseInput(el, '');
          return;
        }
      } catch (err) { /* fall through to a full re-render below */ }
      try { delete el.dataset.rendered; } catch (err) {}
      try { el.removeAttribute('data-rendered'); } catch (err) {}
      try { delete el.dataset.KitgenixCaptchaForCloudflareTurnstileRendering; } catch (err) {}
    });
    try { KitgenixCaptchaForCloudflareTurnstile.renderWidgets(); } catch (err) { if (window.console) console.error(err); }
  });

  // Boot
  $(document).ready(function () {
    KitgenixCaptchaForCloudflareTurnstile.init();
    KitgenixCaptchaForCloudflareTurnstile.observeDOM();
    KitgenixCaptchaForCloudflareTurnstile.elementorIntegration();
    KitgenixCaptchaForCloudflareTurnstile.wooBlocksIntegration();
    KitgenixCaptchaForCloudflareTurnstile.attachGlobalSubmitGuard();
    KitgenixCaptchaForCloudflareTurnstile.fluentFormsIntegration();
    KitgenixCaptchaForCloudflareTurnstile.renderGravityFormsWidgets();
    KitgenixCaptchaForCloudflareTurnstile.renderFormidableFormsWidgets();
    KitgenixCaptchaForCloudflareTurnstile.renderForminatorWidgets();
    KitgenixCaptchaForCloudflareTurnstile.renderJetpackFormsWidgets();
    if (KitgenixCaptchaForCloudflareTurnstile.renderKadenceFormsWidgets) KitgenixCaptchaForCloudflareTurnstile.renderKadenceFormsWidgets();
    
    // FIXED: Ensure Forminator widgets render after a short delay for AJAX-loaded forms
    setTimeout(() => {
      try { KitgenixCaptchaForCloudflareTurnstile.renderForminatorWidgets(); } catch (e) { if (window.console) console.error(e); }
    }, 500);

    // GUIDE: WordPress core forms (login/register/lostpassword/comment) – if a widget exists, ensure render pass
    ['login', 'register', 'lostpassword', 'comment'].forEach(function (context) {
      const el = document.getElementById('cf-turnstile-' + context);
      if (el && typeof turnstile !== 'undefined') {
        try { KitgenixCaptchaForCloudflareTurnstile.renderWidgets(); } catch (e) { if (window.console) console.error(e); }
      }
    });

    // Elementor can render slightly after ready; nudge once more
    setTimeout(() => {
      try { KitgenixCaptchaForCloudflareTurnstile.renderElementorWidgets(); } catch (e) { if (window.console) console.error(e); }
    }, 100);
  });

  // Collapse gaps after successful Elementor AJAX submit to avoid empty space
  // Detection via generic ajaxSuccess to avoid brittle event name coupling
  $(document).ajaxSuccess(function (_e, _xhr, settings) {
    try {
      var data = settings && settings.data ? String(settings.data) : '';
      if (data.indexOf('action=elementor_pro_forms_send_form') !== -1) {
        // Re-collapse interaction-only containers in all Elementor forms
        jQuery('.elementor-form .cf-turnstile[data-appearance="interaction-only"]').each(function () {
          this.classList.add('kitgenix-ts-collapsed');
        });
      }
    } catch (err) { /* ignore */ }
  });

  // Additional Elementor hooks for popups/dynamic forms
  $(window).on('elementor/frontend/init', function () {
    setTimeout(() => { try { KitgenixCaptchaForCloudflareTurnstile.renderElementorWidgets(); } catch (e) { if (window.console) console.error(e); } }, 100);
  });

  // Render when external scripts announce new containers
  // FIXED: Listen for both event name variants
  try {
    document.addEventListener('KitgenixCaptchaForCloudflareTurnstile:turnstile-containers-added', function () {
      try { KitgenixCaptchaForCloudflareTurnstile.init(); } catch (e) { if (window.console) console.error(e); }
    });
    document.addEventListener('kitgenixcaptchaforcloudflareturnstile:turnstile-containers-added', function () {
      try { KitgenixCaptchaForCloudflareTurnstile.init(); } catch (e) { if (window.console) console.error(e); }
    });
  } catch (e) {}
  // Note: popup/form events are handled inside elementorIntegration() to avoid duplicate bindings
  $(document).on('gform_post_render', function () {
    setTimeout(() => { try { KitgenixCaptchaForCloudflareTurnstile.renderGravityFormsWidgets(); } catch (e) { if (window.console) console.error(e); } }, 100);
  });
  $(document).on('frmFormComplete frmAfterFormRendered', function () {
    setTimeout(() => { try { KitgenixCaptchaForCloudflareTurnstile.renderFormidableFormsWidgets(); } catch (e) { if (window.console) console.error(e); } }, 100);
  });
  $(document).on('forminator:form:rendered forminator:form:ajax:rendered', function() {
    setTimeout(function() {
      if (typeof KitgenixCaptchaForCloudflareTurnstile !== 'undefined' && KitgenixCaptchaForCloudflareTurnstile.renderForminatorWidgets) {
        KitgenixCaptchaForCloudflareTurnstile.renderForminatorWidgets();
      }
    }, 100);
  });
  $(document).on('kb-form-rendered', function () {
    if (KitgenixCaptchaForCloudflareTurnstile.renderKadenceFormsWidgets) {
      setTimeout(() => { try { KitgenixCaptchaForCloudflareTurnstile.renderKadenceFormsWidgets(); } catch (e) { if (window.console) console.error(e); } }, 100);
    }
  });

  // EXPOSE THE MODULE GLOBALLY (GUIDE: used by Woo Blocks fetch bridge)
  window.KitgenixCaptchaForCloudflareTurnstile = KitgenixCaptchaForCloudflareTurnstile;

// SAFETY: Fallback checker – ensure we render widgets if order-of-load caused us to miss the
// Cloudflare API onload or other race conditions. This will try for ~15 seconds and then stop.
// Fallback removed: rely on API onload and `init()` retry loop for robustness.

})(jQuery);