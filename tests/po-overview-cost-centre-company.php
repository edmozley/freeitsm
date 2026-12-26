<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * The Purchase orders overview's cost-centre heading keeps to the reader's companies
 * (PurchaseOrdersService::overview()).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> php tests/po-overview-cost-centre-company.php
 *
 * Two ZZ companies with a cost centre each and an analyst who may work only in the first:
 * their own cost centre is named (the positive control); the other company's reads exactly
 * like an id that does not exist - an empty heading - so neither its code and name nor its
 * existence shows. An analyst with both sees both. Makes the install multi-company for the
 * run; everything removed in finally.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/service_context.php';
require_once 'includes/services/purchase_orders.php';

$expected = getenv('FREEITSM_TEST_DATABASE');
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: set FREEITSM_TEST_DATABASE to the database config.php uses)\n"; exit(0); }

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  [PASS] $what\n"; }
    else     { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? " - " . substr($detail, 0, 300) : '') . "\n"; }
}
$tag = 'ZZPOC' . bin2hex(random_bytes(3));
$made = ['tenants' => [], 'analysts' => [], 'cc' => []];
try {
    foreach (['A', 'B'] as $n) {
        $conn->prepare("INSERT INTO tenants (name) VALUES (?)")->execute(["$tag $n"]);
        $made['tenants'][$n] = (int)$conn->lastInsertId();
        $conn->prepare("INSERT INTO cost_centres (tenant_id, code, name) VALUES (?, ?, ?)")->execute([$made['tenants'][$n], "Z$n", "$tag centre $n"]);
        $made['cc'][$n] = (int)$conn->lastInsertId();
    }
    $analyst = function (string $name, array $tenants) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_tenants) VALUES (?, 'x', ?, ?, 1, 0, 0)")
             ->execute(["$tag$name", "$tag $name", "$tag.$name@example.invalid"]);
        $id = $made['analysts'][] = (int)$conn->lastInsertId();
        foreach ($tenants as $t) $conn->prepare("INSERT INTO analyst_tenant_access (analyst_id, tenant_id) VALUES (?, ?)")->execute([$id, $t]);
        return $id;
    };
    $onlyA = $analyst('onlya', [$made['tenants']['A']]);
    $both  = $analyst('both', [$made['tenants']['A'], $made['tenants']['B']]);
    $head = fn(int $who, int $cc) => PurchaseOrdersService::overview($conn, new ActorContext($who, null, 'ui', 'en', 'ZZ'), ['cost_centre_id' => $cc])['name'];
    $missing = (int)$conn->query("SELECT COALESCE(MAX(id), 0) + 1000 FROM cost_centres")->fetchColumn();

    echo "\nAn analyst who may work only in company A\n";
    check('their own cost centre is named (the control)', $head($onlyA, $made['cc']['A']) === "ZA $tag centre A", $head($onlyA, $made['cc']['A']));
    check("company B's cost centre: no code or name", $head($onlyA, $made['cc']['B']) === '', $head($onlyA, $made['cc']['B']));
    check('... answered exactly like an id that does not exist', $head($onlyA, $made['cc']['B']) === $head($onlyA, $missing));
    echo "\nAn analyst with both companies\n";
    check("company B's cost centre is named", $head($both, $made['cc']['B']) === "ZB $tag centre B", $head($both, $made['cc']['B']));
} finally {
    $in = fn(array $a) => $a ? implode(',', array_map('intval', $a)) : '0';
    $conn->exec("DELETE FROM cost_centres WHERE id IN (" . $in(array_values($made['cc'])) . ")");
    $conn->exec("DELETE FROM analyst_tenant_access WHERE analyst_id IN (" . $in($made['analysts']) . ")");
    $conn->exec("DELETE FROM analysts WHERE id IN (" . $in($made['analysts']) . ")");
    $conn->exec("DELETE FROM tenants WHERE id IN (" . $in(array_values($made['tenants'])) . ")");
    $left = (int)$conn->query("SELECT (SELECT COUNT(*) FROM tenants WHERE name LIKE '$tag%') + (SELECT COUNT(*) FROM analysts WHERE username LIKE '$tag%') + (SELECT COUNT(*) FROM cost_centres WHERE name LIKE '$tag%')")->fetchColumn();
    check('everything it made is gone again', $left === 0, (string)$left);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
