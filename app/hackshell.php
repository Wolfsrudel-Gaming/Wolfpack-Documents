<?php
declare(strict_types=1);
defined('SAMS_ROOT') || exit;

/**
 * Kommandozeile am Hacking-PC. Rechner, Dateien, Netz und Programme sind ERFUNDEN und entstehen für jeden Einbruch neu; die Befehle
 * heißen nur wie echte. Nichts davon erreicht den Webserver: kein Programmaufruf, kein Dateizugriff, kein freies SQL. SELECT, INSERT und
 * DELETE im System erkennt hack_sql() an festen Mustern und ruft dieselben Funktionen auf wie die Andockstelle.
 *
 * Alles, was der Spieler herausfinden soll, steht in $s (hacks.state) und verlässt den Server erst, wenn er die passende Datei liest.
 */

const HACK_HOME = '/home/ghost';

const HACK_RELAYS = ['tulip', 'falke', 'orion', 'basalt', 'kranich', 'delta', 'nimbus', 'quarz', 'lotse', 'magnet', 'polder', 'saturn', 'kobalt', 'mistral'];
const HACK_SERVICES = [22 => 'tcp', 443 => 'tcp', 1433 => 'tcp', 3389 => 'tcp', 8443 => 'tcp', 500 => 'udp', 1194 => 'udp', 4500 => 'udp', 5060 => 'udp'];
const HACK_PEOPLE = ['Jonas Dorn', 'Mara Kowal', 'Peter Lindt', 'Selma Brandt', 'Viktor Hain', 'Nora Falk', 'Timo Reiss', 'Greta Sommer', 'Ali Yildiz', 'Ines Vogt', 'Oskar Behn', 'Lena Quast'];
const HACK_WORDS = ['Balu', 'Merlin', 'Pirat', 'Sherlock', 'Bolero', 'Kaktus', 'Tequila', 'Simba', 'Zorro', 'Frieda', 'Odin', 'Pepper', 'Nautilus', 'Albatros', 'Calypso', 'Mirabelle', 'Rocky', 'Isolde', 'Kasimir', 'Pinocchio'];
const HACK_SPECIALS = '!#$%&*+-';

function hack_pick(array $a): mixed
{
    return $a[random_int(0, count($a) - 1)];
}

function hack_bytes(string $raw): array
{
    return $raw === '' ? [] : array_values(unpack('C*', $raw));
}

// ----------------------------------------------------- Stufe 1: Regelwerk

function hack_ip(string $ip): int
{
    return (int) ip2long($ip);
}

function hack_net(int $ip, int $prefix): int
{
    return $ip & (0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF;
}

/** Nummer der ersten passenden Regel, -1 = keine (dann gilt die Vorgabe DROP). */
function hack_rule_hit(array $rules, int $ip, int $port, string $proto): int
{
    foreach ($rules as $i => $r) {
        if ((!$r['net'] || hack_net($ip, $r['net'][1]) === $r['net'][0]) && ($r['proto'] === '' || $r['proto'] === $proto) && (!$r['ports'] || in_array($port, $r['ports'], true))) {
            return $i;
        }
    }
    return -1;
}

/** Regelwerk, durch das genau eine Kombination aus Zwischenstation und Dienst kommt. */
function hack_puzzle_rules(array $l, array $relays, array $services): array
{
    $ips = array_map('hack_ip', array_values($relays));
    while (true) {
        $rules = [];
        for ($i = 0; $i < $l['rules']; $i++) {
            $proto = hack_pick(['', 'tcp', 'udp', 'tcp']);
            $ports = [];
            if ($proto !== '') {
                $ports = array_keys(HACK_SERVICES, $proto, true);
                shuffle($ports);
                $ports = array_slice($ports, 0, random_int(0, 3));
                sort($ports);
            }
            $prefix = hack_pick($l['cidr']);
            $rules[] = ['allow' => $i >= 2 && random_int(1, 100) <= 34, 'net' => random_int(1, 100) <= 12 ? null : [hack_net(hack_pick($ips), $prefix), $prefix], 'proto' => $proto, 'ports' => $ports];
        }
        $pass = [];
        $near = 0;
        foreach ($relays as $name => $ip) {
            foreach ($services as $port) {
                $hit = hack_rule_hit($rules, hack_ip($ip), $port, HACK_SERVICES[$port]);
                if ($hit >= 0 && $rules[$hit]['allow']) {
                    $pass[] = [$name, $port, $hit];
                } elseif (hack_rule_hit(array_values(array_filter($rules, fn($r) => $r['allow'])), hack_ip($ip), $port, HACK_SERVICES[$port]) >= 0) {
                    $near++; // würde passen, wird aber vorher abgewiesen
                }
            }
        }
        if (count($pass) === 1 && $pass[0][2] >= intdiv($l['rules'], 3) && $near >= 4) {
            return ['rules' => $rules, 'relay' => $pass[0][0], 'port' => $pass[0][1]];
        }
    }
}

function hack_rules_text(array $rules, string $head): string
{
    $out = "$head\n*filter\n:EINGANG DROP [0:0]\n";
    foreach ($rules as $r) {
        $out .= '-A EINGANG' . ($r['net'] ? ' -s ' . long2ip($r['net'][0]) . '/' . $r['net'][1] : '') . ($r['proto'] !== '' ? ' -p ' . $r['proto'] : '')
            . ($r['ports'] ? (count($r['ports']) > 1 ? ' -m multiport --dports ' : ' --dport ') . implode(',', $r['ports']) : '') . ' -j ' . ($r['allow'] ? 'ACCEPT' : 'DROP') . "\n";
    }
    return $out . "COMMIT\n";
}

/** Zwischenstationen, Dienste am Übergang, Webserver mit vergessenem Verzeichnis und Regelwerk (dazu veraltete Fassungen). */
function hack_make_firewall(array $l, array $old = []): array
{
    $day = fn(int $ago) => date('d.m.Y', time() - $ago * 86400);
    if ($old) {
        ['relays' => $relays, 'services' => $services, 'net' => $net, 'dir' => $dir] = $old;
    } else {
        $octets = range(11, 250);
        shuffle($octets);
        $names = HACK_RELAYS;
        shuffle($names);
        $relays = [];
        foreach (array_slice($names, 0, $l['relays']) as $i => $name) {
            $relays[$name] = '10.' . $octets[$i % 3] . '.' . random_int(1, 254) . '.' . random_int(2, 250);
        }
        ksort($relays);
        do {
            $services = array_keys(HACK_SERVICES);
            shuffle($services);
            $services = array_slice($services, 0, $l['services']);
        } while (count(array_unique(array_map(fn($p) => HACK_SERVICES[$p], $services))) < 2);
        sort($services);
        $net = '10.' . $octets[3] . '.' . random_int(1, 250);
        $dir = hack_pick(['backup', '_alt', 'intern-2019', 'tmp-umzug', 'ablage']);
    }
    $good = hack_puzzle_rules($l, $relays, $services);
    $files = [];
    $age = random_int(3, 9);
    $sign = hack_pick(HACK_PEOPLE);
    // Jüngste Fassung kann ein Entwurf sein, ältere sind überholt: Es gilt die jüngste freigegebene
    $l['drafts'] >= 1 && $files['gw-' . date('Ymd', time() - 86400) . '.rules'] = hack_rules_text(hack_puzzle_rules($l, $relays, $services)['rules'], '# Stand ' . $day(1) . "\n# Freigabe: ausstehend");
    $files['gw-' . date('Ymd', time() - $age * 86400) . '.rules'] = hack_rules_text($good['rules'], '# Stand ' . $day($age) . "\n# Freigabe: $sign");
    $l['drafts'] >= 2 && $files['gw-' . date('Ymd', time() - ($age + 40) * 86400) . '.rules'] = hack_rules_text(hack_puzzle_rules($l, $relays, $services)['rules'], '# Stand ' . $day($age + 40) . "\n# Freigabe: $sign");
    return ['relays' => $relays, 'services' => $services, 'net' => $net, 'dir' => $dir, 'files' => $files, 'relay' => $good['relay'], 'port' => $good['port']];
}

// ------------------------------------------------------ Stufe 2: Kennwort

/** Freigabe mit Gruppen, Kennwortregel, Sicherung der Konten und Mails. Das Kennwort ergibt sich aus Regel und Mail, der Rest per crack. */
function hack_make_password(array $l): array
{
    $day = fn(int $ago) => date('d.m.Y', time() - $ago * 86400);
    $people = HACK_PEOPLE;
    $words = HACK_WORDS;
    shuffle($people);
    shuffle($words);
    $people = array_slice($people, 0, $l['people']);
    $login = fn(string $n) => strtolower($n[0] . explode(' ', $n)[1]);
    $target = $people[0];
    $lines = ['Mein Boot heißt jetzt endlich {w}. Die Taufe holen wir im Sommer nach.', 'Wer kann am Wochenende auf {w} aufpassen? Frisst alles, bellt wenig.', '{w} hat schon wieder das Sofa zerlegt. Ich bin heute später da.', 'Der neue Kater ist da und heißt {w}. Bilder folgen, ob ihr wollt oder nicht.',
        'Ich muss kurz zum Tierarzt, {w} hat Schokolade erwischt.', 'Mein Papagei {w} kann jetzt „Zugriff verweigert“ sagen. Kein Witz.', 'Die Kinder haben den Hamster {w} getauft. Ich durfte nicht mitreden.'];
    $chat = ['Der Drucker im zweiten Stock ist wieder kaputt. Bitte den im Erdgeschoss nehmen.', 'Kuchen in der Teeküche. Wer zuerst kommt, isst zuerst.', 'Die Schulung am Freitag fällt aus, neuer Termin folgt.', 'Bitte tragt eure Dienstzeiten bis Montag nach.'];
    shuffle($lines);
    shuffle($chat);
    $mails = [];
    $mail = function (string $from, int $ago, string $subject, string $text) use (&$mails, $day, $login): void {
        $mails[] = [$ago, "Von: $from <" . $login($from) . ">\nAn: alle\nDatum: " . $day($ago) . "\nBetreff: $subject\n\n$text\n"];
    };
    // Zielperson: ein altes und ein neues Wort; welches gilt, sagt das Datum der letzten Kennwortänderung
    $newer = random_int(15, 60);
    $older = $newer + random_int(60, 160);
    $useNew = !$l['drafts'] || random_int(0, 1) === 1;
    $changed = $useNew ? random_int(3, $newer - 5) : random_int($newer + 10, $older - 10);
    $mail($target, $newer, 'Kurze Info', str_replace('{w}', $words[0], $lines[0]));
    $l['drafts'] && $mail($target, $older, 'Privates', str_replace('{w}', $words[1], $lines[1]));
    foreach (array_slice($people, 1) as $i => $p) {
        $i < 5 ? $mail($p, random_int(5, 200), hack_pick(['Kurze Info', 'Privates', 'Heute']), str_replace('{w}', $words[$i + 2], $lines[$i % 5 + 2])) : $mail($p, random_int(5, 200), 'Hinweis', $chat[$i % 4]);
    }
    $mail($people[1], random_int(2, 12), 'Kennwörter', "Zum letzten Mal: keine Haustiere und keine Boote als Kennwort, auch nicht mit Ziffern dran.\n" . explode(' ', $target)[0] . ', du weißt, dass ich dich meine.');
    $mail(hack_pick(array_slice($people, 1)), random_int(5, 90), 'Hinweis', $chat[0]);
    usort($mails, fn($a, $b) => $b[0] <=> $a[0]);

    $word = $words[$useNew ? 0 : 1];
    $special = HACK_SPECIALS[random_int(0, strlen(HACK_SPECIALS) - 1)];
    $parts = ['Wort' => $l['leet'] ? $word[0] . strtr(substr($word, 1), ['a' => '4', 'e' => '3', 'i' => '1', 'o' => '0']) : $word];
    $l['special'] && $parts['Sonderzeichen'] = $special;
    $parts['Ziffern'] = implode('', array_map(fn() => random_int(0, 9), range(1, $l['digits'])));
    $order = array_keys($parts);
    $l['special'] && shuffle($order);
    $rule = ['Grundlage ist ein Wort, das man sich merken kann. Erster Buchstabe groß, der Rest klein.'];
    $l['leet'] && $rule[] = 'Im Wort wird a zu 4, e zu 3, i zu 1 und o zu 0. Große Buchstaben bleiben, wie sie sind.';
    $rule[] = 'Dazu genau ' . $l['digits'] . ' Ziffern' . ($l['special'] ? ' und ein Sonderzeichen aus ' . implode(' ', str_split(HACK_SPECIALS)) : '') . '.';
    $rule[] = 'Reihenfolge ohne Leerzeichen: ' . implode(', ', $order) . '.';

    // Sicherung der Konten: Kennzeichen ohne Bezug zum Kennwort, außerhalb des Spiels also nicht zu knacken
    $shadow = "# Sicherung der Konten, Stand " . $day(1) . "\n# konto:kennwort-hash:geändert am\n";
    $accounts = $phone = $groups = [];
    foreach ($people as $i => $p) {
        $accounts[$login($p)] = bin2hex(random_bytes(12));
        $phone[] = $p . ';' . $login($p) . ';' . hack_pick(['Archiv', 'Verwaltung', 'IT-Betrieb', 'Poststelle']) . ';' . random_int(100, 999);
    }
    ksort($accounts);
    foreach ($accounts as $k => $hash) {
        $shadow .= "$k:\$gh\$$hash:" . $day($k === $login($target) ? $changed : random_int(3, 220)) . "\n";
    }
    sort($phone);
    $rest = array_map($login, array_slice($people, 1));
    $groups = ['archiv:x:20:' . implode(',', array_slice($rest, 0, 2)), 'sysop:x:27:' . $login($target), 'sysop-alt:x:28:' . ($rest[1] ?? ''), 'druck:x:31:' . implode(',', array_slice($rest, -2))];
    shuffle($groups);
    $files = ['it/gruppen' => "# gruppe:x:nummer:mitglieder (sysop = Anmeldung am Rechner core)\n" . implode("\n", $groups) . "\n", 'it/konten.bak' => $shadow, 'it/kennwortregel.txt' => "Kennwortregel\n\n" . implode("\n", array_map(fn($i, $r) => ($i + 1) . '. ' . $r, array_keys($rule), $rule)) . "\n",
        'telefonliste.csv' => "Name;Konto;Abteilung;Durchwahl\n" . implode("\n", $phone) . "\n"];
    foreach ($mails as $i => $m) {
        $files['post/' . str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT) . '.eml'] = $m[1];
    }
    return ['files' => $files, 'accounts' => $accounts, 'user' => $login($target), 'password' => implode('', array_map(fn($k) => $parts[$k], $order)),
        'mask' => implode('', array_map(fn($k) => ['Wort' => $parts['Wort'], 'Sonderzeichen' => '?s', 'Ziffern' => str_repeat('?d', $l['digits'])][$k], $order)), 'tries' => 0];
}

/** Maske prüfen. @return array{0:float,1:string} Zahl der Möglichkeiten und regulärer Ausdruck */
function hack_mask(string $mask): array
{
    $space = 1.0;
    $re = '';
    $sets = ['?d' => [10, '[0-9]'], '?s' => [strlen(HACK_SPECIALS), '[' . preg_quote(HACK_SPECIALS, '/') . ']'], '?l' => [26, '[a-z]'], '?u' => [26, '[A-Z]']];
    preg_match_all('/\?[dslu]|./su', $mask, $m);
    foreach ($m[0] as $t) {
        $space *= $sets[$t][0] ?? 1;
        $re .= $sets[$t][1] ?? preg_quote($t, '/');
    }
    return [$space, '/^' . $re . '$/D'];
}

// ------------------------------------------------ Stufe 3: Speicherabbild

/** Speicherabbild mit verketteter Sitzungstabelle; genau ein Eintrag gehört root und ist noch gültig. */
function hack_make_memory(array $l): array
{
    $count = $l['chain'] + $l['orphans'];
    $slots = (int) ceil(($count * 2 + 4) / 8) * 8;
    $mem = hack_bytes(random_bytes($slots * 16));
    $base = $l['base'] ? random_int(1, 14) * 0x1000 : 0;
    foreach (['kernel: panic', 'sshd', 'root', 'audit off', 'SITZUNG', 'uid=0'] as $i => $text) {
        array_splice($mem, random_int(2, $slots - 2) * 16, strlen($text), hack_bytes($text));
    }
    $fields = ['naechste' => 2, 'marke' => 1, 'uid' => 1, 'ablauf' => 2, 'token' => 6];
    $order = array_keys($fields);
    $l['base'] && shuffle($order);
    $free = range(2, $slots - 1);
    shuffle($free);
    $pos = array_map(fn($s) => $s * 16 + random_int(0, 2) * 2, array_slice($free, 0, $count));
    $now = random_int(500, 1100);
    $key = $l['xor'] ? random_int(1, 255) : 0;
    $marke = random_int(0x21, 0xEE);
    // Rollen der Einträge: g = gesucht, a = root, aber abgelaufen, f = root, aber freigegeben, s = sonst
    $roles = array_fill(0, $l['chain'], 's');
    $goal = random_int(intdiv($l['chain'], 2), $l['chain'] - 1);
    $rest = array_values(array_diff(range(0, $l['chain'] - 1), [$goal]));
    shuffle($rest);
    foreach ($rest as $i => $k) {
        $roles[$k] = $i < 2 ? 'a' : ($i < 4 ? 'f' : 's');
    }
    $roles[$goal] = 'g';
    $answer = '';
    foreach ($pos as $i => $p) {
        $role = $roles[$i] ?? ($i % 2 ? 's' : 'o'); // o = sieht gültig aus, hängt aber nicht in der Kette
        $token = random_bytes(6);
        $next = $i + 1 < $l['chain'] ? $base + $pos[$i + 1] : ($i >= $l['chain'] && $i + 1 < $count ? $base + $pos[$i + 1] : 0);
        $value = ['naechste' => pack('v', $next), 'marke' => chr($role === 'f' ? $marke ^ random_int(1, 255) : $marke), 'uid' => chr($role === 's' ? random_int(1, 90) : 0),
            'ablauf' => pack('v', $role === 'a' ? $now - random_int(5, 400) : $now + random_int(20, 300)), 'token' => $token ^ str_repeat(chr($key), 6)];
        $raw = implode('', array_map(fn($f) => $value[$f], $order));
        array_splice($mem, $p, 12, hack_bytes($raw));
        $role === 'g' && $answer = strtoupper(bin2hex($token));
    }
    array_splice($mem, 16, 3, hack_bytes(pack('v', $base + $pos[0]) . chr($key)));
    $hex = fn(int $v, int $n = 4) => '0x' . str_pad(strtoupper(dechex($v)), $n, '0', STR_PAD_LEFT);
    $note = ['naechste' => ['u16', '', 'Adresse des nächsten Eintrags, 0 = Ende'], 'marke' => ['u8 ', '', $hex($marke, 2) . ' = belegt, alles andere = freigegeben'], 'uid' => ['u8 ', '', '0 = root'], 'ablauf' => ['u16', '', 'gültig bis (Minuten seit Mitternacht)'],
        'token' => ['u8 ', '[6]', $l['xor'] ? 'jedes Byte XOR schluessel' : 'Sitzungstoken']];
    $head = "/* Sitzungstabelle: verkettete Liste, gepackt (keine Lücken), Little-Endian */\n\nstruct kopf {            // Adresse " . $hex($base + 16) . "\n    u16 erster;          // Adresse des ersten Eintrags\n    u8  schluessel;" . ($l['xor'] ? '' : '      // unbenutzt') . "\n};\n\nstruct sitzung {\n";
    foreach ($order as $f) {
        $head .= '    ' . $note[$f][0] . ' ' . str_pad($f . $note[$f][1] . ';', 16) . ' // ' . $note[$f][2] . "\n";
    }
    return ['mem' => bin2hex(pack('C*', ...$mem)), 'base' => $base, 'header' => $head . "};\n", 'token' => $answer,
        'info' => 'Absturz um ' . sprintf('%02d:%02d', intdiv($now, 60), $now % 60) . " Uhr\nAbbild: core.dump, " . $slots * 16 . ' Byte ab Adresse ' . $hex($base) . "\nAufbau der Sitzungstabelle: /usr/include/sitzung.h\n"];
}

// ---------------------------------------------- Stufe 4: Versiegelung umkehren

/** Skript, das den Hauptschlüssel versiegelt, und das Ergebnis. Der Spieler schreibt die Umkehrung. */
function hack_make_seal(array $l): array
{
    $hex = fn(int $v) => '0x' . str_pad(strtoupper(dechex($v)), 2, '0', STR_PAD_LEFT);
    [$add, $xor, $rol, $mul, $rol2] = [random_int(9, 250), random_int(9, 250), random_int(1, 7), random_int(2, 11), hack_pick([1, 2, 3, 5, 6, 7])];
    $pool = [['b = b ^ k', 'b = b ^ k'], ["b = (b + $add) & 255", "b = (b - $add) & 255"], ["b = rol(b, $rol)", "b = ror(b, $rol)"], ["b = (b + i * $mul) & 255", "b = (b - i * $mul) & 255"], ['b = b ^ ' . $hex($xor), 'b = b ^ ' . $hex($xor)], ["b = ror(b, $rol2)", "b = rol(b, $rol2)"]];
    $ops = array_slice($pool, 0, $l['ops']);
    do {
        shuffle($ops);
        $text = implode("\n", array_column($ops, 0));
    } while (preg_match('/ro[lr].*\n.*ro[lr]/', $text) || preg_match('/\^.*\n.*\^/', $text)); // sonst ließen sich zwei Schritte zusammenziehen
    $step = [null, ['k = b', 'k = c'], ['k = (k * 3 + b) & 255', 'k = (k * 3 + c) & 255']][$l['feedback']];
    $k = random_int(1, 255);
    $code = fn(string $var, string $first, array $body) => "k = " . $hex($k) . "\ni = 0\nfor $var in data:\n" . implode('', array_map(fn($x) => "    $x\n", array_filter([$first, ...$body]))) . "    i = i + 1\n    out(b)\n";
    $seal = $code('b', '', [...array_column($ops, 0), $step[0] ?? '']);
    $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $plain = 'KEY' . implode('', array_map(fn($i) => ($i % 4 ? '' : '-') . $abc[random_int(0, strlen($abc) - 1)], range(0, $l['key'] * 4 - 1)));
    return ['code' => "# seal.gx: versiegelt den Hauptschlüssel, Ergebnis in tresor.key\n" . $seal, 'data' => bin2hex(pack('C*', ...Gx::run($seal, hack_bytes($plain))['out'])), 'key' => $plain,
        'inverse' => $code('c', 'b = c', [...array_reverse(array_column($ops, 1)), $step[1] ?? ''])];
}

// --------------------------------------------------- Prüfwertkette der Spuren

function hack_make_audit(): array
{
    return ['start' => random_int(1, 255), 'k' => random_int(1, 255), 'r' => random_int(1, 7)];
}

/** Prüfwert einer Zeile aus dem Prüfwert davor (dasselbe rechnet chain.gx). */
function hack_audit_sum(array $a, int $prev, array $payload): int
{
    foreach ($payload as $b) {
        $x = $prev ^ $b;
        $prev = (((($x << $a['r']) | ($x >> (8 - $a['r']))) & 255) + $a['k']) & 255;
    }
    return $prev;
}

/** Nutzdaten einer Spur (fest je Zeile; verschleierte Zeilen haben andere). */
function hack_audit_payload(int $traceId, string $what = 'line'): array
{
    return array_slice(hack_bytes(hash('sha256', $what . ':' . $traceId . ':' . forensics_mark('audit', (string) $traceId), true)), 0, 4);
}

/** Protokoll mit Prüfwerten: nr => [Spur|null, Nutzdaten, Prüfwert, Prüfwert davor]. Verwischte Zeilen fehlen, am Ende steht der Abschluss. */
function hack_audit_lines(array $a, array $traces): array
{
    $out = [];
    $prev = $a['start'];
    foreach ($traces as $i => $t) {
        if ($t['state'] === 'wiped') {
            continue;
        }
        $data = hack_audit_payload((int) $t['id']);
        $sum = hack_audit_sum($a, $prev, $data);
        if ($t['state'] === 'masked') {
            $data = hack_audit_mask($a, $t, $prev, $sum);
        }
        $out[$i + 1] = [$t, $data, $sum, $prev];
        $prev = $sum;
    }
    $end = [0xAA, 0x55, 0xAA, 0x55];
    $out[0] = [null, $end, hack_audit_sum($a, $prev, $end), $prev];
    return $out;
}

/** Nutzdaten der falschen Fährte: drei feste Bytes und das eine Füllbyte, mit dem der Prüfwert gleich bleibt. */
function hack_audit_mask(array $a, array $t, int $prev, int $sum): array
{
    $data = array_slice(hack_audit_payload((int) $t['id'], 'mask'), 0, 3);
    for ($x = 0; $x < 256; $x++) {
        if (hack_audit_sum($a, $prev, [...$data, $x]) === $sum) {
            break;
        }
    }
    return [...$data, $x];
}

/** Aufgabe zu einer Zeile: Prüfwert davor, folgende Zeile, richtige Eingaben zum Entfernen (wipe) und Verschleiern (mask). null = keine solche Zeile. */
function hack_audit_task(array $a, array $traces, int $nr): ?array
{
    $lines = hack_audit_lines($a, $traces);
    if ($nr < 1 || !isset($lines[$nr])) {
        return null;
    }
    [$t, , $sum, $prev] = $lines[$nr];
    $order = array_keys($lines); // Abschluss (0) steht am Ende
    $i = array_search($nr, $order, true);
    $next = $order[$i + 1];
    $decoy = hack_audit_mask($a, $t, $prev, $sum);
    return ['trace' => $t, 'first' => $i === 0, 'before' => $i ? $order[$i - 1] : 0, 'sum' => $sum, 'next' => $next, 'follow' => $lines[$next][1], 'decoy' => array_slice($decoy, 0, 3), 'wipe' => hack_audit_sum($a, $prev, $lines[$next][1]), 'mask' => $decoy[3]];
}

/** Befehle, die die aktuelle Stufe lösen (für den Hauptadministrator zum Ausprobieren und für die Tests). */
function hack_solution(array $h): array
{
    $s = json_decode((string) $h['state'], true) ?: [];
    return $h['status'] !== 'session' ? [] : match ((int) $h['stage']) {
        1 => ['tunnel ' . $s['fw']['relay'] . ' gw:' . $s['fw']['port']],
        2 => ['ssh ' . $s['pw']['user'] . '@core', $s['pw']['password']],
        3 => ['su ' . $s['mem']['token']],
        4 => ['unlock ' . $s['seal']['key']],
        default => [],
    };
}

// ------------------------------------------------------------ Kommandozeile

/** Eine Zeile ausführen. Gibt [Sitzung, Antwort für die Seite] zurück. */
function hack_shell(array $h, string $line): array
{
    $sh = new HackShell($h);
    $line = mb_check_encoding($line, 'UTF-8') ? $line : '';
    $sh->input(mb_substr(trim(preg_replace('/[\x00-\x1F]+/', ' ', $line)), 0, 400));
    return $sh->finish();
}

/** Datei aus dem Editor speichern. */
function hack_shell_save(array $h, string $path, string $text): array
{
    $sh = new HackShell($h);
    $sh->save($path, str_replace("\r\n", "\n", $text));
    return $sh->finish();
}

/** Begrüßung und Stand beim Öffnen der Seite. */
function hack_shell_hello(array $h): array
{
    $sh = new HackShell($h);
    $sh->hello();
    return $sh->reply();
}

final class HackShell
{
    private array $s;
    private array $out = [];
    private array $row = [];
    /** @var callable[] nach dem Speichern */
    private array $after = [];
    private array $extra = [];
    private array $l;
    private array $cfg;

    private const HELP = [
        'Allgemein' => ['help' => 'diese Übersicht', 'man <befehl>' => 'Anleitung mit Beispiel', 'status' => 'Rückverfolgung und Stand', 'clear' => 'Bildschirm leeren', 'exit' => 'Verbindung trennen'],
        'Dateien' => ['ls [ordner]' => 'Inhalt anzeigen', 'cd <ordner>' => 'Ordner wechseln', 'cat <datei>' => 'Textdatei lesen', 'grep <text> <datei|ordner>' => 'Zeilen suchen', 'xxd <datei> [adresse] [länge]' => 'Bytes anzeigen', 'cp <datei> <neu>' => 'nach Hause kopieren', 'edit <datei>' => 'Editor', 'rm <datei>' => 'eigene Datei löschen'],
        'Code' => ['gx <skript> [datei|bytes]' => 'eigenes Skript ausführen (man gx)', 'calc <ausdruck>' => 'rechnen, z. B. calc 0x4F ^ 0x1C', 'ipcalc <netz>' => 'Bereich eines Netzes, z. B. 10.4.0.0/14'],
        'Angriff' => ['connect [ziel]' => 'Ziel wählen', 'nmap <netz|rechner>' => 'Rechner und Dienste suchen', 'curl, wget <adresse>' => 'Webseite abrufen, speichern', 'tunnel <station> gw:<port>' => 'durch die Firewall', 'crack <konto> <maske>' => 'Kennwort durchprobieren', 'ssh <konto>@<rechner>' => 'anmelden', 'su <token>' => 'root werden', 'unlock <schlüssel>' => 'Tresor öffnen'],
    ];
    private const HELP_IN = ['Im System' => ['select …, insert …, delete …' => 'Datenbank (man sql)', 'view <nummer>' => 'Dokument ansehen', 'log' => 'eigene Spuren im Protokoll', 'wipe <zeile> [prüfwert]' => 'Spur entfernen (man wipe)', 'mask <zeile> [füllbyte]' => 'falsche Fährte legen (man mask)']];

    private const MAN = [
        'nmap' => "nmap <netz>      zeigt alle Rechner im Netz, z. B. nmap 10.20.30.0/24\nnmap <rechner>   zeigt offene Dienste, z. B. nmap www\nNicht unsichtbar: Jeder Lauf treibt die Rückverfolgung.",
        'curl' => "curl <rechner>/<pfad>   ruft eine Seite ab, z. B. curl www/\nwget <rechner>/<pfad>   speichert sie in ~\nWas Suchmaschinen nicht finden sollen, steht meist in robots.txt.",
        'tunnel' => "tunnel <station> gw:<port>   baut den Weg durch die Firewall, z. B. tunnel falke gw:443\nStationen und ihre Adressen stehen in ~/stationen.txt. Ob TCP oder UDP, ergibt sich aus dem Dienst (nmap gw).\nWelche Verbindung erlaubt ist, steht im Regelwerk: man fw",
        'fw' => "Regelwerke stehen in Dateien *.rules. Es gilt die jüngste freigegebene Fassung.\n:EINGANG DROP           Vorgabe: Was auf keine Regel passt, wird abgewiesen.\n-s 10.4.0.0/14          Absender in diesem Netz (ipcalc rechnet den Bereich aus)\n-p udp                  nur dieses Protokoll\n--dport / --dports      nur diese Ports\n-j ACCEPT / -j DROP     durchlassen / abweisen\nFehlt eine Angabe, ist sie egal. Von oben nach unten: Die ERSTE passende Regel entscheidet.",
        'crack' => "crack <konto> <maske>   probiert alle Kennwörter, die auf die Maske passen, gegen die Sicherung der Konten.\n?d Ziffer, ?s Sonderzeichen, ?l kleiner, ?u großer Buchstabe. Alles andere steht für sich selbst.\nBeispiel: crack mmuster Rex?d?d\nZu viele Möglichkeiten dauern zu lange. Je mehr, desto lauter.",
        'ssh' => "ssh <konto>@<rechner>   Anmeldung, das Kennwort wird danach abgefragt. Ein falsches Kennwort fällt auf.",
        'xxd' => "xxd <datei> [adresse] [länge]   zeigt Bytes, z. B. xxd core.dump 0x2040 32\nLittle-Endian: Das niederwertige Byte steht zuerst. 34 12 bedeutet 0x1234.",
        'su' => "su <token>   übernimmt eine Sitzung. Der Token hat 12 Hex-Zeichen. Ein falscher Token leert den Speicher.",
        'unlock' => "unlock <schlüssel>   öffnet den Tresor mit dem Hauptschlüssel im Klartext.",
        'gx' => "gx <skript> <datei>        data enthält die Bytes der Datei, z. B. gx unseal.gx /root/tresor.key\ngx <skript> 4F 1C A0       data enthält diese Bytes (hexadezimal)\nEigene Skripte laufen auf deinem Rechner, das hört niemand.\n\nDie Sprache ähnelt Python:\n  x = data[0]              Bytes heißen data, das erste ist data[0], data[1:] ist der Rest\n  for b in data:           Schleife, der Block darunter ist eingerückt\n  for i in range(256):     0 bis 255\n  while x != 0:\n  if x == 3:   elif …:   else:   break   continue\n  + - * // %   & | ^ ~   << >>   == != < > <= >=   and or not   0x1F\n  l = l + [b]              an eine Liste anhängen\nFunktionen: len(l)  range(a, b)  rol(b, n)  ror(b, n)  hex(x)  chr(x)  print(…)  out(b)\n  rol/ror drehen die 8 Bits eines Bytes nach links/rechts, out(b) gibt ein Byte aus.\n  Unter 0 oder über 255? & 255 schneidet auf ein Byte zu.\nBeispiel: cat ~/beispiel.gx",
        'edit' => "edit <datei>   öffnet eine eigene Datei neben der Konsole. Strg+S speichert, Esc schließt.",
        'sql' => "select * from akten where name like '%muster%'\nselect * from akten where nr = 12\nselect * from eintraege where akte = 12\nselect * from dokumente where name like '%muster%'      auch: nummer = '…' oder akte = 12\nselect * from personal\nselect * from arten                                     Dokument- und Eintragsarten\ninsert into dokumente (art, akte) values ('schreiben', 12)    akte weglassen = neue Person\ninsert into eintraege (akte) values (12)\ndelete from dokumente where nummer = '…'\ndelete from eintraege where id = 34\nLesen kostet 3 bis 4 % Rückverfolgung, Ändern 10 bis 15 %.",
        'log' => "log   zeigt, was die Ermittler der Justiz später sehen. Jede Zeile hat vier Bytes Nutzdaten und einen Prüfwert,\nin den der Prüfwert der Zeile davor eingeht. Gerechnet wird mit /etc/audit/chain.gx, K und der Anfangswert stehen in audit.conf.",
        'wipe' => "wipe <zeile>              zeigt, was fehlt\nwipe <zeile> <prüfwert>   entfernt die Zeile\nDie Zeile danach folgt dann auf die Zeile davor. Ihr neuer Prüfwert (hexadezimal) muss stimmen.\nFehlerfrei ist nichts zu sehen, nach einem Fehler bleibt eine Lücke.",
        'mask' => "mask <zeile>              zeigt die neue Zeile mit einer offenen Stelle\nmask <zeile> <füllbyte>   legt die falsche Fährte\nGesucht ist das Byte (hexadezimal), mit dem der Prüfwert der Zeile gleich bleibt. Es gibt genau eins von 256.",
    ];

    public function __construct(private array $h)
    {
        $this->s = json_decode((string) $h['state'], true) ?: [];
        $this->s += ['cwd' => HACK_HOME, 'files' => [], 'ask' => '', 'n' => 0];
        $this->l = HACK_LEVELS[$h['level']];
        $this->cfg = hack_settings();
        // Sitzungen, die vor einem Update begonnen haben
        $stage = (int) $h['stage'];
        $stage >= 1 && $this->s['fw'] ??= hack_make_firewall($this->l);
        $stage >= 2 && $this->s['pw'] ??= hack_make_password($this->l);
        $stage >= 3 && $this->s['mem'] ??= hack_make_memory($this->l);
        $stage >= 4 && $this->s['seal'] ??= hack_make_seal($this->l);
        $h['status'] === 'access' && $this->s['audit'] ??= hack_make_audit();
    }

    // -------------------------------------------------------------- Ablauf

    public function input(string $line): void
    {
        $ask = $this->s['ask'];
        $this->s['ask'] = '';
        if ($line === '' && $ask === '') {
            return;
        }
        if (++$this->s['n'] > 2000) {
            $this->say('Der Puffer ist voll. Mehr Eingaben nimmt diese Leitung nicht an.', 'bad');
            return;
        }
        hack_log((int) $this->h['id'], 'cmd', ['faction_id' => $this->h['faction_id'], 'label' => ($ask !== '' ? 'Kennwort: ' : '') . $line, 'details' => mb_strlen($line) > 180 ? $line : '']);
        if ($ask !== '' && $line === '') {
            $this->say('Abgebrochen.', 'dim');
            return;
        }
        if ($ask !== '') {
            $this->login($ask, $line);
            return;
        }
        // Verkettung mit | nur für die Filter dahinter
        $parts = preg_split('/\s+\|\s+(?=(?:[^\'"]|\'[^\']*\'|"[^"]*")*$)/u', $line) ?: [$line];
        $this->run(array_shift($parts));
        foreach ($parts as $p) {
            $this->filter(...$this->words($p));
        }
    }

    /** Speichern und Antwort bauen. */
    public function finish(): array
    {
        if (!hack_open($this->h)) {
            return [$this->h, $this->reply()];
        }
        $n = hack_save($this->h, $this->row + ['state' => json_encode($this->s, JSON_UNESCAPED_UNICODE)]);
        if (!$n) {
            $this->h = hack_tick(hack_by_id((int) $this->h['id']));
            $this->out = [];
            $this->extra = [];
            $this->say('Die Leitung hat geruckelt. Bitte noch einmal.', 'bad');
            return [$this->h, $this->reply()];
        }
        $this->h = $n;
        foreach ($this->after as $fn) {
            $fn($n);
        }
        $this->h = hack_tick(hack_by_id((int) $n['id']));
        return [$this->h, $this->reply()];
    }

    public function reply(): array
    {
        $h = $this->h;
        $open = hack_open($h);
        $cwd = $this->s['cwd'];
        $who = ['ghost@relay', 'ghost@relay', 'ghost@relay', ($this->s['pw']['user'] ?? 'ghost') . '@core', 'root@core', 'root@core'][min(5, (int) $h['stage'])];
        return ['lines' => $this->out, 'open' => $open, 'status' => $h['status'], 'stage' => (int) $h['stage'], 'trace' => round(hack_trace($h), 2), 'rate' => $h['status'] === 'session' && (int) $h['stage'] > 0 ? $this->l['rate'] : 0,
            'left' => $h['status'] === 'access' ? max(0, strtotime((string) $h['expires_at']) - time()) : null, 'changes' => $h['status'] === 'access' ? hack_changes_left($h) : null,
            'prompt' => $this->s['ask'] !== '' ? 'Kennwort:' : $who . ':' . $this->short($cwd) . ((int) $h['stage'] >= 4 ? '#' : '$'), 'secret' => $this->s['ask'] !== '',
            'words' => $open ? $this->completions() : []] + $this->extra;
    }

    public function hello(): void
    {
        if ($this->h['status'] === 'access') {
            $this->say('Wieder in der Konsole. help zeigt die Befehle.', 'dim');
            return;
        }
        $this->say("ghost 4.1   verbunden über ein geliehenes Netz\nhelp zeigt die Befehle, cat notizen.txt erklärt den Weg hinein.");
        (int) $this->h['stage'] === 0 && $this->targets();
    }

    private function say(string $text, string $class = '', int $delay = 0): void
    {
        foreach (explode("\n", rtrim($text, "\n")) as $i => $t) {
            $this->out[] = [$t, $class, $i === 0 ? $delay : 0];
        }
    }

    /** Lauter Schritt: treibt die Rückverfolgung. */
    private function noise(float $percent): void
    {
        if ($this->h['status'] === 'session' && (int) $this->h['stage'] > 0) {
            $this->row['trace'] = min(100, ($this->row['trace'] ?? hack_trace($this->h)) + $percent);
            $this->row['trace_at'] = now();
        }
    }

    /** Fehler auf einer Stufe: Rückverfolgung springt, die Aufgabe wird ausgetauscht. */
    private function miss(string $text, string $key = '', ?array $new = null): void
    {
        $this->noise($this->l['miss']);
        $this->row['mistakes'] = (int) $this->h['mistakes'] + 1;
        $new && $this->s[$key] = $new;
        $stage = (int) $this->h['stage'];
        $this->after[] = fn(array $n) => hack_log((int) $n['id'], 'miss', ['faction_id' => $n['faction_id'], 'label' => HACK_STAGES[$stage], 'details' => 'Rückverfolgung ' . round((float) $n['trace']) . ' %']);
        $this->say($text, 'bad', 600);
    }

    /** Stufe geschafft: nächste Aufgabe anlegen oder Zugriff geben. */
    private function advance(): void
    {
        $stage = (int) $this->h['stage'];
        $trace = $this->row['trace'] ?? hack_trace($this->h);
        $this->row = ['stage' => $stage + 1, 'trace' => $trace, 'trace_at' => now()] + $this->row;
        match ($stage) {
            1 => $this->s['pw'] = hack_make_password($this->l),
            2 => $this->s['mem'] = hack_make_memory($this->l),
            3 => $this->s['seal'] = hack_make_seal($this->l),
            default => $this->s['audit'] = hack_make_audit(),
        };
        if ($stage === count(HACK_STAGES)) {
            // Im System: Rückverfolgung halbiert, ab jetzt zählt jeder Schritt und die Uhr
            $this->row = ['status' => 'access', 'trace' => round($trace / 2, 1), 'access_at' => now(), 'expires_at' => date('Y-m-d H:i:s', time() + $this->cfg['access_minutes'] * 60)] + $this->row;
        }
        $this->after[] = function (array $n) use ($stage, $trace): void {
            hack_log((int) $n['id'], 'stage', ['faction_id' => $n['faction_id'], 'label' => HACK_STAGES[$stage], 'details' => 'Rückverfolgung ' . round($trace) . ' %, Fehlversuche ' . (int) $n['mistakes']]);
            if ($n['status'] === 'access') {
                hack_log((int) $n['id'], 'access', ['faction_id' => $n['faction_id'], 'label' => faction_by_id((int) $n['faction_id'])['name'] ?? '']);
                (int) $n['mistakes'] > 0 && hack_trace_add($n, 'miss', (int) $n['mistakes'] . ' abgewiesene Anmeldungen');
            }
        };
    }

    /** Befehlszeile zerlegen; Anführungszeichen halten zusammen. */
    private function words(string $line): array
    {
        preg_match_all('/"([^"]*)"|\'([^\']*)\'|(\S+)/u', $line, $m, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        return [array_map(fn($x) => $x[1] ?? $x[2] ?? $x[3] ?? '', $m)];
    }

    private function run(string $line): void
    {
        $in = $this->h['status'] === 'access';
        if ($in && preg_match('/^(select|insert|delete)\b/i', $line)) {
            $this->sql(rtrim($line, '; '));
            return;
        }
        $a = $this->words($line)[0];
        $cmd = mb_strtolower((string) array_shift($a));
        $x = $a[0] ?? '';
        $stage = (int) $this->h['stage'];
        switch ($cmd) {
            case 'help': case '?': case 'hilfe':
                $this->help($in);
                break;
            case 'man':
                isset(self::MAN[$x]) ? $this->say(self::MAN[$x]) : $this->say($x === '' ? 'Welcher Befehl? Seiten: ' . implode(' ', array_keys(self::MAN)) : 'Keine Seite zu „' . $x . '“. Seiten: ' . implode(' ', array_keys(self::MAN)), 'dim');
                break;
            case 'clear':
                $this->extra['clear'] = true;
                break;
            case 'exit': case 'logout': case 'quit':
                $this->extra['quit'] = true;
                break;
            case 'status':
                $this->say('Ziel: ' . ($stage ? faction_by_id((int) $this->h['faction_id'])['name'] ?? '' : 'keins') . ($stage ? ($in ? ', du bist im System' : ', Sperre ' . $stage . ' von ' . count(HACK_STAGES) . ': ' . HACK_STAGES[$stage]) : '')
                    . "\nRückverfolgung: " . round($this->row['trace'] ?? hack_trace($this->h)) . ' %, Fehlversuche: ' . (int) $this->h['mistakes'] . ($in ? "\nÄnderungen übrig: " . hack_changes_left($this->h) : ''));
                break;
            case 'pwd':
                $this->say($this->s['cwd']);
                break;
            case 'whoami':
                $this->say($stage >= 4 ? 'root' : ($stage === 3 ? $this->s['pw']['user'] : 'ghost'));
                break;
            case 'echo':
                $this->say(implode(' ', $a) ?: ' ');
                break;
            case 'ls': case 'dir': case 'cd': case 'cat': case 'less': case 'xxd': case 'hexdump': case 'grep': case 'cp': case 'rm': case 'edit': case 'nano': case 'vi': case 'vim':
                $this->files_cmd(['dir' => 'ls', 'less' => 'cat', 'hexdump' => 'xxd', 'nano' => 'edit', 'vi' => 'edit', 'vim' => 'edit'][$cmd] ?? $cmd, array_values(array_filter($a, fn($v) => !in_array($v, ['-l', '-la', '-al', '-a', '-i', '-r', '-n', '-ri', '-rn'], true))));
                break;
            case 'gx': case 'python': case 'python3':
                $this->gx($a);
                break;
            case 'calc':
                try {
                    $v = Gx::calc(implode(' ', $a));
                    $this->say($v . '   ' . ($v < 0 ? '-' : '') . '0x' . strtoupper(dechex(abs($v))) . '   0b' . decbin($v & 0xFFFFFFFF));
                } catch (GxError $e) {
                    $this->say($e->getMessage(), 'bad');
                }
                break;
            case 'ipcalc':
                if (preg_match('#^(\d{1,3}(?:\.\d{1,3}){3})/(\d{1,2})$#', $x, $m) && ip2long($m[1]) !== false && $m[2] >= 1 && $m[2] <= 32) {
                    $net = hack_net(hack_ip($m[1]), (int) $m[2]);
                    $this->say(long2ip($net) . ' bis ' . long2ip($net + (1 << (32 - (int) $m[2])) - 1));
                } else {
                    $this->say('Beispiel: ipcalc 10.4.0.0/14', 'dim');
                }
                break;
            case 'connect': case 'targets':
                $this->connect($x);
                break;
            case 'nmap': case 'curl': case 'wget': case 'tunnel': case 'crack': case 'hashcat': case 'ssh': case 'su': case 'sudo': case 'unlock':
                if ($stage === 0) {
                    $this->say('Kein Ziel gewählt. connect zeigt, was erreichbar ist.', 'dim');
                    break;
                }
                match ($cmd) {
                    'nmap' => $this->nmap($a), 'curl', 'wget' => $this->curl($x, $cmd === 'wget'), 'tunnel' => $this->tunnel($a), 'crack', 'hashcat' => $this->crack($a), 'ssh' => $this->ssh($x), 'su', 'sudo' => $this->su($x), 'unlock' => $this->unlock($x),
                };
                break;
            case 'log': case 'wipe': case 'mask': case 'view':
                if (!$in) {
                    $this->say($cmd . ' gibt es erst im System.', 'dim');
                    break;
                }
                $cmd === 'view' ? $this->view($x) : $this->audit($cmd, $a);
                break;
            case 'select': case 'insert': case 'delete':
                $this->say('Keine Verbindung zur Datenbank. Die gibt es erst im System.', 'dim');
                break;
            default:
                $this->say($cmd . ': Befehl nicht gefunden (help)', 'bad');
        }
    }

    private function help(bool $in): void
    {
        foreach ($in ? self::HELP_IN + array_diff_key(self::HELP, ['Angriff' => 1]) : self::HELP as $head => $list) {
            $this->say($head, 'hi');
            foreach ($list as $c => $t) {
                $this->say('  ' . $this->pad($c, 32) . $t);
            }
        }
        $this->say('Tab ergänzt, Pfeil hoch holt alte Zeilen, | grep und | head filtern Ausgaben.', 'dim');
    }

    /** Filter hinter | : grep, head, tail, wc */
    private function filter(array $a): void
    {
        $cmd = (string) array_shift($a);
        $a = array_values(array_filter($a, fn($v) => $v !== '-i' && $v !== '-n'));
        $n = max(1, abs((int) ($a[0] ?? 10)));
        $this->out = match ($cmd) {
            'grep' => array_values(array_filter($this->out, fn($l) => mb_stripos($l[0], (string) ($a[0] ?? '')) !== false)),
            'head' => array_slice($this->out, 0, $n),
            'tail' => array_slice($this->out, -$n),
            'wc' => [[count($this->out) . ' Zeilen', '', 0]],
            default => [['Hinter | geht nur grep, head, tail oder wc.', 'bad', 0]],
        };
    }

    private function pad(string $t, int $n): string
    {
        return $t . str_repeat(' ', max(1, $n - mb_strwidth($t)));
    }

    /** Tabelle mit ausgerichteten Spalten. */
    private function table(array $head, array $rows, string $empty = 'Keine Treffer.'): void
    {
        if (!$rows) {
            $this->say($empty, 'dim');
            return;
        }
        $rows = array_map(fn($r) => array_map(fn($v) => mb_strimwidth(trim(preg_replace('/\s+/u', ' ', (string) $v)), 0, 60, '…'), array_values($r)), $rows);
        $w = array_map(fn($i) => max(mb_strwidth($head[$i]), ...array_map(fn($r) => mb_strwidth($r[$i]), $rows)) + 2, array_keys($head));
        $line = fn(array $r) => rtrim(implode('', array_map(fn($v, $n) => $this->pad($v, $n), $r, $w)));
        $this->say($line($head), 'hi');
        foreach ($rows as $r) {
            $this->say($line($r));
        }
    }

    // ------------------------------------------------------------- Dateien

    /** Alle sichtbaren Dateien: Pfad => Inhalt. Binärdateien siehe binary(). */
    private function files(): array
    {
        $stage = (int) $this->h['stage'];
        $f = $this->s['files'] + [HACK_HOME . '/notizen.txt' => self::NOTES, HACK_HOME . '/beispiel.gx' => self::EXAMPLE];
        if (isset($this->s['fw'])) {
            $f[HACK_HOME . '/stationen.txt'] ??= "# Rechner, über die du gehen kannst\n" . implode('', array_map(fn($n, $ip) => $this->pad($n, 10) . $ip . "\n", array_keys($this->s['fw']['relays']), $this->s['fw']['relays']));
        }
        foreach ($stage >= 2 ? $this->s['pw']['files'] ?? [] : [] as $p => $t) {
            $f['/srv/share/' . $p] = $t;
        }
        if ($stage >= 3) {
            $f += ['/usr/include/sitzung.h' => $this->s['mem']['header'], '/var/crash/info.txt' => $this->s['mem']['info'], '/var/crash/core.dump' => hex2bin($this->s['mem']['mem'])];
        }
        if ($stage >= 4) {
            $f += ['/root/seal.gx' => $this->s['seal']['code'], '/root/tresor.key' => hex2bin($this->s['seal']['data']), '/root/liesmich' => "Der Hauptschlüssel öffnet den Tresor (unlock). Klartext beginnt mit KEY-.\nseal.gx hat ihn versiegelt, tresor.key ist das Ergebnis. Ein Skript zum Öffnen gibt es absichtlich nicht.\n"];
        }
        if (isset($this->s['audit'])) {
            $a = $this->s['audit'];
            $f += ['/etc/audit/chain.gx' => "# Prüfwert einer Zeile im Protokoll\n# data[0] = Prüfwert der Zeile davor, dahinter die vier Bytes Nutzdaten\nK = 0          # geheim, der echte Wert steht in audit.conf\ns = data[0]\nfor b in data[1:]:\n    s = rol(s ^ b, {$a['r']})\n    s = (s + K) & 255\nprint(hex(s))\n",
                '/etc/audit/audit.conf' => "# Prüfwertkette\nanfang = 0x" . sprintf('%02X', $a['start']) . "    # gilt als Prüfwert vor der ersten Zeile\nK      = 0x" . sprintf('%02X', $a['k']) . "\n"];
        }
        ksort($f);
        return $f;
    }

    private function binary(string $path): bool
    {
        return in_array($path, ['/var/crash/core.dump', '/root/tresor.key'], true);
    }

    private function short(string $path): string
    {
        return $path === HACK_HOME ? '~' : (str_starts_with($path, HACK_HOME . '/') ? '~' . substr($path, strlen(HACK_HOME)) : $path);
    }

    private function path(string $p): string
    {
        $p = $p === '~' || str_starts_with($p, '~/') ? HACK_HOME . substr($p, 1) : ($p !== '' && $p[0] === '/' ? $p : $this->s['cwd'] . '/' . $p);
        $out = [];
        foreach (explode('/', $p) as $x) {
            if ($x === '..') {
                array_pop($out);
            } elseif ($x !== '' && $x !== '.') {
                $out[] = $x;
            }
        }
        return '/' . implode('/', $out);
    }

    /** Unterordner und Dateien eines Ordners, null = gibt es nicht. */
    private function children(string $dir): ?array
    {
        $prefix = rtrim($dir, '/') . '/';
        $out = [];
        foreach ($this->files() as $p => $t) {
            if (str_starts_with($p, $prefix)) {
                $rest = explode('/', substr($p, strlen($prefix)));
                $out[$rest[0] . (count($rest) > 1 ? '/' : '')] = count($rest) > 1 ? null : strlen($t);
            }
        }
        return $out ?: null;
    }

    private function files_cmd(string $cmd, array $a): void
    {
        $files = $this->files();
        $x = $a[0] ?? '';
        $p = $this->path($x);
        if ($x === '' && !in_array($cmd, ['ls', 'cd'], true)) {
            $this->say('Datei fehlt (help)', 'dim');
            return;
        }
        if ($cmd === 'ls') {
            $list = isset($files[$p]) ? [basename($p) => strlen($files[$p])] : $this->children($p);
            if (!$list) {
                $this->say($x . ': gibt es nicht', 'bad');
                return;
            }
            foreach ($list as $n => $size) {
                $this->say(str_pad($size === null ? '' : (string) $size, 7, ' ', STR_PAD_LEFT) . '  ' . $n, $size === null ? 'hi' : '');
            }
            return;
        }
        if ($cmd === 'cd') {
            $p = $x === '' ? HACK_HOME : $p;
            $this->children($p) || $p === '/' ? $this->s['cwd'] = $p : $this->say($x . ': kein Ordner', 'bad');
            return;
        }
        if ($cmd === 'grep') {
            $this->grep($x, $a[1] ?? '', $files);
            return;
        }
        if ($cmd === 'edit') {
            if (isset($files[$p]) && !str_starts_with($p, HACK_HOME . '/')) {
                $this->say('Nur lesbar. Kopieren: cp ' . $x . ' ~/', 'bad');
            } elseif ($this->own($p)) {
                $this->extra['edit'] = ['file' => $this->short($p), 'text' => $files[$p] ?? ''];
            }
            return;
        }
        if (!isset($files[$p])) {
            $this->say($x . ': ' . ($this->children($p) ? 'ist ein Ordner' : 'gibt es nicht'), 'bad');
            return;
        }
        if ($cmd === 'cat') {
            foreach ($a as $one) {
                $q = $this->path($one);
                if ($this->binary($q)) {
                    $this->say($one . ' ist keine Textdatei (xxd)', 'bad');
                } elseif (isset($files[$q])) {
                    foreach (explode("\n", rtrim($files[$q], "\n")) as $l) {
                        $this->say($l === '' ? ' ' : $l, str_starts_with(ltrim($l), '#') || str_starts_with(ltrim($l), '/*') ? 'dim' : '');
                    }
                } else {
                    $this->say($one . ': gibt es nicht', 'bad');
                }
            }
        } elseif ($cmd === 'xxd') {
            $this->xxd($p, $files[$p], $a[1] ?? '', $a[2] ?? '');
        } elseif ($cmd === 'cp') {
            $to = $this->path($a[1] ?? '~');
            $to = $to === HACK_HOME ? HACK_HOME . '/' . basename($p) : $to;
            if ($this->binary($p)) {
                $this->say('Nicht nötig: gx und xxd lesen die Datei auch von hier.', 'dim');
            } elseif ($this->own($to)) {
                $this->s['files'][$to] = $files[$p];
                $this->say($this->short($to) . ' angelegt');
            }
        } elseif ($cmd === 'rm') {
            if (isset($this->s['files'][$p])) {
                unset($this->s['files'][$p]);
                $this->say('gelöscht');
            } else {
                $this->say($x . ': darfst du nicht löschen', 'bad');
            }
        }
    }

    /** Darf unter diesem Namen eine eigene Datei liegen? */
    private function own(string $p): bool
    {
        if (!preg_match('#^' . HACK_HOME . '/[A-Za-z0-9_-][A-Za-z0-9_.-]{0,40}$#', $p)) {
            $this->say('Eigene Dateien liegen in ~ und heißen z. B. unseal.gx', 'bad');
            return false;
        }
        if (!isset($this->s['files'][$p]) && count($this->s['files']) >= 12) {
            $this->say('Mehr als 12 eigene Dateien gehen nicht (rm).', 'bad');
            return false;
        }
        return true;
    }

    public function save(string $path, string $text): void
    {
        $p = $this->path($path);
        if (++$this->s['n'] > 2000) {
            $this->say('Der Puffer ist voll.', 'bad');
        } elseif (!mb_check_encoding($text, 'UTF-8') || strlen($text) > Gx::MAX_SOURCE) {
            $this->say('Zu lang, höchstens ' . Gx::MAX_SOURCE . ' Zeichen.', 'bad');
        } elseif ($this->own($p)) {
            $this->s['files'][$p] = $text;
            hack_log((int) $this->h['id'], 'cmd', ['faction_id' => $this->h['faction_id'], 'label' => 'gespeichert: ' . $this->short($p), 'details' => $text]);
            $this->say($this->short($p) . ' gespeichert', 'dim');
            $this->extra['saved'] = true;
        }
    }

    private function grep(string $needle, string $where, array $files): void
    {
        $p = $this->path($where === '' ? '.' : $where);
        $n = 0;
        foreach ($files as $f => $t) {
            if (($f !== $p && !str_starts_with($f, rtrim($p, '/') . '/')) || $this->binary($f)) {
                continue;
            }
            foreach (explode("\n", $t) as $l) {
                if ($needle !== '' && mb_stripos($l, $needle) !== false && $n++ < 200) {
                    $this->say(($f === $p ? '' : $this->short($f) . ': ') . $l);
                }
            }
        }
        $n || $this->say('Nichts gefunden.', 'dim');
    }

    /** Zahl aus der Befehlszeile (0x… oder dezimal). */
    private function num(string $v): ?int
    {
        return preg_match('/^0x[0-9a-f]{1,6}$/i', $v) ? (int) hexdec(substr($v, 2)) : (preg_match('/^\d{1,7}$/', $v) ? (int) $v : null);
    }

    private function xxd(string $p, string $raw, string $from, string $len): void
    {
        $base = $p === '/var/crash/core.dump' ? $this->s['mem']['base'] : 0;
        $start = $from === '' ? $base : $this->num($from);
        $n = $len === '' ? ($from === '' ? strlen($raw) : 16) : $this->num($len);
        if ($start === null || $n === null || $start < $base || $start >= $base + strlen($raw)) {
            $this->say('Adressen von ' . sprintf('0x%04X bis 0x%04X', $base, $base + strlen($raw) - 1) . ', z. B. xxd ' . basename($p) . ' ' . sprintf('0x%04X', $base) . ' 32', 'bad');
            return;
        }
        $part = substr($raw, $start - $base, min($n, 4096));
        foreach (str_split($part, 16) as $i => $row) {
            $this->say(sprintf('%04X  ', $start + $i * 16) . str_pad(strtoupper(implode(' ', str_split(bin2hex($row), 2))), 48) . ' ' . preg_replace('/[^\x20-\x7E]/', '.', $row));
        }
    }

    private function gx(array $a): void
    {
        $files = $this->files();
        $p = $this->path($a[0] ?? '');
        if (($a[0] ?? '') === '' || !isset($files[$p]) || $this->binary($p)) {
            $this->say(($a[0] ?? '') === '' ? 'Beispiel: gx beispiel.gx 4F 1C (man gx)' : $a[0] . ': kein Skript', 'bad');
            return;
        }
        $data = [];
        foreach (array_slice($a, 1) as $v) {
            $q = $this->path($v);
            if (isset($files[$q])) {
                array_push($data, ...hack_bytes($files[$q]));
            } elseif (preg_match('/^(?:0x)?([0-9a-f]{1,2})$/i', $v, $m)) {
                $data[] = (int) hexdec($m[1]);
            } else {
                $this->say($v . ': weder Datei noch Byte (00 bis FF)', 'bad');
                return;
            }
        }
        $r = Gx::run($files[$p], $data);
        foreach ($r['print'] as $l) {
            $this->say($l === '' ? ' ' : $l);
        }
        if ($r['out']) {
            foreach (array_chunk($r['out'], 16) as $row) {
                $this->say(str_pad(implode(' ', array_map(fn($b) => sprintf('%02X', $b), $row)), 48) . ' ' . implode('', array_map(fn($b) => $b >= 32 && $b < 127 ? chr($b) : '.', $row)));
            }
            // Lesbares zusätzlich am Stück
            count($r['out']) > 3 && !array_filter($r['out'], fn($b) => $b < 32 || $b > 126) && $this->say('Text: ' . implode('', array_map('chr', $r['out'])), 'ok');
        }
        $r['error'] !== '' ? $this->say($r['error'], 'bad') : ($r['print'] || $r['out'] || $this->say('fertig, ohne Ausgabe', 'dim'));
    }

    /** Wörter für die Tab-Taste. */
    private function completions(): array
    {
        $cmd = [];
        foreach ($this->h['status'] === 'access' ? self::HELP_IN + self::HELP : self::HELP as $list) {
            foreach (array_keys($list) as $c) {
                array_push($cmd, ...array_map(fn($x) => explode(' ', $x)[0], explode(', ', $c)));
            }
        }
        return ['cmd' => $cmd, 'files' => array_keys($this->children($this->s['cwd']) ?? []), 'paths' => array_values(array_filter(array_keys($this->files()), fn($p) => !str_starts_with($p, HACK_HOME . '/')))];
    }

    // ------------------------------------------------------------- Angriff

    private function targets(): void
    {
        $this->say('Erreichbare Ziele:', 'hi');
        foreach (array_keys(json_decode((string) $this->h['targets'], true) ?: []) as $id) {
            $f = faction_by_id((int) $id);
            $this->say('  connect ' . $this->pad(mb_strtolower($f['short'] ?: (string) $id), 10) . $f['name']);
        }
    }

    private function connect(string $x): void
    {
        if ((int) $this->h['stage'] > 0) {
            $this->say('Du bist schon verbunden: ' . (faction_by_id((int) $this->h['faction_id'])['name'] ?? ''), 'dim');
            return;
        }
        $targets = json_decode((string) $this->h['targets'], true) ?: [];
        foreach ($targets as $id => $badge) {
            $f = faction_by_id((int) $id);
            if ($x !== '' && in_array(mb_strtolower($x), [(string) $id, mb_strtolower((string) $f['short'])], true)) {
                $this->s['fw'] = $fw = hack_make_firewall($this->l);
                $this->row = ['faction_id' => (int) $id, 'stage' => 1, 'round' => 1, 'trace' => 0, 'trace_at' => now()];
                $this->after[] = function (array $n) use ($id, $f, $badge): void {
                    hack_log((int) $n['id'], 'target', ['faction_id' => (int) $id, 'label' => $f['name']]);
                    hack_trace_connect($n, (int) $badge);
                };
                $rate = rtrim(rtrim(number_format($this->l['rate'], 1, ',', ''), '0'), ',');
                $this->say('Verbinde …', 'dim', 500);
                $this->say($f['name'] . ', öffentliches Netz ' . $fw['net'] . '.0/24', 'ok', 700);
                $this->say('Dahinter liegt das Behördennetz mit dem Rechner core. Der einzige Übergang ist gw.');
                $this->say("Die Rückverfolgung läuft: $rate % je Minute, {$this->l['miss']} % je Fehler. Bei 100 % kennen sie deinen Anschluss.", 'warn');
                return;
            }
        }
        $x === '' || $this->say($x . ': nicht erreichbar', 'bad');
        $this->targets();
    }

    /** Kurzname eines Rechners im öffentlichen Netz ('' = gibt es nicht). */
    private function host(string $x): string
    {
        $x = mb_strtolower(preg_replace('#^https?://#i', '', $x));
        $net = $this->s['fw']['net'];
        foreach (['www' => 10, 'mx' => 25, 'gw' => 1, 'ns' => 53, 'karten' => 40] as $n => $o) {
            if ($x === $n || $x === "$net.$o") {
                return $n;
            }
        }
        return $x === 'core' && (int) $this->h['stage'] >= 2 ? 'core' : '';
    }

    private function nmap(array $a): void
    {
        $x = array_values(array_filter($a, fn($v) => !str_starts_with($v, '-')))[0] ?? '';
        $fw = $this->s['fw'];
        $this->noise(1.5);
        if ($x === $fw['net'] . '.0/24' || $x === $fw['net'] . '.0') {
            $this->say('Suche in ' . $fw['net'] . '.0/24 …', 'dim', 900);
            $this->table(['Adresse', 'Rechner', 'Hinweis'], [[$fw['net'] . '.1', 'gw', 'Übergang ins Behördennetz'], [$fw['net'] . '.10', 'www', 'Webserver'], [$fw['net'] . '.25', 'mx', 'Post'], [$fw['net'] . '.40', 'karten', 'Webserver'], [$fw['net'] . '.53', 'ns', 'Namensdienst']]);
            return;
        }
        $host = $this->host($x);
        if ($host === '') {
            $this->say($x === '' ? 'Beispiel: nmap ' . $fw['net'] . '.0/24' : $x . ': antwortet nicht', 'bad', 600);
            return;
        }
        $this->say('Prüfe ' . $host . ' …', 'dim', 900);
        $names = [22 => 'ssh', 443 => 'https', 1433 => 'datenbank', 3389 => 'fernwartung', 8443 => 'verwaltung', 500 => 'ipsec', 1194 => 'vpn', 4500 => 'ipsec-nat', 5060 => 'telefonie'];
        $this->table(['Port', 'Zustand', 'Dienst'], match ($host) {
            'gw' => array_map(fn($p) => [$p . '/' . HACK_SERVICES[$p], 'gefiltert', $names[$p]], $fw['services']),
            'www', 'karten' => [['80/tcp', 'offen', 'http'], ['443/tcp', 'offen', 'https']],
            'mx' => [['25/tcp', 'offen', 'smtp']],
            'ns' => [['53/udp', 'offen', 'dns']],
            default => [['22/tcp', 'offen', 'ssh, nur Gruppe sysop']],
        });
    }

    private function curl(string $x, bool $keep): void
    {
        $x = preg_replace('#^https?://#i', '', $x);
        [$host, $path] = [$this->host(explode('/', $x)[0]), trim(implode('/', array_slice(explode('/', $x), 1)), '/')];
        $fw = $this->s['fw'];
        $this->noise(0.5);
        if (!in_array($host, ['www', 'karten'], true)) {
            $this->say($x === '' ? 'Beispiel: curl www/' : 'Keine Webseite unter ' . $x, 'bad', 300);
            return;
        }
        $name = faction_by_id((int) $this->h['faction_id'])['name'] ?? '';
        $page = $host === 'karten' ? ['' => "<title>Liegenschaften</title>\n<p>Der Kartendienst ist nur aus dem Behördennetz erreichbar.</p>"] : [
            '' => "<!doctype html>\n<title>$name</title>\n<h1>$name</h1>\n<p>Sprechzeiten nach Vereinbarung.</p>\n<!-- Umzug auf den neuen Server fertig, alte Ordner noch entfernen -->",
            'robots.txt' => "User-agent: *\nDisallow: /suche/\nDisallow: /{$fw['dir']}/", 'suche' => '<p>Kein Suchbegriff.</p>', 'index.html' => 'siehe /',
            $fw['dir'] => "Index von /{$fw['dir']}/\n" . implode("\n", array_map(fn($f, $t) => $this->pad((string) $f, 26) . strlen($t), array_keys($fw['files']), $fw['files']))];
        foreach ($host === 'www' ? $fw['files'] : [] as $f => $t) {
            $page[$fw['dir'] . '/' . $f] = $t;
        }
        if ($keep && isset($page[$path]) && $path !== '') {
            if ($this->own($to = HACK_HOME . '/' . basename($path))) {
                $this->s['files'][$to] = $page[$path];
                $this->say($this->short($to) . ' gespeichert', '', 300);
            }
            return;
        }
        isset($page[$path]) ? $this->say($page[$path], '', 300) : $this->say('404 Nicht gefunden', 'bad', 300);
    }

    private function tunnel(array $a): void
    {
        $fw = $this->s['fw'];
        if ((int) $this->h['stage'] !== 1) {
            $this->say('Der Tunnel steht schon.', 'dim');
            return;
        }
        if (count($a) < 2 || !isset($fw['relays'][$a[0]]) || !preg_match('#^(?:gw|' . preg_quote($fw['net'], '#') . '\.1):(\d{1,5})(?:/(?:tcp|udp))?$#i', $a[1], $m)) {
            $this->say(isset($a[0]) && !isset($fw['relays'][$a[0]]) ? $a[0] . ': unbekannte Station (cat ~/stationen.txt)' : 'Beispiel: tunnel ' . array_key_first($fw['relays']) . ' gw:443', 'bad');
            return;
        }
        $this->say('Baue Tunnel über ' . $a[0] . ' (' . $fw['relays'][$a[0]] . ') auf …', 'dim', 1200);
        if (!in_array((int) $m[1], $fw['services'], true)) {
            $this->noise(2);
            $this->say('Auf Port ' . $m[1] . ' lauscht kein Dienst (nmap gw).', 'bad', 600);
            return;
        }
        if ($a[0] !== $fw['relay'] || (int) $m[1] !== $fw['port']) {
            $this->miss('Abgewiesen. Die Firewall hat dich bemerkt und ihr Regelwerk getauscht. Die neue Sicherung liegt schon am alten Platz.', 'fw', hack_make_firewall($this->l, $fw));
            return;
        }
        $this->advance();
        $this->say('Tunnel steht. Freigabe eingehängt: /srv/share', 'ok', 800);
        $this->say('Nächster Rechner: core (ssh). Dort dürfen sich nur Konten der Gruppe sysop anmelden.');
    }

    private function crack(array $a): void
    {
        $pw = $this->s['pw'] ?? null;
        if (!$pw) {
            $this->say('Du hast noch keine Konten. Erst durch die Firewall.', 'dim');
            return;
        }
        if (count($a) !== 2 || !isset($pw['accounts'][mb_strtolower($a[0])])) {
            $this->say(isset($a[1]) && count($a) === 2 ? $a[0] . ': steht nicht in der Sicherung' : 'Beispiel: crack mmuster Rex?d?d (man crack)', 'bad');
            return;
        }
        [$space, $re] = hack_mask($a[1]);
        $number = number_format($space, 0, ',', '.');
        if ($space > $this->l['crack']) {
            $sec = $space / $this->l['crack'] * 240;
            $this->say("$number Möglichkeiten, Dauer etwa " . ($sec > 172800 ? number_format($sec / 86400, 0, ',', '.') . ' Tage' : ($sec > 7200 ? round($sec / 3600) . ' Stunden' : max(5, round($sec / 60)) . ' Minuten')) . '. Das ist zu lang, die Maske muss enger werden.', 'bad');
            return;
        }
        $this->noise(1 + 3 * $space / $this->l['crack']);
        $this->say("$number Möglichkeiten …", 'dim', 500);
        foreach ([31, 68, 94] as $p) {
            $this->say("  $p %", 'dim', 500);
        }
        mb_strtolower($a[0]) === $pw['user'] && preg_match($re, $pw['password']) ? $this->say('Treffer: ' . $pw['password'], 'ok', 500) : $this->say('Kein Treffer.', 'bad', 500);
    }

    private function ssh(string $x): void
    {
        if ((int) $this->h['stage'] !== 2) {
            $this->say((int) $this->h['stage'] < 2 ? 'core ist von hier nicht erreichbar. Erst durch die Firewall.' : 'Du bist schon angemeldet.', 'dim');
            return;
        }
        if (!preg_match('/^([a-z0-9._-]{1,30})@core$/i', $x, $m)) {
            $this->say('Beispiel: ssh mmuster@core', 'bad');
            return;
        }
        $this->s['ask'] = mb_strtolower($m[1]);
    }

    private function login(string $user, string $password): void
    {
        $pw = $this->s['pw'];
        if ($user === $pw['user'] && hash_equals($pw['password'], $password)) {
            $this->advance();
            $this->say("Willkommen auf core, $user.", 'ok', 700);
            $this->say('Hinweis: Nach dem Absturz liegt ein Abbild in /var/crash. Bitte nicht anfassen, die IT kümmert sich.');
            return;
        }
        if (++$pw['tries'] >= 3) {
            $this->miss('Anmeldung abgelehnt. Nach drei Versuchen wurden alle Kennwörter geändert, die Freigabe ist neu.', 'pw', hack_make_password($this->l));
            return;
        }
        $this->miss('Anmeldung abgelehnt.', 'pw', $pw);
    }

    private function su(string $x): void
    {
        $token = strtoupper(preg_replace('/[^0-9a-f]/i', '', $x));
        if ((int) $this->h['stage'] !== 3) {
            $this->say((int) $this->h['stage'] < 3 ? 'Dafür musst du auf core angemeldet sein.' : 'Du bist schon root.', 'dim');
        } elseif (strlen($token) !== 12) {
            $this->say('Der Token hat 12 Hex-Zeichen, z. B. su 0A1B2C3D4E5F', 'bad');
        } elseif ($token !== $this->s['mem']['token']) {
            $this->miss('Ungültige Sitzung. Der Rechner hat seinen Speicher geleert und ein neues Abbild geschrieben.', 'mem', hack_make_memory($this->l));
        } else {
            $this->advance();
            $this->say('Sitzung übernommen. Du bist root.', 'ok', 700);
            $this->say('Die Akten liegen im Tresor. Mehr dazu in /root');
        }
    }

    private function unlock(string $x): void
    {
        if ((int) $this->h['stage'] !== 4) {
            $this->say((int) $this->h['stage'] < 4 ? 'Das darf nur root.' : 'Der Tresor ist offen.', 'dim');
        } elseif (!preg_match('/^KEY(-[A-Z0-9]{4})+$/', strtoupper($x))) {
            $this->say('Das ist kein Hauptschlüssel. Er sieht aus wie KEY-XXXX-XXXX', 'bad');
        } elseif (strtoupper($x) !== $this->s['seal']['key']) {
            $this->miss('Falscher Schlüssel. Der Tresor wurde neu versiegelt.', 'seal', hack_make_seal($this->l));
        } else {
            $this->advance();
            $this->say('Der Tresor ist offen. Du bist im System.', 'ok', 900);
            $this->say('Die Verbindung hält ' . $this->cfg['access_minutes'] . ' Minuten. Was du hier anlegst, ist echt hinterlegt und besteht jede Prüfung.');
            $this->say('man sql zeigt die Abfragen, log deine Spuren.');
        }
    }

    // ----------------------------------------------------------- im System

    private function step(string $action, array $x): void
    {
        $this->h = hack_step($this->h, $action, $x);
    }

    /** Nur feste Muster, nichts davon geht an die Datenbank. */
    private function sql(string $line): void
    {
        $value = "(?:'([^']*)'|\"([^\"]*)\"|(\\d+))";
        if (preg_match('/^select\s+[\w*, ()]+?\s+from\s+(\w+)(?:\s+where\s+(\w+)\s*(=|like)\s*' . $value . ')?(?:\s+limit\s+\d+)?$/iu', $line, $m)) {
            $this->select(mb_strtolower($m[1]), mb_strtolower($m[2] ?? ''), trim(($m[4] ?? '') . ($m[5] ?? '') . ($m[6] ?? ''), '% '));
        } elseif (preg_match('/^delete\s+from\s+(\w+)\s+where\s+(\w+)\s*=\s*' . $value . '$/iu', $line, $m)) {
            $this->delete(mb_strtolower($m[1]), mb_strtolower($m[2]), trim(($m[3] ?? '') . ($m[4] ?? '') . ($m[5] ?? '')));
        } elseif (preg_match('/^insert\s+into\s+(\w+)(?:\s*\(([^)]*)\)\s*values\s*\(([^)]*)\))?$/iu', $line, $m)) {
            $split = fn(string $v) => $v === '' ? [] : array_map(fn($x) => trim($x, " '\""), explode(',', $v));
            [$cols, $vals] = [array_map('mb_strtolower', $split($m[2] ?? '')), $split($m[3] ?? '')];
            count($cols) === count($vals) ? $this->insert(mb_strtolower($m[1]), $cols ? array_combine($cols, $vals) : []) : $this->say('Spalten und Werte passen nicht zusammen.', 'bad');
        } else {
            $this->say('Syntaxfehler (man sql)', 'bad');
        }
    }

    private function select(string $table, string $col, string $v): void
    {
        $title = fn(array $d) => doc_type($d['type'])['title'] ?? $d['type'];
        $fid = (int) $this->h['faction_id'];
        if ($table === 'arten') {
            $this->table(['art', 'dokument'], array_map(fn($k, $t) => [$k, $t['title']], array_keys($t = hack_types($fid)), $t));
            module_enabled('records') && $this->say('Eintragsarten: ' . implode(', ', entry_types(faction_kind())), 'dim');
            return;
        }
        if ($this->cfg['read'] !== 1) {
            $this->say('Lesen ist auf dieser Verbindung gesperrt.', 'bad');
            return;
        }
        if ($table === 'personal') {
            $staff = hack_issuers($fid, '');
            $this->step('staff', ['label' => 'Personal']);
            $this->table(['dienstnummer', 'name', 'rang'], array_map(fn($u) => [$u['badge_number'], user_display($u), user_rank_name($u)], $staff));
            return;
        }
        $id = ctype_digit($v) ? (int) $v : 0;
        if (($table === 'akten' && $col === 'nr') || (in_array($table, ['eintraege', 'dokumente'], true) && $col === 'akte')) {
            $r = one('SELECT * FROM patients WHERE id = ? AND merged_into IS NULL AND ' . fw(), [$id]);
            if (!$r) {
                $this->say('Keine Akte ' . $v, 'dim');
                return;
            }
            $this->step('view_record', ['object_type' => 'patient', 'object_id' => $id, 'label' => patient_name($r)]);
            $table === 'akten' ? $this->record($r) : ($table === 'eintraege' ? $this->entries($id) : $this->documents(all('SELECT * FROM documents WHERE patient_id = ? ORDER BY issued_at DESC LIMIT 60', [$id]), $title));
            return;
        }
        if (mb_strlen($v) >= 2 && $table === 'akten' && in_array($col, ['name', 'buergerid'], true)) {
            $rows = hack_find_records($v);
            $this->step('search', ['label' => 'Akten: ' . $v, 'details' => count($rows) . ' Treffer']);
            $this->table(['nr', 'name', 'geboren', 'buergerid'], array_map(fn($r) => [$r['id'], patient_name($r, true), fmt_date($r['dob']), $r['citizen_id']], $rows));
        } elseif (mb_strlen($v) >= 2 && $table === 'dokumente' && in_array($col, ['name', 'nummer', 'pruefcode'], true)) {
            $rows = hack_find_documents($v);
            $this->step('search', ['label' => 'Dokumente: ' . $v, 'details' => count($rows) . ' Treffer']);
            $this->documents($rows, $title);
        } else {
            $this->say(in_array($table, ['akten', 'dokumente', 'eintraege'], true) ? 'Ohne passende Bedingung sind es zu viele Zeilen (man sql)' : 'Tabelle ' . $table . ' gibt es nicht. Tabellen: akten, eintraege, dokumente, personal, arten', 'bad');
        }
    }

    private function record(array $r): void
    {
        foreach (['Akte' => str_pad((string) $r['id'], 6, '0', STR_PAD_LEFT), 'Name' => patient_name($r), 'Geburtsdatum' => fmt_date($r['dob']), 'Bürger-ID' => $r['citizen_id'], 'Telefon' => $r['phone'], 'Anschrift' => $r['address'], 'Beruf' => $r['occupation']]
            + (faction_kind() === 'medical' ? ['Blutgruppe' => $r['blood_type'], 'Allergien' => $r['allergies']] : []) as $k => $v) {
            (string) $v === '' || $this->say($this->pad($k, 14) . str_replace("\n", ', ', (string) $v));
        }
        $this->say('Einträge: ' . (int) scalar('SELECT COUNT(*) FROM entries WHERE patient_id = ?', [$r['id']]) . ', Dokumente: ' . (int) scalar('SELECT COUNT(*) FROM documents WHERE patient_id = ?', [$r['id']]), 'dim');
    }

    private function entries(int $record): void
    {
        $rows = all('SELECT e.*, u.name AS author FROM entries e LEFT JOIN users u ON u.id = e.created_by WHERE e.patient_id = ? ORDER BY e.occurred_at DESC, e.id DESC LIMIT 60', [$record]);
        foreach ($rows as $e) {
            $locked = $e['confidential'] && $this->cfg['confidential'] !== 1;
            $this->say('id ' . $e['id'] . '  ' . fmt_datetime($e['occurred_at']) . '  ' . ($locked ? 'Vertraulicher Eintrag' : $e['type'] . ': ' . $e['title']) . ($e['author'] ? '  (' . $e['author'] . ')' : ''), 'hi');
            $this->say($locked ? '    zusätzlich verschlüsselt' : '    ' . str_replace("\n", "\n    ", trim((string) $e['content'])), $locked ? 'dim' : '');
        }
        $rows || $this->say('Keine Einträge.', 'dim');
    }

    private function documents(array $rows, callable $title): void
    {
        $this->table(['nummer', 'dokument', 'person', 'datum'], array_map(function ($d) use ($title) {
            $p = json_decode((string) $d['patient_snapshot'], true) ?: [];
            return [$d['number'], $title($d), $p ? patient_name($p) : '', fmt_date($d['issued_at'])];
        }, $rows), 'Keine Dokumente.');
        $rows && $this->say('view <nummer> zeigt ein Dokument.', 'dim');
    }

    private function document(string $number): ?array
    {
        $d = $number !== '' ? one('SELECT * FROM documents WHERE number = ? AND ' . fw() . ' ORDER BY id DESC LIMIT 1', [mb_strtoupper($number)]) : null;
        $d || $this->say($number === '' ? 'Dokumentnummer fehlt.' : 'Kein Dokument ' . $number, 'bad');
        return $d;
    }

    private function view(string $number): void
    {
        if ($this->cfg['read'] !== 1) {
            $this->say('Lesen ist auf dieser Verbindung gesperrt.', 'bad');
        } elseif ($d = $this->document($number)) {
            $this->extra['go'] = ['v' => 'doc', 'id' => (int) $d['id']];
        }
    }

    /** Anlegen öffnet die Eingabemaske des Dokuments bzw. Eintrags. */
    private function insert(string $table, array $x): void
    {
        $record = (int) ($x['akte'] ?? 0);
        if ($this->cfg['create'] !== 1) {
            $this->say('Anlegen ist auf dieser Verbindung gesperrt.', 'bad');
        } elseif (hack_changes_left($this->h) < 1) {
            $this->say('Mehr Änderungen lässt die Verbindung nicht zu.', 'bad');
        } elseif ($record && !one('SELECT id FROM patients WHERE id = ? AND merged_into IS NULL AND archived_at IS NULL AND ' . fw(), [$record])) {
            $this->say('Keine Akte ' . $record, 'bad');
        } elseif ($table === 'dokumente') {
            $art = mb_strtolower((string) ($x['art'] ?? ''));
            isset(hack_types((int) $this->h['faction_id'])[$art]) ? $this->extra['go'] = ['v' => 'newdoc', 'type' => $art] + ($record ? ['r' => $record] : [])
                : $this->say($art === '' ? 'Art fehlt (select * from arten)' : 'Art ' . $art . ' gibt es hier nicht (select * from arten)', 'bad');
        } elseif ($table === 'eintraege' && module_enabled('records')) {
            $this->extra['go'] = ['v' => 'newentry'] + ($record ? ['r' => $record] : []);
        } else {
            $this->say('In ' . $table . ' lässt sich nichts anlegen.', 'bad');
        }
    }

    private function delete(string $table, string $col, string $v): void
    {
        if ($this->cfg['delete'] !== 1) {
            $this->say('Löschen ist auf dieser Verbindung gesperrt.', 'bad');
        } elseif (hack_changes_left($this->h) < 1) {
            $this->say('Mehr Änderungen lässt die Verbindung nicht zu.', 'bad');
        } elseif ($table === 'dokumente' && $col === 'nummer') {
            if ($d = $this->document($v)) {
                if (!isset(hack_types((int) $this->h['faction_id'])[$d['type']])) {
                    $this->say('Diese Dokumentart ist gegen Löschen gesichert.', 'bad');
                    return;
                }
                hack_delete_document((int) $this->h['id'], $d);
                $this->step('delete_document', ['logged' => 1]);
                $this->say('1 Zeile gelöscht: ' . $d['number'], 'ok', 400);
            }
        } elseif ($table === 'eintraege' && $col === 'id') {
            $e = fone('entries', (int) $v);
            if (!$e || ($e['confidential'] && $this->cfg['confidential'] !== 1)) {
                $this->say($e ? 'Dieser Eintrag ist zusätzlich verschlüsselt.' : 'Kein Eintrag ' . $v, 'bad');
                return;
            }
            hack_delete_entry((int) $this->h['id'], $e);
            $this->step('delete_entry', ['logged' => 1]);
            $this->say('1 Zeile gelöscht.', 'ok', 400);
        } else {
            $this->say("Löschen geht so: delete from dokumente where nummer = '…' oder delete from eintraege where id = …", 'bad');
        }
    }

    // ------------------------------------------------------------- Spuren

    private function audit(string $cmd, array $a): void
    {
        if ((int) $this->h['no_traces'] === 1 || $this->cfg['traces'] !== 1) {
            $this->say('Hier wird kein Protokoll geführt.', 'dim');
            return;
        }
        $hex = fn(array $b) => implode(' ', array_map(fn($x) => sprintf('%02X', $x), $b));
        $traces = hack_traces((int) $this->h['id']);
        if ($cmd === 'log') {
            $lines = hack_audit_lines($this->s['audit'], $traces);
            $end = $lines[0];
            unset($lines[0]);
            $this->say('Zeile  Nutzdaten     Prüfwert  Inhalt', 'hi');
            foreach ($lines as $nr => [$t, $data, $sum]) {
                $this->say($this->pad((string) $nr, 7) . $hex($data) . '   ' . sprintf('%02X', $sum) . '        ' . (TRACE_KINDS[$t['kind']] ?? '') . ': ' . ($t['state'] === 'masked' ? $t['shown'] : $t['label']) . ($t['fixed'] ? '  [gesperrt]' : ''), $t['state'] === 'masked' ? 'dim' : '');
            }
            $this->say('Ende   ' . $hex($end[1]) . '   ' . sprintf('%02X', $end[2]), 'dim');
            return;
        }
        $nr = (int) ($a[0] ?? 0);
        $x = hack_audit_task($this->s['audit'], $traces, $nr);
        if (!$x || $x['trace']['fixed'] || $x['trace']['state'] !== 'clear' || $this->cfg['wipe'] !== 1) {
            $this->say(!$x ? 'Welche Zeile? (log)' : 'Diese Zeile lässt sich nicht mehr ändern.', 'bad');
            return;
        }
        if (!isset($a[1])) {
            $cmd === 'wipe' ? $this->say(($x['next'] ? 'Zeile ' . $x['next'] : 'Der Abschluss') . ' (' . $hex($x['follow']) . ') folgt dann auf ' . ($x['first'] ? 'den Anfang der Kette' : 'Zeile ' . $x['before']) . ". Neuer Prüfwert?\nwipe $nr <prüfwert>")
                : $this->say('Neue Nutzdaten: ' . $hex($x['decoy']) . ' ??, Prüfwert muss ' . sprintf('%02X', $x['sum']) . " bleiben. Füllbyte?\nmask $nr <füllbyte>");
            return;
        }
        $value = preg_match('/^(?:0x)?([0-9a-f]{1,2})$/i', $a[1], $m) ? (int) hexdec($m[1]) : -1;
        if ($value < 0) {
            $this->say('Ein Byte von 00 bis FF, hexadezimal.', 'bad');
            return;
        }
        $ok = $value === $x[$cmd];
        [$this->h, $text] = hack_trace_edit($this->h, $x['trace'], $cmd, $ok);
        if (!$ok) {
            // Neuer Schlüssel: Durchprobieren bringt nichts
            $this->s['audit'] = hack_make_audit();
        }
        $this->say($text, $ok ? 'ok' : 'bad', 500);
    }

    private const NOTES = <<<'TXT'
Vier Sperren, dann bist du im System der Behörde. Jede Sekunde und jeder Fehler hilft ihnen, dich zu finden.

1  Firewall        connect, dann das öffentliche Netz absuchen (nmap, curl). Irgendwo hat jemand das Regelwerk
                   vergessen. Es lässt genau eine Verbindung von deinen Stationen zu einem Dienst durch. (man fw, man tunnel)
2  Zugangscode     Auf der Freigabe herausfinden, welches Konto sich an core anmelden darf und wie dieser Mensch sein
                   Kennwort baut. Den Rest erledigt crack. (man crack, man ssh)
3  Speicherabbild  Im Absturzabbild steckt eine offene Sitzung von root. Der Kette folgen, nicht raten. (man xxd, man su)
4  Hauptschlüssel  Der Schlüssel zum Tresor ist versiegelt, das Skript dazu liegt daneben. Schreib die Umkehrung.
                   (man gx, edit, unlock)

Im System laufen ein paar Minuten. Lesen und Ändern mit SQL (man sql), danach die eigenen Spuren (log, wipe, mask).
Mit einem eigenen Skript geht fast alles schneller als von Hand.
TXT;

    private const EXAMPLE = <<<'GX'
# Beispiel: gx beispiel.gx 4B 45 59
summe = 0
for b in data:
    summe = (summe + b) & 255
    if b >= 0x41 and b <= 0x5A:
        print(hex(b), chr(b))
    out(b ^ 0x20)
print("Summe", hex(summe))
GX;
}
