<?php
/**
 * API: Forms debug mode (GH #673).
 *
 *   POST {action: 'set', on: bool}                 an admin switches it on (for themselves) or off
 *   POST {action: 'check', form_id, values}        what the SERVER would show for these answers
 *   POST {action: 'export', form_id}               the form in the export format (#672), for the log file
 *
 * 'set' needs an administrator. 'check' and 'export' need debug mode to be on for the
 * signed-in analyst (includes/form_debug.php) - which also works from a portal page,
 * because the portal shares the session: the admin is recognised by their analyst_id.
 * Nothing here writes except 'set'.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/services/forms.php';
require_once '../../includes/form_debug.php';

header('Content-Type: application/json');
csrfRequireWriteMethod();

$analystId = isset($_SESSION['analyst_id']) ? (int)$_SESSION['analyst_id'] : 0;
if ($analystId <= 0) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

try {
    $conn = connectToDatabase();
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string)($in['action'] ?? '');

    if ($action === 'set') {
        $adm = $conn->prepare("SELECT 1 FROM analysts WHERE id = ? AND is_admin = 1 AND is_active = 1");
        $adm->execute([$analystId]);
        if (!$adm->fetchColumn()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Only an administrator can switch debug mode.']);
            exit;
        }
        formDebugSet($conn, $analystId, !empty($in['on']));
        echo json_encode(['success' => true, 'on' => formDebugAllowed($conn, $analystId)]);
        exit;
    }

    if (!formDebugAllowed($conn, $analystId)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Debug mode is not on for you.']);
        exit;
    }
    $formId = (int)($in['form_id'] ?? 0);

    if ($action === 'check') {
        $values = is_array($in['values'] ?? null) ? $in['values'] : [];
        $vis = FormsService::debugServerVisibility($conn, $formId, $values);
        echo json_encode(['success' => true, 'visible' => (object)$vis]);
        exit;
    }
    if ($action === 'export') {
        $file = FormsService::exportForm($conn, ActorContext::fromSession($conn), $formId);
        echo json_encode(['success' => true, 'form' => $file]);
        exit;
    }
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Unknown action.']);
} catch (ServiceError $e) {
    http_response_code($e->httpStatus ?? 400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
