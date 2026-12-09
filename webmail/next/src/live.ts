// SPDX-License-Identifier: GPL-3.0-or-later
// Live updates: the server's event stream (IMAP IDLE on every added account). Views listen for "gc-new" and "gc-changed".
import { API } from './api';

export interface LiveEvent { type: 'new' | 'changed'; acct: string; folder?: string; uid?: number; from?: string; subject?: string }

let es: EventSource | null = null;

export function startLive(onNew: (e: LiveEvent) => void) {
  stopLive();
  es = new EventSource(API + '/events', { withCredentials: true });
  es.onmessage = (m) => {
    let ev: LiveEvent;
    try { ev = JSON.parse(m.data); } catch { return; }
    if (ev.type === 'new') { onNew(ev); dispatchEvent(new CustomEvent('gc-new', { detail: ev })); }
    else dispatchEvent(new CustomEvent('gc-changed', { detail: ev }));
  };
  // EventSource reconnects by itself (server sends retry: 5000)
}

export function stopLive() { es?.close(); es = null; }

/** A short two-note chime made with Web Audio (no sound file to ship). */
let ctx: AudioContext | null = null;
export function chime() {
  try {
    ctx = ctx || new AudioContext();
    const t = ctx.currentTime;
    [[880, 0], [1320, 0.12]].forEach(([f, d]) => {
      const o = ctx!.createOscillator(), g = ctx!.createGain();
      o.type = 'sine'; o.frequency.value = f;
      g.gain.setValueAtTime(0.0001, t + d); g.gain.exponentialRampToValueAtTime(0.12, t + d + 0.02); g.gain.exponentialRampToValueAtTime(0.0001, t + d + 0.35);
      o.connect(g).connect(ctx!.destination); o.start(t + d); o.stop(t + d + 0.4);
    });
  } catch { /* audio not allowed until the user interacts */ }
}
