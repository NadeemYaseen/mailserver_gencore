<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/** Monday 09:00 cron (www-data): email the weekly report. --force sends even if this week's report already went out. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/report-lib.php';

$force = in_array('--force', $argv, true);
$stamp = date('Y-m-d H:i:s') . ' weekly-report: ';
if (!$force && ep_setting('report_enabled', '1') !== '1') { echo $stamp, "switched off\n"; exit(0); }
[$from, $to_ts] = rpt_period('week');
$last = json_decode(ep_setting('report_last', ''), true);
if (!$force && $last && empty($last['err']) && (int)$last['ts'] >= $to_ts && empty($last['by'])) { echo $stamp, "already sent this week\n"; exit(0); }

$to = rpt_recipients();
[$subject, $html, $text] = rpt_build('week');
$err = rpt_send($to, $subject, $html, $text);
ep_setting_set('report_last', json_encode(['ts' => time(), 'to' => $to, 'err' => $err, 'by' => '']));
audit('report-send', implode(', ', $to), ['manual' => false], $err ? 'failed' : 'ok', $err ?: 'Weekly report sent (scheduled)', 'system');
echo $stamp, $err ? "FAILED $err\n" : 'sent to ' . implode(', ', $to) . "\n";
exit($err ? 1 : 0);
