<?php
/* 🔴 NEVER OVER THE WEB. A test writes to the real tables and only tidies up if it runs
   to the end. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * #607: virtual machines -> assets (VmAssetsService, api/assets/vm_assets.php).
 *
 * On a throwaway Proxmox connection with ZZ VMs (no real hypervisor is called):
 *   - the preview: create, link to an asset of the same name, a name over 50 characters,
 *     two VMs of one name, an unknown key - and that it writes nothing;
 *   - creating: the assets, what they are given, the links, the history lines;
 *   - running it again changes nothing (one VM, one asset);
 *   - the Servers rows say which asset each VM is;
 *   - a VM that goes: the asset page says gone, the Servers list of gone VMs has it;
 *   - Retire: refused into a status that is not Retired, done into one that is, and the
 *     asset then leaves the gone list; Unlink;
 *   - a connection that is removed is "source missing", never "gone";
 *   - the after-sync setting: off does nothing, on creates the new VM's asset;
 *   - merging two assets keeps one VM link;
 *   - the endpoint, over HTTP with a forged session (gone list, preview, asset view).
 *
 * Everything is removed in `finally`: the connection (its VMs by cascade), every ZZ asset
 * (links by cascade), the ZZ status, the settings put back as they were.
 *
 * Run:  php tests/vm-assets.php    (FREEITSM_TEST_URL for the HTTP part)
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/tenancy.php';
require_once __DIR__ . '/../includes/services/vm_assets.php';
require_once __DIR__ . '/../includes/services/asset_merge.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}
echo "\nVirtual machines -> assets (#607)\n" . str_repeat('=', 70) . "\n";

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$ctx = new ActorContext(1, null, 'ui', 'en', 'Administrator');
$q = function (string $sql, array $a = []) use ($conn) { $s = $conn->prepare($sql); $s->execute($a); return $s->fetchColumn(); };
if (!VmAssetsService::ready($conn)) { echo "  asset_vm_links is missing - run Database Verification first.\n"; exit(1); }

$tag = 'ZZVM' . strtoupper(bin2hex(random_bytes(2)));
$cid = 0; $statusId = 0;
$multi = isMultiTenant($conn);
$tenant = $multi ? getDefaultTenantId($conn) : null;
$typeId = (int)$q("SELECT id FROM asset_types ORDER BY id LIMIT 1");
$savedSettings = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'vm\\_assets\\_%'")->fetchAll(PDO::FETCH_KEY_PAIR);
$setSetting = fn(string $k, string $v) => $conn->prepare("REPLACE INTO system_settings (setting_key, setting_value) VALUES (?, ?)")->execute([$k, $v]);

try {
    ok('there is an asset type to give the assets', $typeId > 0);
    $conn->prepare("INSERT INTO proxmox_connections (name, host, username) VALUES (?, 'zz.invalid', 'zz')")->execute([$tag]);
    $cid = (int)$conn->lastInsertId();
    $vm = function (int $vmid, string $name, int $memMb = 4096) use ($conn, $cid) {
        $conn->prepare("INSERT INTO proxmox_vms (connection_id, vmid, vm_type, node_name, cluster_name, name, status, vcpus, memory_mb, disk_gb, os_type, last_seen_datetime)
                        VALUES (?, ?, 'qemu', 'zz-node', 'zz-cluster', ?, 'running', 2, ?, 40, 'l26', UTC_TIMESTAMP())")->execute([$cid, $vmid, $name, $memMb]);
        return "proxmox-$cid-$vmid";
    };
    $kNew   = $vm(101, "$tag-NEW");
    $kMatch = $vm(102, "$tag-MATCH");
    $kLong  = $vm(103, "$tag-" . str_repeat('L', 50));
    $kDup1  = $vm(104, "$tag-DUP");
    $kDup2  = $vm(105, "$tag-DUP");
    // An asset that already exists under the second VM's name (an agent or Intune made it).
    $matchId = AssetsService::createAsset($conn, $ctx, ['hostname' => "$tag-MATCH"], 'test', $tenant);
    $opts = ['asset_type_id' => $typeId, 'tenant_id' => $tenant];

    // ── Preview ──────────────────────────────────────────────────────────────
    $before = (int)$q("SELECT COUNT(*) FROM asset_vm_links");
    $plan = VmAssetsService::plan($conn, 1, [$kNew, $kMatch, $kLong, $kDup1, $kDup2, 'proxmox-999999-1'], $opts);
    $by = []; foreach ($plan as $p) { $by[$p['vm_key']] = $p; }
    ok('preview: a new VM will be created', ($by[$kNew]['outcome'] ?? '') === 'create');
    ok('preview: a VM named like an existing asset will be LINKED to it, not duplicated',
        ($by[$kMatch]['outcome'] ?? '') === 'link' && (int)$by[$kMatch]['asset_id'] === $matchId);
    ok('preview: a name over 50 characters is skipped, never cut short', ($by[$kLong]['reason'] ?? '') === 'name_too_long');
    ok('preview: the first of two VMs with one name is created, the second skipped',
        ($by[$kDup1]['outcome'] ?? '') === 'create' && ($by[$kDup2]['reason'] ?? '') === 'same_name');
    ok('preview: an unknown VM is skipped as not found', ($by['proxmox-999999-1']['reason'] ?? '') === 'not_found');
    ok('preview writes nothing', (int)$q("SELECT COUNT(*) FROM asset_vm_links") === $before);

    // ── Create ───────────────────────────────────────────────────────────────
    $r = VmAssetsService::apply($conn, $ctx, 1, [$kNew, $kMatch, $kLong, $kDup1, $kDup2], $opts);
    ok('create: 2 created, 1 linked, 2 skipped, none failed',
        $r['created'] === 2 && $r['linked'] === 1 && $r['skipped'] === 2 && $r['failed'] === 0, json_encode(array_diff_key($r, ['rows' => 1])));
    $newId = (int)$q("SELECT asset_id FROM asset_vm_links WHERE vm_key = ?", [$kNew]);
    $a = $conn->query("SELECT * FROM assets WHERE id = $newId")->fetch(PDO::FETCH_ASSOC);
    ok('the asset has the VM\'s name, the type chosen, Proxmox / Virtual machine, memory in bytes',
        $a && $a['hostname'] === "$tag-NEW" && (int)$a['asset_type_id'] === $typeId && $a['manufacturer'] === 'Proxmox'
        && $a['model'] === 'Virtual machine' && (int)$a['memory'] === 4096 * 1048576, json_encode($a));
    ok('the link says it was created by a person', $q("SELECT linked_how FROM asset_vm_links WHERE vm_key = ?", [$kNew]) === 'created'
        && $q("SELECT linked_how FROM asset_vm_links WHERE vm_key = ?", [$kMatch]) === 'matched');
    ok('the matched asset is linked, not copied', (int)$q("SELECT asset_id FROM asset_vm_links WHERE vm_key = ?", [$kMatch]) === $matchId
        && (int)$q("SELECT COUNT(*) FROM assets WHERE hostname = ?", ["$tag-MATCH"]) === 1);
    ok('History: how the asset was made, and the virtual machine line',
        (int)$q("SELECT COUNT(*) FROM asset_history WHERE asset_id = ? AND field_name = 'asset_created' AND new_value LIKE 'Created from virtual machine%'", [$newId]) === 1
        && (int)$q("SELECT COUNT(*) FROM asset_history WHERE asset_id = ? AND field_name = 'vm_link'", [$newId]) === 1);

    // ── Again: nothing changes ───────────────────────────────────────────────
    $r2 = VmAssetsService::apply($conn, $ctx, 1, [$kNew, $kMatch, $kDup1], $opts);
    ok('running it again creates and links nothing', $r2['created'] === 0 && $r2['linked'] === 0 && $r2['skipped'] === 3);

    // ── Servers rows ─────────────────────────────────────────────────────────
    $rows = serversCollect($conn, 1)['servers'];
    VmAssetsService::annotate($conn, 1, $rows);
    $row = array_values(array_filter($rows, fn($s) => $s['vm_id'] === $kNew))[0] ?? null;
    $longRow = array_values(array_filter($rows, fn($s) => $s['vm_id'] === $kLong))[0] ?? null;
    ok('the Servers row names its asset', $row && ($row['asset']['id'] ?? 0) === $newId && $row['asset']['name'] === "$tag-NEW");
    ok('a VM with no asset says so (null)', $longRow && array_key_exists('asset', $longRow) && $longRow['asset'] === null);

    // ── Present, then gone ───────────────────────────────────────────────────
    $view = VmAssetsService::forAsset($conn, $newId);
    ok('asset page: the VM is present, with its live facts', $view && $view['state'] === 'present' && ($view['vm']['host'] ?? '') === 'zz-node'
        && !array_key_exists('raw_data', $view['vm']));
    $conn->prepare("DELETE FROM proxmox_vms WHERE connection_id = ? AND vmid = 101")->execute([$cid]);   // the sync removed it
    $view = VmAssetsService::forAsset($conn, $newId);
    ok('asset page: the VM has gone, and the name it had is kept', $view && $view['state'] === 'gone' && $view['vm'] === null && $view['link']['vm_name'] === "$tag-NEW");
    $gone = array_column(VmAssetsService::gone($conn, 1), null, 'asset_id');
    ok('the Servers page\'s gone list has it', isset($gone[$newId]) && $gone[$newId]['source_label'] === 'Proxmox');
    ok('a VM still there is not in the gone list', !isset($gone[$matchId]));

    // ── Retire ───────────────────────────────────────────────────────────────
    $plainStatus = (int)$q("SELECT id FROM asset_status_types WHERE is_retired = 0 ORDER BY id LIMIT 1");
    $rr = VmAssetsService::retire($conn, $ctx, 1, [$newId], $plainStatus, 'x');
    ok('Retire refuses a status that is not ticked Retired', $rr['retired'] === 0 && count($rr['failed']) === 1);
    $conn->prepare("INSERT INTO asset_status_types (name, is_retired, display_order) VALUES (?, 1, 999)")->execute(["$tag Retired"]);
    $statusId = (int)$conn->lastInsertId();
    $assetTenant = $q("SELECT tenant_id FROM assets WHERE id = ?", [$newId]);
    ok('the asset page offers the Retired status',
        in_array($statusId, array_column(VmAssetsService::retiredStatuses($conn, $assetTenant === null ? null : (int)$assetTenant), 'id'), true));
    $rr = VmAssetsService::retire($conn, $ctx, 1, [$newId], $statusId, 'VM removed from Proxmox');
    $a = $conn->query("SELECT asset_status_id, retired_datetime, retired_reason FROM assets WHERE id = $newId")->fetch(PDO::FETCH_ASSOC);
    ok('Retire moves it into the Retired status, stamps the date and keeps the reason',
        $rr['retired'] === 1 && (int)$a['asset_status_id'] === $statusId && $a['retired_datetime'] !== null && $a['retired_reason'] === 'VM removed from Proxmox', json_encode($a));
    ok('a retired asset leaves the gone list', !isset(array_column(VmAssetsService::gone($conn, 1), null, 'asset_id')[$newId]));
    ok('the link stays as the record of which VM it was', (int)$q("SELECT COUNT(*) FROM asset_vm_links WHERE asset_id = ?", [$newId]) === 1);

    // ── Unlink ───────────────────────────────────────────────────────────────
    VmAssetsService::unlink($conn, $ctx, 1, $matchId);
    ok('Unlink ends the link and says so in History', (int)$q("SELECT COUNT(*) FROM asset_vm_links WHERE asset_id = ?", [$matchId]) === 0
        && (int)$q("SELECT COUNT(*) FROM asset_history WHERE asset_id = ? AND field_name = 'vm_link' AND new_value IS NULL", [$matchId]) === 1);
    $again = VmAssetsService::plan($conn, 1, [$kMatch], $opts);
    ok('after Unlink the VM can be linked again', ($again[0]['outcome'] ?? '') === 'link');

    // ── The after-sync setting ───────────────────────────────────────────────
    $kAuto = $vm(106, "$tag-AUTO", 2048);
    $setSetting('vm_assets_auto', '0'); $setSetting('vm_assets_auto_type_id', (string)$typeId);
    ok('after-sync, setting off: does nothing', VmAssetsService::afterSync($conn, 'proxmox', $cid) === null);
    $setSetting('vm_assets_auto', '1');
    $setSetting('vm_assets_auto_tenant_id', (string)($tenant ?? ''));
    $auto = VmAssetsService::afterSync($conn, 'proxmox', $cid);
    // NEW (gone), MATCH (unlinked -> linked), DUP1 linked already, DUP2 same name as a linked asset with a VM, LONG too long, AUTO new.
    ok('after-sync, setting on: the new VM becomes an asset, the unlinked match is linked',
        $auto && $auto['created'] === 1 && $auto['linked'] === 1 && $auto['failed'] === 0, json_encode($auto));
    ok('...marked as made by the sync', $q("SELECT linked_how FROM asset_vm_links WHERE vm_key = ?", [$kAuto]) === 'auto');
    ok('the sync message sentence says what it did', VmAssetsService::afterSyncSentence($auto) === ' Virtual machines: 1 new asset(s) created, 1 linked to existing assets.');
    $dup2 = VmAssetsService::plan($conn, null, [$kDup2], $opts);
    ok('a second VM of a name whose asset already has a VM is never linked to it', ($dup2[0]['reason'] ?? '') === 'asset_has_vm');

    // ── Merge keeps one VM link ──────────────────────────────────────────────
    $spareId = AssetsService::createAsset($conn, $ctx, ['hostname' => "$tag-SPARE"], 'test', $tenant);
    $autoId = (int)$q("SELECT asset_id FROM asset_vm_links WHERE vm_key = ?", [$kAuto]);
    AssetMergeService::merge($conn, $ctx, $spareId, $autoId);
    ok('merging moves the VM link to the kept asset', (int)$q("SELECT asset_id FROM asset_vm_links WHERE vm_key = ?", [$kAuto]) === $spareId);

    // ── The endpoint over HTTP ───────────────────────────────────────────────
    $base = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
    $sessDir = getenv('FREEITSM_SESS_DIR') ?: '';
    if ($base === '' || $sessDir === '') {
        echo "  SKIP  HTTP checks (set FREEITSM_TEST_URL and FREEITSM_SESS_DIR)\n";
    } else {
        $sid = 'zzvm' . bin2hex(random_bytes(6));
        $csrf = str_repeat('a', 64);
        file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:1;username|s:5:"admin";analyst_name|s:13:"Administrator";is_admin|i:1;csrf_token|s:64:"' . $csrf . '";');
        $call = function (string $path, ?array $body = null) use ($base, $sid, $csrf) {
            $ch = curl_init($base . '/api/assets/' . $path);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid"]);
            if ($body !== null) {
                curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]]);
            }
            $out = curl_exec($ch);
            return json_decode((string)$out, true);
        };
        $h = $call('vm_assets.php?asset_id=' . $spareId);
        ok('HTTP: the asset view', ($h['success'] ?? false) && ($h['vm']['state'] ?? '') === 'present' && ($h['vm']['source_label'] ?? '') === 'Proxmox');
        $h = $call('vm_assets.php', ['action' => 'preview', 'vm_keys' => [$kLong], 'asset_type_id' => $typeId, 'tenant_id' => $tenant]);
        ok('HTTP: the preview', ($h['rows'][0]['reason'] ?? '') === 'name_too_long', json_encode($h));
        $h = $call('get_servers.php');
        $hr = array_values(array_filter($h['servers'] ?? [], fn($s) => $s['vm_id'] === $kAuto))[0] ?? null;
        ok('HTTP: the Servers list carries the Asset column', ($hr['asset']['id'] ?? 0) === $spareId && ($h['vm_assets_ready'] ?? false) === true);
        @unlink("$sessDir/sess_$sid");
    }

    // ── A removed connection is not "gone" ───────────────────────────────────
    $conn->prepare("DELETE FROM proxmox_connections WHERE id = ?")->execute([$cid]);
    $view = VmAssetsService::forAsset($conn, $spareId);
    ok('a connection taken away is "source missing", not gone', $view && $view['state'] === 'source_missing');
    ok('...and its assets are not offered for retirement', !isset(array_column(VmAssetsService::gone($conn, 1), null, 'asset_id')[$spareId]));
    $cid = 0;
} catch (Throwable $e) {
    ok('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    if ($cid) $conn->prepare("DELETE FROM proxmox_connections WHERE id = ?")->execute([$cid]);
    $ids = $conn->prepare("SELECT id FROM assets WHERE hostname LIKE ?");
    $ids->execute([$tag . '-%']);
    foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $id) {
        foreach (['asset_history', 'asset_merges'] as $t) {
            try { $conn->prepare("DELETE FROM $t WHERE " . ($t === 'asset_merges' ? 'into_asset_id' : 'asset_id') . " = ?")->execute([$id]); } catch (Throwable $e) {}
        }
        $conn->prepare("DELETE FROM assets WHERE id = ?")->execute([$id]);
    }
    if ($statusId) $conn->prepare("DELETE FROM asset_status_types WHERE id = ?")->execute([$statusId]);
    $conn->query("DELETE FROM system_settings WHERE setting_key LIKE 'vm\\_assets\\_%'");
    foreach ($savedSettings as $k => $v) $setSetting($k, (string)$v);
    $left = (int)$q("SELECT COUNT(*) FROM assets WHERE hostname LIKE ?", [$tag . '-%']) + (int)$q("SELECT COUNT(*) FROM asset_vm_links WHERE vm_name LIKE ?", [$tag . '-%']);
    ok('cleanup: nothing left behind', $left === 0, "$left rows");
}
echo str_repeat('-', 70) . "\n  {$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
