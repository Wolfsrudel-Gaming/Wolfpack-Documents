<?php
// Andockstellen für alle Bereiche: Dienst, Personal, Akten, Dokumente, Rechnungen, Fahrzeuge, Flüge, Lizenzen, Haft, Asservaten, Gericht … samt Rechten, Datenschutz, Ereignissen und Doku
$x = fn(string $call, array $p = [], string $token = ''): array => api('ext', ['call' => $call, 'params' => $p] + ($token !== '' ? ['token' => $token] : []))[1];
$id = fn(string $short): int => (int) tval('SELECT id FROM factions WHERE short = ?', [$short]);
[$pd, $fd, $dmv, $doj, $tas] = [$id('LSPD'), $id('LSFD'), $id('DMV'), $id('DOJ'), $id('TAS')];
$full = json_encode(['records', 'billing', 'wanted', 'requests', 'evidence', 'vehicles', 'custody', 'licenses', 'joint', 'portal', 'equipment', 'breathing', 'objects', 'fitness']);
texec('UPDATE factions SET modules = ? WHERE id IN (?, ?)', [$full, $pd, $fd]);
$eventsFrom = (int) tval('SELECT COALESCE(MAX(id), 0) FROM integration_events');
$auditOf = fn(string $action): string => (string) tval('SELECT details FROM audit_log WHERE action = ? ORDER BY id DESC LIMIT 1', [$action]);
$key = function (string $name, array $scopes, array $factions = []): string {
    $token = 'samsi_' . bin2hex(random_bytes(24));
    texec('INSERT INTO integrations (name, notes, scopes, factions, webhook_url, event_filter, token_hash, token_prefix, webhook_secret, active, last_event_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 0, ?)',
        [$name, '', json_encode($scopes), json_encode($factions), '', '', hash('sha256', $token), substr($token, 0, 12), 'x', date('Y-m-d H:i:s')]);
    return $token;
};
$http = function (string $action, array $body, string $token): array {
    $ch = curl_init(TEST_BASE . '/integration.php?action=' . $action);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $token]]);
    $res = json_decode((string) curl_exec($ch), true) ?: [];
    curl_close($ch);
    return $res;
};

// ---- Beschreibung, Funktionen, Doku und Lua-Kurzformen passen zusammen
$gaps = tapp('$bad = []; foreach (integration_actions() as $a => $s) {
    if (!function_exists("integration_do_$a") && !function_exists("dock_do_$a")) $bad[] = "$a: keine Funktion";
    if (!isset(DOCK_CALLS[$a]) || !isset(DOCK_AREAS[DOCK_CALLS[$a]["area"]])) { $bad[] = "$a: keine Beschreibung"; continue; }
    if ($s !== "" && !isset(INTEGRATION_SCOPES[$s])) $bad[] = "$a: Recht $s fehlt";
    if (($m = DOCK_CALLS[$a]["module"] ?? "") && !isset(FACTION_MODULES[$m])) $bad[] = "$a: Modul $m fehlt";
    if (!isset(INTEGRATION_ACTIONS[$a]) && $a !== "help" && !in_array($a, DOCK_EXPORTS, true)) $bad[] = "$a: keine Kurzform";
    dock_params(DOCK_CALLS[$a]);
}
foreach (INTEGRATION_SCOPES as $k => $_) if (!isset(INTEGRATION_SCOPE_AREAS[strtok($k, ".")])) $bad[] = "$k: kein Bereich";
foreach (array_unique(array_values(DOCK_AUDIT_EVENTS)) as $e) if (!isset(INTEGRATION_EVENTS[$e])) $bad[] = "$e: Ereignis fehlt";
foreach (get_defined_functions()["user"] as $f) if (str_starts_with($f, "dock_do_") && !isset(DOCK_CALLS[substr($f, 8)])) $bad[] = "$f: unbeschrieben";
return $bad;');
check($gaps === [], 'Jeder Aufruf hat Funktion, Beschreibung, Recht und Kurzform' . ($gaps ? ': ' . implode('; ', $gaps) : ''));
$perms = file_get_contents(dirname(__DIR__, 2) . '/app/permissions.php') . file_get_contents(dirname(__DIR__, 2) . '/app/factions.php');
$unknown = array_filter(tapp('$p = []; foreach (DOCK_CALLS as $c) $p = array_merge($p, array_filter(explode("|", $c["perm"] ?? ""))); return array_values(array_unique($p));'), fn($p) => !str_contains($perms, "'$p'"));
check($unknown === [], 'Alle Rang-Rechte gibt es' . ($unknown ? ': ' . implode(', ', $unknown) : ''));
$doc = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/API.md');
check(tapp('return dock_docs_update($x[0]) === $x[0];', [$doc]) === true && str_contains($doc, '#### `flight_plan`'), 'docs/API.md ist aktuell (sonst: php bin/sams api-docs)');
$lua = (string) file_get_contents(dirname(__DIR__, 2) . '/fivem/document_tablet/server/integrations.lua');
preg_match('/local SHORT = \{(.*?)\n\}/s', $lua, $m);
preg_match_all("/(\w+) = '(\w+)'/", $m[1] ?? '', $mm);
$exports = tapp('return DOCK_EXPORTS;');
check(array_combine($mm[1], $mm[2]) == $exports, 'Lua-Kurzformen gleich wie im Websystem');
$missingEvents = array_filter(tapp('return array_keys(INTEGRATION_EVENTS);'), fn($e) => !str_contains($doc, "`$e`"));
check(!$missingEvents, 'Alle Ereignisse dokumentiert' . ($missingEvents ? ': ' . implode(', ', $missingEvents) : ''));

// ---- help und Fehlermeldungen
$r = $x('help', ['call' => 'flight_plan']);
check($r['ok'] && count($r['calls']) === 1 && in_array('registration', array_column($r['calls'][0]['params'], 'name'), true), 'help beschreibt einen Aufruf');
$r = $x('vehicle_status', ['plate' => 'X']);
check($r['ok'] === false && $r['missing'] === ['status'], 'Fehlende Pflichtangaben werden genannt');

// ---- Dienst
$r = $x('clock_in', ['username' => 'officer', 'note' => 'Stempeluhr']);
check($r['ok'] && $r['on_duty'] && $r['changed'] && (int) tval("SELECT COUNT(*) FROM duty_sessions s JOIN users u ON u.id = s.user_id WHERE u.username = 'officer' AND s.ended_at IS NULL AND s.source = 'api' AND s.note = 'Stempeluhr'") === 1, 'Einstempeln');
check($x('clock_in', ['username' => 'officer'])['changed'] === false, 'Zweimal einstempeln ändert nichts');
$r = $x('clock_out', ['username' => 'officer']);
check($r['ok'] && !$r['on_duty'] && $r['changed'] && isset($r['duration']), 'Ausstempeln mit Dauer');
check($x('clock_in', ['username' => 'gibtsnicht'])['ok'] === false, 'Unbekanntes Konto');
$day = date('Y-m-d', strtotime('-9 days'));
$r = $x('duty_add', ['username' => 'officer', 'started_at' => "$day 18:00", 'ended_at' => "$day 20:30", 'note' => 'nachgetragen']);
check($r['ok'] && $r['seconds'] === 9000, 'Dienstzeit nachtragen');
check($x('duty_add', ['username' => 'officer', 'started_at' => "$day 19:00", 'ended_at' => "$day 21:00"])['ok'] === false, 'Überschneidung abgelehnt');
$r = $x('duty_times', ['username' => 'officer', 'from' => $day, 'to' => $day]);
check($r['ok'] && $r['totals'][0]['seconds'] === 9000 && count($r['sessions']) === 1, 'Dienstzeiten auswerten');

// ---- Personal
$org = $x('organisation', ['faction' => 'LSPD'])['factions'][0];
$free = array_values(array_filter($org['ranks'], fn($k) => !$k['protected']));
$lead = array_values(array_filter($org['ranks'], fn($k) => $k['protected']));
check($free && $lead && $org['departments'], 'Ränge (mit Schutzkennzeichen) und Abteilungen');
$low = $free[count($free) - 1];
$r = $x('user_create', ['faction' => 'LSPD', 'name' => 'Dora Dockstelle', 'rank' => $low['name'], 'badge' => '9001', 'citizen_id' => 'DOCK1', 'departments' => [$org['departments'][0]['name']]]);
$dora = (int) ($r['user']['user_id'] ?? 0);
check($r['ok'] && $r['username'] !== '' && strlen($r['password']) >= 8 && (int) tval('SELECT must_change_password FROM users WHERE id = ?', [$dora]) === 1 && $r['user']['departments'] === [$org['departments'][0]['name']], 'Konto anlegen');
$r = $x('user_create', ['faction' => 'LSPD', 'name' => 'Chef Skript', 'rank' => $lead[0]['name']]);
check($r['ok'] === false && !tval("SELECT id FROM users WHERE name = 'Chef Skript'"), 'Leitungsränge vergibt kein Skript');
$r = $x('user_update', ['user_id' => $dora, 'set' => ['badge' => '9002', 'phone' => '555-01']]);
check($r['ok'] && $r['user']['badge'] === '9002' && $r['user']['phone'] === '555-01', 'Konto ändern');
$r = $x('user_rank', ['badge' => '9002', 'step' => 1]);
check($r['ok'] && $r['user']['rank']['level'] > $low['level'] && (int) tval('SELECT COUNT(*) FROM personnel_events WHERE user_id = ?', [$dora]) >= 1, 'Befördern, steht in der Personalakte');
$r = $x('personnel_add', ['badge' => '9002', 'title' => 'Schießtraining', 'text' => '48/50']);
check($r['ok'] && (int) tval("SELECT COUNT(*) FROM personnel_events WHERE user_id = ? AND title = 'Schießtraining'", [$dora]) === 1, 'Personalakteneintrag');
$r = $x('user_lock', ['user_id' => $dora, 'reason' => 'Probezeit']);
check($r['ok'] && (int) tval('SELECT active FROM users WHERE id = ?', [$dora]) === 0, 'Konto sperren');
check($x('user_unlock', ['user_id' => $dora])['ok'] && (int) tval('SELECT active FROM users WHERE id = ?', [$dora]) === 1, 'Konto entsperren');
$adminId = (int) tval("SELECT id FROM users WHERE username = 'admin'");
check($x('user_lock', ['user_id' => $adminId, 'reason' => 'x'])['ok'] === false && $x('user_update', ['user_id' => $adminId, 'set' => ['name' => 'x']])['ok'] === false && (int) tval('SELECT active FROM users WHERE id = ?', [$adminId]) === 1, 'Hauptadministrator bleibt unantastbar');
check($x('user', ['badge' => '9002'])['user']['name'] === 'Dora Dockstelle' && count($x('users', ['faction' => 'LSPD', 'q' => 'Dockstelle'])['users']) === 1, 'Personalliste');
$r = $x('shift_save', ['faction' => 'LSPD', 'title' => 'Nachtstreife', 'starts_at' => date('Y-m-d', strtotime('+3 days')) . ' 20:00', 'ends_at' => date('Y-m-d', strtotime('+4 days')) . ' 01:00', 'min_staff' => 2]);
$shift = (int) ($r['id'] ?? 0);
check($r['ok'] && $r['created'], 'Schicht anlegen');
$r = $x('shift_assign', ['id' => $shift, 'badge' => '9002']);
check($r['ok'] && count($r['shift']['staff']) === 1, 'Einteilen');
check($x('shift_assign', ['id' => $shift, 'badge' => '9002', 'on' => false])['shift']['staff'] === [] && in_array($shift, array_column($x('roster', ['faction' => 'LSPD'])['shifts'], 'id'), true), 'Austragen, Dienstplan lesen');
check($x('shift_delete', ['id' => $shift])['ok'] && !tval('SELECT id FROM roster_shifts WHERE id = ?', [$shift]), 'Schicht löschen');

// ---- Akten
$r = $x('record_save', ['faction' => 'LSPD', 'citizen_id' => 'DOCK77', 'first_name' => 'Anton', 'last_name' => 'Andock', 'dob' => '12.04.1990', 'gender' => 'male', 'phone' => '555-77']);
$rec = (int) ($r['record_id'] ?? 0);
check($r['ok'] && $r['created'] && tval('SELECT dob FROM patients WHERE id = ?', [$rec]) === '1990-04-12' && tval('SELECT gender FROM patients WHERE id = ?', [$rec]) === 'm', 'Akte anlegen');
$r = $x('record_save', ['faction' => 'LSPD', 'citizen_id' => 'DOCK77', 'phone' => '555-78']);
check($r['ok'] && !$r['created'] && $r['record_id'] === $rec && tval('SELECT last_name FROM patients WHERE id = ?', [$rec]) === 'Andock', 'Zweiter Aufruf ändert nur Mitgesendetes');
$r = $x('case_create', ['faction' => 'LSPD', 'citizen_id' => 'DOCK77', 'title' => 'Einbruch Juwelier', 'location' => 'Rockford']);
$case = $r;
check($r['ok'] && $r['number'] !== '' && $r['record_id'] === $rec, 'Vorgang anlegen');
$r = $x('entry_create', ['faction' => 'LSPD', 'citizen_id' => 'DOCK77', 'title' => 'Zeugenaussage', 'content' => 'Sah alles.', 'case' => $case['number'], 'occurred_at' => '2026-01-02 10:00']);
$entry = (int) ($r['entry_id'] ?? 0);
check($r['ok'] && (int) tval('SELECT case_id FROM entries WHERE id = ?', [$entry]) === $case['id'] && str_starts_with((string) tval('SELECT occurred_at FROM entries WHERE id = ?', [$entry]), '2026-01-02 10:00'), 'Eintrag mit Vorgang und Zeitpunkt');
check($x('entry_update', ['entry_id' => $entry, 'content' => 'Nachtrag', 'append' => true])['ok'] && str_contains((string) tval('SELECT content FROM entries WHERE id = ?', [$entry]), 'Sah alles.') && str_contains((string) tval('SELECT content FROM entries WHERE id = ?', [$entry]), 'Nachtrag'), 'Eintrag ergänzen');
$x('entry_create', ['faction' => 'LSPD', 'citizen_id' => 'DOCK77', 'title' => 'Nur intern', 'content' => 'Informant', 'confidential' => true]);
$r = $x('record', ['faction' => 'LSPD', 'citizen_id' => 'DOCK77']);
check($r['ok'] && in_array('Zeugenaussage', array_column($r['entries'], 'title'), true) && !str_contains(json_encode($r), 'Informant') && count($r['cases']) === 1, 'Akte lesen, Vertrauliches fehlt');
$human = (int) tval('SELECT id FROM entries WHERE created_by IS NOT NULL AND faction_id = ? ORDER BY id LIMIT 1', [$pd]);
check($human > 0 && $x('entry_delete', ['entry_id' => $human])['ok'] === false && tval('SELECT id FROM entries WHERE id = ?', [$human]), 'Einträge von Menschen löscht kein Skript');
check($x('case_update', ['id' => $case['id'], 'status' => 'closed'])['status'] === 'closed' && $x('entry_create', ['faction' => 'LSPD', 'citizen_id' => 'DOCK77', 'title' => 'zu spät', 'case' => $case['number']])['ok'] === false, 'Vorgang abschließen');
check($x('entry_delete', ['entry_id' => $entry])['ok'] && !tval('SELECT id FROM entries WHERE id = ?', [$entry]), 'Eigenen Eintrag löschen');

// ---- Datenschutz: Rettungsdienst schreiben ja, lesen nie
$r = $x('record_save', ['faction' => '1', 'citizen_id' => 'DOCKMED', 'first_name' => 'Mia', 'last_name' => 'Medizin', 'allergies' => 'Penicillin']);
check($r['ok'] && $r['created'], 'Akte beim Rettungsdienst anlegen');
check($x('record', ['faction' => '1', 'citizen_id' => 'DOCKMED'])['ok'] === false && $x('records', ['faction' => '1'])['ok'] === false && !str_contains(json_encode($x('records', ['q' => 'Medizin'])), 'Mia'), 'Akten des Rettungsdienstes bleiben zu');
$x('case_create', ['faction' => '1', 'citizen_id' => 'DOCKMED', 'title' => 'Geheime Diagnose']);
check(!str_contains(json_encode($x('cases', ['limit' => 200])), 'Geheime Diagnose') && $x('invoices', ['faction' => '1'])['ok'] === false, 'Vorgänge und Rechnungen des Rettungsdienstes auch');

// ---- Dokumente und Rechnungen
$opt = $x('document_options', ['faction' => 'LSPD']);
check($opt['ok'] && in_array('schreiben', array_column($opt['types'], 'type'), true), 'Dokumentarten');
$opt = $x('document_options', ['faction' => 'LSPD', 'type' => 'schreiben']);
check($opt['ok'] && in_array('subject', array_column($opt['fields'], 'name'), true), 'Felder einer Dokumentart');
$new = ['faction' => 'LSPD', 'type' => 'schreiben', 'citizen_id' => 'DOCK77', 'fields' => ['subject' => 'Bescheinigung', 'body' => 'Alles in Ordnung.']];
check($x('document_create', $new)['ok'] === false, 'Ohne ausstellende Person kein Dokument');
$r = $x('document_create', $new + ['as' => 'officer']);
$docId = (int) ($r['id'] ?? 0);
check($r['ok'] && !$r['pending'] && $r['number'] !== '' && (int) tval('SELECT issued_by FROM documents WHERE id = ?', [$docId]) === (int) tval("SELECT id FROM users WHERE username = 'officer'"), 'Dokument im Namen eines Kontos' . (empty($r['ok']) ? ': ' . ($r['error'] ?? '') : ''));
check($x('verify', ['code' => $r['verify_code'] ?? ''])['found'] === true, 'Prüfcode gilt');
check($x('document_create', ['fields' => ['quatsch' => 1]] + $new + ['as' => 'officer'])['ok'] === false && str_contains($x('document_create', ['as' => 'admin'] + $new)['error'], 'as:'), 'Unbekannte Felder und „as“ mit Hauptadministrator abgelehnt');
texec('INSERT INTO printers (faction_id, name, location, x, y, z, heading, prop_model, show_blip, active, server_id, created_at, updated_at) SELECT ?, ?, ?, 0, 0, 0, 0, ?, 0, 1, MIN(id), ?, ? FROM game_servers', [$pd, 'Wache Dock', 'Empfang', '', date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
$pr = $x('printers', ['faction' => 'LSPD']);
check($pr['ok'] && $pr['printers'], 'Drucker auflisten');
$r = $x('document_print', ['document_id' => $docId, 'printer' => $pr['printers'][0]['name'] ?? '', 'copies' => 2]);
check($r['ok'] && (int) tval('SELECT copies FROM print_jobs WHERE id = ?', [$r['job_id']]) === 2, 'Drucken');
$r = $x('document_revoke', ['document_id' => $docId, 'reason' => 'Irrtum']);
check($r['ok'] && tval('SELECT status FROM documents WHERE id = ?', [$docId]) === 'revoked', 'Stornieren');
$r = $x('invoice_create', ['faction' => 'LSPD', 'as' => 'officer', 'citizen_id' => 'DOCK77', 'items' => [['text' => 'Falschparken Dock', 'price' => 80, 'reason' => 'Pillbox Hill']]]);
check($r['ok'] && (float) $r['amount'] >= 80 && $r['pay_status'] === 'open', 'Bußgeld ausstellen' . (empty($r['ok']) ? ': ' . ($r['error'] ?? '') : ''));
$inv = $r;
check($x('invoice_status', ['number' => $inv['number'] ?? '', 'pay_status' => 'paid'])['pay_status'] === 'paid' && in_array($inv['id'], array_column($x('invoices', ['faction' => 'LSPD', 'citizen_id' => 'DOCK77'])['invoices'], 'id'), true), 'Bezahlt setzen und auflisten');

// ---- Fahrzeuge
texec('UPDATE factions SET modules = NULL WHERE id = ?', [$dmv]);
$r = $x('vehicle_save', ['faction' => 'DMV', 'plate' => 'do ck 1', 'model' => 'Buffalo', 'color' => 'schwarz', 'citizen_id' => 'DOCK77', 'name' => 'Anton Andock', 'valid_until' => '31.01.2030']);
check($r['ok'] && $r['created'] && $r['vehicle']['plate'] === 'DOCK1' && $r['vehicle']['valid_until'] === '2030-01-31' && $r['vehicle']['class'] === 'land', 'Fahrzeug anmelden' . (empty($r['ok']) ? ': ' . ($r['error'] ?? '') : ''));
$r = $x('vehicle_save', ['faction' => 'DMV', 'plate' => 'DOCK1', 'citizen_id' => 'DOCK78', 'name' => 'Berta Neu']);
check($r['ok'] && !$r['created'] && $r['vehicle']['owner'] === 'Berta Neu' && $r['vehicle']['model'] === 'Buffalo', 'Halterwechsel lässt den Rest stehen');
$r = $x('vehicle_save', ['faction' => 'DMV', 'plate' => 'N-PRIV7', 'class' => 'air', 'model' => 'Mammatus', 'name' => 'Berta Neu']);
check($r['ok'] && $r['vehicle']['class'] === 'air' && count($x('vehicles', ['faction' => 'DMV', 'class' => 'air'])['vehicles']) === 1, 'Privatflugzeug anmelden');
check($x('vehicle_status', ['plate' => 'DOCK1', 'faction' => 'DMV', 'status' => 'gestohlen gemeldet', 'note' => 'Anzeige'])['vehicle']['status'] === 'stolen' && $x('wanted', ['plate' => 'DOCK1'])['flagged'], 'Gestohlen melden, Kennzeichenabfrage kennt es');
check($x('vehicle_save', ['faction' => 'SAMS', 'plate' => 'Z1'])['ok'] === false || $x('vehicle_save', ['faction' => '1', 'plate' => 'Z1'])['ok'] === false, 'Ohne Modul keine Anmeldung');

// ---- Flugzeuge und Flüge
$r = $x('aircraft_save', ['faction' => 'TAS', 'callsign' => 'Air Rescue 7', 'registration' => 'N-DOCK7', 'kind' => 'Flugzeug', 'model' => 'Mammatus', 'hours_total' => 10, 'maintenance_hours' => 1]);
$ac = (int) ($r['aircraft']['id'] ?? 0);
check($r['ok'] && $r['created'] && (float) $r['aircraft']['maintenance_at_hours'] === 11.0 && str_contains($auditOf('flightlog.register'), 'Air Rescue 7'), 'Luftfahrzeug anmelden' . (empty($r['ok']) ? ': ' . ($r['error'] ?? '') : ''));
$r = $x('flight_plan', ['faction' => 'TAS', 'aircraft' => 'N-DOCK7', 'pilot' => 'tas.chief', 'from' => 'LSIA', 'to' => 'Sandy Shores', 'departure_at' => date('Y-m-d') . ' 23:00', 'mission' => 'Übung']);
$fl = (int) ($r['flight']['id'] ?? 0);
check($r['ok'] && $r['flight']['status'] === 'planned' && $r['flight']['callsign'] === 'Air Rescue 7' && $r['flight']['pilot'] === 'Toni Taucher', 'Flug anmelden' . (empty($r['ok']) ? ': ' . ($r['error'] ?? '') : ''));
check($x('flight_plan', ['faction' => 'TAS', 'aircraft' => 'Air Rescue 7', 'pilot' => 'tas.chief'])['ok'] === false && $x('flight_end', ['id' => $fl])['ok'] === false, 'Nur ein offener Flug, Landung erst nach dem Start');
check($x('flight_start', ['id' => $fl])['flight']['status'] === 'active' && $x('aircraft', ['faction' => 'TAS'])['aircraft'] && in_array($fl, array_column($x('flights', ['status' => 'active'])['flights'], 'id'), true), 'Starten');
texec('UPDATE flight_plans SET started_at = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - 65 * 60), $fl]);
$r = $x('flight_end', ['aircraft' => 'N-DOCK7', 'winch_ops' => 2]);
$log = trow('SELECT * FROM flights WHERE aircraft_id = ?', [$ac]);
check($r['ok'] && $r['logged'] && $r['flight']['minutes'] >= 65 && $r['flight']['minutes'] <= 67 && (int) $log['minutes'] === $r['flight']['minutes'] && (int) $log['winch_ops'] === 2 && $log['end_place'] === 'Sandy Shores', 'Landung: Flugzeit berechnet, Flugbuch geschrieben');
$a = $x('aircraft', ['faction' => 'TAS'])['aircraft'];
$a = array_values(array_filter($a, fn($k) => $k['id'] === $ac))[0];
check($a['maintenance_due'] === true && !$a['airborne'], 'Betriebszeit läuft mit, Wartung fällig');
check($x('aircraft_status', ['aircraft' => 'N-DOCK7', 'status' => 'defect'])['ok'] && $x('flight_start', ['faction' => 'TAS', 'aircraft' => 'N-DOCK7', 'pilot' => 'tas.chief'])['ok'] === false, 'Defekte Maschine startet nicht');
$r = $x('aircraft_maintenance', ['aircraft' => 'N-DOCK7']);
check($r['ok'] && $r['aircraft']['status'] === 'ok' && !$r['aircraft']['maintenance_due'], 'Wartung durchgeführt');
$r = $x('flight_start', ['faction' => 'TAS', 'registration' => 'N-PRIV7', 'pilot_name' => 'Berta Neu', 'from' => 'Paleto', 'to' => 'LSIA', 'persons' => 3]);
check($r['ok'] && $r['flight']['status'] === 'active' && $r['flight']['aircraft_id'] === null, 'Privatflug ohne Anmeldung direkt starten');
$r = $x('flight_end', ['registration' => 'n-priv7']);
check($r['ok'] && $r['logged'] === false && $r['flight']['minutes'] === 1, 'Privatflug steht nicht im Flugbuch der Flotte');
$r = $x('flight_plan', ['faction' => 'TAS', 'registration' => 'N-PRIV8', 'pilot_name' => 'Berta Neu']);
check($x('flight_cancel', ['id' => $r['flight']['id'], 'note' => 'Wetter'])['ok'] && tval('SELECT status FROM flight_plans WHERE id = ?', [$r['flight']['id']]) === 'cancelled', 'Flug absagen');
check($x('flight_log', ['aircraft' => 'N-DOCK7', 'minutes' => 30, 'pilot' => 'tas.chief', 'mission' => 'Nachtrag Dock'])['ok'] && in_array('Nachtrag Dock', array_column($x('flight_book', ['aircraft' => 'N-DOCK7'])['entries'], 'mission'), true), 'Flug nachtragen, Flugbuch lesen');

// Flugbuch im Portal: anmelden, starten, landen
$c = (new Client(TEST_BASE))->login('tas.chief');
$c->get('/index.php?p=flightlog');
check($c->has('Angemeldete Flüge') && $c->has('Flug anmelden'), 'Flugbuchseite mit Flugplan');
$c->post('/index.php?p=flightlog', ['action' => 'plan_create', 'aircraft_id' => (string) $ac, 'pilot_id' => (string) tval("SELECT id FROM users WHERE username = 'tas.chief'"), 'start_place' => 'LSIA', 'end_place' => 'Paleto', 'persons' => '2', 'departure_at' => date('Y-m-d') . 'T21:00']);
$pid = (int) tval("SELECT id FROM flight_plans WHERE status = 'planned' AND aircraft_id = ?", [$ac]);
check($pid > 0 && $c->has('angemeldet') && str_ends_with((string) tval('SELECT departure_at FROM flight_plans WHERE id = ?', [$pid]), '21:00:00'), 'Im Portal anmelden');
$c->post('/index.php?p=flightlog', ['action' => 'plan_start', 'id' => (string) $pid]);
check($c->has('in der Luft'), 'Im Portal starten');
$c->post('/index.php?p=flightlog', ['action' => 'plan_land', 'id' => (string) $pid, 'end_place' => 'Grapeseed', 'landings' => '1', 'winch_ops' => '0']);
check(trow('SELECT status, end_place FROM flight_plans WHERE id = ?', [$pid]) == ['status' => 'landed', 'end_place' => 'Grapeseed'] && (int) tval('SELECT flight_id FROM flight_plans WHERE id = ?', [$pid]) > 0, 'Im Portal landen');
$c->post('/index.php?p=flightlog', ['action' => 'aircraft', 'callsign' => 'Web 1', 'registration' => 'N-WEB1', 'kind' => 'Drohne', 'hours_total' => '0', 'interval_h' => '0']);
check((int) tval("SELECT object_id FROM audit_log WHERE action = 'flightlog.register' ORDER BY id DESC LIMIT 1") === (int) tval("SELECT id FROM aircraft WHERE callsign = 'Web 1'"), 'Im Portal angelegte Maschine meldet dasselbe Ereignis');

// ---- Lizenzen, Haft, Asservaten
$types = $x('licenses', ['faction' => 'LSPD', 'types' => true])['types'];
$r = $x('license_issue', ['faction' => 'LSPD', 'citizen_id' => 'DOCK77', 'type' => $types[0], 'expires_on' => '2031-01-10']);
check($r['ok'] && $r['license']['state'] === 'valid' && $r['license']['person'] === 'Anton Andock' && $x('license_issue', ['faction' => 'LSPD', 'citizen_id' => 'DOCK77', 'type' => $types[0]])['ok'] === false, 'Lizenz erteilen, nicht doppelt' . (empty($r['ok']) ? ': ' . ($r['error'] ?? '') : ''));
check($x('license_status', ['faction' => 'LSPD', 'citizen_id' => 'DOCK77', 'type' => $types[0], 'action' => 'suspend'])['ok'] === false, 'Sperre braucht einen Grund');
$r = $x('license_status', ['faction' => 'LSPD', 'citizen_id' => 'DOCK77', 'type' => $types[0], 'action' => 'suspend', 'note' => 'Trunkenheit', 'until' => date('Y-m-d', strtotime('+30 days'))]);
check($r['ok'] && $r['license']['state'] === 'suspended' && $x('license_status', ['id' => $r['license']['id'], 'action' => 'reinstate'])['license']['state'] === 'valid', 'Sperren und freigeben');
$x('wanted_create', ['faction' => 'LSPD', 'kind' => 'person', 'citizen_id' => 'DOCK77', 'name' => 'Anton Andock', 'reason' => 'Raub']);
$r = $x('custody_intake', ['faction' => 'LSPD', 'citizen_id' => 'DOCK77', 'reason' => 'Raub § 7', 'jail_units' => 30, 'close_wanted' => true]);
check($r['ok'] && $r['custody']['jail_units'] === 30 && $r['wanted_closed'] === 1 && $x('custody_intake', ['faction' => 'LSPD', 'citizen_id' => 'DOCK77', 'reason' => 'x'])['ok'] === false, 'In Haft nehmen, Fahndung erledigt');
check($x('custody_update', ['citizen_id' => 'DOCK77', 'phone_call' => true, 'cell' => '4'])['custody']['phone_call'] === true && in_array('DOCK77', array_column($x('custody', ['faction' => 'LSPD'])['custody'], 'citizen_id'), true), 'Haft ändern und ansehen');
check($x('custody_release', ['citizen_id' => 'DOCK77', 'note' => 'verbüßt'])['custody']['status'] === 'released' && $x('custody_release', ['citizen_id' => 'DOCK77'])['ok'] === false, 'Entlassen');
$r = $x('evidence_create', ['faction' => 'LSPD', 'title' => 'Pistole .50', 'category' => 'Waffe', 'storage' => 'Schrank 1', 'citizen_id' => 'DOCK77', 'found_location' => 'Grove Street']);
$ev = $r['evidence']['number'] ?? '';
check($r['ok'] && $ev !== '' && $r['evidence']['owner'] === 'Anton Andock', 'Asservat erfassen');
check($x('evidence_move', ['number' => $ev, 'action' => 'handed_over'])['ok'] === false && $x('evidence_move', ['number' => $ev, 'action' => 'handed_over', 'counterpart' => 'DOJ'])['evidence']['status'] === 'handed_over' && count($x('evidence', ['number' => $ev])['evidence'][0]['moves']) === 2, 'Übergabe mit Beweismittelkette');

// ---- Gericht, Anfragen
$when = date('Y-m-d', strtotime('+5 days')) . ' 20:00';
$r = $x('hearing_save', ['faction' => 'DOJ', 'title' => 'Staat gegen Andock', 'starts_at' => $when, 'room' => 'Dock-Saal']);
$h = (int) ($r['hearing']['id'] ?? 0);
check($r['ok'] && $r['created'] && $x('hearing_save', ['faction' => 'DOJ', 'title' => 'Doppelt', 'starts_at' => $when, 'room' => 'Dock-Saal'])['ok'] === false, 'Gerichtstermin, Saal nicht doppelt belegt' . (empty($r['ok']) ? ': ' . ($r['error'] ?? '') : ''));
$r = $x('hearing_status', ['id' => $h, 'status' => 'postponed', 'new_date' => date('Y-m-d', strtotime('+12 days')) . ' 20:00']);
check($r['ok'] && $r['new_id'] > $h && in_array($r['new_id'], array_column($x('hearings', ['faction' => 'DOJ'])['hearings'], 'id'), true), 'Vertagen legt den neuen Termin an');
check($x('deadline_create', ['faction' => 'DOJ', 'title' => 'Einspruch', 'due_date' => date('Y-m-d', strtotime('+14 days')), 'kind' => 'Einspruchsfrist'])['ok'], 'Frist eintragen');
$q1 = $x('request_create', ['from' => 'LSPD', 'to' => 'DOJ', 'subject' => 'Akteneinsicht', 'body' => 'Bitte Akte senden.']);
$r = $x('request_answer', ['id' => $q1['id'] ?? 0, 'answer' => 'Liegt bei.']);
check($r['ok'] && $r['status'] === 'answered' && $x('request_answer', ['id' => $q1['id'], 'answer' => 'nochmal'])['ok'] === false, 'Behördenanfrage beantworten');
$q2 = $x('request_create', ['from' => 'LSPD', 'to' => '1', 'subject' => 'Blutprobe', 'body' => 'Geheimer Befund angefragt']);
$list = $x('requests', ['faction' => 'LSPD', 'direction' => 'out', 'limit' => 200])['requests'];
$byId = array_column($list, null, 'id');
check($byId[$q1['id']]['answer'] !== '' && ($byId[$q2['id']]['withheld'] ?? false) === true && !str_contains(json_encode($list), 'Geheimer Befund'), 'Anfragen mit Rettungsdienst ohne Inhalt');

// ---- Geräte, Atemschutz, Tauglichkeit, Bestand
$r = $x('equipment_save', ['faction' => 'LSFD', 'name' => 'Steckleiter Dock', 'inventory_no' => 'DOCK-L1', 'interval_days' => 365]);
check($r['ok'] && $r['created'] && !$x('equipment_save', ['faction' => 'LSFD', 'inventory_no' => 'DOCK-L1', 'location' => 'Halle 2'])['created'], 'Gerät anlegen und ändern');
$r = $x('equipment_check', ['inventory_no' => 'DOCK-L1', 'result' => 'ok']);
check($r['ok'] && $r['equipment']['next_check'] === date('Y-m-d', strtotime('+365 days')), 'Prüfung setzt die nächste Frist');
$r = $x('breathing_log', ['username' => 'fd.chief', 'minutes' => 25]);
check($r['ok'] && $r['id'] > 0 && is_bool($r['ready']), 'Atemschutz eintragen' . (empty($r['ok']) ? ': ' . ($r['error'] ?? '') : ''));
$r = $x('fitness_add', ['username' => 'fd.chief', 'kind' => 'pilot', 'examiner' => 'Fliegerarzt']);
check($r['ok'] && $r['valid_until'] === date('Y-m-d', strtotime('+24 months')), 'Tauglichkeit eintragen' . (empty($r['ok']) ? ': ' . ($r['error'] ?? '') : ''));
$r = $x('stock_article', ['faction' => '1', 'name' => 'Dockverband', 'item' => 'dock_bandage', 'min_stock' => 5]);
check($r['ok'] && $r['created'], 'Artikel anlegen');
check($x('stock_move', ['item' => 'dock_bandage', 'kind' => 'in', 'quantity' => 8])['article']['stock'] === 8 && $x('stock_move', ['item' => 'dock_bandage', 'kind' => 'out', 'quantity' => 9])['ok'] === false, 'Zugang, nie unter null');
check($x('stock_move', ['item' => 'dock_bandage', 'kind' => 'loss', 'quantity' => 1])['ok'] === false && $x('stock_move', ['item' => 'dock_bandage', 'kind' => 'out', 'quantity' => 4])['article']['low'] === true, 'Verwurf nur mit Grund, Mindestbestand gemeldet');
$btm = trow('SELECT * FROM medications WHERE is_btm = 1 AND active = 1 AND stock > 0 AND faction_id = 1 LIMIT 1');
check(!$btm || $x('stock_move', ['id' => $btm['id'], 'kind' => 'out', 'quantity' => 1])['ok'] === false, 'BtM nur mit Patient');

// ---- Einsätze, Objekte, Aushänge, Nachrichten
$r = $x('incident_save', ['faction' => 'LSFD', 'ref' => 'dock-4711', 'keyword' => 'B3', 'title' => 'Lagerhallenbrand', 'address' => 'El Burro', 'phase' => 'dispatch', 'units' => ['Engine 1']]);
$n1 = (int) tval("SELECT COUNT(*) FROM dispatch_incidents WHERE ext_id = 'dock-4711'");
check($r['ok'] && $r['created'] && $n1 === 1, 'Einsatz nur in der eigenen Fraktion' . (empty($r['ok']) ? ': ' . ($r['error'] ?? '') : ''));
$r = $x('incident_save', ['faction' => 'LSFD', 'ref' => 'dock-4711', 'phase' => 'closed', 'log' => 'Feuer aus']);
check($r['ok'] && !$r['created'] && $r['incident']['title'] === 'Lagerhallenbrand' && $r['incident']['phase'] === 'closed' && $r['incident']['closed_at'], 'Einsatz fortschreiben und abschließen');
check((new Client(TEST_BASE))->login('fd.chief')->get('/index.php?p=dispatch&view=closed')->has('Lagerhallenbrand'), 'Einsatz im Portal sichtbar');
$r = $x('joint_create', ['faction' => 'LSFD', 'title' => 'Großbrand Dock', 'factions' => ['LSPD']]);
check($r['ok'] && $r['number'] !== '' && $r['factions'] === ['LSPD'], 'Gemeinsamer Bericht');
$r = $x('object_save', ['faction' => 'LSFD', 'name' => 'Tankstelle Dock', 'risk' => 2, 'x' => 10.5, 'y' => -3.25, 'z' => 1]);
check($r['ok'] && $r['created'] && $r['object']['x'] === 10.5 && !$x('object_save', ['faction' => 'LSFD', 'name' => 'tankstelle dock', 'hazards' => 'Benzin'])['created'] && count($x('objects', ['q' => 'Tankstelle Dock'])['objects']) === 1, 'Objektplan');
$r = $x('announcement_create', ['faction' => 'LSPD', 'title' => 'Neue Funkkanäle', 'content' => 'Kanal 3']);
check($r['ok'] && in_array('Neue Funkkanäle', array_column($x('announcements', ['faction' => 'LSPD'])['announcements'], 'title'), true), 'Aushang');
$r = $x('message_send', ['as' => 'officer', 'to' => ['9002'], 'subject' => 'Besprechung', 'body' => '20 Uhr']);
check($r['ok'] && $r['recipients'] >= 1, 'Interne Nachricht' . (empty($r['ok']) ? ': ' . ($r['error'] ?? '') : ''));

// ---- Bürgerportal
texec("INSERT INTO citizens (discord_id, discord_name, ic_name, created_at) VALUES ('dock-cit', 'dockbürger', 'Paula Portal', ?)", [date('Y-m-d H:i:s')]);
$cit = (int) tval("SELECT id FROM citizens WHERE discord_id = 'dock-cit'");
texec("INSERT INTO appointments (faction_id, citizen_id, kind, preferred, note, status, created_at) VALUES (1, ?, 'Impfung', 'abends', '', 'requested', ?)", [$cit, date('Y-m-d H:i:s')]);
$ap = (int) tval('SELECT id FROM appointments WHERE citizen_id = ?', [$cit]);
check(!str_contains(json_encode($x('appointments')), 'Impfung') && !str_contains(json_encode($x('appointments')), 'Paula'), 'Terminanfragen des Rettungsdienstes ohne Person und Anlass');
check($x('appointment_answer', ['id' => $ap, 'status' => 'confirmed'])['ok'] === false, 'Bestätigung braucht einen Zeitpunkt');
$r = $x('appointment_answer', ['id' => $ap, 'status' => 'confirmed', 'scheduled_at' => $when, 'location' => 'Pillbox']);
check($r['ok'] && tval('SELECT status FROM appointments WHERE id = ?', [$ap]) === 'confirmed' && tval('SELECT location FROM appointments WHERE id = ?', [$ap]) === 'Pillbox', 'Termin bestätigen' . (empty($r['ok']) ? ': ' . ($r['error'] ?? '') : ''));

// ---- Rang des handelnden Spielers entscheidet mit
texec('UPDATE users SET password_hash = ?, must_change_password = 0, totp_enabled = 0 WHERE id = ?', [password_hash('TestPasswort123', PASSWORD_DEFAULT), $dora]);
texec('UPDATE users SET rank_id = ? WHERE id = ?', [$low['id'], $dora]);
$login = api('tablet_login', ['username' => tval('SELECT username FROM users WHERE id = ?', [$dora]), 'password' => 'TestPasswort123', 'license' => 'license:dock', 'player' => 'Dora'])[1];
$tok = (string) ($login['token'] ?? '');
check($tok !== '', 'Anmeldung am Tablet');
$r = $x('clock_in', [], $tok);
check($r['ok'] && $r['user_id'] === $dora && $x('clock_out', [], $tok)['ok'], 'Spieler stempelt sich selbst');
check($x('clock_in', ['username' => 'officer'], $tok)['ok'] === false, 'Fremde stempelt nur die Leitung');
check($x('user_lock', ['username' => 'officer', 'reason' => 'Rache'], $tok)['ok'] === false && (int) tval("SELECT active FROM users WHERE username = 'officer'") === 1 && $x('users', [], $tok) !== [] && $x('license_issue', ['name' => 'X', 'type' => $types[0], 'as' => 'pd.chief'], $tok)['ok'] === in_array('licenses.manage', tapp('return rank_permissions($x[0]);', [$low['id']]), true), '„as“ gilt nicht, wenn ein Spieler handelt');

// ---- Schlüssel: Recht, Fraktion, Ereignisse nur mit Leserecht
$k = $key('Flughafen', ['flights.read', 'flights.write', 'events.read'], [$tas]);
check($http('flight_plan', ['registration' => 'N-HTTP1', 'pilot_name' => 'Horst Http', 'from' => 'LSIA'], $k)['ok'] === true && str_contains($auditOf('flight.plan'), 'Schnittstelle „Flughafen“'), 'HTTP: Flug anmelden ohne faction, wenn nur eine freigegeben ist');
check(($http('vehicle_save', ['plate' => 'X1'], $k)['scope'] ?? '') === 'vehicles.write' && $http('flights', ['faction' => 'LSPD'], $k)['ok'] === false, 'HTTP: fehlendes Recht und fremde Fraktion');
$names = array_unique(array_column($http('events', ['since' => $eventsFrom, 'limit' => 500], $k)['events'], 'event'));
check(in_array('flight.planned', $names, true) && in_array('flight.landed', $names, true) && in_array('aircraft.registered', $names, true) && !array_filter($names, fn($n) => !preg_match('/^(flight|aircraft|document|duty|request|bill|wanted)\./', $n)), 'Ereignisse nur mit passendem Leserecht: ' . implode(', ', $names));
check(!in_array('vehicle.changed', $names, true) && !in_array('help', $names, true) && count($http('help', [], $k)['calls']) === count(array_filter(tapp('return integration_actions();'), fn($s) => in_array($s, ['', 'flights.read', 'flights.write', 'events.read'], true))), 'help zeigt nur erlaubte Aufrufe');
$seen = [];
for ($since = $eventsFrom; ;) {
    $r = $x('events', ['since' => $since, 'limit' => 500]);
    if (!$r['events']) {
        break;
    }
    $seen = array_merge($seen, $r['events']);
    $since = $r['last_id'];
}
$got = array_unique(array_column($seen, 'event'));
$want = ['record.created', 'entry.created', 'case.opened', 'case.closed', 'invoice.changed', 'user.created', 'user.changed', 'user.locked', 'user.unlocked', 'shift.created', 'vehicle.registered', 'vehicle.changed', 'aircraft.registered', 'aircraft.changed',
    'flight.planned', 'flight.started', 'flight.landed', 'flight.cancelled', 'license.issued', 'license.changed', 'custody.intake', 'custody.released', 'evidence.created', 'evidence.moved', 'hearing.created', 'hearing.changed', 'equipment.created', 'equipment.checked',
    'stock.low', 'announcement.created', 'appointment.changed'];
check(!array_diff($want, $got), 'Alle Bereiche melden Ereignisse' . (array_diff($want, $got) ? ', es fehlen: ' . implode(', ', array_diff($want, $got)) : ''));
$private = json_encode(array_filter($seen, fn($e) => $e['faction_id'] === 1), JSON_UNESCAPED_UNICODE);
check(!str_contains($private, 'Mia') && !str_contains($private, 'DOCKMED') && !str_contains($private, 'Geheime Diagnose') && !str_contains($private, 'Impfung') && !str_contains($private, 'Penicillin'), 'Ereignisse des Rettungsdienstes ohne Personendaten');

// ---- Verwaltungsseite
$admin = (new Client(TEST_BASE))->login('admin');
$admin->get('/index.php?p=integrations');
check($admin->has('scope-table') && $admin->has('Flugzeuge und Flüge') && $admin->has('value="flights.write"'), 'Rechte als Übersicht je Bereich');
$admin->get('/index.php?p=integrations&view=calls');
check($admin->status === 200 && $admin->has('flight_plan') && $admin->has('RegisterVehicle') && $admin->has('callfilter'), 'Alle Aufrufe im Portal nachschlagen');
check((new Client(TEST_BASE))->login('officer')->get('/index.php?p=integrations&view=calls')->status === 403, 'Nur für den Hauptadministrator');
$chief = (new Client(TEST_BASE))->login('dmv.chief');
check($chief->get('/index.php?p=vehicles&class=air')->has('NPRIV7') && !$chief->has('DOCK1<'), 'Fahrzeugregister nach Art gefiltert');
