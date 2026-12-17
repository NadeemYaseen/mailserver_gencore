<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Policies (roadmap v0.3): server-wide rules. Password rules (M-05) apply wherever a mailbox password is set: here in
 * the panel (new mailbox, change, import) and in GenCore Mail (users changing their own password).
 */
require_once __DIR__ . '/layout.php';
require_auth();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (($_POST['action'] ?? '') === 'passwords') {
        $new = [
            'pw_min_length' => max(8, min(64, (int)($_POST['pw_min_length'] ?? 8))),
            'pw_kinds' => max(0, min(4, (int)($_POST['pw_kinds'] ?? 3))),
            'pw_passphrase_length' => !empty($_POST['pw_passphrase']) ? max(12, min(64, (int)($_POST['pw_passphrase_length'] ?? 16))) : 0,
            'pw_block_name' => (int)!empty($_POST['pw_block_name']),
            'pw_block_common' => (int)!empty($_POST['pw_block_common']),
        ];
        foreach ($new as $k => $v) ep_setting_set($k, (string)$v);
        audit('policy-passwords', 'password policy', $new, 'ok', 'Password rules saved');
        flash('success', 'Saved. New passwords must follow the rules from now on; existing passwords keep working.');
    } elseif (($_POST['action'] ?? '') === 'mtasts' && is_global_admin()) {   // M-11
        $mode = in_array($_POST['mode'] ?? '', ['none', 'testing', 'enforce'], true) ? $_POST['mode'] : 'testing';
        try {
            $old = ep_db()->query("SELECT v FROM branding WHERE k = 'mta_sts_mode'")->fetchColumn() ?: 'testing';
            if ($mode !== $old) {
                $st = ep_db()->prepare('REPLACE INTO branding (k, v) VALUES (?, ?)');
                $st->execute(['mta_sts_mode', $mode]);
                $st->execute(['mta_sts_id', date('YmdHis')]);   // senders re-read the policy when the id changes
            }
            audit('policy-mtasts', 'MTA-STS', ['mode' => $mode], 'ok', 'MTA-STS mode: ' . $mode);
            flash('success', $mode === $old ? 'No change.' : 'Saved. Now update the _mta-sts TXT record of each domain to the new id (shown below), so senders read the new policy.');
        } catch (PDOException $e) { flash('danger', 'The branding table is missing: run the database migrations.'); }
    } elseif (in_array($_POST['action'] ?? '', ['tls-add', 'tls-del'], true) && is_global_admin()) {   // I-06
        $d = strtolower(trim((string)($_POST['domain'] ?? '')));
        if (!preg_match('/^(?=.{3,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $d)) {
            flash('danger', 'Enter a domain name, for example partner-hospital.org.');
        } elseif ($_POST['action'] === 'tls-del') {
            db()->prepare('DELETE FROM tls_policy WHERE domain = ?')->execute([$d]);
            audit('policy-tls-del', $d, [], 'ok', 'TLS rule removed');
            flash('success', "Mail to $d is encrypted when possible again (the default).");
        } else {
            $pol = in_array($_POST['policy'] ?? '', ['encrypt', 'verify', 'secure', 'dane-only'], true) ? $_POST['policy'] : 'encrypt';
            db()->prepare('REPLACE INTO tls_policy (domain, policy, note, created_by, created) VALUES (?, ?, ?, ?, UNIX_TIMESTAMP())')
                ->execute([$d, $pol, mb_substr(trim((string)($_POST['note'] ?? '')), 0, 255), current_user()]);
            audit('policy-tls-add', $d, ['policy' => $pol], 'ok', 'TLS rule saved');
            flash('success', "Saved. Mail to $d now leaves only as the rule says; if their server cannot do it, the mail waits in the queue (and bounces after 5 days).");
        }
    }
    header('Location: policies.php'); exit;
}

$p = pw_policy();
try { $sts = ep_db()->query("SELECT k, v FROM branding WHERE k IN ('mta_sts_mode', 'mta_sts_id')")->fetchAll(PDO::FETCH_KEY_PAIR); }
catch (PDOException $e) { $sts = null; }
$stsMode = $sts['mta_sts_mode'] ?? 'testing'; $stsId = $sts['mta_sts_id'] ?? '20261210000000';
$dnsAll = json_decode((string)(ep_db()->query("SELECT v FROM metrics WHERE k = 'dns'")->fetchColumn() ?: '{}'), true) ?: [];
$examples = ['summer24' => 'x@' . SITE_DOMAIN, 'Clinic-2027' => 'x@' . SITE_DOMAIN, 'blue lamp orchard river' => 'x@' . SITE_DOMAIN, 'Password123' => 'x@' . SITE_DOMAIN];
layout_start('Policies', 'policies', ['crumbs' => [['Administration', null]], 'sub' => 'Rules that apply to every domain on this server.']);
?>
<div class="grid g-2">
  <form class="card" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="passwords">
    <h3>Mailbox passwords</h3>
    <p class="note">For new passwords: set by an admin (new mailbox, change, import) or by the user in <?= h(brand_app()) ?>. Existing passwords keep working.</p>
    <div class="grid g-2e mt-2">
      <div class="field"><label for="pml">Minimum length</label><input id="pml" name="pw_min_length" type="number" min="8" max="64" value="<?= $p['pw_min_length'] ?>"><small>8 or more.</small></div>
      <div class="field"><label for="pk">Character kinds needed</label><select id="pk" name="pw_kinds">
        <?php foreach ([0 => 'Any', 2 => '2 of 4', 3 => '3 of 4', 4 => 'All 4'] as $v => $l): ?><option value="<?= $v ?>" <?= $p['pw_kinds'] === $v ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?>
        <?php if ($p['pw_kinds'] === 1): ?><option value="1" selected>1 of 4</option><?php endif; ?>
      </select><small>Lowercase, capitals, numbers, symbols.</small></div>
    </div>
    <label class="small mt-2"><input type="checkbox" name="pw_passphrase" value="1" <?= $p['pw_passphrase_length'] > 0 ? 'checked' : '' ?>> Long passphrases do not need mixed characters, from
      <input name="pw_passphrase_length" type="number" min="12" max="64" value="<?= $p['pw_passphrase_length'] ?: 16 ?>" style="width:70px;padding:2px 6px"> characters</label>
    <small class="note d-block">Four random words are stronger and easier to remember than a short mix of symbols.</small>
    <label class="small mt-2"><input type="checkbox" name="pw_block_name" value="1" <?= $p['pw_block_name'] ? 'checked' : '' ?>> Must not contain the mailbox name</label>
    <label class="small"><input type="checkbox" name="pw_block_common" value="1" <?= $p['pw_block_common'] ? 'checked' : '' ?>> Refuse well-known passwords (password123, 12345678, …)</label>
    <div class="actions"><button class="btn p" type="submit">Save</button></div>
  </form>
  <div class="card"><h3>What users see</h3>
    <p class="small"><?= h(pw_policy_text($p)) ?></p>
    <div class="tablewrap"><table class="t"><thead><tr><th>Example</th><th>Result</th></tr></thead><tbody>
    <?php foreach ($examples as $pw => $who): $why = password_problem($who, $pw, $p); ?>
      <tr><td class="mono"><?= h($pw) ?></td><td><?= $why === '' ? pill('allowed', 'ok') : pill('refused', 'b') . ' <span class="note">' . h($why) . '</span>' ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <p class="note mt-2">Panel admin accounts always need 12 characters or more, plus two-step sign-in.</p>
  </div>
</div>
<?php if ($sts !== null && is_global_admin()): ?>
<form class="card mt-3" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="mtasts">
  <h3>Secure delivery to this server (MTA-STS)</h3>
  <p class="small">Tells senders such as Gmail and Microsoft to deliver to <span class="mono"><?= h(SITE_HOST) ?></span> only over encrypted, verified connections, so nobody on the way can read or redirect mail. Start with <b>Testing</b> (senders only report problems, see TLS-RPT), then switch to <b>Enforce</b> after a couple of weeks without reports.</p>
  <div class="field" style="max-width:320px"><label for="stm">Mode</label><select id="stm" name="mode">
    <?php foreach (['none' => 'Off (published as "none")', 'testing' => 'Testing: report only', 'enforce' => 'Enforce: encrypted delivery only'] as $v => $l): ?><option value="<?= $v ?>" <?= $stsMode === $v ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
  <p class="note mt-2">Each domain needs two DNS records and the name <span class="mono">mta-sts.&lt;domain&gt;</span> on the server's certificate (added automatically in the Docker version once the record points here). The policy file is <span class="mono">https://mta-sts.&lt;domain&gt;/.well-known/mta-sts.txt</span>.</p>
  <div class="tablewrap"><table class="t"><thead><tr><th>Domain</th><th>Records to publish</th><th>Now</th></tr></thead><tbody>
  <?php foreach (array_column(db()->query('SELECT domain FROM domain WHERE active = 1 ORDER BY domain')->fetchAll(), 'domain') as $d):
      $pub = $dnsAll[$d]['mtasts'][0] ?? ''; $okid = $pub !== '' && str_contains($pub, 'id=' . $stsId); ?>
    <tr><td><b><?= h($d) ?></b></td><td class="mono" style="font-size:12px">_mta-sts.<?= h($d) ?>. TXT "v=STSv1; id=<?= h($stsId) ?>"<br>mta-sts.<?= h($d) ?>. CNAME <?= h(SITE_HOST) ?>.<br>_smtp._tls.<?= h($d) ?>. TXT "v=TLSRPTv1; rua=mailto:postmaster@<?= h($d) ?>"</td>
      <td><?= $okid ? pill('published', 'ok') : ($pub !== '' ? pill('old id', 'w') : pill('not yet', 'n')) ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <div class="actions"><button class="btn p" type="submit">Save</button></div>
</form>
<?php endif; ?>
<?php if (is_global_admin()):
    try { $tls = db()->query('SELECT * FROM tls_policy ORDER BY domain')->fetchAll(); } catch (PDOException $e) { $tls = null; }
    $TLS_POL = ['encrypt' => 'Always encrypted', 'verify' => 'Encrypted, certificate checked (MX name)', 'secure' => 'Encrypted, certificate checked (domain name)', 'dane-only' => 'Only with DANE (DNSSEC)']; ?>
<div class="card mt-3"><h3>Encrypted delivery to chosen domains</h3>
  <p class="small">Mail to other servers is encrypted whenever they support it (and checked with DANE where they publish it). For partners you exchange patient data with, you can require it: if their server cannot do it, the message waits instead of leaving unencrypted.</p>
  <?php if ($tls === null): ?><div class="alert alert-warning small">The table is missing: run the database migrations (0013).</div><?php else: ?>
  <div class="tablewrap"><table class="t"><thead><tr><th>Domain</th><th>Rule</th><th>Note</th><th></th></tr></thead><tbody>
  <?php foreach ($tls as $t): ?><tr><td><b><?= h($t['domain']) ?></b></td><td class="small"><?= h($TLS_POL[$t['policy']] ?? $t['policy']) ?></td><td class="small"><?= h($t['note']) ?><div class="note"><?= h($t['created_by']) ?>, <?= h(ago2((int)$t['created'])) ?></div></td>
    <td class="actions-cell"><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="tls-del"><input type="hidden" name="domain" value="<?= h($t['domain']) ?>"><button class="btn btn-xs btn-danger-ghost" type="submit" data-confirm="Remove the rule for <?= h($t['domain']) ?>?">Remove</button></form></td></tr><?php endforeach; ?>
  <?php if (!$tls): ?><tr><td colspan="4" class="text-muted">No rules: every domain gets the default (encrypted when possible).</td></tr><?php endif; ?></tbody></table></div>
  <form method="post" class="mt-2" style="display:flex;gap:8px;flex-wrap:wrap;align-items:end"><?= csrf_field() ?><input type="hidden" name="action" value="tls-add">
    <div class="field"><label for="tdm">Domain</label><input id="tdm" name="domain" required placeholder="partner-hospital.org"></div>
    <div class="field"><label for="tpl">Rule</label><select id="tpl" name="policy"><?php foreach ($TLS_POL as $v => $l): ?><option value="<?= $v ?>"><?= h($l) ?></option><?php endforeach; ?></select></div>
    <div class="field" style="flex:1;min-width:180px"><label for="tnt">Note</label><input id="tnt" name="note" maxlength="255" placeholder="lab results partner"></div>
    <button class="btn p" type="submit">Add</button></form>
  <?php if (!is_file('/etc/postfix/mysql/tls_policy.cf') && (string)getenv('GENCORE_SERVICE') === ''): ?><div class="alert alert-warning small mt-2">Not switched on in this server's Postfix yet (smtp_tls_policy_maps). The rules are saved and used once it is.</div><?php endif; ?>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php layout_end(); ?>
