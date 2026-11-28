<?php
/**
 * The Teams app package (GH #444) - its manifest.json meets the 1.17 schema it declares.
 *
 *   php tests/teams-manifest.php
 *
 * Teams refused the package FreeITSM made: "Schema validation failed at 'packageName':
 * Property "packageName" has not been defined and the schema does not allow additional
 * properties". The 1.17 schema (developer.microsoft.com/.../teams/v1.17) sets
 * additionalProperties: false at the top level and on developer, name, description,
 * icons and each bot - so ONE unknown key fails the lot.
 *
 * The rules below were copied from that schema on 28 Nov 2026 (no network is needed
 * to run this): the keys each object may have, the ones it must have, the length
 * limits and the allowed values. The control: the manifest as it was, with
 * packageName, fails the same check.
 *
 * Needs no database (an in-memory SQLite stands in for system_settings) and no Teams.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
require_once $root . '/includes/messaging/TeamsPackage.php';

$pass = 0; $fail = 0;
function ok(bool $c, string $what, string $detail = '') { global $pass, $fail; if ($c) { $pass++; echo "  ok   $what\n"; } else { $fail++; echo "  FAIL $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; } }

// ── the 1.17 rules (from MicrosoftTeams.schema.json) ────────────────────────
const TEAMS_117 = [
    'top' => ['$schema', 'accentColor', 'activities', 'authorization', 'bots', 'composeExtensions', 'configurableProperties', 'configurableTabs',
              'connectors', 'dashboardCards', 'defaultBlockUntilAdminAction', 'defaultGroupCapability', 'defaultInstallScope', 'description',
              'developer', 'devicePermissions', 'extensions', 'graphConnector', 'icons', 'id', 'isFullScreen', 'localizationInfo', 'manifestVersion',
              'meetingExtensionDefinition', 'name', 'permissions', 'publisherDocsUrl', 'showLoadingIndicator', 'staticTabs', 'subscriptionOffer',
              'supportedChannelTypes', 'validDomains', 'version', 'webApplicationInfo'],
    'top_required' => ['manifestVersion', 'version', 'id', 'developer', 'name', 'description', 'icons', 'accentColor'],
    'developer' => [['name', 'mpnId', 'websiteUrl', 'privacyUrl', 'termsOfUseUrl'], ['name', 'websiteUrl', 'privacyUrl', 'termsOfUseUrl'], ['name' => 32]],
    'name' => [['short', 'full'], ['short', 'full'], ['short' => 30, 'full' => 100]],
    'description' => [['short', 'full'], ['short', 'full'], ['short' => 80, 'full' => 4000]],
    'icons' => [['outline', 'color'], ['outline', 'color'], []],
    'bot' => [['botId', 'commandLists', 'configuration', 'isNotificationOnly', 'needsChannelSelector', 'scopes', 'supportsCalling', 'supportsFiles', 'supportsVideo'], ['botId', 'scopes']],
    'scopes' => ['team', 'personal', 'groupChat'],
    'permissions' => ['identity', 'messageTeamMembers'],
];

/** Every way $m breaks the rules above; [] when it meets them. */
function teams117Problems(array $m): array
{
    $p = [];
    foreach (array_diff(array_keys($m), TEAMS_117['top']) as $k) $p[] = "unknown top-level property '$k'";
    foreach (array_diff(TEAMS_117['top_required'], array_keys($m)) as $k) $p[] = "missing '$k'";
    foreach (['developer', 'name', 'description', 'icons'] as $obj) {
        [$allowed, $required, $max] = TEAMS_117[$obj];
        $o = $m[$obj] ?? [];
        foreach (array_diff(array_keys($o), $allowed) as $k) $p[] = "unknown '$obj.$k'";
        foreach (array_diff($required, array_keys($o)) as $k) $p[] = "missing '$obj.$k'";
        foreach ($max as $k => $n) if (isset($o[$k]) && mb_strlen((string)$o[$k]) > $n) $p[] = "'$obj.$k' is longer than $n";
    }
    foreach (($m['bots'] ?? []) as $i => $b) {
        foreach (array_diff(array_keys($b), TEAMS_117['bot'][0]) as $k) $p[] = "unknown 'bots[$i].$k'";
        foreach (array_diff(TEAMS_117['bot'][1], array_keys($b)) as $k) $p[] = "missing 'bots[$i].$k'";
        foreach (array_diff($b['scopes'] ?? [], TEAMS_117['scopes']) as $s) $p[] = "bad scope '$s'";
    }
    foreach (array_diff($m['permissions'] ?? [], TEAMS_117['permissions']) as $s) $p[] = "bad permission '$s'";
    if (!preg_match('/^#[0-9a-fA-F]{6}$/', (string)($m['accentColor'] ?? ''))) $p[] = 'accentColor is not #rrggbb';
    if (($m['manifestVersion'] ?? '') !== '1.17' || !str_contains((string)($m['$schema'] ?? ''), '/v1.17/')) $p[] = 'manifestVersion and $schema disagree';
    foreach (['websiteUrl', 'privacyUrl', 'termsOfUseUrl'] as $k) if (!str_starts_with((string)($m['developer'][$k] ?? ''), 'https://')) $p[] = "developer.$k is not https";
    return $p;
}

// ── build the real package ──────────────────────────────────────────────────
$conn = new PDO('sqlite::memory:');
$conn->exec("CREATE TABLE system_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT)");
$conn->exec("INSERT INTO system_settings VALUES ('messaging_public_base_url', 'https://desk.example.test')");
$appId = '0f8fad5b-d9cb-469f-a165-70867728950e';
$zip = tempnam(sys_get_temp_dir(), 'zzteams');
try {
    $name = teamsPackageBuild($conn, ['name' => 'ZZ Service Desk with a long name that goes past thirty characters', 'credentials' => ['app_id' => $appId]], $zip);
    $za = new ZipArchive();
    ok($za->open($zip) === true, "the package is a zip Teams can open ($name)");
    $entries = [];
    for ($i = 0; $i < $za->numFiles; $i++) $entries[] = $za->getNameIndex($i);
    sort($entries);
    ok($entries === ['color.png', 'manifest.json', 'outline.png'], 'it holds manifest.json and the two icons', implode(', ', $entries));
    $m = json_decode((string)$za->getFromName('manifest.json'), true);
    $za->close();
    ok(is_array($m), 'manifest.json is JSON');

    echo "\nAgainst the 1.17 schema\n";
    $problems = teams117Problems($m);
    ok($problems === [], 'the manifest meets it', implode('; ', $problems));
    ok(!array_key_exists('packageName', $m), 'no packageName (the property Teams refused)');
    ok($m['id'] === $appId && ($m['bots'][0]['botId'] ?? '') === $appId, 'id and botId are the Azure bot\'s app id');
    ok(mb_strlen($m['name']['short']) <= 30 && mb_strlen($m['developer']['name']) <= 32, 'a long channel name is cut to fit name.short and developer.name');

    echo "\nThe control\n";
    $old = $m + ['packageName' => 'com.freeitsm.' . str_replace('-', '', $appId)];
    $oldProblems = teams117Problems($old);
    ok(in_array("unknown top-level property 'packageName'", $oldProblems, true), 'the manifest as it was (with packageName) fails the same check');
} catch (Throwable $e) {
    ok(false, 'no exception', $e->getMessage());
} finally {
    @unlink($zip);
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
