<?php
declare(strict_types=1);
defined('SAMS_ROOT') || exit;

/**
 * Spezialrettung (TAS): Flugbuch mit Luftfahrzeugen, Flugzeiten je Pilot/in, Wartung nach Betriebsstunden.
 * Ein Flugbericht mit bekannter Kennung und Flugzeit trägt den Flug automatisch ein.
 */

const AIRCRAFT_STATUS = ['ok' => ['green', 'einsatzbereit'], 'maintenance' => ['orange', 'in Wartung'], 'defect' => ['red', 'außer Dienst']];
const AIRCRAFT_KINDS = ['Hubschrauber', 'Flugzeug', 'Drohne'];
const FLIGHT_STATUS = ['planned' => ['blue', 'angemeldet'], 'active' => ['orange', 'in der Luft'], 'landed' => ['green', 'gelandet'], 'cancelled' => ['grey', 'abgesagt']];

function minutes_hm(int $min): string
{
    return sprintf('%d:%02d h', intdiv($min, 60), $min % 60);
}

function aircraft_by_text(string $text): ?array
{
    $text = trim($text);
    return $text === '' ? null : one('SELECT * FROM aircraft WHERE active = 1 AND (LOWER(callsign) = LOWER(?) OR LOWER(registration) = LOWER(?)) AND ' . fw() . ' LIMIT 1', [$text, $text]);
}

/** Flug eintragen und Betriebszeit des Luftfahrzeugs erhöhen; Hinweis, wenn die Wartung fällig wird. */
function flight_log(array $ac, array $f): int
{
    $id = insert('flights', $f + ['aircraft_id' => (int) $ac['id'], 'created_at' => now()]);
    $total = (int) $ac['minutes_total'] + (int) $f['minutes'];
    update('aircraft', (int) $ac['id'], ['minutes_total' => $total, 'updated_at' => now()]);
    if ((int) $ac['maintenance_at'] > 0 && $total >= (int) $ac['maintenance_at'] && (int) $ac['minutes_total'] < (int) $ac['maintenance_at']) {
        notify_users_with('flightlog.manage', 'flightlog', 'Wartung fällig: ' . $ac['callsign'] . ' (' . minutes_hm($total) . ' Betriebszeit)', url('flightlog'));
    }
    return $id;
}

// ------------------------------------------------------------ Angemeldete Flüge (Flugplan → in der Luft → gelandet)

/** Offene Anmeldung zu einem Luftfahrzeug der Flotte oder einer Kennung (auch private Luftfahrzeuge). */
function flight_plan_open(?array $ac, string $registration): ?array
{
    return one("SELECT * FROM flight_plans WHERE status IN ('planned', 'active') AND " . ($ac ? 'aircraft_id = ' . (int) $ac['id'] : "registration <> '' AND LOWER(registration) = LOWER(?)") . ' AND ' . fw() . " ORDER BY status = 'active' DESC, id LIMIT 1",
        $ac ? [] : [$registration]);
}

/** Warum ein Luftfahrzeug nicht starten darf, oder ''. */
function aircraft_problem(array $ac): string
{
    return match (true) {
        !$ac['active'] => $ac['callsign'] . ' ist außer Betrieb genommen.',
        $ac['status'] !== 'ok' => $ac['callsign'] . ' ist nicht einsatzbereit (' . (AIRCRAFT_STATUS[$ac['status']][1] ?? $ac['status']) . ').',
        default => '',
    };
}

/** Flug anmelden. $ac = Luftfahrzeug der Flotte oder null (privat, dann steht die Kennung in $row). */
function flight_plan_create(?array $ac, array $row, ?int $userId): int
{
    if ($ac) {
        $row = ['aircraft_id' => (int) $ac['id'], 'callsign' => (string) $ac['callsign'], 'registration' => (string) $ac['registration']] + $row;
    }
    return insert('flight_plans', $row + ['status' => 'planned', 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
}

function flight_plan_start(array $plan): void
{
    update('flight_plans', (int) $plan['id'], ['status' => 'active', 'started_at' => now(), 'updated_at' => now()]);
}

/** Landung: Flugzeit aus Start und Landung (oder angegeben); Luftfahrzeuge der Flotte bekommen den Flug ins Flugbuch. Gibt die Flugzeit zurück. */
function flight_plan_land(array $plan, array $in, ?int $userId): int
{
    $start = $plan['started_at'] ?: $plan['departure_at'] ?: now();
    $minutes = (int) ($in['minutes'] ?? 0) ?: (int) max(1, ceil((time() - strtotime((string) $start)) / 60));
    $minutes = min(1440, $minutes);
    $row = ['status' => 'landed', 'started_at' => $plan['started_at'] ?: date('Y-m-d H:i:s', time() - $minutes * 60), 'ended_at' => now(), 'minutes' => $minutes, 'winch_ops' => max(0, (int) ($in['winch_ops'] ?? 0)),
        'landings' => max(0, (int) ($in['landings'] ?? 1)), 'end_place' => ($in['end_place'] ?? '') !== '' ? $in['end_place'] : (string) $plan['end_place'], 'updated_at' => now()]
        + (($in['note'] ?? '') !== '' ? ['note' => $in['note']] : []);
    if ($plan['aircraft_id'] && ($ac = one('SELECT * FROM aircraft WHERE id = ?', [(int) $plan['aircraft_id']]))) {
        $row['flight_id'] = flight_log($ac, ['flown_on' => substr((string) $row['started_at'], 0, 10), 'pilot_id' => $plan['pilot_id'] ? (int) $plan['pilot_id'] : null,
            'crew' => mb_substr(trim(($plan['pilot_id'] || $plan['pilot_name'] === '' ? '' : 'Pilot/in: ' . $plan['pilot_name'] . ($plan['crew'] !== '' ? ', ' : '')) . $plan['crew']), 0, 190), 'mission' => (string) $plan['mission'],
            'start_place' => (string) $plan['start_place'], 'end_place' => $row['end_place'], 'minutes' => $minutes, 'winch_ops' => $row['winch_ops'], 'landings' => $row['landings'], 'recorded_by' => $userId]);
    }
    update('flight_plans', (int) $plan['id'], $row);
    return $minutes;
}

function flight_plan_cancel(array $plan, string $note): void
{
    update('flight_plans', (int) $plan['id'], ['status' => 'cancelled', 'ended_at' => now(), 'note' => mb_substr($note, 0, 190), 'updated_at' => now()]);
}

/** Nach dem Ausstellen eines Flugberichts: Flug ins Flugbuch (Pilot/in = ausstellende Person). */
function rescue_document_issued(int $docId, string $type, array $data, int $issuerId): void
{
    if ($type !== 'tas_flug' || !module_enabled('flightlog') || !($ac = aircraft_by_text((string) ($data['kennung'] ?? ''))) || (int) ($data['flugzeit'] ?? 0) <= 0) {
        return;
    }
    flight_log($ac, ['flown_on' => (string) ($data['datum'] ?? date('Y-m-d')), 'pilot_id' => $issuerId, 'crew' => mb_substr((string) ($data['crew'] ?? ''), 0, 190),
        'mission' => mb_substr((string) ($data['auftrag'] ?? ''), 0, 190), 'start_place' => mb_substr((string) ($data['start_ort'] ?? ''), 0, 190),
        'end_place' => mb_substr((string) ($data['lande_ort'] ?? ''), 0, 190), 'minutes' => min(1440, (int) $data['flugzeit']), 'winch_ops' => (int) ($data['winden'] ?? 0),
        'landings' => (int) ($data['landungen'] ?? 0), 'document_id' => $docId, 'recorded_by' => $issuerId]);
}

function flightlog_due_count(): int
{
    try {
        return module_enabled('flightlog') ? (int) scalar('SELECT COUNT(*) FROM aircraft WHERE active = 1 AND maintenance_at > 0 AND minutes_total >= maintenance_at AND ' . fw()) : 0;
    } catch (PDOException $e) {
        return 0;
    }
}
