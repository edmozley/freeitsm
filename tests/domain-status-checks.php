<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Domains (GH #551): statuses that pause the security checks, and a cost that no longer
 * "changes" every time the domain is saved.
 *
 *   FREEITSM_TEST_DATABASE=<db> php tests/domain-status-checks.php
 *
 * Proves:
 *  - saving a domain with its cost untouched writes no history row (it used to: '12.50'
 *    from the column against '12.5' from the form), and a real change still does;
 *  - a status with "Run security checks" off takes its domains out of the scheduler's
 *    check query and the weekly watch query, but not out of the registry lookups;
 *  - the domain page is told which status paused it;
 *  - a status saved without the field keeps its setting (old screens and the REST API).
 * Its ZZ domain and ZZ status are made here and removed at the end.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/domains.php';
require_once __DIR__ . '/../includes/domains/read.php';
require_once __DIR__ . '/../includes/domains/scheduler.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $what\n"; }
    else       { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; }
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$dbName = $conn->query('SELECT DATABASE()')->fetchColumn();
if (getenv('FREEITSM_TEST_DATABASE') !== $dbName) { echo "SKIPPED: set FREEITSM_TEST_DATABASE (this database is $dbName).\n"; exit(0); }
if (!domainStatusChecksReady($conn)) { echo "SKIPPED: run Database Verification first.\n"; exit(0); }

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext(actorId: $admin, companyScope: null, source: 'ui', actorName: 'test');
$domainId = 0; $statusId = 0;
$history = function (string $field) use ($conn, &$domainId): int {
    $s = $conn->prepare("SELECT COUNT(*) FROM domain_audit WHERE domain_id = ? AND field_name = ?");
    $s->execute([$domainId, $field]);
    return (int)$s->fetchColumn();
};

try {
    // ── 5. the cost ──
    $domainId = DomainsService::createDomain($conn, $ctx, ['domain_name' => 'zz-status-checks.example', 'cost' => '12.5'], null);
    $before = $history('cost');
    DomainsService::updateDomain($conn, $ctx, $domainId, ['cost' => '12.50']);
    DomainsService::updateDomain($conn, $ctx, $domainId, ['cost' => 12.5]);
    ok('saving an unchanged cost (12.50 / 12.5) writes no history', $history('cost') === $before, "rows {$history('cost')} vs $before");
    DomainsService::updateDomain($conn, $ctx, $domainId, ['cost' => '13']);
    ok('...a real change still does', $history('cost') === $before + 1);
    $v = $conn->prepare("SELECT new_value FROM domain_audit WHERE domain_id = ? AND field_name = 'cost' ORDER BY id DESC LIMIT 1");
    $v->execute([$domainId]);
    ok('...and history shows it with two decimals', (string)$v->fetchColumn() === '13.00');

    // ── 6A. a status that pauses the checks ──
    $r = DomainsService::saveStatus($conn, ['name' => 'ZZ Letting go', 'alerts_enabled' => 0, 'security_checks' => 0]);
    $statusId = (int)$r['id'];
    ok('a status saves with security checks off', (int)$conn->query("SELECT security_checks FROM domain_statuses WHERE id = $statusId")->fetchColumn() === 0);
    DomainsService::saveStatus($conn, ['id' => $statusId, 'name' => 'ZZ Letting go', 'alerts_enabled' => 0]);
    ok('...and saving it without the field keeps it off', (int)$conn->query("SELECT security_checks FROM domain_statuses WHERE id = $statusId")->fetchColumn() === 0);

    $inChecks = function () use ($conn, &$domainId): bool {
        $q = $conn->prepare("SELECT COUNT(*) FROM domains WHERE id = ?" . domainStatusChecksSql($conn, 'domains'));
        $q->execute([$domainId]);
        return (int)$q->fetchColumn() === 1;
    };
    ok('with no status, the domain is checked', $inChecks());
    $conn->prepare("UPDATE domains SET status_id = ? WHERE id = ?")->execute([$statusId, $domainId]);
    ok('with the pausing status, it is left out of the scheduled checks', !$inChecks());
    $watch = array_column(domainWatchDue($conn, 'zz_marker_' . $domainId, 7, "1 = 1" . domainStatusChecksSql($conn, 'd')), 'id');
    ok('...and out of the weekly watches', !in_array($domainId, array_map('intval', $watch), true));
    $sched = (string)file_get_contents(__DIR__ . '/../includes/domains/scheduler.php');
    $lookupSql = substr($sched, strpos($sched, '// ---- 1. registry lookups'), strpos($sched, '// ---- 2.') - strpos($sched, '// ---- 1. registry lookups'));
    ok('...but registry lookups are not filtered by it', !str_contains($lookupSql, 'checksOn') && !str_contains($lookupSql, 'domainStatusChecksSql'));
    $d = domainDetail($conn, $domainId, $admin);
    ok('the domain page is told which status paused it', ($d['checks_paused_by'] ?? null) === 'ZZ Letting go', json_encode($d['checks_paused_by'] ?? null));
    DomainsService::saveStatus($conn, ['id' => $statusId, 'name' => 'ZZ Letting go', 'alerts_enabled' => 0, 'security_checks' => 1]);
    ok('switching the tick back on brings it back', $inChecks() && domainDetail($conn, $domainId, $admin)['checks_paused_by'] === null);
} catch (Throwable $e) {
    ok('the scenario runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    if ($domainId) {
        $conn->prepare("DELETE FROM domain_audit WHERE domain_id = ?")->execute([$domainId]);
        $conn->prepare("DELETE FROM domains WHERE id = ?")->execute([$domainId]);
    }
    if ($statusId) $conn->prepare("DELETE FROM domain_statuses WHERE id = ?")->execute([$statusId]);
    $left = (int)$conn->query("SELECT COUNT(*) FROM domains WHERE domain_name = 'zz-status-checks.example'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM domain_statuses WHERE name = 'ZZ Letting go'")->fetchColumn();
    ok('nothing left behind', $left === 0);
}

echo str_repeat('-', 72) . "\n  $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
