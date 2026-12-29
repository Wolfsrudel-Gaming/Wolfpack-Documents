# Wolfpack Documents – Andock-Schnittstelle für eigene Skripte

Mit dieser Schnittstelle docken eigene Skripte an Wolfpack Documents an, z. B. eine Stempeluhr, ein Autohaus, ein Flughafen, ein Discord-Bot, ein Blitzer- oder Kennzeichenscanner, ein Gefängnis oder ein eigenes MDT.
Die Resource heißt seit Version 1.18 `document_tablet`. Ältere Skripte mit `exports.sams_tablet:…` laufen unverändert weiter. Wer noch eine ältere Version auf dem Spielserver hat, schreibt in den Beispielen `sams_tablet`.

Es gibt zwei Wege. Beide nutzen **dieselben Aufrufe** mit denselben Feldern.

| Weg | Für | Anmeldung |
|---|---|---|
| **Im Spiel (Lua)** | Resourcen auf einem FiveM-Server, auf dem `document_tablet` läuft | keine – `document_tablet` nutzt den Schlüssel des Spielservers |
| **HTTP** | alles außerhalb des Spielservers | eigener Schlüssel unter *Administration → Schnittstellen* |

**Grundsätze**

- Medizinische Inhalte gehen nie hinaus. Akten und Dokumente des Rettungsdienstes sind für alle lesenden Aufrufe gesperrt.
- Ereignisse aus Rettungsdienst und Kanzleien enthalten keine Personendaten (Schweigepflicht, Mandatsgeheimnis).
- Schreiben ist erlaubt, wenn Recht und Fraktion freigegeben sind und die Fraktion den Bereich eingeschaltet hat.
- Handelt eine Person (Spieler am Tablet oder ein Konto über `as`), gilt zusätzlich ihr Rang. Niemand kann über ein Skript mehr als im Portal.
- Jede Änderung steht im Zugriffsprotokoll mit dem Namen der Schnittstelle bzw. des Spielers. Ausnahme: Fälschungen stehen nur unter *Administration → Fälschungen*, denn im Zugriffsprotokoll läse die Polizei mit. Aus demselben Grund stehen Systemeinbrüche nur unter *Administration → Systemeinbrüche*.

**Inhalt**

1. [Im Spiel (Lua)](#1-im-spiel-lua)
2. [HTTP](#2-http)
3. [Aufrufe](#3-aufrufe): Regeln, fertige Beispiele und alle Bereiche von Einstempeln bis Flug anmelden
4. [Ereignisse](#4-ereignisse)
5. [Sicherheit](#5-sicherheit)
6. [Fälschungen aus einem Crime-Skript](#6-fälschungen-aus-einem-crime-skript)
7. [Pug Development und andere Medic-Skripte](#7-pug-development-und-andere-medic-skripte)
8. [Systemeinbruch aus einem Crime-Skript](#8-systemeinbruch-aus-einem-crime-skript)

Dieselbe Aufrufliste steht durchsuchbar im Portal unter *Administration → Schnittstellen → Alle Aufrufe*.

---

## 1. Im Spiel (Lua)

Exports nur serverseitig und aus einem Thread aufrufen. Sie warten auf die Antwort des Websystems.

```lua
CreateThread(function()
    local res = exports.document_tablet:Call('person', { citizen_id = 'ABC123' })
    if res.ok and res.wanted then
        print('Achtung, Fahndung! Gefährlichkeit ' .. res.danger)
    end
end)
```

`Call(name, params, source?)`: Mit `source` wird der am Tablet angemeldete Spieler als Urheber eingetragen. Ohne `source` handelt der Spielserver.

Für jeden Aufruf aus Abschnitt 3 gibt es zusätzlich eine **Kurzform**. Sie steht dort jeweils neben dem Recht, z. B. `ClockIn(data, source?)`:

```lua
exports.document_tablet:ClockIn(source)                                  -- nur eine Spieler-ID: dieser Spieler handelt selbst
exports.document_tablet:ClockIn({ citizen_id = 'ABC123' })               -- das Skript stempelt für ein Konto
exports.document_tablet:RegisterVehicle({ plate = 'LS204XY', … }, source) -- Angaben und handelnder Spieler
```

Ein Aufruf mit `source` verlangt, dass der Spieler am Tablet angemeldet ist. Ist er es nicht, kommt `ok = false`.

Diese Kurzformen haben eigene Angaben:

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

**Ereignisse im Spiel.** `document_tablet` fragt alle 10 Sekunden neue Ereignisse ab und gibt sie als Server-Events weiter. Einstellbar sind `Config.EventRelay` und `Config.EventRelayInterval`.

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
-- Lua auf einem Server OHNE document_tablet (z. B. anderer Spielserver nur mit Integrationsschlüssel)
PerformHttpRequest(url .. '/integration.php?action=verify&code=ABCD1234', function(status, body)
    local res = json.decode(body or '{}')
end, 'GET', '', { Authorization = 'Bearer ' .. token })
```

---

## 3. Aufrufe

### Regeln, die überall gelten

**Fraktion.** `faction` ist die ID, der Code oder das Kürzel einer Fraktion (z. B. `1`, `sams`, `LSPD`). Fehlt die Angabe, gilt die Fraktion des handelnden Kontos, sonst die einzige freigegebene Fraktion, die den Bereich führt. Kommen mehrere infrage, nennt die Fehlermeldung alle.

**Wer handelt?**

| Aufruf | Urheber im Protokoll | es entscheidet |
|---|---|---|
| ohne Person | der Spielserver bzw. die Schnittstelle | das Recht des Schlüssels |
| im Spiel mit `source` | der am Tablet angemeldete Spieler | das Recht des Schlüssels und der Rang des Spielers |
| mit `as = '<Konto>'` | dieses Konto, mit dem Zusatz „über Schnittstelle …“ | das Recht des Schlüssels und der Rang des Kontos |

`as` nimmt Konto-ID, Benutzername, Discord-ID oder Bürger-ID. Hauptadministratoren sind ausgeschlossen. Dokumente, Rechnungen und interne Nachrichten brauchen immer eine Person.

**Konten** findest du über `user_id`, `username`, `badge` (Dienstnummer), `citizen_id` oder `discord_id`. Felder wie `pilot`, `judge` oder `witness` nehmen einen dieser Werte oder den Namen.

**Ändern.** Aufrufe mit `_save` und `_update` ändern nur, was du mitschickst. `_save` legt an, wenn es den Eintrag noch nicht gibt.

**Datum und Zeit.** Datum als `2026-01-31` oder `31.01.2026`, Zeitpunkte als `2026-01-31 20:15` oder Unix-Zeit (`os.time()`).

**Fehler.** Immer `ok = false` mit einem Text in `error`. Fehlen Pflichtangaben, stehen sie zusätzlich in `missing`. Bei falschen Werten nennt der Text die möglichen.

```lua
local res = exports.document_tablet:RegisterVehicle({ faction = 'DMV', plate = plate, model = model })
if not res.ok then print('Anmeldung fehlgeschlagen: ' .. res.error) return end
print('Angemeldet unter Nummer ' .. res.vehicle.id)
```

### Fertige Beispiele

**Stempeluhr** an einem Punkt auf der Karte:

```lua
-- server.lua; der Spieler ist am Tablet angemeldet
RegisterNetEvent('stempeluhr:benutzen', function()
    local src = source
    CreateThread(function()
        local an = not exports.document_tablet:IsOnDuty(src)
        local res = an and exports.document_tablet:ClockIn(src) or exports.document_tablet:ClockOut(src)
        TriggerClientEvent('ox_lib:notify', src, { description = res.ok and (an and 'Eingestempelt' or 'Ausgestempelt, ' .. res.duration) or res.error })
    end)
end)
```

**Autohaus** meldet ein verkauftes Fahrzeug an, beim Weiterverkauf reicht derselbe Aufruf mit dem neuen Halter:

```lua
AddEventHandler('autohaus:verkauft', function(spieler, fahrzeug)
    exports.document_tablet:RegisterVehicle({
        faction = 'DMV', plate = fahrzeug.plate, model = fahrzeug.label, color = fahrzeug.color,
        citizen_id = spieler.identifier, name = spieler.name, valid_until = os.date('%Y-%m-%d', os.time() + 180 * 86400),
    })
end)
```

**Flughafen:** Privatflugzeug anmelden, Flug anmelden, starten, landen:

```lua
-- einmal beim Kauf
exports.document_tablet:RegisterVehicle({ faction = 'DMV', class = 'air', plate = 'N-PRIV7', model = 'Mammatus', citizen_id = 'ABC123', name = 'Max Muster' })

-- am Schalter, im Cockpit und nach der Landung
local plan = exports.document_tablet:FileFlight({ faction = 'TAS', registration = 'N-PRIV7', pilot_name = 'Max Muster', from = 'LSIA', to = 'Sandy Shores', persons = 2 })
exports.document_tablet:StartFlight({ id = plan.flight.id })
local ende = exports.document_tablet:EndFlight({ id = plan.flight.id, to = 'Sandy Shores' })
print('Flugzeit: ' .. ende.flight.minutes .. ' Minuten')
```

**Rettungshubschrauber** aus der Flotte. Ohne Anmeldung legt `StartFlight` den Flug selbst an, nach der Landung steht er im Flugbuch:

```lua
exports.document_tablet:RegisterAircraft({ faction = 'TAS', callsign = 'Air Rescue 2', registration = 'N-TAS2', kind = 'Hubschrauber', model = 'Maverick', maintenance_hours = 50 })
exports.document_tablet:StartFlight({ aircraft = 'Air Rescue 2', mission = 'Windenbergung Mount Chiliad' }, source)   -- source = Pilot/in
exports.document_tablet:EndFlight({ aircraft = 'Air Rescue 2', winch_ops = 1 }, source)
```

**Gefängnis:** Einlieferung mit Akteneintrag, Entlassung nach Ablauf:

```lua
exports.document_tablet:CustodyIntake({ faction = 'LSPD', citizen_id = cid, name = name, reason = 'Raub § 7', jail_units = 30, close_wanted = true }, source)
exports.document_tablet:AddRecordEntry({ faction = 'LSPD', citizen_id = cid, title = 'Haftantritt', content = '30 Einheiten, Zelle 4', create = true, first_name = vorname, last_name = nachname }, source)
-- später
exports.document_tablet:ReleaseCustody({ citizen_id = cid, note = 'Haftzeit verbüßt' })
```

**Discord-Bot** stellt jemanden ein (HTTP):

```bash
curl -s -X POST "https://dein-portal.example/integration.php?action=user_create" -H "Authorization: Bearer $SAMS_TOKEN" -H "Content-Type: application/json" \
  -d '{"faction": "LSPD", "name": "Max Muster", "rank": "Officer", "badge": "204", "discord_id": "123456789012345678"}'
```

<!-- aufrufe:anfang – erzeugt aus app/dock_calls.php mit „php bin/sams api-docs“, nicht von Hand ändern -->

### Alle Bereiche

| Bereich | Aufrufe |
|---|---|
| [Allgemeines](#allgemeines) | `ping`, `factions`, `help`, `events` |
| [Dienst: ein- und ausstempeln](#dienst-ein--und-ausstempeln) | `clock_in`, `clock_out`, `duty`, `duty_set`, `duty_times`, `duty_add` |
| [Personal verwalten](#personal-verwalten) | `organisation`, `users`, `user`, `user_create`, `user_update`, `user_rank`, `user_lock`, `user_unlock`, `personnel_add` |
| [Dienstplan](#dienstplan) | `roster`, `shift_save`, `shift_assign`, `shift_delete` |
| [Akten schreiben](#akten-schreiben) | `records`, `record`, `record_save`, `entry_create`, `entry_update`, `entry_delete`, `cases`, `case_create`, `case_update` |
| [Dokumente ausstellen, prüfen, drucken](#dokumente-ausstellen-prüfen-drucken) | `verify`, `documents`, `document_options`, `document_create`, `document_revoke`, `printers`, `document_print` |
| [Rechnungen und Bußgelder](#rechnungen-und-bußgelder) | `invoices`, `invoice_create`, `invoice_status` |
| [Fahrzeuge anmelden](#fahrzeuge-anmelden) | `vehicles`, `vehicle_save`, `vehicle_status` |
| [Flugzeuge und Flüge anmelden](#flugzeuge-und-flüge-anmelden) | `aircraft`, `aircraft_save`, `aircraft_status`, `aircraft_maintenance`, `flights`, `flight_plan`, `flight_start`, `flight_end`, `flight_cancel`, `flight_log`, `flight_book` |
| [Personen, Fahndung, Haft, Asservaten](#personen-fahndung-haft-asservaten) | `person`, `wanted`, `wanted_create`, `wanted_close`, `custody`, `custody_intake`, `custody_update`, `custody_release`, `evidence`, `evidence_create`, `evidence_move` |
| [Lizenzen und Führerscheine](#lizenzen-und-führerscheine) | `licenses`, `license_issue`, `license_status` |
| [Gericht und Gesetze](#gericht-und-gesetze) | `hearings`, `hearing_save`, `hearing_status`, `deadline_create`, `laws` |
| [Behördenanfragen](#behördenanfragen) | `requests`, `request_create`, `request_answer` |
| [Bürgerportal](#bürgerportal) | `appointments`, `appointment_answer`, `applications`, `application_answer` |
| [Geräte, Atemschutz, Tauglichkeit](#geräte-atemschutz-tauglichkeit) | `equipment`, `equipment_save`, `equipment_check`, `breathing`, `breathing_log`, `fitness_add` |
| [Medikamentenbestand](#medikamentenbestand) | `stock`, `stock_move`, `stock_article` |
| [Einsätze und Objekte](#einsätze-und-objekte) | `incidents`, `incident_save`, `joint_create`, `objects`, `object_save` |
| [Meldungen, Aushänge, Nachrichten](#meldungen-aushänge-nachrichten) | `alert`, `announcements`, `announcement_create`, `message_send` |
| [Fälschungen und Systemeinbruch](#fälschungen-und-systemeinbruch) | `forgery_options`, `forgery_create`, `forgery_session`, `forgery_result`, `forgery_skill`, `hack_options`, `hack_session`, `hack_result`, `hack_document`, `hack_entry`, `hack_delete` |

### Allgemeines

Verbindung prüfen, Fraktionen auflisten, Selbstauskunft und Ereignisse abholen.

#### `ping` – Verbindung prüfen

Recht: keins

Antwort: `name, version, time, scopes[], factions[]`

```lua
local res = exports.document_tablet:Call('ping')
```

#### `factions` – Fraktionen und ihre Module

Recht: keins

Antwort: `factions[] {id, code, short, name, kind, modules[]}`

```lua
local res = exports.document_tablet:Call('factions')
```

#### `help` – Selbstauskunft: welche Aufrufe gibt es?

Recht: keins

| Angabe | Bedeutung |
|---|---|
| `call` | nur diesen Aufruf, mit allen Angaben und Beispiel |

Antwort: `calls[] {call, area, title, scope}`; mit `call` auch `params[] {name, required, text}, returns, example`

```lua
local res = exports.document_tablet:Call('help', { call = 'flight_plan' })
```

#### `events` – Ereignisse abholen (siehe Abschnitt 4)

Recht: `events.read`

| Angabe | Bedeutung |
|---|---|
| `since` **(Pflicht)** | zuletzt gelesene Position, `-1` liefert nur die aktuelle |
| `limit` | höchstens so viele (Vorgabe 100) |

Antwort: `last_id, events[]`

```lua
local res = exports.document_tablet:Call('events', { since = -1 })
```

### Dienst: ein- und ausstempeln

Jeder Stempel landet im Dienstzeitbuch, Quelle „Schnittstelle“. Das Konto braucht das Recht „Dienst beginnen/beenden“.

#### `clock_in` – Einstempeln

Recht: `duty.write` · Lua: `ClockIn(data, source?)`

Ist das Konto schon im Dienst, bleibt die laufende Schicht unverändert (`changed: false`).

| Angabe | Bedeutung |
|---|---|
| `user_id` | Konto: ID … |
| `username` | … oder Benutzername |
| `badge` | … oder Dienstnummer |
| `citizen_id` | … oder Bürger-ID |
| `discord_id` | … oder Discord-ID. Ohne Angabe gilt das handelnde Konto. |
| `note` | Vermerk zur Schicht |

Antwort: `user_id, name, on_duty, changed, since`

```lua
local res = exports.document_tablet:Call('clock_in', { citizen_id = 'ABC123' })
```

#### `clock_out` – Ausstempeln

Recht: `duty.write` · Lua: `ClockOut(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `user_id` | Konto: ID … |
| `username` | … oder Benutzername |
| `badge` | … oder Dienstnummer |
| `citizen_id` | … oder Bürger-ID |
| `discord_id` | … oder Discord-ID. Ohne Angabe gilt das handelnde Konto. |
| `note` | Vermerk zur Schicht |

Antwort: `user_id, name, on_duty, changed, seconds, duration`

```lua
local res = exports.document_tablet:Call('clock_out', { citizen_id = 'ABC123' })
```

#### `duty` – Wer ist im Dienst?

Recht: `duty.read`

| Angabe | Bedeutung |
|---|---|
| `faction` | nur diese Fraktion |

Antwort: `count, on_duty[] {user_id, name, badge, rank, faction, since, seconds, fms}`

```lua
local res = exports.document_tablet:Call('duty', { faction = 'LSPD' })
```

#### `duty_set` – Dienst an oder aus (Kurzform für beide)

Recht: `duty.write`

| Angabe | Bedeutung |
|---|---|
| `user_id` | Konto: ID … |
| `username` | … oder Benutzername |
| `discord_id` | … oder Discord-ID |
| `on` **(Pflicht)** | `true` = im Dienst |

Antwort: `user_id, on_duty, since`

```lua
local res = exports.document_tablet:Call('duty_set', { username = 'm.muster', on = true })
```

#### `duty_times` – Dienstzeiten auswerten

Recht: `duty.read` · Lua: `GetDutyTimes(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `user_id` | Konto: ID … |
| `username` | … oder Benutzername |
| `badge` | … oder Dienstnummer |
| `citizen_id` | … oder Bürger-ID |
| `discord_id` | … oder Discord-ID. Ohne Angabe gilt das handelnde Konto. |
| `faction` | alle Konten dieser Fraktion |
| `from` | ab Datum (Vorgabe Montag dieser Woche) |
| `to` | bis Datum (Vorgabe heute) |

Antwort: `from, to, totals[] {user_id, name, badge, rank, seconds, duration}`; bei einem Konto auch `sessions[]`

```lua
local res = exports.document_tablet:Call('duty_times', { faction = 'LSPD', from = '2026-01-01', to = '2026-01-31' })
```

#### `duty_add` – Dienstzeit nachtragen

Recht: `duty.write` · Lua: `AddDutyTime(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `user_id` | Konto: ID … |
| `username` | … oder Benutzername |
| `badge` | … oder Dienstnummer |
| `citizen_id` | … oder Bürger-ID |
| `discord_id` | … oder Discord-ID. Ohne Angabe gilt das handelnde Konto. |
| `started_at` **(Pflicht)** | Beginn |
| `ended_at` **(Pflicht)** | Ende |
| `note` | Vermerk |

Antwort: `id, user_id, seconds`

```lua
local res = exports.document_tablet:Call('duty_add', { badge = '204', started_at = '2026-01-05 18:00', ended_at = '2026-01-05 22:30', note = 'Serverabsturz' })
```

### Personal verwalten

Konten, Ränge, Abteilungen, Qualifikationen und Personalakte. Hauptadministratoren lassen sich nie über die Schnittstelle ändern. Ränge, die selbst Konten oder das System verwalten (`protected: true` in `organisation`), vergibt nur ein Mensch im Portal oder am Tablet.

#### `organisation` – Ränge, Abteilungen und Qualifikationen

Recht: `users.read` · Lua: `GetOrganisation(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `faction` | Fraktion (ID, Code oder Kürzel) |

Antwort: `factions[] {…, ranks[] {id, name, short, level, protected}, departments[], qualifications[]}`

```lua
local res = exports.document_tablet:Call('organisation', { faction = 'LSPD' })
```

#### `users` – Personalliste

Recht: `users.read` · Lua: `GetStaff(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `faction` | nur diese Fraktion |
| `limit` | höchstens so viele Treffer |
| `q` | Name, Benutzername oder Dienstnummer |
| `rank` | Rang (ID, Kürzel oder Name) |
| `inactive` | `true` = auch gesperrte Konten |

Antwort: `users[] {user_id, username, name, badge, rank, departments[], qualifications[], citizen_id, discord_id, active, on_duty}`

```lua
local res = exports.document_tablet:Call('users', { faction = 'LSPD', rank = 'Sergeant' })
```

#### `user` – Ein Konto

Recht: `users.read` · Lua: `GetAccount(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `user_id` | Konto: ID … |
| `username` | … oder Benutzername |
| `badge` | … oder Dienstnummer |
| `citizen_id` | … oder Bürger-ID |
| `discord_id` | … oder Discord-ID. Ohne Angabe gilt das handelnde Konto. |

Antwort: `user {…}` wie bei `users`

```lua
local res = exports.document_tablet:Call('user', { discord_id = '123456789012345678' })
```

#### `user_create` – Konto anlegen (Einstellung)

Recht: `users.write` · Lua: `CreateUser(data, source?)`

Das Startpasswort steht nur in dieser einen Antwort. Beim ersten Anmelden muss es geändert werden.

| Angabe | Bedeutung |
|---|---|
| `faction` | Fraktion (ID, Code oder Kürzel) |
| `name` **(Pflicht)** | Vor- und Nachname |
| `rank` **(Pflicht)** | Rang (ID, Kürzel oder Name) |
| `username` | Benutzername; ohne Angabe aus dem Namen gebildet |
| `badge` | Dienstnummer |
| `title` | Titel, z. B. Dr. med. |
| `citizen_id` | Bürger-ID |
| `discord_id` | Discord-ID |
| `phone` | Telefon |
| `departments` | Liste von Abteilungen |
| `qualifications` | Liste von Qualifikationen |

Antwort: `user {…}, username, password`

```lua
local res = exports.document_tablet:Call('user_create', { faction = 'LSPD', name = 'Max Muster', rank = 'Officer', badge = '204', citizen_id = 'ABC123' })
```

#### `user_update` – Konto ändern

Recht: `users.write` · Lua: `UpdateUser(data, source?)`

`departments` und `qualifications` ersetzen die ganze Liste. `add_qualifications` ergänzt nur. Neue Ränge und Qualifikationen stehen automatisch in der Personalakte.

| Angabe | Bedeutung |
|---|---|
| `user_id` | Konto: ID … |
| `username` | … oder Benutzername |
| `badge` | … oder Dienstnummer |
| `citizen_id` | … oder Bürger-ID |
| `discord_id` | … oder Discord-ID. Ohne Angabe gilt das handelnde Konto. |
| `set` **(Pflicht)** | Tabelle mit neuen Werten: `name, title, badge, phone, citizen_id, discord_id, doctor_number, username, rank, departments[], qualifications[], add_qualifications[]` |

Antwort: `changed, user {…}`

```lua
local res = exports.document_tablet:Call('user_update', { badge = '204', set = { badge = '118', add_qualifications = { 'Erste Hilfe' } } })
```

#### `user_rank` – Befördern oder zurückstufen

Recht: `users.write` · Lua: `SetRank(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `user_id` | Konto: ID … |
| `username` | … oder Benutzername |
| `badge` | … oder Dienstnummer |
| `citizen_id` | … oder Bürger-ID |
| `discord_id` | … oder Discord-ID. Ohne Angabe gilt das handelnde Konto. |
| `rank` | neuer Rang (ID, Kürzel oder Name) |
| `step` | oder Stufen: `1` = befördern, `-1` = zurückstufen |

Antwort: `changed, user {…}`

```lua
local res = exports.document_tablet:Call('user_rank', { citizen_id = 'ABC123', step = 1 })
```

#### `user_lock` – Konto sperren (z. B. Entlassung)

Recht: `users.write` · Lua: `LockUser(data, source?)`

Beendet laufenden Dienst und alle Sitzungen.

| Angabe | Bedeutung |
|---|---|
| `user_id` | Konto: ID … |
| `username` | … oder Benutzername |
| `badge` | … oder Dienstnummer |
| `citizen_id` | … oder Bürger-ID |
| `discord_id` | … oder Discord-ID. Ohne Angabe gilt das handelnde Konto. |
| `reason` **(Pflicht)** | Grund |

Antwort: `user_id, active`

```lua
local res = exports.document_tablet:Call('user_lock', { username = 'm.muster', reason = 'Kündigung' })
```

#### `user_unlock` – Konto entsperren

Recht: `users.write` · Lua: `UnlockUser(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `user_id` | Konto: ID … |
| `username` | … oder Benutzername |
| `badge` | … oder Dienstnummer |
| `citizen_id` | … oder Bürger-ID |
| `discord_id` | … oder Discord-ID. Ohne Angabe gilt das handelnde Konto. |

Antwort: `user_id, active`

```lua
local res = exports.document_tablet:Call('user_unlock', { username = 'm.muster' })
```

#### `personnel_add` – Eintrag in die Personalakte

Recht: `users.write` · Lua: `AddPersonnelEntry(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `user_id` | Konto: ID … |
| `username` | … oder Benutzername |
| `badge` | … oder Dienstnummer |
| `citizen_id` | … oder Bürger-ID |
| `discord_id` | … oder Discord-ID. Ohne Angabe gilt das handelnde Konto. |
| `title` **(Pflicht)** | Überschrift |
| `text` | Text |
| `kind` | Art des Eintrags (Vorgabe `note`); mögliche Werte nennt die Fehlermeldung |
| `date` | Datum |
| `confidential` | `true` = vertraulich |

Antwort: `user_id, kind`

```lua
local res = exports.document_tablet:Call('personnel_add', { badge = '204', title = 'Schießtraining bestanden', text = '48 von 50 Treffern' })
```

### Dienstplan

Schichten planen und Personal einteilen. Betroffene bekommen eine Benachrichtigung.

#### `roster` – Schichten ansehen

Recht: `roster.read` · Lua: `GetRoster(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `faction` | Fraktion (ID, Code oder Kürzel) |
| `from` | ab Datum (Vorgabe heute) |
| `to` | bis Datum (Vorgabe 7 Tage) |

Antwort: `shifts[] {id, title, department, starts_at, ends_at, min_staff, max_staff, staff[]}`

```lua
local res = exports.document_tablet:Call('roster', { faction = 'LSFD' })
```

#### `shift_save` – Schicht anlegen oder ändern

Recht: `roster.write` · Lua: `SaveShift(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `id` | vorhandene Schicht ändern |
| `faction` | Fraktion (ID, Code oder Kürzel) |
| `starts_at` | Beginn (beim Anlegen Pflicht) |
| `ends_at` | Ende (beim Anlegen Pflicht) |
| `title` | Bezeichnung |
| `department` | Abteilung |
| `min_staff` | Mindestbesetzung |
| `max_staff` | Plätze (0 = unbegrenzt) |
| `note` | Hinweis |

Antwort: `id, created`

```lua
local res = exports.document_tablet:Call('shift_save', { faction = 'LSFD', title = 'Nachtwache', starts_at = '2026-01-10 20:00', ends_at = '2026-01-11 02:00', min_staff = 3 })
```

#### `shift_assign` – In eine Schicht ein- oder austragen

Recht: `roster.write` · Lua: `AssignShift(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `id` **(Pflicht)** | Schicht |
| `user_id` | Konto: ID … |
| `username` | … oder Benutzername |
| `badge` | … oder Dienstnummer |
| `citizen_id` | … oder Bürger-ID |
| `discord_id` | … oder Discord-ID. Ohne Angabe gilt das handelnde Konto. |
| `on` | `false` = austragen (Vorgabe eintragen) |

Antwort: `shift {…}`

```lua
local res = exports.document_tablet:Call('shift_assign', { id = 12, badge = '204' })
```

#### `shift_delete` – Schicht löschen

Recht: `roster.write` · Lua: `DeleteShift(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `id` **(Pflicht)** | Schicht |

Antwort: `id`

```lua
local res = exports.document_tablet:Call('shift_delete', { id = 12 })
```

### Akten schreiben

Akten, Einträge und Vorgänge. Schreiben geht bei allen Fraktionen, auch beim Rettungsdienst. Lesen geht nie bei Rettungsdienst und Kanzleien. Vertrauliche Einträge und Einträge einzelner Abteilungen gibt die Schnittstelle nicht heraus.

#### `records` – Akten suchen

Recht: `records.read` · Lua: `FindRecords(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `q` | Name, Telefon oder Bürger-ID |
| `citizen_id` | genau diese Bürger-ID |
| `archived` | `true` = auch archivierte |
| `faction` | nur diese Fraktion |
| `limit` | höchstens so viele Treffer |

Antwort: `records[] {record_id, person, citizen_id, dob, phone, address, flags, extra, faction_id, url}`

```lua
local res = exports.document_tablet:Call('records', { q = 'Muster', faction = 'LSPD' })
```

#### `record` – Akte mit Einträgen und Vorgängen lesen

Recht: `records.read` · Lua: `GetRecord(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `citizen_id` | Bürger-ID der Akte |
| `record_id` | oder die Akten-ID |
| `faction` | Fraktion der Akte |
| `limit` | Zahl der Einträge (Vorgabe 20) |

Antwort: `record {…}, entries[] {id, type, title, content, occurred_at, author, case_id}, cases[]`

```lua
local res = exports.document_tablet:Call('record', { faction = 'LSPD', citizen_id = 'ABC123' })
```

#### `record_save` – Akte anlegen oder ändern

Recht: `records.write` · Lua: `SaveRecord(data, source?)`

Gibt es zur Bürger-ID schon eine Akte, werden nur die mitgesendeten Felder geändert. So kann ein Skript beim Erstellen eines Charakters immer denselben Aufruf nutzen.

| Angabe | Bedeutung |
|---|---|
| `citizen_id` | Bürger-ID der Akte |
| `record_id` | oder die Akten-ID |
| `faction` | Fraktion der Akte |
| `first_name` | Vorname (beim Anlegen Pflicht) |
| `last_name` | Nachname (beim Anlegen Pflicht) |
| `dob` | Geburtsdatum |
| `gender` | `m`, `w` oder `d` |
| `phone` | Telefon |
| `address` | Adresse |
| `occupation` | Beruf |
| `employer` | Arbeitgeber |
| `flags` | Warnhinweise |
| `notes` | Notizen |
| `extra` | Zusatzfelder der Fraktionsart, z. B. `{ aliases, gang, license_driver }` |
| `blood_type` | medizinisch, ebenso `allergies, conditions, medication, height, weight, organ_donor, living_will, emergency_contact, insurance, insurance_number` |
| `deceased_at` | Sterbedatum |

Antwort: `record_id, created`

```lua
local res = exports.document_tablet:Call('record_save', { faction = 'LSPD', citizen_id = 'ABC123', first_name = 'Max', last_name = 'Muster', dob = '1990-04-12', phone = '555-0142' })
```

#### `entry_create` – Akteneintrag schreiben

Recht: `entries.write`

| Angabe | Bedeutung |
|---|---|
| `faction` | Fraktion (ID, Code oder Kürzel) |
| `citizen_id` **(Pflicht)** | Bürger-ID der Akte |
| `title` **(Pflicht)** | Überschrift |
| `content` | Text |
| `type` | Eintragsart der Fraktion, sonst „Sonstiges“ |
| `occurred_at` | Zeitpunkt (Vorgabe jetzt) |
| `case` | Vorgang (Nummer oder ID) |
| `confidential` | `true` = vertraulich |
| `create` | `true` = fehlende Akte anlegen, dann auch `first_name, last_name, dob, sex` |

Antwort: `entry_id, record_id, record_created, type`

```lua
local res = exports.document_tablet:Call('entry_create', { faction = 'LSPD', citizen_id = 'ABC123', type = 'Verkehrskontrolle', title = 'Geschwindigkeit 82 bei 50', content = 'Blitzer Vespucci Blvd', create = true, first_name = 'Max', last_name = 'Muster' })
```

#### `entry_update` – Akteneintrag ändern oder ergänzen

Recht: `entries.write` · Lua: `UpdateRecordEntry(data, source?)`

Skripte ändern und löschen nur Einträge, die ein Skript angelegt hat. Ein Konto ändert seine eigenen, mit dem Recht „Einträge anderer bearbeiten“ alle.

| Angabe | Bedeutung |
|---|---|
| `entry_id` **(Pflicht)** | Eintrag |
| `title` | neue Überschrift |
| `content` | neuer Text |
| `append` | `true` = `content` anhängen statt ersetzen |
| `type` | Eintragsart |
| `confidential` | vertraulich ja/nein |

Antwort: `entry_id, record_id`

```lua
local res = exports.document_tablet:Call('entry_update', { entry_id = 88, content = 'Bußgeld bezahlt.', append = true })
```

#### `entry_delete` – Akteneintrag löschen

Recht: `entries.write` · Lua: `RemoveRecordEntry(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `entry_id` **(Pflicht)** | Eintrag |

Antwort: `entry_id, record_id`

```lua
local res = exports.document_tablet:Call('entry_delete', { entry_id = 88 })
```

#### `cases` – Vorgänge (Fallakten) suchen

Recht: `records.read` · Lua: `GetCases(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `status` | `open` oder `closed` |
| `citizen_id` | nur zu dieser Person |
| `record_id` | nur zu dieser Akte |
| `number` | Vorgangsnummer |
| `faction` | nur diese Fraktion |
| `limit` | höchstens so viele Treffer |

Antwort: `cases[] {id, number, status, title, kind, incident_at, location, person, citizen_id, record_id}`

```lua
local res = exports.document_tablet:Call('cases', { faction = 'LSPD', status = 'open' })
```

#### `case_create` – Vorgang anlegen

Recht: `records.write` · Lua: `CreateCase(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `citizen_id` | Bürger-ID der Akte |
| `record_id` | oder die Akten-ID |
| `faction` | Fraktion der Akte |
| `title` **(Pflicht)** | Bezeichnung |
| `kind` | `notfall`, `ambulant`, `stationaer`, `gutachten`, `psych` oder `sonstiges` |
| `incident_at` | Zeitpunkt (Vorgabe jetzt) |
| `location` | Ort |
| `incident` | Sachverhalt |
| `diagnosis` | Diagnose bzw. rechtliche Würdigung |
| `summary` | Zusammenfassung |
| `department` | Abteilung |

Antwort: `id, number, record_id`

```lua
local res = exports.document_tablet:Call('case_create', { faction = 'LSPD', citizen_id = 'ABC123', title = 'Einbruch Juwelier Vangelico', location = 'Rockford Hills' })
```

#### `case_update` – Vorgang ändern, abschließen, wieder öffnen

Recht: `records.write` · Lua: `UpdateCase(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `id` | Vorgang … |
| `number` | … oder Vorgangsnummer |
| `status` | `closed` = abschließen, `open` = wieder öffnen |
| `title` | sowie alle Felder von `case_create` |

Antwort: `id, number, status`

```lua
local res = exports.document_tablet:Call('case_update', { id = 31, status = 'closed', summary = 'Täter gefasst' })
```

### Dokumente ausstellen, prüfen, drucken

Ein Dokument braucht immer eine ausstellende Person: den Spieler am Tablet (`source`) oder ein Konto über `as`. Ihr Rang muss die Dokumentart ausstellen dürfen.

#### `verify` – Echtheit prüfen

Recht: `documents.read`

| Angabe | Bedeutung |
|---|---|
| `code` **(Pflicht)** | Prüfcode vom Dokument |

Antwort: `found, status, expired, type, number, issued_at, valid_until, issuer, patient, url`

```lua
local res = exports.document_tablet:Call('verify', { code = 'ABCD1234' })
```

#### `documents` – Dokumente einer Person (nur Eckdaten)

Recht: `documents.read`

| Angabe | Bedeutung |
|---|---|
| `citizen_id` **(Pflicht)** | Bürger-ID |
| `limit` | höchstens so viele |

Antwort: `documents[] {id, type, title, number, status, issued_at, valid_until, verify_url, faction}`

```lua
local res = exports.document_tablet:Call('documents', { citizen_id = 'ABC123' })
```

#### `document_options` – Dokumentarten und Felder

Recht: `documents.write` · Lua: `GetDocumentOptions(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `faction` | Fraktion (ID, Code oder Kürzel) |
| `type` | eine Dokumentart mit allen Feldern |

Antwort: `types[] {type, title, category, person}`; mit `type` stattdessen `person, fields[] {name, label, type, required, options, columns}`

```lua
local res = exports.document_tablet:Call('document_options', { faction = 'LSPD', type = 'pd_strafzettel' })
```

#### `document_create` – Dokument ausstellen

Recht: `documents.write` · Lua: `IssueDocument(data, source?)`

Es gelten alle Regeln des Portals: Pflichtfelder, Gebührenordnung, gesperrte Lizenzen. Braucht der Rang eine Freigabe, entsteht ein Entwurf (`pending: true`), den die Leitung im Portal gegenzeichnet.

| Angabe | Bedeutung |
|---|---|
| `faction` | Fraktion (ID, Code oder Kürzel) |
| `type` **(Pflicht)** | Dokumentart |
| `as` | ausstellendes Konto; entfällt mit `source` |
| `fields` | Tabelle Feldname → Wert. Fehlende Felder bekommen die Vorgabe des Formulars. |
| `citizen_id` | Person, zu der es eine Akte gibt … |
| `record_id` | … oder die Akten-ID |
| `employee` | bei Personaldokumenten: betroffenes Konto |
| `case` | Vorgang |
| `printer` | gleich drucken: Drucker (ID oder Name) |
| `copies` | Exemplare 1–5 |

Antwort: `pending, id, number, title, verify_code, verify_url, valid_until, print?`; bei Freigabepflicht `pending, draft_id`

```lua
local res = exports.document_tablet:Call('document_create', { faction = 'SAMS', type = 'schreiben', as = 'm.muster', citizen_id = 'ABC123', fields = { subject = 'Bescheinigung', body = 'Hiermit bestätigen wir …' } })
```

#### `document_revoke` – Dokument stornieren

Recht: `documents.write` · Lua: `RevokeDocument(data, source?)`

Zieht auch die Folgen zurück: Fahndung aus einem Haftbefehl, offene Rechnung im Spiel, Tauglichkeit.

| Angabe | Bedeutung |
|---|---|
| `document_id` | Dokument … |
| `number` | … oder Dokumentnummer |
| `code` | … oder Prüfcode |
| `reason` **(Pflicht)** | Grund |

Antwort: `id, number, status`

```lua
local res = exports.document_tablet:Call('document_revoke', { number = 'LSPD-RE-2026-00042', reason = 'Falsche Person' })
```

#### `printers` – Drucker

Recht: `documents.write` · Lua: `GetPrinters(data, source?)`

Im Spiel nur die Drucker dieses Servers, über HTTP alle.

| Angabe | Bedeutung |
|---|---|
| `faction` | Fraktion (ID, Code oder Kürzel) |

Antwort: `printers[] {id, name, location, server, faction_id}`

```lua
local res = exports.document_tablet:Call('printers', { faction = 'LSPD' })
```

#### `document_print` – Dokument an einem Drucker ausgeben

Recht: `documents.write` · Lua: `PrintDocument(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `document_id` | Dokument … |
| `number` | … oder Dokumentnummer |
| `code` | … oder Prüfcode |
| `printer` **(Pflicht)** | Drucker (ID oder Name) |
| `copies` | Exemplare 1–5 |
| `variant` | Ausfertigung, z. B. bei der Arbeitsunfähigkeit `arbeitgeber` |

Antwort: `job_id, printer, copies`

```lua
local res = exports.document_tablet:Call('document_print', { document_id = 512, printer = 'Empfang' })
```

### Rechnungen und Bußgelder

Rechnungen heißen je nach Fraktion Rechnung, Bußgeldbescheid, Kostenbescheid oder Gebührenbescheid. Es gilt die Gebührenordnung der Fraktion.

#### `invoices` – Rechnungen ansehen

Recht: `invoices.read` · Lua: `GetInvoices(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `pay_status` | `open`, `paid` oder `dunned` |
| `citizen_id` | nur zu dieser Person |
| `faction` | nur diese Fraktion |
| `limit` | höchstens so viele Treffer |

Antwort: `invoices[] {id, number, amount, pay_status, person, citizen_id, issued_at, paid_at}, sum`

```lua
local res = exports.document_tablet:Call('invoices', { citizen_id = 'ABC123', pay_status = 'open' })
```

#### `invoice_create` – Rechnung oder Bußgeld ausstellen

Recht: `invoices.write` · Lua: `CreateInvoice(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `faction` | Fraktion (ID, Code oder Kürzel) |
| `as` | ausstellendes Konto; entfällt mit `source` |
| `citizen_id` | Empfänger |
| `name` | Name, falls es keine Akte gibt |
| `items` **(Pflicht)** | Liste `{ text, qty, price, reason }`. `price` entfällt, wenn die Leistung in der Gebührenordnung steht. Abweichende Preise und freie Positionen brauchen `reason`. |
| `due_days` | Zahlungsziel in Tagen |
| `tax` | Steuersatz in Prozent |
| `note` | Hinweis |
| `paid` | `true` = bereits bezahlt |
| `send` | `true` = gleich ins Spiel senden, der Spieler kann dort bezahlen |

Antwort: `id, number, amount, pay_status, verify_url, sent, bill_id` oder `send_error`

```lua
local res = exports.document_tablet:Call('invoice_create', { faction = 'LSPD', as = 'm.muster', citizen_id = 'ABC123', items = { { text = 'Geschwindigkeitsüberschreitung', price = 350, reason = 'Blitzer, 82 bei 50' } }, send = true })
```

#### `invoice_status` – Bezahlt, offen oder gemahnt setzen

Recht: `invoices.write` · Lua: `SetInvoiceStatus(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `document_id` | Rechnung … |
| `number` | … oder Rechnungsnummer |
| `pay_status` **(Pflicht)** | `paid`, `open` oder `dunned` (nächste Mahnstufe) |
| `note` | Vermerk |

Antwort: `id, number, amount, pay_status, dunning_level`

```lua
local res = exports.document_tablet:Call('invoice_status', { number = 'LSPD-RE-2026-00042', pay_status = 'paid' })
```

### Fahrzeuge anmelden

Das Fahrzeugregister (Polizei, DMV) führt Autos, Boote, Anhänger und private Flugzeuge. Die Fraktion braucht das Modul „Fahrzeugregister“.

#### `vehicles` – Fahrzeuge suchen

Recht: `vehicles.read` · Lua: `GetVehicles(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `plate` | Kennzeichen |
| `citizen_id` | Halter/in |
| `status` | `registered`, `deregistered`, `stolen` oder `seized` |
| `class` | `land`, `air`, `water` oder `trailer` |
| `q` | Freitext |
| `faction` | nur diese Fraktion |
| `limit` | höchstens so viele Treffer |

Antwort: `vehicles[] {id, plate, class, model, color, vin, owner, owner_citizen_id, status, valid_until, expired}`

```lua
local res = exports.document_tablet:Call('vehicles', { citizen_id = 'ABC123' })
```

#### `vehicle_save` – Fahrzeug anmelden oder ändern

Recht: `vehicles.write` · Lua: `RegisterVehicle(data, source?)`

Ist das Kennzeichen schon angemeldet, werden nur die mitgesendeten Felder geändert, z. B. der Halter beim Verkauf. Ein Autohaus kann also immer denselben Aufruf nutzen.

| Angabe | Bedeutung |
|---|---|
| `faction` | Fraktion (ID, Code oder Kürzel) |
| `plate` | Kennzeichen bzw. Kennung |
| `id` | oder vorhandenes Fahrzeug |
| `class` | `land` (Vorgabe), `air`, `water` oder `trailer` |
| `model` | Modell |
| `color` | Farbe |
| `vin` | Fahrgestellnummer |
| `citizen_id` | Halter/in: Bürger-ID |
| `name` | Halter/in: Name |
| `valid_until` | Zulassung bis |
| `status` | Status |
| `notes` | Notizen |
| `new_plate` | neues Kennzeichen (Umkennzeichnung) |

Antwort: `created, vehicle {…}`

```lua
local res = exports.document_tablet:Call('vehicle_save', { faction = 'DMV', plate = 'LS 204 XY', model = 'Bravado Buffalo', color = 'schwarz', citizen_id = 'ABC123', name = 'Max Muster', valid_until = '2027-01-31' })
```

#### `vehicle_status` – Abmelden, gestohlen oder beschlagnahmt melden

Recht: `vehicles.write` · Lua: `SetVehicleStatus(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `plate` | Kennzeichen … |
| `id` | … oder Fahrzeug |
| `status` **(Pflicht)** | `registered`, `deregistered`, `stolen` oder `seized` |
| `note` | Vermerk |
| `faction` | Fraktion (ID, Code oder Kürzel) |

Antwort: `vehicle {…}`

```lua
local res = exports.document_tablet:Call('vehicle_status', { plate = 'LS 204 XY', status = 'stolen', note = 'Anzeige vom Halter' })
```

### Flugzeuge und Flüge anmelden

Zwei Dinge gehören zusammen:

- **Luftfahrzeuge der Flotte** (`aircraft…`) mit Betriebsstunden und Wartung.
- **Flüge** (`flight…`): anmelden → starten → landen. Nach der Landung steht der Flug eines Flottenflugzeugs automatisch im Flugbuch, die Betriebszeit läuft mit.

Auch private Maschinen können einen Flug anmelden, dann genügt `registration`. Das Flugzeug selbst meldet man mit `vehicle_save` und `class = 'air'` im Fahrzeugregister an. Die Fraktion braucht das Modul „Flugbuch“.

#### `aircraft` – Luftfahrzeuge der Flotte

Recht: `flights.read` · Lua: `GetAircraft(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `faction` | Fraktion (ID, Code oder Kürzel) |
| `inactive` | `true` = auch außer Betrieb genommene |

Antwort: `aircraft[] {id, callsign, registration, kind, model, status, hours_total, maintenance_at_hours, maintenance_due, airborne}`

```lua
local res = exports.document_tablet:Call('aircraft', { faction = 'TAS' })
```

#### `aircraft_save` – Flugzeug oder Hubschrauber anmelden, ändern

Recht: `flights.write` · Lua: `RegisterAircraft(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `faction` | Fraktion (ID, Code oder Kürzel) |
| `callsign` | Rufname (beim Anmelden Pflicht) |
| `registration` | Kennung |
| `id` | oder vorhandenes Luftfahrzeug |
| `kind` | `Hubschrauber`, `Flugzeug` oder `Drohne` |
| `model` | Muster |
| `hours_total` | bisherige Betriebsstunden |
| `maintenance_hours` | Wartung alle … Stunden (0 = keine) |
| `status` | `ok`, `maintenance` oder `defect` |
| `notes` | Notizen |
| `active` | `false` = außer Betrieb nehmen |

Antwort: `created, aircraft {…}`

```lua
local res = exports.document_tablet:Call('aircraft_save', { faction = 'TAS', callsign = 'Air Rescue 2', registration = 'N-TAS2', kind = 'Flugzeug', model = 'Mammatus', maintenance_hours = 50 })
```

#### `aircraft_status` – Einsatzbereit, in Wartung oder außer Dienst

Recht: `flights.write` · Lua: `SetAircraftStatus(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `aircraft` | Rufname oder Kennung … |
| `id` | … oder Luftfahrzeug |
| `status` **(Pflicht)** | `ok`, `maintenance` oder `defect` |
| `note` | Vermerk |
| `faction` | Fraktion (ID, Code oder Kürzel) |

Antwort: `aircraft {…}`

```lua
local res = exports.document_tablet:Call('aircraft_status', { aircraft = 'N-TAS2', status = 'defect', note = 'Triebwerk' })
```

#### `aircraft_maintenance` – Wartung durchgeführt

Recht: `flights.write` · Lua: `AircraftMaintenance(data, source?)`

Setzt den Status auf einsatzbereit und die nächste Wartung nach dem Intervall.

| Angabe | Bedeutung |
|---|---|
| `aircraft` | Rufname oder Kennung … |
| `id` | … oder Luftfahrzeug |
| `faction` | Fraktion (ID, Code oder Kürzel) |

Antwort: `aircraft {…}`

```lua
local res = exports.document_tablet:Call('aircraft_maintenance', { aircraft = 'N-TAS2' })
```

#### `flights` – Angemeldete Flüge

Recht: `flights.read` · Lua: `GetFlights(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `status` | `open` (Vorgabe: angemeldet und in der Luft), `planned`, `active`, `landed`, `cancelled` oder `all` |
| `q` | Rufname, Kennung, Pilot oder Auftrag |
| `faction` | nur diese Fraktion |
| `limit` | höchstens so viele Treffer |

Antwort: `flights[] {id, status, callsign, registration, pilot, crew, persons, mission, from, to, departure_at, started_at, ended_at, minutes}`

```lua
local res = exports.document_tablet:Call('flights', { status = 'active' })
```

#### `flight_plan` – Flug anmelden

Recht: `flights.write` · Lua: `FileFlight(data, source?)`

Je Luftfahrzeug ist nur ein offener Flug möglich. Defekte Maschinen und Maschinen in Wartung bekommen keinen Flugplan. Mit `source` ist der Spieler automatisch Pilot.

| Angabe | Bedeutung |
|---|---|
| `faction` | Fraktion (ID, Code oder Kürzel) |
| `aircraft` | Luftfahrzeug der Flotte (Rufname oder Kennung) … |
| `registration` | … oder beliebige Kennung, auch privat |
| `callsign` | Rufname bei privaten Maschinen |
| `pilot` | Pilot/in: Konto (Benutzername, Dienstnummer, ID) |
| `pilot_name` | oder Name bei Zivilisten |
| `pilot_citizen_id` | Bürger-ID |
| `from` | Start |
| `to` | Ziel |
| `departure_at` | geplanter Abflug |
| `mission` | Auftrag |
| `crew` | Besatzung |
| `persons` | Personen an Bord |
| `note` | Hinweis |

Antwort: `flight {…}`

```lua
local res = exports.document_tablet:Call('flight_plan', { faction = 'TAS', registration = 'N-PRIV7', pilot_name = 'Max Muster', from = 'LSIA', to = 'Sandy Shores', departure_at = '2026-01-10 19:30', persons = 2 })
```

#### `flight_start` – Flug starten

Recht: `flights.write` · Lua: `StartFlight(data, source?)`

Ohne Anmeldung wird der Flug angelegt und sofort gestartet. Dann gelten zusätzlich alle Felder von `flight_plan`.

| Angabe | Bedeutung |
|---|---|
| `id` | angemeldeter Flug … |
| `aircraft` | … oder Rufname bzw. Kennung |
| `registration` | … oder private Kennung |
| `faction` | Fraktion (ID, Code oder Kürzel) |

Antwort: `flight {…}`

```lua
local res = exports.document_tablet:Call('flight_start', { aircraft = 'N-TAS2' })
```

#### `flight_end` – Flug beenden (Landung)

Recht: `flights.write` · Lua: `EndFlight(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `id` | Flug … |
| `aircraft` | … oder Rufname bzw. Kennung |
| `registration` | … oder private Kennung |
| `to` | tatsächlicher Landeort |
| `minutes` | Flugzeit; ohne Angabe aus Start und Landung berechnet |
| `landings` | Landungen (Vorgabe 1) |
| `winch_ops` | Windeneinsätze |
| `note` | Vermerk |
| `faction` | Fraktion (ID, Code oder Kürzel) |

Antwort: `flight {…}, logged` (`true` = steht im Flugbuch)

```lua
local res = exports.document_tablet:Call('flight_end', { aircraft = 'N-TAS2', to = 'LSIA' })
```

#### `flight_cancel` – Flug absagen

Recht: `flights.write` · Lua: `CancelFlight(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `id` | Flug … |
| `aircraft` | … oder Rufname bzw. Kennung |
| `registration` | … oder private Kennung |
| `note` | Grund |
| `faction` | Fraktion (ID, Code oder Kürzel) |

Antwort: `id`

```lua
local res = exports.document_tablet:Call('flight_cancel', { id = 7, note = 'Wetter' })
```

#### `flight_log` – Flug im Flugbuch nachtragen

Recht: `flights.write` · Lua: `LogFlight(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `aircraft` | Rufname oder Kennung … |
| `aircraft_id` | … oder Luftfahrzeug |
| `minutes` **(Pflicht)** | Flugzeit |
| `date` | Datum (Vorgabe heute) |
| `pilot` | Pilot/in: Konto |
| `crew` | Besatzung |
| `mission` | Auftrag |
| `from` | Start |
| `to` | Landung |
| `landings` | Landungen |
| `winch_ops` | Windeneinsätze |
| `faction` | Fraktion (ID, Code oder Kürzel) |

Antwort: `id, aircraft {…}`

```lua
local res = exports.document_tablet:Call('flight_log', { aircraft = 'N-TAS2', minutes = 45, mission = 'Suche Mount Chiliad', winch_ops = 1 })
```

#### `flight_book` – Flugbuch lesen

Recht: `flights.read` · Lua: `GetFlightBook(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `aircraft` | nur dieses Luftfahrzeug |
| `from` | ab Datum |
| `to` | bis Datum |
| `faction` | nur diese Fraktion |
| `limit` | höchstens so viele Treffer |

Antwort: `entries[] {id, date, callsign, registration, pilot, crew, mission, from, to, minutes, winch_ops, landings}`

```lua
local res = exports.document_tablet:Call('flight_book', { aircraft = 'N-TAS2', limit = 20 })
```

### Personen, Fahndung, Haft, Asservaten

#### `person` – Personenabfrage

Recht: `persons.read`

| Angabe | Bedeutung |
|---|---|
| `citizen_id` **(Pflicht)** | Bürger-ID |

Antwort: `wanted, warrant, danger, license_driver, license_weapon, permits[], licenses[], name, dob, records[]` (ohne Rettungsdienst)

```lua
local res = exports.document_tablet:Call('person', { citizen_id = 'ABC123' })
```

#### `wanted` – Fahndung und Kennzeichen abfragen

Recht: `wanted.read`

| Angabe | Bedeutung |
|---|---|
| `citizen_id` | Bürger-ID |
| `plate` | und/oder Kennzeichen |

Antwort: `wanted, entries[], registry[], flagged[]`

```lua
local res = exports.document_tablet:Call('wanted', { plate = 'LS 204 XY' })
```

#### `wanted_create` – Fahndung ausschreiben

Recht: `wanted.write`

| Angabe | Bedeutung |
|---|---|
| `faction` | Fraktion (ID, Code oder Kürzel) |
| `kind` | `person` oder `vehicle` |
| `citizen_id` | Bürger-ID |
| `name` | Name |
| `plate` | Kennzeichen |
| `vehicle` | Fahrzeugbeschreibung |
| `reason` **(Pflicht)** | Grund |
| `danger` | Gefährlichkeit 0–3 |
| `expires` | läuft ab am |

Antwort: `id`

```lua
local res = exports.document_tablet:Call('wanted_create', { faction = 'LSPD', plate = 'LS 204 XY', reason = 'Fahrerflucht', danger = 1 })
```

#### `wanted_close` – Fahndung erledigen

Recht: `wanted.write`

| Angabe | Bedeutung |
|---|---|
| `id` **(Pflicht)** | Fahndung |
| `note` | Vermerk |

Antwort: `ok`

```lua
local res = exports.document_tablet:Call('wanted_close', { id = 17, note = 'Fahrzeug sichergestellt' })
```

#### `custody` – Haftbuch ansehen

Recht: `custody.read` · Lua: `GetCustody(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `citizen_id` | nur diese Person |
| `history` | `true` = auch Entlassene |
| `faction` | nur diese Fraktion |
| `limit` | höchstens so viele Treffer |

Antwort: `custody[] {id, status, person, citizen_id, reason, jail_units, cell, arrested_at, release_due, released_at}`

```lua
local res = exports.document_tablet:Call('custody', { faction = 'LSPD' })
```

#### `custody_intake` – In Haft nehmen

Recht: `custody.write` · Lua: `CustodyIntake(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `faction` | Fraktion (ID, Code oder Kürzel) |
| `citizen_id` | Bürger-ID (verknüpft mit einer vorhandenen Akte) |
| `record_id` | oder die Akten-ID |
| `name` | Name; auch als `first_name` und `last_name`. Entfällt, wenn es eine Akte gibt. |
| `reason` **(Pflicht)** | Grund |
| `jail_units` | Haft-Einheiten |
| `cell` | Zelle |
| `belongings` | abgenommene Gegenstände |
| `lawyer` | `true` = Rechtsbeistand verlangt |
| `close_wanted` | `true` = offene Fahndungen erledigen |
| `arrested_at` | Zeitpunkt (Vorgabe jetzt) |

Antwort: `custody {…}, wanted_closed`

```lua
local res = exports.document_tablet:Call('custody_intake', { faction = 'LSPD', citizen_id = 'ABC123', name = 'Max Muster', reason = 'Raub § 7', jail_units = 30, close_wanted = true })
```

#### `custody_update` – Haft ändern

Recht: `custody.write` · Lua: `UpdateCustody(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `id` | Eintrag … |
| `citizen_id` | … oder Person |
| `jail_units` | Haft-Einheiten |
| `cell` | Zelle |
| `fit_check` | `fit`, `limited` oder `unfit` |
| `lawyer` | ja/nein |
| `phone_call` | Telefonat geführt ja/nein |
| `belongings` | Gegenstände |

Antwort: `custody {…}`

```lua
local res = exports.document_tablet:Call('custody_update', { citizen_id = 'ABC123', phone_call = true })
```

#### `custody_release` – Entlassen oder überstellen

Recht: `custody.write` · Lua: `ReleaseCustody(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `id` | Eintrag … |
| `citizen_id` | … oder Person |
| `to` | `released` (Vorgabe) oder `transferred` |
| `note` | Vermerk |

Antwort: `custody {…}`

```lua
local res = exports.document_tablet:Call('custody_release', { citizen_id = 'ABC123', note = 'Haftzeit verbüßt' })
```

#### `evidence` – Asservaten suchen

Recht: `evidence.read` · Lua: `GetEvidence(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `id` | ein Asservat mit Beweismittelkette … |
| `number` | … oder Asservatennummer |
| `status` | `stored`, `out`, `handed_over`, `returned` oder `destroyed` |
| `q` | Freitext |
| `faction` | nur diese Fraktion |
| `limit` | höchstens so viele Treffer |

Antwort: `evidence[] {id, number, title, category, quantity, storage, status, owner, found_at}`; einzeln auch `description, moves[]`

```lua
local res = exports.document_tablet:Call('evidence', { number = 'AS-2026-0007' })
```

#### `evidence_create` – Asservat erfassen

Recht: `evidence.write` · Lua: `AddEvidence(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `faction` | Fraktion (ID, Code oder Kürzel) |
| `title` **(Pflicht)** | Bezeichnung |
| `category` | Waffe, Munition, Betäubungsmittel, Bargeld, Elektronik … |
| `quantity` | Menge |
| `storage` | Lagerort |
| `description` | Beschreibung |
| `citizen_id` | Bürger-ID (verknüpft mit einer vorhandenen Akte) |
| `record_id` | oder die Akten-ID |
| `name` | Name; auch als `first_name` und `last_name`. Entfällt, wenn es eine Akte gibt. |
| `case` | Vorgang |
| `found_at` | Zeitpunkt |
| `found_location` | Fundort |

Antwort: `evidence {…}` mit neuer Nummer

```lua
local res = exports.document_tablet:Call('evidence_create', { faction = 'LSPD', title = 'Pistole .50', category = 'Waffe', quantity = '1 Stück', storage = 'Waffenschrank', name = 'Max Muster', found_location = 'Grove Street' })
```

#### `evidence_move` – Asservat entnehmen, einlagern, übergeben, vernichten

Recht: `evidence.write` · Lua: `MoveEvidence(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `number` | Asservatennummer … |
| `id` | … oder ID |
| `action` **(Pflicht)** | `out`, `stored`, `handed_over`, `returned`, `destroyed` oder `note` |
| `counterpart` | an wen (bei Übergabe und Herausgabe Pflicht) bzw. neuer Lagerort |
| `note` | Vermerk (bei Vernichtung Pflicht) |

Antwort: `evidence {…}`

```lua
local res = exports.document_tablet:Call('evidence_move', { number = 'AS-2026-0007', action = 'handed_over', counterpart = 'DOJ, Staatsanwaltschaft' })
```

### Lizenzen und Führerscheine

Das Lizenzregister sieht die Polizei bei jeder Personenabfrage.

#### `licenses` – Lizenzen suchen

Recht: `licenses.read` · Lua: `GetLicenses(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `citizen_id` | Bürger-ID |
| `number` | Lizenznummer |
| `type` | Lizenzart |
| `q` | Freitext |
| `types` | `true` = nur die möglichen Lizenzarten der Fraktion |
| `faction` | nur diese Fraktion |
| `limit` | höchstens so viele Treffer |

Antwort: `licenses[] {id, type, classes, number, state, issued_on, expires_on, person, citizen_id}` oder `types[]`

```lua
local res = exports.document_tablet:Call('licenses', { citizen_id = 'ABC123' })
```

#### `license_issue` – Lizenz erteilen

Recht: `licenses.write` · Lua: `IssueLicense(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `faction` | Fraktion (ID, Code oder Kürzel) |
| `citizen_id` | Bürger-ID (verknüpft mit einer vorhandenen Akte) |
| `record_id` | oder die Akten-ID |
| `name` | Name; auch als `first_name` und `last_name`. Entfällt, wenn es eine Akte gibt. |
| `type` **(Pflicht)** | Lizenzart |
| `classes` | Klassen |
| `number` | Nummer; ohne Angabe fortlaufend |
| `issued_on` | Datum (Vorgabe heute) |
| `expires_on` | gültig bis |
| `note` | Vermerk |

Antwort: `license {…}`

```lua
local res = exports.document_tablet:Call('license_issue', { faction = 'DMV', citizen_id = 'ABC123', name = 'Max Muster', type = 'Führerschein', classes = 'B', expires_on = '2031-01-10' })
```

#### `license_status` – Verlängern, sperren, entziehen, freigeben

Recht: `licenses.write` · Lua: `SetLicenseStatus(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `id` | Lizenz … |
| `number` | … oder Lizenznummer |
| `citizen_id` | … oder Bürger-ID mit `type` |
| `type` | Lizenzart |
| `action` **(Pflicht)** | `extend`, `suspend`, `revoke` oder `reinstate` |
| `expires_on` | neues Ablaufdatum (bei `extend` Pflicht) |
| `until` | gesperrt bis |
| `note` | Grund (bei Sperre und Entzug Pflicht) |

Antwort: `license {…}`

```lua
local res = exports.document_tablet:Call('license_status', { citizen_id = 'ABC123', type = 'Führerschein', action = 'suspend', until = '2026-03-01', note = 'Trunkenheit am Steuer' })
```

### Gericht und Gesetze

Beteiligte werden bei neuen und geänderten Terminen benachrichtigt.

#### `hearings` – Gerichtstermine

Recht: `court.read` · Lua: `GetHearings(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `from` | ab Datum (Vorgabe heute) |
| `to` | bis Datum (Vorgabe 30 Tage) |
| `faction` | nur diese Fraktion |
| `limit` | höchstens so viele Treffer |

Antwort: `hearings[] {id, title, kind, case_ref, starts_at, room, status, judge, prosecutor, lawyer, participants}`

```lua
local res = exports.document_tablet:Call('hearings', { faction = 'DOJ' })
```

#### `hearing_save` – Termin anlegen oder ändern

Recht: `court.write` · Lua: `SaveHearing(data, source?)`

Ein Saal lässt sich nicht doppelt belegen (Abstand unter einer Stunde).

| Angabe | Bedeutung |
|---|---|
| `id` | vorhandenen Termin ändern |
| `faction` | Fraktion (ID, Code oder Kürzel) |
| `title` | Bezeichnung (beim Anlegen Pflicht) |
| `starts_at` | Beginn (beim Anlegen Pflicht) |
| `kind` | Hauptverhandlung, Haftprüfung, Anhörung … |
| `room` | Saal |
| `case_ref` | Aktenzeichen |
| `judge` | Richter/in (Konto oder Name) |
| `prosecutor` | Anklage |
| `lawyer` | Verteidigung |
| `participants` | weitere Beteiligte |
| `citizen_id` | Akte der betroffenen Person |

Antwort: `created, hearing {…}`

```lua
local res = exports.document_tablet:Call('hearing_save', { faction = 'DOJ', title = 'Staat gegen Muster', starts_at = '2026-01-12 20:00', room = 'Saal 1' })
```

#### `hearing_status` – Termin durchgeführt, vertagt, aufgehoben

Recht: `court.write` · Lua: `SetHearingStatus(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `id` **(Pflicht)** | Termin |
| `status` **(Pflicht)** | `done`, `postponed`, `cancelled` oder `planned` |
| `result` | Ergebnis |
| `new_date` | neuer Termin bei Vertagung |

Antwort: `hearing {…}, new_id?`

```lua
local res = exports.document_tablet:Call('hearing_status', { id = 5, status = 'postponed', new_date = '2026-01-19 20:00' })
```

#### `deadline_create` – Frist eintragen

Recht: `court.write` · Lua: `AddDeadline(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `faction` | Fraktion (ID, Code oder Kürzel) |
| `title` **(Pflicht)** | Bezeichnung |
| `due_date` **(Pflicht)** | Fristende |
| `kind` | Einspruchsfrist, Berufungsfrist, Zahlungsfrist … |
| `case_ref` | Aktenzeichen |
| `assigned_to` | zuständige Person |
| `note` | Notiz |

Antwort: `id`

```lua
local res = exports.document_tablet:Call('deadline_create', { faction = 'DOJ', title = 'Einspruch Muster', due_date = '2026-01-24', kind = 'Einspruchsfrist' })
```

#### `laws` – Gesetzbuch lesen

Recht: `laws.read`

| Angabe | Bedeutung |
|---|---|
| `code` | Gesetzbuch (ID oder Name) |
| `q` | Suchtext |
| `body` | `true` = mit Gesetzestext |
| `limit` | höchstens so viele |

Antwort: `codes[], code, sections[] {ref, title, penalty, jail_max, fine_max}`

```lua
local res = exports.document_tablet:Call('laws', { q = 'Raub' })
```

### Behördenanfragen

Anfragen, an denen Rettungsdienst oder Kanzlei beteiligt sind, zeigt die Schnittstelle ohne Inhalt (`withheld: true`).

#### `requests` – Anfragen ansehen

Recht: `requests.read` · Lua: `GetRequests(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `direction` | `in` (eingehend) oder `out` (gestellt) |
| `status` | `open`, `in_progress`, `answered` oder `declined` |
| `faction` | nur diese Fraktion |
| `limit` | höchstens so viele Treffer |

Antwort: `requests[] {id, from, to, subject, body, person, urgent, status, answer}`

```lua
local res = exports.document_tablet:Call('requests', { faction = 'LSPD', direction = 'in', status = 'open' })
```

#### `request_create` – Anfrage an eine andere Behörde

Recht: `requests.write`

| Angabe | Bedeutung |
|---|---|
| `from` | anfragende Fraktion |
| `to` **(Pflicht)** | Empfänger |
| `subject` **(Pflicht)** | Betreff |
| `body` **(Pflicht)** | Text |
| `citizen_id` | betroffene Person |
| `person` | Name |
| `reference` | Aktenzeichen |
| `urgent` | `true` = eilig |

Antwort: `id`

```lua
local res = exports.document_tablet:Call('request_create', { from = 'LSPD', to = 'SAMS', subject = 'Blutentnahme', body = 'Bitte Blutprobe sichern.', urgent = true })
```

#### `request_answer` – Anfrage beantworten

Recht: `requests.write` · Lua: `AnswerRequest(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `id` **(Pflicht)** | Anfrage |
| `status` | `answered` (Vorgabe), `declined` oder `in_progress` |
| `answer` | Antwort (außer bei `in_progress` Pflicht) |

Antwort: `id, status`

```lua
local res = exports.document_tablet:Call('request_answer', { id = 9, answer = 'Bericht liegt bei.' })
```

### Bürgerportal

Terminanfragen und Bewerbungen. Bürger bekommen die Antwort per Discord-Nachricht.

#### `appointments` – Terminanfragen

Recht: `portal.read` · Lua: `GetAppointments(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `status` | `requested`, `confirmed`, `declined`, `done` oder `all` (Vorgabe: offene) |
| `faction` | nur diese Fraktion |
| `limit` | höchstens so viele Treffer |

Antwort: `appointments[] {id, status, scheduled_at, location, created_at}`; außerhalb des Rettungsdienstes auch `kind, preferred, name`

```lua
local res = exports.document_tablet:Call('appointments')
```

#### `appointment_answer` – Termin bestätigen, ablehnen, erledigen

Recht: `portal.write` · Lua: `AnswerAppointment(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `id` **(Pflicht)** | Terminanfrage |
| `status` **(Pflicht)** | `confirmed`, `declined` oder `done` |
| `scheduled_at` | Datum und Uhrzeit (bei Bestätigung Pflicht) |
| `location` | Ort |
| `note` | Hinweis an den Bürger |

Antwort: `appointment {…}`

```lua
local res = exports.document_tablet:Call('appointment_answer', { id = 4, status = 'confirmed', scheduled_at = '2026-01-11 18:00' })
```

#### `applications` – Bewerbungen

Recht: `portal.read` · Lua: `GetApplications(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `status` | `new`, `invited`, `accepted`, `rejected` oder `all` (Vorgabe: offene) |
| `faction` | nur diese Fraktion |
| `limit` | höchstens so viele Treffer |

Antwort: `applications[] {id, name, age, phone, department, availability, status, created_at}`

```lua
local res = exports.document_tablet:Call('applications')
```

#### `application_answer` – Bewerber einladen, annehmen, ablehnen

Recht: `portal.write` · Lua: `AnswerApplication(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `id` **(Pflicht)** | Bewerbung |
| `status` **(Pflicht)** | `invited`, `accepted` oder `rejected` |
| `note` | Hinweis |

Antwort: `id, status`

```lua
local res = exports.document_tablet:Call('application_answer', { id = 3, status = 'invited' })
```

### Geräte, Atemschutz, Tauglichkeit

#### `equipment` – Geräte und Prüffristen

Recht: `equipment.read` · Lua: `GetEquipment(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `status` | `ok`, `defect`, `repair` oder `out` |
| `due` | `true` = Prüfung in 30 Tagen fällig |
| `q` | Freitext |
| `faction` | nur diese Fraktion |
| `limit` | höchstens so viele Treffer |

Antwort: `equipment[] {id, name, category, inventory_no, location, status, last_check, next_check, overdue}`

```lua
local res = exports.document_tablet:Call('equipment', { faction = 'LSFD', due = true })
```

#### `equipment_save` – Gerät anlegen oder ändern

Recht: `equipment.write` · Lua: `SaveEquipment(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `faction` | Fraktion (ID, Code oder Kürzel) |
| `name` | Bezeichnung (beim Anlegen Pflicht) |
| `inventory_no` | Inventarnummer; gibt es sie schon, wird das Gerät geändert |
| `id` | oder vorhandenes Gerät |
| `category` | Kategorie; mögliche Werte nennt die Fehlermeldung |
| `location` | Standort |
| `interval_days` | Prüfung alle … Tage |
| `next_check` | nächste Prüfung |
| `status` | Status |
| `notes` | Notizen |

Antwort: `created, equipment {…}`

```lua
local res = exports.document_tablet:Call('equipment_save', { faction = 'LSFD', name = 'Steckleiter 4-teilig', inventory_no = 'L-014', interval_days = 365 })
```

#### `equipment_check` – Prüfung eintragen

Recht: `equipment.write` · Lua: `CheckEquipment(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `inventory_no` | Inventarnummer … |
| `id` | … oder Gerät |
| `result` **(Pflicht)** | `ok` oder `defect` |
| `note` | Bemerkung |
| `date` | Datum (Vorgabe heute) |

Antwort: `equipment {…}` mit neuer Frist

```lua
local res = exports.document_tablet:Call('equipment_check', { inventory_no = 'L-014', result = 'ok' })
```

#### `breathing` – Ist jemand atemschutztauglich?

Recht: `equipment.read` · Lua: `IsBreathingReady(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `user_id` | Konto: ID … |
| `username` | … oder Benutzername |
| `badge` | … oder Dienstnummer |
| `citizen_id` | … oder Bürger-ID |
| `discord_id` | … oder Discord-ID. Ohne Angabe gilt das handelnde Konto. |

Antwort: `user_id, name, ready, missing[]`

```lua
local res = exports.document_tablet:Call('breathing', { badge = '204' })
```

#### `breathing_log` – Atemschutzeinsatz oder -übung eintragen

Recht: `equipment.write` · Lua: `LogBreathing(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `user_id` | Konto: ID … |
| `username` | … oder Benutzername |
| `badge` | … oder Dienstnummer |
| `citizen_id` | … oder Bürger-ID |
| `discord_id` | … oder Discord-ID. Ohne Angabe gilt das handelnde Konto. |
| `kind` | Einsatz (Vorgabe), Übung, Unterweisung … |
| `minutes` | Dauer unter Atemschutz |
| `date` | Datum (Vorgabe heute) |
| `note` | Bemerkung |

Antwort: `id, ready, missing[]`

```lua
local res = exports.document_tablet:Call('breathing_log', { badge = '204', minutes = 25, note = 'Brand Industriegebiet' })
```

#### `fitness_add` – Tauglichkeitsnachweis eintragen

Recht: `equipment.write` · Lua: `AddFitness(data, source?)`

Nur eintragen, nicht auslesen: Gesundheitsdaten verlassen das Portal nicht.

| Angabe | Bedeutung |
|---|---|
| `user_id` | Konto: ID … |
| `username` | … oder Benutzername |
| `badge` | … oder Dienstnummer |
| `citizen_id` | … oder Bürger-ID |
| `discord_id` | … oder Discord-ID. Ohne Angabe gilt das handelnde Konto. |
| `kind` **(Pflicht)** | `g263`, `g31`, `g41`, `hems`, `pilot`, `wasser` oder `allg` |
| `result` | `geeignet` (Vorgabe), `bedingt`, `befristet` oder `nicht` |
| `examined_on` | untersucht am (Vorgabe heute) |
| `valid_until` | gültig bis (Vorgabe nach Art) |
| `restrictions` | Einschränkungen |
| `examiner` | untersuchende Stelle |

Antwort: `id, valid_until`

```lua
local res = exports.document_tablet:Call('fitness_add', { badge = '204', kind = 'pilot', examiner = 'Fliegerarzt LSIA' })
```

### Medikamentenbestand

Für Betäubungsmittel gelten dieselben Regeln wie im Portal: Entnahme nur mit Patient, Verwurf nur mit Zeuge.

#### `stock` – Bestand ansehen

Recht: `stock.read` · Lua: `GetStock(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `q` | Name oder Item |
| `low` | `true` = nur unter Mindestbestand |
| `faction` | nur diese Fraktion |
| `limit` | höchstens so viele Treffer |

Antwort: `articles[] {id, name, stock, unit, min_stock, low, btm, item, item_count}`

```lua
local res = exports.document_tablet:Call('stock', { low = true })
```

#### `stock_move` – Zugang, Entnahme, Verwurf, Korrektur buchen

Recht: `stock.write` · Lua: `MoveStock(data, source?)`

Eine Entnahme mit Patient schreibt auch den Eintrag „Medikation“ in die Akte.

| Angabe | Bedeutung |
|---|---|
| `name` | Artikel … |
| `item` | … oder Item-Name |
| `id` | … oder Artikel-ID |
| `kind` **(Pflicht)** | `in`, `out`, `loss` oder `correct` (dann ist `quantity` der gezählte Bestand) |
| `quantity` **(Pflicht)** | Menge |
| `citizen_id` | Patient/in (bei BtM-Entnahme Pflicht) |
| `witness` | Zeuge (bei BtM-Verwurf Pflicht) |
| `party` | Lieferant oder Empfänger |
| `note` | Grund (bei Verwurf und Korrektur Pflicht) |
| `faction` | Fraktion (ID, Code oder Kürzel) |

Antwort: `article {…}` mit neuem Bestand

```lua
local res = exports.document_tablet:Call('stock_move', { item = 'ibuprofen', kind = 'in', quantity = 20, party = 'Lieferung Humane Labs' })
```

#### `stock_article` – Artikel anlegen oder ändern

Recht: `stock.write` · Lua: `SaveArticle(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `faction` | Fraktion (ID, Code oder Kürzel) |
| `name` | Bezeichnung; gibt es sie schon, wird der Artikel geändert |
| `id` | oder vorhandener Artikel |
| `unit` | Einheit |
| `min_stock` | Mindestbestand |
| `item` | Item in ox_inventory |
| `item_count` | Items je Einheit |
| `btm` | `true` = Betäubungsmittel |
| `keywords` | Suchwörter |
| `active` | `false` = ausblenden |

Antwort: `created, article {…}`

```lua
local res = exports.document_tablet:Call('stock_article', { faction = 'SAMS', name = 'Verbandspäckchen', item = 'bandage', min_stock = 30 })
```

### Einsätze und Objekte

Einsätze einer eigenen Leitstelle erscheinen im Portal unter „Leitstelle“ und lassen sich dort in einen Bericht übernehmen.

#### `incidents` – Einsätze ansehen

Recht: `dispatch.read` · Lua: `GetIncidents(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `closed` | `true` = abgeschlossene statt laufende |
| `faction` | nur diese Fraktion |
| `limit` | höchstens so viele Treffer |

Antwort: `incidents[] {id, ref, number, keyword, title, address, priority, phase, started_at, closed_at, report_id}`

```lua
local res = exports.document_tablet:Call('incidents', { faction = 'LSFD' })
```

#### `incident_save` – Einsatz anlegen oder fortschreiben

Recht: `dispatch.write` · Lua: `SaveIncident(data, source?)`

Mit `phase = 'closed'` werden alle benachrichtigt, die den Einsatzbericht schreiben dürfen.

| Angabe | Bedeutung |
|---|---|
| `faction` | Fraktion (ID, Code oder Kürzel) |
| `ref` **(Pflicht)** | eigene Kennung des Einsatzes; derselbe Wert ändert ihn |
| `keyword` | Stichwort |
| `title` | Bezeichnung |
| `address` | Ort |
| `caller` | Anrufer |
| `description` | Lage |
| `priority` | Priorität |
| `category` | `fire`, `technical`, `medical` … |
| `phase` | `intake`, `dispatch`, `enroute`, `onscene`, `closed` oder `cancelled` |
| `units` | Liste der Einheiten |
| `log` | Zeile für den Verlauf |
| `number` | Einsatznummer |
| `closure` | Abschlussvermerk |

Antwort: `created, incident {…}`

```lua
local res = exports.document_tablet:Call('incident_save', { faction = 'LSFD', ref = 'brand-4711', keyword = 'B3', title = 'Lagerhallenbrand', address = 'El Burro Heights', phase = 'dispatch', units = { 'Engine 1', 'Ladder 2' } })
```

#### `joint_create` – Gemeinsamen Einsatzbericht anlegen

Recht: `dispatch.write` · Lua: `CreateJointReport(data, source?)`

Jede beteiligte Behörde wird benachrichtigt und schreibt ihren eigenen Teil.

| Angabe | Bedeutung |
|---|---|
| `faction` | Fraktion (ID, Code oder Kürzel) |
| `title` **(Pflicht)** | Bezeichnung |
| `factions` | Liste beteiligter Fraktionen |
| `location` | Ort |
| `occurred_at` | Zeitpunkt |
| `summary` | Lage |

Antwort: `id, number, factions[]`

```lua
local res = exports.document_tablet:Call('joint_create', { faction = 'LSFD', title = 'Großbrand Raffinerie', factions = { 'LSPD', 'SAMS' } })
```

#### `objects` – Objektpläne suchen

Recht: `objects.read` · Lua: `GetObjects(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `q` | Name, Adresse oder Gefahr |
| `faction` | nur diese Fraktion |
| `limit` | höchstens so viele Treffer |

Antwort: `objects[] {id, name, address, kind, risk, hazards, access, contact, next_inspection, x, y, z}`

```lua
local res = exports.document_tablet:Call('objects', { q = 'Tankstelle' })
```

#### `object_save` – Objektplan anlegen oder ändern

Recht: `objects.write` · Lua: `SaveObject(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `faction` | Fraktion (ID, Code oder Kürzel) |
| `name` | Name; gibt es ihn schon, wird das Objekt geändert |
| `id` | oder vorhandenes Objekt |
| `address` | Adresse |
| `kind` | Art; mögliche Werte nennt die Fehlermeldung |
| `risk` | Risiko 0–3 |
| `hazards` | Gefahren |
| `access` | Zufahrt |
| `keybox` | Schlüsseldepot |
| `contact` | Ansprechpartner |
| `notes` | Hinweise |
| `last_inspection` | letzte Brandschau |
| `next_inspection` | nächste Brandschau |
| `x` | Koordinaten im Spiel (`x`, `y`, `z`) |

Antwort: `created, object {…}`

```lua
local res = exports.document_tablet:Call('object_save', { faction = 'LSFD', name = 'Ron-Tankstelle Davis', kind = 'Tankstelle', risk = 2 })
```

### Meldungen, Aushänge, Nachrichten

#### `alert` – Benachrichtigung an eine Fraktion

Recht: `alerts.write`

Die Meldung landet in der Glocke, auf Wunsch der Mitglieder auch als Discord-Nachricht.

| Angabe | Bedeutung |
|---|---|
| `faction` | Fraktion (ID, Code oder Kürzel) |
| `title` **(Pflicht)** | Überschrift |
| `body` | Text |
| `permission` | nur Mitglieder mit diesem Recht, z. B. `wanted.view` |
| `on_duty` | `true` = nur wer im Dienst ist |
| `link` | Adresse zum Anklicken |

Antwort: `notified` (Anzahl)

```lua
local res = exports.document_tablet:Call('alert', { faction = 'LSPD', title = 'Banküberfall Fleeca', body = 'Stiller Alarm', on_duty = true })
```

#### `announcements` – Aushänge lesen

Recht: `board.read` · Lua: `GetAnnouncements(data, source?)`

Nur Aushänge an alle. Was einer Abteilung oder ab einem Rang gilt, bleibt im Portal.

| Angabe | Bedeutung |
|---|---|
| `faction` | nur diese Fraktion |
| `limit` | höchstens so viele Treffer |

Antwort: `announcements[] {id, title, content, important, require_ack, author, created_at}`

```lua
local res = exports.document_tablet:Call('announcements', { faction = 'LSPD' })
```

#### `announcement_create` – Aushang veröffentlichen

Recht: `board.write` · Lua: `CreateAnnouncement(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `faction` | Fraktion (ID, Code oder Kürzel) |
| `title` **(Pflicht)** | Überschrift |
| `content` **(Pflicht)** | Text |
| `important` | `true` = wichtig |
| `require_ack` | `true` = Lesebestätigung |
| `pinned` | `true` = oben anheften |
| `department` | nur diese Abteilung |
| `min_level` | nur ab dieser Rangstufe |
| `expires` | sichtbar bis |

Antwort: `id, notified`

```lua
local res = exports.document_tablet:Call('announcement_create', { faction = 'LSPD', title = 'Neue Funkkanäle', content = 'Ab heute gilt Kanal 3.', require_ack = true })
```

#### `message_send` – Interne Nachricht senden

Recht: `board.write` · Lua: `SendMessage(data, source?)`

| Angabe | Bedeutung |
|---|---|
| `as` | Absender; entfällt mit `source` |
| `to` | Liste von Konten (Benutzername, Dienstnummer, ID) |
| `department` | und/oder eine ganze Abteilung |
| `subject` **(Pflicht)** | Betreff |
| `body` **(Pflicht)** | Text |

Antwort: `thread_id, recipients`

```lua
local res = exports.document_tablet:Call('message_send', { as = 'm.muster', to = { '204', '118' }, subject = 'Besprechung', body = 'Heute 20 Uhr im Briefingraum.' })
```

### Fälschungen und Systemeinbruch

Nur für Crime-Skripte. Ausführlich in den Abschnitten 6 und 8.

#### `forgery_options` – Fälschbare Dokumentarten

Recht: `forgeries.read`

| Angabe | Bedeutung |
|---|---|
| `type` | eine Art mit Feldern |
| `level` | nur diese Stufe |
| `faction` | nur diese Fraktion |

Antwort: `enabled, levels[], types[] {type, title, level, factions}`; mit `type` auch `needs, fields[]`

#### `forgery_create` – Fälschung anlegen

Recht: `forgeries.write`

| Angabe | Bedeutung |
|---|---|
| `type` **(Pflicht)** | Dokumentart |
| `issuer` | angeblicher Aussteller |
| `person` | Person bzw. `holder` bei Dienstausweisen |
| `fields` | Felder |
| `faction` | Fraktion |
| `quality` | Qualität 0–100 |
| `originals` | vorhandene Originale |
| `license` | Lizenz des Spielers |
| `player` | Name des Spielers |

Antwort: `id, number, verify_code, quality, level, url, item, metadata`

#### `forgery_session` – Fälscherrechner öffnen

Recht: `forgeries.write`

| Angabe | Bedeutung |
|---|---|
| `types` | Liste von Arten, auch `type` oder `level` |
| `quality` | Qualität |
| `originals` | vorhandene Originale |
| `bench` | Werkbank ja/nein |
| `character` | Spielfigur |
| `license` | Lizenz des Spielers |
| `player` | Name des Spielers |

Antwort: `session, url, origin, types[], bench`

#### `forgery_result` – Ergebnis des Fälscherrechners

Recht: `forgeries.write`

| Angabe | Bedeutung |
|---|---|
| `session` **(Pflicht)** | Sitzung |

Antwort: `done, failed, expired` oder wie `forgery_create`

#### `forgery_skill` – Fälscher-Erfahrung

Recht: `forgeries.read`

| Angabe | Bedeutung |
|---|---|
| `character` | Spielfigur … |
| `license` | … oder Lizenz |

Antwort: `skill {rank, name, points, next, made, good, failed, best}, ranks[]`

#### `hack_options` – Angreifbare Behörden

Recht: `hacks.read`

| Angabe | Bedeutung |
|---|---|
| `type` | eine Dokumentart mit Feldern |

Antwort: `enabled, level, items[], create, delete, factions[], types[]`

#### `hack_session` – Hacking-Terminal öffnen

Recht: `hacks.write`

| Angabe | Bedeutung |
|---|---|
| `faction` | Ziel |
| `level` | Schwierigkeit |
| `street` | Ort |
| `traces` | Spuren |
| `license` | Lizenz des Spielers |
| `player` | Name des Spielers |

Antwort: `id, session, url, origin`

#### `hack_result` – Stand des Einbruchs

Recht: `hacks.write`

| Angabe | Bedeutung |
|---|---|
| `session` **(Pflicht)** | Sitzung |

Antwort: `open, status, stage, trace, alarm`; am Ende auch `documents[], entries[], deleted[], prints[]`

#### `hack_document` – Echtes Dokument einschleusen

Recht: `hacks.write`

| Angabe | Bedeutung |
|---|---|
| `type` **(Pflicht)** | Dokumentart |
| `faction` | Fraktion |
| `person` | Person bzw. `holder` |
| `fields` | Felder |
| `issuer` | Aussteller |
| `date` | Datum |
| `traces` | Spuren |
| `license` | Lizenz des Spielers |
| `player` | Name des Spielers |

Antwort: `id, number, verify_code, verify_url, issuer, issued_at, record_id, url, item, metadata`

#### `hack_entry` – Akteneintrag einschleusen

Recht: `hacks.write`

| Angabe | Bedeutung |
|---|---|
| `faction` | Fraktion |
| `person` **(Pflicht)** | Person |
| `title` **(Pflicht)** | Überschrift |
| `content` | Text |
| `entry_type` | Eintragsart |
| `issuer` | Verfasser |
| `date` | Datum |
| `traces` | Spuren |
| `license` | Lizenz des Spielers |
| `player` | Name des Spielers |

Antwort: `entry_id, record_id`

#### `hack_delete` – Dokument oder Eintrag löschen

Recht: `hacks.write`

| Angabe | Bedeutung |
|---|---|
| `number` | Dokumentnummer … |
| `verify_code` | … oder Prüfcode |
| `entry_id` | … oder Akteneintrag |
| `traces` | Spuren |
| `license` | Lizenz des Spielers |
| `player` | Name des Spielers |

Antwort: `number` bzw. `entry_id`

<!-- aufrufe:ende -->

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
| `record.created`, `entry.created` | `record_id, person, citizen_id`; beim Eintrag auch `entry_id, type, title` (Vertrauliches ohne `title`) |
| `case.opened`, `case.closed` | wie in der Antwort von `cases` |
| `invoice.changed` | wie in der Antwort von `invoices` |
| `user.created`, `user.changed`, `user.locked`, `user.unlocked` | wie `user` |
| `shift.created`, `shift.changed` | wie in der Antwort von `roster` |
| `vehicle.registered`, `vehicle.changed` | wie `vehicle` |
| `aircraft.registered`, `aircraft.changed` | wie `aircraft` |
| `flight.planned`, `flight.started`, `flight.landed`, `flight.cancelled` | wie `flight` |
| `license.issued`, `license.changed` | wie `license` |
| `custody.intake`, `custody.released` | wie `custody` |
| `evidence.created`, `evidence.moved` | wie `evidence` |
| `hearing.created`, `hearing.changed` | wie `hearing` |
| `equipment.created`, `equipment.checked` | wie `equipment` |
| `stock.low` | wie `article`, sobald der Mindestbestand unterschritten ist |
| `announcement.created` | wie in der Antwort von `announcements` |
| `appointment.requested`, `appointment.changed` | wie `appointment` |
| `application.created` | wie in der Antwort von `applications` |
| `integration.test` | Testereignis aus der Adminseite |

`citizen_id` und `person` fehlen bei Rettungsdienst und Kanzleien.

Ereignisse entstehen bei jeder Änderung, egal ob im Browser, im Spiel oder über die Schnittstelle. Ab `record.created` braucht ein Schlüssel zusätzlich das Leserecht des Bereichs, z. B. `flights.read` für `flight.*`. `document_tablet` bekommt alle.

```lua
-- Tower-Anzeige: läuft auch, wenn jemand den Flug im Browser anmeldet
AddEventHandler('sams:event:flight.planned', function(flug) TriggerClientEvent('tower:neu', -1, flug.registration, flug.from, flug.to) end)
```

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
- Die älteren Aktionen von `api.php` (Tablet, Drucker, Rechnungen …) gehören zu `document_tablet` und brauchen den Schlüssel des Spielservers. Eigene Skripte nutzen stattdessen die Aufrufe dieser Seite.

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
    local res = exports.document_tablet:CreateForgery(src, {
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
exports.document_tablet:OpenForgery(source, { level = 'extreme', quality = 82, original = true })
exports.document_tablet:OpenForgery(source, { types = { 'attest', 'schreiben' }, quality = 60 })
```

### Weg C: Werkbank

Wie Weg B, aber der Spieler stellt das Blatt mit `bench = true` selbst an der Werkbank her. Handgriffe, Feinheit und Mindestqualität kommen aus der Stufe, die Qualität ergibt sich aus der Arbeit und der Erfahrung der Figur (`quality` zählt nicht). Die nötigen Originale prüft das Websystem immer. Nach dem Ausfüllen hat der Spieler 45 Minuten.

```lua
exports.document_tablet:OpenForgery(source, { type = 'gov_ausweis', bench = true })

local r = exports.document_tablet:GetForgerySkill(source)   -- r.skill.rank 0–5, .name, .points, .next, .made, .good, .failed, .best
if r.ok and r.skill.rank < 3 then print('noch kein Könner') end
```

### Ereignisse und Alarm

```lua
AddEventHandler('sams:forgeryCreated', function(source, info) end)          -- info.type, .title, .level, .quality, .number, …
AddEventHandler('sams:forgeryFailed', function(source, why) end)            -- 'failed' (unbrauchbar) oder 'cancelled' (aufgegeben)
AddEventHandler('sams:forgeryAlert', function(source, coords, street) end)  -- Alarm-Risiko einer Werkstatt oder ForgeryAlert
exports.document_tablet:ForgeryAlert(source, 'Grove Street')                    -- Hinweis an alle Polizeibehörden auslösen
```

Von außen (HTTP) laufen dieselben Aufrufe `forgery_*` mit einem Schlüssel, der die Rechte `forgeries.read` und `forgeries.write` hat. Diese Rechte nur dem Crime-Skript geben: Ein Behörden-Bot ohne `forgeries.read` erfährt nichts von Fälschungen.

---

## 7. Pug Development und andere Medic-Skripte

Beides ist optional, ab Werk ausgeschaltet und wird unter *Einstellungen → Spielserver* eingeschaltet. Fehlt eine Resource, passiert nichts. Details stehen in `fivem/document_tablet/README.md`.

Medic-Skripte melden über diese Exports (Server, aus einem Thread; `medic` und `patient` sind Spieler-IDs, der Medic muss am Tablet angemeldet sein):

```lua
exports.document_tablet:MedicDeath(patient, true)                    -- bewusstlos; false = wiederbelebt; optional medic als dritter Wert
exports.document_tablet:MedicTreatment(medic, patient, { title = 'Schussverletzung versorgt', content = 'Druckverband, Schmerzmittel' })
exports.document_tablet:MedicMedication(medic, patient, 'morphine')  -- bucht Bestand und BtM-Buch über den Item-Namen
exports.document_tablet:MedicVitals(medic, patient, { heart_rate = 92, systolic = 120, diastolic = 80, spo2 = 97, blood_sugar = 100 })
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
exports.document_tablet:OpenHack(source, { faction = 'lspd', level = 'extreme', street = 'Grove Street' })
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
local res = exports.document_tablet:InjectDocument(source, {
    type    = 'schreiben',
    faction = 'lspd',
    person  = { first_name = 'Vito', last_name = 'Moretti', dob = '1985-02-03', citizen_id = 'ABC123' },
    issuer  = '4471',                 -- Dienstnummer, Name, Benutzername oder Konto-ID; ohne Angabe zufällig
    date    = '2026-12-20',           -- rückdatieren, höchstens so weit wie im Websystem erlaubt
    fields  = { subject = 'Einstellung des Verfahrens', body = 'Das Verfahren wurde eingestellt.' },
})
print(res.ok and (res.number .. ' / ' .. res.verify_code) or res.error)

local e = exports.document_tablet:InjectRecordEntry(source, { faction = 'lspd', person = { citizen_id = 'ABC123' }, title = 'Alibi bestätigt', content = '…' })
exports.document_tablet:DeleteRecordEntry(source, e.entry_id)
exports.document_tablet:DeleteDocument(source, { number = res.number })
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
exports.document_tablet:HackAlert(source, 'Grove Street')                           -- Einsatz selbst auslösen
```

Von außen (HTTP) laufen dieselben Aufrufe `hack_*` mit den Rechten `hacks.read` und `hacks.write`. **Diese Rechte nur dem Crime-Skript geben.** Wer den Schlüssel hat, kann echte Dokumente anlegen und löschen.
