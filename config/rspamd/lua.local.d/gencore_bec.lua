-- SPDX-License-Identifier: GPL-3.0-or-later
-- gencore_bec: impersonation checks on mail from outside (roadmap S-04, business email compromise).
--
--   GENCORE_LOOKALIKE      the From domain looks like one of ours but is not (azzrnedical.info, azzmedical-info.com,
--                          azzmedica1.info): one or two letters changed, look-alike letters swapped, ours plus a word
--   GENCORE_IMPERSONATION  the From display name is the name of one of our mailboxes, but the address is outside
--
-- Settings from the map gencore_bec.map (one JSON line, written by gencore-ratelimit-sync):
--   {"on":1, "names_on":1, "lookalike":6.0, "names":3.0, "domains":["example.com"], "people":["jane doe", ...]}
-- The scores add to the spam score (6 = Junk by default). Mail from a signed-in user is not checked.

local rspamd_logger = require "rspamd_logger"
local rspamd_util = require "rspamd_util"
local ucl = require "ucl"
local N = 'gencore_bec'
local MAP = rspamd_util.file_exists('/var/lib/gencore/maps') and '/var/lib/gencore/maps/gencore_bec.map'
  or '/etc/rspamd/local.d/gencore_bec.map'

local cfg, ours, people, skel = {}, {}, {}, {}

-- the "skeleton" of a name: look-alike letters folded together, so azzrnedica1 and azzmedical meet
local FOLD = { { 'rn', 'm' }, { 'vv', 'w' }, { 'cl', 'd' }, { '0', 'o' }, { '1', 'l' }, { 'i', 'l' }, { '3', 'e' },
  { '5', 's' }, { '@', 'a' }, { '_', '' }, { '-', '' } }
local function skeleton(s)
  s = s:lower()
  for _, p in ipairs(FOLD) do s = s:gsub(p[1], p[2]) end
  return s
end

local function lev(a, b, max)
  local la, lb = #a, #b
  if math.abs(la - lb) > max then return max + 1 end
  local prev = {}
  for j = 0, lb do prev[j] = j end
  for i = 1, la do
    local cur, best = { [0] = i }, i
    local ca = a:byte(i)
    for j = 1, lb do
      local cost = (ca == b:byte(j)) and 0 or 1
      cur[j] = math.min(prev[j] + 1, cur[j - 1] + 1, prev[j - 1] + cost)
      if cur[j] < best then best = cur[j] end
    end
    if best > max then return max + 1 end
    prev = cur
  end
  return prev[lb]
end

local function label(d)    -- the registrable part without the ending: azzmedical.info -> azzmedical
  return (d:match('^(.-)%.[^.]+$') or d)
end

local function parse_map(data)
  for line in tostring(data or ''):gmatch('[^\r\n]+') do
    if line:sub(1, 1) == '{' then
      local p = ucl.parser()
      local ok = p:parse_string(line)
      local o = ok and p:get_object()
      if type(o) == 'table' then
        local d, pp, sk = {}, {}, {}
        for _, x in ipairs(type(o.domains) == 'table' and o.domains or {}) do
          x = tostring(x):lower(); d[x] = true
          local l = label(x)
          if #l >= 4 then sk[#sk + 1] = { dom = x, lab = l, sk = skeleton(l) } end
        end
        for _, x in ipairs(type(o.people) == 'table' and o.people or {}) do pp[tostring(x):lower()] = true end
        cfg, ours, people, skel = o, d, pp, sk
      else
        rspamd_logger.warnx(rspamd_config, '%s: the map does not parse', N)
      end
      return
    end
  end
end

rspamd_config:add_map({ type = 'callback', url = 'file://' .. MAP, description = 'GenCore impersonation checks', callback = parse_map })

local function lookalike(dom)
  if ours[dom] then return nil end
  -- a subdomain of ours is ours
  for d in pairs(ours) do if dom:sub(-(#d + 1)) == '.' .. d then return nil end end
  local l = label(dom)
  local first = dom:match('^[^.]+') or dom
  local ls, fs = skeleton(l), skeleton(first)
  for _, o in ipairs(skel) do
    if ls == o.sk or fs == o.sk then return o.dom end                        -- azzrnedica1.info, azzmedical.co
    if #o.lab >= 6 and (lev(l, o.lab, 2) <= (#o.lab >= 10 and 2 or 1)) then return o.dom end   -- one or two letters off
    if #o.lab >= 6 and (fs:find(o.sk, 1, true) or ls:find(o.sk, 1, true)) then return o.dom end -- azzmedical-billing.com
  end
  return nil
end

local function bec_cb(task)
  if not cfg or cfg.on ~= 1 or task:get_user() then return end
  local from = task:get_from('mime')
  local f = from and from[1]
  if not f or not f.domain or f.domain == '' then return end
  local dom = f.domain:lower()
  local hit = lookalike(dom)
  if hit then
    task:insert_result('GENCORE_LOOKALIKE', tonumber(cfg.lookalike) or 6.0, dom .. '~' .. hit)
  end
  if cfg.names_on == 1 and not ours[dom] and f.name and f.name ~= '' then
    local name = f.name:lower():gsub('[%s"\']+', ' '):gsub('^ ', ''):gsub(' $', '')
    if people[name] then
      task:insert_result('GENCORE_IMPERSONATION', tonumber(cfg.names) or 3.0, name)
    end
  end
end

local id = rspamd_config:register_symbol({ name = 'GENCORE_BEC_CHECK', type = 'callback', callback = bec_cb, flags = 'nostat' })
-- score 1.0: the plugin passes the configured score as the weight
rspamd_config:register_symbol({ name = 'GENCORE_LOOKALIKE', type = 'virtual', parent = id, score = 1.0,
  group = 'gencore', description = 'From domain looks like one of ours' })
rspamd_config:register_symbol({ name = 'GENCORE_IMPERSONATION', type = 'virtual', parent = id, score = 1.0,
  group = 'gencore', description = 'Display name of one of our people on an outside address' })
