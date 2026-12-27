<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Network Mapper - the Marker icon size and a node's name moved away from it (discussion #503).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<that install> php tests/network-mapper-labels.php
 *
 * size 'marker' (a coloured dot in place of the icon) and the style keys label / labelDx / labelDy
 * (where the name goes) saved through NetworkMapperService::saveDiagram, kept by sanitiseStyle,
 * bad values dropped (each with a positive control), and carried into a new version. Everything
 * made is a ZZ diagram, deleted (with its nodes) in finally. Needs two CMDB objects on the install.
 *
 * @wiki Network-Mapper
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

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  [PASS] $what\n"; }
    else     { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? " - $detail" : '') . "\n"; }
}
/** Runs $fn and returns the ServiceError message, or '' when it did not throw. */
function refused(callable $fn): string
{
    try { $fn(); return ''; } catch (ServiceError $e) { return $e->getMessage() ?: 'refused'; }
}

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$objs = array_map('intval', $conn->query("SELECT id FROM cmdb_objects ORDER BY id LIMIT 2")->fetchAll(PDO::FETCH_COLUMN));
if (count($objs) < 2) { echo "(skipped: needs two CMDB objects)\n"; exit(0); }
$made = [];

$nodesOf = function (int $id) use ($conn): array {
    $st = $conn->prepare("SELECT cmdb_object_id, size, style FROM network_diagram_nodes WHERE diagram_id = ? ORDER BY cmdb_object_id");
    $st->execute([$id]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
};
$styleOf = fn(array $row) => $row['style'] === null ? null : json_decode($row['style'], true);

try {
    $d = NetworkMapperService::createDiagram($conn, $ctx, ['title' => 'ZZ node labels ' . bin2hex(random_bytes(3))]);
    $made[] = $d;
    $save = fn(array $first) => NetworkMapperService::saveDiagram($conn, $ctx, $d, ['nodes' => [
        $first + ['cmdb_object_id' => $objs[0], 'x' => 100, 'y' => 100, 'ref' => 'a'],
        ['cmdb_object_id' => $objs[1], 'x' => 400, 'y' => 100, 'ref' => 'b'],
    ], 'connectors' => []]);

    echo "Marker size\n";
    check('size marker is accepted', refused(fn() => $save(['size' => 'marker'])) === '');
    check('...and saved as marker', $nodesOf($d)[0]['size'] === 'marker', json_encode($nodesOf($d)[0]));
    check('an unknown size is still refused (positive control: marker was not let through by accident)', refused(fn() => $save(['size' => 'tiny'])) !== '');
    check('NODE_SIZES gives the marker 16 px', (NetworkMapperService::NODE_SIZES['marker'] ?? null) === 16);

    echo "Where the name goes\n";
    $save(['size' => 'marker', 'style' => ['label' => 'moved', 'labelDx' => -171, 'labelDy' => 22]]);
    $st = $styleOf($nodesOf($d)[0]);
    check('label moved with its offset is kept', $st === ['label' => 'moved', 'labelDx' => -171, 'labelDy' => 22], json_encode($st));
    check('...and a node without a style stays NULL', $nodesOf($d)[1]['style'] === null);
    $save(['style' => ['label' => 'hidden']]);
    check('label hidden is kept', ($styleOf($nodesOf($d)[0])['label'] ?? null) === 'hidden');
    $save(['style' => ['label' => 'beside', 'labelDx' => 9000, 'labelDy' => 'x']]);
    check('an unknown label value and out-of-range offsets are dropped', $nodesOf($d)[0]['style'] === null, (string)$nodesOf($d)[0]['style']);
    $save(['style' => ['label' => 'moved', 'labelDx' => 5000, 'labelDy' => -5000]]);
    $st = $styleOf($nodesOf($d)[0]);
    check('...while the edges of the range (5000 / -5000) are fine', ($st['labelDx'] ?? null) === 5000 && ($st['labelDy'] ?? null) === -5000, json_encode($st));
    $save(['size' => 'marker', 'style' => ['label' => 'moved', 'labelDx' => 40, 'labelDy' => 0, 'bold' => true, 'fontColour' => '#DC2626']]);
    $st = $styleOf($nodesOf($d)[0]);
    check('the name keys sit beside the existing text style keys', $st === ['label' => 'moved', 'fontColour' => '#dc2626', 'labelDx' => 40, 'labelDy' => 0, 'bold' => true], json_encode($st));

    echo "Opens another map\n";
    $save(['style' => ['mapLink' => $d, 'label' => 'moved', 'labelDx' => 40, 'labelDy' => 0]]);
    check('a map link is kept', ($styleOf($nodesOf($d)[0])['mapLink'] ?? null) === $d, (string)$nodesOf($d)[0]['style']);
    $save(['style' => ['mapLink' => 0]]);
    check('a map link of 0 is dropped', $nodesOf($d)[0]['style'] === null);
    $save(['style' => ['mapLink' => 'abc']]);
    check('...and one that is not a number', $nodesOf($d)[0]['style'] === null);
    $saved = NetworkMapperService::saveDiagram($conn, $ctx, $d, ['nodes' => [['cmdb_object_id' => $objs[0], 'x' => 1, 'y' => 1, 'ref' => 'a']], 'connectors' => [],
        'shapes' => [['shape_type' => 'rect', 'x' => 10, 'y' => 10, 'w' => 80, 'h' => 60, 'style' => ['mapLink' => $d], 'uid' => 'zz503a']]]);
    $sh = $conn->prepare("SELECT style FROM network_diagram_shapes WHERE diagram_id = ?");
    $sh->execute([$d]);
    check('a shape keeps its map link too', (json_decode((string)$sh->fetchColumn(), true)['mapLink'] ?? null) === $d);

    echo "New version\n";
    $save(['size' => 'marker', 'style' => ['label' => 'moved', 'labelDx' => 40, 'labelDy' => 0, 'mapLink' => $d]]);
    $v2 = NetworkMapperService::createVersion($conn, $ctx, $d, ['version_label' => 'v2']);
    $made[] = $v2;
    $row = $nodesOf($v2)[0];
    check('a new version carries the marker and the moved name across', $row['size'] === 'marker' && ($styleOf($row)['labelDx'] ?? null) === 40, json_encode($row));
} catch (Throwable $e) {
    check('no unexpected error', false, $e->getMessage());
} finally {
    foreach (array_reverse($made) as $id) {
        $conn->prepare("DELETE FROM network_diagram_connectors WHERE diagram_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM network_diagram_nodes WHERE diagram_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM network_diagram_shapes WHERE diagram_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM network_diagrams WHERE id = ?")->execute([$id]);
    }
    $left = $made ? (int)$conn->query("SELECT COUNT(*) FROM network_diagrams WHERE id IN (" . implode(',', $made) . ")")->fetchColumn() : 0;
    check('cleaned up', $left === 0);
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
