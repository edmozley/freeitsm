<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * People groups that include directory groups (#659 follow-up) - PeopleGroupDirectory and
 * api/tickets/user_groups.php.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest php tests/people-group-directory.php
 *
 * Two made-up directory groups (Research: Ann, Ben; Funding: Ben, Cat) and a People group with
 * Dan added BY HAND:
 *   - including Research copies Ann and Ben in, marked with Research; Dan untouched;
 *   - an inactive person is not copied; an included group the import no longer finds brings no one;
 *   - including Funding adds Cat (Ben is already there); taking Research off removes Ann, keeps
 *     Ben (re-marked with Funding);
 *   - someone leaving the directory group is taken out at the next import (syncProvider);
 *   - a hand-added member who is also in an included group keeps their place after leaving it;
 *   - the endpoint: get lists the directory groups and each member's source; remove_member of
 *     a copied member is refused with the group's name; add_member of a copied member makes
 *     them hand-added; add/remove_directory_group work; searching finds by name.
 * ZZPGD rows, deleted in finally.
 */
chdir(__DIR__ . '/..');
$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void { global $pass, $fail; echo ($ok ? '  [PASS] ' : '  [FAIL] ') . $what . ($ok || $detail === '' ? '' : "  <- $detail") . "\n"; $ok ? $pass++ : $fail++; }

$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected) { echo "(skipped: set FREEITSM_TEST_DATABASE)\n"; exit(0); }
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/services/people_group_directory.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: config.php does not use $expected)\n"; exit(0); }
if (!PeopleGroupDirectory::ready($conn)) { echo "(skipped: run Database Verification first)\n"; exit(1); }

$tag = strtoupper(bin2hex(random_bytes(2)));
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$made = ['users' => [], 'dirs' => [], 'group' => 0, 'provider' => 0];

/** Members of the People group: user_id => source_dir_group_id (null = by hand). */
function members(PDO $conn, int $gid): array {
    $st = $conn->prepare("SELECT member_id, source_dir_group_id FROM knowledge_user_group_members WHERE group_id = ? AND member_type = 'user'");
    $st->execute([$gid]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['member_id']] = $r['source_dir_group_id'] === null ? null : (int)$r['source_dir_group_id'];
    ksort($out);
    return $out;
}

try {
    $conn->prepare("INSERT INTO auth_providers (display_name, issuer_url, client_id, protocol) VALUES (?, 'https://zz.example.test', 'zz', 'oidc')")->execute(["ZZPGD $tag"]);
    $made['provider'] = $prov = (int)$conn->lastInsertId();
    $user = function (string $n, int $active = 1) use ($conn, $tag, &$made) {
        $conn->prepare("INSERT INTO users (email, display_name, is_active) VALUES (?, ?, ?)")->execute([strtolower("zzpgd-$n-$tag@example.test"), "ZZPGD $n", $active]);
        return $made['users'][] = (int)$conn->lastInsertId();
    };
    $ann = $user('ann'); $ben = $user('ben'); $cat = $user('cat'); $dan = $user('dan'); $old = $user('old', 0);
    $dir = function (string $n) use ($conn, $prov, $tag, &$made) {
        $conn->prepare("INSERT INTO directory_groups (provider_id, external_id, display_name) VALUES (?, ?, ?)")->execute([$prov, "zz-$n-$tag", "ZZPGD $n $tag"]);
        return $made['dirs'][] = (int)$conn->lastInsertId();
    };
    $research = $dir('Research'); $funding = $dir('Funding');
    $in = fn(int $g, int $u) => $conn->prepare("INSERT INTO directory_group_members (group_id, user_id) VALUES (?, ?)")->execute([$g, $u]);
    $in($research, $ann); $in($research, $ben); $in($research, $old); $in($funding, $ben); $in($funding, $cat);
    $conn->prepare("INSERT INTO knowledge_user_groups (name, is_active) VALUES (?, 1)")->execute(["ZZPGD People $tag"]);
    $made['group'] = $gid = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO knowledge_user_group_members (group_id, member_type, member_id) VALUES (?, 'user', ?)")->execute([$gid, $dan]);

    echo "\nThe copy\n";
    $r = PeopleGroupDirectory::addLink($conn, $admin, $gid, $research);
    $m = members($conn, $gid);
    check('including Research copies Ann and Ben in, marked with it', ($m[$ann] ?? 0) === $research && ($m[$ben] ?? 0) === $research && $r['added'] === 2, json_encode([$m, $r]));
    check('a member added by hand (Dan) is untouched', array_key_exists($dan, $m) && $m[$dan] === null);
    check('an inactive person in the directory group is not copied', !array_key_exists($old, $m));
    $r = PeopleGroupDirectory::addLink($conn, $admin, $gid, $funding);
    $m = members($conn, $gid);
    check('including Funding adds Cat only (Ben is already there)', $r['added'] === 1 && ($m[$cat] ?? 0) === $funding, json_encode([$m, $r]));
    $r = PeopleGroupDirectory::removeLink($conn, $gid, $research);
    $m = members($conn, $gid);
    check('taking Research off removes Ann', !array_key_exists($ann, $m), json_encode($m));
    check('...keeps Ben, now marked with Funding', ($m[$ben] ?? 0) === $funding, json_encode($m));
    check('...and Dan, added by hand', array_key_exists($dan, $m) && $m[$dan] === null);
    $links = PeopleGroupDirectory::linksFor($conn, $gid);
    check('the group lists Funding, with its 2 people', count($links) === 1 && $links[0]['id'] === $funding && $links[0]['members'] === 2, json_encode($links));

    echo "\nAfter a directory import\n";
    $conn->prepare("DELETE FROM directory_group_members WHERE group_id = ? AND user_id = ?")->execute([$funding, $cat]);
    $conn->prepare("INSERT INTO directory_group_members (group_id, user_id) VALUES (?, ?)")->execute([$funding, $dan]);
    $r = PeopleGroupDirectory::syncProvider($conn, $prov);
    $m = members($conn, $gid);
    check('someone who left the directory group is taken out', !array_key_exists($cat, $m) && $r['removed'] === 1, json_encode([$m, $r]));
    check('a hand-added member who is also in it stays hand-added', array_key_exists($dan, $m) && $m[$dan] === null, json_encode($m));
    $conn->prepare("DELETE FROM directory_group_members WHERE group_id = ? AND user_id = ?")->execute([$funding, $dan]);
    PeopleGroupDirectory::syncProvider($conn, $prov);
    check('...and keeps their place after leaving it', array_key_exists($dan, members($conn, $gid)));
    $conn->prepare("UPDATE directory_groups SET is_active = 0 WHERE id = ?")->execute([$funding]);
    PeopleGroupDirectory::syncProvider($conn, $prov);
    $m = members($conn, $gid);
    check('a directory group the import no longer finds brings no one', !array_key_exists($ben, $m) && array_key_exists($dan, $m), json_encode($m));
    $conn->prepare("UPDATE directory_groups SET is_active = 1 WHERE id = ?")->execute([$funding]);

    $base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
    if ($base !== '') {
        echo "\nThe endpoint (Tickets -> Users -> Groups)\n";
        $sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp'), '/');
        $sid = 'zzpgd' . bin2hex(random_bytes(6)); $tok = bin2hex(random_bytes(32));
        file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:5:"ZZPGD";is_admin|i:1;csrf_token|s:64:"' . $tok . '";');
        $call = function (string $method, string $q, ?array $body = null) use ($base, $sid, $tok) {
            $ch = curl_init("$base/api/tickets/user_groups.php$q");
            $h = ['X-CSRF-Token: ' . $tok];
            if ($body !== null) { $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 30]);
            return json_decode((string)curl_exec($ch), true) ?: [];
        };
        $s = $call('GET', '?action=search_directory_groups&q=' . rawurlencode("ZZPGD Research $tag"));
        check('search finds a directory group by name', ($s['results'][0]['id'] ?? 0) === $research, json_encode($s));
        $a = $call('POST', '', ['action' => 'add_directory_group', 'id' => $gid, 'directory_group_id' => $research]);
        check('add_directory_group copies its people in', !empty($a['success']) && $a['added'] === 2, json_encode($a));
        $g = $call('GET', '?action=get&id=' . $gid);
        $byId = []; foreach ($g['members'] ?? [] as $mm) $byId[(int)$mm['member_id']] = $mm;
        check('get lists the directory groups', count($g['directory_groups'] ?? []) === 2 && !empty($g['directory_available']), json_encode($g['directory_groups'] ?? null));
        check('get says where a copied member came from (and not for a hand-added one)', ($byId[$ann]['from_directory_group'] ?? '') === "ZZPGD Research $tag" && empty($byId[$dan]['from_directory_group']), json_encode([$byId[$ann] ?? null, $byId[$dan] ?? null]));
        $rm = $call('POST', '', ['action' => 'remove_member', 'id' => $gid, 'member_type' => 'user', 'member_id' => $ann]);
        check('removing a copied member is refused, naming the group', empty($rm['success']) && strpos($rm['error'] ?? '', "ZZPGD Research $tag") !== false && array_key_exists($ann, members($conn, $gid)), json_encode($rm));
        $ad = $call('POST', '', ['action' => 'add_member', 'id' => $gid, 'member_type' => 'user', 'member_id' => $ann]);
        check('adding a copied member by hand makes them hand-added', !empty($ad['success']) && array_key_exists($ann, members($conn, $gid)) && members($conn, $gid)[$ann] === null, json_encode([$ad, members($conn, $gid)]));
        $rd = $call('POST', '', ['action' => 'remove_directory_group', 'id' => $gid, 'directory_group_id' => $research]);
        $m = members($conn, $gid);
        check('remove_directory_group: Ann (now hand-added) stays', !empty($rd['success']) && array_key_exists($ann, $m), json_encode([$rd, $m]));
        @unlink("$sessDir/sess_$sid");
    }
} finally {
    if ($made['group']) {
        $conn->exec("DELETE FROM people_group_directory_links WHERE group_id = " . (int)$made['group']);
        $conn->exec("DELETE FROM knowledge_user_group_members WHERE group_id = " . (int)$made['group']);
        $conn->exec("DELETE FROM knowledge_user_groups WHERE id = " . (int)$made['group']);
    }
    foreach ($made['dirs'] as $d) { $conn->exec("DELETE FROM directory_group_members WHERE group_id = " . (int)$d); $conn->exec("DELETE FROM directory_groups WHERE id = " . (int)$d); }
    foreach ($made['users'] as $u) $conn->exec("DELETE FROM users WHERE id = " . (int)$u);
    if ($made['provider']) $conn->exec("DELETE FROM auth_providers WHERE id = " . (int)$made['provider']);
    $left = (int)$conn->query("SELECT COUNT(*) FROM users WHERE email LIKE 'zzpgd-%'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM directory_groups WHERE display_name LIKE 'ZZPGD %'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM knowledge_user_groups WHERE name LIKE 'ZZPGD %'")->fetchColumn();
    check('cleaned up', $left === 0, "$left left");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
