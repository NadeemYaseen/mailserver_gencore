<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Shared helpers for Last Login / Activity / Mail Log / Sending Limits / Access Control.
 */
require_once __DIR__ . '/ext-config.php';

function tool_exec(array $args): array {
    $cmd = 'sudo -n ' . escapeshellarg(EXT_TOOL);
    foreach ($args as $a) {
        $cmd .= ' ' . escapeshellarg((string)$a);
    }
    $output = [];
    exec($cmd . ' 2>/dev/null', $output, $rc);
    $data = json_decode(implode("\n", $output), true);
    if (!is_array($data)) {
        return ['ok' => false, 'error' => 'Helper returned no data (rc=' . $rc . ').'];
    }
    return $data;
}

/** Sending-limit tables (emailpanel.throttle, emailpanel.throttle_tracking; moved from iredapd in F-05). */
function apd_db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO('mysql:host=127.0.0.1;port=3306;dbname=emailpanel;charset=utf8mb4', APD_DB_USER, APD_DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }
    return $pdo;
}

function fmt_ts(?int $ts): string {
    if (!$ts) return '—';
    return date(date('Y', $ts) === date('Y') ? 'd M H:i' : 'd M Y', $ts);
}

function fmt_ago(?int $ts): string {
    if (!$ts) return 'never';
    $d = time() - $ts;
    if ($d < 60)     return 'just now';
    if ($d < 3600)   return floor($d / 60) . ' min ago';
    if ($d < 86400)  return floor($d / 3600) . ' h ago';
    if ($d < 86400 * 60) return floor($d / 86400) . ' days ago';
    return floor($d / 86400 / 30) . ' months ago';
}

function valid_email(string $e): bool {
    return (bool)preg_match('/^[A-Za-z0-9._%+=-]{1,64}@[A-Za-z0-9.-]{1,190}\.[A-Za-z]{2,24}$/', $e);
}

/** Validate "1.2.3.4, 10.0.0.0/8 2001:db8::/32" -> normalized comma list, or null on error. */
function normalize_nets(string $raw, ?string &$bad = null): ?string {
    $out = [];
    foreach (preg_split('/[\s,;]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY) as $tok) {
        $ip = $tok; $len = null;
        if (strpos($tok, '/') !== false) {
            [$ip, $len] = explode('/', $tok, 2);
            if (!ctype_digit($len)) { $bad = $tok; return null; }
            $len = (int)$len;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            if ($len !== null && ($len < 0 || $len > 32)) { $bad = $tok; return null; }
        } elseif (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            if ($len !== null && ($len < 0 || $len > 128)) { $bad = $tok; return null; }
        } else {
            $bad = $tok; return null;
        }
        $out[] = $len === null ? $ip : "$ip/$len";
    }
    return implode(',', array_unique($out));
}

function days_select(int $cur, string $name = 'days'): string {
    $opts = [1 => 'Last 24 hours', 3 => 'Last 3 days', 7 => 'Last 7 days', 14 => 'Last 14 days', 35 => 'All (~5 weeks)'];
    $s = '<select name="' . h($name) . '">';
    foreach ($opts as $v => $l) {
        $s .= '<option value="' . $v . '"' . ($v === $cur ? ' selected' : '') . '>' . h($l) . '</option>';
    }
    return $s . '</select>';
}

function status_badge(string $status): string {
    $map = ['sent' => 'badge-ok', 'delivered' => 'badge-ok', 'deferred' => 'badge-neutral',
            'bounced' => 'badge-off', 'expired' => 'badge-off', 'rejected' => 'badge-off'];
    return '<span class="badge ' . ($map[$status] ?? 'badge-neutral') . '">' . h($status) . '</span>';
}

function ext_styles(): void { ?>
<style>
.x-mono { font-family: ui-monospace, Menlo, Consolas, monospace; }
.x-small { font-size: 12px; }
.x-tools { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
.x-tools input[type=text], .x-tools input[type=search], .x-tools input[type=number], .x-tools select { padding: 7px 10px; }
.x-tools input[type=number] { width: 110px; }
.x-det summary { cursor: pointer; font-size: 12px; }
.x-det pre { white-space: pre-wrap; word-break: break-all; font-size: 11px; background: rgba(127,127,127,.08);
             padding: 8px; border-radius: 6px; margin: 6px 0 0; max-width: 760px; }
.x-rcpt { display: block; margin: 2px 0; }
.x-warn { color: #b45309; }
.x-bad { color: #b91c1c; }
.x-hint { font-size: 12px; opacity: .75; margin: 4px 0 0; }
.x-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 10px; }
.x-grid label { display: flex; gap: 8px; align-items: flex-start; padding: 10px; border: 1px solid rgba(127,127,127,.25); border-radius: 8px; }
.x-grid label small { display: block; opacity: .7; }
textarea.x-nets { width: 100%; min-height: 70px; font-family: ui-monospace, Menlo, Consolas, monospace; padding: 8px; }
.table td, .table th { vertical-align: top; }
</style>
<?php }
