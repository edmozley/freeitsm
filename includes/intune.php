<?php
/**
 * Microsoft InTune (Microsoft Graph) sync helpers.
 *
 * Token + paged Graph GET, plus the upsert/link/stub-creation logic that
 * keeps intune_devices and assets in step. Designed to run from a detached
 * CLI worker so syncs don't block the web request.
 */

require_once __DIR__ . '/asset_retirement.php';   // retired assets are not renamed
require_once __DIR__ . '/encryption.php';
require_once __DIR__ . '/intune_user_history.php';   // every primary user a device has had (GH #335)
require_once __DIR__ . '/intune_asset_type.php';     // a type for each asset from what its device is (GH #336)
require_once __DIR__ . '/intune_device_filter.php';  // which devices are imported - company-owned only, say (GH #512)

/**
 * Load the InTune connection settings from system_settings, decrypting
 * the sensitive values. Returns null if any required setting is missing.
 */
function intuneGetSettings(PDO $conn): ?array {
    $stmt = $conn->prepare(
        "SELECT setting_key, setting_value FROM system_settings
          WHERE setting_key IN ('intune_tenant_id','intune_client_id','intune_client_secret','intune_verify_ssl','intune_php_exe','intune_company_id','intune_sync_hostnames','intune_assign_primary_user','intune_follow_primary_user','intune_device_owners')"
    );
    $stmt->execute();

    $values = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $value = $row['setting_value'];
        if (isEncryptedSettingKey($row['setting_key'])) {
            $value = decryptValue($value);
        }
        $values[$row['setting_key']] = $value;
    }

    foreach (['intune_tenant_id','intune_client_id','intune_client_secret'] as $required) {
        if (empty($values[$required])) return null;
    }

    return [
        'tenant_id'     => $values['intune_tenant_id'],
        'client_id'     => $values['intune_client_id'],
        'client_secret' => $values['intune_client_secret'],
        'verify_ssl'    => ($values['intune_verify_ssl'] ?? '1') !== '0',
        'php_exe'       => $values['intune_php_exe'] ?? null,
        'company_id'    => (!empty($values['intune_company_id']) && is_numeric($values['intune_company_id'])) ? (int)$values['intune_company_id'] : null,
        'sync_hostnames' => ($values['intune_sync_hostnames'] ?? '0') === '1',
        'assign_primary_user' => ($values['intune_assign_primary_user'] ?? '0') === '1',
        'follow_primary_user' => ($values['intune_follow_primary_user'] ?? '0') === '1',
        // GH #512: the owners to import (company, personal, unknown); null = every device.
        'device_owners' => intuneAllowedOwnerTypes($values['intune_device_owners'] ?? null),
    ];
}

/**
 * Acquire a Graph access token via client-credentials. Cached for the lifetime
 * of the PHP process (token TTL is ~1h).
 *
 * @param array $settings  the connection settings from intuneGetSettings() (tenant_id, client_id, client_secret are used)
 */
function intuneGetToken(array $settings): string {
    static $token = null;
    static $expiresAt = 0;

    if ($token !== null && time() < $expiresAt - 60) {
        return $token;
    }

    $url  = "https://login.microsoftonline.com/{$settings['tenant_id']}/oauth2/v2.0/token";
    $body = http_build_query([
        'client_id'     => $settings['client_id'],
        'client_secret' => $settings['client_secret'],
        'scope'         => 'https://graph.microsoft.com/.default',
        'grant_type'    => 'client_credentials',
    ]);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 60,
    ]);
    sslApplyCurl($ch);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);

    if ($resp === false || $code !== 200) {
        throw new RuntimeException("InTune token request failed (HTTP $code): " . ($err ?: $resp));
    }

    $data = json_decode($resp, true);
    if (!isset($data['access_token'])) {
        throw new RuntimeException('InTune token response missing access_token: ' . $resp);
    }

    $token     = $data['access_token'];
    $expiresAt = time() + (int)($data['expires_in'] ?? 3600);
    return $token;
}

/**
 * GET a Graph URL, retrying on 429/5xx with Retry-After honoured.
 *
 * @param string $url  the full Graph URL, including any query string or an @odata.nextLink
 * @param array $settings  the connection settings from intuneGetSettings(), used to get the token
 * @param int $maxRetries  how many attempts in all before giving up on a 429, 5xx or network failure
 */
function intuneGraphGet(string $url, array $settings, int $maxRetries = 5): array {
    for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
        $token = intuneGetToken($settings);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $token,
                'Accept: application/json',
                'ConsistencyLevel: eventual',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_TIMEOUT        => 60,
        ]);
        sslApplyCurl($ch);
        $raw    = curl_exec($ch);
        $code   = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $hdrLen = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $err    = curl_error($ch);

        if ($raw === false) {
            if ($attempt === $maxRetries) throw new RuntimeException("Graph GET failed: $err");
            sleep(min(60, 2 ** $attempt));
            continue;
        }

        $headers = substr($raw, 0, $hdrLen);
        $body    = substr($raw, $hdrLen);

        if ($code === 200) {
            $json = json_decode($body, true);
            if (!is_array($json)) throw new RuntimeException("Graph returned non-JSON: $body");
            return $json;
        }

        if ($code === 429 || ($code >= 500 && $code < 600)) {
            $retryAfter = 0;
            if (preg_match('/^Retry-After:\s*(\d+)/im', $headers, $m)) {
                $retryAfter = (int)$m[1];
            }
            $wait = $retryAfter > 0 ? $retryAfter : min(60, 2 ** $attempt);
            if ($attempt === $maxRetries) {
                throw new RuntimeException("Graph GET $url giving up after $maxRetries tries (HTTP $code): $body");
            }
            sleep($wait);
            continue;
        }

        throw new RuntimeException("Graph GET $url failed (HTTP $code): $body");
    }

    throw new RuntimeException("Graph GET $url unreachable");
}

/**
 * Convert a Graph ISO-8601 timestamp ("2025-04-30T08:14:22Z") to a MySQL
 * DATETIME string ("2025-04-30 08:14:22"), in UTC. Returns null for empty input.
 *
 * @param ?string $iso  a Graph ISO-8601 timestamp; null or '' gives null
 */
function intuneIsoToMysql(?string $iso): ?string {
    if ($iso === null || $iso === '') return null;
    try {
        return (new DateTime($iso))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    } catch (Throwable) {
        return null;
    }
}

/**
 * Upsert a single Graph managedDevice into intune_devices. Keyed on intune_id.
 *
 * @param array $d  one managedDevice object from Graph, decoded (id, deviceName, serialNumber, ...); stored whole in raw_json
 */
function intuneUpsertDevice(PDO $conn, array $d): void {
    static $stmt = null;
    if ($stmt === null) {
        $sql = "INSERT INTO intune_devices (
                    intune_id, device_name, user_principal_name, user_display_name, user_id,
                    operating_system, os_version, compliance_state, management_state,
                    managed_device_owner_type, device_enrollment_type, device_registration_state,
                    enrolled_datetime, last_sync_datetime, model, manufacturer, serial_number,
                    imei, meid, wifi_mac_address, ethernet_mac_address, azure_ad_device_id,
                    is_encrypted, is_supervised, jail_broken,
                    total_storage_bytes, free_storage_bytes, raw_json, last_seen_local
                ) VALUES (
                    :intune_id, :device_name, :user_principal_name, :user_display_name, :user_id,
                    :operating_system, :os_version, :compliance_state, :management_state,
                    :managed_device_owner_type, :device_enrollment_type, :device_registration_state,
                    :enrolled_datetime, :last_sync_datetime, :model, :manufacturer, :serial_number,
                    :imei, :meid, :wifi_mac_address, :ethernet_mac_address, :azure_ad_device_id,
                    :is_encrypted, :is_supervised, :jail_broken,
                    :total_storage_bytes, :free_storage_bytes, :raw_json, UTC_TIMESTAMP()
                )
                ON DUPLICATE KEY UPDATE
                    device_name = VALUES(device_name),
                    user_principal_name = VALUES(user_principal_name),
                    user_display_name = VALUES(user_display_name),
                    user_id = VALUES(user_id),
                    operating_system = VALUES(operating_system),
                    os_version = VALUES(os_version),
                    compliance_state = VALUES(compliance_state),
                    management_state = VALUES(management_state),
                    managed_device_owner_type = VALUES(managed_device_owner_type),
                    device_enrollment_type = VALUES(device_enrollment_type),
                    device_registration_state = VALUES(device_registration_state),
                    enrolled_datetime = VALUES(enrolled_datetime),
                    last_sync_datetime = VALUES(last_sync_datetime),
                    model = VALUES(model),
                    manufacturer = VALUES(manufacturer),
                    serial_number = VALUES(serial_number),
                    imei = VALUES(imei),
                    meid = VALUES(meid),
                    wifi_mac_address = VALUES(wifi_mac_address),
                    ethernet_mac_address = VALUES(ethernet_mac_address),
                    azure_ad_device_id = VALUES(azure_ad_device_id),
                    is_encrypted = VALUES(is_encrypted),
                    is_supervised = VALUES(is_supervised),
                    jail_broken = VALUES(jail_broken),
                    total_storage_bytes = VALUES(total_storage_bytes),
                    free_storage_bytes = VALUES(free_storage_bytes),
                    raw_json = VALUES(raw_json),
                    last_seen_local = UTC_TIMESTAMP()";
        $stmt = $conn->prepare($sql);
    }

    $stmt->execute([
        ':intune_id'                 => $d['id'] ?? null,
        ':device_name'               => $d['deviceName'] ?? null,
        ':user_principal_name'       => $d['userPrincipalName'] ?? null,
        ':user_display_name'         => $d['userDisplayName'] ?? null,
        ':user_id'                   => $d['userId'] ?? null,
        ':operating_system'          => $d['operatingSystem'] ?? null,
        ':os_version'                => $d['osVersion'] ?? null,
        ':compliance_state'          => $d['complianceState'] ?? null,
        ':management_state'          => $d['managementState'] ?? null,
        ':managed_device_owner_type' => $d['managedDeviceOwnerType'] ?? null,
        ':device_enrollment_type'    => $d['deviceEnrollmentType'] ?? null,
        ':device_registration_state' => $d['deviceRegistrationState'] ?? null,
        ':enrolled_datetime'         => intuneIsoToMysql($d['enrolledDateTime'] ?? null),
        ':last_sync_datetime'        => intuneIsoToMysql($d['lastSyncDateTime'] ?? null),
        ':model'                     => $d['model'] ?? null,
        ':manufacturer'              => $d['manufacturer'] ?? null,
        ':serial_number'             => $d['serialNumber'] ?? null,
        ':imei'                      => $d['imei'] ?? null,
        ':meid'                      => $d['meid'] ?? null,
        ':wifi_mac_address'          => $d['wiFiMacAddress'] ?? null,
        ':ethernet_mac_address'      => $d['ethernetMacAddress'] ?? null,
        ':azure_ad_device_id'        => $d['azureADDeviceId'] ?? null,
        ':is_encrypted'              => isset($d['isEncrypted'])  ? (int)(bool)$d['isEncrypted']  : null,
        ':is_supervised'             => isset($d['isSupervised']) ? (int)(bool)$d['isSupervised'] : null,
        ':jail_broken'               => $d['jailBroken'] ?? null,
        ':total_storage_bytes'       => $d['totalStorageSpaceInBytes'] ?? null,
        ':free_storage_bytes'        => $d['freeStorageSpaceInBytes'] ?? null,
        ':raw_json'                  => json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
    ]);

    // Who had it before is about to be gone from the row: keep it (GH #335).
    intuneRecordUserChange($conn, $d);
    // What the device is, for its asset's type (GH #336).
    intuneRecordChassis($conn, $d);
}

/**
 * Link intune_devices to assets, then create stub assets for any device still
 * unlinked. Returns counts so the sync job message can show what happened.
 *
 * ─────────────────────────────────────────────────────────────────────────
 * 🔑 AN EXISTING LINK IS TRUSTED, WHEREVER THE ASSET NOW IS (PR #164)
 *
 * Multi-tenancy: Intune is a single MSP-level connection that can hold machines
 * from several client companies, so there is no per-key company to derive here
 * (unlike the agent ingest paths). The workflow this supports: a stub lands in
 * one company - the Default company unless System -> Integrations -> Microsoft 365 -> Intune -> Import names
 * another - and an analyst MOVES it to the client it belongs to. A link made by
 * an earlier sync is therefore never second-guessed because its asset is now in
 * a different company: a person put it there. Doing otherwise cleared the link
 * of every moved machine and made a duplicate stub on the next sync.
 *
 * The company setting decides only NEW things: which company's assets an
 * unlinked device may be matched to, and where a new stub goes. Unset - every
 * install after upgrade - matches across all companies, exactly as the old
 * hostname-only link did, and creates stubs in the Default company.
 *
 * Matching itself is AssetsService::reconcileAsset(): serial first, then
 * hostname, with the placeholder-serial list and the laptop-refresh rule.
 *
 * @param ?int $companyId  the company new stubs go in and unlinked devices may match within; null uses the Intune setting
 */
function intuneLinkDevicesToAssets(PDO $conn, ?int $companyId = null): array {
    require_once __DIR__ . '/services/assets.php';
    require_once __DIR__ . '/tenancy.php';

    $settings = intuneGetSettings($conn) ?? [];
    if ($companyId === null) {
        $companyId = $settings['company_id'] ?? null;
    }
    // The Default company is stored as NULL on assets, as AssetsService does.
    if ($companyId !== null && $companyId === getDefaultTenantId($conn)) {
        $companyId = null;
    }
    $anyCompany  = $companyId === null;   // no company chosen: today's behaviour
    $ctx         = ActorContext::system('Intune');
    $ignoredTags = AssetsService::getIgnoredServiceTags($conn);

    // Step 1: devices already linked whose Intune name has changed - apply the
    // rename to the asset they are linked to. One query finds just those, rather
    // than re-checking every linked device on every sync.
    //
    // ⚠️ Behind a setting, OFF after an upgrade: on a real install 65 of 582
    // linked devices had been renamed or reassigned in Intune since they were
    // linked, so switching this on renames that many assets at the next sync.
    // That is the right result, but it is the administrator's to choose.
    $renamed = empty($settings['sync_hostnames']) ? [] : $conn->query(
        "SELECT d.asset_id, d.device_name
           FROM intune_devices d
           JOIN assets a ON a.id = d.asset_id
          WHERE d.device_name IS NOT NULL AND d.device_name <> ''
            AND LOWER(LEFT(d.device_name, 50)) <> LOWER(COALESCE(a.hostname, ''))"
          . intuneNotExcludedSql($conn, 'd')   // #674: a left-out device renames nothing
          . assetNotRetiredSql($conn, 'a')   // a retired asset keeps the name it left with
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($renamed as $row) {
        AssetsService::updateAssetHostname($conn, $ctx, (int)$row['asset_id'], (string)$row['device_name'], 'Intune');
    }

    // Step 2: unlinked devices - match, or create a stub.
    $unlinked = $conn->query(
        "SELECT id, device_name, manufacturer, model, operating_system, last_sync_datetime, serial_number
           FROM intune_devices
          WHERE asset_id IS NULL
            AND device_name IS NOT NULL
            AND device_name <> ''"
          // GH #512: a device the import filter leaves out never becomes an asset.
          . (intuneExcludedColumnReady($conn) ? " AND excluded_datetime IS NULL" : '')
    )->fetchAll(PDO::FETCH_ASSOC);

    $stubsCreated = 0;
    $linkOne = $conn->prepare("UPDATE intune_devices SET asset_id = :asset_id WHERE id = :id");
    foreach ($unlinked as $row) {
        // assets.hostname is VARCHAR(50); Intune device_name can be 256.
        // Truncate to fit. Same goes for service_tag (VARCHAR(50)).
        $hostname  = substr((string)$row['device_name'], 0, 50);
        $serialTag = $row['serial_number'] !== null ? substr((string)$row['serial_number'], 0, 50) : null;

        $res = AssetsService::reconcileAsset($conn, $ctx, ['service_tag' => $serialTag, 'hostname' => $hostname],
                                             $companyId, 'Intune', false, $ignoredTags, $anyCompany);
        $assetId = $res['asset_id'];
        if ($assetId === null) {
            $assetId = AssetsService::createDiscoveredAsset($conn, $ctx, [
                'hostname'         => $hostname,
                'manufacturer'     => $row['manufacturer'] !== null ? substr((string)$row['manufacturer'], 0, 50) : null,
                'model'            => $row['model'] !== null ? substr((string)$row['model'], 0, 50) : null,
                'operating_system' => $row['operating_system'] !== null ? substr((string)$row['operating_system'], 0, 50) : null,
                'service_tag'      => $serialTag,
                'last_seen'        => $row['last_sync_datetime'],
            ], $companyId, 'Intune', $res['hostname_reused']);
            $stubsCreated++;
        }
        $linkOne->execute([':asset_id' => $assetId, ':id' => $row['id']]);
    }

    // Step 3 (GH #436): every linked asset's Last seen follows its device's last check-in.
    $lastSeen = intuneRefreshLastSeen($conn);

    // Recount how many ended up linked total for the message.
    $linked = (int)$conn->query("SELECT COUNT(*) FROM intune_devices WHERE asset_id IS NOT NULL")->fetchColumn();
    return ['linked' => $linked, 'stubs_created' => $stubsCreated, 'last_seen_updated' => $lastSeen];
}

/**
 * Move each linked asset's Last seen up to its Intune device's last check-in
 * (lastSyncDateTime). Returns how many assets changed.
 *
 * TRAP (GH #436): before this, last_seen was only written when the sync CREATED
 * the asset - a device already linked, or matched to an existing asset, never moved
 * it again. So every Intune-only machine read "last seen" on the day it was first
 * synced, and a week later all of them counted as "not seen in 7 days" on
 * Watchtower, while Intune showed them checking in that morning.
 *
 * Only FORWARD: the software inventory agent writes last_seen too, and its report may
 * be newer than Intune's - an older check-in never pulls it back. Two devices linked
 * to one asset: the later check-in wins. A check-in in the future (a device with a
 * wrong clock) is ignored rather than pinning the asset as "seen" for months.
 */
function intuneRefreshLastSeen(PDO $conn): int {
    // #674: a left-out device's frozen check-in does not move last_seen.
    $st = $conn->prepare(
        "UPDATE assets a
           JOIN (SELECT idv.asset_id, MAX(idv.last_sync_datetime) AS checked_in
                   FROM intune_devices idv
                  WHERE idv.asset_id IS NOT NULL AND idv.last_sync_datetime IS NOT NULL
                    AND idv.last_sync_datetime <= DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY)"
                  . intuneNotExcludedSql($conn, 'idv') . "
               GROUP BY idv.asset_id) d ON d.asset_id = a.id
            SET a.last_seen = d.checked_in
          WHERE a.last_seen IS NULL OR a.last_seen < d.checked_in"
    );
    $st->execute();
    return $st->rowCount();
}

/**
 * Give each linked asset nobody holds to its device's primary user in Intune.
 *
 * ─────────────────────────────────────────────────────────────────────────
 * 🔑 MATCHED BY OBJECT ID, NEVER BY NAME
 *
 * A managed device's `userId` is the Entra object id of its primary user. The
 * Entra directory import (includes/entra_sync.php) stores that same object id
 * against each person it imports, in user_sso_identities.source_ref. Joining
 * the two is exact: no display name, UPN or email is compared, so a rename, a
 * changed mail address or two people called Alex Smith cannot pick the wrong
 * holder. Without an Entra import nobody has an object id, and this assigns
 * nothing.
 *
 * It only ever FILLS a gap. An asset that already has a holder - a requester
 * or an analyst, put there by a person or by an earlier sync - is left alone,
 * even when Intune now names somebody else: who has a laptop is a fact a person
 * may have corrected, and Intune's primary user is often whoever enrolled it.
 * Nothing is ever unassigned.
 *
 * Also skipped: retired assets, people marked as having left, a holder in a
 * different company from the asset (the same rule a company move enforces), and
 * an asset two linked devices name two different people for.
 *
 * Behind intune_assign_primary_user, OFF after an upgrade and on a new install:
 * it writes assignments, custody rows and history, and fires asset.assigned
 * workflows, so it is the administrator's to switch on.
 *
 * ⚠️ RUN FROM BOTH SIDES. The join needs the device (an Intune sync) AND the
 * person's object id (an Entra import). Run only at the end of an Intune sync,
 * a person imported or adopted by Entra AFTER it waited, unassigned, for the
 * next one - so the order the two syncs ran in decided whether assets got a
 * holder. The Entra import now runs it too, through
 * intuneAssignAfterDirectoryImport().
 *
 * @return array  ['assigned' => assets given a holder, 'failed' => assets that could not be, each logged]
 *
 * @wiki Asset-Reconciliation-Developer-Guide
 */
function intuneAssignPrimaryUsers(PDO $conn): array {
    require_once __DIR__ . '/services/assets.php';
    require_once __DIR__ . '/tenancy.php';

    $defaultId = getDefaultTenantId($conn);
    // COUNT(DISTINCT) rather than MIN alone: an asset whose devices disagree
    // about who uses it is a question for a person, not a coin toss.
    $stmt = $conn->prepare(
        "SELECT d.asset_id, MIN(u.id) AS user_id
           FROM intune_devices d
           JOIN assets a               ON a.id = d.asset_id
           JOIN user_sso_identities i  ON i.source_ref = d.user_id
           JOIN auth_providers p       ON p.id = i.provider_id AND p.protocol = 'oidc'
           JOIN users u                ON u.id = i.user_id AND u.is_active = 1
          WHERE d.user_id IS NOT NULL AND d.user_id <> ''
            AND COALESCE(u.tenant_id, :def1) = COALESCE(a.tenant_id, :def2)
            AND NOT EXISTS (SELECT 1 FROM users_assets ua WHERE ua.asset_id = d.asset_id)"
          . intuneNotExcludedSql($conn, 'd')   // #674: a left-out device assigns no holder
          . assetNotRetiredSql($conn, 'a') . "
       GROUP BY d.asset_id
         HAVING COUNT(DISTINCT u.id) = 1"
    );
    $stmt->execute([':def1' => $defaultId, ':def2' => $defaultId]);

    $ctx = ActorContext::system('Intune');
    $assigned = 0; $failed = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        try {
            AssetsService::assignUser($conn, $ctx, (int)$row['asset_id'], [
                'user_id' => (int)$row['user_id'],
                'notes'   => AssetAssignmentSource::INTUNE_NOTE,
                'source'  => AssetAssignmentSource::Intune,   // GH #335: what lets "Follow changes" move it later
            ]);
            $assigned++;
        } catch (Throwable $e) {
            // One asset that cannot be assigned must not stop the rest, or the
            // sync - but it is counted, and the sync's message says how many.
            $failed++;
            error_log('[intune] assign primary user to asset ' . $row['asset_id'] . ': ' . $e->getMessage());
        }
    }
    return ['assigned' => $assigned, 'failed' => $failed];
}


/**
 * After an Entra import: give unheld assets to the people it has just imported
 * or adopted, if the administrator has switched intune_assign_primary_user on.
 *
 * Reads only the setting - not the Intune credentials - because the work is all
 * local: intune_devices already holds each device's primary user from the last
 * Intune sync. Never throws: a directory import must not fail, or report
 * itself failed, over assets.
 *
 * @return array|null  intuneAssignPrimaryUsers()'s counts, or null when switched off
 *                     (or Intune has never been set up on this install)
 */
function intuneAssignAfterDirectoryImport(PDO $conn): ?array {
    try {
        $st = $conn->prepare("SELECT setting_key, setting_value FROM system_settings
                               WHERE setting_key IN ('intune_assign_primary_user', 'intune_follow_primary_user')");
        $st->execute();
        $on = $st->fetchAll(PDO::FETCH_KEY_PAIR);
        if ((string)($on['intune_assign_primary_user'] ?? '') !== '1') return null;
        $r = intuneAssignPrimaryUsers($conn);
        // The same order as the Intune sync: fill gaps, follow changes, then say what was done (GH #335).
        $follow = (string)($on['intune_follow_primary_user'] ?? '') === '1';
        $r['moved'] = 0;
        if ($follow) {
            $m = intuneFollowPrimaryUsers($conn);
            $r['moved'] = $m['moved'];
            $r['failed'] += $m['failed'];
        }
        intuneResolveUserHistory($conn, $follow);
        return $r;
    } catch (Throwable $e) {
        error_log('[intune] assign primary users after a directory import: ' . $e->getMessage());
        return null;
    }
}

/**
 * Map an Intune operating_system string to a sensible "drive" label for
 * asset_disks. Intune only gives us a single device-level total/free figure,
 * so we fake a single drive entry whose name reflects the platform.
 *
 * @param ?string $os  Intune's operating_system text, e.g. 'Windows' or 'iOS'; null or '' gives 'System'
 */
function intuneOsToDrive(?string $os): string {
    if ($os === null || $os === '') return 'System';
    $lc = strtolower($os);
    if (str_contains($lc, 'windows')) return 'C:';
    if (str_contains($lc, 'macos') || str_contains($lc, 'mac os')) return '/';
    if (str_contains($lc, 'linux')) return '/';
    if (str_contains($lc, 'ios') || str_contains($lc, 'ipados')) return 'Internal';
    if (str_contains($lc, 'android')) return 'Internal';
    return 'System';
}

/**
 * Populate asset_disks with the single device-level total/free figure Intune
 * provides — but only for assets that have NO agent-sourced rows. The PS
 * inventory agent's per-drive data is more accurate, so we never overwrite it.
 *
 * Returns the number of asset_disks rows inserted (one per eligible asset).
 */
function intuneSyncDisks(PDO $conn): int {
    // Find linked devices with a usable storage figure. LEFT JOIN against
    // asset_disks restricted to source='agent' so we can filter to assets
    // where the agent has NOT reported any rows.
    // #674: no disks written from a left-out device's frozen storage figures.
    $devices = $conn->query(
        "SELECT id_dev.asset_id, id_dev.operating_system,
                id_dev.total_storage_bytes, id_dev.free_storage_bytes
           FROM intune_devices id_dev
          WHERE id_dev.asset_id IS NOT NULL
            AND id_dev.total_storage_bytes IS NOT NULL
            AND id_dev.total_storage_bytes > 0"
            . intuneNotExcludedSql($conn, 'id_dev') . "
            AND NOT EXISTS (
                SELECT 1 FROM asset_disks ad
                 WHERE ad.asset_id = id_dev.asset_id
                   AND ad.source = 'agent'
            )"
    )->fetchAll(PDO::FETCH_ASSOC);

    if (!$devices) return 0;

    $deleteIntune = $conn->prepare("DELETE FROM asset_disks WHERE asset_id = ? AND source = 'intune'");
    $insert = $conn->prepare(
        "INSERT INTO asset_disks (asset_id, drive, label, file_system, size_bytes, free_bytes, used_percent, source)
         VALUES (?, ?, NULL, NULL, ?, ?, ?, 'intune')"
    );

    $count = 0;
    foreach ($devices as $d) {
        $size = (int)$d['total_storage_bytes'];
        $free = $d['free_storage_bytes'] !== null ? (int)$d['free_storage_bytes'] : null;
        $usedPct = ($free !== null && $size > 0)
            ? round((($size - $free) / $size) * 100, 1)
            : null;

        $deleteIntune->execute([$d['asset_id']]);
        $insert->execute([
            (int)$d['asset_id'],
            intuneOsToDrive($d['operating_system']),
            $size,
            $free,
            $usedPct,
        ]);
        $count++;
    }
    return $count;
}

/**
 * Run the full sync for a given job id. Updates intune_sync_jobs as it goes
 * so the UI progress bar can poll. Designed for CLI worker use.
 *
 * @param int $jobId  the intune_sync_jobs id whose progress this updates
 * @return array{processed:int,failed:int,error:?string}  devices written, devices that could not be,
 *               and the error that stopped the whole sync (null when it finished)
 */
function intuneRunSync(PDO $conn, int $jobId): array {
    // TRAP: through appLogPath() - it protects logs/ before the first line (a bare mkdir left it web-readable).
    require_once __DIR__ . '/app_logs.php';
    $logFile = appLogPath('intune_sync.log');
    // Also the run's own log (Job logs Stage 2) when a background job run is open in this
    // process; a sync started from a page has none, and keeps only the file above.
    require_once __DIR__ . '/job_runs.php';
    $log = function (string $msg, string $level = 'info') use ($logFile, $jobId, $conn) {
        @file_put_contents(
            $logFile,
            sprintf("[%s] job=%d %s\n", gmdate('Y-m-d H:i:s'), $jobId, $msg),
            FILE_APPEND
        );
        JobLog::line($conn, JobRun::current(), $level, strtok($msg, "\n"));   // first line only: no stack traces in the run's log
    };

    $update = $conn->prepare(
        "UPDATE intune_sync_jobs
            SET total = :total, processed = :processed, status = :status,
                finished_datetime = :finished, message = :message
          WHERE id = :id"
    );
    $setProgress = function (int $total, int $processed, string $status, ?string $message, bool $finished) use ($update, $jobId) {
        $update->execute([
            ':id'        => $jobId,
            ':total'     => $total,
            ':processed' => $processed,
            ':status'    => $status,
            ':finished'  => $finished ? gmdate('Y-m-d H:i:s') : null,
            ':message'   => $message,
        ]);
    };

    try {
        $log('worker started');

        $settings = intuneGetSettings($conn);
        if ($settings === null) {
            throw new RuntimeException('InTune credentials not configured. Save them on the InTune settings tab first.');
        }

        $setProgress(0, 0, 'running', 'Requesting access token...', false);
        intuneGetToken($settings);
        $log('token acquired');

        $url = 'https://graph.microsoft.com/beta/deviceManagement/managedDevices?$top=100';
        $setProgress(0, 0, 'running', 'Fetching first page from Graph...', false);

        // GH #512: what this run writes is stamped no earlier than this. The database's
        // clock, not PHP's: last_seen_local is written with UTC_TIMESTAMP().
        $runStart = (string)$conn->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
        $first = intuneGraphGet($url, $settings);
        $processed = 0;
        $failed    = 0;
        $log('first page returned with ' . count($first['value'] ?? []) . ' devices');

        // GH #512: devices the import filter leaves out are not written at all. The
        // ones imported before are remembered, to be stamped once paging is done.
        $owners  = $settings['device_owners'] ?? null;
        $leftOut = [];   // Intune ids of the devices left out this run

        $upsertOne = function (array $row) use ($conn, &$processed, &$failed, &$leftOut, $owners, $log, $setProgress) {
            if (!intuneDeviceAllowed($row, $owners)) {
                if (!empty($row['id'])) $leftOut[] = (string)$row['id'];
                return;   // never written: not new, not refreshed
            }
            try {
                intuneUpsertDevice($conn, $row);
                $processed++;
            } catch (Throwable $e) {
                $failed++;
                $log("UPSERT FAIL id=" . ($row['id'] ?? '?') . " name=" . ($row['deviceName'] ?? '?') . ": " . $e->getMessage(), 'error');
            }
            if (($processed + $failed) % 10 === 0) {
                $setProgress($processed, $processed, 'running', 'Importing devices...', false);
            }
        };

        foreach (($first['value'] ?? []) as $row) $upsertOne($row);

        $next = $first['@odata.nextLink'] ?? null;
        $pageNum = 1;
        while ($next) {
            $pageNum++;
            $setProgress($processed, $processed, 'running', "Fetching page $pageNum...", false);
            $page = intuneGraphGet($next, $settings);
            foreach (($page['value'] ?? []) as $row) $upsertOne($row);
            $log("page $pageNum processed (running total $processed, failed $failed)");
            $next = $page['@odata.nextLink'] ?? null;
        }

        // GH #512: stamp the devices imported before that the filter now leaves
        // out (their assets go on System -> Maintenance), and clear the stamp on
        // any this run imported again. Never deletes a device or touches its asset.
        $excluded = intuneSettleExcluded($conn, $leftOut, $runStart);
        if ($owners !== null) {
            $log("filter (" . implode(',', $owners) . "): left_out={$excluded['left_out']}, newly_marked={$excluded['newly']}, imported_again={$excluded['back']}");
        }

        $setProgress($processed, $processed, 'running', 'Linking to assets...', false);
        $linkResult = intuneLinkDevicesToAssets($conn);
        $log("linking done: linked={$linkResult['linked']}, stubs_created={$linkResult['stubs_created']}, last_seen_updated={$linkResult['last_seen_updated']}");

        // GH #336: an asset with no type gets the one its device's kind is mapped to.
        $setProgress($processed, $processed, 'running', 'Giving assets their type...', false);
        $types = intuneApplyAssetTypes($conn);
        $log("asset types done: typed={$types['typed']}, failed={$types['failed']}");

        $holders = ['assigned' => 0, 'failed' => 0];
        if (!empty($settings['assign_primary_user'])) {
            $setProgress($processed, $processed, 'running', 'Assigning assets to their primary users...', false);
            $holders = intuneAssignPrimaryUsers($conn);
            $log("primary users done: assigned={$holders['assigned']}, failed={$holders['failed']}");
        }
        // GH #335: an asset Intune gave to somebody follows its device to the next
        // person - only behind its own setting, and only on top of assigning.
        $followed = ['moved' => 0, 'failed' => 0];
        $follow = !empty($settings['assign_primary_user']) && !empty($settings['follow_primary_user']);
        if ($follow) {
            $setProgress($processed, $processed, 'running', 'Following changes of primary user...', false);
            $followed = intuneFollowPrimaryUsers($conn);
            $log("follow done: moved={$followed['moved']}, failed={$followed['failed']}");
        }
        intuneResolveUserHistory($conn, $follow);

        $setProgress($processed, $processed, 'running', 'Updating disk usage...', false);
        $disksWritten = intuneSyncDisks($conn);
        $log("disk sync done: rows_written=$disksWritten (only for assets with no agent disk data)");

        $msg = "Synced $processed devices. {$linkResult['linked']} linked to assets ({$linkResult['stubs_created']} new asset stubs created). $disksWritten disk rows populated from Intune.";
        if (!empty($settings['assign_primary_user'])) {
            $msg .= " {$holders['assigned']} asset(s) assigned to their primary user.";
            if ($holders['failed'] > 0) $msg .= " {$holders['failed']} could not be assigned — see the PHP error log.";
        }
        if ($types['typed'] > 0) $msg .= " {$types['typed']} asset(s) given a type from Intune.";
        if ($types['failed'] > 0) $msg .= " {$types['failed']} could not be given one — see the PHP error log.";
        if ($follow) {
            $msg .= " {$followed['moved']} asset(s) moved to their device's new primary user.";
            if ($followed['failed'] > 0) $msg .= " {$followed['failed']} could not be moved — see the PHP error log.";
        }
        if ($excluded['left_out'] > 0) {
            $msg .= " {$excluded['left_out']} device(s) left out by the import filter.";
            if ($excluded['newly'] > 0) $msg .= " {$excluded['newly']} of them had been imported before: their assets are kept and listed on System → Maintenance → Assets whose Intune device is left out.";
            if (!intuneExcludedColumnReady($conn)) $msg .= " Run Database Verification so devices imported before can be listed for checking.";
        }
        if ($excluded['back'] > 0) $msg .= " {$excluded['back']} device(s) left out before were imported again.";
        if ($failed > 0) $msg .= " ($failed failed — see logs/intune_sync.log)";
        $setProgress($processed, $processed, 'done', $msg, true);
        $log("done, processed=$processed, failed=$failed");
        return ['processed' => $processed, 'failed' => $failed, 'error' => null];

    } catch (Throwable $e) {
        $msg = $e->getMessage();
        $setProgress(0, 0, 'error', $msg, true);
        $log("ERROR: $msg\n" . $e->getTraceAsString(), 'error');
        return ['processed' => 0, 'failed' => 0, 'error' => $msg];
    }
}

/**
 * When each scheduled Intune job last ran, for the settings tab (#342): the newest
 * run of intune_sync and intune_app_sync in the run history - scheduled or Run
 * now from Background jobs; the Sync buttons on the tab are not in the run
 * history - with its outcome. Skipped runs are left out. A job that has never
 * run has no row.
 *
 * @return array<string,array{started:string,outcome:string}>  job key => its last run
 */
function intuneJobsLastRun(PDO $conn): array {
    $out = [];
    try {
        // A skipped run did no work (turned away by its lock, a sync already running,
        // Assets switched off) - "last ran" means the last one that did something.
        $st = $conn->query(
            "SELECT r.job_key, r.started_datetime, r.outcome FROM job_runs r
               JOIN (SELECT job_key, MAX(id) AS id FROM job_runs
                      WHERE job_key IN ('intune_sync', 'intune_app_sync') AND outcome <> 'skipped' GROUP BY job_key) l ON l.id = r.id");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[$r['job_key']] = ['started' => $r['started_datetime'], 'outcome' => $r['outcome']];
        }
    } catch (Throwable $e) {
        // No run history on this install yet: nothing to say.
    }
    return $out;
}

/**
 * Claim a device sync: the intune_sync_jobs row it reports into, or null when one
 * is already running (or another claim holds the lock). Shared by Sync on the
 * settings tab (api/intune/sync.php) and the scheduled job (cron/intune_sync.php),
 * so the two can never run at once.
 *
 * Dead rows are failed first, so they do not block:
 *  - "running" for 10 minutes with nothing processed: a worker that died before
 *    reporting (the token and the first Graph page can take minutes, so not 2);
 *  - "running" for longer than the scheduled job's max_runtime (60 minutes),
 *    whatever it processed: a worker that died part-way.
 *
 * TRAP: the check and the insert are one step under a MySQL named lock -
 * without it the button and the scheduled job, a moment apart, could both see
 * nothing running and both start a sync. GET_LOCK names are server-wide, so the
 * name carries this database's.
 */
function intuneClaimDeviceSyncJob(PDO $conn): ?int {
    $lock = 'freeitsm.' . substr(md5((string)$conn->query('SELECT DATABASE()')->fetchColumn()), 0, 16) . ':intune_device_claim';
    $got = $conn->prepare("SELECT GET_LOCK(?, 5)");
    $got->execute([$lock]);
    if ((int)$got->fetchColumn() !== 1) return null;
    try {
        $conn->exec(
            "UPDATE intune_sync_jobs
                SET status = 'error',
                    message = 'Auto-failed: the worker stopped before finishing',
                    finished_datetime = UTC_TIMESTAMP()
              WHERE status = 'running'
                AND (   (processed = 0 AND started_datetime < (UTC_TIMESTAMP() - INTERVAL 10 MINUTE))
                     OR started_datetime < (UTC_TIMESTAMP() - INTERVAL 60 MINUTE))"
        );
        if ($conn->query("SELECT id FROM intune_sync_jobs WHERE status = 'running' ORDER BY id DESC LIMIT 1")->fetchColumn()) {
            return null;
        }
        $conn->prepare(
            "INSERT INTO intune_sync_jobs (started_datetime, status, total, processed, message)
             VALUES (UTC_TIMESTAMP(), 'running', 0, 0, 'Starting...')"
        )->execute();
        return (int)$conn->lastInsertId();
    } finally {
        $conn->prepare("SELECT RELEASE_LOCK(?)")->execute([$lock]);
    }
}

/**
 * Locate a usable PHP CLI binary so the web request can spawn a worker.
 * Tries: explicit setting → PHP_BINARY's directory → known WAMP layout → 'php' from PATH.
 * Returns the path or throws if nothing works.
 *
 * @param ?string $override  a PHP CLI path from the intune_php_exe setting, tried first; null or '' to search
 */
function intuneFindPhpExe(?string $override): string {
    $isWindows = stripos(PHP_OS_FAMILY, 'Windows') === 0 || PHP_OS_FAMILY === 'Windows';
    $exeName = $isWindows ? 'php.exe' : 'php';

    $candidates = [];
    if (!empty($override)) $candidates[] = $override;
    if (defined('PHP_BINARY') && PHP_BINARY) {
        $candidates[] = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . $exeName;
    }
    // Where this PHP was installed: /usr/bin on Debian, /usr/local/bin in the Docker image.
    if (!$isWindows) $candidates[] = PHP_BINDIR . '/' . $exeName;
    if ($isWindows) {
        // TRAP: WAMP keeps every PHP it has ever had, and glob() lists them oldest
        // first, so this used to pick the oldest - 8.0 on a box serving pages with
        // 8.4, which then failed on code that needs 8.1 (#233). The web server's own
        // version first, then newest first.
        $found = glob('c:\\wamp64\\bin\\php\\php*\\php.exe') ?: [];
        usort($found, function ($a, $b) {
            $va = preg_match('/php(\d+\.\d+\.\d+)/i', $a, $m) ? $m[1] : '0';
            $vb = preg_match('/php(\d+\.\d+\.\d+)/i', $b, $m) ? $m[1] : '0';
            if ($va === PHP_VERSION || $vb === PHP_VERSION) return ($vb === PHP_VERSION) <=> ($va === PHP_VERSION);
            return version_compare($vb, $va);
        });
        foreach ($found as $g) {
            $candidates[] = $g;
        }
    }

    foreach ($candidates as $c) {
        if ($c && is_file($c)) return $c;
    }

    // Last resort: 'php' from PATH. We don't verify, just return it.
    return $exeName;
}

/**
 * Spawn the CLI worker so it survives the web request. Returns true on success.
 *
 * @param int $jobId  the intune_sync_jobs id passed to the worker on its command line
 * @param ?string $phpExeOverride  a PHP CLI path from the settings, or null to search - see intuneFindPhpExe()
 */
function intuneSpawnWorker(int $jobId, ?string $phpExeOverride): bool {
    return intuneSpawnGenericWorker('intune_worker.php', $jobId, $phpExeOverride);
}

/**
 * Generic spawn helper used by both the device sync and the app sync workers.
 *
 * @param string $workerScriptName  the worker's file name inside scripts/, e.g. 'intune_worker.php'
 * @param int $jobId  the job id passed to the worker on its command line
 * @param ?string $phpExeOverride  a PHP CLI path from the settings, or null to search - see intuneFindPhpExe()
 */
function intuneSpawnGenericWorker(string $workerScriptName, int $jobId, ?string $phpExeOverride): bool {
    $worker = realpath(__DIR__ . '/../scripts/' . $workerScriptName);
    if (!$worker) return false;

    $phpExe = intuneFindPhpExe($phpExeOverride);

    if (stripos(PHP_OS_FAMILY, 'Windows') === 0 || PHP_OS_FAMILY === 'Windows') {
        $cmd = sprintf('start /B "" "%s" "%s" %d', $phpExe, $worker, $jobId);
    } else {
        $cmd = sprintf('nohup %s %s %d > /dev/null 2>&1 &',
            escapeshellarg($phpExe), escapeshellarg($worker), $jobId);
    }

    $h = popen($cmd, 'r');
    if ($h === false) return false;
    pclose($h);
    return true;
}

// ============================================================================
// App (software) sync — Graph $expand=detectedApps, batched into manual jobs
// ============================================================================

/**
 * Read the configured app sync batch size from system_settings, with a sane
 * default and bounds (1..500).
 */
function intuneGetAppBatchSize(PDO $conn): int {
    $stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'intune_app_batch_size'");
    $stmt->execute();
    $val = $stmt->fetchColumn();
    $n = $val === false ? 30 : (int)$val;
    if ($n < 1) $n = 1;
    if ($n > 500) $n = 500;
    return $n;
}

/**
 * Pick the next $limit assets that are good candidates for an Intune app sync:
 *   - Have a linked intune_devices row (with a usable Graph id)
 *   - Have NO 'agent'-sourced rows in software_inventory_detail (agent wins)
 *   - Aren't already pending/running in another job
 *   - With $notSince, were not in a job started at or after it (one scheduled run
 *     reads each device once)
 * Ordered by the last time an app sync was ATTEMPTED for the asset - never first,
 * then the oldest attempt. Not by the last success: a device with no apps, one
 * Intune has deleted (404) or one that keeps erroring never gets a newer
 * last_seen, and would otherwise be picked first by every batch for ever.
 *
 * @param int $limit  the most assets to return (the app sync batch size)
 * @param ?string $notSince  a UTC 'Y-m-d H:i:s'; null for no such limit
 */
function intuneGetAppSyncCandidates(PDO $conn, int $limit, ?string $notSince = null): array {
    $since = '';
    if ($notSince !== null) {
        $since = "AND NOT EXISTS (
               SELECT 1 FROM intune_app_sync_job_assets js
                JOIN intune_app_sync_jobs jj ON jj.id = js.job_id
                WHERE js.asset_id = a.id AND jj.started_datetime >= " . $conn->quote($notSince) . "
           )";
    }
    // #674: a left-out device's apps are not queued, so never read from Graph.
    $sql = "
        SELECT a.id AS asset_id, a.hostname, id_dev.intune_id,
               (SELECT MAX(j.started_datetime)
                  FROM intune_app_sync_job_assets ja
                  JOIN intune_app_sync_jobs j ON j.id = ja.job_id
                 WHERE ja.asset_id = a.id) AS last_attempt
          FROM assets a
          JOIN intune_devices id_dev ON id_dev.asset_id = a.id
         WHERE id_dev.intune_id IS NOT NULL
           AND id_dev.intune_id <> ''"
           . intuneNotExcludedSql($conn, 'id_dev') . "
           AND NOT EXISTS (
               SELECT 1 FROM software_inventory_detail d
                WHERE d.host_id = a.id AND d.source = 'agent'
           )
           AND NOT EXISTS (
               SELECT 1 FROM intune_app_sync_job_assets ja
                JOIN intune_app_sync_jobs j ON j.id = ja.job_id
                WHERE ja.asset_id = a.id
                  AND ja.status = 'pending'
                  AND j.status IN ('pending','running')
           )
           $since
         ORDER BY (last_attempt IS NULL) DESC,
                  last_attempt ASC,
                  a.id ASC
         LIMIT " . (int)$limit;
    return $conn->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

/** Minutes after which an app-sync batch still pending or running is dead, whatever it has done (#342). */
const INTUNE_APP_JOB_STALE_MINUTES = 150;

/**
 * Create a new app-sync job for the next batch of candidate assets.
 * Returns ['job_id' => int, 'asset_count' => int, 'reused' => bool].
 * If a pending/running job already exists, returns it (reused=true).
 *
 * @param ?string $notSince  passed to intuneGetAppSyncCandidates(): leave out assets already in a job started since
 */
function intuneCreateAppSyncJob(PDO $conn, ?string $notSince = null): array {
    // Self-heal FIRST, so a dead batch never turns every later one away:
    //  - pending or running for 10 minutes with nothing done: its worker never started or died;
    //  - pending or running for longer than any batch takes (INTUNE_APP_JOB_STALE_MINUTES),
    //    whatever it has done: its worker died part-way.
    $conn->exec(
        "UPDATE intune_app_sync_jobs
            SET status = 'error',
                message = 'Auto-failed: the worker stopped before finishing',
                finished_datetime = UTC_TIMESTAMP()
          WHERE status IN ('pending','running')
            AND (   (processed = 0 AND failed = 0 AND started_datetime < (UTC_TIMESTAMP() - INTERVAL 10 MINUTE))
                 OR started_datetime < (UTC_TIMESTAMP() - INTERVAL " . INTUNE_APP_JOB_STALE_MINUTES . " MINUTE))"
    );

    // Concurrency lock — only one app-sync job at a time
    $running = $conn->query(
        "SELECT id FROM intune_app_sync_jobs WHERE status IN ('pending','running') ORDER BY id DESC LIMIT 1"
    )->fetchColumn();
    if ($running) {
        $count = (int)$conn->query("SELECT COUNT(*) FROM intune_app_sync_job_assets WHERE job_id = " . (int)$running)->fetchColumn();
        return ['job_id' => (int)$running, 'asset_count' => $count, 'reused' => true];
    }

    $batch = intuneGetAppBatchSize($conn);
    $candidates = intuneGetAppSyncCandidates($conn, $batch, $notSince);
    if (!$candidates) {
        return ['job_id' => 0, 'asset_count' => 0, 'reused' => false];
    }

    $conn->beginTransaction();
    try {
        $conn->prepare(
            "INSERT INTO intune_app_sync_jobs (started_datetime, status, total, processed, failed, message)
             VALUES (UTC_TIMESTAMP(), 'pending', ?, 0, 0, 'Queued')"
        )->execute([count($candidates)]);
        $jobId = (int)$conn->lastInsertId();

        $insChild = $conn->prepare(
            "INSERT INTO intune_app_sync_job_assets (job_id, asset_id, status) VALUES (?, ?, 'pending')"
        );
        foreach ($candidates as $c) {
            $insChild->execute([$jobId, (int)$c['asset_id']]);
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollBack();
        throw $e;
    }

    return ['job_id' => $jobId, 'asset_count' => count($candidates), 'reused' => false];
}

/**
 * The scheduled software sync (#342) - cron/intune_app_sync.php's work, here so it
 * can be tested without Graph. Runs batch after batch until every eligible device
 * has been read once, or until $budgetSeconds have gone (a batch already started
 * finishes); the next run carries on with the devices tried longest ago.
 *
 *  - A batch already pending or running (Sync software on the tab) is left to
 *    finish: if that turns the run away before it did anything, the run is
 *    'skipped', not ok.
 *  - A batch that failed as a whole (no token, Graph refused) stops the run: it
 *    is 'failed', or 'partial' when earlier batches read devices.
 *  - Devices that could not be read, among others that were, make it 'partial'.
 *  - Each device once per run: a batch never takes a device that was in a batch
 *    started since this run began, whatever happened to it.
 *
 * @param int $budgetSeconds  how long the run may keep starting batches
 * @param ?callable $runBatch  fn(PDO $conn, int $jobId): void - intuneRunAppSyncJob() when null; a test's stand-in
 * @return array{outcome:string,counts:array,summary:string}  for JobRun::finish()
 */
function intuneScheduledAppSync(PDO $conn, int $budgetSeconds, ?callable $runBatch = null): array {
    $runBatch ??= 'intuneRunAppSyncJob';
    $since    = (string)$conn->query("SELECT UTC_TIMESTAMP()")->fetchColumn();
    $batch    = max(1, intuneGetAppBatchSize($conn));
    $eligible = count(intuneGetAppSyncCandidates($conn, 1000000));
    $batches  = (int)ceil($eligible / $batch);
    $started  = time();
    $devices = 0; $failed = 0; $ran = 0; $error = null; $reused = false;

    for ($i = 0; $i < $batches && time() - $started < $budgetSeconds; $i++) {
        $job = intuneCreateAppSyncJob($conn, $since);
        if ($job['reused']) { $reused = true; break; }
        if ($job['job_id'] === 0) break;   // nothing left to read
        $runBatch($conn, $job['job_id']);
        $st = $conn->prepare("SELECT status, processed, failed, message FROM intune_app_sync_jobs WHERE id = ?");
        $st->execute([$job['job_id']]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: ['status' => 'error', 'processed' => 0, 'failed' => 0, 'message' => 'The batch left no record.'];
        $ran++;
        if ($r['status'] === 'error') {
            // The whole batch failed: nothing in it was read, and the next would fail the same way.
            $failed += (int)$job['asset_count'];
            $error = (string)($r['message'] ?: 'The batch failed.');
            break;
        }
        $devices += (int)$r['processed'];
        $failed  += (int)$r['failed'];
    }

    if ($reused && $ran === 0) {
        return ['outcome' => 'skipped', 'counts' => [],
                'summary' => 'A software sync started from the settings tab was still running - left to finish.'];
    }
    $outcome = ($error === null && $failed === 0) ? 'ok' : ($devices > 0 ? 'partial' : 'failed');
    $summary = "{$devices} device(s) read in {$ran} batch(es), {$failed} failed, of {$eligible} eligible.";
    if ($error !== null) $summary .= ' A batch failed as a whole: ' . $error;
    if ($reused) $summary .= ' Stopped: a batch started from the settings tab is running.';
    return ['outcome' => $outcome, 'counts' => ['devices' => $devices, 'failed' => $failed, 'batches' => $ran], 'summary' => $summary];
}

/**
 * What failed in one run of the scheduled software sync - the job registry's `details` reader
 * for intune_app_sync, shown as "Failed items" in the run's window (Reporting -> Logs ->
 * Background jobs) and printed to stderr by cron/intune_app_sync.php.
 *
 * The reasons were always recorded (intune_app_sync_job_assets.error_message) but shown
 * nowhere: the run said "82 failed" and nothing said why (Job-Logs-Design, Stage 1).
 *
 * A run owns the batches STARTED while it ran (both clocks are UTC). A batch that failed as a
 * whole (its credentials, a Graph outage) is one row with the batch's own message - its
 * devices were never tried, so listing them would repeat the same reason a hundred times.
 *
 * TRAP: these are NOT job_run_sources rows. Health treats a source's newest row as its current
 * state, so a device that failed once would stay "failing" until a success row was written
 * for it - every device, every run, to keep the health page honest.
 *
 * @param array $run  the job_runs row (started_datetime, finished_datetime - null while running)
 * @param int $limit  most rows returned; 'total' counts them all
 * @return array{total:int, items:list<array{label:string,message:string}>}
 */
function intuneAppSyncRunFailures(PDO $conn, array $run, int $limit = 500): array {
    $from = (string)$run['started_datetime'];
    $to   = (string)($run['finished_datetime'] ?? '') ?: gmdate('Y-m-d H:i:s');
    $limit = max(1, min(5000, $limit));

    $s = $conn->prepare(
        "SELECT a.hostname, ja.asset_id, ja.error_message
           FROM intune_app_sync_jobs j
           JOIN intune_app_sync_job_assets ja ON ja.job_id = j.id AND ja.status = 'error'
      LEFT JOIN assets a ON a.id = ja.asset_id
          WHERE j.started_datetime BETWEEN ? AND ? AND j.status <> 'error'
          ORDER BY ja.id
          LIMIT {$limit}");
    $s->execute([$from, $to]);
    $items = array_map(fn($r) => [
        // A device whose asset was deleted since still gets a row - by its number, never hidden.
        'label'   => (string)($r['hostname'] ?? '') !== '' ? (string)$r['hostname'] : '#' . (int)$r['asset_id'],
        'message' => (string)($r['error_message'] ?? ''),
    ], $s->fetchAll(PDO::FETCH_ASSOC));

    $c = $conn->prepare(
        "SELECT COUNT(*) FROM intune_app_sync_jobs j
           JOIN intune_app_sync_job_assets ja ON ja.job_id = j.id AND ja.status = 'error'
          WHERE j.started_datetime BETWEEN ? AND ? AND j.status <> 'error'");
    $c->execute([$from, $to]);
    $total = (int)$c->fetchColumn();

    $b = $conn->prepare(
        "SELECT id, total, message FROM intune_app_sync_jobs
          WHERE started_datetime BETWEEN ? AND ? AND status = 'error' ORDER BY id");
    $b->execute([$from, $to]);
    foreach ($b->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $total++;
        if (count($items) < $limit) {
            $items[] = ['label'   => 'Batch ' . (int)$r['id'] . ' (' . (int)$r['total'] . ' device(s))',
                        'message' => (string)($r['message'] ?: 'The batch failed.')];
        }
    }
    return ['total' => $total, 'items' => $items];
}

/**
 * Fetch the detectedApps array for a single Intune-managed device.
 *
 * @param string $intuneId  the device's Graph managedDevice id (intune_devices.intune_id)
 * @param array $settings  the connection settings from intuneGetSettings()
 */
function intuneFetchDeviceApps(string $intuneId, array $settings): array {
    $url = 'https://graph.microsoft.com/beta/deviceManagement/managedDevices/'
         . rawurlencode($intuneId) . '?$expand=detectedApps';
    $r = intuneGraphGet($url, $settings);
    return $r['detectedApps'] ?? [];
}

/**
 * Wipe and re-write the source='intune' software rows for a single asset.
 * Apps catalogue (software_inventory_apps) is shared with the agent — we
 * dedupe on (display_name, publisher).
 *
 * @param array $apps  Graph detectedApps entries (displayName, publisher, version, sizeInByte); entries with no name are skipped
 */
function intuneUpsertSoftwareForAsset(PDO $conn, int $assetId, array $apps): int {
    /* TRAP (found through a client's job log, 9 Dec 2026): Intune's detectedApps can list the
       SAME app more than once for one device - typically two versions side by side. Both map
       to one software_inventory_apps row, and software_inventory_detail allows one row per
       (host, app, source), so the second insert failed the whole device ("Duplicate entry ...
       ux_software_detail_host_app_source"). Rows are now gathered per app RECORD first (not
       per name - two names the collation treats as equal are one app too) and the newest
       version kept.
       And the wipe-and-rewrite is ONE transaction: it used to delete the device's list, write
       apps until the failure and stop, leaving a half list that every later run repeated. */
    $own = !$conn->inTransaction();
    $discovered = [];
    if ($own) $conn->beginTransaction();
    try {
        $count = intuneWriteSoftwareForAsset($conn, $assetId, $apps, $discovered);
        if ($own) $conn->commit();
    } catch (Throwable $e) {
        if ($own && $conn->inTransaction()) $conn->rollBack();
        throw $e;
    }
    // New applications are announced only once they are committed - a workflow must never act
    // on an app row a rollback then takes away.
    if ($discovered) {
        require_once dirname(__DIR__) . '/workflow/includes/engine.php';
        foreach ($discovered as $d) WorkflowEngine::dispatch('software.application_discovered', ['application' => $d]);
    }
    return $count;
}

/**
 * The body of intuneUpsertSoftwareForAsset(), inside its transaction.
 *
 * @param array $discovered  filled with the applications created here (id, name, publisher), announced after commit
 */
function intuneWriteSoftwareForAsset(PDO $conn, int $assetId, array $apps, array &$discovered): int {
    // Wipe previous Intune rows for this asset so the import is idempotent.
    $conn->prepare("DELETE FROM software_inventory_detail WHERE host_id = ? AND source = 'intune'")
         ->execute([$assetId]);

    $appCache = [];
    $rowsByApp = [];   // app id => [version, size] - one row per app, the newest version
    $count = 0;

    $findApp = $conn->prepare(
        "SELECT id FROM software_inventory_apps
          WHERE display_name = ? AND (publisher IS NULL AND ? IS NULL OR publisher = ?)"
    );
    $insertApp = $conn->prepare(
        "INSERT INTO software_inventory_apps (display_name, publisher) VALUES (?, ?)"
    );
    $insertDetail = $conn->prepare(
        "INSERT INTO software_inventory_detail
            (host_id, app_id, display_version, estimated_size, system_component, created_at, last_seen, source)
         VALUES (?, ?, ?, ?, 0, UTC_TIMESTAMP(), UTC_TIMESTAMP(), 'intune')"
    );

    foreach ($apps as $app) {
        $displayName = isset($app['displayName']) ? trim((string)$app['displayName']) : '';
        if ($displayName === '') continue;

        $publisher = (isset($app['publisher']) && trim((string)$app['publisher']) !== '')
            ? trim((string)$app['publisher']) : null;
        $version = isset($app['version']) ? (string)$app['version'] : null;
        $sizeBytes = (isset($app['sizeInByte']) && is_numeric($app['sizeInByte']))
            ? (string)$app['sizeInByte'] : null;

        $appKey = strtolower($displayName) . '|' . strtolower($publisher ?? '');
        if (isset($appCache[$appKey])) {
            $appId = $appCache[$appKey];
        } else {
            $findApp->execute([$displayName, $publisher, $publisher]);
            $row = $findApp->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $appId = (int)$row['id'];
            } else {
                $insertApp->execute([$displayName, $publisher]);
                $appId = (int)$conn->lastInsertId();
                $discovered[] = ['id' => $appId, 'name' => $displayName, 'publisher' => $publisher];
            }
            $appCache[$appKey] = $appId;
        }

        // The same app twice on one device: keep the newer version (version_compare, so 10.2 beats 9.8).
        $prev = $rowsByApp[$appId] ?? null;
        if ($prev === null || version_compare((string)$version, (string)$prev[0], '>')) {
            $rowsByApp[$appId] = [$version, $sizeBytes];
        }
    }

    foreach ($rowsByApp as $appId => [$version, $sizeBytes]) {
        $insertDetail->execute([$assetId, $appId, $version, $sizeBytes]);
        $count++;
    }

    return $count;
}

/**
 * Run an app-sync job: iterate its child rows, fetch detectedApps from Graph
 * for each asset, upsert into software_inventory_*, and tick progress.
 * Designed for CLI worker use.
 *
 * @param int $jobId  the intune_app_sync_jobs id whose pending assets are synced
 */
function intuneRunAppSyncJob(PDO $conn, int $jobId): void {
    // TRAP: through appLogPath() - it protects logs/ before the first line (a bare mkdir left it web-readable).
    require_once __DIR__ . '/app_logs.php';
    $logFile = appLogPath('intune_app_sync.log');
    // Also the run's own log (Job logs Stage 2) when a background job run is open in this
    // process; a sync started from a page has none, and keeps only the file above.
    require_once __DIR__ . '/job_runs.php';
    $log = function (string $msg, string $level = 'info') use ($logFile, $jobId, $conn) {
        @file_put_contents(
            $logFile,
            sprintf("[%s] job=%d %s\n", gmdate('Y-m-d H:i:s'), $jobId, $msg),
            FILE_APPEND
        );
        JobLog::line($conn, JobRun::current(), $level, strtok($msg, "\n"));   // first line only: no stack traces in the run's log
    };

    $jobUpdate = $conn->prepare(
        "UPDATE intune_app_sync_jobs
            SET status = :status, processed = :processed, failed = :failed,
                finished_datetime = :finished, message = :message
          WHERE id = :id"
    );
    $childUpdate = $conn->prepare(
        "UPDATE intune_app_sync_job_assets
            SET status = :status, error_message = :error_message,
                synced_datetime = :synced, app_count = :app_count
          WHERE id = :id"
    );

    try {
        $log('app sync worker started');

        $settings = intuneGetSettings($conn);
        if ($settings === null) {
            throw new RuntimeException('InTune credentials not configured.');
        }

        $jobUpdate->execute([
            ':status' => 'running', ':processed' => 0, ':failed' => 0,
            ':finished' => null, ':message' => 'Running...', ':id' => $jobId,
        ]);

        $children = $conn->prepare(
            "SELECT ja.id AS child_id, ja.asset_id, id_dev.intune_id, a.hostname, "
               . (intuneExcludedColumnReady($conn) ? 'id_dev.excluded_datetime' : 'NULL') . " AS excluded_datetime
               FROM intune_app_sync_job_assets ja
               JOIN assets a ON a.id = ja.asset_id
          LEFT JOIN intune_devices id_dev ON id_dev.asset_id = ja.asset_id
              WHERE ja.job_id = ? AND ja.status = 'pending'
              ORDER BY ja.id"
        );
        $children->execute([$jobId]);
        $rows = $children->fetchAll(PDO::FETCH_ASSOC);

        $processed = 0;
        $failed = 0;

        foreach ($rows as $row) {
            $childId = (int)$row['child_id'];
            $assetId = (int)$row['asset_id'];
            $intuneId = $row['intune_id'] ?? null;
            $hostname = $row['hostname'] ?? '?';

            // #674: a device the import filter left out AFTER this job was queued is
            // skipped the same way - its apps are not read from Graph or rewritten.
            $leftOut = !empty($row['excluded_datetime']);
            if (!$intuneId || $leftOut) {
                $childUpdate->execute([
                    ':status' => 'obsolete',
                    ':error_message' => $leftOut ? 'Left out by the Intune import filter' : 'No linked intune_devices row',
                    ':synced' => null, ':app_count' => null, ':id' => $childId,
                ]);
                $log("asset_id=$assetId ($hostname) skipped: " . ($leftOut ? 'left out by the import filter' : 'no intune_id'), 'warning');
                $processed++;
                $jobUpdate->execute([
                    ':status' => 'running', ':processed' => $processed, ':failed' => $failed,
                    ':finished' => null, ':message' => "Processing $processed of " . count($rows) . "...",
                    ':id' => $jobId,
                ]);
                continue;
            }

            try {
                $apps = intuneFetchDeviceApps($intuneId, $settings);
                $count = intuneUpsertSoftwareForAsset($conn, $assetId, $apps);
                $childUpdate->execute([
                    ':status' => 'done',
                    ':error_message' => null,
                    ':synced' => gmdate('Y-m-d H:i:s'),
                    ':app_count' => $count,
                    ':id' => $childId,
                ]);
                $log("asset_id=$assetId ($hostname) ok: $count apps", 'detail');
                $processed++;
            } catch (Throwable $e) {
                $msg = $e->getMessage();
                // 404 = device deleted in Intune since the device sync ran
                if (stripos($msg, 'HTTP 404') !== false) {
                    $childUpdate->execute([
                        ':status' => 'obsolete',
                        ':error_message' => 'Device not found in Intune (likely deleted)',
                        ':synced' => null, ':app_count' => null, ':id' => $childId,
                    ]);
                    $log("asset_id=$assetId ($hostname) obsolete: 404 - the device is no longer in Intune", 'warning');
                    $processed++;
                } else {
                    $childUpdate->execute([
                        ':status' => 'error',
                        ':error_message' => substr($msg, 0, 1000),
                        ':synced' => null, ':app_count' => null, ':id' => $childId,
                    ]);
                    $log("asset_id=$assetId ($hostname) FAIL: $msg", 'error');
                    $failed++;
                }
            }

            $jobUpdate->execute([
                ':status' => 'running', ':processed' => $processed, ':failed' => $failed,
                ':finished' => null, ':message' => "Processing " . ($processed + $failed) . " of " . count($rows) . "...",
                ':id' => $jobId,
            ]);
        }

        $msg = "Synced apps for $processed of " . count($rows) . " assets.";
        if ($failed > 0) $msg .= " ($failed failed — see logs/intune_app_sync.log)";
        $jobUpdate->execute([
            ':status' => 'done', ':processed' => $processed, ':failed' => $failed,
            ':finished' => gmdate('Y-m-d H:i:s'), ':message' => $msg, ':id' => $jobId,
        ]);
        $log("done, processed=$processed, failed=$failed");

    } catch (Throwable $e) {
        $msg = $e->getMessage();
        $jobUpdate->execute([
            ':status' => 'error', ':processed' => 0, ':failed' => 0,
            ':finished' => gmdate('Y-m-d H:i:s'), ':message' => $msg, ':id' => $jobId,
        ]);
        $log("ERROR: $msg\n" . $e->getTraceAsString(), 'error');
    }
}

/**
 * Spawn the CLI app-sync worker.
 *
 * @param int $jobId  the intune_app_sync_jobs id passed to the worker on its command line
 * @param ?string $phpExeOverride  a PHP CLI path from the settings, or null to search - see intuneFindPhpExe()
 */
function intuneSpawnAppWorker(int $jobId, ?string $phpExeOverride): bool {
    return intuneSpawnGenericWorker('intune_app_worker.php', $jobId, $phpExeOverride);
}
