--[[
    Wolfpack Documents Tablet – Andockstelle für Medic-Skripte (Pug Ambulance Job und andere).
    Einschalten im Websystem: Einstellungen → Spielserver → „Medic-Skript anbinden“. Vorgabe aus.

    Bewusstlosigkeit und Wiederbelebung kommen von selbst an, wenn das Medic-Skript eines dieser offenen Ereignisse nutzt:
    - esx:onPlayerDeath / esx:onPlayerSpawn (sendet es_extended bzw. das Medic-Skript)
    - hospital:server:SetDeathStatus / SetLaststandStatus / RevivePlayer / TreatWounds (qb-ambulancejob und Ersatzskripte, die
      dessen Ereignisse weiterführen – laut Anbieter auch Pug Ambulance Job)

    Alles andere meldet das Medic-Skript über Exports (Server, aus einem Thread; medic und patient sind Spieler-IDs):
        exports.document_tablet:MedicDeath(patient, true|false, medic?)
        exports.document_tablet:MedicTreatment(medic, patient, { title = 'Schussverletzung versorgt', content = '…', type = 'Behandlung' })
        exports.document_tablet:MedicMedication(medic, patient, 'morphine')          -- bucht Bestand/BtM-Buch über den Item-Namen
        exports.document_tablet:MedicVitals(medic, patient, { heart_rate = 92, systolic = 120, diastolic = 80, spo2 = 97, blood_sugar = 100 })
    Der Medic muss am Tablet angemeldet sein.
]]

local OFF = { ok = false, error = 'Medic-Anbindung ist ausgeschaltet.' }

local function enabled()
    return GameConfig ~= nil and GameConfig.medic == true
end

--- Name des Medic-Skripts für Akteneinträge
local function via()
    if Config.MedicName and Config.MedicName ~= '' then return Config.MedicName end
    return GetResourceState('pug-ambulancejob') == 'started' and 'Pug Ambulance Job' or 'Medic-Skript'
end

--- Spielerdaten des Patienten als Anfrage-Felder oder nil
local function patientFields(src)
    local pd = SamsPlayerData and SamsPlayerData(tonumber(src))
    if not pd or pd.citizen_id == '' then return nil end
    return { citizen_id = pd.citizen_id, first_name = pd.first_name, last_name = pd.last_name, dob = pd.dob, sex = pd.sex }
end

--- Medic-Sitzung und Patientendaten prüfen
local function both(medic, patient)
    local s = SamsSession(tonumber(medic))
    if not s then return nil, nil, { ok = false, error = Config.Text.dutyLogin } end
    local fields = patientFields(patient)
    if not fields then return nil, nil, { ok = false, error = Config.Text.akteNoPlayerData } end
    return s, fields
end

local last = {} ---@type table<number, { dead: boolean, at: number }>

local function reportDeath(patient, dead, medic)
    patient = tonumber(patient)
    if not patient or type(dead) ~= 'boolean' then return { ok = false, error = 'patient und dead angeben' } end
    -- nur Änderungen melden; kurz hintereinander nicht noch einmal
    local l = last[patient]
    if (not l and not dead) or (l and (l.dead == dead or (dead and os.time() - l.at < 20))) then return { ok = true, entries = 0 } end
    local fields = patientFields(patient)
    if not fields then return { ok = false, error = Config.Text.akteNoPlayerData } end
    last[patient] = { dead = dead, at = os.time() }
    local s = medic and SamsSession(tonumber(medic)) or SamsNearestMedic(GetEntityCoords(GetPlayerPed(patient)), 30.0)
    fields.dead, fields.via, fields.medic_token = dead, via(), s and s.token or nil
    return Api.post('sky_death', fields) or { ok = false, error = Config.Text.offline }
end

Export('MedicDeath', function(patient, dead, medic)
    if not enabled() then return OFF end
    return reportDeath(patient, dead, medic)
end)

local function reportTreatment(medic, patient, data)
    local s, fields, err = both(medic, patient)
    if not s then return err end
    data = type(data) == 'table' and data or { title = data }
    fields.faction, fields.create = s.user.faction_id, true
    fields.title, fields.content, fields.type = data.title or 'Behandlung', data.content or '', data.type or 'Behandlung'
    return SamsCall('entry_create', fields, tonumber(medic))
end

Export('MedicTreatment', function(medic, patient, data)
    if not enabled() then return OFF end
    return reportTreatment(medic, patient, data)
end)

Export('MedicMedication', function(medic, patient, itemName)
    if not enabled() then return OFF end
    if type(itemName) ~= 'string' then return { ok = false, error = 'Item fehlt' } end
    local s, fields, err = both(medic, patient)
    if not s then return err end
    fields.token, fields.item, fields.via = s.token, itemName, via()
    local r = Api.post('sky_medication', fields) or { ok = false, error = Config.Text.offline }
    if r.ok then TriggerClientEvent('ox_lib:notify', tonumber(medic), { title = 'DocumentTablet', description = r.text, type = 'inform' }) end
    return r
end)

Export('MedicVitals', function(medic, patient, vitals)
    if not enabled() then return OFF end
    local s, fields, err = both(medic, patient)
    if not s then return err end
    fields.token, fields.vitals = s.token, type(vitals) == 'table' and vitals or {}
    return Api.post('record_vitals', fields) or { ok = false, error = Config.Text.offline }
end)

-- ------------------------------------------------- Offene Ereignisse --
-- Sie kommen vom Client des betroffenen Spielers und können daher nur dessen eigene Akte berühren.

local function auto(src, dead)
    if not enabled() or Config.MedicAutoDeath == false or not src or src <= 0 then return end
    if GameConfig.sky and GetResourceState('sky_ambulancejob') == 'started' then return end -- meldet sky.lua selbst
    CreateThread(function() reportDeath(src, dead) end)
end

RegisterNetEvent('esx:onPlayerDeath', function() auto(source, true) end)
RegisterNetEvent('esx:onPlayerSpawn', function() auto(source, false) end)

local down = {} ---@type table<number, { dead: boolean, laststand: boolean }>

local function qb(key)
    return function(state)
        local src = source
        if type(state) ~= 'boolean' then return end
        local d = down[src] or { dead = false, laststand = false }
        d[key] = state
        down[src] = d
        -- Beim Wiederbeleben kommen beide Meldungen direkt nacheinander: kurz warten, dann den Stand melden
        SetTimeout(1000, function()
            if down[src] then auto(src, down[src].dead or down[src].laststand) end
        end)
    end
end
RegisterNetEvent('hospital:server:SetDeathStatus', qb('dead'))
RegisterNetEvent('hospital:server:SetLaststandStatus', qb('laststand'))

--- Ereignisse, die ein Medic für einen Patienten auslöst: nur im Dienst und direkt daneben
local function byMedic(fn)
    return function(patient)
        local medic = source
        patient = tonumber(patient)
        if not enabled() or Config.MedicAutoDeath == false or not patient or patient == medic or not GetPlayerName(patient) then return end
        if #(GetEntityCoords(GetPlayerPed(medic)) - GetEntityCoords(GetPlayerPed(patient))) > 10.0 then return end
        CreateThread(function()
            local s = SamsSession(medic)
            if s and s.user and s.user.faction_kind == 'medical' then fn(medic, patient) end
        end)
    end
end
RegisterNetEvent('hospital:server:RevivePlayer', byMedic(function(medic, patient) reportDeath(patient, false, medic) end))
RegisterNetEvent('hospital:server:TreatWounds', byMedic(function(medic, patient)
    reportTreatment(medic, patient, { title = 'Wundversorgung (' .. via() .. ')', content = 'Wunden im Spiel versorgt.' })
end))

AddEventHandler('playerDropped', function()
    last[source], down[source] = nil, nil
end)
