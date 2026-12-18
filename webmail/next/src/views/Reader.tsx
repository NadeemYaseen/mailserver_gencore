// SPDX-License-Identifier: GPL-3.0-or-later
// Reading pane: one message, or a conversation (older messages collapsed, newest open).
import { useEffect, useRef, useState } from 'preact/hooks';
import { api, ApiError, type Addr, type ConvItem, type Folder, type Message, type SmimeInfo } from '../api';
import { Icon } from '../icons';
import { useApp } from '../state';
import { addrName, avatarColor, cx, fileSize, fullDate, initials, listDate } from '../util';
import type { Actions, Sel } from './Mail';
import { Menu, MenuItem } from './Menu';
import { snoozeChoices } from './snooze';
import { InviteCard } from './Calendar';
import { blockSender, ruleFrom } from './msgActions';
import { t } from '../i18n';
import { labelList } from '../labels';
import { LabelChips, LabelMenu } from './LabelMenu';

interface Props { acct: string; sel: Sel; folders: Folder[]; onClose: () => void; onMoved: (uids: number[]) => void; act: Actions; labels?: string[] }

export function Reader({ acct, sel, folders, onClose, act, labels: on = [] }: Props) {
  const labels = labelList(useApp().settings);
  const [conv, setConv] = useState<ConvItem[] | null>(null);
  const [err, setErr] = useState('');
  const isThread = !!sel.thread;

  useEffect(() => {
    if (!isThread) return;
    api.conversation(acct, sel.folder, sel.thread!).then((r) => setConv(r.items)).catch((e) => setErr(e instanceof ApiError ? e.message : 'Could not load the conversation'));
  }, [acct, sel.folder, sel.uid]);

  const role = folders.find((f) => f.name === sel.folder)?.role;
  const uids = sel.thread || [sel.uid];
  const subject = conv ? conv[conv.length - 1]?.subject.replace(/^((re|fw|fwd|aw|wg):\s*)+/i, '') : '';

  return (
    <div class="reader">
      <div class="reader-bar">
        <button class="icon-btn back" aria-label={t("Back to list")} title={t("Back")} onClick={onClose}><Icon name="back" /></button>
        {role !== 'archive' && <button class="icon-btn" title={t("Archive (e)")} aria-label={t("Archive")} onClick={() => act.move(uids, { role: 'archive' }, 'Archived')}><Icon name="archive" /></button>}
        {role === 'junk'
          ? <button class="icon-btn" title={t("Not junk")} aria-label={t("Not junk")} onClick={() => act.move(uids, { role: 'inbox' }, 'Moved to Inbox')}><Icon name="inbox" /></button>
          : <button class="icon-btn" title={t("Report junk")} aria-label={t("Report junk")} onClick={() => act.move(uids, { role: 'junk' }, 'Moved to Junk')}><Icon name="junk" /></button>}
        <button class="icon-btn" title={t("Delete (#)")} aria-label={t("Delete")} onClick={() => act.del(uids)}><Icon name="trash" /></button>
        <span class="tb-sep" />
        <button class="icon-btn" title={t("Mark as unread")} aria-label={t("Mark as unread")} onClick={() => { act.seen(uids, false); onClose(); }}><Icon name="envelope" /></button>
        <Menu label={t("Snooze")} icon="snooze">
          {snoozeChoices().map((c) => <MenuItem key={c.label} onClick={() => act.snooze(uids, c.until, c.when)}>{t(c.label)}<span class="muted">{c.when}</span></MenuItem>)}
        </Menu>
        <Menu label={t("Move to")} icon="folder">
          {folders.filter((f) => f.name !== sel.folder && !['drafts', 'scheduled', 'snoozed'].includes(f.role || '')).map((f) => (
            <MenuItem key={f.name} onClick={() => act.move(uids, { to: f.name }, 'Moved to {to}')}>{f.label}</MenuItem>
          ))}
        </Menu>
        <LabelMenu labels={labels} has={(id) => on.includes(id)} onToggle={(id, v) => act.label(uids, id, v)} />
      </div>
      <div class="reader-scroll">
        {err && <div class="notice bad">{err}</div>}
        {on.length > 0 && <div class="reader-labels"><LabelChips ids={on} labels={labels} onRemove={(id) => act.label(uids, id, false)} /></div>}
        {!isThread && <MessageView acct={acct} folder={sel.folder} uid={sel.uid} expanded showSubject />}
        {isThread && !conv && !err && <ReaderSkeleton />}
        {isThread && conv && (
          <>
            <h1 class="subject">{subject || '(no subject)'}<span class="conv-count">{conv.length} messages</span></h1>
            {conv.map((c, i) => <ConvEntry key={c.folder + c.uid} acct={acct} c={c} last={i === conv.length - 1} />)}
          </>
        )}
      </div>
    </div>
  );
}

function ConvEntry({ acct, c, last }: { acct: string; c: ConvItem; last: boolean }) {
  const [open, setOpen] = useState(last || !c.seen);
  if (open) return <MessageView acct={acct} folder={c.folder} uid={c.uid} expanded onCollapse={last ? undefined : () => setOpen(false)} />;
  const who = c.from[0];
  return (
    <button class="conv-collapsed" onClick={() => setOpen(true)} aria-expanded="false">
      <span class="avatar" style={{ background: avatarColor(who?.email || '') }}>{initials(who)}</span>
      <span class="cc-from">{addrName(who)}</span>
      <span class="cc-prev">{c.preview}</span>
      <time class="muted">{listDate(c.date)}</time>
    </button>
  );
}

function ReaderSkeleton() {
  return <div class="reader-skel" aria-busy="true"><i class="w60" /><i class="w40" /><i /><i /><i class="w80" /></div>;
}

export function MessageView({ acct, folder, uid, showSubject, onCollapse }: { acct: string; folder: string; uid: number; expanded?: boolean; showSubject?: boolean; onCollapse?: () => void }) {
  const [m, setM] = useState<Message | null>(null);
  const [err, setErr] = useState('');
  const [images, setImages] = useState(false);
  const [showTo, setShowTo] = useState(false);
  const { toast } = useApp();

  useEffect(() => {
    let live = true;
    setErr('');
    api.message(acct, folder, uid, images).then((r) => live && setM(r)).catch((e) => live && setErr(e instanceof ApiError ? e.message : 'Could not open this message'));
    return () => { live = false; };
  }, [acct, folder, uid, images]);

  if (err) return <div class="notice bad">{err}</div>;
  if (!m) return <ReaderSkeleton />;
  const who = m.from[0];
  const reply = (mode: string) => dispatchEvent(new CustomEvent('gc-compose', { detail: { acct, mode, folder, uid } }));
  const files = m.attachments.filter((a) => !a.inline);

  return (
    <article class="message">
      {showSubject && <h1 class="subject">{m.subject || '(no subject)'}{m.high && <span class="pill warn">{t("High importance")}</span>}</h1>}
      <header class="msg-head" onClick={onCollapse} style={onCollapse ? { cursor: 'pointer' } : undefined}>
        <span class="avatar lg" style={{ background: avatarColor(who?.email || '') }}>{initials(who)}</span>
        <div class="mh-main">
          <div class="mh-from"><strong>{addrName(who)}</strong> <span class="muted">&lt;{who?.email}&gt;</span></div>
          <button class="mh-to muted" onClick={(e) => { e.stopPropagation(); setShowTo(!showTo); }} aria-expanded={showTo}>
            To: {m.to.map(addrName).join(', ') || '(none)'}{m.cc.length > 0 && <>, Cc: {m.cc.map(addrName).join(', ')}</>}<Icon name="chevronDown" size={14} />
          </button>
          {showTo && <AddrDetails m={m} />}
          <time class="muted mh-date" dateTime={m.date}>{fullDate(m.date)}</time>
        </div>
        <div class="mh-actions" onClick={(e) => e.stopPropagation()}>
          <button class="icon-btn" title={t("Reply")} aria-label={t("Reply")} onClick={() => reply('reply')}><Icon name="reply" /></button>
          <button class="icon-btn" title={t("Reply all")} aria-label={t("Reply all")} onClick={() => reply('replyAll')}><Icon name="replyAll" /></button>
          <button class="icon-btn" title={t("Forward")} aria-label={t("Forward")} onClick={() => reply('forward')}><Icon name="forward" /></button>
          <Menu label={t("More actions")} icon="moreV" align="right">
            <MenuItem onClick={async () => { toast(await blockSender(acct, who?.email || '')); }}><Icon name="block" size={18} />{t("Block sender")}</MenuItem>
            <MenuItem onClick={() => ruleFrom(who?.email || '', m.subject)}><Icon name="filter" size={18} />{t("Create rule…")}</MenuItem>
            <MenuItem onClick={() => window.print()}><Icon name="file" size={18} />{t("Print")}</MenuItem>
          </Menu>
        </div>
      </header>
      {m.smime && <SmimeBanner info={m.smime} />}
      {m.invite && <InviteCard acct={acct} folder={folder} uid={uid} invite={m.invite} />}
      {m.blockedImages > 0 && !images && (
        <div class="notice"><Icon name="image" size={18} />{t("Pictures from the internet are hidden to protect your privacy.")}<button class="link" onClick={() => setImages(true)}>{t("Show pictures")}</button></div>
      )}
      <MailBody html={m.html} plain={m.plain} images={images} />
      {files.length > 0 && (
        <div class="attachments">
          <div class="att-head">{files.length} attachment{files.length > 1 ? 's' : ''}</div>
          {files.map((a) => (
            <a class="att" key={a.part} href={api.attachmentUrl(acct, folder, uid, a.part)} download={a.name}>
              <Icon name="file" /><span class="att-name">{a.name}</span><span class="muted">{fileSize(a.size)}</span><Icon name="download" size={18} />
            </a>
          ))}
        </div>
      )}
      <div class="reply-row">
        <button class="btn outline" onClick={() => reply('reply')}><Icon name="reply" size={18} />{t("Reply")}</button>
        {m.to.length + m.cc.length > 1 && <button class="btn outline" onClick={() => reply('replyAll')}><Icon name="replyAll" size={18} />{t("Reply all")}</button>}
        <button class="btn outline" onClick={() => reply('forward')}><Icon name="forward" size={18} />{t("Forward")}</button>
      </div>
    </article>
  );
}

function AddrDetails({ m }: { m: Message }) {
  const row = (label: string, list: Addr[]) => list.length > 0 && (
    <div><span class="muted">{label}</span> {list.map((a) => (a.name ? `${a.name} <${a.email}>` : a.email)).join(', ')}</div>
  );
  return (
    <div class="addr-details">
      {row('From:', m.from)}{row('To:', m.to)}{row('Cc:', m.cc)}{row('Reply to:', m.replyTo)}
      <div><span class="muted">{t("Date:")}</span> {fullDate(m.date)}</div>
    </div>
  );
}

/**
 * The message body in a sandboxed frame: no scripts, no forms, links open in a new tab, and a CSP that only allows
 * pictures embedded in the message (plus internet pictures once the user allows them). The server sanitises the HTML
 * first; this is the second wall. Plain-text mail takes the app's colours; HTML mail is shown on a light "paper"
 * in dark mode so senders' colours stay readable.
 */
function MailBody({ html, plain, images }: { html: string; plain: boolean; images: boolean }) {
  const frame = useRef<HTMLIFrameElement>(null);
  const [h, setH] = useState(80);
  const { settings } = useApp();
  const dark = document.documentElement.dataset.theme === 'dark';
  const css = getComputedStyle(document.documentElement);
  const text = plain ? css.getPropertyValue('--text').trim() : '#1b1f24';
  const link = plain ? css.getPropertyValue('--accent-text').trim() : '#0054a6';
  const csp = `default-src 'none'; style-src 'unsafe-inline'; font-src data:; img-src data: cid: ${location.origin}${images ? ' https: http:' : ''}`;
  const doc = `<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="${csp}">
<base target="_blank"><meta name="referrer" content="no-referrer"><style>
html,body{margin:0;padding:0;overflow:hidden;background:transparent;color:${text};font:14px/1.55 ${css.getPropertyValue('--font')};overflow-wrap:anywhere}
body{padding:2px 2px 8px}a{color:${link}}img{max-width:100%;height:auto}table{max-width:100%}
blockquote{margin:8px 0;padding-left:12px;border-left:3px solid #c9d1dc;color:inherit}pre{white-space:pre-wrap}
</style></head><body>${html}</body></html>`;

  // Size the frame to its content. Measure the body (the root element is never smaller than the frame itself).
  const ro = useRef<ResizeObserver | null>(null);
  const fit = () => {
    const d = frame.current?.contentDocument;
    if (d?.body) setH(Math.max(40, Math.ceil(d.body.getBoundingClientRect().height) + 12));
  };
  const onLoad = () => {
    fit();
    const d = frame.current?.contentDocument;
    ro.current?.disconnect();
    if (d?.body) { ro.current = new ResizeObserver(fit); ro.current.observe(d.body); }
    d?.querySelectorAll('img').forEach((im) => im.addEventListener('load', fit));
  };
  useEffect(() => () => ro.current?.disconnect(), []);

  return (
    <div class={cx('mail-body', !plain && dark && 'paper', settings.density === 'compact' && 'compact')}>
      <iframe ref={frame} onLoad={onLoad} title={t("Message")} srcdoc={doc} sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox" style={{ height: h + 'px' }} />
    </div>
  );
}

/** S/MIME state of the message (S-05b): signed by whom and whether it checks out, encrypted. */
function SmimeBanner({ info }: { info: SmimeInfo }) {
  const bad = !!info.error || (info.signed && !info.valid);
  const parts: string[] = [];
  if (info.encrypted && !info.error) parts.push(t('Encrypted'));
  if (info.signed && info.valid) parts.push(info.trusted && info.fromMatches !== false
    ? t('Signed by {who}', { who: info.signerEmail || info.signer || '' })
    : info.fromMatches === false ? t('Signed by {who}, not by the sender shown', { who: info.signerEmail || info.signer || '' })
    : t('Signed by {who} (certificate not from a known authority)', { who: info.signerEmail || info.signer || '' }));
  const warn = bad || (info.signed && (!info.trusted || info.fromMatches === false));
  return <div class={cx('notice', warn && 'bad')} role="status"><Icon name={bad || warn ? 'alert' : 'shield'} size={18} />
    {bad ? (info.error || t('The signature does not match: the message may have been changed.')) : parts.join(' · ')}</div>;
}
