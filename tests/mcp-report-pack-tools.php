<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * MCP expansion Wave 3 - Reporting (wiki MCP-Expansion-Design): report_packs over rpListPacks()
 * - the Report Packs list's own read: the packs a person owns or has been shared. Names only.
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/mcp-report-pack-tools.php
 *
 * ZZ analysts and ZZ packs (one shared to view); all removed after.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/mcp/tools.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $detail === '' ? '' : '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 900)) . "\n";
    $cond ? $pass++ : $fail++;
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: set FREEITSM_TEST_DATABASE)\n"; exit(0); }

$tag = 'ZZMR' . strtoupper(bin2hex(random_bytes(2)));
$made = ['analysts' => [], 'packs' => []];
try {
    $mk = function (string $who) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants, created_datetime)
                        VALUES (?, '!', ?, ?, 1, 0, 1, 1, UTC_TIMESTAMP())")->execute(["$tag$who", "ZZ $who", strtolower("$tag$who@example.invalid")]);
        return $made['analysts'][$who] = (int)$conn->lastInsertId();
    };
    $owner = $mk('owner');
    $friend = $mk('friend');
    $stranger = $mk('stranger');
    $pack = function (string $name, ?string $desc) use ($conn, $owner, &$made): int {
        $conn->prepare("INSERT INTO report_packs (name, description, owner_id, design, updated_datetime) VALUES (?, ?, ?, '{\"blocks\":[{\"secret\":\"ZZ FIGURE 4242\"}]}', UTC_TIMESTAMP())")->execute([$name, $desc, $owner]);
        return $made['packs'][] = (int)$conn->lastInsertId();
    };
    $sla = $pack("$tag SLA monthly", 'Breaches by team for the board');
    $pack("$tag Private draft", null);
    $conn->prepare("INSERT INTO report_pack_shares (pack_id, target_type, target_id, can_edit) VALUES (?, 'analyst', ?, 0)")->execute([$sla, $friend]);
    $key = fn(int $a) => ['analyst_id' => $a, 'company_scope' => null, 'permissions' => ['mcp' => ['read']]];

    echo "\nreport_packs\n";
    $r = mcpToolReportPacks($conn, [], $owner, $key($owner));
    ok('the owner: both packs, as theirs, with the description', str_contains($r, "\"$tag SLA monthly\" (Breaches by team for the board) - yours") && str_contains($r, "\"$tag Private draft\" - yours"), $r);
    ok('never a figure from the design', !str_contains($r, '4242'), $r);
    $r = mcpToolReportPacks($conn, [], $friend, $key($friend));
    ok('shared to view: that pack, with its owner - not the private one', str_contains($r, "\"$tag SLA monthly\"") && str_contains($r, 'shared with you to view by ZZ owner') && !str_contains($r, "$tag Private draft"), $r);
    ok('someone it is not shared with: neither', !str_contains(mcpToolReportPacks($conn, [], $stranger, $key($stranger)), $tag));
    $r = mcpToolReportPacks($conn, ['search' => 'board'], $owner, $key($owner));
    ok('search reads the description too', str_contains($r, "$tag SLA monthly") && !str_contains($r, "$tag Private draft"), $r);
    ok('says there is no run history', str_contains($r, 'keeps no run history'));

    echo "\nWho is offered it\n";
    $t = mcpTools();
    ok('report_packs: Reporting, company safe, not sensitive, offered (and to Talk)', ($t['report_packs']['module'] ?? '') === 'reporting' && !empty($t['report_packs']['company_safe'])
        && empty($t['report_packs']['sensitive']) && mcpToolAllowed($conn, $key($owner), $t['report_packs']) && mcpToolAllowed($conn, mcpPersonContext($conn, $owner), $t['report_packs']));
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($made['packs'] as $id) { $conn->prepare('DELETE FROM report_pack_shares WHERE pack_id = ?')->execute([$id]); $conn->prepare('DELETE FROM report_packs WHERE id = ?')->execute([$id]); }
    foreach ($made['analysts'] as $id) $conn->prepare('DELETE FROM analysts WHERE id = ?')->execute([$id]);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
