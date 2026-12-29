<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * A catalogue item's price on its form (GH #647; includes/services/catalogue_items.php,
 * includes/form_calculated.php).
 *
 * Proves: an item can fill a number or text question with its price, which the portal shows
 * read-only and the request stores whatever was sent; a Calculated question's line "The price
 * of the catalogue item chosen" adds up the item's price (times a quantity) on the server and in
 * the browser's data; a price in another currency, or no price, leaves the total blank; opened
 * directly, the line uses the form's own catalogue price; the price field is found by its label
 * on a new version of the form; the item screen's field list offers number and text questions.
 *
 *   FREEITSM_TEST_DATABASE=<test db> FREEITSM_TEST_URL=http://localhost/<install> FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/catalogue-item-price.php
 *
 * Control: on the 7.13.0 files it stops at once - CatalogueItemsService::priceFillReady() and the
 * price fill do not exist there, nor does the 'chosen' line (FormCalc::LINE_KINDS).
 *
 * Its ZZCP forms, items, person and requests are deleted.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/i18n.php';
require_once 'includes/services/forms.php';
require_once 'includes/services/catalogue_items.php';
require_once 'includes/form_calculated.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $detail === '' ? '' : '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 400)) . "\n";
    $cond ? $pass++ : $fail++;
}

$conn = connectToDatabase();
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') { echo "Set FREEITSM_TEST_DATABASE and FREEITSM_TEST_URL.\n"; exit(1); }
if (!CatalogueItemsService::ready($conn) || !CatalogueItemsService::priceFillReady($conn)) { echo "Run Database Verification first.\n"; exit(1); }

$admin = (int)$conn->query('SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1')->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ');
$tenant = (int)getDefaultTenantId($conn);
$made = ['forms' => [], 'user' => null];
$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
$sessions = [];
$session = function (string $body) use ($sessDir, &$sessions): array {
    $sid = 'zzcp' . bin2hex(random_bytes(6)); $csrf = bin2hex(random_bytes(32));
    file_put_contents("$sessDir/sess_$sid", $body . 'csrf_token|s:64:"' . $csrf . '";');
    $sessions[] = "$sessDir/sess_$sid";
    return [$sid, $csrf];
};
$http = function (array $s, string $path, ?array $post = null) use ($url): array {
    [$sid, $csrf] = $s;
    $ch = curl_init("$url/$path");
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60];
    if ($post !== null) $o += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($post), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]];
    curl_setopt_array($ch, $o);
    $b = (string)curl_exec($ch);
    return ['code' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE), 'body' => $b, 'json' => json_decode($b, true) ?: []];
};
$fid = function (int $formId, string $label) use ($conn) { $s = $conn->prepare('SELECT id FROM form_fields WHERE form_id = ? AND label = ? AND is_deleted = 0'); $s->execute([$formId, $label]); return (int)$s->fetchColumn(); };
$answer = function (int $subId, int $fieldId) use ($conn) { $s = $conn->prepare('SELECT field_value FROM form_submission_data WHERE submission_id = ? AND field_id = ?'); $s->execute([$subId, $fieldId]); $v = $s->fetchColumn(); return $v === false ? null : $v; };

try {
    // A shared form: what, a unit price, a quantity, a reason, and a total = the chosen item's price x quantity.
    $form = (int)FormsService::saveForm($conn, $ctx, ['title' => 'ZZCP Hardware request', 'is_portal_visible' => 1, 'fields' => [
        ['field_type' => 'text', 'label' => 'What do you need?'],
        ['field_type' => 'number', 'label' => 'Unit price'],
        ['field_type' => 'number', 'label' => 'Quantity'],
        ['field_type' => 'textarea', 'label' => 'Why'],
        ['field_type' => 'calculated', 'label' => 'Total', 'config' => ['calc_lines' => [['kind' => 'chosen', 'times' => 'idx:2']], 'calc_currency' => 'GBP']],
    ]])['id'];
    $made['forms'][] = $form;
    $conn->prepare('INSERT INTO users (email, display_name, is_active, tenant_id) VALUES (?, ?, 1, ?)')->execute(['zzcp.person@example.invalid', 'ZZCP person', $tenant]);
    $made['user'] = (int)$conn->lastInsertId();
    $sP = $session('ss_user_id|i:' . $made['user'] . ';ss_user_name|s:2:"zz";');
    $sA = $session('analyst_id|i:' . $admin . ';analyst_name|s:2:"zz";is_admin|i:1;');

    echo "\nA Calculated line for the chosen item's price\n";
    $total = $conn->query("SELECT config FROM form_fields WHERE form_id = $form AND label = 'Total' AND is_deleted = 0")->fetchColumn();
    $cfg = json_decode((string)$total, true) ?: [];
    ok('the form saves with a "chosen" line times Quantity', ($cfg['calc_lines'][0]['kind'] ?? '') === 'chosen' && (int)($cfg['calc_lines'][0]['times'] ?? 0) === $fid($form, 'Quantity'), $cfg);
    $tField = ['field_type' => 'calculated', 'config' => $cfg];
    $qId = $fid($form, 'Quantity');
    ok('worked out from the chosen price', FormCalc::compute($conn, $tField, [], [$qId => '3'], ['price' => '10.25', 'currency' => 'GBP']) === '30.75');
    ok('blank when the price is not known', FormCalc::compute($conn, $tField, [], [$qId => '3'], null) === null);
    ok('blank when the item has no price', FormCalc::compute($conn, $tField, [], [$qId => '3'], ['price' => null, 'currency' => 'GBP']) === null);
    ok('blank when the price is in another currency (never converted)', FormCalc::compute($conn, $tField, [], [$qId => '3'], ['price' => '10', 'currency' => 'EUR']) === null);

    echo "\nManaging items\n";
    $err = function (array $in) use ($conn, $ctx) { try { CatalogueItemsService::save($conn, $ctx, $in); return null; } catch (ServiceError $e) { return $e->getMessage(); } };
    ok('a price field must be on the form', str_contains((string)$err(['name' => 'ZZCP x', 'form_id' => $form, 'fill_price_field_label' => 'Nope']), 'Nope'));
    ok('and a number or text question (not a paragraph)', str_contains((string)$err(['name' => 'ZZCP x', 'form_id' => $form, 'fill_price_field_label' => 'Why']), 'Why'));
    $monitor = CatalogueItemsService::save($conn, $ctx, ['name' => 'ZZCP 27-inch monitor', 'form_id' => $form, 'price' => '189.5', 'currency' => 'GBP',
        'fill_field_label' => 'What do you need?', 'fill_price_field_label' => 'unit price']);
    $euro = CatalogueItemsService::save($conn, $ctx, ['name' => 'ZZCP Euro laptop', 'form_id' => $form, 'price' => '2400', 'currency' => 'EUR', 'fill_price_field_label' => 'Unit price']);
    $free = CatalogueItemsService::save($conn, $ctx, ['name' => 'ZZCP Mouse mat', 'form_id' => $form, 'fill_price_field_label' => 'Unit price']);
    $row = array_values(array_filter(CatalogueItemsService::listForScreen($conn), fn($x) => $x['id'] === $monitor))[0] ?? [];
    ok('the item keeps its price field', ($row['fill_price_field_label'] ?? '') === 'unit price' && ($row['fill_price_field_found'] ?? false) === true, $row);
    $kept = CatalogueItemsService::save($conn, $ctx, ['id' => $monitor, 'name' => 'ZZCP 27-inch monitor', 'form_id' => $form, 'price' => '189.5', 'currency' => 'GBP', 'fill_field_label' => 'What do you need?']);
    $still = $conn->query('SELECT fill_price_field_label FROM catalogue_items WHERE id = ' . (int)$monitor)->fetchColumn();
    ok('a save that does not send it leaves it alone', $still === 'unit price', $still);
    $fl = $http($sA, 'api/forms/catalogue_items.php?action=fields&form_id=' . $form)['json'];
    ok('the item screen offers the number and text questions for the price', ($fl['price_ready'] ?? false) === true
        && in_array('Unit price', $fl['price_fields'] ?? [], true) && in_array('What do you need?', $fl['price_fields'] ?? [], true) && !in_array('Why', $fl['price_fields'] ?? [], true), $fl);

    echo "\nOpening an item on the portal\n";
    $o = $http($sP, 'api/self-service/get_catalogue_form.php?item=' . $monitor);
    $f = $o['json']['form'] ?? [];
    $upId = $fid($form, 'Unit price');
    ok('the price question is locked to the item\'s price', ($f['locked'][(string)$upId] ?? null) === '189.50', $f['locked'] ?? $o['body']);
    ok('beside the name question, as before', ($f['locked'][(string)$fid($form, 'What do you need?')] ?? '') === 'ZZCP 27-inch monitor');
    $calc = array_values(array_filter($f['fields'] ?? [], fn($x) => $x['field_type'] === 'calculated'))[0] ?? [];
    ok('the browser is given the chosen price for the live total', ($calc['calc_chosen']['price'] ?? null) === '189.50' && ($calc['calc_chosen']['currency'] ?? '') === 'GBP', $calc['calc_chosen'] ?? null);

    echo "\nRequesting it\n";
    $whyId = $fid($form, 'Why'); $totId = $fid($form, 'Total');
    $r = $http($sP, 'api/self-service/submit_catalogue_form.php', ['form_id' => $form, 'item_id' => $monitor,
        'data' => [$upId => '1', $qId => '3', $whyId => 'ZZCP desk', $totId => '1']]);
    $sub = (int)($r['json']['submission_id'] ?? 0);
    ok('the request is made', $sub > 0, $r['body']);
    ok('the price question holds the item\'s price, whatever was sent', $answer($sub, $upId) === '189.50', $answer($sub, $upId));
    ok('and the total is the item\'s price x 3, worked out by the server', $answer($sub, $totId) === '568.50', $answer($sub, $totId));
    $r = $http($sP, 'api/self-service/submit_catalogue_form.php', ['form_id' => $form, 'item_id' => $euro, 'data' => [$qId => '2', $whyId => 'x']]);
    $sub2 = (int)($r['json']['submission_id'] ?? 0);
    ok('an item priced in another currency leaves the total blank', $sub2 > 0 && in_array($answer($sub2, $totId), [null, ''], true), $r['body']);
    ok('and still fills its price in', $answer($sub2, $upId) === '2400.00', $answer($sub2, $upId));
    $r = $http($sP, 'api/self-service/submit_catalogue_form.php', ['form_id' => $form, 'item_id' => $free, 'data' => [$qId => '2', $upId => '99', $whyId => 'x']]);
    $sub3 = (int)($r['json']['submission_id'] ?? 0);
    ok('an item with no price: an empty price field and a blank total', $sub3 > 0 && in_array($answer($sub3, $upId), [null, ''], true) && in_array($answer($sub3, $totId), [null, ''], true), [$answer($sub3, $upId), $answer($sub3, $totId)]);

    echo "\nOpened directly\n";
    $conn->prepare("UPDATE forms SET catalogue_price = '50.00', catalogue_currency = 'GBP' WHERE id = ?")->execute([$form]);
    $g = $http($sA, 'api/forms/get_form.php?id=' . $form)['json'];
    $gc = array_values(array_filter($g['form']['fields'] ?? $g['fields'] ?? [], fn($x) => $x['field_type'] === 'calculated'))[0] ?? [];
    ok('the line uses the form\'s own catalogue price', ($gc['calc_chosen']['price'] ?? null) === '50.00', $gc['calc_chosen'] ?? $g);
    ok('and the server agrees', FormCalc::compute($conn, $tField, [], [$qId => '2'], FormCalc::chosenPrice($conn, $form, null)) === '100.00');

    echo "\nA new version of the form\n";
    $v2 = (int)FormsService::createVersion($conn, $ctx, $form)['id'];
    $made['forms'][] = $v2;
    $o2 = $http($sP, 'api/self-service/get_catalogue_form.php?item=' . $monitor);
    ok('the price question is found by its label on the new version', (int)($o2['json']['form']['id'] ?? 0) === $v2 && ($o2['json']['form']['locked'][(string)$fid($v2, 'Unit price')] ?? null) === '189.50', $o2['body']);
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($made['forms'] as $f) {
        foreach ($conn->query('SELECT ticket_id FROM form_submissions WHERE form_id = ' . (int)$f . ' AND ticket_id IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN) as $tid) {
            foreach (['emails', 'ticket_audit'] as $tb) { try { $conn->prepare("DELETE FROM $tb WHERE ticket_id = ?")->execute([$tid]); } catch (Throwable $e) {} }
            $conn->prepare('UPDATE form_submissions SET ticket_id = NULL WHERE ticket_id = ?')->execute([$tid]);
            try { $conn->prepare('DELETE FROM tickets WHERE id = ?')->execute([$tid]); } catch (Throwable $e) {}
        }
        $conn->prepare('DELETE sd FROM form_submission_data sd JOIN form_submissions s ON s.id = sd.submission_id WHERE s.form_id = ?')->execute([$f]);
        $conn->prepare('DELETE FROM form_submissions WHERE form_id = ?')->execute([$f]);
    }
    $conn->exec("DELETE ia FROM catalogue_item_audiences ia JOIN catalogue_items ci ON ci.id = ia.item_id WHERE ci.name LIKE 'ZZCP%'");
    $conn->exec("DELETE FROM catalogue_items WHERE name LIKE 'ZZCP%'");
    foreach (array_reverse($made['forms']) as $f) {
        $conn->prepare('DELETE FROM form_fields WHERE form_id = ?')->execute([$f]);
        try { $conn->prepare('DELETE FROM form_audiences WHERE form_id = ?')->execute([$f]); } catch (Throwable $e) {}
        try { $conn->prepare('DELETE FROM forms WHERE id = ?')->execute([$f]); } catch (Throwable $e) {}
    }
    if ($made['user']) $conn->prepare('DELETE FROM users WHERE id = ?')->execute([$made['user']]);
    foreach ($sessions as $s) @unlink($s);
    $left = (int)$conn->query("SELECT (SELECT COUNT(*) FROM catalogue_items WHERE name LIKE 'ZZCP%') + (SELECT COUNT(*) FROM forms WHERE title LIKE 'ZZCP%') + (SELECT COUNT(*) FROM users WHERE email = 'zzcp.person@example.invalid')")->fetchColumn();
    ok('nothing left behind', $left === 0, $left);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
