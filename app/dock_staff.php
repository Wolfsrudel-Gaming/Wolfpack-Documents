<?php
declare(strict_types=1);
defined('SAMS_ROOT') || exit;

/** Andockstellen rund ums Personal: Dienstzeiten, Konten und Ränge, Personalakte, Dienstplan, Aushänge und Nachrichten. */

/** Ränge mit diesen Rechten verwalten selbst Konten oder das System. Ein Skript darf sie weder vergeben noch ihre Konten ändern. */
const DOCK_LEADER_PERMS = ['users.create', 'users.edit', 'users.password_reset', 'users.2fa_reset', 'ranks.manage', 'settings.manage', 'system.manage', 'discord.manage'];

// ------------------------------------------------------------ Dienst

/** Darf für dieses Konto gestempelt werden? Eigene Zeiten mit duty.clock, fremde mit duty.manage. */
function dock_duty_check(array $u, array $c, bool $manage = false): void
{
    dock_enter((int) $u['faction_id'], $c);
    if (!in_array('duty.clock', user_permissions($u), true)) {
        dock_fail('Dieses Konto darf keine Dienstzeiten stempeln.');
    }
    if ($c['actor'] && ($manage || (int) $c['actor']['id'] !== (int) $u['id']) && !dock_allowed($c, 'duty.manage')) {
        dock_fail('Fremde Dienstzeiten darf nur die Leitung ändern (Recht duty.manage).');
    }
}

function dock_clock(array $in, array $c, bool $on): array
{
    $u = dock_user($in, $c);
    dock_duty_check($u, $c);
    $open = duty_open_session((int) $u['id']);
    $seconds = $open ? duty_seconds($open) : 0;
    duty_set((int) $u['id'], $on, 'api', $c['uid']);
    $new = duty_open_session((int) $u['id']);
    if (int_in($in, 'note') !== '' && ($sid = (int) ($new['id'] ?? $open['id'] ?? 0))) {
        update('duty_sessions', $sid, ['note' => int_in($in, 'note')]);
    }
    return ['user_id' => (int) $u['id'], 'name' => user_display($u), 'on_duty' => (bool) $new, 'changed' => (bool) $open !== (bool) $new, 'since' => $new['started_at'] ?? null] + ($on ? [] : ['seconds' => $seconds, 'duration' => duty_format($seconds)]);
}

function dock_do_clock_in(array $in, array $c): array
{
    return dock_clock($in, $c, true);
}

function dock_do_clock_out(array $in, array $c): array
{
    return dock_clock($in, $c, false);
}

function dock_do_duty_times(array $in, array $c): array
{
    $from = dock_date($in, 'from') ?: substr(week_start(), 0, 10);
    $to = dock_date($in, 'to') ?: date('Y-m-d');
    [$a, $b] = [$from . ' 00:00:00', date('Y-m-d 00:00:00', strtotime($to . ' +1 day'))];
    $single = array_filter(['user_id', 'username', 'discord_id', 'citizen_id', 'badge'], fn($k) => int_in($in, $k) !== '') || ($c['actor'] && int_in($in, 'faction') === '');
    $u = $single ? dock_user($in, $c, false) : null;
    if ($u) {
        dock_enter((int) $u['faction_id'], $c);
        if ($c['actor'] && (int) $c['actor']['id'] !== (int) $u['id'] && !dock_allowed($c, 'duty.manage')) {
            dock_fail('Fremde Dienstzeiten sieht nur die Leitung (Recht duty.manage).');
        }
    }
    $out = [];
    foreach ($u ? [(int) $u['faction_id']] : dock_ids($in, $c) as $fid) {
        set_faction_context($fid);
        if (!$fid || (!$u && !dock_allowed($c, 'duty.manage'))) {
            continue;
        }
        foreach (duty_totals($a, $b, $u ? (int) $u['id'] : null) as $uid => $sec) {
            $p = $u ?? one('SELECT * FROM users WHERE id = ?', [$uid]);
            if ($p) {
                $out[] = ['user_id' => $uid, 'name' => user_display($p), 'badge' => (string) $p['badge_number'], 'rank' => user_rank_name($p), 'faction_id' => $fid, 'seconds' => $sec, 'duration' => duty_format($sec)];
            }
        }
    }
    usort($out, fn($x, $y) => $y['seconds'] <=> $x['seconds']);
    return ['from' => $from, 'to' => $to, 'totals' => $out] + ($u ? ['sessions' => array_map(fn($s) => ['id' => (int) $s['id'], 'started_at' => $s['started_at'], 'ended_at' => $s['ended_at'],
        'seconds' => duty_seconds($s), 'source' => $s['source'], 'note' => $s['note']], all('SELECT * FROM duty_sessions WHERE user_id = ? AND started_at < ? AND (ended_at IS NULL OR ended_at > ?) ORDER BY started_at DESC LIMIT 200', [$u['id'], $b, $a]))] : []);
}

function dock_do_duty_add(array $in, array $c): array
{
    $u = dock_user($in, $c);
    dock_duty_check($u, $c, true);
    [$start, $end] = [dock_time($in, 'started_at'), dock_time($in, 'ended_at')];
    if ($end <= $start || strtotime($end) - strtotime($start) > duty_max_hours() * 3600 || $end > now()) {
        dock_fail('ended_at muss nach started_at und in der Vergangenheit liegen; höchstens ' . duty_max_hours() . ' Stunden am Stück.');
    }
    if (scalar('SELECT id FROM duty_sessions WHERE user_id = ? AND started_at < ? AND (ended_at IS NULL OR ended_at > ?)', [$u['id'], $end, $start])) {
        dock_fail('In diesem Zeitraum gibt es schon eine Dienstzeit.');
    }
    $id = insert('duty_sessions', ['user_id' => (int) $u['id'], 'faction_id' => fid(), 'started_at' => $start, 'ended_at' => $end, 'source' => 'api', 'end_source' => 'api', 'note' => int_in($in, 'note'), 'edited_by' => $c['uid'], 'created_at' => now()]);
    dock_log($c, 'duty.correct', 'user', (int) $u['id'], 'Schicht nachgetragen ' . fmt_datetime($start) . ' – ' . fmt_datetime($end));
    return ['id' => $id, 'user_id' => (int) $u['id'], 'seconds' => strtotime($end) - strtotime($start)];
}

// ------------------------------------------------------------ Konten und Organisation

function dock_user_info(array $u): array
{
    $r = rank_by_id((int) $u['rank_id']);
    return ['user_id' => (int) $u['id'], 'username' => $u['username'], 'name' => $u['name'], 'title' => (string) $u['title'], 'badge' => (string) $u['badge_number'], 'faction_id' => (int) $u['faction_id'],
        'rank' => $r ? ['id' => (int) $r['id'], 'name' => $r['name'], 'short' => (string) $r['short'], 'level' => (int) $r['level']] : null,
        'departments' => array_column(all('SELECT d.name FROM departments d JOIN user_departments ud ON ud.department_id = d.id WHERE ud.user_id = ? ORDER BY d.sort, d.name', [$u['id']]), 'name'),
        'qualifications' => array_column(all('SELECT q.name FROM qualifications q JOIN user_qualifications uq ON uq.qualification_id = q.id WHERE uq.user_id = ? ORDER BY q.name', [$u['id']]), 'name'),
        'citizen_id' => (string) $u['citizen_id'], 'discord_id' => (string) $u['discord_id'], 'phone' => (string) $u['phone'], 'active' => (bool) $u['active'],
        'on_duty' => (bool) scalar('SELECT id FROM duty_sessions WHERE user_id = ? AND ended_at IS NULL', [$u['id']])];
}

function dock_do_users(array $in, array $c): array
{
    $where = dock_where(dock_ids($in, $c), 'u');
    $params = [];
    if (!int_flag($in, 'inactive')) {
        $where .= ' AND u.active = 1';
    }
    if (($q = int_in($in, 'q', 100)) !== '') {
        $where .= ' AND (u.name LIKE ? OR u.username LIKE ? OR u.badge_number LIKE ?)';
        array_push($params, like($q), like($q), like($q));
    }
    if (($r = int_in($in, 'rank')) !== '') {
        $where .= ' AND u.rank_id IN (SELECT id FROM ranks WHERE id = ? OR LOWER(name) = LOWER(?) OR LOWER(short) = LOWER(?))';
        array_push($params, ctype_digit($r) ? (int) $r : 0, $r, $r);
    }
    return ['users' => array_map('dock_user_info', all("SELECT u.* FROM users u WHERE $where ORDER BY u.name LIMIT " . dock_limit($in, 200, 500), $params))];
}

function dock_do_user(array $in, array $c): array
{
    $u = dock_user($in, $c, false);
    dock_enter((int) $u['faction_id'], ['spec' => ['module' => '', 'perm' => $c['actor'] && (int) $c['actor']['id'] === (int) $u['id'] ? '' : 'users.view']] + $c);
    return ['user' => dock_user_info($u)];
}

function dock_do_organisation(array $in, array $c): array
{
    $out = [];
    foreach (dock_ids($in, $c) as $fid) {
        if (!$fid) {
            continue;
        }
        set_faction_context($fid);
        $list = fn(string $t) => array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'short' => (string) $r['short']], all("SELECT * FROM $t WHERE active = 1 AND " . fw() . ' ORDER BY sort, name'));
        $out[] = integration_faction_info(faction_by_id($fid)) + ['ranks' => array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'short' => (string) $r['short'], 'level' => (int) $r['level'],
            'protected' => dock_rank_protected($r)], all('SELECT * FROM ranks WHERE ' . fw() . ' ORDER BY level DESC, name')), 'departments' => $list('departments'), 'qualifications' => $list('qualifications')];
    }
    return ['factions' => $out];
}

function dock_rank_protected(array $rank): bool
{
    return array_intersect(rank_permissions((int) $rank['id']), DOCK_LEADER_PERMS) !== [];
}

/** Handelt ein echter, am Tablet angemeldeter Spieler (nicht nur ein Skript „im Namen von“)? */
function dock_real_actor(array $c): bool
{
    return $c['actor'] && empty($c['actor']['_as']);
}

/** Darf dieser Rang vergeben werden? */
function dock_rank_check(array $rank, array $c): void
{
    if ($c['actor'] && (int) $rank['level'] >= user_level($c['actor'])) {
        dock_fail('Den Rang „' . $rank['name'] . '“ darf ' . user_display($c['actor']) . ' nicht vergeben (nur Ränge unter dem eigenen).');
    }
    if (!dock_real_actor($c) && dock_rank_protected($rank)) {
        dock_fail('Der Rang „' . $rank['name'] . '“ verwaltet selbst Konten oder das System. Skripte dürfen ihn nicht vergeben – bitte im Portal erledigen.');
    }
}

/** Darf dieses Konto verwaltet werden? Hauptadministratoren nie, Leitungsränge nur durch angemeldete Vorgesetzte. */
function dock_manage_check(array $u, array $c): void
{
    dock_enter((int) $u['faction_id'], $c);
    if (!empty($u['is_superadmin'])) {
        dock_fail('Hauptadministratoren lassen sich nicht über die Schnittstelle verwalten.');
    }
    $a = $c['actor'];
    if ($a) {
        if ((int) $a['id'] === (int) $u['id']) {
            dock_fail('Das eigene Konto lässt sich nicht verwalten.');
        }
        if (user_level($u) >= user_level($a)) {
            dock_fail($u['name'] . ' hat keinen niedrigeren Rang als ' . user_display($a) . '.');
        }
        if (empty($a['is_superadmin']) && in_array('users.scope_department', user_permissions($a), true) && !array_intersect(user_department_ids((int) $u['id']), user_department_ids((int) $a['id']))) {
            dock_fail($u['name'] . ' gehört nicht zu den Abteilungen von ' . user_display($a) . '.');
        }
    }
    if (!dock_real_actor($c) && ($r = rank_by_id((int) $u['rank_id'])) && dock_rank_protected($r)) {
        dock_fail('Konten mit dem Rang „' . $r['name'] . '“ verwalten selbst Personal oder das System. Skripte dürfen sie nicht ändern.');
    }
}

/** Kontodaten prüfen (nur mitgesendete Felder). */
function dock_user_fields(array $in, int $exceptId): array
{
    $row = dock_text($in, ['username' => 40, 'name' => 190, 'title' => 190, 'phone' => 64, 'department' => 190, 'doctor_number' => 64, 'discord_id' => 32, 'citizen_id' => 64]);
    if (array_key_exists('badge', $in)) {
        $row['badge_number'] = int_in($in, 'badge', 64);
    }
    if (isset($row['name']) && $row['name'] === '') {
        dock_fail('name darf nicht leer sein.');
    }
    if (isset($row['username']) && !preg_match('/^[A-Za-z0-9._\-]{3,40}$/', $row['username'])) {
        dock_fail('username: 3–40 Zeichen, nur Buchstaben, Ziffern sowie . _ -');
    }
    if (isset($row['username']) && scalar('SELECT id FROM users WHERE username = ? AND id <> ?', [$row['username'], $exceptId])) {
        dock_fail('Dieser Benutzername ist bereits vergeben.');
    }
    if (($row['discord_id'] ?? '') !== '' && !preg_match('/^\d{15,21}$/', $row['discord_id'])) {
        dock_fail('discord_id besteht aus 15–21 Ziffern.');
    }
    foreach (['badge_number' => 'Diese Dienstnummer', 'citizen_id' => 'Diese Bürger-ID', 'discord_id' => 'Diese Discord-ID'] as $col => $what) {
        if (($row[$col] ?? '') !== '' && scalar("SELECT id FROM users WHERE $col = ? AND id <> ? AND " . fw(), [$row[$col], $exceptId])) {
            dock_fail($what . ' gehört in dieser Fraktion schon zu einem anderen Konto.');
        }
    }
    return $row;
}

/** Zuordnungen (Abteilungen, Qualifikationen) setzen. $values: Liste aus IDs, Kürzeln oder Namen. Gibt neu hinzugekommene Namen zurück. */
function dock_user_links(int $userId, string $kind, array $values, bool $replace): array
{
    [$table, $link, $col, $what] = $kind === 'departments' ? ['departments', 'user_departments', 'department_id', 'Abteilung'] : ['qualifications', 'user_qualifications', 'qualification_id', 'Qualifikation'];
    $rows = array_map(fn($v) => dock_named($table, is_scalar($v) ? trim((string) $v) : '', $what), $values);
    $have = array_map('intval', array_column(all("SELECT $col FROM $link WHERE user_id = ?", [$userId]), $col));
    if ($replace) {
        q("DELETE FROM $link WHERE user_id = ?", [$userId]);
    }
    $new = [];
    foreach (array_column($rows, null, 'id') as $r) {
        if ($replace || !in_array((int) $r['id'], $have, true)) {
            insert($link, ['user_id' => $userId, $col => (int) $r['id']]);
        }
        if (!in_array((int) $r['id'], $have, true)) {
            $new[] = $r['name'];
        }
    }
    return $new;
}

function dock_do_user_create(array $in, array $c): array
{
    $f = dock_faction($in, $c);
    $rank = dock_named('ranks', int_in($in, 'rank'), 'Rang');
    dock_rank_check($rank, $c);
    if (int_in($in, 'username') === '') {
        $base = trim(preg_replace('/[^a-z0-9]+/', '.', strtolower(strtr(int_in($in, 'name', 60), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'ae', 'Ö' => 'oe', 'Ü' => 'ue', 'ß' => 'ss']))), '.');
        $base = strlen($base) >= 3 ? substr($base, 0, 34) : 'konto.' . $base;
        for ($n = 1; scalar('SELECT id FROM users WHERE username = ?', [$in['username'] = $base . ($n > 1 ? $n : '')]); $n++);
    }
    $row = dock_user_fields($in, 0);
    $deps = array_values(array_filter((array) ($in['departments'] ?? [])));
    $quals = array_values(array_filter((array) ($in['qualifications'] ?? [])));
    foreach ($deps as $d) {
        dock_named('departments', is_scalar($d) ? (string) $d : '', 'Abteilung'); // vor dem Anlegen prüfen
    }
    foreach ($quals as $d) {
        dock_named('qualifications', is_scalar($d) ? (string) $d : '', 'Qualifikation');
    }
    $pw = generate_password();
    $id = insert('users', $row + ['faction_id' => (int) $f['id'], 'rank_id' => (int) $rank['id'], 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'must_change_password' => 1, 'role' => 'medic', 'active' => 1, 'created_by' => $c['uid'], 'created_at' => now()]);
    dock_user_links($id, 'departments', $deps, true);
    dock_user_links($id, 'qualifications', $quals, true);
    personnel_event($id, 'hire', 'Eintritt als ' . $rank['name'], '', null, false, null, $c['uid']);
    dock_log($c, 'user.create', 'user', $id, $row['username'] . ' – Rang: ' . $rank['name']);
    return ['user' => dock_user_info(one('SELECT * FROM users WHERE id = ?', [$id])), 'username' => $row['username'], 'password' => $pw];
}

/** Rang ändern samt Eintrag in der Personalakte. */
function dock_set_rank(array $u, array $rank, array $c): string
{
    dock_rank_check($rank, $c);
    $old = rank_by_id((int) $u['rank_id']);
    if ((int) ($old['id'] ?? 0) === (int) $rank['id']) {
        return '';
    }
    update('users', (int) $u['id'], ['rank_id' => (int) $rank['id']]);
    personnel_event((int) $u['id'], 'rank', ((int) $rank['level'] > (int) ($old['level'] ?? 0) ? 'Befördert zu ' : 'Rangänderung: ') . $rank['name'], '', null, false, null, $c['uid']);
    return 'Rang: ' . ($old['name'] ?? '–') . ' → ' . $rank['name'];
}

function dock_do_user_update(array $in, array $c): array
{
    $u = dock_user($in, $c, false);
    dock_manage_check($u, $c);
    $id = (int) $u['id'];
    $set = is_array($in['set'] ?? null) ? $in['set'] : dock_fail('set angeben, z. B. set = { badge = \'204\' }');
    $row = dock_user_fields($set, $id);
    $done = [];
    foreach ($row as $k => $v) {
        if ((string) $u[$k] !== (string) $v) {
            $done[] = $k . ': ' . $u[$k] . ' → ' . $v;
        }
    }
    $rank = int_in($set, 'rank') !== '' ? dock_named('ranks', int_in($set, 'rank'), 'Rang') : null;
    if ($rank) {
        dock_rank_check($rank, $c);
    }
    if ($row) {
        update('users', $id, $row);
    }
    if ($rank && ($t = dock_set_rank($u, $rank, $c)) !== '') {
        $done[] = $t;
    }
    foreach (['departments' => ['departments', true], 'qualifications' => ['qualifications', true], 'add_qualifications' => ['qualifications', false]] as $k => [$kind, $replace]) {
        if (is_array($set[$k] ?? null)) {
            $new = dock_user_links($id, $kind, array_values($set[$k]), $replace);
            if ($new && $kind === 'qualifications') {
                personnel_event($id, 'qualification', 'Qualifikation erworben: ' . implode(', ', $new), '', null, false, null, $c['uid']);
            }
            $done[] = ($kind === 'departments' ? 'Abteilungen' : 'Qualifikationen') . ' geändert' . ($new ? ' (neu: ' . implode(', ', $new) . ')' : '');
        }
    }
    if ($done) {
        dock_log($c, 'user.update', 'user', $id, $u['username'] . ' – ' . implode('; ', $done));
    }
    return ['changed' => (bool) $done, 'user' => dock_user_info(one('SELECT * FROM users WHERE id = ?', [$id]))];
}

function dock_do_user_rank(array $in, array $c): array
{
    $u = dock_user($in, $c, false);
    dock_manage_check($u, $c);
    if (int_in($in, 'rank') !== '') {
        $rank = dock_named('ranks', int_in($in, 'rank'), 'Rang');
    } else {
        $step = dock_int($in, 'step', -20, 20) ?: dock_fail('rank (Name, Kürzel, ID) oder step (1 = befördern, -1 = zurückstufen) angeben.');
        $level = user_level($u);
        $list = $step > 0 ? all('SELECT * FROM ranks WHERE level > ? AND ' . fw() . ' ORDER BY level, id', [$level]) : all('SELECT * FROM ranks WHERE level < ? AND ' . fw() . ' ORDER BY level DESC, id', [$level]);
        $rank = $list[abs($step) - 1] ?? dock_fail($step > 0 ? 'Darüber gibt es keinen Rang mehr.' : 'Darunter gibt es keinen Rang mehr.');
    }
    $text = dock_set_rank($u, $rank, $c);
    if ($text !== '') {
        dock_log($c, 'user.update', 'user', (int) $u['id'], $u['username'] . ' – ' . $text);
    }
    return ['changed' => $text !== '', 'user' => dock_user_info(one('SELECT * FROM users WHERE id = ?', [$u['id']]))];
}

function dock_do_user_lock(array $in, array $c): array
{
    $u = dock_user($in, $c, false);
    dock_manage_check($u, $c);
    if ($u['active']) {
        if (duty_open_session((int) $u['id'])) {
            duty_set((int) $u['id'], false, 'api', $c['uid']);
        }
        update('users', (int) $u['id'], ['active' => 0, 'deactivated_reason' => int_in($in, 'reason'), 'deactivated_at' => now()]);
        end_sessions((int) $u['id']);
        dock_log($c, 'user.deactivate', 'user', (int) $u['id'], $u['username'] . ': ' . int_in($in, 'reason'));
    }
    return ['user_id' => (int) $u['id'], 'active' => false];
}

function dock_do_user_unlock(array $in, array $c): array
{
    $u = dock_user($in, $c, false);
    dock_manage_check($u, $c);
    if (!$u['active']) {
        update('users', (int) $u['id'], ['active' => 1, 'deactivated_reason' => '', 'deactivated_at' => null]);
        dock_log($c, 'user.reactivate', 'user', (int) $u['id'], (string) $u['username']);
    }
    return ['user_id' => (int) $u['id'], 'active' => true];
}

function dock_do_personnel_add(array $in, array $c): array
{
    $u = dock_user($in, $c, false);
    dock_enter((int) $u['faction_id'], $c);
    $kind = dock_choice($in, 'kind', array_intersect_key(PERSONNEL_KINDS, array_flip(PERSONNEL_MANUAL))) ?? 'note';
    personnel_event((int) $u['id'], $kind, int_in($in, 'title'), int_in($in, 'text', 5000), dock_date($in, 'date') ?: null, int_flag($in, 'confidential'), null, $c['uid']);
    dock_log($c, 'personnel.add', 'user', (int) $u['id'], PERSONNEL_KINDS[$kind][1] . ': ' . int_in($in, 'title'));
    return ['user_id' => (int) $u['id'], 'kind' => $kind];
}

// ------------------------------------------------------------ Dienstplan

function dock_shift_info(array $s): array
{
    $slots = $s['slots'] ?? all('SELECT r.*, u.name, u.title AS user_title, u.badge_number FROM roster_slots r JOIN users u ON u.id = r.user_id WHERE r.shift_id = ? ORDER BY r.created_at', [$s['id']]);
    return ['id' => (int) $s['id'], 'title' => (string) $s['title'], 'department' => (string) ($s['department'] ?? scalar('SELECT name FROM departments WHERE id = ?', [(int) $s['department_id']])), 'starts_at' => $s['starts_at'], 'ends_at' => $s['ends_at'],
        'min_staff' => (int) $s['min_staff'], 'max_staff' => (int) $s['max_staff'], 'note' => (string) $s['note'], 'faction_id' => (int) $s['faction_id'],
        'staff' => array_map(fn($r) => ['user_id' => (int) $r['user_id'], 'name' => user_display(['name' => $r['name'] ?? '', 'title' => $r['user_title'] ?? '']), 'badge' => (string) ($r['badge_number'] ?? ''), 'offered' => $r['status'] === 'offered'], $slots)];
}

function dock_do_roster(array $in, array $c): array
{
    $from = dock_date($in, 'from') ?: date('Y-m-d');
    $to = dock_date($in, 'to') ?: date('Y-m-d', strtotime($from . ' +7 days'));
    $out = [];
    foreach (dock_ids($in, $c) as $fid) {
        if ($fid) {
            set_faction_context($fid);
            $out = array_merge($out, array_map('dock_shift_info', roster_shifts($from . ' 00:00:00', date('Y-m-d 00:00:00', strtotime($to . ' +1 day')))));
        }
    }
    return ['from' => $from, 'to' => $to, 'shifts' => $out];
}

function dock_do_shift_save(array $in, array $c): array
{
    $s = int_in($in, 'id') !== '' ? dock_row('roster_shifts', $in, $c, 'Schicht') : null;
    if (!$s) {
        dock_faction($in, $c);
    }
    $row = dock_text($in, ['title' => 120, 'note' => 190]);
    foreach (['min_staff', 'max_staff'] as $k) {
        if (array_key_exists($k, $in)) {
            $row[$k] = dock_int($in, $k, 0, 50, 0);
        }
    }
    if (int_in($in, 'department') !== '') {
        $row['department_id'] = (int) dock_named('departments', int_in($in, 'department'), 'Abteilung')['id'];
    }
    $start = dock_time($in, 'starts_at') ?? ($s['starts_at'] ?? null);
    $end = dock_time($in, 'ends_at') ?? ($s['ends_at'] ?? null);
    if (!$start || !$end || $end <= $start) {
        dock_fail('starts_at und ein späteres ends_at angeben.');
    }
    $row += ['starts_at' => $start, 'ends_at' => $end];
    if ($s) {
        update('roster_shifts', (int) $s['id'], $row + ['staff_warned' => 0]);
        $id = (int) $s['id'];
        foreach (all('SELECT user_id FROM roster_slots WHERE shift_id = ?', [$id]) as $r) {
            notify_user((int) $r['user_id'], 'roster', 'Schicht geändert: ' . roster_label($row + $s), url('roster', ['week' => substr(week_start($start), 0, 10)]));
        }
    } else {
        $id = insert('roster_shifts', $row + ['title' => '', 'min_staff' => 0, 'max_staff' => 0, 'note' => '', 'created_by' => $c['uid'], 'created_at' => now()]);
    }
    dock_log($c, $s ? 'roster.edit' : 'roster.create', 'roster', $id, roster_label($row + ($s ?? ['title' => ''])));
    return ['id' => $id, 'created' => !$s];
}

function dock_do_shift_delete(array $in, array $c): array
{
    $s = dock_row('roster_shifts', $in, $c, 'Schicht');
    foreach (all('SELECT user_id FROM roster_slots WHERE shift_id = ?', [$s['id']]) as $r) {
        notify_user((int) $r['user_id'], 'roster', 'Schicht entfällt: ' . roster_label($s), url('roster'));
    }
    q('DELETE FROM roster_slots WHERE shift_id = ?', [$s['id']]);
    q('DELETE FROM roster_shifts WHERE id = ?', [$s['id']]);
    dock_log($c, 'roster.delete', 'roster', (int) $s['id'], roster_label($s));
    return ['id' => (int) $s['id']];
}

function dock_do_shift_assign(array $in, array $c): array
{
    dock_row('roster_shifts', $in, $c, 'Schicht');
    $s = roster_shift((int) int_in($in, 'id'));
    $u = dock_user($in, $c);
    if ((int) $u['faction_id'] !== fid()) {
        dock_fail('Dieses Konto gehört nicht zur Fraktion der Schicht.');
    }
    $self = $c['actor'] && (int) $c['actor']['id'] === (int) $u['id'];
    if ($c['actor'] && !$self && !dock_allowed($c, 'roster.manage')) {
        dock_fail('Andere einteilen darf nur die Leitung (Recht roster.manage).');
    }
    $on = !array_key_exists('on', $in) || int_flag($in, 'on');
    if ($on) {
        if ($err = roster_assign($s, (int) $u['id'], !$self)) {
            dock_fail($err);
        }
        if (!$self) {
            notify_user((int) $u['id'], 'roster', 'Du wurdest eingeteilt: ' . roster_label($s), url('roster', ['week' => substr(week_start($s['starts_at']), 0, 10)]));
        }
    } else {
        if ($self && roster_locked($s) && !dock_allowed($c, 'roster.manage')) {
            dock_fail('So kurz vor Beginn ist Austragen nicht mehr möglich.');
        }
        q('DELETE FROM roster_slots WHERE shift_id = ? AND user_id = ?', [$s['id'], $u['id']]);
    }
    dock_log($c, $on ? 'roster.assign' : 'roster.leave', 'roster', (int) $s['id'], roster_label($s) . ': ' . user_display($u));
    return ['shift' => dock_shift_info(one('SELECT * FROM roster_shifts WHERE id = ?', [$s['id']]))];
}

// ------------------------------------------------------------ Aushänge und Nachrichten

function dock_announcement_info(array $a): array
{
    return ['id' => (int) $a['id'], 'title' => $a['title'], 'content' => (string) $a['content'], 'important' => $a['priority'] === 'important', 'require_ack' => (bool) $a['require_ack'], 'expires_at' => $a['expires_at'],
        'author' => (string) scalar('SELECT name FROM users WHERE id = ?', [(int) $a['created_by']]), 'created_at' => $a['created_at'], 'faction_id' => (int) $a['faction_id']];
}

function dock_do_announcements(array $in, array $c): array
{
    return ['announcements' => array_map('dock_announcement_info', all('SELECT * FROM announcements WHERE archived = 0 AND min_level = 0 AND department_id IS NULL AND (expires_at IS NULL OR expires_at > ?) AND '
        . dock_where(dock_ids($in, $c)) . ' ORDER BY pinned DESC, id DESC LIMIT ' . dock_limit($in, 20, 100), [now()]))];
}

function dock_do_announcement_create(array $in, array $c): array
{
    dock_faction($in, $c);
    $exp = dock_date($in, 'expires');
    $row = ['title' => int_in($in, 'title'), 'content' => int_in($in, 'content', 20000), 'priority' => int_flag($in, 'important') ? 'important' : 'normal', 'min_level' => dock_int($in, 'min_level', 0, 1000, 0),
        'department_id' => int_in($in, 'department') !== '' ? (int) dock_named('departments', int_in($in, 'department'), 'Abteilung')['id'] : null,
        'require_ack' => int_flag($in, 'require_ack') ? 1 : 0, 'pinned' => int_flag($in, 'pinned') ? 1 : 0, 'expires_at' => $exp ? $exp . ' 23:59:59' : null, 'updated_at' => now()];
    if (!$c['actor']) {
        $row['content'] .= "\n\n— " . dock_label($c);
    }
    $id = insert('announcements', $row + ['created_by' => $c['uid'], 'created_at' => now()]);
    if ($c['uid']) {
        mark_announcement_read($id, $c['uid'], true);
    }
    dock_log($c, 'board.create', 'announcement', $id, $row['title']);
    $n = 0;
    foreach (announcement_audience($row + ['id' => $id]) as $u) {
        notify_user((int) $u['id'], 'board', ($row['require_ack'] ? 'Bitte bestätigen: ' : 'Neuer Aushang: ') . $row['title'], url('board') . '#a' . $id);
        $n++;
    }
    return ['id' => $id, 'notified' => $n];
}

function dock_do_message_send(array $in, array $c): array
{
    $from = $c['actor'] ?? dock_fail('Nachrichten brauchen einen Absender: Spieler (source) oder as = Konto angeben. Für Meldungen ohne Absender gibt es alert.');
    dock_enter((int) $from['faction_id'], $c);
    $to = [];
    foreach ((array) ($in['to'] ?? []) as $v) {
        $u = dock_user_ref(is_scalar($v) ? (string) $v : '') ?? dock_fail('to: Konto „' . (is_scalar($v) ? $v : '?') . '“ gibt es in dieser Fraktion nicht.');
        $to[] = (int) $u['id'];
    }
    if (int_in($in, 'department') !== '') {
        $dep = dock_named('departments', int_in($in, 'department'), 'Abteilung');
        $to = array_merge($to, array_map('intval', array_column(all('SELECT ud.user_id FROM user_departments ud JOIN users u ON u.id = ud.user_id WHERE ud.department_id = ? AND u.active = 1', [$dep['id']]), 'user_id')));
    }
    $to = array_values(array_diff(array_unique($to), [(int) $from['id']]));
    if (!$to) {
        dock_fail('to (Liste von Konten) oder department angeben.');
    }
    $tid = start_thread(int_in($in, 'subject'), int_in($in, 'body', 10000), $to, (int) $from['id']);
    dock_log($c, 'messages.send', 'thread', $tid, int_in($in, 'subject') . ' an ' . count($to) . ' Empfänger');
    foreach ($to as $uid) {
        notify_user($uid, 'message', 'Neue Nachricht von ' . user_display($from) . ': ' . int_in($in, 'subject'), url('messages', ['id' => $tid]));
    }
    return ['thread_id' => $tid, 'recipients' => count($to)];
}
