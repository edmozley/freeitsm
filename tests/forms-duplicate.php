<?php
/* 🔴 NEVER OVER THE WEB. A test writes to the real tables - see tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #597: duplicating a form - FormsService::duplicateForm(), and that the copy it
 * shares with createVersion() still makes versions as before.
 *
 * A ZZDUP form with three questions (one shown only when another is answered), a layout,
 * an audience, a collection, published in the catalogue and with an approver, is
 * duplicated: the copy is its own form (version 1, no parent), not in the catalogue, in
 * no collection, with the same questions, its condition pointing at ITS OWN question, the
 * layout remapped, the audience and approval kept and no submissions; the original is
 * untouched. Then a new version of the original still keeps its catalogue place and
 * collection. Everything named ZZDUP is removed at the end.
 *
 * Run:  FREEITSM_TEST_DATABASE=<throwaway db> [FREEITSM_TEST_URL=<test install>] php tests/forms-duplicate.php
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/forms.php';

$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $label\n"; } else { $fail++; echo "  FAIL  $label" . ($detail !== '' ? " - $detail" : '') . "\n"; }
}

$conn = connectToDatabase();
echo "\nDuplicating a form (#597)\n" . str_repeat('=', 78) . "\n";
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZDUP');
$forms = []; $coll = null;
$form = fn(int $id) => $conn->query("SELECT * FROM forms WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
$fields = fn(int $id) => $conn->query("SELECT id, label, config FROM form_fields WHERE form_id = $id AND is_deleted = 0 ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC);

try {
    $hasColl = FormsService::collectionsAvailable($conn);
    if ($hasColl) {
        $conn->prepare("INSERT INTO form_collections (name, created_by) VALUES ('ZZDUP collection', ?)")->execute([$admin]);
        $coll = (int)$conn->lastInsertId();
    }
    $conn->prepare("INSERT INTO forms (title, description, is_active, is_portal_visible, requires_approval, approver_id, created_by, version_number"
        . ($hasColl ? ', collection_id' : '') . ") VALUES ('ZZDUP Laptop request', 'ZZ', 1, 1, 1, ?, ?, 3" . ($hasColl ? ', ?' : '') . ")")
        ->execute(array_merge([$admin, $admin], $hasColl ? [$coll] : []));
    $src = (int)$conn->lastInsertId();
    $forms[] = $src;
    $ins = $conn->prepare("INSERT INTO form_fields (form_id, field_type, label, options, is_required, sort_order, config) VALUES (?, ?, ?, ?, ?, ?, ?)");
    $ins->execute([$src, 'dropdown', 'ZZDUP Type', json_encode(['Laptop', 'Desktop']), 1, 0, null]);
    $q1 = (int)$conn->lastInsertId();
    $ins->execute([$src, 'text', 'ZZDUP Model', null, 0, 1, json_encode(['visible_if' => ['match' => 'all', 'rules' => [['field' => $q1, 'op' => 'equals', 'value' => 'Laptop']]]])]);
    $q2 = (int)$conn->lastInsertId();
    $ins->execute([$src, 'textarea', 'ZZDUP Why', null, 0, 2, null]);
    $q3 = (int)$conn->lastInsertId();
    if (FormsService::layoutAvailable($conn)) {
        $conn->prepare("UPDATE forms SET layout = ? WHERE id = ?")->execute([json_encode(['rows' => [['cells' => [['field' => $q1], ['field' => $q2]]], ['cells' => [['field' => $q3]]]]]), $src]);
    }
    if (FormsService::audiencesAvailable($conn)) {
        $conn->prepare("INSERT INTO form_audiences (form_id, principal_type, principal_id) VALUES (?, 'user_group', 999001)")->execute([$src]);
    }
    $before = $form($src);

    $res = FormsService::duplicateForm($conn, $ctx, $src, 'ZZDUP Copy of the laptop request');
    $copy = (int)$res['id'];
    $forms[] = $copy;
    $c = $form($copy);
    echo "\nThe copy:\n";
    check('a new form with the title asked for', $copy !== $src && $c['title'] === 'ZZDUP Copy of the laptop request');
    check('its own chain: version 1, no parent', (int)$c['version_number'] === 1 && $c['parent_form_id'] === null);
    check('not in the catalogue until someone publishes it', (int)$c['is_portal_visible'] === 0);
    if ($hasColl) check('in no collection', $c['collection_id'] === null);
    check('approval kept', (int)$c['requires_approval'] === 1 && (int)$c['approver_id'] === $admin);
    $cf = $fields($copy);
    check('the same three questions, in order', array_column($cf, 'label') === ['ZZDUP Type', 'ZZDUP Model', 'ZZDUP Why']);
    check('...each a new question, not the original\'s', !array_intersect(array_map('intval', array_column($cf, 'id')), [$q1, $q2, $q3]));
    $rule = json_decode((string)$cf[1]['config'], true)['visible_if']['rules'][0]['field'] ?? null;
    check('the condition points at the copy\'s own question', (int)$rule === (int)$cf[0]['id'], "rule=$rule");
    if (FormsService::layoutAvailable($conn)) {
        check('the layout points at the copy\'s questions', strpos((string)$c['layout'], '"field":' . (int)$cf[0]['id']) !== false && strpos((string)$c['layout'], '"field":' . $q1 . '}') === false, (string)$c['layout']);
    }
    if (FormsService::audiencesAvailable($conn)) {
        check('the audience comes too (no audience would mean everyone)', (int)$conn->query("SELECT COUNT(*) FROM form_audiences WHERE form_id = $copy AND principal_id = 999001")->fetchColumn() === 1);
    }
    check('no submissions', (int)$conn->query("SELECT COUNT(*) FROM form_submissions WHERE form_id = $copy")->fetchColumn() === 0);
    echo "\nThe original:\n";
    $after = $form($src);
    check('untouched', $after['title'] === $before['title'] && (int)$after['is_portal_visible'] === 1 && $after['modified_date'] === $before['modified_date'] && count($fields($src)) === 3);
    check('no title given: "Copy of" the original', ($d = FormsService::duplicateForm($conn, $ctx, $src)) && ($forms[] = $d['id']) && $d['title'] === 'Copy of ZZDUP Laptop request');

    echo "\nA new version still works as before (shared copy):\n";
    $v = FormsService::createVersion($conn, $ctx, $src);
    $forms[] = (int)$v['id'];
    $vr = $form((int)$v['id']);
    check('version 4 of the same chain', (int)$v['version_number'] === 4 && (int)$vr['parent_form_id'] === $src && $vr['title'] === 'ZZDUP Laptop request');
    check('stays in the catalogue', (int)$vr['is_portal_visible'] === 1);
    if ($hasColl) check('stays in its collection', (int)$vr['collection_id'] === $coll);

    $base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
    if ($base !== '') {
        echo "\nThe endpoint:\n";
        $sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp'), '/');
        $sid = 'zzdup' . bin2hex(random_bytes(6)); $tok = bin2hex(random_bytes(32));
        file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:5:"ZZDUP";is_admin|i:1;csrf_token|s:64:"' . $tok . '";');
        $ch = curl_init("$base/api/forms/duplicate_form.php");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_POST => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ['X-CSRF-Token: ' . $tok, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['form_id' => $src, 'title' => 'ZZDUP From the endpoint'])]);
        $r = json_decode((string)curl_exec($ch), true) ?: [];
        @unlink("$sessDir/sess_$sid");
        if (!empty($r['id'])) $forms[] = (int)$r['id'];
        check('POST form_id gives the new form', !empty($r['success']) && $r['title'] === 'ZZDUP From the endpoint' && count($fields((int)($r['id'] ?? 0))) === 3, json_encode($r));
    }
} finally {
    foreach (array_reverse(array_unique($forms)) as $fid) {
        foreach (['form_audiences', 'form_fields'] as $tb) { try { $conn->prepare("DELETE FROM $tb WHERE form_id = ?")->execute([$fid]); } catch (Throwable $e) {} }
        try { $conn->prepare("UPDATE forms SET parent_form_id = NULL WHERE parent_form_id = ?")->execute([$fid]); } catch (Throwable $e) {}
    }
    foreach (array_reverse(array_unique($forms)) as $fid) { try { $conn->prepare("DELETE FROM forms WHERE id = ?")->execute([$fid]); } catch (Throwable $e) { echo "  note: form $fid: " . $e->getMessage() . "\n"; } }
    if ($coll) $conn->prepare("DELETE FROM form_collections WHERE id = ?")->execute([$coll]);
    $left = (int)$conn->query("SELECT COUNT(*) FROM forms WHERE title LIKE 'ZZDUP%' OR title LIKE 'Copy of ZZDUP%'")->fetchColumn();
    check('nothing left behind', $left === 0, "$left form(s)");
}
echo "\n" . str_repeat('-', 78) . "\n$pass passed, $fail failed\n\n";
exit($fail ? 1 : 0);
