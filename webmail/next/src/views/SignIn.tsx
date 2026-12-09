// SPDX-License-Identifier: GPL-3.0-or-later
import { useState } from 'preact/hooks';
import { api, ApiError, type Brand, type Me } from '../api';

export function SignIn({ brand, onSignedIn }: { brand: Brand | null; onSignedIn: (m: Me) => void }) {
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [remember, setRemember] = useState(true);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState('');
  const domain = brand?.domains?.[0] || 'example.com';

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
    <main class="signin">
      <form class="signin-card" onSubmit={submit}>
        <div class="signin-head">
          <img src={import.meta.env.BASE_URL + 'logo.svg'} alt="" width={44} height={44} />
          <div>
            <h1>{brand?.app || 'GenCore Mail'}</h1>
            <p class="muted">Sign in with your work email</p>
          </div>
        </div>
        <label class="field">
          <span>Email address</span>
          <input type="email" autocomplete="username" required autofocus placeholder={'name@' + domain}
            value={email} onInput={(e) => setEmail((e.target as HTMLInputElement).value)} />
        </label>
        <label class="field">
          <span>Password</span>
          <input type="password" autocomplete="current-password" required value={password} onInput={(e) => setPassword((e.target as HTMLInputElement).value)} />
        </label>
        <label class="check">
          <input type="checkbox" checked={remember} onChange={(e) => setRemember((e.target as HTMLInputElement).checked)} />
          <span>Keep me signed in on this computer</span>
        </label>
        {err && <div class="form-err" role="alert">{err}</div>}
        <button class="btn primary block" disabled={busy}>{busy ? 'Signing in…' : 'Sign in'}</button>
        <p class="signin-foot muted">For {brand?.org || 'GenCore'} mailboxes.{brand?.support && <> Need help? <a href={'mailto:' + brand.support}>{brand.support}</a></>}</p>
      </form>
    </main>
  );
}
