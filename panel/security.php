<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * My Security — 2FA status, new recovery codes, replace authenticator, recent panel sign-ins.
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/ext-lib.php';
require_once __DIR__ . '/webauthn-lib.php';
require_auth();

if (isset($_GET['pk'])) {   // options for adding a passkey (JSON)
    header('Content-Type: application/json'); header('Cache-Control: no-store');
    echo json_encode(wa_register_options(current_user())); exit;
}

$me  = current_user();
$row = twofa_get($me);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act  = $_POST['action'] ?? '';
    $code = (string)($_POST['code'] ?? '');
    $s = $row ? totp_verify($row['secret'], $code, (int)$row['last_step']) : 0;
    if (!$s) {
        login_record($me, '2fa', false);
        flash('danger', 'Wrong authenticator code — nothing changed.');
    } else {
        ep_db()->prepare('UPDATE admin_2fa SET last_step = ? WHERE username = ?')->execute([$s, $me]);
        if ($act === 'passkey-add') {
            try {
                $id = wa_register_finish($me, json_decode((string)($_POST['pk'] ?? ''), true) ?: [], trim((string)($_POST['pk_name'] ?? '')));
                audit('passkey-added', $me, ['id' => $id, 'rp' => wa_rp_id(), 'name' => trim((string)($_POST['pk_name'] ?? ''))], 'ok', 'Passkey added');
                alert_event('panel-2fa', 'high', "Passkey added for $me from " . client_ip(), 'A new passkey can now be used as the second sign-in step for this admin account.', 'panel-passkey:' . $me . ':' . time());
                flash('success', 'Passkey added. At the next sign-in, choose "Use a passkey" after your password.');
            } catch (Throwable $e) {
                flash('danger', 'Passkey not added: ' . $e->getMessage());
            }
        } elseif ($act === 'passkey-del') {
            $st = ep_db()->prepare('DELETE FROM admin_passkeys WHERE id = ? AND username = ?'); $st->execute([(int)($_POST['id'] ?? 0), $me]);
            if ($st->rowCount()) { audit('passkey-removed', $me, ['id' => (int)$_POST['id']], 'ok', 'Passkey removed'); flash('success', 'Passkey removed.'); }
        } elseif ($act === 'new-recovery') {
            $codes = recovery_generate();
            ep_db()->prepare('UPDATE admin_2fa SET recovery = ?, updated = NOW() WHERE username = ?')->execute([recovery_hashes($codes), $me]);
            $_SESSION['new_codes'] = $codes;
            flash('success', 'New recovery codes created. The old ones no longer work.');
        } elseif ($act === 'reset-2fa') {
            ep_db()->prepare('DELETE FROM admin_2fa WHERE username = ?')->execute([$me]);
            alert_event('panel-2fa', 'high', "2FA reset by $me from " . client_ip(), 'The authenticator was removed; a new one must be set up at next sign-in.', 'panel-2fa-reset:' . $me . ':' . time());
            audit('2fa-reset', $me, '', 'ok', 'Authenticator removed; re-enrol at next sign-in');
            $_SESSION = [];
            session_destroy();
            header('Location: login.php');
            exit;
        }
    }
    header('Location: security.php');
    exit;
}

$new_codes = $_SESSION['new_codes'] ?? null;
unset($_SESSION['new_codes']);
$st = ep_db()->prepare('SELECT ts, ip, stage, ok FROM login_attempts WHERE username = ? ORDER BY id DESC LIMIT 25');
$st->execute([$me]);
$attempts = $st->fetchAll();

layout_start('My Security', 'security');
ext_styles();
?>
<div class="stat-grid">
    <div class="stat-card"><div class="stat-value"><?= $row ? 'On' : 'Off' ?></div><div class="stat-label">Two-factor sign-in</div></div>
    <div class="stat-card"><div class="stat-value"><?= $row ? recovery_left($me) : 0 ?></div><div class="stat-label">Recovery codes left</div></div>
    <div class="stat-card"><div class="stat-value"><?= $row ? h(date('d M Y', strtotime($row['created']))) : '—' ?></div><div class="stat-label">Authenticator linked</div></div>
</div>

<?php if ($new_codes): ?>
<div class="card">
    <h2 class="card-title">Your new recovery codes — save them now</h2>
    <p class="x-hint">Each works once. They will not be shown again.</p>
    <div class="x-grid x-mono" style="font-size:15px"><?php foreach ($new_codes as $c): ?><label><?= h($c) ?></label><?php endforeach; ?></div>
</div>
<?php endif; ?>

<?php if ($row): ?>
<div class="card-row">
    <div class="card flex-1">
        <h2 class="card-title">New recovery codes</h2>
        <p class="x-hint">Replaces all old codes. Do this after using one, or if they may have been seen.</p>
        <form method="post" class="x-tools"><?= csrf_field() ?><input type="hidden" name="action" value="new-recovery">
            <input type="text" name="code" inputmode="numeric" maxlength="7" placeholder="6-digit code" required>
            <button class="btn btn-primary" type="submit">Create new codes</button></form>
    </div>
    <div class="card flex-1">
        <h2 class="card-title">Replace authenticator (new phone)</h2>
        <p class="x-hint">Removes the current authenticator and signs you out. At the next sign-in you scan a new QR code.</p>
        <form method="post" class="x-tools"><?= csrf_field() ?><input type="hidden" name="action" value="reset-2fa">
            <input type="text" name="code" inputmode="numeric" maxlength="7" placeholder="6-digit code" required>
            <button class="btn btn-danger-ghost" type="submit" data-confirm="Remove your authenticator and sign out?">Replace authenticator</button></form>
    </div>
</div>
<?php endif; ?>

<?php $pks = wa_list($me); ?>
<div class="card">
    <h2 class="card-title">Passkeys</h2>
    <p class="x-hint">Sign in with Windows Hello, your phone's fingerprint or face, or a security key instead of typing the 6-digit code. Your password is still asked first. A passkey works on the address it was added on (<?= h(wa_rp_id()) ?> now).</p>
    <?php if ($pks): ?><table class="table"><thead><tr><th>Name</th><th>Site</th><th>Added</th><th>Last used</th><th>Verification</th><th></th></tr></thead><tbody>
    <?php foreach ($pks as $p): ?><tr><td><b><?= h($p['name']) ?></b></td><td class="x-small"><?= h($p['rp_id']) ?></td><td class="x-small"><?= h(date('d M Y', strtotime($p['created']))) ?></td>
        <td class="x-small"><?= $p['last_used'] ? h(date('d M Y H:i', strtotime($p['last_used']))) : 'never' ?></td><td><?= (int)$p['uv'] ? '<span class="badge badge-ok">PIN / biometric</span>' : '<span class="badge badge-neutral">touch only</span>' ?></td>
        <td class="actions-cell"><form method="post" class="x-tools" style="justify-content:flex-end"><?= csrf_field() ?><input type="hidden" name="action" value="passkey-del"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
            <input type="text" name="code" inputmode="numeric" maxlength="7" placeholder="6-digit code" required style="width:120px"><button class="btn btn-danger-ghost btn-xs" type="submit" data-confirm="Remove the passkey &quot;<?= h($p['name']) ?>&quot;?">Remove</button></form></td></tr>
    <?php endforeach; ?></tbody></table><?php else: ?><p class="text-muted">No passkeys yet.</p><?php endif; ?>
    <?php if ($row): ?>
    <form method="post" class="x-tools" id="pkadd" style="margin-top:12px"><?= csrf_field() ?><input type="hidden" name="action" value="passkey-add"><input type="hidden" name="pk" id="pkv">
        <input type="text" name="pk_name" maxlength="60" placeholder="Name, e.g. Office laptop" required>
        <input type="text" name="code" inputmode="numeric" maxlength="7" placeholder="6-digit code" required>
        <button class="btn btn-primary" type="submit">Add a passkey</button><span class="x-small" id="pke"></span></form>
    <p class="x-hint">The authenticator code confirms it is you. Then your browser asks for Windows Hello, your phone or a security key.</p>
    <?php endif; ?>
</div>
<script>
(function(){var f=document.getElementById('pkadd');if(!f)return;var err=document.getElementById('pke');
  var b2u=function(b){var s='',a=new Uint8Array(b);for(var i=0;i<a.length;i++)s+=String.fromCharCode(a[i]);return btoa(s).replace(/\+/g,'-').replace(/\//g,'_').replace(/=+$/,'');};
  var u2b=function(s){s=s.replace(/-/g,'+').replace(/_/g,'/');while(s.length%4)s+='=';var r=atob(s),a=new Uint8Array(r.length);for(var i=0;i<r.length;i++)a[i]=r.charCodeAt(i);return a.buffer;};
  f.addEventListener('submit',function(ev){
    if(document.getElementById('pkv').value)return;ev.preventDefault();
    if(!window.PublicKeyCredential){err.textContent='This browser does not support passkeys.';return;}
    err.textContent='Waiting for your device…';
    fetch('security.php?pk=1',{credentials:'same-origin'}).then(function(r){return r.json();}).then(function(o){
      o.challenge=u2b(o.challenge);o.user.id=u2b(o.user.id);o.excludeCredentials=(o.excludeCredentials||[]).map(function(c){c.id=u2b(c.id);return c;});
      return navigator.credentials.create({publicKey:o});
    }).then(function(c){var r=c.response;
      document.getElementById('pkv').value=JSON.stringify({clientDataJSON:b2u(r.clientDataJSON),attestationObject:b2u(r.attestationObject),transports:r.getTransports?r.getTransports():[]});
      f.submit();
    }).catch(function(e){err.textContent=(e&&e.name==='NotAllowedError')?'Cancelled or timed out.':(e&&e.name==='InvalidStateError')?'This device already has a passkey for you.':'Failed: '+(e&&e.message||e);});
  });})();
</script>

<div class="card">
    <h2 class="card-title">Recent sign-in attempts for <?= h($me) ?></h2>
    <p class="x-hint">Panel sign-ins only. Lockout: 5 failures per account or 10 per IP within 15 minutes.</p>
    <table class="table"><thead><tr><th>Time</th><th>IP</th><th>Step</th><th>Result</th></tr></thead><tbody>
    <?php foreach ($attempts as $a): ?>
        <tr><td class="x-small"><?= h(date('d M H:i:s', (int)$a['ts'])) ?></td><td class="x-mono"><?= h((string)$a['ip']) ?></td>
            <td><?= h($a['stage'] === '2fa' ? 'code' : (string)$a['stage']) ?></td>
            <td><?= $a['ok'] ? '<span class="badge badge-ok">OK</span>' : '<span class="badge badge-off">Failed</span>' ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$attempts): ?><tr><td colspan="4" class="text-muted">None yet.</td></tr><?php endif; ?>
    </tbody></table>
</div>
<?php layout_end(); ?>
