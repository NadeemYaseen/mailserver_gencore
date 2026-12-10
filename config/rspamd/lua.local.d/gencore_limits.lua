-- SPDX-License-Identifier: GPL-3.0-or-later
-- gencore_limits: per-mailbox / per-domain / global sending limits for authenticated senders.
--
-- Rules come from the panel (DB emailpanel.throttle) via gencore-ratelimit-sync, which writes
--   /etc/rspamd/local.d/gencore_limits.map   one rule per line: id|account|period|max_msgs|max_rcpts|msg_size
-- account is a mailbox (user@dom), a domain (@dom) or the global default (@.).
-- Per value, the most specific rule wins: mailbox > domain > global. -1 = inherit, 0 = unlimited.
-- Message counts use a fixed window per rule in Redis (key gcl:<rule id>:<user>:<window start>);
-- the sync script copies them to emailpanel.throttle_tracking for the panel.
-- Reject texts match the old iRedAPD ones, which email-panel-alerts looks for.

local rspamd_logger = require "rspamd_logger"
local lua_redis = require "lua_redis"
local rspamd_util = require "rspamd_util"
local N = 'gencore_limits'
-- Docker: the controller writes the map into the shared folder /var/lib/gencore/maps; read it there directly (a
-- symlink in local.d is not re-read after the file is replaced). Single server: next to the Rspamd config.
local MAP = require('rspamd_util').file_exists('/var/lib/gencore/maps') and '/var/lib/gencore/maps/gencore_limits.map'
  or '/etc/rspamd/local.d/gencore_limits.map'

local rules = {}
local redis_params = lua_redis.parse_redis_server(N) or lua_redis.parse_redis_server('ratelimit')

local function parse_map(data)
  local new = {}
  for line in tostring(data or ''):gmatch('[^\r\n]+') do
    local id, acct, period, msgs, rcpts, size =
      line:match('^(%d+)|([^|]+)|(%d+)|(-?%d+)|(-?%d+)|(-?%d+)$')
    if id then
      new[acct:lower()] = { id = tonumber(id), period = tonumber(period), msgs = tonumber(msgs),
                            rcpts = tonumber(rcpts), size = tonumber(size) }
    end
  end
  rules = new
end

rspamd_config:add_map({
  type = 'callback', url = 'file://' .. MAP, description = 'GenCore sending limits',
  callback = parse_map,
})

-- effective value for one field: first rule (mailbox, domain, global) that does not say -1
local function effective(user, field)
  local dom = user:match('@(.+)$') or ''
  for _, key in ipairs({ user, '@' .. dom, '@.' }) do
    local r = rules[key]
    if r and r[field] and r[field] ~= -1 then return r[field], r end
  end
  return 0, nil
end

-- increment only while below the limit; returns the new count, or -count if already at the limit
local INCR_SCRIPT = [[
local c = tonumber(redis.call('GET', KEYS[1]) or '0')
if c >= tonumber(ARGV[2]) then return -c end
c = redis.call('INCR', KEYS[1])
if c == 1 then redis.call('EXPIRE', KEYS[1], ARGV[1]) end
return c
]]

local function limits_cb(task)
  local user = task:get_user()
  if not user then return end
  user = user:lower()

  local size = effective(user, 'size')
  if size > 0 and task:get_size() > size then
    task:set_pre_result('reject', string.format(
      'Message size is too large: your limit is %d MB', math.floor(size / 1048576)), N)
    return
  end

  local rcpts = effective(user, 'rcpts')
  local list = task:get_recipients('smtp') or {}
  if rcpts > 0 and #list > rcpts then
    task:set_pre_result('reject', string.format(
      'Too many recipients in single message: your limit is %d', rcpts), N)
    return
  end

  local msgs, rule = effective(user, 'msgs')
  if msgs <= 0 or not rule or not redis_params then return end
  local period = rule.period > 0 and rule.period or 3600
  local now = math.floor(rspamd_util.get_time())
  local start = now - (now % period)
  local key = string.format('gcl:%d:%s:%d', rule.id, user, start)

  local function cb(err, data)
    if err then
      rspamd_logger.warnx(task, '%s: redis error %s, letting the message through', N, err)
      return
    end
    local n = tonumber(data) or 0
    if n < 0 then
      rspamd_logger.infox(task, '%s: %s reached %s messages per %ss', N, user, msgs, period)
      task:set_pre_result('soft reject', string.format(
        'Throttling quota exceeded: your limit is %d messages per %s. Try again later.',
        msgs, period == 86400 and 'day' or 'hour'), N)
    end
  end
  local ok = lua_redis.redis_make_request(task, redis_params, key, true, cb, 'EVAL',
    { INCR_SCRIPT, '1', key, tostring(period + 60), tostring(msgs) })
  if not ok then rspamd_logger.warnx(task, '%s: cannot reach redis', N) end
end

rspamd_config:register_symbol({
  name = 'GENCORE_LIMITS_CHECK', type = 'prefilter', callback = limits_cb,
  priority = 10, flags = 'empty,nostat',
})
