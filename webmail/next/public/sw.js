// SPDX-License-Identifier: GPL-3.0-or-later
// GenCore Mail service worker: new-mail notifications (web push), app badge, and an offline copy of the app shell.
// Mail data is never cached here: the API is always fetched live.
const SHELL = 'gc-shell-v3';
const BASE = self.registration.scope; // …/app/

self.addEventListener('install', (e) => {
  e.waitUntil(caches.open(SHELL).then((c) => c.addAll([BASE, BASE + 'logo.svg', BASE + 'manifest.webmanifest', BASE + 'icons/icon-192.png'])).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (e) => {
  // Replaces any earlier worker at /app/ (also the previous webmail's): its caches go, and windows still running that
  // app (they had caches not named gc-shell-*) reload into this one.
  e.waitUntil(caches.keys().then(async (keys) => {
    const old = keys.filter((k) => k !== SHELL);
    const foreign = old.some((k) => !k.startsWith('gc-shell'));
    await Promise.all(old.map((k) => caches.delete(k)));
    await self.clients.claim();
    if (foreign) (await self.clients.matchAll({ type: 'window' })).forEach((c) => c.navigate(c.url).catch(() => {}));
  }));
});

// App files: network first, fall back to the cached copy when offline. Hashed assets are cached as they load.
self.addEventListener('fetch', (e) => {
  const url = new URL(e.request.url);
  if (e.request.method !== 'GET' || url.origin !== location.origin || !url.href.startsWith(BASE)) return;
  e.respondWith(
    fetch(e.request).then((r) => {
      if (r.ok && (url.pathname.includes('/assets/') || url.href === BASE || url.pathname.endsWith('.svg') || url.pathname.endsWith('.png'))) {
        const copy = r.clone();
        caches.open(SHELL).then((c) => c.put(e.request.mode === 'navigate' ? BASE : e.request, copy));
      }
      return r;
    }).catch(() => caches.match(e.request.mode === 'navigate' ? BASE : e.request).then((m) => m || Response.error())),
  );
});

self.addEventListener('push', (e) => {
  let d = {};
  try { d = e.data ? e.data.json() : {}; } catch (_) { /* not JSON */ }
  const title = d.title || 'New mail';
  const show = async () => {
    if ('setAppBadge' in navigator && typeof d.badge === 'number') {
      try { d.badge ? await navigator.setAppBadge(d.badge) : await navigator.clearAppBadge(); } catch (_) { /* not allowed */ }
    }
    // the app is open and visible: it shows new mail itself
    const wins = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    if (wins.some((w) => w.visibilityState === 'visible' && w.url.startsWith(BASE))) return;
    await self.registration.showNotification(title, {
      body: d.body || '', tag: d.tag || 'gc-mail', renotify: true, icon: BASE + 'icons/icon-192.png', badge: BASE + 'icons/badge-96.png',
      data: { acct: d.acct || '', folder: d.folder || 'INBOX' },
    });
  };
  e.waitUntil(show());
});

self.addEventListener('notificationclick', (e) => {
  e.notification.close();
  const { acct, folder } = e.notification.data || {};
  const target = BASE + (acct ? '#/mail/' + encodeURIComponent(acct) + '/' + String(folder || 'INBOX').split('/').map(encodeURIComponent).join('/') : '');
  e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((wins) => {
    const w = wins.find((x) => x.url.startsWith(BASE));
    if (w) { w.navigate(target).catch(() => {}); return w.focus(); }
    return self.clients.openWindow(target);
  }));
});
