<?php
/** Ausweiskarten: Rechte an Ränge, die verwandte Dokumente schon ausstellen dürfen. */
return [
    'description' => 'Ausweiskarten (Personalausweis, Führerschein, Reisepass, Lizenzen, Dienstmarke …)',
    'up' => function (Schema $s): void {
        $add = $s->db->prepare('INSERT INTO rank_permissions (rank_id, permission) VALUES (?, ?)');
        foreach (array_fill_keys(['gov_ausweis', 'gov_fuehrerschein', 'gov_reisepass', 'gov_aufenthalt', 'gov_lizenz', 'gov_behinderung', 'gov_presse'], 'gov_genehmigung')
            + ['pd_waffenkarte' => 'pd_waffenschein', 'doj_anwaltsausweis' => 'doj_ladung', 'med_versicherung' => 'med_schweigepflicht', 'med_organspende' => 'med_schweigepflicht',
                'med_notfall' => 'attest', 'besucherausweis' => 'schreiben', 'dienstmarke' => 'dienstausweis'] as $new => $like) {
            foreach ($s->db->query("SELECT DISTINCT rank_id FROM rank_permissions WHERE permission = 'documents.issue.$like'
                AND rank_id NOT IN (SELECT rank_id FROM rank_permissions WHERE permission = 'documents.issue.$new')")->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $add->execute([$id, 'documents.issue.' . $new]);
            }
        }
    },
];
