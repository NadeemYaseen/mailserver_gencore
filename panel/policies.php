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
    <p class="note">For new passwords: set by an admin (new mailbox, change, import) or by the user in GenCore Mail. Existing passwords keep working.</p>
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
<?php layout_end(); ?>
