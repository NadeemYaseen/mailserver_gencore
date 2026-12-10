<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Weekly mail report: one page for the NOC / management, built from the panel's index (mx_*, lg, events, audit_log)
 * and the health metrics. Used by reports.php (preview, send now) and report-cli.php (Monday cron).
 * Email HTML uses tables + inline styles only, so it reads the same in Outlook, Gmail and phones.
 */
require_once __DIR__ . '/lib2.php';

define('RPT_FROM', SITE_ADMIN);
/** Refusals that are about OUR server (IP reputation, blocklists, spam-rate limits). Same list as the alert job. */
const REP_REGEXP = '(?i)reputation|SBRS|Spam email from server IP|blocked using|listed (at|in|on|by)|spamhaus|spamcop|\bS31[0-9]{2}\b|block ?list|blacklist|banned sending|\bTSS0[0-9]\b|4\.7\.28|unsolicited|5\.7\.606|5\.7\.511|5\.7\.708';

/** Outbound deliveries refused for reputation reasons between $f and $t: [total, domains, rows per domain]. */
function rep_refusals(int $f, int $t, int $limit = 8): array {
    $pdo = ep_db();
    $w = "relay <> 'dovecot' AND status IN ('deferred','bounced') AND ts >= ? AND ts < ? AND detail REGEXP ?";
    $st = $pdo->prepare("SELECT COUNT(*) n, COUNT(DISTINCT rcpt_dom) d FROM mx_r WHERE $w"); $st->execute([$f, $t, REP_REGEXP]); $tot = $st->fetch();
    $st = $pdo->prepare("SELECT rcpt_dom dom, COUNT(*) n, SUM(status='bounced') bounced, MAX(detail) why FROM mx_r WHERE $w GROUP BY rcpt_dom ORDER BY n DESC LIMIT " . (int)$limit);
    $st->execute([$f, $t, REP_REGEXP]);
    return ['n' => (int)$tot['n'], 'domains' => (int)$tot['d'], 'rows' => $st->fetchAll()];
}

/** Last complete Monday-to-Sunday week (local time), or the 7 days up to now. */
function rpt_period(string $mode = 'week'): array {
    if ($mode === 'rolling') { $end = time(); return [$end - 7 * 86400, $end, 'Last 7 days']; }
    $end = strtotime('monday this week 00:00');
    return [$end - 7 * 86400, $end, 'Week of ' . date('j M', $end - 7 * 86400) . ' – ' . date('j M Y', $end - 1)];
}

function rpt_recipients(): array {
    $raw = ep_setting('report_recipients', ep_setting('alert_emails', ''));
    $out = [];
    foreach (preg_split('/[\s,;]+/', strtolower($raw)) as $a) if ($a !== '' && filter_var($a, FILTER_VALIDATE_EMAIL)) $out[$a] = true;
    return array_keys($out);
}

function rpt_data(int $from, int $to): array {
    $pdo = ep_db();
    $q = function (string $sql, array $a = []) use ($pdo) { $st = $pdo->prepare($sql); $st->execute($a); return $st; };
    $flow = function (int $f, int $t) use ($q) {
        $r = $q("SELECT SUM(hop=0 AND status='sent' AND relay='dovecot') i, SUM(hop=0 AND status='sent' AND relay<>'dovecot' AND relay NOT LIKE 'mlmmj%') o,
                 SUM(hop=0 AND status IN ('bounced','expired')) b FROM mx_r WHERE ts >= ? AND ts < ?", [$f, $t])->fetch();
        $j = (int)$q('SELECT COUNT(*) FROM mx_rej WHERE ts >= ? AND ts < ?', [$f, $t])->fetchColumn();
        $l = $q('SELECT SUM(ok=1) ok, SUM(ok=0) bad, COUNT(DISTINCT CASE WHEN ok=1 THEN user END) users, COUNT(DISTINCT CASE WHEN ok=0 THEN ip END) ips
                 FROM lg WHERE ts >= ? AND ts < ?', [$f, $t])->fetch();
        return ['in' => (int)$r['i'], 'out' => (int)$r['o'], 'bnc' => (int)$r['b'], 'rej' => $j,
                'ok' => (int)$l['ok'], 'bad' => (int)$l['bad'], 'users' => (int)$l['users'], 'ips' => (int)$l['ips']];
    };
    $d = ['from' => $from, 'to' => $to, 'cur' => $flow($from, $to), 'prev' => $flow($from - ($to - $from), $from)];

    // per day
    $d['days'] = [];
    $OFF = (int)date('Z'); $bk = "FLOOR((ts + $OFF) / 86400) * 86400 - $OFF";
    for ($t = intdiv($from + $OFF, 86400) * 86400 - $OFF; $t < $to; $t += 86400) $d['days'][$t] = ['in' => 0, 'out' => 0, 'rej' => 0, 'bad' => 0];
    foreach ($q("SELECT $bk b, SUM(hop=0 AND status='sent' AND relay='dovecot') i, SUM(hop=0 AND status='sent' AND relay<>'dovecot' AND relay NOT LIKE 'mlmmj%') o
                 FROM mx_r WHERE ts >= ? AND ts < ? GROUP BY b", [$from, $to]) as $r)
        if (isset($d['days'][(int)$r['b']])) { $d['days'][(int)$r['b']]['in'] = (int)$r['i']; $d['days'][(int)$r['b']]['out'] = (int)$r['o']; }
    foreach ($q("SELECT $bk b, COUNT(*) c FROM mx_rej WHERE ts >= ? AND ts < ? GROUP BY b", [$from, $to]) as $r)
        if (isset($d['days'][(int)$r['b']])) $d['days'][(int)$r['b']]['rej'] = (int)$r['c'];
    foreach ($q("SELECT $bk b, COUNT(*) c FROM lg WHERE ok = 0 AND ts >= ? AND ts < ? GROUP BY b", [$from, $to]) as $r)
        if (isset($d['days'][(int)$r['b']])) $d['days'][(int)$r['b']]['bad'] = (int)$r['c'];

    // people
    $d['top_senders'] = $q("SELECT IF(sasl <> '', sasl, sender) who, COUNT(*) n, COUNT(DISTINCT client_ip) ips FROM mx_q
        WHERE qid = root AND ts >= ? AND ts < ? AND (sasl <> '' OR client_ip IN ('', '127.0.0.1', '::1')) AND sender <> ''
        GROUP BY who ORDER BY n DESC LIMIT 8", [$from, $to])->fetchAll();
    $d['top_rcpts'] = $q("SELECT rcpt who, COUNT(*) n FROM mx_r WHERE hop = 0 AND status = 'sent' AND relay = 'dovecot' AND ts >= ? AND ts < ?
        GROUP BY rcpt ORDER BY n DESC LIMIT 8", [$from, $to])->fetchAll();
    // a mailbox sending far more than usual is the classic sign of a stolen password
    $d['bursts'] = $q("SELECT IF(sasl <> '', sasl, sender) who, COUNT(*) n, MIN(ts) t0, MAX(ts) t1, COUNT(DISTINCT client_ip) ips, MAX(client_ip) ip FROM mx_q
        WHERE qid = root AND ts >= ? AND ts < ? AND sasl <> '' GROUP BY who, FLOOR(ts / 3600) HAVING n >= 200 ORDER BY n DESC LIMIT 5", [$from, $to])->fetchAll();

    // security
    $d['targets'] = $q('SELECT user who, COUNT(*) n, COUNT(DISTINCT ip) ips FROM lg WHERE ok = 0 AND ts >= ? AND ts < ? GROUP BY user ORDER BY n DESC LIMIT 6', [$from, $to])->fetchAll();
    $d['attackers'] = $q('SELECT ip, COUNT(*) n, MAX(loc) loc, COUNT(DISTINCT user) users FROM lg WHERE ok = 0 AND ts >= ? AND ts < ? GROUP BY ip ORDER BY n DESC LIMIT 6', [$from, $to])->fetchAll();
    $d['events'] = $q("SELECT severity, COUNT(*) n FROM events WHERE ts >= ? AND ts < ? GROUP BY severity", [$from, $to])->fetchAll(PDO::FETCH_KEY_PAIR);
    $d['event_list'] = $q("SELECT ts, severity, title FROM events WHERE ts >= ? AND ts < ? AND severity IN ('high','medium') ORDER BY severity = 'high' DESC, ts DESC LIMIT 6", [$from, $to])->fetchAll();
    $d['rep'] = rep_refusals($from, $to);
    $d['rep_prev'] = rep_refusals($from - ($to - $from), $from, 1)['n'];
    $d['dmarc'] = dmarc_summary($from, $to);
    // data protection (v0.4 C-05): incidents per rule this period
    try {
        $d['dlp'] = $q('SELECT rule_name, COUNT(*) n, SUM(mode = "block") b, SUM(mode = "junk") j, SUM(reviewed = 0) open FROM dlp_incidents WHERE ts >= ? AND ts < ? GROUP BY rule_name ORDER BY n DESC LIMIT 10', [$from, $to])->fetchAll();
    } catch (PDOException $e) { $d['dlp'] = []; }
    $d['dmarc_prev'] = dmarc_summary($from - ($to - $from), $from);
    $d['changes'] = $q("SELECT admin, COUNT(*) n FROM audit_log WHERE ts >= FROM_UNIXTIME(?) AND ts < FROM_UNIXTIME(?) AND admin NOT IN ('', 'render-test')
        AND action NOT IN ('login', 'logout', 'login-failed', 'export-csv') GROUP BY admin ORDER BY n DESC", [$from, $to])->fetchAll(PDO::FETCH_KEY_PAIR);

    // storage + housekeeping (current state)
    $mbs = db()->query("SELECT m.username, m.domain, m.active, m.quota, COALESCE(u.bytes,0) bytes, GREATEST(COALESCE(l.imap,0),COALESCE(l.pop3,0)) last_login
        FROM mailbox m LEFT JOIN used_quota u ON u.username = m.username LEFT JOIN last_login l ON l.username = m.username")->fetchAll();
    $act = array_filter($mbs, fn($m) => (int)$m['active']);
    $dis = array_filter($mbs, fn($m) => !(int)$m['active']);
    usort($mbs, fn($a, $b) => $b['bytes'] <=> $a['bytes']);
    $d['domains'] = domains_all();
    $d['largest'] = array_slice($mbs, 0, 5);
    $d['house'] = [
        'disabled' => count($dis), 'disabled_bytes' => (int)array_sum(array_column($dis, 'bytes')),
        'idle' => count(array_filter($act, fn($m) => (int)$m['last_login'] && time() - (int)$m['last_login'] > 30 * 86400)),
        'never' => count(array_filter($act, fn($m) => !(int)$m['last_login'])),
        'near' => array_values(array_map(fn($m) => $m['username'], array_filter($act, fn($m) => (int)$m['quota'] > 0 && $m['bytes'] / ((int)$m['quota'] * 1048576) >= .9))),
    ];
    $d['health'] = metric('health')['v'] ?? [];
    $d['dnsbl'] = metric('dnsbl')['v'] ?? null;
    return $d;
}

function rpt_delta(int $cur, int $prev, ?bool $up_is_bad = null): string {   // null = volume: neither good nor bad
    if ($prev === 0) return $cur ? 'new' : '';
    $p = (int)round(($cur - $prev) / $prev * 100);
    if ($p === 0) return 'same as last week';
    $bad = ($p > 0) === $up_is_bad;
    $col = ($up_is_bad === null || abs($p) < 15) ? '#667382' : ($bad ? '#d63939' : '#2fb344');
    return '<span style="color:' . $col . '">' . ($p > 0 ? '▲ ' : '▼ ') . abs($p) . '%</span> vs last week';
}

/** Returns [subject, html, text]. */
function rpt_build(string $mode = 'week'): array {
    [$from, $to, $label] = rpt_period($mode);
    $d = rpt_data($from, $to); $c = $d['cur']; $p = $d['prev'];
    $H = $d['health']; $svc = $H['services'] ?? [];
    $down = array_keys(array_filter($svc, fn($s) => $s !== 'active'));
    $cert = null; foreach ($H['certs'] ?? [] as $x) if (!$cert || $x['days'] < $cert['days']) $cert = $x;
    $disk = $H['disk'] ?? null; $listed = $d['dnsbl']['listed'] ?? [];
    $hi = (int)($d['events']['high'] ?? 0);
    $n = fn($v) => number_format((int)$v);
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

    // overall status line
    $issues = [];
    if ($down) $issues[] = 'service down: ' . implode(', ', $down);
    if ($listed) $issues[] = 'server IP blacklisted (' . implode(', ', $listed) . ')';
    if ($cert && $cert['days'] < 21) $issues[] = 'TLS certificate expires in ' . $cert['days'] . ' days';
    if ($disk && $disk['used'] / max(1, $disk['total']) > .85) $issues[] = 'disk ' . round($disk['used'] / $disk['total'] * 100) . '% full';
    if ($d['rep']['domains'] >= 3) $issues[] = $d['rep']['domains'] . ' domains refused our mail for poor sender reputation';
    if ($d['dmarc']['cls']['b'] >= 5) $issues[] = $d['dmarc']['cls']['b'] . ' messages from servers not allowed to send as your domains (DMARC)';
    if ($d['dmarc']['rate'] !== null && $d['dmarc']['n'] >= 50 && $d['dmarc']['rate'] < 95) $issues[] = 'only ' . number_format($d['dmarc']['rate'], 1) . '% of your mail passes DMARC';
    if ($d['bursts']) $issues[] = count($d['bursts']) . ' sending burst(s) from staff mailboxes';
    if ($hi) $issues[] = $hi . ' high-severity alert(s)';
    $status = $issues ? ['#f59f00', '#fff8e6', 'Needs attention: ' . implode('; ', $issues) . '.'] : ['#2fb344', '#ebf8ee', 'All good: services running, not blacklisted, no high alerts.'];

    // building blocks
    $card = fn(string $title, string $body) => '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#ffffff;border:1px solid #e6e7e9;border-radius:8px;margin:0 0 14px"><tr><td style="padding:16px 18px">'
        . '<div style="font-size:13px;font-weight:700;color:#182433;text-transform:uppercase;letter-spacing:.04em;margin:0 0 10px">' . $title . '</div>' . $body . '</td></tr></table>';
    $kpi = fn(string $l, string $v, string $s, string $col = '#066fd1') => '<td width="25%" valign="top" style="padding:4px"><div style="border:1px solid #e6e7e9;border-left:3px solid ' . $col . ';border-radius:6px;padding:10px 12px">'
        . '<div style="font-size:11px;color:#667382;text-transform:uppercase;letter-spacing:.04em">' . $l . '</div><div style="font-size:22px;font-weight:700;color:#182433;margin:2px 0">' . $v . '</div>'
        . '<div style="font-size:11.5px;color:#667382">' . $s . '</div></div></td>';
    $tbl = function (array $head, array $rows, array $align = [], array $width = []) use ($e) {
        $h = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:13px;color:#182433;border-collapse:collapse"><tr>';
        foreach ($head as $i => $x) $h .= '<td' . (isset($width[$i]) ? ' width="' . $width[$i] . '"' : '') . ' style="padding:6px 8px;border-bottom:1px solid #e6e7e9;font-size:11px;color:#667382;text-transform:uppercase;letter-spacing:.04em;text-align:' . ($align[$i] ?? 'left') . '">' . $e($x) . '</td>';
        $h .= '</tr>';
        foreach ($rows as $r) { $h .= '<tr>'; foreach ($r as $i => $x) $h .= '<td style="padding:6px 8px;border-bottom:1px solid #f0f1f3;text-align:' . ($align[$i] ?? 'left') . ';word-break:break-word">' . $x . '</td>'; $h .= '</tr>'; }
        return $h . '</table>';
    };
    $none = '<div style="font-size:13px;color:#667382">None this week.</div>';

    // daily bars (pure HTML, works in every mail client)
    $max = max(1, max(array_map(fn($x) => $x['in'] + $x['out'], $d['days'])));
    $rows = [];
    foreach ($d['days'] as $t => $x) {
        $wi = (int)round($x['in'] / $max * 100); $wo = (int)round($x['out'] / $max * 100);
        $bar = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>'
             . ($wi ? '<td width="' . $wi . '%" style="background:#066fd1;height:10px;font-size:0;line-height:0">&nbsp;</td>' : '')
             . ($wo ? '<td width="' . $wo . '%" style="background:#0ca678;height:10px;font-size:0;line-height:0">&nbsp;</td>' : '')
             . '<td style="font-size:0;line-height:0">&nbsp;</td></tr></table>';
        $rows[] = ['<b>' . date('D', $t) . '</b> <span style="color:#667382">' . date('j M', $t) . '</span>', $n($x['in']), $n($x['out']), $n($x['rej']), $n($x['bad']), $bar];
    }
    $daily = $tbl(['Day', 'Received', 'Sent out', 'Refused', 'Failed sign-ins', ''], $rows, [1 => 'right', 2 => 'right', 3 => 'right', 4 => 'right'], [0 => '18%', 1 => '12%', 2 => '12%', 3 => '12%', 4 => '14%', 5 => '32%']);
    $daily .= '<div style="font-size:11.5px;color:#667382;margin-top:6px"><span style="color:#066fd1">■</span> received &nbsp; <span style="color:#0ca678">■</span> sent out</div>';

    $who = fn($rows, $extra = null) => array_map(fn($r) => array_merge([$e($r['who'])], [$n($r['n'])], $extra ? [$extra($r)] : []), $rows);
    $senders = $d['top_senders'] ? $tbl(['Mailbox', 'Messages'], $who($d['top_senders']), [1 => 'right']) : $none;
    $rcpts = $d['top_rcpts'] ? $tbl(['Mailbox', 'Messages'], $who($d['top_rcpts']), [1 => 'right']) : $none;
    $bursts = '';
    if ($d['bursts']) {
        $bursts = '<div style="background:#fff8e6;border:1px solid #f5d38a;border-radius:6px;padding:10px 12px;margin:0 0 12px;font-size:13px;color:#182433"><b>Sending bursts</b> (200+ messages in one hour from one signed-in mailbox, the usual sign of a stolen password):<br>';
        foreach ($d['bursts'] as $b) $bursts .= '• ' . $e($b['who']) . ': ' . $n($b['n']) . ' messages, ' . date('D j M H:i', (int)$b['t0']) . '–' . date('H:i', (int)$b['t1']) . ' from ' . $e($b['ip']) . '<br>';
        $bursts .= '</div>';
    }
    $targets = $d['targets'] ? $tbl(['Mailbox', 'Failed', 'From IPs'], array_map(fn($r) => [$e($r['who']), $n($r['n']), $n($r['ips'])], $d['targets']), [1 => 'right', 2 => 'right']) : $none;
    $attack = $d['attackers'] ? $tbl(['IP address', 'Where', 'Failed', 'Mailboxes'], array_map(fn($r) => ['<span style="font-family:Consolas,monospace">' . $e($r['ip']) . '</span>', $e($r['loc'] ?: '—'), $n($r['n']), $n($r['users'])], $d['attackers']), [2 => 'right', 3 => 'right']) : $none;
    $evs = $d['event_list'] ? implode('', array_map(fn($x) => '<div style="font-size:13px;padding:3px 0"><span style="display:inline-block;width:8px;height:8px;border-radius:50%;background:' . ($x['severity'] === 'high' ? '#d63939' : '#f59f00') . '"></span> ' . $e($x['title']) . ' <span style="color:#667382">· ' . date('D j M H:i', (int)$x['ts']) . '</span></div>', $d['event_list'])) : $none;

    if ($d['rep']['n']) {
        $why = function ($t) { $t = preg_replace('/^.*?(?:said|refused to talk to me):\s*/', '', (string)$t); return mb_strimwidth(preg_replace('/\s+/', ' ', $t), 0, 110, '…'); };
        $repcard = '<div style="font-size:13px;color:#182433;margin:0 0 8px"><b>' . $n($d['rep']['n']) . '</b> deliveries to <b>' . $n($d['rep']['domains']) . '</b> domains were refused because of this server&rsquo;s sending reputation or a blocklist ('
            . rpt_delta($d['rep']['n'], (int)$d['rep_prev'], true) . ').</div>'
            . $tbl(['Receiving domain', 'Refused', 'What they said'], array_map(fn($r) => [$e($r['dom']), $n($r['n']), '<span style="color:#667382;font-size:12px">' . $e($why($r['why'])) . '</span>'], $d['rep']['rows']), [1 => 'right'], [0 => '30%', 1 => '10%'])
            . '<div style="font-size:12px;color:#667382;margin-top:8px">Usually caused by a burst of bulk or spam mail (a stolen password, a mass mailing). Avoid bulk sending from this server; it recovers after 1–2 weeks of normal, clean volume. Check ' . h(implode(', ', SITE_PUBLIC_IPS) ?: 'this server\'s IP') . ' at talosintelligence.com.</div>';
    } else {
        $repcard = '<div style="font-size:13px;color:#2fb344"><b>Good:</b> <span style="color:#182433">no receiving server refused our mail for reputation or blocklist reasons.</span></div>';
    }
    // DMARC: what Google, Microsoft, Yahoo... saw arriving "from" our domains
    $dm = $d['dmarc']; $dp = $d['dmarc_prev'];
    if ($dm['n']) {
        $pp = $dp['rate'] !== null ? ' (last week ' . number_format($dp['rate'], 1) . '%)' : '';
        $col = $dm['rate'] >= 98 ? '#2fb344' : ($dm['rate'] >= 90 ? '#f59f00' : '#d63939');
        $dmarccard = '<div style="font-size:13px;color:#182433;margin:0 0 8px"><b>' . $n($dm['n']) . '</b> messages "from" your domains were reported by ' . $n($dm['providers']) . ' providers (' . $n($dm['reports']) . ' reports): '
            . '<b style="color:' . $col . '">' . number_format($dm['rate'], 1) . '% passed DMARC</b>' . $pp . '.</div>'
            . $tbl(['Domain', 'Messages', 'Passed', 'Failed'], array_map(fn($x) => [$e($x['domain']), $n($x['n']), number_format((int)$x['ok'] / max(1, (int)$x['n']) * 100, 1) . '%', $n((int)$x['n'] - (int)$x['ok'])], $dm['domains']), [1 => 'right', 2 => 'right', 3 => 'right'])
            . '<div style="font-size:12.5px;color:#182433;margin:10px 0 4px">Your server sent <b>' . $n($dm['cls']['ok']) . '</b> · relayed and still passing <b>' . $n($dm['cls']['i']) . '</b> · forwarded by mail providers (harmless) <b>' . $n($dm['cls']['w']) . '</b></div>';
        if ($dm['unknown']) {
            $dmarccard .= '<div style="background:' . ($dm['cls']['b'] >= 5 ? '#fff8e6;border:1px solid #f5d38a' : '#f6f8fb;border:1px solid #e6e7e9') . ';border-radius:6px;padding:10px 12px;margin-top:8px;font-size:13px;color:#182433">'
                . '<b>' . $n($dm['cls']['b']) . ' message(s) from ' . count($dm['unknown']) . ' server(s) not allowed to send as your domains</b> (spoofing, or a service you use that is not set up):'
                . $tbl(['Server', 'Network', 'Messages', 'Used the name'], array_map(fn($r) => ['<span style="font-family:Consolas,monospace;white-space:nowrap">' . $e($r['source_ip']) . '</span>', $e($r['src'] ?: '—'), $n($r['n']), '<span style="white-space:nowrap">' . $e(str_replace(',', ', ', (string)$r['hfrom'])) . '</span>'], array_slice($dm['unknown'], 0, 5)), [2 => 'right'], [0 => '22%', 1 => '42%', 2 => '12%', 3 => '24%'])
                . '</div>';
        } else {
            $dmarccard .= '<div style="font-size:13px;color:#2fb344;margin-top:6px"><b>No spoofing seen:</b> <span style="color:#182433">every server sending as your domains was yours or a known forwarder.</span></div>';
        }
        $dmarccard .= '<div style="font-size:11.5px;color:#667382;margin-top:8px">Providers send these reports a day late, so the last day of the week may be incomplete. Details: Security › DMARC reports.</div>';
    } else {
        $dmarccard = '<div style="font-size:13px;color:#667382">No DMARC reports arrived for this week.</div>';
    }
    $dlpcard = $d['dlp']
        ? $tbl(['Rule', 'Found', 'Stopped', 'Not reviewed'], array_map(fn($r) => [$e($r['rule_name']), $n($r['n']), $n((int)$r['b'] + (int)$r['j']), $n($r['open'])], $d['dlp']), [1 => 'right', 2 => 'right', 3 => 'right'])
          . '<div style="font-size:12px;color:#667382;margin-top:8px">Details and a CSV export: Mail flow › Data protection › Incidents.</div>'
        : '<div style="font-size:13px;color:#667382">No data protection rule or attachment policy matched this week.</div>';
    $doms = $tbl(['Domain', 'Active', 'Disabled', 'Storage'], array_map(fn($x) => [$e($x['domain']), $n($x['active_n']), $n((int)$x['total'] - (int)$x['active_n']), $e(fmt_size((int)$x['bytes']))], $d['domains']), [1 => 'right', 2 => 'right', 3 => 'right']);
    $big = $tbl(['Largest mailboxes', 'Storage'], array_map(fn($x) => [$e($x['username']) . ((int)$x['active'] ? '' : ' <span style="color:#d63939">(disabled)</span>'), $e(fmt_size((int)$x['bytes']))], $d['largest']), [1 => 'right']);
    $hs = $d['house'];
    $todo = [];
    if ($hs['disabled']) $todo[] = $hs['disabled'] . ' disabled mailboxes still hold ' . fmt_size($hs['disabled_bytes']) . ' (archive or delete).';
    if ($hs['idle'] || $hs['never']) $todo[] = $hs['idle'] . ' active mailboxes unused for 30+ days and ' . $hs['never'] . ' never signed in (disable if not needed).';
    if ($hs['near']) $todo[] = count($hs['near']) . ' mailbox(es) over 90% of quota: ' . implode(', ', array_slice($hs['near'], 0, 4)) . '.';
    $todo = $todo ? '<ul style="margin:0;padding-left:18px;font-size:13px;color:#182433">' . implode('', array_map(fn($t) => '<li style="margin:3px 0">' . $e($t) . '</li>', $todo)) . '</ul>' : $none;
    $changes = $d['changes'] ? implode(', ', array_map(fn($a, $k) => $e($a) . ' (' . $n($k) . ')', array_keys($d['changes']), $d['changes'])) : 'no changes';

    $svc_line = ($down ? '<span style="color:#d63939">' . count($down) . ' down</span>' : count($svc) . ' services running')
        . ($disk ? ' · disk ' . fmt_size((int)$disk['used']) . ' of ' . fmt_size((int)$disk['total']) : '')
        . ($cert ? ' · TLS certificate ' . (int)$cert['days'] . ' days left' : '')
        . ($d['dnsbl'] ? ' · blacklists ' . count($listed) . ' of ' . (int)$d['dnsbl']['checked'] : '')
        . ' · queue ' . (int)($H['queue']['count'] ?? 0);

    $body = '<div style="background:' . $status[1] . ';border:1px solid ' . $status[0] . ';border-radius:8px;padding:12px 14px;margin:0 0 14px;font-size:14px;color:#182433"><b>' . $e($status[2]) . '</b>'
          . '<div style="font-size:12px;color:#667382;margin-top:4px">' . $svc_line . '</div></div>'
          . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 10px"><tr>'
          . $kpi('Received', $n($c['in']), rpt_delta($c['in'], $p['in']), '#066fd1') . $kpi('Sent out', $n($c['out']), rpt_delta($c['out'], $p['out']), '#0ca678')
          . $kpi('Refused (spam)', $n($c['rej']), rpt_delta($c['rej'], $p['rej'], true), '#d63939') . $kpi('Bounced', $n($c['bnc']), rpt_delta($c['bnc'], $p['bnc'], true), '#f59f00')
          . '</tr><tr>'
          . $kpi('Sign-ins', $n($c['ok']), $n($c['users']) . ' people', '#066fd1') . $kpi('Failed sign-ins', $n($c['bad']), rpt_delta($c['bad'], $p['bad'], true), '#d63939')
          . $kpi('Attacking IPs', $n($c['ips']), rpt_delta($c['ips'], $p['ips'], true), '#ae3ec9') . $kpi('Alerts', $n(array_sum($d['events'])), $hi . ' high', $hi ? '#d63939' : '#2fb344')
          . '</tr></table>'
          . $card('Day by day', $daily)
          . $card('Who sent and received the most', $bursts . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td width="50%" valign="top" style="padding-right:8px">' . $senders . '</td><td width="50%" valign="top" style="padding-left:8px">' . $rcpts . '</td></tr></table>')
          . $card('Sender reputation', $repcard)
          . $card('DMARC: mail sent in your name', $dmarccard)
          . $card('Data protection', $dlpcard)
          . $card('Password attacks', '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td valign="top" style="padding:0 0 12px">' . $targets . '</td></tr><tr><td valign="top">' . $attack . '</td></tr></table>')
          . $card('Alerts this week', $evs)
          . $card('Mailboxes and storage', $doms . '<div style="height:10px"></div>' . $big)
          . $card('Suggested housekeeping', $todo)
          . '<div style="font-size:12px;color:#667382;margin:4px 2px">Panel changes this week: ' . $changes . '.</div>';

    $subject = 'Weekly mail report · ' . $label . ($issues ? ' · needs attention' : '');
    $html = '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $e($subject) . '</title></head>'
          . '<body style="margin:0;padding:0;background:#f4f6fa;font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;color:#182433">'
          . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f6fa"><tr><td align="center" style="padding:20px 10px">'
          . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:720px"><tr><td>'
          . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#182433;border-radius:8px 8px 0 0"><tr><td style="padding:18px 20px;color:#ffffff">'
          . '<div style="font-size:12px;color:#9aa8bd;text-transform:uppercase;letter-spacing:.06em">GenCore Admin · GenCore</div>'
          . '<div style="font-size:20px;font-weight:700;margin-top:2px">Weekly mail report</div><div style="font-size:13px;color:#c8d3e1">' . $e($label) . ' · ' . SITE_HOST . '</div></td></tr></table>'
          . '<div style="height:14px"></div>' . $body
          . '<div style="font-size:11.5px;color:#8a96a8;margin:14px 2px 0;line-height:1.5">Details: https://' . SITE_HOST . '/admin (approved networks only). '
          . 'Sent automatically every Monday morning. Change recipients under Administration › Weekly report.</div>'
          . '</td></tr></table></td></tr></table></body></html>';

    $text = "Weekly mail report - $label\n\n" . $status[2] . "\n\n"
          . "Received {$n($c['in'])} | Sent out {$n($c['out'])} | Refused {$n($c['rej'])} | Bounced {$n($c['bnc'])}\n"
          . "Sign-ins {$n($c['ok'])} ({$n($c['users'])} people) | Failed {$n($c['bad'])} from {$n($c['ips'])} IPs | Alerts " . array_sum($d['events']) . " ($hi high)\n\n"
          . ($d['dlp'] ? 'Data protection: ' . implode(', ', array_map(fn($r) => $r['rule_name'] . ' ' . (int)$r['n'], $d['dlp'])) . "\n\n" : '')
          . "Open the HTML version or https://" . SITE_HOST . "/admin for details.\n";
    return [$subject, $html, $text, $d];
}

/** Sends through the local Postfix (same path as the panel's alert emails). Returns '' on success or an error. */
function rpt_send(array $to, string $subject, string $html, string $text): string {
    if (!$to) return 'No recipients set.';
    $b = 'b' . bin2hex(random_bytes(12));
    $enc = fn($s) => '=?UTF-8?B?' . base64_encode($s) . '?=';
    $msg = 'From: ' . $enc('GenCore Admin') . ' <' . RPT_FROM . ">\r\n" . 'To: ' . implode(', ', $to) . "\r\n" . 'Subject: ' . $enc($subject) . "\r\n"
         . 'Date: ' . date('r') . "\r\n" . 'Message-ID: <' . bin2hex(random_bytes(10)) . '@' . SITE_HOST . '>' . "\r\n"
         . "In-Reply-To: <zm-alert-weekly@" . SITE_HOST . ">\r\nReferences: <zm-alert-weekly@" . SITE_HOST . ">\r\nThread-Topic: Mail alert: Weekly reports\r\nMIME-Version: 1.0\r\nAuto-Submitted: auto-generated\r\nContent-Type: multipart/alternative; boundary=\"$b\"\r\n\r\n"
         . "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text))
         . "--$b\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html)) . "--$b--\r\n";
    $p = proc_open(['/usr/sbin/sendmail', '-f', RPT_FROM, '-t', '-oi'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) return 'sendmail could not be started.';
    fwrite($pipes[0], $msg); fclose($pipes[0]);
    $err = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
    $rc = proc_close($p);
    return $rc === 0 ? '' : 'sendmail exit ' . $rc . ': ' . substr(trim($err), 0, 200);
}
