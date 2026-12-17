<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/** Mailbox page: everything about one mailbox. */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/signature-lib.php';
require_once __DIR__ . '/mailbox-delete-lib.php';
require_auth();

$u = strtolower(trim((string)($_GET['u'] ?? $_POST['u'] ?? '')));
$m = valid_email($u) ? mb_row($u) : null;
$dir = $m && ($m['auth_source'] ?? '') === 'ldap';   // I-01: password checked by the directory
if (!$m) { flash('danger', 'Mailbox not found.'); header('Location: domains.php'); exit; }
$d = $m['domain'];
$GLOBALS['P2_DOMAIN'] = $d;
require_domain($d);
$GLOBAL = is_global_admin();
$TABS = ['overview' => 'Overview', 'profile' => 'Details & signature', 'access' => 'Access & services', 'limit' => 'Sending limit', 'signins' => 'Sign-ins', 'devices' => 'Devices', 'maillog' => 'Mail log', 'forwarding' => 'Forwarding & filters', 'audit' => 'Audit'];
if (!$GLOBAL) unset($TABS['access'], $TABS['limit']);
$tab = array_key_exists($_GET['tab'] ?? '', $TABS) ? $_GET['tab'] : 'overview';
$back = fn(string $t) => 'mailbox.php?' . http_build_query(['u' => $u, 'tab' => $t]);

// ─── actions ────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = $_POST['action'] ?? '';
    if (!can_change_mailbox($u)) deny_super_mailbox($u, $back($_POST['tab'] ?? 'overview'));
    $to = $back($_POST['tab'] ?? 'overview');
    if (in_array($act, ['access', 'limit-save', 'limit-del'], true)) require_global();   // network/service access and sending limits: server admins only
    switch ($act) {
        case 'profile-save':
            $prof = profile_from_post($_POST);
            if ($prof['name'] !== '' && $prof['name'] !== (string)$m['name']) db()->prepare('UPDATE mailbox SET name = ?, modified = NOW() WHERE username = ?')->execute([$prof['name'], $u]);
            $msg = profile_apply($u, $d, $prof, sig_template($d) !== null && !empty($_POST['write_sig']));
            flash(str_contains($msg, 'could not') ? 'danger' : 'success', $msg . (!empty($_POST['write_sig']) && sig_template($d) ? ' The user sees it after reloading ' . brand_app() . '.' : ''));
            break;
        case 'edit':
            $pass = (string)($_POST['password'] ?? '');
            if ($pass !== '' && $dir) { flash('danger', 'This mailbox signs in with the directory password; change it in the directory.'); break; }
            if ($pass !== '' && ($pp = password_problem($u, $pass)) !== '') { flash('danger', $pp); break; }
            $ok = update_mailbox($u, trim((string)($_POST['name'] ?? '')), $pass !== '' ? $pass : null, max(0, (int)($_POST['quota_mb'] ?? 0)), (int)!empty($_POST['active']));
            flash($ok ? 'success' : 'danger', $ok ? 'Saved.' . ($pass !== '' ? ' Password changed.' : '') : 'Could not save.');
            break;
        case 'groups':
            update_memberships_for_user($u, $d, (array)($_POST['groups'] ?? []));
            flash('success', 'Group membership saved.');
            break;
        case 'delete':
            $r = delete_mailbox_full($u);
            flash($r['ok'] ? 'success' : 'danger', $r['message']);
            if ($r['ok']) { header('Location: domain.php?d=' . urlencode($d)); exit; }
            break;
        case 'access':
            $bad = null; $nets = normalize_nets((string)($_POST['allow_nets'] ?? ''), $bad);
            if ($nets === null) { flash('danger', 'Not a valid IP or range: ' . $bad); break; }
            $set = []; $vals = [];
            foreach (P2_SERVICES as $k => $s) foreach ($s[2] as $c) { $set[] = "`$c` = ?"; $vals[] = (int)!empty($_POST['svc'][$k]); }
            $set[] = 'allow_nets = ?'; $vals[] = $nets !== '' ? $nets : null; $vals[] = $u;
            db()->prepare('UPDATE mailbox SET ' . implode(', ', $set) . ', modified = NOW() WHERE username = ?')->execute($vals);
            $msg = 'Access saved.';
            if (!empty($_POST['kick'])) { $k = tool_exec(['kick', $u]); $msg .= !empty($k['ok']) ? ' Open sessions disconnected.' : ''; }
            flash('success', $msg);
            break;
        case 'signout-all':
            // 1. optional new password (devices keep reconnecting with a saved password otherwise)
            $pass = $dir ? '' : (string)($_POST['password'] ?? '');
            if ($pass !== '' && ($pp = password_problem($u, $pass)) !== '') { flash('danger', $pp); break; }
            $done = [];
            if ($pass !== '') {
                db()->prepare('UPDATE mailbox SET password = ?, passwordlastchange = NOW(), modified = NOW() WHERE username = ?')->execute([hash_password($pass), $u]);
                $done[] = 'password changed';
                try { $ap = db()->prepare('DELETE FROM app_passwords WHERE username = ?'); $ap->execute([$u]); if ($ap->rowCount()) $done[] = $ap->rowCount() . ' app password(s) removed'; }
                catch (PDOException $e) { /* migration 0004 not applied */ }
            }
            // 2. open IMAP/POP3 sessions
            $k = tool_exec(['kick', $u]); $done[] = !empty($k['ok']) ? 'mail-app sessions disconnected' : 'could not disconnect mail apps (' . ($k['error'] ?? '?') . ')';
            // 3. GenCore Mail sign-ins (web and Windows app)
            $z = tool_exec(['zmail-signout', $u]); $n = (int)($z['count'] ?? 0); $done[] = !empty($z['ok']) ? $n . ' ' . brand_app() . ' sign-in(s) ended' : 'could not end ' . brand_app() . ' sign-ins (' . ($z['error'] ?? '?') . ')';
            audit('signout-all', $u, ['password_changed' => $pass !== '', 'zmail_signins' => $n], 'ok', 'Signed out everywhere: ' . implode(', ', $done));
            flash('success', 'Signed out everywhere: ' . implode(', ', $done) . '.' . ($pass === '' ? ' Devices with the saved password will sign in again by themselves.' : ' Give the new password to the user.'));
            break;
        case 'auth-source':   // I-01: local password <-> directory (LDAP / AD) password
            require_global();
            if (empty($_POST['to_dir'])) {
                $pass = (string)($_POST['password'] ?? '');
                if (($pp = password_problem($u, $pass)) !== '') { flash('danger', 'Set a local password to switch back: ' . $pp); break; }
                db()->prepare("UPDATE mailbox SET auth_source = '', password = ?, passwordlastchange = NOW(), modified = NOW() WHERE username = ?")->execute([hash_password($pass), $u]);
                audit('mailbox-auth-local', $u, [], 'ok', 'Mailbox signs in with a local password again');
                flash('success', 'The mailbox now uses the local password you set. Give it to the user.');
            } else {
                db()->prepare("UPDATE mailbox SET auth_source = 'ldap', password = '', modified = NOW() WHERE username = ?")->execute([$u]);
                tool_exec(['kick', $u]);
                audit('mailbox-auth-directory', $u, [], 'ok', 'Mailbox signs in with the directory password');
                flash('success', 'The mailbox now signs in with the directory password. Its local password was removed and open mail-app sessions ended.');
            }
            break;
        case 'apppw-del':   // M-04: revoke one app password (the user manages them in GenCore Mail)
            $ap = db()->prepare('SELECT name FROM app_passwords WHERE id = ? AND username = ?'); $ap->execute([(int)($_POST['id'] ?? 0), $u]); $nm = $ap->fetchColumn();
            if ($nm !== false) {
                db()->prepare('DELETE FROM app_passwords WHERE id = ? AND username = ?')->execute([(int)$_POST['id'], $u]);
                tool_exec(['kick', $u]);
                audit('app-password-delete', $u, ['name' => $nm], 'ok', "App password \"$nm\" removed");
                flash('success', "App password \"$nm\" removed; open mail-app sessions were disconnected.");
            }
            break;
        case 'kick':
            $k = tool_exec(['kick', $u]);
            flash(!empty($k['ok']) ? 'success' : 'danger', !empty($k['ok']) ? 'Disconnected: ' . ($k['message'] ?? '') : ($k['error'] ?? 'Failed.'));
            break;
        case 'limit-save':
        case 'limit-del':
            $pdo = apd_db();
            if ($act === 'limit-del') {
                $id = $pdo->prepare("SELECT id FROM throttle WHERE account = ? AND kind = 'outbound'"); $id->execute([$u]); $id = $id->fetchColumn();
                if ($id) { $pdo->prepare('DELETE FROM throttle_tracking WHERE tid = ?')->execute([$id]); $pdo->prepare('DELETE FROM throttle WHERE id = ?')->execute([$id]); }
                flash('success', 'Removed; this mailbox uses the domain or server limit.');
            } else {
                $v = fn($k) => ($x = trim((string)($_POST[$k] ?? ''))) === '' ? -1 : max(0, (int)$x);
                $period = (int)($_POST['period'] ?? 3600) === 86400 ? 86400 : 3600;
                $size = $v('msg_size_mb'); $size = $size > 0 ? $size * 1048576 : $size;
                $pdo->prepare("INSERT INTO throttle (account, kind, priority, period, msg_size, max_msgs, max_quota, max_rcpts) VALUES (?, 'outbound', 100, ?, ?, ?, -1, ?)
                               ON DUPLICATE KEY UPDATE period = VALUES(period), msg_size = VALUES(msg_size), max_msgs = VALUES(max_msgs), max_rcpts = VALUES(max_rcpts)")
                    ->execute([$u, $period, $size, $v('max_msgs'), $v('max_rcpts')]);
                flash('success', 'Sending limit saved.');
            }
            break;
        case 'sieve-off':
            $r = tool_exec(['sieve-off', $u]);
            flash(!empty($r['ok']) ? 'success' : 'danger', !empty($r['ok']) ? $r['message'] : ($r['error'] ?? 'Failed.'));
            break;
        case 'fwd-del':
            $st = db()->prepare('DELETE FROM forwardings WHERE id = ? AND address = ? AND forwarding <> address AND is_list = 0 AND is_maillist = 0');
            $st->execute([(int)($_POST['id'] ?? 0), $u]);
            flash($st->rowCount() ? 'success' : 'danger', $st->rowCount() ? 'Forward removed.' : 'Forward not found.');
            break;
    }
    header('Location: ' . $to); exit;
}

if ($tab === 'signins' && ($_GET['export'] ?? '') === 'csv') {
    $days = in_array((int)($_GET['days'] ?? 7), [1, 7, 30, 90], true) ? (int)($_GET['days'] ?? 7) : 7;
    $all = ep_db()->prepare('SELECT ts, ip, proto, ok, loc FROM lg WHERE user = ? AND ts > ? ORDER BY ts DESC'); $all->execute([$u, time() - $days * 86400]);
    audit('export-csv', $u, ['tab' => 'signins', 'days' => $days], 'ok', 'Sign-ins exported');
    csv_out("signins-$u-" . date('Ymd') . '.csv', ['time', 'result', 'service', 'ip', 'location'],
        array_map(fn($e) => [date('Y-m-d H:i:s', (int)$e['ts']), (int)$e['ok'] ? 'ok' : 'failed', $e['proto'], $e['ip'], $e['loc']], $all->fetchAll()));
}

$st = mb_state($m);
$li = $m['lastip'];
$actions = '<a class="btn" href="' . h($back('overview')) . '#edit">Reset password</a>'
         . ($GLOBAL ? '<a class="btn d" href="lockdown.php?user=' . urlencode($u) . '">Lock down…</a>' : '')
         . '<form method="post" style="display:inline">' . csrf_field() . '<input type="hidden" name="u" value="' . h($u) . '"><input type="hidden" name="tab" value="overview">'
         . '<button class="btn d" type="submit" name="action" value="delete" data-confirm="' . h(delete_confirm_text($u)) . '" data-confirm-type="' . h($u) . '" data-confirm-label="Delete mailbox">Delete…</button></form>';
layout_start($u, 'domain:' . $d, ['crumbs' => [['Domains', 'domains.php'], [$d, 'domain.php?d=' . urlencode($d)], [strstr($u, '@', true), null]],
    'sub' => $m['name'] ?: 'No display name', 'actions' => $actions]);
?>
<div class="strip">
  <?= pill($st[0], $st[1]) ?>
  <?= $m['allow_nets'] ? pill('IP locked', 'i') : '' ?>
  <?= $dir ? pill('Directory sign-in', 'i') : '' ?>
  <span class="chip">Storage <?= fmt_size((int)$m['bytes']) ?><?= (int)$m['quota'] ? ' of ' . fmt_size((int)$m['quota'] * 1048576) : '' ?></span>
  <span class="chip">Last sign-in <?= h(ago2((int)$m['last_login'])) ?></span>
  <?php if ($li): ?><span class="chip"><?= h(strtoupper($li['proto'])) ?> · <?= h($li['loc'] ?: $li['ip']) ?></span><?php endif; ?>
  <?= svc_badges($m) ?>
</div>
<div class="tabs" role="tablist"><?php foreach ($TABS as $k => $t): ?><a class="tab<?= $tab === $k ? ' on' : '' ?>" href="<?= h($back($k)) ?>"><?= h($t) ?></a><?php endforeach; ?></div>

<?php if ($tab === 'overview'):
    $groups = get_groups_for_domain($d);
    $mine = get_memberships_for_user($u);
    $created = $m['created'] ?? '';
?>
<div class="grid g-2">
  <?= p2_chart('mbox', 'Mail and sign-in activity', ['u' => $u, 'default' => '30d', 'height' => 220]) ?>
  <?= p2_chart('storage', 'Storage', ['u' => $u, 'default' => '30d', 'height' => 220, 'ranges' => ['30d' => '30 days', '90d' => '90 days', '365d' => '1 year']]) ?>
</div>
<div class="grid g-2e">
  <form class="card" method="post" id="edit"><?= csrf_field() ?><input type="hidden" name="u" value="<?= h($u) ?>"><input type="hidden" name="action" value="edit"><input type="hidden" name="tab" value="overview">
    <h3>Mailbox details</h3>
    <div class="fgrid">
      <div class="field"><label for="fn">Display name</label><input id="fn" name="name" value="<?= h($m['name']) ?>"></div>
      <div class="field"><label for="fq">Quota (MB)</label><input id="fq" name="quota_mb" type="number" min="0" value="<?= (int)$m['quota'] ?>"><small>0 = no limit</small></div>
      <?php if ($dir): ?><div class="field"><label>Password</label><p class="small">Checked by the organisation's directory (LDAP / Active Directory). Change it there.</p></div><?php else: ?><div class="field"><label for="fp">New password</label><div style="display:flex;gap:6px"><input id="fp" name="password" type="password" minlength="<?= pw_policy()['pw_min_length'] ?>" autocomplete="new-password" placeholder="leave empty to keep"><button class="btn" type="button" data-genpw="fp">Generate</button></div><small><?= h(pw_policy_text()) ?> Tell the user in person or by phone; devices must be updated.</small></div><?php endif; ?>
      <div class="field"><label>Status</label><label class="small" style="font-weight:400"><input type="checkbox" name="active" value="1" <?= (int)$m['active'] ? 'checked' : '' ?>> Mailbox enabled (can sign in and receive mail)</label></div>
    </div>
    <div class="actions"><button class="btn p" type="submit">Save</button></div>
  </form>
  <div class="card"><h3>Summary</h3>
    <dl class="kv">
      <dt>Storage</dt><dd><?= quota_bar((int)$m['bytes'], (int)$m['quota']) ?></dd>
      <dt>Last IMAP</dt><dd><?= $m['last_imap'] ? h(date('d M Y H:i', (int)$m['last_imap'])) : 'never' ?></dd>
      <dt>Last POP3</dt><dd><?= $m['last_pop3'] ? h(date('d M Y H:i', (int)$m['last_pop3'])) : 'never' ?></dd>
      <dt>Last mail received</dt><dd><?= $m['last_lda'] ? h(date('d M Y H:i', (int)$m['last_lda'])) : '—' ?></dd>
      <dt>Last location</dt><dd><?= $li ? h(($li['loc'] ?: '') . ' (' . $li['ip'] . ')') : '—' ?></dd>
      <dt>Created</dt><dd><?= h($created ? date('d M Y', strtotime($created)) : '—') ?></dd>
      <dt>Password changed</dt><dd><?= h(!empty($m['passwordlastchange']) ? date('d M Y H:i', strtotime($m['passwordlastchange'])) : '—') ?></dd>
    </dl></div>
  <?php
    // security check
    $sv = tool_exec(['sieve-audit']);
    $local = array_map('strtolower', db()->query('SELECT domain FROM domain')->fetchAll(PDO::FETCH_COLUMN));
    $isext = fn($a) => !in_array(strtolower(substr(strrchr($a, '@') ?: '', 1)), $local, true);
    $extfw = [];
    foreach ($sv['scripts'] ?? [] as $s) if ($s['user'] === $u && $s['active']) foreach ($s['redirects'] as $r) if ($isext($r['to'])) $extfw[] = $r['to'];
    $fq = db()->prepare('SELECT forwarding FROM forwardings WHERE address = ? AND forwarding <> address AND is_list = 0 AND is_maillist = 0'); $fq->execute([$u]);
    foreach ($fq->fetchAll(PDO::FETCH_COLUMN) as $x) if ($isext($x)) $extfw[] = $x;
    $lgq = ep_db()->prepare('SELECT SUM(ok=0 AND ts > UNIX_TIMESTAMP()-86400) bad24, COUNT(DISTINCT CASE WHEN ok=1 THEN SUBSTRING_INDEX(ip, ".", 2) END) nets7, SUM(ok=1 AND loc LIKE "Microsoft%") ms FROM lg WHERE user = ? AND ts > UNIX_TIMESTAMP()-7*86400');
    $lgq->execute([$u]); $lgs = $lgq->fetch();
    $pwage = !empty($m['passwordlastchange']) ? (int)floor((time() - strtotime($m['passwordlastchange'])) / 86400) : null;
    $qp = (int)$m['quota'] > 0 ? $m['bytes'] / ((int)$m['quota'] * 1048576) : 0;
    $checks = [
        [$extfw ? 'b' : 'ok', $extfw ? 'Copies mail to outside addresses: ' . implode(', ', array_unique($extfw)) : 'No forwarding to outside addresses', $extfw ? 'forwarding' : null],
        [(int)$lgs['bad24'] >= 10 ? 'b' : ((int)$lgs['bad24'] ? 'w' : 'ok'), (int)$lgs['bad24'] ? (int)$lgs['bad24'] . ' failed sign-ins in 24 h (old password on a device, or guessing)' : 'No failed sign-ins in 24 h', (int)$lgs['bad24'] ? 'signins' : null],
        [(int)$lgs['nets7'] > 4 ? 'w' : 'ok', (int)$lgs['nets7'] . ' network(s) used in 7 days', 'signins'],
        [$pwage === null ? 'n' : ($pwage > 365 ? 'w' : 'ok'), $pwage === null ? 'Password age unknown' : "Password changed $pwage days ago", null],
        [$qp >= .9 ? 'b' : ($qp >= .75 ? 'w' : 'ok'), (int)$m['quota'] ? round($qp * 100) . '% of storage quota used' : 'No storage limit set', null],
    ];
    if ((int)$lgs['ms']) $checks[] = ['i', 'Connects through Microsoft cloud (New Outlook / Outlook mobile): real location hidden', 'signins'];
  ?>
  <div class="card"><h3>Security check</h3>
    <?php foreach ($checks as $c): ?><div class="sec-row"><span class="sev <?= $c[0] ?>"></span><div class="small"><?= $c[2] ? '<a href="' . h($back($c[2])) . '">' . h($c[1]) . '</a>' : h($c[1]) ?></div></div><?php endforeach; ?>
  </div>
  <?php if ($groups): ?>
  <form class="card" method="post"><?= csrf_field() ?><input type="hidden" name="u" value="<?= h($u) ?>"><input type="hidden" name="action" value="groups"><input type="hidden" name="tab" value="overview">
    <h3>Group addresses</h3>
    <div class="checks"><?php foreach ($groups as $g): $ga = is_array($g) ? ($g['address'] ?? reset($g)) : $g; ?>
      <label><input type="checkbox" name="groups[]" value="<?= h($ga) ?>" <?= in_array($ga, $mine, true) ? 'checked' : '' ?>><span><b><?= h($ga) ?></b></span></label><?php endforeach; ?></div>
    <div class="actions"><button class="btn p" type="submit">Save membership</button></div></form>
  <?php endif; ?>
  <form class="card danger-zone" method="post"><?= csrf_field() ?><input type="hidden" name="u" value="<?= h($u) ?>"><input type="hidden" name="tab" value="overview">
    <h3>Danger zone</h3>
    <p class="note">Lock down if the account may be in someone else's hands. For someone who is leaving, Disable first (untick “Mailbox enabled”) and delete later. Delete signs the person out everywhere, removes them from groups and shared mailboxes, clears their <?= h(brand_app()) ?> data and stops mail to the address; their mail files are kept <?= DELETE_KEEP_DAYS ?> days for recovery, then removed.</p>
    <div class="actions"><a class="btn d" href="<?= h($back('devices')) ?>#signout">Sign out everywhere…</a><?php if ($GLOBAL): ?><a class="btn d" href="lockdown.php?user=<?= urlencode($u) ?>">Lock down…</a><?php endif; ?>
      <button class="btn d" type="submit" name="action" value="delete" data-confirm="<?= h(delete_confirm_text($u)) ?>" data-confirm-type="<?= h($u) ?>" data-confirm-label="Delete mailbox">Delete mailbox</button></div>
  </form>
</div>

<?php elseif ($tab === 'profile'):
    $prof = profile_get($u) + ['name' => (string)$m['name']];
    $sigt = sig_template($d);
    try { $cur = $sigt ? sig_current($u) : null; $curErr = false; } catch (Throwable $e) { $cur = null; $curErr = true; }
    $pu = !empty($prof['updated']) ? (int)$prof['updated'] : 0;
?>
<form class="card" method="post" id="profile-form"><?= csrf_field() ?><input type="hidden" name="u" value="<?= h($u) ?>"><input type="hidden" name="action" value="profile-save"><input type="hidden" name="tab" value="profile">
  <h3>Staff details <?= $pu ? '<span class="note">· saved ' . h(ago2($pu)) . '</span>' : '' ?></h3>
  <div class="fgrid"><?= profile_fields_html($prof, 'pf') ?></div>
  <p class="note">Full name is also the mailbox display name. Office number is the company number unless you type a direct line.</p>
  <?php if ($sigt): ?>
  <h3 style="margin-top:16px">Email signature (<?= h(brand_app()) ?>)</h3>
  <?= sig_preview_html($sigt, $u, '#profile-form') ?>
  <label class="small" style="display:block;margin-top:10px"><input type="checkbox" name="write_sig" value="1" <?= $cur ? '' : 'checked' ?>> Save this as the user's <?= h(brand_app()) ?> signature<?= $cur ? ' <b>(replaces the signature they have now, shown below)</b>' : '' ?></label>
  <p class="note">Added to new mail and to replies. The user sees it after reloading <?= h(brand_app()) ?>, and can still change it in <?= h(brand_app()) ?> › Settings › Signatures. Outlook signatures are separate and set on the PC.</p>
  <?php else: ?>
  <p class="note">No signature template for <?= h($d) ?> yet, so only the details are saved.</p>
  <?php endif; ?>
  <div class="actions"><button class="btn p" type="submit">Save</button></div>
</form>
<?php if ($sigt): ?>
<div class="card"><h3>Current <?= h(brand_app()) ?> signature</h3>
  <?php if ($curErr): ?><div class="empty">Could not read <?= h(brand_app()) ?> settings.</div>
  <?php elseif ($cur): ?><iframe sandbox="" title="Current signature" style="width:100%;height:170px;border:1px solid var(--border,#ddd);border-radius:8px;background:#fff" srcdoc="<?= h('<!doctype html><meta charset="utf-8"><body style="margin:12px;font-family:Helvetica,Arial,sans-serif">' . (string)$cur['html']) ?>"></iframe>
    <p class="note">Added to: <?= !empty($cur['onNew']) ? 'new mail' : '' ?><?= !empty($cur['onNew']) && !empty($cur['onReply']) ? ' and ' : '' ?><?= !empty($cur['onReply']) ? 'replies' : '' ?><?= empty($cur['onNew']) && empty($cur['onReply']) ? 'nothing (turned off by the user)' : '' ?>.</p>
  <?php else: ?><div class="empty">No <?= h(brand_app()) ?> signature yet.</div><?php endif; ?>
</div>
<?php endif; ?>

<?php elseif ($tab === 'access'): ?>
<form class="card" method="post"><?= csrf_field() ?><input type="hidden" name="u" value="<?= h($u) ?>"><input type="hidden" name="action" value="access"><input type="hidden" name="tab" value="access">
  <h3>Services</h3>
  <div class="checks"><?php foreach (P2_SERVICES as $k => $s): $on = svc_state($m, $k); ?>
    <label><input type="checkbox" name="svc[<?= $k ?>]" value="1" <?= $on !== false ? 'checked' : '' ?>><span><b><?= h($s[0]) ?></b><?= $on === null ? ' <span class="pill w">partly on</span>' : '' ?><small><?= h($s[1]) ?></small></span></label><?php endforeach; ?></div>
  <p class="note">Receiving mail is never affected. Turning IMAP off also blocks <?= h(brand_app()) ?>.</p>
  <div class="field" style="margin-top:12px"><label for="an">Allowed sign-in networks</label>
    <textarea id="an" name="allow_nets" rows="4" placeholder="Empty = anywhere"><?= h(str_replace(',', "\n", (string)$m['allow_nets'])) ?></textarea>
    <div class="toolbar" style="margin-top:6px"><span class="note">Add:</span>
      <?php foreach (['Office' => implode(',', OFFICE_NETS), brand_app() . ' (this server)' => '127.0.0.1,::1', 'Microsoft cloud (Outlook)' => '40.96.0.0/13,40.104.0.0/15,52.96.0.0/14'] as $l => $v): ?>
        <button class="btn btn-xs" type="button" onclick="var t=document.getElementById('an'),h=t.value.split(/[\s,]+/).filter(Boolean);'<?= h($v) ?>'.split(',').forEach(function(n){if(h.indexOf(n)<0)h.push(n)});t.value=h.join('\n')"><?= h($l) ?></button><?php endforeach; ?>
      <button class="btn btn-xs" type="button" onclick="document.getElementById('an').value=''">Clear</button></div>
    <small>Applies to IMAP, POP3 and sending. <?= h(brand_app()) ?> itself is reachable from the internet, so allowing <?= h(brand_app()) ?> (this server) lets the password work from anywhere through it.</small></div>
  <label class="small" style="display:block;margin-top:12px"><input type="checkbox" name="kick" value="1"> Also disconnect open sessions now</label>
  <div class="actions"><button class="btn p" type="submit">Save access</button></div>
</form>

<?php elseif ($tab === 'limit'):
    $pdo = apd_db();
    $rows = $pdo->prepare("SELECT * FROM throttle WHERE kind = 'outbound' AND account IN (?, ?, '@.') ORDER BY priority DESC"); $rows->execute([$u, '@' . $d]); $rows = $rows->fetchAll();
    $own = null; foreach ($rows as $r) if ($r['account'] === $u) $own = $r;
    $eff = function (string $k) use ($rows) { foreach ($rows as $r) if ((int)$r[$k] >= 0) return [(int)$r[$k], $r['account']]; return [0, '@.']; };
    $use = $pdo->prepare("SELECT tr.cur_msgs, tr.init_time, tr.period FROM throttle_tracking tr WHERE tr.account = ? AND tr.init_time + tr.period > UNIX_TIMESTAMP() ORDER BY tr.cur_msgs DESC LIMIT 1"); $use->execute([$u]); $use = $use->fetch();
    $src = fn($a) => $a === $u ? 'this mailbox' : ($a === '@.' ? 'server default' : 'domain ' . ltrim($a, '@'));
    [$em, $ea] = $eff('max_msgs'); [$er, $era] = $eff('max_rcpts');
?>
<div class="grid g-2e">
  <div class="card"><h3>Effective limit</h3><dl class="kv">
    <dt>Messages</dt><dd><b><?= $em ?: 'unlimited' ?></b> per <?= (int)($own['period'] ?? 3600) === 86400 ? 'day' : 'hour' ?> <span class="muted">(<?= h($src($ea)) ?>)</span></dd>
    <dt>Recipients / message</dt><dd><b><?= $er ?: 'unlimited' ?></b> <span class="muted">(<?= h($src($era)) ?>)</span></dd>
    <dt>Sent this window</dt><dd><?= $use ? '<b>' . (int)$use['cur_msgs'] . '</b>, resets ' . h(date('H:i', (int)$use['init_time'] + (int)$use['period'])) : 'nothing yet' ?></dd></dl></div>
  <form class="card" method="post"><?= csrf_field() ?><input type="hidden" name="u" value="<?= h($u) ?>"><input type="hidden" name="action" value="limit-save"><input type="hidden" name="tab" value="limit">
    <h3>Limit for this mailbox only</h3>
    <div class="fgrid">
      <div class="field"><label for="mm">Max messages</label><input id="mm" type="number" min="0" name="max_msgs" value="<?= $own && (int)$own['max_msgs'] >= 0 ? (int)$own['max_msgs'] : '' ?>" placeholder="inherit"></div>
      <div class="field"><label for="mp">Per</label><select id="mp" name="period"><option value="3600">hour</option><option value="86400" <?= $own && (int)$own['period'] === 86400 ? 'selected' : '' ?>>day</option></select></div>
      <div class="field"><label for="mr">Max recipients</label><input id="mr" type="number" min="0" name="max_rcpts" value="<?= $own && (int)$own['max_rcpts'] >= 0 ? (int)$own['max_rcpts'] : '' ?>" placeholder="inherit"></div>
      <div class="field"><label for="ms">Max size (MB)</label><input id="ms" type="number" min="0" name="msg_size_mb" value="<?= $own && (int)$own['msg_size'] > 0 ? (int)round($own['msg_size'] / 1048576) : '' ?>" placeholder="inherit"></div>
    </div>
    <p class="note">Empty = inherit from the domain or server. 0 = unlimited (e.g. newsletters).</p>
    <div class="actions"><button class="btn p" type="submit">Save limit</button><?php if ($own): ?><button class="btn d" type="submit" name="action" value="limit-del">Remove own limit</button><?php endif; ?></div>
  </form>
</div>

<?php elseif ($tab === 'signins'):
    $days = in_array((int)($_GET['days'] ?? 7), [1, 7, 30, 90], true) ? (int)($_GET['days'] ?? 7) : 7;
    $by = ep_db()->prepare("SELECT ip, proto, SUM(ok=1) ok, SUM(ok=0) bad, MIN(ts) first, MAX(ts) last, MAX(loc) loc FROM lg WHERE user = ? AND ts > ? GROUP BY ip, proto ORDER BY last DESC");
    $by->execute([$u, time() - $days * 86400]); $by = $by->fetchAll();
    $tl = ep_db()->prepare("SELECT ts, ip, proto, ok, loc FROM lg WHERE user = ? AND ts > ? ORDER BY ts DESC LIMIT 150"); $tl->execute([$u, time() - $days * 86400]); $tl = $tl->fetchAll();
    $who = tool_exec(['who', $u]);
?>
<div class="toolbar"><div class="seg"><?php foreach ([1 => '24 h', 7 => '7 days', 30 => '30 days', 90 => '90 days'] as $k => $l): ?><a class="<?= $days === $k ? 'on' : '' ?>" href="<?= h($back('signins') . '&days=' . $k) ?>"><?= $l ?></a><?php endforeach; ?></div><span class="note">From the login index (IMAP, POP3, filters, sending).</span><span class="grow"></span><a class="btn" href="<?= h($back('signins') . '&days=' . $days . '&export=csv') ?>">Export CSV</a></div>
<div class="grid g-2">
  <div class="card flush"><h3 style="padding:14px 16px 0">By network</h3><div class="tablewrap"><table class="t"><thead><tr><th>IP</th><th>Where</th><th>Service</th><th>OK</th><th>Failed</th><th>Last</th></tr></thead><tbody>
    <?php foreach ($by as $r): ?><tr><td class="mono"><?= h($r['ip']) ?></td><td class="small"><?= h($r['loc'] ?: '—') ?></td><td><?= pill(strtoupper($r['proto']), 'n') ?></td><td class="num"><?= (int)$r['ok'] ?></td>
      <td class="num"><?= (int)$r['bad'] ? '<b style="color:var(--danger)">' . (int)$r['bad'] . '</b>' : '0' ?></td><td class="num small nowrap"><?= h(ago2((int)$r['last'])) ?></td></tr><?php endforeach; ?>
    <?php if (!$by): ?><tr><td colspan="6" class="empty">No sign-ins in this period.</td></tr><?php endif; ?></tbody></table></div></div>
  <div class="card"><h3>Connected now</h3>
    <?php $ses = $who['sessions'] ?? []; if ($ses): ?><div class="list"><?php foreach ($ses as $s): ?><div class="row"><span class="sev ok"></span><div><b class="mono"><?= h($s['ip']) ?></b> <?= pill(strtoupper($s['service']), 'n') ?><div class="note"><?= h($s['loc'] ?? '') ?></div></div></div><?php endforeach; ?></div>
      <form method="post" class="actions"><?= csrf_field() ?><input type="hidden" name="u" value="<?= h($u) ?>"><input type="hidden" name="tab" value="signins"><button class="btn d" type="submit" name="action" value="kick" data-confirm="Disconnect every open session of <?= h($u) ?>? Devices with the right password reconnect by themselves.">Disconnect all</button></form>
    <?php else: ?><div class="empty">No open sessions.</div><?php endif; ?></div>
</div>
<details class="card"><summary><b>Timeline</b> <span class="muted">· last <?= count($tl) ?> events</span></summary><div class="tablewrap"><table class="t"><thead><tr><th>Time</th><th>Result</th><th>Service</th><th>IP</th><th>Where</th></tr></thead><tbody>
  <?php foreach ($tl as $e): ?><tr><td class="num small nowrap"><?= h(date('d M H:i:s', (int)$e['ts'])) ?></td><td><?= (int)$e['ok'] ? pill('OK', 'ok') : pill('Failed', 'b') ?></td><td><?= h($e['proto']) ?></td><td class="mono"><?= h($e['ip']) ?></td><td class="small"><?= h($e['loc']) ?></td></tr><?php endforeach; ?>
</tbody></table></div></details>

<?php elseif ($tab === 'devices'):
    $dv = ep_db()->prepare("SELECT ip, proto, COUNT(*) n, MIN(ts) first, MAX(ts) last, MAX(loc) loc FROM lg WHERE user = ? AND ok = 1 AND ts > UNIX_TIMESTAMP() - 30*86400 GROUP BY ip, proto ORDER BY last DESC");
    $dv->execute([$u]); $dv = $dv->fetchAll();
    $who = tool_exec(['who', $u]);
    $live = []; foreach ($who['sessions'] ?? [] as $s) $live[$s['ip'] . '|' . strtolower($s['service'])] = true;
    $kind = function (array $r): array {
        $ip = $r['ip']; $loc = (string)$r['loc'];
        if ($ip === '127.0.0.1' || $ip === '::1') return [brand_app(), brand_app() . ' in a browser or the Windows app'];
        if (stripos($loc, 'Microsoft') === 0) return ['Outlook (Microsoft cloud)', 'New Outlook or Outlook app; real location hidden'];
        if (ip_in_nets($ip, OFFICE_NETS)) return ['Office network', $r['proto'] === 'smtp' ? 'A PC or phone in the office sending mail' : 'A PC or phone in the office'];
        if (stripos($loc, 'Jazz') !== false || stripos($loc, 'Telenor') !== false || stripos($loc, 'Zong') !== false || stripos($loc, 'Ufone') !== false || stripos($loc, 'mobile') !== false) return ['Mobile data', 'A phone on mobile data'];
        return ['Other network', $r['proto'] === 'smtp' ? 'An app sending mail' : 'A mail app (phone, Outlook, Thunderbird)'];
    };
    $nlive = count($live);
?>
<div class="grid g-kpi">
  <a class="card kpi" href="<?= h($back('devices')) ?>#devices" title="Jump to the device list"><div class="l">Networks, 30 days</div><div class="v"><?= count(array_unique(array_column($dv, 'ip'))) ?></div><div class="s">places this mailbox signed in from</div></a>
  <a class="card kpi" href="<?= h($back('signins')) ?>" title="Open sessions on the Sign-ins tab"><div class="l"><span class="dot <?= $nlive ? '' : 'n' ?>"></span>Connected now</div><div class="v"><?= $nlive ?></div><div class="s">open IMAP / POP3 sessions</div></a>
  <a class="card kpi" href="<?= h($back('signins') . '&days=30') ?>" title="Every sign-in, last 30 days"><div class="l">Sign-ins, 30 days</div><div class="v"><?= number_format(array_sum(array_column($dv, 'n'))) ?></div><div class="s">successful</div></a>
</div>
<div class="grid g-2">
  <div class="card flush" id="devices"><h3 style="padding:14px 18px 0">Devices and networks <span class="grow"></span><span class="note">successful sign-ins, last 30 days</span></h3>
    <div class="tablewrap"><table class="t"><thead><tr><th>What</th><th>Network</th><th>Service</th><th>Sign-ins</th><th>First seen</th><th>Last seen</th></tr></thead><tbody>
    <?php foreach ($dv as $r): [$k1, $k2] = $kind($r); $on = isset($live[$r['ip'] . '|' . $r['proto']]); ?>
      <tr><td><b><?= h($k1) ?></b><?= $on ? ' ' . pill('connected', 'ok') : '' ?><div class="note"><?= h($k2) ?></div></td>
        <td><span class="mono"><?= h($r['ip']) ?></span><div class="note"><?= h($r['loc'] ?: '—') ?></div></td>
        <td><?= pill(strtoupper($r['proto']), 'n') ?></td><td class="num"><?= number_format((int)$r['n']) ?></td>
        <td class="small nowrap"><?= h(date('d M', (int)$r['first'])) ?></td><td class="small nowrap"><?= h(ago2((int)$r['last'])) ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$dv): ?><tr><td colspan="6" class="empty">No successful sign-ins in 30 days.</td></tr><?php endif; ?>
    </tbody></table></div>
    <p class="note" style="padding:0 18px 14px">The mail server does not record app or phone names, so devices are shown by network. One phone moving between Wi-Fi and mobile data shows as two networks.</p>
  </div>
  <?php $aps = []; try { $aps = db()->prepare('SELECT id, name, created FROM app_passwords WHERE username = ? ORDER BY id'); $aps->execute([$u]); $aps = $aps->fetchAll(); } catch (PDOException $e) { $aps = []; } ?>
  <div class="card"><h3>App passwords<span class="grow"></span><span class="note"><?= count($aps) ?></span></h3>
    <p class="note">Separate passwords the user made in <?= h(brand_app()) ?> (Settings → App passwords) for phones and mail apps. Removing one stops only that app.</p>
    <?php if ($aps): ?><table class="t"><tbody><?php foreach ($aps as $a): ?>
      <tr><td><b><?= h($a['name']) ?></b><div class="note">made <?= h(date('d M Y', strtotime($a['created']))) ?></div></td>
        <td class="actions-cell"><form method="post"><?= csrf_field() ?><input type="hidden" name="u" value="<?= h($u) ?>"><input type="hidden" name="tab" value="devices"><input type="hidden" name="action" value="apppw-del"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
          <button class="btn btn-xs btn-danger-ghost" type="submit" data-confirm="Remove the app password &quot;<?= h($a['name']) ?>&quot; of <?= h($u) ?>?">Remove</button></form></td></tr>
    <?php endforeach; ?></tbody></table><?php else: ?><div class="empty">None.</div><?php endif; ?>
  </div>
  <form class="card danger-zone" method="post" id="signout"><?= csrf_field() ?><input type="hidden" name="u" value="<?= h($u) ?>"><input type="hidden" name="tab" value="devices"><input type="hidden" name="action" value="signout-all">
    <h3>Sign out everywhere</h3>
    <p class="note">Ends every open session: mail apps (IMAP / POP3) and <?= h(brand_app()) ?>. Apps that have the password saved sign straight back in, so to really lock someone out, set a new password at the same time.</p>
    <?php if (!$dir): ?><div class="field"><label for="sp">New password (optional)</label><div style="display:flex;gap:6px"><input id="sp" name="password" type="password" minlength="<?= pw_policy()['pw_min_length'] ?>" autocomplete="new-password" placeholder="leave empty to keep the password"><button class="btn" type="button" data-genpw="sp">Generate</button></div>
      <small>With a new password, every device stops working until the user enters it, and all app passwords are removed.</small></div><?php endif; ?>
    <div class="actions"><button class="btn dfill" type="submit" data-confirm="Sign <?= h($u) ?> out of every device and <?= h(brand_app()) ?> now?" data-confirm-label="Sign out everywhere">Sign out everywhere</button></div>
  </form>
  <?php if (is_global_admin() && ($dir || ep_setting('ldap_on') === '1')): ?>
  <form class="card mt-3" method="post"><?= csrf_field() ?><input type="hidden" name="u" value="<?= h($u) ?>"><input type="hidden" name="tab" value="devices"><input type="hidden" name="action" value="auth-source">
    <h3>Password source</h3>
    <?php if ($dir): ?>
    <p class="note">This mailbox signs in with the person's directory password (LDAP / Active Directory). To give it a local password instead, set one here.</p>
    <div class="field"><label for="lp">Local password</label><input id="lp" name="password" type="password" minlength="<?= pw_policy()['pw_min_length'] ?>" autocomplete="new-password" required></div>
    <div class="actions"><button class="btn" type="submit">Use a local password</button></div>
    <?php else: ?>
    <p class="note">Let this mailbox sign in with the person's directory password. Its local password is removed; app passwords keep working.</p>
    <input type="hidden" name="to_dir" value="1">
    <div class="actions"><button class="btn" type="submit" data-confirm="Switch <?= h($u) ?> to the directory password? The local password stops working now.">Use the directory password</button></div>
    <?php endif; ?>
  </form>
  <?php endif; ?>
</div>

<?php elseif ($tab === 'maillog'):
    $days = in_array((int)($_GET['days'] ?? 7), [1, 3, 7, 14, 30, 90], true) ? (int)($_GET['days'] ?? 7) : 7;
    $dir = in_array($_GET['dir'] ?? 'both', ['both', 'sent', 'received'], true) ? ($_GET['dir'] ?? 'both') : 'both';
    $noauto = !empty($_GET['noauto']);
    $r = mail_search($u, $days, 2000);
    $rows = mail_filter(scope_messages($r['messages']), $u, $dir, 'any', $noauto, '');
?>
<form class="toolbar" method="get"><input type="hidden" name="u" value="<?= h($u) ?>"><input type="hidden" name="tab" value="maillog">
  <select name="days" aria-label="Period"><?php foreach ([1, 3, 7, 14, 30, 90] as $k): ?><option value="<?= $k ?>" <?= $days === $k ? 'selected' : '' ?>>Last <?= $k === 1 ? '24 hours' : "$k days" ?></option><?php endforeach; ?></select>
  <select name="dir" aria-label="Direction"><?php foreach (['both' => 'Sent + received', 'sent' => 'Sent', 'received' => 'Received'] as $k => $l): ?><option value="<?= $k ?>" <?= $dir === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
  <label class="small"><input type="checkbox" name="noauto" value="1" <?= $noauto ? 'checked' : '' ?>> Hide bounces &amp; auto-replies</label>
  <button class="btn" type="submit">Apply</button><span class="grow"></span>
  <span class="note"><?= count($rows) ?> messages · <?= (int)$r['ms'] ?> ms</span>
  <a class="btn" href="maillog.php?<?= h(http_build_query(['q' => $u, 'days' => $days, 'dir' => $dir, 'noauto' => $noauto ? 1 : null])) ?>">Open in Mail Log</a>
</form>
<div class="card flush"><?= render_mail_table(array_slice($rows, 0, 200)) ?></div>
<?php if (count($rows) > 200): ?><p class="note">Newest 200 shown. Open in Mail Log for paging and CSV export.</p><?php endif; ?>

<?php elseif ($tab === 'forwarding'):
    $sv = tool_exec(['sieve-audit']);
    $scripts = array_values(array_filter($sv['scripts'] ?? [], fn($s) => $s['user'] === $u));
    $fw = db()->prepare('SELECT id, forwarding, active FROM forwardings WHERE address = ? AND forwarding <> address AND is_list = 0 AND is_maillist = 0'); $fw->execute([$u]); $fw = $fw->fetchAll();
    $local = array_map('strtolower', db()->query('SELECT domain FROM domain')->fetchAll(PDO::FETCH_COLUMN));
    $ext = fn($a) => !in_array(strtolower(substr(strrchr($a, '@') ?: '', 1)), $local, true);
?>
<div class="grid g-2e">
  <div class="card"><h3>Filter scripts (<?= h(brand_app()) ?> rules, auto-replies)</h3>
    <?php if ($scripts): ?><table class="t"><thead><tr><th>Script</th><th>Redirects</th><th>Changed</th></tr></thead><tbody>
      <?php foreach ($scripts as $s): ?><tr><td><b><?= h($s['script']) ?></b> <?= $s['active'] ? pill('active', 'ok') : pill('inactive', 'n') ?><?= $s['vacation'] ? ' ' . pill('auto-reply', 'i') : '' ?></td>
        <td class="small"><?php foreach ($s['redirects'] as $r): ?><div><?= h($r['to']) ?> <?= $ext($r['to']) ? pill('outside', 'b') : pill('internal', 'n') ?> <?= $r['copy'] ? 'copies' : '<b>moves</b>' ?></div><?php endforeach; ?><?= $s['redirects'] ? '' : '<span class="muted">none</span>' ?></td>
        <td class="small nowrap"><?= h(date('d M Y', (int)$s['mtime'])) ?></td></tr><?php endforeach; ?>
    </tbody></table>
    <form method="post" class="actions"><?= csrf_field() ?><input type="hidden" name="u" value="<?= h($u) ?>"><input type="hidden" name="tab" value="forwarding"><button class="btn d" type="submit" name="action" value="sieve-off" data-confirm="Deactivate all filter rules of <?= h($u) ?>? Rules are kept for review.">Deactivate filters</button></form>
    <?php else: ?><div class="empty">No filter scripts.</div><?php endif; ?></div>
  <div class="card"><h3>Server-side forwarding</h3>
    <?php if ($fw): ?><table class="t"><tbody><?php foreach ($fw as $f): ?><tr><td class="mono"><?= h($f['forwarding']) ?> <?= $ext($f['forwarding']) ? pill('outside', 'b') : '' ?></td>
      <td><form method="post"><?= csrf_field() ?><input type="hidden" name="u" value="<?= h($u) ?>"><input type="hidden" name="tab" value="forwarding"><input type="hidden" name="id" value="<?= (int)$f['id'] ?>"><button class="btn btn-xs d" type="submit" name="action" value="fwd-del" data-confirm="Remove this forward?">Remove</button></form></td></tr><?php endforeach; ?></tbody></table>
    <?php else: ?><div class="empty">No forwarding.</div><?php endif; ?></div>
</div>

<?php else:
    $au = ep_db()->prepare("SELECT ts, admin, ip, page, action, result, message FROM audit_log WHERE target = ? OR details LIKE ? ORDER BY id DESC LIMIT 200");
    $au->execute([$u, '%' . addcslashes($u, '%_') . '%']); $au = $au->fetchAll();
?>
<div class="card flush"><div class="tablewrap"><table class="t"><thead><tr><th>When</th><th>Who</th><th>From</th><th>What</th><th>Result</th></tr></thead><tbody>
  <?php foreach ($au as $a): ?><tr><td class="num small nowrap"><?= h(date('d M Y H:i', strtotime($a['ts']))) ?></td><td class="small"><?= h($a['admin']) ?></td><td class="mono"><?= h($a['ip']) ?></td>
    <td class="small"><b><?= h(trim($a['page'] . ' · ' . $a['action'], ' ·')) ?></b></td><td class="small"><?= pill($a['result'] ?: 'done', $a['result'] === 'ok' ? 'ok' : ($a['result'] === 'failed' || $a['result'] === 'danger' ? 'b' : 'n')) ?> <?= h($a['message']) ?></td></tr><?php endforeach; ?>
  <?php if (!$au): ?><tr><td colspan="5" class="empty">No changes recorded for this mailbox.</td></tr><?php endif; ?>
</tbody></table></div></div>
<?php endif; ?>
<?php layout_end();
