<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Consumables: a store per office (#594).
 * Pins the agreed design (wiki Consumable-Stores-Per-Office-Design): a store is at a
 * System -> Locations location and a location has one store; one store = nothing changes;
 * every action names its store (none = the first); the list adds stores up, or shows one;
 * levels and "low" are per store and the alert names the store; a transfer is two linked
 * movements that leave the total alone, refused beyond what the store holds, and undoing
 * either half undoes both; a store holding stock cannot be switched off; a ticket's store is
 * the one at its location or the nearest above it, or the first (a setting); stock takes are
 * per store, one open at a time each; a delivery arrives at a store; the ledger still adds up.
 * Everything runs inside a transaction that is ALWAYS rolled back.
 * Run:  FREEITSM_TEST_DATABASE=<throwaway db> php tests/consumable-stores.php
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/consumables.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}
/** The ServiceError code a call throws, or '' when it does not throw. */
function refused(callable $fn): string {
    try { $fn(); return ''; } catch (ServiceError $e) { return $e->errorCode; }
}

echo "\nConsumables: a store per office (#594)\n" . str_repeat('=', 70) . "\n";

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes stock.\n");
}
if (!ConsumablesService::ready($conn) || !ConsumablesService::storesReady($conn)) { echo "  SKIP  run Database Verification first\n"; exit(0); }

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ticket = (int)$conn->query("SELECT id FROM tickets WHERE deleted_datetime IS NULL ORDER BY id DESC LIMIT 1")->fetchColumn();
// The low-stock alert goes to someone else: nobody is told about their own change (NotificationsService).
$other = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND id <> $admin ORDER BY id LIMIT 1")->fetchColumn();
if (!$admin || !$ticket) { echo "  SKIP  needs an administrator and a ticket\n"; exit(0); }
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$tag = 'ZZST' . bin2hex(random_bytes(2));

$conn->beginTransaction();
try {
    $tenant = ConsumablesService::tenantFor($conn, $ctx);
    $first = ConsumablesService::storeFor($conn, $tenant);
    // If this install already has more than one store, the "one store" checks cannot be made.
    $wasMulti = ConsumablesService::multiStore($conn, $tenant);

    $loc = $conn->prepare("INSERT INTO asset_locations (name, parent_id, tenant_id) VALUES (?, ?, ?)");
    $loc->execute(["$tag Berlin", null, $tenant]);   $berlinLoc = (int)$conn->lastInsertId();
    $loc->execute(["$tag Cottbus", null, $tenant]);  $cottbusLoc = (int)$conn->lastInsertId();
    $loc->execute(["$tag Floor 2", $cottbusLoc, $tenant]); $floorLoc = (int)$conn->lastInsertId();

    $item = ConsumablesService::saveItem($conn, $ctx, ['name' => "$tag Toner", 'unit_cost' => '10.00']);

    echo "One store: nothing changes\n";
    if (!$wasMulti) {
        ok('one store is not "several"', !ConsumablesService::multiStore($conn, $tenant));
        $r = ConsumablesService::move($conn, $ctx, 'receive', $item, ['quantity' => 10]);
        $row = array_values(array_filter(ConsumablesService::listItems($conn, $ctx, ['q' => $tag]), fn($i) => $i['id'] === $item))[0] ?? [];
        ok('a receipt with no store goes to the first store, and the list shows it', ($row['on_hand'] ?? null) === 10, json_encode($row));
    } else {
        echo "  (skipped: this install already has several stores)\n";
        ConsumablesService::move($conn, $ctx, 'receive', $item, ['quantity' => 10, 'store_id' => $first]);
    }

    echo "Stores\n";
    ok('a store needs a location', refused(fn() => ConsumablesService::saveStore($conn, $ctx, ['name' => "$tag Nowhere"])) === 'missing_field');
    ok('a store needs a name', refused(fn() => ConsumablesService::saveStore($conn, $ctx, ['location_id' => $berlinLoc])) === 'missing_field');
    $berlin = ConsumablesService::saveStore($conn, $ctx, ['name' => "$tag Berlin store", 'location_id' => $berlinLoc]);
    ok('a location has one store', refused(fn() => ConsumablesService::saveStore($conn, $ctx, ['name' => "$tag Second", 'location_id' => $berlinLoc])) === 'duplicate');
    $cottbus = ConsumablesService::saveStore($conn, $ctx, ['name' => "$tag Cottbus store", 'location_id' => $cottbusLoc]);
    ok('two stores is "several"', ConsumablesService::multiStore($conn, $tenant));
    ok('the first store stays first', (array_values(array_filter(ConsumablesService::stores($conn, $tenant), fn($s) => $s['first']))[0]['id'] ?? 0) === $first);
    ok('an unknown store is refused', refused(fn() => ConsumablesService::move($conn, $ctx, 'receive', $item, ['quantity' => 1, 'store_id' => 99999999])) === 'invalid_field');

    echo "Every action names its store\n";
    ConsumablesService::move($conn, $ctx, 'receive', $item, ['quantity' => 5, 'store_id' => $cottbus]);
    $on = function (int $store) use ($conn, $item) { $s = $conn->prepare("SELECT on_hand FROM consumable_stock WHERE item_id = ? AND store_id = ?"); $s->execute([$item, $store]); return (int)$s->fetchColumn(); };
    ok('a receipt at Cottbus is in Cottbus', $on($cottbus) === 5 && $on($first) === 10, $on($cottbus) . '/' . $on($first));
    $all = array_values(array_filter(ConsumablesService::listItems($conn, $ctx, ['q' => $tag]), fn($i) => $i['id'] === $item))[0] ?? [];
    ok('"All stores" adds them up', ($all['on_hand'] ?? null) === 15, json_encode($all));
    $one = array_values(array_filter(ConsumablesService::listItems($conn, $ctx, ['q' => $tag, 'store' => $cottbus]), fn($i) => $i['id'] === $item))[0] ?? [];
    ok('one store shows its own', ($one['on_hand'] ?? null) === 5);
    ok('an issue beyond what that store holds is refused, though the company has more', refused(fn() => ConsumablesService::move($conn, $ctx, 'issue', $item, ['quantity' => 6, 'store_id' => $cottbus])) === 'not_enough');

    echo "Levels per store, and low stock names the store\n";
    $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('consumables_low_notify', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([(string)($other ?: $admin)]);
    ConsumablesService::saveItem($conn, $ctx, ['id' => $item, 'name' => "$tag Toner", 'unit_cost' => '10.00',
        'levels' => [['store_id' => $cottbus, 'reorder_point' => 6, 'min_level' => 2], ['store_id' => $first, 'reorder_point' => 3]]]);
    $g = ConsumablesService::getItem($conn, $ctx, $item);
    $byStore = []; foreach ($g['stores'] as $s) $byStore[$s['store_id']] = $s;
    ok('the item shows each store, with its own levels', ($byStore[$cottbus]['reorder_point'] ?? null) === 6 && ($byStore[$first]['reorder_point'] ?? null) === 3, json_encode($g['stores']));
    ok('Cottbus is low while the first store is not', ($byStore[$cottbus]['status'] ?? '') === 'low' && ($byStore[$first]['status'] ?? '') === 'ok');
    ok('the item as a whole is low when any store is', $g['status'] === 'low' && $g['on_hand'] === 15);
    $n = $conn->prepare("SELECT body FROM notifications WHERE analyst_id = ? AND event_type = 'consumable.low_stock' AND entity_id = ? ORDER BY id DESC LIMIT 1");
    $n->execute([$other ?: $admin, $item]);
    if ($other) ok('the low-stock alert says which store', str_contains((string)$n->fetchColumn(), "in $tag Cottbus store"));
    $hist = $conn->prepare("SELECT field_name FROM consumable_audit WHERE item_id = ? AND field_name LIKE 'reorder_point (%'");
    $hist->execute([$item]);
    ok('the history names the store a level belongs to', in_array("reorder_point ($tag Cottbus store)", $hist->fetchAll(PDO::FETCH_COLUMN), true));

    echo "Transfers\n";
    ok('two different stores are needed', refused(fn() => ConsumablesService::transfer($conn, $ctx, $item, ['from_store_id' => $cottbus, 'to_store_id' => $cottbus, 'quantity' => 1])) === 'invalid_field');
    ok('no more than the store holds', refused(fn() => ConsumablesService::transfer($conn, $ctx, $item, ['from_store_id' => $first, 'to_store_id' => $cottbus, 'quantity' => 11])) === 'not_enough');
    $t = ConsumablesService::transfer($conn, $ctx, $item, ['from_store_id' => $first, 'to_store_id' => $cottbus, 'quantity' => 4, 'reason' => 'ZZ top-up']);
    ok('4 leave the first store and arrive in Cottbus', $on($first) === 6 && $on($cottbus) === 9, $on($first) . '/' . $on($cottbus));
    $m = $conn->prepare("SELECT id, kind, quantity, transfer_id, store_id FROM consumable_movements WHERE id IN (?, ?) ORDER BY id");
    $m->execute([$t['out_id'], $t['in_id']]);
    $pair = $m->fetchAll(PDO::FETCH_ASSOC);
    ok('two Transfer movements, -4 and +4, each pointing at the other',
        count($pair) === 2 && $pair[0]['kind'] === 'transfer' && (int)$pair[0]['quantity'] === -4 && (int)$pair[1]['quantity'] === 4
        && (int)$pair[0]['transfer_id'] === (int)$pair[1]['id'] && (int)$pair[1]['transfer_id'] === (int)$pair[0]['id'], json_encode($pair));
    $all = array_values(array_filter(ConsumablesService::listItems($conn, $ctx, ['q' => $tag]), fn($i) => $i['id'] === $item))[0] ?? [];
    ok('the company total does not change', ($all['on_hand'] ?? null) === 15);
    ConsumablesService::reverse($conn, $ctx, (int)$t['in_id'], 'ZZ wrong store');
    ok('undoing either half undoes both', $on($first) === 10 && $on($cottbus) === 5, $on($first) . '/' . $on($cottbus));
    ok('...and only once', refused(fn() => ConsumablesService::reverse($conn, $ctx, (int)$t['out_id'], 'again')) === 'already_reversed');
    $bad = array_values(array_filter(ConsumablesService::verify($conn), fn($r) => (int)$r['item_id'] === $item));
    ok('every store\'s stock still equals its ledger', !$bad, json_encode($bad));

    echo "Switching a store off\n";
    ok('not while it holds stock', refused(fn() => ConsumablesService::saveStore($conn, $ctx, ['id' => $cottbus, 'name' => "$tag Cottbus store", 'location_id' => $cottbusLoc, 'is_active' => 0])) === 'has_stock');
    ConsumablesService::saveStore($conn, $ctx, ['id' => $berlin, 'name' => "$tag Berlin store", 'location_id' => $berlinLoc, 'is_active' => 0]);
    ok('an empty store can be', !in_array($berlin, array_column(ConsumablesService::stores($conn, $tenant), 'id'), true));
    ok('...and then takes nothing in', refused(fn() => ConsumablesService::move($conn, $ctx, 'receive', $item, ['quantity' => 1, 'store_id' => $berlin])) === 'invalid_field');

    echo "A ticket's store\n";
    $conn->prepare("UPDATE tickets SET tenant_id = ?, location_id = ? WHERE id = ?")->execute([$tenant, $floorLoc, $ticket]);
    $conn->prepare("DELETE FROM system_settings WHERE setting_key = 'consumables_ticket_store'")->execute();
    ok('the store at the ticket\'s location, or the nearest above it (Floor 2 -> Cottbus)', ConsumablesService::ticketStore($conn, $ticket) === $cottbus);
    $conn->prepare("UPDATE tickets SET location_id = NULL WHERE id = ?")->execute([$ticket]);
    ok('no location: the first store', ConsumablesService::ticketStore($conn, $ticket) === $first);
    $conn->prepare("UPDATE tickets SET location_id = ? WHERE id = ?")->execute([$cottbusLoc, $ticket]);
    $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('consumables_ticket_store', 'first')")->execute();
    ok('"Always the first store" ignores the location', ConsumablesService::ticketStore($conn, $ticket) === $first);
    $conn->prepare("DELETE FROM system_settings WHERE setting_key = 'consumables_ticket_store'")->execute();
    ConsumablesService::issueToTicket($conn, $ctx, $ticket, $item, 1);
    ok('using one on the ticket takes it from the ticket\'s store', $on($cottbus) === 4 && $on($first) === 10, $on($cottbus) . '/' . $on($first));
    $ti = array_values(array_filter(ConsumablesService::ticketItems($conn, $ctx, $ticket), fn($i) => $i['id'] === $item))[0] ?? [];
    ok('the ticket\'s list shows that store\'s stock', ($ti['on_hand'] ?? null) === 4);

    echo "Stock takes and deliveries per store\n";
    $c1 = ConsumablesService::startCount($conn, $ctx, 'ZZ', $cottbus);
    $c2 = ConsumablesService::startCount($conn, $ctx, 'ZZ', $first);
    ok('one stock take open per store, at the same time', $c1 > 0 && $c2 > 0 && count(array_filter(ConsumablesService::openCounts($conn, $ctx), fn($c) => in_array((int)$c['id'], [$c1, $c2], true))) === 2);
    ok('but not two at one store', refused(fn() => ConsumablesService::startCount($conn, $ctx, 'ZZ', $cottbus)) === 'count_open');
    $line = ConsumablesService::countLine($conn, $ctx, $c1, $item, 3);
    ok('a stock take expects what ITS store holds', $line['expected'] === 4 && $line['difference'] === -1, json_encode($line));
    ConsumablesService::finishCount($conn, $ctx, $c1);
    ok('finishing it changes only that store', $on($cottbus) === 3 && $on($first) === 10);
    ConsumablesService::cancelCount($conn, $ctx, $c2);
    $d = ConsumablesService::receiveDelivery($conn, $ctx, ['store_id' => $cottbus, 'order_ref' => "$tag-PO", 'lines' => [['item_id' => $item, 'quantity' => 2]]]);
    ok('a delivery arrives at the store chosen', $on($cottbus) === 5);
    ok('the Cottbus deliveries list has it, the first store\'s does not',
        (bool)array_filter(ConsumablesService::deliveries($conn, $ctx, ['store' => $cottbus]), fn($r) => (int)$r['id'] === $d['delivery_id'])
        && !array_filter(ConsumablesService::deliveries($conn, $ctx, ['store' => $first]), fn($r) => (int)$r['id'] === $d['delivery_id']));
    $rep = ConsumablesService::differences($conn, $ctx, 12, $cottbus);
    ok('the differences report can show one store', (bool)array_filter($rep['items'], fn($r) => $r['id'] === $item));
    $rep = ConsumablesService::differences($conn, $ctx, 12, $first);
    ok('...and leaves out another\'s', !array_filter($rep['items'], fn($r) => $r['id'] === $item));
    $bad = array_values(array_filter(ConsumablesService::verify($conn), fn($r) => (int)$r['item_id'] === $item));
    ok('at the end every store\'s stock still equals its ledger', !$bad, json_encode($bad));
} catch (Throwable $e) {
    ok('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($conn->inTransaction()) $conn->rollBack();
    $left = (int)$conn->query("SELECT COUNT(*) FROM consumable_items WHERE name LIKE '$tag%'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM consumable_stores WHERE name LIKE '$tag%'")->fetchColumn();
    ok('rolled back - nothing left', $left === 0, "$left left");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
