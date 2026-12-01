<?php
/**
 * API: The equipment assigned to the signed-in portal user (discussion #57).
 *
 * ⚠️ This endpoint is the whole of the portal's permission rule, and it is a
 * deliberately narrow one: a portal user may only ever attach equipment that is
 * assigned to THEM. There is no search, no browsing, and no id parameter — the
 * user is taken from the session and nothing else is reachable.
 *
 * That does leave shared equipment out of a user's reach: nobody is assigned the
 * TV in a meeting room, so it cannot be picked here. That is the accepted
 * behaviour, not an oversight — the alternatives (exposing every unassigned
 * asset, or asking end users to understand a "shared" flag) were judged more
 * confusing and more leaky than letting an analyst attach it afterwards.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';

header('Content-Type: application/json');

if (!isset($_SESSION['ss_user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

$userId = (int)$_SESSION['ss_user_id'];

try {
    $conn = connectToDatabase();
    // GH #217: nothing from a module switched off for the install.
    requireModuleOnJson($conn, 'assets');

    // INNER JOIN, deliberately: users_assets carries no foreign key on asset_id
    // and there are orphan rows on real installs, which would otherwise come
    // back as blank entries in the dropdown.
    $stmt = $conn->prepare(
        "SELECT a.id AS asset_id, a.hostname, a.manufacturer, a.model,
                a.service_tag, a.asset_tag,
                ty.name AS type_name
           FROM users_assets ua
           JOIN assets a          ON a.id = ua.asset_id
      LEFT JOIN asset_types ty    ON ty.id = a.asset_type_id
          WHERE ua.user_id = ?
       ORDER BY ty.name, a.hostname, a.asset_tag"
    );
    $stmt->execute([$userId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as &$r) { $r['asset_id'] = (int)$r['asset_id']; }
    unset($r);

    // GH #437: licences - their own seats and their devices' - and software added by hand to
    // their devices, when System -> Self-service portal says so. Never a licence key, cost or
    // anything but the name: this is a requester, not the person who manages the licence.
    $licences = null; $software = null;
    require_once '../../includes/self_service_settings.php';
    if (selfServicePortalSettings($conn)['show_my_licences'] && moduleIsEnabled($conn, 'software')) {
        require_once '../../includes/services/software_seats.php';
        $licences = array_map(fn($l) => ['app' => $l['app'], 'type' => $l['type'], 'via_asset_id' => $l['via_asset_id']],
                              SoftwareSeats::forPerson($conn, $userId));
        $software = [];
        $ids = array_column($rows, 'asset_id');
        if ($ids) {
            $in = implode(',', array_map('intval', $ids));
            foreach ($conn->query("SELECT d.host_id, a.display_name, d.display_version FROM software_inventory_detail d
                                     JOIN software_inventory_apps a ON a.id = d.app_id
                                    WHERE d.source = 'manual' AND d.host_id IN ($in) ORDER BY a.display_name") as $s) {
                $software[(int)$s['host_id']][] = ['name' => $s['display_name'], 'version' => $s['display_version']];
            }
        }
    }
    echo json_encode(['success' => true, 'assets' => $rows, 'licences' => $licences, 'software' => $software]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => 'Could not load your equipment']);
}
