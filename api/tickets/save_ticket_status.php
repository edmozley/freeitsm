<?php
/**
 * API Endpoint: Save ticket status (create or update)
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/ticket_status_snooze.php';

// Changes data: never on a GET, which a link on another site can send (csrf.php).
csrfRequireWriteMethod();

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('tickets');
requireCapabilityJson(Cap::TICKETS_STATUSES);   // settings tab — see docs/design/rbac.md

try {
    $data = json_decode(file_get_contents('php://input'), true);

    $id            = $data['id'] ?? null;
    $name          = trim($data['name'] ?? '');
    $colour        = trim($data['colour'] ?? '');
    $is_closed     = !empty($data['is_closed']) ? 1 : 0;
    $pauses_sla    = !empty($data['pauses_sla']) ? 1 : 0;
    $is_default    = !empty($data['is_default']) ? 1 : 0;
    $display_order = (int)($data['display_order'] ?? 0);
    $is_active     = !empty($data['is_active']) ? 1 : 0;
    // GH #562: "Snooze tickets in this status". Only touched when the request sends
    // snooze_mode, so an older caller never resets it.
    $snoozeSent    = array_key_exists('snooze_mode', $data ?? []);
    $snoozeMode    = ($data['snooze_mode'] ?? 'none') === 'until_reply' ? 'until_reply' : 'none';
    $snoozeMax     = isset($data['snooze_max_days']) && $data['snooze_max_days'] !== '' && $data['snooze_max_days'] !== null ? (int)$data['snooze_max_days'] : null;
    $wakeStatusId  = !empty($data['wake_status_id']) ? (int)$data['wake_status_id'] : null;
    if ($snoozeMax !== null && ($snoozeMax < 1 || $snoozeMax > 365)) {
        throw new Exception('The most days a ticket stays snoozed must be between 1 and 365');
    }

    if ($name === '') {
        throw new Exception('Name is required');
    }
    if ($colour !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $colour)) {
        throw new Exception('Colour must be a #rrggbb hex code');
    }

    $conn = connectToDatabase();

    // Refuse to deactivate a status that any ticket currently uses
    if ($id && !$is_active) {
        $useStmt = $conn->prepare("SELECT COUNT(*) FROM tickets WHERE status_id = ?");
        $useStmt->execute([$id]);
        $inUse = (int)$useStmt->fetchColumn();
        if ($inUse > 0) {
            throw new Exception("Cannot deactivate: $inUse ticket(s) currently use this status. Reassign them to a different status first.");
        }
    }

    $conn->beginTransaction();

    // If marking this row as default, clear the flag on every other row first
    if ($is_default) {
        $clearSql = "UPDATE ticket_statuses SET is_default = 0";
        if ($id) $clearSql .= " WHERE id <> " . (int)$id;
        $conn->exec($clearSql);
    }

    if ($id) {
        $sql = "UPDATE ticket_statuses
                   SET name = ?, colour = ?, is_closed = ?, pauses_sla = ?, is_default = ?, display_order = ?, is_active = ?
                 WHERE id = ?";
        $stmt = $conn->prepare($sql);
        $stmt->execute([$name, $colour ?: null, $is_closed, $pauses_sla, $is_default, $display_order, $is_active, $id]);
    } else {
        $sql = "INSERT INTO ticket_statuses (name, colour, is_closed, pauses_sla, is_default, display_order, is_active)
                VALUES (?, ?, ?, ?, ?, ?, ?)";
        $stmt = $conn->prepare($sql);
        $stmt->execute([$name, $colour ?: null, $is_closed, $pauses_sla, $is_default, $display_order, $is_active]);
    }
    // TRAP: read the new id NOW - any later UPDATE resets lastInsertId() to 0 on MySQL.
    $savedId = $id ? (int)$id : (int)$conn->lastInsertId();

    // Guarantee at least one default exists
    // GH #562: the snooze setting. A closed status never snoozes (nothing is waiting),
    // and a status cannot wake into itself.
    if ($snoozeSent && statusSnoozeReady($conn)) {
        if ($is_closed) { $snoozeMode = 'none'; }
        if ($snoozeMode === 'none') { $snoozeMax = null; $wakeStatusId = null; }
        if ($wakeStatusId === $savedId) $wakeStatusId = null;
        if ($wakeStatusId !== null) {
            $chk = $conn->prepare('SELECT COUNT(*) FROM ticket_statuses WHERE id = ?');
            $chk->execute([$wakeStatusId]);
            if (!(int)$chk->fetchColumn()) $wakeStatusId = null;
        }
        $conn->prepare('UPDATE ticket_statuses SET snooze_mode = ?, snooze_max_days = ?, wake_status_id = ? WHERE id = ?')
             ->execute([$snoozeMode, $snoozeMax, $wakeStatusId, $savedId]);
    }

    $hasDefault = (int) $conn->query("SELECT COUNT(*) FROM ticket_statuses WHERE is_default = 1")->fetchColumn();
    if ($hasDefault === 0) {
        $conn->exec("UPDATE ticket_statuses SET is_default = 1 ORDER BY display_order, id LIMIT 1");
    }

    $conn->commit();
    wf_emit('ticket_status', $id ? 'updated' : 'created', $savedId, $name);
    echo json_encode(['success' => true]);

} catch (Exception $e) {
    if (isset($conn) && $conn->inTransaction()) $conn->rollBack();
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
?>
