<?php
// SPDX-License-Identifier: GPL-3.0-or-later
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/layout.php';
require_auth();

$action = $_GET['action'] ?? 'list';

// ─── Handle POST actions ──────────────────────────────────────────

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = $_POST['action'] ?? '';

    if ($act === 'add') {
        $domain = strtolower(trim($_POST['domain'] ?? ''));
        $desc   = trim($_POST['description'] ?? '');
        $quota  = max(0, (int)($_POST['quota'] ?? 0));
        $mboxes = max(0, (int)($_POST['max_mailboxes'] ?? 0));
        $aliases= max(0, (int)($_POST['max_aliases'] ?? 0));

        if (!$domain || !preg_match('/^[a-z0-9]([a-z0-9\-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]*[a-z0-9])?)+$/', $domain)) {
            flash('danger', 'Invalid domain name.');
        } elseif (get_domain($domain)) {
            flash('danger', "Domain '{$domain}' already exists.");
        } else {
            if (add_domain($domain, $desc, $quota, $mboxes, $aliases)) {
                // M-08: every new domain signs its mail from the start (publish the record shown on DKIM keys)
                require_once __DIR__ . '/controller-lib.php';
                $k = controller_json('dkim', ['create', $domain]);
                audit('domain-add', $domain, ['dkim' => !empty($k['ok'])], 'ok', "Domain $domain created" . (!empty($k['ok']) ? ' with a DKIM key' : ''));
                flash('success', "Domain '{$domain}' created." . (!empty($k['ok']) ? ' Its DKIM key is ready: publish the record shown under DKIM keys.' : ' Create its DKIM key under DKIM keys.'));
            } else {
                flash('danger', 'Failed to create domain.');
            }
        }
        header('Location: domain-admin.php');
        exit;
    }

    if ($act === 'edit') {
        $domain = $_POST['domain'] ?? '';
        $desc   = trim($_POST['description'] ?? '');
        $quota  = max(0, (int)($_POST['quota'] ?? 0));
        $mboxes = max(0, (int)($_POST['max_mailboxes'] ?? 0));
        $aliases= max(0, (int)($_POST['max_aliases'] ?? 0));
        $active = (int)!empty($_POST['active']);

        if (update_domain($domain, $desc, $quota, $mboxes, $aliases, $active)) {
            flash('success', "Domain '{$domain}' updated.");
        } else {
            flash('danger', 'Failed to update domain.');
        }
        header('Location: domain-admin.php');
        exit;
    }

    if ($act === 'delete') {
        $domain = $_POST['domain'] ?? '';
        if (delete_domain($domain)) {
            flash('success', "Domain '{$domain}' and all its accounts deleted.");
        } else {
            flash('danger', 'Failed to delete domain.');
        }
        header('Location: domain-admin.php');
        exit;
    }
}

// ─── Views ────────────────────────────────────────────────────────

if ($action === 'edit' && !empty($_GET['domain'])) {
    $domain = get_domain($_GET['domain']);
    if (!$domain) { flash('danger', 'Domain not found.'); header('Location: domain-admin.php'); exit; }

    layout_start('Edit Domain: ' . $domain['domain'], 'domainadmin');
?>
    <a href="domain-admin.php" class="back-link">&larr; Back to domains</a>
    <div class="card" style="max-width: 600px;">
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="domain" value="<?= h($domain['domain']) ?>">
            <div class="form-group">
                <label>Domain</label>
                <input type="text" value="<?= h($domain['domain']) ?>" disabled class="input-disabled">
            </div>
            <div class="form-group">
                <label for="description">Description</label>
                <input type="text" id="description" name="description" value="<?= h($domain['description'] ?? '') ?>">
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label for="quota">Domain Quota (MB)</label>
                    <input type="number" id="quota" name="quota" min="0" value="<?= (int)$domain['quota'] ?>">
                    <small>0 = unlimited</small>
                </div>
                <div class="form-group">
                    <label for="max_mailboxes">Max Mailboxes</label>
                    <input type="number" id="max_mailboxes" name="max_mailboxes" min="0" value="<?= (int)$domain['mailboxes'] ?>">
                    <small>0 = unlimited</small>
                </div>
                <div class="form-group">
                    <label for="max_aliases">Max Aliases</label>
                    <input type="number" id="max_aliases" name="max_aliases" min="0" value="<?= (int)$domain['aliases'] ?>">
                    <small>0 = unlimited</small>
                </div>
            </div>
            <div class="form-group">
                <label class="checkbox-label">
                    <input type="checkbox" name="active" value="1" <?= $domain['active'] ? 'checked' : '' ?>>
                    Active
                </label>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn btn-primary">Save Changes</button>
                <a href="domain-admin.php" class="btn btn-ghost">Cancel</a>
            </div>
        </form>
    </div>
<?php
    layout_end();
    exit;
}

// ─── List view (default) ──────────────────────────────────────────

$domains = get_domains();
layout_start('Domains', 'domainadmin');
?>

<div class="page-toolbar">
    <div class="toolbar-info"><?= count($domains) ?> domain<?= count($domains) !== 1 ? 's' : '' ?></div>
    <button class="btn btn-primary" onclick="document.getElementById('addModal').classList.add('open')">
        + Add Domain
    </button>
</div>

<div class="card">
<table class="table">
    <thead>
    <tr>
        <th>Domain</th>
        <th>Description</th>
        <th>Mailboxes</th>
        <th>Aliases</th>
        <th>Status</th>
        <th></th>
    </tr>
    </thead>
    <tbody>
    <?php foreach ($domains as $d): ?>
    <tr>
        <td><strong><?= h($d['domain']) ?></strong></td>
        <td class="text-muted"><?= h($d['description'] ?? '—') ?></td>
        <td><?= (int)$d['mailbox_count'] ?><?= $d['mailboxes'] ? ' / ' . (int)$d['mailboxes'] : '' ?></td>
        <td><?= (int)$d['alias_count'] ?><?= $d['aliases'] ? ' / ' . (int)$d['aliases'] : '' ?></td>
        <td><?= $d['active'] ? '<span class="badge badge-ok">Active</span>' : '<span class="badge badge-off">Inactive</span>' ?></td>
        <td class="actions-cell">
            <a href="mailboxes.php?domain=<?= urlencode($d['domain']) ?>" class="btn btn-xs btn-ghost" title="View mailboxes">Mailboxes</a>
            <a href="domain-admin.php?action=edit&domain=<?= urlencode($d['domain']) ?>" class="btn btn-xs btn-ghost">Edit</a>
            <form method="post" style="display:inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="domain" value="<?= h($d['domain']) ?>">
                <button type="submit" class="btn btn-xs btn-danger-ghost" data-confirm="Delete domain '<?= h($d['domain']) ?>' and ALL its mailboxes/aliases? This cannot be undone.">Delete</button>
            </form>
        </td>
    </tr>
    <?php endforeach; ?>
    <?php if (empty($domains)): ?>
    <tr><td colspan="6" class="text-muted">No domains yet. Add one to get started.</td></tr>
    <?php endif; ?>
    </tbody>
</table>
</div>

<!-- Add Domain Modal -->
<div class="modal" id="addModal">
<div class="modal-backdrop" onclick="this.parentElement.classList.remove('open')"></div>
<div class="modal-content">
    <h2>Add Domain</h2>
    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="add">
        <div class="form-group">
            <label for="new_domain">Domain Name</label>
            <input type="text" id="new_domain" name="domain" required placeholder="example.com" autofocus>
        </div>
        <div class="form-group">
            <label for="new_desc">Description</label>
            <input type="text" id="new_desc" name="description" placeholder="Client name or note">
        </div>
        <div class="form-row">
            <div class="form-group">
                <label>Quota (MB)</label>
                <input type="number" name="quota" min="0" value="0">
                <small>0 = unlimited</small>
            </div>
            <div class="form-group">
                <label>Max Mailboxes</label>
                <input type="number" name="max_mailboxes" min="0" value="0">
            </div>
            <div class="form-group">
                <label>Max Aliases</label>
                <input type="number" name="max_aliases" min="0" value="0">
            </div>
        </div>
        <div class="form-actions">
            <button type="submit" class="btn btn-primary">Create Domain</button>
            <button type="button" class="btn btn-ghost" onclick="this.closest('.modal').classList.remove('open')">Cancel</button>
        </div>
    </form>
</div>
</div>

<?php layout_end(); ?>
