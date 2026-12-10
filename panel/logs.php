<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Log viewer (roadmap S-06): the newest lines of each service's log, with a text filter. The files are read by
 * gencore-logs through the controller (root), from a fixed list. Global admins only.
 */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/controller-lib.php';
require_auth();
require_global();

$list = controller_json('logs', ['list']);
$logs = !empty($list['ok']) ? $list['logs'] : [];
$keys = array_column($logs, 'key');
$key = in_array($_GET['log'] ?? '', $keys, true) ? $_GET['log'] : ($keys[0] ?? '');
$n = in_array((int)($_GET['n'] ?? 200), [100, 200, 500, 1000, 2000], true) ? (int)($_GET['n'] ?? 200) : 200;
$f = mb_substr(trim((string)($_GET['f'] ?? '')), 0, 200);
$res = $key !== '' ? controller_json('logs', array_merge(['tail', $key, (string)$n], $f !== '' ? [$f] : [])) : null;
if ($key !== '') audit('logs-view', $key, ['lines' => $n, 'filter' => $f], 'ok', 'Log viewed');

/** colour for a line, by the words in it */
function lv_class(string $l): string {
    if (preg_match('/\b(fatal|panic|error|critical|failed|failure|reject|refused|denied|bounced|ban)\b/i', $l)) return 'b';
    if (preg_match('/\b(warn|warning|deferred|timeout|timed out|retry|unban)\b/i', $l)) return 'w';
    return '';
}

layout_start('Logs', 'logs', ['crumbs' => [['Administration', null]],
    'sub' => 'The newest lines of each service\'s log. For one message, use the Mail Log and its full trace.']);
?>
<?php if (empty($list['ok'])): ?><div class="alert alert-warning">Could not list the logs: <?= h((string)($list['error'] ?? 'the controller did not answer')) ?></div><?php layout_end(); exit; endif; ?>
<form class="card" method="get" style="display:flex;gap:10px;flex-wrap:wrap;align-items:end">
  <div class="field" style="min-width:260px"><label for="lg">Log</label><select id="lg" name="log" onchange="this.form.submit()">
    <?php $g = ''; foreach ($logs as $l): if ($l['group'] !== $g): if ($g !== ''): ?></optgroup><?php endif; $g = $l['group']; ?><optgroup label="<?= h($g) ?>"><?php endif; ?>
    <option value="<?= h($l['key']) ?>" <?= $l['key'] === $key ? 'selected' : '' ?>><?= h($l['label']) ?> (<?= h(fmt_size((int)$l['size'])) ?>)</option>
    <?php endforeach; if ($g !== ''): ?></optgroup><?php endif; ?></select></div>
  <div class="field"><label for="ln">Lines</label><select id="ln" name="n"><?php foreach ([100, 200, 500, 1000, 2000] as $x): ?><option <?= $x === $n ? 'selected' : '' ?>><?= $x ?></option><?php endforeach; ?></select></div>
  <div class="field" style="flex:1;min-width:200px"><label for="lf">Only lines containing</label><input id="lf" name="f" value="<?= h($f) ?>" placeholder="an address, an IP, a queue ID, error…"></div>
  <button class="btn p" type="submit">Show</button>
  <a class="btn" href="logs.php?<?= h(http_build_query(['log' => $key, 'n' => $n, 'f' => $f])) ?>">Refresh</a>
</form>
<?php if ($res !== null): ?>
<div class="card mt-3">
  <?php if (empty($res['ok'])): ?><div class="alert alert-warning small"><?= h((string)($res['error'] ?? 'Could not read the log.')) ?></div>
  <?php else: ?>
  <h3><?= h(($logs[array_search($key, $keys, true)]['label'] ?? $key)) ?><span class="grow"></span><span class="note"><?= count($res['lines']) ?> lines · last written <?= h(ago2((int)$res['mtime'])) ?><?= $f !== '' && empty($res['scanned_all']) ? ' · filter searched the newest 32 MB' : '' ?></span></h3>
  <?php if (!$res['lines']): ?><p class="small muted"><?= $f !== '' ? 'No line contains that text.' : 'The log is empty.' ?></p>
  <?php else: ?><div class="logview" style="max-height:70vh;overflow:auto;border:1px solid var(--tblr-border-color);border-radius:8px;padding:8px 10px;font-family:ui-monospace,Consolas,monospace;font-size:12px;line-height:1.5"><?php foreach (array_reverse($res['lines']) as $l): $c = lv_class($l); ?><div style="white-space:pre-wrap;word-break:break-all;<?= $c === 'b' ? 'color:var(--tblr-danger)' : ($c === 'w' ? 'color:var(--tblr-warning)' : '') ?>"><?= h($l) ?></div><?php endforeach; ?></div>
  <p class="note mt-2">Newest first.</p><?php endif; ?>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php layout_end(); ?>
