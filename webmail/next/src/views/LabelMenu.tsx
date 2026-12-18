// SPDX-License-Identifier: GPL-3.0-or-later
// "Labels" menu for one message or a selection: tick or untick a label, or make a new one on the spot.
import type { Label } from '../labels';
import { newLabel } from '../labels';
import { useApp } from '../state';
import { Icon } from '../icons';
import { Menu, MenuItem } from './Menu';
import { t } from '../i18n';

export function LabelMenu({ labels, has, onToggle }: { labels: Label[]; has: (id: string) => boolean; onToggle: (id: string, on: boolean) => void }) {
  const { setSetting } = useApp();
  const create = () => {
    const name = (prompt(t('Name of the new label')) || '').trim();
    if (!name) return;
    const same = labels.find((l) => l.name.toLowerCase() === name.toLowerCase());
    const l = same || newLabel(name, labels);
    if (!same) setSetting('labels', [...labels, l]);
    onToggle(l.id, true);
  };
  return (
    <Menu label={t('Labels')} icon="tag">
      {labels.map((l) => {
        const on = has(l.id);
        return (
          <MenuItem key={l.id} onClick={() => onToggle(l.id, !on)}>
            <Icon name={on ? 'check' : 'blank'} size={16} />
            <span class="label-dot" style={{ background: l.color }} aria-hidden="true" />{l.name}
          </MenuItem>
        );
      })}
      <MenuItem onClick={create}><Icon name="plus" size={16} />{t('New label')}</MenuItem>
    </Menu>
  );
}

/** Coloured chips for the labels on a message (unknown keywords are not shown). */
export function LabelChips({ ids, labels, onRemove }: { ids?: string[]; labels: Label[]; onRemove?: (id: string) => void }) {
  const shown = (ids || []).map((id) => labels.find((l) => l.id === id)).filter(Boolean) as Label[];
  if (!shown.length) return null;
  return (
    <span class="label-chips">
      {shown.map((l) => (
        <span key={l.id} class="label-chip" style={{ '--lc': l.color } as any}>
          {l.name}
          {onRemove && <button class="label-x" aria-label={t('Remove label {name}', { name: l.name })} onClick={(e) => { e.stopPropagation(); onRemove(l.id); }}>×</button>}
        </span>
      ))}
    </span>
  );
}
