<?php
/**
 * Fälscherwerkbank (im Spiel, nach dem Fälscherrechner): Das ausgefüllte Dokument entsteht in Handarbeit.
 * Zugang nur über den einmaligen Sitzungsschlüssel. Die Seite meldet Messwerte, bewertet wird in app/forgery_bench.php.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

header('Cache-Control: no-store');
$session = is_string($_REQUEST['s'] ?? null) ? $_REQUEST['s'] : '';
$f = forgery_by_session($session);
if (is_post()) {
    header('Content-Type: application/json; charset=utf-8');
    $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
    $f = forgery_by_session(is_string($in['s'] ?? null) ? $in['s'] : '');
    $r = !$f || $f['work'] === null ? ['ok' => false, 'gone' => true, 'error' => 'Keine Verbindung.']
        : (($in['a'] ?? '') === 'finish' ? forgery_bench_finish($f) : forgery_bench_step($f, (int) ($in['i'] ?? -1), is_array($in['r'] ?? null) ? $in['r'] : [], is_string($in['png'] ?? null) ? $in['png'] : ''));
    exit(json_encode($r, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
}
if (!$f || empty((json_decode((string) $f['work'], true) ?: [])['steps'])) {
    http_response_code(404);
    exit('<!doctype html><html lang="de"><meta charset="utf-8"><body style="font-family:monospace;background:#14100c;color:#d9c9a8;padding:2rem">Hier liegt nichts auf der Werkbank.</body></html>');
}
set_faction_context((int) $f['faction_id']);
$work = json_decode((string) $f['work'], true);
$ref = forgery_reference($f, $work);
$view = forgery_bench_view($f) + ['test' => isset($work['test']), 'back' => isset($work['test']) ? url('forgery') : '', 'original' => $ref !== null];
$doc = render_document(forgery_doc($f), ['no_addenda' => true]);
?><!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Werkbank</title>
<link rel="stylesheet" href="assets/css/document.css?v=<?= e(SAMS_VERSION) ?>">
<link rel="stylesheet" href="assets/css/bench.css?v=<?= e(SAMS_VERSION) ?>">
</head>
<body data-session="<?= e($session) ?>" data-v="<?= e(SAMS_VERSION) ?>">
<div id="stage">
    <canvas id="low"></canvas>
    <div id="docs">
        <div class="piece" id="ref"><div class="doc"><?= $ref ? render_document($ref, ['no_addenda' => true]) : $doc ?></div></div>
        <div class="piece" id="work"><div id="fx-filter"></div><div class="doc forged bench"><?= $doc ?></div></div>
    </div>
    <canvas id="top"></canvas>
    <header id="head"><p id="count"></p><h1 id="title"></h1><p id="hint"></p></header>
    <aside id="note"><h2>Arbeitszettel</h2><ol id="list"></ol><p id="rank"></p></aside>
    <div id="ref-tag"></div>
    <div id="bar"><button type="button" id="second" hidden></button><button type="button" id="go" hidden></button></div>
    <div id="word" role="status"></div>
    <div id="breath" title="Umschalt: Luft anhalten"><i></i></div>
    <div id="tools"><button type="button" id="mute" aria-pressed="false">Ton aus</button><button type="button" id="leave">Aufgeben</button></div>
    <section id="end" hidden></section>
    <section id="ask" hidden><p>Wirklich aufgeben? Was schon verarbeitet ist, ist weg.</p><button type="button" id="ask-no">Weiterarbeiten</button><button type="button" id="ask-yes">Aufgeben</button></section>
</div>
<script type="application/json" id="plan"><?= json_encode($view, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script src="assets/vendor/qrcode.js?v=<?= e(SAMS_VERSION) ?>"></script>
<script src="assets/js/document.js?v=<?= e(SAMS_VERSION) ?>"></script>
<script src="assets/js/bench.js?v=<?= e(SAMS_VERSION) ?>"></script>
</body>
</html>
