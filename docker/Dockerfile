# SPDX-License-Identifier: GPL-3.0-or-later
# GenCore Mail images (roadmap D-02): one Dockerfile, one target per service, all on Debian 13 packages, the same
# versions as a bare-metal install. Build context: the repository root.
#   docker build -f docker/Dockerfile --target postfix .
ARG DEBIAN=debian:trixie-slim

# ── shared base: renderer, templates, entrypoint helpers ────────────────────────────────────────────────────────
FROM ${DEBIAN} AS base
ENV DEBIAN_FRONTEND=noninteractive LANG=C.UTF-8 PYTHONDONTWRITEBYTECODE=1
RUN apt-get update && apt-get install -y --no-install-recommends python3 ca-certificates openssl tini \
    && rm -rf /var/lib/apt/lists/*
COPY config/sbin/gencore-render /usr/local/sbin/gencore-render
COPY config/python/gencore_site.py config/python/epgeo.py config/python/gencore_notice.py /usr/lib/python3/dist-packages/
COPY config /usr/share/gencore/config
COPY docker/defaults.env /usr/share/gencore/docker-defaults.env
COPY VERSION /usr/share/gencore/VERSION
COPY docker/lib/gencore-entry.sh /usr/local/lib/gencore-entry.sh
RUN groupadd -g 2000 vmail && useradd -u 2000 -g 2000 -d /var/vmail -s /usr/sbin/nologin vmail \
    && groupadd -g 2100 zcommail && useradd -u 2100 -g 2100 -d /var/lib/zcom-mail -s /usr/sbin/nologin zcommail
ENTRYPOINT ["/usr/bin/tini", "-g", "--", "/entrypoint.sh"]

# ── postfix ────────────────────────────────────────────────────────────────────────────────────────────────────
FROM base AS postfix
RUN echo "postfix postfix/main_mailer_type select No configuration" | debconf-set-selections \
    && apt-get update && apt-get install -y --no-install-recommends postfix postfix-mysql rsyslog procps python3-pymysql python3-cryptography \
    && rm -rf /var/lib/apt/lists/* \
    && useradd -r -M -d /nonexistent -s /usr/sbin/nologin gencore-list
COPY config/sbin/gencore-list config/sbin/gencore-secure /usr/local/sbin/
COPY config/postfix/gencore_secure_checks /etc/postfix/gencore_secure_checks
COPY docker/lib/rsyslog.conf /etc/rsyslog.conf
COPY docker/images/postfix/entrypoint.sh /entrypoint.sh
EXPOSE 25 465 587
HEALTHCHECK --interval=30s --timeout=5s --start-period=60s CMD postfix status >/dev/null 2>&1

# ── dovecot (+ push daemon and the one-minute task loop: both need doveadm and the Maildirs) ─────────────────
FROM base AS dovecot
RUN apt-get update && apt-get install -y --no-install-recommends \
      dovecot-core dovecot-imapd dovecot-pop3d dovecot-lmtpd dovecot-mysql dovecot-ldap dovecot-sieve dovecot-managesieved dovecot-flatcurve \
      python3-pymysql python3-cryptography python3-http-ece python3-py-vapid python3-pyinotify python3-imapclient \
      python3-icalendar python3-recurring-ical-events python3-vobject python3-nh3 python3-argon2 python3-fastapi \
      rsyslog procps \
    && rm -rf /var/lib/apt/lists/*
COPY docker/lib/rsyslog.conf /etc/rsyslog.conf
COPY webmail/server/zcommail /opt/gencore/webmail/zcommail
COPY docker/images/dovecot/entrypoint.sh /entrypoint.sh
EXPOSE 110 143 993 995 4190
HEALTHCHECK --interval=30s --timeout=5s --start-period=60s CMD doveadm service status imap-login >/dev/null 2>&1 || exit 1

# ── unbound: DNSSEC-validating resolver (M-11: DANE for Postfix, direct block-list lookups for Rspamd) ─────────
FROM base AS unbound
RUN apt-get update && apt-get install -y --no-install-recommends unbound unbound-anchor dns-root-data dnsutils \
    && rm -rf /var/lib/apt/lists/* && rm -f /etc/unbound/unbound.conf.d/*
COPY docker/unbound/unbound.conf /etc/unbound/unbound.conf
COPY docker/unbound/entrypoint.sh /entrypoint.sh
HEALTHCHECK --interval=30s --timeout=5s --retries=3 CMD dig +short +time=2 @127.0.0.1 localhost >/dev/null || exit 1

# ── olefy: Office macro scanning for Rspamd (M-12) ────────────────────────────────────────────────────────────
FROM base AS olefy
ARG OLETOOLS_VERSION=0.60.2
RUN apt-get update && apt-get install -y --no-install-recommends python3-venv \
    && python3 -m venv /opt/oletools && /opt/oletools/bin/pip install --no-cache-dir "oletools==${OLETOOLS_VERSION}" \
    && apt-get purge -y --auto-remove python3-venv && rm -rf /var/lib/apt/lists/* \
    && useradd -r -M -d /nonexistent -s /usr/sbin/nologin olefy
COPY docker/olefy/gencore-olefy.py /usr/local/bin/gencore-olefy
ENV OLEFY_OLEVBA=/opt/oletools/bin/olevba
USER olefy
EXPOSE 10055
ENTRYPOINT ["/usr/bin/tini", "--", "python3", "/usr/local/bin/gencore-olefy"]

# ── rspamd ─────────────────────────────────────────────────────────────────────────────────────────────────────
FROM base AS rspamd
RUN apt-get update && apt-get install -y --no-install-recommends rspamd && rm -rf /var/lib/apt/lists/*
COPY docker/images/rspamd/entrypoint.sh /entrypoint.sh
HEALTHCHECK --interval=30s --timeout=5s --start-period=60s CMD rspamadm control stat >/dev/null 2>&1 || exit 1

# ── radicale (CalDAV/CardDAV) ─────────────────────────────────────────────────────────────────────────────────
FROM base AS dav
RUN apt-get update && apt-get install -y --no-install-recommends radicale && rm -rf /var/lib/apt/lists/*
COPY docker/images/dav/entrypoint.sh /entrypoint.sh

# ── webmail API ───────────────────────────────────────────────────────────────────────────────────────────────
FROM base AS webmail
RUN apt-get update && apt-get install -y --no-install-recommends \
      python3-fastapi python3-uvicorn python3-pymysql python3-cryptography python3-http-ece python3-py-vapid \
      python3-imapclient python3-icalendar python3-recurring-ical-events python3-vobject python3-nh3 python3-argon2 \
      python3-pydantic python3-starlette python3-multipart python3-redis qrencode \
    && rm -rf /var/lib/apt/lists/*
COPY webmail/server/zcommail /opt/gencore/webmail/zcommail
COPY docker/images/webmail/entrypoint.sh /entrypoint.sh
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s CMD python3 -c "import urllib.request,sys; urllib.request.urlopen('http://127.0.0.1:8095/app/api/health', timeout=4)" || exit 1

# ── admin panel (PHP-FPM) ─────────────────────────────────────────────────────────────────────────────────────
FROM base AS panel
RUN apt-get update && apt-get install -y --no-install-recommends \
      php8.4-fpm php8.4-mysql php8.4-curl php8.4-mbstring php8.4-intl php8.4-xml php8.4-zip php8.4-gmp qrencode \
    && rm -rf /var/lib/apt/lists/* \
    && sed -i 's#^listen = .*#listen = 9000#; s#^;clear_env = no#clear_env = no#' /etc/php/8.4/fpm/pool.d/www.conf \
    && sed -i 's#^error_log = .*#error_log = /proc/self/fd/2#' /etc/php/8.4/fpm/php-fpm.conf
COPY panel /opt/www/email-admin
COPY docker/images/panel/entrypoint.sh /entrypoint.sh
EXPOSE 9000

# ── the new webmail's static build ────────────────────────────────────────────────────────────────────────────
FROM node:20-bookworm-slim AS webmail-next
WORKDIR /src
COPY webmail/next/package.json webmail/next/package-lock.json ./
RUN npm ci --ignore-scripts --no-audit --no-fund
COPY webmail/next ./
RUN npm run build

# ── web: nginx in front of everything (static files for the panel and both webmail builds) ───────────────────
FROM base AS web
RUN apt-get update && apt-get install -y --no-install-recommends nginx certbot && rm -rf /var/lib/apt/lists/* \
    && rm -f /etc/nginx/sites-enabled/default \
    && ln -sf /dev/stdout /var/log/nginx/access.log && ln -sf /dev/stderr /var/log/nginx/error.log
# panel static files only: PHP runs in the panel container (same path there), configs never reach this image
COPY panel /opt/www/email-admin
RUN find /opt/www/email-admin -name '*.example' -delete
COPY webmail/web /opt/zcom-mail/web
COPY --from=webmail-next /src/dist /opt/zcom-mail/web-next
COPY docker/images/web/apply-settings.sh /usr/local/sbin/gencore-web-apply
COPY docker/images/web/entrypoint.sh /entrypoint.sh
EXPOSE 80 443
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s CMD nginx -t -q || exit 1

# ── init: one-shot setup (database schema and users, first certificate, DKIM key) ────────────────────────────
FROM base AS init
RUN apt-get update && apt-get install -y --no-install-recommends mariadb-client zstd gnupg && rm -rf /var/lib/apt/lists/*
COPY config/sbin/gencore-migrate /usr/local/sbin/gencore-migrate
COPY config/sql /usr/share/gencore/sql
COPY docker/images/init/entrypoint.sh /entrypoint.sh

# ── controller: the panel's root actions + scheduled jobs; the only container with the Docker socket ─────────
FROM docker:27-cli AS docker-cli
FROM base AS controller
RUN apt-get update && apt-get install -y --no-install-recommends \
      python3-pymysql python3-ldap3 python3-maxminddb cron logrotate mariadb-client mariadb-client-compat whois dnsutils procps zstd gnupg redis-tools rclone curl \
    && rm -rf /var/lib/apt/lists/* && rm -f /etc/cron.d/* /etc/cron.daily/*
COPY --from=docker-cli /usr/local/bin/docker /usr/local/bin/docker
COPY config/sbin/ /usr/local/sbin/
RUN chmod 0755 /usr/local/sbin/*
COPY docker/controller/gencore-in /usr/local/bin/gencore-in
# stand-ins at the paths the helpers call: the real programs run in their own containers
COPY docker/controller/shims/postqueue docker/controller/shims/postsuper docker/controller/shims/postcat docker/controller/shims/sendmail /usr/sbin/
COPY docker/controller/shims/doveadm docker/controller/shims/fail2ban-client docker/controller/shims/systemctl /usr/bin/
COPY docker/controller/logrotate.conf /etc/gencore/logrotate.conf
COPY docker/images/controller/entrypoint.sh /entrypoint.sh

# ── guard: fail2ban with nftables on the host network ────────────────────────────────────────────────────────
FROM base AS guard
RUN apt-get update && apt-get install -y --no-install-recommends fail2ban nftables python3-pymysql python3-systemd \
    && rm -rf /var/lib/apt/lists/* && rm -f /etc/fail2ban/jail.d/*
COPY config/fail2ban/filter.d/ /etc/fail2ban/filter.d/
COPY docker/guard/action.d/ /etc/fail2ban/action.d/
COPY docker/guard/jail.local /usr/share/gencore/guard/jail.local
COPY config/sbin/gencore-banned-db /usr/local/sbin/gencore-banned-db
COPY docker/images/guard/entrypoint.sh /entrypoint.sh
