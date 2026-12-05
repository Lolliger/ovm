<?php
declare(strict_types=1);

/**
 * Personal codes ("Kennungen"): every participant registers and logs in with a
 * code instead of their name. The organisers make the codes with
 * the program in tools/kennungen-generator/, hand them out and keep the list of who got
 * which code outside this website – names and schools are never stored here.
 *
 * data/codes.json: { "K7QFM3XP": { "added": "2026-10-06T…", "reg": "<registration id>" | null, "type": "delegate" | "team" } }
 * "type" says who the code was made for (set in the generator or in the admin); older codes have none.
 */

const CODES_FILE = DATA_DIR . '/codes.json';
/** Same alphabet as the generator: no 0/O, 1/I – easy to read and type. */
const CODE_CHARS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
/** Who a code is for: delegates, or the team (chairs, conference managers, organisation). */
const CODE_TYPES = ['delegate' => 'Delegierte', 'team' => 'Team'];

/** The value if it is "delegate" or "team", else null. */
function valid_code_type(mixed $t): ?string
{
    return is_string($t) && isset(CODE_TYPES[$t]) ? $t : null;
}

/** "delegate", "team" or null (not marked). */
function code_type(array $c): ?string
{
    return valid_code_type($c['type'] ?? null);
}

/** Marks codes as for delegates or the team: [code => type]. Unknown codes and types are skipped. Returns how many changed. */
function set_code_types(array $byCode): int
{
    $changed = 0;
    update_json(CODES_FILE, function (array $codes) use ($byCode, &$changed) {
        foreach ($byCode as $code => $type) {
            $code = normalize_code((string) $code);
            if (isset($codes[$code]) && valid_code_type($type) && ($codes[$code]['type'] ?? null) !== $type) {
                $codes[$code]['type'] = $type;
                $changed++;
            }
        }
        return $codes;
    });
    return $changed;
}

/** " k7qf-m3xp" → "K7QFM3XP" (how codes are stored and compared). */
function normalize_code(string $code): string
{
    return strtoupper((string) preg_replace('/[^a-z0-9]/i', '', $code));
}

/** "K7QFM3XP" → "K7QF-M3XP" (how codes are shown). */
function format_code(string $code): string
{
    $code = normalize_code($code);
    return $code === '' ? '' : implode('-', str_split($code, 4));
}

/**
 * 8 characters from CODE_CHARS with at least one letter and one digit,
 * so a name in a pasted list ("Schubert") is never mistaken for a code.
 */
function code_format_ok(string $code): bool
{
    return (bool) preg_match('/^[A-HJ-NP-Z2-9]{8}$/', $code) && preg_match('/\d/', $code) && preg_match('/[A-Z]/', $code);
}

function codes(): array
{
    return read_json(CODES_FILE);
}

function code_exists(string $code): bool
{
    return isset(codes()[normalize_code($code)]);
}

/**
 * Adds codes from a pasted list or an uploaded file: one per line; only the
 * first column of a CSV line counts (a name in the second column is ignored).
 * With $type ("delegate"/"team") all of them are marked, also ones already there.
 * Returns [added, already there, invalid].
 */
function add_codes(string $text, ?string $type = null): array
{
    $type = valid_code_type($type);
    $found = [];
    $invalid = 0;
    foreach (preg_split('/\R/', str_replace("\xEF\xBB\xBF", '', $text)) as $line) {
        $first = trim((string) preg_split('/[;,\t]/', $line)[0], " \t\"'");
        if ($first === '' || preg_match('/^kennung$/i', $first)) {
            continue;
        }
        $code = normalize_code($first);
        if (code_format_ok($code)) {
            $found[$code] = true;
        } else {
            $invalid++;
        }
    }
    $added = 0;
    update_json(CODES_FILE, function (array $codes) use ($found, $type, &$added) {
        foreach (array_keys($found) as $code) {
            if (!isset($codes[$code])) {
                $codes[$code] = ['added' => date('c'), 'reg' => null];
                $added++;
            }
            if ($type) {
                $codes[$code]['type'] = $type;
            }
        }
        return $codes;
    });
    return [$added, count($found) - $added, $invalid];
}

/**
 * Marks a code as used by a registration. False if the code is unknown or
 * already used – checked and set in one locked step, so two people can never
 * register with the same code at the same moment.
 */
function claim_code(string $code, string $regId): bool
{
    $code = normalize_code($code);
    $ok = false;
    update_json(CODES_FILE, function (array $codes) use ($code, $regId, &$ok) {
        if (isset($codes[$code]) && empty($codes[$code]['reg'])) {
            $codes[$code]['reg'] = $regId;
            $ok = true;
        }
        return $codes;
    });
    return $ok;
}

/** A code for a registration made before codes existed (added as used). */
function new_code_for(string $regId): string
{
    $code = '';
    update_json(CODES_FILE, function (array $codes) use ($regId, &$code) {
        do {
            $code = '';
            for ($i = 0; $i < 8; $i++) {
                $code .= CODE_CHARS[random_int(0, strlen(CODE_CHARS) - 1)];
            }
        } while (isset($codes[$code]) || !code_format_ok($code));
        $codes[$code] = ['added' => date('c'), 'reg' => $regId];
        return $codes;
    });
    return $code;
}

/** Frees the codes of deleted registrations, so the person can register again. */
function release_unused_codes(): void
{
    if (!is_file(CODES_FILE)) {
        return;
    }
    $ids = array_flip(array_column(read_json(REGISTRATIONS_FILE), 'id'));
    update_json(CODES_FILE, function (array $codes) use ($ids) {
        foreach ($codes as &$c) {
            if (!empty($c['reg']) && !isset($ids[$c['reg']])) {
                $c['reg'] = null;
            }
        }
        return $codes;
    });
}

/** Removes codes that nobody has registered with yet (all, or the given ones). */
function delete_unused_codes(?array $only = null): int
{
    $only = $only === null ? null : array_flip(array_map('normalize_code', $only));
    $removed = 0;
    update_json(CODES_FILE, function (array $codes) use ($only, &$removed) {
        foreach ($codes as $code => $c) {
            if (empty($c['reg']) && ($only === null || isset($only[(string) $code]))) {
                unset($codes[$code]);
                $removed++;
            }
        }
        return $codes;
    });
    return $removed;
}

/** Codes of the test delegates (outside the generator's alphabet, so they never collide with real codes). */
const TEST_CODES = ['1234TEST', '2345TEST', '3456TEST', '4567TEST'];

/** Creates the test delegates (no e-mail address, one simple password for all). Returns how many were new. */
function create_test_delegates(string $password): int
{
    $role = 'Delegate';
    foreach (registration_role_defs() as $d) {
        if ($d['kind'] === 'delegate') {
            $role = $d['name'];
            break;
        }
    }
    $have = array_column(read_json(REGISTRATIONS_FILE), 'code');
    $new = 0;
    foreach (TEST_CODES as $code) {
        if (!in_array($code, $have, true)) {
            append_json(REGISTRATIONS_FILE, ['id' => bin2hex(random_bytes(6)), 'created' => date('c'), 'status' => 'received', 'test' => true,
                'code' => $code, 'role' => $role, 'email' => '', 'grade' => '10', 'admin_note' => 'Test-Delegierte/r – vor der Konferenz löschen.']);
            $new++;
        }
        set_account_password($code, $password);
    }
    return $new;
}

/** Removes the test delegates with their accounts and papers. */
function delete_test_delegates(): int
{
    $n = 0;
    update_json(REGISTRATIONS_FILE, function (array $regs) use (&$n) {
        foreach ($regs as $r) {
            if (!empty($r['test'])) {
                delete_paper_file($r);
                $n++;
            }
        }
        return array_values(array_filter($regs, fn ($r) => empty($r['test'])));
    });
    delete_orphan_accounts();
    return $n;
}

/** How a registration is shown: its code, or the name for old registrations without one. */
function reg_display(array $r): string
{
    if (($r['code'] ?? '') !== '') {
        return format_code($r['code']) . (!empty($r['test']) ? ' · TEST' : '');
    }
    $name = trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''));
    return $name !== '' ? $name . ' (ohne Kennung)' : '(ohne Kennung)';
}

/** Registrations made before the switch to codes that still contain a name or school. */
function legacy_registrations(): array
{
    return array_values(array_filter(read_json(REGISTRATIONS_FILE),
        fn ($r) => ($r['first_name'] ?? '') !== '' || ($r['last_name'] ?? '') !== '' || ($r['school'] ?? '') !== ''));
}
