-- SPDX-License-Identifier: GPL-3.0-or-later
-- F-09: let the webmail see only WHICH scheme a mailbox password uses (never the hash),
-- so it can re-hash old {SSHA512} passwords to {ARGON2ID} after a successful sign-in.
CREATE OR REPLACE SQL SECURITY DEFINER VIEW vmail.mailbox_pw_scheme AS
  SELECT username, SUBSTRING_INDEX(password, '}', 1) AS scheme FROM vmail.mailbox;
GRANT SELECT ON vmail.mailbox_pw_scheme TO 'zcommail'@'localhost';
