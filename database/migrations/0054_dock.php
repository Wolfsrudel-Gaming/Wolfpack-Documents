<?php
/** Andockstellen für alle Bereiche: angemeldete Flüge (Flugplan → in der Luft → gelandet) und Art des Fahrzeugs (Land, Luft, Wasser, Anhänger). */
return [
    'description' => 'Flüge anmelden, Fahrzeugregister mit Luft- und Wasserfahrzeugen',
    'up' => function (Schema $s): void {
        $fk = $s->fk();
        $str = $s->str();
        $dt = $s->datetime();
        $s->addColumn('vehicles', 'vclass', $s->str(16) . " DEFAULT 'land'");
        $s->exec("CREATE TABLE IF NOT EXISTS flight_plans (
            id {$s->pk()}, faction_id $fk NOT NULL DEFAULT 1, status {$s->str(16)} NOT NULL DEFAULT 'planned', aircraft_id $fk NULL, callsign {$s->str(32)} DEFAULT '', registration {$s->str(32)} DEFAULT '',
            pilot_id $fk NULL, pilot_name $str DEFAULT '', pilot_citizen_id {$s->str(64)} DEFAULT '', crew $str DEFAULT '', persons INTEGER NOT NULL DEFAULT 1, mission $str DEFAULT '',
            start_place $str DEFAULT '', end_place $str DEFAULT '', departure_at $dt NULL, started_at $dt NULL, ended_at $dt NULL, minutes INTEGER NOT NULL DEFAULT 0,
            winch_ops INTEGER NOT NULL DEFAULT 0, landings INTEGER NOT NULL DEFAULT 0, note $str DEFAULT '', flight_id $fk NULL, source $str DEFAULT '', created_by $fk NULL, created_at $dt NOT NULL, updated_at $dt NULL
        ){$s->engine()}");
        $s->index('idx_flight_plans_faction', 'flight_plans', 'faction_id, status');
        $s->index('idx_flight_plans_aircraft', 'flight_plans', 'aircraft_id, status');
    },
];
