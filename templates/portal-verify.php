<?php
$kicker = e(c('conference.edition'));
$heading = 'Confirm your login';
$lead = 'Your account is protected with a second step. ' . ($passkeys ? 'Use your passkey' . ($totp ? ' or enter the code from your authenticator app.' : '.') : 'Enter the 6-digit code from your authenticator app.');
require __DIR__ . '/_pagehead.php';
?>
<section class="section">
  <div class="container narrow">
    <?php if ($error): ?><div class="notice notice-error" role="alert"><?= e($error) ?></div><?php endif; ?>
    <p class="muted">Personal code <strong><?= e(format_code($account)) ?></strong></p>
    <?php if ($passkeys): ?>
      <div class="portal-card mfa-passkey" data-passkey-login="mfa" data-endpoint="<?= e(url('login/passkey')) ?>" data-csrf="<?= e(csrf_token()) ?>">
        <button class="btn" type="button" data-passkey-start>Confirm with your passkey</button>
        <p class="muted small" data-passkey-status>Fingerprint, face or the PIN of your device.</p>
      </div>
    <?php endif; ?>
    <form class="form" method="post" action="<?= e(url('login/verify')) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="a" value="code">
      <div class="field"><label for="m-code"><?= $totp ? 'Code from your authenticator app' : 'Recovery code' ?></label>
        <input id="m-code" class="input-code" name="code" required autocomplete="one-time-code" inputmode="<?= $totp ? 'numeric' : 'text' ?>" autocapitalize="off" spellcheck="false" maxlength="11" placeholder="<?= $totp ? '123456' : 'xxxxx-xxxxx' ?>"<?= $passkeys ? '' : ' autofocus' ?>>
        <p class="hint"><?= $totp ? 'Phone not at hand? You can enter one of your recovery codes instead (format xxxxx-xxxxx).' : 'Only if your passkey is not available: one of the recovery codes you saved (format xxxxx-xxxxx).' ?></p></div>
      <button class="<?= $passkeys ? 'btn-ghost' : 'btn' ?>" type="submit">Confirm</button>
    </form>
    <form method="post" action="<?= e(url('login/verify')) ?>"><?= csrf_field() ?><input type="hidden" name="a" value="cancel"><button class="btn-link" type="submit" formnovalidate>Cancel</button></form>
    <p class="muted small">Lost your phone, passkey and recovery codes? Please contact us – we can reset the protection of your account.</p>
  </div>
</section>
<script src="<?= e(url('assets/js/passkeys.js')) ?>?v=<?= filemtime(ROOT . '/assets/js/passkeys.js') ?>" defer></script>
