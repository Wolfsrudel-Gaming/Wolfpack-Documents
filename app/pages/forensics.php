<?php
defined('SAMS_ROOT') || exit;
/** IT-Forensik: Spuren von Einbrüchen ins Behördennetz. Die Justiz sieht alles und gibt an die Polizei weiter; die Polizei sieht das Weitergegebene. */
$me = current_user();
$all = forensics_sees_all();
$police = array_values(array_filter(factions(), fn($f) => ($f['kind'] ?? '') === 'police' && (int) $f['id'] !== fid()));

$id = (int) ($_GET['id'] ?? 0);
$inc = $id ? forensics_incident($id) : null;
if ($id && !$inc) {
    not_found('Vorfall nicht gefunden.');
}
$ready = $inc && forensics_ready_at($inc) <= now();

if (is_post()) {
    csrf_check();
    require_perm('forensics.manage');
    if (!$inc || !$ready) {
        not_found('Vorfall nicht gefunden.');
    }
    if (post('action') === 'share' && $all) {
        $note = mb_substr(trim((string) post('note')), 0, 4000);
        $names = [];
        foreach ($police as $f) {
            if (!in_array((string) $f['id'], (array) ($_POST['to'] ?? []), true) || one('SELECT id FROM hack_shares WHERE hack_id = ? AND faction_id = ?', [$id, $f['id']])) {
                continue;
            }
            insert('hack_shares', ['hack_id' => $id, 'faction_id' => (int) $f['id'], 'from_faction_id' => fid(), 'note' => $note, 'created_by' => $me['id'], 'created_at' => now()]);
            $names[] = $f['short'] ?: $f['name'];
            $prev = fid();
            $from = current_faction();
            set_faction_context((int) $f['id']);
            notify_users_with('forensics.view', 'forensics', ($from['short'] ?: $from['name']) . ' übergibt IT-Vorfall ' . $inc['incident'], url('forensics', ['id' => $id]), fn($u) => (int) $u['faction_id'] === (int) $f['id']);
            set_faction_context($prev);
        }
        if ($names) {
            audit('forensics.share', 'incident', $id, $inc['incident'] . ' → ' . implode(', ', $names));
            flash('success', 'Weitergegeben an ' . implode(', ', $names) . '.');
        } else {
            flash('error', 'Bitte eine Behörde wählen, die den Vorfall noch nicht hat.');
        }
    } elseif (post('action') === 'unshare' && $all) {
        q('DELETE FROM hack_shares WHERE hack_id = ? AND faction_id = ?', [$id, (int) post('faction')]);
        audit('forensics.unshare', 'incident', $id, $inc['incident']);
        flash('success', 'Weitergabe zurückgenommen.');
    } elseif (post('action') === 'status' && isset(INCIDENT_STATUS[post('status')])) {
        update('hacks', $id, ['incident_status' => post('status'), 'incident_note' => mb_substr(trim((string) post('incident_note')), 0, 8000)]);
        audit('forensics.update', 'incident', $id, $inc['incident'] . ': ' . INCIDENT_STATUS[post('status')][1]);
        flash('success', 'Gespeichert.');
    }
    redirect(url('forensics', ['id' => $id]));
}
$checks = ['ok' => ['green', 'stimmt'], 'bad' => ['red', 'weicht ab'], 'gap' => ['orange', 'Lücke']];

ob_start();
if ($inc):
    $shares = all('SELECT s.*, f.name, f.short, u.name AS by_name FROM hack_shares s JOIN factions f ON f.id = s.faction_id LEFT JOIN users u ON u.id = s.created_by WHERE s.hack_id = ? ORDER BY s.id', [$id]);
    $mine = array_column($shares, null, 'faction_id')[fid()] ?? null;
    $ready && audit('forensics.view', 'incident', $id, $inc['incident']); ?>
<div class="page-head"><div><h1>Vorfall <?= e($inc['incident']) ?></h1><p class="muted">Einbruch ins Behördennetz, betroffen: <strong><?= e($inc['authority']) ?></strong> · <?= e(fmt_datetime($inc['created_at'])) ?></p></div><a class="btn" href="<?= e(url('forensics')) ?>">Alle Vorfälle</a></div>
<?php if (!$ready): ?>
<div class="card"><p>Die Auswertung der Protokolle läuft noch bis <strong><?= e(fmt_datetime(forensics_ready_at($inc))) ?></strong>.</p></div>
<?php else: $lines = forensics_lines($id); $related = forensics_related($inc); ?>
<div class="grid-side wide-side reverse">
<section>
<div class="card"><h2>Spuren</h2>
    <table class="list compact"><thead><tr><th>Zeit</th><th>Art</th><th>Spur</th><th>Prüfsumme</th></tr></thead><tbody>
    <?php foreach ($lines as $l): ?><tr><td class="small"><?= e(fmt_date($l['at'], 'd.m.Y H:i:s')) ?></td><td><?= e($l['kind'] ?: '–') ?></td><td><?= $l['check'] === 'gap' ? '<em class="muted">' . e($l['text']) . '</em>' : e($l['text']) ?></td><td><span class="badge <?= $checks[$l['check']][0] ?>"><?= $checks[$l['check']][1] ?></span></td></tr><?php endforeach; ?>
    </tbody></table>
    <p class="hint">„Weicht ab“: Die Zeile wurde nachträglich verändert, ihr Inhalt ist nicht verlässlich. „Lücke“: Hier hat jemand etwas gelöscht. Sehr gute Täter hinterlassen keins von beidem.</p>
</div>
<?php if ($related): ?><div class="card"><h2>Gleiche Spuren in anderen Vorfällen</h2>
    <table class="list compact"><tbody><?php foreach ($related as $r): ?><tr><td><a href="<?= e(url('forensics', ['id' => $r['id']])) ?>"><?= e($r['incident']) ?></a></td><td><?= e(implode(', ', $r['marks'])) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
<div class="card"><h2>So geht es weiter</h2><ul class="small">
    <li><strong>Dienstausweis:</strong> War die Person im Dienst? Ist der Ausweis noch da? Gestohlene Ausweise sofort stornieren, sonst öffnen sie das Netz wieder.</li>
    <li><strong>Kennung:</strong> Unter diesem Namen wurde etwas hinterlegt. Weiß die Person davon?</li>
    <li><strong>Netzknoten und Gerätekennung</strong> bleiben gleich, wenn derselbe Rechner oder dieselbe Person noch einmal zuschlägt.</li>
</ul></div>
</section>
<section>
<?php if ($mine && $mine['note'] !== ''): ?><div class="card"><h2>Hinweis der Justiz</h2><p><?= nl($mine['note']) ?></p></div><?php endif; ?>
<?php if ($all): ?><div class="card"><h2>An die Polizei weitergeben</h2>
    <?php if ($shares): ?><table class="list compact"><tbody><?php foreach ($shares as $s): ?><tr><td><strong><?= e($s['short'] ?: $s['name']) ?></strong><br><span class="small muted"><?= e(fmt_datetime($s['created_at'])) ?><?= $s['by_name'] ? ' · ' . e($s['by_name']) : '' ?></span></td><td class="right"><?php if (can('forensics.manage')): ?><form method="post" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="unshare"><button class="btn small" name="faction" value="<?= (int) $s['faction_id'] ?>">Zurücknehmen</button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?>
    <?php $open = array_filter($police, fn($f) => !in_array((int) $f['id'], array_map('intval', array_column($shares, 'faction_id')), true)); ?>
    <?php if ($open && can('forensics.manage')): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="share">
        <?php foreach ($open as $f): ?><p><label class="choice"><input type="checkbox" name="to[]" value="<?= (int) $f['id'] ?>"<?= checked(count($open) === 1) ?>> <?= e($f['name']) ?></label></p><?php endforeach; ?>
        <div class="field"><label>Hinweis (optional)</label><textarea name="note" rows="3" maxlength="4000"></textarea></div><button class="btn primary">Weitergeben</button></form>
    <?php elseif (!$police): ?><p class="muted">Es gibt keine Polizeibehörde.</p><?php endif; ?></div><?php endif; ?>
<div class="card"><h2>Bearbeitung</h2>
    <?php if (can('forensics.manage')): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="status">
        <div class="field"><label>Stand</label><select name="status"><?php foreach (INCIDENT_STATUS as $k => [, $l]): ?><option value="<?= $k ?>"<?= selected($k, $inc['incident_status']) ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label>Vermerk (Justiz und beteiligte Polizei)</label><textarea name="incident_note" rows="6" maxlength="8000"><?= e($inc['incident_note']) ?></textarea></div><button class="btn primary">Speichern</button></form>
    <?php else: ?><p><span class="badge <?= INCIDENT_STATUS[$inc['incident_status']][0] ?>"><?= e(INCIDENT_STATUS[$inc['incident_status']][1]) ?></span></p><p><?= nl($inc['incident_note']) ?></p><?php endif; ?></div>
</section>
</div>
<?php endif; ?>
<?php else: $list = forensics_incidents(); ?>
<div class="page-head"><div><h1>IT-Forensik</h1><p class="muted"><?= $all ? 'Einbrüche ins Behördennetz mit den Spuren, die davon übrig sind. Von hier aus gehen Vorfälle an die Polizei.' : 'Vorfälle, die die Justiz an diese Behörde weitergegeben hat.' ?></p></div></div>
<div class="card"><table class="list"><thead><tr><th>Vorfall</th><th>Zeit</th><th>Betroffen</th><th>Spuren</th><th>Stand</th></tr></thead><tbody>
<?php foreach ($list as $r): $ok = forensics_ready_at($r) <= now(); ?><tr><td><a href="<?= e(url('forensics', ['id' => $r['id']])) ?>"><strong><?= e($r['incident']) ?></strong></a></td><td><?= e(fmt_datetime($r['created_at'])) ?></td><td><?= e($r['authority']) ?></td><td><?= $ok ? count(forensics_lines((int) $r['id'])) : '<span class="muted">Auswertung läuft</span>' ?></td><td><span class="badge <?= INCIDENT_STATUS[$r['incident_status']][0] ?>"><?= e(INCIDENT_STATUS[$r['incident_status']][1]) ?></span></td></tr><?php endforeach; ?>
<?php if (!$list): ?><tr><td colspan="5" class="muted"><?= $all ? 'Keine Vorfälle.' : 'Bisher wurde nichts weitergegeben.' ?></td></tr><?php endif; ?>
</tbody></table></div>
<?php endif;
$content = ob_get_clean();
$title = 'IT-Forensik';
require SAMS_ROOT . '/app/layout.php';
