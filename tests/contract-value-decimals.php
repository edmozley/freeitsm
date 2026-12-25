<?php
/* 🔴 NEVER OVER THE WEB. See tests/web-exposure-guard.php. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * contract_value must use the selected currency's registry precision end to end.
 *
 * KWD keeps three decimals, JPY rounds to zero, GBP and a blank currency keep two.
 * The old code rounded everything to two and the form allowed only 0.01 steps, while
 * the view formatted with the currency's own decimals. Existing installs also need the
 * probe-then-MODIFY migration; changing only freeitsm.sql would fix fresh installs only.
 *
 * The field checker is invoked through reflection and writes nothing. The information
 * schema assertion requires Database Verification to have run on the test database.
 * Boundary cases pin exact plain-decimal output, float-generated exponent handling,
 * and refusal of exponent strings or a post-round value wider than DECIMAL(19,3).
 *
 * Run: FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/contract-value-decimals.php
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/services/contracts.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $what\n"; }
    else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; }
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
    echo "(skipped: set FREEITSM_TEST_DATABASE)\n";
    exit(0);
}

$method = new ReflectionMethod(ContractsService::class, 'contractFields');
$method->setAccessible(true);
$fields = fn($value, $currency) => $method->invoke(null, $conn, [
    'contract_number' => 'ZZ-DECIMALS', 'title' => 'ZZ decimals',
    'contract_value' => $value, 'currency' => $currency,
]);
$refused = function ($value, $currency) use ($fields): ?Throwable {
    try { $fields($value, $currency); return null; } catch (Throwable $e) { return $e; }
};

$kwd = $fields('1234.567', 'KWD');
ok('KWD keeps three decimals', $kwd['contract_value'] === '1234.567', (string)$kwd['contract_value']);
$jpy = $fields('1500.75', 'JPY');
ok('JPY rounds to its zero-decimal precision', $jpy['contract_value'] === '1501', (string)$jpy['contract_value']);
$gbp = $fields('1200.50', 'GBP');
ok('GBP keeps its existing two-decimal behaviour', $gbp['contract_value'] === '1200.5', (string)$gbp['contract_value']);
$blank = $fields('1.235', null);
ok('a blank currency keeps the old two-decimal fallback', $blank['contract_value'] === '1.24', (string)$blank['contract_value']);

$bad = null;
try { $fields('not-a-number', 'GBP'); } catch (ServiceError $e) { $bad = $e; }
ok('a non-numeric value is still refused', $bad !== null);

$max = $fields('9999999999999999.999', 'KWD');
ok('the DECIMAL(19,3) maximum stays exact', $max['contract_value'] === '9999999999999999.999', (string)$max['contract_value']);
$precise = $fields('12345678901234.567', 'KWD');
ok('seventeen significant digits do not go through float', $precise['contract_value'] === '12345678901234.567', (string)$precise['contract_value']);
$float = $fields(1.0e14, 'GBP');
ok('a JSON float exponent is expanded without a second float cast', $float['contract_value'] === '100000000000000', (string)$float['contract_value']);
ok('null still means an absent contract value', $fields(null, 'GBP')['contract_value'] === null);
ok('an empty string still means an absent contract value', $fields('', 'GBP')['contract_value'] === null);

$exponent = $refused('1e5', 'GBP');
ok('an exponent string is refused as validation', $exponent instanceof ServiceError && $exponent->kind === 'validation' && $exponent->errorCode === 'invalid_field');
ok('the exponent error asks for plain decimal notation', $exponent && str_contains($exponent->getMessage(), 'plain decimal'));
$carry = $refused('9999999999999999.9995', 'KWD');
ok('a rounding carry beyond DECIMAL(19,3) is refused', $carry instanceof ServiceError && $carry->kind === 'validation');
ok('the range error names the 16-integer-digit ceiling', $carry && str_contains($carry->getMessage(), '16-integer-digit'));
$wide = $refused('10000000000000000', 'GBP');
ok('seventeen integer digits are refused before the database write', $wide instanceof ServiceError && $wide->errorCode === 'invalid_field');
$nonfinite = $refused(INF, 'GBP');
ok('a non-finite float is refused as validation', $nonfinite instanceof ServiceError && $nonfinite->kind === 'validation');
$whitespace = $refused(' ', 'GBP');
ok('whitespace-only input is not treated as an absent value', $whitespace instanceof ServiceError);

$scale = $conn->query("SELECT NUMERIC_SCALE FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'contracts' AND column_name = 'contract_value'")->fetchColumn();
ok('Database Verification widened the existing column to scale 3', $scale !== false && (int)$scale >= 3, (string)$scale);

$sql = file_get_contents('database/freeitsm.sql');
$schema = file_get_contents('includes/db_verify_schema.php');
$migration = file_get_contents('api/system/db_verify.php');
$form = file_get_contents('contracts/edit.php');
$spec = file_get_contents('api/v1/spec.json');
ok('fresh-install SQL uses DECIMAL(19,3)', str_contains($sql, '`contract_value`            DECIMAL(19,3) NULL'));
ok('the Verification schema uses DECIMAL(19,3)', str_contains($schema, "'contract_value'            => 'DECIMAL(19,3) NULL'"));
ok('the upgrade migration widens the known old type', str_contains($migration, 'MODIFY `contract_value` DECIMAL(19,3) NULL'));
ok('the migration probes the old type before altering it', str_contains($migration, "strtolower(\$cvType) === 'decimal(18,2)'"));
ok('the form starts unconstrained and syncs step from Money.info', str_contains($form, 'id="contractValue" step="any"')
    && str_contains($form, 'function syncContractValueStep()') && str_contains($form, 'Money.info(code)[2]'));
ok('the API documents plain-decimal strings for exact writes', str_contains($spec, 'For exact decimal writes, send contract_value as a plain-decimal string'));

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
