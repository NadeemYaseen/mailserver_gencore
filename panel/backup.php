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
    } elseif ($act === 'offsite') {   // D-08: off-site copies with rclone; credentials only in a root-only file
        $t = (string)($_POST['otype'] ?? 'none');
        $f = fn($k) => trim((string)($_POST[$k] ?? ''));
        $args = match ($t) {
            'sftp' => ['offsite-set', 'sftp', $f('host'), $f('port') ?: '22', $f('user'), (string)($_POST['pass'] ?? ''), $f('path') ?: 'gencore-backups'],
            's3' => ['offsite-set', 's3', $f('endpoint'), $f('region'), $f('bucket'), $f('key'), (string)($_POST['secret'] ?? '')],
            default => ['offsite-set', 'none'],
        };
        $r = controller_json('backup', $args);
        audit('backup-offsite', SITE_HOST, ['type' => $t, 'host' => $f('host') ?: $f('endpoint')], !empty($r['ok']) ? 'ok' : 'failed', 'Off-site destination: ' . $t);
        flash(!empty($r['ok']) ? 'success' : 'danger', $t === 'none' ? 'Off-site copies are off.' : (!empty($r['ok']) ? 'Destination saved and reachable. Every nightly backup is copied there.' : 'Saved, but the destination did not answer: ' . ($r['error'] ?? 'unknown error')));
    } elseif ($act === 'offsite-now') {
        $r = controller_json('backup', ['offsite-start']);
        audit('backup-offsite-push', SITE_HOST, '', !empty($r['ok']) ? 'ok' : 'failed', 'Off-site copy started');
        flash(!empty($r['ok']) ? 'success' : 'danger', !empty($r['ok']) ? 'Copying the newest backup off-site. The result shows on this page.' : 'Could not start: ' . ($r['error'] ?? ''));
    } elseif ($act === 'update') {   // D-08: the host runs ./gencore update (backup first, health check, rollback)
        $r = controller_json('update', ['request', current_user()]);
        audit('update-request', SITE_HOST, '', !empty($r['ok']) ? 'ok' : 'failed', !empty($r['ok']) ? 'Update requested' : (string)($r['error'] ?? ''));
        flash(!empty($r['ok']) ? 'success' : 'danger', !empty($r['ok']) ? 'Update requested. It starts within a minute: a backup first, then the new version. The panel may be unavailable for a minute or two.' : 'Could not request the update: ' . ($r['error'] ?? 'unknown error'));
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
$otype = ep_setting('backup_offsite_type', 'none'); $opath = ep_setting('backup_offsite_path', '');
$olast = json_decode(ep_setting('backup_offsite_last'), true) ?: null;
$total = array_sum(array_column($archives, 'size'));
$newest = $archives[0]['mtime'] ?? 0;
$docker = getenv('GENCORE_SERVICE') !== false && getenv('GENCORE_SERVICE') !== '';
$upd = $docker ? controller_json('update', ['status']) : [];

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
    <form class="card" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="offsite">
      <h3>Off-site copy<span class="grow"></span><?= $otype !== 'none' ? pill(strtoupper($otype), 'ok') : pill('off', 'w') ?></h3>
      <p class="small">A copy of every nightly backup on another machine or cloud storage, so a lost server does not lose the mail too. The files are encrypted before they leave.</p>
      <?php if ($olast): ?><p class="note">Last copy: <?= !empty($olast['ok']) ? h($olast['file'] ?? '') . ', ' . h(ago2((int)$olast['ts'])) : '<b>failed</b> ' . h(ago2((int)$olast['ts'])) . ': ' . h($olast['error'] ?? '') ?></p><?php endif; ?>
      <div class="field"><label for="ot">Where</label><select id="ot" name="otype" data-show-scope>
        <option value="none" <?= $otype === 'none' ? 'selected' : '' ?>>Nowhere (only on this server)</option>
        <option value="sftp" <?= $otype === 'sftp' ? 'selected' : '' ?>>SFTP server (a NAS, another Linux box)</option>
        <option value="s3" <?= $otype === 's3' ? 'selected' : '' ?>>S3-compatible storage (AWS, Backblaze B2, Wasabi, MinIO…)</option></select></div>
      <div data-scope="sftp" hidden><div class="grid g-2e mt-2"><div class="field"><label for="oh">Host</label><input id="oh" name="host" placeholder="nas.example.com"></div><div class="field"><label for="op">Port</label><input id="op" name="port" inputmode="numeric" placeholder="22"></div></div>
        <div class="grid g-2e mt-2"><div class="field"><label for="ou">User</label><input id="ou" name="user" autocomplete="off"></div><div class="field"><label for="ow">Password</label><input id="ow" name="pass" type="password" autocomplete="new-password"></div></div>
        <div class="field mt-2"><label for="oa">Folder</label><input id="oa" name="path" placeholder="gencore-backups" value="<?= $otype === 'sftp' ? h($opath) : '' ?>"></div></div>
      <div data-scope="s3" hidden><div class="grid g-2e mt-2"><div class="field"><label for="oe">Endpoint</label><input id="oe" name="endpoint" placeholder="s3.eu-central-003.backblazeb2.com"></div><div class="field"><label for="or">Region</label><input id="or" name="region" placeholder="auto"></div></div>
        <div class="field mt-2"><label for="ob">Bucket and folder</label><input id="ob" name="bucket" placeholder="my-bucket/gencore" value="<?= $otype === 's3' ? h($opath) : '' ?>"></div>
        <div class="grid g-2e mt-2"><div class="field"><label for="ok">Access key</label><input id="ok" name="key" autocomplete="off"></div><div class="field"><label for="os">Secret key</label><input id="os" name="secret" type="password" autocomplete="new-password"></div></div></div>
      <small class="note">Keeps the same number of backups there as here. Saved credentials are not shown again; enter them again to change them.</small>
      <div class="actions"><button class="btn p" type="submit">Save and test</button>
        <?php if ($otype !== 'none'): ?><button class="btn" type="submit" name="action" value="offsite-now" formnovalidate>Copy the newest now</button><?php endif; ?></div>
    </form>
    <script>
    (function () {
      var s = document.querySelector('[data-show-scope]');
      function upd() { document.querySelectorAll('[data-scope]').forEach(function (e) { e.hidden = e.dataset.scope !== s.value; }); }
      s.addEventListener('change', upd); upd();
    })();
    </script>
    <?php if ($docker && !empty($upd['ok'])): $lt = (string)($upd['latest']['tag'] ?? ''); $cur = (string)($upd['current'] ?? 'dev');
        $newer = $lt !== '' && ltrim($lt, 'v') !== $cur && version_compare(ltrim($lt, 'v'), $cur, '>'); $last = $upd['last'] ?? null; $pend = $upd['pending'] ?? null;
        if (($last['state'] ?? '') === 'running' || $pend) header('Refresh: 10'); ?>
    <form class="card" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="update">
      <h3>Updates<span class="grow"></span><?= $newer ? pill($lt . ' available', 'i') : pill('version ' . $cur, 'ok') ?></h3>
      <p class="small">This server runs version <b><?= h($cur) ?></b><?= $lt !== '' ? ($newer ? '; <b>' . h($lt) . '</b> is out' . (!empty($upd['latest']['url']) ? ' (<a href="' . h($upd['latest']['url']) . '" target="_blank" rel="noopener">what is new</a>)' : '') . '.' : ', the newest release.') : '.' ?>
        Updating makes a backup first, then switches to the new version and checks that everything starts; if not, it goes back to this version by itself.
        With a release tar, first extract the new version over the GenCore folder on the server (<span class="mono">tar -xzf gencore-mail-X.Y.Z.tar.gz --strip-components=1</span>); your settings are not in the tar.</p>
      <?php if ($pend && time() - (int)($pend['ts'] ?? 0) > 180): ?><div class="alert alert-warning small">The update was asked for <?= h(ago2((int)$pend['ts'])) ?> but has not started. On the server, run <span class="mono">./gencore enable-updates</span> once (as root), or <span class="mono">./gencore update</span>.</div>
      <?php elseif ($pend): ?><div class="alert alert-info small">Update requested by <?= h((string)($pend['by'] ?? '')) ?>; starting…</div><?php endif; ?>
      <?php if ($last): ?><p class="note">Last update: <?= ($last['state'] ?? '') === 'running' ? '<b>running</b> (' . h(ago2((int)$last['ts'])) . ')' : (($last['state'] ?? '') === 'ok' ? 'finished ' . h(ago2((int)$last['ts'])) . ', now ' . h((string)($last['version'] ?? '')) : '<b>failed</b> ' . h(ago2((int)$last['ts']))) ?></p>
        <?php if (($last['state'] ?? '') === 'failed'): ?><details><summary class="small">What happened</summary><pre class="mono" style="font-size:11.5px;white-space:pre-wrap"><?= h((string)($last['message'] ?? '')) ?></pre></details><?php endif; ?><?php endif; ?>
      <div class="actions"><button class="btn <?= $newer ? 'p' : '' ?>" type="submit" <?= $pend || ($last['state'] ?? '') === 'running' ? 'disabled' : '' ?> data-confirm="Update the mail server now? Mail keeps arriving (other servers retry), but the panel and webmail are away for a minute or two.">Update now</button></div>
    </form>
    <?php endif; ?>
    <div class="card"><h3>Passphrase</h3>
      <p class="small">Every backup is encrypted (AES-256) with this server's passphrase<?= $docker ? ', in <span class="mono">docker/backup.passphrase</span>' : '' ?>. <b>Keep a copy somewhere else</b>, for example in a password manager: without it no backup can be opened, not even by us.</p></div>
    <div class="card"><h3>Restoring</h3>
      <p class="small">Install the mail server on the new server, then choose <b>Restore from a backup</b> in the setup wizard, or run <span class="mono">./gencore restore FILE</span> there. Everything comes back as it was in the backup. "Test" above checks a backup without changing anything.</p></div>
  </div>
</div>
<?php layout_end(); ?>
