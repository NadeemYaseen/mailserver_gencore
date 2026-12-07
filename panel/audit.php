<?php
/**
 * Audit Log — every change made in this panel (and iRedAdmin's own log), who/when/from where/result.
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/ext-lib.php';
require_auth();

$days = (int)($_GET['days'] ?? 7);
if (!in_array($days, [1, 7, 30, 90, 365], true)) $days = 7;
$src  = in_array($_GET['src'] ?? 'all', ['all', 'panel', 'iredadmin'], true) ? ($_GET['src'] ?? 'all') : 'all';
$q    = trim((string)($_GET['q'] ?? ''));
$since = date('Y-m-d H:i:s', time() - $days * 86400);

$rows = [];
if ($src !== 'iredadmin') {
    $st = ep_db()->prepare('SELECT ts, admin, ip, page, action, target, details, result, message FROM audit_log WHERE ts >= ? ORDER BY id DESC LIMIT 2000');
    $st->execute([$since]);
    foreach ($st as $r) {
        $r['src'] = 'Panel';
        // entries written before the target fix: work the target out from the stored form fields (the row itself is not changed)
        if ((string)$r['target'] === '' && is_array($det = json_decode((string)$r['details'], true))) $r['target'] = audit_target($det);
        $rows[] = $r;
    }
}
$ir_ok = true;
if ($src !== 'panel') {
    try {
        $st = ep_db()->prepare('SELECT timestamp AS ts, admin, ip, event AS action, msg AS message, username AS target FROM iredadmin.log WHERE timestamp >= ? ORDER BY id DESC LIMIT 2000');
        $st->execute([$since]);
        foreach ($st as $r) { $r += ['src' => 'iRedAdmin', 'page' => '', 'details' => '', 'result' => '']; $rows[] = $r; }
    } catch (Throwable $e) { $ir_ok = false; }
}
if ($q !== '') {
    $ql = mb_strtolower($q);
    $rows = array_values(array_filter($rows, fn($r) => str_contains(mb_strtolower(implode(' ', [$r['admin'], $r['ip'], $r['action'], $r['target'], $r['message'], $r['details']])), $ql)));
}
usort($rows, fn($a, $b) => strcmp((string)$b['ts'], (string)$a['ts']));
if (($_GET['export'] ?? '') === 'csv') {
    audit('export-csv', 'audit-log', ['rows' => count($rows), 'q' => $q, 'days' => $days, 'src' => $src], 'ok', 'Audit log exported');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="audit-log-' . date('Ymd-Hi') . '.csv"');
    $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['time', 'source', 'admin', 'ip', 'page', 'action', 'target', 'result', 'message', 'details']);
    foreach ($rows as $r) fputcsv($o, [$r['ts'], $r['src'], $r['admin'], $r['ip'], $r['page'], $r['action'], $r['target'], $r['result'], $r['message'], $r['details']]);
    fclose($o); exit;
}

layout_start('Audit Log', 'audit');
ext_styles();
$rb = ['ok' => 'badge-ok', 'failed' => 'badge-off', 'danger' => 'badge-off', 'warning' => 'badge-neutral'];
?>
<div class="card">
    <form method="get" class="x-tools">
        <input type="text" name="q" value="<?= h($q) ?>" placeholder="mailbox, admin, IP, action…" style="min-width:260px">
        <select name="src">
            <option value="all" <?= $src === 'all' ? 'selected' : '' ?>>Panel + iRedAdmin</option>
            <option value="panel" <?= $src === 'panel' ? 'selected' : '' ?>>This panel only</option>
            <option value="iredadmin" <?= $src === 'iredadmin' ? 'selected' : '' ?>>iRedAdmin only</option>
        </select>
        <select name="days">
            <?php foreach ([1 => '24 hours', 7 => '7 days', 30 => '30 days', 90 => '90 days', 365 => '1 year'] as $v => $l): ?>
            <option value="<?= $v ?>" <?= $v === $days ? 'selected' : '' ?>>Last <?= h($l) ?></option>
            <?php endforeach; ?>
        </select>
        <button class="btn btn-primary" type="submit">Filter</button>
        <a class="btn btn-ghost" href="audit.php?<?= h(http_build_query(['q' => $q, 'src' => $src, 'days' => $days, 'export' => 'csv'])) ?>">Export CSV</a>
        <span class="toolbar-info"><?= count($rows) ?> entries</span>
    </form>
    <p class="x-hint">Panel entries start <?= h(date('d M Y')) ?> (when auditing was added). Passwords and codes are never stored — only "[hidden]".
    <?= $ir_ok ? '' : ' <span class="x-bad">iRedAdmin log not readable.</span>' ?></p>
</div>

<div class="card">
<table class="table">
    <thead><tr><th>Time</th><th>Admin</th><th>From</th><th>Action</th><th>Target</th><th>Result</th></tr></thead>
    <tbody>
    <?php foreach (array_slice($rows, 0, 1000) as $r): ?>
    <tr>
        <td class="x-small"><?= h(date('d M H:i:s', strtotime((string)$r['ts']))) ?></td>
        <td class="x-small"><?= h((string)$r['admin']) ?><div class="text-muted"><?= h($r['src']) ?></div></td>
        <td class="x-small x-mono"><?= h((string)$r['ip']) ?></td>
        <td class="x-small"><strong><?= h(trim(($r['page'] ? $r['page'] . ' · ' : '') . $r['action'])) ?></strong>
            <?php if ($r['details'] && $r['details'] !== '[]'): ?>
            <details class="x-det"><summary>details</summary><pre><?= h(json_encode(json_decode((string)$r['details'], true) ?? $r['details'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?></pre></details>
            <?php endif; ?></td>
        <td class="x-small x-mono"><?= h((string)$r['target']) ?></td>
        <td class="x-small"><?php if ($r['result']): ?><span class="badge <?= $rb[$r['result']] ?? 'badge-neutral' ?>"><?= h((string)$r['result']) ?></span> <?php endif; ?><?= h((string)$r['message']) ?></td>
    </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="6" class="text-muted">Nothing in this period.</td></tr><?php endif; ?>
    </tbody>
</table>
</div>
<?php layout_end(); ?>
