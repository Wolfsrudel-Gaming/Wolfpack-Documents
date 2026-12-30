<?php
declare(strict_types=1);
defined('SAMS_ROOT') || exit;

/**
 * Pflichtangaben für Webseiten zu einem FiveM-Server (Creator Platform License Agreement, Abschnitt 2.3):
 * gültige Kontakt-E-Mail und deutlicher Hinweis, dass Rockstar Games den Server nicht genehmigt, sponsert oder unterstützt.
 * Gilt für das ganze Portal; Pflege: Einstellungen → Pflichtangaben (nur Hauptadministrator).
 */

function legal_server_name(): string
{
    return trim((string) setting('legal_server_name', ''));
}

function legal_email(): string
{
    $m = trim((string) setting('legal_email', ''));
    return filter_var($m, FILTER_VALIDATE_EMAIL) ? $m : '';
}

function legal_complete(): bool
{
    return legal_server_name() !== '' && legal_email() !== '';
}

/** Wortlaut aus dem Vertrag. Bleibt in jeder Oberflächensprache englisch. */
function legal_notice(): string
{
    return mb_strtoupper(legal_server_name() ?: 'This server') . ' IS NOT APPROVED, SPONSORED, OR ENDORSED BY ROCKSTAR GAMES.';
}

/** Fußzeile für alle Seiten, die ohne Anmeldung erreichbar sind. */
function legal_footer(string $class = ''): string
{
    $mail = legal_email();
    return '<footer class="legal-note no-print ' . e($class) . '"><strong>' . e(legal_notice()) . '</strong><span>'
        . ($mail !== '' ? e(t('Kontakt')) . ': <a href="mailto:' . e($mail) . '">' . e($mail) . '</a> · ' : '')
        . '<a href="legal.php">' . e(t('Rechtliches')) . '</a></span></footer>';
}
