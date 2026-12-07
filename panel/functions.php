<?php
/**
 * Core Functions — DB, Auth, Password, Helpers
 */

require_once __DIR__ . '/config.php';
date_default_timezone_set('Asia/Karachi');

// ─── Session & Auth ────────────────────────────────────────────────

if (PHP_SAPI !== 'cli') {   // cron jobs (report-cli.php) run without a session
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_secure', '1');
ini_set('session.cookie_samesite', 'Strict');
session_name('EPSESSID');
session_start();
}
require_once __DIR__ . '/sec-lib.php';

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4';
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }
    return $pdo;
}

function rcdb(): ?PDO {
    static $pdo = null;
    static $tried = false;
    if ($tried) return $pdo;
    $tried = true;
    try {
        $dsn = 'mysql:host=' . RC_DB_HOST . ';port=' . RC_DB_PORT . ';dbname=' . RC_DB_NAME . ';charset=utf8mb4';
        $pdo = new PDO($dsn, RC_DB_USER, RC_DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    } catch (Exception $e) {
        $pdo = null; // Roundcube DB unavailable — skip silently
    }
    return $pdo;
}

// ─── Roundcube Identity Sync ──────────────────────────────────────

function sync_rc_identities(string $alias_address, string $alias_name, array $members): void {
    $rc = rcdb();
    if (!$rc) return;

    // Get Roundcube user_ids for all members
    if (empty($members)) return;
    $placeholders = implode(',', array_fill(0, count($members), '?'));

    $stmt = $rc->prepare("SELECT user_id, username FROM users WHERE username IN ($placeholders)");
    $stmt->execute($members);
    $rc_users = $stmt->fetchAll();

    $display_name = $alias_name ?: strstr($alias_address, '@', true);

    // For each member with a Roundcube account, ensure they have the alias identity
    foreach ($rc_users as $user) {
        $check = $rc->prepare("SELECT identity_id FROM identities WHERE user_id = ? AND email = ? AND del = 0");
        $check->execute([$user['user_id'], $alias_address]);
        if (!$check->fetch()) {
            $ins = $rc->prepare("INSERT INTO identities (user_id, changed, del, standard, name, email, `reply-to`, html_signature)
                                 VALUES (?, NOW(), 0, 0, ?, ?, '', 0)");
            $ins->execute([$user['user_id'], $display_name, $alias_address]);
        }
    }

    // Remove identity from users who are no longer members
    $all_with_identity = $rc->prepare("SELECT i.identity_id, i.user_id, u.username
                                        FROM identities i
                                        JOIN users u ON u.user_id = i.user_id
                                        WHERE i.email = ? AND i.del = 0 AND i.standard = 0");
    $all_with_identity->execute([$alias_address]);
    foreach ($all_with_identity->fetchAll() as $row) {
        if (!in_array($row['username'], $members)) {
            $rc->prepare("UPDATE identities SET del = 1 WHERE identity_id = ?")->execute([$row['identity_id']]);
        }
    }
}

function remove_rc_identities(string $alias_address): void {
    $rc = rcdb();
    if (!$rc) return;
    // Soft-delete all identities for this alias address
    $rc->prepare("UPDATE identities SET del = 1 WHERE email = ? AND standard = 0")->execute([$alias_address]);
}

function require_auth(): void {
    if (empty($_SESSION['admin_user'])) {
        header('Location: /admin/login.php');
        exit;
    }
    // Expire session after inactivity
    if (isset($_SESSION['last_active']) && (time() - $_SESSION['last_active']) > SESSION_LIFETIME) {
        session_destroy();
        header('Location: /admin/login.php?expired=1');
        exit;
    }
    $_SESSION['last_active'] = time();
    panel_enforce_scope();
}

// ─── Roles: global admins see everything; domain admins only their domains (iRedMail's domain_admins table) ───
const DOMAIN_ADMIN_PAGES = ['domain.php', 'mailbox.php', 'maillog.php', 'import.php', 'security.php'];

/** null = global admin; otherwise the list of domains this admin manages (may be empty = no access). */
function panel_scope(): ?array {
    static $cache = [];
    $u = strtolower(current_user());
    if ($u === '') return [];
    if (array_key_exists($u, $cache)) return $cache[$u];
    $g = db()->prepare('SELECT 1 FROM mailbox WHERE username = ? AND isglobaladmin = 1 AND active = 1'); $g->execute([$u]);
    $st = db()->prepare('SELECT LOWER(domain) FROM domain_admins WHERE username = ? AND active = 1 AND expired > NOW()'); $st->execute([$u]);
    $doms = $st->fetchAll(PDO::FETCH_COLUMN);
    return $cache[$u] = ($g->fetchColumn() || in_array('all', $doms, true)) ? null : array_values(array_unique($doms));
}
function is_global_admin(): bool { return panel_scope() === null; }
function can_domain(string $d): bool { $s = panel_scope(); return $s === null || in_array(strtolower($d), $s, true); }

// Three roles: SUPER ADMIN = iRedMail global-admin mailbox (isglobaladmin = 1, set on the server only; manages the
// panel admins), ADMIN = panel admin account with domain 'ALL' (everything else), DOMAIN ADMIN = listed domains only.
/** Is $u (default: the signed-in admin) a super admin? With $u given, an inactive super-admin mailbox counts too. */
function is_super_admin(?string $u = null): bool {
    static $c = [];
    $self = $u === null; $u = strtolower($self ? current_user() : $u);
    if ($u === '') return false;
    $k = $u . ($self ? '|me' : '');
    if (!array_key_exists($k, $c)) {
        $st = db()->prepare('SELECT 1 FROM mailbox WHERE username = ? AND isglobaladmin = 1' . ($self ? ' AND active = 1' : ''));
        $st->execute([$u]); $c[$k] = (bool)$st->fetchColumn();
    }
    return $c[$k];
}
function panel_role(): string { return is_super_admin() ? 'super' : (is_global_admin() ? 'admin' : 'domain'); }
/** A super admin's own mailbox can be changed only by a super admin. */
function can_change_mailbox(string $u): bool { return is_super_admin() || !is_super_admin($u); }
function deny_super_mailbox(string $u, string $back): void {
    audit('access-denied', $u, ['page' => basename((string)($_SERVER['SCRIPT_NAME'] ?? '')), 'action' => (string)($_POST['action'] ?? '') . ' ' . (string)($_POST['op'] ?? '')], 'failed', 'Super-admin mailbox: change refused');
    flash('danger', "$u belongs to a super admin. Only a super admin can change it.");
    header('Location: ' . $back); exit;
}
function require_super(): void {
    if (is_super_admin()) return;
    audit('access-denied', audit_target($_POST, $_GET), ['page' => basename((string)($_SERVER['SCRIPT_NAME'] ?? ''))], 'failed', 'Super-admin page refused');
    flash('danger', 'Only the super admin can manage panel admins.');
    header('Location: /admin'); exit;
}

/** Deny-by-default for domain admins: only DOMAIN_ADMIN_PAGES, and only for their own domains (checked again on each page). */
function panel_enforce_scope(): void {
    $s = panel_scope();
    if ($s === null) return;
    if (!$s) { audit('login-failed', current_user(), ['why' => 'no domains assigned'], 'failed', 'Domain admin without domains'); $_SESSION = []; session_destroy(); header('Location: /admin/login.php'); exit; }
    $page = basename((string)($_SERVER['SCRIPT_FILENAME'] ?? $_SERVER['SCRIPT_NAME'] ?? ''));
    if (!in_array($page, DOMAIN_ADMIN_PAGES, true)) { header('Location: /admin/domain.php?d=' . urlencode($s[0])); exit; }
}

/** Stop here unless the signed-in admin manages $d. */
function require_domain(string $d): void {
    if (can_domain($d)) return;
    audit('access-denied', $d, ['page' => basename((string)($_SERVER['SCRIPT_NAME'] ?? ''))], 'failed', 'Domain not managed by this admin');
    flash('danger', 'Your account does not manage ' . $d . '.');
    $s = panel_scope(); header('Location: ' . ($s ? '/admin/domain.php?d=' . urlencode($s[0]) : '/admin/login.php')); exit;
}

/** Stop here unless the signed-in admin is a global admin. */
function require_global(): void {
    if (is_global_admin()) return;
    audit('access-denied', audit_target($_POST, $_GET), ['page' => basename((string)($_SERVER['SCRIPT_NAME'] ?? '')), 'action' => (string)($_POST['action'] ?? '') . ' ' . (string)($_POST['op'] ?? '')], 'failed', 'Global-admin action refused');
    flash('danger', 'Only a server administrator can change that.');
    header('Location: ' . (($_SERVER['HTTP_REFERER'] ?? '') && parse_url($_SERVER['HTTP_REFERER'], PHP_URL_HOST) === ($_SERVER['HTTP_HOST'] ?? '') ? $_SERVER['HTTP_REFERER'] : 'login.php')); exit;
}

function current_user(): string {
    return $_SESSION['admin_user'] ?? '';
}

function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string {
    return '<input type="hidden" name="_csrf" value="' . htmlspecialchars(csrf_token()) . '">';
}

function verify_csrf(): void {
    if (empty($_POST['_csrf']) || !hash_equals(csrf_token(), $_POST['_csrf'])) {
        http_response_code(403);
        die('Invalid CSRF token. Please reload and try again.');
    }
    audit_begin();
}

// ─── Password Hashing (SSHA512 — iRedMail compatible) ─────────────

function hash_password(string $plain): string {
    $salt = random_bytes(16);
    $hash = hash('sha512', $plain . $salt, true);
    return '{SSHA512}' . base64_encode($hash . $salt);
}

function verify_password(string $plain, string $stored): bool {
    // Support SSHA512
    if (strpos($stored, '{SSHA512}') === 0) {
        $decoded = base64_decode(substr($stored, 9));
        $hash_bytes = substr($decoded, 0, 64);
        $salt = substr($decoded, 64);
        return hash_equals($hash_bytes, hash('sha512', $plain . $salt, true));
    }
    // Support BCRYPT / BLF-CRYPT
    if (strpos($stored, '{BLF-CRYPT}') === 0) {
        return password_verify($plain, substr($stored, 11));
    }
    if (strpos($stored, '{CRYPT}') === 0) {
        $crypt_hash = substr($stored, 7);
        return hash_equals($crypt_hash, crypt($plain, $crypt_hash));
    }
    return false;
}

// ─── Maildir Path Generation ──────────────────────────────────────

function generate_maildir(string $email, string $domain): string {
    $username = strstr($email, '@', true);
    $chars = str_split(strtolower($username));
    $c1 = $chars[0] ?? '_';
    $c2 = $chars[1] ?? '_';
    $c3 = $chars[2] ?? '_';
    $ts = date('Y.m.d.H.i.s');
    return "{$domain}/{$c1}/{$c2}/{$c3}/{$username}-{$ts}/";
}

// ─── Domain Operations ────────────────────────────────────────────

function get_domains(): array {
    $sql = "SELECT d.*,
                   (SELECT COUNT(*) FROM mailbox m WHERE m.domain = d.domain) AS mailbox_count,
                   (SELECT COUNT(*) FROM alias a WHERE a.domain = d.domain) AS alias_count
            FROM domain d
            ORDER BY d.domain";
    return db()->query($sql)->fetchAll();
}

function get_domain(string $domain): ?array {
    $stmt = db()->prepare("SELECT * FROM domain WHERE domain = ?");
    $stmt->execute([$domain]);
    return $stmt->fetch() ?: null;
}

function add_domain(string $domain, string $description, int $quota_mb, int $max_mailboxes, int $max_aliases): bool {
    $stmt = db()->prepare("INSERT INTO domain (domain, description, quota, mailboxes, aliases, transport, created, modified, active)
                           VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW(), 1)");
    return $stmt->execute([
        strtolower(trim($domain)),
        $description,
        $quota_mb,  // domain-level quota in MB
        $max_mailboxes,
        $max_aliases,
        DEFAULT_TRANSPORT,
    ]);
}

function update_domain(string $domain, string $description, int $quota_mb, int $max_mailboxes, int $max_aliases, int $active): bool {
    $stmt = db()->prepare("UPDATE domain SET description = ?, quota = ?, mailboxes = ?, aliases = ?, active = ?, modified = NOW() WHERE domain = ?");
    return $stmt->execute([$description, $quota_mb, $max_mailboxes, $max_aliases, $active, $domain]);
}

function delete_domain(string $domain): bool {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        // Delete forwardings for this domain
        $pdo->prepare("DELETE FROM forwardings WHERE domain = ?")->execute([$domain]);
        // Delete aliases
        $pdo->prepare("DELETE FROM alias WHERE domain = ?")->execute([$domain]);
        // Delete mailboxes
        $pdo->prepare("DELETE FROM mailbox WHERE domain = ?")->execute([$domain]);
        // Delete domain
        $pdo->prepare("DELETE FROM domain WHERE domain = ?")->execute([$domain]);
        $pdo->commit();
        return true;
    } catch (Exception $e) {
        $pdo->rollBack();
        return false;
    }
}

// ─── Mailbox Operations ───────────────────────────────────────────

function get_mailboxes(?string $domain = null): array {
    $sql = "SELECT m.username, m.name, m.domain, m.quota, m.active, m.created,
                   COALESCE(uq.bytes, 0) AS used_bytes
            FROM mailbox m
            LEFT JOIN used_quota uq ON uq.username = m.username";
    $params = [];
    if ($domain) {
        $sql .= " WHERE m.domain = ?";
        $params[] = $domain;
    }
    $sql .= " ORDER BY m.domain, m.username";
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function get_mailbox(string $username): ?array {
    $stmt = db()->prepare("SELECT * FROM mailbox WHERE username = ?");
    $stmt->execute([$username]);
    return $stmt->fetch() ?: null;
}

function add_mailbox(string $username, string $password, string $name, string $domain, int $quota_mb): bool {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $email = strtolower(trim($username));
        $maildir = generate_maildir($email, $domain);
        $hashed = hash_password($password);
        $quota_bytes = $quota_mb; // iRedMail stores mailbox.quota in MB (Dovecot multiplies by 1048576)

        // Insert mailbox
        $stmt = $pdo->prepare("INSERT INTO mailbox
            (username, password, name, language, mailboxformat, mailboxfolder,
             storagebasedirectory, storagenode, maildir, quota, domain, transport,
             created, modified, active)
            VALUES (?, ?, ?, 'en_US', 'maildir', 'Maildir', ?, ?, ?, ?, ?, ?, NOW(), NOW(), 1)");
        $stmt->execute([
            $email, $hashed, $name,
            DEFAULT_STORAGE_BASE, DEFAULT_STORAGE_NODE,
            $maildir, $quota_bytes, $domain, DEFAULT_TRANSPORT,
        ]);

        // Insert self-forwarding in forwardings table
        $stmt = $pdo->prepare("INSERT INTO forwardings
            (address, forwarding, domain, dest_domain, is_forwarding, active)
            VALUES (?, ?, ?, ?, 1, 1)");
        $stmt->execute([$email, $email, $domain, $domain]);

        $pdo->commit();
        return true;
    } catch (Exception $e) {
        $pdo->rollBack();
        return false;
    }
}

function update_mailbox(string $username, string $name, ?string $password, int $quota_mb, int $active): bool {
    $quota_bytes = $quota_mb; // MB, see add_mailbox()
    if ($password) {
        $hashed = hash_password($password);
        $stmt = db()->prepare("UPDATE mailbox SET name = ?, password = ?, quota = ?, active = ?, passwordlastchange = NOW(), modified = NOW() WHERE username = ?");
        return $stmt->execute([$name, $hashed, $quota_bytes, $active, $username]);
    } else {
        $stmt = db()->prepare("UPDATE mailbox SET name = ?, quota = ?, active = ?, modified = NOW() WHERE username = ?");
        return $stmt->execute([$name, $quota_bytes, $active, $username]);
    }
}

function delete_mailbox(string $username): bool {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM forwardings WHERE address = ? OR forwarding = ?")->execute([$username, $username]);
        $pdo->prepare("DELETE FROM mailbox WHERE username = ?")->execute([$username]);
        $pdo->commit();
        return true;
    } catch (Exception $e) {
        $pdo->rollBack();
        return false;
    }
}

// ─── Alias / Group Operations ─────────────────────────────────────

function get_aliases(?string $domain = null): array {
    $sql = "SELECT a.address, a.name, a.domain, a.active, a.created,
                   (SELECT COUNT(*) FROM forwardings f WHERE f.address = a.address AND f.is_list = 1) AS member_count
            FROM alias a";
    $params = [];
    if ($domain) {
        $sql .= " WHERE a.domain = ?";
        $params[] = $domain;
    }
    $sql .= " ORDER BY a.domain, a.address";
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function get_alias(string $address): ?array {
    $stmt = db()->prepare("SELECT * FROM alias WHERE address = ?");
    $stmt->execute([$address]);
    $alias = $stmt->fetch();
    if (!$alias) return null;

    // Get forwarding members
    $stmt = db()->prepare("SELECT forwarding FROM forwardings WHERE address = ? AND is_list = 1 ORDER BY forwarding");
    $stmt->execute([$address]);
    $alias['members'] = $stmt->fetchAll(PDO::FETCH_COLUMN);
    return $alias;
}

function add_alias(string $address, string $name, string $domain, array $members, bool $reply_to_list = true): bool {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $address = strtolower(trim($address));
        $local   = strstr($address, '@', true);

        // Insert alias record
        $stmt = $pdo->prepare("INSERT INTO alias (address, name, accesspolicy, domain, created, modified, active)
                               VALUES (?, ?, 'public', ?, NOW(), NOW(), 1)");
        $stmt->execute([$address, $name, $domain]);

        // Insert forwarding entries for each member (keeps sender_login_maps working)
        $stmt = $pdo->prepare("INSERT INTO forwardings (address, forwarding, domain, dest_domain, is_list, active)
                               VALUES (?, ?, ?, ?, 1, 1)");
        foreach ($members as $member) {
            $member = strtolower(trim($member));
            if (!$member) continue;
            $dest_domain = substr(strrchr($member, '@'), 1);
            $stmt->execute([$address, $member, $domain, $dest_domain]);
        }

        // Auto-create mlmmj mailing list (reply-to-group)
        $mlid      = generate_mlid();
        $transport = "mlmmj:{$domain}/{$local}";
        $stmt = $pdo->prepare("INSERT INTO maillists
            (address, domain, transport, accesspolicy, name, mlid, created, modified, active)
            VALUES (?, ?, ?, 'public', ?, ?, NOW(), NOW(), 1)");
        $stmt->execute([$address, $domain, $transport, $name, $mlid]);

        $pdo->commit();

        // Create mlmmj filesystem (outside transaction — DB is committed)
        $owner    = $members[0] ?? "postmaster@{$domain}";
        $sub_args = implode(' ', array_map('escapeshellarg', $members));
        mlmmj_exec('create ' . escapeshellarg($domain) . ' ' . escapeshellarg($local)
            . ' ' . escapeshellarg($owner) . ' ' . $sub_args);

        if ($reply_to_list) {
            mlmmj_exec('set-control ' . escapeshellarg($domain) . ' ' . escapeshellarg($local)
                . ' customheaders ' . escapeshellarg("Reply-To: {$address}"));
        }

        // Auto-create Roundcube Send-As identities for all members
        sync_rc_identities($address, $name, $members);

        return true;
    } catch (Exception $e) {
        $pdo->rollBack();
        return false;
    }
}

function update_alias(string $address, string $name, array $members, int $active, bool $reply_to_list = true): bool {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $alias = get_alias($address);
        if (!$alias) throw new Exception('Alias not found');
        $domain = $alias['domain'];
        $local  = strstr($address, '@', true);

        // Update alias record
        $stmt = $pdo->prepare("UPDATE alias SET name = ?, active = ?, modified = NOW() WHERE address = ?");
        $stmt->execute([$name, $active, $address]);

        // Replace forwarding members
        $pdo->prepare("DELETE FROM forwardings WHERE address = ? AND is_list = 1")->execute([$address]);
        $stmt = $pdo->prepare("INSERT INTO forwardings (address, forwarding, domain, dest_domain, is_list, active)
                               VALUES (?, ?, ?, ?, 1, 1)");
        foreach ($members as $member) {
            $member = strtolower(trim($member));
            if (!$member) continue;
            $dest_domain = substr(strrchr($member, '@'), 1);
            $stmt->execute([$address, $member, $domain, $dest_domain]);
        }

        // Sync mlmmj mailing list
        $stmt = $pdo->prepare("SELECT id FROM maillists WHERE address = ?");
        $stmt->execute([$address]);
        if ($stmt->fetch()) {
            // Update existing
            $pdo->prepare("UPDATE maillists SET name = ?, active = ?, modified = NOW() WHERE address = ?")
                ->execute([$name, $active, $address]);
        } else {
            // Create if missing
            $mlid      = generate_mlid();
            $transport = "mlmmj:{$domain}/{$local}";
            $pdo->prepare("INSERT INTO maillists
                (address, domain, transport, accesspolicy, name, mlid, created, modified, active)
                VALUES (?, ?, ?, 'public', ?, ?, NOW(), NOW(), ?)")
                ->execute([$address, $domain, $transport, $name, $mlid, $active]);

            $owner    = $members[0] ?? "postmaster@{$domain}";
            $sub_args = implode(' ', array_map('escapeshellarg', $members));
            mlmmj_exec('create ' . escapeshellarg($domain) . ' ' . escapeshellarg($local)
                . ' ' . escapeshellarg($owner) . ' ' . $sub_args);
        }

        $pdo->commit();

        // Update mlmmj subscribers on filesystem
        $sub_args = implode(' ', array_map('escapeshellarg', $members));
        mlmmj_exec('update-subscribers ' . escapeshellarg($domain) . ' ' . escapeshellarg($local) . ' ' . $sub_args);

        // Update Reply-To
        if ($reply_to_list) {
            mlmmj_exec('set-control ' . escapeshellarg($domain) . ' ' . escapeshellarg($local)
                . ' customheaders ' . escapeshellarg("Reply-To: {$address}"));
        } else {
            mlmmj_exec('set-control ' . escapeshellarg($domain) . ' ' . escapeshellarg($local)
                . ' customheaders __DELETE__');
        }

        // Sync Roundcube identities (add new members, remove old)
        sync_rc_identities($address, $name, $members);

        return true;
    } catch (Exception $e) {
        $pdo->rollBack();
        return false;
    }
}

function delete_alias(string $address): bool {
    $pdo = db();
    $local  = strstr($address, '@', true);
    $domain = substr(strrchr($address, '@'), 1);

    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM forwardings WHERE address = ? AND is_list = 1")->execute([$address]);
        $pdo->prepare("DELETE FROM alias WHERE address = ?")->execute([$address]);
        $pdo->prepare("DELETE FROM maillists WHERE address = ?")->execute([$address]);
        $pdo->commit();

        // Remove mlmmj filesystem
        mlmmj_exec('delete ' . escapeshellarg($domain) . ' ' . escapeshellarg($local));

        // Remove Roundcube Send-As identities
        remove_rc_identities($address);

        return true;
    } catch (Exception $e) {
        $pdo->rollBack();
        return false;
    }
}

// ─── Group Membership Helpers ─────────────────────────────────────

function get_groups_for_domain(string $domain): array {
    // Get all aliases (forwarding-based groups) for a domain
    $stmt = db()->prepare("SELECT address, name FROM alias WHERE domain = ? AND active = 1 ORDER BY address");
    $stmt->execute([$domain]);
    return $stmt->fetchAll();
}

function get_memberships_for_user(string $username): array {
    // Get all alias groups this user is a member of
    $stmt = db()->prepare("SELECT address FROM forwardings WHERE forwarding = ? AND is_list = 1 AND active = 1 ORDER BY address");
    $stmt->execute([$username]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

function update_memberships_for_user(string $username, string $domain, array $selected_groups): bool {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        // Get all alias groups for this domain
        $all_groups = get_groups_for_domain($domain);
        $all_addresses = array_column($all_groups, 'address');

        // Get current memberships (only for groups in this domain)
        $current = [];
        if (!empty($all_addresses)) {
            $placeholders = implode(',', array_fill(0, count($all_addresses), '?'));
            $stmt = $pdo->prepare("SELECT address FROM forwardings WHERE forwarding = ? AND is_list = 1 AND address IN ($placeholders)");
            $stmt->execute(array_merge([$username], $all_addresses));
            $current = $stmt->fetchAll(PDO::FETCH_COLUMN);
        }

        // Groups to add
        $to_add = array_diff($selected_groups, $current);
        // Groups to remove
        $to_remove = array_diff($current, $selected_groups);

        // Add new memberships
        $insert = $pdo->prepare("INSERT INTO forwardings (address, forwarding, domain, dest_domain, is_list, active) VALUES (?, ?, ?, ?, 1, 1)");
        foreach ($to_add as $group_addr) {
            // Verify this group exists in this domain
            if (!in_array($group_addr, $all_addresses)) continue;
            $group_domain = substr(strrchr($group_addr, '@'), 1);
            $insert->execute([$group_addr, $username, $group_domain, $domain]);
        }

        // Remove old memberships
        $delete = $pdo->prepare("DELETE FROM forwardings WHERE address = ? AND forwarding = ? AND is_list = 1");
        foreach ($to_remove as $group_addr) {
            $delete->execute([$group_addr, $username]);
        }

        $pdo->commit();

        // Sync Roundcube identities for added/removed groups
        $rc = rcdb();
        if ($rc) {
            $stmt = $rc->prepare("SELECT user_id FROM users WHERE username = ?");
            $stmt->execute([$username]);
            $rc_user = $stmt->fetch();
            if ($rc_user) {
                $uid = $rc_user['user_id'];
                foreach ($to_add as $group_addr) {
                    $check = $rc->prepare("SELECT identity_id FROM identities WHERE user_id = ? AND email = ? AND del = 0");
                    $check->execute([$uid, $group_addr]);
                    if (!$check->fetch()) {
                        $group_name = strstr($group_addr, '@', true);
                        $rc->prepare("INSERT INTO identities (user_id, changed, del, standard, name, email, `reply-to`, html_signature)
                                      VALUES (?, NOW(), 0, 0, ?, ?, '', 0)")
                            ->execute([$uid, $group_name, $group_addr]);
                    }
                }
                foreach ($to_remove as $group_addr) {
                    $rc->prepare("UPDATE identities SET del = 1 WHERE user_id = ? AND email = ? AND standard = 0")
                        ->execute([$uid, $group_addr]);
                }
            }
        }

        return true;
    } catch (Exception $e) {
        $pdo->rollBack();
        return false;
    }
}

// ─── Dashboard Stats ──────────────────────────────────────────────

function get_stats(): array {
    $pdo = db();
    return [
        'domains'   => $pdo->query("SELECT COUNT(*) FROM domain")->fetchColumn(),
        'mailboxes' => $pdo->query("SELECT COUNT(*) FROM mailbox")->fetchColumn(),
        'aliases'   => $pdo->query("SELECT COUNT(*) FROM alias")->fetchColumn(),
        'lists'     => $pdo->query("SELECT COUNT(*) FROM maillists")->fetchColumn(),
        'quota_used'=> $pdo->query("SELECT COALESCE(SUM(bytes),0) FROM used_quota")->fetchColumn(),
    ];
}

// ─── Flash Messages ───────────────────────────────────────────────

function flash(string $type, string $message): void {
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function get_flash(): ?array {
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $flash;
}

// ─── HTML Helpers ─────────────────────────────────────────────────

function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function format_bytes(int $bytes): string {
    if ($bytes >= 1073741824) return round($bytes / 1073741824, 1) . ' GB';
    if ($bytes >= 1048576) return round($bytes / 1048576, 1) . ' MB';
    if ($bytes >= 1024) return round($bytes / 1024, 1) . ' KB';
    return $bytes . ' B';
}

function format_quota_mb(int $bytes): int {
    // mailbox.quota is MB; older panel versions stored bytes by mistake
    return $bytes >= 1048576 ? (int) round($bytes / 1048576) : $bytes;
}

// ─── Mailing List (mlmmj) Operations ─────────────────────────────

define('MLMMJ_HELPER', '/usr/local/sbin/email-panel-mlmmj');

function mlmmj_exec(string $args): string {
    $cmd = 'sudo ' . escapeshellarg(MLMMJ_HELPER) . ' ' . $args . ' 2>&1';
    $output = [];
    exec($cmd, $output, $rc);
    return trim(implode("\n", $output));
}

function generate_mlid(): string {
    $data = random_bytes(16);
    $data[6] = chr(ord($data[6]) & 0x0f | 0x40); // UUID v4
    $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}

function get_maillists(?string $domain = null): array {
    $sql = "SELECT * FROM maillists";
    $params = [];
    if ($domain) {
        $sql .= " WHERE domain = ?";
        $params[] = $domain;
    }
    $sql .= " ORDER BY domain, address";
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function get_maillist(string $address): ?array {
    $stmt = db()->prepare("SELECT * FROM maillists WHERE address = ?");
    $stmt->execute([$address]);
    $list = $stmt->fetch();
    if (!$list) return null;

    $local  = strstr($address, '@', true);
    $domain = substr(strrchr($address, '@'), 1);

    // Read subscribers
    $output = mlmmj_exec('list-subscribers ' . escapeshellarg($domain) . ' ' . escapeshellarg($local));
    $list['subscribers'] = array_filter(array_map('trim', explode("\n", $output)));

    // Read control files
    $list['owner_email']    = trim(mlmmj_exec('read-control ' . escapeshellarg($domain) . ' ' . escapeshellarg($local) . ' owner'));
    $list['reply_to_list']  = (strpos(mlmmj_exec('read-control ' . escapeshellarg($domain) . ' ' . escapeshellarg($local) . ' customheaders'), 'Reply-To') !== false);
    $prefix_raw = trim(mlmmj_exec('read-control ' . escapeshellarg($domain) . ' ' . escapeshellarg($local) . ' prefix'));
    $list['prefix'] = trim($prefix_raw, '[] ');

    return $list;
}

function add_maillist(string $address, string $name, string $domain, string $description,
                      string $owner, array $subscribers, string $accesspolicy,
                      bool $reply_to_list, string $prefix): bool {
    $pdo = db();
    $local = strstr($address, '@', true);
    $mlid  = generate_mlid();
    $transport = "mlmmj:{$domain}/{$local}";

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("INSERT INTO maillists
            (address, domain, transport, accesspolicy, name, description, mlid, created, modified, active)
            VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), NOW(), 1)");
        $stmt->execute([$address, $domain, $transport, $accesspolicy, $name, $description, $mlid]);

        // Create filesystem structure + subscribers via helper
        $sub_args = implode(' ', array_map('escapeshellarg', $subscribers));
        $result = mlmmj_exec('create ' . escapeshellarg($domain) . ' ' . escapeshellarg($local)
            . ' ' . escapeshellarg($owner) . ' ' . $sub_args);

        if (strpos($result, 'OK') === false) {
            throw new Exception("mlmmj-helper create failed: $result");
        }

        // Set Reply-To header if enabled
        if ($reply_to_list) {
            mlmmj_exec('set-control ' . escapeshellarg($domain) . ' ' . escapeshellarg($local)
                . ' customheaders ' . escapeshellarg("Reply-To: {$address}"));
        }

        // Set subject prefix
        if ($prefix) {
            mlmmj_exec('set-control ' . escapeshellarg($domain) . ' ' . escapeshellarg($local)
                . ' prefix ' . escapeshellarg("[{$prefix}]"));
        }

        // Set access policy control files
        if ($accesspolicy === 'membersonly') {
            mlmmj_exec('set-control ' . escapeshellarg($domain) . ' ' . escapeshellarg($local)
                . ' subonlypost __TOUCH__');
        }

        $pdo->commit();
        return true;
    } catch (Exception $e) {
        $pdo->rollBack();
        return false;
    }
}

function update_maillist(string $address, string $name, string $description,
                         string $owner, array $subscribers, string $accesspolicy,
                         bool $reply_to_list, string $prefix, int $active): bool {
    $pdo = db();
    $local  = strstr($address, '@', true);
    $domain = substr(strrchr($address, '@'), 1);

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("UPDATE maillists SET name = ?, description = ?, accesspolicy = ?, active = ?, modified = NOW() WHERE address = ?");
        $stmt->execute([$name, $description, $accesspolicy, $active, $address]);

        // Update subscribers via helper
        $sub_args = implode(' ', array_map('escapeshellarg', $subscribers));
        mlmmj_exec('update-subscribers ' . escapeshellarg($domain) . ' ' . escapeshellarg($local) . ' ' . $sub_args);

        // Update owner
        mlmmj_exec('set-control ' . escapeshellarg($domain) . ' ' . escapeshellarg($local)
            . ' owner ' . escapeshellarg($owner));

        // Reply-To
        if ($reply_to_list) {
            mlmmj_exec('set-control ' . escapeshellarg($domain) . ' ' . escapeshellarg($local)
                . ' customheaders ' . escapeshellarg("Reply-To: {$address}"));
        } else {
            mlmmj_exec('set-control ' . escapeshellarg($domain) . ' ' . escapeshellarg($local)
                . ' customheaders __DELETE__');
        }

        // Subject prefix
        if ($prefix) {
            mlmmj_exec('set-control ' . escapeshellarg($domain) . ' ' . escapeshellarg($local)
                . ' prefix ' . escapeshellarg("[{$prefix}]"));
        } else {
            mlmmj_exec('set-control ' . escapeshellarg($domain) . ' ' . escapeshellarg($local)
                . ' prefix __DELETE__');
        }

        // Access policy control files
        if ($accesspolicy === 'membersonly') {
            mlmmj_exec('set-control ' . escapeshellarg($domain) . ' ' . escapeshellarg($local)
                . ' subonlypost __TOUCH__');
        } else {
            mlmmj_exec('set-control ' . escapeshellarg($domain) . ' ' . escapeshellarg($local)
                . ' subonlypost __DELETE__');
        }

        $pdo->commit();
        return true;
    } catch (Exception $e) {
        $pdo->rollBack();
        return false;
    }
}

function delete_maillist(string $address): bool {
    $pdo = db();
    $local  = strstr($address, '@', true);
    $domain = substr(strrchr($address, '@'), 1);

    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM maillists WHERE address = ?")->execute([$address]);
        mlmmj_exec('delete ' . escapeshellarg($domain) . ' ' . escapeshellarg($local));
        $pdo->commit();
        return true;
    } catch (Exception $e) {
        $pdo->rollBack();
        return false;
    }
}
