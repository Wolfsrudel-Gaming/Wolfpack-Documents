--[[
    Wolfpack Documents Tablet – Anbindung Pug Development (Polizei-Paket), nur über dessen dokumentierte Schnittstellen.
    Einschalten im Websystem: Einstellungen → Spielserver → „Pug Development“. Vorgabe aus; fehlt eine Pug-Resource, passiert nichts.

    - pug-prison: Server-Ereignisse Jailed/Released/Escaped → Haftbuch, Akte, Fahndung bei Ausbruch
    - pug-mdt:    Fälscher-Alarm als Einsatz (AddDispatchCall), Dienst übernehmen (GetUnitStatus), Bewährung und Punkte bei /akte
    - pug-doj:    offener Haftbefehl bei /akte (HasActiveWarrant)
    Das Medic-Skript von Pug läuft über server/medic.lua.
]]

local function on(key)
    local p = GameConfig and GameConfig.pug
    return type(p) == 'table' and p.enabled == true and p[key] == true
end

local warned = {}

--- Export einer Pug-Resource aufrufen, ohne dass ein Fehler dort unsere Resource stoppt. Gibt Erfolg und Ergebnis.
local function try(resource, name, ...)
    if GetResourceState(resource) ~= 'started' then return false end
    local args = table.pack(...)
    local ok, res = pcall(function() return exports[resource][name](nil, table.unpack(args, 1, args.n)) end)
    if not ok and not warned[resource .. name] then
        warned[resource .. name] = true
        print(('^3[document_tablet] %s:%s nicht nutzbar: %s^0'):format(resource, name, tostring(res)))
    end
    return ok, res
end

--- Jobs aller Polizeibehörden (Einstellungen → Spielserver je Fraktion)
local function policeJobs()
    local jobs, seen = {}, {}
    for _, f in ipairs(GameConfig and GameConfig.factions or {}) do
        for _, j in ipairs(f.kind == 'police' and f.jobs or {}) do
            if not seen[j] then seen[j] = true; jobs[#jobs + 1] = j end
        end
    end
    return #jobs > 0 and jobs or { 'police' }
end

-- ------------------------------------------- Fälscher-Alarm → Einsatz --

AddEventHandler('sams:forgeryAlert', function(_, coords, street)
    if not on('dispatch') or not coords then return end
    local c = Config.PugDispatch or {}
    -- Die Werkstatt bleibt geheim: Der Einsatz liegt nur ungefähr in der Nähe
    local r, a = c.radius or 120, math.random() * 2 * math.pi
    local near = vector3(coords.x + math.cos(a) * r * math.random(), coords.y + math.sin(a) * r * math.random(), coords.z)
    try('pug-mdt', 'AddDispatchCall', {
        title = c.title or 'Anonymer Hinweis', code = c.code or '10-66', coords = near, jobs = policeJobs(), priority = c.priority or 2,
        message = (c.message or 'Verdächtige Druckaktivität') .. (street and street ~= '' and (' – ' .. street) or ''),
    })
end)

-- Systemeinbruch: level 1 = Angriff bemerkt (ungefähr), 2 = Anschluss ermittelt (genau)
AddEventHandler('sams:hackAlert', function(_, coords, street, level)
    if not on('dispatch') or not coords then return end
    local c = Config.PugDispatchHack or {}
    local r, a = level == 2 and 0 or (c.radius or 250), math.random() * 2 * math.pi
    local near = vector3(coords.x + math.cos(a) * r * math.random(), coords.y + math.sin(a) * r * math.random(), coords.z)
    try('pug-mdt', 'AddDispatchCall', {
        title = c.title or 'Cyber-Angriff', code = c.code or '10-90', coords = near, jobs = policeJobs(), priority = c.priority or 1,
        message = (level == 2 and (c.traced or 'Anschluss des Angreifers ermittelt') or (c.message or 'Angriff auf das Behördennetz')) .. (street and street ~= '' and (' – ' .. street) or ''),
    })
end)

-- ---------------------------------------------------------------- Haft --

--- Zahl oder Textliste aus dem Haft-Datensatz (Aufbau nicht dokumentiert, daher nur nutzen, was eindeutig ist)
local function recordInfo(record)
    if type(record) ~= 'table' then return nil, nil end
    local charges = {}
    for _, c in ipairs(type(record.charges) == 'table' and record.charges or {}) do
        local label = type(c) == 'table' and (c.title or c.label or c.name) or c
        if type(label) == 'string' then charges[#charges + 1] = label end
    end
    return tonumber(record.months), #charges > 0 and charges or nil
end

local function prison(event, src, citizenId, months, charges, reason)
    if not on('prison') then return end
    local pd = tonumber(src) and SamsPlayerData and SamsPlayerData(tonumber(src)) or {}
    Api.post('pug_prison', { event = event, citizen_id = pd.citizen_id or tostring(citizenId or ''), first_name = pd.first_name, last_name = pd.last_name, dob = pd.dob, sex = pd.sex,
        months = months, charges = charges, reason = type(reason) == 'string' and reason or nil })
end

AddEventHandler('Pug:Prison:Server:Jailed', function(src, citizenId, record)
    local months, charges = recordInfo(record)
    CreateThread(function() prison('jailed', src, citizenId, months, charges) end)
end)
AddEventHandler('Pug:Prison:Server:Released', function(src, citizenId, reason)
    CreateThread(function() prison('released', src, citizenId, nil, nil, reason) end)
end)
AddEventHandler('Pug:Prison:Server:Escaped', function(src, citizenId)
    CreateThread(function() prison('escaped', src, citizenId) end)
end)

-- --------------------------------------------------------------- /akte --

--- Zusatzzeilen für Polizei und Justiz: { { label, value, icon }, … }
function SamsPugInfo(target, citizenId, user)
    if not on('info') or not user or (user.faction_kind ~= 'police' and user.faction_kind ~= 'justice') then return nil end
    local lines = {}
    local function add(label, value, icon) lines[#lines + 1] = { label = label, value = value, icon = icon } end
    local ok, res = try('pug-doj', 'HasActiveWarrant', citizenId)
    if ok and res == true then add('Pug DOJ', 'Offener Haft- oder Durchsuchungsbefehl', 'gavel') end
    ok, res = try('pug-prison', 'IsInJail', target)
    if ok and res == true then add('Pug Prison', 'Sitzt gerade in Haft', 'lock') end
    ok, res = try('pug-mdt', 'IsOnProbation', citizenId)
    if ok and res == true then add('Pug MDT', 'Steht unter Bewährung', 'user-clock') end
    ok, res = try('pug-mdt', 'GetLicensePoints', citizenId)
    if ok and tonumber(res) and tonumber(res) > 0 then add('Pug MDT', ('%d Punkte im Führerschein'):format(tonumber(res)), 'car') end
    return #lines > 0 and lines or nil
end

-- -------------------------------------------------------------- Dienst --
-- Nur Änderungen übernehmen: Wer im Websystem selbst stempelt, wird nicht überschrieben.

local lastDuty = {} ---@type table<number, boolean>

CreateThread(function()
    while true do
        Wait(15000)
        if on('duty') and GetResourceState('pug-mdt') == 'started' then
            for _, id in ipairs(GetPlayers()) do
                local src = tonumber(id)
                local ok, unit = try('pug-mdt', 'GetUnitStatus', src)
                local duty = ok and type(unit) == 'table' and unit.onDuty
                if type(duty) == 'boolean' and lastDuty[src] ~= duty then
                    if lastDuty[src] == nil and not duty then
                        lastDuty[src] = false
                    elseif SamsSession(src) then
                        local r = SamsSetDuty(src, duty)
                        if r and r.ok then lastDuty[src] = duty end
                    end
                end
            end
        end
    end
end)

AddEventHandler('playerDropped', function() lastDuty[source] = nil end)
