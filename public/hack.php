<?php
/**
 * Terminal am Hacking-PC (im Spiel): simulierte Konsole mit vier Sicherheitsstufen, danach kurz Zugriff auf das Behördennetz.
 * Zugang nur über den einmaligen Sitzungsschlüssel aus der Resource. Befehle prüft app/hackshell.php, alles steht im internen Protokoll;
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

// Konsole: eine Zeile oder eine Datei aus dem Editor, Antwort als JSON
if ($do === 'cmd' || $do === 'save') {
    $raw = is_string($_POST['x'] ?? null) ? $_POST['x'] : '';
    [$h, $r] = hack_open($h) ? ($do === 'cmd' ? hack_shell($h, $raw) : hack_shell_save($h, $str('file', 80), $raw)) : [$h, ['open' => false, 'lines' => []]];
    header('Content-Type: application/json; charset=utf-8');
    exit(json_encode($r, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
}
if ($do === 'quit' && hack_open($h)) {
    $h = hack_end($h, $h['status'] === 'access' ? 'done' : 'aborted');
} elseif ($do !== '' && $h['status'] === 'access') {
    if (hack_changes_left($h) < 1) {
        $msg = 'Mehr Änderungen lässt die Verbindung nicht zu.';
        $view = '';
    } elseif ($do === 'newdoc' && $cfg['create'] === 1) {
        [$id, $errors] = hack_create_document((int) $h['id'], $fid, $str('type', 64), ['person' => ['record_id' => $num('r')] + (array) ($_POST['p'] ?? []), 'holder' => $_POST['h'] ?? [], 'fields' => $_POST['d'] ?? [], 'issuer_id' => $num('i'), 'date' => $str('date', 10)]);
        if ($id) {
            $n = one('SELECT number, verify_code FROM documents WHERE id = ?', [$id]);
            $h = hack_step($h, 'create_document', ['logged' => 1]);
            [$msg, $good, $view] = ['1 Zeile angelegt: Dokument ' . $n['number'] . ' ist hinterlegt, Prüfcode ' . $n['verify_code'], true, ''];
        } else {
            $view = 'newdoc';
        }
    } elseif ($do === 'newentry' && $cfg['create'] === 1) {
        [$id, $errors] = hack_create_entry((int) $h['id'], $fid, ['person' => ['record_id' => $num('r')] + (array) ($_POST['p'] ?? []), 'type' => $str('type', 64), 'title' => $str('title'), 'content' => $str('content', 20000), 'issuer_id' => $num('i'), 'date' => $str('date', 10)]);
        if ($id) {
            $h = hack_step($h, 'create_entry', ['logged' => 1]);
            [$msg, $good, $view] = ['1 Zeile angelegt: Eintrag ' . $id . ' steht in der Akte.', true, ''];
        } else {
            $view = 'newentry';
        }
    }
}

$doc = null;
if ($h['status'] === 'access' && $view === 'doc' && $cfg['read'] === 1 && ($doc = fone('documents', $num('id')))) {
    $h = hack_step($h, 'view_document', ['object_type' => 'document', 'object_id' => (int) $doc['id'], 'number' => $doc['number'], 'label' => doc_type($doc['type'])['title'] ?? $doc['type']]);
}
$status = $h['status'];
$page = $status === 'access' && ($doc || in_array($view, ['newdoc', 'newentry'], true) && $cfg['create'] === 1);
$console = hack_open($h) && !$page;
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
<?php if (hack_open($h)): $state = $console ? hack_shell_hello($h) : ['trace' => round(hack_trace($h), 2), 'rate' => 0, 'left' => max(0, strtotime((string) $h['expires_at']) - time()), 'stage' => (int) $h['stage'], 'changes' => hack_changes_left($h)]; ?>
<header class="hk-top" data-state="<?= e(json_encode(array_diff_key($state, ['lines' => 1]), JSON_UNESCAPED_UNICODE)) ?>">
    <ol class="hk-steps" id="steps"><?php foreach (HACK_STAGES as $k => $name): ?><li><?= $k ?> <?= e($name) ?></li><?php endforeach; ?></ol>
    <div class="hk-trace" title="Bei 100 % ist dein Anschluss ermittelt"><span>Rückverfolgung</span><i><em id="trace"></em></i><output id="trace-n"></output></div>
    <span id="changes" class="hk-info"></span><span class="hk-clock" id="clock"></span>
    <?= $form('quit') ?><button class="hk-btn">Trennen</button></form>
</header>
<?php endif; ?>
<?php if ($msg !== '' && !$console): ?><p class="hk-msg <?= $good ? 'good' : 'bad' ?>" role="status"><?= e($msg) ?></p><?php endif; ?>
<?php foreach ($errors as $er): ?><p class="hk-msg bad"><?= e($er) ?></p><?php endforeach; ?>

<?php if ($console): ?>
<div class="hk-work">
    <main class="hk-con" id="con" data-hello="<?= e(json_encode($state['lines'], JSON_UNESCAPED_UNICODE)) ?>" data-note="<?= e($msg !== '' ? json_encode([$msg, $good ? 'ok' : 'bad', 0], JSON_UNESCAPED_UNICODE) : '') ?>">
        <div id="out" role="log" aria-label="Ausgabe"></div>
        <form id="line" autocomplete="off"><label for="in" id="prompt"></label><input id="in" type="text" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" maxlength="400" autofocus></form>
    </main>
    <section class="hk-ed" id="ed" aria-label="Editor" hidden>
        <header><b id="ed-name"></b><button class="hk-btn go" type="button" id="ed-save">Speichern <small>Strg+S</small></button><button class="hk-btn" type="button" id="ed-close">Schließen <small>Esc</small></button></header>
        <div class="hk-code"><pre id="ed-lines" aria-hidden="true"></pre><textarea id="ed-text" aria-label="Inhalt" spellcheck="false" wrap="off" maxlength="6000"></textarea></div>
        <p id="ed-note" role="status"></p>
    </section>
</div>

<?php elseif ($page): $left = hack_changes_left($h); ?>
<main class="hk-main">
<p><a class="hk-btn" href="<?= $link([]) ?>">Zurück zur Konsole</a></p>
<?php if ($doc): ?>
    <h1><?= e($docTitle($doc)) ?> <small><?= e($doc['number']) ?></small></h1>
    <div class="hk-paper"><?php foreach (['data', 'patient_snapshot', 'issuer_snapshot'] as $k) { $doc[$k] = json_decode((string) $doc[$k], true) ?: []; } ?><?= render_document($doc, $doc['type'] === 'au' ? ['copy' => 'versicherter'] : []) ?></div>
<?php elseif ($view === 'newdoc'): $types = hack_types($fid); $key = isset($types[$str('type', 64)]) ? $str('type', 64) : ''; $sel = $num('r') ? one('SELECT * FROM patients WHERE id = ? AND archived_at IS NULL AND ' . fw(), [$num('r')]) : null; ?>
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
<?php elseif ($view === 'newentry'): $sel = $num('r') ? one('SELECT * FROM patients WHERE id = ? AND archived_at IS NULL AND ' . fw(), [$num('r')]) : null; ?>
    <h1>Akteneintrag anlegen</h1>
    <?= $form('newentry', $sel ? ['r' => (string) $sel['id']] : []) ?><div class="hk-form">
        <h2>Person</h2><?= $person($sel) ?>
        <h2>Eintrag</h2><div class="hk-two"><label>Art<select name="type"><?php foreach (entry_types(faction_kind()) as $t): ?><option<?= selected($t, $str('type', 64)) ?>><?= e($t) ?></option><?php endforeach; ?></select></label><label>Verfasst von<select name="i" required><?= $issuerSelect(hack_issuers($fid, 'entries.create')) ?></select></label>
        <label>Titel<input name="title" maxlength="190" required value="<?= e($str('title')) ?>"></label><?= $dateField ?></div>
        <label>Text<textarea name="content" rows="8" required><?= e($str('content', 20000)) ?></textarea></label>
        <p><button class="hk-btn go"<?= $left > 0 ? '' : ' disabled' ?>>In die Akte schreiben</button></p>
    </div></form>
<?php endif; ?>
</main>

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
