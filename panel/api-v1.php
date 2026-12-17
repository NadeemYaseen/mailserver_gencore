<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * GenCore REST API v1 (roadmap I-03). Called as /admin/api-v1.php?r=/v1/<resource> with
 * "Authorization: Bearer gck_<prefix>_<secret>". Keys are made in the panel (Administration -> API & webhooks): each
 * has scopes and can be limited to one domain. Every change is written to the audit log as "api:<key name>".
 * The spec is at ?r=/v1/openapi.json (no key needed). /admin is only reachable from the admin networks.
 */
define('GENCORE_API', 1);
require_once __DIR__ . '/lib2.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

const API_SCOPES = [
    'domains:read' => 'List domains',
    'mailboxes:read' => 'List and read mailboxes',
    'mailboxes:write' => 'Create mailboxes, change name, quota, password, on/off',
    'forwardings:read' => 'List forwardings and aliases',
    'stats:read' => 'Mail counts of the last 24 hours',
    'maillog:read' => 'Search the mail log',
    'dlp:read' => 'Read data protection incidents',
];

function api_out(int $code, $data): void { http_response_code($code); echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); exit; }
function api_err(int $code, string $msg): void { api_out($code, ['error' => $msg]); }
function api_body(): array {
    $raw = file_get_contents('php://input', false, null, 0, 65536);
    $j = json_decode((string)$raw, true);
    if (!is_array($j)) api_err(400, 'send a JSON object');
    return $j;
}

$route = '/' . trim((string)($_GET['r'] ?? ''), '/');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($route === '/v1/openapi.json') { echo json_encode(api_openapi(), JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT); exit; }

// ── authentication ─────────────────────────────────────────────────────────────────────────────────────────────
$auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
if (!preg_match('/^Bearer gck_([a-z0-9]{8})_([A-Za-z0-9]{32,64})$/', $auth, $m)) api_err(401, 'missing or malformed API key (Authorization: Bearer gck_...)');
try {
    $st = ep_db()->prepare('SELECT * FROM api_keys WHERE prefix = ? AND revoked = 0');
    $st->execute([$m[1]]);
    $KEY = $st->fetch();
} catch (PDOException $e) { api_err(503, 'the API tables are missing: run the database migrations (0015)'); }
if (!$KEY || !hash_equals($KEY['hash'], hash('sha256', $m[2]))) { usleep(300000); api_err(401, 'unknown or revoked API key'); }
if ((int)$KEY['expires'] && (int)$KEY['expires'] < time()) api_err(401, 'this API key has expired');
$SCOPES = json_decode($KEY['scopes'], true) ?: [];
$KDOM = strtolower((string)$KEY['domain']);
$WHO = 'api:' . $KEY['name'];
if (time() - (int)$KEY['last_used'] > 60 || $KEY['last_ip'] !== client_ip())
    ep_db()->prepare('UPDATE api_keys SET last_used = UNIX_TIMESTAMP(), last_ip = ? WHERE id = ?')->execute([client_ip(), $KEY['id']]);

function need(string $scope): void { global $SCOPES; if (!in_array($scope, $SCOPES, true)) api_err(403, "this key lacks the scope $scope"); }
function dom_ok(string $d): bool { global $KDOM; return $KDOM === '' || strtolower($d) === $KDOM; }
function mb_out(array $m): array {
    return ['email' => $m['username'], 'name' => $m['name'], 'domain' => $m['domain'], 'active' => (bool)(int)$m['active'],
        'quota_mb' => (int)$m['quota'], 'used_bytes' => (int)($m['used_bytes'] ?? 0), 'created' => $m['created'] ?? null];
}

// ── routes ─────────────────────────────────────────────────────────────────────────────────────────────────────
if ($route === '/v1/domains' && $method === 'GET') {
    need('domains:read');
    $out = [];
    foreach (domains_all() as $d) if (dom_ok($d['domain'])) $out[] = ['domain' => $d['domain'], 'active' => (bool)(int)($d['active'] ?? 1), 'mailboxes' => (int)($d['active_n'] ?? 0), 'bytes' => (int)($d['bytes'] ?? 0)];
    api_out(200, ['domains' => $out]);
}

if ($route === '/v1/mailboxes' && $method === 'GET') {
    need('mailboxes:read');
    $d = strtolower(trim((string)($_GET['domain'] ?? ''))) ?: ($KDOM ?: null);
    if ($d !== null && !dom_ok($d)) api_err(403, 'this key is limited to ' . $KDOM);
    api_out(200, ['mailboxes' => array_map('mb_out', get_mailboxes($d))]);
}

if (preg_match('#^/v1/mailboxes/([^/]+@[^/]+)$#', $route, $mm)) {
    $u = strtolower(rawurldecode($mm[1]));
    $mb = get_mailbox($u);
    if (!$mb || !dom_ok($mb['domain'])) api_err(404, 'no such mailbox');
    if ($method === 'GET') {
        need('mailboxes:read');
        $used = db()->prepare('SELECT bytes FROM used_quota WHERE username = ?'); $used->execute([$u]);
        api_out(200, mb_out($mb + ['used_bytes' => (int)$used->fetchColumn()]));
    }
    if ($method === 'PATCH') {
        need('mailboxes:write');
        if (is_super_admin($u)) api_err(403, 'super admin mailboxes cannot be changed through the API');
        $b = api_body(); $done = [];
        if (array_key_exists('name', $b)) { db()->prepare('UPDATE mailbox SET name = ?, modified = NOW() WHERE username = ?')->execute([mb_substr(trim((string)$b['name']), 0, 255), $u]); $done[] = 'name'; }
        if (array_key_exists('quota_mb', $b)) { $q = max(0, (int)$b['quota_mb']); db()->prepare('UPDATE mailbox SET quota = ?, modified = NOW() WHERE username = ?')->execute([$q, $u]); $done[] = 'quota_mb'; }
        if (array_key_exists('active', $b)) { db()->prepare('UPDATE mailbox SET active = ?, modified = NOW() WHERE username = ?')->execute([$b['active'] ? 1 : 0, $u]); $done[] = 'active'; }
        if (array_key_exists('password', $b)) {
            $pw = (string)$b['password'];
            if (($pp = password_problem($u, $pw)) !== '') api_err(422, $pp);
            $src = db()->prepare('SELECT auth_source FROM mailbox WHERE username = ?'); $src->execute([$u]);
            if ($src->fetchColumn() === 'ldap') api_err(409, 'this mailbox signs in with the directory password; change it in the directory');
            db()->prepare('UPDATE mailbox SET password = ?, passwordlastchange = NOW(), modified = NOW() WHERE username = ?')->execute([hash_password($pw), $u]);
            $done[] = 'password';
        }
        if (!$done) api_err(400, 'nothing to change: send name, quota_mb, active or password');
        audit('api-mailbox-update', $u, ['fields' => $done], 'ok', 'Mailbox changed through the API', $WHO);
        $mb = get_mailbox($u);
        api_out(200, mb_out($mb));
    }
    api_err(405, 'use GET or PATCH');
}

if ($route === '/v1/mailboxes' && $method === 'POST') {
    need('mailboxes:write');
    $b = api_body();
    $email = strtolower(trim((string)($b['email'] ?? '')));
    $d = substr(strrchr($email, '@') ?: '', 1);
    if ($d === '' || !get_domain($d)) api_err(422, 'email must be in a domain of this server');
    if (!dom_ok($d)) api_err(403, 'this key is limited to ' . $KDOM);
    $gen = !isset($b['password']);
    $pw = $gen ? gen_password(16) : (string)$b['password'];
    $err = create_mailbox_full($email, $pw, mb_substr(trim((string)($b['name'] ?? '')), 0, 255), $d, max(0, (int)($b['quota_mb'] ?? 1024)));
    if ($err !== '') api_err(422, $err);
    audit('api-mailbox-create', $email, ['quota_mb' => (int)($b['quota_mb'] ?? 1024)], 'ok', 'Mailbox created through the API', $WHO);
    api_out(201, mb_out(get_mailbox($email)) + ($gen ? ['password' => $pw] : []));
}

if ($route === '/v1/forwardings' && $method === 'GET') {
    need('forwardings:read');
    $rows = db()->query('SELECT address, forwarding, domain, is_forwarding, is_alias, is_list, active FROM forwardings ORDER BY address')->fetchAll();
    api_out(200, ['forwardings' => array_values(array_map(fn($r) => ['address' => $r['address'], 'to' => $r['forwarding'], 'domain' => $r['domain'],
        'kind' => $r['is_list'] ? 'list' : ($r['is_alias'] ? 'alias' : 'forwarding'), 'active' => (bool)(int)$r['active']], array_filter($rows, fn($r) => dom_ok((string)$r['domain']))))]);
}

if ($route === '/v1/stats' && $method === 'GET') {
    need('stats:read');
    if ($KDOM !== '') api_err(403, 'stats cover every domain: use a key without a domain limit');
    $since = time() - 86400; $pdo = ep_db();
    $r = $pdo->prepare("SELECT SUM(status = 'sent' AND relay LIKE '%dovecot%') received, SUM(status = 'sent' AND relay NOT LIKE '%dovecot%') sent,
        SUM(status IN ('bounced', 'expired')) bounced, SUM(status = 'deferred') deferred FROM mx_r WHERE ts >= ? AND hop = 0");
    $r->execute([$since]); $c = array_map('intval', $r->fetch() ?: []);
    $j = $pdo->prepare('SELECT COUNT(*) FROM mx_rej WHERE ts >= ?'); $j->execute([$since]);
    api_out(200, ['since' => $since, 'received' => $c['received'] ?? 0, 'sent' => $c['sent'] ?? 0, 'bounced' => $c['bounced'] ?? 0,
        'deferred' => $c['deferred'] ?? 0, 'refused' => (int)$j->fetchColumn()]);
}

if ($route === '/v1/maillog' && $method === 'GET') {
    need('maillog:read');
    $q = trim((string)($_GET['q'] ?? ''));
    if (mb_strlen($q) < 3) api_err(400, 'q: an address, domain, IP or queue id (3 characters or more)');
    $days = max(1, min(90, (int)($_GET['days'] ?? 3)));
    $res = mail_search($q, $days, 500);
    $msgs = array_values(array_filter($res['messages'], function ($m) use ($KDOM) {
        if ($KDOM === '') return true;
        foreach (array_merge([$m['from']], array_column($m['rcpt'], 'to')) as $a) if (str_ends_with(strtolower((string)$a), '@' . $KDOM)) return true;
        return false;
    }));
    api_out(200, ['messages' => array_map(fn($m) => ['queue_id' => $m['root'], 'time' => $m['time'], 'from' => $m['from'], 'subject' => $m['subject'],
        'message_id' => $m['message_id'], 'size' => $m['size'], 'recipients' => array_values(array_map(fn($r) => ['to' => $r['to'], 'status' => $r['status'], 'dsn' => $r['dsn'], 'detail' => $r['detail']], $m['rcpt']))], array_slice($msgs, 0, 200))]);
}

if ($route === '/v1/dlp/incidents' && $method === 'GET') {
    need('dlp:read');
    if ($KDOM !== '') api_err(403, 'incidents cover every domain: use a key without a domain limit');
    $since = max(0, (int)($_GET['since'] ?? time() - 7 * 86400));
    $st = ep_db()->prepare('SELECT id, ts, rule_name, mode, direction, sender, rcpts, subject, matches FROM dlp_incidents WHERE ts >= ? ORDER BY id DESC LIMIT 500');
    $st->execute([$since]);
    api_out(200, ['incidents' => array_map(fn($r) => ['id' => (int)$r['id'], 'time' => (int)$r['ts'], 'rule' => $r['rule_name'], 'action' => $r['mode'], 'direction' => $r['direction'],
        'from' => $r['sender'], 'to' => explode(',', (string)$r['rcpts']), 'subject' => $r['subject'], 'found' => json_decode($r['matches'], true) ?: []], $st->fetchAll())]);
}

api_err(404, 'no such endpoint: see ?r=/v1/openapi.json');

function api_openapi(): array {
    $sec = [['key' => []]];
    $mb = ['type' => 'object', 'properties' => ['email' => ['type' => 'string'], 'name' => ['type' => 'string'], 'domain' => ['type' => 'string'], 'active' => ['type' => 'boolean'], 'quota_mb' => ['type' => 'integer'], 'used_bytes' => ['type' => 'integer']]];
    $p = fn(string $sum, string $scope, array $extra = []) => ['summary' => $sum, 'description' => "Scope: $scope", 'security' => $sec, 'responses' => ['200' => ['description' => 'OK'], '401' => ['description' => 'missing or bad key'], '403' => ['description' => 'missing scope or other domain']]] + $extra;
    $q = fn(string $n, string $d, bool $req = false) => ['name' => $n, 'in' => 'query', 'required' => $req, 'description' => $d, 'schema' => ['type' => 'string']];
    $route = fn(string $r) => ['name' => 'r', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'string', 'enum' => [$r]]];
    return ['openapi' => '3.0.3', 'info' => ['title' => brand_app() . ' API', 'version' => '1', 'description' => 'Every path is called as /admin/api-v1.php?r=<path>. Make keys in the admin panel: Administration -> API & webhooks.'],
        'servers' => [['url' => 'https://' . SITE_HOST . '/admin/api-v1.php']],
        'components' => ['securitySchemes' => ['key' => ['type' => 'http', 'scheme' => 'bearer', 'bearerFormat' => 'gck_<prefix>_<secret>']], 'schemas' => ['Mailbox' => $mb]],
        'paths' => [
            '/v1/domains' => ['get' => $p('List domains', 'domains:read', ['parameters' => [$route('/v1/domains')]])],
            '/v1/mailboxes' => ['get' => $p('List mailboxes', 'mailboxes:read', ['parameters' => [$route('/v1/mailboxes'), $q('domain', 'only this domain')]]),
                'post' => $p('Create a mailbox (a password is generated and returned when none is sent)', 'mailboxes:write', ['parameters' => [$route('/v1/mailboxes')],
                    'requestBody' => ['content' => ['application/json' => ['schema' => ['type' => 'object', 'required' => ['email'], 'properties' => ['email' => ['type' => 'string'], 'name' => ['type' => 'string'], 'password' => ['type' => 'string'], 'quota_mb' => ['type' => 'integer', 'default' => 1024]]]]]]])],
            '/v1/mailboxes/{email}' => ['get' => $p('Read a mailbox', 'mailboxes:read', ['parameters' => [['name' => 'email', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]]]),
                'patch' => $p('Change name, quota_mb, active or password', 'mailboxes:write', ['parameters' => [['name' => 'email', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]],
                    'requestBody' => ['content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'quota_mb' => ['type' => 'integer'], 'active' => ['type' => 'boolean'], 'password' => ['type' => 'string']]]]]]])],
            '/v1/forwardings' => ['get' => $p('List forwardings, aliases and list addresses', 'forwardings:read', ['parameters' => [$route('/v1/forwardings')]])],
            '/v1/stats' => ['get' => $p('Mail counts of the last 24 hours', 'stats:read', ['parameters' => [$route('/v1/stats')]])],
            '/v1/maillog' => ['get' => $p('Search the mail log', 'maillog:read', ['parameters' => [$route('/v1/maillog'), $q('q', 'address, domain, IP or queue id', true), $q('days', '1-90, default 3')]])],
            '/v1/dlp/incidents' => ['get' => $p('Data protection incidents', 'dlp:read', ['parameters' => [$route('/v1/dlp/incidents'), $q('since', 'unix time, default 7 days ago')]])],
        ]];
}
