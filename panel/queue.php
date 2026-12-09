<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/** Queue manager: what is waiting, why, and retry / hold / release / delete (single or bulk). */
require_once __DIR__ . '/layout.php';
require_auth();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = (string)($_POST['qact'] ?? '');
    $ids = array_values(array_filter(array_map('strval', (array)($_POST['ids'] ?? [])), fn($i) => preg_match('/^[0-9A-Za-z]{8,20}$/', $i)));
    if (!in_array($act, ['retry', 'hold', 'release', 'delete'], true) || !$ids) {
        flash('danger', 'Pick one or more messages and an action.');
    } else {
        $r = tool_exec(array_merge(['queue-act', $act], array_slice($ids, 0, 500)));
        flash(!empty($r['ok']) ? 'success' : 'danger', !empty($r['ok']) ? $r['message'] : ($r['error'] ?? 'Failed.'));
        if ($act === 'delete') alert_event('panel-queue', 'medium', 'Queue: ' . count($ids) . ' message(s) deleted by ' . current_user(), implode(' ', array_slice($ids, 0, 50)), 'panel-queue:' . time());
    }
    header('Location: queue.php?' . http_build_query(['f' => $_POST['f'] ?? null, 'state' => $_POST['state'] ?? null]));
    exit;
}

$r = tool_exec(['queue']);
$items = $r['items'] ?? [];
$f = trim((string)($_GET['f'] ?? ''));
$state = in_array($_GET['state'] ?? 'all', ['all', 'deferred', 'active', 'hold'], true) ? ($_GET['state'] ?? 'all') : 'all';
$shown = array_values(array_filter($items, function ($i) use ($f, $state) {
    if ($state !== 'all' && $i['queue'] !== $state) return false;
    return $f === '' || str_contains(strtolower($i['id'] . ' ' . $i['sender'] . ' ' . implode(' ', $i['rcpts']) . ' ' . $i['reason']), strtolower($f));
}));
if (($_GET['export'] ?? '') === 'csv') {
    audit('export-csv', 'queue', ['rows' => count($shown), 'filter' => $f], 'ok', 'Queue exported');
    csv_out('queue-' . date('Ymd-Hi') . '.csv', ['queue_id', 'state', 'arrived', 'size', 'from', 'to', 'reason'],
        array_map(fn($i) => [$i['id'], $i['queue'], date('Y-m-d H:i:s', $i['arrival']), $i['size'], $i['sender'], implode(' ', $i['rcpts']), $i['reason']], $shown));
}
$by = []; foreach ($items as $i) { $k = $i['reason_short'] ?: 'waiting'; $by[$k] = ($by[$k] ?? 0) + 1; } arsort($by);
$senders = []; foreach ($items as $i) { $senders[$i['sender'] ?: '<>'] = ($senders[$i['sender'] ?: '<>'] ?? 0) + 1; } arsort($senders);
$cnt = ['all' => count($items)]; foreach ($items as $i) $cnt[$i['queue']] = ($cnt[$i['queue']] ?? 0) + 1;
$qs = fn(array $o = []) => h('queue.php?' . http_build_query(array_merge(['f' => $f ?: null, 'state' => $state], $o)));
layout_start('Queue', 'queue', ['crumbs' => [['Mail flow', null]], 'sub' => 'Accepted but not yet delivered. Postfix retries automatically for up to 5 days, then bounces to the sender.',
    'actions' => '<a class="btn" href="' . $qs(['export' => 'csv']) . '">Export CSV</a>']);
?>
<?php if (empty($r['ok'])): ?><div class="alert alert-danger"><?= h((string)($r['error'] ?? 'Could not read the queue.')) ?></div><?php endif; ?>
<div class="grid g-kpi">
  <a class="card kpi" href="queue.php" title="Show the whole queue"><div class="l">Waiting</div><div class="v"><?= count($items) ?></div><div class="s"><?= (int)($cnt['deferred'] ?? 0) ?> deferred · <?= (int)($cnt['active'] ?? 0) ?> active · <?= (int)($cnt['hold'] ?? 0) ?> on hold</div></a>
  <a class="card kpi" href="queue.php?state=deferred" title="Show deferred mail"><div class="l">Oldest</div><div class="v"><?= $items ? h(ago2(min(array_column($items, 'arrival')))) : '—' ?></div><div class="s">bounces after 5 days</div></a>
  <a class="card kpi" href="queue.php" title="Show the whole queue"><div class="l">Size</div><div class="v"><?= fmt_size((int)array_sum(array_column($items, 'size'))) ?></div><div class="s">total</div></a>
  <a class="card kpi" href="<?= $senders ? h('queue.php?f=' . urlencode((string)array_key_first($senders))) : 'queue.php' ?>" title="Show this sender's queued mail"><div class="l">Top sender</div><div class="v" style="font-size:15px;word-break:break-all"><?= $senders ? h((string)array_key_first($senders)) : '—' ?></div><div class="s"><?= $senders ? reset($senders) . ' waiting' : '' ?></div></a>
</div>
<?php if ($by): ?><div class="card"><h3>Why mail is waiting</h3><div class="list"><?php foreach (array_slice($by, 0, 6, true) as $k => $n): ?>
  <div class="row"><span class="sev w"></span><a style="flex:1" href="<?= $qs(['f' => substr($k, 0, 40)]) ?>"><?= h($k) ?></a><b class="num"><?= $n ?></b></div><?php endforeach; ?></div></div><?php endif; ?>

<form class="toolbar" method="get">
  <input type="search" name="f" value="<?= h($f) ?>" placeholder="Filter by sender, recipient, reason or queue ID" style="min-width:300px">
  <div class="seg"><?php foreach (['all' => 'All', 'deferred' => 'Deferred', 'active' => 'Active', 'hold' => 'On hold'] as $k => $l): ?><a class="<?= $state === $k ? 'on' : '' ?>" href="<?= $qs(['state' => $k]) ?>"><?= $l ?> <span class="muted"><?= (int)($cnt[$k] ?? 0) ?></span></a><?php endforeach; ?></div>
  <button class="btn" type="submit">Filter</button><span class="grow"></span><span class="note"><?= count($shown) ?> shown</span>
</form>

<form method="post" id="qf"><?= csrf_field() ?><input type="hidden" name="f" value="<?= h($f) ?>"><input type="hidden" name="state" value="<?= h($state) ?>">
  <div class="selbar" id="qbar" hidden><b><span id="qn">0</span> selected</b>
    <button class="btn" type="submit" name="qact" value="retry">Retry now</button>
    <button class="btn" type="submit" name="qact" value="hold">Hold</button>
    <button class="btn" type="submit" name="qact" value="release">Release</button>
    <button class="btn d" type="submit" name="qact" value="delete" data-confirm="Delete the selected messages from the queue? They will never be delivered and the senders are not told." data-confirm-type="delete">Delete</button>
  </div>
  <div class="card flush"><div class="tablewrap"><table class="t">
    <thead><tr><th><input type="checkbox" id="qall" aria-label="Select all shown"></th><th>Queue ID</th><th>State</th><th>Arrived</th><th>From</th><th>To</th><th>Reason</th></tr></thead><tbody>
    <?php foreach (array_slice($shown, 0, 500) as $i): ?><tr>
      <td><input type="checkbox" name="ids[]" value="<?= h($i['id']) ?>" class="qc" aria-label="Select <?= h($i['id']) ?>"></td>
      <td class="mono"><a href="maillog.php?<?= h(http_build_query(['q' => $i['id'], 'days' => 90])) ?>"><?= h($i['id']) ?></a></td>
      <td><?= pill($i['queue'], $i['queue'] === 'hold' ? 'i' : ($i['queue'] === 'deferred' ? 'w' : 'n')) ?></td>
      <td class="num small nowrap"><?= h(ago2((int)$i['arrival'])) ?></td>
      <td class="small wrapany"><?= h($i['sender'] ?: '<>') ?></td>
      <td class="small wrapany"><?= h(implode(', ', array_slice($i['rcpts'], 0, 3))) ?><?= count($i['rcpts']) > 3 ? ' +' . (count($i['rcpts']) - 3) : '' ?></td>
      <td class="small"><?= h($i['reason']) ?></td></tr><?php endforeach; ?>
    <?php if (!$shown): ?><tr><td colspan="7" class="empty">Nothing waiting<?= $f !== '' ? ' that matches' : '' ?>.</td></tr><?php endif; ?>
    </tbody></table></div></div>
</form>
<script>
(function(){var all=document.getElementById('qall'),bar=document.getElementById('qbar'),n=document.getElementById('qn');
function upd(){var c=document.querySelectorAll('.qc:checked').length;n.textContent=c;bar.hidden=!c;}
if(all)all.addEventListener('change',function(){document.querySelectorAll('.qc').forEach(function(x){x.checked=all.checked;});upd();});
document.querySelectorAll('.qc').forEach(function(x){x.addEventListener('change',upd);});})();
</script>
<?php layout_end();
