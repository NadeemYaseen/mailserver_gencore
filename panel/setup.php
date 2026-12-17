<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Setup wizard (roadmap D-07, D-08c). First visit after `./gencore install`: prove you installed it (the setup code it
 * printed, SETUP_TOKEN), then either set up a new server (administrator mailbox -> who may open the admin panel ->
 * DNS checklist with optional Cloudflare -> Let's Encrypt) or restore a GenCore backup.
 * Reachable from anywhere (nginx) only while no administrator exists, or with the setup session, until "Finish".
 * Afterwards super admins can still open it (DNS and HTTPS checks) from the dashboard.
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/lib2.php';
require_once __DIR__ . '/controller-lib.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

function setup_needed(): bool {
    return (int)db()->query('SELECT (SELECT COUNT(*) FROM mailbox WHERE isglobaladmin = 1) + (SELECT COUNT(*) FROM admin)')->fetchColumn() === 0;
}
// While a restore runs the databases are replaced underneath: that page only polls the job, without database calls.
$restoring = !empty($_SESSION['restoring']) && time() - (int)$_SESSION['restoring'] < 6 * 3600;
if ($restoring) { $needed = true; $super = false; $granted = true; }
else {
    $needed = setup_needed();
    $super = !empty($_SESSION['admin_user']) && is_super_admin();
    $granted = !empty($_SESSION['setup_granted']) && time() - (int)$_SESSION['setup_granted'] < 7200 && ep_setting('setup_done') !== '1';
}
if (!$needed && !$granted && !$super) { header('Location: /admin/login.php'); exit; }
$token = (string)(getenv('SETUP_TOKEN') ?: '');
$docker = getenv('GENCORE_SERVICE') !== false && getenv('GENCORE_SERVICE') !== '';
$who = $super ? current_user() : 'setup';
$host = SITE_HOST; $dom = SITE_DOMAIN;   // both as given to ./gencore install (docker/.env), never assumed
$hostApart = !str_ends_with($host, '.' . $dom);   // e.g. mail.provider.com serving company.org: allowed, but say so
$hostZone = substr($host, strpos($host, '.') + 1);
$step = (string)($_GET['s'] ?? '');
$error = ''; $info = '';

// ── the setup code ──
if ($restoring) $step = 'restore';
elseif (!$super && !$granted) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['step'] ?? '') === 'code') {
        verify_csrf();
        $code = preg_replace('/\s+/', '', (string)($_POST['code'] ?? ''));
        if (($left = login_locked('setup')) > 0) $error = 'Too many wrong codes. Try again in ' . ceil($left / 60) . ' minutes.';
        elseif ($token !== '' && hash_equals($token, $code)) {
            session_regenerate_id(true);
            $_SESSION['setup_granted'] = time();
            login_record('setup', 'setup', true);
            audit('setup-start', $host, '', 'ok', 'Setup wizard opened with the setup code', 'setup');
            header('Location: setup.php'); exit;
        } else { login_record('setup', 'setup', false); $error = 'That setup code is not correct.'; }
    } elseif (isset($_GET['code'])) {
        $error = '';   // prefill from the link printed by ./gencore install
    }
    $step = 'code';
}

function ctl(string $helper, array $args): array { return controller_json($helper, $args); }
function wiz_done(): never {
    ep_setting_set('setup_done', '1');
    audit('setup-finish', SITE_HOST, '', 'ok', 'Setup wizard finished', current_user() ?: 'setup');
    unset($_SESSION['setup_granted']);
    header('Location: /admin/login.php'); exit;
}

// ── actions ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $step !== 'code' && !$restoring) {
    verify_csrf();
    $act = (string)($_POST['step'] ?? '');
    if ($act === 'admin' && $needed) {
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $name = trim((string)($_POST['name'] ?? ''));
        $p1 = (string)($_POST['password'] ?? ''); $p2 = (string)($_POST['password2'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $error = 'That is not a valid email address.';
        elseif (!str_ends_with($email, '@' . $dom)) {
            $want = substr($email, strrpos($email, '@') + 1);
            $error = "This server was installed for the mail domain $dom. To use $want instead, run this on the server in the gencore-mail folder, then reload this page: ./gencore set-domain $want";
        }
        elseif (strlen($p1) < 12) $error = 'Use at least 12 characters for the administrator password.';
        elseif ($p1 !== $p2) $error = 'The two passwords are not the same.';
        else {
            if (!get_domain($dom)) add_domain($dom, '', 0, 0, 0);
            $why = create_mailbox_full($email, $p1, $name !== '' ? $name : 'Administrator', $dom, 2048);
            if ($why === '') {
                db()->prepare('UPDATE mailbox SET isglobaladmin = 1 WHERE username = ?')->execute([$email]);
                audit('setup-admin', $email, ['domain' => $dom], 'ok', 'First administrator created by the setup wizard', 'setup');
                $_SESSION['setup_admin'] = $email;
                header('Location: setup.php?s=access'); exit;
            }
            $error = 'Could not create the mailbox: ' . $why . '.';
        }
        $step = 'admin';
    } elseif ($act === 'access') {
        $nets = array_values(array_filter(preg_split('/[\s,;]+/', (string)($_POST['nets'] ?? ''))));
        $r = $nets ? ctl('setup', array_merge(['admin-allow'], $nets)) : ['ok' => false, 'error' => 'Give at least one address.'];
        if (!empty($r['ok'])) {
            audit('setup-admin-allow', $host, ['nets' => $nets], 'ok', 'Admin panel networks set', $who);
            header('Location: setup.php?s=dns'); exit;
        }
        $error = $r['error'] ?? 'Could not save.'; $step = 'access';
    } elseif ($act === 'cloudflare') {
        $step = 'dns';
        $cf = cf_publish(trim((string)($_POST['cf_token'] ?? '')), trim((string)($_POST['ip'] ?? '')));
        $info = $cf['msg']; if (!$cf['ok']) { $error = $cf['msg']; $info = ''; }
        audit('setup-cloudflare', $dom, ['created' => $cf['created'] ?? []], $cf['ok'] ? 'ok' : 'failed', $cf['msg'], $who);
    } elseif ($act === 'acme') {
        $r = ctl('setup', ['acme', 'on']);
        if (!empty($r['ok'])) { audit('setup-acme', $host, '', 'ok', "Let's Encrypt switched on", $who); header('Location: setup.php?s=https&wait=' . time()); exit; }
        $error = $r['error'] ?? 'Could not switch it on.'; $step = 'https';
    } elseif ($act === 'finish') {
        wiz_done();
    } elseif ($act === 'upload' && $needed && $docker) {
        $step = 'restore';
        $f = $_FILES['archive'] ?? null;
        if (!$f || $f['error'] !== UPLOAD_ERR_OK) $error = 'The upload did not arrive' . ($f && in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? ': the file is too large for an upload. Copy it into the backups folder on the server instead.' : '.');
        elseif (!str_ends_with((string)$f['name'], '.tar.zst.gpg')) $error = 'That is not a GenCore backup file (….tar.zst.gpg).';
        else {
            $dest = '/var/lib/gencore/incoming/upload-' . date('Ymd-His') . '.tar.zst.gpg';
            if (move_uploaded_file($f['tmp_name'], $dest)) { chmod($dest, 0640); $_SESSION['restore_pick'] = basename($dest); }
            else $error = 'Could not store the upload.';
        }
    } elseif (in_array($act, ['check', 'restore'], true) && $needed && $docker) {
        $step = 'restore';
        $name = (string)($_POST['name'] ?? ''); $pass = (string)($_POST['pass'] ?? ($_SESSION['restore_pass'] ?? ''));
        if ($act === 'restore' && trim((string)($_POST['confirm'] ?? '')) !== 'RESTORE') $error = 'Type RESTORE to confirm.';
        elseif ($name === '' || $pass === '') $error = 'Choose a backup and enter its passphrase.';
        else {
            if ($act === 'restore') audit('setup-restore', $name, '', 'ok', 'Restore from backup started', 'setup');   // before the audit table is replaced
            $r = ctl('backup', ['start', $act === 'check' ? 'verify' : 'restore', $name, $pass]);
            if (!empty($r['ok'])) {
                $_SESSION['restore_pick'] = $name; $_SESSION['restore_pass'] = $pass;
                if ($act === 'restore') { $_SESSION['restoring'] = time(); unset($_SESSION['restore_pass']); }
                header('Location: setup.php?s=restore&job=1'); exit;
            }
            $error = $r['error'] ?? 'Could not start.';
        }
    }
}

// ── Cloudflare: create the records that are missing (never changes existing ones) ──
function cf_api(string $tok, string $method, string $path, ?array $body = null): array {
    $c = curl_init('https://api.cloudflare.com/client/v4' . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $tok, 'Content-Type: application/json']]
        + ($body !== null ? [CURLOPT_POSTFIELDS => json_encode($body)] : []));
    $r = json_decode((string)curl_exec($c), true); curl_close($c);
    return is_array($r) ? $r : ['success' => false, 'errors' => [['message' => 'no answer from Cloudflare']]];
}
function cf_publish(string $tok, string $ip): array {
    if (!preg_match('/^[A-Za-z0-9_-]{30,60}$/', $tok)) return ['ok' => false, 'msg' => 'That does not look like a Cloudflare API token.'];
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return ['ok' => false, 'msg' => "Enter this server's public IPv4 address."];
    $z = cf_api($tok, 'GET', '/zones?name=' . rawurlencode(SITE_DOMAIN));
    $zid = $z['result'][0]['id'] ?? '';
    if (!$zid) return ['ok' => false, 'msg' => 'Cloudflare: ' . ($z['errors'][0]['message'] ?? 'the token cannot see the zone ' . SITE_DOMAIN)];
    $created = []; $skipped = [];
    foreach (expected_records($ip) as $k => [$type, $name, $content, $prio]) {
        if ($type === 'PTR') continue;
        $ex = cf_api($tok, 'GET', "/zones/$zid/dns_records?type=$type&name=" . rawurlencode($name));
        $have = array_filter($ex['result'] ?? [], fn($r) => $type !== 'TXT' || str_starts_with((string)$r['content'], '"' . explode(' ', $content)[0]) || str_starts_with((string)$r['content'], explode(' ', $content)[0]));
        if ($have) { $skipped[] = $k; continue; }
        $rec = ['type' => $type, 'name' => $name, 'content' => $content, 'ttl' => 1] + ($type === 'A' ? ['proxied' => false] : []) + ($prio !== null ? ['priority' => $prio] : []);
        $r = cf_api($tok, 'POST', "/zones/$zid/dns_records", $rec);
        if (empty($r['success'])) return ['ok' => false, 'msg' => "Cloudflare refused the $k record: " . ($r['errors'][0]['message'] ?? 'unknown error'), 'created' => $created];
        $created[] = $k;
    }
    return ['ok' => true, 'created' => $created, 'msg' => ($created ? 'Created: ' . implode(', ', $created) . '. ' : 'Nothing to create. ') . ($skipped ? 'Already there (not changed): ' . implode(', ', $skipped) . '.' : '')];
}

/** The records a GenCore domain needs: key => [type, name, content, priority]. */
function expected_records(string $ip): array {
    static $dkim = null;
    if ($dkim === null) { $r = controller_json('setup', ['dkim', SITE_DOMAIN]); $dkim = $r['value'] ?? ''; }
    $d = SITE_DOMAIN; $h = SITE_HOST;
    return [
        'A' => ['A', $h, $ip, null],
        'MX' => ['MX', $d, $h, 10],
        'SPF' => ['TXT', $d, 'v=spf1 mx -all', null],
        'DKIM' => ['TXT', "dkim._domainkey.$d", $dkim, null],
        'DMARC' => ['TXT', "_dmarc.$d", 'v=DMARC1; p=none; rua=mailto:' . SITE_ADMIN, null],
        'PTR' => ['PTR', $ip, $h, null],
    ];
}

function txt_records(string $n): array {
    return array_map(fn($x) => (string)($x['txt'] ?? implode('', $x['entries'] ?? [])), @dns_get_record($n, DNS_TXT) ?: []);
}

/** Live DNS check: key => [state ok|bad|wait, what is published, advice]. */
function dns_live(string $ip): array {
    $d = SITE_DOMAIN; $h = SITE_HOST; $exp = expected_records($ip); $out = [];
    $a = array_column(@dns_get_record($h, DNS_A) ?: [], 'ip');
    $out['A'] = [$a ? ($ip === '' || in_array($ip, $a, true) ? 'ok' : 'bad') : 'bad', implode(', ', $a), $a ? ($ip === '' || in_array($ip, $a, true) ? '' : "Points elsewhere, not to $ip.") : "No address for $h yet."];
    $mx = array_map(fn($r) => rtrim(strtolower($r['target']), '.'), @dns_get_record($d, DNS_MX) ?: []);
    $out['MX'] = [in_array($h, $mx, true) ? 'ok' : 'bad', implode(', ', $mx), in_array($h, $mx, true) ? '' : ($mx ? "Mail for $d goes to another server." : "No MX record: nobody can send mail to $d.")];
    $spf = array_values(array_filter(txt_records($d), fn($t) => str_starts_with(strtolower($t), 'v=spf1')));
    $sok = $spf && (preg_match('/\bmx\b/', $spf[0]) || ($ip !== '' && str_contains($spf[0], "ip4:$ip")));
    $out['SPF'] = [$sok ? 'ok' : 'bad', $spf[0] ?? '', $spf ? ($sok ? '' : 'The SPF record does not include this server (add "mx").') : 'No SPF record.'];
    $dk = txt_records("dkim._domainkey.$d"); $want = preg_replace('/\s+/', '', $exp['DKIM'][2]);
    $dok = $want !== '' && array_filter($dk, fn($t) => preg_replace('/\s+/', '', $t) === $want);
    $out['DKIM'] = [$dok ? 'ok' : 'bad', $dk ? substr($dk[0], 0, 60) . '…' : '', $dok ? '' : ($dk ? 'A different key is published: replace it with this one.' : 'No DKIM key published: mail may land in spam.')];
    $dm = array_values(array_filter(txt_records("_dmarc.$d"), fn($t) => str_starts_with(strtolower($t), 'v=dmarc1')));
    $out['DMARC'] = [$dm ? 'ok' : 'bad', $dm[0] ?? '', $dm ? '' : 'No DMARC record.'];
    $ptr = $ip !== '' ? (string)@gethostbyaddr($ip) : '';
    $out['PTR'] = [$ptr === $h ? 'ok' : 'wait', $ptr !== $ip ? $ptr : '', $ptr === $h ? '' : "Ask your hosting provider to set the reverse DNS of $ip to $h. Many servers refuse mail without it."];
    return $out;
}

// ── views ──
if ($step === '') $step = $needed ? 'start' : 'access';
if ($step === 'restore' && (!$needed || !$docker)) $step = $needed ? 'start' : 'access';
if ($step === 'admin' && !$needed) $step = 'access';
$st = in_array($step, ['access', 'https', 'restore'], true) ? ctl('setup', ['status']) : [];
$steps = ['admin' => 'Administrator', 'access' => 'Admin access', 'dns' => 'DNS records', 'https' => 'HTTPS', 'finish' => 'Finish'];
$order = array_keys($steps); $cur = array_search($step, $order, true);
$job = ($step === 'restore') ? ctl('backup', ['job']) : [];
$running = ($job['state'] ?? '') === 'running';
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<?php if ($running || ($step === 'https' && isset($_GET['wait']) && empty($st['cert']['valid']) && time() - (int)$_GET['wait'] < 600)): ?><meta http-equiv="refresh" content="<?= $running ? 3 : 10 ?>"><?php endif; ?>
<base href="/admin/">
<title>Set up · GenCore</title>
<script>(function(){var t=null;try{t=localStorage.getItem('ep-theme');}catch(e){}if(!t)t=matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light';document.documentElement.setAttribute('data-bs-theme',t);})();</script>
<link rel="stylesheet" href="vendor/tabler/css/tabler.min.css?v=1.7.4">
<link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
<link rel="stylesheet" href="auth.css?v=<?= filemtime(__DIR__ . '/auth.css') ?>">
</head>
<body class="auth">
<aside class="brandside" aria-label="Setup progress">
  <div class="bs-logo"><svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><rect x="2" y="4" width="20" height="16" rx="3"/><path d="M2.5 7l9.5 6 9.5-6"/></svg><span>GenCore Mail<small>Setup</small></span></div>
  <h2 class="bs-h"><?= $step === 'restore' ? 'Restore your mail server' : 'Set up mail for ' . h($dom) ?></h2>
  <?php if ($step !== 'restore'): ?><p class="bs-p">Server name <span class="mono"><?= h($host) ?></span></p><?php endif; ?>
  <?php if ($step === 'code' || $step === 'start' || $step === 'restore'): ?>
  <p class="bs-p">A few steps: an administrator, who may open the admin panel, the DNS records for <?= h($dom) ?>, and a certificate. Or bring everything back from a GenCore backup.</p>
  <?php else: ?>
  <ol class="wz-steps">
    <?php foreach ($steps as $k => $label): $i = array_search($k, $order, true); $done = $cur !== false && $i < $cur || ($k === 'admin' && !$needed); ?>
    <li class="<?= $k === $step ? 'on' : ($done ? 'done' : '') ?>"<?= $k === $step ? ' aria-current="step"' : '' ?>><i><?= $done ? '✓' : $i + 1 ?></i><?= h($label) ?></li>
    <?php endforeach; ?>
  </ol>
  <?php endif; ?>
  <div class="bs-foot"><span>Your connection from <span class="mono"><?= h(client_ip()) ?></span> is logged.</span></div>
</aside>

<main class="formside">
<div class="authcard<?= in_array($step, ['dns', 'restore'], true) ? ' wide' : '' ?>">
  <?php if ($error): ?><div class="msg err" role="alert"><?= h($error) ?></div><?php endif; ?>
  <?php if (!$error && $info): ?><div class="msg inf" role="status"><?= h($info) ?></div><?php endif; ?>
  <?php if ($hostApart && in_array($step, ['start', 'admin', 'dns'], true)): ?>
  <div class="msg warn" role="note">The server name <b><?= h($host) ?></b> is not in your mail domain <b><?= h($dom) ?></b>. That works: its address (A) record goes in the DNS of <?= h($hostZone) ?>. To call the server <span class="mono">mail.<?= h($dom) ?></span> instead, run on the server, in the gencore-mail folder: <code>./gencore set-domain <?= h($dom) ?> --hostname mail.<?= h($dom) ?></code> and open the new address.</div>
  <?php endif; ?>

<?php if ($step === 'code'): ?>
  <h1>Welcome</h1>
  <?php if ($token === ''): ?>
  <p class="lead">This server has no setup code. Set <span class="mono">SETUP_TOKEN</span> in <span class="mono">docker/.env</span> and run <span class="mono">./gencore up</span>.</p>
  <?php else: ?>
  <p class="lead">Enter the setup code that <span class="mono">./gencore install</span> printed. It proves you installed this server.</p>
  <form method="post" action="setup.php" autocomplete="off"><?= csrf_field() ?><input type="hidden" name="step" value="code">
    <div class="wz-form">
      <div class="f"><label for="code">Setup code</label><input class="mono" type="text" id="code" name="code" required autofocus spellcheck="false" value="<?= h((string)($_GET['code'] ?? '')) ?>"></div>
      <button class="btn p go" type="submit">Continue</button>
    </div>
  </form>
  <p class="note">Lost it? It is <span class="mono">SETUP_TOKEN</span> in <span class="mono">docker/.env</span> on the server.</p>
  <?php endif; ?>

<?php elseif ($step === 'start'): ?>
  <h1>How do you want to start?</h1>
  <div class="wz-choices">
    <a class="wz-choice" href="setup.php?s=admin"><b>Set up a new mail server</b><span>Create the administrator for <?= h($dom) ?>, then publish DNS records and get a certificate.</span></a>
    <?php if ($docker): ?><a class="wz-choice" href="setup.php?s=restore"><b>Restore from a GenCore backup</b><span>Moving servers or recovering: mailboxes, mail, settings, DKIM keys, calendars and contacts come back as they were.</span></a><?php endif; ?>
  </div>

<?php elseif ($step === 'admin'): ?>
  <h1>Administrator</h1>
  <p class="lead">A mailbox that can also sign in to the admin panel. At the first sign-in you link an authenticator app.</p>
  <form method="post" action="setup.php?s=admin" autocomplete="off"><?= csrf_field() ?><input type="hidden" name="step" value="admin">
    <div class="wz-form">
      <div class="f"><label for="email">Email address</label><input type="email" id="email" name="email" required value="<?= h((string)($_POST['email'] ?? SITE_ADMIN)) ?>" autocomplete="username"><span class="note">The mail domain is <b><?= h($dom) ?></b> (set at install). Wrong domain? Run <code>./gencore set-domain yourdomain.org</code> on the server, then reload this page. Add more domains later in the panel.</span></div>
      <div class="f"><label for="name">Name</label><input type="text" id="name" name="name" value="<?= h((string)($_POST['name'] ?? '')) ?>" placeholder="Administrator" autocomplete="name"></div>
      <div class="f"><label for="password">Password <span class="note">12 characters or more</span></label><input type="password" id="password" name="password" required minlength="12" autocomplete="new-password"></div>
      <div class="f"><label for="password2">Password again</label><input type="password" id="password2" name="password2" required minlength="12" autocomplete="new-password"></div>
      <button class="btn p go" type="submit">Create administrator</button>
    </div>
  </form>

<?php elseif ($step === 'access'): $nets = $st['admin_allow'] ?? []; $me = client_ip(); ?>
  <h1>Who may open the admin panel?</h1>
  <?php if (($st['mode'] ?? '') !== 'docker'): ?>
  <p class="lead">On this server the allowed networks are set in nginx by hand (<span class="mono">gencore-admin-allow.conf</span>).</p>
  <a class="btn p go" href="setup.php?s=dns">Continue</a>
  <?php else:
    $nl = $nets ?: preg_split('/[\s,]+/', trim((string)(getenv('ADMIN_ALLOW') ?: '10.0.0.0/8 172.16.0.0/12 192.168.0.0/16')));
    $inside = false; foreach ($nl as $n) if (ip_in_nets($me, [$n])) $inside = true;
    if (!$inside && filter_var($me, FILTER_VALIDATE_IP)) $nl[] = $me . (str_contains($me, ':') ? '/128' : '/32'); ?>
  <p class="lead">The panel answers only these addresses (one per line, single IPs or networks). Your address <span class="mono"><?= h($me) ?></span> <?= $inside ? 'is already covered.' : 'is added below.' ?></p>
  <form method="post" action="setup.php?s=access"><?= csrf_field() ?><input type="hidden" name="step" value="access">
    <div class="wz-form">
      <div class="f"><label for="nets">Allowed addresses</label><textarea class="mono" id="nets" name="nets" rows="6" spellcheck="false"><?= h(implode("\n", array_filter($nl))) ?></textarea>
        <span class="note">Office IPs, a VPN range. If your address changes later, sign in from an allowed one or edit it with <span class="mono">./gencore</span> on the server.</span></div>
      <button class="btn p go" type="submit">Save and continue</button>
    </div>
  </form>
  <?php endif; ?>

<?php elseif ($step === 'dns'):
    $ip = (string)($_POST['ip'] ?? (SITE_PUBLIC_IPS[0] ?? ''));
    if ($ip === '') { $a = array_column(@dns_get_record($host, DNS_A) ?: [], 'ip'); $ip = $a[0] ?? ''; }
    $exp = expected_records($ip); $live = dns_live($ip); $okn = count(array_filter($live, fn($r) => $r[0] === 'ok')); ?>
  <h1>DNS records for <?= h($dom) ?></h1>
  <p class="lead">Publish these at your DNS provider. <?= $okn ?> of <?= count($live) ?> are in place. Changes can take a few minutes to show.</p>
  <table class="wz-dns">
    <thead><tr><th>Record</th><th>Publish</th><th>Now</th></tr></thead>
    <tbody>
    <?php foreach ($exp as $k => [$type, $name, $content, $prio]): [$state, $now, $why] = $live[$k]; ?>
      <tr>
        <td><span class="wz-state <?= $state ?>" aria-label="<?= $state === 'ok' ? 'correct' : ($state === 'wait' ? 'ask your provider' : 'missing or wrong') ?>"></span><b><?= h($k) ?></b></td>
        <td><?php if ($k === 'PTR'): ?><span class="note">Reverse DNS of</span> <span class="mono"><?= h($name ?: 'your IP') ?></span> → <span class="mono"><?= h($content) ?></span>
            <?php else: ?><div class="wz-rec mono"><span><?= h($name) ?></span> <span><?= h($type) ?></span><?= $prio !== null ? ' <span>' . (int)$prio . '</span>' : '' ?> <span class="wz-val"><?= h($type === 'TXT' ? '"' . $content . '"' : $content . ($type === 'MX' ? '.' : '')) ?></span></div><?php endif; ?>
            <?php if ($k === 'A' && $hostApart): ?><div class="note">In the DNS of <?= h($hostZone) ?>, not <?= h($dom) ?>.</div><?php endif; ?>
            <?php if ($why): ?><div class="note"><?= h($why) ?></div><?php endif; ?></td>
        <td class="mono wz-now"><?= h($now !== '' ? $now : '–') ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <div class="wz-row">
    <a class="btn" href="setup.php?s=dns">Check again</a>
    <a class="btn p" href="setup.php?s=https"><?= $okn >= 5 ? 'Continue' : 'Continue anyway' ?></a>
  </div>
  <details class="wz-cf"<?= ($_POST['step'] ?? '') === 'cloudflare' ? ' open' : '' ?>>
    <summary>My domain is on Cloudflare: create the records for me</summary>
    <form method="post" action="setup.php?s=dns" autocomplete="off"><?= csrf_field() ?><input type="hidden" name="step" value="cloudflare">
      <div class="wz-form">
        <div class="f"><label for="cf_token">API token <span class="note">Zone · DNS · Edit for <?= h($dom) ?>; used once, not stored</span></label><input type="password" id="cf_token" name="cf_token" required spellcheck="false"></div>
        <div class="f"><label for="ip">This server's public IPv4 address</label><input class="mono" type="text" id="ip" name="ip" required value="<?= h($ip) ?>" inputmode="decimal"></div>
        <button class="btn p" type="submit">Create missing records</button>
        <span class="note">Only records that do not exist are created; existing ones are never changed. The address record is not proxied (mail cannot pass Cloudflare's proxy).</span>
      </div>
    </form>
  </details>

<?php elseif ($step === 'https'): $c = $st['cert'] ?? [];
    // the browser may show a lock from a proxy (Cloudflare...) while this server still has its temporary certificate
    $proxied = !empty($_SERVER['HTTP_CF_CONNECTING_IP']) || !empty($_SERVER['HTTP_CF_RAY']); ?>
  <h1>HTTPS certificate</h1>
  <?php if (!empty($c['valid'])): ?>
  <div class="msg inf" role="status">This server already has a valid certificate for <b><?= h($host) ?></b> from <?= h(preg_replace('/^.*\bO ?= ?([^,]+).*$/', '$1', (string)$c['issuer'])) ?>, valid until <?= h((string)$c['expires']) ?>.<?= !empty($c['letsencrypt']) ? ' It renews by itself.' : ' Renew it before then, or let GenCore get a free one from Let\'s Encrypt.' ?></div>
  <?php if (empty($c['letsencrypt']) && empty($st['acme']) && ($st['mode'] ?? '') === 'docker'): ?>
  <form method="post" action="setup.php?s=https"><?= csrf_field() ?><input type="hidden" name="step" value="acme"><button class="btn" type="submit">Use Let's Encrypt instead (renews by itself)</button></form>
  <?php endif; ?>
  <?php elseif (!empty($st['acme'])): ?>
  <div class="msg inf" role="status">Requesting a certificate for <?= h($host) ?> from Let's Encrypt… This page checks again every 10 seconds. If it takes more than a few minutes, check that <?= h($host) ?> points to this server (not to a proxy) and port 80 is open.</div>
  <?php else: ?>
  <?php if (!empty($c['trusted']) && empty($c['covers_host'])): ?>
  <div class="msg warn" role="alert">The installed certificate is not for <b><?= h($host) ?></b> (it is for <?= h((string)$c['subject']) ?>): mail apps will refuse it.</div>
  <?php elseif ($proxied): ?>
  <div class="msg warn" role="note">Your browser shows a secure connection because it goes through Cloudflare's proxy. Mail apps connect to this server directly, and this server still has a temporary certificate. In Cloudflare set <?= h($host) ?> to <b>DNS only</b> (grey cloud): mail cannot pass the proxy, and Let's Encrypt needs to reach this server.</div>
  <?php endif; ?>
  <p class="lead">The server uses a temporary self-signed certificate: browsers and mail apps warn about it. Once <b><?= h($host) ?></b> points to this server (DNS step) and port 80 is reachable, get a free certificate from Let's Encrypt. Mail and the webmail switch to it automatically.</p>
  <?php if (($st['mode'] ?? '') === 'docker'): ?>
  <form method="post" action="setup.php?s=https"><?= csrf_field() ?><input type="hidden" name="step" value="acme"><button class="btn p go" type="submit">Get a certificate</button></form>
  <?php else: ?><p class="note">On this server certificates are managed with certbot.</p><?php endif; ?>
  <?php endif; ?>
  <div class="wz-row"><a class="btn" href="setup.php?s=dns">← DNS</a><a class="btn p" href="setup.php?s=finish">Continue</a></div>

<?php elseif ($step === 'finish'): ?>
  <h1>Ready</h1>
  <p class="lead">Sign in to the admin panel<?= !empty($_SESSION['setup_admin']) ? ' as <b>' . h($_SESSION['setup_admin']) . '</b>' : '' ?>. You will link an authenticator app, then you can add mailboxes. Webmail: <span class="mono">https://<?= h($host) ?>/app/</span></p>
  <ul class="wz-next">
    <li>Copy <span class="mono">docker/backup.passphrase</span> somewhere safe: backups cannot be opened without it. Backups run every night (Backup page).</li>
    <li>You can come back to the DNS and HTTPS checks from the dashboard.</li>
  </ul>
  <form method="post" action="setup.php"><?= csrf_field() ?><input type="hidden" name="step" value="finish"><button class="btn p go" type="submit">Finish and sign in</button></form>

<?php elseif ($step === 'restore'):
    $list = ctl('backup', ['list'])['archives'] ?? [];
    $pick = (string)($_SESSION['restore_pick'] ?? ($list[0]['name'] ?? ''));
    $res = !isset($_GET['other']) && ($job['job'] ?? '') === 'verify' && ($job['state'] ?? '') === 'ok' && ($job['name'] ?? '') === $pick ? ($job['result'] ?? null) : null; ?>
  <h1>Restore from a backup</h1>
  <?php if ($running): ?>
  <div class="msg inf" role="status"><?= ($job['job'] ?? '') === 'restore' ? 'Restoring' : 'Checking the backup' ?>: <?= h((string)($job['step'] ?? '')) ?>… This page updates by itself.</div>
  <?php elseif (($job['job'] ?? '') === 'restore' && ($job['state'] ?? '') === 'ok'): unset($_SESSION['setup_granted'], $_SESSION['restore_pick'], $_SESSION['restoring']); ?>
  <div class="msg inf" role="status">Restore complete: backup of <?= h((string)($job['result']['manifest']['hostname'] ?? '')) ?> from <?= h((string)($job['result']['manifest']['created'] ?? '')) ?>.</div>
  <p class="lead">Sign in with an administrator account from the backup.</p>
  <a class="btn p go" href="/admin/login.php">Sign in</a>
  <?php else: ?>
    <?php if ($restoring) unset($_SESSION['restoring']); ?>
    <?php if (($job['state'] ?? '') === 'failed' && in_array($job['job'] ?? '', ['verify', 'restore'], true)): ?><div class="msg err" role="alert"><?= h(($job['job'] === 'restore' ? 'The restore stopped: ' : 'The backup could not be opened: ') . trim(substr((string)($job['error'] ?? ''), -300))) ?></div><?php endif; ?>
  <p class="lead">Replaces everything on this new server with the backup: mailboxes and mail, domains, settings, DKIM keys, calendars and contacts, webmail data.</p>
  <form method="post" action="setup.php?s=restore" enctype="multipart/form-data" class="wz-upload"><?= csrf_field() ?><input type="hidden" name="step" value="upload">
    <div class="f"><label for="archive">Upload a backup file</label><input type="file" id="archive" name="archive" accept=".gpg" required></div>
    <button class="btn" type="submit">Upload</button>
  </form>
  <p class="note">Large backups: copy the file into the <span class="mono">backups</span> folder next to <span class="mono">./gencore</span> on the server; it appears below.</p>
  <?php if ($list): ?>
  <form method="post" action="setup.php?s=restore" autocomplete="off"><?= csrf_field() ?>
    <div class="wz-form">
      <?php if ($res): $m = $res['manifest']; $sv = $res['settings'] ?? []; ?>
      <div class="f"><span class="wz-legend">Backup</span><span class="mono"><?= h($pick) ?></span> <a class="linkbtn" href="setup.php?s=restore&amp;other=1">Choose another</a></div>
      <div class="msg inf" role="status">Backup of <b><?= h((string)$m['hostname']) ?></b> from <?= h((string)$m['created']) ?> (GenCore <?= h((string)$m['version']) ?>): <?= (int)$res['messages'] ?> messages, <?= h(format_bytes((int)$res['bytes'])) ?>, databases <?= h(implode(', ', $res['databases'])) ?>.</div>
      <?php if (($sv['MAIL_HOSTNAME'] ?? $host) !== $host || ($sv['PRIMARY_DOMAIN'] ?? $dom) !== $dom): ?>
      <div class="msg warn">This server was installed as <b><?= h($host) ?></b> (<?= h($dom) ?>); the backup is from <b><?= h((string)($sv['MAIL_HOSTNAME'] ?? '')) ?></b> (<?= h((string)($sv['PRIMARY_DOMAIN'] ?? '')) ?>). Mail and accounts restore either way. To keep the old names, use <span class="mono">./gencore restore</span> on the server instead: it takes the names from the backup.</div>
      <?php endif; ?>
      <?php if (!empty($sv['MAIL_DOMAINS']) && $sv['MAIL_DOMAINS'] !== (string)(getenv('MAIL_DOMAINS') ?: $dom)): ?>
      <div class="msg warn">The backup has these mail domains: <span class="mono"><?= h($sv['MAIL_DOMAINS']) ?></span>. After the restore set <span class="mono">MAIL_DOMAINS=<?= h($sv['MAIL_DOMAINS']) ?></span> in <span class="mono">docker/.env</span> and run <span class="mono">./gencore up</span>, so all of them can use the webmail.</div>
      <?php endif; ?>
      <input type="hidden" name="step" value="restore"><input type="hidden" name="name" value="<?= h($pick) ?>">
      <div class="f"><label for="confirm">Type RESTORE to replace this server's data with this backup</label><input class="mono" type="text" id="confirm" name="confirm" required autocomplete="off" spellcheck="false"></div>
      <button class="btn dfill go" type="submit">Restore</button>
      <?php else: ?>
      <fieldset class="f"><legend class="wz-legend">Backup</legend>
        <?php foreach ($list as $a): ?><label class="wz-pick"><input type="radio" name="name" value="<?= h($a['name']) ?>" <?= $a['name'] === $pick ? 'checked' : '' ?>> <span class="mono"><?= h($a['name']) ?></span> <span class="note"><?= h(format_bytes((int)$a['size'])) ?> · <?= h(date('Y-m-d H:i', (int)$a['mtime'])) ?></span></label><?php endforeach; ?>
      </fieldset>
      <input type="hidden" name="step" value="check">
      <div class="f"><label for="pass">Backup passphrase</label><input type="password" id="pass" name="pass" required autocomplete="off"><span class="note">The contents of <span class="mono">docker/backup.passphrase</span> (or the passphrase file) on the old server.</span></div>
      <button class="btn p go" type="submit">Check the backup</button>
      <?php endif; ?>
    </div>
  </form>
  <?php endif; ?>
  <a class="linkbtn" href="setup.php?s=start">← Back</a>
  <?php endif; ?>
<?php endif; ?>
</div>
</main>
</body>
</html>
