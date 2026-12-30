<?php
/* 🔴 NEVER OVER THE WEB. A test writes to the real tables - see tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #673: Forms debug mode - includes/form_debug.php and api/forms/debug.php.
 *
 * Debug mode is on for ONE administrator: the one who switched it on. The test switches
 * it on for an admin and checks that only that admin gets the recorder (formDebugTags())
 * and may use the endpoint's 'check' and 'export'; that a non-admin cannot switch it and
 * is refused both; that turning it off refuses even its owner; and that 'check' gives the
 * server's own verdict on a ZZDBG form with a condition, exactly as submit would. The
 * setting is put back as it was and the ZZDBG form removed at the end.
 *
 * Run:  FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=<test install> php tests/forms-debug-mode.php
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/forms.php';
require_once __DIR__ . '/../includes/form_debug.php';

$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $label\n"; } else { $fail++; echo "  FAIL  $label" . ($detail !== '' ? " - $detail" : '') . "\n"; }
}

$conn = connectToDatabase();
echo "\nForms debug mode (#673)\n" . str_repeat('=', 78) . "\n";
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$admin2 = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 AND id <> $admin ORDER BY id LIMIT 1")->fetchColumn();
$plain = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 0 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZDBG');
$before = formDebugOwner($conn);
$formId = 0;

$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
$sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp'), '/');
/** POST to api/forms/debug.php as an analyst; returns [status, decoded body]. */
function debugCall(string $base, string $sessDir, int $analyst, bool $isAdmin, array $body): array {
    $sid = 'zzdbg' . bin2hex(random_bytes(6)); $tok = bin2hex(random_bytes(32));
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $analyst . ';analyst_name|s:5:"ZZDBG";is_admin|i:' . ($isAdmin ? 1 : 0) . ';csrf_token|s:64:"' . $tok . '";');
    $ch = curl_init("$base/api/forms/debug.php");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_POST => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ['X-CSRF-Token: ' . $tok, 'Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode($body)]);
    $raw = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    @unlink("$sessDir/sess_$sid");
    return [$code, json_decode($raw, true) ?: ['raw' => substr($raw, 0, 300)]];
}

try {
    $res = FormsService::saveForm($conn, $ctx, [
        'title' => 'ZZDBG Who is it for', 'fields' => [
            ['field_type' => 'radio', 'label' => 'ZZDBG For whom', 'options' => ['Myself', 'Team member']],
            ['field_type' => 'text',  'label' => 'ZZDBG Name', 'config' => ['visible_if' => ['match' => 'all', 'rules' => [['field' => 'idx:0', 'op' => 'equals', 'value' => 'Team member']]]]],
        ],
    ]);
    $formId = (int)$res['id'];
    $f = $conn->query("SELECT id FROM form_fields WHERE form_id = $formId ORDER BY sort_order")->fetchAll(PDO::FETCH_COLUMN);
    [$q1, $q2] = array_map('intval', $f);

    echo "\nWho it is on for:\n";
    formDebugSet($conn, $admin, false);
    check('off: nobody, not even an admin', !formDebugAllowed($conn, $admin));
    check('off: no recorder on the page', formDebugTags($conn, $admin, 'fill', '../api/forms/', '../assets/js/') === '');
    formDebugSet($conn, $admin, true);
    check('on: the admin who switched it on', formDebugAllowed($conn, $admin));
    check('on: the recorder is printed for them', str_contains(formDebugTags($conn, $admin, 'fill', '../api/forms/', '../assets/js/'), 'form-debug.js'));
    check('on: nobody signed in gets nothing', !formDebugAllowed($conn, null) && formDebugTags($conn, null, 'portal', '../api/forms/', '../assets/js/') === '');
    if ($plain) check('on: another analyst gets nothing', !formDebugAllowed($conn, $plain) && formDebugTags($conn, $plain, 'fill', '../api/forms/', '../assets/js/') === '');
    if ($admin2) {
        check('on: another ADMIN gets nothing either', !formDebugAllowed($conn, $admin2));
        formDebugSet($conn, $admin2, true);
        check('another admin switching it on takes it over', formDebugAllowed($conn, $admin2) && !formDebugAllowed($conn, $admin));
        formDebugSet($conn, $admin, true);
    }

    echo "\nThe server's own verdict:\n";
    $v = FormsService::debugServerVisibility($conn, $formId, [$q1 => 'Team member']);
    check('Team member shows the name question', ($v[$q2] ?? null) === true);
    $v = FormsService::debugServerVisibility($conn, $formId, [$q1 => 'Myself']);
    check('Myself hides it', ($v[$q2] ?? null) === false);
    $v = FormsService::debugServerVisibility($conn, $formId, [$q1 => 'Team member', 999999999 => 'x']);
    check('an answer for a question not on the form is ignored, not refused', ($v[$q2] ?? null) === true);

    if ($base !== '') {
        echo "\nThe endpoint:\n";
        [$c, $r] = debugCall($base, $sessDir, $admin, true, ['action' => 'check', 'form_id' => $formId, 'values' => [$q1 => 'Myself']]);
        check('check, as its owner', $c === 200 && !empty($r['success']) && ($r['visible'][$q2] ?? null) === false, json_encode($r));
        [$c, $r] = debugCall($base, $sessDir, $admin, true, ['action' => 'export', 'form_id' => $formId]);
        check('export gives the form in the export format', $c === 200 && ($r['form']['kind'] ?? '') === 'freeitsm.form' && count($r['form']['fields'] ?? []) === 2, json_encode($r));
        if ($plain) {
            [$c, $r] = debugCall($base, $sessDir, $plain, false, ['action' => 'set', 'on' => true]);
            check('a non-admin cannot switch it on', $c === 403 && formDebugOwner($conn) === $admin, "$c " . json_encode($r));
            [$c, $r] = debugCall($base, $sessDir, $plain, false, ['action' => 'check', 'form_id' => $formId, 'values' => []]);
            check('a non-admin cannot use check', $c === 403);
            [$c, $r] = debugCall($base, $sessDir, $plain, false, ['action' => 'export', 'form_id' => $formId]);
            check('nor export', $c === 403);
        }
        if ($admin2) {
            [$c, $r] = debugCall($base, $sessDir, $admin2, true, ['action' => 'check', 'form_id' => $formId, 'values' => []]);
            check('another admin cannot use check while it is on for someone else', $c === 403);
        }
        [$c, $r] = debugCall($base, $sessDir, $admin, true, ['action' => 'set', 'on' => false]);
        check('its owner switches it off', $c === 200 && formDebugOwner($conn) === 0);
        [$c, $r] = debugCall($base, $sessDir, $admin, true, ['action' => 'check', 'form_id' => $formId, 'values' => []]);
        check('and is then refused too', $c === 403);
        [$c, $r] = debugCall($base, $sessDir, $admin, true, ['action' => 'set', 'on' => true]);
        check('an admin switches it on through the endpoint', $c === 200 && !empty($r['on']) && formDebugOwner($conn) === $admin);
    }
} finally {
    if ($formId) {
        $conn->prepare("DELETE FROM form_fields WHERE form_id = ?")->execute([$formId]);
        $conn->prepare("DELETE FROM forms WHERE id = ?")->execute([$formId]);
    }
    if ($before) formDebugSet($conn, $before, true); else formDebugSet($conn, $admin, false);
    check('the setting is back as it was', formDebugOwner($conn) === $before);
    $left = (int)$conn->query("SELECT COUNT(*) FROM forms WHERE title LIKE 'ZZDBG%'")->fetchColumn();
    check('nothing left behind', $left === 0, "$left form(s)");
}
echo "\n" . str_repeat('-', 78) . "\n$pass passed, $fail failed\n\n";
exit($fail ? 1 : 0);
