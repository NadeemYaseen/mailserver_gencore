// SPDX-License-Identifier: GPL-3.0-or-later
// People: personal contacts (CardDAV) and the company directory.
import { Fragment } from 'preact';
import { useEffect, useMemo, useState } from 'preact/hooks';
import { api, ApiError, type Account, type Contact, type ContactIn } from '../api';
import { Icon } from '../icons';
import { useApp } from '../state';
import { avatarColor, cx, initials } from '../util';
import { t } from '../i18n';

type Tab = 'contacts' | 'directory';
const EMPTY: ContactIn = { name: '', email: '', company: '', title: '', phone: '', notes: '' };

export function PeopleView() {
  const { me, toast } = useApp();
  const [tab, setTab] = useState<Tab>('contacts');
  const [contacts, setContacts] = useState<Contact[] | null>(null);
  const [dir, setDir] = useState<Account[] | null>(null);
  const [q, setQ] = useState('');
  const [sel, setSel] = useState<string | null>(null);
  const [edit, setEdit] = useState<{ id?: string; c: ContactIn } | null>(null);

  const load = () => api.contacts().then((r) => setContacts(r.items)).catch((e) => { setContacts([]); toast(e instanceof ApiError ? e.message : 'Could not load contacts'); });
  useEffect(() => { load(); api.directory().then((r) => setDir(r.items)).catch(() => setDir([])); }, []);

  const list = useMemo(() => {
    const src: { id: string; name: string; email: string; sub: string }[] = tab === 'contacts'
      ? (contacts || []).map((c) => ({ id: c.id, name: c.name, email: c.email, sub: [c.title, c.company].filter(Boolean).join(' · ') }))
      : (dir || []).map((d) => ({ id: d.email, name: d.name, email: d.email, sub: d.email }));
    const t = q.trim().toLowerCase();
    return src.filter((x) => !t || (x.name + ' ' + x.email + ' ' + x.sub).toLowerCase().includes(t))
      .sort((a, b) => (a.name || a.email).localeCompare(b.name || b.email));
  }, [tab, contacts, dir, q]);

  const current = tab === 'contacts' ? contacts?.find((c) => c.id === sel) : undefined;
  const currentDir = tab === 'directory' ? dir?.find((d) => d.email === sel) : undefined;
  const mail = (email: string, name: string) => dispatchEvent(new CustomEvent('gc-compose', { detail: { acct: me.primary, to: [{ name, email }] } }));

  const save = async (e: Event) => {
    e.preventDefault();
    if (!edit) return;
    const c = { ...edit.c, name: edit.c.name.trim(), email: edit.c.email.trim() };
    if (!c.name && !c.email) return toast('Add a name or an email address.');
    try {
      if (edit.id) { await api.updateContact(edit.id, c); toast('Contact saved'); }
      else { const r = await api.addContact(c); setSel(r.id); toast('Contact added'); }
      setEdit(null); load();
    } catch (x) { toast(x instanceof ApiError ? x.message : 'Could not save'); }
  };
  const remove = async (c: Contact) => {
    if (!confirm(`Delete ${c.name || c.email} from your contacts?`)) return;
    try { await api.deleteContact(c.id); setSel(null); toast('Contact deleted'); load(); } catch (x) { toast(x instanceof ApiError ? x.message : 'Could not delete'); }
  };
  const addFromDir = async (d: Account) => {
    try { await api.addContact({ ...EMPTY, name: d.name, email: d.email }); toast('Added to your contacts'); load(); } catch (x) { toast(x instanceof ApiError ? x.message : 'Could not add'); }
  };

  const loading = tab === 'contacts' ? contacts === null : dir === null;
  return (
    <>
      <nav class="folders" aria-label={t("People")}>
        <button class="btn primary new-ev" onClick={() => setEdit({ c: { ...EMPTY } })}><Icon name="plus" size={18} />{t("New contact")}</button>
        <div class="folder-list">
          <button class={cx('folder', tab === 'contacts' && 'on')} onClick={() => { setTab('contacts'); setSel(null); }}><Icon name="user" /><span class="f-l">{t("Contacts")}</span><span class="f-n">{contacts?.length || ''}</span></button>
          <button class={cx('folder', tab === 'directory' && 'on')} onClick={() => { setTab('directory'); setSel(null); }}><Icon name="people" /><span class="f-l">{t("Company directory")}</span><span class="f-n">{dir?.length || ''}</span></button>
        </div>
      </nav>
      <main id="main" class={cx('main mail with-pane people', sel && 'reading')}>
        <div class="list-col">
          <h1 class="sr-only">{tab === 'contacts' ? t('Contacts') : t('Company directory')}</h1>
          <div class="toolbar"><div class="people-search"><Icon name="search" size={18} /><input type="search" placeholder={tab === 'contacts' ? t('Search contacts') : t('Search the directory')} aria-label={t("Search people")} value={q} onInput={(e) => setQ((e.target as HTMLInputElement).value)} /></div></div>
          <ul class="msg-list people-list">
            {loading && [0, 1, 2, 3].map((i) => <li class="msg-row skel" key={i}><span class="avatar skel-c" /><span class="skel-lines"><i /><i /></span></li>)}
            {!loading && !list.length && <li class="empty"><Icon name={tab === 'contacts' ? 'user' : 'people'} size={40} /><p class="muted">{q ? 'Nobody matches.' : tab === 'contacts' ? t('No contacts yet. People you write to are suggested anyway.') : t('The directory is empty.')}</p></li>}
            {list.map((x) => (
              <li key={x.id}><button class={cx('person', sel === x.id && 'open')} aria-current={sel === x.id ? 'true' : undefined} onClick={() => setSel(x.id)}>
                <span class="avatar" style={{ background: avatarColor(x.email || x.name) }} aria-hidden="true">{initials({ name: x.name, email: x.email })}</span>
                <span class="p-main"><strong>{x.name || x.email}</strong><span class="muted">{tab === 'contacts' ? x.email || x.sub : x.sub}</span></span>
              </button></li>
            ))}
          </ul>
        </div>
        <section class="read-col" aria-label={t("Details")}>
          {current && <ContactCard name={current.name} email={current.email} rows={[['Job title', current.title], ['Company', current.company], ['Phone', current.phone], ['Notes', current.notes]]}
            onBack={() => setSel(null)} onMail={() => mail(current.email, current.name)}
            actions={<><button class="btn outline" onClick={() => setEdit({ id: current.id, c: { name: current.name, email: current.email, company: current.company, title: current.title, phone: current.phone, notes: current.notes } })}><Icon name="pencil" size={18} />{t("Edit")}</button>
              <button class="btn ghost danger-text" onClick={() => remove(current)}><Icon name="trash" size={18} />{t("Delete")}</button></>} />}
          {currentDir && <ContactCard name={currentDir.name} email={currentDir.email} rows={[]} onBack={() => setSel(null)} onMail={() => mail(currentDir.email, currentDir.name)}
            actions={!contacts?.some((c) => c.email.toLowerCase() === currentDir.email.toLowerCase()) ? <button class="btn outline" onClick={() => addFromDir(currentDir)}><Icon name="plus" size={18} />{t("Add to contacts")}</button> : <span class="muted">{t("In your contacts")}</span>} />}
          {!current && !currentDir && <div class="empty"><Icon name="people" size={40} /><p class="muted">{t("Select someone to see their details")}</p></div>}
        </section>
      </main>
      {edit && (
        <div class="modal-scrim" onMouseDown={(e) => { if (e.target === e.currentTarget) setEdit(null); }}>
          <form class="modal ev-form" role="dialog" aria-modal="true" aria-label={edit.id ? t('Edit contact') : t('New contact')} onSubmit={save} onKeyDown={(e) => e.key === 'Escape' && setEdit(null)}>
            <div class="modal-head"><h2>{edit.id ? t('Edit contact') : t('New contact')}</h2><button type="button" class="icon-btn" aria-label={t("Close")} onClick={() => setEdit(null)}><Icon name="close" /></button></div>
            {(['name', 'email', 'phone', 'title', 'company'] as const).map((k) => (
              <label class="field" key={k}><span>{{ name: 'Name', email: 'Email', phone: 'Phone', title: 'Job title', company: 'Company' }[k]}</span>
                <input type={k === 'email' ? 'email' : k === 'phone' ? 'tel' : 'text'} value={edit.c[k]} autoFocus={k === 'name'}
                  onInput={(e) => setEdit({ ...edit, c: { ...edit.c, [k]: (e.target as HTMLInputElement).value } })} /></label>
            ))}
            <label class="field"><span>{t("Notes")}</span><textarea rows={3} value={edit.c.notes} onInput={(e) => setEdit({ ...edit, c: { ...edit.c, notes: (e.target as HTMLTextAreaElement).value } })} /></label>
            <div class="ev-actions"><button class="btn primary">{t("Save")}</button><button type="button" class="btn outline" onClick={() => setEdit(null)}>{t("Cancel")}</button></div>
          </form>
        </div>
      )}
    </>
  );
}

function ContactCard({ name, email, rows, actions, onMail, onBack }: { name: string; email: string; rows: [string, string][]; actions: any; onMail: () => void; onBack: () => void }) {
  return (
    <div class="reader">
      <div class="reader-bar"><button class="icon-btn back" aria-label={t("Back")} onClick={onBack}><Icon name="back" /></button></div>
      <div class="reader-scroll contact-card">
        <span class="avatar xl" style={{ background: avatarColor(email || name) }}>{initials({ name, email })}</span>
        <h1 class="subject">{name || email}</h1>
        {email && <a class="c-mail" href={'mailto:' + email} onClick={(e) => { e.preventDefault(); onMail(); }}>{email}</a>}
        <div class="contact-actions">{email && <button class="btn primary" onClick={onMail}><Icon name="mail" size={18} />{t("Send email")}</button>}{actions}</div>
        <dl class="kv">{rows.filter(([, v]) => v).map(([k, v]) => <Fragment key={k}><dt>{k}</dt><dd>{k === 'Phone' ? <a href={'tel:' + v.replace(/\s/g, '')}>{v}</a> : v}</dd></Fragment>)}</dl>
      </div>
    </div>
  );
}
