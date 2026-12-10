<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Migrations (roadmap M-09): copy mail from another server (Gmail / Google Workspace, Microsoft 365, any IMAP server)
 * into GenCore mailboxes, one or many at a time, with progress. Jobs are rows of emailpanel.import_jobs; the work is
 * done by gencore-import (Dovecot dsync over IMAP) through gencore-controller. Running a job again copies only what
 * is new, so the usual way is: copy, switch the MX record, run again. Global admins only.
 */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/controller-lib.php';
require_auth();
require_global();

const IMPORT_PRESETS = [
    'gmail' => ['Gmail / Google Workspace', 'imap.gmail.com', 993, 'imaps'],
    'm365' => ['Microsoft 365 / Outlook.com', 'outlook.office365.com', 993, 'imaps'],
    'other' => ['Other IMAP server', '', 993, 'imaps'],
];

function imp_mailbox_ok(string $u): bool {
    $st = db()->prepare('SELECT 1 FROM mailbox WHERE username = ? AND active = 1');
    $st->execute([$u]);
    return (bool)$st->fetchColumn();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = (string)($_POST['action'] ?? '');
    $p = fn($k) => trim((string)($_POST[$k] ?? ''));
    try {
        if ($act === 'new') {
            $host = strtolower($p('host')); $port = (int)$p('port'); $tls = $p('tls'); $auth = $p('auth') === 'xoauth2' ? 'xoauth2' : 'password';
            if (!preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$|^\d{1,3}(\.\d{1,3}){3}$/', $host)) throw new RuntimeException('Enter the source server name, for example imap.example.com.');
            if ($port < 1 || $port > 65535) throw new RuntimeException('The port must be a number (usually 993).');
            if (!in_array($tls, ['imaps', 'starttls', 'none'], true)) $tls = 'imaps';
            // one line per mailbox: "gencore mailbox, source user, password" (bulk) or the single form
            $rows = [];
            if ($p('bulk') !== '') {
                foreach (preg_split('/\R/', (string)$_POST['bulk']) as $n => $line) {
                    if (trim($line) === '' || str_starts_with(trim($line), '#')) continue;
                    $f = array_map('trim', str_getcsv($line));
                    if (count($f) < 3) throw new RuntimeException('Line ' . ($n + 1) . ': write "mailbox here, user there, password".');
                    $rows[] = [strtolower($f[0]), $f[1], implode(',', array_slice($f, 2))];
                }
            } else {
                $rows[] = [strtolower($p('mailbox')), $p('src_user') ?: strtolower($p('mailbox')), (string)($_POST['secret'] ?? '')];
            }
            if (!$rows) throw new RuntimeException('Nothing to import.');
            foreach ($rows as [$mb, $su, $sec]) {
                if (!imp_mailbox_ok($mb)) throw new RuntimeException("'$mb' is not an active mailbox here: create it first (Mailboxes).");
                if ($su === '' || $sec === '') throw new RuntimeException("$mb: the source user and password are needed.");
            }
            $verify = empty($_POST['insecure']) ? 1 : 0;
            $st = ep_db()->prepare("INSERT INTO import_jobs (mailbox, src_host, src_port, src_tls, src_verify, src_user, auth, secret, folders, error, created_by, created)
                                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, '', '', ?, UNIX_TIMESTAMP())");
            foreach ($rows as [$mb, $su, $sec]) {
                $st->execute([$mb, $host, $port, $tls, $verify, $su, $auth, $sec, current_user()]);
                audit('import-new', $mb, ['from' => $su . ' @ ' . $host, 'auth' => $auth], 'ok', 'Mailbox import queued');
            }
            $r = controller_json('import', ['start']);
            flash(!empty($r['ok']) ? 'success' : 'info', count($rows) . ' import(s) queued.' . (!empty($r['ok']) ? ' They run one after another; this page updates by itself.' : ' The import job did not start (' . ($r['error'] ?? '?') . '); it starts within a minute.'));
        } elseif ($act === 'again') {
            $id = (int)($_POST['id'] ?? 0); $sec = (string)($_POST['secret'] ?? '');
            if ($sec === '') throw new RuntimeException('Enter the password (or token) again: it is not kept after a job ends.');
            $st = ep_db()->prepare("UPDATE import_jobs SET state = 'queued', secret = ?, error = '' WHERE id = ? AND state IN ('done', 'failed', 'cancelled')");
            $st->execute([$sec, $id]);
            if ($st->rowCount()) {
                audit('import-again', (string)$id, '', 'ok', 'Mailbox import queued again');
                controller_json('import', ['start']);
                flash('success', 'Queued again: only mail that is new since the last run is copied.');
            }
        } elseif ($act === 'cancel') {
            $id = (int)($_POST['id'] ?? 0);
            $r = controller_json('import', ['cancel', (string)$id]);
            audit('import-cancel', (string)$id, '', !empty($r['ok']) ? 'ok' : 'failed', 'Mailbox import cancelled');
            flash('success', 'Stopped. Mail copied so far stays in the mailbox.');
        } elseif ($act === 'remove') {
            $id = (int)($_POST['id'] ?? 0);
            ep_db()->prepare("DELETE FROM import_jobs WHERE id = ? AND state IN ('done', 'failed', 'cancelled')")->execute([$id]);
            audit('import-remove', (string)$id, '', 'ok', 'Import removed from the list');
        }
    } catch (RuntimeException $e) {
        flash('danger', $e->getMessage());
    } catch (PDOException $e) {
        flash('danger', 'The import table is missing: run the database migrations.');
    }
    header('Location: imports.php'); exit;
}

try { $jobs = ep_db()->query('SELECT id, mailbox, src_host, src_user, auth, state, total, copied, error, runs, created, started, finished FROM import_jobs ORDER BY id DESC LIMIT 200')->fetchAll(); }
catch (PDOException $e) { $jobs = null; }
$busy = $jobs ? count(array_filter($jobs, fn($j) => in_array($j['state'], ['queued', 'running'], true))) : 0;
$mailboxes = db()->query('SELECT username FROM mailbox WHERE active = 1 ORDER BY username')->fetchAll(PDO::FETCH_COLUMN);
if ($busy) header('Refresh: 5');
layout_start('Migrations', 'imports', ['crumbs' => [['Administration', null]],
    'sub' => 'Bring mail over from Gmail, Microsoft 365 or any other mail server, with all folders.']);
$pillFor = ['queued' => 'n', 'running' => 'i', 'done' => 'ok', 'failed' => 'b', 'cancelled' => 'w'];
?>
<?php if ($jobs === null): ?><div class="alert alert-danger">The import table is missing: run the database migrations (0009).</div><?php endif; ?>
<div class="grid g-2e">
  <form class="card" method="post" autocomplete="off"><?= csrf_field() ?><input type="hidden" name="action" value="new">
    <h3>New import</h3>
    <div class="field"><label for="ps">From</label><select id="ps" name="preset">
      <?php foreach (IMPORT_PRESETS as $k => [$l, $hh, $pp, $tt]): ?><option value="<?= h($k) ?>" data-host="<?= h($hh) ?>" data-port="<?= (int)$pp ?>" data-tls="<?= h($tt) ?>"><?= h($l) ?></option><?php endforeach; ?></select></div>
    <div class="grid g-2e mt-2">
      <div class="field"><label for="ih">Server</label><input id="ih" name="host" required value="imap.gmail.com"></div>
      <div class="field"><label for="ip">Port and security</label><div style="display:flex;gap:6px"><input id="ip" name="port" inputmode="numeric" value="993" style="width:80px">
        <select name="tls" id="it"><option value="imaps">SSL/TLS</option><option value="starttls">STARTTLS</option><option value="none">none (not safe)</option></select></div></div>
    </div>
    <label class="small mt-1"><input type="checkbox" name="insecure" value="1"> The old server has a self-signed certificate (do not check it)</label>
    <div class="field mt-2"><label for="ia">Sign in with</label><select id="ia" name="auth"><option value="password">Password (Gmail: an app password)</option><option value="xoauth2">OAuth2 access token (Microsoft 365, Google)</option></select></div>
    <div class="grid g-2e mt-2">
      <div class="field"><label for="im">Into mailbox (here)</label><input id="im" name="mailbox" list="imp-mb" placeholder="name@<?= h(SITE_DOMAIN) ?>"><datalist id="imp-mb"><?php foreach ($mailboxes as $m): ?><option value="<?= h($m) ?>"><?php endforeach; ?></datalist></div>
      <div class="field"><label for="iu">User there</label><input id="iu" name="src_user" placeholder="same as the mailbox"></div>
    </div>
    <div class="field mt-2"><label for="is">Password or token</label><input id="is" name="secret" type="password" autocomplete="new-password"></div>
    <details class="mt-2"><summary class="small">Many mailboxes at once</summary>
      <div class="field mt-1"><textarea name="bulk" rows="5" class="mono" style="font-size:12.5px" placeholder="anna@<?= h(SITE_DOMAIN) ?>, anna@oldprovider.com, password&#10;ben@<?= h(SITE_DOMAIN) ?>, ben@oldprovider.com, password"></textarea>
      <small class="note">One per line: mailbox here, user there, password. All from the server above. Filled in, this replaces the single mailbox fields.</small></div></details>
    <div class="actions"><button class="btn p" type="submit">Start</button></div>
  </form>
  <div class="card"><h3>How it works</h3>
    <ul class="small" style="padding-left:18px;margin:0">
      <li>Every folder is copied with read/flagged state. Nothing is changed or deleted on the old server, and mail already in the mailbox here stays.</li>
      <li>Run an import again at any time: only mail that is new since the last run is copied. The usual order is: copy, point the MX record here, run again for the last mail.</li>
      <li><b>Gmail / Google Workspace:</b> turn on 2-step verification, then make an app password (Google Account → Security → App passwords). "All Mail", "Important" and "Starred" are skipped: their mail is in the other folders.</li>
      <li><b>Microsoft 365:</b> password sign-in is usually switched off there; use an OAuth2 access token with the IMAP permission (from your Microsoft Entra app), or an admin-enabled app password.</li>
      <li>Passwords and tokens are kept only until the job ends, and never shown again.</li>
    </ul></div>
</div>

<?php if ($jobs): ?>
<div class="card mt-3"><h3>Imports<span class="grow"></span><?= $busy ? pill($busy . ' in progress', 'i') : '' ?></h3>
  <div class="tablewrap"><table class="t"><thead><tr><th>Mailbox</th><th>From</th><th>State</th><th style="min-width:180px">Progress</th><th></th></tr></thead><tbody>
  <?php foreach ($jobs as $j): $pct = $j['total'] ? min(100, (int)round($j['copied'] * 100 / $j['total'])) : ($j['state'] === 'done' ? 100 : 0); ?>
    <tr><td><b><?= h($j['mailbox']) ?></b><div class="note">run <?= (int)$j['runs'] ?>×<?= $j['finished'] ? ', ' . h(ago2((int)$j['finished'])) : '' ?></div></td>
      <td><?= h($j['src_user']) ?><div class="note"><?= h($j['src_host']) ?><?= $j['auth'] === 'xoauth2' ? ' · OAuth2' : '' ?></div></td>
      <td><?= pill($j['state'], $pillFor[$j['state']] ?? 'n') ?></td>
      <td><div class="progress" style="height:8px" role="progressbar" aria-valuenow="<?= $pct ?>" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar" style="width:<?= $pct ?>%"></div></div>
        <div class="note"><?= (int)$j['copied'] ?> of <?= (int)$j['total'] ?> new message(s)</div>
        <?php if ($j['error'] !== ''): ?><div class="note" style="color:var(--tblr-danger)"><?= h($j['error']) ?></div><?php endif; ?></td>
      <td class="actions-cell">
        <?php if (in_array($j['state'], ['queued', 'running'], true)): ?>
          <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= (int)$j['id'] ?>"><button class="btn btn-xs" type="submit">Stop</button></form>
        <?php else: ?>
          <form method="post" style="display:inline-flex;gap:4px"><?= csrf_field() ?><input type="hidden" name="action" value="again"><input type="hidden" name="id" value="<?= (int)$j['id'] ?>">
            <input type="password" name="secret" placeholder="password" aria-label="Password for <?= h($j['src_user']) ?>" autocomplete="new-password" style="width:120px;padding:2px 6px"><button class="btn btn-xs" type="submit">Run again</button></form>
          <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="remove"><input type="hidden" name="id" value="<?= (int)$j['id'] ?>"><button class="btn btn-xs btn-ghost" type="submit" aria-label="Remove from the list">✕</button></form>
        <?php endif; ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div></div>
<?php endif; ?>
<script>
(function () {
  var ps = document.getElementById('ps');
  ps.addEventListener('change', function () {
    var o = ps.options[ps.selectedIndex];
    document.getElementById('ih').value = o.dataset.host;
    document.getElementById('ip').value = o.dataset.port;
    document.getElementById('it').value = o.dataset.tls;
    document.getElementById('ia').value = ps.value === 'm365' ? 'xoauth2' : 'password';
  });
})();
</script>
<?php layout_end(); ?>
