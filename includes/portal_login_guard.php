<?php
/**
 * The portal sign-in's protection against password guessing - the same three things the
 * analyst sign-in has (auth/login.php), on the same settings (System -> Security):
 *
 *   ACCOUNT LOCKOUT  max_failed_logins wrong passwords for one account locks it for
 *                    lockout_duration_minutes (0 = off). Counted per typed identifier, so an
 *                    identifier nobody has locks exactly like a real one - the lock tells a
 *                    guesser nothing about which accounts exist.
 *   IP BAN           an address that keeps trying accounts that do not exist, or locked ones,
 *                    is banned for 24 hours: max_ip_attempts the first time, one fewer after
 *                    each ban, never below min_ip_attempts (0 = off). Its own scope, so a portal
 *                    ban does not stop that address reaching the analyst sign-in, or the other way.
 *   LOGIN HISTORY    every attempt in system_logs as log_type 'login' with "portal": true, so
 *                    Reporting -> Logs -> User logins shows both sign-ins.
 *
 * Counters live in the shared rate guard (includes/rate_guard.php): scopes 'portal_login'
 * (address) and 'portal_login_account' (identifier). No schema change.
 *
 * TRAP: like every rate guard, a database failure answers "not blocked" - a hiccup must never
 *   lock every requester out (see rate_guard.php).
 *
 * @wiki Security-Overview
 */
require_once __DIR__ . '/rate_guard.php';

/** A System -> Security setting as an int, or $default when it is not set. */
function portalLoginSetting(PDO $conn, string $key, int $default): int
{
    try {
        $s = $conn->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?');
        $s->execute([$key]);
        $v = $s->fetchColumn();
        return $v === false || $v === null || $v === '' ? $default : (int)$v;
    } catch (Throwable $e) { return $default; }
}

/** The address of this request - REMOTE_ADDR, never a header the caller writes. */
function portalLoginIp(): string
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

/** Why this attempt may not even be checked (banned address, locked identifier), or null. */
function portalLoginRefusal(PDO $conn, string $identifier): ?string
{
    $ip = portalLoginIp();
    if ($ip !== '' && ($m = rateGuardBlockedMinutes($conn, 'portal_login', $ip)) > 0) {
        return 'Too many failed sign-ins from your network. Try again in ' . $m . ' minute' . ($m === 1 ? '' : 's') . '.';
    }
    if (($m = rateGuardBlockedMinutes($conn, 'portal_login_account', mb_strtolower(trim($identifier)))) > 0) {
        return 'Account locked. Try again in ' . $m . ' minute' . ($m === 1 ? '' : 's') . '.';
    }
    return null;
}

/**
 * Take one attempt for the identifier BEFORE its password is checked. False: none left -
 * refuse without checking (the identifier is now locked). See rateGuardTake() for why the
 * count is taken first: counted after a wrong answer, a burst of parallel guesses all got
 * checked before any of them counted.
 */
function portalLoginTake(PDO $conn, string $identifier): bool
{
    $max = portalLoginSetting($conn, 'max_failed_logins', 0);
    return $max <= 0 || rateGuardTake($conn, 'portal_login_account', mb_strtolower(trim($identifier)), $max, 0,
                                      max(1, portalLoginSetting($conn, 'lockout_duration_minutes', 30)));
}

/**
 * A wrong password (or an account that does not exist). The identifier's attempt was already
 * taken (portalLoginTake()); when the account does not exist it is counted against the
 * address too, as the analyst sign-in counts it.
 */
function portalLoginFailed(PDO $conn, string $identifier, bool $accountExists): void
{
    $ipMax = portalLoginSetting($conn, 'max_ip_attempts', 0);
    $ip = portalLoginIp();
    if (!$accountExists && $ipMax > 0 && $ip !== '') {
        rateGuardHit($conn, 'portal_login', $ip, $ipMax, 0, 24 * 60, true, portalLoginSetting($conn, 'min_ip_attempts', 2));
    }
}

/** A refused attempt at a locked identifier counts against the address too (as on the analyst side). */
function portalLoginRefusedAttempt(PDO $conn): void
{
    $ipMax = portalLoginSetting($conn, 'max_ip_attempts', 0);
    $ip = portalLoginIp();
    if ($ipMax > 0 && $ip !== '') rateGuardHit($conn, 'portal_login', $ip, $ipMax, 0, 24 * 60, true, portalLoginSetting($conn, 'min_ip_attempts', 2));
}

/** The right password: the identifier's count starts again. */
function portalLoginSucceeded(PDO $conn, string $identifier): void
{
    rateGuardClear($conn, 'portal_login_account', mb_strtolower(trim($identifier)));
}

/** One row of login history. Never the password. Never fails the sign-in. */
function portalLoginLog(PDO $conn, string $identifier, bool $success): void
{
    try {
        $conn->prepare("INSERT INTO system_logs (log_type, analyst_id, details, created_datetime) VALUES ('login', NULL, ?, UTC_TIMESTAMP())")
             ->execute([json_encode([
                 'username'   => mb_substr($identifier, 0, 190),
                 'success'    => $success,
                 'portal'     => true,
                 'ip_address' => portalLoginIp() ?: 'unknown',
                 'user_agent' => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? 'unknown'), 0, 500),
             ])]);
    } catch (Throwable $e) { error_log('portal login log: ' . $e->getMessage()); }
}
