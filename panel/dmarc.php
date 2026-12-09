<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * DMARC reports: what Google, Microsoft, Yahoo... saw arriving "from" our domains, and whether it passed.
 * Data: email-panel-dmarc (hourly) reads the rua mailboxes into emailpanel.dmarc_report / dmarc_rec.
 */
require_once __DIR__ . '/layout.php';
require_auth();

$doms = array_map(fn($x) => $x['domain'], domains_all());
$dm = in_array($_GET['d'] ?? '', $doms, true) ? $_GET['d'] : '';
$days = in_array((int)($_GET['days'] ?? 90), [30, 90, 365], true) ? (int)($_GET['days'] ?? 90) : 90;
$show = in_array($_GET['show'] ?? 'all', ['all', 'pass', 'fail', 'unknown'], true) ? ($_GET['show'] ?? 'all') : 'all';
$since = time() - $days * 86400;
$w = 'date_end > ?' . ($dm !== '' ? ' AND domain = ?' : ''); $args = $dm !== '' ? [$since, $dm] : [$since];
$pdo = ep_db();
$q = function (string $sql) use ($pdo, $args) { $st = $pdo->prepare($sql); $st->execute($args); return $st; };
$PASS = "(dkim_eval = 'pass' OR spf_eval = 'pass')";

$k = $q("SELECT SUM(cnt) n, SUM(IF($PASS, cnt, 0)) ok, COUNT(DISTINCT source_ip) ips, COUNT(DISTINCT org) orgs, COUNT(DISTINCT rid) reps FROM dmarc_rec WHERE $w")->fetch();
$n = (int)$k['n']; $ok = (int)$k['ok']; $bad = $n - $ok; $rate = $n ? $ok / $n * 100 : 0;
$last = $pdo->query('SELECT MAX(received) FROM dmarc_report')->fetchColumn();
$pol = [];
foreach ($pdo->query("SELECT r.domain, r.policy FROM dmarc_report r JOIN (SELECT domain, MAX(date_end) m FROM dmarc_report GROUP BY domain) x ON x.domain = r.domain AND x.m = r.date_end") as $r) $pol[$r['domain']] = $r['policy'];

// every sending source, classified
$classify = 'dmarc_classify';
$src = $q("SELECT source_ip, MAX(src) src, SUM(cnt) n, SUM(IF($PASS, cnt, 0)) ok, GROUP_CONCAT(DISTINCT disposition) disp, GROUP_CONCAT(DISTINCT header_from) hfrom,
    MAX(date_end) last, GROUP_CONCAT(DISTINCT spf_result) spf, GROUP_CONCAT(DISTINCT dkim_result) dkim FROM dmarc_rec WHERE $w GROUP BY source_ip ORDER BY n DESC")->fetchAll();
$groups = ['ok' => 0, 'i' => 0, 'w' => 0, 'b' => 0];
foreach ($src as &$r) { [$r['cls'], $r['what']] = $classify($r); $groups[$r['cls']] += (int)$r['n']; } unset($r);
$order = ['b' => 0, 'w' => 1, 'ok' => 2, 'i' => 3];
usort($src, fn($a, $b) => [$order[$a['cls']], -(int)$a['n']] <=> [$order[$b['cls']], -(int)$b['n']]);
$allsrc = count($src);
$src = array_values(array_filter($src, fn($r) => match ($show) { 'pass' => (int)$r['ok'] >= (int)$r['n'], 'fail' => (int)$r['ok'] < (int)$r['n'], 'unknown' => $r['cls'] === 'b', default => true }));
$spoof = array_values(array_filter($src, fn($r) => $r['cls'] === 'b'));
$fails = $q("SELECT FROM_UNIXTIME(date_end, '%d %b %Y') day, org, source_ip, src, cnt, disposition, header_from, envelope_from, spf_domain, spf_result, dkim_domain, dkim_result
    FROM dmarc_rec WHERE $w AND NOT $PASS ORDER BY date_end DESC LIMIT 60")->fetchAll();
$orgs = $q("SELECT org, COUNT(DISTINCT rid) reps, SUM(cnt) n, SUM(IF($PASS, cnt, 0)) ok, MAX(date_end) last FROM dmarc_rec WHERE $w GROUP BY org ORDER BY n DESC")->fetchAll();
$disp = fn($d) => ['none' => pill('delivered', 'n'), 'quarantine' => pill('to spam', 'w'), 'reject' => pill('rejected', 'b'), 'pass' => pill('delivered', 'n')][$d] ?? pill($d ?: '?', 'n');

$qs = fn(array $x) => 'dmarc.php?' . http_build_query(array_filter(array_merge(['d' => $dm, 'days' => $days, 'show' => $show === 'all' ? null : $show], $x), fn($v) => $v !== '' && $v !== null));
layout_start('DMARC reports', 'dmarc', ['crumbs' => [['Security', null]],
    'sub' => 'What Google, Microsoft, Yahoo and other providers saw arriving "from" your domains, and whether it was really you.',
    'actions' => '<span class="note">Last report received ' . h($last ? ago2((int)$last) : 'never') . ' · imported hourly</span>']);
?>
<div class="toolbar">
  <div class="seg"><a class="<?= $dm === '' ? 'on' : '' ?>" href="<?= h($qs(['d' => null])) ?>">All domains</a><?php foreach ($doms as $x): ?><a class="<?= $dm === $x ? 'on' : '' ?>" href="<?= h($qs(['d' => $x])) ?>"><?= h($x) ?></a><?php endforeach; ?></div>
  <span class="grow"></span>
  <div class="seg"><?php foreach ([30 => '30 days', 90 => '90 days', 365 => '1 year'] as $v => $l): ?><a class="<?= $days === $v ? 'on' : '' ?>" href="<?= h($qs(['days' => $v])) ?>"><?= $l ?></a><?php endforeach; ?></div>
</div>

<div class="grid g-kpi">
  <a class="card kpi" href="<?= h($qs(['show' => null])) ?>#sources" title="Show every sending source"><div class="l">Messages reported</div><div class="v"><?= number_format($n) ?></div><div class="s">by <?= (int)$k['orgs'] ?> providers in <?= number_format((int)$k['reps']) ?> reports</div></a>
  <a class="card kpi" href="<?= h($qs(['show' => 'pass'])) ?>#sources" title="Show sources that passed"><div class="l"><span class="dot <?= $rate >= 98 ? '' : ($rate >= 90 ? 'w' : 'b') ?>"></span>Passed DMARC</div><div class="v"><?= $n ? number_format($rate, 1) . '%' : '—' ?></div><div class="s"><?= number_format($ok) ?> genuine messages</div></a>
  <a class="card kpi" href="<?= h($qs(['show' => 'fail'])) ?>#sources" title="Show sources with failed messages"><div class="l"><span class="dot <?= $bad ? 'w' : 'n' ?>"></span>Failed DMARC</div><div class="v"><?= number_format($bad) ?></div><div class="s">forwarded or spoofed</div></a>
  <a class="card kpi" href="<?= h($qs(['show' => 'unknown'])) ?>#sources" title="Show only servers not allowed to send as you"><div class="l"><span class="dot <?= $groups['b'] ? 'b' : '' ?>"></span>Possible spoofing</div><div class="v"><?= number_format($groups['b']) ?></div><div class="s">from <?= count($spoof) ?> unknown source(s)</div></a>
  <a class="card kpi" href="<?= h($dm !== '' ? 'domain.php?d=' . urlencode($dm) . '&tab=dns' : 'domains.php') ?>" title="DNS records for the domain"><div class="l">Published policy</div><div class="v" style="font-size:20px"><?= $dm !== '' ? h($pol[$dm] ?? '—') : h(implode(' / ', array_unique($pol)) ?: '—') ?></div><div class="s">what providers do with failures</div></a>
</div>

<div class="grid g-2">
  <?= p2_chart('dmarc', 'Messages per day', ['d' => $dm !== '' ? $dm : null, 'default' => $days === 365 ? '365d' : ($days === 30 ? '30d' : '90d'), 'height' => 230, 'ranges' => ['30d' => '30 days', '90d' => '90 days', '365d' => '1 year']]) ?>
  <div class="card"><h3>What this means</h3>
    <div class="list">
      <div class="row"><span class="sev ok"></span><div class="small"><b><?= number_format($groups['ok']) ?></b> sent by your own mail server and passed.</div></div>
      <div class="row"><span class="sev i"></span><div class="small"><b><?= number_format($groups['i']) ?></b> came from other servers but still passed: your messages relayed or forwarded with their signature intact.</div></div>
      <div class="row"><span class="sev w"></span><div class="small"><b><?= number_format($groups['w']) ?></b> forwarded by mail providers (a user's auto-forward). Failing here is normal and harmless.</div></div>
      <div class="row"><span class="sev <?= $groups['b'] ? 'b' : 'ok' ?>"></span><div class="small"><b><?= number_format($groups['b']) ?></b> from unknown servers that are not allowed to send as your domain: <?= $groups['b'] ? 'spoofing attempts or a service you use that is not set up (SPF/DKIM).' : 'none. Nobody is spoofing your domains.' ?></div></div>
    </div>
    <p class="note mt-3">Your policy is <b><?= h(implode(' / ', array_unique($pol)) ?: '?') ?></b>: providers send failing messages to spam. <?php if ($rate >= 99 && !$groups['b']): ?>With this pass rate you could move to <b>p=reject</b> later, so spoofed mail is refused outright.<?php endif; ?></p>
  </div>
</div>

<div class="card flush" id="sources"><h3 style="padding:14px 18px 0">Who sends as your domain <span class="grow"></span><span class="seg seg-sm" style="margin-right:8px"><?php foreach (['all' => 'All', 'pass' => 'Passed', 'fail' => 'Failed', 'unknown' => 'Unknown senders'] as $k => $l): ?><a class="<?= $show === $k ? 'on' : '' ?>" href="<?= h($qs(['show' => $k === 'all' ? null : $k])) ?>#sources"><?= $l ?></a><?php endforeach; ?></span><span class="note"><?= count($src) ?><?= $show !== 'all' ? ' of ' . $allsrc : '' ?> source(s)</span></h3>
  <div class="tablewrap"><table class="t"><thead><tr><th>Source</th><th>Network</th><th>What it is</th><th>Messages</th><th>Passed</th><th>SPF / DKIM</th><th>Result</th><th>Last</th></tr></thead><tbody>
  <?php foreach (array_slice($src, 0, 40) as $r): $p = (int)$r['n'] ? (int)$r['ok'] / (int)$r['n'] * 100 : 0; ?>
    <tr><td class="mono"><?= h($r['source_ip']) ?></td><td class="small"><?= h($r['src'] ?: '—') ?><div class="note"><?= h(str_replace(',', ', ', (string)$r['hfrom'])) ?></div></td>
      <td class="nowrap"><span class="sev <?= $r['cls'] ?>" style="display:inline-block;height:14px;vertical-align:-2px;margin-right:6px"></span><span class="small"><?= h($r['what']) ?></span></td>
      <td class="num"><?= number_format((int)$r['n']) ?></td><td class="num"><?= $p >= 99.5 ? pill('100%', 'ok') : ($p > 0 ? pill(round($p) . '%', 'w') : pill('0%', 'b')) ?></td>
      <td class="small nowrap"><?= h(str_replace(',', '/', (string)$r['spf'])) ?> · <?= h(str_replace(',', '/', (string)$r['dkim'] ?: '—')) ?></td>
      <td><?php foreach (array_unique(explode(',', (string)$r['disp'])) as $d0) echo $disp($d0), ' '; ?></td><td class="small nowrap"><?= h(date('d M', (int)$r['last'])) ?></td></tr>
  <?php endforeach; ?>
  <?php if (!$src): ?><tr><td colspan="8" class="empty"><?= $allsrc ? "No sources match this filter." : "No DMARC data in this period." ?></td></tr><?php endif; ?>
  <?php if (count($src) > 40): ?><tr><td colspan="8" class="note">Showing 40 of <?= count($src) ?>: problems first, then by volume.</td></tr><?php endif; ?>
  </tbody></table></div></div>

<div class="grid g-2">
  <div class="card flush" id="failures"><h3 style="padding:14px 18px 0">Failed messages <span class="grow"></span><span class="note">newest 60</span></h3>
    <div class="tablewrap"><table class="t"><thead><tr><th>Day</th><th>Reported by</th><th>From server</th><th>Count</th><th>Header from</th><th>SPF</th><th>DKIM</th><th>Result</th></tr></thead><tbody>
    <?php foreach ($fails as $f): ?><tr><td class="small nowrap"><?= h($f['day']) ?></td><td class="small"><?= h($f['org']) ?></td>
      <td><span class="mono"><?= h($f['source_ip']) ?></span><div class="note"><?= h($f['src']) ?></div></td><td class="num"><?= (int)$f['cnt'] ?></td><td class="small"><?= h($f['header_from']) ?></td>
      <td class="small"><?= h(($f['spf_domain'] ?: '—') . ' ' . $f['spf_result']) ?></td><td class="small"><?= h(($f['dkim_domain'] ?: '—') . ' ' . $f['dkim_result']) ?></td><td><?= $disp($f['disposition']) ?></td></tr><?php endforeach; ?>
    <?php if (!$fails): ?><tr><td colspan="8" class="empty">No failures in this period.</td></tr><?php endif; ?>
    </tbody></table></div></div>
  <div class="card flush"><h3 style="padding:14px 18px 0">Reporting providers</h3>
    <div class="tablewrap"><table class="t"><thead><tr><th>Provider</th><th>Reports</th><th>Messages</th><th>Passed</th><th>Last</th></tr></thead><tbody>
    <?php foreach ($orgs as $o): ?><tr><td><?= h($o['org']) ?></td><td class="num"><?= number_format((int)$o['reps']) ?></td><td class="num"><?= number_format((int)$o['n']) ?></td>
      <td class="num"><?= (int)$o['n'] ? round((int)$o['ok'] / (int)$o['n'] * 100) . '%' : '—' ?></td><td class="small nowrap"><?= h(date('d M', (int)$o['last'])) ?></td></tr><?php endforeach; ?>
    </tbody></table></div></div>
</div>
<p class="note">Reports reach postmaster@azzmedical.info (the <code>rua</code> addresses in your DMARC records) and are read hourly. Providers send them once a day, so the newest day is usually incomplete.</p>
<?php layout_end();
