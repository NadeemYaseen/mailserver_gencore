// SPDX-License-Identifier: GPL-3.0-or-later
// Sign-in for mailbox users: the first app's centred card, refined (soft brand background, show password, what is included).
import { useState } from 'preact/hooks';
import { api, ApiError, type Brand, type Me } from '../api';
import { Icon } from '../icons';

export function SignIn({ brand, onSignedIn }: { brand: Brand | null; onSignedIn: (m: Me) => void }) {
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [show, setShow] = useState(false);
  const [remember, setRemember] = useState(true);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState('');
  const [code, setCode] = useState('');
  const [needCode, setNeedCode] = useState(false);   // two-step sign-in: the password was right, now the code
  const domain = brand?.domains?.[0] || 'example.com';
  const app = brand?.app || 'GenCore Mail';

  const submit = async (e: Event) => {
    e.preventDefault();
    setBusy(true); setErr('');
    try {
      onSignedIn(await api.login(email.trim(), password, remember, needCode ? code : ''));
    } catch (x) {
      if (x instanceof ApiError && x.status === 428) { setNeedCode(true); setCode(''); return; }
      setErr(x instanceof ApiError ? x.message : 'Sign-in failed.');
      if (needCode && x instanceof ApiError && x.status === 401 && /code/.test(x.message)) { setCode(''); return; }
      setPassword(''); setNeedCode(false); setCode('');
    } finally { setBusy(false); }
  };

  return (
    <div class="signin">
      <span class="si-glow g1" aria-hidden="true" /><span class="si-glow g2" aria-hidden="true" />
      <main class="signin-card">
        <form class="signin-form" onSubmit={submit}>
          <div class="signin-head">
            <img src={brand?.logo || import.meta.env.BASE_URL + 'logo.svg'} alt="" width={48} height={48} style={{ objectFit: 'contain' }} />
            <div>
              <h1>{app}</h1>
              <p class="muted">Sign in with your work email</p>
            </div>
          </div>
          {needCode ? <>
          <p class="muted">Two-step sign-in is on for <strong>{email.trim()}</strong>. Enter the code from your authenticator app, or one of your recovery codes.</p>
          <label class="field">
            <span>Code</span>
            <input inputMode="numeric" autocomplete="one-time-code" required autofocus maxLength={12} placeholder="123456"
              value={code} onInput={(e) => setCode((e.target as HTMLInputElement).value)} />
          </label>
          {err && <div class="form-err" role="alert">{err}</div>}
          <button class="btn primary block lg" disabled={busy}>{busy ? 'Checking…' : 'Sign in'}</button>
          <button type="button" class="btn ghost block" onClick={() => { setNeedCode(false); setPassword(''); setErr(''); }}>Back</button>
          </> : <>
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
          </>}
        </form>
        <div class="signin-apps" aria-label="Included">
          <span><Icon name="mail" size={16} />Mail</span><span><Icon name="calendar" size={16} />Calendar</span><span><Icon name="people" size={16} />Contacts</span>
        </div>
      </main>
      <footer class="signin-foot muted">
        For {brand?.org || 'GenCore'} mailboxes{brand?.support && <> · Need help? <a href={'mailto:' + brand.support}>{brand.support}</a></>}
        <br /><span class="si-secure"><Icon name="shield" size={13} />Secure connection to {location.hostname}</span>
      </footer>
    </div>
  );
}
