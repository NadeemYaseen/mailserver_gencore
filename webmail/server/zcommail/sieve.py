# SPDX-License-Identifier: GPL-3.0-or-later
"""Server-side rules, automatic replies and blocked senders, stored as Sieve on Dovecot via ManageSieve.

ZCOM Mail owns ONE marked block at the top of the account's active script:
    # ===== ZCOM Mail (begin) - managed by the ZCOM Mail app, edit there =====
    # zcom-mail-state: <base64 JSON of rules/autoreply/blocked>
    ...generated Sieve...
    # ===== ZCOM Mail (end) =====
Everything else in the script (the "IT folder rules" block, rules made in webmail) is kept byte for byte and runs
after our block. All `require` lines are merged into one at the top.
"""
import base64
import json
import re
import socket
import ssl

from . import config

BEGIN = "# ===== ZCOM Mail (begin) - managed by the ZCOM Mail app, edit there ====="
END = "# ===== ZCOM Mail (end) ====="
STATE = "# zcom-mail-state: "
REQ_RE = re.compile(r'^\s*require\s+(\[[^\]]*\]|"[^"]*")\s*;\s*$', re.M)
EMAIL_RE = re.compile(r"^[^@\s\"]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$")
LABEL_RE = re.compile(r"^gc-[0-9a-f]{8}$")   # label keywords, as imap.LABEL_RE
DOMAIN_RE = re.compile(r"^@?[A-Za-z0-9.-]+\.[A-Za-z]{2,}$")
DATE_RE = re.compile(r"^\d{4}-\d{2}-\d{2}$")


class SieveError(Exception):
    pass


# ── ManageSieve (RFC 5804) client, just what we need ────────────────

class Client:
    def __init__(self, user, password):
        self.sock = socket.create_connection((config.SIEVE_HOST, config.SIEVE_PORT), timeout=20)
        self.f = self.sock.makefile("rb")
        self._response()
        self._cmd("STARTTLS")
        ctx = ssl.create_default_context()
        ctx.check_hostname = False   # 127.0.0.1; chain still verified
        self.sock = ctx.wrap_socket(self.sock)
        self.f = self.sock.makefile("rb")
        self._response()             # capabilities are re-sent after STARTTLS
        token = base64.b64encode(("\0%s\0%s" % (user, password)).encode()).decode()
        self._cmd('AUTHENTICATE "PLAIN" "%s"' % token)

    def _line(self):
        line = self.f.readline()
        if not line:
            raise SieveError("ManageSieve connection closed")
        return line.decode("utf-8", "replace").rstrip("\r\n")

    def _response(self):
        """Read until OK/NO/BYE; return (status, data_lines). Literals {n} are read inline."""
        lines = []
        while True:
            line = self._line()
            m = re.search(r"\{(\d+)\+?\}$", line)
            if m:
                lit = self.f.read(int(m.group(1))).decode("utf-8", "replace")
                lines.append((line[:m.start()], lit))
                continue
            up = line.upper()
            if up.startswith("OK") or up.startswith("NO") or up.startswith("BYE"):
                status = up.split()[0]
                if status != "OK":
                    raise SieveError(line)
                return status, lines
            lines.append((line, None))

    def _cmd(self, cmd):
        self.sock.sendall((cmd + "\r\n").encode())
        return self._response()

    def _lit(self, cmd, text):
        data = text.encode()
        self.sock.sendall(('%s {%d+}\r\n' % (cmd, len(data))).encode() + data + b"\r\n")
        return self._response()

    def list(self):
        _, lines = self._cmd("LISTSCRIPTS")
        out = []
        for line, _ in lines:
            m = re.match(r'^"((?:[^"\\]|\\.)*)"(\s+ACTIVE)?', line)
            if m:
                out.append((m.group(1), bool(m.group(2))))
        return out

    def get(self, name):
        _, lines = self._cmd('GETSCRIPT "%s"' % name.replace('"', '\\"'))
        return "".join(lit for _, lit in lines if lit is not None)

    def check(self, text):
        self._lit("CHECKSCRIPT", text)

    def put(self, name, text):
        self._lit('PUTSCRIPT "%s"' % name.replace('"', '\\"'), text)

    def activate(self, name):
        self._cmd('SETACTIVE "%s"' % name.replace('"', '\\"'))

    def close(self):
        try:
            self.sock.sendall(b"LOGOUT\r\n")
            self.sock.close()
        except Exception:
            pass


# ── generating Sieve ────────────────────────────────────────────────

def q(s):
    return '"' + str(s).replace("\\", "\\\\").replace('"', '\\"') + '"'


def ql(items):
    return "[" + ", ".join(q(i) for i in items) + "]"


def _clean_list(items, limit=50, n=200):
    out = []
    for i in items or []:
        i = str(i).strip()[:n]
        if i and i not in out:
            out.append(i)
    return out[:limit]


def normalise(state, folders):
    """Validate and clean what the app sent. Raises SieveError with a readable message."""
    st = {"rules": [], "autoreply": {}, "blocked": []}
    for r in (state.get("rules") or [])[:50]:
        cond = r.get("conditions") or {}
        c = {k: _clean_list(cond.get(k)) for k in ("from", "to", "subject", "body")}
        c["attachment"] = bool(cond.get("attachment"))
        if not any(c[k] for k in ("from", "to", "subject", "body")) and not c["attachment"]:
            raise SieveError("Rule \"%s\" needs at least one condition" % (r.get("name") or "?"))
        act = r.get("actions") or {}
        a = {"moveTo": act.get("moveTo") or None, "markRead": bool(act.get("markRead")), "flag": bool(act.get("flag")),
             "forwardTo": _clean_list(act.get("forwardTo"), 5), "delete": bool(act.get("delete")),
             "labels": [k for k in _clean_list(act.get("labels"), 10, 20) if LABEL_RE.match(k)]}
        if a["moveTo"] and a["moveTo"] not in folders:
            raise SieveError("Folder \"%s\" does not exist" % a["moveTo"])
        for em in a["forwardTo"]:
            if not EMAIL_RE.match(em):
                raise SieveError("Not a valid forwarding address: %s" % em)
        if not (a["moveTo"] or a["markRead"] or a["flag"] or a["forwardTo"] or a["delete"] or a["labels"]):
            raise SieveError("Rule \"%s\" needs at least one action" % (r.get("name") or "?"))
        st["rules"].append({"id": str(r.get("id") or "")[:40], "name": (r.get("name") or "Rule")[:80], "on": r.get("on", True) is not False,
                            "match": "all" if r.get("match") == "all" else "any", "conditions": c, "actions": a,
                            "stop": r.get("stop", True) is not False})
    ar = state.get("autoreply") or {}
    st["autoreply"] = {
        "on": bool(ar.get("on")), "range": bool(ar.get("range")),
        "from": ar.get("from") if DATE_RE.match(ar.get("from") or "") else "",
        "to": ar.get("to") if DATE_RE.match(ar.get("to") or "") else "",
        "subject": (ar.get("subject") or "Automatic reply")[:150],
        "internal": (ar.get("internal") or "")[:5000], "externalOn": bool(ar.get("externalOn", True)),
        "external": (ar.get("external") or "")[:5000], "days": max(1, min(int(ar.get("days") or 1), 30)),
    }
    if st["autoreply"]["on"] and not st["autoreply"]["internal"].strip():
        raise SieveError("Write the automatic reply message first")
    if st["autoreply"]["range"] and not (st["autoreply"]["from"] and st["autoreply"]["to"]):
        raise SieveError("Choose a start and end date for the automatic replies")
    for b in _clean_list(state.get("blocked"), 500):
        if not (EMAIL_RE.match(b) or DOMAIN_RE.match(b)):
            raise SieveError("Not an address or domain: %s" % b)
        st["blocked"].append(b.lower().lstrip("@") if not EMAIL_RE.match(b) else b.lower())
    return st


def generate(st, acct):
    """Return (sieve_block_text, required_extensions)."""
    req = set()
    out = [BEGIN, STATE + base64.b64encode(json.dumps(st).encode()).decode()]

    if st["blocked"]:
        req |= {"fileinto", "mailbox"}
        emails = [b for b in st["blocked"] if "@" in b]
        domains = [b for b in st["blocked"] if "@" not in b]
        tests = []
        if emails:
            tests.append('address :is "from" ' + ql(emails))
        if domains:
            tests.append('address :domain :is "from" ' + ql(domains))
        out.append("# blocked senders")
        out.append("if anyof (%s)\n{\n\tfileinto :create \"Junk\";\n\tstop;\n}" % ", ".join(tests))

    ar = st["autoreply"]
    if ar["on"]:
        req |= {"vacation"}
        conds = []
        if ar["range"]:
            req |= {"date", "relational"}
            conds += ['currentdate :value "ge" "date" %s' % q(ar["from"]), 'currentdate :value "le" "date" %s' % q(ar["to"])]

        def vac(text):
            return "vacation :days %d :subject %s :addresses %s %s;" % (ar["days"], q(ar["subject"]), ql([acct]), q(text))
        internal = 'address :domain :is "from" ' + ql(config.DOMAINS)
        out.append("# automatic replies")
        body = "if %s\n{\n\t%s\n}" % (internal, vac(ar["internal"]))
        if ar["externalOn"]:
            body += "\nelse\n{\n\t%s\n}" % vac(ar["external"] or ar["internal"])
        if conds:   # not re-indented: the reply text inside the quoted strings must stay exactly as written
            out.append("if allof (%s)\n{\n%s\n}" % (", ".join(conds), body))
        else:
            out.append(body)

    for r in st["rules"]:
        if not r["on"]:
            out.append("# rule (off): " + r["name"].replace("\n", " "))
            continue
        c, a = r["conditions"], r["actions"]
        tests = []
        if c["from"]:
            tests.append('header :contains "from" ' + ql(c["from"]))
        if c["to"]:
            tests.append('header :contains ["to", "cc"] ' + ql(c["to"]))
        if c["subject"]:
            tests.append('header :contains "subject" ' + ql(c["subject"]))
        if c["body"]:
            req.add("body")
            tests.append("body :text :contains " + ql(c["body"]))
        if c["attachment"]:
            tests.append('header :contains "content-type" "multipart/mixed"')
        test = tests[0] if len(tests) == 1 else "%s (%s)" % ("allof" if r["match"] == "all" else "anyof", ", ".join(tests))
        acts = []
        for em in a["forwardTo"]:
            req.add("copy")
            acts.append("redirect :copy %s;" % q(em))
        flags = (['"\\\\Seen"'] if a["markRead"] else []) + (['"\\\\Flagged"'] if a["flag"] else []) + \
            ['"%s"' % k for k in a.get("labels") or []]
        dest = "Trash" if a["delete"] else a["moveTo"]
        if dest or flags:
            req |= {"fileinto", "mailbox"}
            if flags:
                req.add("imap4flags")
            acts.append("fileinto :create %s%s;" % ("" if not flags else ":flags [%s] " % ", ".join(flags), q(dest or "INBOX")))
        if r["stop"]:
            acts.append("stop;")
        out.append("# rule:[%s]" % r["name"].replace("]", ")").replace("\r", " ").replace("\n", " "))
        out.append("if %s\n{\n%s\n}" % (test, "\n".join("\t" + x for x in acts)))
    out.append(END)
    return "\n".join(out), req


# ── reading / writing the account's script ──────────────────────────

def _split(script):
    """Return (our_state_or_None, rest_without_our_block_and_requires, required_set)."""
    state = None
    m = re.search(re.escape(BEGIN) + r".*?" + re.escape(END) + r"\n?", script, re.S)
    if m:
        block = m.group(0)
        sm = re.search(re.escape(STATE) + r"(\S+)", block)
        if sm:
            try:
                state = json.loads(base64.b64decode(sm.group(1)))
            except Exception:
                state = None
        script = script[:m.start()] + script[m.end():]
    reqs = set()
    for rm in REQ_RE.finditer(script):
        reqs.update(re.findall(r'"([^"]+)"', rm.group(1)))
    rest = REQ_RE.sub("", script).strip("\n")
    return state, rest, reqs


def _other_rules(rest):
    """Names of rules already in the script, grouped: company (IT block) and other (webmail etc.)."""
    company, other = [], []
    in_it = False
    for line in rest.splitlines():
        if "IT folder rules (begin)" in line:
            in_it = True
        elif "IT folder rules (end)" in line:
            in_it = False
        m = re.match(r"\s*# rule:\[(.*)\]\s*$", line)
        if m:
            (company if in_it else other).append(m.group(1))
    return company, other


def load(user, password):
    c = Client(user, password)
    try:
        scripts = c.list()
        active = next((n for n, a in scripts if a), None)
        text = c.get(active) if active else ""
    finally:
        c.close()
    state, rest, _ = _split(text)
    company, other = _other_rules(rest)
    st = state or {"rules": [], "autoreply": {}, "blocked": []}
    return {"script": active, "rules": st.get("rules", []), "autoreply": st.get("autoreply", {}), "blocked": st.get("blocked", []),
            "companyRules": company, "otherRules": other}


def save(user, password, new_state, folders):
    st = normalise(new_state, folders)
    c = Client(user, password)
    try:
        scripts = c.list()
        active = next((n for n, a in scripts if a), None)
        text = c.get(active) if active else ""
        _, rest, reqs = _split(text)
        block, need = generate(st, user)
        reqs = reqs | need
        parts = []
        if reqs:
            parts.append("require %s;" % ql(sorted(reqs)))
        parts.append(block)       # always kept: it carries the saved state even when everything is switched off
        if rest.strip():
            parts.append(rest)
        script = "\n".join(parts) + "\n"
        c.check(script)
        name = active or "managesieve"
        c.put(name, script)
        if not active:
            c.activate(name)
    except SieveError as e:
        raise SieveError("The mail server did not accept the rules: %s" % str(e)[:200])
    finally:
        c.close()
    return load(user, password)
