<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Complete mailbox delete (single and bulk).
 * Order: sign out + leave lists + export/clear GenCore Mail data and end GenCore Mail sign-ins (root helper "offboard") -> shared-mailbox
 * access -> sending limit -> BCC rules -> mailbox + forwardings -> record in vmail.deleted_mailboxes with a delete date.
 * gencore-purge-deleted (daily cron) removes the mail files once that date has passed.
 */
require_once __DIR__ . '/lib2.php';

const DELETE_KEEP_DAYS = 90;

/** Returns ['ok' => bool, 'message' => string]. */
function delete_mailbox_full(string $u): array {
    $u = strtolower(trim($u));
    if (!can_change_mailbox($u)) return ['ok' => false, 'message' => "$u belongs to a super admin. Only a super admin can delete it."];
    $st = db()->prepare('SELECT username, domain, storagebasedirectory, storagenode, maildir FROM mailbox WHERE username = ?');
    $st->execute([$u]);
    $mb = $st->fetch();
    if (!$mb) return ['ok' => false, 'message' => "$u not found"];
    try {   // C-09 legal hold: the mailbox and its mail must be kept
        $lh = ep_db()->prepare('SELECT reason FROM legal_holds WHERE target IN (?, ?) LIMIT 1');
        $lh->execute([$u, '@' . strtolower((string)$mb['domain'])]);
        if (($why = $lh->fetchColumn()) !== false) return ['ok' => false, 'message' => "$u is under legal hold" . ($why !== '' ? " ($why)" : '') . '. Remove the hold first (Data protection → Retention).'];
    } catch (PDOException $e) {}
    $use = db()->prepare('SELECT bytes, messages FROM used_quota WHERE username = ?'); $use->execute([$u]);
    $use = $use->fetch() ?: ['bytes' => 0, 'messages' => 0];

    $off = tool_exec(['offboard', $u]);
    if (empty($off['ok'])) return ['ok' => false, 'message' => "$u not deleted: " . ($off['error'] ?? 'helper failed')];
    $done = ['signed out everywhere'];
    if (!empty($off['lists'])) $done[] = 'removed from list(s) ' . implode(', ', $off['lists']);

    $sh = db()->prepare('DELETE FROM zcom_shared_access WHERE mailbox = ? OR member = ?'); $sh->execute([$u, $u]);
    if ($sh->rowCount()) $done[] = $sh->rowCount() . ' shared-mailbox permission(s) removed';
    try {
        $apd = apd_db();
        $id = $apd->prepare("SELECT id FROM throttle WHERE account = ?"); $id->execute([$u]);
        foreach ($id->fetchAll(PDO::FETCH_COLUMN) as $tid) {
            $apd->prepare('DELETE FROM throttle_tracking WHERE tid = ?')->execute([$tid]);
            $apd->prepare('DELETE FROM throttle WHERE id = ?')->execute([$tid]);
        }
    } catch (Throwable $e) { /* sending limit cleanup is best effort */ }
    foreach (['sender_bcc_user', 'recipient_bcc_user'] as $t) db()->prepare("DELETE FROM `$t` WHERE username = ?")->execute([$u]);

    if (!delete_mailbox($u)) return ['ok' => false, 'message' => "$u: signed out and cleaned up, but the mailbox record could not be deleted"];

    $path = strtolower(rtrim((string)$mb['storagebasedirectory'], '/') . '/' . trim((string)$mb['storagenode'], '/') . '/' . trim((string)$mb['maildir'], '/') . '/');
    db()->prepare('INSERT INTO deleted_mailboxes (username, domain, maildir, admin, delete_date, bytes, messages) VALUES (?, ?, ?, ?, DATE_ADD(CURDATE(), INTERVAL ' . DELETE_KEEP_DAYS . ' DAY), ?, ?)')
        ->execute([$u, $mb['domain'], $path, (string)($_SESSION['admin_user'] ?? 'panel'), (int)$use['bytes'], (int)$use['messages']]);
    try { ep_db()->prepare('DELETE FROM settings WHERE k = ?')->execute(['profile:' . $u]); } catch (Throwable $e) {}

    $z = $off['zmail'] ?? [];
    if (!empty($z['scheduled_canceled'])) $done[] = $z['scheduled_canceled'] . ' scheduled email(s) canceled';
    $msg = "Deleted $u (" . implode('; ', $done) . '). Its mail (' . fmt_size((int)$use['bytes']) . ', ' . number_format((int)$use['messages'])
         . ' messages) is kept until ' . date('d M Y', strtotime('+' . DELETE_KEEP_DAYS . ' days')) . ', then removed.';
    if (!empty($off['owner_of'])) $msg .= ' It owned list(s) ' . implode(', ', $off['owner_of']) . ': set a new owner.';
    audit('mailbox-deleted', $u, ['maildir' => $path, 'keep_days' => DELETE_KEEP_DAYS, 'zmail' => $z, 'zmail_export' => $off['export'] ?? ''], 'ok', $msg);
    return ['ok' => true, 'message' => $msg];
}

function delete_confirm_text(string $u): string {
    return "Delete $u? It stops receiving mail immediately, is signed out everywhere and removed from groups and shared mailboxes. "
         . 'Its mail is kept ' . DELETE_KEEP_DAYS . ' days for recovery, then removed.';
}
