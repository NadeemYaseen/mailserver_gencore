<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Lockdown — one click for a compromised mailbox:
 * new random password, stop sending/filters, remove forwards, turn off Sieve rules,
 * delete its queued outgoing mail, disconnect every device. Receiving keeps working.
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/ext-lib.php';
require_auth();

$user = strtolower(trim((string)($_GET['user'] ?? $_POST['user'] ?? '')));
$mb = valid_email($user) ? get_mailbox($user) : null;
if ($mb && !can_change_mailbox($user)) deny_super_mailbox($user, 'mailbox.php?u=' . urlencode($user));

function random_password(int $len = 16): string {
    $alpha = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
    $p = '';
    for ($i = 0; $i < $len; $i++) $p .= $alpha[random_int(0, strlen($alpha) - 1)];
    return $p;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $mb) {
    verify_csrf();
    $opt = fn($k) => !empty($_POST[$k]);
    $done = []; $warn = [];
    $pdo = db();

    // 1. password + services (one UPDATE)
    $newpw = random_password();
    $set = ['password = ?', 'passwordlastchange = NOW()', 'modified = NOW()'];
    $vals = [hash_password($newpw)];
    if ($opt('no_send'))    { foreach (['enablesmtp', 'enablesmtpsecured'] as $c) { $set[] = "`$c` = 0"; } $done[] = 'Sending (SMTP) turned off'; }
    if ($opt('no_filters')) { foreach (['enablemanagesieve', 'enablemanagesievesecured', 'enablesieve', 'enablesievesecured', 'enablesievetls'] as $c) { $set[] = "`$c` = 0"; } $done[] = 'Mail filters turned off (user cannot add rules)'; }
    if ($opt('no_read'))    { foreach (['enableimap', 'enableimapsecured', 'enableimaptls', 'enablepop3', 'enablepop3secured', 'enablepop3tls'] as $c) { $set[] = "`$c` = 0"; } $done[] = 'IMAP/POP3 turned off'; }
    $vals[] = $user;
    $pdo->prepare('UPDATE mailbox SET ' . implode(', ', $set) . ' WHERE username = ?')->execute($vals);
    array_unshift($done, 'Password changed to a new random password');

    // 2. server-side forwards (not the self-delivery row, not list membership)
    if ($opt('rm_forwards')) {
        $st = $pdo->prepare('SELECT forwarding FROM forwardings WHERE address = ? AND forwarding <> address AND is_list = 0 AND is_maillist = 0');
        $st->execute([$user]);
        $fw = $st->fetchAll(PDO::FETCH_COLUMN);
        if ($fw) {
            $pdo->prepare('DELETE FROM forwardings WHERE address = ? AND forwarding <> address AND is_list = 0 AND is_maillist = 0')->execute([$user]);
            $done[] = 'Removed forwarding to: ' . implode(', ', $fw);
        } else {
            $done[] = 'No server-side forwarding existed';
        }
    }
    // 3. Sieve rules off (scripts kept for evidence)
    if ($opt('sieve_off')) {
        $r = tool_exec(['sieve-off', $user]);
        if (!empty($r['ok'])) { $done[] = $r['message']; } else { $warn[] = 'Sieve: ' . ($r['error'] ?? 'failed'); }
    }
    // 4. queued outgoing mail from this sender
    if ($opt('purge_queue')) {
        $r = tool_exec(['purge-queue', $user]);
        if (!empty($r['ok'])) { $done[] = $r['message']; } else { $warn[] = 'Queue: ' . ($r['error'] ?? 'failed'); }
    }
    // 5. disconnect devices (after the password change so they cannot log back in)
    $r = tool_exec(['kick', $user]);
    if (!empty($r['ok'])) { $done[] = 'Devices disconnected: ' . $r['message']; } else { $warn[] = 'Disconnect: ' . ($r['error'] ?? 'failed'); }

    audit('lockdown', $user, ['done' => $done, 'warnings' => $warn], $warn ? 'warning' : 'ok', 'Account locked down');
    alert_event('lockdown', 'high', "Mailbox locked down: $user (by " . current_user() . ')', implode("\n", array_merge($done, $warn)), 'lockdown:' . $user . ':' . time());
    $_SESSION['lockdown_result'] = ['user' => $user, 'pw' => $newpw, 'done' => $done, 'warn' => $warn];
    header('Location: lockdown.php?user=' . urlencode($user) . '&done=1');
    exit;
}

layout_start('Lockdown' . ($mb ? ': ' . $user : ''), 'lastlogin');
ext_styles();

if (!$mb): ?>
<div class="card"><p>Open a mailbox from <a href="lastlogin.php">Last Login</a> or <a href="access.php">Access Control</a>, then use “Lock down”.</p></div>
<?php layout_end(); exit; endif;

$res = (isset($_GET['done']) && ($_SESSION['lockdown_result']['user'] ?? '') === $user) ? $_SESSION['lockdown_result'] : null;
unset($_SESSION['lockdown_result']);

if ($res): ?>
<div class="card">
    <h2 class="card-title">✅ <?= h($user) ?> is locked down</h2>
    <p><strong>New password</strong> (shown once — give it to the user in person or by phone, not by email):</p>
    <p class="x-mono" style="font-size:20px;padding:10px;background:rgba(127,127,127,.1);border-radius:8px;display:inline-block"><?= h($res['pw']) ?></p>
    <ul><?php foreach ($res['done'] as $d): ?><li><?= h($d) ?></li><?php endforeach; ?></ul>
    <?php if ($res['warn']): ?><div class="alert alert-warning"><?= h(implode(' · ', $res['warn'])) ?></div><?php endif; ?>
    <p class="x-hint">Receiving mail still works. When the user's devices are clean and have the new password, turn sending and filters back on in
       <a href="access.php?user=<?= urlencode($user) ?>">Access Control</a>. Check <a href="activity.php?user=<?= urlencode($user) ?>">Login Activity</a>
       and <a href="maillog.php?q=<?= urlencode($user) ?>&days=3">Mail Log</a> for what the attacker did.</p>
</div>
<?php else: ?>
<form method="post" class="card">
    <?= csrf_field() ?><input type="hidden" name="user" value="<?= h($user) ?>">
    <h2 class="card-title">Lock down <?= h($user) ?></h2>
    <p>Use this when the account is (or may be) in someone else's hands — spam going out, strange logins, hidden forwarding.</p>
    <div class="x-grid">
        <label><input type="checkbox" checked disabled> <span><strong>New random password</strong><small>Always. Shown once on the next screen.</small></span></label>
        <label><input type="checkbox" checked disabled> <span><strong>Disconnect all devices</strong><small>Always. Phones/Outlook must use the new password.</small></span></label>
        <label><input type="checkbox" name="no_send" value="1" checked> <span><strong>Turn off sending</strong><small>Stops spam even if the new password leaks.</small></span></label>
        <label><input type="checkbox" name="no_filters" value="1" checked> <span><strong>Turn off mail filters</strong><small>User cannot create redirect rules.</small></span></label>
        <label><input type="checkbox" name="sieve_off" value="1" checked> <span><strong>Deactivate existing filter rules</strong><small>Stops hidden redirects now. Rules are kept for review.</small></span></label>
        <label><input type="checkbox" name="rm_forwards" value="1" checked> <span><strong>Remove server-side forwarding</strong><small>Deletes any forward to another address.</small></span></label>
        <label><input type="checkbox" name="purge_queue" value="1" checked> <span><strong>Delete its queued outgoing mail</strong><small>Spam still waiting to be sent.</small></span></label>
        <label><input type="checkbox" name="no_read" value="1"> <span><strong>Also block reading (IMAP/POP3)</strong><small>Only if the user must be fully cut off.</small></span></label>
    </div>
    <div class="form-actions" style="margin-top:14px">
        <button class="btn btn-primary" type="submit" style="background:#b91c1c;border-color:#b91c1c" data-confirm="Lock down <?= h($user) ?> now?">Lock down now</button>
        <a class="btn btn-ghost" href="activity.php?user=<?= urlencode($user) ?>">Cancel</a>
    </div>
</form>
<?php endif; ?>
<?php layout_end(); ?>
