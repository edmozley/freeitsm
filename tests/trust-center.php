<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * System -> Trust Center (roadmap item 5): who may open it, and what it shows.
 *
 *   php tests/trust-center.php
 *
 * Runs against the database in config.php - use a TEST install. The two settings it
 * changes (trust_center_access, trust_center_people) are put back in the finally block.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/i18n.php';
require_once __DIR__ . '/../includes/trust_center.php';
require_once __DIR__ . '/../system/includes/page_access.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}

$conn = connectToDatabase();
$admin = 0; $plain = [];
foreach ($conn->query('SELECT id FROM analysts WHERE is_active = 1 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $id) {
    if (analystIsAdmin($conn, (int)$id)) { if (!$admin) $admin = (int)$id; }
    elseif (count($plain) < 2) $plain[] = (int)$id;
}
$inactive = (int)$conn->query('SELECT id FROM analysts WHERE is_active = 0 ORDER BY id LIMIT 1')->fetchColumn();
if (!$admin || count($plain) < 2) { echo "Needs an active administrator and two active analysts who are not.\n"; exit(1); }
[$named, $other] = $plain;

$saved = [];
foreach ($conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('trust_center_access', 'trust_center_people')")->fetchAll(PDO::FETCH_ASSOC) as $r) $saved[$r['setting_key']] = $r['setting_value'];
$set = function (string $access, array $people = []) use ($conn) {
    $up = $conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
    $up->execute(['trust_center_access', $access]);
    $up->execute(['trust_center_people', json_encode($people)]);
};
$gate = fn(int $id) => systemPageAllowed($conn, $id, 'trust-center', ['trust_center' => true]);

echo "\nTrust Center (roadmap item 5)\n" . str_repeat('=', 70) . "\n";
try {
    echo "\nWho may open it\n";
    $conn->exec("DELETE FROM system_settings WHERE setting_key IN ('trust_center_access', 'trust_center_people')");
    ok('never saved: administrators only', trustCenterSettings($conn)['access'] === 'admins');
    ok('POSITIVE CONTROL: an administrator may open it', $gate($admin));
    ok('an analyst who is not an administrator may not', !$gate($named));

    $set('named', [$named]);
    ok('"the people I choose": a named analyst may', $gate($named));
    ok('...one not named may not', !$gate($other));
    ok('...an administrator still may, although not named', $gate($admin));

    $set('all');
    ok('"every analyst": any active analyst may', $gate($named) && $gate($other));
    if ($inactive) {
        $set('named', [$inactive]);
        ok('a deactivated analyst may not, even when named', !trustCenterAllowed($conn, $inactive));
    }
    $up = $conn->prepare("UPDATE system_settings SET setting_value = 'everyone' WHERE setting_key = 'trust_center_access'");
    $up->execute();
    ok('an unknown stored value falls back to administrators only', trustCenterSettings($conn)['access'] === 'admins' && !$gate($other));
    ok('the gate gives nothing to another page holding no grant', !systemPageAllowed($conn, $named, 'ai-activity', null));

    echo "\nWhat it shows\n";
    $facts = trustCenterFacts($conn);
    ok('every registered AI feature is listed', count($facts['ai']['features']) === count(aiSettingsRegistry()));
    $json = json_encode($facts);
    $leak = false;
    foreach (array_keys(aiSettingsRegistry()) as $ns) {
        $k = (string)(aiSettingsLoad($conn, $ns)['api_key'] ?? '');
        if (strlen($k) >= 8 && strpos($json, $k) !== false) $leak = true;
    }
    ok('no API key appears anywhere in the facts', !$leak);
    $states = array_column(array_merge($facts['ai']['rows'], $facts['security']['rows']), 'state');
    ok('every line has a known state', !array_diff($states, ['ok', 'warn', 'info', 'off']));
    $on = array_filter($facts['ai']['features'], fn($f) => $f['on']);
    ok('a feature that is set up names its provider and the host it sends to', !$on || !array_filter($on, fn($f) => !$f['provider'] || !$f['host'] || $f['host'] === '-'));
    $texts = implode("\n", array_column($facts['ai']['rows'], 'text'));
    ok('the no-telemetry fact is stated', strpos($texts, t('system.trust.ai.no_telemetry')) !== false);
} catch (Throwable $e) {
    ok('no unexpected error', false, get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $conn->exec("DELETE FROM system_settings WHERE setting_key IN ('trust_center_access', 'trust_center_people')");
    $ins = $conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)');
    foreach ($saved as $k => $v) $ins->execute([$k, $v]);
    echo "\nTidy: settings put back\n";
}
printf("\n%d passed, %d failed\n", $pass, $fail);
exit($fail ? 1 : 0);
