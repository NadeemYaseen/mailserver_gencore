// SPDX-License-Identifier: GPL-3.0-or-later
// GenCore icon set: 24×24 line icons, stroke 2, round caps (same style as the admin panel's p2_icon). Drawn for GenCore.
import type { JSX } from 'preact';

const P: Record<string, string> = {
  menu: 'M4 6h16M4 12h16M4 18h16',
  search: 'M10.5 17a6.5 6.5 0 1 0 0-13 6.5 6.5 0 0 0 0 13zM20 20l-4.8-4.8',
  close: 'M6 6l12 12M18 6L6 18',
  mail: 'M3.5 6.5h17v11h-17zM4 7l8 6 8-6',
  calendar: 'M4 6.5h16V20H4zM4 10.5h16M8.5 3.5v4M15.5 3.5v4',
  people: 'M9 11a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7zM2.5 20c.6-3.6 3.2-5.5 6.5-5.5s5.9 1.9 6.5 5.5M16 4.3a3.5 3.5 0 0 1 0 6.4M18.5 14.8c1.7.8 2.7 2.5 3 5.2',
  inbox: 'M4 13.5V19h16v-5.5M4 13.5 6.5 5h11l2.5 8.5M4 13.5h4.5l1 2.5h5l1-2.5H20',
  draft: 'M6 3.5h8l4 4V20.5H6zM14 3.5v4h4',
  send: 'M20.5 3.5 3.5 10.5l7 3 3 7zM10.5 13.5l10-10',
  junk: 'M12 3.5 19.5 6v6c0 4.4-3.2 7.6-7.5 8.5-4.3-.9-7.5-4.1-7.5-8.5V6zM9.5 9.5l5 5M14.5 9.5l-5 5',
  trash: 'M4.5 7h15M9.5 7V4.5h5V7M6.5 7l1 13h9l1-13',
  archive: 'M3.5 4.5h17v4h-17zM5 8.5V19.5h14V8.5M10 12h4',
  folder: 'M3.5 6.5a1 1 0 0 1 1-1h5l2 2h8a1 1 0 0 1 1 1v10a1 1 0 0 1-1 1h-15a1 1 0 0 1-1-1z',
  star: 'M12 3.8l2.5 5.2 5.6.8-4 3.9 1 5.6-5.1-2.7-5 2.7.9-5.6-4-3.9 5.6-.8z',
  clock: 'M12 20.5a8.5 8.5 0 1 0 0-17 8.5 8.5 0 0 0 0 17zM12 7.5V12l3 2',
  snooze: 'M12 20.5a8 8 0 1 0 0-16 8 8 0 0 0 0 16zM12 8.5V12.5l2.5 1.5M4.5 4.5 7 2.5M19.5 4.5 17 2.5',
  pencil: 'M4 20h4L19 9a2.8 2.8 0 0 0-4-4L4 16zM13.5 6.5l4 4',
  plus: 'M12 5v14M5 12h14',
  refresh: 'M19.5 11.5A7.5 7.5 0 1 0 17 17M19.5 5v6.5H13',
  checkAll: 'M2.5 12.5l4 4 8.5-9M11.5 15.5l1 1 8.5-9',
  reply: 'M9.5 7.5 4.5 12l5 4.5M4.5 12h9a6 6 0 0 1 6 6',
  replyAll: 'M12.5 7.5 7.5 12l5 4.5M7.5 12h6a6 6 0 0 1 6 6M7 7.5 2.5 12 7 16.5',
  forward: 'M14.5 7.5l5 4.5-5 4.5M19.5 12h-9a6 6 0 0 0-6 6',
  more: 'M6 12h.01M12 12h.01M18 12h.01',
  moreV: 'M12 6h.01M12 12h.01M12 18h.01',
  envelopeOpen: 'M3.5 10 12 4l8.5 6v9.5h-17zM3.5 10l8.5 6 8.5-6',
  envelope: 'M3.5 6.5h17v11h-17zM4 7l8 6 8-6',
  tag: 'M3.5 4.5v7l9 9 7-7-9-9zM8 8h.01',
  filter: 'M4 5h16l-6 7.5V19l-4-2v-4.5z',
  shield: 'M12 3.5 19.5 6v6c0 4.4-3.2 7.6-7.5 8.5-4.3-.9-7.5-4.1-7.5-8.5V6z',
  paperclip: 'M15.5 7.5 8.6 14.4a2 2 0 0 0 2.8 2.8l7.1-7.1a4 4 0 0 0-5.7-5.7l-7.1 7.1a6 6 0 0 0 8.5 8.5l6.4-6.4',
  file: 'M6 3.5h8l4 4V20.5H6zM14 3.5v4h4M9 13h6M9 16.5h4',
  help: 'M12 20.5a8.5 8.5 0 1 0 0-17 8.5 8.5 0 0 0 0 17zM9.5 9.5a2.5 2.5 0 1 1 3.5 2.3c-.6.3-1 .9-1 1.6v.6M12 17h.01',
  moon: 'M19.5 14.5A8 8 0 0 1 9.5 4.5a8 8 0 1 0 10 10z',
  sun: 'M12 16.5a4.5 4.5 0 1 0 0-9 4.5 4.5 0 0 0 0 9zM12 2.5v2M12 19.5v2M2.5 12h2M19.5 12h2M5.3 5.3l1.4 1.4M17.3 17.3l1.4 1.4M5.3 18.7l1.4-1.4M17.3 6.7l1.4-1.4',
  settings: 'M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM19.4 13.5a7.5 7.5 0 0 0 0-3l2-1.5-2-3.5-2.4 1a7.5 7.5 0 0 0-2.6-1.5L14 2.5h-4l-.4 2.5A7.5 7.5 0 0 0 7 6.5l-2.4-1-2 3.5 2 1.5a7.5 7.5 0 0 0 0 3l-2 1.5 2 3.5 2.4-1a7.5 7.5 0 0 0 2.6 1.5l.4 2.5h4l.4-2.5a7.5 7.5 0 0 0 2.6-1.5l2.4 1 2-3.5z',
  panel: 'M4 4.5h16v15H4zM14 4.5v15',
  panelOff: 'M4 4.5h16v15H4z',
  chevronDown: 'M6 9l6 6 6-6',
  chevronRight: 'M9 6l6 6-6 6',
  chevronLeft: 'M15 6l-6 6 6 6',
  back: 'M19 12H5M11 6l-6 6 6 6',
  logout: 'M14 4.5h5.5v15H14M10 8l-4 4 4 4M6 12h10',
  dot: 'M12 12h.01',
  link: 'M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1',
  undo: 'M9 14 4.5 9.5 9 5M4.5 9.5H15a5 5 0 0 1 0 10h-3',
  eraser: 'M8.5 19.5 3.5 14.5 13 5l6 6-8.5 8.5zM20 19.5H8.5M9 9.5l5.5 5.5',
  bell: 'M6 16.5V11a6 6 0 0 1 12 0v5.5l1.5 2h-15zM10 20.5a2 2 0 0 0 4 0',
  user: 'M12 11.5a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM4.5 20.5c.8-4 3.7-6 7.5-6s6.7 2 7.5 6',
  image: 'M4 5h16v14H4zM4 15l4.5-4.5 4 4 2.5-2.5L20 17M15.5 9h.01',
  block: 'M12 20.5a8.5 8.5 0 1 0 0-17 8.5 8.5 0 0 0 0 17zM6 6l12 12',
  alert: 'M12 4 2.8 19.5h18.4zM12 10v4M12 17h.01',
  check: 'M5 12.5l4.5 4.5L19 7.5',
  blank: '',
  play: 'M8 5.5v13l10-6.5z',
  download: 'M12 4v11M7.5 10.5 12 15l4.5-4.5M5 19.5h14',
  unread: 'M3.5 6.5h12M3.5 6.5v11h17v-6M4 7l8 6 3-2.2M19 8.5a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5z',
};

export type IconName = keyof typeof P;

export function Icon({ name, size = 20, class: cls, title }: { name: IconName | string; size?: number; class?: string; title?: string }): JSX.Element {
  const filled = name === 'star-fill';
  const d = P[filled ? 'star' : name] ?? P.dot;  // 'blank' is an empty spacer (menus with ticks)
  return (
    <svg class={'ic ic-' + name + (cls ? ' ' + cls : '')} width={size} height={size} viewBox="0 0 24 24" fill={filled ? 'currentColor' : 'none'}
      stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden={title ? undefined : 'true'}
      role={title ? 'img' : undefined}>
      {title && <title>{title}</title>}
      <path d={d} />
    </svg>
  );
}

/** Icon for a folder by role. */
export function folderIcon(role?: string): IconName {
  switch (role) {
    case 'inbox': return 'inbox';
    case 'drafts': return 'draft';
    case 'sent': return 'send';
    case 'junk': return 'junk';
    case 'trash': return 'trash';
    case 'archive': return 'archive';
    case 'snoozed': return 'snooze';
    case 'scheduled': return 'clock';
    default: return 'folder';
  }
}
