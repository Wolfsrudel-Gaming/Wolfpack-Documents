<?php
declare(strict_types=1);
defined('SAMS_ROOT') || exit;

/** Andockstellen für Akten, Vorgänge, Dokumente, Ausdruck und Rechnungen. */

// ------------------------------------------------------------ Akten

/** Personendaten für Antworten und Ereignisse; leer bei Rettungsdienst und Kanzlei. */
function dock_who(int $factionId, string $name, string $citizenId, ?int $recordId = null): array
{
    return dock_private($factionId) ? [] : ['person' => $name, 'citizen_id' => $citizenId] + ($recordId ? ['record_id' => $recordId] : []);
}

/** Verweis auf eine Akte (ohne Inhalte). */
function dock_record_ref(array $p): array
{
    return ['record_id' => (int) $p['id']] + dock_who((int) $p['faction_id'], patient_name($p), (string) $p['citizen_id']);
}

function dock_record_info(array $p): array
{
    return dock_record_ref($p) + ['first_name' => $p['first_name'], 'last_name' => $p['last_name'], 'dob' => (string) $p['dob'], 'gender' => (string) $p['gender'], 'phone' => (string) $p['phone'],
        'address' => (string) $p['address'], 'occupation' => (string) $p['occupation'], 'employer' => (string) $p['employer'], 'flags' => (string) $p['flags'],
        'extra' => record_extra($p) ?: new stdClass(), 'archived' => (bool) $p['archived_at'], 'faction_id' => (int) $p['faction_id'], 'url' => base_url() . '/index.php?p=patient&id=' . (int) $p['id']];
}

function dock_do_records(array $in, array $c): array
{
    $where = dock_where(dock_ids($in, $c, true)) . ' AND merged_into IS NULL' . (int_flag($in, 'archived') ? '' : ' AND archived_at IS NULL');
    $params = [];
    if (($q = int_in($in, 'q', 100)) !== '') {
        $where .= ' AND (citizen_id = ? OR ' . (db_driver() === 'sqlite' ? "first_name || ' ' || last_name" : "CONCAT(first_name, ' ', last_name)") . ' LIKE ? OR phone LIKE ?)';
        array_push($params, $q, like($q), like($q));
    }
    if (($cid = int_in($in, 'citizen_id', 64)) !== '') {
        $where .= ' AND citizen_id = ?';
        $params[] = $cid;
    }
    return ['records' => array_map('dock_record_info', all("SELECT * FROM patients WHERE $where ORDER BY last_name, first_name, id LIMIT " . dock_limit($in), $params))];
}

/** Akte zu record_id oder citizen_id (mit faction, wenn mehrere Fraktionen eine führen). */
function dock_record_row(array $in, array $c, bool $write = true): array
{
    if (int_in($in, 'record_id') === '' && int_in($in, 'citizen_id') === '') {
        dock_fail('record_id oder citizen_id angeben.');
    }
    if (int_in($in, 'record_id') === '') {
        $f = dock_faction($in, $c);
        $p = game_record_find(int_in($in, 'citizen_id', 64)) ?? dock_fail('Keine Akte zu dieser Bürger-ID in ' . ($f['short'] ?: $f['name']) . '.');
    } else {
        $p = dock_row('patients', $in, $c, 'Akte', [], 'record_id');
        if ($p['merged_into']) {
            $p = one('SELECT * FROM patients WHERE id = ?', [(int) $p['merged_into']]) ?? dock_fail('Die Akte wurde zusammengeführt.');
        }
    }
    if ($write && $p['archived_at']) {
        dock_fail('Die Akte ist archiviert.');
    }
    return $p;
}

function dock_do_record(array $in, array $c): array
{
    $p = dock_record_row($in, $c, false);
    if (dock_private((int) $p['faction_id'])) {
        dock_fail('Daten aus Rettungsdienst und Kanzlei gibt die Schnittstelle nicht heraus.');
    }
    // Vertrauliche und auf eine Abteilung beschränkte Einträge bleiben im Portal
    $entries = all('SELECT e.*, u.name AS author FROM entries e LEFT JOIN users u ON u.id = e.created_by WHERE e.patient_id = ? AND e.confidential = 0 AND e.department_id IS NULL ORDER BY e.occurred_at DESC, e.id DESC LIMIT ' . dock_limit($in, 20, 100), [$p['id']]);
    return ['record' => dock_record_info($p),
        'entries' => array_map(fn($e) => ['id' => (int) $e['id'], 'type' => $e['type'], 'title' => $e['title'], 'content' => (string) $e['content'], 'occurred_at' => $e['occurred_at'], 'author' => (string) $e['author'], 'case_id' => $e['case_id'] ? (int) $e['case_id'] : null], $entries),
        'cases' => array_map('dock_case_info', all('SELECT * FROM cases WHERE patient_id = ? ORDER BY id DESC LIMIT 50', [$p['id']]))];
}

const DOCK_RECORD_TEXT = ['phone' => 190, 'address' => 5000, 'occupation' => 190, 'employer' => 190, 'insurance' => 190, 'insurance_number' => 190, 'flags' => 5000, 'notes' => 5000,
    'blood_type' => 190, 'height' => 190, 'weight' => 190, 'allergies' => 5000, 'conditions' => 5000, 'medication' => 5000, 'emergency_contact' => 5000, 'organ_donor' => 190];

function dock_do_record_save(array $in, array $c): array
{
    $p = null;
    if (int_in($in, 'record_id') !== '') {
        $p = dock_record_row($in, $c);
    } else {
        dock_faction($in, $c);
        $p = game_record_find(int_in($in, 'citizen_id', 64));
        if ($p && $p['archived_at']) {
            dock_fail('Die Akte ist archiviert.');
        }
    }
    $row = dock_text($in, ['citizen_id' => 64, 'first_name' => 100, 'last_name' => 100] + DOCK_RECORD_TEXT);
    foreach (['first_name' => 'Vorname', 'last_name' => 'Nachname'] as $k => $l) {
        if (($row[$k] ?? ($p[$k] ?? '')) === '') {
            dock_fail($k . ' angeben (' . $l . ').');
        }
    }
    foreach (['dob', 'deceased_at'] as $k) {
        if (($d = dock_date($in, $k)) !== null) {
            $row[$k] = $d;
        }
    }
    if (array_key_exists('gender', $in)) {
        $g = strtolower(int_in($in, 'gender'));
        $row['gender'] = match (true) {
            in_array($g, ['m', 'male', 'mann', 'männlich', '0'], true) => 'm', in_array($g, ['f', 'w', 'female', 'frau', 'weiblich', '1'], true) => 'w', in_array($g, ['d', 'x', 'divers'], true) => 'd', default => '',
        };
    }
    if (array_key_exists('living_will', $in)) {
        $row['living_will'] = int_flag($in, 'living_will') ? 1 : 0;
    }
    if (is_array($in['extra'] ?? null)) { // Zusatzfelder der Fraktionsart (Aliasnamen, Gefährdungshinweise, Führerschein …)
        $extra = $p ? record_extra($p) : [];
        foreach (record_extra_fields() as $f) {
            if (!array_key_exists($f['name'], $in['extra'])) {
                continue;
            }
            $v = $in['extra'][$f['name']];
            if ($f['type'] === 'checkboxes') {
                $extra[$f['name']] = array_values(array_intersect(array_map('strval', array_filter((array) $v, 'is_scalar')), array_map('strval', array_keys($f['options']))));
            } else {
                $extra[$f['name']] = isset($f['options']) && int_in($in['extra'], $f['name']) !== '' ? dock_choice($in['extra'], $f['name'], $f['options']) : int_in($in['extra'], $f['name'], 2000);
            }
        }
        $row['extra'] = json_encode($extra, JSON_UNESCAPED_UNICODE);
    }
    if (($row['citizen_id'] ?? '') !== '' && scalar('SELECT id FROM patients WHERE citizen_id = ? AND id <> ? AND merged_into IS NULL AND ' . fw(), [$row['citizen_id'], $p['id'] ?? 0])) {
        dock_fail('Zu dieser Bürger-ID gibt es schon eine andere Akte.');
    }
    if ($p) {
        update('patients', (int) $p['id'], $row + ['updated_at' => now()]);
        dock_log($c, 'patient.update', 'patient', (int) $p['id'], patient_name($row + $p));
        return ['record_id' => (int) $p['id'], 'created' => false];
    }
    $id = insert('patients', $row + ['citizen_id' => '', 'dob' => '', 'gender' => '', 'created_by' => $c['uid'], 'created_at' => now(), 'updated_at' => now()]);
    dock_log($c, 'patient.create', 'patient', $id, patient_name($row));
    return ['record_id' => $id, 'created' => true];
}

/** Eintrag laden und prüfen, ob er geändert werden darf: Skripte nur eigene (ohne Verfasser), Konten nur ihre oder mit entries.edit_all. */
function dock_entry_row(array $in, array $c): array
{
    $e = dock_row('entries', $in, $c, 'Eintrag', [], 'entry_id');
    $own = $c['actor'] ? (int) $e['created_by'] === (int) $c['actor']['id'] || in_array('entries.edit_all', user_permissions($c['actor']), true) : $e['created_by'] === null;
    if (!$own) {
        dock_fail($c['actor'] ? 'Diesen Eintrag darf nur ändern, wer ihn geschrieben hat.' : 'Skripte dürfen nur Einträge ändern, die ein Skript angelegt hat.');
    }
    $p = one('SELECT * FROM patients WHERE id = ?', [(int) $e['patient_id']]);
    if (!$p || $p['archived_at']) {
        dock_fail('Die Akte ist archiviert.');
    }
    return $e;
}

/** Vorgang einer Akte (case_id oder Vorgangsnummer) für neue Einträge und Dokumente. */
function dock_case_ref(array $in, int $recordId): ?array
{
    $v = int_in($in, 'case', 64) ?: int_in($in, 'case_id');
    if ($v === '') {
        return null;
    }
    $k = one('SELECT * FROM cases WHERE (id = ? OR number = ?) AND ' . fw(), [ctype_digit($v) ? (int) $v : 0, $v]) ?? dock_fail('case: Vorgang nicht gefunden.');
    if ((int) $k['patient_id'] !== $recordId) {
        dock_fail('case: Der Vorgang gehört zu einer anderen Akte.');
    }
    return $k['status'] === 'open' ? $k : dock_fail('case: Der Vorgang ist abgeschlossen.');
}

function dock_do_entry_update(array $in, array $c): array
{
    $e = dock_entry_row($in, $c);
    $row = dock_text($in, ['title' => 190, 'content' => 20000]);
    if (($row['title'] ?? 'x') === '') {
        dock_fail('title darf nicht leer sein.');
    }
    if (int_flag($in, 'append') && isset($row['content'])) {
        $row['content'] = rtrim((string) $e['content']) . "\n\n" . $row['content'];
    }
    if (int_in($in, 'type') !== '') {
        $row['type'] = dock_choice($in, 'type', entry_types());
    }
    if (array_key_exists('confidential', $in)) {
        $row['confidential'] = int_flag($in, 'confidential') ? 1 : 0;
    }
    update('entries', (int) $e['id'], $row + ['updated_at' => now()]);
    dock_log($c, 'entry.update', 'patient', (int) $e['patient_id'], $row['title'] ?? $e['title']);
    return ['entry_id' => (int) $e['id'], 'record_id' => (int) $e['patient_id']];
}

function dock_do_entry_delete(array $in, array $c): array
{
    $e = dock_entry_row($in, $c);
    q('DELETE FROM entries WHERE id = ?', [$e['id']]);
    dock_log($c, 'entry.delete', 'patient', (int) $e['patient_id'], (string) $e['title']);
    return ['entry_id' => (int) $e['id'], 'record_id' => (int) $e['patient_id']];
}

// ------------------------------------------------------------ Vorgänge

function dock_case_info(array $k): array
{
    $base = ['id' => (int) $k['id'], 'number' => $k['number'], 'status' => $k['status'], 'faction_id' => (int) $k['faction_id'], 'created_at' => $k['created_at'], 'closed_at' => $k['closed_at']];
    if (dock_private((int) $k['faction_id'])) {
        return $base;
    }
    $p = one('SELECT * FROM patients WHERE id = ?', [(int) $k['patient_id']]);
    return $base + ['title' => $k['title'], 'kind' => $k['kind'], 'kind_label' => CASE_KINDS[$k['kind']] ?? $k['kind'], 'incident_at' => $k['incident_at'], 'location' => (string) $k['location']] + ($p ? dock_record_ref($p) : []);
}

function dock_do_cases(array $in, array $c): array
{
    $where = dock_where(dock_ids($in, $c, true), 'k');
    $params = [];
    if (($s = dock_choice($in, 'status', ['open' => 'offen', 'closed' => 'abgeschlossen'])) !== null) {
        $where .= ' AND k.status = ?';
        $params[] = $s;
    }
    if (int_in($in, 'citizen_id', 64) !== '') {
        $where .= ' AND k.patient_id IN (SELECT id FROM patients WHERE citizen_id = ?)';
        $params[] = int_in($in, 'citizen_id', 64);
    }
    if (int_in($in, 'record_id') !== '') {
        $where .= ' AND k.patient_id = ?';
        $params[] = (int) int_in($in, 'record_id');
    }
    if (($n = int_in($in, 'number', 64)) !== '') {
        $where .= ' AND k.number = ?';
        $params[] = $n;
    }
    return ['cases' => array_map('dock_case_info', all("SELECT k.* FROM cases k WHERE $where ORDER BY k.id DESC LIMIT " . dock_limit($in), $params))];
}

function dock_case_fields(array $in): array
{
    $row = dock_text($in, ['title' => 190, 'location' => 190, 'incident' => 20000, 'diagnosis' => 5000, 'summary' => 20000]);
    if (($k = dock_choice($in, 'kind', CASE_KINDS)) !== null) {
        $row['kind'] = $k;
    }
    if (int_in($in, 'department') !== '') {
        $row['department_id'] = (int) dock_named('departments', int_in($in, 'department'), 'Abteilung')['id'];
    }
    if ($t = dock_time($in, 'incident_at')) {
        $row['incident_at'] = $t;
    }
    if (($row['title'] ?? 'x') === '') {
        dock_fail('title darf nicht leer sein.');
    }
    return $row;
}

function dock_do_case_create(array $in, array $c): array
{
    $p = dock_record_row($in, $c);
    $row = dock_case_fields($in) + ['kind' => faction_kind() === 'medical' ? 'notfall' : 'sonstiges', 'incident_at' => now(), 'location' => '', 'incident' => '', 'diagnosis' => '', 'summary' => ''];
    $row += ['patient_id' => (int) $p['id'], 'number' => next_case_number(), 'status' => 'open', 'created_by' => $c['uid'], 'created_at' => now(), 'updated_at' => now()];
    $id = insert('cases', $row);
    dock_log($c, 'case.create', 'case', $id, $row['number'] . ' ' . $row['title']);
    q('UPDATE patients SET updated_at = ? WHERE id = ?', [now(), $p['id']]);
    return ['id' => $id, 'number' => $row['number'], 'record_id' => (int) $p['id']];
}

function dock_do_case_update(array $in, array $c): array
{
    $k = dock_row('cases', $in, $c, 'Vorgang', ['number' => 'number']);
    $row = dock_case_fields($in);
    if ($row) {
        update('cases', (int) $k['id'], $row + ['updated_at' => now()]);
        dock_log($c, 'case.update', 'case', (int) $k['id'], $k['number'] . ' ' . ($row['title'] ?? $k['title']));
    }
    $to = dock_choice($in, 'status', ['open' => 'offen', 'closed' => 'abgeschlossen']);
    if ($to !== null && $to !== $k['status']) {
        update('cases', (int) $k['id'], ['status' => $to, 'closed_at' => $to === 'closed' ? now() : null, 'closed_by' => $to === 'closed' ? $c['uid'] : null, 'updated_at' => now()]);
        dock_log($c, $to === 'closed' ? 'case.close' : 'case.reopen', 'case', (int) $k['id'], (string) $k['number']);
    }
    return ['id' => (int) $k['id'], 'number' => $k['number'], 'status' => $to ?? $k['status']];
}

// ------------------------------------------------------------ Dokumente

/** Dokumentarten einer Fraktion, die sich über die Schnittstelle ausstellen lassen. */
function dock_doc_types(): array
{
    return array_filter(document_types(), fn($t) => empty($t['hidden']));
}

function dock_do_document_options(array $in, array $c): array
{
    $f = dock_faction($in, $c);
    $types = dock_doc_types();
    $one = int_in($in, 'type', 64);
    if ($one !== '') {
        $t = $types[$one] ?? dock_fail('Diese Dokumentart gibt es bei ' . ($f['short'] ?: $f['name']) . ' nicht.');
        return ['type' => $one, 'title' => $t['title'], 'person' => ($t['subject'] ?? '') === 'employee' ? 'employee' : (string) ($t['patient'] ?? 'optional'), 'fields' => forgery_field_info($t)['fields']];
    }
    return ['faction' => integration_faction_info($f), 'types' => array_map(fn($k, $t) => ['type' => $k, 'title' => $t['title'], 'category' => $t['category'], 'person' => ($t['subject'] ?? '') === 'employee' ? 'employee' : (string) ($t['patient'] ?? 'optional')],
        array_keys($types), $types)];
}

/** Feldwerte eines Dokuments aufbereiten: Zahlen und Wahrheitswerte als Text, Auswahl auch über die Beschriftung, Vorgaben für fehlende Felder. */
function dock_doc_fields(array $type, array $given): array
{
    $text = fn($v) => is_bool($v) ? ($v ? '1' : '') : (is_scalar($v) ? (string) $v : $v);
    $pick = function (array $options, $v) {
        foreach ($options as $k => $label) {
            if ((string) $k === (string) $v || mb_strtolower((string) $label) === mb_strtolower((string) $v)) {
                return (string) $k;
            }
        }
        return (string) $v;
    };
    $known = [];
    $out = [];
    foreach ($type['fields'] as $f) {
        if (!isset($f['name'])) {
            continue;
        }
        $known[] = $f['name'];
        if (!array_key_exists($f['name'], $given)) {
            $out[$f['name']] = field_default($f);
            continue;
        }
        $v = $text($given[$f['name']]);
        if (is_array($v) && $f['type'] === 'items') {
            $v = array_map(fn($row) => is_array($row) ? array_map($text, $row) : $row, $v);
        } elseif (is_array($v) && $f['type'] === 'bodymap') {
            $v = json_encode($v);
        } elseif (is_array($v)) {
            $v = array_map(fn($x) => isset($f['options']) && is_scalar($x) ? $pick($f['options'], $x) : $text($x), array_values($v));
        } elseif (isset($f['options']) && $v !== '') {
            $v = $f['type'] === 'checkboxes' ? [$pick($f['options'], $v)] : $pick($f['options'], $v);
            if (!is_array($v) && !array_key_exists($v, $f['options'])) {
                dock_fail($f['name'] . ' unbekannt. Möglich: ' . implode(', ', array_keys($f['options'])) . '.');
            }
        } elseif (($f['type'] ?? '') === 'date' && $v !== '') {
            $v = dock_date([$f['name'] => $v], $f['name']);
        }
        $out[$f['name']] = $v;
    }
    if ($unknown = array_diff(array_map('strval', array_keys($given)), $known)) {
        dock_fail('Unbekannte Felder: ' . mb_substr(implode(', ', $unknown), 0, 200) . '. Felder dieser Dokumentart nennt document_options mit type.');
    }
    return $out;
}

/** Aussteller: der Spieler am Tablet oder das Konto aus „as“. Sein Rang muss diese Dokumentart ausstellen dürfen. */
function dock_issue(string $key, array $fields, array $in, array $c): array
{
    $type = doc_type($key);
    if (!$type || !isset(dock_doc_types()[$key])) {
        dock_fail('Diese Dokumentart gibt es in der Fraktion nicht (document_options zeigt alle).');
    }
    $me = $c['actor'] ?? dock_fail('Dokumente brauchen eine ausstellende Person: source (Spieler am Tablet) oder as = Konto angeben.');
    if (!in_array('documents.issue.' . $key, user_permissions($me), true)) {
        dock_fail(user_display($me) . ' darf „' . $type['title'] . '“ nicht ausstellen.');
    }
    [$data, $errors] = collect_fields($type['fields'], dock_doc_fields($type, $fields));
    $patient = $case = null;
    if (($type['subject'] ?? '') === 'employee') {
        $emp = dock_user_field($in, 'employee') ?? dock_fail('employee angeben (Konto, für das das Dokument ausgestellt wird).');
        $data['_employee'] = employee_snapshot($emp);
    } elseif (int_in($in, 'record_id') !== '' || int_in($in, 'citizen_id') !== '') {
        $patient = int_in($in, 'record_id') !== '' ? one('SELECT * FROM patients WHERE id = ? AND merged_into IS NULL AND ' . fw(), [(int) int_in($in, 'record_id')]) : game_record_find(int_in($in, 'citizen_id', 64));
        if (!$patient || $patient['archived_at']) {
            dock_fail($patient ? 'Die Akte ist archiviert.' : 'Keine Akte zu dieser Person. record_save legt sie an.');
        }
        $case = dock_case_ref($in, (int) $patient['id']);
    } elseif (($type['patient'] ?? '') === 'required') {
        dock_fail('citizen_id oder record_id angeben: Diese Dokumentart braucht eine Akte.');
    }
    if ($p = identity_problem($key, $patient, $data)) {
        $errors[] = $p;
    }
    if ($key === 'rechnung') {
        $errors = array_merge($errors, invoice_item_errors($data));
    }
    if (!empty($data['au_since']) && !empty($data['au_until']) && $data['au_until'] < $data['au_since']) {
        $errors[] = 'Das Ende der Arbeitsunfähigkeit liegt vor dem Beginn.';
    }
    if ($errors) {
        dock_fail(implode(' ', $errors));
    }
    if (locations()) {
        $data['_location'] = user_location_id($me);
    }
    if (needs_approval($key, $me)) {
        $draft = insert('document_drafts', ['type' => $key, 'patient_id' => $patient['id'] ?? null, 'case_id' => $case['id'] ?? null, 'data' => json_encode($data, JSON_UNESCAPED_UNICODE), 'signature' => '',
            'status' => 'pending', 'owner_id' => (int) $me['id'], 'note' => '', 'submitted_by' => (int) $me['id'], 'submitted_at' => now(), 'created_by' => (int) $me['id'], 'created_at' => now(), 'updated_at' => now()]);
        dock_log($c, 'draft.submit', 'document', null, $type['short'] . ' Entwurf #' . $draft . ' zur Freigabe');
        $by = doc_type_config($key)['approval_by'];
        notify_users_with('documents.approve', 'approval', 'Freigabe angefragt: ' . $type['title'] . ' von ' . user_display($me), url('draft', ['id' => $draft]), fn($u) => user_level($u) >= $by && (int) $u['id'] !== (int) $me['id']);
        return ['pending' => true, 'draft_id' => $draft];
    }
    $id = issue_document($type, $patient, $case, $data, $me);
    dock_log($c, 'document.api', 'document', $id, $type['short'] . ' über die Schnittstelle ausgestellt');
    return ['pending' => false] + dock_document_ref(one('SELECT * FROM documents WHERE id = ?', [$id]));
}

function dock_document_ref(array $d): array
{
    return ['id' => (int) $d['id'], 'number' => $d['number'], 'type' => $d['type'], 'title' => doc_type($d['type'])['title'] ?? $d['type'], 'status' => $d['status'], 'issued_at' => $d['issued_at'],
        'valid_until' => (string) $d['valid_until'], 'verify_code' => $d['verify_code'], 'verify_url' => verify_url($d['verify_code'])];
}

function dock_do_document_create(array $in, array $c): array
{
    dock_faction($in, $c);
    $res = dock_issue(int_in($in, 'type', 64), is_array($in['fields'] ?? null) ? $in['fields'] : [], $in, $c);
    if (int_in($in, 'printer') !== '' && !$res['pending']) {
        $res['print'] = dock_print(one('SELECT * FROM documents WHERE id = ?', [$res['id']]), $in, $c);
    }
    return $res;
}

/** Dokument über document_id, number oder code (Prüfcode). */
function dock_document_row(array $in, array $c): array
{
    return dock_row('documents', $in, $c, 'Dokument', ['number' => 'number', 'code' => 'verify_code'], 'document_id');
}

function dock_do_document_revoke(array $in, array $c): array
{
    $d = dock_document_row($in, $c);
    if ($c['actor']) {
        $perms = user_permissions($c['actor']);
        if (!in_array('documents.revoke.all', $perms, true) && !(in_array('documents.revoke.own', $perms, true) && (int) $d['issued_by'] === (int) $c['actor']['id'])) {
            dock_fail(user_display($c['actor']) . ' darf dieses Dokument nicht stornieren.');
        }
    }
    if ($d['status'] === 'revoked') {
        dock_fail('Das Dokument ist bereits storniert.');
    }
    $reason = int_in($in, 'reason', 1000);
    q('UPDATE documents SET status = ?, revoked_reason = ?, revoked_by = ?, revoked_at = ? WHERE id = ?', ['revoked', $reason, $c['uid'], now(), $d['id']]);
    dock_log($c, 'document.revoke', 'document', (int) $d['id'], $reason);
    wanted_close_for_document((int) $d['id'], 'Dokument storniert: ' . $reason);
    game_bill_cancel_for((int) $d['id']);
    fitness_revoke_for((int) $d['id']);
    integration_document_event('document.revoked', (int) $d['id'], $reason);
    return dock_document_ref(['status' => 'revoked'] + $d);
}

function dock_do_printers(array $in, array $c): array
{
    return ['printers' => array_map(fn($p) => ['id' => (int) $p['id'], 'name' => $p['name'], 'location' => (string) ($p['location'] ?? ''), 'server' => game_server_label($p['server_id'] ? (int) $p['server_id'] : null), 'faction_id' => (int) $p['faction_id']],
        all('SELECT * FROM printers WHERE active = 1 AND ' . dock_where(dock_ids($in, $c)) . dock_printer_scope($c) . ' ORDER BY name'))];
}

/** Im Spiel nur die Drucker dieses Servers (Staat), von außen alle. */
function dock_printer_scope(array $c): string
{
    return !$c['integ'] && ($id = game_server_id()) ? ' AND server_id = ' . $id : '';
}

function dock_print(array $doc, array $in, array $c): array
{
    if ($doc['status'] === 'revoked') {
        dock_fail('Stornierte Dokumente können nicht gedruckt werden.');
    }
    $v = int_in($in, 'printer');
    $printer = one('SELECT * FROM printers WHERE active = 1 AND (id = ? OR LOWER(name) = LOWER(?)) AND ' . fw() . dock_printer_scope($c), [ctype_digit($v) ? (int) $v : 0, $v]) ?? dock_fail('printer: Drucker nicht gefunden oder ausgeschaltet (printers zeigt alle).');
    $variants = print_variants($doc['type']);
    $variant = int_in($in, 'variant', 32) !== '' ? dock_choice($in, 'variant', $variants) : (string) array_key_first($variants);
    $copies = dock_int($in, 'copies', 1, 5, 1);
    $id = insert('print_jobs', ['document_id' => (int) $doc['id'], 'printer_id' => (int) $printer['id'], 'copy_variant' => $variant, 'copies' => $copies, 'status' => 'queued', 'requested_by' => $c['uid'], 'requested_at' => now()]);
    dock_log($c, 'document.print', 'document', (int) $doc['id'], $doc['number'] . ' → ' . $printer['name'] . ' (' . $copies . '×)');
    return ['job_id' => $id, 'printer' => $printer['name'], 'copies' => $copies];
}

function dock_do_document_print(array $in, array $c): array
{
    return dock_print(dock_document_row($in, $c), $in, $c);
}

// ------------------------------------------------------------ Rechnungen

function dock_invoice_info(array $d): array
{
    $p = json_decode((string) $d['patient_snapshot'], true) ?: [];
    return ['id' => (int) $d['id'], 'number' => $d['number'], 'amount' => (int) $d['amount_cents'] / 100, 'pay_status' => (string) $d['pay_status'], 'status' => $d['status'], 'dunning_level' => (int) $d['dunning_level'],
        'issued_at' => $d['issued_at'], 'paid_at' => $d['paid_at'], 'faction_id' => (int) $d['faction_id']] + integration_person_part((int) $d['faction_id'], $p);
}

function dock_do_invoices(array $in, array $c): array
{
    $where = "d.type = 'rechnung' AND " . dock_where(dock_ids($in, $c, true), 'd');
    $params = [];
    if (($s = dock_choice($in, 'pay_status', PAY_STATUS)) !== null) {
        $where .= " AND d.pay_status = ? AND d.status <> 'revoked'";
        $params[] = $s;
    }
    if (int_in($in, 'citizen_id', 64) !== '') {
        $where .= ' AND d.patient_id IN (SELECT id FROM patients WHERE citizen_id = ?)';
        $params[] = int_in($in, 'citizen_id', 64);
    }
    $rows = array_map('dock_invoice_info', all("SELECT d.* FROM documents d WHERE $where ORDER BY d.id DESC LIMIT " . dock_limit($in), $params));
    return ['invoices' => $rows, 'sum' => round(array_sum(array_column($rows, 'amount')), 2)];
}

function dock_do_invoice_create(array $in, array $c): array
{
    dock_faction($in, $c);
    $items = [];
    foreach (is_array($in['items'] ?? null) ? array_values($in['items']) : [] as $it) {
        $it = is_array($it) ? $it : ['text' => $it];
        $text = int_in($it, 'text', 500);
        $price = int_in($it, 'price') !== '' ? int_in($it, 'price') : (string) (($p = price_lookup($text)) ? number_format((int) $p['price_cents'] / 100, 2, '.', '') : '');
        if ($text === '' || $price === '') {
            dock_fail('items: Jede Position braucht text und price (price entfällt, wenn die Leistung in der Gebührenordnung steht).');
        }
        $items[] = ['text' => $text, 'qty' => int_in($it, 'qty') ?: '1', 'price' => $price, 'reason' => int_in($it, 'reason', 500)];
    }
    $fields = ['items' => $items];
    foreach (['recipient', 'service_date', 'due_days', 'tax', 'note', 'paid'] as $k) {
        if (int_in($in, $k, 5000) !== '') {
            $fields[$k] = $in[$k];
        }
    }
    if (int_in($in, 'record_id') === '' && int_in($in, 'citizen_id') !== '' && !game_record_find(int_in($in, 'citizen_id', 64))) {
        $fields['recipient'] ??= int_in($in, 'name') !== '' ? int_in($in, 'name') . "\n(Bürger-ID " . int_in($in, 'citizen_id', 64) . ')' : dock_fail('Keine Akte zu dieser Person: name mitsenden oder zuerst record_save aufrufen.');
        unset($in['citizen_id']);
    }
    $res = dock_issue('rechnung', $fields, $in, $c);
    if (!$res['pending']) {
        $doc = one('SELECT * FROM documents WHERE id = ?', [$res['id']]);
        $res += ['amount' => (int) $doc['amount_cents'] / 100, 'pay_status' => $doc['pay_status']];
        if (int_flag($in, 'send')) {
            $problem = game_bill_problem($doc);
            $res += $problem === '' ? ['sent' => true, 'bill_id' => game_bill_send($doc, (int) $c['uid'])] : ['sent' => false, 'send_error' => $problem];
        }
    }
    return $res;
}

function dock_do_invoice_status(array $in, array $c): array
{
    $d = dock_document_row($in, $c);
    if ($d['type'] !== 'rechnung' || $d['status'] === 'revoked') {
        dock_fail('Nur für gültige Rechnungen.');
    }
    $to = dock_choice($in, 'pay_status', PAY_STATUS);
    $row = match ($to) {
        'paid' => ['pay_status' => 'paid', 'paid_at' => now()],
        'dunned' => ['pay_status' => 'dunned', 'dunning_level' => min(3, (int) $d['dunning_level'] + 1), 'dunned_at' => now()],
        default => ['pay_status' => 'open', 'paid_at' => null],
    };
    update('documents', (int) $d['id'], $row + ['pay_note' => int_in($in, 'note')]);
    if ($to === 'paid') {
        game_bill_cancel_for((int) $d['id']);
    }
    dock_log($c, 'invoice.status', 'document', (int) $d['id'], $d['number'] . ' → ' . ($to === 'dunned' ? $row['dunning_level'] . '. Mahnung' : PAY_STATUS[$to][1]));
    return dock_invoice_info(one('SELECT * FROM documents WHERE id = ?', [$d['id']]));
}
