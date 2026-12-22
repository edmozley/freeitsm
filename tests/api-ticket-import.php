<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * REST API v1 - migrating tickets in (Enterprise readiness roadmap item 1), through the real web
 * server: created_at / closed_at on POST /tickets and POST /tickets/{id}/attachments, both behind
 * tickets.import. A key without it is refused (and nothing is created); dates in the future,
 * closed before created and closed without a closed status are refused; the ticket, its opening
 * message and its history take the original date, and one history row says it was imported; a
 * file is stored through the upload checks and refused when it is not allowed.
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<that install> php tests/api-ticket-import.php
 * Makes ZZ tickets and ZZ API keys, and removes them (and the stored files) in finally.
 */
chdir(__DIR__ . '/..');
$pass = 0; $fail = 0;
function check(string $what, bool $ok, $detail = ''): void { global $pass, $fail; echo ($ok ? '  [PASS] ' : '  [FAIL] ') . $what . ($ok || $detail === '' ? '' : '  <- ' . (is_string($detail) ? $detail : json_encode($detail))) . "\n"; $ok ? $pass++ : $fail++; }

$expected = getenv('FREEITSM_TEST_DATABASE');
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if (!$expected || !$base) { echo "(skipped: set FREEITSM_TEST_DATABASE and FREEITSM_TEST_URL)\n"; exit(0); }
require_once 'config.php';
require_once 'includes/functions.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: config.php does not use $expected)\n"; exit(0); }

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$tag = 'ZZIMP' . bin2hex(random_bytes(2));
$made = ['keys' => [], 'tickets' => []];
$rest = function (string $method, string $path, string $key, ?array $body = null) use ($base): array {
    $ch = curl_init("$base/api/v1/index.php?path=" . rawurlencode($path));
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CUSTOMREQUEST => $method,
          CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Content-Type: application/json']];
    if ($body !== null) $o[CURLOPT_POSTFIELDS] = json_encode($body);
    curl_setopt_array($ch, $o);
    $raw = (string)curl_exec($ch);
    return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($raw, true) ?: ['raw' => substr($raw, 0, 300)]];
};
$key = function (array $perms, string $name) use ($conn, $admin, $tag, &$made): string {
    $k = 'fitsm_' . bin2hex(random_bytes(24));
    $conn->prepare('INSERT INTO api_keys (name, key_prefix, key_hash, analyst_id, permissions, company_ids, rate_limit_per_minute, created_datetime) VALUES (?, ?, ?, ?, ?, NULL, 1000, UTC_TIMESTAMP())')
         ->execute(["$tag $name", substr($k, 0, 12), hash('sha256', $k), $admin, json_encode($perms)]);
    $made['keys'][] = (int)$conn->lastInsertId();
    return $k;
};
$count = function () use ($conn, $tag) { return (int)$conn->query("SELECT COUNT(*) FROM tickets WHERE subject LIKE '$tag%'")->fetchColumn(); };

try {
    $plain = $key(['tickets' => ['read', 'create']], 'plain');
    $imp = $key(['tickets' => ['read', 'create', 'import']], 'import');
    $closed = (int)$conn->query("SELECT id FROM ticket_statuses WHERE is_closed = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $open = (int)$conn->query("SELECT id FROM ticket_statuses WHERE is_closed = 0 ORDER BY is_default DESC, id LIMIT 1")->fetchColumn();
    $base0 = ['requester_email' => strtolower($tag) . '@example.invalid', 'description' => 'Migrated from the old desk'];

    echo "\nThe permission\n";
    [$st, $j] = $rest('POST', '/tickets', $plain, $base0 + ['subject' => "$tag no perm", 'created_at' => '2024-03-01T09:30:00Z']);
    check('created_at without tickets.import is refused', $st === 403, "$st " . json_encode($j));
    check('...and no ticket is made', $count() === 0);
    [$st, $j] = $rest('POST', '/tickets', $plain, $base0 + ['subject' => "$tag plain"]);
    check('an ordinary create still works without it', $st === 201);
    if ($st === 201) $made['tickets'][] = (int)$j['data']['id'];

    echo "\nThe dates\n";
    [$st] = $rest('POST', '/tickets', $imp, $base0 + ['subject' => "$tag future", 'created_at' => '2099-01-01T00:00:00Z']);
    check('a date in the future is refused', $st === 422);
    [$st] = $rest('POST', '/tickets', $imp, $base0 + ['subject' => "$tag order", 'created_at' => '2024-03-02T09:00:00Z', 'closed_at' => '2024-03-01T09:00:00Z', 'status_id' => $closed]);
    check('closed before created is refused', $st === 422);
    [$st] = $rest('POST', '/tickets', $imp, $base0 + ['subject' => "$tag open", 'created_at' => '2024-03-01T09:00:00Z', 'closed_at' => '2024-03-05T09:00:00Z', 'status_id' => $open]);
    check('closed_at with an open status is refused', $st === 422);
    [$st] = $rest('POST', '/tickets', $imp, $base0 + ['subject' => "$tag bad", 'created_at' => 'last tuesday-ish']);
    check('an unreadable date is refused', $st === 422);
    check('...none of them made a ticket', $count() === 1);

    [$st, $j] = $rest('POST', '/tickets', $imp, $base0 + ['subject' => "$tag migrated", 'created_at' => '2024-03-01T09:30:00+01:00', 'closed_at' => '2024-03-04T16:00:00Z', 'status_id' => $closed]);
    check('a migrated ticket is created', $st === 201, "$st " . json_encode($j));
    $tid = (int)($j['data']['id'] ?? 0);
    if ($tid) $made['tickets'][] = $tid;
    $row = $conn->query("SELECT created_datetime, closed_datetime FROM tickets WHERE id = $tid")->fetch(PDO::FETCH_ASSOC) ?: [];
    check('...with its original created date, in UTC', ($row['created_datetime'] ?? '') === '2024-03-01 08:30:00', $row);
    check('...and closed date', ($row['closed_datetime'] ?? '') === '2024-03-04 16:00:00', $row);
    check('the API answers with those dates', str_starts_with((string)($j['data']['created_at'] ?? ''), '2024-03-01T08:30:00'), $j['data']['created_at'] ?? null);
    $em = $conn->query("SELECT received_datetime FROM emails WHERE ticket_id = $tid AND is_initial = 1")->fetchColumn();
    check('the opening message has the original date', $em === '2024-03-01 08:30:00', (string)$em);
    $au = $conn->query("SELECT COUNT(*) FROM ticket_audit WHERE ticket_id = $tid AND field_name = 'Imported'")->fetchColumn();
    check('the history says it was imported', (int)$au === 1);

    echo "\nAttachments\n";
    [$st] = $rest('POST', "/tickets/$tid/attachments", $plain, ['filename' => 'note.txt', 'content_base64' => base64_encode('hello')]);
    check('a key without tickets.import cannot attach', $st === 403);
    [$st, $j] = $rest('POST', "/tickets/$tid/attachments", $imp, ['filename' => 'notes.txt', 'content_base64' => base64_encode("Line one\nLine two\n")]);
    check('a text file is attached', $st === 201 && ($j['data']['filename'] ?? '') === 'notes.txt', "$st " . json_encode($j));
    $att = $conn->query("SELECT a.file_path, a.file_size FROM email_attachments a JOIN emails e ON e.id = a.email_id WHERE e.ticket_id = $tid")->fetch(PDO::FETCH_ASSOC) ?: [];
    check('...on the opening message, and on disk', $att && is_file('tickets/attachments/' . $att['file_path']), $att);
    // A blocked type is refused (policy "reject") or kept QUARANTINED (policy "store") - stored under a
    // name of FreeITSM's own that can never run. Either way, never as shell.php.
    [$st, $j] = $rest('POST', "/tickets/$tid/attachments", $imp, ['filename' => 'shell.php', 'content_base64' => base64_encode('<?php echo 1;')]);
    $safe = $st === 422 || ($st === 201 && !empty($j['data']['quarantined'])
        && !preg_match('/\.php$/i', (string)$conn->query("SELECT file_path FROM email_attachments WHERE id = " . (int)($j['data']['id'] ?? 0))->fetchColumn()));
    check('a PHP file is never stored runnable (refused, or quarantined under another name)', $safe, "$st " . json_encode($j));
    [$st] = $rest('POST', "/tickets/$tid/attachments", $imp, ['filename' => 'x.txt', 'content_base64' => '***not base64***']);
    check('content that is not base64 is refused', $st === 422);
    [$st] = $rest('POST', '/tickets/999999999/attachments', $imp, ['filename' => 'x.txt', 'content_base64' => base64_encode('x')]);
    check('a ticket that does not exist is 404', $st === 404);
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage());
} finally {
    $ids = array_values(array_filter(array_map('intval', array_merge($made['tickets'], $conn->query("SELECT id FROM tickets WHERE subject LIKE '$tag%'")->fetchAll(PDO::FETCH_COLUMN)))));
    if ($ids) {
        $in = implode(',', array_unique($ids));
        foreach ($conn->query("SELECT a.file_path FROM email_attachments a JOIN emails e ON e.id = a.email_id WHERE e.ticket_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN) as $fp) {
            @unlink('tickets/attachments/' . $fp);
        }
        $conn->exec("DELETE a FROM email_attachments a JOIN emails e ON e.id = a.email_id WHERE e.ticket_id IN ($in)");
        foreach ($conn->query("SELECT TABLE_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'ticket_id' AND TABLE_NAME <> 'tickets'")->fetchAll(PDO::FETCH_COLUMN) as $t) {
            try { $conn->exec("DELETE FROM `$t` WHERE ticket_id IN ($in)"); } catch (Throwable $e) {}
        }
        $conn->exec("DELETE FROM tickets WHERE id IN ($in)");
    }
    try { $conn->exec("DELETE FROM users WHERE email = '" . strtolower($tag) . "@example.invalid'"); } catch (Throwable $e) {}
    foreach ($made['keys'] as $k) $conn->exec("DELETE FROM api_keys WHERE id = " . (int)$k);
    check('nothing left behind', $count() === 0 && (int)$conn->query("SELECT COUNT(*) FROM api_keys WHERE name LIKE '$tag%'")->fetchColumn() === 0);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
