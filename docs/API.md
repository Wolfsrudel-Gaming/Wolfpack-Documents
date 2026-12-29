# Wolfpack Documents – Andock-Schnittstelle für eigene Skripte

Mit dieser Schnittstelle docken eigene Skripte an Wolfpack Documents an, z. B. ein Discord-Bot, eine Webseite, ein Blitzer- oder Kennzeichenscanner, ein Krankenbett-Skript oder ein eigenes MDT.
Es gibt zwei Wege. Beide nutzen **dieselben Aufrufe** mit denselben Feldern.

| Weg | Für | Anmeldung |
|---|---|---|
| **Im Spiel (Lua)** | Resourcen auf einem FiveM-Server, auf dem `sams_tablet` läuft | keine – `sams_tablet` nutzt den Schlüssel des Spielservers |
| **HTTP** | alles außerhalb des Spielservers | eigener Schlüssel unter *Administration → Schnittstellen* |

**Grundsätze**

- Medizinische Inhalte gehen nie hinaus. Akten und Dokumente des Rettungsdienstes sind für alle lesenden Aufrufe gesperrt.
- Ereignisse aus Rettungsdienst und Kanzleien enthalten keine Personendaten (Schweigepflicht, Mandatsgeheimnis).
- Schreiben ist erlaubt, wenn Recht und Fraktion freigegeben sind: Akteneintrag, Benachrichtigung, Anfrage, Fahndung, Fälschung, Systemeinbruch.
- Jede Änderung steht im Zugriffsprotokoll mit dem Namen der Schnittstelle bzw. des Spielers. Ausnahme: Fälschungen stehen nur unter *Administration → Fälschungen*, denn im Zugriffsprotokoll läse die Polizei mit. Aus demselben Grund stehen Systemeinbrüche nur unter *Administration → Systemeinbrüche*.

---

## 1. Im Spiel (Lua)

Exports nur serverseitig und aus einem Thread aufrufen. Sie warten auf die Antwort des Websystems.

```lua
CreateThread(function()
    local res = exports.sams_tablet:Call('person', { citizen_id = 'ABC123' })
    if res.ok and res.wanted then
        print('Achtung, Fahndung! Gefährlichkeit ' .. res.danger)
    end
end)
```

`Call(name, params, source?)`: Mit `source` wird der am Tablet angemeldete Spieler als Urheber eingetragen. Ohne `source` handelt der Spielserver.

| Kurzform | entspricht |
|---|---|
| `GetUser(source)` | Konto des Spielers im Dokumentensystem: `{ id, name, rank, badge, faction, faction_id, faction_kind, on_duty, … }` oder `nil` |
| `IsOnDuty(source)` / `SetOnDuty(source, on)` | Dienst des Spielers (sofort, ohne Websystem-Abfrage für `IsOnDuty`) |
| `GetOnDuty(faction)` | `duty` |
| `SetDuty(who, on)` | `duty_set` (`who` = Spieler-ID oder `{ username = … }`) |
| `VerifyDocument(code)` | `verify` |
| `GetDocument(source, slot)` | Dokument-Item im Inventarplatz: Metadaten, Ansichts-URL, storniert?, Unterschriften |
| `PersonCheck(citizenId)` | `person` |
| `WantedCheck({ plate, citizen_id })` | `wanted` |
| `AddRecordEntry(data, source?)` | `entry_create` |
| `SendAlert(faction, title, body, opts)` | `alert` |
| `CreateRequest(data, source?)` | `request_create` |
| `CreateWanted(data, source?)` / `CloseWanted(id, note, source?)` | `wanted_create` / `wanted_close` |
| `GetLaws(code, q)` | `laws` |
| `GetForgeryOptions(filter)` | `forgery_options` |
| `CreateForgery(source, data)` | `forgery_create`, das Blatt landet im Inventar (Abschnitt 6) |
| `OpenForgery(source, opts)` | `forgery_session`, der Fälscherrechner öffnet sich beim Spieler (Abschnitt 6) |
| `GetForgerySkill(source)` | `forgery_skill`, Fälscher-Erfahrung der Spielfigur (Abschnitt 6) |
| `ForgeryAlert(where, street)` | anonymer Hinweis an die Polizei |
| `GetHackOptions(filter)` | `hack_options` |
| `OpenHack(source, opts)` | `hack_session`, das Terminal öffnet sich beim Spieler (Abschnitt 8) |
| `InjectDocument(source, data)` / `DeleteDocument(source, { number })` | `hack_document` / `hack_delete` |
| `InjectRecordEntry(source, data)` / `DeleteRecordEntry(source, entryId)` | `hack_entry` / `hack_delete` |
| `HackAlert(where, street, traced)` | Einsatz wie bei einem entdeckten Angriff |
| `MedicDeath`, `MedicTreatment`, `MedicMedication`, `MedicVitals` | Medic-Skripte (Abschnitt 7) |

**Ereignisse im Spiel.** `sams_tablet` fragt alle 10 Sekunden neue Ereignisse ab und gibt sie als Server-Events weiter. Einstellbar sind `Config.EventRelay` und `Config.EventRelayInterval`.

```lua
AddEventHandler('sams:event', function(name, data, id) end)            -- alle Ereignisse
AddEventHandler('sams:event:duty.changed', function(data, id) end)      -- ein bestimmtes
AddEventHandler('sams:dutyChanged', function(source, onDuty) end)       -- sofort, nur Spieler dieses Servers
```

---

## 2. HTTP

**Schlüssel anlegen:** *Administration → Schnittstellen → Neue Schnittstelle*. Dort Rechte und Fraktionen wählen (keine Auswahl bedeutet alle Fraktionen) und optional eine Webhook-Adresse eintragen.
Der Schlüssel (`samsi_…`) wird nur einmal angezeigt.

```
GET  https://dein-portal.example/integration.php?action=ping
POST https://dein-portal.example/integration.php?action=entry_create
Authorization: Bearer samsi_…
Content-Type: application/json
```

Parameter gehen als JSON-Body (POST) oder als Query (GET).

**Antworten:**

- Immer JSON mit `"ok": true|false`, bei Fehlern mit `"error"`.
- Der HTTP-Status ist immer **200**. Ausnahmen sind nur 401 (Schlüssel ungültig oder gesperrt) und 503 (Wartung).
- Das ist Absicht: FXServer (`PerformHttpRequest`) verwirft bei Fehlercodes den Antworttext.
- Zu viele Anfragen: `{"ok": false, "error": "rate_limited"}`. Die Vorgabe sind 240 Anfragen pro Minute und Schlüssel, einstellbar.

```bash
curl -s -H "Authorization: Bearer $SAMS_TOKEN" "https://dein-portal.example/integration.php?action=person&citizen_id=ABC123"
```

```js
// Node.js (z. B. Discord-Bot)
const res = await fetch(`${SAMS_URL}/integration.php?action=alert`, {
  method: 'POST',
  headers: { Authorization: `Bearer ${SAMS_TOKEN}`, 'Content-Type': 'application/json' },
  body: JSON.stringify({ faction: 'lspd', title: 'Banküberfall Fleeca', body: 'Stiller Alarm', on_duty: true }),
}).then(r => r.json());
```

```lua
-- Lua auf einem Server OHNE sams_tablet (z. B. anderer Spielserver nur mit Integrationsschlüssel)
PerformHttpRequest(url .. '/integration.php?action=verify&code=ABCD1234', function(status, body)
    local res = json.decode(body or '{}')
end, 'GET', '', { Authorization = 'Bearer ' .. token })
```

---

## 3. Aufrufe

`faction` ist die ID, der Code oder das Kürzel einer Fraktion (z. B. `1`, `sams`, `LSPD`).

Wird `faction` weggelassen, gilt:

- bei einem Aufruf mit Spieler die Fraktion des Spielers;
- bei einem Schlüssel mit genau einer freigegebenen Fraktion diese Fraktion.

| Aufruf | Recht | Parameter | Antwort (Auszug) |
|---|---|---|---|
| `ping` | – | – | `name, version, scopes, factions` |
| `factions` | – | – | freigegebene Fraktionen mit Modulen |
| `person` | `persons.read` | `citizen_id` | `wanted, warrant, danger, license_driver, license_weapon, permits[], licenses[], name, dob, records[]` (ohne Rettungsdienst) |
| `wanted` | `wanted.read` | `citizen_id` und/oder `plate` | `wanted, entries[], registry[], flagged[]` |
| `wanted_create` | `wanted.write` | `faction, kind (person/vehicle), citizen_id?, name?, plate?, vehicle?, reason, danger 0–3, expires (JJJJ-MM-TT)?` | `id` |
| `wanted_close` | `wanted.write` | `id, note?` | – |
| `verify` | `documents.read` | `code` | `found, status, expired, type, number, issued_at, valid_until, issuer, patient, url` |
| `documents` | `documents.read` | `citizen_id, limit?` | `documents[]` (nur Eckdaten, ohne Rettungsdienst) |
| `duty` | `duty.read` | `faction?` | `count, on_duty[] {user_id, name, badge, rank, faction, since, seconds, fms}` |
| `duty_set` | `duty.write` | `user_id`, `username` oder `discord_id`; dazu `on` | `on_duty, since` |
| `entry_create` | `entries.write` | `faction, citizen_id, title, content, type?, create?, first_name?, last_name?, dob?, sex?` | `entry_id, record_id, record_created, type` |
| `alert` | `alerts.write` | `faction, title, body?, permission?, on_duty?, link?` | `notified` (Anzahl) |
| `request_create` | `requests.write` | `from, to, subject, body, citizen_id?, person?, reference?, urgent?` | `id` |
| `laws` | `laws.read` | `code?, q?, body?, limit?` | `codes[], code, sections[] {ref, title, penalty, jail_max, fine_max}` |
| `forgery_options` | `forgeries.read` | `type?, level?, faction?` | `enabled, levels[], types[] {type, title, level, factions}`; mit `type` auch `needs {person, holder}, fields[]` |
| `forgery_create` | `forgeries.write` | `type, issuer, person oder holder, fields, faction?, quality?, originals?, license?, player?` | `id, number, verify_code, quality, level, url, item, metadata` |
| `forgery_session` | `forgeries.write` | `types[]`, `type` oder `level`; dazu `quality?, originals?, license?, player?, bench?, character?` | `session, url, origin, types[], bench` |
| `forgery_result` | `forgeries.write` | `session` | `done, failed, expired` oder wie `forgery_create` |
| `forgery_skill` | `forgeries.read` | `character` oder `license` | `skill {rank, name, points, next, made, good, failed, best}, ranks[] {name, points}` |
| `hack_options` | `hacks.read` | `type?` | `enabled, level, items[], badge, create, delete, factions[] {…, entry_types[]}, types[] {type, title, factions}`; mit `type` auch `needs, fields[]` |
| `hack_session` | `hacks.write` | `faction?, level?, check?, originals?, street?, traces?, license?, player?` | `id, session, url, origin` |
| `hack_result` | `hacks.write` | `session` | `open, status, stage, trace, alarm`; nach dem Ende auch `documents[], entries[], deleted[], prints[]` |
| `hack_document` | `hacks.write` | `type, faction?, person?, holder?, fields, issuer?, date?, traces?, license?, player?` | `id, number, verify_code, verify_url, issuer, issued_at, record_id, url, item, metadata` |
| `hack_entry` | `hacks.write` | `faction, person, title, content, entry_type?, issuer?, date?, traces?, license?, player?` | `entry_id, record_id` |
| `hack_delete` | `hacks.write` | `number`, `verify_code` oder `entry_id`; dazu `traces?, license?, player?` | `number` bzw. `entry_id` |
| `events` | `events.read` | `since` (-1 = aktuelle Position), `limit?` | `last_id, events[]` |

Hinweise zu einzelnen Aufrufen:

- **`entry_create`:**
  - `type` muss zu den Eintragsarten der Fraktion passen, sonst wird „Sonstiges“ verwendet.
  - Mit `create: true` und Name wird eine fehlende Akte angelegt.
  - Der Eintrag endet mit dem Namen der Schnittstelle.
- **`alert`:**
  - Die Meldung landet in der Glocke der Mitglieder. Wer Discord-Nachrichten eingeschaltet hat, bekommt sie zusätzlich als Direktnachricht.
  - `permission` beschränkt die Empfänger auf ein Recht, z. B. `wanted.view`.
  - `on_duty: true` schickt die Meldung nur an Mitglieder im Dienst.
- **`duty_set`:** Das Konto braucht das Recht „Dienstzeit stempeln“. Als Quelle steht dann „Schnittstelle“ im Dienstzeitbuch.

---

## 4. Ereignisse

| Ereignis | Daten |
|---|---|
| `document.issued` | `id, number, type, title, status, issued_at, valid_until, issuer, verify_code, verify_url, faction, citizen_id?, person?` |
| `document.revoked` | wie oben plus `reason` |
| `duty.changed` | `user_id, name, badge, on_duty, source, seconds, faction` |
| `wanted.created` / `wanted.closed` | `id, kind, name, citizen_id, plate, vehicle, reason, danger, warrant, status, faction` |
| `request.created` / `request.answered` | `id, subject, status, urgent, reference, from, to` |
| `bill.paid` | `document_id, number, type, amount, citizen_id, faction` |
| `forgery.created` | `id, type, title, level, quality, number, verify_code, faction_id, license, player, source (workshop/script)` – nur mit dem Recht `forgeries.read` |
| `hack.alarm` | wie `hack.finished` plus `level` (1 = bemerkt, 2 = Anschluss ermittelt) und `street` – nur mit dem Recht `hacks.read` |
| `hack.finished` | `id, status, faction_id, stage, trace, alarm, changes, site_id, license, player, source (pc/script)` – nur mit dem Recht `hacks.read` |
| `integration.test` | Testereignis aus der Adminseite |

`citizen_id` und `person` fehlen bei Rettungsdienst und Kanzleien.

Ereignisse werden 14 Tage aufbewahrt. Jedes Ereignis hat eine fortlaufende `id`. Empfänger sollten Doppelte über diese ID erkennen, denn bei einem Fehler wird erneut zugestellt.

**Abfragen (Polling):**

1. Einmal `events` mit `since = -1` aufrufen. Das liefert die aktuelle Position `last_id`.
2. Danach regelmäßig `events` mit `since = <last_id>` aufrufen.

**Webhook:**

- Neue Ereignisse gehen gesammelt per POST an die eingetragene Adresse:
  - direkt nach dem Ereignis;
  - sonst spätestens mit dem nächsten Cron-Lauf.
- Body: `{"integration": "…", "sent_at": "…", "events": [ {id, event, faction_id, created_at, data}, … ]}`.
- Jede 2xx-Antwort gilt als zugestellt.
- Bei Fehlern wird später erneut zugestellt, mit wachsender Pause bis zu einer Stunde. Die Reihenfolge bleibt erhalten.
- Signatur: `X-SAMS-Signature: sha256=` + HMAC-SHA256 über `X-SAMS-Timestamp + "." + Body` mit dem Webhook-Geheimnis.
- „Nur diese Ereignisse“ filtert, z. B. `document.*, duty.changed`.

```js
// Signatur prüfen (Node.js/Express)
const crypto = require('crypto');
app.post('/sams', express.raw({ type: 'application/json' }), (req, res) => {
  const ts = req.get('X-SAMS-Timestamp');
  const expected = 'sha256=' + crypto.createHmac('sha256', SECRET).update(ts + '.' + req.body).digest('hex');
  if (!crypto.timingSafeEqual(Buffer.from(expected), Buffer.from(req.get('X-SAMS-Signature') || ''))) return res.sendStatus(401);
  if (Math.abs(Date.now() / 1000 - Number(ts)) > 300) return res.sendStatus(401); // zu alt
  for (const ev of JSON.parse(req.body).events) console.log(ev.event, ev.data);
  res.sendStatus(204);
});
```

```php
// Signatur prüfen (PHP)
$body = file_get_contents('php://input');
$ok = hash_equals('sha256=' . hash_hmac('sha256', $_SERVER['HTTP_X_SAMS_TIMESTAMP'] . '.' . $body, $secret), $_SERVER['HTTP_X_SAMS_SIGNATURE'] ?? '');
```

---

## 5. Sicherheit

- Schlüssel nur serverseitig speichern, nie in einen Browser oder in einen FiveM-Client. In der `server.cfg` mit `set` eintragen, nie mit `setr`.
- Jedem Skript nur die Rechte und Fraktionen geben, die es braucht.
- Den Schlüssel bei Verdacht sofort unter *Schnittstellen* neu erzeugen oder sperren.
- Wolfpack Documents speichert nur einen Hash des Schlüssels. Ein verlorener Schlüssel lässt sich nicht wieder anzeigen, sondern nur neu erzeugen.
- Die älteren Aktionen von `api.php` (Tablet, Drucker, Rechnungen …) gehören zu `sams_tablet` und brauchen den Schlüssel des Spielservers. Eigene Skripte nutzen stattdessen die Aufrufe dieser Seite.

---

## 6. Fälschungen aus einem Crime-Skript

Dein Skript bringt Ort, Material und Minispiel mit, Wolfpack Documents das Dokument. Voraussetzung: *Administration → Fälschungen → „Fälschungen im Spiel erlauben“*.

Diese Regeln aus dem Websystem gelten auch hier:

- Eine Dokumentart, die auf „nicht fälschbar“ steht, bleibt gesperrt.
- Die Qualität wird auf die „Höchste Qualität“ der Stufe begrenzt. Liegt sie unter „Misslingt unter“, gibt es einen Fehler und kein Blatt.
- Der Prüfcode existiert nicht. Die Echtheitsprüfung schlägt immer fehl, egal wie gut die Fälschung ist.

Material, Arbeitszeit, Handarbeit, Abklingzeit und Alarm-Risiko der Stufe wendet nur die eingebaute Werkstatt an. `GetForgeryOptions` liefert die Werte, damit dein Skript sie übernehmen kann. Echte Originale prüft das Websystem auf Wunsch (`original` bzw. über HTTP `originals` = Liste der `sams_token` aus den Dokument-Items). Wie viele nötig sind, steht je Stufe in `levels[].originals`. Es zählen nur verschiedene echte Dokumente derselben Art.

### Weg A: Dokument direkt anlegen

```lua
-- server.lua im Crime-Skript, nachdem dein Skript Ort, Material und Minispiel geprüft hat
local function druckeAusweis(src, qualitaet)
    local res = exports.sams_tablet:CreateForgery(src, {
        type    = 'dienstausweis',
        faction = 'lspd',                     -- nötig, wenn mehrere Behörden diese Dokumentart führen
        quality = qualitaet,                  -- 0–100, z. B. aus deinem Minispiel
        holder  = { name = 'John Doe', rank_name = 'Sergeant', badge_number = '4711' },
        issuer  = { name = 'Karl Kopie' },
        fields  = { valid_until = '2027-12-31' },
    })
    if not res.ok then print(res.error, json.encode(res.errors or {})) end
end
```

Die Qualität immer auf dem Server bestimmen. Ein Wert, den der Client schickt, lässt sich fälschen.

| Feld | Bedeutung |
|---|---|
| `type` | Dokumentart, siehe `GetForgeryOptions().types` |
| `faction` | ausstellende Behörde (ID, Code oder Kürzel) |
| `quality` | 0–100, Vorgabe 100 |
| `person` | betroffene Person: `first_name, last_name, dob, sex, citizen_id, …`; ohne Angabe die Daten des Spielers |
| `holder` | Inhaber/in bei Dienstausweis und Dienstmarke: `name, rank_name, department_name, badge_number`; ohne Angabe der Name des Spielers |
| `issuer` | angebliche ausstellende Person: `name` (Pflicht), `title, rank_name, department_name, badge_number` |
| `fields` | Inhalt; Namen und Pflichtfelder liefert `GetForgeryOptions('<type>')` |
| `original` | `true`: Die Stufe entscheidet, wie viele verschiedene echte Originale dieser Art im Inventar sein müssen (`levels[].originals`, 0 = keins). Ohne `true` wird nicht geprüft |
| `give` | `false`: nichts ins Inventar geben, nur `res.metadata` zurückgeben |

Mit `source = nil` entsteht nur das Dokument. Das Item (`sams_document` mit `res.metadata`) gibst du dann selbst aus.

### Weg B: Fälscherrechner öffnen

Der Spieler füllt das Dokument selbst aus und druckt. Das Blatt landet danach im Inventar. Die Sitzung gilt 20 Minuten.

```lua
exports.sams_tablet:OpenForgery(source, { level = 'extreme', quality = 82, original = true })
exports.sams_tablet:OpenForgery(source, { types = { 'attest', 'schreiben' }, quality = 60 })
```

### Weg C: Werkbank

Wie Weg B, aber der Spieler stellt das Blatt mit `bench = true` selbst an der Werkbank her. Handgriffe, Feinheit und Mindestqualität kommen aus der Stufe, die Qualität ergibt sich aus der Arbeit und der Erfahrung der Figur (`quality` zählt nicht). Die nötigen Originale prüft das Websystem immer. Nach dem Ausfüllen hat der Spieler 45 Minuten.

```lua
exports.sams_tablet:OpenForgery(source, { type = 'gov_ausweis', bench = true })

local r = exports.sams_tablet:GetForgerySkill(source)   -- r.skill.rank 0–5, .name, .points, .next, .made, .good, .failed, .best
if r.ok and r.skill.rank < 3 then print('noch kein Könner') end
```

### Ereignisse und Alarm

```lua
AddEventHandler('sams:forgeryCreated', function(source, info) end)          -- info.type, .title, .level, .quality, .number, …
AddEventHandler('sams:forgeryFailed', function(source, why) end)            -- 'failed' (unbrauchbar) oder 'cancelled' (aufgegeben)
AddEventHandler('sams:forgeryAlert', function(source, coords, street) end)  -- Alarm-Risiko einer Werkstatt oder ForgeryAlert
exports.sams_tablet:ForgeryAlert(source, 'Grove Street')                    -- Hinweis an alle Polizeibehörden auslösen
```

Von außen (HTTP) laufen dieselben Aufrufe `forgery_*` mit einem Schlüssel, der die Rechte `forgeries.read` und `forgeries.write` hat. Diese Rechte nur dem Crime-Skript geben: Ein Behörden-Bot ohne `forgeries.read` erfährt nichts von Fälschungen.

---

## 7. Pug Development und andere Medic-Skripte

Beides ist optional, ab Werk ausgeschaltet und wird unter *Einstellungen → Spielserver* eingeschaltet. Fehlt eine Resource, passiert nichts. Details stehen in `fivem/sams_tablet/README.md`.

Medic-Skripte melden über diese Exports (Server, aus einem Thread; `medic` und `patient` sind Spieler-IDs, der Medic muss am Tablet angemeldet sein):

```lua
exports.sams_tablet:MedicDeath(patient, true)                    -- bewusstlos; false = wiederbelebt; optional medic als dritter Wert
exports.sams_tablet:MedicTreatment(medic, patient, { title = 'Schussverletzung versorgt', content = 'Druckverband, Schmerzmittel' })
exports.sams_tablet:MedicMedication(medic, patient, 'morphine')  -- bucht Bestand und BtM-Buch über den Item-Namen
exports.sams_tablet:MedicVitals(medic, patient, { heart_rate = 92, systolic = 120, diastolic = 80, spo2 = 97, blood_sugar = 100 })
```

---

## 8. Systemeinbruch aus einem Crime-Skript

Eine Fälschung (Abschnitt 6) fällt bei der Echtheitsprüfung auf. Ein Systemeinbruch nicht: Das Dokument liegt **wirklich** im System, mit gültiger Nummer und gültigem Prüfcode. Voraussetzung: *Administration → Systemeinbrüche → „Systemeinbrüche im Spiel erlauben“*.

Diese Regeln aus dem Websystem gelten auch hier:

- Gesperrte Behörden und Dokumentarten bleiben gesperrt. „Anlegen“ und „Löschen“ müssen erlaubt sein.
- Jeder Aufruf steht mit Spieler und Schnittstelle im internen Protokoll. Dort lässt er sich rückgängig machen.
- Das Zugriffsprotokoll der Behörde, die Glocke und Discord bekommen nichts mit.
- Akteninhalte gibt die Schnittstelle nie heraus. Umsehen kann sich nur, wer am Terminal sitzt.

`license` und `player` immer mitgeben (die Exports tun das selbst), sonst steht im Protokoll kein Spieler.

### Weg A: Terminal öffnen

Der Spieler überwindet am simulierten Terminal (Kommandozeile und eigene Skripte) die vier Sicherheitsstufen und hat danach selbst Zugriff. Auch ohne Fehler ist die Rückverfolgung je nach Schwierigkeit nach 20 (`extreme`), 25 (`veryhard`) oder 33 Minuten (`hard`) am Ziel; Fehler und auffällige Befehle verkürzen das.

```lua
exports.sams_tablet:OpenHack(source, { faction = 'lspd', level = 'extreme', street = 'Grove Street' })
```

| Feld | Bedeutung |
|---|---|
| `faction` | nur diese Behörde; ohne Angabe wählt der Spieler |
| `level` | `hard`, `veryhard` oder `extreme`; ohne Angabe die Einstellung aus dem Websystem |
| `check` | `true`: Abklingzeiten, Polizei im Dienst und echter Dienstausweis wie am Hacking-PC |
| `street` | Bereich für Alarm und Spuren |
| `traces` | `false`: keine Spuren für die IT-Forensik |

Entfernt sich der Spieler mehr als 4 Meter oder wird er bewusstlos, reißt die Verbindung ab.

### Weg B: direkt anlegen und löschen

Für Skripte mit eigenem Minispiel. Den Erfolg immer auf dem Server prüfen, nie einem Wert vom Client glauben.

```lua
local res = exports.sams_tablet:InjectDocument(source, {
    type    = 'schreiben',
    faction = 'lspd',
    person  = { first_name = 'Vito', last_name = 'Moretti', dob = '1985-02-03', citizen_id = 'ABC123' },
    issuer  = '4471',                 -- Dienstnummer, Name, Benutzername oder Konto-ID; ohne Angabe zufällig
    date    = '2026-12-20',           -- rückdatieren, höchstens so weit wie im Websystem erlaubt
    fields  = { subject = 'Einstellung des Verfahrens', body = 'Das Verfahren wurde eingestellt.' },
})
print(res.ok and (res.number .. ' / ' .. res.verify_code) or res.error)

local e = exports.sams_tablet:InjectRecordEntry(source, { faction = 'lspd', person = { citizen_id = 'ABC123' }, title = 'Alibi bestätigt', content = '…' })
exports.sams_tablet:DeleteRecordEntry(source, e.entry_id)
exports.sams_tablet:DeleteDocument(source, { number = res.number })
```

- `person` findet eine Akte über `citizen_id`, sonst über Name und Geburtsdatum. Fehlt sie, entsteht eine neue Akte. `person = { record_id = … }` geht auch.
- `holder` (Dienstausweis, Dienstmarke): `name, rank_name, departments, badge_number`.
- Pflichtfelder liefert `GetHackOptions('<type>')`.
- Ein Akteneintrag hat keine eigene Nummer. Prüfen lässt sich nur ein Dokument.
- `give = false`: kein Ausdruck ins Inventar.

### Ereignisse

```lua
AddEventHandler('sams:hackAlert', function(source, coords, street, level) end)  -- 1 = Angriff bemerkt, 2 = Anschluss ermittelt
AddEventHandler('sams:hackDone', function(source, info) end)                    -- info.status: done, traced, aborted, expired; dazu documents, entries, deleted
exports.sams_tablet:HackAlert(source, 'Grove Street')                           -- Einsatz selbst auslösen
```

Von außen (HTTP) laufen dieselben Aufrufe `hack_*` mit den Rechten `hacks.read` und `hacks.write`. **Diese Rechte nur dem Crime-Skript geben.** Wer den Schlüssel hat, kann echte Dokumente anlegen und löschen.
