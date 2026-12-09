<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Fail2ban — view banned IPs, why they were banned, unban / ban.
 * Actions go through the root helper /usr/local/sbin/email-panel-f2b (sudo),
 * details (country, failures, log lines) come from iRedMail's fail2ban.banned table.
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/f2b-config.php';
require_auth();

function f2b_helper(array $args): array {
    $cmd = 'sudo -n ' . escapeshellarg(F2B_HELPER);
    foreach ($args as $a) {
        $cmd .= ' ' . escapeshellarg($a);
    }
    $output = [];
    exec($cmd . ' 2>/dev/null', $output, $rc);
    $data = json_decode(implode("\n", $output), true);
    if (!is_array($data)) {
        return ['ok' => false, 'error' => 'Helper returned no data (rc=' . $rc . ').'];
    }
    return $data;
}

function f2b_db(): ?PDO {
    try {
        $dsn = 'mysql:host=127.0.0.1;port=3306;dbname=fail2ban;charset=utf8mb4';
        return new PDO($dsn, F2B_DB_USER, F2B_DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } catch (Throwable $e) {
        return null;
    }
}

function fmt_duration(int $s): string {
    if ($s < 0) return 'permanent';
    if ($s % 86400 === 0) return ($s / 86400) . 'd';
    if ($s % 3600 === 0)  return ($s / 3600) . 'h';
    if ($s % 60 === 0)    return ($s / 60) . 'm';
    return $s . 's';
}

// ─── POST actions ─────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = $_POST['action'] ?? '';
    $ip  = trim($_POST['ip'] ?? '');

    $net  = trim((string)($_POST['net'] ?? ''));
    $note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 120);
    if ($act === 'ignore-add' || $act === 'ignore-del') {
        $r = f2b_helper([$act, $net]);
        if (!empty($r['ok'])) {
            $key = 'ignore_note:' . strtolower($net);
            if ($act === 'ignore-add' && $note !== '') ep_setting_set($key, $note);
            if ($act === 'ignore-del') ep_db()->prepare('DELETE FROM settings WHERE k = ?')->execute([$key]);
            alert_event('panel-whitelist', 'high', 'Fail2ban whitelist ' . ($act === 'ignore-add' ? 'ADD ' : 'REMOVE ') . $net . ' by ' . current_user(),
                        $note, 'panel-whitelist:' . $net . ':' . time());
        }
    } elseif ($act === 'ignore-note') {
        ep_setting_set('ignore_note:' . strtolower($net), $note);
        $r = ['ok' => true, 'message' => "Note saved for $net."];
    } elseif ($act === 'unban') {
        $r = f2b_helper(['unban', $ip]);
    } elseif ($act === 'ban') {
        $r = f2b_helper(['ban', (string)($_POST['jail'] ?? ''), $ip]);
    } else {
        $r = ['ok' => false, 'error' => 'Unknown action.'];
    }
    if (!empty($r['ok'])) {
        error_log('email-panel fail2ban: ' . current_user() . ' ' . $act . ' ' . $ip);
        flash('success', $r['message'] ?? 'Done.');
    } else {
        flash('danger', $r['error'] ?? 'Failed.');
    }
    $_SESSION['f2b_fresh'] = 1;
    header('Location: fail2ban.php');
    exit;
}

// ─── Gather data ──────────────────────────────────────────────────
$cache = '/var/cache/email-panel/f2b-status.json';
$st = null;
if (empty($_SESSION['f2b_fresh']) && is_readable($cache) && time() - filemtime($cache) < 180) $st = json_decode((string)file_get_contents($cache), true);
if (!$st) $st = f2b_helper(['status']);
unset($_SESSION['f2b_fresh']);
$jails  = $st['jails'] ?? [];
$details = [];
$pdo = f2b_db();
if ($pdo) {
    foreach ($pdo->query("SELECT ip, jail, country, rdns, failures, loglines, timestamp FROM banned") as $r) {
        $details[$r['jail'] . '|' . $r['ip']] = $r;
    }
}

$rows = [];
$total_banned = 0;
foreach ($jails as $jname => $j) {
    $total_banned += (int)$j['currently_banned'];
    foreach ($j['banned'] as $ip) {
        $d = $details[$jname . '|' . $ip] ?? null;
        $ts = $d ? strtotime($d['timestamp']) : null;
        $bantime = $j['bantime'];
        $lines = [];
        if ($d && $d['loglines']) {
            $raw = (string)base64_decode(str_replace(["\n", "\r"], '', $d['loglines']), true);
            $lines = preg_split('/ (?=[A-Z][a-z]{2} {1,2}\d{1,2} \d\d:\d\d:\d\d )/', trim($raw));
        }
        $rows[] = [
            'ip'       => $ip,
            'jail'     => $jname,
            'country'  => ($st['geo'][$ip] ?? '') ?: ($d['country'] ?? ''),
            // iRedMail sometimes stores dig's error text here; keep real hostnames only
            'rdns'     => preg_match('/^[A-Za-z0-9.-]+\.?$/', trim((string)($d['rdns'] ?? ''))) ? rtrim(trim($d['rdns']), '.') : '',
            'failures' => $d['failures'] ?? null,
            'ts'       => $ts,
            'expires'  => ($ts && $bantime !== null && $bantime >= 0) ? $ts + $bantime : null,
            'lines'    => $lines,
        ];
    }
}
usort($rows, fn($a, $b) => ($b['ts'] ?? 0) <=> ($a['ts'] ?? 0));

layout_start('Fail2ban', 'fail2ban');
?>
<style>
.f2b-why summary { cursor: pointer; color: var(--accent, #2563eb); font-size: 12px; }
.f2b-why pre { white-space: pre-wrap; word-break: break-all; font-size: 11px; max-width: 640px;
               background: rgba(127,127,127,.08); padding: 8px; border-radius: 6px; margin: 6px 0 0; }
.f2b-ip { font-family: ui-monospace, Menlo, Consolas, monospace; }
.f2b-tools { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
.f2b-tools input, .f2b-tools select { padding: 7px 10px; }
.f2b-small { font-size: 12px; }
</style>

<?php if (empty($st['ok'])): ?>
<div class="alert alert-danger">Could not read fail2ban status: <?= h((string)($st['error'] ?? 'unknown error')) ?></div>
<?php endif; ?>

<div class="grid g-jails">
    <div class="jail jtotal"><div class="jt"><b>Banned now</b></div><div class="jv"><span class="num"><?= (int)$total_banned ?></span> IPs</div><div class="note">All jails. Bans lift automatically when they expire.</div></div>
    <?php foreach ($jails as $jname => $j): $jd = P2_JAILS[$jname] ?? [$jname, '']; ?>
    <a class="jail" href="fail2ban.php?jail=<?= urlencode($jname) ?>">
        <div class="jt"><b><?= h($jd[0]) ?></b><?= pill($jname, 'n') ?></div>
        <div class="jv"><span class="num"><?= (int)$j['currently_banned'] ?></span> banned<?= (int)$j['currently_failed'] ? ' · <span class="num">' . (int)$j['currently_failed'] . '</span> failing now' : '' ?></div>
        <div class="note"><?= h($jd[1]) ?><?= $j['bantime'] !== null ? ' · bans last ' . h(fmt_duration((int)$j['bantime'])) : '' ?></div>
    </a>
    <?php endforeach; ?>
</div>

<div class="card">
    <h2 class="card-title">Ban an IP manually</h2>
    <form method="post" class="f2b-tools">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="ban">
        <input type="text" name="ip" placeholder="IP address, e.g. 203.0.113.7" required>
        <select name="jail">
            <?php foreach (array_keys($jails) as $jname): ?>
            <option value="<?= h($jname) ?>" <?= $jname === 'dovecot' ? 'selected' : '' ?>><?= h($jname) ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="btn btn-primary">Ban</button>
        <span class="text-muted f2b-small">Office, own servers and private ranges are refused.</span>
    </form>
</div>

<div class="page-toolbar">
    <div class="toolbar-left f2b-tools">
        <input type="search" id="f2bSearch" placeholder="Search IP, country, jail…">
        <select id="f2bJail">
            <option value="">All jails</option>
            <?php foreach (array_keys($jails) as $jname): ?>
            <option value="<?= h($jname) ?>"><?= h($jname) ?></option>
            <?php endforeach; ?>
        </select>
        <span class="toolbar-info" id="f2bCount"><?= count($rows) ?> banned</span>
    </div>
</div>

<div class="card">
<table class="table" id="f2bTable">
    <thead>
    <tr><th>IP</th><th>Jail</th><th>Location</th><th>Failures</th><th>Banned at</th><th>Expires</th><th>Why</th><th></th></tr>
    </thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
    <tr data-jail="<?= h($r['jail']) ?>" data-text="<?= h(strtolower($r['ip'] . ' ' . $r['jail'] . ' ' . $r['country'] . ' ' . $r['rdns'])) ?>">
        <td><strong class="f2b-ip"><?= h($r['ip']) ?></strong>
            <?php if ($r['rdns']): ?><div class="text-muted f2b-small"><?= h($r['rdns']) ?></div><?php endif; ?></td>
        <td><span class="badge badge-neutral"><?= h($r['jail']) ?></span></td>
        <td><?= h($r['country'] ?: '—') ?></td>
        <td><?= $r['failures'] !== null ? (int)$r['failures'] : '—' ?></td>
        <td class="f2b-small"><?= $r['ts'] ? h(date('d M H:i', $r['ts'])) : '—' ?></td>
        <td class="f2b-small nowrap" title="<?= $r['expires'] ? h(date('d M Y H:i', $r['expires'])) : '' ?>"><?= h(until2($r['expires'])) ?></td>
        <td>
            <?php if ($r['lines']): ?>
            <details class="f2b-why"><summary><?= count($r['lines']) ?> log line<?= count($r['lines']) !== 1 ? 's' : '' ?></summary>
                <pre><?= h(implode("\n", $r['lines'])) ?></pre></details>
            <?php else: ?><span class="text-muted f2b-small">—</span><?php endif; ?>
        </td>
        <td class="actions-cell">
            <form method="post" style="display:inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="unban">
                <input type="hidden" name="ip" value="<?= h($r['ip']) ?>">
                <button type="submit" class="btn btn-xs btn-danger-ghost" data-confirm="Unban <?= h($r['ip']) ?> from all jails?">Unban</button>
            </form>
        </td>
    </tr>
    <?php endforeach; ?>
    <?php if (empty($rows)): ?>
    <tr><td colspan="8" class="text-muted">Nothing is banned right now.</td></tr>
    <?php endif; ?>
    </tbody>
</table>
</div>

<div class="card-row">
    <div class="card flex-1">
        <h2 class="card-title" id="whitelist">Never banned (whitelist)</h2>
        <p class="text-muted f2b-small">Addresses here can fail passwords forever without being banned — keep it to networks you control.
           Changes apply to all jails immediately (no restart); jail.local is backed up on every change.</p>
        <table class="table">
            <thead><tr><th>Network</th><th>Owner / location</th><th>Note</th><th></th></tr></thead>
            <tbody>
            <?php foreach (($st['ignoreip'] ?? []) as $n):
                $sys = in_array($n, ['127.0.0.1', '127.0.0.0/8', '::1'], true); ?>
            <tr>
                <td class="f2b-ip"><strong><?= h($n) ?></strong></td>
                <td class="f2b-small"><?= h(($st['geo'][$n] ?? '') ?: '—') ?></td>
                <td class="f2b-small">
                    <form method="post" class="f2b-tools" style="gap:4px"><?= csrf_field() ?>
                        <input type="hidden" name="action" value="ignore-note"><input type="hidden" name="net" value="<?= h($n) ?>">
                        <input type="text" name="note" value="<?= h(ep_setting('ignore_note:' . strtolower($n), $sys ? 'This server (loopback)' : '')) ?>" placeholder="who / why" style="width:150px;padding:4px 6px" <?= $sys ? 'disabled' : '' ?>>
                        <?php if (!$sys): ?><button class="btn btn-xs btn-ghost" type="submit">Save</button><?php endif; ?>
                    </form>
                </td>
                <td class="actions-cell"><?php if (!$sys): ?>
                    <form method="post" style="display:inline"><?= csrf_field() ?>
                        <input type="hidden" name="action" value="ignore-del"><input type="hidden" name="net" value="<?= h($n) ?>">
                        <button class="btn btn-xs btn-danger-ghost" type="submit" data-confirm="Remove <?= h($n) ?> from the whitelist? Repeated failed logins from it will then be banned.">Remove</button>
                    </form><?php endif; ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <form method="post" class="f2b-tools" style="margin-top:10px"><?= csrf_field() ?>
            <input type="hidden" name="action" value="ignore-add">
            <input type="text" name="net" placeholder="IP or network, e.g. 203.0.113.0/24" required style="min-width:220px">
            <input type="text" name="note" placeholder="note (who / why)" style="min-width:160px">
            <button class="btn btn-primary" type="submit">Add to whitelist</button>
        </form>
        <p class="text-muted f2b-small">Max /16. Adding a network also unbans any of its addresses that are banned now. Every change raises an alert.</p>
    </div>
    <div class="card flex-1">
        <h2 class="card-title" id="static">Permanent firewall blocks</h2>
        <p class="text-muted f2b-small">Manual nftables drop rules — not part of fail2ban, never expire. Changed on the server only.</p>
        <table class="table">
            <thead><tr><th>IP</th><th>Reason</th><th>Packets dropped</th></tr></thead>
            <tbody>
            <?php foreach (($st['static'] ?? []) as $s): ?>
            <tr><td class="f2b-ip"><?= h((string)$s['ip']) ?></td><td class="f2b-small"><?= h((string)$s['comment']) ?></td><td><?= (int)$s['packets'] ?></td></tr>
            <?php endforeach; ?>
            <?php if (empty($st['static'])): ?>
            <tr><td colspan="3" class="text-muted">None.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
(function () {
    const q = document.getElementById('f2bSearch'), jsel = document.getElementById('f2bJail'),
          cnt = document.getElementById('f2bCount'),
          rows = document.querySelectorAll('#f2bTable tbody tr[data-jail]');
    function apply() {
        const t = q.value.trim().toLowerCase(), j = jsel.value;
        let n = 0;
        rows.forEach(r => {
            const show = (!t || r.dataset.text.includes(t)) && (!j || r.dataset.jail === j);
            r.style.display = show ? '' : 'none';
            if (show) n++;
        });
        cnt.textContent = n + ' banned';
    }
    var pj = new URLSearchParams(location.search).get('jail');
    if (pj && Array.prototype.some.call(jsel.options, function (o) { return o.value === pj; })) { jsel.value = pj; apply(); }
    q.addEventListener('input', apply);
    jsel.addEventListener('change', apply);
})();
</script>
<?php layout_end(); ?>
