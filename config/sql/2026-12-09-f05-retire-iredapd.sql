-- SPDX-License-Identifier: GPL-3.0-or-later
-- F-05: sending-limit tables move from iredapd (iRedAPD never ran) to emailpanel; iredapd and iredadmin are dropped.
RENAME TABLE iredapd.throttle TO emailpanel.throttle, iredapd.throttle_tracking TO emailpanel.throttle_tracking;
GRANT SELECT, INSERT, UPDATE, DELETE ON emailpanel.throttle TO 'emailpanel_ext'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON emailpanel.throttle_tracking TO 'emailpanel_ext'@'localhost';
REVOKE ALL PRIVILEGES ON iredapd.* FROM 'emailpanel_ext'@'localhost';
REVOKE ALL PRIVILEGES ON iredadmin.* FROM 'emailpanel_app'@'localhost';
DROP DATABASE iredapd;
DROP DATABASE iredadmin;
