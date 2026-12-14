<?php
declare(strict_types=1);

/**
 * Connection for the Kennungen-Generator (tools/): codes created in the
 * generator are added to data/codes.json right away, so nobody has to upload
 * a file in the admin.
 *
 *   POST /api/codes        {"codes": ["K7QF-M3XP", …], "type": "delegate"|"team"}
 *                          or {"codes": [{"code": "K7QF-M3XP", "type": "team"}, …]}   (type optional; it also re-marks known codes)
 *                          → {"added": n, "known": n, "invalid": n, "marked": n, "total": n, "free": n, "free_delegate": n, "free_team": n}
 *   GET  /api/codes        → {"ok": true, "total": n, "free": n, …}   (to test the key)
 *   GET  /api/codes?view=overview
 *                          → {"released": n, "rows": [{code, email, role, kind, status, committee, country, released}, …]}
 *                            for the overview (Excel) the generator builds on the organiser's computer.
 *                            Committee and country only once the allocation has been released to that person.
 *   Header: Authorization: Bearer <key>
 *
 * The key is created in the admin under Kennungen and only its hash is stored
 * (data/generator.json). Only codes go to the website – never names or schools.
 */

const GENERATOR_FILE = DATA_DIR . '/generator.json';

function generator_key_set(): bool
{
    return !empty(read_json(GENERATOR_FILE)['key_hash']);
}

/** Creates a new key (the old one stops working) and returns it – shown once. */
function generator_new_key(): string
{
    $key = 'omun_' . rtrim(strtr(base64_encode(random_bytes(30)), '+/', '-_'), '=');
    write_json(GENERATOR_FILE, ['key_hash' => hash('sha256', $key), 'created' => date('c')]);
    return $key;
}

function generator_remove_key(): void
{
    @unlink(GENERATOR_FILE);
}

function codes_api_handle(): never
{
    // The generator's page calls this from another origin (the local program).
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: Authorization, Content-Type');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    $send = function (int $status, array $data): never {
        http_response_code($status);
        exit(json_encode($data, JSON_UNESCAPED_UNICODE));
    };
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'OPTIONS') {
        $send(204, []);
    }
    if (rate_limited('codes-api', 60, 600)) {
        $send(429, ['error' => 'Zu viele Anfragen. Bitte später noch einmal versuchen.']);
    }
    $auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if ($auth === '' && function_exists('apache_request_headers')) {
        $auth = (string) (array_change_key_case(apache_request_headers())['authorization'] ?? '');
    }
    $hash = (string) (read_json(GENERATOR_FILE)['key_hash'] ?? '');
    if ($hash === '' || !preg_match('/^Bearer\s+(\S+)$/i', $auth, $m) || !hash_equals($hash, hash('sha256', $m[1]))) {
        audit_error('codes_api.denied', 'generator');
        $send(401, ['error' => 'Der Schlüssel stimmt nicht. Bitte im Admin unter Kennungen einen neuen erzeugen und im Generator eintragen.']);
    }
    $counts = function (): array {
        $free = array_filter(codes(), fn ($c) => empty($c['reg']));
        return ['total' => count(codes()), 'free' => count($free),
            'free_delegate' => count(array_filter($free, fn ($c) => code_type($c) === 'delegate')),
            'free_team' => count(array_filter($free, fn ($c) => code_type($c) === 'team'))];
    };
    if ($method === 'GET' && ($_GET['view'] ?? '') === 'overview') {
        audit('codes.overview', 'via generator', 'generator');
        $send(200, codes_api_overview());
    }
    if ($method === 'GET') {
        $send(200, ['ok' => true, 'site' => (string) c('site.name')] + $counts());
    }
    if ($method !== 'POST') {
        $send(405, ['error' => 'Method not allowed']);
    }
    $in = json_decode((string) file_get_contents('php://input'), true);
    $list = is_array($in['codes'] ?? null) ? array_slice($in['codes'], 0, 5000) : [];
    $default = is_string($in['type'] ?? null) ? $in['type'] : null;
    $plain = [];
    $types = [];
    foreach ($list as $c) {
        $code = is_array($c) ? (string) ($c['code'] ?? '') : (is_string($c) ? $c : '');
        $type = is_array($c) && is_string($c['type'] ?? null) ? $c['type'] : $default;
        $plain[] = $code;
        if (valid_code_type($type)) {
            $types[normalize_code($code)] = $type;
        }
    }
    [$added, $known, $invalid] = add_codes(implode("\n", $plain));
    $marked = $types ? set_code_types($types) : 0;
    audit('codes.add', $added . ' via generator' . ($marked ? ', ' . $marked . ' marked' : ''), 'generator');
    $send(200, ['added' => $added, 'known' => $known, 'invalid' => $invalid, 'marked' => $marked] + $counts());
}

/** Registrations by code for the generator's overview (no test registrations). */
function codes_api_overview(): array
{
    require_once __DIR__ . '/registration.php';
    $statuses = registration_statuses();
    $rows = [];
    $released = 0;
    foreach (read_json(REGISTRATIONS_FILE) as $r) {
        $code = normalize_code((string) ($r['code'] ?? ''));
        if ($code === '' || !empty($r['test'])) {
            continue;
        }
        $visible = alloc_visible($r) && alloc_complete($r);
        if ($visible && sits_as_delegate($r)) {
            $released++;
        }
        $cm = committee_by_label((string) ($r['assigned_committee'] ?? ''));
        $rows[] = [
            'code' => format_code($code),
            'email' => (string) ($r['email'] ?? ''),
            'role' => (string) ($r['role'] ?? ''),
            'kind' => sits_as_delegate($r) ? 'delegate' : (string) ($r['kind'] ?? registration_kind((string) ($r['role'] ?? ''))),
            'status' => $statuses[$r['status'] ?? 'received'][1] ?? (string) ($r['status'] ?? ''),
            'committee' => alloc_visible($r) && $cm ? trim(($cm['abbr'] ?? '') !== '' ? $cm['abbr'] . ' – ' . $cm['name'] : $cm['name']) : '',
            'country' => alloc_visible($r) ? trim((string) ($r['assigned_country'] ?? '')) : '',
            'released' => sits_as_delegate($r) ? !empty($r['released']) : null,
        ];
    }
    return ['released' => $released, 'rows' => $rows];
}
