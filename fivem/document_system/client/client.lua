--[[
    Weg der Tablet-Seiten zum Spielserver: Seite (web/bridge.js) → NUI-Rückruf „http“ → Server-Ereignis → server/host.js
    und zurück. Es gibt keine Verbindung zu einer Webseite.
]]

local UPLOAD_BPS = 100000 -- FiveM trennt Spieler, die mehr als 150 Pakete (je 2 KB) pro Sekunde schicken
local pending, seq, uploading = {}, 0, false

local function done(id, res)
    local cb = pending[id]
    if cb then
        pending[id] = nil
        cb(res)
    end
end

RegisterNUICallback('http', function(req, cb)
    if type(req) ~= 'table' then return cb({ status = 0 }) end
    seq = seq + 1
    local id = seq
    local size = type(req.b) == 'string' and #req.b or 0
    pending[id] = cb
    if size <= 24000 then
        TriggerServerEvent('document_system:req', id, req)
    else
        CreateThread(function()
            while uploading do Wait(50) end -- Uploads nacheinander, sonst addieren sich die Pakete
            uploading = true
            TriggerLatentServerEvent('document_system:req', UPLOAD_BPS, id, req)
            Wait(math.ceil(size / UPLOAD_BPS * 1000))
            uploading = false
        end)
    end
    SetTimeout(60000 + math.ceil(size / UPLOAD_BPS * 1000), function() done(id, { status = 0 }) end)
end)

RegisterNetEvent('document_system:res', done)
