<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. Writes ZZ numbering lists and values and
   changes the numbering settings and a status's order; puts every one back in finally. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Purchase orders -> Settings over the real endpoint (api/purchase-orders/settings.php).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<install> php tests/purchase-orders-settings.php
 *
 *   - numbering: lists are added, renamed (a duplicate name refused) and deleted - but not
 *     while the format uses one; values are added and edited (a duplicate or a bad code
 *     refused); the counter's scope and "the year is" are saved; the screen counts the
 *     POs with a number;
 *   - statuses: the order is saved, and a status in use cannot be deleted.
 *
 * @wiki Purchase-Orders-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . json_encode($detail) : '') . "\n"; }
}

echo "\nPurchase orders settings (discussion #559)\n" . str_repeat('=', 72) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "  SKIPPED - set FREEITSM_TEST_DATABASE.\n"; exit(0); }
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if ($url === '') { echo "  SKIPPED - set FREEITSM_TEST_URL.\n"; exit(0); }
$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$sid = 'zzpos' . bin2hex(random_bytes(6)); $csrf = bin2hex(random_bytes(32));
file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:2:"zz";is_admin|i:1;csrf_token|s:64:"' . $csrf . '";');
$call = function (?array $post, string $view = '') use ($url, $sid, $csrf) {
    $ch = curl_init("$url/api/purchase-orders/settings.php" . ($post === null ? '?view=' . $view : ''));
    $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60];
    if ($post !== null) $opt += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($post), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]];
    curl_setopt_array($ch, $opt);
    return json_decode((string)curl_exec($ch), true) ?: [];
};

// Snapshot what this test changes, to put it back exactly.
$keys = ['po_number_enabled', 'po_number_format', 'po_number_separator', 'po_number_scope', 'po_number_reset', 'po_number_year'];
$st = $conn->prepare("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN (" . implode(',', array_fill(0, count($keys), '?')) . ")");
$st->execute($keys);
$saved = $st->fetchAll(PDO::FETCH_KEY_PAIR);
$statusOrder = $conn->query("SELECT id, display_order FROM purchase_order_statuses")->fetchAll(PDO::FETCH_KEY_PAIR);
$tag = 'ZZ' . bin2hex(random_bytes(3));

try {
    $view = $call(null, 'numbering');
    ok('the numbering screen loads', !empty($view['success']) && isset($view['config']['parts']), $view);
    $issued = (int)$conn->query("SELECT COUNT(*) FROM purchase_orders WHERE number IS NOT NULL")->fetchColumn();
    ok('it counts the POs with a number', ($view['issued'] ?? -1) === $issued, [$view['issued'] ?? null, $issued]);
    $origParts = $view['config']['parts'];

    // ---- lists ----
    $r = $call(['action' => 'list_save', 'name' => "$tag Department"]);
    $list = array_values(array_filter($r['lists'] ?? [], function ($l) use ($tag) { return $l['name'] === "$tag Department"; }))[0] ?? null;
    ok('a list is added', $list !== null, $r);
    $r = $call(['action' => 'list_save', 'name' => "$tag Department"]);
    ok('a second list with the same name is refused', empty($r['success']) && stripos((string)($r['error'] ?? ''), 'already') !== false, $r);
    $r = $call(['action' => 'list_save', 'id' => $list['id'], 'name' => "$tag Site"]);
    ok('a list is renamed', (bool)array_filter($r['lists'] ?? [], function ($l) use ($list, $tag) { return $l['id'] === $list['id'] && $l['name'] === "$tag Site"; }), $r);

    // ---- values ----
    $r = $call(['action' => 'value_save', 'list_id' => $list['id'], 'code' => 'ZZA', 'label' => 'First']);
    $lv = array_values(array_filter($r['lists'] ?? [], function ($l) use ($list) { return $l['id'] === $list['id']; }))[0]['values'] ?? [];
    ok('a value is added', count($lv) === 1 && $lv[0]['code'] === 'ZZA', $r);
    $r = $call(['action' => 'value_save', 'list_id' => $list['id'], 'code' => 'ZZA']);
    ok('the same code twice in a list is refused', empty($r['success']), $r);
    $r = $call(['action' => 'value_save', 'list_id' => $list['id'], 'code' => 'A B']);
    ok('a code with a space is refused', empty($r['success']), $r);
    $r = $call(['action' => 'value_save', 'list_id' => $list['id'], 'id' => $lv[0]['id'], 'code' => 'ZZA', 'label' => 'Renamed', 'is_active' => 0]);
    $lv = array_values(array_filter($r['lists'] ?? [], function ($l) use ($list) { return $l['id'] === $list['id']; }))[0]['values'] ?? [];
    ok('a value is edited and switched off', ($lv[0]['label'] ?? '') === 'Renamed' && empty($lv[0]['is_active']), $r);
    $call(['action' => 'value_save', 'list_id' => $list['id'], 'id' => $lv[0]['id'], 'code' => 'ZZA', 'label' => 'Renamed', 'is_active' => 1]);

    // ---- the format, the scope and the year ----
    $parts = [['t' => 'text', 'v' => 'PO'], ['t' => 'list', 'id' => $list['id']], ['t' => 'year'], ['t' => 'seq', 'digits' => 4]];
    $r = $call(['action' => 'save_numbering', 'parts' => $parts, 'separator' => '-', 'reset' => 'yearly', 'year' => 'start', 'scope' => []]);
    ok('a format with a list is saved', !empty($r['success']) && count($r['config']['parts'] ?? []) === 4, $r);
    ok('...unticking every list stores a single counter', ($r['config']['scope'] ?? null) === [], $r['config'] ?? $r);
    ok('...and "the year is" the PO date', ($r['config']['year'] ?? '') === 'start', $r['config'] ?? $r);
    ok('...the example uses the list\'s code', strpos((string)($r['example'] ?? ''), 'ZZA') !== false, $r['example'] ?? $r);
    $r = $call(['action' => 'save_numbering', 'parts' => $parts, 'separator' => '-', 'reset' => 'yearly', 'year' => 'issued', 'scope' => [$list['id']]]);
    ok('ticking every list stores "all"', ($r['config']['scope'] ?? null) === 'all', $r['config'] ?? $r);
    $r = $call(['action' => 'list_delete', 'id' => $list['id']]);
    ok('a list the format uses cannot be deleted', empty($r['success']) && stripos((string)($r['error'] ?? ''), 'format') !== false, $r);

    // ---- statuses ----
    $sv = $call(null, 'statuses');
    $s0 = $sv['statuses'][0] ?? null;
    $r = $call(['action' => 'save_status', 'id' => $s0['id'], 'name' => $s0['name'], 'stage' => $s0['stage'], 'colour' => (string)$s0['colour'],
                'is_active' => $s0['is_active'] ? 1 : 0, 'display_order' => 9990]);
    $last = end($r['statuses']);
    ok('a status\'s order is saved', !empty($r['success']) && $last['id'] === $s0['id'], $r);
    $used = array_values(array_filter($sv['statuses'], function ($s) { return $s['in_use'] > 0; }))[0] ?? null;
    if ($used) {
        $r = $call(['action' => 'delete_status', 'id' => $used['id']]);
        ok('a status in use cannot be deleted', empty($r['success']), $r);
    }
} finally {
    // Put the numbering settings back, then the lists can go.
    $put = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    foreach ($keys as $k) {
        if (array_key_exists($k, $saved)) $put->execute([$k, $saved[$k]]);
        else $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]);
    }
    $ord = $conn->prepare("UPDATE purchase_order_statuses SET display_order = ? WHERE id = ?");
    foreach ($statusOrder as $id => $o) $ord->execute([$o, $id]);
    $ids = $conn->query("SELECT id FROM purchase_order_number_lists WHERE name LIKE " . $conn->quote($tag . '%'))->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
        $r = $call(['action' => 'list_delete', 'id' => (int)$id]);
        ok('a list no longer in the format is deleted', !empty($r['success']), $r);
    }
    ok('nothing ZZ is left', (int)$conn->query("SELECT COUNT(*) FROM purchase_order_number_lists WHERE name LIKE " . $conn->quote($tag . '%'))->fetchColumn() === 0);
    @unlink("$sessDir/sess_$sid");
}

echo str_repeat('-', 72) . "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
