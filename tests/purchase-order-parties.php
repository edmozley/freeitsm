<?php
/* 🔴 NEVER OVER THE WEB. A test writes to the real tables and only tidies up if it runs
   to the end. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Discussion #603, part 1: the organisations on a purchase order and their contacts.
 *
 *   - contact roles (Contracts -> Settings): seeded, set on a contact, a retired role kept
 *     but not newly given, an unknown one refused;
 *   - the Contacts card: the supplier's contacts with their roles; the main contact - one of
 *     the supplier's own, offered first by Send and named on the PDF, cleared when the supplier
 *     changes;
 *   - other organisations: a directory supplier with one of its contacts, or a one-off with a
 *     typed contact; a role required; its own supplier, a bad email and a duplicate refused;
 *     the setting stops new ones (not changes);
 *   - they are found by the list's search, on the supplier's page ("As Manufacturer"), offered
 *     to Send's Copy to, and written to the history;
 *   - Add to suppliers: a one-off row, and the PO's own one-off organisation, into the
 *     directory (an existing supplier of that name is reused);
 *   - Settings -> Organisation roles: in use cannot be deleted; moving.
 * And the endpoints over HTTP (FREEITSM_TEST_URL + FREEITSM_SESS_DIR).
 *
 * ZZPTY suppliers, contacts, roles and POs, all removed in `finally`; settings put back.
 *
 * Run:  php tests/purchase-order-parties.php
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/purchase_orders.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}
echo "\nPurchase orders: other organisations and contacts (discussion #603 part 1)\n" . str_repeat('=', 70) . "\n";

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$q = function (string $sql, array $a = []) use ($conn) { $s = $conn->prepare($sql); $s->execute($a); return $s->fetchColumn(); };
if (!PurchaseOrderParties::ready($conn) || !contactRolesReady($conn)) { echo "Run Database Verification first.\n"; exit(2); }
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$savedOther = $q("SELECT setting_value FROM system_settings WHERE setting_key = 'po_other_orgs'");
$refused = function (callable $f) { try { $f(); return false; } catch (ServiceError $e) { return $e->getMessage(); } };
$made = ['po' => [], 'supplier' => [], 'role' => [], 'crole' => []];
$supplier = function (string $name) use ($conn, &$made) {
    $conn->prepare("INSERT INTO suppliers (legal_name, is_active) VALUES (?, 1)")->execute([$name]);
    return $made['supplier'][] = (int)$conn->lastInsertId();
};
$contact = function (int $sid, string $first, string $sur, ?string $email) use ($conn) {
    $conn->prepare("INSERT INTO contacts (supplier_id, first_name, surname, email, direct_dial, is_active) VALUES (?, ?, ?, ?, '0161 000 0000', 1)")->execute([$sid, $first, $sur, $email]);
    return (int)$conn->lastInsertId();
};
$po = function (array $in) use ($conn, $ctx, &$made) {
    $id = PurchaseOrdersService::save($conn, $ctx, $in + ['title' => 'ZZPTY po', 'direction' => 'issued', 'currency' => 'GBP', 'total' => '10']);
    return $made['po'][] = $id;
};
$hist = fn(int $id, string $field) => (int)$q("SELECT COUNT(*) FROM purchase_order_audit WHERE purchase_order_id = ? AND field_name = ?", [$id, $field]);

try {
    PurchaseOrdersService::writeSettings($conn, ['po_other_orgs' => '1']);
    // ---- the starter lists
    $roleNames = array_column(PurchaseOrderParties::roles($conn), 'name');
    ok('Database Verification seeded the organisation roles', count(array_intersect(['Reseller', 'Manufacturer', 'Service provider', 'Installer', 'Finance company'], $roleNames)) === 5, implode(', ', $roleNames));
    $crNames = array_column(contactRolesList($conn), 'name');
    ok('...and the contact roles', count(array_intersect(['Account manager', 'Sales', 'Service and support', 'Accounts and billing'], $crNames)) === 4);
    $manu = (int)$q("SELECT id FROM purchase_order_org_roles WHERE name = 'Manufacturer'");
    $resell = (int)$q("SELECT id FROM purchase_order_org_roles WHERE name = 'Reseller'");
    $install = (int)$q("SELECT id FROM purchase_order_org_roles WHERE name = 'Installer'");

    // ---- contact roles on a contact
    $sA = $supplier('ZZPTY Main Supplier Ltd');
    $sB = $supplier('ZZPTY Maker Ltd');
    $cA1 = $contact($sA, 'Jo', 'Zzaccount', 'jo.zz@example.com');
    $cA2 = $contact($sA, 'Sam', 'Zzsales', null);
    $cB1 = $contact($sB, 'Alex', 'Zzmaker', 'alex.zz@example.com');
    $acct = (int)$q("SELECT id FROM contact_roles WHERE name = 'Account manager'");
    $billing = (int)$q("SELECT id FROM contact_roles WHERE name = 'Accounts and billing'");
    contactRolesSet($conn, $cA1, [$acct, $billing]);
    ok('a contact can have several roles', array_column(contactRolesFor($conn, [$cA1])[$cA1] ?? [], 'id') === [$acct, $billing]);
    $conn->prepare("INSERT INTO contact_roles (name, display_order, is_active) VALUES ('ZZPTY retired role', 999, 0)")->execute();
    $retired = $made['crole'][] = (int)$conn->lastInsertId();
    $bad = false; try { contactRolesSet($conn, $cA2, [$retired]); } catch (InvalidArgumentException $e) { $bad = true; }
    ok('a role switched off is not newly given', $bad);
    $conn->prepare("INSERT INTO contact_role_links (contact_id, role_id) VALUES (?, ?)")->execute([$cA2, $retired]);
    $kept = true; try { contactRolesSet($conn, $cA2, [$retired]); } catch (InvalidArgumentException $e) { $kept = false; }
    ok('...but stays on a contact who already has it', $kept && in_array($retired, array_column(contactRolesFor($conn, [$cA2])[$cA2] ?? [], 'id'), true));
    $bad = false; try { contactRolesSet($conn, $cA2, [99999999]); } catch (InvalidArgumentException $e) { $bad = true; }
    ok('a role that does not exist is refused', $bad);

    // ---- the Contacts card and the main contact
    $p1 = $po(['party_type' => 'supplier', 'supplier_id' => $sA]);
    $g = PurchaseOrdersService::get($conn, $ctx, $p1);
    ok('a PO lists its supplier\'s contacts, with their roles', count($g['contacts']) === 2 && in_array('Account manager', array_column(array_values(array_filter($g['contacts'], fn($c) => $c['id'] === $cA1))[0]['roles'], 'name'), true));
    ok('...and has no main contact to start with', $g['main_contact_id'] === null);
    ok('another supplier\'s contact cannot be the main contact', is_string($refused(fn() => PurchaseOrderParties::setMainContact($conn, $ctx, $p1, $cB1))));
    PurchaseOrderParties::setMainContact($conn, $ctx, $p1, $cA1);
    ok('the main contact is set, and written to the history', PurchaseOrdersService::get($conn, $ctx, $p1)['main_contact_id'] === $cA1 && $hist($p1, 'main_contact') === 1);
    $conn->prepare("UPDATE contacts SET first_name = 'Aaron' WHERE id = ?")->execute([$cA2]);   // sorts first...
    $conn->prepare("UPDATE contacts SET email = 'aaron.zz@example.com' WHERE id = ?")->execute([$cA2]);
    $send = PurchaseOrdersService::supplierSendInfo($conn, $p1);
    ok('Send offers the main contact first, whatever the alphabet says', ($send['to'][0]['email'] ?? '') === 'jo.zz@example.com', json_encode($send['to']));
    ok('...and the PDF names them', $send['attention'] === 'Jo Zzaccount');
    PurchaseOrdersService::save($conn, $ctx, ['supplier_id' => $sB], $p1);
    ok('changing the supplier clears the main contact (it was the old supplier\'s)', PurchaseOrdersService::get($conn, $ctx, $p1)['main_contact_id'] === null);
    PurchaseOrdersService::save($conn, $ctx, ['supplier_id' => $sA], $p1);

    // ---- other organisations
    $parties = PurchaseOrderParties::save($conn, $ctx, $p1, ['role_id' => $manu, 'supplier_id' => $sB, 'contact_id' => $cB1]);
    ok('a supplier from the directory is added in a role, with one of its contacts', count($parties) === 1 && $parties[0]['role'] === 'Manufacturer' && $parties[0]['contact']['email'] === 'alex.zz@example.com');
    ok('the PO\'s own supplier is refused (its contacts are on the Contacts card)', is_string($refused(fn() => PurchaseOrderParties::save($conn, $ctx, $p1, ['role_id' => $resell, 'supplier_id' => $sA]))));
    ok('a contact of another supplier is refused', is_string($refused(fn() => PurchaseOrderParties::save($conn, $ctx, $p1, ['role_id' => $resell, 'supplier_id' => $sB, 'contact_id' => $cA1]))));
    ok('a role is required', is_string($refused(fn() => PurchaseOrderParties::save($conn, $ctx, $p1, ['supplier_id' => $sB]))));
    ok('the same organisation in the same role twice is refused', is_string($refused(fn() => PurchaseOrderParties::save($conn, $ctx, $p1, ['role_id' => $manu, 'supplier_id' => $sB]))));
    ok('a one-off with a bad email is refused', is_string($refused(fn() => PurchaseOrderParties::save($conn, $ctx, $p1, ['role_id' => $install, 'name' => 'ZZPTY Fitters', 'contact_email' => 'not-an-email']))));
    $parties = PurchaseOrderParties::save($conn, $ctx, $p1, ['role_id' => $install, 'name' => 'ZZPTY Fitters', 'contact_name' => 'Chris Zzfitter Jones', 'contact_email' => 'chris.zz@example.com', 'contact_phone' => '07700 900000']);
    $oneOff = array_values(array_filter($parties, fn($p) => $p['one_off']))[0] ?? null;
    ok('a one-off organisation is added with its contact typed in', $oneOff && $oneOff['contact']['name'] === 'Chris Zzfitter Jones' && $oneOff['contact']['phone'] === '07700 900000');
    ok('adding them is written to the history', $hist($p1, 'org_added') === 2);
    ok('the list\'s search finds the PO by an organisation on it (one-off)', in_array($p1, array_column(PurchaseOrdersService::list($conn, $ctx, ['q' => 'ZZPTY Fitters']), 'id'), true));
    ok('...and by a directory one', in_array($p1, array_column(PurchaseOrdersService::list($conn, $ctx, ['q' => 'ZZPTY Maker']), 'id'), true));
    $onB = array_values(array_filter(PurchaseOrdersService::linkedTo($conn, $admin, 'supplier', $sB), fn($r) => $r['id'] === $p1))[0] ?? null;
    ok('the supplier\'s page lists a PO it is involved in, saying as what', $onB && ($onB['involved_as'] ?? null) === 'Manufacturer', json_encode($onB['involved_as'] ?? 'missing'));
    $onA = array_values(array_filter(PurchaseOrdersService::linkedTo($conn, $admin, 'supplier', $sA), fn($r) => $r['id'] === $p1))[0] ?? null;
    ok('...while on its own supplier\'s page it is not "involved"', $onA && !array_key_exists('involved_as', $onA));
    $copy = PurchaseOrdersService::supplierSendInfo($conn, $p1)['copy'];
    ok('Send can copy the other organisations\' contacts (those with an email)', count($copy) === 2 && in_array('chris.zz@example.com', array_column($copy, 'email'), true));
    ok('Send now takes up to 10 addresses (the supplier\'s plus those copied)', strpos(file_get_contents(__DIR__ . '/../includes/services/purchase_orders.php'), 'count($addresses) > 10') !== false);
    $parties = PurchaseOrderParties::save($conn, $ctx, $p1, ['role_id' => $resell, 'name' => 'ZZPTY Fitters', 'contact_name' => 'Chris Zzfitter Jones', 'contact_email' => 'chris.zz@example.com'], $oneOff['id']);
    ok('an organisation\'s role can be changed (and that is in the history)', (array_values(array_filter($parties, fn($p) => $p['id'] === $oneOff['id']))[0]['role'] ?? '') === 'Reseller' && $hist($p1, 'org_changed') === 1);

    // ---- the setting
    PurchaseOrdersService::writeSettings($conn, ['po_other_orgs' => '0']);
    ok('with the setting off, no new organisation can be added', is_string($refused(fn() => PurchaseOrderParties::save($conn, $ctx, $p1, ['role_id' => $install, 'name' => 'ZZPTY Another']))));
    ok('...but one already there can still be changed', $refused(fn() => PurchaseOrderParties::save($conn, $ctx, $p1, ['role_id' => $install, 'name' => 'ZZPTY Fitters', 'contact_name' => 'Chris Zzfitter Jones', 'contact_email' => 'chris.zz@example.com', 'contact_phone' => '07700 900000'], $oneOff['id'])) === false);
    PurchaseOrdersService::writeSettings($conn, ['po_other_orgs' => '1']);

    // ---- Add to suppliers
    $r = PurchaseOrderParties::toSupplier($conn, $ctx, $p1, $oneOff['id']);
    $made['supplier'][] = $r['supplier_id'];
    $row = array_values(array_filter($r['parties'], fn($p) => $p['id'] === $oneOff['id']))[0] ?? null;
    ok('Add to suppliers makes a supplier of a one-off...', !$r['existing'] && $q("SELECT legal_name FROM suppliers WHERE id = ?", [$r['supplier_id']]) === 'ZZPTY Fitters');
    ok('...with its contact in Contacts (first name, surname, email, phone)', (int)$q("SELECT COUNT(*) FROM contacts WHERE supplier_id = ? AND first_name = 'Chris' AND surname = 'Zzfitter Jones' AND email = 'chris.zz@example.com' AND direct_dial = '07700 900000'", [$r['supplier_id']]) === 1);
    ok('...and the row now points at the directory', $row && $row['supplier_id'] === $r['supplier_id'] && !$row['one_off'] && $row['contact']['email'] === 'chris.zz@example.com');
    ok('...which is in the history', $hist($p1, 'added_to_suppliers') === 1);
    $p2 = $po(['party_type' => 'other', 'party_name' => 'ZZPTY Maker Ltd']);
    $r2 = PurchaseOrderParties::ownToSupplier($conn, $ctx, $p2);
    ok('the PO\'s own one-off organisation is added too - and an existing supplier of that name is reused', $r2['existing'] && $r2['supplier_id'] === $sB
        && PurchaseOrdersService::get($conn, $ctx, $p2)['party_type'] === 'supplier' && PurchaseOrdersService::get($conn, $ctx, $p2)['supplier_id'] === $sB);
    ok('a PO that already has a directory supplier is refused', is_string($refused(fn() => PurchaseOrderParties::ownToSupplier($conn, $ctx, $p1))));

    // ---- remove; a deleted supplier leaves its row showing
    $before = count(PurchaseOrderParties::forPo($conn, $p1));
    $manuRow = array_values(array_filter(PurchaseOrderParties::forPo($conn, $p1), fn($p) => $p['role'] === 'Manufacturer'))[0];
    $after = PurchaseOrderParties::remove($conn, $ctx, $p1, $manuRow['id']);
    ok('an organisation is taken off (and that is in the history)', count($after) === $before - 1 && $hist($p1, 'org_removed') === 1);

    // ---- Settings -> Organisation roles
    $zr = $made['role'][] = PurchaseOrderParties::saveRole($conn, ['name' => 'ZZPTY consultant']);
    PurchaseOrderParties::save($conn, $ctx, $p1, ['role_id' => $zr, 'name' => 'ZZPTY Advisers']);
    ok('a role in use cannot be deleted', is_string($refused(fn() => PurchaseOrderParties::deleteRole($conn, $zr))));
    $ids = array_column(PurchaseOrderParties::roles($conn), 'id');
    PurchaseOrderParties::moveRole($conn, $zr, -1);
    $ids2 = array_column(PurchaseOrderParties::roles($conn), 'id');
    ok('a role moves up one place', array_search($zr, $ids2, true) === array_search($zr, $ids, true) - 1);
    PurchaseOrderParties::moveRole($conn, $zr, 1);

    // ---- over HTTP
    $base = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
    $sessDir = getenv('FREEITSM_SESS_DIR') ?: '';
    if ($base === '' || $sessDir === '') {
        echo "  SKIP  HTTP checks (set FREEITSM_TEST_URL and FREEITSM_SESS_DIR)\n";
    } else {
        $sid = 'zzpty' . bin2hex(random_bytes(6));
        $csrf = str_repeat('a', 64);
        file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';username|s:5:"admin";analyst_name|s:13:"Administrator";is_admin|i:1;csrf_token|s:64:"' . $csrf . '";');
        $call = function (string $path, ?array $body = null) use ($base, $sid, $csrf) {
            $ch = curl_init($base . '/api/' . $path);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid"]);
            if ($body !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]]);
            return json_decode((string)curl_exec($ch), true);
        };
        $h = $call('purchase-orders/po.php?action=get&id=' . $p1);
        ok('HTTP: a PO carries its contacts, organisations and the roles to choose from', ($h['parties_ready'] ?? false) && count($h['po']['parties'] ?? []) >= 1 && count($h['org_roles'] ?? []) >= 5 && isset($h['po']['contacts']));
        $h = $call('purchase-orders/po.php', ['action' => 'party_save', 'id' => $p1, 'role_id' => $install, 'name' => 'ZZPTY By Http']);
        ok('HTTP: an organisation is added', ($h['success'] ?? false) && in_array('ZZPTY By Http', array_column($h['parties'] ?? [], 'name'), true), json_encode($h));
        $h = $call('purchase-orders/po.php', ['action' => 'main_contact', 'id' => $p1, 'contact_id' => $cA2]);
        ok('HTTP: the main contact is set', ($h['success'] ?? false) && ($h['po']['main_contact_id'] ?? 0) === $cA2);
        $h = $call('purchase-orders/po.php?action=supplier_contacts&supplier_id=' . $sA);
        ok('HTTP: a supplier\'s contacts for the dialog', count($h['items'] ?? []) === 2);
        $h = $call('purchase-orders/settings.php?view=org_roles');
        ok('HTTP: Settings -> Organisation roles', ($h['success'] ?? false) && in_array('Manufacturer', array_column($h['roles'] ?? [], 'name'), true));
        $h = $call('contracts/get_contact_roles.php');
        ok('HTTP: Contracts -> Settings -> Contact roles', ($h['success'] ?? false) && in_array('Sales', array_column($h['contact_roles'] ?? [], 'name'), true));
        $sales = (int)$q("SELECT id FROM contact_roles WHERE name = 'Sales'");
        $h = $call('contracts/save_contact.php', ['id' => $cB1, 'supplier_id' => $sB, 'first_name' => 'Alex', 'surname' => 'Zzmaker', 'email' => 'alex.zz@example.com', 'role_ids' => [$sales]]);
        ok('HTTP: a contact is saved with its roles', ($h['success'] ?? false) && array_column(contactRolesFor($conn, [$cB1])[$cB1] ?? [], 'id') === [$sales], json_encode($h));
        $h = $call('contracts/save_contact.php', ['id' => $cB1, 'supplier_id' => $sB, 'first_name' => 'Alex', 'surname' => 'Zzmaker', 'email' => 'alex.zz@example.com']);
        ok('HTTP: saved without role_ids, a contact keeps its roles', ($h['success'] ?? false) && count(contactRolesFor($conn, [$cB1])[$cB1] ?? []) === 1);
        $h = $call('contracts/get_contacts.php?supplier_id=' . $sB);
        ok('HTTP: the contacts list carries each one\'s roles', (array_values(array_filter($h['contacts'] ?? [], fn($c) => (int)$c['id'] === $cB1))[0]['roles'][0]['name'] ?? '') === 'Sales');
        @unlink("$sessDir/sess_$sid");
    }
} catch (Throwable $e) {
    ok('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    if ($savedOther === false) $conn->exec("DELETE FROM system_settings WHERE setting_key = 'po_other_orgs'");
    else PurchaseOrdersService::writeSettings($conn, ['po_other_orgs' => $savedOther]);
    foreach ($made['po'] as $id) { try { PurchaseOrdersService::delete($conn, $ctx, $id); } catch (Throwable $e) { $conn->exec("DELETE FROM purchase_orders WHERE id = " . (int)$id); } }
    foreach (array_unique($made['supplier']) as $id) {
        $conn->prepare("DELETE FROM contacts WHERE supplier_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM suppliers WHERE id = ?")->execute([$id]);
    }
    foreach ($made['role'] as $id) $conn->prepare("DELETE FROM purchase_order_org_roles WHERE id = ?")->execute([$id]);
    foreach ($made['crole'] as $id) $conn->prepare("DELETE FROM contact_roles WHERE id = ?")->execute([$id]);
    $left = (int)$q("SELECT COUNT(*) FROM purchase_orders WHERE title LIKE 'ZZPTY %'") + (int)$q("SELECT COUNT(*) FROM suppliers WHERE legal_name LIKE 'ZZPTY %'")
          + (int)$q("SELECT COUNT(*) FROM contacts WHERE surname LIKE 'Zz%' AND email LIKE '%.zz@example.com'") + (int)$q("SELECT COUNT(*) FROM purchase_order_parties WHERE name LIKE 'ZZPTY %'")
          + (int)$q("SELECT COUNT(*) FROM purchase_order_org_roles WHERE name LIKE 'ZZPTY %'") + (int)$q("SELECT COUNT(*) FROM contact_roles WHERE name LIKE 'ZZPTY %'");
    ok('cleanup: nothing ZZ left', $left === 0, "$left left");
}
echo str_repeat('-', 70) . "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
