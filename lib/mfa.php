<?php
declare(strict_types=1);

/**
 * Account security in the delegate area, for every account with a personal
 * code (not the shared laptop account):
 *
 * - Passkeys: log in without code and password (fingerprint, face, device PIN),
 *   or confirm a password login with them.
 * - Authenticator app (TOTP): 6-digit code after the password.
 * - Recovery codes: one-time codes if the phone / passkey is lost.
 *
 * As soon as an account has a passkey or an app, a login with password (or with
 * a "forgot password" link) needs a second step: passkey, app code or recovery
 * code. Lost everything? The admin can reset it (Anmeldungen → registration).
 *
 * Stored in data/accounts.json next to the password hash:
 *   totp: {secret, last_step, added}, passkeys: [{id, pk, alg, sign, name, added, used}],
 *   recovery: [password_hash …], uh: user handle for passkeys (random, base64url)
 */

require_once __DIR__ . '/totp.php';
require_once __DIR__ . '/webauthn.php';

const MFA_PENDING_TTL = 600;   // 10 minutes for the second step after the password
const MFA_RECOVERY_COUNT = 8;

function account_record(string $account): array
{
    return read_json(ACCOUNTS_FILE)[$account] ?? [];
}

/** Changes the record of an account (it must exist already: set when registering). */
function update_account(string $account, callable $fn): void
{
    update_json(ACCOUNTS_FILE, function (array $accounts) use ($account, $fn) {
        if (isset($accounts[$account])) {
            $accounts[$account] = $fn($accounts[$account]);
        }
        return $accounts;
    });
}

/** Accounts that can have passkeys and 2FA: every personal code, not the shared laptop account. */
function mfa_available(?string $account): bool
{
    return $account !== null && $account !== '' && !is_staff_account($account) && account_record($account) !== [];
}

function account_passkeys(string $account): array
{
    return array_values(account_record($account)['passkeys'] ?? []);
}

function account_totp_on(string $account): bool
{
    return !empty(account_record($account)['totp']['secret']);
}

/** Has the account a second factor (passkey or app)? Then password logins need a second step. */
function mfa_enabled(string $account): bool
{
    $rec = account_record($account);
    return !empty($rec['totp']['secret']) || !empty($rec['passkeys']);
}

function recovery_left(string $account): int
{
    return count(account_record($account)['recovery'] ?? []);
}

/** New recovery codes for an account (the old ones stop working). Returned once for display. */
function mfa_new_recovery_codes(string $account): array
{
    $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
    $codes = [];
    for ($i = 0; $i < MFA_RECOVERY_COUNT; $i++) {
        $c = '';
        for ($j = 0; $j < 10; $j++) {
            $c .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $codes[] = substr($c, 0, 5) . '-' . substr($c, 5);
    }
    $hashes = array_map(fn ($c) => password_hash(str_replace('-', '', $c), PASSWORD_DEFAULT), $codes);
    update_account($account, function (array $rec) use ($hashes) {
        $rec['recovery'] = $hashes;
        return $rec;
    });
    return $codes;
}

/** First second factor: recovery codes come with it (shown once on the next page). */
function mfa_ensure_recovery(string $account): void
{
    if (!recovery_left($account)) {
        $_SESSION['mfa_recovery_show'] = mfa_new_recovery_codes($account);
    }
}

/** Removes passkeys, app and recovery codes (admin, when someone lost everything). */
function mfa_reset(string $account): void
{
    update_account($account, function (array $rec) {
        unset($rec['totp'], $rec['passkeys'], $rec['recovery']);
        return $rec;
    });
}

/** Short e-mail when the protection of an account changes, so nobody can do that unnoticed. */
function mfa_notify(string $account, string $what): void
{
    $email = account_email($account);
    if (!$email) {
        return;
    }
    $body = "Hello,\n\nthe login protection of your " . c('site.name') . ' account ' . format_code($account) . " has been changed:\n\n  " . $what
        . "\n\nIf this was you, there is nothing to do. If not, please contact us right away by replying to this e-mail.\n";
    send_mail($email, c('site.name') . ' – login protection changed', $body, c('site.email') ?: null);
}

/* ---------- Authenticator app ---------- */

/** Secret for setting up the app (kept in the session until it is confirmed). */
function mfa_totp_setup_secret(): string
{
    start_session();
    if (empty($_SESSION['totp_setup']) || time() - ($_SESSION['totp_setup']['t'] ?? 0) > 1800) {
        $_SESSION['totp_setup'] = ['secret' => totp_new_secret(), 't' => time()];
    }
    return $_SESSION['totp_setup']['secret'];
}

function mfa_totp_enable(string $account, string $code): bool
{
    $secret = mfa_totp_setup_secret();
    $step = totp_verify($secret, $code);
    if ($step === null) {
        return false;
    }
    update_account($account, function (array $rec) use ($secret, $step) {
        $rec['totp'] = ['secret' => $secret, 'last_step' => $step, 'added' => date('c')];
        return $rec;
    });
    unset($_SESSION['totp_setup']);
    mfa_ensure_recovery($account);
    audit('portal.mfa_totp_on', format_code($account), 'portal');
    mfa_notify($account, 'An authenticator app was added.');
    return true;
}

function mfa_totp_disable(string $account): void
{
    update_account($account, function (array $rec) {
        unset($rec['totp']);
        if (empty($rec['passkeys'])) {
            unset($rec['recovery']);
        }
        return $rec;
    });
    audit('portal.mfa_totp_off', format_code($account), 'portal');
    mfa_notify($account, 'The authenticator app was removed.');
}

/** Checks an app code or a recovery code (used up). */
function mfa_check_code(string $account, string $code): bool
{
    $rec = account_record($account);
    if (!empty($rec['totp']['secret'])) {
        $step = totp_verify($rec['totp']['secret'], $code, (int) ($rec['totp']['last_step'] ?? 0));
        if ($step !== null) {
            update_account($account, function (array $r) use ($step) {
                $r['totp']['last_step'] = $step;
                return $r;
            });
            return true;
        }
    }
    $normalized = strtolower(preg_replace('/[^a-z0-9]/i', '', $code));
    if (strlen($normalized) === 10) {
        foreach ($rec['recovery'] ?? [] as $k => $hash) {
            if (password_verify($normalized, $hash)) {
                $used = false;
                update_account($account, function (array $r) use ($hash, &$used) {
                    $i = array_search($hash, $r['recovery'] ?? [], true);
                    if ($i !== false) {
                        array_splice($r['recovery'], $i, 1);
                        $used = true;
                    }
                    return $r;
                });
                if ($used) {
                    audit('portal.mfa_recovery_used', format_code($account), 'portal');
                    $_SESSION['mfa_recovery_used'] = recovery_left($account);
                }
                return $used;
            }
        }
    }
    return false;
}

/* ---------- Passkeys ---------- */

/** User handle for passkeys: random, never the code itself (it would be stored on the device and sent to us). */
function account_user_handle(string $account): string
{
    $uh = account_record($account)['uh'] ?? '';
    if ($uh === '') {
        $uh = b64url_encode(random_bytes(16));
        update_account($account, function (array $rec) use ($uh) {
            $rec['uh'] ??= $uh;
            return $rec;
        });
        $uh = account_record($account)['uh'] ?? $uh;
    }
    return $uh;
}

function mfa_passkey_options(string $account): array
{
    return webauthn_register_options(account_user_handle($account), format_code($account),
        c('site.name', 'OMUN') . ' ' . format_code($account), array_column(account_passkeys($account), 'id'));
}

/** Stores a new passkey after checking the browser's answer. Returns an error message or null. */
function mfa_passkey_add(string $account, array $in): ?string
{
    try {
        $pk = webauthn_register_verify($in);
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }
    foreach (read_json(ACCOUNTS_FILE) as $acc => $rec) {
        foreach ($rec['passkeys'] ?? [] as $p) {
            if ($p['id'] === $pk['id']) {
                return $acc === $account ? 'This passkey is already saved.' : 'This passkey belongs to another account.';
            }
        }
    }
    $name = trim(mb_substr(preg_replace('/\s+/', ' ', (string) ($in['name'] ?? '')), 0, 60)) ?: 'Passkey';
    update_account($account, function (array $rec) use ($pk, $name) {
        $rec['passkeys'][] = ['id' => $pk['id'], 'pk' => $pk['pk'], 'alg' => $pk['alg'], 'sign' => $pk['sign'], 'name' => $name, 'added' => date('c'), 'used' => null];
        return $rec;
    });
    mfa_ensure_recovery($account);
    audit('portal.mfa_passkey_add', format_code($account) . ': ' . $name, 'portal');
    mfa_notify($account, 'A passkey was added: ' . $name . '.');
    return null;
}

function mfa_passkey_remove(string $account, string $id): bool
{
    $name = null;
    update_account($account, function (array $rec) use ($id, &$name) {
        foreach ($rec['passkeys'] ?? [] as $k => $p) {
            if ($p['id'] === $id) {
                $name = $p['name'];
                unset($rec['passkeys'][$k]);
            }
        }
        $rec['passkeys'] = array_values($rec['passkeys'] ?? []);
        if (!$rec['passkeys']) {
            unset($rec['passkeys']);
            if (empty($rec['totp'])) {
                unset($rec['recovery']);
            }
        }
        return $rec;
    });
    if ($name !== null) {
        audit('portal.mfa_passkey_remove', format_code($account) . ': ' . $name, 'portal');
        mfa_notify($account, 'A passkey was removed: ' . $name . '.');
    }
    return $name !== null;
}

/** The account a passkey (credential ID) belongs to, with the passkey. */
function passkey_owner(string $id): ?array
{
    foreach (read_json(ACCOUNTS_FILE) as $acc => $rec) {
        foreach ($rec['passkeys'] ?? [] as $p) {
            if (hash_equals($p['id'], $id)) {
                return [(string) $acc, $p];
            }
        }
    }
    return null;
}

/**
 * Checks a passkey answer: $account = null for logging in without code (any
 * passkey, user verification required), else only the passkeys of $account
 * (second step after the password). Returns the account, or throws.
 */
function mfa_passkey_login(?string $account, array $in): string
{
    $owner = passkey_owner((string) ($in['id'] ?? ''));
    if (!$owner || ($account !== null && $owner[0] !== $account)) {
        webauthn_take_challenge($account === null ? 'login' : 'mfa');
        throw new RuntimeException($account === null ? 'This passkey is not (or no longer) registered here. Please log in with your code and password.' : 'This passkey does not belong to this account.');
    }
    [$acc, $pk] = $owner;
    $uh = (string) ($in['userHandle'] ?? '');
    if ($uh !== '' && ($rec = account_record($acc)) && ($rec['uh'] ?? '') !== '' && !hash_equals($rec['uh'], $uh)) {
        webauthn_take_challenge($account === null ? 'login' : 'mfa');
        throw new RuntimeException('The passkey could not be verified.');
    }
    $count = webauthn_login_verify($account === null ? 'login' : 'mfa', $in, $pk, $account === null);
    update_account($acc, function (array $rec) use ($pk, $count) {
        foreach ($rec['passkeys'] ?? [] as $k => $p) {
            if ($p['id'] === $pk['id']) {
                $rec['passkeys'][$k]['sign'] = $count;
                $rec['passkeys'][$k]['used'] = date('c');
            }
        }
        return $rec;
    });
    return $acc;
}

/* ---------- Second step after password / login link ---------- */

/** Password (or link) was right, but a second factor is needed: remember that for a few minutes. */
function mfa_begin(string $account, string $next): never
{
    start_session();
    session_regenerate_id(true);
    $_SESSION['mfa_pending'] = ['account' => $account, 't' => time(), 'next' => $next];
    redirect_to(url('login/verify'));
}

/** The account waiting for its second step, or null. */
function mfa_pending(): ?array
{
    start_session();
    $p = $_SESSION['mfa_pending'] ?? null;
    if (!$p || time() - $p['t'] > MFA_PENDING_TTL) {
        unset($_SESSION['mfa_pending']);
        return null;
    }
    return $p;
}

/** Second step done: log in. */
function mfa_finish(string $account, string $next): never
{
    unset($_SESSION['mfa_pending']);
    portal_login($account, true);
    redirect_to($next);
}

/** For the passkey buttons: JSON in, JSON out, with the CSRF token in a header. */
function json_request(): array
{
    $in = json_decode((string) file_get_contents('php://input'), true);
    return is_array($in) ? $in : [];
}

function json_reply(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    exit(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

function json_csrf_ok(): bool
{
    start_session();
    $sent = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    return $sent !== '' && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $sent);
}
