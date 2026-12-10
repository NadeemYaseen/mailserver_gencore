#!/usr/bin/env python3
# SPDX-License-Identifier: GPL-3.0-or-later
"""Webmail load generator (roadmap G-02). Standard library only. Usually run by tools/load-test.sh.

    tools/load-test.py --host mail.example.test --cookies FILE [--duration 300] [--ramp 60] [--sse] [--send-every 10]

FILE has one "address<TAB>cookie" line per virtual user (the sign-ins are made beforehand). Every user, in its own
thread, keeps one HTTPS connection to 127.0.0.1 (Host: --host) and repeats like a person reading mail:
folder list, Inbox page, open the newest message, think 2-6 s; every --send-every rounds it sends a short message
to another user. With --sse each user also keeps the live-update stream open. Prints a JSON summary with latency
percentiles per request kind; exits 1 when more than --max-errors (%) failed or a p95 is over --max-p95 (ms).
"""
import argparse
import http.client
import json
import random
import ssl
import sys
import threading
import time
import urllib.parse

CTX = ssl.create_default_context()
CTX.check_hostname = False
CTX.verify_mode = ssl.CERT_NONE

lock = threading.Lock()
stats = {}          # kind -> {"ms": [], "err": 0}
errors_seen = {}    # sample error texts
sse_events = [0]


def record(kind, ms, ok, detail=""):
    with lock:
        s = stats.setdefault(kind, {"ms": [], "err": 0})
        if ok:
            s["ms"].append(ms)
        else:
            s["err"] += 1
            if detail and len(errors_seen) < 20:
                errors_seen.setdefault(detail[:160], kind)


class User:
    def __init__(self, args, email, cookie, everyone):
        self.a, self.email, self.cookie, self.everyone = args, email, cookie, everyone
        self.conn = None

    def _conn(self):
        if self.conn is None:
            self.conn = http.client.HTTPSConnection("127.0.0.1", 443, timeout=60, context=CTX)
        return self.conn

    def call(self, kind, method, path, body=None):
        headers = {"Host": self.a.host, "Cookie": self.cookie, "X-ZM": "1", "Accept": "application/json"}
        data = None
        if body is not None:
            data = json.dumps(body).encode()
            headers["Content-Type"] = "application/json"
        t = time.monotonic()
        try:
            c = self._conn()
            c.request(method, path, body=data, headers=headers)
            r = c.getresponse()
            raw = r.read()
            ms = (time.monotonic() - t) * 1000
            if r.status >= 400:
                record(kind, ms, False, "%s %d %s" % (kind, r.status, raw[:100].decode("utf-8", "replace")))
                return None
            record(kind, ms, True)
            return json.loads(raw) if raw else {}
        except Exception as e:
            self.conn = None
            record(kind, (time.monotonic() - t) * 1000, False, "%s %s" % (kind, type(e).__name__))
            return None

    def sse(self, stop_at):
        while time.time() < stop_at:
            try:
                c = http.client.HTTPSConnection("127.0.0.1", 443, timeout=40, context=CTX)
                c.request("GET", "/app/api/events", headers={"Host": self.a.host, "Cookie": self.cookie, "Accept": "text/event-stream"})
                r = c.getresponse()
                if r.status != 200:
                    record("events", 0, False, "events %d" % r.status)
                    time.sleep(5)
                    continue
                record("events", 0, True)
                while time.time() < stop_at:
                    line = r.fp.readline()
                    if not line:
                        break
                    if line.startswith(b"data:"):
                        with lock:
                            sse_events[0] += 1
                c.close()
            except Exception as e:
                record("events", 0, False, "events %s" % type(e).__name__)
                time.sleep(5)

    def run(self, start_at, stop_at):
        time.sleep(max(0, start_at - time.time()))
        if self.a.sse:
            threading.Thread(target=self.sse, args=(stop_at,), daemon=True).start()
        acct = "/app/api/a/%s" % urllib.parse.quote(self.email)
        n = 0
        while time.time() < stop_at:
            n += 1
            self.call("folders", "GET", acct + "/folders")
            lst = self.call("messages", "GET", acct + "/messages?folder=INBOX&page=0&threads=1")
            items = (lst or {}).get("items") or []
            if items:
                uid = items[0].get("uid") or (items[0].get("uids") or [None])[0]
                if uid:
                    self.call("message", "GET", acct + "/message?folder=INBOX&peek=1&uid=%d" % int(uid))
            if self.a.send_every and n % self.a.send_every == 0:
                to = random.choice(self.everyone)
                self.call("send", "POST", acct + "/send", {
                    "to": [{"email": to, "name": ""}], "subject": "load test %d" % n,
                    "html": "<p>Load test message %d from %s.</p>" % (n, self.email)})
            time.sleep(random.uniform(2, 6))


def pct(v, p):
    if not v:
        return None
    v = sorted(v)
    return round(v[min(len(v) - 1, int(len(v) * p / 100))], 1)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--host", required=True)
    ap.add_argument("--cookies", required=True)
    ap.add_argument("--duration", type=int, default=300)
    ap.add_argument("--ramp", type=int, default=60)
    ap.add_argument("--sse", action="store_true")
    ap.add_argument("--send-every", type=int, default=10)
    ap.add_argument("--max-errors", type=float, default=1.0)
    ap.add_argument("--max-p95", type=float, default=2000)
    a = ap.parse_args()
    users = [ln.rstrip("\n").split("\t", 1) for ln in open(a.cookies) if "\t" in ln]
    if not users:
        sys.exit("no users in %s" % a.cookies)
    everyone = [u for u, _ in users]
    t0 = time.time() + 1
    stop_at = t0 + a.ramp + a.duration
    threads = []
    for i, (email, cookie) in enumerate(users):
        u = User(a, email, cookie, everyone)
        th = threading.Thread(target=u.run, args=(t0 + a.ramp * i / len(users), stop_at), daemon=True)
        th.start()
        threads.append(th)
    for th in threads:
        th.join(timeout=max(1, stop_at - time.time() + 90))
    out = {"users": len(users), "duration_s": a.duration, "ramp_s": a.ramp, "sse": a.sse, "sse_events": sse_events[0], "kinds": {}}
    total = bad = 0
    worst = 0.0
    for kind, s in sorted(stats.items()):
        n = len(s["ms"]) + s["err"]
        total += n
        bad += s["err"]
        row = {"requests": n, "errors": s["err"], "p50_ms": pct(s["ms"], 50), "p95_ms": pct(s["ms"], 95), "p99_ms": pct(s["ms"], 99)}
        if kind != "events" and row["p95_ms"]:
            worst = max(worst, row["p95_ms"])
        out["kinds"][kind] = row
    out["requests"], out["errors"] = total, bad
    out["error_pct"] = round(100.0 * bad / total, 2) if total else 100.0
    out["rps"] = round(total / max(1, a.duration + a.ramp), 1)
    out["sample_errors"] = list(errors_seen)
    print(json.dumps(out, indent=1))
    ok = total and out["error_pct"] <= a.max_errors and worst <= a.max_p95
    print("LOAD TEST %s: %d users, %.1f req/s, %.2f %% errors, worst p95 %.0f ms" %
          ("PASSED" if ok else "FAILED", len(users), out["rps"], out["error_pct"], worst))
    sys.exit(0 if ok else 1)


if __name__ == "__main__":
    main()
