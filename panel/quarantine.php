<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Quarantine (roadmap M-01): incoming mail that was refused for its spam score, kept for a while so a false alarm
 * can still be delivered. Filled by gencore-quarantine (cron) from the Rspamd plugin gencore_quarantine; release and
 * preview go through gencore-controller. Domain admins see the mail of their own domains. Users can release their
 * own messages in GenCore Mail (Settings → Quarantine).
 */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/controller-lib.php';
require_auth();

$doms = array_values(array_filter(array_column(domains_all(), 'domain'), 'can_domain'));
function q_row(int $id): ?array {
    $st = ep_db()->prepare('SELECT * FROM quarantine WHERE id = ?'); $st->execute([$id]); $r = $st->fetch();
    return $r && can_domain(substr((string)strrchr($r['rcpt'], '@'), 1)) ? $r : null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = (string)($_POST['action'] ?? '');
    $ids = array_map('intval', (array)($_POST['ids'] ?? [$_POST['id'] ?? 0]));
    $ok = 0; $err = [];
    foreach ($ids as $id) {
        $r = q_row($id);
        if (!$r || $r['state'] !== 'held') continue;
        if ($act === 'release' || $act === 'delete') {
            $res = controller_json('quarantine', [$act, (string)$id, current_user()]);
            if (!empty($res['ok'])) {
                $ok++;
                audit('quarantine-' . $act, $r['rcpt'], ['id' => $id, 'from' => $r['sender'], 'subject' => mb_substr($r['subject'], 0, 100)], 'ok',
                      ($act === 'release' ? 'Released to the inbox: ' : 'Removed from the quarantine: ') . mb_substr($r['subject'], 0, 80));
            } else $err[] = (string)($res['error'] ?? 'failed');
        }
    }
    if ($ok) flash('success', $ok . ($act === 'release' ? ' message(s) delivered to the inbox.' : ' message(s) removed.'));
    if ($err) flash('danger', 'Not done: ' . implode('; ', array_unique($err)));
    header('Location: quarantine.php' . (isset($_GET['q']) ? '?q=' . urlencode((string)$_GET['q']) : '')); exit;
}

$view = isset($_GET['id']) ? q_row((int)$_GET['id']) : null;
$q = trim((string)($_GET['q'] ?? '')); $state = in_array($_GET['state'] ?? 'held', ['held', 'released', 'deleted'], true) ? ($_GET['state'] ?? 'held') : 'held';
$rows = []; $kpi = ['held' => 0, 'day' => 0, 'released' => 0]; $ready = true;
try {
    $like = $doms ? '(' . implode(' OR ', array_map(fn($d) => 'rcpt LIKE ' . ep_db()->quote('%@' . $d), $doms)) . ')' : '0';
    $sql = "SELECT id, rcpt, sender, subject, score, symbols, ts, size, preview, state, acted_by, acted_ts, release_req FROM quarantine WHERE $like AND state = ?";
    $args = [$state];
    if ($q !== '') { $sql .= ' AND (rcpt LIKE ? OR sender LIKE ? OR subject LIKE ?)'; array_push($args, "%$q%", "%$q%", "%$q%"); }
    $st = ep_db()->prepare($sql . ' ORDER BY ts DESC LIMIT 300'); $st->execute($args); $rows = $st->fetchAll();
    $k = ep_db()->query("SELECT SUM(state = 'held') held, SUM(state = 'held' AND ts > UNIX_TIMESTAMP() - 86400) day, SUM(state = 'released') released FROM quarantine WHERE $like")->fetch();
    $kpi = array_map('intval', $k ?: $kpi);
} catch (PDOException $e) { $ready = false; }
$days = (int)(ep_db()->query("SELECT v FROM settings WHERE k = 'quarantine_days'")->fetchColumn() ?: 14);

layout_start('Quarantine', 'quarantine', ['crumbs' => [['Mail flow', null]],
    'sub' => "Incoming mail refused as spam. The sender was told it was refused; a copy is kept here for $days days in case it was a mistake."]);
?>
<?php if (!$ready): ?><div class="alert alert-warning">The quarantine table is missing: run the database migrations (gencore-migrate).</div><?php endif; ?>
<?php if ($view): $show = controller_json('quarantine', ['show', (string)$view['id']]); ?>
  <div class="card mb-3"><h3><?= h($view['subject'] ?: '(no subject)') ?><span class="grow"></span><a href="quarantine.php">Close</a></h3>
    <div class="kv small"><div><b>From</b> <?= h($view['sender'] ?: '—') ?></div><div><b>To</b> <?= h($view['rcpt']) ?></div><div><b>Received</b> <?= h(date('d M Y H:i', (int)$view['ts'])) ?></div><div><b>Spam score</b> <?= h($view['score']) ?></div></div>
    <p class="note mt-2"><b>Why:</b> <span class="mono"><?= h($view['symbols']) ?></span></p>
    <?php if (!empty($show['ok'])): ?>
      <details class="mt-2"><summary class="small">Headers</summary><div class="mono small" style="white-space:pre-wrap;max-height:260px;overflow:auto"><?php foreach ($show['headers'] as [$hk, $hv]) echo h($hk . ': ' . $hv) . "\n"; ?></div></details>
      <div class="mt-2" style="white-space:pre-wrap;max-height:360px;overflow:auto;background:var(--surface-2);padding:10px;border-radius:6px"><?= h($show['text'] ?: '(no text)') ?></div>
      <p class="note">Shown as plain text: links and pictures are not loaded.</p>
    <?php else: ?><p class="note">The message itself is not available: <?= h((string)($show['error'] ?? '')) ?></p><?php endif; ?>
    <?php if ($view['state'] === 'held'): ?><form method="post" class="actions"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$view['id'] ?>">
      <button class="btn p" name="action" value="release" data-confirm="Deliver this message to <?= h($view['rcpt']) ?>'s inbox? Only do this if you trust it.">Release to inbox</button>
      <button class="btn btn-danger-ghost" name="action" value="delete">Remove</button></form><?php endif; ?>
  </div>
<?php endif; ?>
<div class="grid g-kpi">
  <a class="card kpi" href="quarantine.php"><div class="l"><span class="dot w"></span>Held</div><div class="v"><?= $kpi['held'] ?></div><div class="s">messages, kept <?= $days ?> days</div></a>
  <a class="card kpi" href="quarantine.php"><div class="l">Last 24 hours</div><div class="v"><?= $kpi['day'] ?></div><div class="s">refused and kept</div></a>
  <a class="card kpi" href="quarantine.php?state=released"><div class="l"><span class="dot"></span>Released</div><div class="v"><?= $kpi['released'] ?></div><div class="s">false alarms delivered</div></a>
</div>
<form class="card flush" method="post"><?= csrf_field() ?>
  <h3 style="padding:14px 18px 0"><?= ['held' => 'Held messages', 'released' => 'Released', 'deleted' => 'Removed'][$state] ?><span class="grow"></span>
    <span class="seg small"><?php foreach (['held' => 'Held', 'released' => 'Released', 'deleted' => 'Removed'] as $k => $l): ?><a class="<?= $state === $k ? 'on' : '' ?>" href="?state=<?= $k ?>"><?= $l ?></a><?php endforeach; ?></span>
    <input type="search" form="qf" name="q" value="<?= h($q) ?>" placeholder="Filter" aria-label="Filter" style="width:160px;padding:3px 8px;margin-left:8px"></h3>
  <div class="tablewrap"><table class="t"><thead><tr><?php if ($state === 'held'): ?><th style="width:28px"><input type="checkbox" aria-label="Select all" onclick="document.querySelectorAll('[name=&quot;ids[]&quot;]').forEach(c => c.checked = this.checked)"></th><?php endif; ?>
    <th>Received</th><th>To</th><th>From / subject</th><th class="num">Score</th><th><?= $state === 'held' ? '' : 'By' ?></th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?>
    <tr><?php if ($state === 'held'): ?><td><input type="checkbox" name="ids[]" value="<?= (int)$r['id'] ?>" aria-label="Select"></td><?php endif; ?>
      <td class="small nowrap"><?= h(date('d M H:i', (int)$r['ts'])) ?></td>
      <td class="small"><?= h($r['rcpt']) ?><?= (int)$r['release_req'] ? ' ' . pill('user asked', 'i') : '' ?></td>
      <td><a href="?id=<?= (int)$r['id'] ?>&amp;state=<?= h($state) ?>"><b><?= h($r['subject'] ?: '(no subject)') ?></b></a><div class="note"><?= h($r['sender'] ?: '—') ?> · <?= h(mb_substr($r['preview'], 0, 110)) ?></div></td>
      <td class="num"><?= h(number_format((float)$r['score'], 1)) ?></td>
      <td class="small"><?= $state === 'held' ? '' : h($r['acted_by']) . '<div class="note">' . h(ago2((int)$r['acted_ts'])) . '</div>' ?></td></tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="6" class="empty"><?= $q !== '' ? 'Nothing matches.' : ($state === 'held' ? 'Nothing in the quarantine.' : 'None.') ?></td></tr><?php endif; ?>
  </tbody></table></div>
  <?php if ($state === 'held' && $rows): ?><div class="actions" style="padding:0 18px 14px">
    <button class="btn" name="action" value="release" data-confirm="Deliver the selected messages to their recipients' inboxes?">Release selected</button>
    <button class="btn btn-danger-ghost" name="action" value="delete" data-confirm="Remove the selected messages from the quarantine?">Remove selected</button></div><?php endif; ?>
</form>
<form id="qf" method="get"><input type="hidden" name="state" value="<?= h($state) ?>"></form>
<?php layout_end(); ?>
