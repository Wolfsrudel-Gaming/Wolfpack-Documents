<?php
/**
 * Terminal am Hacking-PC (im Spiel): vier Sicherheitsstufen, danach kurz Zugriff auf das Behördennetz.
 * Zugang nur über den einmaligen Sitzungsschlüssel aus der Resource. Alles wird in app/hack.php geprüft und im internen Protokoll festgehalten;
 * diese Seite zeigt nur an.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

header('Cache-Control: no-store');
$session = is_string($_REQUEST['s'] ?? null) ? $_REQUEST['s'] : '';
$h = hack_by_session($session);
if (!$h) {
    http_response_code(404);
    exit('<!doctype html><html lang="de"><meta charset="utf-8"><title>~/ghost</title><link rel="stylesheet" href="assets/css/hack.css"><body><main class="hk-main narrow"><h1>Keine Verbindung</h1><p>Diese Sitzung gibt es nicht mehr.</p><p><button class="hk-btn go" type="button" data-leave>Rechner verlassen</button></p></main><script src="assets/js/hack.js"></script></body></html>');
}
$cfg = hack_settings();
$fid = (int) $h['faction_id'];
$fid && set_faction_context($fid);
$msg = '';
$good = false;
$errors = [];
$str = fn(string $k, int $max = 190) => is_string($_REQUEST[$k] ?? null) ? mb_substr(trim($_REQUEST[$k]), 0, $max) : '';
$num = fn(string $k) => (int) $str($k, 12);
$view = $str('v', 16);
$do = is_post() ? $str('a', 16) : '';

if ($do === 'target') {
    $h = hack_target($h, $num('f'));
    $fid = (int) $h['faction_id'];
    $fid && set_faction_context($fid);
} elseif ($do === 'answer' && $h['status'] === 'session') {
    [$h, $msg] = hack_answer($h, $str('x', 400));
} elseif ($do === 'quit' && hack_open($h)) {
    $h = hack_end($h, $h['status'] === 'access' ? 'done' : 'aborted');
} elseif ($do !== '' && $h['status'] === 'access') {
    $left = hack_changes_left($h) > 0;
    if ($do === 'answer') {
        [$h, $msg, $good] = hack_wipe_answer($h, $str('x', 400));
        $view = 'traces';
    } elseif ($do === 'wipe' || $do === 'mask') {
        $h = hack_wipe_start($h, $num('t'), $do);
        $view = 'traces';
    } elseif ($do === 'cancel') {
        $h = hack_save($h, ['state' => null]) ?? hack_by_id((int) $h['id']);
        $view = 'traces';
    } elseif (!$left) {
        $msg = 'Mehr Änderungen lässt die Verbindung nicht zu.';
    } elseif ($do === 'newdoc' && $cfg['create'] === 1) {
        [$id, $errors] = hack_create_document((int) $h['id'], $fid, $str('type', 64), ['person' => ['record_id' => $num('r')] + (array) ($_POST['p'] ?? []), 'holder' => $_POST['h'] ?? [], 'fields' => $_POST['d'] ?? [], 'issuer_id' => $num('i'), 'date' => $str('date', 10)]);
        if ($id) {
            $n = one('SELECT number, verify_code FROM documents WHERE id = ?', [$id]);
            $h = hack_step($h, 'create_document', ['logged' => 1]);
            [$msg, $good, $view] = ['Dokument ' . $n['number'] . ' ist hinterlegt. Prüfcode ' . $n['verify_code'] . '.', true, ''];
        } else {
            $view = 'newdoc';
        }
    } elseif ($do === 'newentry' && $cfg['create'] === 1) {
        [$id, $errors] = hack_create_entry((int) $h['id'], $fid, ['person' => ['record_id' => $num('r')] + (array) ($_POST['p'] ?? []), 'type' => $str('type', 64), 'title' => $str('title'), 'content' => $str('content', 20000), 'issuer_id' => $num('i'), 'date' => $str('date', 10)]);
        if ($id) {
            $h = hack_step($h, 'create_entry', ['logged' => 1]);
            [$msg, $good, $view] = ['Eintrag ist in der Akte.', true, ''];
        } else {
            $view = 'newentry';
        }
    } elseif ($do === 'deldoc' && $cfg['delete'] === 1 && ($d = fone('documents', $num('id'))) && isset(hack_types($fid)[$d['type']])) {
        hack_delete_document((int) $h['id'], $d);
        $h = hack_step($h, 'delete_document', ['logged' => 1]);
        [$msg, $good, $view] = ['Dokument ' . $d['number'] . ' ist gelöscht.', true, ''];
    } elseif ($do === 'delentry' && $cfg['delete'] === 1 && ($en = fone('entries', $num('id'))) && (!$en['confidential'] || $cfg['confidential'] === 1)) {
        hack_delete_entry((int) $h['id'], $en);
        $h = hack_step($h, 'delete_entry', ['logged' => 1]);
        [$msg, $good, $view] = ['Eintrag ist gelöscht.', true, 'record'];
        $_REQUEST['id'] = (string) $en['patient_id'];
    }
}

// Lesen im System
$rows = $docs = $entries = $staff = [];
$record = $doc = null;
$term = $str('q', 80);
$canRead = $cfg['read'] === 1;
if ($h['status'] === 'access') {
    if (($view === 'records' || $view === 'docs') && mb_strlen($term) >= 2 && $canRead) {
        $rows = $view === 'records' ? hack_find_records($term) : hack_find_documents($term);
        $h = hack_step($h, 'search', ['label' => ($view === 'records' ? 'Akten: ' : 'Dokumente: ') . $term, 'details' => count($rows) . ' Treffer']);
    } elseif ($view === 'record' && $canRead && ($record = one('SELECT * FROM patients WHERE id = ? AND merged_into IS NULL AND ' . fw(), [$num('id')]))) {
        $h = hack_step($h, 'view_record', ['object_type' => 'patient', 'object_id' => (int) $record['id'], 'label' => patient_name($record)]);
        $entries = all('SELECT e.*, u.name AS author FROM entries e LEFT JOIN users u ON u.id = e.created_by WHERE e.patient_id = ? ORDER BY e.occurred_at DESC, e.id DESC LIMIT 60', [$record['id']]);
        $docs = all('SELECT * FROM documents WHERE patient_id = ? ORDER BY issued_at DESC LIMIT 60', [$record['id']]);
    } elseif ($view === 'doc' && $canRead && ($doc = fone('documents', $num('id')))) {
        $h = hack_step($h, 'view_document', ['object_type' => 'document', 'object_id' => (int) $doc['id'], 'number' => $doc['number'], 'label' => doc_type($doc['type'])['title'] ?? $doc['type']]);
    } elseif ($view === 'staff' && $canRead) {
        $staff = hack_issuers($fid, '');
        $h = hack_step($h, 'staff', ['label' => 'Personal']);
    }
}
$status = $h['status'];
$trace = hack_trace($h);
$level = HACK_LEVELS[$h['level']];
$link = fn(array $p) => e('hack.php?' . http_build_query(['s' => $session] + $p));
$form = fn(string $a, array $hidden = []) => '<form method="post" action="hack.php"><input type="hidden" name="s" value="' . e($session) . '"><input type="hidden" name="a" value="' . e($a) . '">'
    . implode('', array_map(fn($k, $v) => '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">', array_keys($hidden), $hidden));
$docTitle = fn(array $d) => doc_type($d['type'])['title'] ?? $d['type'];
$person = function (?array $sel) use ($cfg): string {
    $v = fn(string $k) => e(is_string($_POST['p'][$k] ?? null) ? $_POST['p'][$k] : '');
    if ($sel) {
        return '<p class="hk-pick">Akte <b>' . str_pad((string) $sel['id'], 6, '0', STR_PAD_LEFT) . '</b> ' . e(patient_name($sel)) . '</p>';
    }
    return '<div class="hk-two"><label>Vorname<input name="p[first_name]" value="' . $v('first_name') . '"></label><label>Nachname<input name="p[last_name]" value="' . $v('last_name') . '"></label>'
        . '<label>Geburtsdatum<input type="date" name="p[dob]" value="' . $v('dob') . '"></label><label>Geschlecht<select name="p[gender]"><option value="">–</option><option value="m">männlich</option><option value="w">weiblich</option></select></label>'
        . '<label>Bürger-ID<input name="p[citizen_id]" value="' . $v('citizen_id') . '"></label><label>Anschrift<input name="p[address]" value="' . $v('address') . '"></label></div><p class="hk-hint">Gibt es zu Bürger-ID oder Name schon eine Akte, wird sie benutzt, sonst entsteht eine neue.</p>';
};
$issuerSelect = function (array $list) use ($num): string {
    return '<option value="">– wählen –</option>' . implode('', array_map(fn($u) => '<option value="' . (int) $u['id'] . '"' . selected($u['id'], $num('i')) . '>' . e(user_display($u) . (user_rank_name($u) !== '' ? ' (' . user_rank_name($u) . ')' : '')) . '</option>', $list));
};
$dateField = '<label>Datum (leer = jetzt)<input type="date" name="date" value="' . e($str('date', 10)) . '" max="' . date('Y-m-d') . '" min="' . date('Y-m-d', time() - $cfg['backdate'] * 86400) . '"></label>';
$puzzle = hack_public_state($h);
?><!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="robots" content="noindex">
<title>~/ghost</title>
<link rel="stylesheet" href="assets/css/document.css?v=<?= e(SAMS_VERSION) ?>">
<link rel="stylesheet" href="assets/css/hack.css?v=<?= e(SAMS_VERSION) ?>">
</head>
<body class="hk-<?= e($status) ?>" data-session="<?= e($session) ?>">
<header class="hk-top">
    <b>ghost@relay</b><span><?= $fid ? e(faction_by_id($fid)['name'] ?? '') : 'kein Ziel' ?></span>
    <?php if (hack_open($h) && $fid): ?>
    <div class="hk-trace" title="Bei 100 % ist dein Anschluss ermittelt"><span>Rückverfolgung</span><i><em id="trace" data-trace="<?= round($trace, 2) ?>" data-rate="<?= $status === 'session' ? $level['rate'] : 0 ?>" style="width:<?= round($trace, 1) ?>%"></em></i><output id="trace-n"><?= (int) round($trace) ?> %</output></div>
    <?php endif; ?>
    <?php if ($status === 'access'): ?><span class="hk-clock" id="clock" data-left="<?= max(0, strtotime($h['expires_at']) - time()) ?>"></span><?php endif; ?>
    <?php if (hack_open($h)): ?><?= $form('quit') ?><button class="hk-btn">Trennen</button></form><?php endif; ?>
</header>
<?php if ($msg !== ''): ?><p class="hk-msg <?= $good ? 'good' : 'bad' ?>" role="status"><?= e($msg) ?></p><?php endif; ?>
<?php foreach ($errors as $er): ?><p class="hk-msg bad"><?= e($er) ?></p><?php endforeach; ?>

<?php if ($status === 'session' && (int) $h['stage'] === 0): ?>
<main class="hk-main narrow">
    <h1>Ziel wählen</h1>
    <p>Das Behördennetz hat vier Sicherheitsstufen. Sobald du verbunden bist, läuft die Rückverfolgung: <?= e(rtrim(rtrim(number_format($level['rate'], 1, ',', ''), '0'), ',')) ?> % je Minute und <?= (int) $level['miss'] ?> % für jeden Fehler. Bei 100 % kennt die Polizei deinen Anschluss.</p>
    <div class="hk-targets"><?php foreach (array_keys(json_decode((string) $h['targets'], true) ?: []) as $id): ?><?= $form('target', ['f' => (string) $id]) ?><button class="hk-target"><b><?= e(faction_by_id((int) $id)['name'] ?? '') ?></b><span>verbinden</span></button></form><?php endforeach; ?></div>
</main>

<?php elseif ($status === 'session'): $stage = (int) $h['stage']; ?>
<nav class="hk-steps"><?php foreach (HACK_STAGES as $k => $name): ?><span class="<?= $k < $stage ? 'done' : ($k === $stage ? 'on' : '') ?>"><?= $k ?> <?= e($name) ?></span><?php endforeach; ?></nav>
<main class="hk-main">
<?php if ($stage === 1): ?>
    <h1>Firewall <small>Paket <?= (int) $h['round'] ?> von <?= (int) $level['rounds'] ?></small></h1>
    <p>Die Regeln gelten von oben nach unten, die <b>erste passende</b> entscheidet. Trifft keine zu, wird das Paket abgewiesen. Genau eines kommt durch. Welches?</p>
    <div class="hk-split">
        <table class="hk-table"><thead><tr><th>#</th><th>Aktion</th><th>Zone</th><th>Protokoll</th><th>Port</th><th>Signatur</th></tr></thead><tbody>
        <?php foreach ($puzzle['rules'] as $i => $r): ?><tr class="<?= $r['allow'] ? 'ok' : 'no' ?>"><td><?= $i + 1 ?></td><td><?= $r['allow'] ? 'ERLAUBEN' : 'SPERREN' ?></td><td><?= $r['zone'] === '*' ? 'alle' : e($r['zone']) ?></td><td><?= $r['proto'] === '*' ? 'alle' : e($r['proto']) ?></td><td><?= $r['ports'] ? e(implode(', ', $r['ports'])) : 'alle' ?></td><td><?= $r['signed'] === null ? 'egal' : ($r['signed'] ? 'ja' : 'nein') ?></td></tr><?php endforeach; ?>
        </tbody></table>
        <?= $form('answer') ?><div class="hk-packets"><?php foreach ($puzzle['packets'] as $i => $p): ?><button name="x" value="<?= $i ?>"><b><?= e($p['zone']) ?></b><span><?= e($p['proto']) ?> <?= (int) $p['port'] ?></span><span>Signatur <?= $p['signed'] ? 'ja' : 'nein' ?></span></button><?php endforeach; ?></div></form>
    </div>
<?php elseif ($stage === 2): ?>
    <h1>Zugangscode <small>Versuch <?= count($puzzle['tries']) + 1 ?> von <?= (int) $level['tries'] ?></small></h1>
    <p><?= (int) $level['code'] ?> Zeichen aus <code><?= e(implode(' ', str_split($puzzle['symbols']))) ?></code>, Wiederholungen möglich. <b class="hk-dot full"></b> Zeichen stimmt und steht richtig, <b class="hk-dot"></b> Zeichen kommt vor, steht aber woanders.</p>
    <div class="hk-split code">
        <?= $form('answer') ?><input class="hk-code" name="x" maxlength="<?= (int) $level['code'] ?>" autocomplete="off" autofocus spellcheck="false" aria-label="Code"><button class="hk-btn go">Prüfen</button></form>
        <table class="hk-table tries"><tbody><?php foreach ($puzzle['tries'] as $i => [$g, $a, $b]): ?><tr><td><?= $i + 1 ?></td><td class="hk-guess"><?= e(implode(' ', str_split($g))) ?></td><td aria-label="<?= (int) $a ?> richtig, <?= (int) $b ?> an falscher Stelle"><?= str_repeat('<b class="hk-dot full"></b>', $a) . str_repeat('<b class="hk-dot"></b>', $b) ?></td></tr><?php endforeach; ?></tbody></table>
    </div>
<?php elseif ($stage === 3): ?>
    <h1>Speicherabbild</h1>
    <p>Beginne in der obersten Zeile. Danach wählst du abwechselnd aus der <b>Spalte</b> und der <b>Zeile</b> des letzten Felds, jedes Feld nur einmal. Alle Signaturen müssen lückenlos im Puffer stehen; sie dürfen sich überlappen.</p>
    <?php require SAMS_ROOT . '/app/partials/hack_matrix.php'; ?>
<?php else: ?>
    <h1>Zertifikatskette</h1>
    <p>Ein Klick dreht ein Zertifikat <b>und alle, auf die seine Pfeile zeigen</b>, eine Stelle weiter (nach <?= (int) $puzzle['states'] - 1 ?> kommt 0). Alle müssen auf 0 stehen. Tipp: Fang dort an, wo kein Pfeil mehr ankommt.</p>
    <?php require SAMS_ROOT . '/app/partials/hack_chain.php'; ?>
<?php endif; ?>
</main>

<?php elseif ($status === 'access'): $left = hack_changes_left($h); ?>
<div class="hk-shell">
<nav class="hk-nav">
    <?php $tabs = ($canRead ? ['records' => 'Akten suchen', 'docs' => 'Dokumente suchen', 'staff' => 'Personal'] : []) + ($cfg['create'] === 1 ? ['newdoc' => 'Dokument anlegen'] + (module_enabled('records') ? ['newentry' => 'Akteneintrag anlegen'] : []) : []) + ($cfg['traces'] === 1 && $cfg['wipe'] === 1 && (int) $h['no_traces'] === 0 ? ['traces' => 'Eigene Spuren'] : []); ?>
    <?php foreach ($tabs as $k => $l): ?><a href="<?= $link(['v' => $k]) ?>" class="<?= $view === $k ? 'on' : '' ?>"><?= e($l) ?></a><?php endforeach; ?>
    <p>Änderungen übrig: <b><?= $left ?></b></p>
    <p class="hk-hint">Suchen und Lesen kostet 3 bis 4 % Rückverfolgung, Anlegen und Löschen 10 bis 15 %.</p>
</nav>
<main class="hk-main">
<?php if ($view === 'records' || $view === 'docs'): ?>
    <h1><?= $view === 'records' ? 'Akten suchen' : 'Dokumente suchen' ?></h1>
    <form action="hack.php" class="hk-search"><input type="hidden" name="s" value="<?= e($session) ?>"><input type="hidden" name="v" value="<?= e($view) ?>"><input name="q" value="<?= e($term) ?>" minlength="2" required autofocus placeholder="<?= $view === 'records' ? 'Name oder Bürger-ID' : 'Nummer, Prüfcode oder Name' ?>" aria-label="Suche"><button class="hk-btn go">Suchen</button></form>
    <?php if ($term !== ''): ?><table class="hk-table"><tbody><?php foreach ($rows as $r): ?><tr><?php if ($view === 'records'): ?><td><?= str_pad((string) $r['id'], 6, '0', STR_PAD_LEFT) ?></td><td><a href="<?= $link(['v' => 'record', 'id' => $r['id']]) ?>"><?= e(patient_name($r, true)) ?></a></td><td><?= e(fmt_date($r['dob'])) ?></td><td><?= e($r['citizen_id']) ?></td><?php else: $ps = json_decode((string) $r['patient_snapshot'], true) ?: []; ?><td><?= e($r['number']) ?></td><td><a href="<?= $link(['v' => 'doc', 'id' => $r['id']]) ?>"><?= e($docTitle($r)) ?></a></td><td><?= $ps ? e(patient_name($ps)) : '' ?></td><td><?= e(fmt_date($r['issued_at'])) ?></td><?php endif; ?></tr><?php endforeach; ?>
        <?php if (!$rows): ?><tr><td>Keine Treffer.</td></tr><?php endif; ?></tbody></table><?php endif; ?>
<?php elseif ($record): ?>
    <h1><?= e(patient_name($record)) ?> <small>Akte <?= str_pad((string) $record['id'], 6, '0', STR_PAD_LEFT) ?></small></h1>
    <dl class="hk-facts"><?php foreach (['Geburtsdatum' => fmt_date($record['dob']), 'Bürger-ID' => $record['citizen_id'], 'Telefon' => $record['phone'], 'Anschrift' => $record['address'], 'Beruf' => $record['occupation']] + (faction_kind() === 'medical' ? ['Blutgruppe' => $record['blood_type'], 'Allergien' => $record['allergies']] : []) as $k => $v): if ((string) $v === '') { continue; } ?><div><dt><?= e($k) ?></dt><dd><?= nl($v) ?></dd></div><?php endforeach; ?></dl>
    <?php if ($cfg['create'] === 1 && !$record['archived_at']): ?><p><a class="hk-btn" href="<?= $link(['v' => 'newdoc', 'r' => $record['id']]) ?>">Dokument für diese Person</a> <a class="hk-btn" href="<?= $link(['v' => 'newentry', 'r' => $record['id']]) ?>">Eintrag in diese Akte</a></p><?php endif; ?>
    <h2>Einträge</h2>
    <?php foreach ($entries as $en): $locked = $en['confidential'] && $cfg['confidential'] !== 1; ?><article class="hk-entry"><header><b><?= $locked ? 'Vertraulicher Eintrag' : e($en['title']) ?></b><span><?= e($locked ? '' : $en['type'] . ' · ') ?><?= e(fmt_datetime($en['occurred_at'])) ?><?= $en['author'] ? ' · ' . e($en['author']) : '' ?></span></header><p><?= $locked ? 'Zusätzlich verschlüsselt.' : nl($en['content']) ?></p>
        <?php if (!$locked && $cfg['delete'] === 1 && $left > 0): ?><?= $form('delentry', ['id' => (string) $en['id']]) ?><button class="hk-btn danger" data-confirm="Wirklich löschen">Löschen</button></form><?php endif; ?></article><?php endforeach; ?>
    <?php if (!$entries): ?><p class="hk-hint">Keine Einträge.</p><?php endif; ?>
    <h2>Dokumente</h2>
    <table class="hk-table"><tbody><?php foreach ($docs as $d): ?><tr><td><?= e($d['number']) ?></td><td><a href="<?= $link(['v' => 'doc', 'id' => $d['id']]) ?>"><?= e($docTitle($d)) ?></a></td><td><?= e(fmt_date($d['issued_at'])) ?></td></tr><?php endforeach; ?><?php if (!$docs): ?><tr><td>Keine Dokumente.</td></tr><?php endif; ?></tbody></table>
<?php elseif ($doc): ?>
    <h1><?= e($docTitle($doc)) ?> <small><?= e($doc['number']) ?></small></h1>
    <?php if ($cfg['delete'] === 1 && $left > 0 && isset(hack_types($fid)[$doc['type']])): ?><?= $form('deldoc', ['id' => (string) $doc['id']]) ?><button class="hk-btn danger" data-confirm="Wirklich löschen">Dokument löschen</button></form><?php endif; ?>
    <div class="hk-paper"><?php foreach (['data', 'patient_snapshot', 'issuer_snapshot'] as $k) { $doc[$k] = json_decode((string) $doc[$k], true) ?: []; } ?><?= render_document($doc, $doc['type'] === 'au' ? ['copy' => 'versicherter'] : []) ?></div>
<?php elseif ($view === 'staff'): ?>
    <h1>Personal</h1>
    <table class="hk-table"><tbody><?php foreach ($staff as $u): ?><tr><td><?= e($u['badge_number']) ?></td><td><?= e(user_display($u)) ?></td><td><?= e(user_rank_name($u)) ?></td></tr><?php endforeach; ?></tbody></table>
<?php elseif ($view === 'newdoc' && $cfg['create'] === 1): $types = hack_types($fid); $key = isset($types[$str('type', 64)]) ? $str('type', 64) : ''; $sel = $num('r') ? one('SELECT * FROM patients WHERE id = ? AND archived_at IS NULL AND ' . fw(), [$num('r')]) : null; ?>
    <h1>Dokument anlegen</h1>
    <form action="hack.php" class="hk-search"><input type="hidden" name="s" value="<?= e($session) ?>"><input type="hidden" name="v" value="newdoc"><?php if ($sel): ?><input type="hidden" name="r" value="<?= (int) $sel['id'] ?>"><?php endif; ?><select name="type" data-submit aria-label="Dokumentart"><option value="">– Dokumentart wählen –</option><?php foreach ($types as $k => $t): ?><option value="<?= e($k) ?>"<?= selected($k, $key) ?>><?= e($t['title']) ?></option><?php endforeach; ?></select></form>
    <?php if ($key !== ''): $type = id_access_form(doc_type($key)); $vals = is_array($_POST['d'] ?? null) ? $_POST['d'] : null; $hv = fn(string $k) => e(is_string($_POST['h'][$k] ?? null) ? $_POST['h'][$k] : ''); ?>
    <?= $form('newdoc', ['type' => $key] + ($sel ? ['r' => (string) $sel['id']] : [])) ?><div class="hk-form">
        <?php if (forgery_has_holder($type)): ?><h2>Inhaber/in</h2><div class="hk-two"><label>Vor- und Nachname<input name="h[name]" value="<?= $hv('name') ?>"></label><label>Rang / Funktion<input name="h[rank_name]" value="<?= $hv('rank_name') ?>"></label><label>Abteilung<input name="h[departments]" value="<?= $hv('departments') ?>"></label><label>Dienstnummer<input name="h[badge_number]" value="<?= $hv('badge_number') ?>"></label></div>
        <?php elseif (forgery_has_person($type)): ?><h2>Person</h2><?= $person($sel) ?><?php endif; ?>
        <h2>Ausgestellt von</h2><div class="hk-two"><label>Kennung aus dem Personalstamm<select name="i" required><?= $issuerSelect(hack_issuers($fid, 'documents.issue.' . $key)) ?></select></label><?= $dateField ?></div>
        <h2>Inhalt</h2>
        <?php foreach (forgery_fields($type) as $fl): ?><div class="field"><?= render_field($fl, $vals[$fl['name'] ?? ''] ?? (isset($fl['name']) && $vals === null ? field_default($fl) : '')) ?></div><?php endforeach; ?>
        <p><button class="hk-btn go"<?= $left > 0 ? '' : ' disabled' ?>>Im System hinterlegen</button></p>
    </div></form>
    <?php endif; ?>
<?php elseif ($view === 'newentry' && $cfg['create'] === 1): $sel = $num('r') ? one('SELECT * FROM patients WHERE id = ? AND archived_at IS NULL AND ' . fw(), [$num('r')]) : null; ?>
    <h1>Akteneintrag anlegen</h1>
    <?= $form('newentry', $sel ? ['r' => (string) $sel['id']] : []) ?><div class="hk-form">
        <h2>Person</h2><?= $person($sel) ?>
        <h2>Eintrag</h2><div class="hk-two"><label>Art<select name="type"><?php foreach (entry_types(faction_kind()) as $t): ?><option<?= selected($t, $str('type', 64)) ?>><?= e($t) ?></option><?php endforeach; ?></select></label><label>Verfasst von<select name="i" required><?= $issuerSelect(hack_issuers($fid, 'entries.create')) ?></select></label>
        <label>Titel<input name="title" maxlength="190" required value="<?= e($str('title')) ?>"></label><?= $dateField ?></div>
        <label>Text<textarea name="content" rows="8" required><?= e($str('content', 20000)) ?></textarea></label>
        <p><button class="hk-btn go"<?= $left > 0 ? '' : ' disabled' ?>>In die Akte schreiben</button></p>
    </div></form>
<?php elseif ($view === 'traces'): $traces = hack_traces((int) $h['id']); ?>
    <h1>Eigene Spuren</h1>
    <?php if (!empty($puzzle['trace'])): $t = array_column($traces, null, 'id')[$puzzle['trace']]; ?>
        <p><b><?= e($t['label']) ?></b> <?= $puzzle['mode'] === 'wipe' ? 'verwischen: Alle Signaturen lückenlos in den Puffer, abwechselnd aus Zeile und Spalte, Beginn oben.' : 'verschleiern: Alle Zertifikate auf 0 drehen. Fang dort an, wo kein Pfeil ankommt.' ?> Fehlerfrei fällt es niemandem auf.</p>
        <?php require SAMS_ROOT . '/app/partials/hack_' . ($puzzle['mode'] === 'wipe' ? 'matrix' : 'chain') . '.php'; ?>
        <?= $form('cancel') ?><button class="hk-btn">Aufgeben</button></form>
    <?php else: ?>
        <p>Das sehen die Ermittler der Justiz später. <b>Verwischen</b> entfernt die Zeile, <b>Verschleiern</b> legt eine falsche Fährte. Mit Fehlern bleibt eine Lücke oder eine falsche Prüfsumme zurück.</p>
        <table class="hk-table"><tbody><?php foreach ($traces as $t): ?><tr class="<?= $t['state'] !== 'clear' ? 'done' : '' ?>"><td><?= e(TRACE_KINDS[$t['kind']] ?? '') ?></td><td><?= e($t['state'] === 'masked' ? $t['shown'] : $t['label']) ?></td><td class="hk-act"><?php if ($t['fixed']): ?>nicht erreichbar<?php elseif ($t['state'] !== 'clear'): ?><?= $t['state'] === 'wiped' ? 'verwischt' : 'verschleiert' ?><?= $t['fails'] ? ', unsauber' : '' ?><?php else: ?><?= $form('wipe', ['t' => (string) $t['id']]) ?><button class="hk-btn">Verwischen</button></form><?= $form('mask', ['t' => (string) $t['id']]) ?><button class="hk-btn">Verschleiern</button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table>
    <?php endif; ?>
<?php else: ?>
    <h1>Du bist im System</h1>
    <p>Netz: <?= e(faction_by_id($fid)['name'] ?? '') ?>. Die Verbindung hält <?= (int) $cfg['access_minutes'] ?> Minuten. Was du hier anlegst, ist echt hinterlegt und besteht jede Prüfung. Nur die Person, unter deren Kennung es läuft, weiß von nichts.</p>
    <?php if ($made = hack_status(['status' => 'done'] + $h)): ?><table class="hk-table"><tbody><?php foreach ($made['documents'] as $m): ?><tr><td><?= e($m['number']) ?></td><td><?= e($m['label']) ?></td><td>Prüfcode <?= e($m['verify_code']) ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?>
<?php endif; ?>
</main>
</div>

<?php else: $made = hack_status($h); ?>
<main class="hk-main narrow hk-end">
    <h1><?= e(['done' => 'Verbindung getrennt', 'traced' => 'Zurückverfolgt', 'aborted' => 'Abgebrochen', 'expired' => 'Zeit abgelaufen'][$status] ?? 'Verbindung getrennt') ?></h1>
    <p><?= e(['done' => 'Du bist draußen.', 'traced' => 'Dein Anschluss ist ermittelt. Die Polizei ist unterwegs.', 'aborted' => 'Du hast die Verbindung gekappt, bevor du drin warst.', 'expired' => 'Das Netz hat dich hinausgeworfen.'][$status] ?? '') ?></p>
    <?php if ($made['documents']): ?><table class="hk-table"><tbody><?php foreach ($made['documents'] as $m): ?><tr><td><?= e($m['number']) ?></td><td><?= e($m['label']) ?></td><td>Prüfcode <?= e($m['verify_code']) ?></td></tr><?php endforeach; ?></tbody></table><?php if ($made['prints']): ?><p class="hk-hint">Der Ausdruck liegt gleich im Drucker.</p><?php endif; ?><?php endif; ?>
    <p><button class="hk-btn go" type="button" data-leave>Rechner verlassen</button></p>
</main>
<?php endif; ?>
<script src="assets/vendor/qrcode.js?v=<?= e(SAMS_VERSION) ?>"></script>
<script src="assets/js/document.js?v=<?= e(SAMS_VERSION) ?>"></script>
<script src="assets/js/hack.js?v=<?= e(SAMS_VERSION) ?>"></script>
</body>
</html>
