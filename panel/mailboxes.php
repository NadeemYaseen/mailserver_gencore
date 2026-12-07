<?php
require_once __DIR__ . '/lib2.php';
require_auth();
$d = (string)($_GET['domain'] ?? '');
header('Location: ' . ($d !== '' ? 'domain.php?d=' . urlencode($d) : 'domains.php'));
