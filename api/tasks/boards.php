<?php
/**
 * API: saved task boards (GH #441 stage 2).
 *
 * GET                                   -> { success, ready, boards: [...], teams: [{id, name}] }  (teams: the analyst's own, for sharing)
 * POST { action: 'save', id?, name, visibility, team_id?, config: {statuses, filter, tag, project, view?: {mode, group, hide_done, sort, subtasks}} } -> { success, id, boards }
 * POST { action: 'delete', id }         -> { success, boards }
 *
 * Saving a board is everyday work (like a saved view): plain Tasks access, not a capability.
 * Rules in includes/tasks/boards.php.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tasks/boards.php';

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
requireModuleAccessJson('tasks');

try {
    $conn = connectToDatabase();
    $me = (int)$_SESSION['analyst_id'];
    if (!taskBoardsReady($conn)) { echo json_encode(['success' => true, 'ready' => false, 'boards' => [], 'teams' => []]); exit; }
    $id = null;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        if (($in['action'] ?? '') === 'delete') taskBoardDelete($conn, $me, (int)($in['id'] ?? 0));
        else $id = taskBoardSave($conn, $me, $in);
    }
    $t = $conn->prepare("SELECT t.id, t.name FROM analyst_teams at JOIN teams t ON t.id = at.team_id WHERE at.analyst_id = ? ORDER BY t.name");
    $t->execute([$me]);
    echo json_encode(['success' => true, 'ready' => true, 'id' => $id, 'boards' => taskBoardsFor($conn, $me), 'teams' => $t->fetchAll(PDO::FETCH_ASSOC)]);
} catch (InvalidArgumentException $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('task boards: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'The board could not be saved.']);
}
