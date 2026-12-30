<?php
defined('SAMS_ROOT') || exit;
/** Systemeinbrüche verwalten (nur Hauptadministrator): Schalter, Hürden, Hacking-PCs und das interne Protokoll mit „Rückgängig“. */
$me = current_user();
if (empty($me['is_superadmin'])) {
    forbidden('Systemeinbrüche verwaltet nur der Hauptadministrator.');
}

if (is_post()) {
    csrf_check();
    $action = post('action');
    $back = url('hacks', array_filter(['id' => (int) ($_GET['id'] ?? 0), 'q' => (string) ($_GET['q'] ?? '')]));
    if ($action === 'settings') {
        $raw = array_filter((array) ($_POST['c'] ?? []), fn($v) => is_scalar($v) || is_array($v));
        foreach (['badge', 'read', 'create', 'delete', 'confidential', 'print', 'traces', 'wipe'] as $k) {
            $raw[$k] = empty($raw[$k]) ? 0 : 1;
        }
        // Angehakt ist, was erreichbar ist; gespeichert wird, was gesperrt ist
        $raw['blocked_types'] = array_values(array_diff(array_map('strval', array_keys(document_types_all())), array_map('strval', array_keys((array) ($_POST['t'] ?? [])))));
        $raw['blocked_factions'] = array_values(array_diff(array_map(fn($f) => (int) $f['id'], factions()), array_map('intval', array_keys((array) ($_POST['f'] ?? [])))));
        save_setting('hack_enabled', post('enabled') ? '1' : '0');
        save_setting('hack_config', json_encode(hack_settings_clean($raw), JSON_UNESCAPED_UNICODE));
        hack_log(null, 'settings', ['label' => post('enabled') ? 'Systemeinbrüche an' : 'Systemeinbrüche aus', 'details' => 'von ' . user_display($me)]);
        flash('success', 'Gespeichert. Der Spielserver übernimmt es innerhalb weniger Minuten.');
    } elseif ($action === 'site') {
        $num = fn(string $k) => round((float) str_replace(',', '.', (string) post($k)), 3);
        $row = ['name' => mb_substr(trim((string) post('name')), 0, 190), 'x' => $num('x'), 'y' => $num('y'), 'z' => $num('z'), 'heading' => round($num('heading'), 1),
            'prop_model' => preg_replace('/[^a-z0-9_]/i', '', (string) post('prop_model')), 'notes' => mb_substr(trim((string) post('notes')), 0, 190),
            'server_id' => game_server((int) post('server_id')) ? (int) post('server_id') : null, 'active' => post('active') ? 1 : 0, 'updated_at' => now()];
        if ($row['name'] === '' || ($row['x'] == 0.0 && $row['y'] == 0.0)) {
            flash('error', 'Bitte Name und Position angeben.');
        } else {
            (int) post('id') ? update('hack_sites', (int) post('id'), $row) : insert('hack_sites', $row + ['created_at' => now()]);
            flash('success', 'Hacking-PC gespeichert.');
        }
    } elseif ($action === 'delete_site') {
        q('DELETE FROM hack_sites WHERE id = ?', [(int) post('id')]);
        flash('success', 'Hacking-PC entfernt.');
    } elseif ($action === 'undo') {
        $prev = fid();
        $problem = hack_undo((int) post('log'), (int) $me['id']);
        set_faction_context($prev);
        flash($problem === '' ? 'success' : 'error', $problem === '' ? 'Rückgängig gemacht.' : $problem);
    }
    redirect($action === 'undo' ? $back : url('hacks'));
}

$c = hack_settings();
$id = (int) ($_GET['id'] ?? 0);
$hack = $id ? hack_by_id($id) : null;
$q = trim((string) ($_GET['q'] ?? ''));
$names = array_column(factions(false), 'name', 'id');
$users = array_column(all('SELECT id, name FROM users'), 'name', 'id');
$logTable = function (array $rows, bool $withHack) use ($names, $users): void { ?>
    <table class="list compact"><thead><tr><th>Zeit</th><?php if ($withHack): ?><th>Einbruch</th><?php endif; ?><th>Schritt</th><th>Was</th><th>Angeblich von</th><th></th></tr></thead><tbody>
    <?php foreach ($rows as $l): $exists = !$l['undone_at'] && str_starts_with($l['action'], 'create_'); ?>
    <tr<?= $l['undone_at'] ? ' class="muted"' : '' ?>><td class="small"><?= e(fmt_date($l['created_at'], 'd.m.Y H:i:s')) ?></td>
        <?php if ($withHack): ?><td><?php if ($l['hack_id']): ?><a href="<?= e(url('hacks', ['id' => $l['hack_id']])) ?>">#<?= (int) $l['hack_id'] ?></a><br><span class="small muted"><?= e($l['player'] ?? '') ?></span><?php else: ?>–<?php endif; ?></td><?php endif; ?>
        <td><?php $hot = in_array($l['action'], HACK_UNDO, true); ?><span class="badge <?= $hot ? 'red' : (in_array($l['action'], ['miss', 'alarm', 'wipe', 'mask'], true) ? 'orange' : 'grey') ?>"><?= e(HACK_ACTIONS[$l['action']] ?? $l['action']) ?></span></td>
        <td><?php $href = !$exists || (int) $l['faction_id'] !== fid() ? '' : match ($l['object_type']) { 'document' => url('document', ['id' => $l['object_id']]), 'patient' => url('patient', ['id' => $l['object_id']]), 'entry' => url('patient', ['id' => (int) scalar('SELECT patient_id FROM entries WHERE id = ?', [$l['object_id']])]), default => '' }; ?>
            <?= $href !== '' ? '<a href="' . e($href) . '">' . e($l['label']) . '</a>' : e($l['label']) ?><?= $l['number'] !== '' ? '<br><span class="mono small">' . e($l['number']) . ' · ' . e($l['verify_code']) . '</span>' : '' ?>
            <?php if (trim((string) $l['details']) !== ''): ?><?php if (mb_strlen($l['details']) > 160): ?><details class="small"><summary><?= e(mb_strimwidth($l['details'], 0, 90, '…')) ?></summary><?= nl($l['details']) ?></details><?php else: ?><br><span class="small muted"><?= nl($l['details']) ?></span><?php endif; endif; ?></td>
        <td class="small"><?= e($l['issuer_id'] ? ($users[$l['issuer_id']] ?? '') : '') ?><?= $withHack && $l['faction_id'] ? '<br><span class="muted">' . e($names[$l['faction_id']] ?? '') . '</span>' : '' ?></td>
        <td class="right"><?php if ($l['undone_at']): ?><span class="small">rückgängig <?= e(fmt_datetime($l['undone_at'])) ?></span><?php elseif ($hot): ?><form method="post" class="inline-form" onsubmit="return confirm('<?= str_starts_with($l['action'], 'delete_') ? 'Wiederherstellen?' : 'Aus dem System entfernen?' ?>')"><?= csrf_field() ?><input type="hidden" name="action" value="undo"><button class="btn small" name="log" value="<?= (int) $l['id'] ?>"><?= str_starts_with($l['action'], 'delete_') ? 'Wiederherstellen' : 'Entfernen' ?></button></form><?php endif; ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="6" class="muted">Nichts gefunden.</td></tr><?php endif; ?>
    </tbody></table>
<?php };

ob_start();
if ($hack):
    $rows = all("SELECT * FROM hack_log WHERE hack_id = ? AND action <> 'cmd' ORDER BY id", [$id]);
    $commands = all("SELECT label, details, created_at FROM hack_log WHERE hack_id = ? AND action = 'cmd' ORDER BY id", [$id]);
    $solution = hack_solution($hack);
    $site = $hack['site_id'] ? one('SELECT name FROM hack_sites WHERE id = ?', [$hack['site_id']]) : null;
    $traces = hack_traces($id); ?>
<div class="page-head"><div><h1>Einbruch #<?= $id ?> <span class="badge <?= HACK_STATUS[$hack['status']][0] ?? 'grey' ?>"><?= e(HACK_STATUS[$hack['status']][1] ?? $hack['status']) ?></span></h1><p class="muted">Internes Protokoll. Nur du siehst das, im Spiel erfährt es niemand.</p></div><a class="btn" href="<?= e(url('hacks')) ?>">Übersicht</a></div>
<div class="card"><dl class="kv">
    <?php foreach (['Spieler' => $hack['player'], 'Lizenz' => $hack['license'], 'Ziel' => $names[$hack['faction_id']] ?? '–', 'Ort' => trim(($site['name'] ?? $hack['source']) . ($hack['street'] !== '' ? ' (' . $hack['street'] . ')' : '')), 'Beginn' => fmt_datetime($hack['created_at']), 'Im System' => $hack['access_at'] ? fmt_datetime($hack['access_at']) : 'nein',
        'Ende' => $hack['ended_at'] ? fmt_datetime($hack['ended_at']) : 'läuft', 'Fehlversuche' => (string) $hack['mistakes'], 'Rückverfolgung' => round((float) $hack['trace']) . ' %', 'Vorfall bei der Justiz' => $hack['incident'] ?: 'keiner'] as $k => $v): ?><dt><?= e($k) ?></dt><dd><?= e($v) ?></dd><?php endforeach; ?></dl></div>
<div class="card"><h2>Ablauf</h2><?php $logTable($rows, false); ?><?php if ((int) $hack['faction_id'] !== fid()): ?><p class="hint">Zum Öffnen der Akten und Dokumente oben zu „<?= e($names[$hack['faction_id']] ?? '') ?>“ wechseln.</p><?php endif; ?></div>
<?php if ($solution): ?><div class="card"><details><summary>Lösung der Stufe „<?= e(HACK_STAGES[(int) $hack['stage']] ?? '') ?>“ zum Ausprobieren</summary><pre class="mono small"><?= e(implode("\n", $solution)) ?></pre></details></div><?php endif; ?>
<?php if ($commands): ?><div class="card"><details><summary>Befehle (<?= count($commands) ?>)</summary><table class="list compact"><tbody>
    <?php foreach ($commands as $x): ?><tr><td class="small muted"><?= e(fmt_date($x['created_at'], 'H:i:s')) ?></td><td class="mono small"><?= e($x['label']) ?><?php if ((string) $x['details'] !== ''): ?><details><summary>Inhalt</summary><pre><?= e($x['details']) ?></pre></details><?php endif; ?></td></tr>
    <?php endforeach; ?></tbody></table></details></div><?php endif; ?>
<?php if ($traces): ?><div class="card"><h2>Spuren im Spiel</h2><p class="small muted">Links die Wahrheit, rechts was die Justiz sieht.</p>
    <table class="list compact"><thead><tr><th>Art</th><th>Tatsächlich</th><th>Für Ermittler</th></tr></thead><tbody><?php foreach ($traces as $t): ?><tr><td><?= e(TRACE_KINDS[$t['kind']] ?? $t['kind']) ?></td><td><?= e($t['label']) ?></td><td><?= $t['state'] === 'clear' ? 'unverändert' : ($t['state'] === 'masked' ? e($t['shown']) . ($t['fails'] ? ' <span class="badge red">Prüfsumme weicht ab</span>' : ' <span class="badge grey">unauffällig</span>') : ($t['fails'] ? '<span class="badge orange">Lücke sichtbar</span>' : '<span class="badge grey">spurlos entfernt</span>')) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
<?php elseif ($q !== ''):
    $rows = all('SELECT l.*, h.player FROM hack_log l LEFT JOIN hacks h ON h.id = l.hack_id WHERE l.action <> \'cmd\' AND (l.number LIKE ? OR l.verify_code = ? OR l.label LIKE ? OR h.player LIKE ? OR h.license LIKE ?) ORDER BY l.id DESC LIMIT 200',
        [like($q), strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $q)), like($q), like($q), like($q)]); ?>
<div class="page-head"><div><h1>Suche im internen Protokoll</h1><p class="muted">„<?= e($q) ?>“</p></div><a class="btn" href="<?= e(url('hacks')) ?>">Übersicht</a></div>
<div class="card"><?php if (!$rows): ?><p><strong>Kein Treffer.</strong> Ist das die Nummer eines vorhandenen Dokuments, wurde es ganz normal ausgestellt.</p><?php else: $logTable($rows, true); endif; ?></div>
<?php else:
    $sites = all('SELECT * FROM hack_sites ORDER BY id');
    $edit = (int) ($_GET['edit'] ?? 0) ? one('SELECT * FROM hack_sites WHERE id = ?', [(int) $_GET['edit']]) : null;
    $recent = all("SELECT h.*, s.name AS site, (SELECT COUNT(*) FROM hack_log l WHERE l.hack_id = h.id AND l.undone_at IS NULL AND l.action IN ('create_document', 'create_entry')) AS made,
        (SELECT COUNT(*) FROM hack_log l WHERE l.hack_id = h.id AND l.undone_at IS NULL AND l.action IN ('delete_document', 'delete_entry')) AS gone FROM hacks h LEFT JOIN hack_sites s ON s.id = h.site_id ORDER BY h.id DESC LIMIT 60");
    $types = array_filter(document_types_all(), fn($t) => empty($t['hidden']));
    uasort($types, fn($a, $b) => strcmp($a['title'], $b['title']));
    $box = fn(string $k, string $label, string $hint = '') => '<p><label class="choice"><input type="checkbox" name="c[' . $k . ']" value="1"' . checked($c[$k] === 1) . '> ' . e($label) . '</label>' . ($hint !== '' ? '<br><span class="small muted">' . e($hint) . '</span>' : '') . '</p>';
    $numf = fn(string $k, string $label, int $max, string $hint = '', int $min = 0) => '<div class="field w-half"><label>' . e($label) . '</label><input type="number" name="c[' . $k . ']" min="' . $min . '" max="' . $max . '" value="' . (int) $c[$k] . '">' . ($hint !== '' ? '<span class="hint">' . e($hint) . '</span>' : '') . '</div>'; ?>
<div class="page-head"><div><h1>Systemeinbrüche</h1><p class="muted">An geheimen Hacking-PCs können sehr gute Spieler das Behördennetz hacken. Was sie dort anlegen, ist echt: mit gültiger Nummer und gültigem Prüfcode. Nur das Protokoll auf dieser Seite weiß, was wirklich passiert ist.</p></div></div>
<div class="grid-side wide-side reverse">
<section>
<div class="card"><h2>Internes Protokoll</h2>
    <form action="index.php" class="forgery-tools"><input type="hidden" name="p" value="hacks"><input type="search" name="q" placeholder="Dokumentnummer, Prüfcode, Person oder Spieler" aria-label="Protokoll durchsuchen" required><button class="btn">Prüfen</button></form>
    <table class="list compact"><thead><tr><th>Einbruch</th><th>Spieler</th><th>Ziel</th><th>Ergebnis</th><th>Angelegt</th><th>Gelöscht</th><th>Vorfall</th></tr></thead><tbody>
    <?php foreach ($recent as $r): ?><tr><td><a href="<?= e(url('hacks', ['id' => $r['id']])) ?>">#<?= (int) $r['id'] ?></a> <span class="small"><?= e(fmt_datetime($r['created_at'])) ?></span><br><span class="small muted"><?= e($r['site'] ?? $r['source']) ?></span></td><td class="small"><?= e($r['player'] ?: '–') ?></td><td class="small"><?= e($names[$r['faction_id']] ?? '–') ?></td>
        <td><span class="badge <?= HACK_STATUS[$r['status']][0] ?? 'grey' ?>"><?= e(HACK_STATUS[$r['status']][1] ?? $r['status']) ?></span><?= $r['status'] !== 'script' && !$r['access_at'] && (int) $r['stage'] ? '<br><span class="small muted">Stufe ' . (int) $r['stage'] . ' von ' . count(HACK_STAGES) . '</span>' : '' ?></td>
        <td><?= (int) $r['made'] ?></td><td><?= (int) $r['gone'] ?></td><td class="small"><?= e($r['incident'] ?: '–') ?></td></tr><?php endforeach; ?>
    <?php if (!$recent): ?><tr><td colspan="7" class="muted">Noch kein Einbruch.</td></tr><?php endif; ?></tbody></table>
    <p class="hint">Diese Seite steht nicht im Zugriffsprotokoll der Behörden. Dort fehlt jeder Hinweis auf einen Einbruch.</p>
</div>
<form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="settings">
    <div class="card"><h2>Regeln</h2>
        <p><label class="choice"><input type="checkbox" name="enabled" value="1"<?= checked(hack_enabled()) ?>> <strong>Systemeinbrüche im Spiel erlauben</strong></label></p>
        <div class="form-grid">
            <div class="field w-half"><label>Schwierigkeit</label><select name="c[level]"><?php foreach (HACK_LEVELS as $k => $l): ?><option value="<?= $k ?>"<?= selected($k, $c['level']) ?>><?= e($l['name']) ?> (<?= e(rtrim(rtrim(number_format($l['rate'], 1, ',', ''), '0'), ',')) ?> % je Minute, <?= $l['miss'] ?> % je Fehler)</option><?php endforeach; ?></select></div>
            <div class="field w-half"><label>Gegenstände (werden verbraucht)</label><input name="c[items]" value="<?= e($c['items']) ?>"><span class="hint">Item:Anzahl, mit Komma getrennt</span></div>
            <?= $numf('cooldown', 'Abklingzeit je Person (Stunden)', 720) . $numf('global_cooldown', 'Sperre für alle nach einem Einbruch (Stunden)', 720) . $numf('min_police', 'Polizei im Dienst mindestens', 50, 'zählt nur gestempelte Dienste; 0 = egal') . $numf('alarm_at', 'Alarm an die Polizei ab (% Rückverfolgung)', 100, 'mit ungefährem Bereich; bei 100 % mit Anschluss')
                . $numf('access_minutes', 'Zeit im System (Minuten)', 30, '', 1) . $numf('max_changes', 'Änderungen je Einbruch', 20, 'Anlegen und Löschen zusammen') . $numf('backdate', 'Rückdatieren höchstens (Tage)', 3650) . $numf('trace_delay', 'Spuren für die Justiz sichtbar nach (Minuten)', 10080) ?>
        </div>
        <?= $box('badge', 'Echter Dienstausweis nötig', 'Das Terminal kommt nur in das Netz der Behörde, deren gültigen Dienstausweis der Spieler bei sich hat. Fälschungen und stornierte Ausweise zählen nicht.') ?>
    </div>
    <div class="card"><h2>Was geht im System?</h2>
        <?= $box('read', 'Umsehen: Akten, Dokumente und Personal lesen') . $box('confidential', 'Auch vertrauliche Einträge', 'sonst erscheinen sie zusätzlich verschlüsselt') . $box('create', 'Dokumente und Akteneinträge anlegen') . $box('delete', 'Dokumente und Akteneinträge löschen', 'Du kannst alles aus dem Protokoll wiederherstellen.')
            . $box('print', 'Angelegte Dokumente gibt es gleich als Ausdruck') . $box('traces', 'Spuren für die IT-Forensik', 'Die Justiz sieht sie unter „IT-Forensik“ und gibt sie an die Polizei weiter.') . $box('wipe', 'Spuren lassen sich verwischen und verschleiern', 'der Spieler berechnet dafür Prüfwerte; ohne Fehler unsichtbar') ?>
        <h3>Angreifbare Behörden</h3>
        <?php foreach (factions() as $f): if (($f['kind'] ?? '') === 'law') { continue; } ?><p><label class="choice"><input type="checkbox" name="f[<?= (int) $f['id'] ?>]" value="1"<?= checked(!in_array((int) $f['id'], $c['blocked_factions'], true)) ?>> <?= e($f['name']) ?></label></p><?php endforeach; ?>
        <details><summary>Dokumentarten (<?= count(array_diff_key($types, array_flip($c['blocked_types']))) ?> von <?= count($types) ?> frei)</summary><p class="hint">Nur angehakte Arten lassen sich anlegen und löschen.</p><div class="hack-types"><?php foreach ($types as $k => $t): ?><label class="choice"><input type="checkbox" name="t[<?= e($k) ?>]" value="1"<?= checked(!in_array((string) $k, $c['blocked_types'], true)) ?>> <?= e($t['title']) ?></label><?php endforeach; ?></div></details>
        <div class="form-actions"><button class="btn primary">Speichern</button></div>
    </div>
</form>
</section>
<section>
<div class="card"><h2>Hacking-PCs</h2><p class="small muted">Geheime Orte ohne Kartenmarkierung.</p>
    <table class="list compact"><tbody>
    <?php foreach ($sites as $s): ?><tr><td><strong><?= e($s['name']) ?></strong><?= $s['active'] ? '' : ' <span class="badge grey">aus</span>' ?><br><span class="mono small muted"><?= e(sprintf('%.1f, %.1f, %.1f', $s['x'], $s['y'], $s['z'])) ?><?= multi_server() ? ' · ' . e(game_server_label((int) $s['server_id']) ?: 'alle Staaten') : '' ?></span></td><td class="right"><a href="<?= e(url('hacks', ['edit' => $s['id']])) ?>">bearbeiten</a></td></tr><?php endforeach; ?>
    <?php if (!$sites): ?><tr><td class="muted">Noch kein Hacking-PC.</td></tr><?php endif; ?></tbody></table></div>
<form method="post" class="card form-grid" id="site-form"><?= csrf_field() ?><input type="hidden" name="action" value="site"><input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
    <h2 class="w-full"><?= $edit ? 'Hacking-PC bearbeiten' : 'Neuer Hacking-PC' ?></h2>
    <div class="field w-full"><label>Name (nur intern)</label><input name="name" required maxlength="190" value="<?= e($edit['name'] ?? '') ?>" placeholder="z. B. Serverraum Lagerhalle"></div>
    <div class="field w-full" data-game-only hidden><button type="button" class="btn block" id="use-position"><?= icon('home') ?>Aktuelle Position übernehmen</button></div>
    <div class="field w-third"><label>X</label><input name="x" required value="<?= e($edit['x'] ?? '') ?>"></div><div class="field w-third"><label>Y</label><input name="y" required value="<?= e($edit['y'] ?? '') ?>"></div><div class="field w-third"><label>Z</label><input name="z" value="<?= e($edit['z'] ?? '') ?>"></div>
    <div class="field w-third"><label>Blickrichtung</label><input name="heading" value="<?= e($edit['heading'] ?? '') ?>"></div><div class="field w-two-thirds"><label>Prop (leer = keiner)</label><input name="prop_model" value="<?= e($edit['prop_model'] ?? 'prop_laptop_lester') ?>"></div>
    <?php if (count(game_servers()) > 1): ?><div class="field w-full"><label>Staat</label><select name="server_id"><option value="0">alle</option><?php foreach (game_servers() as $gs): ?><option value="<?= (int) $gs['id'] ?>"<?= selected($gs['id'], $edit['server_id'] ?? '') ?>><?= e($gs['name']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
    <div class="field w-full"><label>Notiz</label><input name="notes" maxlength="190" value="<?= e($edit['notes'] ?? '') ?>"></div>
    <div class="field w-full"><label class="choice"><input type="checkbox" name="active" value="1"<?= checked((bool) ($edit['active'] ?? 1)) ?>> aktiv</label></div>
    <div class="form-actions"><?php if ($edit): ?><a class="btn" href="<?= e(url('hacks')) ?>">Abbrechen</a><?php endif; ?><button class="btn primary">Speichern</button></div>
</form>
<?php if ($edit): ?><form method="post" onsubmit="return confirm('Hacking-PC entfernen?')"><?= csrf_field() ?><input type="hidden" name="action" value="delete_site"><input type="hidden" name="id" value="<?= (int) $edit['id'] ?>"><button class="btn small danger">Hacking-PC entfernen</button></form><?php endif; ?>
<div class="card"><h2>So läuft es im Spiel</h2><ol class="small forgery-steps">
    <li>Gegenstände und (falls verlangt) ein echter Dienstausweis im Inventar, dann den Rechner benutzen.</li>
    <li>Am Terminal arbeitet er mit Befehlen wie nmap, curl, crack, ssh und schreibt eigene Skripte. Alles ist simuliert, dein Server führt davon nichts aus.</li>
    <li>Vier Stufen: Firewall, Zugangscode, Speicherabbild, Hauptschlüssel. Zeit und Fehler treiben die Rückverfolgung, bei 100 % ist Schluss und die Polizei kennt den Anschluss.</li>
    <li>Im System liest, schreibt und löscht er mit SQL-Befehlen und verwischt eigene Spuren. Jeder Schritt zählt.</li>
    <li>Die Justiz findet übrige Spuren unter „IT-Forensik“ und gibt sie an die Polizei weiter.</li>
</ol></div>
</section>
</div>
<script>
(function () {
    var btn = document.getElementById('use-position');
    btn && btn.addEventListener('click', function () {
        if (!window.SAMSGame) { return; }
        window.SAMSGame.request('getCoords').then(function (c) {
            var f = document.getElementById('site-form');
            f.x.value = c.x.toFixed(2); f.y.value = c.y.toFixed(2); f.z.value = (c.ground != null ? c.ground : c.z - 1).toFixed(2); f.heading.value = (c.h || 0).toFixed(1);
        }).catch(function (e) { alert(e.message); });
    });
})();
</script>
<?php endif;
$content = ob_get_clean();
$title = 'Systemeinbrüche';
require SAMS_ROOT . '/app/layout.php';
