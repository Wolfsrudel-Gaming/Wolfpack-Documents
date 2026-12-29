<?php
/**
 * Systemeinbruch im Spiel: Hacking-PCs, Einbrüche und das interne Protokoll (nur für den Hauptadministrator).
 * Eingeschleuste Dokumente liegen in documents und sind echt; gelöschte Zeilen bleiben als Sicherung im Protokoll.
 * Dazu die Spuren im Spiel (IT-Forensik): Die Justiz sieht sie und gibt sie an die Polizei weiter; gute Hacker verwischen sie.
 */
return [
    'description' => 'Systemeinbruch (Hacking-PCs, Einbrüche, internes Protokoll) und IT-Forensik',
    'up' => function (Schema $s): void {
        $fk = $s->fk();
        $dt = $s->datetime();
        $str = $s->str();
        $s->exec("CREATE TABLE IF NOT EXISTS hack_sites (
            id {$s->pk()}, name $str NOT NULL, x DOUBLE NOT NULL DEFAULT 0, y DOUBLE NOT NULL DEFAULT 0, z DOUBLE NOT NULL DEFAULT 0, heading DOUBLE NOT NULL DEFAULT 0,
            prop_model {$s->str(64)} DEFAULT '', notes $str DEFAULT '', server_id $fk NULL, active INTEGER NOT NULL DEFAULT 1, created_at $dt NOT NULL, updated_at $dt NULL
        ){$s->engine()}");
        $s->exec("CREATE TABLE IF NOT EXISTS hacks (
            id {$s->pk()}, session_hash {$s->str(64)} NOT NULL, status {$s->str(16)} NOT NULL DEFAULT 'session', targets {$s->text()}, faction_id $fk NULL,
            level {$s->str(16)} NOT NULL DEFAULT 'extreme', stage INTEGER NOT NULL DEFAULT 0, round INTEGER NOT NULL DEFAULT 0, state {$s->text()}, mistakes INTEGER NOT NULL DEFAULT 0,
            trace DOUBLE NOT NULL DEFAULT 0, trace_at $dt NULL, alarm INTEGER NOT NULL DEFAULT 0, changes INTEGER NOT NULL DEFAULT 0, max_changes INTEGER NOT NULL DEFAULT 0,
            rev INTEGER NOT NULL DEFAULT 0, no_traces INTEGER NOT NULL DEFAULT 0, incident {$s->str(32)} DEFAULT '', incident_status {$s->str(16)} DEFAULT 'open',
            incident_note {$s->text()}, site_id $fk NULL, server_id $fk NULL, source $str DEFAULT '', street $str DEFAULT '', license $str DEFAULT '', player $str DEFAULT '',
            created_at $dt NOT NULL, access_at $dt NULL, ended_at $dt NULL, expires_at $dt NOT NULL
        ){$s->engine()}");
        $s->exec("CREATE TABLE IF NOT EXISTS hack_log (
            id {$s->pk()}, hack_id $fk NULL, action {$s->str(32)} NOT NULL, faction_id $fk NULL, object_type {$s->str(32)} DEFAULT '', object_id $fk NULL,
            label $str DEFAULT '', number {$s->str(64)} DEFAULT '', verify_code {$s->str(16)} DEFAULT '', issuer_id $fk NULL, details {$s->text()}, backup {$s->text()},
            created_at $dt NOT NULL, undone_at $dt NULL, undone_by $fk NULL
        ){$s->engine()}");
        $s->exec("CREATE TABLE IF NOT EXISTS hack_traces (
            id {$s->pk()}, hack_id $fk NOT NULL, kind {$s->str(16)} NOT NULL, label $str NOT NULL, shown $str DEFAULT '', state {$s->str(16)} NOT NULL DEFAULT 'clear',
            fails INTEGER NOT NULL DEFAULT 0, fixed INTEGER NOT NULL DEFAULT 0, created_at $dt NOT NULL
        ){$s->engine()}");
        $s->exec("CREATE TABLE IF NOT EXISTS hack_shares (
            id {$s->pk()}, hack_id $fk NOT NULL, faction_id $fk NOT NULL, from_faction_id $fk NULL, note {$s->text()}, created_by $fk NULL, created_at $dt NOT NULL
        ){$s->engine()}");
        $s->index('idx_hacks_session', 'hacks', 'session_hash');
        $s->index('idx_hacks_license', 'hacks', 'license');
        $s->index('idx_hack_log_hack', 'hack_log', 'hack_id');
        $s->index('idx_hack_log_number', 'hack_log', 'number');
        $s->index('idx_hack_log_object', 'hack_log', 'object_type, object_id');
        $s->index('idx_hack_traces_hack', 'hack_traces', 'hack_id');
        $s->index('idx_hack_shares_faction', 'hack_shares', 'faction_id, hack_id');

        // Modul IT-Forensik für bestehende Justiz und Polizei (mit eigener Modulauswahl); Rechte für bestehende Ränge
        $byFaction = [];
        foreach ($s->db->query('SELECT id, kind, modules FROM factions')->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $kind = $f['kind'] ?: 'medical';
            $mods = json_decode((string) $f['modules'], true);
            if (is_array($mods) && in_array($kind, ['justice', 'police'], true) && !in_array('forensics', $mods, true)) {
                $mods[] = 'forensics';
                $s->db->prepare('UPDATE factions SET modules = ? WHERE id = ?')->execute([json_encode(array_values($mods)), $f['id']]);
            }
            $byFaction[(int) $f['id']] = $kind;
        }
        $add = $s->db->prepare('INSERT INTO rank_permissions (rank_id, permission) VALUES (?, ?)');
        foreach ($s->db->query('SELECT id, faction_id FROM ranks')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!in_array($byFaction[(int) $r['faction_id']] ?? '', ['justice', 'police'], true)) {
                continue;
            }
            $has = $s->db->query('SELECT permission FROM rank_permissions WHERE rank_id = ' . (int) $r['id'])->fetchAll(PDO::FETCH_COLUMN);
            $grant = array_merge(in_array('wanted.view', $has, true) ? ['forensics.view'] : [], in_array('wanted.manage', $has, true) ? ['forensics.manage'] : []);
            foreach (array_diff($grant, $has) as $p) {
                $add->execute([$r['id'], $p]);
            }
        }
    },
];
