--[[
    Verbindung zum Websystem (Wolfpack Documents) (api.php).
    Adresse und Schlüssel kommen aus der server.cfg (set sams_url / set sams_api_key).
    Ohne Webseite: set sams_url "local" – dann antwortet die Resource document_system in diesem Server.
]]

Api = {}

local baseUrl = (GetConvar('sams_url', ''):gsub('/+$', ''))
local apiKey = GetConvar('sams_api_key', '')
local LOCAL_RESOURCE = 'document_system'
local isLocal = baseUrl:lower() == 'local' or baseUrl:lower() == 'lokal'

local function urlencode(s)
    return (tostring(s):gsub('[^%w%-_%.~]', function(c) return string.format('%%%02X', string.byte(c)) end))
end

function Api.configured()
    return isLocal or (baseUrl ~= '' and apiKey ~= '')
end

--- Betrieb ohne Webseite?
function Api.isLocal()
    return isLocal
end

--- Öffentliche Seite im Betrieb ohne Webseite ('portal', 'verify'): { url, origin } oder nil
function Api.localPage(name)
    if not isLocal or GetResourceState(LOCAL_RESOURCE) ~= 'started' then return nil end
    local ok, page = pcall(function() return exports[LOCAL_RESOURCE]:page(name) end)
    return ok and page or nil
end

--- Anfrage absenden; done(status, text) wird genau einmal aufgerufen.
local function send(method, action, query, body, done)
    if not isLocal then
        return PerformHttpRequest(('%s/api.php?action=%s%s'):format(baseUrl, action, query ~= '' and '&' .. query or ''), done, method, body, {
            ['Content-Type'] = 'application/json',
            ['Accept'] = 'application/json',
            ['X-API-Key'] = apiKey,
        })
    end
    if GetResourceState(LOCAL_RESOURCE) ~= 'started' then return done(0, '') end
    local ok, err = pcall(function() exports[LOCAL_RESOURCE]:api(method, action, query, body, done) end)
    if not ok then
        print(('^3[document_tablet] %s: %s^0'):format(LOCAL_RESOURCE, tostring(err)))
        done(0, '')
    end
end

--- Anfrage an die API. Blockiert die aufrufende Coroutine bis zur Antwort.
---@return table|nil data, integer status
local function request(method, action, payload)
    if not Api.configured() then
        return nil, 0
    end
    local query, body = {}, ''
    if method == 'GET' and payload then
        for k, v in pairs(payload) do
            query[#query + 1] = urlencode(k) .. '=' .. urlencode(v)
        end
    elseif payload then
        body = json.encode(payload)
    end

    local p = promise.new()
    send(method, action, table.concat(query, '&'), body, function(status, resBody)
        local ok, data = pcall(json.decode, resBody or '')
        p:resolve({ status = status, data = ok and type(data) == 'table' and data or nil })
    end)
    local res = Citizen.Await(p)
    if res.status == 0 then
        print(('^3[document_tablet] %s nicht erreichbar (%s)^0'):format(isLocal and 'Resource document_system' or 'Websystem', action))
    elseif res.status == 401 and action ~= 'tablet_session' and action ~= 'tablet_launch' then
        print('^1[document_tablet] API-Schlüssel abgelehnt – sams_api_key in der server.cfg prüfen.^0')
    elseif res.status >= 400 and res.status ~= 401 and not res.data then
        -- FXServer verwirft bei Fehlercodes den Antworttext; die Web-API muss fachliche Fehler mit HTTP 200 melden
        print(('^3[document_tablet] %s: HTTP %s ohne lesbare Antwort (Wartung, Serverfehler oder API gibt Fehlercode statt 200 zurück)^0'):format(action, tostring(res.status)))
    end
    return res.data, res.status
end

function Api.get(action, params)
    return request('GET', action, params)
end

function Api.post(action, payload)
    return request('POST', action, payload)
end

CreateThread(function()
    if not Api.configured() then
        print('^1[document_tablet] Bitte in der server.cfg setzen: set sams_url "https://…" und set sams_api_key "…"^0')
        print('^1[document_tablet] Ohne Webseite: Resource document_system starten und set sams_url "local"^0')
    elseif isLocal and GetResourceState(LOCAL_RESOURCE) ~= 'started' then
        print('^1[document_tablet] sams_url steht auf "local", aber die Resource document_system läuft nicht. In der server.cfg vor document_tablet: ensure document_system^0')
    end
end)
