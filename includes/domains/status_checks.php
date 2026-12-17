<?php
/**
 * "Run security checks" on a domain status (GH #551).
 *
 * A domain being let go - Letting lapse, Cancelled - keeps getting the daily health
 * checks and the weekly outside-world watches, and its grade drops as its DNS moves to
 * registrar parking: technically right, but nothing anyone should act on. A status can
 * now switch those off. Registry lookups are NOT affected - the registration is still
 * followed until the domain is released.
 *
 * The tick is on for every status (the column default), so nothing changes until
 * somebody clears it. Check now on the domain page still runs - asking is deliberate.
 */

/** Has Database Verification added domain_statuses.security_checks yet? */
function domainStatusChecksReady(PDO $conn): bool
{
    static $ok = null;
    if ($ok !== null) return $ok;
    try { $conn->query("SELECT security_checks FROM domain_statuses LIMIT 0"); return $ok = true; }
    catch (Throwable $e) { return $ok = false; }
}

/**
 * SQL to add to a WHERE on domains: leaves out domains whose status has security checks
 * switched off. Empty before Database Verification (everything is checked, as before).
 *
 * @param string $alias  the domains table's alias (or name) in the query
 */
function domainStatusChecksSql(PDO $conn, string $alias = 'd'): string
{
    if (!domainStatusChecksReady($conn)) return '';
    return " AND NOT EXISTS (SELECT 1 FROM domain_statuses dsc WHERE dsc.id = $alias.status_id AND dsc.security_checks = 0)";
}

/**
 * The status name when this domain's checks are paused by its status, otherwise null.
 *
 * @param int $domainId  the domain to ask about
 */
function domainChecksPausedBy(PDO $conn, int $domainId): ?string
{
    if (!domainStatusChecksReady($conn)) return null;
    $st = $conn->prepare("SELECT s.name FROM domains d JOIN domain_statuses s ON s.id = d.status_id
                           WHERE d.id = ? AND s.security_checks = 0");
    $st->execute([$domainId]);
    $n = $st->fetchColumn();
    return $n === false ? null : (string)$n;
}
