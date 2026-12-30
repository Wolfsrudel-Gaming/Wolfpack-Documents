<?php
// Andocken: Fälschungen aus einem fremden Crime-Skript (HTTP und Spielserver), Pug Development (Haft), Medic-Skripte
$set = function (string $k, string $v): void {
    texec('DELETE FROM settings WHERE name = ?', [$k]);
    texec('INSERT INTO settings (name, value) VALUES (?, ?)', [$k, $v]);
};
$pd = (int) tval("SELECT id FROM factions WHERE short = 'LSPD'");
$ext = fn(string $call, array $params = []) => api('ext', ['call' => $call, 'params' => $params])[1];

// ------------------------------------------------ Fälschungen anlegen
check($ext('forgery_options')['enabled'] === false && $ext('forgery_create', ['type' => 'schreiben'])['ok'] === false && $ext('forgery_session')['ok'] === false, 'Ausgeschaltet: auch über die Andockstelle keine Fälschung');
$set('forgery_enabled', '1');
$set('forgery_levels', json_encode(['extreme' => ['max_quality' => 88, 'min_quality' => 50], 'medium' => ['original' => 1]]));
$set('forgery_type_levels', json_encode(['schreiben' => 'easy', 'attest' => 'medium', 'gov_ausweis' => 'extreme', 'dienstausweis' => 'extreme']));
$r = $ext('forgery_options');
$types = array_column($r['types'], null, 'type');
check($r['enabled'] && count($r['levels']) === 4 && $types['attest']['level'] === 'medium' && $types['gov_ausweis']['level'] === 'extreme' && !isset($types['rezept']) && count($types['schreiben']['factions']) > 1, 'Stufen und fälschbare Dokumentarten abfragen');
$r = $ext('forgery_options', ['type' => 'attest']);
$fields = array_column($r['fields'], null, 'name');
check($r['needs'] === ['person' => 'required', 'holder' => false] && $fields['body']['required'] === true && $fields['body']['type'] === 'textarea', 'Felder einer Dokumentart abfragen');
check($ext('forgery_options', ['type' => 'dienstausweis'])['needs']['holder'] === true && $ext('forgery_options', ['type' => 'rezept'])['ok'] === false, 'Dienstausweis braucht eine Inhaberin, gesperrte Arten bleiben gesperrt');

$doc = ['type' => 'attest', 'quality' => 95, 'license' => 'license:crime', 'player' => 'Carl', 'person' => ['first_name' => 'Rosa', 'last_name' => 'Falsch', 'dob' => '24/12/1988', 'sex' => 'f', 'citizen_id' => 'char1:rosa'],
    'issuer' => ['name' => 'Karl Kopie', 'title' => 'Dr.'], 'fields' => ['purpose' => 'Arbeitgeber', 'exam_date' => date('Y-m-d'), 'subject' => 'Attest', 'body' => 'Frau Falsch ist krank.']];
$before = (int) tval('SELECT COUNT(*) FROM forgeries');
$r = $ext('forgery_create', ['fields' => []] + $doc);
check($r['ok'] === false && count($r['errors']) >= 1 && (int) tval('SELECT COUNT(*) FROM forgeries') === $before, 'Fehlende Pflichtfelder werden gemeldet, nichts bleibt liegen');
$since = $ext('events', ['since' => -1])['last_id'];
$r = $ext('forgery_create', $doc);
$fg = trow('SELECT * FROM forgeries WHERE id = ?', [$r['id'] ?? 0]);
check($r['ok'] && $r['quality'] === 95 && $r['level'] === 'medium' && $r['source'] === 'script' && str_contains($r['metadata']['label'], 'R. Falsch') && $fg['status'] === 'done' && $fg['license'] === 'license:crime', 'Crime-Skript legt ein fertiges Attest an');
check(json_decode($fg['patient_snapshot'], true)['dob'] === '1988-12-24' && json_decode($fg['patient_snapshot'], true)['gender'] === 'w', 'Spielerdaten in ESX-Schreibweise übernommen');
$v = (new Client(TEST_BASE))->get('/doc.php?flat=1&t=' . $r['metadata']['sams_token']);
check($v->status === 200 && $v->has('Karl Kopie') && $v->has('Frau Falsch ist krank') && $ext('verify', ['code' => $r['verify_code']])['found'] === false, 'Sieht aus wie echt, Prüfcode schlägt fehl');
$ev = array_values(array_filter($ext('events', ['since' => $since])['events'], fn($e) => $e['event'] === 'forgery.created'));
check(count($ev) === 1 && $ev[0]['data']['id'] === $r['id'] && $ev[0]['data']['license'] === 'license:crime', 'Ereignis forgery.created für den Spielserver');

$r = $ext('forgery_create', ['type' => 'schreiben'] + $doc);
check($r['ok'] === false && count($r['factions'] ?? []) > 1, 'Mehrere mögliche Behörden: faction nötig');
$r = $ext('forgery_create', ['type' => 'schreiben', 'faction' => (string) $pd, 'fields' => array_fill_keys(array_column($ext('forgery_options', ['type' => 'schreiben'])['fields'], 'name'), 'Text')] + $doc);
check($r['ok'] && $r['faction_id'] === $pd, 'Schreiben der gewählten Behörde');
check($ext('forgery_create', ['type' => 'rezept'] + $doc)['ok'] === false, 'Nicht fälschbare Dokumentart bleibt gesperrt');
$id = ['type' => 'dienstausweis', 'faction' => '1', 'holder' => ['name' => 'Rosa Falsch', 'rank_name' => 'Notärztin'], 'issuer' => ['name' => 'Karl Kopie'], 'fields' => ['valid_until' => date('Y-m-d', time() + 86400 * 365)]];
check($ext('forgery_create', ['quality' => 40] + $id)['ok'] === false, 'Ausweis unter der Mindestqualität misslingt auch über die Andockstelle');
$r = $ext('forgery_create', ['quality' => 100] + $id);
check($r['ok'] && $r['quality'] === 88 && str_contains($r['metadata']['label'], 'R. Falsch'), 'Ausweis: Höchstqualität der Stufe gilt');
check($ext('forgery_create', ['originals' => []] + $doc)['ok'] === false && $ext('forgery_create', ['originals' => [(string) tval("SELECT view_token FROM documents WHERE type = 'attest' LIMIT 1")]] + $doc)['ok'], 'Auf Wunsch wird das echte Original geprüft');

// Fälscherrechner von einem fremden Skript öffnen lassen
$r = $ext('forgery_session', ['types' => ['attest', 'rezept', 'gov_ausweis'], 'quality' => 45, 'license' => 'license:crime', 'player' => 'Carl']);
check($r['ok'] && $r['types'] === ['attest'] && str_contains($r['url'], '/forge.php?s='), 'Sitzung: nur fälschbare Arten, für die die Qualität reicht');
check($ext('forgery_result', ['session' => $r['session']]) === ['ok' => true, 'done' => false, 'failed' => false, 'expired' => false], 'Noch nicht gedruckt');
$b = (new Client(TEST_BASE))->post('/forge.php', ['s' => $r['session'], 'f' => '1', 'type' => 'attest', 'p[first_name]' => 'Rosa', 'p[last_name]' => 'Falsch', 'i[name]' => 'Karl Kopie', 'd[purpose]' => 'Arbeitgeber',
    'd[exam_date]' => date('Y-m-d'), 'd[subject]' => 'x', 'd[body]' => 'x', 'action' => 'print']);
$done = $ext('forgery_result', ['session' => $r['session']]);
check($b->has('Druckauftrag gesendet') && $done['done'] === true && $done['quality'] === 45 && strlen($done['metadata']['sams_token']) === 40, 'Nach dem Drucken: Item-Daten für das Skript');
[, $c] = api('forge_result', ['session' => $r['session'], 'license' => 'license:crime']);
check($c['ok'] && $c['info']['id'] === $done['id'], 'document_tablet holt dasselbe Blatt ab');

// Schlüssel von außen: ohne Recht keine Spur von Fälschungen
$int = function (string $action, array $body, string $token) {
    $ch = curl_init(TEST_BASE . '/integration.php?action=' . $action);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $token]]);
    $res = json_decode((string) curl_exec($ch), true) ?: [];
    curl_close($ch);
    return $res;
};
$admin = (new Client(TEST_BASE))->login('admin');
$key = function (string $name, array $scopes) use ($admin): string {
    $admin->post('/index.php?p=integrations', ['action' => 'create', 'name' => $name, 'scopes[]' => $scopes]);
    return (string) $admin->match('/(samsi_[0-9a-f]{48})/');
};
$police = $key('Polizei-Bot', ['events.read', 'documents.read']);
$crime = $key('Crime-Skript', ['events.read', 'forgeries.read', 'forgeries.write']);
$seen = fn(string $t) => (bool) array_filter($int('events', ['since' => $since], $t)['events'] ?? [], fn($e) => $e['event'] === 'forgery.created');
check(!$seen($police) && $int('forgery_create', $doc, $police)['scope'] === 'forgeries.write' && $int('forgery_options', [], $police)['ok'] === false, 'Behörden-Bot sieht keine Fälschungen und legt keine an');
$r = $int('forgery_create', $doc, $crime);
check($seen($crime) && $r['ok'], 'Crime-Schlüssel legt an und bekommt das Ereignis');
$fremd = $ext('forgery_session', ['type' => 'attest', 'quality' => 90]);
check($int('forgery_result', ['session' => $fremd['session']], $crime)['ok'] === false, 'Fremde Sitzungen bleiben verborgen');
check($admin->get('/index.php?p=forgery')->has('Crime-Skript') && !tval("SELECT id FROM audit_log WHERE action LIKE 'forgery.cr%'"), 'Herkunft nur in der Fälschungsübersicht, nicht im Zugriffsprotokoll');
$set('forgery_enabled', '0');

// ------------------------------------------------ Pug Development
$carl = ['citizen_id' => 'char1:pug01', 'first_name' => 'Carl', 'last_name' => 'Knast', 'dob' => '01/02/1990', 'sex' => 'm'];
check(api('pug_prison', ['event' => 'jailed'] + $carl)[1]['ok'] === false && api('game_config', [])[1]['pug'] === ['enabled' => false, 'dispatch' => false, 'prison' => false, 'wanted' => false, 'info' => false, 'duty' => false],
    'Pug-Anbindung ist aus, bis man sie einschaltet');
$set('ingame_pug', '1');
$g = api('game_config', [])[1]['pug'];
check($g['enabled'] && $g['dispatch'] && $g['prison'] && $g['info'] && $g['duty'] === false, 'Eingeschaltet: Dienstübernahme bleibt eigene Entscheidung');
$r = api('pug_prison', ['event' => 'jailed', 'months' => 25, 'charges' => ['Raub', 'Flucht']] + $carl)[1];
$cu = trow("SELECT * FROM custody WHERE citizen_id = 'char1:pug01'");
$pid = (int) tval("SELECT id FROM patients WHERE citizen_id = 'char1:pug01' AND faction_id = ?", [$pd]);
check($r['ok'] && (int) $cu['faction_id'] === $pd && (int) $cu['jail_units'] === 25 && $cu['status'] === 'in' && $cu['reason'] === 'Raub, Flucht' && (bool) tval("SELECT 1 FROM entries WHERE patient_id = ? AND type = 'Festnahme'", [$pid]),
    'Haftantritt steht im Haftbuch und in der Akte');
$r = api('pug_prison', ['event' => 'jailed', 'months' => 25] + $carl)[1];
check($r['repeated'] === true && (int) tval("SELECT COUNT(*) FROM custody WHERE citizen_id = 'char1:pug01'") === 1 && (int) tval('SELECT COUNT(*) FROM entries WHERE patient_id = ?', [$pid]) === 1, 'Erneute Meldung (Wiederverbinden) erzeugt nichts doppelt');
api('pug_prison', ['event' => 'escaped'] + $carl);
$w = trow("SELECT * FROM wanted WHERE citizen_id = 'char1:pug01'");
check($w && $w['status'] === 'open' && (int) $w['faction_id'] === $pd && tval("SELECT release_note FROM custody WHERE citizen_id = 'char1:pug01'") === 'ausgebrochen', 'Ausbruch: Haft beendet, Fahndung ausgeschrieben');
api('pug_prison', ['event' => 'jailed', 'months' => 30] + $carl);
check(tval('SELECT status FROM wanted WHERE id = ?', [$w['id']]) === 'closed', 'Wieder in Haft: Fahndung erledigt');
api('pug_prison', ['event' => 'released', 'reason' => 'time served', 'citizen_id' => 'char1:pug01']);
check(!tval("SELECT 1 FROM custody WHERE citizen_id = 'char1:pug01' AND status = 'in'") && (bool) tval("SELECT 1 FROM entries WHERE patient_id = ? AND title = 'Haftentlassung' AND content LIKE '%time served%'", [$pid]), 'Entlassung, auch wenn der Spieler offline ist');
check($admin->get('/index.php?p=settings')->has('Pug Development anbinden') && $admin->has('Medic-Skript anbinden'), 'Schalter in den Einstellungen');
$set('ingame_pug', '0');

// ------------------------------------------------ Medic-Skripte
$pat = ['citizen_id' => 'char1:medic1', 'first_name' => 'Mia', 'last_name' => 'Verletzt'];
[, $login] = api('tablet_login', ['username' => 'nfs', 'password' => 'TestPasswort123', 'license' => 'license:medic', 'player' => 'Nina']);
check(api('sky_death', $pat + ['dead' => true, 'via' => 'Pug Ambulance Job'])[1]['ok'] === false, 'Medic-Anbindung ist aus, bis man sie einschaltet');
$set('ingame_medic', '1');
$r = api('sky_death', $pat + ['dead' => true, 'via' => 'Pug Ambulance Job', 'medic_token' => $login['token']])[1];
check($r['ok'] && $r['entries'] === 1 && (bool) tval("SELECT 1 FROM entries WHERE title = 'Bewusstlos / Todeszustand (Pug Ambulance Job)'"), 'Zusammenbruch aus Pug Ambulance Job in der Akte');
check(api('sky_death', $pat + ['dead' => true])[1]['ok'] === false, 'Sky bleibt davon unberührt aus');
$r = api('ext', ['call' => 'entry_create', 'token' => $login['token'], 'params' => $pat + ['faction' => 1, 'title' => 'Wundversorgung (Pug Ambulance Job)', 'content' => 'Wunden im Spiel versorgt.', 'type' => 'Behandlung', 'create' => true]])[1];
check($r['ok'] && $r['type'] === 'Behandlung', 'Behandlung im Namen des Medics');
$r = api('sky_medication', $pat + ['token' => $login['token'], 'item' => 'morphine_x', 'via' => 'Pug Ambulance Job'])[1];
check($r['ok'] && (bool) tval("SELECT 1 FROM entries WHERE content LIKE '%(Pug Ambulance Job, Item morphine_x)%'"), 'Medikamentengabe mit Herkunft');
$set('ingame_medic', '0');
