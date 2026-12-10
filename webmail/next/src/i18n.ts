// SPDX-License-Identifier: GPL-3.0-or-later
// Interface languages (roadmap S-07). The English text is the key: t('Send') looks it up in the dictionary of the
// chosen language and falls back to English, so a missing translation never shows a code. {name} placeholders are
// filled from vars. Mail content, names and addresses are never translated.
import ar from './locales/ar';
import ur from './locales/ur';

export type Lang = 'en' | 'ur' | 'ar';
export const LANGS: { code: Lang; name: string; rtl: boolean }[] = [
  { code: 'en', name: 'English', rtl: false },
  { code: 'ur', name: 'اردو', rtl: true },
  { code: 'ar', name: 'العربية', rtl: true },
];
const DICTS: Record<Lang, Record<string, string>> = { en: {}, ur, ar };
const KEY = 'gc-lang';

let cur: Lang = detect();

function valid(v: unknown): v is Lang { return v === 'en' || v === 'ur' || v === 'ar'; }

/** The saved choice on this device, else the browser's language, else English. */
function detect(): Lang {
  try { const v = localStorage.getItem(KEY); if (valid(v)) return v; } catch { /* private mode */ }
  for (const l of navigator.languages || [navigator.language]) {
    const c = (l || '').slice(0, 2).toLowerCase();
    if (valid(c)) return c;
  }
  return 'en';
}

export function lang(): Lang { return cur; }
/** The language chosen on this device, or null when it follows the browser. */
export function savedLang(): Lang | null { try { const v = localStorage.getItem(KEY); return valid(v) ? v : null; } catch { return null; } }
export function isRtl(): boolean { return LANGS.find((l) => l.code === cur)?.rtl ?? false; }
/** BCP 47 tag for Intl date and number formatting. */
export function locale(): string { return cur === 'ur' ? 'ur-PK' : cur === 'ar' ? 'ar' : navigator.language || 'en-GB'; }

/** Switch the language (from the account settings or the sign-in page). 'auto' = follow the browser. */
export function setLang(v: string | undefined, save = true) {
  try {
    if (save) { if (valid(v)) localStorage.setItem(KEY, v); else localStorage.removeItem(KEY); }
  } catch { /* private mode */ }
  cur = valid(v) ? v : detect();
  applyDir();
}

export function applyDir() {
  const el = document.documentElement;
  el.lang = cur;
  el.dir = isRtl() ? 'rtl' : 'ltr';
}

export function t(en: string, vars?: Record<string, string | number>): string {
  let s = DICTS[cur][en] || en;
  if (vars) s = s.replace(/\{(\w+)\}/g, (m, k) => (k in vars ? String(vars[k]) : m));
  return s;
}

applyDir();
