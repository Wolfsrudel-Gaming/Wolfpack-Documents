<?php
/**
 * Aufgaben für den Betrieb ohne Webseite. Wird nur von der FiveM-Resource document_system aufgerufen
 * (dort läuft PHP als CGI, deshalb nicht über bin/sams). Antwort immer JSON.
 *   setup   Datenbank anlegen/aktualisieren, Schlüssel und Zahl der Konten melden
 *   admin   Hauptadministrator mit Einmalpasswort anlegen {username, name}
 *   reset   Einmalpasswort für ein vorhandenes Konto {username}
 *   twofa   Zwei-Faktor-Anmeldung für alle {mode}, ohne mode nur anzeigen
 *   cron    regelmäßige Aufgaben · flush  wartende Discord-Nachrichten · backup  Datenbank sichern
 */
declare(strict_types=1);
define('SAMS_IGNORE_MAINTENANCE', true);
if (getenv('SAMS_HOST') !== 'fivem') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/app/bootstrap.php';
require SAMS_ROOT . '/app/backup.php';
require SAMS_ROOT . '/app/cron.php';
header('Content-Type: application/json; charset=utf-8');

$cmd = (string) getenv('SAMS_HOST_CMD');
$arg = json_decode((string) getenv('SAMS_HOST_ARGS'), true) ?: [];
$log = [];
$out = function (string $m) use (&$log) { $log[] = $m; };
$done = function (array $data) use (&$log) {
    echo json_encode($data + ['ok' => true, 'log' => $log], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};
try {
    switch ($cmd) {
        case 'setup':
            $pending = pending_migrations();
            if ($pending && ran_migrations()) {
                $out('Sicherung vor dem Update: ' . basename(create_backup('vor-update')));
            }
            run_migrations($out);
            setting('__reset');
            $srv = game_servers()[0] ?? null;
            $done(['version' => SAMS_VERSION, 'users' => (int) scalar('SELECT COUNT(*) FROM users'), 'php' => PHP_VERSION,
                'key' => $srv ? game_server_key($srv) : (string) cfg('api_key', '')]);
            // no break
        case 'admin':
            $username = (string) ($arg['username'] ?? '');
            if (!preg_match('/^[A-Za-z0-9._\-]{3,40}$/', $username)) {
                $done(['ok' => false, 'error' => 'Benutzername: 3–40 Zeichen, nur Buchstaben, Ziffern, . _ -']);
            }
            if (scalar('SELECT id FROM users WHERE username = ?', [$username])) {
                $done(['ok' => false, 'error' => 'Benutzername existiert bereits.']);
            }
            $pw = generate_password();
            insert('users', ['username' => $username, 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'name' => trim((string) ($arg['name'] ?? '')) ?: $username,
                'title' => '', 'role' => 'admin', 'created_at' => now(), 'must_change_password' => 1,
                'rank_id' => scalar('SELECT id FROM ranks ORDER BY level DESC LIMIT 1'), 'is_superadmin' => 1]);
            audit('user.create', 'user', null, $username . ' (Serverkonsole)');
            $done(['username' => $username, 'password' => $pw]);
            // no break
        case 'reset':
            $u = one('SELECT * FROM users WHERE username = ?', [(string) ($arg['username'] ?? '')]);
            if (!$u) {
                $done(['ok' => false, 'error' => 'Benutzer nicht gefunden.']);
            }
            $done(['username' => $u['username'], 'password' => reset_user_password($u, 'Serverkonsole')]);
            // no break
        case 'twofa':
            $mode = (string) ($arg['mode'] ?? '');
            if ($mode !== '' && !isset(TWOFA_MODES[$mode])) {
                $done(['ok' => false, 'error' => 'Mögliche Werte: ' . implode(', ', array_keys(TWOFA_MODES))]);
            }
            if ($mode !== '') {
                twofa_set_mode($mode);
            }
            $done(['label' => TWOFA_MODES[twofa_mode()][0]]);
            // no break
        case 'cron':
            run_cron($out);
            $done([]);
            // no break
        case 'flush':
            $done(['sent' => discord_flush(5)]);
            // no break
        case 'backup':
            $done(['file' => basename(create_backup((string) ($arg['tag'] ?? '')))]);
            // no break
        default:
            $done(['ok' => false, 'error' => 'Unbekannter Befehl.']);
    }
} catch (Throwable $e) {
    app_log('error', 'host ' . $cmd . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    $done(['ok' => false, 'error' => $e->getMessage()]);
}
