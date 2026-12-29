<?php
defined('SAMS_ROOT') || exit;
/** Speicherabbild (Stufe 3 und „Spur verwischen“). Erwartet $puzzle und $form aus public/hack.php. */
$n = (int) $puzzle['size'];
?>
<div class="hk-split matrix" id="matrix" data-size="<?= $n ?>" data-buffer="<?= (int) $puzzle['buffer'] ?>" data-goals="<?= e(json_encode($puzzle['goals'])) ?>">
    <div class="hk-grid" style="grid-template-columns:repeat(<?= $n ?>,1fr)"><?php foreach ($puzzle['grid'] as $i => $b): ?><button type="button" data-cell="<?= $i ?>"><?= e($b) ?></button><?php endforeach; ?></div>
    <div>
        <h2>Puffer</h2><div class="hk-buffer"><?= str_repeat('<i></i>', (int) $puzzle['buffer']) ?></div>
        <h2>Signaturen</h2><ul class="hk-goals"><?php foreach ($puzzle['goals'] as $g): ?><li><?= e(implode(' ', $g)) ?></li><?php endforeach; ?></ul>
        <?= $form('answer') ?><input type="hidden" name="x"><button type="button" class="hk-btn" data-reset>Zurücksetzen</button></form>
        <p class="hk-hint">Übertragen wird automatisch: sobald alle Signaturen stehen oder der Puffer voll ist. Ein voller Puffer ohne alle Signaturen zählt als Fehler.</p>
    </div>
</div>
