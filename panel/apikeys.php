<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * API & webhooks (roadmap I-03): REST API keys with scopes (api-v1.php) and webhooks for alert events
 * (gencore-webhooks). Global admins only. A key's secret is shown once; only its SHA-256 is kept.
 */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/controller-lib.php';
require_auth();
require_global();

const AK_SCOPES = [
    'domains:read' => 'List domains',
    'mailboxes:read' => 'List and read mailboxes',
    'mailboxes:write' => 'Create mailboxes; change name, quota, password, on/off',
    'forwardings:read' => 'List forwardings and aliases',
    'stats:read' => 'Mail counts of the last 24 hours',
    'maillog:read' => 'Search the mail log',
    'dlp:read' => 'Read data protection incidents',
];
$new = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = (string)($_POST['action'] ?? '');
    try {
        if ($act === 'key-add') {
            $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 120);
            if ($name === '') throw new RuntimeException('Give the key a name, for example "HR system".');
            $scopes = array_values(array_intersect(array_keys(AK_SCOPES), (array)($_POST['scopes'] ?? [])));
            if (!$scopes) throw new RuntimeException('Choose at least one thing the key may do.');
            $dom = strtolower(trim((string)($_POST['domain'] ?? '')));
            if ($dom !== '' && !get_domain($dom)) throw new RuntimeException('That domain is not on this server.');
            $days = (int)($_POST['days'] ?? 0);
            $prefix = substr(bin2hex(random_bytes(4)), 0, 8);
            $secret = '';
            $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
            for ($i = 0; $i < 40; $i++) $secret .= $abc[random_int(0, strlen($abc) - 1)];
            ep_db()->prepare('INSERT INTO api_keys (name, prefix, hash, scopes, domain, created_by, created, expires) VALUES (?, ?, ?, ?, ?, ?, UNIX_TIMESTAMP(), ?)')
                ->execute([$name, $prefix, hash('sha256', $secret), json_encode($scopes), $dom, current_user(), $days > 0 ? time() + $days * 86400 : 0]);
            audit('api-key-create', $name, ['scopes' => $scopes, 'domain' => $dom, 'days' => $days], 'ok', 'API key created');
            $new = ['name' => $name, 'key' => "gck_{$prefix}_{$secret}"];
        } elseif ($act === 'key-revoke') {
            $id = (int)($_POST['id'] ?? 0);
            ep_db()->prepare('UPDATE api_keys SET revoked = 1 WHERE id = ?')->execute([$id]);
            audit('api-key-revoke', (string)$id, [], 'ok', 'API key revoked');
            flash('success', 'Revoked: the key stops working at once.');
        } elseif ($act === 'hook-add') {
            $url = trim((string)($_POST['url'] ?? ''));
            if (!preg_match('#^https?://[^\s/$.?#][^\s]*$#i', $url) || strlen($url) > 500) throw new RuntimeException('Enter the full address, starting with https://');
            $kinds = trim((string)($_POST['kinds'] ?? '*')) ?: '*';
            if ($kinds !== '*' && !preg_match('/^[a-z0-9_-]+(\s*,\s*[a-z0-9_-]+)*$/', $kinds)) throw new RuntimeException('Kinds: * or a comma list such as dlp, health, import.');
            $sev = in_array($_POST['sev'] ?? '', ['info', 'medium', 'high'], true) ? $_POST['sev'] : 'medium';
            $sec = bin2hex(random_bytes(24));
            ep_db()->prepare('INSERT INTO webhooks (url, kinds, min_severity, secret, created_by, created) VALUES (?, ?, ?, ?, ?, UNIX_TIMESTAMP())')
                ->execute([$url, preg_replace('/\s+/', '', $kinds), $sev, $sec, current_user()]);
            audit('webhook-create', $url, ['kinds' => $kinds, 'min_severity' => $sev], 'ok', 'Webhook added');
            flash('success', 'Added. Its signing secret is shown in the list; events from now on are sent within a minute.');
        } elseif ($act === 'hook-del' || $act === 'hook-toggle') {
            $id = (int)($_POST['id'] ?? 0);
            if ($act === 'hook-del') ep_db()->prepare('DELETE FROM webhooks WHERE id = ?')->execute([$id]);
            else ep_db()->prepare('UPDATE webhooks SET enabled = 1 - enabled WHERE id = ?')->execute([$id]);
            audit('webhook-' . ($act === 'hook-del' ? 'delete' : 'toggle'), (string)$id, [], 'ok', 'Webhook ' . ($act === 'hook-del' ? 'deleted' : 'switched on/off'));
        } elseif ($act === 'hook-test') {
            $r = controller_json('webhooks', ['test', (string)(int)($_POST['id'] ?? 0)]);
            audit('webhook-test', (string)(int)($_POST['id'] ?? 0), $r, !empty($r['ok']) ? 'ok' : 'failed', 'Webhook test');
            flash(!empty($r['ok']) ? 'success' : 'danger', !empty($r['ok']) ? 'The test event was accepted (' . ($r['status'] ?? '') . ').' : 'The test event failed: ' . ($r['status'] ?? $r['error'] ?? 'unknown error'));
        }
    } catch (RuntimeException $e) {
        flash('danger', $e->getMessage());
    } catch (PDOException $e) {
        flash('danger', 'The API tables are missing: run the database migrations (0015).');
    }
    if ($new === null) { header('Location: apikeys.php'); exit; }
}

try {
    $keys = ep_db()->query('SELECT * FROM api_keys ORDER BY revoked, id DESC')->fetchAll();
    $hooks = ep_db()->query('SELECT * FROM webhooks ORDER BY id')->fetchAll();
} catch (PDOException $e) { $keys = null; }
$base = 'https://' . SITE_HOST . '/admin/api-v1.php';

layout_start('API & webhooks', 'apikeys', ['crumbs' => [['Administration', null]],
    'sub' => 'Let other systems (HR, help desk, monitoring) manage mailboxes and receive alerts.']);
?>
<?php if ($keys === null): ?><div class="alert alert-danger">The API tables are missing: run the database migrations (0015).</div><?php layout_end(); exit; endif; ?>
<?php if ($new): ?>
<div class="alert alert-success"><b>Key "<?= h($new['name']) ?>" created.</b> Copy it now: it is not shown again.
  <div class="mono mt-2" style="font-size:13px;word-break:break-all;user-select:all;background:var(--tblr-bg-surface);padding:8px;border-radius:6px"><?= h($new['key']) ?></div></div>
<?php endif; ?>
<div class="card"><h3>API keys</h3>
  <div class="tablewrap"><table class="t"><thead><tr><th>Name</th><th>May</th><th>Last used</th><th></th></tr></thead><tbody>
  <?php foreach ($keys as $k): $sc = json_decode($k['scopes'], true) ?: []; $exp = (int)$k['expires'] && (int)$k['expires'] < time(); ?>
    <tr class="<?= $k['revoked'] || $exp ? 'muted' : '' ?>"><td><b><?= h($k['name']) ?></b><div class="note mono">gck_<?= h($k['prefix']) ?>_…</div><?= $k['domain'] !== '' ? '<div class="note">only ' . h($k['domain']) . '</div>' : '' ?></td>
      <td class="small"><?= h(implode(', ', $sc)) ?></td>
      <td class="small"><?= $k['last_used'] ? h(ago2((int)$k['last_used'])) . ' · ' . h($k['last_ip']) : 'never' ?><div class="note"><?= $k['revoked'] ? 'revoked' : ($exp ? 'expired' : ((int)$k['expires'] ? 'expires ' . h(date('d M Y', (int)$k['expires'])) : 'no expiry')) ?> · by <?= h($k['created_by']) ?></div></td>
      <td class="actions-cell"><?php if (!$k['revoked']): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="key-revoke"><input type="hidden" name="id" value="<?= (int)$k['id'] ?>"><button class="btn btn-xs btn-danger-ghost" type="submit" data-confirm="Revoke the key &quot;<?= h($k['name']) ?>&quot;? Systems using it stop working.">Revoke</button></form><?php endif; ?></td></tr>
  <?php endforeach; ?>
  <?php if (!$keys): ?><tr><td colspan="4" class="text-muted">No keys yet.</td></tr><?php endif; ?></tbody></table></div>
  <form method="post" class="mt-3"><?= csrf_field() ?><input type="hidden" name="action" value="key-add">
    <h4 style="font-size:14px">New key</h4>
    <div class="grid g-2e"><div class="field"><label for="kn">Name</label><input id="kn" name="name" required maxlength="120" placeholder="HR system"></div>
      <div class="field"><label for="kd">Only this domain (optional)</label><select id="kd" name="domain"><option value="">every domain</option><?php foreach (domains_all() as $d): ?><option><?= h($d['domain']) ?></option><?php endforeach; ?></select></div></div>
    <div class="mt-2" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:4px"><?php foreach (AK_SCOPES as $s => $l): ?><label class="small"><input type="checkbox" name="scopes[]" value="<?= h($s) ?>" <?= str_ends_with($s, ':read') && $s !== 'dlp:read' && $s !== 'maillog:read' ? 'checked' : '' ?>> <span class="mono"><?= h($s) ?></span> · <?= h($l) ?></label><?php endforeach; ?></div>
    <div class="field mt-2" style="max-width:220px"><label for="ke">Expires after (days, 0 = never)</label><input id="ke" name="days" type="number" min="0" max="3650" value="365"></div>
    <div class="actions"><button class="btn p" type="submit">Create key</button></div>
  </form>
</div>
<div class="card mt-3"><h3>How to call it</h3>
  <p class="small">The API is reachable only from the admin networks (the same as this panel). Send the key as a bearer token; the path goes in <span class="mono">r</span>. Full description: <a href="api-v1.php?r=/v1/openapi.json" target="_blank" rel="noopener">OpenAPI spec</a>.</p>
  <pre class="mono" style="font-size:12px;white-space:pre-wrap;padding:10px;border:1px solid var(--tblr-border-color);border-radius:8px">curl -H "Authorization: Bearer gck_…" "<?= h($base) ?>?r=/v1/mailboxes&amp;domain=<?= h(SITE_DOMAIN) ?>"

curl -X POST -H "Authorization: Bearer gck_…" -H "Content-Type: application/json" \
     -d '{"email":"new.person@<?= h(SITE_DOMAIN) ?>","name":"New Person","quota_mb":2048}' "<?= h($base) ?>?r=/v1/mailboxes"

curl -X PATCH -H "Authorization: Bearer gck_…" -H "Content-Type: application/json" \
     -d '{"active":false}' "<?= h($base) ?>?r=/v1/mailboxes/new.person@<?= h(SITE_DOMAIN) ?>"</pre>
  <p class="note">Every change made with a key is in the audit log as <span class="mono">api:&lt;key name&gt;</span>.</p>
</div>
<div class="card mt-3"><h3>Webhooks</h3>
  <p class="small">Alerts (the same events as Security → Alerts) are posted as JSON to these addresses within a minute. Each request is signed: <span class="mono">X-GenCore-Signature: sha256=HMAC-SHA256(secret, body)</span>.</p>
  <div class="tablewrap"><table class="t"><thead><tr><th>Address</th><th>Sends</th><th>Last result</th><th></th></tr></thead><tbody>
  <?php foreach ($hooks as $w): ?><tr class="<?= $w['enabled'] ? '' : 'muted' ?>"><td class="small wrapany"><?= h($w['url']) ?><details><summary class="note">signing secret</summary><span class="mono note" style="user-select:all"><?= h($w['secret']) ?></span></details></td>
    <td class="small"><?= $w['kinds'] === '*' ? 'all kinds' : h($w['kinds']) ?>, <?= h($w['min_severity']) ?> and up</td>
    <td class="small"><?= $w['last_ts'] ? h($w['last_status']) . ' · ' . h(ago2((int)$w['last_ts'])) : '—' ?></td>
    <td class="actions-cell"><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="hook-test"><input type="hidden" name="id" value="<?= (int)$w['id'] ?>"><button class="btn btn-xs btn-ghost" type="submit">Test</button></form>
      <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="hook-toggle"><input type="hidden" name="id" value="<?= (int)$w['id'] ?>"><button class="btn btn-xs btn-ghost" type="submit"><?= $w['enabled'] ? 'Turn off' : 'Turn on' ?></button></form>
      <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="hook-del"><input type="hidden" name="id" value="<?= (int)$w['id'] ?>"><button class="btn btn-xs btn-danger-ghost" type="submit" data-confirm="Delete this webhook?">Delete</button></form></td></tr><?php endforeach; ?>
  <?php if (!$hooks): ?><tr><td colspan="4" class="text-muted">No webhooks.</td></tr><?php endif; ?></tbody></table></div>
  <form method="post" class="mt-2" style="display:flex;gap:8px;flex-wrap:wrap;align-items:end"><?= csrf_field() ?><input type="hidden" name="action" value="hook-add">
    <div class="field" style="flex:2;min-width:260px"><label for="wu">Address</label><input id="wu" name="url" required placeholder="https://hooks.example.com/gencore"></div>
    <div class="field"><label for="wk">Kinds</label><input id="wk" name="kinds" value="*" placeholder="* or dlp, health"></div>
    <div class="field"><label for="ws">From severity</label><select id="ws" name="sev"><option value="info">info</option><option value="medium" selected>medium</option><option value="high">high</option></select></div>
    <button class="btn p" type="submit">Add</button></form>
</div>
<?php layout_end(); ?>
