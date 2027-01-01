<?php
/**
 * Current-password re-checks - the "enter your password" asked by a signed-in
 * person before something sensitive (change password, turn off MFA).
 *
 * The person already holds a session, so the sign-in's own limits never see these
 * guesses. Without a limit here, whoever holds a session (a stolen cookie, a
 * computer left unlocked) can try password after password until one is right - and
 * then change it, or switch off the second factor. So wrong answers are counted per
 * ACCOUNT (not per address: the session's owner and the guesser share one), and
 * after PASSWORD_RECHECK_LIMIT wrong answers in PASSWORD_RECHECK_WINDOW minutes the
 * account's re-checks are refused for PASSWORD_RECHECK_BLOCK minutes. A right answer
 * starts the count again.
 *
 * Built on the shared rate guard (includes/rate_guard.php), scope 'password_recheck',
 * subject "analyst:<id>" or "user:<id>" - so before Database Verification has made
 * that table there is no limit, as everywhere else the guard is used.
 *
 *   if ($m = passwordRecheckBlockedMinutes($conn, 'analyst', $id)) { ...refuse, say wait $m... }
 *   if (!password_verify(...)) { passwordRecheckFailed($conn, 'analyst', $id); ...refuse... }
 *   passwordRecheckPassed($conn, 'analyst', $id);
 *
 * TRAP: check the block BEFORE password_verify(), and refuse even when the password
 *   given is right. Checking after would let a blocked guesser keep learning which
 *   guess was right from the different answer.
 */
require_once __DIR__ . '/rate_guard.php';

const PASSWORD_RECHECK_LIMIT  = 5;
const PASSWORD_RECHECK_WINDOW = 15;
const PASSWORD_RECHECK_BLOCK  = 15;

function passwordRecheckSubject(string $type, int $id): string
{
    return ($type === 'analyst' ? 'analyst' : 'user') . ':' . $id;
}

/** Minutes this account's re-checks are still refused for; 0 = go ahead. */
function passwordRecheckBlockedMinutes(PDO $conn, string $type, int $id): int
{
    return rateGuardBlockedMinutes($conn, 'password_recheck', passwordRecheckSubject($type, $id));
}

/** Count a wrong answer. */
function passwordRecheckFailed(PDO $conn, string $type, int $id): void
{
    rateGuardHit($conn, 'password_recheck', passwordRecheckSubject($type, $id),
                 PASSWORD_RECHECK_LIMIT, PASSWORD_RECHECK_WINDOW, PASSWORD_RECHECK_BLOCK);
}

/** A right answer: the count starts again. */
function passwordRecheckPassed(PDO $conn, string $type, int $id): void
{
    rateGuardClear($conn, 'password_recheck', passwordRecheckSubject($type, $id));
}

/** The refusal a blocked re-check answers with. */
function passwordRecheckRefusal(int $minutes): array
{
    $w = rateGuardWait($minutes);
    return ['success' => false, 'error' => 'Too many wrong passwords. Please wait ' . $w['n'] . ' ' . ($w['n'] === 1 ? rtrim($w['unit'], 's') : $w['unit']) . ' and try again.'];
}
