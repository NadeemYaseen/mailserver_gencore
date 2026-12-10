<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/** Security Center overview: who is attacking, what they target, and how the server is protected. */
require_once __DIR__ . '/layout.php';
require_auth();

$pdo = ep_db();
$f2b = f2b_cached();
$jails = $f2b['jails'] ?? [];
$banned_ips = [];
foreach ($jails as $jn => $j) foreach ($j['banned'] ?? [] as $ip) $banned_ips[$ip][] = $jn;
$geo = $f2b['geo'] ?? [];
$since = time() - 86400;

$k = $pdo->prepare('SELECT SUM(ok=0) bad, COUNT(DISTINCT CASE WHEN ok=0 THEN ip END) ips, COUNT(DISTINCT CASE WHEN ok=0 THEN user END) users FROM lg WHERE ts > ?');
$k->execute([$since]); $k = $k->fetch();
$prev = $pdo->prepare('SELECT SUM(ok=0) FROM lg WHERE ts > ? AND ts <= ?'); $prev->execute([$since - 86400, $since]); $prev = (int)$prev->fetchColumn();

// most targeted mailboxes (24 h)
$existing = array_flip(array_map('strtolower', db()->query('SELECT username FROM mailbox')->fetchAll(PDO::FETCH_COLUMN)));
$tg = $pdo->prepare('SELECT user, COUNT(*) c, COUNT(DISTINCT ip) ips, MAX(ts) last FROM lg WHERE ok = 0 AND ts > ? GROUP BY user ORDER BY c DESC LIMIT 10');
$tg->execute([$since]); $tg = $tg->fetchAll();

// top attacking IPs (24 h)
$ta = $pdo->prepare('SELECT ip, COUNT(*) c, COUNT(DISTINCT user) users, MAX(loc) loc, GROUP_CONCAT(DISTINCT proto) protos, MAX(ts) last FROM lg WHERE ok = 0 AND ts > ? GROUP BY ip ORDER BY c DESC LIMIT 10');
$ta->execute([$since]); $ta = $ta->fetchAll();

// protection status
$twofa = (int)$pdo->query('SELECT COUNT(*) FROM admin_2fa WHERE enabled = 1')->fetchColumn();
$admins = (int)db()->query('SELECT (SELECT COUNT(*) FROM admin WHERE active=1) + (SELECT COUNT(*) FROM mailbox WHERE isglobaladmin=1 AND active=1)')->fetchColumn();
$ign = $f2b['ignoreip'] ?? [];
$unknown_ign = array_values(array_filter($ign, function ($n) {
    if (in_array($n, ['127.0.0.1', '127.0.0.0/8', '::1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'], true)) return false;
    $note = ep_setting('ignore_note:' . strtolower($n));
    return $note === '' || stripos($note, 'unknown') !== false;
}));
$static = $f2b['static'] ?? [];
$sv = tool_exec(['sieve-audit']);
$local = array_map('strtolower', db()->query('SELECT domain FROM domain')->fetchAll(PDO::FETCH_COLUMN));
$ext = 0; foreach ($sv['scripts'] ?? [] as $s) if ($s['active']) foreach ($s['redirects'] as $r) if (!in_array(strtolower(substr(strrchr($r['to'], '@') ?: '', 1)), $local, true)) $ext++;
$dnsbl = metric('dnsbl')['v'] ?? null;
$lock = $pdo->query("SELECT ts, target FROM audit_log WHERE action = 'lockdown' AND admin <> 'render-test' AND target NOT LIKE 'zz-%' ORDER BY id DESC LIMIT 1")->fetch();
require_once __DIR__ . '/report-lib.php';
$rep = rep_refusals(time() - 86400, time() + 1, 3);
$pass = (int)$pdo->query("SELECT COUNT(*) FROM login_attempts WHERE ok = 0 AND ts > UNIX_TIMESTAMP() - 86400")->fetchColumn();

// attack map (I-07): where the failed sign-ins, refused SMTP clients and bans came from; cached 5 minutes
require_once __DIR__ . '/worldmap-lib.php';
$am = json_decode(ep_setting('attackmap_cache', ''), true);
if (!is_array($am) || time() - (int)($am['at'] ?? 0) > 300) {
    $am = controller_json('attackmap', ['points', '24']);
    if (!empty($am['ok'])) { $am['at'] = time(); ep_setting_set('attackmap_cache', json_encode($am)); }
}
$total_banned = array_sum(array_map(fn($j) => (int)$j['currently_banned'], $jails));
$trend = $prev ? (int)round(((int)$k['bad'] - $prev) / $prev * 100) : null;
layout_start('Security Center', 'seccenter', ['crumbs' => [['Security', null]], 'sub' => 'Attacks, targets and protection status for the last 24 hours.']);
?>
<div class="grid g-kpi">
  <a class="card kpi" href="fail2ban.php"><div class="l"><span class="dot b"></span>Banned now</div><div class="v"><?= $total_banned ?></div><div class="s">across <?= count(array_filter($jails, fn($j) => (int)$j['currently_banned'])) ?> jail(s)</div></a>
  <a class="card kpi" href="security-center.php#targets" title="Which mailboxes the failures hit"><div class="l">Failed sign-ins, 24 h</div><div class="v"><?= number_format((int)$k['bad']) ?></div><div class="s"><?= $trend === null ? 'no data for the day before' : ($trend >= 0 ? '▲ ' : '▼ ') . abs($trend) . '% vs the day before' ?></div></a>
  <a class="card kpi" href="security-center.php#attackers" title="Jump to the attacking addresses"><div class="l">Attacking IPs, 24 h</div><div class="v"><?= number_format((int)$k['ips']) ?></div><div class="s">with at least one failure</div></a>
  <a class="card kpi" href="security-center.php#targets" title="Jump to the most targeted mailboxes"><div class="l">Mailboxes targeted</div><div class="v"><?= number_format((int)$k['users']) ?></div><div class="s">addresses tried, 24 h</div></a>
  <a class="card kpi" href="fwaudit.php"><div class="l"><span class="dot <?= $ext ? 'b' : '' ?>"></span>Copies to outside</div><div class="v"><?= $ext ?></div><div class="s">active forwarding rules</div></a>
  <a class="card kpi" href="fail2ban.php#static"><div class="l">Permanent blocks</div><div class="v"><?= count($static) ?></div><div class="s">firewall drop rules</div></a>
</div>

<div class="card" id="attackmap"><h3>Where attacks come from · 24 h</h3>
<?php if (empty($am['ok'])): ?><p class="small text-muted">The attack map is not available: <?= h((string)($am['error'] ?? 'the helper did not answer')) ?></p>
<?php elseif (empty($am['geo'])): ?><p class="small text-muted">No IP location database yet, so attacks cannot be placed on the map. It is downloaded monthly by <span class="mono">email-panel-geoupdate</span> (DB-IP Lite); on this server it has not run yet.</p>
<?php else: $pts = $am['points']; $max = max(1, ...array_map(fn($p) => $p['signin'] + $p['smtp'] + $p['ban'], $pts ?: [['signin' => 1, 'smtp' => 0, 'ban' => 0]])); ?>
  <div class="attackmap-wrap">
    <svg class="attackmap" viewBox="0 0 360 145" role="img" aria-label="World map of attack sources in the last 24 hours">
      <path class="land" d="<?= WORLD_LAND ?>"/>
      <?php foreach ($pts as $i => $p): [$x, $y] = worldmap_xy((float)$p['lat'], (float)$p['lon']); $t = $p['signin'] + $p['smtp'] + $p['ban'];
        $kind = $p['signin'] >= $p['smtp'] ? 'signin' : 'smtp'; $r = round(1.2 + 5 * sqrt($t / $max), 1); ?>
        <circle class="pt <?= $kind ?>" cx="<?= $x ?>" cy="<?= $y ?>" r="<?= $r ?>" style="animation-delay:<?= ($i % 12) * 0.25 ?>s"><title><?= h(($p['place'] ?: $p['cc']) . " · {$p['ips']} IP(s) · {$p['signin']} failed sign-ins · {$p['smtp']} refused mail · {$p['ban']} bans · top {$p['top_ip']}") ?></title></circle>
      <?php endforeach; ?>
    </svg>
    <div class="attackmap-side">
      <div class="small"><span class="dot signin"></span> mostly failed sign-ins &nbsp; <span class="dot smtp"></span> mostly refused mail</div>
      <table class="t mt-2"><thead><tr><th>Country</th><th class="num">IPs</th><th class="num">Events</th></tr></thead><tbody>
      <?php foreach ($am['countries'] as $c): ?><tr><td><?= h($c['cc']) ?></td><td class="num"><?= (int)$c['ips'] ?></td><td class="num"><b><?= number_format((int)$c['events']) ?></b></td></tr><?php endforeach; ?>
      <?php if (!$am['countries']): ?><tr><td colspan="3" class="text-muted">No attacks from outside in the last 24 hours.</td></tr><?php endif; ?></tbody></table>
      <?php if ((int)$am['unplaced']): ?><p class="note"><?= number_format((int)$am['unplaced']) ?> event(s) could not be placed.</p><?php endif; ?>
      <p class="note">IP location by <a href="https://db-ip.com" target="_blank" rel="noopener">DB-IP</a> (CC BY 4.0). Updated every 5 minutes.</p>
    </div>
  </div>
<?php endif; ?>
</div>

<div class="grid g-2">
  <?= p2_chart('failed', 'Failed sign-ins', ['height' => 240]) ?>
  <div class="card"><h3>Protection status</h3><div class="list">
    <div class="row"><span class="sev <?= $twofa >= $admins ? 'ok' : 'w' ?>"></span><div class="small"><b>Two-step sign-in</b> on <?= $twofa ?> of <?= $admins ?> panel admin(s)</div></div>
    <div class="row"><span class="sev ok"></span><div class="small"><b>Panel</b> reachable from the office network only</div></div>
    <div class="row"><span class="sev <?= $pass ? 'w' : 'ok' ?>"></span><div class="small"><b>Panel sign-in failures</b>: <?= $pass ?> in 24 h (lockout after 5)</div></div>
    <div class="row"><span class="sev <?= $unknown_ign ? 'w' : 'ok' ?>"></span><div class="small"><b>Whitelist</b>: <?= count($ign) ?> entries<?= $unknown_ign ? ', <a href="fail2ban.php#whitelist">' . count($unknown_ign) . ' of unknown origin</a>' : '' ?></div></div>
    <div class="row"><span class="sev <?= $ext ? 'b' : 'ok' ?>"></span><div class="small"><b>Forwarding</b>: <?= $ext ? "$ext rule(s) copy mail outside" : 'no mail copied to outside addresses' ?> (<?= count($sv['scripts'] ?? []) ?> filters checked)</div></div>
    <div class="row"><span class="sev <?= $rep['domains'] >= 3 ? 'b' : ($rep['n'] ? 'w' : 'ok') ?>"></span><div class="small"><b>Sender reputation</b>: <?= $rep['n'] ? number_format($rep['n']) . ' deliveries refused by ' . $rep['domains'] . ' domain(s) in 24 h (' . h(implode(', ', array_column($rep['rows'], 'dom'))) . ($rep['domains'] > 3 ? ' …' : '') . ')' : 'no reputation refusals in 24 h' ?></div></div>
    <div class="row"><span class="sev <?= $dnsbl && $dnsbl['listed'] ? 'b' : 'ok' ?>"></span><div class="small"><b>Blacklists</b>: <?= $dnsbl ? count($dnsbl['listed']) . ' of ' . (int)$dnsbl['checked'] . ' list the server' : 'not checked yet' ?></div></div>
    <div class="row"><span class="sev i"></span><div class="small"><b>Last lockdown</b>: <?= $lock ? h($lock['target']) . ', ' . h(ago2(strtotime($lock['ts']))) : 'none' ?></div></div>
  </div></div>
</div>

<div class="card"><h3>Jails</h3>
  <div class="grid g-jails">
  <?php foreach ($jails as $jn => $j): $d = P2_JAILS[$jn] ?? [$jn, '']; ?>
    <a class="jail" href="fail2ban.php?jail=<?= urlencode($jn) ?>">
      <div class="jt"><b><?= h($d[0]) ?></b><?= pill($jn, 'n') ?></div>
      <div class="jv"><span class="num"><?= (int)$j['currently_banned'] ?></span> banned<?= (int)$j['currently_failed'] ? ' · <span class="num">' . (int)$j['currently_failed'] . '</span> failing now' : '' ?></div>
      <div class="note"><?= h($d[1]) ?></div>
      <div class="note">Total since restart: <?= (int)$j['total_banned'] ?> banned · bans last <?= $j['bantime'] === null ? '?' : ((int)$j['bantime'] % 86400 === 0 ? ((int)$j['bantime'] / 86400) . ' day(s)' : round((int)$j['bantime'] / 3600) . ' h') ?></div>
    </a>
  <?php endforeach; ?>
  </div>
</div>

<div class="grid g-2e">
  <div class="card flush" id="targets"><h3 style="padding:14px 16px 0">Most targeted mailboxes · 24 h</h3><div class="tablewrap"><table class="t">
    <thead><tr><th>Address tried</th><th>Failures</th><th>From IPs</th><th>Last</th></tr></thead><tbody>
    <?php foreach ($tg as $t): $real = isset($existing[strtolower($t['user'])]); ?>
      <tr><td class="wrapany"><?= $real ? '<a href="mailbox.php?' . h(http_build_query(['u' => $t['user'], 'tab' => 'signins', 'days' => 1])) . '">' . h($t['user']) . '</a>' : h($t['user']) . ' ' . pill('does not exist', 'n') ?></td>
        <td class="num"><b><?= (int)$t['c'] ?></b></td><td class="num"><?= (int)$t['ips'] ?></td><td class="num small nowrap"><?= h(ago2((int)$t['last'])) ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$tg): ?><tr><td colspan="4" class="empty">No failed sign-ins in 24 h.</td></tr><?php endif; ?>
    </tbody></table></div>
    <p class="note" style="padding:0 16px 12px">"Does not exist" means someone is guessing usernames. Real mailboxes with many failures are usually a phone with an old password.</p></div>
  <div class="card flush" id="attackers"><h3 style="padding:14px 16px 0">Top attacking addresses · 24 h</h3><div class="tablewrap"><table class="t">
    <thead><tr><th>IP</th><th>Where</th><th>Failures</th><th>Status</th></tr></thead><tbody>
    <?php foreach ($ta as $a): $is_b = isset($banned_ips[$a['ip']]); ?>
      <tr><td class="mono"><?= h($a['ip']) ?><div class="note"><?= (int)$a['users'] ?> mailbox(es) · <?= h(str_replace(',', ', ', (string)$a['protos'])) ?></div></td>
        <td class="small"><?= h($a['loc'] ?: ($geo[$a['ip']] ?? '—')) ?></td><td class="num"><b><?= (int)$a['c'] ?></b></td>
        <td><?php if ($is_b): ?><?= pill('banned · ' . implode(', ', $banned_ips[$a['ip']]), 'ok') ?><?php elseif (str_starts_with((string)$a['loc'], 'Office') || str_starts_with((string)$a['loc'], 'Microsoft') || str_starts_with((string)$a['loc'], 'Webmail')): ?><?= pill('trusted network', 'n') ?><?php else: ?>
          <form method="post" action="fail2ban.php" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="ban"><input type="hidden" name="ip" value="<?= h($a['ip']) ?>"><input type="hidden" name="jail" value="<?= in_array('smtp', explode(',', (string)$a['protos']), true) ? 'postfix' : 'dovecot' ?>">
            <button class="btn btn-xs d" type="submit" data-confirm="Ban <?= h($a['ip']) ?> for 1 day?">Ban</button></form><?php endif; ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$ta): ?><tr><td colspan="4" class="empty">No attacks in 24 h.</td></tr><?php endif; ?>
    </tbody></table></div></div>
</div>
<?php layout_end();
