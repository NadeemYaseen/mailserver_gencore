<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * DKIM keys (roadmap M-08): one signing key per domain, a live check that DNS publishes it, and safe rotation:
 * make a new key under a new selector, publish it, switch when DNS shows it, remove the old one later.
 * Keys are handled by config/sbin/gencore-dkim through gencore-controller.
 */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/controller-lib.php';
require_auth();

function dkim_dns(string $d, string $sel): array {
    $r = @dns_get_record("$sel._domainkey.$d", DNS_TXT) ?: [];
    return array_map(fn($x) => preg_replace('/\s+/', '', (string)($x['txt'] ?? implode('', $x['entries'] ?? []))), $r);
}
function dkim_published(string $d, string $sel, string $record): bool {
    $want = preg_replace('/\s+/', '', $record);
    return $want !== '' && in_array($want, dkim_dns($d, $sel), true);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $d = strtolower((string)($_POST['domain'] ?? '')); $sel = (string)($_POST['selector'] ?? ''); $act = (string)($_POST['action'] ?? '');
    if (!in_array($d, array_column(domains_all(), 'domain'), true)) { flash('danger', 'Unknown domain.'); header('Location: dkim.php'); exit; }
    if ($act === 'create' || $act === 'rotate') {
        $sel = $act === 'create' ? 'dkim' : 'gc' . date('Ym');
        $list = controller_json('dkim', ['list'])['domains'][$d]['keys'] ?? [];
        $have = array_column($list, 'selector'); $n = 1; $base = $sel;
        while (in_array($sel, $have, true)) $sel = $base . '-' . (++$n);
        $r = controller_json('dkim', ['create', $d, $sel, (string)(int)($_POST['bits'] ?? 2048)]);
        audit('dkim-create', $d, ['selector' => $sel], !empty($r['ok']) ? 'ok' : 'failed', !empty($r['ok']) ? "DKIM key $sel created" : (string)($r['error'] ?? ''));
        flash(!empty($r['ok']) ? 'success' : 'danger', !empty($r['ok']) ? "Key \"$sel\" created. Publish its DNS record" . ($act === 'rotate' ? ', then switch to it when the check turns green.' : '; mail is signed with it already.') : 'Could not create the key: ' . ($r['error'] ?? ''));
    } elseif ($act === 'activate') {
        $r = controller_json('dkim', ['activate', $d, $sel]);
        audit('dkim-activate', $d, ['selector' => $sel], !empty($r['ok']) ? 'ok' : 'failed', "Signing with DKIM key $sel");
        flash(!empty($r['ok']) ? 'success' : 'danger', !empty($r['ok']) ? "Mail from $d is now signed with \"$sel\" (within a minute). Keep the old record in DNS for a week, then remove the old key." : 'Could not switch: ' . ($r['error'] ?? ''));
    } elseif ($act === 'delete') {
        $r = controller_json('dkim', ['delete', $d, $sel]);
        audit('dkim-delete', $d, ['selector' => $sel], !empty($r['ok']) ? 'ok' : 'failed', "DKIM key $sel removed");
        flash(!empty($r['ok']) ? 'success' : 'danger', !empty($r['ok']) ? "Key \"$sel\" removed. You can delete its DNS record ($sel._domainkey.$d)." : 'Could not remove: ' . ($r['error'] ?? ''));
    }
    header('Location: dkim.php#d-' . urlencode($d)); exit;
}

$info = controller_json('dkim', ['list']);
$keys = $info['domains'] ?? [];
$domains = array_column(domains_all(), 'domain');
layout_start('DKIM keys', 'dkim', ['crumbs' => [['Security', null]],
    'sub' => 'Every domain signs its outgoing mail, so receivers can tell it really comes from you. The public half of each key must be in DNS.']);
?>
<?php if (empty($info['ok'])): ?><div class="alert alert-danger"><?= h((string)($info['error'] ?? 'The DKIM helper is not available.')) ?></div><?php endif; ?>
<div style="display:flex;flex-direction:column;gap:16px">
<?php foreach ($domains as $d): $k = $keys[$d] ?? ['active' => 'dkim', 'keys' => []]; $active = $k['active']; ?>
  <div class="card" id="d-<?= h($d) ?>"><h3><?= h($d) ?><span class="grow"></span>
    <?php if (!$k['keys']): ?><?= pill('no key: mail is not signed', 'b') ?><?php endif; ?></h3>
    <?php if (!$k['keys']): ?>
      <p class="small">This domain has no DKIM key yet. Mail from it is not signed, so it is more likely to land in spam.</p>
      <form method="post" class="actions"><?= csrf_field() ?><input type="hidden" name="domain" value="<?= h($d) ?>"><input type="hidden" name="action" value="create"><button class="btn p" type="submit">Create a key</button></form>
    <?php else: ?>
    <div class="tablewrap"><table class="t"><thead><tr><th>Selector</th><th>Status</th><th>DNS</th><th>Created</th><th class="actions-cell"></th></tr></thead><tbody>
    <?php usort($k['keys'], fn($a, $b) => ($b['selector'] === $active) <=> ($a['selector'] === $active) ?: $b['created'] <=> $a['created']);
      foreach ($k['keys'] as $key): $sel = $key['selector']; $on = $sel === $active; $pub = dkim_published($d, $sel, $key['record']); ?>
      <tr><td class="mono"><?= h($sel) ?><div class="note"><?= (int)$key['bits'] ?> bit</div></td>
        <td><?= $on ? pill('signing', 'ok') : ($key['created'] > time() - 30 * 86400 ? pill('new, not used yet', 'i') : pill('old', 'n')) ?></td>
        <td><?= $pub ? pill('published', 'ok') : pill($on ? 'missing in DNS' : 'not published yet', $on ? 'b' : 'w') ?></td>
        <td class="small nowrap"><?= h(date('d M Y', (int)$key['created'])) ?></td>
        <td class="actions-cell nowrap">
          <?php if (!$on): ?><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="domain" value="<?= h($d) ?>"><input type="hidden" name="selector" value="<?= h($sel) ?>">
            <button class="btn btn-xs <?= $pub ? 'p' : '' ?>" type="submit" name="action" value="activate" <?= $pub ? '' : 'disabled title="Publish its DNS record first"' ?>>Switch to this key</button>
            <button class="btn btn-xs btn-danger-ghost" type="submit" name="action" value="delete" data-confirm="Remove the DKIM key <?= h($sel) ?> of <?= h($d) ?>? Mail already signed with it can no longer be checked once its DNS record is gone too.">Remove</button></form><?php endif; ?></td></tr>
      <?php if (!$pub): ?><tr><td colspan="5" style="background:var(--surface-2)"><div class="small"><b>Publish this TXT record</b> at your DNS provider:</div>
        <div class="kv mono small" style="user-select:all;word-break:break-all"><?= h("$sel._domainkey.$d") ?> TXT "<?= h($key['record']) ?>"</div>
        <?php $now = dkim_dns($d, $sel); if ($now): ?><div class="note">DNS has a different value now: <?= h(substr($now[0], 0, 80)) ?>…</div><?php endif; ?></td></tr><?php endif; ?>
    <?php endforeach; ?>
    </tbody></table></div>
    <form method="post" class="actions"><?= csrf_field() ?><input type="hidden" name="domain" value="<?= h($d) ?>"><input type="hidden" name="action" value="rotate">
      <button class="btn" type="submit" data-confirm="Make a new key for <?= h($d) ?>? Nothing changes until you publish its record and switch to it.">Rotate: make a new key</button>
      <span class="note">Rotate once a year or when a key may have leaked. The old key keeps working until you switch.</span></form>
    <?php endif; ?>
  </div>
<?php endforeach; ?>
<?php if (!$domains): ?><div class="card empty">No domains yet.</div><?php endif; ?>
</div>
<?php layout_end(); ?>
