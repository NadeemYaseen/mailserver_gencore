# SPDX-License-Identifier: GPL-3.0-or-later
"""Settings from /etc/zcom-mail/config.ini (path can be overridden with ZCOMMAIL_CONFIG)."""
import configparser
import os

PATH = os.environ.get("ZCOMMAIL_CONFIG", "/etc/zcom-mail/config.ini")
_c = configparser.ConfigParser()
_c.read(PATH)


def get(section, key, default=None):
    return _c.get(section, key, fallback=default)


DB = {
    "unix_socket": get("db", "socket", "/run/mysqld/mysqld.sock"),
    "user": get("db", "user", "zcommail"),
    "password": get("db", "password", ""),
    "database": get("db", "name", "zcommail"),
}

IMAP_HOST = get("mail", "imap_host", "127.0.0.1")
IMAP_PORT = int(get("mail", "imap_port", "993"))
SMTP_HOST = get("mail", "smtp_host", "127.0.0.1")
SMTP_PORT = int(get("mail", "smtp_port", "587"))
# Only mailboxes on these domains may sign in (they all live on this server).
DOMAINS = [d.strip().lower() for d in get("mail", "domains", "").split() if d.strip()]

# Branding ([brand] in config.ini). Defaults are ours; a client server sets its own so none of ours shows.
BRAND = {
    "app": get("brand", "app_name", "ZMail"),
    "org": get("brand", "org_name", "Z COM, GIS Network and EarthLink"),
    "support": get("brand", "support_email", "noc@zcomnetworks.com.pk"),
    "domains": DOMAINS,
    "windowsApp": get("brand", "windows_app", "yes").lower() in ("yes", "true", "1"),
    "windowsDownload": get("brand", "windows_download", "/app/download/ZMail-Setup.exe"),
    "fullGuide": get("brand", "full_guide", "yes").lower() in ("yes", "true", "1"),
}

COOKIE_NAME = "zm_s"
SESSION_HOURS = int(get("app", "session_hours", "12"))          # browser sign-in
REMEMBER_DAYS = int(get("app", "remember_days", "30"))          # "keep me signed in" / Windows app
AUTH_LOG = get("app", "auth_log", "/var/log/zcom-mail/auth.log")
MAX_MESSAGE_BYTES = int(get("app", "max_message_bytes", str(40 * 1024 * 1024)))
