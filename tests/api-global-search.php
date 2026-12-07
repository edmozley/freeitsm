<?php
/* 🔴 NEVER OVER THE WEB. A test writes to the real tables. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GET /api/v1/search and the MCP global_search tool: switched off answers 404;
 * switched on, a key gets only what its permissions and companies allow.
 *
 * Needs FREEITSM_TEST_URL (this install as seen from where the test runs, e.g.
 * http://localhost inside the app container). Creates ZZgs API keys and removes
 * them in finally.
 *
 *   php tests/api-global-search.php
 */
require_once __DIR__ . '/support/global-search-fixtures.php';
require_once __DIR__ . '/../includes/search/global.php';

$conn = connectToDatabase();
$pass = 0; $fail = 0;
function check(string $label, $got, $want): void {
    global $pass, $fail;
    if ($got === $want) { $pass++; echo "  ok   $label\n"; return; }
    $fail++;
    echo "  FAIL $label\n         got:  " . var_export($got, true) . "\n         want: " . var_export($want, true) . "\n";
}

$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if ($base === '') { echo "SKIPPED: set FREEITSM_TEST_URL to this install's address.\n"; exit(0); }

$W = 'zzgsapi';
$f = [];
$keys = [];
$snap = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = '" . GLOBAL_SEARCH_SETTING . "'")->fetchColumn();
try {
    $f = gsFixtures($conn, $W);
    $analyst = $f['analyst']['full'];

    /** A ZZgs key with these permissions and companies; returns the raw key. */
    $mkKey = function (array $perms, ?array $companies) use ($conn, $analyst, &$keys): string {
        $raw = 'zzgs_' . bin2hex(random_bytes(20));
        $conn->prepare("INSERT INTO api_keys (name, key_prefix, key_hash, analyst_id, permissions, company_ids, active) VALUES (?, ?, ?, ?, ?, ?, 1)")
             ->execute(['ZZgs key ' . count($keys), substr($raw, 0, 12), hash('sha256', $raw), $analyst,
                        json_encode($perms), $companies === null ? null : json_encode($companies)]);
        $keys[] = (int)$conn->lastInsertId();
        return $raw;
    };
    $get = function (string $raw, string $query) use ($base): array {
        $ch = curl_init("$base/api/v1/search?" . $query);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => ["Authorization: Bearer $raw"]]);
        $out = (string)curl_exec($ch);
        return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($out, true) ?: ['raw' => substr($out, 0, 300)]];
    };
    $groupsOf = fn(array $body) => array_column($body['data']['groups'] ?? [], 'group');
    $allRead = ['tickets' => ['read'], 'ticket_notes' => ['read'], 'tasks' => ['read'], 'changes' => ['read'], 'problems' => ['read'],
                'contracts' => ['read'], 'projects' => ['read'], 'knowledge' => ['read'], 'documents' => ['read']];
    $all = $mkKey($allRead, null);

    echo "Switch\n";
    $conn->exec("DELETE FROM system_settings WHERE setting_key = '" . GLOBAL_SEARCH_SETTING . "'");
    [$code] = $get($all, 'q=' . $W);
    check('off_returns_404', $code, 404);
    $rootLists = function (string $raw) use ($base): bool {
        $ch = curl_init("$base/api/v1/");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => ["Authorization: Bearer $raw"]]);
        $body = json_decode((string)curl_exec($ch), true) ?: [];
        return in_array('GET /search', $body['data']['endpoints'] ?? [], true);
    };
    check('root_index_hides_search_while_off', $rootLists($all), false);
    globalSearchSettingPut($conn, GLOBAL_SEARCH_SETTING, '1');
    check('...and lists it once on', $rootLists($all), true);

    echo "Requests\n";
    [$code, $body] = $get($all, 'q=');
    check('missing_q_400', $code, 400);
    [$code, $body] = $get($all, 'q=' . $W);
    check('a full key gets 200', $code, 200);
    check('POSITIVE CONTROL: changes are in', in_array('changes', $groupsOf($body), true), true);

    $noCh = $allRead; unset($noCh['changes']);
    [, $body] = $get($mkKey($noCh, null), 'q=' . $W);
    check('key_without_changes_read_gets_no_changes', in_array('changes', $groupsOf($body), true), false);
    check('...but still gets tasks', in_array('tasks', $groupsOf($body), true), true);

    [$code, $body] = $get($mkKey(['tasks' => ['read']], [$f['tenant']['A']]), 'q=' . urlencode("in:tasks $W") . '&limit=100');
    $ids = array_column($body['data']['results'] ?? [], 'id');
    check('key_limited_to_company_a_gets_only_a: A task', in_array($f['task']['A'], $ids, true), true);
    check('...no B task', in_array($f['task']['B'], $ids, true), false);

    [$code, $body] = $get($all, 'q=' . urlencode("in:tasks $W") . '&limit=1');
    $d = $body['data'] ?? [];
    check('single_in_is_flat_with_paging', [$d['group'] ?? null, isset($d['total']), count($d['results'] ?? []), $d['limit'] ?? null, $d['offset'] ?? null],
          ['tasks', true, 1, 1, 0]);
    [$code, $body] = $get($all, 'q=' . urlencode("in:tasks $W") . '&limit=1&offset=1');
    check('...offset moves on', ($body['data']['offset'] ?? null), 1);

    [$code, $body] = $get($mkKey(['ticket_watchers' => ['read']], null), 'q=' . $W);
    check('a key that can read nothing searchable is refused', $code, 403);

    echo "Internal notes\n";
    // A ticket whose only match is an internal note, beside one with a public match.
    $tix = [];
    foreach (['internal' => 1, 'public' => 0] as $k => $internal) {
        $conn->prepare("INSERT INTO tickets (ticket_number, subject, tenant_id, created_datetime) VALUES (?, ?, NULL, UTC_TIMESTAMP())")
             ->execute(['ZZGS-' . bin2hex(random_bytes(3)), "ZZgs $k ticket"]);
        $tix[$k] = (int)$conn->lastInsertId();
        searchCorpusUpsert($conn, ['source_type' => SEARCH_SOURCE_NOTE, 'source_id' => 2100000000 + $tix[$k], 'ticket_id' => $tix[$k],
            'tenant_scope' => SEARCH_SCOPE_DEFAULT, 'is_internal' => $internal, 'title' => 'note', 'body' => "zzgsnote $k"]);
    }
    try {
        $noNotes = $allRead; unset($noNotes['ticket_notes']);
        [, $body] = $get($mkKey($noNotes, null), 'q=' . urlencode('in:tickets zzgsnote') . '&limit=100');
        $ids = array_column($body['data']['results'] ?? [], 'id');
        check('key_without_ticket_notes_read_gets_no_internal_notes', in_array($tix['internal'], $ids, true), false);
        check('...but gets the public match', in_array($tix['public'], $ids, true), true);
        // is_internal means "internal note" on ticket rows but "internal audience" on articles;
        // the article's own visibility rule decides, not ticket_notes.read.
        [, $body] = $get($mkKey($noNotes, null), 'q=' . urlencode("in:knowledge $W") . '&limit=100');
        check('key_without_ticket_notes_read_still_gets_internal_articles',
              in_array($f['article']['shared'], array_column($body['data']['results'] ?? [], 'id'), true), true);
        [, $body] = $get($all, 'q=' . urlencode('in:tickets zzgsnote') . '&limit=100');
        check('POSITIVE CONTROL: with ticket_notes:read the internal one is found', in_array($tix['internal'], array_column($body['data']['results'] ?? [], 'id'), true), true);
        $flags = array_column($body['data']['results'] ?? [], 'internal', 'id');
        check('...flagged internal only where an internal note matched', [$flags[$tix['internal']] ?? 'missing', $flags[$tix['public']] ?? 'missing'], [true, false]);
    } finally {
        foreach ($tix as $t) {
            $conn->prepare("DELETE FROM search_documents WHERE ticket_id = ?")->execute([$t]);
            $conn->prepare("DELETE FROM tickets WHERE id = ?")->execute([$t]);
        }
    }

    echo "MCP\n";
    $mcp = $mkKey(['mcp' => ['read']], null);
    $tools = function () use ($base, $mcp): array {
        $ch = curl_init("$base/api/mcp/");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_POSTFIELDS => json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']),
            CURLOPT_HTTPHEADER => ["Authorization: Bearer $mcp", 'Content-Type: application/json', 'Accept: application/json, text/event-stream']]);
        $out = json_decode((string)curl_exec($ch), true);
        return array_column($out['result']['tools'] ?? [], 'name');
    };
    check('mcp_tool_listed_when_on', in_array('global_search', $tools(), true), true);
    $call = function (string $query) use ($base, $mcp): string {
        $ch = curl_init("$base/api/mcp/");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_POSTFIELDS => json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'global_search', 'arguments' => ['query' => $query]]]),
            CURLOPT_HTTPHEADER => ["Authorization: Bearer $mcp", 'Content-Type: application/json', 'Accept: application/json, text/event-stream']]);
        $out = json_decode((string)curl_exec($ch), true);
        return (string)($out['result']['content'][0]['text'] ?? '');
    };
    check('mcp tool finds a task', str_contains($call($W), 'ZZgs task A'), true);
    $conn->exec("DELETE FROM system_settings WHERE setting_key = '" . GLOBAL_SEARCH_SETTING . "'");
    check('...and is hidden when off', in_array('global_search', $tools(), true), false);

    echo "OpenAPI\n";
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../api/v1/lib/openapi_check.php') . ' 2>&1', $lines, $rc);
    check('openapi_check_passes', $rc, 0);
    if ($rc !== 0) echo '         ' . implode("\n         ", array_filter($lines, fn($l) => str_contains($l, 'FAIL'))) . "\n";
} finally {
    foreach ($keys as $id) $conn->prepare("DELETE FROM api_keys WHERE id = ?")->execute([$id]);
    if ($f) gsFixturesDrop($conn, $f);
    $conn->exec("DELETE FROM system_settings WHERE setting_key = '" . GLOBAL_SEARCH_SETTING . "'");
    if ($snap !== false) globalSearchSettingPut($conn, GLOBAL_SEARCH_SETTING, (string)$snap);
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
