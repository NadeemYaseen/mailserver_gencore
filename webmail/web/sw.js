// Service worker: makes the mail app installable on phones and opens the app shell when the network is briefly gone.
// Mail itself (/app/api/) is never cached here: it always comes from the server.
const CACHE = 'zmail-shell-v2';
const SHELL = ['/app/', '/app/z.png', '/app/manifest.json'];

self.addEventListener('install', (e) => {
  e.waitUntil(caches.open(CACHE).then((c) => c.addAll(SHELL)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (e) => {
  e.waitUntil(caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k))))
    .then(() => self.clients.claim()));
});

self.addEventListener('fetch', (e) => {
  const req = e.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  if (url.origin !== self.location.origin || !url.pathname.startsWith('/app/') || url.pathname.startsWith('/app/api/')) return;
  if (req.mode === 'navigate') {   // the page: network first, the saved copy only when offline
    e.respondWith(fetch(req).then((res) => {
      const copy = res.clone();
      if (res.ok) caches.open(CACHE).then((c) => c.put('/app/', copy));
      return res;
    }).catch(() => caches.match('/app/')));
    return;
  }
  if (url.pathname.startsWith('/app/assets/')) {   // file names change with every build, so a saved copy is always right
    e.respondWith(caches.match(req).then((hit) => hit || fetch(req).then((res) => {
      if (res.ok) { const copy = res.clone(); caches.open(CACHE).then((c) => c.put(req, copy)); }
      return res;
    })));
  }
});

// ── push notifications for new mail ──
const IOS = /iPhone|iPad|iPod/.test(self.navigator.userAgent);
self.addEventListener('push', (e) => {
  let d = {};
  try { d = e.data ? e.data.json() : {}; } catch (err) { d = {}; }
  e.waitUntil((async () => {
    if (self.navigator.setAppBadge && typeof d.badge === 'number') {
      try { if (d.badge > 0) await self.navigator.setAppBadge(d.badge); else await self.navigator.clearAppBadge(); } catch (err) { /* ignore */ }
    }
    const wins = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    // App open and in front: it already shows and sounds new mail itself (iPhone needs every push shown, so not there)
    if (!IOS && wins.some((w) => w.visibilityState === 'visible' && w.focused)) return;
    await self.registration.showNotification(d.title || 'New mail', {
      body: d.body || '', tag: d.tag || 'zmail', renotify: true, icon: '/app/icons/icon-192.png', badge: '/app/icons/badge-96.png',
      data: { acct: d.acct || '', folder: d.folder || 'INBOX' },
    });
  })());
});

self.addEventListener('notificationclick', (e) => {
  e.notification.close();
  const d = e.notification.data || {};
  e.waitUntil((async () => {
    const wins = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    const win = wins.find((w) => new URL(w.url).pathname.startsWith('/app/'));
    if (win) {
      await win.focus();
      win.postMessage({ type: 'zm-open', acct: d.acct, folder: d.folder });
    } else {
      await self.clients.openWindow('/app/?open=' + encodeURIComponent((d.acct || '') + '|' + (d.folder || 'INBOX')));
    }
  })());
});
