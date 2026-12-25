<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Deleting a contract (GH #615): the contract page offers Delete, and deleting goes through
 * ContractsService::deleteContract() - which now also clears a purchase order's link (its
 * contract_id has no foreign key, so it was left pointing at nothing) and takes the contract's
 * document links away (the documents stay in the library). Over the real endpoint and page.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<that install> php tests/contract-delete.php
 *
 * ZZ rows, all removed in finally.
 */
chdir(__DIR__ . '/..');
$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void { global $pass, $fail; echo ($ok ? '  [PASS] ' : '  [FAIL] ') . $what . ($ok || $detail === '' ? '' : "  <- $detail") . "\n"; $ok ? $pass++ : $fail++; }
$expected = getenv('FREEITSM_TEST_DATABASE');
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if (!$expected || !$base) { echo "(skipped: set FREEITSM_TEST_DATABASE and FREEITSM_TEST_URL)\n"; exit(0); }
require_once 'config.php';
require_once 'includes/functions.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: config.php does not use $expected)\n"; exit(0); }
$sessDir = rtrim(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp', '/');

$tag = 'ZZCD' . bin2hex(random_bytes(2));
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$sid = 'zzcd' . bin2hex(random_bytes(6));
file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:2:"zz";is_admin|i:1;csrf_token|s:1:"x";');
$http = function (string $path, ?array $post = null) use ($base, $sid) {
    $ch = curl_init("$base/$path");
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_HTTPHEADER => ['X-CSRF-Token: x', 'Content-Type: application/json']];
    if ($post !== null) { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = json_encode($post); }
    curl_setopt_array($ch, $o);
    $b = (string)curl_exec($ch);
    return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), $b, json_decode($b, true)];
};
$cid = 0; $poId = 0; $docId = 0;
try {
    $conn->prepare("INSERT INTO contracts (contract_number, title, is_active) VALUES (?, ?, 1)")->execute([substr("$tag-1", 0, 50), "$tag contract"]);
    $cid = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO purchase_orders (title, contract_id) VALUES (?, ?)")->execute(["$tag PO", $cid]);
    $poId = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO documents (title, original_name, storage_key, mime_type, size_bytes) VALUES (?, ?, ?, 'text/plain', 1)")
         ->execute(["$tag doc", "$tag.txt", "zz/$tag.txt"]);
    $docId = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO document_links (document_id, parent_type, parent_id) VALUES (?, 'contract', ?)")->execute([$docId, $cid]);

    [$code, $body] = $http("contracts/view.php?id=$cid");
    check('the contract page offers Delete', $code === 200 && str_contains($body, 'id="cvDelete"') && str_contains($body, 'function deleteContract()'), (string)$code);

    [$code, , $j] = $http('api/contracts/delete_contract.php', ['id' => $cid]);
    check('deleting it through the page\'s endpoint succeeds', ($j['success'] ?? false) === true, json_encode($j));
    check('the contract is gone', (int)$conn->query("SELECT COUNT(*) FROM contracts WHERE id = $cid")->fetchColumn() === 0);
    $po = $conn->query("SELECT contract_id FROM purchase_orders WHERE id = $poId")->fetchColumn();
    check('the purchase order is kept, and no longer points at the deleted contract', $po === null, var_export($po, true));
    check('the document stays in the library', (int)$conn->query("SELECT COUNT(*) FROM documents WHERE id = $docId")->fetchColumn() === 1);
    check('...but its link to the deleted contract is gone', (int)$conn->query("SELECT COUNT(*) FROM document_links WHERE parent_type = 'contract' AND parent_id = $cid")->fetchColumn() === 0);
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage());
} finally {
    @unlink("$sessDir/sess_$sid");
    if ($docId) { $conn->exec("DELETE FROM document_links WHERE document_id = $docId"); $conn->exec("DELETE FROM documents WHERE id = $docId"); }
    if ($poId) $conn->exec("DELETE FROM purchase_orders WHERE id = $poId");
    if ($cid) $conn->exec("DELETE FROM contracts WHERE id = $cid");
    $left = (int)$conn->query("SELECT COUNT(*) FROM contracts WHERE title LIKE " . $conn->quote("$tag%"))->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM purchase_orders WHERE title LIKE " . $conn->quote("$tag%"))->fetchColumn();
    check('nothing left behind', $left === 0, "$left");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
