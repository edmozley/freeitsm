<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Catalogue categories (#628): the portal request catalogue grouped and ordered.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<that install> php tests/catalogue-categories.php
 *
 * The service (add, a duplicate name refused, move, an unknown id refused); groupCatalogue() -
 * no categories in use = no grouping (the alphabetical list as before), sections in their order,
 * cards by their place then name, the uncategorised and a category not in use as Other, a
 * category holding nothing offered left out; a form's category saved through its card and
 * CARRIED TO A NEW VERSION (createVersion() - a setting left out of that copy is one Save
 * deletes); a catalogue item's category saved, and kept when a caller does not send it; and the
 * portal's own get_catalogue.php over HTTP (a forged portal session) giving groups only once a
 * category in use holds something there. ZZ rows, deleted in finally; categories put back.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/service_context.php';
require_once 'includes/services/catalogue_categories.php';
require_once 'includes/services/catalogue_items.php';
require_once 'includes/services/forms.php';
require_once 'includes/catalogue_card.php';

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if (!$expected || !$base || $expected !== $conn->query('SELECT DATABASE()')->fetchColumn()) {
    echo "SKIPPED: set FREEITSM_TEST_DATABASE (the database config.php uses) and FREEITSM_TEST_URL.\n";
    exit(0);
}
if (!CatalogueCategoriesService::ready($conn)) { echo "SKIPPED: run Database Verification first.\n"; exit(0); }
$pass = 0; $fail = 0;
function ok(string $what, bool $good, string $detail = ''): void {
    global $pass, $fail;
    if ($good) { $pass++; echo "  PASS  $what\n"; }
    else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "\n        " . substr($detail, 0, 400) : '') . "\n"; }
}
$sessDir = rtrim(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp', '/');
$tag = 'ZZ628' . bin2hex(random_bytes(2));
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ');
$before = $conn->query("SELECT id, is_active FROM catalogue_categories")->fetchAll(PDO::FETCH_KEY_PAIR);
$cats = []; $forms = []; $items = []; $sid = '';
try {
    // Take every existing category out of use for the run, so the grouping is ours alone.
    $conn->exec("UPDATE catalogue_categories SET is_active = 0");

    echo "\nThe service\n";
    $access = $cats[] = CatalogueCategoriesService::save($conn, $ctx, ['name' => "$tag Access"]);
    $hw = $cats[] = CatalogueCategoriesService::save($conn, $ctx, ['name' => "$tag Hardware"]);
    $empty = $cats[] = CatalogueCategoriesService::save($conn, $ctx, ['name' => "$tag Empty"]);
    $off = $cats[] = CatalogueCategoriesService::save($conn, $ctx, ['name' => "$tag Retired", 'is_active' => false]);
    $err = '';
    try { CatalogueCategoriesService::save($conn, $ctx, ['name' => strtolower("$tag access")]); } catch (ServiceError $e) { $err = $e->errorCode; }
    ok('a name already used (any case) is refused', $err === 'duplicate');
    $order = fn() => array_column(array_filter(CatalogueCategoriesService::all($conn), fn($c) => in_array($c['id'], $cats, true)), 'id');
    ok('a new one goes last', array_slice($order(), 0, 2) === [$access, $hw], json_encode($order()));
    CatalogueCategoriesService::move($conn, $hw, -1);
    ok('Move up swaps it with the one above', array_slice($order(), 0, 2) === [$hw, $access], json_encode($order()));
    CatalogueCategoriesService::move($conn, $hw, 1);
    $err = '';
    try { CatalogueCategoriesService::cleanId($conn, 999999999); } catch (ServiceError $e) { $err = $e->errorCode; }
    ok('an unknown category is refused on a form or item', $err === 'invalid_field' && CatalogueCategoriesService::cleanId($conn, '') === null);

    echo "\nGrouping\n";
    $card = fn(string $t, ?int $c, int $o = 0) => ['title' => $t, 'category_id' => $c, 'sort_order' => $o];
    ok('with nothing in a category in use: no grouping - the alphabetical list as before',
        CatalogueCategoriesService::groupCatalogue($conn, [$card('B', null), $card('A', $off)]) === null);
    $g = CatalogueCategoriesService::groupCatalogue($conn, [
        $card('Zebra laptop', $hw, 2), $card('Mouse', $hw, 1), $card('Apple laptop', $hw, 2),
        $card('Reset password', $access), $card('Loose form', null), $card('Old thing', $off),
    ]);
    $names = array_map(fn($x) => $x['name'], $g ?? []);
    ok('sections in their order, the empty category left out, Other last', $names === ["$tag Access", "$tag Hardware", null], json_encode($names));
    ok('inside one: by place, then name', array_column($g[1]['cards'], 'title') === ['Mouse', 'Apple laptop', 'Zebra laptop'], json_encode(array_column($g[1]['cards'], 'title')));
    ok("Other holds the uncategorised and those in a category not in use", array_column($g[2]['cards'], 'title') === ['Loose form', 'Old thing'], json_encode(array_column($g[2]['cards'], 'title')));

    echo "\nA form's card, and a new version\n";
    $conn->prepare("INSERT INTO forms (title, description, is_active, is_portal_visible, created_by) VALUES (?, '', 1, 1, ?)")->execute(["$tag Laptop request", $admin]);
    $f1 = $forms[] = (int)$conn->lastInsertId();
    catalogueCardSave($conn, $f1, ['catalogue_category_id' => (string)$hw, 'catalogue_sort_order' => '3']);
    $row = $conn->query("SELECT catalogue_category_id, catalogue_sort_order FROM forms WHERE id = $f1")->fetch(PDO::FETCH_ASSOC);
    ok("the form's category and place are saved with its card", (int)$row['catalogue_category_id'] === $hw && (int)$row['catalogue_sort_order'] === 3, json_encode($row));
    $f2 = (int)(FormsService::createVersion($conn, $ctx, $f1)['id'] ?? 0);
    if ($f2) $forms[] = $f2;
    $row2 = $f2 ? $conn->query("SELECT catalogue_category_id, catalogue_sort_order FROM forms WHERE id = $f2")->fetch(PDO::FETCH_ASSOC) : [];
    ok('...and carried to the new version (createVersion)', $f2 > 0 && (int)($row2['catalogue_category_id'] ?? 0) === $hw && (int)($row2['catalogue_sort_order'] ?? 0) === 3, json_encode($row2));

    echo "\nA catalogue item\n";
    // Its own form: a form whose items are offered is not also its own card (#598), and the laptop form must stay one.
    $conn->prepare("INSERT INTO forms (title, description, is_active, is_portal_visible, created_by) VALUES (?, '', 1, 1, ?)")->execute(["$tag Accessories", $admin]);
    $f3 = $forms[] = (int)$conn->lastInsertId();
    $it = $items[] = CatalogueItemsService::save($conn, $ctx, ['name' => "$tag Headset", 'form_id' => $f3, 'category_id' => (string)$access, 'sort_order' => 1]);
    ok("the item's category is saved", (int)$conn->query("SELECT category_id FROM catalogue_items WHERE id = $it")->fetchColumn() === $access);
    CatalogueItemsService::save($conn, $ctx, ['id' => $it, 'name' => "$tag Headset", 'form_id' => $f3, 'sort_order' => 1]);
    ok('...and kept when a caller does not send it', (int)$conn->query("SELECT category_id FROM catalogue_items WHERE id = $it")->fetchColumn() === $access);

    echo "\nThe portal\n";
    $user = (int)$conn->query("SELECT id FROM users WHERE is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $sid = 'zz628' . bin2hex(random_bytes(10));
    file_put_contents("$sessDir/sess_$sid", 'ss_user_id|i:' . $user . ';ss_user_name|s:2:"zz";csrf_token|s:64:"' . str_repeat('a', 64) . '";');
    $get = function () use ($base, $sid): array {
        $ch = curl_init("$base/api/self-service/get_catalogue.php");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => 'PHPSESSID=' . $sid, CURLOPT_TIMEOUT => 30]);
        return json_decode((string)curl_exec($ch), true) ?: [];
    };
    $d = $get();
    $sec = array_column($d['groups'] ?? [], 'name');
    ok('the portal catalogue comes in sections, ours among them', in_array("$tag Hardware", $sec, true) && in_array("$tag Access", $sec, true), json_encode($sec));
    $hwCards = array_values(array_filter($d['groups'] ?? [], fn($x) => $x['name'] === "$tag Hardware"))[0]['cards'] ?? [];
    ok("...the form's current version in its section", in_array($f2 ?: $f1, array_column($hwCards, 'id'), true), json_encode($hwCards));
    ok('...and the flat list is still sent, as before', is_array($d['forms'] ?? null) && count($d['forms']) > 0);
    $conn->exec("UPDATE catalogue_categories SET is_active = 0 WHERE id IN (" . implode(',', $cats) . ")");
    $d = $get();
    // TRAP (memory): never test null with ?? - it is "missing" to ??. array_key_exists.
    ok('with no category in use: no sections - the alphabetical list as before', array_key_exists('groups', $d) && $d['groups'] === null, json_encode($d));
} catch (Throwable $e) {
    ok('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($sid) @unlink("$sessDir/sess_$sid");
    if ($items) $conn->exec("DELETE FROM catalogue_items WHERE id IN (" . implode(',', $items) . ")");
    if ($forms) { $in = implode(',', $forms); $conn->exec("UPDATE forms SET parent_form_id = NULL WHERE id IN ($in)"); $conn->exec("DELETE FROM form_fields WHERE form_id IN ($in)"); $conn->exec("DELETE FROM forms WHERE id IN ($in)"); }
    if ($cats) $conn->exec("DELETE FROM catalogue_categories WHERE id IN (" . implode(',', $cats) . ")");
    $up = $conn->prepare("UPDATE catalogue_categories SET is_active = ? WHERE id = ?");
    foreach ($before as $id => $a) $up->execute([(int)$a, (int)$id]);
    ok('nothing left behind', !(int)$conn->query("SELECT COUNT(*) FROM catalogue_categories WHERE name LIKE " . $conn->quote("$tag%"))->fetchColumn()
        && !(int)$conn->query("SELECT COUNT(*) FROM forms WHERE title LIKE " . $conn->quote("$tag%"))->fetchColumn());
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
