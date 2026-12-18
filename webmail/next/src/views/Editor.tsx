// SPDX-License-Identifier: GPL-3.0-or-later
// Rich-text editor: a contenteditable area with a formatting toolbar. The server cleans the HTML again before sending.
import { forwardRef } from 'preact/compat';
import { useEffect, useImperativeHandle, useRef, useState } from 'preact/hooks';
import { Icon } from '../icons';
import { cx } from '../util';
import { t } from '../i18n';

export interface EditorHandle { html: () => string; text: () => string; focus: () => void }

// Mail can only use fonts the reader's device has, so each named font falls back to a similar one.
// The generic three come first (their labels are translated); named fonts keep their names.
const FONTS: { label: string; value: string; named?: boolean }[] = [
  { label: 'Sans serif', value: 'Segoe UI, Calibri, Arial, sans-serif' },
  { label: 'Serif', value: 'Georgia, Times New Roman, serif' },
  { label: 'Fixed width', value: 'Consolas, Courier New, monospace' },
  { label: 'Wide', value: 'Arial Black, Arial, sans-serif' },
  { label: 'Narrow', value: 'Arial Narrow, Roboto Condensed, sans-serif' },
  ...([
    ['Arial', 'Arial, Helvetica, sans-serif'],
    ['Calibri', 'Calibri, Carlito, sans-serif'],
    ['Cambria', 'Cambria, Caladea, Georgia, serif'],
    ['Comic Sans MS', 'Comic Sans MS, Comic Neue, cursive'],
    ['Courier New', 'Courier New, Courier, monospace'],
    ['Garamond', 'Garamond, EB Garamond, Georgia, serif'],
    ['Georgia', 'Georgia, serif'],
    ['Helvetica', 'Helvetica, Arial, sans-serif'],
    ['Lucida Sans', 'Lucida Sans Unicode, Lucida Grande, sans-serif'],
    ['Palatino', 'Palatino Linotype, Book Antiqua, Palatino, serif'],
    ['Segoe UI', 'Segoe UI, system-ui, sans-serif'],
    ['Tahoma', 'Tahoma, Verdana, sans-serif'],
    ['Times New Roman', 'Times New Roman, Times, serif'],
    ['Trebuchet MS', 'Trebuchet MS, Helvetica, sans-serif'],
    ['Verdana', 'Verdana, Geneva, sans-serif'],
  ] as const).map(([label, value]) => ({ label, value, named: true })),
];
const SIZES = [{ label: 'Small', v: '2' }, { label: 'Normal', v: '3' }, { label: 'Large', v: '5' }, { label: 'Huge', v: '6' }];
const COLORS = ['#1b1f24', '#5b6370', '#b3261e', '#d96c00', '#137333', '#0054a6', '#6b4fa0', '#ffffff'];
const MAX_IMG = 2 * 1024 * 1024;

interface Props { initial: string; onChange: () => void; onFiles: (f: File[]) => void; autoFocus?: boolean }

export const Editor = forwardRef<EditorHandle, Props>(function Editor({ initial, onChange, onFiles, autoFocus }, ref) {
  const area = useRef<HTMLDivElement>(null);
  const imgPick = useRef<HTMLInputElement>(null);
  const [, force] = useState(0);
  const [pop, setPop] = useState<'' | 'font' | 'size' | 'color' | 'align'>('');

  useImperativeHandle(ref, () => ({
    html: () => area.current?.innerHTML || '',
    text: () => area.current?.innerText || '',
    focus: () => area.current?.focus(),
  }));

  useEffect(() => {
    const el = area.current!;
    el.innerHTML = initial;
    try { document.execCommand('styleWithCSS', false, 'true'); document.execCommand('defaultParagraphSeparator', false, 'p'); } catch { /* old browser */ }
    if (autoFocus) {
      el.focus();
      const r = document.createRange();
      r.setStart(el, 0); r.collapse(true);
      const s = getSelection(); s?.removeAllRanges(); s?.addRange(r);
    }
  }, []);

  const cmd = (name: string, value?: string) => {
    area.current?.focus();
    document.execCommand(name, false, value);
    setPop('');
    onChange();
    force((n) => n + 1);
  };
  const state = (name: string) => { try { return document.queryCommandState(name); } catch { return false; } };

  const insertImage = (f: File) => {
    if (f.size > MAX_IMG) { onFiles([f]); return; } // too big to embed: attach instead
    const r = new FileReader();
    r.onload = () => cmd('insertImage', String(r.result));
    r.readAsDataURL(f);
  };

  const link = () => {
    const sel = getSelection()?.toString() || '';
    const url = prompt('Link address', sel.match(/^https?:\/\//) ? sel : 'https://');
    if (!url || !/^(https?:|mailto:)/i.test(url.trim())) return;
    if (sel) cmd('createLink', url.trim());
    else cmd('insertHTML', `<a href="${url.trim().replace(/"/g, '&quot;')}">${url.trim().replace(/</g, '&lt;')}</a>`);
  };

  const table = () => {
    const v = prompt('Table size (columns × rows)', '3x3');
    const m = v?.match(/^\s*(\d+)\s*[x×*]\s*(\d+)\s*$/i);
    if (!m) return;
    const c = Math.min(+m[1], 10), r = Math.min(+m[2], 30);
    const cell = '<td style="border:1px solid #c9d1dc;padding:4px 8px;min-width:48px">&nbsp;</td>';
    cmd('insertHTML', `<table style="border-collapse:collapse;margin:6px 0">${('<tr>' + cell.repeat(c) + '</tr>').repeat(r)}</table><p><br></p>`);
  };

  const B = ({ icon, label, on, run, text }: { icon?: string; label: string; on?: boolean; run: () => void; text?: string }) => (
    <button type="button" class={cx('ed-btn', on && 'on')} title={label} aria-label={icon ? label : undefined} aria-pressed={on} onMouseDown={(e) => e.preventDefault()} onClick={run}>
      {icon ? <Icon name={icon} size={18} /> : <><span class="ed-t" aria-hidden="true">{text}</span><span class="sr-only">{label}</span></>}
    </button>
  );

  return (
    <div class="editor-wrap">
      <div class="ed-toolbar" role="toolbar" aria-label={t("Formatting")}>
        <div class="ed-pop-wrap">
          <button type="button" class="ed-btn wide" onMouseDown={(e) => e.preventDefault()} onClick={() => setPop(pop === 'font' ? '' : 'font')} aria-haspopup="menu">{t("Font")}<Icon name="chevronDown" size={14} /></button>
          {pop === 'font' && <div class="menu font-menu" role="menu">{FONTS.map((f, i) => <button role="menuitem" class={cx('menu-item', f.named && !FONTS[i - 1]?.named && 'sep')} style={{ fontFamily: f.value }} onMouseDown={(e) => e.preventDefault()} onClick={() => cmd('fontName', f.value)} key={f.label}>{f.named ? f.label : t(f.label)}</button>)}</div>}
        </div>
        <div class="ed-pop-wrap">
          <button type="button" class="ed-btn wide" onMouseDown={(e) => e.preventDefault()} onClick={() => setPop(pop === 'size' ? '' : 'size')} aria-haspopup="menu" aria-label={t("Text size")}><span class="ed-t">{t("Aa")}</span><Icon name="chevronDown" size={14} /></button>
          {pop === 'size' && <div class="menu" role="menu">{SIZES.map((s) => <button role="menuitem" class="menu-item" onMouseDown={(e) => e.preventDefault()} onClick={() => cmd('fontSize', s.v)} key={s.v}>{t(s.label)}</button>)}</div>}
        </div>
        <span class="ed-sep" />
        <B text="B" label={t("Bold (Ctrl+B)")} on={state('bold')} run={() => cmd('bold')} />
        <B text="I" label={t("Italic (Ctrl+I)")} on={state('italic')} run={() => cmd('italic')} />
        <B text="U" label={t("Underline (Ctrl+U)")} on={state('underline')} run={() => cmd('underline')} />
        <B text="S" label={t("Strikethrough")} on={state('strikeThrough')} run={() => cmd('strikeThrough')} />
        <div class="ed-pop-wrap">
          <button type="button" class="ed-btn" title={t("Text colour")} aria-label={t("Text colour")} onMouseDown={(e) => e.preventDefault()} onClick={() => setPop(pop === 'color' ? '' : 'color')}><span class="ed-t ed-color">{t("A")}</span></button>
          {pop === 'color' && (
            <div class="menu ed-colors" role="menu">
              {COLORS.map((c) => <button role="menuitem" aria-label={'Colour ' + c} class="ed-swatch" style={{ background: c }} onMouseDown={(e) => e.preventDefault()} onClick={() => cmd('foreColor', c)} key={c} />)}
              <button role="menuitem" class="menu-item" onMouseDown={(e) => e.preventDefault()} onClick={() => cmd('hiliteColor', '#fff3a3')}>{t("Highlight")}</button>
            </div>
          )}
        </div>
        <span class="ed-sep" />
        <B text="1." label={t("Numbered list")} on={state('insertOrderedList')} run={() => cmd('insertOrderedList')} />
        <B text="•" label={t("Bulleted list")} on={state('insertUnorderedList')} run={() => cmd('insertUnorderedList')} />
        <B icon="chevronLeft" label={t("Decrease indent")} run={() => cmd('outdent')} />
        <B icon="chevronRight" label={t("Increase indent")} run={() => cmd('indent')} />
        <B text="“" label={t("Quote")} run={() => cmd('formatBlock', 'blockquote')} />
        <div class="ed-pop-wrap">
          <button type="button" class="ed-btn" title={t("Align")} aria-label={t("Align")} onMouseDown={(e) => e.preventDefault()} onClick={() => setPop(pop === 'align' ? '' : 'align')}><Icon name="menu" size={18} /></button>
          {pop === 'align' && <div class="menu" role="menu">{[['justifyLeft', 'Left'], ['justifyCenter', 'Centre'], ['justifyRight', 'Right']].map(([c, l]) => <button role="menuitem" class="menu-item" onMouseDown={(e) => e.preventDefault()} onClick={() => cmd(c)} key={c}>{l}</button>)}</div>}
        </div>
        <span class="ed-sep" />
        <B icon="link" label={t("Insert link")} run={link} />
        <B icon="image" label={t("Insert picture")} run={() => imgPick.current?.click()} />
        <input ref={imgPick} type="file" accept="image/*" hidden onChange={(e) => { const f = (e.target as HTMLInputElement).files?.[0]; if (f) insertImage(f); (e.target as HTMLInputElement).value = ''; }} />
        <B text="▦" label={t("Insert table")} run={table} />
        <B icon="eraser" label={t("Clear formatting")} run={() => cmd('removeFormat')} />
        <B icon="undo" label={t("Undo (Ctrl+Z)")} run={() => cmd('undo')} />
      </div>
      <div ref={area} class="ed-area" contentEditable role="textbox" aria-multiline="true" aria-label={t("Message body")} spellcheck
        onInput={onChange} onKeyUp={() => force((n) => n + 1)} onMouseUp={() => force((n) => n + 1)}
        onPaste={(e) => {
          const files = [...(e.clipboardData?.files || [])];
          if (files.length) { e.preventDefault(); files.forEach((f) => (f.type.startsWith('image/') ? insertImage(f) : onFiles([f]))); }
        }}
        onDrop={(e) => {
          const files = [...(e.dataTransfer?.files || [])];
          if (files.length) { e.preventDefault(); e.stopPropagation(); files.forEach((f) => (f.type.startsWith('image/') ? insertImage(f) : onFiles([f]))); }
        }} />
    </div>
  );
});
