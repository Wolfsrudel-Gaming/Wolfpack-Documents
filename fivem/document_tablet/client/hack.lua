--[[ Wolfpack Documents Tablet – Hacking-PC: Terminal zum Behördennetz an geheimen Orten (ohne Kartenmarkierung). ]]

local busy = false

local function text(key, default)
    return Config.Text[key] or default
end

local function closeHack()
    if not busy then return end
    busy = false
    SetNuiFocus(false, false)
    SendNUIMessage({ action = 'closeForge' })
end

local function openHack(url, origin)
    busy = true
    SetNuiFocus(true, true)
    SendNUIMessage({ action = 'openForge', url = url, origin = origin, cancel = 'hackCancel' })
end

local function startHack(site)
    if busy then return end
    busy = true
    CreateThread(function()
        local ok = lib.progressBar({ duration = 6000, label = text('hackConnect', 'Verbindung wird aufgebaut …'), canCancel = true, useWhileDead = false, disable = { move = true, car = true, combat = true }, anim = Config.Anim.forge })
        if not ok then busy = false return end
        local c = GetEntityCoords(PlayerPedId())
        local r = lib.callback.await('sams:hack:start', false, site.id, GetStreetNameFromHashKey(GetStreetNameAtCoord(c.x, c.y, c.z)))
        if not r or r.error then
            busy = false
            Notify(r and r.error or Config.Text.offline, 'error')
            return
        end
        openHack(r.url, r.origin)
    end)
end

-- Fremdes Crime-Skript (exports.document_tablet:OpenHack auf dem Server)
RegisterNetEvent('sams:hack:open', openHack)

-- Server trennt: weggelaufen, bewusstlos oder nicht erreichbar
RegisterNetEvent('sams:hack:close', function()
    if not busy then return end
    closeHack()
    Notify(text('hackLost', 'Die Verbindung ist abgerissen.'), 'error')
end)

-- Rechner verlassen: trennt eine noch offene Verbindung
local function leave(_, cb)
    cb({})
    closeHack()
    TriggerServerEvent('sams:hack:leave')
end
RegisterNUICallback('hackDone', leave)
RegisterNUICallback('hackCancel', leave)

SecretSites('samsHack', text('hackUse', '[E] Rechner benutzen'), function() return busy end, startHack)
