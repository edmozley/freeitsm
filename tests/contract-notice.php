<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Contracts: the term, the notice period and the last day to give notice (GH #570, Part A).
 *
 *   php tests/contract-notice.php                                    the arithmetic (no database)
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/contract-notice.php   + saving through ContractsService
 *
 * The arithmetic: @Dr4inder's example (ends 31 Dec 2027, six months' notice -> 30 Jun 2027;
 * rolled over 12 months -> 30 Jun 2028), month ends, ending at the end of a quarter or year,
 * a renewing contract that missed this term's deadline, open-ended contracts, days and weeks.
 * With a database: a typed date is kept (override), a worked-out one follows the end date,
 * an older caller sending only notice_date keeps it, nothing moves for an existing contract.
 */
require_once __DIR__ . '/../includes/contracts/notice.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}
$calc = fn(array $c, string $today) => contractNoticeCalc($c, $today);
$dl = fn(array $c, string $today) => ($calc($c, $today)['deadline'] ?? 'null');

echo "The arithmetic\n";
$broadband = ['term_type' => 'auto', 'renewal_months' => 12, 'contract_end' => '2027-12-31', 'notice_amount' => 6, 'notice_unit' => 'months'];
ok('the request\'s example: ends 31 Dec 2027, six months -> 30 Jun 2027', $dl($broadband, '2026-12-24') === '2027-06-30', $dl($broadband, '2026-12-24'));
ok('...and its termination date is the end date', ($calc($broadband, '2026-12-24')['termination'] ?? '') === '2027-12-31');
$r = $calc($broadband, '2027-07-01');
ok('renewing, the day after the deadline: the next chance is a term later - 30 Jun 2028', ($r['deadline'] ?? '') === '2028-06-30' && ($r['termination'] ?? '') === '2028-12-31' && $r['next_term'] === true, json_encode($r));
ok('on the deadline itself it is still this term', $dl($broadband, '2027-06-30') === '2027-06-30');
ok('a fixed term past its deadline keeps the date (it simply ends)', $dl(['contract_end' => '2027-12-31', 'notice_amount' => 6, 'notice_unit' => 'months'] + ['term_type' => 'fixed'], '2027-08-01') === '2027-06-30');

ok('month-end stays month-end: 31 Mar - 1 month = 28 Feb (2027)', $dl(['contract_end' => '2027-03-31', 'notice_amount' => 1, 'notice_unit' => 'months'], '2026-01-01') === '2027-02-28');
ok('...and in a leap year 29 Feb (2028)', $dl(['contract_end' => '2028-03-31', 'notice_amount' => 1, 'notice_unit' => 'months'], '2026-01-01') === '2028-02-29');
ok('a mid-month date: 15 Jun - 3 months = 15 Mar', $dl(['contract_end' => '2027-06-15', 'notice_amount' => 3, 'notice_unit' => 'months'], '2026-01-01') === '2027-03-15');
ok('a day past a short month clamps: 30 May - 3 months = 28 Feb', $dl(['contract_end' => '2027-05-30', 'notice_amount' => 3, 'notice_unit' => 'months'], '2026-01-01') === '2027-02-28');
ok('weeks: 31 Dec - 4 weeks = 3 Dec', $dl(['contract_end' => '2027-12-31', 'notice_amount' => 4, 'notice_unit' => 'weeks'], '2026-01-01') === '2027-12-03');
ok('days: 31 Dec - 90 days = 2 Oct', $dl(['contract_end' => '2027-12-31', 'notice_amount' => 90, 'notice_unit' => 'days'], '2026-01-01') === '2027-10-02');
ok('an old contract with only notice_period_days is read as days', $dl(['contract_end' => '2027-12-31', 'notice_period_days' => 30], '2026-01-01') === '2027-12-01');

$q = $calc(['contract_end' => '2027-11-15', 'notice_amount' => 3, 'notice_unit' => 'months', 'notice_end_of' => 'quarter'], '2026-01-01');
ok('ending at the end of a quarter: an end date of 15 Nov moves to 31 Dec, notice by 30 Sep', ($q['termination'] ?? '') === '2027-12-31' && ($q['deadline'] ?? '') === '2027-09-30', json_encode($q));
ok('ending at the end of a year: 15 Mar 2027 -> 31 Dec 2027, 6 months -> 30 Jun', $dl(['contract_end' => '2027-03-15', 'notice_amount' => 6, 'notice_unit' => 'months', 'notice_end_of' => 'year'], '2026-01-01') === '2027-06-30');

$o = $calc(['term_type' => 'open', 'notice_amount' => 3, 'notice_unit' => 'months', 'notice_end_of' => 'quarter'], '2026-12-24');
ok('open-ended, three months to the end of a quarter, on 24 Dec 2026: end 31 Mar 2027, notice by 31 Dec 2026', ($o['termination'] ?? '') === '2027-03-31' && ($o['deadline'] ?? '') === '2026-12-31', json_encode($o));
$o2 = $calc(['term_type' => 'open', 'notice_amount' => 3, 'notice_unit' => 'months', 'notice_end_of' => 'quarter'], '2026-09-30');
ok('...on 30 Sep 2026 the end of December is still reachable (notice by 30 Sep)', ($o2['termination'] ?? '') === '2026-12-31' && ($o2['deadline'] ?? '') === '2026-09-30', json_encode($o2));
$o3 = $calc(['term_type' => 'open', 'notice_amount' => 30, 'notice_unit' => 'days'], '2026-12-24');
ok('open-ended with no "end of": ends 30 days after notice, and there is no last day', ($o3['termination'] ?? '') === '2027-01-23' && $o3['deadline'] === null, json_encode($o3));

ok('no notice period: nothing to work out', $calc(['contract_end' => '2027-12-31'], '2026-01-01') === null);
ok('fixed term with no end date: nothing to work out', $calc(['notice_amount' => 3, 'notice_unit' => 'months'], '2026-01-01') === null);

$bad = function (array $in) { try { contractNoticeValidate($in); return false; } catch (ServiceError $e) { return true; } };
ok('an unknown term is refused', $bad(['term_type' => 'forever']));
ok('an unknown unit is refused', $bad(['notice_unit' => 'fortnights']));
ok('a negative amount is refused', $bad(['notice_amount' => -1]));
ok('a notice date sent on its own counts as set by hand', (contractNoticeValidate(['notice_date' => '2027-01-01'])['notice_date_override'] ?? null) === 1);
ok('...unless the caller says otherwise', (contractNoticeValidate(['notice_date' => '2027-01-01', 'notice_date_override' => 0])['notice_date_override'] ?? null) === 0);

// ---- with a database: through the real save ----------------------------------------------
$expected = getenv('FREEITSM_TEST_DATABASE');
if ($expected) {
    require_once __DIR__ . '/../config.php';
    if ($expected !== DB_NAME) exit("FREEITSM_TEST_DATABASE does not match config.php.\n");
    require_once __DIR__ . '/../includes/functions.php';
    require_once __DIR__ . '/../includes/services/contracts.php';
    echo "\nSaving (ContractsService)\n";
    $conn = connectToDatabase();
    $tag = bin2hex(random_bytes(3));
    $admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $ctx = new ActorContext(actorId: $admin, companyScope: null, source: 'ui', actorName: 'test');
    $made = [];
    $row = fn(int $id) => $conn->query("SELECT * FROM contracts WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
    try {
        ok('Database Verification has added the columns', contractNoticeReady($conn));
        $a = $made[] = ContractsService::saveContract($conn, $ctx, ['contract_number' => "ZZ-NT-A-$tag", 'title' => 'ZZ notice auto', 'contract_end' => '2027-12-31',
            'term_type' => 'auto', 'renewal_months' => 12, 'notice_amount' => 6, 'notice_unit' => 'months', 'notice_date_override' => 0])['id'];
        $ra = $row($a);
        ok('worked out on save: notice_date 30 Jun 2027', $ra['notice_date'] === '2027-06-30' && $ra['term_type'] === 'auto' && (int)$ra['renewal_months'] === 12, $ra['notice_date'] . ' ' . $ra['term_type']);
        ok('...and notice_period_days is NULL for a period in months (no false "180 days")', $ra['notice_period_days'] === null);
        ContractsService::saveContract($conn, $ctx, ['id' => $a, 'contract_end' => '2028-03-31']);
        ok('changing the end date moves the worked-out date (31 Mar 2028 -> 30 Sep 2027)', $row($a)['notice_date'] === '2027-09-30', (string)$row($a)['notice_date']);

        $b = $made[] = ContractsService::saveContract($conn, $ctx, ['contract_number' => "ZZ-NT-B-$tag", 'title' => 'ZZ notice typed', 'contract_end' => '2027-12-31',
            'notice_amount' => 6, 'notice_unit' => 'months', 'notice_date' => '2027-05-15', 'notice_date_override' => 1])['id'];
        ok('override: a typed date is kept as typed', $row($b)['notice_date'] === '2027-05-15');
        ContractsService::saveContract($conn, $ctx, ['id' => $b, 'contract_end' => '2028-12-31']);
        ok('...even when the end date changes', $row($b)['notice_date'] === '2027-05-15');

        // An older caller (the REST API before this change): only the old fields.
        $c = $made[] = ContractsService::saveContract($conn, $ctx, ['contract_number' => "ZZ-NT-C-$tag", 'title' => 'ZZ notice old', 'contract_end' => '2027-12-31',
            'notice_period_days' => 30, 'notice_date' => '2027-11-20'])['id'];
        $rc = $row($c);
        ok('an older caller: notice_date and notice_period_days stay exactly as sent', $rc['notice_date'] === '2027-11-20' && (int)$rc['notice_period_days'] === 30 && (int)$rc['notice_date_override'] === 1);

        // An existing contract from before the change: the column defaults to "set by hand".
        $conn->prepare("INSERT INTO contracts (contract_number, title, contract_end, notice_period_days, notice_date, is_active) VALUES (?, 'ZZ notice legacy', '2027-12-31', 30, '2027-10-10', 1)")->execute(["ZZ-NT-D-$tag"]);
        $d = $made[] = (int)$conn->lastInsertId();
        ContractsService::saveContract($conn, $ctx, ['id' => $d, 'title' => 'ZZ notice legacy (edited)']);
        ok('an existing contract keeps its typed date when saved again (nothing moves on upgrade)', $row($d)['notice_date'] === '2027-10-10');

        $bad = false;
        try { ContractsService::saveContract($conn, $ctx, ['id' => $a, 'notice_unit' => 'fortnights']); } catch (ServiceError $e) { $bad = true; }
        ok('a bad value is refused before anything is written', $bad && $row($a)['notice_unit'] === 'months');

        // ---- Stage 2: the decision, the trigger, the decision task, Watchtower ---------------
        echo "\nStage 2 (decision, contract.notice_due, Watchtower)\n";
        require_once __DIR__ . '/../includes/workflow_scheduled.php';
        require_once __DIR__ . '/../includes/watchtower_queries.php';
        ok('Database Verification has added the decision columns', contractNoticeDecisionReady($conn));
        $dec = contractNoticeDecide($conn, $a, $admin, ['decision' => 'renegotiate']);
        ok('a decision is recorded with who and when', $dec['decision'] === 'renegotiate' && $dec['decided_by_name'] !== null && $dec['decided_datetime'] !== null, json_encode($dec));
        $bad = false; try { contractNoticeDecide($conn, $a, $admin, ['decision' => 'maybe']); } catch (ServiceError $e) { $bad = true; }
        ok('an unknown decision is refused', $bad);
        contractNoticeDecide($conn, $a, $admin, ['decision' => '']);
        ok('"Not decided" clears the decision and who made it', $row($a)['notice_decision'] === null && $row($a)['notice_decided_by'] === null);

        // The request's example, made relative to today: the deadline 30 days away, a 30-day
        // lead time, a workflow that creates a task due on the deadline.
        $today = (new DateTimeImmutable('now'))->format('Y-m-d');
        $in30 = (new DateTimeImmutable('now'))->modify('+30 days')->format('Y-m-d');
        $in20 = (new DateTimeImmutable('now'))->modify('+20 days')->format('Y-m-d');
        $e = $made[] = ContractsService::saveContract($conn, $ctx, ['contract_number' => "ZZ-NT-E-$tag", 'title' => "ZZ notice due $tag", 'notice_date' => $in30])['id'];
        $f = $made[] = ContractsService::saveContract($conn, $ctx, ['contract_number' => "ZZ-NT-F-$tag", 'title' => "ZZ notice sent $tag", 'notice_date' => $in30])['id'];
        contractNoticeDecide($conn, $f, $admin, ['decision' => 'terminate', 'notice_sent_date' => $today]);
        $g = $made[] = ContractsService::saveContract($conn, $ctx, ['contract_number' => "ZZ-NT-G-$tag", 'title' => "ZZ notice catch-up $tag", 'notice_date' => $in20])['id'];

        $ledger = fn(int $id) => (int)$conn->query("SELECT COUNT(*) FROM workflow_scheduled_emissions WHERE trigger_event = 'contract.notice_due' AND entity_key LIKE 'contract:$id:notice:%'")->fetchColumn();
        workflowEmitContractNoticeDue($conn);
        ok('nobody listening: nothing fires and NOTHING is recorded (switching a workflow on later still works)', $ledger($e) === 0 && $ledger($g) === 0);

        $cond = json_encode([['field' => 'notice.days_before', 'op' => 'equals', 'value' => '30'], ['field' => 'contract.title', 'op' => 'contains', 'value' => $tag]]);
        $act = json_encode([['type' => 'create_task', 'args' => ['title' => 'ZZ decide {{contract.number}}', 'due_date' => '{{notice.deadline}}']]]);
        $conn->prepare("INSERT INTO workflows (name, trigger_event, conditions, actions, is_active) VALUES (?, 'contract.notice_due', ?, ?, 1)")->execute(["ZZ-NT notice $tag", $cond, $act]);
        $wf = (int)$conn->lastInsertId();
        ok('a 30-day lead time named in a workflow is read from it', in_array(30, contractNoticeLeadTimes($conn), true));
        $fired = workflowEmitContractNoticeDue($conn);
        $tasks = fn(int $id) => $conn->query("SELECT id, due_date, contract_id FROM tasks WHERE title = " . $conn->quote('ZZ decide ' . "ZZ-NT-E-$tag"))->fetchAll(PDO::FETCH_ASSOC);
        $te = $tasks($e);
        ok('30 days before the deadline: one decision task is created', count($te) === 1, (string)$fired);
        ok('...due on the last day to give notice, and linked to the contract', $te && substr((string)$te[0]['due_date'], 0, 10) === $in30 && (int)$te[0]['contract_id'] === $e, json_encode($te));
        workflowEmitContractNoticeDue($conn);
        workflowEmitContractNoticeDue($conn);
        ok('repeated scheduler runs do not duplicate it', count($tasks($e)) === 1);
        ok('a contract whose notice has been sent is not reminded', $ledger($f) === 0);
        ok('catch-up: 20 days left fires the 30-day step once (90 recorded as done, not fired)', $ledger($g) >= 2
           && (int)$conn->query("SELECT COUNT(*) FROM tasks WHERE title = " . $conn->quote("ZZ decide ZZ-NT-G-$tag"))->fetchColumn() === 1);
        // The deadline moves (a new end date, a roll-forward): the lead times are armed again.
        ContractsService::saveContract($conn, $ctx, ['id' => $e, 'notice_date' => (new DateTimeImmutable('now'))->modify('+29 days')->format('Y-m-d')]);
        workflowEmitContractNoticeDue($conn);
        ok('a moved deadline is a new deadline: it fires again', count($tasks($e)) === 2);

        $before = (int)(getWatchtowerData($conn, $admin)['contracts']['notice_undecided_30d'] ?? -1);
        ok('Watchtower counts undecided deadlines within 30 days (our two undecided ones at least)', $before >= 2, (string)$before);
        contractNoticeDecide($conn, $e, $admin, ['decision' => 'renew']);
        $after = (int)(getWatchtowerData($conn, $admin)['contracts']['notice_undecided_30d'] ?? -1);
        ok('...and a decided one drops off', $after === $before - 1, "$before -> $after");

        // ---- Stage 3: roll-forward (the request's example, with "today" given) ---------------
        echo "\nStage 3 (roll-forward)\n";
        ok('Database Verification has added contract_notice_cycles', contractNoticeCyclesReady($conn));
        $h = $made[] = ContractsService::saveContract($conn, $ctx, ['contract_number' => "ZZ-NT-H-$tag", 'title' => 'ZZ broadband', 'contract_end' => '2027-12-31',
            'term_type' => 'auto', 'renewal_months' => 12, 'notice_amount' => 6, 'notice_unit' => 'months', 'notice_date_override' => 0])['id'];
        contractNoticeDecide($conn, $h, $admin, ['decision' => 'renew']);
        $k = $made[] = ContractsService::saveContract($conn, $ctx, ['contract_number' => "ZZ-NT-K-$tag", 'title' => 'ZZ terminated', 'contract_end' => '2027-12-31',
            'term_type' => 'auto', 'renewal_months' => 12, 'notice_amount' => 6, 'notice_unit' => 'months', 'notice_date_override' => 0])['id'];
        contractNoticeDecide($conn, $k, $admin, ['decision' => 'terminate', 'notice_sent_date' => '2027-06-01']);
        $m = $made[] = ContractsService::saveContract($conn, $ctx, ['contract_number' => "ZZ-NT-M-$tag", 'title' => 'ZZ by hand', 'contract_end' => '2027-12-31',
            'term_type' => 'auto', 'renewal_months' => 12, 'notice_date' => '2027-05-15', 'notice_date_override' => 1])['id'];
        $p = $made[] = ContractsService::saveContract($conn, $ctx, ['contract_number' => "ZZ-NT-P-$tag", 'title' => 'ZZ long off', 'contract_end' => '2025-03-31',
            'term_type' => 'auto', 'renewal_months' => 12, 'notice_amount' => 3, 'notice_unit' => 'months', 'notice_date_override' => 0])['id'];

        contractNoticeDailyPass($conn, '2027-12-31');
        ok('on its last day nothing rolls yet', $row($h)['contract_end'] === '2027-12-31');
        $r1 = contractNoticeDailyPass($conn, '2028-01-01');
        $rh = $row($h);
        ok('the day after: 31 Dec 2027 renews to 31 Dec 2028', $rh['contract_end'] === '2028-12-31', (string)$rh['contract_end']);
        ok('...and the next notice deadline is 30 Jun 2028 (the request\'s example)', $rh['notice_date'] === '2028-06-30', (string)$rh['notice_date']);
        ok('...the decision is cleared for the next cycle', $rh['notice_decision'] === null && $rh['notice_sent_date'] === null);
        $cy = contractNoticeCyclesOf($conn, $h);
        ok('...and the ended term is kept: its dates and its decision', count($cy) === 1 && $cy[0]['contract_end'] === '2027-12-31' && $cy[0]['notice_date'] === '2027-06-30'
           && $cy[0]['decision'] === 'renew' && $cy[0]['new_contract_end'] === '2028-12-31' && $cy[0]['decided_by_name'] !== null, json_encode($cy));
        ok('a confirmed termination (Terminate + notice sent) does not roll forward', $row($k)['contract_end'] === '2027-12-31' && contractNoticeCyclesOf($conn, $k) === []);
        ok('a notice date set by hand moves on by the same 12 months', $row($m)['contract_end'] === '2028-12-31' && $row($m)['notice_date'] === '2028-05-15', $row($m)['notice_date']);
        ok('a job that was off for years catches up in one go (31 Mar 2025 -> 31 Mar 2028)', $row($p)['contract_end'] === '2028-03-31' && count(contractNoticeCyclesOf($conn, $p)) === 1, $row($p)['contract_end']);
        contractNoticeDailyPass($conn, '2028-01-01');
        ok('running again the same day changes nothing (rolled once)', $row($h)['contract_end'] === '2028-12-31' && count(contractNoticeCyclesOf($conn, $h)) === 1);
        ok('the pass reports what it rolled (the two due that day; the long-off one rolled the day before)', ($r1['rolled'] ?? 0) === 2, json_encode($r1));
    } catch (Throwable $e) {
        ok('no unexpected error', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        if (!empty($wf)) {
            try { $conn->exec("DELETE FROM workflow_executions WHERE workflow_id = $wf"); } catch (Throwable $x) {}
            $conn->exec("DELETE FROM workflows WHERE id = $wf");
        }
        $conn->exec("DELETE FROM tasks WHERE title LIKE " . $conn->quote("ZZ decide ZZ-NT-%-$tag"));
        foreach ($made as $id) { $conn->exec("DELETE FROM workflow_scheduled_emissions WHERE entity_key LIKE 'contract:" . (int)$id . ":notice:%'"); }
        foreach ($made as $id) { $conn->exec("DELETE FROM contracts WHERE id = " . (int)$id); }
        ok('nothing left behind', (int)$conn->query("SELECT COUNT(*) FROM contracts WHERE contract_number LIKE " . $conn->quote("ZZ-NT-%-$tag"))->fetchColumn() === 0);
    }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
