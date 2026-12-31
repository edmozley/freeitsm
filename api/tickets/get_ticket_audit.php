<?php
/**
 * API Endpoint: Get ticket audit history
 * Returns all audit entries for a ticket
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tenancy.php';

header('Content-Type: application/json');

// Check if user is logged in
if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('tickets');

$ticketId = $_GET['ticket_id'] ?? null;

if (!$ticketId) {
    echo json_encode(['success' => false, 'error' => 'Ticket ID required']);
    exit;
}

try {
    $conn = connectToDatabase();

    // Multi-tenancy: don't reveal a ticket in a company this analyst can't access.
    if (!analystCanAccessTicket($conn, (int)$_SESSION['analyst_id'], $ticketId)) {
        echo json_encode(['success' => false, 'error' => 'Ticket not found']);
        exit;
    }

    require_once '../../includes/services/tickets.php';
    $withDetail = TicketsService::auditDetailReady($conn);   // GH #430: who, when it was not a person; and the facts
    $sql = "SELECT
                ta.id,
                ta.ticket_id,
                ta.field_name,
                ta.old_value,
                ta.new_value,
                ta.created_datetime,
                ta.analyst_id,
                a.full_name as analyst_name" . ($withDetail ? ", ta.actor_kind, ta.actor_name, ta.detail_json" : "") . "
            FROM ticket_audit ta
            LEFT JOIN analysts a ON ta.analyst_id = a.id
            WHERE ta.ticket_id = ?
            ORDER BY ta.created_datetime DESC";

    $stmt = $conn->prepare($sql);
    $stmt->execute([$ticketId]);
    $audit = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Say WHICH case an unresolved author is, rather than leaving the browser to
    // print "Unknown" — the same three-way split `get_notes.php` already makes,
    // and for the same reason: "Unknown" says *we do not know* when the truth is
    // *we did not look*, and it hides the thing worth knowing.
    //
    //   analyst — a real person, resolved by the LEFT JOIN
    //   system  — analyst_id IS NULL: the workflow engine wrote it (GH #120).
    //             `add_ticket_note` sets NULL deliberately to mark an entry as
    //             automation rather than a person
    //   former  — a real analyst_id with no row left. Deleting an analyst is a
    //             hard DELETE that reassigns nothing, so this is the normal
    //             state of every entry someone made before they left
    //
    // The label itself is resolved in the browser, which is where the
    // translations live; this endpoint only says which case it is.
    foreach ($audit as &$row) {
        if ($row['analyst_name']) {
            $row['author_kind'] = 'analyst';
        } elseif ($row['analyst_id'] === null) {
            $row['author_kind'] = 'system';
        } else {
            $row['author_kind'] = 'former';
        }
    }
    unset($row);

    // GH #430: the facts a line carries (a time entry's id, minutes, work date), decoded.
    $loggedEntries = [];
    foreach ($audit as &$row) {
        $row['detail'] = !empty($row['detail_json']) ? (json_decode($row['detail_json'], true) ?: []) : [];
        unset($row['detail_json']);
        if ($row['field_name'] === 'Time logged' && !empty($row['detail']['entry_id'])) $loggedEntries[(int)$row['detail']['entry_id']] = true;
        // A workflow or an API key that did it, named - not "System".
        if (empty($row['analyst_name']) && !empty($row['actor_name'])) {
            $row['analyst_name'] = $row['actor_name'];
            $row['author_kind'] = in_array($row['actor_kind'] ?? '', ['workflow', 'api'], true) ? $row['actor_kind'] : $row['author_kind'];
        }
    }
    unset($row);

    // GH #430: read in, not copied - notes and time entries already have a time and an
    // author. A note is one line naming its kind, never its text (that stays in Notes).
    // A time entry logged before its "Time logged" line was kept is read from the entry
    // AS IT IS NOW, and says so: an earlier edit to it was never recorded and none is invented.
    // Visibility: everything here is on a ticket the analyst may already open (checked above).
    $n = $conn->prepare("SELECT tn.id, tn.created_datetime, tn.analyst_id, tn.is_internal, a.full_name
                           FROM ticket_notes tn LEFT JOIN analysts a ON a.id = tn.analyst_id WHERE tn.ticket_id = ?");
    $n->execute([(int)$ticketId]);
    foreach ($n->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $audit[] = ['id' => 'n' . $r['id'], 'ticket_id' => (int)$ticketId, 'field_name' => 'Note added', 'old_value' => null,
                    'new_value' => (int)$r['is_internal'] === 1 ? 'internal' : 'shared', 'created_datetime' => $r['created_datetime'],
                    'analyst_id' => $r['analyst_id'] !== null ? (int)$r['analyst_id'] : null, 'analyst_name' => $r['full_name'],
                    'author_kind' => $r['full_name'] ? 'analyst' : ($r['analyst_id'] === null ? 'system' : 'former'),
                    'detail' => ['note_id' => (int)$r['id'], 'internal' => (int)$r['is_internal'] === 1], 'read_in' => true];
    }
    try {
        $t = $conn->prepare("SELECT te.id, te.created_datetime, te.entry_datetime, te.time_spent_minutes, te.analyst_id, a.full_name
                               FROM ticket_time_entries te LEFT JOIN analysts a ON a.id = te.analyst_id
                              WHERE te.ticket_id = ? AND te.is_active = 1");
        $t->execute([(int)$ticketId]);
        foreach ($t->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($loggedEntries[(int)$r['id']])) continue;   // its own line already says it
            $audit[] = ['id' => 't' . $r['id'], 'ticket_id' => (int)$ticketId, 'field_name' => 'Time logged', 'old_value' => null,
                        'new_value' => (int)$r['time_spent_minutes'] . ' min, ' . substr((string)$r['entry_datetime'], 0, 10),
                        'created_datetime' => $r['created_datetime'] ?: $r['entry_datetime'],
                        'analyst_id' => (int)$r['analyst_id'], 'analyst_name' => $r['full_name'], 'author_kind' => $r['full_name'] ? 'analyst' : 'former',
                        'detail' => ['entry_id' => (int)$r['id'], 'minutes' => (int)$r['time_spent_minutes'],
                                     'work_date' => substr((string)$r['entry_datetime'], 0, 10), 'as_now' => true], 'read_in' => true];
        }
    } catch (Throwable $e) { /* no time tracking table */ }

    // Views (discussion #62, step 2), merged into the same newest-first list so
    // the Audit window - desktop and phone both read this endpoint - shows them
    // without a change of its own. Service-desk views appear here and only here;
    // the requester is shown managers' views alone (see includes/ticket_views.php).
    require_once '../../includes/ticket_views.php';
    $views = ticketViewsAsAuditRows($conn, (int)$ticketId);
    if ($views) $audit = array_merge($audit, $views);
    usort($audit, function ($a, $b) {
        return strcmp((string)$b['created_datetime'], (string)$a['created_datetime']);
    });
    // GH #430: which filter each line belongs to - the timeline's chips are built from these.
    // Case ignored: older rows (and demo data) wrote some field names in lower case.
    $cat = function (string $f): string {
        $f = strtolower($f);
        if (in_array($f, ['status', 'trash', 'ticket created'], true)) return 'status';
        if (in_array($f, ['owner', 'team', 'workspace'], true)) return 'assignment';
        if (in_array($f, ['priority', 'sensitivity'], true)) return 'priority';
        if (str_starts_with($f, 'time ') || $f === 'service interruption') return 'time';   // GH #653: on Time and SLA
        if (in_array($f, ['note added', 'note edited', 'note deleted'], true)) return 'notes';   // GH #626
        if ($f === 'viewed') return 'views';
        if (in_array($f, ['reply sent', 'email sent', 'reply edited', 'reply deleted'], true)) return 'replies';
        if (in_array($f, ['subject', 'requester'], true)) return 'details';
        return 'classification';
    };
    foreach ($audit as &$row) { $row['category'] = $cat((string)$row['field_name']); if (!isset($row['detail'])) $row['detail'] = []; }
    unset($row);

    echo json_encode([
        'success' => true,
        'audit' => $audit
    ]);

} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}

?>
