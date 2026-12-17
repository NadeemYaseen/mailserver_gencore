<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Rooms & equipment (roadmap I-05). A resource is a mailbox with its own calendar: people book it by inviting its
 * address to a meeting, and the booking agent (webmail task loop, zcommail/resources.py) accepts or declines within
 * a minute. Global admins only. The resource's password is random and never shown; nobody signs in to it.
 */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/mailbox-delete-lib.php';
require_auth();
require_global();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = (string)($_POST['action'] ?? '');
    $p = fn($k) => trim((string)($_POST[$k] ?? ''));
    try {
        if ($act === 'add') {
            $name = mb_substr($p('name'), 0, 120);
            if ($name === '') throw new RuntimeException('Give the room a name, for example "Board room".');
            $d = strtolower($p('domain'));
            if (!get_domain($d)) throw new RuntimeException('Choose a domain of this server.');
            $local = strtolower($p('local')) ?: trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
            $email = $local . '@' . $d;
            $secret = gen_password(32);
            $err = create_mailbox_full($email, $secret, $name, $d, 512);
            if ($err !== '') throw new RuntimeException("Could not create $email: $err.");
            ep_db()->prepare('INSERT INTO resources (email, name, kind, location, capacity, conflicts, allow_outside, max_days, secret, created_by, created) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UNIX_TIMESTAMP())')
                ->execute([$email, $name, $p('kind') === 'equipment' ? 'equipment' : 'room', mb_substr($p('location'), 0, 255), max(0, (int)$p('capacity')),
                    $p('conflicts') === 'allow' ? 'allow' : 'decline', !empty($_POST['allow_outside']) ? 1 : 0, max(1, min(3650, (int)($p('max_days') ?: 180))), $secret, current_user()]);
            audit('resource-add', $email, ['name' => $name, 'capacity' => (int)$p('capacity')], 'ok', 'Room or equipment added');
            flash('success', "Added. Invite $email to a meeting to book it; the answer comes within a minute.");
        } elseif ($act === 'save') {
            $id = (int)$p('id');
            ep_db()->prepare('UPDATE resources SET name = ?, location = ?, capacity = ?, conflicts = ?, allow_outside = ?, max_days = ?, enabled = ? WHERE id = ?')
                ->execute([mb_substr($p('name'), 0, 120) ?: 'Room', mb_substr($p('location'), 0, 255), max(0, (int)$p('capacity')), $p('conflicts') === 'allow' ? 'allow' : 'decline',
                    !empty($_POST['allow_outside']) ? 1 : 0, max(1, min(3650, (int)($p('max_days') ?: 180))), !empty($_POST['enabled']) ? 1 : 0, $id]);
            audit('resource-save', (string)$id, ['name' => $p('name')], 'ok', 'Room or equipment changed');
            flash('success', 'Saved.');
        } elseif ($act === 'delete') {
            $id = (int)$p('id');
            $st = ep_db()->prepare('SELECT email FROM resources WHERE id = ?'); $st->execute([$id]);
            $email = (string)$st->fetchColumn();
            if ($email === '') throw new RuntimeException('No such room.');
            $r = delete_mailbox_full($email);
            if (empty($r['ok'])) throw new RuntimeException($r['message'] ?? 'Could not delete the mailbox.');
            ep_db()->prepare('DELETE FROM resources WHERE id = ?')->execute([$id]);
            ep_db()->prepare('DELETE FROM resource_bookings WHERE resource_id = ?')->execute([$id]);
            audit('resource-delete', $email, [], 'ok', 'Room or equipment deleted');
            flash('success', "$email deleted.");
        }
    } catch (RuntimeException $e) {
        flash('danger', $e->getMessage());
    } catch (PDOException $e) {
        flash('danger', 'The resource tables are missing: run the database migrations (0016).');
    }
    header('Location: resources.php' . ($act === 'save' ? '?id=' . (int)$p('id') : '')); exit;
}

try {
    $res = ep_db()->query('SELECT id, email, name, kind, location, capacity, conflicts, allow_outside, max_days, enabled, last_run, last_error FROM resources ORDER BY kind, name')->fetchAll();
} catch (PDOException $e) { $res = null; }
$sel = null;
if ($res && isset($_GET['id'])) foreach ($res as $r) if ((int)$r['id'] === (int)$_GET['id']) $sel = $r;

layout_start('Rooms & equipment', 'resources', ['crumbs' => [['Mail', null]],
    'sub' => 'Meeting rooms and shared equipment that people book by inviting them to a meeting.']);
?>
<?php if ($res === null): ?><div class="alert alert-danger">The resource tables are missing: run the database migrations (0016).</div><?php layout_end(); exit; endif; ?>
<?php if ($sel):
    $bk = ep_db()->prepare('SELECT * FROM resource_bookings WHERE resource_id = ? AND (ends > UNIX_TIMESTAMP() OR ts > UNIX_TIMESTAMP() - 7 * 86400) ORDER BY starts LIMIT 200');
    $bk->execute([$sel['id']]); $bk = $bk->fetchAll(); ?>
<div class="grid g-2e">
  <form class="card" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int)$sel['id'] ?>">
    <h3><?= h($sel['name']) ?><span class="grow"></span><span class="mono small"><?= h($sel['email']) ?></span></h3>
    <div class="grid g-2e"><div class="field"><label for="n">Name</label><input id="n" name="name" value="<?= h($sel['name']) ?>" maxlength="120"></div>
      <div class="field"><label for="l">Where</label><input id="l" name="location" value="<?= h($sel['location']) ?>" maxlength="255" placeholder="2nd floor"></div></div>
    <div class="grid g-2e mt-2"><div class="field"><label for="c">Seats</label><input id="c" name="capacity" type="number" min="0" value="<?= (int)$sel['capacity'] ?>"></div>
      <div class="field"><label for="m">Book at most (days ahead)</label><input id="m" name="max_days" type="number" min="1" max="3650" value="<?= (int)$sel['max_days'] ?>"></div></div>
    <div class="field mt-2"><label for="cf">When it is already booked</label><select id="cf" name="conflicts"><option value="decline" <?= $sel['conflicts'] === 'decline' ? 'selected' : '' ?>>Decline the new meeting</option><option value="allow" <?= $sel['conflicts'] === 'allow' ? 'selected' : '' ?>>Accept anyway (double booking)</option></select></div>
    <label class="small mt-2"><input type="checkbox" name="allow_outside" value="1" <?= $sel['allow_outside'] ? 'checked' : '' ?>> People outside the organisation may book it</label>
    <label class="small mt-1"><input type="checkbox" name="enabled" value="1" <?= $sel['enabled'] ? 'checked' : '' ?>> Answer invitations (off: invitations wait in its Inbox)</label>
    <div class="actions"><a class="btn" href="resources.php">Back</a><button class="btn p" type="submit">Save</button></div>
  </form>
  <div class="card"><h3>Bookings</h3>
    <div class="tablewrap"><table class="t"><thead><tr><th>When</th><th>Meeting</th><th>Answer</th></tr></thead><tbody>
    <?php foreach ($bk as $b): ?><tr class="<?= $b['state'] !== 'accepted' ? 'muted' : '' ?>"><td class="small"><?= h(date('D d M, H:i', (int)$b['starts'])) ?>–<?= h(date('H:i', (int)$b['ends'])) ?><?= $b['recurring'] ? ' · repeats' : '' ?></td>
      <td class="small"><b><?= h($b['summary'] ?: '(no title)') ?></b><div class="note"><?= h($b['organizer']) ?></div></td>
      <td><?= pill($b['state'], $b['state'] === 'accepted' ? 'ok' : ($b['state'] === 'declined' ? 'w' : 'n')) ?><?= $b['reason'] !== '' ? '<div class="note">' . h($b['reason']) . '</div>' : '' ?></td></tr><?php endforeach; ?>
    <?php if (!$bk): ?><tr><td colspan="3" class="text-muted">No bookings yet.</td></tr><?php endif; ?></tbody></table></div>
    <form method="post" class="mt-3"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$sel['id'] ?>"><button class="btn btn-danger-ghost" type="submit" data-confirm="Delete <?= h($sel['name']) ?>, its mailbox and its calendar?">Delete this room</button></form>
  </div>
</div>
<?php else: ?>
<div class="card"><h3>Rooms & equipment</h3>
  <div class="tablewrap"><table class="t"><thead><tr><th>Name</th><th>Address to invite</th><th>Seats</th><th>Rules</th><th>Agent</th></tr></thead><tbody>
  <?php foreach ($res as $r): ?><tr class="<?= $r['enabled'] ? '' : 'muted' ?>"><td><a href="resources.php?id=<?= (int)$r['id'] ?>"><b><?= h($r['name']) ?></b></a><div class="note"><?= h($r['kind'] === 'room' ? 'Room' : 'Equipment') ?><?= $r['location'] !== '' ? ' · ' . h($r['location']) : '' ?></div></td>
    <td class="mono small"><?= h($r['email']) ?></td><td class="num"><?= $r['capacity'] ? (int)$r['capacity'] : '—' ?></td>
    <td class="small"><?= $r['conflicts'] === 'decline' ? 'no double booking' : 'double booking allowed' ?> · up to <?= (int)$r['max_days'] ?> days ahead<?= $r['allow_outside'] ? ' · outsiders too' : '' ?></td>
    <td class="small"><?= $r['last_error'] !== '' ? pill('error', 'b') . ' <span class="note">' . h($r['last_error']) . '</span>' : ($r['last_run'] ? h(ago2((int)$r['last_run'])) : 'not run yet') ?></td></tr><?php endforeach; ?>
  <?php if (!$res): ?><tr><td colspan="5" class="text-muted">No rooms yet.</td></tr><?php endif; ?></tbody></table></div>
</div>
<form class="card mt-3" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="add">
  <h3>Add a room or equipment</h3>
  <div class="grid g-2e"><div class="field"><label for="an">Name</label><input id="an" name="name" required maxlength="120" placeholder="Board room"></div>
    <div class="field"><label for="ak">Kind</label><select id="ak" name="kind"><option value="room">Room</option><option value="equipment">Equipment (projector, car…)</option></select></div></div>
  <div class="grid g-2e mt-2"><div class="field"><label for="al">Address (optional)</label><div style="display:flex;gap:6px;align-items:center"><input id="al" name="local" pattern="[a-z0-9]([a-z0-9.\-]*[a-z0-9])?" placeholder="board-room"><span>@</span>
      <select name="domain"><?php foreach (domains_all() as $d): ?><option><?= h($d['domain']) ?></option><?php endforeach; ?></select></div><small class="note">Made from the name when empty.</small></div>
    <div class="field"><label for="aw">Where</label><input id="aw" name="location" maxlength="255" placeholder="2nd floor"></div></div>
  <div class="grid g-2e mt-2"><div class="field"><label for="ac">Seats</label><input id="ac" name="capacity" type="number" min="0" value="8"></div>
    <div class="field"><label for="am">Book at most (days ahead)</label><input id="am" name="max_days" type="number" min="1" max="3650" value="180"></div></div>
  <input type="hidden" name="conflicts" value="decline">
  <p class="note mt-2">Double bookings are declined. Only people in your organisation can book it; change both later.</p>
  <div class="actions"><button class="btn p" type="submit">Add</button></div>
</form>
<div class="card mt-3"><h3>How people book</h3>
  <p class="small">Invite the room's address to the meeting, in <?= h(brand_app()) ?>, Outlook, Apple Calendar or any other calendar app. Within a minute the organiser gets <b>Accepted</b> (the room's calendar now shows the meeting) or <b>Declined</b> with the reason. Cancelling the meeting frees the room. Each room uses one mailbox of 512 MB; nobody signs in to it.</p>
</div>
<?php endif; ?>
<?php layout_end(); ?>
