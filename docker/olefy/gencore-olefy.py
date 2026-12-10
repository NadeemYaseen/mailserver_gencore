#!/usr/bin/env python3
# SPDX-License-Identifier: GPL-3.0-or-later
"""gencore-olefy: Office macro scanning for Rspamd (roadmap M-12).

Speaks the OLEFY/1.0 protocol that Rspamd's `oletools` external service uses: the client sends
"OLEFY/1.0\\nMethod: oletools\\nRspamd-ID: <id>\\n\\n" followed by the attachment and closes its side; we answer with
olevba's JSON report and the stop marker "\\t\\n\\n\\t". olevba (from oletools) runs in a fresh process per file with a
time limit, on a private temporary copy that is deleted at once.
"""
import asyncio
import json
import os
import sys
import tempfile

HOST = os.environ.get("OLEFY_BINDADDRESS", "0.0.0.0")
PORT = int(os.environ.get("OLEFY_BINDPORT", "10055"))
OLEVBA = os.environ.get("OLEFY_OLEVBA", "olevba")
MAX_SIZE = int(os.environ.get("OLEFY_MAX_SIZE", str(50 * 1024 * 1024)))
TIMEOUT = int(os.environ.get("OLEFY_TIMEOUT", "30"))
MIN_SIZE = 50
STOP = b"\t\n\n\t"
SLOTS = asyncio.Semaphore(int(os.environ.get("OLEFY_WORKERS", "4")))


def log(*a):
    print("gencore-olefy:", *a, file=sys.stderr, flush=True)


async def scan(data: bytes) -> bytes:
    if len(data) < MIN_SIZE:
        return json.dumps([{"error": "File too small"}]).encode()
    fd, path = tempfile.mkstemp(prefix="olefy-")
    try:
        with os.fdopen(fd, "wb") as fh:
            fh.write(data)
        async with SLOTS:
            p = await asyncio.create_subprocess_exec(OLEVBA, "-a", "-j", "-l", "error", path,
                                                     stdout=asyncio.subprocess.PIPE, stderr=asyncio.subprocess.PIPE)
            try:
                out, err = await asyncio.wait_for(p.communicate(), TIMEOUT)
            except asyncio.TimeoutError:
                p.kill()
                await p.wait()
                return json.dumps([{"error": "scan timed out"}]).encode()
        try:
            json.loads(out)
        except ValueError:
            log("olevba returned no JSON (rc %s): %s" % (p.returncode, err.decode(errors="replace")[-300:]))
            return json.dumps([{"error": "olevba failed"}]).encode()
        return out.strip()
    finally:
        try:
            os.unlink(path)
        except OSError:
            pass


async def handle(reader: asyncio.StreamReader, writer: asyncio.StreamWriter):
    rid = "-"
    try:
        head = await asyncio.wait_for(reader.readuntil(b"\n\n"), 10)
        lines = head.decode("latin-1").split("\n")
        if not lines[0].startswith("OLEFY/1.0"):
            raise ValueError("not an OLEFY request")
        hdr = dict(l.split(": ", 1) for l in lines[1:] if ": " in l)
        rid = hdr.get("Rspamd-ID", "-")[:64]
        if hdr.get("Method", "oletools") != "oletools":
            raise ValueError("unknown method")
        data = bytearray()
        while True:
            chunk = await asyncio.wait_for(reader.read(65536), 30)
            if not chunk:
                break
            data += chunk
            if len(data) > MAX_SIZE:
                raise ValueError("file too large")
        out = await scan(bytes(data))
    except (ValueError, asyncio.IncompleteReadError, asyncio.LimitOverrunError, asyncio.TimeoutError) as e:
        log("request %s: %s" % (rid, e))
        out = json.dumps([{"error": str(e) or "bad request"}]).encode()
    try:
        writer.write(out + STOP)
        await writer.drain()
    finally:
        writer.close()


async def main():
    server = await asyncio.start_server(handle, HOST, PORT)
    log("listening on %s:%d" % (HOST, PORT))
    async with server:
        await server.serve_forever()


if __name__ == "__main__":
    asyncio.run(main())
