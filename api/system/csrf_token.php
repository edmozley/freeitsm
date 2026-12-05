<?php
/**
 * API: the session's current CSRF token, for a page whose own copy is out of date (GH #507).
 *
 * GET -> {success, token}
 *
 * A page gets its token once, when it is drawn (csrfHeadTags()). If the session
 * behind it changes while the page stays open - "Keep me signed in" quietly starts a
 * new session after a browser restores its tabs, for example - the session has a
 * new token and the page still sends the old one, so every Save, Check mail and
 * Assign is refused with "Your page is out of date" until somebody reloads.
 * assets/js/csrf.js asks here when that happens, then sends the request again.
 *
 * TRAP: this must only ever answer this site's own pages. A request another site's
 * page makes says Sec-Fetch-Site: cross-site (or its own Origin) and is refused
 * before anything is read, and the reply is JSON with no CORS header, so another
 * site could not read it even if it got one. Never add this path to
 * CSRF_EXEMPT_PATHS, and never send an Access-Control-Allow-Origin from it.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';   // also restores a "Keep me signed in" session

header('Content-Type: application/json');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

if (csrfSameOrigin() === false) csrfRefuse('origin');

if (!csrfSessionIsAuthenticated()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

$token = csrfToken();
echo json_encode($token !== '' ? ['success' => true, 'token' => $token] : ['success' => false, 'error' => 'No session']);
