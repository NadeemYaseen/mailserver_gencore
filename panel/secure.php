<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Secure messages (roadmap S-05a): the portal through which outside recipients read messages sent "securely" (by the
 * sender in GenCore Mail, or by a data protection rule in mode "Send securely"). Settings, and the list of messages
 * with who opened them; a message can be withdrawn. Server administrators only.
 */
require_once __DIR__ . '/layout.php';
require_auth();
require_global();

/** Can Postfix on this server send messages to the portal? Docker: always. A single server: after the Postfix change. */
function sec_engine_on(): bool {
    if (getenv('GENCORE_SERVICE')) return true;
    $m = (string)@file_get_contents('/etc/postfix/main.cf');
    return str_contains($m, 'gencore_secure_checks') && str_contains((string)@file_get_contents('/etc/postfix/master.cf'), 'gencore-secure');
}

$engine = sec_engine_on();
$on = ep_setting('secure_on', $engine && getenv('GENCORE_SERVICE') ? '1' : '0') === '1';
$days = (int)ep_setting('secure_days', '30');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = (string)($_POST['action'] ?? '');
    if ($act === 'settings') {
        $want = !empty($_POST['on']);
        if ($want && !$engine) { flash('danger', 'Postfix on this server cannot pass messages to the portal yet (see the note), so it stays off.'); header('Location: secure.php'); exit; }
        $d = max(1, min(365, (int)($_POST['days'] ?? 30)));
        ep_setting_set('secure_on', $want ? '1' : '0');
        ep_setting_set('secure_days', (string)$d);
        audit('secure-settings', 'secure-messages', ['on' => $want, 'days' => $d], 'ok', 'Secure messages settings saved');
        flash('success', 'Saved.');
    } elseif ($act === 'revoke') {
        $id = (int)($_POST['id'] ?? 0);
        $st = db()->prepare('SELECT sender, recipient FROM secure_messages WHERE id = ?'); $st->execute([$id]); $r = $st->fetch();
        if ($r) {
            db()->prepare('UPDATE secure_messages SET revoked = 1, pass_hash = \'\', code_hash = \'\' WHERE id = ?')->execute([$id]);
            audit('secure-revoke', $r['recipient'], ['id' => $id, 'sender' => $r['sender']], 'ok', 'Secure message withdrawn');
            flash('success', 'Withdrawn: the link no longer opens it.');
        }
    }
    header('Location: secure.php' . (isset($_GET['q']) ? '?q=' . urlencode((string)$_GET['q']) : '')); exit;
}

$q = trim((string)($_GET['q'] ?? ''));
try {
    $sql = 'SELECT id, sender, recipient, subject, via, size, created, expires, opened, views, replies, revoked, codes_sent FROM secure_messages';
    $args = [];
    if ($q !== '') { $sql .= ' WHERE sender LIKE ? OR recipient LIKE ? OR subject LIKE ?'; $args = ["%$q%", "%$q%", "%$q%"]; }
    $st = db()->prepare($sql . ' ORDER BY id DESC LIMIT 300'); $st->execute($args); $rows = $st->fetchAll();
    $stats = db()->query('SELECT COUNT(*) AS n, SUM(opened > 0) AS opened, SUM(created > UNIX_TIMESTAMP() - 30 * 86400) AS month FROM secure_messages')->fetch();
} catch (PDOException $e) { $rows = null; }

layout_start('Secure messages', 'secure', ['crumbs' => [['Security', null]],
    'sub' => 'Outside recipients read sensitive messages on a protected page after a one-time code, instead of in their inbox.']);
?>
<?php if ($rows === null): ?><div class="alert alert-danger">Run the database migrations first (0021).</div><?php layout_end(); exit; endif; ?>
<?php if (!$engine): ?><div class="alert alert-warning">Postfix on this server does not pass messages to the portal yet: <code>header_checks</code>/<code>milter_header_checks</code> with <code>gencore_secure_checks</code> and the <code>gencore-secure</code> and <code>127.0.0.1:10027</code> services are missing (see the release notes). Until then "Send securely" stays off.</div><?php endif; ?>

<div class="grid g-4">
  <div class="card kpi"><div class="l">Status</div><div class="v"><?= $on ? 'On' : 'Off' ?></div><div class="s"><?= $on ? '"Send securely" in ' . brand_app() . ' and rules' : 'Not offered' ?></div></div>
  <div class="card kpi"><div class="l">Last 30 days</div><div class="v"><?= (int)$stats['month'] ?></div><div class="s">messages sent securely</div></div>
  <div class="card kpi"><div class="l">Opened</div><div class="v"><?= (int)$stats['n'] ? round(100 * (int)$stats['opened'] / (int)$stats['n']) . '%' : '—' ?></div><div class="s">of <?= (int)$stats['n'] ?> kept</div></div>
  <div class="card kpi"><div class="l">Kept for</div><div class="v"><?= $days ?> days</div><div class="s">then deleted</div></div>
</div>

<div class="grid g-2e mt-3">
<form class="card" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="settings">
  <h3>Settings</h3>
  <label class="small"><input type="checkbox" name="on" value="1" <?= $on ? 'checked' : '' ?> <?= $engine ? '' : 'disabled' ?>> Offer "Send securely" in <?= h(brand_app()) ?></label>
  <div class="field mt-2" style="max-width:240px"><label for="sd">Keep messages for (days)</label><input id="sd" name="days" type="number" min="1" max="365" value="<?= $days ?>"></div>
  <p class="note">A data protection rule can also send messages securely: Data protection → rule → "Send securely".</p>
  <div class="actions"><button class="btn p">Save</button></div>
</form>
<div class="card"><h3>How it works</h3>
  <ul class="small">
    <li>People in your own domains get the message as usual. Everyone outside gets an email with a personal link and no content: not even the subject.</li>
    <li>The link asks for a one-time code sent to the recipient's address, so a forwarded link is not enough. They can then read, download attachments and reply; the reply comes back to the sender.</li>
    <li>Each copy is stored encrypted with a key that exists only in that recipient's link: the server's database alone cannot read it.</li>
    <li>You see here who opened what, and can withdraw a message at any time.</li>
  </ul></div>
</div>

<div class="card mt-3"><h3>Messages<span class="grow"></span>
  <form method="get" style="display:flex;gap:6px"><input name="q" value="<?= h($q) ?>" placeholder="Sender, recipient or subject" aria-label="Search"><button class="btn btn-sm">Search</button></form></h3>
  <div class="tablewrap"><table class="t"><thead><tr><th>Sent</th><th>From</th><th>To</th><th>Subject</th><th>Opened</th><th></th></tr></thead><tbody>
  <?php foreach ($rows as $r): $gone = $r['revoked'] || $r['expires'] < time(); ?><tr class="<?= $gone ? 'muted' : '' ?>">
    <td class="small nowrap"><?= h(date('d M H:i', (int)$r['created'])) ?><?= $r['via'] === 'rule' ? ' ' . pill('rule', 'i') : '' ?></td>
    <td class="mono small"><?= h($r['sender']) ?></td><td class="mono small"><?= h($r['recipient']) ?></td>
    <td class="small"><?= h($r['subject'] ?: '(no subject)') ?></td>
    <td class="small"><?= $r['revoked'] ? pill('withdrawn', 'n') : ($r['opened'] ? pill('opened ' . date('d M H:i', (int)$r['opened']), 'ok') . ((int)$r['replies'] ? ' <span class="note">' . (int)$r['replies'] . ' repl.</span>' : '') : ($r['expires'] < time() ? pill('expired', 'n') : pill('not yet', 'w'))) ?></td>
    <td class="text-end"><?php if (!$gone): ?><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="revoke"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-sm btn-danger-ghost" data-confirm="Withdraw this message? The recipient can no longer open it.">Withdraw</button></form><?php endif; ?></td></tr><?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="6" class="text-muted">No secure messages<?= $q !== '' ? ' match' : ' yet' ?>.</td></tr><?php endif; ?></tbody></table></div>
</div>
<?php layout_end(); ?>
