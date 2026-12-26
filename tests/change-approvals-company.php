<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Changes -> Approvals keeps to the analyst's companies (api/change-management/get_approvals.php).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<that install> php tests/change-approvals-company.php
 *
 * Two ZZ companies, an analyst who may work only in the first, an awaiting change in each with
 * the analyst on both CABs as requester and approver. Every filter (all, requested, assigned,
 * cab) and every count must hold the first company's change and never the second's - with the
 * company picked, and under "All companies". A second analyst with both companies sees both
 * (the positive control). Makes the install multi-company for the run; everything removed in finally.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';

$expected = getenv('FREEITSM_TEST_DATABASE');
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if (!$expected || !$base) { echo "(skipped: set FREEITSM_TEST_DATABASE and FREEITSM_TEST_URL)\n"; exit(0); }
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: config.php does not use $expected)\n"; exit(0); }
$awaiting = (int)$conn->query("SELECT id FROM change_statuses WHERE stage = 'awaiting' ORDER BY id LIMIT 1")->fetchColumn();
if (!$awaiting) { echo "(skipped: no change status at the awaiting stage)\n"; exit(0); }

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  [PASS] $what\n"; }
    else     { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? " - " . substr($detail, 0, 300) : '') . "\n"; }
}
$sessDir = rtrim(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp', '/');
$tag = 'ZZAPR' . bin2hex(random_bytes(3));
$made = ['tenants' => [], 'analysts' => [], 'changes' => [], 'sessions' => []];
try {
    foreach (['A', 'B'] as $n) {
        $conn->prepare("INSERT INTO tenants (name) VALUES (?)")->execute(["$tag $n"]);
        $made['tenants'][$n] = (int)$conn->lastInsertId();
    }
    [$tA, $tB] = [$made['tenants']['A'], $made['tenants']['B']];
    $analyst = function (string $name, array $tenants) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_tenants) VALUES (?, 'x', ?, ?, 1, 0, 0)")
             ->execute(["$tag$name", "$tag $name", "$tag.$name@example.invalid"]);
        $id = $made['analysts'][] = (int)$conn->lastInsertId();
        foreach ($tenants as $t) $conn->prepare("INSERT INTO analyst_tenant_access (analyst_id, tenant_id) VALUES (?, ?)")->execute([$id, $t]);
        return $id;
    };
    $onlyA = $analyst('onlya', [$tA]);
    $both  = $analyst('both', [$tA, $tB]);
    $change = function (int $tenant, string $title) use ($conn, $awaiting, $onlyA, $both, &$made): int {
        $conn->prepare("INSERT INTO changes (title, status_id, tenant_id, requester_id, approver_id, cab_required, created_datetime) VALUES (?, ?, ?, ?, ?, 1, UTC_TIMESTAMP())")
             ->execute([$title, $awaiting, $tenant, $onlyA, $onlyA]);
        $id = $made['changes'][] = (int)$conn->lastInsertId();
        foreach ([$onlyA, $both] as $a) $conn->prepare("INSERT INTO change_cab_members (change_id, analyst_id, is_required) VALUES (?, ?, 1)")->execute([$id, $a]);
        return $id;
    };
    $cA = $change($tA, "$tag change in A");
    $cB = $change($tB, "$tag change in B");

    $call = function (int $who, int $activeTenant, bool $all, string $filter) use ($base, $sessDir, &$made): array {
        $sid = 'zzapr' . bin2hex(random_bytes(6));
        file_put_contents($made['sessions'][] = "$sessDir/sess_$sid",
            'analyst_id|i:' . $who . ';analyst_name|s:2:"zz";is_admin|i:0;active_tenant_id|i:' . $activeTenant . ';active_tenant_all|b:' . ($all ? 1 : 0) . ';active_tenant_restored|i:' . $who . ';');
        $ch = curl_init("$base/api/change-management/get_approvals.php?filter=$filter");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60]);
        return json_decode((string)curl_exec($ch), true) ?: [];
    };
    $ids = fn(array $j) => array_map('intval', array_column($j['changes'] ?? [], 'id'));

    foreach ([false => 'with their company picked', true => 'under All companies'] as $all => $how) {
        echo "\nAn analyst who may work only in company A, $how\n";
        foreach (['all', 'requested', 'assigned', 'cab'] as $f) {
            $j = $call($onlyA, $tA, (bool)$all, $f);
            $got = $ids($j);
            check("filter=$f lists A's change and not B's", in_array($cA, $got, true) && !in_array($cB, $got, true), json_encode($got) . ' ' . json_encode($j['error'] ?? null));
        }
        $c = $call($onlyA, $tA, (bool)$all, 'all')['counts'] ?? [];
        // Other changes on the install may count too; B's must not. Compare with the analyst who has both.
        $cBoth = $call($both, $tA, true, 'all')['counts'] ?? [];
        check('the counts leave B out (CAB: 1, not 2)', ($c['cab'] ?? -1) === 1, json_encode($c));
        check('... and the all count is one below an analyst who also has B', isset($c['all'], $cBoth['all']) && $cBoth['all'] - $c['all'] === 1, json_encode([$c, $cBoth]));
    }

    echo "\nThe positive control\n";
    $got = $ids($call($both, $tA, true, 'cab'));
    check('an analyst with both companies, under All companies, sees both', in_array($cA, $got, true) && in_array($cB, $got, true), json_encode($got));
    $got = $ids($call($both, $tB, false, 'cab'));
    check('... and with B picked, B\'s alone', in_array($cB, $got, true) && !in_array($cA, $got, true), json_encode($got));
} finally {
    $in = fn(array $a) => $a ? implode(',', array_map('intval', $a)) : '0';
    $conn->exec("DELETE FROM change_cab_members WHERE change_id IN (" . $in($made['changes']) . ")");
    foreach (['change_audit', 'change_history'] as $tbl) { try { $conn->exec("DELETE FROM $tbl WHERE change_id IN (" . $in($made['changes']) . ")"); } catch (Throwable $x) {} }
    $conn->exec("DELETE FROM changes WHERE id IN (" . $in($made['changes']) . ")");
    $conn->exec("DELETE FROM analyst_tenant_access WHERE analyst_id IN (" . $in($made['analysts']) . ")");
    $conn->exec("DELETE FROM analysts WHERE id IN (" . $in($made['analysts']) . ")");
    $conn->exec("DELETE FROM tenants WHERE id IN (" . $in(array_values($made['tenants'])) . ")");
    foreach ($made['sessions'] as $f) @unlink($f);
    $left = (int)$conn->query("SELECT (SELECT COUNT(*) FROM tenants WHERE name LIKE '$tag%') + (SELECT COUNT(*) FROM analysts WHERE username LIKE '$tag%') + (SELECT COUNT(*) FROM changes WHERE title LIKE '$tag%')")->fetchColumn();
    check('everything it made is gone again', $left === 0, (string)$left);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
