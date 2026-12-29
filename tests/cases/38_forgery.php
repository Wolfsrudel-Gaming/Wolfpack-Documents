<?php
// Dokumentenfälschung: aus bis zur Freischaltung, Schwierigkeitsstufen je Dokumentart, Hürden (Original), Fälscherrechner, Echtheitsprüfung schlägt fehl, Mängel je Qualität
$set = function (string $k, string $v): void {
    texec('DELETE FROM settings WHERE name = ?', [$k]);
    texec('INSERT INTO settings (name, value) VALUES (?, ?)', [$k, $v]);
};
[, $cfg] = api('game_config', []);
check(($cfg['forgery']['enabled'] ?? null) === false, 'Fälschungen standardmäßig aus');
[, $r] = api('forge_start', ['site_id' => 1, 'quality' => 90, 'originals' => [], 'license' => 'license:crook', 'player' => 'Carl']);
check($r['ok'] === false, 'Ohne Freischaltung kein Fälscherrechner');

$admin = (new Client(TEST_BASE))->login('admin');
$admin->get('/index.php?p=factions');
$admin->post('/index.php?p=factions', ['action' => 'switch', 'faction_id' => '1']);
$admin->get('/index.php?p=forgery');
check($admin->status === 200 && $admin->has('Schwierigkeitsstufen') && $admin->has('Was ist wie schwer?'), 'Adminseite Fälschungen');
check((new Client(TEST_BASE))->login('arzt')->get('/index.php?p=forgery')->status === 403, 'Nur für den Hauptadministrator');
// Vor 1.45 gab es einen Satz Hürden für alles: gilt als „Mittel“ weiter, die gewählten Arten bekommen vorgeschlagene Stufen
foreach (['forgery_enabled' => '1', 'forgery_checks' => '9', 'forgery_materials' => 'altes_papier:3', 'forgery_types' => 'attest,schreiben,gov_ausweis,rezept'] as $k => $v) {
    $set($k, $v);
}
[, $cfg] = api('game_config', []);
$old = array_column($cfg['forgery']['levels'], null, 'key');
check(array_keys($old) === ['easy', 'medium', 'hard', 'extreme'] && $old['medium']['checks'] === 9 && $old['medium']['materials'][0]['item'] === 'altes_papier' && $old['easy']['checks'] === 2
    && $old['extreme']['checks'] > $old['hard']['checks'] && $old['extreme']['duration'] > $old['hard']['duration'], 'Bisherige Einstellungen gelten als „Mittel“ weiter, ein Ausweis ist am schwersten');
texec("DELETE FROM settings WHERE name IN ('forgery_checks', 'forgery_materials', 'forgery_types')");
$settings = ['action' => 'settings', 'enabled' => '1', 'lv[medium][materials]' => 'forgery_paper:2, forgery_ink', 'lv[medium][original]' => '1', 'lv[medium][duration]' => '60', 'lv[medium][cooldown]' => '30',
    'lv[medium][checks]' => '4', 'lv[medium][difficulty]' => 'hard', 'lv[medium][alert]' => '100', 'lv[extreme][max_quality]' => '80', 'lv[extreme][min_quality]' => '50', 'lv[extreme][original]' => '0', 'lv[hard][original]' => '1', 'lv[hard][min_quality]' => '30',
    'tl[attest]' => 'medium', 'tl[au]' => 'medium', 'tl[schreiben]' => 'easy', 'tl[rezept]' => 'hard', 'tl[dienstausweis]' => 'extreme', 'tl[gov_ausweis]' => 'extreme', 'tl[tauglichkeit]' => ''];
$admin->post('/index.php?p=forgery', $settings);
$admin->post('/index.php?p=forgery', ['action' => 'site', 'name' => 'Keller Grove Street', 'x' => '105.2', 'y' => '-1940.5', 'z' => '20.8', 'heading' => '45', 'prop_model' => 'prop_laptop_01a', 'active' => '1']);
$site = trow("SELECT * FROM forgery_sites WHERE name = 'Keller Grove Street'");
[, $cfg] = api('game_config', []);
$fc = $cfg['forgery'];
check($fc['enabled'] === true && $fc['sites'][0]['id'] === (int) $site['id'] && $fc['materials'] === [['item' => 'forgery_paper', 'count' => 2], ['item' => 'forgery_ink', 'count' => 1]]
    && $fc['original'] === true && $fc['difficulty'] === 'hard' && $fc['checks'] === 4, 'Werkstatt und Hürden gehen an den Spielserver (flach für die alte Resource)');
$lv = array_column($fc['levels'], null, 'key');
check(count($lv) === 4 && $lv['easy']['original'] === false && $lv['extreme']['difficulty'] === 'extreme' && $lv['extreme']['materials'][0]['item'] === 'forgery_card', 'Stufen mit eigenen Hürden gehen an den Spielserver');

// Ohne echtes Original keine Vorlage
[, $r] = api('forge_start', ['site_id' => $site['id'], 'quality' => 92, 'originals' => [str_repeat('a', 40)], 'license' => 'license:crook', 'player' => 'Carl']);
check($r['ok'] === false && str_contains($r['error'], 'Original'), 'Ohne echtes Original keine Fälschung');
$orig = trow("SELECT * FROM documents WHERE type = 'attest' AND status = 'valid' ORDER BY id LIMIT 1");
[, $r] = api('forge_start', ['site_id' => $site['id'], 'quality' => 92, 'originals' => [$orig['view_token']], 'license' => 'license:crook', 'player' => 'Carl']);
check($r['ok'] === true && str_contains($r['url'], '/forge.php?s='), 'Mit echtem Attest als Vorlage: Fälscherrechner');
$s = $r['session'];

$b = new Client(TEST_BASE);
$b->get('/forge.php?s=' . $s);
check($b->status === 200 && $b->has('Behörde') && !$b->has('Max Mandant'), 'Fälscherrechner ohne echte Daten');
$b->get('/forge.php?s=' . $s . '&f=1&type=attest');
check($b->has('Zur Vorlage bei') && !$b->has('value="au"') && !$b->has('value="schreiben"'), 'Nur Dokumentarten mit Original als Vorlage');
$post = ['s' => $s, 'f' => '1', 'type' => 'attest', 'p[first_name]' => 'Carl', 'p[last_name]' => 'Crook', 'p[dob]' => '1990-01-01', 'p[citizen_id]' => 'char1:crook',
    'i[title]' => 'Dr.', 'i[name]' => 'Frank Fake', 'i[rank_name]' => 'Oberarzt', 'd[purpose]' => 'Arbeitgeber', 'd[exam_date]' => date('Y-m-d'), 'd[subject]' => 'Ärztliches Attest',
    'd[body]' => 'Herr Crook ist arbeitsunfähig.'];
$b->post('/forge.php', $post + ['action' => 'preview']);
check($b->has('Frank Fake') && $b->has('Herr Crook ist arbeitsunfähig') && $b->has('class="forged"'), 'Vorschau sieht aus wie ein echtes Attest');
[, $r] = api('forge_result', ['session' => $s, 'license' => 'license:crook']);
check($r['ok'] === false, 'Vor dem Drucken kein Item');
$b->post('/forge.php', $post + ['action' => 'print']);
check($b->has('forgeDone') && $b->has('Druckauftrag gesendet'), 'Druck abgeschickt');
[, $r] = api('forge_result', ['session' => $s, 'license' => 'license:other']);
check($r['ok'] === false, 'Nur der Fälscher selbst bekommt das Blatt');
[, $r] = api('forge_result', ['session' => $s, 'license' => 'license:crook']);
$meta = $r['metadata'] ?? [];
check($r['ok'] === true && str_starts_with($meta['label'], 'Attest') && strlen($meta['sams_token']) === 40, 'Dokument-Item wie ein echter Ausdruck');
$fg = trow('SELECT * FROM forgeries WHERE view_token = ?', [$meta['sams_token']]);
check($fg && !tval('SELECT id FROM documents WHERE verify_code = ? OR view_token = ?', [$fg['verify_code'], $fg['view_token']]), 'Fälschung steht nicht in den Dokumenten');

// Ansehen und prüfen
$v = (new Client(TEST_BASE))->get('/doc.php?flat=1&t=' . $meta['sams_token']);
check($v->status === 200 && $v->has('Frank Fake') && $v->has(chunk_split($fg['verify_code'], 4, ' ')) && $v->has('df-micro'), 'Gute Fälschung: sieht echt aus, mit Mikroschrift');
[, $di] = api('document_item', ['token' => $meta['sams_token']]);
check($di['ok'] === true && $di['revoked'] === false && $di['signing'] === null, 'Im Spiel wie ein echtes Blatt ansehbar');
$chk = (new Client(TEST_BASE))->get('/verify.php?c=' . $fg['verify_code']);
check($chk->has('Kein Dokument gefunden') && $chk->has('Fälschung'), 'Echtheitsprüfung schlägt fehl');
[, $r] = api('verify', ['code' => $fg['verify_code']]);
check($r['found'] === false && (int) tval('SELECT checked_count FROM forgeries WHERE id = ?', [$fg['id']]) === 2, 'Prüfungen werden still mitgezählt');
check((new Client(TEST_BASE))->get('/doc.php?flat=1&t=' . $orig['view_token'])->has('df-micro'), 'Echte Dokumente tragen das Sicherheitsmerkmal');
check((new Client(TEST_BASE))->get('/forge.php?s=' . $s)->has('Druckauftrag gesendet'), 'Sitzung nach dem Druck verbraucht');

// Schlechte Fälschung: sichtbare Mängel
[, $r] = api('forge_start', ['site_id' => $site['id'], 'quality' => 20, 'originals' => [$orig['view_token']], 'license' => 'license:crook', 'player' => 'Carl']);
$b->post('/forge.php', ['s' => $r['session']] + array_diff_key($post, ['s' => 1]) + ['action' => 'preview']);
$b->post('/forge.php', ['s' => $r['session']] + array_diff_key($post, ['s' => 1]) + ['action' => 'print']);
[, $r2] = api('forge_result', ['session' => $r['session'], 'license' => 'license:crook']);
$v = (new Client(TEST_BASE))->get('/doc.php?flat=1&t=' . $r2['metadata']['sams_token']);
check($v->has('forged q-low') && !$v->has('df-micro'), 'Schlechte Fälschung: ohne Mikroschrift, mit Mängeln');

// Alarm und Übersicht
texec("DELETE FROM notifications WHERE kind = 'wanted'");
[, $r] = api('forge_alert', ['street' => 'Grove Street']);
check($r['notified'] >= 1 && (bool) tval("SELECT 1 FROM notifications WHERE kind = 'wanted' AND title LIKE '%Grove Street%'"), 'Anonymer Hinweis an die Polizei');
$admin->get('/index.php?p=forgery');
check($admin->has($fg['verify_code']) && $admin->has('Keller Grove Street') && $admin->has('Carl'), 'Übersicht der Fälschungen für die Administration');
if ($shot = getenv('SAMS_SHOT_DIR')) {
    [, $r3] = api('forge_start', ['site_id' => $site['id'], 'quality' => 95, 'originals' => [$orig['view_token']], 'license' => 'license:crook', 'player' => 'Carl']);
    $b->post('/forge.php', ['s' => $r3['session']] + array_diff_key($post, ['s' => 1]) + ['action' => 'preview']);
    $js = "const {chromium}=require('/opt/node22/lib/node_modules/playwright');(async()=>{const b=await chromium.launch();const p=await b.newPage({viewport:{width:1280,height:800}});"
        . "await p.goto('" . TEST_BASE . "/forge.php?s=" . $r3['session'] . "');await p.screenshot({path:'$shot/forge_ui.png'});"
        . "await p.goto('" . TEST_BASE . "/doc.php?flat=1&t=" . $meta['sams_token'] . "');await p.waitForTimeout(300);await p.screenshot({path:'$shot/forge_good.png',fullPage:true});"
        . "await p.goto('" . TEST_BASE . "/doc.php?flat=1&t=" . $r2['metadata']['sams_token'] . "');await p.waitForTimeout(300);await p.screenshot({path:'$shot/forge_bad.png',fullPage:true});"
        . "await p.goto('" . TEST_BASE . "/verify.php?c=" . $fg['verify_code'] . "');await p.screenshot({path:'$shot/forge_verify.png'});await b.close();})();";
    file_put_contents("$shot/forge.js", $js);
    exec('node ' . escapeshellarg("$shot/forge.js") . ' 2>&1', $fo);
    echo implode("\n", $fo);
}

// Stufen: nur Dokumente der gewählten Stufe, Mindest- und Höchstqualität
$start = fn(string $level, int $quality, array $orig = []) => api('forge_start', ['site_id' => $site['id'], 'level' => $level, 'quality' => $quality, 'originals' => $orig, 'license' => 'license:crook', 'player' => 'Carl'])[1];
$types = fn(array $r) => json_decode((string) tval('SELECT allowed_types FROM forgeries WHERE session_hash = ?', [hash('sha256', $r['session'] ?? '')]), true);
$r = $start('easy', 40);
check($r['ok'] && $types($r) === ['schreiben'], 'Stufe „Einfach“: nur das Schreiben, ohne Original');
$r = $start('hard', 20, [$orig['view_token']]);
check($r['ok'] === false && str_contains($r['error'], 'misslungen'), 'Unter der Mindestqualität misslingt der Druck');
$r = $start('hard', 90, [$orig['view_token']]);
check($r['ok'] === false && str_contains($r['error'], 'Original'), 'Ein Attest ist keine Vorlage für ein Rezept');
check($start('gibtsnicht', 90)['ok'] === false, 'Unbekannte Stufe');
$r = $start('extreme', 45);
check($r['ok'] === false, 'Ausweis: 45 % reichen nicht');
$r = $start('extreme', 100);
check($r['ok'] && !array_diff(['dienstausweis', 'gov_ausweis'], $types($r)) && !in_array('schreiben', $types($r), true)
    && (int) tval('SELECT quality FROM forgeries WHERE session_hash = ?', [hash('sha256', $r['session'])]) === 80, 'Ausweise: eigene Stufe, Qualität gedeckelt');

// Dienstausweis nennt die Inhaberin statt einer Person aus der Kartei
$b->get('/forge.php?s=' . $r['session'] . '&f=1&type=dienstausweis');
check($b->has('Inhaber/in') && !$b->has('name="p[first_name]"') && $b->has('Foto (Bildadresse)') && !$b->has('Foto hochladen'), 'Dienstausweis: Abschnitt Inhaber/in, Foto über Adresse');
$card = ['s' => $r['session'], 'f' => '1', 'type' => 'dienstausweis', 'h[name]' => 'Falsche Fünfziger', 'h[rank_name]' => 'Chefärztin', 'h[badge_number]' => 'S-99', 'i[name]' => 'Frank Fake', 'd[valid_until]' => date('Y-m-d', time() + 86400 * 365)];
$b->post('/forge.php', ['h[name]' => ''] + $card + ['action' => 'print']);
check($b->has('Inhabers fehlt') && !$b->has('Druckauftrag gesendet'), 'Ohne Inhaber/in kein Druck');
$b->post('/forge.php', $card + ['action' => 'print']);
[, $r2] = api('forge_result', ['session' => $r['session'], 'license' => 'license:crook']);
check($r2['ok'] && str_contains($r2['metadata']['label'], 'F. Fünfziger') && $r2['info']['level'] === 'extreme' && $r2['info']['source'] === 'workshop', 'Item trägt den Namen vom Ausweis');
$v = (new Client(TEST_BASE))->get('/doc.php?flat=1&t=' . $r2['metadata']['sams_token']);
check($v->status === 200 && $v->has('Fünfziger') && $v->has('S-99') && $v->has('q-hi'), 'Gefälschter Dienstausweis mit Mängeln (80 %)');
$admin->get('/index.php?p=forgery');
check($admin->match('/name="tl\\[gov_ausweis\\]"[^>]*data-suggest="(\\w+)"/') === 'extreme' && $admin->match('/name="tl\\[schreiben\\]"[^>]*data-suggest="(\\w+)"/') === 'easy', 'Vorschlag: Ausweis am schwersten, Schreiben am leichtesten');

// Anzahl echter Originale je Stufe: nur verschiedene echte Dokumente derselben Art zählen
check($admin->match('/name="lv\\[medium\\]\\[original\\]" min="0" max="(\\d+)"/') === '20' && $admin->match('/name="lv\\[medium\\]\\[original\\]"[^>]*value="(\\d+)"/') === '1', 'Verwaltung: Anzahl echter Originale je Stufe');
$admin->post('/index.php?p=forgery', ['lv[medium][original]' => '3', 'lv[hard][original]' => '999', 'lv[easy][original]' => '-4'] + $settings);
[, $cfg] = api('game_config', []);
$lv = array_column($cfg['forgery']['levels'], null, 'key');
check($lv['medium']['originals'] === 3 && $lv['medium']['original'] === true && $cfg['forgery']['original'] === true && $lv['hard']['originals'] === 20 && $lv['easy']['originals'] === 0 && $lv['easy']['original'] === false,
    'Anzahl geht an den Spielserver, die alte Ja/Nein-Angabe bleibt');
$copies = [];
foreach (['a', 'b'] as $x) {
    $row = array_diff_key($orig, ['id' => 1]);
    $row = ['number' => $orig['number'] . $x, 'verify_code' => 'ORIG000' . strtoupper($x), 'view_token' => str_repeat($x, 40)] + $row;
    texec('INSERT INTO documents (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')', array_values($row));
    $copies[] = $row['view_token'];
}
$other = (string) tval("SELECT view_token FROM documents WHERE type <> 'attest' AND view_token <> '' ORDER BY id LIMIT 1");
$r = $start('medium', 90, [$orig['view_token'], $orig['view_token'], $orig['view_token'], $copies[0]]);
check($r['ok'] === false && str_contains($r['error'], '3 verschiedene echte Originale') && str_contains($r['error'], 'du hast 2'), 'Drei Ausdrucke desselben Attests zählen nur einmal');
check($start('medium', 90, [$orig['view_token'], $copies[0], $meta['sams_token'], $other])['ok'] === false, 'Fälschungen und andere Dokumentarten zählen nicht mit');
$r = $start('medium', 90, [$orig['view_token'], ...$copies]);
check($r['ok'] === true && $types($r) === ['attest'], 'Mit drei verschiedenen echten Attesten geht es, aber nur für Atteste');
[, $r] = api('forge_check', ['originals' => [$orig['view_token'], $copies[0]]]);
check($r['ok'] === true && $r['levels']['medium'] === ['need' => 3, 'have' => 2] && $r['levels']['easy'] === ['need' => 0, 'have' => 0], 'Vorab-Prüfung nennt nötige und vorhandene Originale');
check(api('forge_check', ['level' => 'medium', 'originals' => $copies])[1]['ok'] === false && api('forge_check', ['level' => 'medium', 'originals' => [$orig['view_token'], ...$copies]])[1]['ok'] === true
    && api('forge_check', ['level' => 'easy', 'originals' => []])[1]['ok'] === true, 'Vorab-Prüfung einer Stufe, bevor Material verbraucht wird');
$ext = fn(array $in) => api('ext', ['call' => 'forgery_session', 'params' => $in])[1];
check(api('ext', ['call' => 'forgery_options', 'params' => []])[1]['levels'][1]['originals'] === 3, 'Andockstelle nennt die Anzahl');
$r = $ext(['types' => ['attest', 'schreiben'], 'originals' => $copies]);
check($r['ok'] && $r['types'] === ['schreiben'] && str_contains($ext(['type' => 'attest', 'originals' => $copies])['error'], 'du hast 2') && $ext(['type' => 'attest', 'originals' => [$orig['view_token'], ...$copies]])['ok'],
    'Andockstelle prüft dieselbe Anzahl');
texec("DELETE FROM documents WHERE view_token IN (?, ?)", $copies);
$set('forgery_enabled', '0');
