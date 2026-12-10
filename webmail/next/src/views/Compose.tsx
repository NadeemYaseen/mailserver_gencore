// SPDX-License-Identifier: GPL-3.0-or-later
// Compose window: new mail, reply, reply all, forward, and editing a draft. Drafts save automatically.
import { useEffect, useMemo, useRef, useState } from 'preact/hooks';
import { api, ApiError, type Addr, type OutAttachment, type OutMail } from '../api';
import { Icon } from '../icons';
import { useApp } from '../state';
import { addrName, cx, fileSize, fullDate } from '../util';
import { Editor, type EditorHandle } from './Editor';
import { Menu, MenuItem } from './Menu';
import { RecipientInput, useAddressBook } from './Recipients';
import { locale, t } from '../i18n';

export interface ComposeReq { acct: string; mode?: 'new' | 'reply' | 'replyAll' | 'forward' | 'draft'; folder?: string; uid?: number; to?: Addr[] }

interface Att extends OutAttachment { key: string; pct?: number; error?: string }

const esc = (s: string) => s.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]!));
const addrHtml = (l: Addr[]) => esc(l.map((a) => (a.name ? `${a.name} <${a.email}>` : a.email)).join(', '));
const prefixed = (p: string, s: string) => (new RegExp('^' + p + ':', 'i').test(s.trim()) ? s.trim() : `${p}: ${s.trim()}`);

export function Compose({ req, onClose }: { req: ComposeReq; onClose: () => void }) {
  const { me, settings, toast } = useApp();
  const [from, setFrom] = useState(req.acct);
  const [to, setTo] = useState<Addr[]>(req.to || []);
  const [cc, setCc] = useState<Addr[]>([]);
  const [bcc, setBcc] = useState<Addr[]>([]);
  const [showCc, setShowCc] = useState(false);
  const [subject, setSubject] = useState('');
  const [high, setHigh] = useState(false);
  const [secure, setSecure] = useState(false);   // S-05a: outside recipients get a link to the secure portal
  const [sign, setSign] = useState(false); const [encrypt, setEncrypt] = useState(false);   // S-05b: S/MIME
  const [hasCert, setHasCert] = useState(false); const [noCert, setNoCert] = useState<string[]>([]);
  const [atts, setAtts] = useState<Att[]>([]);
  const [initialHtml, setInitialHtml] = useState<string | null>(req.mode && req.mode !== 'new' ? null : '');
  const [meta, setMeta] = useState<Pick<OutMail, 'inReplyTo' | 'references' | 'replyOf' | 'mode'>>({});
  const [draftUid, setDraftUid] = useState<number | null>(null);
  const [saved, setSaved] = useState<'' | 'saving' | 'saved' | 'error'>('');
  const [sending, setSending] = useState(false);
  const [size, setSize] = useState<'normal' | 'min' | 'max'>('normal');
  const editor = useRef<EditorHandle>(null);
  const filePick = useRef<HTMLInputElement>(null);
  const dirty = useRef(false);
  const book = useAddressBook();
  const acctOwn = from.split('|')[0];
  const sendAs = from.includes('|') ? from.split('|')[1] : undefined;

  // S/MIME: offered when this address has its own certificate; encrypting needs everyone's certificate
  useEffect(() => { let on = true; api.smime(acctOwn).then((r) => { if (on) setHasCert(r.has); }).catch(() => {}); return () => { on = false; }; }, [acctOwn]);
  useEffect(() => {
    if (!encrypt) { setNoCert([]); return; }
    const all = [...to, ...cc, ...bcc].map((a) => a.email.toLowerCase()).filter(Boolean);
    const tm = window.setTimeout(() => api.smimeKnown(acctOwn, all).then((r) => setNoCert(all.filter((a) => !r.known.includes(a)))).catch(() => {}), 400);
    return () => clearTimeout(tm);
  }, [encrypt, to, cc, bcc, acctOwn]);
  const certOk = hasCert && !sendAs;

  const signature = (acct: string, reply: boolean) => {
    const s = settings.signatures?.[acct];
    if (!s?.html || (reply ? s.onReply === false : s.onNew === false)) return '';
    return `<div class="gc-sig"><br>${s.html}</div>`;
  };

  // load what we reply to / forward / edit
  useEffect(() => {
    const { mode, folder, uid } = req;
    if (!mode || mode === 'new' || !folder || uid == null) { setInitialHtml('<p><br></p>' + signature(req.acct, false)); return; }
    (async () => {
      try {
        if (mode === 'draft') {
          const d = await api.openDraft(req.acct, folder, uid);
          setTo(d.to || []); setCc(d.cc || []); setBcc(d.bcc || []); setShowCc(!!(d.cc?.length || d.bcc?.length));
          setSubject(d.subject || ''); setHigh(!!d.high); setSecure(!!d.secure); setSign(!!d.sign); setEncrypt(!!d.encrypt); setDraftUid(d.draftUid);
          setMeta({ inReplyTo: d.inReplyTo, references: d.references, replyOf: d.replyOf, mode: d.mode });
          setAtts((d.attachments || []).map((a, i) => ({ ...a, key: 'd' + i })));
          setInitialHtml(d.html || '');
          return;
        }
        const q = await api.quote(req.acct, folder, uid);
        const mine = new Set(me.accounts.map((a) => a.email.toLowerCase()));
        const msgId = q.messageId;
        setMeta({ inReplyTo: msgId, references: q.references, replyOf: { folder, uid }, mode });
        if (mode === 'forward') {
          setSubject(prefixed('Fwd', q.subject));
          setAtts(q.attachments.map((a, i) => ({ ...a, key: 'q' + i })));
          setInitialHtml('<p><br></p>' + signature(req.acct, true) +
            `<div class="gc-fwd"><br>---------- Forwarded message ----------<br>From: ${addrHtml(q.from)}<br>Date: ${esc(q.date)}<br>` +
            `Subject: ${esc(q.subject)}<br>To: ${addrHtml(q.to)}${q.cc.length ? '<br>Cc: ' + addrHtml(q.cc) : ''}<br><br>${q.html}</div>`);
          return;
        }
        const replyTo = q.replyTo.length ? q.replyTo : q.from;
        let rTo = replyTo.filter((a) => !mine.has(a.email.toLowerCase()));
        if (!rTo.length) rTo = q.to; // replying to my own sent mail: go to its recipients
        setTo(rTo);
        if (mode === 'replyAll') {
          const seen = new Set(rTo.map((a) => a.email.toLowerCase()));
          const rest = [...q.to, ...q.cc].filter((a) => { const e = a.email.toLowerCase(); if (mine.has(e) || seen.has(e)) return false; seen.add(e); return true; });
          if (rest.length) { setCc(rest); setShowCc(true); }
        }
        setSubject(prefixed('Re', q.subject));
        const when = q.date ? fullDate(new Date(q.date).toISOString()) : '';
        setInitialHtml('<p><br></p>' + signature(req.acct, true) +
          `<div class="gc-quote"><br>On ${esc(when)}, ${esc(addrName(q.from[0]))} &lt;${esc(q.from[0]?.email || '')}&gt; wrote:<br>` +
          `<blockquote style="margin:0 0 0 .8ex;border-left:2px solid #c9d1dc;padding-left:1ex">${q.html}</blockquote></div>`);
      } catch (e) {
        toast(e instanceof ApiError ? e.message : 'Could not load the message');
        setInitialHtml('<p><br></p>');
      }
    })();
  }, []);

  const draftRef = useRef<number | null>(null);
  const draftFolder = useRef(req.mode === 'draft' && req.folder ? req.folder : 'Drafts');
  useEffect(() => { draftRef.current = draftUid; }, [draftUid]);
  const body = (): OutMail => ({
    to, cc, bcc, subject, high, secure, sign, encrypt, html: editor.current?.html() || '', draftUid: draftRef.current, sendAs, ...meta,
    attachments: atts.filter((a) => (a.upload || a.ref) && !a.error).map(({ upload, ref, name, size, type }) => ({ upload, ref, name, size, type })),
  });

  // autosave: 2.5 s after the last change
  const saveTimer = useRef<number>();
  const saving = useRef<Promise<void> | null>(null);
  const saveDraft = async () => {
    if (!dirty.current) return;
    dirty.current = false;
    setSaved('saving');
    const p = (async () => {
      try {
        const r = await api.saveDraft(acctOwn, body());
        draftRef.current = r.draftUid;
        draftFolder.current = r.folder || draftFolder.current;
        setDraftUid(r.draftUid);
        setSaved('saved');
      } catch { setSaved('error'); dirty.current = true; }
    })();
    saving.current = p;
    await p;
  };
  const changed = () => {
    dirty.current = true;
    setSaved('');
    clearTimeout(saveTimer.current);
    saveTimer.current = window.setTimeout(saveDraft, 2500);
  };
  // field edits count as changes only after the initial content is in (loading a reply or draft is not an edit)
  const ready = useRef(false);
  useEffect(() => { if (ready.current) changed(); }, [to, cc, bcc, subject, high, secure, sign, encrypt, atts.length]);
  useEffect(() => { if (initialHtml !== null) ready.current = true; }, [initialHtml]);
  useEffect(() => () => clearTimeout(saveTimer.current), []);

  const upload = (files: FileList | File[]) => {
    for (const f of Array.from(files)) {
      const key = Math.random().toString(36).slice(2);
      setAtts((a) => [...a, { key, name: f.name, size: f.size, type: f.type, pct: 0 }]);
      api.upload(acctOwn, f, (pct) => setAtts((a) => a.map((x) => (x.key === key ? { ...x, pct } : x))))
        .then((r) => setAtts((a) => a.map((x) => (x.key === key ? { ...x, upload: r.id, pct: undefined } : x))))
        .catch((e) => setAtts((a) => a.map((x) => (x.key === key ? { ...x, error: e.message, pct: undefined } : x))));
    }
  };

  const problems = () => {
    if (!to.length && !cc.length && !bcc.length) return 'Add at least one recipient.';
    if (atts.some((a) => a.pct !== undefined)) return 'Wait for the attachments to finish uploading.';
    const txt = (editor.current?.text() || '').toLowerCase();
    if (settings.warnAttach !== false && /\b(attached|attachment|enclosed)\b/.test(txt.split('wrote:')[0]) && !atts.length && !confirm('You wrote about an attachment, but nothing is attached. Send anyway?')) return 'cancel';
    if (settings.warnSubject !== false && !subject.trim() && !confirm('Send without a subject?')) return 'cancel';
    return '';
  };

  /** Send after the undo window (Settings › Writing, default 5 s); the draft is saved first, so nothing is lost if the tab closes. */
  const send = async () => {
    const p = problems();
    if (p) { if (p !== 'cancel') toast(p); return; }
    setSending(true);
    clearTimeout(saveTimer.current);
    dirty.current = true;
    await saveDraft();
    const b = body();
    let undone = false;
    const wait = Math.max(0, Math.min(30, Number(settings.undoSend ?? 5))) * 1000;
    onClose();
    if (wait) toast('Sending…', { label: 'Undo', run: () => { undone = true; if (b.draftUid) dispatchEvent(new CustomEvent('gc-compose', { detail: { acct: acctOwn, mode: 'draft', folder: draftFolder.current, uid: b.draftUid } })); } });
    setTimeout(async () => {
      if (undone) return;
      try {
        const r = await api.send(acctOwn, b);
        const refused = Object.keys(r.refused || {});
        toast(refused.length ? 'Sent, but refused for: ' + refused.join(', ') : 'Message sent');
        dispatchEvent(new CustomEvent('gc-sent'));
      } catch (e) {
        toast((e instanceof ApiError ? e.message : 'Sending failed') + ' Your message is in Drafts.');
      }
    }, wait);
  };

  const sendLater = async (at: number) => {
    const p = problems();
    if (p) { if (p !== 'cancel') toast(p); return; }
    setSending(true);
    try {
      await saveDraft();
      await api.schedule(acctOwn, { ...body(), sendAt: at });
      toast('Will be sent ' + new Date(at * 1000).toLocaleString(locale(), { weekday: 'short', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' }));
      onClose();
    } catch (e) { toast(e instanceof ApiError ? e.message : 'Could not schedule'); setSending(false); }
  };

  const discard = async () => {
    clearTimeout(saveTimer.current);
    await saving.current;
    if (draftRef.current) api.discard(acctOwn, draftRef.current).catch(() => {});
    onClose();
    toast('Draft discarded');
  };

  const close = async () => {
    clearTimeout(saveTimer.current);
    await saveDraft();
    onClose();
    if (draftRef.current) toast('Saved to Drafts');
  };

  // Ctrl/Cmd+Enter sends, Escape closes (draft kept)
  const onKey = (e: KeyboardEvent) => {
    if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') { e.preventDefault(); send(); }
    if (e.key === 'Escape' && !(e.target as HTMLElement).closest('.menu, .rcpt-suggest')) { e.preventDefault(); close(); }
  };

  const froms = useMemo(() => [
    ...me.accounts.map((a) => ({ value: a.email, label: `${a.name} <${a.email}>` })),
    ...me.sendAs.filter((s) => s.via === req.acct || me.accounts.some((a) => a.email === s.via)).map((s) => ({ value: s.via + '|' + s.email, label: `${s.name} <${s.email}> (shared)` })),
  ], [me]);

  const title = subject || (meta.mode === 'forward' ? 'Forward' : meta.mode ? t('Reply') : t('New message'));
  return (
    <div class={cx('compose', size)} role="dialog" aria-label={title} onKeyDown={onKey}
      onDragOver={(e) => { if (e.dataTransfer?.types.includes('Files')) e.preventDefault(); }}
      onDrop={(e) => { if (e.dataTransfer?.files.length) { e.preventDefault(); upload(e.dataTransfer.files); } }}>
      <div class="compose-head" onClick={() => size === 'min' && setSize('normal')}>
        <span class="ch-title">{title}</span>
        <button class="icon-btn sm" aria-label={size === 'min' ? t('Restore') : t('Minimise')} onClick={(e) => { e.stopPropagation(); setSize(size === 'min' ? 'normal' : 'min'); }}><Icon name="chevronDown" size={18} /></button>
        <button class="icon-btn sm hide-mobile" aria-label={size === 'max' ? t('Exit full screen') : t('Full screen')} onClick={(e) => { e.stopPropagation(); setSize(size === 'max' ? 'normal' : 'max'); }}><Icon name="panelOff" size={18} /></button>
        <button class="icon-btn sm" aria-label={t("Close (saved to Drafts)")} title={t("Close (saved to Drafts)")} onClick={(e) => { e.stopPropagation(); close(); }}><Icon name="close" size={18} /></button>
      </div>
      {size !== 'min' && (
        <div class="compose-body">
          {froms.length > 1 && (
            <label class="c-row"><span class="c-l">{t("From")}</span>
              <select class="select c-from" value={from} onChange={(e) => setFrom((e.target as HTMLSelectElement).value)}>
                {froms.map((f) => <option value={f.value} key={f.value}>{f.label}</option>)}
              </select>
            </label>
          )}
          <div class="c-row"><span class="c-l">{t("To")}</span><RecipientInput value={to} onChange={setTo} book={book} autoFocus={!req.to?.length && req.mode !== 'reply' && req.mode !== 'replyAll'} label={t("To")} />
            {!showCc && <button class="link" onClick={() => setShowCc(true)}>Cc & Bcc</button>}</div>
          {showCc && <div class="c-row"><span class="c-l">{t("Cc")}</span><RecipientInput value={cc} onChange={setCc} book={book} label={t("Cc")} /></div>}
          {showCc && <div class="c-row"><span class="c-l">{t("Bcc")}</span><RecipientInput value={bcc} onChange={setBcc} book={book} label={t("Bcc")} /></div>}
          <div class="c-row"><input class="c-subject" placeholder={t("Subject")} aria-label={t("Subject")} value={subject} onInput={(e) => setSubject((e.target as HTMLInputElement).value)} /></div>
          {initialHtml === null ? <div class="editor-wrap"><div class="reader-skel"><i /><i /><i class="w60" /></div></div> : (
            <Editor ref={editor} initial={initialHtml} onChange={changed} onFiles={upload} autoFocus={req.mode === 'reply' || req.mode === 'replyAll' || !!req.to?.length} />
          )}
          {atts.length > 0 && (
            <div class="c-atts">
              {atts.map((a) => (
                <span class={cx('c-att', a.error && 'bad')} key={a.key} title={a.error || a.name}>
                  <Icon name="file" size={16} /><span class="att-name">{a.name}</span>
                  <span class="muted">{a.error ? 'failed' : a.pct !== undefined ? a.pct + '%' : fileSize(a.size)}</span>
                  <button class="icon-btn sm" aria-label={'Remove ' + a.name} onClick={() => setAtts(atts.filter((x) => x.key !== a.key))}><Icon name="close" size={16} /></button>
                </span>
              ))}
            </div>
          )}
          <div class="compose-foot">
            <button class="btn primary" disabled={sending} onClick={send}><Icon name="send" size={18} />{t("Send")}</button>
            <Menu label={t("Send later")} button={<>{t("Send later")}</>}>
              {laterChoices().map((c) => <MenuItem key={c.label} onClick={() => sendLater(c.at)}>{t(c.label)}<span class="muted">{c.when}</span></MenuItem>)}
              <MenuItem onClick={() => { const v = prompt('Send at (YYYY-MM-DD HH:MM)', ''); const t = v ? Date.parse(v.replace(' ', 'T')) : NaN; if (!isNaN(t)) sendLater(Math.floor(t / 1000)); else if (v) toast('Use the form 2027-01-31 09:00'); }}>{t("Pick date and time…")}</MenuItem>
            </Menu>
            <button type="button" class="icon-btn" title={t("Attach files")} aria-label={t("Attach files")} onClick={() => filePick.current?.click()}><Icon name="paperclip" /></button>
            <input ref={filePick} type="file" multiple hidden onChange={(e) => { const f = (e.target as HTMLInputElement).files; if (f) upload(f); (e.target as HTMLInputElement).value = ''; }} />
            <button class={cx('icon-btn', high && 'on-danger')} aria-pressed={high} title={t("High importance")} aria-label={t("High importance")} onClick={() => setHigh(!high)}><Icon name="alert" /></button>
            {me.secureSend && <button class={cx('icon-btn', secure && 'on')} aria-pressed={secure} title={t("Send securely: people outside get a link instead of the message")} aria-label={t("Send securely")} onClick={() => { setSecure(!secure); if (!secure) setEncrypt(false); }}><Icon name="shield" /></button>}
            {secure && <span class="pill ok">{t("Send securely")}</span>}
            {(certOk || sign) && <button class={cx('icon-btn', sign && 'on')} aria-pressed={sign} title={t("Sign with your certificate (S/MIME)")} aria-label={t("Sign")} onClick={() => setSign(!sign)}><Icon name="pencil" /></button>}
            {(certOk || encrypt) && <button class={cx('icon-btn', encrypt && 'on')} aria-pressed={encrypt} title={t("Encrypt with certificates (S/MIME)")} aria-label={t("Encrypt")} onClick={() => { setEncrypt(!encrypt); if (!encrypt) setSecure(false); }}><Icon name="envelope" /></button>}
            {sign && <span class="pill ok">{t("Signed")}</span>}
            {encrypt && <span class={cx('pill', noCert.length ? 'warn' : 'ok')} title={noCert.length ? t('No certificate for {who}', { who: noCert.join(', ') }) : undefined}>{noCert.length ? t('No certificate for {n} recipient(s)', { n: noCert.length }) : t("Encrypted")}</span>}
            <span class="grow" />
            <span class="c-saved muted">{saved === 'saving' ? 'Saving…' : saved === 'saved' ? 'Draft saved' : saved === 'error' ? 'Not saved yet' : ''}</span>
            <button class="icon-btn" title={t("Discard draft")} aria-label={t("Discard draft")} onClick={discard}><Icon name="trash" /></button>
          </div>
          <div class="c-hint muted">{t("Ctrl+Enter sends · drafts save automatically")}</div>
        </div>
      )}
    </div>
  );
}

function laterChoices(now = new Date()) {
  const at = (days: number, h: number) => { const d = new Date(now); d.setDate(d.getDate() + days); d.setHours(h, 0, 0, 0); return d; };
  const list: { label: string; d: Date }[] = [];
  const evening = at(0, 18);
  if (evening.getTime() - now.getTime() > 1800_000) list.push({ label: 'This evening', d: evening });
  list.push({ label: 'Tomorrow morning', d: at(1, 8) }, { label: 'Tomorrow afternoon', d: at(1, 13) });
  const dow = now.getDay();
  list.push({ label: 'Monday morning', d: at(((8 - dow) % 7) || 7, 8) });
  return list.map((c) => ({ label: c.label, at: Math.floor(c.d.getTime() / 1000), when: c.d.toLocaleString(locale(), { weekday: 'short', hour: '2-digit', minute: '2-digit' }) }));
}
