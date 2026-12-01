<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Network Mapper - a background picture per page (discussion #434), the server side.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<that install> \
 *   FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/network-mapper-background.php
 *
 * network_diagram_layers.is_background through NetworkMapperService: saved, at most one per page
 * (the first wins), always saved LOCKED even when sent unlocked (the editor unlocks it only while
 * Adjust background is open), left as an ordinary layer when not sent, copied by createVersion,
 * read back by the editor's get_diagram.php (over HTTP) and by the REST API's layer list.
 * The browser side (dialog, PDF page, shrinking, Adjust bar, corners keeping proportions) was
 * checked in Chrome when it was built; see the wiki page.
 * Everything made is a ZZ diagram, deleted in finally.
 *
 * @wiki Network-Mapper-Background-Design
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/service_context.php';
require_once __DIR__ . '/../includes/services/network_mapper.php';

$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected) { echo "(skipped: set FREEITSM_TEST_DATABASE)\n"; exit(0); }
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: config.php does not use $expected)\n"; exit(0); }
if (!NetworkMapperService::backgroundReady($conn)) { echo "(skipped: run Database Verification first)\n"; exit(0); }

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  [PASS] $what\n"; }
    else     { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? " - $detail" : '') . "\n"; }
}

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$made = [];
$files = [];
$q = function (string $sql) use ($conn) { return $conn->query($sql)->fetchAll(PDO::FETCH_ASSOC); };

echo "\nNetwork Mapper background (discussion #434)\n" . str_repeat('=', 70) . "\n";
try {
    $d = NetworkMapperService::createDiagram($conn, $ctx, ['title' => 'ZZ background ' . bin2hex(random_bytes(3))]);
    $made[] = $d;
    $in = [
        'nodes' => [], 'connectors' => [],
        'shapes' => [['shape_type' => 'icon', 'x' => 0, 'y' => 0, 'w' => 800, 'h' => 500, 'page_key' => 0, 'layer_key' => 5, 'z' => -1]],
        'pages' => [['page_key' => 0, 'name' => 'Floor 2', 'sort' => 0], ['page_key' => 1, 'name' => 'Floor 3', 'sort' => 1]],
        'layers' => [
            ['page_key' => 0, 'layer_key' => 5, 'name' => 'Background', 'sort' => 0, 'locked' => false, 'is_background' => true],
            ['page_key' => 0, 'layer_key' => 0, 'name' => 'Layer 1', 'sort' => 1],
            ['page_key' => 0, 'layer_key' => 6, 'name' => 'Second background - only the first counts', 'sort' => 2, 'is_background' => true],
            ['page_key' => 1, 'layer_key' => 0, 'name' => 'Layer 1', 'sort' => 0],
        ],
    ];
    NetworkMapperService::saveDiagram($conn, $ctx, $d, $in);
    $bg = $q("SELECT page_key, layer_key, locked FROM network_diagram_layers WHERE diagram_id = $d AND is_background = 1");
    check('the background layer is saved', count($bg) === 1 && (int)$bg[0]['layer_key'] === 5, json_encode($bg));
    check('...locked, although it was sent unlocked', (int)($bg[0]['locked'] ?? 0) === 1);
    check('a second background on the same page stays an ordinary layer',
        (int)$q("SELECT is_background FROM network_diagram_layers WHERE diagram_id = $d AND layer_key = 6")[0]['is_background'] === 0);
    check('a page without one has none', count($q("SELECT id FROM network_diagram_layers WHERE diagram_id = $d AND page_key = 1 AND is_background = 1")) === 0);
    check('an ordinary layer is not locked by it (positive control)',
        (int)$q("SELECT locked FROM network_diagram_layers WHERE diagram_id = $d AND page_key = 0 AND layer_key = 0")[0]['locked'] === 0);

    // A save that leaves is_background out (an older editor, a hand-written API call) makes none.
    $in2 = $in;
    foreach ($in2['layers'] as &$l) unset($l['is_background']);
    unset($l);
    $d2 = NetworkMapperService::createDiagram($conn, $ctx, ['title' => 'ZZ background b ' . bin2hex(random_bytes(3))]);
    $made[] = $d2;
    NetworkMapperService::saveDiagram($conn, $ctx, $d2, $in2);
    check('a save without is_background makes no background', count($q("SELECT id FROM network_diagram_layers WHERE diagram_id = $d2 AND is_background = 1")) === 0);

    $v2 = NetworkMapperService::createVersion($conn, $ctx, $d, ['version_label' => 'v2']);
    $made[] = $v2;
    $bgv = $q("SELECT layer_key, locked FROM network_diagram_layers WHERE diagram_id = $v2 AND is_background = 1");
    check('a new version keeps the background layer, locked', count($bgv) === 1 && (int)$bgv[0]['layer_key'] === 5 && (int)$bgv[0]['locked'] === 1, json_encode($bgv));
    check('...and the picture on it', count($q("SELECT id FROM network_diagram_shapes WHERE diagram_id = $v2 AND layer_key = 5 AND shape_type = 'icon'")) === 1);

    // The REST API's layer list.
    require_once __DIR__ . '/../api/v1/resources/network_mapper.php';
    $extras = apiNmExtrasForDiagram($conn, $d);
    $rest = array_values(array_filter($extras['layers'], fn($l) => $l['layer_key'] === 5));
    check('REST API: the layer says is_background', ($rest[0]['is_background'] ?? null) === true, json_encode($rest));
    $restOther = array_values(array_filter($extras['layers'], fn($l) => $l['page_key'] === 0 && $l['layer_key'] === 0));
    check('REST API: an ordinary layer says false', ($restOther[0]['is_background'] ?? null) === false);

    // The editor's loader, over HTTP.
    $base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
    $sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: ''), '/');
    if ($base === '' || $sessDir === '' || !in_array(parse_url($base, PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) {
        echo "  (HTTP check skipped: set FREEITSM_TEST_URL and FREEITSM_SESS_DIR)\n";
    } else {
        $sid = 'zznmbg' . bin2hex(random_bytes(8));
        file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:4:"zzbg";is_admin|i:1;');
        $files[] = "$sessDir/sess_$sid";
        $ch = curl_init("$base/api/network-mapper/get_diagram.php?id=$d");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => ['Cookie: PHPSESSID=' . $sid]]);
        $j = json_decode((string)curl_exec($ch), true);
        $layers = $j['layers'] ?? ($j['diagram']['layers'] ?? []);
        $hit = array_values(array_filter((array)$layers, fn($l) => (int)$l['layer_key'] === 5 && (int)$l['page_key'] === 0));
        check('get_diagram.php: the editor is told which layer is the background', ($hit[0]['is_background'] ?? null) === true, substr(json_encode($layers), 0, 300));
    }
} catch (Throwable $e) {
    check('no unexpected error', false, $e->getMessage() . ' @' . $e->getLine());
} finally {
    foreach (array_reverse($made) as $id) {
        foreach (['network_diagram_connectors', 'network_diagram_shapes', 'network_diagram_nodes', 'network_diagram_layers', 'network_diagram_pages'] as $tbl) {
            $conn->prepare("DELETE FROM $tbl WHERE diagram_id = ?")->execute([$id]);
        }
        $conn->prepare("DELETE FROM network_diagrams WHERE id = ?")->execute([$id]);
    }
    foreach ($files as $f) @unlink($f);
    $left = $made ? (int)$conn->query("SELECT COUNT(*) FROM network_diagrams WHERE id IN (" . implode(',', $made) . ")")->fetchColumn() : 0;
    check('cleaned up', $left === 0);
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
