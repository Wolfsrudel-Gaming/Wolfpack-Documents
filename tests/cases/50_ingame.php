<?php
// Betrieb ohne Webseite: Umzugsarchiv, gesperrte Seiten im Web, Passwortwechsel im Tablet behält die Anmeldung im Spiel
$admin = (new Client(TEST_BASE))->login('admin');
check($admin->get('/index.php?p=fetch_file')->status === 404, 'Datei-Abruf für das Tablet gibt es auf der Webseite nicht');
check($admin->get('/index.php?p=servers')->status === 200 && $admin->get('/index.php?p=system')->status === 200 && !$admin->has('ohne Webseite in der Resource'), 'Webseite unverändert: Spielserver und Systemseite');

$dir = TEST_ROOT_STORAGE . '/umzug';
@mkdir($dir, 0777, true);
@mkdir(TEST_ROOT_STORAGE . '/attachments', 0777, true);
file_put_contents(TEST_ROOT_STORAGE . '/attachments/umzug-test.txt', 'Inhalt');
$file = tapp('require SAMS_ROOT . "/app/move.php"; return export_ingame($x["dir"], function () {});', ['dir' => $dir]);
$tar = new PharData($file);
check(isset($tar['data/documents.sqlite']) && $tar['data/storage/attachments/umzug-test.txt']->getContent() === 'Inhalt' && (fileperms($file) & 0777) === 0600, 'Umzugsarchiv enthält Datenbank und Dateien und ist nur für den Besitzer lesbar');
$tar->extractTo($dir, 'data/documents.sqlite');
$copy = new PDO('sqlite:' . $dir . '/data/documents.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$diff = [];
foreach ($copy->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN) as $t) {
    if ((int) $copy->query("SELECT COUNT(*) FROM $t")->fetchColumn() !== (int) tval("SELECT COUNT(*) FROM $t")) {
        $diff[] = $t;
    }
}
check($diff === [] && (int) $copy->query('SELECT COUNT(*) FROM patients')->fetchColumn() > 5, 'Umzug: jede Tabelle vollständig ' . implode(', ', $diff));
check($copy->query('PRAGMA integrity_check')->fetchColumn() === 'ok'
    && $copy->query('SELECT last_name FROM patients ORDER BY id LIMIT 1')->fetchColumn() === tval('SELECT last_name FROM patients ORDER BY id LIMIT 1'), 'Umzug: Datenbank fehlerfrei, Umlaute und Werte gleich');
unset($copy, $tar);
unlink(TEST_ROOT_STORAGE . '/attachments/umzug-test.txt');

// Erstes eigenes Passwort im Tablet: Anmeldung im Spiel bleibt, andere Geräte fliegen raus
$login = fn() => api('tablet_login', ['username' => 'nfs', 'password' => 'TestPasswort123', 'license' => 'license:pw', 'player' => 'Nina'])[1]['token'];
$other = $login();
$mine = $login();
$url = api('tablet_launch', ['token' => $mine])[1]['url'];
$tab = new Client(TEST_BASE);
$tab->get(substr($url, strlen(TEST_BASE)));
$tab->get('/index.php?p=password_change');
$tab->post('/index.php?p=password_change', ['old' => 'TestPasswort123', 'new' => 'Neues-Passwort-77', 'new2' => 'Neues-Passwort-77']);
check(api('tablet_session', ['token' => $mine])[0] === 200 && api('tablet_session', ['token' => $other])[0] === 401, 'Passwortwechsel im Tablet: eigene Anmeldung bleibt, andere enden');
$tab->get('/index.php?p=password_change');
$tab->post('/index.php?p=password_change', ['old' => 'Neues-Passwort-77', 'new' => 'TestPasswort123', 'new2' => 'TestPasswort123']);
api('tablet_logout', ['token' => $mine]);
