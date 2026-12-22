<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Logistics (#554, stage 1): the rules the agreed design promises (wiki Asset-Logistics-Design).
 * Couriers' services (http(s) only, {ref}); a Transfer is Location to Location; a purpose fits its
 * direction; an asset is in one open shipment; assets only change before dispatch; THE LOCK
 * (an in-transit asset cannot be changed, an override is recorded); a shipment that has left
 * cannot be cancelled; courier-delivered changes nothing on the asset; ON RECEIPT the asset's
 * Location becomes the To Location (only then) or it is assigned to the To person; closing needs
 * receipt / acknowledgement / no exception; Quick Track.
 * Everything runs inside a transaction that is ALWAYS rolled back.
 * Run:  FREEITSM_TEST_DATABASE=<throwaway db> php tests/logistics.php
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/logistics.php';
require_once __DIR__ . '/../includes/services/assets.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}
function refused(callable $fn): string {
    try { $fn(); return ''; } catch (ServiceError $e) { return $e->errorCode; }
}

echo "\nLogistics (#554)\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes.\n");
}
if (!LogisticsService::ready($conn)) { echo "  SKIP  run Database Verification first\n"; exit(0); }

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
// An analyst without the override: not an administrator, and no role that grants it.
$plain = (int)$conn->query("SELECT a.id FROM analysts a WHERE a.is_active = 1 AND (a.is_admin = 0 OR a.is_admin IS NULL)
                              AND NOT EXISTS (SELECT 1 FROM rbac_analyst_roles r WHERE r.analyst_id = a.id) ORDER BY a.id LIMIT 1")->fetchColumn();
$person = (int)$conn->query("SELECT id FROM users WHERE is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
if (!$admin || !$plain || !$person) { echo "  SKIP  needs an administrator, an analyst with no roles and a person\n"; exit(0); }
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$pctx = new ActorContext($plain, null, 'ui', 'en', 'ZZ plain');
$tag = 'ZZLG' . bin2hex(random_bytes(2));
$state = function (string $meaning) use ($conn): int {
    return (int)$conn->query("SELECT id FROM logistics_states WHERE meaning = " . $conn->quote($meaning) . " AND is_active = 1 ORDER BY display_order LIMIT 1")->fetchColumn();
};

$conn->beginTransaction();
try {
    $tenant = LogisticsService::tenantFor($conn, $ctx);
    $loc = $conn->prepare("INSERT INTO asset_locations (name, parent_id, tenant_id) VALUES (?, NULL, ?)");
    $loc->execute(["$tag Head office", $tenant]); $hq = (int)$conn->lastInsertId();
    $loc->execute(["$tag Cottbus", $tenant]); $cot = (int)$conn->lastInsertId();
    $asset = function (string $name) use ($conn, $tenant, $hq): int {
        $conn->prepare("INSERT INTO assets (hostname, tenant_id, location_id) VALUES (?, ?, ?)")->execute([$name, $tenant, $hq]);
        return (int)$conn->lastInsertId();
    };
    $a1 = $asset("$tag-LT1"); $a2 = $asset("$tag-LT2"); $a3 = $asset("$tag-LT3");
    $locOf = function (int $id) use ($conn) { return (int)$conn->query("SELECT location_id FROM assets WHERE id = $id")->fetchColumn(); };
    $sup = (int)$conn->query("SELECT id FROM suppliers ORDER BY id LIMIT 1")->fetchColumn();
    if (!$sup) { $conn->exec("INSERT INTO suppliers (legal_name) VALUES ('$tag Courier Ltd')"); $sup = (int)$conn->lastInsertId(); }

    echo "Couriers' services\n";
    ok('a tracking page must be http(s)', refused(fn() => LogisticsService::saveService($conn, $ctx, ['supplier_id' => $sup, 'name' => 'X', 'tracking_url' => 'javascript:alert(1)'])) === 'invalid_field');
    $svc = LogisticsService::saveService($conn, $ctx, ['supplier_id' => $sup, 'name' => "$tag Express", 'tracking_url' => 'https://track.example/awb?id={ref}']);
    ok('{ref} is replaced, and encoded', LogisticsService::trackingUrl('https://track.example/awb?id={ref}', 'AB 12/3') === 'https://track.example/awb?id=AB%2012%2F3');
    ok('without {ref} the reference is added at the end', LogisticsService::trackingUrl('https://t.example/', 'Z9') === 'https://t.example/Z9');

    echo "Shipments\n";
    ok('a transfer is Location to Location', refused(fn() => LogisticsService::saveShipment($conn, $ctx, ['direction' => 'transfer', 'from_type' => 'location', 'from_location_id' => $hq, 'to_type' => 'person', 'to_user_id' => $person])) === 'invalid_field');
    ok('...to a different Location', refused(fn() => LogisticsService::saveShipment($conn, $ctx, ['direction' => 'transfer', 'from_type' => 'location', 'from_location_id' => $hq, 'to_type' => 'location', 'to_location_id' => $hq])) === 'invalid_field');
    $inPurpose = (int)$conn->query("SELECT id FROM logistics_purposes WHERE direction = 'in' ORDER BY id LIMIT 1")->fetchColumn();
    ok('a purpose fits its direction', refused(fn() => LogisticsService::saveShipment($conn, $ctx, ['direction' => 'out', 'purpose_id' => $inPurpose])) === 'invalid_field');
    $t = LogisticsService::saveShipment($conn, $ctx, ['direction' => 'transfer', 'from_type' => 'location', 'from_location_id' => $hq,
        'to_type' => 'location', 'to_location_id' => $cot, 'service_id' => $svc, 'tracking_ref' => "$tag-AWB1"]);
    $g = LogisticsService::getShipment($conn, $ctx, $t);
    ok('a new shipment starts in Draft, with its reference and tracking link', $g['meaning'] === 'draft' && $g['reference'] === LogisticsService::reference($t)
        && $g['tracking_url'] === 'https://track.example/awb?id=' . rawurlencode("$tag-AWB1"), json_encode([$g['meaning'], $g['tracking_url']]));
    ok('nothing in it cannot be dispatched', refused(fn() => LogisticsService::setState($conn, $ctx, $t, $state('in_transit'))) === 'empty');
    LogisticsService::addAssets($conn, $ctx, $t, [$a1, $a2]);
    $other = LogisticsService::saveShipment($conn, $ctx, ['direction' => 'out', 'to_type' => 'address', 'to_address' => 'ZZ Repairs, 1 High St']);
    ok('an asset is in one open shipment at a time', refused(fn() => LogisticsService::addAssets($conn, $ctx, $other, [$a1])) === 'in_other');

    echo "Dispatch and the lock\n";
    LogisticsService::setState($conn, $ctx, $t, $state('in_transit'));
    $g = LogisticsService::getShipment($conn, $ctx, $t);
    ok('dispatching stamps the dispatch date', !empty($g['dispatched_date']));
    ok('the Location does NOT change on dispatch', $locOf($a1) === $hq);
    ok('assets cannot be added once it has left', refused(fn() => LogisticsService::addAssets($conn, $ctx, $t, [$a3])) === 'not_editable');
    ok('an in-transit asset\'s Location cannot be changed', refused(fn() => AssetsService::updateFields($conn, $pctx, $a1, ['location_id' => $cot])) === 'in_transit');
    ok('...nor its holder', refused(fn() => AssetsService::assignUser($conn, $pctx, $a1, ['user_id' => $person])) === 'in_transit');
    ok('other fields still can', refused(fn() => AssetsService::updateFields($conn, $pctx, $a1, ['model' => 'ZZ Model'])) === '');
    AssetsService::updateFields($conn, $ctx, $a2, ['location_id' => $hq]);   // the administrator holds the override
    $ov = $conn->prepare("SELECT COUNT(*) FROM logistics_audit WHERE shipment_id = ? AND field_name = 'override'");
    $ov->execute([$t]);
    ok('the override is allowed, and recorded on the shipment', (int)$ov->fetchColumn() === 1);
    ok('a shipment that has left cannot be cancelled', refused(fn() => LogisticsService::setState($conn, $ctx, $t, $state('cancelled'))) === 'not_cancellable');

    echo "Delivered is not received\n";
    LogisticsService::setState($conn, $ctx, $t, $state('delivered'));
    ok('courier-delivered leaves the Location alone', $locOf($a1) === $hq);
    ok('a shipment to a Location cannot close before it is received', refused(fn() => LogisticsService::setState($conn, $ctx, $t, $state('closed'))) === 'not_received');
    LogisticsService::setState($conn, $ctx, $t, $state('received'));
    ok('ON RECEIPT the asset\'s Location becomes the To Location', $locOf($a1) === $cot && $locOf($a2) === $cot);
    $hist = $conn->prepare("SELECT new_value FROM logistics_audit WHERE shipment_id = ? AND field_name = 'received_applied'");
    $hist->execute([$t]);
    ok('...recorded on the shipment', str_contains((string)$hist->fetchColumn(), 'moved to'));
    // A valid transfer the other way round - refused only because the shipment was received.
    ok('its destination can no longer change', refused(fn() => LogisticsService::saveShipment($conn, $ctx, ['id' => $t, 'direction' => 'transfer',
        'from_type' => 'location', 'from_location_id' => $cot, 'to_type' => 'location', 'to_location_id' => $hq])) === 'received');
    LogisticsService::setState($conn, $ctx, $t, $state('closed'));
    ok('closed once received', LogisticsService::getShipment($conn, $ctx, $t)['meaning'] === 'closed');
    ok('closed releases the lock', refused(fn() => AssetsService::updateFields($conn, $pctx, $a1, ['location_id' => $hq])) === '');
    ok('nothing moves after closing', refused(fn() => LogisticsService::setState($conn, $ctx, $t, $state('in_transit'))) === 'closed');

    echo "To a person, with acknowledgement\n";
    $ack = (int)$conn->query("SELECT id FROM logistics_purposes WHERE direction = 'out' ORDER BY id LIMIT 1")->fetchColumn();
    $conn->prepare("UPDATE logistics_purposes SET needs_ack = 1 WHERE id = ?")->execute([$ack]);
    $p = LogisticsService::saveShipment($conn, $ctx, ['direction' => 'out', 'purpose_id' => $ack, 'from_type' => 'location', 'from_location_id' => $hq,
        'to_type' => 'person', 'to_user_id' => $person, 'tracking_ref' => "$tag-AWB2"]);
    LogisticsService::addAssets($conn, $ctx, $p, [$a3]);
    LogisticsService::setState($conn, $ctx, $p, $state('in_transit'));
    LogisticsService::setState($conn, $ctx, $p, $state('received'));
    $held = $conn->prepare("SELECT COUNT(*) FROM users_assets WHERE asset_id = ? AND user_id = ?");
    $held->execute([$a3, $person]);
    ok('on receipt the asset is assigned to the person', (int)$held->fetchColumn() === 1);
    ok('...and its Location is left alone (To is not a Location)', $locOf($a3) === $hq);
    ok('a purpose needing acknowledgement cannot close without it', refused(fn() => LogisticsService::setState($conn, $ctx, $p, $state('closed'))) === 'not_acknowledged');
    LogisticsService::acknowledge($conn, $ctx, $p);
    LogisticsService::setState($conn, $ctx, $p, $state('closed'));
    ok('acknowledged, it closes', LogisticsService::getShipment($conn, $ctx, $p)['meaning'] === 'closed');

    echo "Exceptions and cancelling\n";
    LogisticsService::addAssets($conn, $ctx, $other, [$a1]);
    LogisticsService::setState($conn, $ctx, $other, $state('in_transit'));
    LogisticsService::setState($conn, $ctx, $other, $state('exception'));
    ok('a shipment in exception cannot close', refused(fn() => LogisticsService::setState($conn, $ctx, $other, $state('closed'))) === 'exception');
    $d = LogisticsService::saveShipment($conn, $ctx, ['direction' => 'in']);
    LogisticsService::setState($conn, $ctx, $d, $state('cancelled'));
    ok('a draft can be cancelled', LogisticsService::getShipment($conn, $ctx, $d)['meaning'] === 'cancelled');

    echo "Quick Track and the list\n";
    $q = LogisticsService::quickTrack($conn, $ctx, "$tag-AWB2");
    ok('Quick Track finds the shipment by its tracking reference', count($q['shipments']) === 1 && $q['shipments'][0]['id'] === $p);
    ok('...and offers each courier service\'s tracking page', (bool)array_filter($q['links'], fn($l) => $l['service_id'] === $svc));
    ok('the list finds a shipment by an asset in it', (bool)array_filter(LogisticsService::listShipments($conn, $ctx, ['q' => "$tag-LT3"]), fn($s) => $s['id'] === $p));
    ok('...and by its reference', (bool)array_filter(LogisticsService::listShipments($conn, $ctx, ['q' => LogisticsService::reference($t)]), fn($s) => $s['id'] === $t));
    ok('Open leaves out closed ones', !array_filter(LogisticsService::listShipments($conn, $ctx, ['open' => 1]), fn($s) => $s['id'] === $t));

    echo "Which suppliers are couriers\n";
    $conn->exec("INSERT INTO supplier_types (name) VALUES ('$tag Courier')");
    $ctype = (int)$conn->lastInsertId();
    $conn->exec("INSERT INTO suppliers (legal_name, supplier_type_id, is_active) VALUES ('$tag Parcels', $ctype, 1)");
    $parcels = (int)$conn->lastInsertId();
    $conn->exec("INSERT INTO suppliers (legal_name, is_active) VALUES ('$tag Not A Courier', 1)");
    $notCourier = (int)$conn->lastInsertId();
    LogisticsService::saveCourierTypes($conn, $ctx, [$ctype, 999999999]);
    ok('only supplier types that exist are kept', LogisticsService::courierTypeIds($conn) === [$ctype]);
    $cs = LogisticsService::courierSuppliers($conn);
    $ids = array_column($cs['suppliers'], 'id');
    ok('with a courier-type supplier the list is the couriers', $cs['filtered'] && in_array($parcels, $ids, true) && !in_array($notCourier, $ids, true));
    ok('...plus a supplier that already has a service, so editing it keeps its courier', in_array($sup, $ids, true));
    $conn->exec("UPDATE suppliers SET supplier_type_id = NULL WHERE id = $parcels");
    $cs = LogisticsService::courierSuppliers($conn);
    ok('with no courier-type supplier, every supplier is offered (never an empty list)', !$cs['filtered'] && in_array($notCourier, array_column($cs['suppliers'], 'id'), true));

    echo "On other records' pages (person, courier, asset)\n";
    $reader = new ActorContext($admin, null, 'people');
    $has = fn(array $r, int $id) => in_array($id, array_column($r['rows'], 'id'), true);
    $byPerson = LogisticsService::involving($conn, $reader, 'person', $person);
    ok('the person page lists the shipment sent to them', $has($byPerson, $p) && $byPerson['total'] >= 1);
    $bySup = LogisticsService::involving($conn, $reader, 'supplier', $sup);
    ok('the courier\'s supplier page lists a shipment with its service', $byPerson && (bool)array_filter($bySup['rows'], fn($s) => $s['service_id'] === $svc), json_encode(array_column($bySup['rows'], 'id')));
    $byAsset = LogisticsService::involving($conn, $reader, 'asset', $a3);
    ok('the asset page lists every shipment the asset was in', $has($byAsset, $p));
    ok('...and the total counts the same rows', $byAsset['total'] === count($byAsset['rows']));
    ok('an unknown kind lists nothing', LogisticsService::involving($conn, $reader, 'ticket', 1)['total'] === 0);
    require_once __DIR__ . '/../includes/entity_links.php';
    ok('a shipment has a deep link', entityLink('shipment', $p) === 'logistics/view.php?id=' . $p);
    ok('canSee: yes for a shipment that exists', LogisticsService::canSee($conn, $admin, $p));
    ok('...no for one that does not', !LogisticsService::canSee($conn, $admin, 999999999));
    require_once __DIR__ . '/../includes/i18n.php';   // the preview's labels
    I18n::setLocale('en');
    require_once __DIR__ . '/../includes/record_preview.php';
    $pv = recordPreview($conn, $admin, 'shipment', $p);
    ok('the hover preview has its reference, state and tracking', $pv && strpos($pv['heading'], LogisticsService::reference($p)) === 0
        && in_array("$tag-AWB2", array_column($pv['fields'], 'value'), true) && $pv['url'] === 'logistics/view.php?id=' . $p, json_encode($pv));
    ok('...and nothing for one that does not exist', recordPreview($conn, $admin, 'shipment', 999999999) === null);

    echo "Linked records (a ticket, a purchase order, a starter or leaver)\n";
    if (LogisticsService::linksReady($conn)) {
        $tk = $conn->query("SELECT id, ticket_number FROM tickets WHERE deleted_datetime IS NULL AND ticket_number IS NOT NULL ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if ($tk) {
            $tid = (int)$tk['id'];
            ok('linkSearch offers the ticket by its number', (bool)array_filter(LogisticsService::linkSearch($conn, $ctx, $p, 'ticket', (string)$tk['ticket_number']), fn($r) => $r['id'] === $tid));
            $links = LogisticsService::addLink($conn, $ctx, $p, 'ticket', '', $tid);
            ok('a picked ticket is linked, with its label and link', (bool)array_filter($links, fn($l) => $l['type'] === 'ticket' && $l['entity_id'] === $tid && strpos($l['label'], (string)$tk['ticket_number']) === 0 && $l['url'] !== null));
            ok('...and the ticket lists the shipment (its Links strip)', in_array($p, array_column(LogisticsService::linkedTo($conn, $admin, 'ticket', $tid), 'id'), true));
            ok('...linking it again changes nothing', count(LogisticsService::addLink($conn, $ctx, $p, 'ticket', (string)$tk['ticket_number'])) === count($links));
            ok('...and the search no longer offers it', !array_filter(LogisticsService::linkSearch($conn, $ctx, $p, 'ticket', (string)$tk['ticket_number']), fn($r) => $r['id'] === $tid));
            ok('getShipment carries the links', (bool)array_filter(LogisticsService::getShipment($conn, $ctx, $p)['links'], fn($l) => $l['entity_id'] === $tid));
            $lid = array_values(array_filter($links, fn($l) => $l['entity_id'] === $tid))[0]['id'];
            LogisticsService::removeLink($conn, $ctx, $p, $lid);
            ok('removing the link takes it off both sides', !LogisticsService::linkedTo($conn, $admin, 'ticket', $tid) || !in_array($p, array_column(LogisticsService::linkedTo($conn, $admin, 'ticket', $tid), 'id'), true));
            $hist = array_column(LogisticsService::getShipment($conn, $ctx, $p)['history'], 'field_name');
            ok('...and both are in the history', in_array('link_added', $hist, true) && in_array('link_removed', $hist, true));
        }
        $conn->prepare("INSERT INTO jml_cases (tenant_id, kind, person_name, effective_date, status, created_datetime) VALUES (?, 'starter', ?, '2026-12-30', 'open', UTC_TIMESTAMP())")->execute([$tenant, "$tag New Starter"]);
        $case = (int)$conn->lastInsertId();
        $links = LogisticsService::addLink($conn, $ctx, $p, 'jml_case', '', $case);
        ok('a starter\'s case can be linked, named by the person', (bool)array_filter($links, fn($l) => $l['type'] === 'jml_case' && strpos($l['label'], "$tag New Starter") === 0));
        ok('...and the case page lists the shipment', in_array($p, array_column(LogisticsService::linkedTo($conn, $admin, 'jml_case', $case), 'id'), true));
        ok('linking something that does not exist is refused', refused(fn() => LogisticsService::addLink($conn, $ctx, $p, 'ticket', 'ZZ-NO-SUCH-TICKET')) === 'not_found');
        ok('an unknown type is refused', refused(fn() => LogisticsService::addLink($conn, $ctx, $p, 'domain', '', 1)) === 'invalid_field');
    }

    echo "Notifications to the creator\n";
    $n = LogisticsService::saveShipment($conn, $ctx, ['direction' => 'out', 'to_type' => 'address', 'to_address' => 'ZZ Notice Rd', 'title' => "$tag notice"]);
    $told = function (string $type) use ($conn, $admin, $n): int {
        $st = $conn->prepare("SELECT COUNT(*) FROM notifications WHERE analyst_id = ? AND event_type = ? AND entity_type = 'shipment' AND entity_id = ?");
        $st->execute([$admin, $type, $n]);
        return (int)$st->fetchColumn();
    };
    LogisticsService::setState($conn, $pctx, $n, $state('in_transit'));
    ok('in transit tells nobody', $told('shipment.delivered') === 0 && $told('shipment.exception') === 0);
    LogisticsService::setState($conn, $pctx, $n, $state('delivered'));
    ok('delivered by someone else tells the creator (confirm receipt)', $told('shipment.delivered') === 1);
    LogisticsService::setState($conn, $pctx, $n, $state('exception'));
    ok('an exception tells the creator', $told('shipment.exception') === 1);
    $own = LogisticsService::saveShipment($conn, $ctx, ['direction' => 'out', 'to_type' => 'address', 'to_address' => 'ZZ Own Rd', 'title' => "$tag own"]);
    LogisticsService::setState($conn, $ctx, $own, $state('in_transit'));
    LogisticsService::setState($conn, $ctx, $own, $state('delivered'));
    $st = $conn->prepare("SELECT COUNT(*) FROM notifications WHERE entity_type = 'shipment' AND entity_id = ?");
    $st->execute([$own]);
    ok('...but never the creator about their own move', (int)$st->fetchColumn() === 0);

    echo "Watchtower\n";
    $wt = LogisticsService::watchtowerSummary($conn, $admin);
    ok('the summary counts the shipment in exception', $wt['allowed'] && $wt['exception'] >= 1, json_encode($wt));
    require_once __DIR__ . '/../includes/watchtower_extension_cards.php';
    $card = wtExtLogistics(['allowed' => true, 'exception' => 1, 'overdue' => 0, 'arrived' => 0, 'awaiting_ack' => 0, 'in_transit' => 2]);
    ok('the browser-extension card is red with an exception, and links to the filtered list', $card['dot'] === 'red' && $card['metrics'][0]['link'] === 'logistics/?tile=exception', json_encode($card));
    $card = wtExtLogistics(['allowed' => true, 'exception' => 0, 'overdue' => 0, 'arrived' => 0, 'awaiting_ack' => 0, 'in_transit' => 0]);
    ok('...green when there is nothing to chase', $card['dot'] === 'green');
    ok('...and absent for someone without the module', wtExtLogistics(['allowed' => false]) === null);

    echo "AI tools (MCP and Talk)\n";
    require_once __DIR__ . '/../includes/mcp/tools.php';
    $tools = mcpTools();
    $aiKey = fn(int $who, ?array $scope = null) => ['analyst_id' => $who, 'company_scope' => $scope, 'permissions' => ['mcp' => ['read']], 'analyst_name' => 'ZZ'];
    foreach (['search_shipments', 'get_shipment', 'logistics_attention'] as $tn) {
        ok("$tn is a Logistics tool, company safe, read only", ($tools[$tn]['module'] ?? '') === 'logistics' && !empty($tools[$tn]['company_safe']));
    }
    $pRef = LogisticsService::reference($p);
    $txt = mcpToolSearchShipments($conn, ['q' => "$tag-LT3", 'filter' => 'all'], $admin, $aiKey($admin));
    ok('search_shipments finds a shipment by an asset in it', strpos($txt, $pRef) !== false, $txt);
    $txt = mcpToolGetShipment($conn, ['shipment' => $pRef], $admin, $aiKey($admin));
    ok('get_shipment reads it by its reference, with its assets', strpos($txt, "Shipment $pRef") === 0 && strpos($txt, "$tag-LT3") !== false, $txt);
    ok('...and by its tracking reference', strpos(mcpToolGetShipment($conn, ['shipment' => "$tag-AWB2"], $admin, $aiKey($admin)), "Shipment $pRef") === 0);
    ok('...and an unknown one is "not found", not an error', strpos(mcpToolGetShipment($conn, ['shipment' => 'SHP-99999999'], $admin, $aiKey($admin)), 'No shipment') === 0);
    $txt = mcpToolLogisticsAttention($conn, [], $admin, $aiKey($admin));
    ok('logistics_attention lists the shipment in exception', strpos($txt, 'In delivery exception:') !== false && strpos($txt, LogisticsService::reference($other)) !== false, $txt);
    $open = LogisticsService::openShipmentFor($conn, $a3);
    if ($open) {
        $txt = warbotToolAssetLookup($conn, ['query' => "$tag-LT3"], $admin);
        ok('asset_lookup says which shipment an asset is in', strpos($txt, 'in shipment ' . $open['reference']) !== false, $txt);
    }
    if (isMultiTenant($conn)) {
        $elsewhere = (int)$conn->query("SELECT id FROM tenants WHERE id <> " . (int)$tenant . " ORDER BY id LIMIT 1")->fetchColumn();
        if ($elsewhere) {
            ok('a key limited to another company does not see the shipment', strpos(mcpToolGetShipment($conn, ['shipment' => $pRef], $admin, $aiKey($admin, [$elsewhere])), 'No shipment') === 0);
            ok('POSITIVE CONTROL: ...a key limited to its own company does', strpos(mcpToolGetShipment($conn, ['shipment' => $pRef], $admin, $aiKey($admin, [$tenant])), "Shipment $pRef") === 0);
            ok('...and an empty company scope sees nothing', strpos(mcpToolSearchShipments($conn, ['filter' => 'all'], $admin, $aiKey($admin, [])), 'No shipments') === 0);
        }
    }

    echo "The Dashboard\n";
    $tiles = array_column(LogisticsService::dashboard($conn, $ctx), 'count', 'key');
    ok('every tile is counted, in order', array_keys($tiles) === LogisticsService::TILES);
    $rows = fn(string $k) => LogisticsService::listShipments($conn, $ctx, ['tile' => $k]);
    $same = array_filter(LogisticsService::TILES, fn($k) => count($rows($k)) !== $tiles[$k]);
    ok('each tile\'s number is the number of rows its list shows', !$same, implode(', ', $same));
    $has = fn(string $k, int $id) => (bool)array_filter($rows($k), fn($s) => $s['id'] === $id);
    ok('the exception shipment is under Delivery exceptions', $has('exception', $other) && !$has('open', $d));
    ok('the closed shipment is under Closed in the last 30 days, not Open', $has('closed_30', $t) && !$has('open', $t));
    ok('an unknown tile is ignored, not an error', count(LogisticsService::listShipments($conn, $ctx, ['tile' => 'nope'])) === count(LogisticsService::listShipments($conn, $ctx)));
} catch (Throwable $e) {
    ok('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($conn->inTransaction()) $conn->rollBack();
    $left = (int)$conn->query("SELECT COUNT(*) FROM assets WHERE hostname LIKE '$tag%'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM logistics_services WHERE name LIKE '$tag%'")->fetchColumn();
    ok('rolled back - nothing left', $left === 0, "$left left");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
