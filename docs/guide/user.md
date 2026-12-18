<!-- SPDX-License-Identifier: GPL-3.0-or-later -->
# User guide: GenCore Mail

Open `https://<your mail server>/app-next/` and sign in with your full email address and password. Tick *Keep me
signed in on this computer* only on your own device. The language can be chosen at the bottom of the sign-in page
(English, اردو, العربية).

![Inbox](../screens-next/desktop-light-02-inbox.png)

**Install it as an app:** in Chrome or Edge use *Install* in the address bar; on a phone, *Add to Home Screen*. It
then opens in its own window and can show notifications.

## Mail

- **Focused and Other**: the inbox splits personal mail from newsletters and notifications. Prefer one list? Settings →
  Appearance → Inbox.
- **Write**: *Compose*. Type a name to pick from your contacts and the company directory. *Ctrl+Enter* sends. Drafts
  save themselves.
- **Undo send**: after *Send*, a bar offers *Undo* for a few seconds (Settings → Writing sets how long).
- **Send later**: the arrow next to *Send*. Scheduled messages are in the **Scheduled** folder until they go out,
  and you can cancel or send them early there.
- **Snooze**: hides a message until a time you choose, then brings it back to the top of the inbox.
- **Star**, **Archive** (`e`), **Delete** (`#`), **Move**, **Mark as unread**: on the message or on several selected
  messages.
- **Labels**: like folders, but a message can have several and it stays where it is. Tag a message with the label
  button (on the message, or on several selected messages); pick a label under **Labels** in the folder list to see
  every message that has it. Settings → Labels renames, recolours or deletes them. Other mail apps show them as
  keywords (tags).
- **Search** looks in every folder. It understands `from:` `to:` `subject:` `label:` `has:attachment` `is:unread`
  `is:read` `is:starred` `before:2026-01-31` `after:2026-01-01`; for example `from:bank has:attachment after:2026-06-01`.
  Words in quotes stay together: `label:"Paid bills"`.
- **Rules** (Settings → Rules) sort mail as it arrives: move, mark read, star, **add labels**, forward or delete.
  *More → Create rule…* on a message starts one from that sender. *Run on the Inbox now* (the ▶ button, or the tick
  box when you save) also applies a rule to the mail already in your Inbox; forwarding is never done for old mail.
- **Junk**: *Report junk* moves the message to Junk and teaches the filter; *Not junk* does the opposite. Settings →
  Junk email blocks a sender or a whole domain.
- **Quarantine** (Settings): mail the server refused as spam. If you were expecting it, *Deliver to inbox*.
- **Images** from the internet in a message are hidden until you click *Show images*, so senders cannot tell when you
  read their mail.
- Press `?` for every keyboard shortcut.

## Calendar

- *New event*, or click a time. *Invite people* sends invitations; their answers appear on the event.
- Invitations you receive show *Accept*, *Maybe* or *Decline* in the message.
- **Rooms and equipment**: invite the room like a person. It accepts if it is free and declines if it is booked.
- Your calendar also works in phone and desktop calendar apps (Settings → Phones and other apps).

## People

Your **Contacts**, plus the **Company directory** of everyone in the organisation. People you write to are suggested
when you type an address, even if they are not in your contacts.

## Settings

| Section | What it does |
|---|---|
| Accounts | add other mailboxes you have the password for, and switch between them; change your password |
| Signatures | one for new messages and one for replies |
| Writing | undo-send time, warnings for a forgotten attachment or an empty subject |
| Automatic replies | out-of-office: dates, a message for colleagues and one for outside senders |
| Rules | sort mail on the server (move, star, forward, delete) even when the app is closed |
| Junk email | blocked senders and domains |
| Appearance | theme (light, dark, as the device), reading pane, inbox style, language, density |
| Notifications | a notification for new mail on this device, even when the app is closed |
| Phones and other apps | how to set up mail, calendar and contacts on a phone or in Outlook; iPhone profile |
| App passwords | a separate password per phone or mail app, which you can remove if the device is lost |
| Two-step sign-in | a code from an authenticator app at sign-in, plus recovery codes |
| Quarantine | see above |

## Keeping your account safe

- Turn on **Two-step sign-in**, keep the recovery codes somewhere safe, then make an **app password** for each phone
  and mail program (they cannot ask for a code).
- If a phone is lost, remove its app password. Nothing else needs to change.
- Your IT team never asks for your password by email. Use *Report junk* on messages that do.

## Signing in with your organisation's account

If your IT team has switched it on, the GenCore Mail sign-in page shows a button such as **Sign in with Microsoft**.
It uses your normal work account, including its two-step sign-in. Your mail apps (Outlook, phone mail) still use your
mailbox password or an app password.

## Sending securely

For sensitive information to someone outside the organisation, switch on the **shield** in the compose toolbar
("Send securely"). Colleagues get the message as usual; people outside get a link and open it with a one-time code
sent to their address. They can reply from the same page, and the reply arrives in your Inbox.

## Signing and encrypting (S/MIME)

If you have a personal email certificate (a `.p12` or `.pfx` file from a certificate provider or your IT team),
add it in **Settings → Email certificate**. Compose then shows two more buttons:

- **Sign** (pen): recipients can check that the message really comes from you and was not changed on the way.
- **Encrypt** (envelope): only the recipients can read it. This needs each recipient's certificate, which GenCore
  Mail collects from signed messages they send you; a warning shows who is missing.

Signed and encrypted messages you receive open as usual, with a line above the text saying who signed it and
whether the signature checks out.
