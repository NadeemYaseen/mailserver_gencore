<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Branding & notices (roadmap M-14): the name, logo and colour users see in GenCore Mail and in notices; who notices
 * come from; quota warnings; and the text of the notices users get (mailbox almost full, mail held as spam).
 * Public values go to emailpanel.branding (the webmail reads them), templates and switches to emailpanel.settings.
 * Notices are put in the inbox by gencore-quota-notify / gencore-quarantine (config/python/gencore_notice.py).
 */
require_once __DIR__ . '/layout.php';
require_auth();
require_super();

// Default texts: keep in step with TEMPLATES in config/python/gencore_notice.py (an empty field means "default").
const NOTICE_TEMPLATES = [
    'quota' => ['Mailbox almost full', 'Your mailbox is {percent}% full',
        "Hello {name},\n\nyour mailbox {email} uses {used} of {quota} ({percent}%).\n\nWhen it is full, new mail is refused and senders get it back. Please delete mail you no longer need (and empty the Trash and Junk folders), or ask your administrator for more space.\n\n{brand}\n",
        ['name', 'email', 'percent', 'used', 'quota', 'brand', 'host']],
    'quarantine' => ['Mail held as spam (daily)', '{count} message(s) held as spam',
        "The mail server refused these messages as spam and kept a copy for {days} days:\n\n{list}\n\nIf one of them is mail you expected, open {brand} (https://{host}/app-next/), then Settings > Quarantine, and choose Deliver to inbox. Otherwise there is nothing to do: they are removed automatically.\n",
        ['count', 'days', 'list', 'brand', 'host']],
    'dlp_held' => ["Message held for approval", "Your message is waiting for approval",
        "Your message \"{subject}\" to {rcpts} matched the mail policy \"{rule}\", so it is waiting for an administrator to approve it before it is sent.\n\nYou will get another note when it is sent or refused. Nothing else is needed from you.\n\n{brand}\n",
        ['subject', 'rcpts', 'rule', 'brand', 'host']],
    'dlp_released' => ["Held message approved", "Your message was approved and sent",
        "Your message \"{subject}\" to {rcpts} was approved by an administrator and has been sent.\n\n{brand}\n",
        ['subject', 'rcpts', 'rule', 'brand', 'host']],
    'dlp_rejected' => ["Held message refused", "Your message was not sent",
        "Your message \"{subject}\" to {rcpts} was held by the mail policy \"{rule}\" and has not been sent. {reason}\n\nIf it has to go out, talk to your administrator.\n\n{brand}\n",
        ['subject', 'rcpts', 'rule', 'reason', 'brand', 'host']],
];
const LOGO_MAX = 150 * 1024;

function br_get(): array {
    try { return ep_db()->query('SELECT k, v FROM branding')->fetchAll(PDO::FETCH_KEY_PAIR); }
    catch (PDOException $e) { return []; }
}
function br_set(string $k, string $v): void {
    if ($v === '') ep_db()->prepare('DELETE FROM branding WHERE k = ?')->execute([$k]);
    else ep_db()->prepare('REPLACE INTO branding (k, v) VALUES (?, ?)')->execute([$k, $v]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = (string)($_POST['action'] ?? '');
    $p = fn($k) => trim((string)($_POST[$k] ?? ''));
    try {
        if ($act === 'brand') {
            $color = strtolower($p('color'));
            $support = $p('support_email');
            if ($support !== '' && !filter_var($support, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('The support address is not a valid email address.');
            if ($color !== '' && !preg_match('/^#[0-9a-f]{6}$/', $color)) throw new RuntimeException('Pick a colour.');
            br_set('app_name', mb_substr($p('app_name'), 0, 60));
            br_set('org_name', mb_substr($p('org_name'), 0, 60));
            br_set('support_email', $support);
            $docs = $p('docs_url');
            if ($docs !== '' && !preg_match('#^https://[^\s"<>]+$#', $docs)) throw new RuntimeException('The documentation link must start with https://.');
            br_set('docs_url', mb_substr($docs, 0, 300));
            br_set('color', $color === '#0054a6' ? '' : $color);
            $f = $_FILES['logo'] ?? null;
            if ($f && ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                if ($f['error'] !== UPLOAD_ERR_OK || $f['size'] > LOGO_MAX) throw new RuntimeException('The logo must be a PNG, JPEG or WebP file under 150 KB.');
                $raw = (string)file_get_contents($f['tmp_name']);
                $info = @getimagesizefromstring($raw);
                $mime = $info['mime'] ?? '';
                if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) throw new RuntimeException('The logo must be a PNG, JPEG or WebP image.');
                br_set('logo', 'data:' . $mime . ';base64,' . base64_encode($raw));
            }
            if (!empty($_POST['logo_remove'])) br_set('logo', '');
            audit('branding', SITE_HOST, ['app' => $p('app_name'), 'org' => $p('org_name'), 'color' => $color, 'docs' => $p('docs_url')], 'ok', 'Branding saved');
            flash('success', 'Saved. This panel uses the colour now; GenCore Mail within a minute.');
        } elseif ($act === 'notices') {
            $from = strtolower($p('system_from'));
            if ($from !== '' && !filter_var($from, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('The sender is not a valid email address.');
            $levels = array_values(array_unique(array_filter(array_map('intval', preg_split('/[\s,;]+/', $p('quota_levels'))), fn($x) => $x >= 1 && $x <= 100)));
            sort($levels);
            if (!$levels) throw new RuntimeException('Give at least one warning level between 1 and 100, for example 80, 90, 95.');
            br_set('system_from', $from);
            ep_setting_set('quota_notify', !empty($_POST['quota_notify']) ? '1' : '0');
            ep_setting_set('quota_levels', implode(',', $levels));
            ep_setting_set('quarantine_digest', !empty($_POST['quarantine_digest']) ? '1' : '0');
            audit('notices', SITE_HOST, ['from' => $from, 'quota' => !empty($_POST['quota_notify']), 'levels' => $levels], 'ok', 'Notice settings saved');
            flash('success', 'Saved.');
        } elseif ($act === 'template' && isset(NOTICE_TEMPLATES[$_POST['tpl'] ?? ''])) {
            $t = (string)$_POST['tpl'];
            [, $dsub, $dbody] = NOTICE_TEMPLATES[$t];
            $sub = mb_substr($p('subject'), 0, 200);
            $body = str_replace("\r\n", "\n", (string)($_POST['body'] ?? ''));
            if (!empty($_POST['reset'])) { $sub = ''; $body = ''; }
            if (mb_strlen($body) > 8000) throw new RuntimeException('The text is too long (8000 characters at most).');
            ep_setting_set("tpl_{$t}_subject", $sub === $dsub ? '' : $sub);
            ep_setting_set("tpl_{$t}_body", trim($body) === trim($dbody) ? '' : $body);
            audit('notice-template', $t, '', 'ok', !empty($_POST['reset']) ? 'Template reset' : 'Template saved');
            flash('success', !empty($_POST['reset']) ? 'Back to the standard text.' : 'Saved.');
        }
    } catch (RuntimeException $e) {
        flash('danger', $e->getMessage());
    } catch (PDOException $e) {
        flash('danger', 'The branding table is missing: run the database migrations.');
    }
    header('Location: branding.php' . ($act === 'template' ? '#tpl-' . rawurlencode((string)($_POST['tpl'] ?? '')) : '')); exit;
}

$b = br_get();
$color = $b['color'] ?? '#0054a6';
layout_start('Branding & notices', 'branding', ['crumbs' => [['Administration', null]],
    'sub' => 'Your name, logo and colour in GenCore Mail, and the notices users get from the server.']);
?>
<div class="grid g-2e">
  <form class="card" method="post" enctype="multipart/form-data"><?= csrf_field() ?><input type="hidden" name="action" value="brand">
    <h3>Brand</h3>
    <div class="grid g-2e">
      <div class="field"><label for="an">App name</label><input id="an" name="app_name" maxlength="60" value="<?= h($b['app_name'] ?? '') ?>" placeholder="<?= h((trim((string)($b['org_name'] ?? '')) ?: SITE_DOMAIN) . ' Mail') ?>"></div>
      <div class="field"><label for="on">Organisation</label><input id="on" name="org_name" maxlength="60" value="<?= h($b['org_name'] ?? '') ?>" placeholder="<?= h(SITE_DOMAIN) ?>"></div>
    </div>
    <div class="grid g-2e mt-2">
      <div class="field"><label for="se">Help address</label><input id="se" name="support_email" type="email" value="<?= h($b['support_email'] ?? '') ?>" placeholder="postmaster@<?= h(SITE_DOMAIN) ?>"><small class="note">Shown on the sign-in page.</small></div>
      <div class="field"><label for="du">Documentation link</label><input id="du" name="docs_url" type="url" maxlength="300" value="<?= h($b['docs_url'] ?? '') ?>" placeholder="<?= h(GENCORE_DOCS_URL) ?>"><small class="note">Where the panel's Help button goes: your own guide or intranet page. Empty: the GenCore guides.</small></div>
    </div>
    <div class="grid g-2e mt-2">
      <div class="field"><label for="co">Colour</label><input id="co" name="color" type="color" value="<?= h($color) ?>" style="height:38px;width:90px;padding:2px"><small class="note">Buttons and links.</small></div>
    </div>
    <div class="field mt-2"><label for="lg">Logo</label>
      <div style="display:flex;gap:12px;align-items:center">
        <img src="<?= h(($b['logo'] ?? '') ?: '/app-next/logo.svg') ?>" alt="Current logo" width="48" height="48" style="object-fit:contain;border:1px solid var(--tblr-border-color);border-radius:8px;padding:4px">
        <input id="lg" name="logo" type="file" accept="image/png,image/jpeg,image/webp">
      </div>
      <small class="note">Square PNG, JPEG or WebP, under 150 KB. Shown on the sign-in page and in the top bar.</small>
      <?php if (!empty($b['logo'])): ?><label class="small mt-1"><input type="checkbox" name="logo_remove" value="1"> Use the standard logo again</label><?php endif; ?>
    </div>
    <div class="field mt-2"><label>Preview</label>
      <div class="brand-preview" id="bp"><span class="bp-btn" id="bp-btn">Send</span><span class="bp-link" id="bp-link">Open message</span><span class="small" id="bp-note"></span></div>
      <small class="note">The colour is used in GenCore Mail and in this panel. White text on it should be easy to read.</small></div>
    <div class="actions"><button class="btn p" type="submit">Save</button></div>
  </form>
  <script>
  (function () {   // live preview + WCAG contrast of white text on the colour (S-09)
    var c = document.getElementById('co'), btn = document.getElementById('bp-btn'), link = document.getElementById('bp-link'), note = document.getElementById('bp-note');
    function lum(hex) { return [1, 3, 5].map(function (i) { var v = parseInt(hex.substr(i, 2), 16) / 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); })
      .reduce(function (a, v, i) { return a + v * [0.2126, 0.7152, 0.0722][i]; }, 0); }
    function show() {
      var v = c.value, ratio = 1.05 / (lum(v) + 0.05);
      btn.style.background = v; link.style.color = v;
      note.textContent = 'Contrast ' + ratio.toFixed(1) + ':1 ' + (ratio >= 4.5 ? '✓ easy to read' : ratio >= 3 ? '· fine for large text only' : '· too light: white text will be hard to read');
      note.style.color = ratio >= 4.5 ? 'var(--tblr-success)' : ratio >= 3 ? 'var(--tblr-warning)' : 'var(--tblr-danger)';
    }
    c.addEventListener('input', show); show();
  })();
  </script>

  <form class="card" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="notices">
    <h3>Notices</h3>
    <div class="field"><label for="sf">Sender of notices</label><input id="sf" name="system_from" type="email" value="<?= h($b['system_from'] ?? '') ?>" placeholder="postmaster@<?= h(SITE_DOMAIN) ?>">
      <small class="note">Notices are put straight into the inbox: they are never held as spam and never bounce.</small></div>
    <label class="small mt-2"><input type="checkbox" name="quota_notify" value="1" <?= ep_setting('quota_notify', '1') !== '0' ? 'checked' : '' ?>> Tell users when their mailbox is filling up</label>
    <div class="field mt-1"><label for="ql">At (percent full)</label><input id="ql" name="quota_levels" value="<?= h(str_replace(',', ', ', ep_setting('quota_levels', '80,90,95'))) ?>" style="max-width:200px">
      <small class="note">Each level once. At the last one the admins get an alert too.</small></div>
    <label class="small mt-2"><input type="checkbox" name="quarantine_digest" value="1" <?= ep_setting('quarantine_digest', '1') !== '0' ? 'checked' : '' ?>> Daily note at 07:00 listing mail held as spam</label>
    <div class="actions"><button class="btn p" type="submit">Save</button></div>
  </form>
</div>

<?php foreach (NOTICE_TEMPLATES as $t => [$title, $dsub, $dbody, $vars]):
    $sub = ep_setting("tpl_{$t}_subject"); $body = ep_setting("tpl_{$t}_body"); $custom = $sub !== '' || $body !== ''; ?>
<form class="card mt-3" method="post" id="tpl-<?= h($t) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="template"><input type="hidden" name="tpl" value="<?= h($t) ?>">
  <h3><?= h($title) ?><span class="grow"></span><?= $custom ? pill('your text', 'ok') : pill('standard text', 'n') ?></h3>
  <div class="field"><label for="s-<?= h($t) ?>">Subject</label><input id="s-<?= h($t) ?>" name="subject" maxlength="200" value="<?= h($sub !== '' ? $sub : $dsub) ?>"></div>
  <div class="field mt-2"><label for="b-<?= h($t) ?>">Text</label><textarea id="b-<?= h($t) ?>" name="body" rows="9" class="mono" style="font-size:13px"><?= h($body !== '' ? $body : $dbody) ?></textarea>
    <small class="note">Filled in for each user: <?= implode(' ', array_map(fn($v) => '<span class="mono">{' . h($v) . '}</span>', $vars)) ?></small></div>
  <div class="actions"><button class="btn p" type="submit">Save</button><?php if ($custom): ?><button class="btn" type="submit" name="reset" value="1">Back to the standard text</button><?php endif; ?></div>
</form>
<?php endforeach; ?>
<?php layout_end(); ?>
