--[[
    Wolfpack Documents Tablet – Systemeinbruch am Hacking-PC (optional, im Websystem unter Administration → Systemeinbrüche einzuschalten).
    Hier geprüft: Rechner in Reichweite, Gegenstände, wer am Rechner bleibt. Alles andere (Dienstausweis, Abklingzeit, Aufgaben,
    Rückverfolgung, was im System möglich ist) entscheidet das Websystem; der Client bekommt nur die Adresse des Terminals.
]]

local sessions = {} ---@type table<number, { session: string, license: string, coords: vector3, street: string, alarm: number }>
local starting = {} ---@type table<number, boolean>

local function text(key, default)
    return Config.Text[key] or default
end

local function license(src)
    return GetPlayerIdentifierByType(src, 'license') or ('player:' .. src)
end

local function cfg()
    return GameConfig and GameConfig.hack or { enabled = false }
end

local function player(src)
    src = tonumber(src)
    return src and GetPlayerName(src) and src or nil
end

local function itemLabel(name)
    local ok, items = pcall(function() return exports.ox_inventory:Items(name) end)
    return ok and type(items) == 'table' and items.label or name
end

--- Ansichts-Schlüssel aller Dokument-Items (welcher davon ein gültiger Dienstausweis ist, prüft das Websystem).
local function documentsOf(src)
    local out = {}
    for _, slot in pairs(exports.ox_inventory:Search(src, 'slots', Config.DocumentItem) or {}) do
        if slot.metadata and slot.metadata.sams_token then out[#out + 1] = slot.metadata.sams_token end
    end
    return out
end

-- Hacking-PCs an die Spieler (nur Position und Prop)
CreateThread(function()
    local last = nil
    while true do
        local c = cfg()
        local state = { enabled = c.enabled == true, sites = c.enabled and c.sites or {} }
        local encoded = json.encode(state)
        if encoded ~= last then
            last = encoded
            GlobalState.samsHack = state
        end
        Wait(30000)
    end
end)

local function alarm(src, s, data)
    if (data.alarm or 0) > s.alarm then
        s.alarm = data.alarm
        TriggerEvent('sams:hackAlert', src, s.coords, s.street, data.alarm) -- 1 = Angriff bemerkt, 2 = Anschluss ermittelt
    end
end

--- Einbruch vorbei: Ausdrucke ins Inventar, andere Resourcen benachrichtigen (genau einmal je Sitzung)
local function finish(src, s, data)
    if sessions[src] ~= s then return end
    sessions[src] = nil
    alarm(src, s, data)
    for _, meta in ipairs(data.prints or {}) do
        if player(src) and exports.ox_inventory:AddItem(src, Config.DocumentItem, 1, meta) then
            TriggerClientEvent('ox_lib:notify', src, { description = text('hackPrint', 'Der Drucker wirft %s aus.'):format(meta.label or ''), type = 'success' })
        end
    end
    data.prints = nil
    TriggerEvent('sams:hackDone', src, data)
end

--- Verbindung trennen (Rechner verlassen, weggelaufen, bewusstlos, Spieler weg)
local function disconnect(src)
    local s = sessions[src]
    if not s or s.closing then return end
    s.closing = true
    local data = Api.post('hack_close', { session = s.session, license = s.license })
    if data and data.ok then finish(src, s, data) else sessions[src] = nil end
end

local function watch(src, s)
    sessions[src] = s
    CreateThread(function()
        while sessions[src] == s do
            Wait(5000)
            if sessions[src] ~= s or s.closing then return end
            local ped = GetPlayerPed(src)
            if #(GetEntityCoords(ped) - s.coords) > 4.0 or GetEntityHealth(ped) <= 0 then
                TriggerClientEvent('sams:hack:close', src)
                disconnect(src)
                return
            end
            local data = Api.post('hack_status', { session = s.session, license = s.license })
            if data and data.ok then
                if data.open then alarm(src, s, data) else finish(src, s, data) end
            elseif data then
                sessions[src] = nil -- Sitzung gibt es nicht mehr
            end
        end
    end)
end

lib.callback.register('sams:hack:start', function(src, siteId, street)
    local c, site = cfg(), nil
    for _, s in ipairs(c.enabled and c.sites or {}) do
        if s.id == tonumber(siteId) then site = s end
    end
    local coords = GetEntityCoords(GetPlayerPed(src))
    if not site or #(coords - vector3(site.x, site.y, site.z)) > 3.0 then return { error = text('hackNothing', 'Hier gibt es gerade keine Verbindung.') } end
    if sessions[src] or starting[src] then return { error = text('hackBusy', 'Du bist schon beschäftigt.') } end
    for _, m in ipairs(c.items or {}) do
        if (exports.ox_inventory:Search(src, 'count', m.item) or 0) < m.count then
            return { error = text('hackItems', 'Dir fehlt: %dx %s.'):format(m.count, itemLabel(m.item)) }
        end
    end
    starting[src] = true
    street = type(street) == 'string' and street:sub(1, 80) or ''
    local s = { license = license(src), coords = coords, street = street, alarm = 0 }
    local data = Api.post('hack_start', { site_id = site.id, originals = documentsOf(src), license = s.license, player = GetPlayerName(src), street = street })
    starting[src] = nil
    if not data or not data.ok then return { error = data and data.error or Config.Text.offline } end
    s.session = data.session
    -- Erst jetzt verbrauchen: Ein abgelehnter Versuch kostet nichts
    for _, m in ipairs(c.items or {}) do
        if not exports.ox_inventory:RemoveItem(src, m.item, m.count) then
            Api.post('hack_close', { session = s.session, license = s.license })
            return { error = text('hackItems', 'Dir fehlt: %dx %s.'):format(m.count, itemLabel(m.item)) }
        end
    end
    watch(src, s)
    return { ok = true, url = data.url, origin = data.origin }
end)

RegisterNetEvent('sams:hack:leave', function()
    disconnect(source)
end)

AddEventHandler('playerDropped', function()
    local src = source
    starting[src] = nil
    CreateThread(function() disconnect(src) end)
end)

-- ------------------------------------ Andockstelle für fremde Crime-Skripte --
--
-- Dein Skript bringt Ort, Gegenstände und auf Wunsch das Minispiel selbst mit. Im Websystem gelten weiter: Hauptschalter, gesperrte
-- Behörden und Dokumentarten, anlegen/löschen erlaubt. Jeder Aufruf steht im internen Protokoll. Alle Exports aus einem Thread aufrufen.

--- Angreifbare Behörden, Dokumentarten und Eintragsarten; mit type auch die Felder dieses Dokuments.
exports('GetHackOptions', function(filter)
    return SamsCall('hack_options', type(filter) == 'table' and filter or { type = filter })
end)

--- Terminal bei einem Spieler öffnen (vier Stufen, danach Zugriff). opts = { faction?, level?, street?, traces?, check? }
--- check = true prüft zusätzlich Abklingzeit, Polizeistärke und echten Dienstausweis wie am Hacking-PC.
exports('OpenHack', function(src, opts)
    local target = player(src)
    if not target then return { ok = false, error = 'Spieler nicht gefunden' } end
    if sessions[target] or starting[target] then return { ok = false, error = text('hackBusy', 'Du bist schon beschäftigt.') } end
    opts = type(opts) == 'table' and opts or {}
    local s = { license = license(target), coords = GetEntityCoords(GetPlayerPed(target)), street = type(opts.street) == 'string' and opts.street:sub(1, 80) or '', alarm = 0 }
    starting[target] = true
    local r = SamsCall('hack_session', { faction = opts.faction, level = opts.level, street = s.street, traces = opts.traces, check = opts.check, originals = opts.check and documentsOf(target) or nil,
        license = s.license, player = GetPlayerName(target) })
    starting[target] = nil
    if not r.ok then return r end
    s.session = r.session
    watch(target, s)
    TriggerClientEvent('sams:hack:open', target, r.url, r.origin)
    return { ok = true, id = r.id }
end)

--- Aufruf mit den Daten des Spielers ergänzen (license/player fürs interne Protokoll)
local function inject(call, src, data)
    if type(data) ~= 'table' then return { ok = false, error = 'data fehlt' } end
    local target = player(src)
    if src and not target then return { ok = false, error = 'Spieler nicht gefunden' } end
    local p = {}
    for k, v in pairs(data) do p[k] = v end
    p.give = nil
    if target then p.license, p.player = license(target), GetPlayerName(target) end
    return SamsCall(call, p), target
end

--- Echtes Dokument im System hinterlegen (gültige Nummer, gültiger Prüfcode). data = { type, faction?, person?, holder?, issuer?, fields?, date?, traces?, give? }
--- src: der Hacker (darf nil sein); ohne give = false bekommt er den Ausdruck.
exports('InjectDocument', function(src, data)
    local target = player(src)
    local give = target ~= nil and type(data) == 'table' and data.give ~= false
    if give and not exports.ox_inventory:CanCarryItem(target, Config.DocumentItem, 1) then return { ok = false, error = Config.Text.noSpace } end
    local r = inject('hack_document', src, data)
    if r.ok and give then r.given = exports.ox_inventory:AddItem(target, Config.DocumentItem, 1, r.metadata) and true or false end
    return r
end)

--- Eintrag in eine Akte schreiben. data = { faction, person, title, content, entry_type?, issuer?, date?, traces? }
exports('InjectRecordEntry', function(src, data)
    return (inject('hack_entry', src, data))
end)

--- Dokument löschen: { number } oder { verify_code }
exports('DeleteDocument', function(src, data)
    return (inject('hack_delete', src, data))
end)

--- Akteneintrag löschen: Nummer aus InjectRecordEntry (entry_id)
exports('DeleteRecordEntry', function(src, entryId)
    return (inject('hack_delete', src, { entry_id = entryId }))
end)

--- Einsatz auslösen wie bei einem entdeckten Angriff (Pug MDT, falls angebunden; Ereignis sams:hackAlert). where: Spieler-ID oder vector3
exports('HackAlert', function(where, street, traced)
    local target = player(where)
    local coords = target and GetEntityCoords(GetPlayerPed(target)) or (type(where) == 'vector3' and where or nil)
    TriggerEvent('sams:hackAlert', target, coords, type(street) == 'string' and street:sub(1, 80) or '', traced and 2 or 1)
end)
