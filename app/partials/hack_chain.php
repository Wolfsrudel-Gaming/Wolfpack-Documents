<?php
defined('SAMS_ROOT') || exit;
/** Zertifikatskette (Stufe 4 und „Spur verschleiern“). Erwartet $puzzle und $form aus public/hack.php. */
?>
<div class="hk-split chain" id="chain" data-links="<?= e(json_encode($puzzle['links'])) ?>" data-values="<?= e(json_encode($puzzle['values'])) ?>" data-states="<?= (int) $puzzle['states'] ?>" data-moves="<?= (int) $puzzle['moves'] ?>">
    <svg viewBox="0 0 600 440" role="group" aria-label="Zertifikate"></svg>
    <div>
        <h2>Klicks übrig</h2><p class="hk-moves" id="moves"><?= (int) $puzzle['moves'] ?></p>
        <h2>Abhängigkeiten</h2><ul class="hk-goals"><?php foreach ($puzzle['links'] as $i => $l): ?><li><?= chr(65 + $i) ?> → <?= $l ? e(implode(', ', array_map(fn($x) => chr(65 + $x), $l))) : 'keine' ?></li><?php endforeach; ?></ul>
        <?= $form('answer') ?><input type="hidden" name="x"><button type="button" class="hk-btn" data-reset>Zurücksetzen</button></form>
        <p class="hk-hint">Übertragen wird automatisch, wenn alle auf 0 stehen. Zurücksetzen kostet nur Zeit.</p>
    </div>
</div>
