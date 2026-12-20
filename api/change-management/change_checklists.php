<?php
/**
 * API: checklists on a change (GH #558).
 *
 * GET  ?change_id=N                                         -> { success, ready, checklists, templates, can_write, required }
 * POST { action: 'attach', change_id, template_id }         -> attach a copy of a Checklists template
 * POST { action: 'result', item_id, result, note }          -> answer a step: pass (Done) | fail | na | '' (clear)
 * POST { action: 'remove', checklist_id }                    -> remove a checklist from the change
 *
 * Thin adapter over ChecklistsService. Every write needs Changes write access (Read only,
 * #180) and the change's company (analystCanAccessChange); a step or checklist id is
 * resolved to its change first, so an id from another company is not found.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/services/checklists.php';

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
requireModuleAccessJson('changes');

try {
    $conn = connectToDatabase();
    $ctx = ActorContext::fromSession($conn);
    $analystId = (int)$_SESSION['analyst_id'];
    $notFound = function () { echo json_encode(['success' => false, 'error' => 'Change not found.']); exit; };

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        requireModuleWriteJson('changes');   // Read only access (#180) changes nothing here
        $d = json_decode(file_get_contents('php://input'), true) ?: [];
        $action = (string)($d['action'] ?? '');
        if ($action === 'attach') {
            $changeId = (int)($d['change_id'] ?? 0);
            if ($changeId <= 0 || !analystCanAccessChange($conn, $analystId, $changeId)) $notFound();
            ChecklistsService::attachTemplateToChange($conn, $ctx, $changeId, (int)($d['template_id'] ?? 0));
        } elseif ($action === 'result') {
            $itemId = (int)($d['item_id'] ?? 0);
            $changeId = ChecklistsService::changeIdForItem($conn, $itemId);
            if ($changeId <= 0 || !analystCanAccessChange($conn, $analystId, $changeId)) $notFound();
            ChecklistsService::setChangeItemResult($conn, $ctx, $itemId, (string)($d['result'] ?? ''),
                isset($d['note']) && is_string($d['note']) ? $d['note'] : null);
        } elseif ($action === 'remove') {
            $checklistId = (int)($d['checklist_id'] ?? 0);
            $changeId = ChecklistsService::changeIdForChecklist($conn, $checklistId);
            if ($changeId <= 0 || !analystCanAccessChange($conn, $analystId, $changeId)) $notFound();
            ChecklistsService::removeChangeChecklist($conn, $ctx, $checklistId);
        } else {
            echo json_encode(['success' => false, 'error' => 'Unknown action']);
            exit;
        }
    } else {
        $changeId = (int)($_GET['change_id'] ?? 0);
        if ($changeId <= 0 || !analystCanAccessChange($conn, $analystId, $changeId)) $notFound();
    }

    require_once '../../includes/changes/approvals.php';
    $templates = [];
    if (ChecklistsService::changeChecklistsReady($conn)) {
        $templates = $conn->query("SELECT id, title FROM checklist_templates WHERE COALESCE(is_active, 1) = 1 ORDER BY title")->fetchAll(PDO::FETCH_ASSOC);
    }
    echo json_encode([
        'success'    => true,
        'ready'      => ChecklistsService::changeChecklistsReady($conn),
        'checklists' => ChecklistsService::changeChecklists($conn, $changeId),
        'templates'  => array_map(fn($t) => ['id' => (int)$t['id'], 'title' => $t['title']], $templates),
        'can_write'  => analystCanWriteModule($conn, $analystId, 'changes'),
        'required'   => changeApprovalSettings($conn)['checklist_required'] ?? false,
    ]);
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('change_checklists: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'The checklists could not be read.']);
}
