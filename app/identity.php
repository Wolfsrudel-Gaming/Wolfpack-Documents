<?php
declare(strict_types=1);
defined('SAMS_ROOT') || exit;

/**
 * Ausweise als Karte (im Spiel drehbar, Vorder- und Rückseite). Gezeichnet werden sie in app/identity_faces.php mit den
 * Werkzeugen aus app/idcard.php – je nach Gestaltung (doc_us) nach US-amerikanischem oder europäischem Aufbau.
 *
 * Führerschein, Lizenzkarten und Waffenschein-Karte hängen am Lizenzregister: Beim Ausstellen wird der Eintrag angelegt
 * bzw. verlängert, damit die Polizei ihn bei der Personenabfrage sieht. Ist die Lizenz gesperrt oder entzogen, gibt es keine Karte.
 */

/** Alle Ausweisarten: Schlüssel => Anfangsbuchstabe der Ausweisnummer. */
const IDENTITY_TYPES = ['gov_ausweis' => 'I', 'gov_fuehrerschein' => 'D', 'gov_reisepass' => 'P', 'gov_aufenthalt' => 'R', 'gov_lizenz' => 'L', 'gov_behinderung' => 'H', 'gov_presse' => 'M',
    'pd_waffenkarte' => 'W', 'doj_anwaltsausweis' => 'B', 'med_versicherung' => 'V', 'med_notfall' => 'E', 'med_organspende' => 'O', 'besucherausweis' => 'G'];

/** Fahrzeugklassen: Schlüssel => [Bezeichnung, Klasse deutsch, Klasse USA]. */
const DRIVER_CLASSES = [
    'pkw'      => ['Pkw', 'B', 'C'],
    'motorrad' => ['Motorrad', 'A', 'M'],
    'lkw'      => ['Lkw', 'C', 'A'],
    'bus'      => ['Bus / Personenbeförderung', 'D', 'B'],
];

/** Lizenzkarten der Verwaltung: Bezeichnung (wie im Lizenzregister) => [Motiv, Farbe, dunkle Farbe]. */
const LICENSE_CARDS = [
    'Bootsführerschein'  => ['anchor', '#1f6f9c', '#0c3c5c'],
    'Flugschein (PPL)'   => ['plane', '#3c6fb5', '#163a70'],
    'Hubschrauberlizenz' => ['heli', '#4a7f8f', '#1b444f'],
    'Taxischein'         => ['taxi', '#c79a1c', '#5d4506'],
    'Jagdschein'         => ['scope', '#5c7f3a', '#2c431a'],
    'Angelschein'        => ['fish', '#2f8a83', '#114b47'],
];

/** Zugangsberechtigungen auf dem Dienstausweis je Fraktionsart. */
const ID_ACCESS_OPTIONS = [
    'medical'    => ['klinik' => 'Klinik', 'op' => 'OP-Bereich', 'intensiv' => 'Intensivstation', 'btm' => 'BtM-Schrank', 'heli' => 'Hubschrauberlandeplatz', 'leitung' => 'Verwaltung / Leitung'],
    'police'     => ['wache' => 'Wache', 'zellen' => 'Gewahrsam', 'waffen' => 'Waffenkammer', 'asservaten' => 'Asservatenkammer', 'heli' => 'Hubschrauberlandeplatz', 'leitung' => 'Verwaltung / Leitung'],
    'justice'    => ['gericht' => 'Gerichtsgebäude', 'saal' => 'Sitzungssäle', 'archiv' => 'Aktenarchiv', 'zellen' => 'Gewahrsam', 'leitung' => 'Verwaltung / Leitung'],
    'law'        => ['kanzlei' => 'Kanzleiräume', 'archiv' => 'Aktenarchiv', 'leitung' => 'Verwaltung / Leitung'],
    'fire'       => ['wache' => 'Wache', 'halle' => 'Fahrzeughalle', 'atemschutz' => 'Atemschutzwerkstatt', 'gefahrgut' => 'Gefahrgutlager', 'leitung' => 'Verwaltung / Leitung'],
    'rescue'     => ['wache' => 'Wache', 'halle' => 'Fahrzeughalle', 'hangar' => 'Hangar', 'tauch' => 'Tauchlager', 'heli' => 'Hubschrauberlandeplatz', 'leitung' => 'Verwaltung / Leitung'],
    'government' => ['dienst' => 'Dienstgebäude', 'archiv' => 'Aktenarchiv', 'kasse' => 'Kasse', 'leitung' => 'Verwaltung / Leitung'],
];

/** Alle Berechtigungen (zum Beschriften bestehender Ausweise). */
function id_access_all(): array
{
    return array_merge(...array_values(ID_ACCESS_OPTIONS));
}

/** Dienstausweis-Formular: nur die Berechtigungen anbieten, die es in dieser Fraktion gibt. */
function id_access_form(array $type, ?string $kind = null): array
{
    if (($type['key'] ?? '') !== 'dienstausweis') {
        return $type;
    }
    $own = ID_ACCESS_OPTIONS[$kind ?? faction_kind()] ?? ID_ACCESS_OPTIONS['medical'];
    foreach ($type['fields'] as &$f) {
        if (($f['name'] ?? '') === 'access') {
            $f['options'] = array_intersect_key($f['options'], $own);
        }
    }
    return $type;
}

function document_types_identity(): array
{
    $us = doc_us();
    $photo = [
        ['type' => 'heading', 'label' => 'Lichtbild'],
        ['name' => 'photo_file', 'label' => 'Foto hochladen (empfohlen)', 'type' => 'image', 'width' => 'half', 'hint' => 'Wird verkleinert und im Ausweis gespeichert – erscheint immer, auch beim „Als Bild speichern“.'],
        ['name' => 'photo', 'label' => 'oder Foto-URL (optional, sonst Initialen)', 'type' => 'text', 'placeholder' => 'https://…/foto.png', 'width' => 'half'],
    ];
    $t = fn(string $n, string $l, array $o = []) => $o + ['name' => $n, 'label' => $l, 'type' => 'text', 'width' => 'half'];
    $sel = fn(string $n, string $l, array $opts, array $o = []) => $o + ['name' => $n, 'label' => $l, 'type' => 'select', 'width' => 'quarter', 'options' => array_combine($opts, $opts)];
    $head = fn(string $l) => ['type' => 'heading', 'label' => $l];
    $body = [
        ['name' => 'groesse', 'label' => 'Größe (cm)', 'type' => 'number', 'width' => 'quarter'],
        ['name' => 'gewicht', 'label' => 'Gewicht (kg)', 'type' => 'number', 'width' => 'quarter'],
        ['name' => 'augen', 'label' => 'Augenfarbe', 'type' => 'select', 'width' => 'quarter', 'options' => ['' => '–', 'braun' => 'braun', 'blau' => 'blau', 'grün' => 'grün', 'grau' => 'grau', 'haselnuss' => 'haselnuss', 'schwarz' => 'schwarz']],
        ['name' => 'haare', 'label' => 'Haarfarbe', 'type' => 'select', 'width' => 'quarter', 'options' => ['' => '–', 'schwarz' => 'schwarz', 'braun' => 'braun', 'blond' => 'blond', 'rot' => 'rot', 'grau' => 'grau', 'weiß' => 'weiß', 'gefärbt' => 'gefärbt', 'keine' => 'keine']],
    ];
    $donor = ['name' => 'organspender', 'label' => 'Organspender/in (rotes Herz auf der Karte)', 'type' => 'checkbox', 'width' => 'half'];
    $until = ['name' => 'valid_until', 'label' => 'Gültig bis', 'type' => 'date', 'required' => true, 'width' => 'quarter'];
    $def = fn(string $title, string $code, $kinds, string $role, string $category, array $fields, array $o = []) => $o + [
        'title' => $title, 'short' => $title, 'code' => $code, 'category' => $category, 'role' => $role, 'kinds' => $kinds, 'patient' => 'required',
        'template' => 'idkarte', 'card' => true, 'valid' => 'valid_until', 'fields' => $fields];

    $classes = [];
    foreach (DRIVER_CLASSES as $k => [$label, $de, $am]) {
        $classes[$k] = 'Klasse ' . ($us ? $am : $de) . ' – ' . $label;
    }
    $gov = ['government'];
    $id = 'Ausweise';
    return [
        'gov_ausweis' => $def('Personalausweis', 'PA', $gov, 'gov', $id, array_merge([$head('Angaben auf dem Ausweis'),
            $t('geburtsort', 'Geburtsort', ['placeholder' => 'z. B. Los Santos']), $t('nationalitaet', 'Staatsangehörigkeit', ['placeholder' => 'z. B. San Andreas'])], $body, [$until, $donor], $photo)),
        'gov_fuehrerschein' => $def('Führerschein', 'FS', $gov, 'gov', $id, array_merge([$head('Fahrerlaubnis'),
            ['name' => 'klassen', 'label' => 'Klassen', 'type' => 'checkboxes', 'required' => true, 'options' => $classes],
            $t('auflagen', 'Auflagen / Beschränkungen', ['width' => 'full', 'placeholder' => 'z. B. Sehhilfe']), $head('Angaben auf dem Ausweis'), $t('geburtsort', 'Geburtsort')], $body, [$until, $donor], $photo)),
        'gov_reisepass' => $def('Reisepass', 'RP', $gov, 'gov', $id, array_merge([$head('Angaben auf dem Ausweis'),
            $t('geburtsort', 'Geburtsort'), $t('nationalitaet', 'Staatsangehörigkeit', ['placeholder' => 'z. B. San Andreas']), $sel('passart', 'Passart', ['Reisepass', 'Dienstpass', 'Diplomatenpass'], ['default' => 'Reisepass']), $until], $photo)),
        'gov_aufenthalt' => $def('Aufenthaltstitel', 'AT', $gov, 'gov', $id, array_merge([$head('Angaben auf dem Ausweis'),
            $sel('art', 'Art des Titels', ['Unbefristete Niederlassung', 'Befristeter Aufenthalt', 'Arbeitserlaubnis', 'Studium'], ['required' => true, 'width' => 'half']),
            $t('nationalitaet', 'Staatsangehörigkeit'), $t('geburtsort', 'Geburtsland'), $t('auflagen', 'Nebenbestimmungen', ['placeholder' => 'z. B. Erwerbstätigkeit gestattet']), $until], $photo)),
        'gov_lizenz' => $def('Lizenzkarte', 'LK', $gov, 'gov', $id, array_merge([$head('Lizenz'),
            $sel('art', 'Art der Lizenz', array_keys(LICENSE_CARDS), ['required' => true, 'width' => 'half']), $t('umfang', 'Klassen / Umfang', ['placeholder' => 'z. B. Binnen und See, bis 15 m']),
            $t('auflagen', 'Auflagen / Beschränkungen', ['width' => 'full']), $head('Angaben auf dem Ausweis')], $body, [$until], $photo)),
        'gov_behinderung' => $def('Schwerbehindertenausweis', 'SB', $gov, 'gov', $id, array_merge([$head('Angaben auf dem Ausweis'),
            ['name' => 'grad', 'label' => 'Grad der Behinderung (%)', 'type' => 'number', 'width' => 'quarter', 'required' => true],
            ['name' => 'merkzeichen', 'label' => 'Berechtigungen', 'type' => 'checkboxes', 'options' => ['parken' => 'Parken auf Behindertenparkplätzen', 'begleitung' => 'Begleitperson', 'assistenzhund' => 'Assistenzhund', 'rollstuhl' => 'Rollstuhl']], $until], $photo)),
        'gov_presse' => $def('Presseausweis', 'PR', $gov, 'gov', $id, array_merge([$head('Angaben auf dem Ausweis'),
            $t('medium', 'Redaktion / Sender', ['required' => true, 'placeholder' => 'z. B. Weazel News']), $t('funktion', 'Tätigkeit', ['placeholder' => 'z. B. Reporter/in']), $until], $photo)),
        'pd_waffenkarte' => $def('Waffenschein-Karte', 'WK', ['police'], 'lead', 'Erlaubnisse', array_merge([$head('Erlaubnis'),
            ['name' => 'waffen', 'label' => 'Eingetragene Waffe(n) – Hersteller, Modell, Kaliber, Seriennummer', 'type' => 'textarea', 'rows' => 3, 'required' => true],
            $t('auflagen', 'Auflagen / Beschränkungen', ['width' => 'full']), $head('Angaben auf dem Ausweis')], $body, [$until], $photo)),
        'doj_anwaltsausweis' => $def('Anwaltsausweis', 'AA', ['justice'], 'clerk', 'Anwaltschaft', array_merge([$head('Angaben auf dem Ausweis'),
            $t('kanzlei', 'Kanzlei'), ['name' => 'zugelassen', 'label' => 'Zugelassen seit', 'type' => 'date', 'default' => 'today', 'width' => 'quarter'],
            $sel('funktion', 'Funktion', ['Rechtsanwalt / Rechtsanwältin', 'Pflichtverteidigung', 'Staatsanwaltschaft'], ['width' => 'half']), $until], $photo)),
        'med_versicherung' => $def('Krankenversicherungskarte', 'KV', ['medical'], 'medic', $id, array_merge([$head('Angaben auf dem Ausweis'),
            $t('kasse', 'Krankenversicherung', ['placeholder' => 'leer = aus der Akte']), $t('versnr', 'Versichertennummer', ['placeholder' => 'leer = aus der Akte']),
            $sel('tarif', 'Tarif', ['Basis', 'Standard', 'Premium'], ['default' => 'Standard']), $until], $photo)),
        'med_notfall' => $def('Notfallausweis', 'NA', ['medical'], 'doctor', $id, array_merge([$head('Medizinische Angaben'),
            $t('blutgruppe', 'Blutgruppe', ['placeholder' => 'leer = aus der Akte']), $t('allergien', 'Allergien', ['placeholder' => 'leer = aus der Akte']),
            ['name' => 'erkrankungen', 'label' => 'Erkrankungen', 'type' => 'textarea', 'rows' => 2], ['name' => 'medikamente', 'label' => 'Dauermedikation', 'type' => 'textarea', 'rows' => 2],
            $t('kontakt', 'Im Notfall benachrichtigen'), $until], $photo)),
        'med_organspende' => $def('Organspendeausweis', 'OS', ['medical'], 'medic', $id, [$head('Erklärung zur Organ- und Gewebespende'),
            $sel('entscheidung', 'Entscheidung', ['Ja, ich gestatte die Entnahme von Organen und Geweben', 'Ja, mit Ausnahme der genannten Organe', 'Nein, ich widerspreche einer Entnahme', 'Darüber entscheidet die genannte Person'], ['required' => true, 'width' => 'full']),
            $t('ausnahmen', 'Ausnahmen / Person, die entscheidet', ['width' => 'full'])], ['valid' => null]),
        'besucherausweis' => $def('Besucherausweis', 'BA', '*', 'staff', $id, array_merge([$head('Angaben auf dem Ausweis'),
            $t('name', 'Name (falls keine Akte gewählt)'), $t('firma', 'Firma / Behörde'), $t('bereich', 'Zutritt zu', ['required' => true, 'placeholder' => 'z. B. Verwaltung, 2. Stock']), $t('ansprechpartner', 'Ansprechpartner/in'),
            $sel('begleitung', 'Begleitung', ['Nur in Begleitung', 'Ohne Begleitung'], ['default' => 'Nur in Begleitung']), $until], $photo), ['patient' => 'optional']),
        'dienstmarke' => $def('Dienstmarke (Etui)', 'DM', '*', 'admin', 'Personal', array_merge([$head('Angaben auf der Marke'),
            $t('function', 'Funktion auf dem Ausweis', ['placeholder' => 'leer = Rang des Mitarbeiters']), $sel('metall', 'Metall', ['Gold', 'Silber'], ['default' => 'Gold']), $until], $photo), ['patient' => 'none', 'subject' => 'employee']),
    ];
}

/** Ausweisnummer: bleibt für dieselbe Person bei jeder Neuausstellung gleich. */
function identity_number(string $typeKey, array $person): string
{
    $seed = trim((string) ($person['citizen_id'] ?? '')) ?: ($person['first_name'] ?? '') . '|' . ($person['last_name'] ?? '') . '|' . ($person['dob'] ?? '');
    return (IDENTITY_TYPES[$typeKey] ?? 'X') . str_pad((string) (hexdec(substr(hash('sha256', $typeKey . '|' . $seed), 0, 8)) % 10000000), 7, '0', STR_PAD_LEFT);
}

/** Zugehörige Lizenzart im Lizenzregister ('' = diese Karte gehört zu keiner Lizenz). */
function identity_license_type(string $typeKey, array $data): string
{
    $want = ['gov_fuehrerschein' => 'Führerschein', 'pd_waffenkarte' => 'Waffenschein', 'gov_lizenz' => (string) ($data['art'] ?? '')][$typeKey] ?? '';
    if ($want === '' || !module_enabled('licenses')) {
        return '';
    }
    foreach (license_types() as $t) {
        if (mb_stripos($t, $want) === 0) {
            return $t;
        }
    }
    return $want;
}

/** Neuester Registereintrag dieser Lizenzart für die Person (oder null). */
function identity_license_row(string $licenseType, ?array $patient): ?array
{
    if ($licenseType === '' || !$patient) {
        return null;
    }
    return one('SELECT * FROM licenses WHERE type = ? AND ' . fw() . " AND (patient_id = ? OR (citizen_id <> '' AND citizen_id = ?)) ORDER BY id DESC LIMIT 1",
        [$licenseType, (int) $patient['id'], (string) ($patient['citizen_id'] ?? '')]) ?: null;
}

/** Warum darf diese Karte gerade nicht ausgestellt werden? ('' = darf) */
function identity_problem(string $typeKey, ?array $patient, array $data): string
{
    $l = identity_license_row(identity_license_type($typeKey, $data), $patient);
    return match ($l ? license_state($l) : '') {
        'revoked' => $l['type'] . ': Diese Lizenz ist entzogen. Bitte zuerst im Lizenzregister wieder freigeben.',
        'suspended' => $l['type'] . ': Diese Lizenz ist gesperrt' . ($l['suspended_until'] !== '' ? ' bis ' . fmt_date($l['suspended_until']) : '') . '. Bitte zuerst im Lizenzregister wieder freigeben.',
        default => '',
    };
}

/** Vor dem Ausstellen: Nummer fest ins Dokument schreiben (bei Lizenzen die Nummer aus dem Register). */
function identity_prepare(string $typeKey, ?array $patient, array $data): array
{
    if (isset(IDENTITY_TYPES[$typeKey])) {
        $l = identity_license_row(identity_license_type($typeKey, $data), $patient);
        $data['_idno'] = ($l['number'] ?? '') !== '' ? (string) $l['number'] : identity_number($typeKey, $patient ?? ['last_name' => ($data['name'] ?? '') . microtime()]);
    }
    return $data;
}

/** Nach dem Ausstellen einer Lizenzkarte: Lizenzregister anlegen bzw. verlängern. */
function identity_document_issued(int $documentId, string $typeKey, array $data, ?array $patient, array $issuer): void
{
    $type = identity_license_type($typeKey, $data);
    if ($type === '' || !$patient) {
        return;
    }
    $classes = $typeKey === 'gov_fuehrerschein' ? implode(', ', array_filter(array_map(fn($k) => DRIVER_CLASSES[$k][doc_us() ? 2 : 1] ?? '', (array) ($data['klassen'] ?? [])))) : (string) ($data['umfang'] ?? '');
    $row = ['classes' => mb_substr($classes, 0, 64), 'expires_on' => (string) ($data['valid_until'] ?? ''), 'reminded' => 0, 'updated_by' => $issuer['id'], 'updated_at' => now()];
    if ($l = identity_license_row($type, $patient)) {
        update('licenses', (int) $l['id'], $row);
        audit('license.extend', 'license', (int) $l['id'], $type . ' ' . $l['name'] . ': Karte ausgestellt');
        return;
    }
    $id = insert('licenses', $row + ['patient_id' => $patient['id'], 'citizen_id' => (string) ($patient['citizen_id'] ?? ''), 'name' => mb_substr(patient_name($patient), 0, 190),
        'type' => $type, 'number' => (string) ($data['_idno'] ?? ''), 'issued_on' => date('Y-m-d'), 'status' => 'valid',
        'note' => mb_substr((string) ($data['auflagen'] ?? ''), 0, 190), 'created_by' => $issuer['id'], 'created_at' => now()]);
    audit('license.issue', 'license', $id, $type . ' für ' . patient_name($patient) . ' (Karte ausgestellt)');
}
