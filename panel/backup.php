<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Backups (roadmap D-08): encrypted archives of the whole server (mail, databases, DKIM keys, calendars, settings),
 * made every night and on demand, with download, test (decrypt and read every byte) and delete. Made by
 * gencore-backup through gencore-controller; restoring is done on a new server (setup wizard or ./gencore restore).
 * Super admins only: an archive holds every mailbox.
 */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/controller-lib.php';
require_auth();
require_super();

const BK_NAME = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,200}\.tar\.zst\.gpg$/';
$list = controller_json('backup', ['list']);
$archives = array_values(array_filter($list['archives'] ?? [], fn($a) => $a['where'] === 'backups'));
$names = array_column($archives, 'name');

// download: the archive is encrypted; readable by the panel's group (gencore-backup sets 0640 root:www-data)
if (isset($_GET['download'])) {
    $n = (string)$_GET['download'];
    $f = rtrim((string)($list['dir'] ?? ''), '/') . '/' . $n;
    if (!preg_match(BK_NAME, $n) || !in_array($n, $names, true) || !is_readable($f)) { http_response_code(404); exit('Not found'); }
    audit('backup-download', $n, '', 'ok', 'Backup downloaded');
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $n . '"');
    header('Content-Length: ' . filesize($f));
    header('X-Content-Type-Options: nosniff');
    readfile($f); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = (string)($_POST['action'] ?? '');
    $n = (string)($_POST['name'] ?? '');
    if ($act === 'now') {
        $r = controller_json('backup', ['start', 'create']);
        audit('backup-create', SITE_HOST, '', !empty($r['ok']) ? 'ok' : 'failed', !empty($r['ok']) ? 'Backup started' : (string)($r['error'] ?? ''));
        flash(!empty($r['ok']) ? 'success' : 'danger', !empty($r['ok']) ? 'Backup started. This page updates when it is done.' : 'Could not start: ' . ($r['error'] ?? 'unknown error'));
    } elseif ($act === 'test' && in_array($n, $names, true)) {
        $r = controller_json('backup', ['start', 'verify', $n]);
        audit('backup-test', $n, '', !empty($r['ok']) ? 'ok' : 'failed', 'Backup test started');
        flash(!empty($r['ok']) ? 'success' : 'danger', !empty($r['ok']) ? 'Testing the backup: it is decrypted and read completely.' : 'Could not start: ' . ($r['error'] ?? 'unknown error'));
    } elseif ($act === 'delete' && in_array($n, $names, true)) {
        $r = controller_json('backup', ['delete', $n]);
        audit('backup-delete', $n, '', !empty($r['ok']) ? 'ok' : 'failed', 'Backup deleted');
        flash(!empty($r['ok']) ? 'success' : 'danger', !empty($r['ok']) ? 'Backup deleted.' : 'Could not delete: ' . ($r['error'] ?? 'unknown error'));
    } elseif ($act === 'schedule') {
        $auto = !empty($_POST['auto']) ? '1' : '0';
        $hour = max(0, min(23, (int)($_POST['hour'] ?? 3)));
        $keep = max(1, min(365, (int)($_POST['keep'] ?? 7)));
        ep_setting_set('backup_auto', $auto); ep_setting_set('backup_hour', (string)$hour); ep_setting_set('backup_keep', (string)$keep);
        audit('backup-schedule', SITE_HOST, ['auto' => $auto, 'hour' => $hour, 'keep' => $keep], 'ok', 'Backup schedule saved');
        flash('success', 'Saved.');
    }
    header('Location: backup.php'); exit;
}

$job = controller_json('backup', ['job']);
$running = ($job['state'] ?? '') === 'running';
$last = json_decode(ep_setting('backup_last'), true) ?: null;
$auto = ep_setting('backup_auto', '1') === '1';
$hour = (int)ep_setting('backup_hour', '3');
$keep = (int)ep_setting('backup_keep', '7');
$total = array_sum(array_column($archives, 'size'));
$newest = $archives[0]['mtime'] ?? 0;
$docker = getenv('GENCORE_SERVICE') !== false && getenv('GENCORE_SERVICE') !== '';

if ($running) header('Refresh: 4');
layout_start('Backups', 'backup', ['crumbs' => [['Administration', null]],
    'sub' => 'Encrypted copies of the whole server: mailboxes and mail, domains and settings, DKIM keys, calendars and contacts.']);
?>
<?php if (isset($list['ok']) && !$list['ok']): ?><div class="alert alert-danger"><?= h((string)($list['error'] ?? 'The backup helper is not available.')) ?></div><?php endif; ?>
<?php if ($running): ?>
<div class="alert alert-info"><?= ($job['job'] ?? '') === 'create' ? 'Making a backup' : 'Testing ' . h((string)$job['name']) ?>: <?= h((string)($job['step'] ?? '')) ?>… started <?= h(ago2((int)($job['started'] ?? time()))) ?>. This page updates by itself.</div>
<?php elseif (($job['state'] ?? '') === 'failed' && time() - (int)($job['ended'] ?? 0) < 86400): ?>
<div class="alert alert-danger"><b><?= ($job['job'] ?? '') === 'create' ? 'The backup failed' : 'The test failed: the backup cannot be restored' ?>.</b> <span class="mono"><?= h(trim(substr((string)($job['error'] ?? ''), -400))) ?></span></div>
<?php elseif (($job['job'] ?? '') === 'verify' && ($job['state'] ?? '') === 'ok' && time() - (int)($job['ended'] ?? 0) < 86400): $res = $job['result'] ?? []; ?>
<div class="alert alert-success"><b>Test passed:</b> <span class="mono"><?= h((string)$job['name']) ?></span> opens with this server's passphrase and is complete: <?= (int)($res['messages'] ?? 0) ?> messages, <?= (int)($res['files'] ?? 0) ?> files (<?= h(format_bytes((int)($res['bytes'] ?? 0))) ?> unpacked), databases <?= h(implode(', ', $res['databases'] ?? [])) ?>.</div>
<?php endif; ?>

<div class="g-kpi">
  <div class="card kpi"><div class="l">Newest backup</div><div class="v"><?= $newest ? h(ago2((int)$newest)) : '—' ?></div><div class="s"><?= $newest ? h(date('d M Y H:i', (int)$newest)) : 'none yet' ?></div></div>
  <div class="card kpi"><div class="l">Kept</div><div class="v"><?= count($archives) ?></div><div class="s"><?= h(format_bytes((int)$total)) ?> in all</div></div>
  <div class="card kpi"><div class="l">Nightly backup</div><div class="v"><?= $auto ? sprintf('%02d:00', $hour) : 'off' ?></div><div class="s"><?= $last ? (!empty($last['ok']) ? 'last ran ' . h(ago2((int)$last['ts'])) : 'last run FAILED ' . h(ago2((int)$last['ts']))) : 'not run yet' ?></div></div>
</div>

<div class="grid g-2">
  <div style="display:flex;flex-direction:column;gap:16px;min-width:0">
    <div class="card flush"><h3 style="padding:14px 18px 0">Archives<span class="grow"></span>
        <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="now"><button class="btn p btn-xs" type="submit" <?= $running ? 'disabled' : '' ?>>Back up now</button></form></h3>
      <div class="tablewrap"><table class="t"><thead><tr><th>Backup</th><th class="num">Size</th><th>Made</th><th class="actions-cell"></th></tr></thead><tbody>
      <?php foreach ($archives as $a): ?>
        <tr><td class="mono"><?= h($a['name']) ?></td><td class="num nowrap"><?= h(format_bytes((int)$a['size'])) ?></td><td class="small nowrap"><?= h(date('d M Y H:i', (int)$a['mtime'])) ?></td>
          <td class="actions-cell nowrap"><a class="btn btn-xs" href="backup.php?download=<?= urlencode($a['name']) ?>">Download</a>
            <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="name" value="<?= h($a['name']) ?>">
              <button class="btn btn-xs" type="submit" name="action" value="test" <?= $running ? 'disabled' : '' ?>>Test</button>
              <button class="btn btn-xs btn-danger-ghost" type="submit" name="action" value="delete" data-confirm="Delete the backup <?= h($a['name']) ?>? It cannot be brought back.">Delete</button></form></td></tr>
      <?php endforeach; ?>
      <?php if (!$archives): ?><tr><td colspan="4" class="empty">No backups yet. Make the first one with "Back up now".</td></tr><?php endif; ?>
      </tbody></table></div>
      <p class="note" style="padding:0 18px 14px">Stored in <span class="mono"><?= h($docker ? 'backups/ next to ./gencore on the server' : (string)($list['dir'] ?? '')) ?></span>. Copy them to another place too: a backup on the same disk does not survive a lost disk.</p>
    </div>
  </div>
  <div style="display:flex;flex-direction:column;gap:16px;min-width:0">
    <form class="card" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="schedule">
      <h3>Schedule</h3>
      <label class="small"><input type="checkbox" name="auto" value="1" <?= $auto ? 'checked' : '' ?>> Make a backup every night</label>
      <div class="grid g-2e mt-2">
        <div class="field"><label for="bh">At</label><select id="bh" name="hour"><?php for ($i = 0; $i < 24; $i++): ?><option value="<?= $i ?>" <?= $i === $hour ? 'selected' : '' ?>><?= sprintf('%02d:00', $i) ?></option><?php endfor; ?></select></div>
        <div class="field"><label for="bk">Keep the newest</label><input id="bk" name="keep" type="number" min="1" max="365" value="<?= $keep ?>"></div>
      </div>
      <small class="note">Server time (<?= h(date_default_timezone_get()) ?>). Older backups are deleted after each new one. A failed backup raises a high alert.</small>
      <div class="actions"><button class="btn p" type="submit">Save</button></div>
    </form>
    <div class="card"><h3>Passphrase</h3>
      <p class="small">Every backup is encrypted (AES-256) with this server's passphrase<?= $docker ? ', in <span class="mono">docker/backup.passphrase</span>' : '' ?>. <b>Keep a copy somewhere else</b>, for example in a password manager: without it no backup can be opened, not even by us.</p></div>
    <div class="card"><h3>Restoring</h3>
      <p class="small">Install GenCore on the new server, then choose <b>Restore from a GenCore backup</b> in the setup wizard, or run <span class="mono">./gencore restore FILE</span> there. Everything comes back as it was in the backup. "Test" above checks a backup without changing anything.</p></div>
  </div>
</div>
<?php layout_end(); ?>
