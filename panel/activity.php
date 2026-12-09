<?php
// SPDX-License-Identifier: GPL-3.0-or-later
require_once __DIR__ . '/lib2.php';
require_auth();
$u = (string)($_GET['user'] ?? '');
header('Location: ' . (valid_email($u) ? 'mailbox.php?' . http_build_query(['u' => $u, 'tab' => 'signins', 'days' => (int)($_GET['days'] ?? 7)]) : 'domains.php'));
