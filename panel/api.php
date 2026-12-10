<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/** JSON endpoints for the front end (session-authenticated, read-only). */
require_once __DIR__ . '/lib2.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (empty($_SESSION['admin_user']) || (isset($_SESSION['last_active']) && time() - $_SESSION['last_active'] > SESSION_LIFETIME)) { http_response_code(401); echo '{"error":"signed out"}'; exit; }
$SCOPE = panel_scope();
if ($SCOPE === []) { http_response_code(403); echo '{"error":"no access"}'; exit; }
// domain admins: only charts of their own mailboxes / domains
if ($SCOPE !== null && ($_GET['a'] ?? '') === 'series') {
    $c0 = (string)($_GET['c'] ?? ''); $u0 = strtolower((string)($_GET['u'] ?? '')); $d0 = strtolower((string)($_GET['d'] ?? ''));
    $ok0 = ($c0 === 'mbox' || $c0 === 'storage') && (($u0 !== '' && can_domain(substr(strrchr($u0, '@') ?: '', 1))) || ($u0 === '' && $d0 !== '' && $c0 === 'storage' && can_domain($d0)));
    if (!$ok0) { http_response_code(403); echo '{"error":"not allowed"}'; exit; }
}
$a = $_GET['a'] ?? '';
if ($a === 'flow') {
    // C-11 live mail-flow ribbon (dashboard): the newest events of the Mail Log index (refreshed every 2 minutes), plus
    // data protection stops; global admins only (it names senders and recipients of every domain)
    if ($SCOPE !== null) { http_response_code(403); echo '{"error":"not allowed"}'; exit; }
    $since = max(time() - 86400, (int)($_GET['since'] ?? 0));
    $pdo = ep_db(); $ev = [];
    $st = $pdo->prepare("SELECT r.ts, r.status, r.relay, r.rcpt, q.sender, q.sasl, q.subject, q.root FROM mx_r r JOIN mx_q q ON q.qid = r.qid
        WHERE r.ts > ? AND r.hop = 0 ORDER BY r.ts DESC LIMIT 40");
    $st->execute([$since]);
    foreach ($st->fetchAll() as $r) {
        $k = $r['status'] === 'sent' ? ($r['relay'] === 'dovecot' || str_contains((string)$r['relay'], 'dovecot') ? 'in' : 'out') : ($r['status'] === 'deferred' ? 'defer' : 'bounce');
        $ev[] = ['ts' => (int)$r['ts'], 'k' => $k, 'from' => $r['sasl'] ?: $r['sender'], 'to' => $r['rcpt'], 's' => mb_strimwidth((string)$r['subject'], 0, 60, '…'), 'q' => $r['root']];
    }
    $st = $pdo->prepare('SELECT ts, sender, rcpt, reason FROM mx_rej WHERE ts > ? ORDER BY ts DESC LIMIT 20');
    $st->execute([$since]);
    foreach ($st->fetchAll() as $r) $ev[] = ['ts' => (int)$r['ts'], 'k' => 'refused', 'from' => $r['sender'], 'to' => $r['rcpt'], 's' => mb_strimwidth((string)$r['reason'], 0, 60, '…'), 'q' => ''];
    try {
        $st = $pdo->prepare("SELECT ts, mode, sender, rcpts, rule_name FROM dlp_incidents WHERE ts > ? AND mode IN ('block', 'hold', 'junk') ORDER BY ts DESC LIMIT 10");
        $st->execute([$since]);
        foreach ($st->fetchAll() as $r) $ev[] = ['ts' => (int)$r['ts'], 'k' => 'dlp', 'from' => $r['sender'], 'to' => explode(',', (string)$r['rcpts'])[0], 's' => $r['rule_name'] . ' (' . $r['mode'] . ')', 'q' => ''];
    } catch (PDOException $e) {}
    usort($ev, fn($x, $y) => $y['ts'] <=> $x['ts']);
    echo json_encode(['now' => time(), 'events' => array_slice($ev, 0, 40)]);
    exit;
}
if ($a === 'search') {
    $q = trim((string)($_GET['q'] ?? ''));
    if (mb_strlen($q) < 2) { echo '{}'; exit; }
    $like = '%' . addcslashes(strtolower($q), '%_\\') . '%';
    $st = db()->prepare("SELECT m.username, m.name, m.active, GREATEST(COALESCE(l.imap,0),COALESCE(l.pop3,0)) last_login FROM mailbox m
        LEFT JOIN last_login l ON l.username = m.username WHERE LOWER(m.username) LIKE ? OR LOWER(m.name) LIKE ? ORDER BY m.active DESC, m.username LIMIT 8");
    $st->execute([$like, $like]);
    $rowsm = array_filter($st->fetchAll(), fn($m) => can_domain(substr(strrchr($m['username'], '@') ?: '', 1)));
    $mbs = array_values(array_map(function ($m) { [$s, $c] = mb_state($m); return ['u' => $m['username'], 'n' => $m['name'], 's' => $s, 'c' => $c]; }, $rowsm));
    $ds = db()->prepare('SELECT domain FROM domain WHERE domain LIKE ? LIMIT 5'); $ds->execute([$like]);
    echo json_encode(['mailboxes' => $mbs, 'domains' => array_values(array_filter($ds->fetchAll(PDO::FETCH_COLUMN), 'can_domain'))]);
    exit;
}
if ($a === 'series' && ($_GET['c'] ?? '') === 'dmarc') {
    // DMARC aggregate reports per day: messages passing / failing DMARC (optionally one domain)
    $days = ['30d' => 30, '90d' => 90, '365d' => 365][$_GET['r'] ?? ''] ?? 30;
    $dm = strtolower(trim((string)($_GET['d'] ?? '')));
    $OFF = (int)date('Z'); $from = intdiv(time() - $days * 86400 + $OFF, 86400) * 86400 - $OFF;
    $x = []; for ($t = $from; $t <= time(); $t += 86400) $x[$t] = 0;
    $w = 'date_end > ?' . ($dm !== '' ? ' AND domain = ?' : '');
    $st = ep_db()->prepare("SELECT FLOOR((date_end - 1 + $OFF) / 86400) * 86400 - $OFF b, SUM(IF(dkim_eval = 'pass' OR spf_eval = 'pass', cnt, 0)) ok,
        SUM(IF(dkim_eval <> 'pass' AND spf_eval <> 'pass', cnt, 0)) bad FROM dmarc_rec WHERE $w GROUP BY b");
    $st->execute($dm !== '' ? [$from, $dm] : [$from]);
    $ok = $x; $bad = $x;
    foreach ($st as $r) if (isset($x[(int)$r['b']])) { $ok[(int)$r['b']] = (int)$r['ok']; $bad[(int)$r['b']] = (int)$r['bad']; }
    echo json_encode(['x' => array_map(fn($t) => $t * 1000, array_keys($x)), 'bucket' => 86400, 'range' => $days . 'd',
        'series' => [['name' => 'Passed DMARC', 'key' => 'out', 'type' => 'bar', 'data' => array_values($ok), 'total' => array_sum($ok)],
                     ['name' => 'Failed DMARC', 'key' => 'rej', 'type' => 'bar', 'data' => array_values($bad), 'total' => array_sum($bad)]]]);
    exit;
}
if ($a === 'series' && ($_GET['c'] ?? '') === 'storage') {
    // daily storage history (emailpanel.mb_usage, recorded hourly since 20 Nov 2026) for one mailbox (u) or a domain (d)
    $days = ($_GET['r'] ?? '') === '90d' ? 90 : (($_GET['r'] ?? '') === '365d' ? 365 : 30);
    $u = strtolower(trim((string)($_GET['u'] ?? ''))); $dm = strtolower(trim((string)($_GET['d'] ?? '')));
    if ($u !== '') {
        $ok = db()->prepare('SELECT 1 FROM mailbox WHERE username = ?'); $ok->execute([$u]);
        if (!$ok->fetchColumn()) { http_response_code(404); echo '{"error":"no such mailbox"}'; exit; }
        $st = ep_db()->prepare('SELECT day, bytes FROM mb_usage WHERE username = ? AND day > CURDATE() - INTERVAL ? DAY'); $st->execute([$u, $days]);
    } else {
        $ok = db()->prepare('SELECT 1 FROM domain WHERE domain = ?'); $ok->execute([$dm]);
        if (!$ok->fetchColumn()) { http_response_code(404); echo '{"error":"no such domain"}'; exit; }
        $st = ep_db()->prepare('SELECT day, SUM(bytes) bytes FROM mb_usage WHERE domain = ? AND day > CURDATE() - INTERVAL ? DAY GROUP BY day'); $st->execute([$dm, $days]);
    }
    $have = []; foreach ($st as $r) $have[$r['day']] = (int)$r['bytes'];
    $x = []; $data = [];
    for ($i = $days - 1; $i >= 0; $i--) { $day = date('Y-m-d', strtotime("-$i day")); $x[] = strtotime($day) * 1000; $data[] = $have[$day] ?? null; }
    $vals = array_values(array_filter($data, fn($v) => $v !== null));
    $first = ep_db()->query('SELECT MIN(day) FROM mb_usage')->fetchColumn();
    $chg = count($vals) > 1 ? end($vals) - $vals[0] : null;
    echo json_encode(['x' => $x, 'bucket' => 86400, 'range' => $days . 'd', 'unit' => 'bytes',
        'note' => ($first && strtotime($first) > time() - $days * 86400 ? 'History is recorded from ' . date('j M Y', strtotime($first)) . '; the line fills in day by day.' : ''),
        'series' => [['name' => 'Storage now', 'key' => 'sto', 'type' => 'area', 'data' => $data, 'total' => $vals ? end($vals) : 0, 'change' => $chg]]]);
    exit;
}
if ($a === 'series') {
    // chart data: c = flow | failed | mbox, r = 24h | 7d | 30d | 90d, u = mailbox (for mbox)
    $ranges = ['24h' => [86400, 3600], '7d' => [7 * 86400, 3 * 3600], '30d' => [30 * 86400, 86400], '90d' => [90 * 86400, 86400]];
    $c = (string)($_GET['c'] ?? ''); $r = (string)($_GET['r'] ?? '24h');
    if (!isset($ranges[$r]) || !in_array($c, ['flow', 'failed', 'mbox'], true)) { http_response_code(400); echo '{"error":"bad chart"}'; exit; }
    [$span, $B] = $ranges[$r];
    $OFF = (int)date('Z');                                     // buckets line up with local hours / midnights
    $now = time();
    $start = intdiv($now - $span + $OFF, $B) * $B - $OFF;
    $x = []; for ($t = $start; $t <= $now; $t += $B) $x[$t] = 0;
    $bk = "FLOOR((ts + $OFF) / $B) * $B - $OFF";
    $pdo = ep_db();
    $fill = function (string $sql, array $args, array $cols) use ($pdo, $x) {
        $out = array_fill_keys($cols, $x);
        $st = $pdo->prepare($sql); $st->execute($args);
        foreach ($st as $row) { $b = (int)$row['b']; if (!isset($x[$b])) continue; foreach ($cols as $c) $out[$c][$b] = (int)$row[$c]; }
        return array_map('array_values', $out);
    };
    $series = [];
    if ($c === 'flow') {
        $f = $fill("SELECT $bk b, SUM(hop=0 AND status='sent' AND relay='dovecot') i,
                SUM(hop=0 AND status='sent' AND relay<>'dovecot' AND relay NOT LIKE 'mlmmj%') o,
                SUM(hop=0 AND status IN ('bounced','expired')) bn FROM mx_r WHERE ts >= ? GROUP BY b", [$start], ['i', 'o', 'bn']);
        $j = $fill("SELECT $bk b, COUNT(*) rj FROM mx_rej WHERE ts >= ? GROUP BY b", [$start], ['rj']);
        $series = [['name' => 'Received', 'key' => 'in', 'type' => 'area', 'data' => $f['i']], ['name' => 'Sent out', 'key' => 'out', 'type' => 'area', 'data' => $f['o']],
                   ['name' => 'Refused', 'key' => 'rej', 'type' => 'line', 'data' => $j['rj']], ['name' => 'Bounced', 'key' => 'bnc', 'type' => 'line', 'data' => $f['bn']]];
    } elseif ($c === 'failed') {
        $f = $fill("SELECT $bk b, SUM(proto='imap') imap, SUM(proto='pop3') pop3, SUM(proto='smtp') smtp, SUM(proto NOT IN ('imap','pop3','smtp')) other
                FROM lg WHERE ok = 0 AND ts >= ? GROUP BY b", [$start], ['imap', 'pop3', 'smtp', 'other']);
        foreach (['imap' => 'IMAP (phones, Outlook)', 'pop3' => 'POP3', 'smtp' => 'Sending (SMTP)', 'other' => 'Other'] as $k => $n)
            if ($k !== 'other' || array_sum($f[$k])) $series[] = ['name' => $n, 'key' => $k, 'type' => 'bar', 'data' => $f[$k]];
    } else {
        $u = strtolower(trim((string)($_GET['u'] ?? '')));
        $ok = db()->prepare('SELECT 1 FROM mailbox WHERE username = ?'); $ok->execute([$u]);
        if (!$ok->fetchColumn()) { http_response_code(404); echo '{"error":"no such mailbox"}'; exit; }
        $rc = $fill("SELECT $bk b, COUNT(*) i FROM mx_r WHERE rcpt = ? AND hop = 0 AND status = 'sent' AND relay = 'dovecot' AND ts >= ? GROUP BY b", [$u, $start], ['i']);
        $sn = $fill("SELECT $bk b, COUNT(*) o FROM mx_q WHERE (sasl = ? OR sender = ?) AND qid = root AND ts >= ? GROUP BY b", [$u, $u, $start], ['o']);
        $lgn = $fill("SELECT $bk b, SUM(ok=1) good, SUM(ok=0) bad FROM lg WHERE user = ? AND ts >= ? GROUP BY b", [$u, $start], ['good', 'bad']);
        $series = [['name' => 'Received', 'key' => 'in', 'type' => 'bar', 'data' => $rc['i']], ['name' => 'Sent', 'key' => 'out', 'type' => 'bar', 'data' => $sn['o']],
                   ['name' => 'Failed sign-ins', 'key' => 'rej', 'type' => 'line', 'data' => $lgn['bad']]];
    }
    foreach ($series as &$s) $s['total'] = array_sum($s['data']); unset($s);
    echo json_encode(['x' => array_map(fn($t) => $t * 1000, array_keys($x)), 'bucket' => $B, 'range' => $r, 'series' => $series]);
    exit;
}
http_response_code(400);
echo '{"error":"unknown action"}';
