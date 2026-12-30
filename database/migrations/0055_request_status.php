<?php
/** Erledigte Tauglichkeits-Anforderungen trugen einen Status, den die Behördenanfragen nicht kennen. */
return [
    'description' => 'Behördenanfragen: beantwortete Tauglichkeits-Anforderungen richtig anzeigen',
    'up' => function (Schema $s): void {
        $s->exec("UPDATE agency_requests SET status = 'answered' WHERE status = 'done'");
    },
];
