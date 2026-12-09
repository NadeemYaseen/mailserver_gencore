# SPDX-License-Identifier: GPL-3.0-or-later
"""Parse raw RFC 5322 messages and turn their bodies into safe HTML for the reading pane.

Safety model (defence in depth):
  1. nh3 (ammonia) keeps only an allow-list of tags/attributes/CSS properties; scripts, forms, iframes, event
     handlers and javascript: URLs cannot survive.
  2. Remote pictures (http/https) are removed unless the user chose "Show pictures" for that message.
  3. The client shows the result in a sandboxed iframe without allow-scripts, under a CSP that also blocks
     any remote load the user has not allowed (so CSS url() tracking pixels cannot fire either).
"""
import email
import html as htmllib
import re
import urllib.parse
from email import policy
from email.header import decode_header, make_header

import nh3

TAGS = {
    "a", "abbr", "address", "b", "big", "blockquote", "br", "caption", "center", "cite", "code", "col", "colgroup",
    "dd", "del", "dfn", "div", "dl", "dt", "em", "font", "h1", "h2", "h3", "h4", "h5", "h6", "hr", "i", "img", "ins",
    "kbd", "li", "mark", "ol", "p", "pre", "q", "s", "small", "span", "strike", "strong", "style", "sub", "sup",
    "table", "tbody", "td", "tfoot", "th", "thead", "tr", "tt", "u", "ul", "wbr",
}
_COMMON = {"style", "align", "valign", "dir", "lang", "title", "width", "height", "bgcolor", "class", "id"}
ATTRS = {
    "*": _COMMON,
    "a": {"href", "name"},
    "img": {"src", "alt", "border", "hspace", "vspace"},
    "font": {"color", "face", "size"},
    "table": {"border", "cellpadding", "cellspacing", "background", "frame", "rules"},
    "td": {"colspan", "rowspan", "nowrap", "background"},
    "th": {"colspan", "rowspan", "nowrap", "background", "scope"},
    "col": {"span"},
    "colgroup": {"span"},
    "ol": {"start", "type", "reversed"},
    "li": {"value", "type"},
    "blockquote": {"cite", "type"},
    "hr": {"size", "noshade", "color"},
}
# CSS properties kept in style="" attributes. Anything that can take a url() (background, background-image,
# list-style-image, content, cursor, ...) is deliberately missing.
CSS = {
    "background-color", "border", "border-bottom", "border-bottom-color", "border-bottom-style", "border-bottom-width",
    "border-collapse", "border-color", "border-left", "border-left-color", "border-left-style", "border-left-width",
    "border-radius", "border-right", "border-right-color", "border-right-style", "border-right-width", "border-spacing",
    "border-style", "border-top", "border-top-color", "border-top-style", "border-top-width", "border-width", "clear",
    "color", "direction", "display", "float", "font", "font-family", "font-size", "font-style", "font-variant",
    "font-weight", "height", "letter-spacing", "line-height", "list-style-type", "margin", "margin-bottom",
    "margin-left", "margin-right", "margin-top", "max-height", "max-width", "min-height", "min-width", "overflow",
    "padding", "padding-bottom", "padding-left", "padding-right", "padding-top", "table-layout", "text-align",
    "text-decoration", "text-indent", "text-transform", "vertical-align", "visibility", "white-space", "width",
    "word-break", "word-spacing", "word-wrap", "mso-line-height-rule",
}
URL_SCHEMES = {"http", "https", "mailto", "tel", "data", "cid"}
_CID_RE = re.compile(r"""(\b(?:src|background)\s*=\s*)(["']?)cid:([^"'\s>]+)\2""", re.I)
_URL_RE = re.compile(r"""(https?://[^\s<>"']+[^\s<>"'.,;:!?)\]])""")


def dh(value):
    """Decode an RFC 2047 header (bytes or str) to text, never raising."""
    if value is None:
        return ""
    if isinstance(value, bytes):
        value = value.decode("utf-8", "replace")
    try:
        return str(make_header(decode_header(value)))
    except Exception:
        return value


def parse(raw):
    return email.message_from_bytes(raw, policy=policy.default)


def addresses(msg, header):
    out = []
    try:
        h = msg[header]
        for a in (h.addresses if h is not None else ()):
            out.append({"name": a.display_name or "", "email": a.addr_spec or ""})
    except Exception:
        v = msg.get(header)
        if v:
            out.append({"name": "", "email": dh(str(v))})
    return out


def _text(part):
    try:
        return part.get_content()
    except Exception:
        payload = part.get_payload(decode=True) or b""
        return payload.decode(part.get_content_charset() or "utf-8", "replace")


def _leaves(msg):
    """Leaf parts in a stable order; the index is the part id used by the attachment URLs."""
    return [p for p in msg.walk() if not p.is_multipart()]


def plain_to_html(text):
    esc = htmllib.escape(text)
    esc = _URL_RE.sub(r'<a href="\1">\1</a>', esc)
    return '<div style="white-space: pre-wrap; word-wrap: break-word">%s</div>' % esc


_STYLE_BLOCK = re.compile(r"(?is)<style[^>]*>(.*?)</style>")
_CSS_RULE = re.compile(r"([^{}]+)\{([^{}]*)\}")
_SIMPLE_SEL = re.compile(r"^([a-z][a-z0-9]*)?(?:\.([\w-]+))?$", re.I)
_START_TAG = re.compile(r"<([a-zA-Z][a-zA-Z0-9]*)(\s[^<>]*?)?(/?)>")
_ATTR_CLASS = re.compile(r"""\bclass\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s>]+))""", re.I)
_ATTR_STYLE = re.compile(r"""\bstyle\s*=\s*(?:"([^"]*)"|'([^']*)')""", re.I)


def inline_css(html_in):
    """Copy simple <style> rules (tag, .class, tag.class) onto the elements as inline styles.

    Outlook/Word mail puts its paragraph spacing in the style sheet (p.MsoNormal {margin:0}); a quote must drop the
    sheet (it would restyle the app), so without this every line gets default paragraph margins and each reply round
    spreads the text further apart. Inline styles already on an element still win; anything complex is ignored."""
    blocks = _STYLE_BLOCK.findall(html_in)
    if not blocks:
        return html_in
    css = re.sub(r"(?s)/\*.*?\*/", "", " ".join(blocks)).replace("<!--", " ").replace("-->", " ")
    css = re.sub(r"(?is)@media[^{]*\{(?:[^{}]*\{[^{}]*\})*[^{}]*\}", " ", css)      # @media { rule { } ... }
    css = re.sub(r"(?is)@[a-z-]+[^{;]*(\{[^{}]*\}|;)", " ", css)                     # @font-face, @page, @import
    rules = {}
    for sels, decl in _CSS_RULE.findall(css):
        decl = decl.strip().strip(";")
        if not decl:
            continue
        for sel in sels.split(","):
            m = _SIMPLE_SEL.match(sel.strip())
            if m and (m.group(1) or m.group(2)):
                rules.setdefault(((m.group(1) or "").lower(), (m.group(2) or "").lower()), []).append(decl)
    if not rules:
        return html_in

    def repl(m):
        tag = m.group(1).lower()
        if tag in ("style", "script", "head", "html", "meta", "title"):
            return m.group(0)
        attrs = m.group(2) or ""
        cm = _ATTR_CLASS.search(attrs)
        classes = (next((g for g in cm.groups() if g is not None), "") if cm else "").lower().split()
        add = list(rules.get((tag, ""), []))
        for c in classes:
            add += rules.get(("", c), [])
        for c in classes:
            add += rules.get((tag, c), [])
        if not add:
            return m.group(0)
        sm = _ATTR_STYLE.search(attrs)
        own = htmllib.unescape(next((g for g in sm.groups() if g is not None), "")) if sm else ""
        style = "; ".join(add + ([own] if own.strip() else []))
        attr = ' style="%s"' % style.replace("&", "&amp;").replace('"', "&quot;")
        attrs = (attrs[:sm.start()] + attr.strip() + attrs[sm.end():]) if sm else attrs + attr
        return "<%s%s%s>" % (m.group(1), attrs, m.group(3))
    return _START_TAG.sub(repl, html_in)


def sanitize(html_in, allow_remote, cid_url, quote=False, own_prefix=None):
    """Return (clean_html, remote_count, blocked_count).

    quote=True is for HTML that will live inside the app page itself (reply/forward quotes, outgoing mail):
    <style> blocks, id and class are removed so the message cannot restyle the app.
    own_prefix: extra src prefix to keep (our own /app/api/ image URLs in outgoing HTML).
    """
    if quote:
        html_in = inline_css(html_in)      # keep the sender's layout (Outlook spacing) once the style sheet is dropped
    # Rewrite cid: references to our own URL first (cid: is not an allowed scheme).
    marker = cid_url("")
    html_in = _CID_RE.sub(lambda m: '%s"%s"' % (m.group(1), cid_url(m.group(3))), html_in)
    stats = {"remote": 0, "blocked": 0}

    def attribute_filter(tag, attr, value):
        v = value.strip()
        lv = v.lower()
        if attr in ("src", "background"):
            if v.startswith(marker) or (own_prefix and v.startswith(own_prefix)):
                return v
            if lv.startswith("//"):
                v, lv = "https:" + v, "https:" + lv
            if lv.startswith(("http://", "https://")):
                stats["remote"] += 1
                if not allow_remote:
                    stats["blocked"] += 1
                    return None
                return v
            if tag == "img" and lv.startswith("data:image/") and not lv.startswith("data:image/svg"):
                return v
            return None
        if attr == "href":
            if lv.startswith(("http://", "https://", "mailto:", "tel:")) or lv.startswith("#"):
                return v
            return None
        if attr in ("id", "class"):
            return None if quote else re.sub(r"[^\w\s-]", "", v)[:200]
        if attr == "style":
            return _clean_style(v)
        return value

    clean = nh3.clean(
        html_in,
        tags=TAGS - {"style"} if quote else TAGS,
        clean_content_tags={"script", "noscript", "iframe", "object", "embed", "template", "title", "head", "svg", "math"} | ({"style"} if quote else set()),
        attributes=ATTRS,
        attribute_filter=attribute_filter,
        url_schemes=URL_SCHEMES,
        link_rel="noopener noreferrer",
        set_tag_attribute_values={"a": {"target": "_blank"}},
        strip_comments=True,
    )
    return clean, stats["remote"], stats["blocked"]


_BAD_CSS = re.compile(r"url\s*\(|expression|javascript:|@import|behavior|-moz-binding|\\", re.I)


def _clean_style(style):
    """Keep only allow-listed CSS properties whose values cannot load anything."""
    keep = []
    for decl in style.split(";"):
        if ":" not in decl:
            continue
        prop, val = decl.split(":", 1)
        prop, val = prop.strip().lower(), val.strip()
        if prop in CSS and val and not _BAD_CSS.search(val) and len(val) < 300:
            keep.append("%s: %s" % (prop, val))
    return "; ".join(keep) or None


def body(msg, allow_remote, cid_url):
    """Pick the best body and return dict(html, remote, blocked, plain)."""
    part = msg.get_body(preferencelist=("html", "plain"))
    if part is None:
        return {"html": "", "remote": 0, "blocked": 0, "plain": True}
    text = _text(part)
    if part.get_content_subtype() == "html":
        clean, remote, blocked = sanitize(text, allow_remote, cid_url)
        return {"html": clean, "remote": remote, "blocked": blocked, "plain": False}
    return {"html": plain_to_html(text), "remote": 0, "blocked": 0, "plain": True}


def html_to_text(html_in):
    text = re.sub(r"(?is)<(style|script|head)[^>]*>.*?</\1>", "", html_in)
    text = re.sub(r'(?is)<a\s[^>]*href="(https?://[^"]+)"[^>]*>(.*?)</a>', lambda m: m.group(2) if m.group(1) in m.group(2) else "%s <%s>" % (m.group(2), m.group(1)), text)
    text = re.sub(r"(?i)<li[^>]*>", "\n• ", text)
    # table cells: "a | b | c" per row instead of "abc"; line breaks inside a cell become spaces
    text = re.sub(r"(?is)<t([dh])\b[^>]*>(.*?)</t\1>", lambda m: re.sub(r"(?i)<br\s*/?>|</p>|</div>", " ", m.group(2)) + " | ", text)
    text = re.sub(r"(?i)<br\s*/?>|</p>|</div>|</tr>|</h\d>|</li>|<hr[^>]*>", "\n", text)
    text = htmllib.unescape(re.sub(r"<[^>]+>", "", text)).replace("\xa0", " ")
    text = re.sub(r"[ \t]*\|[ \t]*\n", "\n", text)
    text = re.sub(r"[ \t]+\n", "\n", text)
    return re.sub(r"\n{3,}", "\n\n", text).strip()


def plain_body(msg):
    """Plain-text version of a message."""
    part = msg.get_body(preferencelist=("plain", "html"))
    if part is None:
        return ""
    text = _text(part)
    return html_to_text(text) if part.get_content_subtype() == "html" else text.strip()


def quote_html(msg, allow_remote, cid_url):
    """Body HTML that is safe to place inside the app page (compose editor)."""
    part = msg.get_body(preferencelist=("html", "plain"))
    if part is None:
        return ""
    text = _text(part)
    if part.get_content_subtype() == "html":
        return sanitize(text, allow_remote, cid_url, quote=True)[0]
    return plain_to_html(text)


_CID_REF = re.compile(r"cid:([^\"'\s>)]+)", re.I)


def referenced_cids(msg):
    """Content-IDs used by the message's HTML (decoded, so quoted-printable/base64 bodies are covered)."""
    refs = set()
    for p in _leaves(msg):
        if p.get_content_type() == "text/html":
            try:
                html = p.get_content()
            except Exception:  # noqa: BLE001
                html = (p.get_payload(decode=True) or b"").decode("latin-1", "replace")
            refs.update(urllib.parse.unquote(m).strip("<>").lower() for m in _CID_REF.findall(html))
    return refs


def attachments(msg):
    body_parts = set()
    for pref in (("html",), ("plain",)):
        b = msg.get_body(preferencelist=pref)
        if b is not None:
            body_parts.add(id(b))
    out = []
    for i, p in enumerate(_leaves(msg)):
        if id(p) in body_parts:
            continue
        name = p.get_filename()
        disp = (p.get_content_disposition() or "").lower()
        cid = (p.get("Content-ID") or "").strip().strip("<>")
        ctype = p.get_content_type()
        if not name and disp != "attachment" and not (ctype.startswith("image/") and cid):
            continue
        try:
            size = len(p.get_payload(decode=True) or b"")
        except Exception:
            size = 0
        out.append({
            "part": i, "name": dh(name) if name else (cid or "attachment"), "type": ctype, "size": size,
            "inline": bool(cid) and disp != "attachment", "cid": cid,
        })
    return out


def part_by_index(msg, idx):
    leaves = _leaves(msg)
    if 0 <= idx < len(leaves):
        return leaves[idx]
    return None


def part_by_cid(msg, cid):
    for p in _leaves(msg):
        if (p.get("Content-ID") or "").strip().strip("<>") == cid:
            return p
    return None
