<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/** Weekly report: preview, recipients, on/off, send now. The Monday 09:00 run is report-cli.php (cron). */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/report-lib.php';
require_auth();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = $_POST['action'] ?? '';
    if ($act === 'save') {
        $bad = []; $ok = [];
        foreach (preg_split('/[\s,;]+/', strtolower(trim((string)($_POST['recipients'] ?? '')))) as $a) {
            if ($a === '') continue;
            if (filter_var($a, FILTER_VALIDATE_EMAIL) && strlen($a) <= 190) $ok[$a] = true; else $bad[] = $a;
        }
        if ($bad) flash('danger', 'Not saved. Not an email address: ' . implode(', ', array_slice($bad, 0, 3)));
        elseif (count($ok) > 10) flash('danger', 'Not saved. Up to 10 recipients.');
        else {
            ep_setting_set('report_recipients', implode(', ', array_keys($ok)));
            ep_setting_set('report_enabled', !empty($_POST['enabled']) ? '1' : '0');
            audit('report-settings', 'weekly-report', ['recipients' => array_keys($ok), 'enabled' => !empty($_POST['enabled'])], 'ok', 'Weekly report settings saved');
            flash('success', 'Saved. ' . (!empty($_POST['enabled']) ? 'The report goes out every Monday at 09:00 to ' . count($ok) . ' recipient(s).' : 'The Monday report is switched off.'));
        }
    } elseif ($act === 'send') {
        $to = rpt_recipients();
        [$s, $hh, $t] = rpt_build('week');
        $err = rpt_send($to, $s, $hh, $t);
        ep_setting_set('report_last', json_encode(['ts' => time(), 'to' => $to, 'err' => $err, 'by' => current_user()]));
        audit('report-send', implode(', ', $to), ['manual' => true], $err ? 'failed' : 'ok', $err ?: 'Weekly report sent');
        flash($err ? 'danger' : 'success', $err ? 'Not sent: ' . $err : 'Sent to ' . implode(', ', $to) . '. It should arrive within a minute.');
    }
    header('Location: reports.php');
    exit;
}

$mode = ($_GET['mode'] ?? '') === 'rolling' ? 'rolling' : 'week';
$t0 = microtime(true);
[$subject, $html] = rpt_build($mode);
$ms = (int)((microtime(true) - $t0) * 1000);
$to = rpt_recipients();
$enabled = ep_setting('report_enabled', '1') === '1';
$last = json_decode(ep_setting('report_last', ''), true);

layout_start('Weekly report', 'reports', ['crumbs' => [['Administration', null]],
    'sub' => 'A one-page summary emailed every Monday at 09:00: mail volume, attacks, alerts, storage and housekeeping.',
    'actions' => '<form method="post" class="d-inline">' . csrf_field() . '<input type="hidden" name="action" value="send"><button class="btn p" type="submit"'
        . ($to ? ' data-confirm="Send the report for the last complete week to ' . h(implode(', ', $to)) . ' now?" data-confirm-label="Send now"' : ' disabled title="Add a recipient first"') . '>Send now</button></form>']);
?>
<div class="grid g-2">
  <div class="card flush" style="background:#f4f6fa">
    <h3 style="padding:14px 18px 0">Preview<span class="grow"></span>
      <span class="seg seg-sm"><a href="reports.php" class="<?= $mode === 'week' ? 'on' : '' ?>">Last full week</a><a href="reports.php?mode=rolling" class="<?= $mode === 'rolling' ? 'on' : '' ?>">Last 7 days</a></span></h3>
    <div class="note" style="padding:4px 18px 10px">Subject: <b><?= h($subject) ?></b> · built in <?= $ms ?> ms</div>
    <iframe title="Report preview" sandbox="" srcdoc="<?= h($html) ?>" style="width:100%;height:1500px;border:0;display:block;background:#f4f6fa"></iframe>
  </div>
  <div style="display:flex;flex-direction:column;gap:16px;min-width:0">
    <form class="card" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="save">
      <h3>Schedule and recipients</h3>
      <div class="field"><label for="rcp">Send to</label>
        <textarea id="rcp" name="recipients" rows="4" placeholder="one address per line"><?= h(implode("\n", $to)) ?></textarea>
        <small>One address per line, up to 10. Any address works, including management's personal mail.</small></div>
      <label class="checkbox-label mt-3"><input type="checkbox" name="enabled" value="1"<?= $enabled ? ' checked' : '' ?>> Send automatically every Monday at 09:00</label>
      <div class="actions"><button class="btn p" type="submit">Save</button></div>
    </form>
    <div class="card"><h3>Delivery</h3>
      <dl class="kv">
        <dt>Status</dt><dd><?= $enabled ? pill('On', 'ok') . ' Mondays 09:00' : pill('Off', 'n') ?></dd>
        <dt>Covers</dt><dd>Monday to Sunday of the week before</dd>
        <dt>From</dt><dd><?= h(RPT_FROM) ?></dd>
        <dt>Last sent</dt><dd><?php if ($last): ?><?= h(date('D j M Y, H:i', (int)$last['ts'])) ?> · <?= $last['err'] ? pill('failed', 'b') . ' ' . h($last['err']) : pill('sent', 'ok') ?><div class="note"><?= h(implode(', ', $last['to'] ?? [])) ?><?= !empty($last['by']) ? ' · by ' . h($last['by']) : ' · automatic' ?></div><?php else: ?>never<?php endif; ?></dd>
      </dl>
    </div>
    <div class="card"><h3>What is in it</h3>
      <div class="note" style="line-height:1.6">Status line (services, blacklists, TLS, disk, queue) · received, sent, refused and bounced with the change from the week before · sign-ins and password attacks · day-by-day table · top senders and receivers · <b>sending bursts</b> (200+ messages in an hour from one mailbox: the usual sign of a stolen password) · most targeted mailboxes and attacking IPs · <b>DMARC</b> (how much mail in your name passed, and any server spoofing your domains) · alerts · storage per domain and largest mailboxes · housekeeping suggestions · who changed what in the panel.</div>
    </div>
  </div>
</div>
<?php layout_end();
