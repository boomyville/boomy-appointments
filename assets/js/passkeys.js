// Passkey (WebAuthn) helpers used by the login page and Settings
(function (window) {
  'use strict';

  const toBytes = (text) => Uint8Array.from(atob(text.replace(/-/g, '+').replace(/_/g, '/')), c => c.charCodeAt(0));
  const toText = (buffer) => btoa(String.fromCharCode(...new Uint8Array(buffer))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');

  async function call(action, body) {
    const res = await fetch('passkey_api.php?action=' + action, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify(body)
    });
    const json = await res.json();
    if (!res.ok) throw new Error(json.error || 'Request failed');
    return json;
  }

  async function signIn(csrfToken) {
    const { publicKey } = await call('login_options', { csrf_token: csrfToken });
    publicKey.challenge = toBytes(publicKey.challenge);
    // The browser shows its own picker here, including the QR code option for a phone
    const credential = await navigator.credentials.get({ publicKey });
    const r = credential.response;
    return call('login_verify', {
      csrf_token: csrfToken,
      id: toText(credential.rawId),
      clientDataJSON: toText(r.clientDataJSON),
      authenticatorData: toText(r.authenticatorData),
      signature: toText(r.signature),
      userHandle: r.userHandle ? toText(r.userHandle) : ''
    });
  }

  async function register(csrfToken, password, name) {
    const { publicKey } = await call('register_options', { csrf_token: csrfToken, password });
    publicKey.challenge = toBytes(publicKey.challenge);
    publicKey.user.id = toBytes(publicKey.user.id);
    publicKey.excludeCredentials.forEach(c => { c.id = toBytes(c.id); });
    const credential = await navigator.credentials.create({ publicKey });
    return call('register_verify', {
      csrf_token: csrfToken,
      name,
      clientDataJSON: toText(credential.response.clientDataJSON),
      attestationObject: toText(credential.response.attestationObject)
    });
  }

  // Cancelling or timing out the browser prompt is not worth an alarming message
  function message(err) {
    if (err && err.name === 'NotAllowedError') return 'Passkey prompt was cancelled or timed out.';
    if (err && err.name === 'InvalidStateError') return 'This device already has a passkey for your account.';
    return (err && err.message) || 'Passkey request failed.';
  }

  window.Passkeys = { supported: Boolean(window.PublicKeyCredential), call, signIn, register, message };
})(window);
