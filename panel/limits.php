<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Sending Limits: outbound limits for signed-in senders (global default + per user / per domain).
 * Enforced by the Rspamd plugin gencore_limits; gencore-ratelimit-sync copies these rows to its map every minute.
 * Values: -1 = use the global default, 0 = unlimited.
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/ext-lib.php';
require_auth();

const GLOBAL_ACCT = '@.';

/** '' -> $empty, otherwise non-negative int (or null if invalid). */
function lim_val(string $raw, int $empty): ?int {
    $raw = trim($raw);
    if ($raw === '') return $empty;
    if (!ctype_digit($raw)) return null;
    return (int)$raw;
}

function lim_show(int $v, bool $bytes = false): string {
    if ($v < 0)  return '<span class="text-muted">default</span>';
    if ($v === 0) return 'unlimited';
    return $bytes ? h(format_bytes($v)) : (string)$v;
}

$pdo = apd_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = $_POST['action'] ?? '';
    try {
        if ($act === 'save') {
            $type = $_POST['type'] ?? 'user';
            $is_global = $type === 'global';
            if ($is_global) {
                $acct = GLOBAL_ACCT; $prio = 0;
            } elseif ($type === 'domain') {
                $d = strtolower(trim(ltrim($_POST['account'] ?? '', '@')));
                if (!get_domain($d)) throw new RuntimeException('Unknown domain: ' . $d);
                $acct = '@' . $d; $prio = 60;
            } else {
                $acct = strtolower(trim($_POST['account'] ?? ''));
                if (!valid_email($acct) || !get_mailbox($acct)) throw new RuntimeException('Unknown mailbox: ' . $acct);
                $prio = 100;
            }
            $period = (int)($_POST['period'] ?? 3600);
            if (!in_array($period, [3600, 86400], true)) $period = 3600;
            $empty = $is_global ? 0 : -1;
            $max_msgs  = lim_val($_POST['max_msgs'] ?? '', $empty);
            $max_rcpts = lim_val($_POST['max_rcpts'] ?? '', $empty);
            $size_mb   = lim_val($_POST['msg_size_mb'] ?? '', $empty);
            if ($max_msgs === null || $max_rcpts === null || $size_mb === null) throw new RuntimeException('Limits must be whole numbers (leave empty for default).');
            $msg_size = $size_mb > 0 ? $size_mb * 1048576 : $size_mb;

            $st = $pdo->prepare("INSERT INTO throttle (account, kind, priority, period, msg_size, max_msgs, max_quota, max_rcpts)
                                 VALUES (?, 'outbound', ?, ?, ?, ?, ?, ?)
                                 ON DUPLICATE KEY UPDATE priority=VALUES(priority), period=VALUES(period), msg_size=VALUES(msg_size),
                                                         max_msgs=VALUES(max_msgs), max_rcpts=VALUES(max_rcpts)");
            $st->execute([$acct, $prio, $period, $msg_size, $max_msgs, $is_global ? 0 : -1, $max_rcpts]);
            error_log('email-panel limits: ' . current_user() . " set $acct msgs=$max_msgs/$period rcpts=$max_rcpts size=$msg_size");
            flash('success', 'Saved limit for ' . ($is_global ? 'everyone (default)' : $acct) . '.');
        } elseif ($act === 'delete') {
            $id = (int)($_POST['id'] ?? 0);
            $row = $pdo->prepare("SELECT account FROM throttle WHERE id=? AND kind='outbound'");
            $row->execute([$id]);
            $acct = $row->fetchColumn();
            if (!$acct || $acct === GLOBAL_ACCT) throw new RuntimeException('That limit cannot be removed.');
            $pdo->beginTransaction();
            $pdo->prepare("DELETE FROM throttle_tracking WHERE tid=?")->execute([$id]);
            $pdo->prepare("DELETE FROM throttle WHERE id=?")->execute([$id]);
            $pdo->commit();
            error_log('email-panel limits: ' . current_user() . " removed $acct");
            flash('success', "Removed the limit for $acct; it now uses the default.");
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash('danger', $e instanceof RuntimeException ? $e->getMessage() : 'Database error.');
    }
    header('Location: limits.php');
    exit;
}

$rules  = $pdo->query("SELECT * FROM throttle WHERE kind='outbound' ORDER BY priority DESC, account")->fetchAll();
$global = null; $others = [];
foreach ($rules as $r) { if ($r['account'] === GLOBAL_ACCT) $global = $r; else $others[] = $r; }
$usage = $pdo->query("SELECT tr.account, tr.cur_msgs, tr.cur_quota, tr.init_time, tr.period,
                             t.account AS rule, t.max_msgs
                        FROM throttle_tracking tr JOIN throttle t ON t.id = tr.tid
                       WHERE t.kind='outbound' AND tr.init_time + tr.period > UNIX_TIMESTAMP()
                    ORDER BY tr.cur_msgs DESC LIMIT 30")->fetchAll();
$mailboxes = db()->query("SELECT username FROM mailbox WHERE active=1 ORDER BY username")->fetchAll(PDO::FETCH_COLUMN);
$domains   = db()->query("SELECT domain FROM domain ORDER BY domain")->fetchAll(PDO::FETCH_COLUMN);
$edit = null;
if (isset($_GET['edit'])) foreach ($others as $r) if ((int)$r['id'] === (int)$_GET['edit']) $edit = $r;

layout_start('Sending Limits', 'limits');
ext_styles();
$gv = fn($k) => $global ? (int)$global[$k] : 0;
?>
<div class="card">
    <h2 class="card-title">Default for everyone</h2>
    <form method="post" class="x-tools">
        <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="type" value="global">
        <label>Max messages <input type="number" min="0" name="max_msgs" value="<?= $gv('max_msgs') ?>"></label>
        <label>per <select name="period">
            <option value="3600" <?= $gv('period') === 3600 ? 'selected' : '' ?>>hour</option>
            <option value="86400" <?= $gv('period') === 86400 ? 'selected' : '' ?>>day</option></select></label>
        <label>Max recipients / message <input type="number" min="0" name="max_rcpts" value="<?= $gv('max_rcpts') ?>"></label>
        <label>Max size (MB) <input type="number" min="0" name="msg_size_mb" value="<?= $gv('msg_size') > 0 ? (int)round($gv('msg_size') / 1048576) : 0 ?>"></label>
        <button class="btn btn-primary" type="submit">Save default</button>
    </form>
    <p class="x-hint">Applies to every account that has no limit of its own. 0 = unlimited. Changes apply within a minute. Messages over the limit are refused ("Throttling quota exceeded") until the next full hour or day starts; too many recipients or too large a message is refused at once.</p>
</div>

<div class="card">
    <h2 class="card-title"><?= $edit ? 'Edit limit: ' . h($edit['account']) : 'Add a limit for one mailbox or domain' ?></h2>
    <form method="post" class="x-tools">
        <?= csrf_field() ?><input type="hidden" name="action" value="save">
        <?php if ($edit): $isdom = $edit['account'][0] === '@'; ?>
            <input type="hidden" name="type" value="<?= $isdom ? 'domain' : 'user' ?>">
            <input type="hidden" name="account" value="<?= h($edit['account']) ?>">
            <strong class="x-mono"><?= h($edit['account']) ?></strong>
        <?php else: ?>
            <select name="type" id="limType">
                <option value="user">Mailbox</option><option value="domain">Whole domain</option>
            </select>
            <input type="text" name="account" id="limAcct" list="limMailboxes" placeholder="user@domain" required style="min-width:260px">
            <datalist id="limMailboxes"><?php foreach ($mailboxes as $m): ?><option value="<?= h($m) ?>"><?php endforeach; ?></datalist>
            <datalist id="limDomains"><?php foreach ($domains as $d): ?><option value="<?= h($d) ?>"><?php endforeach; ?></datalist>
        <?php endif; ?>
        <?php $ev = fn($k) => ($edit && (int)$edit[$k] >= 0) ? (int)$edit[$k] : ''; ?>
        <label>Max messages <input type="number" min="0" name="max_msgs" value="<?= $ev('max_msgs') ?>" placeholder="default"></label>
        <label>per <select name="period">
            <option value="3600" <?= $edit && (int)$edit['period'] === 3600 ? 'selected' : '' ?>>hour</option>
            <option value="86400" <?= $edit && (int)$edit['period'] === 86400 ? 'selected' : '' ?>>day</option></select></label>
        <label>Max recipients <input type="number" min="0" name="max_rcpts" value="<?= $ev('max_rcpts') ?>" placeholder="default"></label>
        <label>Max size (MB) <input type="number" min="0" name="msg_size_mb" value="<?= $edit && (int)$edit['msg_size'] > 0 ? (int)round($edit['msg_size'] / 1048576) : ($edit && (int)$edit['msg_size'] === 0 ? 0 : '') ?>" placeholder="default"></label>
        <button class="btn btn-primary" type="submit">Save</button>
        <?php if ($edit): ?><a class="btn btn-ghost" href="limits.php">Cancel</a><?php endif; ?>
    </form>
    <p class="x-hint">Empty = use the default above. 0 = unlimited (e.g. for a newsletter account). A mailbox limit beats a domain limit, which beats the default.</p>
</div>

<div class="card">
    <h2 class="card-title">Mailbox and domain limits</h2>
    <table class="table">
        <thead><tr><th>Account</th><th>Max messages</th><th>Period</th><th>Max recipients</th><th>Max size</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($others as $r): ?>
        <tr>
            <td><strong class="x-mono"><?= h($r['account']) ?></strong> <span class="badge badge-neutral"><?= $r['account'][0] === '@' ? 'domain' : 'mailbox' ?></span></td>
            <td><?= lim_show((int)$r['max_msgs']) ?></td>
            <td><?= (int)$r['period'] === 86400 ? 'per day' : 'per hour' ?></td>
            <td><?= lim_show((int)$r['max_rcpts']) ?></td>
            <td><?= lim_show((int)$r['msg_size'], true) ?></td>
            <td class="actions-cell">
                <a class="btn btn-xs btn-ghost" href="limits.php?edit=<?= (int)$r['id'] ?>">Edit</a>
                <form method="post" style="display:inline"><?= csrf_field() ?>
                    <input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                    <button class="btn btn-xs btn-danger-ghost" type="submit" data-confirm="Remove the limit for <?= h($r['account']) ?>? It will use the default.">Remove</button>
                </form>
            </td>
        </tr>
        <?php endforeach; ?>
        <?php if (!$others): ?><tr><td colspan="6" class="text-muted">None — everyone uses the default.</td></tr><?php endif; ?>
        </tbody>
    </table>
</div>

<div class="card">
    <h2 class="card-title">Sending right now (current window)</h2>
    <table class="table">
        <thead><tr><th>Sender</th><th>Sent</th><th>Limit</th><th>Rule</th><th>Window resets</th></tr></thead>
        <tbody>
        <?php foreach ($usage as $u): $lim = (int)$u['max_msgs']; $pct = $lim > 0 ? $u['cur_msgs'] / $lim : 0; ?>
        <tr class="<?= $pct >= 0.8 ? 'x-bad' : '' ?>">
            <td class="x-mono"><?= h($u['account']) ?></td>
            <td><strong><?= (int)$u['cur_msgs'] ?></strong></td>
            <td><?= $lim > 0 ? $lim : ($lim === 0 ? 'unlimited' : 'default') ?></td>
            <td class="x-small x-mono"><?= h($u['rule'] === GLOBAL_ACCT ? 'default' : $u['rule']) ?></td>
            <td class="x-small"><?= h(date('H:i', (int)$u['init_time'] + (int)$u['period'])) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (!$usage): ?><tr><td colspan="5" class="text-muted">Nobody has sent in the current window.</td></tr><?php endif; ?>
        </tbody>
    </table>
</div>
<script>
(function () {
    const t = document.getElementById('limType'), a = document.getElementById('limAcct');
    if (!t) return;
    t.addEventListener('change', () => {
        const dom = t.value === 'domain';
        a.setAttribute('list', dom ? 'limDomains' : 'limMailboxes');
        a.placeholder = dom ? 'domain.com' : 'user@domain'; a.value = '';
    });
})();
</script>
<?php layout_end(); ?>
