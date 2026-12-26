<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * GET /tickets/{id}/attachments/{attachment_id}/content (#627), over the real web server: a
 * message's file and a note's document, their bytes and names; the permissions (ticket
 * attachments read AND documents.download); `source` required; and the refusals - an inline
 * picture, another ticket's file, a stored path that leaves tickets/attachments, a file missing
 * from storage. Each download recorded in document_access_log (a message file by
 * email_attachment_id) so the download guard counts it.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<that install> php tests/api-ticket-attachment-content.php
 *
 * Makes ZZ tickets, messages, files, a document and API keys; removes them all in finally.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/service_context.php';
require_once 'includes/services/tickets.php';
require_once 'includes/documents.php';

$expected = getenv('FREEITSM_TEST_DATABASE');
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if (!$expected || !$base) { echo "(skipped: set FREEITSM_TEST_DATABASE and FREEITSM_TEST_URL)\n"; exit(0); }
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: config.php does not use $expected)\n"; exit(0); }

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  [PASS] $what\n"; }
    else     { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? " - " . substr($detail, 0, 300) : '') . "\n"; }
}
$get = function (string $path, string $key) use ($base): array {
    [$p, $q] = array_pad(explode('?', $path, 2), 2, '');
    $ch = curl_init("$base/api/v1/index.php?path=" . rawurlencode($p) . ($q !== '' ? '&' . $q : ''));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key]]);
    $raw = (string)curl_exec($ch);
    $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), substr($raw, $hs), substr($raw, 0, $hs)];
};
$tag = 'ZZ627' . bin2hex(random_bytes(3));
$tickets = []; $keys = []; $emails = []; $docs = []; $files = [];
try {
    $admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $tenant = getDefaultTenantId($conn);
    $user = (int)$conn->query("SELECT id FROM users ORDER BY id LIMIT 1")->fetchColumn();
    $ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
    $t1 = $tickets[] = TicketsService::createTicket($conn, $ctx, $tenant, ['subject' => "$tag main", 'user_id' => $user], null, 'ZZ test');
    $t2 = $tickets[] = TicketsService::createTicket($conn, $ctx, $tenant, ['subject' => "$tag other", 'user_id' => $user], null, 'ZZ test');

    // Message files: a real one, an inline picture, one whose stored path leaves the folder, one missing, one on another ticket.
    $dir = "tickets/attachments/$tag";
    @mkdir($dir, 0775, true);
    file_put_contents($files[] = "$dir/sheet.bin", "$tag message bytes");
    $mail = function (int $t) use ($conn, $tag, &$emails): int {
        $conn->prepare("INSERT INTO emails (ticket_id, subject, direction, received_datetime) VALUES (?, ?, 'inbound', UTC_TIMESTAMP())")->execute([$t, "$tag mail"]);
        return $emails[] = (int)$conn->lastInsertId();
    };
    $m1 = $mail($t1); $m2 = $mail($t2);
    $att = function (int $mail, string $name, string $path, int $inline) use ($conn): int {
        $conn->prepare("INSERT INTO email_attachments (email_id, filename, content_type, file_path, file_size, is_inline) VALUES (?, ?, 'image/svg+xml', ?, 20, ?)")
             ->execute([$mail, $name, $path, $inline]);
        return (int)$conn->lastInsertId();
    };
    $good    = $att($m1, "Q3 \"budget\".xlsx", "$tag/sheet.bin", 0);
    $inline  = $att($m1, 'logo.png', "$tag/sheet.bin", 1);
    $outside = $att($m1, 'config.php', '../../config.php', 0);
    $missing = $att($m1, 'gone.pdf', "$tag/nothing-here.bin", 0);
    $theirs  = $att($m2, 'theirs.txt', "$tag/sheet.bin", 0);

    // A note's document, with its file in document storage.
    $note = TicketsService::createNote($conn, $ctx, $t1, ['text' => "$tag a note", 'is_internal' => true]);
    $noteId = (int)$conn->query("SELECT MAX(id) FROM ticket_notes WHERE ticket_id = $t1")->fetchColumn();
    $key = "zz627/$tag.txt";
    @mkdir(dirname(documentStoragePath($key)), 0775, true);
    file_put_contents($files[] = documentStoragePath($key), "$tag document bytes");
    $conn->prepare("INSERT INTO documents (kind, title, original_name, mime_type, size_bytes, storage_key) VALUES ('file', ?, ?, 'text/plain', ?, ?)")
         ->execute(["$tag doc", "$tag notes.txt", strlen("$tag document bytes"), $key]);
    $docs[] = $doc = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO document_links (document_id, parent_type, parent_id) VALUES (?, 'ticket_note', ?)")->execute([$doc, $noteId]);

    $mkKey = function (array $perms) use ($conn, $admin, &$keys, $tag): string {
        $k = 'fitsm_' . bin2hex(random_bytes(24));
        $conn->prepare('INSERT INTO api_keys (name, key_prefix, key_hash, analyst_id, permissions, company_ids, created_datetime) VALUES (?, ?, ?, ?, ?, NULL, UTC_TIMESTAMP())')
             ->execute(["$tag key", substr($k, 0, 12), hash('sha256', $k), $admin, json_encode($perms)]);
        $keys[] = (int)$conn->lastInsertId();
        return $k;
    };
    $full = $mkKey(['ticket_attachments' => ['read'], 'documents' => ['download']]);
    $noDl = $mkKey(['ticket_attachments' => ['read']]);
    $noTa = $mkKey(['documents' => ['download'], 'tickets' => ['read']]);

    echo "The files\n";
    [$st, $b, $h] = $get("/tickets/$t1/attachments/$good/content?source=message", $full);
    check('a message file: 200, its bytes, as a download named after the file', $st === 200 && $b === "$tag message bytes"
        && stripos($h, 'attachment; filename="Q3 budget.xlsx"') !== false, "$st $h");
    check('...never under the sender\'s content type (it said image/svg+xml): octet-stream, nosniff', stripos($h, 'Content-Type: application/octet-stream') !== false
        && stripos($h, 'nosniff') !== false && stripos($h, 'svg') === false, $h);
    $log = $conn->query("SELECT document_id, email_attachment_id, action, bytes FROM document_access_log WHERE email_attachment_id = $good ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    check('...recorded, by email_attachment_id, with its bytes (so the download guard counts it)', $log && $log['document_id'] === null && $log['action'] === 'download' && (int)$log['bytes'] === strlen("$tag message bytes"), json_encode($log));
    [$st, $b] = $get("/tickets/$t1/attachments/$doc/content?source=note", $full);
    check("a note's document: 200, its bytes", $st === 200 && $b === "$tag document bytes", "$st $b");

    echo "The rules\n";
    [$st] = $get("/tickets/$t1/attachments/$good/content", $full);
    check('source is required (400)', $st === 400);
    [$st] = $get("/tickets/$t1/attachments/$good/content?source=note", $full);
    check('...and the two are numbered apart: a message id as a note is not found (404)', $st === 404);
    [$st] = $get("/tickets/$t1/attachments/$good/content?source=message", $noDl);
    check('a key without documents.download is refused (403)', $st === 403);
    [$st] = $get("/tickets/$t1/attachments/$good/content?source=message", $noTa);
    check('a key without ticket attachments read is refused (403)', $st === 403);
    [$st] = $get("/tickets/$t1/attachments/$inline/content?source=message", $full);
    check('an inline picture is not an attachment (404)', $st === 404);
    [$st] = $get("/tickets/$t1/attachments/$theirs/content?source=message", $full);
    check("another ticket's file is not found through this one (404)", $st === 404);
    [$st, $b] = $get("/tickets/$t1/attachments/$outside/content?source=message", $full);
    check('a stored path that leaves the attachments folder is refused, nothing read (410)', $st === 410 && strpos($b, 'DB_') === false && strpos($b, '<?php') === false, "$st " . substr($b, 0, 80));
    [$st] = $get("/tickets/$t1/attachments/$missing/content?source=message", $full);
    check('a file missing from storage is 410', $st === 410);
    [$st] = $get("/tickets/999999999/attachments/$good/content?source=message", $full);
    check('an unknown ticket is 404', $st === 404);
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($keys) $conn->exec("DELETE FROM api_keys WHERE id IN (" . implode(',', $keys) . ")");
    if ($emails) {
        $in = implode(',', $emails);
        $conn->exec("DELETE FROM document_access_log WHERE email_attachment_id IN (SELECT id FROM email_attachments WHERE email_id IN ($in))");
        $conn->exec("DELETE FROM email_attachments WHERE email_id IN ($in)");
        $conn->exec("DELETE FROM emails WHERE id IN ($in)");
    }
    if ($docs) { $in = implode(',', $docs); $conn->exec("DELETE FROM document_access_log WHERE document_id IN ($in)"); $conn->exec("DELETE FROM document_links WHERE document_id IN ($in)"); $conn->exec("DELETE FROM documents WHERE id IN ($in)"); }
    $tickets = array_values(array_filter(array_map('intval', $tickets)));
    if ($tickets) {
        $in = implode(',', $tickets);
        $tables = $conn->query("SELECT TABLE_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'ticket_id' AND TABLE_NAME <> 'tickets'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $tbl) { try { $conn->exec("DELETE FROM `$tbl` WHERE ticket_id IN ($in)"); } catch (Throwable $x) {} }
        $conn->exec("DELETE FROM tickets WHERE id IN ($in)");
    }
    foreach ($files as $f) @unlink($f);
    @rmdir("tickets/attachments/$tag");
    @rmdir(dirname(documentStoragePath("zz627/x")));
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
