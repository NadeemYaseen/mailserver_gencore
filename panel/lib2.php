<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Email Panel 2.0 shared library: index search, metrics, mailbox helpers.
 * Business logic (DB, auth, CSRF, password hashing, mailbox CRUD) comes from the v1 panel's functions.php.
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/ext-lib.php';

const P2_SERVICES = [
    'imap'   => ['IMAP', 'Phones, Outlook and webmail read mail', ['enableimap', 'enableimapsecured', 'enableimaptls']],
    'pop3'   => ['POP3', 'Old-style download to one PC', ['enablepop3', 'enablepop3secured', 'enablepop3tls']],
    'smtp'   => ['Sending', 'Send mail from any app, including webmail', ['enablesmtp', 'enablesmtpsecured']],
    'filter' => ['Mail filters', 'Webmail filter and forwarding rules', ['enablemanagesieve', 'enablemanagesievesecured', 'enablesieve', 'enablesievesecured', 'enablesievetls']],
];

/** What each fail2ban jail protects, in plain words. */
const P2_JAILS = [
    'sshd'            => ['Server login (SSH)', 'Password guessing on the server\'s admin login'],
    'dovecot'         => ['Mailbox sign-in', 'Wrong passwords on IMAP / POP3 (phones, Outlook)'],
    'postfix'         => ['Sending sign-in', 'Wrong passwords on SMTP and abusive mail servers'],
    'nginx-http-auth' => ['Web password prompts', 'Wrong passwords on protected web pages'],
    'pregreet'        => ['Spam bots', 'Servers that talk before being greeted (a spam-bot trait)'],
    'zcom-mail'       => ['Webmail sign-in', 'Wrong passwords on GenCore Mail (web app)'],
    'gencore-dav'     => ['Calendar & contacts sync', 'Wrong passwords on CalDAV / CardDAV (phones, Thunderbird)'],
];

function until2(?int $ts): string {
    if (!$ts) return '—';
    $d = $ts - time();
    if ($d <= 0) return 'expired';
    if ($d < 3600) return 'in ' . max(1, (int)floor($d / 60)) . ' min';
    if ($d < 86400) return 'in ' . (int)floor($d / 3600) . ' h';
    return 'in ' . (int)floor($d / 86400) . ' days';
}

function f2b_cached(): array {
    $c = '/var/cache/email-panel/f2b-status.json';
    $st = is_readable($c) ? json_decode((string)file_get_contents($c), true) : null;
    if (!is_array($st) || time() - filemtime($c) > 300) $st = tool_f2b_status();
    return is_array($st) ? $st : [];
}

function tool_f2b_status(): ?array {
    $d = controller_json('f2b', ['status']);
    return !empty($d['ok']) || isset($d['jails']) ? $d : null;
}

function metric(string $k): ?array {
    static $cache = [];
    if (!array_key_exists($k, $cache)) {
        $st = ep_db()->prepare('SELECT v, ts FROM metrics WHERE k = ?');
        $st->execute([$k]);
        $r = $st->fetch();
        $cache[$k] = $r ? ['v' => json_decode((string)$r['v'], true), 'ts' => (int)$r['ts']] : null;
    }
    return $cache[$k];
}

function domains_all(): array {
    return db()->query("SELECT d.domain, d.description, d.active,
        (SELECT COUNT(*) FROM mailbox m WHERE m.domain = d.domain) AS total,
        (SELECT COUNT(*) FROM mailbox m WHERE m.domain = d.domain AND m.active = 1) AS active_n,
        COALESCE((SELECT SUM(u.bytes) FROM used_quota u WHERE u.domain = d.domain), 0) AS bytes
        FROM domain d ORDER BY d.domain")->fetchAll();
}

function mailboxes_of(string $domain): array {
    $st = db()->prepare("SELECT m.*, COALESCE(u.bytes, 0) AS bytes, GREATEST(COALESCE(l.imap, 0), COALESCE(l.pop3, 0)) AS last_login
        FROM mailbox m LEFT JOIN used_quota u ON u.username = m.username LEFT JOIN last_login l ON l.username = m.username
        WHERE m.domain = ? ORDER BY m.username");
    $st->execute([$domain]);
    $rows = $st->fetchAll();
    $ips = [];
    foreach (ep_db()->query('SELECT username, ip, proto, ts, loc FROM last_ip') as $x) $ips[$x['username']] = $x;
    foreach ($rows as &$r) { $r['lastip'] = $ips[strtolower($r['username'])] ?? null; }
    return $rows;
}

function mb_row(string $user): ?array {
    $st = db()->prepare("SELECT m.*, COALESCE(u.bytes, 0) AS bytes, GREATEST(COALESCE(l.imap, 0), COALESCE(l.pop3, 0)) AS last_login,
        l.imap AS last_imap, l.pop3 AS last_pop3, l.lda AS last_lda
        FROM mailbox m LEFT JOIN used_quota u ON u.username = m.username LEFT JOIN last_login l ON l.username = m.username WHERE m.username = ?");
    $st->execute([$user]);
    $r = $st->fetch() ?: null;
    if ($r) {
        $q = ep_db()->prepare('SELECT ip, proto, ts, loc FROM last_ip WHERE username = ?');
        $q->execute([strtolower($user)]);
        $r['lastip'] = $q->fetch() ?: null;
    }
    return $r;
}

/** [label, pill-class] */
function mb_state(array $m): array {
    if (!(int)$m['active']) return ['Disabled', 'b'];
    $last = (int)($m['last_login'] ?? 0);
    if (!$last) return ['Never signed in', 'n'];
    if (time() - $last > 30 * 86400) return ['Idle 30+ days', 'w'];
    return ['Active', 'ok'];
}

function svc_state(array $row, string $key): ?bool {
    $vals = array_map(fn($c) => (int)($row[$c] ?? 0), P2_SERVICES[$key][2]);
    if (!in_array(0, $vals, true)) return true;
    if (!in_array(1, $vals, true)) return false;
    return null;
}

function svc_badges(array $row): string {
    $out = '<span class="svc">';
    foreach (['imap' => 'IMAP', 'pop3' => 'POP', 'smtp' => 'SEND', 'filter' => 'FILT'] as $k => $l) {
        $s = svc_state($row, $k);
        $out .= '<span class="' . ($s === true ? '' : ($s === false ? 'off' : 'part')) . '" title="' . h(P2_SERVICES[$k][0]) . '">' . $l . '</span>';
    }
    return $out . '</span>';
}

function fmt_size(int $bytes): string {
    if ($bytes >= 1073741824) return number_format($bytes / 1073741824, $bytes >= 10737418240 ? 0 : 1) . ' GB';
    if ($bytes >= 1048576) return number_format($bytes / 1048576) . ' MB';
    if ($bytes >= 1024) return number_format($bytes / 1024) . ' KB';
    return $bytes . ' B';
}

function ago2(?int $ts): string {
    if (!$ts) return 'never';
    $d = time() - $ts;
    if ($d < 0) return 'just now';
    if ($d < 120) return 'just now';
    if ($d < 3600) return floor($d / 60) . ' min ago';
    if ($d < 86400) return floor($d / 3600) . ' h ago';
    if ($d < 86400 * 60) return floor($d / 86400) . ' days ago';
    if ($d < 86400 * 365) return floor($d / 86400 / 30) . ' months ago';
    return number_format($d / 86400 / 365, 1) . ' years ago';
}

function quota_bar(int $bytes, int $quota_mb): string {
    if ($quota_mb <= 0) return '<span class="num">' . fmt_size($bytes) . '</span> <span class="muted small">no limit</span>';
    $p = min(100, (int)round($bytes / ($quota_mb * 1048576) * 100));
    $cls = $p >= 90 ? 'b' : ($p >= 75 ? 'w' : '');
    return '<div class="qbar"><div class="bar"><i class="' . $cls . '" style="width:' . $p . '%"></i></div><span class="num small muted">'
         . fmt_size($bytes) . ' / ' . fmt_size($quota_mb * 1048576) . '</span></div>';
}

function pill(string $text, string $cls = 'n'): string {
    return '<span class="pill ' . h($cls) . '">' . h($text) . '</span>';
}

function domain_policy(string $domain): array {
    $p = json_decode(ep_setting('policy:' . strtolower($domain), ''), true);
    return is_array($p) ? $p + ['svc' => [], 'nets' => ''] : ['svc' => ['imap' => 1, 'pop3' => 1, 'smtp' => 1, 'filter' => 1], 'nets' => ''];
}

// ─── indexed mail log ───────────────────────────────────────────────

/**
 * Search the 90-day index. Term: address, @domain/domain, IP, queue ID, or free text.
 * Returns ['messages' => [...], 'rejects' => [...], 'total' => n, 'ms' => elapsed].
 */
function mail_search(string $term, int $days, int $cap = 5000): array {
    $t0 = microtime(true);
    $pdo = ep_db();
    $raw = trim($term);
    $t = strtolower($raw);
    $cut = time() - $days * 86400;
    $roots = [];
    $add = function (PDOStatement $st) use (&$roots) { foreach ($st->fetchAll(PDO::FETCH_NUM) as $r) $roots[$r[0]] = max($roots[$r[0]] ?? 0, (int)$r[1]); };
    $rej_where = ''; $rej_args = [];
    if ($t === '') return ['messages' => [], 'rejects' => [], 'total' => 0, 'ms' => 0];
    $qid_like = (bool)preg_match('/^(?=.*\d)(?=.*[A-Za-z])[0-9A-Za-z]{10,20}$/', $raw);
    if ($t === '*') {   // all mail in the period (dashboard cards); newest first, capped
        $st = $pdo->prepare('SELECT root, ts FROM mx_q WHERE qid = root AND ts >= ? ORDER BY ts DESC LIMIT ' . $cap); $st->execute([$cut]); $add($st);
        $rej_where = '1 = 1'; $rej_args = [];
    } else
    if ($qid_like) {
        $st = $pdo->prepare('SELECT root, ts FROM mx_q WHERE root = (SELECT root FROM mx_q WHERE qid = ?) LIMIT 50'); $st->execute([$raw]); $add($st);
    }
    if ($roots) {
        // queue ID found
    } elseif (filter_var($t, FILTER_VALIDATE_IP)) {
        $st = $pdo->prepare('SELECT root, ts FROM mx_q WHERE client_ip = ? AND ts >= ? ORDER BY ts DESC LIMIT ' . $cap); $st->execute([$t, $cut]); $add($st);
        $rej_where = 'client_ip = ?'; $rej_args = [$t];
    } elseif (str_contains($t, '@') && !str_starts_with($t, '@')) {
        $st = $pdo->prepare('SELECT root, ts FROM mx_q WHERE (sender = ? OR sasl = ?) AND ts >= ? ORDER BY ts DESC LIMIT ' . $cap); $st->execute([$t, $t, $cut]); $add($st);
        $st = $pdo->prepare('SELECT q.root, r.ts FROM mx_r r JOIN mx_q q ON q.qid = r.qid WHERE r.rcpt = ? AND r.ts >= ? ORDER BY r.ts DESC LIMIT ' . $cap); $st->execute([$t, $cut]); $add($st);
        $rej_where = '(rcpt = ? OR sender = ?)'; $rej_args = [$t, $t];
    } elseif (preg_match('/^@?([a-z0-9-]+(\.[a-z0-9-]+)+)$/', $t, $mm)) {
        $d = $mm[1];
        $st = $pdo->prepare('SELECT root, ts FROM mx_q WHERE (sender_dom = ? OR sender_dom LIKE ?) AND ts >= ? ORDER BY ts DESC LIMIT ' . $cap); $st->execute([$d, '%.' . $d, $cut]); $add($st);
        $st = $pdo->prepare('SELECT q.root, r.ts FROM mx_r r JOIN mx_q q ON q.qid = r.qid WHERE (r.rcpt_dom = ? OR r.rcpt_dom LIKE ?) AND r.ts >= ? ORDER BY r.ts DESC LIMIT ' . $cap); $st->execute([$d, '%.' . $d, $cut]); $add($st);
        $rej_where = '(rcpt_dom = ? OR sender LIKE ?)'; $rej_args = [$d, '%@' . $d];
    } else {
        $like = '%' . addcslashes($t, '%_\\') . '%';
        $st = $pdo->prepare('SELECT root, ts FROM mx_q WHERE (sender LIKE ? OR sasl LIKE ? OR subject LIKE ? OR msgid LIKE ?) AND ts >= ? ORDER BY ts DESC LIMIT ' . $cap); $st->execute([$like, $like, $like, $like, $cut]); $add($st);
        $st = $pdo->prepare('SELECT q.root, r.ts FROM mx_r r JOIN mx_q q ON q.qid = r.qid WHERE r.rcpt LIKE ? AND r.ts >= ? ORDER BY r.ts DESC LIMIT ' . $cap); $st->execute([$like, $cut]); $add($st);
        $rej_where = '(rcpt LIKE ? OR sender LIKE ? OR reason LIKE ?)'; $rej_args = [$like, $like, $like];
    }
    arsort($roots);
    $roots = array_slice(array_keys($roots), 0, $cap);
    $msgs = [];
    foreach (array_chunk($roots, 500) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $qs = $pdo->prepare("SELECT * FROM mx_q WHERE root IN ($in) ORDER BY ts");
        $qs->execute($chunk);
        $qrows = $qs->fetchAll();
        $byqid = [];
        foreach ($qrows as $q) $byqid[$q['qid']] = $q;
        $rr = [];
        if ($byqid) {
            $in2 = implode(',', array_fill(0, count($byqid), '?'));
            $rs = $pdo->prepare("SELECT * FROM mx_r WHERE qid IN ($in2)");
            $rs->execute(array_keys($byqid));
            $rr = $rs->fetchAll();
        }
        foreach ($qrows as $q) {
            $root = $q['root'];
            if (!isset($msgs[$root])) {
                $msgs[$root] = ['root' => $root, 'qids' => [], 'time' => (int)$q['ts'], 'from' => '', 'sasl' => '', 'client' => '', 'client_ip' => '',
                                'subject' => '', 'verdict' => '', 'message_id' => '', 'size' => 0, 'rcpt' => []];
            }
            $m = &$msgs[$root];
            $m['qids'][] = $q['qid'];
            $m['time'] = min($m['time'], (int)$q['ts']);
            if ($m['from'] === '' && $q['sender'] !== '') $m['from'] = $q['sender'];
            if ($q['sasl'] !== '') $m['sasl'] = $q['sasl'];
            if ($q['client'] !== '' && ($m['client'] === '' || !in_array($q['client_ip'], ['127.0.0.1', '::1'], true))) {
                if ($m['client'] === '' || in_array($m['client_ip'], ['127.0.0.1', '::1', ''], true)) { $m['client'] = $q['client']; $m['client_ip'] = $q['client_ip']; }
            }
            foreach (['subject' => 'subject', 'verdict' => 'verdict', 'message_id' => 'msgid'] as $k => $col) if ($m[$k] === '' && $q[$col] !== '') $m[$k] = $q[$col];
            $m['size'] = max($m['size'], (int)$q['size']);
            unset($m);
        }
        foreach ($rr as $r) {
            $root = $byqid[$r['qid']]['root'] ?? null;
            if ($root === null) continue;
            $cur = $msgs[$root]['rcpt'][$r['rcpt']] ?? null;
            $hop = (int)$r['hop'];
            if ($cur === null || ($cur['hop'] && !$hop) || ($cur['hop'] === $hop && (int)$r['ts'] >= $cur['time'])) {
                $msgs[$root]['rcpt'][$r['rcpt']] = ['to' => $r['rcpt'], 'status' => $r['status'], 'dsn' => $r['dsn'], 'relay' => $r['relay'],
                                                    'detail' => $r['detail'], 'time' => (int)$r['ts'], 'hop' => $hop];
            }
        }
    }
    foreach ($msgs as &$m) {
        $m['rcpt'] = array_values($m['rcpt']);
        usort($m['rcpt'], fn($a, $b) => strcmp($a['to'], $b['to']));
        if ($m['from'] === '') $m['from'] = $m['qids'] ? '' : '';
        if ($m['sasl'] !== '') $m['via'] = 'sent by ' . $m['sasl'];
        elseif ($m['client'] === '' || in_array($m['client_ip'], ['127.0.0.1', '::1'], true)) $m['via'] = 'local / system';
        else $m['via'] = 'received from ' . $m['client'];
    }
    unset($m);
    $msgs = array_values($msgs);
    usort($msgs, fn($a, $b) => $b['time'] <=> $a['time']);
    $rejects = [];
    if ($rej_where !== '') {
        $rs = $pdo->prepare("SELECT ts, client, client_ip, sender, rcpt, reason FROM mx_rej WHERE $rej_where AND ts >= ? ORDER BY ts DESC LIMIT 2000");
        $rs->execute(array_merge($rej_args, [$cut]));
        $rejects = $rs->fetchAll();
    }
    return ['messages' => $msgs, 'rejects' => $rejects, 'total' => count($msgs), 'ms' => (int)round((microtime(true) - $t0) * 1000)];
}

/** Filters shared by the Mail Log page and the mailbox Mail log tab. */
function mail_filter(array $msgs, string $term, string $dir, string $status, bool $noauto, string $text): array {
    $ql = strtolower(ltrim(trim($term), '@'));
    $tl = strtolower(trim($text));
    $auto = '/^(undeliver|delivery status notification|mail delivery failed|returned mail|warning: message|delivery delayed|delayed mail|failure notice|auto(matic)?[ -]?reply|\[auto-reply\]|auto:|out of office|automatic reply|your message was rejected)/i';
    $want = fn(string $s): bool => match ($status) {
        'delivered' => $s === 'sent', 'deferred' => $s === 'deferred', 'bounced' => in_array($s, ['bounced', 'expired'], true),
        'rejected' => $s === 'rejected', 'failed' => in_array($s, ['bounced', 'expired', 'rejected'], true), 'problem' => $s !== 'sent', default => true };
    $out = [];
    foreach ($msgs as $m) {
        $from_hit = $ql !== '' && str_contains(strtolower($m['from'] . ' ' . $m['sasl'] . ' ' . $m['client']), $ql);
        $rc = $m['rcpt'];
        if ($ql === '*') {   // all mail: received = delivered into a mailbox here, sent = handed to another server
            $local = fn($r) => $r['relay'] === 'dovecot' || str_starts_with((string)$r['relay'], 'mlmmj');
            if ($dir === 'received') { $rc = array_values(array_filter($rc, $local)); if (!$rc) continue; }
            elseif ($dir === 'sent') { $rc = array_values(array_filter($rc, fn($r) => !$local($r) && $r['status'] !== 'rejected')); if (!$rc) continue; }
        }
        elseif ($dir === 'received') { $rc = array_values(array_filter($rc, fn($r) => str_contains(strtolower($r['to']), $ql))); if (!$rc) continue; }
        elseif ($dir === 'sent' && !$from_hit) continue;
        if ($status !== 'any') { $rc = array_values(array_filter($rc, fn($r) => $want($r['status']))); if (!$rc) continue; }
        if ($noauto) {
            $f = strtolower($m['from']);
            if ($f === '' || str_starts_with($f, 'mailer-daemon@') || str_starts_with($f, 'postmaster@') || preg_match($auto, (string)$m['subject'])) continue;
        }
        if ($tl !== '' && !str_contains(strtolower($m['subject'] . ' ' . $m['from'] . ' ' . implode(' ', array_column($m['rcpt'], 'to'))), $tl)) continue;
        $m['rcpt'] = $rc;
        $out[] = $m;
    }
    return $out;
}

function status_pill(string $s): string {
    $map = ['sent' => ['Delivered', 'ok'], 'deferred' => ['Deferred', 'w'], 'bounced' => ['Bounced', 'b'], 'expired' => ['Expired', 'b'], 'rejected' => ['Rejected', 'b']];
    [$l, $c] = $map[$s] ?? [$s, 'n'];
    return pill($l, $c);
}

/** Renders a mail result table (used by Mail Log and the mailbox tab). */
function render_mail_table(array $rows): string {
    ob_start(); ?>
    <div class="tablewrap"><table class="t">
      <thead><tr><th>Time</th><th>From</th><th>To · result</th><th>Subject</th><th>Via</th></tr></thead><tbody>
      <?php foreach ($rows as $m): ?>
      <tr>
        <td class="num nowrap"><?= h(date('d M H:i', $m['time'])) ?></td>
        <td class="small wrapany"><?= h($m['from'] ?: '<> (bounce)') ?></td>
        <td class="small">
          <?php foreach ($m['rcpt'] as $r): ?><div class="rc"><?= status_pill($r['status']) ?> <span class="wrapany"><?= h($r['to']) ?></span></div><?php endforeach; ?>
          <?php if (!$m['rcpt']): ?><span class="muted">in progress</span><?php endif; ?>
          <details class="det"><summary>details</summary><pre><?php
            echo h('Queue IDs : ' . implode(' > ', $m['qids'])) . "\n" . h('Message-ID: ' . ($m['message_id'] ?: '—')) . "\n" . h('Size      : ' . fmt_size((int)$m['size'])) . "\n";
            if ($m['verdict']) echo h('Scanner   : ' . $m['verdict']) . "\n";
            foreach ($m['rcpt'] as $r) echo "\n" . h($r['to'] . '  [' . $r['status'] . ' ' . $r['dsn'] . '] ' . date('d M H:i:s', $r['time'])) . "\n" . ($r['relay'] ? h('  relay: ' . $r['relay']) . "\n" : '') . h('  ' . $r['detail']) . "\n";
          ?></pre><?php if (is_global_admin()): ?><a class="small" href="trace.php?q=<?= h(urlencode($m['root'])) ?>">Full trace with log lines →</a><?php endif; ?></details>
        </td>
        <td class="small"><?= h($m['subject'] ?: '—') ?></td>
        <td class="small muted"><?= h($m['via']) ?></td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$rows): ?><tr><td colspan="5" class="muted">No messages match.</td></tr><?php endif; ?>
      </tbody></table></div>
    <?php return (string)ob_get_clean();
}

function csv_out(string $filename, array $header, iterable $rows): void {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9@._-]/', '_', $filename) . '"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, $header);
    foreach ($rows as $r) fputcsv($o, $r);
    fclose($o);
    exit;
}

/** True if $ip is inside any of the CIDR ranges. */
function ip_in_nets(string $ip, array $nets): bool {
    $bin = @inet_pton($ip); if ($bin === false) return false;
    foreach ($nets as $n) {
        [$net, $len] = array_pad(explode('/', $n, 2), 2, null);
        $nb = @inet_pton($net); if ($nb === false || strlen($nb) !== strlen($bin)) continue;
        $len = $len === null ? strlen($nb) * 8 : (int)$len;
        $bytes = intdiv($len, 8); $bits = $len % 8;
        if (substr($bin, 0, $bytes) !== substr($nb, 0, $bytes)) continue;
        if ($bits && ((ord($bin[$bytes]) ^ ord($nb[$bytes])) & (0xFF << (8 - $bits)) & 0xFF)) continue;
        return true;
    }
    return false;
}

/** Random password without look-alike characters (same alphabet as the Generate buttons). */
function gen_password(int $len = 14): string {
    $p = pw_policy(); $len = max($len, $p['pw_min_length']);
    $a = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
    do {   // always passes the policy: one of each kind (and a symbol when four kinds are required)
        $o = '';
        for ($i = 0; $i < $len; $i++) $o .= $a[random_int(0, strlen($a) - 1)];
        if ($p['pw_kinds'] >= 4) $o[random_int(1, $len - 2)] = '-._!'[random_int(0, 3)];
    } while (!preg_match('/[a-z]/', $o) || !preg_match('/[A-Z]/', $o) || !preg_match('/[2-9]/', $o));
    return $o;
}

/** Create a mailbox the full way (domain access policy + standard folders filter). Returns '' on success or the reason. */
function create_mailbox_full(string $email, string $pass, string $name, string $d, int $quota): string {
    $email = strtolower(trim($email)); $local = strstr($email, '@', true);
    if (!str_ends_with($email, '@' . $d) || !preg_match('/^[a-z0-9]([a-z0-9._\-]*[a-z0-9])?$/', (string)$local)) return 'mailbox name: lowercase letters, numbers, dots and hyphens only';
    if (($pp = password_problem($email, $pass)) !== '') return rtrim(lcfirst($pp), '.');
    if (get_mailbox($email)) return 'already exists';
    if (!add_mailbox($email, $pass, $name, $d, max(0, $quota))) return 'could not create';
    $pol = domain_policy($d);
    $set = []; $vals = [];
    foreach (P2_SERVICES as $k => $sv) foreach ($sv[2] as $c) { $set[] = "`$c` = ?"; $vals[] = (int)!empty($pol['svc'][$k] ?? 1); }
    $set[] = 'allow_nets = ?'; $vals[] = $pol['nets'] !== '' ? $pol['nets'] : null; $vals[] = $email;
    db()->prepare('UPDATE mailbox SET ' . implode(', ', $set) . ' WHERE username = ?')->execute($vals);
    tool_exec(['folders-apply', $email]);
    return '';
}

/** Domain admins: keep only mail that involves their domains, and hide recipients in our OTHER hosted domains. */
function scope_messages(array $msgs): array {
    $S = panel_scope(); if ($S === null) return $msgs;
    $local = array_map('strtolower', db()->query('SELECT domain FROM domain')->fetchAll(PDO::FETCH_COLUMN));
    $dom = fn($a) => strtolower(substr(strrchr((string)$a, '@') ?: '', 1));
    $out = [];
    foreach ($msgs as $m) {
        $mine = in_array($dom($m['from']), $S, true) || in_array($dom($m['sasl'] ?? ''), $S, true);
        foreach ($m['rcpt'] as $r) if (in_array($dom($r['to']), $S, true)) $mine = true;
        if (!$mine) continue;
        $m['rcpt'] = array_values(array_filter($m['rcpt'], fn($r) => in_array($dom($r['to']), $S, true) || !in_array($dom($r['to']), $local, true)));
        $out[] = $m;
    }
    return $out;
}
function scope_rejects(array $rej): array {
    $S = panel_scope(); if ($S === null) return $rej;
    $dom = fn($a) => strtolower(substr(strrchr((string)$a, '@') ?: '', 1));
    return array_values(array_filter($rej, fn($r) => in_array($dom($r['rcpt']), $S, true) || in_array($dom($r['sender']), $S, true)));
}

// ── DMARC (shared by dmarc.php and the weekly report) ──
/** The office networks (OFFICE_NETS in /etc/gencore/site.conf). */
define('OFFICE_NETS', SITE_OFFICE_NETS);
define('DMARC_OURS', array_map(fn($ip) => $ip . (strpos($ip, ':') !== false ? '/128' : '/32'), SITE_PUBLIC_IPS));
const DMARC_FWD = '/Google|Microsoft|Outlook|Yahoo|Oath|Zoho|Apple|iCloud|Mimecast|Proofpoint|Barracuda|Cisco|IronPort|Amazon|Fastmail|GMX|Yandex|mail\.ru/i';

/** One sending source (source_ip, src, n, ok) -> [class, label]: ok = our server, i = relayed and passes, w = forwarded, b = unknown. */
function dmarc_classify(array $r): array {
    if (ip_in_nets($r['source_ip'], DMARC_OURS)) return ['ok', 'Your mail server'];
    if ((int)$r['ok'] / max(1, (int)$r['n']) >= .95) return ['i', 'Relayed, passes'];
    if (preg_match(DMARC_FWD, (string)$r['src'])) return ['w', 'Forwarded (harmless)'];
    return ['b', 'Not authorised: check'];
}

/** DMARC totals for reports ending in [$from, $to): per domain, per class, unknown sources. */
function dmarc_summary(int $from, int $to): array {
    $pdo = ep_db(); $P = "(dkim_eval = 'pass' OR spf_eval = 'pass')";
    $st = $pdo->prepare("SELECT domain, SUM(cnt) n, SUM(IF($P, cnt, 0)) ok FROM dmarc_rec WHERE date_end > ? AND date_end <= ? GROUP BY domain ORDER BY domain");
    $st->execute([$from, $to]); $doms = $st->fetchAll();
    $st = $pdo->prepare("SELECT COUNT(DISTINCT rid) reps, COUNT(DISTINCT org) orgs FROM dmarc_rec WHERE date_end > ? AND date_end <= ?"); $st->execute([$from, $to]); $k = $st->fetch();
    $st = $pdo->prepare("SELECT source_ip, MAX(src) src, SUM(cnt) n, SUM(IF($P, cnt, 0)) ok, GROUP_CONCAT(DISTINCT header_from) hfrom, GROUP_CONCAT(DISTINCT disposition) disp
        FROM dmarc_rec WHERE date_end > ? AND date_end <= ? GROUP BY source_ip"); $st->execute([$from, $to]);
    $cls = ['ok' => 0, 'i' => 0, 'w' => 0, 'b' => 0]; $unknown = [];
    foreach ($st->fetchAll() as $r) { [$c, $l] = dmarc_classify($r); $cls[$c] += (int)$r['n']; if ($c === 'b') $unknown[] = $r; }
    usort($unknown, fn($a, $b) => (int)$b['n'] <=> (int)$a['n']);
    $n = (int)array_sum(array_column($doms, 'n')); $ok = (int)array_sum(array_column($doms, 'ok'));
    return ['n' => $n, 'ok' => $ok, 'rate' => $n ? $ok / $n * 100 : null, 'domains' => $doms, 'reports' => (int)$k['reps'], 'providers' => (int)$k['orgs'], 'cls' => $cls, 'unknown' => $unknown];
}

/**
 * Mail-DNS health for one domain from the indexer's 6-hourly 'dns' metric.
 * Returns rows: [key, label, published value, status ok|w|b|n, advice, suggested record(s)].
 */
function dns_assess(string $d, ?array $x): array {
    $x = $x ?? [];
    $mailips = array_keys($x['ptr'] ?? []); if (!$mailips) $mailips = SITE_PUBLIC_IPS;
    $helo = SITE_HOST;
    $rows = [];
    // MX
    $rows[] = ['mx', 'MX', implode(', ', $x['mx'] ?? []), ($x['mx'] ?? []) ? 'ok' : 'b', ($x['mx'] ?? []) ? 'Points to the mail server.' : 'No MX record: other servers cannot deliver to this domain.', ''];
    // SPF: breadth of what it authorises
    $spf = $x['spf'][0] ?? ''; $why = []; $st = 'ok';
    if ($spf === '') { $st = 'b'; $why[] = 'No SPF record.'; }
    else {
        foreach (preg_split('/\s+/', strtolower($spf)) as $m) {
            if (preg_match('#^\+?ip4:[\d.]+/(\d+)$#', $m, $mm) && (int)$mm[1] < 32) { $st = 'w'; $why[] = "$m authorises " . number_format(2 ** (32 - (int)$mm[1])) . ' addresses, not just the mail server.'; }
            if (preg_match('#^\+?ip6:[0-9a-f:]+/(\d+)$#', $m, $mm) && (int)$mm[1] < 128) { $st = 'w'; $why[] = "$m authorises a whole IPv6 block" . ((int)$mm[1] <= 48 ? ' (a provider-size allocation, including customers)' : '') . '; any host in it can send as ' . $d . '.'; }
            if (($m === 'a' || $m === '+a') && array_diff($x['a'] ?? [], $mailips)) { $st = 'w'; $why[] = '"a" also authorises the website host (' . implode(', ', array_diff($x['a'] ?? [], $mailips)) . ').'; }
            if (in_array($m, ['+all', '?all', 'all'], true)) { $st = 'b'; $why[] = "\"$m\" lets anyone pass SPF."; }
        }
        if ($st === 'ok' && str_contains($spf, '~all')) $why[] = 'Tight. Optional: end with -all (hard fail) since DMARC already protects the domain.';
        if (!$why) $why[] = 'Tight: only the mail server may send.';
    }
    $rows[] = ['spf', 'SPF', $spf, $st, implode(' ', $why), $st === 'ok' ? '' : "$d. TXT \"v=spf1 mx ip4:" . implode(' ip4:', $mailips) . ' -all"'];
    // DKIM
    $rows[] = ['dkim', 'DKIM', $x['dkim'][0] ?? '', ($x['dkim'] ?? []) ? 'ok' : 'b', ($x['dkim'] ?? []) ? 'Signing key published (selector "dkim").' : 'No DKIM key: mail may land in spam.', ''];
    // DMARC
    $dm = $x['dmarc'][0] ?? ''; $p = preg_match('/\bp=(\w+)/i', $dm, $pm) ? strtolower($pm[1]) : '';
    $rua = preg_match('/rua=([^;]+)/i', $dm, $rm) ? trim($rm[1]) : 'mailto:dmarc-reports@' . $d;
    $rows[] = ['dmarc', 'DMARC', $dm, !$dm ? 'b' : ($p === 'reject' ? 'ok' : 'w'),
        !$dm ? 'No DMARC: anyone can spoof the domain.' : ($p === 'reject' ? 'Strongest policy: spoofed mail is refused.' : "Policy is $p: spoofed mail goes to spam. When SPF is tight and DMARC reports stay clean for 2-4 weeks, move to reject."),
        $p === 'reject' ? '' : "_dmarc.$d. TXT \"v=DMARC1; p=reject; sp=reject; adkim=r; aspf=r; rua=$rua\""];
    // MTA-STS + TLS-RPT
    $mts = $x['mtasts'][0] ?? ''; $pol = $x['mtasts_policy'] ?? null;
    $mtsSt = !$mts ? 'n' : (!empty($pol['ok']) && str_contains((string)$pol['text'], 'STSv1') ? 'ok' : 'b');
    $rows[] = ['mtasts', 'MTA-STS', $mts . (!empty($pol['ok']) ? ' · policy: ' . trim(preg_replace('/\s+/', ' ', (string)$pol['text'])) : ''), $mtsSt,
        $mtsSt === 'ok' ? 'Senders like Gmail and Microsoft must use encryption to deliver here.' : ($mtsSt === 'b' ? 'TXT record published but the policy file at https://mta-sts.' . $d . '/.well-known/mta-sts.txt does not load: ' . ($pol['text'] ?? '') : 'Not set: a network attacker could force senders to deliver without encryption.'),
        $mtsSt === 'ok' ? '' : "_mta-sts.$d. TXT \"v=STSv1; id=" . date('Ymd') . "01\"\nmta-sts.$d. A " . $mailips[0]];
    $rows[] = ['tlsrpt', 'TLS-RPT', $x['tlsrpt'][0] ?? '', ($x['tlsrpt'] ?? []) ? 'ok' : 'n', ($x['tlsrpt'] ?? []) ? 'Daily reports about encrypted delivery problems.' : 'Not set: you never hear when senders fail to deliver securely.',
        ($x['tlsrpt'] ?? []) ? '' : "_smtp._tls.$d. TXT \"v=TLSRPTv1; " . str_replace('mailto:', 'rua=mailto:', explode(',', $rua)[0]) . '"'];
    // mail client auto-setup (M-10): Thunderbird/K-9 (autoconfig.<domain>), Outlook (SRV _autodiscover)
    if (array_key_exists('autoconfig', $x)) {
        $ac = (bool)($x['autoconfig'] ?? []); $ad = (bool)($x['autodiscover'] ?? []);
        $rows[] = ['autoconfig', 'Client auto-setup', implode(', ', array_merge($x['autoconfig'] ?? [], $x['autodiscover'] ?? [])), $ac && $ad ? 'ok' : 'n',
            $ac && $ad ? 'Mail apps (Thunderbird, Outlook, phones) find the server settings from the email address alone.' : 'Optional: with these records, mail apps set themselves up from the email address and password.',
            $ac && $ad ? '' : implode("\n", array_filter([$ac ? '' : "autoconfig.$d. CNAME $helo.", $ad ? '' : "_autodiscover._tcp.$d. SRV 0 1 443 $helo."]))];
    }
    // name servers
    $ns = $x['ns'] ?? []; $bad = array_filter($ns, fn($n) => $n['state'] !== 'ok'); $serials = array_unique(array_filter(array_column($ns, 'serial')));
    $rows[] = ['ns', 'Name servers', implode(', ', array_map(fn($n) => $n['ns'] . ($n['state'] === 'ok' ? '' : ' (' . $n['state'] . ')'), $ns)),
        !$ns ? 'n' : ($bad ? 'b' : (count($serials) > 1 ? 'w' : 'ok')),
        !$ns ? 'Not checked yet.' : ($bad ? count($bad) . ' listed name server(s) do not answer for ' . $d . ' (' . implode(', ', array_map(fn($n) => $n['ns'] . ': ' . $n['state'], $bad)) . '). Lookups slow down or fail when they are tried. Remove them from the NS list or make them serve the zone.' : (count($serials) > 1 ? 'Name servers give different zone versions (serials ' . implode(', ', $serials) . '): a change has not reached all of them.' : 'All ' . count($ns) . ' answer with the same zone version.')), ''];
    // reverse DNS of the mail server
    $pst = 'ok'; $pwhy = [];
    foreach ($x['ptr'] ?? [] as $ip => $pp) {
        $names = $pp['ptr'] ?? [];
        if (!$names) { $pst = 'b'; $pwhy[] = "$ip has no reverse name: many receivers refuse such mail."; }
        elseif (count($names) > 1) { $pst = $pst === 'b' ? 'b' : 'w'; $pwhy[] = "$ip has " . count($names) . ' reverse names (' . implode(', ', $names) . "). Keep one, $helo, the name the server introduces itself with."; }
        elseif ($names[0] !== $helo) { $pst = $pst === 'b' ? 'b' : 'w'; $pwhy[] = "$ip reverses to {$names[0]} but the server says $helo."; }
    }
    $rows[] = ['ptr', 'Reverse DNS', implode('; ', array_map(fn($ip, $pp) => "$ip → " . implode(', ', $pp['ptr'] ?? []), array_keys($x['ptr'] ?? []), $x['ptr'] ?? [])), $x['ptr'] ?? [] ? $pst : 'n',
        $pwhy ? implode(' ', $pwhy) : 'Matches the server name.', $pst === 'w' ? implode("\n", array_map(fn($ip) => implode('.', array_reverse(explode('.', $ip))) . ".in-addr.arpa. PTR $helo.", array_keys($x['ptr'] ?? []))) . "\n(delete the other PTR for the same address)" : ''];
    // DNSSEC, CAA
    $rows[] = ['dnssec', 'DNSSEC', ($x['ds'] ?? []) ? count($x['ds']) . ' DS record(s) at the registry' : '', ($x['ds'] ?? []) ? 'ok' : 'n', ($x['ds'] ?? []) ? 'Signed: answers cannot be forged.' : 'Not signed (optional, but protects against forged DNS answers).', ''];
    $rows[] = ['caa', 'CAA', implode(', ', $x['caa'] ?? []), ($x['caa'] ?? []) ? 'ok' : 'n', ($x['caa'] ?? []) ? 'Only the listed certificate authorities may issue certificates.' : 'Optional: limits which authorities may issue certificates for the domain (yours come from Let\'s Encrypt).',
        ($x['caa'] ?? []) ? '' : "$d. CAA 0 issue \"letsencrypt.org\"\n$d. CAA 0 iodef \"mailto:" . SITE_ADMIN . "\""];
    return $rows;
}
