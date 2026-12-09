#!/usr/bin/env python3
# SPDX-License-Identifier: GPL-3.0-or-later
"""Capture reference screenshots of every webmail screen (light + dark, desktop + mobile).

The screenshots are the visual spec for the new GenCore webmail frontend (roadmap v0.1b).
Needs Playwright with Chromium and root (to reset the demo user's saved UI settings between runs).
Signs in with the demo mailbox (DEMO_USER / DEMO_PW). Every screen starts from a fresh page load,
so one failed step cannot spoil the next.
Usage: capture-webmail.py OUT_DIR [host]   (ONLY=desktop-light|desktop-dark|mobile-light|mobile-dark to limit)
"""
import os
import subprocess
import sys

from playwright.sync_api import sync_playwright

U, PW = os.environ["DEMO_USER"], os.environ["DEMO_PW"]
OUT = sys.argv[1]
HOST = sys.argv[2] if len(sys.argv) > 2 else "mail.azzmedical.info"
BASE = f"https://{HOST}/app/"
os.makedirs(OUT, exist_ok=True)
done, failed = [], []


def reset_ui_settings(dark=False):
    """The app keeps theme, layout and menu state per user on the server; start every run from defaults.
    Dark mode is set the same way (its toggle button is hidden on phones)."""
    q = "DELETE FROM zcommail.user_settings WHERE email=%s;" % repr(U)
    if dark:
        q += "INSERT INTO zcommail.user_settings (email, data, updated) VALUES (%s, '{\"dark\": true}', UNIX_TIMESTAMP());" % repr(U)
    subprocess.run(["mysql", "-e", q], check=True)


def btn(pg, name, exact=False):
    return pg.get_by_role("button", name=name, exact=exact).first


def fresh(pg):
    pg.goto(BASE)
    pg.wait_for_selector('[aria-label="Message list"]', state="attached", timeout=15000)
    pg.wait_for_timeout(1200)


def capture(pg, name, fn=None):
    try:
        fresh(pg)
        if fn:
            fn()
        pg.wait_for_timeout(900)
        pg.screenshot(path=os.path.join(OUT, name + ".png"))
        done.append(name)
    except Exception as e:  # keep going; report what failed
        failed.append(f"{name}: {str(e).splitlines()[0][:140]}")


def login(pg):
    pg.goto(BASE)
    pg.get_by_label("Email address").fill(U)
    pg.get_by_label("Password").fill(PW)
    pg.get_by_role("button", name="Sign in").click()
    pg.wait_for_selector('[aria-label="Message list"]', state="attached", timeout=15000)


def open_msg(pg, text):
    pg.get_by_text(text).first.click()
    pg.wait_for_timeout(1200)


def folder(pg, name):
    btn(pg, name).click()
    pg.wait_for_timeout(1000)


def settings(pg, section):
    btn(pg, "Settings", True).click()
    pg.wait_for_timeout(700)
    nav = pg.get_by_role("navigation", name="Settings sections")
    try:
        nav.get_by_role("button", name=section).click(timeout=3000)
    except Exception:
        nav.get_by_text(section).first.click()


def row_select(pg):
    for subj in ("Invoice INV-20431 for December", "Meeting notes — equipment purchase"):
        pg.get_by_text(subj.split(" —")[0]).first.hover()
        pg.get_by_label("Select " + subj).check(force=True)


def row_menu(pg, which):
    pg.get_by_text("Meeting notes").first.hover()
    btn(pg, which).click()


SETTINGS = ["Accounts", "Signatures", "Writing", "Automatic replies", "Rules", "Junk email",
            "Appearance", "Notifications", "Phones & other apps"]   # "Change password" sits under Accounts


def screens(pg, p, mobile=False):
    capture(pg, p + "02-inbox")
    capture(pg, p + "03-message-html", lambda: open_msg(pg, "Holiday opening hours"))
    if mobile:
        capture(pg, p + "04-menu", lambda: btn(pg, "Main menu").click())
        capture(pg, p + "05-compose", lambda: btn(pg, "Compose").click())
        capture(pg, p + "06-calendar", lambda: btn(pg, "Calendar", True).click())
        capture(pg, p + "07-settings", lambda: (btn(pg, "Account menu").click(), pg.wait_for_timeout(500),
                                                pg.get_by_role("menuitem", name="Manage accounts").click()))
        return
    capture(pg, p + "04-message-attachment", lambda: open_msg(pg, "Weekly staff rota"))
    capture(pg, p + "05-conversation", lambda: open_msg(pg, "Clinic workflow review"))
    capture(pg, p + "06-row-hover-actions", lambda: pg.get_by_text("Invoice INV-20431").first.hover())
    capture(pg, p + "07-selection-toolbar", lambda: row_select(pg))
    capture(pg, p + "08-snooze-menu", lambda: row_menu(pg, "Snooze"))
    capture(pg, p + "09-more-actions", lambda: row_menu(pg, "More actions"))
    capture(pg, p + "10-other-tab", lambda: pg.get_by_role("tab", name="Other").click())
    capture(pg, p + "11-search", lambda: (pg.get_by_placeholder("Search mail").fill("clinic"), pg.keyboard.press("Enter"),
                                          pg.wait_for_timeout(1500)))
    capture(pg, p + "12-sent", lambda: folder(pg, "Sent"))
    capture(pg, p + "13-junk-message", lambda: (folder(pg, "Junk"), open_msg(pg, "You have WON")))
    capture(pg, p + "14-compose", lambda: btn(pg, "Compose").click())
    capture(pg, p + "15-account-menu", lambda: btn(pg, "Account menu").click())
    capture(pg, p + "16-reading-pane-menu", lambda: btn(pg, "Reading pane position").click())
    capture(pg, p + "17-help", lambda: btn(pg, "Help").click())
    for i, sec in enumerate(SETTINGS):
        slug = sec.lower().replace(" & ", "-").replace(" ", "-")
        capture(pg, f"{p}{20 + i}-settings-{slug}", lambda sec=sec: settings(pg, sec))
    capture(pg, p + "40-calendar-week", lambda: btn(pg, "Calendar", True).click())
    capture(pg, p + "41-calendar-event", lambda: (btn(pg, "Calendar", True).click(), pg.wait_for_timeout(1500),
                                                 pg.get_by_text("Staff meeting").first.click()))
    capture(pg, p + "42-calendar-new-event", lambda: (btn(pg, "Calendar", True).click(), btn(pg, "New event").click()))
    capture(pg, p + "50-people", lambda: btn(pg, "People", True).click())
    capture(pg, p + "51-people-contact", lambda: (btn(pg, "People", True).click(), pg.wait_for_timeout(1000),
                                                 pg.get_by_text("Dr. Ayesha Khan").first.click()))
    capture(pg, p + "52-company-directory", lambda: (btn(pg, "People", True).click(),
                                                    pg.get_by_role("tab", name="Company directory").click()))
    # last: collapse the menu (a saved setting), capture, then expand again
    capture(pg, p + "18-collapsed-menu", lambda: btn(pg, "Main menu").click())
    fresh(pg)
    btn(pg, "Main menu").click()


def run(b, theme, mobile):
    reset_ui_settings(dark=theme == "dark")
    kw = dict(viewport={"width": 390, "height": 844}, device_scale_factor=2, is_mobile=True, has_touch=True) if mobile \
        else dict(viewport={"width": 1440, "height": 900})
    ctx = b.new_context(**kw)
    pg = ctx.new_page()
    pg.set_default_timeout(6000)
    p = f"{'mobile' if mobile else 'desktop'}-{theme}-"
    if theme == "light":
        pg.goto(BASE)
        pg.wait_for_timeout(1200)
        pg.screenshot(path=os.path.join(OUT, p + "01-sign-in.png"))
        done.append(p + "01-sign-in")
    login(pg)
    screens(pg, p, mobile)
    ctx.close()


with sync_playwright() as pw:
    browser = pw.chromium.launch(args=[f"--host-resolver-rules=MAP {HOST} 127.0.0.1"])
    for theme in ("light", "dark"):
        for mobile in (False, True):
            if os.environ.get("ONLY", f"{'mobile' if mobile else 'desktop'}-{theme}") == f"{'mobile' if mobile else 'desktop'}-{theme}":
                run(browser, theme, mobile)
    browser.close()
reset_ui_settings()

print(f"captured {len(done)} screenshots into {OUT}")
for f in failed:
    print("FAILED", f)
