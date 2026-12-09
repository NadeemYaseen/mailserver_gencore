<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Panel admins. SUPER ADMIN (iRedMail global-admin mailbox, set on the server) manages this page; ADMIN = admin account
 * with domain 'ALL' (everything except this page and super-admin mailboxes); DOMAIN ADMIN = only the listed domains.
 * Domain admins are iRedMail admin accounts (vmail.admin) with rows in vmail.domain_admins, so iRedMail's own tools
 * see the same permissions. Their password is separate from any mailbox password. Two-step sign-in is forced at the
 * first sign-in, exactly like for server admins.
 */
require_once __DIR__ . '/layout.php';
require_auth();
require_super();

$doms = array_map(fn($x) => $x['domain'], domains_all());
$pick = function () use ($doms): array { $p = array_map('strtolower', (array)($_POST['domains'] ?? [])); return in_array('all', $p, true) ? ['ALL'] : array_values(array_intersect($doms, $p)); };
$roleText = fn(array $sel): string => $sel === ['ALL'] ? 'Admin (all domains)' : 'Domain admin for ' . implode(', ', $sel);
$isDomAdmin = function (string $u): bool { $st = db()->prepare('SELECT 1 FROM admin WHERE username = ?'); $st->execute([$u]); return (bool)$st->fetchColumn(); };

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = $_POST['action'] ?? '';
    $u = strtolower(trim((string)($_POST['u'] ?? '')));
    if ($act === 'create') {
        $name = trim((string)($_POST['name'] ?? '')); $pw = (string)($_POST['password'] ?? ''); $sel = $pick();
        $exists = db()->prepare('SELECT (SELECT COUNT(*) FROM admin WHERE username = ?) + (SELECT COUNT(*) FROM mailbox WHERE username = ?) + (SELECT COUNT(*) FROM alias WHERE address = ?)'); $exists->execute([$u, $u, $u]);
        if (!valid_email($u)) flash('danger', 'The sign-in name must look like an email address, e.g. admin@' . SITE_DOMAIN . '.');
        elseif ((int)$exists->fetchColumn()) flash('danger', "$u is already used by a mailbox, alias or admin. Choose a different sign-in name.");
        elseif (strlen($pw) < 12) flash('danger', 'The password must be at least 12 characters.');
        elseif (!$sel) flash('danger', 'Choose All domains (Admin) or at least one domain.');
        else {
            $pdo = db(); $pdo->beginTransaction();
            $pdo->prepare("INSERT INTO admin (username, password, name, language, passwordlastchange, created, modified, expired, active) VALUES (?, ?, ?, 'en_US', NOW(), NOW(), NOW(), '9999-12-31 00:00:00', 1)")
                ->execute([$u, hash_password($pw), $name]);
            foreach ($sel as $d) $pdo->prepare("INSERT INTO domain_admins (username, domain, created, modified, expired, active) VALUES (?, ?, NOW(), NOW(), '9999-12-31 00:00:00', 1)")->execute([$u, $d]);
            $pdo->commit();
            audit('admin-created', $u, ['domains' => $sel, 'name' => $name], 'ok', $roleText($sel) . ' created');
            alert_event('panel-admin', 'high', $roleText($sel) . " created: $u by " . current_user(), 'Two-step sign-in is set up at the first sign-in.', 'panel-admin:' . $u . ':' . time());
            flash('success', "Created $u: " . $roleText($sel) . '. Give them the password in person; at the first sign-in they link an authenticator app.');
        }
    } elseif ($u !== '' && $isDomAdmin($u)) {      // every other action is only for domain admins (never for server admins)
        switch ($act) {
            case 'domains':
                $sel = $pick();
                if (!$sel) { flash('danger', 'Choose All domains (Admin) or at least one domain, or delete the admin.'); break; }
                db()->prepare('DELETE FROM domain_admins WHERE username = ?')->execute([$u]);
                foreach ($sel as $d) db()->prepare("INSERT INTO domain_admins (username, domain, created, modified, expired, active) VALUES (?, ?, NOW(), NOW(), '9999-12-31 00:00:00', 1)")->execute([$u, $d]);
                audit('admin-domains', $u, ['domains' => $sel], 'ok', 'Role changed to ' . $roleText($sel));
                flash('success', "$u is now: " . $roleText($sel) . '.'); break;
            case 'active':
                $on = (int)!empty($_POST['on']);
                db()->prepare('UPDATE admin SET active = ?, modified = NOW() WHERE username = ?')->execute([$on, $u]);
                audit('admin-' . ($on ? 'enabled' : 'disabled'), $u, '', 'ok', $on ? 'Admin enabled' : 'Admin disabled');
                flash('success', "$u " . ($on ? 'can sign in again.' : 'can no longer sign in.')); break;
            case 'password':
                $pw = (string)($_POST['password'] ?? '');
                if (strlen($pw) < 12) { flash('danger', 'The password must be at least 12 characters.'); break; }
                db()->prepare('UPDATE admin SET password = ?, passwordlastchange = NOW(), modified = NOW() WHERE username = ?')->execute([hash_password($pw), $u]);
                audit('admin-password', $u, '', 'ok', 'Admin password changed');
                flash('success', "New password set for $u."); break;
            case 'reset-2fa':
                ep_db()->prepare('DELETE FROM admin_2fa WHERE username = ?')->execute([$u]);
                ep_db()->prepare('DELETE FROM admin_passkeys WHERE username = ?')->execute([$u]);
                audit('admin-2fa-reset', $u, '', 'ok', 'Authenticator and passkeys removed; re-enrol at next sign-in');
                alert_event('panel-2fa', 'high', "2FA reset for $u by " . current_user(), 'The admin links a new authenticator at the next sign-in.', 'panel-2fa-reset:' . $u . ':' . time());
                flash('success', "$u sets up a new authenticator at the next sign-in."); break;
            case 'delete':
                db()->prepare('DELETE FROM domain_admins WHERE username = ?')->execute([$u]);
                db()->prepare('DELETE FROM admin WHERE username = ?')->execute([$u]);
                ep_db()->prepare('DELETE FROM admin_2fa WHERE username = ?')->execute([$u]);
                ep_db()->prepare('DELETE FROM admin_passkeys WHERE username = ?')->execute([$u]);
                audit('admin-deleted', $u, '', 'ok', 'Admin account deleted');
                alert_event('panel-admin', 'high', "Admin deleted: $u by " . current_user(), '', 'panel-admin-del:' . $u . ':' . time());
                flash('success', "Deleted $u."); break;
        }
    } else {
        flash('danger', 'Super admins are managed on the server, not here.');
    }
    header('Location: admins.php'); exit;
}

// list
$globals = db()->query("SELECT m.username, m.name, 'super' kind, m.active FROM mailbox m WHERE m.isglobaladmin = 1")->fetchAll();
$dadm = db()->query("SELECT a.username, a.name, a.active, a.created, a.passwordlastchange, GROUP_CONCAT(LOWER(da.domain) ORDER BY da.domain) doms FROM admin a
    LEFT JOIN domain_admins da ON da.username = a.username GROUP BY a.username ORDER BY (MAX(LOWER(da.domain) = 'all')) DESC, a.username")->fetchAll();
$tfa = array_flip(ep_db()->query('SELECT username FROM admin_2fa WHERE enabled = 1')->fetchAll(PDO::FETCH_COLUMN));
$pkn = ep_db()->query('SELECT username, COUNT(*) FROM admin_passkeys GROUP BY username')->fetchAll(PDO::FETCH_KEY_PAIR);
$lastok = ep_db()->query("SELECT username, MAX(ts) FROM login_attempts WHERE ok = 1 AND stage = '2fa' GROUP BY username")->fetchAll(PDO::FETCH_KEY_PAIR);

layout_start('Panel admins', 'admins', ['crumbs' => [['Administration', null]],
    'sub' => 'Who can sign in to this panel. Super admins manage everything including this page; admins manage everything else; domain admins only the mailboxes of their domains.']);
?>
<div class="grid g-2">
  <div style="display:flex;flex-direction:column;gap:16px;min-width:0">
    <div class="card flush"><h3 style="padding:14px 18px 0">Admins and domain admins</h3>
      <div class="tablewrap"><table class="t"><thead><tr><th>Admin</th><th>Role</th><th>Two-step</th><th>Last sign-in</th><th>Status</th></tr></thead><tbody>
      <?php foreach ($dadm as $a): $ds = array_filter(explode(',', (string)$a['doms'])); ?>
        <tr><td><b><?= h($a['username']) ?></b><div class="note"><?= h($a['name'] ?: '—') ?></div></td>
          <td><?php if (in_array('all', $ds, true)): ?><?= pill('Admin: all domains', 'ok') ?><?php else: ?><span class="note">Domain admin</span> <?php foreach ($ds as $d) echo pill($d, 'i'), ' '; ?><?= $ds ? '' : pill('none: cannot sign in', 'b') ?><?php endif; ?></td>
          <td><?= isset($tfa[$a['username']]) ? pill('set up', 'ok') : pill('at first sign-in', 'w') ?><?= !empty($pkn[$a['username']]) ? ' ' . pill($pkn[$a['username']] . ' passkey(s)', 'n') : '' ?></td>
          <td class="small nowrap"><?= !empty($lastok[$a['username']]) ? h(ago2((int)$lastok[$a['username']])) : 'never' ?></td>
          <td><?= (int)$a['active'] ? pill('active', 'ok') : pill('disabled', 'b') ?></td></tr>
        <tr><td colspan="5" style="background:var(--surface-2)">
          <details><summary class="small"><b>Manage <?= h($a['username']) ?></b></summary>
            <div class="grid g-2e" style="margin-top:10px">
              <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="domains"><input type="hidden" name="u" value="<?= h($a['username']) ?>">
                <div class="small"><b>Role</b></div><div class="checks-mini"><label class="small"><input type="checkbox" name="domains[]" value="ALL" <?= in_array('all', $ds, true) ? 'checked' : '' ?>> <b>All domains: Admin</b></label><?php foreach ($doms as $d): ?><label class="small"><input type="checkbox" name="domains[]" value="<?= h($d) ?>" <?= in_array($d, $ds, true) ? 'checked' : '' ?>> <?= h($d) ?></label><?php endforeach; ?></div>
                <div class="actions"><button class="btn btn-xs" type="submit">Save role</button></div></form>
              <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="password"><input type="hidden" name="u" value="<?= h($a['username']) ?>">
                <div class="small"><b>New password</b></div><div style="display:flex;gap:6px;margin-top:4px"><input id="pw<?= md5($a['username']) ?>" name="password" type="text" minlength="12" required autocomplete="off"><button class="btn btn-xs" type="button" data-genpw="pw<?= md5($a['username']) ?>">Generate</button></div>
                <div class="actions"><button class="btn btn-xs" type="submit">Set password</button></div></form>
            </div>
            <form method="post" class="actions"><?= csrf_field() ?><input type="hidden" name="u" value="<?= h($a['username']) ?>">
              <input type="hidden" name="on" value="<?= (int)$a['active'] ? 0 : 1 ?>"><button class="btn btn-xs" type="submit" name="action" value="active"><?= (int)$a['active'] ? 'Disable' : 'Enable' ?></button>
              <button class="btn btn-xs" type="submit" name="action" value="reset-2fa" data-confirm="Remove <?= h($a['username']) ?>'s authenticator and passkeys? They set up a new one at the next sign-in.">Reset two-step</button>
              <button class="btn btn-xs d" type="submit" name="action" value="delete" data-confirm="Delete the admin account <?= h($a['username']) ?>? Mailboxes are not affected." data-confirm-type="<?= h($a['username']) ?>" data-confirm-label="Delete admin">Delete</button></form>
          </details></td></tr>
      <?php endforeach; ?>
      <?php if (!$dadm): ?><tr><td colspan="5" class="empty">No domain admins yet.</td></tr><?php endif; ?>
      </tbody></table></div></div>
    <div class="card"><h3>Super admins</h3>
      <div class="list"><?php foreach ($globals as $g): ?><div class="row"><span class="sev ok"></span><div><b><?= h($g['username']) ?></b> <?= pill('super admin', 'ok') ?> <?= isset($tfa[$g['username']]) ? pill('two-step on', 'n') : pill('two-step off', 'w') ?><div class="note"><?= h($g['name'] ?: '') ?></div></div></div><?php endforeach; ?></div>
      <p class="note mt-2">Super admins are iRedMail global-admin mailboxes, changed on the server only, so nobody can raise their own rights from the panel. Only a super admin can change a super admin's mailbox.</p></div>
  </div>
  <div style="display:flex;flex-direction:column;gap:16px;min-width:0">
    <form class="card" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="create">
      <h3>New admin</h3>
      <div class="field"><label for="au">Sign-in name</label><input id="au" name="u" type="email" required placeholder="admin@<?= h(SITE_DOMAIN) ?>"><small>Looks like an email address but is not a mailbox. It must not be an existing mailbox.</small></div>
      <div class="field mt-2"><label for="an">Name</label><input id="an" name="name" placeholder="e.g. Ahmed (GIS IT)"></div>
      <div class="field mt-2"><label for="ap">Password</label><div style="display:flex;gap:6px"><input id="ap" name="password" type="text" minlength="12" required autocomplete="off"><button class="btn" type="button" data-genpw="ap">Generate</button></div><small>At least 12 characters. Give it to them in person.</small></div>
      <div class="field mt-2"><label>Role</label><div class="checks-mini"><label class="small"><input type="checkbox" name="domains[]" value="ALL"> <b>All domains: Admin</b> (everything except this page)</label><?php foreach ($doms as $d): ?><label class="small" style="font-weight:400"><input type="checkbox" name="domains[]" value="<?= h($d) ?>"> <?= h($d) ?></label><?php endforeach; ?></div></div>
      <small class="note">Tick <b>All domains</b> for an Admin, or only the domains a domain admin manages.</small>
      <div class="actions"><button class="btn p" type="submit">Create admin</button></div>
    </form>
    <div class="card"><h3>What an admin can do</h3>
      <div class="list small">
        <div class="row"><span class="sev ok"></span><div>Everything a super admin can, in every domain: mailboxes, limits, access, lockdown, Security Center, Fail2ban, Queue, Alerts, DMARC, Audit Log.</div></div>
        <div class="row"><span class="sev b"></span><div>Cannot open this page (create or change admins) and cannot change, lock down or delete a super admin's mailbox.</div></div>
      </div></div>
    <div class="card"><h3>What a domain admin can do</h3>
      <div class="list small">
        <div class="row"><span class="sev ok"></span><div>Create, edit, disable and delete mailboxes in their domains; reset passwords; set storage quotas; import from CSV; bulk actions; sign users out everywhere.</div></div>
        <div class="row"><span class="sev ok"></span><div>See their users' sign-ins, devices, storage and Mail Log (only mail involving their domains).</div></div>
        <div class="row"><span class="sev b"></span><div>Cannot see other domains, the Dashboard, Security Center, Fail2ban, Queue, Alerts, DMARC, Audit Log or Weekly report.</div></div>
        <div class="row"><span class="sev b"></span><div>Cannot change sending limits, allowed networks or services (the anti-spam and anti-hijack controls stay with you), and cannot lock down accounts.</div></div>
        <div class="row"><span class="sev w"></span><div>The panel is reachable only from approved networks. Someone working elsewhere needs their IP added on the server.</div></div>
      </div></div>
  </div>
</div>
<?php layout_end();
