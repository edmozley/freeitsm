<?php
/**
 * API Endpoint: reply template suggestions (GH #564).
 *
 * GET  ?view=pending|decided              the list - Manage the shared reply templates
 * POST { action: 'suggest', template_id, department_ids, note }
 *                                          any analyst with Tickets, for THEIR OWN template
 * POST { action: 'accept', id, name, body, department_ids }
 *                                          Manage the shared reply templates
 * POST { action: 'decline', id, reason }   Manage the shared reply templates
 *
 * Suggesting is deliberately NOT capability-gated: it publishes nothing. It puts a
 * request in front of the people who hold the capability, and they decide - which is
 * the whole point (wiki Reply-Templates-For-Teams-Design, answers 2 and 5).
 * The logic lives in includes/reply_template_suggestions.php.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/reply_template_suggestions.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('tickets');

// What each refusal code means, in words the screen can show.
$messages = [
    'not_ready'       => 'Suggestions need Database Verification first (System -> Database).',
    'not_yours'       => 'That template is not one of yours.',
    'already_pending' => 'This template is already waiting for a decision.',
    'not_found'       => 'That suggestion no longer exists.',
    'already_decided' => 'Somebody has already decided this suggestion.',
    'name_required'   => 'Name is required',
    'name_too_long'   => 'Name is too long',
    'body_required'   => 'Template text is required',
];

try {
    $conn      = connectToDatabase();
    $analystId = (int)$_SESSION['analyst_id'];

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        requireCapabilityJson(Cap::TICKETS_REPLY_TEMPLATES);
        $view = ($_GET['view'] ?? 'pending') === 'decided' ? 'decided' : 'pending';
        echo json_encode([
            'success'     => true,
            'ready'       => replyTplSuggestReady($conn),
            'suggestions' => replyTplSuggestionsList($conn, $view),
        ]);
        exit;
    }

    // Changes data: never on a GET, which a link on another site can send (csrf.php).
    csrfRequireWriteMethod();
    $data   = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string)($data['action'] ?? '');

    switch ($action) {
        case 'suggest':
            $id = replyTplSuggest($conn, $analystId, (int)($data['template_id'] ?? 0),
                $data['department_ids'] ?? [], (string)($data['note'] ?? ''));
            echo json_encode(['success' => true, 'id' => $id]);
            break;

        case 'accept':
            requireCapabilityJson(Cap::TICKETS_REPLY_TEMPLATES);
            $newId = replyTplAccept($conn, $analystId, (int)($data['id'] ?? 0),
                (string)($data['name'] ?? ''), (string)($data['body'] ?? ''), $data['department_ids'] ?? []);
            echo json_encode(['success' => true, 'template_id' => $newId]);
            break;

        case 'decline':
            requireCapabilityJson(Cap::TICKETS_REPLY_TEMPLATES);
            replyTplDecline($conn, $analystId, (int)($data['id'] ?? 0), (string)($data['reason'] ?? ''));
            echo json_encode(['success' => true]);
            break;

        default:
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Unknown action']);
    }

} catch (RuntimeException $e) {
    $code = $e->getMessage();
    if (isset($messages[$code])) {
        echo json_encode(['success' => false, 'error' => $messages[$code], 'code' => $code]);
    } else {
        error_log('reply_template_suggestions: ' . $code);
        echo json_encode(['success' => false, 'error' => 'Could not save the suggestion']);
    }
} catch (Throwable $e) {
    error_log('reply_template_suggestions: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Could not save the suggestion']);
}
