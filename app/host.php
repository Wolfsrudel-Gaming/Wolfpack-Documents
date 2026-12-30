<?php
declare(strict_types=1);
defined('SAMS_ROOT') || exit;

/**
 * Betrieb ohne Webseite: Das System läuft in der FiveM-Resource document_system (PHP als WebAssembly im Spielserver).
 * Es gibt keinen Webserver; Seiten gehen über Server-Ereignisse ins Tablet, Anfragen nach außen (Discord, Fotos)
 * erledigt der Spielserver. Alles hier ist auf dem Webserver wirkungslos (SAMS_HOST ist dort nicht gesetzt).
 */

const HOST_HTTP_DEVICE = '/dev/hosthttp';

function host_mode(): bool
{
    return getenv('SAMS_HOST') === 'fivem';
}

/** Spieler, der die Seite gerade aufruft (vom Spielserver festgestellt, nicht vom Spieler): [Kennung, Name] oder null. */
function host_player(): ?array
{
    $id = (string) getenv('SAMS_PLAYER_ID');
    return host_mode() && preg_match('/^\d{5,25}$/', $id) ? ['id' => $id, 'name' => (string) getenv('SAMS_PLAYER_NAME')] : null;
}

/**
 * HTTP-Anfrage über den Spielserver. Dort gilt: nur öffentliche Adressen, höchstens 3 MB, keine automatischen Weiterleitungen.
 * @return array{status: int, body: string, location: string, error: string}
 */
function host_http(string $method, string $url, array $headers = [], string $body = '', int $timeout = 5): array
{
    $none = ['status' => 0, 'body' => '', 'location' => '', 'error' => 'Spielserver nicht erreichbar'];
    $h = @fopen(HOST_HTTP_DEVICE, 'r+b');
    if (!$h) {
        return $none;
    }
    stream_set_read_buffer($h, 0);
    fwrite($h, json_encode(['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => base64_encode($body), 'timeout' => $timeout]));
    $res = json_decode((string) stream_get_contents($h), true);
    fclose($h);
    if (!is_array($res)) {
        return $none;
    }
    return ['status' => (int) ($res['status'] ?? 0), 'body' => (string) base64_decode((string) ($res['body'] ?? '')),
        'location' => (string) ($res['location'] ?? ''), 'error' => (string) ($res['error'] ?? '')];
}

/** Adresse für Nachrichten nach Discord, mit Vorspann. Im Betrieb ohne Webseite leer, weil sich dort nichts anklicken lässt. */
function web_link(string $path, string $before = ''): string
{
    return host_mode() ? '' : $before . base_url() . '/' . ltrim($path, '/');
}

/** Text „wo prüfen?“ auf den Dokumenten: Webadresse oder Weg im Spiel. */
function verify_place(): string
{
    return host_mode() ? dt('im Tablet unter „Echtheitsprüfung“') : preg_replace('#^https?://#', '', base_url()) . '/verify.php';
}
