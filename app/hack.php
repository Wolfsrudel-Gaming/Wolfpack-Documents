<?php
declare(strict_types=1);
defined('SAMS_ROOT') || exit;

/**
 * Systemeinbruch im Spiel. An einem geheimen Hacking-PC überwindet ein Spieler die Sicherheitsstufen des Behördennetzes
 * (public/hack.php) und kann sich danach kurz umsehen, Dokumente und Akteneinträge anlegen oder löschen.
 *
 * Es ist ein Spiel im Spiel: Kein echter Zugang, kein Konto, keine Rechte. Alles läuft über diese Datei und nur mit
 * einem einmaligen Sitzungsschlüssel aus der Resource.
 *
 * - Was eingeschleust wird, ist ECHT: Zeile in documents mit fortlaufender Nummer und Prüfcode, Echtheitsprüfung gültig.
 *   Aussteller ist ein echtes Mitglied der Behörde, das davon nichts weiß.
 * - Es geschieht still (silently()): kein Eintrag im Zugriffsprotokoll, keine Meldung, kein Discord, keine Schnittstelle.
 * - Im Spiel bleiben Spuren zurück, die die Justiz auswertet und an die Polizei weitergibt (app/forensics.php). Wer gut ist,
 *   verwischt oder verschleiert sie. Außerdem fallen Lücken in den Nummern auf und dass der Aussteller von nichts weiß.
 * - Das interne Protokoll (hack_log) hält jeden Schritt fest. Nur der Hauptadministrator sieht es und kann alles rückgängig machen.
 */

/**
 * Schwierigkeit: rate = Rückverfolgung in % je Minute, miss = % je Fehler, rounds/rules/packets = Firewall, code/symbols/tries =
 * Zugangscode, size/buffer = Speicherabbild (buffer = Puffer über der kürzesten Lösung), nodes/states/spare = Zertifikatskette.
 */
const HACK_LEVELS = [
    'hard' => ['name' => 'schwer', 'rate' => 5.0, 'miss' => 8, 'rounds' => 2, 'rules' => 6, 'packets' => 8, 'code' => 4, 'symbols' => 8, 'tries' => 8, 'size' => 5, 'spare_buffer' => 2, 'nodes' => 5, 'states' => 3, 'spare' => 3],
    'veryhard' => ['name' => 'sehr schwer', 'rate' => 6.0, 'miss' => 10, 'rounds' => 3, 'rules' => 8, 'packets' => 10, 'code' => 5, 'symbols' => 10, 'tries' => 9, 'size' => 6, 'spare_buffer' => 1, 'nodes' => 6, 'states' => 4, 'spare' => 2],
    'extreme' => ['name' => 'extrem', 'rate' => 7.0, 'miss' => 12, 'rounds' => 3, 'rules' => 10, 'packets' => 12, 'code' => 6, 'symbols' => 10, 'tries' => 10, 'size' => 7, 'spare_buffer' => 1, 'nodes' => 7, 'states' => 4, 'spare' => 1],
];

const HACK_STAGES = [1 => 'Firewall', 2 => 'Zugangscode', 3 => 'Speicherabbild', 4 => 'Zertifikatskette'];

const HACK_DEFAULTS = ['level' => 'extreme', 'items' => 'hack_usb:1, hack_decoder:1', 'badge' => 1, 'cooldown' => 24, 'global_cooldown' => 6, 'min_police' => 0, 'alarm_at' => 50,
    'access_minutes' => 5, 'max_changes' => 2, 'read' => 1, 'create' => 1, 'delete' => 1, 'confidential' => 0, 'backdate' => 30, 'print' => 1, 'traces' => 1, 'wipe' => 1, 'trace_delay' => 30,
    'blocked_types' => ['rechnung', 'todesbescheinigung'], 'blocked_factions' => []];

/** Rückverfolgung je Schritt im System (%). Dasselbe noch einmal ansehen kostet nichts. */
const HACK_COSTS = ['search' => 3, 'staff' => 3, 'view_record' => 4, 'view_document' => 4, 'create_document' => 15, 'create_entry' => 10, 'delete_document' => 15, 'delete_entry' => 10];

const HACK_STATUS = ['session' => ['blue', 'läuft'], 'access' => ['red', 'im System'], 'done' => ['orange', 'beendet, war im System'], 'traced' => ['green', 'zurückverfolgt'], 'aborted' => ['grey', 'abgebrochen'], 'expired' => ['grey', 'abgelaufen'], 'script' => ['orange', 'über ein Skript']];

const HACK_ACTIONS = ['start' => 'Verbindung aufgebaut', 'target' => 'Ziel gewählt', 'stage' => 'Stufe überwunden', 'miss' => 'Fehlversuch', 'alarm' => 'Alarm an die Polizei', 'access' => 'Im System', 'end' => 'Verbindung beendet',
    'search' => 'Gesucht', 'staff' => 'Personalliste gelesen', 'view_record' => 'Akte gelesen', 'view_document' => 'Dokument gelesen', 'create_record' => 'Akte angelegt', 'create_document' => 'Dokument eingeschleust',
    'create_entry' => 'Akteneintrag eingeschleust', 'delete_document' => 'Dokument gelöscht', 'delete_entry' => 'Akteneintrag gelöscht', 'wipe' => 'Spur verwischt', 'mask' => 'Spur verschleiert', 'settings' => 'Einstellungen geändert'];

/** Schritte, die der Hauptadministrator rückgängig machen kann. */
const HACK_UNDO = ['create_document', 'create_entry', 'create_record', 'delete_document', 'delete_entry'];

// ------------------------------------------------------------ Einstellungen

function hack_enabled(): bool
{
    return setting('hack_enabled', '0') === '1';
}

function hack_settings_clean(array $raw, array $base = HACK_DEFAULTS): array
{
    $int = fn(string $k, int $min, int $max) => max($min, min($max, (int) (is_numeric($raw[$k] ?? null) ? $raw[$k] : $base[$k])));
    $list = fn(string $k) => array_values(array_unique(array_map('strval', array_filter(is_array($raw[$k] ?? null) ? $raw[$k] : $base[$k], 'is_scalar'))));
    return ['level' => isset(HACK_LEVELS[$raw['level'] ?? '']) ? $raw['level'] : $base['level'],
        'items' => implode(', ', array_map(fn($m) => $m['item'] . ':' . $m['count'], forgery_materials(is_string($raw['items'] ?? null) ? $raw['items'] : $base['items']))),
        'badge' => $int('badge', 0, 1), 'cooldown' => $int('cooldown', 0, 720), 'global_cooldown' => $int('global_cooldown', 0, 720), 'min_police' => $int('min_police', 0, 50), 'alarm_at' => $int('alarm_at', 0, 100),
        'access_minutes' => $int('access_minutes', 1, 30), 'max_changes' => $int('max_changes', 0, 20), 'read' => $int('read', 0, 1), 'create' => $int('create', 0, 1), 'delete' => $int('delete', 0, 1),
        'confidential' => $int('confidential', 0, 1), 'backdate' => $int('backdate', 0, 3650), 'print' => $int('print', 0, 1), 'traces' => $int('traces', 0, 1), 'wipe' => $int('wipe', 0, 1), 'trace_delay' => $int('trace_delay', 0, 10080), 'blocked_types' => $list('blocked_types'), 'blocked_factions' => array_map('intval', $list('blocked_factions'))];
}

function hack_settings(): array
{
    return hack_settings_clean(json_decode((string) setting('hack_config', ''), true) ?: []);
}

/** Einstellungen für die Resource (nur Hacking-PCs des anfragenden Servers). */
function hack_config(): array
{
    if (!hack_enabled()) {
        return ['enabled' => false];
    }
    $srv = game_server_id();
    try {
        $sites = all('SELECT id, x, y, z, heading, prop_model FROM hack_sites WHERE active = 1' . ($srv ? ' AND (server_id = ' . $srv . ' OR server_id IS NULL)' : '') . ' ORDER BY id');
    } catch (PDOException $e) {
        $sites = [];
    }
    $c = hack_settings();
    return ['enabled' => true, 'items' => forgery_materials($c['items']), 'badge' => $c['badge'] === 1,
        'sites' => array_map(fn($s) => ['id' => (int) $s['id'], 'x' => (float) $s['x'], 'y' => (float) $s['y'], 'z' => (float) $s['z'], 'heading' => (float) $s['heading'], 'prop' => (string) $s['prop_model']], $sites)];
}

/** Angreifbare Behörden (Kanzleien hängen nicht am Behördennetz). */
function hack_faction_ids(): array
{
    return array_values(array_diff(array_map(fn($f) => (int) $f['id'], array_filter(factions(), fn($f) => ($f['kind'] ?? '') !== 'law')), hack_settings()['blocked_factions']));
}

/** Dokumentarten, die in dieser Behörde angelegt und gelöscht werden können. */
function hack_types(int $factionId): array
{
    return array_filter(array_diff_key(document_types($factionId), array_flip(hack_settings()['blocked_types'])), fn($t) => empty($t['hidden']));
}

// --------------------------------------------------------- internes Protokoll

/** Schritt festhalten. $x: faction_id, object_type, object_id, record_id, label, number, verify_code, issuer_id, details, backup (Array). */
function hack_log(?int $hackId, string $action, array $x = []): int
{
    $cut = fn(string $k, int $n) => mb_substr((string) ($x[$k] ?? ''), 0, $n);
    if ($hackId && ($h = hack_by_id($hackId))) {
        hack_trace_step($h, $action, $x);
    }
    return insert('hack_log', ['hack_id' => $hackId, 'action' => $action, 'faction_id' => $x['faction_id'] ?? null, 'object_type' => $cut('object_type', 32), 'object_id' => $x['object_id'] ?? null,
        'label' => $cut('label', 190), 'number' => $cut('number', 64), 'verify_code' => $cut('verify_code', 16), 'issuer_id' => $x['issuer_id'] ?? null, 'details' => $cut('details', 20000),
        'backup' => isset($x['backup']) ? json_encode($x['backup'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null, 'created_at' => now()]);
}

/** Wurde dieses Dokument eingeschleust? Protokollzeile (nur für den Hauptadministrator anzeigen!). */
function hack_origin(string $objectType, int $objectId): ?array
{
    try {
        return one("SELECT l.*, h.player, h.license FROM hack_log l LEFT JOIN hacks h ON h.id = l.hack_id WHERE l.object_type = ? AND l.object_id = ? AND l.action LIKE 'create_%' AND l.undone_at IS NULL ORDER BY l.id DESC LIMIT 1", [$objectType, $objectId]);
    } catch (PDOException $e) {
        return null; // vor der Migration
    }
}

/** Höchste Nummer eines nicht mehr vorhandenen Dokuments: wird nicht neu vergeben (Lücke bleibt, Wiederherstellen geht). */
function hack_reserved_number(string $base): int
{
    try {
        $n = 0;
        foreach (all("SELECT number FROM hack_log WHERE object_type = 'document' AND number LIKE ? AND faction_id = ?", [$base . '%', fid()]) as $r) {
            $n = max($n, (int) substr((string) $r['number'], strlen($base)));
        }
        return $n;
    } catch (PDOException $e) {
        return 0;
    }
}

// ------------------------------------------------------------------ Sitzung

/** Dienstausweise unter den Dokument-Items: Behörde => Dokument-ID. Nur echte, gültige und nicht selbst eingeschleuste öffnen ihre Behörde. */
function hack_badge_factions(array $tokens): array
{
    $tokens = array_slice(array_values(array_filter(array_map(fn($t) => is_scalar($t) ? (string) $t : '', $tokens), fn($t) => strlen($t) >= 32)), 0, 50);
    if (!$tokens) {
        return [];
    }
    $out = [];
    foreach (all("SELECT id, faction_id, valid_until FROM documents WHERE type = 'dienstausweis' AND status = 'valid' AND view_token IN (" . implode(',', array_fill(0, count($tokens), '?')) . ')', $tokens) as $d) {
        if ((string) $d['valid_until'] === '' || $d['valid_until'] >= date('Y-m-d')) {
            hack_origin('document', (int) $d['id']) || $out[(int) $d['faction_id']] ??= (int) $d['id'];
        }
    }
    return $out;
}

/** Warum geht es gerade nicht? ('' = geht) */
function hack_problem(string $license): string
{
    $c = hack_settings();
    $wait = function (string $sql, array $p, int $hours): int {
        $last = $hours > 0 ? scalar($sql, $p) : null;
        return $last ? (int) ceil((strtotime((string) $last) + $hours * 3600 - time()) / 60) : 0;
    };
    $text = fn(int $min) => $min > 90 ? (int) ceil($min / 60) . ' Stunden' : $min . ' Minuten';
    if ($license !== '' && ($m = $wait("SELECT MAX(created_at) FROM hacks WHERE license = ? AND stage > 0 AND status <> 'script'", [$license], $c['cooldown'])) > 0) {
        return 'Deine Signatur steht noch auf der Sperrliste. Versuch es in ' . $text($m) . ' wieder.';
    }
    if (($m = $wait("SELECT MAX(access_at) FROM hacks WHERE status <> 'script'", [], $c['global_cooldown'])) > 0) {
        return 'Das Behördennetz ist nach einem Einbruch abgeriegelt. Versuch es in ' . $text($m) . ' wieder.';
    }
    if ($c['min_police'] > 0) {
        $n = 0;
        foreach (factions() as $f) {
            if (($f['kind'] ?? '') === 'police') {
                $prev = fid();
                set_faction_context((int) $f['id']);
                $n += count(duty_on_now());
                set_faction_context($prev);
            }
        }
        if ($n < $c['min_police']) {
            return 'Gerade ist zu wenig Verkehr im Netz, du würdest sofort auffallen.';
        }
    }
    return '';
}

/** Hacking-PC im Spiel: Sitzung beginnen (die Resource hat Standort und Gegenstände geprüft). $tokens: Ansichts-Schlüssel der Dokument-Items. */
function hack_start(int $siteId, array $tokens, string $license, string $player, string $street = ''): array
{
    if (!hack_enabled() || !one('SELECT id FROM hack_sites WHERE id = ? AND active = 1', [$siteId])) {
        return ['ok' => false, 'error' => 'Keine Verbindung.'];
    }
    return hack_begin($tokens, hack_faction_ids(), ['site_id' => $siteId, 'license' => $license, 'player' => $player, 'street' => $street]);
}

/** Gemeinsame Prüfung für Hacking-PC und Andockstelle. $ids: angreifbare Behörden; $check: Abklingzeit, Polizei und Ausweis prüfen. */
function hack_begin(array $tokens, array $ids, array $meta, bool $check = true, string $level = ''): array
{
    $c = hack_settings();
    if ($check && ($problem = hack_problem(mb_substr((string) ($meta['license'] ?? ''), 0, 190))) !== '') {
        return ['ok' => false, 'error' => $problem];
    }
    if ($check && $c['badge'] === 1) {
        $badges = hack_badge_factions($tokens);
        $ids = array_values(array_intersect($ids, array_keys($badges)));
        if (!$ids) {
            return ['ok' => false, 'error' => 'Das Lesegerät verlangt einen echten, gültigen Dienstausweis der Behörde.'];
        }
    }
    if (!$ids) {
        return ['ok' => false, 'error' => 'Kein erreichbares Ziel.'];
    }
    $session = bin2hex(random_bytes(24));
    $cut = fn(string $k) => mb_substr((string) ($meta[$k] ?? ''), 0, 190);
    $id = insert('hacks', ['session_hash' => hash('sha256', $session), 'status' => 'session', 'targets' => json_encode((object) array_combine($ids, array_map(fn($i) => $badges[$i] ?? 0, $ids))), 'level' => isset(HACK_LEVELS[$level]) ? $level : $c['level'], 'max_changes' => $c['max_changes'],
        'site_id' => $meta['site_id'] ?? null, 'server_id' => game_server_id() ?: null, 'source' => $cut('source'), 'street' => $cut('street'), 'license' => $cut('license'), 'player' => $cut('player'), 'no_traces' => !empty($meta['no_traces']) ? 1 : 0,
        'created_at' => now(), 'expires_at' => date('Y-m-d H:i:s', time() + 45 * 60)]);
    hack_log($id, 'start', ['label' => $cut('street'), 'details' => 'Erreichbare Behörden: ' . implode(', ', array_map(fn($i) => faction_by_id($i)['name'] ?? $i, $ids))]);
    return ['ok' => true, 'id' => $id, 'session' => $session, 'url' => base_url() . '/hack.php?s=' . $session, 'origin' => preg_replace('#^(https?://[^/]+).*$#', '$1', base_url())];
}

function hack_by_id(int $id): ?array
{
    return one('SELECT * FROM hacks WHERE id = ?', [$id]);
}

/** Sitzung laden und auf den aktuellen Stand bringen (Zeit läuft auch ohne Klick weiter). */
function hack_by_session(string $session): ?array
{
    try {
        $h = strlen($session) >= 32 ? one('SELECT * FROM hacks WHERE session_hash = ?', [hash('sha256', $session)]) : null;
    } catch (PDOException $e) {
        return null; // vor der Migration
    }
    return $h ? hack_tick($h) : null;
}

function hack_open(array $h): bool
{
    return in_array($h['status'], ['session', 'access'], true);
}

/** Rückverfolgung jetzt (%): vor dem Ziel 0, auf den Stufen läuft sie mit der Zeit, im System zählen die Schritte. */
function hack_trace(array $h): float
{
    $t = (float) $h['trace'];
    if ($h['status'] === 'session' && (int) $h['stage'] > 0 && $h['trace_at']) {
        $t += HACK_LEVELS[$h['level']]['rate'] * max(0, time() - strtotime((string) $h['trace_at'])) / 60;
    }
    return min(100.0, $t);
}

/** Ändern nur, wenn seit dem Lesen niemand anders dran war (verhindert gleichzeitiges Durchprobieren). */
function hack_save(array $h, array $row): ?array
{
    $set = implode(', ', array_map(fn($k) => "$k = ?", array_keys($row)));
    $st = q("UPDATE hacks SET $set, rev = rev + 1 WHERE id = ? AND rev = ?", [...array_values($row), (int) $h['id'], (int) $h['rev']]);
    return $st->rowCount() === 1 ? hack_by_id((int) $h['id']) : null;
}

/** Zeitablauf, Alarm und Rauswurf bei 100 %. */
function hack_tick(array $h): array
{
    if (!hack_open($h)) {
        return $h;
    }
    if ($h['expires_at'] < now()) {
        return hack_end($h, $h['status'] === 'access' ? 'done' : 'expired');
    }
    $t = hack_trace($h);
    if ($t >= 100) {
        return hack_end($h, 'traced');
    }
    if ((int) $h['alarm'] === 0 && $h['faction_id'] && $t >= hack_settings()['alarm_at'] && ($n = hack_save($h, ['alarm' => 1]))) {
        hack_alarm($n, 1);
        return $n;
    }
    return $h;
}

function hack_end(array $h, string $status): array
{
    $n = hack_save($h, ['status' => $status, 'ended_at' => now(), 'trace' => hack_trace($h), 'state' => null] + ($status === 'traced' ? ['alarm' => 2] : []));
    if (!$n) {
        return hack_by_id((int) $h['id']);
    }
    if ($h['status'] === 'session' && (int) $h['mistakes'] > 0) {
        hack_trace_add($h, 'miss', (int) $h['mistakes'] . ' abgewiesene Anmeldungen');
    }
    hack_log((int) $h['id'], 'end', ['faction_id' => $h['faction_id'], 'label' => HACK_STATUS[$status][1], 'details' => 'Rückverfolgung ' . round((float) $n['trace']) . ' %']);
    if ($status === 'traced') {
        hack_alarm($n, 2);
    }
    if ($h['faction_id']) {
        forensics_close($n);
        integration_event('hack.finished', hack_info($n), (int) $h['faction_id']);
    }
    return hack_by_id((int) $h['id']);
}

/** 1 = Angriff bemerkt (ungefähr), 2 = Anschluss ermittelt. */
function hack_alarm(array $h, int $level): void
{
    $area = $h['street'] !== '' ? $h['street'] : 'unbekannt';
    $target = $level === 2 && $h['faction_id'] ? ' auf ' . (faction_by_id((int) $h['faction_id'])['name'] ?? '') : '';
    $n = police_tip($level === 2 ? 'Cyber-Angriff' . $target . ' zurückverfolgt: Anschluss ' . $area : 'Cyber-Angriff auf ein Behördennetz, Rückverfolgung läuft. Bereich: ' . $area, '🖥');
    hack_trace_add($h, $level === 2 ? 'locate' : 'alarm', $level === 2 ? 'Anschluss ermittelt: Netzknoten ' . forensics_node('site:' . ($h['site_id'] ?: $h['street'] . $h['source'])) . ', ' . $area : 'Angriff erkannt, Rückverfolgung eingeleitet', true);
    hack_log((int) $h['id'], 'alarm', ['faction_id' => $h['faction_id'], 'label' => $level === 2 ? 'Anschluss ermittelt' : 'Angriff bemerkt', 'details' => $n . ' Polizistinnen und Polizisten benachrichtigt']);
    integration_event('hack.alarm', ['level' => $level, 'street' => $h['street']] + hack_info($h), $h['faction_id'] ? (int) $h['faction_id'] : null);
}

/** Eckdaten für Skripte. */
function hack_info(array $h): array
{
    return ['id' => (int) $h['id'], 'status' => $h['status'], 'faction_id' => (int) $h['faction_id'], 'stage' => (int) $h['stage'], 'trace' => (int) round(hack_trace($h)), 'alarm' => (int) $h['alarm'],
        'changes' => (int) $h['changes'], 'site_id' => (int) $h['site_id'], 'license' => (string) $h['license'], 'player' => (string) $h['player'], 'source' => (string) $h['source'] !== '' ? 'script' : 'pc'];
}

// --------------------------------------------------------- Sicherheitsstufen
//
// Jede Aufgabe entsteht hier und wird hier geprüft; die Lösung verlässt den Server nie. Aufgaben 3 und 4 sind so gebaut, dass es immer
// eine Lösung gibt.

/** Ziel wählen: Ab hier läuft die Rückverfolgung. */
function hack_target(array $h, int $factionId): array
{
    $targets = json_decode((string) $h['targets'], true) ?: [];
    if ($h['status'] !== 'session' || (int) $h['stage'] !== 0 || !isset($targets[$factionId])) {
        return $h;
    }
    $n = hack_save($h, ['faction_id' => $factionId, 'stage' => 1, 'round' => 1, 'trace' => 0, 'trace_at' => now(), 'state' => json_encode(hack_puzzle(1, HACK_LEVELS[$h['level']]))]);
    if ($n) {
        hack_log((int) $h['id'], 'target', ['faction_id' => $factionId, 'label' => faction_by_id($factionId)['name'] ?? '']);
        hack_trace_connect($n, (int) $targets[$factionId]);
    }
    return $n ?? hack_by_id((int) $h['id']);
}

function hack_puzzle(int $stage, array $l): array
{
    return match ($stage) {
        1 => hack_puzzle_firewall($l['rules'], $l['packets']),
        2 => hack_puzzle_code($l['code'], $l['symbols']),
        3 => hack_puzzle_matrix($l['size'], $l['spare_buffer']),
        default => hack_puzzle_chain($l['nodes'], $l['states'], $l['spare']),
    };
}

const HACK_ZONES = ['INTERN', 'BEHÖRDE', 'VPN', 'WARTUNG', 'GAST', 'EXTERN'];
const HACK_PORTS = [22, 53, 80, 443, 636, 1433, 3389, 8443];

/** Erste passende Regel entscheidet; ohne Treffer wird abgewiesen. */
function hack_firewall_passes(array $rules, array $p): bool
{
    foreach ($rules as $r) {
        if (($r['zone'] === '*' || $r['zone'] === $p['zone']) && ($r['proto'] === '*' || $r['proto'] === $p['proto']) && (!$r['ports'] || in_array($p['port'], $r['ports'], true)) && ($r['signed'] === null || $r['signed'] === $p['signed'])) {
            return $r['allow'];
        }
    }
    return false;
}

/** Regelwerk und Pakete, von denen genau eines durchkommt. */
function hack_puzzle_firewall(int $rules, int $packets): array
{
    $pick = fn(array $a) => $a[random_int(0, count($a) - 1)];
    $packet = fn() => ['zone' => $pick(HACK_ZONES), 'proto' => $pick(['TCP', 'UDP']), 'port' => $pick(HACK_PORTS), 'signed' => random_int(0, 1) === 1];
    do {
        $set = [];
        for ($i = 0; $i < $rules; $i++) {
            $ports = HACK_PORTS;
            shuffle($ports);
            $ports = array_slice($ports, 0, random_int(0, 3));
            sort($ports);
            $set[] = ['allow' => $i >= 2 && random_int(1, 100) <= 45, 'zone' => random_int(1, 100) <= 30 ? '*' : $pick(HACK_ZONES), 'proto' => $pick(['*', 'TCP', 'UDP']), 'ports' => $ports, 'signed' => $pick([null, null, true, false])];
        }
        $pass = null;
        $deny = [];
        for ($i = 0; $i < 600 && (!$pass || count($deny) < $packets - 1); $i++) {
            $p = $packet();
            if (hack_firewall_passes($set, $p)) {
                $pass ??= $p;
            } elseif (!in_array($p, $deny, true) && count($deny) < $packets - 1) {
                // Nur Pakete, die mindestens eine Erlaubt-Regel knapp verfehlen oder von einer früheren Regel gestoppt werden
                $deny[] = $p;
            }
        }
    } while (!$pass || count($deny) < $packets - 1);
    $pos = random_int(0, $packets - 1);
    array_splice($deny, $pos, 0, [$pass]);
    return ['rules' => $set, 'packets' => $deny, 'answer' => $pos];
}

/** Zugangscode: Treffer an richtiger Stelle und richtige Zeichen an falscher Stelle. */
function hack_puzzle_code(int $length, int $symbols): array
{
    $abc = substr('0123456789ABCDEF', 0, $symbols);
    $code = '';
    for ($i = 0; $i < $length; $i++) {
        $code .= $abc[random_int(0, $symbols - 1)];
    }
    return ['answer' => $code, 'symbols' => $abc, 'tries' => []];
}

/** @return array{0:int,1:int} [richtige Stelle, falsche Stelle] */
function hack_code_score(string $code, string $guess): array
{
    $exact = $common = 0;
    for ($i = 0; $i < strlen($code); $i++) {
        $exact += ($guess[$i] ?? '') === $code[$i] ? 1 : 0;
    }
    foreach (count_chars($code, 1) as $c => $n) {
        $common += min($n, substr_count($guess, chr($c)));
    }
    return [$exact, $common - $exact];
}

const HACK_BYTES = ['1C', '55', '7A', 'BD', 'E9', 'FF'];

/** Speicherabbild: abwechselnd Zeile und Spalte; drei Signaturen müssen in den Puffer. Der Weg wird zuerst gelegt, dann der Rest gefüllt. */
function hack_puzzle_matrix(int $n, int $spare): array
{
    $grid = [];
    for ($i = 0; $i < $n * $n; $i++) {
        $grid[] = HACK_BYTES[random_int(0, count(HACK_BYTES) - 1)];
    }
    $length = $n >= 6 ? 7 : 6;
    do {
        $path = [];
        $line = 0; // erste Wahl in der obersten Zeile
        for ($i = 0; $i < $length; $i++) {
            $free = array_values(array_filter(range(0, $n - 1), fn($k) => !in_array($i % 2 === 0 ? $line * $n + $k : $k * $n + $line, $path, true)));
            if (!$free) {
                break;
            }
            $k = $free[random_int(0, count($free) - 1)];
            $path[] = $i % 2 === 0 ? $line * $n + $k : $k * $n + $line;
            $line = $k;
        }
        $bytes = array_map(fn($c) => $grid[$c], $path);
        $goals = $length === 7 ? [array_slice($bytes, 0, 3), array_slice($bytes, 2, 3), array_slice($bytes, 3, 4)] : [array_slice($bytes, 0, 3), array_slice($bytes, 2, 4)];
    } while (count($path) < $length || count(array_unique(array_map(fn($g) => implode(' ', $g), $goals))) < count($goals));
    shuffle($goals);
    return ['size' => $n, 'grid' => $grid, 'goals' => $goals, 'buffer' => $length + $spare, 'answer' => $path];
}

function hack_matrix_solved(array $s, array $path): bool
{
    $n = $s['size'];
    if (!$path || count($path) > $s['buffer'] || count(array_unique($path)) !== count($path)) {
        return false;
    }
    $line = 0;
    foreach ($path as $i => $cell) {
        if (!is_int($cell) || $cell < 0 || $cell >= $n * $n || ($i % 2 === 0 ? intdiv($cell, $n) : $cell % $n) !== $line) {
            return false;
        }
        $line = $i % 2 === 0 ? $cell % $n : intdiv($cell, $n);
    }
    $bytes = ' ' . implode(' ', array_map(fn($c) => $s['grid'][$c], $path)) . ' ';
    foreach ($s['goals'] as $g) {
        if (!str_contains($bytes, ' ' . implode(' ', $g) . ' ')) {
            return false;
        }
    }
    return true;
}

/**
 * Zertifikatskette: Jeder Klick dreht ein Zertifikat und alle, die davon abhängen, eine Stelle weiter; alle müssen auf 0. Die Abhängigkeiten
 * sind kreisfrei: Wer bei den Zertifikaten anfängt, auf die niemand mehr einwirkt, findet die einzige Lösung.
 */
function hack_puzzle_chain(int $nodes, int $states, int $spare): array
{
    do {
        $order = range(0, $nodes - 1);
        shuffle($order);
        $links = array_fill(0, $nodes, []);
        foreach ($order as $i => $node) {
            $later = array_slice($order, $i + 1);
            shuffle($later);
            $links[$node] = array_slice($later, 0, random_int(1, 3));
            sort($links[$node]);
        }
        $clicks = array_map(fn() => random_int(0, $states - 1), $order);
        $values = array_fill(0, $nodes, 0);
        foreach ($clicks as $node => $c) {
            foreach ([$node, ...$links[$node]] as $t) {
                $values[$t] = (($values[$t] - $c) % $states + $states) % $states;
            }
        }
    } while (array_sum($clicks) < $nodes + 1);
    return ['links' => $links, 'values' => $values, 'states' => $states, 'moves' => array_sum($clicks) + $spare, 'answer' => $clicks];
}

function hack_chain_solved(array $s, array $clicks): bool
{
    if (count($clicks) > $s['moves']) {
        return false;
    }
    $v = $s['values'];
    foreach ($clicks as $node) {
        if (!is_int($node) || !isset($v[$node])) {
            return false;
        }
        foreach ([$node, ...$s['links'][$node]] as $t) {
            $v[$t] = ($v[$t] + 1) % $s['states'];
        }
    }
    return array_sum($v) === 0;
}

/** Aufgabe ohne Lösung (für die Anzeige). */
function hack_public_state(array $h): array
{
    return array_diff_key(json_decode((string) $h['state'], true) ?: [], ['answer' => 1]);
}

/** Antwort auf die aktuelle Stufe. Gibt [Sitzung, Meldung] zurück ('' = weiter). */
function hack_answer(array $h, string $answer): array
{
    if ($h['status'] !== 'session' || (int) $h['stage'] < 1) {
        return [$h, ''];
    }
    $l = HACK_LEVELS[$h['level']];
    $s = json_decode((string) $h['state'], true) ?: [];
    $stage = (int) $h['stage'];
    $ints = fn() => array_map('intval', array_filter(explode(',', $answer), fn($x) => preg_match('/^\d{1,3}$/', $x)));
    $trace = ['trace' => hack_trace($h), 'trace_at' => now()];
    if ($stage === 2) {
        $guess = strtoupper(preg_replace('/\s+/', '', $answer));
        if (strlen($guess) !== $l['code'] || strspn($guess, $s['symbols']) !== $l['code']) {
            return [$h, 'Der Code hat ' . $l['code'] . ' Zeichen aus ' . implode(' ', str_split($s['symbols'])) . '.'];
        }
        $s['tries'][] = [$guess, ...hack_code_score($s['answer'], $guess)];
        if ($guess !== $s['answer'] && count($s['tries']) < $l['tries']) {
            return [hack_save($h, $trace + ['state' => json_encode($s)]) ?? hack_by_id((int) $h['id']), ''];
        }
    }
    $ok = match ($stage) {
        1 => $answer !== '' && ctype_digit($answer) && (int) $answer === $s['answer'],
        2 => $guess === $s['answer'],
        3 => hack_matrix_solved($s, $ints()),
        default => hack_chain_solved($s, $ints()),
    };
    if (!$ok) {
        // Falsch: Rückverfolgung springt, die Aufgabe wird ausgetauscht (kein Ausprobieren)
        $n = hack_save($h, ['trace' => min(100, $trace['trace'] + $l['miss']), 'mistakes' => (int) $h['mistakes'] + 1, 'state' => json_encode(hack_puzzle($stage, $l))] + $trace);
        if ($n) {
            hack_log((int) $h['id'], 'miss', ['faction_id' => $h['faction_id'], 'label' => HACK_STAGES[$stage], 'details' => 'Rückverfolgung ' . round((float) $n['trace']) . ' %']);
        }
        return [hack_tick($n ?? hack_by_id((int) $h['id'])), $n ? ['', 'Paket verworfen. Das Regelwerk wurde gewechselt.', 'Zu viele Versuche. Der Code wurde geändert.', 'Signatur ungültig. Der Speicher wurde neu gewürfelt.', 'Kette ungültig. Die Zertifikate wurden neu ausgestellt.'][$stage] : ''];
    }
    if ($stage === 1 && (int) $h['round'] < $l['rounds']) {
        return [hack_save($h, ['round' => (int) $h['round'] + 1, 'state' => json_encode(hack_puzzle(1, $l))] + $trace) ?? hack_by_id((int) $h['id']), ''];
    }
    if ($stage < count(HACK_STAGES)) {
        $n = hack_save($h, ['stage' => $stage + 1, 'round' => 1, 'state' => json_encode(hack_puzzle($stage + 1, $l))] + $trace);
    } else {
        // Im System: Spuren halb verwischt, ab jetzt zählt jeder Schritt und die Uhr
        $n = hack_save($h, ['status' => 'access', 'stage' => $stage + 1, 'state' => null, 'trace' => round($trace['trace'] / 2, 1), 'trace_at' => now(), 'access_at' => now(),
            'expires_at' => date('Y-m-d H:i:s', time() + hack_settings()['access_minutes'] * 60)]);
    }
    if ($n) {
        hack_log((int) $h['id'], 'stage', ['faction_id' => $h['faction_id'], 'label' => HACK_STAGES[$stage], 'details' => 'Rückverfolgung ' . round($trace['trace']) . ' %, Fehlversuche ' . (int) $h['mistakes']]);
        if ($n['status'] === 'access') {
            hack_log((int) $h['id'], 'access', ['faction_id' => $h['faction_id'], 'label' => faction_by_id((int) $h['faction_id'])['name'] ?? '']);
            (int) $h['mistakes'] > 0 && hack_trace_add($h, 'miss', (int) $h['mistakes'] . ' abgewiesene Anmeldungen');
        }
    }
    return [$n ?? hack_by_id((int) $h['id']), ''];
}

// -------------------------------------------------------------- im System

/** Schritt im System: festhalten und Rückverfolgung erhöhen. Dasselbe noch einmal ansehen ist frei. */
function hack_step(array $h, string $action, array $x): array
{
    $seen = in_array($action, ['search', 'staff', 'view_record', 'view_document'], true)
        && one('SELECT id FROM hack_log WHERE hack_id = ? AND action = ? AND object_id ' . (isset($x['object_id']) ? '= ' . (int) $x['object_id'] : 'IS NULL') . ' AND label = ?', [$h['id'], $action, mb_substr((string) ($x['label'] ?? ''), 0, 190)]);
    if ($seen) {
        return $h;
    }
    if (!isset($x['logged'])) {
        hack_log((int) $h['id'], $action, ['faction_id' => $h['faction_id']] + $x);
    }
    $change = str_starts_with($action, 'create_') || str_starts_with($action, 'delete_');
    q('UPDATE hacks SET trace = trace + ?, changes = changes + ?, rev = rev + 1 WHERE id = ?', [HACK_COSTS[$action] ?? 0, $change ? 1 : 0, $h['id']]);
    return hack_tick(hack_by_id((int) $h['id']));
}

function hack_changes_left(array $h): int
{
    return max(0, (int) $h['max_changes'] - (int) $h['changes']);
}

/** Akten der Behörde suchen (Name, Bürger-ID, Aktennummer). */
function hack_find_records(string $term): array
{
    $words = array_slice(array_filter(preg_split('/\s+/', trim($term))), 0, 4);
    $where = $p = [];
    foreach ($words as $w) {
        $where[] = '(first_name LIKE ? OR last_name LIKE ? OR citizen_id LIKE ?)';
        array_push($p, like($w), like($w), like($w));
    }
    return $where ? all('SELECT * FROM patients WHERE merged_into IS NULL AND ' . fw() . ' AND ' . implode(' AND ', $where) . ' ORDER BY last_name, first_name LIMIT 25', $p) : [];
}

/** Dokumente der Behörde suchen (Nummer, Prüfcode, Name). */
function hack_find_documents(string $term): array
{
    $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $term));
    $words = array_slice(array_filter(preg_split('/\s+/', trim($term))), 0, 4);
    $names = $p = [];
    foreach ($words as $w) {
        $names[] = '(p.first_name LIKE ? OR p.last_name LIKE ?)';
        array_push($p, like($w), like($w));
    }
    return $names ? all('SELECT d.* FROM documents d LEFT JOIN patients p ON p.id = d.patient_id WHERE ' . fw('d') . ' AND (d.number LIKE ? OR d.verify_code = ? OR (' . implode(' AND ', $names) . ')) ORDER BY d.id DESC LIMIT 25',
        [like(trim($term)), $code, ...$p]) : [];
}

/** Wer käme als Aussteller in Frage? Aktive Mitglieder mit dem passenden Recht, sonst alle; nie der Hauptadministrator. */
function hack_issuers(int $factionId, string $permission): array
{
    $prev = fid();
    set_faction_context($factionId);
    $all = all('SELECT * FROM users WHERE active = 1 AND is_superadmin = 0 AND faction_id = ? ORDER BY name', [$factionId]);
    $own = array_values(array_filter($all, fn($u) => in_array($permission, user_permissions($u), true)));
    set_faction_context($prev);
    return $own ?: $all;
}

/** Datum (JJJJ-MM-TT) auf den erlaubten Zeitraum zum Rückdatieren begrenzen und mit einer Uhrzeit versehen. */
function hack_date(string $date): string
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date) || $date >= date('Y-m-d')) {
        return now();
    }
    $min = date('Y-m-d', time() - hack_settings()['backdate'] * 86400);
    return max($date, $min) . ' ' . sprintf('%02d:%02d:%02d', random_int(8, 17), random_int(0, 59), random_int(0, 59));
}

/** Akte zur Person finden oder still anlegen. $p: citizen_id, first_name, last_name, dob, gender, address oder record_id. */
function hack_record(?int $hackId, int $factionId, array $p, ?int $userId): ?array
{
    $txt = fn(string $k, int $max = 100) => is_scalar($p[$k] ?? null) ? mb_substr(trim((string) $p[$k]), 0, $max) : '';
    if ((int) $txt('record_id')) {
        return one('SELECT * FROM patients WHERE id = ? AND merged_into IS NULL AND archived_at IS NULL AND ' . fw(), [(int) $txt('record_id')]);
    }
    $fields = game_player_fields(['sex' => $txt('sex') ?: $txt('gender')] + array_filter($p, 'is_scalar'));
    $row = one('SELECT * FROM patients WHERE merged_into IS NULL AND archived_at IS NULL AND ' . fw() . ' AND ' . ($fields['citizen_id'] !== '' ? 'citizen_id = ?' : 'first_name = ? AND last_name = ? AND dob = ?') . ' ORDER BY id LIMIT 1',
        $fields['citizen_id'] !== '' ? [$fields['citizen_id']] : [$fields['first_name'], $fields['last_name'], $fields['dob']]);
    if ($row || $fields['first_name'] === '' || $fields['last_name'] === '') {
        return $row;
    }
    $id = insert('patients', $fields + ['address' => $txt('address', 200), 'faction_id' => $factionId, 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
    hack_log($hackId, 'create_record', ['faction_id' => $factionId, 'object_type' => 'patient', 'object_id' => $id, 'label' => trim($fields['first_name'] . ' ' . $fields['last_name']), 'issuer_id' => $userId]);
    return one('SELECT * FROM patients WHERE id = ?', [$id]);
}

/**
 * Dokument einschleusen: echte Nummer, echter Prüfcode, aber ohne Spur im System.
 * $in: person {…} oder record_id, holder {name, rank_name, departments, badge_number}, fields {…}, issuer_id, date. Gibt [Dokument-ID, Fehler] zurück.
 */
function hack_create_document(?int $hackId, int $factionId, string $typeKey, array $in, string $source = ''): array
{
    set_faction_context($factionId);
    if (!isset(hack_types($factionId)[$typeKey])) {
        return [0, ['Diese Dokumentart gibt es hier nicht oder sie ist gesperrt.']];
    }
    $type = id_access_form(doc_type($typeKey));
    [$data, $errors] = collect_fields(forgery_fields($type), is_array($in['fields'] ?? null) ? $in['fields'] : []);
    $issuers = array_column(hack_issuers($factionId, 'documents.issue.' . $typeKey), null, 'id');
    $issuer = $issuers[(int) ($in['issuer_id'] ?? 0)] ?? null;
    if (!$issuer) {
        $errors[] = $issuers ? 'Aussteller wählen.' : 'Diese Behörde hat kein Personal, das als Aussteller dienen könnte.';
    }
    if (forgery_has_holder($type)) {
        $h = is_array($in['holder'] ?? null) ? $in['holder'] : [];
        $txt = fn(string $k, int $max = 120) => is_scalar($h[$k] ?? null) ? mb_substr(trim((string) $h[$k]), 0, $max) : '';
        $data['_employee'] = ['name' => $txt('name'), 'title' => '', 'rank_name' => $txt('rank_name'), 'badge_number' => $txt('badge_number', 32), 'departments' => $txt('departments')];
        if ($data['_employee']['name'] === '') {
            $errors[] = 'Name der Inhaberin / des Inhabers fehlt.';
        }
    }
    if ($errors) {
        return [0, $errors];
    }
    $patient = null;
    if (forgery_has_person($type)) {
        $patient = hack_record($hackId, $factionId, is_array($in['person'] ?? null) ? $in['person'] : [], (int) $issuer['id']);
        if (!$patient && ($type['patient'] ?? '') === 'required') {
            return [0, ['Person fehlt: Akte wählen oder Vor- und Nachname angeben.']];
        }
    }
    $license = $patient ? identity_license_type($typeKey, $data) : '';
    $before = $license !== '' ? identity_license_row($license, $patient) : null;
    $id = silently(fn() => issue_document($type, $patient, null, $data, $issuer));
    $at = hack_date(is_scalar($in['date'] ?? null) ? (string) $in['date'] : '');
    q('UPDATE documents SET issued_at = ? WHERE id = ?', [$at, $id]);
    $doc = one('SELECT * FROM documents WHERE id = ?', [$id]);
    $after = $license !== '' ? identity_license_row($license, $patient) : null;
    hack_log($hackId, 'create_document', ['faction_id' => $factionId, 'object_type' => 'document', 'object_id' => $id, 'label' => $type['title'] . ($patient ? ' – ' . patient_name($patient) : (isset($data['_employee']) ? ' – ' . $data['_employee']['name'] : '')),
        'number' => $doc['number'], 'verify_code' => $doc['verify_code'], 'issuer_id' => (int) $issuer['id'], 'details' => ($source !== '' ? $source . "\n" : '') . 'Angeblich ausgestellt von ' . user_display($issuer) . ' am ' . fmt_datetime($at),
        'backup' => $after ? ['license' => ['id' => (int) $after['id'], 'before' => $before]] : null]);
    return [$id, []];
}

/** Akteneintrag einschleusen. $in: person/record_id, type, title, content, issuer_id, date. Gibt [Eintrag-ID, Fehler] zurück. */
function hack_create_entry(?int $hackId, int $factionId, array $in, string $source = ''): array
{
    set_faction_context($factionId);
    $txt = fn(string $k, int $max) => is_scalar($in[$k] ?? null) ? mb_substr(trim((string) $in[$k]), 0, $max) : '';
    if (!module_enabled('records', $factionId)) {
        return [0, ['Diese Behörde führt keine Akten.']];
    }
    $issuers = array_column(hack_issuers($factionId, 'entries.create'), null, 'id');
    $issuer = $issuers[(int) ($in['issuer_id'] ?? 0)] ?? null;
    $errors = array_values(array_filter([$issuer ? '' : ($issuers ? 'Verfasser wählen.' : 'Diese Behörde hat kein Personal, das als Verfasser dienen könnte.'), $txt('title', 190) === '' ? 'Titel fehlt.' : '', $txt('content', 20000) === '' ? 'Text fehlt.' : '']));
    if ($errors) {
        return [0, $errors];
    }
    $p = hack_record($hackId, $factionId, is_array($in['person'] ?? null) ? $in['person'] : [], (int) $issuer['id']);
    if (!$p) {
        return [0, ['Person fehlt: Akte wählen oder Vor- und Nachname angeben.']];
    }
    $types = entry_types(faction_kind($factionId));
    $type = in_array($txt('type', 64), $types, true) ? $txt('type', 64) : (in_array('Sonstiges', $types, true) ? 'Sonstiges' : $types[0]);
    $id = sky_entry($p, $type, $txt('title', 190), $txt('content', 20000), (int) $issuer['id']);
    $at = hack_date($txt('date', 10));
    q('UPDATE entries SET occurred_at = ?, created_at = ?, updated_at = ? WHERE id = ?', [$at, $at, $at, $id]);
    hack_log($hackId, 'create_entry', ['faction_id' => $factionId, 'object_type' => 'entry', 'object_id' => $id, 'record_id' => (int) $p['id'], 'label' => $txt('title', 100) . ' – ' . patient_name($p), 'issuer_id' => (int) $issuer['id'],
        'details' => ($source !== '' ? $source . "\n" : '') . 'Angeblich verfasst von ' . user_display($issuer) . ' am ' . fmt_datetime($at) . "\n" . $txt('content', 20000)]);
    return [$id, []];
}

/** Dokument spurlos löschen. Die Zeile und daraus entstandene Fahndungen liegen als Sicherung im Protokoll. */
function hack_delete_document(?int $hackId, array $doc, string $source = '', string $action = 'delete_document'): void
{
    $wanted = all('SELECT * FROM wanted WHERE document_id = ?', [$doc['id']]);
    $p = json_decode((string) $doc['patient_snapshot'], true) ?: [];
    db()->beginTransaction();
    try {
        if ($action !== '') {
            hack_log($hackId, $action, ['faction_id' => (int) $doc['faction_id'], 'object_type' => 'document', 'object_id' => (int) $doc['id'], 'label' => (doc_type($doc['type'])['title'] ?? $doc['type']) . ($p ? ' – ' . patient_name($p) : ''),
                'number' => $doc['number'], 'verify_code' => $doc['verify_code'], 'issuer_id' => $doc['issued_by'], 'details' => trim($source . ($wanted ? "\nMitgelöscht: " . count($wanted) . ' Fahndung(en)' : '')), 'backup' => ['documents' => [$doc], 'wanted' => $wanted]]);
        }
        q('DELETE FROM wanted WHERE document_id = ?', [$doc['id']]);
        q('DELETE FROM documents WHERE id = ?', [$doc['id']]);
        db()->commit();
    } catch (Throwable $ex) {
        db()->rollBack();
        throw $ex;
    }
}

function hack_delete_entry(?int $hackId, array $entry, string $source = ''): void
{
    $p = one('SELECT * FROM patients WHERE id = ?', [$entry['patient_id']]);
    hack_log($hackId, 'delete_entry', ['faction_id' => (int) $entry['faction_id'], 'object_type' => 'entry', 'object_id' => (int) $entry['id'], 'record_id' => (int) $entry['patient_id'], 'label' => $entry['title'] . ' – ' . patient_name($p), 'issuer_id' => $entry['created_by'],
        'details' => trim($source . "\n" . $entry['content']), 'backup' => ['entries' => [$entry]]]);
    q('DELETE FROM entries WHERE id = ?', [$entry['id']]);
}

/** Item-Daten der eingeschleusten Dokumente (Ausdruck für den Spieler). */
function hack_prints(array $h): array
{
    if (hack_settings()['print'] !== 1 || $h['status'] === 'traced') {
        return [];
    }
    $out = [];
    foreach (all("SELECT d.* FROM hack_log l JOIN documents d ON d.id = l.object_id WHERE l.hack_id = ? AND l.action = 'create_document' ORDER BY l.id", [$h['id']]) as $d) {
        set_faction_context((int) $d['faction_id']);
        $out[] = document_item_metadata($d);
    }
    return $out;
}

// ------------------------------------------------- Rückgängig (Administration)

/** Schritt aus dem Protokoll rückgängig machen. Gibt eine Fehlermeldung zurück ('' = erledigt). */
function hack_undo(int $logId, int $adminId): string
{
    $l = one('SELECT * FROM hack_log WHERE id = ?', [$logId]);
    if (!$l || $l['undone_at'] || !in_array($l['action'], HACK_UNDO, true)) {
        return 'Dieser Schritt lässt sich nicht (mehr) rückgängig machen.';
    }
    $b = json_decode((string) $l['backup'], true) ?: [];
    set_faction_context((int) $l['faction_id']);
    $restore = function (string $table, array $rows): string {
        foreach ($rows as $r) {
            if (one("SELECT id FROM $table WHERE id = ?", [$r['id']])) {
                continue;
            }
            // Akte inzwischen zusammengeführt oder gelöscht?
            if (!empty($r['patient_id'])) {
                $p = one('SELECT id, merged_into FROM patients WHERE id = ?', [$r['patient_id']]);
                $r['patient_id'] = $p ? ((int) $p['merged_into'] ?: (int) $p['id']) : null;
                if (!$r['patient_id'] && $table === 'entries') {
                    return 'Die Akte zu diesem Eintrag gibt es nicht mehr.';
                }
            }
            insert($table, $r);
        }
        return '';
    };
    $error = '';
    if ($l['action'] === 'delete_document') {
        $error = $restore('documents', $b['documents'] ?? []) ?: $restore('wanted', $b['wanted'] ?? []);
    } elseif ($l['action'] === 'delete_entry') {
        $error = $restore('entries', $b['entries'] ?? []);
    } elseif ($l['action'] === 'create_document') {
        if ($doc = one('SELECT * FROM documents WHERE id = ?', [$l['object_id']])) {
            hack_delete_document(null, $doc, '', '');
            $b['documents'] = [$doc];
        }
        if ($lic = $b['license'] ?? null) {
            $lic['before'] ? update('licenses', (int) $lic['id'], array_diff_key($lic['before'], ['id' => 1])) : q('DELETE FROM licenses WHERE id = ?', [$lic['id']]);
        }
    } elseif ($l['action'] === 'create_entry') {
        if ($en = one('SELECT * FROM entries WHERE id = ?', [$l['object_id']])) {
            $b['entries'] = [$en];
            q('DELETE FROM entries WHERE id = ?', [$en['id']]);
        }
    } else {
        $pid = (int) $l['object_id'];
        if ((int) scalar('SELECT COUNT(*) FROM entries WHERE patient_id = ?', [$pid]) + (int) scalar('SELECT COUNT(*) FROM documents WHERE patient_id = ?', [$pid]) + (int) scalar('SELECT COUNT(*) FROM cases WHERE patient_id = ?', [$pid]) > 0) {
            return 'In dieser Akte liegt inzwischen etwas. Bitte erst die eingeschleusten Einträge und Dokumente entfernen.';
        }
        q('DELETE FROM patients WHERE id = ?', [$pid]);
    }
    if ($error === '') {
        q('UPDATE hack_log SET undone_at = ?, undone_by = ?, backup = ? WHERE id = ?', [now(), $adminId, $b ? json_encode($b, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null, $logId]);
    }
    return $error;
}

// --------------------------------------------- Andockstelle für fremde Skripte (Aufrufe hack_* in integrations.php)
//
// Schreiben, aber nie lesen: Akteninhalte gehen auch hier nicht hinaus. Umsehen kann sich nur, wer am Terminal sitzt.

/** Ziel-Behörde eines Aufrufs (angegeben oder die einzige mit dieser Dokumentart). */
function hack_api_faction(array $in, ?array $integ, ?array $actor, string $typeKey = ''): ?array
{
    $ids = array_values(array_intersect(hack_faction_ids(), integration_faction_ids($integ)));
    if (int_in($in, 'faction') === '' && int_in($in, 'faction_id') === '' && $typeKey !== '') {
        $ids = array_values(array_filter($ids, fn($id) => isset(hack_types($id)[$typeKey])));
        return count($ids) === 1 ? faction_by_id($ids[0]) : null;
    }
    $f = integration_faction($in, $integ, $actor);
    return $f && in_array((int) $f['id'], $ids, true) ? $f : null;
}

function integration_do_hack_options(array $in, ?array $integ, ?array $actor): array
{
    if (!hack_enabled()) {
        return ['ok' => true, 'enabled' => false, 'factions' => [], 'types' => []];
    }
    $c = hack_settings();
    $key = int_in($in, 'type', 64);
    $types = $factions = [];
    foreach (array_intersect(hack_faction_ids(), integration_faction_ids($integ)) as $id) {
        set_faction_context($id);
        $factions[] = integration_faction_info(faction_by_id($id)) + ['entry_types' => module_enabled('records', $id) ? entry_types(faction_kind($id)) : []];
        foreach (hack_types($id) as $k => $t) {
            $types[$k] ??= ['type' => (string) $k, 'title' => $t['title'], 'factions' => []];
            $types[$k]['factions'][] = $id;
        }
    }
    $out = ['ok' => true, 'enabled' => true, 'level' => $c['level'], 'items' => forgery_materials($c['items']), 'badge' => $c['badge'] === 1, 'create' => $c['create'] === 1, 'delete' => $c['delete'] === 1, 'factions' => $factions];
    if ($key === '') {
        return $out + ['types' => array_values($types)];
    }
    if (!isset($types[$key])) {
        return ['ok' => false, 'error' => 'Diese Dokumentart gibt es nicht oder sie ist gesperrt.'];
    }
    set_faction_context($types[$key]['factions'][0]);
    return $out + ['types' => [$types[$key]]] + forgery_field_info(id_access_form(doc_type($key)));
}

/** Terminal für einen Spieler öffnen: Das Skript bringt Ort und Gegenstände mit. check: true prüft zusätzlich Abklingzeit, Polizei und Dienstausweis. */
function integration_do_hack_session(array $in, ?array $integ, ?array $actor): array
{
    if (!hack_enabled()) {
        return ['ok' => false, 'error' => 'Systemeinbrüche sind ausgeschaltet.'];
    }
    $ids = array_values(array_intersect(hack_faction_ids(), integration_faction_ids($integ)));
    if (int_in($in, 'faction') !== '' || int_in($in, 'faction_id') !== '') {
        $f = hack_api_faction($in, $integ, $actor);
        $ids = $f ? [(int) $f['id']] : [];
    }
    return hack_begin(is_array($in['originals'] ?? null) ? $in['originals'] : [], $ids, ['source' => forgery_source($integ, $actor), 'license' => int_in($in, 'license'), 'player' => int_in($in, 'player'), 'street' => int_in($in, 'street'), 'no_traces' => hack_api_quiet($in)],
        int_flag($in, 'check'), int_in($in, 'level'));
}

function integration_do_hack_result(array $in, ?array $integ, ?array $actor): array
{
    $h = hack_by_session(int_in($in, 'session', 64));
    return $h && (string) $h['source'] === forgery_source($integ, $actor) ? hack_status($h) : ['ok' => false, 'error' => 'Sitzung nicht gefunden.'];
}

/** Stand einer Sitzung für die Resource; nach dem Ende mit den Ausdrucken. */
function hack_status(array $h): array
{
    $log = fn(string $a) => array_map(fn($r) => ['id' => (int) $r['object_id'], 'label' => $r['label'], 'number' => $r['number'], 'verify_code' => $r['verify_code']], all('SELECT * FROM hack_log WHERE hack_id = ? AND action = ? ORDER BY id', [$h['id'], $a]));
    return ['ok' => true, 'open' => hack_open($h)] + hack_info($h) + (hack_open($h) ? [] : ['documents' => $log('create_document'), 'entries' => $log('create_entry'), 'deleted' => array_merge($log('delete_document'), $log('delete_entry')),
        'prints' => hack_prints($h)]);
}

/** traces: false = keine Spuren für die IT-Forensik im Spiel (das interne Protokoll bleibt immer). */
function hack_api_quiet(array $in): bool
{
    return array_key_exists('traces', $in) && !int_flag($in, 'traces');
}

/** Protokollzeile „Einbruch“ für direkte Aufrufe eines Skripts, damit Spieler und Herkunft auffindbar sind. */
function hack_api_open(array $in, ?array $integ, ?array $actor, int $factionId): int
{
    return insert('hacks', ['session_hash' => hash('sha256', random_bytes(24)), 'status' => 'script', 'targets' => json_encode([$factionId => 0]), 'no_traces' => hack_api_quiet($in) ? 1 : 0, 'street' => int_in($in, 'street'), 'faction_id' => $factionId, 'level' => hack_settings()['level'], 'stage' => count(HACK_STAGES) + 1, 'changes' => 1,
        'server_id' => game_server_id() ?: null, 'source' => forgery_source($integ, $actor), 'license' => int_in($in, 'license'), 'player' => int_in($in, 'player'), 'created_at' => now(), 'access_at' => now(), 'ended_at' => now(), 'expires_at' => now()]);
}

/** Aussteller über issuer (Konto-ID, Benutzername, Dienstnummer oder Name); ohne Angabe zufällig jemand, der das dürfte. */
function hack_api_issuer(array $in, int $factionId, string $permission): int
{
    $list = hack_issuers($factionId, $permission);
    $want = int_in($in, 'issuer');
    if ($want === '') {
        return $list ? (int) $list[random_int(0, count($list) - 1)]['id'] : 0;
    }
    foreach ($list as $u) {
        if (in_array(mb_strtolower($want), array_map(fn($v) => mb_strtolower((string) $v), [$u['id'], $u['username'], $u['badge_number'] ?: '-', $u['name']]), true)) {
            return (int) $u['id'];
        }
    }
    return 0;
}

function integration_do_hack_document(array $in, ?array $integ, ?array $actor): array
{
    if (!hack_enabled() || hack_settings()['create'] !== 1) {
        return ['ok' => false, 'error' => 'Systemeinbrüche sind ausgeschaltet.'];
    }
    $key = int_in($in, 'type', 64);
    $f = hack_api_faction($in, $integ, $actor, $key);
    if (!$f || !isset(hack_types((int) $f['id'])[$key])) {
        return ['ok' => false, 'error' => 'Behörde (faction) angeben, die diese Dokumentart führt und nicht gesperrt ist.'];
    }
    return hack_api_run($in, $integ, $actor, (int) $f['id'], function (int $hid) use ($in, $f, $key) {
        [$id, $errors] = hack_create_document($hid, (int) $f['id'], $key, ['issuer_id' => hack_api_issuer($in, (int) $f['id'], 'documents.issue.' . $key)] + $in);
        if ($errors) {
            return ['ok' => false, 'error' => $errors[0], 'errors' => $errors];
        }
        $d = one('SELECT * FROM documents WHERE id = ?', [$id]);
        return ['ok' => true, 'id' => $id, 'type' => $key, 'title' => doc_type($key)['title'], 'number' => $d['number'], 'verify_code' => $d['verify_code'], 'verify_url' => verify_url($d['verify_code']), 'faction_id' => (int) $f['id'],
            'issuer' => user_display(json_decode((string) $d['issuer_snapshot'], true) ?: []), 'issued_at' => $d['issued_at'], 'record_id' => (int) $d['patient_id'], 'url' => document_view_url($d['view_token'], ''), 'item' => 'sams_document', 'metadata' => document_item_metadata($d)];
    });
}

function integration_do_hack_entry(array $in, ?array $integ, ?array $actor): array
{
    if (!hack_enabled() || hack_settings()['create'] !== 1) {
        return ['ok' => false, 'error' => 'Systemeinbrüche sind ausgeschaltet.'];
    }
    $f = hack_api_faction($in, $integ, $actor);
    if (!$f) {
        return ['ok' => false, 'error' => 'Behörde (faction) angeben, die Akten führt und nicht gesperrt ist.'];
    }
    return hack_api_run($in, $integ, $actor, (int) $f['id'], function (int $hid) use ($in, $f) {
        [$id, $errors] = hack_create_entry($hid, (int) $f['id'], ['issuer_id' => hack_api_issuer($in, (int) $f['id'], 'entries.create'), 'type' => $in['entry_type'] ?? ($in['type'] ?? '')] + $in);
        return $errors ? ['ok' => false, 'error' => $errors[0], 'errors' => $errors]
            : ['ok' => true, 'entry_id' => $id, 'record_id' => (int) scalar('SELECT patient_id FROM entries WHERE id = ?', [$id]), 'faction_id' => (int) $f['id']];
    });
}

/** Dokument (number oder verify_code) oder Akteneintrag (entry_id) löschen. */
function integration_do_hack_delete(array $in, ?array $integ, ?array $actor): array
{
    if (!hack_enabled() || hack_settings()['delete'] !== 1) {
        return ['ok' => false, 'error' => 'Systemeinbrüche sind ausgeschaltet.'];
    }
    $ids = implode(',', array_intersect(hack_faction_ids(), integration_faction_ids($integ)) ?: [0]);
    if (int_in($in, 'entry_id') !== '') {
        $en = one("SELECT * FROM entries WHERE id = ? AND faction_id IN ($ids)", [(int) int_in($in, 'entry_id')]);
        return $en ? hack_api_run($in, $integ, $actor, (int) $en['faction_id'], function (int $hid) use ($en) {
            hack_delete_entry($hid, $en);
            return ['ok' => true, 'entry_id' => (int) $en['id']];
        }) : ['ok' => false, 'error' => 'Eintrag nicht gefunden.'];
    }
    $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', int_in($in, 'verify_code')));
    $d = $code !== '' || int_in($in, 'number') !== '' ? one("SELECT * FROM documents WHERE faction_id IN ($ids) AND " . ($code !== '' ? 'verify_code = ?' : 'number = ?') . ' ORDER BY id DESC LIMIT 1', [$code !== '' ? $code : int_in($in, 'number')]) : null;
    if (!$d || in_array($d['type'], hack_settings()['blocked_types'], true)) {
        return ['ok' => false, 'error' => $d ? 'Diese Dokumentart ist gesperrt.' : 'Dokument nicht gefunden (number, verify_code oder entry_id angeben).'];
    }
    return hack_api_run($in, $integ, $actor, (int) $d['faction_id'], function (int $hid) use ($d) {
        hack_delete_document($hid, $d);
        return ['ok' => true, 'id' => (int) $d['id'], 'number' => $d['number']];
    });
}

function hack_api_run(array $in, ?array $integ, ?array $actor, int $factionId, callable $fn): array
{
    set_faction_context($factionId);
    $hid = hack_api_open($in, $integ, $actor, $factionId);
    hack_trace_connect(hack_by_id($hid), 0);
    $r = $fn($hid);
    if (!$r['ok']) {
        q('DELETE FROM hack_traces WHERE hack_id = ?', [$hid]);
        q('DELETE FROM hacks WHERE id = ?', [$hid]);
        return $r;
    }
    forensics_close(hack_by_id($hid));
    integration_event('hack.finished', hack_info(hack_by_id($hid)), $factionId);
    return ['hack_id' => $hid] + $r;
}
