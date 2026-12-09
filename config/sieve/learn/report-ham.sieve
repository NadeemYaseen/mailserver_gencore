# SPDX-License-Identifier: GPL-3.0-or-later
# imapsieve (M-13): a message moved OUT of Junk (not to Trash) teaches Rspamd it is not spam
require ["vnd.dovecot.pipe", "copy", "imapsieve", "environment", "variables"];
if environment :matches "imap.mailbox" "*" { set "mailbox" "${1}"; }
if string :is "${mailbox}" ["Trash", "Deleted Messages", "Junk"] { stop; }
if environment :matches "imap.user" "*" { set "user" "${1}"; }
pipe :copy "gencore-learn" ["ham", "${user}"];
