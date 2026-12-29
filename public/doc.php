<?php
/**
 * Ansicht eines gedruckten Dokuments – Inhalt des Ingame-Items "Dokument".
 * Zugriff nur über den geheimen Ansichts-Schlüssel des Dokuments (steckt in den Item-Metadaten).
 */
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

$token = (string) ($_GET['t'] ?? '');
$doc = strlen($token) >= 32 ? one('SELECT * FROM documents WHERE view_token = ?', [$token]) : null;
// Gefälschtes Dokument (Fälscherwerkstatt): sieht aus wie echt, der Prüfcode existiert aber nicht
$forged = !$doc ? forgery_by_view_token($token) : null;
if ($forged) {
    $doc = forgery_doc($forged);
    $doc['data'] = json_encode($doc['data']);
    $doc['patient_snapshot'] = json_encode($doc['patient_snapshot']);
    $doc['issuer_snapshot'] = json_encode($doc['issuer_snapshot']);
}
if (!$doc) {
    http_response_code(404);
    exit('<!doctype html><meta charset="utf-8"><body style="font-family:system-ui;padding:2rem;color:#fff;background:#222">Dokument nicht gefunden.</body>');
}
set_faction_context((int) $doc['faction_id']);
$doc['data'] = json_decode((string) $doc['data'], true) ?: [];
$doc['patient_snapshot'] = json_decode((string) $doc['patient_snapshot'], true) ?: [];
$doc['issuer_snapshot'] = json_decode((string) $doc['issuer_snapshot'], true) ?: [];
$copy = preg_replace('/[^a-z]/', '', (string) ($_GET['copy'] ?? ''));
if ($doc['type'] === 'au' && $copy === '') {
    $copy = 'versicherter';
}
$html = render_document($doc, ['copy' => $copy] + ($forged ? ['no_addenda' => true] : []));
if ($forged) {
    $html = forgery_wrap($forged, $html);
}
// Karten (Dienstausweis): Vorder- und Rückseite als drehbare Karte statt Blatt
$card = doc_is_card($doc) && !isset($_GET['flat']);
header('Cache-Control: private, max-age=60');
?><!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= e($doc['number']) ?></title>
<link rel="stylesheet" href="assets/css/document.css?v=<?= e(SAMS_VERSION) ?>">
<style>
    html, body { margin: 0; background: transparent; }
    body { display: flex; justify-content: center; padding: 14px 0; overflow-x: hidden; }
    #fit { transform-origin: top center; }
    .doc-stage { padding: 0; gap: 14px; }
    .paper { box-shadow: 0 6px 24px rgba(0,0,0,.45); }
</style>
</head>
<body<?= $card ? ' class="card-mode"' : '' ?>>
<?php if ($card): ?>
<style>
    body.card-mode { display: grid; place-items: center; min-height: 100vh; padding: 0; overflow: hidden; user-select: none; }
    .card-scene { perspective: 1400px; }
    .card3d { position: relative; transform-style: preserve-3d; transition: transform .6s cubic-bezier(.2, .7, .2, 1); cursor: grab; }
    .card3d.dragging { transition: none; cursor: grabbing; }
    .card3d .face { position: absolute; inset: 0; backface-visibility: hidden; -webkit-backface-visibility: hidden; transform: translateZ(1.2px); }
    .card3d .face.front { position: relative; }
    .card3d .face.back { transform: rotateY(180deg) translateZ(1.2px); }
    .card3d .paper.idcard { margin: 0; box-shadow: none; }
    .card3d .edge { position: absolute; inset: .3px; border-radius: 3.2mm; background: #cfd5d9; }
    .card3d.leather .edge { background: #15100d; } .card3d.pass .edge { border-radius: 2.2mm; background: #e9e4d6; }
    .card3d.cut .edge, .card3d.cut .face::after { display: none; }
    .card-shadow { position: absolute; inset: 4% 3%; border-radius: 6mm; background: rgba(0, 0, 0, .55); filter: blur(16px); transform: translate3d(calc(var(--lx, 0) * -10px), 14px, -30px); opacity: var(--shade, 1); }
    /* Lichtreflex wandert mit der Neigung über die Oberfläche */
    .card3d .face::after { content: ''; position: absolute; inset: 0; border-radius: 3.2mm; pointer-events: none;
        background: linear-gradient(112deg, transparent 32%, rgba(255, 255, 255, .10) 42%, rgba(255, 255, 255, .42) 49%, rgba(255, 255, 255, .12) 55%, transparent 66%) no-repeat;
        background-size: 260% 100%; background-position: calc(50% + var(--lx, 0) * 78%) 0; opacity: calc(.25 + .75 * var(--tilt, 0)); }
    .card3d.leather .face::after { opacity: calc(.45 * var(--tilt, 0)); }
    .card3d .idc-foil.sheet { opacity: calc(.16 + .5 * var(--tilt, 0)) !important; }
    .card-hint { position: fixed; bottom: 10px; left: 0; right: 0; text-align: center; font: 12px system-ui, sans-serif; color: rgba(255, 255, 255, .85); text-shadow: 0 1px 2px #000; }
</style>
<div class="card-scene"><div class="card3d" id="card"><div class="card-shadow"></div><div class="edge" style="transform:translateZ(-.8px)"></div><div class="edge"></div><div class="edge" style="transform:translateZ(.8px)"></div><div class="face front"></div><div class="face back"></div></div></div>
<div class="card-hint">Klicken: umdrehen · Ziehen: Karte drehen · ESC: schließen</div>
<div id="src" hidden><?= $html ?></div>
<?php else: ?>
<div id="fit"><div class="doc-stage"><?= $html ?></div></div>
<?php endif; ?>
<script src="assets/vendor/qrcode.js?v=<?= e(SAMS_VERSION) ?>"></script>
<script src="assets/js/document.js?v=<?= e(SAMS_VERSION) ?>"></script>
<?php if ($card): ?>
<script>
    // Drehbare Karte: Klick dreht um, Ziehen neigt/dreht frei, beim Loslassen rastet die nächste Seite ein
    (function () {
        var card = document.getElementById('card'), src = document.getElementById('src');
        var front = src.querySelector('.paper.idcard.front') || src.querySelector('.paper'), back = src.querySelector('.paper.idcard.back');
        // Fälschung: Hülle mit den Mängeln mitnehmen, die sonst beim Umhängen verloren ginge
        var flaws = src.querySelector('.forged'), filter = src.querySelector('svg[data-fx]');
        function put(side, paper) { var box = flaws ? flaws.cloneNode(false) : paper; if (flaws) { box.appendChild(paper); } card.querySelector('.face.' + side).appendChild(box); }
        if (filter) { document.body.appendChild(filter); }
        if (flaws && flaws.classList.contains('fx-cut')) { card.classList.add('cut'); }
        if (front) { put('front', front); }
        if (back) { put('back', back); } else { card.querySelector('.face.back').remove(); }
        ['leather', 'pass'].forEach(function (c) { if (front && front.classList.contains(c)) { card.classList.add(c); } });
        var ry = 0, rx = 0, base = 0, hx = 0, hy = 0, start = null, moved = 0, scale = 1, sharp = 1.25;
        function fit() {
            card.style.zoom = 1;
            var w = card.offsetWidth || 323, h = card.offsetHeight || 204;
            scale = Math.min((window.innerWidth * 0.86) / w, (window.innerHeight * 0.78) / h, 3.2);
            // zoom statt scale(): gekippte Karten zeichnet der Browser sonst in Originalgröße und zieht sie unscharf auf
            card.style.zoom = scale * sharp;
            apply();
        }
        function apply() {
            card.style.transform = 'scale(' + 1 / sharp + ') rotateX(' + (rx + hy) + 'deg) rotateY(' + (ry + hx) + 'deg)';
            // Winkel der sichtbaren Seite zur Kamera (−90…90): steuert Glanz und Farbwechsel der Folie
            var a = (((ry + hx) % 180) + 270) % 180 - 90, v = a + (rx + hy) * 0.8;
            card.style.setProperty('--shade', Math.pow(Math.cos(a * Math.PI / 180), 2).toFixed(3));
            card.style.setProperty('--lx', (Math.max(-60, Math.min(60, a)) / 45).toFixed(3));
            card.style.setProperty('--tilt', Math.min(1, (Math.abs(a) + Math.abs(rx + hy)) / 22).toFixed(3));
            card.style.setProperty('--foil', (0.5 - 0.5 * Math.cos(v * 0.16)).toFixed(3));
        }
        card.addEventListener('pointerdown', function (e) { start = { x: e.clientX, y: e.clientY, ry: ry }; moved = 0; card.setPointerCapture(e.pointerId); card.classList.add('dragging'); });
        card.addEventListener('pointermove', function (e) {
            if (!start) { return; }
            var dx = e.clientX - start.x, dy = e.clientY - start.y;
            moved = Math.max(moved, Math.abs(dx) + Math.abs(dy));
            ry = start.ry + dx * 0.6;
            rx = Math.max(-35, Math.min(35, -dy * 0.35));
            apply();
        });
        // Ohne Ziehen: die Karte neigt sich leicht zur Maus, damit Folie und Glanz leben
        window.addEventListener('pointermove', function (e) {
            if (start) { return; }
            hx = (e.clientX / window.innerWidth - 0.5) * 22;
            hy = (0.5 - e.clientY / window.innerHeight) * 16;
            apply();
        });
        function release() {
            if (!start) { return; }
            card.classList.remove('dragging');
            if (moved < 6 && back) { base += 180; } else { base = Math.round(ry / 180) * 180; }
            if (!back) { base = 0; }
            ry = base; rx = 0; start = null;
            apply();
        }
        card.addEventListener('pointerup', release);
        card.addEventListener('pointercancel', release);
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && window.parent !== window) { window.parent.postMessage({ sams: 'closeDocument' }, '*'); }
            if ((e.key === ' ' || e.key === 'ArrowLeft' || e.key === 'ArrowRight') && back) { base += e.key === 'ArrowLeft' ? -180 : 180; ry = base; rx = 0; apply(); }
        });
        // Größe ohne Animation setzen (sonst „wächst“ die Karte beim Öffnen)
        function fitNow() { card.classList.add('dragging'); fit(); void card.offsetWidth; card.classList.remove('dragging'); }
        window.addEventListener('resize', fitNow);
        window.addEventListener('load', fitNow);
        fitNow();
    })();
</script>
<?php endif; ?>
<script>
    // Dokument an die Fensterbreite anpassen (Klemmbrett-Ansicht im Spiel)
    (function () {
        if (!document.getElementById('fit')) { return; }
        var fit = document.getElementById('fit');
        function scale() {
            fit.style.transform = '';
            var w = fit.scrollWidth, h = fit.scrollHeight;
            var s = Math.min(1.6, (window.innerWidth - 20) / w);
            fit.style.transform = 'scale(' + s + ')';
            document.body.style.height = (h * s + 28) + 'px';
        }
        window.addEventListener('resize', scale);
        // ESC schließt das Klemmbrett im Spiel
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && window.parent !== window) { window.parent.postMessage({ sams: 'closeDocument' }, '*'); }
        });
        window.addEventListener('load', scale);
        scale();
    })();
</script>
</body>
</html>
