// SPDX-License-Identifier: GPL-3.0-or-later
// Settings dialog: accounts, signatures, writing, automatic replies, rules, junk email, appearance, notifications, phones,
// app passwords.
import type { ComponentChildren } from 'preact';
import { useEffect, useRef, useState } from 'preact/hooks';
import { api, ApiError, type AppPassword, type QuarantineItem, type AutoReply, type Folder, type Rule, type SieveState } from '../api';
import { Icon } from '../icons';
import { href, themeOf, useApp } from '../state';
import { avatarColor, cx, initials } from '../util';
import { Editor, type EditorHandle } from './Editor';
import { notifyState, setNotifications } from '../push';

const SECTIONS: [string, string][] = [
  ['accounts', 'Accounts'], ['signatures', 'Signatures'], ['writing', 'Writing'], ['autoreply', 'Automatic replies'], ['rules', 'Rules'],
  ['junk', 'Junk email'], ['quarantine', 'Quarantine'], ['appearance', 'Appearance'], ['notifications', 'Notifications'], ['phones', 'Phones & other apps'],
  ['twostep', 'Two-step sign-in'], ['apppasswords', 'App passwords'],
];

export function SettingsDialog({ section, back }: { section: string; back: string }) {
  const close = () => { location.hash = back; };
  const box = useRef<HTMLDivElement>(null);
  useEffect(() => {
    const on = (e: KeyboardEvent) => { if (e.key === 'Escape' && !document.querySelector('.modal-scrim .modal-scrim')) close(); };
    addEventListener('keydown', on);
    return () => removeEventListener('keydown', on);
  }, [back]);
  const cur = SECTIONS.find(([k]) => k === section) ? section : 'accounts';
  return (
    <div class="modal-scrim" onMouseDown={(e) => { if (e.target === e.currentTarget) close(); }}>
      <div class="modal settings" role="dialog" aria-modal="true" aria-label="Settings" ref={box}>
        <div class="modal-head settings-head"><h2>Settings</h2><button class="icon-btn" aria-label="Close settings" onClick={close}><Icon name="close" /></button></div>
        <div class="settings-body">
          <nav class="settings-nav" aria-label="Settings sections">
            {SECTIONS.map(([k, l]) => <a key={k} class={cx('set-link', cur === k && 'on')} href={href({ view: 'settings', section: k })} aria-current={cur === k ? 'page' : undefined}>{l}</a>)}
          </nav>
          <div class="settings-main">
            {cur === 'accounts' && <Accounts />}
            {cur === 'signatures' && <Signatures />}
            {cur === 'writing' && <Writing />}
            {cur === 'autoreply' && <SieveSection kind="autoreply" />}
            {cur === 'rules' && <SieveSection kind="rules" />}
            {cur === 'junk' && <SieveSection kind="junk" />}
            {cur === 'appearance' && <Appearance />}
            {cur === 'notifications' && <Notifications />}
            {cur === 'phones' && <Phones />}
            {cur === 'twostep' && <TwoStep />}
            {cur === 'quarantine' && <Quarantine />}
            {cur === 'apppasswords' && <AppPasswords />}
          </div>
        </div>
      </div>
    </div>
  );
}

function Section({ title, intro, children }: { title: string; intro?: ComponentChildren; children: ComponentChildren }) {
  return <section><h3 class="set-title">{title}</h3>{intro && <p class="muted set-intro">{intro}</p>}{children}</section>;
}

function err(e: unknown) { return e instanceof ApiError ? e.message : 'Something went wrong'; }

// ── accounts ──
function Accounts() {
  const { me, settings, setSetting, toast, refreshMe } = useApp();
  const [adding, setAdding] = useState(false);
  const [pw, setPw] = useState<string | null>(null);
  const names = settings.names || {};
  return (
    <Section title="Accounts" intro="Mailboxes in this app. Each signs in with its own password, kept encrypted for this sign-in only.">
      {me.accounts.map((a) => (
        <div class="set-card" key={a.email}>
          <div class="acct-row">
            <span class="avatar lg" style={{ background: avatarColor(a.email) }}>{initials(a)}</span>
            <div class="grow">
              <strong>{a.name}</strong>{a.email === me.primary && <span class="pill info">Signed in with</span>}
              <div class="muted sm">{a.email}</div>
              <div class="ok-text sm">Connected · {location.hostname}</div>
            </div>
            <button class="btn sm ghost" onClick={() => setPw(pw === a.email ? null : a.email)}>Change password</button>
            {a.email !== me.primary && <button class="btn sm ghost danger-text" onClick={async () => {
              if (!confirm('Remove ' + a.email + ' from this app? The mailbox itself is not touched.')) return;
              try { await api.removeAccount(a.email); await refreshMe(); toast('Account removed'); } catch (e) { toast(err(e)); }
            }}>Remove</button>}
          </div>
          <label class="field"><span>Name shown to people you email</span>
            <input value={names[a.email] ?? a.name} onChange={(e) => setSetting('names', { ...names, [a.email]: (e.target as HTMLInputElement).value.trim() })} /></label>
          {pw === a.email && <ChangePassword email={a.email} onDone={() => setPw(null)} />}
        </div>
      ))}
      {adding ? <AddAccount onDone={() => setAdding(false)} /> : <button class="btn primary" onClick={() => setAdding(true)}><Icon name="plus" size={18} />Add account</button>}
    </Section>
  );
}

function ChangePassword({ email, onDone }: { email: string; onDone: () => void }) {
  const { toast } = useApp();
  const [cur, setCur] = useState(''); const [n1, setN1] = useState(''); const [n2, setN2] = useState(''); const [busy, setBusy] = useState(false);
  const [rule, setRule] = useState<{ min: number; text: string }>({ min: 8, text: '' });
  useEffect(() => { api.passwordPolicy().then(setRule).catch(() => {}); }, []);
  const submit = async (e: Event) => {
    e.preventDefault();
    if (n1 !== n2) return toast('The two new passwords are not the same.');
    setBusy(true);
    try { await api.changePassword(email, cur, n1); toast('Password changed. Other sign-ins of this mailbox were signed out.'); onDone(); }
    catch (x) { toast(err(x)); } finally { setBusy(false); }
  };
  return (
    <form class="set-sub" onSubmit={submit}>
      <label class="field"><span>Current password</span><input type="password" autoComplete="current-password" required value={cur} onInput={(e) => setCur((e.target as HTMLInputElement).value)} /></label>
      <label class="field"><span>New password</span><input type="password" autoComplete="new-password" required minLength={rule.min} value={n1} onInput={(e) => setN1((e.target as HTMLInputElement).value)} /></label>
      <label class="field"><span>New password again</span><input type="password" autoComplete="new-password" required value={n2} onInput={(e) => setN2((e.target as HTMLInputElement).value)} /></label>
      <p class="muted sm">{rule.text || 'Checking the password rules…'} Phones and mail programs need the new password too.</p>
      <div class="ev-actions"><button class="btn primary" disabled={busy}>Change password</button><button type="button" class="btn outline" onClick={onDone}>Cancel</button></div>
    </form>
  );
}

function AddAccount({ onDone }: { onDone: () => void }) {
  const { toast, refreshMe } = useApp();
  const [email, setEmail] = useState(''); const [pw, setPw] = useState(''); const [busy, setBusy] = useState(false);
  const [code, setCode] = useState(''); const [needCode, setNeedCode] = useState(false);
  const submit = async (e: Event) => {
    e.preventDefault(); setBusy(true);
    try { await api.addAccount(email.trim(), pw, code); await refreshMe(); toast('Account added'); onDone(); }
    catch (x) { if (x instanceof ApiError && x.status === 428) setNeedCode(true); else toast(err(x)); } finally { setBusy(false); }
  };
  return (
    <form class="set-card" onSubmit={submit}>
      <strong>Add another mailbox</strong>
      <label class="field"><span>Email address</span><input type="email" required autoFocus value={email} onInput={(e) => setEmail((e.target as HTMLInputElement).value)} /></label>
      <label class="field"><span>Password</span><input type="password" required value={pw} onInput={(e) => setPw((e.target as HTMLInputElement).value)} /></label>
      {needCode && <label class="field"><span>Code from the authenticator app</span><input inputMode="numeric" autocomplete="one-time-code" required autoFocus value={code} onInput={(e) => setCode((e.target as HTMLInputElement).value)} /></label>}
      <div class="ev-actions"><button class="btn primary" disabled={busy}>{busy ? 'Checking…' : 'Add'}</button><button type="button" class="btn outline" onClick={onDone}>Cancel</button></div>
    </form>
  );
}

// ── signatures ──
function Signatures() {
  const { me, settings, setSetting, toast } = useApp();
  const [acct, setAcct] = useState(me.primary);
  const sigs = settings.signatures || {};
  const sig = sigs[acct] || { html: '', onNew: true, onReply: true };
  const ed = useRef<EditorHandle>(null);
  const save = (patch: Record<string, unknown>) => setSetting('signatures', { ...sigs, [acct]: { ...sig, html: ed.current?.html() ?? sig.html, ...patch } });
  return (
    <Section title="Signatures" intro="Added at the end of the messages you write.">
      {me.accounts.length > 1 && <label class="field"><span>Account</span><select class="select" value={acct} onChange={(e) => setAcct((e.target as HTMLSelectElement).value)}>{me.accounts.map((a) => <option key={a.email}>{a.email}</option>)}</select></label>}
      <div class="sig-editor" key={acct}><Editor ref={ed} initial={sig.html || ''} onChange={() => {}} onFiles={() => toast('Add pictures with the picture button.')} /></div>
      <label class="check"><input type="checkbox" checked={sig.onNew !== false} onChange={(e) => save({ onNew: (e.target as HTMLInputElement).checked })} /><span>Add to new messages</span></label>
      <label class="check"><input type="checkbox" checked={sig.onReply !== false} onChange={(e) => save({ onReply: (e.target as HTMLInputElement).checked })} /><span>Add to replies and forwards</span></label>
      <div class="ev-actions"><button class="btn primary" onClick={() => { save({}); toast('Signature saved'); }}>Save signature</button></div>
    </Section>
  );
}

// ── writing ──
function Writing() {
  const { settings, setSetting } = useApp();
  const undo = settings.undoSend ?? 5;
  return (
    <Section title="Writing">
      <label class="field"><span>Undo send</span>
        <select class="select" value={String(undo)} onChange={(e) => setSetting('undoSend', +(e.target as HTMLSelectElement).value)}>
          {[0, 5, 10, 20, 30].map((n) => <option value={String(n)} key={n}>{n ? `${n} seconds` : 'Off (send at once)'}</option>)}
        </select></label>
      <label class="check"><input type="checkbox" checked={settings.warnAttach !== false} onChange={(e) => setSetting('warnAttach', (e.target as HTMLInputElement).checked)} /><span>Warn me when I mention an attachment but none is attached</span></label>
      <label class="check"><input type="checkbox" checked={settings.warnSubject !== false} onChange={(e) => setSetting('warnSubject', (e.target as HTMLInputElement).checked)} /><span>Warn me before sending without a subject</span></label>
      <p class="muted sm">Changes are saved at once.</p>
    </Section>
  );
}

// ── automatic replies, rules, junk (all stored as server-side Sieve, one save for the three) ──
function SieveSection({ kind }: { kind: 'autoreply' | 'rules' | 'junk' }) {
  const { me, toast } = useApp();
  const [acct, setAcct] = useState(me.primary);
  const [st, setSt] = useState<SieveState | null>(null);
  const [folders, setFolders] = useState<Folder[]>([]);
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    setSt(null);
    api.sieve(acct).then(setSt).catch((e) => toast(err(e)));
    if (kind === 'rules') api.folders(acct).then((r) => setFolders(r.folders)).catch(() => {});
  }, [acct]);
  const save = async (next: Partial<SieveState>, msg: string) => {
    if (!st) return;
    setBusy(true);
    try {
      const r = await api.saveSieve(acct, { rules: st.rules, autoreply: st.autoreply, blocked: st.blocked, ...next });
      setSt({ ...st, ...r }); toast(msg); return true;
    } catch (e) { toast(err(e)); return false; } finally { setBusy(false); }
  };
  const pick = me.accounts.length > 1 && (
    <label class="field"><span>Account</span><select class="select" value={acct} onChange={(e) => setAcct((e.target as HTMLSelectElement).value)}>{me.accounts.map((a) => <option key={a.email}>{a.email}</option>)}</select></label>
  );
  if (!st) return <div class="reader-skel"><i class="w60" /><i /><i class="w80" /></div>;
  if (kind === 'autoreply') return <AutoReplyForm pick={pick} ar={st.autoreply} busy={busy} onSave={(ar) => save({ autoreply: ar }, ar.on ? 'Automatic replies are on' : 'Automatic replies are off')} />;
  if (kind === 'junk') return <Blocked pick={pick} list={st.blocked} busy={busy} onSave={(b, m) => save({ blocked: b }, m)} />;
  return <Rules pick={pick} rules={st.rules} folders={folders} busy={busy} onSave={(r, m) => save({ rules: r }, m)} />;
}

function AutoReplyForm({ pick, ar, busy, onSave }: { pick: any; ar: Partial<AutoReply>; busy: boolean; onSave: (a: AutoReply) => void }) {
  const [a, setA] = useState<AutoReply>({ on: false, range: false, from: '', to: '', subject: 'Automatic reply', internal: '', externalOn: true, external: '', days: 1, ...ar });
  const set = (p: Partial<AutoReply>) => setA({ ...a, ...p });
  return (
    <Section title="Automatic replies" intro="Answer mail for you while you are away. Each sender gets the reply at most once in the chosen number of days.">
      {pick}
      <label class="switch-row"><input type="checkbox" role="switch" checked={a.on} onChange={(e) => set({ on: (e.target as HTMLInputElement).checked })} /><strong>Send automatic replies</strong></label>
      <fieldset class="set-fs" disabled={!a.on}>
        <label class="check"><input type="checkbox" checked={a.range} onChange={(e) => set({ range: (e.target as HTMLInputElement).checked })} /><span>Only between these dates</span></label>
        {a.range && <div class="ev-row2"><label class="field"><span>From</span><input type="date" value={a.from} onInput={(e) => set({ from: (e.target as HTMLInputElement).value })} /></label>
          <label class="field"><span>Until</span><input type="date" value={a.to} min={a.from} onInput={(e) => set({ to: (e.target as HTMLInputElement).value })} /></label></div>}
        <label class="field"><span>Subject</span><input value={a.subject} onInput={(e) => set({ subject: (e.target as HTMLInputElement).value })} /></label>
        <label class="field"><span>Message to people in your organisation</span><textarea rows={5} value={a.internal} onInput={(e) => set({ internal: (e.target as HTMLTextAreaElement).value })} /></label>
        <label class="check"><input type="checkbox" checked={a.externalOn} onChange={(e) => set({ externalOn: (e.target as HTMLInputElement).checked })} /><span>Also reply to people outside the organisation</span></label>
        {a.externalOn && <label class="field"><span>Message to people outside (empty = same message)</span><textarea rows={4} value={a.external} onInput={(e) => set({ external: (e.target as HTMLTextAreaElement).value })} /></label>}
        <label class="field narrow"><span>Reply to the same sender again after</span><select class="select" value={String(a.days)} onChange={(e) => set({ days: +(e.target as HTMLSelectElement).value })}>{[1, 2, 3, 7, 14, 30].map((d) => <option value={String(d)} key={d}>{d === 1 ? '1 day' : d + ' days'}</option>)}</select></label>
      </fieldset>
      <div class="ev-actions"><button class="btn primary" disabled={busy} onClick={() => onSave(a)}>Save</button></div>
    </Section>
  );
}

function Blocked({ pick, list, busy, onSave }: { pick: any; list: string[]; busy: boolean; onSave: (b: string[], msg: string) => Promise<boolean | undefined> }) {
  const [v, setV] = useState('');
  return (
    <Section title="Junk email" intro="Mail from blocked senders or domains goes straight to Junk. Use “Report junk” on a message to move it there and train the filter.">
      {pick}
      <form class="inline-add" onSubmit={async (e) => { e.preventDefault(); const x = v.trim().toLowerCase(); if (!x) return; if (await onSave([...list, x], 'Blocked ' + x)) setV(''); }}>
        <input class="select grow" placeholder="name@example.com or example.com" aria-label="Address or domain to block" value={v} onInput={(e) => setV((e.target as HTMLInputElement).value)} />
        <button class="btn primary" disabled={busy || !v.trim()}>Block</button>
      </form>
      {list.length === 0 ? <p class="muted">Nobody is blocked.</p> : (
        <ul class="plain-list">{list.map((b) => <li key={b}><Icon name="block" size={18} /><span class="grow">{b}</span><button class="btn sm ghost" disabled={busy} onClick={() => onSave(list.filter((x) => x !== b), 'Unblocked ' + b)}>Unblock</button></li>)}</ul>
      )}
    </Section>
  );
}

const newRule = (): Rule => ({ id: Math.random().toString(36).slice(2, 10), name: '', on: true, match: 'any', stop: true,
  conditions: { from: [], to: [], subject: [], body: [], attachment: false }, actions: { moveTo: null, markRead: false, flag: false, forwardTo: [], delete: false } });

function Rules({ pick, rules, folders, busy, onSave }: { pick: any; rules: Rule[]; folders: Folder[]; busy: boolean; onSave: (r: Rule[], msg: string) => Promise<boolean | undefined> }) {
  const [edit, setEdit] = useState<Rule | null>(() => {
    // "Create rule…" on a message
    const pre = sessionStorage.getItem('gc-rule-prefill');
    if (!pre) return null;
    sessionStorage.removeItem('gc-rule-prefill');
    const { from } = JSON.parse(pre);
    const r = newRule();
    r.name = 'Mail from ' + from;
    r.conditions.from = [from];
    return r;
  });
  if (edit) return <RuleForm rule={edit} folders={folders} busy={busy} onCancel={() => setEdit(null)}
    onSave={async (r) => { const exists = rules.some((x) => x.id === r.id); if (await onSave(exists ? rules.map((x) => (x.id === r.id ? r : x)) : [...rules, r], 'Rule saved')) setEdit(null); }} />;
  const summary = (r: Rule) => {
    const c = r.conditions, a = r.actions;
    const when = [c.from.length && 'from ' + c.from.join(', '), c.to.length && 'to ' + c.to.join(', '), c.subject.length && 'subject has ' + c.subject.join(', '),
      c.body.length && 'text has ' + c.body.join(', '), c.attachment && 'has attachments'].filter(Boolean).join(r.match === 'all' ? ' and ' : ' or ');
    const then = [a.moveTo && 'move to ' + (folders.find((f) => f.name === a.moveTo)?.label || a.moveTo), a.markRead && 'mark as read', a.flag && 'star',
      a.forwardTo.length && 'forward to ' + a.forwardTo.join(', '), a.delete && 'delete'].filter(Boolean).join(', ');
    return `If ${when}: ${then}`;
  };
  return (
    <Section title="Rules" intro="Rules run on the server, so they work even when this app is closed. They run in this order.">
      {pick}
      {rules.length === 0 && <p class="muted">No rules yet.</p>}
      <ul class="plain-list rules">
        {rules.map((r, i) => (
          <li key={r.id} class={cx(!r.on && 'off')}>
            <input type="checkbox" role="switch" aria-label={'Rule ' + r.name + ' on'} checked={r.on} disabled={busy}
              onChange={(e) => onSave(rules.map((x) => (x.id === r.id ? { ...x, on: (e.target as HTMLInputElement).checked } : x)), (e.target as HTMLInputElement).checked ? 'Rule on' : 'Rule off')} />
            <div class="grow"><strong>{r.name || 'Rule'}</strong><div class="muted sm">{summary(r)}</div></div>
            <button class="icon-btn sm" aria-label="Move up" disabled={i === 0 || busy} onClick={() => { const n = [...rules]; [n[i - 1], n[i]] = [n[i], n[i - 1]]; onSave(n, 'Order saved'); }}><Icon name="chevronDown" size={16} class="flip" /></button>
            <button class="icon-btn sm" aria-label="Edit" onClick={() => setEdit(r)}><Icon name="pencil" size={16} /></button>
            <button class="icon-btn sm" aria-label="Delete" disabled={busy} onClick={() => confirm('Delete the rule “' + (r.name || 'Rule') + '”?') && onSave(rules.filter((x) => x.id !== r.id), 'Rule deleted')}><Icon name="trash" size={16} /></button>
          </li>
        ))}
      </ul>
      <button class="btn primary" onClick={() => setEdit(newRule())}><Icon name="plus" size={18} />New rule</button>
    </Section>
  );
}

function ListInput({ label, value, onChange, placeholder }: { label: string; value: string[]; onChange: (v: string[]) => void; placeholder: string }) {
  return (
    <label class="field"><span>{label}</span>
      <input placeholder={placeholder} value={value.join(', ')} onChange={(e) => onChange((e.target as HTMLInputElement).value.split(',').map((x) => x.trim()).filter(Boolean))} />
    </label>
  );
}

function RuleForm({ rule, folders, busy, onSave, onCancel }: { rule: Rule; folders: Folder[]; busy: boolean; onSave: (r: Rule) => void; onCancel: () => void }) {
  const [r, setR] = useState<Rule>(JSON.parse(JSON.stringify(rule)));
  const c = (p: Partial<Rule['conditions']>) => setR({ ...r, conditions: { ...r.conditions, ...p } });
  const a = (p: Partial<Rule['actions']>) => setR({ ...r, actions: { ...r.actions, ...p } });
  return (
    <Section title={rule.name ? 'Edit rule' : 'New rule'}>
      <label class="field"><span>Name</span><input value={r.name} autoFocus placeholder="For example: Invoices" onInput={(e) => setR({ ...r, name: (e.target as HTMLInputElement).value })} /></label>
      <div class="set-card">
        <strong>When a message arrives that matches <select class="select sm" value={r.match} onChange={(e) => setR({ ...r, match: (e.target as HTMLSelectElement).value as Rule['match'] })}><option value="any">any</option><option value="all">all</option></select> of these</strong>
        <ListInput label="From (addresses or domains, comma separated)" placeholder="accounts@supplier.com, supplier.com" value={r.conditions.from} onChange={(v) => c({ from: v })} />
        <ListInput label="Sent to" placeholder="team@…" value={r.conditions.to} onChange={(v) => c({ to: v })} />
        <ListInput label="Subject contains" placeholder="invoice, receipt" value={r.conditions.subject} onChange={(v) => c({ subject: v })} />
        <ListInput label="Message text contains" placeholder="" value={r.conditions.body} onChange={(v) => c({ body: v })} />
        <label class="check"><input type="checkbox" checked={r.conditions.attachment} onChange={(e) => c({ attachment: (e.target as HTMLInputElement).checked })} /><span>Has attachments</span></label>
      </div>
      <div class="set-card">
        <strong>Do this</strong>
        <label class="field"><span>Move to folder</span><select class="select" value={r.actions.moveTo || ''} onChange={(e) => a({ moveTo: (e.target as HTMLSelectElement).value || null })}>
          <option value="">(don't move)</option>{folders.filter((f) => f.role !== 'drafts' && !f.shared).map((f) => <option value={f.name} key={f.name}>{f.label}</option>)}</select></label>
        <label class="check"><input type="checkbox" checked={r.actions.markRead} onChange={(e) => a({ markRead: (e.target as HTMLInputElement).checked })} /><span>Mark as read</span></label>
        <label class="check"><input type="checkbox" checked={r.actions.flag} onChange={(e) => a({ flag: (e.target as HTMLInputElement).checked })} /><span>Star it</span></label>
        <ListInput label="Forward a copy to" placeholder="someone@example.com" value={r.actions.forwardTo} onChange={(v) => a({ forwardTo: v })} />
        <label class="check"><input type="checkbox" checked={r.actions.delete} onChange={(e) => a({ delete: (e.target as HTMLInputElement).checked })} /><span>Delete it</span></label>
        <label class="check"><input type="checkbox" checked={r.stop} onChange={(e) => setR({ ...r, stop: (e.target as HTMLInputElement).checked })} /><span>Stop checking later rules</span></label>
      </div>
      <div class="ev-actions"><button class="btn primary" disabled={busy} onClick={() => onSave(r)}>Save rule</button><button class="btn outline" onClick={onCancel}>Cancel</button></div>
    </Section>
  );
}

// ── appearance ──
function Appearance() {
  const { settings, setSetting } = useApp();
  const theme = themeOf(settings);
  const Opt = ({ k, v, label, cur }: { k: string; v: any; label: string; cur: any }) => (
    <label class={cx('opt', cur === v && 'on')}><input type="radio" name={k} checked={cur === v} onChange={() => setSetting(k, v)} />{label}</label>
  );
  return (
    <Section title="Appearance">
      <div class="field"><span>Theme</span><div class="opts"><Opt k="theme" v="system" label="Same as my device" cur={theme} /><Opt k="theme" v="light" label="Light" cur={theme} /><Opt k="theme" v="dark" label="Dark" cur={theme} /></div></div>
      <div class="field"><span>Reading pane</span><div class="opts"><Opt k="readingPane" v="right" label="On the right" cur={settings.readingPane === 'off' ? 'off' : 'right'} /><Opt k="readingPane" v="off" label="Off (open messages full width)" cur={settings.readingPane === 'off' ? 'off' : 'right'} /></div></div>
      <div class="field"><span>Inbox</span><div class="opts"><Opt k="focused" v={true} label="Focused and Other tabs" cur={settings.focused !== false} /><Opt k="focused" v={false} label="One list" cur={settings.focused !== false} /></div></div>
      <div class="field"><span>Density</span><div class="opts"><Opt k="density" v="roomy" label="Roomy" cur={settings.density === 'compact' ? 'compact' : 'roomy'} /><Opt k="density" v="compact" label="Compact" cur={settings.density === 'compact' ? 'compact' : 'roomy'} /></div></div>
    </Section>
  );
}

// ── notifications ──
function Notifications() {
  const { settings, setSetting, toast } = useApp();
  const [state, setState] = useState<string>('…');
  useEffect(() => { notifyState().then(setState); }, []);
  const toggle = async (on: boolean) => {
    try { setState(await setNotifications(on)); } catch (e) { toast(err(e)); setState(await notifyState()); }
  };
  return (
    <Section title="Notifications" intro="Get a notification for new mail in your inbox, even when this app is in the background or closed (where your browser allows it).">
      {state === 'unsupported' ? <p class="notice">This browser does not support notifications. Install the app or use a current browser.</p> : (
        <label class="switch-row"><input type="checkbox" role="switch" checked={state === 'on'} disabled={state === 'denied' || state === '…'} onChange={(e) => toggle((e.target as HTMLInputElement).checked)} />
          <strong>Notify me about new mail on this device</strong></label>
      )}
      {state === 'denied' && <p class="notice bad">Notifications are blocked for this site in your browser. Allow them in the site settings (the lock icon next to the address), then come back.</p>}
      {state === 'unavailable' && <p class="notice bad">Notifications are not set up on the server yet. Ask IT.</p>}
      <label class="check"><input type="checkbox" checked={settings.sound !== false} onChange={(e) => setSetting('sound', (e.target as HTMLInputElement).checked)} /><span>Play a sound for new mail while the app is open</span></label>
    </Section>
  );
}

// ── phones ──
function Phones() {
  const { me } = useApp();
  const host = location.hostname;
  const dav = `https://${host}/dav/`;
  return (
    <Section title="Calendar and contacts on phones and other apps" intro="Your calendar and contacts live on the company mail server and stay in sync everywhere. Use your email address and your normal mail password.">
      <dl class="kv">
        <dt>Server</dt><dd><code>{host}</code></dd>
        <dt>Full address</dt><dd><code>{dav}</code></dd>
        <dt>User name</dt><dd><code>{me.primary}</code> (each account separately)</dd>
      </dl>
      <h4>iPhone / iPad</h4>
      <p class="sm">Quickest: open this page in Safari on the iPhone and <a href={`/app/api/mobileconfig?email=${encodeURIComponent(me.primary)}`} download>download the setup profile</a> for mail, calendar and contacts, then open Settings › Profile Downloaded and enter your password when asked.</p>
      <p class="sm">By hand: Settings › Calendar › Accounts › Add Account › Other › <strong>Add CalDAV Account</strong>: server <code>{host}</code>, your email and password. For contacts do the same under Contacts › Accounts with <strong>Add CardDAV Account</strong>.</p>
      <h4>Android</h4>
      <p class="sm">Install <strong>DAVx⁵</strong> from the Play Store, choose “Login with URL and user name”, enter <code>{dav}</code>, your email and password, then tick Calendar and Contacts.</p>
      <h4>Thunderbird</h4>
      <p class="sm">Calendar › New Calendar › On the Network, location <code>{dav}</code>. Thunderbird finds your address book the same way.</p>
      <h4>Mail apps (Outlook, Apple Mail, Thunderbird)</h4>
      <p class="sm">Most apps set themselves up when you enter only your email address and password. If an app asks for the servers:</p>
      <dl class="kv"><dt>Incoming (IMAP)</dt><dd><code>{host}</code>, port 993, SSL/TLS</dd><dt>Outgoing (SMTP)</dt><dd><code>{host}</code>, port 587, STARTTLS</dd><dt>User name</dt><dd>your full email address</dd></dl>
    </Section>
  );
}

// ── app passwords (M-04) ──
function AppPasswords() {
  const { me, toast } = useApp();
  const [acct, setAcct] = useState(me.primary);
  const [list, setList] = useState<AppPassword[] | null>(null);
  const [max, setMax] = useState(20); const [enabled, setEnabled] = useState(true);
  const [name, setName] = useState(''); const [busy, setBusy] = useState(false);
  const [made, setMade] = useState<{ name: string; password: string } | null>(null);
  const load = () => api.appPasswords(acct).then((r) => { setList(r.items); setMax(r.max); setEnabled(r.enabled); }).catch((e) => { setList([]); toast(err(e)); });
  useEffect(() => { setList(null); setMade(null); load(); }, [acct]);
  const create = async (e: Event) => {
    e.preventDefault(); setBusy(true);
    try { const r = await api.newAppPassword(acct, name); setMade({ name: r.name, password: r.password }); setName(''); load(); }
    catch (x) { toast(err(x)); } finally { setBusy(false); }
  };
  return (
    <Section title="App passwords" intro="A separate password for each mail app or phone, instead of your mailbox password. If a device is lost, remove its app password: nothing else changes. App passwords work for mail, calendar and contacts apps, not for signing in here.">
      {me.accounts.length > 1 && <label class="field"><span>Mailbox</span>
        <select value={acct} onChange={(e) => setAcct((e.target as HTMLSelectElement).value)}>{me.accounts.map((a) => <option key={a.email} value={a.email}>{a.email}</option>)}</select></label>}
      {made && <div class="set-card" role="status">
        <strong>App password for “{made.name}”</strong>
        <p class="sm">Enter it in the app as the password, with <code>{acct}</code> as the user name. It is shown only now.</p>
        <p><code class="app-pw" style={{ fontSize: '1.25em', userSelect: 'all' }}>{made.password}</code></p>
        <div class="ev-actions"><button class="btn outline" onClick={() => { navigator.clipboard?.writeText(made.password).then(() => toast('Copied'), () => {}); }}>Copy</button>
          <button class="btn ghost" onClick={() => setMade(null)}>Done</button></div>
      </div>}
      {!enabled && <p class="muted sm">Not available on this server yet: use your mailbox password in mail apps for now.</p>}
      {!enabled ? null : list === null ? <SkelRows /> : list.length === 0 ? <p class="muted sm">No app passwords yet.</p> :
        list.map((p) => (
          <div class="set-card acct-row" key={p.id}>
            <div class="grow"><strong>{p.name}</strong><div class="muted sm">Made {new Date(p.created * 1000).toLocaleDateString()}</div></div>
            <button class="btn sm ghost danger-text" onClick={async () => {
              if (!confirm('Remove the app password “' + p.name + '”? Apps using it stop syncing until you give them a new one.')) return;
              try { await api.deleteAppPassword(acct, p.id); toast('App password removed'); load(); } catch (x) { toast(err(x)); }
            }}>Remove</button>
          </div>))}
      {enabled && list !== null && list.length < max && <form class="set-sub" onSubmit={create}>
        <label class="field"><span>New app password for</span><input required maxLength={100} placeholder="e.g. iPhone, Outlook at the office" value={name} onInput={(e) => setName((e.target as HTMLInputElement).value)} /></label>
        <div class="ev-actions"><button class="btn primary" disabled={busy}>{busy ? 'Making…' : 'Make app password'}</button></div>
      </form>}
    </Section>
  );
}

// ── two-step sign-in (M-04) ──
function TwoStep() {
  const { me, toast } = useApp();
  const [acct, setAcct] = useState(me.primary);
  const [st, setSt] = useState<{ enabled: boolean; since: number; recovery_left: number } | null>(null);
  const [setup, setSetup] = useState<{ secret: string; uri: string; qr: string } | null>(null);
  const [codes, setCodes] = useState<string[] | null>(null);
  const [code, setCode] = useState(''); const [busy, setBusy] = useState(false); const [off, setOff] = useState(false);
  const load = () => api.twofa(acct).then(setSt).catch((e) => toast(err(e)));
  useEffect(() => { setSt(null); setSetup(null); setCodes(null); setOff(false); setCode(''); load(); }, [acct]);
  const run = async (fn: () => Promise<void>) => { setBusy(true); try { await fn(); } catch (x) { toast(err(x)); } finally { setBusy(false); } };
  return (
    <Section title="Two-step sign-in" intro="After your password, this app also asks for a code from an authenticator app on your phone (Google Authenticator, Microsoft Authenticator, 2FAS, …). Someone who learns your password still cannot sign in here.">
      {me.accounts.length > 1 && <label class="field"><span>Mailbox</span>
        <select value={acct} onChange={(e) => setAcct((e.target as HTMLSelectElement).value)}>{me.accounts.map((a) => <option key={a.email} value={a.email}>{a.email}</option>)}</select></label>}
      {st === null ? <SkelRows /> : codes ? (
        <div class="set-card" role="status">
          <strong>Two-step sign-in is on. Save these recovery codes</strong>
          <p class="sm">Each works once, if your phone is lost. Keep them somewhere safe (printed, or in a password manager). They are shown only now.</p>
          <pre class="mono" style={{ userSelect: 'all', columns: 2 }}>{codes.join('\n')}</pre>
          <div class="ev-actions"><button class="btn outline" onClick={() => { navigator.clipboard?.writeText(codes.join('\n')).then(() => toast('Copied'), () => {}); }}>Copy</button>
            <button class="btn primary" onClick={() => { setCodes(null); load(); }}>I saved them</button></div>
        </div>
      ) : st.enabled ? (
        <div class="set-card">
          <div class="acct-row"><div class="grow"><strong>On</strong> <span class="pill info">since {new Date(st.since * 1000).toLocaleDateString()}</span>
            <div class="muted sm">{st.recovery_left} recovery code{st.recovery_left === 1 ? '' : 's'} left.</div></div>
            {!off && <button class="btn sm ghost danger-text" onClick={() => setOff(true)}>Turn off</button>}</div>
          {off && <form class="set-sub" onSubmit={(e) => { e.preventDefault(); run(async () => { await api.twofaDisable(acct, code); toast('Two-step sign-in is off'); setOff(false); setCode(''); load(); }); }}>
            <label class="field"><span>Code from the app (or a recovery code) to confirm</span><input inputMode="numeric" autocomplete="one-time-code" required value={code} onInput={(e) => setCode((e.target as HTMLInputElement).value)} /></label>
            <div class="ev-actions"><button class="btn primary" disabled={busy}>Turn off</button><button type="button" class="btn outline" onClick={() => setOff(false)}>Cancel</button></div></form>}
        </div>
      ) : setup ? (
        <form class="set-card" onSubmit={(e) => { e.preventDefault(); run(async () => { const r = await api.twofaConfirm(acct, code); setCodes(r.recovery); setSetup(null); setCode(''); }); }}>
          <strong>1. Scan this with your authenticator app</strong>
          {setup.qr ? <div class="qr" style={{ width: 200, background: '#fff', padding: 8, borderRadius: 8 }} dangerouslySetInnerHTML={{ __html: setup.qr }} /> : null}
          <p class="sm">Or enter this key by hand: <code style={{ userSelect: 'all' }}>{setup.secret}</code> (time-based). On this phone: <a href={setup.uri}>open in an authenticator app</a>.</p>
          <strong>2. Enter the 6-digit code it shows</strong>
          <label class="field"><span>Code</span><input inputMode="numeric" autocomplete="one-time-code" required maxLength={6} value={code} onInput={(e) => setCode((e.target as HTMLInputElement).value)} /></label>
          <div class="ev-actions"><button class="btn primary" disabled={busy}>Turn on</button><button type="button" class="btn outline" onClick={() => setSetup(null)}>Cancel</button></div>
        </form>
      ) : (
        <div class="set-card"><div class="acct-row"><div class="grow"><strong>Off</strong><div class="muted sm">Only your password protects this mailbox here.</div></div>
          <button class="btn primary" disabled={busy} onClick={() => run(async () => { setSetup(await api.twofaStart(acct)); setCode(''); })}>Turn on</button></div>
          <p class="muted sm">Phones and mail programs keep using your mailbox password (or an app password): they are not asked for codes. The older app at /app cannot ask for a code: use this app once it is on.</p></div>
      )}
    </Section>
  );
}

// ── quarantine (M-01) ──
function Quarantine() {
  const { me, toast } = useApp();
  const [acct, setAcct] = useState(me.primary);
  const [list, setList] = useState<QuarantineItem[] | null>(null);
  const [open, setOpen] = useState<number | null>(null);
  const load = () => api.quarantine(acct).then((r) => setList(r.items)).catch((e) => { setList([]); toast(err(e)); });
  useEffect(() => { setList(null); load(); }, [acct]);
  return (
    <Section title="Quarantine" intro="Mail sent to you that the server refused as spam. The sender was told; a copy is kept here for two weeks. If something you expected is here, deliver it to your inbox.">
      {me.accounts.length > 1 && <label class="field"><span>Mailbox</span>
        <select value={acct} onChange={(e) => setAcct((e.target as HTMLSelectElement).value)}>{me.accounts.map((a) => <option key={a.email} value={a.email}>{a.email}</option>)}</select></label>}
      {list === null ? <SkelRows /> : list.length === 0 ? <p class="muted sm">Nothing in the quarantine.</p> :
        list.map((m) => (
          <div class="set-card" key={m.id}>
            <div class="acct-row">
              <div class="grow" style={{ minWidth: 0 }}>
                <strong>{m.subject || '(no subject)'}</strong>
                <div class="muted sm">{m.sender || 'unknown sender'} · {new Date(m.ts * 1000).toLocaleString()}</div>
              </div>
              {m.release_req ? <span class="pill info">Delivering…</span> : <button class="btn sm outline" onClick={async () => {
                if (!confirm('Deliver “' + (m.subject || 'this message') + '” to your inbox? Only do this if you trust the sender.')) return;
                try { await api.releaseQuarantine(acct, m.id); toast('It will be in your inbox within a minute'); load(); } catch (x) { toast(err(x)); }
              }}>Deliver to inbox</button>}
            </div>
            <button class="btn sm ghost" onClick={() => setOpen(open === m.id ? null : m.id)}>{open === m.id ? 'Hide text' : 'Show text'}</button>
            {open === m.id && <p class="sm" style={{ whiteSpace: 'pre-wrap', overflowWrap: 'anywhere' }}>{m.preview || '(no text)'}</p>}
          </div>))}
    </Section>
  );
}

function SkelRows() {
  return <div aria-busy="true" aria-label="Loading">{[0, 1].map((i) => <div class="set-card" key={i}><span class="skel-lines"><i /><i style={{ width: '60%' }} /></span></div>)}</div>;
}
