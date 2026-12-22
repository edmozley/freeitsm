<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * A contract's documents in REST v1 (GH #606 - the same shape as a project's, #287).
 *
 * Over HTTP with real API keys, against the install FREEITSM_TEST_URL serves:
 *   - upload a file, add a link, list, retry with client_reference (200, and 409 for
 *     different content), attach an existing document, remove (and the last link
 *     deletes the document);
 *   - the content needs documents.download as well as contracts.read, and the download
 *     is logged with the key and the bytes and counted by the download guard
 *     (shared with projects: apiStreamDocument);
 *   - a document on another contract, an unknown contract and a contract in a company
 *     the key cannot reach are all 404;
 *   - a new document takes the CONTRACT's company, not the key analyst's.
 *
 * Writes a ZZCD analyst, keys, a ZZCD company, contracts and documents; removes all of
 * it in `finally`. The download guard and the rest of the API's threat protection are
 * covered in depth by tests/project-documents-api.php - one check here proves the
 * contract route goes through the same guard.
 *
 * Run: FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<that install> php tests/contract-documents-api.php
 */
chdir(__DIR__ . '/..');
$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void { global $pass, $fail; echo ($ok ? '  [PASS] ' : '  [FAIL] ') . $what . ($ok || $detail === '' ? '' : "  <- $detail") . "\n"; $ok ? $pass++ : $fail++; }

$expected = getenv('FREEITSM_TEST_DATABASE');
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if (!$expected || !$base) { echo "(skipped: set FREEITSM_TEST_DATABASE and FREEITSM_TEST_URL)\n"; exit(0); }
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/services/documents.php';
require_once 'includes/api_security.php';
require_once 'includes/contract_party.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: config.php does not use $expected)\n"; exit(0); }
if (!apiSecurityReady($conn) || !DocumentsService::referenceReady($conn) || !contractTenantReady($conn)) { echo "(skipped: run Database Verification)\n"; exit(1); }

$made = ['analysts' => [], 'keys' => [], 'contracts' => [], 'docs' => [], 'tenants' => []];
$tmp = tempnam(sys_get_temp_dir(), 'zzcd');

$call = function (string $key, string $method, string $path, ?array $json = null, ?string $file = null, array $form = [], string $query = '') use ($base) {
    $ch = curl_init("$base/api/v1/index.php?path=" . rawurlencode($path) . ($query !== '' ? "&$query" : ''));
    $h = ['Authorization: Bearer ' . $key];
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method];
    if ($file !== null) { $o[CURLOPT_POSTFIELDS] = $form + ['file' => new CURLFile($file, 'text/plain', 'zzcd-agreement.txt')]; }
    elseif ($json !== null) { $h[] = 'Content-Type: application/json'; $o[CURLOPT_POSTFIELDS] = json_encode($json); }
    $o[CURLOPT_HTTPHEADER] = $h;
    curl_setopt_array($ch, $o);
    $body = (string)curl_exec($ch);
    return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($body, true), $body];
};
$mkKey = function (int $analystId, array $perms, string $name, ?array $companies = null) use ($conn, &$made) {
    $key = 'fitsm_' . bin2hex(random_bytes(24));
    $conn->prepare('INSERT INTO api_keys (name, key_prefix, key_hash, analyst_id, permissions, company_ids, active, created_datetime) VALUES (?, ?, ?, ?, ?, ?, 1, UTC_TIMESTAMP())')
         ->execute([$name, substr($key, 0, 14), hash('sha256', $key), $analystId, json_encode($perms), $companies === null ? null : json_encode($companies)]);
    $made['keys'][] = (int)$conn->lastInsertId();
    return [$key, (int)$conn->lastInsertId()];
};
$mkContract = function (string $title, ?int $tenantId = null) use ($conn, &$made) {
    $conn->prepare('INSERT INTO contracts (contract_number, title, tenant_id) VALUES (?, ?, ?)')->execute(['ZZCD-' . bin2hex(random_bytes(3)), $title, $tenantId]);
    return $made['contracts'][] = (int)$conn->lastInsertId();
};
$docTenant = function (int $id) use ($conn) {
    $st = $conn->prepare('SELECT tenant_id FROM documents WHERE id = ?'); $st->execute([$id]);
    $v = $st->fetchColumn();
    return $v === null ? null : (int)$v;
};

try {
    // ── Set up ──────────────────────────────────────────────────────────────
    $conn->exec("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants) VALUES ('zzcdkey', '!', 'ZZCD integration', 'zzcdkey@example.invalid', 1, 0, 1, 1)");
    $an = $made['analysts'][] = (int)$conn->lastInsertId();
    $default = getDefaultTenantId($conn);
    $conn->exec("INSERT INTO tenants (name) VALUES ('ZZCD Other company')");   // makes the install multi-company for the test
    $other = $made['tenants'][] = (int)$conn->lastInsertId();
    $c1 = $mkContract('ZZCD Support agreement');
    $c2 = $mkContract('ZZCD Licence agreement');
    $c3 = $mkContract('ZZCD Other company contract', $other);
    [$keyA, $idA] = $mkKey($an, ['contracts' => ['read', 'update'], 'documents' => ['download']], 'ZZCD full');
    [$keyB] = $mkKey($an, ['contracts' => ['read', 'update']], 'ZZCD no download');
    [$keyR] = $mkKey($an, ['contracts' => ['read']], 'ZZCD read only');
    [$keyD] = $mkKey($an, ['contracts' => ['read', 'update']], 'ZZCD default company only', [$default]);
    file_put_contents($tmp, "ZZCD signed agreement\n" . str_repeat('x', 200));

    echo "Filing and reading documents\n";
    [$c, $j] = $call($keyA, 'POST', "/contracts/$c1/documents", null, $tmp, ['title' => 'ZZCD Signed agreement', 'client_reference' => 'zzcd-run-1']);
    $docId = (int)($j['data']['id'] ?? 0); $made['docs'][] = $docId;
    check('upload a file: 201, with its sha256 and a content URL under the contract', $c === 201 && ($j['data']['sha256'] ?? '') === hash_file('sha256', $tmp)
        && ($j['data']['content_url'] ?? '') === "/api/v1/contracts/$c1/documents/$docId/content", "$c " . json_encode($j));
    check('it takes the contract\'s company (the Default company is stored as NULL)', $docTenant($docId) === null);
    [$c, $j] = $call($keyA, 'POST', "/contracts/$c1/documents", null, $tmp, ['title' => 'ZZCD Signed agreement', 'client_reference' => 'zzcd-run-1']);
    check('the same upload again with its client_reference: 200, the same document', $c === 200 && (int)($j['data']['id'] ?? 0) === $docId, "$c " . json_encode($j));
    $tmp2 = $tmp . '.b'; file_put_contents($tmp2, 'something else');
    [$c, $j] = $call($keyA, 'POST', "/contracts/$c1/documents", null, $tmp2, ['client_reference' => 'zzcd-run-1']);
    check('a different file with that reference: 409 reference_conflict', $c === 409 && ($j['error']['code'] ?? '') === 'reference_conflict', "$c " . json_encode($j));
    @unlink($tmp2);
    [$c, $j] = $call($keyA, 'POST', "/contracts/$c1/documents", ['external_url' => 'https://example.com/zzcd-schedule', 'title' => 'ZZCD Schedule link']);
    $linkId = (int)($j['data']['id'] ?? 0); $made['docs'][] = $linkId;
    check('add a link: 201, kind link', $c === 201 && ($j['data']['kind'] ?? '') === 'link', "$c " . json_encode($j));
    [$c] = $call($keyA, 'POST', "/contracts/$c1/documents", ['external_url' => 'javascript:alert(1)']);
    check('a javascript: link is refused (422)', $c === 422, (string)$c);
    [$c, $j] = $call($keyR, 'POST', "/contracts/$c1/documents", ['external_url' => 'https://example.com/zzcd-nope']);
    check('a key with contracts.read only cannot add (403)', $c === 403, "$c " . json_encode($j));
    [$c, $j] = $call($keyA, 'GET', "/contracts/$c1/documents");
    $ids = array_column($j['data'] ?? [], 'id');
    check('list: both, metadata only, with the total', $c === 200 && in_array($docId, $ids) && in_array($linkId, $ids) && ($j['meta']['total'] ?? 0) === 2 && !isset($j['data'][0]['storage_key']), json_encode($j));
    [$c, $j] = $call($keyA, 'GET', "/contracts/$c1/documents", null, null, [], 'client_reference=zzcd-run-1');
    check('list ?client_reference= finds the upload', $c === 200 && count($j['data'] ?? []) === 1 && (int)$j['data'][0]['id'] === $docId);
    check('the app sees it on the contract too (the same documents)', DocumentsService::isOn($conn, $docId, 'contract', $c1));

    echo "Downloading\n";
    [$c, $j] = $call($keyB, 'GET', "/contracts/$c1/documents/$docId/content");
    check('a key without documents.download is refused (403)', $c === 403, "$c " . json_encode($j));
    [$c, , $raw] = $call($keyA, 'GET', "/contracts/$c1/documents/$docId/content");
    check('with it, the exact bytes', $c === 200 && $raw === file_get_contents($tmp), (string)$c);
    $log = $conn->prepare("SELECT api_key_id, bytes FROM document_access_log WHERE document_id = ? AND action = 'download' ORDER BY id DESC LIMIT 1");
    $log->execute([$docId]); $l = $log->fetch(PDO::FETCH_ASSOC);
    check('the download is logged with the key and the bytes', $l && (int)$l['api_key_id'] === $idA && (int)$l['bytes'] === filesize($tmp), json_encode($l));
    [$c, $j] = $call($keyA, 'GET', "/contracts/$c1/documents/$linkId/content");
    check('a link returns its URL as JSON, never a redirect', $c === 200 && ($j['data']['external_url'] ?? '') === 'https://example.com/zzcd-schedule', "$c " . json_encode($j));
    $conn->exec("DELETE FROM api_key_events WHERE api_key_id = $idA");
    $conn->prepare("UPDATE api_keys SET download_limit_files = 1 WHERE id = ?")->execute([$idA]);   // one already today
    [$c, $j] = $call($keyA, 'GET', "/contracts/$c1/documents/$docId/content");
    check('the download guard applies to contract documents (429 over the limit)', $c === 429 && ($j['error']['code'] ?? '') === 'download_limit', "$c " . json_encode($j));
    $conn->exec("UPDATE api_keys SET download_limit_files = NULL WHERE id = $idA");

    echo "What the key cannot reach\n";
    $r = DocumentsService::add($conn, $an, null, 'contract', $c2, ['external_url' => 'https://example.com/zzcd-other', 'title' => 'ZZCD Other']);
    $otherId = $made['docs'][] = $r['id'];
    [$c] = $call($keyA, 'GET', "/contracts/$c1/documents/$otherId/content");
    check('another contract\'s document through this contract: 404', $c === 404, (string)$c);
    [$c] = $call($keyA, 'GET', '/contracts/99999999/documents');
    check('an unknown contract: 404', $c === 404, (string)$c);
    [$c] = $call($keyD, 'GET', "/contracts/$c3/documents");
    check('a contract in a company the key is not limited to: 404', $c === 404, (string)$c);
    [$c] = $call($keyD, 'POST', "/contracts/$c3/documents", ['external_url' => 'https://example.com/zzcd-blocked']);
    check('...and nothing can be added to it (404)', $c === 404, (string)$c);
    [$c, $j] = $call($keyA, 'POST', "/contracts/$c3/documents", ['external_url' => 'https://example.com/zzcd-other-co', 'title' => 'ZZCD Other company doc']);
    $ocId = (int)($j['data']['id'] ?? 0); $made['docs'][] = $ocId;
    check('a key for every company can add to it, and the document takes that contract\'s company', $c === 201 && $docTenant($ocId) === $other, "$c tenant=" . var_export($docTenant($ocId), true));

    echo "Attaching and removing\n";
    [$c, $j] = $call($keyA, 'POST', "/contracts/$c1/documents/$otherId/link");
    check('attach a document the analyst can already see: 201', $c === 201 && (int)($j['data']['id'] ?? 0) === $otherId, "$c " . json_encode($j));
    [$c, $j] = $call($keyA, 'POST', "/contracts/$c1/documents/$otherId/link");
    check('attaching again is harmless: 200', $c === 200, (string)$c);
    [$c, $j] = $call($keyA, 'DELETE', "/contracts/$c1/documents/$otherId");
    check('remove it here: it lives on (still on the other contract)', $c === 200 && ($j['data']['document_deleted'] ?? true) === false, "$c " . json_encode($j));
    [$c, $j] = $call($keyA, 'DELETE', "/contracts/$c1/documents/$linkId");
    check('remove its only link: the document is gone', $c === 200 && ($j['data']['document_deleted'] ?? false) === true, "$c " . json_encode($j));
    [$c] = $call($keyA, 'DELETE', "/contracts/$c1/documents/$linkId");
    check('removing it again: 404', $c === 404, (string)$c);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($made['docs'] as $d) {
        $st = $conn->prepare("SELECT storage_key FROM documents WHERE id = ?"); $st->execute([$d]);
        if ($sk = $st->fetchColumn()) @unlink(documentStoragePath((string)$sk));
        $conn->exec("DELETE FROM document_access_log WHERE document_id = " . (int)$d);
        $conn->exec("DELETE FROM document_links WHERE document_id = " . (int)$d);
        try { require_once 'includes/search/documents_index.php'; searchUnindexDocument($conn, (int)$d); } catch (Throwable $e) {}
        $conn->exec("DELETE FROM documents WHERE id = " . (int)$d);
    }
    foreach ($made['keys'] as $k) { $conn->exec("DELETE FROM api_key_events WHERE api_key_id = $k"); $conn->exec("DELETE FROM api_request_log WHERE api_key_id = $k"); $conn->exec("DELETE FROM api_keys WHERE id = $k"); }
    foreach ($made['contracts'] as $ct) { $conn->exec("DELETE FROM document_links WHERE parent_type = 'contract' AND parent_id = $ct"); $conn->exec("DELETE FROM contracts WHERE id = $ct"); }
    foreach ($made['tenants'] as $t) $conn->exec("DELETE FROM tenants WHERE id = $t");
    foreach ($made['analysts'] as $a) { $conn->exec("DELETE FROM user_preferences WHERE analyst_id = $a"); $conn->exec("DELETE FROM analysts WHERE id = $a"); }
    @unlink($tmp);
    $left = (int)$conn->query("SELECT (SELECT COUNT(*) FROM contracts WHERE title LIKE 'ZZCD%') + (SELECT COUNT(*) FROM api_keys WHERE name LIKE 'ZZCD%') + (SELECT COUNT(*) FROM documents WHERE title LIKE 'ZZCD%') + (SELECT COUNT(*) FROM tenants WHERE name LIKE 'ZZCD%') + (SELECT COUNT(*) FROM analysts WHERE username = 'zzcdkey')")->fetchColumn();
    check('cleanup: nothing named ZZCD is left', $left === 0, "$left left");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
