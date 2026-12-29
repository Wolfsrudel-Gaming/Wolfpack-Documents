--[[
    Wolfpack Documents Tablet – Fälscherwerkstatt (optional, im Websystem unter Administration → Fälschungen einzuschalten).
    Zuerst wählt man die Schwierigkeitsstufe (ein Brief ist leichter als ein Ausweis), füllt das Dokument am Rechner aus und
    stellt es an der Werkbank von Hand her (Farbe mischen, Platten ausrichten, schneiden, stempeln, Unterschrift nachziehen …).
    Die Werkbank ist eine Seite des Websystems; dort werden die Handgriffe bewertet und die Erfahrung der Spielfigur geführt.
    Hier geprüft: Werkstatt in Reichweite, Verbrauchsmaterial, Abklingzeit je Spieler, Alarm-Risiko.
    Das fertige Blatt ist ein normales Dokument-Item – nur der Prüfcode existiert nicht.
]]

---@class ForgeJob { session: string, site?: table, materials?: table, street?: string, alarm?: boolean, ready?: boolean }
local running = {} ---@type table<number, boolean> Anfrage an das Websystem läuft gerade
local jobs = {} ---@type table<number, ForgeJob>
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

--- Kennung der Spielfigur: Die Erfahrung gehört zur Figur, nicht zum Spieler.
local function character(src)
    local me = SamsPlayerData and SamsPlayerData(src)
    return me and me.citizen_id or ''
end

local function giveBack(src, materials)
    for _, m in ipairs(materials or {}) do exports.ox_inventory:AddItem(src, m.item, m.count) end
end

--- Anonymer Hinweis an die Polizei, höchstens einmal je Arbeit.
local function raiseAlarm(src, job)
    if not job.alarm then return end
    job.alarm = false
    CreateThread(function() Api.post('forge_alert', { street = job.street }) end)
    TriggerEvent('sams:forgeryAlert', src, vector3(job.site.x, job.site.y, job.site.z), job.street) -- für eigene Dispatch-Skripte
end

--- Werkstatt in Reichweite, Websystem aktuell, Abklingzeit vorbei?
local function siteProblem(src, siteId)
    local s = cfg().enabled and findSite(tonumber(siteId)) or nil
    if not s or not near(src, s) then return Config.Text.forgeNothing end
    if not cfg().bench then return Config.Text.forgeOldWeb or 'Das Websystem ist zu alt für die Werkbank (nötig: 1.49).' end
    if running[src] then return Config.Text.forgeBusy end
    local lic = license(src)
    if cooldown[lic] and os.time() < cooldown[lic] then
        return Config.Text.forgeCooldown:format(math.ceil((cooldown[lic] - os.time()) / 60))
    end
    return nil, s
end

-- Auswahl am Rechner: Stufen mit Material und Originalen (und was davon im Inventar ist), dazu die eigene Erfahrung
lib.callback.register('sams:forge:menu', function(src, siteId)
    if jobs[src] and jobs[src].ready then return { ready = true } end
    local problem = siteProblem(src, siteId)
    if problem then return { error = problem } end
    local check = Api.post('forge_check', { originals = originalsOf(src), license = license(src), character = character(src) })
    local out = {}
    for _, l in ipairs(cfg().levels or {}) do
        local genuine = check and check.ok and check.levels and check.levels[l.key]
        local materials = {}
        for _, m in ipairs(l.materials or {}) do
            materials[#materials + 1] = { label = itemLabel(m.item), count = m.count, have = exports.ox_inventory:Search(src, 'count', m.item) or 0 }
        end
        out[#out + 1] = { key = l.key, name = l.name, hint = l.hint, materials = materials, originals = l.originals or 0, originalsHave = genuine and genuine.have or nil,
            duration = l.duration, checks = l.checks, difficulty = l.difficulty, rank = l.rank, rankName = l.rankName }
    end
    if #out == 0 then return { error = Config.Text.forgeNothing } end
    return { ok = true, levels = out, skill = check and check.skill or nil }
end)

-- Arbeit beginnen: Material kommt auf den Tisch, das Websystem prüft die Originale und öffnet Rechner und Werkbank
lib.callback.register('sams:forge:start', function(src, siteId, levelKey, street)
    local problem, site = siteProblem(src, siteId)
    if problem then return { error = problem } end
    local l = findLevel(levelKey)
    if not l then return { error = Config.Text.forgeNothing } end
    for _, m in ipairs(l.materials or {}) do
        if (exports.ox_inventory:Search(src, 'count', m.item) or 0) < m.count then
            return { error = Config.Text.forgeMaterial:format(m.count, itemLabel(m.item)) }
        end
    end
    running[src] = true
    local taken = {}
    for _, m in ipairs(l.materials or {}) do
        if not exports.ox_inventory:RemoveItem(src, m.item, m.count) then
            running[src] = nil
            giveBack(src, taken)
            return { error = Config.Text.forgeMaterial:format(m.count, itemLabel(m.item)) }
        end
        taken[#taken + 1] = m
    end
    local data = Api.post('forge_start', { site_id = site.id, level = l.key, bench = true, originals = originalsOf(src), license = license(src), character = character(src), player = GetPlayerName(src) })
    running[src] = nil
    if not data or not data.ok then
        giveBack(src, taken)
        return { error = data and data.error or Config.Text.offline }
    end
    cooldown[license(src)] = os.time() + (l.cooldown or 0) * 60
    local job = { session = data.session, site = site, materials = taken, street = type(street) == 'string' and street:sub(1, 80) or '', alarm = math.random(100) <= (l.alert or 0) }
    jobs[src] = job
    -- Der Hinweis kommt mitten in der Arbeit, spätestens am Ende
    if job.alarm then
        SetTimeout(math.random(30, math.max(60, l.duration or 60)) * 1000, function()
            if jobs[src] == job then raiseAlarm(src, job) end
        end)
    end
    return { ok = true, url = data.url, origin = data.origin }
end)

-- Werkbank verlassen, ohne ein Blatt mitzunehmen: misslungen, aufgegeben oder gestört. Unberührtes Material kommt zurück
lib.callback.register('sams:forge:cancel', function(src)
    local job = jobs[src]
    if not job then return {} end
    local r = Api.post('forge_cancel', { session = job.session, license = license(src) }) or {}
    if r.status == 'done' then return { done = true } end
    jobs[src] = nil
    if r.ok and r.status == 'session' and not r.begun then
        giveBack(src, job.materials)
        if job.site then cooldown[license(src)] = nil end
        return { refunded = job.materials ~= nil and #job.materials > 0 }
    end
    raiseAlarm(src, job)
    TriggerEvent('sams:forgeryFailed', src, r.status == 'failed' and 'failed' or 'cancelled')
    return { failed = r.status == 'failed' }
end)

lib.callback.register('sams:forge:collect', function(src)
    local job = jobs[src]
    if not job then return { error = Config.Text.forgeNothing } end
    if not exports.ox_inventory:CanCarryItem(src, Config.DocumentItem, 1) then
        job.ready = true -- bleibt an der Werkstatt liegen
        return { error = Config.Text.noSpace }
    end
    local data = Api.post('forge_result', { session = job.session, license = license(src) })
    if not data or not data.ok then return { error = data and data.error or Config.Text.offline } end
    if not exports.ox_inventory:AddItem(src, Config.DocumentItem, 1, data.metadata) then
        job.ready = true
        return { error = Config.Text.noSpace }
    end
    jobs[src] = nil
    raiseAlarm(src, job)
    TriggerEvent('sams:forgeryCreated', src, data.info)
    return { ok = true, label = data.metadata.label }
end)

AddEventHandler('playerDropped', function()
    running[source] = nil
    jobs[source] = nil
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
--- opts = { types? | type? | level?, quality?, original?, bench? } – mit bench = true stellt er das Blatt an der Werkbank selbst her,
--- dann zählt seine Arbeit statt quality und es gibt Erfahrung. Misslingt sie oder bricht er ab: Ereignis sams:forgeryFailed(src, grund).
exports('OpenForgery', function(src, opts)
    local target = player(src)
    if not target then return { ok = false, error = 'Spieler nicht gefunden' } end
    if running[target] then return { ok = false, error = Config.Text.forgeBusy } end
    opts = type(opts) == 'table' and opts or {}
    local r = SamsCall('forgery_session', { types = opts.types, type = opts.type, level = opts.level, quality = opts.quality,
        originals = (opts.original or opts.bench) and originalsOf(target) or nil, license = license(target), player = GetPlayerName(target),
        bench = opts.bench == true or nil, character = opts.bench and character(target) or nil })
    if not r.ok then return r end
    jobs[target] = { session = r.session }
    TriggerClientEvent('sams:forge:open', target, r.url, r.origin)
    return { ok = true, types = r.types }
end)

--- Fälscher-Erfahrung einer Spielfigur: { ok, skill = { rank = 0–5, name, points, next, made, good, failed, best } }
exports('GetForgerySkill', function(src)
    local target = player(src)
    if not target then return { ok = false, error = 'Spieler nicht gefunden' } end
    return SamsCall('forgery_skill', { license = license(target), character = character(target) })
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
