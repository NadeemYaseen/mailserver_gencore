// SPDX-License-Identifier: GPL-3.0-or-later
// Labels (Gmail-style): the names and colours are a user setting; on messages they are IMAP keywords "gc-" + 8 hex,
// so a label survives a rename and other mail apps (Thunderbird tags) can carry it.
export interface Label { id: string; name: string; color: string }

export const LABEL_COLORS = ['#d93025', '#e8710a', '#f9ab00', '#188038', '#1a73e8', '#9334e6', '#c5221f', '#5f6368'];

export const labelList = (settings: Record<string, any>): Label[] =>
  (Array.isArray(settings.labels) ? settings.labels : []).filter((l: Label) => l && /^gc-[0-9a-f]{8}$/.test(l.id) && l.name);

export function newLabel(name: string, existing: Label[]): Label {
  const hex = Array.from(crypto.getRandomValues(new Uint8Array(4)), (b) => b.toString(16).padStart(2, '0')).join('');
  return { id: 'gc-' + hex, name: name.trim().slice(0, 40), color: LABEL_COLORS[existing.length % LABEL_COLORS.length] };
}

/** The search text that shows every message with this label (all folders). */
export const labelQuery = (l: Label) => 'label:' + (/\s/.test(l.name) ? `"${l.name}"` : l.name);
