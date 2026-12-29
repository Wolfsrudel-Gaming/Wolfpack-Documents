<?php
// Ausweise: Führerschein legt Lizenz an und verlängert sie, Sperre verhindert die Karte, eigene Arten und Berechtigungen je Fraktion
$admin = (new Client(TEST_BASE))->login('admin');
$make = function (string $kind, string $short) use ($admin): int {
    $id = (int) tval('SELECT id FROM factions WHERE kind = ? ORDER BY id LIMIT 1', [$kind]);
    if (!$id) {
        $admin->get('/index.php?p=factions');
        $admin->post('/index.php?p=factions', ['action' => 'create', 'name' => "Ausweis $kind", 'short' => $short, 'kind' => $kind, 'color' => '#334455']);
        $id = (int) tval('SELECT id FROM factions WHERE short = ?', [$short]);
    }
    return $id;
};
$gov = $make('government', 'IDGOV');
$pd = $make('police', 'IDPD');
$rights = fn(int $fid, string $p) => (int) tval('SELECT COUNT(*) FROM rank_permissions rp JOIN ranks r ON r.id = rp.rank_id WHERE r.faction_id = ? AND rp.permission = ?', [$fid, 'documents.issue.' . $p]);
check($rights($gov, 'gov_ausweis') > 0 && $rights($gov, 'gov_fuehrerschein') > 0 && $rights($gov, 'dienstmarke') > 0, 'Behörde: Ränge dürfen Ausweise ausstellen');
check($rights($pd, 'pd_waffenkarte') > 0 && $rights($pd, 'gov_ausweis') === 0, 'Polizei: Waffenkarte ja, Personalausweis nein');

$admin->post('/index.php?p=factions', ['action' => 'switch', 'faction_id' => (string) $gov]);
texec("INSERT INTO patients (faction_id, first_name, last_name, dob, gender, citizen_id, address, created_at, updated_at) VALUES (?, 'Jonas', 'Müller-Weiß', '1990-04-05', 'm', 'IDT42', 'Vespucci Blvd 1', ?, ?)", [$gov, date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
$pid = (int) tval("SELECT id FROM patients WHERE citizen_id = 'IDT42' AND faction_id = ?", [$gov]);
$issue = function (string $type, array $d, array $more = []) use ($admin, $pid): int {
    $admin->get("/index.php?p=document_new&type=$type&patient=$pid");
    $post = ['type' => $type, 'patient_id' => (string) $pid, 'action' => 'issue', 'sig_mode' => 'live', 'live_signature' => TEST_SIGNATURE] + $more;
    foreach ($d as $k => $v) {
        $post["d[$k]"] = $v;
    }
    $admin->url = '';
    $admin->post("/index.php?p=document_new&type=$type", $post);
    return preg_match('/p=document&id=(\d+)/', $admin->url, $m) ? (int) $m[1] : 0;
};
$until = date('Y-m-d', strtotime('+2 years'));
$id = $issue('gov_fuehrerschein', ['klassen][0' => 'pkw', 'klassen][1' => 'motorrad', 'valid_until' => $until]);
check($id > 0 && $admin->has('idcard front') && $admin->has('idcard back'), 'Führerschein ausgestellt, Karte mit zwei Seiten');
$data = json_decode((string) tval('SELECT data FROM documents WHERE id = ?', [$id]), true);
$lic = trow("SELECT * FROM licenses WHERE faction_id = ? AND citizen_id = 'IDT42'", [$gov]);
check($lic && $lic['number'] === $data['_idno'] && $lic['expires_on'] === $until, 'Führerschein steht mit gleicher Nummer und Ablauf im Lizenzregister');
$until2 = date('Y-m-d', strtotime('+3 years'));
$id2 = $issue('gov_fuehrerschein', ['klassen][0' => 'pkw', 'valid_until' => $until2]);
$data2 = json_decode((string) tval('SELECT data FROM documents WHERE id = ?', [$id2]), true);
check($id2 > 0 && $data2['_idno'] === $data['_idno'] && (int) tval("SELECT COUNT(*) FROM licenses WHERE faction_id = ? AND citizen_id = 'IDT42'", [$gov]) === 1
    && tval('SELECT expires_on FROM licenses WHERE id = ?', [$lic['id']]) === $until2, 'Neue Karte verlängert die Lizenz und behält die Nummer');
texec("UPDATE licenses SET status = 'revoked' WHERE id = ?", [$lic['id']]);
$n = (int) tval('SELECT COUNT(*) FROM documents');
check($issue('gov_fuehrerschein', ['klassen][0' => 'pkw', 'valid_until' => $until2]) === 0 && $admin->has('entzogen') && (int) tval('SELECT COUNT(*) FROM documents') === $n, 'Entzogene Lizenz: keine neue Karte');

// Personalausweis, Reisepass: maschinenlesbare Zeilen mit fester Länge, keine Umlaute
$id = $issue('gov_ausweis', ['nationalitaet' => 'San Andreas', 'valid_until' => $until]);
$text = html_entity_decode(strip_tags((string) preg_replace('/<style.*?<\/style>/s', '', $admin->body)));
check($id > 0 && (tval("SELECT value FROM settings WHERE name = 'doc_region'") === 'us' || str_contains($text, 'MUELLER<WEISS<<JONAS')), 'Personalausweis ausgestellt');
$id = $issue('gov_reisepass', ['nationalitaet' => 'San Andreas', 'passart' => 'Diplomatenpass', 'valid_until' => $until]);
preg_match('/P<XSA[A-Z0-9<]{83}/', html_entity_decode(strip_tags((string) preg_replace('/<style.*?<\/style>/s', '', $admin->body), '')), $m);
check($id > 0 && $admin->has('idcard front pass') && str_starts_with($m[0] ?? '', 'P<XSAMUELLER<WEISS<<JONAS<') && preg_match('/^.{44}P\d{7}[<\d]/', $m[0]), 'Reisepass mit zwei Zeilen zu 44 Zeichen');
[, $r] = api('document_item', ['token' => tval('SELECT view_token FROM documents WHERE id = ?', [$id])]);
check($r['ok'] && $r['card'] === true, 'Im Spiel als drehbare Karte');

// US-Aufbau: „USA“ und Stern, unter 21 Jahren hochkant; keine Europaflagge in beiden Gestaltungen
$region = tval("SELECT value FROM settings WHERE name = 'doc_region'");
$card = function (string $region, string $dob, string $type = 'gov_ausweis', array $more = []) use ($issue, $admin, $pid, $until): bool {
    texec("DELETE FROM settings WHERE name = 'doc_region'");
    texec("INSERT INTO settings (name, value) VALUES ('doc_region', ?)", [$region]);
    texec('UPDATE patients SET dob = ? WHERE id = ?', [$dob, $pid]);
    return $issue($type, ['valid_until' => $until] + $more) > 0 && $admin->has('idcard front');
};
$minor = date('Y-m-d', strtotime('-20 years'));
check($card('us', '1990-04-05') && $admin->has('>USA<') && !$admin->has('idcard front vert') && !$admin->has('UNTER 21'), 'US-Ausweis ab 21: Querformat mit USA-Kennung');
check($card('us', $minor) && $admin->has('idcard front vert') && $admin->has('idcard back vert') && $admin->has('UNTER 21 BIS') && $admin->has(date('m/d/Y', strtotime($minor . ' +21 years'))), 'US-Ausweis unter 21: Hochformat mit Datum');
check($card('us', date('Y-m-d', strtotime('-21 years'))) && !$admin->has('UNTER 21'), 'Am 21. Geburtstag wieder Querformat');
check($card('us', $minor, 'gov_lizenz', ['art' => 'Bootsführerschein']) && !$admin->has('UNTER 21'), 'Hochformat nur bei Personalausweis und Führerschein');
check($card('de', $minor) && !$admin->has('UNTER 21') && $admin->has('id="fl32"') && !$admin->has('#17408f'), 'Deutsche Gestaltung: Staatsflagge statt Sternenkranz');
texec("DELETE FROM settings WHERE name = 'doc_region'");
if (is_string($region)) {
    texec("INSERT INTO settings (name, value) VALUES ('doc_region', ?)", [$region]);
}
texec("UPDATE patients SET dob = '1990-04-05' WHERE id = ?", [$pid]);

// Angaben können keine Auszeichnung in die Karte schleusen
$id = $issue('gov_presse', ['medium' => '<script>alert(1)</script>', 'funktion' => '"><img src=x onerror=alert(1)>', 'valid_until' => $until]);
check($id > 0 && !$admin->has('<script>alert(1)') && !$admin->has('<img src=x'), 'Eingaben werden auf der Karte maskiert');

// Dienstausweis: Berechtigungen passend zur Fraktion
$admin->get('/index.php?p=document_new&type=dienstausweis&employee=1');
check($admin->has('Dienstgebäude') && !$admin->has('OP-Bereich'), 'Dienstausweis der Behörde ohne Klinik-Berechtigungen');
$admin->post('/index.php?p=factions', ['action' => 'switch', 'faction_id' => (string) $pd]);
$admin->get('/index.php?p=document_new&type=dienstausweis&employee=1');
check($admin->has('Waffenkammer') && !$admin->has('OP-Bereich'), 'Dienstausweis der Polizei mit Waffenkammer statt OP-Bereich');
$admin->post('/index.php?p=factions', ['action' => 'switch', 'faction_id' => '1']);
$admin->get('/index.php?p=document_new&type=dienstausweis&employee=1');
check($admin->has('OP-Bereich') && !$admin->has('Waffenkammer'), 'Dienstausweis der Klinik unverändert');
