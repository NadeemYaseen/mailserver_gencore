// SPDX-License-Identifier: GPL-3.0-or-later
import { useCallback, useEffect, useRef, useState } from 'preact/hooks';
import { api, ApiError, setUnauthorizedHandler, type Brand, type Me } from './api';
import { Icon } from './icons';
import { Ctx, href, themeOf, useApp as useCtx, useRoute, useSettings, useSystemTheme, type Route, type Toast } from './state';
import { avatarColor, cx, initials } from './util';
import { SignIn } from './views/SignIn';
import { MailView } from './views/Mail';
import { Compose, type ComposeReq } from './views/Compose';
import { Shortcuts } from './views/Shortcuts';
import { CalendarView } from './views/Calendar';
import { PeopleView } from './views/People';
import { SettingsDialog } from './views/Settings';
import { HelpView } from './views/Help';
import { chime, startLive, stopLive } from './live';
import { lang, savedLang, setLang, t, t as tr } from './i18n';
import { appName, setAppName } from './brand';

export function App() {
  const [me, setMe] = useState<Me | null>(null);
  const [brand, setBrand] = useState<Brand | null>(null);
  const [state, setState] = useState<'loading' | 'signin' | 'ready' | 'offline'>('loading');
  const { settings, setSetting } = useSettings(me);
  const theme = themeOf(settings);
  useSystemTheme(theme);
  // interface language (S-07): the choice saved on this device wins; a new device takes the one saved with the account
  const [, setLangTick] = useState(0);
  useEffect(() => {
    const v = settings.language;
    if (v && v !== 'auto' && v !== lang() && !savedLang()) { setLang(v); setLangTick((x) => x + 1); }
  }, [settings.language]);

  const load = useCallback(async () => {
    try {
      const m = await api.me();
      setMe(m);
      setState('ready');
    } catch (e) {
      setState(e instanceof ApiError && e.status === 0 ? 'offline' : 'signin');
    }
  }, []);

  useEffect(() => {
    setUnauthorizedHandler(() => { setMe(null); setState('signin'); });
    api.brand().then(setBrand).catch(() => {});
    load();
  }, [load]);

  useEffect(() => {
    setAppName(brand?.app);
    document.title = appName();
    // the admin's brand colour (panel -> Branding): buttons and links; dark mode keeps its lighter text colour
    if (brand?.color) document.documentElement.style.setProperty('--accent', brand.color);
  }, [brand]);

  // toasts
  const [toasts, setToasts] = useState<Toast[]>([]);
  const toastId = useRef(0);
  const toast = useCallback((text: string, action?: Toast['action']) => {
    const id = ++toastId.current;
    setToasts((t) => [...t.slice(-2), { id, text, action }]);
    setTimeout(() => setToasts((t) => t.filter((x) => x.id !== id)), action ? 7000 : 4000);
  }, []);

  if (state === 'loading') return <div class="boot"><img src={import.meta.env.BASE_URL + 'logo.svg'} alt="" width={48} height={48} /></div>;
  if (state === 'offline') return <div class="boot"><p>{t("You appear to be offline.")} <button class="btn" onClick={load}>{t("Try again")}</button></p></div>;
  if (state === 'signin' || !me) return <SignIn brand={brand} onSignedIn={(m) => { setMe(m); setState('ready'); }} />;

  const ctx = {
    me, settings, setSetting, toast,
    refreshMe: load,
    signOut: async () => { try { await api.logout(); } finally { setMe(null); setState('signin'); location.hash = ''; } },
  };
  return (
    <Ctx.Provider value={ctx}>
      <Shell brand={brand} />
      <div class="toasts" role="status" aria-live="polite">
        {toasts.map((t) => (
          <div class="toast" key={t.id}>
            <span>{tr(t.text)}</span>
            {t.action && <button class="toast-act" onClick={() => { t.action!.run(); setToasts((x) => x.filter((y) => y.id !== t.id)); }}>{tr(t.action.label)}</button>}
          </div>
        ))}
      </div>
    </Ctx.Provider>
  );
}

function Shell({ brand }: { brand: Brand | null }) {
  const route = useRoute();
  const { me, settings, setSetting } = useCtx();
  const collapsed = !!settings.navCollapsed;
  const [mobileNav, setMobileNav] = useState(false);
  // Settings opens over the mail view the user came from
  const lastMail = useRef<Route>({ view: 'mail' });
  if (route.view === 'mail') lastMail.current = route;
  useEffect(() => setMobileNav(false), [route.view, route.folder, route.acct]);

  // compose: one window; opened by the Compose button, reply/forward buttons, drafts, mailto links
  const [compose, setCompose] = useState<ComposeReq | null>(null);
  const [composeKey, setComposeKey] = useState(0);
  useEffect(() => {
    const on = (e: Event) => { setCompose((e as CustomEvent).detail as ComposeReq); setComposeKey((k) => k + 1); };
    addEventListener('gc-compose', on);
    return () => removeEventListener('gc-compose', on);
  }, []);

  // live updates: refresh views, chime for new inbox mail while the app is open (Settings › Notifications)
  const soundOn = settings.sound !== false;
  const sound = useRef(soundOn);
  sound.current = soundOn;
  useEffect(() => {
    startLive((ev) => {
      // background notifications come from the service worker (web push); it stays quiet while a window is visible
      if (ev.folder === 'INBOX' && sound.current && document.visibilityState === 'visible') chime();
    });
    return stopLive;
  }, []);
  useEffect(() => {
    if (location.hash === '#compose') { history.replaceState(null, '', location.pathname); dispatchEvent(new CustomEvent('gc-compose', { detail: { acct: me.primary } })); }
  }, []);

  // global keys: c new message, ? shortcuts, g then i/s/d go to a folder
  const [keysHelp, setKeysHelp] = useState(false);
  useEffect(() => {
    let g = 0;
    const on = (e: KeyboardEvent) => {
      const t = e.target as HTMLElement;
      if (/^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName) || t.isContentEditable || e.ctrlKey || e.metaKey || e.altKey) return;
      if (document.querySelector('.compose:not(.min)')) return;
      if (Date.now() - g < 1200 && 'isd'.includes(e.key)) {
        const role = ({ i: 'INBOX', s: 'Sent', d: 'Drafts' } as Record<string, string>)[e.key];
        location.hash = href({ view: 'mail', acct: route.acct || me.primary, folder: role });
        g = 0; e.preventDefault(); return;
      }
      if (e.key === 'g') { g = Date.now(); return; }
      if (e.key === 'c') { e.preventDefault(); dispatchEvent(new CustomEvent('gc-compose', { detail: { acct: route.acct || me.primary } })); }
      if (e.key === '?') { e.preventDefault(); setKeysHelp(true); }
    };
    addEventListener('keydown', on);
    return () => removeEventListener('keydown', on);
  }, [route.acct]);

  const toggleNav = () => (matchMedia('(max-width: 760px)').matches ? setMobileNav(!mobileNav) : setSetting('navCollapsed', !collapsed));

  return (
    <div class={cx('shell', collapsed && 'nav-collapsed', mobileNav && 'nav-open', settings.density === 'compact' && 'compact')}>
      <a class="skip" href="#main">{t("Skip to content")}</a>
      <TopBar brand={brand} onMenu={toggleNav} />
      <nav class="rail" aria-label={t("Apps")}>
        <RailItem icon="mail" label={t("Mail")} to={href({ view: 'mail', acct: route.acct })} on={route.view === 'mail'} />
        <RailItem icon="calendar" label={t("Calendar")} to="#/calendar" on={route.view === 'calendar'} />
        <RailItem icon="people" label={t("People")} to="#/people" on={route.view === 'people'} />
      </nav>
      <div class="scrim" onClick={() => setMobileNav(false)} />
      {(route.view === 'mail' || route.view === 'settings') && <MailView route={route.view === 'mail' ? route : lastMail.current} acct={(route.view === 'mail' ? route : lastMail.current).acct || me.primary} />}
      {route.view === 'calendar' && <CalendarView />}
      {route.view === 'people' && <PeopleView />}
      {route.view === 'help' && <HelpView section={route.section} />}
      {route.view === 'settings' && <SettingsDialog section={route.section || 'accounts'} back={href(lastMail.current)} />}
      {keysHelp && <Shortcuts onClose={() => setKeysHelp(false)} />}
      {compose && <Compose key={composeKey} req={compose} onClose={() => setCompose(null)} />}
    </div>
  );
}

function RailItem({ icon, label, to, on }: { icon: string; label: string; to: string; on: boolean }) {
  return (
    <a class={cx('rail-item', on && 'on')} href={to} aria-current={on ? 'page' : undefined}>
      <span class="rail-ic"><Icon name={icon} /></span>
      <span class="rail-l">{label}</span>
    </a>
  );
}

function TopBar({ brand, onMenu }: { brand: Brand | null; onMenu: () => void }) {
  const { me, settings, setSetting, signOut } = useCtx();
  const route = useRoute();
  const [q, setQ] = useState(route.q || '');
  const [menu, setMenu] = useState(false);
  const input = useRef<HTMLInputElement>(null);
  useEffect(() => setQ(route.q || ''), [route.q]);

  // "/" focuses search (as in the admin panel)
  useEffect(() => {
    const on = (e: KeyboardEvent) => {
      const t = e.target as HTMLElement;
      if (e.key === '/' && !/^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName) && !t.isContentEditable) { e.preventDefault(); input.current?.focus(); }
    };
    addEventListener('keydown', on);
    return () => removeEventListener('keydown', on);
  }, []);

  const theme = themeOf(settings);
  const dark = document.documentElement.dataset.theme === 'dark';
  const acct = me.accounts.find((a) => a.email === me.primary) || me.accounts[0];

  return (
    <header class="topbar">
      <button class="icon-btn" onClick={onMenu} aria-label={t("Main menu")} title={t("Main menu")}><Icon name="menu" /></button>
      <a class="brand" href="#/mail">
        <img src={brand?.logo || import.meta.env.BASE_URL + 'logo.svg'} alt="" width={30} height={30} style={{ objectFit: 'contain' }} />
        <span>{brand?.app || appName()}</span>
      </a>
      <form class="search" role="search" onSubmit={(e) => { e.preventDefault(); location.hash = href({ view: 'mail', acct: route.acct || me.primary, folder: route.folder, q: q.trim() || undefined }); }}>
        <Icon name="search" />
        <input ref={input} type="search" placeholder={t("Search mail")} aria-label={t("Search mail")} value={q} onInput={(e) => setQ((e.target as HTMLInputElement).value)}
          onKeyDown={(e) => { if (e.key === 'Escape') { setQ(''); (e.target as HTMLInputElement).blur(); if (route.q) location.hash = href({ ...route, q: undefined }); } }} />
        {q && <button type="button" class="icon-btn sm" aria-label={t("Clear search")} onClick={() => { setQ(''); location.hash = href({ ...route, q: undefined }); }}><Icon name="close" size={18} /></button>}
      </form>
      <div class="top-actions">
        <a class="icon-btn" href="#/help" aria-label={t("Help")} title={t("Help")}><Icon name="help" /></a>
        <button class="icon-btn" aria-label={dark ? t('Use light theme') : t('Use dark theme')} title={theme === 'system' ? 'Theme follows your device. Click to switch.' : dark ? t('Light theme') : t('Dark theme')}
          onClick={() => setSetting('theme', dark ? 'light' : 'dark')}><Icon name={dark ? 'sun' : 'moon'} /></button>
        <a class="icon-btn" href="#/settings" aria-label={t("Settings")} title={t("Settings")}><Icon name="settings" /></a>
        <div class="menu-wrap">
          <button class="avatar-btn" aria-haspopup="menu" aria-expanded={menu} onClick={() => setMenu(!menu)} title={acct.email}>
            <span class="avatar" style={{ background: avatarColor(acct.email) }}>{initials({ name: acct.name, email: acct.email })}</span>
          </button>
          {menu && (
            <>
              <div class="menu-scrim" onClick={() => setMenu(false)} />
              <div class="menu account-menu" role="menu">
                <div class="acct-head">
                  <span class="avatar lg" style={{ background: avatarColor(acct.email) }}>{initials({ name: acct.name, email: acct.email })}</span>
                  <div><strong>{acct.name}</strong><div class="muted">{acct.email}</div></div>
                </div>
                {me.accounts.filter((a) => a.email !== acct.email).map((a) => (
                  <a role="menuitem" class="menu-item" href={href({ view: 'mail', acct: a.email })} onClick={() => setMenu(false)} key={a.email}>
                    <span class="avatar sm" style={{ background: avatarColor(a.email) }}>{initials(a)}</span>{a.email}
                  </a>
                ))}
                <a role="menuitem" class="menu-item" href="#/settings/accounts" onClick={() => setMenu(false)}><Icon name="plus" />{t("Add account")}</a>
                <a role="menuitem" class="menu-item" href="#/settings" onClick={() => setMenu(false)}><Icon name="settings" />{t("Settings")}</a>
                <button role="menuitem" class="menu-item" onClick={signOut}><Icon name="logout" />{t("Sign out")}</button>
              </div>
            </>
          )}
        </div>
      </div>
    </header>
  );
}
