// SPDX-License-Identifier: GPL-3.0-or-later
// Apply the saved theme before first paint (no flash). "system" (default) follows the OS. A file, not inline: the CSP allows 'self' scripts only.
(function () {
  try {
    var t = localStorage.getItem('gc-theme') || 'system';
    if (t === 'system') t = matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
    document.documentElement.dataset.theme = t;
  } catch (e) { /* storage blocked */ }
})();
