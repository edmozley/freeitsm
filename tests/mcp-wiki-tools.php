<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * MCP expansion Wave 3 - Engineering wiki (wiki MCP-Expansion-Design): search_wiki over
 * ewSearch() - the System -> Engineering wiki page's own search. Administrators only, like the
 * page. The pages ship in git (engineering-wiki/), so the test searches them as they are.
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/mcp-wiki-tools.php
 *
 * ZZ analysts (an administrator and not); removed after.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/mcp/tools.php';
require_once 'includes/engineering_wiki/store.php';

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

$tag = 'ZZMK' . strtoupper(bin2hex(random_bytes(2)));
$made = [];
try {
    $mk = function (string $who, int $admin) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants, created_datetime)
                        VALUES (?, '!', ?, ?, 1, ?, 1, 1, UTC_TIMESTAMP())")->execute(["$tag$who", "ZZ $who", strtolower("$tag$who@example.invalid"), $admin]);
        return $made[] = (int)$conn->lastInsertId();
    };
    $admin = $mk('admin', 1);
    $analyst = $mk('analyst', 0);
    $key = fn(int $a) => ['analyst_id' => $a, 'company_scope' => null, 'permissions' => ['mcp' => ['read']]];

    echo "\nsearch_wiki\n";
    $r = mcpToolSearchWiki($conn, ['words' => 'standard parameters'], $admin, $key($admin));
    ok('the handbook page by its title words, ranked first', (bool)preg_match('/:\n- Standard parameters \(handbook\/standard-parameters\)/', $r), $r);
    ok('the same hits as the page\'s own search', str_contains($r, ewSearch('standard parameters', 10)[0]['title'] ?? '???'));
    ok('every word must match', str_contains(mcpToolSearchWiki($conn, ['words' => 'standard zzqqxxnothing'], $admin, $key($admin)), 'No Engineering wiki page'));
    ok('too short: asks for words', str_contains(mcpToolSearchWiki($conn, ['words' => 'a'], $admin, $key($admin)), 'Give a word'));
    ok('a non-administrator is refused by the handler too', str_contains(mcpToolSearchWiki($conn, ['words' => 'standard parameters'], $analyst, $key($analyst)), 'administrators only'));

    echo "\nWho is offered it\n";
    $t = mcpTools();
    ok('search_wiki: no module, company safe, not sensitive', array_key_exists('module', $t['search_wiki']) && $t['search_wiki']['module'] === null && !empty($t['search_wiki']['company_safe']) && empty($t['search_wiki']['sensitive']));
    ok('offered to an administrator\'s key and Talk', mcpToolAllowed($conn, $key($admin), $t['search_wiki']) && mcpToolAllowed($conn, mcpPersonContext($conn, $admin), $t['search_wiki']));
    ok('NOT offered to anyone else', !mcpToolAllowed($conn, $key($analyst), $t['search_wiki']) && !mcpToolAllowed($conn, mcpPersonContext($conn, $analyst), $t['search_wiki']));
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($made as $id) $conn->prepare('DELETE FROM analysts WHERE id = ?')->execute([$id]);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
