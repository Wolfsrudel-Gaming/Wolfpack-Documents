<?php
declare(strict_types=1);
defined('SAMS_ROOT') || exit;

/** Andockstellen der Behörden und des Einsatzdienstes: Fahrzeuge, Flugbetrieb, Lizenzen, Haft, Asservaten, Gericht, Anfragen, Portal, Geräte, Bestand, Objekte, Leitstelle. */

/** Status mit Bezeichnung für Antworten. */
function dock_state(array $map, string $key, string $name = 'status'): array
{
    return [$name => $key, $name . '_label' => $map[$key][1] ?? $key];
}

/** Suchtext auf mehrere Spalten anwenden. */
function dock_search(array $in, array $cols, string &$where, array &$params): void
{
    if (($q = int_in($in, 'q', 100)) !== '') {
        $where .= ' AND (' . implode(' OR ', array_map(fn($c) => "$c LIKE ?", $cols)) . ')';
        array_push($params, ...array_fill(0, count($cols), like($q)));
    }
}

// ------------------------------------------------------------ Fahrzeuge (Land, Luft, Wasser)

function dock_vehicle_info(array $v): array
{
    return ['id' => (int) $v['id'], 'plate' => $v['plate'], 'class' => $v['vclass'] ?: 'land', 'class_label' => VEHICLE_CLASSES[$v['vclass'] ?: 'land'] ?? '', 'model' => (string) $v['model'], 'color' => (string) $v['color'], 'vin' => (string) $v['vin'],
        'owner' => (string) $v['owner_name'], 'owner_citizen_id' => (string) $v['owner_citizen_id']] + dock_state(VEHICLE_STATUS, (string) $v['status'])
        + ['valid_until' => (string) $v['valid_until'], 'expired' => $v['valid_until'] !== '' && $v['valid_until'] < date('Y-m-d'), 'faction_id' => (int) $v['faction_id'], 'updated_at' => $v['updated_at']];
}

function dock_do_vehicles(array $in, array $c): array
{
    $where = dock_where(dock_ids($in, $c));
    $params = [];
    if (int_in($in, 'plate') !== '') {
        $where .= ' AND plate = ?';
        $params[] = normalize_plate(int_in($in, 'plate', 32));
    }
    if (int_in($in, 'citizen_id') !== '') {
        $where .= ' AND owner_citizen_id = ?';
        $params[] = int_in($in, 'citizen_id', 64);
    }
    foreach (['status' => ['status', VEHICLE_STATUS], 'class' => ['vclass', VEHICLE_CLASSES]] as $k => [$col, $opts]) {
        if (($v = dock_choice($in, $k, $opts)) !== null) {
            $where .= " AND $col = ?";
            $params[] = $v;
        }
    }
    dock_search($in, ['plate', 'owner_name', 'model', 'vin'], $where, $params);
    return ['vehicles' => array_map('dock_vehicle_info', all("SELECT * FROM vehicles WHERE $where ORDER BY updated_at DESC, id DESC LIMIT " . dock_limit($in), $params))];
}

function dock_do_vehicle_save(array $in, array $c): array
{
    $plate = normalize_plate(int_in($in, 'plate', 32));
    if (int_in($in, 'id') !== '') {
        $v = dock_row('vehicles', $in, $c, 'Fahrzeug');
    } else {
        dock_faction($in, $c);
        $v = $plate === '' ? dock_fail('plate angeben (Buchstaben und Ziffern).') : one('SELECT * FROM vehicles WHERE plate = ? AND ' . fw() . ' ORDER BY id DESC LIMIT 1', [mb_substr($plate, 0, 16)]);
    }
    $new = normalize_plate(int_in($in, 'new_plate', 32)) ?: ($plate ?: (string) $v['plate']);
    $row = ['plate' => mb_substr($new, 0, 16)] + dock_text($in, ['model' => 190, 'color' => 64, 'vin' => 64, 'notes' => 2000]);
    if (scalar('SELECT id FROM vehicles WHERE plate = ? AND id <> ? AND ' . fw(), [$row['plate'], $v['id'] ?? 0])) {
        dock_fail('Das Kennzeichen ' . $row['plate'] . ' ist bereits registriert.');
    }
    if (($x = dock_choice($in, 'class', VEHICLE_CLASSES)) !== null) {
        $row['vclass'] = $x;
    }
    if (($x = dock_choice($in, 'status', VEHICLE_STATUS)) !== null) {
        $row['status'] = $x;
    }
    if (($d = dock_date($in, 'valid_until')) !== null) {
        $row['valid_until'] = $d;
    }
    if (array_intersect(['record_id', 'citizen_id', 'name', 'first_name', 'last_name'], array_keys($in))) { // Halter/in (auch Halterwechsel)
        $o = dock_person($in, false);
        $row += ['patient_id' => $o['patient_id'], 'owner_name' => $o['name'], 'owner_citizen_id' => $o['citizen_id']];
    }
    if ($v) {
        update('vehicles', (int) $v['id'], $row + ['updated_at' => now()]);
        dock_log($c, 'vehicle.update', 'vehicle', (int) $v['id'], $row['plate'] . ' · ' . VEHICLE_STATUS[$row['status'] ?? $v['status']][1]);
        $id = (int) $v['id'];
    } else {
        $id = insert('vehicles', $row + ['created_by' => $c['uid'], 'created_at' => now(), 'updated_at' => now()]);
        dock_log($c, 'vehicle.create', 'vehicle', $id, $row['plate'] . ' ' . ($row['model'] ?? ''));
    }
    return ['created' => !$v, 'vehicle' => dock_vehicle_info(one('SELECT * FROM vehicles WHERE id = ?', [$id]))];
}

function dock_do_vehicle_status(array $in, array $c): array
{
    $v = dock_row('vehicles', $in, $c, 'Fahrzeug', ['plate' => 'plate']);
    $to = dock_choice($in, 'status', VEHICLE_STATUS);
    $note = int_in($in, 'note');
    update('vehicles', (int) $v['id'], ['status' => $to, 'updated_at' => now()] + ($note !== '' ? ['notes' => mb_substr(trim($v['notes'] . "\n" . fmt_date(now()) . ': ' . $note), -2000)] : []));
    dock_log($c, 'vehicle.update', 'vehicle', (int) $v['id'], $v['plate'] . ' · ' . VEHICLE_STATUS[$to][1] . ($note !== '' ? ': ' . $note : ''));
    return ['vehicle' => dock_vehicle_info(one('SELECT * FROM vehicles WHERE id = ?', [$v['id']]))];
}

// ------------------------------------------------------------ Luftfahrzeuge der Flotte

function dock_aircraft_info(array $a): array
{
    $due = (int) $a['maintenance_at'] > 0 && (int) $a['minutes_total'] >= (int) $a['maintenance_at'];
    return ['id' => (int) $a['id'], 'callsign' => $a['callsign'], 'registration' => (string) $a['registration'], 'kind' => $a['kind'], 'model' => (string) $a['model']] + dock_state(AIRCRAFT_STATUS, (string) $a['status'])
        + ['hours_total' => round((int) $a['minutes_total'] / 60, 1), 'maintenance_at_hours' => (int) $a['maintenance_at'] > 0 ? round((int) $a['maintenance_at'] / 60, 1) : null, 'maintenance_due' => $due, 'active' => (bool) $a['active'],
            'airborne' => (bool) scalar("SELECT id FROM flight_plans WHERE aircraft_id = ? AND status = 'active'", [$a['id']]), 'faction_id' => (int) $a['faction_id']];
}

/** Luftfahrzeug der Flotte über id, aircraft (Rufname oder Kennung), callsign oder registration. */
function dock_aircraft_row(array $in, array $c, string $idKey = 'id'): array
{
    $v = int_in($in, 'aircraft') ?: (int_in($in, 'callsign') ?: int_in($in, 'registration'));
    if (int_in($in, $idKey) !== '') {
        return dock_row('aircraft', $in, $c, 'Luftfahrzeug', [], $idKey);
    }
    if ($v === '') {
        dock_fail('aircraft angeben (Rufname oder Kennung).');
    }
    dock_faction($in, $c);
    return aircraft_by_text($v) ?? dock_fail('Luftfahrzeug „' . $v . '“ ist in der Flotte nicht angemeldet.');
}

function dock_do_aircraft(array $in, array $c): array
{
    return ['aircraft' => array_map('dock_aircraft_info', all('SELECT * FROM aircraft WHERE ' . dock_where(dock_ids($in, $c)) . (int_flag($in, 'inactive') ? '' : ' AND active = 1') . ' ORDER BY callsign'))];
}

function dock_do_aircraft_save(array $in, array $c): array
{
    if (int_in($in, 'id') !== '') {
        $a = dock_row('aircraft', $in, $c, 'Luftfahrzeug');
    } else {
        dock_faction($in, $c);
        $v = int_in($in, 'registration') ?: int_in($in, 'callsign');
        $a = $v === '' ? dock_fail('callsign angeben (Rufname, z. B. Air Rescue 1).') : aircraft_by_text($v);
    }
    $row = dock_text($in, ['callsign' => 32, 'registration' => 32, 'model' => 190, 'notes' => 2000]);
    if (($row['callsign'] ?? ($a['callsign'] ?? '')) === '') {
        dock_fail('callsign angeben (Rufname, z. B. Air Rescue 1).');
    }
    foreach (['kind' => AIRCRAFT_KINDS, 'status' => AIRCRAFT_STATUS] as $k => $opts) {
        if (($x = dock_choice($in, $k, $opts)) !== null) {
            $row[$k] = $x;
        }
    }
    if (array_key_exists('active', $in)) {
        $row['active'] = int_flag($in, 'active') ? 1 : 0;
    }
    $interval = dock_int($in, 'maintenance_hours', 0, 10000);
    $total = dock_int($in, 'hours_total', 0, 100000);
    if ($total !== null) {
        $row['minutes_total'] = $total * 60;
    }
    if ($interval !== null) {
        $row += ['maintenance_interval' => $interval * 60, 'maintenance_at' => $interval > 0 ? ($row['minutes_total'] ?? (int) ($a['minutes_total'] ?? 0)) + $interval * 60 : 0];
    }
    if ($a) {
        update('aircraft', (int) $a['id'], $row + ['updated_at' => now()]);
        $id = (int) $a['id'];
    } else {
        $id = insert('aircraft', $row + ['active' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }
    dock_log($c, $a ? 'flightlog.aircraft' : 'flightlog.register', 'aircraft', $id, $row['callsign'] ?? $a['callsign']);
    return ['created' => !$a, 'aircraft' => dock_aircraft_info(one('SELECT * FROM aircraft WHERE id = ?', [$id]))];
}

function dock_do_aircraft_status(array $in, array $c): array
{
    $a = dock_aircraft_row($in, $c);
    $to = dock_choice($in, 'status', AIRCRAFT_STATUS);
    update('aircraft', (int) $a['id'], ['status' => $to, 'updated_at' => now()]);
    dock_log($c, 'flightlog.aircraft', 'aircraft', (int) $a['id'], $a['callsign'] . ' → ' . AIRCRAFT_STATUS[$to][1] . (int_in($in, 'note') !== '' ? ': ' . int_in($in, 'note') : ''));
    return ['aircraft' => dock_aircraft_info(['status' => $to] + $a)];
}

function dock_do_aircraft_maintenance(array $in, array $c): array
{
    $a = dock_aircraft_row($in, $c);
    $row = ['status' => 'ok', 'maintenance_at' => (int) $a['maintenance_interval'] > 0 ? (int) $a['minutes_total'] + (int) $a['maintenance_interval'] : 0];
    update('aircraft', (int) $a['id'], $row + ['updated_at' => now()]);
    dock_log($c, 'flightlog.maintenance', 'aircraft', (int) $a['id'], $a['callsign'] . ' Wartung durchgeführt bei ' . minutes_hm((int) $a['minutes_total']));
    return ['aircraft' => dock_aircraft_info($row + $a)];
}

// ------------------------------------------------------------ Flüge

function dock_flight_info(array $p): array
{
    $private = dock_private((int) $p['faction_id']);
    return ['id' => (int) $p['id']] + dock_state(FLIGHT_STATUS, (string) $p['status']) + ['callsign' => (string) $p['callsign'], 'registration' => (string) $p['registration'], 'aircraft_id' => $p['aircraft_id'] ? (int) $p['aircraft_id'] : null,
        'from' => (string) $p['start_place'], 'to' => (string) $p['end_place'], 'departure_at' => $p['departure_at'], 'started_at' => $p['started_at'], 'ended_at' => $p['ended_at'], 'minutes' => (int) $p['minutes'], 'persons' => (int) $p['persons'], 'faction_id' => (int) $p['faction_id']]
        + ($private ? [] : ['pilot' => $p['pilot_id'] ? (string) scalar('SELECT name FROM users WHERE id = ?', [(int) $p['pilot_id']]) : (string) $p['pilot_name'], 'pilot_citizen_id' => (string) $p['pilot_citizen_id'], 'crew' => (string) $p['crew'], 'mission' => (string) $p['mission'], 'note' => (string) $p['note']]);
}

function dock_do_flights(array $in, array $c): array
{
    $where = dock_where(dock_ids($in, $c));
    $params = [];
    $st = int_in($in, 'status');
    if ($st === '' || $st === 'open') {
        $where .= " AND status IN ('planned', 'active')";
    } elseif ($st !== 'all') {
        $where .= ' AND status = ?';
        $params[] = dock_choice($in, 'status', FLIGHT_STATUS);
    }
    dock_search($in, ['callsign', 'registration', 'pilot_name', 'mission'], $where, $params);
    return ['flights' => array_map('dock_flight_info', all("SELECT * FROM flight_plans WHERE $where ORDER BY status = 'active' DESC, id DESC LIMIT " . dock_limit($in), $params))];
}

/** Flug anmelden: Luftfahrzeug der Flotte (aircraft) oder beliebige, auch private Kennung (registration). */
function dock_plan_create(array $in, array $c): array
{
    dock_faction($in, $c);
    $text = int_in($in, 'aircraft', 32);
    $reg = int_in($in, 'registration', 32);
    $ac = aircraft_by_text($text ?: $reg);
    if (!$ac && $text !== '') {
        dock_fail('Luftfahrzeug „' . $text . '“ ist in der Flotte nicht angemeldet. Private Luftfahrzeuge mit registration angeben.');
    }
    if (!$ac && $reg === '') {
        dock_fail('aircraft (Rufname oder Kennung aus der Flotte) oder registration (beliebige Kennung) angeben.');
    }
    if ($ac && ($p = aircraft_problem($ac)) !== '') {
        dock_fail($p);
    }
    if ($open = flight_plan_open($ac, $reg)) {
        dock_fail('Für ' . ($open['callsign'] ?: $open['registration']) . ' ist bereits Flug #' . $open['id'] . ' ' . FLIGHT_STATUS[$open['status']][1] . '.');
    }
    $pilot = int_in($in, 'pilot') !== '' ? dock_user_ref(int_in($in, 'pilot')) : null;
    $cid = int_in($in, 'pilot_citizen_id', 64);
    if (!$pilot && $cid !== '') {
        $pilot = dock_user_ref($cid);
    }
    if (!$pilot && $c['actor'] && int_in($in, 'pilot') === '' && int_in($in, 'pilot_name') === '' && (int) $c['actor']['faction_id'] === fid()) {
        $pilot = $c['actor'];
    }
    $row = ['callsign' => int_in($in, 'callsign', 32), 'registration' => $reg, 'pilot_id' => $pilot ? (int) $pilot['id'] : null, 'pilot_name' => $pilot ? (string) $pilot['name'] : (int_in($in, 'pilot_name') ?: int_in($in, 'pilot')),
        'pilot_citizen_id' => $cid ?: (string) ($pilot['citizen_id'] ?? ''), 'crew' => int_in($in, 'crew'), 'persons' => dock_int($in, 'persons', 1, 999, 1), 'mission' => int_in($in, 'mission'), 'start_place' => int_in($in, 'from'),
        'end_place' => int_in($in, 'to'), 'departure_at' => dock_time($in, 'departure_at'), 'note' => int_in($in, 'note'), 'source' => mb_substr(dock_label($c), 0, 190)];
    if ($row['pilot_name'] === '') {
        dock_fail('pilot (Konto) oder pilot_name angeben.');
    }
    $id = flight_plan_create($ac, $row, $c['uid']);
    $plan = one('SELECT * FROM flight_plans WHERE id = ?', [$id]);
    dock_log($c, 'flight.plan', 'flight', $id, ($plan['callsign'] ?: $plan['registration']) . ': ' . trim($plan['start_place'] . ' → ' . $plan['end_place'], ' →') . ($plan['mission'] !== '' ? ' · ' . $plan['mission'] : ''));
    return $plan;
}

/** Offener Flug über id, aircraft oder registration. */
function dock_plan_row(array $in, array $c, bool $required = true): ?array
{
    if (int_in($in, 'id') !== '') {
        $p = dock_row('flight_plans', $in, $c, 'Flug');
        return in_array($p['status'], ['planned', 'active'], true) ? $p : dock_fail('Flug #' . $p['id'] . ' ist bereits ' . FLIGHT_STATUS[$p['status']][1] . '.');
    }
    $v = int_in($in, 'aircraft', 32) ?: int_in($in, 'registration', 32);
    if ($v === '') {
        dock_fail('id, aircraft oder registration angeben.');
    }
    dock_faction($in, $c);
    return flight_plan_open(aircraft_by_text($v), $v) ?? ($required ? dock_fail('Für ' . $v . ' ist kein Flug angemeldet.') : null);
}

function dock_do_flight_plan(array $in, array $c): array
{
    return ['flight' => dock_flight_info(dock_plan_create($in, $c))];
}

function dock_do_flight_start(array $in, array $c): array
{
    $p = dock_plan_row($in, $c, false) ?? dock_plan_create($in, $c); // ohne Anmeldung: anmelden und gleich starten
    if ($p['status'] === 'active') {
        dock_fail('Flug #' . $p['id'] . ' ist bereits in der Luft.');
    }
    if ($p['aircraft_id'] && ($t = aircraft_problem(one('SELECT * FROM aircraft WHERE id = ?', [$p['aircraft_id']]))) !== '') {
        dock_fail($t);
    }
    flight_plan_start($p);
    dock_log($c, 'flight.start', 'flight', (int) $p['id'], ($p['callsign'] ?: $p['registration']) . ' gestartet');
    return ['flight' => dock_flight_info(one('SELECT * FROM flight_plans WHERE id = ?', [$p['id']]))];
}

function dock_do_flight_end(array $in, array $c): array
{
    $p = dock_plan_row($in, $c);
    if ($p['status'] !== 'active' && int_in($in, 'minutes') === '') {
        dock_fail('Flug #' . $p['id'] . ' ist noch nicht gestartet. Zuerst flight_start aufrufen oder minutes mitsenden.');
    }
    $min = flight_plan_land($p, ['minutes' => dock_int($in, 'minutes', 1, 1440, 0), 'winch_ops' => dock_int($in, 'winch_ops', 0, 999, 0), 'landings' => dock_int($in, 'landings', 0, 999, 1), 'end_place' => int_in($in, 'to'), 'note' => int_in($in, 'note')], $c['uid']);
    dock_log($c, 'flight.land', 'flight', (int) $p['id'], ($p['callsign'] ?: $p['registration']) . ' gelandet nach ' . $min . ' min');
    $p = one('SELECT * FROM flight_plans WHERE id = ?', [$p['id']]);
    return ['flight' => dock_flight_info($p), 'logged' => (bool) $p['flight_id']];
}

function dock_do_flight_cancel(array $in, array $c): array
{
    $p = dock_plan_row($in, $c);
    flight_plan_cancel($p, int_in($in, 'note'));
    dock_log($c, 'flight.cancel', 'flight', (int) $p['id'], ($p['callsign'] ?: $p['registration']) . ' abgesagt' . (int_in($in, 'note') !== '' ? ': ' . int_in($in, 'note') : ''));
    return ['id' => (int) $p['id']];
}

function dock_do_flight_log(array $in, array $c): array
{
    $a = dock_aircraft_row($in, $c, 'aircraft_id');
    $pilot = dock_user_field($in, 'pilot') ?? ($c['actor'] && (int) $c['actor']['faction_id'] === fid() ? $c['actor'] : null);
    $id = flight_log($a, ['flown_on' => dock_date($in, 'date') ?: date('Y-m-d'), 'pilot_id' => $pilot ? (int) $pilot['id'] : null, 'crew' => int_in($in, 'crew'), 'mission' => int_in($in, 'mission'), 'start_place' => int_in($in, 'from'),
        'end_place' => int_in($in, 'to'), 'minutes' => dock_int($in, 'minutes', 1, 1440), 'winch_ops' => dock_int($in, 'winch_ops', 0, 999, 0), 'landings' => dock_int($in, 'landings', 0, 999, 1), 'recorded_by' => $c['uid']]);
    dock_log($c, 'flightlog.flight', 'aircraft', (int) $a['id'], $a['callsign'] . ': ' . int_in($in, 'mission'));
    return ['id' => $id, 'aircraft' => dock_aircraft_info(one('SELECT * FROM aircraft WHERE id = ?', [$a['id']]))];
}

function dock_do_flight_book(array $in, array $c): array
{
    $where = dock_where(dock_ids($in, $c), 'f');
    $params = [];
    if (int_in($in, 'aircraft') !== '') {
        $where .= ' AND (LOWER(a.callsign) = LOWER(?) OR LOWER(a.registration) = LOWER(?))';
        array_push($params, int_in($in, 'aircraft'), int_in($in, 'aircraft'));
    }
    foreach (['from' => '>=', 'to' => '<='] as $k => $op) {
        if ($d = dock_date($in, $k)) {
            $where .= " AND f.flown_on $op ?";
            $params[] = $d;
        }
    }
    $rows = all("SELECT f.*, a.callsign, a.registration, u.name AS pilot FROM flights f JOIN aircraft a ON a.id = f.aircraft_id LEFT JOIN users u ON u.id = f.pilot_id WHERE $where ORDER BY f.flown_on DESC, f.id DESC LIMIT " . dock_limit($in), $params);
    return ['entries' => array_map(fn($f) => ['id' => (int) $f['id'], 'date' => $f['flown_on'], 'callsign' => $f['callsign'], 'registration' => $f['registration'], 'minutes' => (int) $f['minutes'], 'winch_ops' => (int) $f['winch_ops'], 'landings' => (int) $f['landings'],
        'from' => $f['start_place'], 'to' => $f['end_place'], 'faction_id' => (int) $f['faction_id']] + (dock_private((int) $f['faction_id']) ? [] : ['pilot' => (string) $f['pilot'], 'crew' => $f['crew'], 'mission' => $f['mission']]), $rows)];
}

// ------------------------------------------------------------ Lizenzen

function dock_license_info(array $l): array
{
    return ['id' => (int) $l['id'], 'type' => $l['type'], 'classes' => (string) $l['classes'], 'number' => (string) $l['number']] + dock_state(LICENSE_STATUS, license_state($l), 'state')
        + ['issued_on' => (string) $l['issued_on'], 'expires_on' => (string) $l['expires_on'], 'suspended_until' => (string) $l['suspended_until'], 'faction_id' => (int) $l['faction_id']] + dock_who((int) $l['faction_id'], (string) $l['name'], (string) $l['citizen_id']);
}

function dock_do_licenses(array $in, array $c): array
{
    if (int_flag($in, 'types')) {
        dock_faction($in, $c);
        return ['types' => license_types()];
    }
    $where = dock_where(dock_ids($in, $c, true));
    $params = [];
    foreach (['citizen_id' => 'citizen_id', 'number' => 'number', 'type' => 'type'] as $k => $col) {
        if (int_in($in, $k) !== '') {
            $where .= " AND LOWER($col) = LOWER(?)";
            $params[] = int_in($in, $k, 64);
        }
    }
    dock_search($in, ['name', 'number'], $where, $params);
    return ['licenses' => array_map('dock_license_info', all("SELECT * FROM licenses WHERE $where ORDER BY updated_at DESC, id DESC LIMIT " . dock_limit($in), $params))];
}

function dock_do_license_issue(array $in, array $c): array
{
    dock_faction($in, $c);
    $type = dock_choice($in, 'type', license_types());
    $row = dock_person($in) + ['type' => $type, 'classes' => int_in($in, 'classes', 64), 'number' => int_in($in, 'number', 32) ?: authority_number('licenses', 'LIZ'), 'issued_on' => dock_date($in, 'issued_on') ?: date('Y-m-d'),
        'expires_on' => (string) dock_date($in, 'expires_on'), 'status' => 'valid', 'note' => int_in($in, 'note'), 'created_by' => $c['uid'], 'created_at' => now(), 'updated_by' => $c['uid'], 'updated_at' => now()];
    if ($row['citizen_id'] !== '' && ($old = one("SELECT * FROM licenses WHERE citizen_id = ? AND type = ? AND status <> 'revoked' AND " . fw(), [$row['citizen_id'], $type]))) {
        dock_fail('Diese Person hat bereits eine Lizenz dieser Art (' . $old['number'] . '). Mit license_status verlängern.');
    }
    $id = insert('licenses', $row);
    dock_log($c, 'license.issue', 'license', $id, $type . ' für ' . $row['name']);
    return ['license' => dock_license_info(one('SELECT * FROM licenses WHERE id = ?', [$id]))];
}

const DOCK_LICENSE_ACTIONS = ['extend' => 'verlängern', 'suspend' => 'sperren', 'revoke' => 'entziehen', 'reinstate' => 'wieder freigeben'];

function dock_do_license_status(array $in, array $c): array
{
    if (int_in($in, 'id') === '' && int_in($in, 'number') === '' && int_in($in, 'citizen_id') !== '') {
        dock_faction($in, $c);
        $in['id'] = scalar('SELECT id FROM licenses WHERE citizen_id = ? AND LOWER(type) = LOWER(?) AND ' . fw() . " ORDER BY status = 'revoked', id DESC LIMIT 1", [int_in($in, 'citizen_id', 64), int_in($in, 'type', 64)]) ?: dock_fail('Keine solche Lizenz für diese Bürger-ID (citizen_id und type angeben).');
    }
    $l = dock_row('licenses', $in, $c, 'Lizenz', ['number' => 'number']);
    $do = dock_choice($in, 'action', DOCK_LICENSE_ACTIONS);
    $note = int_in($in, 'note');
    if (in_array($do, ['suspend', 'revoke'], true) && $note === '') {
        dock_fail('note angeben (Grund der Sperre bzw. des Entzugs).');
    }
    $row = match ($do) {
        'extend' => ['expires_on' => dock_date($in, 'expires_on') ?: dock_fail('expires_on angeben (neues Ablaufdatum).'), 'status' => $l['status'] === 'revoked' ? 'revoked' : 'valid', 'suspended_until' => '', 'reminded' => 0],
        'suspend' => ['status' => 'suspended', 'suspended_until' => (string) dock_date($in, 'until')],
        'revoke' => ['status' => 'revoked'],
        'reinstate' => ['status' => 'valid', 'suspended_until' => ''],
    };
    update('licenses', (int) $l['id'], $row + ['note' => $note !== '' ? $note : $l['note'], 'updated_by' => $c['uid'], 'updated_at' => now()]);
    dock_log($c, 'license.' . $do, 'license', (int) $l['id'], $l['type'] . ' ' . $l['name'] . ($note !== '' ? ': ' . $note : ''));
    return ['license' => dock_license_info($row + $l)];
}

// ------------------------------------------------------------ Haftbuch

function dock_custody_info(array $k): array
{
    return ['id' => (int) $k['id'], 'status' => $k['status'], 'arrested_at' => $k['arrested_at'], 'jail_units' => (int) $k['jail_units'], 'cell' => (string) $k['cell'], 'release_due' => $k['status'] === 'in' ? custody_release_due($k) : null,
        'released_at' => $k['released_at'], 'lawyer' => (bool) $k['lawyer'], 'phone_call' => (bool) $k['phone_call'], 'faction_id' => (int) $k['faction_id']]
        + (dock_private((int) $k['faction_id']) ? [] : ['reason' => mb_strimwidth((string) $k['reason'], 0, 240, '…'), 'release_note' => (string) $k['release_note']]) + dock_who((int) $k['faction_id'], (string) $k['name'], (string) $k['citizen_id']);
}

function dock_do_custody(array $in, array $c): array
{
    $where = dock_where(dock_ids($in, $c, true)) . (int_flag($in, 'history') ? '' : " AND status = 'in'");
    $params = [];
    if (int_in($in, 'citizen_id') !== '') {
        $where .= ' AND citizen_id = ?';
        $params[] = int_in($in, 'citizen_id', 64);
    }
    return ['custody' => array_map('dock_custody_info', all("SELECT * FROM custody WHERE $where ORDER BY status = 'in' DESC, id DESC LIMIT " . dock_limit($in), $params))];
}

function dock_do_custody_intake(array $in, array $c): array
{
    dock_faction($in, $c);
    $row = dock_person($in) + ['arrested_at' => dock_time($in, 'arrested_at') ?? now(), 'arrested_by' => $c['uid'], 'reason' => int_in($in, 'reason', 4000), 'jail_units' => dock_int($in, 'jail_units', 0, 9999, 0),
        'cell' => int_in($in, 'cell', 64), 'belongings' => int_in($in, 'belongings', 4000), 'fit_check' => '', 'lawyer' => int_flag($in, 'lawyer') ? 1 : 0, 'phone_call' => 0, 'status' => 'in', 'created_at' => now()];
    if ($row['citizen_id'] !== '' && scalar("SELECT id FROM custody WHERE citizen_id = ? AND status = 'in' AND " . fw(), [$row['citizen_id']])) {
        dock_fail('Diese Person ist bereits in Gewahrsam.');
    }
    $id = insert('custody', $row);
    dock_log($c, 'custody.intake', 'custody', $id, $row['name'] . ': ' . mb_substr($row['reason'], 0, 120));
    $closed = 0;
    if (int_flag($in, 'close_wanted') && $row['citizen_id'] !== '') {
        foreach (wanted_lookup($row['citizen_id']) as $w) {
            if ((int) $w['faction_id'] === fid()) {
                update('wanted', (int) $w['id'], ['status' => 'closed', 'closed_at' => now(), 'closed_by' => $c['uid'], 'close_note' => 'Festgenommen, Gewahrsam']);
                integration_wanted_event('wanted.closed', (int) $w['id']);
                $closed++;
            }
        }
    }
    return ['custody' => dock_custody_info(one('SELECT * FROM custody WHERE id = ?', [$id])), 'wanted_closed' => $closed];
}

/** Laufender Gewahrsam über id oder citizen_id. */
function dock_custody_row(array $in, array $c): array
{
    if (int_in($in, 'id') === '') {
        $ids = integration_faction_ids($c['integ']) ?: [0];
        $in['id'] = (int_in($in, 'citizen_id') !== '' ? scalar("SELECT id FROM custody WHERE citizen_id = ? AND status = 'in' AND " . dock_where($ids) . ' ORDER BY id DESC LIMIT 1', [int_in($in, 'citizen_id', 64)]) : null) ?: dock_fail('Kein laufender Gewahrsam gefunden (id oder citizen_id angeben).');
    }
    $k = dock_row('custody', $in, $c, 'Gewahrsam');
    return $k['status'] === 'in' ? $k : dock_fail('Der Gewahrsam ist bereits beendet.');
}

function dock_do_custody_update(array $in, array $c): array
{
    $k = dock_custody_row($in, $c);
    $row = dock_text($in, ['cell' => 64, 'belongings' => 4000]);
    if (($u = dock_int($in, 'jail_units', 0, 9999)) !== null) {
        $row['jail_units'] = $u;
    }
    if (($f = dock_choice($in, 'fit_check', array_filter(CUSTODY_FIT, fn($k) => $k !== '', ARRAY_FILTER_USE_KEY))) !== null) {
        $row['fit_check'] = $f;
    }
    foreach (['lawyer', 'phone_call'] as $f) {
        if (array_key_exists($f, $in)) {
            $row[$f] = int_flag($in, $f) ? 1 : 0;
        }
    }
    if ($row) {
        update('custody', (int) $k['id'], $row);
        dock_log($c, 'custody.update', 'custody', (int) $k['id'], (string) $k['name']);
    }
    return ['custody' => dock_custody_info($row + $k)];
}

function dock_do_custody_release(array $in, array $c): array
{
    $k = dock_custody_row($in, $c);
    $to = dock_choice($in, 'to', ['released' => 'entlassen', 'transferred' => 'überstellt']) ?? 'released';
    $row = ['status' => $to, 'released_at' => now(), 'released_by' => $c['uid'], 'release_note' => int_in($in, 'note') ?: ($to === 'transferred' ? 'überstellt' : 'entlassen')];
    update('custody', (int) $k['id'], $row);
    dock_log($c, 'custody.' . $to, 'custody', (int) $k['id'], $k['name'] . ': ' . $row['release_note']);
    return ['custody' => dock_custody_info($row + $k)];
}

// ------------------------------------------------------------ Asservaten

function dock_evidence_info(array $e): array
{
    return ['id' => (int) $e['id'], 'number' => $e['number'], 'title' => $e['title'], 'category' => (string) $e['category'], 'quantity' => (string) $e['quantity'], 'storage' => (string) $e['storage']] + dock_state(EVIDENCE_STATUS, (string) $e['status'])
        + ['owner' => (string) $e['owner'], 'found_at' => $e['found_at'], 'found_location' => (string) $e['found_location'], 'case_id' => $e['case_id'] ? (int) $e['case_id'] : null, 'faction_id' => (int) $e['faction_id']];
}

function dock_do_evidence(array $in, array $c): array
{
    if (int_in($in, 'id') !== '' || int_in($in, 'number') !== '') {
        $e = dock_row('evidence', $in, $c, 'Asservat', ['number' => 'number']);
        return ['evidence' => [dock_evidence_info($e) + ['description' => (string) $e['description'], 'moves' => array_map(fn($m) => ['action' => $m['action'], 'note' => $m['note'], 'counterpart' => $m['counterpart'], 'by' => (string) $m['name'], 'at' => $m['created_at']],
            all('SELECT m.*, u.name FROM evidence_moves m LEFT JOIN users u ON u.id = m.user_id WHERE m.evidence_id = ? ORDER BY m.id', [$e['id']]))]]];
    }
    $where = dock_where(dock_ids($in, $c));
    $params = [];
    if (($s = dock_choice($in, 'status', EVIDENCE_STATUS)) !== null) {
        $where .= ' AND status = ?';
        $params[] = $s;
    }
    dock_search($in, ['number', 'title', 'owner', 'storage'], $where, $params);
    return ['evidence' => array_map('dock_evidence_info', all("SELECT * FROM evidence WHERE $where ORDER BY id DESC LIMIT " . dock_limit($in), $params))];
}

function dock_do_evidence_create(array $in, array $c): array
{
    dock_faction($in, $c);
    $p = dock_person($in, false);
    $case = null;
    if (int_in($in, 'case') !== '') {
        $case = one('SELECT * FROM cases WHERE (id = ? OR number = ?) AND ' . fw(), [ctype_digit(int_in($in, 'case')) ? (int) int_in($in, 'case') : 0, int_in($in, 'case')]) ?? dock_fail('case: Vorgang nicht gefunden.');
    }
    $row = ['number' => authority_number('evidence', 'AS'), 'title' => int_in($in, 'title'), 'description' => int_in($in, 'description', 4000), 'category' => dock_choice($in, 'category', EVIDENCE_CATEGORIES) ?? 'Sonstiges', 'quantity' => int_in($in, 'quantity'),
        'storage' => int_in($in, 'storage'), 'patient_id' => $p['patient_id'], 'owner' => $p['name'], 'case_id' => $case ? (int) $case['id'] : null, 'found_at' => dock_time($in, 'found_at') ?? now(), 'found_location' => int_in($in, 'found_location'),
        'status' => 'stored', 'created_by' => $c['uid'], 'created_at' => now(), 'updated_at' => now()];
    $id = insert('evidence', $row);
    evidence_move($id, 'stored', 'Erfasst' . ($row['found_location'] !== '' ? ', aufgefunden: ' . $row['found_location'] : '') . ' · ' . dock_label($c), $row['storage'], $c['uid']);
    dock_log($c, 'evidence.create', 'evidence', $id, $row['number'] . ' ' . $row['title']);
    return ['evidence' => dock_evidence_info(one('SELECT * FROM evidence WHERE id = ?', [$id]))];
}

function dock_do_evidence_move(array $in, array $c): array
{
    $e = dock_row('evidence', $in, $c, 'Asservat', ['number' => 'number']);
    $do = dock_choice($in, 'action', array_map(fn($a) => $a[0], EVIDENCE_ACTIONS));
    $def = EVIDENCE_ACTIONS[$do];
    [$note, $to] = [int_in($in, 'note'), int_in($in, 'counterpart')];
    if (!in_array($e['status'], $def[1], true)) {
        dock_fail('Im Status „' . EVIDENCE_STATUS[$e['status']][1] . '“ ist diese Aktion nicht möglich.');
    }
    if (in_array($do, ['handed_over', 'returned'], true) && $to === '') {
        dock_fail('counterpart angeben (an wen wird übergeben?).');
    }
    if (in_array($do, ['destroyed', 'note'], true) && $note === '') {
        dock_fail('note angeben (Grund bzw. Vermerk).');
    }
    $row = ($def[2] ? ['status' => $def[2]] : []) + ($do === 'stored' && $to !== '' ? ['storage' => $to] : []);
    update('evidence', (int) $e['id'], $row + ['updated_at' => now()]);
    evidence_move((int) $e['id'], $do, trim($note . ' · ' . dock_label($c), ' ·'), $to, $c['uid']);
    dock_log($c, 'evidence.' . $do, 'evidence', (int) $e['id'], $e['number'] . ': ' . trim($to . ' ' . $note));
    return ['evidence' => dock_evidence_info($row + $e)];
}

// ------------------------------------------------------------ Gericht

function dock_hearing_info(array $h): array
{
    $name = fn($id) => $id ? (string) scalar('SELECT name FROM users WHERE id = ?', [(int) $id]) : '';
    return ['id' => (int) $h['id'], 'kind' => (string) $h['kind'], 'starts_at' => $h['starts_at'], 'room' => (string) $h['room']] + dock_state(HEARING_STATUS, (string) $h['status']) + ['faction_id' => (int) $h['faction_id']]
        + (dock_private((int) $h['faction_id']) ? [] : ['title' => $h['title'], 'case_ref' => (string) $h['case_ref'], 'judge' => $name($h['judge_id']), 'prosecutor' => $name($h['prosecutor_id']), 'lawyer' => $name($h['lawyer_id']), 'participants' => (string) $h['participants']]);
}

function dock_do_hearings(array $in, array $c): array
{
    $where = dock_where(dock_ids($in, $c, true)) . ' AND starts_at >= ? AND starts_at < ?';
    $from = dock_date($in, 'from') ?: date('Y-m-d');
    $to = dock_date($in, 'to') ?: date('Y-m-d', strtotime($from . ' +30 days'));
    return ['from' => $from, 'to' => $to, 'hearings' => array_map('dock_hearing_info', all("SELECT * FROM hearings WHERE $where ORDER BY starts_at LIMIT " . dock_limit($in), [$from . ' 00:00:00', date('Y-m-d 00:00:00', strtotime($to . ' +1 day'))]))];
}

/** Beteiligte bei Gericht: eigene Konten und Anwältinnen/Anwälte der Kanzleien. */
function dock_court_person(array $in, string $key): ?int
{
    $v = int_in($in, $key);
    if ($v === '') {
        return null;
    }
    $people = court_people();
    $hits = array_values(array_filter($people, fn($p) => (string) $p['id'] === $v)) ?: array_values(array_filter($people, fn($p) => mb_strtolower($p['name']) === mb_strtolower($v)));
    if (count($hits) === 1) {
        return (int) $hits[0]['id'];
    }
    $u = dock_user_ref($v);
    return $u ? (int) $u['id'] : dock_fail($key . ': „' . $v . '“ gehört nicht zum Gericht und nicht zu einer Kanzlei.');
}

function dock_court_check(array $c): void
{
    if ($c['actor'] && in_array('court.own', user_permissions($c['actor']), true)) {
        dock_fail('Mit Anwaltszugang lassen sich keine Termine und Fristen anlegen.');
    }
}

function dock_do_hearing_save(array $in, array $c): array
{
    $h = int_in($in, 'id') !== '' ? dock_row('hearings', $in, $c, 'Termin') : null;
    if (!$h) {
        dock_faction($in, $c);
    }
    dock_court_check($c);
    if (faction_kind() === 'law') {
        dock_fail('Termine setzt das Gericht, nicht die Kanzlei.');
    }
    $row = dock_text($in, ['title' => 190, 'case_ref' => 64, 'room' => 64, 'participants' => 2000]);
    if (($k = dock_choice($in, 'kind', HEARING_KINDS)) !== null) {
        $row['kind'] = $k;
    }
    if ($t = dock_time($in, 'starts_at')) {
        $row['starts_at'] = $t;
    }
    foreach (['judge', 'prosecutor', 'lawyer'] as $k) {
        if (array_key_exists($k, $in)) {
            $row[$k . '_id'] = dock_court_person($in, $k);
        }
    }
    if (int_in($in, 'record_id') !== '' || int_in($in, 'citizen_id') !== '') {
        $row['patient_id'] = dock_person($in, false)['patient_id'];
    }
    $full = $row + ($h ?? ['title' => '', 'starts_at' => '', 'room' => '']);
    if ($full['title'] === '' || $full['starts_at'] === '') {
        dock_fail('title und starts_at angeben.');
    }
    $near = $full['room'] === '' ? [] : array_filter(all("SELECT id, title, starts_at FROM hearings WHERE room = ? AND status = 'planned' AND id <> ? AND " . fw(), [$full['room'], $h['id'] ?? 0]), fn($x) => abs(strtotime($x['starts_at']) - strtotime($full['starts_at'])) < 3600);
    if ($near) {
        dock_fail($full['room'] . ' ist zu dieser Zeit bereits belegt (' . reset($near)['title'] . ').');
    }
    if ($h) {
        update('hearings', (int) $h['id'], $row + ['updated_at' => now()] + ($h['starts_at'] !== $full['starts_at'] ? ['reminded' => 0] : []));
        $id = (int) $h['id'];
    } else {
        $id = insert('hearings', $row + ['kind' => HEARING_KINDS[0], 'status' => 'planned', 'created_by' => $c['uid'], 'created_at' => now(), 'updated_at' => now()]);
    }
    dock_log($c, $h ? 'hearing.update' : 'hearing.create', 'hearing', $id, $full['title'] . ' ' . $full['starts_at']);
    $h2 = one('SELECT * FROM hearings WHERE id = ?', [$id]);
    foreach (array_unique(array_filter([$h2['judge_id'], $h2['prosecutor_id'], $h2['lawyer_id']])) as $uid) {
        notify_user((int) $uid, 'court', ($h ? 'Termin geändert: ' : 'Neuer Termin: ') . $h2['title'] . ' (' . fmt_datetime($h2['starts_at']) . ($h2['room'] !== '' ? ', ' . $h2['room'] : '') . ')', url('court'));
    }
    return ['created' => !$h, 'hearing' => dock_hearing_info($h2)];
}

function dock_do_hearing_status(array $in, array $c): array
{
    $h = dock_row('hearings', $in, $c, 'Termin');
    dock_court_check($c);
    $to = dock_choice($in, 'status', HEARING_STATUS);
    $new = null;
    if ($to === 'postponed' && ($when = dock_time($in, 'new_date'))) {
        $copy = array_diff_key($h, array_flip(['id', 'status', 'result', 'reminded', 'created_at', 'updated_at']));
        $new = insert('hearings', ['starts_at' => $when, 'status' => 'planned', 'created_by' => $c['uid'], 'created_at' => now(), 'updated_at' => now()] + $copy);
    }
    update('hearings', (int) $h['id'], ['status' => $to, 'updated_at' => now()] + dock_text($in, ['result' => 4000]));
    dock_log($c, 'hearing.status', 'hearing', (int) $h['id'], $h['title'] . ' → ' . HEARING_STATUS[$to][1]);
    return ['hearing' => dock_hearing_info(['status' => $to] + $h)] + ($new ? ['new_id' => $new] : []);
}

function dock_do_deadline_create(array $in, array $c): array
{
    dock_faction($in, $c);
    dock_court_check($c);
    $row = ['title' => int_in($in, 'title'), 'kind' => dock_choice($in, 'kind', DEADLINE_KINDS) ?? 'Sonstige', 'due_date' => dock_date($in, 'due_date'), 'case_ref' => int_in($in, 'case_ref', 64), 'patient_id' => dock_person($in, false)['patient_id'],
        'assigned_to' => dock_court_person($in, 'assigned_to'), 'note' => int_in($in, 'note', 2000), 'created_by' => $c['uid'], 'created_at' => now()];
    $id = insert('deadlines', $row);
    dock_log($c, 'deadline.create', 'deadline', $id, $row['title'] . ' bis ' . $row['due_date']);
    if ($row['assigned_to']) {
        notify_user((int) $row['assigned_to'], 'court', 'Neue Frist: ' . $row['title'] . ' bis ' . fmt_date($row['due_date']), url('court', ['view' => 'deadlines']));
    }
    return ['id' => $id];
}

// ------------------------------------------------------------ Behördenanfragen

function dock_request_info(array $r): array
{
    $f = fn($id) => ($x = faction_by_id((int) $id)) ? integration_faction_info($x) : null;
    $hide = dock_private((int) $r['faction_id']) || dock_private((int) $r['to_faction_id']); // Befunde und Mandate bleiben im Portal
    return ['id' => (int) $r['id'], 'from' => $f($r['faction_id']), 'to' => $f($r['to_faction_id']), 'subject' => $r['subject'], 'urgent' => (bool) $r['urgent'], 'reference' => (string) $r['reference'], 'status' => $r['status'],
        'status_label' => REQUEST_STATUS[$r['status']] ?? $r['status'], 'created_at' => $r['created_at'], 'answered_at' => $r['answered_at']]
        + ($hide ? ['withheld' => true] : ['body' => (string) $r['body'], 'person' => (string) $r['person'], 'citizen_id' => (string) $r['citizen_id'], 'answer' => (string) $r['answer']]);
}

function dock_do_requests(array $in, array $c): array
{
    $ids = implode(',', dock_ids($in, $c));
    $dir = dock_choice($in, 'direction', ['in' => 'eingehend', 'out' => 'ausgehend']);
    $where = match ($dir) { 'in' => "to_faction_id IN ($ids)", 'out' => "faction_id IN ($ids)", default => "(to_faction_id IN ($ids) OR faction_id IN ($ids))" };
    $params = [];
    if (($s = dock_choice($in, 'status', REQUEST_STATUS)) !== null) {
        $where .= ' AND status = ?';
        $params[] = $s;
    }
    return ['requests' => array_map('dock_request_info', all("SELECT * FROM agency_requests WHERE $where ORDER BY id DESC LIMIT " . dock_limit($in), $params))];
}

function dock_do_request_answer(array $in, array $c): array
{
    $r = one('SELECT * FROM agency_requests WHERE id = ?', [(int) int_in($in, 'id')]) ?? dock_fail('Anfrage nicht gefunden.');
    dock_enter((int) $r['to_faction_id'], $c);
    $to = dock_choice($in, 'status', array_diff_key(REQUEST_STATUS, ['open' => 1])) ?? 'answered';
    $answer = int_in($in, 'answer', 10000);
    if ($to !== 'in_progress' && $answer === '') {
        dock_fail('answer angeben (Antwort bzw. Begründung).');
    }
    if (in_array($r['status'], ['answered', 'declined'], true)) {
        dock_fail('Die Anfrage ist bereits ' . REQUEST_STATUS[$r['status']] . '.');
    }
    if (!$c['actor'] && $answer !== '') {
        $answer .= "\n\n— " . dock_label($c);
    }
    update('agency_requests', (int) $r['id'], ['status' => $to] + ($to === 'in_progress' ? [] : ['answer' => $answer, 'answered_by' => $c['uid'], 'answered_at' => now()]));
    dock_log($c, 'request.' . ['in_progress' => 'progress', 'answered' => 'answer', 'declined' => 'decline'][$to], 'request', (int) $r['id'], (string) $r['subject']);
    if ($to !== 'in_progress') {
        integration_request_event('request.answered', (int) $r['id']);
        if ($r['created_by']) {
            set_faction_context((int) $r['faction_id']);
            notify_user((int) $r['created_by'], 'request', 'Anfrage ' . ($to === 'answered' ? 'beantwortet' : 'abgelehnt') . ': ' . $r['subject'], url('requests', ['id' => $r['id']]), mb_substr($answer, 0, 300));
        }
    }
    return ['id' => (int) $r['id'], 'status' => $to];
}

// ------------------------------------------------------------ Bürgerportal

function dock_appointment_info(array $a): array
{
    $c = dock_private((int) $a['faction_id']) ? null : one('SELECT * FROM citizens WHERE id = ?', [(int) $a['citizen_id']]);
    return ['id' => (int) $a['id'], 'status' => $a['status'], 'status_label' => PORTAL_STATUS[$a['status']][1] ?? $a['status'], 'scheduled_at' => $a['scheduled_at'], 'location' => (string) $a['location'], 'created_at' => $a['created_at'], 'faction_id' => (int) $a['faction_id']]
        + ($c ? ['kind' => $a['kind'], 'preferred' => (string) $a['preferred'], 'name' => (string) ($c['ic_name'] ?: $c['discord_name'])] : []);
}

function dock_do_appointments(array $in, array $c): array
{
    $where = dock_where(dock_ids($in, $c));
    $params = [];
    $s = int_in($in, 'status');
    if ($s === '') {
        $where .= " AND status IN ('requested', 'confirmed')";
    } elseif ($s !== 'all') {
        $where .= ' AND status = ?';
        $params[] = $s;
    }
    return ['appointments' => array_map('dock_appointment_info', all("SELECT * FROM appointments WHERE $where ORDER BY id DESC LIMIT " . dock_limit($in), $params))];
}

function dock_do_appointment_answer(array $in, array $c): array
{
    $a = dock_row('appointments', $in, $c, 'Terminanfrage');
    $to = dock_choice($in, 'status', ['confirmed' => 'bestätigt', 'declined' => 'abgelehnt', 'done' => 'erledigt']);
    $when = dock_time($in, 'scheduled_at');
    if ($to === 'confirmed' && !$when && !$a['scheduled_at']) {
        dock_fail('scheduled_at angeben (Datum und Uhrzeit des Termins).');
    }
    portal_answer_appointment($a, $to, $when, int_in($in, 'location'), int_in($in, 'note', 2000), $c['uid']);
    dock_log($c, 'portal.appointment', 'appointment', (int) $a['id'], $a['kind'] . ' → ' . $to);
    return ['appointment' => dock_appointment_info(one('SELECT * FROM appointments WHERE id = ?', [$a['id']]))];
}

function dock_application_info(array $a): array
{
    return ['id' => (int) $a['id'], 'name' => $a['ic_name'], 'age' => (int) $a['age'], 'phone' => (string) $a['phone'], 'department' => (string) $a['department'], 'availability' => (string) $a['availability'], 'status' => $a['status'], 'created_at' => $a['created_at'], 'faction_id' => (int) $a['faction_id']];
}

function dock_do_applications(array $in, array $c): array
{
    $where = dock_where(dock_ids($in, $c));
    $params = [];
    $s = int_in($in, 'status');
    if ($s === '') {
        $where .= " AND status IN ('new', 'invited')";
    } elseif ($s !== 'all') {
        $where .= ' AND status = ?';
        $params[] = $s;
    }
    return ['applications' => array_map('dock_application_info', all("SELECT * FROM applications WHERE $where ORDER BY id DESC LIMIT " . dock_limit($in), $params))];
}

function dock_do_application_answer(array $in, array $c): array
{
    $a = dock_row('applications', $in, $c, 'Bewerbung');
    $to = dock_choice($in, 'status', ['invited' => 'eingeladen', 'accepted' => 'angenommen', 'rejected' => 'abgelehnt']);
    portal_answer_application($a, $to, int_in($in, 'note', 2000), $c['uid']);
    dock_log($c, 'portal.application', 'application', (int) $a['id'], $a['ic_name'] . ' → ' . $to);
    return ['id' => (int) $a['id'], 'status' => $to];
}

// ------------------------------------------------------------ Geräte, Atemschutz, Tauglichkeit

function dock_equipment_info(array $e): array
{
    return ['id' => (int) $e['id'], 'name' => $e['name'], 'category' => (string) $e['category'], 'inventory_no' => (string) $e['inventory_no'], 'location' => (string) $e['location']] + dock_state(EQUIPMENT_STATUS, (string) $e['status'])
        + ['last_check' => (string) $e['last_check'], 'next_check' => (string) $e['next_check'], 'overdue' => $e['next_check'] !== '' && $e['next_check'] < date('Y-m-d'), 'interval_days' => (int) $e['interval_days'], 'faction_id' => (int) $e['faction_id']];
}

function dock_do_equipment(array $in, array $c): array
{
    $where = dock_where(dock_ids($in, $c)) . ' AND active = 1';
    $params = [];
    if (($s = dock_choice($in, 'status', EQUIPMENT_STATUS)) !== null) {
        $where .= ' AND status = ?';
        $params[] = $s;
    }
    if (int_flag($in, 'due')) {
        $where .= " AND status <> 'out' AND next_check <> '' AND next_check <= ?";
        $params[] = date('Y-m-d', time() + 30 * 86400);
    }
    dock_search($in, ['name', 'inventory_no', 'location'], $where, $params);
    return ['equipment' => array_map('dock_equipment_info', all("SELECT * FROM equipment WHERE $where ORDER BY name LIMIT " . dock_limit($in, 100, 500), $params))];
}

function dock_do_equipment_save(array $in, array $c): array
{
    if (int_in($in, 'id') !== '') {
        $e = dock_row('equipment', $in, $c, 'Gerät');
    } else {
        dock_faction($in, $c);
        $e = int_in($in, 'inventory_no') !== '' ? one("SELECT * FROM equipment WHERE inventory_no = ? AND active = 1 AND " . fw(), [int_in($in, 'inventory_no', 64)]) : null;
    }
    $row = dock_text($in, ['name' => 190, 'inventory_no' => 64, 'location' => 190, 'notes' => 2000]);
    if (($row['name'] ?? ($e['name'] ?? '')) === '') {
        dock_fail('name angeben.');
    }
    foreach (['category' => EQUIPMENT_CATEGORIES, 'status' => EQUIPMENT_STATUS] as $k => $opts) {
        if (($x = dock_choice($in, $k, $opts)) !== null) {
            $row[$k] = $x;
        }
    }
    if (($d = dock_int($in, 'interval_days', 1, 3650)) !== null) {
        $row['interval_days'] = $d;
    }
    if (($d = dock_date($in, 'next_check')) !== null) {
        $row += ['next_check' => $d, 'reminded' => 0];
    }
    if ($e) {
        update('equipment', (int) $e['id'], $row + ['updated_at' => now()]);
        $id = (int) $e['id'];
    } else {
        $id = insert('equipment', $row + ['category' => 'Sonstiges', 'active' => 1, 'created_by' => $c['uid'], 'created_at' => now(), 'updated_at' => now()]);
    }
    dock_log($c, $e ? 'equipment.update' : 'equipment.create', 'equipment', $id, $row['name'] ?? $e['name']);
    return ['created' => !$e, 'equipment' => dock_equipment_info(one('SELECT * FROM equipment WHERE id = ?', [$id]))];
}

function dock_do_equipment_check(array $in, array $c): array
{
    $e = dock_row('equipment', $in, $c, 'Gerät', ['inventory_no' => 'inventory_no']);
    $result = dock_choice($in, 'result', ['ok' => 'ohne Mängel', 'defect' => 'Mangel']);
    equipment_check($e, $result, int_in($in, 'note'), dock_date($in, 'date') ?: date('Y-m-d'), $c['uid']);
    dock_log($c, 'equipment.check', 'equipment', (int) $e['id'], $e['name'] . ': ' . ($result === 'ok' ? 'ohne Mängel' : 'Mangel') . ' ' . int_in($in, 'note'));
    return ['equipment' => dock_equipment_info(one('SELECT * FROM equipment WHERE id = ?', [$e['id']]))];
}

function dock_do_breathing(array $in, array $c): array
{
    $u = dock_user($in, $c);
    dock_enter((int) $u['faction_id'], $c);
    $st = breathing_state(one('SELECT * FROM breathing_status WHERE user_id = ?', [$u['id']]));
    return ['user_id' => (int) $u['id'], 'name' => user_display($u), 'ready' => $st['ok'], 'missing' => $st['issues']];
}

function dock_do_breathing_log(array $in, array $c): array
{
    $u = dock_user($in, $c);
    dock_enter((int) $u['faction_id'], $c);
    $kind = dock_choice($in, 'kind', BREATHING_KINDS) ?? 'Einsatz';
    $date = dock_date($in, 'date') ?: date('Y-m-d');
    if (!scalar('SELECT user_id FROM breathing_status WHERE user_id = ?', [$u['id']])) {
        insert('breathing_status', ['user_id' => (int) $u['id'], 'faction_id' => fid(), 'updated_at' => now()]);
    }
    $id = insert('breathing_log', ['user_id' => (int) $u['id'], 'faction_id' => fid(), 'log_date' => $date, 'kind' => $kind, 'minutes' => dock_int($in, 'minutes', 0, 600, 0), 'note' => int_in($in, 'note'), 'recorded_by' => $c['uid'], 'created_at' => now()]);
    $col = str_starts_with($kind, 'Belastungsübung') ? 'last_exercise' : ($kind === 'Unterweisung' ? 'last_instruction' : '');
    if ($col !== '') {
        q("UPDATE breathing_status SET $col = ?, updated_at = ? WHERE user_id = ? AND ($col IS NULL OR $col < ?)", [$date, now(), $u['id'], $date]);
    }
    dock_log($c, 'breathing.log', 'user', (int) $u['id'], $kind . ' ' . $date);
    return ['id' => $id] + dock_do_breathing(['user_id' => $u['id']], $c);
}

/** Nur eintragen: Untersuchungsergebnisse gibt die Schnittstelle nicht heraus. */
function dock_do_fitness_add(array $in, array $c): array
{
    $u = dock_user($in, $c);
    dock_enter((int) $u['faction_id'], $c);
    $kind = dock_choice($in, 'kind', array_map(fn($k) => $k[0], FITNESS_KINDS));
    $result = dock_choice($in, 'result', FITNESS_RESULTS) ?? 'geeignet';
    $on = dock_date($in, 'examined_on') ?: date('Y-m-d');
    $until = in_array($result, ['geeignet', 'bedingt'], true) ? (dock_date($in, 'valid_until') ?: fitness_default_until($kind, $on)) : '';
    $id = fitness_record($u, ['kind' => $kind, 'result' => $result, 'restrictions' => int_in($in, 'restrictions', 2000), 'examined_on' => $on, 'valid_until' => $until, 'examiner' => int_in($in, 'examiner') ?: dock_label($c), 'recorded_by' => $c['uid']]);
    dock_log($c, 'fitness.record', 'user', (int) $u['id'], FITNESS_KINDS[$kind][1] . ': ' . FITNESS_RESULTS[$result][1]);
    return ['id' => $id, 'valid_until' => $until];
}

// ------------------------------------------------------------ Medikamentenbestand

function dock_stock_info(array $m): array
{
    return ['id' => (int) $m['id'], 'name' => $m['name'], 'stock' => (int) $m['stock'], 'unit' => $m['unit'], 'min_stock' => (int) $m['min_stock'], 'low' => (int) $m['min_stock'] > 0 && (int) $m['stock'] <= (int) $m['min_stock'], 'btm' => (bool) $m['is_btm'],
        'item' => (string) $m['item_name'], 'item_count' => (int) $m['item_count'], 'faction_id' => (int) $m['faction_id']];
}

function dock_do_stock(array $in, array $c): array
{
    $where = dock_where(dock_ids($in, $c)) . ' AND active = 1';
    $params = [];
    if (int_flag($in, 'low')) {
        $where .= ' AND min_stock > 0 AND stock <= min_stock';
    }
    dock_search($in, ['name', 'keywords', 'item_name'], $where, $params);
    return ['articles' => array_map('dock_stock_info', all("SELECT * FROM medications WHERE $where ORDER BY name LIMIT " . dock_limit($in, 200, 500), $params))];
}

function dock_do_stock_article(array $in, array $c): array
{
    if (int_in($in, 'id') !== '') {
        $m = dock_row('medications', $in, $c, 'Artikel');
    } else {
        dock_faction($in, $c);
        $m = one('SELECT * FROM medications WHERE LOWER(name) = LOWER(?) AND ' . fw(), [int_in($in, 'name')]);
    }
    $row = dock_text($in, ['name' => 190, 'keywords' => 190, 'unit' => 32]);
    if (($row['name'] ?? ($m['name'] ?? '')) === '') {
        dock_fail('name angeben.');
    }
    if (array_key_exists('item', $in)) {
        $row['item_name'] = preg_replace('/[^a-z0-9_]/i', '', int_in($in, 'item', 64));
    }
    foreach (['min_stock' => [0, 100000], 'item_count' => [1, 50]] as $k => [$lo, $hi]) {
        if (($x = dock_int($in, $k, $lo, $hi)) !== null) {
            $row[$k] = $x;
        }
    }
    foreach (['btm' => 'is_btm', 'active' => 'active'] as $k => $col) {
        if (array_key_exists($k, $in)) {
            $row[$col] = int_flag($in, $k) ? 1 : 0;
        }
    }
    if (isset($row['is_btm']) && $row['is_btm'] !== (int) ($m['is_btm'] ?? 0) && !dock_allowed($c, 'btm.manage')) {
        dock_fail('Die BtM-Einstufung darf nur ändern, wer das BtM-Buch führt.');
    }
    if ($m) {
        update('medications', (int) $m['id'], $row + ['updated_at' => now()]);
        $id = (int) $m['id'];
    } else {
        $id = insert('medications', $row + ['created_at' => now(), 'updated_at' => now()]);
    }
    dock_log($c, 'stock.article', 'medication', $id, ($row['name'] ?? $m['name']) . ($m ? ' geändert' : ' angelegt'));
    return ['created' => !$m, 'article' => dock_stock_info(one('SELECT * FROM medications WHERE id = ?', [$id]))];
}

function dock_do_stock_move(array $in, array $c): array
{
    $m = dock_row('medications', $in, $c, 'Artikel', ['name' => 'name', 'item' => 'item_name']);
    $kind = dock_choice($in, 'kind', array_intersect_key(MED_MOVE_KINDS, array_flip(['in', 'out', 'loss', 'correct'])));
    $qty = dock_int($in, 'quantity', $kind === 'correct' ? 0 : 1, 100000);
    if (!dock_allowed($c, in_array($kind, ['in', 'correct'], true) ? 'stock.manage' : 'stock.dispense') || ($m['is_btm'] && in_array($kind, ['in', 'correct'], true) && !dock_allowed($c, 'btm.manage'))) {
        dock_fail('Für diese Buchung fehlt ' . user_display($c['actor']) . ' die Berechtigung.');
    }
    $p = int_in($in, 'record_id') !== '' || int_in($in, 'citizen_id') !== '' ? dock_person($in, false) : null;
    if ($p && !$p['patient_id']) {
        dock_fail('Keine Akte zu dieser Person.');
    }
    $w = dock_user_field($in, 'witness');
    $note = int_in($in, 'note');
    match (true) {
        $m['is_btm'] && $kind === 'out' && !$p => dock_fail('Betäubungsmittel: Bei der Entnahme citizen_id oder record_id angeben.'),
        $m['is_btm'] && $kind === 'loss' && (!$w || (int) $w['id'] === $c['uid']) => dock_fail('Betäubungsmittel: Verwurf nur mit witness (zweite Person als Zeuge).'),
        in_array($kind, ['loss', 'correct'], true) && $note === '' => dock_fail('note angeben (Grund).'),
        default => null,
    };
    $delta = match ($kind) { 'in' => $qty, 'correct' => $qty - (int) $m['stock'], default => -$qty };
    if ($delta === 0) {
        dock_fail('Der Bestand stimmt bereits.');
    }
    medication_move((int) $m['id'], $delta, $kind, ['patient_id' => $p['patient_id'] ?? null, 'witness_id' => $w['id'] ?? null, 'party' => int_in($in, 'party') ?: ($c['actor'] ? '' : dock_label($c)), 'note' => $note, 'user_id' => $c['uid'], 'source' => 'api'])
        ?? dock_fail('Nicht genug vorrätig (Bestand: ' . $m['stock'] . ' ' . $m['unit'] . ').');
    dock_log($c, 'stock.' . $kind, 'medication', (int) $m['id'], MED_MOVE_KINDS[$kind] . ': ' . ($delta > 0 ? '+' : '') . $delta . ' ' . $m['unit'] . ' ' . $m['name']);
    if ($p && $kind === 'out') {
        sky_entry(one('SELECT * FROM patients WHERE id = ?', [$p['patient_id']]), 'Medikation', 'Medikament verabreicht/ausgegeben', $qty . ' ' . $m['unit'] . ' ' . $m['name'] . ($note !== '' ? "\n" . $note : ''), $c['uid']);
    }
    return ['article' => dock_stock_info(one('SELECT * FROM medications WHERE id = ?', [$m['id']]))];
}

// ------------------------------------------------------------ Objektpläne

function dock_object_info(array $o): array
{
    return ['id' => (int) $o['id'], 'name' => $o['name'], 'address' => (string) $o['address'], 'kind' => (string) $o['kind'], 'risk' => (int) $o['risk'], 'risk_label' => OBJECT_RISK[(int) $o['risk']] ?? '', 'hazards' => (string) $o['hazards'], 'access' => (string) $o['access'],
        'contact' => (string) $o['contact'], 'next_inspection' => (string) $o['next_inspection'], 'x' => $o['x'] !== null ? (float) $o['x'] : null, 'y' => $o['y'] !== null ? (float) $o['y'] : null, 'z' => $o['z'] !== null ? (float) $o['z'] : null, 'faction_id' => (int) $o['faction_id']];
}

function dock_do_objects(array $in, array $c): array
{
    $where = dock_where(dock_ids($in, $c));
    $params = [];
    dock_search($in, ['name', 'address', 'hazards'], $where, $params);
    return ['objects' => array_map('dock_object_info', all("SELECT * FROM objects WHERE $where ORDER BY name LIMIT " . dock_limit($in, 100, 500), $params))];
}

function dock_do_object_save(array $in, array $c): array
{
    if (int_in($in, 'id') !== '') {
        $o = dock_row('objects', $in, $c, 'Objekt');
    } else {
        dock_faction($in, $c);
        $o = one('SELECT * FROM objects WHERE LOWER(name) = LOWER(?) AND ' . fw() . ' ORDER BY id LIMIT 1', [int_in($in, 'name')]);
    }
    $row = dock_text($in, ['name' => 190, 'address' => 190, 'contact' => 190, 'keybox' => 190, 'hazards' => 4000, 'access' => 4000, 'notes' => 4000]);
    if (($row['name'] ?? ($o['name'] ?? '')) === '') {
        dock_fail('name angeben.');
    }
    if (($k = dock_choice($in, 'kind', OBJECT_KINDS)) !== null) {
        $row['kind'] = $k;
    }
    if (($r = dock_int($in, 'risk', 0, 3)) !== null) {
        $row['risk'] = $r;
    }
    foreach (['last_inspection', 'next_inspection'] as $k) {
        if (($d = dock_date($in, $k)) !== null) {
            $row[$k] = $d;
        }
    }
    if (is_numeric($in['x'] ?? null) && is_numeric($in['y'] ?? null)) {
        $row += ['x' => round((float) $in['x'], 2), 'y' => round((float) $in['y'], 2), 'z' => is_numeric($in['z'] ?? null) ? round((float) $in['z'], 2) : null];
    }
    if ($o) {
        update('objects', (int) $o['id'], $row + ['updated_at' => now()]);
        $id = (int) $o['id'];
    } else {
        $id = insert('objects', $row + ['kind' => 'Sonstiges', 'created_by' => $c['uid'], 'created_at' => now(), 'updated_at' => now()]);
    }
    dock_log($c, $o ? 'object.update' : 'object.create', 'object', $id, $row['name'] ?? $o['name']);
    return ['created' => !$o, 'object' => dock_object_info(one('SELECT * FROM objects WHERE id = ?', [$id]))];
}

// ------------------------------------------------------------ Einsätze

function dock_incident_info(array $i): array
{
    return ['id' => (int) $i['id'], 'ref' => $i['ext_id'], 'source' => $i['source'], 'number' => (string) $i['number'], 'keyword' => (string) $i['keyword'], 'category' => (string) $i['category'], 'priority' => (int) $i['priority']] + dock_state(DISPATCH_PHASES, (string) $i['phase'], 'phase')
        + ['started_at' => $i['started_at'], 'closed_at' => $i['closed_at'], 'report_id' => $i['document_id'] ? (int) $i['document_id'] : null, 'faction_id' => (int) $i['faction_id']]
        + (dock_private((int) $i['faction_id']) ? [] : ['title' => (string) $i['title'], 'address' => (string) $i['address'], 'caller' => (string) $i['caller'], 'description' => (string) $i['description']]);
}

function dock_do_incidents(array $in, array $c): array
{
    $where = dock_where(dock_ids($in, $c)) . (int_flag($in, 'closed') ? " AND phase IN ('closed', 'cancelled')" : " AND phase NOT IN ('closed', 'cancelled')");
    return ['incidents' => array_map('dock_incident_info', all("SELECT * FROM dispatch_incidents WHERE $where ORDER BY id DESC LIMIT " . dock_limit($in)))];
}

function dock_do_incident_save(array $in, array $c): array
{
    $f = dock_faction($in, $c);
    $ref = int_in($in, 'ref', 64);
    $old = one("SELECT * FROM dispatch_incidents WHERE source = 'api' AND ext_id = ? AND faction_id = ?", [$ref, $f['id']]);
    $pay = $old ? (json_decode((string) $old['payload'], true) ?: []) : [];
    $keep = fn(string $k, string $col = '', int $max = 190) => array_key_exists($k, $in) ? int_in($in, $k, $max) : (string) ($old[$col ?: $k] ?? '');
    $phase = dock_choice($in, 'phase', DISPATCH_PHASES) ?? ($old['phase'] ?? (string) array_key_first(DISPATCH_PHASES));
    if (is_array($in['units'] ?? null)) {
        $pay['assignments'] = array_map(fn($u) => ['label' => is_scalar($u) ? mb_substr((string) $u, 0, 64) : ''], array_values($in['units']));
    }
    if (int_in($in, 'log') !== '') {
        $pay['timeline'][] = ['at' => now(), 'text' => int_in($in, 'log', 500)];
    }
    $time = fn(string $k, string $col) => dock_time($in, $k) ?? ($old[$col] ?? null);
    dispatch_upsert(['id' => $ref, 'org' => dispatch_org((int) $f['id']) ?: 'api', 'number' => $keep('number') ?: $ref, 'category' => $keep('category'), 'keyword' => $keep('keyword'), 'title' => $keep('title'), 'address' => $keep('address'), 'caller' => $keep('caller'),
        'description' => $keep('description', '', 5000), 'priority' => (int) $keep('priority'), 'patients' => (int) ($old['patients'] ?? 0), 'phase' => $phase, 'closure' => $keep('closure'), 'createdAt' => $time('started_at', 'started_at') ?? now(),
        'firstAlarmAt' => $time('alarm_at', 'alarm_at'), 'firstOnSceneAt' => $time('onscene_at', 'onscene_at'), 'closedAt' => $phase === 'closed' ? ($old['closed_at'] ?? now()) : null] + $pay, 'api', (int) $f['id']);
    $i = one("SELECT * FROM dispatch_incidents WHERE source = 'api' AND ext_id = ? AND faction_id = ?", [$ref, $f['id']]);
    set_faction_context((int) $f['id']);
    dock_log($c, 'dispatch.api', 'dispatch', (int) $i['id'], $i['number'] . ' ' . $i['title']);
    return ['created' => !$old, 'incident' => dock_incident_info($i)];
}

function dock_do_joint_create(array $in, array $c): array
{
    $f = dock_faction($in, $c);
    $row = ['number' => authority_number('joint_reports', 'GE'), 'title' => int_in($in, 'title'), 'location' => int_in($in, 'location'), 'occurred_at' => dock_time($in, 'occurred_at') ?? now(), 'summary' => int_in($in, 'summary', 4000), 'status' => 'open', 'created_by' => $c['uid'], 'created_at' => now()];
    $partners = [];
    foreach ((array) ($in['factions'] ?? []) as $v) {
        foreach (factions() as $x) {
            if (is_scalar($v) && (int) $x['id'] !== (int) $f['id'] && in_array(mb_strtolower((string) $v), [(string) $x['id'], mb_strtolower((string) $x['code']), mb_strtolower((string) $x['short'])], true) && module_enabled('joint', (int) $x['id'])) {
                $partners[(int) $x['id']] = $x['short'] ?: $x['name'];
                continue 2;
            }
        }
        dock_fail('factions: „' . (is_scalar($v) ? $v : '?') . '“ gibt es nicht oder schreibt keine gemeinsamen Berichte.');
    }
    $id = insert('joint_reports', $row);
    dock_log($c, 'joint.create', 'joint', $id, $row['number'] . ' ' . $row['title']);
    foreach (array_keys($partners) as $to) {
        insert('joint_participants', ['report_id' => $id, 'faction_id' => $to, 'added_at' => now()]);
        set_faction_context($to);
        notify_users_with('joint.write', 'joint', 'Gemeinsamer Einsatzbericht: ' . $row['title'] . ' – bitte eigenen Teil ergänzen', url('joint_report', ['id' => $id]));
    }
    return ['id' => $id, 'number' => $row['number'], 'factions' => array_values($partners)];
}
