-- Prüft server/api.lua: Webseite und Betrieb ohne Webseite (sams_url "local") liefern dasselbe Ergebnis.
-- Aufruf aus dem Projektordner: lua5.4 tests/lua/api.lua
local n, bad = 0, 0
local function ok(c, m) n = n + 1; if not c then bad = bad + 1; print('FEHLER: ' .. m) end end
local realPrint = print
local convars, res, httpCalls, localCalls, out

promise = { new = function() return { resolve = function(self, v) self.value = v end } end }
Citizen = { Await = function(p) return p.value end }
json = { encode = function(t) return 'JSON:' .. tostring(t.a) end, decode = function(s) if s == '' then error('leer') end return { text = s } end }
function GetConvar(k, d) return convars[k] or d end
function GetResourceState(r) return res[r] or 'missing' end
function CreateThread(f) f() end
function PerformHttpRequest(url, cb, method, body, headers) httpCalls[#httpCalls + 1] = { url = url, method = method, body = body, key = headers['X-API-Key'] }; cb(200, 'web') end
exports = setmetatable({}, { __index = function(_, r)
    return {
        api = function(_, method, action, query, body, cb)
            if res.kaputt then error('No such export') end
            localCalls[#localCalls + 1] = { method = method, action = action, query = query, body = body }; cb(200, 'lokal')
        end,
        page = function(_, name) return { url = r .. '/' .. name, origin = r } end,
    }
end })
local function load(cv, states)
    convars, res, httpCalls, localCalls, out = cv, states or {}, {}, {}, {}
    print = function(s) out[#out + 1] = s end
    dofile('fivem/document_tablet/server/api.lua')
end

load({ sams_url = 'https://x.de/', sams_api_key = 'k' })
ok(Api.configured() and not Api.isLocal() and #out == 0, 'Webseite: eingerichtet, keine Meldung')
local d, st = Api.get('printers', { q = 'a b&c' })
ok(st == 200 and d.text == 'web' and httpCalls[1].url == 'https://x.de/api.php?action=printers&q=a%20b%26c' and httpCalls[1].key == 'k', 'Webseite: GET wie bisher')
Api.post('duty', { a = 1 })
ok(httpCalls[2].url == 'https://x.de/api.php?action=duty' and httpCalls[2].method == 'POST' and httpCalls[2].body == 'JSON:1', 'Webseite: POST wie bisher')
ok(#localCalls == 0 and Api.localPage('portal') == nil, 'Webseite: document_system wird nie angesprochen')

load({ sams_url = 'local' }, { document_system = 'started' })
ok(Api.configured() and Api.isLocal() and #out == 0, 'Ohne Webseite: kein Schlüssel nötig')
d, st = Api.get('printers', { q = 'a b' })
ok(st == 200 and d.text == 'lokal' and localCalls[1].query == 'q=a%20b' and localCalls[1].body == '', 'Ohne Webseite: GET an document_system')
Api.post('duty', { a = 1 })
ok(localCalls[2].method == 'POST' and localCalls[2].action == 'duty' and localCalls[2].body == 'JSON:1', 'Ohne Webseite: POST an document_system')
ok(#httpCalls == 0, 'Ohne Webseite: keine einzige Internetanfrage')
ok(Api.localPage('verify').url == 'document_system/verify', 'Ohne Webseite: öffentliche Seite')
res.kaputt = true
d, st = Api.get('printers')
ok(d == nil and st == 0, 'Ohne Webseite: Fehler im Export führt zu Status 0 statt Absturz')

load({ sams_url = 'Local' })
ok(#out == 1 and out[1]:find('ensure document_system', 1, true), 'Ohne Webseite: Hinweis, wenn document_system fehlt')
d, st = Api.get('printers')
ok(d == nil and st == 0 and out[#out]:find('document_system nicht erreichbar', 1, true), 'Ohne Webseite: Resource gestoppt')
load({})
d, st = Api.get('printers')
ok(d == nil and st == 0 and not Api.configured() and #out == 2, 'Nichts eingestellt: Hinweis auf beide Wege')

print = realPrint
print(('%d Prüfungen, %d Fehler'):format(n, bad))
os.exit(bad == 0 and 0 or 1)
