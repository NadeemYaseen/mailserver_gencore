// SPDX-License-Identifier: GPL-3.0-or-later
// Sign-in for mailbox users: the first app's centred card, refined (soft brand background, show password, what is included).
import { useEffect, useState } from 'preact/hooks';
import { api, ApiError, type Brand, type Me } from '../api';
import { Icon } from '../icons';
import { LANGS, lang, setLang, t } from '../i18n';
import { cx } from '../util';
import { appName, orgName } from '../brand';

export function SignIn({ brand, onSignedIn }: { brand: Brand | null; onSignedIn: (m: Me) => void }) {
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [show, setShow] = useState(false);
  const [remember, setRemember] = useState(true);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState('');
  const [code, setCode] = useState('');
  const [needCode, setNeedCode] = useState(false);   // two-step sign-in: the password was right, now the code
  const [sso, setSso] = useState<{ on: boolean; label: string } | null>(null);   // I-02: single sign-on button

  useEffect(() => {
    api.sso().then(setSso).catch(() => setSso(null));
    const q = new URLSearchParams(location.search);   // the identity provider's answer comes back as ?sso_error=
    const e = q.get('sso_error');
    if (e) { setErr(e); q.delete('sso_error'); history.replaceState(null, '', location.pathname + (q.toString() ? '?' + q : '')); }
  }, []);
  const domain = brand?.domains?.[0] || 'example.com';
  const app = brand?.app || appName();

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
              <p class="muted">{t("Sign in with your work email")}</p>
            </div>
          </div>
          {needCode ? <>
          <p class="muted">{t('Two-step sign-in is on for {email}. Enter the code from your authenticator app, or one of your recovery codes.', { email: email.trim() })}</p>
          <label class="field">
            <span>{t("Code")}</span>
            <input inputMode="numeric" autocomplete="one-time-code" required autofocus maxLength={12} placeholder="123456"
              value={code} onInput={(e) => setCode((e.target as HTMLInputElement).value)} />
          </label>
          {err && <div class="form-err" role="alert">{err}</div>}
          <button class="btn primary block lg" disabled={busy}>{busy ? t('Checking…') : t('Sign in')}</button>
          <button type="button" class="btn ghost block" onClick={() => { setNeedCode(false); setPassword(''); setErr(''); }}>{t("Back")}</button>
          </> : <>
          <label class="field">
            <span>{t("Email address")}</span>
            <input type="email" autocomplete="username" required autofocus placeholder={'name@' + domain}
              value={email} onInput={(e) => setEmail((e.target as HTMLInputElement).value)} />
          </label>
          <label class="field">
            <span>{t("Password")}</span>
            <span class="pw-wrap">
              <input type={show ? 'text' : 'password'} autocomplete="current-password" required value={password}
                onInput={(e) => setPassword((e.target as HTMLInputElement).value)} />
              <button type="button" class="pw-show" aria-pressed={show} onClick={() => setShow(!show)}>{show ? t('Hide') : t('Show')}</button>
            </span>
          </label>
          <label class="check">
            <input type="checkbox" checked={remember} onChange={(e) => setRemember((e.target as HTMLInputElement).checked)} />
            <span>{t("Keep me signed in on this computer")}</span>
          </label>
          {err && <div class="form-err" role="alert">{err}</div>}
          <button class="btn primary block lg" disabled={busy}>{busy ? t('Signing in…') : t('Sign in')}</button>
          {sso?.on && <>
            <div class="signin-or" aria-hidden="true"><span>{t("or")}</span></div>
            <a class="btn block lg" href={'/app/api/sso/start?next=' + encodeURIComponent(import.meta.env.BASE_URL)}>{sso.label}</a>
          </>}
          </>}
        </form>
        <div class="signin-apps" aria-label={t("Included")}>
          <span><Icon name="mail" size={16} />{t("Mail")}</span><span><Icon name="calendar" size={16} />{t("Calendar")}</span><span><Icon name="people" size={16} />{t("Contacts")}</span>
        </div>
      </main>
      <footer class="signin-foot muted">
        {t('For {org} mailboxes', { org: orgName(brand?.org) })}{brand?.support && <> {t("· Need help?")} <a href={'mailto:' + brand.support}>{brand.support}</a></>}
        <br /><span class="si-secure"><Icon name="shield" size={13} />{t('Secure connection to {host}', { host: location.hostname })}</span>
        <br /><span class="si-langs">{LANGS.map((l) => <button type="button" key={l.code} lang={l.code} class={cx('linkish', lang() === l.code && 'on')}
          aria-pressed={lang() === l.code} onClick={() => { setLang(l.code); location.reload(); }}>{l.name}</button>)}</span>
      </footer>
    </div>
  );
}
