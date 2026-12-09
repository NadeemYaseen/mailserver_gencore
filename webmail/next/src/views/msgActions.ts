// SPDX-License-Identifier: GPL-3.0-or-later
// Actions on a sender that live in server-side rules: block, or start a new rule prefilled from a message.
import { api, ApiError } from '../api';

export async function blockSender(acct: string, email: string): Promise<string> {
  try {
    const st = await api.sieve(acct);
    const e = email.toLowerCase();
    if (!st.blocked.includes(e)) await api.saveSieve(acct, { rules: st.rules, autoreply: st.autoreply, blocked: [...st.blocked, e] });
    return 'Blocked ' + e + '. Their mail goes to Junk.';
  } catch (x) { return x instanceof ApiError ? x.message : 'Could not block'; }
}

/** Open Settings › Rules with a new rule from this sender (read once by the Rules section). */
export function ruleFrom(email: string, subject: string) {
  sessionStorage.setItem('gc-rule-prefill', JSON.stringify({ from: email, subject }));
  location.hash = '#/settings/rules';
}
