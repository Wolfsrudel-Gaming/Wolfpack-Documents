<?php
/** Atemschutz: „Belastungsübung (Atemschutzstrecke)“ passte auf MariaDB nicht in die Spalte. */
return [
    'description' => 'Atemschutz: längere Bezeichnung der Eintragsart',
    'up' => function (Schema $s): void {
        if ($s->mysql()) {
            $s->exec('ALTER TABLE breathing_log MODIFY kind VARCHAR(64) NOT NULL');
        }
    },
];
