<?php
declare(strict_types=1);
defined('SAMS_ROOT') || exit;

/**
 * Kartenseiten der Ausweise (Typen in app/identity.php, Zeichenwerkzeuge in app/idcard.php). Maße in Millimetern.
 * US-Gestaltung: Aufbau US-amerikanischer Karten (nummerierte Felder mit Kürzeln, goldener Stern, unter 21 hochkant, 2D-Barcode hinten);
 * deutsche Gestaltung: europäischer Aufbau (Guillochen, nummerierte EU-Felder, maschinenlesbare Zeilen).
 */
function identity_render(array $doc, array $type, bool $draft): string
{
    $c = identity_data($doc, $type);
    $k = $c['key'];
    [$front, $back] = match (true) {
        $k === 'gov_reisepass' => identity_passport($c),
        $k === 'dienstmarke' => identity_wallet($c),
        $k === 'dienstausweis' => identity_agency($c),
        $k === 'doj_anwaltsausweis' => identity_bar($c),
        in_array($k, ['gov_presse', 'besucherausweis'], true) => identity_lanyard($c),
        $k === 'med_versicherung' => identity_insurance($c),
        $k === 'med_notfall' => identity_emergency($c),
        $k === 'med_organspende' => identity_donor($c),
        default => $c['us'] ? identity_state_us($c) : identity_state_eu($c),
    };
    $mark = doc_watermark($doc, $draft);
    return $front->render('front', 'idc-' . $k, $mark) . $back->render('back', 'idc-' . $k, $mark);
}

/** Alle Angaben für die Kartenseiten. */
function identity_data(array $doc, array $type): array
{
    $d = $doc['data'] ?? [];
    $p = $doc['patient_snapshot'] ?? [];
    $emp = $d['_employee'] ?? [];
    $key = (string) ($type['key'] ?? $doc['type'] ?? '');
    $url = preg_match('#^https?://#i', (string) ($d['photo'] ?? '')) ? (string) $d['photo'] : '';
    // Foto über den eigenen Server einbetten, damit es auch beim „Als Bild speichern“ erscheint; hochgeladenes Foto hat Vorrang
    $photo = $url !== '' ? (remote_image_data_uri($url) ?: $url) : '';
    if (preg_match('#^data:image/(png|jpeg|webp);base64,[A-Za-z0-9+/]{16}#', (string) ($d['photo_file'] ?? ''))) {
        $photo = (string) $d['photo_file'];
    }
    if ($emp) {
        $parts = preg_split('/\s+/', trim((string) ($emp['name'] ?? '')));
        $last = count($parts) > 1 ? array_pop($parts) : '';
        [$first, $last] = $last === '' ? ['', implode(' ', $parts)] : [implode(' ', $parts), $last];
    } else {
        [$first, $last] = [(string) ($p['first_name'] ?? ''), (string) ($p['last_name'] ?? '') ?: (string) ($d['name'] ?? '')];
    }
    $us = doc_us();
    $cm = (int) ($d['groesse'] ?? 0) ?: (int) preg_replace('/\D/', '', (string) ($p['height'] ?? ''));
    $kg = (int) ($d['gewicht'] ?? 0) ?: (int) preg_replace('/\D/', '', (string) ($p['weight'] ?? ''));
    $in = (int) round($cm / 2.54);
    $s = fn(string $f) => is_scalar($d[$f] ?? null) ? trim((string) $d[$f]) : '';
    return [
        'key' => $key, 'us' => $us, 'doc' => $doc, 'd' => $d, 'p' => $p, 'emp' => $emp, 'u' => $doc['issuer_snapshot'] ?? [], 's' => $s, 'type' => $type,
        'title' => dt((string) ($type['title'] ?? 'Ausweis')), 'photo' => $photo, 'first' => $first, 'last' => $last, 'name' => trim("$first $last"),
        'initials' => mb_strtoupper(mb_substr($first, 0, 1) . mb_substr($last, 0, 1)) ?: '?',
        'no' => $s('_idno') ?: (isset(IDENTITY_TYPES[$key]) ? identity_number($key, $p) : (string) ($emp['badge_number'] ?? '')),
        'height' => $cm < 50 ? '' : ($us ? intdiv($in, 12) . "'-" . str_pad((string) ($in % 12), 2, '0', STR_PAD_LEFT) . '"' : $cm . ' cm'),
        'weight' => $kg < 20 ? '' : ($us ? round($kg * 2.2046) . ' lb' : $kg . ' kg'),
        'sex' => ['m' => 'M', 'w' => doc_en() ? 'F' : 'W', 'd' => 'X'][$p['gender'] ?? ''] ?? '',
        'dob' => fmt_date($p['dob'] ?? ''), 'issued' => fmt_date($doc['issued_at'] ?? now()), 'until' => fmt_date($s('valid_until')),
        'address' => (string) ($p['address'] ?? ''), 'cid' => (string) ($p['citizen_id'] ?? ''),
        'eyes' => $s('augen') !== '' ? dt($s('augen')) : '', 'hair' => $s('haare') !== '' ? dt($s('haare')) : '',
        'classes' => array_intersect_key(DRIVER_CLASSES, array_flip(array_map('strval', (array) ($d['klassen'] ?? [])))),
        'number' => doc_code_display((string) ($doc['number'] ?? '')), 'code' => trim(chunk_split(doc_code_display((string) ($doc['verify_code'] ?? '')), 4, ' ')),
        'org' => org('org_name'), 'orgline' => implode(' · ', array_filter([org('org_name'), org('org_street'), org('org_city')], fn($x) => trim((string) $x) !== '')),
        'seed' => $key . ($doc['number'] ?? ''),
    ];
}

/** Farben je Karte: [Hauptfarbe, dunkel]. */
function identity_palette(array $c): array
{
    if ($c['key'] === 'gov_lizenz') {
        return array_slice(LICENSE_CARDS[$c['s']('art')] ?? ['anchor', '#1f6f9c', '#0c3c5c'], 1, 2);
    }
    return [
        'gov_ausweis' => ['#1b6a5a', '#0c3d38'], 'gov_fuehrerschein' => $c['us'] ? ['#1d4f91', '#0d2b57'] : ['#a03a5e', '#5c1a34'], 'gov_aufenthalt' => ['#2f7a3d', '#174521'],
        'gov_behinderung' => ['#1f5fa8', '#0e3565'], 'pd_waffenkarte' => ['#7a5c14', '#3e2e06'], 'doj_anwaltsausweis' => ['#6b1e2e', '#3a0d17'],
    ][$c['key']] ?? ['#1d3f6e', '#0c2342'];
}

/** Karte mit Linienstich-Landschaft (assets/img/card/bg_*). Rückseite: gespiegelt und aufgehellt. */
function identity_ground(array $c, string $art, float $w = 85.6, float $h = 54.0, bool $back = false): IdCard
{
    $k = new IdCard($w, $h, $c['seed'] . ($back ? 'b' : ''));
    // Hochkant: rechter Ausschnitt der Landschaft
    $h > $w ? $k->image('bg_' . $art, $back ? 0 : $w - $h * 1.585, 0, $h * 1.585, $h, $back ? 'transform:scaleX(-1)' : '') : $k->image('bg_' . $art, null, 0, 0, 0, $back ? 'transform:scaleX(-1)' : '');
    return $back ? $k->rect(0, 0, $w, $h, '#fff', 0, 'opacity=".55"') : $k;
}

/** Karte mit Farbverlauf und freien Sicherheitslinien. */
function identity_plain(array $c, string $from, string $to, float $lines = .3, bool $back = false, float $w = 85.6, float $h = 54.0, string $tone = 'dark'): IdCard
{
    $k = new IdCard($w, $h, $c['seed'] . ($back ? 'b' : ''));
    return $k->rect(0, 0, $w, $h, $k->gradient('bg', [[0, $from, 1], [1, $to, 1]]))->lines($tone, $lines, $back);
}

// ===================================================================== Staatliche Karten

/**
 * US-Aufbau nach dem Muster US-amerikanischer State-ID-Karten: Kopf mit Staat, Kartenart, „USA“ und goldenem Stern, Foto links,
 * nummerierte Felder mit Kürzel in einer Zeile, kleines Zweitbild in Gold. Unter 21 Jahren hochkant mit „Unter 21 bis“.
 */
function identity_state_us(array $c): array
{
    $s = $c['s'];
    $pal = identity_palette($c);
    $red = '#b01722';
    $key = $c['key'];
    $title = $key === 'gov_lizenz' && $s('art') !== '' ? dt($s('art')) : $c['title'];
    // Kürzel wie auf US-Karten, deutsch oder englisch
    $en = doc_en();
    $l = fn(string $de, string $us) => $en ? $us : $de;
    $dob = (string) ($c['p']['dob'] ?? '');
    $adult = $dob !== '' && strtotime($dob) ? date('Y-m-d', strtotime($dob . ' +21 years')) : '';
    $young = in_array($key, ['gov_ausweis', 'gov_fuehrerschein'], true) && $adult > date('Y-m-d', strtotime((string) ($c['doc']['issued_at'] ?? '')) ?: time());
    [$w, $h] = $young ? [54.0, 85.6] : [85.6, 54.0];
    $k = identity_ground($c, $key, $w, $h);
    // Zeile „Nummer KÜRZEL Wert“
    $line = function (float $x, float $y, string $no, string $lab, string $v, float $in, float $width, array $o = []) use ($k, $pal): void {
        if (trim($v) === '') {
            return;
        }
        $k->text($x, $y, $no, 1.05, ['c' => '#4a5666'])->text($x + 2.1, $y, $lab, 1.45, ['b' => 1, 'c' => $pal[0], 'w' => $in - 2.6])
            ->text($x + $in, $y, $v, $o['s'] ?? 2.35, ['b' => 1, 'w' => $width - $in] + $o);
    };
    $state = fn(float $x, float $y, float $size) => $k->text($x, $y, 'SAN ANDREAS', $size, ['f' => 'title', 'c' => $k->gradient('tt', [[0, $pal[1], 1], [.55, $pal[0], 1], [1, $pal[1], 1]], 1, 0), 'r' => 1]);
    // Goldener Kreis mit ausgespartem Stern, wie auf bundesweit anerkannten Karten
    $star = fn(float $x, float $y, float $r) => $k->raw("<circle cx=\"$x\" cy=\"" . ($y + .08) . "\" r=\"$r\" fill=\"#000\" opacity=\".22\"/><circle cx=\"$x\" cy=\"$y\" r=\"$r\" fill=\"" . $k->gradient('go', [[0, '#e0b93c', 1], [.45, '#c79a17', 1], [.6, '#e6c558', 1], [1, '#a97d0c', 1]]) . '"/><path d="' . IdCard::star($x, $y, $r * .74, $r * .3) . '" fill="#fffdf4"/>');
    // Zweitbild im goldenen Feld mit Initialen und Geburtsjahr
    $gold = function (float $x, float $y, float $r) use ($k, $c, $dob): void {
        $k->text($x, $y - $r * .94, $c['initials'] . ($dob !== '' ? date('y', strtotime($dob)) : ''), $r * .72, ['a' => 'middle', 'b' => 1, 'c' => '#5b6673', 'o' => .5, 'ls' => .1])
            ->raw("<circle cx=\"$x\" cy=\"$y\" r=\"$r\" fill=\"" . $k->gradient('gg', [[0, '#f6dd8a', .95], [.5, '#e2b63c', .9], [1, '#c9961c', .95]]) . '"/>')
            ->photo($x - $r * .8, $y - $r * .8, $r * 1.6, $r * 1.8, $c['photo'], $c['initials'], 'ghost gold')
            ->raw("<circle cx=\"$x\" cy=\"$y\" r=\"$r\" fill=\"none\" stroke=\"#a97d0c\" stroke-opacity=\".6\" stroke-width=\".14\"/>");
    };
    $number = $key === 'gov_fuehrerschein' ? $l('FS-NR.', 'DLN') : ($key === 'gov_ausweis' ? $l('AUSW.-NR.', 'IDN') : $l('NR.', 'NO.'));
    $tcol = $key === 'gov_ausweis' ? $red : $pal[$key === 'gov_lizenz' ? 1 : 0];
    [$f3, $f4b, $f4a, $f15, $f16, $f17, $f18, $f19, $f5] = [$l('GEB.', 'DOB'), $l('GÜLTIG BIS', 'EXP'), $l('AUSGEST.', 'ISS'), $l('GESCHL.', 'SEX'), $l('GRÖSSE', 'HGT'), $l('GEWICHT', 'WGT'), $l('AUGEN', 'EYES'), $l('HAARE', 'HAIR'), $l('DOK.-NR.', 'DD')];
    [$eyes, $hair] = [mb_strtoupper(mb_substr($c['eyes'], 0, 7)), mb_strtoupper(mb_substr($c['hair'], 0, 7))];
    // Merkmale der Karte: [Feldnummer, Kürzel, Wert]
    $own = match ($key) {
        'gov_fuehrerschein' => [['9', $l('KLASSE', 'CLASS'), implode(' ', array_column($c['classes'], 2))], ['12', $l('AUFLAGEN', 'REST'), $s('auflagen') ?: dt('keine')]],
        'gov_aufenthalt' => [['', $l('TITEL', 'TYPE'), $s('art') !== '' ? dt($s('art')) : ''], ['', $l('NATION', 'NAT'), $s('nationalitaet')]],
        'gov_behinderung' => [['', $l('GRAD', 'DEGREE'), $s('grad') !== '' ? $s('grad') . ' %' : ''], ['', $l('BÜRGER-ID', 'CITIZEN'), $c['cid']]],
        'gov_lizenz' => [['', $l('UMFANG', 'SCOPE'), $s('umfang') ?: dt('ohne Einschränkung')], ['', $l('AUFLAGEN', 'REST'), $s('auflagen') ?: dt('keine')]],
        'pd_waffenkarte' => [['', $l('ERLAUBNIS', 'PERMIT'), dt('Verdecktes Führen')], ['', $l('AUFLAGEN', 'REST'), $s('auflagen') ?: dt('keine')]],
        default => [['3a', $l('GEB.-ORT', 'POB'), $s('geburtsort')], ['', $l('NATION', 'NAT'), $s('nationalitaet') ?: 'San Andreas']],
    };
    $heart = fn(float $x, float $y) => empty($c['d']['organspender']) ? $k : $k->raw("<path transform=\"translate($x " . ($y - .85) . ') scale(.78)" d="M0 1.7C-3 -.3 -1.5 -2 0 -.7C1.5 -2 3 -.3 0 1.7Z" fill="#c8202b"/>')->text($x + 1.9, $y, mb_strtoupper(dt('Spender')), 1.75, ['b' => 1, 'c' => '#c8202b']);

    if ($young) {
        $k->rect(0, 0, 54, 12, $k->gradient('tb', [[0, '#ffffff', .8], [1, '#ffffff', 0]], 0, 1));
        $state(3, 6, 4.3)->text(51.2, 3.6, 'USA', 1.5, ['a' => 'end', 'b' => 1, 'c' => $pal[1], 'ls' => .1])->text(3, 10.2, mb_strtoupper($title), 3.1, ['b' => 1, 'c' => $tcol, 'w' => 41]);
        $star(48.4, 8.2, 2.5);
        $k->photo(3, 12.6, 24.4, 31, $c['photo'], $c['initials'])->holo(25, 39.4, 5);
        $k->holder(3, 45, 27, $c['name'], 5);
        $x = 29.4;
        $line($x, 15.6, '3', $f3, $c['dob'], 9.2, 22, ['s' => 2.3, 'r' => 1]);
        $line($x, 19, '4b', $f4b, $c['until'], 9.2, 22, ['s' => 2.3, 'c' => $red]);
        $k->rect($x, 20.7, 21.6, 6, '#a3141f', .5)->text($x + 10.8, 23, $l('UNTER 21 BIS', 'UNDER 21 UNTIL'), 1.75, ['a' => 'middle', 'b' => 1, 'c' => '#ffe27a', 'ls' => .06])->text($x + 10.8, 26, fmt_date($adult), 2.5, ['a' => 'middle', 'b' => 1, 'c' => '#fff']);
        $y = 30;
        foreach ([['15', $f15, $c['sex']], ['16', $f16, $c['height']], ['17', $f17, $c['weight']], ['18', $f18, $eyes], ['19', $f19, $hair], ...$own] as [$no, $lab, $v]) {
            if ($v !== '') {
                $line($x, $y, $no, $lab, $v, 9.2, 22, ['s' => 2.05]);
                $y += 2.85;
            }
        }
        $k->text(3, 54.6, '4d', 1.05, ['c' => '#4a5666'])->text(5, 54.6, $number, 1.45, ['b' => 1, 'c' => $pal[0]])->text(13.4, 54.6, $c['no'], 4, ['b' => 1, 'w' => 36, 'r' => 1]);
        $k->text(3, 58.8, '1', 1.05, ['c' => '#4a5666'])->text(5, 58.8, mb_strtoupper($c['last']), 2.8, ['b' => 1, 'w' => 45, 'r' => 1])->text(3, 62, '2', 1.05, ['c' => '#4a5666'])->text(5, 62, mb_strtoupper($c['first']), 2.8, ['b' => 1, 'w' => 45, 'r' => 1])
            ->text(3, 64.7, '8', 1.05, ['c' => '#4a5666'])->para(5, 64.8, mb_strtoupper($c['address']), 2, 45, ['b' => 1], 2);
        $gold(10.6, 77.6, 5.7);
        $line(20, 73.4, '4a', $f4a, $c['issued'], 9.2, 31, ['s' => 2.1]);
        $line(20, 76.4, '5', $f5, $c['number'], 9.2, 31, ['s' => 1.6]);
        $heart(21.6, 80);
        $k->text(50.6, 82.6, 'SA', 4.4, ['a' => 'end', 'b' => 1, 'c' => $pal[1], 'o' => .28, 'r' => 1]);
        $k->micro(0, 84.8, 54, 'SANANDREAS' . $c['no'], $pal[1])->sheet();
        return [$k, identity_state_us_back($c, $title, $pal, true)];
    }

    $k->rect(0, 0, 85.6, 9.4, $k->gradient('tb', [[0, '#ffffff', .8], [1, '#ffffff', 0]], 0, 1));
    $state(3, 7, 5.1)->text(71.6, 6.9, mb_strtoupper($title), 3.2, ['a' => 'end', 'b' => 1, 'c' => $tcol, 'w' => 28.4]);
    $star(75.6, 5.3, 2.7);
    $k->text(82.6, 4.4, 'USA', 1.75, ['a' => 'end', 'b' => 1, 'c' => $pal[1], 'ls' => .1]);
    $k->micro(29.4, 9.2, 42, 'SANANDREASSTATEIDENTIFICATION', $pal[1]);
    // Lichtbild, Folie über der Fotoecke, Inhaberunterschrift über dem unteren Bildrand
    $k->photo(3, 10.6, 24.6, 31.4, $c['photo'], $c['initials'])->holo(24.4, 37.6, 5.2);
    $k->holder(3, 43.2, 28, $c['name'], 5);
    $x = 29.4;
    $k->text($x, 13.6, '4d', 1.05, ['c' => '#4a5666'])->text($x + 2.1, 13.6, $number, 1.45, ['b' => 1, 'c' => $pal[0]])->text($x + 10.2, 13.8, $c['no'], 4.1, ['b' => 1, 'w' => 27, 'r' => 1]);
    $k->text($x, 17.4, '1', 1.05, ['c' => '#4a5666'])->text($x + 2.1, 17.6, mb_strtoupper($c['last']), 2.7, ['b' => 1, 'w' => 38, 'r' => 1])->text($x, 20.4, '2', 1.05, ['c' => '#4a5666'])->text($x + 2.1, 20.6, mb_strtoupper($c['first']), 2.7, ['b' => 1, 'w' => 38, 'r' => 1])
        ->text($x, 23.3, '8', 1.05, ['c' => '#4a5666'])->para($x + 2.1, 23.4, mb_strtoupper($c['address']), 2.05, 41, ['b' => 1], 2);
    // Zwei Spalten: links Daten und Merkmale der Karte, rechts die Personenbeschreibung
    $line($x, 29.6, '3', $f3, $c['dob'], 10.2, 23, ['s' => 2.5, 'r' => 1]);
    $line($x, 32.8, '4b', $f4b, $c['until'], 10.2, 23, ['s' => 2.5, 'c' => $red]);
    $line($x, 36, $own[0][0], $own[0][1], $own[0][2], 10.2, 25, ['s' => 2.2]);
    $line($x, 39, $own[1][0], $own[1][1], $own[1][2], 10.2, 25, ['s' => 2.2]);
    $line($x, 43, '4a', $f4a, $c['issued'], 10.2, 23, ['s' => 2.2]);
    $line($x, 46, '5', $f5, $c['number'], 10.2, 30, ['s' => 1.7]);
    $y = 29.6;
    foreach ([['15', $f15, $c['sex']], ['16', $f16, $c['height']], ['17', $f17, $c['weight']], ['18', $f18, $eyes], ['19', $f19, $hair]] as [$no, $lab, $v]) {
        if ($v !== '') {
            $line(55.4, $y, $no, $lab, $v, 8.2, 15, ['s' => 2.1]);
            $y += 2.9;
        }
    }
    $heart(57, 46);
    $icon = match ($key) {
        'gov_behinderung' => 'wheelchair', 'gov_lizenz' => LICENSE_CARDS[$s('art')][0] ?? 'anchor', 'pd_waffenkarte' => 'scope', default => '',
    };
    if ($icon !== '') {
        identity_icon($k, $icon, 77.4, 16.4, 7, $pal[0]);
    }
    $gold(77.5, 38.6, 5.9);
    $k->text(82.4, 51.6, 'SA', 5, ['a' => 'end', 'b' => 1, 'c' => $pal[1], 'o' => .28, 'r' => 1]);
    $k->micro(0, 53.1, 85.6, mb_strtoupper(IdCard::mrzText($c['last'] . $c['first'])) . $c['no'], $pal[1])->sheet();
    return [$k, identity_state_us_back($c, $title, $pal, false)];
}

/** Rückseite: großer 2D-Barcode oben, darunter Erläuterungen, Prüfcode, Siegel und Unterschrift der Behörde. */
function identity_state_us_back(array $c, string $title, array $pal, bool $tall): IdCard
{
    $s = $c['s'];
    $red = '#b01722';
    $b = identity_ground($c, $c['key'], $tall ? 54.0 : 85.6, $tall ? 85.6 : 54.0, true);
    $full = $tall ? 48 : 60;
    $b->rect(2.5, 2.6, $full + 1.4, 13.4, '#fff', .3)->pdf417(3.2, 3.3, $full, 12, $c['no'] . $c['name'] . $c['dob'], 16, $tall ? 7 : 9);
    $b->text(3.2, 19.6, mb_strtoupper($title), 2.3, ['b' => 1, 'c' => $pal[1], 'w' => $tall ? 47 : 36])->text($tall ? 3.2 : 63.4, $tall ? 21.9 : 19.6, $c['org'], 1.4, ['a' => $tall ? 'start' : 'end', 'w' => $tall ? 47 : 23, 'c' => '#333']);
    $y = $tall ? 26.5 : 24.4;
    $col = $tall ? 24 : 31;
    if ($c['key'] === 'gov_fuehrerschein') {
        $i = 0;
        foreach (DRIVER_CLASSES as $ck => [$lab, , $am]) {
            $has = isset($c['classes'][$ck]);
            $cx = 3.2 + ($i % 2) * $col;
            $cy = $y + intdiv($i++, 2) * 5.2;
            identity_icon($b, $ck, $cx + 3, $cy - .4, 5, $has ? $pal[1] : '#a9b2bb');
            $b->text($cx + 6.8, $cy + .1, dt('Klasse') . ' ' . $am, 1.8, ['b' => 1, 'c' => $has ? $red : '#98a1aa'])->text($cx + 6.8, $cy + 1.9, dt($lab), 1.3, ['w' => $col - 7.4, 'c' => $has ? '#222' : '#98a1aa']);
        }
        $y += 10.2;
        $b->text(3.2, $y, dt('Auflagen') . ': ' . ($s('auflagen') ?: dt('keine')), 1.5, ['w' => $tall ? 47 : 60]);
    } elseif ($c['key'] === 'pd_waffenkarte') {
        $b->text(3.2, $y, dt('Eingetragene Waffe(n)'), 1.3, ['c' => '#3c5877'])->para(3.2, $y + 2.2, $s('waffen'), 1.6, 60, ['f' => 'mono', 'b' => 1], 4);
    } elseif ($c['key'] === 'gov_behinderung') {
        $opts = array_values(array_filter(array_map(fn($x) => dt(opt_label($c['type'], 'merkzeichen', $x)), (array) ($c['d']['merkzeichen'] ?? []))));
        $b->text(3.2, $y, dt('Berechtigungen'), 1.3, ['c' => '#3c5877']);
        foreach ($opts as $i => $o) {
            $b->text(3.2, $y + 2.6 + $i * 2.6, '■ ' . $o, 1.7, ['b' => 1, 'w' => 60, 'c' => $pal[1]]);
        }
    } else {
        $f = $c['key'] === 'gov_aufenthalt' ? [['Geburtsland', $s('geburtsort')], ['Nebenbestimmungen', $s('auflagen') ?: dt('keine')]]
            : ($c['key'] === 'gov_lizenz' ? [['Klassen / Umfang', $s('umfang') ?: dt('ohne Einschränkung')], ['Auflagen', $s('auflagen') ?: dt('keine')]] : [['Geburtsort', $s('geburtsort')], ['Staatsangehörigkeit', $s('nationalitaet') ?: 'San Andreas']]);
        $b->field(3.2, $y, '', dt($f[0][0]), $f[0][1], ['w' => $col - 1.4])->field(3.2 + $col, $y, '', dt($f[1][0]), $f[1][1], ['w' => $col - 1.4])->field(3.2, $y + 5, '', dt('Bürger-ID'), $c['cid'], ['w' => 38, 'f' => 'mono', 's' => 1.9]);
    }
    $sign = function (float $x, float $y) use ($b, $c): void {
        $b->issuer($c['u'], $x, $y - 5.8, 22, 5.6)->raw("<path d=\"M$x {$y}h24\" stroke=\"#333\" stroke-width=\".12\"/>")->text($x, $y + 1.6, dt('Ausstellende Stelle') . ' · ' . user_display($c['u']), 1.15, ['w' => 34, 'c' => '#333']);
    };
    $addr = trim(org('org_street') . ' · ' . org('org_city'), ' ·');
    if ($tall) {
        $b->para(3.2, 41.6, dt(identity_note($c['key'])), 1.4, 47, ['c' => '#2a3440'], 5);
        $b->qr($c['doc'], 3.7, 49.6, 15)->text(11.2, 67.4, $c['code'], 1.7, ['a' => 'middle', 'f' => 'mono', 'b' => 1])->stamp($c['doc'], 38, 57.4, 7);
        $sign(3.2, 75.4);
        $b->barcode(30, 69.4, 21, 5, $c['no'])->text(51, 76.4, $c['no'], 1.4, ['a' => 'end', 'f' => 'mono', 'b' => 1]);
        $b->text(3.2, 81.6, trim($c['org'] . ' · ' . $addr, ' ·'), 1.15, ['w' => 47, 'c' => '#333'])->micro(0, 84.8, 54, 'SANANDREASSTATEIDENTIFICATION', $pal[1]);
        return $b;
    }
    $b->qr($c['doc'], 67.6, 3.2, 14.4)->text(74.8, 20, $c['code'], 1.6, ['a' => 'middle', 'f' => 'mono', 'b' => 1])->stamp($c['doc'], 74.8, 29, 6.2);
    $b->para(3.2, 38.4, dt(identity_note($c['key'])), 1.4, 60, ['c' => '#2a3440'], 3);
    $sign(3.2, 49.4);
    $b->rect(49.2, 41.8, 33.8, 6.4, '#fff', .2)->barcode(50, 42.2, 32.2, 4.2, $c['no'])->text(66.1, 47.8, $c['no'], 1.3, ['a' => 'middle', 'f' => 'mono', 'b' => 1]);
    $b->text(83, 51, trim($c['org'] . ' · ' . $addr, ' ·'), 1.15, ['a' => 'end', 'w' => 44, 'c' => '#333'])->micro(0, 53.1, 85.6, 'SANANDREASSTATEIDENTIFICATION', $pal[1]);
    return $b;
}

/** Europäischer Aufbau derselben Karten. */
function identity_state_eu(array $c): array
{
    $s = $c['s'];
    $pal = identity_palette($c);
    $dl = $c['key'] === 'gov_fuehrerschein';
    $art = $dl ? 'eu_fuehrerschein' : $c['key'];
    $k = identity_ground($c, $art);
    $k->rect(0, 0, 85.6, 12.4, $k->gradient('tb', [[0, '#ffffff', .7], [1, '#ffffff', .3]], 1, 0));
    // Kopf: Staatsflagge, Titel
    identity_flag($k, 3.2, 2.4, 12.8, 9.2);
    $title = $c['key'] === 'gov_lizenz' && $s('art') !== '' ? dt($s('art')) : $c['title'];
    $k->text(18, 6.2, mb_strtoupper(dt('Staat San Andreas')), 2.3, ['f' => 'title', 'c' => $pal[1], 'ls' => .2])->text(18, 10.7, mb_strtoupper($title), 4, ['c' => $pal[0], 'b' => 1, 'w' => 63]);
    $k->text(82.2, 6.4, $c['no'], 3.2, ['a' => 'end', 'b' => 1, 'f' => 'mono', 'w' => 22]);
    $k->raw("<path d=\"M18 12.4H82.2\" stroke=\"{$pal[0]}\" stroke-width=\".2\"/>")->micro(18, 13.4, 64, 'STAATSANANDREASAUSWEISDOKUMENT', $pal[1]);
    $k->photo(3.4, 14.6, 25, 32, $c['photo'], $c['initials'], $c['key'] === 'gov_ausweis' ? 'gray' : '');
    $f = fn(float $x, float $y, string $no, string $l, string $v, float $w = 25, float $sz = 2.3) => $k->field($x, $y, $no, dt($l), $v, ['s' => $sz, 'w' => $w, 'lc' => $pal[1]]);
    $x = 31;
    if ($dl) {
        foreach ([['1.', $c['last'], 2.7], ['2.', $c['first'], 2.7], ['3.', trim($c['dob'] . '  ' . $s('geburtsort')), 2.3], ['4a.', $c['issued'] . '   4c. ' . org('org_short'), 2.3], ['4b.', $c['until'], 2.3], ['5.', $c['no'], 2.3]] as $i => [$no, $v, $sz]) {
            $k->text($x, 17.6 + $i * 3.9, $no, 1.9, ['c' => $pal[1]])->text($x + 5, 17.6 + $i * 3.9, $v, $sz, ['b' => 1, 'w' => 36]);
        }
        $k->text($x, 42.4, '7.', 1.9, ['c' => $pal[1]])->holder($x + 5, 39.6, 24, $c['name'], 3.7);
        $k->text($x, 48.8, '9.', 1.9, ['c' => $pal[1]])->text($x + 5, 49, implode(' / ', array_column($c['classes'], 1)), 3.2, ['b' => 1, 'c' => $pal[0]]);
    } else {
        $f($x, 16.2, '', 'Name', $c['last'], 42, 2.8);
        $f($x, 21, '', 'Vornamen', $c['first'], 42, 2.8);
        $rows = match ($c['key']) {
            'gov_aufenthalt' => [['Geburtsdatum', $c['dob']], ['Staatsangehörigkeit', $s('nationalitaet')], ['Art des Titels', $s('art') !== '' ? dt($s('art')) : ''], ['Geburtsland', $s('geburtsort')], ['Gültig bis', $c['until']], ['Nebenbestimmungen', $s('auflagen')]],
            'gov_behinderung' => [['Geburtsdatum', $c['dob']], ['Grad der Behinderung', $s('grad') !== '' ? $s('grad') . ' %' : ''], ['Bürger-ID', $c['cid']], ['Ausgestellt', $c['issued']], ['Gültig bis', $c['until']]],
            'gov_lizenz' => [['Geburtsdatum', $c['dob']], ['Klassen / Umfang', $s('umfang') ?: dt('ohne Einschränkung')], ['Ausgestellt', $c['issued']], ['Auflagen', $s('auflagen') ?: dt('keine')], ['Gültig bis', $c['until']]],
            'pd_waffenkarte' => [['Geburtsdatum', $c['dob']], ['Erlaubnis', dt('Waffenschein (Führen)')], ['Ausgestellt', $c['issued']], ['Auflagen', $s('auflagen') ?: dt('keine')], ['Gültig bis', $c['until']]],
            default => [['Geburtsdatum', $c['dob']], ['Staatsangehörigkeit', $s('nationalitaet') ?: 'San Andreas'], ['Geburtsort', $s('geburtsort')], ['Geschlecht', $c['sex']], ['Gültig bis', $c['until']], ['Zugangsnummer', substr((string) (crc32($c['no']) + 1000000), -6)]],
        };
        foreach (array_values(array_filter($rows, fn($r) => $r[1] !== '')) as $i => [$l, $v]) {
            $f($x + ($i % 2) * 24, 26.4 + intdiv($i, 2) * 5, '', $l, $v, $i % 2 ? 26 : 22.5, 2.2);
        }
        $k->holder($x, 43.4, 27, $c['name'], 4.4)->text($x, 51, dt('Unterschrift Inhaber/in'), 1.1, ['c' => $pal[1]]);
    }
    if ($c['key'] === 'gov_lizenz' || $c['key'] === 'pd_waffenkarte') {
        identity_icon($k, $c['key'] === 'gov_lizenz' ? (LICENSE_CARDS[$s('art')][0] ?? 'anchor') : 'scope', 77.6, 18.4, 7, $pal[0]);
    } elseif ($c['key'] === 'gov_behinderung') {
        identity_icon($k, 'wheelchair', 77, 19, 7, $pal[0]);
    }
    $k->photo(72, 38.6, 10, 12.6, $c['photo'], $c['initials'], 'ghost')->holo(66, 45, 6.4)->text(16, 49.4, $c['no'], 1.7, ['a' => 'middle', 'b' => 1, 'f' => 'mono', 'o' => .6])->micro(0, 53.1, 85.6, $c['no'] . 'SANANDREAS', $pal[1])->sheet();

    // ------------------------------------------------------------- Rückseite
    $b = identity_ground($c, $art, 85.6, 54, true);
    $g = fn(float $x, float $y, string $l, string $v, float $w = 24) => $b->field($x, $y, '', dt($l), $v, ['s' => 2, 'w' => $w, 'lc' => $pal[1]]);
    if ($dl) {
        $b->raw("<g stroke=\"{$pal[1]}\" stroke-width=\".12\" fill=\"none\"><path d=\"M4 4H62M4 7.4H62M4 12.4H62M4 17.4H62M4 22.4H62M4 27.4H62M4 4V27.4M13 4V27.4M28 4V27.4M45 4V27.4M62 4V27.4\"/></g>");
        foreach ([[8.5, '9.'], [20.5, ''], [36.5, '10.'], [53.5, '11.']] as [$tx, $t]) {
            $b->text($tx, 6.4, $t, 1.8, ['a' => 'middle', 'c' => $pal[1]]);
        }
        $i = 0;
        foreach (DRIVER_CLASSES as $ck => [$lab, $de]) {
            $has = isset($c['classes'][$ck]);
            $yy = 7.4 + $i++ * 5;
            $b->text(8.5, $yy + 3.4, $de, 2.6, ['a' => 'middle', 'b' => 1, 'c' => $has ? '#111' : '#9aa3ac'])->text(36.5, $yy + 3.2, $has ? $c['issued'] : '—', 1.9, ['a' => 'middle', 'f' => 'mono', 'b' => 1])->text(53.5, $yy + 3.2, $has ? $c['until'] : '—', 1.9, ['a' => 'middle', 'f' => 'mono', 'b' => 1]);
            identity_icon($b, $ck, 20.5, $yy + 2.5, 5, $has ? $pal[1] : '#b5bcc4');
        }
        $b->text(4, 30.2, '12. ' . ($s('auflagen') ?: dt('keine')), 1.8, ['w' => 58, 'b' => 1]);
        $b->para(4, 34, dt('1. Name  2. Vornamen  3. Geburtsdatum und -ort  4a. Ausgestellt  4b. Gültig bis  4c. Behörde  5. Nummer  7. Unterschrift  9. Klassen  10. Erteilt am  11. Gültig bis  12. Auflagen'), 1.2, 58, ['c' => '#444'], 3);
    } else {
        $g(4, 4, 'Anschrift', str_replace("\n", ', ', $c['address']), 56);
        $cells = array_values(array_filter([['Größe', $c['height']], ['Augenfarbe', $c['eyes']], ['Haarfarbe', $c['hair']], ['Ausgestellt', $c['issued']], ['Behörde', org('org_short')], ['Bürger-ID', $c['cid']]], fn($r) => $r[1] !== ''));
        foreach ($cells as $i => [$l, $v]) {
            $g(4 + ($i % 3) * 20, 9 + intdiv($i, 3) * 4.8, $l, $v, 19);
        }
        if ($c['key'] === 'pd_waffenkarte') {
            $b->text(4, 20, dt('Eingetragene Waffe(n)'), 1.2, ['c' => $pal[1]])->para(4, 22, $s('waffen'), 1.5, 57, ['f' => 'mono', 'b' => 1], 3);
        } elseif ($c['key'] === 'gov_behinderung') {
            foreach (array_values((array) ($c['d']['merkzeichen'] ?? [])) as $i => $o) {
                $b->text(4 + ($i % 2) * 29, 22 + intdiv($i, 2) * 3, '■ ' . dt(opt_label($c['type'], 'merkzeichen', $o)), 1.7, ['b' => 1, 'c' => $pal[1], 'w' => 28]);
            }
        } else {
            $b->para(4, 21, dt(identity_note($c['key'])), 1.35, 57, ['c' => '#333'], 4);
        }
        $b->issuer($c['u'], 4, 25.6, 22, 5.4)->text(4, 32.4, dt('Ausstellende Stelle') . ' · ' . user_display($c['u']), 1.15, ['w' => 56, 'c' => '#333']);
    }
    $b->qr($c['doc'], 67, 5, 14)->text(74, 21.4, $c['code'], 1.6, ['a' => 'middle', 'f' => 'mono', 'b' => 1])->stamp($c['doc'], 74, 29.4, 6.2);
    // Maschinenlesbare Zone (TD1)
    $b->rect(0, 37.4, 85.6, 16.6, '#fff', 0, 'opacity=".72"');
    $no = IdCard::mrzText($c['no'], 9);
    $dob = ($c['p']['dob'] ?? '') !== '' ? date('ymd', strtotime((string) $c['p']['dob'])) : '<<<<<<';
    $exp = $s('valid_until') !== '' ? date('ymd', strtotime($s('valid_until'))) : '<<<<<<';
    $l1 = substr(str_pad('IDXSA' . $no . IdCard::mrzCheck($no) . IdCard::mrzText($c['cid']), 30, '<'), 0, 30);
    $l2 = $dob . IdCard::mrzCheck($dob) . (['m' => 'M', 'w' => 'F'][$c['p']['gender'] ?? ''] ?? '<') . $exp . IdCard::mrzCheck($exp) . 'XSA<<<<<<<<<<<';
    $l2 .= IdCard::mrzCheck(substr($l1, 5) . substr($l2, 0, 7) . substr($l2, 8, 7) . substr($l2, 18, 11));
    $b->mrz(4, 42.4, 77.6, [$l1, $l2, IdCard::mrzText($c['last'] . '<<' . $c['first'], 30)], 4);
    return [$k, $b];
}

/** Flagge des Staats San Andreas (keine Europaflagge: der Staat liegt in den USA). */
function identity_flag(IdCard $k, float $x, float $y, float $w, float $h): void
{
    $rays = '';
    for ($i = 0; $i < 13; $i++) {
        $a = M_PI * (1 + ($i + .5) / 13);
        [$u, $v] = [cos($a - .06), sin($a - .06)];
        [$p, $q] = [cos($a + .06), sin($a + .06)];
        $rays .= sprintf('M%.2f %.2fL%.2f %.2fL%.2f %.2fZ', 1.6 * cos($a), 1.6 * sin($a), 9 * $u, 9 * $v, 9 * $p, 9 * $q);
    }
    $id = 'fl' . (int) ($x * 10);
    $k->def("<clipPath id=\"$id\"><rect x=\"-6.4\" y=\"-4.6\" width=\"12.8\" height=\"9.2\" rx=\".7\"/></clipPath>");
    $k->raw('<g transform="translate(' . ($x + $w / 2) . ' ' . ($y + $h / 2) . ') scale(' . round($w / 12.8, 3) . ')"><g clip-path="url(#' . $id . ')"><rect x="-6.4" y="-4.6" width="12.8" height="9.2" fill="#16305f"/>'
        . '<g transform="translate(0 2)"><path d="' . $rays . '" fill="#e9b949" opacity=".5"/></g>'
        . '<path d="M-6.4 2L-3.6 -.4L-2.3 .7L.2 -1.7L2.6 .6L3.9 -.5L6.4 1.7V2.6H-6.4Z" fill="#f4f1e6"/><path d="M.2 -1.7L2.6 .6L1.2 2.2L.6 .4ZM-3.6 -.4L-2.3 .7L-3 2.2ZM3.9 -.5L6.4 1.7V2.2H4.4Z" fill="#b9c4d4"/>'
        . '<rect x="-6.4" y="2.2" width="12.8" height="2.4" fill="#a61c28"/><rect x="-6.4" y="2.05" width="12.8" height=".3" fill="#e9b949"/>'
        . '<path d="' . IdCard::star(0, -2.6, 1.35, .54) . '" fill="#f6cf55"/></g>'
        . '<rect x="-6.33" y="-4.53" width="12.66" height="9.06" rx=".65" fill="none" stroke="#0b1c3a" stroke-opacity=".45" stroke-width=".14"/></g>');
    $k->text($x + $w / 2, $y + $h * .925, 'SAN ANDREAS', 1.35 * $w / 12.8, ['a' => 'middle', 'b' => 1, 'c' => '#fff', 'ls' => .12]);
}

/** Hinweistext auf der Rückseite. */
function identity_note(string $key): string
{
    return [
        'gov_fuehrerschein' => 'Beim Führen eines Fahrzeugs mitzuführen und auf Verlangen vorzuzeigen. Anschriftenänderungen sind innerhalb von 10 Tagen zu melden.',
        'gov_aufenthalt' => 'Die Inhaberin / der Inhaber ist zum Aufenthalt im Staat San Andreas berechtigt. Stets mitzuführen und auf Verlangen vorzuzeigen.',
        'gov_lizenz' => 'Bei Ausübung der lizenzierten Tätigkeit mitzuführen und auf Verlangen vorzuzeigen. Nicht übertragbar.',
        'gov_behinderung' => 'Der Ausweis ist beim Parken gut sichtbar auszulegen. Missbrauch wird verfolgt. Nicht übertragbar.',
        'pd_waffenkarte' => 'Beim Führen einer Waffe mitzuführen und unaufgefordert vorzuzeigen. Nicht gültig in Gerichten, Schulen und Regierungsgebäuden.',
    ][$key] ?? 'Diese Karte dient dem Nachweis der Identität und berechtigt nicht zum Führen von Fahrzeugen. Verlust bitte sofort melden.';
}

/** Kleine Piktogramme (Fahrzeugklassen, Lizenzen). Mittelpunkt $x/$y, Breite $s. */
function identity_icon(IdCard $k, string $name, float $x, float $y, float $s, string $col): void
{
    $wheel = fn(float $cx, float $r = 1.5) => "<circle cx=\"$cx\" cy=\"2.6\" r=\"$r\"/><circle cx=\"$cx\" cy=\"2.6\" r=\"" . $r * .4 . '" fill="#fff"/>';
    $p = [
        'pkw' => '<path d="M-6.6 2.4V.4Q-6.4 -.5 -5 -.7L-3 -3.1Q-2.6 -3.6 -1.8 -3.6H1.8Q2.6 -3.6 3.2 -3L5 -.8Q6.6 -.5 6.7 .8V2.4Z"/><path d="M-3.6 -.9L-2.2 -2.7H-.4V-.9ZM.4 -.9V-2.7H1.8L3.6 -.9Z" fill="#fff"/>' . $wheel(-3.8) . $wheel(3.8),
        'motorrad' => '<path d="M-4 2.6L-1.6 -.6L2 -.8L4 2.6L3.2 2.8L1.4 .4L-.6 1.8H-3Z"/><path d="M-3.8 -1.6H-.6L.2 -.4H-3ZM1.2 -2.8L3 -2.4L4.2 2.4L3.4 2.6L2.2 -1.4L1 -2Z"/>' . $wheel(-4, 1.9) . $wheel(4, 1.9),
        'lkw' => '<path d="M-7 2.4V-4H2.4V2.4ZM3 2.4V-2.4H5L6.8 -.2V2.4Z"/><path d="M3.8 -.3V-1.7H4.7L5.8 -.3Z" fill="#fff"/>' . $wheel(-4.6) . $wheel(-1.4) . $wheel(4.8),
        'bus' => '<path d="M-7 2.4V-3.2Q-7 -4 -6.2 -4H6Q7 -4 7 -3V2.4Z"/><path d="M-6.2 -.8V-3H-4.2V-.8ZM-3.6 -.8V-3H-1.6V-.8ZM-1 -.8V-3H1V-.8ZM1.6 -.8V-3H3.6V-.8ZM4.2 -.8V-3H6.2V-.8Z" fill="#fff"/>' . $wheel(-4.2) . $wheel(4.2),
        'anchor' => '<path d="M-.6 -3.6H.6V4.2Q3.6 3.6 4.2 1L3 1.4L4.8 -1.4L6 1.8L5 1.4Q4 5.4 0 5.9Q-4 5.4 -5 1.4L-6 1.8L-4.8 -1.4L-3 1.4L-4.2 1Q-3.6 3.6 -.6 4.2ZM-2.8 -2.6H2.8V-1.6H-2.8Z"/><circle cy="-4.8" r="1.5"/><circle cy="-4.8" r=".7" fill="#fff"/>',
        'plane' => '<path d="M0 -6.4Q.9 -6 .9 -3.6V-1.4L6.4 2V3.4L.9 1.7V4.4L2.6 5.6V6.6L0 5.9L-2.6 6.6V5.6L-.9 4.4V1.7L-6.4 3.4V2L-.9 -1.4V-3.6Q-.9 -6 0 -6.4Z"/>',
        'heli' => '<path d="M-6.6 -4.3H5V-3.6H-.4V-2.6Q3.8 -2.4 4.2 1Q4.2 2.2 3 2.2H-1.6Q-3 2 -3.2 .2L-6.4 -.4V-2L-3 -1.6Q-2.4 -2.6 -1.2 -2.6V-3.6H-6.6ZM-3.4 3.6H4.6V4.3H-3.4ZM-1.6 2H-1V3.8H-1.6ZM2.4 2H3V3.8H2.4Z"/><path d="M.8 -1.6Q3 -1.2 3.3 .4H.8Z" fill="#fff"/>',
        'taxi' => '<path d="M-1.4 -5H1.4V-3.6H-1.4ZM-6.6 2.4V.4Q-6.4 -.5 -5 -.7L-3 -3.1Q-2.6 -3.6 -1.8 -3.6H1.8Q2.6 -3.6 3.2 -3L5 -.8Q6.6 -.5 6.7 .8V2.4Z"/><path d="M-3.6 -.9L-2.2 -2.7H-.4V-.9ZM.4 -.9V-2.7H1.8L3.6 -.9ZM-5 .2H-4V1H-5ZM-3 .2H-2V1H-3ZM-1 .2H0V1H-1ZM1 .2H2V1H1ZM3 .2H4V1H3Z" fill="#fff"/>' . $wheel(-3.8) . $wheel(3.8),
        'scope' => '<path fill-rule="evenodd" d="M0 -5A5 5 0 1 0 .01 -5ZM0 -4A4 4 0 1 1 -.01 -4Z"/><path d="M-.35 -6.4H.35V-1.4H-.35ZM-.35 1.4H.35V6.4H-.35ZM-6.4 -.35H-1.4V.35H-6.4ZM1.4 -.35H6.4V.35H1.4Z"/><circle r=".7"/>',
        'fish' => '<path d="M-6.4 -2.6L-3.4 -.6Q0 -4 5 -.9Q6.2 0 5 .9Q0 4 -3.4 .6L-6.4 2.6L-5.2 0Z"/><circle cx="3.6" cy="-.5" r=".55" fill="#fff"/>',
        'wheelchair' => '<circle cx="-.6" cy="-5.2" r="1.3"/><path d="M-1.4 -3.4H.2L.5 -.6H3.4L4.8 3.4L6 3L6.4 4.2L4 5L2.4 .8H-.8Z"/><path fill="none" stroke="' . $col . '" stroke-width="1" d="M-1.6 -1.4A3.6 3.6 0 1 0 3 3.4"/>',
    ][$name] ?? '';
    $k->raw("<g transform=\"translate($x $y) scale(" . round($s / 13.4, 3) . ")\" fill=\"$col\">$p</g>");
}

// ===================================================================== Reisepass

/** Vorne die Datenseite, hinten der Einband. */
function identity_passport(array $c): array
{
    $s = $c['s'];
    $k = identity_ground($c, 'pass', 125, 88);
    $k->surface = 'paper';
    $k->text(5, 7, mb_strtoupper(dt('Staat San Andreas')), 3.6, ['f' => 'title', 'c' => '#122c4d', 'ls' => .3])->text(5, 11.6, mb_strtoupper(dt($s('passart') ?: 'Reisepass')), 3.8, ['b' => 1, 'c' => '#8a1c2b']);
    $k->micro(0, 13.6, 125, 'SANANDREASREISEPASS', '#122c4d', .6);
    $k->photo(5, 16, 34, 43.5, $c['photo'], $c['initials']);
    $f = fn(float $x, float $y, string $l, string $v, float $w = 30, float $sz = 2.8) => $k->field($x, $y, '', dt($l), $v, ['s' => $sz, 'l' => 1.4, 'w' => $w, 'lc' => '#27507f']);
    $f(43, 17.4, 'Art', 'P', 8);
    $f(54, 17.4, 'Staat', 'XSA', 12);
    $f(86, 17.4, 'Pass-Nr.', $c['no'], 34, 3.4);
    $f(43, 23.6, 'Name', mb_strtoupper($c['last']), 76, 3.3);
    $f(43, 29.6, 'Vornamen', mb_strtoupper($c['first']), 76, 3.3);
    $f(43, 35.6, 'Staatsangehörigkeit', mb_strtoupper($s('nationalitaet') ?: 'San Andreas'), 40);
    $f(43, 41, 'Geburtsdatum', $c['dob']);
    $f(76, 41, 'Geschlecht', $c['sex'], 10);
    $f(90, 41, 'Geburtsort', $s('geburtsort'), 30);
    $f(43, 46.4, 'Ausgestellt', $c['issued']);
    $f(76, 46.4, 'Behörde', $c['org'], 28.5, 2.4);
    $f(43, 51.8, 'Gültig bis', $c['until']);
    $k->holder(74, 53, 30, $c['name'], 5.4)->text(76, 60.6, dt('Unterschrift Inhaber/in'), 1.3, ['c' => '#27507f']);
    $k->photo(106, 45.6, 13.6, 17, $c['photo'], $c['initials'], 'ghost')->holo(35.5, 54.5, 8.2)->sheet(.2);
    $k->rect(0, 65, 125, 23, '#fff', 0, 'opacity=".75"');
    $no = IdCard::mrzText($c['no'], 9);
    $dob = ($c['p']['dob'] ?? '') !== '' ? date('ymd', strtotime((string) $c['p']['dob'])) : '<<<<<<';
    $exp = $s('valid_until') !== '' ? date('ymd', strtotime($s('valid_until'))) : '<<<<<<';
    $pid = IdCard::mrzText($c['cid'], 14);
    $l2 = $no . IdCard::mrzCheck($no) . 'XSA' . $dob . IdCard::mrzCheck($dob) . (['m' => 'M', 'w' => 'F'][$c['p']['gender'] ?? ''] ?? '<') . $exp . IdCard::mrzCheck($exp) . $pid . IdCard::mrzCheck($pid);
    $l2 .= IdCard::mrzCheck(substr($l2, 0, 10) . substr($l2, 13, 7) . substr($l2, 21, 22));
    $k->mrz(5, 73, 115, ['P<XSA' . IdCard::mrzText($c['last'] . '<<' . $c['first'], 39), $l2], 4.2);
    // Einband
    $b = new IdCard(125, 88, $c['seed'] . 'b');
    $b->surface = 'paper';
    $b->image(['Dienstpass' => 'cover_dienst', 'Diplomatenpass' => 'cover_diplomat'][$s('passart')] ?? 'cover');
    $gold = $b->gradient('go', [[0, '#e9c878', 1], [.35, '#b98a35', 1], [.55, '#efd591', 1], [1, '#a87c2c', 1]]);
    $foil = ['a' => 'middle', 'c' => $gold, 'f' => 'title', 'w' => 54];
    // Prägung: dunkle Kante oben links, helle unten rechts
    $press = function (float $y, string $t, float $size, float $ls) use ($b, $foil): void {
        $b->text(93.7 - .09, $y - .1, $t, $size, ['c' => '#000', 'o' => .55, 'ls' => $ls] + $foil)->text(93.7 + .08, $y + .09, $t, $size, ['c' => '#fff', 'o' => .16, 'ls' => $ls] + $foil)->text(93.7, $y, $t, $size, ['ls' => $ls] + $foil);
    };
    $press(13.6, mb_strtoupper(dt('Staat San Andreas')), 4.2, .35);
    $b->image('crest', 73.7, 20, 40, 40)->ring(93.7, 40, 15.05, 'LIBERTAS ET ORDO ★ ' . mb_strtoupper(dt('Staat San Andreas')) . ' ★ ', 2.3, '#d8b25c');
    $press(70.6, mb_strtoupper(dt($s('passart') ?: 'Reisepass')), 5.6, .5);
    $b->raw("<g transform=\"translate(93.7 78.4)\" fill=\"none\" stroke=\"$gold\" stroke-width=\".55\"><rect x=\"-4.4\" y=\"-2.5\" width=\"8.8\" height=\"5\"/><circle r=\"1.4\"/><path d=\"M-4.4 0H-1.4M1.4 0H4.4\"/></g>");
    $b->qr($c['doc'], 8, 62, 15)->text(8, 81, $c['code'], 1.9, ['f' => 'mono', 'b' => 1, 'c' => '#e8dcb8'])->para(27, 66, dt('Dieser Pass bleibt Eigentum des Staats San Andreas. Verlust oder Diebstahl ist sofort zu melden. Veränderungen machen ihn ungültig.'), 1.7, 32, ['c' => '#cfc6a8'], 7);
    $b->text(8, 84.4, $c['number'], 1.5, ['f' => 'mono', 'c' => '#cfc6a8']);
    return [$k, $b];
}

// ===================================================================== Dienstausweis, Anwaltsausweis

function identity_agency(array $c): array
{
    $s = $c['s'];
    $col = (string) (setting('theme_primary', '') ?: '');
    $kind = faction_kind();
    $main = preg_match('/^#[0-9a-f]{6}$/i', $col) ? $col : (['police' => '#1d3a6e', 'fire' => '#a3161a', 'rescue' => '#b34700', 'justice' => '#6b1e2e', 'government' => '#2f5d50', 'law' => '#1f3d36'][$kind] ?? '#0b4f9c');
    $dark = '#' . implode('', array_map(fn($h) => str_pad(dechex((int) (hexdec($h) * .45)), 2, '0', STR_PAD_LEFT), str_split(substr($main, 1), 2)));
    $func = $s('function') ?: (string) ($c['emp']['rank_name'] ?? '');
    $badge = (string) ($c['emp']['badge_number'] ?? '');
    $k = identity_ground($c, 'dienst');
    $k->rect(0, 0, 85.6, 54, $main, 0, 'opacity=".07"');
    // Kopfband mit Wappen
    $k->rect(0, 0, 85.6, 13.4, $k->gradient('hd', [[0, $dark, 1], [.55, $main, 1], [1, $dark, 1]], 1, 0))->rect(0, 13.4, 85.6, .7, $k->gradient('au', [[0, '#a97a22', 1], [.5, '#f6e09a', 1], [1, '#a97a22', 1]], 1, 0));
    $k->raw("<circle cx=\"9.4\" cy=\"9.6\" r=\"7.7\" fill=\"#fff\" stroke=\"#c79a36\" stroke-width=\".5\"/>")->logo(3.6, 3.8, 11.6);
    $k->text(19.4, 5, mb_strtoupper(dt('Staat San Andreas')), 1.6, ['c' => '#f3dc8a', 'ls' => .4, 'b' => 1])->text(19.4, 9.6, mb_strtoupper($c['org']), 3.4, ['b' => 1, 'c' => '#fff', 'w' => 63]);
    $k->text(19.4, 12.2, mb_strtoupper($c['title']), 1.6, ['c' => '#fff', 'ls' => .5]);
    $k->rect(3.1, 18.5, 22.95, 29.2, '#000', .3, 'opacity=".16"')->photo(3.3, 18.7, 22.4, 28.6, $c['photo'], $c['initials']);
    $x = 29;
    $k->text($x, 20.8, mb_strtoupper($c['last']), 4, ['b' => 1, 'c' => $dark, 'w' => 37, 'r' => 1])->text($x, 24.6, trim(($c['emp']['title'] ?? '') . ' ' . $c['first']), 3, ['w' => 37]);
    $k->rect($x, 26.4, min(52, IdCard::measure(mb_strtoupper($func), true) * 2.53 + 3), 4, $main, .5)->text($x + 1.5, 29.2, mb_strtoupper($func), 2.3, ['b' => 1, 'c' => '#fff', 'w' => 49]);
    $k->text($x, 33.2, (string) ($c['emp']['departments'] ?? ''), 1.9, ['w' => 50, 'c' => '#333']);
    $k->field($x, 35.8, '', dt('Dienst-Nr.'), $badge ?: '—', ['s' => 3, 'w' => 16, 'c' => '#b01722', 'r' => 1])->field($x + 17.5, 35.6, '', dt('Gültig bis'), $c['until'], ['s' => 2.4, 'w' => 16])->field($x + 17.5, 40.6, '', dt('Ausgestellt'), $c['issued'], ['s' => 2.1, 'w' => 16]);
    $k->holder($x, 44, 30, $c['name'], 3.9)->text($x, 50, dt('Unterschrift Inhaber/in'), 1.1, ['c' => '#3c5877']);
    $k->chip(68.4, 17.2, .98)->photo(73, 35.6, 9.6, 12, $c['photo'], $c['initials'], 'ghost')->holo(67.6, 41.6, 6.6);
    $k->rect(0, 50.9, 85.6, 3.1, $dark)->text(42.8, 53, mb_strtoupper($func ?: $c['title']), 1.7, ['a' => 'middle', 'c' => '#f3dc8a', 'b' => 1, 'ls' => .7, 'w' => 76])->sheet();
    // Rückseite
    $b = identity_ground($c, 'dienst', 85.6, 54, true);
    $b->rect(0, 3.6, 85.6, 9.4, $b->gradient('mg', [[0, '#0d0d0f', 1], [.45, '#2c2c31', 1], [.55, '#1a1a1d', 1], [1, '#0a0a0b', 1]], 0, 1));
    $access = implode(', ', array_map(fn($a) => dt(opt_label($c['type'], 'access', $a)), (array) ($c['d']['access'] ?? [])));
    $b->field(3.6, 15.4, '', dt('Zugang'), $access ?: '—', ['s' => 2, 'w' => 50])->field(58, 15.4, '', dt('Blutgruppe'), $s('blood_type') ?: '—', ['s' => 2.4, 'w' => 22, 'c' => '#b01722']);
    $b->field(3.6, 20, '', dt('Im Notfall benachrichtigen'), $s('emergency') ?: '—', ['s' => 2, 'w' => 50]);
    $b->para(3.6, 26, dt('Eigentum der {org}. Nur gültig in Verbindung mit einem amtlichen Lichtbildausweis, nicht übertragbar. Verlust bitte sofort melden. Missbrauch wird strafrechtlich verfolgt.', ['org' => $c['org']]), 1.4, 60, ['c' => '#333'], 4);
    $y = $b->y;
    $b->text(3.6, $y + 1, dt('Falls gefunden, bitte zurücksenden an'), 1.2, ['c' => '#3c5877'])->text(3.6, $y + 3, $c['orgline'], 1.6, ['b' => 1, 'w' => 60]);
    $b->rect(3.1, 38, 40, 8.2, '#fff', .3)->barcode(3.6, 38.4, 39, 6, $badge !== '' ? $badge : (string) ($c['doc']['number'] ?? 'ID'))->text(23, 47.9, $badge ?: $c['number'], 1.6, ['a' => 'middle', 'f' => 'mono', 'b' => 1]);
    $b->issuer($c['u'], 46, 36.6, 18, 6.4)->raw('<path d="M46 43.4H65" stroke="#333" stroke-width=".12"/>')->text(46, 45, dt('Ausstellende Stelle'), 1.1, ['c' => '#3c5877'])->text(46, 46.8, user_display($c['u']) . (doc_admin_issued($c['doc']) ? ' · ' . admin_stamp_setting('admin_org_name') : ''), 1.4, ['w' => 20]);
    $b->qr($c['doc'], 68, 25, 14)->stamp($c['doc'], 75, 46.6, 5.8)->text(3.6, 51.6, $c['number'] . ' · ' . $c['code'], 1.5, ['f' => 'mono', 'c' => '#444']);
    return [$k, $b];
}

function identity_bar(array $c): array
{
    $s = $c['s'];
    $pal = identity_palette($c);
    $k = identity_plain($c, '#fdfaf4', '#e3d3c2', .34);
    $gold = $k->gradient('go', [[0, '#b98b2e', 1], [.5, '#ecd58c', 1], [1, '#9c7221', 1]]);
        $k->rect(0, 0, 3.2, 54, $pal[1])->rect(3.2, 0, .5, 54, $gold);
    $k->text(7, 7.2, mb_strtoupper(dt('Staat San Andreas')), 2.2, ['f' => 'title', 'c' => $pal[1], 'ls' => .25])->text(7, 12.1, mb_strtoupper($c['title']), 4.3, ['f' => 'title', 'c' => $pal[0], 'w' => 62, 'r' => 1])->rect(7, 13.4, 75, .3, $gold);
    $k->raw("<g transform=\"translate(77 7.6)\" fill=\"$gold\"><path d=\"M-.4 -4.6H.4V3.8H2.4V4.8H-2.4V3.8H-.4ZM-5 -3.4H5V-2.7H-5Z\"/><path d=\"M-6.6 1L-4.6 -2.8L-2.6 1A2 1.5 0 0 1 -6.6 1ZM2.6 1L4.6 -2.8L6.6 1A2 1.5 0 0 1 2.6 1Z\"/></g>");
    $k->photo(7, 16.4, 23, 29.6, $c['photo'], $c['initials']);
    $k->text(33, 19.6, mb_strtoupper($c['last']), 3.6, ['b' => 1, 'w' => 48])->text(33, 23.4, $c['first'], 3, ['w' => 48])->text(33, 26.8, $s('funktion') !== '' ? dt($s('funktion')) : '', 2.1, ['c' => $pal[0], 'b' => 1, 'w' => 48]);
    $k->field(33, 29.4, '', dt('Zulassungs-Nr.'), $c['no'], ['s' => 2.8, 'w' => 22, 'c' => '#8a1c2b'])->field(57, 29.4, '', dt('Zugelassen seit'), fmt_date($s('zugelassen')), ['s' => 2.2, 'w' => 22])->field(33, 34.6, '', dt('Kanzlei'), $s('kanzlei'), ['w' => 48])->field(33, 39.4, '', dt('Gültig bis'), $c['until'], ['w' => 22, 's' => 2.4]);
    $k->holder(33, 43.4, 28, $c['name'])->text(33, 50.8, dt('Unterschrift Inhaber/in'), 1.1, ['c' => $pal[1]])->holo(75, 43.6, 7)->micro(3.8, 53.1, 81, 'STATEBAROFSANANDREAS', $pal[1])->sheet();
    $b = identity_plain($c, '#ffffff', '#efe4d8', .22, true);
    $b->seal(26, 27, 17, $pal[0], .10)->rect(0, 0, 85.6, 3, $pal[1])->rect(0, 3, 85.6, .4, '#c79a36');
    $b->text(4, 10, dt('Zutritt zu Gerichten und Haftanstalten'), 2.4, ['b' => 1, 'c' => $pal[0], 'w' => 58]);
    $b->para(4, 14, dt('Die Inhaberin / der Inhaber ist beim Gericht des Staats San Andreas als Rechtsbeistand zugelassen und berechtigt, Mandanten in Gewahrsam und Haft aufzusuchen. Der Ausweis ist beim Betreten vorzuzeigen und bei Verlust der Zulassung zurückzugeben.'), 1.6, 58, ['c' => '#333'], 7);
    $b->issuer($c['u'], 4, 32, 24, 7)->raw('<path d="M4 39.4H34" stroke="#333" stroke-width=".12"/>')->text(4, 41.2, dt('Ausstellende Stelle') . ' · ' . user_display($c['u']), 1.3, ['w' => 56]);
    $b->rect(3.6, 43.4, 58, 7, '#fff', .3)->barcode(4.2, 43.9, 56, 4.4, $c['no'])->text(4.2, 50, $c['number'], 1.4, ['f' => 'mono'])->qr($c['doc'], 67, 8, 14.6)->text(74.3, 25.4, $c['code'], 1.6, ['a' => 'middle', 'f' => 'mono', 'b' => 1])->stamp($c['doc'], 74.3, 38, 8.6);
    return [$k, $b];
}

// ===================================================================== Umhängeausweise (hochkant)

function identity_lanyard(array $c): array
{
    $s = $c['s'];
    $press = $c['key'] === 'gov_presse';
    [$main, $dark, $word] = $press ? ['#c8102e', '#5f0715', dt('Presse')] : ['#0f7a5a', '#073b2c', dt('Besucher')];
    $slot = fn(IdCard $x) => $x->rect(20, 2.6, 14, 3, '#5a6470', 1.5)->rect(20.25, 2.85, 13.5, 2.5, '#20262d', 1.25);
    $k = identity_plain($c, '#ffffff', '#dfe6ed', .26, false, 54, 85.6);
        $k->rect(0, 0, 54, 26, $k->gradient('hd', [[0, $dark, 1], [.6, $main, 1], [1, $dark, 1]], 1, 1));
    $k->raw('<g fill="#fff" opacity=".07">' . implode('', array_map(fn($i) => '<path d="M' . (-20 + $i * 7) . ' 26L' . (-6 + $i * 7) . ' 0h3L' . (-17 + $i * 7) . ' 26Z"/>', range(0, 11))) . '</g>');
    $slot($k);
    $k->text(27, 18, mb_strtoupper($word), 10, ['a' => 'middle', 'b' => 1, 'c' => '#fff', 'w' => 48, 'r' => 1])->text(27, 22.6, mb_strtoupper($press ? dt('Staat San Andreas') : $c['org']), 1.9, ['a' => 'middle', 'c' => '#fff', 'ls' => .3, 'w' => 47]);
    $k->rect(13.6, 28.2, 26.8, 33.8, '#fff', .8, 'stroke="' . $main . '" stroke-width=".5"')->photo(14.2, 28.8, 25.6, 32.6, $c['photo'], $c['initials']);
    $k->text(27, 66.6, $c['name'], 4, ['a' => 'middle', 'b' => 1, 'w' => 49]);
    $sub = $press ? $s('medium') : $s('firma');
    $k->text(27, 70.4, $sub, 2.7, ['a' => 'middle', 'c' => $main, 'b' => 1, 'w' => 48]);
    $k->text(27, 73.4, $press ? $s('funktion') : dt('Zutritt zu') . ': ' . $s('bereich'), 2, ['a' => 'middle', 'w' => 48]);
    $k->rect(0, 75.4, 54, 10.2, $dark)->field(3.4, 78, '', dt('Nr.'), $c['no'], ['s' => 2.5, 'c' => '#fff', 'lc' => '#e7c9ce', 'w' => 20])->field(31, 78, '', dt('Gültig bis'), $c['until'], ['s' => 2.5, 'c' => '#ffe08a', 'lc' => '#e7c9ce', 'w' => 20]);
    if (!$press && $s('begleitung') !== '') {
        $k->text(27, 84.6, mb_strtoupper(dt($s('begleitung'))), 1.7, ['a' => 'middle', 'c' => '#fff', 'b' => 1, 'ls' => .3]);
    }
    $k->holo(43, 56.6, 7)->sheet(.2);
    $b = identity_plain($c, '#ffffff', '#eef1f5', .2, true, 54, 85.6);
    $b->rect(0, 0, 54, 8, $dark);
    $slot($b);
    $b->logo(18, 11, 18)->text(27, 33, $c['org'], 2.3, ['a' => 'middle', 'b' => 1, 'w' => 47]);
    $b->para(5, 38, dt($press ? 'Die Inhaberin / der Inhaber ist als Pressevertreter/in anerkannt. Behörden werden gebeten, die Arbeit im Rahmen der Einsatzlage zu unterstützen. Absperrungen dürfen nur mit Zustimmung der Einsatzleitung betreten werden.'
        : 'Der Ausweis ist im Gebäude sichtbar zu tragen und beim Verlassen am Empfang abzugeben. Den Anweisungen des Personals ist Folge zu leisten.'), 1.8, 44, ['c' => '#333'], 8);
    if (!$press) {
        $b->field(5, 52, '', dt('Ansprechpartner/in'), $s('ansprechpartner'), ['w' => 44]);
    }
    $b->qr($c['doc'], 18.5, 57.4, 17)->text(27, 77.4, $c['code'], 2, ['a' => 'middle', 'f' => 'mono', 'b' => 1])->text(27, 80.4, $c['number'], 1.5, ['a' => 'middle', 'f' => 'mono', 'c' => '#555'])->text(27, 83, dt('Ausstellende Stelle') . ' · ' . user_display($c['u']), 1.4, ['a' => 'middle', 'w' => 48, 'c' => '#555']);
    return [$k, $b];
}

// ===================================================================== Gesundheit

function identity_insurance(array $c): array
{
    $s = $c['s'];
    $kasse = $s('kasse') ?: (string) ($c['p']['insurance'] ?? '') ?: 'San Andreas Health';
    $nr = $s('versnr') ?: (string) ($c['p']['insurance_number'] ?? '') ?: $c['no'];
    [$a, $b2, $hi] = ['Basis' => ['#2b7f9e', '#125066', '#8fd3e6'], 'Premium' => ['#2a2d3a', '#0c0e16', '#d9b65c']][$s('tarif')] ?? ['#0f7f6e', '#064a43', '#8be0c4'];
    $k = identity_plain($c, $a, $b2, .34, false, 85.6, 54, 'light');
    $k->raw("<g fill=\"$hi\" opacity=\".16\"><path d=\"M0 40Q22 20 46 34T85.6 18V54H0Z\"/><path d=\"M0 48Q28 30 52 42T85.6 30V54H0Z\"/></g>");
    $k->raw('<path d="M5 5.6h3v3h3v3h-3v3h-3v-3h-3v-3h3z" fill="#fff"/>')->text(13, 9.4, $kasse, 4, ['b' => 1, 'c' => '#fff', 'w' => 44])->text(13, 13, $c['title'], 1.9, ['c' => '#fff', 'o' => .85, 'w' => 44]);
    $k->photo(65, 5, 16.6, 21, $c['photo'], $c['initials'])->chip(5.4, 18.4, 1);
    $k->text(80.8, 31, mb_strtoupper($s('tarif') !== '' ? dt($s('tarif')) : ''), 2.4, ['a' => 'end', 'b' => 1, 'c' => $hi, 'ls' => .3]);
    $k->text(5.4, 35.6, mb_strtoupper($c['name']), 3.3, ['f' => 'mono', 'b' => 1, 'c' => '#eef3f4', 'w' => 74, 'r' => 1]);
    $k->field(5.4, 39.6, '', dt('Versichertennummer'), $nr, ['s' => 2.7, 'c' => '#eef3f4', 'lc' => '#d8eee9', 'f' => 'mono', 'w' => 34, 'r' => 1])->field(43, 39.6, '', dt('Geburtsdatum'), $c['dob'], ['s' => 2.4, 'c' => '#fff', 'lc' => '#d8eee9', 'w' => 18])->field(63, 39.6, '', dt('Gültig bis'), $c['until'], ['s' => 2.4, 'c' => '#fff', 'lc' => '#d8eee9', 'w' => 18]);
    $k->holo(57.6, 22.4, 5)->sheet(.2);
    $b = identity_plain($c, '#fafcfd', '#dbe6e8', .24, true);
    $b->rect(0, 4, 85.6, 9, '#17191c');
    $b->rect(4, 16, 56, 6.4, '#fff', .3)->raw('<path d="M4 17.4H60M4 18.8H60M4 20.2H60M4 21.6H60" stroke="#c4d2d6" stroke-width=".25"/>')->holder(6, 16.4, 40, $c['name'], 4.2)->text(4, 24.4, dt('Unterschrift Inhaber/in'), 1.2, ['c' => '#555']);
    $b->para(4, 28.4, dt('Bei jedem Arzt- und Klinikbesuch vorlegen. Notfälle werden unabhängig vom Versicherungsschutz behandelt. Verlust bitte der Versicherung melden.'), 1.6, 58, ['c' => '#333'], 4);
    $b->field(4, 36.4, '', dt('Notruf'), '911', ['s' => 4, 'c' => '#b01722'])->field(18, 36.4, '', dt('Ausgestellt'), $c['issued'], ['w' => 18])->field(38, 36.4, '', dt('Bürger-ID'), $c['cid'], ['w' => 24, 's' => 1.8, 'f' => 'mono']);
    $b->barcode(4, 43.6, 44, 5, preg_replace('/[^A-Z0-9 .-]/', '', strtoupper($nr)) ?: $c['no'])->text(4, 50.6, $c['number'], 1.4, ['f' => 'mono'])->qr($c['doc'], 67, 26, 14)->text(74, 42.6, $c['code'], 1.6, ['a' => 'middle', 'f' => 'mono', 'b' => 1])->text(74, 50.4, $c['org'], 1.3, ['a' => 'middle', 'w' => 20]);
    return [$k, $b];
}

function identity_emergency(array $c): array
{
    $s = $c['s'];
    $none = dt('keine bekannt');
    $k = identity_plain($c, '#ffffff', '#f3dcdc', .24);
    $k->rect(0, 0, 85.6, 11.4, $k->gradient('hd', [[0, '#c4121f', 1], [1, '#8a0a14', 1]], 1, 0));
    $arm = '<rect x="-1.05" y="-4.4" width="2.1" height="8.8" rx=".3"/>';
    $k->raw("<g transform=\"translate(7.6 5.7)\" fill=\"#fff\">$arm<g transform=\"rotate(60)\">$arm</g><g transform=\"rotate(-60)\">$arm</g></g><path d=\"M7.6 2.4V9.2M6.7 4Q8.6 4.8 7.6 5.6T7.6 7.4T7.6 8.8\" stroke=\"#c4121f\" stroke-width=\".35\" fill=\"none\"/>");
    $k->text(15, 6, mb_strtoupper($c['title']), 4, ['b' => 1, 'c' => '#fff', 'w' => 48])->text(15, 9.2, $c['org'], 1.7, ['c' => '#fff', 'w' => 50]);
    $bt = $s('blutgruppe') ?: (string) ($c['p']['blood_type'] ?? '');
    $k->rect(68, 13.6, 14.4, 12.6, '#c4121f', 1.2)->text(75.2, 16.2, dt('Blutgruppe'), 1.3, ['a' => 'middle', 'c' => '#fff'])->text(75.2, 23.6, $bt ?: '?', 6.2, ['a' => 'middle', 'b' => 1, 'c' => '#fff', 'w' => 12.6]);
    $k->photo(3.6, 14, 19, 24.4, $c['photo'], $c['initials']);
    $k->text(25.6, 17, $c['name'], 3.4, ['b' => 1, 'w' => 40])->field(25.6, 19.4, '', dt('Geburtsdatum'), $c['dob'], ['w' => 18])->field(46, 19.4, '', dt('Geschlecht'), $c['sex'], ['w' => 12]);
    $k->field(25.6, 24.6, '', dt('Im Notfall benachrichtigen'), $s('kontakt') ?: '—', ['w' => 40]);
    $k->rect(25.6, 29.6, 56.8, 9, '#fff', .6, 'stroke="#c4121f" stroke-width=".35"')->text(26.8, 31.8, mb_strtoupper(dt('Allergien')), 1.5, ['b' => 1, 'c' => '#c4121f'])->para(26.8, 34.6, $s('allergien') ?: (string) ($c['p']['allergies'] ?? '') ?: $none, 2.2, 54, ['b' => 1], 2);
    $k->text(3.6, 42, dt('Erkrankungen'), 1.3, ['c' => '#8a0a14'])->para(3.6, 44.4, $s('erkrankungen') ?: $none, 1.8, 38, ['b' => 1], 3);
    $k->text(44, 42, dt('Dauermedikation'), 1.3, ['c' => '#8a0a14'])->para(44, 44.4, $s('medikamente') ?: $none, 1.8, 38, ['b' => 1], 3)->micro(0, 53.1, 85.6, 'NOTFALLAUSWEIS911', '#8a0a14')->sheet(.2);
    $b = identity_plain($c, '#ffffff', '#f8ecec', .18, true);
    $b->rect(0, 0, 85.6, 3, '#c4121f')->rect(0, 51, 85.6, 3, '#c4121f');
    $b->text(4, 9.4, mb_strtoupper(dt('Hinweis für Rettungskräfte')), 2.4, ['b' => 1, 'c' => '#c4121f', 'w' => 58])->para(4, 13.4, dt('Diese Person hat dem Mitführen ihrer medizinischen Angaben zugestimmt. Bitte im Notfall beachten und an die Klinik weitergeben. Notruf 911.'), 1.8, 58, [], 5);
    $b->issuer($c['u'], 4, 25, 24, 7)->raw('<path d="M4 32.4H34" stroke="#333" stroke-width=".12"/>')->text(4, 34.4, dt('Ärztlich bestätigt') . ' · ' . user_display($c['u']), 1.4, ['w' => 58])->field(4, 38, '', dt('Ausgestellt'), $c['issued'], ['w' => 20])->field(26, 38, '', dt('Gültig bis'), $c['until'], ['w' => 20])->text(4, 47.6, $c['number'], 1.5, ['f' => 'mono']);
    $b->qr($c['doc'], 66, 8, 15.4)->text(73.7, 26.2, $c['code'], 1.7, ['a' => 'middle', 'f' => 'mono', 'b' => 1])->logo(67.7, 31, 12);
    return [$k, $b];
}

function identity_donor(array $c): array
{
    $s = $c['s'];
    $k = identity_plain($c, '#fff9f1', '#f9d2ab', .3);
    $k->rect(0, 0, 85.6, 11.6, $k->gradient('hd', [[0, '#e2641c', 1], [1, '#b8430c', 1]], 1, 0))->text(5, 7.6, mb_strtoupper($c['title']), 4.4, ['b' => 1, 'c' => '#fff', 'w' => 62])->raw('<path d="M77 9.6C69.6 5 73.6 .8 77 3.9C80.4 .8 84.4 5 77 9.6Z" fill="#fff"/>');
    $k->text(5, 14.6, mb_strtoupper(dt('Staat San Andreas')), 1.5, ['c' => '#8a3408', 'ls' => .3]);
    $k->field(5, 18, '', dt('Name, Vorname'), trim($c['last'] . ', ' . $c['first'], ', '), ['s' => 3.2, 'w' => 60])->field(5, 24.4, '', dt('Geburtsdatum'), $c['dob'], ['s' => 2.5, 'w' => 24])->field(32, 24.4, '', dt('Ausgestellt'), $c['issued'], ['s' => 2.5, 'w' => 24])->field(5, 30.2, '', dt('Anschrift'), str_replace("\n", ', ', $c['address']), ['s' => 2.3, 'w' => 60]);
    $k->holder(5, 37.6, 34, $c['name'], 5.4)->raw('<path d="M5 45.4H44" stroke="#8a3408" stroke-width=".15"/>')->text(5, 47.4, dt('Unterschrift Inhaber/in'), 1.3, ['c' => '#8a3408'])->text(5, 51.4, $c['no'], 1.9, ['f' => 'mono', 'b' => 1])->holo(71.6, 40, 7)->micro(0, 53.1, 85.6, 'ORGANSPENDERETTETLEBEN', '#8a3408')->sheet(.2);
    $b = identity_plain($c, '#fffdfa', '#fdeedd', .2, true);
    $b->text(4, 6.4, dt('Für den Fall, dass nach meinem Tod eine Spende in Frage kommt, erkläre ich:'), 1.75, ['b' => 1, 'c' => '#8a3408', 'w' => 60]);
    $sel = $s('entscheidung');
    $y = 11;
    foreach ($c['type']['fields'] as $f) {
        foreach (($f['name'] ?? '') === 'entscheidung' ? $f['options'] : [] as $val => $lab) {
            $b->rect(4, $y - 2.1, 2.5, 2.5, '#fff', .2, 'stroke="#8a3408" stroke-width=".2"');
            if ((string) $val === $sel) {
                $b->raw('<path d="M4.3 ' . ($y - 1.8) . 'l1.9 1.9m0 -1.9l-1.9 1.9" stroke="#14204a" stroke-width=".45"/>');
            }
            $b->text(7.8, $y, dt((string) $lab), 1.85, ['w' => 55, 'b' => (string) $val === $sel]);
            $y += 4.6;
        }
    }
    $b->field(4, 29.4, '', dt('Ausnahmen / Person, die entscheidet'), $s('ausnahmen') ?: '—', ['w' => 56]);
    $b->issuer($c['u'], 4, 34, 24, 6.4)->raw('<path d="M4 41H34" stroke="#333" stroke-width=".12"/>')->text(4, 42.8, dt('Ausstellende Stelle') . ' · ' . user_display($c['u']), 1.3, ['w' => 58])->text(4, 50, $c['number'], 1.5, ['f' => 'mono'])->text(4, 47, $c['orgline'], 1.4, ['w' => 58, 'c' => '#555']);
    $b->qr($c['doc'], 67, 6, 14.6)->text(74.3, 23.6, $c['code'], 1.6, ['a' => 'middle', 'f' => 'mono', 'b' => 1])->stamp($c['doc'], 74.3, 37, 8.6);
    return [$k, $b];
}

// ===================================================================== Dienstmarke im Lederetui

function identity_wallet(array $c): array
{
    $s = $c['s'];
    $silver = $s('metall') === 'Silber';
    $kind = faction_kind();
    $rank = $s('function') ?: (string) ($c['emp']['rank_name'] ?? '');
    $badge = (string) ($c['emp']['badge_number'] ?? '');
    // ------------------------------------------------ vorne: die Marke
    $k = new IdCard(85.6, 54, $c['seed']);
    $k->surface = 'leather';
    $k->image('leather');
    $hi = $silver ? '#eef1f4' : '#f8dd93';
    $blue = ['police' => '#12336e', 'fire' => '#8f1118', 'rescue' => '#a04208', 'justice' => '#4d1220', 'medical' => '#0b4f9c', 'government' => '#1f4a3e', 'law' => '#183a33'][$kind] ?? '#12336e';
    // Form je Behörde: siebenzackiger Stern (Polizei, Justiz), Florianskreuz (Feuerwehr), Schild (übrige); Emaille liegt unter dem Metallbild
    $shape = ['police' => 'star', 'justice' => 'star', 'fire' => 'cross'][$kind] ?? 'shield';
    $band = fn(float $y, float $w) => '<path d="M' . (42.8 - $w + .4) . ' ' . ($y + .4) . ' q' . ($w - .4) . ' -2.5 ' . (2 * $w - .8) . ' 0 v3.8 q-' . ($w - .4) . ' -2.5 -' . (2 * $w - .8) . " 0z\" fill=\"$blue\"/>";
    $k->raw("<circle cx=\"42.8\" cy=\"27\" r=\"11.9\" fill=\"$blue\"/>" . $band(8.8, 15) . $band(41.4, 11))->image("badge_{$shape}_" . ($silver ? 'silver' : 'gold'), 16.8, 1, 52, 52);
    $k->ring(42.8, 27, 9, mb_strtoupper(mb_strimwidth($c['org'], 0, 34)) . ' ★ ', 2.05, $hi);
    $k->arc(42.8, 8.8, 15, mb_strtoupper($rank), 2.5, $hi)->arc(42.8, 41.4, 11, $badge ?: '—', 3, $hi);
    // ------------------------------------------------ hinten: Ausweis hinter Klarsichtfolie
    $b = new IdCard(85.6, 54, $c['seed'] . 'b');
    $b->surface = 'leather';
    $b->image('leather')->rect(4.9, 4.9, 75.8, 44.2, '#000', 1.4, 'opacity=".55"')->rect(5.4, 5.4, 74.8, 43.2, $b->gradient('pp', [[0, '#fdfbf4', 1], [1, '#e6e0cd', 1]]), 1);
    $b->image('lines_dark', 5.4, 5.4, 74.8, 43.2, 'opacity:.3');
    $b->rect(5.4, 5.4, 74.8, 7.6, $blue, 1)->text(42.8, 10.3, mb_strtoupper($c['org']), 3.1, ['f' => 'title', 'a' => 'middle', 'c' => '#f4ead0', 'w' => 70]);
    $b->photo(8, 15.4, 17, 21.6, $c['photo'], $c['initials']);
    $b->text(28, 18, dt('Hiermit wird bestätigt, dass'), 1.5, ['c' => '#444'])->text(28, 21.8, $c['name'], 3.4, ['b' => 1, 'w' => 49, 'f' => 'serif'])->text(28, 24.6, dt('im Dienst dieser Behörde steht als'), 1.5, ['c' => '#444'])->text(28, 28, $rank, 2.8, ['b' => 1, 'c' => $blue, 'w' => 34]);
    $b->field(28, 31, '', dt('Dienst-Nr.'), $badge ?: '—', ['s' => 2.6, 'c' => '#b01722', 'w' => 15])->field(45, 31, '', dt('Gültig bis'), $c['until'], ['s' => 2.2, 'w' => 17]);
    $b->issuer($c['u'], 28, 35.6, 20, 6)->raw('<path d="M28 42H52" stroke="#333" stroke-width=".12"/>')->text(28, 43.6, dt('Ausstellende Stelle') . ' · ' . user_display($c['u']), 1.2, ['w' => 32])->holder(8, 38.4, 17, $c['name'], 3.4)->text(8, 43.6, dt('Unterschrift Inhaber/in'), 1.05, ['c' => '#444']);
    $b->qr($c['doc'], 65.6, 32.4, 11.4)->text(71.3, 46, $c['code'], 1.4, ['a' => 'middle', 'f' => 'mono', 'b' => 1])->text(8, 46.8, $c['number'], 1.3, ['f' => 'mono', 'c' => '#444'])->stamp($c['doc'], 71, 22.6, 6.6);
    // Klarsichtfolie: Glanz, Fensterkante mit Schatten
    $g = $b->gradient('pl', [[0, '#ffffff', .34], [.22, '#ffffff', .08], [.36, '#ffffff', .26], [.44, '#ffffff', .02], [.8, '#ffffff', .05], [1, '#ffffff', .16]]);
    $b->rect(5.4, 5.4, 74.8, 43.2, $g, 1)->raw('<rect x="5.4" y="5.4" width="74.8" height="43.2" rx="1" fill="none" stroke="#000" stroke-opacity=".45" stroke-width=".5"/><path d="M5.9 48.2V6.4Q5.9 5.9 6.4 5.9H79.6" fill="none" stroke="#000" stroke-opacity=".28" stroke-width=".7"/><path d="M6.2 48.3H79.2Q79.9 48.3 79.9 47.6V6.6" fill="none" stroke="#fff" stroke-opacity=".5" stroke-width=".2"/>');
    return [$k, $b];
}
