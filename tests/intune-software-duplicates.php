<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Intune software sync: the same app listed twice for one device (found through a client's
 * job log, 9 Dec 2026 - "Duplicate entry ... ux_software_detail_host_app_source" for 94
 * of 166 devices).
 *
 *   - two versions of one app: ONE row, the newer version (10.2 beats 9.8 - compared as
 *     versions, not text);
 *   - the same name in other capitals: one app, one row;
 *   - every other app still written; the count is the rows written;
 *   - a write that fails part way leaves the device's PREVIOUS list exactly as it was
 *     (it used to delete it and write half a list);
 *   - a new application is announced only after the list is committed.
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/intune-software-duplicates.php
 *
 * Makes a ZZ asset and ZZ applications and deletes them again.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/intune.php';

$pass = 0; $fail = 0;
/** Records and prints one PASS or FAIL line. */
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . json_encode($detail) : '') . "\n"; }
}
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if (!$expected = getenv('FREEITSM_TEST_DATABASE')) { echo "Set FREEITSM_TEST_DATABASE.\n"; exit(1); }
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "Wrong database.\n"; exit(1); }
echo "Intune software sync: the same app twice on one device\n";

$tag = 'ZZDUP' . bin2hex(random_bytes(3));
$asset = 0;
$rows = function () use ($conn, &$asset) {
    $s = $conn->prepare("SELECT a.display_name, d.display_version FROM software_inventory_detail d
                           JOIN software_inventory_apps a ON a.id = d.app_id
                          WHERE d.host_id = ? AND d.source = 'intune' ORDER BY a.display_name, d.display_version");
    $s->execute([$asset]);
    return $s->fetchAll(PDO::FETCH_NUM);
};
try {
    $conn->prepare("INSERT INTO assets (hostname) VALUES (?)")->execute([$tag]);
    $asset = (int)$conn->lastInsertId();

    $apps = [
        ['displayName' => "$tag Edge",   'publisher' => 'ZZ Corp', 'version' => '9.8.1'],
        ['displayName' => "$tag Edge",   'publisher' => 'ZZ Corp', 'version' => '10.2.0'],   // the same app, newer
        ['displayName' => "$tag Teams",  'publisher' => 'ZZ Corp', 'version' => '1.0'],
        ['displayName' => strtolower("$tag Teams"), 'publisher' => 'ZZ Corp', 'version' => '1.1'],   // other capitals
        ['displayName' => "$tag Notepad", 'publisher' => null,     'version' => '2.0'],
    ];
    $err = null; $count = null;
    try { $count = intuneUpsertSoftwareForAsset($conn, $asset, $apps); } catch (Throwable $e) { $err = $e->getMessage(); }
    ok('the same app twice no longer fails the device', $err === null, $err);
    $got = $rows();
    $edge = array_values(array_filter($got, fn($r) => stripos($r[0], 'Edge') !== false));
    ok('one Edge row, the newer version (10.2.0, not 9.8.1)', count($edge) === 1 && $edge[0][1] === '10.2.0', $got);
    $teams = array_values(array_filter($got, fn($r) => stripos($r[0], 'Teams') !== false));
    ok('the same name in other capitals is one app, one row', count($teams) === 1, $got);
    ok('every other app is written, and the count is the rows', count($got) === 3 && $count === 3, [$count, $got]);

    // A failure part way, AFTER the delete: a temporary trigger refuses one row (test database only).
    $before = $rows();
    $conn->exec("DROP TRIGGER IF EXISTS zz_dup_fail");
    $conn->exec("CREATE TRIGGER zz_dup_fail BEFORE INSERT ON software_inventory_detail FOR EACH ROW
                 BEGIN IF NEW.display_version = 'ZZFAIL' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'zz forced failure'; END IF; END");
    $bad = [['displayName' => "$tag Fine", 'publisher' => 'ZZ Corp', 'version' => '1'],
            ['displayName' => "$tag Breaks", 'publisher' => 'ZZ Corp', 'version' => 'ZZFAIL']];
    $err = null;
    try { intuneUpsertSoftwareForAsset($conn, $asset, $bad); } catch (Throwable $e) { $err = $e->getMessage(); }
    $conn->exec("DROP TRIGGER IF EXISTS zz_dup_fail");
    ok('a write that fails part way says so', $err !== null);
    ok('...and leaves the previous list exactly as it was', $rows() === $before, ['before' => $before, 'after' => $rows()]);
    ok('...with no transaction left open', !$conn->inTransaction());
} finally {
    if ($conn->inTransaction()) $conn->rollBack();
    $conn->exec("DROP TRIGGER IF EXISTS zz_dup_fail");
    if ($asset) {
        $conn->prepare("DELETE FROM software_inventory_detail WHERE host_id = ?")->execute([$asset]);
        $conn->prepare("DELETE FROM assets WHERE id = ? AND hostname LIKE 'ZZDUP%'")->execute([$asset]);
    }
    $conn->prepare("DELETE FROM software_inventory_apps WHERE display_name LIKE ?")->execute([$tag . '%']);
}
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
