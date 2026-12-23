<?php
/* 🔴 NEVER OVER THE WEB. A test writes to the real tables and only tidies up if it runs
   to the end. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Discussion #603: a purchase order's documents open in the shared viewer (FilesViewer)
 * instead of downloading. The viewer is fed by api/purchase-orders/po.php?action=download
 * &inline=1, so this proves that address over HTTP:
 *   - a PDF and a picture go out as themselves, inline, under the sandbox CSP;
 *   - a Word file and an SVG go out as application/octet-stream attachments - the viewer
 *     draws Word itself, and an SVG (it can carry script) is never handed over as SVG;
 *   - nosniff on every answer; the plain download is still an attachment;
 *   - the inline view is audited as a view, the download as a download;
 *   - the Files module and Purchase orders use ONE allowlist (includes/files/view_types.php).
 *
 * Needs FREEITSM_TEST_URL and FREEITSM_SESS_DIR (the prtest install). Uploads four small
 * files to a ZZ purchase order it makes, and removes the order (and its files) at the end.
 *
 * Run:  php tests/purchase-order-document-view.php
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/purchase_orders.php';
require_once __DIR__ . '/../includes/files/view_types.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}
echo "\nPurchase order documents in the viewer (discussion #603)\n" . str_repeat('=', 70) . "\n";

$base = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
$sessDir = getenv('FREEITSM_SESS_DIR') ?: '';
if ($base === '' || $sessDir === '') { echo "  SKIP  set FREEITSM_TEST_URL and FREEITSM_SESS_DIR\n"; exit(0); }

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$ctx = new ActorContext(1, null, 'ui', 'en', 'Administrator');
$sid = 'zzpov' . bin2hex(random_bytes(6));
$csrf = str_repeat('b', 64);
file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:1;username|s:5:"admin";analyst_name|s:13:"Administrator";is_admin|i:1;csrf_token|s:64:"' . $csrf . '";');
$tmp = sys_get_temp_dir() . '/zzpov_' . bin2hex(random_bytes(3));
@mkdir($tmp);
$poId = 0;

/** One request; returns [status, headers (lower-case name => value), body]. */
function call(string $url, string $sid, ?array $post = null, string $csrf = ''): array {
    $ch = curl_init($url);
    $h = [];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid",
        CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$h) {
            if (strpos($line, ':') !== false) { [$k, $v] = explode(':', $line, 2); $h[strtolower(trim($k))] = trim($v); }
            return strlen($line);
        }]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post, CURLOPT_HTTPHEADER => ['X-CSRF-Token: ' . $csrf]]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    return [$code, $h, (string)$body];
}

try {
    ok('one allowlist: PDF and PNG are on it, SVG is not', isset(FILES_VIEW_INLINE_TYPES['pdf'], FILES_VIEW_INLINE_TYPES['png']) && !isset(FILES_VIEW_INLINE_TYPES['svg']));
    $src = file_get_contents(__DIR__ . '/../api/files/view.php');
    ok('the Files viewer reads the same shared list', strpos($src, "includes/files/view_types.php") !== false && strpos($src, 'const FILES_VIEW_INLINE_TYPES') === false);

    $poId = PurchaseOrdersService::save($conn, $ctx, ['title' => 'ZZPOV document viewer test', 'direction' => 'received', 'party_type' => 'other',
        'party_name' => 'ZZPOV Ltd', 'currency' => 'GBP', 'total' => '1']);
    ok('a ZZ purchase order to attach to', $poId > 0);

    $files = [
        'quote.pdf'   => "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n",
        'photo.png'   => base64_decode('iVBORw0KGg' . 'oAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='),
        'note.docx'   => "PK\x03\x04not really a document",
        'drawing.svg' => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
    ];
    $ids = [];
    foreach ($files as $name => $bytes) {
        file_put_contents("$tmp/$name", $bytes);
        [$code, , $body] = call("$base/api/purchase-orders/po.php", $sid,
            ['action' => 'upload', 'id' => $poId, 'file' => new CURLFile("$tmp/$name", 'application/octet-stream', $name)], $csrf);
        $j = json_decode($body, true);
        foreach (($j['documents'] ?? []) as $d) if ($d['name'] === $name) $ids[$name] = (int)$d['id'];
    }
    ok('four documents uploaded through the real endpoint', count($ids) === 4, json_encode($ids));

    $dl = fn(string $name, bool $inline) => "$base/api/purchase-orders/po.php?action=download&id=$poId&item=" . $ids[$name] . ($inline ? '&inline=1' : '');

    [$c, $h, $b] = call($dl('quote.pdf', true), $sid);
    ok('PDF, viewer address: application/pdf, inline', $c === 200 && ($h['content-type'] ?? '') === 'application/pdf' && ($h['content-disposition'] ?? '') === 'inline', json_encode($h));
    ok('PDF: the bytes are the file', $b === $files['quote.pdf']);
    ok('PDF: sandbox CSP and nosniff', strpos($h['content-security-policy'] ?? '', 'sandbox') === 0 && ($h['x-content-type-options'] ?? '') === 'nosniff');

    [$c, $h] = call($dl('photo.png', true), $sid);
    ok('picture, viewer address: image/png, inline', ($h['content-type'] ?? '') === 'image/png' && ($h['content-disposition'] ?? '') === 'inline');

    [$c, $h, $b] = call($dl('note.docx', true), $sid);
    ok('Word, viewer address: an attachment the viewer draws itself', ($h['content-type'] ?? '') === 'application/octet-stream'
        && ($h['content-disposition'] ?? '') === 'attachment' && $b === $files['note.docx']);

    [$c, $h] = call($dl('drawing.svg', true), $sid);
    ok('SVG is NEVER handed over as SVG (it can carry script)', ($h['content-type'] ?? '') === 'application/octet-stream'
        && ($h['content-disposition'] ?? '') === 'attachment' && strpos($h['content-security-policy'] ?? '', 'sandbox') === 0, json_encode($h));

    [$c, $h] = call($dl('quote.pdf', false), $sid);
    ok('the plain download is unchanged: an attachment with the file name', ($h['content-type'] ?? '') === 'application/octet-stream'
        && strpos($h['content-disposition'] ?? '', 'attachment; filename="quote.pdf"') === 0 && ($h['x-content-type-options'] ?? '') === 'nosniff');

    $aud = $conn->prepare("SELECT action, COUNT(*) FROM files_audit WHERE item_id = ? GROUP BY action");
    $aud->execute([$ids['quote.pdf']]);
    $acts = $aud->fetchAll(PDO::FETCH_KEY_PAIR);
    ok('audited: the viewer as a view, the download as a download', (int)($acts['view'] ?? 0) === 1 && (int)($acts['download'] ?? 0) >= 1, json_encode($acts));

    [$c, , $b] = call("$base/api/purchase-orders/po.php?action=download&id=$poId&item=" . $ids['quote.pdf'] . '&inline=1', 'zznobody' . bin2hex(random_bytes(4)));
    ok('nobody signed in gets nothing', $b !== $files['quote.pdf']);

    $view = file_get_contents(__DIR__ . '/../purchase-orders/view.php');
    ok('the PO page loads the shared viewer', strpos($view, 'files-viewer.js') !== false && strpos($view, 'float-window.js') !== false);
} catch (Throwable $e) {
    ok('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    if ($poId) { try { PurchaseOrdersService::delete($conn, $ctx, $poId); } catch (Throwable $e) { echo "  note: cleanup " . $e->getMessage() . "\n"; } }
    foreach (glob("$tmp/*") ?: [] as $f) @unlink($f);
    @rmdir($tmp);
    @unlink("$sessDir/sess_$sid");
    $left = (int)$conn->query("SELECT COUNT(*) FROM purchase_orders WHERE title = 'ZZPOV document viewer test'")->fetchColumn();
    ok('cleanup: the ZZ purchase order is gone', $left === 0, "$left left");
}
echo str_repeat('-', 70) . "\n  {$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
