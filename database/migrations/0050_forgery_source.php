<?php
/** Fälschungen aus fremden Skripten: Herkunft (Schnittstelle) für die Übersicht der Administration. */
return [
    'description' => 'Fälschungen: Herkunft aus fremden Skripten',
    'up' => function (Schema $s): void {
        $s->addColumn('forgeries', 'source', "{$s->str()} DEFAULT ''");
    },
];
