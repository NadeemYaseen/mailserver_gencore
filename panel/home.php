<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Entry point for https://mail.azzmedical.info/admin (no trailing slash).
 * nginx maps the bare /admin here; pages use <base href="/admin/"> so their relative links still work.
 * Signed in -> Dashboard. Otherwise (or session expired) -> sign-in page.
 */
require_once __DIR__ . '/functions.php';
$fresh = !empty($_SESSION['admin_user']) && empty($_SESSION['show_recovery'])
      && (!isset($_SESSION['last_active']) || time() - $_SESSION['last_active'] <= SESSION_LIFETIME);
if ($fresh) {
    require __DIR__ . '/dashboard.php';
} else {
    if (!empty($_SESSION['admin_user']) && empty($_SESSION['show_recovery'])) { $_SESSION = []; session_destroy(); session_start(); $_GET['expired'] = 1; }
    require __DIR__ . '/login.php';
}
