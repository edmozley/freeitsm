<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * MCP expansion Wave 3 - Domains (wiki MCP-Expansion-Design): expiring_soon over
 * DomainsService::expiringFor() - registrations, checked certificates and certificates
 * recorded by hand, in the reader's companies, with Watchtower's "live" rule.
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/mcp-domain-tools.php
 *
 * Two ZZ companies made FIRST (isMultiTenant() is cached for the run), ZZ analysts, a ZZ status
 * with alerts off, ZZ domains and a ZZ manual certificate; all removed after.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/mcp/tools.php';
require_once 'includes/services/domains.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $detail === '' ? '' : '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 1200)) . "\n";
    $cond ? $pass++ : $fail++;
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: set FREEITSM_TEST_DATABASE)\n"; exit(0); }

$tag = 'zzmn' . bin2hex(random_bytes(2));
$made = ['tenants' => [], 'analysts' => [], 'domains' => [], 'statuses' => []];
try {
    foreach (['A', 'B'] as $x) {
        $conn->prepare("INSERT INTO tenants (name, slug) VALUES (?, ?)")->execute(["$tag Company $x", strtolower("$tag-$x")]);
        $made['tenants'][$x] = (int)$conn->lastInsertId();
    }
    [$A, $B] = [$made['tenants']['A'], $made['tenants']['B']];
    ok('the install is multi-company for the run', isMultiTenant($conn));
    $mk = function (string $who, int $all) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants, created_datetime)
                        VALUES (?, '!', ?, ?, 1, 0, 1, ?, UTC_TIMESTAMP())")->execute(["$tag$who", "ZZ $who", "$tag$who@example.invalid", $all]);
        return $made['analysts'][$who] = (int)$conn->lastInsertId();
    };
    $full = $mk('full', 1);
    $onlyA = $mk('onlya', 0);
    $conn->prepare("INSERT INTO analyst_tenant_access (analyst_id, tenant_id, created_datetime) VALUES (?, ?, UTC_TIMESTAMP())")->execute([$onlyA, $A]);
    $conn->prepare("INSERT INTO domain_statuses (name, alerts_enabled) VALUES (?, 0)")->execute(["$tag Parked"]);
    $quiet = $made['statuses'][] = (int)$conn->lastInsertId();

    $d = fn(string $rel) => date('Y-m-d', strtotime($rel));
    $dom = function (string $name, int $tenant, array $x = []) use ($conn, $full, &$made): int {
        $conn->prepare("INSERT INTO domains (tenant_id, domain_name, expiry_date, renewal_mode, registrar_name, owner_analyst_id, ssl_expiry_date, ssl_issuer, status_id, scope, parent_domain_id)
                        VALUES (?, ?, ?, ?, 'ZZ Registrar', ?, ?, ?, ?, ?, ?)")
             ->execute([$tenant, $name, $x['expiry'] ?? null, $x['mode'] ?? 'manual', $full, $x['ssl'] ?? null, isset($x['ssl']) ? 'ZZ CA' : null,
                        $x['status'] ?? null, $x['scope'] ?? 'public', $x['parent'] ?? null]);
        return $made['domains'][$name] = (int)$conn->lastInsertId();
    };
    $main = $dom("$tag-main.example", $A, ['expiry' => $d('+10 days'), 'mode' => 'auto', 'ssl' => $d('+5 days')]);
    $dom("$tag-lapsed.example", $A, ['expiry' => $d('-3 days')]);
    $dom("$tag-far.example", $A, ['expiry' => $d('+200 days')]);
    $dom("$tag-dropping.example", $A, ['expiry' => $d('+4 days'), 'mode' => 'do_not_renew']);
    $dom("$tag-parked.example", $A, ['expiry' => $d('+4 days'), 'status' => $quiet]);
    $dom("$tag-intranet.local", $A, ['expiry' => $d('+4 days'), 'scope' => 'internal', 'ssl' => $d('+6 days')]);
    $dom("shop.$tag-main.example", $A, ['expiry' => $d('+4 days'), 'parent' => $main]);
    $dom("$tag-bco.example", $B, ['expiry' => $d('+2 days')]);
    $conn->prepare("INSERT INTO domain_manual_certificates (domain_id, purpose, expiry_date) VALUES (?, ?, ?)")->execute([$main, "$tag VPN appliance", $d('+12 days')]);

    $key = fn(int $a, ?array $scope) => ['analyst_id' => $a, 'company_scope' => $scope, 'permissions' => ['mcp' => ['read']]];

    echo "\nexpiring_soon\n";
    $r = mcpToolExpiringSoon($conn, [], $full, $key($full, null));
    ok('the registration in 10 days, auto-renew warned, registrar and owner', (bool)preg_match('/' . preg_quote("$tag-main.example", '/') . ' registration ends .*\(in 10 days\); auto-renews - check the payment card; registrar ZZ Registrar; owner ZZ full/', $r), $r);
    ok('its checked certificate, with the issuer', str_contains($r, "$tag-main.example certificate ends") && str_contains($r, 'issuer ZZ CA'), $r);
    ok('the certificate recorded by hand, with what it is for', str_contains($r, "$tag-main.example certificate (recorded by hand) ends") && str_contains($r, "for $tag VPN appliance"), $r);
    ok('a lapsed registration: ENDED, 3 days ago', str_contains($r, "$tag-lapsed.example registration ENDED") && str_contains($r, '(3 days ago)'), $r);
    ok('soonest first: B (2 days) before main (10)', strpos($r, "$tag-bco.example") < strpos($r, "$tag-main.example registration"), $r);
    ok('not the far one, Do not renew, or a status with alerts off', !str_contains($r, "$tag-far") && !str_contains($r, "$tag-dropping") && !str_contains($r, "$tag-parked"), $r);
    ok('an internal domain: its certificate, not its registration', str_contains($r, "$tag-intranet.local certificate") && !str_contains($r, "$tag-intranet.local registration"), $r);
    ok('a sub-domain: no registration of its own', !str_contains($r, "shop.$tag-main.example registration"), $r);
    ok('days 250 includes the far one', str_contains(mcpToolExpiringSoon($conn, ['days' => 250], $full, $key($full, null)), "$tag-far.example"));
    ok('an A-only analyst: not company B', !str_contains(mcpToolExpiringSoon($conn, [], $onlyA, $key($onlyA, [$A])), "$tag-bco"));
    ok('a key narrowed to A: not company B', !str_contains(mcpToolExpiringSoon($conn, [], $full, $key($full, [$A])), "$tag-bco"));
    ok('POSITIVE CONTROL: ...but company A', str_contains(mcpToolExpiringSoon($conn, [], $full, $key($full, [$A])), "$tag-main.example"));
    ok('a scope naming B for an A-only analyst does not widen', !str_contains(mcpToolExpiringSoon($conn, [], $onlyA, $key($onlyA, [$B])), "$tag-bco"));

    echo "\nWho is offered it\n";
    $t = mcpTools();
    ok('expiring_soon: Domains, company safe, not sensitive, offered to a company-limited key and to Talk',
        ($t['expiring_soon']['module'] ?? '') === 'domains' && !empty($t['expiring_soon']['company_safe']) && empty($t['expiring_soon']['sensitive'])
        && mcpToolAllowed($conn, $key($full, [$A]), $t['expiring_soon']) && mcpToolAllowed($conn, mcpPersonContext($conn, $full), $t['expiring_soon']));
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach (array_reverse($made['domains']) as $id) {
        $conn->prepare('DELETE FROM domain_manual_certificates WHERE domain_id = ?')->execute([$id]);
        foreach (['domain_audit', 'domain_alerts_sent'] as $tbl) { try { $conn->prepare("DELETE FROM $tbl WHERE domain_id = ?")->execute([$id]); } catch (Throwable $e) {} }
        try { $conn->prepare("DELETE FROM search_documents WHERE source_type = 'domain' AND source_id = ?")->execute([$id]); } catch (Throwable $e) {}
        $conn->prepare('DELETE FROM domains WHERE id = ?')->execute([$id]);
    }
    foreach ($made['statuses'] as $id) $conn->prepare('DELETE FROM domain_statuses WHERE id = ?')->execute([$id]);
    foreach ($made['analysts'] as $id) { $conn->prepare('DELETE FROM analyst_tenant_access WHERE analyst_id = ?')->execute([$id]); $conn->prepare('DELETE FROM analysts WHERE id = ?')->execute([$id]); }
    foreach ($made['tenants'] as $id) { try { $conn->prepare('DELETE FROM tenants WHERE id = ?')->execute([$id]); } catch (Throwable $e) { echo "  (company $id left: " . $e->getMessage() . ")\n"; } }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
