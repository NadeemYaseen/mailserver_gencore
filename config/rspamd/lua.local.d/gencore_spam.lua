-- SPDX-License-Identifier: GPL-3.0-or-later
-- gencore_spam: spam thresholds per server, domain or mailbox (roadmap M-03), from the panel's "Spam filter" page.
--
-- Map /etc/rspamd/local.d/gencore_spam.map (gencore-ratelimit-sync, from emailpanel.spam_settings):
--   owner|junk score|reject score         (an empty field = inherit from the level above, then actions.conf)
-- owner: '@.' = whole server, '@example.com' = a domain, 'user@example.com' = one mailbox.
-- "junk" is the add_header action (Dovecot's global sieve files such mail into Junk), "reject" refuses it.
--
-- For each recipient the most specific level that sets a value wins (mailbox > domain > server), per value.
-- A message for several recipients with different thresholds uses the most lenient ones (highest scores), so nobody
-- loses mail they asked to receive; each recipient's own Junk rule still applies through the spam header.
-- Outgoing mail (authenticated) is not changed.

local rspamd_logger = require "rspamd_logger"
local N = 'gencore_spam'
-- Docker: the controller writes the map into the shared folder /var/lib/gencore/maps; read it there directly (a
-- symlink in local.d is not re-read after the file is replaced). Single server: next to the Rspamd config.
local MAP = require('rspamd_util').file_exists('/var/lib/gencore/maps') and '/var/lib/gencore/maps/gencore_spam.map'
  or '/etc/rspamd/local.d/gencore_spam.map'

local by_owner = {}   -- owner -> { junk = n|nil, reject = n|nil }

local function parse_map(data)
  local new = {}
  for line in tostring(data or ''):gmatch('[^\r\n]+') do
    local owner, junk, reject = line:match('^([^|#]+)|([%d.]*)|([%d.]*)$')
    if owner then
      new[owner:lower()] = { junk = tonumber(junk), reject = tonumber(reject) }
    end
  end
  by_owner = new
end

rspamd_config:add_map({
  type = 'callback', url = 'file://' .. MAP, description = 'GenCore spam thresholds',
  callback = parse_map,
})

local function resolve(addr)
  local dom = addr:match('@(.+)$') or ''
  local r = {}
  for _, o in ipairs({ addr, '@' .. dom, '@.' }) do
    local e = by_owner[o]
    if e then
      if r.junk == nil then r.junk = e.junk end
      if r.reject == nil then r.reject = e.reject end
    end
  end
  return r
end

local function spam_cb(task)
  if task:get_user() or next(by_owner) == nil then return end
  local rcpts = task:get_recipients('smtp') or {}
  local junk, reject, any = nil, nil, false
  for _, r in ipairs(rcpts) do
    local addr = (r.addr or ''):lower()
    if addr ~= '' then
      local v = resolve(addr)
      -- an unset value means "the default" for that recipient: the default then also counts as a candidate
      local dj = v.junk or rspamd_config:get_metric_action('add header') or 6
      local dr = v.reject or rspamd_config:get_metric_action('reject') or 15
      if v.junk or v.reject then any = true end
      junk = math.max(junk or dj, dj)
      reject = math.max(reject or dr, dr)
    end
  end
  if not any then return end
  if junk >= reject then junk = reject - 0.1 end
  -- Rspamd takes the action with the highest threshold the score reaches, so the other actions must stay below
  -- these: otherwise a low reject score would turn spam into "greylist" (temporary delay) instead of a refusal.
  local acts = { ['add header'] = junk, reject = reject }
  for _, a in ipairs({ 'greylist', 'rewrite subject' }) do
    local t = rspamd_config:get_metric_action(a)
    if t and t >= junk then acts[a] = junk - 0.05 end
  end
  task:set_settings({ actions = acts })
  rspamd_logger.infox(task, '%s: thresholds junk %s, reject %s', N, junk, reject)
end

rspamd_config:register_symbol({
  name = 'GENCORE_SPAM_SETTINGS', type = 'prefilter', callback = spam_cb, priority = 9, flags = 'empty,nostat',
})
