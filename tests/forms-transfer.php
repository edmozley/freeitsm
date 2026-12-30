<?php
/* 🔴 NEVER OVER THE WEB. A test writes to the real tables - see tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #672: a form exported to a file and imported again - FormsService::exportForm(),
 * importForm() and includes/form_transfer.php.
 *
 * A ZZXFER form is built through saveForm() (so it is a form the builder could have made):
 * a section, a choice, a question shown only when the choice is "Team member", a dropdown
 * with amounts, a calculated total over it, a table, a picture, a People lookup with
 * portal groups, a layout, an approver and an audience. It is exported, and the file is
 * checked to hold no database id and to list what it left out. Then imported: a new form,
 * not in the catalogue, every condition / total / layout cell pointing at ITS OWN
 * questions, the picture stored again under the new form with the same bytes, and the
 * portal groups, approver and audience NOT carried. Then the refusals: not a form, a newer
 * format, a condition that names an id. Everything named ZZXFER is removed at the end.
 *
 * Run:  FREEITSM_TEST_DATABASE=<throwaway db> [FREEITSM_TEST_URL=<test install>] php tests/forms-transfer.php
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/uploads.php';
require_once __DIR__ . '/../includes/services/forms.php';

$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $label\n"; } else { $fail++; echo "  FAIL  $label" . ($detail !== '' ? " - $detail" : '') . "\n"; }
}
/** The ServiceError code a call throws, or '' when it does not throw. */
function refusal(callable $fn): string {
    try { $fn(); return ''; } catch (ServiceError $e) { return $e->getMessage(); }
}

$conn = connectToDatabase();
echo "\nExporting and importing a form (#672)\n" . str_repeat('=', 78) . "\n";
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZXFER');
$forms = [];
$fields = fn(int $id) => $conn->query("SELECT id, field_type, label, config FROM form_fields WHERE form_id = $id AND is_deleted = 0 ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC);
$cfg = fn(array $f) => json_decode((string)$f['config'], true) ?: [];

try {
    // ---- The source form, through the builder's own save.
    $vif = fn(string $idx, string $val) => ['visible_if' => ['match' => 'all', 'rules' => [['field' => $idx, 'op' => 'equals', 'value' => $val]]]];
    $res = FormsService::saveForm($conn, $ctx, [
        'title' => 'ZZXFER Equipment request', 'description' => 'ZZ',
        'requires_approval' => 1, 'approver_id' => $admin,
        'fields' => [
            ['field_type' => 'section',  'label' => 'ZZXFER Who'],                                                        // 0
            ['field_type' => 'radio',    'label' => 'ZZXFER For whom', 'options' => ['Myself', 'Team member'], 'is_required' => 1], // 1
            ['field_type' => 'text',     'label' => 'ZZXFER Team member name', 'config' => $vif('idx:1', 'Team member')], // 2
            ['field_type' => 'dropdown', 'label' => 'ZZXFER Item', 'options' => ['Mouse', 'Screen'],
             'config' => ['option_values' => ['Mouse' => '10', 'Screen' => '150']]],                                     // 3
            ['field_type' => 'number',   'label' => 'ZZXFER How many'],                                                   // 4
            ['field_type' => 'calculated', 'label' => 'ZZXFER Total',
             'config' => ['calc_lines' => [['kind' => 'option', 'field' => 'idx:3', 'times' => 'idx:4']], 'calc_currency' => 'GBP']], // 5
            ['field_type' => 'grid',     'label' => 'ZZXFER Extras',
             'config' => ['columns' => [['id' => 1, 'label' => 'Thing', 'type' => 'text'], ['id' => 2, 'label' => 'Gone', 'type' => 'text', 'deleted' => true]], 'next_column_id' => 3]], // 6
            ['field_type' => 'image',    'label' => 'ZZXFER Picture'],                                                     // 7
            ['field_type' => 'lookup',   'label' => 'ZZXFER Manager', 'config' => ['lookup_source' => 'user', 'portal_groups' => [999001]]], // 8
        ],
    ]);
    $src = (int)$res['id'];
    $forms[] = $src;
    $sf = $fields($src);
    check('the source form was saved with 9 questions', count($sf) === 9, (string)count($sf));

    // A picture for the image block, stored the way upload_image.php stores one.
    $im = imagecreatetruecolor(4, 3);
    imagefilledrectangle($im, 0, 0, 3, 2, imagecolorallocate($im, 200, 40, 40));
    ob_start(); imagepng($im); $png = ob_get_clean();
    $st = uploadStoreBytes($png, 'zz-logo.png', fileStorePath('form-images', (string)$src), ATTACHMENT_POLICY_DROP, UPLOAD_TYPES_IMAGE, 4194304);
    $imgCfg = $cfg($sf[7]) + ['image_path' => $src . '/' . $st['stored_name'], 'image_name' => 'zz-logo.png', 'image_max' => 50];
    $conn->prepare("UPDATE form_fields SET config = ? WHERE id = ?")->execute([json_encode($imgCfg), $sf[7]['id']]);
    if (FormsService::layoutAvailable($conn)) {
        $conn->prepare("UPDATE forms SET layout = ? WHERE id = ?")->execute([json_encode(['type' => 'flow', 'rows' => [
            ['cells' => [['field' => (int)$sf[1]['id'], 'width' => 6], ['field' => (int)$sf[2]['id'], 'width' => 6]]],
        ]]), $src]);
    }
    if (FormsService::audiencesAvailable($conn)) {
        $conn->prepare("INSERT INTO form_audiences (form_id, principal_type, principal_id) VALUES (?, 'user_group', 999001)")->execute([$src]);
    }

    // ---- Export.
    echo "\nThe file:\n";
    $file = FormsService::exportForm($conn, $ctx, $src);
    $json = json_encode($file);
    check('says what it is and its format', $file['kind'] === 'freeitsm.form' && $file['format'] === 1);
    check('holds the 9 questions', count($file['fields']) === 9);
    check('the condition points at a position, not an id', ($file['fields'][2]['config']['visible_if']['rules'][0]['field'] ?? '') === 'idx:1');
    $line = $file['fields'][5]['config']['calc_lines'][0] ?? [];
    check('the total points at positions', ($line['field'] ?? '') === 'idx:3' && ($line['times'] ?? '') === 'idx:4', json_encode($line));
    check('no question id appears anywhere in it', !array_filter($sf, fn($f) => preg_match('/"field":' . $f['id'] . '\b/', $json)));
    check('the table keeps its live column only', count($file['fields'][6]['config']['columns']) === 1 && $file['fields'][6]['config']['next_column_id'] === 3);
    check('the picture travels as bytes, not a path', base64_decode($file['fields'][7]['image']['data'] ?? '') === $png
        && !isset($file['fields'][7]['config']['image_path']) && $file['fields'][7]['image']['name'] === 'zz-logo.png');
    check('the People portal groups are not in it', !isset($file['fields'][8]['config']['portal_groups']));
    $codes = array_column($file['left_out'] ?? [], 'code');
    check('it lists the approvals as left out', in_array('approvals', $codes, true), implode(',', $codes));
    check('and the portal groups', in_array('people_groups', $codes, true));
    if (FormsService::audiencesAvailable($conn)) check('and the audience', in_array('audience', $codes, true));
    if (FormsService::layoutAvailable($conn)) {
        $cells = $file['layout']['rows'][0]['cells'] ?? [];
        check('the layout points at positions', ($cells[0]['field'] ?? '') === 'idx:1' && ($cells[1]['field'] ?? '') === 'idx:2', json_encode($cells));
    }

    // ---- Import, through a JSON round trip as the endpoint does it.
    echo "\nImported:\n";
    $imp = FormsService::importForm($conn, $ctx, json_decode($json, true));
    $new = (int)$imp['id'];
    $forms[] = $new;
    $nf = $fields($new);
    $row = $conn->query("SELECT * FROM forms WHERE id = $new")->fetch(PDO::FETCH_ASSOC);
    check('a new form, with the same title', $new !== $src && $row['title'] === 'ZZXFER Equipment request');
    check('not in the catalogue', (int)$row['is_portal_visible'] === 0);
    check('no approver carried', (int)$row['requires_approval'] === 0 && $row['approver_id'] === null);
    check('the same 9 questions in order', array_column($nf, 'label') === array_column($sf, 'label'));
    check('the condition points at its OWN question', (int)($cfg($nf[2])['visible_if']['rules'][0]['field'] ?? 0) === (int)$nf[1]['id']);
    $nl = $cfg($nf[5])['calc_lines'][0] ?? [];
    check('the total points at its own questions', (int)($nl['field'] ?? 0) === (int)$nf[3]['id'] && (int)($nl['times'] ?? 0) === (int)$nf[4]['id'], json_encode($nl));
    check('the amounts on the options came too', ($cfg($nf[3])['option_values']['Screen'] ?? '') === '150');
    $ic = $cfg($nf[7]);
    $ipath = (string)($ic['image_path'] ?? '');
    check('the picture is stored again under the NEW form', str_starts_with($ipath, $new . '/') && is_file(fileStorePath('form-images', $ipath))
        && file_get_contents(fileStorePath('form-images', $ipath)) === $png, $ipath);
    check('with its name and width', ($ic['image_name'] ?? '') === 'zz-logo.png' && (int)($ic['image_max'] ?? 0) === 50);
    check('the portal groups did not come', !isset($cfg($nf[8])['portal_groups']));
    if (FormsService::layoutAvailable($conn)) {
        $lay = json_decode((string)$row['layout'], true) ?: [];
        $c = $lay['rows'][0]['cells'] ?? [];
        check('the layout points at its own questions', (int)($c[0]['field'] ?? 0) === (int)$nf[1]['id'] && (int)($c[1]['field'] ?? 0) === (int)$nf[2]['id'], (string)$row['layout']);
    }
    if (FormsService::audiencesAvailable($conn)) {
        check('no audience carried', (int)$conn->query("SELECT COUNT(*) FROM form_audiences WHERE form_id = $new")->fetchColumn() === 0);
    }
    check('it says what was left out', in_array('approvals', array_column($imp['left_out'], 'code'), true));
    $vis = formLogicVisibility($nf, [(int)$nf[1]['id'] => 'Team member']);
    check('and the imported condition works', $vis[(int)$nf[2]['id']] === true && formLogicVisibility($nf, [(int)$nf[1]['id'] => 'Myself'])[(int)$nf[2]['id']] === false);

    // ---- Refused.
    echo "\nRefused:\n";
    check('a JSON file that is not a form', refusal(fn() => FormsService::importForm($conn, $ctx, ['hello' => 1])) !== '');
    $newer = json_decode($json, true); $newer['format'] = 99;
    check('a file in a newer format', str_contains(refusal(fn() => FormsService::importForm($conn, $ctx, $newer)), 'newer FreeITSM'));
    $byId = json_decode($json, true); $byId['fields'][2]['config']['visible_if']['rules'][0]['field'] = (int)$sf[1]['id'];
    check('a condition that names an id instead of a position', refusal(fn() => FormsService::importForm($conn, $ctx, $byId)) !== '');
    $bad = json_decode($json, true); $bad['fields'][1]['field_type'] = 'hologram';
    check('a question type this install does not know', str_contains(refusal(fn() => FormsService::importForm($conn, $ctx, $bad)), 'hologram'));
    $path = json_decode($json, true); $path['fields'][7]['config']['image_path'] = $src . '/' . $st['stored_name']; unset($path['fields'][7]['image']);
    $pi = FormsService::importForm($conn, $ctx, $path);
    $forms[] = (int)$pi['id'];
    check('an image path in the file is ignored', !isset($cfg($fields((int)$pi['id'])[7])['image_path']));
    $before = (int)$conn->query("SELECT COUNT(*) FROM forms WHERE title LIKE 'ZZXFER%'")->fetchColumn();
    check('a refused file leaves no form behind', $before === count(array_unique($forms)), "$before");

    // ---- The endpoints.
    $base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
    if ($base !== '') {
        echo "\nThe endpoints:\n";
        $sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp'), '/');
        $sid = 'zzxfer' . bin2hex(random_bytes(6)); $tok = bin2hex(random_bytes(32));
        file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:6:"ZZXFER";is_admin|i:1;csrf_token|s:64:"' . $tok . '";');
        $ch = curl_init("$base/api/forms/export_form.php?id=$src");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 30, CURLOPT_HEADER => true]);
        $raw = (string)curl_exec($ch);
        $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $head = substr($raw, 0, $hs); $body = substr($raw, $hs);
        check('GET export downloads a .json file', stripos($head, 'filename="form-zzxfer-equipment-request.json"') !== false && (json_decode($body, true)['kind'] ?? '') === 'freeitsm.form', substr($head, 0, 300));
        $ch = curl_init("$base/api/forms/import_form.php");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_POST => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ['X-CSRF-Token: ' . $tok, 'Content-Type: application/json'], CURLOPT_POSTFIELDS => $body]);
        $r = json_decode((string)curl_exec($ch), true) ?: [];
        if (!empty($r['id'])) $forms[] = (int)$r['id'];
        check('POST import makes the new form', !empty($r['success']) && count($fields((int)($r['id'] ?? 0))) === 9, json_encode($r));
        $ch = curl_init("$base/api/forms/import_form.php");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_POST => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POSTFIELDS => $body]);
        $r = json_decode((string)curl_exec($ch), true) ?: [];
        if (!empty($r['id'])) $forms[] = (int)$r['id'];
        check('and refuses one without the CSRF token', empty($r['success']), json_encode($r));
        @unlink("$sessDir/sess_$sid");
    }
} finally {
    foreach (array_reverse(array_unique($forms)) as $fid) {
        foreach (['form_audiences', 'form_fields'] as $tb) { try { $conn->prepare("DELETE FROM $tb WHERE form_id = ?")->execute([$fid]); } catch (Throwable $e) {} }
        try { $conn->prepare("DELETE FROM forms WHERE id = ?")->execute([$fid]); } catch (Throwable $e) { echo "  note: form $fid: " . $e->getMessage() . "\n"; }
        $dir = fileStorePath('form-images', (string)$fid);
        if (is_dir($dir)) { foreach (glob($dir . '/*') ?: [] as $f) @unlink($f); foreach (glob($dir . '/.*') ?: [] as $f) if (is_file($f)) @unlink($f); @rmdir($dir); }
    }
    $left = (int)$conn->query("SELECT COUNT(*) FROM forms WHERE title LIKE 'ZZXFER%'")->fetchColumn();
    check('nothing left behind', $left === 0, "$left form(s)");
}
echo "\n" . str_repeat('-', 78) . "\n$pass passed, $fail failed\n\n";
exit($fail ? 1 : 0);
