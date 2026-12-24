<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Major incidents' AI tools (MCP and Talk - includes/mcp/tools.php): search_major_incidents and
 * get_major_incident. A major incident is exactly as visible as its ticket - the API key's
 * companies and the analyst's departments (mcpTicketScopeSql) - and follows the ticket AI rules:
 * under the block policy a confidential ticket's subject, the major incident's summary, meeting
 * link and timeline are not sent, and its words cannot be searched for (a match would tell).
 *
 * Makes a second ZZ company FIRST - before anything has counted the companies (tenantCount()
 * caches). The major incidents are written straight into the tables (no workflow engine), so
 * everything is one transaction on this connection and rolled back.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> php tests/major-incidents-ai-tools.php
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $expected !== $conn->query('SELECT DATABASE()')->fetchColumn()) {
    echo "SKIPPED: set FREEITSM_TEST_DATABASE to the throwaway database config.php uses.\n";
    exit(0);
}

$pass = 0; $fail = 0;
function ok(string $what, bool $good, string $detail = ''): void {
    global $pass, $fail;
    if ($good) { $pass++; echo "  PASS  $what\n"; }
    else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "\n        " . str_replace("\n", "\n        ", $detail) : '') . "\n"; }
}

$tag = 'ZZMA' . bin2hex(random_bytes(2));
$conn->beginTransaction();
try {
    // The second company, before tenantCount() is first asked.
    $conn->prepare("INSERT INTO tenants (name) VALUES (?)")->execute(["$tag company"]);
    $other = (int)$conn->lastInsertId();

    require_once __DIR__ . '/../includes/services/major_incidents.php';
    require_once __DIR__ . '/../includes/mcp/tools.php';
    require_once __DIR__ . '/../includes/ticket_sensitivity.php';
    if (!MajorIncidentsService::ready($conn)) { echo "SKIPPED: run Database Verification first.\n"; $conn->rollBack(); exit(0); }
    $home = getDefaultTenantId($conn);
    ok('the install is multi-company for this run', isMultiTenant($conn));

    $admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $key = fn(?array $scope) => ['analyst_id' => $admin, 'company_scope' => $scope, 'permissions' => ['mcp' => ['read']], 'analyst_name' => 'ZZ'];
    $conn->exec("DELETE FROM system_settings WHERE setting_key = 'ticket_ai_confidential'");   // the default: block

    $mk = function (int $tenant, string $subject, string $summary, bool $confidential = false) use ($conn, $tag, $admin): array {
        static $n = 0; $n++;
        $num = substr("$tag-$n", 0, 20);
        $conn->prepare("INSERT INTO tickets (ticket_number, subject, tenant_id, created_datetime) VALUES (?, ?, ?, UTC_TIMESTAMP())")
             ->execute([$num, $subject, $tenant]);
        $t = (int)$conn->lastInsertId();
        if ($confidential) $conn->exec("UPDATE tickets SET sensitivity = 'confidential' WHERE id = $t");
        $conn->prepare("INSERT INTO major_incidents (ticket_id, status, summary, bridge_url, declared_by, declared_datetime) VALUES (?, 'active', ?, 'https://meet.example.com/zz', ?, UTC_TIMESTAMP())")
             ->execute([$t, $summary, $admin]);
        $m = (int)$conn->lastInsertId();
        $conn->prepare("INSERT INTO major_incident_events (major_incident_id, event, analyst_id, detail, created_datetime) VALUES (?, 'update', ?, ?, UTC_TIMESTAMP())")
             ->execute([$m, $admin, "$summary - supplier engaged"]);
        return [$m, $num, MajorIncidentsService::reference($m)];
    };
    [$homeId, $homeNum, $homeRef] = $mk($home, "$tag email down", "$tag Email down everywhere");
    [$otherId, , $otherRef] = $mk($other, "$tag other outage", "$tag Other company outage");
    [$confId, $confNum, $confRef] = $mk($home, "$tag payroll leak", "$tag Payroll file exposed", true);
    $found = fn(string $txt, string $ref) => strpos($txt, $ref) !== false;

    echo "\nThe tools are there\n";
    $defs = mcpTools();
    ok('search_major_incidents and get_major_incident are defined for the module', ($defs['search_major_incidents']['module'] ?? '') === 'major-incidents'
        && ($defs['get_major_incident']['module'] ?? '') === 'major-incidents' && !empty($defs['get_major_incident']['company_safe']));

    echo "\nCompanies: the key narrows\n";
    $all = mcpToolSearchMajorIncidents($conn, ['q' => $tag], $admin, $key(null));
    ok('a key for every company finds both companies\' major incidents', $found($all, $homeRef) && $found($all, $otherRef), $all);
    $mine = mcpToolSearchMajorIncidents($conn, ['q' => $tag], $admin, $key([$home]));
    ok('a key for one company finds only that company\'s', $found($mine, $homeRef) && !$found($mine, $otherRef), $mine);
    $g = mcpToolGetMajorIncident($conn, ['major_incident' => $otherRef], $admin, $key([$home]));
    ok('...and cannot open the other company\'s by its reference', str_starts_with($g, 'No major incident'), $g);

    echo "\nReading one\n";
    $g = mcpToolGetMajorIncident($conn, ['major_incident' => $homeRef], $admin, $key(null));
    ok('by reference: the summary, the ticket, the meeting link and the timeline', $found($g, "$tag Email down everywhere") && $found($g, $homeNum)
        && $found($g, 'meet.example.com') && $found($g, 'supplier engaged'), $g);
    ok('the roles are listed, an empty required one called out', $found($g, 'Roles:') && $found($g, 'NOBODY YET'), $g);
    ok('the timeline is fenced as outsider text', $found($g, 'supplier engaged') && str_contains($g, AI_UNTRUSTED_OPEN), $g);
    $g2 = mcpToolGetMajorIncident($conn, ['major_incident' => $homeNum], $admin, $key(null));
    ok('by its ticket number too', $found($g2, $homeRef), $g2);
    ok('by the bare number', $found(mcpToolGetMajorIncident($conn, ['major_incident' => (string)$homeId], $admin, $key(null)), $homeRef));

    echo "\nA confidential ticket (block policy)\n";
    $s = mcpToolSearchMajorIncidents($conn, ['q' => $tag], $admin, $key(null));
    ok('it is listed, with its subject and summary masked', $found($s, $confRef) && !$found($s, 'Payroll') && !$found($s, 'payroll'), $s);
    $s2 = mcpToolSearchMajorIncidents($conn, ['q' => 'Payroll'], $admin, $key(null));
    ok('its hidden words cannot be searched for', !$found($s2, $confRef), $s2);
    $g = mcpToolGetMajorIncident($conn, ['major_incident' => $confRef], $admin, $key(null));
    ok('opening it says why, and sends no summary, link or timeline', $found($g, 'confidential') && !$found($g, 'Payroll')
        && !$found($g, 'meet.example.com') && !$found($g, 'supplier engaged'), $g);
    $conn->exec("INSERT INTO system_settings (setting_key, setting_value) VALUES ('ticket_ai_confidential', 'allow')");
    $g = mcpToolGetMajorIncident($conn, ['major_incident' => $confRef], $admin, $key(null));
    ok('with the policy set to allow, it is read like any other', $found($g, 'Payroll file exposed') && $found($g, 'supplier engaged'), $g);
    $conn->exec("DELETE FROM system_settings WHERE setting_key = 'ticket_ai_confidential'");

    echo "\nStatus\n";
    $conn->exec("UPDATE major_incidents SET status = 'resolved', resolved_datetime = UTC_TIMESTAMP() WHERE id = $homeId");
    ok('the default is live ones only', !$found(mcpToolSearchMajorIncidents($conn, ['q' => $tag], $admin, $key(null)), $homeRef));
    ok('status=ended finds the resolved one', $found(mcpToolSearchMajorIncidents($conn, ['q' => $tag, 'status' => 'ended'], $admin, $key(null)), $homeRef));
} finally {
    if ($conn->inTransaction()) $conn->rollBack();
}
$left = (int)$conn->query("SELECT COUNT(*) FROM tickets WHERE subject LIKE " . $conn->quote("$tag%"))->fetchColumn();
ok('nothing left behind', $left === 0, "$left");
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
