<?php
/**
 * Serves a SCORM course's files: lms/play.php/<token>/<path in the package>.
 *
 * Why: includes/lms_content.php. In short - course files are only for the learner
 * the course is for: access is the signed <token> (one learner, one course, 24
 * hours), re-checked against their assignment on every HTML page.
 *
 * TRAP: lms/content/ itself is denied to the web (its .htaccess, and the nginx
 * sample). Never "fix" a broken course by serving that folder again - that makes
 * every course's files public to anyone who guesses its number.
 *
 * The path is read from REQUEST_URI rather than PATH_INFO so Apache (mod_php or
 * PHP-FPM) and nginx (which needs one location line, deploy/nginx/freeitsm.conf)
 * all see the same thing.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/lms_package.php';   // LMS_ALLOWED_EXTENSIONS
require_once __DIR__ . '/../includes/lms_content.php';

/** Stop with a plain status and nothing else. */
function lmsPlayFail(int $code): never
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    echo $code === 404 ? 'Not found' : 'Not allowed';
    exit;
}

// Everything after ".../lms/play.php/" in the address, without the query string.
$uriPath = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
$marker  = '/lms/play.php/';
$pos     = strpos($uriPath, $marker);
if ($pos === false) lmsPlayFail(404);
$rest = substr($uriPath, $pos + strlen($marker));

$slash = strpos($rest, '/');
if ($slash === false) lmsPlayFail(404);
$token = substr($rest, 0, $slash);
$rel   = rawurldecode(substr($rest, $slash + 1));

$who = lmsContentTokenRead($token);
if ($who === null) lmsPlayFail(403);
[$learner, $courseId] = $who;

// No sniffing, and no Referer - the token is in the address and must not travel
// to any other site the course loads from.
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

$conn = connectToDatabase();

// The file: inside lms/content/<course>/, nothing hidden, an allowed type.
if ($rel === '' || str_contains($rel, "\0") || preg_match('#(^|/)\.#', $rel)) lmsPlayFail(404);
$root = realpath(__DIR__ . '/content/' . $courseId);
$file = $root ? realpath($root . '/' . $rel) : false;
if ($root === false || $file === false || !is_file($file)
    || !str_starts_with(str_replace('\\', '/', $file), str_replace('\\', '/', $root) . '/')) {
    lmsPlayFail(404);
}
$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
if (!in_array($ext, LMS_ALLOWED_EXTENSIONS, true)) lmsPlayFail(404);

$mime = lmsContentMime($ext);

if ($ext === 'html' || $ext === 'htm') {
    // A page is where somebody's access is re-checked: an assignment taken away
    // stops the course at the next page, not 24 hours later.
    if (!lmsCanAccessCourse($conn, $learner, $courseId)) lmsPlayFail(403);
    header('Content-Type: ' . $mime);
    header('Cache-Control: private, no-store');
    readfile($file);
    exit;
}

// Everything else, with single byte ranges so video and audio can seek.
$size = filesize($file);
header('Content-Type: ' . $mime);
header('Cache-Control: private, max-age=3600');
header('Accept-Ranges: bytes');
$start = 0;
$end   = $size - 1;
if (isset($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=(\d*)-(\d*)$/', (string)$_SERVER['HTTP_RANGE'], $r) && ($r[1] !== '' || $r[2] !== '')) {
    if ($r[1] === '') {                       // bytes=-500: the last 500
        $start = max(0, $size - (int)$r[2]);
    } else {
        $start = (int)$r[1];
        if ($r[2] !== '') $end = min($end, (int)$r[2]);
    }
    if ($start > $end || $start >= $size) {
        http_response_code(416);
        header('Content-Range: bytes */' . $size);
        exit;
    }
    http_response_code(206);
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
}
header('Content-Length: ' . ($end - $start + 1));
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') exit;

$fh = fopen($file, 'rb');
fseek($fh, $start);
$left = $end - $start + 1;
while ($left > 0 && !feof($fh)) {
    $chunk = fread($fh, (int)min(65536, $left));
    if ($chunk === false) break;
    echo $chunk;
    $left -= strlen($chunk);
}
fclose($fh);
