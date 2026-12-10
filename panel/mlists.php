<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Mailing lists (roadmap I-04). A list is a vmail.maillists row with transport 'gencore-list:<address>'; the list
 * engine (config/sbin/gencore-list, a Postfix pipe) sends every member an own copy with a one-click unsubscribe link,
 * rewrites From for DMARC, holds posts for moderators, handles bounces and keeps the archive. This page manages
 * lists, members, settings, held posts and the archive. Domain admins see the lists of their domains.
 */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/controller-lib.php';
require_auth();

const ML_POSTING = ['members' => 'Members only (others are held for a moderator, or refused when there is none)',
    'anyone' => 'Anyone, also from outside', 'moderated' => 'Every post waits for a moderator',
    'announce' => 'Only moderators (announcements)'];
const ML_DEFAULTS = ['posting' => 'members', 'from_rewrite' => 'always', 'reply_to' => 'sender', 'prefix' => '',
    'self_subscribe' => false, 'archive' => true];

/** Can this server deliver list mail? Docker: always. A single server: once master.cf has the gencore-list service. */
function ml_engine_on(): bool {
    if (getenv('GENCORE_SERVICE')) return true;
    $m = @file_get_contents('/etc/postfix/master.cf');
    return $m !== false && preg_match('/^gencore-list\s+unix/m', $m) === 1;
}

function ml_list(int $id): ?array {
    $st = db()->prepare('SELECT * FROM maillists WHERE id = ? AND transport LIKE ?');
    $st->execute([$id, 'gencore-list:%']);
    $l = $st->fetch() ?: null;
    if ($l && !can_domain($l['domain'])) return null;
    if ($l) $l['s'] = array_merge(ML_DEFAULTS, array_intersect_key(json_decode((string)$l['settings'], true) ?: [], ML_DEFAULTS));
    return $l;
}

function ml_address_taken(string $a): string {
    foreach (['SELECT 1 FROM mailbox WHERE username = ?' => 'a mailbox', 'SELECT 1 FROM alias WHERE address = ?' => 'a group address',
              'SELECT 1 FROM forwardings WHERE address = ?' => 'an alias', 'SELECT 1 FROM maillists WHERE address = ?' => 'a list'] as $sql => $what) {
        $st = db()->prepare($sql); $st->execute([$a]);
        if ($st->fetchColumn()) return $what;
    }
    return '';
}

/** Parse "Name <a@b>", "a@b" lines; returns [email => name]. */
function ml_parse_members(string $text): array {
    $out = [];
    foreach (preg_split('/[\r\n,;]+/', $text) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        if (preg_match('/^(.*)<([^<>@\s]+@[^<>@\s]+)>$/', $line, $m)) { $name = trim($m[1], " \t\""); $em = $m[2]; }
        else { $name = ''; $em = $line; }
        $em = strtolower(trim($em));
        if (filter_var($em, FILTER_VALIDATE_EMAIL)) $out[$em] = mb_substr($name, 0, 120);
    }
    return $out;
}

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$tab = (string)($_GET['tab'] ?? 'members');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = (string)($_POST['action'] ?? '');
    $p = fn($k) => trim((string)($_POST[$k] ?? ''));
    $back = 'mlists.php' . ($id ? '?id=' . $id : '');
    try {
        if ($act === 'create') {
            $d = strtolower($p('domain'));
            if (!get_domain($d) || !can_domain($d)) throw new RuntimeException('Choose one of your domains.');
            $local = strtolower($p('local'));
            if (!preg_match('/^[a-z0-9]([a-z0-9._-]*[a-z0-9])?$/', $local) || str_contains($local, '+')) throw new RuntimeException('The list address may use letters, digits, dots, dashes and underscores.');
            $addr = "$local@$d";
            if ($w = ml_address_taken($addr)) throw new RuntimeException("$addr is already $w.");
            $name = mb_substr($p('name'), 0, 120) ?: $local;
            $st = ML_DEFAULTS;
            $st['posting'] = isset(ML_POSTING[$p('posting')]) ? $p('posting') : 'members';
            db()->prepare("INSERT INTO maillists (address, domain, transport, accesspolicy, name, description, mlid, settings, secret, created, modified, active)
                           VALUES (?, ?, ?, 'public', ?, ?, ?, ?, ?, NOW(), NOW(), 1)")
                ->execute([$addr, $d, "gencore-list:$addr", $name, mb_substr($p('description'), 0, 1000), bin2hex(random_bytes(16)), json_encode($st), bin2hex(random_bytes(32))]);
            $id = (int)db()->lastInsertId();
            $me = strtolower(current_user());
            if (filter_var($me, FILTER_VALIDATE_EMAIL)) {
                db()->prepare("INSERT IGNORE INTO list_members (list_id, email, name, status, moderator, source, created, updated) VALUES (?, ?, '', 'active', 1, 'admin', UNIX_TIMESTAMP(), UNIX_TIMESTAMP())")->execute([$id, $me]);
            }
            audit('list-create', $addr, ['name' => $name, 'posting' => $st['posting']], 'ok', 'Mailing list created');
            flash('success', "$addr created. You are its first member and moderator; add the others under Members.");
            $back = "mlists.php?id=$id";
        } elseif ($l = ml_list($id)) {
            if ($act === 'add-members') {
                $list = ml_parse_members($p('members'));
                if (!$list) throw new RuntimeException('Enter one address per line, for example "Sara Malik <sara@example.com>".');
                $optin = !empty($_POST['optin']);
                $ins = db()->prepare("INSERT INTO list_members (list_id, email, name, status, source, token, created, updated) VALUES (?, ?, ?, ?, 'admin', ?, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
                    ON DUPLICATE KEY UPDATE name = IF(VALUES(name) <> '', VALUES(name), name), status = IF(status = 'active', 'active', VALUES(status)), token = IF(status = 'active', '', VALUES(token)), updated = UNIX_TIMESTAMP()");
                $added = 0; $invite = [];
                foreach ($list as $em => $name) {
                    if ($em === $l['address']) continue;
                    $ins->execute([$l['id'], $em, $name, $optin ? 'pending' : 'active', $optin ? bin2hex(random_bytes(16)) : '']);
                    $added++;
                    if ($optin) $invite[] = $em;
                }
                $sent = 0;
                if ($invite && ml_engine_on()) {
                    $q = db()->prepare("SELECT id FROM list_members WHERE list_id = ? AND email = ? AND status = 'pending'");
                    foreach (array_slice($invite, 0, 500) as $em) {
                        $q->execute([$l['id'], $em]);
                        $mid = (int)$q->fetchColumn();
                        if ($mid && !empty(controller_json('lists', ['invite', (string)$mid])['ok'])) $sent++;
                    }
                }
                audit('list-members-add', $l['address'], ['count' => $added, 'optin' => $optin], 'ok', 'List members added');
                flash('success', $optin ? "$added added as waiting; $sent confirmation " . ($sent === 1 ? 'message' : 'messages') . ' sent.' : "$added added.");
            } elseif ($act === 'member') {
                $mid = (int)$p('mid');
                $what = $p('do');
                $sql = ['remove' => 'DELETE FROM list_members WHERE id = ? AND list_id = ?',
                        'activate' => "UPDATE list_members SET status = 'active', token = '', bounces = 0, updated = UNIX_TIMESTAMP() WHERE id = ? AND list_id = ?",
                        'disable' => "UPDATE list_members SET status = 'disabled', updated = UNIX_TIMESTAMP() WHERE id = ? AND list_id = ?",
                        'mod-on' => 'UPDATE list_members SET moderator = 1 WHERE id = ? AND list_id = ?',
                        'mod-off' => 'UPDATE list_members SET moderator = 0 WHERE id = ? AND list_id = ?'][$what] ?? null;
                if (!$sql) throw new RuntimeException('Unknown action.');
                db()->prepare($sql)->execute([$mid, $l['id']]);
                audit('list-member-' . $what, $l['address'], ['member' => $mid], 'ok', 'List member changed');
                flash('success', 'Done.');
            } elseif ($act === 'settings') {
                $st = $l['s'];
                $st['posting'] = isset(ML_POSTING[$p('posting')]) ? $p('posting') : 'members';
                $st['from_rewrite'] = $p('from_rewrite') === 'never' ? 'never' : 'always';
                $st['reply_to'] = $p('reply_to') === 'list' ? 'list' : 'sender';
                $st['prefix'] = mb_substr($p('prefix'), 0, 40);
                $st['self_subscribe'] = !empty($_POST['self_subscribe']);
                $st['archive'] = !empty($_POST['archive']);
                $max = max(0, (int)$p('maxkb')) * 1024;
                db()->prepare('UPDATE maillists SET name = ?, description = ?, settings = ?, maxmsgsize = ?, active = ?, modified = NOW() WHERE id = ?')
                    ->execute([mb_substr($p('name'), 0, 120) ?: $l['address'], mb_substr($p('description'), 0, 1000), json_encode($st), $max, !empty($_POST['active']) ? 1 : 0, $l['id']]);
                audit('list-settings', $l['address'], $st, 'ok', 'List settings saved');
                flash('success', 'Saved.');
                $back .= '&tab=settings';
            } elseif ($act === 'held') {
                $hid = (int)$p('hid');
                $do = $p('do') === 'release' ? 'release' : 'reject';
                $r = controller_json('lists', [$do, (string)$hid, current_user()]);
                if (empty($r['ok'])) throw new RuntimeException('Could not ' . $do . ' it: ' . ($r['error'] ?? 'the list engine did not answer'));
                audit('list-held-' . $do, $l['address'], ['held' => $hid], 'ok', $do === 'release' ? 'Held list post sent' : 'Held list post rejected');
                flash('success', $do === 'release' ? 'Sent to ' . (int)($r['sent'] ?? 0) . ' members.' : 'Rejected; the author was told.');
                $back .= '&tab=held';
            } elseif ($act === 'delete') {
                if ($p('confirm') !== $l['address']) throw new RuntimeException('Type the list address to delete it.');
                foreach (['list_members', 'list_held', 'list_archive'] as $t) db()->prepare("DELETE FROM $t WHERE list_id = ?")->execute([$l['id']]);
                db()->prepare('DELETE FROM maillists WHERE id = ?')->execute([$l['id']]);
                audit('list-delete', $l['address'], [], 'ok', 'Mailing list deleted');
                flash('success', $l['address'] . ' deleted with its members and archive.');
                $back = 'mlists.php';
            }
        } else {
            throw new RuntimeException('No such list.');
        }
    } catch (RuntimeException $e) {
        flash('danger', $e->getMessage());
    } catch (PDOException $e) {
        flash('danger', 'The list tables are missing: run the database migrations (0018).');
    }
    header('Location: ' . $back); exit;
}

// ── archive message view (plain text, never HTML) ─────────────────────
if (isset($_GET['msg']) && ($l = ml_list($id))) {
    $st = db()->prepare('SELECT * FROM list_archive WHERE id = ? AND list_id = ?');
    $st->execute([(int)$_GET['msg'], $l['id']]);
    $m = $st->fetch();
    $raw = $m ? (string)@gzuncompress($m['raw']) : '';
    $text = '';
    if ($raw !== '') {
        [$head, $body] = array_pad(preg_split("/\r?\n\r?\n/", $raw, 2), 2, '');
        $text = $body;
        if (preg_match('/^Content-Type:\s*multipart\/[^;]+;.*?boundary="?([^"\s;]+)/ims', $head, $bm)) {
            foreach (explode('--' . $bm[1], $body) as $part) {
                [$ph, $pb] = array_pad(preg_split("/\r?\n\r?\n/", ltrim($part), 2), 2, '');
                if (preg_match('/^Content-Type:\s*text\/plain/im', $ph)) {
                    $text = preg_match('/^Content-Transfer-Encoding:\s*quoted-printable/im', $ph) ? quoted_printable_decode($pb)
                        : (preg_match('/^Content-Transfer-Encoding:\s*base64/im', $ph) ? (string)base64_decode($pb) : $pb);
                    break;
                }
            }
        } elseif (preg_match('/^Content-Transfer-Encoding:\s*quoted-printable/im', $head)) {
            $text = quoted_printable_decode($body);
        } elseif (preg_match('/^Content-Transfer-Encoding:\s*base64/im', $head)) {
            $text = (string)base64_decode($body);
        }
        if (preg_match('/^Content-Type:\s*text\/html/im', $head)) $text = html_entity_decode(strip_tags($text));
    }
    layout_start('List message', 'mlists', ['crumbs' => [['Mailing lists', 'mlists.php'], [$l['address'], 'mlists.php?id=' . $l['id'] . '&tab=archive']]]);
    if (!$m) { echo '<div class="alert alert-danger">Not found.</div>'; layout_end(); exit; } ?>
<div class="card"><h3><?= h($m['subject'] ?: '(no subject)') ?></h3>
  <p class="small">From <b><?= h($m['sender']) ?></b> · <?= h(date('D d M Y, H:i', (int)$m['created'])) ?> · sent to <?= (int)$m['recipients'] ?> members</p>
  <pre class="small" style="white-space:pre-wrap;max-height:70vh;overflow:auto"><?= h(mb_substr(mb_convert_encoding($text, 'UTF-8', 'UTF-8'), 0, 200000)) ?></pre>
  <div class="actions"><a class="btn" href="mlists.php?id=<?= (int)$l['id'] ?>&tab=archive">Back</a></div>
</div>
<?php layout_end(); exit; }

$engine = ml_engine_on();
try {
    $scope = panel_scope();
    $lists = db()->query("SELECT m.id, m.address, m.domain, m.name, m.active, m.settings,
        (SELECT COUNT(*) FROM list_members x WHERE x.list_id = m.id AND x.status = 'active') AS members,
        (SELECT COUNT(*) FROM list_held x WHERE x.list_id = m.id AND x.status = 'held') AS held,
        (SELECT MAX(created) FROM list_archive x WHERE x.list_id = m.id) AS last_post
        FROM maillists m WHERE m.transport LIKE 'gencore-list:%' ORDER BY m.address")->fetchAll();
    if ($scope !== null) $lists = array_values(array_filter($lists, fn($r) => can_domain($r['domain'])));
} catch (PDOException $e) { $lists = null; }
$l = $id ? ml_list($id) : null;

layout_start($l ? $l['address'] : 'Mailing lists', 'mlists', ['crumbs' => $l ? [['Mailing lists', 'mlists.php']] : [['Mail', null]],
    'sub' => $l ? ($l['name'] ?: '') : 'Discussion lists and newsletters: members get every post, can leave with one click, and you moderate from here.']);
?>
<?php if ($lists === null): ?><div class="alert alert-danger">The list tables are missing: run the database migrations (0018).</div><?php layout_end(); exit; endif; ?>
<?php if (!$engine): ?><div class="alert alert-warning">List delivery is not switched on for this server yet: mail to a list waits in the queue until the <code>gencore-list</code> service is added to Postfix (see the release notes). You can prepare lists and members now.</div><?php endif; ?>

<?php if ($l):
    $held = db()->prepare("SELECT id, sender, subject, reason, created FROM list_held WHERE list_id = ? AND status = 'held' ORDER BY id DESC LIMIT 200");
    $held->execute([$l['id']]); $held = $held->fetchAll(); ?>
<div class="tabs" role="tablist">
  <?php foreach (['members' => 'Members', 'held' => 'Waiting' . ($held ? ' (' . count($held) . ')' : ''), 'archive' => 'Archive', 'settings' => 'Settings'] as $k => $v): ?>
  <a role="tab" class="tab<?= $tab === $k ? ' on' : '' ?>" aria-selected="<?= $tab === $k ? 'true' : 'false' ?>" href="mlists.php?id=<?= (int)$l['id'] ?>&tab=<?= $k ?>"><?= h($v) ?></a><?php endforeach; ?>
</div>

<?php if ($tab === 'members'):
    $f = (string)($_GET['f'] ?? '');
    $ms = db()->prepare('SELECT * FROM list_members WHERE list_id = ?' . (in_array($f, ['active', 'pending', 'unsubscribed', 'disabled'], true) ? ' AND status = ?' : '') . ' ORDER BY status, email LIMIT 2000');
    $ms->execute(in_array($f, ['active', 'pending', 'unsubscribed', 'disabled'], true) ? [$l['id'], $f] : [$l['id']]); $ms = $ms->fetchAll();
    $cnt = db()->prepare('SELECT status, COUNT(*) FROM list_members WHERE list_id = ? GROUP BY status'); $cnt->execute([$l['id']]); $cnt = $cnt->fetchAll(PDO::FETCH_KEY_PAIR); ?>
<div class="grid g-2e mt-3">
  <div class="card"><h3>Members<span class="grow"></span><span class="note"><?php foreach (['' => 'all', 'active' => 'active', 'pending' => 'waiting', 'unsubscribed' => 'left', 'disabled' => 'bouncing'] as $k => $v): ?>
      <a href="mlists.php?id=<?= (int)$l['id'] ?>&f=<?= $k ?>" class="<?= $f === $k ? 'fw-bold' : '' ?>"><?= h($v) ?><?= $k !== '' ? ' ' . (int)($cnt[$k] ?? 0) : '' ?></a> <?php endforeach; ?></span></h3>
    <div class="tablewrap"><table class="t"><thead><tr><th>Address</th><th>State</th><th></th></tr></thead><tbody>
    <?php foreach ($ms as $m): ?><tr class="<?= $m['status'] !== 'active' ? 'muted' : '' ?>">
      <td><span class="mono small"><?= h($m['email']) ?></span><?= $m['name'] !== '' ? '<div class="note">' . h($m['name']) . '</div>' : '' ?></td>
      <td class="small"><?= pill(['active' => 'member', 'pending' => 'waiting for confirmation', 'unsubscribed' => 'left', 'disabled' => 'off: bounces'][$m['status']], $m['status'] === 'active' ? 'ok' : ($m['status'] === 'disabled' ? 'w' : 'n')) ?>
        <?= $m['moderator'] ? pill('moderator', 'i') : '' ?><?= $m['bounces'] ? ' <span class="note">' . (int)$m['bounces'] . ' bounces</span>' : '' ?></td>
      <td class="text-end"><form method="post" style="display:inline-flex;gap:4px"><?= csrf_field() ?><input type="hidden" name="action" value="member"><input type="hidden" name="id" value="<?= (int)$l['id'] ?>"><input type="hidden" name="mid" value="<?= (int)$m['id'] ?>">
        <?php if ($m['status'] !== 'active'): ?><button class="btn btn-sm" name="do" value="activate" title="Make an active member without confirmation">Activate</button><?php endif; ?>
        <button class="btn btn-sm" name="do" value="<?= $m['moderator'] ? 'mod-off' : 'mod-on' ?>"><?= $m['moderator'] ? 'Not moderator' : 'Moderator' ?></button>
        <button class="btn btn-sm btn-danger-ghost" name="do" value="remove" data-confirm="Remove <?= h($m['email']) ?> from the list?">Remove</button></form></td></tr><?php endforeach; ?>
    <?php if (!$ms): ?><tr><td colspan="3" class="text-muted">No members<?= $f !== '' ? ' in this state' : '' ?>.</td></tr><?php endif; ?></tbody></table></div>
  </div>
  <form class="card" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="add-members"><input type="hidden" name="id" value="<?= (int)$l['id'] ?>">
    <h3>Add members</h3>
    <div class="field"><label for="am">Addresses, one per line</label><textarea id="am" name="members" rows="8" placeholder="sara@example.com&#10;Imran Qureshi <imran@example.org>"></textarea>
      <small class="note">Paste from a spreadsheet: commas and semicolons work too. Up to a few thousand at once.</small></div>
    <label class="small mt-2"><input type="checkbox" name="optin" value="1" checked> Ask each one to confirm first (double opt-in; needed for people outside the organisation)</label>
    <div class="actions"><button class="btn p" type="submit">Add</button></div>
    <p class="note mt-3">People can also join by writing to <span class="mono"><?= h(str_replace('@', '+subscribe@', $l['address'])) ?></span> when the list allows it (Settings), and leave with the link in every message or by writing to <span class="mono"><?= h(str_replace('@', '+unsubscribe@', $l['address'])) ?></span>. After 5 bounces in 30 days a member is switched off.</p>
  </form>
</div>

<?php elseif ($tab === 'held'): ?>
<div class="card mt-3"><h3>Waiting for approval</h3>
  <div class="tablewrap"><table class="t"><thead><tr><th>When</th><th>From</th><th>Subject</th><th>Why</th><th></th></tr></thead><tbody>
  <?php foreach ($held as $m): ?><tr><td class="small"><?= h(ago2((int)$m['created'])) ?></td><td class="mono small"><?= h($m['sender']) ?></td><td><?= h($m['subject'] ?: '(no subject)') ?></td><td class="small"><?= h($m['reason']) ?></td>
    <td class="text-end"><form method="post" style="display:inline-flex;gap:4px"><?= csrf_field() ?><input type="hidden" name="action" value="held"><input type="hidden" name="id" value="<?= (int)$l['id'] ?>"><input type="hidden" name="hid" value="<?= (int)$m['id'] ?>">
      <button class="btn btn-sm p" name="do" value="release">Send to the list</button><button class="btn btn-sm btn-danger-ghost" name="do" value="reject">Reject</button></form></td></tr><?php endforeach; ?>
  <?php if (!$held): ?><tr><td colspan="5" class="text-muted">Nothing waiting.</td></tr><?php endif; ?></tbody></table></div>
  <p class="note mt-2">Moderators also get an email for every held post. A rejected author is told.</p>
</div>

<?php elseif ($tab === 'archive'):
    $q = trim((string)($_GET['q'] ?? ''));
    $ar = db()->prepare('SELECT id, sender, subject, recipients, created FROM list_archive WHERE list_id = ?' . ($q !== '' ? ' AND (subject LIKE ? OR sender LIKE ?)' : '') . ' ORDER BY id DESC LIMIT 300');
    $ar->execute($q !== '' ? [$l['id'], "%$q%", "%$q%"] : [$l['id']]); $ar = $ar->fetchAll(); ?>
<div class="card mt-3"><h3>Archive<span class="grow"></span>
  <form method="get" style="display:flex;gap:6px"><input type="hidden" name="id" value="<?= (int)$l['id'] ?>"><input type="hidden" name="tab" value="archive"><input name="q" value="<?= h($q) ?>" placeholder="Subject or sender" aria-label="Search the archive"><button class="btn btn-sm">Search</button></form></h3>
  <div class="tablewrap"><table class="t"><thead><tr><th>When</th><th>From</th><th>Subject</th><th class="num">Sent to</th></tr></thead><tbody>
  <?php foreach ($ar as $m): ?><tr><td class="small"><?= h(date('d M Y, H:i', (int)$m['created'])) ?></td><td class="mono small"><?= h($m['sender']) ?></td>
    <td><a href="mlists.php?id=<?= (int)$l['id'] ?>&msg=<?= (int)$m['id'] ?>"><?= h($m['subject'] ?: '(no subject)') ?></a></td><td class="num"><?= (int)$m['recipients'] ?></td></tr><?php endforeach; ?>
  <?php if (!$ar): ?><tr><td colspan="4" class="text-muted"><?= $l['s']['archive'] ? 'No posts yet.' : 'The archive is off for this list (Settings).' ?></td></tr><?php endif; ?></tbody></table></div>
</div>

<?php else: $s = $l['s']; ?>
<div class="grid g-2e mt-3">
<form class="card" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="settings"><input type="hidden" name="id" value="<?= (int)$l['id'] ?>">
  <h3>Settings</h3>
  <div class="grid g-2e"><div class="field"><label for="sn">Name</label><input id="sn" name="name" maxlength="120" value="<?= h($l['name']) ?>"></div>
    <div class="field"><label for="sp">Subject prefix</label><input id="sp" name="prefix" maxlength="40" value="<?= h($s['prefix']) ?>" placeholder="[Staff]"></div></div>
  <div class="field mt-2"><label for="sd">Description</label><input id="sd" name="description" maxlength="1000" value="<?= h((string)$l['description']) ?>"></div>
  <div class="field mt-2"><label for="spo">Who may post</label><select id="spo" name="posting"><?php foreach (ML_POSTING as $k => $v): ?><option value="<?= $k ?>" <?= $s['posting'] === $k ? 'selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select></div>
  <div class="grid g-2e mt-2">
    <div class="field"><label for="sf">Sender shown to members</label><select id="sf" name="from_rewrite"><option value="always" <?= $s['from_rewrite'] === 'always' ? 'selected' : '' ?>>"Name via List" from the list address (recommended)</option><option value="never" <?= $s['from_rewrite'] === 'never' ? 'selected' : '' ?>>The author's own address</option></select>
      <small class="note">With the author's address, mail from Gmail, Yahoo or any domain with a strict DMARC policy is rejected or goes to spam at many receivers.</small></div>
    <div class="field"><label for="sr">Replies go to</label><select id="sr" name="reply_to"><option value="sender" <?= $s['reply_to'] === 'sender' ? 'selected' : '' ?>>The author</option><option value="list" <?= $s['reply_to'] === 'list' ? 'selected' : '' ?>>The whole list</option></select></div>
  </div>
  <div class="field mt-2"><label for="sk">Largest message (KB, 0 = no limit)</label><input id="sk" name="maxkb" type="number" min="0" value="<?= (int)((int)$l['maxmsgsize'] / 1024) ?>"></div>
  <label class="small mt-2"><input type="checkbox" name="self_subscribe" value="1" <?= $s['self_subscribe'] ? 'checked' : '' ?>> People may join by email (they confirm with a link first)</label>
  <label class="small mt-1"><input type="checkbox" name="archive" value="1" <?= $s['archive'] ? 'checked' : '' ?>> Keep an archive of posts</label>
  <label class="small mt-1"><input type="checkbox" name="active" value="1" <?= $l['active'] ? 'checked' : '' ?>> List is on (off: mail to it is refused)</label>
  <div class="actions"><button class="btn p" type="submit">Save</button></div>
</form>
<div>
  <div class="card"><h3>Every message to the members carries</h3>
    <ul class="small"><li>its own <b>one-click unsubscribe</b> link (RFC 8058, as Gmail and Yahoo require for bulk mail) and <span class="mono">List-Id</span>/<span class="mono">List-Post</span> headers;</li>
      <li>this server's <b>DKIM signature</b>, and a bounce address per member so failed copies are counted;</li>
      <li><b>no change to the body</b>: attachments and formatting arrive as sent.</li></ul></div>
  <form class="card mt-3" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$l['id'] ?>">
    <h3>Delete the list</h3><p class="small">Deletes the members, waiting posts and the archive. Mail to the address is refused afterwards.</p>
    <div class="field"><label for="dc">Type <span class="mono"><?= h($l['address']) ?></span></label><input id="dc" name="confirm" autocomplete="off"></div>
    <div class="actions"><button class="btn btn-danger" type="submit">Delete</button></div></form>
</div>
</div>
<?php endif; ?>

<?php else: ?>
<div class="card"><h3>Mailing lists</h3>
  <div class="tablewrap"><table class="t"><thead><tr><th>List</th><th>Who may post</th><th class="num">Members</th><th>Waiting</th><th>Last post</th></tr></thead><tbody>
  <?php foreach ($lists as $r): $s = array_merge(ML_DEFAULTS, json_decode((string)$r['settings'], true) ?: []); ?><tr class="<?= $r['active'] ? '' : 'muted' ?>">
    <td><a href="mlists.php?id=<?= (int)$r['id'] ?>"><b><?= h($r['name'] ?: $r['address']) ?></b></a><div class="mono small"><?= h($r['address']) ?></div></td>
    <td class="small"><?= h(['members' => 'members', 'anyone' => 'anyone', 'moderated' => 'moderated', 'announce' => 'moderators only'][$s['posting']] ?? $s['posting']) ?></td>
    <td class="num"><?= (int)$r['members'] ?></td><td><?= $r['held'] ? '<a href="mlists.php?id=' . (int)$r['id'] . '&tab=held">' . pill((int)$r['held'] . ' waiting', 'w') . '</a>' : '' ?></td>
    <td class="small"><?= $r['last_post'] ? h(ago2((int)$r['last_post'])) : '—' ?></td></tr><?php endforeach; ?>
  <?php if (!$lists): ?><tr><td colspan="5" class="text-muted">No mailing lists yet.</td></tr><?php endif; ?></tbody></table></div>
  <p class="note mt-2">For one address that simply delivers to a few colleagues, use an alias (Aliases) instead.</p>
</div>
<form class="card mt-3" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="create">
  <h3>New mailing list</h3>
  <div class="grid g-2e"><div class="field"><label for="nl">Address</label><div style="display:flex;gap:6px;align-items:center"><input id="nl" name="local" required pattern="[a-z0-9]([a-z0-9._\-]*[a-z0-9])?" placeholder="staff">@
      <select name="domain"><?php foreach (domains_all() as $d): if (can_domain($d['domain'])): ?><option><?= h($d['domain']) ?></option><?php endif; endforeach; ?></select></div></div>
    <div class="field"><label for="nn">Name</label><input id="nn" name="name" maxlength="120" placeholder="All staff"></div></div>
  <div class="field mt-2"><label for="nd">Description (optional)</label><input id="nd" name="description" maxlength="1000"></div>
  <div class="field mt-2"><label for="np">Who may post</label><select id="np" name="posting"><?php foreach (ML_POSTING as $k => $v): ?><option value="<?= $k ?>"><?= h($v) ?></option><?php endforeach; ?></select></div>
  <div class="actions"><button class="btn p" type="submit">Create</button></div>
</form>
<?php endif; ?>
<?php layout_end(); ?>
