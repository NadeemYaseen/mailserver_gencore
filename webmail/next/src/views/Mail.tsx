// SPDX-License-Identifier: GPL-3.0-or-later
// Mail: folder navigation, message list and reading pane.
import { useCallback, useEffect, useMemo, useRef, useState } from 'preact/hooks';
import { api, ApiError, type Folder, type ListItem, type ListPage } from '../api';
import { folderIcon, Icon } from '../icons';
import { href, useApp, type Route } from '../state';
import { cx } from '../util';
import { MessageList } from './MessageList';
import { Reader } from './Reader';
import { Menu, MenuItem } from './Menu';
import { snoozeChoices } from './snooze';
import { ScheduledList } from './Scheduled';
import { t } from '../i18n';
import { appName } from '../brand';
import { labelList, labelQuery } from '../labels';
import { LabelMenu } from './LabelMenu';

export const SCHEDULED = '__scheduled';

const PAGE = 50;

export interface Sel { folder: string; uid: number; thread?: number[] }

export function MailView({ route, acct }: { route: Route; acct: string }) {
  const { me, settings, setSetting, toast } = useApp();
  const [folders, setFolders] = useState<Folder[] | null>(null);
  const folder = route.folder || 'INBOX';
  const q = route.q || '';
  const focusedOn = settings.focused !== false;
  const [tab, setTab] = useState<'focused' | 'other'>('focused');
  const [filter, setFilter] = useState('all');
  const [page, setPage] = useState(0);
  const [list, setList] = useState<ListPage | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [open, setOpen] = useState<Sel | null>(null);
  const [checked, setChecked] = useState<Set<number>>(new Set());
  const reqId = useRef(0);
  const pane = settings.readingPane !== 'off';
  const curFolder = folders?.find((f) => f.name === folder);
  const role = curFolder?.role;
  const isInbox = (curFolder?.role || (folder === 'INBOX' ? 'inbox' : '')) === 'inbox' && !q;

  const loadFolders = useCallback(() => {
    api.folders(acct).then((r) => setFolders(r.folders)).catch((e) => toast(e instanceof ApiError ? e.message : 'Could not load folders'));
  }, [acct, toast]);

  const loadList = useCallback(async (quiet = false) => {
    const id = ++reqId.current;
    if (!quiet) setLoading(true);
    setError('');
    try {
      const r = q
        ? await api.search(acct, q, page, filter)
        : await api.messages(acct, { folder, page, filter, tab: isInbox && focusedOn ? tab : 'all', threads: 1 });
      if (id === reqId.current) setList(r);
    } catch (e) {
      if (id === reqId.current) setError(e instanceof ApiError ? e.message : 'Could not load messages');
    } finally {
      if (id === reqId.current) setLoading(false);
    }
  }, [acct, folder, q, page, filter, tab, isInbox, focusedOn]);

  useEffect(() => { setFolders(null); loadFolders(); }, [loadFolders]);
  useEffect(() => { setPage(0); setChecked(new Set()); setOpen(null); }, [acct, folder, q, tab, filter]);
  useEffect(() => { if (folder !== SCHEDULED) loadList(); }, [loadList]);

  // r / a / f / u on the open message
  useEffect(() => {
    const on = (e: KeyboardEvent) => {
      const t = e.target as HTMLElement;
      if (!open || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName) || t.isContentEditable || e.ctrlKey || e.metaKey || e.altKey) return;
      const mode = ({ r: 'reply', a: 'replyAll', f: 'forward' } as Record<string, string>)[e.key];
      if (mode) { e.preventDefault(); dispatchEvent(new CustomEvent('gc-compose', { detail: { acct, mode, folder: open.folder, uid: open.uid } })); }
      if (e.key === 'u') { e.preventDefault(); setOpen(null); }
    };
    addEventListener('keydown', on);
    return () => removeEventListener('keydown', on);
  }, [open, acct]);

  // after sending, Sent and Drafts change
  useEffect(() => {
    const on = () => { loadFolders(); if (role === 'sent' || role === 'drafts') loadList(true); };
    addEventListener('gc-sent', on);
    return () => removeEventListener('gc-sent', on);
  });

  // live: new mail or changes on this account refresh the list (debounced); a slow poll and window focus as a fallback
  useEffect(() => {
    let t: number | undefined;
    const soon = () => { clearTimeout(t); t = window.setTimeout(() => { loadList(true); loadFolders(); }, 400); };
    const onLive = (e: Event) => { if ((e as CustomEvent).detail?.acct?.toLowerCase() === acct.toLowerCase()) soon(); };
    const tick = () => { if (document.visibilityState === 'visible') soon(); };
    const poll = setInterval(tick, 300000);
    addEventListener('gc-new', onLive); addEventListener('gc-changed', onLive); addEventListener('focus', tick);
    return () => { clearTimeout(t); clearInterval(poll); removeEventListener('gc-new', onLive); removeEventListener('gc-changed', onLive); removeEventListener('focus', tick); };
  }, [loadList, loadFolders, acct]);

  // unread inbox count in the window title and the app badge
  useEffect(() => {
    const n = folders?.find((f) => f.role === 'inbox')?.unread || 0;
    document.title = (n ? `(${n}) ` : '') + appName();
    const nav = navigator as Navigator & { setAppBadge?: (n: number) => Promise<void>; clearAppBadge?: () => Promise<void> };
    (n ? nav.setAppBadge?.(n) : nav.clearAppBadge?.())?.catch(() => {});
  }, [folders]);

  const items = list?.items || [];
  const patch = (uids: number[], p: Partial<ListItem>) =>
    setList((l) => (l ? { ...l, items: l.items.map((i) => (uids.includes(i.uid) ? { ...i, ...p } : i)) } : l));
  const drop = (uids: number[]) => {
    setList((l) => (l ? { ...l, total: Math.max(0, l.total - uids.length), items: l.items.filter((i) => !uids.includes(i.uid)) } : l));
    setChecked(new Set());
    if (open && uids.includes(open.uid)) setOpen(null);
  };
  const bumpUnread = (n: number) => setFolders((fs) => fs && fs.map((f) => (f.name === folder ? { ...f, unread: Math.max(0, f.unread + n) } : f)));

  /** All uids a row stands for (a conversation row covers the whole thread in this folder). */
  const rowUids = (uid: number) => {
    const it = items.find((i) => i.uid === uid);
    return it?.thread?.length ? it.thread : [uid];
  };
  const target = (uids?: number[]) => (uids && uids.length ? uids : [...checked].flatMap(rowUids));
  const itemFolder = (uid: number) => items.find((i) => i.uid === uid)?.folder || folder;

  const act = {
    seen: async (uids: number[], seen: boolean) => {
      const before = items.filter((i) => uids.includes(i.uid) && i.seen !== seen).length;
      patch(uids, { seen, unread: seen ? 0 : undefined });
      bumpUnread(seen ? -before : before);
      try { await api.flags(acct, itemFolder(uids[0]), uids, { seen }); } catch (e) { toast(errText(e)); loadList(true); }
    },
    flag: async (uids: number[], flagged: boolean) => {
      patch(uids, { flagged });
      try { await api.flags(acct, itemFolder(uids[0]), uids, { flagged }); } catch (e) { toast(errText(e)); loadList(true); }
    },
    label: async (uids: number[], id: string, on: boolean) => {
      setList((l) => (l ? { ...l, items: l.items.map((i) => (uids.includes(i.uid)
        ? { ...i, labels: on ? [...new Set([...(i.labels || []), id])] : (i.labels || []).filter((x) => x !== id) } : i)) } : l));
      try { await api.flags(acct, itemFolder(uids[0]), uids, on ? { addLabels: [id] } : { removeLabels: [id] }); }
      catch (e) { toast(errText(e)); loadList(true); }
    },
    move: async (uids: number[], dest: { to?: string; role?: 'archive' | 'junk' | 'inbox' }, done: string) => {
      const from = itemFolder(uids[0]);
      drop(uids);
      try {
        const r = await api.move(acct, from, uids, dest);
        toast(t(done, { to: labelOf(folders, r.to) }));
        loadFolders();
      } catch (e) { toast(errText(e)); loadList(true); }
    },
    del: async (uids: number[]) => {
      const from = itemFolder(uids[0]);
      const role = folders?.find((f) => f.name === from)?.role;
      drop(uids);
      try {
        await api.del(acct, from, uids);
        toast(role === 'trash' || role === 'junk' ? t('Deleted for good') : t('Moved to Trash'));
        loadFolders();
      } catch (e) { toast(errText(e)); loadList(true); }
    },
    snooze: async (uids: number[], until: number, label: string) => {
      const from = itemFolder(uids[0]);
      drop(uids);
      try { await api.snooze(acct, from, uids, until); toast('Snoozed until ' + label); loadFolders(); } catch (e) { toast(errText(e)); loadList(true); }
    },
  };

  const openRow = (it: ListItem) => {
    if (role === 'drafts' && !q) { dispatchEvent(new CustomEvent('gc-compose', { detail: { acct, mode: 'draft', folder: it.folder || folder, uid: it.uid } })); return; }
    const thread = it.thread && it.thread.length > 1 ? it.thread : (it.count || 1) > 1 ? [it.uid] : undefined;
    setOpen({ folder: it.folder || folder, uid: it.uid, thread });
    if (!it.seen) { patch([it.uid], { seen: true, unread: 0 }); bumpUnread(-(it.unread || 1)); }
  };

  const total = list?.total || 0;
  const from = total ? page * PAGE + 1 : 0;
  const to = Math.min(total, (page + 1) * PAGE);
  const anyChecked = checked.size > 0;
  const allChecked = anyChecked && items.every((i) => checked.has(i.uid));
  const sel = target();
  const selItems = items.filter((i) => checked.has(i.uid));

  return (
    <>
      <FolderNav acct={acct} folders={folders} current={q ? '' : folder} q={q} />
      <main id="main" class={cx('main mail', pane ? 'with-pane' : 'no-pane', open && 'reading')}>
        <div class="list-col" aria-label={t("Messages")}>
          <h1 class="sr-only">{q ? 'Search results' : curFolder?.label || folder}</h1>
          <div class="toolbar">
            <label class="tb-check" title={allChecked ? t('Clear selection') : t('Select all')}>
              <input type="checkbox" checked={allChecked} ref={(el) => { if (el) el.indeterminate = anyChecked && !allChecked; }}
                onChange={() => setChecked(allChecked ? new Set() : new Set(items.map((i) => i.uid)))} aria-label={t("Select all")} />
            </label>
            {!anyChecked ? (
              <>
                <button class="icon-btn" title={t("Refresh")} aria-label={t("Refresh")} onClick={() => { loadList(); loadFolders(); }}><Icon name="refresh" /></button>
                {!q && <button class="icon-btn" title={t("Mark all as read")} aria-label={t("Mark all as read")} onClick={async () => {
                  try { await api.markRead(acct, folder); setList((l) => l && { ...l, items: l.items.map((i) => ({ ...i, seen: true, unread: 0 })) }); loadFolders(); toast('All marked as read'); } catch (e) { toast(errText(e)); }
                }}><Icon name="checkAll" /></button>}
              </>
            ) : (
              <>
                <span class="tb-count">{checked.size} selected</span>
                <span class="tb-sep" />
                {role !== 'archive' && <button class="icon-btn" title={t("Archive")} aria-label={t("Archive")} onClick={() => act.move(sel, { role: 'archive' }, 'Archived')}><Icon name="archive" /></button>}
                {role === 'junk'
                  ? <button class="icon-btn" title={t("Not junk")} aria-label={t("Not junk")} onClick={() => act.move(sel, { role: 'inbox' }, 'Moved to Inbox')}><Icon name="inbox" /></button>
                  : <button class="icon-btn" title={t("Report junk")} aria-label={t("Report junk")} onClick={() => act.move(sel, { role: 'junk' }, 'Moved to Junk')}><Icon name="junk" /></button>}
                <button class="icon-btn" title={t("Delete")} aria-label={t("Delete")} onClick={() => act.del(sel)}><Icon name="trash" /></button>
                {role === 'snoozed' && <button class="btn sm ghost" onClick={async () => {
                  const u = sel; drop(u);
                  try { await api.unsnooze(acct, u); toast('Back in Inbox'); loadFolders(); } catch (e) { toast(errText(e)); loadList(true); }
                }}>{t("Unsnooze")}</button>}
                <span class="tb-sep" />
                {selItems.some((i) => !i.seen)
                  ? <button class="icon-btn" title={t("Mark as read")} aria-label={t("Mark as read")} onClick={() => act.seen(sel, true)}><Icon name="envelopeOpen" /></button>
                  : <button class="icon-btn" title={t("Mark as unread")} aria-label={t("Mark as unread")} onClick={() => act.seen(sel, false)}><Icon name="envelope" /></button>}
                <button class="icon-btn" title={selItems.every((i) => i.flagged) ? t('Remove star') : t('Star')} aria-label={t("Star")}
                  onClick={() => act.flag(sel, !selItems.every((i) => i.flagged))}><Icon name={selItems.every((i) => i.flagged) ? 'star-fill' : 'star'} /></button>
                <Menu label={t("Snooze")} icon="snooze">
                  {snoozeChoices().map((c) => <MenuItem key={c.label} onClick={() => act.snooze(sel, c.until, c.when)}>{t(c.label)}<span class="muted">{c.when}</span></MenuItem>)}
                </Menu>
                <LabelMenu labels={labelList(settings)} has={(id) => selItems.length > 0 && selItems.every((i) => (i.labels || []).includes(id))}
                  onToggle={(id, on) => act.label(sel, id, on)} />
                <Menu label={t("Move to")} icon="folder">
                  {(folders || []).filter((f) => f.name !== folder && f.role !== 'drafts' && f.role !== 'scheduled' && f.role !== 'snoozed').map((f) => (
                    <MenuItem key={f.name} onClick={() => act.move(sel, { to: f.name }, 'Moved to {to}')}><Icon name={folderIcon(f.role)} />{f.role ? t(f.label) : f.label}</MenuItem>
                  ))}
                </Menu>
              </>
            )}
            <span class="grow" />
            {!anyChecked && !q && (
              <select class="select sm" aria-label={t("Show")} value={filter} onChange={(e) => setFilter((e.target as HTMLSelectElement).value)}>
                <option value="all">{t("All mail")}</option>
                <option value="unread">{t("Unread")}</option>
                <option value="flagged">{t("Starred")}</option>
                <option value="attach">{t("With attachments")}</option>
              </select>
            )}
            <span class="tb-range">{total ? t('{from}–{to} of {total}', { from, to, total }) : ''}</span>
            {total > PAGE && (
              <>
                <button class="icon-btn sm" aria-label={t("Newer")} disabled={page === 0} onClick={() => setPage(page - 1)}><Icon name="chevronLeft" /></button>
                <button class="icon-btn sm" aria-label={t("Older")} disabled={to >= total} onClick={() => setPage(page + 1)}><Icon name="chevronRight" /></button>
              </>
            )}
            <button class="icon-btn" title={pane ? t('Hide reading pane') : t('Show reading pane')} aria-label={t("Reading pane")}
              onClick={() => setSetting('readingPane', pane ? 'off' : 'right')}><Icon name={pane ? 'panel' : 'panelOff'} /></button>
          </div>
          {isInbox && focusedOn && (
            <div class="tabs" role="tablist">
              <button role="tab" aria-selected={tab === 'focused'} class={cx('tab', tab === 'focused' && 'on')} onClick={() => setTab('focused')}><Icon name="inbox" size={18} />{t("Focused")}</button>
              <button role="tab" aria-selected={tab === 'other'} class={cx('tab', tab === 'other' && 'on')} onClick={() => setTab('other')}><Icon name="tag" size={18} />{t("Other")}</button>
            </div>
          )}
          {(role === 'junk' || role === 'trash') && !q && total > 0 && (
            <div class="folder-note">{role === 'junk' ? t('Junk keeps suspected spam until you empty it.') : t('Messages in Trash stay until you empty it.')}
              <button class="link" onClick={async () => {
                if (!confirm('Delete every message in ' + (curFolder?.label || folder) + ' for good?')) return;
                try { await api.empty(acct, folder); setList((l) => l && { ...l, items: [], total: 0 }); loadFolders(); toast('Folder emptied'); } catch (e) { toast(errText(e)); }
              }}>Empty {curFolder?.label} now ({total})</button></div>
          )}
          {q && <div class="search-head">{t("Results for")} <strong>“{q}”</strong> {t("in all folders")} <a href={href({ view: 'mail', acct, folder: route.folder })}>{t("Clear")}</a></div>}
          {folder === SCHEDULED ? <ScheduledList /> : <MessageList items={items} loading={loading && !list} error={error} openUid={open?.uid ?? null} checked={checked}
            setChecked={setChecked} onOpen={openRow} act={act} rowUids={rowUids} folderRole={role} grouped={!q && role !== 'snoozed'}
            emptyText={q ? 'No messages match your search.' : filter !== 'all' ? 'Nothing here with this filter.' : tab === 'other' && isInbox ? t('No other mail.') : t('This folder is empty.')}
            me={me.accounts.map((a) => a.email)} acct={acct} folder={folder} />}
        </div>
        {(pane || open) && (
          <section class="read-col" aria-label={t("Reading pane")}>
            {open ? (
              <Reader key={open.folder + ':' + open.uid} acct={acct} sel={open} folders={folders || []} onClose={() => setOpen(null)}
                onMoved={(uids) => drop(uids)} act={act} labels={items.find((i) => i.uid === open.uid)?.labels} />
            ) : (
              <div class="empty"><Icon name="mail" size={40} /><p class="muted">{t("Select a message to read it")}</p></div>
            )}
          </section>
        )}
      </main>
    </>
  );
}

export type Actions = {
  seen: (uids: number[], seen: boolean) => Promise<void>;
  flag: (uids: number[], flagged: boolean) => Promise<void>;
  label: (uids: number[], id: string, on: boolean) => Promise<void>;
  move: (uids: number[], dest: { to?: string; role?: 'archive' | 'junk' | 'inbox' }, done: string) => Promise<void>;
  del: (uids: number[]) => Promise<void>;
  snooze: (uids: number[], until: number, label: string) => Promise<void>;
};

const errText = (e: unknown) => (e instanceof ApiError ? e.message : 'Something went wrong');
const labelOf = (fs: Folder[] | null, name: string) => fs?.find((f) => f.name === name)?.label || name;

function FolderNav({ acct, folders, current, q }: { acct: string; folders: Folder[] | null; current: string; q: string }) {
  const { settings } = useApp();
  const labels = labelList(settings);
  const { me } = useApp();
  const order = ['inbox', 'drafts', 'scheduled', 'snoozed', 'sent', 'archive', 'junk', 'trash'];
  const sorted = useMemo(() => {
    if (!folders) return [];
    const own = folders.filter((f) => !f.shared);
    const sys = own.filter((f) => f.role && order.includes(f.role)).sort((a, b) => order.indexOf(a.role!) - order.indexOf(b.role!));
    const rest = own.filter((f) => !f.role || !order.includes(f.role));
    return [...sys, ...rest];
  }, [folders]);
  const shared = (folders || []).filter((f) => f.shared);
  const [sched, setSched] = useState(0);
  useEffect(() => {
    const load = () => api.scheduled().then((r) => setSched(r.items.filter((x) => x.acct === acct).length)).catch(() => {});
    load();
    addEventListener('gc-sent', load);
    return () => removeEventListener('gc-sent', load);
  }, [acct, current]);
  const other = me.accounts.filter((a) => a.email !== acct);

  return (
    <nav class="folders" aria-label={t("Folders")}>
      <a class="compose-btn" href={'#compose'} onClick={(e) => { e.preventDefault(); dispatchEvent(new CustomEvent('gc-compose', { detail: { acct } })); }}>
        <Icon name="pencil" /><span>{t("Compose")}</span>
      </a>
      <div class="folder-list">
        {me.accounts.length > 1 && <div class="folder-acct">{acct}</div>}
        {!folders && [0, 1, 2, 3, 4].map((i) => <div class="folder skel" key={i} />)}
        {sorted.map((f) => <FolderLink key={f.name} acct={acct} f={f} on={f.name === current} />)}
        {(sched > 0 || current === SCHEDULED) && <FolderLink acct={acct} f={{ name: SCHEDULED, label: 'Scheduled', depth: 0, role: 'scheduled', total: sched, unread: 0 }} on={current === SCHEDULED} />}
        {shared.length > 0 && <div class="folder-group">{t("Shared with you")}</div>}
        {shared.map((f) => <FolderLink key={f.name} acct={acct} f={f} on={f.name === current} />)}
        <div class="folder-group">{t("Labels")}</div>
        {labels.map((l) => {
          const on = q === labelQuery(l);
          return (
            <a key={l.id} class={cx('folder', on && 'on')} href={href({ view: 'mail', acct, q: labelQuery(l) })} aria-current={on ? 'page' : undefined}>
              <span class="label-dot" style={{ background: l.color }} aria-hidden="true" /><span class="f-l">{l.name}</span>
            </a>
          );
        })}
        <a class="folder add-acct" href="#/settings/labels"><Icon name="plus" /><span class="f-l">{labels.length ? t("Manage labels") : t("New label")}</span></a>
        {other.map((a) => (
          <a key={a.email} class="folder other-acct" href={href({ view: 'mail', acct: a.email })}><Icon name="user" /><span class="f-l">{a.email}</span></a>
        ))}
        <a class="folder add-acct" href="#/settings/accounts"><Icon name="plus" /><span class="f-l">{t("Add account")}</span></a>
      </div>
    </nav>
  );
}

function FolderLink({ acct, f, on }: { acct: string; f: Folder; on: boolean }) {
  const count = f.role === 'drafts' || f.role === 'scheduled' ? f.total : f.role === 'sent' || f.role === 'trash' ? 0 : f.unread;
  return (
    <a class={cx('folder', on && 'on', f.unread > 0 && f.role !== 'sent' && f.role !== 'trash' && 'has-unread')} href={href({ view: 'mail', acct, folder: f.name })}
      style={{ paddingLeft: 24 + Math.min(f.depth, 4) * 16 + 'px' }} aria-current={on ? 'page' : undefined}>
      <Icon name={folderIcon(f.role)} />
      <span class="f-l">{f.role ? t(f.label) : f.label}</span>
      {count > 0 && <span class="f-n">{count}</span>}
    </a>
  );
}
