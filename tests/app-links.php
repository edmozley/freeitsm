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
 *
 * Stage 2: My links (own only - another person's id never reaches them; switched off = none, and
 * refused); group editors (their group yes, another group no, roles and targets kept, ordering
 * leaves the rest of the list where it was); every change in the history with who made it; when
 * the portal Links page opens; and over HTTP the analyst's own endpoint, with its CSRF token.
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
// Stage 2: every change is recorded - note where the history stood, and remove what the test adds.
$auditFrom = appLinksPersonalReady($conn) ? (int)$conn->query("SELECT COALESCE(MAX(id), 0) FROM app_link_audit")->fetchColumn() : null;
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

    echo "\nMy links, group editors and the history (discussion #599 stage 2)\n";
    if (!appLinksPersonalReady($conn)) {
        echo "  (skipped: run Database Verification first)\n";
    } else {
        $wasPersonal = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'app_links_personal'")->fetchColumn();
        appLinksPersonalSet($conn, true);
        $editor = $person('editor'); $bystander = $person('bystander');

        // My links
        $m1 = appLinkPersonalSave($conn, 'analyst', $editor, ['name' => "ZZLINK Mine A $tag", 'url' => 'https://mine-a.example.test', 'colour' => 'green']);
        $m2 = appLinkPersonalSave($conn, 'analyst', $editor, ['name' => "ZZLINK Mine B $tag", 'url' => 'https://mine-b.example.test', 'colour' => 'navy']);
        check('my links: saved in the order added', array_column(appLinkPersonalList($conn, 'analyst', $editor), 'id') === [$m1, $m2]);
        appLinkPersonalOrder($conn, 'analyst', $editor, [$m2, $m1]);
        check('...and reordered', array_column(appLinkPersonalList($conn, 'analyst', $editor), 'id') === [$m2, $m1]);
        check('...seen by nobody else', appLinkPersonalList($conn, 'analyst', $bystander) === []);
        check('refused: changing someone else\'s link by its id', refusal(fn() => appLinkPersonalSave($conn, 'analyst', $bystander, ['id' => $m1, 'name' => 'hijack', 'url' => 'https://x.test'])) !== null);
        check('refused: deleting someone else\'s link by its id', refusal(fn() => appLinkPersonalDelete($conn, 'analyst', $bystander, $m1)) !== null);
        check('...and it is untouched', (appLinkPersonalList($conn, 'analyst', $editor)[1]['name'] ?? '') === "ZZLINK Mine A $tag");
        check('refused: an address that is not http or https', refusal(fn() => appLinkPersonalSave($conn, 'analyst', $editor, ['name' => 'ZZLINK js', 'url' => 'javascript:alert(1)'])) !== null);
        $pu = $ins("INSERT INTO users (email, display_name, created_at) VALUES (?, ?, UTC_TIMESTAMP())", ["zzlink.portalme.$tag@example.test", 'ZZLINK portalme']);
        $pm = appLinkPersonalSave($conn, 'user', $pu, ['name' => "ZZLINK Portal mine $tag", 'url' => 'https://pm.example.test', 'colour' => 'teal']);
        check('a portal person\'s own link is theirs, not an analyst\'s with the same number', array_column(appLinkPersonalList($conn, 'user', $pu), 'id') === [$pm]
              && !in_array($pm, array_column(appLinkPersonalList($conn, 'analyst', $pu), 'id'), true));
        appLinksPersonalSet($conn, false);
        check('switched off: nobody sees their own links (none deleted)', appLinkPersonalList($conn, 'analyst', $editor) === []
              && (int)$conn->query("SELECT COUNT(*) FROM app_link_personal WHERE analyst_id = $editor")->fetchColumn() === 2);
        check('...and none can be added', refusal(fn() => appLinkPersonalSave($conn, 'analyst', $editor, ['name' => 'ZZLINK off', 'url' => 'https://off.test'])) !== null);
        appLinksPersonalSet($conn, true);

        // Group editors
        $gA = appLinkGroupSave($conn, $admin, $default, ['name' => "ZZLINK Ed group A $tag"]);
        $gB = appLinkGroupSave($conn, $admin, $default, ['name' => "ZZLINK Ed group B $tag"]);
        check('refused: an editor who is not an analyst', refusal(fn() => appLinkGroupEditorsSet($conn, $admin, $default, $gA, [999999999])) !== null);
        appLinkGroupEditorsSet($conn, $admin, $default, $gA, [$editor]);
        check('an editor is named for one group', (appLinkGroupEditors($conn, $default)[$gA] ?? []) === [$editor] && !isset(appLinkGroupEditors($conn, $default)[$gB]));
        check('...and that is the group they look after', array_column(appLinkGroupsEditedBy($conn, $editor), 'id') === [$gA]);
        $before = appLinkSave($conn, $admin, $default, ['name' => "ZZLINK Before $tag", 'url' => 'https://before.example.test', 'colour' => 'slate']);
        $inA = appLinkSave($conn, $admin, $default, ['name' => "ZZLINK In A $tag", 'url' => 'https://a1.example.test', 'colour' => 'blue', 'group_id' => $gA, 'roles' => [$role]]);
        $inB = appLinkSave($conn, $admin, $default, ['name' => "ZZLINK In B $tag", 'url' => 'https://b1.example.test', 'colour' => 'blue', 'group_id' => $gB]);
        $new = appLinkEditorSave($conn, $editor, ['group_id' => $gA, 'name' => "ZZLINK Editor new $tag", 'url' => 'https://new.example.test', 'colour' => 'red', 'audience' => 'both', 'roles' => [$role]]);
        $after = appLinkSave($conn, $admin, $default, ['name' => "ZZLINK After $tag", 'url' => 'https://after.example.test', 'colour' => 'slate']);
        $byId = fn() => array_column(appLinksForCompany($conn, $default), null, 'id');
        check('an editor adds a link to their group', ($byId()[$new]['group_id'] ?? 0) === $gA && ($byId()[$new]['audience'] ?? '') === 'both');
        check('...but cannot set its roles (an administrator\'s decision)', ($byId()[$new]['roles'] ?? ['x']) === []);
        appLinkEditorSave($conn, $editor, ['group_id' => $gA, 'id' => $inA, 'name' => "ZZLINK In A renamed $tag", 'url' => 'https://a1.example.test', 'colour' => 'blue']);
        check('an editor changes a link in their group, and its roles are kept', ($byId()[$inA]['name'] ?? '') === "ZZLINK In A renamed $tag" && ($byId()[$inA]['roles'] ?? []) === [$role]);
        check('refused: adding to a group they do not look after', refusal(fn() => appLinkEditorSave($conn, $editor, ['group_id' => $gB, 'name' => 'ZZLINK sneak', 'url' => 'https://s.test'])) !== null);
        check('refused: changing a link in another group', refusal(fn() => appLinkEditorSave($conn, $editor, ['group_id' => $gA, 'id' => $inB, 'name' => 'ZZLINK moved', 'url' => 'https://b1.example.test'])) !== null);
        check('...it stays in its own group', ($byId()[$inB]['group_id'] ?? 0) === $gB);
        check('refused: deleting a link in another group', refusal(fn() => appLinkEditorDelete($conn, $editor, $inB)) !== null);
        check('refused: someone who looks after nothing', refusal(fn() => appLinkEditorSave($conn, $bystander, ['group_id' => $gA, 'name' => 'ZZLINK no', 'url' => 'https://n.test'])) !== null);
        $pos = fn() => array_map(fn($l) => $l['id'], appLinksForCompany($conn, $default));
        $was = $pos();
        appLinkEditorOrder($conn, $editor, $gA, [$new, $inA]);
        $now = $pos();
        check('an editor reorders their group', array_values(array_intersect($now, [$inA, $new])) === [$new, $inA], json_encode($now));
        check('...and nothing outside it moves', array_search($before, $now) === array_search($before, $was) && array_search($after, $now) === array_search($after, $was) && array_search($inB, $now) === array_search($inB, $was));
        check('refused: an order that leaves out a link', refusal(fn() => appLinkEditorOrder($conn, $editor, $gA, [$new])) !== null);
        appLinkEditorDelete($conn, $editor, $new);
        check('an editor deletes a link in their group', !isset($byId()[$new]));

        // The history
        $hist = appLinkHistory($conn, $default, 50);
        $edName = (string)$conn->query("SELECT full_name FROM analysts WHERE id = $editor")->fetchColumn();
        $did = fn(string $action, string $name) => (bool)array_filter($hist, fn($h) => $h['action'] === $action && $h['name'] === $name);
        $hist = appLinkHistory($conn, $default, 50);
        check('history: who added, changed and removed what', $did('link_added', "ZZLINK Editor new $tag") && $did('link_changed', "ZZLINK In A renamed $tag") && $did('link_removed', "ZZLINK Editor new $tag"), json_encode(array_slice($hist, 0, 6)));
        check('...naming the editor', (bool)array_filter($hist, fn($h) => $h['action'] === 'link_removed' && $h['who'] === $edName));
        check('...and the administrator\'s group changes', $did('group_added', "ZZLINK Ed group A $tag") && $did('editors_set', "ZZLINK Ed group A $tag"));

        // When the portal's Links page opens
        $loner = $ins("INSERT INTO users (email, display_name, created_at, tenant_id) VALUES (?, ?, UTC_TIMESTAMP(), ?)", ["zzlink.loner.$tag@example.test", 'ZZLINK loner', $otherTenant]);
        check('portal: a company that shares nothing on the portal - no Links page', appLinksPortalPage($conn, $loner)['open'] === false);
        $aimed = appLinkSave($conn, $admin, $otherTenant, ['name' => "ZZLINK Aimed $tag", 'url' => 'https://aimed.example.test', 'colour' => 'blue', 'audience' => 'portal', 'departments' => []]);
        $conn->prepare("INSERT INTO app_link_targets (link_id, target_type, target_value) VALUES (?, 'department', ?)")->execute([$aimed, "ZZLINK nobody here $tag"]);
        $pg = appLinksPortalPage($conn, $loner);
        check('...one portal link, aimed at others: the page opens for adding their own', $pg['open'] && $pg['can_add'] && $pg['shared'] === []);
        appLinksPersonalSet($conn, false);
        check('...but not with links of your own switched off', appLinksPortalPage($conn, $loner)['open'] === false);
        appLinksPersonalSet($conn, true);

        // Over HTTP: the analyst's own endpoint, with the session's CSRF token.
        if ($base !== '') {
            $csrf = bin2hex(random_bytes(32));
            $post = function (int $who, array $body) use ($base, $sessDir, $csrf): array {
                $sid = 'zzlinkm' . bin2hex(random_bytes(6));
                file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $who . ';analyst_name|s:2:"zz";is_admin|i:0;csrf_token|s:64:"' . $csrf . '";');
                $ch = curl_init("$base/api/myaccount/links.php");
                curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 30,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]]);
                // TRAP: no POSTFIELDS at all for a GET - setting it, even to null, makes curl send a POST.
                if ($body !== []) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body)]);
                $r = json_decode((string)curl_exec($ch), true) ?: [];
                @unlink("$sessDir/sess_$sid");
                return $r;
            };
            $r = $post($editor, []);
            check('HTTP: Preferences -> Links lists their own links and the group they look after',
                  ($r['success'] ?? false) && array_column($r['mine'] ?? [], 'id') === [$m2, $m1] && array_column($r['groups'] ?? [], 'id') === [$gA], json_encode($r));
            $r = $post($editor, ['action' => 'mine_save', 'name' => "ZZLINK Via HTTP $tag", 'url' => 'https://http.example.test', 'colour' => 'plum']);
            check('HTTP: adds one of their own', ($r['success'] ?? false) && in_array("ZZLINK Via HTTP $tag", array_column($r['mine'] ?? [], 'name'), true), json_encode($r));
            $r = $post($bystander, ['action' => 'mine_delete', 'id' => $m1]);
            check('HTTP: someone else cannot delete it', !($r['success'] ?? true));
            $r = $post($bystander, ['action' => 'edit_save', 'group_id' => $gA, 'name' => 'ZZLINK sneak', 'url' => 'https://s.test']);
            check('HTTP: nor add to a group they do not look after', !($r['success'] ?? true));
        }

        if ($wasPersonal === false) $conn->exec("DELETE FROM system_settings WHERE setting_key = 'app_links_personal'");
        else appLinksPersonalSet($conn, $wasPersonal !== '0');
    }

    // No links at all for a company = no tab (checked on the function the waffle asks).
    check('a company with no links gives nobody a tab', appLinksForCompany($conn, $otherTenant + 1000000) === []);
} finally {
    $conn->exec("DELETE FROM app_links WHERE name LIKE 'ZZLINK %'");
    if (appLinksPersonalReady($conn)) {
        $conn->exec("DELETE FROM app_link_personal WHERE name LIKE 'ZZLINK %'");
        if ($auditFrom !== null) $conn->exec("DELETE FROM app_link_audit WHERE id > " . (int)$auditFrom);
    }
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
