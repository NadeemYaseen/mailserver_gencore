<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Panel sign-in through the organisation's identity provider (roadmap I-02). The provider replaces the password
 * step only: the address it returns must be a panel administrator, and the panel's own second step (authenticator
 * code or passkey) still follows, as after a password.
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/oidc-lib.php';

$s = oidc_settings();
$fail = function (string $msg) { unset($_SESSION['preauth'], $_SESSION['enroll_secret']); $_SESSION['sso_error'] = $msg; header('Location: login.php'); exit; };
if (!oidc_panel_on($s)) $fail('Single sign-on is not switched on for the panel.');
try {
    if (isset($_GET['start'])) { header('Location: ' . oidc_start($s)); exit; }
    if (isset($_GET['error'])) throw new RuntimeException('The identity provider did not sign you in: ' . mb_substr((string)($_GET['error_description'] ?? $_GET['error']), 0, 200));
    $email = oidc_finish($s, (string)($_GET['code'] ?? ''), (string)($_GET['state'] ?? ''));
} catch (RuntimeException $e) {
    $fail($e->getMessage());
}
if (($left = login_locked($email)) > 0) $fail('Too many failed attempts. Sign-in is locked for ' . ceil($left / 60) . ' minutes.');
$st = db()->prepare('SELECT username FROM admin WHERE username = ? AND active = 1'); $st->execute([$email]); $user = $st->fetchColumn();
if (!$user) { $st = db()->prepare('SELECT username FROM mailbox WHERE username = ? AND isglobaladmin = 1 AND active = 1'); $st->execute([$email]); $user = $st->fetchColumn(); }
if (!$user) {
    login_record($email, 'sso', false);
    audit('login-failed', $email, ['via' => 'sso'], 'failed', 'Single sign-on: not a panel administrator');
    $fail("$email is not a panel administrator.");
}
session_regenerate_id(true);
login_record($user, 'sso', true);
$_SESSION['preauth'] = ['user' => $user, 'ts' => time(), 'stage' => twofa_get($user) ? 'totp' : 'enroll'];
if ($_SESSION['preauth']['stage'] === 'enroll') $_SESSION['enroll_secret'] = totp_new_secret();
header('Location: login.php'); exit;
