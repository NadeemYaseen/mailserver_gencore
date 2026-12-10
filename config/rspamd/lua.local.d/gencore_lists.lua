-- SPDX-License-Identifier: GPL-3.0-or-later
-- gencore_lists: allow and block lists for incoming mail (roadmap M-02), from the panel's "Allow & block lists".
--
-- Map /etc/rspamd/local.d/gencore_lists.map (gencore-ratelimit-sync, from emailpanel.sender_lists):
--   id|allow or block|owner|pattern
-- owner: '@.' = whole server, '@example.com' = a domain, 'user@example.com' = one mailbox.
-- pattern: a sender address, '@domain' (also its subdomains) or an IP address / range (v4 or v6, optional /bits).
--
-- For each recipient the most specific owner with a matching entry decides (mailbox > domain > server); at the same
-- level "allow" wins. The sender is the envelope sender and the From: header. An address or domain allow entry only
-- counts when SPF and DMARC do not fail (a forged From: does not pass the list); an IP entry always counts.
-- Every recipient blocks       -> rejected ("554 5.7.1 ... blocked by the recipient")
-- Some recipients block        -> GENCORE_BLOCKLIST (+8: delivered to Junk)
-- Every recipient allows       -> GENCORE_ALLOWLIST (-20: not marked as spam; viruses are still refused)
-- Hits are counted in Redis (gcls:<id>) and copied to the panel by the sync job.

local rspamd_logger = require "rspamd_logger"
local rspamd_ip = require "rspamd_ip"
local lua_redis = require "lua_redis"
local N = 'gencore_lists'
-- Docker: the controller writes the map into the shared folder /var/lib/gencore/maps; read it there directly (a
-- symlink in local.d is not re-read after the file is replaced). Single server: next to the Rspamd config.
local MAP = require('rspamd_util').file_exists('/var/lib/gencore/maps') and '/var/lib/gencore/maps/gencore_lists.map'
  or '/etc/rspamd/local.d/gencore_lists.map'

local by_owner = {}   -- owner -> list of { id, kind, addr | dom | ip, bits }
local redis_params = lua_redis.parse_redis_server(N) or lua_redis.parse_redis_server('ratelimit')

local function parse_map(data)
  local new = {}
  for line in tostring(data or ''):gmatch('[^\r\n]+') do
    local id, kind, owner, pat = line:match('^(%d+)|(%a+)|([^|]+)|([^|]+)$')
    if id and (kind == 'allow' or kind == 'block') then
      local e = { id = tonumber(id), kind = kind }
      if pat:sub(1, 1) == '@' then
        e.dom = pat:sub(2)
      elseif pat:find('@', 1, true) then
        e.addr = pat
      else
        local a, bits = pat:match('^([^/]+)/(%d+)$')
        local ip = rspamd_ip.from_string(a or pat)
        if ip and ip:is_valid() then
          e.bits = tonumber(bits) or (ip:get_version() == 6 and 128 or 32)
          e.net = ip:apply_mask(e.bits):to_string()
          e.v = ip:get_version()
        end
      end
      if e.dom or e.addr or e.net then
        new[owner] = new[owner] or {}
        table.insert(new[owner], e)
      end
    end
  end
  by_owner = new
end

rspamd_config:add_map({
  type = 'callback', url = 'file://' .. MAP, description = 'GenCore allow and block lists',
  callback = parse_map,
})

local function dom_match(d, want)
  return d == want or (#d > #want and d:sub(-(#want + 1)) == '.' .. want)
end

-- first decision for one owner: 'allow' beats 'block'; returns kind, entry
local function decide(entries, s)
  local hit
  for _, e in ipairs(entries or {}) do
    local m = false
    if e.addr then
      m = s.addrs[e.addr] ~= nil
    elseif e.dom then
      for d in pairs(s.doms) do if dom_match(d, e.dom) then m = true break end end
    elseif e.net and s.ip and s.ip:get_version() == e.v then
      m = s.ip:apply_mask(e.bits):to_string() == e.net
    end
    if m and (e.net or e.kind == 'block' or s.trusted) then
      if e.kind == 'allow' then return 'allow', e end
      hit = hit or e
    end
  end
  if hit then return 'block', hit end
end

local function lists_cb(task)
  if task:get_user() or not next(by_owner) then return end   -- authenticated (outgoing) mail is not filtered here
  local s = { addrs = {}, doms = {}, ip = task:get_from_ip() }
  for _, a in ipairs({ (task:get_from('smtp') or {})[1], (task:get_from('mime') or {})[1] }) do
    if a and a.addr and a.addr ~= '' then
      s.addrs[a.addr:lower()] = true
      if a.domain and a.domain ~= '' then s.doms[a.domain:lower()] = true end
    end
  end
  if s.ip and not s.ip:is_valid() then s.ip = nil end
  -- address/domain allow entries need a sender that is not forged
  s.trusted = not (task:has_symbol('R_SPF_FAIL') or task:has_symbol('DMARC_POLICY_REJECT')
    or task:has_symbol('DMARC_POLICY_QUARANTINE') or task:has_symbol('DMARC_POLICY_SOFTFAIL'))

  local rcpts = task:get_recipients('smtp') or {}
  if #rcpts == 0 then return end
  local n_allow, n_block, used = 0, 0, {}
  for _, r in ipairs(rcpts) do
    local user = (r.addr or ''):lower()
    local dom = (r.domain or ''):lower()
    local kind, e
    for _, owner in ipairs({ user, '@' .. dom, '@.' }) do
      kind, e = decide(by_owner[owner], s)
      if kind then break end
    end
    if kind == 'allow' then n_allow = n_allow + 1 elseif kind == 'block' then n_block = n_block + 1 end
    if e then used[e.id] = true end
  end

  if redis_params then
    for id in pairs(used) do
      lua_redis.redis_make_request(task, redis_params, 'gcls:' .. id, true, function() end, 'INCR', { 'gcls:' .. id })
    end
  end
  if n_block == #rcpts then
    rspamd_logger.infox(task, '%s: blocked by the recipients\' block list', N)
    task:insert_result('GENCORE_BLOCKLIST', 1.0, 'all recipients')
    task:set_pre_result('reject', 'Message blocked by the recipient', N)
  elseif n_block > 0 then
    task:insert_result('GENCORE_BLOCKLIST', 1.0, string.format('%d of %d recipients', n_block, #rcpts))
  elseif n_allow == #rcpts then
    task:insert_result('GENCORE_ALLOWLIST', 1.0, 'all recipients')
  end
end

local id = rspamd_config:register_symbol({
  name = 'GENCORE_LISTS_CHECK', type = 'callback', callback = lists_cb, flags = 'empty,nostat',
})
rspamd_config:register_symbol({ name = 'GENCORE_BLOCKLIST', type = 'virtual', parent = id, score = 8.0,
  group = 'gencore', description = 'Sender on a recipient\'s block list' })
rspamd_config:register_symbol({ name = 'GENCORE_ALLOWLIST', type = 'virtual', parent = id, score = -20.0,
  group = 'gencore', description = 'Sender on every recipient\'s allow list' })
-- after SPF and DMARC, so a forged sender does not pass an allow entry
rspamd_config:register_dependency('GENCORE_LISTS_CHECK', 'SPF_CHECK')
rspamd_config:register_dependency('GENCORE_LISTS_CHECK', 'DMARC_CHECK')
