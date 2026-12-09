// SPDX-License-Identifier: GPL-3.0-or-later
// Web push for new-mail notifications: service worker registration and (un)subscribing this device.
import { api, ApiError } from './api';

const SW = import.meta.env.BASE_URL + 'sw.js';

export async function registerSW(): Promise<ServiceWorkerRegistration | null> {
  if (!('serviceWorker' in navigator)) return null;
  try { return await navigator.serviceWorker.register(SW, { scope: import.meta.env.BASE_URL }); } catch { return null; }
}

/** 'on' | 'off' | 'denied' | 'unsupported' | 'unavailable' */
export async function notifyState(): Promise<string> {
  if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) return 'unsupported';
  if (Notification.permission === 'denied') return 'denied';
  const reg = await navigator.serviceWorker.getRegistration(import.meta.env.BASE_URL);
  const sub = await reg?.pushManager.getSubscription();
  return sub ? 'on' : 'off';
}

function keyBytes(b64: string): Uint8Array {
  const s = atob(b64.replace(/-/g, '+').replace(/_/g, '/') + '='.repeat((4 - (b64.length % 4)) % 4));
  return Uint8Array.from(s, (c) => c.charCodeAt(0));
}

export async function setNotifications(on: boolean): Promise<string> {
  const reg = (await navigator.serviceWorker.getRegistration(import.meta.env.BASE_URL)) || (await registerSW());
  if (!reg) return 'unsupported';
  const cur = await reg.pushManager.getSubscription();
  if (!on) {
    if (cur) { await api.pushUnsubscribe(cur.endpoint).catch(() => {}); await cur.unsubscribe(); }
    return 'off';
  }
  if ((await Notification.requestPermission()) !== 'granted') return 'denied';
  let key: string;
  try { key = (await api.pushKey()).key; } catch (e) { if (e instanceof ApiError && e.status === 503) return 'unavailable'; throw e; }
  const sub = cur || (await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyBytes(key) as BufferSource }));
  await api.pushSubscribe(sub.toJSON());
  return 'on';
}
