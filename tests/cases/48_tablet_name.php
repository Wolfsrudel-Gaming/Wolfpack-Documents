<?php
// Umbenennung sams_tablet → document_tablet: neuer Name überall, alter Name läuft weiter
$root = dirname(__DIR__, 2);
$dir = "$root/fivem/document_tablet";
$manifest = (string) file_get_contents("$dir/fxmanifest.lua");
check(!is_dir("$root/fivem/sams_tablet") && str_contains($manifest, "name 'document_tablet'") && str_contains($manifest, "provide 'sams_tablet'"), 'Resource heißt document_tablet und vertritt sams_tablet');
$lua = array_merge(glob("$dir/client/*.lua"), glob("$dir/server/*.lua"));
check(count($lua) > 20 && !array_filter($lua, fn($f) => preg_match('/^\s*exports\(/m', (string) file_get_contents($f))), 'Alle Exports laufen über Export() und gelten damit auch unter dem alten Namen');
preg_match_all("/'((?:shared|client|server|web)\/[^']+)'/", $manifest, $m);
$have = array_map(fn($f) => substr($f, strlen($dir) + 1), array_merge($lua, glob("$dir/shared/*.lua"), glob("$dir/web/*")));
check(!array_diff($m[1], $have) && !array_diff($have, $m[1]) && strpos($manifest, 'shared/names.lua') < strpos($manifest, 'client_scripts'), 'Manifest nennt genau die vorhandenen Dateien');
check(tapp('return frame_ancestors("\'self\' https://cfx-nui-sams_tablet nui://sams_tablet");') === "'self' https://cfx-nui-sams_tablet https://cfx-nui-document_tablet nui://sams_tablet nui://document_tablet", 'Erlaubte Einbettung gilt für den neuen Namen mit');
check(tapp('return frame_ancestors("\'self\' nui://document_tablet; script-src x");') === "'self' nui://document_tablet script-src x", 'Neuer Name bleibt unverändert, keine weiteren Anweisungen möglich');
$admin = (new Client(TEST_BASE))->login('admin');
check($admin->get('/index.php?p=integrations&view=calls')->has('exports.document_tablet:') && !$admin->has('exports.sams_tablet:') && $admin->get('/index.php?p=servers')->has('document_tablet'), 'Portal nennt den neuen Namen');
