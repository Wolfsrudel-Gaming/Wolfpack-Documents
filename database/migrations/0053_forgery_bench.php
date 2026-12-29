<?php
/** Fälscherwerkbank: Handarbeit in Schritten (Plan, Ergebnisse, sichtbare Fehler) und Erfahrung je Spielfigur. */
return [
    'description' => 'Fälschungen: Werkbank mit Handarbeit und Erfahrung',
    'up' => function (Schema $s): void {
        $s->addColumn('forgeries', 'level', $s->str(16) . " DEFAULT ''");
        $s->addColumn('forgeries', 'skill_key', $s->str() . " DEFAULT ''");
        $s->addColumn('forgeries', 'work', $s->text() . ' NULL');
        $s->addColumn('forgeries', 'flaws', $s->text() . ' NULL');
        $s->exec("CREATE TABLE IF NOT EXISTS forgery_skills (
            id {$s->pk()}, skill_key {$s->str()} NOT NULL, player {$s->str()} DEFAULT '', points INTEGER NOT NULL DEFAULT 0, made INTEGER NOT NULL DEFAULT 0, good INTEGER NOT NULL DEFAULT 0,
            failed INTEGER NOT NULL DEFAULT 0, best INTEGER NOT NULL DEFAULT 0, created_at {$s->datetime()} NOT NULL, updated_at {$s->datetime()} NULL
        ){$s->engine()}");
        $s->index('idx_forgery_skills_key', 'forgery_skills', 'skill_key', true);
    },
];
