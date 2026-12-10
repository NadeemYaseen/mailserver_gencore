-- SPDX-License-Identifier: GPL-3.0-or-later
-- gencore_dlp: data loss prevention rules (roadmap v0.4, C-01).
--
-- Rules come from the map gencore_dlp.map (written by gencore-ratelimit-sync from emailpanel.dlp_rules), one JSON
-- object per line, plus a "#domains a,b" line naming this server's domains (to tell outside recipients apart):
--   {"id":1,"name":"Card numbers","mode":"monitor"|"block","dir":"out"|"in"|"both","scope":"*"|"@dom"|"user@dom",
--    "ext":1,"any":1,"det":[{"t":"card","n":1},{"t":"cnic","n":1},{"t":"iban","n":1},
--    {"t":"words","n":2,"w":["diagnosis","mrn"]},{"t":"regex","n":1,"re":"MRN-[0-9]{6}"},{"t":"ext","x":["xlsx","csv"]}]}
-- out = sent by a signed-in user, in = everything else. ext = only when a recipient is outside this server.
-- any = 1: one detector reaching its count is enough; 0: all of them must.
-- A matching rule adds GENCORE_DLP (monitor, score 0), refuses the message (block: 5.7.1 with the rule's name) or
-- holds it in Postfix's hold queue for an administrator to approve (hold: GENCORE_DLP_HOLD; panel -> Held),
-- and reports an incident (masked samples only) to Redis gcdlp:new, which gencore-dlp moves to the panel.

local rspamd_logger = require "rspamd_logger"
local rspamd_regexp = require "rspamd_regexp"
local lua_redis = require "lua_redis"
local ucl = require "ucl"
local N = 'gencore_dlp'
local MAP = require('rspamd_util').file_exists('/var/lib/gencore/maps') and '/var/lib/gencore/maps/gencore_dlp.map'
  or '/etc/rspamd/local.d/gencore_dlp.map'
local MAX_TEXT = 2 * 1024 * 1024
local redis_params = lua_redis.parse_redis_server(N) or lua_redis.parse_redis_server('ratelimit')

local rules, local_domains = {}, {}

local function parse_map(data)
  local new, doms = {}, {}
  for line in tostring(data or ''):gmatch('[^\r\n]+') do
    local d = line:match('^#domains%s+(.+)$')
    if d then
      for x in d:gmatch('[^,%s]+') do doms[x:lower()] = true end
    elseif line:sub(1, 1) == '{' then
      local p = ucl.parser()
      local ok = p:parse_string(line)
      local r = ok and p:get_object()
      if type(r) == 'table' and r.id and type(r.det) == 'table' then
        for _, det in ipairs(r.det) do
          if det.t == 'regex' and type(det.re) == 'string' then
            det.cre = rspamd_regexp.create_cached(det.re, "i")
          elseif det.t == 'words' and type(det.w) == 'table' then
            local lw = {}
            for _, w in ipairs(det.w) do if type(w) == 'string' and w ~= '' then table.insert(lw, w:lower()) end end
            det.w = lw
          end
        end
        table.insert(new, r)
      else
        rspamd_logger.warnx(rspamd_config, '%s: skipped a rule line that does not parse', N)
      end
    end
  end
  rules, local_domains = new, doms
end

rspamd_config:add_map({
  type = 'callback', url = 'file://' .. MAP, description = 'GenCore DLP rules', callback = parse_map,
})

-- ── detectors ──────────────────────────────────────────────────────────────────────────────────────────────────
local function luhn(digits)
  local sum, alt = 0, false
  for i = #digits, 1, -1 do
    local n = digits:byte(i) - 48
    if alt then n = n * 2; if n > 9 then n = n - 9 end end
    sum = sum + n; alt = not alt
  end
  return sum % 10 == 0
end

local function iban_ok(s)
  if #s < 15 or #s > 34 then return false end
  local r = s:sub(5) .. s:sub(1, 4)
  local rem = 0
  for i = 1, #r do
    local c = r:sub(i, i)
    local v = c:match('%d') and c or tostring(c:byte() - 55)   -- A=10 … Z=35
    for j = 1, #v do rem = (rem * 10 + (v:byte(j) - 48)) % 97 end
  end
  return rem == 1
end

local function mask(s)
  local keep = 4
  if #s <= keep then return string.rep('*', #s) end
  return string.rep('*', #s - keep) .. s:sub(-keep)
end

local DETECT = {}

function DETECT.card(text)
  local found, seen = {}, {}
  for m in text:gmatch('%f[%d]%d[%d %-]+%d%f[%D]') do
    local d = m:gsub('[^%d]', '')
    if #d >= 13 and #d <= 19 and not seen[d] and luhn(d) and not d:match('^(%d)%1+$') then
      seen[d] = true; table.insert(found, mask(d))
    end
  end
  return found
end

function DETECT.cnic(text)   -- Pakistani CNIC 12345-1234567-1
  local found, seen = {}, {}
  for m in text:gmatch('%f[%d]%d%d%d%d%d%-%d%d%d%d%d%d%d%-%d%f[%D]') do
    if not seen[m] then seen[m] = true; table.insert(found, mask(m:gsub('%-', ''))) end
  end
  return found
end

function DETECT.iban(text)
  local found, seen = {}, {}
  for m in text:upper():gmatch('%f[%w]%u%u%d%d[%u%d ]+') do
    local s = m:gsub(' ', '')
    if not seen[s] and iban_ok(s) then seen[s] = true; table.insert(found, s:sub(1, 4) .. mask(s:sub(5))) end
  end
  return found
end

local function is_word(c) return c ~= '' and c:match('[%w]') ~= nil end

function DETECT.words(text, det, ltext)
  local found = {}
  for _, w in ipairs(det.w or {}) do
    local init = 1
    while true do
      local s, e = ltext:find(w, init, true)
      if not s then break end
      if not is_word(ltext:sub(s - 1, s - 1)) and not is_word(ltext:sub(e + 1, e + 1)) then table.insert(found, w) end
      init = e + 1
      if #found > 1000 then break end
    end
  end
  return found
end

function DETECT.regex(text, det)
  if not det.cre then return {} end
  local found = {}
  local res = det.cre:search(text, false, true)
  for _, m in ipairs(res or {}) do
    local s = type(m) == 'table' and tostring(m[1]) or tostring(m)
    table.insert(found, mask(s))
    if #found > 1000 then break end
  end
  return found
end

function DETECT.ext(_, det, _, files)
  local want, found = {}, {}
  for _, x in ipairs(det.x or {}) do want[tostring(x):lower():gsub('^%.', '')] = true end
  for _, f in ipairs(files) do
    local e = f:lower():match('%.([%w]+)$')
    if e and want[e] then table.insert(found, f) end
  end
  return found
end

-- ── message ───────────────────────────────────────────────────────────────────────────────────────────────────
local function gather(task)
  local chunks, files, size = { task:get_subject() or '' }, {}, 0
  for _, p in ipairs(task:get_text_parts() or {}) do
    local c = p:get_content()
    if c then
      local s = tostring(c); size = size + #s
      if size > MAX_TEXT then break end
      table.insert(chunks, s)
    end
  end
  for _, p in ipairs(task:get_parts() or {}) do
    local fn = p:get_filename()
    if fn then
      table.insert(files, fn)
      table.insert(chunks, fn)
      local t, st = p:get_type()
      if t == 'text' and (st == 'csv' or st == 'plain') and size < MAX_TEXT then
        local c = p:get_content()
        if c then local s = tostring(c); size = size + #s; table.insert(chunks, s) end
      end
    end
  end
  return table.concat(chunks, '\n'), files
end

local function in_scope(rule, addrs)
  local sc = tostring(rule.scope or '*'):lower()
  if sc == '*' or sc == '' then return true end
  for _, a in ipairs(addrs) do
    if sc:sub(1, 1) == '@' then
      if a:sub(-#sc) == sc then return true end
    elseif a == sc then
      return true
    end
  end
  return false
end

local function dlp_cb(task)
  if #rules == 0 then return end
  local user = task:get_user()
  -- S-05a: the portal's own notice ("X sent you a secure message") is sent by gencore-secure from this server; a
  -- "send securely" rule must not catch it again. Only unauthenticated mail from loopback counts, so a user cannot
  -- skip the rules by adding the header.
  if not user and task:get_header('X-GenCore-Secure-Notice') then
    local ip = task:get_from_ip()
    if not ip or not ip:is_valid() or ip:is_local() then return end
  end
  local dir = user and 'out' or 'in'
  local from = task:get_from('smtp')
  local sender = (from and from[1] and from[1].addr or ''):lower()
  local rcpts, external = {}, false
  for _, r in ipairs(task:get_recipients('smtp') or {}) do
    if r.addr and r.addr ~= '' then
      local a = r.addr:lower(); table.insert(rcpts, a)
      if not local_domains[(r.domain or ''):lower()] then external = true end
    end
  end
  local text, files, ltext
  local hits = {}
  for _, rule in ipairs(rules) do
    local rd = rule.dir or 'out'
    if (rd == 'both' or rd == dir) and (not tonumber(rule.ext) or tonumber(rule.ext) == 0 or external)
        and in_scope(rule, dir == 'out' and { sender, (user or ''):lower() } or rcpts) then
      if not text then text, files = gather(task); ltext = text:lower() end
      local matched, all, detail = false, true, {}
      for _, det in ipairs(rule.det) do
        local f = DETECT[det.t]
        local found = f and f(text, det, ltext, files) or {}
        local need = math.max(1, tonumber(det.n) or 1)
        if #found >= need then
          matched = true
          local sample = {}
          for i = 1, math.min(3, #found) do sample[i] = found[i] end
          table.insert(detail, { t = det.t, count = #found, sample = sample })
        else
          all = false
        end
      end
      if (tonumber(rule.any) == 0 and all and #rule.det > 0) or (tonumber(rule.any) ~= 0 and matched) then
        table.insert(hits, { rule = rule, detail = detail })
      end
    end
  end
  if #hits == 0 then return end

  local names, block, hold, secure = {}, nil, nil, nil
  for _, h in ipairs(hits) do
    table.insert(names, tostring(h.rule.name or h.rule.id))
    if h.rule.mode == 'block' and not block then block = h.rule end
    if h.rule.mode == 'hold' and not hold then hold = h.rule end
    if h.rule.mode == 'secure' and not secure then secure = h.rule end
  end
  local mode = block and 'block' or (hold and 'hold' or (secure and 'secure' or 'monitor'))
  if block then
    task:insert_result('GENCORE_DLP_BLOCK', 1.0, names)
    task:set_pre_result('reject', string.format('5.7.1 Message blocked by the mail policy "%s". Contact your administrator.',
      tostring(block.name or block.id)), N)
  elseif hold then
    -- the custom action "quarantine" (actions.conf) makes the milter put the message in Postfix's hold queue; 'least'
    -- lets the other filters (DKIM signing) run, so an approved message leaves signed and is not scanned again
    task:insert_result('GENCORE_DLP_HOLD', 1.0, names)
    task:set_pre_result({ action = 'quarantine', module = N, flags = 'least',
      message = string.format('Held for approval by the mail policy "%s"', tostring(hold.name or hold.id)) })
  elseif secure then
    -- S-05a: Postfix's milter_header_checks sends a message with this header to gencore-secure: outside recipients
    -- get a link to the secure-message portal instead of the message
    task:insert_result('GENCORE_DLP_SECURE', 1.0, names)
    if not task:get_header('X-GenCore-Secure') then
      task:set_milter_reply({ add_headers = { ['X-GenCore-Secure'] = 'rule' } })
    end
  else
    task:insert_result('GENCORE_DLP', 1.0, names)
  end

  if redis_params then
    for _, h in ipairs(hits) do
      local inc = ucl.to_format({
        ts = os.time(), rule_id = h.rule.id, rule_name = h.rule.name, mode = mode, qid = task:get_queue_id() or '',
        dir = dir, sender = sender, rcpts = table.concat(rcpts, ','), subject = (task:get_subject() or ''):sub(1, 250),
        matches = h.detail, uid = task:get_uid(), size = task:get_size(),
      }, 'json-compact')
      lua_redis.redis_make_request(task, redis_params, 'gcdlp:new', true, function(err)
        if err then rspamd_logger.errx(task, '%s: could not report an incident: %s', N, err) end
      end, 'LPUSH', { 'gcdlp:new', inc })
    end
  end
  rspamd_logger.infox(task, '%s: %s; matched rule(s) %s', N, mode, table.concat(names, ', '))
end

local id = rspamd_config:register_symbol({
  name = 'GENCORE_DLP_CHECK', type = 'prefilter', callback = dlp_cb, flags = 'empty,nostat', priority = 5,
})
rspamd_config:register_symbol({ name = 'GENCORE_DLP', type = 'virtual', parent = id, score = 0.0,
  group = 'gencore', description = 'Matched a data loss prevention rule (monitor)' })
rspamd_config:register_symbol({ name = 'GENCORE_DLP_HOLD', type = 'virtual', parent = id, score = 0.0,
  group = 'gencore', description = 'Held for approval by a data loss prevention rule' })
rspamd_config:register_symbol({ name = 'GENCORE_DLP_SECURE', type = 'virtual', parent = id, score = 0.0,
  group = 'gencore', description = 'Sent through the secure-message portal by a data loss prevention rule' })
rspamd_config:register_symbol({ name = 'GENCORE_DLP_BLOCK', type = 'virtual', parent = id, score = 0.0,
  group = 'gencore', description = 'Blocked by a data loss prevention rule' })
