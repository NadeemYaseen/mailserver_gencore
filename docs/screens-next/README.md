# New webmail: parity screenshots (roadmap W-09)

Captured with `tools/capture-webmail-next.py` from `webmail/next` (demo mailbox, 1440×900 desktop and 390×844 mobile,
light and dark). Every file has the same name as its reference in `docs/screens/` (the first app), so the two can be
compared one to one.

## Result (2026-12-09)
All 78 reference screens are reproduced. Differences are deliberate:

| Screen | First app | New app |
|---|---|---|
| Brand | "Gen Core Mail", Google-blue accent, envelope logo | "GenCore Mail", GenCore blue (#0054a6), own G-envelope logo and icon set |
| 01 sign-in | Centred card | Same centred card, refined: soft brand background, show password, Mail · Calendar · Contacts strip, support address |
| 16 reading pane | Menu with "right / bottom / off" | One toggle (right / off): `16-reading-pane-off` instead of `16-reading-pane-menu` |
| 17 help | In-app help pages | Same idea, rewritten text (`#/help`) |
| 28 phones | Says calendar sync is office-only | `/dav` is public since 2026-12-09: note removed; adds mail-app settings |
| Theme | Light unless the user picks dark | Follows the device by default |
| HTML mail in dark mode | Shown as is | Shown on a light "paper" so senders' colours stay readable |

New in the new app (not in the reference set): keyboard-shortcut sheet (`?`), Scheduled view with send now / cancel,
Settings › Writing (undo-send delay, warnings), unread count in the title and app badge, accessibility audit (axe-core)
with no violations on 7 screens in light and dark.
