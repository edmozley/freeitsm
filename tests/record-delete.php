<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Delete records, with a bin to put them back (GH #530).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<install> php tests/record-delete.php
 *
 * Through api/system/delete_records.php as a signed-in administrator, over ZZ530
 * records removed at the end:
 *   - the preview lists what a delete touches and offers Retire; it changes nothing;
 *   - a delete needs the name typed; it removes the record and its own rows, clears
 *     what outlives it (a ticket keeps its subject, loses the person), and keeps it all
 *     in the bin;
 *   - Restore puts back the record, its rows and the cleared references exactly;
 *   - a restore that would clash (the same email made since) is refused, saying why;
 *   - a person a live directory source still imports is not deleted;
 *   - a non-administrator is turned away.
 *
 * @wiki Delete-Records-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/tenancy.php';
require_once __DIR__ . '/../includes/service_context.php';
require_once __DIR__ . '/../includes/services/assets.php';
require_once __DIR__ . '/../includes/record_delete.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}

echo "\nDelete records, with a bin (GH #530)\n" . str_repeat('=', 72) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') {
    exit("Set FREEITSM_TEST_DATABASE and FREEITSM_TEST_URL (a throwaway install) - this test deletes records and puts them back.\n");
}
if (!recordBinReady($conn)) { echo "  SKIP  run Database Verification first: no record_bin\n"; exit(0); }
$admin  = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$plain  = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 0 ORDER BY id LIMIT 1")->fetchColumn();
$tenant = getActiveTenantId($conn, $admin) ?: null;
$ctx    = new ActorContext($admin, null, 'ui', 'en', 'ZZ');

$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
$sessions = [];
$api = function (int $who, ?array $post = null, string $query = '') use ($url, $sessDir, &$sessions): array {
    if (!isset($sessions[$who])) {
        $sid = 'zz530' . $who . bin2hex(random_bytes(4)); $csrf = bin2hex(random_bytes(32));
        file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $who . ';analyst_name|s:2:"zz";is_admin|i:' . ($who === $GLOBALS['admin'] ? 1 : 0) . ';csrf_token|s:64:"' . $csrf . '";');
        $sessions[$who] = [$sid, $csrf];
    }
    [$sid, $csrf] = $sessions[$who];
    $ch = curl_init("$url/api/system/delete_records.php" . ($query !== '' ? "?$query" : ''));
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60];
    if ($post !== null) $o += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($post), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]];
    curl_setopt_array($ch, $o);
    $raw = (string)curl_exec($ch);
    return (json_decode($raw, true) ?: []) + ['_status' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE)];
};
$count = fn(string $sql) => (int)$conn->query($sql)->fetchColumn();
$touch = fn(array $p, string $tc) => array_values(array_filter($p['touches'] ?? [], fn($t) => "{$t['table']}.{$t['column']}" === $tc))[0] ?? null;

$asset = $person = $ticket = $clash = $imported = $provider = 0;
try {
    // An asset with history, held by a person; a ticket that person raised, linked to the asset.
    $tag = strtoupper(bin2hex(random_bytes(3)));
    $asset = AssetsService::createAsset($conn, $ctx, ['hostname' => "ZZ530-PC-$tag", 'service_tag' => "ZZ530S$tag"], 'test', $tenant);
    $conn->prepare("INSERT INTO users (email, display_name, is_active, tenant_id) VALUES (?, ?, 1, ?)")->execute(["zz530-$tag@example.invalid", "ZZ530 Test Person $tag", $tenant]);
    $person = (int)$conn->lastInsertId();
    AssetsService::assignUser($conn, $ctx, $asset, ['user_id' => $person]);
    $conn->prepare("INSERT INTO user_audit (user_id, analyst_id, field_name, old_value, new_value, created_datetime) VALUES (?, ?, 'ZZ530', NULL, 'made', UTC_TIMESTAMP())")->execute([$person, $admin]);
    $conn->prepare("INSERT INTO tickets (ticket_number, subject, user_id, tenant_id, created_datetime) VALUES (?, 'ZZ530 Printer jam', ?, ?, UTC_TIMESTAMP())")->execute(["ZZ530-$tag", $person, $tenant]);
    $ticket = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO ticket_assets (ticket_id, asset_id) VALUES (?, ?)")->execute([$ticket, $asset]);
    $histBefore = $count("SELECT COUNT(*) FROM asset_history WHERE asset_id = $asset");

    // 1. Find and preview - nothing changes.
    $r = $api($admin, null, 'action=find&type=asset&q=' . rawurlencode("ZZ530-PC-$tag"));
    ok('find: the asset by its name', ($r['records'][0]['id'] ?? 0) === $asset, json_encode($r));
    $p = $api($admin, null, "action=preview&type=asset&id=$asset")['preview'] ?? [];
    ok('preview lists its history, holder and ticket link - all deleted with it', $touch($p, 'asset_history.asset_id')['action'] === 'delete'
        && $touch($p, 'users_assets.asset_id') && $touch($p, 'ticket_assets.asset_id')['action'] === 'delete', json_encode($p['touches'] ?? $p));
    ok('...offers Retire (a retired status)', ($p['retire']['kind'] ?? '') === 'asset_status' || $count("SELECT COUNT(*) FROM asset_status_types WHERE is_retired = 1 AND is_active = 1") === 0, json_encode($p['retire'] ?? null));
    ok('...and changed nothing', $count("SELECT COUNT(*) FROM assets WHERE id = $asset") === 1 && $count("SELECT COUNT(*) FROM asset_history WHERE asset_id = $asset") === $histBefore);

    // 2. The name must be typed.
    $r = $api($admin, ['action' => 'delete', 'type' => 'asset', 'id' => $asset, 'confirm' => 'something else']);
    ok('delete refused without the name typed', empty($r['success']) && ($r['code'] ?? '') === 'confirm_mismatch', json_encode($r));
    ok('a non-administrator is turned away', empty($api($plain, ['action' => 'delete', 'type' => 'asset', 'id' => $asset, 'confirm' => "ZZ530-PC-$tag"])['success'])
        && $count("SELECT COUNT(*) FROM assets WHERE id = $asset") === 1);

    // 3. Delete the asset.
    $r = $api($admin, ['action' => 'delete', 'type' => 'asset', 'id' => $asset, 'confirm' => strtolower("ZZ530-PC-$tag")]);
    $assetBin = (int)($r['bin_id'] ?? 0);
    ok('deleted (the name in any case) into the bin', !empty($r['success']) && $assetBin > 0, json_encode($r));
    ok('...the asset, its history, holder and ticket link are gone',
        $count("SELECT COUNT(*) FROM assets WHERE id = $asset") === 0 && $count("SELECT COUNT(*) FROM asset_history WHERE asset_id = $asset") === 0
        && $count("SELECT COUNT(*) FROM users_assets WHERE asset_id = $asset") === 0 && $count("SELECT COUNT(*) FROM ticket_assets WHERE asset_id = $asset") === 0);
    ok('...the ticket itself is untouched', $count("SELECT COUNT(*) FROM tickets WHERE id = $ticket") === 1);

    // 4. Delete the person: their own rows go, the ticket lets go of them.
    $p = $api($admin, null, "action=preview&type=person&id=$person")['preview'] ?? [];
    ok('person preview: their audit goes, the ticket is cleared', ($touch($p, 'user_audit.user_id')['action'] ?? '') === 'delete' && ($touch($p, 'tickets.user_id')['action'] ?? '') === 'null', json_encode($p['touches'] ?? $p));
    $r = $api($admin, ['action' => 'delete', 'type' => 'person', 'id' => $person, 'confirm' => "ZZ530 Test Person $tag"]);
    $personBin = (int)($r['bin_id'] ?? 0);
    ok('person deleted into the bin', !empty($r['success']) && $personBin > 0, json_encode($r));
    ok('...the ticket keeps its subject and loses the person', $count("SELECT COUNT(*) FROM tickets WHERE id = $ticket AND user_id IS NULL") === 1
        && $count("SELECT COUNT(*) FROM user_audit WHERE user_id = $person") === 0);

    $bin = $api($admin, null, 'action=bin');
    $ids = array_column($bin['entries'] ?? [], 'id');
    ok('the bin lists both, with when they go for good', in_array($assetBin, $ids, true) && in_array($personBin, $ids, true) && !empty($bin['entries'][0]['purge_on']), json_encode(array_slice($bin['entries'] ?? [], 0, 2)));

    // 5. A clash: someone with the same email made since.
    $conn->prepare("INSERT INTO users (email, display_name, is_active, tenant_id) VALUES (?, 'ZZ530 Re-imported', 1, ?)")->execute(["zz530-$tag@example.invalid", $tenant]);
    $clash = (int)$conn->lastInsertId();
    $r = $api($admin, ['action' => 'restore', 'bin_id' => $personBin]);
    ok('restore refused while another person has the same email, saying why', empty($r['success']) && ($r['code'] ?? '') === 'clash' && str_contains((string)($r['error'] ?? ''), 'email'), json_encode($r));
    ok('...and nothing came back half-way', $count("SELECT COUNT(*) FROM users WHERE id = $person") === 0 && $count("SELECT COUNT(*) FROM tickets WHERE id = $ticket AND user_id IS NULL") === 1);
    $conn->exec("DELETE FROM users WHERE id = $clash"); $clash = 0;

    // 6. Restore both - exactly as they were.
    $r = $api($admin, ['action' => 'restore', 'bin_id' => $personBin]);
    ok('person restored: the person, their audit, the ticket naming them again', !empty($r['success'])
        && $count("SELECT COUNT(*) FROM users WHERE id = $person AND display_name = 'ZZ530 Test Person $tag'") === 1
        && $count("SELECT COUNT(*) FROM user_audit WHERE user_id = $person") === 1 && $count("SELECT COUNT(*) FROM tickets WHERE id = $ticket AND user_id = $person") === 1, json_encode($r));
    $r = $api($admin, ['action' => 'restore', 'bin_id' => $assetBin]);
    ok('asset restored: the asset, all its history, its holder and its ticket link', !empty($r['success'])
        && $count("SELECT COUNT(*) FROM assets WHERE id = $asset") === 1 && $count("SELECT COUNT(*) FROM asset_history WHERE asset_id = $asset") === $histBefore
        && $count("SELECT COUNT(*) FROM users_assets WHERE asset_id = $asset AND user_id = $person") === 1 && $count("SELECT COUNT(*) FROM ticket_assets WHERE asset_id = $asset AND ticket_id = $ticket") === 1, json_encode($r));
    $r = $api($admin, ['action' => 'restore', 'bin_id' => $assetBin]);
    ok('a restored entry cannot be restored twice', empty($r['success']) && ($r['code'] ?? '') === 'already_restored', json_encode($r));

    $p = $api($admin, null, "action=preview&type=person&id=$person")['preview'] ?? [];
    ok('the asset they hold is an assignment - removed with them, not left held by nobody', ($touch($p, 'users_assets.user_id')['action'] ?? '') === 'delete', json_encode($p['touches'] ?? $p));

    // 7. Retire instead.
    $r = $api($admin, ['action' => 'retire', 'type' => 'person', 'id' => $person]);
    ok('Retire a person: marked as left, nothing deleted', !empty($r['success']) && $count("SELECT COUNT(*) FROM users WHERE id = $person AND is_active = 0") === 1, json_encode($r));

    // 8. A person a live directory source imports is not deleted.
    $conn->prepare("INSERT INTO auth_providers (display_name, protocol, enabled, sync_enabled) VALUES ('ZZ530 Directory', 'ldap', 1, 1)")->execute();
    $provider = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO users (email, display_name, is_active, is_managed, auth_provider_id, tenant_id) VALUES (?, 'ZZ530 Imported', 1, 1, ?, ?)")->execute(["zz530i-$tag@example.invalid", $provider, $tenant]);
    $imported = (int)$conn->lastInsertId();
    $p = $api($admin, null, "action=preview&type=person&id=$imported")['preview'] ?? [];
    ok('preview says a live source still imports them', str_starts_with((string)($p['blocked'] ?? ''), 'source_imports:'), json_encode($p['blocked'] ?? null));
    $r = $api($admin, ['action' => 'delete', 'type' => 'person', 'id' => $imported, 'confirm' => 'ZZ530 Imported']);
    ok('...and the delete is refused, saying to switch the import off first', empty($r['success']) && str_contains((string)($r['error'] ?? ''), 'still imports'), json_encode($r));
    $conn->exec("UPDATE auth_providers SET sync_enabled = 0 WHERE id = $provider");
    $r = $api($admin, ['action' => 'delete', 'type' => 'person', 'id' => $imported, 'confirm' => 'ZZ530 Imported']);
    ok('once its import is off, it can be deleted', !empty($r['success']), json_encode($r));
    // Past the bin's days: the snapshot goes, the entry stays as the record of the delete.
    $impBin = (int)($r['bin_id'] ?? 0);
    $conn->exec("UPDATE record_bin SET deleted_datetime = UTC_TIMESTAMP() - INTERVAL 400 DAY WHERE id = $impBin");
    $api($admin, null, 'action=bin');   // the tool purges each time it is used
    $r = $api($admin, ['action' => 'restore', 'bin_id' => $impBin]);
    ok('past its days it is purged: listed, but gone for good', empty($r['success']) && ($r['code'] ?? '') === 'purged'
        && $count("SELECT COUNT(*) FROM record_bin WHERE id = $impBin AND snapshot IS NULL AND purged_datetime IS NOT NULL") === 1, json_encode($r));
    $imported = 0;

    // 9. Companies: only when empty (Ed, 5 Dec 2026).
    $dflt = (int)getDefaultTenantId($conn);
    $p = $api($admin, null, "action=preview&type=company&id=$dflt")['preview'] ?? [];
    ok('the Default company cannot be deleted', ($p['blocked'] ?? '') === 'default_company', json_encode($p['blocked'] ?? $p));
    $conn->prepare("INSERT INTO tenants (name, is_default, is_active) VALUES (?, 0, 1)")->execute(["ZZ530 Company $tag"]);
    $company = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO tenant_domains (tenant_id, domain) VALUES (?, ?)")->execute([$company, strtolower("zz530-$tag.example.invalid")]);
    $conn->prepare("INSERT INTO users (email, display_name, is_active, tenant_id) VALUES (?, 'ZZ530 Company Person', 1, ?)")->execute(["zz530c-$tag@example.invalid", $company]);
    $cPerson = (int)$conn->lastInsertId();
    $p = $api($admin, null, "action=preview&type=company&id=$company")['preview'] ?? [];
    $inIt = array_map(fn($c) => "{$c['table']}.{$c['column']}", $p['contents'] ?? []);
    ok('a company with a person in it lists them as still in it, and is refused', ($p['blocked'] ?? '') === 'not_empty' && in_array('users.tenant_id', $inIt, true), json_encode($p));
    ok('...its own domain goes with it (not a reason to refuse)', ($touch($p, 'tenant_domains.tenant_id')['action'] ?? '') === 'delete' && !in_array('tenant_domains.tenant_id', $inIt, true));
    $r = $api($admin, ['action' => 'delete', 'type' => 'company', 'id' => $company, 'confirm' => "ZZ530 Company $tag"]);
    ok('...and the delete is refused while it is not empty', empty($r['success']) && str_contains((string)($r['error'] ?? ''), 'still has records'), json_encode($r));
    $conn->exec("UPDATE users SET tenant_id = $dflt WHERE id = $cPerson");
    $r = $api($admin, ['action' => 'delete', 'type' => 'company', 'id' => $company, 'confirm' => "ZZ530 Company $tag"]);
    $coBin = (int)($r['bin_id'] ?? 0);
    ok('once empty it is deleted, its own settings with it', !empty($r['success']) && $count("SELECT COUNT(*) FROM tenants WHERE id = $company") === 0
        && $count("SELECT COUNT(*) FROM tenant_domains WHERE tenant_id = $company") === 0, json_encode($r));
    $r = $api($admin, ['action' => 'restore', 'bin_id' => $coBin]);
    ok('...and restored with them', !empty($r['success']) && $count("SELECT COUNT(*) FROM tenants WHERE id = $company") === 1
        && $count("SELECT COUNT(*) FROM tenant_domains WHERE tenant_id = $company") === 1, json_encode($r));
    $conn->exec("DELETE FROM tenant_domains WHERE tenant_id = $company");
    $conn->exec("DELETE FROM tenants WHERE id = $company");
    $conn->exec("DELETE FROM users WHERE id = $cPerson");

    $logs = $count("SELECT COUNT(*) FROM system_logs WHERE log_type = 'record_delete' AND details LIKE '%ZZ530%'");
    ok('every retire, delete and restore is in the system log', $logs >= 6, "logs: $logs");
} catch (Throwable $e) {
    ok('the scenario runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    if ($clash) $conn->exec("DELETE FROM users WHERE id = $clash");
    if ($ticket) { $conn->exec("DELETE FROM ticket_assets WHERE ticket_id = $ticket"); $conn->exec("DELETE FROM tickets WHERE id = $ticket"); }
    if ($asset && $count("SELECT COUNT(*) FROM assets WHERE id = $asset")) {
        foreach (['asset_history', 'users_assets', 'ticket_assets'] as $t) $conn->exec("DELETE FROM $t WHERE asset_id = $asset");
        $conn->exec("DELETE FROM assets WHERE id = $asset");
    }
    foreach ([$person, $imported] as $u) if ($u) { $conn->exec("DELETE FROM user_audit WHERE user_id = $u"); $conn->exec("DELETE FROM users_assets WHERE user_id = $u"); $conn->exec("DELETE FROM users WHERE id = $u"); }
    if ($provider) $conn->exec("DELETE FROM auth_providers WHERE id = $provider");
    $conn->exec("DELETE FROM record_bin WHERE record_name LIKE 'ZZ530%'");
    $conn->exec("DELETE FROM system_logs WHERE log_type = 'record_delete' AND details LIKE '%ZZ530%'");
    foreach ($sessions as [$sid]) @unlink("$sessDir/sess_$sid");
    ok('everything it made is gone again', $count("SELECT COUNT(*) FROM assets WHERE hostname LIKE 'ZZ530%'") === 0
        && $count("SELECT COUNT(*) FROM users WHERE display_name LIKE 'ZZ530%'") === 0 && $count("SELECT COUNT(*) FROM record_bin WHERE record_name LIKE 'ZZ530%'") === 0);
}

echo "\n" . str_repeat('-', 72) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
