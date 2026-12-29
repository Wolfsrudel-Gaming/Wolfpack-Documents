<?php
declare(strict_types=1);
defined('SAMS_ROOT') || exit;

/**
 * Dokumentenfälschung im Spiel. Kriminelle basteln an geheimen Fälscherwerkstätten (Rechner + Drucker) Dokumente
 * zusammen, die echt aussehen. Ihr Prüfcode steht nicht in documents – die Echtheitsprüfung schlägt deshalb fehl.
 *
 * Wie schwer etwas nachzumachen ist, regeln vier Stufen (Administration → Fälschungen): Jede Stufe hat eigenes Material,
 * eigene Arbeitszeit, Zahl und Feinheit der Handgriffe, empfohlene Erfahrung, Abklingzeit, Alarm-Risiko und eine höchste erreichbare Qualität.
 * Jede Dokumentart ist einer Stufe zugeordnet oder nicht fälschbar. Am Rechner wählt man zuerst die Stufe, füllt das Dokument
 * aus und stellt es dann an der Werkbank von Hand her (app/forgery_bench.php). Was dabei schiefgeht, sieht man dem Blatt an.
 * Resource vor 1.16 und fremde Skripte bringen die Qualität selbst mit; dort entstehen die Mängel aus der Qualität.
 */

/** Stufen von leicht nach schwer mit ihren Vorgaben. */
const FORGERY_LEVELS = [
    'easy' => ['name' => 'Einfach', 'hint' => 'Briefe, Verträge, formlose Schreiben', 'materials' => 'forgery_paper:1, forgery_ink:1', 'original' => 0,
        'duration' => 30, 'checks' => 2, 'difficulty' => 'easy', 'cooldown' => 10, 'alert' => 5, 'max_quality' => 100, 'min_quality' => 0, 'rank' => 0, 'points' => 10],
    'medium' => ['name' => 'Mittel', 'hint' => 'Bescheinigungen, Berichte und Formulare mit Stempel', 'materials' => 'forgery_paper:1, forgery_ink:1', 'original' => 1,
        'duration' => 60, 'checks' => 4, 'difficulty' => 'medium', 'cooldown' => 30, 'alert' => 20, 'max_quality' => 100, 'min_quality' => 0, 'rank' => 1, 'points' => 20],
    'hard' => ['name' => 'Schwer', 'hint' => 'Urkunden, Genehmigungen, Rezepte, gerichtliche Dokumente', 'materials' => 'forgery_paper:2, forgery_ink:2', 'original' => 1,
        'duration' => 120, 'checks' => 6, 'difficulty' => 'hard', 'cooldown' => 60, 'alert' => 35, 'max_quality' => 95, 'min_quality' => 30, 'rank' => 2, 'points' => 35],
    'extreme' => ['name' => 'Ausweise', 'hint' => 'Ausweiskarten, Reisepass, Dienstmarke', 'materials' => 'forgery_card:1, forgery_foil:1, forgery_ink:2', 'original' => 1,
        'duration' => 240, 'checks' => 8, 'difficulty' => 'extreme', 'cooldown' => 120, 'alert' => 50, 'max_quality' => 90, 'min_quality' => 50, 'rank' => 3, 'points' => 60],
];
/** „original“ ist die Zahl verschiedener echter Dokumente derselben Art, die als Vorlage nötig sind (0 = keins). */
const FORGERY_MAX_ORIGINALS = 20;
const FORGERY_DIFFICULTIES = ['easy' => 'leicht', 'medium' => 'mittel', 'hard' => 'schwer', 'extreme' => 'sehr schwer'];

/** Vorschläge abseits der Regel „Karte = Ausweise, sonst Mittel“. */
const FORGERY_SUGGESTED = [
    'easy' => ['schreiben', 'rechnung', 'abmahnung', 'kuendigung', 'arbeitsvertrag', 'revers', 'op_aufklaerung', 'med_anaesthesie_aufklaerung', 'med_schweigepflicht', 'med_patientenverfuegung',
        'med_behandlungsvertrag', 'doj_vollmacht', 'ra_vollmacht', 'ra_mandat', 'ra_schriftsatz', 'ra_einspruch', 'ra_akteneinsicht', 'ra_haftpruefung', 'ra_beweisantrag', 'fd_uebung', 'fd_schaden', 'tas_wache'],
    'medium' => ['besucherausweis', 'med_organspende'],
    'hard' => ['rezept', 'tauglichkeit', 'einsatztauglichkeit', 'todesbescheinigung', 'befoerderung', 'ausbildungsnachweis', 'med_fahrtauglichkeit', 'med_flugtauglichkeit', 'med_geburt', 'med_haftfaehigkeit',
        'pd_waffenschein', 'doj_strafbefehl', 'doj_urteil', 'doj_haftbefehl', 'doj_durchsuchung', 'doj_beschluss', 'fd_bescheinigung', 'gov_genehmigung', 'gov_gewerbe', 'gov_presse', 'med_versicherung', 'med_notfall'],
];

function forgery_enabled(): bool
{
    return setting('forgery_enabled', '0') === '1';
}

/** Materialangabe „item:anzahl, …“ lesen: [['item' => …, 'count' => …], …]. */
function forgery_materials(string $list): array
{
    $out = [];
    foreach (preg_split('/[,;\n]/', $list) as $part) {
        if (preg_match('/^\s*([a-z0-9_]+)\s*(?::\s*(\d+))?\s*$/i', $part, $m)) {
            $out[] = ['item' => strtolower($m[1]), 'count' => max(1, min(20, (int) ($m[2] ?? 1)))];
        }
    }
    return $out;
}

/** Eine Stufe auf gültige Werte bringen; was fehlt, kommt aus $base. */
function forgery_level_clean(array $raw, array $base): array
{
    $int = fn(string $k, int $min, int $max) => max($min, min($max, (int) (is_numeric($raw[$k] ?? null) ? $raw[$k] : $base[$k])));
    $name = trim((string) ($raw['name'] ?? ''));
    $materials = is_string($raw['materials'] ?? null) ? $raw['materials'] : $base['materials'];
    return [
        'name' => $name !== '' ? mb_substr($name, 0, 40) : $base['name'], 'hint' => mb_substr(trim((string) ($raw['hint'] ?? $base['hint'])), 0, 120),
        'materials' => implode(', ', array_map(fn($m) => $m['item'] . ':' . $m['count'], forgery_materials($materials))),
        'original' => $int('original', 0, FORGERY_MAX_ORIGINALS), 'duration' => $int('duration', 10, 900), 'checks' => $int('checks', 1, FORGERY_MAX_STEPS),
        'difficulty' => isset(FORGERY_DIFFICULTIES[$raw['difficulty'] ?? '']) ? $raw['difficulty'] : $base['difficulty'],
        'cooldown' => $int('cooldown', 0, 1440), 'alert' => $int('alert', 0, 100), 'max_quality' => $int('max_quality', 10, 100), 'min_quality' => $int('min_quality', 0, 90),
        'rank' => $int('rank', 0, count(FORGERY_RANKS) - 1),
    ];
}

/** Alle Stufen mit den gespeicherten Einstellungen. Vor 1.45 gab es nur einen Satz Hürden für alles – der gilt als „Mittel“ weiter. */
function forgery_levels(): array
{
    $saved = json_decode((string) setting('forgery_levels', ''), true);
    if (!is_array($saved)) {
        $saved = ['medium' => array_filter(['materials' => setting('forgery_materials', null), 'original' => setting('forgery_original', null), 'duration' => setting('forgery_duration', null),
            'checks' => setting('forgery_checks', null), 'difficulty' => setting('forgery_difficulty', null), 'cooldown' => setting('forgery_cooldown', null), 'alert' => setting('forgery_alert', null)], fn($v) => $v !== null)];
    }
    $out = [];
    foreach (FORGERY_LEVELS as $key => $base) {
        $out[$key] = forgery_level_clean(is_array($saved[$key] ?? null) ? $saved[$key] : [], $base);
    }
    return $out;
}

/** Vorgeschlagene Stufe einer Dokumentart. */
function forgery_suggested_level(string $key, array $type): string
{
    foreach (FORGERY_SUGGESTED as $level => $keys) {
        if (in_array($key, $keys, true)) {
            return $level;
        }
    }
    return !empty($type['card']) ? 'extreme' : 'medium';
}

/** Dokumentart => Stufe. Was fehlt, ist nicht fälschbar. Ohne gespeicherte Zuordnung gilt der Vorschlag (nach alter Auswahl nur für deren Arten). */
function forgery_type_levels(): array
{
    $saved = json_decode((string) setting('forgery_type_levels', ''), true);
    if (is_array($saved)) {
        return array_filter($saved, fn($l) => isset(FORGERY_LEVELS[$l]));
    }
    $types = array_filter(document_types_all(), fn($t) => empty($t['hidden']));
    if (($old = setting('forgery_types', null) ?? (setting('forgery_checks', null) !== null ? '' : null)) !== null) {
        $types = array_intersect_key($types, array_flip(array_map('trim', explode(',', (string) $old))));
    }
    $out = [];
    foreach ($types as $key => $t) {
        $out[$key] = forgery_suggested_level((string) $key, $t);
    }
    return $out;
}

/** Einstellungen für die Resource (nur Werkstätten des anfragenden Servers). */
function forgery_config(): array
{
    if (!forgery_enabled()) {
        return ['enabled' => false];
    }
    $srv = function_exists('game_server_id') ? game_server_id() : 0;
    try {
        $sites = all('SELECT id, name, x, y, z, heading, prop_model FROM forgery_sites WHERE active = 1' . ($srv ? ' AND (server_id = ' . $srv . ' OR server_id IS NULL)' : '') . ' ORDER BY id');
    } catch (PDOException $e) {
        $sites = [];
    }
    $used = array_count_values(forgery_type_levels());
    $levels = [];
    foreach (forgery_levels() as $key => $l) {
        $row = ['key' => $key, 'name' => $l['name'], 'hint' => $l['hint'], 'materials' => forgery_materials($l['materials']), 'original' => $l['original'] > 0, 'originals' => $l['original'],
            'duration' => $l['duration'], 'cooldown' => $l['cooldown'], 'checks' => $l['checks'], 'difficulty' => $l['difficulty'], 'alert' => $l['alert'], 'rank' => $l['rank'], 'rankName' => FORGERY_RANKS[$l['rank']][0]];
        if ($key === 'medium') {
            // Resource vor 1.13 kennt keine Stufen: Sie arbeitet mit „Mittel“ und bekommt nur einfache und mittlere Dokumente
            $flat = ['difficulty' => $l['difficulty'] === 'extreme' ? 'hard' : $l['difficulty']] + array_diff_key($row, ['key' => 1, 'name' => 1, 'hint' => 1, 'rank' => 1, 'rankName' => 1]);
        }
        if (!empty($used[$key])) {
            $levels[] = $row;
        }
    }
    return [
        'enabled' => true,
        'sites' => array_map(fn($s) => ['id' => (int) $s['id'], 'x' => (float) $s['x'], 'y' => (float) $s['y'], 'z' => (float) $s['z'], 'heading' => (float) $s['heading'], 'prop' => (string) $s['prop_model']], $sites),
        'levels' => $levels,
        'bench' => true, // Werkbank mit Handarbeit (Resource ab 1.16)
        'experience' => forgery_experience_on(),
    ] + $flat;
}

/** Sichtbare Mängel je Qualität (CSS-Klasse um das Blatt). */
function forgery_flaw_class(int $quality): string
{
    return $quality >= 85 ? 'forged' : ($quality >= 60 ? 'forged q-hi' : ($quality >= 35 ? 'forged q-mid' : 'forged q-low'));
}

/**
 * Sitzung an der Werkstatt anlegen (Material und Abstand hat die Resource geprüft).
 * $originals: Ansichts-Schlüssel der Dokument-Items im Inventar – nur ECHTE Dokumente zählen als Vorlage.
 * $level: Stufe, an der gearbeitet wurde – gedruckt werden können nur Dokumentarten dieser Stufe.
 * $bench: Die Arbeit kommt erst noch (Werkbank), $quality zählt dann nicht. $character: Kennung der Spielfigur für die Erfahrung.
 */
function forgery_start(int $siteId, int $quality, array $originals, string $license, string $player, string $level = '', bool $bench = false, string $character = ''): array
{
    if (!forgery_enabled()) {
        return ['ok' => false, 'error' => 'Hier lässt sich nichts drucken.'];
    }
    $site = one('SELECT * FROM forgery_sites WHERE id = ? AND active = 1', [$siteId]);
    if (!$site) {
        return ['ok' => false, 'error' => 'Unbekannter Rechner.'];
    }
    if ($level !== '' && !isset(FORGERY_LEVELS[$level])) {
        return ['ok' => false, 'error' => 'Hier lässt sich nichts drucken.'];
    }
    // Ohne Angabe (Resource vor 1.13) wurde mit den Hürden von „Mittel“ gearbeitet
    $cfg = forgery_levels()[$level ?: 'medium'];
    if (!$bench && $quality < $cfg['min_quality']) {
        return ['ok' => false, 'error' => 'Der Druck ist misslungen – das Material ist hinüber.'];
    }
    $quality = min($quality, $cfg['max_quality']);
    $allowed = array_keys(array_filter(forgery_type_levels(), fn($l) => $level !== '' ? $l === $level : in_array($l, ['easy', 'medium'], true)));
    if (!$allowed) {
        return ['ok' => false, 'error' => 'Dafür gibt es hier keine Vorlage.'];
    }
    if ($cfg['original'] > 0) {
        $have = array_intersect_key(forgery_genuine_counts($originals), array_flip($allowed));
        $allowed = array_keys(array_filter($have, fn($n) => $n >= $cfg['original']));
        if (!$allowed) {
            return ['ok' => false, 'error' => forgery_original_error($cfg['original'], $have ? max($have) : 0)];
        }
    }
    return forgery_open($allowed, $quality, ['site_id' => $siteId, 'license' => $license, 'player' => $player] + ($bench ? forgery_bench_meta($level ?: 'medium', $originals, $character) : []));
}

/** Zusatzangaben einer Sitzung mit Werkbank: Stufe, Spielfigur und je Dokumentart ein echtes Original als Vorlage auf der Bank. */
function forgery_bench_meta(string $level, array $originals, string $character, ?int $test = null): array
{
    return ['level' => $level, 'character' => $character, 'work' => ['refs' => forgery_genuine_refs($originals)] + ($test !== null ? ['test' => $test] : [])];
}

/** Sitzung am Fälscherrechner anlegen (Werkstatt oder Andockstelle). $allowed: Dokumentarten, die dort gedruckt werden können. */
function forgery_open(array $allowed, int $quality, array $meta): array
{
    do {
        $code = random_code(8);
    } while (scalar('SELECT id FROM documents WHERE verify_code = ?', [$code]) || scalar('SELECT id FROM forgeries WHERE verify_code = ?', [$code]));
    $session = bin2hex(random_bytes(24));
    $id = insert('forgeries', ['session_hash' => hash('sha256', $session), 'view_token' => bin2hex(random_bytes(20)), 'verify_code' => $code, 'quality' => max(0, min(100, $quality)),
        'allowed_types' => json_encode(array_values($allowed)), 'status' => 'session', 'site_id' => $meta['site_id'] ?? null, 'source' => mb_substr((string) ($meta['source'] ?? ''), 0, 190),
        'server_id' => (function_exists('game_server_id') && game_server_id()) ? game_server_id() : null, 'license' => mb_substr((string) ($meta['license'] ?? ''), 0, 190),
        'player' => mb_substr((string) ($meta['player'] ?? ''), 0, 190), 'created_at' => now(), 'expires_at' => date('Y-m-d H:i:s', time() + 20 * 60)]
        + (isset($meta['work']) ? ['level' => (string) ($meta['level'] ?? ''), 'work' => json_encode($meta['work']), 'skill_key' => forgery_skill_key((string) ($meta['character'] ?? ''), (string) ($meta['license'] ?? ''))] : []));
    return ['ok' => true, 'id' => $id, 'session' => $session, 'bench' => isset($meta['work']), 'url' => base_url() . '/forge.php?s=' . $session, 'origin' => preg_replace('#^(https?://[^/]+).*$#', '$1', base_url())];
}

/** Ansichts-Schlüssel aus dem Inventar auf brauchbare begrenzen. */
function forgery_tokens(array $tokens): array
{
    return array_slice(array_values(array_unique(array_filter(array_map(fn($t) => is_scalar($t) ? (string) $t : '', $tokens), fn($t) => strlen($t) >= 32))), 0, 200);
}

/** Je Dokumentart ein echtes Original: [Dokumentart => Dokument-ID]. */
function forgery_genuine_refs(array $tokens): array
{
    $tokens = forgery_tokens($tokens);
    return $tokens ? array_map('intval', array_column(all('SELECT type, MAX(id) AS id FROM documents WHERE view_token IN (' . implode(',', array_fill(0, count($tokens), '?')) . ') GROUP BY type', $tokens), 'id', 'type')) : [];
}

/** Wie viele verschiedene ECHTE Dokumente liegen je Dokumentart vor? Mehrere Ausdrucke desselben Dokuments zählen einmal, Fälschungen nie. */
function forgery_genuine_counts(array $tokens): array
{
    $tokens = forgery_tokens($tokens);
    return $tokens ? array_map('intval', array_column(all('SELECT type, COUNT(DISTINCT id) AS n FROM documents WHERE view_token IN (' . implode(',', array_fill(0, count($tokens), '?')) . ') GROUP BY type', $tokens), 'n', 'type')) : [];
}

function forgery_original_error(int $need, int $have): string
{
    return $need === 1 ? 'Ohne echtes Original als Vorlage lässt sich nichts nachmachen.'
        : 'Als Vorlage brauchst du ' . $need . ' verschiedene echte Originale derselben Art, du hast ' . $have . '.';
}

/** Reichen die Originale im Inventar? Fragt die Resource vor der Arbeit ab, damit kein Material verloren geht. Je Stufe zählt die Art mit den meisten Originalen. $skill: Spielfigur, deren Erfahrung mitkommt. */
function forgery_check(string $level, array $originals, string $skill = ''): array
{
    if (!forgery_enabled() || ($level !== '' && !isset(FORGERY_LEVELS[$level]))) {
        return ['ok' => false, 'error' => 'Hier lässt sich nichts drucken.'];
    }
    $levels = array_map(fn($l) => ['need' => $l['original'], 'have' => 0], forgery_levels());
    $map = forgery_type_levels();
    foreach (forgery_genuine_counts($originals) as $type => $n) {
        if (isset($map[$type])) {
            $levels[$map[$type]]['have'] = max($levels[$map[$type]]['have'], $n);
        }
    }
    $l = $levels[$level] ?? null;
    return $l && $l['have'] < $l['need'] ? ['ok' => false, 'error' => forgery_original_error($l['need'], $l['have'])] : ['ok' => true, 'levels' => $levels] + ($skill !== '' && forgery_experience_on() ? ['skill' => forgery_skill($skill)] : []);
}

function forgery_by_session(string $session, bool $open = true): ?array
{
    if (strlen($session) < 32) {
        return null;
    }
    $f = one('SELECT * FROM forgeries WHERE session_hash = ?', [hash('sha256', $session)]);
    if (!$f || ($open && ($f['status'] !== 'session' || $f['expires_at'] < now()))) {
        return null;
    }
    return $f;
}

/** Plausible Dokumentnummer im Stil der nachgemachten Behörde (gibt es so nicht). */
function forgery_number(array $type): string
{
    return doc_prefix() . '-' . ($type['code'] ?? 'DOK') . '-' . date('Y') . '-' . str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT);
}

/** Dokumente über Personal (Dienstausweis, Dienstmarke, Urkunde …) nennen eine Inhaberin / einen Inhaber statt einer Person aus der Kartei. */
function forgery_has_holder(array $type): bool
{
    return ($type['subject'] ?? '') === 'employee';
}

function forgery_has_person(array $type): bool
{
    return !forgery_has_holder($type) && ($type['patient'] ?? '') !== 'none';
}

/** Auszufüllende Felder: ohne Unterschrift und Bild-Upload (im Spiel lässt sich nichts hochladen – dort zählt die Foto-Adresse). */
function forgery_fields(array $type): array
{
    $fields = array_values(array_filter($type['fields'] ?? [], fn($fl) => !in_array($fl['type'] ?? '', ['signature', 'image'], true)));
    foreach ($fields as &$fl) {
        if (($fl['name'] ?? '') === 'photo') {
            $fl['label'] = 'Foto (Bildadresse)';
        }
    }
    return $fields;
}

/**
 * Angaben in eine offene Fälschung übernehmen (Fälscherrechner und Andockstelle).
 * $in: person {first_name, last_name, dob, gender, address, citizen_id}, holder {name, rank_name, departments, badge_number},
 * issuer {name, title, rank_name, department, badge_number}, fields {Feldname => Wert}, signature (PNG als Data-URL).
 * Der Fraktionskontext muss gesetzt sein. Gibt [Zeile, Fehler] zurück.
 */
function forgery_fill(array $f, int $factionId, string $typeKey, array $in): array
{
    $type = id_access_form(doc_type($typeKey));
    $part = fn(string $k) => is_array($in[$k] ?? null) ? $in[$k] : [];
    $txt = fn(array $src, string $k, int $max = 120) => is_scalar($src[$k] ?? null) ? mb_substr(trim((string) $src[$k]), 0, $max) : '';
    $p = $part('person');
    $i = $part('issuer');
    [$data, $errors] = collect_fields(forgery_fields($type), $part('fields'));
    $data['_region'] = doc_region();
    $data['_lang'] = doc_lang();
    $patient = [];
    if (forgery_has_person($type)) {
        $patient = ['first_name' => $txt($p, 'first_name'), 'last_name' => $txt($p, 'last_name'), 'dob' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $txt($p, 'dob')) ? $txt($p, 'dob') : '',
            'citizen_id' => $txt($p, 'citizen_id', 64), 'address' => $txt($p, 'address', 200), 'gender' => in_array($txt($p, 'gender'), ['m', 'w', 'd'], true) ? $txt($p, 'gender') : ''];
        if (($type['patient'] ?? '') === 'required' && ($patient['first_name'] === '' || $patient['last_name'] === '')) {
            $errors[] = 'Name der Person fehlt.';
        }
    }
    if (forgery_has_holder($type)) {
        $h = $part('holder');
        $data['_employee'] = ['name' => $txt($h, 'name'), 'title' => '', 'rank_name' => $txt($h, 'rank_name'), 'badge_number' => $txt($h, 'badge_number', 32), 'departments' => $txt($h, 'departments')];
        if ($data['_employee']['name'] === '') {
            $errors[] = 'Name der Inhaberin / des Inhabers fehlt.';
        }
    }
    $sig = is_string($in['signature'] ?? null) ? $in['signature'] : '';
    $issuer = ['name' => $txt($i, 'name'), 'title' => $txt($i, 'title', 40), 'rank_name' => $txt($i, 'rank_name'), 'department' => $txt($i, 'department'),
        'badge_number' => $txt($i, 'badge_number', 32), 'signature' => preg_match('#^data:image/png;base64,[A-Za-z0-9+/=]+$#', $sig) && strlen($sig) < 300000 ? $sig : '', 'signature_live' => true];
    if ($issuer['name'] === '') {
        $errors[] = 'Name der ausstellenden Person fehlt.';
    }
    update('forgeries', (int) $f['id'], ['type' => $typeKey, 'faction_id' => $factionId, 'number' => $f['number'] !== '' && $f['type'] === $typeKey ? $f['number'] : forgery_number($type),
        'data' => json_encode($data, JSON_UNESCAPED_UNICODE), 'patient_snapshot' => json_encode($patient, JSON_UNESCAPED_UNICODE), 'issuer_snapshot' => json_encode($issuer, JSON_UNESCAPED_UNICODE)]);
    return [one('SELECT * FROM forgeries WHERE id = ?', [$f['id']]), $errors];
}

/** Drucken: Fälschung abschließen. Mehr als die Höchstqualität der Stufe wird es nie. */
function forgery_finish(array $f): array
{
    $level = forgery_type_levels()[$f['type']] ?? '';
    $cap = $level !== '' ? forgery_levels()[$level]['max_quality'] : 100;
    update('forgeries', (int) $f['id'], ['status' => 'done', 'done_at' => now(), 'quality' => min((int) $f['quality'], $cap)]);
    $f = one('SELECT * FROM forgeries WHERE id = ?', [$f['id']]);
    integration_event('forgery.created', forgery_info($f), (int) $f['faction_id']);
    return $f;
}

/** Eckdaten einer fertigen Fälschung für Skripte (Ereignis forgery.created, Antwort der Andockstelle). */
function forgery_info(array $f): array
{
    return ['id' => (int) $f['id'], 'type' => $f['type'], 'title' => doc_type($f['type'])['title'] ?? $f['type'], 'level' => forgery_type_levels()[$f['type']] ?? '', 'quality' => (int) $f['quality'],
        'number' => $f['number'], 'verify_code' => $f['verify_code'], 'faction_id' => (int) $f['faction_id'], 'license' => (string) $f['license'], 'player' => (string) $f['player'],
        'source' => (string) ($f['source'] ?? '') !== '' ? 'script' : 'workshop'];
}

/** Dokument-Array für render_document (nie mit echter ID, keine Nachträge). */
function forgery_doc(array $f): array
{
    return ['id' => 0, 'type' => $f['type'], 'faction_id' => (int) $f['faction_id'], 'number' => $f['number'], 'verify_code' => $f['verify_code'], 'view_token' => $f['view_token'],
        'data' => json_decode((string) $f['data'], true) ?: [], 'patient_snapshot' => json_decode((string) $f['patient_snapshot'], true) ?: [],
        'issuer_snapshot' => json_decode((string) $f['issuer_snapshot'], true) ?: [], 'issued_at' => $f['done_at'] ?: $f['created_at'], 'status' => 'valid', 'valid_until' => '',
        'finalized_at' => null, 'final_hash' => '', '_forged' => forgery_micro_ok($f) ? 100 : 0];
}

/** Trägt die Fälschung die Mikroschrift am Fuß? An der Werkbank entscheidet der Handgriff mit der Lupe, sonst die Qualität. */
function forgery_micro_ok(array $f): bool
{
    $done = array_column((json_decode((string) ($f['work'] ?? ''), true) ?: [])['done'] ?? [], 'score', 'key');
    return isset($done['micro']) ? $done['micro'] >= .6 : ($f['status'] === 'session' && ($f['work'] ?? null) !== null) || (int) $f['quality'] >= 85;
}

/** Gefälschtes Dokument über den Ansichts-Schlüssel (für doc.php und das Item). */
function forgery_by_view_token(string $token): ?array
{
    try {
        return strlen($token) >= 32 ? one("SELECT * FROM forgeries WHERE view_token = ? AND status = 'done'", [$token]) : null;
    } catch (PDOException $e) {
        return null;
    }
}

/** Item-Metadaten wie bei einem echten Ausdruck. */
function forgery_item_metadata(array $f): array
{
    set_faction_context((int) $f['faction_id']);
    $t = doc_type($f['type']);
    $p = document_person_snapshot(json_decode((string) $f['patient_snapshot'], true) ?: null, json_decode((string) $f['data'], true) ?: []) ?? [];
    $who = ($p['last_name'] ?? '') !== '' ? trim(($p['first_name'] ?? '') !== '' ? mb_substr((string) $p['first_name'], 0, 1) . '. ' . $p['last_name'] : (string) $p['last_name']) : '';
    return ['label' => ($t['short'] ?? 'Dokument') . ($who !== '' ? ' – ' . $who : ''), 'description' => $f['number'] . ' · ' . fmt_date($f['done_at']) . ' · ' . org('org_short'),
        'sams_token' => $f['view_token'], 'sams_variant' => '', 'sams_number' => $f['number'], 'sams_type' => $f['type']];
}

/** Echtheitsprüfung eines unbekannten Codes: still mitzählen, ob es eine bekannte Fälschung ist (nur für die Administration). */
function forgery_note_check(string $code): void
{
    try {
        q('UPDATE forgeries SET checked_count = checked_count + 1, last_checked_at = ? WHERE verify_code = ?', [now(), $code]);
    } catch (PDOException $e) {
        // vor der Migration
    }
}

/** Meldung an die Glocke aller Polizeibehörden. Gibt die Zahl der Benachrichtigten zurück. */
function police_tip(string $text, string $page = 'wanted'): int
{
    $n = 0;
    foreach (factions() as $f) {
        if (($f['kind'] ?? '') !== 'police') {
            continue;
        }
        $prev = fid();
        set_faction_context((int) $f['id']);
        notify_users_with('wanted.view', 'wanted', $text, url($page), function ($u) use ($f, &$n) {
            $ok = (int) $u['faction_id'] === (int) $f['id'];
            $n += $ok ? 1 : 0;
            return $ok;
        });
        set_faction_context($prev);
    }
    return $n;
}

/** Anonymer Hinweis an die Polizei (Alarm-Risiko an der Werkstatt). */
function forgery_alert(string $street): int
{
    return police_tip('Anonymer Hinweis: verdächtige Druckaktivität' . ($street !== '' ? ' in der Nähe von ' . mb_substr($street, 0, 80) : ''));
}

// --------------------------------------------- Andockstelle für fremde Skripte (Aufrufe forgery_* in integrations.php)
//
// Ein Crime-Skript bringt seine eigenen Hürden mit (Ort, Material, Minispiel). Hier gelten weiter der Hauptschalter, die
// Stufe der Dokumentart („nicht fälschbar“ bleibt gesperrt) und die Qualitätsgrenzen der Stufe.

/** Stufen und fälschbare Dokumentarten; mit type zusätzlich die auszufüllenden Felder. */
function integration_do_forgery_options(array $in, ?array $integ, ?array $actor): array
{
    if (!forgery_enabled()) {
        return ['ok' => true, 'enabled' => false, 'levels' => [], 'types' => []];
    }
    $map = forgery_type_levels();
    $only = int_in($in, 'faction') !== '' || int_in($in, 'faction_id') !== '' ? integration_faction($in, $integ, $actor) : null;
    $ids = $only ? [(int) $only['id']] : integration_faction_ids($integ);
    $level = int_in($in, 'level');
    $types = [];
    foreach ($ids as $id) {
        set_faction_context($id);
        foreach (document_types($id) as $key => $t) {
            if (isset($map[$key]) && ($level === '' || $map[$key] === $level)) {
                $types[$key] ??= ['type' => (string) $key, 'title' => $t['title'], 'level' => $map[$key], 'factions' => []];
                $types[$key]['factions'][] = $id;
            }
        }
    }
    $out = ['ok' => true, 'enabled' => true, 'levels' => array_map(fn($k, $l) => ['key' => $k] + array_replace($l, ['original' => $l['original'] > 0, 'originals' => $l['original'], 'materials' => forgery_materials($l['materials'])]),
        array_keys(forgery_levels()), forgery_levels())];
    if (($key = int_in($in, 'type', 64)) === '') {
        return $out + ['types' => array_values($types)];
    }
    if (!isset($types[$key])) {
        return ['ok' => false, 'error' => 'Diese Dokumentart ist nicht fälschbar.'];
    }
    set_faction_context($types[$key]['factions'][0]);
    $t = id_access_form(doc_type($key));
    return $out + ['types' => [$types[$key]]] + forgery_field_info($t);
}

/** Was muss man für diese Dokumentart angeben? (Person/Inhaber und Felder, für Skripte) */
function forgery_field_info(array $t): array
{
    return ['needs' => ['person' => forgery_has_person($t) ? (string) (($t['patient'] ?? '') ?: 'optional') : 'none', 'holder' => forgery_has_holder($t)],
        'fields' => array_values(array_map(fn($fl) => array_filter(['name' => $fl['name'], 'label' => $fl['label'] ?? $fl['name'], 'type' => $fl['type'], 'required' => !empty($fl['required']),
            'options' => $fl['options'] ?? null, 'columns' => isset($fl['columns']) ? array_map(fn($c) => $c['label'] ?? '', $fl['columns']) : null], fn($v) => $v !== null),
            array_filter(forgery_fields($t), fn($fl) => isset($fl['name']))))];
}

/** Gemeinsame Prüfung: Qualität, Höchst-/Mindestwerte der Stufe, auf Wunsch echte Originale. Gibt [erlaubte Arten, Qualität, Fehler] zurück. */
function forgery_script_types(array $in, array $types, array $map): array
{
    $levels = forgery_levels();
    $quality = is_numeric($in['quality'] ?? null) ? max(0, min(100, (int) $in['quality'])) : 100;
    $types = array_values(array_filter($types, fn($t) => $quality >= $levels[$map[$t]]['min_quality']));
    if (!$types) {
        return [[], $quality, 'Der Druck ist misslungen – die Qualität reicht für diese Dokumentart nicht.'];
    }
    if (is_array($in['originals'] ?? null)) {
        $have = forgery_genuine_counts($in['originals']);
        $missing = fn(string $t) => $levels[$map[$t]]['original'] - ($have[$t] ?? 0);
        $ready = array_values(array_filter($types, fn($t) => $missing($t) <= 0));
        if (!$ready) {
            usort($types, fn($a, $b) => $missing($a) <=> $missing($b));
            return [[], $quality, forgery_original_error($levels[$map[$types[0]]]['original'], $have[$types[0]] ?? 0)];
        }
        $types = $ready;
    }
    return [$types, $quality, ''];
}

/** Fertige Fälschung anlegen, ohne dass jemand den Fälscherrechner bedient. */
function integration_do_forgery_create(array $in, ?array $integ, ?array $actor): array
{
    if (!forgery_enabled()) {
        return ['ok' => false, 'error' => 'Fälschungen sind ausgeschaltet.'];
    }
    $key = int_in($in, 'type', 64);
    $map = forgery_type_levels();
    if (!isset($map[$key])) {
        return ['ok' => false, 'error' => $key === '' ? 'type angeben (siehe forgery_options)' : 'Diese Dokumentart ist nicht fälschbar.'];
    }
    // Behörde: angegeben oder eindeutig, weil nur eine diese Dokumentart führt
    if (int_in($in, 'faction') !== '' || int_in($in, 'faction_id') !== '') {
        $f = integration_faction($in, $integ, $actor);
        if (!$f || !isset(document_types((int) $f['id'])[$key])) {
            return ['ok' => false, 'error' => 'Fraktion nicht gefunden, nicht freigegeben oder ohne diese Dokumentart.'];
        }
    } else {
        $own = array_values(array_filter(integration_faction_ids($integ), fn($id) => isset(document_types($id)[$key])));
        if (count($own) !== 1) {
            return ['ok' => false, 'error' => $own ? 'Mehrere Behörden stellen dieses Dokument aus – faction angeben.' : 'Keine freigegebene Behörde stellt dieses Dokument aus.',
                'factions' => array_map(fn($id) => integration_faction_info(faction_by_id($id)), $own)];
        }
        $f = faction_by_id($own[0]);
    }
    [$types, $quality, $problem] = forgery_script_types($in, [$key], $map);
    if ($problem !== '') {
        return ['ok' => false, 'error' => $problem];
    }
    set_faction_context((int) $f['id']);
    if (is_array($in['person'] ?? null)) {
        // Spielerdaten in ESX-Schreibweise annehmen (Geburtsdatum TT/MM/JJJJ, Geschlecht m/f)
        $norm = game_player_fields(['sex' => $in['person']['sex'] ?? ($in['person']['gender'] ?? '')] + array_filter($in['person'], 'is_scalar'));
        $in['person'] = array_filter($norm, fn($v) => $v !== '') + $in['person'];
    }
    $open = forgery_open($types, $quality, ['source' => forgery_source($integ, $actor), 'license' => int_in($in, 'license'), 'player' => int_in($in, 'player')]);
    [$row, $errors] = forgery_fill(one('SELECT * FROM forgeries WHERE id = ?', [$open['id']]), (int) $f['id'], $key, $in);
    if ($errors) {
        q('DELETE FROM forgeries WHERE id = ?', [$open['id']]);
        return ['ok' => false, 'error' => $errors[0], 'errors' => $errors];
    }
    return forgery_script_result(forgery_finish($row));
}

/** Fälscherrechner für einen Spieler öffnen: Das Skript bringt Ort und Minispiel mit, der Spieler füllt das Dokument selbst aus. */
function integration_do_forgery_session(array $in, ?array $integ, ?array $actor): array
{
    if (!forgery_enabled()) {
        return ['ok' => false, 'error' => 'Fälschungen sind ausgeschaltet.'];
    }
    $map = forgery_type_levels();
    $want = is_array($in['types'] ?? null) ? array_filter($in['types'], 'is_string') : (int_in($in, 'type', 64) !== '' ? [int_in($in, 'type', 64)] : array_keys($map));
    $level = int_in($in, 'level');
    $ids = integration_faction_ids($integ);
    $types = array_values(array_filter(array_map('strval', $want), fn($t) => isset($map[$t]) && ($level === '' || $map[$t] === $level)
        && array_filter($ids, fn($id) => isset(document_types($id)[$t]))));
    if (!$types) {
        return ['ok' => false, 'error' => 'Keine fälschbare Dokumentart in dieser Auswahl.'];
    }
    // bench: Der Spieler stellt das Dokument selbst an der Werkbank her, eine mitgegebene Qualität zählt dann nicht
    $bench = !empty($in['bench']);
    [$types, $quality, $problem] = forgery_script_types($bench ? ['quality' => 100] + $in : $in, $types, $map);
    return $problem !== '' ? ['ok' => false, 'error' => $problem]
        : forgery_open($types, $quality, ['source' => forgery_source($integ, $actor), 'license' => int_in($in, 'license'), 'player' => int_in($in, 'player')]
            + ($bench ? ['level' => $level] + forgery_bench_meta('', is_array($in['originals'] ?? null) ? $in['originals'] : [], int_in($in, 'character')) : [])) + ['types' => $types];
}

/** Erfahrung einer Spielfigur (Kennung in character, sonst license). */
function integration_do_forgery_skill(array $in, ?array $integ, ?array $actor): array
{
    $key = forgery_skill_key(int_in($in, 'character'), int_in($in, 'license'));
    return $key === '' ? ['ok' => false, 'error' => 'character oder license angeben'] : ['ok' => true, 'skill' => forgery_skill($key), 'ranks' => array_map(fn($r) => ['name' => $r[0], 'points' => $r[1]], FORGERY_RANKS)];
}

/** Ist die Sitzung gedruckt? Dann Item-Daten und Eckdaten. */
function integration_do_forgery_result(array $in, ?array $integ, ?array $actor): array
{
    $f = forgery_by_session(int_in($in, 'session', 64), false);
    if (!$f || (string) ($f['source'] ?? '') !== forgery_source($integ, $actor)) {
        return ['ok' => false, 'error' => 'Sitzung nicht gefunden.'];
    }
    return $f['status'] === 'done' ? ['done' => true] + forgery_script_result($f) : ['ok' => true, 'done' => false, 'failed' => $f['status'] === 'failed', 'expired' => $f['expires_at'] < now()];
}

/** Herkunft für die Übersicht der Administration (nie im Zugriffsprotokoll – dort läse die Polizei mit). */
function forgery_source(?array $integ, ?array $actor): string
{
    return $integ ? 'Schnittstelle „' . $integ['name'] . '“' : 'Skript im Spiel';
}

function forgery_script_result(array $f): array
{
    set_faction_context((int) $f['faction_id']);
    return ['ok' => true] + forgery_info($f) + ['url' => document_view_url($f['view_token'], ''), 'item' => 'sams_document', 'metadata' => forgery_item_metadata($f)];
}
