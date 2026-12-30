<?php
declare(strict_types=1);
defined('SAMS_ROOT') || exit;

/**
 * Zwei-Faktor-Anmeldung per Authenticator-App (TOTP nach RFC 6238,
 * kompatibel mit Google Authenticator, Microsoft Authenticator, Authy …).
 */

function base32_encode(string $data): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($data) as $c) {
        $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        $out .= $alphabet[bindec(str_pad($chunk, 5, '0'))];
    }
    return $out;
}

function base32_decode(string $b32): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $b32 = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $b32));
    $bits = '';
    foreach (str_split($b32) as $c) {
        $bits .= str_pad(decbin(strpos($alphabet, $c)), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) === 8) {
            $out .= chr(bindec($byte));
        }
    }
    return $out;
}

function totp_new_secret(): string
{
    return base32_encode(random_bytes(20));
}

function totp_code(string $secret, int $step): string
{
    $hash = hash_hmac('sha1', pack('J', $step), base32_decode($secret), true);
    $offset = ord($hash[19]) & 0x0f;
    $value = ((ord($hash[$offset]) & 0x7f) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);
    return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
}

/**
 * Code prüfen (±30 Sekunden Toleranz). Gibt den verwendeten Zeitschritt zurück
 * oder null. $lastStep verhindert, dass ein Code zweimal benutzt wird.
 */
function totp_verify(string $secret, string $code, int $lastStep = 0): ?int
{
    $code = preg_replace('/\D/', '', $code);
    if (strlen($code) !== 6 || $secret === '') {
        return null;
    }
    $now = intdiv(time(), 30);
    foreach ([0, -1, 1] as $d) {
        $step = $now + $d;
        if ($step > $lastStep && hash_equals(totp_code($secret, $step), $code)) {
            return $step;
        }
    }
    return null;
}

function totp_uri(string $secret, string $account): string
{
    $issuer = org('org_short');
    return 'otpauth://totp/' . rawurlencode($issuer . ':' . $account) . '?secret=' . $secret
        . '&issuer=' . rawurlencode($issuer) . '&digits=6&period=30';
}

/** Wiederherstellungscodes: 8 Stück, einmal anzeigen, nur als Hash speichern. */
function recovery_codes_generate(): array
{
    $plain = [];
    for ($i = 0; $i < 8; $i++) {
        $plain[] = strtolower(random_code(4) . '-' . random_code(4));
    }
    return $plain;
}

function recovery_codes_hash(array $plain): string
{
    return json_encode(array_map(fn($c) => password_hash($c, PASSWORD_DEFAULT), $plain));
}

/** Prüft einen Wiederherstellungscode und entwertet ihn. Gibt die neue Liste oder null zurück. */
function recovery_code_use(string $stored, string $code): ?string
{
    $hashes = json_decode($stored ?: '[]', true) ?: [];
    $code = strtolower(trim($code));
    foreach ($hashes as $i => $hash) {
        if (password_verify($code, $hash)) {
            unset($hashes[$i]);
            return json_encode(array_values($hashes));
        }
    }
    return null;
}

// ---------------------------------------------------------------- Vorgabe für das ganze Portal

/** Wann gilt die Zwei-Faktor-Anmeldung? Einstellung twofa_mode, nur für den Hauptadministrator. */
const TWOFA_MODES = [
    'off'      => ['Für alle ausgeschaltet', 'Niemand wird nach einem Code gefragt. Eingerichtete Apps bleiben gespeichert und gelten wieder, sobald du einschaltest.'],
    'optional' => ['Freiwillig', 'Jede Person entscheidet selbst, auch wenn ihr Rang die Pflicht hat.'],
    'ranks'    => ['Pflicht nach Rang', 'Pflicht für Ränge mit dem Recht „Zwei-Faktor-Anmeldung ist Pflicht“, für alle anderen freiwillig.'],
    'all'      => ['Pflicht für alle', 'Wer noch keine App eingerichtet hat, richtet sie beim nächsten Seitenaufruf ein. Ausgesperrt wird niemand.'],
];

function twofa_mode(): string
{
    $m = (string) setting('twofa_mode', 'ranks');
    return isset(TWOFA_MODES[$m]) ? $m : 'ranks';
}

/** Wird bei der Anmeldung dieses Kontos ein Code verlangt? */
function twofa_active(array $u): bool
{
    return !empty($u['totp_enabled']) && twofa_mode() !== 'off';
}

/** Muss dieses Konto die Zwei-Faktor-Anmeldung nutzen? */
function twofa_required(array $u): bool
{
    $mode = twofa_mode();
    return $mode === 'all' || ($mode === 'ranks' && in_array('security.2fa_required', user_permissions($u), true));
}

/** Code aus der App oder ein Wiederherstellungscode. Verbraucht ihn und gibt 'app', 'recovery' oder null zurück. */
function twofa_use_code(array $u, string $code): ?string
{
    $step = totp_verify((string) $u['totp_secret'], $code, (int) $u['totp_last_step']);
    if ($step !== null) {
        update('users', (int) $u['id'], ['totp_last_step' => $step]);
        return 'app';
    }
    $rest = recovery_code_use((string) $u['recovery_codes'], $code);
    if ($rest !== null) {
        update('users', (int) $u['id'], ['recovery_codes' => $rest]);
        audit('user.2fa_recovery_used', 'user', (int) $u['id']);
        return 'recovery';
    }
    return null;
}

/**
 * Vorgabe umstellen. Beim Wiedereinschalten werden Konten mit eingerichteter App abgemeldet: Ihre Sitzungen
 * sind ohne Code entstanden. $keep = Konto, das sich gerade mit Passwort und Code ausgewiesen hat.
 */
function twofa_set_mode(string $mode, int $keep = 0): void
{
    $old = twofa_mode();
    if (!isset(TWOFA_MODES[$mode]) || $mode === $old) {
        return;
    }
    save_setting('twofa_mode', $mode);
    setting('__reset');
    if ($old === 'off') {
        q('UPDATE users SET session_version = session_version + 1 WHERE totp_enabled = 1 AND id <> ?', [$keep]);
    }
    audit('settings.2fa', 'settings', 0, TWOFA_MODES[$old][0] . ' → ' . TWOFA_MODES[$mode][0]);
    foreach (all('SELECT id FROM users WHERE is_superadmin = 1 AND active = 1') as $a) {
        notify_user((int) $a['id'], 'security', 'Zwei-Faktor-Anmeldung: ' . TWOFA_MODES[$mode][0], url('twofa'));
    }
}

/** Umstellen aus der Verwaltung: nur der Hauptadministrator, mit Passwort und (falls eingerichtet) eigenem Code. Gibt eine Fehlermeldung oder '' zurück. */
function twofa_change_mode(array $me, string $mode, string $password, string $code): string
{
    if (empty($me['is_superadmin']) || !isset(TWOFA_MODES[$mode])) {
        return 'Das darf nur der Hauptadministrator.';
    }
    if (login_blocked($me['username'])) {
        return 'Zu viele Fehlversuche. Bitte in ' . LOGIN_WINDOW_MIN . ' Minuten erneut versuchen.';
    }
    if (!password_verify($password, $me['password_hash'])) {
        record_login_attempt($me['username'], false);
        return 'Passwort falsch. Es wurde nichts geändert.';
    }
    if (!empty($me['totp_enabled']) && twofa_use_code($me, $code) === null) {
        record_login_attempt($me['username'], false);
        return 'Der Code aus deiner Authenticator-App stimmt nicht. Es wurde nichts geändert.';
    }
    twofa_set_mode($mode, (int) $me['id']);
    return '';
}
