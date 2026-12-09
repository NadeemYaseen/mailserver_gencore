# SPDX-License-Identifier: GPL-3.0-or-later
# imapsieve (M-13): a message moved or copied INTO Junk teaches Rspamd it is spam
require ["vnd.dovecot.pipe", "copy", "imapsieve", "environment", "variables"];
if environment :matches "imap.user" "*" { set "user" "${1}"; }
pipe :copy "gencore-learn" ["spam", "${user}"];
