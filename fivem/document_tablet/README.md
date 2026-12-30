# DocumentTablet (`document_tablet`) – FiveM-Resource

Bringt **Wolfpack Documents** (Dokumenten- und Aktensystem) ins Spiel:

- **Tablet** (Item oder `/tablet`) mit Tablet-Animation. Anmeldung mit denselben Zugangsdaten wie im Browser (inkl. 2FA), danach läuft das komplette Websystem im Tablet.
- **Drucker** in der Spielwelt. Die Leitung legt sie im Tablet unter *Verwaltung → Drucker* an: hinstellen, „Aktuelle Position übernehmen“, speichern. Ein Drucker-Objekt erscheint innerhalb einer Minute.
- **Drucken:** Am Dokument „Im Spiel drucken“ → Drucker wählen. Am Drucker benutzen (ox_target oder Taste E) → Auftrag wählen → das Dokument landet als Item im Inventar.
- **Dokument-Item:** Benutzen öffnet das Original-Dokument auf einem Klemmbrett (mit Animation). „Zeigen“ zeigt es dem nächsten Spieler in der Nähe. Weitergeben über das Inventar (ox_inventory). Stornierte Dokumente sind als STORNIERT erkennbar.

- **ESX** (optional): Rechnungen ins Spiel (esx_billing), Spielerdaten und `/akte` am nächsten Spieler – siehe unten.

## Voraussetzungen

- [ox_lib](https://github.com/overextended/ox_lib), [ox_inventory](https://github.com/overextended/ox_inventory)
- optional [ox_target](https://github.com/overextended/ox_target) (sonst Interaktion per Taste E)
- optional es_extended (ESX Legacy) mit esx_billing, esx_addonaccount und [oxmysql](https://github.com/overextended/oxmysql) für Rechnungen und `/akte`
- Websystem ab Version 1.4 über **HTTPS** erreichbar (das Tablet bettet die Seite ein; ohne HTTPS funktioniert die Anmeldung im Tablet nicht)
  oder die Resource [`document_system`](../document_system/README.md) im selben Server (Betrieb ohne Webseite, `set sams_url "local"`)

## Installation

1. Ordner `document_tablet` nach `resources/` kopieren.
2. In die `server.cfg` (nach ox_lib und ox_inventory):
   ```cfg
   set sams_url "https://sams.deinserver.de"
   set sams_api_key "Schlüssel aus dem Portal (Administration → Spielserver) bzw. API_KEY aus der .env"
   ensure document_tablet
   ```
   Wichtig: `set`, **nicht** `setr` – sonst könnten Spieler den Schlüssel auslesen.
3. Items aus [`install/ox_inventory_items.lua`](install/ox_inventory_items.lua) in `ox_inventory/data/items.lua` einfügen und alle Bilder aus `install/images/` nach `ox_inventory/web/images/` kopieren. Enthalten sind:
   - **A – Pflicht:** `document_tablet`, `sams_document`
   - **B – Fälscherwerkstatt:** `forgery_paper`, `forgery_ink`, `forgery_card`, `forgery_foil` (nur nötig, wenn Fälschungen eingeschaltet sind); `hack_usb`, `hack_decoder` (nur nötig, wenn Systemeinbrüche eingeschaltet sind)
   - **C – Medikamente (optional):** 14 Items passend zum Grundbestand (`sams_ibuprofen600`, `sams_morphin`, `sams_bandage` …). Im Websystem unter *Medikamente & BtM* mit „Standard-Items eintragen“ zuordnen, dann gibt die Apotheke sie bei Rezepten aus. Beim Benutzen spielt eine Animation, das Item wird verbraucht und das Client-Ereignis `sams:medicationTaken(itemName, label)` ausgelöst – die Wirkung regelt euer Medizin-Script.
4. Bilder aus `install/images/` nach `ox_inventory/web/images/` kopieren.
5. Tablet an Mitarbeitende ausgeben, z. B. per Admin-Befehl von ox_inventory: `/giveitem <id> document_tablet 1`.

Den API-Schlüssel zeigt das Einrichtungsskript des Websystems am Ende an. Alternativ in der `.env` des Websystems nachsehen (`API_KEY=`).

### Umstieg von `sams_tablet`

Bis Version 1.17 hieß die Resource `sams_tablet`. So stellst du um:

1. Eigene Änderungen aus der alten `config.lua` in die neue übernehmen.
2. Den Ordner `sams_tablet` löschen und `document_tablet` nach `resources/` kopieren. Beide zusammen dürfen nicht laufen.
3. In der `server.cfg` `ensure sams_tablet` durch `ensure document_tablet` ersetzen. `sams_url` und `sams_api_key` bleiben unverändert.
4. In `ox_inventory/data/items.lua` das Item `document_tablet` ergänzen und sein Bild kopieren. Das Item `sams_tablet` stehen lassen, damit vorhandene Tablets in den Taschen bleiben. Sie funktionieren weiter.
5. Server neu starten. Alle melden sich am Tablet einmal neu an, denn FiveM speichert Anmeldungen je Resource.

Andere Skripte müssen nicht geändert werden: `exports.sams_tablet:…`, `dependency 'sams_tablet'` und alle Ereignisse `sams:…` funktionieren weiter. Hat ein Skript den Namen in einer eigenen Oberfläche stehen (`cfx-nui-sams_tablet`), dort anpassen. In der `.env` des Websystems ist nichts zu tun.

## Einstellungen (`config.lua`)

| Einstellung | Bedeutung |
|---|---|
| `Config.Command` / `CommandRequiresItem` | Befehl zum Öffnen, optional nur mit Tablet-Item |
| `Config.UseTarget` | ox_target nutzen (falls gestartet), sonst Taste E |
| `Config.PrintDuration` | Dauer des Druckens (Fortschrittsbalken) |
| `Config.WaypointOnPrint` | Wegpunkt zum Drucker setzen, wenn ein Auftrag bereitliegt |
| `Config.PrinterBlip` | Kartensymbol für Drucker (nur für angemeldete Mitarbeitende, wenn im Websystem aktiviert) |
| `Config.DutyCommand` | Befehl zum Stempeln (Standard `/dienst`, `nil` = aus; Name im Websystem einstellbar) |
| `Config.AkteCommand` | Akte am nächsten Spieler (Standard `/akte`, `nil` = aus; Name im Websystem einstellbar) |
| `Config.PortalCommand` / `VerifyCommand` | Nur ohne Webseite: Bürgerportal (`/buergerportal`) und Echtheitsprüfung (`/echtheit`) für alle Spieler, `nil` = aus |
| `Config.BillSender` | Absender-Kennung der Rechnungen in esx_billing |
| `Config.DutyEndOnDisconnect` | Beim Verlassen des Servers automatisch ausstempeln |
| `Config.Pharmacies` | Apotheken (Position, optional Ped und Kartensymbol), an denen Rezepte eingelöst werden |
| `Config.Anim` | Animationen und Requisiten (Tablet, Klemmbrett, Drucker) |
| `Config.Text` | Alle Texte |

**Befehlsnamen, Society-Konten, Jobs und Schalter** stehen nicht in der `config.lua`, sondern im Websystem unter *Einstellungen → Spielserver* (je Fraktion bzw. für alle Fraktionen in der Hauptfraktion). Die Resource holt sie beim Start und danach alle 5 Minuten; neue Befehlsnamen gelten nach `restart document_tablet`. Die Befehle in der `config.lua` sind nur der Notbetrieb, solange das Websystem nicht erreichbar ist (`nil` schaltet einen Befehl ganz ab).

**Wer am Drucker abholen darf**, stellt die Leitung im Websystem unter *Drucker → Abholung* ein: nur der Auftraggeber, alle angemeldeten Mitarbeitenden oder jeder Spieler.

## So funktioniert die Anmeldung

- Der Spieler meldet sich im Tablet an. Der Spielserver erhält vom Websystem einen Anmelde-Schlüssel, der **nur auf dem Server** gespeichert wird (an die FiveM-Lizenz gebunden, 30 Tage gültig).
- Beim Öffnen erzeugt der Server einen Einmal-Link (60 Sekunden gültig), mit dem das Tablet eine normale Sitzung im Websystem öffnet.
- Abmelden im Tablet, „Alle Sitzungen beenden“ durch die Leitung, Passwortwechsel an einem anderen Gerät oder Kontosperre beenden die Tablet-Anmeldung sofort. Aktive Tablets sieht jeder unter *Mein Profil*.

## Dienstzeit

- `/dienst` stempelt ein bzw. aus (erfordert die Anmeldung im Tablet und das Recht „Dienst beginnen/beenden“).
- Im Websystem geht das genauso über den Schalter oben rechts. Beide Wege führen zur selben Schicht.
- Beim Abmelden im Tablet und – je nach `Config.DutyEndOnDisconnect` – beim Verlassen des Servers wird automatisch ausgestempelt. Vergessene Schichten beendet das Websystem nach der eingestellten Höchstdauer.
- Andere Resourcen (z. B. Dispatch, Fahrzeuggarage) können den Status abfragen:

```lua
-- serverseitig
local imDienst = exports.document_tablet:IsOnDuty(source)
exports.document_tablet:SetOnDuty(source, true)
AddEventHandler('sams:dutyChanged', function(src, onDuty) ... end)
```

## Fahndung (Polizei)

- `/kennzeichen` fragt das Fahrzeug vor dir ab, `/kennzeichen ABC123` ein bestimmtes Kennzeichen – mit Halter/in aus dem Fahrzeugregister (Polizei/DMV), abgelaufener Zulassung und gestohlen/beschlagnahmt (`Config.WantedCommand`, nur im Dienst, wenn `Config.WantedRequiresDuty`).
- Erlaubt für Konten mit dem Recht „Fahndungen einsehen“ (Polizei). Treffer zeigen Grund, Gefährlichkeit und ob ein Haftbefehl der Justiz vorliegt.
- Für eigene MDT-Scripte (serverseitig): `exports.document_tablet:CheckWanted(kennzeichen, buergerId)` und `exports.document_tablet:CheckPerson(buergerId)` (Fahndung, Führerschein-/Waffenscheinstatus, gültige Erlaubnisse).
- Dienstzeit, Drucker und Dokumente funktionieren für alle Fraktionen gleich – jede Fraktion stellt ihre Drucker im eigenen Websystem-Bereich auf.

## ESX: Rechnungen und Akte am Spieler

Einstellen im Websystem unter *Einstellungen → Spielserver*:

| Einstellung | Bedeutung |
|---|---|
| ESX-Jobs | Jobnamen der Fraktion (z. B. `ambulance`), für „nur mit passendem Job“ |
| Society-Konto | Konto aus esx_addonaccount, auf das bezahlte Rechnungen gehen (z. B. `society_ambulance`) |
| Rechnungen ins Spiel senden | Knopf „Ins Spiel senden“ an Rechnungen/Bußgeldern |
| Akte am Spieler abrufen | `/akte`, optional nur im Dienst und/oder nur mit passendem Job |
| alle Fraktionen | Framework, Befehlsnamen, Reichweite für `/akte`, Name der esx_billing-Tabelle, Abgleich-Intervall |

**Rechnungen:** Am Dokument „Ins Spiel senden“. Die Resource legt den Eintrag in der Tabelle `billing` an (Empfänger = Bürger-ID der Akte, Ziel = Society-Konto), der Spieler wird benachrichtigt und bezahlt wie gewohnt über das Rechnungsmenü von esx_billing. Verschwindet der Eintrag (esx_billing löscht ihn beim Bezahlen), wird die Rechnung im Websystem als „im Spiel bezahlt“ verbucht. Wird die Rechnung im Websystem storniert oder bar bezahlt, entfernt die Resource den Eintrag im Spiel wieder. Hinweis: Wer Einträge in `billing` von Hand löscht (z. B. beim Löschen eines Charakters), löst damit ebenfalls „bezahlt“ aus.

**Bürger-ID:** Für ESX ist das der `identifier` des Charakters (bei Multicharacter z. B. `char1:…`). Akten, die über `/akte` angelegt werden, bekommen ihn automatisch.

**`/akte`:** Zeigt für den nächsten Spieler (Reichweite einstellbar) eine Kurzfassung der Akte der eigenen Fraktion – beim Rettungsdienst Blutgruppe, Allergien, Vorerkrankungen, Medikation, Patientenverfügung, Notfallkontakt, Hinweise und offene Fälle. „Akte im Tablet öffnen“ öffnet sie direkt; gibt es noch keine Akte, kann sie mit Bürger-ID, Name, Geburtsdatum und Geschlecht aus ESX angelegt werden (Recht „Akten anlegen und bearbeiten“). Die Spielerdaten liest der Server aus `xPlayer`, nie vom Client. Jeder Abruf steht im Zugriffsprotokoll.

Für andere Resourcen: `exports.document_tablet:GetPlayerData(source)` (serverseitig), `exports.document_tablet:showRecord()` (clientseitig).

## Sky Ambulance (sky_ambulancejob)

Einschalten im Websystem unter *Einstellungen → Spielserver → „Sky Ambulance anbinden“* (Schalter für Tod/Wiederbelebung und Medikamente einzeln). Genutzt werden nur die dokumentierten Schnittstellen von Sky (ab Version 2.37, Vitalwerte als Zahlen):

- **`/akte` → „Vitalwerte übernehmen“**: liest beim Patienten `GetLocalInjuryProfile()` (RR, HF, SpO₂, Blutzucker, Herzstillstand) und speichert die Werte im Vitalverlauf der Akte. Ein Einsatzprotokoll, das in der nächsten Stunde ausgestellt wird, ist damit vorbelegt.
- **`/akte` → „Behandeln (Sky Ambulance)“**: öffnet Skys Behandlung (`OpenTreatment`) für diese Person.
- **Tod und Wiederbelebung**: `deathStateChanged` beim Spieler, serverseitig mit `isDead` geprüft. Ist ein Medic (im Dienst, im Tablet angemeldet) im Umkreis von 30 m, entsteht der Eintrag in dessen Akte (Akte wird bei Bedarf aus ESX angelegt), sonst nur in vorhandenen Akten.
- **Medikamentengabe → Bestand/BtM-Buch**: In Skys `Config.CustomMedications` beim jeweiligen Medikament ergänzen:
  ```lua
  onFinishServer = function(self)
      exports.document_tablet:SkyMedication(self.source, self.target, self.itemName)
  end,
  ```
  Im Websystem unter *Medikamente & BtM* beim Artikel dasselbe ox_inventory-Item eintragen. Jede Gabe bucht 1 Einheit mit Patient und Medic und erscheint in der Akte.
- **Sky Billing**: *Rechnungssystem im Spiel* auf „Sky Billing“ stellen. „Ins Spiel senden“ legt dann über `sky_jobs_base:CreateInvoice` eine Rechnung von der Fraktion (erster ESX-Job) an den Spieler an (zahlbar später, eindeutige Referenz). Bezahlt wird erkannt, wenn `balanceDue` 0 ist; Storno/Barzahlung im Websystem ruft `CancelInvoice`.
- **`/samsprofil`** (F8): gibt das eigene Verletzungsprofil aus. Bitte einmal mit Verletzungen ausführen und die Ausgabe schicken – Wunden und Körperzonen sind bei Sky nicht dokumentiert und werden erst danach übernommen.

Hinweis: Die Vitalwerte stammen aus dem Spiel des Patienten und dienen nur der Dokumentation.

## Medic-Skripte (Pug Ambulance Job und andere)

Einschalten: *Einstellungen → Spielserver → „Medic-Skript anbinden“* (Vorgabe: aus). Läuft gleichzeitig die Sky-Anbindung, meldet nur diese.

**Von selbst** kommen Bewusstlosigkeit und Wiederbelebung an, wenn das Medic-Skript eines dieser offenen Ereignisse weiterführt:

- ESX: `esx:onPlayerDeath`, `esx:onPlayerSpawn`
- qb-ambulancejob und Ersatzskripte: `hospital:server:SetDeathStatus`, `SetLaststandStatus`, `RevivePlayer`, `TreatWounds` (Letzteres wird als „Wundversorgung“ eingetragen)

Der Anbieter schreibt, dass Pug Ambulance Job die üblichen Exports und Ereignisse von qb-ambulancejob weiterführt. Eine öffentliche Entwicklerdoku gibt es dafür nicht, deshalb bitte einmal auf dem eigenen Server ausprobieren. `Config.MedicAutoDeath = false` schaltet die automatischen Meldungen ab.

**Per Export** (Zeile in die offenen Bridge- oder Config-Dateien des Medic-Skripts, serverseitig):

```lua
CreateThread(function()
    exports.document_tablet:MedicTreatment(medic, patient, { title = 'Schussverletzung versorgt', content = 'Druckverband' })
    exports.document_tablet:MedicMedication(medic, patient, 'morphine')   -- Item-Name wie unter Medikamente & BtM
    exports.document_tablet:MedicVitals(medic, patient, { heart_rate = 92, systolic = 120, diastolic = 80, spo2 = 97 })
    exports.document_tablet:MedicDeath(patient, true)                     -- nur nötig, wenn die Ereignisse oben fehlen
end)
```

`medic` und `patient` sind Spieler-IDs. Der Medic muss am Tablet angemeldet sein. Der Name in den Akteneinträgen lässt sich mit `Config.MedicName` ändern.

## Pug Development (Polizei, MDT, Prison, DOJ)

Einschalten: *Einstellungen → Spielserver → „Pug Development anbinden“* (Vorgabe: aus), jede Funktion einzeln schaltbar. Genutzt werden nur Schnittstellen aus der [Doku von Pug](https://pugdocuments.gitbook.io/pug-development/scripts/police-job). Fehlt eine Resource, passiert nichts.

| Pug-Resource | Was passiert |
|---|---|
| `pug-prison` | Haftantritt, Entlassung und Ausbruch stehen im Haftbuch und in der Akte der gewählten Polizeibehörde. Bei Ausbruch wird eine Fahndung ausgeschrieben, beim nächsten Haftantritt wird sie geschlossen. |
| `pug-mdt` | Ein Systemeinbruch erscheint als Einsatz: erst ungefähr, nach vollständiger Rückverfolgung genau am Hacking-PC (`Config.PugDispatchHack`). |
| `pug-mdt` | Der Alarm einer Fälscherwerkstatt erscheint als Einsatz. Die Position ist absichtlich ungenau (`Config.PugDispatch.radius`). |
| `pug-mdt` | `/akte` zeigt Polizei und Justiz zusätzlich Bewährung und Führerscheinpunkte. |
| `pug-doj` | `/akte` zeigt einen offenen Haft- oder Durchsuchungsbefehl. |
| `pug-mdt` | Auf Wunsch wird der Dienst aus dem Pug MDT übernommen (eigener Schalter, Vorgabe: aus). |

Nicht angebunden, weil die Doku dafür keine ausreichende Schnittstelle beschreibt: Strafzettel, BOLOs sowie Patientenkarten und Berichte aus dem Pug MDT.

## Leitstelle tetrascript (tetra-core)

Wolfpack Documents und tetrascript sind zwei eigenständige Systeme. Jedes läuft allein; `document_tablet` hat **keine** Abhängigkeit zu tetra-core, und Wolfpack Documents bringt tetrascript weder mit noch installiert oder startet es. Die Verbindung entsteht nur, wenn beide auf dem Server laufen **und** sie ausdrücklich eingeschaltet wird: *Einstellungen → Spielserver → „Leitstelle tetrascript anbinden“* (Vorgabe: aus). Je Fraktion wird die Organisation der Leitstelle eingetragen (Vorgabe: Feuerwehr `fire`, Rettungsdienst `ems`, Polizei `police`).

- **FMS-Status**: Die Brücke hängt sich an den Hook `statusChanged` von tetra-core. Ist der Träger des Funkgeräts im Tablet angemeldet, erscheint sein Status (mit Rufname) im Websystem. Mit „Dienst automatisch mit Funkstatus“ beginnt Status 1–4 den Dienst, Status 6 beendet ihn.
- **Einsätze**: Die Brücke liest den Einsatzstand der Leitstelle aus der gemeinsamen Datenbank (Tabelle `tetra_dispatch_cad`, nur lesend) und überträgt neue bzw. geänderte Einsätze alle 20 Sekunden (einstellbar). Im Tablet unter *Leitstelle*: laufende und abgeschlossene Einsätze, Einheiten, Verlauf, Gefahren, passender Objektplan; „Einsatzbericht erstellen“ übernimmt Ort, Zeiten, Kräfte und Verlauf.
- Mit tetra-core ab Schnittstelle 2 (Branch `claude/sams-anbindung` von tetrascript, Export `GetApiVersion`) kommen Einsätze sofort über den Hook `incidentsChanged` statt alle 20 Sekunden. Zusätzlich lassen sich – jeweils einzeln einzuschalten, Vorgabe aus – der **FMS-Status bei Dienstbeginn/-ende** setzen und **Objektpläne mit Position als POI** ins Objektverzeichnis der Leitstelle übertragen. Ältere tetra-core-Stände funktionieren weiter wie oben.
- Läuft tetra-core nicht (oder die Anbindung ist aus), passiert nichts. tetra-core selbst kennt Wolfpack Documents nicht: Es bietet nur allgemeine Exports/Hooks an, die jede Ressource nutzen kann.

## Fälscherwerkstatt (optional)

Damit die Echtheitsprüfung im RP etwas bringt, können Kriminelle Dokumente fälschen. Einschalten und einstellen nur im Websystem unter *Administration → Fälschungen* (Hauptadministrator, Vorgabe: aus).

- **Werkstätten** sind geheime Orte (Rechner mit Drucker als Prop, keine Kartenmarkierung), angelegt im Websystem – am einfachsten im Spiel mit „Aktuelle Position übernehmen“.
- **Schwierigkeitsstufen**: vier Stufen (Einfach, Mittel, Schwer, Ausweise), jede mit eigenen Hürden. Im Websystem wird jeder Dokumentart eine Stufe oder „nicht fälschbar“ zugeordnet. Vorschlag: Briefe und Verträge einfach, Bescheinigungen mittel, Urkunden und Rezepte schwer, Ausweise am schwersten.
- **Ablauf**: Stufe wählen (das Menü zeigt Material, Originale, Bestand und die eigene Erfahrung), Dokument am Rechner ausfüllen, dann an die **Werkbank**. Dort entsteht das Blatt Handgriff für Handgriff mit der Maus.
- **Hürden je Stufe** (Material, Abstand, Arbeitszeit und Abklingzeit prüft der Server, die Originale das Websystem – schon vor der Arbeit, damit kein Material verloren geht):
  1. Verbrauchsmaterial (`forgery_paper`, `forgery_ink`, für Ausweise `forgery_card` und `forgery_foil`). Es ist auch bei misslungenem Druck weg.
  2. Echte Originale als Vorlage im Inventar, Anzahl je Stufe einstellbar (0–20, 0 = keins). Es zählen nur verschiedene echte Dokumente derselben Art: Mehrere Ausdrucke eines Dokuments zählen einmal, Fälschungen nie. Die Originale werden nicht verbraucht.
  3. Handarbeit an der Werkbank, 1 bis 8 Handgriffe je Stufe (siehe unten). Aus ihnen ergibt sich die Qualität.
  4. Erfahrung der Spielfigur: Unter der empfohlenen Erfahrung zittert die Hand stärker, der Spielraum ist kleiner und die Qualität sinkt.
  5. Mindest-Arbeitszeit: Vorher ist die Farbe nicht trocken.
  6. Abklingzeit je Spieler.
  7. Alarm-Risiko: Während der Arbeit geht ein anonymer Hinweis an die Polizei im Websystem, dazu das Server-Event `sams:forgeryAlert(src, coords, street)` für eigene Dispatch-Skripte.
  8. Höchste Qualität und Mindestqualität: Bei schweren Stufen ist nie alles perfekt. Unter der Mindestqualität ist das Stück unbrauchbar und das Material weg.
- **Werkbank**: Papier oder Rohling am Leuchttisch aussuchen, Farbe mischen, Druckfarben ausrichten, Lichtbild einsetzen, stempeln, Unterschrift nachziehen, Mikroschrift unter der Lupe scharfstellen, Hologrammfolie aufziehen, laminieren, zuschneiden, trocknen. Welche Handgriffe kommen, hängt von der Stufe und vom Dokument ab. Das eigene Original liegt als Vorlage daneben. *Umschalt* hält kurz die Luft an und beruhigt die Hand.
- **Erfahrung**: Jede Fälschung bringt der Spielfigur Punkte, gute Arbeit und schwere Stufen am meisten. Ränge: Anfänger, Lehrling, Geübt, Könner, Profi, Meisterfälscher. Der Hauptadministrator kann Punkte setzen, das Lerntempo ändern oder die Erfahrung ausschalten und die Werkbank im Browser ausprobieren.
- **Aufhören**: Vor dem ersten Handgriff gibt es das Material zurück, danach nicht mehr. Ist beim Abholen kein Platz im Inventar, bleibt das Blatt in der Werkstatt liegen, bis der Spieler sie wieder öffnet.
- Im **Fälscherrechner** trägt man Behörde, Vorlage, Person bzw. Inhaber/in, Aussteller und Inhalt ein. Die Unterschrift zieht man an der Werkbank nach. Das Blatt ist ein normales `sams_document`-Item.
- Die Fälschung sieht echt aus, aber ihr **Prüfcode existiert nicht** – die Echtheitsprüfung meldet „Kein Dokument gefunden … wahrscheinlich eine Fälschung“. Was an der Werkbank schiefgeht, bleibt auf dem Dokument **sichtbar**: schiefer Stempel, versetzte Druckfarben, krumme Schnittkante, Blasen unter der Folie, falscher Farbton, fehlende Mikroschrift am unteren Rand (echtes Sicherheitsmerkmal).
- Gefälschte Rezepte lassen sich in der Apotheke nicht automatisch einlösen.
- **Ab `sams_tablet` 1.16.0** ist mindestens Wolfpack Documents 1.49 nötig. Ältere `sams_tablet` laufen weiter mit Geschicklichkeitsprüfungen statt Werkbank und ohne Erfahrung; die Mängel richten sich dort nach der Qualität.
- **Ältere `sams_tablet` (vor 1.15.0)** zeigen im Menü nicht, wie viele Originale nötig sind, und erfahren erst nach der Arbeit, dass welche fehlen. Das Material ist dann weg.
- **Ältere `sams_tablet` (vor 1.13.0)** kennen keine Stufen. Sie arbeiten mit den Hürden der Stufe „Mittel“ und können nur einfache und mittlere Dokumente drucken.

Die Material-Items (mit Bildern) liegen in [`install/ox_inventory_items.lua`](install/ox_inventory_items.lua), Abschnitt B.

**Eigenes Crime-Skript andocken** (eigener Ort, eigenes Minispiel, ganz ohne Werkstatt):

```lua
exports.document_tablet:OpenForgery(source, { level = 'extreme', quality = 82 })     -- Fälscherrechner öffnen, Spieler füllt selbst aus
exports.document_tablet:OpenForgery(source, { type = 'attest', bench = true })             -- mit Werkbank: der Spieler arbeitet selbst
exports.document_tablet:CreateForgery(source, { type = 'attest', quality = 70, issuer = { name = 'Dr. Karl Kopie' }, fields = { … } })
exports.document_tablet:GetForgeryOptions('attest')                                 -- Stufen, Hürden und Felder
exports.document_tablet:GetForgerySkill(source)                                     -- Erfahrung der Spielfigur
AddEventHandler('sams:forgeryCreated', function(source, info) end)
AddEventHandler('sams:forgeryFailed', function(source, why) end)                -- 'failed' oder 'cancelled'
```

Alle Felder und Beispiele: [`docs/API.md`](../../docs/API.md), Abschnitt 6.

## Hacking-PC (optional)

An geheimen Hacking-PCs können Kriminelle ins Behördennetz einbrechen und echte Dokumente und Akteneinträge anlegen oder löschen. Einschalten und einstellen nur im Websystem unter *Administration → Systemeinbrüche* (Hauptadministrator, Vorgabe: aus).

- **Orte** legst du wie bei den Fälscherwerkstätten an, am einfachsten im Spiel mit „Aktuelle Position übernehmen“. Es gibt keine Kartenmarkierung.
- **Hürden:**
  1. `hack_usb` und `hack_decoder` im Inventar. Beide sind nach der Einwahl weg; ein abgelehnter Versuch kostet nichts.
  2. Ein echter, gültiger Dienstausweis der Behörde als `sams_document`-Item. Fälschungen und stornierte Ausweise öffnen nichts.
  3. Vier Sicherheitsstufen im Terminal: eine simulierte Kommandozeile mit Befehlen und eigenen Skripten. Jede Eingabe prüft das Websystem, der Client kennt die Lösung nie.
  4. Rückverfolgung: läuft mit der Zeit und springt bei jedem Fehler. Bei 100 % ist die Verbindung weg.
  5. Abklingzeit je Person, Sperre für alle nach einem Einbruch, auf Wunsch Mindestzahl an Polizei im Dienst.
- **Am Rechner bleiben:** Wer sich mehr als 4 Meter entfernt oder bewusstlos wird, verliert die Verbindung.
- **Danach** landen die Ausdrucke der angelegten Dokumente im Inventar (abschaltbar, nicht nach einer Rückverfolgung).
- **Dispatch:** Server-Event `sams:hackAlert(src, coords, street, level)` mit `level` 1 (Angriff bemerkt) oder 2 (Anschluss ermittelt). Mit Pug MDT entsteht der Einsatz von selbst.

Die Items (mit Bildern) liegen in [`install/ox_inventory_items.lua`](install/ox_inventory_items.lua), Abschnitt B.

**Eigenes Crime-Skript andocken:**

```lua
exports.document_tablet:OpenHack(source, { faction = 'lspd', level = 'extreme' })   -- Terminal öffnen, ohne Hacking-PC und Gegenstände
exports.document_tablet:InjectDocument(source, { type = 'schreiben', faction = 'lspd', fields = { … } })
AddEventHandler('sams:hackDone', function(source, info) end)
```

Alle Felder und Beispiele: [`docs/API.md`](../../docs/API.md), Abschnitt 8.

## Dienstausweis als Karte

Dienstausweise erscheinen nicht auf dem Klemmbrett, sondern als Karte in der Hand (Animation `Config.Anim.card`). Klicken dreht die Karte um (Vorder-/Rückseite), Ziehen mit der Maus neigt und dreht sie frei, Leertaste/Pfeiltasten drehen ebenfalls. Beim „Zeigen“ sieht die andere Person die Karte genauso. Welche Dokumentarten als Karte gelten, steht in der Dokumentart (`'card' => true`).

## Unterschreiben auf dem Ausdruck

- Dokument-Item benutzen → unten auf dem Klemmbrett erscheinen die offenen Unterschriftsfelder („✍ Unterschrift betroffene Person“). Anklicken, mit der Maus unterschreiben, „Unterschreiben“.
- Unterschreiben darf, wer das Blatt im Inventar hat oder wem es gerade gezeigt wurde (10 Minuten lang). Der Name kommt aus ESX (Vor- und Nachname des Charakters), sonst der Spielername.
- Jede Unterschrift ist sofort endgültig und im Websystem gespeichert – alle Ausdrucke zeigen sie. Sind alle Felder unterschrieben, ist das Dokument abgeschlossen. „Abschließen“ (zweimal klicken) beendet es vorher, z. B. wenn die Unterschrift verweigert wird; das darf nur, wer das Blatt besitzt.
- Dokumente ohne eigenes Unterschriftsfeld können als „Empfang bestätigt“ unterschrieben werden (Zusatzblatt).

## Apotheke

- Ein ausgedrucktes Rezept (Dokument-Item) wird an einer Apotheke aus `Config.Pharmacies` eingelöst – per ox_target am Apotheken-Ped oder mit Taste E.
- Das Websystem ordnet jede Rezeptzeile einem Artikel aus *Medikamente & BtM* zu und gibt die dort eingetragenen **ox_inventory-Items** aus (Feld „ox_inventory-Item“ und „Items je Einheit“). Artikel ohne Item gibt es nur in der Klinik.
- „2x Ibuprofen …“ in der Rezeptzeile = zwei Einheiten. Betäubungsmittel gibt es nur auf dem BtM-Rezept. Rezepte gelten 28 Tage (BtM 7 Tage, einstellbar).
- Der Bestand wird ausgebucht (bei BtM im BtM-Buch). Jede Position lässt sich nur einmal einlösen; das Rezept bleibt als Beleg im Inventar und ist als „eingelöst“ gekennzeichnet.
- Die Medikamenten-Items selbst (z. B. `painkillers`) müssen in `ox_inventory/data/items.lua` existieren – ihre Wirkung regelt dein Medizin-Script.

## Eigene Resourcen andocken

`document_tablet` ist die Brücke für alle weiteren Skripte auf dem Server: Sie brauchen **keinen eigenen Schlüssel** und keine eigene Verbindung zum Websystem. Exports nur **serverseitig** und aus einem Thread (`CreateThread`) aufrufen, denn sie warten auf die Antwort.

```lua
-- Allgemein: jeder Aufruf aus docs/API.md
local res = exports.document_tablet:Call('person', { citizen_id = 'ABC123' })

-- Kurzformen
exports.document_tablet:GetUser(source)                         -- Konto des Spielers im Dokumentensystem (oder nil)
exports.document_tablet:GetOnDuty('lspd')                       -- wer ist im Dienst (ID, Code oder Kürzel; nil = alle)
exports.document_tablet:SetDuty(source, true)                   -- Dienst für das eigene Konto des Spielers
exports.document_tablet:VerifyDocument('ABCD1234')              -- Echtheitsprüfung
exports.document_tablet:GetDocument(source, slot)               -- Dokument-Item im Inventarplatz
exports.document_tablet:PersonCheck('ABC123')
exports.document_tablet:WantedCheck({ plate = 'SAMS123' })
exports.document_tablet:AddRecordEntry({ faction = 'sams', citizen_id = 'ABC123', title = 'Behandlung im Krankenbett', content = '…' }, source)
exports.document_tablet:SendAlert('lspd', 'Blitzer A1', 'SAMS123 mit 142 km/h', { on_duty = true })
exports.document_tablet:CreateRequest({ from = 'lspd', to = 'sams', subject = 'Blutentnahme', body = '…' }, source)
exports.document_tablet:CreateWanted({ faction = 'lspd', kind = 'vehicle', plate = 'SAMS123', reason = 'Flucht vor Kontrolle', danger = 1 })
exports.document_tablet:CloseWanted(id, 'gestellt')
exports.document_tablet:GetLaws(nil, 'Raub')
```

**Alle Bereiche (ab 1.17.0, Websystem ab 1.51).** Für jeden Aufruf gibt es eine Kurzform `Name(data, source?)`. Mit `source` handelt der Spieler, und sein Rang entscheidet mit. Ohne `source` handelt der Server.

```lua
exports.document_tablet:ClockIn(source)                                   -- einstempeln (nur die Spieler-ID genügt)
exports.document_tablet:ClockOut({ citizen_id = 'ABC123' })               -- für ein Konto ausstempeln, auch ohne Tablet-Anmeldung
exports.document_tablet:CreateUser({ faction = 'LSPD', name = 'Max Muster', rank = 'Officer', citizen_id = 'ABC123' })
exports.document_tablet:SetRank({ citizen_id = 'ABC123', step = 1 })      -- befördern
exports.document_tablet:SaveRecord({ faction = 'LSPD', citizen_id = 'ABC123', first_name = 'Max', last_name = 'Muster' })
exports.document_tablet:CreateInvoice({ citizen_id = 'ABC123', items = { { text = 'Falschparken', price = 80, reason = 'Pillbox Hill' } }, send = true }, source)
exports.document_tablet:RegisterVehicle({ faction = 'DMV', plate = 'LS204XY', model = 'Buffalo', citizen_id = 'ABC123', name = 'Max Muster' })
exports.document_tablet:RegisterAircraft({ faction = 'TAS', callsign = 'Air Rescue 2', registration = 'N-TAS2', kind = 'Hubschrauber' })
exports.document_tablet:FileFlight({ faction = 'TAS', registration = 'N-PRIV7', pilot_name = 'Max Muster', from = 'LSIA', to = 'Sandy Shores' })
exports.document_tablet:StartFlight({ registration = 'N-PRIV7' })
exports.document_tablet:EndFlight({ registration = 'N-PRIV7' })
```

Alle Namen, Angaben und Beispiele: [`docs/API.md`](../../docs/API.md), Abschnitt 3, oder im Portal unter *Administration → Schnittstellen → Alle Aufrufe*.

Ereignisse aus dem Websystem (alle 10 Sekunden abgeglichen, `Config.EventRelay`):

```lua
AddEventHandler('sams:event', function(name, data, id) print(name, json.encode(data)) end)
AddEventHandler('sams:event:document.issued', function(data) … end)
AddEventHandler('sams:event:wanted.created', function(data) … end)
AddEventHandler('sams:event:flight.planned', function(flug) … end)          -- ebenso vehicle.registered, custody.intake, user.created …
AddEventHandler('sams:dutyChanged', function(src, onDuty) … end) -- sofort, nur Spieler dieses Servers
```

Für Skripte außerhalb des Spielservers (Discord-Bot, Webseite) gibt es eigene Schlüssel mit Rechten und Webhooks unter **Administration → Schnittstellen**.

## Exports

```lua
-- clientseitig
exports.document_tablet:openTablet()
exports.document_tablet:closeTablet()
exports.document_tablet:toggleDuty()
```
