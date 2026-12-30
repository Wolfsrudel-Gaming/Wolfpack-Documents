<?php
// Pflichtangaben zum FiveM-Server: Kontakt-E-Mail, Servername und Hinweis zu Rockstar Games
$anon = new Client(TEST_BASE);
check($anon->get('/index.php?p=login')->has('THIS SERVER IS NOT APPROVED, SPONSORED, OR ENDORSED BY ROCKSTAR GAMES.') && !$anon->has('mailto:'), 'Hinweis steht auch ohne Einrichtung auf der Anmeldung');
$admin = (new Client(TEST_BASE))->login('admin');
check($admin->get('/index.php?p=dashboard')->has('Kontakt-E-Mail und den Servernamen'), 'Hauptadministrator wird an die fehlenden Angaben erinnert');
$save = function (string $name, string $mail) use ($admin) {
    $admin->get('/index.php?p=settings');
    preg_match_all('/<input name="([a-z0-9_]+)" value="([^"]*)"/', $admin->body, $m, PREG_SET_ORDER);
    $f = [];
    foreach ($m as $x) {
        $f[$x[1]] = html_entity_decode($x[2], ENT_QUOTES);
    }
    preg_match_all('/<select name="([a-z0-9_]+)">(.*?)<\/select>/s', $admin->body, $m, PREG_SET_ORDER);
    foreach ($m as $x) {
        $f[$x[1]] = preg_match('/value="([^"]*)" selected/', $x[2], $o) ? html_entity_decode($o[1], ENT_QUOTES) : '';
    }
    preg_match_all('/<input type="text" name="([a-z0-9_]+)" value="([^"]*)"/', $admin->body, $m, PREG_SET_ORDER);
    foreach ($m as $x) {
        $f[$x[1]] = $x[2];
    }
    return $admin->post('/index.php?p=settings', ['legal_server_name' => $name, 'legal_email' => $mail] + $f);
};
$save('Müller <b>RP</b>', 'keine-adresse');
check($admin->get('/index.php?p=dashboard')->has('Kontakt-E-Mail und den Servernamen') && tapp('return legal_email();') === '', 'Ungültige Kontakt-E-Mail wird abgelehnt');
$save('Müller <b>RP</b>', 'kontakt@example.org');
check(!$admin->get('/index.php?p=dashboard')->has('Kontakt-E-Mail und den Servernamen') && $admin->has('MÜLLER &lt;B&gt;RP&lt;/B&gt; IS NOT APPROVED'), 'Statusleiste nennt den Server, Erinnerung ist weg');
foreach (['/index.php?p=login' => 'Anmeldung', '/portal.php' => 'Bürgerportal', '/verify.php' => 'Echtheitsprüfung', '/share.php?t=x' => 'Freigabe', '/legal.php' => 'Rechtliches'] as $path => $label) {
    $anon->get($path);
    check($anon->has('MÜLLER &lt;B&gt;RP&lt;/B&gt; IS NOT APPROVED, SPONSORED, OR ENDORSED BY ROCKSTAR GAMES.') && $anon->has('mailto:kontakt@example.org'), "$label: Hinweis und Kontakt-E-Mail");
}
tapp("save_setting('legal_server_name', ''); save_setting('legal_email', ''); return 1;");
