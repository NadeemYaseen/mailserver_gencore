#!/usr/bin/env python3
# SPDX-License-Identifier: GPL-3.0-or-later
"""Capture the new webmail (webmail/next) with the same screen names as tools/capture-webmail.py (roadmap W-09).

Compare docs/screens/<name>.png (first app) with docs/screens-next/<name>.png. Signs in with the demo mailbox
(password from /root/.gencore-demo, so run as root) against a running `npm run preview` (default) or a host.
Usage: capture-webmail-next.py OUT_DIR [base-url]   (ONLY=desktop-light|desktop-dark|mobile-light|mobile-dark to limit)
"""
import os
import sys

from playwright.sync_api import sync_playwright

OUT = sys.argv[1] if len(sys.argv) > 1 else "docs/screens-next"
BASE = sys.argv[2] if len(sys.argv) > 2 else "http://localhost:5174/app-next/"
USER = "demo@azzmedical.info"
PW = [ln.split("=", 1)[1].strip() for ln in open("/root/.gencore-demo") if ln.startswith("DEMO_PW=")][0]
os.makedirs(OUT, exist_ok=True)
done, failed = [], []


def reset_ui(pg):
    """Default layout for every run: theme follows the device, reading pane on the right, Focused/Other on."""
    pg.evaluate("""async () => {
      const me = await (await fetch('/app/api/me')).json();
      const s = Object.assign({}, me.settings, {theme: 'system', readingPane: 'right', focused: true, density: 'roomy', navCollapsed: false});
      await fetch('/app/api/settings', {method: 'PUT', headers: {'Content-Type': 'application/json', 'X-ZM': '1'}, body: JSON.stringify({settings: s})});
    }""")


def fresh(pg, hash_=""):
    pg.goto("about:blank")              # a hash-only change would not reload the app
    pg.goto(BASE + hash_)
    pg.wait_for_selector(".msg-row[data-uid], .tgrid, .person, .help-body, .modal.settings", timeout=20000)
    pg.wait_for_timeout(700)


def capture(pg, name, fn=None, hash_=""):
    try:
        fresh(pg, hash_)
        if fn:
            fn()
            pg.wait_for_timeout(900)
        pg.screenshot(path=os.path.join(OUT, name + ".png"))
        done.append(name)
    except Exception as e:  # noqa: BLE001  (one failed screen must not stop the run)
        failed.append("%s: %s" % (name, str(e).splitlines()[0][:160]))


def open_msg(pg, text):
    pg.locator(".msg-row", has_text=text).first.click()
    pg.wait_for_selector(".mail-body iframe, .conv-count", timeout=10000)


def folder(pg, label):
    pg.locator(".folders .folder", has_text=label).first.click()
    pg.wait_for_timeout(1200)


def row(pg, text):
    return pg.locator(".msg-row", has_text=text).first


def screens(pg, p, mobile):
    capture(pg, p + "02-inbox")
    capture(pg, p + "03-message-html", lambda: open_msg(pg, "Holiday opening hours"))
    if mobile:
        capture(pg, p + "04-menu", lambda: pg.click("button[aria-label='Main menu']"))
        capture(pg, p + "05-compose", lambda: (pg.keyboard.press("c"), pg.wait_for_selector(".compose .ed-area")))
        capture(pg, p + "06-calendar", hash_="#/calendar")
        capture(pg, p + "07-settings", hash_="#/settings/accounts")
        return
    capture(pg, p + "04-message-attachment", lambda: open_msg(pg, "Weekly staff rota"))
    capture(pg, p + "05-conversation", lambda: open_msg(pg, "Clinic workflow review"))
    capture(pg, p + "06-row-hover-actions", lambda: row(pg, "Invoice INV-20431").hover())
    capture(pg, p + "07-selection-toolbar", lambda: (row(pg, "Invoice INV-20431").hover(), row(pg, "Invoice INV-20431").locator(".row-check").check()))
    capture(pg, p + "08-snooze-menu", lambda: (row(pg, "Invoice INV-20431").hover(), row(pg, "Invoice INV-20431").locator("button[aria-label=Snooze]").click()))
    capture(pg, p + "09-more-actions", lambda: (row(pg, "Dr. Ayesha Khan").hover(), row(pg, "Dr. Ayesha Khan").locator("button[aria-label='More actions']").click()))
    capture(pg, p + "10-other-tab", lambda: pg.get_by_role("tab", name="Other").click())
    capture(pg, p + "11-search", lambda: (pg.fill("input[aria-label='Search mail']", "clinic"), pg.keyboard.press("Enter"), pg.wait_for_selector(".search-head")))
    capture(pg, p + "12-sent", lambda: folder(pg, "Sent"))
    capture(pg, p + "13-junk-message", lambda: (folder(pg, "Junk"), open_msg(pg, "You have WON")))
    capture(pg, p + "14-compose", lambda: (pg.click(".compose-btn"), pg.wait_for_selector(".compose .ed-area")))
    capture(pg, p + "15-account-menu", lambda: pg.click(".avatar-btn"))
    capture(pg, p + "16-reading-pane-off", lambda: (pg.click("button[aria-label='Reading pane']"), pg.wait_for_timeout(500), open_msg(pg, "Holiday opening hours")))
    pg.evaluate("() => 0")
    reset_ui(pg)
    capture(pg, p + "17-help", hash_="#/help")
    capture(pg, p + "18-collapsed-menu", lambda: pg.click("button[aria-label='Main menu']"))
    reset_ui(pg)
    for i, s in enumerate(["accounts", "signatures", "writing", "autoreply", "rules", "junk", "appearance", "notifications", "phones"]):
        names = ["accounts", "signatures", "writing", "automatic-replies", "rules", "junk-email", "appearance", "notifications", "phones-other-apps"]
        capture(pg, p + "%d-settings-%s" % (20 + i, names[i]), hash_="#/settings/" + s)
    capture(pg, p + "40-calendar-week", hash_="#/calendar")
    capture(pg, p + "41-calendar-event", lambda: pg.locator(".tg-col .ev").first.click(), hash_="#/calendar")
    capture(pg, p + "42-calendar-new-event", lambda: (pg.click(".new-ev"), pg.wait_for_selector(".ev-form")), hash_="#/calendar")
    capture(pg, p + "50-people", hash_="#/people")
    capture(pg, p + "51-people-contact", lambda: pg.locator(".person").first.click(), hash_="#/people")
    capture(pg, p + "52-company-directory", lambda: (pg.click("text=Company directory"), pg.wait_for_selector(".person")), hash_="#/people")


def run(b, theme, mobile):
    kind = ("mobile" if mobile else "desktop") + "-" + theme
    if os.environ.get("ONLY", kind) != kind:
        return
    ctx = b.new_context(viewport={"width": 390, "height": 844} if mobile else {"width": 1440, "height": 900}, color_scheme=theme,
                        is_mobile=mobile, has_touch=mobile, timezone_id="Asia/Karachi")
    pg = ctx.new_page()
    pg.goto(BASE)
    pg.wait_for_selector(".signin-form")
    pg.wait_for_timeout(300)
    pg.screenshot(path=os.path.join(OUT, kind + "-01-sign-in.png"))
    done.append(kind + "-01-sign-in")
    pg.fill("input[type=email]", USER)
    pg.fill("input[type=password]", PW)
    pg.click("button.primary")
    pg.wait_for_selector(".msg-row[data-uid]")
    reset_ui(pg)
    screens(pg, kind + "-", mobile)
    ctx.close()


with sync_playwright() as p:
    browser = p.chromium.launch()
    for mob in (False, True):
        for th in ("light", "dark"):
            run(browser, th, mob)
    browser.close()
print("captured %d screens into %s" % (len(done), OUT))
for f in failed:
    print("FAILED", f)
