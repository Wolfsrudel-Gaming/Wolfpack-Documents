--[[
    Exports unter dem neuen und dem alten Namen
    Die Resource hieß bis Version 1.17 "sams_tablet". Skripte, die exports.sams_tablet:… aufrufen, und Items mit
    export = 'sams_tablet.…' laufen unverändert weiter. Neue Skripte nutzen exports.document_tablet.
]]

local me = GetCurrentResourceName()
local aliases = {}
for _, name in ipairs({ 'document_tablet', 'sams_tablet' }) do
    if name ~= me then aliases[#aliases + 1] = name end
end

--- Läuft unter diesem Namen eine eigene Resource? Durch provide antwortet FiveM sonst mit dieser hier, daher der Blick in ihr Manifest.
local function occupied(name)
    return GetResourceState(name) == 'started' and GetResourceMetadata(name, 'name', 0) == name
        and GetResourceMetadata(me, 'name', 0) ~= name
end

--- Wie exports(name, fn), zusätzlich unter den anderen Namen der Resource.
function Export(name, fn)
    exports(name, fn)
    for _, alias in ipairs(aliases) do
        AddEventHandler(('__cfx_export_%s_%s'):format(alias, name), function(setCB)
            if not occupied(alias) then setCB(fn) end
        end)
    end
end

-- Andere Resourcen merken sich Exports, bis die Resource dieses Namens stoppt. Für die zweiten Namen meldet FiveM keinen Stopp,
-- deshalb hier beim Start: sonst liefen ihre Aufrufe nach "restart document_tablet" ins Leere.
for _, alias in ipairs(aliases) do
    if not occupied(alias) then
        TriggerEvent(IsDuplicityVersion() and 'onServerResourceStop' or 'onClientResourceStop', alias)
    end
end

if IsDuplicityVersion() then
    CreateThread(function()
        Wait(5000)
        if occupied('sams_tablet') then
            print('^1[document_tablet] Die alte Resource sams_tablet läuft noch mit. Bitte ihren Ordner löschen und "ensure sams_tablet" aus der server.cfg nehmen, sonst gibt es Drucker und Befehle doppelt.^0')
        end
    end)
end
