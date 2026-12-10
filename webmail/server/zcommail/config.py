# SPDX-License-Identifier: GPL-3.0-or-later
"""Settings from /etc/zcom-mail/config.ini (path can be overridden with ZCOMMAIL_CONFIG)."""
import configparser
import os

PATH = os.environ.get("ZCOMMAIL_CONFIG", "/etc/zcom-mail/config.ini")
_c = configparser.ConfigParser()
_c.read(PATH)


def get(section, key, default=None):
    return _c.get(section, key, fallback=default)


# [db] host (and port) for a database on another host or container; otherwise the local socket
DB = {"host": get("db", "host"), "port": int(get("db", "port", "3306"))} if get("db", "host") else {
    "unix_socket": get("db", "socket", "/run/mysqld/mysqld.sock")}
DB.update({
    "user": get("db", "user", "zcommail"),
    "password": get("db", "password", ""),
    "database": get("db", "name", "zcommail"),
})

IMAP_HOST = get("mail", "imap_host", "127.0.0.1")
IMAP_PORT = int(get("mail", "imap_port", "993"))
SMTP_HOST = get("mail", "smtp_host", "127.0.0.1")
SMTP_PORT = int(get("mail", "smtp_port", "587"))
# scheduled mail is handed to Postfix unauthenticated from a trusted network (mynetworks)
RELAY_HOST = get("mail", "relay_host", "127.0.0.1")
RELAY_PORT = int(get("mail", "relay_port", "25"))
# Redis for live updates across several webmail workers (S-01); empty = each worker on its own
REDIS_URL = os.environ.get("GENCORE_REDIS") or get("live", "redis", "")
SIEVE_HOST = get("mail", "sieve_host", "127.0.0.1")
SIEVE_PORT = int(get("mail", "sieve_port", "4190"))
DAV_HOST = get("dav", "host", "127.0.0.1")
DAV_PORT = int(get("dav", "port", "5232"))
# Only mailboxes on these domains may sign in (they all live on this server).
# app passwords (M-04) need Dovecot's second passdb: on in GenCore's own config, off for an older Dovecot config
APP_PASSWORDS = get("mail", "app_passwords", "no").strip().lower() in ("yes", "true", "1", "on")
DOMAINS = [d.strip().lower() for d in get("mail", "domains", "").split() if d.strip()]

# Branding ([brand] in config.ini). Defaults are ours; a client server sets its own so none of ours shows.
BRAND = {
    "app": get("brand", "app_name", "GenCore Mail"),
    "org": get("brand", "org_name", "GenCore"),
    "support": get("brand", "support_email", "postmaster@" + DOMAINS[0] if DOMAINS else ""),
    "domains": DOMAINS,
    "windowsApp": get("brand", "windows_app", "no").lower() in ("yes", "true", "1"),
    "windowsDownload": get("brand", "windows_download", "/app/download/ZMail-Setup.exe"),
    "fullGuide": get("brand", "full_guide", "yes").lower() in ("yes", "true", "1"),
}

COOKIE_NAME = "zm_s"
SESSION_HOURS = int(get("app", "session_hours", "12"))          # browser sign-in
REMEMBER_DAYS = int(get("app", "remember_days", "30"))          # "keep me signed in" / Windows app
AUTH_LOG = get("app", "auth_log", "/var/log/zcom-mail/auth.log")
MAX_MESSAGE_BYTES = int(get("app", "max_message_bytes", str(40 * 1024 * 1024)))
