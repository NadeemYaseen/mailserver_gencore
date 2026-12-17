<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * GenCore Admin shell on Tabler 1.7 (MIT, vendored in vendor/tabler; no external requests).
 * Same function names as before (layout_start / layout_end) so every page renders inside it.
 * layout_start($title, $active, ['crumbs' => [[label, url|null], ...], 'actions' => html, 'sub' => text, 'h1' => false, 'heading' => text])
 */
require_once __DIR__ . '/lib2.php';

const P2_SECURITY_TABS = [
    'seccenter' => ['Overview', 'security-center.php'],
    'fail2ban'  => ['Fail2ban', 'fail2ban.php'],
    'fwaudit'   => ['Forwarding audit', 'fwaudit.php'],
    'lockdowns' => ['Lockdown history', 'audit.php?q=lockdown&days=365'],
];
const P2_ACTIVE_MAP = [   // page keys -> menu entry
    'seccenter' => 'security', 'fail2ban' => 'security', 'fwaudit' => 'security', 'lastlogin' => 'domains', 'access' => 'domains',
    'aliases' => 'lists', 'forwards' => 'aliasesv1', 'security' => 'mysecurity',
];

function p2_icon(string $n, int $size = 18): string {
    $p = [
        'dash' => '<path d="M5 4h4a1 1 0 0 1 1 1v6a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1"/><path d="M5 16h4a1 1 0 0 1 1 1v2a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1v-2a1 1 0 0 1 1-1"/><path d="M15 12h4a1 1 0 0 1 1 1v6a1 1 0 0 1-1 1h-4a1 1 0 0 1-1-1v-6a1 1 0 0 1 1-1"/><path d="M15 4h4a1 1 0 0 1 1 1v2a1 1 0 0 1-1 1h-4a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1"/>',
        'help' => '<path d="M3 12a9 9 0 1 0 18 0a9 9 0 0 0-18 0"/><path d="M12 17v.01"/><path d="M12 13.5a1.5 1.5 0 0 1 1-1.5a2.6 2.6 0 1 0-3-4"/>',
        'globe' => '<path d="M3 12a9 9 0 1 0 18 0a9 9 0 0 0-18 0"/><path d="M3.6 9h16.8M3.6 15h16.8"/><path d="M11.5 3a17 17 0 0 0 0 18M12.5 3a17 17 0 0 1 0 18"/>',
        'list' => '<path d="M9 6h11M9 12h11M9 18h11M5 6v.01M5 12v.01M5 18v.01"/>',
        'search' => '<path d="M10 10m-7 0a7 7 0 1 0 14 0a7 7 0 1 0-14 0"/><path d="M21 21l-6-6"/>',
        'queue' => '<path d="M4 6h16M4 12h16M4 18h12"/>',
        'shield' => '<path d="M12 3a12 12 0 0 0 8.5 3a12 12 0 0 1-8.5 15a12 12 0 0 1-8.5-15a12 12 0 0 0 8.5-3"/>',
        'bell' => '<path d="M10 5a2 2 0 1 1 4 0a7 7 0 0 1 4 6v3a4 4 0 0 0 2 3H4a4 4 0 0 0 2-3v-3a7 7 0 0 1 4-6"/><path d="M9 17v1a3 3 0 0 0 6 0v-1"/>',
        'doc' => '<path d="M14 3v4a1 1 0 0 0 1 1h4"/><path d="M17 21H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h7l5 5v11a2 2 0 0 1-2 2"/><path d="M9 9h1M9 13h6M9 17h6"/>',
        'gauge' => '<path d="M12 12m-9 0a9 9 0 1 0 18 0a9 9 0 1 0-18 0"/><path d="M12 12m-1 0a1 1 0 1 0 2 0a1 1 0 1 0-2 0"/><path d="M13.41 10.59L16 8M7 12a5 5 0 0 1 5-5"/>',
        'users' => '<path d="M9 7m-4 0a4 4 0 1 0 8 0a4 4 0 1 0-8 0"/><path d="M3 21v-2a4 4 0 0 1 4-4h4a4 4 0 0 1 4 4v2"/><path d="M16 3.13a4 4 0 0 1 0 7.75M21 21v-2a4 4 0 0 0-3-3.85"/>',
        'arrow' => '<path d="M5 12h14M13 18l6-6M13 6l6 6"/>',
        'cog' => '<path d="M10.33 4.32c.43-1.76 2.93-1.76 3.35 0a1.72 1.72 0 0 0 2.57 1.06c1.54-.94 3.31.83 2.37 2.37a1.72 1.72 0 0 0 1.07 2.57c1.75.43 1.75 2.93 0 3.35a1.72 1.72 0 0 0-1.07 2.57c.94 1.54-.83 3.31-2.37 2.37a1.72 1.72 0 0 0-2.57 1.07c-.43 1.75-2.93 1.75-3.35 0a1.72 1.72 0 0 0-2.57-1.07c-1.54.94-3.31-.83-2.37-2.37a1.72 1.72 0 0 0-1.06-2.57c-1.76-.43-1.76-2.93 0-3.35a1.72 1.72 0 0 0 1.06-2.57c-.94-1.54.83-3.31 2.37-2.37c1 .61 2.3.07 2.57-1.06"/><path d="M9 12a3 3 0 1 0 6 0a3 3 0 0 0-6 0"/>',
        'archive' => '<path d="M3 6a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v1a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1z"/><path d="M5 8v10a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8"/><path d="M10 12h4"/>',
        'check' => '<path d="M9 11l3 3l8-8"/><path d="M20 12v6a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h9"/>',
        'calendar' => '<path d="M4 7a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V7"/><path d="M16 3v4M8 3v4M4 11h16"/><path d="M8 15h2v2H8z"/>',
        'lock' => '<path d="M5 13a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2v6a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2v-6"/><path d="M11 16a1 1 0 1 0 2 0a1 1 0 0 0-2 0"/><path d="M8 11V7a4 4 0 1 1 8 0v4"/>',
        'sun' => '<path d="M12 12m-4 0a4 4 0 1 0 8 0a4 4 0 1 0-8 0"/><path d="M3 12h1m8-9v1m8 8h1m-9 8v1M5.6 5.6l.7.7m12.1-.7l-.7.7m0 11.4l.7.7m-12.1-.7l-.7.7"/>',
        'moon' => '<path d="M12 3c.132 0 .263 0 .393 0a7.5 7.5 0 0 0 7.92 12.446A9 9 0 1 1 12 2.992z"/>',
        'chart' => '<path d="M3 3v18h18"/><path d="M7 15l4-4l3 3l6-6"/><path d="M20 8v-3h-3"/>',
        'mail' => '<path d="M3 7a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7z"/><path d="M3 7l9 6l9-6"/>',
    ][$n] ?? '';
    return '<svg xmlns="http://www.w3.org/2000/svg" class="icon" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
}

/** Interactive chart card (ApexCharts, data from api.php?a=series). $c = flow | failed | mbox. */
function p2_chart(string $c, string $title, array $opt = []): string {
    $GLOBALS['P2_CHARTS'] = true;
    $ranges = $opt['ranges'] ?? ['24h' => '24 h', '7d' => '7 days', '30d' => '30 days', '90d' => '90 days'];
    $seg = '';
    foreach ($ranges as $k => $l) $seg .= '<button type="button" data-range="' . h($k) . '">' . h($l) . '</button>';
    return '<div class="card chart-card" data-chart="' . h($c) . '"' . (isset($opt['u']) ? ' data-u="' . h($opt['u']) . '"' : '') . (isset($opt['d']) ? ' data-d="' . h($opt['d']) . '"' : '') . ' data-default="' . h($opt['default'] ?? '24h') . '">'
         . '<h3>' . h($title) . '<span class="grow"></span>' . ($opt['link'] ?? '') . '<span class="seg seg-sm" role="group" aria-label="Time range">' . $seg . '</span></h3>'
         . '<div class="chart-totals"></div><div class="chart-box" style="min-height:' . (int)($opt['height'] ?? 260) . 'px"><div class="chart-wait">Loading chart…</div></div></div>';
}

function p2_head(string $title): void { ?>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<base href="/admin/">
<title><?= h($title) ?> · <?= h(brand_admin()) ?></title>
<script>(function(){var t=null;try{t=localStorage.getItem('ep-theme');}catch(e){}if(!t)t=matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light';document.documentElement.setAttribute('data-bs-theme',t);})();</script>
<link rel="stylesheet" href="vendor/tabler/css/tabler.min.css?v=1.7.4">
<link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
<?php if (($bc = p2_brand_color()) !== ''): [$r, $g, $b] = sscanf($bc, '#%02x%02x%02x'); ?>
<style>:root,[data-bs-theme]{--tblr-primary:<?= $bc ?>;--tblr-primary-rgb:<?= "$r,$g,$b" ?>}[data-bs-theme=dark]{--accent-text:color-mix(in srgb,<?= $bc ?> 60%,#fff)}</style>
<?php endif;
}

/** The brand colour from Administration -> Branding (S-09), or '' for the standard blue. Read once per request. */
/** Documentation link for the Help button (G-03): Branding -> Documentation link, else the project's guides. */
const GENCORE_DOCS_URL = 'https://github.com/NadeemYaseen/mailserver_gencore/blob/main/docs/guide/index.md';
function p2_docs_url(): string {
    try { $u = (string)(ep_db()->query("SELECT v FROM branding WHERE k = 'docs_url'")->fetchColumn() ?: ''); }
    catch (Throwable $e) { $u = ''; }
    return preg_match('#^https://[^\s"<>]+$#', $u) ? $u : GENCORE_DOCS_URL;
}
function p2_brand_color(): string {
    static $c = null;
    if ($c === null) {
        try { $c = (string)(ep_db()->query("SELECT v FROM branding WHERE k = 'color'")->fetchColumn() ?: ''); }
        catch (Throwable $e) { $c = ''; }
        if (!preg_match('/^#[0-9a-f]{6}$/', $c)) $c = '';
    }
    return $c;
}

function layout_start(string $title, string $active_page = '', array $opt = []): void {
    $active = P2_ACTIVE_MAP[$active_page] ?? $active_page;
    $user   = current_user();
    $flash  = get_flash();
    $GA     = is_global_admin();
    $doms   = array_values(array_filter(domains_all(), fn($x) => can_domain($x['domain'])));
    $health = metric('health');
    $svc    = $health['v']['services'] ?? [];
    $down   = array_keys(array_filter($svc, fn($s) => $s !== 'active'));
    $stale  = !$health || time() - $health['ts'] > 600;
    $queue  = (int)($health['v']['queue']['count'] ?? 0);
    $hi = 0;
    try { $hi = (int)ep_db()->query("SELECT COUNT(*) FROM events WHERE severity = 'high' AND ts > UNIX_TIMESTAMP() - 86400")->fetchColumn(); } catch (Throwable $e) {}
    $cur_domain = $GLOBALS['P2_DOMAIN'] ?? '';
    $nav = function (string $key, string $href, string $icon, string $label, string $count = '', string $cls = 'bg-secondary-lt') use ($active, $cur_domain) {
        $on = $active === $key || ($cur_domain !== '' && $key === 'domain:' . $cur_domain);
        return '<li class="nav-item' . ($on ? ' active' : '') . '"><a class="nav-link" href="' . h($href) . '"' . ($on ? ' aria-current="page"' : '') . '>'
             . '<span class="nav-link-icon d-md-none d-lg-inline-block">' . p2_icon($icon) . '</span><span class="nav-link-title">' . h($label) . '</span>'
             . ($count !== '' ? '<span class="badge badge-sm ' . $cls . ' ms-auto">' . h($count) . '</span>' : '') . '</a></li>';
    };
    $group = fn(string $label) => '<li class="nav-item nav-group"><span class="nav-group-title">' . h($label) . '</span></li>';
    $crumbs = $opt['crumbs'] ?? [];
?><!doctype html>
<html lang="en">
<head><?php p2_head($title); ?></head>
<?php $pwp = pw_policy(); ?><body class="p2" data-pwlen="<?= $pwp['pw_min_length'] ?>" data-pwsym="<?= $pwp['pw_kinds'] >= 4 ? 1 : 0 ?>">
<div class="page">
  <aside class="navbar navbar-vertical navbar-expand-lg" data-bs-theme="dark">
    <div class="container-fluid">
      <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#sidebar-menu" aria-controls="sidebar-menu" aria-expanded="false" aria-label="Toggle navigation"><span class="navbar-toggler-icon"></span></button>
      <div class="navbar-brand navbar-brand-autodark">
        <a href="dashboard.php" class="brand-link"><span class="brand-mark"><?= p2_icon('mail', 20) ?></span><span><b><?= h(brand_admin()) ?></b><small><?= h(SITE_HOST) ?></small></span></a>
      </div>
      <div class="collapse navbar-collapse" id="sidebar-menu">
        <ul class="navbar-nav pt-lg-2">
          <?php if ($GA): ?><?= $group('Overview') ?>
          <?= $nav('dashboard', 'dashboard.php', 'dash', 'Dashboard') ?><?php endif; ?>
          <?= $group($GA ? 'Domains' : 'Your domains') ?>
          <?php foreach ($doms as $d): ?><?= $nav('domain:' . $d['domain'], 'domain.php?d=' . urlencode($d['domain']), 'globe', $d['domain'], (string)$d['active_n']) ?><?php endforeach; ?>
          <?php if ($GA): ?><?= $nav('domains', 'domains.php', 'list', 'All domains') ?><?php endif; ?>
          <?= $group('Mail flow') ?>
          <?= $nav('maillog', 'maillog.php', 'search', 'Mail Log') ?>
          <?= $nav('senderlists', 'lists.php', 'shield', 'Allow & block lists') ?>
          <?= $nav('spam', 'spam.php', 'gauge', 'Spam filter') ?>
          <?= $nav('quarantine', 'quarantine.php', 'archive', 'Quarantine') ?>
          <?php if ($GA): ?>
          <?= $nav('queue', 'queue.php', 'queue', 'Queue', $queue ? (string)$queue : '', $queue > 50 ? 'bg-warning text-warning-fg' : 'bg-secondary-lt') ?>
          <?= $group('Security') ?>
          <?= $nav('security', 'security-center.php', 'shield', 'Security Center') ?>
          <?= $nav('dmarc', 'dmarc.php', 'mail', 'DMARC reports') ?>
          <?= $nav('dkim', 'dkim.php', 'lock', 'DKIM keys') ?>
          <?php if ($GA): ?><?= $nav('dlp', 'dlp.php', 'shield', 'Data protection') ?><?php endif; ?>
          <?php if ($GA): ?><?= $nav('archive', 'archive.php', 'archive', 'Mail archive') ?><?php endif; ?>
          <?php if ($GA): ?><?= $nav('directory', 'directory.php', 'users', 'Directory sign-in') ?><?php endif; ?>
          <?php if ($GA): ?><?= $nav('sso', 'sso.php', 'lock', 'Single sign-on') ?><?php endif; ?>
          <?php if ($GA): ?><?= $nav('secure', 'secure.php', 'lock', 'Secure messages') ?><?php endif; ?>
          <?php if ($GA && is_super_admin()): ?><?= $nav('adminaccess', 'admin-access.php', 'shield', 'Admin access') ?><?php endif; ?>
          <?= $nav('alerts', 'alerts.php', 'bell', 'Alerts', $hi ? (string)$hi : '', 'bg-red text-red-fg') ?>
          <?= $group('Administration') ?>
          <?= $nav('audit', 'audit.php', 'doc', 'Audit Log') ?>
          <?php if ($GA): ?><?= $nav('logs', 'logs.php', 'doc', 'Logs') ?><?php endif; ?>
          <?php if ($GA): ?><?= $nav('apikeys', 'apikeys.php', 'lock', 'API & webhooks') ?><?php endif; ?>
          <?= $nav('reports', 'reports.php', 'chart', 'Weekly report') ?>
          <?= $nav('limits', 'limits.php', 'gauge', 'Sending limits') ?>
          <?= $nav('policies', 'policies.php', 'shield', 'Policies') ?>
          <?= $nav('mlists', 'mlists.php', 'mail', 'Mailing lists') ?>
          <?php if (FEATURE_MAILLISTS): ?><?= $nav('lists', 'aliases.php', 'users', 'Groups') ?><?php endif; ?>
          <?= $nav('aliasesv1', 'forwards.php', 'arrow', 'Aliases') ?>
          <?= $nav('shared', 'shared.php', 'users', 'Shared mailboxes') ?>
          <?php if ($GA): ?><?= $nav('resources', 'resources.php', 'calendar', 'Rooms & equipment') ?><?php endif; ?>
          <?php if ($GA): ?><?= $nav('imports', 'imports.php', 'arrow', 'Migrations') ?><?php endif; ?>
          <?= $nav('domainadmin', 'domain-admin.php', 'cog', 'Domain settings') ?>
          <?php if (is_super_admin()): ?><?= $nav('admins', 'admins.php', 'lock', 'Panel admins') ?>
          <?= $nav('backup', 'backup.php', 'archive', 'Backups') ?>
          <?= $nav('branding', 'branding.php', 'mail', 'Branding & notices') ?>
          <?= $nav('setup', 'setup.php?s=dns', 'check', 'Setup checklist') ?><?php endif; ?>
          <?php endif; ?>
        </ul>
        <div class="sidebar-user">
          <span class="avatar avatar-sm bg-primary-lt"><?= h(strtoupper(substr($user, 0, 1))) ?></span>
          <div class="su-text"><div class="su-name"><?= h($user) ?></div><div><a href="security.php">My security</a> · <a href="login.php?logout=1">Sign out</a></div></div>
        </div>
      </div>
    </div>
  </aside>

  <div class="page-wrapper">
    <header class="navbar navbar-expand-md d-print-none topbar">
      <div class="container-xl">
        <div class="search flex-fill" role="search">
          <?= p2_icon('search', 16) ?>
          <input id="gq" type="search" class="form-control" placeholder="Find a page, mailbox, domain, IP or queue ID…" aria-label="Search everything" autocomplete="off">
          <kbd title="or Ctrl+K">/</kbd>
          <div class="results" id="gres" hidden></div>
        </div>
        <div class="navbar-nav flex-row order-md-last ms-3 align-items-center gap-2">
          <?php if ($GA): ?><a class="health" href="dashboard.php" title="<?= $stale ? 'Health data is older than 10 minutes' : ($down ? 'Down: ' . h(implode(', ', $down)) : 'All services running') ?>">
            <span class="status-dot <?= $down ? 'status-red' : ($stale ? 'status-yellow' : 'status-green') ?> status-dot-animated"></span><span class="ht"><?= $down ? count($down) . ' service(s) down' : ($stale ? 'Health data stale' : count($svc) . ' services running') ?></span></a>
          <a class="btn btn-icon btn-ghost-secondary position-relative" href="alerts.php" aria-label="Alerts"><?= p2_icon('bell') ?><?php if ($hi): ?><span class="badge bg-red badge-notification badge-blink"></span><?php endif; ?></a>
          <?php else: ?><span class="note">Domain admin</span><?php endif; ?>
          <a class="btn btn-icon btn-ghost-secondary" href="<?= h(p2_docs_url()) ?>" target="_blank" rel="noopener" aria-label="Help and documentation" title="Help and documentation"><?= p2_icon('help') ?></a>
          <button class="btn btn-icon btn-ghost-secondary" type="button" id="themeBtn" aria-label="Switch light or dark theme"><span class="ti-light"><?= p2_icon('moon') ?></span><span class="ti-dark"><?= p2_icon('sun') ?></span></button>
        </div>
      </div>
    </header>

    <?php if (($opt['h1'] ?? true) !== false): ?>
    <div class="page-header d-print-none">
      <div class="container-xl">
        <div class="row g-2 align-items-center">
          <div class="col">
            <?php if ($crumbs): ?><div class="page-pretitle"><?php foreach ($crumbs as $i => $c): ?><?= $i ? ' › ' : '' ?><?= $c[1] ? '<a href="' . h($c[1]) . '">' . h($c[0]) . '</a>' : h($c[0]) ?><?php endforeach; ?></div><?php endif; ?>
            <h2 class="page-title"><?= h($opt['heading'] ?? $title) ?></h2>
            <?php if (!empty($opt['sub'])): ?><div class="text-secondary mt-1"><?= h($opt['sub']) ?></div><?php endif; ?>
          </div>
          <?php if (!empty($opt['actions'])): ?><div class="col-auto ms-auto d-print-none"><div class="btn-list"><?= $opt['actions'] ?></div></div><?php endif; ?>
        </div>
      </div>
    </div>
    <?php endif; ?>

    <div class="page-body">
      <div class="container-xl">
        <main class="view" id="main">
    <?php if ($active === 'security'): ?>
      <ul class="nav nav-tabs sec-tabs">
        <?php foreach (P2_SECURITY_TABS as $k => $t): $on = $active_page === $k; ?><li class="nav-item"><a class="nav-link<?= $on ? ' active' : '' ?>" href="<?= h($t[1]) ?>"><?= h($t[0]) ?></a></li><?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <?php if ($flash): ?><div class="toast-msg alert alert-<?= h($flash['type'] === 'danger' ? 'danger' : ($flash['type'] === 'warning' ? 'warning' : 'success')) ?>" role="status"><?= h($flash['message']) ?></div><?php endif; ?>
<?php
}

function layout_end(): void {
?>
        </main>
      </div>
    </div>
    <footer class="footer footer-transparent d-print-none">
      <div class="container-xl text-secondary small"><?= h(brand_admin()) ?> · <?= h(SITE_HOST) ?><?php if (is_super_admin()): ?> · Powered by GenCore Mail <?= h(trim((string)@file_get_contents('/opt/www/email-admin/VERSION')) ?: (getenv('GENCORE_VERSION') ?: '')) ?><?php endif; ?></div>
    </footer>
  </div>
</div>
<div class="modal p2-confirm" id="p2c" aria-hidden="true">
  <div class="modal-backdrop" data-close></div>
  <div class="modal-content" role="dialog" aria-modal="true" aria-labelledby="p2c-t">
    <h3 id="p2c-t" class="modal-title mb-2">Please confirm</h3>
    <p id="p2c-m" class="text-secondary"></p>
    <div id="p2c-typewrap" hidden><label for="p2c-type" class="form-label">Type <b id="p2c-word"></b> to confirm</label><input id="p2c-type" class="form-control" type="text" autocomplete="off"></div>
    <div class="d-flex justify-content-end gap-2 mt-3"><button class="btn" type="button" data-close>Cancel</button><button class="btn btn-primary" type="button" id="p2c-ok">Confirm</button></div>
  </div>
</div>
<script src="vendor/tabler/js/tabler.min.js?v=1.7.4" defer></script>
<?php if (!empty($GLOBALS['P2_CHARTS'])): ?><script src="vendor/apexcharts/apexcharts.min.js?v=3.54.1"></script><?php endif; ?>
<script src="app.js?v=<?= filemtime(__DIR__ . '/app.js') ?>"></script>
</body>
</html>
<?php
}
