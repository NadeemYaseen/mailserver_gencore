// SPDX-License-Identifier: GPL-3.0-or-later
// App-wide state: who is signed in, their settings, the route, toasts. Plain Preact context + hooks.
import { createContext } from 'preact';
import { useCallback, useContext, useEffect, useRef, useState } from 'preact/hooks';
import { api, type Me, type Settings } from './api';

// ── route (hash based: #/mail/<acct>/<folder>, #/calendar, #/people, #/settings/<section>) ──
export interface Route { view: 'mail' | 'calendar' | 'people' | 'settings' | 'help'; acct?: string; folder?: string; section?: string; q?: string }

export function parseHash(h = location.hash): Route {
  const [path, query] = h.replace(/^#\/?/, '').split('?');
  const parts = path.split('/').map((p) => decodeURIComponent(p));
  const q = new URLSearchParams(query || '').get('q') || undefined;
  switch (parts[0]) {
    case 'calendar': return { view: 'calendar' };
    case 'people': return { view: 'people' };
    case 'settings': return { view: 'settings', section: parts[1] || 'accounts' };
    case 'help': return { view: 'help', section: parts[1] || undefined };
    default: return { view: 'mail', acct: parts[1] || undefined, folder: parts.slice(2).join('/') || undefined, q };
  }
}

export function href(r: Route): string {
  if (r.view !== 'mail') return '#/' + r.view + (r.section ? '/' + r.section : '');
  let h = '#/mail';
  if (r.acct) h += '/' + encodeURIComponent(r.acct) + (r.folder ? '/' + r.folder.split('/').map(encodeURIComponent).join('/') : '');
  if (r.q) h += '?q=' + encodeURIComponent(r.q);
  return h;
}

// One hashchange listener for every useRoute(). Moving to another app or folder runs as a view transition (S-09):
// the old view fades out and the new one in, where the browser supports it and motion is not reduced.
const routeSubs = new Set<(r: Route) => void>();
let lastRoute = parseHash();
addEventListener('hashchange', () => {
  const r = parseHash(), prev = lastRoute;
  lastRoute = r;
  const update = () => routeSubs.forEach((f) => f(r));
  const doc = document as Document & { startViewTransition?: (cb: () => Promise<void> | void) => unknown };
  const big = r.view !== prev.view || r.folder !== prev.folder || r.acct !== prev.acct;
  if (big && doc.startViewTransition && !matchMedia('(prefers-reduced-motion: reduce)').matches) {
    // Preact renders after a microtask: the transition waits until the new view is in the DOM
    doc.startViewTransition(() => { update(); return new Promise<void>((res) => setTimeout(res, 0)); });
  } else update();
});

export function useRoute(): Route {
  const [r, setR] = useState(parseHash);
  useEffect(() => {
    routeSubs.add(setR);
    setR(parseHash());
    return () => { routeSubs.delete(setR); };
  }, []);
  return r;
}

// ── theme ──
export type Theme = 'system' | 'light' | 'dark';
const media = matchMedia('(prefers-color-scheme: dark)');

export function applyTheme(t: Theme) {
  const eff = t === 'system' ? (media.matches ? 'dark' : 'light') : t;
  document.documentElement.dataset.theme = eff;
  try { localStorage.setItem('gc-theme', t); } catch { /* private mode */ }
}

export function themeOf(s: Settings): Theme {
  if (s.theme === 'light' || s.theme === 'dark' || s.theme === 'system') return s.theme;
  return 'system'; // new default: follow the OS (the old app's "dark" flag is not carried over)
}

// ── toasts ──
export interface Toast { id: number; text: string; action?: { label: string; run: () => void } }

// ── context ──
export interface AppCtx {
  me: Me;
  settings: Settings;
  setSetting: (k: string, v: unknown) => void;
  toast: (text: string, action?: Toast['action']) => void;
  refreshMe: () => Promise<void>;
  signOut: () => Promise<void>;
}

export const Ctx = createContext<AppCtx>(null as unknown as AppCtx);
export const useApp = () => useContext(Ctx);

/** Settings live on the server (PUT /settings, whole object). Changes are applied at once and saved after a short pause. */
export function useSettings(me: Me | null) {
  const [settings, setSettings] = useState<Settings>(me?.settings || {});
  const timer = useRef<number>();
  const latest = useRef(settings);
  useEffect(() => { if (me) { setSettings(me.settings || {}); latest.current = me.settings || {}; } }, [me]);
  const setSetting = useCallback((k: string, v: unknown) => {
    const next = { ...latest.current, [k]: v };
    latest.current = next;
    setSettings(next);
    clearTimeout(timer.current);
    timer.current = window.setTimeout(() => { api.saveSettings(latest.current).catch(() => { /* retried on next change */ }); }, 600);
  }, []);
  return { settings, setSetting };
}

/** Re-render on OS theme change when the user follows the system. */
export function useSystemTheme(theme: Theme) {
  useEffect(() => {
    applyTheme(theme);
    if (theme !== 'system') return;
    const on = () => applyTheme('system');
    media.addEventListener('change', on);
    return () => media.removeEventListener('change', on);
  }, [theme]);
}
