--[[
    Wolfpack Documents Tablet – Fälscherwerkstatt (optional, im Websystem unter Administration → Fälschungen einzuschalten).
    Zuerst wählt man die Schwierigkeitsstufe (ein Brief ist leichter als ein Ausweis); welche Dokumente zu welcher Stufe
    gehören und wie hoch ihre Hürden sind, steht im Websystem. Serverseitig geprüft: Werkstatt in Reichweite,
    Verbrauchsmaterial, echtes Original als Vorlage, Mindest-Arbeitszeit, Abklingzeit je Spieler, Alarm-Risiko.
    Die Qualität ergibt sich aus den bestandenen Geschicklichkeitsprüfungen. Das gedruckte Blatt ist ein normales Dokument-Item – nur der Prüfcode existiert nicht.
]]

local running = {} ---@type table<number, { site: number, level: table, started: number, originals: string[] }>
local sessions = {} ---@type table<number, string>
local cooldown = {} ---@type table<string, number>

local function license(src)
    return GetPlayerIdentifierByType(src, 'license') or ('player:' .. src)
end

local function cfg()
    return GameConfig and GameConfig.forgery or { enabled = false }
end

local function findSite(id)
    for _, s in ipairs(cfg().sites or {}) do
        if s.id == id then return s end
    end
end

local function findLevel(key)
    for _, l in ipairs(cfg().levels or {}) do
        if l.key == key then return l end
    end
end

local function near(src, s)
    return #(GetEntityCoords(GetPlayerPed(src)) - vector3(s.x, s.y, s.z)) <= 3.0
end

local function itemLabel(name)
    local ok, items = pcall(function() return exports.ox_inventory:Items(name) end)
    return ok and type(items) == 'table' and items.label or name
end

-- Werkstätten an die Spieler (nur Position und Prop – ob man dort etwas kann, prüft der Server)
CreateThread(function()
    local last = nil
    while true do
        local c = cfg()
        local state = { enabled = c.enabled == true, sites = c.enabled and c.sites or {} }
        local encoded = json.encode(state)
        if encoded ~= last then
            last = encoded
            GlobalState.samsForgery = state
        end
        Wait(30000)
    end
end)

--- Ansichts-Schlüssel aller Dokument-Items im Inventar (welche davon echt sind, prüft das Websystem).
local function originalsOf(src)
    local out = {}
    for _, slot in pairs(exports.ox_inventory:Search(src, 'slots', Config.DocumentItem) or {}) do
        if slot.metadata and slot.metadata.sams_token then out[#out + 1] = slot.metadata.sams_token end
    end
    return out
end

--- Wie viele verschiedene echte Originale verlangt die Stufe? (Websystem vor 1.48 kennt nur ja/nein)
local function originalsNeeded(l)
    return tonumber(l.originals) or (l.original and 1 or 0)
end

--- Werkstatt in Reichweite, niemand schon dran, Abklingzeit vorbei?
local function siteProblem(src, siteId)
    local s = cfg().enabled and findSite(tonumber(siteId)) or nil
    if not s or not near(src, s) then return Config.Text.forgeNothing end
    if running[src] then return Config.Text.forgeBusy end
    local lic = license(src)
    if cooldown[lic] and os.time() < cooldown[lic] then
        return Config.Text.forgeCooldown:format(math.ceil((cooldown[lic] - os.time()) / 60))
    end
end

-- Auswahl am Rechner: Stufen mit Material (und was davon im Inventar ist)
lib.callback.register('sams:forge:menu', function(src, siteId)
    local problem = siteProblem(src, siteId)
    if problem then return { error = problem } end
    local needed = false
    for _, l in ipairs(cfg().levels or {}) do needed = needed or originalsNeeded(l) > 0 end
    local check = needed and Api.post('forge_check', { originals = originalsOf(src) }) or nil
    local out = {}
    for _, l in ipairs(cfg().levels or {}) do
        local genuine = check and check.ok and check.levels and check.levels[l.key]
        local materials = {}
        for _, m in ipairs(l.materials or {}) do
            materials[#materials + 1] = { label = itemLabel(m.item), count = m.count, have = exports.ox_inventory:Search(src, 'count', m.item) or 0 }
        end
        out[#out + 1] = { key = l.key, name = l.name, hint = l.hint, materials = materials, original = l.original,
            originals = originalsNeeded(l), originalsHave = genuine and genuine.have or nil, duration = l.duration, checks = l.checks, difficulty = l.difficulty }
    end
    if #out == 0 then return { error = Config.Text.forgeNothing } end
    return { ok = true, levels = out }
end)

lib.callback.register('sams:forge:start', function(src, siteId, levelKey)
    local problem = siteProblem(src, siteId)
    if problem then return { error = problem } end
    local l = findLevel(levelKey)
    if not l then return { error = Config.Text.forgeNothing } end
    for _, m in ipairs(l.materials or {}) do
        if (exports.ox_inventory:Search(src, 'count', m.item) or 0) < m.count then
            return { error = Config.Text.forgeMaterial:format(m.count, itemLabel(m.item)) }
        end
    end
    local originals = originalsOf(src)
    if originalsNeeded(l) > 0 then
        if #originals == 0 then return { error = Config.Text.forgeOriginal } end
        -- Vor der Arbeit fragen, ob genug echte dabei sind – danach wäre das Material umsonst weg
        local check = Api.post('forge_check', { level = l.key, originals = originals })
        if check and check.ok == false then return { error = check.error or Config.Text.forgeOriginal } end
        if running[src] then return { error = Config.Text.forgeBusy } end
    end
    running[src] = { site = tonumber(siteId), level = l, started = os.time(), originals = originals }
    return { ok = true, duration = l.duration or 60, checks = l.checks or 4, difficulty = l.difficulty or 'medium' }
end)

lib.callback.register('sams:forge:abort', function(src)
    running[src] = nil
    return true
end)

lib.callback.register('sams:forge:finish', function(src, siteId, passed, street)
    local r = running[src]
    running[src] = nil
    local s = cfg().enabled and findSite(tonumber(siteId)) or nil
    if not r or not s or r.site ~= s.id or not near(src, s) then return { error = Config.Text.forgeNothing } end
    local c = r.level
    if os.time() - r.started < math.floor((c.duration or 60) * 0.8) then return { error = Config.Text.forgeNothing } end
    -- Material ist verbraucht – auch wenn der Druck misslingt
    for _, m in ipairs(c.materials or {}) do
        if not exports.ox_inventory:RemoveItem(src, m.item, m.count) then
            return { error = Config.Text.forgeMaterial:format(m.count, itemLabel(m.item)) }
        end
    end
    cooldown[license(src)] = os.time() + (c.cooldown or 0) * 60
    if (c.alert or 0) > 0 and math.random(100) <= c.alert then
        local streetName = type(street) == 'string' and street:sub(1, 80) or ''
        CreateThread(function() Api.post('forge_alert', { street = streetName }) end)
        TriggerEvent('sams:forgeryAlert', src, vector3(s.x, s.y, s.z), streetName) -- für eigene Dispatch-Skripte
    end
    local checks = math.max(1, c.checks or 4)
    passed = math.max(0, math.min(checks, math.floor(tonumber(passed) or 0)))
    if passed == 0 then return { error = Config.Text.forgeFailed } end
    local quality = math.max(1, math.min(100, math.floor(passed / checks * 100) + math.random(-8, 4)))
    local data = Api.post('forge_start', { site_id = s.id, level = c.key, quality = quality, originals = r.originals, license = license(src), player = GetPlayerName(src) })
    if not data or not data.ok then return { error = data and data.error or Config.Text.offline } end
    sessions[src] = data.session
    return { ok = true, url = data.url, origin = data.origin }
end)

lib.callback.register('sams:forge:collect', function(src)
    local session = sessions[src]
    if not session then return { error = Config.Text.forgeNothing } end
    if not exports.ox_inventory:CanCarryItem(src, Config.DocumentItem, 1) then return { error = Config.Text.noSpace } end
    local data = Api.post('forge_result', { session = session, license = license(src) })
    if not data or not data.ok then return { error = data and data.error or Config.Text.offline } end
    sessions[src] = nil
    if not exports.ox_inventory:AddItem(src, Config.DocumentItem, 1, data.metadata) then return { error = Config.Text.noSpace } end
    TriggerEvent('sams:forgeryCreated', src, data.info)
    return { ok = true, label = data.metadata.label }
end)

AddEventHandler('playerDropped', function()
    running[source] = nil
    sessions[source] = nil
end)

-- ------------------------------------ Andockstelle für fremde Crime-Skripte --
--
-- Dein Skript bringt Ort, Material und Minispiel selbst mit. Im Websystem gelten weiter: Hauptschalter, Stufe der Dokumentart
-- („nicht fälschbar“ bleibt gesperrt) und die Qualitätsgrenzen der Stufe. Alle Exports aus einem Thread aufrufen (docs/API.md).

local function player(src)
    src = tonumber(src)
    return src and GetPlayerName(src) and src or nil
end

--- Stufen und fälschbare Dokumentarten; mit type auch die Felder dieses Dokuments. filter: { type?, level?, faction? } oder Dokumentart.
exports('GetForgeryOptions', function(filter)
    return SamsCall('forgery_options', type(filter) == 'table' and filter or { type = filter })
end)

--- Fertige Fälschung anlegen und dem Spieler ins Inventar geben.
--- data = { type, faction?, quality?, person?, holder?, issuer, fields?, original?, give? } – ohne person gelten die Daten des Spielers.
exports('CreateForgery', function(src, data)
    if type(data) ~= 'table' then return { ok = false, error = 'data fehlt' } end
    local target = player(src)
    if src and not target then return { ok = false, error = 'Spieler nicht gefunden' } end
    local give = target ~= nil and data.give ~= false
    if give and not exports.ox_inventory:CanCarryItem(target, Config.DocumentItem, 1) then return { ok = false, error = Config.Text.noSpace } end
    local p = {}
    for k, v in pairs(data) do p[k] = v end
    p.give, p.original = nil, nil
    if target then
        p.license, p.player = license(target), GetPlayerName(target)
        if data.original then p.originals = originalsOf(target) end
        local me = SamsPlayerData and SamsPlayerData(target)
        if me then
            p.person = p.person or me
            p.holder = p.holder or { name = (me.first_name .. ' ' .. me.last_name) }
        end
    end
    local r = SamsCall('forgery_create', p)
    if not r.ok then return r end
    if give and not exports.ox_inventory:AddItem(target, Config.DocumentItem, 1, r.metadata) then
        r.ok, r.error = false, Config.Text.noSpace
        return r
    end
    TriggerEvent('sams:forgeryCreated', target, r)
    return r
end)

--- Fälscherrechner bei einem Spieler öffnen; er füllt selbst aus und bekommt danach das Blatt.
--- opts = { types? | type? | level?, quality?, original? }
exports('OpenForgery', function(src, opts)
    local target = player(src)
    if not target then return { ok = false, error = 'Spieler nicht gefunden' } end
    if running[target] then return { ok = false, error = Config.Text.forgeBusy } end
    opts = type(opts) == 'table' and opts or {}
    local r = SamsCall('forgery_session', { types = opts.types, type = opts.type, level = opts.level, quality = opts.quality,
        originals = opts.original and originalsOf(target) or nil, license = license(target), player = GetPlayerName(target) })
    if not r.ok then return r end
    sessions[target] = r.session
    TriggerClientEvent('sams:forge:open', target, r.url, r.origin)
    return { ok = true, types = r.types }
end)

--- Anonymer Hinweis an die Polizei wie bei einer Werkstatt (Glocke im Websystem, Pug MDT falls angebunden).
--- where: Spieler-ID oder vector3; street: Straßenname (optional).
exports('ForgeryAlert', function(where, street)
    local target = player(where)
    local coords = target and GetEntityCoords(GetPlayerPed(target)) or (type(where) == 'vector3' and where or nil)
    local name = type(street) == 'string' and street:sub(1, 80) or ''
    TriggerEvent('sams:forgeryAlert', target, coords, name)
    local r = Api.post('forge_alert', { street = name })
    return r and r.notified or 0
end)
