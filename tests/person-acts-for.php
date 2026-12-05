<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * "May also raise requests for" - a person who raises requests for several
 * companies (GH #398).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<install> php tests/person-acts-for.php
 *
 * Part 1, in a transaction always rolled back: the portal's company list offers the
 * person's own company, the ones they may also raise for (kind 'for') and those that
 * support theirs (kind 'with'); the ticket goes to the one chosen only if it was
 * offered; a retired company is not offered; their own company is never on the list;
 * a merge moves the list; a delete removes it.
 * Part 2, through the screens' endpoint and the REST API, over ZZ398 records removed
 * at the end: the person editor saves and reads the list; PATCH /users/{id} replaces
 * it; a key not scoped to a company cannot add it.
 *
 * @wiki Person-In-Several-Companies-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/tenancy.php';
require_once __DIR__ . '/../includes/tenant_support.php';
require_once __DIR__ . '/../includes/self_service_ticket_types.php';
require_once __DIR__ . '/../includes/user_acts_for.php';
require_once __DIR__ . '/../includes/user_emails.php';
require_once __DIR__ . '/../includes/users.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}

echo "\nMay also raise requests for (GH #398)\n" . str_repeat('=', 72) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') {
    exit("Set FREEITSM_TEST_DATABASE and FREEITSM_TEST_URL (a throwaway install).\n");
}
if (!userActsForReady($conn)) { echo "  SKIP  run Database Verification first: no user_acts_for\n"; exit(0); }
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$tag = 'ZZ398' . strtoupper(bin2hex(random_bytes(2)));
$ids = fn(array $list) => array_map(fn($x) => $x['id'], $list);

// ── Part 1: the rules, rolled back ──────────────────────────────────────────
echo "\nThe rules (rolled back):\n";
$conn->beginTransaction();
try {
    $co = function (string $name, int $active = 1) use ($conn, $tag): int {
        $conn->prepare("INSERT INTO tenants (name, is_default, is_active) VALUES (?, 0, ?)")->execute(["$tag $name", $active]);
        return (int)$conn->lastInsertId();
    };
    $a = $co('Head office'); $b = $co('Satellite B'); $c = $co('Satellite C'); $old = $co('Retired', 0); $sup = $co('Supporter');
    $conn->prepare("INSERT INTO users (email, display_name, tenant_id, is_active) VALUES (?, ?, ?, 1)")->execute(["p@$tag.example", "$tag Payer", $a]);
    $u = (int)$conn->lastInsertId();

    ok('nobody on a list: no picker, as before', selfServiceRaiseWithCompanies($conn, $a, $u) === []);
    $r = userActsForSet($conn, $admin, $u, [$b, $c, $old, $a]);
    ok('their own company is never added', !in_array($a, $r['added'], true) && count($r['added']) === 3, json_encode($r));
    $offer = selfServiceRaiseWithCompanies($conn, $a, $u);
    ok('the portal offers their own first, then those they raise for (a retired one left out)',
        $ids($offer) === [$a, $b, $c] && $offer[0]['kind'] === 'own' && $offer[1]['kind'] === 'for', json_encode($offer));
    ok('a ticket for B goes to B', selfServiceTicketTenant($conn, $u, $b) === $b);
    ok('...one for a company not offered goes to their own', selfServiceTicketTenant($conn, $u, $sup) === $a && selfServiceTicketTenant($conn, $u, $old) === $a);
    if (tenantSupportReady($conn)) {
        $conn->prepare("INSERT INTO tenant_support_links (supporter_tenant_id, supported_tenant_id, portal_raise) VALUES (?, ?, 1)")->execute([$sup, $a]);
        $offer = selfServiceRaiseWithCompanies($conn, $a, $u);
        ok('a company supporting theirs (#228) is offered too, as "with"', end($offer)['id'] === $sup && end($offer)['kind'] === 'with', json_encode($offer));
    }
    ok('the change is in the person\'s audit', (int)$conn->query("SELECT COUNT(*) FROM user_audit WHERE user_id = $u AND field_name = 'May also raise requests for'")->fetchColumn() === 1);
    userActsForSet($conn, $admin, $u, [$b]);
    ok('saving the list replaces it', $ids(userActsFor($conn, $u)) === [$b]);

    $conn->prepare("INSERT INTO users (email, display_name, tenant_id, is_active) VALUES (?, ?, ?, 1)")->execute(["k@$tag.example", "$tag Kept", $a]);
    $kept = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO user_acts_for (user_id, tenant_id) VALUES (?, ?)")->execute([$kept, $c]);
    userMergeInto($conn, $admin, $u, $kept);
    ok('merging a person into another: their list joins the kept person\'s', $ids(userActsFor($conn, $kept)) === [$b, $c] && userActsFor($conn, $u) === [], json_encode(userActsFor($conn, $kept)));
    ok('...and the list does not stop the duplicate being deleted', (int)$conn->query("SELECT COUNT(*) FROM users WHERE id = $u")->fetchColumn() === 0);
    userDeletePerson($conn, $kept);
    ok('deleting a person removes their list', (int)$conn->query("SELECT COUNT(*) FROM user_acts_for WHERE user_id = $kept")->fetchColumn() === 0);
} catch (Throwable $e) {
    ok('part 1 runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    if ($conn->inTransaction()) $conn->rollBack();
}

// ── Part 2: the editor's endpoint and the REST API ──────────────────────────
echo "\nThe editor and REST:\n";
$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
$sid = 'zz398' . bin2hex(random_bytes(6)); $csrf = bin2hex(random_bytes(32));
file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:2:"zz";is_admin|i:1;csrf_token|s:64:"' . $csrf . '";');
$http = function (string $path, ?array $post = null) use ($url, $sid, $csrf): array {
    $ch = curl_init("$url/$path");
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60];
    if ($post !== null) $o += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($post), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]];
    curl_setopt_array($ch, $o);
    return json_decode((string)curl_exec($ch), true) ?: [];
};
$made = ['tenants' => [], 'users' => [], 'keys' => []];
try {
    foreach (['Head office', 'Satellite B', 'Satellite C'] as $n) {
        $conn->prepare("INSERT INTO tenants (name, is_default, is_active) VALUES (?, 0, 1)")->execute(["$tag $n"]);
        $made['tenants'][] = (int)$conn->lastInsertId();
    }
    [$a, $b, $c] = $made['tenants'];
    $conn->prepare("INSERT INTO users (email, display_name, tenant_id, is_active) VALUES (?, ?, ?, 1)")->execute(["p@$tag.example", "$tag Payer", $a]);
    $u = $made['users'][] = (int)$conn->lastInsertId();

    $r = $http('api/tickets/save_user.php', ['id' => $u, 'display_name' => "$tag Payer", 'acts_for' => [$b, $c]]);
    ok('the person editor saves the list', !empty($r['success']), json_encode($r));
    $p = $http("api/tickets/get_person.php?id=$u")['user'] ?? [];
    ok('...and reads it back by name', array_column($p['acts_for'] ?? [], 'id') === [$b, $c] && ($p['acts_for'][0]['name'] ?? '') === "$tag Satellite B", json_encode($p['acts_for'] ?? $p));
    $r = $http('api/tickets/save_user.php', ['id' => $u, 'display_name' => "$tag Payer", 'acts_for' => [999999999]]);
    ok('an unknown company refuses the save, before anything is written', empty($r['success']), json_encode($r));

    $key = function (?array $companies) use ($conn, $admin, &$made): string {
        $k = 'fitsm_' . bin2hex(random_bytes(24));
        $conn->prepare('INSERT INTO api_keys (name, key_prefix, key_hash, analyst_id, permissions, company_ids, created_datetime) VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())')
             ->execute(['ZZ398 key', substr($k, 0, 12), hash('sha256', $k), $admin, json_encode(['users' => ['read', 'update']]), $companies === null ? null : json_encode($companies)]);
        $made['keys'][] = (int)$conn->lastInsertId();
        return $k;
    };
    $rest = function (string $k, string $m, string $path, ?array $body = null) use ($url): array {
        $ch = curl_init("$url/api/v1/index.php?path=" . rawurlencode($path));
        $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CUSTOMREQUEST => $m, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $k, 'Content-Type: application/json']];
        if ($body !== null) $o[CURLOPT_POSTFIELDS] = json_encode($body);
        curl_setopt_array($ch, $o);
        $raw = (string)curl_exec($ch);
        return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($raw, true) ?: []];
    };
    $all = $key(null);
    [$st, $j] = $rest($all, 'GET', "/users/$u");
    ok('REST: GET /users/{id} lists acts_for', $st === 200 && array_column($j['data']['acts_for'] ?? [], 'id') === [$b, $c], "$st " . json_encode($j['data']['acts_for'] ?? $j));
    [$st, $j] = $rest($all, 'PATCH', "/users/$u", ['acts_for' => [$c]]);
    ok('REST: PATCH replaces it', $st === 200 && array_column($j['data']['acts_for'] ?? [], 'id') === [$c], "$st " . json_encode($j));
    $narrow = $key([$a]);
    [$st, $j] = $rest($narrow, 'PATCH', "/users/$u", ['acts_for' => [$b]]);
    ok('REST: a key not scoped to a company cannot add it (403)', $st === 403 && $ids(userActsFor($conn, $u)) === [$c], "$st " . json_encode($j));
} catch (Throwable $e) {
    ok('part 2 runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($made['keys'] as $k) $conn->exec("DELETE FROM api_keys WHERE id = $k");
    foreach ($made['users'] as $x) { $conn->exec("DELETE FROM user_acts_for WHERE user_id = $x"); $conn->exec("DELETE FROM user_audit WHERE user_id = $x"); $conn->exec("DELETE FROM users WHERE id = $x"); }
    foreach ($made['tenants'] as $t) { $conn->exec("DELETE FROM user_acts_for WHERE tenant_id = $t"); $conn->exec("DELETE FROM tenants WHERE id = $t"); }
    @unlink("$sessDir/sess_$sid");
    ok('everything it made is gone again', (int)$conn->query("SELECT COUNT(*) FROM tenants WHERE name LIKE '$tag%'")->fetchColumn() === 0
        && (int)$conn->query("SELECT COUNT(*) FROM users WHERE email LIKE '%@$tag.example'")->fetchColumn() === 0);
}

echo "\n" . str_repeat('-', 72) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
