/**
 * Kitgenix CAPTCHA for Cloudflare Turnstile – two-factor authentication & passkeys.
 *
 * Modes (window.KitgenixTurnstile2FA.mode):
 *  - profile      Profile screen: authenticator app setup, backup codes, passkey add/remove.
 *  - second-step  wp-login.php?action=kitgenix_2fa: finish sign-in with a passkey.
 *  - login        wp-login.php: "Sign in with a passkey" (passwordless).
 */
(function () {
  'use strict';

  var cfg = window.KitgenixTurnstile2FA || {};
  var t = cfg.i18n || {};

  function b64urlToBuf(s) {
    s = String(s).replace(/-/g, '+').replace(/_/g, '/');
    while (s.length % 4) s += '=';
    var bin = atob(s);
    var buf = new Uint8Array(bin.length);
    for (var i = 0; i < bin.length; i++) buf[i] = bin.charCodeAt(i);
    return buf.buffer;
  }

  function bufToB64url(buf) {
    var bytes = new Uint8Array(buf);
    var bin = '';
    for (var i = 0; i < bytes.length; i++) bin += String.fromCharCode(bytes[i]);
    return btoa(bin).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  }

  function supported() {
    return !!(window.PublicKeyCredential && navigator.credentials && navigator.credentials.get);
  }

  function setMsg(el, text) {
    if (el) el.textContent = text || '';
  }

  function post(action, data) {
    var body = new URLSearchParams();
    body.append('action', action);
    Object.keys(data || {}).forEach(function (k) { body.append(k, data[k]); });
    return fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body })
      .then(function (r) { return r.json(); });
  }

  function hiddenForm(action, fields) {
    var form = document.createElement('form');
    form.method = 'post';
    form.action = action;
    form.style.display = 'none';
    Object.keys(fields).forEach(function (k) {
      var input = document.createElement('input');
      input.type = 'hidden';
      input.name = k;
      input.value = fields[k];
      form.appendChild(input);
    });
    document.body.appendChild(form);
    return form;
  }

  function assertionFields(cred) {
    return {
      kitgenix_pk_id: bufToB64url(cred.rawId),
      kitgenix_pk_client: bufToB64url(cred.response.clientDataJSON),
      kitgenix_pk_auth: bufToB64url(cred.response.authenticatorData),
      kitgenix_pk_sig: bufToB64url(cred.response.signature),
      kitgenix_pk_handle: cred.response.userHandle ? bufToB64url(cred.response.userHandle) : ''
    };
  }

  /* ---------------- second step ---------------- */
  function initSecondStep() {
    var btn = document.getElementById('kitgenix-2fa-passkey');
    var msg = document.getElementById('kitgenix-2fa-passkey-msg');
    var form = document.getElementById('kitgenix-2fa-form');
    if (!btn || !form) return;
    if (!supported()) { btn.disabled = true; setMsg(msg, t.unsupported); return; }
    btn.addEventListener('click', function () {
      setMsg(msg, t.working);
      navigator.credentials.get({
        publicKey: {
          challenge: b64urlToBuf(cfg.challenge),
          rpId: cfg.rpId,
          timeout: 60000,
          userVerification: 'preferred',
          allowCredentials: (cfg.allow || []).map(function (c) { return { id: b64urlToBuf(c.id), type: 'public-key' }; })
        }
      }).then(function (cred) {
        var f = assertionFields(cred);
        Object.keys(f).forEach(function (k) {
          var input = document.createElement('input');
          input.type = 'hidden';
          input.name = k;
          input.value = f[k];
          form.appendChild(input);
        });
        var code = document.getElementById('kitgenix_2fa_code');
        if (code) code.value = '';
        form.submit();
      }).catch(function () { setMsg(msg, t.cancelled); });
    });
  }

  /* ---------------- passwordless login ---------------- */
  function initLogin() {
    var btn = document.getElementById('kitgenix-passkey-login');
    var msg = document.getElementById('kitgenix-passkey-login-msg');
    if (!btn) return;
    if (!supported()) { btn.parentNode.style.display = 'none'; return; }
    btn.addEventListener('click', function () {
      setMsg(msg, t.working);
      post('kitgenix_ts_passkey_login_options', {}).then(function (res) {
        if (!res || !res.success) throw new Error('options');
        var pk = res.data.publicKey;
        return navigator.credentials.get({
          publicKey: {
            challenge: b64urlToBuf(pk.challenge),
            rpId: pk.rpId,
            timeout: pk.timeout,
            userVerification: 'required',
            allowCredentials: []
          }
        }).then(function (cred) {
          var loginForm = document.getElementById('loginform');
          var fields = assertionFields(cred);
          fields.kitgenix_pk_state = res.data.state;
          var redirect = loginForm ? loginForm.querySelector('input[name="redirect_to"]') : null;
          var remember = loginForm ? loginForm.querySelector('input[name="rememberme"]') : null;
          if (redirect) fields.redirect_to = redirect.value;
          if (remember && remember.checked) fields.rememberme = 'forever';
          hiddenForm(cfg.loginUrl, fields).submit();
        });
      }).catch(function () { setMsg(msg, t.cancelled); });
    });
  }

  /* ---------------- profile ---------------- */
  function initProfile() {
    var status = document.getElementById('kitgenix-2fa-status');
    var base = { user_id: cfg.userId, nonce: cfg.nonce };

    function showCodes(codes) {
      if (!codes || !codes.length) return;
      var box = document.getElementById('kitgenix-2fa-backup-codes');
      if (!box) return;
      box.querySelector('pre').textContent = codes.join('\n');
      box.hidden = false;
      box.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }

    function fail(res) {
      setMsg(status, (res && res.data && res.data.message) || t.error);
    }

    function reloadSoon(codes) {
      if (codes && codes.length) {
        showCodes(codes);
        setMsg(status, t.saved);
        return; // let the user copy their codes first; a manual reload shows the new state
      }
      window.location.reload();
    }

    document.addEventListener('click', function (e) {
      var el = e.target.closest ? e.target.closest('[data-kitgenix-2fa]') : null;
      if (!el) return;
      var act = el.getAttribute('data-kitgenix-2fa');
      e.preventDefault();

      if (act === 'totp-setup') {
        post('kitgenix_ts_2fa_totp_setup', base).then(function (res) {
          if (!res.success) return fail(res);
          document.getElementById('kitgenix-2fa-qr').innerHTML = res.data.svg; // server-generated SVG (no user input)
          document.getElementById('kitgenix-2fa-secret').textContent = res.data.secret;
          document.getElementById('kitgenix-2fa-totp-setup').hidden = false;
          el.hidden = true;
          var code = document.getElementById('kitgenix-2fa-code');
          if (code) code.focus();
        }).catch(function () { fail(); });
      }

      if (act === 'totp-enable') {
        var code = document.getElementById('kitgenix-2fa-code');
        post('kitgenix_ts_2fa_totp_enable', Object.assign({ code: code ? code.value : '' }, base)).then(function (res) {
          if (!res.success) return fail(res);
          document.getElementById('kitgenix-2fa-totp-setup').hidden = true;
          reloadSoon(res.data.backup_codes);
        }).catch(function () { fail(); });
      }

      if (act === 'totp-disable' || act === 'reset-user') {
        if (!window.confirm(t.confirm)) return;
        post(act === 'totp-disable' ? 'kitgenix_ts_2fa_totp_disable' : 'kitgenix_ts_2fa_reset_user', base)
          .then(function (res) { if (!res.success) return fail(res); window.location.reload(); })
          .catch(function () { fail(); });
      }

      if (act === 'backup-generate') {
        if (!window.confirm(t.confirm)) return;
        post('kitgenix_ts_2fa_backup_generate', base).then(function (res) {
          if (!res.success) return fail(res);
          showCodes(res.data.backup_codes);
        }).catch(function () { fail(); });
      }

      if (act === 'passkey-delete') {
        if (!window.confirm(t.confirm)) return;
        post('kitgenix_ts_2fa_passkey_delete', Object.assign({ id: el.getAttribute('data-id') }, base))
          .then(function (res) { if (!res.success) return fail(res); window.location.reload(); })
          .catch(function () { fail(); });
      }

      if (act === 'passkey-add') {
        if (!window.PublicKeyCredential || !navigator.credentials || !navigator.credentials.create) {
          setMsg(status, t.unsupported);
          return;
        }
        var name = window.prompt(t.name, '');
        if (name === null) return;
        setMsg(status, t.working);
        post('kitgenix_ts_2fa_passkey_options', base).then(function (res) {
          if (!res.success) throw res;
          var pk = res.data.publicKey;
          return navigator.credentials.create({
            publicKey: {
              challenge: b64urlToBuf(pk.challenge),
              rp: pk.rp,
              user: { id: b64urlToBuf(pk.user.id), name: pk.user.name, displayName: pk.user.displayName },
              pubKeyCredParams: pk.pubKeyCredParams,
              timeout: pk.timeout,
              attestation: pk.attestation,
              excludeCredentials: (pk.excludeCredentials || []).map(function (c) { return { id: b64urlToBuf(c.id), type: 'public-key' }; }),
              authenticatorSelection: pk.authenticatorSelection
            }
          });
        }).then(function (cred) {
          return post('kitgenix_ts_2fa_passkey_register', Object.assign({
            name: name,
            clientDataJSON: bufToB64url(cred.response.clientDataJSON),
            attestationObject: bufToB64url(cred.response.attestationObject)
          }, base));
        }).then(function (res) {
          if (!res.success) return fail(res);
          reloadSoon(res.data.backup_codes);
        }).catch(function (err) {
          if (err && err.data) return fail(err);
          setMsg(status, t.cancelled);
        });
      }
    });
  }

  function boot() {
    if (cfg.mode === 'profile') initProfile();
    else if (cfg.mode === 'second-step') initSecondStep();
    else if (cfg.mode === 'login') initLogin();
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
})();
