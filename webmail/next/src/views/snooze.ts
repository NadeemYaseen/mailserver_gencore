// SPDX-License-Identifier: GPL-3.0-or-later
import { locale } from '../i18n';
/** Snooze presets: later today, tomorrow, this weekend, next week (08:00 local unless noted). */
export function snoozeChoices(now = new Date()): { label: string; when: string; until: number }[] {
  const at = (d: Date, h: number) => { const x = new Date(d); x.setHours(h, 0, 0, 0); return x; };
  const add = (d: Date, n: number) => { const x = new Date(d); x.setDate(x.getDate() + n); return x; };
  const fmt = (d: Date) => d.toLocaleString(locale(), { weekday: 'short', hour: '2-digit', minute: '2-digit' });
  const out: { label: string; when: Date }[] = [];
  const later = at(now, 18);
  if (later.getTime() - now.getTime() > 3600_000) out.push({ label: 'Later today', when: later });
  out.push({ label: 'Tomorrow', when: at(add(now, 1), 8) });
  const dow = now.getDay(); // 0 Sun … 6 Sat
  if (dow >= 1 && dow <= 4) out.push({ label: 'This weekend', when: at(add(now, 6 - dow), 8) });
  out.push({ label: 'Next week', when: at(add(now, ((8 - dow) % 7) || 7), 8) });
  return out.map((c) => ({ label: c.label, when: fmt(c.when), until: Math.floor(c.when.getTime() / 1000) }));
}
