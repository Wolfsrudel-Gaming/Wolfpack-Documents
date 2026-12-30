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
// Gelöst wird nur mit dem, was auch der Spieler zu sehen bekommt (Texte der Dateien)
check(tapp('foreach (HACK_LEVELS as $l) {
    for ($i = 0; $i < 8; $i++) {
        $f = hack_make_firewall($l);
        krsort($f["files"]);
        $text = current(array_filter($f["files"], fn($t) => !str_contains($t, "ausstehend")));
        preg_match_all("/^-A EINGANG(?: -s (\S+)\/(\d+))?(?: -p (\w+))?(?: (?:--dport|-m multiport --dports) (\S+))? -j (\w+)$/m", $text, $rules, PREG_SET_ORDER);
        $pass = [];
        foreach ($f["relays"] as $name => $ip) {
            foreach ($f["services"] as $port) {
                foreach ($rules as $r) {
                    $bits = (int) $r[2];
                    if (($r[1] === "" || (ip2long($ip) >> (32 - $bits)) === (ip2long($r[1]) >> (32 - $bits))) && ($r[3] === "" || $r[3] === HACK_SERVICES[$port]) && ($r[4] === "" || in_array((string) $port, explode(",", $r[4]), true))) {
                        $r[5] === "ACCEPT" && $pass[] = [$name, $port];
                        break;
                    }
                }
            }
        }
        if (count($rules) !== $l["rules"] || $pass !== [[$f["relay"], $f["port"]]] || count($f["files"]) !== $l["drafts"] + 1) {
            return "Firewall";
        }
    }
    for ($i = 0; $i < 30; $i++) {
        $pw = hack_make_password($l);
        preg_match("/^sysop:x:27:(\w+)$/m", $pw["files"]["it/gruppen"], $m);
        $user = $m[1];
        preg_match("/^" . $user . ":.*:([\d.]+)$/m", $pw["files"]["it/konten.bak"], $m);
        $changed = strtotime($m[1]);
        $best = [0, ""];
        foreach ($pw["files"] as $name => $t) {
            if (str_starts_with($name, "post/") && str_contains($t, "<$user>") && preg_match("/^Datum: (.+)$/m", $t, $d) && strtotime($d[1]) <= $changed && strtotime($d[1]) > $best[0] && preg_match("/\b(" . implode("|", HACK_WORDS) . ")\b/", $t, $w)) {
                $best = [strtotime($d[1]), $w[1]];
            }
        }
        $word = $l["leet"] ? strtr($best[1], ["a" => "4", "e" => "3", "i" => "1", "o" => "0"]) : $best[1];
        preg_match("/Leerzeichen: (.+)\./", $pw["files"]["it/kennwortregel.txt"], $m);
        $mask = strtr(str_replace(", ", "", $m[1]), ["Wort" => $word, "Sonderzeichen" => "?s", "Ziffern" => str_repeat("?d", $l["digits"])]);
        [$space, $re] = hack_mask($mask);
        if ($user !== $pw["user"] || !preg_match($re, $pw["password"]) || $space > $l["crack"]) {
            return "Kennwort";
        }
        $mem = hack_make_memory($l);
        $raw = hack_bytes(hex2bin($mem["mem"]));
        preg_match("/Adresse 0x(\w+)/", $mem["header"], $m);
        $head = hexdec($m[1]);
        preg_match("/ab Adresse 0x(\w+)/", $mem["info"], $m);
        $base = hexdec($m[1]);
        preg_match("/um (\d+):(\d+)/", $mem["info"], $m);
        $now = $m[1] * 60 + $m[2];
        preg_match("/0x(\w\w) = belegt/", $mem["header"], $m);
        $used = hexdec($m[1]);
        preg_match_all("/^    u\S+\s+(\w+)(?:\[6\])?;/m", explode("struct sitzung", $mem["header"])[1], $m);
        $size = ["naechste" => 2, "marke" => 1, "uid" => 1, "ablauf" => 2, "token" => 6];
        $found = [];
        $steps = 0;
        $key = str_contains($mem["header"], "XOR") ? $raw[$head - $base + 2] : 0;
        for ($at = $raw[$head - $base] + 256 * $raw[$head - $base + 1]; $at && $steps++ < 60;) {
            $o = $at - $base;
            $v = [];
            foreach ($m[1] as $name) {
                $v[$name] = array_slice($raw, $o, $size[$name]);
                $o += $size[$name];
            }
            if ($v["uid"][0] === 0 && $v["marke"][0] === $used && $v["ablauf"][0] + 256 * $v["ablauf"][1] > $now) {
                $found[] = strtoupper(bin2hex(pack("C*", ...array_map(fn($b) => $b ^ $key, $v["token"]))));
            }
            $at = $v["naechste"][0] + 256 * $v["naechste"][1];
        }
        if ($found !== [$mem["token"]] || $steps !== $l["chain"]) {
            return "Speicherabbild";
        }
        $seal = hack_make_seal($l);
        if (implode("", array_map("chr", Gx::run($seal["inverse"], hack_bytes(hex2bin($seal["data"])))["out"])) !== $seal["key"] || Gx::run($seal["code"], hack_bytes($seal["key"]))["out"] !== hack_bytes(hex2bin($seal["data"]))) {
            return "Hauptschlüssel";
        }
    }
}
return "";') === '', 'Alle vier Stufen lassen sich in jeder Schwierigkeit allein aus den Dateien lösen');

// ------------------------------------------------------------ Skriptsprache
$gx = fn(string $code, array $data = []) => tapp('return Gx::run($x[0], $x[1]);', [$code, $data]);
$r = $gx("k = 0x10\nl = []\nfor b in data[1:]:\n    if b == 0: continue\n    elif b > 100 and not b == 200:\n        break\n    l = l + [rol(b ^ k, 1)]\n    out(b)\nprint(hex(l[0]), len(l), -1 % 256)", [9, 1, 0, 2, 101, 3]);
check($r === ['out' => [1, 2], 'print' => ['0x22 2 255'], 'error' => ''], 'Skript: Schleifen, Bedingungen, Listen, Ausgabe');
$bad = array_map(fn($c) => $gx($c)['error'], ["while 1:\n    x = 1", 'system("id")', 'phpinfo()', 'x = data.y', '`ls`', "l = [1]\nwhile 1:\n    l = l + l", 'x = ' . str_repeat('(', 300) . '1', 'print(1 / 0)', "if 1:\nprint(1)", 'x = $_GET']);
check(count(array_filter($bad, fn($e) => str_starts_with($e, 'Zeile '))) === count($bad) && str_contains($bad[0], 'zu lange'), 'Skript: Endlosschleifen, fremde Funktionen und Unsinn enden mit einer Meldung');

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
$cmd = function (string $session, string $line) use ($term): array {
    $term->post('/hack.php', ['s' => $session, 'a' => 'cmd', 'x' => $line]);
    $r = json_decode($term->body, true) ?: [];
    return $r + ['text' => implode("\n", array_column($r['lines'] ?? [], 0)), 'open' => false];
};
$solve = function (string $session, int $id) use ($cmd): array {
    foreach (tapp('return hack_solution(hack_by_id($x[0]));', [$id]) as $line) {
        $r = $cmd($session, $line);
    }
    return $r ?? [];
};
$break = function (string $session, int $id, string $target) use ($cmd, $solve): void {
    $cmd($session, 'connect ' . $target);
    for ($i = 0; $i < 4; $i++) {
        $solve($session, $id);
    }
};
$counts = fn() => [(int) tval('SELECT COUNT(*) FROM audit_log'), (int) tval("SELECT COUNT(*) FROM notifications WHERE kind <> 'forensics'"), (int) tval('SELECT COUNT(*) FROM discord_queue')];
$quiet = $counts();
$r = $start(['originals' => [$token]]);
$s = $r['session'];
$id = (int) $r['id'];
$term->get('/hack.php?s=' . $s);
check($r['ok'] && $term->status === 200 && $term->has('id="con"') && substr_count($term->body, 'connect lspd') === 1 && !$term->has('connect doj') && (new Client(TEST_BASE))->get('/hack.php?s=' . str_repeat('a', 48))->status === 404, 'Der Ausweis öffnet nur das Netz seiner Behörde');
$cmd($s, 'connect ' . $doj);
check((int) tval('SELECT stage FROM hacks WHERE id = ?', [$id]) === 0, 'Andere Behörden bleiben zu');
$r = $cmd($s, 'connect LSPD');
$fw = $state($id)['fw'];
check($r['stage'] === 1 && $r['open'] && str_contains($r['text'], $fw['net'] . '.0/24') && !str_contains($term->body, '"relay"') && !str_contains($term->get('/hack.php?s=' . $s)->body, $fw['dir']), 'Verbunden, die Seite verrät nichts über die Lösung');
$map = $cmd($s, "nmap {$fw['net']}.0/24")['text'] . $cmd($s, 'nmap gw')['text'];
$dir = $cmd($s, 'curl www/robots.txt')['text'];
$list = $cmd($s, "curl www/{$fw['dir']}/")['text'];
$file = array_key_first($fw['files']);
$rules = $cmd($s, "curl www/{$fw['dir']}/$file");
$grep = $cmd($s, "curl www/{$fw['dir']}/$file | grep accept | wc");
check(str_contains($map, 'gw') && str_contains($map, $fw['services'][0] . '/') && str_contains($dir, "/{$fw['dir']}/") && str_contains($list, $file) && str_contains($rules['text'], '-A EINGANG') && str_contains($grep['text'], 'Zeilen') && str_contains($cmd($s, 'cat stationen.txt')['text'], reset($fw['relays'])), 'Netz absuchen führt zum vergessenen Regelwerk');
$cmd($s, "wget www/{$fw['dir']}/$file");
check(str_contains($cmd($s, 'ls')['text'], $file) && str_contains($cmd($s, "grep eingang $file")['text'], '-A EINGANG') && str_contains($cmd($s, 'cat /etc/passwd')['text'], 'gibt es nicht') && str_contains($cmd($s, 'cat ../../app/hack.php')['text'], 'gibt es nicht')
    && str_contains($cmd($s, 'cat notizen.txt; id')['text'], 'gibt es nicht') && str_contains($cmd($s, 'uname -a')['text'], 'nicht gefunden') && str_contains($cmd($s, 'select * from users')['text'], 'Keine Verbindung'), 'Nur erfundene Dateien und Befehle, nichts vom echten Server');
$before = (float) tval('SELECT trace FROM hacks WHERE id = ?', [$id]);
$wrong = $fw['relay'] === array_key_first($fw['relays']) ? array_key_last($fw['relays']) : array_key_first($fw['relays']);
$r = $cmd($s, "tunnel $wrong gw:{$fw['port']}");
$h = trow('SELECT * FROM hacks WHERE id = ?', [$id]);
check((int) $h['mistakes'] === 1 && (float) $h['trace'] >= $before + 8 && $state($id)['fw']['files'] != $fw['files'] && $state($id)['fw']['relays'] === $fw['relays'] && str_contains($r['text'], 'Abgewiesen'), 'Fehler treibt die Rückverfolgung und tauscht das Regelwerk');
$term->post('/hack.php', ['s' => $s, 'a' => 'newdoc', 'type' => 'schreiben']);
$term->get('/hack.php?s=' . $s . '&v=newdoc&type=schreiben');
check($term->has('id="con"') && !$term->has('Ausgestellt von') && tval('SELECT status FROM hacks WHERE id = ?', [$id]) === 'session' && str_contains($cmd($s, 'ssh x@core')['text'], 'nicht erreichbar') && str_contains($cmd($s, 'su 001122334455')['text'], 'core'), 'Vor der letzten Stufe kommt niemand ins System');
$r = $solve($s, $id);
check($r['stage'] === 2 && str_contains($cmd($s, 'ls /srv/share')['text'], 'post/'), 'Stufe 1: Tunnel steht, Freigabe erreichbar');
$pw = $state($id)['pw'];
$hit = $cmd($s, "crack {$pw['user']} {$pw['mask']}")['text'];
check(str_contains($hit, 'Treffer: ' . $pw['password']) && str_contains($cmd($s, "crack {$pw['user']} ?l?l?l?l?l?l?d")['text'], 'zu lang') && str_contains($cmd($s, "crack {$pw['user']} falsch?d")['text'], 'Kein Treffer') && !str_contains(json_encode($pw['files']), $pw['password']), 'crack findet das Kennwort nur mit der passenden Maske');
$r = $cmd($s, 'ssh ' . $pw['user'] . '@core');
$asked = $r['secret'] && $r['prompt'] === 'Kennwort:';
$no = $cmd($s, 'falsch');
check($asked && str_contains($no['text'], 'abgelehnt') && (int) tval('SELECT mistakes FROM hacks WHERE id = ?', [$id]) === 2 && $solve($s, $id)['stage'] === 3, 'Stufe 2: Kennwortabfrage, falsches Kennwort zählt als Fehler');
$dump = $cmd($s, 'xxd /var/crash/core.dump')['text'];
check(str_contains(str_replace(' ', '', preg_replace('/^.{6}(.{48}).*$/m', '$1', $dump)), strtoupper(substr($state($id)['mem']['mem'], 0, 32))) && str_contains($cmd($s, 'cat /usr/include/sitzung.h')['text'], 'struct sitzung') && $solve($s, $id)['stage'] === 4, 'Stufe 3: Speicherabbild lesen, Sitzung übernehmen');
$seal = $state($id)['seal'];
$term->post('/hack.php', ['s' => $s, 'a' => 'save', 'file' => '~/unseal.gx', 'x' => $seal['inverse']]);
$saved = str_contains($term->body, '"saved":true');
$term->post('/hack.php', ['s' => $s, 'a' => 'save', 'file' => '/root/seal.gx', 'x' => 'out(1)']);
check($saved && !str_contains($term->body, '"saved":true') && str_contains($cmd($s, 'gx unseal.gx /root/tresor.key')['text'], 'Text: ' . $seal['key']), 'Stufe 4: Eigenes Skript entschlüsselt den Hauptschlüssel');
$r = $solve($s, $id);
check($r['status'] === 'access' && $r['open'] && str_contains($r['text'], 'Du bist im System') && $r['left'] > 500, 'Alle vier Stufen gelöst, Zugriff auf das System');

// ------------------------------------------------- umsehen, anlegen, löschen
texec("INSERT INTO patients (faction_id, first_name, last_name, dob, gender, citizen_id, created_at, updated_at) VALUES (?, 'Vito', 'Verdacht', '1985-02-03', 'm', 'HACK1', ?, ?)", [$pd, date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
$pid = (int) tval("SELECT id FROM patients WHERE citizen_id = 'HACK1' AND faction_id = ?", [$pd]);
foreach ([['Verhör vom Montag', 'Hat gestanden.', 0], ['Zeugenschutz', 'Streng geheim: neue Adresse.', 1]] as [$t, $c, $conf]) {
    texec("INSERT INTO entries (faction_id, patient_id, type, title, content, confidential, occurred_at, created_by, created_at, updated_at) VALUES (?, ?, 'Sonstiges', ?, ?, ?, ?, ?, ?, ?)", [$pd, $pid, $t, $c, $conf, date('Y-m-d H:i:s'), $copUser['id'], date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
}
$foreign = (int) tval('SELECT id FROM patients WHERE faction_id <> ? AND merged_into IS NULL ORDER BY id LIMIT 1', [$pd]);
check(str_contains($cmd($s, "select * from akten where name like '%verdacht%'")['text'], 'Verdacht, Vito') || str_contains($cmd($s, "select * from akten where name like '%verdacht%'")['text'], 'Vito'), 'Akten durchsuchen');
$x = $cmd($s, "select * from eintraege where akte = $pid")['text'];
check(str_contains($x, 'Hat gestanden.') && str_contains($x, 'Vertraulicher Eintrag') && !str_contains($x, 'Streng geheim') && !str_contains($x, 'Zeugenschutz'), 'Akte lesen, vertrauliche Einträge bleiben versiegelt');
check(str_contains($cmd($s, "SELECT * FROM akten WHERE nr = $foreign;")['text'], 'Keine Akte'), 'Akten anderer Behörden sind nicht erreichbar');
$x = $cmd($s, "select * from akten where name like '%a%' union select password_hash from users")['text'] . $cmd($s, "select * from akten where nr = 1 or 1=1")['text'] . $cmd($s, "drop table users")['text'] . $cmd($s, "select * from users where nr = 1")['text'];
check(substr_count($x, 'Syntaxfehler') === 2 && str_contains($x, 'nicht gefunden') && str_contains($x, 'gibt es nicht') && !str_contains($x, '$2y$'), 'Nur die vorgesehenen Abfragen, kein freies SQL');
$x = $cmd($s, "insert into dokumente (art, akte) values ('schreiben', $pid)");
check(($x['go'] ?? null) === ['v' => 'newdoc', 'type' => 'schreiben', 'r' => $pid] && !isset($cmd($s, "insert into dokumente (art) values ('rechnung')")['go']) && str_contains($cmd($s, 'select * from arten')['text'], 'schreiben') && str_contains($cmd($s, 'select * from personal')['text'], $copUser['name']), 'Anlegen öffnet die Eingabemaske, gesperrte Arten nicht');
$calm = fn() => texec('UPDATE hacks SET trace = 5 WHERE id = ?', [$id]);
$calm();
$term->get("/hack.php?s=$s&v=newdoc&r=$pid&type=schreiben");
check($term->has('Ausgestellt von') && $term->has('Im System hinterlegen') && !$term->has('>Rechnung<'), 'Eingabemaske für ein Dokument, gesperrte Arten fehlen');
$plain = tapp('set_faction_context($x[0]); $out = []; foreach (forgery_fields(doc_type("schreiben")) as $f) { if (isset($f["name"]) && !empty($f["required"])) { $out[$f["name"]] = ($f["type"] ?? "") === "date" ? date("Y-m-d") : (isset($f["options"]) ? (string) array_key_first($f["options"]) : "Freispruch erster Klasse"); } } return $out;', [$pd]);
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
$cmd($s, "delete from eintraege where id = $secret");
$cmd($s, 'delete from eintraege');
$cmd($s, "delete from eintraege where id = $old");
check(!trow('SELECT id FROM entries WHERE id = ?', [$old]) && trow('SELECT id FROM entries WHERE id = ?', [$secret]), 'Eintrag gelöscht, versiegelte Einträge nicht');
$term->post('/hack.php', ['s' => $s, 'a' => 'newdoc', 'type' => 'schreiben', 'r' => (string) $pid, 'i' => (string) $copUser['id']] + $fields);
$calm();
$doc2 = trow('SELECT * FROM documents ORDER BY id DESC LIMIT 1');
$calm();
$term->get("/hack.php?s=$s&v=doc&id={$doc2['id']}");
check(($cmd($s, 'view ' . $doc2['number'])['go'] ?? null) === ['v' => 'doc', 'id' => (int) $doc2['id']] && $term->get("/hack.php?s=$s&v=doc&id={$doc2['id']}")->has('Freispruch erster Klasse') && $term->has('Zurück zur Konsole'), 'Dokument im System ansehen');
$cmd($s, "delete from dokumente where nummer = '{$doc2['number']}'");
check(!trow('SELECT id FROM documents WHERE id = ?', [$doc2['id']]) && $ext('verify', ['code' => $doc2['verify_code']])['found'] === false, 'Dokument gelöscht: Prüfcode unbekannt');
check($counts() === [$quiet[0] + 1, $quiet[1], $quiet[2]] && tval('SELECT action FROM audit_log ORDER BY id DESC LIMIT 1') === 'patient.view', 'Kein Eintrag im Zugriffsprotokoll, keine Meldung, kein Discord');

// ---------------------------------------------- Spuren verwischen/verschleiern
$calm();
$trace = fn(string $kind) => trow('SELECT * FROM hack_traces WHERE hack_id = ? AND kind = ? ORDER BY id LIMIT 1', [$id, $kind]);
$device = $trace('device');
$x = $cmd($s, 'log')['text'];
check(str_contains($x, 'DA-ECHT (Officer Bohne)') && str_contains($x, $device['label']) && !str_contains($x, 'license:ghost') && str_contains($x, '2 abgewiesene Anmeldungen') && str_contains($x, 'Grove Street'), 'Eigene Spuren sichtbar, ohne Lizenz');
// Die Kette nachrechnen wie der Spieler: mit chain.gx, K und Anfangswert aus audit.conf und den Bytes aus log
$conf = $cmd($s, 'cat /etc/audit/audit.conf')['text'];
$chain = $cmd($s, 'cat /etc/audit/chain.gx')['text'];
preg_match('/anfang = 0x(\w\w)/', $conf, $m0);
preg_match('/K +=.*0x(\w\w)/', $conf, $m1);
preg_match_all('/^(?:\d+|Ende) +((?:[0-9A-F]{2} ){3}[0-9A-F]{2}) +([0-9A-F]{2})/m', $x, $m2, PREG_SET_ORDER);
$prev = $m0[1];
$fits = count($m2) > 5;
foreach ($m2 as $line) {
    $sum = $gx(preg_replace('/^K = 0\b/m', 'K = 0x' . $m1[1], $chain), array_map('hexdec', [$prev, ...explode(' ', $line[1])]))['print'][0] ?? '';
    $fits = $fits && $sum === '0x' . $line[2];
    $prev = $line[2];
}
check($fits, 'Prüfwertkette lässt sich mit chain.gx nachrechnen');
$edit = function (int $t, string $mode, int $fails = 0) use ($cmd, $s, $id): string {
    for ($i = 0; $i <= $fails; $i++) {
        [$nr, $value] = tapp('$h = hack_by_id($x[0]); $l = hack_traces($x[0]); $nr = array_search($x[1], array_map("intval", array_column($l, "id")), true) + 1; return [$nr, hack_audit_task(json_decode($h["state"], true)["audit"], $l, $nr)[$x[2]]];', [$id, $t, $mode]);
        $r = $cmd($s, sprintf('%s %d %02X', $mode, $nr, $i < $fails ? $value ^ 1 : $value));
    }
    return $r['text'];
};
$calm();
$clean = [$edit((int) $device['id'], 'wipe'), $edit((int) $trace('badge')['id'], 'mask')];
$dirty = [$edit((int) $trace('connect')['id'], 'mask', 1), $edit((int) $trace('miss')['id'], 'wipe', 1)];
check(!array_filter($clean, fn($t) => !str_starts_with($t, 'Sauber')) && !array_filter($dirty, fn($t) => !str_contains($t, 'unsauber')) && !str_contains($cmd($s, 'log')['text'], $device['label']), 'wipe und mask melden sauber oder unsauber');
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
check($admin->has('license:ghost') && $admin->has('Verhör vom Montag') && $admin->has($device['label']) && $admin->has('spurlos entfernt') && $admin->has('connect LSPD') && $admin->has('gx unseal.gx /root/tresor.key') && !$admin->has('Lösung der Stufe'), 'Ablauf mit Spieler, Lizenz und wahren Spuren');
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
$cmd($r['session'], 'connect lspd');
check($admin->get("/index.php?p=hacks&id=$id2")->has('Lösung der Stufe') && $admin->has('tunnel '), 'Lösung zum Ausprobieren nur in der Verwaltung');
texec('UPDATE hacks SET trace_at = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - 18 * 60), $id2]);
$st = api('hack_status', ['session' => $r['session'], 'license' => 'license:ghost'])[1];
$one = $tips();
check($st['open'] && $st['alarm'] === 1 && $one > 0 && $tips() === $one, 'Ab 50 % Alarm an die Polizei');
texec('UPDATE hacks SET trace_at = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - 60 * 60), $id2]);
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
$break($x['session'], (int) $x['id'], 'lspd');
check($x['ok'] && tval('SELECT level FROM hacks WHERE id = ?', [$x['id']]) === 'extreme' && tval('SELECT status FROM hacks WHERE id = ?', [$x['id']]) === 'access' && $ext('hack_result', ['session' => $x['session']])['open'] === true, 'Terminal für ein eigenes Skript, höchste Schwierigkeit lösbar');
$set('hack_enabled', '0');
check($start(['originals' => [$token]])['ok'] === false && $ext('hack_session')['ok'] === false && $judge->get('/index.php?p=forensics')->has($inc), 'Ausgeschaltet: keine Einbrüche mehr, alte Vorfälle bleiben lesbar');
