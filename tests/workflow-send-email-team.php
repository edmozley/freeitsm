<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #502: a workflow's "Send an email" can go to the members of a team - the ticket's, or
 * one chosen on the action - as one email to everyone or a separate email to each. Checks
 * WorkflowEngine::sendEmailRecipients(), which decides who gets it and in how many sends;
 * nothing is emailed.
 *
 * Then a real send through a ZZ mailbox whose SMTP server refuses every connection
 * (127.0.0.1:1), to check a failure is never silent: every person is tried, every
 * failure gets its own email log row, and the run is marked failed naming who missed out.
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/workflow-send-email-team.php
 *
 * A ZZ team with four ZZ analysts (one inactive, one with no address) is made and deleted;
 * one existing ticket's team is borrowed and put back exactly as it was.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/service_context.php';
require_once __DIR__ . '/../workflow/includes/engine.php';

$pass = 0; $fail = 0;
/** Records and prints one PASS or FAIL line. */
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . json_encode($detail) : '') . "\n"; }
}

$conn = connectToDatabase();
if (!$expected = getenv('FREEITSM_TEST_DATABASE')) { echo "Set FREEITSM_TEST_DATABASE.\n"; exit(1); }
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "Wrong database.\n"; exit(1); }
echo "Workflow: Send an email to a team (GH #502)\n";

$tag = 'zz502' . bin2hex(random_bytes(3));
$team = 0; $analysts = []; $borrowed = null; $mailboxId = 0; $execIds = [];
$r = fn(array $args, int $ticketId, string $to, string $req = 'zz-requester@example.invalid') =>
    WorkflowEngine::sendEmailRecipients($conn, $args, [], $ticketId, $to, $req);
try {
    $conn->prepare("INSERT INTO teams (name, is_active) VALUES (?, 1)")->execute(['ZZ Team ' . $tag]);
    $team = (int)$conn->lastInsertId();
    foreach ([['b', 1, "$tag-b@example.invalid"], ['a', 1, "$tag-a@example.invalid"], ['gone', 0, "$tag-gone@example.invalid"], ['none', 1, '']] as [$who, $active, $email]) {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin) VALUES (?, '!', ?, ?, ?, 0)")
             ->execute([$tag . $who, 'ZZ ' . $who, $email, $active]);
        $id = (int)$conn->lastInsertId();
        $analysts[] = $id;
        $conn->prepare("INSERT INTO analyst_teams (analyst_id, team_id) VALUES (?, ?)")->execute([$id, $team]);
    }
    [$a, $b] = ["$tag-a@example.invalid", "$tag-b@example.invalid"];

    $x = $r([], 0, '');
    ok('no team, To blank: the requester, as it always was', $x['recipient'] === 'zz-requester@example.invalid' && $x['batches'] === ['zz-requester@example.invalid'], $x);
    $x = $r([], 0, 'someone@example.invalid');
    ok('no team, To given: just To', $x['recipient'] === 'someone@example.invalid', $x);

    $x = $r(['team_mode' => 'team', 'team_id' => $team], 0, '');
    ok('a chosen team, To blank: its active members with an address - not the requester', $x['recipient'] === "$a, $b", $x);
    ok('...in ONE email by default', $x['batches'] === ["$a, $b"], $x);
    $x = $r(['team_mode' => 'team', 'team_id' => $team, 'team_send' => 'each'], 0, '');
    ok('"a separate email to each": one send per person', $x['batches'] === [$a, $b], $x);
    $x = $r(['team_mode' => 'team', 'team_id' => $team], 0, "boss@example.invalid; " . strtoupper($a));
    ok('To and the team together, an address in both only once', $x['recipient'] === "boss@example.invalid, " . strtoupper($a) . ", $b", $x);

    $borrowed = $conn->query("SELECT id, assigned_team_id FROM tickets ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($borrowed) {
        $conn->prepare("UPDATE tickets SET assigned_team_id = ? WHERE id = ?")->execute([$team, $borrowed['id']]);
        $x = $r(['team_mode' => 'ticket'], (int)$borrowed['id'], '');
        ok("the ticket's team: its members", ($x['recipient'] ?? '') === "$a, $b", $x);
        $conn->prepare("UPDATE tickets SET assigned_team_id = NULL WHERE id = ?")->execute([$borrowed['id']]);
        $x = $r(['team_mode' => 'ticket'], (int)$borrowed['id'], '');
        ok('a ticket with no team: skipped, with the reason - nobody is emailed by mistake', isset($x['skip']), $x);
        $x = $r(['team_mode' => 'ticket'], (int)$borrowed['id'], 'someone@example.invalid');
        ok('...but a To still goes', ($x['recipient'] ?? '') === 'someone@example.invalid', $x);
    }

    // ---- A send that fails is logged and surfaced, never silent ----
    require_once __DIR__ . '/../includes/email_log.php';
    $conn->prepare("INSERT INTO target_mailboxes (name, provider, azure_tenant_id, azure_client_id, azure_client_secret, oauth_redirect_uri,
                        imap_server, smtp_server, smtp_port, smtp_encryption, smtp_auth_enabled, target_mailbox, is_active)
                    VALUES (?, 'imap', '', '', '', '', '127.0.0.1', '127.0.0.1', 1, 'none', 0, ?, 0)")
         ->execute(['ZZ Mailbox ' . $tag, "$tag-from@example.invalid"]);
    $mailboxId = (int)$conn->lastInsertId();
    $logRows = function (string $subject) use ($conn) {
        $q = $conn->prepare("SELECT to_address, status, error_message FROM email_send_log WHERE subject = ? ORDER BY id");
        $q->execute([$subject]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    };
    $send = function (string $subject, string $mode) use ($team, $mailboxId, &$execIds) {
        $res = WorkflowEngine::runActionList('ZZ ' . $subject, 'zz.test', [[
            'type' => 'send_email',
            'args' => ['mailbox_id' => $mailboxId, 'subject' => $subject, 'body' => 'ZZ test - never delivered',
                       'team_mode' => 'team', 'team_id' => $team, 'team_send' => $mode],
        ]], []);
        if (!empty($res['execution_id'])) $execIds[] = (int)$res['execution_id'];
        return $res;
    };

    $subj = "ZZ $tag each";
    $res = $send($subj, 'each');
    $rows = $logRows($subj);
    $err = (string)($res['steps'][0]['error'] ?? json_encode($res['steps']));
    ok('each person, SMTP refused: the run is marked FAILED', ($res['status'] ?? '') === 'failed', $res);
    ok('...BOTH people were tried - the first failure did not stop the second', count($rows) === 2 && $rows[0]['to_address'] === $a && $rows[1]['to_address'] === $b, $rows);
    ok('...each has its own FAILED email log row with the reason', count($rows) === 2 && !array_filter($rows, fn($x) => $x['status'] !== 'failed' || trim((string)$x['error_message']) === ''), $rows);
    ok('...the run error names who missed out, and does not claim others were sent', str_contains($err, "Email not sent to 2 of 2") && str_contains($err, $a) && str_contains($err, $b) && !str_contains($err, 'others were sent'), $err);

    $subj = "ZZ $tag one";
    $res = $send($subj, '');
    $rows = $logRows($subj);
    ok('one email to everyone, SMTP refused: run FAILED, one log row for the one send', ($res['status'] ?? '') === 'failed' && count($rows) === 1 && $rows[0]['status'] === 'failed' && $rows[0]['to_address'] === "$a, $b", [$res['status'] ?? null, $rows]);

    // Fails BEFORE sending (the mailbox is gone) - still logged, per person, and the run fails.
    $conn->prepare("UPDATE target_mailboxes SET provider = 'google', token_data = NULL WHERE id = ?")->execute([$mailboxId]);
    $subj = "ZZ $tag nomailbox";
    $res = $send($subj, 'each');
    $rows = $logRows($subj);
    ok('no usable token: run FAILED and a failed log row for each person it was for', ($res['status'] ?? '') === 'failed' && count($rows) === 2 && !array_filter($rows, fn($x) => $x['status'] !== 'failed'), [$res['status'] ?? null, $rows]);

    ok('message: some sent', str_contains(WorkflowEngine::sendEmailFailureMessage([['to' => 'x@y', 'error' => 'boom']], 3), '1 of 3: x@y (boom) - the others were sent'));
    ok('message: a single send keeps the provider\'s own words', WorkflowEngine::sendEmailFailureMessage([['to' => 'x@y', 'error' => 'boom']], 1) === 'boom');
} finally {
    if ($mailboxId) {
        $conn->prepare("DELETE FROM email_send_log WHERE subject LIKE ?")->execute(["ZZ $tag %"]);
        $conn->prepare("DELETE FROM target_mailboxes WHERE id = ? AND name LIKE 'ZZ Mailbox zz502%'")->execute([$mailboxId]);
    }
    foreach ($execIds as $eid) $conn->prepare("DELETE FROM workflow_executions WHERE id = ?")->execute([$eid]);
    if ($borrowed) $conn->prepare("UPDATE tickets SET assigned_team_id = ? WHERE id = ?")->execute([$borrowed['assigned_team_id'], $borrowed['id']]);
    foreach ($analysts as $id) {
        $conn->prepare("DELETE FROM analyst_teams WHERE analyst_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM analysts WHERE id = ? AND username LIKE 'zz502%'")->execute([$id]);
    }
    if ($team) $conn->prepare("DELETE FROM teams WHERE id = ? AND name LIKE 'ZZ Team zz502%'")->execute([$team]);
}
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
