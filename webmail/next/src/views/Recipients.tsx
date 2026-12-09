// SPDX-License-Identifier: GPL-3.0-or-later
// Recipient field: chips plus suggestions from recent recipients, contacts and the company directory.
import { useEffect, useRef, useState } from 'preact/hooks';
import { api, type Addr } from '../api';
import { Icon } from '../icons';
import { useApp } from '../state';
import { addrName, avatarColor, cx, initials } from '../util';

const EMAIL = /^[^\s@<>(),;:"]+@[^\s@<>(),;:"]+\.[^\s@<>(),;:"]+$/;
let cache: Addr[] | null = null;

/** Everyone we can suggest, loaded once per page. */
export function useAddressBook(): Addr[] {
  const { settings } = useApp();
  const [book, setBook] = useState<Addr[]>(cache || []);
  useEffect(() => {
    if (cache) return;
    Promise.all([api.contacts().catch(() => ({ items: [] })), api.directory().catch(() => ({ items: [] }))]).then(([c, d]) => {
      const seen = new Set<string>();
      const out: Addr[] = [];
      const add = (a: Addr) => { const e = a.email?.toLowerCase(); if (e && !seen.has(e)) { seen.add(e); out.push({ name: a.name || '', email: e }); } };
      (settings.recent || []).forEach(add);
      c.items.forEach((x) => add({ name: x.name, email: x.email }));
      d.items.forEach(add);
      cache = out;
      setBook(out);
    });
  }, []);
  return book;
}

/** Parse pasted text like `Ann <ann@x.org>, bob@y.org; "Lee, K" <k@z.org>`. */
function parse(text: string): Addr[] {
  const out: Addr[] = [];
  const re = /(?:"?([^"<,;]*?)"?\s*<([^>]+)>)|([^\s,;<>]+@[^\s,;<>]+)/g;
  let m: RegExpExecArray | null;
  while ((m = re.exec(text))) {
    const email = (m[2] || m[3]).trim();
    if (EMAIL.test(email)) out.push({ name: (m[1] || '').trim(), email });
  }
  return out;
}

export function RecipientInput({ value, onChange, book, autoFocus, label }: { value: Addr[]; onChange: (v: Addr[]) => void; book: Addr[]; autoFocus?: boolean; label: string }) {
  const [text, setText] = useState('');
  const [active, setActive] = useState(0);
  const input = useRef<HTMLInputElement>(null);
  useEffect(() => { if (autoFocus) input.current?.focus(); }, []);

  const q = text.trim().toLowerCase();
  const have = new Set(value.map((a) => a.email.toLowerCase()));
  const sugg = q.length >= 1 ? book.filter((a) => !have.has(a.email) && (a.email.includes(q) || a.name.toLowerCase().split(/\s+/).some((w) => w.startsWith(q)) || a.name.toLowerCase().startsWith(q))).slice(0, 7) : [];

  const add = (list: Addr[]) => {
    const next = [...value];
    for (const a of list) if (!next.some((x) => x.email.toLowerCase() === a.email.toLowerCase())) next.push(a);
    onChange(next);
    setText(''); setActive(0);
  };
  const commit = () => {
    if (!q) return false;
    if (sugg.length && !EMAIL.test(text.trim())) { add([sugg[Math.min(active, sugg.length - 1)]]); return true; }
    const p = parse(text);
    if (p.length) { add(p); return true; }
    return false;
  };

  return (
    <div class="rcpt" onClick={() => input.current?.focus()}>
      {value.map((a) => (
        <span class={cx('chip', !EMAIL.test(a.email) && 'bad')} key={a.email} title={a.email}>
          <span class="avatar sm" style={{ background: avatarColor(a.email) }}>{initials(a)}</span>
          {addrName(a)}
          <button type="button" aria-label={'Remove ' + a.email} onClick={(e) => { e.stopPropagation(); onChange(value.filter((x) => x !== a)); }}><Icon name="close" size={14} /></button>
        </span>
      ))}
      <div class="rcpt-in">
        <input ref={input} aria-label={label} value={text} autoComplete="off" role="combobox" aria-expanded={sugg.length > 0} aria-autocomplete="list"
          onInput={(e) => { const v = (e.target as HTMLInputElement).value; if (/[,;]\s*$/.test(v) && parse(v).length) add(parse(v)); else setText(v); setActive(0); }}
          onKeyDown={(e) => {
            if ((e.key === 'Enter' || e.key === 'Tab') && q) { if (commit()) e.preventDefault(); }
            else if (e.key === 'Backspace' && !text && value.length) onChange(value.slice(0, -1));
            else if (e.key === 'ArrowDown' && sugg.length) { setActive((active + 1) % sugg.length); e.preventDefault(); }
            else if (e.key === 'ArrowUp' && sugg.length) { setActive((active + sugg.length - 1) % sugg.length); e.preventDefault(); }
            else if (e.key === 'Escape' && text) { setText(''); e.stopPropagation(); }
          }}
          onBlur={() => setTimeout(() => { if (EMAIL.test(text.trim()) || parse(text).length) add(parse(text)); }, 150)}
          onPaste={(e) => { const t = e.clipboardData?.getData('text') || ''; const p = parse(t); if (p.length > 1) { e.preventDefault(); add(p); } }} />
        {sugg.length > 0 && (
          <div class="rcpt-suggest menu" role="listbox">
            {sugg.map((a, i) => (
              <button type="button" role="option" aria-selected={i === active} class={cx('menu-item', i === active && 'on')} key={a.email}
                onMouseDown={(e) => { e.preventDefault(); add([a]); }}>
                <span class="avatar sm" style={{ background: avatarColor(a.email) }}>{initials(a)}</span>
                <span><span>{a.name || a.email}</span>{a.name && <span class="muted sm-block">{a.email}</span>}</span>
              </button>
            ))}
          </div>
        )}
      </div>
    </div>
  );
}
