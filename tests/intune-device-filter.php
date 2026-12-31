<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The Intune import filter - only some owners' devices become assets (GH #512).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> php tests/intune-device-filter.php
 *
 * Runs a device sync the way intuneRunSync() does - the same per-device rule
 * (intuneDeviceAllowed + intuneUpsertDevice), then intuneSettleExcluded() and
 * intuneLinkDevicesToAssets() - over made-up Graph rows, without calling
 * Microsoft. Pins:
 *   - the setting: '' and all three ticked mean "every device"; none ticked is
 *     refused, never "import nothing"; unknown values are dropped;
 *   - an owner Intune reports that is not company/personal counts as unknown;
 *   - with Company-owned only: a new personal device is never written and never
 *     becomes an asset; a personal device imported before is kept, NOT refreshed,
 *     stamped, and its asset listed for checking (and counted once);
 *   - an asset with another device that is still imported is not listed;
 *   - ticking Personal again brings the device back and clears the stamp;
 *   - no filter: nothing is stamped, behaviour as before.
 * Everything runs in a transaction that is rolled back.
 *
 * @wiki Asset-Reconciliation-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/intune.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}

echo "\nIntune: the import filter (GH #512)\n" . str_repeat('=', 70) . "\n";

// --- The setting, no database needed --------------------------------------
ok("'' imports every device", intuneAllowedOwnerTypes('') === null);
ok('never saved imports every device', intuneAllowedOwnerTypes(null) === null);
ok('all three ticked is no filter', intuneAllowedOwnerTypes('company,personal,unknown') === null);
ok('company only', intuneAllowedOwnerTypes('company') === ['company']);
ok('an unknown stored value is dropped, not trusted', intuneAllowedOwnerTypes('company,evil') === ['company']);
ok('a stored value with nothing known means every device, never none', intuneAllowedOwnerTypes('evil') === null);
ok('saving all three stores the empty "no filter" value', intuneCleanOwnerSetting('personal,company,unknown') === '');
ok('saving keeps a fixed order', intuneCleanOwnerSetting(['unknown', 'Company']) === 'company,unknown');
$refused = false;
try { intuneCleanOwnerSetting(''); } catch (InvalidArgumentException $e) { $refused = true; }
ok('saving with nothing ticked is refused', $refused);
ok("Intune's owner 'company' is company", intuneDeviceOwner(['managedDeviceOwnerType' => 'company']) === 'company');
ok('a new value from Microsoft counts as unknown', intuneDeviceOwner(['managedDeviceOwnerType' => 'shared']) === 'unknown');
ok('no owner counts as unknown', intuneDeviceOwner([]) === 'unknown');

// --- A sync over made-up devices -------------------------------------------
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes assets and Intune devices (and rolls them back).\n");
}
if (!intuneExcludedColumnReady($conn)) { echo "  SKIP  run Database Verification first: no intune_devices.excluded_datetime\n"; exit(0); }

$tag = 'zz512-' . bin2hex(random_bytes(4));
$graph = fn(string $key, string $name, string $owner, string $serial) => [
    'id' => "$tag-$key", 'deviceName' => $name, 'managedDeviceOwnerType' => $owner,
    'serialNumber' => $serial, 'operatingSystem' => 'iOS', 'lastSyncDateTime' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600),
];
// One sync, as intuneRunSync() runs it, minus Graph and the steps after linking.
$sync = function (array $rows, ?string $setting) use ($conn, $tag): array {
    // TRAP: real syncs are minutes apart; these run in the same second. A stamp is cleared
    // when the device was upserted SINCE the run started (last_seen_local >= runStart), so
    // without this the previous run's upserts counted as "seen this run" and 7 checks
    // failed on old and new code alike (found 31 Dec 2026, #674). Age them a minute first.
    $conn->prepare("UPDATE intune_devices SET last_seen_local = DATE_SUB(last_seen_local, INTERVAL 1 MINUTE) WHERE intune_id LIKE ?")->execute([$tag . '-%']);
    $runStart = (string)$conn->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
    $owners = intuneAllowedOwnerTypes($setting);
    $leftOut = [];
    foreach ($rows as $row) {
        if (!intuneDeviceAllowed($row, $owners)) { $leftOut[] = (string)$row['id']; continue; }
        intuneUpsertDevice($conn, $row);
    }
    $settled = intuneSettleExcluded($conn, $leftOut, $runStart);
    intuneLinkDevicesToAssets($conn);
    return $settled;
};
$dev = function (string $key) use ($conn, $tag): ?array {
    $s = $conn->prepare("SELECT * FROM intune_devices WHERE intune_id = ?");
    $s->execute(["$tag-$key"]);
    return $s->fetch(PDO::FETCH_ASSOC) ?: null;
};
$listed = function (int $assetId) use ($conn): bool {
    foreach (intuneExcludedAssets($conn, 100000) as $r) if ((int)$r['asset_id'] === $assetId) return true;
    return false;
};

$conn->beginTransaction();
try {
    $laptop = $graph('laptop', 'ZZ512-LAPTOP', 'company', "ZZ512L$tag");
    $phone  = $graph('phone', 'ZZ512-PHONE', 'personal', "ZZ512P$tag");
    $tablet = $graph('tablet', 'ZZ512-TABLET', 'personal', "ZZ512T$tag");
    $guess  = $graph('guess', 'ZZ512-GUESS', 'unknown', "ZZ512G$tag");

    // 1. No filter yet: every device becomes an asset, as before.
    $r = $sync([$laptop, $phone, $guess], '');
    ok('no filter: nothing left out, nothing stamped', $r === ['left_out' => 0, 'newly' => 0, 'back' => 0], json_encode($r));
    $phoneRow = $dev('phone');
    ok('no filter: the personal phone is imported and linked to an asset', $phoneRow && $phoneRow['asset_id'] !== null);
    $phoneAsset = (int)$phoneRow['asset_id'];
    $before = intuneCountExcludedAssets($conn);

    // 2. Company-owned only. The phone changed name in Intune meanwhile.
    $phone['deviceName'] = 'ZZ512-PHONE-RENAMED';
    $r = $sync([$laptop, $phone, $tablet, $guess], 'company');
    ok('company only: phone (known), tablet (new) and the unknown one left out', $r['left_out'] === 3, json_encode($r));
    ok('...two of them had been imported before and are stamped', $r['newly'] === 2, json_encode($r));
    ok('a NEW personal device is never written', $dev('tablet') === null);
    $phoneRow = $dev('phone');
    ok('the phone imported before is kept, still linked to its asset', $phoneRow && (int)$phoneRow['asset_id'] === $phoneAsset);
    ok('...and not refreshed: it keeps its old name', $phoneRow['device_name'] === 'ZZ512-PHONE');
    ok('...stamped as left out', $phoneRow['excluded_datetime'] !== null);
    ok('the company laptop is imported and not stamped', ($l = $dev('laptop')) && $l['excluded_datetime'] === null && $l['asset_id'] !== null);
    ok('the phone\'s asset still exists', (bool)$conn->query("SELECT 1 FROM assets WHERE id = $phoneAsset")->fetchColumn());
    ok('its asset is listed on Maintenance for checking', $listed($phoneAsset));
    ok('the count went up by the two assets', intuneCountExcludedAssets($conn) === $before + 2, (string)intuneCountExcludedAssets($conn));
    $firstStamp = $phoneRow['excluded_datetime'];

    // 3. Same filter again: nothing new to stamp, the first date is kept.
    $conn->exec("UPDATE intune_devices SET excluded_datetime = '2026-01-01 00:00:00' WHERE intune_id = '$tag-phone'");
    $r = $sync([$laptop, $phone, $guess], 'company');
    ok('a second sync stamps nothing new', $r['newly'] === 0, json_encode($r));
    ok('...and keeps the date it was first left out', $dev('phone')['excluded_datetime'] === '2026-01-01 00:00:00');

    // 4. An excluded device that was never linked never becomes an asset later.
    $conn->exec("UPDATE intune_devices SET asset_id = NULL WHERE intune_id = '$tag-guess'");
    $sync([$laptop], 'company');
    ok('a stamped device with no asset gets no new asset', $dev('guess')['asset_id'] === null);

    // 5. An asset with another device that is still imported is not listed.
    $laptopAsset = (int)$dev('laptop')['asset_id'];
    $conn->exec("UPDATE intune_devices SET asset_id = $laptopAsset WHERE intune_id = '$tag-guess'");
    ok('an asset that also has an imported device is not listed', !$listed($laptopAsset));

    // 6. Personal ticked again: the phone comes back.
    $r = $sync([$laptop, $phone], 'company,personal');
    ok('ticking Personal again brings the phone back', $r['back'] >= 1, json_encode($r));
    $phoneRow = $dev('phone');
    ok('...with the stamp cleared and its new name', $phoneRow['excluded_datetime'] === null && $phoneRow['device_name'] === 'ZZ512-PHONE-RENAMED');
    ok('...and its asset is no longer listed', !$listed($phoneAsset));
} catch (Throwable $e) {
    ok('the sync runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    if ($conn->inTransaction()) $conn->rollBack();
}

echo "\n" . str_repeat('-', 70) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
