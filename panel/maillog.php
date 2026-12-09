<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/** Mail Log on the 90-day index: filters, paging, CSV export. */
require_once __DIR__ . '/layout.php';
require_auth();

const ML_PER = 100;
$q = trim((string)($_GET['q'] ?? ''));
$days = in_array((int)($_GET['days'] ?? 3), [1, 3, 7, 14, 30, 90], true) ? (int)($_GET['days'] ?? 3) : 3;
$dir = in_array($_GET['dir'] ?? 'both', ['both', 'sent', 'received'], true) ? ($_GET['dir'] ?? 'both') : 'both';
$status = in_array($_GET['status'] ?? 'any', ['any', 'delivered', 'deferred', 'bounced', 'rejected', 'failed', 'problem'], true) ? ($_GET['status'] ?? 'any') : 'any';
$noauto = !empty($_GET['noauto']);
$text = trim((string)($_GET['text'] ?? ''));
$res = $q !== '' ? mail_search($q, $days) : null;
$rows = $res ? mail_filter(scope_messages($res['messages']), $q, $dir, $status, $noauto, $text) : [];
$rej = $res && in_array($status, ['any', 'rejected', 'problem'], true) && $dir !== 'sent' ? scope_rejects($res['rejects']) : [];
if ($text !== '') $rej = array_values(array_filter($rej, fn($r) => str_contains(strtolower($r['sender'] . ' ' . $r['rcpt'] . ' ' . $r['reason']), strtolower($text))));

if ($res && ($_GET['export'] ?? '') === 'csv') {
    audit('export-csv', $q, ['days' => $days, 'dir' => $dir, 'status' => $status, 'noauto' => $noauto, 'text' => $text, 'rows' => count($rows)], 'ok', 'Mail log exported');
    $out = [];
    foreach ($rows as $m) foreach ($m['rcpt'] ?: [['to' => '', 'status' => '', 'dsn' => '', 'relay' => '', 'detail' => '', 'time' => $m['time']]] as $r)
        $out[] = [date('Y-m-d H:i:s', (int)($r['time'] ?: $m['time'])), $m['from'], $r['to'], $r['status'], $r['dsn'], $r['relay'], $r['detail'], $m['subject'], $m['via'], $m['size'], implode(' > ', $m['qids']), $m['message_id'], $m['verdict']];
    foreach ($rej as $r) $out[] = [date('Y-m-d H:i:s', (int)$r['ts']), $r['sender'], $r['rcpt'], 'refused', '', $r['client'], $r['reason'], '', 'refused at SMTP', '', '', '', ''];
    csv_out('maillog-' . ($q === '*' ? 'all' : $q) . '-' . date('Ymd-Hi') . '.csv', ['time', 'from', 'to', 'status', 'dsn', 'relay', 'detail', 'subject', 'via', 'size_bytes', 'queue_ids', 'message_id', 'scanner'], $out);
}

$pages = max(1, (int)ceil(count($rows) / ML_PER));
$page = min($pages, max(1, (int)($_GET['page'] ?? 1)));
$shown = array_slice($rows, ($page - 1) * ML_PER, ML_PER);
$qs = fn(array $o = []) => h('maillog.php?' . http_build_query(array_merge(['q' => $q, 'days' => $days, 'dir' => $dir, 'status' => $status, 'noauto' => $noauto ? 1 : null, 'text' => $text ?: null, 'page' => $page], $o)));
$range = metric('indexer');
layout_start('Mail Log', 'maillog', ['crumbs' => [['Mail flow', null]], 'actions' => pill('Indexed · 90 days', 'ok')]);
?>
<form class="card toolbar" method="get">
  <input type="search" name="q" value="<?= h($q) ?>" placeholder="address, domain, IP, queue ID or text (* = all mail)" style="min-width:300px;flex:1" aria-label="Search" required autofocus>
  <select name="days" aria-label="Period"><?php foreach ([1, 3, 7, 14, 30, 90] as $k): ?><option value="<?= $k ?>" <?= $days === $k ? 'selected' : '' ?>>Last <?= $k === 1 ? '24 hours' : "$k days" ?></option><?php endforeach; ?></select>
  <select name="dir" aria-label="Direction"><?php foreach (['both' => 'Sent + received', 'sent' => 'Sent only', 'received' => 'Received only'] as $k => $l): ?><option value="<?= $k ?>" <?= $dir === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
  <select name="status" aria-label="Result"><?php foreach (['any' => 'Any result', 'delivered' => 'Delivered', 'deferred' => 'Deferred', 'bounced' => 'Bounced / expired', 'rejected' => 'Rejected', 'failed' => 'Bounced or rejected', 'problem' => 'Any problem'] as $k => $l): ?><option value="<?= $k ?>" <?= $status === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
  <label class="small"><input type="checkbox" name="noauto" value="1" <?= $noauto ? 'checked' : '' ?>> Hide bounces &amp; auto-replies</label>
  <input type="text" name="text" value="<?= h($text) ?>" placeholder="subject / address contains…" aria-label="Text filter">
  <button class="btn p" type="submit">Search</button>
</form>
<?php if (!$res): ?>
  <div class="card"><p class="note">Search by full address (<span class="mono">postmaster@azzmedical.info</span>), domain (<span class="mono">gmail.com</span> includes subdomains), sender IP, queue ID, or any text in a subject or address. "Sent" means the term is the sender, signed-in user or client; "Received" means it is a recipient.</p></div>
<?php else:
    $c = ['sent' => 0, 'deferred' => 0, 'bad' => 0];
    foreach ($rows as $m) foreach ($m['rcpt'] as $r) { if ($r['status'] === 'sent') $c['sent']++; elseif ($r['status'] === 'deferred') $c['deferred']++; else $c['bad']++; } ?>
  <div class="grid g-kpi">
    <a class="card kpi" href="<?= $qs(['status' => 'any', 'page' => null]) ?>" title="Show every message"><div class="l">Messages</div><div class="v"><?= number_format(count($rows)) ?></div><div class="s"><?= count($rows) !== $res['total'] ? 'of ' . number_format($res['total']) . ' found' : 'found' ?> in <?= (int)$res['ms'] ?> ms</div></a>
    <a class="card kpi" href="<?= $qs(['status' => 'delivered', 'page' => null]) ?>" title="Show delivered mail only"><div class="l"><span class="dot"></span>Delivered</div><div class="v"><?= number_format($c['sent']) ?></div><div class="s">recipients</div></a>
    <a class="card kpi" href="<?= $qs(['status' => 'deferred', 'page' => null]) ?>" title="Show mail still being retried"><div class="l"><span class="dot w"></span>Deferred</div><div class="v"><?= number_format($c['deferred']) ?></div><div class="s">still retrying</div></a>
    <a class="card kpi" href="<?= $qs(['status' => 'failed', 'page' => null]) ?>" title="Show bounced and rejected mail"><div class="l"><span class="dot b"></span>Bounced / rejected</div><div class="v"><?= number_format($c['bad']) ?></div><div class="s">recipients</div></a>
    <a class="card kpi" href="<?= $qs(['status' => in_array($status, ['any', 'rejected', 'problem'], true) ? $status : 'any', 'dir' => $dir === 'sent' ? 'both' : $dir, 'page' => null]) ?>#refused" title="Jump to the refused connections"><div class="l">Refused at the door</div><div class="v"><?= number_format(count($rej)) ?></div><div class="s">never accepted</div></a>
  </div>
  <div class="toolbar"><?php if ($pages > 1): ?><div class="pager"><?php if ($page > 1): ?><a class="btn btn-xs" href="<?= $qs(['page' => $page - 1]) ?>">← Newer</a><?php endif; ?>Page <?= $page ?> of <?= $pages ?><?php if ($page < $pages): ?><a class="btn btn-xs" href="<?= $qs(['page' => $page + 1]) ?>">Older →</a><?php endif; ?></div><?php endif; ?>
    <span class="grow"></span><?php if ($rows || $rej): ?><a class="btn" href="<?= $qs(['export' => 'csv', 'page' => null]) ?>">Export CSV (<?= count($rows) + count($rej) ?>)</a><?php endif; ?></div>
  <div class="card flush"><?= render_mail_table($shown) ?></div>
  <?php if ($rej): ?>
  <div class="card flush" id="refused"><h3 style="padding:14px 16px 0">Refused before acceptance <span class="muted">· <?= count($rej) ?></span></h3><p class="note" style="padding:0 16px">The sending server was turned away during the SMTP conversation; nothing was stored.</p>
    <div class="tablewrap"><table class="t"><thead><tr><th>Time</th><th>From</th><th>To</th><th>Client</th><th>Reason</th></tr></thead><tbody>
    <?php foreach (array_slice($rej, 0, 200) as $r): ?><tr><td class="num small nowrap"><?= h(date('d M H:i', (int)$r['ts'])) ?></td><td class="small wrapany"><?= h($r['sender'] ?: '<>') ?></td><td class="small wrapany"><?= h($r['rcpt']) ?></td><td class="mono small"><?= h($r['client']) ?></td><td class="small"><?= h($r['reason']) ?></td></tr><?php endforeach; ?>
    </tbody></table></div></div>
  <?php endif; ?>
<?php endif; ?>
<?php layout_end();
