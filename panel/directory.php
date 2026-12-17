<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Directory sign-in (roadmap I-01): people sign in to mail with their LDAP / Active Directory password. Dovecot checks
 * the password by binding to the directory as the person (gencore-ldap writes its passdb); the webmail and mail apps
 * follow. Optionally the directory sync creates mailboxes for people in the directory and switches off those who
 * left. Server administrators only.
 */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/controller-lib.php';
require_auth();
require_global();

const DIR_KEYS = ['ldap_kind' => 'ad', 'ldap_uri' => '', 'ldap_tls' => 'starttls', 'ldap_verify' => '1', 'ldap_bind_dn' => '',
    'ldap_base' => '', 'ldap_mail_attr' => 'mail', 'ldap_name_attr' => 'displayName', 'ldap_group' => '', 'ldap_extra' => '',
    'ldap_sync' => '0', 'ldap_create' => '1', 'ldap_disable' => '1', 'ldap_adopt' => '0', 'ldap_quota' => '1024'];

$S = ['ldap_on' => ep_setting('ldap_on', '0')];
foreach (DIR_KEYS as $k => $def) $S[$k] = ep_setting($k, $def);
$has_pw = ep_setting('ldap_bind_pw') !== '';
$result = $_SESSION['dir_result'] ?? null; unset($_SESSION['dir_result']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = (string)($_POST['action'] ?? '');
    $p = fn($k) => trim((string)($_POST[$k] ?? ''));
    if (in_array($act, ['save', 'save-on', 'off'], true)) {
        if ($act !== 'off') {
            $new = [
                'ldap_kind' => $p('kind') === 'openldap' ? 'openldap' : 'ad',
                'ldap_uri' => $p('uri'),
                'ldap_tls' => in_array($p('tls'), ['starttls', 'ldaps', 'none'], true) ? $p('tls') : 'starttls',
                'ldap_verify' => empty($_POST['verify']) ? '0' : '1',
                'ldap_bind_dn' => $p('bind_dn'), 'ldap_base' => $p('base'),
                'ldap_mail_attr' => $p('mail_attr') ?: 'mail', 'ldap_name_attr' => $p('name_attr') ?: 'displayName',
                'ldap_group' => $p('group'), 'ldap_extra' => $p('extra'),
                'ldap_sync' => empty($_POST['sync']) ? '0' : '1', 'ldap_create' => empty($_POST['create']) ? '0' : '1',
                'ldap_disable' => empty($_POST['disable']) ? '0' : '1', 'ldap_adopt' => empty($_POST['adopt']) ? '0' : '1',
                'ldap_quota' => (string)max(0, (int)$p('quota')),
            ];
            $err = '';
            if (!preg_match('#^ldaps?://[A-Za-z0-9.\-\[\]:]+(:\d+)?/?$#', $new['ldap_uri'])) $err = 'Enter the server address as ldap://dc1.clinic.local or ldaps://dc1.clinic.local:636.';
            elseif ($new['ldap_base'] === '') $err = 'Enter the search base, for example DC=clinic,DC=local.';
            elseif (!preg_match('/^[A-Za-z][A-Za-z0-9-]{0,62}$/', $new['ldap_mail_attr'] . '') || !preg_match('/^[A-Za-z][A-Za-z0-9-]{0,62}$/', $new['ldap_name_attr'])) $err = 'Attribute names may only use letters, digits and dashes.';
            elseif ($new['ldap_extra'] !== '' && !preg_match('/^\(.*\)$/s', $new['ldap_extra'])) $err = 'The extra filter must be one filter in brackets, like (department=Clinic).';
            foreach ($new as $v) if (preg_match('/[\r\n\0]/', $v)) $err = 'Line breaks are not allowed.';
            if ($err !== '') { flash('danger', $err); header('Location: directory.php'); exit; }
            if (str_starts_with(strtolower($new['ldap_uri']), 'ldaps://')) $new['ldap_tls'] = 'ldaps';
            foreach ($new as $k => $v) ep_setting_set($k, $v);
            if ($p('bind_pw') !== '') ep_setting_set('ldap_bind_pw', (string)$_POST['bind_pw']);
            if (!empty($_POST['clear_pw'])) ep_setting_set('ldap_bind_pw', '');
        }
        $was = ep_setting('ldap_on', '0');
        if ($act === 'save-on') {
            $t = controller_json('ldap', ['test']);
            if (empty($t['ok'])) { flash('danger', 'Not switched on: ' . ($t['error'] ?? 'the test failed')); header('Location: directory.php'); exit; }
            ep_setting_set('ldap_on', '1');
        } elseif ($act === 'off') {
            ep_setting_set('ldap_on', '0');
        }
        $r = controller_json('ldap', ['apply']);
        if (empty($r['ok'])) {
            ep_setting_set('ldap_on', $was);
            controller_json('ldap', ['apply']);
            flash('danger', 'Saved, but Dovecot did not take the settings: ' . ($r['error'] ?? 'no answer'));
        } else {
            $on = ep_setting('ldap_on') === '1';
            audit('directory-' . ($act === 'off' ? 'off' : ($act === 'save-on' ? 'on' : 'save')), $S['ldap_uri'] ?: 'directory',
                ['uri' => ep_setting('ldap_uri'), 'base' => ep_setting('ldap_base'), 'group' => ep_setting('ldap_group'), 'sync' => ep_setting('ldap_sync')], 'ok', 'Directory sign-in settings saved');
            flash('success', ($on ? 'Saved. Directory sign-in is on.' : ($act === 'off' ? 'Directory sign-in is off: directory mailboxes cannot sign in until it is on again or they get a local password.' : 'Saved.'))
                . (empty($r['included']) && $on ? ' Dovecot on this server does not read the directory settings yet (see the note at the top).' : ''));
        }
    } elseif (in_array($act, ['test', 'preview', 'sync'], true)) {
        $args = [$act];
        if ($act === 'sync' && !empty($_POST['force'])) $args[] = '--force';
        $r = controller_json('ldap', $args);
        $_SESSION['dir_result'] = ['act' => $act, 'r' => $r];
        if ($act === 'sync') audit('directory-sync', 'directory', $r, empty($r['ok']) ? 'fail' : 'ok', empty($r['ok']) ? 'Directory sync failed' : 'Directory sync run');
    }
    header('Location: directory.php#result'); exit;
}

// dovecot.conf is not readable here (it holds a password): gencore-ldap records it (cron, every 5 minutes)
$included = getenv('GENCORE_SERVICE') || ep_setting('ldap_included', '0') === '1';
$last = json_decode(ep_setting('ldap_last_sync', '{}'), true) ?: [];
try { $ndir = (int)db()->query("SELECT COUNT(*) FROM mailbox WHERE auth_source = 'ldap'")->fetchColumn(); }
catch (PDOException $e) { $ndir = null; }

layout_start('Directory sign-in', 'directory', ['crumbs' => [['Security', null]],
    'sub' => 'People sign in to mail with their Active Directory or LDAP password, and mailboxes follow the directory.']);
?>
<?php if ($ndir === null): ?><div class="alert alert-danger">Run the database migrations first (0019).</div><?php layout_end(); exit; endif; ?>
<?php if (!$included): ?><div class="alert alert-warning">Dovecot on this server does not read the directory settings yet: the line <code>!include_try /etc/dovecot/gencore.d/*.conf</code> and the <code>dovecot-ldap</code> package are missing (see the release notes). You can test and preview the directory now.</div><?php endif; ?>

<div class="strip">
  <?= $S['ldap_on'] === '1' ? pill('Directory sign-in on', 'ok') : pill('Off', 'n') ?>
  <span class="chip"><?= (int)$ndir ?> directory <?= $ndir === 1 ? 'mailbox' : 'mailboxes' ?></span>
  <?php if ($last): ?><span class="chip">Last sync <?= h(ago2((int)($last['ts'] ?? 0))) ?>: <?= !empty($last['ok']) ? h(sprintf('%d found, %d created, %d switched off', $last['found'] ?? 0, $last['create'] ?? 0, $last['disable'] ?? 0)) : '<b>failed</b>' ?></span><?php endif; ?>
</div>

<?php if ($result): $r = $result['r']; ?>
<div class="card mt-3" id="result"><h3><?= h(['test' => 'Connection test', 'preview' => 'What a sync would do', 'sync' => 'Sync'][$result['act']]) ?></h3>
<?php if (empty($r['ok'])): ?><div class="alert alert-danger"><?= h($r['error'] ?? 'No answer from the directory helper.') ?></div>
  <?php if ($result['act'] === 'sync' && str_contains((string)($r['error'] ?? ''), 'confirm')): ?>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="sync"><input type="hidden" name="force" value="1"><button class="btn btn-danger" data-confirm="Switch off those mailboxes now?">Sync and switch them off</button></form><?php endif; ?>
<?php elseif ($result['act'] === 'test'): ?>
  <p>Connected and signed in. <b><?= (int)$r['found'] ?></b> people with an address in your domains<?= $r['outside'] ? ', ' . (int)$r['outside'] . ' others without one' : '' ?>.</p>
  <?php if ($r['sample']): ?><p class="note">For example: <?= h(implode(', ', $r['sample'])) ?></p><?php endif; ?>
<?php else: ?>
  <div class="grid g-3">
    <?php foreach (['create' => 'New mailboxes', 'adopt' => 'Local mailboxes switched to the directory password', 'rename' => 'Names updated', 'disable' => 'Switched off (no longer in the directory)', 'enable' => 'Switched on again', 'local' => 'Kept with their local password'] as $k => $label):
      $v = $r[$k] ?? []; $n = is_array($v) ? count($v) : (int)$v; if (!$n) continue; ?>
      <div><b><?= $n ?></b> <?= h($label) ?><?php if (is_array($v)): ?><div class="note mono small"><?= h(implode(', ', array_slice(array_map(fn($x) => is_array($x) ? $x['address'] : $x, $v), 0, 30))) ?><?= count($v) > 30 ? ' …' : '' ?></div><?php endif; ?></div>
    <?php endforeach; ?>
  </div>
  <p class="note mt-2"><?= (int)$r['found'] ?> people found in the directory.<?= $result['act'] === 'preview' ? ' Nothing was changed.' : '' ?></p>
<?php endif; ?>
</div>
<?php endif; ?>

<div class="grid g-2e mt-3">
<form class="card" method="post"><?= csrf_field() ?>
  <h3>Directory</h3>
  <div class="field"><label for="dk">Kind</label><select id="dk" name="kind"><option value="ad" <?= $S['ldap_kind'] === 'ad' ? 'selected' : '' ?>>Active Directory (Windows Server, Samba AD)</option><option value="openldap" <?= $S['ldap_kind'] === 'openldap' ? 'selected' : '' ?>>LDAP (OpenLDAP, FreeIPA, other)</option></select>
    <small class="note">Active Directory: switched-off Windows accounts cannot sign in to mail either.</small></div>
  <div class="grid g-2e mt-2">
    <div class="field"><label for="du">Server</label><input id="du" name="uri" value="<?= h($S['ldap_uri']) ?>" placeholder="ldap://dc1.clinic.local" required></div>
    <div class="field"><label for="dt">Encryption</label><select id="dt" name="tls"><option value="starttls" <?= $S['ldap_tls'] === 'starttls' ? 'selected' : '' ?>>STARTTLS on port 389 (recommended)</option><option value="ldaps" <?= $S['ldap_tls'] === 'ldaps' ? 'selected' : '' ?>>LDAPS (use an ldaps:// address)</option><option value="none" <?= $S['ldap_tls'] === 'none' ? 'selected' : '' ?>>None: passwords cross the network readable</option></select></div>
  </div>
  <label class="small mt-1"><input type="checkbox" name="verify" value="1" <?= $S['ldap_verify'] === '1' ? 'checked' : '' ?>> Check the server's certificate (switch off only for a self-signed certificate on your own network)</label>
  <div class="grid g-2e mt-2">
    <div class="field"><label for="db">Service account</label><input id="db" name="bind_dn" value="<?= h($S['ldap_bind_dn']) ?>" placeholder="CN=gencore,OU=Service,DC=clinic,DC=local" autocomplete="off"><small class="note">A read-only account used to look people up. Empty = anonymous.</small></div>
    <div class="field"><label for="dp">Its password</label><input id="dp" name="bind_pw" type="password" autocomplete="new-password" placeholder="<?= $has_pw ? 'saved; leave empty to keep' : '' ?>"><?php if ($has_pw): ?><label class="small"><input type="checkbox" name="clear_pw" value="1"> Remove the saved password</label><?php endif; ?></div>
  </div>
  <div class="field mt-2"><label for="dbase">Search base</label><input id="dbase" name="base" value="<?= h($S['ldap_base']) ?>" placeholder="DC=clinic,DC=local" required></div>
  <div class="field mt-2"><label for="dg">Only members of this group (optional)</label><input id="dg" name="group" value="<?= h($S['ldap_group']) ?>" placeholder="CN=Mail users,OU=Groups,DC=clinic,DC=local"><small class="note">The group's full name (DN). OpenLDAP needs the memberOf overlay for this.</small></div>
  <details class="mt-2"><summary class="small">Advanced</summary>
    <div class="grid g-2e mt-2">
      <div class="field"><label for="dm">Email attribute</label><input id="dm" name="mail_attr" value="<?= h($S['ldap_mail_attr']) ?>"></div>
      <div class="field"><label for="dn">Name attribute</label><input id="dn" name="name_attr" value="<?= h($S['ldap_name_attr']) ?>"></div>
    </div>
    <div class="field mt-2"><label for="de">Extra filter (optional)</label><input id="de" name="extra" value="<?= h($S['ldap_extra']) ?>" placeholder="(department=Clinic)"></div>
  </details>

  <h3 class="mt-3">Mailboxes</h3>
  <label class="small"><input type="checkbox" name="sync" value="1" <?= $S['ldap_sync'] === '1' ? 'checked' : '' ?>> Sync with the directory every 15 minutes</label>
  <label class="small mt-1"><input type="checkbox" name="create" value="1" <?= $S['ldap_create'] === '1' ? 'checked' : '' ?>> Create a mailbox for each person whose email address is in one of your domains</label>
  <div class="field mt-1" style="max-width:220px"><label for="dq">Quota for new mailboxes (MB, 0 = none)</label><input id="dq" name="quota" type="number" min="0" value="<?= (int)$S['ldap_quota'] ?>"></div>
  <label class="small mt-1"><input type="checkbox" name="disable" value="1" <?= $S['ldap_disable'] === '1' ? 'checked' : '' ?>> Switch off the mailbox of someone who leaves the directory (mail is kept; switched on again if they return)</label>
  <label class="small mt-1"><input type="checkbox" name="adopt" value="1" <?= $S['ldap_adopt'] === '1' ? 'checked' : '' ?>> Move existing mailboxes with the same address to the directory password (their local password is removed)</label>

  <div class="actions">
    <button class="btn" name="action" value="save">Save</button>
    <?php if ($S['ldap_on'] === '1'): ?><button class="btn btn-danger-ghost" name="action" value="off" data-confirm="Switch directory sign-in off? Directory mailboxes cannot sign in while it is off.">Switch off</button>
    <?php else: ?><button class="btn p" name="action" value="save-on" title="Saves, tests the connection and switches it on">Save and switch on</button><?php endif; ?>
  </div>
</form>

<div>
  <form class="card" method="post"><?= csrf_field() ?>
    <h3>Try it</h3>
    <p class="note">Uses the saved settings. Save first after a change.</p>
    <div class="actions" style="justify-content:flex-start">
      <button class="btn" name="action" value="test">Test the connection</button>
      <button class="btn" name="action" value="preview">Preview a sync</button>
      <button class="btn" name="action" value="sync" data-confirm="Create and switch off mailboxes as the preview shows?">Sync now</button>
    </div>
  </form>
  <div class="card mt-3"><h3>How it works</h3>
    <ul class="small">
      <li>Mail apps, <?= h(brand_app()) ?> and the phone profile all sign in with the directory password; the mail server never stores it.</li>
      <li>Two-step sign-in in <?= h(brand_app()) ?> and app passwords for mail apps keep working.</li>
      <li>Mailboxes not in the directory, like <span class="mono">postmaster@</span>, keep their own password. A single mailbox can be switched either way on its page (Devices tab).</li>
      <li>A password change happens in the directory; the webmail says so instead of offering it.</li>
      <li>Nothing is deleted: someone who leaves is switched off and the mail stays until you delete the mailbox.</li>
    </ul></div>
</div>
</div>
<?php layout_end(); ?>
