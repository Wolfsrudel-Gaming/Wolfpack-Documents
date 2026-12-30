--[[ Wolfpack Documents Tablet – Fälscherwerkstatt: Rechner und Werkbank an geheimen Orten (ohne Kartenmarkierung). ]]

local busy, open = false, false

-- Texte, die in einer älteren config.lua noch fehlen
local function text(key, default)
    return Config.Text[key] or default
end

local function closeForge()
    open = false
    SetNuiFocus(false, false)
    SendNUIMessage({ action = 'closeForge' })
end

--- Blatt abholen: Es steckt danach als Dokument im Inventar.
local function collect()
    local r = lib.callback.await('sams:forge:collect', false)
    if r and r.ok then Notify(Config.Text.forgeDone:format(r.label), 'success') else Notify(r and r.error or Config.Text.offline, 'error') end
    busy = false
end

--- Werkbank verlassen: fertig, misslungen, aufgegeben oder gestört.
local function leave(reason)
    if not open then return end
    closeForge()
    if reason == 'done' then return collect() end
    local r = lib.callback.await('sams:forge:cancel', false) or {}
    if r.done then return collect() end
    if r.failed then
        Notify(text('forgeFailed', 'Das Stück ist unbrauchbar, das Material ist hinüber.'), 'error')
    elseif r.refunded then
        Notify(text('forgeRefunded', 'Du packst alles wieder ein.'), 'inform')
    else
        Notify(text('forgeAborted', 'Abgebrochen.'), 'error')
    end
    busy = false
end

local function openForge(url, origin)
    busy, open = true, true
    SetNuiFocus(true, true)
    SendNUIMessage({ action = 'openForge', url = url, origin = origin, wide = true })
    -- Haltung an der Werkbank; wer umfällt oder weggezogen wird, lässt alles liegen
    CreateThread(function()
        local a, from = Config.Anim.forge, GetEntityCoords(PlayerPedId())
        lib.requestAnimDict(a.dict)
        while open do
            local ped = PlayerPedId()
            if IsEntityDead(ped) or #(GetEntityCoords(ped) - from) > 2.5 then return leave('lost') end
            if not IsEntityPlayingAnim(ped, a.dict, a.clip, 3) then TaskPlayAnim(ped, a.dict, a.clip, 3.0, 3.0, -1, a.flag, 0, false, false, false) end
            Wait(400)
        end
        StopAnimTask(PlayerPedId(), a.dict, a.clip, 2.0)
    end)
end

-- Fremdes Crime-Skript (exports.document_tablet:OpenForgery auf dem Server)
RegisterNetEvent('sams:forge:open', openForge)

local function begin(site, level)
    local c = GetEntityCoords(PlayerPedId())
    local r = lib.callback.await('sams:forge:start', false, site.id, level, GetStreetNameFromHashKey(GetStreetNameAtCoord(c.x, c.y, c.z)))
    if not r or r.error then
        Notify(r and r.error or Config.Text.offline, 'error')
        busy = false
        return
    end
    openForge(r.url, r.origin)
end

--- Zeilen zu einer Stufe: Material, Originale, Übung. Zweiter Wert: reicht alles?
local function describe(l, skill)
    local lines, enough = {}, true
    if l.hint and l.hint ~= '' then lines[#lines + 1] = l.hint end
    for _, m in ipairs(l.materials) do
        if m.have < m.count then enough = false end
        lines[#lines + 1] = ('%s %dx %s'):format(m.have >= m.count and '✔' or '✖', m.count, m.label)
    end
    if l.originals > 0 then
        local line = l.originals == 1 and text('forgeNeedsOriginal', 'Echtes Original als Vorlage nötig') or text('forgeNeedsOriginals', '%d verschiedene echte Originale derselben Art nötig'):format(l.originals)
        if l.originalsHave then
            if l.originalsHave < l.originals then enough = false end
            line = ('%s %s (%d/%d)'):format(l.originalsHave >= l.originals and '✔' or '✖', line, math.min(l.originalsHave, l.originals), l.originals)
        end
        lines[#lines + 1] = line
    end
    if skill and l.rank and skill.rank < l.rank then
        lines[#lines + 1] = text('forgeTooHard', 'Dafür fehlt dir Übung, empfohlen ab: %s'):format(l.rankName)
    end
    return table.concat(lines, '\n'), enough
end

-- Erst wählen, was nachgemacht werden soll – davon hängen Material und Handgriffe ab
local function startForge(site)
    if busy then return end
    busy = true
    local res = lib.callback.await('sams:forge:menu', false, site.id)
    if res and res.ready then return collect() end -- liegt noch hier, weil vorhin kein Platz war
    if not res or res.error then
        Notify(res and res.error or Config.Text.offline, 'error')
        busy = false
        return
    end
    local options, s = {}, res.skill
    if s then
        options[1] = {
            title = text('forgeSkill', 'Erfahrung: %s'):format(s.name), icon = 'user-graduate', readOnly = true, colorScheme = 'yellow',
            progress = s.next and math.floor((s.points - s.from) / (s.next - s.from) * 100) or 100,
            description = text('forgeSkillText', 'Gelungen: %d, davon sehr gut: %d'):format(s.made, s.good),
        }
    end
    for _, l in ipairs(res.levels) do
        local description, enough = describe(l, s)
        options[#options + 1] = {
            title = l.name, description = description, icon = l.key == 'extreme' and 'id-card' or 'file-lines', disabled = not enough,
            metadata = {
                { label = text('forgeSteps', 'Handgriffe'), value = l.checks },
                { label = text('forgeTime', 'Arbeitszeit'), value = text('forgeMinTime', 'mindestens %d s'):format(l.duration) },
                { label = text('forgeChecks', 'Feinheit'), value = text('forgeDifficulty', {})[l.difficulty] or l.difficulty },
            },
            onSelect = function() CreateThread(function() begin(site, l.key) end) end,
        }
    end
    lib.registerContext({ id = 'sams_forge', title = text('forgeChoose', 'Was willst du nachmachen?'), options = options, onExit = function() busy = false end })
    lib.showContext('sams_forge')
end

for name, reason in pairs({ forgeDone = 'done', forgeFailed = 'failed', forgeCancel = 'cancel' }) do
    RegisterNUICallback(name, function(_, cb)
        cb({})
        leave(reason)
    end)
end

SecretSites('samsForgery', Config.Text.forgeUse, function() return busy end, startForge)
