<?php
// Fälscherwerkbank: Arbeitsplan, Bewertung der Handgriffe, sichtbare Fehler, Erfahrung, Abbruch, Testlauf, Andockstelle
$set = function (string $k, string $v): void {
    texec('DELETE FROM settings WHERE name = ?', [$k]);
    texec('INSERT INTO settings (name, value) VALUES (?, ?)', [$k, $v]);
};
$set('forgery_enabled', '1');
$set('forgery_experience', '1');
$set('forgery_levels', json_encode(['easy' => ['checks' => 2, 'duration' => 30, 'original' => 0], 'medium' => ['checks' => 4, 'duration' => 60, 'original' => 1, 'min_quality' => 40, 'materials' => 'forgery_paper:1']]));
$set('forgery_type_levels', json_encode(['attest' => 'medium', 'schreiben' => 'easy', 'dienstausweis' => 'extreme']));

// Bewertung: ordentliche Arbeit sitzt, Pfusch nicht
$r = tapp('
    $cells = range(50 * 1, 50 + 60); $line = []; for ($x = 0; $x < 60; $x++) { $line[] = [($x + 50.5) * 8, 4]; }
    $good = [
        "paper" => [["sheets" => [["tone" => [250, 245, 235]], ["tone" => [250, 230, 210]]], "secret" => ["right" => 0, "near" => [1 => .4]]], ["pick" => 0], ["pick" => 1]],
        "ink" => [["target" => forgery_ink_rgb([5, 3, 1, 1])], ["a" => [5, 3, 1, 1]], ["a" => [0, 0, 9, 0]]],
        "print" => [[], ["m" => [.1, 0], "y" => [0, .1], "cv" => .1], ["m" => [2, 2], "y" => [0, 3], "cv" => 1.4]],
        "photo" => [[], ["x" => .1, "y" => .1, "r" => .5], ["x" => 4, "y" => 2, "r" => 12]],
        "stamp" => [[], ["x" => 1, "y" => 1, "r" => 2, "ink" => 1, "press" => .9, "slip" => 0], ["x" => 30, "y" => 10, "r" => 40, "ink" => .2, "press" => .4, "slip" => 5]],
        "sign" => [[], ["m" => $cells, "s" => [$line], "ms" => 700], ["m" => $cells, "s" => [array_map(fn($p) => [$p[0], $p[1] + 90], $line)], "ms" => 60000]],
        "micro" => [["spots" => [[.2, .3, 0], [.7, .6, 2]]], ["f" => [[1, .1], [1, .1]]], ["f" => [[.3, 2]]]],
        "foil" => [[], ["x" => .2, "y" => .1, "r" => 0, "b" => []], ["x" => 8, "y" => 3, "r" => 9, "b" => array_fill(0, 12, [40, 40, 5])]],
        "laminate" => [["lo" => 120, "hi" => 138], ["t" => array_fill(0, 90, 129)], ["t" => array_fill(0, 90, 170)]],
        "cut" => [["sides" => 4], ["sides" => array_fill(0, 4, array_fill(0, 40, .1))], ["sides" => [array_fill(0, 40, 5)]]],
        "dry" => [[], ["g" => array_fill(0, 88, 1)], ["g" => array_fill(0, 88, 3)]],
    ];
    $out = [];
    foreach ($good as $k => [$p, $ok, $bad]) {
        foreach ([false, true] as $card) {
            $a = forgery_score($k, $p, $ok, 1, $card)[0]; $b = forgery_score($k, $p, $bad, 1, $card)[0]; $n = forgery_score($k, $p, [], 1, $card)[0];
            $junk = forgery_score($k, $p, ["pick" => [1], "a" => "x", "m" => "x", "s" => [[["a"]]], "g" => "1", "t" => [[]], "sides" => 3, "f" => [1], "b" => [1], "x" => NAN], 1, $card)[0];
            if ($a < .88 || $b > .5 || $n > .6 || $junk > .7) { $out[] = "$k: $a $b $n $junk"; }
        }
    }
    return [$out, array_keys($good) == array_keys(array_intersect_key($good, FORGERY_STEPS)) && count($good) === count(FORGERY_STEPS)];');
check($r[0] === [] && $r[1], 'Jeder Handgriff: gute Arbeit sitzt, Pfusch, leere und unsinnige Meldungen nicht ' . implode(', ', $r[0]));
$r = tapp('$l = forgery_levels(); $h = fn($rank) => forgery_hand($l["extreme"], $rank); $w = fn($rank) => forgery_bench_quality(["level" => "extreme", "rank" => $rank, "done" => [["score" => .8], ["score" => .7]]]);
    $on = [$h(0), $h(3), $h(5), $w(0), $w(3), forgery_skill_gain("easy", 90, true, 0), forgery_skill_gain("extreme", 85, true, 3), forgery_skill_gain("easy", 90, true, 5), forgery_skill_gain("extreme", 10, false, 0)];
    save_setting("forgery_experience", "0"); setting("__reset"); $off = [$h(0), $w(0)]; save_setting("forgery_experience", "1"); setting("__reset");
    return ["on" => $on, "off" => $off, "ranks" => array_map("forgery_rank", [0, 39, 40, 350, 99999]), "keys" => [forgery_step_keys("", false, 8), forgery_step_keys("class=\"sig-stamp sig-area", false, 3), forgery_step_keys("class=\"idc-photo x class=\"idc-foil", true, 4)]];');
[$novice, $fit, $master] = $r['on'];
check($novice['shake'] > 2 * $fit['shake'] && $novice['tol'] < $fit['tol'] && $master['shake'] < $fit['shake'] && $r['on'][3] <= .7 * $r['on'][4], 'Ungeübte zittern stärker, haben weniger Spielraum und verlieren Qualität');
check($r['on'][5] === 12 && $r['on'][6] === 72 && $r['on'][7] < 4 && $r['on'][8] === 9 && $r['ranks'] === [0, 0, 1, 3, 5], 'Schwere Stufen bringen mehr Erfahrung, weit Unterfordertes und Misslungenes kaum');
check($r['off'][0]['gap'] === 0 && $r['off'][1] === $r['on'][4], 'Ohne Erfahrung zählt nur die Handarbeit');
check($r['keys'][0] === ['paper', 'ink', 'print', 'micro', 'cut', 'dry'] && $r['keys'][1] === ['paper', 'stamp', 'sign'] && $r['keys'][2] === ['ink', 'photo', 'foil', 'laminate'], 'Arbeitsplan: nur was es auf dem Dokument gibt, in Arbeitsreihenfolge');

// Ganzer Ablauf über die Resource
$orig = trow("SELECT * FROM documents WHERE type = 'attest' ORDER BY id LIMIT 1");
$site = trow('SELECT * FROM forgery_sites WHERE active = 1 ORDER BY id LIMIT 1');
$who = ['license' => 'license:bench', 'player' => 'Carla', 'character' => 'char1:bench'];
$begin = fn(string $level, array $o = []) => api('forge_start', ['site_id' => $site['id'], 'level' => $level, 'bench' => true, 'originals' => $o] + $who)[1];
$bench = function (string $s, array $in): array {
    $c = stream_context_create(['http' => ['method' => 'POST', 'header' => 'Content-Type: application/json', 'content' => json_encode(['s' => $s] + $in), 'ignore_errors' => true]]);
    return json_decode((string) file_get_contents(TEST_BASE . '/bench.php', false, $c), true) ?: [];
};
$row = fn(string $s) => trow('SELECT * FROM forgeries WHERE session_hash = ?', [hash('sha256', $s)]);
$patch = function (string $s, array $x) use ($row): array { // Uhr vorstellen
    $f = $row($s);
    $w = $x + json_decode($f['work'], true);
    texec('UPDATE forgeries SET work = ? WHERE id = ?', [json_encode($w), $f['id']]);
    return $w;
};
$line = array_map(fn($x) => [($x + 20.5) * 8, 140], range(0, 80));
$raw = fn(array $st, bool $good) => match ($st['key']) {
    'paper' => ['pick' => $good ? $st['p']['secret']['right'] : ($st['p']['secret']['right'] ? 0 : 1)], 'stamp' => $good ? ['x' => 0, 'y' => 1, 'r' => 1, 'ink' => 1, 'press' => 1, 'slip' => 0] : ['x' => 18, 'y' => 9, 'r' => 25, 'ink' => .3, 'press' => .5, 'slip' => 4],
    'sign' => ['m' => array_map(fn($q) => 17 * 125 + intdiv((int) $q[0], 8), $line), 's' => $good ? [$line] : [array_slice($line, 0, 8)], 'ms' => 900], 'ink' => ['a' => $good ? tapp('return forgery_ink_target(faction_by_id(1)["color"] ?? "");') : [0, 0, 12, 0]], default => [],
};
$r = $begin('medium');
check($r['ok'] === false && str_contains($r['error'], 'Original'), 'Werkbank: Originale prüft das Websystem vor der Arbeit');
$r = $begin('medium', [$orig['view_token']]);
$s = $r['session'];
check($r['ok'] && $r['bench'] === true, 'Sitzung mit Werkbank');
$b = new Client(TEST_BASE);
$b->get('/forge.php?s=' . $s . '&f=1&type=attest');
check($b->has('An die Werkbank') === false && $b->has('Unterschrift ziehst du') && !$b->has('id="sig-pad"') && $b->has('Erfahrung: Anfänger'), 'Fälscherrechner ohne Unterschriftsfeld, mit Erfahrung');
$post = ['s' => $s, 'f' => '1', 'type' => 'attest', 'p[first_name]' => 'Carl', 'p[last_name]' => 'Crook', 'p[dob]' => '1990-01-01', 'i[name]' => 'Frank Fake', 'd[purpose]' => 'Arbeitgeber', 'd[exam_date]' => date('Y-m-d'),
    'd[subject]' => 'Attest', 'd[body]' => 'Herr Crook ist arbeitsunfähig.'];
check((new Client(TEST_BASE))->get('/bench.php?s=' . $s)->status === 404, 'Werkbank erst nach dem Ausfüllen');
$b->post('/forge.php', $post + ['action' => 'preview']);
check($b->has('An die Werkbank') && $b->has('Frank Fake'), 'Vorschau, dann Werkbank');
$b->post('/forge.php', $post + ['action' => 'print']);
$b->get('/bench.php?s=' . $s);
$plan = json_decode((string) $b->match('/id="plan">(.+?)<\/script>/s'), true);
check($b->status === 200 && $b->has('Frank Fake') && count($plan['steps']) === 4 && $plan['original'] === true && $b->has($orig['number']) && !$b->has('"secret"') && $plan['gap'] === 1, 'Werkbank: Dokument, Original daneben, Lösung nicht im Quelltext');
check((new Client(TEST_BASE))->get('/forge.php?s=' . $s)->has('id="plan"'), 'Der Inhalt steht jetzt fest');
[, $r] = api('forge_result', ['session' => $s, 'license' => 'license:bench']);
check($r['ok'] === false, 'Kein Dokument ohne Handarbeit');
$w = $patch($s, []);
check(isset($bench($s, ['a' => 'step', 'i' => 0, 'r' => []])['wait']), 'Kein Handgriff in null Sekunden');
check($bench($s, ['a' => 'step', 'i' => 2, 'r' => []])['ok'] === false && $bench($s, ['a' => 'finish'])['ok'] === false && $bench(str_repeat('0', 48), ['a' => 'finish'])['gone'] === true, 'Reihenfolge lässt sich nicht überspringen');
$png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
foreach ($w['steps'] as $i => $st) {
    $patch($s, ['last' => 0]);
    $r = $bench($s, ['a' => 'step', 'i' => $i, 'r' => $raw($st, true), 'png' => $st['key'] === 'sign' ? $png : 'data:text/html,x']);
    if (!($r['ok'] ?? false) || $r['score'] < .85) {
        check(false, 'Handgriff ' . $st['key'] . ' ' . json_encode($r));
    }
}
check(($r['last'] ?? false) === true && isset($bench($s, ['a' => 'finish'])['wait']), 'Alle Handgriffe getan, die Farbe muss noch trocknen');
[, $r] = api('forge_result', ['session' => $s, 'license' => 'license:bench']);
check($r['ok'] === false && $r['failed'] === false, 'Vor dem Abschluss noch kein Dokument');
$patch($s, ['started' => 0]);
$r = $bench($s, ['a' => 'finish']);
check($r['good'] === true && $r['quality'] >= 75 && $r['quality'] <= 89 && $r['xp']['gain'] >= 20 && $r['experience'] === true, 'Abschluss: Qualität unter 90, weil die Übung fehlt, Erfahrung gutgeschrieben');
check(($bench($s, ['a' => 'finish'])['gone'] ?? false) === true && (int) tval("SELECT made FROM forgery_skills WHERE skill_key = 'char1:bench'") === 1, 'Zweimal abschließen zählt nicht doppelt');
[, $r] = api('forge_result', ['session' => $s, 'license' => 'license:bench']);
check($r['ok'] && $r['info']['quality'] >= 75, 'Das Blatt kommt als Item');
$v = (new Client(TEST_BASE))->get('/doc.php?t=' . $r['metadata']['sams_token']);
check($v->status === 200 && $v->has('forged bench') && $v->has('--fx-stamp:translate(0mm,1mm) rotate(1deg)') && $v->has(substr($png, 0, 60)), 'Stempel und Unterschrift sitzen im Dokument so, wie sie gesetzt wurden');

// Pfusch: unbrauchbar
$s = $begin('medium', [$orig['view_token']])['session'];
$b->post('/forge.php', ['s' => $s] + $post + ['action' => 'preview']);
$b->post('/forge.php', ['s' => $s] + $post + ['action' => 'print']);
[, $r] = api('forge_cancel', ['session' => $s, 'license' => 'license:other']);
check($r['ok'] === false, 'Fremde Sitzung lässt sich nicht abbrechen');
foreach ($patch($s, [])['steps'] as $i => $st) {
    $patch($s, ['last' => 0, 'started' => 0]);
    $bench($s, ['a' => 'step', 'i' => $i, 'r' => $raw($st, false)]);
}
$r = $bench($s, ['a' => 'finish']);
[, $r2] = api('forge_result', ['session' => $s, 'license' => 'license:bench']);
[, $r3] = api('forge_cancel', ['session' => $s, 'license' => 'license:bench']);
check($r['good'] === false && $r['min'] === 40 && $r2['ok'] === false && $r2['failed'] === true && $r3['status'] === 'failed' && $r3['begun'] === true && (int) tval("SELECT failed FROM forgery_skills WHERE skill_key = 'char1:bench'") === 1,
    'Pfusch ist unbrauchbar: kein Dokument, Material weg, kaum Erfahrung');

// Vor dem ersten Handgriff aufhören
$s = $begin('easy')['session'];
[, $r] = api('forge_cancel', ['session' => $s, 'license' => 'license:bench']);
check($r['ok'] && $r['status'] === 'session' && $r['begun'] === false && $row($s)['status'] === 'aborted' && (new Client(TEST_BASE))->get('/forge.php?s=' . $s)->has('An die Werkbank') === false, 'Rechtzeitig aufgehört: nichts verarbeitet, Sitzung zu');
[, $r] = api('forge_check', ['originals' => []] + $who);
check($r['ok'] && $r['skill']['made'] === 1 && $r['skill']['failed'] === 1 && $r['skill']['points'] > 20 && $r['skill']['next'] === 40, 'Menü im Spiel bekommt die Erfahrung der Figur');
[, $cfg] = api('game_config', []);
check($cfg['forgery']['bench'] === true && $cfg['forgery']['levels'][1]['rankName'] === 'Lehrling' && !isset($cfg['forgery']['rank']), 'Spielserver kennt empfohlene Erfahrung');

// Verwaltung
$admin = (new Client(TEST_BASE))->login('admin');
$admin->get('/index.php?p=forgery');
$id = (int) tval("SELECT id FROM forgery_skills WHERE skill_key = 'char1:bench'");
check($admin->has('Erfahrung der Fälscher') && $admin->has('char1:bench') && $admin->has('Werkbank ausprobieren') && $admin->has('Empfohlene Erfahrung') && $admin->has('Mikroschrift → Zuschneiden'), 'Verwaltung zeigt Erfahrung und Handgriffe');
$admin->post('/index.php?p=forgery', ['action' => 'skill', 'id' => (string) $id, 'points' => '820']);
check((int) tval('SELECT points FROM forgery_skills WHERE id = ?', [$id]) === 820 && $admin->has('Profi'), 'Punkte setzen');
$before = (int) tval('SELECT COUNT(*) FROM forgeries');
$admin->post('/index.php?p=forgery', ['action' => 'try', 'type' => 'dienstausweis', 'rank' => '5']);
$plan = json_decode((string) $admin->match('/id="plan">(.+?)<\/script>/s'), true);
check($admin->status === 200 && $plan['test'] === true && $plan['card'] === true && $plan['rankName'] === 'Meisterfälscher' && $plan['lead'] === 2 && in_array('photo', array_column($plan['steps'], 'key'), true) && $plan['original'] === false, 'Testlauf mit Musterdaten');
$ts = $admin->match('/data-session="([0-9a-f]+)"/');
foreach ($patch($ts, [])['steps'] as $i => $st) {
    $patch($ts, ['last' => 0]);
    $bench($ts, ['a' => 'step', 'i' => $i, 'r' => []]);
}
$r = $bench($ts, ['a' => 'finish']);
check($r['ok'] && $r['experience'] === false && (int) tval('SELECT COUNT(*) FROM forgeries') === $before, 'Testlauf hinterlässt weder Dokument noch Erfahrung');

// Andockstelle
$ext = fn(string $call, array $in) => api('ext', ['call' => $call, 'params' => $in])[1];
$r = $ext('forgery_session', ['type' => 'schreiben', 'bench' => true] + $who);
check($r['ok'] && $r['bench'] === true && $row($r['session'])['skill_key'] === 'char1:bench', 'Fremdes Skript öffnet die Werkbank');
$r = $ext('forgery_skill', ['character' => 'char1:bench']);
check($r['ok'] && $r['skill']['rank'] === 4 && count($r['ranks']) === 6 && $ext('forgery_skill', [])['ok'] === false, 'Erfahrung über die Schnittstelle');
$set('forgery_enabled', '0');
