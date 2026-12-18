// SPDX-License-Identifier: GPL-3.0-or-later
// In-app help: short task-based pages. Written for the webmail; the host name comes from the page address.
import type { ComponentChildren } from 'preact';
import { href, useApp } from '../state';
import { cx } from '../util';
import { appName } from '../brand';

const host = location.hostname;
const K = ({ children }: { children: ComponentChildren }) => <kbd>{children}</kbd>;

const PAGES: { id: string; title: string; body: () => ComponentChildren }[] = [
  { id: 'start', title: 'Getting started', body: () => <>
    <p>{appName()} is your organisation's own email, calendar and contacts app. It works in any current web browser and can be installed like an app.</p>
    <ol><li>Open <code>https://{host}{import.meta.env.BASE_URL}</code>.</li><li>Sign in with your work email address and your normal mail password.</li>
      <li>Tick <strong>Keep me signed in</strong> on your own computer only.</li></ol>
    <p>Your folders, rules and signatures are stored on the mail server, so they are the same in Outlook and on your phone.</p>
    <p><strong>Install the app:</strong> in Chrome or Edge use the install icon in the address bar; on iPhone use Share › Add to Home Screen.</p>
  </> },
  { id: 'reading', title: 'Reading mail', body: () => <>
    <p>Your inbox is split into <strong>Focused</strong> (mail from people) and <strong>Other</strong> (newsletters and notifications). Switch it off in Settings › Appearance.</p>
    <p>Messages in the same conversation are grouped; the number next to the sender shows how many there are.</p>
    <p>Point at a message to archive, delete, snooze or mark it without opening it. <strong>Snooze</strong> hides a message until the time you pick, then puts it back on top of your inbox.</p>
    <p>Pictures from the internet are hidden until you choose <strong>Show pictures</strong>: senders cannot see that you opened their mail.</p>
  </> },
  { id: 'writing', title: 'Writing mail', body: () => <>
    <p>Press <strong>Compose</strong> (or <K>c</K>). Start typing a name to pick someone you wrote to before, a contact or a colleague.</p>
    <p>Drafts save themselves every few seconds. Close the window and pick the draft up later from Drafts.</p>
    <p><strong>Send later</strong> sends at the time you choose, even when your computer is off. Scheduled mail is under Scheduled until it goes.</p>
    <p>After you press Send you have a few seconds to <strong>Undo</strong> (change the time in Settings › Writing). <K>Ctrl</K>+<K>Enter</K> sends.</p>
  </> },
  { id: 'accounts', title: 'Several accounts', body: () => <>
    <p>Use <strong>Add account</strong> under the folder list to add another mailbox you have the password for. Each account keeps its own folders, signature, rules and calendar.</p>
    <p>Switch accounts from the folder list or your picture in the top right.</p>
  </> },
  { id: 'shared', title: 'Shared mailboxes', body: () => <>
    <p>Mailboxes shared with you (for example <em>info@</em> or <em>reception@</em>) appear under <strong>Shared with you</strong> in the folder list. IT decides who gets access.</p>
    <p>If you may send as a shared mailbox, choose it in the <strong>From</strong> field of a new message.</p>
  </> },
  { id: 'rules', title: 'Rules & automatic replies', body: () => <>
    <p><strong>Rules</strong> (Settings › Rules) sort, star, forward or delete mail as it arrives. They run on the server, so they work when this app is closed.</p>
    <p>Quick start: on a message choose <strong>More › Create rule…</strong>.</p>
    <p>A rule can also <strong>add labels</strong>. To run a rule on the mail already in your Inbox, press ▶ next to it (old mail is never forwarded).</p>
  </> },
  { id: 'labels', title: 'Labels & search', body: () => <>
    <p><strong>Labels</strong> work like folders, but a message can have several and stays where it is. Use the label button on a message, or on several selected messages, and pick a label under <strong>Labels</strong> in the folder list to see them all. Settings › Labels renames, recolours or deletes them.</p>
    <p><strong>Search</strong> looks in every folder and understands <code>from:</code> <code>to:</code> <code>subject:</code> <code>label:</code> <code>has:attachment</code> <code>is:unread</code> <code>is:starred</code> <code>before:2026-01-31</code> <code>after:2026-01-01</code>. Put words in quotes to keep them together, for example <code>label:"Paid bills"</code>.</p>
    <p><strong>Automatic replies</strong> (Settings › Automatic replies) answer mail while you are away, optionally only between two dates and with a different text for people outside the organisation.</p>
  </> },
  { id: 'calendar', title: 'Calendar & people', body: () => <>
    <p>Click an empty time in the calendar to add an event; add people to send them an invitation. Invitations you receive show <strong>Yes / Maybe / No</strong> buttons in the message.</p>
    <p>Keys in the calendar: <K>t</K> today, <K>d</K> <K>w</K> <K>m</K> day, week, month, <K>n</K>/<K>p</K> next and previous.</p>
    <p><strong>People</strong> holds your own contacts and the company directory.</p>
  </> },
  { id: 'phones', title: 'Phones and other apps', body: () => <>
    <p>Mail: IMAP <code>{host}</code> port 993 (SSL/TLS), SMTP <code>{host}</code> port 587 (STARTTLS), user name = your full email address.</p>
    <p>Calendar and contacts: CalDAV/CardDAV at <code>https://{host}/dav/</code>. Step-by-step instructions for iPhone, Android and Thunderbird are in Settings › Phones &amp; other apps.</p>
  </> },
  { id: 'safe', title: 'Staying safe', body: () => <>
    <ul>
      <li>IT will never ask for your password by email. Do not type it into a page you reached from a link in a message.</li>
      <li>Check the real address next to the sender's name; click the <strong>To:</strong> line to see every address.</li>
      <li>Use <strong>Report junk</strong> for spam and <strong>Block sender</strong> for people you never want to hear from.</li>
      <li>Change your password in Settings › Accounts. Every other device then needs the new password.</li>
      <li>On a shared computer, do not tick “Keep me signed in”, and sign out when you are done.</li>
    </ul>
  </> },
  { id: 'keys', title: 'Keyboard shortcuts', body: () => <p>Press <K>?</K> anywhere in Mail to see every shortcut.</p> },
  { id: 'help', title: 'Getting help', body: () => <HelpContact /> },
];

function HelpContact() {
  const { me } = useApp();
  const domain = me.primary.split('@')[1];
  return <p>Contact your IT team, or write to <a href={'mailto:postmaster@' + domain}>postmaster@{domain}</a>. Say what you tried and what you saw; a screenshot helps.</p>;
}

export function HelpView({ section }: { section?: string }) {
  const cur = PAGES.find((p) => p.id === section) || PAGES[0];
  return (
    <>
      <nav class="folders" aria-label="Help topics">
        <div class="help-title">Help</div>
        <div class="folder-list">
          {PAGES.map((p) => <a key={p.id} class={cx('folder', p.id === cur.id && 'on')} href={href({ view: 'help', section: p.id })} aria-current={p.id === cur.id ? 'page' : undefined}><span class="f-l">{p.title}</span></a>)}
        </div>
      </nav>
      <main id="main" class="main help">
        <article class="help-body"><h1>{cur.title}</h1>{cur.body()}</article>
      </main>
    </>
  );
}
