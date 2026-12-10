// SPDX-License-Identifier: GPL-3.0-or-later
// "Scheduled": mail waiting to be sent later (kept on the server, not in an IMAP folder).
import { useEffect, useState } from 'preact/hooks';
import { api, ApiError } from '../api';
import { Icon } from '../icons';
import { useApp } from '../state';
import { locale, t } from '../i18n';

export interface ScheduledRow { id: number; acct: string; send_at: number; subject: string; to_text: string; status: string; error: string | null }

export function ScheduledList({ onCount }: { onCount?: (n: number) => void }) {
  const { toast } = useApp();
  const [rows, setRows] = useState<ScheduledRow[] | null>(null);
  const load = () => api.scheduled().then((r) => { setRows(r.items); onCount?.(r.items.length); }).catch((e) => toast(e instanceof ApiError ? e.message : 'Could not load'));
  useEffect(() => { load(); }, []);

  const cancel = async (r: ScheduledRow) => {
    try {
      const x = await api.cancelScheduled(r.id);
      toast('Cancelled. The message is back in Drafts.');
      load();
      if (x.draftUid) dispatchEvent(new CustomEvent('gc-compose', { detail: { acct: x.acct, mode: 'draft', folder: 'Drafts', uid: x.draftUid } }));
    } catch (e) { toast(e instanceof ApiError ? e.message : 'Could not cancel'); load(); }
  };
  const now = async (r: ScheduledRow) => {
    try { await api.sendScheduledNow(r.id); toast('Sending now'); load(); } catch (e) { toast(e instanceof ApiError ? e.message : 'Could not send'); load(); }
  };

  if (!rows) return <div class="msg-list" aria-busy="true" />;
  if (!rows.length) return <div class="msg-list"><div class="empty"><Icon name="clock" size={40} /><p class="muted">{t("Nothing scheduled. Use “Send later” in a new message.")}</p></div></div>;
  return (
    <div class="msg-list" role="list">
      {rows.map((r) => (
        <div class="msg-row sched" role="listitem" key={r.id}>
          <span class="row-lead"><span class="avatar" style={{ background: 'var(--accent)' }}><Icon name="clock" size={18} /></span></span>
          <div class="row-body">
            <div class="row-top"><span class="row-from">To: {r.to_text || '(no recipient)'}</span>
              <span class="row-meta">{r.status === 'failed' ? <span class="pill warn">{t("Failed")}</span> : new Date(r.send_at * 1000).toLocaleString(locale(), { weekday: 'short', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' })}</span></div>
            <div class="row-subject">{r.subject || '(no subject)'}</div>
            {r.error && <div class="row-preview">{r.error}</div>}
            <div class="sched-actions">
              <button class="btn sm outline" onClick={() => now(r)}><Icon name="send" size={16} />{t("Send now")}</button>
              <button class="btn sm ghost" onClick={() => cancel(r)}>{t("Cancel and edit")}</button>
            </div>
          </div>
        </div>
      ))}
    </div>
  );
}
