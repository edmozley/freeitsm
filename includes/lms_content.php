<?php
/**
 * SCORM course files: served through lms/play.php, never straight from lms/content/.
 *
 * WHAT THIS DOES AND DOES NOT DO (decided 13 Dec 2026)
 * ----------------------------------------------------
 * A SCORM package is HTML and JavaScript somebody uploaded, and it RUNS AS
 * FreeITSM: it is framed on the app's own origin with allow-same-origin, because
 * that is how SCORM works - the course reaches into its parent windows for the
 * API (the ADL search starts at window.parent) and many courses' own frames call
 * each other. A full browser sandbox was built and tried: it broke the SCORM
 * standard's own sample course. So the code in a package is trusted, and the
 * protection is WHO MAY UPLOAD ONE: Cap::LMS_SCORM_UPLOAD, administrators only
 * unless a role is given it. Full isolation needs a second web address for course
 * files and is a later, optional setting.
 *
 * What this file adds on top: course files are no longer public. Served from
 * lms/content/ anybody could fetch any course's files by guessing the number.
 * Now lms/content/ is denied to the web and lms/play.php serves the files to a
 * learner with a signed address (lmsContentToken(): one learner, one course,
 * 24 hours), re-checking their access on every page. The token is a folder in
 * the path - lms/play.php/<token>/<file> - so the course's relative links to
 * its own CSS and pictures carry it without the course knowing.
 */

require_once __DIR__ . '/encryption.php';     // getEncryptionKey() - the signing key
require_once __DIR__ . '/lms_access.php';


/**
 * A signed address segment for one learner and one course: a12c7e1765000000s<sig>.
 */
function lmsContentToken(LmsLearner $learner, int $courseId, int $ttl = 86400): string
{
    $payload = ($learner->isAnalyst() ? 'a' : 'p') . $learner->id() . 'c' . $courseId . 'e' . (time() + $ttl);
    return $payload . 's' . lmsContentSign($payload);
}

/** The signature part - HMAC over the payload, with a label so the key is never reused as-is. */
function lmsContentSign(string $payload): string
{
    return substr(hash_hmac('sha256', 'lms-content|' . $payload, getEncryptionKey()), 0, 32);
}

/**
 * Check a token. Returns [LmsLearner, courseId] or null when it is forged,
 * malformed or expired.
 */
function lmsContentTokenRead(string $token): ?array
{
    if (!preg_match('/^([ap])(\d{1,10})c(\d{1,10})e(\d{1,12})s([0-9a-f]{32})$/', $token, $m)) {
        return null;
    }
    $payload = $m[1] . $m[2] . 'c' . $m[3] . 'e' . $m[4];
    if (!hash_equals(lmsContentSign($payload), $m[5]) || (int)$m[4] < time()) {
        return null;
    }
    $learner = $m[1] === 'a' ? LmsLearner::analyst((int)$m[2]) : LmsLearner::user((int)$m[2]);
    return $learner ? [$learner, (int)$m[3]] : null;
}

/** Where a course's launch page is, for the player's iframe. */
function lmsContentLaunchUrl(LmsLearner $learner, int $courseId, string $launchPath): string
{
    // A launch path may carry a query (index.html?lesson=2) - keep that part as written.
    $q = '';
    if (($pos = strpos($launchPath, '?')) !== false) {
        $q = substr($launchPath, $pos);
        $launchPath = substr($launchPath, 0, $pos);
    }
    $parts = array_map('rawurlencode', explode('/', ltrim($launchPath, '/')));
    return BASE_URL . 'lms/play.php/' . lmsContentToken($learner, $courseId) . '/' . implode('/', $parts) . $q;
}

/** Content-Type for a package file by extension; anything unlisted is a download. */
function lmsContentMime(string $ext): string
{
    static $map = [
        'html' => 'text/html', 'htm' => 'text/html', 'xml' => 'application/xml', 'xsd' => 'application/xml',
        'dtd' => 'application/xml-dtd', 'json' => 'application/json', 'txt' => 'text/plain', 'csv' => 'text/csv',
        'vtt' => 'text/vtt', 'srt' => 'text/plain', 'map' => 'application/json',
        'css' => 'text/css', 'js' => 'text/javascript', 'mjs' => 'text/javascript',
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif',
        'svg' => 'image/svg+xml', 'webp' => 'image/webp', 'bmp' => 'image/bmp', 'ico' => 'image/x-icon', 'cur' => 'image/x-icon',
        'mp3' => 'audio/mpeg', 'mp4' => 'video/mp4', 'm4a' => 'audio/mp4', 'm4v' => 'video/mp4', 'wav' => 'audio/wav',
        'ogg' => 'audio/ogg', 'oga' => 'audio/ogg', 'ogv' => 'video/ogg', 'webm' => 'video/webm', 'flac' => 'audio/flac',
        'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'otf' => 'font/otf', 'eot' => 'application/vnd.ms-fontobject',
        'pdf' => 'application/pdf',
    ];
    return $map[$ext] ?? 'application/octet-stream';
}
