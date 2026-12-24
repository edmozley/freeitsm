<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * MCP expansion Wave 2 - Contracts (wiki MCP-Expansion-Design): renewals_due over
 * ContractsService::renewalsFor(), and supplier_contact's contracts narrowed to the KEY's
 * companies (before: only its analyst's - a key limited to company A still listed B's).
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/mcp-contract-tools.php
 *
 * Two ZZ companies made FIRST (isMultiTenant() is cached for the run), ZZ analysts, a ZZ
 * supplier and ZZ contracts; all removed after.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/mcp/tools.php';
require_once 'includes/services/contracts.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $detail === '' ? '' : '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 500)) . "\n";
    $cond ? $pass++ : $fail++;
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: set FREEITSM_TEST_DATABASE)\n"; exit(0); }

$tag = 'ZZMK' . strtoupper(bin2hex(random_bytes(2)));
$made = ['tenants' => [], 'analysts' => [], 'contracts' => [], 'suppliers' => []];
try {
    foreach (['A', 'B'] as $x) {
        $conn->prepare("INSERT INTO tenants (name, slug) VALUES (?, ?)")->execute(["$tag Company $x", strtolower("$tag-$x")]);
        $made['tenants'][$x] = (int)$conn->lastInsertId();
    }
    [$A, $B] = [$made['tenants']['A'], $made['tenants']['B']];
    ok('the install is multi-company for the run', isMultiTenant($conn));
    $mk = function (string $who, int $all) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants, created_datetime)
                        VALUES (?, '!', ?, ?, 1, 0, 1, ?, UTC_TIMESTAMP())")->execute(["$tag$who", "ZZ $who", strtolower("$tag$who@example.invalid"), $all]);
        return $made['analysts'][$who] = (int)$conn->lastInsertId();
    };
    $full = $mk('full', 1);
    $onlyA = $mk('onlya', 0);
    $conn->prepare("INSERT INTO analyst_tenant_access (analyst_id, tenant_id, created_datetime) VALUES (?, ?, UTC_TIMESTAMP())")->execute([$onlyA, $A]);

    $conn->prepare("INSERT INTO suppliers (legal_name, trading_name) VALUES (?, ?)")->execute(["$tag Supplies Ltd", "$tag Supplies"]);
    $sup = $made['suppliers'][] = (int)$conn->lastInsertId();
    // Company B's contract has its own supplier: supplier_contact shows a supplier's three latest only.
    $conn->prepare("INSERT INTO suppliers (legal_name, trading_name) VALUES (?, ?)")->execute(["$tag Supplies B Ltd", "$tag Supplies B"]);
    $supB = $made['suppliers'][] = (int)$conn->lastInsertId();
    $d = fn(string $rel) => date('Y-m-d', strtotime($rel));
    $ctr = function (string $title, int $tenant, ?string $end, ?string $notice, int $active = 1, ?int $supplier = null,
        string $value = '1200.50', string $currency = 'GBP') use ($conn, $tag, $sup, $full, &$made): int {
        $conn->prepare("INSERT INTO contracts (tenant_id, contract_number, title, supplier_id, contract_owner_id, contract_end, notice_date, contract_value, currency, is_active)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
             ->execute([$tenant, substr($tag, 2) . '-' . count($made['contracts']), "$tag $title", $supplier ?? $sup, $full, $end, $notice, $value, $currency, $active]);
        return $made['contracts'][$title] = (int)$conn->lastInsertId();
    };
    $ctr('Notice soon A', $A, $d('+90 days'), $d('+10 days'));
    $ctr('Ends soon A', $A, $d('+20 days'), $d('-10 days'));
    $ctr('KWD precision A', $A, $d('+15 days'), null, 1, null, '1234.567', 'KWD');
    $ctr('Ends soon B', $B, $d('+5 days'), null, 1, $supB);
    $ctr('Far away A', $A, $d('+200 days'), $d('+170 days'));
    $ctr('Inactive A', $A, $d('+5 days'), null, 0);
    $ctr('Ended A', $A, $d('-5 days'), null);

    $key = fn(int $a, ?array $scope) => ['analyst_id' => $a, 'company_scope' => $scope, 'permissions' => ['mcp' => ['read']]];

    echo "\nrenewals_due\n";
    $r = mcpToolRenewalsDue($conn, ['days' => 30], $full, $key($full, null));
    ok('notice date in the window: NOTICE BY', (bool)preg_match('/' . preg_quote("$tag Notice soon A", '/') . '.*NOTICE BY/', $r), $r);
    ok('end date in the window, notice already passed: says so', (bool)preg_match('/' . preg_quote("$tag Ends soon A", '/') . '.*notice date passed.*ends/', $r), $r);
    ok('supplier, value and owner', str_contains($r, "with $tag Supplies [") && str_contains($r, 'GBP 1,200.50') && str_contains($r, 'owner ZZ full'), $r);
    ok('a three-decimal currency keeps its precision', str_contains($r, 'KWD 1,234.567'), $r);
    ok('soonest first (B ends in 5 days, before A notice in 10)', strpos($r, "$tag Ends soon B") < strpos($r, "$tag Notice soon A"), $r);
    ok('not the far one, the inactive one or the ended one', !str_contains($r, "$tag Far away A") && !str_contains($r, "$tag Inactive A") && !str_contains($r, "$tag Ended A"), $r);
    ok('days 180 includes the far one (notice in 170)', str_contains(mcpToolRenewalsDue($conn, ['days' => 180], $full, $key($full, null)), "$tag Far away A"));
    ok('an A-only analyst: no company B contract', !str_contains(mcpToolRenewalsDue($conn, ['days' => 30], $onlyA, $key($onlyA, null)), "$tag Ends soon B"));
    ok('a key narrowed to A: no company B contract', !str_contains(mcpToolRenewalsDue($conn, ['days' => 30], $full, $key($full, [$A])), "$tag Ends soon B"));
    ok('POSITIVE CONTROL: ...but company A ones', str_contains(mcpToolRenewalsDue($conn, ['days' => 30], $full, $key($full, [$A])), "$tag Notice soon A"));

    echo "\nsupplier_contact - the key's companies narrow its contracts\n";
    $t = mcpTools();
    $run = fn(array $k) => $t['supplier_contact']['handler']($conn, ['query' => "$tag Supplies"], $full, $k);
    ok('an all-companies key lists the company B contract', str_contains($run($key($full, null)), "$tag Ends soon B"));
    $r = $run($key($full, [$A]));
    ok('a key narrowed to A does NOT (the fix)', !str_contains($r, "$tag Ends soon B") && str_contains($r, "$tag Supplies"), $r);
    ok('Warbot (no reader) still uses the analyst\'s companies', str_contains(warbotToolSupplierContact($conn, ['query' => "$tag Supplies"], $full), "$tag Ends soon B")
        && !str_contains(warbotToolSupplierContact($conn, ['query' => "$tag Supplies"], $onlyA), "$tag Ends soon B"));

    echo "\nWho is offered it\n";
    ok('renewals_due: Contracts module, company safe, not sensitive', ($t['renewals_due']['module'] ?? '') === 'contracts' && !empty($t['renewals_due']['company_safe']) && empty($t['renewals_due']['sensitive']));
    ok('offered to a company-limited key', mcpToolAllowed($conn, $key($full, [$A]), $t['renewals_due']));
    ok('Talk has it', mcpToolAllowed($conn, mcpPersonContext($conn, $full), $t['renewals_due']));
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($made['contracts'] as $id) {
        try { $conn->prepare("DELETE FROM search_documents WHERE source_type = 'contract' AND source_id = ?")->execute([$id]); } catch (Throwable $e) {}
        $conn->prepare('DELETE FROM contracts WHERE id = ?')->execute([$id]);
    }
    foreach ($made['suppliers'] as $id) $conn->prepare('DELETE FROM suppliers WHERE id = ?')->execute([$id]);
    foreach ($made['analysts'] as $id) { $conn->prepare('DELETE FROM analyst_tenant_access WHERE analyst_id = ?')->execute([$id]); $conn->prepare('DELETE FROM analysts WHERE id = ?')->execute([$id]); }
    foreach ($made['tenants'] as $id) { try { $conn->prepare('DELETE FROM tenants WHERE id = ?')->execute([$id]); } catch (Throwable $e) { echo "  (company $id left: " . $e->getMessage() . ")\n"; } }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
