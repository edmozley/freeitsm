<?php
/**
 * API: Create Ticket from Self-Service Portal
 * POST - Creates a new ticket for the logged-in user
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/safe_errors.php';   // only a ServiceError's own words are shown
require_once '../../includes/ticket_numbering.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/html_sanitise.php';
require_once '../../includes/ticket_recordings.php';
require_once '../../includes/uploads.php';   // uploadStoreBytes() — see F1
require_once '../../includes/service_context.php';
require_once '../../includes/services/ticket_fields.php';   // custom fields (#179)
require_once '../../includes/self_service_ticket_types.php';
require_once '../../includes/ticket_priorities.php';

header('Content-Type: application/json');

if (!isset($_SESSION['ss_user_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

$userId = (int)$_SESSION['ss_user_id'];
$input = json_decode(file_get_contents('php://input'), true);

$subject = trim($input['subject'] ?? '');
$description = trim($input['description'] ?? '');
$wantedPriorityId   = !empty($input['priority_id']) ? (int)$input['priority_id'] : null;
$wantedPriorityName = trim((string)($input['priority'] ?? ''));   // a form loaded before priorities were sent by id
$mailboxId = !empty($input['mailbox_id']) ? (int)$input['mailbox_id'] : null;
// The requester's own "Confidential" tick (discussion #62). They can only ever
// raise a ticket's sensitivity, never lower one - see includes/ticket_sensitivity.php.
$wantsConfidential = !empty($input['confidential']);
$inputAttachments = $input['attachments'] ?? [];
$recordingIds = array_values(array_filter(array_map('intval', $input['recording_ids'] ?? [])));
// GH #228: the "Raise with" company. Re-checked below - honoured only if offered.
$wantedTenant = !empty($input['tenant_id']) ? (int)$input['tenant_id'] : null;

if (empty($subject)) {
    echo json_encode(['success' => false, 'error' => 'Subject is required']);
    exit;
}

try {
    $conn = connectToDatabase();

    // Refuse the Confidential tick rather than drop it (discussion #62): before
    // Database Verification it cannot be stored, and a requester who ticked it
    // must never end up with a ticket they believe is confidential and is not.
    require_once '../../includes/ticket_sensitivity.php';
    if ($wantsConfidential && !ticketSensitivityReady($conn)) {
        echo json_encode(['success' => false, 'error' => 'Confidential tickets are not available on this service desk yet. Please untick it, or contact the service desk directly.']);
        exit;
    }

    $conn->beginTransaction();

    // Get user details
    $userStmt = $conn->prepare("SELECT email, username, display_name, tenant_id FROM users WHERE id = ?");
    $userStmt->execute([$userId]);
    $user = $userStmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        throw new ServiceError('not_found', 'not_found', 'User not found');
    }

    // NULL, not '': a directory requester with no mailbox genuinely has no
    // address, and '' would look like an address everywhere downstream while
    // being useless to reply to. The name carries the identity for these people,
    // so it must never fall through to a blank.
    $fromEmail = ($user['email'] !== null && $user['email'] !== '') ? $user['email'] : null;
    $fromName  = $user['display_name'] ?: ($user['username'] ?: ($fromEmail ?: ('#' . $userId)));

    // Which company does this ticket belong to? The portal has no mailbox and no
    // sender to route on, so the answer is simply whose account raised it. A user
    // with no company on file falls to NULL = triage, exactly as an email from an
    // unrecognised domain does; a single-company install always gets Default so
    // portal tickets aren't shaped differently from every other intake path.
    // GH #228: or a company that supports theirs from the portal, if they chose
    // one under "Raise with" - selfServiceTicketTenant() re-checks it, and an id
    // they were not offered falls back to their own company.
    $ticketTenantId = selfServiceTicketTenant($conn, $userId, $wantedTenant);

    // The priority, among the ones this company's tickets can have (#40, #320): chosen by id, or by name from an older form.
    // Anything else - another company's, one it hides, an inactive one - gets the company's default.
    $priorityId = null;
    foreach (ticketPrioritiesFor($conn, $ticketTenantId) as $p) {
        if ($wantedPriorityId !== null ? $p['id'] === $wantedPriorityId : strcasecmp($p['name'], $wantedPriorityName) === 0) {
            $priorityId = $p['id'];
            break;
        }
    }
    $priorityId ??= ticketPriorityDefaultId($conn, $ticketTenantId);

    // The mailbox (GH #172). ⚠️ RE-CHECKED HERE, like the category below: the
    // dropdown only offers this user's company's mailboxes and shared ones, but
    // a hand-posted id could otherwise pick another company's mailbox - and the
    // ticket would then be answered from that company's address. One not offered
    // is dropped, so the ticket is still raised and an analyst picks a mailbox.
    if ($mailboxId !== null) {
        require_once '../../includes/self_service_mailboxes.php';
        if (!isset(selfServiceMailboxes($conn, $userId, $wantedTenant)[$mailboxId])) {
            $mailboxId = null;
        }
    }

    // The ticket type and the custom fields the requester was asked (#179).
    // ⚠️ RE-CHECKED HERE, like the mailbox and the category: a type is accepted
    // only if it is one this requester's company offers, and only the fields
    // marked "Ask the requester" may be answered - a hand-posted key for an
    // analyst-only field is refused, not quietly stored.
    $ticketTypeId = null;
    if (!empty($input['ticket_type_id'])) {
        $wantedType = (int)$input['ticket_type_id'];
        if (isset(selfServiceTicketTypes($conn, $ticketTenantId)[$wantedType])) {
            $ticketTypeId = $wantedType;
        }
    }
    $customDefs = TicketFieldsService::fieldsFor($conn, $ticketTenantId, $ticketTypeId, 'requester');
    $customValues = TicketFieldsService::validate($conn, $customDefs,
        is_array($input['custom_fields'] ?? null) ? $input['custom_fields'] : [], true);

    // GH #230: the requester chose no type (or the portal does not ask), so the
    // type rules / default may give it one. AFTER the custom fields above, which
    // were asked for the type the requester chose - a rule never adds questions
    // nobody saw. BEFORE the number, which can carry the type.
    //
    // GH #218: a requester never chooses a department, so the company's default
    // department (if any, and still active) is where the ticket starts.
    // TRAP: worked out BEFORE the type rules, and passed to them - a rule with a
    // department condition never matched here while this came afterwards (#248).
    require_once '../../includes/tenant_settings.php';
    [$departmentId, $departmentNote] = ticketDepartmentForNewTicket($conn, $ticketTenantId !== null ? (int) $ticketTenantId : null, null);

    $ticketTypePick = null;
    if ($ticketTypeId === null) {
        require_once '../../includes/ticket_type_rules.php';
        $ticketTypePick = ticketTypeAutoPick($conn, $ticketTenantId, [
            'channel' => 'portal', 'mailbox_id' => $mailboxId, 'subject' => $subject, 'requester_email' => $fromEmail,
            'department_id' => $departmentId,
        ]);
        $ticketTypeId = $ticketTypePick['type_id'] ?? null;
    }

    // Generate unique ticket number - per type, where the numbering says so.
    $ticketNumber = generateTicketNumber($conn, $ticketTenantId, $ticketTypeId);

    // Create ticket. The status resolves to the CONFIGURED default rather than the
    // literal name 'Open', which an admin may rename or translate (#79). The
    // priority was already resolved for this company above.
    // Category (#1540). NULL unless the field is switched on for this company AND
    // the id posted is genuinely one this requester was entitled to pick.
    //
    // ⚠️ RE-CHECKED HERE, not trusted from the request — the same rule the asset
    // list below is held to. The dropdown is already narrowed to portal-visible,
    // active, untied categories, but a narrowed dropdown has never been a check:
    // without this, a hand-posted id would let a requester file against an
    // internal-only category they were never meant to see the existence of.
    $categoryId = null;
    if (!empty($input['category_id'])) {
        $wanted = (int) $input['category_id'];
        require_once '../../includes/tenant_settings.php';
        require_once '../../includes/ticket_categories.php';
        if (ticketCategoryOn($conn, $ticketTenantId)) {
            $offered = ticketCategoriesResolved($conn, $ticketTenantId, ['activeOnly' => true, 'portalOnly' => true]);
            if (isset($offered[$wanted]) && $offered[$wanted]['effective_type_id'] === null) {
                $categoryId = $wanted;
            }
        }
    }

    $ticketSql = "INSERT INTO tickets (
        ticket_number, subject, status_id, priority_id, category_id, ticket_type_id,
        user_id, tenant_id, department_id, created_datetime, updated_datetime
    ) VALUES (
        ?, ?,
        (SELECT id FROM ticket_statuses   WHERE is_active = 1 ORDER BY is_default DESC, display_order, id LIMIT 1),
        ?,
        ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP()
    )";

    $ticketStmt = $conn->prepare($ticketSql);
    $ticketStmt->execute([
        $ticketNumber,
        $subject,
        $priorityId,
        $categoryId,
        $ticketTypeId,
        $userId,
        $ticketTenantId,
        $departmentId,
    ]);

    $ticketId = $conn->lastInsertId();
    // Discussion #568: the portal's origin, before anything fires ticket.created.
    require_once __DIR__ . '/../../includes/ticket_portal_origin.php';
    ticketApplyPortalOrigin($conn, (int)$ticketId);
    // GH #311: the requester's location, if Tickets -> Settings says so.
    require_once __DIR__ . '/../../includes/record_locations.php';
    ticketApplyRequesterLocation($conn, (int)$ticketId);
    ticketDepartmentNote($conn, (int) $ticketId, $departmentNote);
    if ($ticketTypePick) ticketTypeAutoRecord($conn, (int)$ticketId, $ticketTypePick);

    // The answers to the custom fields the requester was asked, already
    // validated above. Audited like any other change, with no analyst behind it.
    if ($customValues) {
        TicketFieldsService::write($conn, new ActorContext(0, null, 'portal'), (int)$ticketId, $customDefs, $customValues);
    }

    // Equipment the user attached to the report (discussion #57).
    //
    // ⚠️ Re-checked here against users_assets rather than trusted from the
    // request. The dropdown is scoped to the user's own kit, but a scoped list
    // has never been a check — without this, any asset id posted by hand would
    // be accepted, letting a portal user attach (and then read back the details
    // of) equipment belonging to somebody else.
    // GH #217: and not at all while Assets is switched off for the install.
    if (!empty($input['asset_ids']) && is_array($input['asset_ids']) && moduleIsEnabled($conn, 'assets')) {
        $assetIds = array_values(array_unique(array_filter(array_map('intval', $input['asset_ids']))));
        if ($assetIds) {
            $owns = $conn->prepare("SELECT 1 FROM users_assets WHERE user_id = ? AND asset_id = ?");
            $link = $conn->prepare(
                "INSERT INTO ticket_assets (ticket_id, asset_id, created_datetime, created_by_user_id)
                 VALUES (?, ?, UTC_TIMESTAMP(), ?)"
            );
            foreach ($assetIds as $assetId) {
                $owns->execute([$userId, $assetId]);
                if (!$owns->fetchColumn()) continue;   // not theirs — silently ignored
                try {
                    $link->execute([$ticketId, $assetId, $userId]);
                } catch (PDOException $pe) {
                    if ($pe->errorInfo[1] != 1062) throw $pe;   // duplicate is fine
                }
            }
        }
    }

    // Create initial email entry
    $hasAttachments = !empty($inputAttachments) ? 1 : 0;

    // The new-ticket form is a rich-text editor, so the description arrives as
    // HTML written by a CUSTOMER and is then read in the analyst's inbox. Clean
    // it to an allow-list on the way in, so the payload never reaches the
    // database and everything that later reads this row inherits the protection
    // (the reading pane also cleans at render — this is the first line, not the
    // only one).
    $bodyHtml = sanitiseUserHtml($description);
    if ($bodyHtml === '' && trim($description) !== '') {
        // Not HTML after all (an older client, or plain text): escape it rather
        // than lose what they wrote.
        $bodyHtml = nl2br(htmlspecialchars($description, ENT_QUOTES, 'UTF-8'));
    }
    // Preview from the SANITISED body, never the raw input: strip_tags() removes
    // tags but KEEPS their contents, so a <script> block in the raw description
    // would spill its source into the preview as readable text.
    $bodyPreview = substr(trim(preg_replace('/\s+/', ' ', strip_tags($bodyHtml))), 0, 200);

    $emailSql = "INSERT INTO emails (
        subject, from_address, from_name, to_recipients, received_datetime,
        body_preview, body_content, body_type, has_attachments, importance,
        is_read, ticket_id, is_initial, direction, mailbox_id
    ) VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), ?, ?, 'html', ?, 'normal', 0, ?, 1, 'Portal', ?)";

    $emailStmt = $conn->prepare($emailSql);
    $emailStmt->execute([
        $subject,
        $fromEmail,
        $fromName,
        $fromEmail,
        $bodyPreview,
        $bodyHtml,
        $hasAttachments,
        $ticketId,
        $mailboxId
    ]);

    $emailId = $conn->lastInsertId();

    // Save attachments to disk and create database records
    if (!empty($inputAttachments)) {
        $attachDir = realpath(__DIR__ . '/../../tickets/attachments');
        $subdir = floor($emailId / 1000);
        $emailDir = $attachDir . '/' . $subdir . '/' . $emailId;

        if (!is_dir($emailDir)) {
            mkdir($emailDir, 0755, true);
        }

        $attachStmt = $conn->prepare(
            "INSERT INTO email_attachments (email_id, filename, content_type, file_path, file_size, is_inline, created_datetime)
             VALUES (?, ?, ?, ?, ?, 0, UTC_TIMESTAMP())"
        );

        // ⚠️ The name and the declared type both come from the portal user. They
        // used to be written into the web root as-is, minus path separators, so
        // shell.php survived. uploadStoreBytes() checks the extension AND the bytes
        // and names the stored file itself; the sender's name is kept for display
        // only, and the type recorded is the one we detected.
        $policy = attachmentRejectPolicy($conn);
        $rejected = [];
        $quarantined = [];
        $storedAny = false;

        foreach ($inputAttachments as $att) {
            $fileData = base64_decode($att['content'] ?? '');
            $stored = uploadStoreBytes($fileData, (string)($att['name'] ?? 'file'), $emailDir, $policy, attachmentAllowedTypes($conn));

            if (!$stored['stored']) {
                $rejected[] = ['name' => $stored['original_name'], 'reason' => $stored['reason']];
                continue;
            }
            if ($stored['quarantined']) {
                $quarantined[] = ['name' => $stored['original_name'], 'reason' => $stored['reason']];
            }
            $storedAny = true;

            $relPath = $subdir . '/' . $emailId . '/' . $stored['stored_name'];
            $attachStmt->execute([$emailId, $stored['original_name'], $stored['mime'], $relPath, $stored['size']]);
        }

        // Say so on the ticket rather than letting a file disappear between the
        // customer pressing Send and an analyst reading it.
        $notice = attachmentIngestNotice($rejected, $quarantined);
        if ($notice !== '' || !$storedAny) {
            $conn->prepare("UPDATE emails SET body_content = CONCAT(body_content, ?), has_attachments = ? WHERE id = ?")
                 ->execute([$notice, $storedAny ? 1 : 0, $emailId]);
        }
    }

    $conn->commit();

    // Claim any pending recordings this user uploaded for this ticket. Shared
    // with reply_ticket.php — see includes/ticket_recordings.php for the
    // ownership guard. Deliberately AFTER the commit: the file moves are not
    // transactional, and a recording that fails to move must not cost someone
    // the ticket they just wrote.
    //
    // $emailId is left NULL here: these were recorded with the OPENING message,
    // which is exactly what NULL means.
    claimPendingRecordings($conn, $recordingIds, (int)$ticketId, $userId, null);

    // Announce it. Until now this path dispatched NOTHING, so a ticket raised in
    // the portal was invisible to every workflow with a ticket.created trigger
    // and to the notification bell. See includes/ticket_events.php.
    //
    // Deliberately AFTER the commit, for the same reason the recordings claim is:
    // a ticket that rolled back must never have announced itself. It also matters
    // to the search indexer downstream, which cannot see uncommitted rows.
    // Confidential - the requester's tick, or the mailbox they chose. Before the
    // announcement, so nothing downstream ever sees this ticket as Normal.
    require_once '../../includes/ticket_sensitivity.php';
    if ($wantsConfidential) {
        ticketSensitivityRaise($conn, (int)$ticketId, 'the requester asked for it when raising the ticket');
    }
    ticketSensitivityApplyDefaults($conn, (int)$ticketId, $mailboxId);

    require_once '../../includes/ticket_events.php';
    ticketDispatchCreated($conn, (int)$ticketId, $userId, $fromEmail);

    echo json_encode([
        'success' => true,
        'ticket_id' => (int)$ticketId,
        'ticket_number' => $ticketNumber
    ]);

} catch (Exception $e) {
    if (isset($conn)) {
        $conn->rollBack();
    }
    echo json_encode(['success' => false, 'error' => safeErrorMessage($e, 'self-service/create_ticket')]);
}

/**
 * Generate a unique random ticket number (format: XXX-YYY-ZZZZZ)
 */
/**
 * ⚠️ One of THREE copies of this, now all delegating to the single engine in
 * includes/ticket_numbering.php (GH #71). Left as a wrapper rather than deleted
 * so the call sites in this file keep reading naturally; the format, the
 * counter and the uniqueness check all live in one place.
 */
function generateTicketNumber($conn, ?int $tenantId = null, ?int $typeId = null) {
    // ⚠️ THE COMPANY MUST BE PASSED IN. Under per-company numbering the number
    // carries that company's code and draws from its own counter, so numbering
    // before working out whose ticket it is would put every portal ticket on the
    // default company's sequence whatever the portal user's company is.
    return TicketNumbering::next($conn, $typeId, $tenantId);
}
