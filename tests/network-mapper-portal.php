<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Network maps on the self-service portal (discussion #503 - stage 3 of the wiki page
 * Network-Mapper-Viewing-Design): every rule is the server's, so this tests the server.
 *
 *   php tests/network-mapper-portal.php [base-url]
 *
 * A ZZ diagram with two layers (one shown, one not), ZZ CMDB objects (one with no company,
 * one in the person's company, one in ANOTHER company, one linked to the first, one only on
 * the hidden layer), a connector to the hidden object and a picture on each layer. Then:
 *   - switched off (System -> Self-service portal) = no views, whatever exists
 *   - a view for everyone: the shown layer and the background only; the hidden layer's
 *     node, its connector and its picture never sent; another company's object never sent
 *   - hover: only the ticked property; linked items only of a ticked class, with theirs
 *   - no analyst names, no article ids, no CMDB link targets in what is sent
 *   - a People-group view: a member sees it, someone else gets not_found
 *   - a new version: the view keeps working and shows the newest version
 *   - Read only Network Mapper cannot add a view; deleting the map removes its views
 *   - HTTP (with a base URL): the list, the map, a picture shown (200) and one not (404),
 *     a view not theirs (404 / back to the list), and no analyst endpoint reachable
 * Positive controls throughout: the same checks pass for what SHOULD be sent.
 *
 * @wiki Network-Mapper-Portal-Developer-Guide
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/network_portal.php';

$BASE = isset($argv[1]) ? rtrim($argv[1], '/') . '/' : null;
$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}
$code = function (callable $fn): string {
    try { $fn(); return ''; } catch (ServiceError $e) { return $e->errorCode; }
};

$conn = connectToDatabase();
if (!NetworkPortalService::ready($conn)) { echo "Run Database Verification first (the portal tables are missing).\n"; exit(1); }
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ admin');
$defTenant = (int)getDefaultTenantId($conn);
// A portal person in the default company (or none), and another company to be "not theirs".
$user = (int)$conn->query("SELECT id FROM users WHERE is_active = 1 AND (tenant_id IS NULL OR tenant_id = {$defTenant}) ORDER BY id LIMIT 1")->fetchColumn();
$other = (int)$conn->query("SELECT id FROM tenants WHERE id <> {$defTenant} ORDER BY id LIMIT 1")->fetchColumn();
$madeTenant = 0;
if (!$other) {   // a one-company install: a ZZ company for the run, removed in finally
    $conn->prepare("INSERT INTO tenants (name) VALUES ('ZZ-NMP other company')")->execute();
    $other = $madeTenant = (int)$conn->lastInsertId();
}
$class = $conn->query("SELECT c.id, p.property_key AS k1, p2.property_key AS k2 FROM cmdb_classes c
                        JOIN cmdb_class_properties p ON p.class_id = c.id AND p.property_type = 'text'
                        JOIN cmdb_class_properties p2 ON p2.class_id = c.id AND p2.property_type = 'text' AND p2.id <> p.id
                       ORDER BY c.id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$relType = (int)$conn->query("SELECT id FROM cmdb_relationship_types ORDER BY id LIMIT 1")->fetchColumn();
$icon = (int)$conn->query("SELECT id FROM network_icon_library_icons ORDER BY id LIMIT 1")->fetchColumn();
$icon2 = (int)$conn->query("SELECT id FROM network_icon_library_icons WHERE id <> {$icon} ORDER BY id LIMIT 1")->fetchColumn();
if (!$admin || !$user || !$class || !$relType || !$icon || !$icon2) {
    echo "Needs an admin, an active portal person, a CMDB class with two text properties, a relationship type and two icons.\n"; exit(1);
}
$classId = (int)$class['id'];
$settingBefore = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'self_service_maps'")->fetchColumn();
$setMaps = function (string $v) use ($conn) {
    $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('self_service_maps', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$v]);
    selfServicePortalSettings($conn, true);   // it caches per request - this test is one request, so read it fresh
};
$objIds = []; $diagramId = 0; $relId = 0;
$mk = function (string $name, ?int $tenant) use ($conn, $classId, &$objIds): int {
    $conn->prepare("INSERT INTO cmdb_objects (class_id, name, tenant_id) VALUES (?, ?, ?)")->execute([$classId, $name, $tenant]);
    return $objIds[] = (int)$conn->lastInsertId();
};

echo "\nNetwork maps on the portal (discussion #503)\n" . str_repeat('=', 70) . "\n";
try {
    $aOpen  = $mk('ZZ-NMP open', null);                 // no company - everyone the view is for
    $aOwn   = $mk('ZZ-NMP own', $defTenant);            // the person's company
    $aOther = $other ? $mk('ZZ-NMP other', $other) : 0; // another company - never sent
    $aLink  = $mk('ZZ-NMP linked', null);               // linked to "open"
    $aHid   = $mk('ZZ-NMP hidden layer', null);         // on the layer the view does not show
    $pid = $conn->prepare("SELECT id FROM cmdb_class_properties WHERE class_id = ? AND property_key = ?");
    $setProp = function (int $obj, string $key, string $val) use ($conn, $pid, $classId) {
        $pid->execute([$classId, $key]);
        $conn->prepare("INSERT INTO cmdb_object_properties (object_id, property_id, value_text) VALUES (?, ?, ?)")->execute([$obj, (int)$pid->fetchColumn(), $val]);
    };
    $setProp($aOpen, $class['k1'], 'ZZ shown value');
    $setProp($aOpen, $class['k2'], 'ZZ secret value');
    $setProp($aLink, $class['k1'], 'ZZ linked value');
    $conn->prepare("INSERT INTO cmdb_object_relationships (from_object_id, to_object_id, relationship_type_id) VALUES (?, ?, ?)")->execute([$aOpen, $aLink, $relType]);
    $relId = (int)$conn->lastInsertId();

    $nodes = [['ref' => 'o', 'cmdb_object_id' => $aOpen, 'x' => 10, 'y' => 10, 'page_key' => 0, 'layer_key' => 0],
              ['ref' => 'w', 'cmdb_object_id' => $aOwn, 'x' => 100, 'y' => 10, 'page_key' => 0, 'layer_key' => 0],
              ['ref' => 'h', 'cmdb_object_id' => $aHid, 'x' => 200, 'y' => 10, 'page_key' => 0, 'layer_key' => 1]];
    if ($aOther) $nodes[] = ['ref' => 'x', 'cmdb_object_id' => $aOther, 'x' => 300, 'y' => 10, 'page_key' => 0, 'layer_key' => 0];
    $diagramId = NetworkMapperService::createDiagram($conn, $ctx, [
        'title' => 'ZZ-NMP map',
        'pages' => [['page_key' => 0, 'name' => 'ZZ page']],
        'layers' => [['page_key' => 0, 'layer_key' => 0, 'name' => 'ZZ shown'], ['page_key' => 0, 'layer_key' => 1, 'name' => 'ZZ hidden']],
        'nodes' => $nodes,
        'connectors' => [['from_ref' => 'o', 'to_ref' => 'w'], ['from_ref' => 'o', 'to_ref' => 'h']],
        'shapes' => [['shape_type' => 'icon', 'icon_id' => $icon, 'x' => 0, 'y' => 0, 'w' => 50, 'h' => 50, 'page_key' => 0, 'layer_key' => 0],
                     ['shape_type' => 'icon', 'icon_id' => $icon2, 'x' => 0, 'y' => 0, 'w' => 50, 'h' => 50, 'page_key' => 0, 'layer_key' => 1]],
    ]);
    ok('POSITIVE CONTROL: the ZZ map was made', $diagramId > 0);

    $viewId = NetworkPortalService::saveView($conn, $ctx, $diagramId, ['name' => 'ZZ-NMP everyone', 'is_everyone' => 1, 'layers' => ['0:0'],
        'hover' => ['props' => [(string)$classId => [$class['k1']]], 'linked' => [$classId]]]);
    ok('a view can be added', $viewId > 0);

    // Switched off: nothing, whatever exists.
    $setMaps('0');
    ok('switched off: no views for anybody', NetworkPortalService::viewsForUser($conn, $user) === []);
    ok('switched off: the view cannot be opened', $code(fn() => NetworkPortalService::payload($conn, $user, $viewId)) === 'not_found');
    $setMaps('1');
    ok('POSITIVE CONTROL: switched on, they see it', in_array($viewId, array_column(NetworkPortalService::viewsForUser($conn, $user), 'id'), true));

    $p = NetworkPortalService::payload($conn, $user, $viewId);
    $names = array_column($p['nodes'], 'name');
    ok('the shown layer\'s objects are sent (no company, and their company)', in_array('ZZ-NMP open', $names, true) && in_array('ZZ-NMP own', $names, true), json_encode($names));
    ok('the hidden layer\'s object is never sent', !in_array('ZZ-NMP hidden layer', $names, true));
    if ($aOther) ok('another company\'s object is never sent', !in_array('ZZ-NMP other', $names, true));
    else echo "  SKIP  another company (this install has one company)\n";
    ok('only the shown layer\'s connector is sent', count($p['connectors']) === 1, (string)count($p['connectors']));
    ok('only the shown layer\'s picture is sent', array_column($p['shapes'], 'icon_id') === [$icon], json_encode(array_column($p['shapes'], 'icon_id')));
    ok('only the shown layer is listed', array_column($p['layers'], 'name') === ['ZZ shown'], json_encode(array_column($p['layers'], 'name')));
    $h = (array)$p['hover'];
    $ho = $h[(string)$aOpen] ?? null;
    ok('hover: the ticked property is sent', $ho && array_column($ho['props'], 'value') === ['ZZ shown value'], json_encode($ho));
    ok('hover: the unticked one is not', strpos(json_encode($p), 'ZZ secret value') === false);
    ok('hover: the linked item of a ticked class, with its own property', $ho && count($ho['linked']) === 1 && $ho['linked'][0]['name'] === 'ZZ-NMP linked'
        && array_column($ho['linked'][0]['props'], 'value') === ['ZZ linked value'], json_encode($ho['linked'] ?? null));
    $json = json_encode($p);
    ok('no analyst name and no branding is sent', $p['diagram']['author_name'] === '' && $p['diagram']['header_left'] === '' && strpos($json, 'created_by') === false);
    ok('no article id is sent', !array_filter(array_column($p['nodes'], 'article_id')) && !array_filter(array_column($p['shapes'], 'article_id')));
    ok('a picture on a shown shape is served', NetworkPortalService::iconFor($conn, $user, $viewId, $icon) !== null);
    ok('a picture only on the hidden layer is not', NetworkPortalService::iconFor($conn, $user, $viewId, $icon2) === null);

    // Linked items: a class not ticked lists nothing.
    NetworkPortalService::saveView($conn, $ctx, $diagramId, ['id' => $viewId, 'name' => 'ZZ-NMP everyone', 'is_everyone' => 1, 'layers' => ['0:0'],
        'hover' => ['props' => [(string)$classId => [$class['k1']]], 'linked' => []]]);
    $h = (array)NetworkPortalService::payload($conn, $user, $viewId)['hover'];
    ok('with no linked class ticked, no linked items are listed', ($h[(string)$aOpen]['linked'] ?? null) === []);

    // A People-group view: a member sees it, someone else does not.
    $g = $conn->query("SELECT gm.group_id, gm.user_id FROM directory_group_members gm JOIN users u ON u.id = gm.user_id AND u.is_active = 1 ORDER BY gm.group_id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($g) {
        $nonMember = (int)$conn->query("SELECT u.id FROM users u WHERE u.is_active = 1 AND NOT EXISTS (SELECT 1 FROM directory_group_members m WHERE m.user_id = u.id AND m.group_id = " . (int)$g['group_id'] . ") ORDER BY u.id LIMIT 1")->fetchColumn();
        $gv = NetworkPortalService::saveView($conn, $ctx, $diagramId, ['name' => 'ZZ-NMP group', 'is_everyone' => 0, 'groups' => [(int)$g['group_id']], 'layers' => ['0:0']]);
        ok('POSITIVE CONTROL: a member of the group opens the group view', isset(NetworkPortalService::payload($conn, (int)$g['user_id'], $gv)['nodes']));
        ok('someone outside the group cannot', $nonMember > 0 && $code(fn() => NetworkPortalService::payload($conn, $nonMember, $gv)) === 'not_found');
    } else {
        echo "  SKIP  People-group view (no People group with members on this install)\n";
    }
    ok('a view must be for someone', $code(fn() => NetworkPortalService::saveView($conn, $ctx, $diagramId, ['name' => 'ZZ-NMP nobody', 'is_everyone' => 0])) === 'missing_field');

    // A new version: the view follows the map.
    $v2 = NetworkMapperService::createVersion($conn, $ctx, $diagramId, ['version_label' => 'v2', 'title' => 'ZZ-NMP map v2']);
    $p2 = NetworkPortalService::payload($conn, $user, $viewId);
    ok('after a new version the view shows the newest one', $p2['diagram']['id'] === $v2 && $p2['diagram']['title'] === 'ZZ-NMP map v2', json_encode($p2['diagram']['id']));
    ok('and the same layer is still shown', array_column($p2['layers'], 'name') === ['ZZ shown']);

    // Read only Network Mapper cannot add a view.
    $plain = (int)$conn->query("SELECT a.id FROM analysts a WHERE a.is_active = 1 AND a.is_admin = 0 AND a.can_access_all_modules = 0
        AND NOT EXISTS (SELECT 1 FROM analyst_modules m WHERE m.analyst_id = a.id AND m.module_key = 'network-mapper')
        AND NOT EXISTS (SELECT 1 FROM analyst_teams at WHERE at.analyst_id = a.id) ORDER BY a.id LIMIT 1")->fetchColumn();
    if ($plain) {
        $conn->prepare("INSERT INTO analyst_modules (analyst_id, module_key, access_level) VALUES (?, 'network-mapper', 'read')")->execute([$plain]);
        try {
            ok('Read only Network Mapper cannot add a view', $code(fn() => NetworkPortalService::saveView($conn, new ActorContext($plain, null, 'ui', 'en', 'ZZ'), $diagramId, ['name' => 'ZZ-NMP ro', 'is_everyone' => 1])) === 'read_only');
        } finally {
            $conn->prepare("DELETE FROM analyst_modules WHERE analyst_id = ? AND module_key = 'network-mapper' AND access_level = 'read'")->execute([$plain]);
        }
    }

    if ($BASE !== null) {
        $sess = 'zznmp' . bin2hex(random_bytes(4));
        file_put_contents(session_save_path() . '/sess_' . $sess, 'ss_user_id|i:' . $user . ';ss_user_name|s:2:"ZZ";');
        $http = function (string $path) use ($BASE, $sess) {
            $ch = curl_init($BASE . $path);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => 'PHPSESSID=' . $sess]);
            $body = (string)curl_exec($ch);
            return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), $body, (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL)];
        };
        [$c, $b] = $http('api/self-service/maps.php?action=list');
        ok('HTTP: the list has the view', $c === 200 && strpos($b, '"id":' . $viewId) !== false, substr($b, 0, 120));
        [$c, $b] = $http('api/self-service/maps.php?action=map&view=' . $viewId);
        ok('HTTP: the map is sent, filtered', $c === 200 && strpos($b, 'ZZ-NMP open') !== false && strpos($b, 'ZZ-NMP hidden layer') === false, substr($b, 0, 120));
        [$c] = $http('api/self-service/maps.php?action=icon&view=' . $viewId . '&id=' . $icon);
        ok('HTTP: a shown picture is served', $c === 200, (string)$c);
        [$c] = $http('api/self-service/maps.php?action=icon&view=' . $viewId . '&id=' . $icon2);
        ok('HTTP: a hidden picture is a 404', $c === 404, (string)$c);
        if (isset($gv, $nonMember) && $nonMember !== $user && !in_array($user, [(int)$g['user_id']], true)) {
            [$c] = $http('api/self-service/maps.php?action=map&view=' . $gv);
            ok('HTTP: a view not theirs is a 404', $c === 404, (string)$c);
            [$c, $b, $r] = $http('self-service/maps.php?view=' . $gv);
            ok('HTTP: and its page sends them back to the list', $c === 302 && substr($r, -8) === 'maps.php', "$c $r");
        }
        [$c, $b] = $http('self-service/maps.php?view=' . $viewId);
        ok('HTTP: the map page presents in portal mode', $c === 200 && strpos($b, 'window.NM_PORTAL') !== false && strpos($b, 'class="module-read-only nm-portal"') !== false);
        [$c, $b] = $http('api/network-mapper/get_diagram.php?id=' . $diagramId);
        ok('HTTP: a portal session cannot reach the analyst endpoint', strpos($b, 'ZZ-NMP open') === false, substr($b, 0, 80));
        $setMaps('0');
        [$c, $b, $r] = $http('self-service/maps.php');
        ok('HTTP: switched off, the page goes back to the portal home', $c === 302 && substr($r, -9) === 'index.php', "$c $r");
        $setMaps('1');
        @unlink(session_save_path() . '/sess_' . $sess);
    } else {
        echo "  SKIP  HTTP checks (no base URL)\n";
    }

    // Deleting the whole map removes its views.
    NetworkMapperService::deleteDiagram($conn, $ctx, $diagramId, true);
    $diagramId = 0;
    ok('deleting the map removes its views', (int)$conn->query("SELECT COUNT(*) FROM network_diagram_portal_views WHERE name LIKE 'ZZ-NMP%'")->fetchColumn() === 0);
} catch (Throwable $e) {
    ok('no unexpected exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach (array_map('intval', $conn->query("SELECT id FROM network_diagrams WHERE title LIKE 'ZZ-NMP%' AND parent_diagram_id IS NULL")->fetchAll(PDO::FETCH_COLUMN)) as $id) {
        try { NetworkMapperService::deleteDiagram($conn, $ctx, $id, true); } catch (Throwable $e) { /* counted below */ }
    }
    $conn->exec("DELETE a FROM network_diagram_portal_audiences a JOIN network_diagram_portal_views v ON v.id = a.view_id WHERE v.name LIKE 'ZZ-NMP%'");
    $conn->exec("DELETE FROM network_diagram_portal_views WHERE name LIKE 'ZZ-NMP%'");
    if ($relId) $conn->exec("DELETE FROM cmdb_object_relationships WHERE id = {$relId}");
    if ($objIds) {
        $in = implode(',', $objIds);
        $conn->exec("DELETE FROM cmdb_object_properties WHERE object_id IN ($in)");
        $conn->exec("DELETE FROM cmdb_objects WHERE id IN ($in)");
    }
    if ($madeTenant) $conn->exec("DELETE FROM tenants WHERE id = {$madeTenant}");
    if ($settingBefore === false) $conn->exec("DELETE FROM system_settings WHERE setting_key = 'self_service_maps'");
    else $conn->prepare("UPDATE system_settings SET setting_value = ? WHERE setting_key = 'self_service_maps'")->execute([$settingBefore]);
    $left = (int)$conn->query("SELECT (SELECT COUNT(*) FROM network_diagrams WHERE title LIKE 'ZZ-NMP%')
                                    + (SELECT COUNT(*) FROM cmdb_objects WHERE name LIKE 'ZZ-NMP%')
                                    + (SELECT COUNT(*) FROM network_diagram_portal_views WHERE name LIKE 'ZZ-NMP%')")->fetchColumn();
    echo "\nTidy: " . ($left === 0 ? 'nothing left behind' : "LEFT BEHIND: {$left} row(s)") . "\n";
}

echo "\n" . str_repeat('-', 70) . "\n  {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
