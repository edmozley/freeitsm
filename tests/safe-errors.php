<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Failures shown to people say only what was written for them (includes/safe_errors.php).
 *
 *   php tests/safe-errors.php          (files only - no database, runs in CI)
 *
 * 1. safeErrorMessage(): a ServiceError's own words; anything else the generic message.
 * 2. oauthTokenErrorText(): the HTTP status and the OAuth error fields, never the rest of
 *    the provider's reply.
 * 3. The guard: in the portal's endpoints (api/self-service/), the mailbox sign-in callbacks
 *    (auth/) and the analyst endpoints that answered portal-style, every "error" built from an
 *    exception's message sits in a catch (ServiceError ...), and nothing puts a token
 *    endpoint's raw reply into a message. Control: run it against a copy of a file with the
 *    old catch and it names the file.
 */
chdir(__DIR__ . '/..');
require_once 'includes/safe_errors.php';

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  [PASS] $what\n"; }
    else     { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? " - " . substr($detail, 0, 400) : '') . "\n"; }
}

echo "\nsafeErrorMessage()\n";
ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');   // the logged detail is not this test's output
check("a ServiceError's own words are shown", safeErrorMessage(new ServiceError('validation', 'x', 'Say why you are rejecting this request'), 't') === 'Say why you are rejecting this request');
check('any other exception gives the generic message', safeErrorMessage(new Exception("SQLSTATE[42S22]: Unknown column 'x' in /var/www/a.php"), 't') === 'Something went wrong. Please try again.');
check('... an Error too', safeErrorMessage(new TypeError('Argument #1 must be of type int'), 't', 'Generic') === 'Generic');

echo "\noauthTokenErrorText()\n";
$t = oauthTokenErrorText(401, '{"error":"invalid_client","error_description":"AADSTS7000215: Invalid client secret provided.","trace_id":"zz-trace-626","correlation_id":"zz-corr"}');
check('says the status and the OAuth error', strpos($t, 'HTTP 401') !== false && strpos($t, 'invalid_client') !== false && strpos($t, 'AADSTS7000215') !== false, $t);
check('... and nothing else from the reply', strpos($t, 'zz-trace-626') === false && strpos($t, 'zz-corr') === false, $t);
$t = oauthTokenErrorText(502, '<html>proxy error on internal-host-10.0.0.5</html>');
check('a reply that is not OAuth JSON: the status only', strpos($t, 'internal-host') === false && strpos($t, 'HTTP 502') !== false, $t);

echo "\nThe guard\n";
/** Every place in $src that builds an "error" from an exception's message outside a catch (ServiceError ...). */
function rawMessageLeaks(string $src): array
{
    $bad = [];
    if (!preg_match_all('/=>\s*\$(\w+)->getMessage\(\)/', $src, $m, PREG_OFFSET_CAPTURE)) return [];
    foreach ($m[0] as $i => $hit) {
        $before = substr($src, 0, $hit[1]);
        if (!preg_match_all('/catch\s*\(\s*([\\\\\w|\s]+?)\s+\$' . preg_quote($m[1][$i][0], '/') . '\s*\)/', $before, $c)) { $bad[] = substr_count($before, "\n") + 1; continue; }
        $types = end($c[1]);
        if (trim($types) !== 'ServiceError') $bad[] = substr_count($before, "\n") + 1;
    }
    return $bad;
}
$files = array_merge(glob('api/self-service/*.php'), ['auth/oauth_callback.php', 'auth/google_oauth_callback.php', 'api/knowledge/audit.php']);
// Allowed by name: a try that wraps ONLY uploadStoreFile(), whose messages are written for the
// person uploading ("too large", "not a video") - checked by reading the file, kept narrow.
$allowed = ['api/self-service/upload_recording.php' => 1];
$leaks = [];
foreach ($files as $f) {
    $src = (string)file_get_contents($f);
    $hits = rawMessageLeaks($src);
    if (isset($allowed[$f]) && count($hits) <= $allowed[$f] && strpos($src, 'uploadStoreFile(') !== false) $hits = [];
    foreach ($hits as $line) $leaks[] = "$f:$line";
    if (preg_match('/Response:\s*\'\s*\.\s*\$response|in response:\s*\'\s*\.\s*\$response/', $src)) $leaks[] = "$f: a raw token reply in a message";
}
check('no exception message reaches a person outside catch (ServiceError ...) - ' . count($files) . ' files', !$leaks, implode(', ', $leaks));
$old = "<?php\ntry { x(); } catch (Exception \$e) {\n    echo json_encode(['success' => false, 'error' => \$e->getMessage()]);\n}\n";
check('control: the old catch is caught by the guard', rawMessageLeaks($old) === [3], json_encode(rawMessageLeaks($old)));

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
