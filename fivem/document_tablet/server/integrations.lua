--[[
    Wolfpack Documents Tablet – Andock-Schnittstelle für eigene Resourcen auf diesem Server.
    Andere Skripte brauchen keinen eigenen Schlüssel: document_tablet spricht mit seinem Server-Schlüssel mit dem Websystem.
    Alle Exports nur serverseitig und aus einem Thread (CreateThread) aufrufen – sie warten auf die Antwort.

        local res = exports.document_tablet:Call('person', { citizen_id = 'ABC123' })
        if res and res.ok then print(res.wanted, res.license_driver) end

    Ereignisse aus dem Websystem (Dokument ausgestellt, Dienstbeginn, Fahndung …) kommen als Server-Events:

        AddEventHandler('sams:event', function(name, data, id) … end)          -- alle
        AddEventHandler('sams:event:document.issued', function(data, id) … end) -- eines

    Ausführlich mit allen Aufrufen und Feldern: docs/API.md im Websystem.
]]

local relayLast = nil ---@type integer|nil

--- Allgemeiner Aufruf. src (optional): Spieler, dessen Tablet-Anmeldung als Urheber eingetragen wird.
---@return table|nil
local function call(name, params, src)
    if type(name) ~= 'string' or name == '' then return { ok = false, error = 'Aufruf fehlt' } end
    local body = { call = name, params = type(params) == 'table' and params or {} }
    if src then
        local s = SamsSession(tonumber(src))
        if not s then return { ok = false, error = 'Spieler ist nicht am Tablet angemeldet.' } end
        body.token = s.token
    end
    local data = Api.post('ext', body)
    return data or { ok = false, error = 'Websystem nicht erreichbar' }
end
SamsCall = call

Export('Call', call)

--- Angemeldetes SAMS-Konto eines Spielers: { id, name, rank, badge, faction, faction_id, faction_kind, on_duty, … } oder nil.
Export('GetUser', function(src)
    local s = SamsSession(tonumber(src))
    return s and s.user or nil
end)

--- Wer ist im Dienst? faction: ID, Code oder Kürzel (nil = alle Fraktionen).
Export('GetOnDuty', function(faction)
    return call('duty', { faction = faction })
end)

--- Echtheitsprüfung über den Prüfcode unten auf dem Dokument.
Export('VerifyDocument', function(code)
    return call('verify', { code = code })
end)

--- Dokument-Item in einem Inventarplatz: Metadaten und Stand im Websystem (Ansichts-URL, storniert, Unterschriften).
Export('GetDocument', function(src, slot)
    local item = exports.ox_inventory:GetSlot(tonumber(src), tonumber(slot))
    if not item or item.name ~= Config.DocumentItem or type(item.metadata) ~= 'table' or not item.metadata.sams_token then
        return { ok = false, error = 'Kein Dokument in diesem Platz.' }
    end
    local data = Api.post('document_item', { token = item.metadata.sams_token, variant = item.metadata.sams_variant or '' }) or { ok = false, error = 'Websystem nicht erreichbar' }
    data.metadata = item.metadata
    return data
end)

--- Personen- und Fahndungsabfrage (Kurzformen).
Export('PersonCheck', function(citizenId) return call('person', { citizen_id = citizenId }) end)
Export('WantedCheck', function(query)
    query = type(query) == 'table' and query or { plate = query }
    return call('wanted', { plate = query.plate, citizen_id = query.citizen_id })
end)

--- Akteneintrag: { faction, citizen_id, title, content, type?, create?, first_name?, last_name?, dob?, sex? }; src = Urheber (optional).
Export('AddRecordEntry', function(data, src) return call('entry_create', data, src) end)

--- Benachrichtigung an die Mitglieder einer Fraktion: opts = { body?, permission?, on_duty?, link? }.
Export('SendAlert', function(faction, title, body, opts)
    local p = type(opts) == 'table' and opts or {}
    p.faction, p.title, p.body = faction, title, body or p.body
    return call('alert', p)
end)

--- Behördenanfrage: { from, to, subject, body, citizen_id?, person?, reference?, urgent? }; src = Urheber (optional).
Export('CreateRequest', function(data, src) return call('request_create', data, src) end)

--- Fahndung: { faction, kind = 'person'|'vehicle', citizen_id?, name?, plate?, vehicle?, reason, danger 0–3, expires? }.
Export('CreateWanted', function(data, src) return call('wanted_create', data, src) end)
Export('CloseWanted', function(id, note, src) return call('wanted_close', { id = id, note = note }, src) end)

--- Dienst für ein Konto stempeln: who = { user_id | username | discord_id } oder Spieler-ID (dann eigenes Konto).
Export('SetDuty', function(who, on)
    if type(who) == 'table' then
        local p = { on = on == true }
        for k, v in pairs(who) do p[k] = v end
        return call('duty_set', p)
    end
    return call('duty_set', { on = on == true }, who)
end)

--- Gesetzbuch: code (ID oder Name, nil = das dieses Servers), q = Suchtext.
Export('GetLaws', function(code, q) return call('laws', { code = code, q = q }) end)

-- ------------------------------------------------------ alle Bereiche --

--- Kurzformen für alle Bereiche: exports.document_tablet:<Name>(data, src). data = Angaben aus docs/API.md, src (optional) = handelnder Spieler.
--- Nur eine Spieler-ID geht auch: exports.document_tablet:ClockIn(source) stempelt diesen Spieler ein.
--- Dieselbe Liste steht im Websystem (app/dock_calls.php, DOCK_EXPORTS).
local SHORT = {
    -- Dienst: ein- und ausstempeln
    ClockIn = 'clock_in', ClockOut = 'clock_out', GetDutyTimes = 'duty_times', AddDutyTime = 'duty_add',
    -- Personal verwalten
    GetOrganisation = 'organisation', GetStaff = 'users', GetAccount = 'user', CreateUser = 'user_create', UpdateUser = 'user_update', SetRank = 'user_rank', LockUser = 'user_lock', UnlockUser = 'user_unlock', AddPersonnelEntry = 'personnel_add',
    -- Dienstplan
    GetRoster = 'roster', SaveShift = 'shift_save', AssignShift = 'shift_assign', DeleteShift = 'shift_delete',
    -- Akten schreiben
    FindRecords = 'records', GetRecord = 'record', SaveRecord = 'record_save', UpdateRecordEntry = 'entry_update', RemoveRecordEntry = 'entry_delete', GetCases = 'cases', CreateCase = 'case_create', UpdateCase = 'case_update',
    -- Dokumente ausstellen, prüfen, drucken
    GetDocumentOptions = 'document_options', IssueDocument = 'document_create', RevokeDocument = 'document_revoke', GetPrinters = 'printers', PrintDocument = 'document_print',
    -- Rechnungen und Bußgelder
    GetInvoices = 'invoices', CreateInvoice = 'invoice_create', SetInvoiceStatus = 'invoice_status',
    -- Fahrzeuge anmelden
    GetVehicles = 'vehicles', RegisterVehicle = 'vehicle_save', SetVehicleStatus = 'vehicle_status',
    -- Flugzeuge und Flüge anmelden
    GetAircraft = 'aircraft', RegisterAircraft = 'aircraft_save', SetAircraftStatus = 'aircraft_status', AircraftMaintenance = 'aircraft_maintenance', GetFlights = 'flights', FileFlight = 'flight_plan', StartFlight = 'flight_start', EndFlight = 'flight_end', CancelFlight = 'flight_cancel', LogFlight = 'flight_log', GetFlightBook = 'flight_book',
    -- Personen, Fahndung, Haft, Asservaten
    GetCustody = 'custody', CustodyIntake = 'custody_intake', UpdateCustody = 'custody_update', ReleaseCustody = 'custody_release', GetEvidence = 'evidence', AddEvidence = 'evidence_create', MoveEvidence = 'evidence_move',
    -- Lizenzen und Führerscheine
    GetLicenses = 'licenses', IssueLicense = 'license_issue', SetLicenseStatus = 'license_status',
    -- Gericht und Gesetze
    GetHearings = 'hearings', SaveHearing = 'hearing_save', SetHearingStatus = 'hearing_status', AddDeadline = 'deadline_create',
    -- Behördenanfragen
    GetRequests = 'requests', AnswerRequest = 'request_answer',
    -- Bürgerportal
    GetAppointments = 'appointments', AnswerAppointment = 'appointment_answer', GetApplications = 'applications', AnswerApplication = 'application_answer',
    -- Geräte, Atemschutz, Tauglichkeit
    GetEquipment = 'equipment', SaveEquipment = 'equipment_save', CheckEquipment = 'equipment_check', IsBreathingReady = 'breathing', LogBreathing = 'breathing_log', AddFitness = 'fitness_add',
    -- Medikamentenbestand
    GetStock = 'stock', MoveStock = 'stock_move', SaveArticle = 'stock_article',
    -- Einsätze und Objekte
    GetIncidents = 'incidents', SaveIncident = 'incident_save', CreateJointReport = 'joint_create', GetObjects = 'objects', SaveObject = 'object_save',
    -- Meldungen, Aushänge, Nachrichten
    GetAnnouncements = 'announcements', CreateAnnouncement = 'announcement_create', SendMessage = 'message_send',
}
for name, action in pairs(SHORT) do
    Export(name, function(data, src)
        if type(data) == 'number' then data, src = {}, data end
        return call(action, data, src)
    end)
end

-- --------------------------------------------------------- Ereignisse --

local function relay()
    if relayLast == nil then
        local data = call('events', { since = -1 })
        if data and data.ok then relayLast = tonumber(data.last_id) or 0 end
        return
    end
    local data = call('events', { since = relayLast, limit = 200 })
    if not data or not data.ok then return end
    for _, ev in ipairs(data.events or {}) do
        TriggerEvent('sams:event', ev.event, ev.data, ev.id)
        TriggerEvent('sams:event:' .. ev.event, ev.data, ev.id)
    end
    relayLast = tonumber(data.last_id) or relayLast
end

CreateThread(function()
    if not Config.EventRelay then return end
    Wait(10000)
    while true do
        if Api.configured() then pcall(relay) end
        Wait(math.max(3, tonumber(Config.EventRelayInterval) or 10) * 1000)
    end
end)
