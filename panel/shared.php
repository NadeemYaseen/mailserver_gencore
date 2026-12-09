<?php
// SPDX-License-Identifier: GPL-3.0-or-later
// Shared mailboxes (GenCore Mail): who can see a team mailbox (noc@, sales@, accounts@ ...) from their own login, and who may
// send as it. Stored in vmail.zcom_shared_access. A root job on the mail server applies it every minute:
// Dovecot ACLs (the mailbox appears under "Shared/<mailbox>" in GenCore Mail, webmail and IMAP apps) and the iRedAPD
// plugin zcom_send_as (send-as permission). Every change is written to the Audit Log by verify_csrf().
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/layout.php';
require_auth();
if (!is_global_admin()) { http_response_code(403); exit('Only global admins can manage shared mailboxes.'); }

function sm_active_mailbox(string $u): bool {
    $st = db()->prepare("SELECT 1 FROM mailbox WHERE username = ? AND active = 1");
    $st->execute([$u]);
    return (bool)$st->fetchColumn();
}
function sm_back(string $address = ''): void {
    header('Location: shared.php' . ($address !== '' ? '?address=' . urlencode($address) : ''));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act     = $_POST['action'] ?? '';
    $address = strtolower(trim($_POST['address'] ?? ''));
    $member  = strtolower(trim($_POST['member'] ?? ''));
    $send    = (int)!empty($_POST['can_send']);

    if ($act === 'add_member') {
        if (!sm_active_mailbox($address)) {
            flash('danger', "'{$address}' is not an active mailbox.");
        } elseif (!sm_active_mailbox($member)) {
            flash('danger', "'{$member}' is not an active mailbox.");
        } elseif ($member === $address) {
            flash('danger', 'A mailbox cannot be shared with itself.');
        } else {
            db()->prepare("INSERT INTO zcom_shared_access (mailbox, member, can_send) VALUES (?,?,?)
                           ON DUPLICATE KEY UPDATE can_send = VALUES(can_send)")->execute([$address, $member, $send]);
            flash('success', "{$member} can now use {$address}" . ($send ? ' and send as it' : ' (read only, cannot send as it)') . '. Active within a minute.');
        }
        sm_back($address);
    }
    if ($act === 'set_send') {
        db()->prepare("UPDATE zcom_shared_access SET can_send = ? WHERE mailbox = ? AND member = ?")->execute([$send, $address, $member]);
        flash('success', $send ? "{$member} may now send as {$address}." : "{$member} can no longer send as {$address} (still sees it).");
        sm_back($address);
    }
    if ($act === 'remove_member') {
        db()->prepare("DELETE FROM zcom_shared_access WHERE mailbox = ? AND member = ?")->execute([$address, $member]);
        flash('success', "{$member} no longer has access to {$address}. Removed within a minute.");
        sm_back($address);
    }
    if ($act === 'unshare') {
        $st = db()->prepare("DELETE FROM zcom_shared_access WHERE mailbox = ?");
        $st->execute([$address]);
        flash('success', "{$address} is no longer shared (" . $st->rowCount() . " member(s) removed).");
        sm_back();
    }
    flash('danger', 'Unknown action.');
    sm_back();
}

$all = db()->query("SELECT username, name FROM mailbox WHERE active = 1 ORDER BY username")->fetchAll();
$rows = db()->query("SELECT a.mailbox, a.member, a.can_send, a.modified, m.name AS member_name, s.name AS mailbox_name
                       FROM zcom_shared_access a
                       LEFT JOIN mailbox m ON m.username = a.member
                       LEFT JOIN mailbox s ON s.username = a.mailbox
                      ORDER BY a.mailbox, a.member")->fetchAll();
$shared = [];
foreach ($rows as $r) { $shared[$r['mailbox']]['name'] = $r['mailbox_name']; $shared[$r['mailbox']]['members'][] = $r; }
$sel = strtolower(trim($_GET['address'] ?? ''));

layout_start('Shared mailboxes', 'shared');
?>
<datalist id="mailboxes">
  <?php foreach ($all as $m): ?><option value="<?= h($m['username']) ?>"><?= h($m['name'] ?: '') ?></option><?php endforeach; ?>
</datalist>

<div class="card" style="padding: 18px 22px; margin-bottom: 16px;">
  <strong>How it works.</strong>
  Give staff access to a team mailbox (for example noc@) from <em>their own</em> login, so nobody shares a password.
  Members see the mailbox under <em>Shared</em> in GenCore Mail, webmail and mail apps; read/unread, folders and deletes are shared.
  With <em>Can send as</em>, they can pick it in <em>From</em>: recipients see the team address, and the reply is saved in
  the team mailbox's Sent folder. The mail log and the audit log still show which person did it.
  <div class="text-muted" style="margin-top: 6px;">Changes take effect within a minute. Members may need to refresh GenCore Mail.</div>
</div>

<?php if ($sel !== ''): $info = $shared[$sel] ?? ['name' => '', 'members' => []]; ?>
  <a href="shared.php" class="back-link">&larr; All shared mailboxes</a>
  <div class="card" style="max-width: 860px;">
    <div style="padding: 18px 22px 6px;">
      <h3 style="margin: 0;"><?= h($sel) ?></h3>
      <div class="text-muted"><?= h($info['name'] ?: '') ?> &middot; <?= count($info['members']) ?> member(s)</div>
    </div>
    <table class="table">
      <thead><tr><th>Member</th><th>Can send as <?= h($sel) ?></th><th>Since</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($info['members'] as $m): ?>
        <tr>
          <td><strong><?= h($m['member']) ?></strong><div class="text-muted"><?= h($m['member_name'] ?: '') ?></div></td>
          <td>
            <form method="post" style="display:inline">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="set_send">
              <input type="hidden" name="address" value="<?= h($sel) ?>">
              <input type="hidden" name="member" value="<?= h($m['member']) ?>">
              <label class="checkbox-label"><input type="checkbox" name="can_send" value="1" <?= $m['can_send'] ? 'checked' : '' ?> onchange="this.form.submit()"> <?= $m['can_send'] ? 'Yes' : 'No (read only)' ?></label>
            </form>
          </td>
          <td class="text-muted"><?= h(substr((string)$m['modified'], 0, 16)) ?></td>
          <td class="actions-cell">
            <form method="post" style="display:inline">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="remove_member">
              <input type="hidden" name="address" value="<?= h($sel) ?>">
              <input type="hidden" name="member" value="<?= h($m['member']) ?>">
              <button type="submit" class="btn btn-xs btn-danger-ghost" data-confirm="Remove <?= h($m['member']) ?> from <?= h($sel) ?>?">Remove</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$info['members']): ?><tr><td colspan="4" class="text-muted">No members yet. Add the first one below.</td></tr><?php endif; ?>
      </tbody>
    </table>
    <form method="post" style="padding: 16px 22px 22px; display: flex; gap: 10px; align-items: end; flex-wrap: wrap; border-top: 1px solid var(--tblr-border-color, #e6e7e9);">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="add_member">
      <input type="hidden" name="address" value="<?= h($sel) ?>">
      <div class="form-group" style="margin: 0; flex: 1; min-width: 260px;">
        <label for="member">Add a member (their own mailbox)</label>
        <input type="email" id="member" name="member" list="mailboxes" required placeholder="name@<?= h(SITE_DOMAIN) ?>">
      </div>
      <label class="checkbox-label" style="margin-bottom: 8px;"><input type="checkbox" name="can_send" value="1" checked> Can send as <?= h($sel) ?></label>
      <button type="submit" class="btn btn-primary">Add member</button>
    </form>
  </div>
  <?php if ($info['members']): ?>
  <form method="post" style="margin-top: 14px;">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="unshare">
    <input type="hidden" name="address" value="<?= h($sel) ?>">
    <button type="submit" class="btn btn-danger-ghost" data-confirm="Stop sharing <?= h($sel) ?> with all <?= count($info['members']) ?> member(s)?">Stop sharing this mailbox</button>
  </form>
  <?php endif; ?>

<?php else: ?>
  <div class="page-toolbar">
    <form class="toolbar-left" method="get" style="display: flex; gap: 8px; align-items: center;">
      <input type="email" name="address" list="mailboxes" required placeholder="Mailbox to share, e.g. info@<?= h(SITE_DOMAIN) ?>" style="min-width: 340px;">
      <button type="submit" class="btn btn-primary">Share a mailbox</button>
    </form>
    <span class="toolbar-info"><?= count($shared) ?> shared mailbox<?= count($shared) !== 1 ? 'es' : '' ?></span>
  </div>
  <div class="card">
    <table class="table">
      <thead><tr><th>Shared mailbox</th><th>Members</th><th>Can send as</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($shared as $addr => $info): $senders = array_filter($info['members'], fn($m) => $m['can_send']); ?>
        <tr>
          <td><strong><?= h($addr) ?></strong><div class="text-muted"><?= h($info['name'] ?: '') ?></div></td>
          <td><?php foreach ($info['members'] as $m): ?><span class="badge badge-neutral" style="margin: 0 4px 4px 0;"><?= h($m['member']) ?></span><?php endforeach; ?></td>
          <td><span class="badge <?= $senders ? 'badge-ok' : 'badge-off' ?>"><?= count($senders) ?> of <?= count($info['members']) ?></span></td>
          <td class="actions-cell"><a href="shared.php?address=<?= urlencode($addr) ?>" class="btn btn-xs btn-ghost">Manage</a></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$shared): ?><tr><td colspan="4" class="text-muted">No shared mailboxes yet. Enter a team mailbox above, for example info@<?= h(SITE_DOMAIN) ?>.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
<?php endif;
layout_end();
