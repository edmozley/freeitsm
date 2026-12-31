<?php
/**
 * Intune: give each asset a type from what its device is (GH #336).
 *
 * An asset the Intune sync creates had no type - createDiscoveredAsset() is
 * given a hostname, make, model, OS and serial, never asset_type_id - so on an
 * install fed by Intune most assets were untyped: no icon, nothing to group or
 * report on. Intune does know: Graph sends `chassisType` with every managed device.
 *
 * Asset types are each install's own ("Laptop" here, "Notebook" there), so
 * nothing is hard-coded: System -> Integrations -> Microsoft 365 -> Intune -> Import maps each kind of device
 * (IntuneDeviceKind) to one of the install's types, in intune_type_map. Nothing
 * is mapped until somebody maps it.
 *
 * 🔑 IT FILLS, NEVER CHANGES. Only an asset with no type gets one; a type
 *    somebody chose is never overwritten, whatever Intune says.
 *
 * @wiki Asset-Reconciliation-Developer-Guide
 */

require_once __DIR__ . '/service_context.php';
require_once __DIR__ . '/intune_device_filter.php';   // #674: intuneNotExcludedSql()

/** What kind of device Intune says it is - the rows of the mapping. */
enum IntuneDeviceKind: string
{
    case Laptop      = 'laptop';
    case Desktop     = 'desktop';        // and workstations
    case Server      = 'server';
    case Phone       = 'phone';
    case Tablet      = 'tablet';
    case OtherMobile = 'other_mobile';

    /**
     * From Graph's chassisType, or - when it is unknown - from the operating
     * system, but only where that is unambiguous: iOS, iPadOS and Android are
     * mobile; a Windows, macOS or Linux machine could be a laptop or a desktop,
     * so it gets no kind rather than a guess.
     */
    public static function fromDevice(?string $chassis, ?string $os): ?self
    {
        switch (strtolower(trim((string)$chassis))) {
            case 'laptop':            return self::Laptop;
            case 'desktop':
            case 'worksworkstation':  return self::Desktop;
            case 'enterpriseserver':  return self::Server;
            case 'phone':             return self::Phone;
            case 'tablet':            return self::Tablet;
            case 'mobileother':
            case 'mobileunknown':     return self::OtherMobile;
        }
        $os = strtolower((string)$os);
        if (str_contains($os, 'ios') || str_contains($os, 'ipados') || str_contains($os, 'android')) return self::OtherMobile;
        return null;
    }

    /**
     * The names an install's own asset type for this kind is likely to have, in the
     * languages FreeITSM ships most - compared without case or accents, and a
     * plural counts ("Portátiles"). Only for suggesting: a person confirms.
     *
     * @return string[]
     */
    public function synonyms(): array
    {
        return match ($this) {
            self::Laptop      => ['laptop', 'portatil', 'notebook', 'ordenador portatil', 'ordinateur portable', 'portable', 'laptops', 'notebooks'],
            self::Desktop     => ['desktop', 'sobremesa', 'pc', 'workstation', 'estacion de trabajo', 'ordenador', 'ordenador de sobremesa', 'computer', 'desktop computer', 'ordinateur', 'arbeitsplatz'],
            self::Server      => ['server', 'servidor', 'serveur'],
            self::Phone       => ['phone', 'mobile phone', 'smartphone', 'movil', 'telefono', 'telefono movil', 'cell phone', 'handy', 'telephone'],
            self::Tablet      => ['tablet', 'tableta', 'ipad', 'tablette'],
            self::OtherMobile => ['mobile', 'mobile device', 'dispositivo movil', 'other mobile', 'otro movil'],
        };
    }
}

/** A type name as it is compared: lower case, no accents, single spaces. */
function intuneNormaliseTypeName(string $name): string
{
    $name = mb_strtolower(trim($name), 'UTF-8');
    $name = strtr($name, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n', 'à' => 'a', 'è' => 'e',
                          'ò' => 'o', 'â' => 'a', 'ê' => 'e', 'ô' => 'o', 'ç' => 'c', 'ä' => 'a', 'ö' => 'o', 'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u']);
    return preg_replace('/\s+/', ' ', $name);
}

/**
 * For each kind with nothing mapped, the one asset type whose name it is known by.
 * A kind two types could be (or none) gets no suggestion - a person picks.
 *
 * @param array $types    [['id' => int, 'name' => string], ...] - the active types
 * @param array $current  the mapping as saved, kind value => type id
 * @return array<string,int>  kind value => suggested type id, for the kinds not in $current
 */
function intuneSuggestTypeMap(array $types, array $current): array
{
    $out = [];
    foreach (IntuneDeviceKind::cases() as $k) {
        if (!empty($current[$k->value])) continue;
        $known = $k->synonyms();
        $hits = [];
        foreach ($types as $t) {
            $n = intuneNormaliseTypeName((string)$t['name']);
            // A plural counts: "Phones" (s), "Portátiles" (es), "Mobile devices".
            foreach (array_unique([$n, preg_replace('/s$/', '', $n), preg_replace('/es$/', '', $n)]) as $form) {
                if (in_array($form, $known, true)) { $hits[(int)$t['id']] = true; break; }
            }
        }
        if (count($hits) === 1) $out[$k->value] = (int)array_key_first($hits);
    }
    return $out;
}

/**
 * The company the Intune sync puts its assets in: the Intune setting, else the
 * Default company.
 */
function intuneTypeCompanyId(PDO $conn): int
{
    require_once __DIR__ . '/tenancy.php';
    $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'intune_company_id'");
    $st->execute();
    $v = $st->fetchColumn();
    return (is_numeric($v) && (int)$v > 0) ? (int)$v : (int)getDefaultTenantId($conn);
}

/**
 * The active asset types a company may use: the global ones it has not hidden,
 * and its own - as api/assets/get_asset_types.php lists them. Every type on a
 * single-company install.
 *
 * @return array<int,string>  id => name, in their own order
 */
function intuneAssetTypesFor(PDO $conn, int $companyId): array
{
    require_once __DIR__ . '/tenancy.php';
    $out = [];
    foreach (getTenantConfigRows($conn, 'asset_types', 'asset_type', $companyId, 'id, name', 'is_active = 1', 'display_order, name') as $r) {
        $out[(int)$r['id']] = (string)$r['name'];
    }
    return $out;
}

/**
 * The active asset types for the mapping: id and name, in their own order -
 * only those the Intune company may use, so the mapping never offers another
 * company's private type.
 */
function intuneActiveAssetTypes(PDO $conn): array
{
    $out = [];
    foreach (intuneAssetTypesFor($conn, intuneTypeCompanyId($conn)) as $id => $name) $out[] = ['id' => $id, 'name' => $name];
    return $out;
}

/** Save the mapping: only kinds that exist, only positive ids; empty saves ''. */
function intuneSaveTypeMap(PDO $conn, array $map): void
{
    $clean = [];
    foreach (IntuneDeviceKind::cases() as $k) {
        if (!empty($map[$k->value]) && (int)$map[$k->value] > 0) $clean[$k->value] = (int)$map[$k->value];
    }
    $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('intune_type_map', ?)
                    ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
         ->execute([$clean ? json_encode($clean) : '']);
}

/**
 * "Create the missing types": every kind with nothing mapped gets the type it is
 * known by, if there is one, or a new type named $names[kind] - then the whole
 * mapping is saved. A new type is a global one (every company sees it), as the
 * mapping is install-wide; it is not created when a type of that name exists.
 *
 * @param array $names  kind value => the name a new type gets (in the reader's language)
 * @param ?array $start  the mapping as it is on screen (unsaved choices too), kind value => type id;
 *                       null uses the saved one. Only types the Intune company may use are kept.
 * @return array  ['map' => the saved mapping, 'created' => names of the types made]
 */
function intuneCreateMissingTypes(PDO $conn, array $names, ?array $start = null): array
{
    $types = intuneActiveAssetTypes($conn);
    if ($start === null) {
        $map = intuneTypeMap($conn);
    } else {
        $allowed = array_flip(array_column($types, 'id'));
        $map = [];
        foreach (IntuneDeviceKind::cases() as $k) {
            $id = (int)($start[$k->value] ?? 0);
            if ($id > 0 && isset($allowed[$id])) $map[$k->value] = $id;
        }
    }
    $map += intuneSuggestTypeMap($types, $map);
    $created = [];
    $order = (int)$conn->query("SELECT COALESCE(MAX(display_order), 0) FROM asset_types")->fetchColumn();
    foreach (IntuneDeviceKind::cases() as $k) {
        if (!empty($map[$k->value])) continue;
        $name = trim((string)($names[$k->value] ?? ''));
        if ($name === '') continue;
        $same = $conn->prepare("SELECT id FROM asset_types WHERE tenant_id IS NULL AND LOWER(name) = LOWER(?) LIMIT 1");
        $same->execute([$name]);
        $id = (int)$same->fetchColumn();
        if (!$id) {
            $conn->prepare("INSERT INTO asset_types (name, description, display_order, is_active, tenant_id) VALUES (?, ?, ?, 1, NULL)")
                 ->execute([$name, 'Created for Intune devices', ++$order]);
            $id = (int)$conn->lastInsertId();
            $created[] = $name;
        } else {
            $conn->prepare("UPDATE asset_types SET is_active = 1 WHERE id = ?")->execute([$id]);
        }
        $map[$k->value] = $id;
    }
    intuneSaveTypeMap($conn, $map);
    return ['map' => intuneTypeMap($conn), 'created' => $created];
}

/**
 * The mapping, as kind value => asset_types.id, keeping only types that exist,
 * are active and the Intune company may use - a type deleted, hidden or another
 * company's since it was mapped maps to nothing.
 *
 * @return array<string,int>
 */
function intuneTypeMap(PDO $conn): array
{
    $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'intune_type_map'");
    $st->execute();
    $raw = json_decode((string)$st->fetchColumn(), true);
    if (!is_array($raw)) return [];
    $active = intuneAssetTypesFor($conn, intuneTypeCompanyId($conn));
    $out = [];
    foreach (IntuneDeviceKind::cases() as $k) {
        $id = (int)($raw[$k->value] ?? 0);
        if ($id > 0 && isset($active[$id])) $out[$k->value] = $id;
    }
    return $out;
}

/**
 * After a device is written: keep its chassisType in a column of its own.
 * Nothing before Database Verification has added the column; never throws.
 *
 * @param array $d  the managed device as Graph returned it
 */
function intuneRecordChassis(PDO $conn, array $d): void
{
    static $ready = null;
    if ($ready === null) {
        require_once __DIR__ . '/tenancy.php';
        $ready = tenancyColumnExists($conn, 'intune_devices', 'chassis_type');
    }
    if (!$ready || empty($d['id'])) return;
    try {
        $conn->prepare("UPDATE intune_devices SET chassis_type = ? WHERE intune_id = ?")
             ->execute([isset($d['chassisType']) ? substr((string)$d['chassisType'], 0, 32) : null, $d['id']]);
    } catch (Throwable $e) {
        error_log('[intune] chassis type for ' . $d['id'] . ': ' . $e->getMessage());
    }
}

/**
 * Give each linked asset with no type the type its device's kind is mapped to.
 *
 * Skipped: an asset that has a type; a kind nothing is mapped to; a device whose
 * kind is unknown; and an asset whose devices say different kinds. Each type is
 * set through AssetsService::updateFields(), so it is in the asset's history.
 * Devices synced before chassis_type existed are read from raw_json.
 *
 * @return array  ['typed' => assets given a type, 'failed' => assets that could not be, each logged]
 */
function intuneApplyAssetTypes(PDO $conn): array
{
    $map = intuneTypeMap($conn);
    if (!$map) return ['typed' => 0, 'failed' => 0];
    require_once __DIR__ . '/services/assets.php';
    require_once __DIR__ . '/tenancy.php';

    $chassis = tenancyColumnExists($conn, 'intune_devices', 'chassis_type')
        ? "COALESCE(d.chassis_type, JSON_UNQUOTE(JSON_EXTRACT(d.raw_json, '$.chassisType')))"
        : "JSON_UNQUOTE(JSON_EXTRACT(d.raw_json, '$.chassisType'))";
    $rows = $conn->query(
        "SELECT d.asset_id, a.tenant_id, $chassis AS chassis, d.operating_system
           FROM intune_devices d JOIN assets a ON a.id = d.asset_id
          WHERE a.asset_type_id IS NULL AND JSON_VALID(COALESCE(d.raw_json, '{}'))"
          . intuneNotExcludedSql($conn, 'd')   // #674: a left-out device types nothing
    )->fetchAll(PDO::FETCH_ASSOC);

    // Every device of an asset must say the same kind.
    $kinds = []; $companyOf = [];
    $defaultId = (int)getDefaultTenantId($conn);
    foreach ($rows as $r) {
        $k = IntuneDeviceKind::fromDevice($r['chassis'] === 'null' ? null : $r['chassis'], $r['operating_system']);
        $kinds[(int)$r['asset_id']][] = $k ? $k->value : '';
        $companyOf[(int)$r['asset_id']] = $r['tenant_id'] !== null ? (int)$r['tenant_id'] : $defaultId;
    }

    $ctx = ActorContext::system('Intune');
    $typed = 0; $failed = 0; $allowedBy = [];
    foreach ($kinds as $assetId => $list) {
        $list = array_unique($list);
        if (count($list) !== 1 || $list[0] === '' || !isset($map[$list[0]])) continue;
        // Never a type the asset's own company may not use - another company's
        // private type, or a global one its company has hidden.
        $allowedBy[$companyOf[$assetId]] ??= intuneAssetTypesFor($conn, $companyOf[$assetId]);
        if (!isset($allowedBy[$companyOf[$assetId]][$map[$list[0]]])) continue;
        try {
            AssetsService::updateFields($conn, $ctx, $assetId, ['asset_type_id' => $map[$list[0]]]);
            $typed++;
        } catch (Throwable $e) {
            $failed++;
            error_log('[intune] asset type for asset ' . $assetId . ': ' . $e->getMessage());
        }
    }
    return ['typed' => $typed, 'failed' => $failed];
}
