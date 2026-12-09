<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/** Hourly cron (www-data): today's storage per mailbox -> emailpanel.mb_usage (one row per mailbox per day, latest value wins). */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/lib2.php';
$rows = db()->query('SELECT m.username, m.domain, COALESCE(u.bytes, 0) bytes, COALESCE(u.messages, 0) messages FROM mailbox m LEFT JOIN used_quota u ON u.username = m.username')->fetchAll();
$st = ep_db()->prepare('INSERT INTO mb_usage (day, username, domain, bytes, messages) VALUES (CURDATE(), ?, ?, ?, ?)
    ON DUPLICATE KEY UPDATE bytes = VALUES(bytes), messages = VALUES(messages), domain = VALUES(domain)');
foreach ($rows as $r) $st->execute([strtolower($r['username']), strtolower($r['domain']), max(0, (int)$r['bytes']), max(0, (int)$r['messages'])]);
ep_db()->exec('DELETE FROM mb_usage WHERE day < CURDATE() - INTERVAL 400 DAY');
echo date('Y-m-d H:i:s'), ' usage: ', count($rows), " mailboxes\n";
