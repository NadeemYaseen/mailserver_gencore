-- SPDX-License-Identifier: GPL-3.0-or-later
-- gencore_attach: attachment policy (roadmap v0.4, C-07).
--
-- Settings come from the map gencore_attach.map (one JSON line, written by gencore-ratelimit-sync from the panel's
-- Data protection -> Attachments):
--   {"on":1, "dir":"in"|"both", "block":["exe","js",...], "max_mb":0, "enc":0|1, "action":"reject"|"junk"}
-- in = mail from outside (no signed-in user); both = also mail our users send.
-- A blocked file type matches by its name, by what the file really is (magic bytes), and for files inside archives.
-- enc = 1 also stops password-protected archives (their content cannot be checked). max_mb = 0: no size limit.
-- reject refuses the message (5.7.1 naming the file); junk delivers it to the Junk folder. Each stop is reported to
-- Redis gcdlp:new (rule_id 0, "Attachment policy"), so it shows with the data protection incidents.

local rspamd_logger = require "rspamd_logger"
local lua_redis = require "lua_redis"
local ucl = require "ucl"
local rspamd_util = require "rspamd_util"
local N = 'gencore_attach'
local MAP = rspamd_util.file_exists('/var/lib/gencore/maps') and '/var/lib/gencore/maps/gencore_attach.map'
  or '/etc/rspamd/local.d/gencore_attach.map'
local redis_params = lua_redis.parse_redis_server(N) or lua_redis.parse_redis_server('ratelimit')

local cfg, blocked = {}, {}

local function parse_map(data)
  for line in tostring(data or ''):gmatch('[^\r\n]+') do
    if line:sub(1, 1) == '{' then
      local p = ucl.parser()
      local ok = p:parse_string(line)
      local o = ok and p:get_object()
      if type(o) == 'table' then
        local b = {}
        for _, x in ipairs(type(o.block) == 'table' and o.block or {}) do b[tostring(x):lower()] = true end
        cfg, blocked = o, b
      else
        rspamd_logger.warnx(rspamd_config, '%s: the map does not parse', N)
      end
      return
    end
  end
  cfg, blocked = {}, {}
end

rspamd_config:add_map({
  type = 'callback', url = 'file://' .. MAP, description = 'GenCore attachment policy', callback = parse_map,
})

local function ext_of(name)
  name = tostring(name or ''):lower():gsub('[%s%.]+$', '')
  return name:match('%.([%w]+)$')
end

local function attach_cb(task)
  if not cfg or cfg.on ~= 1 or task:has_pre_result() then return end
  local user = task:get_user()
  if user and cfg.dir ~= 'both' then return end
  local max = tonumber(cfg.max_mb) or 0
  local found = {}   -- { {t=, name=} }
  for _, p in ipairs(task:get_parts() or {}) do
    local fname = p:get_filename()
    if fname then
      local e = ext_of(fname)
      local de = p:get_detected_ext()
      if (e and blocked[e]) or (de and blocked[de:lower()]) then
        table.insert(found, { t = 'type', name = fname })
      end
      if max > 0 and p:get_length() > max * 1024 * 1024 then
        table.insert(found, { t = 'size', name = fname })
      end
    end
    if p:is_archive() then
      local arch = p:get_archive()
      if cfg.enc == 1 and (arch:is_encrypted() or arch:is_unreadable()) then
        table.insert(found, { t = 'encrypted', name = fname or 'archive' })
      end
      for _, f in ipairs(arch:get_files_full(1000) or {}) do
        local e = f.name and ext_of(f.name)
        if e and blocked[e] then
          table.insert(found, { t = 'type', name = (fname or 'archive') .. '/' .. f.name })
        elseif cfg.enc == 1 and f.encrypted then
          table.insert(found, { t = 'encrypted', name = fname or 'archive' })
        end
      end
    end
  end
  if #found == 0 then return end

  local names, kinds = {}, {}
  for _, f in ipairs(found) do
    if #names < 5 then table.insert(names, tostring(f.name):sub(1, 120)) end
    kinds[f.t] = (kinds[f.t] or 0) + 1
  end
  local why = found[1].t == 'size' and 'is larger than the allowed size'
    or (found[1].t == 'encrypted' and 'is a password-protected archive' or 'is a file type that is not allowed')
  if cfg.action == 'junk' then
    task:insert_result('GENCORE_ATTACH', 1.0, names)
    task:set_pre_result('add header', 'attachment policy', N)
  else
    task:insert_result('GENCORE_ATTACH_BLOCK', 1.0, names)
    task:set_pre_result('reject', string.format('5.7.1 Message refused: the attachment "%s" %s',
      tostring(found[1].name):gsub('[^%w%._%-/ ]', '_'):sub(1, 80), why), N)
  end
  if redis_params then
    local from = task:get_from('smtp')
    local rcpts = {}
    for _, r in ipairs(task:get_recipients('smtp') or {}) do table.insert(rcpts, (r.addr or ''):lower()) end
    local matches = {}
    for t, n in pairs(kinds) do
      local s = {}
      for _, f in ipairs(found) do if f.t == t and #s < 3 then table.insert(s, tostring(f.name):sub(1, 120)) end end
      table.insert(matches, { t = 'attach-' .. t, count = n, sample = s })
    end
    local inc = ucl.to_format({
      ts = math.floor(rspamd_util.get_time()), rule_id = 0,
      rule_name = 'Attachment policy', mode = cfg.action == 'junk' and 'junk' or 'block',
      dir = user and 'out' or 'in', sender = (from and from[1] and from[1].addr or ''):lower(),
      rcpts = table.concat(rcpts, ','), subject = (task:get_subject() or ''):sub(1, 250),
      matches = matches, uid = task:get_uid(), size = task:get_size(),
    }, 'json-compact')
    lua_redis.redis_make_request(task, redis_params, 'gcdlp:new', true, function(err)
      if err then rspamd_logger.errx(task, '%s: could not report: %s', N, err) end
    end, 'LPUSH', { 'gcdlp:new', inc })
  end
  rspamd_logger.infox(task, '%s: %s %s', N, cfg.action == 'junk' and 'junk;' or 'refused;', table.concat(names, ', '))
end

-- after DLP (5), before the disclaimer (1)
local id = rspamd_config:register_symbol({
  name = 'GENCORE_ATTACH_CHECK', type = 'prefilter', callback = attach_cb, flags = 'empty,nostat', priority = 3,
})
rspamd_config:register_symbol({ name = 'GENCORE_ATTACH', type = 'virtual', parent = id, score = 0.0,
  group = 'gencore', description = 'Attachment policy: delivered to Junk' })
rspamd_config:register_symbol({ name = 'GENCORE_ATTACH_BLOCK', type = 'virtual', parent = id, score = 0.0,
  group = 'gencore', description = 'Attachment policy: refused' })
