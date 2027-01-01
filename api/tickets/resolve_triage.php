<?php
/**
 * API: Resolve a triage ticket — file it to a company.
 * POST JSON {
 *   ticket_id:        int     the triage ticket being resolved (required),
 *   tenant_id:        int     target company (0/absent → create a new one),
 *   new_company_name: string  name for the new company (when tenant_id is 0),
 *   domain:           string  the sender's domain (for mapping/sweeping),
 *   map_domain:       bool    also register `domain` to the company so this and
 *                             all other queued mail from it route automatically,
 *   from_address:     string  the sender's full address (for sender mapping),
 *   map_sender:       bool    also map `from_address` to the company so this and
 *                             all other queued mail from that exact address route
 *                             automatically (the freemail-safe alternative to
 *                             mapping a whole domain)
 * }
 *
 * "Mapping a domain sweeps both ways" (design §6): registering the domain both
 * re-files every queued ticket from it AND auto-routes future mail. Free-email
 * domains are never mapped (two clients can share them) — for those, map the
 * specific sender address instead, which sweeps and auto-routes the same way but
 * only for that one address. Failing both, the ticket is filed on its own.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tenancy.php';

// Changes data: never on a GET, which a link on another site can send (csrf.php).
csrfRequireWriteMethod();

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('tickets');

$data = json_decode(file_get_contents('php://input'), true);
if (!is_array($data)) {
    echo json_encode(['success' => false, 'error' => 'Invalid request data']);
    exit;
}

$ticketId  = isset($data['ticket_id']) ? (int)$data['ticket_id'] : 0;
$tenantId  = isset($data['tenant_id']) ? (int)$data['tenant_id'] : 0;
$newName   = trim($data['new_company_name'] ?? '');
$domain    = normaliseEmailDomain($data['domain'] ?? '');
$mapDomain = !empty($data['map_domain']);
$senderAddr = normaliseEmailAddress($data['from_address'] ?? '');
$mapSender  = !empty($data['map_sender']);

if ($ticketId <= 0) {
    echo json_encode(['success' => false, 'error' => 'Missing ticket']);
    exit;
}

try {
    $conn = connectToDatabase();
    $analystId = (int)$_SESSION['analyst_id'];

    // TRAP: the ticket must be one this analyst may reach (a ticket with no company is the
    // Default company's - analystCanAccessTicket() reads it that way) and still unfiled.
    // Without this, any Tickets analyst could pull any company-less ticket into their own.
    $t = $conn->prepare("SELECT 1 FROM tickets WHERE id = ? AND tenant_id IS NULL");
    $t->execute([$ticketId]);
    if (!$t->fetchColumn() || !analystCanAccessTicket($conn, $analystId, $ticketId)) {
        echo json_encode(['success' => false, 'error' => 'Ticket not found in the triage queue']);
        exit;
    }
    // TRAP: making a company and mapping a domain or sender are what System -> Companies does,
    // and that is for administrators. A mapping also routes every FUTURE email from the domain,
    // so without this any Tickets analyst could take over a domain's mail for their company.
    $isAdmin = analystIsAdmin($conn, $analystId);
    if (!$isAdmin && ($tenantId <= 0 || $mapDomain || $mapSender)) {
        echo json_encode(['success' => false, 'error' => 'Only an administrator can create a company or map a domain or sender. File the ticket to an existing company, or ask an administrator.']);
        exit;
    }

    // --- Resolve the target company (existing, or create a new one) ---
    if ($tenantId <= 0) {
        if ($newName === '') {
            echo json_encode(['success' => false, 'error' => 'Choose a company or enter a name for a new one']);
            exit;
        }
        $ins = $conn->prepare("INSERT INTO tenants (name, is_default, is_active, created_datetime) VALUES (?, 0, 1, UTC_TIMESTAMP())");
        $ins->execute([$newName]);
        $tenantId = (int)$conn->lastInsertId();
        $createdCompany = true;
    } else {
        if (!getTenantById($conn, $tenantId)) {
            echo json_encode(['success' => false, 'error' => 'Company not found']);
            exit;
        }
        // Multi-tenancy write-auth: don't let an analyst file a ticket into a
        // company they have no access to.
        if (!analystCanAccessTenant($conn, (int)$_SESSION['analyst_id'], $tenantId)) {
            echo json_encode(['success' => false, 'error' => 'You do not have access to that company']);
            exit;
        }
        $createdCompany = false;
    }

    // Free-email domains can never be mapped (shared across clients).
    $freemail = $domain !== '' && isFreemailDomain($conn, $domain);
    $domainMapped = false;
    $senderMapped = false;

    if ($mapDomain && $domain !== '' && !$freemail) {
        // Domain is unique across companies — only map if free, or already ours.
        $check = $conn->prepare("SELECT tenant_id FROM tenant_domains WHERE domain = ?");
        $check->execute([$domain]);
        $owner = $check->fetchColumn();
        if ($owner === false) {
            $conn->prepare("INSERT INTO tenant_domains (tenant_id, domain) VALUES (?, ?)")->execute([$tenantId, $domain]);
            $domainMapped = true;
        } elseif ((int)$owner === $tenantId) {
            $domainMapped = true; // already mapped to this company
        } else {
            $ownerRow = getTenantById($conn, (int)$owner);
            echo json_encode(['success' => false, 'error' => "That domain is already mapped to " . ($ownerRow['name'] ?? 'another company') . " — pick that company, or assign this ticket without mapping the domain."]);
            exit;
        }
    } elseif ($mapSender && $senderAddr !== '') {
        // Map the exact sender address (the freemail-safe alternative). Address is
        // unique across companies — only map if free, or already ours.
        $check = $conn->prepare("SELECT tenant_id FROM tenant_sender_addresses WHERE email = ?");
        $check->execute([$senderAddr]);
        $owner = $check->fetchColumn();
        if ($owner === false) {
            $conn->prepare("INSERT INTO tenant_sender_addresses (tenant_id, email) VALUES (?, ?)")->execute([$tenantId, $senderAddr]);
            $senderMapped = true;
        } elseif ((int)$owner === $tenantId) {
            $senderMapped = true; // already mapped to this company
        } else {
            $ownerRow = getTenantById($conn, (int)$owner);
            echo json_encode(['success' => false, 'error' => "That address is already mapped to " . ($ownerRow['name'] ?? 'another company') . " — pick that company, or file this ticket without mapping the sender."]);
            exit;
        }
    }

    // --- Assign tickets ---
    if ($domainMapped) {
        // Sweep: every queued ticket whose origin sender is on this domain.
        $sweep = $conn->prepare(
            "UPDATE tickets t
             JOIN emails e ON e.id = (
                 SELECT e2.id FROM emails e2
                 WHERE e2.ticket_id = t.id AND e2.direction = 'Inbound'
                 ORDER BY e2.is_initial DESC, e2.received_datetime ASC, e2.id ASC
                 LIMIT 1
             )
             SET t.tenant_id = ?
             WHERE t.tenant_id IS NULL
               AND LOWER(SUBSTRING_INDEX(e.from_address, '@', -1)) = ?"
        );
        // The same tickets, named first, so their tasks and search entries can follow.
        $pick = $conn->prepare("SELECT t.id FROM tickets t
             JOIN emails e ON e.id = (
                 SELECT e2.id FROM emails e2
                 WHERE e2.ticket_id = t.id AND e2.direction = 'Inbound'
                 ORDER BY e2.is_initial DESC, e2.received_datetime ASC, e2.id ASC
                 LIMIT 1
             )
             WHERE t.tenant_id IS NULL AND LOWER(SUBSTRING_INDEX(e.from_address, '@', -1)) = ?");
        $pick->execute([$domain]);
        $moved = array_map('intval', $pick->fetchAll(PDO::FETCH_COLUMN));
        $sweep->execute([$tenantId, $domain]);
        $assigned = $sweep->rowCount();
        // Safety net: make sure the ticket the analyst clicked is filed even if its
        // sender domain didn't match (e.g. odd From header).
        $one = $conn->prepare("UPDATE tickets SET tenant_id = ? WHERE id = ? AND tenant_id IS NULL");
        $one->execute([$tenantId, $ticketId]);
        $assigned += $one->rowCount();
    } elseif ($senderMapped) {
        // Sweep: every queued ticket whose origin sender is this exact address.
        $sweep = $conn->prepare(
            "UPDATE tickets t
             JOIN emails e ON e.id = (
                 SELECT e2.id FROM emails e2
                 WHERE e2.ticket_id = t.id AND e2.direction = 'Inbound'
                 ORDER BY e2.is_initial DESC, e2.received_datetime ASC, e2.id ASC
                 LIMIT 1
             )
             SET t.tenant_id = ?
             WHERE t.tenant_id IS NULL
               AND LOWER(TRIM(e.from_address)) = ?"
        );
        $pick = $conn->prepare("SELECT t.id FROM tickets t
             JOIN emails e ON e.id = (
                 SELECT e2.id FROM emails e2
                 WHERE e2.ticket_id = t.id AND e2.direction = 'Inbound'
                 ORDER BY e2.is_initial DESC, e2.received_datetime ASC, e2.id ASC
                 LIMIT 1
             )
             WHERE t.tenant_id IS NULL AND LOWER(TRIM(e.from_address)) = ?");
        $pick->execute([$senderAddr]);
        $moved = array_map('intval', $pick->fetchAll(PDO::FETCH_COLUMN));
        $sweep->execute([$tenantId, $senderAddr]);
        $assigned = $sweep->rowCount();
        // Safety net: file the clicked ticket even if its From header didn't match.
        $one = $conn->prepare("UPDATE tickets SET tenant_id = ? WHERE id = ? AND tenant_id IS NULL");
        $one->execute([$tenantId, $ticketId]);
        $assigned += $one->rowCount();
    } else {
        $one = $conn->prepare("UPDATE tickets SET tenant_id = ? WHERE id = ? AND tenant_id IS NULL");
        $one->execute([$tenantId, $ticketId]);
        $assigned = $one->rowCount();
    }

    // Their tasks and search entries follow (tenancy.php explains why).
    ticketsFollowCompanyMove($conn, array_merge($moved ?? [], [$ticketId]), (int)$tenantId);

    echo json_encode([
        'success'         => true,
        'tenant_id'       => $tenantId,
        'assigned_count'  => $assigned,
        'domain_mapped'   => $domainMapped,
        'sender_mapped'   => $senderMapped,
        'created_company' => $createdCompany,
        'freemail'        => $freemail,
    ]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
