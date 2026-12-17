<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Alerts — where alerts go (email / Telegram), thresholds, test, recent alerts.
 * The checks run every 2 minutes in /usr/local/sbin/email-panel-alerts (cron).
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/ext-lib.php';
require_once __DIR__ . '/controller-lib.php';
require_auth();

const RULES = [
    'volume'     => ['Mass sending',            'A mailbox sends more than N messages in 10 minutes', 'volume_threshold', 60],
    'throttle'   => ['Sending limit hit',       'A mailbox is refused by its sending limit', '', 0],
    'newnet'     => ['Login from a new network','A mailbox logs in successfully from a network it has not used in 30 days', '', 0],
    'failburst'  => ['Password guessing',       'One mailbox gets N failed logins in 10 minutes', 'fail_threshold', 10],
    'spray'      => ['Password spraying',       'One IP fails logins on N different mailboxes in 10 minutes', 'spray_threshold', 5],
    'reputation' => ['Sender reputation',       'Receiving servers refuse our mail (poor reputation, blocklist, spam rate) from N different domains within an hour', 'rep_threshold', 3],
    'queue'      => ['Mail queue growing',      'More than N messages waiting in the outgoing queue', 'queue_threshold', 100],
    'health'     => ['Server health',           'Service down, certificate expiring, disk nearly full, IP blacklisted, DNS records changed', '', 0],
    'panel'      => ['Panel security',          'Panel sign-ins, lockouts, 2FA changes, account lockdowns', '', 0],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = $_POST['action'] ?? '';
    if ($act === 'save') {
        $emails = array_filter(array_map('trim', preg_split('/[\s,;]+/', (string)($_POST['alert_emails'] ?? ''))));
        $bad = array_filter($emails, fn($e) => !filter_var($e, FILTER_VALIDATE_EMAIL));
        $tok = trim((string)($_POST['tg_token'] ?? ''));
        $chat = trim((string)($_POST['tg_chat'] ?? ''));
        if ($bad) {
            flash('danger', 'Not a valid email: ' . implode(', ', $bad));
        } elseif ($tok !== '' && $tok !== '[unchanged]' && !preg_match('/^\d{5,12}:[A-Za-z0-9_-]{30,50}$/', $tok)) {
            flash('danger', 'That does not look like a Telegram bot token (123456789:AA…).');
        } elseif ($chat !== '' && !preg_match('/^-?\d{3,20}$|^@[A-Za-z0-9_]{4,64}$/', $chat)) {
            flash('danger', 'Telegram chat ID must be a number (e.g. -1001234567890) or @channelname.');
        } else {
            ep_setting_set('alert_emails', implode(',', $emails));
            if ($tok !== '[unchanged]') ep_setting_set('tg_token', $tok);
            ep_setting_set('tg_chat', $chat);
            foreach (RULES as $k => $r) {
                ep_setting_set('rule_' . $k, !empty($_POST['rule'][$k]) ? '1' : '0');
                if ($r[2] !== '') {
                    $v = (int)($_POST[$r[2]] ?? $r[3]);
                    ep_setting_set($r[2], (string)max(1, min(100000, $v)));
                }
            }
            flash('success', 'Alert settings saved.');
        }
    } elseif ($act === 'watchdog') {   // M-15
        $url = trim((string)($_POST['ping_url'] ?? ''));
        if ($url !== '' && !preg_match('~^https://[A-Za-z0-9.-]+(:[0-9]+)?(/[A-Za-z0-9._\~/%-]*)?$~', $url)) {
            flash('danger', 'The heartbeat URL must be a plain https:// address (no query string).');
        } else {
            ep_setting_set('watchdog_ping_url', $url);
            ep_setting_set('watchdog_restart', !empty($_POST['restart']) ? '1' : '0');
            audit('watchdog', SITE_HOST, ['ping' => $url !== '', 'restart' => !empty($_POST['restart'])], 'ok', 'Watchdog settings saved');
            flash('success', 'Watchdog settings saved.');
        }
    } elseif ($act === 'test') {
        alert_event('test', 'info', 'Test alert from the ' . brand_admin(), 'If you can read this, alerts reach you. Sent by ' . current_user() . ' from ' . client_ip() . '.', 'test:' . time());
        $r = tool_exec(['alerts-run']);
        flash(!empty($r['ok']) ? 'success' : 'danger', !empty($r['ok']) ? 'Test alert sent: ' . ($r['message'] ?? '') : 'Could not run the alert job: ' . ($r['error'] ?? ''));
    }
    header('Location: alerts.php');
    exit;
}

$recent = ep_db()->query('SELECT ts, kind, severity, title, body, sent, sent_ts FROM events ORDER BY id DESC LIMIT 60')->fetchAll();
$tok_set = ep_setting('tg_token') !== '';
$last_run = (int)ep_setting('last_run', '0');
$wd = controller_json('watchdog', ['status']);

layout_start('Alerts', 'alerts');
ext_styles();
$sev = ['high' => 'badge-off', 'medium' => 'badge-neutral', 'info' => 'badge-ok'];
?>
<?php if (!$last_run || time() - $last_run > 600): ?>
<div class="alert alert-warning">The alert job has not run in the last 10 minutes<?= $last_run ? ' (last ' . h(fmt_ago($last_run)) . ')' : '' ?>.</div>
<?php endif; ?>

<form method="post" class="card">
    <?= csrf_field() ?><input type="hidden" name="action" value="save">
    <h2 class="card-title">Send alerts to</h2>
    <div class="form-group"><label>Email address(es), comma separated</label>
        <input type="text" name="alert_emails" value="<?= h(ep_setting('alert_emails')) ?>" style="width:100%"></div>
    <div class="card-row">
        <div class="form-group flex-1"><label>Telegram bot token <span class="text-muted x-small">(optional)</span></label>
            <input type="text" name="tg_token" value="<?= $tok_set ? '[unchanged]' : '' ?>" placeholder="123456789:AA…" style="width:100%" autocomplete="off"></div>
        <div class="form-group flex-1"><label>Telegram chat ID</label>
            <input type="text" name="tg_chat" value="<?= h(ep_setting('tg_chat')) ?>" placeholder="-1001234567890" style="width:100%"></div>
    </div>
    <p class="x-hint">Telegram: create a bot with @BotFather, add it to your NOC group, then put the group's chat ID here. Leave empty for email only.</p>

    <h2 class="card-title" style="margin-top:14px">What to alert on</h2>
    <div class="x-grid">
    <?php foreach (RULES as $k => $r): ?>
        <label><input type="checkbox" name="rule[<?= h($k) ?>]" value="1" <?= ep_setting('rule_' . $k, '1') === '1' ? 'checked' : '' ?>>
            <span><strong><?= h($r[0]) ?></strong><small><?= h($r[1]) ?></small>
            <?php if ($r[2] !== ''): ?><small>N = <input type="number" min="1" name="<?= h($r[2]) ?>" value="<?= h(ep_setting($r[2], (string)$r[3])) ?>" style="width:80px;padding:3px 6px"></small><?php endif; ?>
            </span></label>
    <?php endforeach; ?>
    </div>
    <p class="x-hint">The same alert is not repeated within an hour. Checks run every 2 minutes.</p>
    <div class="form-actions" style="margin-top:12px"><button class="btn btn-primary" type="submit">Save</button></div>
</form>

<form method="post" class="card">
    <?= csrf_field() ?><input type="hidden" name="action" value="watchdog">
    <h2 class="card-title">Watchdog</h2>
    <p class="x-small">Every minute the server checks that it answers like a mail server should: sending (SMTP), apps (IMAP) and the web. Two failed checks in a row raise a high alert.</p>
    <?php if (!empty($wd['ts'])): ?>
    <p><?php foreach (($wd['probes'] ?? []) as $n => $p): ?><span class="badge <?= $p['ok'] ? 'badge-ok' : 'badge-off' ?>" style="margin-right:6px"><?= h(strtoupper($n)) ?> <?= $p['ok'] ? 'answers' : 'not answering' ?></span><?php endforeach; ?>
      <span class="x-hint">checked <?= h(fmt_ago((int)$wd['ts'])) ?></span></p>
    <?php if (!empty($wd['restarts'])): ?><p class="x-small">Restarted in the last hour: <?= h(implode(', ', array_map(fn($k, $v) => $k . ' (' . count($v) . '×)', array_keys($wd['restarts']), $wd['restarts']))) ?></p><?php endif; ?>
    <?php else: ?><div class="alert alert-warning">The watchdog has not run yet (cron <span class="mono">gencore-watchdog</span>).</div><?php endif; ?>
    <?php if (($wd['mode'] ?? 'server') === 'server'): ?>
    <label class="x-small"><input type="checkbox" name="restart" value="1" <?= ep_setting('watchdog_restart', '1') !== '0' ? 'checked' : '' ?>> Restart a mail service that has stopped (at most 3 times an hour, each one alerted)</label>
    <?php endif; ?>
    <div class="field" style="margin-top:10px"><label for="wdp">Heartbeat URL (optional)</label>
      <input id="wdp" type="url" name="ping_url" value="<?= h(ep_setting('watchdog_ping_url')) ?>" placeholder="https://hc-ping.com/your-check-id" style="width:100%">
      <small class="x-hint">A dead server cannot send alerts. Give an outside service such as healthchecks.io or Uptime Kuma (push monitor) a check, and paste its URL here: the server calls it every minute while all is well and <span class="mono">URL/fail</span> when not, so you are told when the calls stop.</small></div>
    <div class="form-actions" style="margin-top:12px"><button class="btn btn-primary" type="submit">Save</button></div>
</form>

<form method="post" class="card x-tools">
    <?= csrf_field() ?><input type="hidden" name="action" value="test">
    <button class="btn btn-ghost" type="submit">Send a test alert now</button>
    <span class="x-hint">Last check: <?= $last_run ? h(fmt_ago($last_run)) : 'never' ?></span>
</form>

<div class="card">
    <h2 class="card-title">Recent alerts</h2>
    <table class="table"><thead><tr><th>Time</th><th>Level</th><th>Alert</th><th>Delivered</th></tr></thead><tbody>
    <?php foreach ($recent as $e): ?>
        <tr><td class="x-small"><?= h(date('d M H:i', (int)$e['ts'])) ?></td>
            <td><span class="badge <?= $sev[$e['severity']] ?? 'badge-neutral' ?>"><?= h((string)$e['severity']) ?></span></td>
            <td><strong class="x-small"><?= h((string)$e['title']) ?></strong>
                <?php if ($e['body']): ?><details class="x-det"><summary>details</summary><pre><?= h((string)$e['body']) ?></pre></details><?php endif; ?></td>
            <td class="x-small"><?= $e['sent'] == 1 ? h(date('H:i', (int)$e['sent_ts'])) : ($e['sent'] == 2 ? 'muted (repeat)' : ($e['sent'] == 3 ? 'rule off' : 'pending')) ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$recent): ?><tr><td colspan="4" class="text-muted">No alerts yet.</td></tr><?php endif; ?>
    </tbody></table>
</div>
<?php layout_end(); ?>
