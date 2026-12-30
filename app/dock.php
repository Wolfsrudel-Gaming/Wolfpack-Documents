<?php
declare(strict_types=1);
defined('SAMS_ROOT') || exit;

/**
 * Andockstellen für alle Bereiche: Dienst, Personal, Akten, Dokumente, Rechnungen, Fahrzeuge, Flugbetrieb, Lizenzen, Haft, Asservaten …
 *
 * Aufbau:
 *  - dock_calls.php beschreibt jeden Aufruf an einer Stelle (Bereich, Recht, Modul, Parameter, Antwort, Beispiel). Daraus entstehen die
 *    Prüfung der Pflichtangaben, die Übersicht unter Administration → Schnittstellen, der Aufruf „help“ und docs/API.md (php bin/sams api-docs).
 *  - dock_staff.php, dock_records.php und dock_authority.php enthalten je Aufruf eine Funktion dock_do_<name>(array $in, array $c): array.
 *    $c = ['action', 'spec', 'integ' (Schlüssel oder null = Spielserver), 'actor' (Konto oder null), 'uid'].
 *  - Fachliche Fehler wirft dock_fail(); der Aufrufer bekommt ok:false mit Text.
 *
 * Regeln: Schreiben ist erlaubt, wenn Schlüssel (Recht, Fraktion) und Modul passen. Handelt ein Konto (Spieler am Tablet oder „as“),
 * gilt zusätzlich dessen Rang. Personenbezogenes aus Rettungsdienst und Kanzlei geht nie hinaus. Ereignisse entstehen zentral aus dem
 * Protokoll (dock_audit_event) – egal ob die Änderung im Browser, im Spiel oder über die Schnittstelle geschah.
 */

class DockError extends RuntimeException
{
}

function dock_fail(string $message): never
{
    throw new DockError($message);
}

/** Aufruf ausführen; Pflichtangaben prüft die Beschreibung (Parametername mit *). */
function dock_call(string $action, array $in, ?array $integ, ?array $actor): array
{
    $spec = DOCK_CALLS[$action];
    $missing = [];
    foreach ($spec['params'] ?? [] as $k => $v) {
        if (is_string($k) && str_ends_with($k, '*') && in_array($in[rtrim($k, '*')] ?? '', ['', null, []], true)) {
            $missing[] = rtrim($k, '*');
        }
    }
    if ($missing) {
        return ['ok' => false, 'error' => implode(', ', $missing) . ' angeben', 'missing' => $missing];
    }
    try {
        return ['ok' => true] + ('dock_do_' . $action)($in, ['action' => $action, 'spec' => $spec, 'integ' => $integ, 'actor' => $actor, 'uid' => $actor ? (int) $actor['id'] : null]);
    } catch (DockError $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

/** „as“: ein Skript handelt im Namen eines Kontos (ID, Benutzername, Discord-ID oder Bürger-ID). Nie als Hauptadministrator. */
function dock_as(array $in, ?array $integ): array
{
    $want = int_in($in, 'as');
    $ids = integration_faction_ids($integ) ?: [0];
    $rows = all('SELECT * FROM users WHERE active = 1 AND is_superadmin = 0 AND faction_id IN (' . implode(',', $ids) . ") AND (id = ? OR username = ? OR (discord_id <> '' AND discord_id = ?) OR (citizen_id <> '' AND citizen_id = ?))",
        [ctype_digit($want) && strlen($want) < 10 ? (int) $want : 0, $want, $want, $want]);
    if (count($rows) !== 1) {
        dock_fail($rows ? 'as: mehrere Konten passen – bitte die Konto-ID angeben.' : 'as: Konto nicht gefunden, gesperrt oder nicht freigegeben.');
    }
    return $rows[0] + ['_as' => true];
}

// ------------------------------------------------------------ Fraktion, Modul, Recht

/** Darf das handelnde Konto das? Ohne Konto entscheidet allein der Schlüssel. Mehrere Rechte mit | = eines genügt. */
function dock_allowed(array $c, string $perm): bool
{
    return $perm === '' || !$c['actor'] || array_intersect(explode('|', $perm), user_permissions($c['actor'])) !== [];
}

/** In den Kontext einer Fraktion wechseln und Freigabe, Modul und Recht prüfen. */
function dock_enter(int $factionId, array $c): void
{
    if (!in_array($factionId, integration_faction_ids($c['integ']), true)) {
        dock_fail('Diese Fraktion ist für den Schlüssel nicht freigegeben.');
    }
    set_faction_context($factionId);
    $f = faction_by_id($factionId);
    $m = $c['spec']['module'] ?? '';
    if ($m !== '' && !module_enabled($m, $factionId)) {
        dock_fail(($f['short'] ?: $f['name']) . ' hat diesen Bereich nicht eingeschaltet (Modul „' . $m . '“).');
    }
    $perm = $c['spec']['perm'] ?? '';
    if (!dock_allowed($c, $perm)) {
        dock_fail(user_display($c['actor']) . ' darf das nicht (Recht ' . $perm . ' in ' . ($f['short'] ?: $f['name']) . ').');
    }
}

/** Freigegebene Fraktionen, die das Modul des Aufrufs führen. */
function dock_module_ids(array $c): array
{
    $m = $c['spec']['module'] ?? '';
    return array_values(array_filter(integration_faction_ids($c['integ']), fn($id) => $m === '' || module_enabled($m, $id)));
}

/** Fraktion für schreibende Aufrufe: angegeben, die des Kontos oder die einzige, die den Bereich führt. */
function dock_faction(array $in, array $c, string $key = 'faction'): array
{
    $given = int_in($in, $key) !== '' || int_in($in, $key . '_id') !== '';
    $f = integration_faction($in, $c['integ'], $c['actor'], $key);
    if (!$f || (!$given && !in_array((int) $f['id'], dock_module_ids($c), true) && !$c['actor'])) {
        $ids = dock_module_ids($c);
        if ($given) {
            dock_fail($key . ': Fraktion nicht gefunden oder nicht freigegeben.');
        }
        if (count($ids) !== 1) {
            dock_fail($ids ? $key . ' angeben (möglich: ' . implode(', ', array_map(fn($id) => faction_by_id($id)['short'] ?: $id, $ids)) . ')' : 'Keine freigegebene Fraktion führt diesen Bereich.');
        }
        $f = faction_by_id($ids[0]);
    }
    dock_enter((int) $f['id'], $c);
    return $f;
}

function dock_private(int $factionId): bool
{
    return in_array(faction_kind($factionId), INTEGRATION_PRIVATE_KINDS, true);
}

/**
 * Fraktionen für lesende Aufrufe. $personal: Rettungsdienst und Kanzlei fallen heraus (Schweigepflicht, Mandatsgeheimnis).
 * Mit Konto nur dessen eigene Fraktion und nur mit dem passenden Recht.
 */
function dock_ids(array $in, array $c, bool $personal = false): array
{
    if (int_in($in, 'faction') !== '' || int_in($in, 'faction_id') !== '') {
        $f = dock_faction($in, $c);
        if ($personal && dock_private((int) $f['id'])) {
            dock_fail('Daten aus Rettungsdienst und Kanzlei gibt die Schnittstelle nicht heraus.');
        }
        return [(int) $f['id']];
    }
    $ids = array_filter(dock_module_ids($c), function ($id) use ($c, $personal) {
        if ($personal && dock_private($id)) {
            return false;
        }
        set_faction_context($id);
        return dock_allowed($c, $c['spec']['perm'] ?? '');
    });
    return array_values($ids) ?: [0];
}

/** SQL-Bedingung für dock_ids(). */
function dock_where(array $ids, string $alias = ''): string
{
    return ($alias !== '' ? $alias . '.' : '') . 'faction_id IN (' . implode(',', array_map('intval', $ids)) . ')';
}

function dock_limit(array $in, int $default = 50, int $max = 200): int
{
    return max(1, min($max, (int) (int_in($in, 'limit') ?: $default)));
}

/**
 * Bestehende Zeile finden und in ihre Fraktion wechseln. $by: weitere Spalten, über die gesucht werden darf (Parameter => Spalte),
 * jeweils nur in freigegebenen Fraktionen.
 */
function dock_row(string $table, array $in, array $c, string $what, array $by = [], string $idKey = 'id'): array
{
    $scope = dock_where(int_in($in, 'faction') !== '' ? [(int) (integration_faction($in, $c['integ'], $c['actor'])['id'] ?? 0)] : (integration_faction_ids($c['integ']) ?: [0]));
    $rows = [];
    if (int_in($in, $idKey) !== '') {
        $rows = all("SELECT * FROM $table WHERE id = ? AND $scope", [(int) int_in($in, $idKey)]);
    } else {
        foreach ($by as $param => $col) {
            if (int_in($in, $param) !== '') {
                $rows = all("SELECT * FROM $table WHERE LOWER($col) = LOWER(?) AND $scope ORDER BY id DESC", [$param === 'plate' ? normalize_plate(int_in($in, $param)) : int_in($in, $param)]);
                break;
            }
        }
    }
    if (!$rows) {
        dock_fail($what . ' nicht gefunden' . (count($by) ? ' (' . implode(' oder ', array_merge([$idKey], array_keys($by))) . ' angeben)' : '') . '.');
    }
    if (count($rows) > 1) {
        dock_fail($what . ': mehrere Treffer – bitte ' . $idKey . ' oder faction angeben.');
    }
    dock_enter((int) $rows[0]['faction_id'], $c);
    return $rows[0];
}

// ------------------------------------------------------------ Angaben lesen

/** Nur mitgesendete Textfelder übernehmen (Feld => Höchstlänge), damit ein Aufruf einzelne Angaben ändern kann. */
function dock_text(array $in, array $fields): array
{
    $out = [];
    foreach ($fields as $k => $max) {
        if (array_key_exists($k, $in)) {
            $out[$k] = int_in($in, $k, $max);
        }
    }
    return $out;
}

function dock_int(array $in, string $key, int $min, int $max, ?int $default = null): ?int
{
    $v = str_replace(',', '.', int_in($in, $key));
    if ($v === '') {
        return $default;
    }
    if (!is_numeric($v)) {
        dock_fail($key . ' muss eine Zahl sein.');
    }
    return max($min, min($max, (int) round((float) $v)));
}

/** Datum: JJJJ-MM-TT oder TT.MM.JJJJ. null = nicht angegeben, '' = leeren. */
function dock_date(array $in, string $key): ?string
{
    if (!array_key_exists($key, $in)) {
        return null;
    }
    $v = int_in($in, $key, 32);
    if ($v === '') {
        return '';
    }
    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $v, $m)) {
        [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
    } elseif (preg_match('#^(\d{1,2})[./](\d{1,2})[./](\d{4})$#', $v, $m)) {
        [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
    } else {
        dock_fail($key . ': Datum als JJJJ-MM-TT angeben.');
    }
    return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : dock_fail($key . ': dieses Datum gibt es nicht.');
}

/** Zeitpunkt: „JJJJ-MM-TT HH:MM“ (auch mit T) oder Unix-Zeit. null = nicht angegeben. */
function dock_time(array $in, string $key): ?string
{
    $v = int_in($in, $key, 32);
    if ($v === '') {
        return null;
    }
    if (preg_match('/^\d{9,13}$/', $v)) {
        return date('Y-m-d H:i:s', strlen($v) > 11 ? (int) ((int) $v / 1000) : (int) $v);
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $v) && ($t = strtotime($v))) {
        return date('Y-m-d H:i:s', $t);
    }
    return dock_fail($key . ': Zeitpunkt als „JJJJ-MM-TT HH:MM“ oder Unix-Zeit angeben.');
}

/** Auswahl: Schlüssel oder Bezeichnung, Groß-/Kleinschreibung egal. null = nicht angegeben. */
function dock_choice(array $in, string $key, array $options): ?string
{
    $v = mb_strtolower(int_in($in, $key));
    if ($v === '') {
        return null;
    }
    $list = array_is_list($options);
    foreach ($options as $k => $label) {
        $label = is_array($label) ? (string) end($label) : (string) $label;
        if ((!$list && mb_strtolower((string) $k) === $v) || mb_strtolower($label) === $v) {
            return $list ? $label : (string) $k;
        }
    }
    return dock_fail($key . ' unbekannt. Möglich: ' . implode(', ', $list ? $options : array_keys($options)) . '.');
}

/** Person: record_id, citizen_id (Akte der Fraktion, falls vorhanden) oder freie Angaben. */
function dock_person(array $in, bool $required = true): array
{
    $p = null;
    $cid = int_in($in, 'citizen_id', 64);
    if (int_in($in, 'record_id') !== '') {
        $p = one('SELECT * FROM patients WHERE id = ? AND merged_into IS NULL AND ' . fw(), [(int) int_in($in, 'record_id')]) ?: dock_fail('record_id: Akte nicht gefunden.');
    } elseif ($cid !== '' && module_enabled('records')) {
        $p = game_record_find($cid);
    }
    $name = int_in($in, 'name') ?: trim(int_in($in, 'first_name') . ' ' . int_in($in, 'last_name'));
    $out = ['patient_id' => $p ? (int) $p['id'] : null, 'citizen_id' => $p && $p['citizen_id'] !== '' ? (string) $p['citizen_id'] : $cid, 'name' => mb_substr($name ?: ($p ? patient_name($p) : ''), 0, 190)];
    if ($required && $out['name'] === '') {
        dock_fail('Person angeben: name oder first_name und last_name (oder citizen_id bzw. record_id einer vorhandenen Akte).');
    }
    return $out;
}

/** Konto über user_id, username, discord_id, citizen_id oder badge (Dienstnummer); ohne Angabe das handelnde Konto. */
function dock_user(array $in, array $c, bool $active = true): array
{
    $scope = dock_where(int_in($in, 'faction') !== '' ? [(int) (integration_faction($in, $c['integ'], $c['actor'])['id'] ?? 0)] : (integration_faction_ids($c['integ']) ?: [0]));
    foreach (['user_id' => 'id', 'username' => 'username', 'discord_id' => 'discord_id', 'citizen_id' => 'citizen_id', 'badge' => 'badge_number'] as $param => $col) {
        $v = int_in($in, $param);
        if ($v === '') {
            continue;
        }
        $rows = all("SELECT * FROM users WHERE $col = ? AND $scope" . ($active ? ' AND active = 1' : ''), [$param === 'user_id' ? (int) $v : $v]);
        if (count($rows) > 1) {
            dock_fail('Mehrere Konten passen – bitte user_id oder faction angeben.');
        }
        return $rows[0] ?? dock_fail('Konto nicht gefunden' . ($active ? ', gesperrt' : '') . ' oder Fraktion nicht freigegeben.');
    }
    return $c['actor'] ?? dock_fail('Konto angeben: user_id, username, discord_id, citizen_id oder badge.');
}

/** Verweis auf ein Konto der aktuellen Fraktion in einem Feld (ID, Benutzername, Dienstnummer, Bürger-ID, Discord-ID oder Name). */
function dock_user_ref(string $value, bool $active = true): ?array
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    $on = $active ? ' AND active = 1' : '';
    if (ctype_digit($value) && strlen($value) < 10 && ($u = one('SELECT * FROM users WHERE id = ? AND ' . fw() . $on, [(int) $value]))) {
        return $u;
    }
    $rows = all("SELECT * FROM users WHERE (username = ? OR (badge_number <> '' AND badge_number = ?) OR (citizen_id <> '' AND citizen_id = ?) OR (discord_id <> '' AND discord_id = ?) OR LOWER(name) = LOWER(?)) AND " . fw() . $on,
        [$value, $value, $value, $value, $value]);
    return count($rows) === 1 ? $rows[0] : null;
}

/** Wie dock_user_ref(), aber ein angegebenes und unbekanntes Konto ist ein Fehler. null = nicht angegeben. */
function dock_user_field(array $in, string $key): ?array
{
    $v = int_in($in, $key);
    return $v === '' ? null : (dock_user_ref($v) ?? dock_fail($key . ': Konto „' . $v . '“ gibt es in dieser Fraktion nicht (oder nicht eindeutig).'));
}

/** Eintrag aus einer Stammdatentabelle der Fraktion über ID, Kürzel oder Name. */
function dock_named(string $table, string $value, string $what): array
{
    $rows = all("SELECT * FROM $table WHERE (id = ? OR LOWER(name) = LOWER(?) OR (short <> '' AND LOWER(short) = LOWER(?))) AND " . fw(), [ctype_digit($value) ? (int) $value : 0, $value, $value]);
    return $rows[0] ?? dock_fail($what . ' „' . mb_substr($value, 0, 60) . '“ gibt es in dieser Fraktion nicht.');
}

function dock_label(array $c): string
{
    return integration_label($c['integ'], $c['actor']);
}

function dock_log(array $c, string $action, string $type, ?int $id, string $text): void
{
    audit_as($c['uid'], $action, $type, $id, $text . ' · ' . dock_label($c));
}

// ------------------------------------------------------------ Ereignisse

/** Protokolleintrag => Ereignis. Dadurch melden auch Änderungen aus Browser und Spiel ihr Ereignis. */
const DOCK_AUDIT_EVENTS = [
    'patient.create' => 'record.created', 'entry.create' => 'entry.created', 'case.create' => 'case.opened', 'case.reopen' => 'case.opened', 'case.close' => 'case.closed',
    'invoice.status' => 'invoice.changed',
    'vehicle.create' => 'vehicle.registered', 'vehicle.update' => 'vehicle.changed',
    'flightlog.register' => 'aircraft.registered', 'flightlog.aircraft' => 'aircraft.changed', 'flightlog.maintenance' => 'aircraft.changed',
    'flight.plan' => 'flight.planned', 'flight.start' => 'flight.started', 'flight.land' => 'flight.landed', 'flight.cancel' => 'flight.cancelled',
    'license.issue' => 'license.issued', 'license.extend' => 'license.changed', 'license.suspend' => 'license.changed', 'license.revoke' => 'license.changed', 'license.reinstate' => 'license.changed',
    'custody.intake' => 'custody.intake', 'custody.released' => 'custody.released', 'custody.transferred' => 'custody.released',
    'evidence.create' => 'evidence.created', 'evidence.out' => 'evidence.moved', 'evidence.stored' => 'evidence.moved', 'evidence.handed_over' => 'evidence.moved', 'evidence.returned' => 'evidence.moved', 'evidence.destroyed' => 'evidence.moved',
    'hearing.create' => 'hearing.created', 'hearing.update' => 'hearing.changed', 'hearing.status' => 'hearing.changed',
    'equipment.create' => 'equipment.created', 'equipment.check' => 'equipment.checked',
    'user.create' => 'user.created', 'user.update' => 'user.changed', 'user.deactivate' => 'user.locked', 'user.reactivate' => 'user.unlocked',
    'roster.create' => 'shift.created', 'roster.edit' => 'shift.changed',
    'board.create' => 'announcement.created',
    'portal.appointment' => 'appointment.changed', 'portal.appointment_new' => 'appointment.requested', 'portal.application_new' => 'application.created',
];

/** Ereignisse, die zusätzlich zum Recht events.read das Leserecht des Bereichs brauchen (Anfang des Ereignisnamens => Recht). */
const DOCK_EVENT_SCOPES = [
    'record.' => 'records.read', 'entry.' => 'records.read', 'case.' => 'records.read', 'invoice.' => 'invoices.read',
    'vehicle.' => 'vehicles.read', 'aircraft.' => 'flights.read', 'flight.' => 'flights.read', 'license.' => 'licenses.read', 'custody.' => 'custody.read', 'evidence.' => 'evidence.read',
    'hearing.' => 'court.read', 'equipment.' => 'equipment.read', 'user.' => 'users.read', 'shift.' => 'roster.read', 'announcement.' => 'board.read', 'appointment.' => 'portal.read', 'application.' => 'portal.read', 'stock.' => 'stock.read',
    'forgery.' => 'forgeries.read', 'hack.' => 'hacks.read',
];

/** Aus einem Protokolleintrag ein Ereignis machen (aufgerufen von audit() und audit_as()). */
function dock_audit_event(string $action, ?int $id): void
{
    $event = DOCK_AUDIT_EVENTS[$action] ?? '';
    if ($event === '' || !$id) {
        return;
    }
    try {
        $data = dock_event_data($event, $id);
        if ($data) {
            $fid = (int) $data['_faction'];
            unset($data['_faction']);
            integration_event($event, $data + integration_faction_part($fid), $fid);
        }
    } catch (PDOException $e) {
        // Ereignisse dürfen den Betrieb nicht verhindern (z. B. vor der Migration)
    }
}

function dock_event_data(string $event, int $id): ?array
{
    [$table, $info] = match (strtok($event, '.')) {
        'record', 'entry' => ['patients', 'dock_record_ref'],
        'case' => ['cases', 'dock_case_info'],
        'invoice' => ['documents', 'dock_invoice_info'],
        'vehicle' => ['vehicles', 'dock_vehicle_info'],
        'aircraft' => ['aircraft', 'dock_aircraft_info'],
        'flight' => ['flight_plans', 'dock_flight_info'],
        'license' => ['licenses', 'dock_license_info'],
        'custody' => ['custody', 'dock_custody_info'],
        'evidence' => ['evidence', 'dock_evidence_info'],
        'hearing' => ['hearings', 'dock_hearing_info'],
        'equipment' => ['equipment', 'dock_equipment_info'],
        'user' => ['users', 'dock_user_info'],
        'shift' => ['roster_shifts', 'dock_shift_info'],
        'announcement' => ['announcements', 'dock_announcement_info'],
        'appointment' => ['appointments', 'dock_appointment_info'],
        'application' => ['applications', 'dock_application_info'],
        default => ['', ''],
    };
    $r = $table !== '' ? one("SELECT * FROM $table WHERE id = ?", [$id]) : null;
    if (!$r) {
        return null;
    }
    $data = $info($r) + ['_faction' => (int) $r['faction_id']];
    if ($event === 'entry.created' && !dock_private((int) $r['faction_id'])) {
        $e = one('SELECT id, type, title, confidential FROM entries WHERE patient_id = ? ORDER BY id DESC LIMIT 1', [$id]);
        $data += $e ? ['entry_id' => (int) $e['id'], 'type' => $e['type']] + ($e['confidential'] ? [] : ['title' => $e['title']]) : [];
    }
    return $data;
}

/** SQL-Zusatz: Ereignisse ausblenden, für die dem Schlüssel das Leserecht fehlt. */
function dock_event_filter(array $scopes, string $alias = 'e'): string
{
    $sql = '';
    foreach (DOCK_EVENT_SCOPES as $prefix => $scope) {
        if (!in_array($scope, $scopes, true)) {
            $sql .= " AND $alias.event NOT LIKE '$prefix%'";
        }
    }
    return $sql;
}

// ------------------------------------------------------------ Beschreibung (Übersicht, help, docs/API.md)

/** Parameter eines Aufrufs mit aufgelösten Bausteinen (@user, @person …): [Name => [Beschreibung, Pflicht]]. */
function dock_params(array $spec): array
{
    $out = [];
    foreach ($spec['params'] ?? [] as $k => $v) {
        if (is_int($k)) {
            foreach (DOCK_PARAM_SETS[$v] as $k2 => $v2) {
                $out[$k2] = [$v2, false];
            }
        } else {
            $out[rtrim($k, '*')] = [$v, str_ends_with($k, '*')];
        }
    }
    return $out;
}

/** Beispiel als Lua-Aufruf. */
function dock_lua(string $action, array $example): string
{
    return "exports.document_tablet:Call('$action'" . ($example ? ', ' . dock_lua_value($example) : '') . ')';
}

function dock_lua_value(mixed $v): string
{
    if (is_array($v)) {
        $list = array_is_list($v);
        return '{ ' . implode(', ', array_map(fn($k, $x) => ($list ? '' : (preg_match('/^[a-z_]\w*$/i', (string) $k) ? $k : "['$k']") . ' = ') . dock_lua_value($x), array_keys($v), $v)) . ' }';
    }
    return is_bool($v) ? ($v ? 'true' : 'false') : (is_string($v) ? "'" . str_replace(["\\", "'", "\n"], ["\\\\", "\\'", '\n'], $v) . "'" : (string) $v);
}

/** Aufrufliste je Bereich als Markdown für docs/API.md. */
function dock_markdown(): string
{
    $cell = fn(string $s) => str_replace(['|', "\n"], ['\|', ' '], $s);
    $shorts = array_flip(DOCK_EXPORTS);
    $slug = fn(string $t) => str_replace(' ', '-', preg_replace('/[^\p{L}\p{N}\s_-]/u', '', mb_strtolower($t))); // Sprungmarken wie bei GitHub
    $md = "### Alle Bereiche\n\n| Bereich | Aufrufe |\n|---|---|\n";
    foreach (DOCK_AREAS as $area => [$title]) {
        $md .= "| [$title](#" . $slug($title) . ') | ' . implode(', ', array_map(fn($n) => "`$n`", array_keys(array_filter(DOCK_CALLS, fn($s) => $s['area'] === $area)))) . " |\n";
    }
    $md .= "\n";
    foreach (DOCK_AREAS as $area => [$title, $text]) {
        $md .= "### $title\n\n" . ($text !== '' ? $text . "\n\n" : '');
        foreach (DOCK_CALLS as $name => $s) {
            if ($s['area'] !== $area) {
                continue;
            }
            $scope = integration_actions()[$name] ?? '';
            $md .= "#### `$name` – {$s['title']}\n\nRecht: " . ($scope !== '' ? "`$scope`" : 'keins') . (isset($shorts[$name]) ? " · Lua: `{$shorts[$name]}(data, source?)`" : '') . "\n\n";
            if (!empty($s['text'])) {
                $md .= $s['text'] . "\n\n";
            }
            if ($params = dock_params($s)) {
                $md .= "| Angabe | Bedeutung |\n|---|---|\n";
                foreach ($params as $k => [$desc, $req]) {
                    $md .= "| `$k`" . ($req ? ' **(Pflicht)**' : '') . ' | ' . $cell($desc) . " |\n";
                }
                $md .= "\n";
            }
            $md .= 'Antwort: ' . $s['returns'] . "\n\n";
            if (isset($s['example'])) {
                $md .= "```lua\nlocal res = " . dock_lua($name, $s['example']) . "\n```\n\n";
            }
        }
    }
    return rtrim($md) . "\n";
}

/** Den erzeugten Teil in docs/API.md (zwischen den beiden Markierungen) erneuern. */
function dock_docs_update(string $doc): string
{
    return preg_replace_callback('/(<!-- aufrufe:anfang[^>]*-->\n).*?(<!-- aufrufe:ende -->)/s', fn($m) => $m[1] . "\n" . dock_markdown() . "\n" . $m[2], $doc);
}

/** Selbstauskunft: alle Aufrufe, die der Schlüssel darf, oder einer im Detail. */
function dock_do_help(array $in, array $c): array
{
    $scopes = integration_scopes($c['integ']);
    $one = int_in($in, 'call', 64);
    if ($one !== '' && !isset(DOCK_CALLS[$one])) {
        dock_fail('Diesen Aufruf gibt es nicht.');
    }
    $out = [];
    foreach (DOCK_CALLS as $name => $s) {
        $scope = integration_actions()[$name] ?? '';
        if ($one !== '' ? $name !== $one : ($scope !== '' && !in_array($scope, $scopes, true))) {
            continue;
        }
        $row = ['call' => $name, 'area' => $s['area'], 'title' => $s['title'], 'scope' => $scope];
        if ($one !== '') {
            $row += ['params' => array_map(fn($k, $p) => ['name' => $k, 'required' => $p[1], 'text' => $p[0]], array_keys(dock_params($s)), dock_params($s)), 'returns' => $s['returns'], 'example' => $s['example'] ?? new stdClass()];
        }
        $out[] = $row;
    }
    return ['calls' => $out];
}
