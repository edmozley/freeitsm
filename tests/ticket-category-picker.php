<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #549: category, then subcategory - "How the category is chosen" (Tickets -> Settings ->
 * Categories): one list (default) or a dropdown for each level.
 *
 *   FREEITSM_TEST_DATABASE=<db> FREEITSM_TEST_URL=http://localhost/<that install> php tests/ticket-category-picker.php
 *
 * Proves: never saved = 'list'; 'levels' is read; anything else falls back to 'list'; the
 * analyst endpoint and the portal endpoint (over HTTP, with a forged session of each kind)
 * both say which; the reading pane and the portal mark their selects only in 'levels' mode
 * and give every option a data-depth; both pages load assets/js/category-cascade.js; the
 * setting belongs to the Categories tab. The setting is put back at the end.
 * The dropdowns themselves were checked in a browser (see the developer guide).
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/ticket_categories.php';
require_once __DIR__ . '/../includes/settings_keys.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $what\n"; }
    else       { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; }
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if (getenv('FREEITSM_TEST_DATABASE') !== $conn->query('SELECT DATABASE()')->fetchColumn()) { echo "SKIPPED: set FREEITSM_TEST_DATABASE.\n"; exit(0); }
$url = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';

$saved = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'ticket_category_picker'")->fetchColumn();
$set = function (?string $v) use ($conn): void {
    $conn->exec("DELETE FROM system_settings WHERE setting_key = 'ticket_category_picker'");
    if ($v !== null) $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('ticket_category_picker', ?)")->execute([$v]);
};
$files = [];

try {
    $set(null);
    ok('never saved = one list', ticketCategoryPickerMode($conn) === 'list');
    $set('levels');
    ok('"levels" is read', ticketCategoryPickerMode($conn) === 'levels');
    $set('sideways');
    ok('anything else falls back to one list', ticketCategoryPickerMode($conn) === 'list');

    ok('the setting belongs to the Categories tab', function_exists('settingKeyOwner') && (settingKeyOwner('ticket_category_picker') !== null));

    if ($url !== '') {
        $set('levels');
        $admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
        $user  = (int)$conn->query("SELECT id FROM users WHERE tenant_id IS NULL ORDER BY id LIMIT 1")->fetchColumn();
        $get = function (string $path, string $sessData) use ($url, $sessDir, &$files): array {
            $sid = 'zz549' . bin2hex(random_bytes(8));
            file_put_contents($files[] = "$sessDir/sess_$sid", $sessData);
            $ch = curl_init("$url$path");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 30]);
            return json_decode((string)curl_exec($ch), true) ?: [];
        };
        $a = $get('/api/tickets/get_ticket_classification.php', 'analyst_id|i:' . $admin . ';');
        ok('the reading pane is told "levels"', ($a['category_picker'] ?? null) === 'levels', json_encode(array_keys($a)));
        if ($user) {
            $p = $get('/api/self-service/get_ticket_categories.php', 'ss_user_id|i:' . $user . ';');
            ok('the portal is told "levels"', ($p['picker'] ?? null) === 'levels', json_encode($p));
        }
        $set(null);
        $a = $get('/api/tickets/get_ticket_classification.php', 'analyst_id|i:' . $admin . ';');
        ok('...and "list" when never saved', ($a['category_picker'] ?? null) === 'list');
    } else {
        echo "  SKIP  the HTTP checks: set FREEITSM_TEST_URL\n";
    }

    // The pages: marked only in 'levels' mode, every option carries its depth, the helper loads.
    $inbox = (string)file_get_contents(__DIR__ . '/../assets/js/inbox.js');
    ok('reading pane: both category selects marked only in "levels" mode',
        substr_count($inbox, "\${ticketCategoryPicker === 'levels' ? ' data-cat-cascade' : ''}") === 2);
    ok('reading pane: every option carries data-depth', str_contains($inbox, 'data-depth="${Number(c.depth || 1)}"'));
    ok('tickets page loads the helper', str_contains((string)file_get_contents(__DIR__ . '/../tickets/index.php'), 'assets/js/category-cascade.js'));
    $portal = (string)file_get_contents(__DIR__ . '/../self-service/new-ticket.php');
    ok('portal: marked only in "levels" mode, depth on every option, helper loaded',
        str_contains($portal, "if (data.picker === 'levels') select.setAttribute('data-cat-cascade', '')")
        && str_contains($portal, 'opt.dataset.depth = c.depth') && str_contains($portal, 'assets/js/category-cascade.js'));
    $js = (string)file_get_contents(__DIR__ . '/../assets/js/category-cascade.js');
    ok('the helper writes back to the original select and fires its change',
        str_contains($js, 'select.value = value;') && str_contains($js, "select.dispatchEvent(new Event('change'"));
} catch (Throwable $e) {
    ok('the scenario runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($files as $f) @unlink($f);
    $set($saved === false ? null : (string)$saved);
}

echo str_repeat('-', 72) . "\n  $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
