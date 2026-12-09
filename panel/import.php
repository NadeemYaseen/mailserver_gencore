<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Create many mailboxes from a CSV: upload/paste -> check every row -> create -> download the passwords once.
 * Columns (header optional, any order when a header is present): mailbox, name, password, quota_mb.
 * Passwords live only in the session between "check" and the one-time download, never in a file or the database.
 */
require_once __DIR__ . '/layout.php';
require_auth();
@set_time_limit(600);

$d = strtolower(trim((string)($_GET['d'] ?? $_POST['d'] ?? '')));
if ($d === '' || !get_domain($d)) { flash('danger', 'Unknown domain.'); header('Location: domains.php'); exit; }
$GLOBALS['P2_DOMAIN'] = $d;
require_domain($d);
const IMP_MAX = 200;
$self = 'import.php?d=' . urlencode($d);

/** Parse CSV text into rows [mailbox, name, password, quota]. */
function imp_parse(string $txt, string $d): array {
    $txt = preg_replace('/^\xEF\xBB\xBF/', '', str_replace("\r\n", "\n", $txt));
    $lines = array_values(array_filter(explode("\n", $txt), fn($l) => trim($l) !== ''));
    if (!$lines) return [];
    $sep = substr_count($lines[0], ';') > substr_count($lines[0], ',') ? ';' : (substr_count($lines[0], "\t") > substr_count($lines[0], ',') ? "\t" : ',');
    $rows = array_map(fn($l) => array_map('trim', str_getcsv($l, $sep)), $lines);
    $map = ['mailbox' => 0, 'name' => 1, 'password' => 2, 'quota' => 3];
    $h = array_map(fn($x) => strtolower(preg_replace('/[^a-z_]/i', '', $x)), $rows[0]);
    $alias = ['mailbox' => ['mailbox', 'email', 'address', 'username', 'user', 'localpart', 'local_part'], 'name' => ['name', 'displayname', 'display_name', 'fullname', 'full_name'],
              'password' => ['password', 'pass', 'pwd'], 'quota' => ['quota', 'quota_mb', 'quotamb', 'mb']];
    $found = false;
    foreach ($alias as $k => $names) foreach ($h as $i => $col) if (in_array($col, $names, true)) { $map[$k] = $i; $found = true; break; }
    if ($found) array_shift($rows);
    $out = [];
    foreach ($rows as $r) {
        $mb = strtolower($r[$map['mailbox']] ?? '');
        if ($mb !== '' && !str_contains($mb, '@')) $mb .= '@' . $d;
        $out[] = ['mailbox' => $mb, 'name' => (string)($r[$map['name']] ?? ''), 'password' => (string)($r[$map['password']] ?? ''), 'quota' => trim((string)($r[$map['quota']] ?? ''))];
    }
    return $out;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = $_POST['action'] ?? '';
    if ($act === 'check') {
        $txt = (string)($_POST['csv'] ?? '');
        if (!empty($_FILES['file']['tmp_name']) && is_uploaded_file($_FILES['file']['tmp_name'])) {
            if ($_FILES['file']['size'] > 512 * 1024) { flash('danger', 'The file is larger than 512 KB.'); header('Location: ' . $self); exit; }
            $txt = (string)file_get_contents($_FILES['file']['tmp_name']);
        }
        $rows = imp_parse($txt, $d);
        if (!$rows) { flash('danger', 'No rows found. Paste the CSV or choose a file.'); header('Location: ' . $self); exit; }
        if (count($rows) > IMP_MAX) { flash('danger', 'Up to ' . IMP_MAX . ' mailboxes per import; this file has ' . count($rows) . '.'); header('Location: ' . $self); exit; }
        $seen = [];
        foreach ($rows as &$r) {
            $err = '';
            $local = strstr($r['mailbox'], '@', true);
            if ($r['mailbox'] === '') $err = 'no mailbox';
            elseif (!str_ends_with($r['mailbox'], '@' . $d)) $err = 'not in ' . $d;
            elseif (!preg_match('/^[a-z0-9]([a-z0-9._\-]*[a-z0-9])?$/', (string)$local)) $err = 'only lowercase letters, numbers, dots, hyphens';
            elseif (isset($seen[$r['mailbox']])) $err = 'listed twice';
            elseif (get_mailbox($r['mailbox'])) $err = 'already exists';
            elseif ($r['password'] !== '' && ($pp = password_problem($r['mailbox'], $r['password'])) !== '') $err = rtrim(lcfirst($pp), '.');
            elseif ($r['quota'] !== '' && !ctype_digit($r['quota'])) $err = 'quota must be a number (MB)';
            $seen[$r['mailbox']] = true;
            $r['error'] = $err;
            $r['gen'] = $r['password'] === '';
            $r['quota'] = $r['quota'] === '' ? (int)DEFAULT_QUOTA_MB : (int)$r['quota'];
        }
        unset($r);
        $_SESSION['import'] = ['d' => $d, 'rows' => $rows, 'ts' => time()];
        header('Location: ' . $self . '&step=check'); exit;
    }
    if ($act === 'create') {
        $imp = $_SESSION['import'] ?? null;
        if (!$imp || $imp['d'] !== $d || time() - $imp['ts'] > 1800) { flash('danger', 'The checked list expired. Upload it again.'); header('Location: ' . $self); exit; }
        $res = [];
        foreach ($imp['rows'] as $r) {
            if ($r['error'] !== '') continue;
            $pw = $r['gen'] ? gen_password() : $r['password'];
            $err = create_mailbox_full($r['mailbox'], $pw, $r['name'], $d, (int)$r['quota']);
            $res[] = ['mailbox' => $r['mailbox'], 'name' => $r['name'], 'password' => $err === '' ? $pw : '', 'quota' => $r['quota'], 'result' => $err === '' ? 'created' : $err];
        }
        unset($_SESSION['import']);
        $ok = count(array_filter($res, fn($x) => $x['result'] === 'created'));
        audit('import-mailboxes', $d, ['created' => array_values(array_map(fn($x) => $x['mailbox'], array_filter($res, fn($x) => $x['result'] === 'created'))), 'failed' => count($res) - $ok], $ok ? 'ok' : 'failed', "Imported $ok mailbox(es) into $d");
        $_SESSION['import_result'] = ['d' => $d, 'rows' => $res, 'ts' => time(), 'downloaded' => false];
        flash($ok ? 'success' : 'danger', "Created $ok of " . count($res) . ' mailbox(es). Download the passwords now: they are shown only once.');
        header('Location: ' . $self . '&step=done'); exit;
    }
    if ($act === 'download') {
        $rr = $_SESSION['import_result'] ?? null;
        if (!$rr || $rr['d'] !== $d) { flash('danger', 'Nothing to download (passwords are offered once).'); header('Location: ' . $self); exit; }
        unset($_SESSION['import_result']);
        audit('import-download', $d, ['rows' => count($rr['rows'])], 'ok', 'Imported mailbox passwords downloaded');
        csv_out("new-mailboxes-$d-" . date('Ymd-His') . '.csv', ['mailbox', 'name', 'password', 'quota_mb', 'result'],
            array_map(fn($x) => [$x['mailbox'], $x['name'], $x['password'], $x['quota'], $x['result']], $rr['rows']));
    }
    if ($act === 'discard') { unset($_SESSION['import'], $_SESSION['import_result']); header('Location: domain.php?d=' . urlencode($d)); exit; }
    header('Location: ' . $self); exit;
}

if (($_GET['sample'] ?? '') === '1') {
    csv_out('mailboxes-sample.csv', ['mailbox', 'name', 'password', 'quota_mb'], [['ali.khan', 'Ali Khan', '', '2048'], ['sara.ahmed', 'Sara Ahmed', '', ''], ['reception', 'Reception', 'Choose-A-Strong-1', '1024']]);
}

$step = $_GET['step'] ?? '';
$imp = $_SESSION['import'] ?? null; if ($step === 'check' && (!$imp || $imp['d'] !== $d)) $step = '';
$rr = $_SESSION['import_result'] ?? null; if ($step === 'done' && (!$rr || $rr['d'] !== $d)) $step = '';
layout_start('Import mailboxes', 'domain:' . $d, ['crumbs' => [['Domains', 'domains.php'], [$d, 'domain.php?d=' . urlencode($d)], ['Import', null]],
    'heading' => 'Import mailboxes into ' . $d, 'sub' => 'Create many mailboxes at once from a spreadsheet saved as CSV. Each gets the domain\'s access policy and the standard folders filter.']);
?>
<?php if ($step === 'check'):
    $rows = $imp['rows']; $good = array_filter($rows, fn($r) => $r['error'] === ''); ?>
<div class="grid g-kpi">
  <div class="card kpi"><div class="l"><span class="dot"></span>Ready to create</div><div class="v"><?= count($good) ?></div><div class="s">of <?= count($rows) ?> rows</div></div>
  <div class="card kpi"><div class="l"><span class="dot <?= count($rows) - count($good) ? 'b' : 'n' ?>"></span>Problems</div><div class="v"><?= count($rows) - count($good) ?></div><div class="s">skipped unless fixed</div></div>
  <div class="card kpi"><div class="l">Passwords to generate</div><div class="v"><?= count(array_filter($good, fn($r) => $r['gen'])) ?></div><div class="s">random, 14 characters</div></div>
</div>
<div class="card flush"><div class="tablewrap"><table class="t"><thead><tr><th>#</th><th>Mailbox</th><th>Name</th><th>Password</th><th>Quota</th><th>Check</th></tr></thead><tbody>
  <?php foreach ($rows as $i => $r): ?><tr><td class="num muted"><?= $i + 1 ?></td><td class="wrapany"><b><?= h($r['mailbox'] ?: '—') ?></b></td><td><?= h($r['name']) ?></td>
    <td><?= $r['gen'] ? pill('will be generated', 'i') : pill('given', 'n') ?></td><td class="num"><?= $r['quota'] ? (int)$r['quota'] . ' MB' : 'no limit' ?></td>
    <td><?= $r['error'] === '' ? pill('OK', 'ok') : pill($r['error'], 'b') ?></td></tr><?php endforeach; ?>
</tbody></table></div></div>
<form method="post" class="actions"><?= csrf_field() ?><input type="hidden" name="d" value="<?= h($d) ?>">
  <?php if ($good): ?><button class="btn p" type="submit" name="action" value="create" data-confirm="Create <?= count($good) ?> mailbox(es) in <?= h($d) ?>?" data-confirm-label="Create">Create <?= count($good) ?> mailbox(es)</button><?php endif; ?>
  <a class="btn" href="<?= h($self) ?>">Start again</a><button class="btn d" type="submit" name="action" value="discard">Cancel</button></form>

<?php elseif ($step === 'done'): $rows = $rr['rows']; ?>
<div class="alert alert-warning"><b>Download the passwords now.</b> They are kept only until you download them or sign out, and are not stored anywhere else. Hand them to users in person or by phone.</div>
<form method="post" class="actions"><?= csrf_field() ?><input type="hidden" name="d" value="<?= h($d) ?>"><button class="btn p" type="submit" name="action" value="download">Download passwords (CSV)</button>
  <a class="btn" href="domain.php?d=<?= urlencode($d) ?>">Back to <?= h($d) ?></a></form>
<div class="card flush"><div class="tablewrap"><table class="t"><thead><tr><th>Mailbox</th><th>Name</th><th>Quota</th><th>Result</th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?><tr><td><?= $r['result'] === 'created' ? '<a href="mailbox.php?u=' . urlencode($r['mailbox']) . '">' . h($r['mailbox']) . '</a>' : h($r['mailbox']) ?></td><td><?= h($r['name']) ?></td><td class="num"><?= $r['quota'] ? (int)$r['quota'] . ' MB' : 'no limit' ?></td>
    <td><?= $r['result'] === 'created' ? pill('created', 'ok') : pill($r['result'], 'b') ?></td></tr><?php endforeach; ?>
</tbody></table></div></div>

<?php else: ?>
<div class="grid g-2">
  <form class="card" method="post" enctype="multipart/form-data"><?= csrf_field() ?><input type="hidden" name="d" value="<?= h($d) ?>"><input type="hidden" name="action" value="check">
    <h3>1. Choose the list</h3>
    <div class="field"><label for="ff">CSV file</label><input id="ff" type="file" name="file" accept=".csv,text/csv,text/plain"></div>
    <div class="field mt-3"><label for="ct">or paste it here</label><textarea id="ct" name="csv" rows="10" class="mono" placeholder="mailbox,name,password,quota_mb&#10;ali.khan,Ali Khan,,2048&#10;sara.ahmed,Sara Ahmed,,"></textarea></div>
    <div class="actions"><button class="btn p" type="submit">Check the list</button><a class="btn" href="<?= h($self) ?>&amp;sample=1">Download a sample</a></div>
    <p class="note">Nothing is created at this step. You see every row checked first.</p>
  </form>
  <div class="card"><h3>Format</h3>
    <dl class="kv">
      <dt>mailbox</dt><dd>The part before @, or the full address in <?= h($d) ?></dd>
      <dt>name</dt><dd>Display name (optional)</dd>
      <dt>password</dt><dd>Optional. Leave empty and a strong random password is generated</dd>
      <dt>quota_mb</dt><dd>Optional. Storage limit in MB; empty uses <?= (int)DEFAULT_QUOTA_MB ?> MB, 0 means no limit</dd>
    </dl>
    <p class="note mt-3">Excel: File › Save As › CSV. Comma, semicolon or tab separated all work. The header row is optional when the columns are in this order. Up to <?= IMP_MAX ?> mailboxes per import.</p>
    <p class="note">To change existing mailboxes in bulk (quota, new passwords, sending limit, enable/disable), select them on the domain page and use the bar that appears.</p>
  </div>
</div>
<?php endif; ?>
<?php layout_end();
