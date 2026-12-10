<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Message trace (roadmap S-03): one message's path through the server. What the Mail Log index knows (sender,
 * client, scanner verdict, every recipient's result), a data-protection hold if there is one, and the raw log lines of
 * Postfix, Dovecot and Rspamd for its queue ids and Message-ID (gencore-trace through the controller).
 * Global admins only: the raw lines of a message can name other domains' recipients.
 */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/controller-lib.php';
require_auth();
require_global();

$q = trim((string)($_GET['q'] ?? ''));
$m = null;
if (preg_match('/^[0-9A-Za-z]{6,20}$/', $q)) {
    $res = mail_search($q, 90, 50);
    foreach ($res['messages'] as $x) if (in_array($q, $x['qids'], true) || $x['root'] === $q) { $m = $x; break; }
}
$logs = null; $hold = null;
if ($m) {
    $logs = controller_json('trace', ['show', implode(',', array_slice($m['qids'], 0, 20)), (string)(int)$m['time'], (string)$m['message_id']]);
    try {
        $st = ep_db()->prepare('SELECT * FROM dlp_holds WHERE qid IN (' . implode(',', array_fill(0, count($m['qids']), '?')) . ') LIMIT 1');
        $st->execute($m['qids']); $hold = $st->fetch() ?: null;
    } catch (PDOException $e) { $hold = null; }
    audit('trace', $q, ['qids' => $m['qids']], 'ok', 'Message trace opened');
}

/** what a log line is about, for the left column */
function tr_kind(string $l): array {
    foreach ([['/postfix\/(?:submission\/|smtps\/)?smtpd/', 'received', 'i'], ['/postfix\/cleanup/', 'accepted', 'i'], ['/postfix\/qmgr.*removed/', 'done', 'ok'],
              ['/postfix\/qmgr/', 'queued', 'n'], ['/status=sent/', 'delivered', 'ok'], ['/status=deferred/', 'deferred', 'w'], ['/status=(bounced|expired)/', 'bounced', 'b'],
              ['/milter-(?:reject|hold|discard)|reject:/', 'refused', 'b'], ['/postfix\/pickup/', 'submitted', 'i'], ['/rspamd/', 'spam filter', 'n'],
              ['/dovecot|lmtp\(/', 'mailbox', 'n'], ['/postfix\/(?:smtp|lmtp)\[/', 'delivery', 'n'], ['/postsuper/', 'admin', 'w']] as [$re, $l2, $c])
        if (preg_match($re, $l)) return [$l2, $c];
    return ['', 'n'];
}

layout_start('Message trace', 'maillog', ['crumbs' => [['Mail flow', null], ['Mail Log', 'maillog.php']],
    'sub' => 'Everything the server logged about one message, from arrival to delivery.']);
?>
<form class="card" method="get" style="display:flex;gap:8px;align-items:end"><div class="field" style="flex:1"><label for="tq">Queue ID</label><input id="tq" name="q" class="mono" value="<?= h($q) ?>" placeholder="for example 4dQx7Z1abcD (Mail Log → details)"></div><button class="btn p" type="submit">Trace</button></form>
<?php if ($q !== '' && !$m): ?><div class="alert alert-warning mt-3">No message with this queue ID in the last 90 days.</div><?php endif; ?>
<?php if ($m): ?>
<div class="card mt-3"><h3><?= h($m['subject'] ?: '(no subject)') ?></h3>
  <div class="grid g-2e small">
    <div><b>From</b> <?= h($m['from'] ?: '<> (bounce)') ?><?= $m['sasl'] ? ' · signed in as ' . h($m['sasl']) : '' ?></div>
    <div><b>Arrived</b> <?= h(date('d M Y H:i:s', (int)$m['time'])) ?><?= $m['client'] ? ' from ' . h($m['client']) : '' ?></div>
    <div><b>Size</b> <?= h(fmt_size((int)$m['size'])) ?> · <b>Queue IDs</b> <span class="mono"><?= h(implode(' › ', $m['qids'])) ?></span></div>
    <div class="wrapany"><b>Message-ID</b> <span class="mono"><?= h($m['message_id'] ?: '—') ?></span></div>
    <?php if ($m['verdict']): ?><div><b>Spam filter</b> <?= h($m['verdict']) ?></div><?php endif; ?>
  </div>
  <h4 class="mt-3" style="font-size:14px">Recipients</h4>
  <div class="tablewrap"><table class="t"><thead><tr><th>Recipient</th><th>Result</th><th>Where to</th><th>Server said</th></tr></thead><tbody>
  <?php foreach ($m['rcpt'] as $r): ?><tr><td class="small wrapany"><?= h($r['to']) ?></td><td><?= status_pill($r['status']) ?><div class="note"><?= h(date('d M H:i:s', (int)$r['time'])) ?> · <?= h($r['dsn']) ?></div></td><td class="small wrapany"><?= h($r['relay']) ?></td><td class="small"><?= h($r['detail']) ?></td></tr><?php endforeach; ?>
  <?php if (!$m['rcpt']): ?><tr><td colspan="4" class="muted">No delivery result yet (in the queue, held, or refused before delivery).</td></tr><?php endif; ?></tbody></table></div>
  <?php if ($hold): ?><div class="alert alert-info small mt-2">Held for approval by the data protection policy "<?= h($hold['rule_name']) ?>": <?= h($hold['state']) ?><?= $hold['acted_by'] ? ' by ' . h($hold['acted_by']) : '' ?>. <a href="dlp.php?tab=held">Held messages</a></div><?php endif; ?>
</div>
<div class="card mt-3"><h3>Log lines<span class="grow"></span><?php if (!empty($logs['ok'])): ?><span class="note"><?= count($logs['lines']) ?> lines<?= !empty($logs['more']) ? ' (first 400)' : '' ?></span><?php endif; ?></h3>
  <?php if (empty($logs['ok'])): ?><div class="alert alert-warning small">Could not read the logs: <?= h((string)($logs['error'] ?? 'unknown error')) ?></div>
  <?php elseif (!$logs['lines']): ?><p class="small muted">The log files that held this message have been rotated away.</p>
  <?php else: ?>
  <div class="tablewrap"><table class="t"><tbody>
  <?php foreach ($logs['lines'] as $x): [$k, $c] = tr_kind($x['l']); $ts = preg_match('/^(\S+T\S+|\w{3}\s+\d+ [\d:]+)/', $x['l'], $mm) ? $mm[1] : ''; ?>
    <tr><td class="nowrap small"><?= $k !== '' ? pill($k, $c) : '' ?></td><td class="mono" style="font-size:12px;white-space:pre-wrap;word-break:break-all"><?= h($ts !== '' ? substr($x['l'], strlen($ts) + 1) : $x['l']) ?><div class="note"><?= h($ts) ?> · <?= h($x['f']) ?></div></td></tr>
  <?php endforeach; ?></tbody></table></div>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php layout_end(); ?>
