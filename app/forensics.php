<?php
declare(strict_types=1);
defined('SAMS_ROOT') || exit;

/**
 * IT-Forensik: die Spuren, die ein Systemeinbruch IM SPIEL hinterlässt (hack_traces).
 *
 * - Die Justiz sieht nach der Auswertungszeit jeden Vorfall mit seinen Spuren und kann ihn an Polizeibehörden weitergeben;
 *   die Polizei sieht nur, was ihr weitergegeben wurde.
 * - Spuren nennen nie Spielernamen oder Lizenz, sondern Netzknoten, Gerätekennung, benutzten Dienstausweis und berührte Datensätze.
 *   Gerätekennung und Netzknoten bleiben je Spieler bzw. Hacking-PC gleich: So lassen sich Vorfälle verknüpfen.
 * - Im System kann der Hacker eine Spur verwischen (weg) oder verschleiern (falsche Fährte), jeweils mit einer eigenen Aufgabe. Ohne
 *   Fehler ist die Änderung nicht zu erkennen, mit Fehlern bleibt eine Lücke bzw. eine falsche Prüfsumme.
 * - Das interne Protokoll (hack_log) bleibt davon unberührt.
 */

const TRACE_KINDS = ['connect' => 'Einwahl', 'device' => 'Gerät', 'badge' => 'Anmeldung', 'miss' => 'Fehlversuche', 'read' => 'Zugriff', 'write' => 'Änderung', 'tamper' => 'Manipulation', 'alarm' => 'Angriffserkennung', 'locate' => 'Rückverfolgung'];

const INCIDENT_STATUS = ['open' => ['orange', 'offen'], 'active' => ['blue', 'in Ermittlung'], 'closed' => ['grey', 'abgeschlossen']];

/** Straßen für falsche Fährten. */
const TRACE_DECOYS = ['Vinewood Boulevard', 'Mirror Park Boulevard', 'Vespucci Boulevard', 'Alta Street', 'Strawberry Avenue', 'Popular Street', 'Elgin Avenue', 'Bay City Avenue', 'Route 68', 'Great Ocean Highway', 'Paleto Boulevard', 'Algonquin Boulevard'];

/** Hat die aktuelle Fraktion etwas mit IT-Forensik zu tun? */
function forensics_visible(): bool
{
    return module_enabled('forensics') && (hack_enabled() || forensics_incidents(1));
}

/** Justiz sieht alle Vorfälle, andere nur weitergegebene. */
function forensics_sees_all(): bool
{
    return faction_kind() === 'justice';
}

/** Kurzes, stabiles Kennzeichen (nicht umkehrbar, ohne Bezug zur Lizenz). */
function forensics_mark(string $what, string $value): string
{
    $salt = (string) setting('hack_salt', '');
    if ($salt === '') {
        save_setting('hack_salt', $salt = bin2hex(random_bytes(16)));
    }
    return strtoupper(substr(hash_hmac('sha256', $what . ':' . $value, $salt), 0, 6));
}

function forensics_node(string $value): string
{
    return 'LS-' . str_pad((string) (hexdec(forensics_mark('node', $value)) % 1000), 3, '0', STR_PAD_LEFT);
}

function hack_trace_add(array $h, string $kind, string $label, bool $fixed = false): void
{
    if ((int) $h['no_traces'] === 0 && hack_settings()['traces'] === 1) {
        insert('hack_traces', ['hack_id' => (int) $h['id'], 'kind' => $kind, 'label' => mb_substr($label, 0, 190), 'fixed' => $fixed ? 1 : 0, 'created_at' => now()]);
    }
}

/** Spuren der Einwahl, sobald ein Ziel gewählt ist. */
function hack_trace_connect(array $h, int $badgeDocId): void
{
    hack_trace_add($h, 'connect', 'Netzknoten ' . forensics_node('site:' . ($h['site_id'] ?: $h['street'] . $h['source'])) . ($h['street'] !== '' ? ', Bereich ' . $h['street'] : ''));
    if ($h['license'] !== '') {
        hack_trace_add($h, 'device', 'Gerätekennung GK-' . forensics_mark('device', $h['license']));
    }
    if ($d = $badgeDocId ? one('SELECT number, data FROM documents WHERE id = ?', [$badgeDocId]) : null) {
        $name = (string) ((json_decode((string) $d['data'], true) ?: [])['_employee']['name'] ?? '');
        hack_trace_add($h, 'badge', 'Dienstausweis ' . $d['number'] . ($name !== '' ? ' (' . $name . ')' : ''));
    }
}

/** Spur zu einem Schritt im System. Rettungsdienst und Kanzlei: ohne Namen und Inhalte (Schweigepflicht, Mandatsgeheimnis). */
function hack_trace_step(array $h, string $action, array $x): void
{
    $what = ['view_record' => ['read', 'Akte %s gelesen'], 'view_document' => ['read', 'Dokument %s gelesen'], 'create_record' => ['write', 'Akte %s angelegt'], 'create_document' => ['write', 'Dokument %s angelegt'],
        'create_entry' => ['write', 'Eintrag in Akte %s angelegt'], 'delete_document' => ['write', 'Dokument %s gelöscht'], 'delete_entry' => ['write', 'Eintrag in Akte %s gelöscht']][$action] ?? null;
    if (!$what) {
        return;
    }
    $private = in_array(faction_kind((int) ($x['faction_id'] ?? 0)), INTEGRATION_PRIVATE_KINDS, true);
    $record = (int) ($x['record_id'] ?? (($x['object_type'] ?? '') === 'patient' ? $x['object_id'] : 0));
    $no = ($x['number'] ?? '') !== '' ? (string) $x['number'] : str_pad((string) $record, 6, '0', STR_PAD_LEFT);
    $label = sprintf($what[1], $no) . (!$private && ($x['label'] ?? '') !== '' ? ': ' . $x['label'] : '');
    if (!empty($x['issuer_id']) && $what[0] === 'write' && str_starts_with($action, 'create_') && $action !== 'create_record') {
        $label .= ', Kennung ' . (string) scalar('SELECT name FROM users WHERE id = ?', [$x['issuer_id']]);
    }
    hack_trace_add($h, $what[0], $label);
}

function hack_traces(int $hackId): array
{
    return all('SELECT * FROM hack_traces WHERE hack_id = ? ORDER BY id', [$hackId]);
}

// ------------------------------------------- Verwischen und Verschleiern

/** Glaubhafte falsche Fährte. */
function hack_decoy(array $h, array $t): string
{
    $pick = fn(array $a) => $a[random_int(0, count($a) - 1)];
    $fid = (int) $h['faction_id'];
    switch ($t['kind']) {
        case 'connect':
            return 'Netzknoten LS-' . str_pad((string) random_int(1, 999), 3, '0', STR_PAD_LEFT) . ', Bereich ' . $pick(TRACE_DECOYS);
        case 'device':
            return 'Gerätekennung GK-' . strtoupper(bin2hex(random_bytes(3)));
        case 'badge':
            // Jemand anderes aus der Behörde gerät unter Verdacht
            $d = all("SELECT number, data FROM documents WHERE type = 'dienstausweis' AND faction_id = ? ORDER BY id DESC LIMIT 60", [$fid]);
            $d = array_values(array_filter($d, fn($r) => !str_contains($t['label'], (string) $r['number'])));
            if ($d) {
                $r = $pick($d);
                $name = (string) ((json_decode((string) $r['data'], true) ?: [])['_employee']['name'] ?? '');
                return 'Dienstausweis ' . $r['number'] . ($name !== '' ? ' (' . $name . ')' : '');
            }
            return 'Dienstausweis nicht lesbar';
        case 'miss':
            return '1 abgewiesene Anmeldung';
        default:
            // Wartung statt Zugriff: Der betroffene Datensatz ist nicht mehr zu erkennen
            return $pick(['Automatische Datensicherung', 'Index neu aufgebaut', 'Zeitabgleich mit dem Zentralserver', 'Wartungslauf der Datenbank']);
    }
}

/** Aufgabe zu einer Spur beginnen. $mode: wipe (verwischen, Speicherabbild) oder mask (verschleiern, Zertifikatskette). */
function hack_wipe_start(array $h, int $traceId, string $mode): array
{
    $t = one('SELECT * FROM hack_traces WHERE id = ? AND hack_id = ?', [$traceId, $h['id']]);
    if ($h['status'] !== 'access' || hack_settings()['wipe'] !== 1 || !$t || $t['fixed'] || $t['state'] !== 'clear' || !in_array($mode, ['wipe', 'mask'], true)) {
        return $h;
    }
    return hack_save($h, ['state' => json_encode(['trace' => $traceId, 'mode' => $mode] + hack_wipe_puzzle($h, $mode))]) ?? hack_by_id((int) $h['id']);
}

function hack_wipe_puzzle(array $h, string $mode): array
{
    $l = HACK_LEVELS[$h['level']];
    return $mode === 'wipe' ? hack_puzzle_matrix($l['size'] - 1, $l['spare_buffer']) : hack_puzzle_chain($l['nodes'] - 2, 3, $l['spare']);
}

/** Lösung prüfen. Gibt [Sitzung, Meldung, gelungen] zurück. */
function hack_wipe_answer(array $h, string $answer): array
{
    $s = json_decode((string) $h['state'], true) ?: [];
    $t = isset($s['trace']) ? one('SELECT * FROM hack_traces WHERE id = ? AND hack_id = ?', [$s['trace'], $h['id']]) : null;
    if ($h['status'] !== 'access' || !$t) {
        return [$h, '', false];
    }
    $moves = array_map('intval', array_filter(explode(',', $answer), fn($x) => preg_match('/^\d{1,3}$/', $x)));
    $ok = $s['mode'] === 'wipe' ? hack_matrix_solved($s, $moves) : hack_chain_solved($s, $moves);
    $next = $ok ? null : ['trace' => $s['trace'], 'mode' => $s['mode']] + hack_wipe_puzzle($h, $s['mode']);
    $n = hack_save($h, ['state' => $next ? json_encode($next) : null, 'trace' => min(100, (float) $h['trace'] + ($ok ? 2 : HACK_LEVELS[$h['level']]['miss'] / 2)), 'mistakes' => (int) $h['mistakes'] + ($ok ? 0 : 1)]);
    if (!$n) {
        return [hack_by_id((int) $h['id']), '', false];
    }
    if ($ok) {
        $shown = $s['mode'] === 'mask' ? hack_decoy($h, $t) : '';
        update('hack_traces', (int) $t['id'], ['state' => $s['mode'] === 'mask' ? 'masked' : 'wiped', 'shown' => mb_substr($shown, 0, 190)]);
        hack_log((int) $h['id'], $s['mode'], ['faction_id' => $h['faction_id'], 'label' => $t['label'], 'details' => ($shown !== '' ? 'Falsche Fährte: ' . $shown . "\n" : '') . ((int) $t['fails'] ? 'Unsauber (' . (int) $t['fails'] . ' Fehler): in der IT-Forensik erkennbar' : 'Sauber: in der IT-Forensik nicht erkennbar')]);
        return [hack_tick($n), (int) $t['fails'] ? 'Erledigt, aber unsauber: Die Prüfsumme stimmt nicht mehr.' : 'Sauber. Davon ist nichts mehr zu sehen.', true];
    }
    update('hack_traces', (int) $t['id'], ['fails' => (int) $t['fails'] + 1]);
    hack_log((int) $h['id'], 'miss', ['faction_id' => $h['faction_id'], 'label' => $s['mode'] === 'wipe' ? 'Spur verwischen' : 'Spur verschleiern', 'details' => $t['label']]);
    return [hack_tick($n), 'Fehlgeschlagen. Das Protokoll hat den Versuch bemerkt.', false];
}

// ------------------------------------------------------------------ Vorfall

/** Was die Ermittler sehen: sauber Verwischtes fehlt spurlos, unsauber Verwischtes hinterlässt eine Lücke. */
function forensics_lines(int $hackId): array
{
    $out = [];
    foreach (hack_traces($hackId) as $t) {
        $clean = (int) $t['fails'] === 0;
        if ($t['state'] === 'wiped') {
            $clean || $out[] = ['at' => $t['created_at'], 'kind' => '', 'text' => 'Zeile fehlt', 'check' => 'gap'];
            continue;
        }
        $out[] = ['at' => $t['created_at'], 'kind' => TRACE_KINDS[$t['kind']] ?? $t['kind'], 'text' => $t['state'] === 'masked' ? $t['shown'] : $t['label'], 'check' => $t['state'] === 'masked' && !$clean ? 'bad' : 'ok'];
    }
    return $out;
}

/** Nach dem Ende: Bleibt etwas zurück, bekommt der Vorfall eine Nummer und die Justiz eine Meldung. */
function forensics_close(array $h): void
{
    if ($h['incident'] !== '' || !forensics_lines((int) $h['id'])) {
        return;
    }
    $base = 'ITF-' . date('Y') . '-';
    $last = (string) scalar('SELECT MAX(incident) FROM hacks WHERE incident LIKE ?', [$base . '%']);
    $no = $base . str_pad((string) ((int) substr($last, strlen($base)) + 1), 4, '0', STR_PAD_LEFT);
    update('hacks', (int) $h['id'], ['incident' => $no]);
    $prev = fid();
    foreach (factions() as $f) {
        if (($f['kind'] ?? '') === 'justice' && module_enabled('forensics', (int) $f['id'])) {
            set_faction_context((int) $f['id']);
            notify_users_with('forensics.view', 'forensics', 'Sicherheitsvorfall ' . $no . ' im Behördennetz', url('forensics'), fn($u) => (int) $u['faction_id'] === (int) $f['id']);
        }
    }
    set_faction_context($prev);
}

/** Wann ist die Auswertung fertig? */
function forensics_ready_at(array $h): string
{
    return date('Y-m-d H:i:s', strtotime((string) ($h['ended_at'] ?: $h['created_at'])) + hack_settings()['trace_delay'] * 60);
}

/** Vorfälle, die die aktuelle Fraktion sehen darf (neueste zuerst). */
function forensics_incidents(int $limit = 100): array
{
    try {
        $where = forensics_sees_all() ? '1 = 1' : 'h.id IN (SELECT hack_id FROM hack_shares WHERE faction_id = ' . fid() . ')';
        return all("SELECT h.*, f.name AS authority FROM hacks h LEFT JOIN factions f ON f.id = h.faction_id WHERE h.incident <> '' AND $where ORDER BY h.id DESC LIMIT " . $limit);
    } catch (PDOException $e) {
        return []; // vor der Migration
    }
}

function forensics_incident(int $id): ?array
{
    return array_column(forensics_incidents(1000), null, 'id')[$id] ?? null;
}

/** Andere Vorfälle mit derselben (sichtbaren) Gerätekennung oder demselben Netzknoten. */
function forensics_related(array $h): array
{
    $marks = [];
    foreach (forensics_lines((int) $h['id']) as $l) {
        if (preg_match('/(GK-[0-9A-F]{6}|LS-\d{3}|Dienstausweis \S+)/u', $l['text'], $m)) {
            $marks[] = $m[1];
        }
    }
    $out = [];
    foreach ($marks ? forensics_incidents(1000) : [] as $o) {
        if ((int) $o['id'] === (int) $h['id'] || forensics_ready_at($o) > now()) {
            continue;
        }
        $text = implode("\n", array_column(forensics_lines((int) $o['id']), 'text'));
        if ($hit = array_values(array_filter($marks, fn($m) => (bool) preg_match('/' . preg_quote($m, '/') . '(?![0-9A-F-])/u', $text)))) {
            $out[] = ['id' => (int) $o['id'], 'incident' => $o['incident'], 'marks' => $hit];
        }
    }
    return $out;
}
