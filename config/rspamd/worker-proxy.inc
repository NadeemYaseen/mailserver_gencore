bind_socket = "__RSPAMD_PROXY_BIND__";
milter = yes;
timeout = 120s;
upstream "local" { default = yes; self_scan = yes; }
