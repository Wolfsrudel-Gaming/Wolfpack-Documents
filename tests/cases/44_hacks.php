<?php
// Systemeinbruch: vier Stufen, echte Dokumente ohne Spur im Zugriffsprotokoll, internes Protokoll, IT-Forensik mit Weitergabe, Andockstelle
$set = function (string $k, string $v): void {
    texec('DELETE FROM settings WHERE name = ?', [$k]);
    texec('INSERT INTO settings (name, value) VALUES (?, ?)', [$k, $v]);
};
$ext = fn(string $call, array $params = []) => api('ext', ['call' => $call, 'params' => $params])[1];
$pd = (int) tval("SELECT id FROM factions WHERE short = 'LSPD'");
$admin = (new Client(TEST_BASE))->login('admin');
$doj = (int) tval("SELECT id FROM factions WHERE kind = 'justice' ORDER BY id LIMIT 1");
// Frühere Tests haben dem LSPD Module und Rechte weggenommen
$mods = json_decode((string) tval('SELECT modules FROM factions WHERE id = ?', [$pd]), true);
is_array($mods) && texec('UPDATE factions SET modules = ? WHERE id = ?', [json_encode(array_values(array_unique([...$mods, 'forensics']))), $pd]);
$rank = (int) tval("SELECT rank_id FROM users WHERE username = 'officer'");
tval("SELECT 1 FROM rank_permissions WHERE rank_id = ? AND permission = 'forensics.view'", [$rank]) || texec("INSERT INTO rank_permissions (rank_id, permission) VALUES (?, 'forensics.view')", [$rank]);

// ------------------------------------------------------- Aufgaben sind lösbar
check(tapp('foreach (HACK_LEVELS as $l) {
    for ($i = 0; $i < 40; $i++) {
        $f = hack_puzzle_firewall($l["rules"], $l["packets"]);
        $m = hack_puzzle_matrix($l["size"], $l["spare_buffer"]);
        $w = hack_puzzle_matrix($l["size"] - 1, $l["spare_buffer"]);
        $c = hack_puzzle_chain($l["nodes"], $l["states"], $l["spare"]);
        $clicks = array_merge(...array_map(fn($n, $k) => array_fill(0, $n, $k), $c["answer"], array_keys($c["answer"])));
        if (array_keys(array_filter($f["packets"], fn($p) => hack_firewall_passes($f["rules"], $p))) !== [$f["answer"]] || !hack_matrix_solved($m, $m["answer"]) || !hack_matrix_solved($w, $w["answer"])
            || hack_matrix_solved($m, array_slice($m["answer"], 1)) || !hack_chain_solved($c, $clicks) || hack_chain_solved($c, []) || count($clicks) > $c["moves"]) {
            return false;
        }
    }
}
return true;'), 'Alle Aufgaben haben eine Lösung, die Firewall genau eine');
check(tapp('return [hack_code_score("0012", "0101"), hack_code_score("1234", "1234")];') === [[1, 2], [4, 0]], 'Zugangscode: Treffer richtig gezählt');

// ------------------------------------------------------------ ausgeschaltet
$start = fn(array $more = []) => api('hack_start', $more + ['site_id' => (int) tval('SELECT MAX(id) FROM hack_sites'), 'license' => 'license:ghost', 'player' => 'Ghost', 'street' => 'Grove Street', 'originals' => []])[1];
check($start()['ok'] === false && $ext('hack_options')['enabled'] === false && $ext('hack_document', ['type' => 'schreiben'])['ok'] === false && $ext('hack_delete', ['number' => 'x'])['ok'] === false && api('game_config', [])[1]['hack']['enabled'] === false, 'Ab Werk aus, auch über die Andockstelle');
$cop = (new Client(TEST_BASE))->login('officer');
check($cop->get('/index.php?p=hacks')->status === 403 && (new Client(TEST_BASE))->login('chief')->get('/index.php?p=hacks')->status === 403, 'Systemeinbrüche verwaltet nur der Hauptadministrator');
$admin->get('/index.php?p=hacks');
$form = ['action' => 'settings', 'enabled' => '1', 'c[level]' => 'hard', 'c[items]' => 'hack_usb:1', 'c[cooldown]' => '0', 'c[global_cooldown]' => '0', 'c[min_police]' => '0', 'c[alarm_at]' => '50', 'c[access_minutes]' => '10', 'c[max_changes]' => '8', 'c[backdate]' => '30', 'c[trace_delay]' => '0',
    'c[badge]' => '1', 'c[read]' => '1', 'c[create]' => '1', 'c[delete]' => '1', 'c[print]' => '1', 'c[traces]' => '1', 'c[wipe]' => '1'];
foreach (tapp('return array_column(factions(), "id");') as $f) {
    $form["f[$f]"] = '1';
}
foreach (array_diff(tapp('return array_map("strval", array_keys(document_types_all()));'), ['rechnung', 'todesbescheinigung']) as $k) {
    $form["t[$k]"] = '1';
}
$audit = (int) tval('SELECT COUNT(*) FROM audit_log');
$admin->post('/index.php?p=hacks', $form);
$admin->post('/index.php?p=hacks', ['action' => 'site', 'id' => '0', 'name' => 'Serverraum', 'x' => '10,5', 'y' => '20', 'z' => '30', 'heading' => '90', 'prop_model' => 'prop_laptop_lester', 'active' => '1']);
$cfg = json_decode((string) tval("SELECT value FROM settings WHERE name = 'hack_config'"), true);
check(array_diff(['rechnung', 'todesbescheinigung'], $cfg['blocked_types']) === [] && count($cfg['blocked_types']) === 2 && $cfg['blocked_factions'] === [] && $cfg['level'] === 'hard' && (int) tval('SELECT COUNT(*) FROM audit_log') === $audit, 'Einstellungen gespeichert, nur im internen Protokoll');
$r = api('game_config', [])[1]['hack'];
check($r['enabled'] && $r['sites'][0]['x'] === 10.5 && $r['items'] === [['item' => 'hack_usb', 'count' => 1]] && !isset($r['cooldown']), 'Hacking-PC steht in der Konfiguration des Spielservers');

// ----------------------------------------------------------- Dienstausweis
check(str_contains($start()['error'], 'Dienstausweis'), 'Ohne Dienstausweis kein Zugang');
$copUser = trow("SELECT * FROM users WHERE username = 'officer'");
$badge = function (array $more) use ($pd, $copUser): string {
    $row = $more + ['faction_id' => $pd, 'type' => 'dienstausweis', 'number' => 'DA-' . bin2hex(random_bytes(3)), 'verify_code' => strtoupper(bin2hex(random_bytes(5))), 'view_token' => bin2hex(random_bytes(20)), 'status' => 'valid', 'issued_by' => $copUser['id'], 'issued_at' => date('Y-m-d H:i:s'),
        'data' => json_encode(['_employee' => ['name' => 'Officer Bohne']]), 'patient_snapshot' => '[]', 'issuer_snapshot' => '[]', 'valid_until' => date('Y-m-d', strtotime('+1 year'))];
    texec('INSERT INTO documents (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')', array_values($row));
    return $row['view_token'];
};
check($start(['originals' => [$badge(['status' => 'revoked'])]])['ok'] === false && $start(['originals' => [$badge(['valid_until' => date('Y-m-d', strtotime('-1 day'))])]])['ok'] === false, 'Stornierte und abgelaufene Ausweise zählen nicht');
$token = $badge(['number' => 'DA-ECHT']);
$other = $badge(['number' => 'DA-ANDERE', 'data' => json_encode(['_employee' => ['name' => 'Sergeant Sündenbock']])]);

// ------------------------------------------------------------ vier Stufen
$term = new Client(TEST_BASE);
$state = fn(int $id) => json_decode((string) tval('SELECT state FROM hacks WHERE id = ?', [$id]), true) ?: [];
$solution = function (array $s): string {
    if (isset($s['links'])) {
        $c = [];
        foreach ($s['answer'] as $node => $n) {
            $c = array_merge($c, array_fill(0, $n, $node));
        }
        return implode(',', $c);
    }
    return is_array($s['answer']) ? implode(',', $s['answer']) : (string) $s['answer'];
};
$break = function (string $session, int $id, int $target) use ($term, $state, $solution): void {
    $term->post('/hack.php', ['s' => $session, 'a' => 'target', 'f' => (string) $target]);
    for ($i = 0; $i < 12 && tval('SELECT status FROM hacks WHERE id = ?', [$id]) === 'session'; $i++) {
        $term->post('/hack.php', ['s' => $session, 'a' => 'answer', 'x' => $solution($state($id))]);
    }
};
$counts = fn() => [(int) tval('SELECT COUNT(*) FROM audit_log'), (int) tval("SELECT COUNT(*) FROM notifications WHERE kind <> 'forensics'"), (int) tval('SELECT COUNT(*) FROM discord_queue')];
$quiet = $counts();
$r = $start(['originals' => [$token]]);
$s = $r['session'];
$id = (int) $r['id'];
$term->get('/hack.php?s=' . $s);
check($r['ok'] && $term->status === 200 && $term->has('Ziel wählen') && substr_count($term->body, 'class="hk-target"') === 1 && (new Client(TEST_BASE))->get('/hack.php?s=' . str_repeat('a', 48))->status === 404, 'Der Ausweis öffnet nur das Netz seiner Behörde');
$term->post('/hack.php', ['s' => $s, 'a' => 'target', 'f' => (string) $doj]);
check((int) tval('SELECT stage FROM hacks WHERE id = ?', [$id]) === 0, 'Andere Behörden bleiben zu');
$term->post('/hack.php', ['s' => $s, 'a' => 'target', 'f' => (string) $pd]);
$st = $state($id);
check($term->has('Firewall') && $term->has('ERLAUBEN') && $term->has('Rückverfolgung</span>') && !$term->has('kein Ziel') && !$term->has('&quot;answer'), 'Stufe 1 wird gezeigt, ohne die Lösung zu verraten');
$term->post('/hack.php', ['s' => $s, 'a' => 'answer', 'x' => (string) (($st['answer'] + 1) % count($st['packets']))]);
$h = trow('SELECT * FROM hacks WHERE id = ?', [$id]);
check((int) $h['mistakes'] === 1 && (float) $h['trace'] >= 8 && $state($id) != $st && $term->has('Paket verworfen'), 'Fehler treibt die Rückverfolgung und tauscht die Aufgabe');
$term->post('/hack.php', ['s' => $s, 'a' => 'newdoc', 'type' => 'schreiben']);
$term->get('/hack.php?s=' . $s . '&v=records&q=a');
check(!$term->has('Akten suchen') && tval('SELECT status FROM hacks WHERE id = ?', [$id]) === 'session', 'Vor der letzten Stufe kommt niemand ins System');
$seen = [];
for ($i = 0; $i < 12 && tval('SELECT status FROM hacks WHERE id = ?', [$id]) === 'session'; $i++) {
    $stage = (int) tval('SELECT stage FROM hacks WHERE id = ?', [$id]);
    $x = $state($id);
    if ($stage === 2 && !$x['tries']) {
        $term->post('/hack.php', ['s' => $s, 'a' => 'answer', 'x' => strtr($x['answer'], '01234567', '12345670')]);
        $seen['tries'] = count($state($id)['tries']) === 1 && $term->has('Versuch 2 von');
    }
    $term->post('/hack.php', ['s' => $s, 'a' => 'answer', 'x' => $solution($state($id))]);
    $seen[$stage] = true;
}
check(array_keys($seen) === [1, 'tries', 2, 3, 4] && $seen['tries'] && $term->has('Du bist im System') && $term->has('Akten suchen'), 'Alle vier Stufen gelöst, Zugriff auf das System');

// ------------------------------------------------- umsehen, anlegen, löschen
texec("INSERT INTO patients (faction_id, first_name, last_name, dob, gender, citizen_id, created_at, updated_at) VALUES (?, 'Vito', 'Verdacht', '1985-02-03', 'm', 'HACK1', ?, ?)", [$pd, date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
$pid = (int) tval("SELECT id FROM patients WHERE citizen_id = 'HACK1' AND faction_id = ?", [$pd]);
foreach ([['Verhör vom Montag', 'Hat gestanden.', 0], ['Zeugenschutz', 'Streng geheim: neue Adresse.', 1]] as [$t, $c, $conf]) {
    texec("INSERT INTO entries (faction_id, patient_id, type, title, content, confidential, occurred_at, created_by, created_at, updated_at) VALUES (?, ?, 'Sonstiges', ?, ?, ?, ?, ?, ?, ?)", [$pd, $pid, $t, $c, $conf, date('Y-m-d H:i:s'), $copUser['id'], date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
}
$foreign = (int) tval('SELECT id FROM patients WHERE faction_id <> ? AND merged_into IS NULL ORDER BY id LIMIT 1', [$pd]);
$term->get('/hack.php?s=' . $s . '&v=records&q=verdacht');
check($term->has('Verdacht'), 'Akten durchsuchen');
$term->get("/hack.php?s=$s&v=record&id=$pid");
check($term->has('Hat gestanden.') && $term->has('Vertraulicher Eintrag') && !$term->has('Streng geheim') && !$term->has('Zeugenschutz'), 'Akte lesen, vertrauliche Einträge bleiben versiegelt');
$term->get("/hack.php?s=$s&v=record&id=$foreign");
check(!$term->has('<h2>Einträge</h2>'), 'Akten anderer Behörden sind nicht erreichbar');
$term->get("/hack.php?s=$s&v=newdoc&r=$pid&type=schreiben");
check($term->has('Ausgestellt von') && $term->has('Im System hinterlegen') && !$term->has('>Rechnung<'), 'Eingabemaske für ein Dokument, gesperrte Arten fehlen');
$plain = tapp('set_faction_context($x[0]); $out = []; foreach (forgery_fields(doc_type("schreiben")) as $f) { if (isset($f["name"]) && !empty($f["required"])) { $out[$f["name"]] = ($f["type"] ?? "") === "date" ? date("Y-m-d") : (isset($f["options"]) ? (string) array_key_first($f["options"]) : "Freispruch erster Klasse"); } } return $out;', [$pd]);
$calm = fn() => texec('UPDATE hacks SET trace = 5 WHERE id = ?', [$id]);
$fields = array_combine(array_map(fn($k) => "d[$k]", array_keys($plain)), array_values($plain));
$term->post('/hack.php', ['s' => $s, 'a' => 'newdoc', 'type' => 'schreiben', 'r' => (string) $pid, 'i' => '0'] + $fields);
check($term->has('Aussteller wählen.'), 'Ohne Aussteller geht es nicht');
$numbers = (int) tval('SELECT COUNT(*) FROM documents');
$term->post('/hack.php', ['s' => $s, 'a' => 'newdoc', 'type' => 'schreiben', 'r' => (string) $pid, 'i' => (string) $copUser['id'], 'date' => date('Y-m-d', strtotime('-3 days'))] + $fields);
$log = trow("SELECT * FROM hack_log WHERE hack_id = ? AND action = 'create_document'", [$id]);
$doc = trow('SELECT * FROM documents WHERE id = ?', [$log['object_id'] ?? 0]);
check($log && $term->has($doc['number']) && $term->has($doc['verify_code']) && (int) tval('SELECT COUNT(*) FROM documents') === $numbers + 1 && str_starts_with($doc['issued_at'], date('Y-m-d', strtotime('-3 days'))) && (int) $doc['issued_by'] === (int) $copUser['id'], 'Dokument hinterlegt: echte Nummer, rückdatiert, angeblich vom Officer');
$v = $ext('verify', ['code' => $doc['verify_code']]);
check($v['found'] === true && $v['number'] === $doc['number'] && (new Client(TEST_BASE))->get('/verify.php?c=' . $doc['verify_code'])->has($doc['number']), 'Echtheitsprüfung: Das Dokument ist so hinterlegt');
$term->post('/hack.php', ['s' => $s, 'a' => 'newentry', 'r' => (string) $pid, 'i' => (string) $copUser['id'], 'type' => 'Sonstiges', 'title' => 'Alibi bestätigt', 'content' => 'War nachweislich im Urlaub.']);
$calm();
$entry = (int) tval("SELECT object_id FROM hack_log WHERE hack_id = ? AND action = 'create_entry'", [$id]);
$cop->get('/index.php?p=patient&id=' . $pid);
check($entry && $cop->has('Alibi bestätigt') && !$cop->has('Systemeinbr') && !$cop->has('ingeschleust'), 'Eintrag steht wie jeder andere in der Akte');
$calm();
$old = (int) tval("SELECT id FROM entries WHERE title = 'Verhör vom Montag'");
$secret = (int) tval("SELECT id FROM entries WHERE title = 'Zeugenschutz'");
$term->post('/hack.php', ['s' => $s, 'a' => 'delentry', 'id' => (string) $secret]);
$term->post('/hack.php', ['s' => $s, 'a' => 'delentry', 'id' => (string) $old]);
check(!trow('SELECT id FROM entries WHERE id = ?', [$old]) && trow('SELECT id FROM entries WHERE id = ?', [$secret]), 'Eintrag gelöscht, versiegelte Einträge nicht');
$term->post('/hack.php', ['s' => $s, 'a' => 'newdoc', 'type' => 'schreiben', 'r' => (string) $pid, 'i' => (string) $copUser['id']] + $fields);
$calm();
$doc2 = trow('SELECT * FROM documents ORDER BY id DESC LIMIT 1');
$calm();
$term->get("/hack.php?s=$s&v=doc&id={$doc2['id']}");
check($term->has('Freispruch erster Klasse') && $term->has('Dokument löschen'), 'Dokument im System ansehen');
$term->post('/hack.php', ['s' => $s, 'a' => 'deldoc', 'id' => (string) $doc2['id']]);
check(!trow('SELECT id FROM documents WHERE id = ?', [$doc2['id']]) && $ext('verify', ['code' => $doc2['verify_code']])['found'] === false, 'Dokument gelöscht: Prüfcode unbekannt');
check($counts() === [$quiet[0] + 1, $quiet[1], $quiet[2]] && tval('SELECT action FROM audit_log ORDER BY id DESC LIMIT 1') === 'patient.view', 'Kein Eintrag im Zugriffsprotokoll, keine Meldung, kein Discord');

// ---------------------------------------------- Spuren verwischen/verschleiern
$calm();
$trace = fn(string $kind) => trow('SELECT * FROM hack_traces WHERE hack_id = ? AND kind = ? ORDER BY id LIMIT 1', [$id, $kind]);
$term->get("/hack.php?s=$s&v=traces");
$device = $trace('device');
check($term->has('DA-ECHT (Officer Bohne)') && $term->has($device['label']) && !$term->has('license:ghost') && $term->has('1 abgewiesene Anmeldungen') && $term->has('Grove Street'), 'Eigene Spuren sichtbar, ohne Lizenz');
$solve = function (int $t, string $mode, int $fails = 0) use ($term, $s, $id, $state, $solution): void {
    $term->post('/hack.php', ['s' => $s, 'a' => $mode, 't' => (string) $t]);
    for ($i = 0; $i < $fails; $i++) {
        $term->post('/hack.php', ['s' => $s, 'a' => 'answer', 'x' => '0']);
    }
    $term->post('/hack.php', ['s' => $s, 'a' => 'answer', 'x' => $solution($state($id))]);
};
$solve((int) $device['id'], 'wipe');
$solve((int) $trace('badge')['id'], 'mask');
$solve((int) $trace('connect')['id'], 'mask', 1);
$solve((int) $trace('miss')['id'], 'wipe', 1);
$b = $trace('badge');
check($trace('device')['state'] === 'wiped' && $b['state'] === 'masked' && !str_contains($b['shown'], 'DA-ECHT') && $trace('miss')['state'] === 'wiped' && (int) $trace('connect')['fails'] === 1, 'Spuren verwischt und verschleiert');
check((int) tval("SELECT COUNT(*) FROM hack_log WHERE hack_id = ? AND action IN ('wipe', 'mask')", [$id]) === 4, 'Das interne Protokoll hält auch das fest');

// ------------------------------------------------------------------ Ende
$since = $ext('events', ['since' => -1])['last_id'];
$r = api('hack_status', ['session' => $s, 'license' => 'license:ghost'])[1];
check($r['open'] && !isset($r['documents']) && api('hack_close', ['session' => $s, 'license' => 'license:fremd'])[1]['ok'] === false, 'Stand nur für den eigenen Spieler');
$r = api('hack_close', ['session' => $s, 'license' => 'license:ghost'])[1];
check(!$r['open'] && $r['status'] === 'done' && count($r['prints']) === 1 && $r['documents'][0]['number'] === $doc['number'] && count($r['deleted']) === 2, 'Trennen: Ausdruck des Dokuments für den Spieler');
$term->post('/hack.php', ['s' => $s, 'a' => 'newentry', 'r' => (string) $pid, 'i' => (string) $copUser['id'], 'title' => 'Zu spät', 'content' => 'x']);
check($term->has('Verbindung getrennt') && !tval("SELECT id FROM entries WHERE title = 'Zu spät'"), 'Danach geht nichts mehr');
$ev = array_column($ext('events', ['since' => $since])['events'], null, 'event');
check(($ev['hack.finished']['data']['id'] ?? 0) === $id && !isset($ev['document.issued']), 'Ereignis hack.finished nur für den Spielserver');

// ------------------------------------------------------------- IT-Forensik
$inc = (string) tval('SELECT incident FROM hacks WHERE id = ?', [$id]);
check((bool) preg_match('/^ITF-\d{4}-\d{4}$/', $inc) && $cop->get('/index.php?p=forensics')->status === 200 && !$cop->has($inc) && $cop->get("/index.php?p=forensics&id=$id")->status === 404, 'Vorfall hat eine Nummer, die Polizei sieht ihn noch nicht');
$judge = $admin;
$judge->post('/index.php?p=factions', ['action' => 'switch', 'faction_id' => (string) $doj]);
$judge->get('/index.php?p=forensics');
check($judge->has($inc), 'Die Justiz sieht den Vorfall');
$judge->get("/index.php?p=forensics&id=$id");
check($judge->has('Zeile fehlt') && $judge->has('weicht ab') && $judge->has($b['shown']) && !$judge->has('DA-ECHT') && !$judge->has($device['label']) && !$judge->has('Ghost') && !$judge->has('license:'), 'Sauber Verwischtes fehlt spurlos, Unsauberes fällt auf, kein Spielername');
check($judge->has('Dokument ' . $doc['number'] . ' angelegt') && $judge->has($copUser['name']) && $judge->has('Dokument ' . $doc2['number'] . ' gelöscht'), 'Übrige Spuren nennen Dokumente und Kennung');
$judge->post("/index.php?p=forensics&id=$id", ['action' => 'share', 'to[]' => (string) $pd, 'note' => 'Bitte Officer Bohne befragen.']);
check((int) tval('SELECT COUNT(*) FROM hack_shares WHERE hack_id = ? AND faction_id = ?', [$id, $pd]) === 1 && tval("SELECT COUNT(*) FROM audit_log WHERE action = 'forensics.share'") > 0, 'Weitergabe an das LSPD');
$cop->get("/index.php?p=forensics&id=$id");
check($cop->status === 200 && $cop->has('Bitte Officer Bohne befragen.') && $cop->has('Zeile fehlt') && !$cop->has('An die Polizei weitergeben') && !$cop->has('Ghost'), 'Das LSPD sieht den Vorfall mit Hinweis');
$medic = (new Client(TEST_BASE))->login('nfs')->get('/index.php?p=forensics');
check(in_array($medic->status, [403, 404], true), 'Der Rettungsdienst hat keine IT-Forensik');
$judge->post("/index.php?p=forensics&id=$id", ['action' => 'unshare', 'faction' => (string) $pd]);
check($cop->get("/index.php?p=forensics&id=$id")->status === 404, 'Weitergabe zurückgenommen');

// -------------------------------------------- internes Protokoll, rückgängig
$admin->get('/index.php?p=hacks');
check($admin->has('Ghost') && $admin->has($inc), 'Übersicht für den Hauptadministrator');
$admin->get('/index.php?p=hacks&q=' . $doc['verify_code']);
check($admin->has($doc['number']) && $admin->has('Dokument eingeschleust') && $admin->has('Ghost'), 'Suche nach dem Prüfcode findet den Einbruch');
check($admin->get('/index.php?p=hacks&q=GIBTESNICHT')->has('ganz normal ausgestellt'), 'Suche ohne Treffer');
$admin->get("/index.php?p=hacks&id=$id");
check($admin->has('license:ghost') && $admin->has('Verhör vom Montag') && $admin->has($device['label']) && $admin->has('spurlos entfernt'), 'Ablauf mit Spieler, Lizenz und wahren Spuren');
$admin->post('/index.php?p=factions', ['action' => 'switch', 'faction_id' => (string) $pd]);
$admin->get('/index.php?p=document&id=' . $doc['id']);
$marked = $admin->has('Eingeschleust über einen Systemeinbruch');
$cop->get('/index.php?p=document&id=' . $doc['id']);
check($marked && $cop->status === 200 && !$cop->has('Eingeschleust'), 'Hinweis am Dokument nur für den Hauptadministrator');
$undo = function (string $action, int $object) use ($admin, $id): void {
    $admin->post("/index.php?p=hacks&id=$id", ['action' => 'undo', 'log' => (string) tval('SELECT id FROM hack_log WHERE hack_id = ? AND action = ? AND object_id = ?', [$id, $action, $object])]);
};
$base = preg_replace('/\d+$/', '', $doc2['number']);
check(tapp('set_faction_context($x[0]); return hack_reserved_number($x[1]);', [$pd, $base]) === (int) substr($doc2['number'], strlen($base)), 'Die Nummer eines gelöschten Dokuments wird nicht neu vergeben');
$undo('delete_document', (int) $doc2['id']);
$undo('delete_entry', $old);
check($ext('verify', ['code' => $doc2['verify_code']])['found'] === true && tval('SELECT content FROM entries WHERE id = ?', [$old]) === 'Hat gestanden.', 'Gelöschtes wiederhergestellt');
$undo('create_document', (int) $doc['id']);
$undo('create_entry', $entry);
check($ext('verify', ['code' => $doc['verify_code']])['found'] === false && !trow('SELECT id FROM entries WHERE id = ?', [$entry]), 'Eingeschleustes entfernt');

$admin->post('/index.php?p=factions', ['action' => 'switch', 'faction_id' => (string) $doj]);

// ------------------------------------------------ Alarm und Rückverfolgung
$tips = fn() => (int) tval("SELECT COUNT(*) FROM notifications WHERE title LIKE '%Cyber-Angriff%'");
$r = $start(['originals' => [$token]]);
$id2 = (int) $r['id'];
$term->post('/hack.php', ['s' => $r['session'], 'a' => 'target', 'f' => (string) $pd]);
texec('UPDATE hacks SET trace_at = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - 11 * 60), $id2]);
$st = api('hack_status', ['session' => $r['session'], 'license' => 'license:ghost'])[1];
$one = $tips();
check($st['open'] && $st['alarm'] === 1 && $one > 0 && $tips() === $one, 'Ab 50 % Alarm an die Polizei');
texec('UPDATE hacks SET trace_at = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - 40 * 60), $id2]);
$st = api('hack_status', ['session' => $r['session'], 'license' => 'license:ghost'])[1];
check(!$st['open'] && $st['status'] === 'traced' && $st['alarm'] === 2 && $st['prints'] === [] && $tips() > $one, 'Bei 100 % ist der Anschluss ermittelt');
$judge->get("/index.php?p=forensics&id=$id2");
check($judge->has('Anschluss ermittelt') && $judge->has($device['label']) && (int) tval("SELECT COUNT(*) FROM hack_traces WHERE hack_id = ? AND kind = 'locate' AND fixed = 1", [$id2]) === 1, 'Rückverfolgung bleibt als feste Spur');
$set('hack_config', json_encode(['cooldown' => 5] + $cfg));
check(str_contains($start(['originals' => [$token]])['error'], 'Sperrliste') && $start(['originals' => [$token], 'license' => 'license:neu'])['ok'] === true, 'Abklingzeit je Person');
$set('hack_config', json_encode(['global_cooldown' => 5] + $cfg));
check(str_contains($start(['originals' => [$token], 'license' => 'license:neu'])['error'], 'abgeriegelt'), 'Nach einem Einbruch ist das Netz für alle gesperrt');
$set('hack_config', json_encode(['trace_delay' => 60] + $cfg));
check($judge->get("/index.php?p=forensics&id=$id2")->has('Auswertung der Protokolle läuft') && !$judge->has('Anschluss ermittelt'), 'Spuren erst nach der Auswertungszeit');
$set('hack_config', json_encode($cfg));

// ------------------------------------------------------------ Andockstelle
$o = $ext('hack_options', ['type' => 'schreiben']);
check($o['enabled'] && $o['fields'] && !in_array('rechnung', array_column($ext('hack_options')['types'], 'type'), true), 'Ziele, Arten und Felder abfragen');
$r = $ext('hack_document', ['type' => 'schreiben', 'faction' => 'LSPD', 'license' => 'license:script', 'player' => 'Skripter', 'person' => ['first_name' => 'Nina', 'last_name' => 'Neu', 'dob' => '01/02/1990', 'citizen_id' => 'char9:x'], 'fields' => $plain]);
$hid = (int) tval("SELECT hack_id FROM hack_log WHERE object_type = 'document' AND object_id = ? AND action = 'create_document'", [$r['id'] ?? 0]);
check($r['ok'] && $ext('verify', ['code' => $r['verify_code']])['found'] === true && $r['issuer'] !== '' && $r['metadata']['sams_token'] !== '' && tval('SELECT player FROM hacks WHERE id = ?', [$hid]) === 'Skripter' && tval('SELECT incident FROM hacks WHERE id = ?', [$hid]) !== '', 'Crime-Skript hinterlegt ein echtes Dokument');
check((int) tval("SELECT COUNT(*) FROM hack_log WHERE hack_id = ? AND action = 'create_record'", [$hid]) === 1, 'Neue Akte steht im Protokoll');
$e = $ext('hack_entry', ['faction' => 'LSPD', 'person' => ['citizen_id' => 'char9:x'], 'title' => 'Hinweis', 'content' => 'Unauffällig.', 'traces' => false]);
$hid = (int) tval("SELECT hack_id FROM hack_log WHERE object_type = 'entry' AND object_id = ? AND action = 'create_entry'", [$e['entry_id'] ?? 0]);
check($e['ok'] && (int) tval('SELECT COUNT(*) FROM hack_traces WHERE hack_id = ?', [$hid]) === 0 && tval('SELECT incident FROM hacks WHERE id = ?', [$hid]) === '', 'Eintrag ohne Spuren (traces = false), intern trotzdem festgehalten');
check($ext('hack_delete', ['number' => $r['number']])['ok'] && $ext('hack_delete', ['entry_id' => $e['entry_id']])['ok'] && $ext('hack_delete', ['number' => 'GIBTESNICHT'])['ok'] === false && $ext('verify', ['code' => $r['verify_code']])['found'] === false, 'Löschen über die Andockstelle');
check($ext('hack_document', ['type' => 'rechnung', 'faction' => 'LSPD'])['ok'] === false && $ext('hack_document', ['type' => 'schreiben', 'faction' => 'LSPD', 'person' => ['record_id' => $pid], 'fields' => []])['ok'] === false && (int) tval("SELECT COUNT(*) FROM hacks h WHERE status = 'script' AND NOT EXISTS (SELECT 1 FROM hack_log l WHERE l.hack_id = h.id)") === 0, 'Gesperrte Arten und fehlende Felder: nichts bleibt liegen');
$x = $ext('hack_session', ['faction' => 'LSPD', 'level' => 'extreme', 'license' => 'license:x', 'player' => 'X']);
$break($x['session'], (int) $x['id'], $pd);
check($x['ok'] && tval('SELECT level FROM hacks WHERE id = ?', [$x['id']]) === 'extreme' && tval('SELECT status FROM hacks WHERE id = ?', [$x['id']]) === 'access' && $ext('hack_result', ['session' => $x['session']])['open'] === true, 'Terminal für ein eigenes Skript, höchste Schwierigkeit lösbar');
$set('hack_enabled', '0');
check($start(['originals' => [$token]])['ok'] === false && $ext('hack_session')['ok'] === false && $judge->get('/index.php?p=forensics')->has($inc), 'Ausgeschaltet: keine Einbrüche mehr, alte Vorfälle bleiben lesbar');
