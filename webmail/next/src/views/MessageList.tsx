// SPDX-License-Identifier: GPL-3.0-or-later
import { Fragment } from 'preact';
import { useEffect, useRef } from 'preact/hooks';
import type { ListItem } from '../api';
import { Icon } from '../icons';
import { addrName, avatarColor, cx, dateGroup, initials, listDate } from '../util';
import type { Actions } from './Mail';
import { snoozeChoices } from './snooze';
import { Menu, MenuItem } from './Menu';
import { blockSender, ruleFrom } from './msgActions';
import { useApp } from '../state';
import { t } from '../i18n';
import { labelList } from '../labels';
import { LabelChips, LabelMenu } from './LabelMenu';

interface Props {
  items: ListItem[]; loading: boolean; error: string; openUid: number | null; checked: Set<number>;
  setChecked: (s: Set<number>) => void; onOpen: (it: ListItem) => void; act: Actions; rowUids: (uid: number) => number[];
  folderRole?: string; grouped: boolean; emptyText: string; me: string[]; acct: string; folder: string;
}

export function MessageList(p: Props) {
  const box = useRef<HTMLDivElement>(null);

  // keyboard: j/k (or arrows) move, Enter/o open, x select, s star, e archive, # delete, Shift+U unread
  useEffect(() => {
    const on = (e: KeyboardEvent) => {
      const t = e.target as HTMLElement;
      if (/^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName) || t.isContentEditable || e.ctrlKey || e.metaKey || e.altKey) return;
      if (!p.items.length) return;
      const i = p.items.findIndex((x) => x.uid === p.openUid);
      const cur = i >= 0 ? p.items[i] : null;
      const go = (n: number) => { const it = p.items[Math.max(0, Math.min(p.items.length - 1, n))]; p.onOpen(it); focusRow(it.uid); };
      switch (e.key) {
        case 'j': case 'ArrowDown': if (e.key === 'ArrowDown' && t.closest('.msg-row') === null) return; go(i + 1); break;
        case 'k': case 'ArrowUp': if (e.key === 'ArrowUp' && t.closest('.msg-row') === null) return; go(i <= 0 ? 0 : i - 1); break;
        case 'x': if (cur) toggle(cur.uid); break;
        case 's': if (cur) p.act.flag(p.rowUids(cur.uid), !cur.flagged); break;
        case 'e': if (cur && p.folderRole !== 'archive') p.act.move(p.rowUids(cur.uid), { role: 'archive' }, 'Archived'); break;
        case '#': case 'Delete': if (cur) p.act.del(p.rowUids(cur.uid)); break;
        case 'U': if (cur) p.act.seen(p.rowUids(cur.uid), false); break;
        default: return;
      }
      e.preventDefault();
    };
    addEventListener('keydown', on);
    return () => removeEventListener('keydown', on);
  });

  const focusRow = (uid: number) => requestAnimationFrame(() => box.current?.querySelector<HTMLElement>(`[data-uid="${uid}"]`)?.focus());
  const toggle = (uid: number) => {
    const n = new Set(p.checked);
    n.has(uid) ? n.delete(uid) : n.add(uid);
    p.setChecked(n);
  };

  if (p.loading) return <div class="msg-list" aria-busy="true">{[0, 1, 2, 3, 4, 5].map((i) => <div class="msg-row skel" key={i}><span class="avatar skel-c" /><span class="skel-lines"><i /><i /><i /></span></div>)}</div>;
  if (p.error) return <div class="msg-list"><div class="empty"><Icon name="alert" size={32} /><p>{p.error}</p></div></div>;
  if (!p.items.length) return <div class="msg-list"><div class="empty"><Icon name="inbox" size={40} /><p class="muted">{p.emptyText}</p></div></div>;

  let last = '';
  const now = new Date();
  return (
    <div class="msg-list" ref={box} role="list">
      {p.items.map((it) => {
        const g = p.grouped ? dateGroup(it.date, now) : '';
        const head = g !== last ? ((last = g), g) : '';
        return (
          <Fragment key={it.uid}>
            {head && <div class="group-head" role="presentation">{head}</div>}
            <Row it={it} p={p} open={p.openUid === it.uid} checked={p.checked.has(it.uid)} toggle={() => toggle(it.uid)} now={now} />
          </Fragment>
        );
      })}
    </div>
  );
}

function Row({ it, p, open, checked, toggle, now }: { it: ListItem; p: Props; open: boolean; checked: boolean; toggle: () => void; now: Date }) {
  const sentFolder = p.folderRole === 'sent' || p.folderRole === 'drafts';
  const who = sentFolder ? it.to[0] : it.from[0];
  const unread = !it.seen || (it.unread || 0) > 0;
  const count = it.count || 1;
  const names = count > 1 && it.people?.length
    ? it.people.map((a) => (p.me.includes(a.email) ? 'me' : addrName(a).split(' ')[0])).filter((v, i, a) => a.indexOf(v) === i).join(', ')
    : sentFolder ? 'To: ' + (it.to.map(addrName).join(', ') || '(no recipient)') : addrName(who) || '(unknown sender)';
  const uids = p.rowUids(it.uid);
  const anyChecked = p.checked.size > 0;
  const labels = labelList(useApp().settings);
  return (
    <div role="listitem" tabIndex={0} data-uid={it.uid}
      class={cx('msg-row', unread && 'unread', open && 'open', checked && 'checked', it.flagged && 'flagged', anyChecked && 'selecting')}
      onClick={(e) => { if ((e.target as HTMLElement).closest('button,input,a,.menu')) return; p.onOpen(it); }}
      onKeyDown={(e) => { if (e.key === 'Enter' || e.key === 'o') { p.onOpen(it); e.preventDefault(); } }}
      aria-label={`${unread ? 'Unread. ' : ''}${names}. ${it.subject}. ${listDate(it.date, now)}`}>
      {count > 1 && <span class="thread-mark" aria-hidden="true"><Icon name="chevronRight" size={16} /></span>}
      <span class="row-lead">
        <span class="avatar" style={{ background: avatarColor(who?.email || '?') }} aria-hidden="true">{initials(who)}</span>
        <input type="checkbox" class="row-check" checked={checked} onChange={toggle} aria-label={t("Select")} />
      </span>
      <div class="row-body">
        <div class="row-top">
          <button class={cx('star-btn', it.flagged && 'on')} aria-label={it.flagged ? t('Remove star') : t('Star')} aria-pressed={it.flagged}
            onClick={() => p.act.flag(uids, !it.flagged)}><Icon name={it.flagged ? 'star-fill' : 'star'} size={17} /></button>
          {unread && <span class="unread-dot" aria-hidden="true" />}
          <span class="row-from">{names}{count > 1 && <span class="row-count">{count}</span>}</span>
          <span class="row-meta">
            {it.high && <Icon name="alert" size={15} class="high" title={t("High importance")} />}
            {it.attach && <Icon name="paperclip" size={15} title={t("Has attachments")} />}
            {it.answered && <Icon name="reply" size={15} title={t("Replied")} />}
            <time dateTime={it.date} title={it.snoozeUntil ? 'Comes back then' : undefined}>{it.snoozeUntil ? 'Until ' +  listDate(new Date(it.snoozeUntil * 1000).toISOString(), now) : listDate(it.date, now)}</time>
          </span>
          <span class="row-actions">
            <button class="icon-btn sm" title={unread ? t('Mark as read') : t('Mark as unread')} aria-label={unread ? t('Mark as read') : t('Mark as unread')}
              onClick={() => p.act.seen(uids, unread)}><Icon name={unread ? 'envelopeOpen' : 'envelope'} size={18} /></button>
            <Menu label={t("Snooze")} icon="snooze" align="right">
              {snoozeChoices(now).map((c) => <MenuItem key={c.label} onClick={() => p.act.snooze(uids, c.until, c.when)}>{t(c.label)}<span class="muted">{c.when}</span></MenuItem>)}
            </Menu>
            {p.folderRole !== 'archive' && <button class="icon-btn sm" title={t("Archive")} aria-label={t("Archive")} onClick={() => p.act.move(uids, { role: 'archive' }, 'Archived')}><Icon name="archive" size={18} /></button>}
            <button class="icon-btn sm" title={t("Delete")} aria-label={t("Delete")} onClick={() => p.act.del(uids)}><Icon name="trash" size={18} /></button>
            <LabelMenu labels={labels} has={(id) => (it.labels || []).includes(id)} onToggle={(id, on) => p.act.label(uids, id, on)} />
            <RowMore it={it} p={p} uids={uids} unread={unread} />
          </span>
        </div>
        <div class="row-subject"><LabelChips ids={it.labels} labels={labels} />{it.subject || '(no subject)'}</div>
        <div class="row-preview">{it.preview}</div>
        {it.files?.length > 0 && (
          <div class="row-files">
            {it.files.slice(0, 3).map((f) => <span class="file-chip" key={f}><Icon name="file" size={14} />{f}</span>)}
            {it.files.length > 3 && <span class="file-chip">+{it.files.length - 3}</span>}
          </div>
        )}
      </div>
    </div>
  );
}

function RowMore({ it, p, uids, unread }: { it: ListItem; p: Props; uids: number[]; unread: boolean }) {
  const { toast } = useApp();
  const sender = it.from[0]?.email || '';
  const compose = (mode: string) => dispatchEvent(new CustomEvent('gc-compose', { detail: { acct: p.acct, mode, folder: it.folder || p.folder, uid: it.uid } }));
  return (
    <Menu label={t("More actions")} icon="more" align="right">
      <MenuItem onClick={() => compose('reply')}><Icon name="reply" size={18} />{t("Reply")}</MenuItem>
      <MenuItem onClick={() => compose('replyAll')}><Icon name="replyAll" size={18} />{t("Reply all")}</MenuItem>
      <MenuItem onClick={() => compose('forward')}><Icon name="forward" size={18} />{t("Forward")}</MenuItem>
      <hr />
      <MenuItem onClick={() => p.act.seen(uids, unread)}><Icon name={unread ? 'envelopeOpen' : 'envelope'} size={18} />{unread ? t('Mark as read') : t('Mark as unread')}</MenuItem>
      <MenuItem onClick={() => p.act.flag(uids, !it.flagged)}><Icon name="star" size={18} />{it.flagged ? t('Remove star') : t('Star')}</MenuItem>
      <hr />
      {p.folderRole !== 'archive' && <MenuItem onClick={() => p.act.move(uids, { role: 'archive' }, 'Archived')}><Icon name="archive" size={18} />{t("Archive")}</MenuItem>}
      {p.folderRole === 'junk'
        ? <MenuItem onClick={() => p.act.move(uids, { role: 'inbox' }, 'Moved to Inbox')}><Icon name="inbox" size={18} />{t("Not junk")}</MenuItem>
        : <MenuItem onClick={() => p.act.move(uids, { role: 'junk' }, 'Moved to Junk')}><Icon name="junk" size={18} />{t("Move to Junk")}</MenuItem>}
      {sender && <MenuItem onClick={async () => { toast(await blockSender(p.acct, sender)); if (p.folderRole !== 'junk') p.act.move(uids, { role: 'junk' }, 'Moved to Junk'); }}><Icon name="block" size={18} />{t("Block sender")}</MenuItem>}
      {sender && <MenuItem onClick={() => ruleFrom(sender, it.subject)}><Icon name="filter" size={18} />{t("Create rule…")}</MenuItem>}
      <hr />
      <MenuItem danger onClick={() => p.act.del(uids)}><Icon name="trash" size={18} />{t("Delete")}</MenuItem>
    </Menu>
  );
}
