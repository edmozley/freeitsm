<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. Writes a ZZ578 directory provider, groups,
   people, an app and licences, and removes them in its finally block. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Licence seats filled from directory groups (GH #578).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> php tests/licence-seats-groups.php
 *
 *   - adding a group gives every active member a seat, marked with its group, even past
 *     the quantity (over shows red); a person in two groups gets one seat;
 *   - a member who already had a seat by hand gets no second one, and keeps it after
 *     leaving the group (decision 1);
 *   - after an import (syncProvider): a new member gets a seat; a leaver from the group,
 *     or a deactivated person, loses theirs - kept as an earlier holder, by Directory sync;
 *   - removing a group takes back its seats unless another of the licence's groups holds
 *     the person; a per-device licence refuses a group;
 *   - the licence window shows the groups, their member total and "from group";
 *   - a group seat cannot be removed by hand (the next import would give it back).
 *
 * @wiki Licence-Seats-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/software_seat_groups.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . json_encode($detail) : '') . "\n"; }
}

echo "\nLicence seats from directory groups (GH #578)\n" . str_repeat('=', 72) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "  SKIPPED - set FREEITSM_TEST_DATABASE.\n"; exit(0); }
if (!SoftwareSeatGroups::ready($conn)) { echo "  SKIPPED - run Database Verification first.\n"; exit(0); }

$tag = 'ZZ578' . bin2hex(random_bytes(3));
$tenant = (int)getDefaultTenantId($conn);
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$made = ['users' => [], 'groups' => [], 'providers' => [], 'apps' => [], 'licences' => []];

try {
    $conn->prepare("INSERT INTO auth_providers (display_name, protocol, issuer_url, client_id, graph_write_enabled)
                    VALUES (?, 'oidc', 'https://login.microsoftonline.com/11111111-1111-1111-1111-111111111111/v2.0', ?, 0)")
         ->execute(["$tag Entra", '22222222-2222-2222-2222-222222222222']);
    $prov = $made['providers'][] = (int)$conn->lastInsertId();
    $person = function (string $n) use ($conn, $tag, $tenant, &$made) {
        $conn->prepare("INSERT INTO users (email, display_name, is_active, tenant_id) VALUES (?, ?, 1, ?)")->execute(["$tag.$n@example.invalid", "$tag $n", $tenant]);
        return $made['users'][] = (int)$conn->lastInsertId();
    };
    $group = function (string $n, array $members) use ($conn, $prov, $tag, &$made) {
        $conn->prepare("INSERT INTO directory_groups (provider_id, external_id, display_name, member_count, is_active) VALUES (?, ?, ?, ?, 1)")
             ->execute([$prov, "$tag-$n", "$tag $n", count($members)]);
        $g = $made['groups'][] = (int)$conn->lastInsertId();
        foreach ($members as $m) $conn->prepare("INSERT INTO directory_group_members (group_id, user_id) VALUES (?, ?)")->execute([$g, $m]);
        return $g;
    };
    $ann = $person('ann'); $bob = $person('bob'); $cat = $person('cat'); $dan = $person('dan'); $eve = $person('eve');
    $design = $group('Designers', [$ann, $bob, $cat]);
    $mkt = $group('Marketing', [$cat, $dan]);

    $conn->prepare("INSERT INTO software_inventory_apps (display_name, publisher, source) VALUES (?, 'ZZ', 'manual')")->execute(["$tag Adobe"]);
    $app = $made['apps'][] = (int)$conn->lastInsertId();
    $lic = function (string $type, int $qty) use ($conn, $app, &$made) {
        $conn->prepare("INSERT INTO software_licences (app_id, licence_type, quantity, status) VALUES (?, ?, ?, 'Active')")->execute([$app, $type, $qty]);
        return $made['licences'][] = (int)$conn->lastInsertId();
    };
    $L = $lic('Per User', 2);
    $live = fn(int $l) => $conn->query("SELECT user_id, source_group_id FROM software_licence_assignments WHERE licence_id = $l AND removed_datetime IS NULL ORDER BY user_id")->fetchAll(PDO::FETCH_KEY_PAIR);

    // Bob already had a seat by hand.
    SoftwareSeats::assign($conn, $admin, $L, 'person', $bob);
    $r = SoftwareSeatGroups::addGroup($conn, $admin, $L, $design);
    $s = $live($L);
    ok('adding a group gives each member a seat, marked with the group', $r['added'] === 2 && (int)$s[$ann] === $design && (int)$s[$cat] === $design, [$r, $s]);
    ok('...past the quantity is filled, not refused', count($s) === 3);
    ok('a member with a seat given by hand gets no second one, and it stays hand-given', array_key_exists($bob, $s) && $s[$bob] === null);
    SoftwareSeatGroups::addGroup($conn, $admin, $L, $mkt);
    $s = $live($L);
    ok('a person in two groups has one seat', count($s) === 4 && array_key_exists($dan, $s), $s);
    $w = SoftwareSeats::forLicence($conn, $admin, $L);
    ok('the licence window lists the groups and their member total', count($w['groups']) === 2 && $w['group_members'] === 4 && $w['licence']['over'] === true, [$w['group_members'], $w['licence']['over']]);
    $annRow = array_values(array_filter($w['seats'], fn($x) => $x['holder_id'] === $ann))[0] ?? [];
    ok('...and says where a seat came from', ($annRow['from_group'] ?? null) === "$tag Designers", $annRow);
    $msg = '';
    try { SoftwareSeats::remove($conn, $admin, (int)$annRow['id']); } catch (Throwable $e) { $msg = $e->getMessage(); }
    ok('a group seat cannot be taken back by hand - the next import would only give it again', str_contains($msg, 'comes from the group'), $msg);

    // The directory changes: Eve joins Designers, Ann and Bob leave it, Dan is deactivated.
    $conn->prepare("INSERT INTO directory_group_members (group_id, user_id) VALUES (?, ?)")->execute([$design, $eve]);
    $conn->prepare("DELETE FROM directory_group_members WHERE group_id = ? AND user_id IN (?, ?)")->execute([$design, $ann, $bob]);
    $conn->prepare("UPDATE users SET is_active = 0 WHERE id = ?")->execute([$dan]);
    $r = SoftwareSeatGroups::syncProvider($conn, $prov);
    $s = $live($L);
    ok('after an import: a new member gets a seat', array_key_exists($eve, $s), $s);
    ok('...a person who left the group loses theirs', !array_key_exists($ann, $s));
    ok('...a person who left FreeITSM (deactivated) loses theirs', !array_key_exists($dan, $s));
    ok('...a hand-given seat is never taken back', array_key_exists($bob, $s));
    ok('...a person still in another group keeps theirs', array_key_exists($cat, $s));
    $gone = $conn->query("SELECT removed_by_analyst_id, source_group_id FROM software_licence_assignments WHERE licence_id = $L AND user_id = $ann")->fetch(PDO::FETCH_ASSOC);
    ok('the taken-back seat is kept as an earlier holder, by the directory sync', $gone && $gone['removed_by_analyst_id'] === null && (int)$gone['source_group_id'] === $design);
    ok('syncProvider counts what it did', $r['licences'] >= 1 && $r['added'] === 1 && $r['removed'] === 2, $r);

    // Removing a group: Cat is still in Marketing, Eve only in Designers.
    $r = SoftwareSeatGroups::removeGroup($conn, $admin, $L, $design);
    $s = $live($L);
    ok('removing a group takes back its seats', !array_key_exists($eve, $s), $s);
    ok('...but not a person another group still holds', array_key_exists($cat, $s));
    ok('...and never a hand-given seat', array_key_exists($bob, $s));

    $D = $lic('Per Device', 5);
    $msg = '';
    try { SoftwareSeatGroups::addGroup($conn, $admin, $D, $design); } catch (Throwable $e) { $msg = $e->getMessage(); }
    ok('a per-device licence refuses a group (people only)', str_contains($msg, 'per device'), $msg);
} catch (Throwable $e) {
    ok('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $in = fn(array $ids) => implode(',', array_map('intval', $ids ?: [0]));
    $conn->exec("DELETE FROM software_licence_assignments WHERE licence_id IN (" . $in($made['licences']) . ")");
    $conn->exec("DELETE FROM software_licence_groups WHERE licence_id IN (" . $in($made['licences']) . ")");
    $conn->exec("DELETE FROM software_licences WHERE id IN (" . $in($made['licences']) . ")");
    $conn->exec("DELETE FROM software_inventory_apps WHERE id IN (" . $in($made['apps']) . ")");
    $conn->exec("DELETE FROM directory_group_members WHERE group_id IN (" . $in($made['groups']) . ")");
    $conn->exec("DELETE FROM directory_groups WHERE id IN (" . $in($made['groups']) . ")");
    $conn->exec("DELETE FROM auth_providers WHERE id IN (" . $in($made['providers']) . ")");
    $conn->exec("DELETE FROM users WHERE id IN (" . $in($made['users']) . ")");
    $left = (int)$conn->query("SELECT (SELECT COUNT(*) FROM users WHERE email LIKE '$tag%') + (SELECT COUNT(*) FROM directory_groups WHERE display_name LIKE '$tag%')")->fetchColumn();
    ok('everything it made is gone again', $left === 0, $left);
}

echo "\n" . str_repeat('-', 72) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
