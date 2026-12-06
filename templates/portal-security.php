<?php
$kicker = e(c('conference.edition')) . ' · ' . e(portal_label($account, true));
$heading = 'Login & security';
$lead = 'Every account needs a passkey or an authenticator app. Then nobody can log in with just your password.';
require __DIR__ . '/_pagehead.php';
$fmt = fn (?string $d) => $d ? date('j M Y', strtotime($d)) : '–';
$protected = $passkeys || $totp;
?>
<section class="section">
  <div class="container narrow portal security">
    <div class="portal-top">
      <?php if ($setup): ?>
        <form method="post" action="<?= e(portal_link('logout')) ?>"><?= csrf_field() ?><button class="btn-link" type="submit">Log out</button></form>
      <?php else: ?>
        <p><a href="<?= e(portal_home()) ?>">← Back to the <?= e(portal_label($account)) ?></a></p>
      <?php endif; ?>
      <p class="muted">Personal code <strong><?= e(format_code($account)) ?></strong></p>
    </div>
    <?php if ($message): ?><div class="notice notice-ok" role="status"><?= e($message) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="notice notice-error" role="alert"><?= e($error) ?></div><?php endif; ?>

    <?php if ($recovery): ?>
      <div class="portal-card recovery-box" id="recovery">
        <h2>Your recovery codes</h2>
        <p><strong>Save these codes now</strong> (e.g. take a screenshot, print them or write them down). Each code works once – if you lose your phone or passkey, you can log in with one of them. They are only shown this one time.</p>
        <ul class="recovery-codes"><?php foreach ($recovery as $rc): ?><li><code><?= e($rc) ?></code></li><?php endforeach; ?></ul>
        <div class="recovery-actions">
          <button class="btn-ghost" type="button" data-copy="<?= e(implode("\n", $recovery)) ?>">Copy codes</button>
          <a class="btn" href="<?= e(portal_home()) ?>">I have saved them – continue</a>
        </div>
      </div>
    <?php endif; ?>

    <?php if ($setup): ?>
      <div class="sec-state off"><strong>One more step before you continue:</strong> to protect the delegate area, every account now needs a passkey (easiest) or an authenticator app. Please add one below – it takes less than a minute.</div>
    <?php else: ?>
      <p class="sec-state <?= $protected ? 'on' : 'off' ?>"><?= $protected ? '✓ Your account is protected with a second step.' : 'Your account is only protected by your password. A passkey (easiest) or an authenticator app is required from your next login – please add one now.' ?></p>
    <?php endif; ?>

    <div class="portal-card" id="passkeys" data-passkey-register data-endpoint="<?= e(portal_link('security')) ?>" data-csrf="<?= e(csrf_token()) ?>">
      <h2>Passkeys <span class="tag">recommended</span></h2>
      <p class="muted">Log in with your fingerprint, face or device PIN – no code and password to type. The passkey stays on your phone or computer (or in your password manager, e.g. iCloud Keychain or Google Password Manager) and cannot be phished.</p>
      <?php if ($passkeys): ?>
        <ul class="sec-list">
          <?php foreach ($passkeys as $p): ?>
            <li><span><strong><?= e($p['name']) ?></strong><small>Added <?= e($fmt($p['added'])) ?> · last used <?= e($fmt($p['used'] ?? null)) ?></small></span>
              <form method="post" action="<?= e(portal_link('security')) ?>" data-confirm="Remove the passkey “<?= e($p['name']) ?>”?"><?= csrf_field() ?><input type="hidden" name="a" value="passkey_remove"><input type="hidden" name="id" value="<?= e($p['id']) ?>"><button class="btn-link danger" type="submit">Remove</button></form></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <div class="sec-add">
        <div class="field"><label for="pk-name">Name of this device</label><input id="pk-name" maxlength="60" data-passkey-name placeholder="e.g. My iPhone"></div>
        <button class="btn" type="button" data-passkey-start><?= $passkeys ? 'Add another passkey' : 'Add a passkey' ?></button>
      </div>
      <p class="muted small" data-passkey-status></p>
      <p class="muted small" data-passkey-unsupported hidden>This browser does not support passkeys. Please use a current version of Safari, Chrome, Edge or Firefox – or set up an authenticator app below.</p>
    </div>

    <div class="portal-card" id="app">
      <h2>Authenticator app</h2>
      <?php if ($totp): ?>
        <p><span class="tag">on</span> since <?= e($fmt($totp['added'] ?? null)) ?>. After your password you are asked for the 6-digit code from the app.</p>
        <form method="post" action="<?= e(portal_link('security')) ?>" data-confirm="Remove the authenticator app from your account?"><?= csrf_field() ?><input type="hidden" name="a" value="totp_disable"><button class="btn-ghost danger" type="submit">Remove authenticator app</button></form>
      <?php else: ?>
        <p class="muted">An app on your phone shows a new 6-digit code every 30 seconds, e.g. Google Authenticator, Microsoft Authenticator, 2FAS or the passwords app of your iPhone.</p>
        <details<?= $error && ($_POST['a'] ?? '') === 'totp_enable' ? ' open' : '' ?>>
          <summary class="btn-ghost">Set up an authenticator app</summary>
          <ol class="sec-steps">
            <li>Open the app, add a new account and <strong>scan this QR code</strong>:
              <div class="qr" data-qr="<?= e(totp_uri($secret, format_code($account), (string) c('site.name', 'OMUN'))) ?>" aria-label="QR code"></div>
              On this phone? Enter the key by hand instead: <code class="secret"><?= e(trim(chunk_split($secret, 4, ' '))) ?></code></li>
            <li>Enter the 6-digit code the app shows now:
              <form class="sec-inline" method="post" action="<?= e(portal_link('security')) ?>#app"><?= csrf_field() ?><input type="hidden" name="a" value="totp_enable">
                <input class="input-code" name="code" required inputmode="numeric" autocomplete="one-time-code" maxlength="7" placeholder="123456" aria-label="Code from the app">
                <button class="btn" type="submit">Turn on</button></form></li>
          </ol>
        </details>
      <?php endif; ?>
    </div>

    <?php if ($protected): ?>
      <div class="portal-card" id="recovery-codes">
        <h2>Recovery codes</h2>
        <p class="muted"><?= $recoveryLeft ?> of 8 unused. Use one if your phone or passkey is not available. New codes replace the old ones.</p>
        <form method="post" action="<?= e(portal_link('security')) ?>" data-confirm="Create new recovery codes? The old ones stop working."><?= csrf_field() ?><input type="hidden" name="a" value="recovery_new"><button class="btn-ghost" type="submit">Create new recovery codes</button></form>
      </div>
    <?php endif; ?>
  </div>
</section>
<script src="<?= e(url('admin/qrcode.js')) ?>" defer></script>
<script src="<?= e(url('assets/js/passkeys.js')) ?>?v=<?= filemtime(ROOT . '/assets/js/passkeys.js') ?>" defer></script>
