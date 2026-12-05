<?php
$kicker = e(c('conference.edition'));
$heading = 'Delegate login';
$lead = 'Log in with your personal code and the password you chose when registering. First time? Enter just your code – you will be taken to the registration.';
require __DIR__ . '/_pagehead.php';
?>
<section class="section">
  <div class="container narrow">
    <form class="form" method="post" action="<?= e(url('login')) ?>">
      <?php if ($error): ?><div class="notice notice-error" role="alert"><?= e($error) ?></div><?php endif; ?>
      <?= csrf_field() ?>
      <div class="field"><label for="p-code">Personal code</label><input id="p-code" type="text" name="code" required autocomplete="username webauthn" autocapitalize="characters" spellcheck="false" placeholder="e.g. K7QF-M3XP" value="<?= e($address) ?>"<?= $address === '' ? ' autofocus' : '' ?>></div>
      <div class="field"><label for="p-password">Password</label><input id="p-password" type="password" name="password" autocomplete="current-password"<?= $address !== '' ? ' autofocus' : '' ?>></div>
      <button class="btn" type="submit">Log in</button>
    </form>
    <div class="passkey-login" data-passkey-login="login" data-endpoint="<?= e(url('login/passkey')) ?>" data-csrf="<?= e(csrf_token()) ?>">
      <p class="or-line"><span>or</span></p>
      <button class="btn-ghost" type="button" data-passkey-start>Log in with a passkey</button>
      <p class="muted small" data-passkey-status>If you have added a passkey to your account (fingerprint, face or device PIN).</p>
    </div>
    <p class="muted"><a href="<?= e(url('login/forgot')) ?>">Forgot your password?</a> · Not registered yet? <a href="<?= e(url('register')) ?>">Register here</a>.</p>
  </div>
</section>
<script src="<?= e(url('assets/js/passkeys.js')) ?>?v=<?= filemtime(ROOT . '/assets/js/passkeys.js') ?>" defer></script>
