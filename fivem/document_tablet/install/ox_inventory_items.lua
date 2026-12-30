--[[
    Wolfpack Documents – Items für ox_inventory
    1. Den Inhalt in ox_inventory/data/items.lua einfügen (innerhalb der return { … }-Tabelle).
    2. Alle Bilder aus install/images/ nach ox_inventory/web/images/ kopieren.
    3. ox_inventory neu starten.

    Abschnitte:
      A  Pflicht: Tablet und Dokument
      B  Fälscherwerkstatt (nur nötig, wenn Fälschungen im Websystem eingeschaltet sind)
         und Hacking-PC (nur nötig, wenn Systemeinbrüche eingeschaltet sind)
      C  Medikamente für die Apotheke (optional; im Websystem unter „Medikamente & BtM“ beim Artikel eintragen
         oder dort mit „Standard-Items eintragen“ automatisch zuordnen). Die Wirkung regelt euer Medizin-Script –
         beim Einnehmen löst document_tablet nur das Ereignis 'sams:medicationTaken' (Client) aus.
]]

-- ============================================================ A  Tablet und Dokument

['document_tablet'] = {
    label = 'DocumentTablet',
    weight = 600,
    stack = false,
    close = true,
    description = 'Dienst-Tablet mit Zugang zum Dokumentensystem',
    client = { export = 'document_tablet.useTablet' },
},

-- Tablets von früher (Item-Name bis Version 1.17). Behalten, solange noch welche im Umlauf sind: Ohne den Eintrag
-- entfernt ox_inventory sie aus den Taschen der Spieler. Auf einem neuen Server weglassen.
['sams_tablet'] = {
    label = 'DocumentTablet',
    weight = 600,
    stack = false,
    close = true,
    description = 'Dienst-Tablet mit Zugang zum Dokumentensystem',
    client = { export = 'document_tablet.useTablet' },
},

['sams_document'] = {
    label = 'Dokument',
    weight = 5,
    stack = false,
    close = true,
    consume = 0,
    description = 'Ein ausgedrucktes Dokument',
    client = { export = 'document_tablet.useDocument' },
},

-- ============================================================ B  Fälscherwerkstatt

['forgery_paper'] = {
    label = 'Sicherheitspapier (Rohling)',
    weight = 50,
    stack = true,
    close = true,
    description = 'Unbedrucktes Papier mit Guillochen und Wasserzeichen. Woher hast du das?',
},

['forgery_card'] = {
    label = 'Kartenrohling mit Chip',
    weight = 10,
    stack = true,
    close = true,
    description = 'Blanke Kunststoffkarte, wie sie Behörden für Ausweise verwenden.',
},

['forgery_foil'] = {
    label = 'Hologrammfolie',
    weight = 5,
    stack = true,
    close = true,
    description = 'Schillernde Sicherheitsfolie mit Sternmuster. Auf dem freien Markt gibt es die nicht.',
},

-- Systemeinbruch am Hacking-PC (Administration → Systemeinbrüche)
['hack_usb'] = {
    label = 'Präparierter USB-Stick',
    weight = 20,
    stack = true,
    close = true,
    description = 'Ein Einbruchswerkzeug für gesicherte Netze. Funktioniert genau einmal.',
},

['hack_decoder'] = {
    label = 'Ausweis-Dekoder',
    weight = 350,
    stack = true,
    close = true,
    description = 'Liest den Chip echter Dienstausweise aus. Brennt beim Einwählen durch.',
},

['forgery_ink'] = {
    label = 'Spezialtoner',
    weight = 250,
    stack = true,
    close = true,
    description = 'Tonerkartusche für hochauflösenden Farbdruck',
},

-- ============================================================ C  Medikamente (optional)

['sams_ibuprofen600'] = { label = 'Ibuprofen 600 mg', weight = 40, stack = true, close = true, consume = 1, description = 'Schmerzmittel, Filmtabletten', client = { export = 'document_tablet.useMedication' } },
['sams_ibuprofen400'] = { label = 'Ibuprofen 400 mg', weight = 40, stack = true, close = true, consume = 1, description = 'Schmerzmittel, Filmtabletten', client = { export = 'document_tablet.useMedication' } },
['sams_paracetamol']  = { label = 'Paracetamol 500 mg', weight = 40, stack = true, close = true, consume = 1, description = 'Schmerz- und Fiebermittel', client = { export = 'document_tablet.useMedication' } },
['sams_metamizol']    = { label = 'Metamizol 500 mg', weight = 40, stack = true, close = true, consume = 1, description = 'Starkes Schmerzmittel (Novaminsulfon)', client = { export = 'document_tablet.useMedication' } },
['sams_tramadol']     = { label = 'Tramadol 50 mg', weight = 40, stack = true, close = true, consume = 1, description = 'Opioid-Schmerzmittel, Kapseln', client = { export = 'document_tablet.useMedication' } },
['sams_morphin']      = { label = 'Morphin 10 mg (BtM)', weight = 40, stack = true, close = true, consume = 1, description = 'Betäubungsmittel – nur auf BtM-Rezept', client = { export = 'document_tablet.useMedication' } },
['sams_oxycodon']     = { label = 'Oxycodon 10 mg (BtM)', weight = 40, stack = true, close = true, consume = 1, description = 'Betäubungsmittel – nur auf BtM-Rezept', client = { export = 'document_tablet.useMedication' } },
['sams_fentanyl']     = { label = 'Fentanyl-Ampulle (BtM)', weight = 20, stack = true, close = true, consume = 1, description = 'Betäubungsmittel zur Injektion – nur durch Fachpersonal', client = { export = 'document_tablet.useMedication' } },
['sams_amoxicillin']  = { label = 'Amoxicillin 1000 mg', weight = 40, stack = true, close = true, consume = 1, description = 'Antibiotikum, Filmtabletten', client = { export = 'document_tablet.useMedication' } },
['sams_ondansetron']  = { label = 'Ondansetron 4 mg', weight = 30, stack = true, close = true, consume = 1, description = 'Mittel gegen Übelkeit, Schmelztabletten', client = { export = 'document_tablet.useMedication' } },
['sams_salbutamol']   = { label = 'Salbutamol-Spray', weight = 80, stack = true, close = true, consume = 1, description = 'Asthmaspray 100 µg', client = { export = 'document_tablet.useMedication' } },
['sams_cetirizin']    = { label = 'Cetirizin 10 mg', weight = 30, stack = true, close = true, consume = 1, description = 'Mittel gegen Allergien', client = { export = 'document_tablet.useMedication' } },
['sams_bepanthen']    = { label = 'Wund- und Heilsalbe', weight = 60, stack = true, close = true, consume = 1, description = 'Salbe zur Wundversorgung, 20 g', client = { export = 'document_tablet.useMedication' } },
['sams_bandage']      = { label = 'Mullbinde', weight = 50, stack = true, close = true, consume = 1, description = 'Verbandsmaterial', client = { export = 'document_tablet.useMedication' } },
