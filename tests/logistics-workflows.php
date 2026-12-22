<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Logistics in Workflows (#554): the shipment.* triggers fire after each change with the shipment
 * in the payload; the named moves fire only when the MEANING changes (Dispatched -> In transit ->
 * Out for delivery fires "dispatched" once); set_shipment_state moves a shipment under the
 * module's rules and fails, saying why, when they refuse.
 *
 * TRAP: the workflow engine writes through its OWN connection, so this test cannot use a
 * transaction - everything is a ZZ row, deleted in `finally`, and the test checks none is left.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> php tests/logistics-workflows.php
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/logistics.php';

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $expected !== $conn->query('SELECT DATABASE()')->fetchColumn()) {
    echo "SKIPPED: set FREEITSM_TEST_DATABASE to the throwaway database config.php uses.\n";
    exit(0);
}
if (!LogisticsService::ready($conn)) { echo "SKIPPED: run Database Verification first.\n"; exit(0); }

$pass = 0; $fail = 0;
function ok(string $what, bool $good, string $detail = ''): void {
    global $pass, $fail;
    if ($good) { $pass++; echo "  PASS  $what\n"; }
    else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "\n        $detail" : '') . "\n"; }
}

$tag = 'ZZLW' . bin2hex(random_bytes(2));
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$state = fn(string $meaning, int $nth = 0) => (int)$conn->query("SELECT id FROM logistics_states WHERE meaning = " . $conn->quote($meaning)
    . " AND is_active = 1 ORDER BY display_order LIMIT 1 OFFSET $nth")->fetchColumn();
$made = ['workflows' => [], 'shipments' => []];

try {
    // One recording workflow per trigger: it only writes a log line, so its runs are the record.
    $wf = [];
    foreach (['created', 'state_changed', 'dispatched', 'delivered', 'received', 'exception', 'closed'] as $ev) {
        $conn->prepare("INSERT INTO workflows (name, trigger_event, conditions, actions, is_active) VALUES (?, ?, ?, ?, 1)")->execute([
            "$tag $ev", "shipment.$ev", json_encode([['field' => 'shipment.title', 'op' => 'contains', 'value' => $tag]]),
            json_encode([['type' => 'log_message', 'args' => ['message' => "$tag {{shipment.reference}} {{shipment.state}}"]]]),
        ]);
        $made['workflows'][] = $wf[$ev] = (int)$conn->lastInsertId();
    }
    $runs = function (string $ev) use ($conn, $wf): array {
        // Only runs whose conditions matched: a run that did not match is still logged, as 'skipped'.
        return $conn->query("SELECT trigger_payload FROM workflow_executions WHERE workflow_id = " . (int)$wf[$ev] . " AND status <> 'skipped' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    };

    echo "Triggers\n";
    $id = LogisticsService::saveShipment($conn, $ctx, ['direction' => 'out', 'to_type' => 'address', 'to_address' => 'ZZ Somewhere', 'title' => "$tag one"]);
    $made['shipments'][] = $id;
    $first = json_decode((string)($runs('created')[0] ?? ''), true);
    ok('shipment.created fires once, with the shipment in the payload', count($runs('created')) === 1 && ($first['shipment']['reference'] ?? '') === LogisticsService::reference($id), json_encode($first));
    ok('...and its company, for company-scoped workflows', array_key_exists('tenant_id', (array)$first));
    $t1 = $state('in_transit', 0); $t2 = $state('in_transit', 1);
    LogisticsService::setState($conn, $ctx, $id, $t1);
    if ($t2) LogisticsService::setState($conn, $ctx, $id, $t2);
    ok('dispatched fires once across two states that both mean In transit', count($runs('dispatched')) === 1, (string)count($runs('dispatched')));
    ok('state_changed fires for every move', count($runs('state_changed')) === ($t2 ? 2 : 1));
    $sc = $runs('state_changed');
    $last = json_decode((string)end($sc), true);
    ok('...saying what it was before', ($last['old_meaning'] ?? '') === 'in_transit' || !$t2, json_encode($last['old_state'] ?? null));
    LogisticsService::setState($conn, $ctx, $id, $state('delivered'));
    ok('delivered fires', count($runs('delivered')) === 1);
    LogisticsService::setState($conn, $ctx, $id, $state('exception'));
    ok('exception fires', count($runs('exception')) === 1);

    echo "The action\n";
    // A workflow that closes a shipment once it is received.
    $conn->prepare("INSERT INTO workflows (name, trigger_event, conditions, actions, is_active) VALUES (?, 'shipment.received', ?, ?, 1)")->execute([
        "$tag close", json_encode([['field' => 'shipment.title', 'op' => 'contains', 'value' => $tag]]),
        json_encode([['type' => 'set_shipment_state', 'args' => ['shipment_id' => '{{shipment.id}}', 'state_id' => (string)$state('closed')]]]),
    ]);
    $made['workflows'][] = $closer = (int)$conn->lastInsertId();
    $two = LogisticsService::saveShipment($conn, $ctx, ['direction' => 'out', 'to_type' => 'address', 'to_address' => 'ZZ Elsewhere', 'title' => "$tag two"]);
    $made['shipments'][] = $two;
    LogisticsService::setState($conn, $ctx, $two, $state('in_transit'));
    LogisticsService::setState($conn, $ctx, $two, $state('received'));
    $now = LogisticsService::getShipment($conn, $ctx, $two);
    ok('set_shipment_state: a workflow closes the shipment once it is received', $now['meaning'] === 'closed', $now['state_name']);
    ok('...which fired shipment.closed in turn', count(array_filter($runs('closed'), fn($p) => (json_decode($p, true)['shipment']['id'] ?? 0) === $two)) === 1);
    // The module's rules hold: a draft cannot be closed.
    $conn->prepare("INSERT INTO workflows (name, trigger_event, conditions, actions, is_active) VALUES (?, 'shipment.created', ?, ?, 1)")->execute([
        "$tag refused", json_encode([['field' => 'shipment.title', 'op' => 'equals', 'value' => "$tag three"]]),
        json_encode([['type' => 'set_shipment_state', 'args' => ['shipment_id' => '{{shipment.id}}', 'state_id' => (string)$state('closed')]]]),
    ]);
    $made['workflows'][] = $refuser = (int)$conn->lastInsertId();
    $three = LogisticsService::saveShipment($conn, $ctx, ['direction' => 'out', 'to_type' => 'address', 'to_address' => 'ZZ Nowhere', 'title' => "$tag three"]);
    $made['shipments'][] = $three;
    ok('...but the module\'s rules hold: a draft is not closed', LogisticsService::getShipment($conn, $ctx, $three)['meaning'] === 'draft');
    $log = (string)$conn->query("SELECT step_log FROM workflow_executions WHERE workflow_id = $refuser ORDER BY id DESC LIMIT 1")->fetchColumn();
    ok('...and the step fails saying why', stripos($log, 'delivered or received') !== false, substr($log, 0, 300));
} catch (Throwable $e) {
    ok('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($made['workflows']) {
        $in = implode(',', array_map('intval', $made['workflows']));
        $conn->exec("DELETE FROM workflow_executions WHERE workflow_id IN ($in)");
        $conn->exec("DELETE FROM workflows WHERE id IN ($in)");
    }
    if ($made['shipments']) {
        $in = implode(',', array_map('intval', $made['shipments']));
        $conn->exec("DELETE FROM logistics_audit WHERE shipment_id IN ($in)");
        $conn->exec("DELETE FROM logistics_shipments WHERE id IN ($in)");
    }
    $conn->exec("DELETE FROM notifications WHERE entity_type = 'shipment' AND entity_id IN (" . ($made['shipments'] ? implode(',', array_map('intval', $made['shipments'])) : '0') . ")");
    $left = (int)$conn->query("SELECT COUNT(*) FROM workflows WHERE name LIKE '$tag%'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM logistics_shipments WHERE title LIKE '$tag%'")->fetchColumn();
    ok('cleaned up - nothing left', $left === 0, "$left left");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
