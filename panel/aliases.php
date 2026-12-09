<?php
// SPDX-License-Identifier: GPL-3.0-or-later
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/layout.php';
require_auth();

if (!FEATURE_MAILLISTS) {
    layout_start('Mailing lists', 'lists');
    echo '<div class="card"><h3>Mailing lists are coming</h3><p class="note">Mailing lists with one-click unsubscribe, moderation and archives arrive in a later GenCore release. '
       . 'Until then, use <a href="forwards.php">Aliases</a> for group addresses.</p></div>';
    layout_end();
    exit;
}

$action     = $_GET['action'] ?? 'list';
$filter_dom = $_GET['domain'] ?? '';

// ─── Handle POST actions ──────────────────────────────────────────

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = $_POST['action'] ?? '';

    if ($act === 'add') {
        $local        = strtolower(trim($_POST['local_part'] ?? ''));
        $domain       = $_POST['domain'] ?? '';
        $name         = trim($_POST['name'] ?? '');
        $description  = trim($_POST['description'] ?? '');
        $owner        = strtolower(trim($_POST['owner'] ?? ''));
        $prefix       = trim($_POST['prefix'] ?? '');
        $accesspolicy = in_array($_POST['accesspolicy'] ?? '', ['public','membersonly','domain']) ? $_POST['accesspolicy'] : 'membersonly';
        $reply_to     = !empty($_POST['reply_to_list']);
        $members_raw  = trim($_POST['members'] ?? '');
        $address      = $local . '@' . $domain;

        $members = array_filter(array_map('trim', preg_split('/[\n,]+/', $members_raw)));

        if (!$local || !preg_match('/^[a-z0-9]([a-z0-9._\-]*[a-z0-9])?$/', $local)) {
            flash('danger', 'Invalid list name.');
        } elseif (!$domain || !get_domain($domain)) {
            flash('danger', 'Invalid domain.');
        } elseif (empty($members)) {
            flash('danger', 'At least one member is required.');
        } elseif (!$owner || !filter_var($owner, FILTER_VALIDATE_EMAIL)) {
            flash('danger', 'A valid owner email is required.');
        } elseif (get_maillist($address) || get_mailbox($address)) {
            flash('danger', "Address '{$address}' already exists.");
        } else {
            if (add_maillist($address, $name, $domain, $description, $owner, $members, $accesspolicy, $reply_to, $prefix)) {
                flash('success', "Mailing list '{$address}' created with " . count($members) . " member(s). Replies will go to the group.");
            } else {
                flash('danger', 'Failed to create mailing list. Check that mlmmj-helper.sh is set up correctly (see README).');
            }
        }
        $redir = $domain ? "aliases.php?domain=" . urlencode($domain) : "aliases.php";
        header("Location: $redir");
        exit;
    }

    if ($act === 'edit') {
        $address      = $_POST['address'] ?? '';
        $name         = trim($_POST['name'] ?? '');
        $description  = trim($_POST['description'] ?? '');
        $owner        = strtolower(trim($_POST['owner'] ?? ''));
        $prefix       = trim($_POST['prefix'] ?? '');
        $accesspolicy = in_array($_POST['accesspolicy'] ?? '', ['public','membersonly','domain']) ? $_POST['accesspolicy'] : 'membersonly';
        $reply_to     = !empty($_POST['reply_to_list']);
        $active       = (int)!empty($_POST['active']);
        $members_raw  = trim($_POST['members'] ?? '');
        $members      = array_filter(array_map('trim', preg_split('/[\n,]+/', $members_raw)));

        if (empty($members)) {
            flash('danger', 'At least one member is required.');
        } elseif (!$owner || !filter_var($owner, FILTER_VALIDATE_EMAIL)) {
            flash('danger', 'A valid owner email is required.');
        } else {
            if (update_maillist($address, $name, $description, $owner, $members, $accesspolicy, $reply_to, $prefix, $active)) {
                flash('success', "Mailing list '{$address}' updated.");
            } else {
                flash('danger', 'Failed to update mailing list.');
            }
        }
        $list = get_maillist($address);
        $redir = $list ? "aliases.php?domain=" . urlencode($list['domain']) : "aliases.php";
        header("Location: $redir");
        exit;
    }

    if ($act === 'delete') {
        $address = $_POST['address'] ?? '';
        $list = get_maillist($address);
        if (delete_maillist($address)) {
            flash('success', "Mailing list '{$address}' deleted.");
        } else {
            flash('danger', 'Failed to delete mailing list.');
        }
        $redir = $list ? "aliases.php?domain=" . urlencode($list['domain']) : "aliases.php";
        header("Location: $redir");
        exit;
    }
}

// ─── Edit view ────────────────────────────────────────────────────

if ($action === 'edit' && !empty($_GET['address'])) {
    $list = get_maillist($_GET['address']);
    if (!$list) { flash('danger', 'Mailing list not found.'); header('Location: aliases.php'); exit; }

    $reply_to_enabled = $list['reply_to_list'];
    $prefix_val       = $list['prefix'];
    $owner_raw        = $list['owner_email'];

    layout_start('Edit: ' . $list['address'], 'aliases');
?>
    <a href="aliases.php?domain=<?= urlencode($list['domain']) ?>" class="back-link">&larr; Back to mailing lists</a>
    <div class="card" style="max-width: 640px;">
        <form method="post" style="padding: 24px;">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="address" value="<?= h($list['address']) ?>">

            <div class="form-group">
                <label>List Address</label>
                <input type="text" value="<?= h($list['address']) ?>" disabled class="input-disabled">
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label for="name">List Name</label>
                    <input type="text" id="name" name="name" value="<?= h($list['name']) ?>" placeholder="Sales Team">
                </div>
                <div class="form-group">
                    <label for="prefix">Subject Prefix</label>
                    <input type="text" id="prefix" name="prefix" value="<?= h($prefix_val) ?>" placeholder="Sales">
                    <small>Appears as [Sales] in subject</small>
                </div>
            </div>
            <div class="form-group">
                <label for="description">Description</label>
                <input type="text" id="description" name="description" value="<?= h($list['description'] ?? '') ?>">
            </div>
            <div class="form-group">
                <label for="owner">List Owner</label>
                <input type="email" id="owner" name="owner" required value="<?= h($owner_raw) ?>" placeholder="admin@domain.com">
                <small>Receives bounce notifications</small>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label for="accesspolicy">Who Can Post</label>
                    <select id="accesspolicy" name="accesspolicy">
                        <option value="public" <?= $list['accesspolicy'] === 'public' ? 'selected' : '' ?>>Anyone</option>
                        <option value="membersonly" <?= $list['accesspolicy'] === 'membersonly' ? 'selected' : '' ?>>Members Only</option>
                        <option value="domain" <?= $list['accesspolicy'] === 'domain' ? 'selected' : '' ?>>Same Domain Only</option>
                    </select>
                </div>
                <div class="form-group">
                    <label class="checkbox-label" style="margin-top: 28px;">
                        <input type="checkbox" name="reply_to_list" value="1" <?= $reply_to_enabled ? 'checked' : '' ?>>
                        Reply goes to group
                    </label>
                </div>
            </div>
            <div class="form-group">
                <label for="members">Members (one email per line)</label>
                <textarea id="members" name="members" rows="6" required><?= h(implode("\n", $list['subscribers'] ?? [])) ?></textarea>
                <small>All emails to <?= h($list['address']) ?> will be delivered to these addresses.</small>
            </div>
            <div class="form-group">
                <label class="checkbox-label">
                    <input type="checkbox" name="active" value="1" <?= $list['active'] ? 'checked' : '' ?>>
                    Active
                </label>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn btn-primary">Save Changes</button>
                <a href="aliases.php?domain=<?= urlencode($list['domain']) ?>" class="btn btn-ghost">Cancel</a>
            </div>
        </form>
    </div>
<?php
    layout_end();
    exit;
}

// ─── List view (default) ──────────────────────────────────────────

$lists       = get_maillists($filter_dom ?: null);
$all_domains = db()->query("SELECT domain FROM domain ORDER BY domain")->fetchAll(PDO::FETCH_COLUMN);

layout_start('Mailing Lists' . ($filter_dom ? ": {$filter_dom}" : ''), 'aliases');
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
        <span class="toolbar-info"><?= count($lists) ?> list<?= count($lists) !== 1 ? 's' : '' ?></span>
    </div>
    <button class="btn btn-primary" onclick="document.getElementById('addModal').classList.add('open')">
        + New Mailing List
    </button>
</div>

<div class="card">
<table class="table">
    <thead>
    <tr>
        <th>List Address</th>
        <th>Name</th>
        <th>Policy</th>
        <th>Status</th>
        <th></th>
    </tr>
    </thead>
    <tbody>
    <?php foreach ($lists as $l): ?>
    <tr>
        <td><strong><?= h($l['address']) ?></strong></td>
        <td class="text-muted"><?= h($l['name'] ?: '—') ?></td>
        <td>
            <?php
                $policy_labels = ['public' => 'Anyone', 'membersonly' => 'Members', 'domain' => 'Domain'];
                $label = $policy_labels[$l['accesspolicy']] ?? $l['accesspolicy'];
            ?>
            <span class="badge badge-neutral"><?= h($label) ?></span>
        </td>
        <td><?= $l['active'] ? '<span class="badge badge-ok">Active</span>' : '<span class="badge badge-off">Inactive</span>' ?></td>
        <td class="actions-cell">
            <a href="aliases.php?action=edit&address=<?= urlencode($l['address']) ?>" class="btn btn-xs btn-ghost">Edit</a>
            <form method="post" style="display:inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="address" value="<?= h($l['address']) ?>">
                <button type="submit" class="btn btn-xs btn-danger-ghost" data-confirm="Delete mailing list '<?= h($l['address']) ?>'? This removes the list and all its archives.">Delete</button>
            </form>
        </td>
    </tr>
    <?php endforeach; ?>
    <?php if (empty($lists)): ?>
    <tr><td colspan="5" class="text-muted">No mailing lists<?= $filter_dom ? " in {$filter_dom}" : '' ?>. Create one — replies will go to the group.</td></tr>
    <?php endif; ?>
    </tbody>
</table>
</div>

<!-- Add Mailing List Modal -->
<div class="modal" id="addModal">
<div class="modal-backdrop" onclick="this.parentElement.classList.remove('open')"></div>
<div class="modal-content">
    <h2>New Mailing List</h2>
    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="add">
        <div class="form-group">
            <label for="new_local">List Address</label>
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
        <div class="form-row">
            <div class="form-group">
                <label for="new_name">List Name</label>
                <input type="text" id="new_name" name="name" placeholder="Sales Team">
            </div>
            <div class="form-group">
                <label for="new_prefix">Subject Prefix</label>
                <input type="text" id="new_prefix" name="prefix" placeholder="Sales">
                <small>Shows as [Sales] in subject</small>
            </div>
        </div>
        <div class="form-group">
            <label for="new_desc">Description</label>
            <input type="text" id="new_desc" name="description" placeholder="Internal sales team distribution">
        </div>
        <div class="form-group">
            <label for="new_owner">List Owner</label>
            <input type="email" id="new_owner" name="owner" required placeholder="admin@domain.com">
            <small>Receives bounce notifications</small>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label for="new_policy">Who Can Post</label>
                <select id="new_policy" name="accesspolicy">
                    <option value="membersonly">Members Only</option>
                    <option value="public">Anyone</option>
                    <option value="domain">Same Domain Only</option>
                </select>
            </div>
            <div class="form-group">
                <label class="checkbox-label" style="margin-top: 28px;">
                    <input type="checkbox" name="reply_to_list" value="1" checked>
                    Reply goes to group
                </label>
            </div>
        </div>
        <div class="form-group">
            <label for="new_members">Members (one email per line)</label>
            <textarea id="new_members" name="members" rows="5" required placeholder="user1@domain.com&#10;user2@domain.com&#10;external@gmail.com"></textarea>
            <small>All members receive every message. External addresses are supported.</small>
        </div>
        <div class="form-actions">
            <button type="submit" class="btn btn-primary">Create List</button>
            <button type="button" class="btn btn-ghost" onclick="this.closest('.modal').classList.remove('open')">Cancel</button>
        </div>
    </form>
</div>
</div>

<?php layout_end(); ?>
