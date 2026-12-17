// SPDX-License-Identifier: GPL-3.0-or-later
// Help and privacy pages: fill in this server's own names (admin panel -> Branding, else the mail domain) and host.
(function () {
  function fill(sel, fn) { var els = document.querySelectorAll(sel); for (var i = 0; i < els.length; i++) fn(els[i]); }
  fill('[data-brand="host"]', function (e) { e.textContent = location.hostname; });
  fetch('/app/api/brand', { credentials: 'same-origin' }).then(function (r) { return r.ok ? r.json() : null; }).then(function (b) {
    if (!b) return;
    if (b.app) { fill('[data-brand="app"]', function (e) { e.textContent = b.app; }); document.title = document.title.replace(/^Mail/, b.app); }
    if (b.org) fill('[data-brand="org"]', function (e) { e.textContent = b.org; });
    if (b.support) fill('[data-brand="support"]', function (e) { e.textContent = b.support; e.href = 'mailto:' + b.support; });
  }).catch(function () {});
})();
