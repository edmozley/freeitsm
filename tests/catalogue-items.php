<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Catalogue items sharing a form (#598 stage 1; includes/services/catalogue_items.php).
 *
 * Proves: an item is a card of its own and its form stops being one (unless "show the form
 * itself too"); an item opens its form under its own name and price with the chosen field
 * locked to its name; the request records the item, its name and price, and the locked field
 * cannot be changed by the sender; who may request an item - its groups narrow the form's
 * audience - holds for the list, opening it, its picture and the submit; a switched-off item
 * or form is not offered; a new version of the form is followed, the field matched by label;
 * the ticket a request raises is named after the item; managing items needs "Design forms".
 *
 *   FREEITSM_TEST_DATABASE=<test db> FREEITSM_TEST_URL=http://localhost/<install> FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/catalogue-items.php
 *
 * Its ZZCI forms, items, people, group, requests and tickets are deleted.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/i18n.php';
require_once 'includes/services/forms.php';
require_once 'includes/services/catalogue_items.php';
require_once 'includes/catalogue_approvals.php';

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
if (!CatalogueItemsService::ready($conn)) { echo "Run Database Verification first.\n"; exit(1); }

$admin = (int)$conn->query('SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1')->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ');
$tenant = (int)getDefaultTenantId($conn);
$made = ['forms' => [], 'users' => [], 'group' => null, 'items' => []];
$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
$sessions = [];
$portal = function (int $uid) use ($sessDir, &$sessions): array {
    $sid = 'zzci' . bin2hex(random_bytes(6)); $csrf = bin2hex(random_bytes(32));
    file_put_contents("$sessDir/sess_$sid", 'ss_user_id|i:' . $uid . ';ss_user_name|s:2:"zz";csrf_token|s:64:"' . $csrf . '";');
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
$cards = fn(array $r) => $r['json']['forms'] ?? [];
$hasItem = fn(array $r, int $id) => (bool)array_filter($cards($r), fn($c) => (int)($c['item_id'] ?? 0) === $id);
$hasForm = fn(array $r, int $fid) => (bool)array_filter($cards($r), fn($c) => empty($c['item_id']) && (int)$c['id'] === $fid);
$fid = function (int $formId, string $label) use ($conn) { $s = $conn->prepare('SELECT id FROM form_fields WHERE form_id = ? AND label = ? AND is_deleted = 0'); $s->execute([$formId, $label]); return (int)$s->fetchColumn(); };

try {
    // A ZZ hardware form, offered on the portal, and two portal people - one in a ZZ group.
    $form = (int)FormsService::saveForm($conn, $ctx, ['title' => 'ZZCI Hardware request', 'is_portal_visible' => 1, 'fields' => [
        ['field_type' => 'text', 'label' => 'What do you need?'],
        ['field_type' => 'textarea', 'label' => 'Why'],
    ]])['id'];
    $made['forms'][] = $form;
    foreach (['in', 'out'] as $n) {
        $conn->prepare('INSERT INTO users (email, display_name, is_active, tenant_id) VALUES (?, ?, 1, ?)')->execute(["zzci.$n@example.invalid", "ZZCI $n", $tenant]);
        $made['users'][$n] = (int)$conn->lastInsertId();
    }
    $conn->prepare("INSERT INTO knowledge_user_groups (name, is_active) VALUES ('ZZCI Finance', 1)")->execute();
    $made['group'] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO knowledge_user_group_members (group_id, member_type, member_id) VALUES (?, 'user', ?)")->execute([$made['group'], $made['users']['in']]);
    $sIn = $portal($made['users']['in']); $sOut = $portal($made['users']['out']);

    echo "\nBefore any item\n";
    ok('the form is its own card, as always', $hasForm($http($sIn, 'api/self-service/get_catalogue.php'), $form));

    echo "\nManaging items\n";
    $plain = (int)$conn->query("SELECT a.id FROM analysts a WHERE a.is_active = 1 AND a.is_admin = 0 ORDER BY a.id LIMIT 1")->fetchColumn();
    $refused = null;
    try { CatalogueItemsService::save($conn, new ActorContext($plain ?: 999999, null, 'ui', 'en', 'ZZ'), ['name' => 'ZZCI permission check', 'form_id' => $form]); } catch (ServiceError $e) { $refused = $e->getMessage(); }
    ok('managing items needs "Design forms" (an analyst without it is refused)', $plain === 0 || ($refused !== null && str_contains((string)$refused, 'Design forms')) || analystMayAct($conn, $plain, Cap::FORMS_DESIGN), $refused);
    $err = function (array $in) use ($conn, $ctx) { try { CatalogueItemsService::save($conn, $ctx, $in); return null; } catch (ServiceError $e) { return $e->getMessage(); } };
    ok('an item needs a name', (string)$err(['name' => ' ', 'form_id' => $form]) !== '');
    ok('a fill field must be a text question on the form', str_contains((string)$err(['name' => 'ZZCI x', 'form_id' => $form, 'fill_field_label' => 'Nope']), 'Nope'));
    ok('an unknown group is refused', str_contains((string)$err(['name' => 'ZZCI x', 'form_id' => $form, 'groups' => [99999999]]), 'Unknown group'));

    $monitor = CatalogueItemsService::save($conn, $ctx, ['name' => 'ZZCI 27-inch monitor', 'form_id' => $form, 'summary' => 'For the desk',
        'price' => '189.5', 'currency' => 'GBP', 'fill_field_label' => 'what do you need?', 'sort_order' => 1]);
    $laptop = CatalogueItemsService::save($conn, $ctx, ['name' => 'ZZCI High-end laptop', 'form_id' => $form, 'price' => '2400',
        'groups' => [$made['group']]]);
    $made['items'] = [$monitor, $laptop];

    echo "\nThe portal catalogue\n";
    $in = $http($sIn, 'api/self-service/get_catalogue.php');
    $out = $http($sOut, 'api/self-service/get_catalogue.php');
    ok('an item is a card of its own', $hasItem($in, $monitor) && $hasItem($out, $monitor), $in['body']);
    ok('and its form stops being one', !$hasForm($in, $form));
    ok('an item narrowed to a group is offered to its members', $hasItem($in, $laptop));
    ok('and not to anyone else', !$hasItem($out, $laptop));
    CatalogueItemsService::save($conn, $ctx, ['id' => $laptop, 'name' => 'ZZCI High-end laptop', 'form_id' => $form, 'price' => '2400', 'groups' => [$made['group']], 'is_active' => 0]);
    ok('a switched-off item is not offered', !$hasItem($http($sIn, 'api/self-service/get_catalogue.php'), $laptop));
    CatalogueItemsService::save($conn, $ctx, ['id' => $laptop, 'name' => 'ZZCI High-end laptop', 'form_id' => $form, 'price' => '2400', 'groups' => [$made['group']], 'is_active' => 1]);
    $conn->prepare('UPDATE forms SET catalogue_show_with_items = 1 WHERE id = ?')->execute([$form]);
    ok('"show the form itself too" puts the form back beside its items', $hasForm($http($sIn, 'api/self-service/get_catalogue.php'), $form));
    $conn->prepare('UPDATE forms SET catalogue_show_with_items = 0 WHERE id = ?')->execute([$form]);

    echo "\nOpening an item\n";
    $o = $http($sIn, 'api/self-service/get_catalogue_form.php?item=' . $monitor);
    $f = $o['json']['form'] ?? [];
    $whatId = $fid($form, 'What do you need?');
    ok('it opens its form under the item\'s name', ($o['json']['success'] ?? false) && ($f['title'] ?? '') === 'ZZCI 27-inch monitor' && (int)$f['id'] === $form, $o['body']);
    ok('with the item\'s price and line', str_contains((string)($f['price_label'] ?? ''), '189.50') && ($f['description'] ?? '') === 'For the desk', $f['price_label'] ?? '');
    ok('and the chosen question locked to the item\'s name', ($f['locked'][(string)$whatId] ?? '') === 'ZZCI 27-inch monitor', $f['locked'] ?? null);
    ok('an item not for this person cannot be opened by its address', ($http($sOut, 'api/self-service/get_catalogue_form.php?item=' . $laptop)['json']['success'] ?? true) === false);

    echo "\nRequesting it\n";
    $r = $http($sIn, 'api/self-service/submit_catalogue_form.php', ['form_id' => $form, 'item_id' => $monitor,
        'data' => [$whatId => 'A Ferrari', $fid($form, 'Why') => 'ZZCI new starter']]);
    $sub = $conn->query('SELECT * FROM form_submissions WHERE id = ' . (int)($r['json']['submission_id'] ?? 0))->fetch(PDO::FETCH_ASSOC) ?: [];
    ok('the request is made', !empty($sub), $r['body']);
    ok('it records the item and its name', (int)($sub['catalogue_item_id'] ?? 0) === $monitor && ($sub['catalogue_item_name'] ?? '') === 'ZZCI 27-inch monitor', $sub);
    ok('and the item\'s price, not the form\'s', ($sub['catalogue_price'] ?? '') === '189.50' && ($sub['catalogue_currency'] ?? '') === 'GBP', $sub);
    $v = $conn->query('SELECT field_value FROM form_submission_data WHERE submission_id = ' . (int)$sub['id'] . ' AND field_id = ' . $whatId)->fetchColumn();
    ok('the locked question holds the item\'s name, whatever was sent', $v === 'ZZCI 27-inch monitor', $v);
    // The lists people read name the request by its item; a request with no item keeps the form's title.
    $nm = $conn->query('SELECT ' . CatalogueItemsService::requestTitleSql($conn) . ' FROM form_submissions s JOIN forms f ON f.id = s.form_id WHERE s.id = ' . (int)$sub['id'])->fetchColumn();
    ok('approvals and Your requests name it by the item', $nm === 'ZZCI 27-inch monitor', $nm);
    $sidA = 'zzci' . bin2hex(random_bytes(6));
    file_put_contents("$sessDir/sess_$sidA", 'analyst_id|i:' . $admin . ';analyst_name|s:2:"zz";is_admin|i:1;csrf_token|s:64:"' . str_repeat('a', 64) . '";');
    $sessions[] = "$sessDir/sess_$sidA";
    $subs = $http([$sidA, str_repeat('a', 64)], 'api/forms/get_submissions.php?form_id=' . $form)['json']['submissions'] ?? [];
    $row = array_values(array_filter($subs, fn($x) => (int)$x['id'] === (int)$sub['id']))[0] ?? [];
    ok('Forms -> Submissions shows the item', ($row['catalogue_item_name'] ?? '') === 'ZZCI 27-inch monitor', $row);
    $r2 = $http($sOut, 'api/self-service/submit_catalogue_form.php', ['form_id' => $form, 'item_id' => $laptop, 'data' => []]);
    ok('someone outside an item\'s groups cannot request it', ($r2['json']['success'] ?? true) === false, $r2['body']);
    $r3 = $http($sIn, 'api/self-service/submit_catalogue_form.php', ['form_id' => $made['forms'][0] + 0, 'item_id' => 99999999, 'data' => []]);
    ok('an item that does not exist is refused', ($r3['json']['success'] ?? true) === false);

    // Through an item the form need not be offered on its own.
    $conn->prepare('UPDATE forms SET is_portal_visible = 0 WHERE id = ?')->execute([$form]);
    $r4 = $http($sIn, 'api/self-service/submit_catalogue_form.php', ['form_id' => $form, 'item_id' => $monitor, 'data' => [$fid($form, 'Why') => 'x']]);
    ok('an item offers its form even when the form is not offered by itself', ($r4['json']['success'] ?? false) === true, $r4['body']);
    $r5 = $http($sIn, 'api/self-service/submit_catalogue_form.php', ['form_id' => $form, 'data' => []]);
    ok('but the form alone still is not', ($r5['json']['success'] ?? true) === false);
    $conn->prepare('UPDATE forms SET is_active = 0 WHERE id = ?')->execute([$form]);
    ok('a switched-off form takes its items with it', !$hasItem($http($sIn, 'api/self-service/get_catalogue.php'), $monitor));
    $conn->prepare('UPDATE forms SET is_active = 1, is_portal_visible = 1 WHERE id = ?')->execute([$form]);

    echo "\nA new version of the form\n";
    $v2 = (int)FormsService::createVersion($conn, $ctx, $form)['id'];
    $made['forms'][] = $v2;
    ok('the item follows the form to its current version', CatalogueItemsService::leafFormId($conn, $form) === $v2);
    $o2 = $http($sIn, 'api/self-service/get_catalogue_form.php?item=' . $monitor);
    ok('and the locked question is found by its label on the new version', (int)($o2['json']['form']['id'] ?? 0) === $v2 && isset($o2['json']['form']['locked'][(string)$fid($v2, 'What do you need?')]), $o2['body']);

    echo "\nThe ticket\n";
    $sub['form_title'] = 'ZZCI Hardware request';
    [$ticketId] = catalogueCreateTicketFromSubmission($conn, $sub);
    $subject = $conn->query('SELECT subject FROM tickets WHERE id = ' . (int)$ticketId)->fetchColumn();
    ok('the ticket a request raises is named after the item', $subject === 'ZZCI 27-inch monitor', $subject);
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
    if (!empty($ticketId)) {
        foreach (['emails', 'ticket_audit'] as $tb) { try { $conn->prepare("DELETE FROM $tb WHERE ticket_id = ?")->execute([$ticketId]); } catch (Throwable $e) {} }
        try { $conn->prepare('DELETE FROM tickets WHERE id = ?')->execute([$ticketId]); } catch (Throwable $e) {}
    }
    $conn->exec("DELETE FROM catalogue_items WHERE name LIKE 'ZZCI%'");
    foreach (array_reverse($made['forms']) as $f) {
        $conn->prepare('DELETE FROM form_fields WHERE form_id = ?')->execute([$f]);
        try { $conn->prepare('DELETE FROM form_audiences WHERE form_id = ?')->execute([$f]); } catch (Throwable $e) {}
        try { $conn->prepare('DELETE FROM forms WHERE id = ?')->execute([$f]); } catch (Throwable $e) {}
    }
    if ($made['group']) {
        $conn->prepare('DELETE FROM knowledge_user_group_members WHERE group_id = ?')->execute([$made['group']]);
        $conn->prepare('DELETE FROM knowledge_user_groups WHERE id = ?')->execute([$made['group']]);
    }
    foreach ($made['users'] as $uid) $conn->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
    foreach ($sessions as $s) @unlink($s);
    $left = (int)$conn->query("SELECT (SELECT COUNT(*) FROM catalogue_items WHERE name LIKE 'ZZCI%') + (SELECT COUNT(*) FROM forms WHERE title LIKE 'ZZCI%')")->fetchColumn();
    ok('nothing left behind', $left === 0, $left);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
