<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Single sign-on settings (roadmap I-02): OpenID Connect with Microsoft Entra ID, Google Workspace, Keycloak or any
 * provider with discovery, for GenCore Mail and/or this panel. Server administrators only.
 */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/oidc-lib.php';
require_auth();
require_global();

const SSO_PROVIDERS = [
    'entra' => ['Microsoft Entra ID (Microsoft 365)', 'https://login.microsoftonline.com/<tenant ID>/v2.0', 'preferred_username', 'Sign in with Microsoft'],
    'google' => ['Google Workspace', 'https://accounts.google.com', 'email', 'Sign in with Google'],
    'keycloak' => ['Keycloak', 'https://sso.example.org/realms/<realm>', 'email', 'Sign in with Keycloak'],
    'other' => ['Another OpenID Connect provider', 'https://id.example.org', 'email', 'Sign in with your organisation'],
];
$s = oidc_settings();
$prov = isset(SSO_PROVIDERS[$s['oidc_provider']]) ? $s['oidc_provider'] : 'entra';
$check = $_SESSION['sso_check'] ?? null; unset($_SESSION['sso_check']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $p = fn($k) => trim((string)($_POST[$k] ?? ''));
    $act = (string)($_POST['action'] ?? 'save');
    $pv = isset(SSO_PROVIDERS[$p('provider')]) ? $p('provider') : 'other';
    $iss = rtrim($p('issuer'), '/');
    $err = '';
    if ($iss !== '' && !preg_match('#^https://[A-Za-z0-9.\-]+(:\d+)?(/[A-Za-z0-9._~\-/]*)?$#', $iss)) $err = 'The issuer must be an https address without spaces, for example https://login.microsoftonline.com/<tenant ID>/v2.0.';
    elseif (str_contains($iss, '<')) $err = 'Put your own value in place of the part in < >.';
    elseif (!in_array($p('claim'), ['email', 'preferred_username', 'upn'], true)) $err = 'Choose which claim holds the email address.';
    $on = !empty($_POST['webmail']) ? '1' : '0'; $panel = !empty($_POST['panel']) ? '1' : '0';
    if ($err === '' && ($on === '1' || $panel === '1') && ($iss === '' || $p('client_id') === '' || ($p('client_secret') === '' && ep_setting('oidc_client_secret') === ''))) $err = 'Enter the issuer, the client ID and the client secret before switching it on.';
    if ($err !== '') { flash('danger', $err); header('Location: sso.php'); exit; }
    foreach (['oidc_provider' => $pv, 'oidc_issuer' => $iss, 'oidc_client_id' => $p('client_id'), 'oidc_claim' => $p('claim'),
              'oidc_label' => mb_substr($p('label'), 0, 60), 'oidc_domain_hint' => preg_replace('/[^A-Za-z0-9.\-]/', '', $p('domain_hint'))] as $k => $v) ep_setting_set($k, $v);
    if ($p('client_secret') !== '') ep_setting_set('oidc_client_secret', (string)$_POST['client_secret']);
    if ($act === 'check' || $on === '1' || $panel === '1') {
        try {
            $m = oidc_discovery(oidc_settings());
            $_SESSION['sso_check'] = ['ok' => true, 'auth' => $m['authorization_endpoint'], 'token' => $m['token_endpoint']];
        } catch (RuntimeException $e) {
            $_SESSION['sso_check'] = ['ok' => false, 'error' => $e->getMessage()];
            if ($on === '1' || $panel === '1') { $on = $panel = '0'; flash('danger', 'Saved but not switched on: ' . $e->getMessage()); }
        }
    }
    ep_setting_set('oidc_on', $on); ep_setting_set('oidc_panel', $panel);
    audit('sso-settings', $pv, ['issuer' => $iss, 'client_id' => $p('client_id'), 'webmail' => $on, 'panel' => $panel, 'claim' => $p('claim')], 'ok', 'Single sign-on settings saved');
    if (!isset($_SESSION['flash'])) flash('success', 'Saved.' . ($on === '1' ? ' ' . brand_app() . ' shows "' . oidc_label(oidc_settings()) . '" on its sign-in page.' : '') . ($panel === '1' ? ' The panel sign-in page shows it too.' : ''));
    header('Location: sso.php'); exit;
}

layout_start('Single sign-on', 'sso', ['crumbs' => [['Security', null]],
    'sub' => 'People sign in to ' . brand_app() . ', and administrators to this panel, with their Microsoft, Google or Keycloak account.']);
$host = SITE_HOST;
?>
<div class="strip">
  <?= $s['oidc_on'] === '1' ? pill('On for ' . brand_app(), 'ok') : pill('Off for ' . brand_app(), 'n') ?>
  <?= $s['oidc_panel'] === '1' ? pill('On for the panel', 'ok') : pill('Off for the panel', 'n') ?>
</div>
<?php if ($check): ?><div class="alert alert-<?= $check['ok'] ? 'success' : 'danger' ?> mt-3"><?= $check['ok'] ? 'The provider answered. Sign-in page: <span class="mono small">' . h($check['auth']) . '</span>' : h($check['error']) ?></div><?php endif; ?>

<div class="grid g-2e mt-3">
<form class="card" method="post"><?= csrf_field() ?>
  <h3>Identity provider</h3>
  <div class="field"><label for="sp">Provider</label><select id="sp" name="provider"><?php foreach (SSO_PROVIDERS as $k => $v): ?><option value="<?= $k ?>" <?= $prov === $k ? 'selected' : '' ?>><?= h($v[0]) ?></option><?php endforeach; ?></select></div>
  <div class="field mt-2"><label for="si">Issuer</label><input id="si" name="issuer" value="<?= h($s['oidc_issuer']) ?>" placeholder="<?= h(SSO_PROVIDERS[$prov][1]) ?>">
    <small class="note">Microsoft: <span class="mono">https://login.microsoftonline.com/&lt;tenant ID&gt;/v2.0</span> · Google: <span class="mono">https://accounts.google.com</span> · Keycloak: <span class="mono">https://&lt;host&gt;/realms/&lt;realm&gt;</span></small></div>
  <div class="grid g-2e mt-2">
    <div class="field"><label for="sc">Client ID</label><input id="sc" name="client_id" value="<?= h($s['oidc_client_id']) ?>" autocomplete="off"></div>
    <div class="field"><label for="ss">Client secret</label><input id="ss" name="client_secret" type="password" autocomplete="new-password" placeholder="<?= $s['oidc_client_secret'] !== '' ? 'saved; leave empty to keep' : '' ?>"></div>
  </div>
  <div class="grid g-2e mt-2">
    <div class="field"><label for="scl">Email address is in</label><select id="scl" name="claim"><?php foreach (['email' => 'email (Google, Keycloak)', 'preferred_username' => 'preferred_username (Microsoft: the sign-in name)', 'upn' => 'upn'] as $k => $v): ?><option value="<?= $k ?>" <?= $s['oidc_claim'] === $k ? 'selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select></div>
    <div class="field"><label for="sl">Button text</label><input id="sl" name="label" maxlength="60" value="<?= h($s['oidc_label']) ?>" placeholder="<?= h(SSO_PROVIDERS[$prov][3]) ?>"></div>
  </div>
  <div class="field mt-2"><label for="sd">Domain hint (optional)</label><input id="sd" name="domain_hint" value="<?= h($s['oidc_domain_hint']) ?>" placeholder="clinic.com"><small class="note">Skips the "which account?" step for this domain (Microsoft and Google).</small></div>
  <h3 class="mt-3">Use it for</h3>
  <label class="small"><input type="checkbox" name="webmail" value="1" <?= $s['oidc_on'] === '1' ? 'checked' : '' ?>> <?= h(brand_app()) ?>: a button on the sign-in page (the password still works)</label>
  <label class="small mt-1"><input type="checkbox" name="panel" value="1" <?= $s['oidc_panel'] === '1' ? 'checked' : '' ?>> This panel: a button on the sign-in page; the panel's own second step still follows</label>
  <div class="actions"><button class="btn" name="action" value="check">Save and check the provider</button><button class="btn p" name="action" value="save">Save</button></div>
</form>
<div>
  <div class="card"><h3>Register this mail server with the provider</h3>
    <p class="small">Create an app (Microsoft: <b>App registrations</b>, type Web; Google: <b>OAuth client</b>, Web application; Keycloak: a confidential OpenID Connect client) with these redirect addresses:</p>
    <div class="field"><label><?= h(brand_app()) ?></label><input class="mono" readonly value="https://<?= h($host) ?>/app/api/sso/callback" onclick="this.select()"></div>
    <div class="field mt-2"><label>Panel</label><input class="mono" readonly value="https://<?= h($host) ?>/admin/sso-login.php" onclick="this.select()"></div>
    <p class="note mt-2">Scopes: <span class="mono">openid email profile</span>. Then copy its client ID and a client secret here.</p></div>
  <div class="card mt-3"><h3>How it works</h3>
    <ul class="small">
      <li>The address the provider returns must be an existing, active mailbox (<?= h(brand_app()) ?>) or panel administrator (panel). Nothing is created.</li>
      <li>The provider's own two-step sign-in applies. In the panel, its authenticator code or passkey is still asked; in <?= h(brand_app()) ?>, two-step sign-in is left to the provider.</li>
      <li><?= h(brand_app()) ?> gets no password: it makes a secret for that one sign-in, which ends with it. Mail apps on phones and computers keep using the mailbox password or an app password.</li>
      <li>Only the panel's administrators can change these settings; every change is in the audit log.</li>
    </ul></div>
</div>
</div>
<?php layout_end(); ?>
