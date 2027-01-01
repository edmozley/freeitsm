<?php
/**
 * Rate guard - count attempts and block a source that makes too many, anywhere it
 * is wanted (Ed, 28 Nov 2026: "turn that code into a shared thing so it can be reused
 * wherever we see fit"). It began as the analyst sign-in's IP ban (auth/login.php,
 * table ip_login_bans), and that sign-in now uses it as one scope among others.
 *
 * A guard is a SCOPE (what is being protected, e.g. 'login', 'portal_register') and a
 * SUBJECT (who is counted: an IP address, an email address, anything up to 191
 * characters). Each (scope, subject) keeps a count; when it reaches the limit the
 * subject is blocked for a while, and the count starts again.
 *
 *   if (($m = rateGuardBlockedMinutes($conn, 'portal_register', $ip)) > 0) { ... refuse ... }
 *   rateGuardHit($conn, 'portal_register', $ip, limit: 5, windowMinutes: 60, blockMinutes: 60);
 *
 * Options on rateGuardHit():
 *   windowMinutes  attempts older than this no longer count (0 = they never expire,
 *                  which is how the sign-in has always counted)
 *   escalate       each block lowers the next limit by one, down to escalateFloor -
 *                  a repeat offender is blocked sooner each time (the sign-in's rule)
 *
 * TRAP: a guard must never lock everybody out because the database misbehaves. Every
 *   read that fails answers "not blocked", and every write that fails is skipped, as
 *   the sign-in's own ban always did: before Database Verification has made the table
 *   there is simply no guard. Refusing on a database error would turn a hiccup into
 *   an outage for every sign-in.
 *
 * @wiki Rate-Guard-Developer-Guide
 */

/** Has Database Verification created the table? */
function rateGuardReady(PDO $conn): bool
{
    static $ready = [];
    $k = spl_object_id($conn);
    if (!isset($ready[$k])) {
        try { $ready[$k] = (bool)$conn->query("SHOW TABLES LIKE 'rate_guard'")->fetchColumn(); }
        catch (Throwable $e) { $ready[$k] = false; }
    }
    return $ready[$k];
}

/** The subject as stored: trimmed and lower-cased (an email address counts once however it is typed). */
function rateGuardSubject(string $subject): string
{
    return mb_substr(strtolower(trim($subject)), 0, 191);
}

/**
 * Minutes until this subject may try again in this scope; 0 when it is not blocked.
 *
 * @param string $scope    what is protected, e.g. 'login'
 * @param string $subject  who is counted, e.g. an IP address
 */
function rateGuardBlockedMinutes(PDO $conn, string $scope, string $subject): int
{
    if (!rateGuardReady($conn)) return 0;
    try {
        $s = $conn->prepare("SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), blocked_until) FROM rate_guard
                              WHERE scope = ? AND subject = ? AND blocked_until > UTC_TIMESTAMP()");
        $s->execute([$scope, rateGuardSubject($subject)]);
        $secs = $s->fetchColumn();
        return $secs === false ? 0 : max(1, (int)ceil((int)$secs / 60));
    } catch (Throwable $e) {
        return 0;   // see the TRAP above
    }
}

/**
 * Count one attempt. Returns true when this attempt reached the limit and the subject
 * is now blocked (the caller may refuse this attempt too, or let it through and refuse
 * the next - the sign-in refuses the next).
 *
 * @param string $scope          what is protected
 * @param string $subject        who is counted
 * @param int    $limit          attempts that trigger a block; 0 or less turns the guard off
 * @param int    $windowMinutes  attempts older than this are forgotten (0 = never)
 * @param int    $blockMinutes   how long a block lasts
 * @param bool   $escalate       each earlier block lowers the limit by one...
 * @param int    $escalateFloor  ...but never below this
 */
function rateGuardHit(PDO $conn, string $scope, string $subject, int $limit, int $windowMinutes, int $blockMinutes,
                      bool $escalate = false, int $escalateFloor = 1): bool
{
    if ($limit <= 0 || !rateGuardReady($conn)) return false;
    $subject = rateGuardSubject($subject);
    try {
        $s = $conn->prepare("SELECT id, attempt_count, block_count,
                                    (last_attempt IS NOT NULL AND last_attempt < UTC_TIMESTAMP() - INTERVAL ? MINUTE) AS stale
                               FROM rate_guard WHERE scope = ? AND subject = ?");
        $s->execute([max(1, $windowMinutes), $scope, $subject]);
        $row = $s->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $conn->prepare("INSERT INTO rate_guard (scope, subject, attempt_count, block_count, last_attempt) VALUES (?, ?, 1, 0, UTC_TIMESTAMP())")
                 ->execute([$scope, $subject]);
            if ($limit > 1) return false;
            $s->execute([max(1, $windowMinutes), $scope, $subject]);
            $row = $s->fetch(PDO::FETCH_ASSOC);
            $attempts = 1;
        } else {
            $attempts = ($windowMinutes > 0 && (int)$row['stale'] === 1) ? 1 : (int)$row['attempt_count'] + 1;
        }
        $threshold = $escalate ? max($escalateFloor, $limit - (int)$row['block_count']) : $limit;
        if ($attempts >= $threshold) {
            $conn->prepare("UPDATE rate_guard SET attempt_count = 0, block_count = block_count + 1,
                                   blocked_until = UTC_TIMESTAMP() + INTERVAL ? MINUTE, last_attempt = UTC_TIMESTAMP() WHERE id = ?")
                 ->execute([max(1, $blockMinutes), (int)$row['id']]);
            return true;
        }
        $conn->prepare("UPDATE rate_guard SET attempt_count = ?, last_attempt = UTC_TIMESTAMP() WHERE id = ?")->execute([$attempts, (int)$row['id']]);
    } catch (Throwable $e) {
        error_log("rate guard ($scope): " . $e->getMessage());   // see the TRAP above
    }
    return false;
}

/**
 * TAKE one attempt before doing the thing the guard protects (checking a password).
 * Returns false when none is left - refuse WITHOUT checking - and blocks the subject.
 * A success afterwards should rateGuardClear() so the count starts again.
 *
 * Why not rateGuardBlockedMinutes() then rateGuardHit() after a wrong answer: that is
 * check, then act - parallel requests all pass the check before any of them counts,
 * so a burst of wrong passwords gets far more guesses than the limit says. Here the
 * count goes up in ONE statement (the unique key on scope + subject makes two
 * requests queue on the row), so exactly $limit attempts are ever let through.
 *
 * TRAP: as everywhere in this file, a database problem answers "go ahead".
 */
function rateGuardTake(PDO $conn, string $scope, string $subject, int $limit, int $windowMinutes, int $blockMinutes): bool
{
    if ($limit <= 0 || !rateGuardReady($conn)) return true;
    if (rateGuardBlockedMinutes($conn, $scope, $subject) > 0) return false;
    $subject = rateGuardSubject($subject);
    try {
        // In ON DUPLICATE KEY UPDATE the assignments run left to right, so attempt_count is
        // worked out from the OLD blocked_until and last_attempt. An ended block starts the
        // count again; a running one never does.
        // TRAP: THIS request's count comes back from the same statement (LAST_INSERT_ID(expr)
        //   is per connection). Read back with a SELECT, it is whatever parallel requests have
        //   made it since - a request that took attempt 2 could read 7 and refuse itself, and
        //   one that read the row after a reset to 0 was let through: a burst got 1 or 7
        //   checks, never the 3 it should. And the block no longer resets the count to 0, which
        //   let requests already past the block check start counting again.
        $st = $conn->prepare("INSERT INTO rate_guard (scope, subject, attempt_count, block_count, last_attempt) VALUES (?, ?, 1, 0, UTC_TIMESTAMP())
                        ON DUPLICATE KEY UPDATE
                          attempt_count = LAST_INSERT_ID(IF(blocked_until IS NOT NULL AND blocked_until <= UTC_TIMESTAMP(), 1,
                                          IF(? > 0 AND last_attempt < UTC_TIMESTAMP() - INTERVAL ? MINUTE, 1, attempt_count + 1))),
                          blocked_until = IF(blocked_until IS NOT NULL AND blocked_until <= UTC_TIMESTAMP(), NULL, blocked_until),
                          last_attempt = UTC_TIMESTAMP()");
        $st->execute([$scope, $subject, $windowMinutes, max(1, $windowMinutes)]);
        // 1 row affected = the row was just made (this is attempt 1); 2 = updated, and
        // lastInsertId() is the LAST_INSERT_ID(expr) set above.
        $count = $st->rowCount() === 1 ? 1 : (int)$conn->lastInsertId();
        if ($count > $limit) {
            $conn->prepare("UPDATE rate_guard SET block_count = block_count + 1, blocked_until = UTC_TIMESTAMP() + INTERVAL ? MINUTE
                             WHERE scope = ? AND subject = ? AND blocked_until IS NULL")
                 ->execute([max(1, $blockMinutes), $scope, $subject]);
            return false;
        }
    } catch (Throwable $e) {
        error_log("rate guard take ($scope): " . $e->getMessage());
    }
    return true;
}

/**
 * Forget a subject in a scope - a block lifted by an administrator, or a count that
 * should start again after a success.
 */
function rateGuardClear(PDO $conn, string $scope, string $subject): void
{
    if (!rateGuardReady($conn)) return;
    try { $conn->prepare("DELETE FROM rate_guard WHERE scope = ? AND subject = ?")->execute([$scope, rateGuardSubject($subject)]); }
    catch (Throwable $e) {}
}

/** A ban of N minutes as the words a person reads: "3 hours" or "12 minutes". */
function rateGuardWait(int $minutes): array
{
    return $minutes >= 60 ? ['unit' => 'hours', 'n' => (int)ceil($minutes / 60)] : ['unit' => 'minutes', 'n' => max(1, $minutes)];
}
