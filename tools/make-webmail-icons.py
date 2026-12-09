#!/usr/bin/env python3
# SPDX-License-Identifier: GPL-3.0-or-later
"""Render the PWA icons of the new webmail from webmail/next/public/logo.svg (needs Playwright + Chromium).

Writes icons/icon-192.png, icon-512.png, maskable-512.png (logo inside the safe zone on the brand colour),
apple-touch-icon.png (180) and badge-96.png (white glyph on transparent, for Android's status bar).
Usage: python3 tools/make-webmail-icons.py
"""
import os
import re
from playwright.sync_api import sync_playwright

ROOT = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "webmail", "next", "public")
logo = open(os.path.join(ROOT, "logo.svg")).read()
inner = re.search(r"<svg[^>]*>(.*)</svg>", logo, re.S).group(1)
inner = re.sub(r"<!--.*?-->", "", inner, flags=re.S)
glyph = re.sub(r"<rect[^>]*/>", "", inner)                                   # the G and the flap, without the tile

def svg(body, bg="transparent", pad=0.0):
    s = 64 / (1 - 2 * pad)
    o = -(s - 64) / 2
    return f'<svg xmlns="http://www.w3.org/2000/svg" viewBox="{o} {o} {s} {s}"><rect x="{o}" y="{o}" width="{s}" height="{s}" fill="{bg}"/>{body}</svg>'

jobs = {
    "icon-192.png": (svg(inner), 192), "icon-512.png": (svg(inner), 512), "apple-touch-icon.png": (svg(inner, "#0054a6", 0.0), 180),
    "maskable-512.png": (svg(glyph, "#0054a6", 0.12), 512),
    "badge-96.png": (svg(re.sub(r'stroke="#[0-9a-fA-F]+"', 'stroke="#fff"', glyph)), 96),
}
with sync_playwright() as p:
    b = p.chromium.launch()
    pg = b.new_page()
    for name, (src, size) in jobs.items():
        pg.set_viewport_size({"width": size, "height": size})
        pg.set_content(f'<html><body style="margin:0;background:transparent">{src.replace("<svg ", f"<svg width=\"{size}\" height=\"{size}\" ", 1)}</body></html>')
        pg.screenshot(path=os.path.join(ROOT, "icons", name), omit_background=True)
        print("wrote", name)
    b.close()
