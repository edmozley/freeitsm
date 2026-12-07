<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * MCP expansion Wave 3 - Watchtower (wiki MCP-Expansion-Design): alerts_now over wtAlertsNow() -
 * the red and amber lines of the browser extension's own cards (wtExtCards()), so the AI and
 * the screen cannot disagree. Not company_safe: Watchtower counts by the analyst's companies.
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/mcp-watchtower-tools.php
 *
 * A ZZ analyst, a ZZ company and a ZZ urgent unassigned ticket; all removed after. The rest of
 * the test install's data is whatever it is, so the checks compare, rather than expect counts.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/mcp/tools.php';
require_once 'includes/watchtower_extension_cards.php';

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

$tag = 'ZZMW' . strtoupper(bin2hex(random_bytes(2)));
$made = ['tenants' => [], 'analysts' => [], 'tickets' => []];
try {
    $conn->prepare("INSERT INTO tenants (name, slug) VALUES (?, ?)")->execute(["$tag Company A", strtolower("$tag-a")]);
    $A = $made['tenants'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants, created_datetime)
                    VALUES (?, '!', 'ZZ full', ?, 1, 0, 1, 1, UTC_TIMESTAMP())")->execute(["{$tag}full", strtolower("{$tag}full@example.invalid")]);
    $full = $made['analysts'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants, created_datetime)
                    VALUES (?, '!', 'ZZ onlya', ?, 1, 0, 1, 0, UTC_TIMESTAMP())")->execute(["{$tag}onlya", strtolower("{$tag}onlya@example.invalid")]);
    $onlyA = $made['analysts'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO analyst_tenant_access (analyst_id, tenant_id, created_datetime) VALUES (?, ?, UTC_TIMESTAMP())")->execute([$onlyA, $A]);

    $key = fn(int $a, ?array $scope) => ['analyst_id' => $a, 'company_scope' => $scope, 'permissions' => ['mcp' => ['read']]];
    $expectFromCards = function () use ($conn, $full): array {
        $lines = [];
        foreach (wtExtCards($conn, getWatchtowerData($conn, $full, 'all'), 'all', $full) as $c) {
            foreach ($c['lines'] ?? [] as $l) if (in_array($l['tone'], ['red', 'amber'], true)) $lines[] = $c['title'] . ': ' . $l['text'];
        }
        sort($lines);
        return $lines;
    };
    $fromTool = function () use ($conn, $full): array {
        $lines = array_map(fn($r) => $r['card'] . ': ' . $r['text'], wtAlertsNow($conn, $full, 'all'));
        sort($lines);
        return $lines;
    };

    echo "\nalerts_now = the extension's own red and amber lines\n";
    $before = $fromTool();
    ok('the same lines as the cards (nothing added, nothing missed)', $before === $expectFromCards(), ['tool' => $before, 'cards' => $expectFromCards()]);
    $rows = wtAlertsNow($conn, $full, 'all');
    $firstAmber = array_search('amber', array_column($rows, 'tone'), true);
    $lastRed = array_search('red', array_reverse(array_column($rows, 'tone'), true), true);
    ok('red before amber', $firstAmber === false || $lastRed === false || $lastRed < $firstAmber);

    // An urgent, unassigned ticket: the Tickets card goes red (urgent) and amber (unassigned).
    $prio = (int)$conn->query("SELECT id FROM ticket_priorities WHERE is_active = 1 ORDER BY display_order DESC, id DESC LIMIT 1")->fetchColumn();
    $open = (int)$conn->query("SELECT id FROM ticket_statuses WHERE is_closed = 0 AND is_active = 1 ORDER BY display_order, id LIMIT 1")->fetchColumn();
    $conn->prepare("INSERT INTO tickets (ticket_number, subject, tenant_id, status_id, priority_id, created_datetime, updated_datetime) VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())")
         ->execute(['ZZMW-' . bin2hex(random_bytes(3)), "$tag urgent", null, $open, $prio]);   // the Default company: Watchtower counts the active one
    $made['tickets'][] = (int)$conn->lastInsertId();
    $after = $fromTool();
    ok('an urgent unassigned ticket changes the answer', $after !== $before, ['before' => $before, 'after' => $after]);
    ok('...and still matches the cards', $after === $expectFromCards());
    $r = mcpToolAlertsNow($conn, [], $full, $key($full, null));
    ok('the tool words it: RED first, with the card', (bool)preg_match('/^\d+ thing\(s\) red or amber on Watchtower:\n- (RED|AMBER) /', $r), $r);
    ok('the ticket subject itself is never in the answer', !str_contains($r, "$tag urgent"), $r);
    ok('mine / team are accepted', str_contains(mcpToolAlertsNow($conn, ['whose' => 'mine'], $full, $key($full, null)), 'Watchtower'));

    echo "\nWho is offered it - NOT company safe\n";
    $t = mcpTools();
    ok('alerts_now: Watchtower, not company safe, not sensitive', ($t['alerts_now']['module'] ?? '') === 'watchtower' && empty($t['alerts_now']['company_safe']) && empty($t['alerts_now']['sensitive']));
    ok('offered to a key that sees every company', mcpToolAllowed($conn, $key($full, null), $t['alerts_now']));
    ok('NOT offered to a key limited to some companies', !mcpToolAllowed($conn, $key($full, [$A]), $t['alerts_now']));
    ok('Talk: offered to an analyst who sees every company', mcpToolAllowed($conn, mcpPersonContext($conn, $full), $t['alerts_now']));
    ok('Talk: not to one who sees only some companies', !mcpToolAllowed($conn, mcpPersonContext($conn, $onlyA), $t['alerts_now']));
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($made['tickets'] as $id) $conn->prepare('DELETE FROM tickets WHERE id = ?')->execute([$id]);
    foreach ($made['analysts'] as $id) { $conn->prepare('DELETE FROM analyst_tenant_access WHERE analyst_id = ?')->execute([$id]); $conn->prepare('DELETE FROM analysts WHERE id = ?')->execute([$id]); }
    foreach ($made['tenants'] as $id) { try { $conn->prepare('DELETE FROM tenants WHERE id = ?')->execute([$id]); } catch (Throwable $e) { echo "  (company $id left: " . $e->getMessage() . ")\n"; } }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
