<?php
declare(strict_types=1);

/**
 * Passkeys (WebAuthn level 2) without any library: just enough CBOR to read
 * what the browser sends, COSE keys (ES256, RS256) turned into PEM and the
 * signatures checked with OpenSSL.
 *
 * - Registration: attestation "none" – we trust the browser's ceremony and
 *   store the public key; no vendor attestation is checked (as most sites do).
 * - Login: the signature over authenticatorData + SHA-256(clientDataJSON) is
 *   checked with the stored key, as well as challenge, origin and RP ID.
 *
 * Relying party ID = the main domain without "www." (e.g. omun.eu), so the
 * same passkey works on omun.eu, www.omun.eu and a portal subdomain.
 */

const WEBAUTHN_TIMEOUT = 300; // seconds a challenge stays valid

function b64url_encode(string $bin): string
{
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

function b64url_decode(string $s): string
{
    $s = strtr(trim($s), '-_', '+/');
    return (string) base64_decode($s . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
}

/** The relying party ID: host of the main site without "www." and port. */
function webauthn_rp_id(): string
{
    $host = (string) parse_url(main_origin(), PHP_URL_HOST);
    return preg_replace('/^www\./', '', strtolower($host));
}

/** Origins allowed to use our passkeys: the RP ID and its subdomains, https (http only for localhost). */
function webauthn_origin_ok(string $origin): bool
{
    $p = parse_url($origin);
    $host = strtolower((string) ($p['host'] ?? ''));
    $rp = webauthn_rp_id();
    if ($host === '' || ($host !== $rp && !str_ends_with($host, '.' . $rp))) {
        return false;
    }
    return ($p['scheme'] ?? '') === 'https' || (($p['scheme'] ?? '') === 'http' && in_array($rp, ['localhost', '127.0.0.1'], true));
}

/** Creates a challenge for one ceremony (purpose: register | login | mfa) and remembers it in the session. */
function webauthn_challenge(string $purpose): string
{
    start_session();
    $challenge = random_bytes(32);
    $_SESSION['webauthn'] = ['c' => b64url_encode($challenge), 'p' => $purpose, 't' => time()];
    return b64url_encode($challenge);
}

/** Takes the challenge of the session (one use only). */
function webauthn_take_challenge(string $purpose): ?string
{
    start_session();
    $w = $_SESSION['webauthn'] ?? null;
    unset($_SESSION['webauthn']);
    if (!$w || $w['p'] !== $purpose || time() - $w['t'] > WEBAUTHN_TIMEOUT) {
        return null;
    }
    return $w['c'];
}

/* ---------- CBOR (RFC 8949), only what WebAuthn uses ---------- */

/** Decodes one CBOR item at $pos (advances $pos). */
function cbor_decode(string $data, int &$pos = 0, int $depth = 0): mixed
{
    if ($depth > 16 || $pos >= strlen($data)) {
        throw new RuntimeException('CBOR: unexpected end');
    }
    $byte = ord($data[$pos++]);
    $major = $byte >> 5;
    $info = $byte & 0x1f;
    if ($major === 7) {
        return match ($info) {
            20 => false, 21 => true, 22, 23 => null,
            default => throw new RuntimeException('CBOR: unsupported simple value'),
        };
    }
    if ($info < 24) {
        $len = $info;
    } elseif ($info <= 27) {
        $n = 1 << ($info - 24);
        if ($pos + $n > strlen($data)) {
            throw new RuntimeException('CBOR: unexpected end');
        }
        $len = 0;
        for ($i = 0; $i < $n; $i++) {
            $len = ($len << 8) | ord($data[$pos++]);
        }
        if ($len < 0) {
            throw new RuntimeException('CBOR: number too large');
        }
    } else {
        throw new RuntimeException('CBOR: indefinite lengths are not supported');
    }
    switch ($major) {
        case 0:
            return $len;
        case 1:
            return -1 - $len;
        case 2:
        case 3:
            if ($pos + $len > strlen($data)) {
                throw new RuntimeException('CBOR: unexpected end');
            }
            $s = substr($data, $pos, $len);
            $pos += $len;
            return $s;
        case 4:
            $list = [];
            for ($i = 0; $i < $len; $i++) {
                $list[] = cbor_decode($data, $pos, $depth + 1);
            }
            return $list;
        case 5:
            $map = [];
            for ($i = 0; $i < $len; $i++) {
                $key = cbor_decode($data, $pos, $depth + 1);
                if (!is_int($key) && !is_string($key)) {
                    throw new RuntimeException('CBOR: unsupported map key');
                }
                $map[$key] = cbor_decode($data, $pos, $depth + 1);
            }
            return $map;
        default: // 6 = tags: not used by WebAuthn
            throw new RuntimeException('CBOR: unsupported type');
    }
}

/* ---------- COSE public keys → PEM ---------- */

function der_len(int $n): string
{
    if ($n < 128) {
        return chr($n);
    }
    $b = ltrim(pack('N', $n), "\0");
    return chr(0x80 | strlen($b)) . $b;
}

function der(int $tag, string $content): string
{
    return chr($tag) . der_len(strlen($content)) . $content;
}

function der_uint(string $bytes): string
{
    $bytes = ltrim($bytes, "\0");
    if ($bytes === '' || ord($bytes[0]) & 0x80) {
        $bytes = "\0" . $bytes;
    }
    return der(0x02, $bytes);
}

/** COSE key (decoded CBOR map) → [PEM, alg]. Supports ES256 (P-256) and RS256. */
function cose_to_pem(array $cose): array
{
    $kty = $cose[1] ?? null;
    $alg = $cose[3] ?? null;
    if ($kty === 2 && $alg === -7 && ($cose[-1] ?? null) === 1 && strlen((string) ($cose[-2] ?? '')) === 32 && strlen((string) ($cose[-3] ?? '')) === 32) {
        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . "\x04" . $cose[-2] . $cose[-3];
    } elseif ($kty === 3 && $alg === -257 && is_string($cose[-1] ?? null) && is_string($cose[-2] ?? null)) {
        $rsa = der(0x30, der_uint($cose[-1]) . der_uint($cose[-2]));
        $der = der(0x30, der(0x30, hex2bin('06092a864886f70d0101010500')) . der(0x03, "\0" . $rsa));
    } else {
        throw new RuntimeException('This kind of passkey is not supported.');
    }
    $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    if (!openssl_pkey_get_public($pem)) {
        throw new RuntimeException('The key of this passkey is invalid.');
    }
    return [$pem, $alg];
}

/* ---------- authenticatorData ---------- */

/** Splits authenticatorData: rpIdHash, flags, signCount and (on registration) the new credential. */
function webauthn_auth_data(string $ad): array
{
    if (strlen($ad) < 37) {
        throw new RuntimeException('authenticatorData too short');
    }
    $out = ['rpIdHash' => substr($ad, 0, 32), 'flags' => ord($ad[32]), 'signCount' => unpack('N', substr($ad, 33, 4))[1]];
    if ($out['flags'] & 0x40) { // AT: attested credential data follows
        if (strlen($ad) < 55) {
            throw new RuntimeException('authenticatorData too short');
        }
        $idLen = unpack('n', substr($ad, 53, 2))[1];
        $out['credentialId'] = substr($ad, 55, $idLen);
        if (strlen($out['credentialId']) !== $idLen) {
            throw new RuntimeException('authenticatorData too short');
        }
        $pos = 55 + $idLen;
        $out['publicKey'] = cbor_decode($ad, $pos);
    }
    return $out;
}

/** Checks clientDataJSON: type, challenge, origin. Returns the raw JSON. */
function webauthn_client_data(string $b64, string $type, string $challenge): string
{
    $json = b64url_decode($b64);
    $cd = json_decode($json, true);
    if (!is_array($cd) || ($cd['type'] ?? '') !== $type) {
        throw new RuntimeException('Wrong type of response.');
    }
    if (!hash_equals($challenge, (string) ($cd['challenge'] ?? ''))) {
        throw new RuntimeException('The request has expired. Please try again.');
    }
    if (!webauthn_origin_ok((string) ($cd['origin'] ?? ''))) {
        throw new RuntimeException('This passkey request came from another website.');
    }
    return $json;
}

/* ---------- Ceremonies ---------- */

/** Options for navigator.credentials.create(). $exclude: credential IDs (b64url) the account already has. */
function webauthn_register_options(string $userHandle, string $name, string $displayName, array $exclude): array
{
    return [
        'challenge' => webauthn_challenge('register'),
        'rp' => ['id' => webauthn_rp_id(), 'name' => (string) c('site.name', 'OMUN')],
        'user' => ['id' => $userHandle, 'name' => $name, 'displayName' => $displayName],
        'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -7], ['type' => 'public-key', 'alg' => -257]],
        'authenticatorSelection' => ['residentKey' => 'preferred', 'requireResidentKey' => false, 'userVerification' => 'preferred'],
        'excludeCredentials' => array_map(fn ($id) => ['type' => 'public-key', 'id' => $id], $exclude),
        'attestation' => 'none',
        'timeout' => WEBAUTHN_TIMEOUT * 1000,
    ];
}

/**
 * Checks the answer of navigator.credentials.create() ({id, clientDataJSON, attestationObject}, base64url).
 * Returns ['id' => b64url, 'pk' => PEM, 'alg' => int, 'sign' => int, 'uv' => bool] or throws with a message for the user.
 */
function webauthn_register_verify(array $in): array
{
    $challenge = webauthn_take_challenge('register');
    if (!$challenge) {
        throw new RuntimeException('The request has expired. Please try again.');
    }
    webauthn_client_data((string) ($in['clientDataJSON'] ?? ''), 'webauthn.create', $challenge);
    $pos = 0;
    $att = cbor_decode(b64url_decode((string) ($in['attestationObject'] ?? '')), $pos);
    if (!is_array($att) || !is_string($att['authData'] ?? null)) {
        throw new RuntimeException('The passkey answer could not be read.');
    }
    $ad = webauthn_auth_data($att['authData']);
    if (!hash_equals(hash('sha256', webauthn_rp_id(), true), $ad['rpIdHash'])) {
        throw new RuntimeException('This passkey belongs to another website.');
    }
    if (!($ad['flags'] & 0x01) || !isset($ad['credentialId'], $ad['publicKey']) || !is_array($ad['publicKey'])) {
        throw new RuntimeException('The passkey answer is incomplete.');
    }
    if (b64url_encode($ad['credentialId']) !== (string) ($in['id'] ?? '')) {
        throw new RuntimeException('The passkey answer does not match.');
    }
    [$pem, $alg] = cose_to_pem($ad['publicKey']);
    return ['id' => b64url_encode($ad['credentialId']), 'pk' => $pem, 'alg' => $alg, 'sign' => $ad['signCount'], 'uv' => (bool) ($ad['flags'] & 0x04)];
}

/** Options for navigator.credentials.get(). Empty $allow = any passkey of this site (login without code). */
function webauthn_login_options(string $purpose, array $allow, string $uv): array
{
    return [
        'challenge' => webauthn_challenge($purpose),
        'rpId' => webauthn_rp_id(),
        'allowCredentials' => array_map(fn ($id) => ['type' => 'public-key', 'id' => $id], $allow),
        'userVerification' => $uv,
        'timeout' => WEBAUTHN_TIMEOUT * 1000,
    ];
}

/**
 * Checks the answer of navigator.credentials.get() ({id, clientDataJSON, authenticatorData, signature}, base64url)
 * against a stored passkey ['pk', 'sign']. Returns the new signature counter or throws.
 */
function webauthn_login_verify(string $purpose, array $in, array $passkey, bool $requireUv): int
{
    $challenge = webauthn_take_challenge($purpose);
    if (!$challenge) {
        throw new RuntimeException('The request has expired. Please try again.');
    }
    $clientJson = webauthn_client_data((string) ($in['clientDataJSON'] ?? ''), 'webauthn.get', $challenge);
    $raw = b64url_decode((string) ($in['authenticatorData'] ?? ''));
    $ad = webauthn_auth_data($raw);
    if (!hash_equals(hash('sha256', webauthn_rp_id(), true), $ad['rpIdHash'])) {
        throw new RuntimeException('This passkey belongs to another website.');
    }
    if (!($ad['flags'] & 0x01) || ($requireUv && !($ad['flags'] & 0x04))) {
        throw new RuntimeException('Please confirm with your fingerprint, face or device PIN.');
    }
    $ok = openssl_verify($raw . hash('sha256', $clientJson, true), b64url_decode((string) ($in['signature'] ?? '')), (string) $passkey['pk'], OPENSSL_ALGO_SHA256);
    if ($ok !== 1) {
        throw new RuntimeException('The passkey could not be verified.');
    }
    $old = (int) ($passkey['sign'] ?? 0);
    if ($old > 0 && $ad['signCount'] > 0 && $ad['signCount'] <= $old) {
        // The counter went backwards: this may be a copy of the passkey.
        throw new RuntimeException('This passkey could not be verified (counter). Please contact the organisers.');
    }
    return $ad['signCount'];
}
