<?php
defined('SAMS_ROOT') || exit;
/** Flugbuch: Luftfahrzeuge mit Betriebszeit und Wartung, Flüge, Flugzeiten je Pilot/in. */
$me = current_user();
$manage = can('flightlog.manage');
$staff = all('SELECT id, name FROM users WHERE active = 1 AND ' . fw() . ' ORDER BY name');
$staffIds = array_map('intval', array_column($staff, 'id'));

if (is_post()) {
    csrf_check();
    $action = (string) post('action');
    if (str_starts_with($action, 'plan_')) { // Flüge anmelden, starten, landen und absagen darf, wer das Flugbuch sieht
        $plan = (int) post('id') ? one("SELECT * FROM flight_plans WHERE id = ? AND status IN ('planned', 'active') AND " . fw(), [(int) post('id')]) : null;
        $text = fn(string $k, int $max = 190) => mb_substr(trim((string) post($k)), 0, $max);
        $name = $plan ? ($plan['callsign'] ?: $plan['registration']) : '';
        if ($action === 'plan_create') {
            $ac = (int) post('aircraft_id') ? fone('aircraft', (int) post('aircraft_id')) : aircraft_by_text($text('registration', 32));
            $pilot = in_array((int) post('pilot_id'), $staffIds, true) ? one('SELECT * FROM users WHERE id = ?', [(int) post('pilot_id')]) : null;
            $dep = post('departure_at') && ($t = strtotime((string) post('departure_at'))) ? date('Y-m-d H:i:s', $t) : null;
            $problem = match (true) {
                !$ac && $text('registration', 32) === '' => 'Bitte ein Luftfahrzeug wählen oder eine Kennung angeben.',
                !$pilot && $text('pilot_name') === '' => 'Bitte Pilot/in angeben.',
                (bool) $ac && aircraft_problem($ac) !== '' => aircraft_problem($ac),
                (bool) flight_plan_open($ac, $text('registration', 32)) => 'Für dieses Luftfahrzeug ist schon ein Flug offen.',
                default => '',
            };
            if ($problem !== '') {
                flash('error', $problem);
            } else {
                $id = flight_plan_create($ac, ['registration' => $text('registration', 32), 'pilot_id' => $pilot['id'] ?? null, 'pilot_name' => $pilot ? (string) $pilot['name'] : $text('pilot_name'), 'pilot_citizen_id' => (string) ($pilot['citizen_id'] ?? ''),
                    'crew' => $text('crew'), 'persons' => max(1, min(999, (int) post('persons'))), 'mission' => $text('mission'), 'start_place' => $text('start_place'), 'end_place' => $text('end_place'), 'departure_at' => $dep, 'source' => 'Portal'], (int) $me['id']);
                audit('flight.plan', 'flight', $id, ($ac['callsign'] ?? $text('registration', 32)) . ': ' . trim($text('start_place') . ' → ' . $text('end_place'), ' →'));
                flash('success', 'Flug angemeldet.');
            }
        } elseif ($action === 'plan_start' && $plan && $plan['status'] === 'planned') {
            $problem = $plan['aircraft_id'] ? aircraft_problem(one('SELECT * FROM aircraft WHERE id = ?', [$plan['aircraft_id']])) : '';
            if ($problem !== '') {
                flash('error', $problem);
            } else {
                flight_plan_start($plan);
                audit('flight.start', 'flight', (int) $plan['id'], $name . ' gestartet');
                flash('success', $name . ' ist in der Luft.');
            }
        } elseif ($action === 'plan_land' && $plan && $plan['status'] === 'active') {
            $min = flight_plan_land($plan, ['minutes' => max(0, (int) post('minutes')), 'winch_ops' => (int) post('winch_ops'), 'landings' => (int) (post('landings') ?? 1), 'end_place' => $text('end_place')], (int) $me['id']);
            audit('flight.land', 'flight', (int) $plan['id'], $name . ' gelandet nach ' . $min . ' min');
            flash('success', $name . ' ist gelandet (' . $min . ' min).' . ($plan['aircraft_id'] ? ' Der Flug steht im Flugbuch.' : ''));
        } elseif ($action === 'plan_cancel' && $plan) {
            flight_plan_cancel($plan, $text('note'));
            audit('flight.cancel', 'flight', (int) $plan['id'], $name . ' abgesagt');
            flash('success', 'Flug abgesagt.');
        }
        redirect(url('flightlog'));
    }
    require_perm('flightlog.manage');
    if ($action === 'aircraft') {
        $ac = (int) post('id') ? fone('aircraft', (int) post('id')) : null;
        $row = ['callsign' => mb_substr(trim((string) post('callsign')), 0, 32), 'registration' => mb_substr(trim((string) post('registration')), 0, 32),
            'kind' => in_array(post('kind'), AIRCRAFT_KINDS, true) ? post('kind') : 'Hubschrauber', 'model' => mb_substr(trim((string) post('model')), 0, 190),
            'status' => array_key_exists((string) post('status'), AIRCRAFT_STATUS) ? post('status') : 'ok', 'maintenance_interval' => max(0, (int) post('interval_h')) * 60,
            'notes' => mb_substr(trim((string) post('notes')), 0, 2000), 'updated_at' => now()];
        if ($row['callsign'] === '') {
            flash('error', 'Bitte einen Rufnamen angeben.');
        } elseif ($ac) {
            update('aircraft', (int) $ac['id'], $row);
            audit('flightlog.aircraft', 'aircraft', (int) $ac['id'], $row['callsign']);
            flash('success', 'Gespeichert.');
        } else {
            $id = insert('aircraft', $row + ['minutes_total' => max(0, (int) post('hours_total')) * 60, 'maintenance_at' => $row['maintenance_interval'] > 0 ? max(0, (int) post('hours_total')) * 60 + $row['maintenance_interval'] : 0,
                'active' => 1, 'created_at' => now()]);
            audit('flightlog.register', 'aircraft', $id, $row['callsign']);
            flash('success', 'Luftfahrzeug angelegt.');
        }
    } elseif ($action === 'maintenance' && ($ac = fone('aircraft', (int) post('id')))) {
        update('aircraft', (int) $ac['id'], ['status' => 'ok', 'maintenance_at' => (int) $ac['maintenance_interval'] > 0 ? (int) $ac['minutes_total'] + (int) $ac['maintenance_interval'] : 0, 'updated_at' => now()]);
        audit('flightlog.maintenance', 'aircraft', (int) $ac['id'], $ac['callsign'] . ' Wartung durchgeführt bei ' . minutes_hm((int) $ac['minutes_total']));
        flash('success', 'Wartung eingetragen.');
    } elseif ($action === 'flight' && ($ac = fone('aircraft', (int) post('aircraft_id')))) {
        $pilot = in_array((int) post('pilot_id'), $staffIds, true) ? (int) post('pilot_id') : null;
        flight_log($ac, ['flown_on' => post_date('flown_on') ?: date('Y-m-d'), 'pilot_id' => $pilot, 'crew' => mb_substr(trim((string) post('crew')), 0, 190),
            'mission' => mb_substr(trim((string) post('mission')), 0, 190), 'start_place' => mb_substr(trim((string) post('start_place')), 0, 190),
            'end_place' => mb_substr(trim((string) post('end_place')), 0, 190), 'minutes' => max(1, min(1440, (int) post('minutes'))), 'winch_ops' => max(0, (int) post('winch_ops')),
            'landings' => max(0, (int) post('landings')), 'recorded_by' => $me['id']]);
        audit('flightlog.flight', 'aircraft', (int) $ac['id'], $ac['callsign'] . ': ' . post('mission'));
        flash('success', 'Flug eingetragen.');
    }
    redirect(url('flightlog'));
}

$aircraft = all('SELECT * FROM aircraft WHERE active = 1 AND ' . fw() . ' ORDER BY callsign');
$plans = all("SELECT * FROM flight_plans WHERE status IN ('planned', 'active') AND " . fw() . " ORDER BY status = 'active' DESC, COALESCE(departure_at, created_at), id LIMIT 100");
$flights = all('SELECT f.*, a.callsign, u.name AS pilot FROM flights f JOIN aircraft a ON a.id = f.aircraft_id LEFT JOIN users u ON u.id = f.pilot_id WHERE ' . fw('f') . ' ORDER BY f.flown_on DESC, f.id DESC LIMIT 100');
$pilots = all('SELECT u.name, COUNT(*) AS n, SUM(f.minutes) AS minutes, SUM(f.winch_ops) AS winch, SUM(CASE WHEN f.flown_on >= ? THEN f.minutes ELSE 0 END) AS recent
    FROM flights f JOIN users u ON u.id = f.pilot_id WHERE ' . fw('f') . ' GROUP BY u.id, u.name ORDER BY minutes DESC', [date('Y-m-d', strtotime('-90 days'))]);

ob_start(); ?>
<div class="page-head"><div><h1>Flugbuch</h1><p class="muted">Luftfahrzeuge mit Betriebszeit und Wartung, Flüge und Flugzeiten. Flugberichte mit bekannter Kennung werden automatisch eingetragen.</p></div></div>
<div class="card"><div class="card-head"><h2>Angemeldete Flüge</h2><?php if ($plans): ?><span class="muted small"><?= count(array_filter($plans, fn($p) => $p['status'] === 'active')) ?> in der Luft</span><?php endif; ?></div>
    <table class="list"><thead><tr><th>Luftfahrzeug</th><th>Pilot/in</th><th>Strecke</th><th>Abflug</th><th>Status</th><th></th></tr></thead><tbody>
    <?php foreach ($plans as $p): ?>
        <tr><td><strong><?= e($p['callsign'] ?: $p['registration']) ?></strong><?= $p['callsign'] !== '' && $p['registration'] !== '' ? ' <small class="muted mono">' . e($p['registration']) . '</small>' : '' ?><?= $p['aircraft_id'] ? '' : ' <span class="badge grey">privat</span>' ?></td>
            <td class="small"><?= e($p['pilot_name'] ?: '–') ?><?= $p['crew'] !== '' ? '<br><span class="muted">' . e($p['crew']) . '</span>' : '' ?></td>
            <td class="small"><?= e(trim($p['start_place'] . ' → ' . $p['end_place'], ' →') ?: '–') ?><?= $p['mission'] !== '' ? '<br><span class="muted">' . e($p['mission']) . '</span>' : '' ?></td>
            <td class="small"><?= $p['status'] === 'active' ? 'gestartet ' . e(fmt_datetime($p['started_at'])) : e(fmt_datetime($p['departure_at']) ?: 'offen') ?></td>
            <td><?= status_badge(FLIGHT_STATUS, $p['status']) ?></td>
            <td class="right"><?php if ($p['status'] === 'planned'): ?>
                <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="plan_start"><input type="hidden" name="id" value="<?= (int) $p['id'] ?>"><button class="btn small primary">Starten</button></form>
                <form method="post" class="inline" onsubmit="return confirm('Flug absagen?')"><?= csrf_field() ?><input type="hidden" name="action" value="plan_cancel"><input type="hidden" name="id" value="<?= (int) $p['id'] ?>"><button class="btn small">Absagen</button></form>
            <?php else: ?>
                <details class="inline-reveal"><summary class="btn small primary">Landen</summary><form method="post" class="flight-land"><?= csrf_field() ?><input type="hidden" name="action" value="plan_land"><input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
                    <label>Landeort <input name="end_place" maxlength="190" value="<?= e($p['end_place']) ?>"></label><label>Landungen <input type="number" name="landings" min="0" value="1"></label><?php if ($p['aircraft_id']): ?><label>Winde <input type="number" name="winch_ops" min="0" value="0"></label><?php endif; ?>
                    <button class="btn small primary">Landung eintragen</button></form></details>
            <?php endif; ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$plans): ?><tr><td colspan="6" class="muted">Kein Flug angemeldet.</td></tr><?php endif; ?>
    </tbody></table></div>
<div class="card"><table class="list">
    <thead><tr><th>Luftfahrzeug</th><th>Typ</th><th>Betriebszeit</th><th>Wartung bei</th><th>Status</th><th></th></tr></thead><tbody>
    <?php foreach ($aircraft as $a): $due = (int) $a['maintenance_at'] > 0 && (int) $a['minutes_total'] >= (int) $a['maintenance_at']; ?>
        <tr><td><strong><?= e($a['callsign']) ?></strong> <small class="muted mono"><?= e($a['registration']) ?></small></td><td class="small"><?= e($a['kind']) ?> <?= e($a['model']) ?></td>
            <td><?= e(minutes_hm((int) $a['minutes_total'])) ?></td><td class="small<?= $due ? ' text-danger' : '' ?>"><?= (int) $a['maintenance_at'] > 0 ? e(minutes_hm((int) $a['maintenance_at'])) . ($due ? ' · fällig' : '') : '–' ?></td>
            <td><?= status_badge(AIRCRAFT_STATUS, $a['status']) ?></td>
            <td class="right"><?php if ($manage && (int) $a['maintenance_interval'] > 0): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="maintenance"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>"><button class="btn small">Wartung durchgeführt</button></form><?php endif; ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$aircraft): ?><tr><td colspan="6" class="muted">Noch keine Luftfahrzeuge.</td></tr><?php endif; ?>
</tbody></table></div>
<div class="grid-side wide-side reverse">
<section>
    <div class="card"><h2>Flüge</h2><table class="list compact"><thead><tr><th>Datum</th><th>Luftfahrzeug</th><th>Pilot/in</th><th>Auftrag</th><th>Zeit</th><th>Winde</th></tr></thead><tbody>
        <?php foreach ($flights as $f): ?><tr><td class="small"><?= e(fmt_date($f['flown_on'])) ?></td><td><?= e($f['callsign']) ?></td><td class="small"><?= e($f['pilot'] ?? '–') ?><?= $f['crew'] ? '<br><span class="muted">' . e($f['crew']) . '</span>' : '' ?></td>
            <td class="small"><?= e($f['mission']) ?><?= $f['start_place'] || $f['end_place'] ? '<br><span class="muted">' . e(trim($f['start_place'] . ' → ' . $f['end_place'], ' →')) . '</span>' : '' ?><?= $f['document_id'] ? ' <a href="' . e(url('document', ['id' => $f['document_id']])) . '">Bericht</a>' : '' ?></td>
            <td class="small"><?= (int) $f['minutes'] ?> min</td><td class="small"><?= (int) $f['winch_ops'] ?: '' ?></td></tr><?php endforeach; ?>
        <?php if (!$flights): ?><tr><td colspan="6" class="muted">Noch keine Flüge.</td></tr><?php endif; ?>
    </tbody></table></div>
    <div class="card"><h2>Flugzeiten je Pilot/in</h2><table class="list compact"><thead><tr><th>Pilot/in</th><th>Flüge</th><th>Gesamt</th><th>letzte 90 Tage</th><th>Windeneinsätze</th></tr></thead><tbody>
        <?php foreach ($pilots as $p): ?><tr><td><?= e($p['name']) ?></td><td><?= (int) $p['n'] ?></td><td><?= e(minutes_hm((int) $p['minutes'])) ?></td><td><?= e(minutes_hm((int) $p['recent'])) ?></td><td><?= (int) $p['winch'] ?></td></tr><?php endforeach; ?>
        <?php if (!$pilots): ?><tr><td colspan="5" class="muted">–</td></tr><?php endif; ?>
    </tbody></table></div>
</section>
<section>
<form method="post" class="card form-grid">
    <?= csrf_field() ?><input type="hidden" name="action" value="plan_create">
    <h2 class="w-full">Flug anmelden</h2>
    <div class="field"><label>Luftfahrzeug</label><select name="aircraft_id"><?php foreach ($aircraft as $a): ?><option value="<?= (int) $a['id'] ?>"<?= aircraft_problem($a) !== '' ? ' disabled' : '' ?>><?= e($a['callsign']) ?></option><?php endforeach; ?><option value="0">privat (Kennung angeben)</option></select></div>
    <div class="field"><label>Private Kennung</label><input name="registration" maxlength="32" class="mono" placeholder="z. B. N-PRIV7"></div>
    <div class="field"><label>Pilot/in</label><select name="pilot_id"><?php foreach ($staff as $u): ?><option value="<?= (int) $u['id'] ?>"<?= selected($u['id'], $me['id']) ?>><?= e($u['name']) ?></option><?php endforeach; ?><option value="0">andere Person</option></select></div>
    <div class="field"><label>Name (andere Person)</label><input name="pilot_name" maxlength="190"></div>
    <div class="field"><label>Start</label><input name="start_place" maxlength="190"></div><div class="field"><label>Ziel</label><input name="end_place" maxlength="190"></div>
    <div class="field"><label>Abflug</label><input type="datetime-local" name="departure_at"></div><div class="field"><label>Personen an Bord</label><input type="number" name="persons" min="1" value="1"></div>
    <div class="field"><label>Auftrag</label><input name="mission" maxlength="190"></div><div class="field"><label>Besatzung</label><input name="crew" maxlength="190"></div>
    <div class="form-actions"><button class="btn primary">Anmelden</button></div>
</form>
<?php if ($manage): ?>
<form method="post" class="card form-grid">
    <?= csrf_field() ?><input type="hidden" name="action" value="flight">
    <h2 class="w-full">Flug nachtragen</h2>
    <div class="field"><label>Luftfahrzeug</label><select name="aircraft_id" required><?php foreach ($aircraft as $a): ?><option value="<?= (int) $a['id'] ?>"><?= e($a['callsign']) ?></option><?php endforeach; ?></select></div>
    <div class="field"><label>Datum</label><input type="date" name="flown_on" value="<?= e(date('Y-m-d')) ?>"></div>
    <div class="field"><label>Pilot/in</label><select name="pilot_id"><?php foreach ($staff as $u): ?><option value="<?= (int) $u['id'] ?>"<?= selected($u['id'], $me['id']) ?>><?= e($u['name']) ?></option><?php endforeach; ?></select></div>
    <div class="field"><label>Besatzung</label><input name="crew" maxlength="190"></div>
    <div class="field w-full"><label>Auftrag</label><input name="mission" maxlength="190" placeholder="z. B. Windenbergung Mount Chiliad"></div>
    <div class="field"><label>Start</label><input name="start_place" maxlength="190"></div><div class="field"><label>Landung</label><input name="end_place" maxlength="190"></div>
    <div class="field"><label>Flugzeit (min)</label><input type="number" name="minutes" min="1" value="30"></div><div class="field"><label>Windeneinsätze</label><input type="number" name="winch_ops" min="0" value="0"></div>
    <div class="field"><label>Landungen</label><input type="number" name="landings" min="0" value="1"></div>
    <div class="form-actions"><button class="btn primary"<?= $aircraft ? '' : ' disabled' ?>>Eintragen</button></div>
</form>
<form method="post" class="card form-grid">
    <?= csrf_field() ?><input type="hidden" name="action" value="aircraft">
    <h2 class="w-full">Luftfahrzeug anlegen</h2>
    <div class="field"><label>Rufname</label><input name="callsign" required maxlength="32" placeholder="z. B. Air Rescue 1"></div><div class="field"><label>Kennung</label><input name="registration" maxlength="32" class="mono"></div>
    <div class="field"><label>Art</label><select name="kind"><?php foreach (AIRCRAFT_KINDS as $k): ?><option><?= e($k) ?></option><?php endforeach; ?></select></div><div class="field"><label>Muster</label><input name="model" maxlength="190" placeholder="z. B. Maverick"></div>
    <div class="field"><label>Betriebszeit bisher (Std.)</label><input type="number" name="hours_total" min="0" value="0"></div><div class="field"><label>Wartung alle … Std. (0 = keine)</label><input type="number" name="interval_h" min="0" value="50"></div>
    <div class="form-actions"><button class="btn primary">Anlegen</button></div>
</form>
<?php endif; ?>
</section>
</div>
<?php
$content = ob_get_clean();
$title = 'Flugbuch';
require SAMS_ROOT . '/app/layout.php';
