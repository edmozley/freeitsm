<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #655: automatic asset tags for the DEFAULT company read the Default company's own
 * setting, not the installation-wide one.
 *
 * Assets store the Default company as NULL (AssetTagsService::storeTenant()), and
 * createWithTag() / fillWaitingTag() passed that NULL to config() - which tenantSetting()
 * reads as "the install-wide value only". So a Default company with tags switched on in
 * Assets -> Settings -> Asset tags, and the install-wide value off, made assets with no tag.
 *
 * This test uses the REAL settings lookup (never withSettings()), with the Default company's
 * own rows written inside ONE transaction that is always rolled back. Rows are prefixed
 * ZZDEF-. Needs a throwaway database:
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> php tests/asset-tags-default-company.php
 *
 * Control: on the 7.13.0 service checks 2, 3, 4 and 6 fail (no tag, the install-wide format).
 *
 * @wiki Issue-655-Asset-Tags-Default-Company
 */

$root = dirname(__DIR__);
require_once "$root/config.php";
require_once "$root/includes/functions.php";
require_once "$root/includes/tenancy.php";
require_once "$root/includes/tenant_settings.php";
require_once "$root/includes/services/assets.php";
require_once "$root/includes/services/asset_tags.php";

$want = getenv('FREEITSM_TEST_DATABASE');
if (!$want || !defined('DB_NAME') || DB_NAME !== $want) {
    fwrite(STDERR, "Refusing to run: set FREEITSM_TEST_DATABASE to this install's database (" . (defined('DB_NAME') ? DB_NAME : '?') . "), a throwaway one.\n");
    exit(2);
}

$pass = 0; $fail = 0;
function ok(string $label, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; printf("  PASS %-74s\n", $label); }
    else       { $fail++; printf("  FAIL %-74s %s\n", $label, $detail); }
}

$conn = connectToDatabase();
$ctx  = ActorContext::system('Tag test #655');
$def  = getDefaultTenantId($conn);
echo "\nAsset tags for the Default company (GH #655)\n" . str_repeat('=', 76) . "\n";

$conn->beginTransaction();
try {
    // The installation-wide value: OFF, another format.
    $sys = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)
                           ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    $sys->execute(['asset_tag_autogen_enabled', '0']);
    $sys->execute(['asset_tag_format', 'ZZINST-{####}']);
    $sys->execute(['asset_tag_scope', 'per_company']);
    // The Default company's own answer, as Assets -> Settings saves it on a multi-company install: ON.
    setTenantSetting($conn, $def, 'asset_tag_autogen_enabled', '1');
    setTenantSetting($conn, $def, 'asset_tag_format', 'ZZDEF-{####}');
    setTenantSetting($conn, $def, 'asset_tag_start', '1');
    AssetTagsService::forget();

    ok('CONTROL: the settings page reads the Default company as ON', AssetTagsService::isAutogenEnabled($conn, $def));
    ok('1. ...and asking for the Default company as NULL (how assets store it) says ON too', AssetTagsService::isAutogenEnabled($conn, null));
    ok('2. config(NULL) gives the Default company\'s format, not the install-wide one', AssetTagsService::config($conn, null)['asset_tag_format'] === 'ZZDEF-{####}',
        AssetTagsService::config($conn, null)['asset_tag_format']);

    $insert = function (?string $tag) use ($conn): int {
        $conn->prepare("INSERT INTO assets (hostname, asset_tag, tenant_id, first_seen) VALUES ('ZZDEF-H1', ?, NULL, UTC_TIMESTAMP())")->execute([$tag]);
        return (int)$conn->lastInsertId();
    };
    $made = AssetTagsService::createWithTag($conn, $def, null, $insert);
    ok('3. a Default-company asset created with no tag gets one', $made['tag'] !== null && $made['tag'] !== '', var_export($made['tag'], true));
    ok('4. ...in the Default company\'s format', is_string($made['tag']) && strpos($made['tag'], 'ZZDEF-') === 0, (string)$made['tag']);

    $made2 = AssetTagsService::createWithTag($conn, null, '', function (?string $tag) use ($conn): int {
        $conn->prepare("INSERT INTO assets (hostname, asset_tag, tenant_id, first_seen) VALUES ('ZZDEF-H2', ?, NULL, UTC_TIMESTAMP())")->execute([$tag]);
        return (int)$conn->lastInsertId();
    });
    ok('5. the same when the caller passes NULL for the Default company (REST, imports)', is_string($made2['tag']) && strpos($made2['tag'], 'ZZDEF-') === 0, var_export($made2['tag'], true));

    // A company with no row of its own still follows the install-wide value: OFF.
    setTenantSetting($conn, $def, 'asset_tag_autogen_enabled', '0');
    AssetTagsService::forget();
    $made3 = AssetTagsService::createWithTag($conn, null, null, function (?string $tag) use ($conn): int {
        $conn->prepare("INSERT INTO assets (hostname, asset_tag, tenant_id, first_seen) VALUES ('ZZDEF-H3', ?, NULL, UTC_TIMESTAMP())")->execute([$tag]);
        return (int)$conn->lastInsertId();
    });
    ok('6. POSITIVE CONTROL: switched OFF for the Default company, no tag is made', $made3['tag'] === null, var_export($made3['tag'], true));
    $conn->prepare("DELETE FROM tenant_settings WHERE tenant_id = ? AND setting_key LIKE 'asset_tag%'")->execute([$def]);
    $sys->execute(['asset_tag_autogen_enabled', '1']);
    AssetTagsService::forget();
    ok('7. with no company row, the install-wide value still decides', AssetTagsService::isAutogenEnabled($conn, null)
        && AssetTagsService::config($conn, null)['asset_tag_format'] === 'ZZINST-{####}');
} finally {
    if ($conn->inTransaction()) $conn->rollBack();
    AssetTagsService::forget();
}
$left = (int)$conn->query("SELECT COUNT(*) FROM assets WHERE hostname LIKE 'ZZDEF-%'")->fetchColumn();
ok('nothing left behind', $left === 0, "$left ZZDEF assets");

echo "\n" . str_repeat('-', 76) . "\n" . ($fail ? 'FAILED' : 'PASSED') . ": $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
