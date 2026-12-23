<?php
/**
 * Virtual machines -> assets (#607).
 *
 * The Servers page (Assets -> Servers) lists every VM that vCenter, Proxmox, Cloud
 * Director and Hyper-V report, but until now none of them was an asset: an install with
 * a hundred VMs typed a hundred assets in by hand. This turns one VM, or a selection, into
 * assets - and remembers which asset is which VM (asset_vm_links), so it can:
 *   - never make a second asset for the same VM (running it twice is harmless);
 *   - show the VM's live facts on the asset (a Virtual machine tab, read from the source,
 *     never copied - the source stays the authority on what a VM is right now);
 *   - say when a VM has GONE from its source while its asset is still live, and offer to
 *     retire the asset. Offer only: a person decides, and the asset is never retired, moved
 *     or deleted automatically (Ed, 23 December 2026).
 *
 * THE RULES
 * ---------
 * - ONE VM, ONE ASSET, both ways (two UNIQUE keys). vm_key is the Servers row's vm_id,
 *   which is unique across all four sources (includes/servers_list.php).
 * - A PREVIEW FIRST. plan() says, VM by VM, what apply() would do: create, link to an
 *   asset of the same name, already linked, or skip with the reason. apply() re-plans on
 *   the server - it never trusts a list of outcomes sent back by the browser.
 * - THE SAME NAME IN THE SAME COMPANY IS THE SAME ASSET. A server that also runs the
 *   inventory agent, or comes from Intune, is already an asset under its name; it is
 *   LINKED, never duplicated (hostname is unique per company - AssetsService refuses a
 *   duplicate anyway). Only an exact name is matched; nothing is guessed.
 * - A NAME OVER 50 CHARACTERS IS SKIPPED and listed, never cut short: two VMs whose names
 *   share their first 50 characters would otherwise become one asset name.
 * - COMPANY. Hyper-V VMs belong to their connection's company and their asset goes there.
 *   vCenter, Proxmox and Cloud Director record no company, so the person chooses one (the
 *   setting chooses for the after-sync run). The type, status and location must be ones
 *   that company can use - the same check as the New asset dialog.
 * - "GONE" is worked out live, never stored. A link whose VM is no longer reported, while
 *   the source itself is still set up, is gone. vCenter, Proxmox and Cloud Director delete
 *   a VM's row when it vanishes (after their own safety guards); Hyper-V marks it
 *   not_seen_since. A source that was removed altogether is "source_missing", not gone -
 *   taking a connection away is not a sign that every VM on it was deleted.
 * - AFTER EACH SYNC, when Assets -> Settings -> Virtual machines says so (off by default),
 *   every VM not yet an asset is created or linked by the same plan()/apply(), as the
 *   system. It never retires anything.
 *
 * @wiki VM-Assets-Developer-Guide
 */

require_once __DIR__ . '/../service_context.php';
require_once __DIR__ . '/../tenancy.php';
require_once __DIR__ . '/../servers_list.php';
require_once __DIR__ . '/../asset_retirement.php';
require_once __DIR__ . '/../asset_locations.php';
require_once __DIR__ . '/assets.php';

final class VmAssetsService
{
    /** The source keys, and the name each is shown by. */
    public const SOURCES = ['vcenter' => 'vCenter', 'proxmox' => 'Proxmox', 'vcloud' => 'Cloud Director', 'hyperv' => 'Hyper-V'];

    /** What an asset made from a VM says it is. The model says "Virtual machine" for every source. */
    private const MANUFACTURER = ['vcenter' => 'VMware', 'vcloud' => 'VMware', 'proxmox' => 'Proxmox', 'hyperv' => 'Microsoft'];

    /** The most VMs one request may name (a page of 1000 is far beyond any selection). */
    public const MAX_KEYS = 1000;

    /** The system_settings keys of the after-sync setting (Assets -> Settings -> Virtual machines). */
    public const SETTING_KEYS = ['vm_assets_auto', 'vm_assets_auto_tenant_id', 'vm_assets_auto_type_id', 'vm_assets_auto_status_id'];

    private static ?bool $ready = null;

    /** True once Database Verification has made asset_vm_links. Everything is a no-op before. */
    public static function ready(PDO $conn): bool
    {
        if (self::$ready === null) {
            try {
                $conn->query("SELECT 1 FROM asset_vm_links LIMIT 1");
                self::$ready = true;
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    /**
     * The after-sync setting: on/off and what the assets it makes are given.
     *
     * @return array{auto: bool, tenant_id: int, type_id: int, status_id: int}
     */
    public static function settings(PDO $conn): array
    {
        $v = array_fill_keys(self::SETTING_KEYS, '');
        $in = implode(',', array_fill(0, count(self::SETTING_KEYS), '?'));
        $st = $conn->prepare("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ($in)");
        $st->execute(self::SETTING_KEYS);
        foreach ($st->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $val) { $v[$k] = (string)$val; }
        return [
            'auto'      => $v['vm_assets_auto'] === '1',
            'tenant_id' => (int)$v['vm_assets_auto_tenant_id'],
            'type_id'   => (int)$v['vm_assets_auto_type_id'],
            'status_id' => (int)$v['vm_assets_auto_status_id'],
        ];
    }

    // ── Reading links ────────────────────────────────────────────────────────────

    /**
     * Every link with its asset, by vm_key.
     *
     * @return array<string, array> vm_key => link row + asset_name, asset_tag, asset_tenant_id, retired_datetime
     */
    public static function links(PDO $conn): array
    {
        if (!self::ready($conn)) return [];
        $rows = $conn->query(
            "SELECT l.*, a.hostname AS asset_name, a.asset_tag, a.tenant_id AS asset_tenant_id, a.retired_datetime
             FROM asset_vm_links l JOIN assets a ON a.id = l.asset_id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) { $out[(string)$r['vm_key']] = $r; }
        return $out;
    }

    /**
     * Adds 'asset' to each Servers row: null, or what the Asset column shows.
     * An asset in a company the analyst cannot reach is "restricted": no name, no id.
     *
     * @param array $servers  serversCollect()'s rows, changed in place
     */
    public static function annotate(PDO $conn, int $analystId, array &$servers): void
    {
        $links = self::links($conn);
        foreach ($servers as &$s) {
            $l = $links[(string)$s['vm_id']] ?? null;
            if (!$l) { $s['asset'] = null; continue; }
            $s['asset'] = self::canSeeTenant($conn, $analystId, $l['asset_tenant_id'])
                ? ['id' => (int)$l['asset_id'], 'name' => (string)$l['asset_name'], 'tag' => $l['asset_tag'],
                   'retired' => $l['retired_datetime'] !== null, 'restricted' => false]
                : ['restricted' => true];
        }
        unset($s);
    }

    /** NULL is the Default company, as everywhere in Assets. */
    private static function canSeeTenant(PDO $conn, int $analystId, $tenantId): bool
    {
        if (!isMultiTenant($conn)) return true;
        $tid = $tenantId === null ? getDefaultTenantId($conn) : (int)$tenantId;
        return analystCanAccessTenant($conn, $analystId, $tid);
    }

    // ── Plan and apply ───────────────────────────────────────────────────────────

    /**
     * What turning these VMs into assets would do, VM by VM. Writes nothing.
     *
     * @param ?int  $analystId  whose companies Hyper-V VMs are read from; null = the system
     * @param array $vmKeys     the Servers rows' vm_id values
     * @param array $opts       tenant_id (for VMs whose source has no company), asset_type_id,
     *                          asset_status_id, location_id
     * @return list<array{vm_key:string, name:string, source:string, source_name:string, tenant_id:?int,
     *                    outcome:string, reason:?string, asset_id:?int, asset_name:?string}>
     *   outcome: create | link | linked | skip
     */
    public static function plan(PDO $conn, ?int $analystId, array $vmKeys, array $opts): array
    {
        $vmKeys = array_values(array_unique(array_map('strval', $vmKeys)));
        if (count($vmKeys) > self::MAX_KEYS) {
            throw new ServiceError('validation', 'invalid_field', 'At most ' . self::MAX_KEYS . ' virtual machines at a time.');
        }
        $rows = [];
        foreach (serversCollect($conn, $analystId)['servers'] as $s) { $rows[(string)$s['vm_id']] = $s; }
        $links = self::links($conn);
        $linkedAssets = [];
        foreach ($links as $l) { $linkedAssets[(int)$l['asset_id']] = true; }

        $multi = isMultiTenant($conn);
        $default = $multi ? getDefaultTenantId($conn) : null;
        $chosen = !empty($opts['tenant_id']) ? (int)$opts['tenant_id'] : null;
        $lookupOk = [];   // tenant => bool, the chosen type/status/location are that company's
        $claimed = [];    // "tenant|name" already taken by an earlier VM in this run

        $out = [];
        foreach ($vmKeys as $key) {
            $s = $rows[$key] ?? null;
            $p = ['vm_key' => $key, 'name' => $s ? (string)$s['name'] : $key, 'source' => $s['source'] ?? '',
                  'source_name' => $s['source_name'] ?? '', 'tenant_id' => null,
                  'outcome' => 'skip', 'reason' => null, 'asset_id' => null, 'asset_name' => null];
            if (!$s) { $p['reason'] = 'not_found'; $out[] = $p; continue; }
            if (!empty($s['not_seen_since'])) { $p['reason'] = 'not_seen'; $out[] = $p; continue; }
            if (isset($links[$key])) {
                $p['outcome'] = 'linked';
                $p['asset_id'] = (int)$links[$key]['asset_id'];
                $p['asset_name'] = (string)$links[$key]['asset_name'];
                $out[] = $p; continue;
            }
            // The company: a Hyper-V VM's own; otherwise the one chosen.
            $tenant = $s['source'] === 'hyperv' && $multi ? ($s['tenant_id'] ?? $default) : ($multi ? ($chosen ?? null) : null);
            if ($multi && !$tenant) { $p['reason'] = 'no_company'; $out[] = $p; continue; }
            $p['tenant_id'] = $tenant;
            if ($multi && $analystId !== null && !analystCanAccessTenant($conn, $analystId, (int)$tenant)) {
                $p['reason'] = 'company_denied'; $out[] = $p; continue;
            }
            $name = trim((string)$s['name']);
            if ($name === '') { $p['reason'] = 'no_name'; $out[] = $p; continue; }
            if (mb_strlen($name) > 50) { $p['reason'] = 'name_too_long'; $out[] = $p; continue; }
            $claimKey = (int)$tenant . '|' . mb_strtolower($name);
            if (isset($claimed[$claimKey])) { $p['reason'] = 'same_name'; $out[] = $p; continue; }
            if ($multi) {
                $lookupOk[(int)$tenant] ??= self::lookupsFitCompany($conn, (int)$tenant, $opts);
                if (!$lookupOk[(int)$tenant]) { $p['reason'] = 'lookup_wrong_company'; $out[] = $p; continue; }
            }
            // An asset of this name in this company already: link it, unless it has a VM.
            $store = ($tenant !== null && $tenant === $default) ? null : $tenant;
            $m = $conn->prepare("SELECT id, hostname FROM assets WHERE hostname = ? AND tenant_id <=> ?");
            $m->execute([$name, $store]);
            $found = $m->fetchAll(PDO::FETCH_ASSOC);
            $claimed[$claimKey] = true;
            if (count($found) === 1) {
                if (isset($linkedAssets[(int)$found[0]['id']])) { $p['reason'] = 'asset_has_vm'; $out[] = $p; continue; }
                $p['outcome'] = 'link';
                $p['asset_id'] = (int)$found[0]['id'];
                $p['asset_name'] = (string)$found[0]['hostname'];
            } elseif (count($found) > 1) {
                $p['reason'] = 'ambiguous';   // two assets already share the name - never choose
            } else {
                $p['outcome'] = 'create';
            }
            $out[] = $p;
        }
        return $out;
    }

    /** The type, status and location chosen are ones this company may use (New asset's check). */
    private static function lookupsFitCompany(PDO $conn, int $tenantId, array $opts): bool
    {
        foreach ([['asset_type_id', 'asset_types', 'asset_type'], ['asset_status_id', 'asset_status_types', 'asset_status_type']] as [$col, $table, $entity]) {
            if (empty($opts[$col])) continue;
            $ok = array_filter(getTenantConfigRows($conn, $table, $entity, $tenantId, 'id'), fn($r) => (int)$r['id'] === (int)$opts[$col]);
            if (!$ok) return false;
        }
        if (!empty($opts['location_id'])) {
            [$lSql, $lArgs] = assetLocationScope($conn, $tenantId, '');
            $lc = $conn->prepare("SELECT id FROM asset_locations WHERE id = ?" . $lSql);
            $lc->execute(array_merge([(int)$opts['location_id']], $lArgs));
            if (!$lc->fetchColumn()) return false;
        }
        return true;
    }

    /**
     * Does what plan() says: creates the assets and links. One VM failing does not stop
     * the rest - it comes back as outcome "failed" with the reason.
     *
     * @param string $how  created (a person) | auto (the after-sync setting)
     * @return array{rows: list<array>, created: int, linked: int, skipped: int, failed: int}
     */
    public static function apply(PDO $conn, ActorContext $ctx, ?int $analystId, array $vmKeys, array $opts, string $how = 'created'): array
    {
        if (!self::ready($conn)) {
            throw new ServiceError('validation', 'not_ready', 'Run Database Verification first (System -> Database Verification).');
        }
        if (empty($opts['asset_type_id'])) {
            throw new ServiceError('validation', 'missing_field', "'asset_type_id' is required.");
        }
        $rows = self::plan($conn, $analystId, $vmKeys, $opts);
        $count = ['created' => 0, 'linked' => 0, 'skipped' => 0, 'failed' => 0];
        $byKey = [];
        foreach (serversCollect($conn, $analystId)['servers'] as $s) { $byKey[(string)$s['vm_id']] = $s; }
        $who = $ctx->actorName !== '' ? $ctx->actorName : 'System';

        foreach ($rows as &$p) {
            if ($p['outcome'] === 'skip' || $p['outcome'] === 'linked') { $count['skipped']++; continue; }
            $s = $byKey[$p['vm_key']] ?? null;
            $label = $p['name'] . ' (' . (self::SOURCES[$p['source']] ?? $p['source']) . ')';
            try {
                if ($p['outcome'] === 'create') {
                    $in = ['hostname' => trim($p['name']), 'asset_type_id' => (int)$opts['asset_type_id'],
                           'manufacturer' => self::MANUFACTURER[$p['source']] ?? null, 'model' => 'Virtual machine'];
                    if (!empty($opts['asset_status_id'])) $in['asset_status_id'] = (int)$opts['asset_status_id'];
                    if (!empty($opts['location_id']))     $in['location_id'] = (int)$opts['location_id'];
                    if ($s && (float)$s['memory_gb'] > 0)  $in['memory'] = (int)round((float)$s['memory_gb'] * 1073741824);
                    $os = $s ? trim((string)$s['guest_os']) : '';
                    if ($os !== '' && mb_strlen($os) <= 50) $in['operating_system'] = $os;
                    $note = $how === 'auto'
                        ? 'Created from virtual machine ' . $label . ' after a sync'
                        : 'Created from virtual machine ' . $label . ' by ' . $who;
                    $p['asset_id'] = AssetsService::createAsset($conn, $ctx, $in, $note, $p['tenant_id']);
                    $p['asset_name'] = $in['hostname'];
                    // The workflow "asset created" event, as the New asset dialog sends it.
                    if (function_exists('wf_emit')) wf_emit('asset', 'created', (int)$p['asset_id'], $in['hostname']);
                }
                self::insertLink($conn, $ctx, (int)$p['asset_id'], $p['vm_key'], $p['source'], $p['name'],
                    $p['outcome'] === 'create' ? $how : ($how === 'auto' ? 'auto' : 'matched'));
                $p['outcome'] === 'create' ? $count['created']++ : $count['linked']++;
                $p['outcome'] = $p['outcome'] === 'create' ? 'created' : 'linked_now';
            } catch (Throwable $e) {
                // A created asset whose link failed (a race: someone linked this VM a moment
                // ago) stays an asset - the reason says so, and the person can link it by hand.
                $p['reason'] = $e instanceof ServiceError ? $e->getMessage() : 'failed';
                if (!$e instanceof ServiceError) error_log('VmAssetsService::apply ' . $p['vm_key'] . ': ' . $e->getMessage());
                $p['outcome'] = 'failed';
                $count['failed']++;
            }
        }
        unset($p);
        return ['rows' => $rows] + $count;
    }

    /** One link row and the line on the asset's history. */
    private static function insertLink(PDO $conn, ActorContext $ctx, int $assetId, string $vmKey, string $source, string $vmName, string $how): void
    {
        $conn->prepare(
            "INSERT INTO asset_vm_links (asset_id, vm_key, source, vm_name, linked_how, linked_by_id, linked_datetime)
             VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())"
        )->execute([$assetId, $vmKey, $source, mb_substr($vmName, 0, 255), $how, $ctx->actorId > 0 ? $ctx->actorId : null]);
        self::history($conn, $ctx, $assetId, null, $vmName . ' (' . (self::SOURCES[$source] ?? $source) . ')');
    }

    /**
     * A line on the asset's History tab, field "vm_link" (shown as "Virtual machine").
     * Written here rather than through AssetsService's private audit writer - the same
     * INSERT, with no analyst (NULL) for the system, as that writer does.
     */
    private static function history(PDO $conn, ActorContext $ctx, int $assetId, ?string $old, ?string $new): void
    {
        $conn->prepare(
            "INSERT INTO asset_history (asset_id, analyst_id, field_name, old_value, new_value, created_datetime)
             VALUES (?, ?, 'vm_link', ?, ?, UTC_TIMESTAMP())"
        )->execute([$assetId, $ctx->actorId > 0 ? $ctx->actorId : null, $old, $new]);
    }

    // ── The asset side: present, gone, retire, unlink ────────────────────────────

    /**
     * Is the link's VM still reported? present | gone | source_missing, and since when
     * it is known to be gone where the source says (Hyper-V's not_seen_since).
     *
     * @param ?array $vm  the VM's Servers row, or null when the source no longer lists it
     * @return array{state: string, since: ?string}
     */
    public static function state(PDO $conn, array $link, ?array $vm): array
    {
        if ($vm !== null) {
            return !empty($vm['not_seen_since'])
                ? ['state' => 'gone', 'since' => (string)$vm['not_seen_since']]
                : ['state' => 'present', 'since' => null];
        }
        return ['state' => self::sourceExists($conn, (string)$link['vm_key']) ? 'gone' : 'source_missing', 'since' => null];
    }

    /** The connection the VM came from is still set up (so its absence means the VM went). */
    private static function sourceExists(PDO $conn, string $vmKey): bool
    {
        $k = serversParseKey($vmKey);
        try {
            switch ($k['source']) {
                case 'vcenter':
                    $st = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'vcenter_server'");
                    return trim((string)$st->fetchColumn()) !== '';
                case 'proxmox': $table = 'proxmox_connections'; break;
                case 'vcloud':  $table = 'vcloud_connections'; break;
                default:        $table = 'virt_connections';
            }
            $st = $conn->prepare("SELECT 1 FROM $table WHERE id = ?");
            $st->execute([$k['conn']]);
            return (bool)$st->fetchColumn();
        } catch (PDOException $e) {
            return false;   // the source's tables are not there: it is not set up
        }
    }

    /**
     * The asset page's view of its VM: null when the asset has none.
     *
     * @return ?array{link: array, vm: ?array, state: string, since: ?string, source_label: string, retired: bool,
     *                retired_statuses: list<array{id:int, name:string}>}
     */
    public static function forAsset(PDO $conn, int $assetId): ?array
    {
        if (!self::ready($conn)) return null;
        $st = $conn->prepare(
            "SELECT l.*, a.tenant_id AS asset_tenant_id, a.retired_datetime, an.full_name AS linked_by_name
             FROM asset_vm_links l JOIN assets a ON a.id = l.asset_id LEFT JOIN analysts an ON an.id = l.linked_by_id
             WHERE l.asset_id = ?"
        );
        $st->execute([$assetId]);
        $link = $st->fetch(PDO::FETCH_ASSOC);
        if (!$link) return null;
        // TRAP: read as the system, not the analyst - a Hyper-V VM in another company than the
        // reader's ACTIVE one is still this asset's VM (the reader can open the asset).
        $vm = serversCollect($conn, null, (string)$link['vm_key'])['servers'][0] ?? null;
        $state = self::state($conn, $link, $vm);
        if ($vm) unset($vm['raw_data']);
        return [
            'link'  => ['vm_key' => $link['vm_key'], 'source' => $link['source'], 'vm_name' => $link['vm_name'],
                        'linked_how' => $link['linked_how'], 'linked_datetime' => $link['linked_datetime'],
                        'linked_by_name' => $link['linked_by_name']],
            'vm'    => $vm,
            'state' => $state['state'],
            'since' => $state['since'],
            'source_label' => self::SOURCES[$link['source']] ?? $link['source'],
            'retired' => $link['retired_datetime'] !== null,
            'retired_statuses' => self::retiredStatuses($conn, $link['asset_tenant_id'] === null ? null : (int)$link['asset_tenant_id']),
        ];
    }

    /**
     * Live assets whose VM has gone - the Servers page's "to review" list. Only assets in a
     * company the analyst can reach; retired assets are done with and never listed.
     *
     * @return list<array{asset_id:int, asset_name:string, asset_tag:?string, vm_name:string, source:string,
     *                    source_label:string, since:?string, linked_datetime:string, tenant_id:?int}>
     */
    public static function gone(PDO $conn, int $analystId): array
    {
        if (!self::ready($conn)) return [];
        $links = array_filter(self::links($conn), fn($l) => $l['retired_datetime'] === null);
        if (!$links) return [];
        $vms = [];
        foreach (serversCollect($conn, null)['servers'] as $s) { $vms[(string)$s['vm_id']] = $s; }
        $out = [];
        foreach ($links as $key => $l) {
            if (!self::canSeeTenant($conn, $analystId, $l['asset_tenant_id'])) continue;
            $state = self::state($conn, $l, $vms[$key] ?? null);
            if ($state['state'] !== 'gone') continue;
            $out[] = ['asset_id' => (int)$l['asset_id'], 'asset_name' => (string)$l['asset_name'], 'asset_tag' => $l['asset_tag'],
                      'vm_name' => (string)$l['vm_name'], 'source' => $l['source'], 'source_label' => self::SOURCES[$l['source']] ?? $l['source'],
                      'since' => $state['since'], 'linked_datetime' => $l['linked_datetime'],
                      'tenant_id' => $l['asset_tenant_id'] === null ? null : (int)$l['asset_tenant_id']];
        }
        usort($out, fn($a, $b) => strnatcasecmp($a['asset_name'], $b['asset_name']));
        return $out;
    }

    /**
     * The statuses an asset of this company can be retired into: those ticked Retired under
     * Assets -> Settings -> Asset statuses. Empty when none is - the dialog then says where to
     * tick one, rather than inventing a status.
     *
     * @param ?int $tenantId  the asset's tenant_id (NULL = the Default company)
     * @return list<array{id:int, name:string}>
     */
    public static function retiredStatuses(PDO $conn, ?int $tenantId): array
    {
        if (!assetRetirementReady($conn)) return [];
        $tid = $tenantId ?? (isMultiTenant($conn) ? getDefaultTenantId($conn) : 0);
        $rows = getTenantConfigRows($conn, 'asset_status_types', 'asset_status_type', (int)$tid, 'id, name, is_retired');
        $out = [];
        foreach ($rows as $r) {
            if ((int)($r['is_retired'] ?? 0) === 1) $out[] = ['id' => (int)$r['id'], 'name' => (string)$r['name']];
        }
        return $out;
    }

    /**
     * Retires assets whose VM has gone: moves each into a Retired status, with a reason.
     * AssetsService stamps retired_datetime as on every other path. The link stays - it is
     * the record of which VM the asset was.
     *
     * @param list<int> $assetIds
     * @return array{retired: int, failed: list<array{asset_id:int, error:string}>}
     */
    public static function retire(PDO $conn, ActorContext $ctx, int $analystId, array $assetIds, int $statusId, string $reason): array
    {
        $reason = trim($reason);
        if (mb_strlen($reason) > 255) $reason = mb_substr($reason, 0, 255);
        $done = 0; $failed = [];
        foreach (array_unique(array_map('intval', $assetIds)) as $id) {
            try {
                if (!analystCanAccessAsset($conn, $analystId, $id)) {
                    throw new ServiceError('not_found', 'not_found', 'Asset not found.');
                }
                $t = $conn->prepare("SELECT tenant_id FROM assets WHERE id = ?");
                $t->execute([$id]);
                $tenant = $t->fetchColumn();
                $ok = array_filter(self::retiredStatuses($conn, $tenant === null ? null : (int)$tenant), fn($s) => $s['id'] === $statusId);
                if (!$ok) {
                    throw new ServiceError('validation', 'invalid_field', 'That status is not a Retired status this asset can use.');
                }
                $in = ['asset_status_id' => $statusId];
                if ($reason !== '') $in['retired_reason'] = $reason;
                AssetsService::updateFields($conn, $ctx, $id, $in);
                $done++;
            } catch (ServiceError $e) {
                $failed[] = ['asset_id' => $id, 'error' => $e->getMessage()];
            }
        }
        return ['retired' => $done, 'failed' => $failed];
    }

    /** Ends an asset's link to its VM. The VM can then be turned into (or linked to) an asset again. */
    public static function unlink(PDO $conn, ActorContext $ctx, int $analystId, int $assetId): void
    {
        if (!self::ready($conn) || !analystCanAccessAsset($conn, $analystId, $assetId)) {
            throw new ServiceError('not_found', 'not_found', 'Asset not found.');
        }
        $st = $conn->prepare("SELECT vm_name, source FROM asset_vm_links WHERE asset_id = ?");
        $st->execute([$assetId]);
        $l = $st->fetch(PDO::FETCH_ASSOC);
        if (!$l) throw new ServiceError('not_found', 'not_found', 'This asset is not linked to a virtual machine.');
        $conn->prepare("DELETE FROM asset_vm_links WHERE asset_id = ?")->execute([$assetId]);
        self::history($conn, $ctx, $assetId, $l['vm_name'] . ' (' . (self::SOURCES[$l['source']] ?? $l['source']) . ')', null);
    }

    // ── After each sync ──────────────────────────────────────────────────────────

    /**
     * When the setting is on: every VM of this source that is not an asset yet is created or
     * linked, as the system. Called at the end of each source's sync. Never throws - a sync
     * must not fail because of this - but a failure is logged and comes back in the summary,
     * which each caller adds to its own sync message (where people already look).
     *
     * @param string $source  vcenter | proxmox | vcloud | hyperv
     * @param ?int   $connectionId  only this connection's VMs (Proxmox, Cloud Director, Hyper-V)
     * @return ?array{created:int, linked:int, skipped:int, failed:int, error?:string}  null when off
     */
    public static function afterSync(PDO $conn, string $source, ?int $connectionId = null): ?array
    {
        try {
            if (!self::ready($conn)) return null;
            $set = self::settings($conn);
            if (!$set['auto'] || $set['type_id'] <= 0) return null;
            $links = self::links($conn);
            $keys = [];
            foreach (serversCollect($conn, null)['servers'] as $s) {
                if ($s['source'] !== $source || isset($links[(string)$s['vm_id']]) || !empty($s['not_seen_since'])) continue;
                if ($connectionId !== null && serversParseKey((string)$s['vm_id'])['conn'] !== $connectionId) continue;
                $keys[] = (string)$s['vm_id'];
            }
            if (!$keys) return ['created' => 0, 'linked' => 0, 'skipped' => 0, 'failed' => 0];
            $opts = ['asset_type_id' => $set['type_id'], 'asset_status_id' => $set['status_id'] ?: null,
                     'tenant_id' => $set['tenant_id'] ?: (isMultiTenant($conn) ? getDefaultTenantId($conn) : null)];
            $r = self::apply($conn, ActorContext::system('Virtual machine sync'), null, array_slice($keys, 0, self::MAX_KEYS), $opts, 'auto');
            unset($r['rows']);
            return $r;
        } catch (Throwable $e) {
            error_log('VmAssetsService::afterSync(' . $source . '): ' . $e->getMessage());
            return ['created' => 0, 'linked' => 0, 'skipped' => 0, 'failed' => 0, 'error' => $e->getMessage()];
        }
    }

    /** The after-sync summary as one sentence for a sync message, or '' when there is nothing to say. */
    public static function afterSyncSentence(?array $r): string
    {
        if (!$r) return '';
        if (!empty($r['error'])) return ' Turning new VMs into assets failed: ' . $r['error'];
        $bits = [];
        if ($r['created']) $bits[] = $r['created'] . ' new asset(s) created';
        if ($r['linked'])  $bits[] = $r['linked'] . ' linked to existing assets';
        if ($r['failed'])  $bits[] = $r['failed'] . ' could not be made into assets';
        return $bits ? ' Virtual machines: ' . implode(', ', $bits) . '.' : '';
    }
}
