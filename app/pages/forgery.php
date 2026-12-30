<?php
defined('SAMS_ROOT') || exit;
/** Dokumentenfälschung verwalten (nur Hauptadministrator): Schalter, Hürden, geheime Werkstätten, Übersicht. */
$me = current_user();
if (empty($me['is_superadmin'])) {
    forbidden('Fälschungen verwaltet nur der Hauptadministrator.');
}

if (is_post()) {
    csrf_check();
    $action = post('action');
    if ($action === 'settings') {
        $levels = $map = [];
        foreach (forgery_levels() as $k => $l) {
            $raw = array_filter((array) ($_POST['lv'][$k] ?? []), 'is_scalar');
            $levels[$k] = forgery_level_clean($raw, $l);
        }
        foreach (document_types_all() as $k => $t) {
            $l = $_POST['tl'][$k] ?? '';
            if (is_string($l) && isset(FORGERY_LEVELS[$l])) {
                $map[$k] = $l;
            }
        }
        save_setting('forgery_enabled', post('enabled') ? '1' : '0');
        save_setting('forgery_levels', json_encode($levels, JSON_UNESCAPED_UNICODE));
        save_setting('forgery_type_levels', json_encode($map ?: new stdClass()));
        save_setting('forgery_experience', post('experience') ? '1' : '0');
        save_setting('forgery_experience_pace', (string) max(10, min(500, (int) post('pace', '100'))));
        audit('forgery.settings', 'settings', 0, (post('enabled') ? 'Fälschungen an' : 'Fälschungen aus') . ', ' . count($map) . ' Dokumentarten fälschbar');
        flash('success', 'Gespeichert. Der Spielserver übernimmt es innerhalb weniger Minuten.');
    } elseif ($action === 'site') {
        $num = fn(string $k) => round((float) str_replace(',', '.', (string) post($k)), 3);
        $row = ['name' => mb_substr(trim((string) post('name')), 0, 190), 'x' => $num('x'), 'y' => $num('y'), 'z' => $num('z'), 'heading' => round($num('heading'), 1),
            'prop_model' => preg_replace('/[^a-z0-9_]/i', '', (string) post('prop_model')), 'notes' => mb_substr(trim((string) post('notes')), 0, 190),
            'server_id' => game_server((int) post('server_id')) ? (int) post('server_id') : null, 'active' => post('active') ? 1 : 0, 'updated_at' => now()];
        if ($row['name'] === '' || ($row['x'] == 0.0 && $row['y'] == 0.0)) {
            flash('error', 'Bitte Name und Position angeben.');
        } elseif ((int) post('id')) {
            update('forgery_sites', (int) post('id'), $row);
            flash('success', 'Werkstatt gespeichert.');
        } else {
            insert('forgery_sites', $row + ['created_at' => now()]);
            flash('success', 'Werkstatt angelegt.');
        }
        audit('forgery.site', 'forgery_site', (int) post('id'), $row['name']);
    } elseif ($action === 'skill') {
        $row = one('SELECT * FROM forgery_skills WHERE id = ?', [(int) post('id')]);
        if ($row) {
            $points = max(0, min(100000, (int) post('points')));
            update('forgery_skills', (int) $row['id'], ['points' => $points, 'updated_at' => now()]);
            audit('forgery.skill', 'forgery_skill', (int) $row['id'], $row['player'] . ': ' . $row['points'] . ' → ' . $points . ' Punkte');
            flash('success', 'Erfahrung von ' . $row['player'] . ': ' . FORGERY_RANKS[forgery_rank($points)][0] . ' (' . $points . ' Punkte).');
        }
        redirect(url('forgery') . '#erfahrung');
    } elseif ($action === 'try') {
        $to = isset(document_types_all()[(string) post('type')]) ? forgery_try((string) post('type'), (int) post('rank')) : null;
        if ($to) {
            redirect($to);
        }
        flash('error', 'Für dieses Dokument gibt es gerade keine Behörde.');
    } elseif ($action === 'delete_site') {
        q('DELETE FROM forgery_sites WHERE id = ?', [(int) post('id')]);
        flash('success', 'Werkstatt entfernt.');
    }
    redirect(url('forgery'));
}

$levels = forgery_levels();
$typeLevels = forgery_type_levels();
$sites = all('SELECT * FROM forgery_sites ORDER BY id');
$edit = (int) ($_GET['edit'] ?? 0) ? one('SELECT * FROM forgery_sites WHERE id = ?', [(int) $_GET['edit']]) : null;
$recent = all("SELECT f.*, s.name AS site, fa.name AS authority FROM forgeries f LEFT JOIN forgery_sites s ON s.id = f.site_id LEFT JOIN factions fa ON fa.id = f.faction_id
    WHERE f.status = 'done' ORDER BY f.id DESC LIMIT 50");
$skills = all('SELECT * FROM forgery_skills ORDER BY points DESC, id LIMIT 200');
$allTypes = document_types_all();
uasort($allTypes, fn($a, $b) => strcmp($a['title'], $b['title']));
// Dokumentarten nach Behörde gruppieren (eigene Vorlagen unter ihrer Fraktion)
$groups = ['*' => ['Alle Fraktionen', []]];
foreach (FACTION_KINDS as $k => $fk) {
    $groups[$k] = [$fk['label'], []];
}
foreach ($allTypes as $k => $t) {
    if (!empty($t['hidden'])) {
        continue;
    }
    $g = isset($t['faction_id']) ? faction_kind((int) $t['faction_id']) : ($t['kinds'] ?? ['medical']);
    $g = is_array($g) ? (string) reset($g) : (string) $g;
    $groups[isset($groups[$g]) ? $g : '*'][1][$k] = $t;
}
$levelBadge = ['easy' => 'green', 'medium' => 'blue', 'hard' => 'orange', 'extreme' => 'red'];

ob_start(); ?>
<div class="page-head"><div><h1>Fälschungen</h1><p class="muted">Kriminelle können an geheimen Fälscherwerkstätten im Spiel Dokumente nachmachen. Fälschungen sehen echt aus, ihr Prüfcode existiert aber nicht – die Echtheitsprüfung schlägt fehl. Was bei der Handarbeit schiefgeht, sieht man dem Blatt an.</p></div></div>
<div class="grid-side wide-side reverse">
<section class="forgery-main">
<form method="post" id="forgery-form">
    <?= csrf_field() ?><input type="hidden" name="action" value="settings">
    <div class="card">
        <h2>Ablauf</h2>
        <p><label class="choice"><input type="checkbox" name="enabled" value="1"<?= checked(forgery_enabled()) ?>> <strong>Fälschungen im Spiel erlauben</strong></label></p>
        <ol class="small forgery-steps">
            <li>Am Rechner einer Werkstatt die <strong>Stufe</strong> wählen. Material und die verlangte Zahl <strong>echter Originale</strong> müssen im Inventar sein.</li>
            <li>Dokument ausfüllen, dann an die <strong>Werkbank</strong>: Das Blatt entsteht Handgriff für Handgriff mit der Maus. Das eigene Original liegt als Vorlage daneben.</li>
            <li>Aus der Arbeit ergibt sich die Qualität. Liegt sie unter der Mindestqualität, ist das Stück unbrauchbar und das Material weg. Wer vor dem ersten Handgriff aufhört, bekommt es zurück.</li>
            <li>Mit dem eingestellten Risiko bekommt die Polizei während der Arbeit einen anonymen Hinweis. Danach gilt die Abklingzeit.</li>
        </ol>
        <p class="hint">Ein schief gesetzter Stempel, ein falscher Farbton, eine unsaubere Schnittkante, Blasen unter der Hologrammfolie oder Brandflecken bleiben genau so auf dem Dokument sichtbar. Die Echtheitsprüfung des Codes schlägt immer fehl.</p>
        <p><label class="choice"><input type="checkbox" name="experience" value="1"<?= checked(forgery_experience_on()) ?>> <strong>Erfahrung zählt</strong></label></p>
        <p class="hint">Jede Fälschung bringt der Spielfigur Punkte, gute Arbeit und schwere Stufen am meisten. Wer unter der empfohlenen Erfahrung einer Stufe liegt, hat eine unruhigere Hand, weniger Spielraum und verliert Qualität. Ränge: <?= e(implode(', ', array_map(fn($r) => $r[0] . ' ab ' . $r[1], FORGERY_RANKS))) ?>.</p>
        <p><label>Lerntempo in % (100 = normal, 200 = doppelt so schnell) <input type="number" name="pace" min="10" max="500" value="<?= (int) setting('forgery_experience_pace', '100') ?>" style="width:6rem"></label></p>
    </div>
    <div class="card">
        <h2>Schwierigkeitsstufen</h2>
        <div class="forgery-scroll"><table class="list compact forgery-levels"><thead><tr><th></th><?php foreach ($levels as $k => $l): ?><th><span class="badge <?= $levelBadge[$k] ?>"><?= e($l['name']) ?></span></th><?php endforeach; ?></tr></thead><tbody>
        <?php
        $row = function (string $label, string $hint, callable $cell) use ($levels): void {
            echo '<tr><th scope="row">' . e($label) . ($hint !== '' ? '<br><span class="small muted">' . e($hint) . '</span>' : '') . '</th>';
            foreach ($levels as $k => $l) {
                echo '<td>' . $cell($k, $l) . '</td>';
            }
            echo '</tr>';
        };
        $text = fn(string $f, int $max) => fn($k, $l) => '<input name="lv[' . $k . '][' . $f . ']" maxlength="' . $max . '" value="' . e($l[$f]) . '" aria-label="' . e($levels[$k]['name']) . '">';
        $num = fn(string $f, int $min, int $max) => fn($k, $l) => '<input type="number" name="lv[' . $k . '][' . $f . ']" min="' . $min . '" max="' . $max . '" value="' . (int) $l[$f] . '" aria-label="' . e($levels[$k]['name']) . '">';
        $row('Name', 'so heißt die Stufe im Spiel', $text('name', 40));
        $row('Beschreibung', '', $text('hint', 120));
        $row('Material', 'Item:Anzahl, mit Komma getrennt', fn($k, $l) => '<textarea name="lv[' . $k . '][materials]" rows="3" aria-label="' . e($l['name']) . '">' . e(str_replace(', ', ",\n", $l['materials'])) . '</textarea>');
        $row('Echte Originale', 'so viele als Vorlage im Inventar (0 = keins)', $num('original', 0, FORGERY_MAX_ORIGINALS));
        $row('Handgriffe', '1 bis ' . FORGERY_MAX_STEPS, $num('checks', 1, FORGERY_MAX_STEPS));
        $row('Empfohlene Erfahrung', 'darunter wird es deutlich schwerer', function ($k, $l) {
            $o = '';
            foreach (FORGERY_RANKS as $i => [$n]) {
                $o .= '<option value="' . $i . '"' . selected($i, $l['rank']) . '>' . e($n) . '</option>';
            }
            return '<select name="lv[' . $k . '][rank]" aria-label="' . e($l['name']) . '">' . $o . '</select>';
        });
        $row('Mindest-Arbeitszeit', 'Sekunden, vorher ist die Farbe nicht trocken', $num('duration', 10, 900));
        $row('Handarbeit ist', 'wie genau man treffen muss', function ($k, $l) {
            $o = '';
            foreach (FORGERY_DIFFICULTIES as $dk => $dl) {
                $o .= '<option value="' . $dk . '"' . selected($dk, $l['difficulty']) . '>' . e($dl) . '</option>';
            }
            return '<select name="lv[' . $k . '][difficulty]" aria-label="' . e($l['name']) . '">' . $o . '</select>';
        });
        $row('Abklingzeit', 'Minuten je Person', $num('cooldown', 0, 1440));
        $row('Alarm-Risiko', '% Hinweis an die Polizei', $num('alert', 0, 100));
        $row('Höchste Qualität', '% – unter 85 nie perfekt', $num('max_quality', 10, 100));
        $row('Misslingt unter', '% Qualität (0 = nie)', $num('min_quality', 0, 90));
        ?>
        </tbody></table></div>
        <?php $stepLine = fn(string $kind) => implode(' → ', array_map(fn($k) => $kind === 'card' && FORGERY_STEPS[$k][1] !== '' ? FORGERY_STEPS[$k][1] : FORGERY_STEPS[$k][0], array_slice(FORGERY_STEP_ORDER[$kind], 0, FORGERY_MAX_STEPS))); ?>
        <p class="hint">Handgriffe kommen in dieser Reihenfolge dazu. Schreiben: <?= e($stepLine('sheet')) ?>. Karten: <?= e($stepLine('card')) ?>. Was es auf einem Dokument nicht gibt (etwa ein Stempelfeld), entfällt.</p>
        <p class="hint">Echte Originale: Es zählen nur verschiedene echte Dokumente genau der Art, die nachgemacht wird. Steht hier 3, braucht man für einen Personalausweis drei verschiedene echte Personalausweise. Mehrere Ausdrucke desselben Dokuments zählen einmal, Fälschungen gar nicht. Die Originale werden nicht verbraucht.</p>
    </div>
    <div class="card">
        <h2>Was ist wie schwer?</h2>
        <div class="forgery-tools"><input type="search" id="type-search" placeholder="Dokument suchen …" aria-label="Dokument suchen"><button type="button" class="btn small" data-fill="suggest">Vorschlag für alle</button><button type="button" class="btn small" data-fill="none">Alle nicht fälschbar</button></div>
        <p class="hint" id="type-count"></p>
        <?php foreach ($groups as [$label, $types]): if (!$types) continue; ?><fieldset class="forgery-group"><legend><?= e($label) ?></legend><div class="forgery-types">
            <?php foreach ($types as $k => $t): $cur = $typeLevels[$k] ?? ''; ?><label data-title="<?= e(mb_strtolower($t['title'])) ?>"><span><?= e($t['title']) ?></span>
                <select name="tl[<?= e($k) ?>]" data-suggest="<?= e(forgery_suggested_level((string) $k, $t)) ?>"><option value="">nicht fälschbar</option><?php foreach ($levels as $lk => $l): ?><option value="<?= $lk ?>"<?= selected($lk, $cur) ?>><?= e($l['name']) ?></option><?php endforeach; ?></select></label><?php endforeach; ?>
        </div></fieldset><?php endforeach; ?>
        <div class="form-actions"><button class="btn primary">Speichern</button></div>
    </div>
</form>
<div class="card" id="erfahrung"><h2>Erfahrung der Fälscher</h2>
    <div class="forgery-scroll"><table class="list compact"><thead><tr><th>Spieler</th><th>Rang</th><th>Gelungen</th><th>Misslungen</th><th>Beste</th><th>Punkte</th></tr></thead><tbody>
    <?php foreach ($skills as $sk): ?><tr><td><?= e($sk['player'] ?: '–') ?><br><span class="mono small muted"><?= e(mb_strimwidth($sk['skill_key'], 0, 28, '…')) ?></span></td><td><?= e(FORGERY_RANKS[forgery_rank((int) $sk['points'])][0]) ?></td>
        <td><?= (int) $sk['made'] ?><span class="small muted"> (<?= (int) $sk['good'] ?> sehr gut)</span></td><td><?= (int) $sk['failed'] ?></td><td><?= (int) $sk['best'] ?> %</td>
        <td><form method="post" class="forgery-points"><?= csrf_field() ?><input type="hidden" name="action" value="skill"><input type="hidden" name="id" value="<?= (int) $sk['id'] ?>"><input type="number" name="points" min="0" max="100000" value="<?= (int) $sk['points'] ?>" aria-label="Punkte von <?= e($sk['player']) ?>"><button class="btn small">Setzen</button></form></td></tr><?php endforeach; ?>
    <?php if (!$skills): ?><tr><td colspan="6" class="muted">Noch niemand hat an der Werkbank gearbeitet.</td></tr><?php endif; ?>
    </tbody></table></div>
    <p class="hint">Die Erfahrung gehört zur Spielfigur. 0 Punkte setzt sie zurück.</p>
</div>
<div class="card"><h2>Zuletzt gefälscht</h2>
    <div class="forgery-scroll"><table class="list compact"><thead><tr><th>Zeit</th><th>Dokument</th><th>Behörde</th><th>Stufe</th><th>Qualität</th><th>Werkstatt</th><th>Person (Spieler)</th><th>Geprüft</th></tr></thead><tbody>
    <?php foreach ($recent as $r): $t = $allTypes[$r['type']] ?? null; ?><tr><td class="small"><?= e(fmt_datetime($r['done_at'])) ?></td><td><?= e($t['title'] ?? $r['type']) ?><br><span class="mono small muted"><?= e($r['number']) ?> · <?= e($r['verify_code']) ?></span></td>
        <td class="small"><?= e($r['authority'] ?? '–') ?></td><td><?php $rl = $typeLevels[$r['type']] ?? ''; ?><?= $rl !== '' ? '<span class="badge ' . $levelBadge[$rl] . '">' . e($levels[$rl]['name']) . '</span>' : '–' ?></td><td><span class="badge <?= (int) $r['quality'] >= 85 ? 'red' : ((int) $r['quality'] >= 60 ? 'orange' : 'grey') ?>"><?= (int) $r['quality'] ?> %</span></td>
        <td class="small"><?= e($r['site'] ?? (($r['source'] ?? '') ?: '–')) ?></td><td class="small"><?= e($r['player']) ?><br><span class="mono muted"><?= e(mb_strimwidth($r['license'], 0, 24, '…')) ?></span></td>
        <td class="small"><?= (int) $r['checked_count'] ?>×<?= $r['last_checked_at'] ? '<br>' . e(fmt_datetime($r['last_checked_at'])) : '' ?></td></tr><?php endforeach; ?>
    <?php if (!$recent): ?><tr><td colspan="8" class="muted">Noch keine Fälschungen.</td></tr><?php endif; ?>
    </tbody></table></div>
    <p class="hint">Nur hier sichtbar. „Geprüft“ zählt, wie oft der Prüfcode in der Echtheitsprüfung eingegeben wurde.</p>
</div>
</section>
<section>
<form method="post" class="card form-grid"><?= csrf_field() ?><input type="hidden" name="action" value="try">
    <h2 class="w-full">Werkbank ausprobieren</h2>
    <p class="hint w-full">Mit Musterdaten und den gespeicherten Hürden. Es entsteht kein Dokument.</p>
    <div class="field w-full"><label for="try-type">Dokument</label><select name="type" id="try-type"><?php foreach ($allTypes as $k => $t): if (empty($t['hidden'])): ?><option value="<?= e($k) ?>"<?= selected($k, 'gov_ausweis') ?>><?= e($t['title']) ?></option><?php endif; endforeach; ?></select></div>
    <div class="field w-full"><label for="try-rank">Erfahrung</label><select name="rank" id="try-rank"><?php foreach (FORGERY_RANKS as $i => [$n]): ?><option value="<?= $i ?>"<?= selected($i, 2) ?>><?= e($n) ?></option><?php endforeach; ?></select></div>
    <div class="form-actions"><button class="btn primary">An die Werkbank</button></div>
</form>
<div class="card"><h2>Werkstätten</h2><p class="small muted">Geheime Orte ohne Kartenmarkierung. Nur wer davon weiß, findet sie.</p>
    <table class="list compact"><tbody>
    <?php foreach ($sites as $s): ?><tr><td><strong><?= e($s['name']) ?></strong><?= $s['active'] ? '' : ' <span class="badge grey">aus</span>' ?><br><span class="mono small muted"><?= e(sprintf('%.1f, %.1f, %.1f', $s['x'], $s['y'], $s['z'])) ?><?= multi_server() ? ' · ' . e(game_server_label((int) $s['server_id']) ?: 'alle Staaten') : '' ?></span></td>
        <td class="right"><a href="<?= e(url('forgery', ['edit' => $s['id']])) ?>">bearbeiten</a></td></tr><?php endforeach; ?>
    <?php if (!$sites): ?><tr><td class="muted">Noch keine Werkstatt.</td></tr><?php endif; ?>
    </tbody></table></div>
<form method="post" class="card form-grid" id="site-form">
    <?= csrf_field() ?><input type="hidden" name="action" value="site"><input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
    <h2 class="w-full"><?= $edit ? 'Werkstatt bearbeiten' : 'Neue Werkstatt' ?></h2>
    <div class="field w-full"><label>Name (nur intern)</label><input name="name" required maxlength="190" value="<?= e($edit['name'] ?? '') ?>" placeholder="z. B. Keller Grove Street"></div>
    <div class="field w-full" data-game-only hidden><button type="button" class="btn block" id="use-position"><?= icon('home') ?>Aktuelle Position übernehmen</button></div>
    <div class="field w-third"><label>X</label><input name="x" required value="<?= e($edit['x'] ?? '') ?>"></div><div class="field w-third"><label>Y</label><input name="y" required value="<?= e($edit['y'] ?? '') ?>"></div>
    <div class="field w-third"><label>Z</label><input name="z" value="<?= e($edit['z'] ?? '') ?>"></div><div class="field w-third"><label>Blickrichtung</label><input name="heading" value="<?= e($edit['heading'] ?? '') ?>"></div>
    <div class="field w-two-thirds"><label>Prop (leer = keiner, z. B. prop_laptop_01a)</label><input name="prop_model" value="<?= e($edit['prop_model'] ?? 'prop_laptop_01a') ?>"></div>
    <?php if (count(game_servers()) > 1): ?><div class="field w-full"><label>Staat</label><select name="server_id"><option value="0">alle</option><?php foreach (game_servers() as $gs): ?><option value="<?= (int) $gs['id'] ?>"<?= selected($gs['id'], $edit['server_id'] ?? '') ?>><?= e($gs['name']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
    <div class="field w-full"><label>Notiz</label><input name="notes" maxlength="190" value="<?= e($edit['notes'] ?? '') ?>"></div>
    <div class="field w-full"><label class="choice"><input type="checkbox" name="active" value="1"<?= checked((bool) ($edit['active'] ?? 1)) ?>> aktiv</label></div>
    <div class="form-actions"><?php if ($edit): ?><a class="btn" href="<?= e(url('forgery')) ?>">Abbrechen</a><?php endif; ?><button class="btn primary">Speichern</button></div>
</form>
<?php if ($edit): ?><form method="post" onsubmit="return confirm('Werkstatt entfernen?')"><?= csrf_field() ?><input type="hidden" name="action" value="delete_site"><input type="hidden" name="id" value="<?= (int) $edit['id'] ?>"><button class="btn small danger">Werkstatt entfernen</button></form><?php endif; ?>
</section>
</div>
<script>
(function () {
    // Stufe je Dokumentart: Farbe, Zähler, Suche, Vorschlag übernehmen
    var selects = Array.prototype.slice.call(document.querySelectorAll('.forgery-types select'));
    var update = function () {
        var n = {};
        selects.length && Array.prototype.forEach.call(selects[0].options, function (o) { n[o.text] = 0; }); // Reihenfolge der Stufen
        selects.forEach(function (s) { s.dataset.level = s.value; var t = s.options[s.selectedIndex].text; n[t]++; });
        document.getElementById('type-count').textContent = Object.keys(n).map(function (k) { return k + ': ' + n[k]; }).join(' · ');
    };
    selects.forEach(function (s) { s.addEventListener('change', update); });
    document.querySelectorAll('[data-fill]').forEach(function (b) {
        b.addEventListener('click', function () { selects.forEach(function (s) { s.value = b.dataset.fill === 'suggest' ? s.dataset.suggest : ''; }); update(); });
    });
    document.getElementById('type-search').addEventListener('input', function () {
        var v = this.value.trim().toLowerCase();
        document.querySelectorAll('.forgery-group').forEach(function (g) {
            var any = false;
            g.querySelectorAll('label').forEach(function (l) { l.hidden = l.dataset.title.indexOf(v) < 0; any = any || !l.hidden; });
            g.hidden = !any;
        });
    });
    document.getElementById('type-search').addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); } });
    update();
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
<?php
$content = ob_get_clean();
$title = 'Fälschungen';
require SAMS_ROOT . '/app/layout.php';
