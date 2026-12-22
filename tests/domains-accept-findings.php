<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Accepting a security finding on a domain (GH #551): the points come back and the
 * finding stays visible; only the owner or technical owner may accept by default; a
 * changed finding or a passed review date counts again; withdraw; the fatal three can
 * never be accepted.
 *
 *   php tests/domains-accept-findings.php
 *
 * Runs against the database in config.php - use a TEST install (FREEITSM_TEST_DATABASE).
 * Needs two active analysts who are not administrators. Makes one ZZ domain with a
 * stored check (no DNS is asked) and removes it, its acceptances and its history in the
 * finally block; the one setting it switches is put back.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/i18n.php';
require_once __DIR__ . '/../includes/services/domains.php';
require_once __DIR__ . '/../includes/domains/acceptances.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}
$code = function (callable $fn): string {
    try { $fn(); return 'none'; } catch (ServiceError $e) { return $e->errorCode; }
};

$conn = connectToDatabase();
if (!domainAcceptancesReady($conn)) { echo "Run Database Verification first (domain_finding_acceptances).\n"; exit(1); }
$plain = [];
foreach ($conn->query("SELECT id FROM analysts WHERE is_active = 1 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN) as $aid) {
    if (!analystIsAdmin($conn, (int)$aid)) $plain[] = (int)$aid;
    if (count($plain) === 2) break;
}
if (count($plain) < 2) { echo "Needs two active analysts who are not administrators.\n"; exit(1); }
[$owner, $other] = $plain;
$ctxOwner = new ActorContext($owner, null, 'ui', 'en', 'ZZ owner');
$ctxOther = new ActorContext($other, null, 'ui', 'en', 'ZZ other');

$mx = ['key' => 'zz_mx_on_redirect', 'area' => 'email', 'level' => 'warn', 'weight' => 10, 'params' => ['host' => 'mx1.example.net', 'days' => 3]];
$spf = ['key' => 'spf_missing', 'area' => 'email', 'level' => 'fail', 'weight' => 15, 'params' => []];
$dead = ['key' => 'reg_expired', 'area' => 'registration', 'level' => 'fail', 'weight' => 40, 'params' => ['date' => '2026-01-01', 'days' => 9]];
$store = function (int $id, array $findings) use ($conn) {
    [$score, $grade] = domainGrade($findings);
    $conn->prepare("UPDATE domains SET check_results = ?, security_score = ?, security_grade = ? WHERE id = ?")
         ->execute([json_encode(['findings' => $findings, 'certificates' => [], 'at' => gmdate('Y-m-d H:i:s')]), $score, $grade, $id]);
};
$stored = function (int $id) use ($conn): array {
    $r = $conn->query("SELECT check_results, security_score, security_grade FROM domains WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
    return ['findings' => json_decode($r['check_results'], true)['findings'], 'score' => $r['security_score'], 'grade' => $r['security_grade']];
};
$find = fn(array $fs, string $key) => array_values(array_filter($fs, fn($f) => $f['key'] === $key))[0] ?? null;

$savedSetting = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'domain_accept_findings_by'")->fetchColumn();
$setBy = function (string $v) use ($conn) {
    $conn->exec("DELETE FROM system_settings WHERE setting_key = 'domain_accept_findings_by'");
    $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('domain_accept_findings_by', ?)")->execute([$v]);
    domainSettings($conn, true);
};

$domainId = 0;
echo "\nAccepting findings on a domain (#551)\n" . str_repeat('=', 70) . "\n";
try {
    $setBy('owners');
    $conn->prepare("INSERT INTO domains (domain_name, purpose, owner_analyst_id, created_datetime) VALUES ('zz551-accept.example', 'redirect', ?, UTC_TIMESTAMP())")->execute([$owner]);
    $domainId = (int)$conn->lastInsertId();
    $store($domainId, [$mx, $spf, $dead]);

    echo "\nWhat can be accepted\n";
    [$fs] = domainApplyAcceptances($conn, $domainId, [$mx, $spf, $dead]);
    ok('a warning gets a match', !empty($find($fs, 'zz_mx_on_redirect')['match']));
    ok('the fatal "expired" finding gets none - it can never be accepted', empty($find($fs, 'reg_expired')['match']));
    ok('"days" is not part of the match (time passing does not lapse it)',
        domainFindingMatch($mx) === domainFindingMatch(['params' => ['host' => 'mx1.example.net', 'days' => 40]] + $mx));
    ok('the identifying details are', domainFindingMatch($mx) !== domainFindingMatch(['params' => ['host' => 'mx2.example.net']] + $mx));

    echo "\nWho may accept\n";
    $match = domainFindingMatch($mx);
    $in = ['domain_id' => $domainId, 'key' => 'zz_mx_on_redirect', 'match' => $match, 'reason' => 'ZZ mail still arrives during the move', 'review_date' => ''];
    ok('somebody who is not the owner is refused (the default setting)', $code(fn() => DomainsService::acceptFinding($conn, $ctxOther, $in)) === 'forbidden');
    ok('a reason is required', $code(fn() => DomainsService::acceptFinding($conn, $ctxOwner, ['reason' => '  '] + $in)) === 'missing_field');
    ok('a review date in the past is refused', $code(fn() => DomainsService::acceptFinding($conn, $ctxOwner, ['review_date' => '2020-01-01'] + $in)) === 'invalid_field');
    ok('a finding that is not on the last check is refused', $code(fn() => DomainsService::acceptFinding($conn, $ctxOwner, ['match' => str_repeat('0', 40)] + $in)) === 'not_found');
    ok('the fatal finding cannot be accepted', $code(fn() => DomainsService::acceptFinding($conn, $ctxOwner,
        ['key' => 'reg_expired', 'match' => domainFindingMatch($dead)] + $in)) === 'not_found');
    $before = $stored($domainId);
    ok('POSITIVE CONTROL: the owner accepts it', $code(fn() => DomainsService::acceptFinding($conn, $ctxOwner, $in)) === 'none');

    echo "\nAccepted\n";
    $after = $stored($domainId);
    $f = $find($after['findings'], 'zz_mx_on_redirect');
    ok('its points come back: the score rises by 10', (int)$after['score'] === (int)$before['score'] + 10, $before['score'] . ' -> ' . $after['score']);
    ok('the finding stays, marked accepted with who and why', ($f['acceptance']['state'] ?? '') === 'accepted'
        && $f['acceptance']['by'] === 'ZZ owner' && $f['acceptance']['reason'] === 'ZZ mail still arrives during the move');
    ok('its weight is 0, the original kept', (int)$f['weight'] === 0 && (int)$f['accepted_weight'] === 10);
    ok('the expired finding still makes the grade F', $after['grade'] === 'F');
    ok('the history says so', (int)$conn->query("SELECT COUNT(*) FROM domain_audit WHERE domain_id = {$domainId} AND field_name = 'finding_accepted'")->fetchColumn() === 1);
    [$fs] = domainApplyAcceptances($conn, $domainId, $after['findings']);
    ok('applying twice changes nothing (markers are taken off first)', (int)$find($fs, 'zz_mx_on_redirect')['accepted_weight'] === 10);

    echo "\nSeen across the register (follow-up)\n";
    $inForce = domainAcceptedInForce(['findings' => $after['findings']]);
    ok('the stored check lists the one accepted finding', count($inForce) === 1 && $inForce[0]['key'] === 'zz_mx_on_redirect');
    ok('the register count says 1', (domainAcceptedCounts($conn, [$domainId])[$domainId] ?? 0) === 1);
    require_once __DIR__ . '/../includes/domains/read.php';
    $listed = array_values(array_filter(domainListRows($conn, $owner), fn($r) => (int)$r['id'] === $domainId));
    ok('the register row carries accepted_count = 1', ($listed[0]['accepted_count'] ?? null) === 1);
    $due = $after['findings'];
    foreach ($due as &$x) if (($x['acceptance']['state'] ?? '') === 'accepted') $x['acceptance']['state'] = 'review_due';
    unset($x);
    ok('review due: still listed for the dashboard', count(domainAcceptedInForce(['findings' => $due])) === 1);
    $changed = $after['findings'];
    foreach ($changed as &$x) if (isset($x['acceptance'])) $x['acceptance']['state'] = 'changed';
    unset($x);
    ok('changed: not listed - it is not accepted any more', domainAcceptedInForce(['findings' => $changed]) === []);
    ok('a domain with nothing accepted is left out of the counts', !array_key_exists(-1, domainAcceptedCounts($conn, [-1])));

    echo "\nWhen the finding changes, or the review date passes\n";
    $mx2 = ['params' => ['host' => 'mx9.other.example']] + $mx;
    [$fs] = domainApplyAcceptances($conn, $domainId, [$mx2, $spf]);
    $f = $find($fs, 'zz_mx_on_redirect');
    ok('a changed finding is not accepted - it counts again, marked "changed"', ($f['acceptance']['state'] ?? '') === 'changed' && (int)$f['weight'] === 10);
    $conn->prepare("UPDATE domain_finding_acceptances SET review_date = '2020-06-01' WHERE domain_id = ?")->execute([$domainId]);
    [$fs, $due] = domainApplyAcceptances($conn, $domainId, [$mx, $spf]);
    $f = $find($fs, 'zz_mx_on_redirect');
    ok('a passed review date counts again, marked review_due', ($f['acceptance']['state'] ?? '') === 'review_due' && (int)$f['weight'] === 10);
    ok('and the acceptance is handed back to tell the owner', count($due) === 1);
    $conn->prepare("UPDATE domain_finding_acceptances SET review_notified_datetime = UTC_TIMESTAMP() WHERE domain_id = ?")->execute([$domainId]);
    [, $due] = domainApplyAcceptances($conn, $domainId, [$mx, $spf]);
    ok('the owner is told once only', $due === []);
    $conn->prepare("UPDATE domain_finding_acceptances SET review_date = NULL, review_notified_datetime = NULL WHERE domain_id = ?")->execute([$domainId]);

    echo "\nWithdraw, and the other setting\n";
    $accId = (int)$conn->query("SELECT id FROM domain_finding_acceptances WHERE domain_id = {$domainId}")->fetchColumn();
    ok('somebody else cannot withdraw it', $code(fn() => DomainsService::withdrawAcceptance($conn, $ctxOther, $accId)) === 'forbidden');
    DomainsService::withdrawAcceptance($conn, $ctxOwner, $accId);
    $back = $stored($domainId);
    ok('withdrawn: the score falls back', (int)$back['score'] === (int)$before['score'] && !isset($find($back['findings'], 'zz_mx_on_redirect')['acceptance']));
    $setBy('editors');
    ok('"Anyone who can edit the domain": the other analyst may accept', $code(fn() => DomainsService::acceptFinding($conn, $ctxOther, $in)) === 'none');
} catch (Throwable $e) {
    ok('no unexpected error', false, get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $conn->exec("DELETE FROM system_settings WHERE setting_key = 'domain_accept_findings_by'");
    if ($savedSetting !== false) $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('domain_accept_findings_by', ?)")->execute([$savedSetting]);
    if ($domainId) {
        $conn->prepare("DELETE FROM domain_finding_acceptances WHERE domain_id = ?")->execute([$domainId]);
        $conn->prepare("DELETE FROM domain_audit WHERE domain_id = ?")->execute([$domainId]);
        $conn->prepare("DELETE FROM domains WHERE id = ? AND domain_name LIKE 'zz551-%'")->execute([$domainId]);
    }
    $left = (int)$conn->query("SELECT COUNT(*) FROM domains WHERE domain_name LIKE 'zz551-%'")->fetchColumn();
    echo "\nTidy: " . ($left === 0 ? 'nothing left behind' : "LEFT BEHIND: {$left} domain(s)") . "\n";
}
printf("\n%d passed, %d failed\n", $pass, $fail);
exit($fail ? 1 : 0);
