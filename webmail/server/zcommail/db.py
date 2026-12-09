# SPDX-License-Identifier: GPL-3.0-or-later
"""Tiny MariaDB helper (one short-lived connection per call; local socket or [db] host)."""
import contextlib

import pymysql

from . import config


@contextlib.contextmanager
def conn():
    c = pymysql.connect(charset="utf8mb4", autocommit=True, cursorclass=pymysql.cursors.DictCursor, **config.DB)
    try:
        yield c
    finally:
        c.close()


def q(sql, args=()):
    with conn() as c, c.cursor() as cur:
        cur.execute(sql, args)
        return cur.fetchall()


def one(sql, args=()):
    rows = q(sql, args)
    return rows[0] if rows else None


def run(sql, args=()):
    with conn() as c, c.cursor() as cur:
        return cur.execute(sql, args)
