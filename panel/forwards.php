<?php
// SPDX-License-Identifier: GPL-3.0-or-later
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/layout.php';
require_auth();

$action     = $_GET['action'] ?? 'list';
$filter_dom = $_GET['domain'] ?? '';

// ─── Handle POST actions ──────────────────────────────────────────

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = $_POST['action'] ?? '';

    if ($act === 'add') {
        $local   = strtolower(trim($_POST['local_part'] ?? ''));
        $domain  = $_POST['domain'] ?? '';
        $name    = trim($_POST['name'] ?? '');
        $members_raw = trim($_POST['members'] ?? '');
        $reply_to = !empty($_POST['reply_to_list']);
        $address = $local . '@' . $domain;

        $members = array_filter(array_map('trim', preg_split('/[\n,]+/', $members_raw)));

        if (!$local || !preg_match('/^[a-z0-9]([a-z0-9._\-]*[a-z0-9])?$/', $local)) {
            flash('danger', 'Invalid alias name.');
        } elseif (!$domain || !get_domain($domain)) {
            flash('danger', 'Invalid domain.');
        } elseif (empty($members)) {
            flash('danger', 'At least one member is required.');
        } elseif (get_alias($address) || get_mailbox($address)) {
            flash('danger', "Address '{$address}' already exists as a mailbox or alias.");
        } else {
            if (add_alias($address, $name, $domain, $members, $reply_to)) {
                flash('success', "Alias '{$address}' created with " . count($members) . " member(s)." . ($reply_to ? ' Replies go to group.' : ''));
            } else {
                flash('danger', 'Failed to create alias.');
            }
        }
        $redir = $domain ? "forwards.php?domain=" . urlencode($domain) : "forwards.php";
        header("Location: $redir");
        exit;
    }

    if ($act === 'edit') {
        $address = $_POST['address'] ?? '';
        $name    = trim($_POST['name'] ?? '');
        $active  = (int)!empty($_POST['active']);
        $reply_to = !empty($_POST['reply_to_list']);
        $members_raw = trim($_POST['members'] ?? '');
        $members = array_filter(array_map('trim', preg_split('/[\n,]+/', $members_raw)));

        if (empty($members)) {
            flash('danger', 'At least one member is required.');
        } else {
            if (update_alias($address, $name, $members, $active, $reply_to)) {
                flash('success', "Alias '{$address}' updated.");
            } else {
                flash('danger', 'Failed to update alias.');
            }
        }
        $alias = get_alias($address);
        $redir = $alias ? "forwards.php?domain=" . urlencode($alias['domain']) : "forwards.php";
        header("Location: $redir");
        exit;
    }

    if ($act === 'delete') {
        $address = $_POST['address'] ?? '';
        $alias = get_alias($address);
        if (delete_alias($address)) {
            flash('success', "Alias '{$address}' deleted.");
        } else {
            flash('danger', 'Failed to delete alias.');
        }
        $redir = $alias ? "forwards.php?domain=" . urlencode($alias['domain']) : "forwards.php";
        header("Location: $redir");
        exit;
    }
}

// ─── Edit view ────────────────────────────────────────────────────

if ($action === 'edit' && !empty($_GET['address'])) {
    $alias = get_alias($_GET['address']);
    if (!$alias) { flash('danger', 'Alias not found.'); header('Location: forwards.php'); exit; }

    // Check if mlmmj Reply-To is enabled
    $local = strstr($alias['address'], '@', true);
    $reply_to_enabled = (strpos(mlmmj_exec('read-control ' . escapeshellarg($alias['domain']) . ' ' . escapeshellarg($local) . ' customheaders'), 'Reply-To') !== false);

    layout_start('Edit Alias: ' . $alias['address'], 'forwards');
?>
    <a href="forwards.php?domain=<?= urlencode($alias['domain']) ?>" class="back-link">&larr; Back to aliases</a>
    <div class="card" style="max-width: 640px;">
        <form method="post" style="padding: 24px;">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="address" value="<?= h($alias['address']) ?>">
            <div class="form-group">
                <label>Alias Address</label>
                <input type="text" value="<?= h($alias['address']) ?>" disabled class="input-disabled">
            </div>
            <div class="form-group">
                <label for="name">Description</label>
                <input type="text" id="name" name="name" value="<?= h($alias['name']) ?>" placeholder="e.g. Sales Team">
            </div>
            <div class="form-group">
                <label for="members">Forward To (one email per line)</label>
                <textarea id="members" name="members" rows="6" required placeholder="user1@domain.com&#10;user2@domain.com"><?= h(implode("\n", $alias['members'])) ?></textarea>
            </div>
            <div class="form-group">
                <label class="checkbox-label">
                    <input type="checkbox" name="reply_to_list" value="1" <?= $reply_to_enabled ? 'checked' : '' ?>>
                    Reply goes to group
                </label>
                <small>When enabled, replies go to <?= h($alias['address']) ?> instead of the original sender</small>
            </div>
            <div class="form-group">
                <label class="checkbox-label">
                    <input type="checkbox" name="active" value="1" <?= $alias['active'] ? 'checked' : '' ?>>
                    Active
                </label>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn btn-primary">Save Changes</button>
                <a href="forwards.php?domain=<?= urlencode($alias['domain']) ?>" class="btn btn-ghost">Cancel</a>
            </div>
        </form>
    </div>
<?php
    layout_end();
    exit;
}

// ─── List view (default) ──────────────────────────────────────────

$aliases     = get_aliases($filter_dom ?: null);
$all_domains = db()->query("SELECT domain FROM domain ORDER BY domain")->fetchAll(PDO::FETCH_COLUMN);

layout_start('Aliases / Forwards' . ($filter_dom ? ": {$filter_dom}" : ''), 'forwards');
?>

<div class="page-toolbar">
    <div class="toolbar-left">
        <form class="domain-filter" method="get">
            <select name="domain" onchange="this.form.submit()">
                <option value="">All Domains</option>
                <?php foreach ($all_domains as $d): ?>
                <option value="<?= h($d) ?>" <?= $d === $filter_dom ? 'selected' : '' ?>><?= h($d) ?></option>
                <?php endforeach; ?>
            </select>
        </form>
        <span class="toolbar-info"><?= count($aliases) ?> alias<?= count($aliases) !== 1 ? 'es' : '' ?></span>
    </div>
    <button class="btn btn-primary" onclick="document.getElementById('addModal').classList.add('open')">
        + Add Alias
    </button>
</div>

<div class="card">
<table class="table">
    <thead>
    <tr>
        <th>Alias Address</th>
        <th>Description</th>
        <th>Forwards To</th>
        <th>Reply-to</th>
        <th>Status</th>
        <th></th>
    </tr>
    </thead>
    <tbody>
    <?php foreach ($aliases as $a): ?>
    <?php
        // Check if mlmmj mailing list exists for this alias
        $has_list = db()->prepare("SELECT COUNT(*) FROM maillists WHERE address = ? AND active = 1");
        $has_list->execute([$a['address']]);
        $reply_to_group = $has_list->fetchColumn() > 0;
    ?>
    <tr>
        <td><strong><?= h($a['address']) ?></strong></td>
        <td class="text-muted"><?= h($a['name'] ?: '—') ?></td>
        <td>
            <span class="badge badge-neutral"><?= (int)$a['member_count'] ?> recipient<?= $a['member_count'] != 1 ? 's' : '' ?></span>
        </td>
        <td><?= $reply_to_group ? '<span class="badge badge-ok">Group</span>' : '<span class="badge badge-off">Sender</span>' ?></td>
        <td><?= $a['active'] ? '<span class="badge badge-ok">Active</span>' : '<span class="badge badge-off">Inactive</span>' ?></td>
        <td class="actions-cell">
            <a href="forwards.php?action=edit&address=<?= urlencode($a['address']) ?>" class="btn btn-xs btn-ghost">Edit</a>
            <form method="post" style="display:inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="address" value="<?= h($a['address']) ?>">
                <button type="submit" class="btn btn-xs btn-danger-ghost" data-confirm="Delete alias '<?= h($a['address']) ?>'?">Delete</button>
            </form>
        </td>
    </tr>
    <?php endforeach; ?>
    <?php if (empty($aliases)): ?>
    <tr><td colspan="6" class="text-muted">No aliases<?= $filter_dom ? " in {$filter_dom}" : '' ?>.</td></tr>
    <?php endif; ?>
    </tbody>
</table>
</div>

<!-- Add Alias Modal -->
<div class="modal" id="addModal">
<div class="modal-backdrop" onclick="this.parentElement.classList.remove('open')"></div>
<div class="modal-content">
    <h2>Add Alias</h2>
    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="add">
        <div class="form-group">
            <label for="new_local">Alias Address</label>
            <div class="input-combo">
                <input type="text" id="new_local" name="local_part" required placeholder="sales" autofocus>
                <span class="input-at">@</span>
                <select name="domain" required>
                    <?php foreach ($all_domains as $d): ?>
                    <option value="<?= h($d) ?>" <?= $d === $filter_dom ? 'selected' : '' ?>><?= h($d) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <div class="form-group">
            <label for="new_alias_name">Description</label>
            <input type="text" id="new_alias_name" name="name" placeholder="e.g. Sales Team">
        </div>
        <div class="form-group">
            <label for="new_members">Forward To (one email per line)</label>
            <textarea id="new_members" name="members" rows="5" required placeholder="user1@domain.com&#10;user2@domain.com&#10;external@gmail.com"></textarea>
        </div>
        <div class="form-group">
            <label class="checkbox-label">
                <input type="checkbox" name="reply_to_list" value="1" checked>
                Reply goes to group
            </label>
            <small>When enabled, replies go to the alias address instead of the original sender</small>
        </div>
        <div class="form-actions">
            <button type="submit" class="btn btn-primary">Create Alias</button>
            <button type="button" class="btn btn-ghost" onclick="this.closest('.modal').classList.remove('open')">Cancel</button>
        </div>
    </form>
</div>
</div>

<?php layout_end(); ?>
