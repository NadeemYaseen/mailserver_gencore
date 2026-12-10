// SPDX-License-Identifier: GPL-3.0-or-later
import { Fragment } from 'preact';
import { useEffect, useRef } from 'preact/hooks';
import { Icon } from '../icons';
import { t } from '../i18n';

const KEYS: [string, string][] = [
  ['c', 'New message'], ['/', 'Search'], ['j / k', 'Next / previous message'], ['Enter or o', 'Open message'],
  ['u', 'Back to the list'], ['r', 'Reply'], ['a', 'Reply all'], ['f', 'Forward'], ['e', 'Archive'], ['#  or Delete', 'Delete'],
  ['s', 'Star or unstar'], ['x', 'Select'], ['Shift+U', 'Mark as unread'], ['g then i', 'Go to Inbox'], ['g then s', 'Go to Sent'],
  ['g then d', 'Go to Drafts'], ['Ctrl+Enter', 'Send (in a new message)'], ['?', 'This list'],
];

export function Shortcuts({ onClose }: { onClose: () => void }) {
  const box = useRef<HTMLDivElement>(null);
  useEffect(() => {
    box.current?.focus();
    const on = (e: KeyboardEvent) => { if (e.key === 'Escape' || e.key === '?') { e.preventDefault(); onClose(); } };
    addEventListener('keydown', on);
    return () => removeEventListener('keydown', on);
  }, []);
  return (
    <div class="modal-scrim" onClick={onClose}>
      <div class="modal" role="dialog" aria-modal="true" aria-label={t("Keyboard shortcuts")} tabIndex={-1} ref={box} onClick={(e) => e.stopPropagation()}>
        <div class="modal-head"><h2>{t("Keyboard shortcuts")}</h2><button class="icon-btn" aria-label={t("Close")} onClick={onClose}><Icon name="close" /></button></div>
        <dl class="keys">{KEYS.map(([k, d]) => (
          <Fragment key={k}>
            <dt>{k.split(' ').filter(Boolean).map((p, i) => (['or', 'then', '/'].includes(p) && k !== '/' ? <span class="muted" key={i}> {p} </span> : <kbd key={i}>{p}</kbd>))}</dt>
            <dd>{t(d)}</dd>
          </Fragment>
        ))}</dl>
      </div>
    </div>
  );
}
