<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Every step after the Intune fetch leaves a LEFT-OUT device alone (#674, @srinivasansanthosh).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> php tests/intune-excluded-downstream.php
 *
 * A device the import filter (owner today, groups next) now leaves out is stamped
 * intune_devices.excluded_datetime and never upserted again, so its values are FROZEN.
 * No step may act on it: disks, last seen, the app-sync candidates, asset type, the
 * primary user, following the primary user, the hostname rename, the "user is not the
 * holder" Maintenance list, and the dashboard / Report Pack counts.
 *
 * Each step runs twice over the same made-up device and asset: stamped (nothing may
 * change) and then with the stamp cleared - the CONTROL, proving the step really would
 * have acted, so a pass is not a step that did nothing anyway. That is also rule 2: a
 * device that comes back and qualifies is picked up again by every step.
 * Everything runs in a transaction that is rolled back.
 *
 * @wiki Intune-Device-Groups-Design
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/tenancy.php';
require_once __DIR__ . '/../includes/intune.php';
require_once __DIR__ . '/../includes/intune_asset_type.php';
require_once __DIR__ . '/../includes/intune_user_history.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}

echo "\nIntune: a left-out device gets no Intune-driven update (#674)\n" . str_repeat('=', 70) . "\n";

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes assets and Intune devices (and rolls them back).\n");
}
if (!intuneExcludedColumnReady($conn)) { echo "  SKIP  run Database Verification first: no intune_devices.excluded_datetime\n"; exit(0); }

// The helpers themselves.
ok('intuneNotExcludedSql adds the check on the alias given', intuneNotExcludedSql($conn, 'd') === ' AND d.excluded_datetime IS NULL');
ok('intuneInScopeSource keeps the name intune_devices', substr(intuneInScopeSource($conn), -15) === ' intune_devices');

$tag = 'zz674-' . bin2hex(random_bytes(3));
$conn->beginTransaction();
try {
    $tenant = (int)getDefaultTenantId($conn);
    $set = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    // Enough of a configuration for intuneGetSettings(), and the hostname option on.
    foreach (['intune_tenant_id' => 'zz-tenant', 'intune_client_id' => 'zz-client', 'intune_client_secret' => 'zz', 'intune_sync_hostnames' => '1', 'intune_company_id' => (string)$tenant] as $k => $v) $set->execute([$k, $v]);
    // Every kind of device maps to the first active asset type, so typing has something to do.
    $typeId = (int)$conn->query("SELECT id FROM asset_types WHERE is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
    if ($typeId) { $m = []; foreach (IntuneDeviceKind::cases() as $k) $m[$k->value] = $typeId; $set->execute(['intune_type_map', json_encode($m)]); }

    // The asset: untyped, never seen, old name, no holder.
    $conn->prepare("INSERT INTO assets (hostname, tenant_id) VALUES (?, ?)")->execute(["$tag-old", $tenant]);
    $assetId = (int)$conn->lastInsertId();
    // A person the device's Entra object id resolves to (OIDC identity, as the sync matches).
    $oid = '00000000-0000-4000-8000-' . substr(bin2hex(random_bytes(6)), 0, 12);
    $conn->prepare("INSERT INTO users (email, display_name, tenant_id, is_active) VALUES (?, ?, ?, 1)")->execute(["$tag@example.test", "ZZ $tag", $tenant]);
    $userId = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO auth_providers (display_name, issuer_url, client_id, protocol) VALUES (?, 'https://zz.example.test', 'zz', 'oidc')")->execute(["ZZ $tag"]);
    $provId = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO user_sso_identities (user_id, provider_id, subject, source_ref) VALUES (?, ?, ?, ?)")->execute([$userId, $provId, "$tag-sub", $oid]);
    // The device: linked, with a user, storage, a chassis and a recent check-in - then left out.
    $conn->prepare("INSERT INTO intune_devices (intune_id, asset_id, device_name, user_id, operating_system, total_storage_bytes, free_storage_bytes,
                                                last_sync_datetime, raw_json, chassis_type, excluded_datetime)
                    VALUES (?, ?, ?, ?, 'Windows', 256000000000, 100000000000, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR), ?, 'laptop', UTC_TIMESTAMP())")
         ->execute(["$tag-dev", $assetId, "$tag-new", $oid, json_encode(['chassisType' => 'laptop'])]);

    $asset = function () use ($conn, $assetId) {
        $st = $conn->prepare("SELECT hostname, last_seen, asset_type_id FROM assets WHERE id = ?"); $st->execute([$assetId]);
        return $st->fetch(PDO::FETCH_ASSOC);
    };
    $disks = fn() => (int)$conn->query("SELECT COUNT(*) FROM asset_disks WHERE asset_id = $assetId")->fetchColumn();
    $holders = fn() => (int)$conn->query("SELECT COUNT(*) FROM users_assets WHERE asset_id = $assetId")->fetchColumn();
    $candidate = fn() => in_array($assetId, array_map('intval', array_column(intuneGetAppSyncCandidates($conn, 100000), 'asset_id')), true);
    $counted = fn() => (int)$conn->query("SELECT COUNT(*) FROM " . intuneInScopeSource($conn) . " WHERE intune_id = " . $conn->quote("$tag-dev"))->fetchColumn();
    $runAll = function () use ($conn) {
        intuneLinkDevicesToAssets($conn);    // the hostname rename (sync_hostnames on)
        intuneRefreshLastSeen($conn);
        intuneSyncDisks($conn);
        intuneApplyAssetTypes($conn);
        intuneAssignPrimaryUsers($conn);
    };

    echo "\nLeft out (stamped)\n";
    $runAll();
    $a = $asset();
    ok('hostname: not renamed to the frozen Intune name', $a['hostname'] === "$tag-old", $a['hostname']);
    ok('last seen: not moved by the frozen check-in', $a['last_seen'] === null, (string)$a['last_seen']);
    ok('disks: none written from the frozen storage', $disks() === 0, (string)$disks());
    ok('asset type: not set from the frozen chassis', $a['asset_type_id'] === null, (string)$a['asset_type_id']);
    ok('primary user: no holder assigned', $holders() === 0, (string)$holders());
    ok('app sync: not a candidate, so never read from Graph', !$candidate());
    ok('dashboard / Report Packs: not counted', $counted() === 0);

    // Holder set by hand to someone else: the frozen user is not a "disagreement" while left out.
    $conn->prepare("INSERT INTO users (email, display_name, tenant_id, is_active) VALUES (?, ?, ?, 1)")->execute(["$tag-b@example.test", "ZZ $tag B", $tenant]);
    $otherId = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO users_assets (user_id, asset_id) VALUES (?, ?)")->execute([$otherId, $assetId]);
    ok('Maintenance: not listed as "Intune user is not the holder"', intuneAssetsWithDifferentUserFor($conn, $assetId) === []);
    $conn->prepare("DELETE FROM users_assets WHERE asset_id = ?")->execute([$assetId]);

    echo "\nBack in scope (stamp cleared) - the control\n";
    $conn->prepare("UPDATE intune_devices SET excluded_datetime = NULL WHERE intune_id = ?")->execute(["$tag-dev"]);
    $runAll();
    $a = $asset();
    ok('hostname: renamed', $a['hostname'] === "$tag-new", $a['hostname']);
    ok('last seen: set', $a['last_seen'] !== null);
    ok('disks: written', $disks() > 0, (string)$disks());
    if ($typeId) ok('asset type: set', (int)$a['asset_type_id'] === $typeId, (string)$a['asset_type_id']);
    else echo "  SKIP  asset type: no active asset type to map to\n";
    ok('primary user: assigned', $holders() === 1, (string)$holders());
    ok('app sync: a candidate', $candidate());
    ok('dashboard / Report Packs: counted', $counted() === 1);
    $conn->prepare("DELETE FROM users_assets WHERE asset_id = ?")->execute([$assetId]);
    $conn->prepare("INSERT INTO users_assets (user_id, asset_id) VALUES (?, ?)")->execute([$otherId, $assetId]);
    ok('Maintenance: listed as "Intune user is not the holder"', intuneAssetsWithDifferentUserFor($conn, $assetId) !== []);
} finally {
    $conn->rollBack();
}
$left = (int)$conn->query("SELECT COUNT(*) FROM intune_devices WHERE intune_id LIKE 'zz674-%'")->fetchColumn();
ok('rolled back - nothing left', $left === 0, "$left left");

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
