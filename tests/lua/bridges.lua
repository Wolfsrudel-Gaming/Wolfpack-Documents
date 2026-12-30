-- Kleine FiveM-Nachbildung: prüft server/medic.lua, server/pug.lua, server/hack.lua und die Exports in server/forgery.lua ohne Spielserver.
-- Aufruf aus dem Projektordner: lua5.4 tests/lua/bridges.lua
local D = 'fivem/document_tablet/server/'
local vmt = {}; vmt.__index = vmt
vmt.__sub = function(a,b) return vector3(a.x-b.x,a.y-b.y,a.z-b.z) end
vmt.__len = function(a) return math.sqrt(a.x^2+a.y^2+a.z^2) end
function vector3(x,y,z) return setmetatable({x=x,y=y,z=z}, vmt) end
local rawtype = type
type = function(v) if getmetatable(v) == vmt then return 'vector3' end return rawtype(v) end
local handlers, threads, timers, my, posts, res = {}, {}, {}, {}, {}, {}
exportsTbl = {}
exports = setmetatable({}, { __call = function(_, n, f) my[n] = f end, __index = function(_, r) return exportsTbl[r] end })
function AddEventHandler(n, f) handlers[n] = handlers[n] or {}; table.insert(handlers[n], f) end
function RegisterNetEvent(n, f) if f then AddEventHandler(n, f) end end
function TriggerEvent(n, ...) for _, f in ipairs(handlers[n] or {}) do f(...) end end
clientEv = {}
function TriggerClientEvent(n, t, ...) clientEv[#clientEv+1] = { n, t, ... } end
function CreateThread(f) threads[#threads+1] = coroutine.create(f) end
function Wait() coroutine.yield() end
function SetTimeout(_, f) timers[#timers+1] = f end
function pump() for i = 1, 6 do local t = timers; timers = {}; for _, f in ipairs(t) do f() end
  for _, c in ipairs(threads) do if coroutine.status(c) == 'suspended' then local ok, e = coroutine.resume(c); if not ok then error(e) end end end end end
function net(src, n, ...) source = src; TriggerEvent(n, ...); source = nil; pump() end
function GetResourceState(r) return res[r] or 'missing' end
players = { [1] = 'Medic', [2] = 'Carl', [3] = 'Cop' }
function GetPlayerName(s) return players[s] end
function GetPlayers() return { '1', '2', '3' } end
function GetPlayerPed(s) return s end
pos = { [1] = vector3(0,0,0), [2] = vector3(1,0,0), [3] = vector3(2,0,0) }
function GetEntityCoords(p) return pos[p] end
function GetPlayerIdentifierByType(s) return 'license:' .. s end
GlobalState = {}; json = { encode = tostring }; lib = { cb = {}, callback = {} }; lib.callback.register = function(n, f) lib.cb[n] = f end
Config = { DocumentItem = 'sams_document', Text = setmetatable({}, { __index = function(_, k) return k end }) }
Api = { post = function(a, b) posts[#posts+1] = { a, b }; local r = apiResult and apiResult(a, b); if r then return r end return { ok = true, notified = 2, entries = 1, text = 't' } end }
calls = {}
function SamsCall(n, p, s) calls[#calls+1] = { n, p, s }; return callResult and callResult(n, p) or { ok = true } end
sess = { [1] = { token = 'm', user = { faction_kind = 'medical', faction_id = 1 } }, [3] = { token = 'c', user = { faction_kind = 'police', faction_id = 2 } } }
function SamsSession(s) return sess[s] end
function SamsNearestMedic() return sess[1] end
function SamsPlayerData(s) return players[s] and { citizen_id = 'char1:' .. s, first_name = players[s], last_name = 'Test', dob = '01/02/1990', sex = 'm' } end
me = 'document_tablet'; meta = { document_tablet = 'document_tablet', sams_tablet = 'document_tablet' }
function GetCurrentResourceName() return me end
function GetResourceMetadata(r) return meta[r] end
function IsDuplicityVersion() return true end
stopped = {}; AddEventHandler('onServerResourceStop', function(r) stopped[#stopped+1] = r end)
dofile('fivem/document_tablet/shared/names.lua')
dutySet = {}
function SamsSetDuty(s, on) dutySet[#dutySet+1] = { s, on }; return { ok = true } end
local n, bad = 0, 0
local function ok(c, m) n = n + 1; if not c then bad = bad + 1; print('FEHLER: ' .. m) end end
local function last(a) for i = #posts, 1, -1 do if posts[i][1] == a then return posts[i][2] end end end
local function count(a) local c = 0; for _, p in ipairs(posts) do if p[1] == a then c = c + 1 end end return c end
print = print
dofile(D .. 'medic.lua'); dofile(D .. 'pug.lua'); dofile(D .. 'forgery.lua'); dofile(D .. 'hack.lua')

-- alles aus: nichts passiert
GameConfig = { medic = false, pug = { enabled = false }, factions = { { kind = 'police', jobs = { 'police', 'sheriff' } }, { kind = 'medical', jobs = { 'ambulance' } } } }
net(2, 'esx:onPlayerDeath', {}); net(2, 'Pug:Prison:Server:Jailed', 2, 'X', {}); ok(#posts == 0, 'ausgeschaltet: keine Meldung')
ok(my.MedicDeath(2, true).ok == false, 'Export meldet: ausgeschaltet')
-- Medic
GameConfig.medic = true; res['pug-ambulancejob'] = 'started'
net(2, 'hospital:server:SetLaststandStatus', true); net(2, 'hospital:server:SetDeathStatus', true)
ok(count('sky_death') == 1 and last('sky_death').dead == true and last('sky_death').via == 'Pug Ambulance Job' and last('sky_death').medic_token == 'm', 'Zusammenbruch einmal gemeldet')
net(2, 'hospital:server:SetLaststandStatus', false); ok(count('sky_death') == 1, 'noch tot: keine Wiederbelebung')
net(1, 'hospital:server:RevivePlayer', 2); ok(count('sky_death') == 2 and last('sky_death').dead == false, 'Wiederbelebung durch den Medic')
net(2, 'hospital:server:SetDeathStatus', false); ok(count('sky_death') == 2, 'keine doppelte Wiederbelebung')
net(3, 'hospital:server:TreatWounds', 2); ok(#calls == 0, 'Polizist ist kein Medic')
net(1, 'hospital:server:TreatWounds', 2); ok(#calls == 1 and calls[1][1] == 'entry_create' and calls[1][2].citizen_id == 'char1:2' and calls[1][3] == 1, 'Wundversorgung in die Akte')
pos[2] = vector3(500,0,0); net(1, 'hospital:server:TreatWounds', 2); ok(#calls == 1, 'zu weit weg'); pos[2] = vector3(1,0,0)
ok(my.MedicMedication(1, 2, 'morphine').ok and last('sky_medication').token == 'm' and last('sky_medication').item == 'morphine', 'Medikament')
ok(my.MedicVitals(1, 2, { heart_rate = 90 }).ok and last('record_vitals').vitals.heart_rate == 90, 'Vitalwerte')
ok(my.MedicMedication(2, 1, 'x').ok == false, 'ohne Tablet-Anmeldung nicht')
-- Pug
GameConfig.pug = { enabled = true, dispatch = true, prison = true, wanted = true, info = true, duty = true }
TriggerEvent('Pug:Prison:Server:Jailed', 2, 'CID', { months = 25, charges = { 'Raub', { title = 'Flucht' } } }); pump()
local p = last('pug_prison'); ok(p.event == 'jailed' and p.months == 25 and p.charges[2] == 'Flucht' and p.citizen_id == 'char1:2', 'Haftantritt')
TriggerEvent('Pug:Prison:Server:Released', nil, 'CID9', 'time served'); pump(); p = last('pug_prison'); ok(p.event == 'released' and p.citizen_id == 'CID9' and p.reason == 'time served', 'Entlassung offline')
local disp; res['pug-mdt'] = 'started'; res['pug-doj'] = 'started'
unit = { onDuty = false }
exportsTbl['pug-mdt'] = { AddDispatchCall = function(_, d) disp = d end, GetUnitStatus = function(_, s) return s == 3 and unit or nil end, IsOnProbation = function(_, c) return true end, GetLicensePoints = function() return 4 end }
exportsTbl['pug-doj'] = { HasActiveWarrant = function(_, c) return c == 'char1:2', 7 end }
ok(my.ForgeryAlert(2, 'Grove Street') == 2 and disp and disp.jobs[2] == 'sheriff' and disp.message:find('Grove') and #(disp.coords - pos[2]) <= 121, 'Alarm als Einsatz, nur ungefähr')
local info = SamsPugInfo(2, 'char1:2', sess[3].user); ok(info and #info == 3, 'Akte: Haftbefehl, Bewährung, Punkte (Prison fehlt)')
ok(SamsPugInfo(2, 'char1:2', sess[1].user) == nil, 'Rettungsdienst sieht das nicht')
pump(); ok(#dutySet == 0, 'erste Beobachtung außer Dienst ändert nichts')
unit.onDuty = true; pump(); ok(#dutySet == 1 and dutySet[1][1] == 3 and dutySet[1][2] == true, 'Dienstbeginn einmal übernommen')
unit.onDuty = false; pump(); ok(#dutySet == 2 and dutySet[2][2] == false, 'Dienstende übernommen')
exportsTbl['pug-mdt'].AddDispatchCall = function() error('kaputt') end; ok(my.ForgeryAlert(2, 'x') == 2, 'Fehler in Pug stoppt uns nicht')
-- Fälschungen
local inv, room = {}, true
exportsTbl.ox_inventory = { CanCarryItem = function() return room end, AddItem = function(_, s, i, c, m) inv[#inv+1] = m; return true end, Search = function() return { { metadata = { sams_token = 'tok' } } } end }
callResult = function(n) if n == 'forgery_create' then return { ok = true, id = 5, metadata = { label = 'Ausweis' } } end if n == 'forgery_session' then return { ok = true, session = 'S', url = 'U', origin = 'O', types = { 'schreiben' } } end end
local ev; AddEventHandler('sams:forgeryCreated', function(s, i) ev = { s, i.id } end)
local r = my.CreateForgery(2, { type = 'schreiben', original = true }); local c = calls[#calls][2]
ok(r.ok and #inv == 1 and c.person.first_name == 'Carl' and c.holder.name == 'Carl Test' and c.originals[1] == 'tok' and c.original == nil and c.license == 'license:2' and ev[1] == 2 and ev[2] == 5, 'CreateForgery gibt das Item')
r = my.CreateForgery(nil, { type = 'schreiben' }); ok(r.ok and #inv == 1, 'ohne Spieler nur Daten')
room = false; ok(my.CreateForgery(2, { type = 'schreiben' }).ok == false, 'kein Platz'); room = true
ok(my.CreateForgery(99, { type = 'schreiben' }).ok == false, 'unbekannter Spieler')
r = my.OpenForgery(2, { level = 'hard', quality = 80 }); local e = clientEv[#clientEv]; ok(r.ok and e[1] == 'sams:forge:open' and e[2] == 2 and e[3] == 'U', 'OpenForgery öffnet den Rechner')
-- Werkstatt: Anzahl echter Originale, Prüfung vor der Arbeit
local docs, web2 = { 'a', 'b' }, nil
exportsTbl.ox_inventory.Items = function(_, item) return { label = item } end
exportsTbl.ox_inventory.Search = function(_, s, how) if how == 'count' then return 5 end local o = {}; for _, t in ipairs(docs) do o[#o+1] = { metadata = { sams_token = t } } end return o end
GameConfig.forgery = { enabled = true, sites = { { id = 1, x = 1, y = 0, z = 0 } }, levels = { { key = 'easy', name = 'E', materials = {}, original = false, originals = 0 }, { key = 'extreme', name = 'A', materials = { { item = 'forgery_card', count = 1 } }, original = true, originals = 3 } } }
apiResult = function(a, b) if a == 'forge_check' then return web2 end end
local menu, begin, leave, collect = lib.cb['sams:forge:menu'], lib.cb['sams:forge:start'], lib.cb['sams:forge:cancel'], lib.cb['sams:forge:collect']
local bag = { forgery_card = 5 }; exportsTbl.ox_inventory.RemoveItem = function(_, _, i, c) bag[i] = (bag[i] or 0) - c return bag[i] >= 0 end
local addItem = exportsTbl.ox_inventory.AddItem; exportsTbl.ox_inventory.AddItem = function(x, p, i, c, m) if i == 'forgery_card' then bag[i] = bag[i] + c return true end return addItem(x, p, i, c, m) end
web2 = { ok = true, levels = { easy = { need = 0, have = 0 }, extreme = { need = 3, have = 2 } }, skill = { rank = 1, name = 'Lehrling' } }
ok(menu(2, 1).error == Config.Text.forgeOldWeb, 'altes Websystem ohne Werkbank: klare Meldung'); GameConfig.forgery.bench = true; GameConfig.forgery.levels[2].cooldown = 10
r = menu(2, 1); ok(r.ok and r.levels[1].originals == 0 and r.levels[2].originals == 3 and r.levels[2].originalsHave == 2 and #last('forge_check').originals == 2 and r.skill.name == 'Lehrling' and last('forge_check').character == 'char1:2', 'Menü zeigt Originale und Erfahrung')
local webStart, webState = { ok = false, error = 'zu wenig' }, { ok = true, status = 'session', begun = false }
apiResult = function(a) if a == 'forge_check' then return web2 end if a == 'forge_start' then return webStart end if a == 'forge_cancel' then return webState end if a == 'forge_result' then return { ok = true, metadata = { label = 'L' }, info = { id = 9 } } end end
ok(begin(2, 1, 'extreme', 'Grove').error == 'zu wenig' and bag.forgery_card == 5, 'Websystem lehnt ab: Material kommt zurück')
webStart = { ok = true, session = 'S2', url = 'U', origin = 'O' }
r = begin(2, 1, 'extreme', 'Grove'); ok(r.ok and bag.forgery_card == 4 and last('forge_start').bench == true and last('forge_start').character == 'char1:2', 'Arbeit beginnt, Material liegt auf dem Tisch')
ok(menu(2, 1).error ~= nil, 'Abklingzeit läuft ab Beginn'); r = leave(2); ok(r.refunded and bag.forgery_card == 5 and menu(2, 1).ok, 'vor dem ersten Handgriff aufgehört: Material zurück, keine Abklingzeit')
local alarms, failed = 0, nil; AddEventHandler('sams:forgeryAlert', function(_, _, street) if street == 'Hinterhof' then alarms = alarms + 1 end end); AddEventHandler('sams:forgeryFailed', function(_, why) failed = why end)
GameConfig.forgery.levels[2].alert = 100; GameConfig.forgery.levels[2].cooldown = 0
begin(2, 1, 'extreme', 'Hinterhof'); ok(alarms == 0, 'Alarm nicht sofort'); pump(); ok(alarms == 1, 'Alarm während der Arbeit')
webState = { ok = true, status = 'session', begun = true }; r = leave(2); ok(not r.refunded and bag.forgery_card == 4 and failed == 'cancelled' and alarms == 1, 'mittendrin aufgegeben: Material weg, kein zweiter Alarm')
begin(2, 1, 'extreme', 'Hinterhof'); webState = { ok = true, status = 'failed', begun = true }; r = leave(2); ok(r.failed and failed == 'failed' and alarms == 2, 'misslungen: Alarm spätestens am Ende')
begin(2, 1, 'extreme', 'x'); webState = { ok = true, status = 'done', begun = true }; room = false; ok(leave(2).done and collect(2).error == 'noSpace' and menu(2, 1).ready, 'kein Platz: Blatt bleibt liegen'); room = true
ok(collect(2).ok and collect(2).error, 'Blatt abholen, nur einmal')
callResult = function(n) if n == 'forgery_session' then return { ok = true, session = 'S', url = 'U', origin = 'O', types = {} } end end
my.OpenForgery(2, { type = 'schreiben', bench = true }); ok(calls[#calls][2].bench == true and calls[#calls][2].character == 'char1:2', 'OpenForgery mit Werkbank'); my.GetForgerySkill(2); ok(calls[#calls][1] == 'forgery_skill', 'Erfahrung abfragen')
callResult = nil; GameConfig.forgery = nil; apiResult = nil
-- Systemeinbruch
local stock, web = { hack_usb = 1, hack_decoder = 1 }, { open = true, alarm = 0 }
hp = { [2] = 200 }; function GetEntityHealth(p) return hp[p] or 200 end
exportsTbl.ox_inventory.Search = function(_, s, how, item) if how == 'count' then return stock[item] or 0 end return { { metadata = { sams_token = 'badge' } } } end
exportsTbl.ox_inventory.RemoveItem = function(_, s, item, c) stock[item] = stock[item] - c; return true end
exportsTbl.ox_inventory.Items = function(_, item) return { label = item } end
local start = lib.cb['sams:hack:start']
local answer = { ok = true, session = 'H', url = 'HU', origin = 'HO' }
apiResult = function(a) if a == 'hack_start' then return answer end if a == 'hack_status' or a == 'hack_close' then local d = { ok = true }; for k, v in pairs(web) do d[k] = v end; if a == 'hack_close' then d.open = false end return d end end
pos[2] = vector3(1,0,0)
ok(start(2, 1, 'Grove').error ~= nil and count('hack_start') == 0, 'ausgeschaltet: kein Einbruch')
GameConfig.hack = { enabled = true, items = { { item = 'hack_usb', count = 1 }, { item = 'hack_decoder', count = 1 } }, sites = { { id = 1, x = 1, y = 0, z = 0 } } }
pos[2] = vector3(9,0,0); ok(start(2, 1, 'Grove').error ~= nil, 'zu weit vom Rechner'); pos[2] = vector3(1,0,0)
stock.hack_usb = 0; ok(start(2, 1, 'Grove').error ~= nil and count('hack_start') == 0, 'Gegenstand fehlt'); stock.hack_usb = 1
answer = { ok = false, error = 'gesperrt' }; ok(start(2, 1, 'Grove').error == 'gesperrt' and stock.hack_usb == 1, 'Abgelehnt: Gegenstände bleiben')
answer = { ok = true, session = 'H', url = 'HU', origin = 'HO' }
r = start(2, 1, 'Grove'); ok(r.ok and r.url == 'HU' and stock.hack_usb == 0 and stock.hack_decoder == 0 and last('hack_start').originals[1] == 'badge', 'Einbruch beginnt, Gegenstände verbraucht')
ok(start(2, 1, 'Grove').error ~= nil, 'nur eine Sitzung je Spieler')
local alerts, done = {}, {}
AddEventHandler('sams:hackAlert', function(s, c, st, l) alerts[#alerts+1] = { s, c, st, l } end); AddEventHandler('sams:hackDone', function(s, d) done[#done+1] = { s, d } end)
exportsTbl['pug-mdt'].AddDispatchCall = function(_, d) disp = d end
web.alarm = 1; pump(); ok(#alerts == 1 and alerts[1][4] == 1 and disp.title == 'Cyber-Angriff' and #(disp.coords - pos[2]) <= 251, 'Alarm einmal, ungefähr')
web = { open = false, status = 'done', alarm = 1, prints = { { label = 'Haftbefehl' } } }; inv = {}; pump()
ok(#done == 1 and #inv == 1 and inv[1].label == 'Haftbefehl' and #alerts == 1, 'Ende: Ausdruck genau einmal')
web = { open = true, alarm = 0 }; r = my.OpenHack(2, { level = 'hard' }); ok(r.ok and clientEv[#clientEv][1] == 'sams:hack:open' and calls[#calls][2].license == 'license:2' and calls[#calls][2].originals == nil, 'OpenHack öffnet das Terminal')
pos[2] = vector3(50,0,0); pump(); ok(#done == 2 and clientEv[#clientEv][1] == 'sams:hack:close', 'Weggelaufen: Verbindung getrennt'); pos[2] = vector3(1,0,0)
ok(my.OpenHack(2, {}).ok, 'danach wieder möglich'); web = { open = false, alarm = 2, status = 'traced' }; pump(); ok(alerts[#alerts][4] == 2 and #(disp.coords - pos[2]) == 0 and disp.message:find('ermittelt'), 'Zurückverfolgt: genauer Ort')
callResult = function(n) return { ok = true, id = 9, metadata = { label = 'Schreiben' } } end; inv = {}
r = my.InjectDocument(2, { type = 'schreiben', faction = 'LSPD' }); ok(r.ok and r.given and #inv == 1 and calls[#calls][1] == 'hack_document' and calls[#calls][2].player == 'Carl', 'InjectDocument mit Ausdruck')
r = my.InjectDocument(nil, { type = 'schreiben' }); ok(r.ok and #inv == 1, 'InjectDocument ohne Spieler')
ok(my.DeleteRecordEntry(2, 77).ok and calls[#calls][2].entry_id == 77 and my.InjectRecordEntry(99, {}).ok == false, 'Eintrag löschen, unbekannter Spieler')
-- Andockstellen: Kurzformen für alle Bereiche
callResult = nil; local realCall = SamsCall
dofile(D .. 'integrations.lua')
apiResult = function(a, b) return { ok = true, echo = b } end
r = my.ClockIn(1); ok(r.ok and r.echo.call == 'clock_in' and r.echo.token == 'm', 'ClockIn nur mit Spieler-ID')
r = my.ClockIn({ citizen_id = 'X' }); ok(r.echo.call == 'clock_in' and r.echo.token == nil and r.echo.params.citizen_id == 'X', 'ClockIn für ein Konto')
ok(my.ClockIn(99).ok == false, 'ohne Tablet-Anmeldung klare Meldung')
r = my.RegisterVehicle({ plate = 'A' }, 3); ok(r.echo.call == 'vehicle_save' and r.echo.token == 'c' and r.echo.params.plate == 'A', 'RegisterVehicle mit Urheber')
r = my.FileFlight({ registration = 'N-1' }); ok(r.echo.call == 'flight_plan', 'FileFlight')
ok(my.Call and my.AddRecordEntry and my.GetUser(1).faction_kind == 'medical', 'bisherige Exports bleiben')
SamsCall = realCall
-- Umbenennung: alter Name sams_tablet bedient dieselben Exports
local function viaOld(n) local f; TriggerEvent('__cfx_export_sams_tablet_' .. n, function(fn) f = fn end); return f end
for n, f in pairs(my) do if viaOld(n) ~= f then ok(false, 'Export ' .. n .. ' fehlt unter dem alten Namen') end end
ok(viaOld('ClockIn') == my.ClockIn and viaOld('OpenForgery') == my.OpenForgery and viaOld('OpenHack') and viaOld('MedicTreatment'), 'exports.sams_tablet läuft weiter')
ok(#stopped == 1 and stopped[1] == 'sams_tablet', 'gemerkte alte Exports werden beim Start verworfen')
res.sams_tablet = 'started'; ok(viaOld('ClockIn') ~= nil, 'provide: der alte Name zeigt auf diese Resource')
meta.sams_tablet = 'sams_tablet'; ok(viaOld('ClockIn') == nil, 'läuft die alte Resource noch, antwortet nur sie')
res.sams_tablet = nil; meta.sams_tablet = 'document_tablet'
_G.print(('Lua: %d Prüfungen, %d Fehler'):format(n, bad)); os.exit(bad == 0 and 0 or 1)
