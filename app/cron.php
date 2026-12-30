<?php
declare(strict_types=1);
defined('SAMS_ROOT') || exit;

/** Regelmäßige Aufgaben: Berichte, Rollen-Sync, Erinnerungen, Webhooks und Discord-Nachrichten. */
function run_cron(callable $out): void
{
    duty_autoclose();
    // Je Fraktion: Berichte (eigene Webhooks), Rollen-Sync (eigene Zuordnung), Dienstplan-Erinnerungen
    each_faction(function (array $f) use ($out) {
        $tag = count(factions()) > 1 ? '[' . ($f['short'] ?: $f['name']) . '] ' : '';
        // Wochenbericht montags ab 8 Uhr für die Vorwoche, Monatsbericht am 1. ab 8 Uhr
        if ((int) date('G') >= 8) {
            if (setting('report_weekly', '0') === '1' && date('N') === '1' && setting('report_last_weekly') !== date('o-W')) {
                [$from, $to, $label] = stats_period('lastweek');
                notify_webhook('reports', stats_discord_embed(stats_collect($from, $to), $label));
                save_setting('report_last_weekly', date('o-W'));
                $out($tag . 'Wochenbericht ' . $label . ' eingereiht.');
            }
            if (setting('report_monthly', '0') === '1' && date('j') === '1' && setting('report_last_monthly') !== date('Y-m')) {
                [$from, $to, $label] = stats_period('lastmonth');
                notify_webhook('reports', stats_discord_embed(stats_collect($from, $to), $label));
                save_setting('report_last_monthly', date('Y-m'));
                $out($tag . 'Monatsbericht ' . $label . ' eingereiht.');
            }
        }
        // Rollen-Sync stündlich
        if (discord_role_map() && time() - (int) setting('discord_last_sync_f' . $f['id'], '0') >= 3600) {
            save_setting('discord_last_sync_f' . $f['id'], (string) time());
            foreach (discord_sync_all() as $c) {
                $out($tag . 'Rollen-Sync: ' . $c);
            }
        }
        if ($r = roster_cron()) {
            $out($tag . "Dienstplan: $r Erinnerung(en)/Warnung(en).");
        }
        if ($r = fire_cron()) {
            $out($tag . "Geräte/Atemschutz: $r Hinweis(e) auf fällige Prüfungen.");
        }
        if ($r = fitness_cron()) {
            $out($tag . "Tauglichkeit: $r Nachweis(e) laufen bald ab.");
        }
        if ($r = license_cron()) {
            $out($tag . "Lizenzen: $r laufen bald ab.");
        }
        if ($r = court_cron()) {
            $out($tag . "Gericht: $r Erinnerung(en) zu Terminen und Fristen.");
        }
    });
    if ($r = integration_deliver()) {
        $out("Schnittstellen: $r Ereignis(se) per Webhook zugestellt.");
    }
    if ($r = integration_cleanup()) {
        $out("Schnittstellen: $r alte(s) Ereignis(se) gelöscht.");
    }
    $n = discord_flush(host_mode() ? 5 : 100); // im Spielserver in kleinen Portionen, weil Seitenaufrufe so lange warten
    if ($n) {
        $out("$n Discord-Nachricht(en) gesendet.");
    }
}
