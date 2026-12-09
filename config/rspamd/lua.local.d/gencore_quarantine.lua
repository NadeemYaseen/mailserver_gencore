-- SPDX-License-Identifier: GPL-3.0-or-later
-- gencore_quarantine: keep a copy of incoming mail that is refused for its spam score (roadmap M-01).
--
-- The message is still refused (the sender gets the usual 5xx), but a copy goes to Redis for 7 days:
--   gcq:<uid>  hash: msg, rcpts, from, subject, score, symbols, ip, ts      gcq:new  list of new uids
-- gencore-quarantine (cron, every minute) moves them to files + emailpanel.quarantine, where admins (panel) and
-- users (webmail) can read and release them. Not kept: outgoing mail, viruses, deliberate blocks (allow/block lists,
-- ratelimits: any pre-result), messages over 10 MB.

local rspamd_logger = require "rspamd_logger"
local lua_redis = require "lua_redis"
local N = 'gencore_quarantine'
local MAX = 10 * 1024 * 1024
local TTL = 7 * 86400
local redis_params = lua_redis.parse_redis_server(N) or lua_redis.parse_redis_server('ratelimit')

local function q_cb(task)
  if not redis_params or task:get_user() then return end
  if task:has_pre_result() then return end
  local action = task:get_metric_action()
  if action ~= 'reject' then return end
  for _, s in ipairs({ 'CLAM_VIRUS', 'CLAM_VIRUS_FAIL', 'GENCORE_BLOCKLIST' }) do
    if task:has_symbol(s) then return end
  end
  local content = task:get_content()
  if not content or #content > MAX then return end
  local rcpts = {}
  for _, r in ipairs(task:get_recipients('smtp') or {}) do
    if r.addr and r.addr ~= '' then table.insert(rcpts, r.addr:lower()) end
  end
  if #rcpts == 0 then return end
  local syms = {}
  for _, s in ipairs(task:get_symbols_all() or {}) do
    if (s.score or 0) >= 0.5 then table.insert(syms, string.format('%s(%.1f)', s.name, s.score)) end
  end
  local from = task:get_from('smtp')
  local ip = task:get_from_ip()
  local score = task:get_metric_score()
  local uid = task:get_uid()
  local key = 'gcq:' .. uid
  local function done(err)
    if err then rspamd_logger.errx(task, '%s: could not store %s: %s', N, uid, err) end
  end
  lua_redis.redis_make_request(task, redis_params, key, true, function(err)
    if err then return done(err) end
    lua_redis.redis_make_request(task, redis_params, key, true, function(err2)
      if err2 then return done(err2) end
      lua_redis.redis_make_request(task, redis_params, key, true, done, 'LPUSH', { 'gcq:new', uid })
    end, 'EXPIRE', { key, tostring(TTL) })
  end, 'HMSET', {
    key, 'msg', content, 'rcpts', table.concat(rcpts, ','),
    'from', (from and from[1] and from[1].addr or ''):lower(), 'subject', task:get_subject() or '',
    'score', string.format('%.2f', score and score[1] or 0), 'symbols', table.concat(syms, ' '),
    'ip', ip and ip:is_valid() and tostring(ip) or '', 'ts', tostring(os.time()),
  })
  rspamd_logger.infox(task, '%s: kept a copy of refused message %s for %s', N, uid, table.concat(rcpts, ','))
end

rspamd_config:register_symbol({
  name = 'GENCORE_QUARANTINE', type = 'idempotent', callback = q_cb, flags = 'empty,nostat',
})
