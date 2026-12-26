<?php
/**
 * API: submit a request-catalogue form from the self-service portal.
 * POST { form_id, data: { field_id: value, ... } }
 *
 * Goes through FormsService::submitForm() so the portal gets the SAME
 * validation the analyst path has — required fields, email/number formats, and
 * (newly) choice values checked against the field's own options. Duplicating
 * that here would be the classic drift: the customer-facing copy is the one
 * that would fall behind.
 *
 * The submitter is passed as $portalUserId, NOT as ActorContext->actorId:
 * `users` and `analysts` are different id spaces, `form_submissions.submitted_by`
 * has no foreign key, and every reader LEFT JOINs it to `analysts` — so a
 * requester's id written there would silently appear as whichever analyst
 * shared the number. The service writes them to different columns.
 *
 * The context therefore carries actorId 0: there is no analyst here, and saying
 * so plainly is better than borrowing someone's id.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/services/forms.php';
require_once '../../includes/form_files.php';   // #625: files on a File question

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
$fileDocs = [];

try {
    $conn = connectToDatabase();
    // JSON, or a multipart post (#625) carrying the same JSON in 'payload' plus files[<field>][]:
    // the files are checked and stored first, as the requester's company's documents.
    $ut = $conn->prepare('SELECT tenant_id FROM users WHERE id = ?');
    $ut->execute([$userId]);
    $userTenant = $ut->fetchColumn();
    [$input, $fileDocs] = formFilesRequest($conn, 0, null, $userTenant !== false && $userTenant !== null ? (int)$userTenant : null);
    $formId = (int)($input['form_id'] ?? 0);
    $data   = isset($input['data']) && is_array($input['data']) ? $input['data'] : [];
    if (!$formId) {
        if ($fileDocs) formFilesDiscard($conn, $fileDocs);
        echo json_encode(['success' => false, 'error' => 'Form not found']);
        exit;
    }
    // GH #217: nothing from a module switched off for the install.
    requireModuleOnJson($conn, 'forms');

    // No analyst is acting. The service re-checks is_portal_visible itself, so
    // a hidden form is refused here even though this adapter never looked.
    // TRAP: positional, not named arguments. A file the web server runs directly
    // must parse on old PHP, or includes/php_version_guard.php never gets to say
    // "this needs PHP 8.1" - PHP reads the whole file before running any of it.
    $ctx = new ActorContext(
        0,                                                   // actorId: nobody
        null,                                                // companyScope
        'ui',                                                // source
        class_exists('I18n') ? I18n::getLocale() : 'en',     // locale
        ''                                                   // actorName
    );

    // #598: requested through a catalogue item - the service checks the item again itself.
    $itemId = (int)($input['item_id'] ?? 0);
    $link = $itemId > 0 ? ['catalogue_item_id' => $itemId] : [];
    if ($fileDocs) $link['file_docs'] = $fileDocs;
    $submissionId = FormsService::submitForm($conn, $ctx, $formId, $data, $userId, $link);

    echo json_encode([
        'success'       => true,
        'submission_id' => $submissionId,
    ]);

} catch (ServiceError $e) {
    if ($fileDocs && isset($conn)) formFilesDiscard($conn, $fileDocs);
    // Validation messages are written for the person filling the form in, so
    // they are shown as-is; anything else stays generic.
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Exception $e) {
    if ($fileDocs && isset($conn)) formFilesDiscard($conn, $fileDocs);
    echo json_encode(['success' => false, 'error' => 'Your request could not be submitted. Please try again.']);
}
