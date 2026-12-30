--[[
    Wolfpack Documents Tablet – Einstellungen

    Adresse und API-Schlüssel des Websystems gehören NICHT hierher, sondern in die server.cfg
    (nur der Server kennt sie, Spieler können sie nicht auslesen):

        set sams_url "https://sams.deinserver.de"
        set sams_api_key "Wert von API_KEY aus der .env des Websystems"

    Betrieb ohne Webseite (Resource document_system im selben Server, kein Schlüssel nötig):

        set sams_url "local"
]]

Config = {}

-- Befehlsnamen: Die Namen werden im Websystem eingestellt (Einstellungen → Spielserver) und beim Start der Resource
-- übernommen. Die Werte hier gelten nur, solange das Websystem nicht erreichbar ist; nil schaltet einen Befehl ganz ab.

-- Tablet öffnen: Befehl (nil = kein Befehl) und/oder Item
Config.Command = 'tablet'
Config.TabletItem = 'document_tablet'  -- ältere Tablets (sams_tablet) gelten weiter
-- Befehl nur erlauben, wenn das Tablet-Item im Inventar ist
Config.CommandRequiresItem = true

-- Nur ohne Webseite (sams_url "local"): Bürgerportal und Echtheitsprüfung im Tablet öffnen, ohne Dienstzugang
Config.PortalCommand = 'buergerportal'
Config.VerifyCommand = 'echtheit'

-- Item, das beim Drucken ausgegeben wird
Config.DocumentItem = 'sams_document'

-- Drucker
Config.UseTarget = true                -- ox_target verwenden, falls gestartet (sonst Taste E)
Config.InteractDistance = 1.6          -- Meter
Config.PrintDuration = 4500            -- Druckdauer in ms (Fortschrittsbalken)
Config.PrinterSyncInterval = 60        -- Sekunden: Drucker-Liste vom Websystem abgleichen
Config.JobPollInterval = 6             -- Sekunden: neue Druckaufträge prüfen (Benachrichtigung)
Config.WaypointOnPrint = true          -- Wegpunkt zum Drucker setzen, wenn ein Auftrag bereitliegt
Config.PrinterBlip = { sprite = 184, color = 1, scale = 0.7, label = 'Drucker' }

-- Dienstzeit: Befehl zum Stempeln (nil = aus) und automatisches Ausstempeln beim Verlassen des Servers
Config.DutyCommand = 'dienst'
Config.DutyEndOnDisconnect = true

-- Apotheke: Rezepte (Dokument-Items) gegen Medikamenten-Items einlösen.
-- Welche ox_inventory-Items es gibt, wird im Websystem unter „Medikamente & BtM“ je Artikel eingetragen.
Config.Pharmacies = {
    { name = 'Apotheke Pillbox Hill', coords = vec4(318.6, -585.4, 43.28, 160.0), ped = 's_m_m_doctor_01', blip = true },
}
Config.PharmacyBlip = { sprite = 51, color = 2, scale = 0.7 }
Config.PharmacyDuration = 3000         -- ms Fortschrittsbalken beim Einlösen

-- Fahndung: Kennzeichenabfrage per Befehl (nil = aus); nur für Konten mit dem Recht „Fahndungen einsehen“
Config.WantedCommand = 'kennzeichen'
Config.WantedRequiresDuty = true       -- nur im Dienst

-- Akte am nächsten Spieler (/akte). Name des Befehls, Reichweite und Schalter (nur im Dienst, nur mit Job)
-- werden im Websystem unter Einstellungen → Spielserver gepflegt; nil = Befehl aus.
Config.AkteCommand = 'akte'

-- Rechnungen ins Spiel (esx_billing): Society-Konto und Abgleich stellt das Websystem ein (Einstellungen → Spielserver).
-- Absender-Kennung in der Tabelle billing (esx_billing braucht keinen angemeldeten Absender für Society-Rechnungen).
Config.BillSender = 'sams'

-- Medic-Skript (Einstellungen → Spielserver → „Medic-Skript anbinden“), z. B. Pug Ambulance Job
Config.MedicName = ''                  -- Name in den Akteneinträgen; leer = von selbst (Pug Ambulance Job bzw. Medic-Skript)
Config.MedicAutoDeath = true           -- Bewusstlos/Wiederbelebt über die offenen ESX-/qb-ambulancejob-Ereignisse; false = nur über Exports

-- Pug MDT: Einsatz bei einem Fälscher-Alarm (liegt absichtlich nur ungefähr bei der Werkstatt)
Config.PugDispatch = { title = 'Anonymer Hinweis', message = 'Verdächtige Druckaktivität', code = '10-66', priority = 2, radius = 120 }
-- Pug MDT: Einsatz bei einem Systemeinbruch (erst ungefähr; nach vollständiger Rückverfolgung genau am Hacking-PC)
Config.PugDispatchHack = { title = 'Cyber-Angriff', message = 'Angriff auf das Behördennetz', traced = 'Anschluss des Angreifers ermittelt', code = '10-90', priority = 1, radius = 250 }

-- Andock-Schnittstelle für eigene Resourcen: Ereignisse aus dem Websystem als Server-Events weitergeben
-- (AddEventHandler('sams:event', function(name, data) … end)). false = keine Abfrage.
Config.EventRelay = true
Config.EventRelayInterval = 10         -- Sekunden

-- Dokument zeigen: maximale Entfernung zum anderen Spieler
Config.ShowDistance = 3.0

-- Animationen
Config.Anim = {
    -- Fälscherwerkstatt: am Rechner tippen (lib.progressBar-Format)
    forge = { dict = 'anim@heists@prison_heiststation@cop_reactions', clip = 'cop_b_idle', flag = 1 },
    tablet = {
        dict = 'amb@code_human_in_bus_passenger_idles@female@tablet@base', clip = 'base',
        prop = 'prop_cs_tablet', bone = 60309, pos = vec3(0.03, 0.002, -0.0), rot = vec3(10.0, 160.0, 0.0),
    },
    clipboard = {
        dict = 'missfam4', clip = 'base',
        prop = 'p_amb_clipboard_01', bone = 36029, pos = vec3(0.16, 0.08, 0.1), rot = vec3(-130.0, -50.0, 0.0),
    },
    -- Ausweis/Karte vorzeigen (Dienstausweis)
    card = {
        dict = 'paper_1_rcm_alt1-9', clip = 'player_one_dual-9',
        prop = 'prop_franklin_dl', bone = 57005, pos = vec3(0.1, 0.02, -0.03), rot = vec3(-90.0, 170.0, 78.0),
    },
    printer = { scenario = 'PROP_HUMAN_PARKING_METER' },
}

-- Texte
Config.Text = {
    -- Fälscherwerkstatt
    forgeUse = '[E] Rechner benutzen',
    forgeChoose = 'Was willst du nachmachen?',
    forgeNeedsOriginal = 'Echtes Original als Vorlage nötig',
    forgeNeedsOriginals = '%d verschiedene echte Originale derselben Art nötig',
    forgeSkill = 'Erfahrung: %s',
    forgeSkillText = 'Gelungen: %d, davon sehr gut: %d',
    forgeTooHard = 'Dafür fehlt dir Übung, empfohlen ab: %s',
    forgeSteps = 'Handgriffe',
    forgeTime = 'Arbeitszeit',
    forgeMinTime = 'mindestens %d s',
    forgeChecks = 'Feinheit',
    forgeDifficulty = { easy = 'leicht', medium = 'mittel', hard = 'schwer', extreme = 'sehr schwer' },
    forgeNothing = 'Hier lässt sich gerade nichts drucken.',
    forgeBusy = 'Du bist schon beschäftigt.',
    forgeCooldown = 'Hier war gerade erst Betrieb. Versuch es in %d Minuten wieder.',
    forgeMaterial = 'Dir fehlt Material: %dx %s.',
    forgeOldWeb = 'Das Websystem ist zu alt für die Werkbank (nötig: 1.49).',
    forgeRefunded = 'Du packst alles wieder ein.',
    forgeAborted = 'Abgebrochen. Was schon verarbeitet war, ist weg.',
    forgeFailed = 'Das Stück ist unbrauchbar, das Material ist hinüber.',
    forgeDone = 'Du steckst ein: %s',
    -- Hacking-PC
    hackUse = '[E] Rechner benutzen',
    hackNothing = 'Hier gibt es gerade keine Verbindung.',
    hackBusy = 'Du bist schon beschäftigt.',
    hackItems = 'Dir fehlt: %dx %s.',
    hackConnect = 'Verbindung wird aufgebaut …',
    hackLost = 'Die Verbindung ist abgerissen.',
    hackPrint = 'Der Drucker wirft %s aus.',
    printerTarget = 'Drucker benutzen',
    printerHelp = '[E] Drucker benutzen',
    noJobs = 'Am Drucker liegen keine Dokumente für dich.',
    loginHint = 'Melde dich im Tablet an, um deine Druckaufträge abzuholen.',
    printing = 'Dokument wird gedruckt …',
    pickedUp = 'Du hast %s erhalten.',
    jobReady = 'Dein Dokument liegt am Drucker „%s“ bereit.',
    noTablet = 'Du hast kein Tablet dabei.',
    offline = 'Das Dokumentensystem ist gerade nicht erreichbar.',
    noSpace = 'Du hast keinen Platz im Inventar.',
    nobodyNear = 'Niemand in der Nähe.',
    showed = 'Du zeigst das Dokument.',
    dutyOn = 'Du bist jetzt im Dienst.',
    dutyOff = 'Du bist jetzt außer Dienst (%s).',
    dutyLogin = 'Melde dich zuerst im Tablet an, um zu stempeln.',
    pharmacyTarget = 'Rezept einlösen',
    pharmacyHelp = '[E] Rezept einlösen',
    noPrescription = 'Du hast kein Rezept dabei.',
    redeeming = 'Rezept wird eingelöst …',
    redeemed = 'Erhalten: %s',
    wantedNone = '%s: keine Fahndung.',
    wantedNoVehicle = 'Kein Fahrzeug vor dir. Kennzeichen mit angeben, z. B. ABC123.',
    akteNoPlayerData = 'Spielerdaten nicht verfügbar (ESX nicht gestartet?).',
    akteOpen = 'Akte im Tablet öffnen',
    akteCreate = 'Akte anlegen und öffnen',
    akteNone = 'Keine Akte vorhanden',
    akteNoRight = 'Du darfst keine Akten anlegen.',
    akteJob = 'Aktenabruf nur im passenden Job.',
    billReceived = 'Neue Rechnung: %s über $%s. Bezahlen im Rechnungsmenü.',
    wantedDuty = 'Fahndungsabfragen nur im Dienst.',
    vehicleOwner = '%s: %s · Halter/in %s (%s)',
    signed = 'Unterschrift gespeichert.',
    skyOff = 'Die Sky-Ambulance-Anbindung ist ausgeschaltet.',
    skyNoVitals = 'Keine Vitalwerte vom Patienten (Sky Ambulance ab Version 2.37 nötig).',
    skyVitals = 'Vitalwerte übernehmen',
    skyTreat = 'Behandeln (Sky Ambulance)',
    skyTreatFail = 'Behandlung nicht möglich: %s',
    finalized = 'Dokument abgeschlossen – es kann nicht mehr geändert werden.',
    signNoAccess = 'Du hast dieses Dokument nicht (mehr) vor dir.',
    signInvalid = 'Die Unterschrift konnte nicht übertragen werden.',
}
