<?php
/**
 * What happens to an account's other ways in when its password or second factor
 * changes - one place, called from every spot that changes them.
 *
 * A password is changed (or reset by an administrator) because it may be known to
 * someone else. So whatever that someone may already hold has to stop working too:
 *
 *   analyst   every other signed-in session (analyst_sessions - ended on its next
 *             request), every "Keep me signed in" token but this browser's, every
 *             trusted device (the "don't ask for a code on this device" skips), every
 *             unused reset link
 *   portal    every unused reset link; every other portal session ends on its next
 *             request, through the password fingerprint includes/portal_active_gate.php checks
 *
 * A change of second factor (MFA turned on or off) ends the trusted devices: they
 * were trusted to skip the OLD factor.
 *
 * $keepThisSession: true when the person changed their own password in this browser
 * (they stay signed in here); false for a reset link or an administrator's reset,
 * where every session of the account ends - never the administrator's own.
 *
 * TRAP: each step is on its own and a failure is logged, never thrown. The password
 *   is already changed when this runs; a missing table (before Database Verification)
 *   must not turn a successful change into an error the person retries.
 */
require_once __DIR__ . '/analyst_sessions.php';
require_once __DIR__ . '/keep_signed_in.php';

function credentialsChanged(PDO $conn, string $type, int $id, bool $keepThisSession): void
{
    if ($id <= 0) return;
    $step = function (string $what, callable $fn) {
        try { $fn(); } catch (Throwable $e) { error_log("credentialsChanged ($what): " . $e->getMessage()); }
    };
    if ($type === 'analyst') {
        $step('sessions', function () use ($conn, $id, $keepThisSession) {
            if ($keepThisSession && $id === (int)($_SESSION['analyst_id'] ?? 0)) analystSessionRevoke($conn, $id, null);   // all but this one
            else analystSessionRevokeAny($conn, $id, null);                                                              // all (never the caller's own)
            // A token with no session row (its browser closed) is a way back in too; analystSessionRevoke*
            // already deletes those, keeping only this browser's own when it is the same account.
        });
        $step('trusted devices', function () use ($conn, $id) {
            $conn->prepare("DELETE FROM trusted_devices WHERE analyst_id = ?")->execute([$id]);
        });
        $step('reset links', function () use ($conn, $id) {
            $conn->prepare("UPDATE password_reset_tokens SET used = 1 WHERE analyst_id = ? AND used = 0")->execute([$id]);
        });
        return;
    }
    $step('reset links', function () use ($conn, $id) {
        $conn->prepare("UPDATE user_password_reset_tokens SET used = 1 WHERE user_id = ? AND used = 0")->execute([$id]);
    });
    // Other portal sessions end on their next request: their password fingerprint no longer
    // matches (portal_active_gate.php). This one, when it made the change, is given the new one.
    if ($keepThisSession && $id === (int)($_SESSION['ss_user_id'] ?? 0)) {
        $step('this session', function () use ($conn, $id) { portalSessionMark($conn, $id); });
    }
}

/**
 * MFA turned on or off: devices trusted to skip the old factor are trusted no longer, and
 * unused reset links (issued while the old factor stood) stop working too - a reset is
 * re-enrolment's way round, so a link from before must not outlive it.
 */
function secondFactorChanged(PDO $conn, string $type, int $id): void
{
    if ($id <= 0) return;
    try {
        if ($type === 'analyst') {
            $conn->prepare("DELETE FROM trusted_devices WHERE analyst_id = ?")->execute([$id]);   // only analysts have trusted devices
            $conn->prepare("UPDATE password_reset_tokens SET used = 1 WHERE analyst_id = ? AND used = 0")->execute([$id]);
        } else {
            $conn->prepare("UPDATE user_password_reset_tokens SET used = 1 WHERE user_id = ? AND used = 0")->execute([$id]);
        }
    } catch (Throwable $e) { error_log('secondFactorChanged: ' . $e->getMessage()); }
}
