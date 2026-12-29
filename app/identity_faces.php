<?php
declare(strict_types=1);
defined('SAMS_ROOT') || exit;

/**
 * Kartenseiten der Ausweise (Typen in app/identity.php, Zeichenwerkzeuge in app/idcard.php). Maße in Millimetern.
 * US-Gestaltung: Aufbau US-amerikanischer Karten (nummerierte Felder, Landschaft, rotes Ablaufdatum, 2D-Barcode hinten);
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

/** Farben je Karte: [Hauptfarbe, dunkel, Verlauf hell, mittel, kräftig, Linie 1, Linie 2]. */
function identity_palette(array $c): array
{
    if ($c['key'] === 'gov_lizenz') {
        [, $a, $b] = LICENSE_CARDS[$c['s']('art')] ?? ['anchor', '#1f6f9c', '#0c3c5c'];
        return [$a, $b, '#fbfaf3', '#e9f0ee', '#d5e3e2', $a, '#b98b2e'];
    }
    return [
        'gov_ausweis'       => ['#1b6a5a', '#0c3d38', '#f6faf4', '#dcefe6', '#bfe0dc', '#2b8a78', '#c07a3a'],
        'gov_fuehrerschein' => $c['us'] ? ['#1d4f91', '#0d2b57', '#fdf6e3', '#dfeaf6', '#b9d4ee', '#2f6db5', '#d08a2c'] : ['#a03a5e', '#5c1a34', '#fdf1f3', '#f6dbe4', '#eccbdc', '#c0587c', '#5a7ab8'],
        'gov_aufenthalt'    => ['#2f7a3d', '#174521', '#f7f9ea', '#dcebcf', '#c5dcb8', '#4a9a55', '#c9a13a'],
        'gov_behinderung'   => ['#1f5fa8', '#0e3565', '#f3f8fd', '#dbe8f6', '#c0d6ee', '#3b7cc4', '#5aa39a'],
        'pd_waffenkarte'    => ['#7a5c14', '#3e2e06', '#fbf7e8', '#efe4c4', '#dfcd98', '#a5802a', '#7c3b2a'],
        'doj_anwaltsausweis' => ['#6b1e2e', '#3a0d17', '#fbf8f2', '#efe6da', '#e0d0bf', '#96414f', '#b08a3e'],
    ][$c['key']] ?? ['#1d3f6e', '#0c2342', '#f6f8fb', '#e0e8f2', '#c9d7e8', '#3f6aa3', '#b08a3e'];
}

/** Kartengrund mit allen Sicherheitsmustern. */
function identity_ground(array $c, array $pal, float $w = 85.6, float $h = 54.0, bool $scene = false, float $o = .42): IdCard
{
    $k = new IdCard($w, $h, $c['seed']);
    $k->rect(0, 0, $w, $h, $k->gradient('bg', [[0, $pal[2], 1], [.45, $pal[3], 1], [1, $pal[4], 1]]));
    if ($scene) {
        $k->scene('#f0b04a', $pal[0], $pal[1], .26);
    }
    $k->waves($pal[5], $pal[6], $o);
    return $k;
}

// ===================================================================== Staatliche Karten

/** US-Aufbau: Personalausweis, Führerschein, Aufenthaltstitel, Lizenzkarte, Schwerbehindertenausweis, Waffenschein-Karte. */
function identity_state_us(array $c): array
{
    $s = $c['s'];
    $pal = identity_palette($c);
    $red = '#b01722';
    $k = identity_ground($c, $pal, 85.6, 54, true, .3);
    $k->rosette(66, 27, 15, $pal[0], .3, 36);
    // Kopf
    $k->text(3.2, 7, 'SAN ANDREAS', 5.6, ['f' => 'serif', 'b' => 1, 'c' => '#fff', 'o' => .9, 'x' => 'stroke="#fff" stroke-width=".7"'])
        ->text(3.2, 7, 'SAN ANDREAS', 5.6, ['f' => 'serif', 'b' => 1, 'c' => $pal[1]]);
    $title = $c['key'] === 'gov_lizenz' && $s('art') !== '' ? dt($s('art')) : $c['title'];
    $k->text(82.4, 5.3, mb_strtoupper($title), 3.1, ['a' => 'end', 'b' => 1, 'c' => $red, 'w' => 36])
        ->text(82.4, 7.6, mb_strtoupper(dt('Staat San Andreas')), 1.25, ['a' => 'end', 'c' => $pal[1], 'ls' => .22]);
    $k->rect(0, 8.7, 85.6, .55, $k->gradient('hl', [[0, $pal[1], 1], [.6, $pal[0], 1], [1, '#c9952b', 1]], 1, 0))->micro(0, 9.95, 85.6, 'SANANDREASSTATEIDENTIFICATION', $pal[1]);
    // Lichtbild und Inhaberunterschrift
    $k->rect(2.7, 10.9, 24.6, 31, '#fff', .5, 'opacity=".75"')->photo(3, 11.2, 24, 30.4, $c['photo'], $c['initials']);
    $k->holder(3, 45, 27, $c['name']);
    $k->text(3.2, 51.8, dt('Unterschrift Inhaber/in'), 1.05, ['c' => '#3c5877']);
    // Datenblock
    $x = 29.6;
    $k->text($x, 13.4, '4d', 1.2, ['c' => '#3c5877'])->text($x + 2, 14.2, dt('Nr.'), 1.7, ['c' => $pal[1], 'b' => 1])->text($x + 6, 14.4, $c['no'], 3.5, ['b' => 1, 'c' => $red, 'w' => 26]);
    $k->field($x, 16.8, '4b', dt('Gültig bis'), $c['until'], ['s' => 2.7, 'c' => $red, 'w' => 20])->field($x + 22, 16.8, '3', dt('Geburtsdatum'), $c['dob'], ['s' => 2.7, 'c' => $red, 'w' => 20]);
    $k->text($x, 23.2, '1', 1.2, ['c' => '#3c5877'])->text($x + 1.7, 24, mb_strtoupper($c['last']), 2.9, ['b' => 1, 'w' => 36]);
    $k->text($x, 26.2, '2', 1.2, ['c' => '#3c5877'])->text($x + 1.7, 27, mb_strtoupper($c['first']), 2.9, ['b' => 1, 'w' => 36]);
    $k->text($x, 29, '8', 1.2, ['c' => '#3c5877'])->para($x + 1.7, 29.5, mb_strtoupper($c['address']), 1.95, 37, [], 2);
    // Merkmale der Karte
    $y = 35;
    $mid = match ($c['key']) {
        'gov_fuehrerschein' => [['9', 'Klasse', implode(' ', array_column($c['classes'], 2))], ['12', 'Auflagen', $s('auflagen') ?: dt('keine')]],
        'gov_aufenthalt' => [['', 'Art des Titels', $s('art') !== '' ? dt($s('art')) : ''], ['', 'Staatsangehörigkeit', $s('nationalitaet')]],
        'gov_behinderung' => [['', 'Grad der Behinderung', $s('grad') !== '' ? $s('grad') . ' %' : ''], ['', 'Bürger-ID', $c['cid']]],
        'gov_lizenz' => [['', 'Klassen / Umfang', $s('umfang') ?: dt('ohne Einschränkung')], ['', 'Auflagen', $s('auflagen') ?: dt('keine')]],
        'pd_waffenkarte' => [['', 'Erlaubnis', dt('Verdecktes Führen')], ['', 'Auflagen', $s('auflagen') ?: dt('keine')]],
        default => [['', 'Staatsangehörigkeit', $s('nationalitaet') ?: 'San Andreas'], ['', 'Geburtsort', $s('geburtsort')]],
    };
    $k->field($x, $y, $mid[0][0], dt($mid[0][1]), $mid[0][2], ['s' => 2.2, 'w' => 19.5])->field($x + 21, $y, $mid[1][0], dt($mid[1][1]), $mid[1][2], ['s' => 2.2, 'w' => 18]);
    $y = 39.8;
    $col = $x;
    foreach ([['15', 'Geschl.', $c['sex'], 7.5], ['16', 'Größe', $c['height'], 9.5], ['17', 'Gewicht', $c['weight'], 10.5], ['18', 'Augen', mb_strtoupper(mb_substr($c['eyes'], 0, 5)), 11]] as [$no, $lab, $v, $w]) {
        $k->field($col, $y, $no, dt($lab), $v, ['s' => 2, 'w' => $w - 1]);
        $col += $v === '' ? 0 : $w;
    }
    $k->field($x, 44.6, '4a', dt('Ausgestellt'), $c['issued'], ['s' => 2, 'w' => 18])->field($x + 15, 44.6, '19', dt('Haare'), mb_strtoupper(mb_substr($c['hair'], 0, 7)), ['s' => 2, 'w' => 11])
        ->field($x + 15 + ($c['hair'] !== '' ? 12 : 0), 44.6, '5', dt('Kartennr.'), $c['number'], ['s' => 1.6, 'w' => 16, 'b' => false]);
    if (!empty($c['d']['organspender'])) {
        $k->raw('<g transform="translate(78.6 13.6)"><circle r="2.5" fill="#d3202c"/><path d="M0 1.5C-2.6 -.2 -1.3 -1.7 0 -.6C1.3 -1.7 2.6 -.2 0 1.5Z" fill="#fff"/></g>')->text(78.6, 17.6, mb_strtoupper(dt('Spender')), 1.1, ['a' => 'middle', 'b' => 1, 'c' => '#d3202c']);
    }
    if ($c['key'] === 'gov_behinderung') {
        identity_icon($k, 'wheelchair', 71.5, 20.5, 6.5, $pal[0]);
    }
    if ($c['key'] === 'gov_lizenz') {
        identity_icon($k, LICENSE_CARDS[$s('art')][0] ?? 'anchor', 73.8, 16, 7, $pal[0]);
    }
    if ($c['key'] === 'pd_waffenkarte') {
        identity_icon($k, 'scope', 73.8, 16.5, 6, $pal[0]);
    }
    $k->holo(66.5, 40, 6.6, .5)->photo(71.4, 28.8, 11, 14, $c['photo'], $c['initials'], 'ghost');
    $k->text(82.4, 46.4, str_replace(['/', '.'], '', $c['dob']), 1.9, ['a' => 'end', 'b' => 1, 'c' => $pal[1], 'o' => .55, 'ls' => .15]);
    $k->micro(0, 53.3, 85.6, mb_strtoupper(IdCard::mrzText($c['last'] . $c['first'])) . $c['no'], $pal[1]);

    // ------------------------------------------------------------- Rückseite
    $b = identity_ground($c, [$pal[0], $pal[1], '#ffffff', $pal[2], $pal[3], $pal[5], $pal[6]], 85.6, 54, false, .26);
    $b->seal(20, 26, 17, $pal[0], .1);
    $b->barcode(3.2, 2.6, 34, 4.6, $c['no'])->text(3.2, 9.1, $c['no'], 1.5, ['f' => 'mono', 'b' => 1]);
    $b->text(82.4, 4.6, mb_strtoupper($title), 2, ['a' => 'end', 'b' => 1, 'c' => $pal[1], 'w' => 40])->text(82.4, 7, $c['org'], 1.4, ['a' => 'end', 'w' => 42, 'c' => '#333']);
    $y = 12.4;
    if ($c['key'] === 'gov_fuehrerschein') {
        foreach (DRIVER_CLASSES as $ck => [$lab, , $am]) {
            $has = isset($c['classes'][$ck]);
            $cx = 3.2 + (array_search($ck, array_keys(DRIVER_CLASSES), true) % 2) * 40;
            identity_icon($b, $ck, $cx + 3.4, $y - .4, 5.4, $has ? $pal[1] : '#a9b2bb');
            $b->text($cx + 7.6, $y + .3, dt('Klasse') . ' ' . $am, 1.9, ['b' => 1, 'c' => $has ? $red : '#98a1aa'])->text($cx + 7.6, $y + 2.2, dt($lab), 1.4, ['w' => 30, 'c' => $has ? '#222' : '#98a1aa']);
            $y += $ck === 'motorrad' ? 5.4 : 0;
        }
        $y += 6.2;
        $b->text(3.2, $y - .8, dt('Auflagen') . ': ' . ($s('auflagen') ?: dt('keine')), 1.5, ['w' => 60]);
    } elseif ($c['key'] === 'pd_waffenkarte') {
        $b->text(3.2, $y, dt('Eingetragene Waffe(n)'), 1.3, ['c' => '#3c5877'])->para(3.2, $y + 2.2, $s('waffen'), 1.75, 76, ['f' => 'mono', 'b' => 1], 4);
    } elseif ($c['key'] === 'gov_behinderung') {
        $opts = array_values(array_filter(array_map(fn($x) => dt(opt_label($c['type'], 'merkzeichen', $x)), (array) ($c['d']['merkzeichen'] ?? []))));
        $b->text(3.2, $y, dt('Berechtigungen'), 1.3, ['c' => '#3c5877']);
        foreach ($opts as $i => $o) {
            $b->text(3.2 + ($i % 2) * 40, $y + 2.6 + intdiv($i, 2) * 3, '■ ' . $o, 1.8, ['b' => 1, 'w' => 38, 'c' => $pal[1]]);
        }
    } else {
        $f = $c['key'] === 'gov_aufenthalt' ? [['Geburtsland', $s('geburtsort')], ['Nebenbestimmungen', $s('auflagen') ?: dt('keine')]]
            : ($c['key'] === 'gov_lizenz' ? [['Klassen / Umfang', $s('umfang') ?: dt('ohne Einschränkung')], ['Auflagen', $s('auflagen') ?: dt('keine')]] : [['Geburtsort', $s('geburtsort')], ['Staatsangehörigkeit', $s('nationalitaet') ?: 'San Andreas']]);
        $b->field(3.2, $y, '', dt($f[0][0]), $f[0][1], ['w' => 38])->field(43.2, $y, '', dt($f[1][0]), $f[1][1], ['w' => 39])->field(3.2, $y + 4.6, '', dt('Bürger-ID'), $c['cid'], ['w' => 38, 'f' => 'mono', 's' => 1.9]);
    }
    $b->rect(2.7, 24.6, 62, 13.4, '#fff', .3)->pdf417(3.7, 25.3, 60, 12, $c['no'] . $c['name'] . $c['dob']);
    $b->qr($c['doc'], 68, 25.1, 14)->text(75, 41.4, $c['code'], 1.6, ['a' => 'middle', 'f' => 'mono', 'b' => 1])->stamp($c['doc'], 53, 48.1, 4.9);
    $b->para(3.2, 40.6, dt(identity_note($c['key'])), 1.35, 60, ['c' => '#2a3440'], 3);
    $b->issuer($c['u'], 3.2, 43.8, 22, 5.6)->raw('<path d="M3.2 49.6H27" stroke="#333" stroke-width=".12"/>')->text(3.2, 51.2, dt('Ausstellende Stelle') . ' · ' . user_display($c['u']), 1.15, ['w' => 40, 'c' => '#333']);
    $b->text(82.4, 49.4, $c['org'], 1.15, ['a' => 'end', 'w' => 23, 'c' => '#333'])->text(82.4, 51.2, trim(org('org_street') . ' · ' . org('org_city'), ' ·'), 1.15, ['a' => 'end', 'w' => 23, 'c' => '#333'])->micro(0, 53.3, 85.6, 'SANANDREASSTATEIDENTIFICATION', $pal[1]);
    return [$k, $b];
}

/** Europäischer Aufbau derselben Karten. */
function identity_state_eu(array $c): array
{
    $s = $c['s'];
    $pal = identity_palette($c);
    $dl = $c['key'] === 'gov_fuehrerschein';
    $k = identity_ground($c, $pal);
    $k->rosette(58, 30, 19, $pal[0], .42, 40)->rosette(58, 30, 9, $pal[6], .4, 24)->rosette(9, 48, 9, $pal[6], .28, 24);
    // Kopf: blaues Feld mit Sternenkranz, Titel
    $stars = '';
    for ($i = 0; $i < 12; $i++) {
        $stars .= '<path d="' . IdCard::star(round(4 * sin($i * M_PI / 6), 2), round(-4 * cos($i * M_PI / 6), 2), .62, .25) . '"/>';
    }
    $k->raw('<g transform="translate(9.6 7.6)"><rect x="-6.4" y="-5.2" width="12.8" height="10.4" rx=".8" fill="#17408f"/><g fill="#f5cf45">' . $stars . '</g></g>')->text(9.6, 8.7, 'SA', 3, ['a' => 'middle', 'b' => 1, 'c' => '#fff']);
    $title = $c['key'] === 'gov_lizenz' && $s('art') !== '' ? dt($s('art')) : $c['title'];
    $k->text(18, 6.3, mb_strtoupper(dt('Staat San Andreas')), 1.9, ['c' => $pal[1], 'ls' => .3, 'b' => 1])->text(18, 10.7, mb_strtoupper($title), 4, ['c' => $pal[0], 'b' => 1, 'w' => 63]);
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
    $k->holo(66, 45.4, 5.6, .5)->photo(72, 38.6, 10, 12.6, $c['photo'], $c['initials'], 'ghost')->text(16, 49.4, $c['no'], 1.7, ['a' => 'middle', 'b' => 1, 'f' => 'mono', 'o' => .6])->micro(0, 53.4, 85.6, $c['no'] . 'SANANDREAS', $pal[1]);

    // ------------------------------------------------------------- Rückseite
    $b = identity_ground($c, [$pal[0], $pal[1], $pal[2], '#ffffff', $pal[3], $pal[5], $pal[6]], 85.6, 54, false, .34);
    $b->seal(42, 20, 14, $pal[0], .12)->rosette(74, 14, 12, $pal[6], .3, 28);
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
    $k = identity_ground($c, ['#27507f', '#122c4d', '#f9f6ea', '#e3ecf3', '#cfe0ea', '#4a7fb0', '#b7793a'], 125, 88, true, .42);
    $k->rosette(84, 38, 27, '#2c6a92', .34, 48)->rosette(84, 38, 13, '#b7793a', .4, 30)->seal(84, 38, 11, '#27507f', .14);
    $k->text(5, 7, mb_strtoupper(dt('Staat San Andreas')), 2.6, ['b' => 1, 'c' => '#122c4d', 'ls' => .5])->text(5, 11.6, mb_strtoupper(dt($s('passart') ?: 'Reisepass')), 3.8, ['b' => 1, 'c' => '#8a1c2b']);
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
    $k->holo(33, 55.5, 7.5, .5)->photo(106, 45.6, 13.6, 17, $c['photo'], $c['initials'], 'ghost');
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
    $cov = ['Dienstpass' => ['#1c3b2c', '#0c2018'], 'Diplomatenpass' => ['#3a1016', '#1d070a']][$s('passart')] ?? ['#17294d', '#0a1530'];
    $b->rect(0, 0, 125, 88, $b->gradient('bg', [[0, $cov[0], 1], [.5, $cov[1], 1], [1, $cov[0], 1]]));
    $b->def("<filter id=\"{$b->uid}n\"><feTurbulence type=\"fractalNoise\" baseFrequency=\"1.1\" numOctaves=\"3\"/><feColorMatrix values=\"0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 .55 -.12\"/></filter>")->raw("<rect width=\"125\" height=\"88\" filter=\"url(#{$b->uid}n)\" opacity=\".5\"/>");
    $gold = $b->gradient('go', [[0, '#f7e3a0', 1], [.35, '#c9982f', 1], [.55, '#f4dc92', 1], [1, '#a87c20', 1]]);
    $b->raw("<rect x=\"62.3\" width=\".4\" height=\"88\" fill=\"#000\" opacity=\".45\"/>");
    $b->text(93.7, 14, mb_strtoupper(dt('Staat San Andreas')), 3.3, ['a' => 'middle', 'b' => 1, 'c' => $gold, 'ls' => .5, 'f' => 'serif', 'w' => 52]);
    $b->seal(93.7, 41, 18, $gold, 1, mb_strtoupper(dt('Staat San Andreas')) . ' ★ LIBERTAS ET ORDO ★ ')->text(93.7, 70, mb_strtoupper(dt($s('passart') ?: 'Reisepass')), 5.4, ['a' => 'middle', 'b' => 1, 'c' => $gold, 'ls' => .6, 'f' => 'serif', 'w' => 52]);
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
    $k = identity_ground($c, [$main, $dark, '#ffffff', '#eef2f7', '#dbe4ee', $main, '#b08a3e'], 85.6, 54, $c['us'], .24);
    $k->rosette(66, 34, 14, $main, .3, 34);
    // Kopfband mit Wappen
    $k->rect(0, 0, 85.6, 13.4, $k->gradient('hd', [[0, $dark, 1], [.55, $main, 1], [1, $dark, 1]], 1, 0))->rect(0, 13.4, 85.6, .7, $k->gradient('au', [[0, '#a97a22', 1], [.5, '#f6e09a', 1], [1, '#a97a22', 1]], 1, 0));
    $k->raw("<circle cx=\"9.4\" cy=\"9.6\" r=\"7.7\" fill=\"#fff\" stroke=\"#c79a36\" stroke-width=\".5\"/>")->logo(3.6, 3.8, 11.6);
    $k->text(19.4, 5, mb_strtoupper(dt('Staat San Andreas')), 1.6, ['c' => '#f3dc8a', 'ls' => .4, 'b' => 1])->text(19.4, 9.6, mb_strtoupper($c['org']), 3.4, ['b' => 1, 'c' => '#fff', 'w' => 63]);
    $k->text(19.4, 12.2, mb_strtoupper($c['title']), 1.6, ['c' => '#fff', 'ls' => .5]);
    $k->rect(2.9, 18.3, 23.2, 29.4, '#fff', .5)->photo(3.3, 18.7, 22.4, 28.6, $c['photo'], $c['initials']);
    $x = 29;
    $k->text($x, 20.8, mb_strtoupper($c['last']), 4, ['b' => 1, 'c' => $dark, 'w' => 52])->text($x, 24.6, trim(($c['emp']['title'] ?? '') . ' ' . $c['first']), 3, ['w' => 50]);
    $k->rect($x, 26.4, min(52, IdCard::measure(mb_strtoupper($func), true) * 2.3 + 3), 4, $main, .5)->text($x + 1.5, 29.2, mb_strtoupper($func), 2.3, ['b' => 1, 'c' => '#fff', 'w' => 49]);
    $k->text($x, 33.2, (string) ($c['emp']['departments'] ?? ''), 1.9, ['w' => 50, 'c' => '#333']);
    $k->field($x, 35.8, '', dt('Dienst-Nr.'), $badge ?: '—', ['s' => 3, 'w' => 16, 'c' => '#b01722'])->field($x + 17.5, 35.6, '', dt('Gültig bis'), $c['until'], ['s' => 2.4, 'w' => 16])->field($x + 17.5, 40.6, '', dt('Ausgestellt'), $c['issued'], ['s' => 2.1, 'w' => 16]);
    $k->holder($x, 44, 30, $c['name'], 3.9)->text($x, 50, dt('Unterschrift Inhaber/in'), 1.1, ['c' => '#3c5877']);
    $k->chip(65.6, 17.4, .85)->holo(68, 41.6, 6.2, .55)->photo(73, 35.6, 9.6, 12, $c['photo'], $c['initials'], 'ghost');
    $k->rect(0, 50.9, 85.6, 3.1, $dark)->text(42.8, 53, mb_strtoupper($func ?: $c['title']), 1.7, ['a' => 'middle', 'c' => '#f3dc8a', 'b' => 1, 'ls' => .7, 'w' => 76]);
    // Rückseite
    $b = identity_ground($c, [$main, $dark, '#ffffff', '#f3f6fa', '#e3eaf2', $main, '#b08a3e'], 85.6, 54, false, .2);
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
    $k = identity_ground($c, $pal, 85.6, 54, false, .3);
    $gold = $k->gradient('go', [[0, '#b98b2e', 1], [.5, '#ecd58c', 1], [1, '#9c7221', 1]]);
    $k->rosette(64, 30, 20, $pal[0], .28, 40)->seal(64, 30, 12, $pal[0], .17);
    $k->rect(0, 0, 3.2, 54, $pal[1])->rect(3.2, 0, .5, 54, $gold);
    $k->text(7, 7.2, mb_strtoupper(dt('Staat San Andreas')), 1.9, ['c' => $pal[1], 'ls' => .4, 'b' => 1])->text(7, 12, mb_strtoupper($c['title']), 4, ['f' => 'serif', 'b' => 1, 'c' => $pal[0], 'w' => 60])->rect(7, 13.4, 75, .3, $gold);
    $k->raw("<g transform=\"translate(77 7.6)\" fill=\"$gold\"><path d=\"M-.4 -4.6H.4V3.8H2.4V4.8H-2.4V3.8H-.4ZM-5 -3.4H5V-2.7H-5Z\"/><path d=\"M-6.6 1L-4.6 -2.8L-2.6 1A2 1.5 0 0 1 -6.6 1ZM2.6 1L4.6 -2.8L6.6 1A2 1.5 0 0 1 2.6 1Z\"/></g>");
    $k->photo(7, 16.4, 23, 29.6, $c['photo'], $c['initials']);
    $k->text(33, 19.6, mb_strtoupper($c['last']), 3.6, ['b' => 1, 'w' => 48])->text(33, 23.4, $c['first'], 3, ['w' => 48])->text(33, 26.8, $s('funktion') !== '' ? dt($s('funktion')) : '', 2.1, ['c' => $pal[0], 'b' => 1, 'w' => 48]);
    $k->field(33, 29.4, '', dt('Zulassungs-Nr.'), $c['no'], ['s' => 2.8, 'w' => 22, 'c' => '#8a1c2b'])->field(57, 29.4, '', dt('Zugelassen seit'), fmt_date($s('zugelassen')), ['s' => 2.2, 'w' => 22])->field(33, 34.6, '', dt('Kanzlei'), $s('kanzlei'), ['w' => 48])->field(33, 39.4, '', dt('Gültig bis'), $c['until'], ['w' => 22, 's' => 2.4]);
    $k->holder(33, 43.4, 28, $c['name'])->text(33, 50.8, dt('Unterschrift Inhaber/in'), 1.1, ['c' => $pal[1]])->holo(76, 44.4, 6, .5)->micro(3.8, 53.3, 81, 'STATEBAROFSANANDREAS', $pal[1]);
    $b = identity_ground($c, [$pal[0], $pal[1], '#fff', $pal[2], $pal[3], $pal[5], $pal[6]], 85.6, 54, false, .24);
    $b->seal(26, 27, 17, $pal[0], .13)->rect(0, 0, 85.6, 3, $pal[1])->rect(0, 3, 85.6, .4, '#c79a36');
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
    $k = new IdCard(54, 85.6, $c['seed']);
    $k->rect(0, 0, 54, 85.6, $k->gradient('bg', [[0, '#ffffff', 1], [1, '#e4eaf0', 1]]))->waves($main, '#8aa0b4', .28, 30, 85.6)->rosette(27, 60, 22, $main, .2, 40);
    $k->rect(0, 0, 54, 26, $k->gradient('hd', [[0, $dark, 1], [.6, $main, 1], [1, $dark, 1]], 1, 1));
    $k->raw('<g fill="#fff" opacity=".07">' . implode('', array_map(fn($i) => '<path d="M' . (-20 + $i * 7) . ' 26L' . (-6 + $i * 7) . ' 0h3L' . (-17 + $i * 7) . ' 26Z"/>', range(0, 11))) . '</g>');
    $slot($k);
    $k->text(27, 18, mb_strtoupper($word), 10, ['a' => 'middle', 'b' => 1, 'c' => '#fff', 'w' => 48])->text(27, 22.6, mb_strtoupper($press ? dt('Staat San Andreas') : $c['org']), 1.9, ['a' => 'middle', 'c' => '#fff', 'ls' => .3, 'w' => 47]);
    $k->rect(13.6, 28.2, 26.8, 33.8, '#fff', .8, 'stroke="' . $main . '" stroke-width=".5"')->photo(14.2, 28.8, 25.6, 32.6, $c['photo'], $c['initials']);
    $k->text(27, 66.6, $c['name'], 4, ['a' => 'middle', 'b' => 1, 'w' => 49]);
    $sub = $press ? $s('medium') : $s('firma');
    $k->text(27, 70.4, $sub, 2.7, ['a' => 'middle', 'c' => $main, 'b' => 1, 'w' => 48]);
    $k->text(27, 73.4, $press ? $s('funktion') : dt('Zutritt zu') . ': ' . $s('bereich'), 2, ['a' => 'middle', 'w' => 48]);
    $k->rect(0, 75.4, 54, 10.2, $dark)->field(3.4, 78, '', dt('Nr.'), $c['no'], ['s' => 2.5, 'c' => '#fff', 'lc' => '#e7c9ce', 'w' => 20])->field(31, 78, '', dt('Gültig bis'), $c['until'], ['s' => 2.5, 'c' => '#ffe08a', 'lc' => '#e7c9ce', 'w' => 20]);
    if (!$press && $s('begleitung') !== '') {
        $k->text(27, 84.6, mb_strtoupper(dt($s('begleitung'))), 1.7, ['a' => 'middle', 'c' => '#fff', 'b' => 1, 'ls' => .3]);
    }
    $k->holo(43.6, 57, 6, .55);
    $b = new IdCard(54, 85.6, $c['seed'] . 'b');
    $b->rect(0, 0, 54, 85.6, '#fbfcfd')->waves($main, '#8aa0b4', .2)->rect(0, 0, 54, 8, $dark);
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
    $k = new IdCard(85.6, 54, $c['seed']);
    $k->rect(0, 0, 85.6, 54, $k->gradient('bg', [[0, $a, 1], [1, $b2, 1]]));
    $k->raw("<g fill=\"$hi\" opacity=\".16\"><path d=\"M0 40Q22 20 46 34T85.6 18V54H0Z\"/><path d=\"M0 48Q28 30 52 42T85.6 30V54H0Z\"/></g>")->waves($hi, '#ffffff', .22);
    $k->raw('<path d="M5 5.6h3v3h3v3h-3v3h-3v-3h-3v-3h3z" fill="#fff"/>')->text(13, 9.4, $kasse, 4, ['b' => 1, 'c' => '#fff', 'w' => 44])->text(13, 13, $c['title'], 1.9, ['c' => '#fff', 'o' => .85, 'w' => 44]);
    $k->photo(65, 5, 16.6, 21, $c['photo'], $c['initials'])->chip(5.4, 18.4, 1);
    $k->text(80.8, 31, mb_strtoupper($s('tarif') !== '' ? dt($s('tarif')) : ''), 2.4, ['a' => 'end', 'b' => 1, 'c' => $hi, 'ls' => .3]);
    $k->text(5.4, 35.6, mb_strtoupper($c['name']), 3.4, ['b' => 1, 'c' => '#fff', 'w' => 56]);
    $k->field(5.4, 39.6, '', dt('Versichertennummer'), $nr, ['s' => 2.8, 'c' => '#fff', 'lc' => '#d8eee9', 'f' => 'mono', 'w' => 34])->field(43, 39.6, '', dt('Geburtsdatum'), $c['dob'], ['s' => 2.4, 'c' => '#fff', 'lc' => '#d8eee9', 'w' => 18])->field(63, 39.6, '', dt('Gültig bis'), $c['until'], ['s' => 2.4, 'c' => '#fff', 'lc' => '#d8eee9', 'w' => 18]);
    $k->holo(76, 47.6, 4.6, .6);
    $b = new IdCard(85.6, 54, $c['seed'] . 'b');
    $b->rect(0, 0, 85.6, 54, $b->gradient('bg', [[0, '#f7fafb', 1], [1, '#dfe9ea', 1]]))->waves($a, $hi, .22)->rect(0, 4, 85.6, 9, '#17191c');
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
    $k = new IdCard(85.6, 54, $c['seed']);
    $k->rect(0, 0, 85.6, 54, $k->gradient('bg', [[0, '#ffffff', 1], [1, '#f6e4e4', 1]]))->waves('#d9534f', '#e9a3a3', .2)->rect(0, 0, 85.6, 11.4, $k->gradient('hd', [[0, '#c4121f', 1], [1, '#8a0a14', 1]], 1, 0));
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
    $k->text(44, 42, dt('Dauermedikation'), 1.3, ['c' => '#8a0a14'])->para(44, 44.4, $s('medikamente') ?: $none, 1.8, 38, ['b' => 1], 3)->micro(0, 53.3, 85.6, 'NOTFALLAUSWEIS911', '#8a0a14');
    $b = new IdCard(85.6, 54, $c['seed'] . 'b');
    $b->rect(0, 0, 85.6, 54, '#fff')->waves('#d9534f', '#e9a3a3', .16)->rect(0, 0, 85.6, 3, '#c4121f')->rect(0, 51, 85.6, 3, '#c4121f');
    $b->text(4, 9.4, mb_strtoupper(dt('Hinweis für Rettungskräfte')), 2.4, ['b' => 1, 'c' => '#c4121f', 'w' => 58])->para(4, 13.4, dt('Diese Person hat dem Mitführen ihrer medizinischen Angaben zugestimmt. Bitte im Notfall beachten und an die Klinik weitergeben. Notruf 911.'), 1.8, 58, [], 5);
    $b->issuer($c['u'], 4, 25, 24, 7)->raw('<path d="M4 32.4H34" stroke="#333" stroke-width=".12"/>')->text(4, 34.4, dt('Ärztlich bestätigt') . ' · ' . user_display($c['u']), 1.4, ['w' => 58])->field(4, 38, '', dt('Ausgestellt'), $c['issued'], ['w' => 20])->field(26, 38, '', dt('Gültig bis'), $c['until'], ['w' => 20])->text(4, 47.6, $c['number'], 1.5, ['f' => 'mono']);
    $b->qr($c['doc'], 66, 8, 15.4)->text(73.7, 26.2, $c['code'], 1.7, ['a' => 'middle', 'f' => 'mono', 'b' => 1])->logo(67.7, 31, 12);
    return [$k, $b];
}

function identity_donor(array $c): array
{
    $s = $c['s'];
    $k = new IdCard(85.6, 54, $c['seed']);
    $k->rect(0, 0, 85.6, 54, $k->gradient('bg', [[0, '#fff8ef', 1], [1, '#fbd9b8', 1]]))->waves('#e8772e', '#d9a441', .3)->rosette(70, 32, 17, '#e8772e', .3, 36);
    $k->rect(0, 0, 85.6, 11.6, $k->gradient('hd', [[0, '#e2641c', 1], [1, '#b8430c', 1]], 1, 0))->text(5, 7.6, mb_strtoupper($c['title']), 4.4, ['b' => 1, 'c' => '#fff', 'w' => 62])->raw('<path d="M77 9.6C69.6 5 73.6 .8 77 3.9C80.4 .8 84.4 5 77 9.6Z" fill="#fff"/>');
    $k->text(5, 14.6, mb_strtoupper(dt('Staat San Andreas')), 1.5, ['c' => '#8a3408', 'ls' => .3]);
    $k->field(5, 18, '', dt('Name, Vorname'), trim($c['last'] . ', ' . $c['first'], ', '), ['s' => 3.2, 'w' => 60])->field(5, 24.4, '', dt('Geburtsdatum'), $c['dob'], ['s' => 2.5, 'w' => 24])->field(32, 24.4, '', dt('Ausgestellt'), $c['issued'], ['s' => 2.5, 'w' => 24])->field(5, 30.2, '', dt('Anschrift'), str_replace("\n", ', ', $c['address']), ['s' => 2.3, 'w' => 60]);
    $k->holder(5, 37.6, 34, $c['name'], 5.4)->raw('<path d="M5 45.4H44" stroke="#8a3408" stroke-width=".15"/>')->text(5, 47.4, dt('Unterschrift Inhaber/in'), 1.3, ['c' => '#8a3408'])->text(5, 51.4, $c['no'], 1.9, ['f' => 'mono', 'b' => 1])->holo(72, 41, 6.4, .5)->micro(0, 53.3, 85.6, 'ORGANSPENDERETTETLEBEN', '#8a3408');
    $b = new IdCard(85.6, 54, $c['seed'] . 'b');
    $b->rect(0, 0, 85.6, 54, '#fffaf4')->waves('#e8772e', '#d9a441', .2)->text(4, 6.4, dt('Für den Fall, dass nach meinem Tod eine Spende in Frage kommt, erkläre ich:'), 1.75, ['b' => 1, 'c' => '#8a3408', 'w' => 60]);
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
    $leather = function (IdCard $k): void {
        $k->rect(0, 0, 85.6, 54, $k->gradient('le', [[0, '#2b2523', 1], [.5, '#161211', 1], [1, '#262120', 1]]));
        $k->def("<filter id=\"{$k->uid}n\" x=\"0\" y=\"0\" width=\"1\" height=\"1\"><feTurbulence type=\"turbulence\" baseFrequency=\".9\" numOctaves=\"3\" seed=\"4\"/><feColorMatrix values=\"0 0 0 0 1 0 0 0 0 .9 0 0 0 0 .85 .5 0 0 0 -.12\"/></filter>")
            ->raw("<rect width=\"85.6\" height=\"54\" filter=\"url(#{$k->uid}n)\" opacity=\".22\"/><rect x=\"1.8\" y=\"1.8\" width=\"82\" height=\"50.4\" rx=\"2.4\" fill=\"none\" stroke=\"#8a765c\" stroke-width=\".28\" stroke-dasharray=\"1.3 .8\"/>");
    };
    // ------------------------------------------------ vorne: die Marke
    $k = new IdCard(85.6, 54, $c['seed']);
    $leather($k);
    $m = $silver ? ['#ffffff', '#aeb7c0', '#e9eef2', '#76818c', '#454d55'] : ['#fff4c4', '#d5a339', '#fbe59a', '#96691a', '#55390a'];
    $met = $k->gradient('me', [[0, $m[0], 1], [.28, $m[1], 1], [.5, $m[2], 1], [.74, $m[3], 1], [1, $m[1], 1]]);
    $met2 = $k->gradient('mf', [[0, $m[3], 1], [.4, $m[2], 1], [.7, $m[1], 1], [1, $m[0], 1]]);
    $blue = ['police' => '#12336e', 'fire' => '#8f1118', 'rescue' => '#a04208', 'justice' => '#4d1220', 'medical' => '#0b4f9c', 'government' => '#1f4a3e', 'law' => '#183a33'][$kind] ?? '#12336e';
    $k->def("<filter id=\"{$k->uid}sh\" x=\"-.3\" y=\"-.3\" width=\"1.6\" height=\"1.6\"><feDropShadow dx=\".5\" dy=\".9\" stdDeviation=\".9\" flood-color=\"#000\" flood-opacity=\".85\"/></filter>");
    $rays = '';
    for ($i = 0; $i < 72; $i++) {
        $rays .= '<path d="M0 0L.42 -21L-.42 -21Z" transform="rotate(' . $i * 5 . ')"/>';
    }
    // Form je Behörde: siebenzackiger Stern (Polizei, Justiz), Malteserkreuz (Feuerwehr), Schild (übrige)
    $shape = match ($kind) {
        'fire' => 'M-6 -21Q0 -23.4 6 -21Q5 -11 11 -11.2L21 -6Q23.4 0 21 6Q11 5 11.2 11L6 21Q0 23.4 -6 21Q-5 11 -11 11.2L-21 6Q-23.4 0 -21 -6Q-11 -5 -11.2 -11Z',
        'police', 'justice' => IdCard::star(0, 0, 22.4, 12.6, 7),
        default => 'M0 -23Q5 -18.4 14.6 -19.4Q18.6 -8 16.6 3Q14 16.4 0 23Q-14 16.4 -16.6 3Q-18.6 -8 -14.6 -19.4Q-5 -18.4 0 -23Z',
    };
    $id = $k->uid . 'cl';
    $k->def("<clipPath id=\"$id\"><path d=\"$shape\"/></clipPath>");
    $k->raw("<g transform=\"translate(42.8 27)\"><g filter=\"url(#{$k->uid}sh)\"><path d=\"$shape\" fill=\"$met\" stroke=\"{$m[4]}\" stroke-width=\".35\" stroke-linejoin=\"round\"/></g><g clip-path=\"url(#$id)\" fill=\"{$m[4]}\" opacity=\".22\">$rays</g><path d=\"$shape\" fill=\"none\" stroke=\"{$m[0]}\" stroke-width=\".3\" transform=\"scale(.95)\" opacity=\".85\"/>");
    if (in_array($kind, ['police', 'justice'], true)) {
        for ($i = 0; $i < 7; $i++) {
            $k->raw('<circle cx="' . round(21.6 * sin($i * 2 * M_PI / 7), 2) . '" cy="' . round(-21.6 * cos($i * 2 * M_PI / 7), 2) . "\" r=\"1.35\" fill=\"$met2\" stroke=\"{$m[4]}\" stroke-width=\".18\"/>");
        }
    }
    $k->raw("<circle r=\"12.6\" fill=\"$met2\" stroke=\"{$m[4]}\" stroke-width=\".25\"/><circle r=\"11.9\" fill=\"$blue\"/><circle r=\"7.7\" fill=\"$met\" stroke=\"{$m[4]}\" stroke-width=\".25\"/>");
    $ring = $k->uid . 'rg';
    $k->def("<path id=\"$ring\" d=\"M-9 0A9 9 0 1 1 9 0A9 9 0 1 1 -9 0\"/>");
    $k->raw("<text font-family=\"Arial,sans-serif\" font-weight=\"700\" font-size=\"1.75\" fill=\"{$m[2]}\"><textPath href=\"#$ring\" textLength=\"55\" lengthAdjust=\"spacing\">" . e(mb_strtoupper(mb_strimwidth($c['org'], 0, 34)) . ' ★ ') . '</textPath></text></g>');
    $k->seal(42.8, 27, 6.8, $m[4], .9, mb_strtoupper(dt('Staat San Andreas')) . ' ★ ');
    // Schriftbänder: Dienstgrad oben, Nummer unten
    $band = fn(float $y, float $w) => "<path d=\"M" . (42.8 - $w) . " $y q$w -2.6 " . 2 * $w . " 0 v4.6 q-$w -2.6 -" . 2 * $w . " 0z\" fill=\"$met\" stroke=\"{$m[4]}\" stroke-width=\".3\"/><path d=\"M" . (42.8 - $w + .6) . ' ' . ($y + .5) . " q" . ($w - .6) . " -2.4 " . (2 * $w - 1.2) . " 0 v3.4 q-" . ($w - .6) . " -2.4 -" . (2 * $w - 1.2) . " 0z\" fill=\"$blue\"/>";
    $k->raw("<g filter=\"url(#{$k->uid}sh)\">" . $band(8.8, 15) . $band(41.4, 11) . '</g>');
    $k->text(42.8, 11.1, mb_strtoupper($rank), 2.5, ['a' => 'middle', 'b' => 1, 'c' => $m[2], 'w' => 26])->text(42.8, 43.9, $badge ?: '—', 3, ['a' => 'middle', 'b' => 1, 'c' => $m[2], 'w' => 19]);
    $k->text(4.6, 50, mb_strtoupper((string) org('org_short')), 1.7, ['c' => '#8a765c', 'b' => 1, 'ls' => .4]);
    // ------------------------------------------------ hinten: Ausweis hinter Klarsichtfolie
    $b = new IdCard(85.6, 54, $c['seed'] . 'b');
    $leather($b);
    $b->rect(5.4, 5.4, 74.8, 43.2, $b->gradient('pp', [[0, '#fdfbf4', 1], [1, '#e9e4d4', 1]]), 1);
    $b->def("<clipPath id=\"{$b->uid}w\"><rect x=\"5.4\" y=\"5.4\" width=\"74.8\" height=\"43.2\" rx=\"1\"/></clipPath>")->raw("<g clip-path=\"url(#{$b->uid}w)\">")->waves($blue, '#b08a3e', .24)->rosette(56, 30, 15, $blue, .24, 34)->raw('</g>');
    $b->rect(5.4, 5.4, 74.8, 7.6, $blue, 1)->text(42.8, 10.3, mb_strtoupper($c['org']), 2.9, ['a' => 'middle', 'b' => 1, 'c' => '#fff', 'w' => 70]);
    $b->photo(8, 15.4, 17, 21.6, $c['photo'], $c['initials']);
    $b->text(28, 18, dt('Hiermit wird bestätigt, dass'), 1.5, ['c' => '#444'])->text(28, 21.8, $c['name'], 3.4, ['b' => 1, 'w' => 49, 'f' => 'serif'])->text(28, 24.6, dt('im Dienst dieser Behörde steht als'), 1.5, ['c' => '#444'])->text(28, 28, $rank, 2.8, ['b' => 1, 'c' => $blue, 'w' => 34]);
    $b->field(28, 31, '', dt('Dienst-Nr.'), $badge ?: '—', ['s' => 2.6, 'c' => '#b01722', 'w' => 15])->field(45, 31, '', dt('Gültig bis'), $c['until'], ['s' => 2.2, 'w' => 17]);
    $b->issuer($c['u'], 28, 35.6, 20, 6)->raw('<path d="M28 42H52" stroke="#333" stroke-width=".12"/>')->text(28, 43.6, dt('Ausstellende Stelle') . ' · ' . user_display($c['u']), 1.2, ['w' => 32])->holder(8, 38.4, 17, $c['name'], 3.4)->text(8, 43.6, dt('Unterschrift Inhaber/in'), 1.05, ['c' => '#444']);
    $b->qr($c['doc'], 65.6, 32.4, 11.4)->text(71.3, 46, $c['code'], 1.4, ['a' => 'middle', 'f' => 'mono', 'b' => 1])->text(8, 46.8, $c['number'], 1.3, ['f' => 'mono', 'c' => '#444'])->stamp($c['doc'], 71, 22.6, 6.6);
    $b->raw('<path d="M5.4 5.4H40L22 48.6H5.4Z" fill="#fff" opacity=".1"/>');
    return [$k, $b];
}
