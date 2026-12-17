<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Replying and waiting (GH #560, #562).
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest php tests/replying-and-waiting.php
 *   (run from the test install's folder - config.php there points at the throwaway database)
 *
 *  1. A status that snoozes (#562): saved through the real save_ticket_status.php; a closed
 *     status never snoozes; a ticket moved into it sleeps for the limit; the requester's
 *     reply wakes it AND moves it to the chosen status; moving it out of the status wakes it;
 *     a status with no limit sleeps until the reply; the workflow "set status" action snoozes too.
 *  2. After a reply (#560): the ownership tick (reply yes, forward no, off = nothing);
 *     "Send and set to" uses the status from the setting, and is ignored when it is off.
 *  3. The workflow side: the trigger is offered with analyst_id; "the analyst who replied",
 *     "its department's default team" (and nothing when there is none), and "Snooze ticket".
 *
 * Everything named ZZrw... is removed in finally, and the settings are put back.
 *
 * @wiki Replying-And-Waiting-Design
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/service_context.php';
require_once 'includes/services/tickets.php';
require_once 'includes/ticket_status_snooze.php';
require_once 'includes/ticket_after_reply.php';
require_once 'workflow/includes/engine.php';

$pass = 0; $fail = 0;
/** Prints one PASS or FAIL line and counts it. */
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 300) : '') . "\n"; }
}

echo "\nReplying and waiting\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes ZZ rows.\n");
if (!statusSnoozeReady($conn)) exit("Run Database Verification first.\n");
$url = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
$sessDir = rtrim(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp', '/');

$tag   = 'ZZrw' . bin2hex(random_bytes(3));
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx   = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$made  = ['statuses' => [], 'tickets' => [], 'teams' => [], 'depts' => []];
$session = null;
$saved = [];
foreach ([REPLY_TAKES_OWNERSHIP_KEY, SEND_AND_WAIT_STATUS_KEY] as $k) {
    $s = $conn->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?'); $s->execute([$k]);
    $v = $s->fetchColumn(); $saved[$k] = $v === false ? null : $v;
}
$setSetting = function (string $k, string $v) use ($conn) {
    $conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$k, $v]);
};
$asleep = function (int $tid) use ($conn): ?string {
    $s = $conn->prepare('SELECT snoozed_until FROM tickets WHERE id = ? AND snoozed_until > UTC_TIMESTAMP()'); $s->execute([$tid]);
    $v = $s->fetchColumn(); return $v === false ? null : (string)$v;
};
$col = function (int $tid, string $c) use ($conn) {
    $s = $conn->prepare("SELECT `$c` FROM tickets WHERE id = ?"); $s->execute([$tid]); return $s->fetchColumn();
};
$days = fn(?string $utc) => $utc === null ? null : (int)round((strtotime($utc . ' UTC') - time()) / 86400);
$newTicket = function () use ($conn, $tag, &$made): int {
    $open = (int)$conn->query("SELECT id FROM ticket_statuses WHERE is_closed = 0 AND is_active = 1 ORDER BY is_default DESC, id LIMIT 1")->fetchColumn();
    $conn->prepare("INSERT INTO tickets (ticket_number, subject, status_id, created_datetime) VALUES (?, ?, ?, UTC_TIMESTAMP())")
         ->execute([strtoupper($tag) . count($made['tickets']), "$tag ticket", $open]);
    return $made['tickets'][] = (int)$conn->lastInsertId();
};
$run = function (string $action, array $args, array $payload) {
    $m = new ReflectionMethod(WorkflowEngine::class, 'action_' . $action);
    $m->setAccessible(true);
    return $m->invoke(null, $args, $payload);
};

try {
    $open = (int)$conn->query("SELECT id FROM ticket_statuses WHERE is_closed = 0 AND is_active = 1 ORDER BY is_default DESC, id LIMIT 1")->fetchColumn();

    echo "\n1. A status that snoozes (#562)\n";
    if ($url !== '') {
        $session = 'zzrw' . bin2hex(random_bytes(6));
        file_put_contents("$sessDir/sess_$session", 'analyst_id|i:' . $admin . ';analyst_name|s:2:"zz";is_admin|i:1;csrf_token|s:64:"' . str_repeat('a', 64) . '";');
        $post = function (string $path, array $body) use ($url, $session): array {
            $ch = curl_init("$url/$path");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => 'PHPSESSID=' . $session, CURLOPT_TIMEOUT => 30,
                CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . str_repeat('a', 64)]]);
            return json_decode((string)curl_exec($ch), true) ?: [];
        };
        $r = $post('api/tickets/save_ticket_status.php', ['name' => "$tag Waiting", 'colour' => '#888888', 'display_order' => 999, 'is_active' => 1,
            'snooze_mode' => 'until_reply', 'snooze_max_days' => 3, 'wake_status_id' => $open]);
        $wait = (int)$conn->query("SELECT id FROM ticket_statuses WHERE name = " . $conn->quote("$tag Waiting"))->fetchColumn();
        if ($wait) $made['statuses'][] = $wait;
        $row = $conn->query("SELECT snooze_mode, snooze_max_days, wake_status_id FROM ticket_statuses WHERE id = $wait")->fetch(PDO::FETCH_ASSOC);
        ok('saved through save_ticket_status.php', ($r['success'] ?? false) && $row && $row['snooze_mode'] === 'until_reply' && (int)$row['snooze_max_days'] === 3 && (int)$row['wake_status_id'] === $open, [$r, $row]);
        $r = $post('api/tickets/save_ticket_status.php', ['name' => "$tag Closed", 'is_closed' => 1, 'display_order' => 999, 'is_active' => 1, 'snooze_mode' => 'until_reply', 'snooze_max_days' => 3]);
        $closed = (int)$conn->query("SELECT id FROM ticket_statuses WHERE name = " . $conn->quote("$tag Closed"))->fetchColumn();
        if ($closed) $made['statuses'][] = $closed;
        ok('a closed status never snoozes', $closed && $conn->query("SELECT snooze_mode FROM ticket_statuses WHERE id = $closed")->fetchColumn() === 'none');
        $r = $post('api/tickets/save_ticket_status.php', ['id' => $wait, 'name' => "$tag Waiting", 'colour' => '#888888', 'display_order' => 999, 'is_active' => 1]);
        ok('a save that leaves snooze_mode out keeps it', $conn->query("SELECT snooze_mode FROM ticket_statuses WHERE id = $wait")->fetchColumn() === 'until_reply');
    } else {
        echo "  SKIP  the endpoint checks (set FREEITSM_TEST_URL); making the status directly\n";
        $conn->prepare("INSERT INTO ticket_statuses (name, display_order, is_active, snooze_mode, snooze_max_days, wake_status_id) VALUES (?, 999, 1, 'until_reply', 3, ?)")->execute(["$tag Waiting", $open]);
        $wait = $made['statuses'][] = (int)$conn->lastInsertId();
    }
    $conn->prepare("INSERT INTO ticket_statuses (name, display_order, is_active, snooze_mode) VALUES (?, 999, 1, 'until_reply')")->execute(["$tag Forever"]);
    $forever = $made['statuses'][] = (int)$conn->lastInsertId();

    $t1 = $newTicket();
    TicketsService::updateTicket($conn, $ctx, $t1, ['status_id' => $wait], true);
    ok('moved into it: asleep for the limit (3 days)', $days($asleep($t1)) === 3, $asleep($t1));
    wakeSnoozedTicketOnCustomerReply($conn, $t1);
    ok('the requester replies: awake', $asleep($t1) === null);
    ok('...and moved to the chosen status', (int)$col($t1, 'status_id') === $open, $col($t1, 'status_id'));

    TicketsService::updateTicket($conn, $ctx, $t1, ['status_id' => $wait], true);
    ok('back into it: asleep again', $asleep($t1) !== null);
    TicketsService::updateTicket($conn, $ctx, $t1, ['status_id' => $open], true);
    ok('moved out of it: awake', $asleep($t1) === null);

    TicketsService::updateTicket($conn, $ctx, $t1, ['status_id' => $forever], true);
    ok('no limit: asleep until the reply (the snooze ceiling)', $days($asleep($t1)) > 700, $asleep($t1));
    wakeSnoozedTicketOnCustomerReply($conn, $t1);
    ok('no "move to": the reply wakes it and the status stays', $asleep($t1) === null && (int)$col($t1, 'status_id') === $forever);

    $t2 = $newTicket();
    $run('set_ticket_status', ['ticket_id' => (string)$t2, 'status_id' => (string)$wait], ['ticket' => ['id' => $t2]]);
    ok('the workflow "set status" action snoozes too', $days($asleep($t2)) === 3, $asleep($t2));

    echo "\n2. After a reply (#560)\n";
    $t3 = $newTicket();
    $setSetting(REPLY_TAKES_OWNERSHIP_KEY, '0');
    $setSetting(SEND_AND_WAIT_STATUS_KEY, '');
    $r = ticketAfterAnalystReply($conn, $t3, $admin, 'reply', 'email', true);
    ok('both off: nothing changes (today\'s behaviour)', !$r['owner_set'] && !$r['status_set'] && $col($t3, 'assigned_analyst_id') === null && (int)$col($t3, 'status_id') === $open, $r);
    $setSetting(REPLY_TAKES_OWNERSHIP_KEY, '1');
    $r = ticketAfterAnalystReply($conn, $t3, $admin, 'forward', 'email');
    ok('a forward does not take the ticket on', !$r['owner_set'] && $col($t3, 'assigned_analyst_id') === null);
    $r = ticketAfterAnalystReply($conn, $t3, $admin, 'reply', 'email');
    ok('a reply to an unassigned ticket assigns it to the replier', $r['owner_set'] && (int)$col($t3, 'assigned_analyst_id') === $admin, $r);
    $setSetting(SEND_AND_WAIT_STATUS_KEY, (string)$wait);
    $r = ticketAfterAnalystReply($conn, $t3, $admin, 'reply', 'email', false);
    ok('plain Send does not change the status', !$r['status_set'] && (int)$col($t3, 'status_id') === $open);
    $r = ticketAfterAnalystReply($conn, $t3, $admin, 'reply', 'whatsapp', true);
    ok('"Send and set to" moves it to the status in the setting', $r['status_set'] && (int)$col($t3, 'status_id') === $wait, $r);
    ok('...which snoozes it', $asleep($t3) !== null);
    if (!empty($made['statuses'][1])) {
        $setSetting(SEND_AND_WAIT_STATUS_KEY, (string)$made['statuses'][1]);   // the closed one
        ok('a closed status in the setting turns the button off', ticketReplySettings($conn)['send_and_wait_status_id'] === null);
    }

    echo "\n3. Workflows (#560)\n";
    $trig = WorkflowEngine::availableTriggers();
    ok('the trigger "An analyst replied to a ticket" is offered', isset($trig['ticket.analyst_replied']));
    $t4 = $newTicket();
    $run('assign_ticket_replier', ['ticket_id' => (string)$t4], ['ticket' => ['id' => $t4], 'analyst_id' => $admin]);
    ok('"the analyst who replied" assigns it', (int)$col($t4, 'assigned_analyst_id') === $admin);
    $failed = false;
    try { $run('assign_ticket_replier', ['ticket_id' => (string)$t4], ['ticket' => ['id' => $t4]]); } catch (Exception $e) { $failed = str_contains($e->getMessage(), 'An analyst replied'); }
    ok('...and refuses, saying why, when nobody replied', $failed);

    $conn->prepare("INSERT INTO teams (name, is_active) VALUES (?, 1)")->execute(["$tag team"]);
    $team = $made['teams'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO departments (name, is_active, display_order, default_team_id) VALUES (?, 1, 999, ?)")->execute(["$tag dept", $team]);
    $dept = $made['depts'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO departments (name, is_active, display_order) VALUES (?, 1, 999)")->execute(["$tag dept bare"]);
    $bare = $made['depts'][] = (int)$conn->lastInsertId();
    $conn->prepare('UPDATE tickets SET department_id = ? WHERE id = ?')->execute([$dept, $t4]);
    $run('assign_ticket_department_team', ['ticket_id' => (string)$t4], ['ticket' => ['id' => $t4]]);
    ok('"its department\'s default team" sets the team', (int)$col($t4, 'assigned_team_id') === $team, $col($t4, 'assigned_team_id'));
    $conn->prepare('UPDATE tickets SET department_id = ?, assigned_team_id = NULL WHERE id = ?')->execute([$bare, $t4]);
    $r = $run('assign_ticket_department_team', ['ticket_id' => (string)$t4], ['ticket' => ['id' => $t4]]);
    ok('...a department with none leaves the team alone, and says so', $col($t4, 'assigned_team_id') === null && isset($r['skipped']), $r);

    $t5 = $newTicket();
    $run('snooze_ticket', ['ticket_id' => (string)$t5, 'mode' => 'days', 'days' => '5'], ['ticket' => ['id' => $t5]]);
    ok('"Snooze ticket" for 5 days', $days($asleep($t5)) === 5, $asleep($t5));
    $run('snooze_ticket', ['ticket_id' => (string)$t5, 'mode' => 'until_reply', 'days' => ''], ['ticket' => ['id' => $t5]]);
    ok('"Snooze ticket" until the requester replies', $days($asleep($t5)) > 700, $asleep($t5));
} finally {
    if ($session) @unlink("$sessDir/sess_$session");
    foreach ($saved as $k => $v) {
        if ($v === null) $conn->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$k]);
        else $conn->prepare('UPDATE system_settings SET setting_value = ? WHERE setting_key = ?')->execute([$v, $k]);
    }
    $in = fn(array $ids) => implode(',', array_map('intval', $ids ?: [0]));
    $tk = $in($made['tickets']);
    $conn->exec("DELETE FROM ticket_audit WHERE ticket_id IN ($tk)");
    $conn->exec("DELETE FROM notifications WHERE entity_type = 'ticket' AND entity_id IN ($tk)");
    $conn->exec("DELETE FROM tickets WHERE id IN ($tk)");
    $conn->exec('DELETE FROM departments WHERE id IN (' . $in($made['depts']) . ')');
    $conn->exec('DELETE FROM teams WHERE id IN (' . $in($made['teams']) . ')');
    $conn->exec('DELETE FROM ticket_statuses WHERE id IN (' . $in($made['statuses']) . ')');
    $left = (int)$conn->query("SELECT COUNT(*) FROM tickets WHERE subject LIKE '$tag%'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM ticket_statuses WHERE name LIKE '$tag%'")->fetchColumn();
    ok('nothing left behind', $left === 0, $left);
}

echo "\n" . str_repeat('=', 70) . "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
