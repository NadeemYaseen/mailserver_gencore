-- SPDX-License-Identifier: GPL-3.0-or-later
-- gencore_mailtext: disclaimers on mail sent outside, and a tag on mail from outside (roadmap v0.4, C-06).
--
-- Settings come from the map gencore_mailtext.map (one JSON line, written by gencore-ratelimit-sync from the panel's
-- Data protection -> Mail text settings):
--   {"disclaimer":{"text":"...","html":"..."} or null, "tag":"[EXTERNAL]" or "", "domains":["example.com", ...]}
--
-- The disclaimer is added in a prefilter, before DKIM signing (a normal filter), so the signature covers it. Only the
-- body goes back to Postfix through the milter; when the footer needs a new Content-Type/Content-Transfer-Encoding the
-- same headers are changed through the milter reply, so the signed headers match what is delivered.
-- Signed or encrypted messages (multipart/signed, multipart/encrypted, S/MIME) are left alone.

local rspamd_logger = require "rspamd_logger"
local lua_mime = require "lua_mime"
local ucl = require "ucl"
local N = 'gencore_mailtext'
local MAP = require('rspamd_util').file_exists('/var/lib/gencore/maps') and '/var/lib/gencore/maps/gencore_mailtext.map'
  or '/etc/rspamd/local.d/gencore_mailtext.map'

local cfg, local_domains = {}, {}

local function parse_map(data)
  local new, doms = {}, {}
  for line in tostring(data or ''):gmatch('[^\r\n]+') do
    if line:sub(1, 1) == '{' then
      local p = ucl.parser()
      local ok = p:parse_string(line)
      local o = ok and p:get_object()
      if type(o) == 'table' then
        new = o
        for _, d in ipairs(type(o.domains) == 'table' and o.domains or {}) do doms[tostring(d):lower()] = true end
      else
        rspamd_logger.warnx(rspamd_config, '%s: the map does not parse', N)
      end
    end
  end
  cfg, local_domains = new, doms
end

rspamd_config:add_map({
  type = 'callback', url = 'file://' .. MAP, description = 'GenCore disclaimers and external tag', callback = parse_map,
})

local function unsafe_to_change(task)
  local ct = task:get_header('Content-Type') or ''
  ct = ct:lower()
  return ct:find('multipart/signed', 1, true) or ct:find('multipart/encrypted', 1, true)
    or ct:find('application/pkcs7-mime', 1, true) or ct:find('application/x-pkcs7-mime', 1, true)
end

local function add_disclaimer(task, d)
  if task:get_header('X-GenCore-Disclaimer') or unsafe_to_change(task) then return end
  local r = lua_mime.add_text_footer(task, d.html, d.text)
  if not r or not r.out then return end
  local nl = '\r\n'
  local new_ct, new_cte
  if r.need_rewrite_ct then
    new_ct = string.format('%s/%s; charset=utf-8', r.new_ct.type, r.new_ct.subtype)
    new_cte = r.new_cte or 'quoted-printable'
  end
  local msg = {}
  task:headers_foreach(function(name, hdr)
    local n = name:lower()
    if not (new_ct and (n == 'content-type' or n == 'content-transfer-encoding')) then
      msg[#msg + 1] = hdr.raw:gsub('\r?\n?$', '') .. nl
    end
  end, { full = true })
  if new_ct then
    msg[#msg + 1] = 'Content-Type: ' .. new_ct .. nl
    msg[#msg + 1] = 'Content-Transfer-Encoding: ' .. new_cte .. nl
  end
  msg[#msg + 1] = nl
  for _, o in ipairs(r.out) do
    if type(o) == 'string' then msg[#msg + 1] = o .. nl
    else msg[#msg + 1] = tostring(o[1]) .. (o[2] and nl or '') end
  end
  task:set_message(msg)
  local reply = { add_headers = { ['X-GenCore-Disclaimer'] = 'yes' } }
  if new_ct then
    reply.remove_headers = { ['Content-Type'] = 0, ['Content-Transfer-Encoding'] = 0 }
    reply.add_headers['Content-Type'] = new_ct
    reply.add_headers['Content-Transfer-Encoding'] = new_cte
  end
  task:set_milter_reply(reply)
  task:insert_result('GENCORE_DISCLAIMER', 1.0)
end

local function tag_external(task, tag)
  if task:get_header('X-GenCore-External') then return end
  local raw = task:get_header_raw('Subject') or ''
  raw = raw:gsub('\r?\n', ''):gsub('^%s+', '')
  local reply = { add_headers = { ['X-GenCore-External'] = 'yes' } }
  if raw:sub(1, #tag) ~= tag then
    reply.remove_headers = { ['Subject'] = 0 }
    reply.add_headers['Subject'] = raw ~= '' and (tag .. ' ' .. raw) or tag
  end
  task:set_milter_reply(reply)
  task:insert_result('GENCORE_EXTERNAL', 1.0)
end

local function mailtext_cb(task)
  if not cfg or (not cfg.disclaimer and (cfg.tag or '') == '') then return end
  if task:has_pre_result() then return end
  local user = task:get_user()
  local any_local, any_external = false, false
  for _, r in ipairs(task:get_recipients('smtp') or {}) do
    if local_domains[(r.domain or ''):lower()] then any_local = true else any_external = true end
  end
  if user then
    local d = cfg.disclaimer
    if type(d) == 'table' and any_external and (d.text or d.html) then
      add_disclaimer(task, d)
    end
  else
    local from = task:get_from('smtp')
    local fdom = (from and from[1] and from[1].domain or ''):lower()
    local tag = cfg.tag or ''
    if tag ~= '' and any_local and not local_domains[fdom] then
      tag_external(task, tag)
    end
  end
end

-- after gencore_dlp (priority 5), so DLP scans what the user wrote and not the disclaimer
local id = rspamd_config:register_symbol({
  name = 'GENCORE_MAILTEXT', type = 'prefilter', callback = mailtext_cb, flags = 'empty,nostat', priority = 1,
})
rspamd_config:register_symbol({ name = 'GENCORE_DISCLAIMER', type = 'virtual', parent = id, score = 0.0,
  description = 'GenCore: disclaimer added', group = 'gencore' })
rspamd_config:register_symbol({ name = 'GENCORE_EXTERNAL', type = 'virtual', parent = id, score = 0.0,
  description = 'GenCore: mail from outside tagged', group = 'gencore' })
