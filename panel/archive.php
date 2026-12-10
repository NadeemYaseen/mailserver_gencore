<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Mail archive (roadmap C-08): switch journaling on or off, search the archive, read an archived message, export
 * a search as a zip of .eml files, and verify the hash chain. Global admins only; every view and export is audited.
 * The work is done by gencore-archive (controller for root actions, cron every minute for ingest and exports).
 */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/controller-lib.php';
require_auth();
require_global();

const AR_EXPORTS = '/var/lib/gencore/exports';
$journal = 'gencore-journal@' . SITE_DOMAIN;

// download of a finished export
if (isset($_GET['download'])) {
    $st = ep_db()->prepare("SELECT file FROM archive_exports WHERE id = ? AND state = 'done'");
    $st->execute([(int)$_GET['download']]);
    $f = basename((string)$st->fetchColumn());
    $path = AR_EXPORTS . '/' . $f;
    if ($f === '' || !is_readable($path)) { http_response_code(404); exit('This export is no longer available.'); }
    audit('archive-download', $f, [], 'ok', 'Archive export downloaded');
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $f . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

/** The search as SQL: [where, params]. */
function ar_where(array $g): array {
    $w = ['1']; $a = [];
    $q = trim((string)($g['q'] ?? ''));
    if ($q !== '') {
        $w[] = '(sender LIKE ? OR hdr_rcpts LIKE ? OR env_rcpts LIKE ? OR subject LIKE ? OR msgid = ?)';
        $like = '%' . addcslashes($q, '%_\\') . '%';
        array_push($a, $like, $like, $like, $like, $q);
    }
    if (($t = strtotime((string)($g['from'] ?? ''))) !== false && ($g['from'] ?? '') !== '') { $w[] = 'ts >= ?'; $a[] = $t; }
    if (($t = strtotime((string)($g['to'] ?? ''))) !== false && ($g['to'] ?? '') !== '') { $w[] = 'ts < ?'; $a[] = $t + 86400; }
    return [implode(' AND ', $w), $a];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = (string)($_POST['action'] ?? '');
    try {
        if ($act === 'enable') {
            if (!get_mailbox($journal)) {
                $err = create_mailbox_full($journal, gen_password(32), 'Mail archive (journal)', SITE_DOMAIN, 0);
                if ($err !== '') throw new RuntimeException("Could not create the journal mailbox $journal: $err.");
            }
            ep_setting_set('archive_journal', $journal);
            $r = controller_json('archive', ['enable', $journal]);
            if (empty($r['ok'])) throw new RuntimeException('Postfix did not take the change: ' . ($r['error'] ?? 'no answer'));
            audit('archive-enable', $journal, [], 'ok', 'Mail archive switched on');
            flash('success', 'The archive is on: every message from now on is kept. The first ones show here within a minute.');
        } elseif ($act === 'disable') {
            $r = controller_json('archive', ['disable']);
            if (empty($r['ok'])) throw new RuntimeException('Postfix did not take the change: ' . ($r['error'] ?? 'no answer'));
            audit('archive-disable', $journal, [], 'ok', 'Mail archive switched off');
            flash('success', 'The archive is off. What was archived is kept.');
        } elseif ($act === 'keep') {
            $d = max(0, min(36500, (int)($_POST['keep_days'] ?? 0)));
            ep_setting_set('archive_keep_days', (string)$d);
            audit('archive-keep', (string)$d, [], 'ok', 'Archive retention set');
            flash('success', $d ? "Archived mail is removed after $d days (never while under legal hold)." : 'Archived mail is kept for ever.');
        } elseif ($act === 'verify') {
            $r = controller_json('archive', ['verify']);
            audit('archive-verify', '', $r, !empty($r['ok']) ? 'ok' : 'failed', 'Archive hash chain checked');
            flash(!empty($r['ok']) ? 'success' : 'danger', !empty($r['ok'])
                ? 'Intact: ' . number_format((int)$r['checked']) . ' entries and ' . number_format((int)$r['files']) . ' stored messages match the hash chain (head ' . substr((string)$r['head'], 0, 16) . '…).'
                : 'Problem: ' . ($r['error'] ?? 'the check did not finish'));
        } elseif ($act === 'export') {
            [$w, $a] = ar_where($_POST);
            $st = ep_db()->prepare("SELECT id FROM archive WHERE $w AND path <> '' ORDER BY id LIMIT 20000");
            $st->execute($a);
            $ids = $st->fetchAll(PDO::FETCH_COLUMN);
            if (!$ids) throw new RuntimeException('Nothing to export for this search.');
            $label = trim((string)($_POST['q'] ?? '')) ?: 'everything';
            ep_db()->prepare('INSERT INTO archive_exports (ids, label, created_by, created) VALUES (?, ?, ?, UNIX_TIMESTAMP())')
                ->execute([implode(',', $ids), mb_substr($label . ' ' . ($_POST['from'] ?? '') . '–' . ($_POST['to'] ?? ''), 0, 255), current_user()]);
            audit('archive-export', $label, ['count' => count($ids), 'from' => $_POST['from'] ?? '', 'to' => $_POST['to'] ?? ''], 'ok', 'Archive export requested');
            flash('success', number_format(count($ids)) . ' message(s) will be in the zip within a minute or two; it stays for two days.');
        }
    } catch (RuntimeException $e) {
        flash('danger', $e->getMessage());
    } catch (PDOException $e) {
        flash('danger', 'The archive tables are missing: run the database migrations (0017).');
    }
    header('Location: archive.php'); exit;
}

try { ep_db()->query('SELECT 1 FROM archive LIMIT 1'); $ok = true; } catch (PDOException $e) { $ok = false; }
layout_start('Mail archive', 'archive', ['crumbs' => [['Security', null]],
    'sub' => 'A tamper-evident copy of every message: search, read and export it, even after people delete their mail.']);
if (!$ok): ?><div class="alert alert-danger">The archive tables are missing: run the database migrations (0017).</div><?php layout_end(); exit; endif;

$view = isset($_GET['view']) ? (int)$_GET['view'] : 0;
if ($view):
    $row = ep_db()->prepare('SELECT * FROM archive WHERE id = ?'); $row->execute([$view]); $row = $row->fetch();
    $m = $row ? controller_json('archive', ['show', (string)$view]) : ['ok' => false, 'error' => 'no such entry'];
    audit('archive-view', (string)$view, ['subject' => $row['subject'] ?? ''], !empty($m['ok']) ? 'ok' : 'failed', 'Archived message opened'); ?>
<div class="card"><h3><?= h($row['subject'] ?? 'Archived message') ?: '(no subject)' ?><span class="grow"></span><a class="btn btn-xs" href="archive.php?<?= h(http_build_query(array_diff_key($_GET, ['view' => 1]))) ?>">Back</a></h3>
  <?php if (empty($m['ok'])): ?><div class="alert alert-warning"><?= h((string)($m['error'] ?? 'Could not read it.')) ?></div><?php else: ?>
  <div class="small"><b>Archived</b> <?= h(date('d M Y H:i:s', (int)$row['ts'])) ?> · <b>Envelope recipients</b> <?= h($row['env_rcpts'] ?: 'not known yet') ?> · <b>SHA-256</b> <span class="mono"><?= h($row['sha256']) ?></span></div>
  <details class="mt-2"><summary class="small">All headers</summary><div class="tablewrap"><table class="t small"><?php foreach ($m['headers'] as [$k, $v]): ?><tr><td class="mono"><?= h($k) ?></td><td class="wrapany"><?= h($v) ?></td></tr><?php endforeach; ?></table></div></details>
  <?php if ($m['attachments']): ?><p class="small mt-2"><b>Attachments:</b> <?= h(implode(', ', array_map(fn($a) => $a['name'] . ' (' . number_format($a['size'] / 1024, 0) . ' KB)', $m['attachments']))) ?></p><?php endif; ?>
  <pre class="mt-2" style="white-space:pre-wrap;font-size:13px;max-height:60vh;overflow:auto;border:1px solid var(--tblr-border-color);border-radius:8px;padding:12px"><?= h($m['text']) ?></pre>
  <?php endif; ?>
</div>
<?php layout_end(); exit; endif;

$stat = controller_json('archive', ['status']);
$keep = (int)ep_setting('archive_keep_days', '0');
[$w, $a] = ar_where($_GET);
$searched = isset($_GET['q']) || isset($_GET['from']);
$cnt = ep_db()->prepare("SELECT COUNT(*) FROM archive WHERE $w"); $cnt->execute($a); $total = (int)$cnt->fetchColumn();
$rows = ep_db()->prepare("SELECT id, ts, sender, hdr_rcpts, env_rcpts, subject, size, path FROM archive WHERE $w ORDER BY id DESC LIMIT 200"); $rows->execute($a); $rows = $rows->fetchAll();
$exports = ep_db()->query('SELECT id, label, state, file, count, created_by, created FROM archive_exports WHERE created > UNIX_TIMESTAMP() - 2 * 86400 ORDER BY id DESC LIMIT 10')->fetchAll();
?>
<div class="grid g-2e">
  <div class="card"><h3>Archive<span class="grow"></span><?= !empty($stat['on']) ? pill('on', 'ok') : pill('off', 'n') ?></h3>
    <?php if (empty($stat['ok'])): ?><p class="small text-muted">Status not available: <?= h((string)($stat['error'] ?? 'the helper did not answer')) ?></p><?php else: ?>
    <p class="small"><?= number_format((int)$stat['count']) ?> messages, <?= h(number_format($stat['bytes'] / 1048576, 1)) ?> MB<?= $stat['first'] ? ', since ' . h(date('d M Y', (int)$stat['first'])) : '' ?><?= $stat['purged'] ? ' · ' . number_format((int)$stat['purged']) . ' removed by retention (their entries stay in the chain)' : '' ?>.</p>
    <p class="small">When on, the server keeps a copy of every message it handles (received, sent and internal) in a store that people cannot reach. Each copy is fingerprinted and chained to the one before, so any change or removal shows up when you check the chain.</p>
    <?php endif; ?>
    <div class="actions" style="justify-content:flex-start">
      <?php if (!empty($stat['on'])): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="disable"><button class="btn" type="submit" data-confirm="Stop archiving new mail? What is archived is kept.">Switch off</button></form>
      <?php else: ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="enable"><button class="btn p" type="submit" data-confirm="Keep a copy of every message from now on? This reloads Postfix and creates the mailbox <?= h($journal) ?>.">Switch on</button></form><?php endif; ?>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="verify"><button class="btn" type="submit">Check the chain</button></form>
    </div>
  </div>
  <form class="card" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="keep">
    <h3>Keep archived mail</h3>
    <div class="field" style="max-width:220px"><label for="kd">Days (0 = for ever)</label><input id="kd" name="keep_days" type="number" min="0" max="36500" value="<?= $keep ?>"></div>
    <p class="note mt-1">Older mail is removed every minute, except mail of a mailbox or domain under legal hold (Data protection → Retention). Medical records often must be kept for years.</p>
    <div class="actions"><button class="btn p" type="submit">Save</button></div>
  </form>
</div>

<div class="card mt-3"><h3>Search</h3>
  <form method="get" style="display:flex;gap:8px;flex-wrap:wrap;align-items:end">
    <div class="field" style="flex:2;min-width:220px"><label for="q">Address, subject or Message-ID</label><input id="q" name="q" value="<?= h((string)($_GET['q'] ?? '')) ?>"></div>
    <div class="field"><label for="f">From</label><input id="f" name="from" type="date" value="<?= h((string)($_GET['from'] ?? '')) ?>"></div>
    <div class="field"><label for="t">To</label><input id="t" name="to" type="date" value="<?= h((string)($_GET['to'] ?? '')) ?>"></div>
    <button class="btn p" type="submit">Search</button>
  </form>
  <p class="small mt-2"><?= number_format($total) ?> message(s)<?= $total > 200 ? ', newest 200 shown' : '' ?>.</p>
  <div class="tablewrap"><table class="t"><thead><tr><th>Archived</th><th>From</th><th>To</th><th>Subject</th><th class="num">Size</th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?><tr class="<?= $r['path'] === '' ? 'muted' : '' ?>"><td class="small"><?= h(date('d M Y H:i', (int)$r['ts'])) ?></td><td class="small"><?= h($r['sender']) ?></td>
    <td class="small wrapany"><?= h(mb_strimwidth($r['env_rcpts'] ?: $r['hdr_rcpts'], 0, 90, '…')) ?></td>
    <td><?php if ($r['path'] !== ''): ?><a href="archive.php?<?= h(http_build_query(array_merge($_GET, ['view' => $r['id']]))) ?>"><?= h($r['subject'] ?: '(no subject)') ?></a><?php else: ?><?= h($r['subject']) ?> <span class="note">removed by retention</span><?php endif; ?></td>
    <td class="num small"><?= h(number_format($r['size'] / 1024, 0)) ?> KB</td></tr><?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="5" class="text-muted"><?= $searched ? 'Nothing found.' : 'The archive is empty.' ?></td></tr><?php endif; ?></tbody></table></div>
  <?php if ($total): ?><form method="post" class="mt-2"><?= csrf_field() ?><input type="hidden" name="action" value="export">
    <?php foreach (['q', 'from', 'to'] as $k): ?><input type="hidden" name="<?= $k ?>" value="<?= h((string)($_GET[$k] ?? '')) ?>"><?php endforeach; ?>
    <button class="btn" type="submit">Export <?= $total > 20000 ? 'the first 20,000' : 'these ' . number_format($total) ?> as .eml files (zip)</button></form><?php endif; ?>
</div>
<?php if ($exports): ?>
<div class="card mt-3"><h3>Exports (kept two days)</h3>
  <div class="tablewrap"><table class="t"><thead><tr><th>Asked</th><th>Search</th><th>Messages</th><th></th></tr></thead><tbody>
  <?php foreach ($exports as $x): ?><tr><td class="small"><?= h(ago2((int)$x['created'])) ?> · <?= h($x['created_by']) ?></td><td class="small"><?= h($x['label']) ?></td><td class="num"><?= $x['state'] === 'done' ? number_format((int)$x['count']) : '' ?></td>
    <td><?= $x['state'] === 'done' ? '<a class="btn btn-xs" href="archive.php?download=' . (int)$x['id'] . '">Download</a>' : ($x['state'] === 'new' ? pill('being made', 'i') : pill('failed', 'b') . ' <span class="note">' . h($x['file']) . '</span>') ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
  <p class="note">The zip holds each message as an .eml file and MANIFEST.csv with its SHA-256 and chain value.</p>
</div>
<?php endif; ?>
<?php layout_end(); ?>
