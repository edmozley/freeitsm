<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Report Packs: the Knowledge blocks (GH #470) give the right figures, and never
 * a title the reader could not open.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> php tests/report-packs-knowledge.php
 *
 * Seeds ZZ470 articles, reads, audit rows, ticket links and feedback in March 2001
 * (so nothing real falls in the period) inside one transaction that is always
 * rolled back. Through rpBlockData(), as an administrator and as an analyst who is
 * not one:
 *   - most read: analysts and portal readers apart, highest first;
 *   - nobody read: a published article read only before the period, not a draft;
 *   - upkeep: the overdue review and the article with no owner;
 *   - written and changed: the audit's create and edit rows in the period;
 *   - use and feedback: tickets in the period, the helpful ratio, an open report;
 *   - the audience option narrows to one audience;
 *   - a restricted article (an access list naming only the administrator) is in
 *     the administrator's report and in nobody else's - row and title.
 *
 * @wiki Report-Packs-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/i18n.php';
require_once __DIR__ . '/../includes/tenancy.php';
require_once __DIR__ . '/../includes/report_packs/design.php';
I18n::setLocale('en');

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes articles and reads (rolled back).\n");
}
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$other = 0;
foreach ($conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 0 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN) as $id) {
    if (analystCanAccessModule($conn, (int)$id, 'knowledge') && !knowledgeViewerHasAdminFloor($conn, KnowledgeViewer::forAnalyst($conn, (int)$id))) { $other = (int)$id; break; }
}
$tickets = array_map('intval', $conn->query("SELECT id FROM tickets ORDER BY id LIMIT 2")->fetchAll(PDO::FETCH_COLUMN));
$portalUser = (int)$conn->query("SELECT id FROM users ORDER BY id LIMIT 1")->fetchColumn();
if (!$admin || !$other || count($tickets) < 2 || !$portalUser) exit("Needs an administrator, a non-administrator with Knowledge and no admin floor, two tickets and a portal user.\n");
$tenant = getActiveTenantId($conn, $admin);

echo "\nReport Packs: Knowledge blocks (GH #470)\n" . str_repeat('=', 72) . "\n";
$criteria = ['range' => ['preset' => 'custom', 'from' => '2001-03-01', 'to' => '2001-03-31'], 'tenant' => 'all'];
$run = fn(string $h, array $o = [], ?int $who = null) => rpBlockData($conn, $who ?? $admin, $h, $o, $criteria);
$titles = fn(array $d) => array_values(array_filter(array_column($d['rows'], 'title'), fn($t) => str_starts_with((string)$t, 'ZZ470')));
$row = fn(array $d, string $title) => array_values(array_filter($d['rows'], fn($r) => $r['title'] === $title))[0] ?? null;

$conn->beginTransaction();
try {
    $mk = function (string $title, string $audience, ?int $owner, ?string $review, int $published = 1, int $restricted = 0) use ($conn, $admin, $tenant): int {
        $conn->prepare("INSERT INTO knowledge_articles (title, body, author_id, owner_id, next_review_date, is_published, is_archived, tenant_id, audience, is_restricted, inherit_permissions, created_datetime, modified_datetime)
                        VALUES (?, '<p>ZZ</p>', ?, ?, ?, ?, 0, ?, ?, ?, ?, '2001-03-02 09:00:00', '2001-03-02 09:00:00')")
             ->execute([$title, $admin, $owner, $review, $published, $tenant ?: null, $audience, $restricted, $restricted ? 0 : 1]);
        return (int)$conn->lastInsertId();
    };
    $a = $mk('ZZ470 VPN set-up', 'customer', $admin, '2000-01-01');      // overdue review
    $b = $mk('ZZ470 Printer mapping', 'internal', null, '2099-01-01');   // no owner
    $c = $mk('ZZ470 Secret runbook', 'internal', $admin, '2099-01-01', 1, 1);
    $d = $mk('ZZ470 Old fax guide', 'internal', $admin, '2099-01-01');
    $e = $mk('ZZ470 Draft notes', 'internal', $admin, '2099-01-01', 0);
    $conn->prepare("INSERT INTO knowledge_acl (object_type, object_id, principal_type, principal_id) VALUES ('article', ?, 'analyst', ?)")->execute([$c, $admin]);
    $view = fn(int $art, ?int $an, ?int $usr, string $when) => $conn->prepare("INSERT INTO knowledge_audit (object_type, object_id, action, analyst_id, user_id, created_datetime) VALUES ('article', ?, 'view', ?, ?, ?)")->execute([$art, $an, $usr, $when]);
    $view($a, $admin, null, '2001-03-05 10:00:00'); $view($a, $other, null, '2001-03-05 11:00:00'); $view($a, null, $portalUser, '2001-03-06 10:00:00');
    $view($b, $admin, null, '2001-03-07 10:00:00');
    $view($c, $admin, null, '2001-03-08 10:00:00'); $view($c, $admin, null, '2001-03-09 10:00:00'); $view($c, $admin, null, '2001-03-10 10:00:00'); $view($c, $admin, null, '2001-03-11 10:00:00');
    $view($d, $admin, null, '2000-06-01 10:00:00');   // read only before the period
    $audit = fn(int $art, string $act, string $when) => $conn->prepare("INSERT INTO knowledge_audit (object_type, object_id, action, analyst_id, created_datetime) VALUES ('article', ?, ?, ?, ?)")->execute([$art, $act, $admin, $when]);
    $audit($a, 'create', '2001-03-02 09:00:00'); $audit($b, 'edit', '2001-03-12 09:00:00'); $audit($c, 'edit', '2001-03-13 09:00:00');
    $conn->prepare("INSERT INTO ticket_knowledge_articles (ticket_id, article_id, source, created_datetime) VALUES (?, ?, 'reply', '2001-03-15 09:00:00'), (?, ?, 'manual', '2001-03-16 09:00:00')")
         ->execute([$tickets[0], $a, $tickets[1], $a]);
    $conn->prepare("INSERT INTO knowledge_feedback (article_id, analyst_id, kind, helpful, created_datetime) VALUES (?, ?, 'vote', 1, '2001-03-15 09:00:00'), (?, ?, 'vote', 0, '2001-03-15 09:00:00')")
         ->execute([$a, $admin, $a, $other]);
    $conn->prepare("INSERT INTO knowledge_feedback (article_id, analyst_id, kind, comment, created_datetime) VALUES (?, ?, 'outdated', 'Step 3 changed', '2001-03-16 09:00:00')")->execute([$b, $admin]);

    $mr = $run('knowledge.most_read');
    ok('most read: highest first (the runbook, then VPN, then printer)', $titles($mr) === ['ZZ470 Secret runbook', 'ZZ470 VPN set-up', 'ZZ470 Printer mapping'], json_encode($titles($mr)));
    $va = $row($mr, 'ZZ470 VPN set-up');
    ok('...analysts and portal readers apart', $va && $va['analysts'] === '2' && $va['portal'] === '1' && $va['total'] === '3', json_encode($va));

    $un = $run('knowledge.unread');
    ok('nobody read: the one read only before the period, not a draft', in_array('ZZ470 Old fax guide', $titles($un), true) && !in_array('ZZ470 Draft notes', $titles($un), true)
        && !in_array('ZZ470 VPN set-up', $titles($un), true), json_encode($titles($un)));

    $up = $run('knowledge.upkeep');
    ok('upkeep: the overdue review and the article with no owner', !array_diff(['ZZ470 VPN set-up', 'ZZ470 Printer mapping'], $titles($up)) && count($titles($up)) === 2, json_encode($titles($up)));
    $up = $run('knowledge.upkeep', ['show' => 'no_owner']);
    ok('...and No owner alone', $titles($up) === ['ZZ470 Printer mapping'], json_encode($titles($up)));

    $ch = $run('knowledge.changes');
    ok('written and changed: the create and the edits in the period', $titles($ch) === ['ZZ470 VPN set-up', 'ZZ470 Printer mapping', 'ZZ470 Secret runbook'], json_encode($titles($ch)));

    $uf = $run('knowledge.use_feedback');
    $ra = $row($uf, 'ZZ470 VPN set-up'); $rb = $row($uf, 'ZZ470 Printer mapping');
    ok('use and feedback: 2 tickets and 50% helpful of 2 votes', $ra && $ra['tickets'] === '2' && $ra['helpful'] === '50% (2)', json_encode($ra));
    ok('...and the open outdated report', $rb && is_array($rb['reports']) && $rb['reports']['pill'] === '1', json_encode($rb));

    $mr = $run('knowledge.most_read', ['audience' => 'customer']);
    ok('the audience option narrows to customer articles', $titles($mr) === ['ZZ470 VPN set-up'], json_encode($titles($mr)));

    // The access list: the runbook is the administrator's alone.
    $mrOther = $run('knowledge.most_read', [], $other);
    $chOther = $run('knowledge.changes', [], $other);
    $flat = json_encode([$mrOther, $chOther, $run('knowledge.unread', [], $other), $run('knowledge.upkeep', [], $other)]);
    ok('a restricted article is in no block for an analyst who may not open it', !str_contains($flat, 'Secret runbook'), '');
    ok('...while that analyst still sees the others (positive control)', in_array('ZZ470 VPN set-up', $titles($mrOther), true), json_encode($titles($mrOther)));
    $k = $run('knowledge.kpis');
    $kOther = $run('knowledge.kpis', [], $other);
    $reads = fn(array $kp) => (int)str_replace(',', '', array_values(array_filter($kp['tiles'], fn($t) => $t['label'] === t('reporting.packs.kb.reads')))[0]['value']);
    ok('the summary\'s reads leave out the restricted article\'s 4 for that analyst', $reads($k) - $reads($kOther) === 4, $reads($k) . ' / ' . $reads($kOther));
} catch (Throwable $ex) {
    ok('the scenario runs: ' . $ex->getMessage(), false, $ex->getFile() . ':' . $ex->getLine());
} finally {
    $conn->rollBack();
}

echo "\n" . str_repeat('-', 72) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
