<?php
/**
 * FreeITSM REST API v1 - profile photos (discussion #545), for requesters and analysts.
 *
 *   GET    /users/{id}/photo              whether there is one, where it came from, when
 *   GET    /users/{id}/photo/content      the picture itself (JPEG; ?size=96 or 32)
 *   PUT    /users/{id}/photo              the raw picture as the body (JPEG, PNG or WebP, 5 MB at most)
 *   DELETE /users/{id}/photo              initials again
 * and the same four under /analysts/{id}/photo.
 *
 * Permission resource `profile_photos` (read / update / delete). A write ALSO needs the
 * key's analyst to hold the Tickets permission "Upload and remove other people's and
 * analysts' profile photos" (administrators always) - the same rule as the screens - and
 * a requester must be in one of the key's companies. A photo set here counts as set by
 * hand (source 'api'), so a directory import never replaces it.
 *
 * Unlike the screens, the API works while System -> Profile photos is off: an HR system can
 * load everybody's photo before anyone switches the display on.
 */
require_once dirname(__DIR__, 3) . '/includes/person_photos.php';

/** 404 unless the person exists and (a requester) is in the key's companies. */
function apiPhotoOwner(PDO $conn, array $apiKey, string $type, int $id): void
{
    if (!personPhotosReady($conn)) apiError(409, 'not_ready', 'Run System -> Database Verification first: the profile photo table does not exist yet.');
    if ($type === 'user') {
        if (!apiKeyCanAccessTenantRow($conn, $apiKey, 'users', $id)) apiError(404, 'not_found', 'Requester not found.');
        return;
    }
    $st = $conn->prepare('SELECT 1 FROM analysts WHERE id = ?');
    $st->execute([$id]);
    if (!$st->fetchColumn()) apiError(404, 'not_found', 'Analyst not found.');
}

/** A write needs the same permission the screens ask for (personPhotoCanChange, without the display switch). */
function apiPhotoRequireChange(PDO $conn, array $apiKey, string $type, int $id): void
{
    $aid = (int)($apiKey['analyst_id'] ?? 0);
    if ($type === 'analyst' && $id === $aid && personPhotoSelfAllowed($conn)) return;
    if ($aid > 0 && analystHasCapability($conn, $aid, Cap::TICKETS_PEOPLE_PHOTOS)) return;
    apiError(403, 'forbidden', "The key's analyst needs the Tickets permission \"Upload and remove other people's and analysts' profile photos\".");
}

/** The JSON a photo is described by. */
function apiPhotoDescribe(PDO $conn, string $type, int $id): array
{
    $row = personPhotoRow($conn, $type, $id);
    $base = ($type === 'user' ? '/users/' : '/analysts/') . $id . '/photo/content';
    return [
        'owner_type' => $type,
        'owner_id'   => $id,
        'has_photo'  => $row !== null,
        'source'     => $row['source'] ?? null,   // manual | self | api | entra | ldap
        'updated_at' => $row ? apiIsoDate($row['updated_datetime'] ?? null) : null,
        'content'    => $row ? ['96' => $base . '?size=96', '32' => $base . '?size=32'] : null,
    ];
}

function apiPhotoGet(PDO $conn, array $apiKey, string $type, int $id): void
{
    apiPhotoOwner($conn, $apiKey, $type, $id);
    apiRespond(apiPhotoDescribe($conn, $type, $id));
}

function apiPhotoContent(PDO $conn, array $apiKey, string $type, int $id): void
{
    apiPhotoOwner($conn, $apiKey, $type, $id);
    $p = personPhotoGet($conn, $type, $id, (int)($_GET['size'] ?? 96));
    if (!$p) apiError(404, 'not_found', 'No photo.');
    header('Content-Type: ' . $p['mime']);
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . strlen($p['data']));
    header('Cache-Control: private, no-store');
    $GLOBALS['FREEITSM_API_BYTES'] = strlen($p['data']);
    echo $p['data'];
    exit;
}

/**
 * PUT: the picture is the raw request body - not JSON, not multipart, not base64. The router
 * leaves the body alone for this handler (API_V1_RAW_BODY_HANDLERS in index.php).
 */
function apiPhotoPut(PDO $conn, array $apiKey, string $type, int $id): void
{
    apiPhotoOwner($conn, $apiKey, $type, $id);
    apiPhotoRequireChange($conn, $apiKey, $type, $id);
    $len = isset($_SERVER['CONTENT_LENGTH']) && ctype_digit((string)$_SERVER['CONTENT_LENGTH']) ? (int)$_SERVER['CONTENT_LENGTH'] : 0;
    if ($len > PERSON_PHOTO_MAX_BYTES) apiError(413, 'too_large', 'A photo can be at most 5 MB.');
    $bytes = (string)file_get_contents('php://input', false, null, 0, PERSON_PHOTO_MAX_BYTES + 1);
    if ($bytes === '') apiError(422, 'missing_body', 'Send the picture as the request body (Content-Type image/jpeg, image/png or image/webp).');
    try {
        personPhotoSetByHand($conn, $type, $id, $bytes, 'api', (int)($apiKey['analyst_id'] ?? 0) ?: null);
    } catch (ServiceError $e) { apiFailFromService($e); }
    apiRespond(apiPhotoDescribe($conn, $type, $id));
}

function apiPhotoDelete(PDO $conn, array $apiKey, string $type, int $id): void
{
    apiPhotoOwner($conn, $apiKey, $type, $id);
    apiPhotoRequireChange($conn, $apiKey, $type, $id);
    personPhotoRemove($conn, $type, $id);
    apiRespond(apiPhotoDescribe($conn, $type, $id));
}

// The route handlers: one per route, as routes.php names them.
function apiUsersPhotoGet(PDO $conn, array $apiKey, array $params, array $body): void      { apiPhotoGet($conn, $apiKey, 'user', (int)$params[0]); }
function apiUsersPhotoContent(PDO $conn, array $apiKey, array $params, array $body): void  { apiPhotoContent($conn, $apiKey, 'user', (int)$params[0]); }
function apiUsersPhotoPut(PDO $conn, array $apiKey, array $params, array $body): void      { apiPhotoPut($conn, $apiKey, 'user', (int)$params[0]); }
function apiUsersPhotoDelete(PDO $conn, array $apiKey, array $params, array $body): void   { apiPhotoDelete($conn, $apiKey, 'user', (int)$params[0]); }
function apiAnalystsPhotoGet(PDO $conn, array $apiKey, array $params, array $body): void     { apiPhotoGet($conn, $apiKey, 'analyst', (int)$params[0]); }
function apiAnalystsPhotoContent(PDO $conn, array $apiKey, array $params, array $body): void { apiPhotoContent($conn, $apiKey, 'analyst', (int)$params[0]); }
function apiAnalystsPhotoPut(PDO $conn, array $apiKey, array $params, array $body): void     { apiPhotoPut($conn, $apiKey, 'analyst', (int)$params[0]); }
function apiAnalystsPhotoDelete(PDO $conn, array $apiKey, array $params, array $body): void  { apiPhotoDelete($conn, $apiKey, 'analyst', (int)$params[0]); }
