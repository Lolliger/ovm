// Passkeys (WebAuthn) for the delegate area: add one (/portal/security),
// log in with one (/login) and confirm a password login with one (/login/verify).
// The server side is lib/webauthn.php + lib/mfa.php.
(function () {
  'use strict';
  var supported = !!(window.PublicKeyCredential && navigator.credentials && navigator.credentials.create);

  function toBytes(b64url) {
    var b64 = b64url.replace(/-/g, '+').replace(/_/g, '/');
    while (b64.length % 4) b64 += '=';
    var bin = atob(b64), out = new Uint8Array(bin.length);
    for (var i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i);
    return out.buffer;
  }
  function toB64url(buf) {
    var bytes = new Uint8Array(buf), bin = '';
    for (var i = 0; i < bytes.length; i++) bin += String.fromCharCode(bytes[i]);
    return btoa(bin).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  }
  function post(box, body) {
    return fetch(box.getAttribute('data-endpoint'), {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': box.getAttribute('data-csrf') },
      body: JSON.stringify(body)
    }).then(function (r) {
      return r.json().catch(function () { return { error: 'The server did not answer correctly. Please try again.' }; });
    });
  }
  function status(box, text, bad) {
    var el = box.querySelector('[data-passkey-status]');
    if (el) { el.textContent = text; el.classList.toggle('danger', !!bad); }
  }
  // Messages for the errors browsers report when the dialog is closed or nothing fits.
  function failure(err) {
    if (!err) return 'Something went wrong. Please try again.';
    if (err.name === 'NotAllowedError' || err.name === 'AbortError') return 'Cancelled – or no passkey for this website was found on this device.';
    if (err.name === 'InvalidStateError') return 'This device already has a passkey for your account.';
    if (err.name === 'SecurityError') return 'Passkeys only work on the real website address (https).';
    return err.message || String(err);
  }

  // Add a passkey
  document.querySelectorAll('[data-passkey-register]').forEach(function (box) {
    var button = box.querySelector('[data-passkey-start]');
    var nameField = box.querySelector('[data-passkey-name]');
    if (!supported) {
      box.querySelector('.sec-add').hidden = true;
      var note = box.querySelector('[data-passkey-unsupported]');
      if (note) note.hidden = false;
      return;
    }
    if (nameField && !nameField.value) {
      var ua = navigator.userAgent;
      nameField.value = /iPhone/.test(ua) ? 'iPhone' : /iPad/.test(ua) ? 'iPad' : /Android/.test(ua) ? 'Android phone'
        : /Macintosh/.test(ua) ? 'Mac' : /Windows/.test(ua) ? 'Windows PC' : 'Passkey';
    }
    button.addEventListener('click', function () {
      button.disabled = true;
      status(box, 'Follow the instructions of your device …');
      post(box, { step: 'options' }).then(function (o) {
        if (o.error) throw new Error(o.error);
        o.challenge = toBytes(o.challenge);
        o.user.id = toBytes(o.user.id);
        o.excludeCredentials = (o.excludeCredentials || []).map(function (c) { return { type: c.type, id: toBytes(c.id) }; });
        return navigator.credentials.create({ publicKey: o });
      }).then(function (cred) {
        return post(box, {
          step: 'finish', name: nameField ? nameField.value : '',
          credential: {
            id: toB64url(cred.rawId),
            clientDataJSON: toB64url(cred.response.clientDataJSON),
            attestationObject: toB64url(cred.response.attestationObject)
          }
        });
      }).then(function (r) {
        if (r.error) throw new Error(r.error);
        window.location.href = r.next;
      }).catch(function (err) {
        status(box, failure(err), true);
        button.disabled = false;
      });
    });
  });

  // Log in with a passkey (mode "login") or confirm a password login (mode "mfa")
  document.querySelectorAll('[data-passkey-login]').forEach(function (box) {
    var mode = box.getAttribute('data-passkey-login');
    var button = box.querySelector('[data-passkey-start]');
    if (!supported) { box.hidden = true; return; }
    button.addEventListener('click', function () {
      button.disabled = true;
      status(box, 'Follow the instructions of your device …');
      post(box, { mode: mode, step: 'options' }).then(function (o) {
        if (o.error) { if (o.restart) window.location.href = o.restart; throw new Error(o.error); }
        o.challenge = toBytes(o.challenge);
        o.allowCredentials = (o.allowCredentials || []).map(function (c) { return { type: c.type, id: toBytes(c.id) }; });
        return navigator.credentials.get({ publicKey: o });
      }).then(function (cred) {
        return post(box, {
          mode: mode, step: 'finish',
          credential: {
            id: toB64url(cred.rawId),
            clientDataJSON: toB64url(cred.response.clientDataJSON),
            authenticatorData: toB64url(cred.response.authenticatorData),
            signature: toB64url(cred.response.signature),
            userHandle: cred.response.userHandle ? toB64url(cred.response.userHandle) : ''
          }
        });
      }).then(function (r) {
        if (r.error) throw new Error(r.error);
        status(box, 'Logged in …');
        window.location.href = r.next;
      }).catch(function (err) {
        status(box, failure(err), true);
        button.disabled = false;
      });
    });
  });

  // QR code for the authenticator app (admin/qrcode.js)
  var qr = document.querySelector('[data-qr]');
  if (qr && typeof qrcode !== 'undefined') {
    var q = qrcode(0, 'M');
    q.addData(qr.getAttribute('data-qr'));
    q.make();
    qr.innerHTML = q.createSvgTag({ cellSize: 4, margin: 2, scalable: true });
  }

  // "Copy codes"
  document.querySelectorAll('[data-copy]').forEach(function (b) {
    b.addEventListener('click', function () {
      navigator.clipboard.writeText(b.getAttribute('data-copy')).then(function () { b.textContent = 'Copied ✓'; });
    });
  });
})();
