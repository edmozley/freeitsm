<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Which language a purchase order's signed-approval record is written in
 * (PR #663 review, 2026-12-30): the REGISTRANT's saved interface language,
 * English when they have none or an unsupported one - never the language of
 * whichever request happened to finish the approval.
 *
 * Run against a disposable install (it changes one preference inside a
 * transaction and rolls it back):
 *   FREEITSM_TEST_DATABASE=your_test_db php tests/po-record-locale.php
 */
$root = dirname(__DIR__);
require_once $root . '/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/i18n.php';
require_once $root . '/includes/services/purchase_orders.php';

$pass = 0; $fail = 0;
/**
 * Records one check and prints it.
 *
 * @param string $what  what is being proved
 * @param bool $cond  true when it holds
 * @param string $detail  shown on failure
 */
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}

$testDatabase = getenv('FREEITSM_TEST_DATABASE');
if (!$testDatabase) {
    echo "SKIPPED: set FREEITSM_TEST_DATABASE to the disposable install's database.\n";
    exit(0);
}
$conn = connectToDatabase();
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $testDatabase) {
    echo "SKIPPED: the connected database does not match FREEITSM_TEST_DATABASE.\n";
    exit(0);
}
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$analyst = (int)$conn->query('SELECT id FROM analysts ORDER BY id LIMIT 1')->fetchColumn();
if (!$analyst) { echo "SKIPPED: no analyst to borrow.\n"; exit(0); }

$conn->beginTransaction();
try {
    $set = function (?string $value) use ($conn, $analyst): void {
        $conn->prepare("DELETE FROM user_preferences WHERE analyst_id = ? AND preference_key = 'interface_language'")->execute([$analyst]);
        if ($value !== null) {
            $conn->prepare("INSERT INTO user_preferences (analyst_id, preference_key, preference_value) VALUES (?, 'interface_language', ?)")
                 ->execute([$analyst, $value]);
        }
    };

    I18n::setLocale('fr');   // the request that finishes the approval is in French
    $set('de');
    ok('the registrant\'s German is used, not the request\'s French', PurchaseOrdersService::recordLocale($conn, $analyst) === 'de',
       PurchaseOrdersService::recordLocale($conn, $analyst));
    ok('the request\'s own language is left alone', I18n::getLocale() === 'fr');
    $set(null);
    ok('no saved language gives English', PurchaseOrdersService::recordLocale($conn, $analyst) === 'en');
    $set('xx-not-a-locale');
    ok('an unsupported saved language gives English', PurchaseOrdersService::recordLocale($conn, $analyst) === 'en');
    ok('no registrant gives English', PurchaseOrdersService::recordLocale($conn, 0) === 'en');
} finally {
    $conn->rollBack();
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
