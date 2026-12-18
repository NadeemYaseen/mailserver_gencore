// SPDX-License-Identifier: GPL-3.0-or-later
// Typed client for the GenCore Mail API (docs/api/WEBMAIL-API.md). Every non-GET call sends X-ZM: 1 (CSRF guard).

export const API = '/app/api';

export interface Addr { name: string; email: string }
export interface Account { email: string; name: string }
export interface SendAs { email: string; name: string; via: string }
export interface Me { version: string; primary: string; accounts: Account[]; sendAs: SendAs[]; settings: Settings; secureSend?: boolean }
export interface Brand { app: string; org: string; support: string; domains: string[]; logo?: string; color?: string }

export type Settings = Record<string, any>;

export interface Folder { name: string; label: string; depth: number; role?: string; total: number; unread: number; shared?: string }

export interface ListItem {
  uid: number; from: Addr[]; to: Addr[]; subject: string; date: string; size: number;
  seen: boolean; flagged: boolean; answered: boolean; attach: boolean; files: string[];
  msgid?: string; high: boolean; preview: string; folder?: string;
  // threads=1
  thread?: number[]; count?: number; sent?: number; sentUids?: number[]; sentFolder?: string; unread?: number; people?: Addr[];
  snoozeUntil?: number;
  labels?: string[];
}
export interface ListPage { folder: string; page: number; pageSize: number; total: number; items: ListItem[] }

export interface Attachment { part: number; name: string; type: string; size: number; inline?: boolean; cid?: string }
export interface Message {
  uid: number; folder: string; subject: string; from: Addr[]; to: Addr[]; cc: Addr[]; replyTo: Addr[]; date: string;
  messageId: string; references: string; seen: boolean; flagged: boolean; answered: boolean; high: boolean;
  html: string; plain: boolean; remoteImages: number; blockedImages: number; attachments: Attachment[];
  listUnsubscribe: boolean | string; invite: any;
  smime?: SmimeInfo | null;
  labels?: string[];
}
export interface ConvItem { folder: string; uid: number; from: Addr[]; to: Addr[]; cc: Addr[]; subject: string; date: string; seen: boolean; msgid: string; preview: string }

export interface Contact { id: string; etag: string; uid: string; name: string; email: string; company: string; title: string; phone: string; notes: string }
export interface Rule {
  id: string; name: string; on: boolean; match: 'any' | 'all'; stop: boolean;
  conditions: { from: string[]; to: string[]; subject: string[]; body: string[]; attachment: boolean };
  actions: { moveTo: string | null; markRead: boolean; flag: boolean; forwardTo: string[]; delete: boolean; labels?: string[] };
}
export interface AutoReply { on: boolean; range: boolean; from: string; to: string; subject: string; internal: string; externalOn: boolean; external: string; days: number }
export interface SieveState { script: string | null; rules: Rule[]; autoreply: Partial<AutoReply>; blocked: string[]; companyRules: unknown[]; otherRules: unknown[] }
export type ContactIn = Pick<Contact, 'name' | 'email' | 'company' | 'title' | 'phone' | 'notes'>;
export interface AttRef { acct: string; folder: string; uid: number; part: number }
export interface OutAttachment { upload?: string; ref?: AttRef; name: string; size: number; type?: string }
/** S/MIME state of a message as read (S-05b). */
export interface SmimeInfo { signed?: boolean; valid?: boolean; trusted?: boolean; signer?: string; signerEmail?: string; fromMatches?: boolean; encrypted?: boolean; error?: string }
export interface SmimeStatus { has: boolean; subject?: string; notAfter?: number; created?: number }

export interface OutMail {
  to: Addr[]; cc: Addr[]; bcc: Addr[]; subject: string; html: string; high?: boolean; secure?: boolean; sign?: boolean; encrypt?: boolean; attachments: OutAttachment[];
  inReplyTo?: string; references?: string; replyOf?: { folder: string; uid: number }; mode?: string; draftUid?: number | null; sendAs?: string;
}
export interface Quote { html: string; messageId: string; references: string; subject: string; date: string; from: Addr[]; to: Addr[]; cc: Addr[]; replyTo: Addr[]; attachments: OutAttachment[] }
export interface DraftState extends Partial<OutMail> { html: string; attachments: OutAttachment[]; draftUid: number; from: string }

export interface CalInfo { acct: string; name: string; displayname: string; color: string }
export interface Attendee { email: string; name: string; status: string }
export interface CalEvent {
  uid: string; acct: string; calendar: string; color: string; href: string; etag: string; title: string; location: string; description: string;
  start: string; end: string; allDay: boolean; repeat: string; repeatUntil: string | null; recurring: boolean; reminder: number | null;
  sequence: number; status: string; organizer: { email: string; name: string } | null; attendees: Attendee[];
}
export interface EventIn {
  title: string; allDay: boolean; start: string; end: string; location?: string; description?: string; repeat?: string;
  repeatUntil?: string | null; reminder?: number | null; attendees?: { email: string; name: string }[]; keepTimes?: boolean;
}

export interface QuarantineItem { id: number; sender: string; subject: string; score: number; ts: number; preview: string; release_req: number }
export interface AppPassword { id: number; name: string; created: number }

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
export const del = <T>(path: string) => req<T>('DELETE', path);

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
  login: (email: string, password: string, remember: boolean, code = '') => post<Me>('/login', { email, password, remember, code }),
  sso: () => get<{ on: boolean; label: string }>('/sso'),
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
  flags: (acct: string, folder: string, uids: number[], f: { seen?: boolean; flagged?: boolean; addLabels?: string[]; removeLabels?: string[] }) =>
    post(acctPath(acct) + '/flags', { folder, uids, ...f }),
  /** Move to a folder name, or to a role (archive | junk | inbox) the server resolves and creates if needed. */
  move: (acct: string, folder: string, uids: number[], dest: { to?: string; role?: 'archive' | 'junk' | 'inbox' }) =>
    post<{ ok: boolean; to: string }>(acctPath(acct) + '/move', { folder, uids, ...dest }),
  del: (acct: string, folder: string, uids: number[]) => post(acctPath(acct) + '/delete', { folder, uids }),
  snooze: (acct: string, folder: string, uids: number[], until: number) => post(acctPath(acct) + '/snooze', { folder, uids, until }),
  unsnooze: (acct: string, uids: number[]) => post(acctPath(acct) + '/unsnooze', { uids }),
  markRead: (acct: string, folder: string) => post(acctPath(acct) + '/markread', { folder }),
  empty: (acct: string, folder: string) => post(acctPath(acct) + '/empty', { folder }),
  quote: (acct: string, folder: string, uid: number) => get<Quote>(acctPath(acct) + '/quote' + qs({ folder, uid })),
  openDraft: (acct: string, folder: string, uid: number) => get<DraftState>(acctPath(acct) + '/draft' + qs({ folder, uid })),
  saveDraft: (acct: string, body: OutMail) => post<{ draftUid: number | null; folder: string; attachments: OutAttachment[] | null }>(acctPath(acct) + '/draft', body),
  discard: (acct: string, draftUid?: number | null) => post(acctPath(acct) + '/discard', { draftUid: draftUid ?? null }),
  send: (acct: string, body: OutMail) => post<{ ok: boolean; refused: Record<string, unknown> }>(acctPath(acct) + '/send', body),
  schedule: (acct: string, body: OutMail & { sendAt: number }) => post<{ ok: boolean; id: number; sendAt: number }>(acctPath(acct) + '/schedule', body),
  scheduled: () => get<{ items: import('./views/Scheduled').ScheduledRow[] }>('/scheduled'),
  cancelScheduled: (id: number) => post<{ ok: boolean; acct: string; draftUid: number | null }>('/scheduled/' + id + '/cancel'),
  sendScheduledNow: (id: number) => post('/scheduled/' + id + '/send-now'),
  events: (start: Date, end: Date) => get<{ calendars: CalInfo[]; events: CalEvent[]; errors: string[] }>('/calendar/events' + qs({ start: start.toISOString(), end: end.toISOString() })),
  saveEvent: (b: { acct: string; calendar: string; href?: string; etag?: string; event: EventIn; notify: boolean }) => post<{ ok: boolean; uid: string }>('/calendar/event', b),
  deleteEvent: (b: { acct: string; calendar: string; href: string; notify: boolean }) => post('/calendar/delete', b),
  respondInvite: (acct: string, folder: string, uid: number, response: string) => post<{ ok: boolean; status?: string }>(acctPath(acct) + '/invite', { folder, uid, response }),
  contacts: () => get<{ items: Contact[] }>('/contacts'),
  addContact: (c: ContactIn) => post<{ id: string }>('/contacts', c),
  updateContact: (id: string, c: ContactIn) => put<{ ok: boolean }>('/contacts/' + encodeURIComponent(id), c),
  deleteContact: (id: string) => del<{ ok: boolean }>('/contacts/' + encodeURIComponent(id)),
  addAccount: (email: string, password: string, code = '') => post<Me>('/accounts', { email, password, code }),
  removeAccount: (acct: string) => del<Me>('/accounts/' + encodeURIComponent(acct)),
  changePassword: (email: string, current: string, next: string) => post<{ ok: boolean }>('/password', { email, current, new: next }),
  passwordPolicy: () => get<{ min: number; text: string }>('/password-policy'),
  twofa: (acct: string) => get<{ enabled: boolean; since: number; recovery_left: number }>(acctPath(acct) + '/2fa'),
  twofaStart: (acct: string) => post<{ secret: string; uri: string; qr: string }>(acctPath(acct) + '/2fa/start'),
  twofaConfirm: (acct: string, code: string) => post<{ ok: boolean; recovery: string[] }>(acctPath(acct) + '/2fa/confirm', { code }),
  twofaDisable: (acct: string, code: string) => post<{ ok: boolean }>(acctPath(acct) + '/2fa/disable', { code }),
  quarantine: (acct: string) => get<{ items: QuarantineItem[] }>(acctPath(acct) + '/quarantine'),
  releaseQuarantine: (acct: string, id: number) => post<{ ok: boolean }>(acctPath(acct) + '/quarantine/' + id + '/release'),
  appPasswords: (acct: string) => get<{ items: AppPassword[]; max: number; enabled: boolean }>(acctPath(acct) + '/app-passwords'),
  newAppPassword: (acct: string, name: string) => post<{ ok: boolean; name: string; password: string }>(acctPath(acct) + '/app-passwords', { name }),
  deleteAppPassword: (acct: string, id: number) => del<{ ok: boolean }>(acctPath(acct) + '/app-passwords/' + id),
  smime: (acct: string) => get<SmimeStatus>(acctPath(acct) + '/smime'),
  smimeUpload: (acct: string, p12: string, password: string) => post<SmimeStatus>(acctPath(acct) + '/smime', { p12, password }),
  smimeRemove: (acct: string) => del<{ ok: boolean }>(acctPath(acct) + '/smime'),
  smimeKnown: (acct: string, addresses: string[]) => post<{ known: string[]; own: boolean }>(acctPath(acct) + '/smime/known', { addresses }),
  sieve: (acct: string) => get<SieveState>(acctPath(acct) + '/sieve'),
  saveSieve: (acct: string, st: Pick<SieveState, 'rules' | 'autoreply' | 'blocked'>) => put<SieveState>(acctPath(acct) + '/sieve', st),
  applyRule: (acct: string, id: string) => post<{ ok: boolean; count: number }>(acctPath(acct) + '/sieve/apply', { id }),
  pushKey: () => get<{ key: string }>('/push/key'),
  pushSubscribe: (subscription: PushSubscriptionJSON) => post<{ ok: boolean; accounts: number }>('/push/subscribe', { subscription }),
  pushUnsubscribe: (endpoint: string) => post('/push/unsubscribe', { endpoint }),
  directory: () => get<{ items: Account[] }>('/directory'),
  /** Upload one file (raw body). Progress through XHR, which fetch cannot report. */
  upload: (acct: string, file: File, onProgress?: (pct: number) => void) => new Promise<{ id: string; name: string; type: string; size: number }>((resolve, reject) => {
    const x = new XMLHttpRequest();
    x.open('POST', API + acctPath(acct) + '/upload');
    x.setRequestHeader('X-ZM', '1');
    x.setRequestHeader('X-File-Name', encodeURIComponent(file.name));
    x.setRequestHeader('Content-Type', file.type || 'application/octet-stream');
    x.upload.onprogress = (e) => e.lengthComputable && onProgress?.(Math.round((e.loaded / e.total) * 100));
    x.onload = () => {
      let d: any = null;
      try { d = JSON.parse(x.responseText); } catch { /* not JSON */ }
      x.status >= 200 && x.status < 300 ? resolve(d) : reject(new ApiError(x.status, d?.detail || 'Upload failed'));
    };
    x.onerror = () => reject(new ApiError(0, 'Upload failed: you appear to be offline.'));
    x.send(file);
  }),
  attachmentUrl: (acct: string, folder: string, uid: number, part: number, inline = false) =>
    API + acctPath(acct) + '/attachment' + qs({ folder, uid, part, inline: inline ? 1 : 0 }),
};
