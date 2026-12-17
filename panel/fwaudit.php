<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Forwarding Audit — every way mail can leave a mailbox automatically:
 * Sieve "redirect" rules (GenCore Mail rules), server-side forwards, BCC copies, aliases pointing outside.
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/ext-lib.php';
require_auth();

$pdo = db();
$local = $pdo->query('SELECT domain FROM domain UNION SELECT alias_domain FROM alias_domain')->fetchAll(PDO::FETCH_COLUMN);
$local = array_map('strtolower', $local);
$is_ext = function (string $addr) use ($local): bool {
    $d = strtolower(substr(strrchr($addr, '@') ?: '', 1));
    return $d === '' || !in_array($d, $local, true);
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = $_POST['action'] ?? '';
    $user = strtolower(trim((string)($_POST['user'] ?? '')));
    if ($act === 'sieve-off' && valid_email($user) && get_mailbox($user)) {
        $r = tool_exec(['sieve-off', $user]);
        flash(!empty($r['ok']) ? 'success' : 'danger', !empty($r['ok']) ? "$user: " . $r['message'] : ($r['error'] ?? 'Failed.'));
    } elseif ($act === 'del-forward') {
        $id = (int)($_POST['id'] ?? 0);
        $st = $pdo->prepare('SELECT address, forwarding FROM forwardings WHERE id = ? AND forwarding <> address AND is_list = 0 AND is_maillist = 0 AND is_alias = 0');
        $st->execute([$id]);
        if ($f = $st->fetch()) {
            $pdo->prepare('DELETE FROM forwardings WHERE id = ?')->execute([$id]);
            flash('success', "Removed forward {$f['address']} → {$f['forwarding']}.");
        } else {
            flash('danger', 'Forward not found.');
        }
    } elseif ($act === 'del-bcc' && in_array($_POST['table'] ?? '', ['sender_bcc_user', 'sender_bcc_domain', 'recipient_bcc_user', 'recipient_bcc_domain'], true)) {
        $pdo->prepare('DELETE FROM `' . $_POST['table'] . '` WHERE username = ? OR domain = ?')->execute([$user, $user]);
        flash('success', "Removed BCC rule for $user.");
    }
    header('Location: fwaudit.php');
    exit;
}

$sv = tool_exec(['sieve-audit']);
$scripts = $sv['scripts'] ?? [];
$redirects = [];
foreach ($scripts as $s) {
    foreach ($s['redirects'] as $r) {
        $redirects[] = ['user' => $s['user'], 'script' => $s['script'], 'active' => $s['active'], 'mtime' => $s['mtime'],
                        'to' => $r['to'], 'copy' => $r['copy'], 'ext' => $is_ext($r['to'])];
    }
}
usort($redirects, fn($a, $b) => [$b['active'], $b['ext']] <=> [$a['active'], $a['ext']]);

$forwards = $pdo->query('SELECT id, address, forwarding, active FROM forwardings
                          WHERE forwarding <> address AND is_list = 0 AND is_maillist = 0 AND is_alias = 0 ORDER BY address')->fetchAll();
$aliases_ext = array_values(array_filter(
    $pdo->query('SELECT address, forwarding FROM forwardings WHERE (is_alias = 1 OR is_list = 1) AND forwarding <> address')->fetchAll(),
    fn($r) => $is_ext($r['forwarding'])));
$bcc = [];
foreach (['sender_bcc_user' => 'Copy of everything this user SENDS', 'sender_bcc_domain' => 'Copy of everything this domain SENDS',
          'recipient_bcc_user' => 'Copy of everything this user RECEIVES', 'recipient_bcc_domain' => 'Copy of everything this domain RECEIVES'] as $t => $label) {
    foreach ($pdo->query("SELECT * FROM `$t`")->fetchAll() as $r) {
        $bcc[] = ['table' => $t, 'label' => $label, 'who' => $r['username'] ?? $r['domain'] ?? '', 'to' => $r['bcc_address'] ?? '', 'active' => $r['active'] ?? 1];
    }
}
$n_ext_active = count(array_filter($redirects, fn($r) => $r['active'] && $r['ext']))
              + count(array_filter($forwards, fn($f) => $is_ext($f['forwarding']) && $f['active'])) + count($bcc);

layout_start('Forwarding Audit', 'fwaudit');
ext_styles();
?>
<div class="stat-grid">
    <div class="stat-card"><div class="stat-value <?= $n_ext_active ? 'x-bad' : '' ?>"><?= $n_ext_active ?></div><div class="stat-label">Active copies to OUTSIDE addresses</div></div>
    <div class="stat-card"><div class="stat-value"><?= count($redirects) ?></div><div class="stat-label">Filter redirect rules</div></div>
    <div class="stat-card"><div class="stat-value"><?= count($forwards) ?></div><div class="stat-label">Server-side forwards</div></div>
    <div class="stat-card"><div class="stat-value"><?= count($bcc) ?></div><div class="stat-label">BCC copy rules</div></div>
    <div class="stat-card"><div class="stat-value"><?= count($scripts) ?></div><div class="stat-label">Filter scripts scanned</div></div>
</div>
<?php if (empty($sv['ok'])): ?><div class="alert alert-danger">Could not scan filter rules: <?= h((string)($sv['error'] ?? '')) ?></div><?php endif; ?>

<div class="card">
    <h2 class="card-title">Rules that redirect mail (<?= h(brand_app()) ?> → Settings → Rules)</h2>
    <p class="x-hint">This is how mubashir.riaz's mail was copied out on 18 Nov. "Moves" = the user never sees the mail; "copies" = user keeps a copy.
       Only the <strong>active</strong> script runs.</p>
    <table class="table"><thead><tr><th>Mailbox</th><th>Sends to</th><th>How</th><th>Script</th><th>Changed</th><th></th></tr></thead><tbody>
    <?php foreach ($redirects as $r): ?>
        <tr class="<?= $r['active'] && $r['ext'] ? 'x-bad' : '' ?>">
            <td><a href="activity.php?user=<?= urlencode($r['user']) ?>"><?= h($r['user']) ?></a></td>
            <td class="x-mono"><?= h($r['to']) ?> <?= $r['ext'] ? '<span class="badge badge-off">outside</span>' : '<span class="badge badge-neutral">internal</span>' ?></td>
            <td><?= $r['copy'] ? 'copies' : '<strong>moves</strong>' ?></td>
            <td class="x-small"><?= h($r['script']) ?> <?= $r['active'] ? '<span class="badge badge-ok">active</span>' : '<span class="badge badge-neutral">inactive</span>' ?></td>
            <td class="x-small"><?= h(fmt_ts((int)$r['mtime'])) ?></td>
            <td class="actions-cell"><?php if ($r['active']): ?>
                <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="sieve-off"><input type="hidden" name="user" value="<?= h($r['user']) ?>">
                <button class="btn btn-xs btn-danger-ghost" type="submit" data-confirm="Deactivate ALL filter rules of <?= h($r['user']) ?>? (Rules are kept; the user can re-enable them in webmail unless filters are turned off in Access Control.)">Deactivate</button></form>
            <?php endif; ?></td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$redirects): ?><tr><td colspan="6" class="text-muted">No redirect rules in any mailbox.</td></tr><?php endif; ?>
    </tbody></table>
</div>

<div class="card-row">
    <div class="card flex-1">
        <h2 class="card-title">Server-side forwards</h2>
        <table class="table"><thead><tr><th>From</th><th>To</th><th></th></tr></thead><tbody>
        <?php foreach ($forwards as $f): $ext = $is_ext($f['forwarding']); ?>
            <tr class="<?= $ext ? 'x-bad' : '' ?>"><td><?= h($f['address']) ?></td>
                <td class="x-mono"><?= h($f['forwarding']) ?> <?= $ext ? '<span class="badge badge-off">outside</span>' : '' ?><?= $f['active'] ? '' : ' <span class="badge badge-neutral">inactive</span>' ?></td>
                <td><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="del-forward"><input type="hidden" name="id" value="<?= (int)$f['id'] ?>">
                    <button class="btn btn-xs btn-danger-ghost" type="submit" data-confirm="Remove this forward?">Remove</button></form></td></tr>
        <?php endforeach; ?>
        <?php if (!$forwards): ?><tr><td colspan="3" class="text-muted">None.</td></tr><?php endif; ?>
        </tbody></table>
    </div>
    <div class="card flex-1">
        <h2 class="card-title">BCC copy rules</h2>
        <table class="table"><thead><tr><th>Rule</th><th>Copy to</th><th></th></tr></thead><tbody>
        <?php foreach ($bcc as $b): ?>
            <tr class="x-bad"><td><?= h($b['who']) ?><div class="text-muted x-small"><?= h($b['label']) ?></div></td><td class="x-mono"><?= h($b['to']) ?></td>
                <td><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="del-bcc"><input type="hidden" name="table" value="<?= h($b['table']) ?>"><input type="hidden" name="user" value="<?= h($b['who']) ?>">
                    <button class="btn btn-xs btn-danger-ghost" type="submit" data-confirm="Remove this BCC rule?">Remove</button></form></td></tr>
        <?php endforeach; ?>
        <?php if (!$bcc): ?><tr><td colspan="3" class="text-muted">None.</td></tr><?php endif; ?>
        </tbody></table>
    </div>
</div>

<div class="card">
    <h2 class="card-title">Aliases / lists that deliver outside</h2>
    <p class="x-hint">Group addresses whose members include an outside address. Usually intentional — review only.</p>
    <table class="table"><thead><tr><th>Alias / list</th><th>Outside member</th></tr></thead><tbody>
    <?php foreach ($aliases_ext as $a): ?><tr><td><?= h($a['address']) ?></td><td class="x-mono"><?= h($a['forwarding']) ?></td></tr><?php endforeach; ?>
    <?php if (!$aliases_ext): ?><tr><td colspan="2" class="text-muted">None.</td></tr><?php endif; ?>
    </tbody></table>
</div>
<?php layout_end(); ?>
