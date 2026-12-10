<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Allow & block lists (roadmap M-02) for incoming mail: for the whole server, one domain or one mailbox.
 * Stored in emailpanel.sender_lists; gencore-ratelimit-sync writes the map for the Rspamd plugin gencore_lists within
 * a minute. Domain admins manage the lists of their own domains and mailboxes.
 */
require_once __DIR__ . '/layout.php';
require_auth();

const LIST_PATTERN = '/^(@[a-z0-9.-]{1,253}|[a-z0-9._%+=-]{1,64}@[a-z0-9.-]{1,253}|[0-9.]{7,15}(\/\d{1,2})?|[0-9a-f:]{2,39}(\/\d{1,3})?)$/';
$GA = is_global_admin();
$doms = array_values(array_filter(array_column(domains_all(), 'domain'), 'can_domain'));

/** May the signed-in admin manage lists of $owner ('@.', '@dom', 'user@dom')? */
function list_owner_ok(string $owner, bool $ga): bool {
    if ($owner === '@.') return $ga;
    $d = substr((string)strrchr($owner, '@'), 1);
    if ($d === '' || !can_domain($d)) return false;
    return $owner[0] === '@' || (bool)get_mailbox($owner);
}
function list_owner_label(string $o): string { return $o === '@.' ? 'Whole server' : ($o[0] === '@' ? 'Domain ' . substr($o, 1) : $o); }

/** Normalise what the admin typed: an address, a domain (with or without @), an IP or range. '' = not valid. */
function list_pattern(string $p): string {
    $p = strtolower(trim($p));
    if ($p !== '' && !str_contains($p, '@') && !preg_match('/^[0-9a-f:.\/]+$/', $p)) $p = '@' . $p;   // example.com -> @example.com
    if (preg_match('#^([0-9a-f:.]+)(/(\d+))?$#', $p, $m)) {
        if (!filter_var($m[1], FILTER_VALIDATE_IP)) return '';
        $max = str_contains($m[1], ':') ? 128 : 32;
        if (isset($m[3]) && ((int)$m[3] < (str_contains($m[1], ':') ? 16 : 8) || (int)$m[3] > $max)) return '';
    }
    return preg_match(LIST_PATTERN, $p) ? $p : '';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = (string)($_POST['action'] ?? '');
    if ($act === 'add') {
        $scope = (string)($_POST['scope'] ?? 'server');
        $owner = $scope === 'server' ? '@.' : ($scope === 'domain' ? '@' . strtolower(trim((string)($_POST['domain'] ?? ''))) : strtolower(trim((string)($_POST['mailbox'] ?? ''))));
        $kind = ($_POST['kind'] ?? '') === 'allow' ? 'allow' : 'block';
        $note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 200);
        $added = []; $bad = [];
        if (!list_owner_ok($owner, $GA)) flash('danger', 'You cannot change the lists of ' . list_owner_label($owner) . '.');
        else {
            foreach (array_filter(preg_split('/[\s,;]+/', (string)($_POST['patterns'] ?? ''))) as $raw) {
                $p = list_pattern($raw);
                if ($p === '') { $bad[] = $raw; continue; }
                ep_db()->prepare('INSERT INTO sender_lists (owner, kind, pattern, note, created_by) VALUES (?, ?, ?, ?, ?)
                                  ON DUPLICATE KEY UPDATE kind = VALUES(kind), note = VALUES(note), created_by = VALUES(created_by)')
                       ->execute([$owner, $kind, $p, $note, current_user()]);
                $added[] = $p;
            }
            if ($added) audit('list-add', $owner, ['kind' => $kind, 'patterns' => $added], 'ok', ucfirst($kind) . ' list: ' . implode(', ', $added));
            flash($bad ? 'warning' : 'success', ($added ? 'Added to the ' . $kind . ' list of ' . list_owner_label($owner) . ': ' . implode(', ', $added) . '. Active within a minute.' : '')
                . ($bad ? ' Not understood: ' . implode(', ', $bad) . ' (use an address, a domain or an IP).' : ''));
        }
    } elseif ($act === 'delete') {
        $st = ep_db()->prepare('SELECT * FROM sender_lists WHERE id = ?'); $st->execute([(int)($_POST['id'] ?? 0)]); $row = $st->fetch();
        if ($row && list_owner_ok($row['owner'], $GA)) {
            ep_db()->prepare('DELETE FROM sender_lists WHERE id = ?')->execute([$row['id']]);
            audit('list-delete', $row['owner'], ['kind' => $row['kind'], 'pattern' => $row['pattern']], 'ok', 'Removed ' . $row['pattern'] . ' from the ' . $row['kind'] . ' list');
            flash('success', 'Removed ' . $row['pattern'] . '.');
        }
    }
    header('Location: lists.php' . (isset($_GET['q']) ? '?q=' . urlencode((string)$_GET['q']) : '')); exit;
}

$q = strtolower(trim((string)($_GET['q'] ?? '')));
$rows = array_values(array_filter(ep_db()->query('SELECT * FROM sender_lists ORDER BY owner = \'@.\' DESC, owner, kind, pattern')->fetchAll(),
    fn($r) => list_owner_ok($r['owner'], $GA) && ($q === '' || str_contains($r['owner'] . ' ' . $r['pattern'] . ' ' . $r['note'], $q))));
$mailboxes = $doms ? db()->query('SELECT username FROM mailbox WHERE domain IN (' . implode(',', array_map(fn($d) => db()->quote($d), $doms)) . ') ORDER BY username')->fetchAll(PDO::FETCH_COLUMN) : [];

layout_start('Allow & block lists', 'senderlists', ['crumbs' => [['Mail flow', null]],
    'sub' => 'Senders that are always refused, or never treated as spam. For the whole server, one domain or one mailbox.']);
?>
<div class="grid g-2">
  <div class="card flush" style="min-width:0"><h3 style="padding:14px 18px 0">Entries<span class="grow"></span>
      <form method="get" style="display:inline"><input type="search" name="q" value="<?= h($q) ?>" placeholder="Filter" aria-label="Filter the entries" style="width:160px;padding:3px 8px"></form></h3>
    <div class="tablewrap"><table class="t"><thead><tr><th>Sender</th><th>List</th><th>Applies to</th><th class="num">Hits</th><th class="actions-cell"></th></tr></thead><tbody>
    <?php foreach ($rows as $r): ?>
      <tr><td><span class="mono"><?= h($r['pattern']) ?></span><?php if ($r['note'] !== ''): ?><div class="note"><?= h($r['note']) ?></div><?php endif; ?></td>
        <td><?= $r['kind'] === 'block' ? pill('block', 'b') : pill('allow', 'ok') ?></td>
        <td class="small"><?= h(list_owner_label($r['owner'])) ?><div class="note">by <?= h($r['created_by'] ?: '—') ?>, <?= h(date('d M Y', strtotime($r['created']))) ?></div></td>
        <td class="num small"><?= (int)$r['hits'] ?><?php if ($r['last_hit']): ?><div class="note"><?= h(ago2((int)$r['last_hit'])) ?></div><?php endif; ?></td>
        <td class="actions-cell"><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
          <button class="btn btn-xs btn-danger-ghost" type="submit" data-confirm="Remove <?= h($r['pattern']) ?> from the <?= h($r['kind']) ?> list of <?= h(list_owner_label($r['owner'])) ?>?">Remove</button></form></td></tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="5" class="empty"><?= $q !== '' ? 'Nothing matches.' : 'No entries yet.' ?></td></tr><?php endif; ?>
    </tbody></table></div>
  </div>
  <div style="display:flex;flex-direction:column;gap:16px;min-width:0">
    <form class="card" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="add">
      <h3>Add senders</h3>
      <div class="field"><label for="lp">Senders</label><textarea id="lp" name="patterns" rows="3" required class="mono" placeholder="spammer@example.com&#10;@bad-domain.com&#10;203.0.113.0/24"></textarea>
        <small>One per line: an address, a domain (also covers its subdomains) or an IP address or range.</small></div>
      <div class="field mt-2"><label>List</label>
        <div class="seg"><label><input type="radio" name="kind" value="block" checked> Block</label><label><input type="radio" name="kind" value="allow"> Allow</label></div></div>
      <div class="field mt-2"><label for="ls">For</label><select id="ls" name="scope" data-show-scope>
        <?php if ($GA): ?><option value="server">The whole server</option><?php endif; ?>
        <option value="domain">One domain</option><option value="mailbox">One mailbox</option></select></div>
      <div class="field mt-2" data-scope="domain" <?= $GA ? 'hidden' : '' ?>><label for="ld">Domain</label><select id="ld" name="domain"><?php foreach ($doms as $d): ?><option><?= h($d) ?></option><?php endforeach; ?></select></div>
      <div class="field mt-2" data-scope="mailbox" hidden><label for="lm">Mailbox</label><input id="lm" name="mailbox" list="lmb" placeholder="user@<?= h($doms[0] ?? SITE_DOMAIN) ?>"><datalist id="lmb"><?php foreach ($mailboxes as $m): ?><option value="<?= h($m) ?>"><?php endforeach; ?></datalist></div>
      <div class="field mt-2"><label for="ln">Note <span class="note">optional</span></label><input id="ln" name="note" maxlength="200" placeholder="e.g. invoice scam, ticket 1234"></div>
      <div class="actions"><button class="btn p" type="submit">Add</button></div>
    </form>
    <div class="card"><h3>How the lists work</h3>
      <div class="list small">
        <div class="row"><span class="sev b"></span><div><b>Block:</b> the message is refused while it arrives, the sender gets a bounce. If only some recipients block the sender, it goes to Junk.</div></div>
        <div class="row"><span class="sev ok"></span><div><b>Allow:</b> never marked as spam. Address and domain entries only count when the sender is genuine (SPF and DMARC pass); IP entries always. Viruses are still refused.</div></div>
        <div class="row"><span class="sev i"></span><div><b>Forwarding hosts:</b> if another server forwards mail to you (an old provider, a scanner, a web form relay), allow its IP address for the whole server so its forwarded spam is not held against it.</div></div>
        <div class="row"><span class="sev n"></span><div>A mailbox's own list wins over its domain's, and the domain's over the whole server's.</div></div>
      </div></div>
  </div>
</div>
<script>
(function () {
  var s = document.querySelector('[data-show-scope]');
  function upd() { document.querySelectorAll('[data-scope]').forEach(function (e) { e.hidden = e.dataset.scope !== s.value; }); }
  s.addEventListener('change', upd); upd();
})();
</script>
<?php layout_end(); ?>
