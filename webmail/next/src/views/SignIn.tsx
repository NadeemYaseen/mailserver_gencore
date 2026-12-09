// SPDX-License-Identifier: GPL-3.0-or-later
// Sign-in: brand panel on the left (a strip on phones), the form on the right. Same layout family as the admin panel's sign-in.
import { useState } from 'preact/hooks';
import { api, ApiError, type Brand, type Me } from '../api';
import { Icon } from '../icons';

const FEATURES = [
  { icon: 'mail', title: 'Mail that arrives as it happens', text: 'New messages appear in a second, with snooze, send later and undo send.' },
  { icon: 'calendar', title: 'Calendar and contacts included', text: 'Meetings, invitations and the company directory, synced to your phone.' },
  { icon: 'shield', title: 'On your organisation’s own server', text: 'Your mail stays here: encrypted connections, spam and virus filtering.' },
];

export function SignIn({ brand, onSignedIn }: { brand: Brand | null; onSignedIn: (m: Me) => void }) {
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [show, setShow] = useState(false);
  const [remember, setRemember] = useState(true);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState('');
  const domain = brand?.domains?.[0] || 'example.com';
  const app = brand?.app || 'GenCore Mail';

  const submit = async (e: Event) => {
    e.preventDefault();
    setBusy(true); setErr('');
    try {
      onSignedIn(await api.login(email.trim(), password, remember));
    } catch (x) {
      setErr(x instanceof ApiError ? x.message : 'Sign-in failed.');
      setPassword('');
    } finally { setBusy(false); }
  };

  return (
    <div class="signin">
      <aside class="signin-brand">
        <div class="sb-logo">
          <img src={import.meta.env.BASE_URL + 'logo.svg'} alt="" width={36} height={36} />
          <div><strong>{app}</strong><span>{brand?.org || 'GenCore'}</span></div>
        </div>
        <div class="sb-main">
          <h2>Your mail, calendar and contacts in one place</h2>
          <ul>
            {FEATURES.map((f) => (
              <li key={f.icon}><span class="sb-ic"><Icon name={f.icon} size={18} /></span><div><strong>{f.title}</strong><span>{f.text}</span></div></li>
            ))}
          </ul>
        </div>
        <p class="sb-foot"><span class="sb-dot" aria-hidden="true" />{location.hostname} · secure connection</p>
        <span class="sb-ring r1" aria-hidden="true" /><span class="sb-ring r2" aria-hidden="true" />
      </aside>

      <main class="signin-pane">
        <form class="signin-form" onSubmit={submit}>
          <h1>Sign in</h1>
          <p class="muted">Use your work email address and mail password.</p>
          <label class="field">
            <span>Email address</span>
            <input type="email" autocomplete="username" required autofocus placeholder={'name@' + domain}
              value={email} onInput={(e) => setEmail((e.target as HTMLInputElement).value)} />
          </label>
          <label class="field">
            <span>Password</span>
            <span class="pw-wrap">
              <input type={show ? 'text' : 'password'} autocomplete="current-password" required value={password}
                onInput={(e) => setPassword((e.target as HTMLInputElement).value)} />
              <button type="button" class="pw-show" aria-pressed={show} onClick={() => setShow(!show)}>{show ? 'Hide' : 'Show'}</button>
            </span>
          </label>
          <label class="check">
            <input type="checkbox" checked={remember} onChange={(e) => setRemember((e.target as HTMLInputElement).checked)} />
            <span>Keep me signed in on this computer</span>
          </label>
          {err && <div class="form-err" role="alert">{err}</div>}
          <button class="btn primary block lg" disabled={busy}>{busy ? 'Signing in…' : 'Sign in'}</button>
          <p class="signin-foot muted">
            {new Date().toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' })}
            {brand?.support && <> · Need help? <a href={'mailto:' + brand.support}>{brand.support}</a></>}
          </p>
        </form>
      </main>
    </div>
  );
}
