<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Security library: panel DB, audit log, alert events, login lockout, TOTP 2FA, recovery codes.
 * Loaded by functions.php right after session_start().
 */
require_once __DIR__ . '/sec-config.php';

const LOCK_WINDOW   = 900;   // 15 min
const LOCK_MAX_USER = 5;     // failed attempts per username in the window
const LOCK_MAX_IP   = 10;    // failed attempts per IP in the window
const PREAUTH_TTL   = 300;   // seconds to finish the 2FA step

function ep_db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO('mysql:host=' . (defined('DB_HOST') ? DB_HOST : '127.0.0.1') . ';port=' . (defined('DB_PORT') ? DB_PORT : 3306) . ';dbname=emailpanel;charset=utf8mb4', EP_DB_USER, EP_DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }
    return $pdo;
}

function client_ip(): string {
    return $_SERVER['REMOTE_ADDR'] ?? 'cli';
}

// ─── Audit log ──────────────────────────────────────────────────────

function audit(string $action, string $target = '', $details = '', string $result = 'ok', string $message = '', ?string $admin = null): void {
    try {
        $page = basename($_SERVER['SCRIPT_NAME'] ?? 'cli', '.php');
        if (is_array($details)) $details = json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        ep_db()->prepare('INSERT INTO audit_log (admin, ip, page, action, target, details, result, message) VALUES (?,?,?,?,?,?,?,?)')
               ->execute([$admin ?? ($_SESSION['admin_user'] ?? ''), client_ip(), $page, substr($action, 0, 64),
                          substr($target, 0, 255), substr((string)$details, 0, 4000), substr($result, 0, 16), substr($message, 0, 1000)]);
    } catch (Throwable $e) {
        error_log('email-panel audit failed: ' . $e->getMessage());
    }
}

/**
 * What a request acts on, from its form fields (and the page's query string as a fallback).
 * The panel's forms use u (mailbox), d (+ local_part for a new mailbox), sel[] (bulk), ids[] (queue).
 * Also used by audit.php to show the target of older entries, whose details hold the same fields.
 */
function audit_target(array $post, array $get = []): string {
    $s = fn($v) => is_string($v) ? trim($v) : '';
    $dom = $s($post['d'] ?? '') ?: ($s($post['domain'] ?? '') ?: $s($get['d'] ?? ''));
    if ($s($post['local_part'] ?? '') !== '' && $dom !== '') return $s($post['local_part']) . '@' . $dom;
    foreach (['u', 'username', 'user', 'address', 'email', 'account', 'ip', 'net', 'qid'] as $k) {
        if ($s($post[$k] ?? '') !== '') return $s($post[$k]);
    }
    if ($s($get['u'] ?? '') !== '') return $s($get['u']);
    foreach (['sel' => ['mailbox', 'mailboxes'], 'ids' => ['queue message', 'queue messages']] as $k => [$one, $many]) {
        $v = is_array($post[$k] ?? null) ? array_values(array_filter($post[$k], 'is_string')) : [];
        if (count($v) === 1) return $v[0];
        if ($v) return count($v) . ' ' . $many . ($dom !== '' ? ' in ' . $dom : '') . ': ' . implode(', ', $v);
    }
    if ($dom !== '') return $dom;
    return $s($post['id'] ?? '');
}

/** Called from verify_csrf(): records every successful-CSRF POST with its outcome (flash message). */
function audit_begin(): void {
    static $started = false;
    if ($started) return;
    $started = true;
    $post = $_POST;
    $action = (string)($post['action'] ?? 'post');
    $target = audit_target($post, $_GET);
    $clean = [];
    foreach ($post as $k => $v) {
        if ($k === '_csrf' || $k === 'action') continue;
        if (stripos($k, 'pass') !== false || stripos($k, 'secret') !== false || stripos($k, 'token') !== false || $k === 'code') {
            $clean[$k] = ($v === '' ? '' : '[hidden]');
            continue;
        }
        $clean[$k] = is_array($v) ? $v : mb_substr((string)$v, 0, 300);
    }
    register_shutdown_function(function () use ($action, $target, $clean) {
        $f = $_SESSION['flash'] ?? null;
        $result = $f ? (($f['type'] ?? '') === 'success' ? 'ok' : ($f['type'] ?? 'done')) : 'done';
        audit($action, $target, $clean, $result, (string)($f['message'] ?? ''));
    });
}

// ─── Alert events (sent by the email-panel-alerts cron job) ─────────

function alert_event(string $kind, string $severity, string $title, string $body = '', string $dedupe = ''): void {
    try {
        ep_db()->prepare('INSERT INTO events (ts, kind, dedupe, severity, title, body) VALUES (?,?,?,?,?,?)')
               ->execute([time(), $kind, $dedupe ?: $kind . ':' . $title, $severity, mb_substr($title, 0, 255), $body]);
    } catch (Throwable $e) {
        error_log('email-panel alert_event failed: ' . $e->getMessage());
    }
}

/**
 * Names people see (Branding page, else the customer's own mail domain): never our product name, which only the super
 * admin sees ("Powered by"). brand_app() = the webmail, brand_admin() = this panel. Same rule as brand_names() in Python.
 */
function brand_values(): array {
    static $b = null;
    if ($b === null) {
        try { $b = ep_db()->query("SELECT k, v FROM branding WHERE k IN ('app_name', 'org_name')")->fetchAll(PDO::FETCH_KEY_PAIR); }
        catch (Throwable $e) { $b = []; }
    }
    return $b;
}
function brand_org(): string { return trim((string)(brand_values()['org_name'] ?? '')) ?: SITE_DOMAIN; }
function brand_app(): string { return trim((string)(brand_values()['app_name'] ?? '')) ?: brand_org() . ' Mail'; }
function brand_admin(): string { return brand_org() . ' Admin'; }

function ep_setting(string $k, string $default = ''): string {
    try {
        $st = ep_db()->prepare('SELECT v FROM settings WHERE k = ?');
        $st->execute([$k]);
        $v = $st->fetchColumn();
        return $v === false ? $default : (string)$v;
    } catch (Throwable $e) {
        return $default;
    }
}

function ep_setting_set(string $k, string $v): void {
    ep_db()->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')->execute([$k, $v]);
}

// ─── Login lockout ──────────────────────────────────────────────────

function login_record(string $user, string $stage, bool $ok): void {
    ep_db()->prepare('INSERT INTO login_attempts (ts, ip, username, stage, ok) VALUES (?,?,?,?,?)')
           ->execute([time(), client_ip(), substr($user, 0, 255), $stage, $ok ? 1 : 0]);
}

/** Seconds until unlocked (0 = not locked). */
function login_locked(string $user): int {
    $since = time() - LOCK_WINDOW;
    $q = ep_db()->prepare('SELECT COUNT(*), MAX(ts) FROM login_attempts WHERE ok = 0 AND ts > ? AND username = ?');
    $q->execute([$since, $user]);
    [$nu, $lu] = $q->fetch(PDO::FETCH_NUM);
    $q = ep_db()->prepare('SELECT COUNT(*), MAX(ts) FROM login_attempts WHERE ok = 0 AND ts > ? AND ip = ?');
    $q->execute([$since, client_ip()]);
    [$ni, $li] = $q->fetch(PDO::FETCH_NUM);
    $until = 0;
    if ($nu >= LOCK_MAX_USER) $until = max($until, (int)$lu + LOCK_WINDOW);
    if ($ni >= LOCK_MAX_IP)   $until = max($until, (int)$li + LOCK_WINDOW);
    return max(0, $until - time());
}

// ─── TOTP (RFC 6238, SHA1, 6 digits, 30 s) ──────────────────────────

function b32_encode(string $bin): string {
    $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($bin) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    $out = '';
    foreach (str_split($bits, 5) as $chunk) $out .= $alpha[bindec(str_pad($chunk, 5, '0'))];
    return $out;
}

function b32_decode(string $b32): string {
    $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split(strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $b32))) as $c) {
        $bits .= str_pad(decbin(strpos($alpha, $c)), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) if (strlen($byte) === 8) $out .= chr(bindec($byte));
    return $out;
}

function totp_new_secret(): string {
    return b32_encode(random_bytes(20));
}

function totp_at(string $secret_b32, int $step): string {
    $h = hash_hmac('sha1', pack('N2', 0, $step), b32_decode($secret_b32), true);
    $o = ord($h[19]) & 0x0f;
    $n = ((ord($h[$o]) & 0x7f) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
    return str_pad((string)($n % 1000000), 6, '0', STR_PAD_LEFT);
}

/** Returns the matched time-step (> $last_step, to block replay) or 0. Accepts ±1 step of clock drift. */
function totp_verify(string $secret_b32, string $code, int $last_step = 0): int {
    $code = preg_replace('/\D/', '', $code);
    if (strlen($code) !== 6) return 0;
    $now = intdiv(time(), 30);
    for ($w = -1; $w <= 1; $w++) {
        $step = $now + $w;
        if ($step > $last_step && hash_equals(totp_at($secret_b32, $step), $code)) return $step;
    }
    return 0;
}

function totp_uri(string $user, string $secret): string {
    $issuer = brand_admin();
    return 'otpauth://totp/' . rawurlencode($issuer . ':' . $user) . '?secret=' . $secret
         . '&issuer=' . rawurlencode($issuer) . '&algorithm=SHA1&digits=6&period=30';
}

function qr_svg(string $text): string {
    $out = [];
    exec('/usr/bin/qrencode -t SVG -m 2 -s 6 -o - ' . escapeshellarg($text) . ' 2>/dev/null', $out, $rc);
    $svg = implode("\n", $out);
    if ($rc !== 0 || strpos($svg, '<svg') === false) return '';
    return substr($svg, strpos($svg, '<svg'));   // drop XML prolog
}

// ─── 2FA storage + recovery codes ───────────────────────────────────

function twofa_get(string $user): ?array {
    $st = ep_db()->prepare('SELECT * FROM admin_2fa WHERE username = ? AND enabled = 1');
    $st->execute([$user]);
    return $st->fetch() ?: null;
}

function recovery_generate(): array {
    $alpha = 'abcdefghjkmnpqrstuvwxyz23456789';
    $codes = [];
    for ($i = 0; $i < 8; $i++) {
        $c = '';
        for ($j = 0; $j < 10; $j++) $c .= $alpha[random_int(0, strlen($alpha) - 1)];
        $codes[] = substr($c, 0, 5) . '-' . substr($c, 5);
    }
    return $codes;
}

function recovery_hashes(array $codes): string {
    return json_encode(array_map(fn($c) => password_hash($c, PASSWORD_DEFAULT), $codes));
}

/** Consumes a recovery code if valid. */
function recovery_use(string $user, string $code): bool {
    $row = twofa_get($user);
    if (!$row) return false;
    $code = strtolower(trim($code));
    if (!preg_match('/^[a-z0-9]{5}-[a-z0-9]{5}$/', $code)) return false;
    $hashes = json_decode((string)$row['recovery'], true) ?: [];
    foreach ($hashes as $i => $h) {
        if (password_verify($code, $h)) {
            unset($hashes[$i]);
            ep_db()->prepare('UPDATE admin_2fa SET recovery = ?, updated = NOW() WHERE username = ?')
                   ->execute([json_encode(array_values($hashes)), $user]);
            return true;
        }
    }
    return false;
}

function recovery_left(string $user): int {
    $row = twofa_get($user);
    return $row ? count(json_decode((string)$row['recovery'], true) ?: []) : 0;
}

/** Final step of a successful login. */
function login_finish(string $user, string $how): void {
    session_regenerate_id(true);
    unset($_SESSION['preauth'], $_SESSION['enroll_secret'], $_SESSION['show_recovery']);
    $_SESSION['admin_user']  = $user;
    $_SESSION['last_active'] = time();
    $_SESSION['csrf_token']  = bin2hex(random_bytes(32));
    login_record($user, '2fa', true);
    audit('login', $user, ['method' => $how], 'ok', 'Signed in', $user);
    alert_event('panel-login', 'info', "Panel sign-in: $user from " . client_ip(), "Method: $how", 'panel-login:' . $user . ':' . client_ip());
}
