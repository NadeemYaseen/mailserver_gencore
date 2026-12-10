// SPDX-License-Identifier: GPL-3.0-or-later
// Calendar: day, week and month views over CalDAV (all added accounts), event details, new/edit event with invitations.
import { useCallback, useEffect, useMemo, useRef, useState } from 'preact/hooks';
import { api, ApiError, type Addr, type CalEvent, type CalInfo, type EventIn } from '../api';
import { Icon } from '../icons';
import { useApp } from '../state';
import { addrName, cx } from '../util';
import { RecipientInput, useAddressBook } from './Recipients';
import { locale, t } from '../i18n';

type View = 'day' | 'week' | 'month';
const HOUR = 48; // px per hour in the time grid
const DAY_MS = 86400000;

const sod = (d: Date) => new Date(d.getFullYear(), d.getMonth(), d.getDate());
const addDays = (d: Date, n: number) => { const x = new Date(d); x.setDate(x.getDate() + n); return x; };
const monday = (d: Date) => addDays(sod(d), -((d.getDay() + 6) % 7));
const sameDay = (a: Date, b: Date) => a.getFullYear() === b.getFullYear() && a.getMonth() === b.getMonth() && a.getDate() === b.getDate();
const ymd = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
const hm = (d: Date) => `${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`;
const time = (d: Date) => d.toLocaleTimeString(locale(), { hour: '2-digit', minute: '2-digit' });
/** All-day events: the server stores the day after the last day (iCalendar rule); the app shows the last day. */
const evStart = (e: CalEvent) => (e.allDay ? new Date(e.start + 'T00:00:00') : new Date(e.start));
const evEnd = (e: CalEvent) => (e.allDay ? new Date(new Date(e.end + 'T00:00:00').getTime() - 1) : new Date(e.end));

function range(view: View, at: Date): [Date, Date] {
  if (view === 'day') return [sod(at), addDays(sod(at), 1)];
  if (view === 'week') return [monday(at), addDays(monday(at), 7)];
  const first = new Date(at.getFullYear(), at.getMonth(), 1);
  const start = monday(first);
  return [start, addDays(start, 42)];
}

export function CalendarView() {
  const { toast } = useApp();
  const [view, setView] = useState<View>(() => (matchMedia('(max-width: 760px)').matches ? 'day' : 'week'));
  const [at, setAt] = useState(() => new Date());
  const [cals, setCals] = useState<CalInfo[]>([]);
  const [events, setEvents] = useState<CalEvent[] | null>(null);
  const [hidden, setHidden] = useState<Set<string>>(new Set());
  const [detail, setDetail] = useState<{ ev: CalEvent; x: number; y: number } | null>(null);
  const [edit, setEdit] = useState<{ ev?: CalEvent; start?: Date; allDay?: boolean } | null>(null);
  const [from, to] = range(view, at);

  const load = useCallback(() => {
    api.events(from, to).then((r) => {
      setCals(r.calendars); setEvents(r.events);
      if (r.errors.length) toast('Some calendars could not be loaded: ' + r.errors.join('; '));
    }).catch((e) => { setEvents([]); toast(e instanceof ApiError ? e.message : 'Could not load the calendar'); });
  }, [from.getTime(), to.getTime()]);
  useEffect(() => { load(); }, [load]);

  const shown = (events || []).filter((e) => !hidden.has(e.acct + '/' + e.calendar));
  const step = (n: number) => setAt(view === 'day' ? addDays(at, n) : view === 'week' ? addDays(at, 7 * n) : new Date(at.getFullYear(), at.getMonth() + n, 1));
  const title = view === 'month' ? at.toLocaleDateString(locale(), { month: 'long', year: 'numeric' })
    : view === 'day' ? at.toLocaleDateString(locale(), { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' })
      : `${from.toLocaleDateString(locale(), { month: 'short', day: 'numeric' })} – ${addDays(to, -1).toLocaleDateString(locale(), { month: 'short', day: 'numeric', year: 'numeric' })}`;

  // keys: t today, d/w/m views, n/p (or arrows) step
  useEffect(() => {
    const on = (e: KeyboardEvent) => {
      const t = e.target as HTMLElement;
      if (/^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName) || t.isContentEditable || e.ctrlKey || e.metaKey || e.altKey || edit) return;
      const k = e.key;
      if (k === 't') setAt(new Date());
      else if (k === 'd' || k === 'w' || k === 'm') setView(({ d: 'day', w: 'week', m: 'month' } as const)[k]);
      else if (k === 'n' || k === 'ArrowRight' && !t.closest('input')) step(1);
      else if (k === 'p' || k === 'ArrowLeft' && !t.closest('input')) step(-1);
      else if (k === 'c') setEdit({ start: nextSlot() });
      else return;
      e.preventDefault();
    };
    addEventListener('keydown', on);
    return () => removeEventListener('keydown', on);
  });

  const openEvent = (ev: CalEvent, e: MouseEvent) => {
    const r = (e.currentTarget as HTMLElement).getBoundingClientRect();
    setDetail({ ev, x: Math.min(r.right + 8, innerWidth - 380), y: Math.min(r.top, innerHeight - 320) });
  };

  return (
    <>
      <nav class="folders cal-side" aria-label={t("Calendars")}>
        <button class="btn primary new-ev" onClick={() => setEdit({ start: nextSlot() })}><Icon name="plus" size={18} />{t("New event")}</button>
        <MiniMonth at={at} onPick={(d) => setAt(d)} />
        <div class="folder-group">{t("Calendars")}</div>
        {cals.map((c) => {
          const key = c.acct + '/' + c.name;
          return (
            <label class="cal-item" key={key}>
              <input type="checkbox" checked={!hidden.has(key)} style={{ accentColor: c.color }}
                onChange={() => { const n = new Set(hidden); n.has(key) ? n.delete(key) : n.add(key); setHidden(n); }} />
              <span class="cal-dot" style={{ background: c.color }} />
              <span><strong>{c.displayname || c.name}</strong><span class="muted sm-block">{c.acct}</span></span>
            </label>
          );
        })}
      </nav>
      <main id="main" class="main calendar">
        <div class="cal-bar">
          <button class="btn sm outline" onClick={() => setAt(new Date())}>{t("Today")}</button>
          <button class="icon-btn sm" aria-label={t("Previous")} onClick={() => step(-1)}><Icon name="chevronLeft" /></button>
          <button class="icon-btn sm" aria-label={t("Next")} onClick={() => step(1)}><Icon name="chevronRight" /></button>
          <h1 class="cal-title">{title}</h1>
          <span class="grow" />
          <div class="seg" role="tablist" aria-label={t("View")}>
            {(['day', 'week', 'month'] as View[]).map((v) => (
              <button role="tab" aria-selected={view === v} class={cx(view === v && 'on')} onClick={() => setView(v)} key={v}>{v[0].toUpperCase() + v.slice(1)}</button>
            ))}
          </div>
        </div>
        {events === null && <div class="cal-loading" aria-busy="true" />}
        {events !== null && view !== 'month' && <TimeGrid days={view === 'day' ? [from] : Array.from({ length: 7 }, (_, i) => addDays(from, i))} events={shown}
          onEvent={openEvent} onSlot={(start, allDay) => setEdit({ start, allDay })} />}
        {events !== null && view === 'month' && <MonthGrid from={from} month={at.getMonth()} events={shown} onEvent={openEvent}
          onDay={(d) => { setAt(d); setView('day'); }} onSlot={(d) => setEdit({ start: new Date(d.getFullYear(), d.getMonth(), d.getDate(), 9), allDay: false })} />}
      </main>
      {detail && <EventDetail ev={detail.ev} x={detail.x} y={detail.y} onClose={() => setDetail(null)}
        onEdit={() => { setEdit({ ev: detail.ev }); setDetail(null); }} onDeleted={() => { setDetail(null); load(); }} />}
      {edit && <EventForm init={edit} cals={cals} onClose={() => setEdit(null)} onSaved={() => { setEdit(null); load(); }} />}
    </>
  );
}

function nextSlot() {
  const d = new Date();
  d.setMinutes(d.getMinutes() < 30 ? 30 : 60, 0, 0);
  return d;
}

function MiniMonth({ at, onPick }: { at: Date; onPick: (d: Date) => void }) {
  const [m, setM] = useState(() => new Date(at.getFullYear(), at.getMonth(), 1));
  useEffect(() => setM(new Date(at.getFullYear(), at.getMonth(), 1)), [at.getFullYear(), at.getMonth()]);
  const start = monday(m);
  const today = new Date();
  return (
    <div class="mini-month">
      <div class="mm-head">
        <span>{m.toLocaleDateString(locale(), { month: 'long', year: 'numeric' })}</span>
        <button class="icon-btn sm" aria-label={t("Previous month")} onClick={() => setM(new Date(m.getFullYear(), m.getMonth() - 1, 1))}><Icon name="chevronLeft" size={16} /></button>
        <button class="icon-btn sm" aria-label={t("Next month")} onClick={() => setM(new Date(m.getFullYear(), m.getMonth() + 1, 1))}><Icon name="chevronRight" size={16} /></button>
      </div>
      <div class="mm-grid">
        {['M', 'T', 'W', 'T', 'F', 'S', 'S'].map((d, i) => <span class="mm-dow" key={i}>{d}</span>)}
        {Array.from({ length: 42 }, (_, i) => addDays(start, i)).map((d) => (
          <button key={+d} class={cx('mm-day', d.getMonth() !== m.getMonth() && 'out', sameDay(d, today) && 'today', sameDay(d, at) && 'sel')}
            onClick={() => onPick(d)} aria-label={d.getDate() + ' ' + d.toLocaleDateString(locale(), { weekday: 'long', month: 'long', year: 'numeric' })}>{d.getDate()}</button>
        ))}
      </div>
    </div>
  );
}

/** Lay out overlapping timed events side by side. */
function columns(evs: CalEvent[], day: Date) {
  const s0 = day.getTime(), s1 = s0 + DAY_MS;
  const items = evs.map((e) => ({ e, a: Math.max(evStart(e).getTime(), s0), b: Math.min(Math.max(evEnd(e).getTime(), evStart(e).getTime() + 15 * 60000), s1) }))
    .sort((x, y) => x.a - y.a || y.b - x.b);
  const out: { e: CalEvent; top: number; height: number; col: number; cols: number }[] = [];
  let group: typeof out = [], groupEnd = 0, colEnds: number[] = [];
  const flush = () => { const n = colEnds.length; group.forEach((g) => (g.cols = n)); out.push(...group); group = []; colEnds = []; };
  for (const it of items) {
    if (it.a >= groupEnd && group.length) flush();
    let col = colEnds.findIndex((end) => end <= it.a);
    if (col < 0) { col = colEnds.length; colEnds.push(it.b); } else colEnds[col] = it.b;
    groupEnd = Math.max(groupEnd, it.b);
    group.push({ e: it.e, top: ((it.a - s0) / 3600000) * HOUR, height: Math.max(20, ((it.b - it.a) / 3600000) * HOUR - 2), col, cols: 1 });
  }
  flush();
  return out;
}

function TimeGrid({ days, events, onEvent, onSlot }: { days: Date[]; events: CalEvent[]; onEvent: (e: CalEvent, m: MouseEvent) => void; onSlot: (d: Date, allDay: boolean) => void }) {
  const scroller = useRef<HTMLDivElement>(null);
  const [now, setNow] = useState(new Date());
  useEffect(() => { if (scroller.current) scroller.current.scrollTop = HOUR * 7.5; }, [days.length]);
  useEffect(() => { const t = setInterval(() => setNow(new Date()), 60000); return () => clearInterval(t); }, []);
  const allDay = (d: Date) => events.filter((e) => (e.allDay || evEnd(e).getTime() - evStart(e).getTime() >= DAY_MS) && evStart(e) < addDays(d, 1) && evEnd(e) >= d);
  const timed = (d: Date) => events.filter((e) => !e.allDay && evEnd(e).getTime() - evStart(e).getTime() < DAY_MS && evStart(e) < addDays(d, 1) && evEnd(e) > d);
  const cols = `56px repeat(${days.length}, minmax(0, 1fr))`;
  return (
    <div class="tgrid">
      <div class="tg-head" style={{ gridTemplateColumns: cols }}>
        <span />
        {days.map((d) => (
          <div class={cx('tg-day', sameDay(d, now) && 'today')} key={+d}>
            <span class="tg-dow">{d.toLocaleDateString(locale(), { weekday: 'short' })}</span>
            <span class="tg-num">{d.getDate()}</span>
          </div>
        ))}
        <span class="tg-allday-l muted">{t("all day")}</span>
        {days.map((d) => (
          <div class="tg-allday" key={+d} onClick={(e) => { if (e.target === e.currentTarget) onSlot(d, true); }}>
            {allDay(d).map((e) => <button class="ev chip-ev" style={{ '--c': e.color } as any} key={e.uid + e.start} onClick={(m) => onEvent(e, m)}>{e.title}</button>)}
          </div>
        ))}
      </div>
      <div class="tg-scroll" ref={scroller}>
        <div class="tg-body" style={{ gridTemplateColumns: cols, height: HOUR * 24 + 'px' }}>
          <div class="tg-hours">{Array.from({ length: 24 }, (_, h) => <span style={{ top: h * HOUR + 'px' }} key={h}>{h ? String(h).padStart(2, '0') + ':00' : ''}</span>)}</div>
          {days.map((d) => (
            <div class="tg-col" key={+d} onClick={(e) => {
              if (e.target !== e.currentTarget) return;
              const y = e.offsetY; const mins = Math.floor((y / HOUR) * 2) * 30;
              onSlot(new Date(d.getFullYear(), d.getMonth(), d.getDate(), 0, mins), false);
            }}>
              {columns(timed(d), d).map(({ e, top, height, col, cols: n }) => (
                <button class={cx('ev', height < 40 && 'short')} key={e.uid + e.start} onClick={(m) => onEvent(e, m)}
                  style={{ top: top + 'px', height: height + 'px', left: `calc(${(col / n) * 100}% + 2px)`, width: `calc(${100 / n}% - 4px)`, '--c': e.color } as any}>
                  <strong>{e.title}</strong>
                  <span>{time(evStart(e))}–{time(evEnd(e))}{e.location ? ' · ' + e.location : ''}</span>
                </button>
              ))}
              {sameDay(d, now) && <div class="now-line" style={{ top: ((now.getHours() * 60 + now.getMinutes()) / 60) * HOUR + 'px' }} />}
            </div>
          ))}
        </div>
      </div>
    </div>
  );
}

function MonthGrid({ from, month, events, onEvent, onDay, onSlot }: { from: Date; month: number; events: CalEvent[]; onEvent: (e: CalEvent, m: MouseEvent) => void; onDay: (d: Date) => void; onSlot: (d: Date) => void }) {
  const today = new Date();
  const days = Array.from({ length: 42 }, (_, i) => addDays(from, i));
  return (
    <div class="mgrid">
      {['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].map((d) => <div class="mg-dow" key={d}>{d}</div>)}
      {days.map((d) => {
        const evs = events.filter((e) => evStart(e) < addDays(d, 1) && evEnd(e) >= d).sort((a, b) => +evStart(a) - +evStart(b));
        return (
          <div class={cx('mg-cell', d.getMonth() !== month && 'out')} key={+d} onClick={(e) => { if (e.target === e.currentTarget) onSlot(d); }}>
            <button class={cx('mg-num', sameDay(d, today) && 'today')} onClick={() => onDay(d)}>{d.getDate()}</button>
            {evs.slice(0, 3).map((e) => (
              <button class={cx('ev mg-ev', e.allDay && 'chip-ev')} style={{ '--c': e.color } as any} key={e.uid + e.start} onClick={(m) => onEvent(e, m)}>
                {!e.allDay && <span class="mg-t">{time(evStart(e))}</span>}{e.title}
              </button>
            ))}
            {evs.length > 3 && <button class="mg-more" onClick={() => onDay(d)}>+{evs.length - 3} more</button>}
          </div>
        );
      })}
    </div>
  );
}

const STATUS: Record<string, string> = { ACCEPTED: 'Accepted', TENTATIVE: 'Maybe', DECLINED: 'Declined', 'NEEDS-ACTION': 'No reply yet' };

function EventDetail({ ev, x, y, onClose, onEdit, onDeleted }: { ev: CalEvent; x: number; y: number; onClose: () => void; onEdit: () => void; onDeleted: () => void }) {
  const { toast } = useApp();
  const mine = !ev.organizer || ev.organizer.email.toLowerCase() === ev.acct.toLowerCase();
  useEffect(() => {
    const on = (e: KeyboardEvent) => e.key === 'Escape' && onClose();
    addEventListener('keydown', on);
    return () => removeEventListener('keydown', on);
  }, []);
  const del = async () => {
    const msg = ev.recurring ? t('Delete every occurrence of this repeating event?') : t('Delete this event?');
    if (!confirm(msg + (mine && ev.attendees.length ? ' Attendees will be told it is cancelled.' : ''))) return;
    try { await api.deleteEvent({ acct: ev.acct, calendar: ev.calendar, href: ev.href, notify: true }); toast('Event deleted'); onDeleted(); }
    catch (e) { toast(e instanceof ApiError ? e.message : 'Could not delete'); }
  };
  const s = evStart(ev), e = evEnd(ev);
  const when = ev.allDay
    ? (sameDay(s, e) ? s.toLocaleDateString(locale(), { weekday: 'long', month: 'long', day: 'numeric' }) : `${s.toLocaleDateString()} – ${e.toLocaleDateString()}`) + ' · all day'
    : `${s.toLocaleDateString(locale(), { weekday: 'long', month: 'long', day: 'numeric' })} · ${time(s)}–${time(e)}`;
  return (
    <>
      <div class="menu-scrim" onClick={onClose} />
      <div class="ev-detail" role="dialog" aria-label={ev.title} style={{ left: Math.max(8, x) + 'px', top: Math.max(72, y) + 'px' }}>
        <div class="evd-bar">
          {mine && <button class="icon-btn sm" aria-label={t("Edit")} title={t("Edit")} onClick={onEdit}><Icon name="pencil" size={18} /></button>}
          <button class="icon-btn sm" aria-label={t("Delete")} title={t("Delete")} onClick={del}><Icon name="trash" size={18} /></button>
          <button class="icon-btn sm" aria-label={t("Close")} onClick={onClose}><Icon name="close" size={18} /></button>
        </div>
        <div class="evd-title"><span class="cal-dot" style={{ background: ev.color }} /><h2>{ev.title}</h2></div>
        <div class="evd-row muted">{when}{ev.recurring && <> · repeats {ev.repeat !== 'none' && ev.repeat !== 'custom' ? ev.repeat : ''}</>}</div>
        {ev.location && <div class="evd-row"><Icon name="tag" size={16} />{/^https?:\/\//.test(ev.location) ? <a href={ev.location} target="_blank" rel="noopener noreferrer">{ev.location}</a> : ev.location}</div>}
        {ev.reminder != null && <div class="evd-row"><Icon name="bell" size={16} />{ev.reminder} minutes before</div>}
        {ev.organizer && !mine && <div class="evd-row"><Icon name="user" size={16} />Organised by {ev.organizer.name || ev.organizer.email}</div>}
        {ev.attendees.length > 0 && (
          <div class="evd-row evd-att"><Icon name="people" size={16} />
            <div>{ev.attendees.map((a) => <div key={a.email}>{a.name || a.email} <span class="muted">· {STATUS[a.status] || a.status}</span></div>)}</div>
          </div>
        )}
        {ev.description && <div class="evd-desc">{ev.description}</div>}
        <div class="evd-row muted sm">{ev.acct}</div>
      </div>
    </>
  );
}

const REMINDERS: [string, number | null][] = [['No reminder', null], ['At start', 0], ['5 minutes before', 5], ['15 minutes before', 15], ['30 minutes before', 30], ['1 hour before', 60], ['1 day before', 1440]];

function EventForm({ init, cals, onClose, onSaved }: { init: { ev?: CalEvent; start?: Date; allDay?: boolean }; cals: CalInfo[]; onClose: () => void; onSaved: () => void }) {
  const { me, toast } = useApp();
  const book = useAddressBook();
  const ev = init.ev;
  const s0 = ev ? evStart(ev) : init.start || nextSlot();
  const e0 = ev ? evEnd(ev) : new Date(s0.getTime() + (init.allDay ? 0 : 30 * 60000));
  const [title, setTitle] = useState(ev?.title === '(no title)' ? '' : ev?.title || '');
  const [allDay, setAllDay] = useState(ev ? ev.allDay : !!init.allDay);
  const [sd, setSd] = useState(ymd(s0)); const [st, setSt] = useState(hm(s0));
  const [ed, setEd] = useState(ymd(e0)); const [et, setEt] = useState(hm(e0));
  const [repeat, setRepeat] = useState(ev?.repeat && ev.repeat !== 'custom' ? ev.repeat : 'none');
  const [until, setUntil] = useState(ev?.repeatUntil || '');
  const [reminder, setReminder] = useState<number | null>(ev ? ev.reminder : 15);
  const [location, setLocation] = useState(ev?.location || '');
  const [people, setPeople] = useState<Addr[]>(ev?.attendees.map((a) => ({ name: a.name, email: a.email })) || []);
  const [notes, setNotes] = useState(ev?.description || '');
  const [cal, setCal] = useState(ev ? ev.acct + '/' + ev.calendar : cals[0] ? cals[0].acct + '/' + cals[0].name : me.primary + '/calendar');
  const [busy, setBusy] = useState(false);
  const first = useRef<HTMLInputElement>(null);
  useEffect(() => { first.current?.focus(); }, []);

  const save = async (e: Event) => {
    e.preventDefault();
    let start: string, end: string;
    if (allDay) {
      start = sd;
      end = ymd(addDays(new Date(ed + 'T00:00:00'), 1));
      if (ed < sd) return toast('The event ends before it starts.');
    } else {
      const a = new Date(`${sd}T${st}`), b = new Date(`${ed}T${et}`);
      if (isNaN(+a) || isNaN(+b)) return toast('Check the start and end.');
      if (b <= a) return toast('The event ends before it starts.');
      start = a.toISOString(); end = b.toISOString();
    }
    const [acct, ...rest] = cal.split('/');
    const body: EventIn = { title: title.trim(), allDay, start, end, location, description: notes, repeat, repeatUntil: repeat !== 'none' && until ? until : null, reminder, attendees: people.map((p) => ({ email: p.email, name: p.name })) };
    if (ev?.recurring && ev.repeat !== 'none') {
      // an occurrence of a repeating event: change the series' details, keep its times unless the user changed them
      const moved = ev.allDay !== allDay || +evStart(ev) !== +new Date(allDay ? sd + 'T00:00:00' : `${sd}T${st}`);
      if (!moved) body.keepTimes = true;
    }
    setBusy(true);
    try {
      await api.saveEvent({ acct, calendar: rest.join('/') || 'calendar', href: ev?.href, etag: ev?.etag, event: body, notify: true });
      toast(people.length ? (ev ? t('Saved. Attendees get the update.') : t('Saved. Invitations sent.')) : 'Event saved');
      onSaved();
    } catch (x) { toast(x instanceof ApiError ? x.message : 'Could not save'); setBusy(false); }
  };

  return (
    <div class="modal-scrim" onMouseDown={(e) => { if (e.target === e.currentTarget) onClose(); }}>
      <form class="modal ev-form" role="dialog" aria-modal="true" aria-label={ev ? t('Edit event') : t('New event')} onSubmit={save}
        onKeyDown={(e) => { if (e.key === 'Escape' && !(e.target as HTMLElement).closest('.rcpt-suggest')) onClose(); }}>
        <div class="modal-head"><h2>{ev ? t('Edit event') : t('New event')}</h2><button type="button" class="icon-btn" aria-label={t("Close")} onClick={onClose}><Icon name="close" /></button></div>
        <label class="field"><span>{t("Title")}</span><input ref={first} value={title} onInput={(e) => setTitle((e.target as HTMLInputElement).value)} placeholder={t("Add a title")} /></label>
        <label class="check"><input type="checkbox" checked={allDay} onChange={(e) => setAllDay((e.target as HTMLInputElement).checked)} /><span>{t("All day")}</span></label>
        <div class="ev-when">
          <label class="field"><span>{t("Start")}</span><span class="ev-dt"><input type="date" value={sd} onInput={(e) => { const v = (e.target as HTMLInputElement).value; if (ed < v || ed === sd) setEd(v); setSd(v); }} required />
            {!allDay && <input type="time" value={st} onInput={(e) => {
              const v = (e.target as HTMLInputElement).value;
              const dur = new Date(`${ed}T${et}`).getTime() - new Date(`${sd}T${st}`).getTime();
              setSt(v);
              const nb = new Date(new Date(`${sd}T${v}`).getTime() + (dur > 0 ? dur : 1800000));
              if (!isNaN(+nb)) { setEd(ymd(nb)); setEt(hm(nb)); }
            }} required />}</span></label>
          <label class="field"><span>{t("End")}</span><span class="ev-dt"><input type="date" value={ed} min={sd} onInput={(e) => setEd((e.target as HTMLInputElement).value)} required />
            {!allDay && <input type="time" value={et} onInput={(e) => setEt((e.target as HTMLInputElement).value)} required />}</span></label>
        </div>
        <div class="ev-row2">
          <label class="field"><span>{t("Repeat")}</span>
            <select value={repeat} onChange={(e) => setRepeat((e.target as HTMLSelectElement).value)}>
              <option value="none">{t("Does not repeat")}</option><option value="daily">{t("Every day")}</option><option value="weekly">{t("Every week")}</option>
              <option value="monthly">{t("Every month")}</option><option value="yearly">{t("Every year")}</option>
            </select></label>
          {repeat !== 'none' && <label class="field"><span>{t("Until")}</span><input type="date" value={until} min={sd} onInput={(e) => setUntil((e.target as HTMLInputElement).value)} /></label>}
          <label class="field"><span>{t("Reminder")}</span>
            <select value={String(reminder)} onChange={(e) => { const v = (e.target as HTMLSelectElement).value; setReminder(v === 'null' ? null : +v); }}>
              {REMINDERS.map(([l, v]) => <option value={String(v)} key={l}>{l}</option>)}
            </select></label>
          {cals.length > 1 && !ev && <label class="field"><span>{t("Calendar")}</span>
            <select value={cal} onChange={(e) => setCal((e.target as HTMLSelectElement).value)}>
              {cals.map((c) => <option value={c.acct + '/' + c.name} key={c.acct + c.name}>{(c.displayname || c.name) + ' · ' + c.acct}</option>)}
            </select></label>}
        </div>
        <label class="field"><span>{t("Location")}</span><input value={location} onInput={(e) => setLocation((e.target as HTMLInputElement).value)} placeholder={t("Meeting room, address or link")} /></label>
        <div class="field"><span>{t("Invite people")}</span><div class="ev-people"><RecipientInput value={people} onChange={setPeople} book={book} label={t("Invite people")} /></div>
          {people.length > 0 && <span class="muted note">They get an invitation by email{ev ? ' (or an update)' : ''}.</span>}</div>
        <label class="field"><span>{t("Notes")}</span><textarea rows={3} value={notes} onInput={(e) => setNotes((e.target as HTMLTextAreaElement).value)} /></label>
        <div class="ev-actions"><button class="btn primary" disabled={busy}>{busy ? t('Saving…') : t('Save')}</button><button type="button" class="btn outline" onClick={onClose}>{t("Cancel")}</button></div>
      </form>
    </div>
  );
}

/** Invitation card in the reading pane: accept / maybe / decline, or apply a reply / cancellation to the calendar. */
export function InviteCard({ acct, folder, uid, invite }: { acct: string; folder: string; uid: number; invite: any }) {
  const { toast } = useApp();
  const [status, setStatus] = useState<string | null>(invite.myStatus);
  const [done, setDone] = useState(false);
  const respond = async (r: string) => {
    try {
      await api.respondInvite(acct, folder, uid, r);
      if (r === 'REMOVE') { setDone(true); toast('Removed from your calendar'); }
      else if (r === 'APPLY') { setDone(true); toast('Calendar updated'); }
      else { setStatus(r); toast(r === 'ACCEPTED' ? 'Accepted. It is in your calendar.' : r === 'TENTATIVE' ? t('Answered: maybe') : t('Declined')); }
    } catch (e) { toast(e instanceof ApiError ? e.message : 'Could not answer'); }
  };
  const s = invite.allDay ? new Date(invite.start + 'T00:00:00') : new Date(invite.start);
  const e = invite.allDay ? new Date(new Date(invite.end + 'T00:00:00').getTime() - 1) : new Date(invite.end);
  const when = invite.allDay ? s.toLocaleDateString(locale(), { weekday: 'long', month: 'long', day: 'numeric' }) + ' · all day'
    : `${s.toLocaleDateString(locale(), { weekday: 'long', month: 'long', day: 'numeric' })} · ${time(s)}–${time(e)}`;
  const people = useMemo(() => (invite.attendees || []).map((a: any) => a.name || a.email).join(', '), [invite]);
  return (
    <div class="invite">
      <div class="inv-date"><span>{s.toLocaleDateString(locale(), { month: 'short' })}</span><strong>{s.getDate()}</strong></div>
      <div class="inv-main">
        <div class="inv-kind muted">{invite.method === 'CANCEL' ? 'Cancelled' : invite.method === 'REPLY' ? t('Reply to your invitation') : t('Invitation')}</div>
        <strong>{invite.title}</strong>
        <div class="muted">{when}{invite.location ? ' · ' + invite.location : ''}</div>
        {people && <div class="muted sm">{invite.organizer ? 'From ' + (invite.organizer.name || invite.organizer.email) + ' · ' : ''}{people}</div>}
        {invite.method === 'REQUEST' && (
          <div class="inv-actions" role="group" aria-label={t("Your answer")}>
            {[['ACCEPTED', 'Yes'], ['TENTATIVE', 'Maybe'], ['DECLINED', 'No']].map(([r, l]) => (
              <button class={cx('btn sm', status === r ? 'primary' : 'outline')} aria-pressed={status === r} onClick={() => respond(r)} key={r}>{l}</button>
            ))}
          </div>
        )}
        {invite.method === 'CANCEL' && !done && <div class="inv-actions"><button class="btn sm outline" onClick={() => respond('REMOVE')}>{t("Remove from calendar")}</button></div>}
        {invite.method === 'REPLY' && !done && invite.from && (
          <div class="inv-actions"><span>{addrName(invite.from)}: {STATUS[invite.from.status] || invite.from.status}</span><button class="btn sm outline" onClick={() => respond('APPLY')}>{t("Update my calendar")}</button></div>
        )}
      </div>
    </div>
  );
}
