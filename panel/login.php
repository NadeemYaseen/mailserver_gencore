<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * GenCore Admin sign-in. Same security as v1: password -> authenticator code (or one-time recovery code),
 * forced authenticator setup on first sign-in, lockout after 5 failures per account / 10 per IP in 15 minutes.
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/webauthn-lib.php';

if (isset($_GET['logout'])) {
    if (!empty($_SESSION['admin_user'])) audit('logout', $_SESSION['admin_user'], '', 'ok', 'Signed out');
    $_SESSION = [];
    session_destroy();
    header('Location: /admin?bye=1');
    exit;
}
if (!empty($_SESSION['admin_user']) && empty($_SESSION['show_recovery'])) { header('Location: /admin'); exit; }

$error = '';
$info = isset($_GET['expired']) ? 'Your session ended after an hour without activity. Please sign in again.' : (isset($_GET['bye']) ? 'You are signed out.' : '');
$pre = $_SESSION['preauth'] ?? null;
if ($pre && time() - $pre['ts'] > PREAUTH_TTL) { unset($_SESSION['preauth'], $_SESSION['enroll_secret']); $pre = null; $error = 'The verification step timed out. Please sign in again.'; }

// passkey options for the second step (JSON, only while a password has been accepted)
if (isset($_GET['pk'])) {
    header('Content-Type: application/json'); header('Cache-Control: no-store');
    if (!$pre || $pre['stage'] !== 'totp' || !wa_list($pre['user'], wa_rp_id())) { http_response_code(400); echo '{"error":"no passkey sign-in in progress"}'; exit; }
    echo json_encode(wa_login_options($pre['user'])); exit;
}

function p2_fail(string $user, string $stage, string $msg): string {
    login_record($user, $stage, false);
    audit('login-failed', $user, ['stage' => $stage], 'failed', $msg, $user);
    $left = login_locked($user);
    if ($left > 0) {
        alert_event('panel-lockout', 'high', "Panel login locked: $user from " . client_ip(), "Too many failed $stage attempts. Locked for " . ceil($left / 60) . ' min.', 'panel-lockout:' . $user . ':' . client_ip());
        unset($_SESSION['preauth'], $_SESSION['enroll_secret']);
        return 'Too many failed attempts. Sign-in is locked for ' . ceil($left / 60) . ' minutes.';
    }
    return $msg;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $step = $_POST['step'] ?? 'password';
    if ($step === 'password') {
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $pass = (string)($_POST['password'] ?? '');
        if (($left = login_locked($email)) > 0) {
            $error = 'Too many failed attempts. Sign-in is locked for ' . ceil($left / 60) . ' minutes.';
        } else {
            $st = db()->prepare('SELECT username, password FROM admin WHERE username = ? AND active = 1'); $st->execute([$email]); $adm = $st->fetch();
            if (!$adm) { $st = db()->prepare('SELECT username, password FROM mailbox WHERE username = ? AND isglobaladmin = 1 AND active = 1'); $st->execute([$email]); $adm = $st->fetch(); }
            if ($adm && verify_password($pass, $adm['password'])) {
                if (password_needs_upgrade($adm['password'])) {   // F-09: old hash scheme -> ARGON2ID
                    foreach (['admin', 'mailbox'] as $t) db()->prepare("UPDATE `$t` SET password = ? WHERE username = ? AND password = ?")->execute([hash_password($pass), $adm['username'], $adm['password']]);
                }
                session_regenerate_id(true);
                login_record($adm['username'], 'password', true);
                $_SESSION['preauth'] = ['user' => $adm['username'], 'ts' => time(), 'stage' => twofa_get($adm['username']) ? 'totp' : 'enroll'];
                if ($_SESSION['preauth']['stage'] === 'enroll') $_SESSION['enroll_secret'] = totp_new_secret();
                header('Location: login.php'); exit;
            }
            $error = p2_fail($email, 'password', 'The email or password is not correct.');
        }
    } elseif ($step === 'totp' && $pre && $pre['stage'] === 'totp') {
        $user = $pre['user']; $code = trim((string)($_POST['code'] ?? ''));
        if (($left = login_locked($user)) > 0) { unset($_SESSION['preauth']); $error = 'Too many failed attempts. Sign-in is locked for ' . ceil($left / 60) . ' minutes.'; }
        else {
            $row = twofa_get($user);
            $s = $row ? totp_verify($row['secret'], $code, (int)$row['last_step']) : 0;
            if ($s) {
                ep_db()->prepare('UPDATE admin_2fa SET last_step = ? WHERE username = ?')->execute([$s, $user]);
                login_finish($user, 'password + authenticator');
                header('Location: ' . (preg_match('#^[a-z0-9_-]+\.php(\?[^\s]*)?$#i', (string)($_SESSION['after_login'] ?? '')) ? $_SESSION['after_login'] : '/admin')); exit;
            } elseif (recovery_use($user, $code)) {
                login_finish($user, 'password + recovery code (' . recovery_left($user) . ' left)');
                alert_event('panel-recovery', 'high', "Recovery code used for $user", recovery_left($user) . ' recovery codes left.', 'panel-recovery:' . $user);
                flash('warning', 'Signed in with a recovery code. ' . recovery_left($user) . ' left. Create new ones under My security.');
                header('Location: security.php'); exit;
            }
            $error = p2_fail($user, '2fa', 'That code is not correct. Use the current 6-digit code, or a recovery code.');
        }
    } elseif ($step === 'passkey' && $pre && $pre['stage'] === 'totp') {
        $user = $pre['user'];
        if (($left = login_locked($user)) > 0) { unset($_SESSION['preauth']); $error = 'Too many failed attempts. Sign-in is locked for ' . ceil($left / 60) . ' minutes.'; }
        else {
            try {
                $pk = wa_login_finish($user, json_decode((string)($_POST['pk'] ?? ''), true) ?: []);
                login_finish($user, 'password + passkey (' . $pk['name'] . ')');
                header('Location: ' . (preg_match('#^[a-z0-9_-]+\.php(\?[^\s]*)?$#i', (string)($_SESSION['after_login'] ?? '')) ? $_SESSION['after_login'] : '/admin')); exit;
            } catch (Throwable $e) {
                $error = p2_fail($user, '2fa', 'The passkey was not accepted (' . $e->getMessage() . '). Try again or use the 6-digit code.');
            }
        }
    } elseif ($step === 'enroll' && $pre && $pre['stage'] === 'enroll' && !empty($_SESSION['enroll_secret'])) {
        $user = $pre['user']; $secret = $_SESSION['enroll_secret'];
        $s = totp_verify($secret, (string)($_POST['code'] ?? ''));
        if ($s) {
            $codes = recovery_generate();
            ep_db()->prepare('INSERT INTO admin_2fa (username, secret, enabled, last_step, recovery, created, updated) VALUES (?, ?, 1, ?, ?, NOW(), NOW())
                              ON DUPLICATE KEY UPDATE secret = VALUES(secret), enabled = 1, last_step = VALUES(last_step), recovery = VALUES(recovery), updated = NOW()')
                   ->execute([$user, $secret, $s, recovery_hashes($codes)]);
            audit('2fa-enrolled', $user, '', 'ok', 'Authenticator app set up', $user);
            alert_event('panel-2fa', 'high', "2FA set up for $user from " . client_ip(), 'A new authenticator app was linked to this admin account.', 'panel-2fa:' . $user . ':' . time());
            login_finish($user, 'password + new authenticator');
            $_SESSION['show_recovery'] = $codes;
            header('Location: login.php?recovery=1'); exit;
        }
        $error = p2_fail($user, 'enroll', 'That code did not match. Make sure the phone sets its time automatically, then try the next code.');
    } elseif ($step === 'cancel') {
        unset($_SESSION['preauth'], $_SESSION['enroll_secret']);
        header('Location: login.php'); exit;
    } else {
        unset($_SESSION['preauth'], $_SESSION['enroll_secret']);
        $error = $error ?: 'Please sign in again.';
    }
    $pre = $_SESSION['preauth'] ?? null;
}

$stage = 'password';
if (!empty($_SESSION['admin_user']) && !empty($_SESSION['show_recovery'])) $stage = 'recovery';
elseif ($pre) $stage = $pre['stage'];
$stepno = ['password' => 1, 'totp' => 2, 'enroll' => 2, 'recovery' => 3][$stage];
$health = null;
try { $st = ep_db()->query("SELECT v, ts FROM metrics WHERE k='health'"); $health = $st->fetch(); } catch (Throwable $e) {}
$svc = $health ? (json_decode($health['v'], true)['services'] ?? []) : [];
$ok_all = $svc && !array_filter($svc, fn($s) => $s !== 'active');
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<base href="/admin/">
<title>Sign in · GenCore Admin</title>
<script>(function(){var t=null;try{t=localStorage.getItem('ep-theme');}catch(e){}if(!t)t=matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light';document.documentElement.setAttribute('data-bs-theme',t);})();</script>
<link rel="stylesheet" href="vendor/tabler/css/tabler.min.css?v=1.7.4">
<link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
<style>
body.auth{min-height:100vh;display:grid;grid-template-columns:minmax(320px,44%) 1fr;background:var(--bg);color:var(--text);font:14px/1.5 var(--f-ui);margin:0}
.brandside{background:var(--side);color:var(--side-text);padding:44px 48px;display:flex;flex-direction:column;gap:28px;position:relative;overflow:hidden}
.brandside::after{content:"";position:absolute;inset:auto -120px -160px auto;width:420px;height:420px;border-radius:50%;border:1px solid #1f2b44;box-shadow:0 0 0 60px rgba(37,99,235,.05),0 0 0 120px rgba(37,99,235,.035)}
.bs-logo{display:flex;gap:12px;align-items:center;color:var(--side-strong);font-weight:700;font-size:18px}
.bs-logo small{display:block;font-weight:500;font-size:12px;color:var(--side-text)}
.bs-h{color:#fff;font-size:28px;line-height:1.2;letter-spacing:-.02em;margin:24px 0 0;max-width:15ch}
.bs-p{max-width:46ch;margin:0}
.bs-list{list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:12px;max-width:48ch}
.bs-list li{display:flex;gap:12px;align-items:flex-start}
.bs-list svg{flex:none;color:#7aa3f2;margin-top:2px}
.bs-list b{color:var(--side-strong);font-weight:600;display:block}
.bs-foot{margin-top:auto;font-size:12px;display:flex;flex-direction:column;gap:6px;position:relative;z-index:1}
.bs-foot .srv{display:flex;align-items:center;gap:8px;font-family:var(--f-mono);font-size:12px;color:var(--side-strong)}
.formside{display:flex;align-items:center;justify-content:center;padding:40px max(20px,env(safe-area-inset-right,0px)) 40px max(20px,env(safe-area-inset-left,0px))}
.authcard{width:100%;max-width:420px;display:flex;flex-direction:column;gap:18px}
.authsteps{display:flex;gap:8px;align-items:center;font-size:12px;color:var(--muted)}
.authsteps span{display:flex;align-items:center;gap:6px}
.authsteps i{width:20px;height:20px;border-radius:50%;border:1.5px solid var(--border);display:inline-grid;place-items:center;font-style:normal;font-size:11px;font-weight:700}
.authsteps .on i{background:var(--accent);border-color:var(--accent);color:#fff}
.authsteps .done i{background:var(--success);border-color:var(--success);color:#fff}
.authsteps .ln{flex:1;height:1px;background:var(--border)}
.authcard h1{font-size:24px;margin:0;letter-spacing:-.01em}
.authcard .lead{color:var(--muted);margin:-8px 0 0;font-size:14px;font-weight:400}
.f{display:flex;flex-direction:column;gap:6px}
.f label{font-weight:600;font-size:13px;display:flex;justify-content:space-between}
.f input{padding:11px 12px;border:1px solid var(--border);border-radius:8px;background:var(--surface);color:var(--text);font:inherit;font-size:15px;width:100%}
.f input:focus{outline:2px solid var(--accent);outline-offset:0;border-color:var(--accent)}
.pw{position:relative}
.pw input{padding-right:64px}
.pw button{position:absolute;right:6px;top:6px;border:0;background:var(--surface-2);color:var(--muted);border-radius:6px;padding:5px 9px;font:500 12px var(--f-ui);cursor:pointer}
.caps{font-size:12px;color:var(--warning)}
.otp{font:600 26px var(--f-mono)!important;letter-spacing:.35em;text-align:center}
.go{width:100%;justify-content:center;padding:11px 14px!important;font-size:14.5px!important}
.msg{border-radius:8px;padding:10px 12px;font-size:13px;display:flex;gap:8px;align-items:flex-start}
.msg.err{background:var(--danger-bg);color:var(--danger)} .msg.inf{background:var(--info-bg);color:var(--accent-text)} .msg.warn{background:var(--warning-bg);color:var(--warning)}
.qr{display:flex;justify-content:center;background:#fff;border-radius:10px;padding:10px;border:1px solid var(--border)}
.qr svg{width:200px;height:200px}
.secret{font:13px var(--f-mono);background:var(--surface-2);border:1px dashed var(--border);border-radius:8px;padding:10px;text-align:center;word-break:break-all;user-select:all}
.codes{display:grid;grid-template-columns:1fr 1fr;gap:8px;font:15px var(--f-mono)}
.codes span{background:var(--surface-2);border:1px solid var(--border);border-radius:6px;padding:8px;text-align:center;user-select:all}
.meta{font-size:12px;color:var(--muted);display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;border-top:1px solid var(--border);padding-top:14px}
.linkbtn{background:none;border:0;color:var(--accent-text);font:inherit;cursor:pointer;padding:0}
@media (max-width:860px){body.auth{grid-template-columns:1fr}.brandside{padding:24px}.bs-h,.bs-p,.bs-list{display:none}.brandside::after{display:none}}
</style>
</head>
<body class="auth">
<aside class="brandside" aria-label="About this system">
  <div class="bs-logo"><svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="2" y="4" width="20" height="16" rx="3"/><path d="M2.5 7l9.5 6 9.5-6"/></svg><span>GenCore Admin<small><?= h(PANEL_BRAND) ?></small></span></div>
  <h2 class="bs-h">Mail administration for GenCore</h2>
  <p class="bs-p">Domains, mailboxes, delivery logs and security for mail.azzmedical.info.</p>
  <ul class="bs-list">
    <li><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M12 2l8 4v6c0 5-3.5 9-8 10-4.5-1-8-5-8-10V6z"/></svg><span><b>Two-step sign-in</b>Password, then a passkey or a code from your authenticator app.</span></li>
    <li><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/></svg><span><b>Approved networks only</b>Reachable only from approved office addresses.</span></li>
    <li><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M8 4h11v16H5V7z"/><path d="M9 12h7M9 16h5"/></svg><span><b>Every action is recorded</b>Sign-ins and changes go to the audit log with time and IP address.</span></li>
  </ul>
  <div class="bs-foot">
    <span class="srv"><span class="dot <?= $ok_all ? '' : ($svc ? 'b' : 'n') ?>"></span>mail.azzmedical.info · <?= $ok_all ? 'all services running' : ($svc ? 'service problem' : 'status unknown') ?></span>
    <span>Authorised administrators only. Your connection from <span class="mono"><?= h(client_ip()) ?></span> is logged.</span>
  </div>
</aside>

<main class="formside">
<div class="authcard">
  <div class="authsteps" aria-label="Sign-in progress">
    <span class="<?= $stepno > 1 ? 'done' : 'on' ?>"><i><?= $stepno > 1 ? '✓' : '1' ?></i>Password</span><span class="ln"></span>
    <span class="<?= $stepno > 2 ? 'done' : ($stepno === 2 ? 'on' : '') ?>"><i><?= $stepno > 2 ? '✓' : '2' ?></i>Verification</span>
    <?php if ($stage === 'enroll' || $stage === 'recovery'): ?><span class="ln"></span><span class="<?= $stepno === 3 ? 'on' : '' ?>"><i>3</i>Recovery codes</span><?php endif; ?>
  </div>

  <?php if ($error): ?><div class="msg err" role="alert"><?= h($error) ?></div><?php endif; ?>
  <?php if (!$error && $info): ?><div class="msg inf" role="status"><?= h($info) ?></div><?php endif; ?>

<?php if ($stage === 'password'): ?>
  <h1>Sign in</h1>
  <p class="lead">Use your administrator email address.</p>
  <form method="post" action="login.php" autocomplete="on" id="pwf">
    <input type="hidden" name="step" value="password">
    <div style="display:flex;flex-direction:column;gap:14px">
      <div class="f"><label for="email">Email</label><input type="email" id="email" name="email" required autocomplete="username" placeholder="postmaster@azzmedical.info" value="<?= h((string)($_POST['email'] ?? '')) ?>"></div>
      <div class="f"><label for="password">Password</label>
        <div class="pw"><input type="password" id="password" name="password" required autocomplete="current-password"><button type="button" id="pwt" aria-controls="password">Show</button></div>
        <span class="caps" id="caps" hidden>Caps Lock is on</span></div>
      <button class="btn p go" type="submit">Continue</button>
    </div>
  </form>

<?php elseif ($stage === 'totp'): ?>
  <?php $haspk = (bool)wa_list($pre['user'], wa_rp_id()); ?>
  <h1><?= $haspk ? 'Verify it is you' : 'Enter your code' ?></h1>
  <p class="lead">Signed in as <b><?= h($pre['user']) ?></b>. <?= $haspk ? 'Use your passkey (Windows Hello, phone or security key), or enter the 6-digit code from your authenticator app.' : 'Open your authenticator app and enter the 6-digit code.' ?></p>
  <?php if ($haspk): ?>
  <form method="post" action="login.php" id="pkf"><input type="hidden" name="step" value="passkey"><input type="hidden" name="pk" id="pkv">
    <button class="btn p go" type="button" id="pkb"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="8" cy="15" r="4"/><path d="M10.85 12.15L19 4M18 5l2 2M15 8l2 2"/></svg> Use a passkey</button>
    <span class="caps" id="pke" hidden></span></form>
  <div class="authsteps" style="margin:2px 0"><span class="ln"></span><span>or use the code</span><span class="ln"></span></div>
  <?php endif; ?>
  <form method="post" action="login.php" autocomplete="off">
    <input type="hidden" name="step" value="totp">
    <div style="display:flex;flex-direction:column;gap:14px">
      <div class="f"><label for="code">Authentication code</label><input class="otp" type="text" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" required <?= $haspk ? '' : 'autofocus' ?> maxlength="11" placeholder="000000"></div>
      <button class="btn p go" type="submit">Verify and sign in</button>
    </div>
  </form>
  <p class="note">Lost your phone? Type one of your recovery codes (<span class="mono">xxxxx-xxxxx</span>) in the same box. Each works once.</p>
  <form method="post" action="login.php"><input type="hidden" name="step" value="cancel"><button class="linkbtn" type="submit">← Use a different account</button></form>

<?php elseif ($stage === 'enroll'):
    $secret = $_SESSION['enroll_secret']; $svg = qr_svg(totp_uri($pre['user'], $secret)); ?>
  <h1>Set up two-step sign-in</h1>
  <p class="lead">One-time setup for <b><?= h($pre['user']) ?></b>. Scan with Google Authenticator, Microsoft Authenticator or any TOTP app.</p>
  <?php if ($svg): ?><div class="qr"><?= $svg ?></div><?php endif; ?>
  <div class="f"><label>Can't scan? Enter this key</label><div class="secret"><?= h(trim(chunk_split($secret, 4, ' '))) ?></div></div>
  <form method="post" action="login.php" autocomplete="off">
    <input type="hidden" name="step" value="enroll">
    <div style="display:flex;flex-direction:column;gap:14px">
      <div class="f"><label for="code">Code shown in the app</label><input class="otp" type="text" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" required autofocus maxlength="7" placeholder="000000"></div>
      <button class="btn p go" type="submit">Confirm and continue</button>
    </div>
  </form>
  <form method="post" action="login.php"><input type="hidden" name="step" value="cancel"><button class="linkbtn" type="submit">← Cancel</button></form>

<?php else: $codes = $_SESSION['show_recovery']; unset($_SESSION['show_recovery']); ?>
  <h1>Save your recovery codes</h1>
  <div class="msg warn">These codes are shown only once. Each one signs you in a single time if you lose your phone. Keep them somewhere safe, not on the same phone.</div>
  <div class="codes" id="codes"><?php foreach ($codes as $c): ?><span><?= h($c) ?></span><?php endforeach; ?></div>
  <button class="btn" type="button" id="copyc">Copy codes</button>
  <a href="/admin" class="btn p go">I saved them, continue</a>
<?php endif; ?>

  <div class="meta"><span><?= h(date('D d M Y, H:i')) ?> PKT</span><span>GenCore Admin · help: postmaster@azzmedical.info</span></div>
</div>
</main>
<script>
// show only /admin in the address bar (sign-in pages never restore a hidden page)
if(location.pathname!=='/admin'||location.search){try{history.replaceState(null,'','/admin');}catch(e){}}
(function(){
  var p=document.getElementById('password'),t=document.getElementById('pwt'),c=document.getElementById('caps'),e=document.getElementById('email');
  if(t&&p){t.addEventListener('click',function(){var s=p.type==='password';p.type=s?'text':'password';t.textContent=s?'Hide':'Show';p.focus();});
    p.addEventListener('keyup',function(ev){if(ev.getModifierState)c.hidden=!ev.getModifierState('CapsLock');});}
  if(e){try{if(!e.value)e.value=localStorage.getItem('ep-last-user')||'';}catch(x){} (e.value?p:e).focus();
    document.getElementById('pwf').addEventListener('submit',function(){try{localStorage.setItem('ep-last-user',e.value);}catch(x){}});}
  var pb=document.getElementById('pkb');
  if(pb){
    var b2u=function(b){var s='',a=new Uint8Array(b);for(var i=0;i<a.length;i++)s+=String.fromCharCode(a[i]);return btoa(s).replace(/\+/g,'-').replace(/\//g,'_').replace(/=+$/,'');};
    var u2b=function(s){s=s.replace(/-/g,'+').replace(/_/g,'/');while(s.length%4)s+='=';var r=atob(s),a=new Uint8Array(r.length);for(var i=0;i<r.length;i++)a[i]=r.charCodeAt(i);return a.buffer;};
    var err=document.getElementById('pke');
    var go=function(){
      if(!window.PublicKeyCredential){err.textContent='This browser does not support passkeys. Use the code.';err.hidden=false;return;}
      pb.disabled=true;err.hidden=true;
      fetch('login.php?pk=1',{credentials:'same-origin'}).then(function(r){if(!r.ok)throw new Error('could not start');return r.json();}).then(function(o){
        o.challenge=u2b(o.challenge);o.allowCredentials=(o.allowCredentials||[]).map(function(c){c.id=u2b(c.id);return c;});
        return navigator.credentials.get({publicKey:o});
      }).then(function(c){
        var r=c.response;document.getElementById('pkv').value=JSON.stringify({id:b2u(c.rawId),clientDataJSON:b2u(r.clientDataJSON),authenticatorData:b2u(r.authenticatorData),signature:b2u(r.signature),userHandle:r.userHandle?b2u(r.userHandle):''});
        document.getElementById('pkf').submit();
      }).catch(function(e){pb.disabled=false;err.textContent=(e&&e.name==='NotAllowedError')?'Cancelled or timed out. Try again, or use the code.':'Passkey failed: '+(e&&e.message||e);err.hidden=false;});
    };
    pb.addEventListener('click',go);
  }
  var cc=document.getElementById('copyc');
  if(cc)cc.addEventListener('click',function(){var txt=Array.prototype.map.call(document.querySelectorAll('#codes span'),function(s){return s.textContent;}).join('\n');
    (navigator.clipboard?navigator.clipboard.writeText(txt):Promise.reject()).then(function(){cc.textContent='Copied';}).catch(function(){var r=document.createRange();r.selectNodeContents(document.getElementById('codes'));var s=getSelection();s.removeAllRanges();s.addRange(r);cc.textContent='Selected, press Ctrl+C';});});
})();
</script>
</body>
</html>
