<?php
/**
 * API Endpoint: Get email details
 * Returns full email content for display in reading pane
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/phone_dial.php';   // the requester's Call links

header('Content-Type: application/json');

// Check if user is logged in
if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

// Reading an email on a ticket — everyday work. It had NO module check.
requireModuleAccessJson('tickets');

// Get email ID or ticket ID from request
$emailId = $_GET['id'] ?? null;
$ticketId = $_GET['ticket_id'] ?? null;

if (!$emailId && !$ticketId) {
    echo json_encode(['success' => false, 'error' => 'Email ID or Ticket ID required']);
    exit;
}

try {
    // Connect to database
    $conn = connectToDatabase();

    // ⚠️ NEVER name work_end_datetime / work_all_day unguarded here. They are new
    // (#1161), and on an install that has pulled the code but not yet run
    // Database Verification an unguarded reference does not degrade — it makes
    // OPENING ANY TICKET fail, which is the whole product. Same guard the inbox
    // list uses; a NULL end simply means "no duration recorded".
    require_once '../../includes/ticket_snooze.php';
    $schedCols = scheduleSchemaReady($conn)
        ? "t.work_end_datetime, t.work_all_day,"
        : "NULL AS work_end_datetime, 0 AS work_all_day,";
    // Normal / Confidential (discussion #62), guarded the same way.
    require_once '../../includes/ticket_sensitivity.php';
    $sensCol = ticketSensitivityReady($conn) ? "t.sensitivity," : "'normal' AS sensitivity,";
    require_once '../../includes/ticket_workspace.php';
    $workspaceCol = ticketWorkspaceReady($conn) ? 't.is_workspace,' : '0 AS is_workspace,';
    // GH #311: the ticket's location (its company's or a shared one).
    require_once '../../includes/record_locations.php';
    $locationCol = recordLocationReady($conn, 'tickets') ? 't.location_id,' : 'NULL AS location_id,';

    // Query full email details with ticket information
    $sql = "SELECT
                e.id,
                e.exchange_message_id,
                e.from_address,
                e.from_name,
                e.to_recipients,
                e.cc_recipients,
                e.received_datetime,
                e.body_preview,
                e.body_content,
                e.body_type,
                e.has_attachments,
                e.importance,
                e.is_read,
                t.id AS ticket_id,
                e.is_initial,
                e.direction,
                t.ticket_number,
                t.subject,
                ts.name AS status,
                tp.name AS priority,
                t.priority_id,
                t.department_id,
                t.ticket_type_id,
                -- Classification (#1540). Ids only: the reading pane resolves the
                -- names from the same list it renders the dropdowns from, so a
                -- joined name here would just be a second copy that could disagree.
                t.category_id,
                t.closure_category_id,
                t.resolution_code_id,
                t.assigned_team_id,
                $sensCol
                $workspaceCol
                $locationCol
                t.assigned_analyst_id,
                t.origin_id,
                t.first_time_fix,
                t.it_training_provided,
                t.owner_id,
                t.work_start_datetime,
                $schedCols
                t.tenant_id,
                t.user_id,
                u.email AS requester_email,
                u.display_name AS requester_name,   -- GH #308: shown when it is not the sender
                u.phone AS requester_phone,
                u.mobile AS requester_mobile,
                t.created_datetime as ticket_created,
                t.updated_datetime as ticket_updated,
                t.deleted_datetime
            __FROM_CLAUSE__
            LEFT JOIN ticket_statuses ts ON ts.id = t.status_id
            LEFT JOIN ticket_priorities tp ON tp.id = t.priority_id
            LEFT JOIN users u ON u.id = t.user_id
            WHERE ";

    // 🔴 THE TWO LOOKUPS NEED DIFFERENT JOINS, and conflating them is a trap.
    //
    // By EMAIL id, an email certainly exists and may be any message on the
    // thread, so the query is driven from `emails` exactly as it always was.
    // Restricting that side to `is_initial = 1` would break every reply.
    //
    // By TICKET id, the ticket is the thing that must exist and the email is
    // optional: a merge moves the emails to the surviving ticket, so a
    // merged-away or otherwise email-less ticket has none. This used to be
    // `FROM emails INNER JOIN tickets`, which meant such a ticket could not be
    // opened by ANY route - it was missing from the inbox list and unreachable
    // if you found it another way.
    if ($emailId) {
        $from = "FROM emails e
                 INNER JOIN tickets t ON t.id = e.ticket_id";
        $where = "e.id = ?";
        $param = $emailId;
    } else {
        $from = "FROM tickets t
                 LEFT JOIN emails e ON e.ticket_id = t.id AND e.is_initial = 1";
        $where = "t.id = ?";
        $param = $ticketId;
    }
    $sql = str_replace('__FROM_CLAUSE__', $from, $sql) . $where;

    $stmt = $conn->prepare($sql);
    $stmt->execute([$param]);
    $email = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$email) {
        echo json_encode(['success' => false, 'error' => 'Email not found']);
        exit;
    }

    // Multi-tenancy: don't reveal a ticket in a company this analyst can't access.
    if (!analystCanAccessTicket($conn, (int)$_SESSION['analyst_id'], (int)$email['ticket_id'])) {
        echo json_encode(['success' => false, 'error' => 'Email not found']);
        exit;
    }

    // Clean body_content of control characters and Unicode replacement characters
    if ($email['body_content']) {
        // Remove control characters (0x00-0x1F except tab, newline, carriage return, and 0x7F)
        $email['body_content'] = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $email['body_content']);
        // Remove Unicode replacement character (U+FFFD = 0xEF 0xBF 0xBD in UTF-8)
        $email['body_content'] = str_replace("\xEF\xBF\xBD", '', $email['body_content']);
    }

    // Format date for display
    if ($email['received_datetime']) {
        $email['received_datetime'] = date('Y-m-d\TH:i:s', strtotime($email['received_datetime']));
    }

    // Convert bit fields to boolean
    // The requester's numbers, each with its Call link - only when click-to-call
    // is on, so the reading pane is unchanged on an install without it.
    $dial = phoneDialTemplate($conn);
    // GH #311: shown as its full path - the reading pane loads the other choices when asked.
    $email['location_id']   = $email['location_id'] !== null ? (int)$email['location_id'] : null;
    $email['location_path'] = recordLocationPath($conn, $email['location_id'], $email['tenant_id'] !== null ? (int)$email['tenant_id'] : null);
    $email['requester_dial'] = [];
    foreach (['requester_phone', 'requester_mobile'] as $col) {
        $href = phoneDialHref($dial, $email[$col] ?? null);
        if ($href !== '') $email['requester_dial'][] = ['number' => (string)$email[$col], 'href' => $href];
    }
    unset($email['requester_phone'], $email['requester_mobile']);
    // Discussion #545: the requester's photo (app-root relative, small) when photos are shown,
    // they have one and this analyst may see them - null otherwise, and the pane draws none.
    $email['requester_photo'] = null;
    try {
        require_once '../../includes/person_photos.php';
        $reqId = (int)($email['user_id'] ?? 0);
        if ($reqId > 0 && personPhotosReady($conn)) {
            $pv = personPhotoVersions($conn, 'user', [$reqId]);
            if (isset($pv[$reqId]) && personPhotoCanSee($conn, (int)$_SESSION['analyst_id'], 'user', $reqId)) {
                $email['requester_photo'] = personPhotoUrl('user', $reqId, 32, $pv[$reqId]);
            }
        }
    } catch (Throwable $e) { $email['requester_photo'] = null; }
    $email['is_read'] = (bool)$email['is_read'];
    $email['has_attachments'] = (bool)$email['has_attachments'];
    $email['first_time_fix'] = $email['first_time_fix'] === null ? null : (bool)$email['first_time_fix'];
    $email['it_training_provided'] = $email['it_training_provided'] === null ? null : (bool)$email['it_training_provided'];

    // Multi-tenancy: the ticket's company, and a soft wrong-company suggestion. All of
    // this stays null on a single-company install (isMultiTenant false), so the reading
    // pane shows nothing extra at N=1.
    $email['tenant_id'] = $email['tenant_id'] !== null ? (int)$email['tenant_id'] : null;
    $email['company_name'] = null;
    $email['company_warning'] = null;
    if (isMultiTenant($conn)) {
        $effectiveTenant = $email['tenant_id'] ?? getDefaultTenantId($conn);
        $cur = getTenantById($conn, (int)$effectiveTenant);
        $email['company_name'] = $cur['name'] ?? null;

        // Where does the requester's address say this should go? If that's a real
        // company and differs from where the ticket currently sits, flag it (soft).
        $reqEmail = trim((string)($email['requester_email'] ?? ''));
        if ($reqEmail === '') {
            // Fall back to the inbound sender address if there's no linked user.
            $reqEmail = trim((string)($email['from_address'] ?? ''));
        }
        if ($reqEmail !== '') {
            $suggested = resolveTenantIdForAddress($conn, $reqEmail);
            if ($suggested !== null && (int)$suggested !== (int)$effectiveTenant) {
                $sug = getTenantById($conn, (int)$suggested);
                // GH #228: expected, not wrong - the ticket's company supports
                // the requester's with "Don't warn" ticked (System -> Companies).
                require_once '../../includes/tenant_support.php';
                if ($sug && tenantSupportQuietWarning($conn, (int)$effectiveTenant, (int)$suggested)) $sug = null;
                // ...or an analyst already pressed Dismiss on this suggestion.
                if ($sug) {
                    try {
                        $dq = $conn->prepare('SELECT company_warning_dismissed_tenant_id FROM tickets WHERE id = ?');
                        $dq->execute([(int)$email['ticket_id']]);
                        if ((int)$dq->fetchColumn() === (int)$suggested) $sug = null;
                    } catch (Throwable $e) { /* before Database Verification: never dismissed */ }
                }
                if ($sug) {
                    $email['company_warning'] = [
                        'suggested_id'   => (int)$suggested,
                        'suggested_name' => $sug['name'],
                        'requester'      => $reqEmail,
                    ];
                }
            }
        }
    }

    // Mark email as read if not already.
    // ⚠️ Use $email['id'], NOT $emailId: when the lookup was by ticket_id,
    // $emailId is null and "WHERE id = NULL" silently updates nothing.
    if (!$email['is_read'] && !empty($email['id'])) {
        $updateSql = "UPDATE emails SET is_read = 1 WHERE id = ?";
        $updateStmt = $conn->prepare($updateSql);
        $updateStmt->execute([(int)$email['id']]);
    }

    // Problem Management: problems this incident is linked to (badge + link in the
    // reading pane, and a known error's workaround under it). Degrades to [] if the
    // module's tables aren't present yet.
    $email['problems'] = [];
    if (moduleIsEnabled($conn, 'problems')) try {   // GH #217: none while Problems is switched off
        // GH #650: priority, owner and whether the status is closed, for the workspace's grouped
        // Links view (open problems first). The plain query is kept as the fallback.
        try {
            $pq = $conn->prepare(
                "SELECT p.id, p.problem_number, p.title, ps.name AS status, p.is_known_error, p.workaround,
                        ps.is_closed AS status_is_closed, pp.name AS priority, pa.full_name AS assigned_name
                 FROM problem_tickets pt
                 JOIN problems p ON p.id = pt.problem_id
                 LEFT JOIN problem_statuses ps ON ps.id = p.status_id
                 LEFT JOIN problem_priorities pp ON pp.id = p.priority_id
                 LEFT JOIN analysts pa ON pa.id = p.assigned_analyst_id
                 WHERE pt.ticket_id = ? ORDER BY p.created_datetime DESC"
            );
            $pq->execute([(int) $email['ticket_id']]);
        } catch (PDOException $e) {
            $pq = $conn->prepare(
                "SELECT p.id, p.problem_number, p.title, ps.name AS status, p.is_known_error, p.workaround
                 FROM problem_tickets pt
                 JOIN problems p ON p.id = pt.problem_id
                 LEFT JOIN problem_statuses ps ON ps.id = p.status_id
                 WHERE pt.ticket_id = ? ORDER BY p.created_datetime DESC"
            );
            $pq->execute([(int) $email['ticket_id']]);
        }
        $email['problems'] = $pq->fetchAll(PDO::FETCH_ASSOC);
        // GH #654: the change RECORDED as each problem's fix (change_relations, related_type
        // 'problem'), with its status, for the Work tab's "Everything to do" view - "Linked fix
        // · Failed". Only a recorded link: nothing is inferred. One query for all of them.
        if ($email['problems'] && moduleIsEnabled($conn, 'changes')) {
            $ids = array_map(fn($p) => (int)$p['id'], $email['problems']);
            $byProblem = [];
            try {
                $lq = $conn->prepare(
                    "SELECT cr.related_id AS problem_id, c.id, c.title, cs.name AS status, cs.is_closed AS status_is_closed
                     FROM change_relations cr
                     JOIN changes c ON c.id = cr.change_id
                     LEFT JOIN change_statuses cs ON cs.id = c.status_id
                     WHERE cr.related_type = 'problem' AND cr.related_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")
                     ORDER BY c.id"
                );
                $lq->execute($ids);
                foreach ($lq->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $byProblem[(int)$r['problem_id']][] = ['id' => (int)$r['id'], 'title' => $r['title'], 'status' => $r['status'],
                                                          'status_is_closed' => (int)$r['status_is_closed']];
                }
            } catch (Exception $e) { /* change tables not present yet */ }
            foreach ($email['problems'] as &$p) { $p['linked_changes'] = $byProblem[(int)$p['id']] ?? []; }
            unset($p);
        }
    } catch (Exception $e) { /* module not installed yet */ }

    // GH #653: the service interruption summary - whether this type records it, and the
    // durations - so the Time and SLA section only loads where there is something to show,
    // and the Work tab's "Everything to do" can say whether the service is still down.
    // The ticket itself was access-checked above.
    try {
        require_once '../../includes/services/ticket_service_interruption.php';
        if (TicketServiceInterruption::ready($conn) && !empty($email['ticket_id'])) {
            $siIntervals = TicketServiceInterruption::intervals($conn, (int)$email['ticket_id']);
            $email['service_interruption'] = TicketServiceInterruption::summarise($siIntervals) + [
                'enabled' => TicketServiceInterruption::typeRecords($conn, isset($email['ticket_type_id']) ? (int)$email['ticket_type_id'] : null),
                'latest'  => $siIntervals ? end($siIntervals)['milestones'] : null,
            ];
        }
    } catch (Throwable $e) { /* shown as not recorded */ }

    // Change Management: changes this incident is linked to (badge + link in the
    // reading pane). Degrades to [] if the module's tables aren't present yet.
    // change_number is derived (CHG-####) from the id, so only id/title/status here.
    $email['changes'] = [];
    if (moduleIsEnabled($conn, 'changes')) try {   // GH #217: none while Changes is switched off
        // GH #650: type, priority, owner, risk and when the work is planned, for the workspace's
        // grouped Links view. The plain query is kept as the fallback for an install whose risk
        // columns Database Verification has not added yet.
        try {
            $cq = $conn->prepare(
                "SELECT c.id, c.title, cs.name AS status, cs.is_closed AS status_is_closed,
                        ct2.name AS type_name, cp.name AS priority, ca.full_name AS assigned_name,
                        c.risk_level, c.risk_score, c.work_start_datetime
                 FROM change_tickets ct
                 JOIN changes c ON c.id = ct.change_id
                 LEFT JOIN change_statuses cs ON cs.id = c.status_id
                 LEFT JOIN change_types ct2 ON ct2.id = c.change_type_id
                 LEFT JOIN change_priorities cp ON cp.id = c.priority_id
                 LEFT JOIN analysts ca ON ca.id = c.assigned_to_id
                 WHERE ct.ticket_id = ? ORDER BY c.created_datetime DESC"
            );
            $cq->execute([(int) $email['ticket_id']]);
        } catch (PDOException $e) {
            $cq = $conn->prepare(
                "SELECT c.id, c.title, cs.name AS status
                 FROM change_tickets ct
                 JOIN changes c ON c.id = ct.change_id
                 LEFT JOIN change_statuses cs ON cs.id = c.status_id
                 WHERE ct.ticket_id = ? ORDER BY c.created_datetime DESC"
            );
            $cq->execute([(int) $email['ticket_id']]);
        }
        $email['changes'] = $cq->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) { /* module not installed yet */ }

    // Ticket-to-ticket links (parent / children / duplicates / related), grouped
    // from this ticket's perspective. Degrades to empty if the table is absent.
    $email['linked_tickets'] = ['parent' => null, 'children' => [], 'duplicate_of' => null, 'duplicates' => [], 'related' => []];
    try {
        require_once '../../includes/ticket_links.php';
        $email['linked_tickets'] = ticketLinksFor($conn, (int) $email['ticket_id']);
    } catch (Exception $e) { /* table not present yet */ }

    // GH #316: the Starters & leavers case that raised this ticket - for analysts who can use
    // that module (a pill in the Links strip). Empty before Database Verification.
    $email['jml_case'] = null;
    if (analystCanAccessModule($conn, (int)$_SESSION['analyst_id'], 'starters')) try {
        $jq = $conn->prepare("SELECT c.id, c.kind, c.person_name, c.effective_date FROM jml_case_tickets ct JOIN jml_cases c ON c.id = ct.case_id WHERE ct.ticket_id = ? LIMIT 1");
        $jq->execute([(int)$email['ticket_id']]);
        if ($jc = $jq->fetch(PDO::FETCH_ASSOC)) { $jc['id'] = (int)$jc['id']; $email['jml_case'] = $jc; }
    } catch (Throwable $e) { /* table not present yet */ }

    // GH #426: the request (form submission) that raised this ticket - a pill in the
    // Links strip. Its answers are already in the ticket; the pill keeps the way back.
    // Opening it needs Forms, so the link is sent only to analysts who have it.
    $email['source_request'] = null;
    try {
        $sq = $conn->prepare("SELECT s.id, f.title AS form_title FROM form_submissions s JOIN forms f ON f.id = s.form_id
                               WHERE s.ticket_id = ? ORDER BY s.id LIMIT 1");
        $sq->execute([(int)$email['ticket_id']]);
        if ($sr = $sq->fetch(PDO::FETCH_ASSOC)) {
            require_once '../../includes/entity_links.php';
            $email['source_request'] = [
                'id'         => (int)$sr['id'],
                'form_title' => (string)$sr['form_title'],
                'url'        => analystCanAccessModule($conn, (int)$_SESSION['analyst_id'], 'forms') ? BASE_URL . entityLink('form_submission', (int)$sr['id']) : null,
            ];
        }
    } catch (Throwable $e) { /* forms tables not present */ }

    // External issue trackers (#950). Issues this ticket has been escalated to,
    // with the status cached at the last poll. Degrades to an empty list on an
    // install that has not run Database Verification, so "not set up" looks like
    // "not linked" rather than an error in the middle of the ticket view.
    //
    // ⚠️ No credentials here, and no live call to the tracker: rendering a ticket
    // must never wait on somebody else's API being up. The status shown is
    // whatever the poll last recorded.
    $email['tracker_links'] = [];
    try {
        require_once '../../includes/integrations/integrations.php';
        foreach (integrationsLinksFor($conn, 'ticket', (int) $email['ticket_id']) as $l) {
            $email['tracker_links'][] = [
                'id'              => (int) $l['id'],
                'provider'        => $l['provider'],
                'connection_name' => $l['connection_name'],
                'external_key'    => $l['external_key'],
                'external_url'    => $l['external_url'],
                'status_name'     => $l['status_name'],
                'status_category' => $l['status_category'],
                'assignee_name'   => $l['assignee_name'],
                'synced'          => $l['last_synced_datetime'],
            ];
        }
    } catch (Exception $e) { /* tables not present yet */ }

    // Merge state, both directions. `merged_away` is what drives the banner telling
    // an analyst that this ticket is a redirect and where it points — the answer to
    // "whatever happened to ABC?". `merged_in` lists what was folded INTO this one,
    // so the surviving ticket can show which references it now answers for.
    $email['merged_away'] = null;
    $email['merged_in']   = [];
    try {
        require_once '../../includes/ticket_merge.php';
        $email['merged_away'] = mergedAwayInfo($conn, (int) $email['ticket_id']);

        $ms = $conn->prepare(
            "SELECT source_ticket_id, source_ticket_number, merged_datetime
               FROM ticket_merges WHERE target_ticket_id = ? ORDER BY id"
        );
        $ms->execute([(int) $email['ticket_id']]);
        $email['merged_in'] = $ms->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) { /* pre-upgrade install */ }

    // Split state, both directions: what was split OUT of this ticket, and whether
    // this ticket was itself split off another one.
    $email['split_out']  = [];
    $email['split_from'] = null;
    try {
        require_once '../../includes/ticket_split.php';
        $si = splitInfoFor($conn, (int) $email['ticket_id']);
        $email['split_out']  = $si['split_out'];
        $email['split_from'] = $si['split_from'];
    } catch (Exception $e) { /* pre-upgrade install */ }

    // Snooze state (#933). Null unless the ticket is asleep RIGHT NOW — the helper
    // tests snoozed_until > UTC_TIMESTAMP(), so an expired snooze produces no
    // banner without anything having had to clear the columns.
    $email['snooze'] = null;
    try {
        require_once '../../includes/ticket_snooze.php';
        $email['snooze'] = snoozeStateFor($conn, (int) $email['ticket_id']);
    } catch (Exception $e) { /* pre-upgrade install */ }

    // Screen recordings attached to the ticket
    $recordings = [];
    try {
        $recStmt = $conn->prepare(
            "SELECT id, original_filename, content_type, file_size, duration_seconds, has_audio, created_at
             FROM ticket_recordings WHERE ticket_id = ? ORDER BY created_at ASC"
        );
        $recStmt->execute([(int)$email['ticket_id']]);
        $recordings = $recStmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        // Table may not exist on installs that haven't run db_verify yet
    }

    // Record the view (discussion #62, step 2) - after every check above has
    // passed, so a refused request is never counted as someone having looked.
    // One row per analyst per day; it cannot fail the request.
    require_once '../../includes/ticket_views.php';
    ticketViewRecord($conn, (int)$email['ticket_id'], 'analyst', (int)$_SESSION['analyst_id']);

    echo json_encode([
        'success' => true,
        'email' => $email,
        'recordings' => $recordings
    ]);

} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}

?>
