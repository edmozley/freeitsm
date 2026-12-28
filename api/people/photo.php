<?php
/**
 * API Endpoint: a profile photo (discussion #545) - includes/person_photos.php has the rules.
 *
 *   GET  ?type=user|analyst&id=N&size=96|32[&v=...]   the picture, to someone who may see that person
 *   POST multipart {action: 'upload', type, id, photo: <file>}  or  JSON {action: 'remove', type, id}
 *        or JSON {action: 'from_entra', type: 'analyst', id: <self>} - one's own Microsoft 365 photo
 *
 * Serving needs no particular module: a photo shows in the header on every page. It needs a
 * signed-in analyst who may see that person (the same rule as the person's page), and
 * photos to be switched on (System -> Profile photos). Anything else is a plain 404 - the
 * same answer as "no photo", so it says nothing about who exists.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/service_context.php';
require_once '../../includes/safe_errors.php';
require_once '../../includes/person_photos.php';

$analystId = (int)($_SESSION['analyst_id'] ?? 0);
$type = (string)($_REQUEST['type'] ?? ($_POST['type'] ?? ''));
$id = (int)($_REQUEST['id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $conn = connectToDatabase();
        if ($analystId <= 0 || !in_array($type, PERSON_PHOTO_TYPES, true) || !personPhotosShown($conn)
            || !personPhotoCanSee($conn, $analystId, $type, $id)
            || !($p = personPhotoGet($conn, $type, $id, (int)($_GET['size'] ?? 96)))) {
            http_response_code(404);
            exit;
        }
        header('Content-Type: ' . $p['mime']);
        header('Content-Length: ' . strlen($p['data']));
        header('X-Content-Type-Options: nosniff');
        // Private: a photo is only for the people who may see that person. The address carries
        // the version (?v=), so a changed photo is a new address and may be cached for a day.
        header('Cache-Control: private, max-age=86400');
        echo $p['data'];
    } catch (Throwable $e) {
        error_log('[people/photo] ' . $e->getMessage());
        http_response_code(404);
    }
    exit;
}

header('Content-Type: application/json');
if ($analystId <= 0) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
csrfRequireWriteMethod();

try {
    $conn = connectToDatabase();
    $in = $_POST ?: (json_decode((string)file_get_contents('php://input'), true) ?: []);
    $action = (string)($in['action'] ?? '');
    $type = (string)($in['type'] ?? $type);
    $id = (int)($in['id'] ?? $id);
    if (!in_array($type, PERSON_PHOTO_TYPES, true) || $id <= 0) throw new ServiceError('validation', 'invalid_field', 'Say whose photo.');
    if (!personPhotoCanChange($conn, $analystId, $type, $id)) {
        throw new ServiceError('forbidden', 'forbidden', 'You cannot change this photo.');
    }
    $source = ($type === 'analyst' && $id === $analystId) ? 'self' : 'manual';
    if ($action === 'upload') {
        $f = $_FILES['photo'] ?? null;
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
            throw new ServiceError('validation', 'missing_field', ($f['error'] ?? 0) === UPLOAD_ERR_INI_SIZE ? 'A photo can be at most 5 MB.' : 'Choose a photo.');
        }
        personPhotoSetByHand($conn, $type, $id, (string)file_get_contents($f['tmp_name']), $source, $analystId);
        $row = personPhotoRow($conn, $type, $id);
        echo json_encode(['success' => true, 'url' => personPhotoUrl($type, $id, 96, strtotime((string)($row['updated_datetime'] ?? '')) ?: time())]);
    } elseif ($action === 'remove') {
        personPhotoRemove($conn, $type, $id);
        echo json_encode(['success' => true]);
    } elseif ($action === 'from_entra') {
        // "Use my Microsoft 365 photo" in Preferences: one's OWN photo only, never someone else's.
        if ($type !== 'analyst' || $id !== $analystId) throw new ServiceError('forbidden', 'forbidden', 'You can only fetch your own photo.');
        personPhotoFromEntra($conn, $analystId);
        $row = personPhotoRow($conn, $type, $id);
        echo json_encode(['success' => true, 'url' => personPhotoUrl($type, $id, 96, strtotime((string)($row['updated_datetime'] ?? '')) ?: time())]);
    } else {
        throw new ServiceError('validation', 'invalid_field', 'Unknown action.');
    }
} catch (Throwable $e) {
    if ($e instanceof ServiceError) http_response_code(serviceErrorHttpStatus($e->kind));
    echo json_encode(['success' => false, 'error' => safeErrorMessage($e, 'people/photo')]);
}
