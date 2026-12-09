<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/** All domains: overview cards and table. Domain creation/editing stays on Domain settings. */
require_once __DIR__ . '/layout.php';
require_auth();
$doms = domains_all();
$dns = metric('dns')['v'] ?? [];
layout_start('All domains', 'domains', ['crumbs' => [['Domains', null]],
    'actions' => '<a class="btn" href="domain-admin.php">Domain settings</a><a class="btn p" href="domain-admin.php#add">+ Add domain</a>']);
?>
<div class="card flush"><div class="tablewrap"><table class="t">
  <thead><tr><th>Domain</th><th>Mailboxes</th><th>Storage</th><th>Lists</th><th>Mail security</th><th>Status</th></tr></thead><tbody>
  <?php foreach ($doms as $d):
      $x = $dns[$d['domain']] ?? [];
      $lists = db()->prepare('SELECT COUNT(*) FROM maillists WHERE domain = ?'); $lists->execute([$d['domain']]);
      $as = []; foreach (dns_assess($d['domain'], $x ?: null) as $r) $as[$r[0]] = $r[3]; ?>
  <tr class="click" data-href="domain.php?d=<?= urlencode($d['domain']) ?>">
    <td><a href="domain.php?d=<?= urlencode($d['domain']) ?>"><b><?= h($d['domain']) ?></b></a><div class="note"><?= h($d['description'] ?: '') ?></div></td>
    <td class="num"><?= (int)$d['active_n'] ?> <span class="muted">/ <?= (int)$d['total'] ?></span></td>
    <td class="num"><?= fmt_size((int)$d['bytes']) ?></td>
    <td class="num"><?= (int)$lists->fetchColumn() ?></td>
    <td><a href="domain.php?d=<?= urlencode($d['domain']) ?>&amp;tab=dns" style="text-decoration:none"><?php foreach (['spf' => 'SPF', 'dkim' => 'DKIM', 'dmarc' => 'DMARC', 'mtasts' => 'MTA-STS', 'ns' => 'DNS', 'ptr' => 'rDNS'] as $k => $l) echo pill($l, $as[$k] ?? 'n'), ' '; ?></a></td>
    <td><?= (int)$d['active'] ? pill('Active', 'ok') : pill('Disabled', 'b') ?></td>
  </tr>
  <?php endforeach; ?>
  </tbody></table></div></div>
<p class="note">Open a domain to manage its mailboxes, lists, limits, access policy and DNS. Mail security: green good, amber can be tighter, red a problem, grey not set. Click the badges for details and ready-to-paste DNS records.</p>
<?php layout_end();
