<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * MCP expansion Wave 1 - Forms (wiki MCP-Expansion-Design): requests_waiting and
 * request_status, over the approvals inbox's own catalogueApprovalsList() - 'mine', and
 * the new 'one' that does the same work for a single request. A request's answers are
 * never sent.
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/mcp-forms-tools.php
 *
 * A ZZ form needing approval, ZZ analysts and a ZZ requester, ZZ requests (waiting on me,
 * waiting on someone else, approved); all removed after.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/mcp/tools.php';
require_once 'includes/catalogue_approvals.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $detail === '' ? '' : "  <- " . substr($detail, 0, 400)) . "\n";
    $cond ? $pass++ : $fail++;
}

$expected = getenv('FREEITSM_TEST_DATABASE');
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: set FREEITSM_TEST_DATABASE to this install's database)\n"; exit(0); }

$tag = 'ZZMF' . strtoupper(bin2hex(random_bytes(2)));
$made = ['analysts' => [], 'users' => [], 'forms' => [], 'subs' => []];
try {
    $mk = function (string $who) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants, created_datetime)
                        VALUES (?, '!', ?, ?, 1, 0, 1, 1, UTC_TIMESTAMP())")->execute(["$tag$who", "ZZ $who", strtolower("$tag$who@example.invalid")]);
        return $made['analysts'][$who] = (int)$conn->lastInsertId();
    };
    $me = $mk('approver');
    $other = $mk('other');
    $conn->prepare("INSERT INTO users (email, display_name, is_active, created_at) VALUES (?, ?, 1, UTC_TIMESTAMP())")->execute([strtolower("$tag.req@example.invalid"), "$tag Requester"]);
    $req = $made['users'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO forms (title, is_active, requires_approval, approver_id) VALUES (?, 1, 1, ?)")->execute(["$tag Laptop request", $me]);
    $form = $made['forms'][] = (int)$conn->lastInsertId();

    $sub = function (string $status, int $approver, ?int $decidedBy = null) use ($conn, $form, $req, &$made): int {
        $conn->prepare("INSERT INTO form_submissions (form_id, submitted_by_user_id, submitted_date, approval_status, approver_id, approval_decided_by_id, approval_decided_datetime)
                        VALUES (?, ?, UTC_TIMESTAMP(), ?, ?, ?, ?)")
             ->execute([$form, $req, $status, $approver, $decidedBy, $decidedBy ? gmdate('Y-m-d H:i:s') : null]);
        return $made['subs'][] = (int)$conn->lastInsertId();
    };
    $mine     = $sub('pending', $me);
    $theirs   = $sub('pending', $other);
    $approved = $sub('approved', $me, $other);
    $conn->prepare("INSERT INTO form_fields (form_id, field_type, label) VALUES (?, 'text', 'Reason')")->execute([$form]);
    $field = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO form_submission_data (submission_id, field_id, field_value) VALUES (?, ?, ?)")->execute([$mine, $field, "$tag SECRET ANSWER"]);

    echo "\nrequests_waiting\n";
    $r = mcpToolRequestsWaiting($conn, [], $me, ['company_scope' => null]);
    ok('the request waiting on me is listed, with form and requester', str_contains($r, "#$mine $tag Laptop request from $tag Requester"), $r);
    ok('one waiting on someone else is not', !str_contains($r, "#$theirs "), $r);
    ok('a decided one is not', !str_contains($r, "#$approved "), $r);
    ok('the answers are never sent', !str_contains($r, 'SECRET ANSWER'), $r);
    ok('the inbox agrees: same requests in catalogueApprovalsList(mine)', in_array($mine, array_map('intval', array_column(catalogueApprovalsList($conn, $me, 'mine')['items'], 'id')), true));
    ok('POSITIVE CONTROL: the other analyst sees theirs', str_contains(mcpToolRequestsWaiting($conn, [], $other, []), "#$theirs "));

    echo "\nrequest_status\n";
    $r = mcpToolRequestStatus($conn, ['request' => $theirs], $me, []);
    ok('a waiting request: on whom', str_contains($r, 'Waiting for approval from ZZ other'), $r);
    $r = mcpToolRequestStatus($conn, ['request' => $approved], $me, []);
    ok('an approved request: by whom', str_contains($r, 'Approved by ZZ other'), $r);
    ok('...and still no answers', !str_contains(mcpToolRequestStatus($conn, ['request' => $mine], $me, []), 'SECRET ANSWER'));
    ok('an unknown number: says so', str_contains(mcpToolRequestStatus($conn, ['request' => 999999999], $me, []), 'no request'));

    echo "\nWho is offered them\n";
    $t = mcpTools();
    ok('not sensitive: Talk has them', mcpToolAllowed($conn, mcpPersonContext($conn, $me), $t['requests_waiting']));
    ok('an MCP key needs no extra tick', mcpToolAllowed($conn, ['analyst_id' => $me, 'company_scope' => null, 'permissions' => ['mcp' => ['read']]], $t['request_status']));
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($made['subs'] as $id) {
        foreach (['form_submission_data', 'form_submission_votes', 'form_submission_approval_events'] as $tbl) { try { $conn->prepare("DELETE FROM $tbl WHERE submission_id = ?")->execute([$id]); } catch (Throwable) {} }
        try { $conn->prepare("DELETE FROM search_documents WHERE source_type = 'form_submission' AND source_id = ?")->execute([$id]); } catch (Throwable) {}
        $conn->prepare("DELETE FROM form_submissions WHERE id = ?")->execute([$id]);
    }
    foreach ($made['forms'] as $id) { $conn->prepare("DELETE FROM form_fields WHERE form_id = ?")->execute([$id]); $conn->prepare("DELETE FROM forms WHERE id = ?")->execute([$id]); }
    foreach ($made['users'] as $id) $conn->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
    foreach ($made['analysts'] as $id) $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$id]);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
