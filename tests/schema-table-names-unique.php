<?php
/* 🔴 NEVER OVER THE WEB. See tests/web-exposure-guard.php. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Every table is defined ONCE - in Database Verification's schema
 * (includes/db_verify_schema.php) and in database/freeitsm.sql.
 *
 *   php tests/schema-table-names-unique.php
 *
 * 🔴 The schema is one PHP array. A second entry with a table name already in it does
 * not fail anywhere: PHP keeps the LAST one, so the first definition silently vanishes
 * and Database Verification then "updates" the existing table with the newcomer's
 * columns. Building GH #558, a new change_checklist_items (checklist steps) replaced the
 * older simple list's table of the same name, and Verification grew the old table on the
 * test install with nine columns and a foreign key it should never have had. freeitsm.sql
 * hid it too: CREATE TABLE IF NOT EXISTS skips the second definition without a word.
 *
 * Checks: the scanner on a small fixture (a duplicate it must find, a nested key it must
 * not count), then the two real files.
 */

$ROOT = dirname(__DIR__);
$pass = 0; $fail = 0;
function ok(string $label, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; printf("  PASS %s\n", $label); }
    else { $fail++; printf("  FAIL %s%s\n", $label, $detail !== '' ? "\n       " . $detail : ''); }
}

/** Top-level keys of the schema array: the lines indented by exactly four spaces. */
function schemaTableKeys(string $src): array {
    preg_match_all("/^    '([A-Za-z0-9_]+)'\s*=>\s*\[/m", $src, $m);
    return $m[1];
}
/** Table names of CREATE TABLE statements. */
function sqlTableNames(string $src): array {
    preg_match_all('/^\s*CREATE TABLE (?:IF NOT EXISTS )?`?([A-Za-z0-9_]+)`?/mi', $src, $m);
    return $m[1];
}
function dupes(array $names): array {
    return array_keys(array_filter(array_count_values($names), fn($n) => $n > 1));
}

echo "Scanner on a fixture\n";
$fixture = "<?php\nreturn [\n    'alpha' => [\n        'id' => 'INT',\n        'beta' => 'INT',\n    ],\n    'beta' => [\n    ],\n    'alpha' => [\n    ],\n];\n";
ok('finds the duplicate table', dupes(schemaTableKeys($fixture)) === ['alpha']);
ok('does not count a column named like a table', count(schemaTableKeys($fixture)) === 3);
ok('finds a duplicate CREATE TABLE', dupes(sqlTableNames("CREATE TABLE IF NOT EXISTS `a` (\n);\nCREATE TABLE `a` (\n);\nCREATE TABLE `b` (\n);")) === ['a']);

echo "\nThe real files\n";
$schema = schemaTableKeys((string)file_get_contents($ROOT . '/includes/db_verify_schema.php'));
ok('db_verify_schema.php has tables', count($schema) > 100, count($schema) . ' found');
$d = dupes($schema);
ok('db_verify_schema.php defines each table once', !$d, 'defined twice: ' . implode(', ', $d));
$sql = sqlTableNames((string)file_get_contents($ROOT . '/database/freeitsm.sql'));
ok('freeitsm.sql has tables', count($sql) > 100, count($sql) . ' found');
$d = dupes($sql);
ok('freeitsm.sql creates each table once', !$d, 'created twice: ' . implode(', ', $d));

printf("\n%d passed, %d failed\n", $pass, $fail);
exit($fail ? 1 : 0);
