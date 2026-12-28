<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Portal map interaction and content-layer validation (discussion #503).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> php tests/network-mapper-portal-interaction.php
 *
 * Public seams: NetworkPortalService::saveView() and ::payload(). A view selects
 * one ordinary content layer; a second content layer stays hidden and the page's
 * background layer is always present. The payload must leave the selected content
 * layer interactive while keeping the background locked. Empty, unknown and
 * background-only selections are refused, and a refused update leaves the stored
 * view unchanged. Mixed keys keep only valid content layers, valid updates still
 * work, and validation follows the newest version. All fixtures are ZZ-prefixed
 * and removed in finally, including every child row.
 *
 * @wiki Network-Mapper-Portal-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/network_portal.php';

$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected) { echo "(skipped: set FREEITSM_TEST_DATABASE)\n"; exit(0); }
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: config.php does not use $expected)\n"; exit(0); }
if (!NetworkPortalService::ready($conn)) { echo "(skipped: run Database Verification first)\n"; exit(0); }
if (!NetworkMapperService::backgroundReady($conn)) { echo "(skipped: background layers are not ready)\n"; exit(0); }

$pass = 0; $fail = 0;
function nmPortalInteractionCheck(string $what, bool $condition, string $detail = ''): void
{
    global $pass, $fail;
    if ($condition) { $pass++; echo "  [PASS] $what\n"; }
    else { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? " - $detail" : '') . "\n"; }
}
function nmPortalInteractionRefusal(callable $fn): string
{
    try { $fn(); return ''; } catch (ServiceError $e) { return $e->errorCode; }
}

$token = bin2hex(random_bytes(5));
$prefix = 'ZZ-NMPI-' . $token;
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ portal interaction');
$defaultTenant = (int)getDefaultTenantId($conn);
$settingBefore = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'self_service_maps'")->fetchColumn();
$setMaps = function (string $value) use ($conn): void {
    $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('self_service_maps', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$value]);
    selfServicePortalSettings($conn, true);
};

$userId = 0; $classId = 0; $propertyId = 0; $objectId = 0; $diagramId = 0; $versionId = 0; $viewId = 0;
try {
    $conn->prepare("INSERT INTO users (email, display_name, tenant_id, is_active) VALUES (?, ?, ?, 1)")
         ->execute([strtolower($prefix) . '@example.invalid', $prefix . ' user', $defaultTenant]);
    $userId = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO cmdb_classes (class_key, name, description, display_order, is_active) VALUES (?, ?, 'ZZ disposable', 0, 1)")
         ->execute([strtolower($prefix), $prefix . ' class']);
    $classId = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO cmdb_class_properties (class_id, property_key, label, property_type, display_order) VALUES (?, 'note', 'ZZ note', 'text', 0)")
         ->execute([$classId]);
    $propertyId = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO cmdb_objects (class_id, name, tenant_id) VALUES (?, ?, ?)")
         ->execute([$classId, $prefix . ' object', $defaultTenant]);
    $objectId = (int)$conn->lastInsertId();

    $diagramId = NetworkMapperService::createDiagram($conn, $ctx, [
        'title' => $prefix . ' diagram',
        'pages' => [['page_key' => 0, 'name' => 'ZZ page', 'sort' => 0]],
        'layers' => [
            ['page_key' => 0, 'layer_key' => 1, 'name' => 'ZZ background', 'sort' => 0, 'is_background' => true],
            ['page_key' => 0, 'layer_key' => 0, 'name' => 'ZZ content', 'sort' => 1, 'locked' => true],
            ['page_key' => 0, 'layer_key' => 2, 'name' => 'ZZ hidden', 'sort' => 2],
        ],
        'nodes' => [
            ['ref' => 'shown', 'cmdb_object_id' => $objectId, 'x' => 10, 'y' => 10, 'page_key' => 0, 'layer_key' => 0],
            ['ref' => 'hidden', 'cmdb_object_id' => $objectId, 'x' => 200, 'y' => 10, 'page_key' => 0, 'layer_key' => 2],
        ],
    ]);
    $editorLock = $conn->prepare("SELECT locked FROM network_diagram_layers WHERE diagram_id = ? AND page_key = 0 AND layer_key = 0");
    $editorLock->execute([$diagramId]);
    nmPortalInteractionCheck('the content fixture really is locked in the editor', (int)$editorLock->fetchColumn() === 1);
    $setMaps('1');
    $viewId = NetworkPortalService::saveView($conn, $ctx, $diagramId, [
        'name' => $prefix . ' view', 'is_everyone' => 1, 'layers' => ['0:0'], 'hover' => ['props' => [], 'linked' => []],
    ]);
    nmPortalInteractionCheck('a valid content-layer view is accepted', $viewId > 0);

    $payload = NetworkPortalService::payload($conn, $userId, $viewId);
    $layers = [];
    foreach ($payload['layers'] as $layer) $layers[$layer['page_key'] . ':' . $layer['layer_key']] = $layer;
    nmPortalInteractionCheck('the selected content node is sent and the hidden-layer duplicate is not', count($payload['nodes']) === 1 && (int)$payload['nodes'][0]['layer_key'] === 0, json_encode($payload['nodes']));
    nmPortalInteractionCheck('the selected content layer is interactive even when locked in the editor', ($layers['0:0']['locked'] ?? null) === false, json_encode($layers['0:0'] ?? null));
    nmPortalInteractionCheck('the background layer remains locked', ($layers['0:1']['locked'] ?? null) === true && ($layers['0:1']['is_background'] ?? null) === true, json_encode($layers['0:1'] ?? null));
    nmPortalInteractionCheck('the unselected content layer is still filtered out', !isset($layers['0:2']));

    $saveWithLayers = function (array $layers, int $id = 0) use ($conn, $ctx, $diagramId, $prefix): int {
        return NetworkPortalService::saveView($conn, $ctx, $diagramId, [
            'id' => $id, 'name' => $prefix . ' view', 'is_everyone' => 1,
            'layers' => $layers, 'hover' => ['props' => [], 'linked' => []],
        ]);
    };
    nmPortalInteractionCheck('an empty layer selection is refused', nmPortalInteractionRefusal(fn() => $saveWithLayers([])) === 'missing_field');
    nmPortalInteractionCheck('an unknown layer selection is refused', nmPortalInteractionRefusal(fn() => $saveWithLayers(['0:999'])) === 'missing_field');
    nmPortalInteractionCheck('a background-only selection is refused', nmPortalInteractionRefusal(fn() => $saveWithLayers(['0:1'])) === 'missing_field');
    nmPortalInteractionCheck('an update to empty layers is refused', nmPortalInteractionRefusal(fn() => $saveWithLayers([], $viewId)) === 'missing_field');
    $stored = $conn->prepare("SELECT layers FROM network_diagram_portal_views WHERE id = ?");
    $stored->execute([$viewId]);
    nmPortalInteractionCheck('a refused update leaves the valid stored layers unchanged', json_decode((string)$stored->fetchColumn(), true) === ['0:0']);

    $updatedId = $saveWithLayers(['0:0', '0:999', '0:1'], $viewId);
    $stored->execute([$viewId]);
    nmPortalInteractionCheck('a valid update still succeeds', $updatedId === $viewId);
    nmPortalInteractionCheck('mixed valid, unknown and background keys store only the valid content key', json_decode((string)$stored->fetchColumn(), true) === ['0:0']);

    // The view belongs to the map's first version, but validation must use its newest leaf.
    $versionId = NetworkMapperService::createVersion($conn, $ctx, $diagramId, ['version_label' => 'v2', 'title' => $prefix . ' diagram v2']);
    $conn->prepare("INSERT INTO network_diagram_layers (diagram_id, page_key, layer_key, name, sort, visible, locked, is_background)
                    VALUES (?, 0, 3, 'ZZ newest content', 3, 1, 0, 0)")->execute([$versionId]);
    $latestId = $saveWithLayers(['0:3'], $viewId);
    $stored->execute([$viewId]);
    nmPortalInteractionCheck('a layer found only on the newest version is accepted through the original map id', $latestId === $viewId);
    nmPortalInteractionCheck('the newest-version layer choice is stored', json_decode((string)$stored->fetchColumn(), true) === ['0:3']);
} catch (Throwable $e) {
    nmPortalInteractionCheck('no unexpected exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $diagramIds = array_values(array_filter([$versionId, $diagramId]));
    $childTables = ['network_diagram_connectors', 'network_diagram_nodes', 'network_diagram_shapes', 'network_diagram_layers', 'network_diagram_pages', 'network_diagram_articles'];
    if ($diagramId) NetworkPortalService::forgetMaps($conn, [$diagramId]);
    foreach ($diagramIds as $id) {
        foreach ($childTables as $table) $conn->prepare("DELETE FROM $table WHERE diagram_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM network_diagrams WHERE id = ?")->execute([$id]);
    }
    if ($objectId) $conn->prepare("DELETE FROM cmdb_object_properties WHERE object_id = ?")->execute([$objectId]);
    if ($objectId) $conn->prepare("DELETE FROM cmdb_objects WHERE id = ?")->execute([$objectId]);
    if ($propertyId) $conn->prepare("DELETE FROM cmdb_class_properties WHERE id = ?")->execute([$propertyId]);
    if ($classId) $conn->prepare("DELETE FROM cmdb_classes WHERE id = ?")->execute([$classId]);
    if ($userId) $conn->prepare("DELETE FROM users WHERE id = ?")->execute([$userId]);
    if ($settingBefore === false) $conn->exec("DELETE FROM system_settings WHERE setting_key = 'self_service_maps'");
    else $conn->prepare("UPDATE system_settings SET setting_value = ? WHERE setting_key = 'self_service_maps'")->execute([$settingBefore]);
    selfServicePortalSettings($conn, true);

    $childLeft = 0;
    foreach ($diagramIds as $id) foreach ($childTables as $table) {
        $st = $conn->prepare("SELECT COUNT(*) FROM $table WHERE diagram_id = ?");
        $st->execute([$id]);
        $childLeft += (int)$st->fetchColumn();
    }
    $left = (int)$conn->query("SELECT (SELECT COUNT(*) FROM network_diagrams WHERE title LIKE '$prefix%')
        + (SELECT COUNT(*) FROM network_diagram_portal_views WHERE name LIKE '$prefix%')
        + (SELECT COUNT(*) FROM cmdb_objects WHERE name LIKE '$prefix%')
        + (SELECT COUNT(*) FROM cmdb_classes WHERE name LIKE '$prefix%')
        + (SELECT COUNT(*) FROM users WHERE email LIKE '" . strtolower($prefix) . "%')")->fetchColumn() + $childLeft;
    echo "  Tidy: " . ($left === 0 ? 'nothing left behind' : "LEFT BEHIND: $left row(s)") . "\n";
    nmPortalInteractionCheck('all ZZ fixtures removed', $left === 0, (string)$left);
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
