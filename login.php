<?php
require_once __DIR__ . '/functions.php';
init_session();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Login - <?php echo htmlspecialchars(APP_NAME); ?></title>
  <link rel="stylesheet" href="assets/css/pico.min.css" id="pico-css" onerror="this.onerror=null; this.href='https://unpkg.com/@picocss/pico@2.*/css/pico.min.css';">
  <link rel="stylesheet" href="assets/css/theme.css">
<?php render_theme_head(); ?>
</head>
<body>
<main class="container">
  <article>
    <h1>Sign in</h1>
    <p style="margin-bottom: 16px;">
      <a href="booking.php" role="button" class="secondary" style="display:inline-flex; align-items:center; gap:0.35rem; font-size:0.92rem; padding:0.45rem 0.8rem;">
        🗓️ Book an appointment
      </a>
    </p>
    <?php if (can_register_admin()): ?>
      <p><a href="register.php">Create an admin account</a></p>
    <?php endif; ?>
    <form id="loginForm" action="auth.php?action=login" method="post" data-api>
      <label for="email">Email</label>
      <input type="email" id="email" name="email" required>

      <label for="password">Password</label>
      <input type="password" id="password" name="password" required>

      <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">

      <button type="submit">Sign in</button>
      <p style="text-align: center; margin-top: 12px;"><a href="#" onclick="openForgotPasswordModal(event)">Forgot password?</a></p>
    </form>
    <div id="passkeyLogin" hidden>
      <button type="button" id="passkeyLoginBtn" class="secondary" style="width:100%;">🔑 Sign in with a passkey</button>
      <p id="passkeyLoginMsg" role="alert" style="text-align:center; color:#dc2626;"></p>
    </div>
  </article>
</main>

<!-- Forgot Password Modal -->
<dialog id="forgotPasswordModal">
  <article>
    <h2>Reset Password</h2>
    <p>Enter your email address and we'll send you a link to reset your password.</p>
    <form id="forgotPasswordForm" action="auth.php?action=forgot_password" method="post" data-api>
      <label for="forgotEmail">Email</label>
      <input type="email" id="forgotEmail" name="email" required>
      
      <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
      
      <button type="submit">Send Reset Link</button>
      <button type="button" onclick="closeForgotPasswordModal()">Cancel</button>
      <div id="forgotPasswordMsg"></div>
    </form>
  </article>
</dialog>

<script src="assets/js/global.js"></script>
<script src="assets/js/passkeys.js"></script>
<script>
(function () {
  if (!Passkeys.supported) return; // no support, or the page is not on HTTPS
  const box = document.getElementById('passkeyLogin');
  const button = document.getElementById('passkeyLoginBtn');
  const msg = document.getElementById('passkeyLoginMsg');
  box.hidden = false;
  button.addEventListener('click', async () => {
    button.disabled = true;
    msg.textContent = '';
    try {
      const result = await Passkeys.signIn(document.querySelector('#loginForm input[name="csrf_token"]').value);
      window.location.href = result.redirect;
    } catch (err) {
      msg.textContent = Passkeys.message(err);
      button.disabled = false;
    }
  });
})();
</script>
<script>
function openForgotPasswordModal(e) {
  e.preventDefault();
  document.getElementById('forgotPasswordModal').showModal();
}

function closeForgotPasswordModal() {
  document.getElementById('forgotPasswordModal').close();
}

// Handle forgot password form submission
const forgotForm = document.getElementById('forgotPasswordForm');
if (forgotForm) {
  forgotForm.addEventListener('submit', function(e) {
    const msgDiv = document.getElementById('forgotPasswordMsg');
    
    window.addEventListener('api:success', (evt) => {
      if (evt.detail.form === forgotForm) {
        const json = evt.detail.json || {};
        msgDiv.innerHTML = '<p style="color: green; margin-top: 8px;">✓ If that account exists, a reset link has been emailed</p>';
        setTimeout(() => {
          closeForgotPasswordModal();
          document.getElementById('forgotEmail').value = '';
          msgDiv.innerHTML = '';
        }, 3000);
      }
    });

    window.addEventListener('api:error', (evt) => {
      if (evt.detail.form === forgotForm) {
        msgDiv.innerHTML = '<p style="color: red; margin-top: 8px;">✗ ' + (evt.detail.json.error || 'Error sending reset link') + '</p>';
      }
    });
  });
}
</script>
</body>
</html>
