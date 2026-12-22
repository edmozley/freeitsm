<?php
/**
 * Accepted findings on a domain (GH #551, point 3).
 *
 * IN PLAIN TERMS
 * --------------
 * Some warnings describe a setup that is on purpose: a domain classed as Redirect that
 * still receives mail during a business change loses points for its MX record. The
 * domain's owner can ACCEPT that finding with a reason (and, optionally, a date to look
 * at it again). The points come back; the finding stays on the Security tab, greyed,
 * with who accepted it, when and why - the evidence is kept, only the score changes.
 *
 * THE RULES
 * ---------
 *  - An acceptance belongs to one finding AS IT WAS: its key plus the details that
 *    identify it (the selector, the host, the record...). If the finding changes in
 *    a way that matters, the acceptance no longer fits it - the finding counts again
 *    and the screen says it was accepted before and has changed (the requester's
 *    point: a changed condition is reassessed, never inherited). Details that only
 *    count time passing ("days") are left out, or every acceptance would lapse daily.
 *  - A review date that has passed makes the finding count again, and the domain's
 *    owner is told once (bell: domain.finding_review_due).
 *  - Who may accept: Domains -> Settings -> General -> "Who may accept a finding" -
 *    the domain's owner or technical contact - when that is an analyst - (and administrators) by default, as the
 *    requester asked; or anyone who can edit the domain.
 *  - The three fatal findings (expired, in redemption, no such domain) cannot be
 *    accepted: they make the grade F whatever their points.
 *
 * WHERE IT RUNS
 * -------------
 * DomainsService::runChecks() applies the acceptances to a fresh check before it is
 * stored; domainReapplyAcceptances() applies them to the STORED check after somebody
 * accepts or withdraws one, so the grade moves at once without asking DNS again.
 * Internal domains (GH #203) have no grade and are not offered this.
 */

require_once __DIR__ . '/checks.php';   // domainGrade()

/** Findings whose grade is F whatever their points - never accepted. */
const DOMAIN_UNACCEPTABLE_FINDINGS = ['reg_expired', 'reg_grace', 'reg_redemption', 'dns_nxdomain'];
/** Finding details that only count time passing - left out of the match. */
const DOMAIN_ACCEPT_VOLATILE_PARAMS = ['days'];

/** True once Database Verification has created the table. */
function domainAcceptancesReady(PDO $conn): bool
{
    static $ready = null;
    if ($ready === null) {
        try { $conn->query("SELECT 1 FROM domain_finding_acceptances LIMIT 0"); $ready = true; }
        catch (Throwable $e) { $ready = false; }
    }
    return $ready;
}

/**
 * The fingerprint of a finding: its key plus the details that identify it, so an
 * acceptance only ever fits the finding it was given for.
 *
 * @param array $f  a finding from domainRunChecks()
 */
function domainFindingMatch(array $f): string
{
    $p = is_array($f['params'] ?? null) ? $f['params'] : [];
    foreach (DOMAIN_ACCEPT_VOLATILE_PARAMS as $k) unset($p[$k]);
    ksort($p);
    return sha1((string)($f['key'] ?? '') . '|' . json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

/** May this finding be accepted at all? Warnings and failures only, never the fatal three. */
function domainFindingAcceptable(array $f): bool
{
    return in_array($f['level'] ?? '', ['warn', 'fail'], true)
        && !in_array($f['key'] ?? '', DOMAIN_UNACCEPTABLE_FINDINGS, true);
}

/** The domain's acceptances, newest first. */
function domainAcceptances(PDO $conn, int $domainId): array
{
    if (!domainAcceptancesReady($conn)) return [];
    $st = $conn->prepare("SELECT * FROM domain_finding_acceptances WHERE domain_id = ? ORDER BY id DESC");
    $st->execute([$domainId]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/**
 * Puts the acceptances on a list of findings. Each acceptable finding gets its 'match';
 * an accepted one gets 'acceptance' (state accepted, its points kept in accepted_weight
 * and its weight set to 0); one whose review date has passed gets state review_due and
 * keeps its points; a finding whose key was accepted before but does not match any more
 * gets state changed. Markers from an earlier run are taken off first, so this can be
 * run again on a stored list.
 *
 * @param array $findings  findings from domainRunChecks() or a stored check
 * @return array{0:array,1:array}  the findings, and the acceptances now due for review
 */
function domainApplyAcceptances(PDO $conn, int $domainId, array $findings): array
{
    foreach ($findings as &$f) {
        if (array_key_exists('accepted_weight', $f)) { $f['weight'] = (int)$f['accepted_weight']; unset($f['accepted_weight']); }
        unset($f['acceptance'], $f['match']);
    }
    unset($f);
    $accs = domainAcceptances($conn, $domainId);
    $today = gmdate('Y-m-d');
    $due = [];
    $used = [];
    foreach ($findings as &$f) {
        if (!domainFindingAcceptable($f)) continue;
        $f['match'] = domainFindingMatch($f);
        foreach ($accs as $a) {
            if ($a['finding_key'] !== $f['key'] || $a['match_hash'] !== $f['match']) continue;
            $used[(int)$a['id']] = true;
            $info = ['id' => (int)$a['id'], 'reason' => (string)$a['reason'], 'by' => (string)($a['accepted_by_name'] ?? ''),
                     'at' => (string)$a['accepted_datetime'], 'review_date' => $a['review_date']];
            if ($a['review_date'] !== null && $a['review_date'] < $today) {
                $f['acceptance'] = ['state' => 'review_due'] + $info;
                if (empty($a['review_notified_datetime'])) $due[] = $a;
            } else {
                $f['acceptance'] = ['state' => 'accepted'] + $info;
                $f['accepted_weight'] = (int)$f['weight'];
                $f['weight'] = 0;
            }
            break;
        }
    }
    unset($f);
    // Accepted before, but the finding is not what was accepted any more.
    foreach ($findings as &$f) {
        if (isset($f['acceptance']) || !isset($f['match'])) continue;
        foreach ($accs as $a) {
            if ($a['finding_key'] !== $f['key'] || isset($used[(int)$a['id']])) continue;
            $f['acceptance'] = ['state' => 'changed', 'id' => (int)$a['id'], 'reason' => (string)$a['reason'],
                                'by' => (string)($a['accepted_by_name'] ?? ''), 'at' => (string)$a['accepted_datetime'], 'review_date' => $a['review_date']];
            break;
        }
    }
    unset($f);
    return [$findings, $due];
}

/**
 * The findings on a stored check that are accepted on purpose (follow-up to GH #551):
 * state 'accepted', plus 'review_due' (still accepted, but its review date has passed).
 * Read from the stored check, NOT from domain_finding_acceptances - a row there may no
 * longer fit its finding (state 'changed') or the finding may have gone, and neither is
 * "accepted" any more. Pure: no database.
 *
 * TRAP: keep reading the stored markers. Counting acceptance rows instead would show a
 * finding as accepted after it changed - the one thing the requester asked never to happen.
 *
 * @param array|null $checkResults  domains.check_results, decoded
 * @return array  the findings, each with its 'acceptance'
 */
function domainAcceptedInForce(?array $checkResults): array
{
    $out = [];
    foreach (($checkResults['findings'] ?? []) as $f) {
        $state = $f['acceptance']['state'] ?? null;
        if ($state === 'accepted' || $state === 'review_due') $out[] = $f;
    }
    return $out;
}

/**
 * How many findings are accepted on each domain, for the register (follow-up to GH #551).
 * Counts state 'accepted' only - the ones whose points are back in the grade, which is
 * what the marker beside the grade explains. One whose review date has passed counts
 * against the grade again, so it is not counted here (the dashboard card lists it).
 * One query over the listed ids; a domain with none is left out of the answer.
 *
 * @param int[] $ids
 * @return array<int,int>  domain id => count
 */
function domainAcceptedCounts(PDO $conn, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) return [];
    $counts = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        $st = $conn->prepare("SELECT id, check_results FROM domains WHERE check_results LIKE '%\"acceptance\"%' AND id IN ("
                             . implode(',', array_fill(0, count($chunk), '?')) . ')');
        $st->execute($chunk);
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $n = count(array_filter(domainAcceptedInForce(json_decode((string)$row['check_results'], true)),
                                    fn($f) => $f['acceptance']['state'] === 'accepted'));
            if ($n) $counts[(int)$row['id']] = $n;
        }
    }
    return $counts;
}

/**
 * Re-applies the acceptances to the domain's STORED check and re-grades it - after
 * somebody accepts or withdraws one, so the grade moves without asking DNS again.
 * A check whose DNS failed has no grade and keeps none.
 */
function domainReapplyAcceptances(PDO $conn, int $domainId): void
{
    $st = $conn->prepare("SELECT check_results, security_score FROM domains WHERE id = ?");
    $st->execute([$domainId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row || empty($row['check_results'])) return;
    $cr = json_decode((string)$row['check_results'], true);
    if (!is_array($cr) || empty($cr['findings'])) return;
    [$cr['findings']] = domainApplyAcceptances($conn, $domainId, $cr['findings']);
    $score = $row['security_score']; $grade = null;
    if ($score !== null) [$score, $grade] = domainGrade($cr['findings']);
    $conn->prepare("UPDATE domains SET check_results = ?, security_score = ?, security_grade = COALESCE(?, security_grade) WHERE id = ?")
         ->execute([json_encode($cr), $score, $grade, $domainId]);
}

/**
 * May this person accept findings on this domain? Domains -> Settings -> General ->
 * "Who may accept a finding": 'owners' (default - the domain's owner or technical contact analyst,
 * and administrators, so a domain nobody owns is not stuck) or 'editors' (anyone who can
 * edit the domain - the caller has already checked that).
 *
 * @param array $row  the domains row (owner_analyst_id, tech_analyst_id)
 */
function domainMayAcceptFindings(PDO $conn, int $actorId, array $row, array $settings): bool
{
    if ($actorId <= 0) return false;
    if (($settings['domain_accept_findings_by'] ?? 'owners') === 'editors') return true;
    if ((int)($row['owner_analyst_id'] ?? 0) === $actorId || (int)($row['tech_analyst_id'] ?? 0) === $actorId) return true;
    try { return analystIsAdmin($conn, $actorId); } catch (Throwable $e) { return false; }
}
