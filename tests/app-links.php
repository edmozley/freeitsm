<?php
/* 🔴 NEVER OVER THE WEB. See tests/web-exposure-guard.php. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * The app launcher's Links tab (GH #591) - includes/app_links.php, api/system/app_links.php
 * and the waffle menu.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest php tests/app-links.php
 *
 * Only http/https addresses (javascript:, data:, a relative path refused); only built-in icons
 * and palette colours; the order kept; a link limited to a role shows only to holders of it
 * (and to administrators); another company's links never show; no links = no tab on the page,
 * one link = the tab, opened in a new tab with noopener. ZZLINK rows, deleted in finally.
 *
 * Discussion #599: the palette is handed the same links as the tab; groups (deleting one keeps its
 * links); refused group / audience / location / department; who sees a portal link - a location
 * reaches everywhere inside it, departments match in any case, both types must match, never
 * another company's - and analysts never see a portal-only link; over HTTP the portal Links page
 * and its menu item for someone with links, and home for someone without.
 */
chdir(__DIR__ . '/..');
$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void { global $pass, $fail; echo ($ok ? '  [PASS] ' : '  [FAIL] ') . $what . ($ok || $detail === '' ? '' : "  <- $detail") . "\n"; $ok ? $pass++ : $fail++; }
function refusal(callable $fn): ?string { try { $fn(); return null; } catch (ServiceError $e) { return $e->getMessage(); } }

$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected) { echo "(skipped: set FREEITSM_TEST_DATABASE)\n"; exit(0); }
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/app_links.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: config.php does not use $expected)\n"; exit(0); }
if (!appLinksReady($conn)) { echo "(skipped: run Database Verification first)\n"; exit(1); }

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$default = getDefaultTenantId($conn);
$tag = bin2hex(random_bytes(3));
$analysts = []; $roles = []; $otherTenant = null;
// The links that were there before, so the test can tell its own apart and leave them alone.
$before = array_map('intval', $conn->query("SELECT id FROM app_links")->fetchAll(PDO::FETCH_COLUMN));

try {
    echo "\nWhat a link may be\n";
    check('a javascript: address is refused', refusal(fn() => appLinkSave($conn, $admin, $default, ['name' => 'ZZLINK x', 'url' => 'javascript:alert(1)'])) !== null);
    check('a data: address is refused', refusal(fn() => appLinkSave($conn, $admin, $default, ['name' => 'ZZLINK x', 'url' => 'data:text/html,hi'])) !== null);
    check('a relative path is refused', refusal(fn() => appLinkSave($conn, $admin, $default, ['name' => 'ZZLINK x', 'url' => '/system/'])) !== null);
    check('an address with a quote in it is refused', refusal(fn() => appLinkSave($conn, $admin, $default, ['name' => 'ZZLINK x', 'url' => 'https://x.test/"onmouseover="a'])) !== null);
    check('an icon that is not built in is refused', refusal(fn() => appLinkSave($conn, $admin, $default, ['name' => 'ZZLINK x', 'url' => 'https://x.test', 'icon' => '<svg>'])) !== null);
    check('a colour that is not in the palette is refused', refusal(fn() => appLinkSave($conn, $admin, $default, ['name' => 'ZZLINK x', 'url' => 'https://x.test', 'colour' => '#ff0000'])) !== null);
    check('a name is needed', refusal(fn() => appLinkSave($conn, $admin, $default, ['name' => '  ', 'url' => 'https://x.test'])) !== null);

    // The TRAP in appLinkGradient(): a first load inside the function once turned every colour slate.
    check('each colour has its own gradient, not all slate', appLinkGradient('blue') !== appLinkGradient('slate') && count(array_unique(array_map(fn($k) => implode(',', appLinkGradient($k)), array_keys(APP_LINK_COLOURS)))) === count(APP_LINK_COLOURS));

    echo "\nSaving, order and roles\n";
    $vault = appLinkSave($conn, $admin, $default, ['name' => "ZZLINK Vault $tag", 'url' => 'https://vault.example.test', 'icon' => 'lock', 'colour' => 'navy']);
    $portal = appLinkSave($conn, $admin, $default, ['name' => "ZZLINK Portal $tag", 'url' => 'http://portal.example.test/admin', 'icon' => '', 'colour' => 'teal']);
    $mine = array_values(array_filter(appLinksForCompany($conn, $default), fn($l) => !in_array($l['id'], $before, true)));
    check('saved, in the order added, with icon / no icon and colour', array_column($mine, 'id') === [$vault, $portal] && $mine[0]['icon'] === 'lock' && $mine[1]['icon'] === null && $mine[1]['colour'] === 'teal', json_encode($mine));
    appLinkOrder($conn, $default, array_merge([$portal, $vault], $before));
    $mine = array_values(array_filter(appLinksForCompany($conn, $default), fn($l) => !in_array($l['id'], $before, true)));
    check('the order is changed', array_column($mine, 'id') === [$portal, $vault], json_encode(array_column($mine, 'id')));

    $conn->prepare("INSERT INTO rbac_roles (name, is_active) VALUES (?, 1)")->execute(["ZZLINK role $tag"]);
    $role = $roles[] = (int)$conn->lastInsertId();
    appLinkSave($conn, $admin, $default, ['id' => $portal, 'name' => "ZZLINK Portal $tag", 'url' => 'http://portal.example.test/admin', 'colour' => 'teal', 'roles' => [$role, 999999999]]);
    $p = array_values(array_filter(appLinksForCompany($conn, $default), fn($l) => $l['id'] === $portal))[0] ?? [];
    check('a link limited to a role (a role that does not exist dropped)', ($p['roles'] ?? null) === [$role], json_encode($p));
    $person = function (string $who) use ($conn, $tag, &$analysts) {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_tenants, can_access_all_modules) VALUES (?, '!', ?, ?, 1, 0, 1, 1)")
             ->execute(["zzlink_{$who}_$tag", "ZZLINK $who", "zzlink_{$who}_$tag@example.com"]);
        return $analysts[] = (int)$conn->lastInsertId();
    };
    $holder = $person('holder'); $other = $person('other');
    $conn->prepare("INSERT INTO rbac_analyst_roles (analyst_id, role_id) VALUES (?, ?)")->execute([$holder, $role]);
    $_SESSION = [];
    $ids = fn(int $a) => array_values(array_filter(array_column(appLinksForAnalyst($conn, $a), 'id'), fn($i) => !in_array($i, $before, true)));
    check('the role holder sees both', $ids($holder) === [$portal, $vault], json_encode($ids($holder)));
    check('someone without the role sees only the open one', $ids($other) === [$vault], json_encode($ids($other)));
    check('an administrator sees every link', $ids($admin) === [$portal, $vault], json_encode($ids($admin)));

    echo "\nPer company\n";
    $conn->prepare("INSERT INTO tenants (name, is_default, is_active) VALUES (?, 0, 1)")->execute(["ZZLINK Co $tag"]);
    $otherTenant = (int)$conn->lastInsertId();
    $theirs = appLinkSave($conn, $admin, $otherTenant, ['name' => "ZZLINK Theirs $tag", 'url' => 'https://theirs.example.test', 'colour' => 'red']);
    check('another company\'s link is not in this company\'s list', !in_array($theirs, array_column(appLinksForCompany($conn, $default), 'id'), true)
          && in_array($theirs, array_column(appLinksForCompany($conn, $otherTenant), 'id'), true));
    check('...and cannot be deleted from this company', refusal(fn() => appLinkDelete($conn, $default, $theirs)) !== null);

    echo "\nThe app launcher\n";
    $sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp'), '/');
    $base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
    if ($base !== '') {
        $page = function (int $analyst) use ($base, $sessDir): string {
            $sid = 'zzlink' . bin2hex(random_bytes(6));
            file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $analyst . ';analyst_name|s:6:"ZZLINK";is_admin|i:0;');
            $ch = curl_init("$base/tasks/");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 30, CURLOPT_FOLLOWLOCATION => false]);
            $html = (string)curl_exec($ch);
            @unlink("$sessDir/sess_$sid");
            return $html;
        };
        $html = $page($other);
        check('a page shows the Links tab and the link, opening in a new tab with noopener',
              str_contains($html, 'data-waffle-tab="links"') && str_contains($html, 'href="https://vault.example.test"') && str_contains($html, 'rel="noopener noreferrer"'), substr(strip_tags($html), 0, 200));
        check('...and not the link limited to a role they do not hold', !str_contains($html, 'portal.example.test'));
    }
    // Discussion #599: Ctrl+K is handed exactly the links the tab shows.
    if ($base !== '') {
        $cp = preg_match('/window\.CP_LINKS = (\[.*?\]);/s', $html, $cm) ? (json_decode($cm[1], true) ?: []) : null;
        $cpNames = array_column((array)$cp, 'name');
        check('the command palette is handed the link they see', is_array($cp) && in_array("ZZLINK Vault $tag", $cpNames, true), json_encode($cpNames));
        check('...and not the one limited to a role they do not hold', is_array($cp) && !in_array("ZZLINK Portal $tag", $cpNames, true));
    }

    echo "\nGroups, descriptions and the portal (discussion #599)\n";
    if (!appLinksGroupsReady($conn)) {
        echo "  (skipped: run Database Verification first)\n";
    } else {
        $grp = appLinkGroupSave($conn, $admin, $default, ['name' => "ZZLINK HR $tag"]);
        $dep = "ZZLINK Sales $tag";
        $ins = fn(string $sql, array $a) => ($conn->prepare($sql)->execute($a) ? (int)$conn->lastInsertId() : 0);
        $site = $ins("INSERT INTO asset_locations (name, parent_id, tenant_id, display_order) VALUES (?, NULL, NULL, 0)", ["ZZLINK Site $tag"]);
        $room = $ins("INSERT INTO asset_locations (name, parent_id, tenant_id, display_order) VALUES (?, ?, NULL, 0)", ["ZZLINK Room $tag", $site]);
        $user = fn(string $who, ?string $d, ?int $loc, ?int $t = null) => $ins(
            "INSERT INTO users (email, display_name, created_at, department, location_id, tenant_id) VALUES (?, ?, UTC_TIMESTAMP(), ?, ?, ?)",
            ["zzlink.$who.$tag@example.test", "ZZLINK $who", $d, $loc, $t]);
        $salesRoom = $user('salesroom', $dep, $room);
        $salesNone = $user('salesnone', strtolower($dep), null);            // the same department, written in lower case
        $otherRoom = $user('otherroom', "ZZLINK Other $tag", $room);
        $otherCo   = $user('otherco', $dep, null, $otherTenant);

        check('refused: a group of no company of theirs', refusal(fn() => appLinkSave($conn, $admin, $default, ['name' => 'ZZLINK x', 'url' => 'https://x.test', 'group_id' => 999999999])) !== null);
        check('refused: an audience that is not one of the three', refusal(fn() => appLinkSave($conn, $admin, $default, ['name' => 'ZZLINK x', 'url' => 'https://x.test', 'audience' => 'everyone'])) !== null);
        check('refused: a department nobody has', refusal(fn() => appLinkSave($conn, $admin, $default, ['name' => 'ZZLINK x', 'url' => 'https://x.test', 'audience' => 'portal', 'departments' => ["ZZLINK nobody $tag"]])) !== null);
        check('refused: a location that does not exist', refusal(fn() => appLinkSave($conn, $admin, $default, ['name' => 'ZZLINK x', 'url' => 'https://x.test', 'audience' => 'portal', 'locations' => [999999999]])) !== null);

        $hr   = appLinkSave($conn, $admin, $default, ['name' => "ZZLINK Payslips $tag", 'url' => 'https://pay.example.test', 'colour' => 'green', 'group_id' => $grp,
                                                     'description' => 'Your monthly payslips', 'audience' => 'portal', 'departments' => [$dep]]);
        $atSite = appLinkSave($conn, $admin, $default, ['name' => "ZZLINK Site wifi $tag", 'url' => 'https://wifi.example.test', 'colour' => 'blue', 'audience' => 'both', 'locations' => [$site]]);
        $both = appLinkSave($conn, $admin, $default, ['name' => "ZZLINK Sales at site $tag", 'url' => 'https://ss.example.test', 'colour' => 'blue', 'audience' => 'portal', 'locations' => [$site], 'departments' => [$dep]]);
        $l = array_values(array_filter(appLinksForCompany($conn, $default), fn($x) => $x['id'] === $hr))[0] ?? [];
        check('a link keeps its group, description, audience and department', ($l['group_id'] ?? 0) === $grp && ($l['description'] ?? '') === 'Your monthly payslips' && ($l['audience'] ?? '') === 'portal' && ($l['departments'] ?? []) === [$dep], json_encode($l));

        $sees = fn(int $u) => array_values(array_intersect(array_column(appLinksForPortalUser($conn, $u)['links'], 'id'), [$hr, $atSite, $both]));
        check('in the department, in a room of the site: all three (a site reaches its rooms)', $sees($salesRoom) === [$hr, $atSite, $both], json_encode($sees($salesRoom)));
        check('in the department (written in lower case), no location: only the department\'s', $sees($salesNone) === [$hr], json_encode($sees($salesNone)));
        check('another department, in the room: only the site\'s', $sees($otherRoom) === [$atSite], json_encode($sees($otherRoom)));
        check('another company, same department: none of them', $sees($otherCo) === [], json_encode($sees($otherCo)));
        check('...the groups come with the links', in_array($grp, array_column(appLinksForPortalUser($conn, $salesRoom)['groups'], 'id'), true));
        $an = array_column(appLinksForAnalyst($conn, $other), 'id');
        check('analysts: a portal-only link is not in the launcher, a "both" link is', !in_array($hr, $an, true) && !in_array($both, $an, true) && in_array($atSite, $an, true), json_encode($an));

        if ($base !== '') {
            $portal = function (int $uid, string $path) use ($base, $sessDir, $conn): array {
                $sid = 'zzlinkp' . bin2hex(random_bytes(6));
                $em = (string)$conn->query("SELECT email FROM users WHERE id = $uid")->fetchColumn();
                file_put_contents("$sessDir/sess_$sid", 'ss_user_id|i:' . $uid . ';ss_user_name|s:6:"ZZLINK";ss_user_email|s:' . strlen($em) . ':"' . $em . '";');
                $ch = curl_init("$base/self-service/$path");
                curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 30, CURLOPT_FOLLOWLOCATION => false, CURLOPT_HEADER => true]);
                $r = (string)curl_exec($ch);
                $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                @unlink("$sessDir/sess_$sid");
                return [$code, $r];
            };
            [$code, $r] = $portal($salesRoom, 'links.php');
            check('HTTP: the portal Links page lists their links, opening in a new tab', $code === 200 && str_contains($r, "ZZLINK Payslips $tag") && str_contains($r, 'Your monthly payslips') && str_contains($r, 'rel="noopener noreferrer"'), "code=$code");
            check('...under the group\'s heading', str_contains($r, "ZZLINK HR $tag"));
            [$code, $r] = $portal($salesRoom, 'index.php');
            check('...and the menu offers Links', $code === 200 && str_contains($r, 'href="links.php"'), "code=$code");
            [$code, $r] = $portal($otherCo, 'links.php');
            check('HTTP: someone with no portal links is sent home', $code === 302 && preg_match('/Location: index\.php/i', $r), "code=$code");
            [$code, $r] = $portal($otherCo, 'index.php');
            check('...and their menu has no Links', $code === 200 && !str_contains($r, 'href="links.php"'), "code=$code");
        }

        appLinkGroupDelete($conn, $default, $grp);
        $l = array_values(array_filter(appLinksForCompany($conn, $default), fn($x) => $x['id'] === $hr))[0] ?? [];
        check('deleting a group keeps its links, ungrouped', $l && $l['group_id'] === null, json_encode($l));
    }

    // No links at all for a company = no tab (checked on the function the waffle asks).
    check('a company with no links gives nobody a tab', appLinksForCompany($conn, $otherTenant + 1000000) === []);
} finally {
    $conn->exec("DELETE FROM app_links WHERE name LIKE 'ZZLINK %'");
    if (appLinksGroupsReady($conn)) {
        $conn->exec("DELETE FROM app_link_groups WHERE name LIKE 'ZZLINK %'");
        $conn->exec("DELETE t FROM app_link_targets t LEFT JOIN app_links l ON l.id = t.link_id WHERE l.id IS NULL");
    }
    $conn->exec("DELETE FROM users WHERE email LIKE 'zzlink.%'");
    $conn->exec("DELETE FROM asset_locations WHERE name LIKE 'ZZLINK %' AND parent_id IS NOT NULL");
    $conn->exec("DELETE FROM asset_locations WHERE name LIKE 'ZZLINK %'");
    foreach ($analysts as $a) { $conn->prepare("DELETE FROM rbac_analyst_roles WHERE analyst_id = ?")->execute([$a]); $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$a]); }
    foreach ($roles as $r) $conn->prepare("DELETE FROM rbac_roles WHERE id = ?")->execute([$r]);
    if ($otherTenant) $conn->prepare("DELETE FROM tenants WHERE id = ?")->execute([$otherTenant]);
    $left = (int)$conn->query("SELECT COUNT(*) FROM app_links WHERE name LIKE 'ZZLINK %'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM app_link_roles r LEFT JOIN app_links l ON l.id = r.link_id WHERE l.id IS NULL")->fetchColumn();
    check('cleaned up', $left === 0, "$left left");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
