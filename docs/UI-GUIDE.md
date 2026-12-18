# GenCore UI guide: keep the look, raise the "wow"

**Rule zero:** every new screen must look like it was always part of GenCore. Users who know the current panel or webmail must not notice a seam. "Wow" comes from polish and motion on top of the existing language, **never** from a new design system.

There are two UIs with two distinct languages. Do not mix them.

---

## 1. Admin panel ("Email Panel", `panel/`)

### Stack
- **Tabler 1.7.4** (Bootstrap 5 based, vendored, MIT) + **ApexCharts 3.54.1** (MIT). No CDN or external requests.
- Server-rendered PHP 8.4. Every page calls `layout_start($title, $active, $opt)` / `layout_end()` from `layout.php`.
- `style.css` maps panel tokens onto Tabler tokens, then adds the shell, components and legacy classes. `legacy.css` is older and should be phased out.
- `app.js` (vanilla, about 190 lines): theme toggle, address-bar cleaning (always shows `/admin`), charts, global search, confirm modal, toasts, clickable rows, password generator.

### Shell anatomy (keep exactly)
- **Dark vertical sidebar** (`--side:#182433`, hover `#22324a`, text `#9aa8bd`, strong `#f2f5f9`). It has:
  - a brand block: a 34 px rounded square in Tabler primary with the mail icon, then **Email Panel** in bold over `PANEL_BRAND` in small text;
  - group titles in 10.5 px uppercase with letter-spacing .08em in `#6c7a91`: *Overview · Domains · Mail flow · Security · Administration*;
  - the active item filled with the primary colour at 90 % and white text; badges on items (queue count, red alert count);
  - a user block at the bottom: avatar letter, email, "My security · Sign out".
- **Sticky top bar** (56 px, surface colour, bottom border): a global search with `/` shortcut and a grouped results dropdown, a **health dot** (green, yellow when stale, red when down; animated), an alerts bell with a blinking badge, and a light/dark toggle (stored in localStorage `ep-theme`, defaults to the OS setting).
- **Page header:** crumbs pretitle (` › ` separated), `h2.page-title`, optional sub text, right-aligned action buttons.
- **Body:** `container-xl` (max 1560 px), `.view` = flex column, gap 16 px.
- **Footer:** "Email Panel · {brand} · {host}", small and muted.

### Components (reuse; don't reinvent)
| Need | Use |
|---|---|
| Section | `.card` (padding 16/18) with `h3` (14.5 px/600, flex with `.grow` spacer and a small link on the right) |
| KPI | `.kpi` card: 3 px primary bar on the left, uppercase label `.l`, 28 px bold tabular value `.v` with `small` unit, sub text `.s`; grid `.g-kpi` |
| Status labels | `.pill.ok / .w / .b / .n / .i` (11 px, 600, radius 4) |
| Filters and tags | `.chip` (rounded 999) |
| Segmented control | `.seg` / `.seg-sm` (chart ranges, filters) |
| Tabs inside an entity | `.tabs` + `a.tab(.on)`, URL `?tab=` (see mailbox.php: Overview, Details & signature, Access & services, Sending limit, Sign-ins, Devices, Mail log, Forwarding & filters, Audit) |
| Tables | `.tablewrap` > table; rows clickable via app.js; `.actions-cell`; `.num` / `.mono` for numbers and addresses |
| Key/value | `.kv`, `.det` (expandable detail with a mono `pre`) |
| Destructive | `.danger-zone` card + `data-confirm` (and `data-confirm-type="WORD"` for type-to-confirm) |
| Empty state | `.empty` |
| Charts | `p2_chart('flow'|'failed'|'mbox', title, opts)`: data from `api.php?a=series`, ranges 24h/7d/30d/90d |
| Quota | `.quota-bar` > `.quota-fill` |
| Feedback | `flash()`, then a `.toast-msg` alert that fades |
| Icons | `p2_icon(name)`: inline Tabler-style SVG, stroke 2. Add new icons to the `$p` map in the same style. |

### Writing style
Plain, friendly sentences ("Takes effect within a minute."), sentence case, no jargon in labels; put the technical detail in `.note`. Every action is audited (`audit_log`).

### Sign-in page
A split screen: dark `brandside` panel (decorative concentric rings, bullets about the system) and a form side. Its flows are password → TOTP or passkey → enroll → recovery codes. Keep it as the template for the **first-run setup wizard**.

---

## 2. Webmail ("GenCore Mail", `webmail/next`)

- A compiled SPA (`assets/index-*.js` + `.css`), PWA (manifest, `sw.js`, web push). **Source is not in this repo.** Obtain it from the original vendor before making UI changes; otherwise new screens must be built as a new frontend that reproduces these tokens.
- A Material-3-style mail client feel: light `--bg #f6f8fc`, panel `#fff`, accent `#0b57d0`, compose `#c2e7ff`, selection `#d3e3fd`. Dark: bg `#111316`, panel `#1e2024`, accent text `#a8c7fa`.
- The full token list (`--accent --bg --border --compose-* --danger --flag --hover --input --muted --notice --ok-* --pane --panel --rail* --row-* --sel* --star --text`) is in `assets/index-*.css`. New webmail screens **must** use only these variables.
- Features in the UI: mail (all inboxes, multiple accounts, star, snooze, scheduled send, undo, block sender, report junk / not junk, rules, automatic replies, signatures, rich editor with tables), Calendar, People (contacts), shared mailboxes, notifications with sound, keyboard shortcuts, help, install app.
- User-facing new features (app passwords, 2FA, quarantine digest, spam lists, migration from Gmail) go into **Settings** in webmail, not the admin panel.

---

## 3. "Wow" layer (additive, same language)

Do these on top of the existing tokens. Each must respect `prefers-reduced-motion` and work in dark mode.

1. **Command palette (Ctrl/⌘+K):** extend the `/` search to actions such as "Create mailbox", "Release quarantined mail" or "Unban IP", with recent items and keyboard navigation.
2. **Live dashboard:** count-up animation on KPIs, sparklines inside KPI cards, a live **mail-flow ribbon** (in → filtered → delivered → rejected, animated by real per-minute counts), and auto-refresh with a subtle "updated 5 s ago".
3. **Security Center map:** a world map of attacking IPs (offline GeoIP; `email-panel-geoupdate` already exists) with pulsing dots and click-to-ban.
4. **Skeleton loaders** instead of "Loading…"; **view transitions** (View Transitions API) between tabs; optimistic toggles.
5. **Setup wizard:** a full-screen stepper in the sign-in page's split style. DNS rows turn green live as records propagate, and confetti-free success states show a check animation.
6. **Empty states** with small line illustrations in the icon style (stroke 2, primary accent).
7. **Glass top bar** on scroll (backdrop blur over surface at 80 %), sidebar active-item slide indicator.
8. **Health dot to health popover:** hover shows per-service sparkline and uptime.
9. **Brand theming:** the primary colour and logo come from the Branding page (CSS variable `--tblr-primary`), so white-label customers get their own "wow" without a code change.

Never: new fonts, new component libraries, gradients everywhere, or changes to the sidebar structure that would break muscle memory.
