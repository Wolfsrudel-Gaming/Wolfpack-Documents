<?php
// Zwei-Faktor-Anmeldung zentral: aus, freiwillig, nach Rang, Pflicht für alle – abgesichert mit Passwort und Code
$code = function (string $user): string { // aktueller Code, Wiederverwendungssperre für den Test zurückgesetzt
    texec('UPDATE users SET totp_last_step = 0 WHERE username = ?', [$user]);
    return tapp('return totp_code($x[0], intdiv(time(), 30));', [tval('SELECT totp_secret FROM users WHERE username = ?', [$user])]);
};
$mode = fn(): string => (string) tval("SELECT value FROM settings WHERE name = 'twofa_mode'");
$set = fn(Client $c, string $m, string $pw = 'TestPasswort123', string $code = '') => $c->post('/index.php?p=twofa', ['action' => 'mode', 'mode' => $m, 'password' => $pw, 'code' => $code]);
$tablet = fn(string $code = '') => api('tablet_login', ['username' => 'arzt', 'password' => 'TestPasswort123', 'code' => $code, 'license' => 'license:2fa', 'player' => 'Arne'])[1]['status'];
$setup = function (Client $c): void {
    $c->get('/index.php?p=twofa');
    $secret = str_replace(' ', '', (string) $c->match('/<code class="secret">([^<]+)</'));
    $c->post('/index.php?p=twofa', ['action' => 'enable', 'code' => tapp('return totp_code($x[0], intdiv(time(), 30));', [$secret])]);
};
$login = function (): Client {
    $c = new Client(TEST_BASE);
    $c->get('/index.php?p=login');
    return $c->post('/index.php?p=login', ['username' => 'arzt', 'password' => 'TestPasswort123']);
};

$arzt = (new Client(TEST_BASE))->login('arzt');
$arzt->get('/index.php?p=twofa');
check($arzt->has('Einrichten') && !$arzt->has('Für alle ein- oder ausschalten'), 'Zentrale Vorgabe sieht nur der Hauptadministrator');
$set($arzt, 'off');
check($arzt->has('Das darf nur der Hauptadministrator') && $mode() === '', 'Andere können die Vorgabe nicht ändern');

$admin = (new Client(TEST_BASE))->login('admin');
$admin->get('/index.php?p=twofa');
check($admin->has('Für alle ein- oder ausschalten') && $admin->has('Pflicht nach Rang</strong> <span class="badge blue">aktuell'), 'Vorgabe wie bisher: nach Rang');
$set($admin, 'all', 'falsch');
check($admin->has('Passwort falsch') && $mode() === '', 'Ohne richtiges Passwort bleibt alles, wie es war');
$set($admin, 'unsinn');
check($mode() === '', 'Unbekannte Vorgabe abgelehnt');

// Pflicht für alle: niemand wird ausgesperrt, alle richten ein
$set($admin, 'all');
check($mode() === 'all' && $admin->has('Gilt ab sofort') && (int) tval("SELECT COUNT(*) FROM audit_log WHERE action = 'settings.2fa'") === 1, 'Pflicht für alle, im Protokoll vermerkt');
$arzt->get('/index.php?p=dashboard');
check($arzt->has('für alle Pflicht') && $arzt->has('Einrichten'), 'Wer noch keine App hat, richtet sie beim nächsten Aufruf ein');
$admin->get('/index.php?p=dashboard');
check($admin->has('Bitte richte sie jetzt ein') && $admin->has('Für alle ein- oder ausschalten'), 'Auch der Hauptadministrator, er kann hier aber jederzeit zurückstellen');
$setup($arzt);
$arzt->get('/index.php?p=dashboard');
check((int) tval("SELECT totp_enabled FROM users WHERE username = 'arzt'") === 1 && !$arzt->has('Bitte richte sie jetzt ein'), 'App eingerichtet, weiter geht es');
$arzt->post('/index.php?p=twofa', ['action' => 'disable', 'password' => 'TestPasswort123']);
check($arzt->has('für alle Pflicht') && (int) tval("SELECT totp_enabled FROM users WHERE username = 'arzt'") === 1, 'Bei Pflicht lässt sie sich nicht abschalten');
$c = $login();
check($c->has('6-stelligen Code') && $tablet() === '2fa' && $tablet($code('arzt')) === 'ok', 'Web und Tablet verlangen den Code');

// Für alle aus: nur Passwort, Einrichtung bleibt gespeichert
$setup($admin);
$set($admin, 'off');
check($mode() === 'all' && $admin->has('Der Code aus deiner Authenticator-App stimmt nicht'), 'Ausschalten verlangt den eigenen Code');
$set($admin, 'off', 'TestPasswort123', $code('admin'));
check($mode() === 'off', 'Für alle ausgeschaltet');
$c->get('/index.php?p=login');
check(!$c->has('6-stelligen Code') && $c->has('Passwort'), 'Wer gerade vor der Code-Abfrage stand, meldet sich neu an');
$c = $login();
check($c->get('/index.php?p=dashboard')->has('Arne Arzt') && $tablet() === 'ok' && tval("SELECT totp_secret FROM users WHERE username = 'arzt'") !== '', 'Anmeldung nur mit Passwort, die eingerichtete App bleibt gespeichert');
$c->get('/index.php?p=twofa');
check($c->has('für alle ausgeschaltet') && $c->has('Meine App entfernen') && !$c->has('<h2>Einrichten</h2>'), 'Seite erklärt den Stand');
$nfs = (new Client(TEST_BASE))->login('nfs');

// Wieder einschalten: Sitzungen ohne Code enden, andere laufen weiter
$set($admin, 'optional', 'TestPasswort123', $code('admin'));
$c->get('/index.php?p=dashboard');
check($mode() === 'optional' && !$c->has('Arne Arzt') && $nfs->get('/index.php?p=dashboard')->has('Nina Notfall') && $admin->get('/index.php?p=dashboard')->has('Ada Admin'), 'Wiedereinschalten beendet nur Sitzungen, die einen Code gebraucht hätten');
check($login()->has('6-stelligen Code'), 'Eingerichtete App gilt wieder');

// Freiwillig schlägt die Pflicht des Rangs
$rank = (int) tval("SELECT rank_id FROM users WHERE username = 'nfs'");
texec("INSERT INTO rank_permissions (rank_id, permission) VALUES (?, 'security.2fa_required')", [$rank]);
check(!$nfs->get('/index.php?p=dashboard')->has('Bitte richte sie jetzt ein'), 'Freiwillig: Rang erzwingt nichts');
$set($admin, 'ranks', 'TestPasswort123', $code('admin'));
check($nfs->get('/index.php?p=dashboard')->has('Für deinen Rang ist die Zwei-Faktor-Anmeldung Pflicht') && $admin->get('/index.php?p=settings')->has('Pflicht nach Rang'), 'Nach Rang: Pflicht greift wieder');
$o = [];
exec('php ' . escapeshellarg(dirname(__DIR__, 2) . '/bin/sams') . ' twofa off 2>&1', $o);
check(str_contains(implode("\n", $o), 'Für alle ausgeschaltet') && $mode() === 'off' && $nfs->get('/index.php?p=dashboard')->has('Nina Notfall'), 'Notfall über die Kommandozeile');

texec("DELETE FROM rank_permissions WHERE permission = 'security.2fa_required' AND rank_id = ?", [$rank]);
texec("UPDATE users SET totp_enabled = 0, totp_secret = '', recovery_codes = '', totp_last_step = 0");
texec("DELETE FROM settings WHERE name = 'twofa_mode'");
