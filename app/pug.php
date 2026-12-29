<?php
declare(strict_types=1);
defined('SAMS_ROOT') || exit;

/**
 * Pug Development (pug-mdt, pug-prison, pug-doj, pug-ambulancejob) – optional, Vorgabe aus, Brücke in document_tablet/server/pug.lua.
 * Genutzt werden nur die Schnittstellen aus der öffentlichen Doku (Police Job → Exports & Integrations):
 * - Server-Ereignisse Pug:Prison:Server:Jailed/Released/Escaped → Haftbuch, Akte und (bei Ausbruch) Fahndung
 * - pug-mdt AddDispatchCall (Fälscher-Alarm), GetUnitStatus (Dienst), IsOnProbation/GetLicensePoints; pug-doj HasActiveWarrant; pug-prison IsInJail
 * Hier liegt nur, was im Websystem gespeichert wird. Eine Pug-Haft zählt in Monaten; ein Monat ist eine Haft-Einheit im Haftbuch.
 */

const PUG_PRISON_CELL = 'Gefängnis';
const PUG_ESCAPE_REASON = 'Ausbruch aus dem Gefängnis';

/** Behörde, die Haft und Ausbruch führt: eingestellt oder die erste Polizei. */
function pug_faction(): ?array
{
    $police = array_values(array_filter(factions(), fn($f) => ($f['kind'] ?? '') === 'police'));
    foreach ($police as $f) {
        if ((string) $f['id'] === game_setting('ingame_pug_faction', '')) {
            return $f;
        }
    }
    return $police[0] ?? null;
}

/** Haftantritt, Entlassung oder Ausbruch aus pug-prison eintragen. $fields: Spielerdaten (game_player_fields). */
function pug_prison(string $event, array $fields, array $in): array
{
    $f = pug_faction();
    if (!$f || $fields['citizen_id'] === '' || !in_array($event, ['jailed', 'released', 'escaped'], true)) {
        return ['ok' => false, 'error' => $f ? 'event und citizen_id angeben' : 'Keine Polizeibehörde angelegt.'];
    }
    $fid = (int) $f['id'];
    set_faction_context($fid);
    $cid = $fields['citizen_id'];
    $months = is_numeric($in['months'] ?? null) ? max(0, min(9999, (int) $in['months'])) : 0;
    $charges = implode(', ', array_slice(array_map(fn($c) => mb_substr(trim((string) $c), 0, 120), array_filter((array) ($in['charges'] ?? []), 'is_scalar')), 0, 20));
    $note = is_scalar($in['reason'] ?? null) ? mb_substr(trim((string) $in['reason']), 0, 150) : '';
    $custody = module_enabled('custody', $fid);
    $open = $custody ? one("SELECT * FROM custody WHERE status = 'in' AND citizen_id = ? AND faction_id = ? ORDER BY id DESC LIMIT 1", [$cid, $fid]) : null;
    $record = module_enabled('records', $fid) ? sky_record($fid, $fields, true, null) : null;
    $name = trim($fields['first_name'] . ' ' . $fields['last_name']) ?: ($open['name'] ?? ($record ? patient_name($record) : $cid));
    $again = false;

    if ($event === 'jailed') {
        $again = $open && $open['cell'] === PUG_PRISON_CELL; // erneute Meldung, z. B. nach Wiederverbinden
        if ($open) {
            update('custody', (int) $open['id'], ['cell' => PUG_PRISON_CELL, 'jail_units' => $months ?: (int) $open['jail_units']]);
        } elseif ($custody) {
            insert('custody', ['patient_id' => $record['id'] ?? null, 'citizen_id' => $cid, 'name' => $name, 'arrested_at' => now(), 'arrested_by' => null, 'reason' => $charges ?: ($note ?: 'Haftantritt im Spiel'),
                'jail_units' => $months, 'cell' => PUG_PRISON_CELL, 'belongings' => '', 'fit_check' => '', 'lawyer' => 0, 'phone_call' => 0, 'status' => 'in', 'created_at' => now()]);
        }
        foreach (all("SELECT * FROM wanted WHERE status = 'open' AND citizen_id = ? AND faction_id = ? AND reason LIKE ?", [$cid, $fid, PUG_ESCAPE_REASON . '%']) as $w) {
            update('wanted', (int) $w['id'], ['status' => 'closed', 'closed_at' => now(), 'closed_by' => null, 'close_note' => 'Wieder in Haft']);
            integration_wanted_event('wanted.closed', (int) $w['id']);
        }
        $title = 'Haftantritt' . ($months ? ': ' . $months . ' Monat(e)' : '');
        $text = $charges !== '' ? 'Vorwürfe: ' . $charges : ($note ?: 'Haft im Spiel angetreten.');
    } else {
        $title = $event === 'escaped' ? PUG_ESCAPE_REASON : 'Haftentlassung';
        $text = $event === 'escaped' ? 'Die Person ist aus dem Gefängnis ausgebrochen.' : ($note !== '' ? 'Grund: ' . $note : 'Aus der Haft entlassen.');
        if ($open) {
            update('custody', (int) $open['id'], ['status' => 'released', 'released_at' => now(), 'released_by' => null, 'release_note' => $event === 'escaped' ? 'ausgebrochen' : ($note ?: 'entlassen')]);
        }
        if ($event === 'escaped' && game_global()['pug']['wanted'] && module_enabled('wanted', $fid)
            && !scalar("SELECT COUNT(*) FROM wanted WHERE status = 'open' AND citizen_id = ? AND faction_id = ? AND reason LIKE ?", [$cid, $fid, PUG_ESCAPE_REASON . '%'])) {
            integration_call('wanted_create', ['faction' => (string) $fid, 'kind' => 'person', 'citizen_id' => $cid, 'name' => $name, 'reason' => PUG_ESCAPE_REASON, 'danger' => 2], null);
            set_faction_context($fid);
        }
    }
    if ($record && !$record['archived_at'] && !$again) {
        sky_entry($record, $event === 'jailed' ? 'Festnahme' : 'Vorgang / Notiz', $title, $text . "\nAutomatisch aus dem Spiel erfasst (Pug Prison), " . fmt_datetime(now()) . '.', null);
    }
    audit_as(null, 'custody.' . $event, 'custody', $open ? (int) $open['id'] : null, $name . ': ' . $title . ' (Pug Prison)');
    return ['ok' => true, 'faction' => (string) ($f['short'] ?: $f['name']), 'title' => $title, 'recorded' => (bool) $record, 'repeated' => $again];
}
