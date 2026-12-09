# GenCore: the panel writes maps (limits, allow/block lists, spam thresholds, DKIM selectors) that should apply
# within a minute, so Rspamd checks file maps every 30 s instead of every 5 minutes (a cheap mtime check).
map_watch_interval = 30s;
