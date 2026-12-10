<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Spam filter (roadmap M-03 + M-13): how much mail the filter catches, how much it has learned from users' Junk /
 * Not junk moves, and the score thresholds for the whole server, one domain or one mailbox.
 * Thresholds live in emailpanel.spam_settings; gencore-ratelimit-sync writes the map for the Rspamd plugin gencore_spam
 * within a minute. Counters come from Rspamd through gencore-controller (helper gencore-spam).
 */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/controller-lib.php';
require_auth();

$GA = is_global_admin();
$doms = array_values(array_filter(array_column(domains_all(), 'domain'), 'can_domain'));

function spam_owner_ok(string $owner, bool $ga): bool {
    if ($owner === '@.') return $ga;
    $d = substr((string)strrchr($owner, '@'), 1);
    if ($d === '' || !can_domain($d)) return false;
    return $owner[0] === '@' || (bool)get_mailbox($owner);
}
function spam_owner_label(string $o): string { return $o === '@.' ? 'Whole server' : ($o[0] === '@' ? 'Domain ' . substr($o, 1) : $o); }
/** '' = inherit, else a score 1..100 with one decimal; false = not a number */
function spam_score(string $v): string|false|null {
    $v = trim(str_replace(',', '.', $v));
    if ($v === '') return null;
    return is_numeric($v) && (float)$v >= 1 && (float)$v <= 100 ? number_format((float)$v, 1, '.', '') : false;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = (string)($_POST['action'] ?? '');
    if ($act === 'save') {
        $scope = (string)($_POST['scope'] ?? 'server');
        $owner = $scope === 'server' ? '@.' : ($scope === 'domain' ? '@' . strtolower(trim((string)($_POST['domain'] ?? ''))) : strtolower(trim((string)($_POST['mailbox'] ?? ''))));
        $junk = spam_score((string)($_POST['junk'] ?? '')); $rej = spam_score((string)($_POST['reject'] ?? ''));
        if (!spam_owner_ok($owner, $GA)) flash('danger', 'You cannot change the spam filter of ' . spam_owner_label($owner) . '.');
        elseif ($junk === false || $rej === false) flash('danger', 'Scores are numbers from 1 to 100 (or empty to inherit).');
        elseif ($junk !== null && $rej !== null && (float)$junk >= (float)$rej) flash('danger', 'The Junk score must be lower than the refuse score.');
        elseif ($junk === null && $rej === null) {
            ep_db()->prepare('DELETE FROM spam_settings WHERE owner = ?')->execute([$owner]);
            audit('spam-thresholds', $owner, [], 'ok', 'Spam thresholds back to inherited');
            flash('success', spam_owner_label($owner) . ' uses the inherited thresholds again.');
        } else {
            ep_db()->prepare('INSERT INTO spam_settings (owner, junk_score, reject_score, updated_by) VALUES (?, ?, ?, ?)
                              ON DUPLICATE KEY UPDATE junk_score = VALUES(junk_score), reject_score = VALUES(reject_score), updated_by = VALUES(updated_by)')
                   ->execute([$owner, $junk, $rej, current_user()]);
            audit('spam-thresholds', $owner, ['junk' => $junk, 'reject' => $rej], 'ok', 'Spam thresholds: Junk ' . ($junk ?? 'inherit') . ', refuse ' . ($rej ?? 'inherit'));
            flash('success', 'Saved for ' . spam_owner_label($owner) . '. Active within a minute.');
        }
    } elseif ($act === 'delete') {
        $owner = (string)($_POST['owner'] ?? '');
        if (spam_owner_ok($owner, $GA)) {
            ep_db()->prepare('DELETE FROM spam_settings WHERE owner = ?')->execute([$owner]);
            audit('spam-thresholds', $owner, [], 'ok', 'Spam thresholds back to inherited');
            flash('success', spam_owner_label($owner) . ' uses the inherited thresholds again.');
        }
    } elseif ($act === 'bec' && $GA) {   // S-04
        $f = fn($k, $d) => (string)max(0, min(30, round((float)str_replace(',', '.', (string)($_POST[$k] ?? $d)), 1)));
        $vals = ['bec_on' => !empty($_POST['bec_on']) ? '1' : '0', 'bec_names_on' => !empty($_POST['bec_names_on']) ? '1' : '0',
            'bec_lookalike' => $f('bec_lookalike', 6), 'bec_names' => $f('bec_names', 3)];
        foreach ($vals as $k => $v) ep_setting_set($k, $v);
        audit('spam-bec', SITE_HOST, $vals, 'ok', 'Impersonation checks saved');
        flash('success', 'Saved. The mail server uses it within a minute.');
    }
    header('Location: spam.php'); exit;
}

$st = controller_json('spam', ['stat']);
$thr = $st['thresholds'] ?? [];
$def = ['junk' => (float)($thr['add_header'] ?? 6), 'reject' => (float)($thr['reject'] ?? 15)];
$rows = [];
try { $rows = array_values(array_filter(ep_db()->query("SELECT * FROM spam_settings ORDER BY owner = '@.' DESC, owner")->fetchAll(), fn($r) => spam_owner_ok($r['owner'], $GA))); }
catch (PDOException $e) { /* migration 0003 not applied yet */ }
$server = null; foreach ($rows as $r) if ($r['owner'] === '@.') $server = $r;
$eff = ['junk' => $server && $server['junk_score'] !== null ? (float)$server['junk_score'] : $def['junk'], 'reject' => $server && $server['reject_score'] !== null ? (float)$server['reject_score'] : $def['reject']];
$mailboxes = $doms ? db()->query('SELECT username FROM mailbox WHERE domain IN (' . implode(',', array_map(fn($d) => db()->quote($d), $doms)) . ') ORDER BY username')->fetchAll(PDO::FETCH_COLUMN) : [];
$n = fn($k) => (int)($st['actions'][$k] ?? 0);
$scanned = (int)($st['scanned'] ?? 0); $pct = fn($v) => $scanned ? round($v / $scanned * 100, 1) . '%' : '—';
$ls = (int)($st['learned_spam'] ?? 0); $lh = (int)($st['learned_ham'] ?? 0);
$fmt = fn($v) => rtrim(rtrim(number_format((float)$v, 1, '.', ''), '0'), '.');

layout_start('Spam filter', 'spam', ['crumbs' => [['Mail flow', null]],
    'sub' => 'Every incoming message gets a spam score. Above the Junk score it is filed in Junk; above the refuse score it is not accepted at all.']);
?>
<?php if (empty($st['ok'])): ?><div class="alert alert-warning">Counters not available: <?= h((string)($st['error'] ?? 'the filter does not answer')) ?></div>
<?php elseif (empty($st['thresholds_active'])): ?><div class="alert alert-warning">The filter on this server does not have the GenCore threshold plugin yet: changes below are saved but only take effect once it is installed (update GenCore).</div><?php endif; ?>
<div class="kpis">
  <div class="card kpi"><div class="l">Checked</div><div class="v"><?= number_format($scanned) ?></div><div class="s">messages since the filter started</div></div>
  <div class="card kpi"><div class="l"><span class="dot w"></span>To Junk</div><div class="v"><?= number_format($n('add header') + $n('rewrite subject')) ?></div><div class="s"><?= $pct($n('add header') + $n('rewrite subject')) ?> of checked</div></div>
  <div class="card kpi"><div class="l"><span class="dot b"></span>Refused</div><div class="v"><?= number_format($n('reject')) ?></div><div class="s"><?= $pct($n('reject')) ?>, plus <?= number_format($n('soft reject') + $n('greylist')) ?> delayed</div></div>
  <div class="card kpi"><div class="l"><span class="dot"></span>Learned from users</div><div class="v"><?= number_format($ls + $lh) ?></div><div class="s"><?= number_format($ls) ?> junk · <?= number_format($lh) ?> not junk</div></div>
</div>
<div class="grid g-2">
  <div style="display:flex;flex-direction:column;gap:16px;min-width:0">
    <div class="card flush"><h3 style="padding:14px 18px 0">Thresholds</h3>
      <div class="tablewrap"><table class="t"><thead><tr><th>For</th><th class="num">Junk at</th><th class="num">Refuse at</th><th class="actions-cell"></th></tr></thead><tbody>
        <?php if (!$server): ?><tr><td><b>Whole server</b><div class="note">built-in default</div></td><td class="num"><?= h($fmt($def['junk'])) ?></td><td class="num"><?= h($fmt($def['reject'])) ?></td><td></td></tr><?php endif; ?>
        <?php foreach ($rows as $r): ?>
          <tr><td><?= $r['owner'] === '@.' ? '<b>Whole server</b>' : h(spam_owner_label($r['owner'])) ?><div class="note">by <?= h($r['updated_by'] ?: '—') ?>, <?= h(date('d M Y', strtotime($r['updated']))) ?></div></td>
            <td class="num"><?= $r['junk_score'] !== null ? h($fmt($r['junk_score'])) : '<span class="note">inherit</span>' ?></td>
            <td class="num"><?= $r['reject_score'] !== null ? h($fmt($r['reject_score'])) : '<span class="note">inherit</span>' ?></td>
            <td class="actions-cell"><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="owner" value="<?= h($r['owner']) ?>">
              <button class="btn btn-xs btn-danger-ghost" type="submit" data-confirm="<?= h(spam_owner_label($r['owner'])) ?>: go back to the inherited thresholds?"><?= $r['owner'] === '@.' ? 'Reset' : 'Remove' ?></button></form></td></tr>
        <?php endforeach; ?>
      </tbody></table></div></div>
    <div class="card"><h3>Teaching the filter</h3>
      <div class="list small">
        <div class="row"><span class="sev w"></span><div>When someone moves a message <b>into Junk</b> (or uses “Report junk” in the webmail), the filter learns it is spam. Moving it <b>out of Junk</b> teaches it is not.</div></div>
        <div class="row"><span class="sev n"></span><div>It works in every mail app (phones, Outlook, Thunderbird), not only the webmail. Each message counts once.</div></div>
        <div class="row"><span class="sev <?= $ls >= 200 && $lh >= 200 ? 'ok' : 'i' ?>"></span><div><?= $ls >= 200 && $lh >= 200 ? 'The filter has learned enough and uses what it learned on new mail.' : 'The filter starts using what it learned after 200 junk and 200 good messages (now ' . $ls . ' and ' . $lh . ').' ?></div></div>
      </div></div>
  </div>
  <form class="card" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="save">
    <h3>Change thresholds</h3>
    <div class="field"><label for="ss">For</label><select id="ss" name="scope" data-show-scope>
      <?php if ($GA): ?><option value="server">The whole server</option><?php endif; ?>
      <option value="domain">One domain</option><option value="mailbox">One mailbox</option></select></div>
    <div class="field mt-2" data-scope="domain" <?= $GA ? 'hidden' : '' ?>><label for="sd">Domain</label><select id="sd" name="domain"><?php foreach ($doms as $d): ?><option><?= h($d) ?></option><?php endforeach; ?></select></div>
    <div class="field mt-2" data-scope="mailbox" hidden><label for="sm">Mailbox</label><input id="sm" name="mailbox" list="smb" placeholder="user@<?= h($doms[0] ?? SITE_DOMAIN) ?>"><datalist id="smb"><?php foreach ($mailboxes as $m): ?><option value="<?= h($m) ?>"><?php endforeach; ?></datalist></div>
    <div class="grid g-2e mt-2">
      <div class="field"><label for="sj">File in Junk from score</label><input id="sj" name="junk" inputmode="decimal" placeholder="inherit (<?= h($fmt($eff['junk'])) ?>)"></div>
      <div class="field"><label for="sr">Refuse from score</label><input id="sr" name="reject" inputmode="decimal" placeholder="inherit (<?= h($fmt($eff['reject'])) ?>)"></div>
    </div>
    <small class="note">Lower = stricter. Typical: Junk 5–7, refuse 12–20. Leave both empty to inherit from the domain, then the server. A message for several recipients uses the most lenient of their settings.</small>
    <div class="actions"><button class="btn p" type="submit">Save</button></div>
  </form>
</div>
<?php if ($GA): ?>
<form class="card mt-3" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="bec">
  <h3>Impersonation (fake invoices, fake bosses)</h3>
  <p class="small">Fraudsters register names like <span class="mono"><?= h(preg_replace('/m/', 'rn', SITE_DOMAIN, 1)) ?></span> or put a colleague's name on a Gmail address, then ask for a payment or patient records. These checks add to the spam score of mail from outside; the default scores send it to Junk (look-alike domain) or make it more likely to go there (a colleague's name).</p>
  <div class="grid g-2e">
    <div><label class="small"><input type="checkbox" name="bec_on" value="1" <?= ep_setting('bec_on', '1') === '1' ? 'checked' : '' ?>> Look-alike domains</label>
      <div class="note">One or two letters changed, look-alike letters (rn for m, 1 for l), or our name inside another domain.</div>
      <div class="field mt-1" style="max-width:160px"><label for="bl">Score</label><input id="bl" name="bec_lookalike" type="number" step="0.5" min="0" max="30" value="<?= h(ep_setting('bec_lookalike', '6')) ?>"></div></div>
    <div><label class="small"><input type="checkbox" name="bec_names_on" value="1" <?= ep_setting('bec_names_on', '1') === '1' ? 'checked' : '' ?>> Colleague's name on an outside address</label>
      <div class="note">The sender's display name is the full name of one of our mailboxes, but the address is not ours.</div>
      <div class="field mt-1" style="max-width:160px"><label for="bn">Score</label><input id="bn" name="bec_names" type="number" step="0.5" min="0" max="30" value="<?= h(ep_setting('bec_names', '3')) ?>"></div></div>
  </div>
  <?php if (!is_file('/etc/rspamd/lua.local.d/gencore_bec.lua') && (string)getenv('GENCORE_SERVICE') === ''): ?><div class="alert alert-warning small mt-2">Not switched on in this server's spam filter yet (Rspamd plugin gencore_bec). The settings are saved and used once it is.</div><?php endif; ?>
  <div class="actions"><button class="btn p" type="submit">Save</button></div>
</form>
<?php endif; ?>
<script>
(function () {
  var s = document.querySelector('[data-show-scope]');
  function upd() { document.querySelectorAll('[data-scope]').forEach(function (e) { e.hidden = e.dataset.scope !== s.value; }); }
  s.addEventListener('change', upd); upd();
})();
</script>
<?php layout_end(); ?>
