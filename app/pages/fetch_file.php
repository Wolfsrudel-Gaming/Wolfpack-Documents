<?php
defined('SAMS_ROOT') || exit;
/** Nur ohne Webseite: Datei von einer Internetadresse holen, damit im Spiel Fotos und Logos in Formulare gelegt werden können. */
$fail = function (string $why): never {
    header('Content-Type: application/json; charset=utf-8');
    exit(json_encode(['error' => $why], JSON_UNESCAPED_UNICODE));
};
if (!host_mode() || !is_post()) {
    not_found('Diese Seite existiert nicht.');
}
csrf_check();
if (!rate_limit('fetch_file', 20)) {
    $fail('Zu viele Dateien in kurzer Zeit. Bitte eine Minute warten.');
}
$url = trim((string) post('url'));
$res = ['status' => 0, 'error' => 'ungültige Adresse'];
for ($hop = 0; $hop < 4 && preg_match('#^https?://#i', $url); $hop++) {
    $res = host_http('GET', $url, ['User-Agent: ' . REMOTE_IMAGE_AGENT, 'Accept: image/*,application/pdf;q=0.9,*/*;q=0.5'], '', 10);
    if ($res['status'] < 300 || $res['status'] >= 400 || $res['location'] === '') {
        break;
    }
    $url = $res['location'];
}
if ($res['status'] !== 200) {
    $fail('Datei nicht erreichbar: ' . ($res['status'] ? 'HTTP ' . $res['status'] : $res['error']));
}
$head = substr($res['body'], 0, 5);
$type = getimagesizefromstring($res['body'])['mime'] ?? ($head === '%PDF-' ? 'application/pdf' : '');
if ($type === '') {
    $fail('Nur Bilder und PDF-Dateien. Die Adresse muss direkt auf die Datei zeigen, nicht auf eine Webseite.');
}
header('Content-Type: ' . $type);
echo $res['body'];
exit;
