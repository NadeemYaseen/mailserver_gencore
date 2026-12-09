<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Site settings (roadmap F-03): /etc/gencore/site.conf, KEY=value lines shared with the Python and shell tools
 * (see config/python/gencore_site.py for the keys). Every key has a default derived from the host.
 */
function gencore_site(): array {
    static $s = null;
    if ($s !== null) return $s;
    $raw = [];   // KEY=value lines, # comments (same rules as gencore_site.py and bash `source`)
    foreach (is_readable('/etc/gencore/site.conf') ? file('/etc/gencore/site.conf', FILE_IGNORE_NEW_LINES) : [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || $line[0] === ';' || strpos($line, '=') === false) continue;
        [$k, $v] = explode('=', $line, 2);
        $raw[trim($k)] = trim(trim($v), "\"'");
    }
    $list = fn($v) => array_values(array_filter(array_map('trim', explode(',', str_replace(';', ',', (string)$v))), 'strlen'));
    $host = strtolower(trim((string)($raw['HOSTNAME'] ?? '')) ?: (string)gethostname());
    $dom = strtolower(trim((string)($raw['PRIMARY_DOMAIN'] ?? '')) ?: (substr_count($host, '.') >= 2 ? substr($host, strpos($host, '.') + 1) : $host));
    $tz = trim((string)($raw['TIMEZONE'] ?? ''));
    if ($tz === '' && is_link('/etc/localtime')) $tz = explode('zoneinfo/', (string)readlink('/etc/localtime'), 2)[1] ?? '';
    $s = [
        'HOSTNAME'       => $host,
        'PRIMARY_DOMAIN' => $dom,
        'ADMIN_EMAIL'    => strtolower(trim((string)($raw['ADMIN_EMAIL'] ?? '')) ?: 'postmaster@' . $dom),
        'PUBLIC_IPS'     => array_values(array_filter($list($raw['PUBLIC_IPS'] ?? ''), fn($x) => filter_var($x, FILTER_VALIDATE_IP))),
        'OFFICE_NETS'    => $list($raw['OFFICE_NETS'] ?? '') ?: ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'],
        'TIMEZONE'       => in_array($tz, timezone_identifiers_list(), true) ? $tz : 'UTC',
    ];
    return $s;
}

define('SITE_HOST', gencore_site()['HOSTNAME']);
define('SITE_DOMAIN', gencore_site()['PRIMARY_DOMAIN']);
define('SITE_ADMIN', gencore_site()['ADMIN_EMAIL']);
define('SITE_PUBLIC_IPS', gencore_site()['PUBLIC_IPS']);
define('SITE_OFFICE_NETS', gencore_site()['OFFICE_NETS']);
date_default_timezone_set(gencore_site()['TIMEZONE']);
