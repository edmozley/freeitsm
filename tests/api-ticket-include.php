<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GET /tickets/{id}?include=... (discussion #319): the whole ticket in one call.
 *
 *   - the parts asked for come back under `included`, each as its own endpoint answers
 *     ({data, meta}), and match the separate call exactly (notes);
 *   - a part the key lacks the permission for is {error: forbidden} - the ticket and the
 *     other parts still come back (200);
 *   - an unknown part is {error: unknown_part}; include=all asks for every part;
 *   - with no include the response has no `included` (unchanged);
 *   - the separate calls afterwards still answer normally (the capture flag is off again).
 *
 * Over HTTP with a made-up key; the ticket, note and key are deleted at the end.
 *
 * Run:  FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/api-ticket-include.php http://localhost/freeitsm-prtest
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 400) : '') . "\n"; }
}
echo "\nGET /tickets/{id}?include= (discussion #319)\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at.\n");
$url = rtrim($argv[1] ?? (getenv('FREEITSM_TEST_URL') ?: ''), '/');
if ($url === '') exit("Pass the install URL.\n");

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$tag = 'ZZ319' . bin2hex(random_bytes(3));
$ticket = 0; $key = 0;
try {
    $conn->prepare("INSERT INTO tickets (ticket_number, subject, created_datetime) VALUES (?, ?, UTC_TIMESTAMP())")->execute([$tag, "$tag include"]);
    $ticket = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO ticket_notes (ticket_id, analyst_id, note_text, is_internal, created_datetime) VALUES (?, ?, ?, 1, UTC_TIMESTAMP())")
         ->execute([$ticket, $admin, "$tag note text"]);
    $k = 'fitsm_' . bin2hex(random_bytes(24));
    // tickets + notes + thread - deliberately NOT audit.
    $conn->prepare('INSERT INTO api_keys (name, key_prefix, key_hash, analyst_id, permissions, company_ids, created_datetime) VALUES (?, ?, ?, ?, ?, NULL, UTC_TIMESTAMP())')
         ->execute(["$tag key", substr($k, 0, 12), hash('sha256', $k), $admin,
                    json_encode(['tickets' => ['read'], 'ticket_notes' => ['read'], 'ticket_thread' => ['read']])]);
    $key = (int)$conn->lastInsertId();
    $get = function (string $path) use ($url, $k): array {
        $ch = curl_init("$url/api/v1/index.php?path=" . rawurlencode(strtok($path, '?')) . (strpos($path, '?') !== false ? '&' . substr($path, strpos($path, '?') + 1) : ''));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $k]]);
        $raw = (string)curl_exec($ch);
        return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($raw, true) ?: ['raw' => substr($raw, 0, 300)]];
    };

    [$st, $plain] = $get("/tickets/$ticket");
    ok('no include: 200 and no `included` (unchanged)', $st === 200 && !isset($plain['data']['included']), [$st, array_keys($plain['data'] ?? [])]);

    [$st, $r] = $get("/tickets/$ticket?include=notes,thread,audit,bogus");
    $inc = $r['data']['included'] ?? [];
    ok('with include: 200, the ticket and `included`', $st === 200 && ($r['data']['id'] ?? 0) === $ticket && is_array($inc), [$st, $r]);
    [$st2, $notes] = $get("/tickets/$ticket/notes");
    ok('notes: exactly what GET /tickets/{id}/notes answers', $st2 === 200 && ($inc['notes']['data'] ?? null) === ($notes['data'] ?? 'x') && str_contains(json_encode($inc['notes']), 'note text'), [$inc['notes'] ?? null, $notes]);
    ok('...with its paging meta', isset($inc['notes']['meta']) === isset($notes['meta']));
    ok('thread: data', array_key_exists('data', $inc['thread'] ?? []), $inc['thread'] ?? null);
    ok('audit (no permission): forbidden, the rest still there', ($inc['audit']['error']['code'] ?? '') === 'forbidden', $inc['audit'] ?? null);
    ok('an unknown part: unknown_part', ($inc['bogus']['error']['code'] ?? '') === 'unknown_part', $inc['bogus'] ?? null);

    [$st, $all] = $get("/tickets/$ticket?include=all");
    ok('include=all: every part, each data or error', count($all['data']['included'] ?? []) === 10
        && !array_filter($all['data']['included'], fn($p) => !isset($p['data']) && !isset($p['error'])), array_keys($all['data']['included'] ?? []));

    [$st, $after] = $get("/tickets/$ticket/thread");
    ok('a separate call afterwards answers normally', $st === 200 && isset($after['data']), [$st, $after]);
    [$st, $denied] = $get("/tickets/$ticket/audit");
    ok('...and a separate call without the permission is still a 403', $st === 403, [$st, $denied]);
} finally {
    if ($ticket) {
        $conn->prepare("DELETE FROM ticket_notes WHERE ticket_id = ?")->execute([$ticket]);
        $conn->prepare("DELETE FROM tickets WHERE id = ? AND ticket_number LIKE 'ZZ319%'")->execute([$ticket]);
    }
    if ($key) {
        foreach (['api_key_refusals', 'api_key_rate_limits', 'api_request_log'] as $t) {
            try { $conn->prepare("DELETE FROM $t WHERE api_key_id = ?")->execute([$key]); } catch (Throwable) {}
        }
        $conn->prepare("DELETE FROM api_keys WHERE id = ? AND name LIKE 'ZZ319%'")->execute([$key]);
    }
}
echo "\n" . str_repeat('=', 70) . "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
