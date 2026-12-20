<?php
/**
 * "A ticket has waited a number of days" - the time-based trigger `ticket.waiting` (GH #504).
 *
 * Built for reminders: a ticket in Awaiting Response gets a reminder to its requester after
 * 3 days, another after 7, and is closed with a message after 14. Each step is an ordinary
 * workflow on this trigger, with the conditions Status = Awaiting Response and
 * Waiting · Days = 3 (or 7, or 14).
 *
 * WHAT "WAITING" COUNTS FROM - the later of:
 *   - the moment the ticket entered its current status (tickets.status_changed_datetime;
 *     for a ticket last changed before that column existed, its last Status audit row,
 *     else when it was created), and
 *   - the last message a PERSON wrote on it: the requester (an email or a portal reply, not
 *     an out-of-office) or an analyst (emails.sent_by_analyst_id).
 * So a requester who answers, or an analyst who writes again, starts the wait again - and
 * FreeITSM's own messages (acknowledgements, these reminders) do NOT, or the second reminder
 * could never come. Whole days of 24 hours, so it is the same in every time zone.
 *
 * WHICH DAYS FIRE. Nothing is configured twice: the days are read from the workflows
 * themselves - every Waiting · Days condition on an active ticket.waiting workflow
 * ("equals 3" -> 3, "is greater than 3" -> 4, "is one of 3, 7" -> 3 and 7). Each day fires
 * ONCE per ticket per wait, through workflowEmitOnce(): entity ticket:<id>:waiting:<days>,
 * fingerprint = when the wait started, so a new status or a new message re-arms every step.
 *
 * CATCH-UP. A ticket that has passed several steps at once - the workflows were just switched
 * on, or the scheduled job was not running - gets only the LATEST step it has reached, and the
 * earlier ones are recorded as done without firing. A ticket waiting 20 days is closed with
 * its closing message, not sent two reminders in the same minute first.
 *
 * Closed and deleted tickets are never looked at.
 *
 * @wiki Workflows
 */

require_once __DIR__ . '/workflow_scheduled.php';
require_once __DIR__ . '/ticket_status_since.php';
require_once __DIR__ . '/timezone.php';   // fmt_datetime() for {{waiting.since}} (GH #581)

/** The trigger key. */
const TICKET_WAITING_EVENT = 'ticket.waiting';

/** The condition field the days are read from. */
const TICKET_WAITING_FIELD = 'waiting.days';

/**
 * The days that fire: every Waiting · Days value on an active ticket.waiting workflow,
 * smallest first. Branch conditions count too - they are found anywhere in the JSON.
 */
function ticketWaitingThresholds(PDO $conn): array
{
    $st = $conn->prepare("SELECT conditions, actions FROM workflows WHERE trigger_event = ? AND is_active = 1");
    $st->execute([TICKET_WAITING_EVENT]);
    $days = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $wf) {
        foreach (['conditions', 'actions'] as $col) {
            $j = json_decode((string)($wf[$col] ?? ''), true);
            if (is_array($j)) ticketWaitingCollect($j, $days);
        }
    }
    $days = array_values(array_unique(array_filter($days, fn($d) => $d >= 1 && $d <= 3650)));
    sort($days);
    return $days;
}

/** Walks decoded workflow JSON for Waiting · Days conditions and adds the days they name. */
function ticketWaitingCollect(array $node, array &$days): void
{
    if (($node['field'] ?? null) === TICKET_WAITING_FIELD) {
        $op = (string)($node['op'] ?? 'equals');
        $vals = $node['value'] ?? null;
        $vals = is_array($vals) ? $vals : preg_split('/\s*,\s*/', (string)$vals, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($vals as $v) {
            if (!is_numeric($v)) continue;
            $n = (int)$v;
            if ($op === 'equals' || $op === 'in') $days[] = $n;
            elseif ($op === 'gt')                 $days[] = $n + 1;
            // lt / not_equals / not_in name no day of their own - nothing to fire on.
        }
    }
    foreach ($node as $child) {
        if (is_array($child)) ticketWaitingCollect($child, $days);
    }
}

/**
 * SQL for when a ticket's wait started (alias t = tickets). See the file header.
 */
function ticketWaitingSinceSql(PDO $conn): string
{
    $statusSince = ticketStatusSinceReady($conn)
        ? "COALESCE(t.status_changed_datetime,
                    (SELECT MAX(a.created_datetime) FROM ticket_audit a WHERE a.ticket_id = t.id AND a.field_name = 'Status'),
                    t.created_datetime)"
        : "COALESCE((SELECT MAX(a.created_datetime) FROM ticket_audit a WHERE a.ticket_id = t.id AND a.field_name = 'Status'),
                    t.created_datetime)";
    $lastHuman = "(SELECT MAX(e.received_datetime) FROM emails e
                    WHERE e.ticket_id = t.id
                      AND ((e.direction IN ('Inbound', 'Portal') AND COALESCE(e.is_auto_reply, 0) = 0)
                           OR e.sent_by_analyst_id IS NOT NULL))";
    return "GREATEST({$statusSince}, COALESCE({$lastHuman}, '1970-01-01'))";
}

/**
 * Finds open tickets that have reached a waiting step and fires `ticket.waiting` once for each.
 * Returns how many fired.
 */
function workflowEmitTicketsWaiting(PDO $conn): int
{
    $steps = ticketWaitingThresholds($conn);
    if (!$steps) return 0;   // nobody listening, or no workflow names a day

    require_once __DIR__ . '/services/tickets.php';
    $since = ticketWaitingSinceSql($conn);
    $rows = $conn->prepare(
        "SELECT w.id, w.since, TIMESTAMPDIFF(DAY, w.since, UTC_TIMESTAMP()) AS days
           FROM (SELECT t.id, {$since} AS since
                   FROM tickets t
                   JOIN ticket_statuses s ON s.id = t.status_id
                  WHERE s.is_closed = 0 AND t.deleted_datetime IS NULL) w
          WHERE w.since <= UTC_TIMESTAMP() - INTERVAL ? DAY"
    );
    $rows->execute([$steps[0]]);

    $fired = 0;
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $days = (int)$r['days'];
        $reached = array_values(array_filter($steps, fn($d) => $d <= $days));
        if (!$reached) continue;
        $latest = end($reached);
        $id = (int)$r['id'];
        $fp = (string)$r['since'];
        // Catch-up: the earlier steps are recorded as done, without firing (see the header).
        foreach ($reached as $d) {
            if ($d === $latest) continue;
            ticketWaitingMarkDone($conn, $id, $d, $fp);
        }
        $ticket = TicketsService::workflowPayload($conn, $id);
        $fired += workflowEmitOnce($conn, TICKET_WAITING_EVENT, "ticket:{$id}:waiting:{$latest}", $fp, [
            'ticket'  => $ticket,
            'waiting' => [
                'days'   => $latest,   // the step - what a Waiting · Days condition tests
                'actual' => $days,     // how long it has really waited (more than days after a catch-up)
                // GH #581: {{waiting.since}} goes into emails, so it is the install's date and time
                // format in its time zone ("17 Dec 2026 08:55"), as {{last_message.sent}} is.
                // TRAP: format the PAYLOAD only, never $fp. $fp is the raw UTC value (GREATEST() of a
                // DATETIME and a text default gives "2026-12-17 07:55:42.000000") and it is also the
                // once-per-wait fingerprint above - change it and every step already sent fires again.
                'since'  => fmt_datetime($fp),
            ],
        ]) ? 1 : 0;
    }
    return $fired;
}

/** Records one step as already done for this wait, without firing it. */
function ticketWaitingMarkDone(PDO $conn, int $ticketId, int $days, string $fingerprint): void
{
    $conn->prepare(
        "INSERT IGNORE INTO workflow_scheduled_emissions (trigger_event, entity_key, fingerprint, emitted_datetime)
         VALUES (?, ?, ?, UTC_TIMESTAMP())"
    )->execute([TICKET_WAITING_EVENT, "ticket:{$ticketId}:waiting:{$days}", $fingerprint]);
}
