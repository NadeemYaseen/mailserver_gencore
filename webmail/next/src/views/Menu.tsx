// SPDX-License-Identifier: GPL-3.0-or-later
// Small dropdown menu: an icon button that opens a list. Closes on outside click, Escape, or after a choice.
import type { ComponentChildren } from 'preact';
import { createContext } from 'preact';
import { useContext, useEffect, useRef, useState } from 'preact/hooks';
import { Icon } from '../icons';
import { cx } from '../util';

const Close = createContext<() => void>(() => {});

export function Menu({ label, icon, children, align = 'left', button }: { label: string; icon?: string; children: ComponentChildren; align?: 'left' | 'right'; button?: ComponentChildren }) {
  const [open, setOpen] = useState(false);
  const [pos, setPos] = useState<Record<string, string>>({});
  const wrap = useRef<HTMLDivElement>(null);
  const menu = useRef<HTMLDivElement>(null);
  // Fixed position from the button, so a scrolling list cannot clip the menu; opens upwards when there is no room below.
  const place = () => {
    const b = wrap.current?.getBoundingClientRect(), m = menu.current;
    if (!b || !m) return;
    const h = m.offsetHeight, w = m.offsetWidth;
    const top = b.bottom + 4 + h > innerHeight - 8 && b.top - 4 - h > 8 ? b.top - 4 - h : Math.min(b.bottom + 4, Math.max(8, innerHeight - 8 - h));
    const left = align === 'right' ? Math.max(8, b.right - w) : Math.min(b.left, innerWidth - 8 - w);
    setPos({ top: top + 'px', left: Math.max(8, left) + 'px' });
  };
  useEffect(() => {
    if (!open) return;
    const onDoc = (e: MouseEvent) => { if (!wrap.current?.contains(e.target as Node)) setOpen(false); };
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') { setOpen(false); (wrap.current?.querySelector('button') as HTMLElement)?.focus(); }
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        const items = [...(wrap.current?.querySelectorAll<HTMLElement>('[role=menuitem]') || [])];
        const i = items.indexOf(document.activeElement as HTMLElement);
        items[(i + (e.key === 'ArrowDown' ? 1 : items.length - 1)) % items.length]?.focus();
        e.preventDefault();
      }
    };
    const onScroll = (e: Event) => { if (!menu.current?.contains(e.target as Node)) setOpen(false); };
    document.addEventListener('mousedown', onDoc);
    document.addEventListener('keydown', onKey);
    addEventListener('scroll', onScroll, true);
    addEventListener('resize', place);
    requestAnimationFrame(() => { place(); wrap.current?.querySelector<HTMLElement>('[role=menuitem]')?.focus(); });
    return () => { document.removeEventListener('mousedown', onDoc); document.removeEventListener('keydown', onKey); removeEventListener('scroll', onScroll, true); removeEventListener('resize', place); };
  }, [open]);
  return (
    <div class="menu-wrap" ref={wrap}>
      {button
        ? <button class="btn sm ghost" aria-haspopup="menu" aria-expanded={open} onClick={(e) => { e.stopPropagation(); setOpen(!open); }}>{button}</button>
        : <button class="icon-btn" title={label} aria-label={label} aria-haspopup="menu" aria-expanded={open} onClick={(e) => { e.stopPropagation(); setOpen(!open); }}><Icon name={icon || 'more'} /></button>}
      {open && (
        <div ref={menu} class={cx('menu fixed', !pos.top && 'measuring')} style={pos} role="menu" aria-label={label} onClick={(e) => e.stopPropagation()}>
          <Close.Provider value={() => setOpen(false)}>{children}</Close.Provider>
        </div>
      )}
    </div>
  );
}

export function MenuItem({ onClick, children, danger }: { onClick: () => void; children: ComponentChildren; danger?: boolean }) {
  const close = useContext(Close);
  return <button role="menuitem" class={cx('menu-item', danger && 'danger')} onClick={() => { close(); onClick(); }}>{children}</button>;
}
