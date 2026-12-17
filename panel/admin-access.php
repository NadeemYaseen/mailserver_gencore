<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Admin access: which addresses may open the admin panel (/admin). The same list as the setup wizard's "Admin access"
 * step and `./gencore admin-allow` on the server (settings volume, applied by nginx in the web container through the
 * controller). Super admins only. Saving a list that leaves out the address you are using needs a confirmation.
 */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/controller-lib.php';
require_auth();
require_super();

const AA_DEFAULT = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'];

$st = controller_json('setup', ['status']);
$docker = ($st['mode'] ?? '') === 'docker';
$me = client_ip();
// the wizard's list (settings volume) wins over ADMIN_ALLOW in .env, as in the web container
$nets = $st['admin_allow'] ?? [];
$source = 'the setup wizard or this page';
if (!$nets) {
    $nets = array_values(array_filter(preg_split('/[\s,]+/', trim((string)getenv('ADMIN_ALLOW')))));
    $source = 'ADMIN_ALLOW in docker/.env';
}
if (!$nets) { $nets = AA_DEFAULT; $source = 'the default (private networks)'; }

/** Normalise one entry (IP or network) to a network; null when it is not one. */
function aa_net(string $s): ?string {
    $s = trim($s);
    if ($s === '') return null;
    [$ip, $len] = array_pad(explode('/', $s, 2), 2, null);
    if (!filter_var($ip, FILTER_VALIDATE_IP)) return null;
    $max = str_contains($ip, ':') ? 128 : 32;
    if ($len === null) return "$ip/$max";
    if (!ctype_digit($len) || (int)$len > $max) return null;
    return "$ip/" . (int)$len;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $docker) {
    verify_csrf();
    $act = (string)($_POST['action'] ?? '');
    $new = $nets;
    if ($act === 'add-me') $new[] = $me;
    elseif ($act === 'remove') $new = array_values(array_filter($nets, fn($n) => $n !== (string)($_POST['net'] ?? '')));
    elseif ($act === 'reset') $new = AA_DEFAULT;
    elseif ($act === 'save') $new = preg_split('/[\s,;]+/', (string)($_POST['nets'] ?? ''));
    $clean = []; $bad = [];
    foreach ($new as $n) {
        if (trim((string)$n) === '') continue;
        $c = aa_net((string)$n);
        if ($c === null) $bad[] = $n; else $clean[$c] = true;
    }
    $clean = array_keys($clean);
    if ($bad) flash('danger', 'Not an IP address or network: ' . implode(', ', array_slice($bad, 0, 5)) . '. Nothing changed.');
    elseif (!$clean) flash('danger', 'Keep at least one address, or nobody can open the admin panel.');
    elseif (!ip_in_nets($me, $clean) && empty($_POST['lockout_ok'])) {
        flash('danger', "The new list does not include your address $me, so you would be locked out at the next page. Nothing changed. Add your address, or tick \"I know\" to save anyway.");
        $_SESSION['aa_pending'] = $clean;
    } else {
        $r = controller_json('setup', array_merge(['admin-allow'], $clean));
        if (!empty($r['ok'])) {
            unset($_SESSION['aa_pending']);
            audit('admin-allow', 'admin panel', ['nets' => $clean, 'was' => $nets, 'action' => $act], 'ok', 'Admin panel networks changed');
            flash('success', 'Saved and applied. ' . count($clean) . ' entr' . (count($clean) === 1 ? 'y' : 'ies') . ' may open the admin panel.');
        } else {
            audit('admin-allow', 'admin panel', ['nets' => $clean], 'failed', (string)($r['error'] ?? 'controller error'));
            flash('danger', 'Not saved: ' . ($r['error'] ?? 'the server did not answer'));
        }
    }
    header('Location: admin-access.php'); exit;
}

$pending = $_SESSION['aa_pending'] ?? null; unset($_SESSION['aa_pending']);
$covered = ip_in_nets($me, $nets);

layout_start('Admin access', 'adminaccess', ['crumbs' => [['Security', null]],
    'sub' => 'Which addresses may open this admin panel. Everyone else gets "403 Forbidden"; the webmail and mail apps are not affected.']);
?>
<?php if (!$docker): ?>
<div class="alert alert-info">On this server the list is kept in nginx by hand: <span class="mono">/etc/nginx/snippets/gencore-admin-allow.conf</span>, then <span class="mono">nginx -t &amp;&amp; systemctl reload nginx</span>.</div>
<div class="card"><h3>Allowed now</h3><ul class="mono small"><?php foreach ($nets as $n): ?><li><?= h($n) ?></li><?php endforeach; ?></ul></div>
<?php layout_end(); exit; endif; ?>

<div class="grid g-2e">
<div class="card"><h3>Allowed addresses</h3>
  <div class="tablewrap"><table class="t"><thead><tr><th>Address or network</th><th></th></tr></thead><tbody>
  <?php foreach ($nets as $n): $mine = ip_in_nets($me, [$n]); ?>
    <tr><td class="mono"><?= h($n) ?><?= $mine ? ' ' . pill('your address', 'ok') : '' ?><?= in_array($n, AA_DEFAULT, true) ? ' <span class="note">private network</span>' : '' ?></td>
      <td class="text-end"><?php if (count($nets) > 1): ?><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="remove"><input type="hidden" name="net" value="<?= h($n) ?>"><?php if ($mine && count(array_filter($nets, fn($x) => ip_in_nets($me, [$x]))) === 1): ?><input type="hidden" name="lockout_ok" value="1"><button class="btn btn-sm btn-danger-ghost" data-confirm="This entry is how you reach the panel now. Remove it and lose access from <?= h($me) ?>?">Remove</button><?php else: ?><button class="btn btn-sm btn-danger-ghost" data-confirm="Remove <?= h($n) ?>?">Remove</button><?php endif; ?></form><?php endif; ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <p class="note mt-2">From <?= h($source) ?>.</p>
</div>

<div class="card"><h3>Your address</h3>
  <p><span class="mono"><?= h($me) ?></span> <?= $covered ? pill('allowed', 'ok') : pill('not in the list', 'w') ?></p>
  <?php if (!$covered): ?>
  <p class="small">You reach the panel through another route (for example a proxy). Add your address so the list matches.</p>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="add-me"><button class="btn p">Add <?= h($me) ?></button></form>
  <?php else: ?>
  <p class="small">If your address changes (a new office line, working from home), add the new one here first, from an allowed address.</p>
  <?php endif; ?>
  <h3 class="mt-3">Locked out?</h3>
  <p class="small">On the server, in the gencore-mail folder: <code>./gencore admin-allow add 203.0.113.7</code>. It applies at once and also lists addresses that were refused recently.</p>
</div>
</div>

<form class="card mt-3" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="save">
  <h3>Edit the list</h3>
  <div class="field"><label for="nets">One address or network per line (for example <span class="mono">203.0.113.7</span> or <span class="mono">198.51.100.0/24</span>)</label>
    <textarea class="mono" id="nets" name="nets" rows="7" spellcheck="false"><?= h(implode("\n", $pending ?? $nets)) ?></textarea></div>
  <?php if ($pending !== null): ?><label class="small"><input type="checkbox" name="lockout_ok" value="1"> I know <span class="mono"><?= h($me) ?></span> is not in this list and I will lose access from it</label><?php endif; ?>
  <div class="actions"><button class="btn p">Save and apply</button>
    <button class="btn" name="action" value="reset" data-confirm="Allow only the private networks (10/8, 172.16/12, 192.168/16)? Public addresses lose access.">Private networks only</button></div>
  <p class="note">Applies at once, without a restart. Every change is in the audit log.</p>
</form>
<?php layout_end(); ?>
