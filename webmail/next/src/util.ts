// SPDX-License-Identifier: GPL-3.0-or-later
import type { Addr } from './api';
import { locale, t } from './i18n';

export function cx(...parts: (string | false | null | undefined)[]): string {
  return parts.filter(Boolean).join(' ');
}

export function addrName(a?: Addr): string {
  if (!a) return '';
  return a.name || a.email.split('@')[0];
}

export function initials(a?: Addr): string {
  const n = (a?.name || a?.email || '?').replace(/[^\p{L}\p{N} ]/gu, ' ').trim();
  const w = n.split(/\s+/).filter(Boolean);
  if (w.length >= 2 && a?.name) return (w[0][0] + w[w.length - 1][0]).toUpperCase();
  return (w[0]?.[0] || '?').toUpperCase();
}

// Avatar colours: muted, readable with white text in both themes.
const AV = ['#6b4fa0', '#a0522d', '#2f5f98', '#1f7a62', '#8a3b6b', '#7a6512', '#3d6b2f', '#94402f', '#4a5a8f', '#00707a'];
export function avatarColor(key: string): string {
  let h = 0;
  for (let i = 0; i < key.length; i++) h = (h * 31 + key.charCodeAt(i)) | 0;
  return AV[Math.abs(h) % AV.length];
}

const startOfDay = (d: Date) => new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime();

/** Short date for a list row: time today, weekday this week, "Dec 2" this year, else "2 Dec 2025". */
export function listDate(iso: string, now = new Date()): string {
  const d = new Date(iso);
  if (isNaN(+d)) return '';
  const days = Math.round((startOfDay(now) - startOfDay(d)) / 86400000);
  if (days < 0) return d.toLocaleString(locale(), days > -7 ? { weekday: 'short', hour: '2-digit', minute: '2-digit' } : { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
  if (days === 0) return d.toLocaleTimeString(locale(), { hour: '2-digit', minute: '2-digit' });
  if (days < 7) return d.toLocaleDateString(locale(), { weekday: 'short' });
  if (d.getFullYear() === now.getFullYear()) return d.toLocaleDateString(locale(), { month: 'short', day: 'numeric' });
  return d.toLocaleDateString(locale(), { year: 'numeric', month: 'short', day: 'numeric' });
}

export function fullDate(iso: string): string {
  const d = new Date(iso);
  if (isNaN(+d)) return '';
  return d.toLocaleString(locale(), { weekday: 'short', year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
}

/** Group heading for a list row. */
export function dateGroup(iso: string, now = new Date()): string {
  const d = new Date(iso);
  const days = Math.round((startOfDay(now) - startOfDay(d)) / 86400000);
  if (days <= 0) return t('Today');
  if (days === 1) return t('Yesterday');
  const dow = (now.getDay() + 6) % 7; // Monday = 0
  if (days <= dow) return t('Earlier this week');
  if (days <= dow + 7) return t('Last week');
  if (d.getFullYear() === now.getFullYear() && d.getMonth() === now.getMonth()) return t('Earlier this month');
  if (d.getFullYear() === now.getFullYear()) return d.toLocaleDateString(locale(), { month: 'long' });
  return t('Older');
}

export function fileSize(n: number): string {
  if (n < 1024) return n + ' B';
  if (n < 1024 * 1024) return Math.round(n / 1024) + ' KB';
  return (n / 1024 / 1024).toFixed(1) + ' MB';
}

export function addrList(list: Addr[]): string {
  return list.map((a) => (a.name ? `${a.name} <${a.email}>` : a.email)).join(', ');
}
