<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/** Domain page: everything for one domain. Tabs: mailboxes, lists, limits, access, dns, activity. */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/signature-lib.php';
require_once __DIR__ . '/mailbox-delete-lib.php';
require_auth();

$d = strtolower(trim((string)($_GET['d'] ?? $_POST['d'] ?? '')));
$dom = $d !== '' ? get_domain($d) : null;
if (!$dom) { flash('danger', 'Unknown domain.'); header('Location: domains.php'); exit; }
$GLOBALS['P2_DOMAIN'] = $d;
require_domain($d);
$GLOBAL = is_global_admin();
$tab = in_array($_GET['tab'] ?? 'mailboxes', $GLOBAL ? ['mailboxes', 'lists', 'routing', 'limits', 'access', 'dns', 'activity'] : ['mailboxes', 'lists', 'dns', 'activity'], true) ? ($_GET['tab'] ?? 'mailboxes') : 'mailboxes';
$self = fn(array $x = []) => 'domain.php?' . http_build_query(array_merge(['d' => $d, 'tab' => $tab], $x));

// ─── actions ────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = $_POST['action'] ?? '';
    // domain-wide security settings and sending limits are for server admins only
    if (in_array($act, ['policy-save', 'policy-apply', 'limit-save', 'limit-del', 'alias-add', 'alias-del', 'catchall-save', 'bcc-save', 'ubcc-add', 'ubcc-del'], true) || ($act === 'bulk' && in_array($_POST['op'] ?? '', ['unlock', 'limit'], true))) require_global();
    if ($act === 'create') {
        $local = strtolower(trim((string)($_POST['local_part'] ?? '')));
        $email = $local . '@' . $d;
        $pass = (string)($_POST['password'] ?? '');
        $quota = max(0, (int)($_POST['quota_mb'] ?? DEFAULT_QUOTA_MB));
        $prof = profile_from_post($_POST);
        $err = create_mailbox_full($email, $pass, $prof['name'] !== '' ? $prof['name'] : trim((string)($_POST['name'] ?? '')), $d, $quota);
        if ($err !== '') flash('danger', "Not created ($email): $err.");
        else {
            $extra = implode('', array_map('trim', $prof)) !== '' ? ' ' . profile_apply($email, $d, $prof, sig_template($d) !== null && !empty($_POST['write_sig'])) : '';
            flash('success', "Created $email with the domain's access policy and the standard folders filter." . $extra);
            header('Location: mailbox.php?u=' . urlencode($email)); exit;
        }
    } elseif ($act === 'policy-save' || $act === 'policy-apply') {
        $bad = null;
        $nets = normalize_nets((string)($_POST['allow_nets'] ?? ''), $bad);
        if ($nets === null) { flash('danger', 'Not a valid IP or range: ' . $bad); header('Location: ' . $self()); exit; }
        $svc = [];
        foreach (P2_SERVICES as $k => $_) $svc[$k] = (int)!empty($_POST['svc'][$k]);
        ep_setting_set('policy:' . $d, json_encode(['svc' => $svc, 'nets' => $nets]));
        if ($act === 'policy-apply') {
            $set = []; $vals = [];
            foreach (P2_SERVICES as $k => $s) foreach ($s[2] as $c) { $set[] = "`$c` = ?"; $vals[] = $svc[$k]; }
            $set[] = 'allow_nets = ?'; $vals[] = $nets !== '' ? $nets : null; $vals[] = $d;
            $st = db()->prepare('UPDATE mailbox SET ' . implode(', ', $set) . ', modified = NOW() WHERE domain = ? AND active = 1');
            $st->execute($vals);
            flash('success', 'Policy saved and applied to ' . $st->rowCount() . " active mailboxes in $d.");
        } else {
            flash('success', "Policy saved. New mailboxes in $d will get it.");
        }
    } elseif ($act === 'bulk') {
        $op = (string)($_POST['op'] ?? '');
        $sel = array_values(array_filter(array_map(fn($x) => strtolower(trim((string)$x)), (array)($_POST['sel'] ?? [])), fn($x) => str_ends_with($x, '@' . $d) && valid_email($x)));
        if (!$sel) { flash('danger', 'Select at least one mailbox.'); header('Location: ' . $self()); exit; }
        if ($op !== 'export' && ($prot = array_values(array_filter($sel, fn($x) => !can_change_mailbox($x))))) {
            $sel = array_values(array_diff($sel, $prot));
            audit('access-denied', implode(',', $prot), ['op' => $op], 'failed', 'Super-admin mailbox left out of bulk action');
            if (!$sel) { flash('danger', implode(', ', $prot) . ' belongs to a super admin. Only a super admin can change it.'); header('Location: ' . $self()); exit; }
        }
        $in = implode(',', array_fill(0, count($sel), '?'));
        $n = 0;
        switch ($op) {
            case 'enable': case 'disable':
                $st = db()->prepare("UPDATE mailbox SET active = ?, modified = NOW() WHERE domain = ? AND username IN ($in)");
                $st->execute(array_merge([$op === 'enable' ? 1 : 0, $d], $sel)); $n = $st->rowCount();
                if ($op === 'disable') foreach ($sel as $u) tool_exec(['kick', $u]);
                flash('success', ($op === 'enable' ? 'Enabled ' : 'Disabled ') . "$n mailbox(es)."); break;
            case 'lock': case 'unlock':
                foreach ($sel as $u) {
                    if ($op === 'unlock') { $nets = null; }
                    else {
                        $cur = db()->prepare('SELECT allow_nets FROM mailbox WHERE username = ?'); $cur->execute([$u]);
                        $have = array_filter(preg_split('/[\s,]+/', (string)$cur->fetchColumn()));
                        $nets = implode(',', array_unique(array_merge($have, OFFICE_NETS)));
                    }
                    $n += db()->prepare('UPDATE mailbox SET allow_nets = ?, modified = NOW() WHERE username = ? AND domain = ?')->execute([$nets, $u, $d]) ? 1 : 0;
                }
                flash('success', ($op === 'lock' ? 'Locked to the office network: ' : 'Removed the IP lock from ') . "$n mailbox(es)."); break;
            case 'limit':
                $lim = max(0, (int)($_POST['limit'] ?? 0));
                $pdo = apd_db();
                foreach ($sel as $u) {
                    $pdo->prepare("INSERT INTO throttle (account, kind, priority, period, msg_size, max_msgs, max_quota, max_rcpts) VALUES (?, 'outbound', 100, 3600, -1, ?, -1, -1)
                                   ON DUPLICATE KEY UPDATE period = 3600, max_msgs = VALUES(max_msgs)")->execute([$u, $lim]); $n++;
                }
                flash('success', "Sending limit $lim/hour set on $n mailbox(es)."); break;
            case 'quota':
                $q = max(0, (int)($_POST['quota'] ?? 0));
                $st = db()->prepare("UPDATE mailbox SET quota = ?, modified = NOW() WHERE domain = ? AND username IN ($in)");
                $st->execute(array_merge([$q, $d], $sel));
                flash('success', 'Storage quota ' . ($q ? "$q MB" : 'removed (no limit)') . ' on ' . $st->rowCount() . ' mailbox(es).'); break;
            case 'password':
                $out = [];
                $names = db()->prepare("SELECT username, name FROM mailbox WHERE domain = ? AND auth_source = '' AND username IN ($in)");   // I-01: not directory mailboxes $names->execute(array_merge([$d], $sel));
                foreach ($names->fetchAll() as $mb) {
                    $pw = gen_password();
                    db()->prepare('UPDATE mailbox SET password = ?, passwordlastchange = NOW(), modified = NOW() WHERE username = ? AND domain = ?')->execute([hash_password($pw), $mb['username'], $d]);
                    tool_exec(['kick', $mb['username']]); tool_exec(['zmail-signout', $mb['username']]);
                    $out[] = [$mb['username'], $mb['name'], $pw];
                }
                audit('bulk-password', $d, ['mailboxes' => array_column($out, 0)], 'ok', 'New passwords set for ' . count($out) . ' mailbox(es); sessions ended');
                flash('success', 'New passwords set for ' . count($out) . ' mailbox(es) and their sessions ended. The passwords were in the CSV file you downloaded; they are not stored anywhere.');
                csv_out("new-passwords-$d-" . date('Ymd-His') . '.csv', ['mailbox', 'name', 'new_password'], $out);
            case 'export':
                audit('export-csv', $d, ['selected' => count($sel)], 'ok', 'Selected mailboxes exported');
                $rows = array_filter(mailboxes_of($d), fn($m) => in_array(strtolower($m['username']), $sel, true));
                csv_out("mailboxes-$d-selected-" . date('Ymd') . '.csv', ['mailbox', 'name', 'status', 'storage_mb', 'quota_mb', 'last_sign_in', 'last_location'],
                    array_map(fn($m) => [$m['username'], $m['name'], mb_state($m)[0], round($m['bytes'] / 1048576), (int)$m['quota'], $m['last_login'] ? date('Y-m-d H:i', (int)$m['last_login']) : '', $m['lastip']['loc'] ?? ''], $rows));
            case 'delete':
                $ok = []; $bad = [];
                foreach ($sel as $u) { $r = delete_mailbox_full($u); if ($r['ok']) $ok[] = $u; else $bad[] = $r['message']; }
                flash($bad ? 'danger' : 'success', ($ok ? 'Deleted ' . count($ok) . ' mailbox(es): ' . implode(', ', $ok) . '. Their mail is kept ' . DELETE_KEEP_DAYS . ' days, then removed.' : '')
                    . ($bad ? ' Problems: ' . implode(' | ', $bad) : ''));
                break;
            default:
                flash('danger', 'Unknown bulk action.');
        }
    } elseif ($act === 'alias-add') {   // M-06: another domain name delivering into this domain
        $ad = strtolower(trim((string)($_POST['alias_domain'] ?? '')));
        if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $ad)) flash('danger', 'Not a domain name.');
        elseif (get_domain($ad) || db()->query('SELECT 1 FROM alias_domain WHERE alias_domain = ' . db()->quote($ad))->fetchColumn()) flash('danger', "$ad is already used on this server.");
        else {
            db()->prepare('INSERT INTO alias_domain (alias_domain, target_domain, created, modified, active) VALUES (?, ?, NOW(), NOW(), 1)')->execute([$ad, $d]);
            audit('alias-domain-add', $d, ['alias' => $ad], 'ok', "Alias domain $ad → $d");
            flash('success', "Mail to anything@$ad now goes to the same mailbox at $d. Point the MX record of $ad to " . SITE_HOST . '.');
        }
    } elseif ($act === 'alias-del') {
        $ad = (string)($_POST['alias_domain'] ?? '');
        db()->prepare('DELETE FROM alias_domain WHERE alias_domain = ? AND target_domain = ?')->execute([$ad, $d]);
        audit('alias-domain-del', $d, ['alias' => $ad], 'ok', "Alias domain $ad removed");
        flash('success', "$ad no longer receives mail.");
    } elseif ($act === 'catchall-save') {   // mail to addresses that do not exist
        $to = strtolower(trim((string)($_POST['catchall'] ?? '')));
        if ($to !== '' && !filter_var($to, FILTER_VALIDATE_EMAIL)) { flash('danger', 'Not an email address.'); header('Location: ' . $self()); exit; }
        db()->prepare('DELETE FROM forwardings WHERE address = ? AND domain = ?')->execute([$d, $d]);
        if ($to !== '') db()->prepare('INSERT INTO forwardings (address, forwarding, domain, dest_domain, is_forwarding, active) VALUES (?, ?, ?, ?, 0, 1)')
                           ->execute([$d, $to, $d, substr((string)strrchr($to, '@'), 1)]);
        audit('catchall', $d, ['to' => $to], 'ok', $to !== '' ? "Catch-all for $d → $to" : "Catch-all for $d off");
        flash('success', $to !== '' ? "Mail to addresses that do not exist in $d now goes to $to." : 'Catch-all off: mail to unknown addresses is refused.');
    } elseif ($act === 'bcc-save') {   // copies of all mail in or out of the domain (journal)
        foreach (['recipient_bcc_domain' => 'bcc_in', 'sender_bcc_domain' => 'bcc_out'] as $t => $f) {
            $to = strtolower(trim((string)($_POST[$f] ?? '')));
            if ($to !== '' && !filter_var($to, FILTER_VALIDATE_EMAIL)) { flash('danger', "Not an email address: $to"); header('Location: ' . $self()); exit; }
            db()->prepare("DELETE FROM `$t` WHERE domain = ?")->execute([$d]);
            if ($to !== '') db()->prepare("INSERT INTO `$t` (domain, bcc_address, created, modified, active) VALUES (?, ?, NOW(), NOW(), 1)")->execute([$d, $to]);
        }
        audit('bcc-domain', $d, ['in' => $_POST['bcc_in'] ?? '', 'out' => $_POST['bcc_out'] ?? ''], 'ok', 'Domain copies (BCC) saved');
        flash('success', 'Saved.');
    } elseif ($act === 'ubcc-add' || $act === 'ubcc-del') {
        $u = strtolower(trim((string)($_POST['mailbox'] ?? ''))); $dir = ($_POST['dir'] ?? '') === 'out' ? 'sender_bcc_user' : 'recipient_bcc_user';
        $to = strtolower(trim((string)($_POST['to'] ?? '')));
        if (!str_ends_with($u, '@' . $d) || !get_mailbox($u)) flash('danger', 'Choose a mailbox of this domain.');
        elseif ($act === 'ubcc-del') {
            db()->prepare("DELETE FROM `$dir` WHERE username = ?")->execute([$u]);
            audit('bcc-user-del', $u, ['dir' => $dir], 'ok', 'Mailbox copy (BCC) removed');
            flash('success', 'Removed.');
        } elseif (!filter_var($to, FILTER_VALIDATE_EMAIL)) flash('danger', 'Not an email address.');
        else {
            db()->prepare("DELETE FROM `$dir` WHERE username = ?")->execute([$u]);
            db()->prepare("INSERT INTO `$dir` (username, bcc_address, domain, created, modified, active) VALUES (?, ?, ?, NOW(), NOW(), 1)")->execute([$u, $to, $d]);
            audit('bcc-user', $u, ['dir' => $dir, 'to' => $to], 'ok', 'Copy of ' . ($dir === 'sender_bcc_user' ? 'sent' : 'received') . " mail → $to");
            flash('success', 'Saved.');
        }
    } elseif ($act === 'limit-save' || $act === 'limit-del') {
        $pdo = apd_db(); $acct = '@' . $d;
        if ($act === 'limit-del') {
            $id = $pdo->prepare("SELECT id FROM throttle WHERE account = ? AND kind = 'outbound'"); $id->execute([$acct]); $id = $id->fetchColumn();
            if ($id) { $pdo->prepare('DELETE FROM throttle_tracking WHERE tid = ?')->execute([$id]); $pdo->prepare('DELETE FROM throttle WHERE id = ?')->execute([$id]); }
            flash('success', "Removed the domain limit; $d uses the server default.");
        } else {
            $v = fn($k) => ($x = trim((string)($_POST[$k] ?? ''))) === '' ? -1 : max(0, (int)$x);
            $period = in_array((int)($_POST['period'] ?? 3600), [3600, 86400], true) ? (int)$_POST['period'] : 3600;
            $size = $v('msg_size_mb'); $size = $size > 0 ? $size * 1048576 : $size;
            $pdo->prepare("INSERT INTO throttle (account, kind, priority, period, msg_size, max_msgs, max_quota, max_rcpts) VALUES (?, 'outbound', 60, ?, ?, ?, -1, ?)
                           ON DUPLICATE KEY UPDATE period = VALUES(period), msg_size = VALUES(msg_size), max_msgs = VALUES(max_msgs), max_rcpts = VALUES(max_rcpts)")
                ->execute([$acct, $period, $size, $v('max_msgs'), $v('max_rcpts')]);
            flash('success', "Domain sending limit saved for $d.");
        }
    }
    header('Location: ' . $self()); exit;
}

// ─── data ───────────────────────────────────────────────────────────
$all = mailboxes_of($d);
$n_active = count(array_filter($all, fn($m) => (int)$m['active']));
$bytes = array_sum(array_map(fn($m) => (int)$m['bytes'], $all));
$signed = count(array_filter($all, fn($m) => (int)$m['active'] && time() - (int)$m['last_login'] < 86400));
$never = count(array_filter($all, fn($m) => (int)$m['active'] && !(int)$m['last_login']));
$lists = db()->prepare('SELECT COUNT(*) FROM maillists WHERE domain = ?'); $lists->execute([$d]); $lists = (int)$lists->fetchColumn();
$aliases = db()->prepare('SELECT COUNT(*) FROM alias WHERE domain = ?'); $aliases->execute([$d]); $aliases = (int)$aliases->fetchColumn();
$tr = apd_db()->prepare("SELECT * FROM throttle WHERE kind = 'outbound' AND account IN ('@.', ?) ORDER BY priority DESC"); $tr->execute(['@' . $d]);
$thr = $tr->fetchAll(); $dlim = null; $glim = null;
foreach ($thr as $t) { if ($t['account'] === '@.') $glim = $t; else $dlim = $t; }
$eff = fn($k) => ($dlim && (int)$dlim[$k] >= 0) ? (int)$dlim[$k] : (int)($glim[$k] ?? 0);

// CSV export of the mailbox list
if (($_GET['export'] ?? '') === 'csv') {
    audit('export-csv', $d, ['tab' => 'mailboxes'], 'ok', 'Mailbox list exported');
    csv_out("mailboxes-$d-" . date('Ymd') . '.csv', ['mailbox', 'name', 'status', 'storage_mb', 'quota_mb', 'last_sign_in', 'last_ip', 'last_location', 'imap', 'pop3', 'send', 'filters', 'ip_lock'],
        array_map(fn($m) => [$m['username'], $m['name'], mb_state($m)[0], round($m['bytes'] / 1048576), (int)$m['quota'], $m['last_login'] ? date('Y-m-d H:i', (int)$m['last_login']) : '',
                             $m['lastip']['ip'] ?? '', $m['lastip']['loc'] ?? '', (int)svc_state($m, 'imap'), (int)svc_state($m, 'pop3'), (int)svc_state($m, 'smtp'), (int)svc_state($m, 'filter'), $m['allow_nets'] ?: ''], $all));
}

$tabs = ['mailboxes' => ['Mailboxes', count($all)], 'lists' => ['Aliases & lists', $lists + $aliases], 'routing' => ['Routing', ''], 'limits' => ['Sending limits', ''],
         'access' => ['Access policy', ''], 'dns' => ['DNS & deliverability', ''], 'activity' => ['Activity', '']];
if (!$GLOBAL) unset($tabs['routing'], $tabs['limits'], $tabs['access']);
layout_start($d, 'domain:' . $d, [
    'crumbs' => [['Domains', 'domains.php'], [$d, null]],
    'sub' => $dom['description'] ?: null,
    'actions' => '<a class="btn" href="' . h($self(['tab' => 'mailboxes', 'export' => 'csv'])) . '">Export CSV</a><a class="btn" href="import.php?d=' . urlencode($d) . '">Import CSV</a><a class="btn p" href="#new" onclick="document.getElementById(\'newmb\').classList.add(\'open\');return false">+ New mailbox</a>',
]);
?>
<div class="grid g-kpi">
  <a class="card kpi" href="<?= h($self(['tab' => 'mailboxes', 'f' => 'active'])) ?>" title="Show active mailboxes"><div class="l">Active mailboxes</div><div class="v"><?= $n_active ?></div><div class="s"><?= count($all) - $n_active ?> disabled</div></a>
  <a class="card kpi" href="<?= h($self(['tab' => 'mailboxes', 'sort' => 'size'])) ?>" title="Mailboxes, largest first"><div class="l">Storage used</div><div class="v"><?= fmt_size($bytes) ?></div><div class="s">across all mailboxes</div></a>
  <a class="card kpi" href="<?= h($self(['tab' => 'mailboxes', 'sort' => 'last'])) ?>" title="Mailboxes, most recent sign-in first"><div class="l">Signed in, 24 h</div><div class="v"><?= $signed ?></div><div class="s"><?= $never ?> never signed in</div></a>
  <a class="card kpi" href="<?= h($GLOBAL ? $self(['tab' => 'limits']) : $self(['tab' => 'mailboxes'])) ?>" title="Sending limits"><div class="l">Sending limit</div><div class="v"><?= $eff('max_msgs') ?: '∞' ?><small> / <?= $eff('period') === 86400 ? 'day' : 'hour' ?></small></div><div class="s"><?= $dlim ? 'domain limit' : 'server default' ?></div></a>
</div>

<div class="tabs" role="tablist">
  <?php foreach ($tabs as $k => $t): ?><a class="tab<?= $tab === $k ? ' on' : '' ?>" href="<?= h('domain.php?' . http_build_query(['d' => $d, 'tab' => $k])) ?>"><?= h($t[0]) ?><?= $t[1] !== '' ? ' <span class="cnt">' . (int)$t[1] . '</span>' : '' ?></a><?php endforeach; ?>
</div>

<?php if ($tab === 'mailboxes'):
    $q = trim((string)($_GET['q'] ?? ''));
    $f = in_array($_GET['f'] ?? 'all', ['all', 'active', 'idle', 'disabled', 'locked'], true) ? ($_GET['f'] ?? 'all') : 'all';
    $sort = in_array($_GET['sort'] ?? 'name', ['name', 'size', 'last'], true) ? ($_GET['sort'] ?? 'name') : 'name';
    $counts = ['all' => count($all), 'active' => 0, 'idle' => 0, 'disabled' => 0, 'locked' => 0];
    foreach ($all as $m) { $s = mb_state($m)[0]; if ($s === 'Active') $counts['active']++; if (in_array($s, ['Idle 30+ days', 'Never signed in'], true)) $counts['idle']++; if ($s === 'Disabled') $counts['disabled']++; if ($m['allow_nets']) $counts['locked']++; }
    $rows = array_values(array_filter($all, function ($m) use ($q, $f) {
        $s = mb_state($m)[0];
        if ($f === 'active' && $s !== 'Active') return false;
        if ($f === 'idle' && !in_array($s, ['Idle 30+ days', 'Never signed in'], true)) return false;
        if ($f === 'disabled' && $s !== 'Disabled') return false;
        if ($f === 'locked' && !$m['allow_nets']) return false;
        return $q === '' || str_contains(strtolower($m['username'] . ' ' . $m['name'] . ' ' . ($m['lastip']['loc'] ?? '') . ' ' . ($m['lastip']['ip'] ?? '')), strtolower($q));
    }));
    usort($rows, fn($a, $b) => match ($sort) { 'size' => $b['bytes'] <=> $a['bytes'], 'last' => (int)$b['last_login'] <=> (int)$a['last_login'], default => strcmp($a['username'], $b['username']) });
    $per = 50; $pages = max(1, (int)ceil(count($rows) / $per)); $page = min($pages, max(1, (int)($_GET['page'] ?? 1)));
    $shown = array_slice($rows, ($page - 1) * $per, $per);
    $u = fn(array $x) => h('domain.php?' . http_build_query(array_merge(['d' => $d, 'tab' => 'mailboxes', 'q' => $q ?: null, 'f' => $f, 'sort' => $sort], $x)));
?>
<form class="toolbar" method="get">
  <input type="hidden" name="d" value="<?= h($d) ?>"><input type="hidden" name="tab" value="mailboxes"><input type="hidden" name="f" value="<?= h($f) ?>"><input type="hidden" name="sort" value="<?= h($sort) ?>">
  <input type="search" name="q" value="<?= h($q) ?>" placeholder="Search name, address, IP or location…" style="min-width:270px" aria-label="Search mailboxes">
  <div class="seg" role="group" aria-label="Filter">
    <?php foreach (['all' => 'All', 'active' => 'Active', 'idle' => 'Idle / never', 'disabled' => 'Disabled', 'locked' => 'IP locked'] as $k => $l): ?>
      <a class="<?= $f === $k ? 'on' : '' ?>" href="<?= $u(['f' => $k, 'page' => null]) ?>"><?= $l ?> <span class="muted"><?= $counts[$k] ?></span></a>
    <?php endforeach; ?>
  </div>
  <span class="grow"></span>
  <span class="note">Sort:</span>
  <div class="seg"><?php foreach (['name' => 'Name', 'size' => 'Size', 'last' => 'Last sign-in'] as $k => $l): ?><a class="<?= $sort === $k ? 'on' : '' ?>" href="<?= $u(['sort' => $k, 'page' => null]) ?>"><?= $l ?></a><?php endforeach; ?></div>
</form>
<form method="post" id="bulkf"><?= csrf_field() ?><input type="hidden" name="d" value="<?= h($d) ?>"><input type="hidden" name="action" value="bulk">
<div class="selbar" id="bbar" hidden><b><span id="bn">0</span> selected</b>
  <button class="btn" type="submit" name="op" value="enable">Enable</button>
  <button class="btn" type="submit" name="op" value="disable" data-confirm="Disable the selected mailboxes? They stop signing in and receiving mail; open sessions are disconnected.">Disable</button>
  <button class="btn" type="submit" name="op" value="lock" data-confirm="Allow the selected mailboxes to sign in only from the office network (plus any networks they already allow)? Phones on mobile data and New Outlook will stop working for them.">Lock to office</button>
  <?php if ($GLOBAL): ?><button class="btn" type="submit" name="op" value="unlock">Remove IP lock</button>
  <span class="note">Limit</span><input type="number" min="0" name="limit" value="50" aria-label="Messages per hour"><button class="btn" type="submit" name="op" value="limit">Set /hour</button><?php endif; ?>
  <span class="note">Quota</span><input type="number" min="0" name="quota" value="2048" aria-label="Quota in MB"><button class="btn" type="submit" name="op" value="quota" data-confirm="Set this storage quota (MB) on the selected mailboxes? 0 means no limit.">Set MB</button>
  <button class="btn" type="submit" name="op" value="password" data-confirm="Give every selected mailbox a new random password and sign it out everywhere? A CSV with the new passwords downloads once; it is not stored." data-confirm-label="Reset passwords" data-danger="1">New passwords</button>
  <button class="btn" type="submit" name="op" value="export">Export</button>
  <button class="btn d" type="submit" name="op" value="delete" data-confirm="Delete the selected mailboxes? Each one stops receiving mail immediately, is signed out everywhere and removed from groups and shared mailboxes. Their mail is kept <?= DELETE_KEEP_DAYS ?> days for recovery, then removed. Type DELETE to confirm." data-confirm-type="DELETE" data-confirm-label="Delete mailboxes" data-danger="1">Delete</button>
</div>
<div class="card flush"><div class="tablewrap"><table class="t mbt">
  <thead><tr><th><input type="checkbox" id="ball" aria-label="Select all on this page"></th><th>Mailbox</th><th>Status</th><th>Storage</th><th>Last sign-in</th><th>From</th><th>Services</th></tr></thead><tbody>
  <?php foreach ($shown as $m): $st = mb_state($m); $li = $m['lastip']; ?>
  <tr class="click" data-href="mailbox.php?u=<?= urlencode($m['username']) ?>">
    <td><input type="checkbox" name="sel[]" value="<?= h($m['username']) ?>" class="bc" aria-label="Select <?= h($m['username']) ?>"></td>
    <td><a href="mailbox.php?u=<?= urlencode($m['username']) ?>"><b><?= h(strstr($m['username'], '@', true)) ?></b></a><span class="muted">@<?= h($d) ?></span><div class="note"><?= h($m['name'] ?: '—') ?></div></td>
    <td><?= pill($st[0], $st[1]) ?><?= $m['allow_nets'] ? ' ' . pill('IP locked', 'i') : '' ?></td>
    <td><?= quota_bar((int)$m['bytes'], (int)$m['quota']) ?></td>
    <td class="num nowrap"><?= h(ago2((int)$m['last_login'])) ?></td>
    <td class="small" style="max-width:260px"><?= $li ? pill(strtoupper($li['proto']), 'n') . ' ' . h($li['loc'] ?: $li['ip']) : '<span class="muted">—</span>' ?></td>
    <td><?= svc_badges($m) ?></td>
  </tr>
  <?php endforeach; ?>
  <?php if (!$shown): ?><tr><td colspan="7" class="empty">No mailboxes match.</td></tr><?php endif; ?>
  </tbody></table></div></div>
</form>
<script>
(function(){var all=document.getElementById('ball'),bar=document.getElementById('bbar'),n=document.getElementById('bn');
function upd(){var c=document.querySelectorAll('.bc:checked').length;n.textContent=c;bar.hidden=!c;}
if(all)all.addEventListener('change',function(){document.querySelectorAll('.bc').forEach(function(x){x.checked=all.checked;});upd();});
document.querySelectorAll('.bc').forEach(function(x){x.addEventListener('change',upd);});})();
</script>
<?php if ($pages > 1): ?><div class="pager"><?php if ($page > 1): ?><a class="btn btn-xs" href="<?= $u(['page' => $page - 1]) ?>">← Previous</a><?php endif; ?>Page <?= $page ?> of <?= $pages ?> · <?= count($rows) ?> mailboxes<?php if ($page < $pages): ?><a class="btn btn-xs" href="<?= $u(['page' => $page + 1]) ?>">Next →</a><?php endif; ?></div><?php endif; ?>

<?php elseif ($tab === 'lists'):
    $ml = db()->prepare('SELECT address, name, active, accesspolicy FROM maillists WHERE domain = ? ORDER BY address'); $ml->execute([$d]); $ml = $ml->fetchAll();
    $al = db()->prepare('SELECT a.address, a.name, a.active, (SELECT COUNT(*) FROM forwardings f WHERE f.address = a.address AND f.is_list = 1) members FROM alias a WHERE a.domain = ? ORDER BY a.address'); $al->execute([$d]); $al = $al->fetchAll();
?>
<div class="grid g-2e">
  <?php if (FEATURE_MAILLISTS): ?>
  <div class="card"><h3>Mailing lists<span class="grow"></span><a href="aliases.php?domain=<?= urlencode($d) ?>">Manage lists</a></h3>
    <?php if ($ml): ?><table class="t"><thead><tr><th>Address</th><th>Who can post</th><th>Status</th></tr></thead><tbody>
      <?php foreach ($ml as $l): ?><tr><td><a href="aliases.php?action=edit&amp;address=<?= urlencode($l['address']) ?>"><b><?= h($l['address']) ?></b></a><div class="note"><?= h($l['name']) ?></div></td>
        <td><?= h(['public' => 'Anyone', 'membersonly' => 'Members', 'domain' => 'Domain'][$l['accesspolicy']] ?? $l['accesspolicy']) ?></td><td><?= (int)$l['active'] ? pill('Active', 'ok') : pill('Off', 'b') ?></td></tr><?php endforeach; ?>
    </tbody></table><?php else: ?><div class="empty">No mailing lists in <?= h($d) ?>.</div><?php endif; ?></div>
  <?php endif; ?>
  <div class="card"><h3>Aliases (group addresses)<span class="grow"></span><a href="forwards.php?domain=<?= urlencode($d) ?>">Manage aliases</a></h3>
    <?php if ($al): ?><table class="t"><thead><tr><th>Address</th><th>Members</th><th>Status</th></tr></thead><tbody>
      <?php foreach ($al as $a): ?><tr><td><b><?= h($a['address']) ?></b><div class="note"><?= h($a['name']) ?></div></td><td class="num"><?= (int)$a['members'] ?></td><td><?= (int)$a['active'] ? pill('Active', 'ok') : pill('Off', 'b') ?></td></tr><?php endforeach; ?>
    </tbody></table><?php else: ?><div class="empty">No aliases in <?= h($d) ?>.</div><?php endif; ?></div>
</div>

<?php elseif ($tab === 'routing'):
    $q1 = fn(string $sql, array $a) => (function () use ($sql, $a) { $st = db()->prepare($sql); $st->execute($a); return $st; })();
    $ads = $q1('SELECT alias_domain, created FROM alias_domain WHERE target_domain = ? ORDER BY alias_domain', [$d])->fetchAll();
    $ca = (string)$q1('SELECT forwarding FROM forwardings WHERE address = ? AND domain = ? LIMIT 1', [$d, $d])->fetchColumn();
    $bin = (string)$q1('SELECT bcc_address FROM recipient_bcc_domain WHERE domain = ? LIMIT 1', [$d])->fetchColumn();
    $bout = (string)$q1('SELECT bcc_address FROM sender_bcc_domain WHERE domain = ? LIMIT 1', [$d])->fetchColumn();
    $ub = $q1("SELECT username, bcc_address, 'in' dir FROM recipient_bcc_user WHERE domain = ? UNION ALL SELECT username, bcc_address, 'out' FROM sender_bcc_user WHERE domain = ? ORDER BY username", [$d, $d])->fetchAll();
?>
<div class="grid g-2e">
  <div class="card"><h3>Alias domains</h3>
    <p class="note">Other domain names that deliver into <?= h($d) ?>: mail to <span class="mono">name@alias</span> arrives in <span class="mono">name@<?= h($d) ?></span>.</p>
    <?php if ($ads): ?><table class="t"><tbody><?php foreach ($ads as $a): ?><tr><td class="mono"><b><?= h($a['alias_domain']) ?></b></td><td class="small">since <?= h(date('d M Y', strtotime($a['created']))) ?></td>
      <td class="actions-cell"><form method="post"><?= csrf_field() ?><input type="hidden" name="d" value="<?= h($d) ?>"><input type="hidden" name="action" value="alias-del"><input type="hidden" name="alias_domain" value="<?= h($a['alias_domain']) ?>">
      <button class="btn btn-xs btn-danger-ghost" type="submit" data-confirm="Stop receiving mail for <?= h($a['alias_domain']) ?>?">Remove</button></form></td></tr><?php endforeach; ?></tbody></table><?php endif; ?>
    <form method="post" class="mt-2" style="display:flex;gap:6px"><?= csrf_field() ?><input type="hidden" name="d" value="<?= h($d) ?>"><input type="hidden" name="action" value="alias-add">
      <input name="alias_domain" placeholder="other-name.com" required aria-label="Alias domain" style="flex:1"><button class="btn p" type="submit">Add</button></form>
    <small class="note">Then point its MX record to <span class="mono"><?= h(SITE_HOST) ?></span>.</small></div>
  <form class="card" method="post"><?= csrf_field() ?><input type="hidden" name="d" value="<?= h($d) ?>"><input type="hidden" name="action" value="catchall-save">
    <h3>Catch-all<span class="grow"></span><?= $ca !== '' ? pill('on', 'w') : pill('off', 'n') ?></h3>
    <div class="field"><label for="ca">Mail to addresses that do not exist goes to</label><input id="ca" name="catchall" type="email" value="<?= h($ca) ?>" placeholder="empty = refuse it (recommended)"></div>
    <small class="note">A catch-all also collects spam sent to made-up addresses. Prefer aliases for the addresses you use.</small>
    <div class="actions"><button class="btn p" type="submit">Save</button></div></form>
  <form class="card" method="post"><?= csrf_field() ?><input type="hidden" name="d" value="<?= h($d) ?>"><input type="hidden" name="action" value="bcc-save">
    <h3>Copies of all mail (journal)</h3>
    <div class="field"><label for="bi">Copy every message received by <?= h($d) ?> to</label><input id="bi" name="bcc_in" type="email" value="<?= h($bin) ?>" placeholder="off"></div>
    <div class="field mt-2"><label for="bo">Copy every message sent from <?= h($d) ?> to</label><input id="bo" name="bcc_out" type="email" value="<?= h($bout) ?>" placeholder="off"></div>
    <small class="note">For archiving or compliance. Users are not told; check your privacy rules first.</small>
    <div class="actions"><button class="btn p" type="submit">Save</button></div></form>
  <div class="card"><h3>Copies for one mailbox</h3>
    <?php if ($ub): ?><table class="t"><thead><tr><th>Mailbox</th><th>Mail</th><th>Copy to</th><th></th></tr></thead><tbody><?php foreach ($ub as $b): ?>
      <tr><td class="mono small"><?= h($b['username']) ?></td><td class="small"><?= $b['dir'] === 'in' ? 'received' : 'sent' ?></td><td class="mono small"><?= h($b['bcc_address']) ?></td>
      <td class="actions-cell"><form method="post"><?= csrf_field() ?><input type="hidden" name="d" value="<?= h($d) ?>"><input type="hidden" name="action" value="ubcc-del"><input type="hidden" name="mailbox" value="<?= h($b['username']) ?>"><input type="hidden" name="dir" value="<?= h($b['dir']) ?>">
      <button class="btn btn-xs btn-danger-ghost" type="submit">Remove</button></form></td></tr><?php endforeach; ?></tbody></table><?php endif; ?>
    <form method="post" class="mt-2"><?= csrf_field() ?><input type="hidden" name="d" value="<?= h($d) ?>"><input type="hidden" name="action" value="ubcc-add">
      <div class="grid g-2e"><div class="field"><label for="um">Mailbox</label><select id="um" name="mailbox"><?php foreach ($all as $m): ?><option><?= h($m['username']) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="ud">Mail</label><select id="ud" name="dir"><option value="in">received</option><option value="out">sent</option></select></div></div>
      <div class="field mt-2"><label for="ut">Copy to</label><input id="ut" name="to" type="email" required placeholder="manager@<?= h($d) ?>"></div>
      <div class="actions"><button class="btn" type="submit">Add copy</button></div></form></div>
</div>

<?php elseif ($tab === 'limits'):
    $ov = apd_db()->prepare("SELECT * FROM throttle WHERE kind = 'outbound' AND account LIKE ? ORDER BY account"); $ov->execute(['%@' . $d]); $ov = $ov->fetchAll();
    $use = apd_db()->prepare("SELECT tr.account, tr.cur_msgs, tr.init_time, tr.period, t.max_msgs, t.account rule FROM throttle_tracking tr JOIN throttle t ON t.id = tr.tid
                              WHERE tr.account LIKE ? AND tr.init_time + tr.period > UNIX_TIMESTAMP() ORDER BY tr.cur_msgs DESC LIMIT 20");
    $use->execute(['%@' . $d]); $use = $use->fetchAll();
    $val = fn($k) => $dlim && (int)$dlim[$k] >= 0 ? (int)$dlim[$k] : '';
?>
<div class="grid g-2e">
  <form class="card" method="post"><?= csrf_field() ?><input type="hidden" name="d" value="<?= h($d) ?>"><input type="hidden" name="action" value="limit-save">
    <h3>Limit for every mailbox in <?= h($d) ?></h3>
    <div class="fgrid">
      <div class="field"><label for="lm">Max messages</label><input id="lm" type="number" min="0" name="max_msgs" value="<?= h((string)$val('max_msgs')) ?>" placeholder="default <?= (int)($glim['max_msgs'] ?? 0) ?>"></div>
      <div class="field"><label for="lp">Per</label><select id="lp" name="period"><option value="3600">hour</option><option value="86400" <?= $dlim && (int)$dlim['period'] === 86400 ? 'selected' : '' ?>>day</option></select></div>
      <div class="field"><label for="lr">Max recipients / message</label><input id="lr" type="number" min="0" name="max_rcpts" value="<?= h((string)$val('max_rcpts')) ?>" placeholder="default <?= (int)($glim['max_rcpts'] ?? 0) ?>"></div>
      <div class="field"><label for="ls">Max size (MB)</label><input id="ls" type="number" min="0" name="msg_size_mb" value="<?= $dlim && (int)$dlim['msg_size'] > 0 ? (int)round($dlim['msg_size'] / 1048576) : '' ?>" placeholder="default <?= (int)round(($glim['msg_size'] ?? 0) / 1048576) ?>"></div>
    </div>
    <p class="note">Empty = server default. 0 = unlimited. A mailbox's own limit (set on its page) beats this.</p>
    <div class="actions"><button class="btn p" type="submit">Save domain limit</button>
      <?php if ($dlim): ?><button class="btn d" type="submit" name="action" value="limit-del" data-confirm="Remove the domain limit? Mailboxes fall back to the server default.">Remove</button><?php endif; ?></div>
  </form>
  <div class="card"><h3>Mailbox limits in this domain</h3>
    <?php if ($ov): ?><table class="t"><thead><tr><th>Mailbox</th><th>Messages</th><th>Recipients</th></tr></thead><tbody>
      <?php foreach ($ov as $o): ?><tr><td><a href="mailbox.php?u=<?= urlencode($o['account']) ?>&amp;tab=limit"><?= h($o['account']) ?></a></td><td class="num"><?= (int)$o['max_msgs'] < 0 ? 'default' : ((int)$o['max_msgs'] ?: 'unlimited') ?> / <?= (int)$o['period'] === 86400 ? 'day' : 'h' ?></td><td class="num"><?= (int)$o['max_rcpts'] < 0 ? 'default' : ((int)$o['max_rcpts'] ?: 'unlimited') ?></td></tr><?php endforeach; ?>
    </tbody></table><?php else: ?><div class="empty">No mailbox has its own limit.</div><?php endif; ?>
    <h3 style="margin-top:16px">Sending right now</h3>
    <?php if ($use): ?><table class="t"><thead><tr><th>Sender</th><th>Sent</th><th>Limit</th><th>Resets</th></tr></thead><tbody>
      <?php foreach ($use as $x): ?><tr><td><?= h($x['account']) ?></td><td class="num"><b><?= (int)$x['cur_msgs'] ?></b></td><td class="num"><?= (int)$x['max_msgs'] ?: '∞' ?></td><td class="num"><?= h(date('H:i', (int)$x['init_time'] + (int)$x['period'])) ?></td></tr><?php endforeach; ?>
    </tbody></table><?php else: ?><div class="empty">Nobody in <?= h($d) ?> has sent in the current window.</div><?php endif; ?>
  </div>
</div>

<?php elseif ($tab === 'access'): $pol = domain_policy($d); ?>
<form class="card" method="post"><?= csrf_field() ?><input type="hidden" name="d" value="<?= h($d) ?>">
  <h3>Default access for mailboxes in <?= h($d) ?></h3>
  <p class="note">Used for every new mailbox created here. "Save and apply to all" also updates the <?= $n_active ?> active mailboxes now; individual exceptions can then be set on each mailbox's page.</p>
  <div class="checks">
    <?php foreach (P2_SERVICES as $k => $s): ?><label><input type="checkbox" name="svc[<?= $k ?>]" value="1" <?= !empty($pol['svc'][$k] ?? 1) ? 'checked' : '' ?>><span><b><?= h($s[0]) ?></b><small><?= h($s[1]) ?></small></span></label><?php endforeach; ?>
  </div>
  <div class="field" style="margin-top:14px"><label for="nets">Allowed sign-in networks</label>
    <textarea id="nets" name="allow_nets" rows="3" placeholder="Empty = anywhere. One IP or range per line, e.g. 192.168.0.0/16"><?= h(str_replace(',', "\n", $pol['nets'])) ?></textarea>
    <small>New Outlook and Outlook mobile connect from Microsoft's cloud (40.96.0.0/13, 40.104.0.0/15, 52.96.0.0/14); webmail connects from this server (127.0.0.1).</small></div>
  <div class="actions"><button class="btn p" type="submit" name="action" value="policy-save">Save for new mailboxes</button>
    <button class="btn d" type="submit" name="action" value="policy-apply" data-confirm="Apply these services and sign-in networks to all <?= $n_active ?> active mailboxes in <?= h($d) ?>? Devices outside the allowed networks will stop signing in." data-confirm-type="<?= h($d) ?>">Save and apply to all</button></div>
</form>

<?php elseif ($tab === 'dns'):
    $dnsm = metric('dns'); $rows = dns_assess($d, ($dnsm['v'] ?? [])[$d] ?? null);
    $cnt = array_count_values(array_column($rows, 3));
    $fixes = array_filter($rows, fn($r) => $r[5] !== '');
?>
<div class="grid g-kpi">
  <a class="card kpi" href="<?= h($self(['tab' => 'dns'])) ?>#dnschecks" title="Jump to the checks"><div class="l"><span class="dot"></span>Good</div><div class="v"><?= (int)($cnt['ok'] ?? 0) ?></div><div class="s">of <?= count($rows) ?> checks</div></a>
  <a class="card kpi" href="<?= h($self(['tab' => 'dns'])) ?>#dnschecks" title="Jump to the checks"><div class="l"><span class="dot w"></span>To improve</div><div class="v"><?= (int)($cnt['w'] ?? 0) ?></div><div class="s">works, but weaker than it should be</div></a>
  <a class="card kpi" href="<?= h($self(['tab' => 'dns'])) ?>#dnschecks" title="Jump to the checks"><div class="l"><span class="dot b"></span>Problems</div><div class="v"><?= (int)($cnt['b'] ?? 0) ?></div><div class="s">fix first</div></a>
  <a class="card kpi" href="<?= h($self(['tab' => 'dns'])) ?>#dnschecks" title="Jump to the checks"><div class="l"><span class="dot n"></span>Not set</div><div class="v"><?= (int)($cnt['n'] ?? 0) ?></div><div class="s">optional extras</div></a>
</div>
<div class="card flush" id="dnschecks"><div class="tablewrap"><table class="t">
  <thead><tr><th>Check</th><th>Published now</th><th>Result</th><th>What it means</th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?><tr><td class="nowrap"><b><?= h($r[1]) ?></b></td><td class="mono wrapany small" style="max-width:360px"><?= $r[2] !== '' ? h($r[2]) : '<span class="muted">not published</span>' ?></td>
    <td><?= pill(['ok' => 'OK', 'w' => 'Improve', 'b' => 'Problem', 'n' => 'Not set'][$r[3]], $r[3]) ?></td><td class="small"><?= h($r[4]) ?></td></tr><?php endforeach; ?>
  </tbody></table></div></div>
<?php if ($fixes): ?>
<div class="card"><h3>Suggested DNS records for <?= h($d) ?><span class="grow"></span><span class="note">copy into the zone; nothing here changes DNS by itself</span></h3>
  <?php foreach ($fixes as $r): ?><div class="small" style="margin:10px 0 4px"><?= pill($r[1], $r[3]) ?></div><pre class="mono" style="margin:0;white-space:pre-wrap;background:var(--surface-2);color:var(--text);border:1px solid var(--border);border-radius:6px;padding:8px 10px;user-select:all"><?= h($r[5]) ?></pre><?php endforeach; ?>
  <p class="note mt-2">After a change, the check above updates within 6 hours (or open this tab after the next DNS check).</p></div>
<?php endif; ?>
<p class="note">Checked <?= h(ago2((int)($dnsm['ts'] ?? 0))) ?> from the mail server, every 6 hours.</p>

<?php else:
    $like = '%@' . $d;
    $au = ep_db()->prepare("SELECT ts, admin, ip, page, action, target, result, message FROM audit_log WHERE target LIKE ? OR target = ? ORDER BY id DESC LIMIT 100");
    $au->execute([$like, $d]); $au = $au->fetchAll();
    $ev = ep_db()->prepare("SELECT ts, severity, title FROM events WHERE title LIKE ? ORDER BY id DESC LIMIT 50"); $ev->execute(['%' . $d . '%']); $ev = $ev->fetchAll();
?>
<?= p2_chart('storage', 'Storage, whole domain', ['d' => $d, 'default' => '30d', 'height' => 200, 'ranges' => ['30d' => '30 days', '90d' => '90 days', '365d' => '1 year']]) ?>
<div class="grid g-2e">
  <div class="card flush"><h3 style="padding:14px 16px 0">Changes in this domain</h3><div class="tablewrap"><table class="t"><thead><tr><th>When</th><th>Who</th><th>What</th><th>Target</th></tr></thead><tbody>
    <?php foreach ($au as $a): ?><tr><td class="num nowrap small"><?= h(date('d M H:i', strtotime($a['ts']))) ?></td><td class="small"><?= h($a['admin']) ?></td><td class="small"><b><?= h(trim($a['page'] . ' · ' . $a['action'], ' ·')) ?></b><div class="note"><?= h($a['message']) ?></div></td><td class="small wrapany"><?= h($a['target']) ?></td></tr><?php endforeach; ?>
    <?php if (!$au): ?><tr><td colspan="4" class="empty">No changes recorded.</td></tr><?php endif; ?>
  </tbody></table></div></div>
  <div class="card"><h3>Alerts mentioning <?= h($d) ?></h3><div class="list">
    <?php foreach ($ev as $e): ?><div class="row"><span class="sev <?= $e['severity'] === 'high' ? 'b' : ($e['severity'] === 'medium' ? 'w' : 'i') ?>"></span><div><b class="small"><?= h($e['title']) ?></b><div class="note"><?= h(date('d M H:i', (int)$e['ts'])) ?></div></div></div><?php endforeach; ?>
    <?php if (!$ev): ?><div class="empty">No alerts.</div><?php endif; ?></div></div>
</div>
<?php endif; ?>

<div class="modal" id="newmb"><div class="modal-backdrop" onclick="this.parentNode.classList.remove('open')"></div>
  <form class="modal-content" id="newmb-form" method="post" style="max-width:720px;max-height:92vh;overflow:auto"><?= csrf_field() ?><input type="hidden" name="d" value="<?= h($d) ?>"><input type="hidden" name="action" value="create">
    <h2>New mailbox in <?= h($d) ?></h2>
    <div class="fgrid">
      <div class="field"><label for="nl">Address</label><div style="display:flex;align-items:center;gap:4px"><input id="nl" name="local_part" required pattern="[a-z0-9]([a-z0-9._\-]*[a-z0-9])?" placeholder="first.last"><span class="muted">@<?= h($d) ?></span></div></div>
      <div class="field"><label for="np">Password</label><div style="display:flex;gap:6px"><input id="np" name="password" type="password" minlength="<?= pw_policy()['pw_min_length'] ?>" required autocomplete="new-password"><button class="btn" type="button" data-genpw="np">Generate</button></div><small><?= h(pw_policy_text()) ?></small></div>
      <div class="field"><label for="nq">Quota (MB)</label><input id="nq" name="quota_mb" type="number" min="0" value="<?= (int)DEFAULT_QUOTA_MB ?>"><small>0 = no limit</small></div>
    </div>
    <h3 style="margin:14px 0 6px">Staff details</h3>
    <div class="fgrid"><?= profile_fields_html([], 'nmb') ?></div>
    <p class="note">Full name is also the display name people see on emails. Office number is the company number unless you type a direct line.</p>
    <?php if ($sigt = sig_template($d)): ?>
    <label class="small" style="display:block;margin:10px 0 6px"><input type="checkbox" name="write_sig" value="1" checked> Create the <?= h(brand_app()) ?> email signature from these details (the user can change it later in <?= h(brand_app()) ?> › Settings › Signatures)</label>
    <?= sig_preview_html($sigt, 'name@' . $d, '#newmb-form') ?>
    <?php endif; ?>
    <p class="note">Gets this domain's access policy and the standard folders filter (partners, Internal).</p>
    <div class="form-actions"><button class="btn" type="button" onclick="this.closest('.modal').classList.remove('open')">Cancel</button><button class="btn p" type="submit">Create mailbox</button></div>
  </form></div>
<?php layout_end();
