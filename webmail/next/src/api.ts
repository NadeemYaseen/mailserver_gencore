// SPDX-License-Identifier: GPL-3.0-or-later
// Typed client for the GenCore Mail API (docs/api/WEBMAIL-API.md). Every non-GET call sends X-ZM: 1 (CSRF guard).

export const API = '/app/api';

export interface Addr { name: string; email: string }
export interface Account { email: string; name: string }
export interface SendAs { email: string; name: string; via: string }
export interface Me { version: string; primary: string; accounts: Account[]; sendAs: SendAs[]; settings: Settings }
export interface Brand { app: string; org: string; support: string; domains: string[] }

export type Settings = Record<string, any>;

export interface Folder { name: string; label: string; depth: number; role?: string; total: number; unread: number; shared?: string }

export interface ListItem {
  uid: number; from: Addr[]; to: Addr[]; subject: string; date: string; size: number;
  seen: boolean; flagged: boolean; answered: boolean; attach: boolean; files: string[];
  msgid?: string; high: boolean; preview: string; folder?: string;
  // threads=1
  thread?: number[]; count?: number; sent?: number; sentUids?: number[]; sentFolder?: string; unread?: number; people?: Addr[];
  snoozeUntil?: number;
}
export interface ListPage { folder: string; page: number; pageSize: number; total: number; items: ListItem[] }

export interface Attachment { part: number; name: string; type: string; size: number; inline?: boolean; cid?: string }
export interface Message {
  uid: number; folder: string; subject: string; from: Addr[]; to: Addr[]; cc: Addr[]; replyTo: Addr[]; date: string;
  messageId: string; references: string; seen: boolean; flagged: boolean; answered: boolean; high: boolean;
  html: string; plain: boolean; remoteImages: number; blockedImages: number; attachments: Attachment[];
  listUnsubscribe: boolean | string; invite: any;
}
export interface ConvItem { folder: string; uid: number; from: Addr[]; to: Addr[]; cc: Addr[]; subject: string; date: string; seen: boolean; msgid: string; preview: string }

export class ApiError extends Error {
  constructor(public status: number, message: string) { super(message); }
}

let onUnauthorized: () => void = () => {};
export function setUnauthorizedHandler(fn: () => void) { onUnauthorized = fn; }

async function req<T>(method: string, path: string, body?: unknown): Promise<T> {
  const init: RequestInit = { method, credentials: 'same-origin', headers: { 'X-ZM': '1' } };
  if (body !== undefined) {
    (init.headers as Record<string, string>)['Content-Type'] = 'application/json';
    init.body = JSON.stringify(body);
  }
  let r: Response;
  try {
    r = await fetch(API + path, init);
  } catch {
    throw new ApiError(0, 'You appear to be offline.');
  }
  if (r.status === 401 && path !== '/login') onUnauthorized();
  const text = await r.text();
  let data: any = null;
  try { data = text ? JSON.parse(text) : null; } catch { /* not JSON */ }
  if (!r.ok) {
    const d = data?.detail;
    throw new ApiError(r.status, typeof d === 'string' ? d : 'Something went wrong (' + r.status + ').');
  }
  return data as T;
}

export const get = <T>(path: string) => req<T>('GET', path);
export const post = <T>(path: string, body: unknown = {}) => req<T>('POST', path, body);
export const put = <T>(path: string, body: unknown = {}) => req<T>('PUT', path, body);

export function qs(params: Record<string, string | number | boolean | undefined>): string {
  const u = new URLSearchParams();
  for (const [k, v] of Object.entries(params)) if (v !== undefined && v !== '') u.set(k, String(v));
  const s = u.toString();
  return s ? '?' + s : '';
}

/** Path prefix for one mail account. */
export const acctPath = (acct: string) => '/a/' + encodeURIComponent(acct);

export const api = {
  brand: () => get<Brand>('/brand'),
  me: () => get<Me>('/me'),
  login: (email: string, password: string, remember: boolean) => post<Me>('/login', { email, password, remember }),
  logout: () => post<{ ok: boolean }>('/logout'),
  saveSettings: (settings: Settings) => put<{ ok: boolean }>('/settings', { settings }),
  folders: (acct: string) => get<{ folders: Folder[] }>(acctPath(acct) + '/folders'),
  messages: (acct: string, p: { folder: string; page?: number; filter?: string; tab?: string; threads?: number }) =>
    get<ListPage>(acctPath(acct) + '/messages' + qs(p)),
  search: (acct: string, q: string, page = 0, filter = 'all') => get<ListPage>(acctPath(acct) + '/search' + qs({ q, page, filter })),
  message: (acct: string, folder: string, uid: number, images = false, peek = false) =>
    get<Message>(acctPath(acct) + '/message' + qs({ folder, uid, images: images ? 1 : 0, peek: peek ? 1 : 0 })),
  conversation: (acct: string, folder: string, uids: number[]) =>
    get<{ items: ConvItem[] }>(acctPath(acct) + '/conversation' + qs({ folder, uids: uids.join(',') })),
  flags: (acct: string, folder: string, uids: number[], f: { seen?: boolean; flagged?: boolean }) =>
    post(acctPath(acct) + '/flags', { folder, uids, ...f }),
  /** Move to a folder name, or to a role (archive | junk | inbox) the server resolves and creates if needed. */
  move: (acct: string, folder: string, uids: number[], dest: { to?: string; role?: 'archive' | 'junk' | 'inbox' }) =>
    post<{ ok: boolean; to: string }>(acctPath(acct) + '/move', { folder, uids, ...dest }),
  del: (acct: string, folder: string, uids: number[]) => post(acctPath(acct) + '/delete', { folder, uids }),
  snooze: (acct: string, folder: string, uids: number[], until: number) => post(acctPath(acct) + '/snooze', { folder, uids, until }),
  unsnooze: (acct: string, uids: number[]) => post(acctPath(acct) + '/unsnooze', { uids }),
  markRead: (acct: string, folder: string) => post(acctPath(acct) + '/markread', { folder }),
  empty: (acct: string, folder: string) => post(acctPath(acct) + '/empty', { folder }),
  attachmentUrl: (acct: string, folder: string, uid: number, part: number, inline = false) =>
    API + acctPath(acct) + '/attachment' + qs({ folder, uid, part, inline: inline ? 1 : 0 }),
};
