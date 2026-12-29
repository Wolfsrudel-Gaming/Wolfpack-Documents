<?php
declare(strict_types=1);
defined('SAMS_ROOT') || exit;

/**
 * Fälscherwerkbank: Handarbeit statt Tastendrücken. Nach dem Fälscherrechner liegt das ausgefüllte Dokument auf dem Tisch
 * (public/bench.php). Welche Handgriffe nötig sind, steht im Arbeitsplan: Farbe mischen, Druckplatten passgenau legen, mit dem
 * Skalpell schneiden, stempeln, Unterschrift nachziehen, bei Ausweisen Lichtbild, Hologrammfolie und Laminieren.
 *
 * Die Seite meldet je Handgriff nur Messwerte (wo der Stempel sitzt, wie der Schnitt läuft …). Bewertet wird hier. Aus denselben
 * Werten entstehen die Fehler, die man dem fertigen Blatt ansieht: Ein schief gesetzter Stempel sitzt auch später schief.
 *
 * Erfahrung: Jede gelungene Fälschung bringt Punkte. Je Stufe gibt es einen empfohlenen Rang; wer darunter liegt, zittert mehr,
 * hat weniger Spielraum und verliert Qualität. Ein erster Ausweis geht deshalb fast immer schief.
 */

/** Ränge der Erfahrung: ab so vielen Punkten. */
const FORGERY_RANKS = [['Anfänger', 0], ['Lehrling', 40], ['Geübt', 140], ['Könner', 350], ['Profi', 800], ['Meisterfälscher', 1600]];

/** Handgriffe in Arbeitsreihenfolge: Name, Name bei Karten, Mindestzeit in Sekunden (schneller schafft es niemand mit der Hand). */
const FORGERY_STEPS = [
    'paper' => ['Papier aussuchen', 'Rohling aussuchen', 2], 'ink' => ['Farbe mischen', '', 4], 'print' => ['Drucken', '', 4],
    'photo' => ['Lichtbild einsetzen', '', 2], 'stamp' => ['Stempeln', '', 2], 'sign' => ['Unterschreiben', '', 1], 'micro' => ['Mikroschrift', '', 3],
    'foil' => ['Hologrammfolie', '', 4], 'laminate' => ['Laminieren', '', 6], 'cut' => ['Zuschneiden', '', 3], 'dry' => ['Trocknen', '', 4],
];
/** Welche Handgriffe zuerst dazukommen, wenn eine Stufe nur wenige verlangt. */
const FORGERY_STEP_ORDER = ['sheet' => ['sign', 'paper', 'stamp', 'ink', 'print', 'cut', 'micro', 'dry'], 'card' => ['photo', 'foil', 'laminate', 'ink', 'print', 'paper', 'micro', 'cut', 'stamp', 'sign']];
const FORGERY_MAX_STEPS = 8;

/** Durchlässigkeit eines Tropfens je Farbe (Rot, Grün, Blau). Dieselben Werte stehen in bench.js. */
const FORGERY_INKS = [[.80, .955, .985], [.965, .80, .93], [.995, .975, .78], [.86, .86, .86]];

// ------------------------------------------------------------------ Erfahrung

function forgery_experience_on(): bool
{
    return setting('forgery_experience', '1') === '1';
}

/** Rang zu einem Punktestand: 0 … 5. */
function forgery_rank(int $points): int
{
    $rank = 0;
    foreach (FORGERY_RANKS as $i => [, $from]) {
        $rank = $points >= $from ? $i : $rank;
    }
    return $rank;
}

/** Erfahrung gehört zur Spielfigur (ESX-Kennung), ohne Kennung zur Lizenz. */
function forgery_skill_key(string $character, string $license): string
{
    return mb_substr($character !== '' ? $character : $license, 0, 190);
}

/** Stand der Erfahrung für Anzeige und Skripte. */
function forgery_skill(string $key): array
{
    $row = $key !== '' ? one('SELECT * FROM forgery_skills WHERE skill_key = ?', [$key]) : null;
    $points = (int) ($row['points'] ?? 0);
    $rank = forgery_rank($points);
    return ['enabled' => forgery_experience_on(), 'rank' => $rank, 'name' => FORGERY_RANKS[$rank][0], 'points' => $points, 'from' => FORGERY_RANKS[$rank][1], 'next' => FORGERY_RANKS[$rank + 1][1] ?? null,
        'made' => (int) ($row['made'] ?? 0), 'good' => (int) ($row['good'] ?? 0), 'failed' => (int) ($row['failed'] ?? 0), 'best' => (int) ($row['best'] ?? 0)];
}

/** Punkte für ein Stück: gute Arbeit zählt voll, misslungene kaum. Wer nur noch weit unter seinem Können arbeitet, lernt wenig dazu. */
function forgery_skill_gain(string $level, int $quality, bool $ok, int $rank): int
{
    $l = forgery_levels()[$level] ?? null;
    if (!$l) {
        return 0;
    }
    $share = !$ok ? .15 : ($quality >= 80 ? 1.2 : ($quality >= 60 ? 1 : ($quality >= 40 ? .5 : .25)));
    $lead = $rank - $l['rank'];
    return (int) round(FORGERY_LEVELS[$level]['points'] * $share * ($lead <= 1 ? 1 : ($lead === 2 ? .5 : .2)) * max(0, (int) setting('forgery_experience_pace', '100')) / 100);
}

/** Ergebnis verbuchen. Gibt Punkte und Rang vorher/nachher zurück. */
function forgery_skill_add(string $key, string $player, string $level, int $quality, bool $ok): array
{
    $old = forgery_skill($key);
    if ($key === '' || !$old['enabled']) {
        return ['gain' => 0, 'before' => $old, 'after' => $old];
    }
    $gain = forgery_skill_gain($level, $quality, $ok, $old['rank']);
    if (!one('SELECT id FROM forgery_skills WHERE skill_key = ?', [$key])) {
        insert('forgery_skills', ['skill_key' => $key, 'player' => mb_substr($player, 0, 190), 'created_at' => now()]);
    }
    q('UPDATE forgery_skills SET points = points + ?, made = made + ?, good = good + ?, failed = failed + ?, best = CASE WHEN best < ? THEN ? ELSE best END, player = ?, updated_at = ? WHERE skill_key = ?',
        [$gain, $ok ? 1 : 0, $ok && $quality >= 80 ? 1 : 0, $ok ? 0 : 1, $ok ? $quality : 0, $ok ? $quality : 0, mb_substr($player, 0, 190), now(), $key]);
    return ['gain' => $gain, 'before' => $old, 'after' => forgery_skill($key)];
}

/** Können im Verhältnis zur Aufgabe: gap = fehlende Ränge, lead = Vorsprung, shake = Unruhe der Hand, tol = Spielraum. */
function forgery_hand(array $level, int $rank): array
{
    $on = forgery_experience_on();
    $gap = $on ? max(0, $level['rank'] - $rank) : 0;
    $lead = $on ? max(0, $rank - $level['rank']) : 0;
    $fine = ['easy' => [.7, 1.45], 'medium' => [.9, 1.2], 'hard' => [1.05, 1.0], 'extreme' => [1.15, .88]][$level['difficulty']] ?? [1, 1];
    return ['gap' => $gap, 'lead' => $lead, 'shake' => round(max(.25, $fine[0] * (1 + .45 * $gap) * (1 - .14 * $lead)), 3), 'tol' => round($fine[1] * max(.5, 1 - .09 * $gap) * (1 + .06 * $lead), 3)];
}

// ---------------------------------------------------------------- Arbeitsplan

/** Handgriffe für ein Dokument: nur, was es auf dem Blatt auch gibt (kein Lichtbild ohne Foto, kein Stempel ohne Stempelfeld). */
function forgery_step_keys(string $html, bool $card, int $count): array
{
    $needs = ['photo' => 'class="idc-photo ', 'foil' => 'class="idc-foil', 'stamp' => $card ? 'class="idc-seal"' : 'class="sig-stamp', 'sign' => $card ? 'class="idc-sig"' : 'sig-area'];
    $can = array_values(array_filter(FORGERY_STEP_ORDER[$card ? 'card' : 'sheet'], fn($k) => !isset($needs[$k]) || str_contains($html, $needs[$k])));
    $take = array_slice($can, 0, max(1, min(FORGERY_MAX_STEPS, $count)));
    return array_values(array_filter(array_keys(FORGERY_STEPS), fn($k) => in_array($k, $take, true)));
}

/** Namen der Handgriffe für die Verwaltung (Blatt und Karte mit allem, was es geben kann). */
function forgery_step_names(int $count, bool $card): array
{
    return array_map(fn($k) => $card && FORGERY_STEPS[$k][1] !== '' ? FORGERY_STEPS[$k][1] : FORGERY_STEPS[$k][0], forgery_step_keys('class="idc-photo class="idc-foil class="idc-seal" class="idc-sig" class="sig-stamp sig-area', $card, $count));
}

function forgery_rand(float $min, float $max): float
{
    return round($min + ($max - $min) * random_int(0, 100000) / 100000, 3);
}

function forgery_ink_rgb(array $amounts): array
{
    $rgb = [255.0, 255.0, 255.0];
    foreach (FORGERY_INKS as $i => $t) {
        foreach ([0, 1, 2] as $c) {
            $rgb[$c] *= $t[$c] ** max(0, min(40, (float) ($amounts[$i] ?? 0)));
        }
    }
    return array_map(fn($v) => (int) round($v), $rgb);
}

/** Farbton der Behörde als Mischung aus ganzen Tropfen, damit er genau getroffen werden kann. */
function forgery_ink_target(string $hex): array
{
    $want = preg_match('/^#[0-9a-f]{6}$/i', $hex) ? array_map('hexdec', str_split(substr($hex, 1), 2)) : [29, 58, 110];
    // Zu dunkle Töne wären nur „viel von allem“ – etwas aufhellen, damit man den Farbton sieht
    $want = array_map(fn($v) => $v + (255 - $v) * .18, $want);
    $best = [[4, 2, 1, 1], INF];
    for ($c = 0; $c <= 9; $c++) {
        for ($m = 0; $m <= 9; $m++) {
            for ($y = 0; $y <= 9; $y++) {
                for ($k = 0; $k <= 3; $k++) {
                    $rgb = forgery_ink_rgb([$c, $m, $y, $k]);
                    $d = ($rgb[0] - $want[0]) ** 2 + ($rgb[1] - $want[1]) ** 2 + ($rgb[2] - $want[2]) ** 2 + 12 * ($c + $m + $y + $k);
                    if ($d < $best[1]) {
                        $best = [[$c, $m, $y, $k], $d];
                    }
                }
            }
        }
    }
    return $best[0];
}

/** Vorgaben je Handgriff. „secret“ bleibt auf dem Server. */
function forgery_step_params(string $key, array $ctx): array
{
    $card = $ctx['card'];
    $hard = ['easy' => 0, 'medium' => 1, 'hard' => 2, 'extreme' => 3][$ctx['difficulty']] ?? 1;
    switch ($key) {
        case 'paper':
            // Ein Bogen stimmt, die anderen weichen in Ton, Wasserzeichen oder Fasern ab – je schwerer, desto feiner
            $orig = ['tone' => [random_int(244, 251), random_int(241, 248), random_int(230, 242)], 'mark' => random_int(0, 3), 'scale' => 1.0, 'fibres' => random_int(16, 24), 'grain' => random_int(1, 9999)];
            $n = 3 + min(2, $hard);
            $right = random_int(0, $n - 1);
            $sheets = $near = [];
            $ways = ['tone', 'mark', 'scale', 'fibres'];
            shuffle($ways);
            for ($i = 0; $i < $n; $i++) {
                $s = ['grain' => random_int(1, 9999)] + $orig;
                if ($i !== $right) {
                    $way = $ways[count($near) % 4];
                    $sign = random_int(0, 1) ? 1 : -1;
                    if ($way === 'tone') {
                        $s['tone'] = [$orig['tone'][0] - 2, $orig['tone'][1] - (13 - 2 * $hard) * ($sign > 0 ? 1 : 0), $orig['tone'][2] - (26 - 4 * $hard) * $sign];
                    } elseif ($way === 'mark') {
                        $s['mark'] = ($orig['mark'] + random_int(1, 3)) % 4;
                    } elseif ($way === 'scale') {
                        $s['scale'] = 1 + (.34 - .05 * $hard) * $sign;
                    } else {
                        $s['fibres'] = $sign > 0 ? $orig['fibres'] * 3 : (int) round($orig['fibres'] / 4);
                    }
                    $near[$i] = ['tone' => .45, 'mark' => .1, 'scale' => .4, 'fibres' => .3][$way];
                }
                $sheets[$i] = $s;
            }
            return ['orig' => $orig, 'sheets' => $sheets, 'secret' => ['right' => $right, 'near' => $near]];
        case 'ink':
            return ['target' => forgery_ink_rgb(forgery_ink_target($ctx['color']))];
        case 'print':
            $far = $card ? 1.9 : 6.5;
            $start = function () use ($far) {
                $a = forgery_rand(0, 2 * M_PI);
                return [round(cos($a) * $far * forgery_rand(.7, 1), 2), round(sin($a) * $far * forgery_rand(.7, 1), 2)];
            };
            return ['m' => $start(), 'y' => $start()];
        case 'photo':
            return ['r' => forgery_rand(8, 16) * (random_int(0, 1) ? 1 : -1)];
        case 'stamp':
            return ['r' => forgery_rand(14, 34) * (random_int(0, 1) ? 1 : -1)];
        case 'sign':
            return str_starts_with($ctx['signature'], 'data:image/png;base64,') ? ['png' => $ctx['signature']] : ['name' => $ctx['signer'] !== '' ? $ctx['signer'] : 'Unleserlich'];
        case 'micro':
            $spots = [];
            for ($i = 0, $n = 3 + min(3, $hard); $i < $n; $i++) {
                $spots[] = [round(($i + forgery_rand(.2, .8)) / $n, 3), forgery_rand(0, 1), random_int(0, 2)];
            }
            shuffle($spots);
            return ['spots' => $spots];
        case 'foil':
            return ['bubbles' => 9 + 2 * $hard, 'r' => forgery_rand(5, 10) * (random_int(0, 1) ? 1 : -1), 'seed' => random_int(1, 99999)];
        case 'laminate':
            $mid = random_int(118, 142);
            return ['lo' => $mid - 9 + $hard, 'hi' => $mid + 9 - $hard];
        case 'cut':
            return ['sides' => $card || $hard >= 2 ? 4 : 2];
        default:
            return [];
    }
}

/** Arbeit an der Werkbank beginnen: Plan anlegen, ab hier ist das Dokument fest. */
function forgery_bench_begin(array $f): array
{
    $level = $f['level'] !== '' ? $f['level'] : (forgery_type_levels()[$f['type']] ?? 'medium');
    $l = forgery_levels()[$level];
    $work = json_decode((string) $f['work'], true) ?: [];
    if (!empty($work['steps'])) {
        return $f;
    }
    set_faction_context((int) $f['faction_id']);
    $html = render_document(forgery_doc($f), ['no_addenda' => true]);
    $card = doc_is_card(forgery_doc($f));
    $rank = isset($work['test']) ? (int) $work['test'] : forgery_skill((string) $f['skill_key'])['rank'];
    $ref = forgery_reference($f, $work);
    $issuer = json_decode((string) $f['issuer_snapshot'], true) ?: [];
    $faction = faction_by_id((int) $f['faction_id']);
    $ctx = ['card' => $card, 'difficulty' => $l['difficulty'], 'color' => (string) ($faction['color'] ?? ''), 'signer' => (string) ($issuer['name'] ?? ''), 'signature' => (string) (($ref['issuer_snapshot'] ?? [])['signature'] ?? '')];
    $steps = [];
    foreach (forgery_step_keys($html, $card, $l['checks']) as $k) {
        $steps[] = ['key' => $k, 'p' => forgery_step_params($k, $ctx)];
    }
    $work = ['card' => $card, 'level' => $level, 'rank' => $rank, 'steps' => $steps, 'done' => [], 'started' => time(), 'last' => microtime(true)] + $work;
    update('forgeries', (int) $f['id'], ['work' => json_encode($work), 'level' => $level, 'expires_at' => date('Y-m-d H:i:s', time() + 45 * 60)]);
    return one('SELECT * FROM forgeries WHERE id = ?', [$f['id']]);
}

/** Echtes Original derselben Art aus dem Inventar, falls vorhanden: liegt auf der Bank als Vorlage. */
function forgery_reference(array $f, array $work): ?array
{
    $id = (int) ($work['refs'][$f['type']] ?? 0);
    $doc = $id ? one('SELECT * FROM documents WHERE id = ?', [$id]) : null;
    if (!$doc) {
        return null;
    }
    foreach (['data', 'patient_snapshot', 'issuer_snapshot'] as $k) {
        $doc[$k] = json_decode((string) $doc[$k], true) ?: [];
    }
    return $doc;
}

/** Vorgaben für die Seite, ohne das, was der Spieler selbst herausfinden muss. */
function forgery_bench_view(array $f): array
{
    $w = json_decode((string) $f['work'], true) ?: [];
    $l = forgery_levels()[$w['level']];
    $hand = forgery_hand($l, (int) $w['rank']);
    $steps = array_map(function ($s) use ($w) {
        unset($s['p']['secret']);
        [$name, $cardName] = FORGERY_STEPS[$s['key']];
        return ['key' => $s['key'], 'name' => $w['card'] && $cardName !== '' ? $cardName : $name, 'p' => $s['p'] ?: new stdClass()];
    }, $w['steps']);
    return ['card' => $w['card'], 'level' => $l['name'], 'rank' => (int) $w['rank'], 'rankName' => FORGERY_RANKS[(int) $w['rank']][0], 'need' => $l['rank'], 'needName' => FORGERY_RANKS[$l['rank']][0],
        'experience' => forgery_experience_on(), 'shake' => $hand['shake'], 'tol' => $hand['tol'], 'gap' => $hand['gap'], 'lead' => $hand['lead'], 'steps' => $steps,
        'done' => array_map(fn($d) => ['key' => $d['key'], 'score' => $d['score'], 'word' => forgery_word($d['score'])], $w['done']), 'fx' => forgery_fx_parts($f), 'wait' => forgery_bench_wait($w, $l), 'inks' => FORGERY_INKS];
}

/** Restliche Trockenzeit in Sekunden: Kürzer als die Arbeitszeit der Stufe dauert es nie. */
function forgery_bench_wait(array $w, array $l): int
{
    return isset($w['test']) ? 0 : max(0, $l['duration'] - (time() - (int) $w['started']));
}

/** Testlauf aus der Verwaltung: Musterdaten, frei gewählter Rang, ohne Item, Erfahrung und Eintrag. Gibt die Adresse der Werkbank zurück. */
function forgery_try(string $typeKey, int $rank): ?string
{
    $fid = 0;
    foreach (factions() as $fa) {
        $fid = $fid ?: (isset(document_types((int) $fa['id'])[$typeKey]) ? (int) $fa['id'] : 0);
    }
    if (!$fid) {
        return null;
    }
    set_faction_context($fid);
    $type = id_access_form(doc_type($typeKey));
    $data = ['_region' => doc_region(), '_lang' => doc_lang()];
    foreach (forgery_fields($type) as $fl) {
        if (isset($fl['name'])) {
            $options = array_values(array_filter(array_map('strval', array_keys($fl['options'] ?? []))));
            $data[$fl['name']] = match ($fl['type']) {
                'date' => date('Y-m-d', $fl['name'] === ($type['valid'] ?? '') ? strtotime('+1 year') : time()), 'time' => date('H:i'), 'number' => '1', 'checkbox' => '1',
                'checkboxes' => array_slice($options, 0, 2), 'select', 'radio' => $options[0] ?? '', 'items', 'bodymap' => [], default => $fl['name'] === 'photo' ? '' : 'Muster',
            };
        }
    }
    if (forgery_has_holder($type)) {
        $data['_employee'] = ['name' => 'Max Mustermann', 'title' => '', 'rank_name' => 'Muster', 'badge_number' => '0815', 'departments' => ''];
    }
    q("DELETE FROM forgeries WHERE source = 'Testlauf' AND status = 'session'");
    $level = forgery_type_levels()[$typeKey] ?? forgery_suggested_level($typeKey, $type);
    $o = forgery_open([$typeKey], 0, ['source' => 'Testlauf', 'player' => 'Testlauf'] + forgery_bench_meta($level, [], '', max(0, min(count(FORGERY_RANKS) - 1, $rank))));
    update('forgeries', $o['id'], ['type' => $typeKey, 'faction_id' => $fid, 'number' => forgery_number($type), 'data' => json_encode($data, JSON_UNESCAPED_UNICODE),
        'patient_snapshot' => json_encode(forgery_has_person($type) ? ['first_name' => 'Max', 'last_name' => 'Mustermann', 'dob' => '1990-01-01', 'gender' => 'm', 'citizen_id' => 'ABC12345', 'address' => "Grove Street 1\nLos Santos"] : []),
        'issuer_snapshot' => json_encode(['name' => 'Erika Musterfrau', 'title' => '', 'rank_name' => 'Leitung', 'department' => '', 'badge_number' => '', 'signature' => '', 'signature_live' => true])]);
    forgery_bench_begin(one('SELECT * FROM forgeries WHERE id = ?', [$o['id']]));
    return 'bench.php?s=' . $o['session'];
}

// ---------------------------------------------------------------- Bewertung

/** 1 bis zum freien Wert, danach gerade hinunter auf 0. */
function forgery_curve(float $x, float $free, float $bad): float
{
    return $x <= $free ? 1.0 : max(0.0, 1 - ($x - $free) / max(.0001, $bad - $free));
}

function forgery_word(float $score): string
{
    return $score >= .88 ? 'sitzt' : ($score >= .66 ? 'geht so' : ($score >= .4 ? 'krumm' : 'daneben'));
}

function forgery_lab(array $rgb): array
{
    $l = array_map(fn($v) => ($v /= 255) <= .04045 ? $v / 12.92 : (($v + .055) / 1.055) ** 2.4, $rgb);
    $f = fn(float $t) => $t > .008856 ? $t ** (1 / 3) : 7.787 * $t + 16 / 116;
    $x = $f((.4124 * $l[0] + .3576 * $l[1] + .1805 * $l[2]) / .95047);
    $y = $f(.2126 * $l[0] + .7152 * $l[1] + .0722 * $l[2]);
    $z = $f((.0193 * $l[0] + .1192 * $l[1] + .9505 * $l[2]) / 1.08883);
    return [116 * $y - 16, 500 * ($x - $y), 200 * ($y - $z)];
}

/** Zahlenfeld aus der Meldung der Seite lesen; Unsinn wird verworfen. */
function forgery_num(mixed $v, float $min, float $max, float $default): float
{
    return is_numeric($v) && is_finite((float) $v) ? max($min, min($max, (float) $v)) : $default;
}

/**
 * Einen Handgriff bewerten. $r: Messwerte der Seite (mm, Grad …). Gibt [Güte 0–1, sichtbare Fehler] zurück.
 */
function forgery_score(string $key, array $p, array $r, float $tol, bool $card): array
{
    $n = fn(string $k, float $min, float $max, float $bad) => forgery_num($r[$k] ?? null, $min, $max, $bad);
    $u = $card ? .3 : 1.0; // Karten sind klein: dieselbe Handbewegung sind weniger Millimeter
    switch ($key) {
        case 'paper':
            $pick = (int) $n('pick', 0, 9, -1);
            $score = $pick === $p['secret']['right'] ? 1.0 : (float) ($p['secret']['near'][$pick] ?? 0);
            $tone = $p['sheets'][$pick]['tone'] ?? [235, 225, 195];
            return [$score, $score < 1 ? ['paper' => sprintf('#%02x%02x%02x', ...array_map(fn($v) => max(0, min(255, (int) $v)), $tone))] : []];
        case 'ink':
            $got = forgery_ink_rgb(array_map(fn($i) => forgery_num($r['a'][$i] ?? null, 0, 40, 0), [0, 1, 2, 3]));
            [$a, $b] = [forgery_lab($p['target']), forgery_lab($got)];
            $de = sqrt(($a[0] - $b[0]) ** 2 + ($a[1] - $b[1]) ** 2 + ($a[2] - $b[2]) ** 2);
            $score = forgery_curve($de, 3.2 * $tol, 34 * $tol);
            $hue = rad2deg(atan2($b[2], $b[1]) - atan2($a[2], $a[1]));
            $hue = $hue > 180 ? $hue - 360 : ($hue < -180 ? $hue + 360 : $hue);
            $sat = (hypot($b[1], $b[2]) + 2) / (hypot($a[1], $a[2]) + 2);
            return [$score, $score < .97 ? ['ink' => [round(max(-60, min(60, $hue)), 1), round(max(.25, min(1.8, $sat)), 2)]] : []];
        case 'print':
            $off = fn(string $k) => [forgery_num($r[$k][0] ?? null, -20, 20, 8), forgery_num($r[$k][1] ?? null, -20, 20, 8)];
            [$m, $y] = [$off('m'), $off('y')];
            $err = max(hypot(...$m), hypot(...$y));
            $even = forgery_curve($n('cv', 0, 5, 2), .3 * $tol, 1.15);
            $score = .72 * forgery_curve($err, .3 * $u * $tol, 2.4 * $u * $tol) + .28 * $even;
            return [$score, ['reg' => array_map(fn($v) => round(max(-3, min(3, $v)), 2), [...$m, ...$y])] + ($even < .8 ? ['stripes' => round(1 - $even, 2)] : [])];
        case 'photo':
            $x = $n('x', -30, 30, 10);
            $y = $n('y', -30, 30, 10);
            $a = $n('r', -45, 45, 20);
            $score = forgery_curve(hypot($x, $y) + abs($a) * .12, .28 * $tol, 2.6 * $tol);
            return [$score, ['photo' => [round(max(-4, min(4, $x)), 2), round(max(-4, min(4, $y)), 2), round($a, 1)]]];
        case 'stamp':
            $x = $n('x', -80, 80, 40);
            $y = $n('y', -80, 80, 40);
            $a = $n('r', -180, 180, 40);
            $ink = $n('ink', 0, 2, 0);
            $press = $n('press', 0, 2, 0);
            $slip = $n('slip', 0, 20, 3);
            $s = $card ? .25 : 1;
            $force = $ink * $press;
            $firm = $force < .7 ? forgery_curve(.7 - $force, 0, .6) : forgery_curve($force, 1.15, 2.1);
            $score = .34 * forgery_curve(hypot($x, $y), 2.2 * $s * $tol, 15 * $s * $tol) + .2 * forgery_curve(abs($a), 3.5 * $tol, 22 * $tol) + .3 * $firm + .16 * forgery_curve($slip, .4 * $s, 3 * $s);
            return [$score, ['stamp' => [round(max(-22, min(22, $x)), 1), round(max(-16, min(16, $y)), 1), round($a, 1), round(max(.18, min(1, $force)), 2), round(max(0, $force - 1.15) * .9 + max(0, .7 - $force) * .5, 2), round(min(4, $slip), 1)]]];
        case 'sign':
            return forgery_score_signature(is_array($r['m'] ?? null) ? $r['m'] : [], is_array($r['s'] ?? null) ? $r['s'] : [], $tol, $n('ms', 0, 600000, 60000));
        case 'micro':
            $sum = 0;
            $open = [];
            foreach ($p['spots'] as $i => $spot) {
                $q = forgery_num($r['f'][$i][0] ?? null, 0, 1, 0) * forgery_curve(forgery_num($r['f'][$i][1] ?? null, 0, 9, 9), .22 * $tol, 1.5);
                $sum += $q;
                if ($q < .55) {
                    $open[] = [$spot[0], $spot[1], $spot[2]];
                }
            }
            $score = $sum / max(1, count($p['spots']));
            return [$score, ['micro' => $open]];
        case 'foil':
            $x = $n('x', -40, 40, 10);
            $y = $n('y', -40, 40, 10);
            $a = $n('r', -45, 45, 10);
            $left = [];
            $area = 0;
            foreach (array_slice(is_array($r['b'] ?? null) ? $r['b'] : [], 0, 40) as $b) {
                $q = [forgery_num($b[0] ?? null, 0, 100, 50), forgery_num($b[1] ?? null, 0, 100, 50), forgery_num($b[2] ?? null, 0, 9, 3)];
                $area += $q[2] ** 2;
                $left[] = array_map(fn($v) => round($v, 1), $q);
            }
            $score = .4 * forgery_curve(hypot($x, $y) + abs($a) * .3, .5 * $tol, 6 * $tol) + .6 * (is_array($r['b'] ?? null) ? forgery_curve($area, 1.5 * $tol, 70) : 0);
            return [$score, ['foil' => [round(max(-8, min(8, $x)), 2), round(max(-8, min(8, $y)), 2), round($a, 1)], 'bubbles' => array_slice($left, 0, 14)]];
        case 'laminate':
            $t = array_map(fn($v) => forgery_num($v, 0, 300, 0), array_slice(is_array($r['t'] ?? null) ? array_values($r['t']) : [], 0, 400));
            if (count($t) < 20) {
                return [0.0, ['lam' => [1, 0]]];
            }
            [$lo, $hi] = [$p['lo'] - 4 * ($tol - 1), $p['hi'] + 4 * ($tol - 1)];
            $cold = $hot = 0;
            foreach ($t as $v) {
                $cold += min(1, max(0, $lo - $v) / 22);
                $hot += min(1, max(0, $v - $hi) / 22);
            }
            $score = max(0.0, 1 - ($cold + $hot) / count($t) * 2.2);
            return [$score, $score < .9 ? ['lam' => [round($cold / count($t), 2), round($hot / count($t), 2)]] : []];
        case 'cut':
            $sides = [];
            $sum = 0;
            for ($i = 0; $i < $p['sides']; $i++) {
                $d = array_map(fn($v) => forgery_num($v, -20, 20, 6 * $u), array_slice(is_array($r['sides'][$i] ?? null) ? array_values($r['sides'][$i]) : [], 0, 60));
                $d = count($d) >= 8 ? $d : array_fill(0, 12, 6 * $u);
                $rms = sqrt(array_sum(array_map(fn($v) => $v * $v, $d)) / count($d));
                $sum += forgery_curve($rms, .3 * $u * $tol, 2.6 * $u * $tol);
                $sides[] = array_map(fn($j) => round($d[(int) round($j * (count($d) - 1) / 11)], 2), range(0, 11));
            }
            return [$sum / $p['sides'], ['cut' => $sides]];
        case 'dry':
            $cells = array_map(fn($v) => forgery_num($v, 0, 9, 0), array_slice(is_array($r['g'] ?? null) ? array_values($r['g']) : [], 0, 88));
            $cells = array_pad($cells, 88, 0.0);
            $wet = count(array_filter($cells, fn($v) => $v < .55)) / 88;
            $burnt = array_filter($cells, fn($v) => $v > 1.7);
            arsort($burnt);
            $score = max(0.0, 1 - 1.3 * max(0, $wet - .04 * $tol) - 3 * max(0, count($burnt) / 88 - .015 * $tol));
            $spots = [];
            foreach (array_slice($burnt, 0, 10, true) as $i => $v) {
                $spots[] = [round(($i % 8 + .5) * 12.5, 1), round((intdiv($i, 8) + .5) * 100 / 11, 1), round(min(1, ($v - 1.5) / 1.6), 2)];
            }
            return [$score, ($spots ? ['burn' => $spots] : []) + ($wet > .2 ? ['smear' => round($wet, 2)] : [])];
    }
    return [0.0, []];
}

/** Ergebnis eines Handgriffs annehmen. Reihenfolge und Mindestzeit prüft der Server. */
function forgery_bench_step(array $f, int $i, array $raw, string $png = ''): array
{
    $w = json_decode((string) $f['work'], true) ?: [];
    $s = $w['steps'][$i] ?? null;
    if (!$s || $i !== count($w['done'])) {
        return ['ok' => false, 'error' => 'Dieser Handgriff ist gerade nicht dran.', 'at' => count($w['done'] ?? [])];
    }
    $missing = FORGERY_STEPS[$s['key']][2] - (microtime(true) - (float) $w['last']);
    if ($missing > 0) {
        return ['ok' => false, 'wait' => (int) ceil($missing * 1000)];
    }
    $l = forgery_levels()[$w['level']];
    [$score, $flaws] = forgery_score($s['key'], $s['p'], $raw, forgery_hand($l, (int) $w['rank'])['tol'], $w['card']);
    $score = round(max(0, min(1, $score)), 3);
    $w['done'][] = ['key' => $s['key'], 'score' => $score];
    $w['last'] = microtime(true);
    $set = ['work' => json_encode($w), 'flaws' => json_encode($flaws + (json_decode((string) $f['flaws'], true) ?: []))];
    if ($s['key'] === 'sign' && preg_match('#^data:image/png;base64,[A-Za-z0-9+/=]+$#', $png) && strlen($png) < 300000) {
        $set['issuer_snapshot'] = json_encode(['signature' => $png] + (json_decode((string) $f['issuer_snapshot'], true) ?: []), JSON_UNESCAPED_UNICODE);
    }
    update('forgeries', (int) $f['id'], $set);
    $f = $set + $f;
    return ['ok' => true, 'score' => $score, 'word' => forgery_word($score), 'fx' => forgery_fx_parts($f), 'last' => count($w['done']) === count($w['steps']), 'wait' => forgery_bench_wait($w, $l)];
}

/** Gesamtqualität: Durchschnitt der Handgriffe, der schwächste zieht nach unten, fehlende Erfahrung kostet je Rang 11 %. */
function forgery_bench_quality(array $w): int
{
    $scores = array_column($w['done'], 'score');
    if (!$scores) {
        return 0;
    }
    $gap = forgery_hand(forgery_levels()[$w['level']], (int) $w['rank'])['gap'];
    return max(1, min(100, (int) round(100 * (.72 * array_sum($scores) / count($scores) + .28 * min($scores)) * (1 - .11 * $gap))));
}

/** Arbeit abschließen: misslungen oder fertig. Verbucht die Erfahrung. */
function forgery_bench_finish(array $f): array
{
    $w = json_decode((string) $f['work'], true) ?: [];
    if (empty($w['steps']) || count($w['done']) < count($w['steps'])) {
        return ['ok' => false, 'error' => 'Da fehlt noch etwas.'];
    }
    $l = forgery_levels()[$w['level']];
    if (($wait = forgery_bench_wait($w, $l)) > 0) {
        return ['ok' => false, 'wait' => $wait * 1000];
    }
    $raw = forgery_bench_quality($w);
    $good = $raw >= $l['min_quality'];
    $quality = min($raw, $l['max_quality']);
    $test = isset($w['test']);
    // Nur einmal verbuchen, auch wenn die Seite doppelt absendet
    if (q("UPDATE forgeries SET status = 'closing' WHERE id = ? AND status = 'session'", [$f['id']])->rowCount() !== 1) {
        return ['ok' => false, 'error' => 'Schon erledigt.'];
    }
    $xp = $test ? ['gain' => 0, 'before' => forgery_skill(''), 'after' => forgery_skill('')] : forgery_skill_add((string) $f['skill_key'], (string) $f['player'], $w['level'], $quality, $good);
    $w['xp'] = ['gain' => $xp['gain'], 'rank' => $xp['after']['name'], 'up' => $xp['after']['rank'] > $xp['before']['rank'], 'points' => $xp['after']['points'], 'from' => $xp['after']['from'], 'next' => $xp['after']['next']];
    update('forgeries', (int) $f['id'], ['work' => json_encode($w), 'quality' => $quality]);
    if ($test) {
        q('DELETE FROM forgeries WHERE id = ?', [$f['id']]);
    } elseif ($good) {
        forgery_finish(one('SELECT * FROM forgeries WHERE id = ?', [$f['id']]));
    } else {
        update('forgeries', (int) $f['id'], ['status' => 'failed', 'done_at' => now()]);
    }
    return ['ok' => true, 'good' => $good, 'quality' => $quality, 'min' => $l['min_quality'], 'xp' => $w['xp'], 'experience' => forgery_experience_on() && !$test];
}

/** Stand für die Resource: läuft noch, fertig, misslungen oder abgebrochen. begun = es wurde schon Material verarbeitet. */
function forgery_bench_state(array $f): array
{
    $w = json_decode((string) $f['work'], true) ?: [];
    return ['status' => $f['status'], 'begun' => !empty($w['done']), 'xp' => $w['xp'] ?? null];
}

// ------------------------------------------------------------- Unterschrift

/** Feld der Unterschrift: 1000 × 280 Einheiten, zum Bewerten in Kästchen zu 8 Einheiten. Die Vorlage (Kästchen mit Tinte) meldet die Seite mit. */
const FORGERY_SIGN_W = 1000;
const FORGERY_SIGN_H = 280;
const FORGERY_SIGN_CELL = 8;

/** Wie gut liegt die nachgezogene Linie auf der Vorlage? Abstand, Vollständigkeit und Schwung (Zögern sieht man einer Unterschrift an). */
function forgery_score_signature(array $cells, array $strokes, float $tol, float $ms): array
{
    $mask = [];
    $wide = (int) (FORGERY_SIGN_W / FORGERY_SIGN_CELL);
    foreach (array_slice($cells, 0, 4500) as $c) {
        $c = (int) forgery_num($c, 0, 9999, 0); // Zeile × 125 + Spalte
        $mask[intdiv($c, $wide)][$c % $wide] = 1;
    }
    $total = array_sum(array_map('count', $mask));
    $dist = [];
    $hit = [];
    $length = 0.0;
    $points = 0;
    foreach (array_slice($strokes, 0, 40) as $s) {
        $prev = null;
        foreach (is_array($s) ? $s : [] as $q) {
            if (++$points > 3000) {
                break 2;
            }
            $q = [forgery_num($q[0] ?? null, -200, FORGERY_SIGN_W + 200, 0), forgery_num($q[1] ?? null, -200, FORGERY_SIGN_H + 200, 0)];
            $steps = $prev ? max(1, min(60, (int) (hypot($q[0] - $prev[0], $q[1] - $prev[1]) / FORGERY_SIGN_CELL))) : 1;
            $length += $prev ? hypot($q[0] - $prev[0], $q[1] - $prev[1]) : 0;
            for ($j = 1; $j <= $steps; $j++) {
                $x = ($prev ? $prev[0] + ($q[0] - $prev[0]) * $j / $steps : $q[0]) / FORGERY_SIGN_CELL;
                $y = ($prev ? $prev[1] + ($q[1] - $prev[1]) * $j / $steps : $q[1]) / FORGERY_SIGN_CELL;
                $best = 7.0;
                for ($cy = (int) floor($y) - 5; $cy <= $y + 5; $cy++) {
                    for ($cx = (int) floor($x) - 5; $cx <= $x + 5; $cx++) {
                        if (isset($mask[$cy][$cx])) {
                            $d = hypot($cx + .5 - $x, $cy + .5 - $y);
                            $best = min($best, $d);
                            if ($d < 1.6) {
                                $hit["$cy,$cx"] = 1;
                            }
                        }
                    }
                }
                $dist[] = $best;
            }
            $prev = $q;
        }
    }
    if (count($dist) < 25 || $total < 40) {
        return [0.0, []];
    }
    $mean = array_sum($dist) / count($dist);
    $speed = $length / max(1, $ms); // Einheiten je Millisekunde
    $score = .46 * forgery_curve($mean, .45 * $tol, 2.4 * $tol) + .36 * forgery_curve(1 - count($hit) / $total, .12, .65) + .18 * forgery_curve(.35 - $speed, 0, .28);
    return [$score, []];
}

// -------------------------------------------------- Sichtbare Fehler am Blatt

/** Fehler als Klassen und CSS-Variablen (für die Werkbank und das fertige Dokument). */
function forgery_fx_style(array $f): array
{
    $x = json_decode((string) ($f['flaws'] ?? ''), true) ?: [];
    $cls = $var = [];
    if (isset($x['paper'])) {
        $cls[] = 'fx-paper';
        $var['paper'] = $x['paper'];
    }
    if (isset($x['ink'])) {
        $cls[] = 'fx-ink';
        $var += ['hue' => $x['ink'][0] . 'deg', 'sat' => $x['ink'][1]];
    }
    if (isset($x['photo'])) {
        $cls[] = 'fx-photo';
        $var['photo'] = 'translate(' . $x['photo'][0] . 'mm,' . $x['photo'][1] . 'mm) rotate(' . $x['photo'][2] . 'deg)';
    }
    if (isset($x['stamp'])) {
        [$sx, $sy, $sr, $so, $sb, $sl] = $x['stamp'];
        $cls[] = 'fx-stamp';
        $var += ['stamp' => "translate({$sx}mm,{$sy}mm) rotate({$sr}deg)", 'stamp-o' => $so, 'stamp-b' => $sb . 'px', 'slip' => $sl . 'mm'];
    }
    if (isset($x['foil'])) {
        $cls[] = 'fx-foil';
        $var['foil'] = 'translate(' . $x['foil'][0] . 'mm,' . $x['foil'][1] . 'mm) rotate(' . $x['foil'][2] . 'deg)';
    }
    if (isset($x['cut'])) {
        $cls[] = 'fx-cut';
        $var['cut'] = forgery_cut_path($x['cut'], !empty((json_decode((string) $f['work'], true) ?: [])['card']));
    }
    if (isset($x['smear'])) {
        $cls[] = 'fx-smear';
        $var['smear'] = round($x['smear'] * 1.6, 2) . 'mm';
    }
    return ['cls' => implode(' ', $cls), 'vars' => $var, 'reg' => $x['reg'] ?? null, 'stripes' => $x['stripes'] ?? 0, 'bubbles' => $x['bubbles'] ?? [], 'lam' => $x['lam'] ?? null, 'burn' => $x['burn'] ?? [], 'micro' => $x['micro'] ?? []];
}

/** Schnittkante als clip-path. Reihenfolge der Seiten: rechts, unten, links, oben; Abweichung in mm, positiv = zu weit außen. */
function forgery_cut_path(array $sides, bool $card): string
{
    $pts = [];
    foreach ([3, 0, 1, 2] as $side) { // oben (links → rechts), rechts, unten, links
        $d = $sides[$side] ?? null;
        $max = $d ? max(0, max($d)) : 0;
        for ($i = 0; $i < 12; $i++) {
            $in = $d ? round(min($card ? 2 : 6, $max - $d[$i]), 2) : 0;
            $t = round($i / 11 * 100, 1);
            $pts[] = match ($side) { 3 => "$t% {$in}mm", 0 => "calc(100% - {$in}mm) $t%", 1 => (100 - $t) . "% calc(100% - {$in}mm)", default => "{$in}mm " . (100 - $t) . '%' };
        }
    }
    return 'polygon(' . implode(',', $pts) . ')';
}

/** Fehler als fertige Teile: Klassen, CSS-Variablen, Auflage (Brandflecken, Blasen …) und Filter für verrutschte Druckplatten. */
function forgery_fx_parts(array $f): array
{
    $fx = forgery_fx_style($f);
    $over = '';
    foreach ($fx['burn'] as [$x, $y, $s]) {
        $over .= '<i class="fx-burn" style="left:' . $x . '%;top:' . $y . '%;opacity:' . round(.25 + .7 * $s, 2) . '"></i>';
    }
    foreach ($fx['bubbles'] as [$x, $y, $s]) {
        $over .= '<i class="fx-bubble" style="left:' . $x . '%;top:' . $y . '%;width:' . ($s * 2) . '%"></i>';
    }
    if ($fx['stripes'] > 0) {
        $over .= '<i class="fx-stripes" style="opacity:' . min(.8, $fx['stripes']) . '"></i>';
    }
    if ($fx['lam']) {
        $over .= ($fx['lam'][0] > .04 ? '<i class="fx-milky" style="opacity:' . min(.75, $fx['lam'][0] * 1.6) . '"></i>' : '') . ($fx['lam'][1] > .04 ? '<i class="fx-waves" style="opacity:' . min(.9, $fx['lam'][1] * 1.8) . '"></i>' : '');
    }
    foreach ($fx['micro'] as [$x, $y, $k]) {
        $over .= '<i class="fx-gap" style="left:' . round(8 + 84 * $x, 1) . '%;top:' . round(12 + 76 * $y, 1) . '%;width:' . [2.6, 1.9, 1.4][$k] . 'mm"></i>';
    }
    $reg = $fx['reg'] && max(array_map('abs', $fx['reg'])) >= .06 ? $fx['reg'] : null;
    $id = 'fxr' . substr(md5((string) $f['view_token']), 0, 6);
    $style = '';
    foreach ($fx['vars'] + ($reg ? ['reg' => "url(#$id)"] : []) as $k => $v) {
        $style .= '--fx-' . $k . ':' . $v . ';';
    }
    return ['cls' => trim($fx['cls'] . ($reg ? ' fx-reg' : '')), 'style' => $style, 'over' => $over, 'filter' => $reg ? forgery_register_filter($id, $reg) : ''];
}

/** Dokument mit seinen Fehlern umhüllen. Ohne Werkbank (alte Resource, Skripte) gelten die Mängel je Qualität. */
function forgery_wrap(array $f, string $html): string
{
    if (($f['flaws'] ?? null) === null) {
        return '<div class="' . e(forgery_flaw_class((int) $f['quality'])) . '">' . $html . '</div>';
    }
    $fx = forgery_fx_parts($f);
    $html = (string) preg_replace_callback('/<section class="paper[^>]*>/', fn($m) => $m[0] . '<div class="fx-over" aria-hidden="true">' . $fx['over'] . '</div>', $html, 1);
    return $fx['filter'] . '<div class="forged bench ' . e($fx['cls']) . '" style="' . e($fx['style']) . '">' . $html . '</div>';
}

/** SVG-Filter für verrutschte Druckplatten: Magenta und Gelb liegen versetzt zum Cyan. Versatz in mm. */
function forgery_register_filter(string $id, array $reg): string
{
    $px = array_map(fn($v) => round($v * 96 / 25.4, 2), $reg);
    return '<svg data-fx width="0" height="0" style="position:absolute" aria-hidden="true"><filter id="' . $id . '" x="0" y="0" width="1" height="1" color-interpolation-filters="sRGB">'
        . '<feColorMatrix in="SourceGraphic" values="1 0 0 0 0 0 0 0 0 1 0 0 0 0 1 0 0 0 1 0" result="c"/>'
        . '<feOffset in="SourceGraphic" dx="' . $px[0] . '" dy="' . $px[1] . '"/><feColorMatrix values="0 0 0 0 1 0 1 0 0 0 0 0 0 0 1 0 0 0 1 0" result="m"/>'
        . '<feOffset in="SourceGraphic" dx="' . $px[2] . '" dy="' . $px[3] . '"/><feColorMatrix values="0 0 0 0 1 0 0 0 0 1 0 0 1 0 0 0 0 0 1 0" result="y"/>'
        . '<feBlend in="m" in2="c" mode="multiply" result="a"/><feBlend in="y" in2="a" mode="multiply"/><feComposite in2="SourceAlpha" operator="in"/></filter></svg>';
}
