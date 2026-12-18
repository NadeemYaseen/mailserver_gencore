<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/** Dashboard: health, mail flow (24 h), attention items, domains, largest mailboxes. Reads pre-computed metrics + the index. */
require_once __DIR__ . '/layout.php';
require_auth();

$health = metric('health');
$H = $health['v'] ?? [];
$dnsbl = metric('dnsbl')['v'] ?? null;
$idx = metric('indexer');
$pdo = ep_db();
$since = time() - 86400;
$hour0 = intdiv($since, 3600) * 3600;

// mail flow per hour (delivered in/out, bounced) + refusals
$flow = [];
for ($h = $hour0; $h <= time(); $h += 3600) $flow[$h] = ['in' => 0, 'out' => 0, 'bnc' => 0, 'rej' => 0];
$st = $pdo->prepare("SELECT FLOOR(ts/3600)*3600 h,
    SUM(hop=0 AND status='sent' AND relay='dovecot') i,
    SUM(hop=0 AND status='sent' AND relay<>'dovecot' AND relay NOT LIKE 'mlmmj%') o,
    SUM(hop=0 AND status IN ('bounced','expired')) b
    FROM mx_r WHERE ts >= ? GROUP BY h");
$st->execute([$hour0]);
foreach ($st as $r) if (isset($flow[(int)$r['h']])) { $flow[(int)$r['h']]['in'] = (int)$r['i']; $flow[(int)$r['h']]['out'] = (int)$r['o']; $flow[(int)$r['h']]['bnc'] = (int)$r['b']; }
$st = $pdo->prepare("SELECT FLOOR(ts/3600)*3600 h, COUNT(*) c FROM mx_rej WHERE ts >= ? GROUP BY h");
$st->execute([$hour0]);
foreach ($st as $r) if (isset($flow[(int)$r['h']])) $flow[(int)$r['h']]['rej'] = (int)$r['c'];
$tot = ['in' => 0, 'out' => 0, 'bnc' => 0, 'rej' => 0];
foreach ($flow as $f) foreach ($tot as $k => $_) $tot[$k] += $f[$k];

// logins 24 h
$lg = $pdo->query("SELECT SUM(ok=1) ok, SUM(ok=0) bad, COUNT(DISTINCT CASE WHEN ok=1 THEN user END) users FROM lg WHERE ts > UNIX_TIMESTAMP()-86400")->fetch();

// mailboxes
$doms = domains_all();
$mbs = db()->query("SELECT m.username, m.name, m.domain, m.active, COALESCE(u.bytes,0) bytes, m.quota,
    GREATEST(COALESCE(l.imap,0),COALESCE(l.pop3,0)) last_login FROM mailbox m
    LEFT JOIN used_quota u ON u.username=m.username LEFT JOIN last_login l ON l.username=m.username")->fetchAll();
$active = array_filter($mbs, fn($m) => (int)$m['active']);
$disabled = array_filter($mbs, fn($m) => !(int)$m['active']);
$idle = array_filter($active, fn($m) => (int)$m['last_login'] && time() - (int)$m['last_login'] > 30 * 86400);
$never = array_filter($active, fn($m) => !(int)$m['last_login']);
$near = array_filter($active, fn($m) => (int)$m['quota'] > 0 && $m['bytes'] / ((int)$m['quota'] * 1048576) >= 0.9);
usort($mbs, fn($a, $b) => $b['bytes'] <=> $a['bytes']);
$top = array_slice($mbs, 0, 6);

// attention items
$att = [];
$down = array_keys(array_filter($H['services'] ?? [], fn($s) => $s !== 'active'));
if ($down) $att[] = ['b', 'Service down: ' . implode(', ', $down), 'Mail may not be flowing. Check the server.', null];
if (!$health || time() - $health['ts'] > 600) $att[] = ['w', 'Health data is stale', 'The background job last ran ' . ago2($health['ts'] ?? 0) . '.', null];
foreach ($H['certs'] ?? [] as $c) if ($c['days'] < 21) $att[] = [$c['days'] < 7 ? 'b' : 'w', 'TLS certificate expires in ' . $c['days'] . ' days', basename(dirname($c['path'])), null];
if (($dnsbl['listed'] ?? []) !== []) $att[] = ['b', 'Server IP is blacklisted', implode(', ', $dnsbl['listed']), null];
$qn = (int)($H['queue']['count'] ?? 0);
if ($qn > 50) $att[] = ['w', "$qn messages waiting in the queue", 'Remote servers slow or refusing.', 'queue.php'];
if ($near) $att[] = ['w', count($near) . ' mailbox(es) over 90% of quota', implode(', ', array_slice(array_map(fn($m) => $m['username'], $near), 0, 3)), null];
if ($disabled) $att[] = ['w', count($disabled) . ' disabled mailboxes hold ' . fmt_size((int)array_sum(array_column($disabled, 'bytes'))), 'Archive or delete them to free space and reduce risk.', 'domains.php'];
if ($idle || $never) $att[] = ['w', count($idle) . ' idle 30+ days, ' . count($never) . ' never signed in', 'Unused active accounts are easy targets.', 'domains.php'];
$f2b = json_decode((string)@file_get_contents('/var/cache/email-panel/f2b-status.json'), true) ?: [];
foreach ($f2b['ignoreip'] ?? [] as $n) {
    if (in_array($n, ['127.0.0.1', '127.0.0.0/8', '::1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'], true)) continue;
    $note = ep_setting('ignore_note:' . strtolower($n));
    if ($note === '' || stripos($note, 'unknown') !== false)
        $att[] = ['w', 'Whitelist entry of unknown origin: ' . $n, $note ?: 'No note recorded. Never banned, even when guessing passwords.', 'fail2ban.php'];
}
$evs = $pdo->query("SELECT ts, severity, title FROM events WHERE ts > UNIX_TIMESTAMP()-86400 AND severity IN ('high','medium') ORDER BY id DESC LIMIT 4")->fetchAll();

$svcs = $H['services'] ?? [];
$disk = $H['disk'] ?? null;
$cert = null; foreach ($H['certs'] ?? [] as $c) if (!$cert || $c['days'] < $cert['days']) $cert = $c;
$banned = $H['banned'] ?? [];
$bsum = array_sum($banned);
layout_start('Dashboard', 'dashboard', ['crumbs' => [['Overview', null]],
    'actions' => '<span class="note">Updated ' . h(ago2($health['ts'] ?? 0)) . ($idx ? ' · index ' . h($idx['v']['secs'] ?? '') . ' s' : '') . '</span>']);
?>
<div class="card" style="padding:12px 16px"><div class="strip">
  <?php foreach ($svcs as $s => $v): ?><span class="chip"><span class="dot <?= $v === 'active' ? '' : 'b' ?>"></span><?= h(preg_replace('/(-daemon|8\.4-fpm)$/', '', $s)) ?></span><?php endforeach; ?>
  <?php foreach ($H['off'] ?? [] as $s): $vs = $s === 'clamav-daemon'; ?><span class="chip" style="opacity:.75" title="<?= $vs ? 'Virus scanning is switched off. On the server: ./gencore clamav on (needs about 1.5 GB more RAM)' : 'Switched off' ?>"><span class="dot" style="background:var(--muted,#9aa0a6)"></span><?= $vs ? 'Virus scanning · off' : h($s) . ' · off' ?></span><?php endforeach; ?>
  <?php if ($cert): ?><span class="chip"><span class="dot <?= $cert['days'] < 7 ? 'b' : ($cert['days'] < 21 ? 'w' : '') ?>"></span>TLS cert · <?= (int)$cert['days'] ?> days</span><?php endif; ?>
  <?php if ($disk): $dp = $disk['used'] / max(1, $disk['total']); ?><span class="chip"><span class="dot <?= $dp > .9 ? 'b' : ($dp > .8 ? 'w' : '') ?>"></span>Disk <?= fmt_size((int)$disk['used']) ?> / <?= fmt_size((int)$disk['total']) ?></span><?php endif; ?>
  <?php if ($dnsbl): ?><a class="chip" href="security-center.php"><span class="dot <?= $dnsbl['listed'] ? 'b' : '' ?>"></span>Blacklists <?= count($dnsbl['listed']) ?> of <?= (int)$dnsbl['checked'] ?></a><?php endif; ?>
  <a class="chip" href="queue.php"><span class="dot <?= $qn > 50 ? 'w' : ($qn ? 'n' : '') ?>"></span>Queue <?= $qn ?></a>
</div></div>

<div class="grid g-kpi">
  <a class="card kpi" href="maillog.php?q=*&amp;days=1&amp;dir=received&amp;status=delivered" title="Open in Mail Log"><div class="l"><i class="dot" style="background:var(--in)"></i>Received, 24 h</div><div class="v"><?= number_format($tot['in']) ?></div><div class="s">delivered to mailboxes</div></a>
  <a class="card kpi" href="maillog.php?q=*&amp;days=1&amp;dir=sent&amp;status=delivered" title="Open in Mail Log"><div class="l"><i class="dot" style="background:var(--out)"></i>Sent out, 24 h</div><div class="v"><?= number_format($tot['out']) ?></div><div class="s">accepted by other servers</div></a>
  <a class="card kpi" href="maillog.php?q=*&amp;days=1&amp;status=rejected" title="Open in Mail Log"><div class="l"><i class="dot b"></i>Refused at the door</div><div class="v"><?= number_format($tot['rej']) ?></div><div class="s">spam and bad senders</div></a>
  <a class="card kpi" href="maillog.php?q=*&amp;days=1&amp;status=bounced" title="Open in Mail Log"><div class="l"><i class="dot w"></i>Bounced</div><div class="v"><?= number_format($tot['bnc']) ?></div><div class="s">could not be delivered</div></a>
  <a class="card kpi" href="security-center.php" title="Open Security Center"><div class="l">Sign-ins, 24 h</div><div class="v"><?= number_format((int)$lg['ok']) ?></div><div class="s"><?= (int)$lg['users'] ?> people · <?= number_format((int)$lg['bad']) ?> failed</div></a>
  <a class="card kpi" href="fail2ban.php"><div class="l">Banned IPs</div><div class="v"><?= $bsum ?></div><div class="s"><?= h(implode(' · ', array_map(fn($j, $n) => "$j $n", array_keys(array_filter($banned)), array_filter($banned))) ?: 'none') ?></div></a>
</div>

<?php if (is_global_admin()): ?>
<div class="card flowribbon" id="flowribbon" aria-live="polite"><h3>Live mail flow<span class="grow"></span><span class="note" id="flowribbon-state">loading…</span></h3>
  <div class="fr-track" id="flowribbon-track"></div>
  <div class="fr-legend note"><span class="fr-k in">received</span><span class="fr-k out">sent</span><span class="fr-k defer">retrying</span><span class="fr-k bounce">bounced</span><span class="fr-k refused">refused</span><span class="fr-k dlp">data protection</span></div>
</div>
<?php endif; ?>
<div class="grid g-2">
  <?= p2_chart('flow', 'Mail flow', ['link' => '<a href="maillog.php" class="me-2">Open Mail Log</a>', 'height' => 280]) ?>
  <div class="card"><h3>Needs attention<span class="grow"></span><?= $att ? pill((string)count($att), 'w') : pill('All clear', 'ok') ?></h3>
    <div class="list">
      <?php foreach ($att as $a): ?>
        <div class="row"><span class="sev <?= h($a[0]) ?>"></span><div><?= $a[3] ? '<a href="' . h($a[3]) . '"><b>' . h($a[1]) . '</b></a>' : '<b>' . h($a[1]) . '</b>' ?><div class="note"><?= h($a[2]) ?></div></div></div>
      <?php endforeach; ?>
      <?php foreach ($evs as $e): ?>
        <div class="row"><span class="sev <?= $e['severity'] === 'high' ? 'b' : 'w' ?>"></span><div><a href="alerts.php"><b><?= h($e['title']) ?></b></a><div class="note"><?= h(ago2((int)$e['ts'])) ?></div></div></div>
      <?php endforeach; ?>
      <?php if (!$att && !$evs): ?><div class="empty">Nothing needs attention.</div><?php endif; ?>
    </div></div>
</div>

<div class="grid g-3">
  <?php foreach ($doms as $d): $dm = array_filter($active, fn($m) => $m['domain'] === $d['domain']); ?>
  <a class="card" href="domain.php?d=<?= urlencode($d['domain']) ?>">
    <h3><?= h($d['domain']) ?><span class="grow"></span><?= (int)$d['active'] ? pill('Active', 'ok') : pill('Disabled', 'b') ?></h3>
    <dl class="kv"><dt>Mailboxes</dt><dd class="num"><?= (int)$d['active_n'] ?> active · <?= (int)$d['total'] - (int)$d['active_n'] ?> disabled</dd>
      <dt>Storage</dt><dd class="num"><?= fmt_size((int)$d['bytes']) ?></dd>
      <dt>Signed in today</dt><dd class="num"><?= count(array_filter($dm, fn($m) => time() - (int)$m['last_login'] < 86400)) ?></dd></dl></a>
  <?php endforeach; ?>
  <div class="card"><h3>Largest mailboxes</h3><div class="list">
    <?php foreach ($top as $m): ?><div class="row" style="align-items:center"><a href="mailbox.php?u=<?= urlencode($m['username']) ?>" class="wrapany" style="flex:1;min-width:0"><?= h($m['username']) ?></a><?= (int)$m['active'] ? '' : pill('disabled', 'b') ?><span class="num muted"><?= fmt_size((int)$m['bytes']) ?></span></div><?php endforeach; ?>
  </div></div>
</div>
<?php layout_end();
