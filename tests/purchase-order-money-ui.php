<?php
/* 🔴 NEVER OVER THE WEB. See tests/web-exposure-guard.php. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * PO amounts must use the install/viewer Money format on every host, not the browser's
 * locale, and an amount without a currency must never acquire a guessed GBP symbol.
 *
 * contracts/view.php and purchase-orders/edit.php are positive controls: they already
 * loaded Money before this regression test. The other hosts must match them.
 *
 * Run: php tests/purchase-order-money-ui.php   (no database needed)
 */
$root = dirname(__DIR__);
$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $what\n"; }
    else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; }
}

$hosts = [
    'purchase-orders/index.php' => 'purchase-orders.js',
    'purchase-orders/view.php' => 'purchase-orders.js',
    'purchase-orders/dashboard.php' => 'purchase-orders.js',
    'purchase-orders/budgets.php' => 'purchase-orders-budgets.js',
    'purchase-orders/edit.php' => 'purchase-orders.js',
    'asset-management/index.php' => 'po-links.js',
    'change-management/index.php' => 'po-links.js',
    'contracts/suppliers/view/index.php' => 'po-links.js',
    'contracts/view.php' => 'po-links.js',
];

foreach ($hosts as $file => $script) {
    $source = file_get_contents($root . '/' . $file);
    $payload = strpos($source, 'Money::scriptTag()');
    $money = strpos($source, 'assets/js/money.js?v=');
    $po = strpos($source, 'assets/js/' . $script . '?v=');
    ok("$file loads its Money payload", $payload !== false && preg_match('~require_once\s+[^;]*includes/money\.php~', $source));
    ok("$file loads Money before $script", $payload !== false && $money !== false && $po !== false && $payload < $money && $money < $po);
}

foreach (['assets/js/purchase-orders.js', 'assets/js/purchase-orders-budgets.js', 'assets/js/po-links.js'] as $file) {
    $source = file_get_contents($root . '/' . $file);
    ok("$file uses Money.number when currency is blank", strpos($source, 'window.Money.number') !== false);
    ok("$file has no guessed-GBP fallback", strpos($source, "cur || 'GBP'") === false);
    ok("$file retains a decimal-only no-currency fallback", strpos($source, 'minimumFractionDigits: 2') !== false);
}

$moneySource = file_get_contents($root . '/assets/js/money.js');
ok('money.js provides the number() helper used for blank currencies', strpos($moneySource, 'function number(') !== false);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
