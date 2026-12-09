<?php
/* 🔴 NEVER OVER THE WEB. See tests/web-exposure-guard.php. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * A second account catalogue (6.4.0) - wiki Project-Numbering-Nesting-Accounts-Design stage 3.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/second-catalogue.php [base-url]
 *
 * CatalogueAccountsService (name, add, change, delete refused while mapped, codes unique
 * ignoring case, the mapping kept in one company) and projectBreakdownByCatalogue(): the
 * same breakdown regrouped through the mapping - many accounts land on one catalogue
 * account, an unmapped one on "not mapped", and EVERY total equals the accounts view's
 * (the promise: the two views can never disagree). Then the portfolio by catalogue.
 * ZZSC accounts, catalogue accounts and a project, all deleted in finally; the name restored.
 */
chdir(__DIR__ . '/..');
$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void { global $pass, $fail; echo ($ok ? '  [PASS] ' : '  [FAIL] ') . $what . ($ok || $detail === '' ? '' : "  <- $detail") . "\n"; $ok ? $pass++ : $fail++; }
function refusal(callable $fn): ?string { try { $fn(); return null; } catch (ServiceError $e) { return $e->getMessage(); } }

$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected) { echo "(skipped: set FREEITSM_TEST_DATABASE)\n"; exit(0); }
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/services/projects.php';
require_once 'includes/services/project_tools.php';
require_once 'includes/services/accounts.php';
require_once 'includes/services/catalogue_accounts.php';
require_once 'includes/projects/budget.php';
require_once 'includes/projects/accounts.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: config.php does not use $expected)\n"; exit(0); }
if (!CatalogueAccountsService::ready($conn)) { echo "(skipped: run Database Verification first)\n"; exit(1); }

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$_SESSION = ['analyst_id' => $admin, 'analyst_name' => 'ZZSC test', 'is_admin' => 1];
$ctx = ActorContext::fromSession($conn);
$all = new ActorContext($admin, null, 'ui');
$T1 = (int)getDefaultTenantId($conn);
$nameBefore = CatalogueAccountsService::name($conn);
$base = isset($argv[1]) ? rtrim($argv[1], '/') : (getenv('FREEITSM_TEST_URL') ?: null);
$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
$sid = null;
$accounts = []; $cats = []; $projects = [];

echo "\nA second account catalogue\n" . str_repeat('=', 70) . "\n";
try {
    // ---- The catalogue itself ------------------------------------------------------------
    CatalogueAccountsService::setName($conn, '');
    check('not set up: no name, so nothing about it is shown', CatalogueAccountsService::name($conn) === '');
    check('named', CatalogueAccountsService::setName($conn, '  ZZSC   Public budget codes ') === 'ZZSC Public budget codes' && CatalogueAccountsService::name($conn) === 'ZZSC Public budget codes');
    check('refused: a name that is too long', refusal(fn() => CatalogueAccountsService::setName($conn, str_repeat('x', 61))) !== null);

    $c1 = $cats[] = CatalogueAccountsService::create($conn, $all, $T1, ['code' => 'ZZSC-2.1', 'name' => 'ZZSC Goods and services']);
    $c2 = $cats[] = CatalogueAccountsService::create($conn, $all, $T1, ['code' => 'ZZSC-6.1', 'name' => 'ZZSC Capital assets']);
    check('refused: the same code again, in other capitals', refusal(fn() => CatalogueAccountsService::create($conn, $all, $T1, ['code' => 'zzsc-2.1', 'name' => 'x'])) !== null);
    check('refused: no name', refusal(fn() => CatalogueAccountsService::create($conn, $all, $T1, ['code' => 'ZZSC-9', 'name' => ' '])) !== null);
    CatalogueAccountsService::update($conn, $all, $c2, ['name' => 'ZZSC Fixed assets']);
    check('changed: only what was sent', CatalogueAccountsService::load($conn, $all, $c2)['name'] === 'ZZSC Fixed assets' && CatalogueAccountsService::load($conn, $all, $c2)['code'] === 'ZZSC-6.1');

    // ---- The mapping --------------------------------------------------------------------
    // TRAP: an arrow fn would capture $accounts BY VALUE and the cleanup would never see the ids.
    $mk = function (string $code, string $kind) use ($conn, $all, $T1, &$accounts) { return $accounts[] = AccountsService::create($conn, $all, $T1, ['code' => $code, 'name' => "ZZSC $code", 'kind' => $kind]); };
    $lic = $mk('ZZSC-A-LIC', 'expense'); $svc = $mk('ZZSC-A-SVC', 'expense'); $kit = $mk('ZZSC-A-KIT', 'fixed_asset'); $misc = $mk('ZZSC-A-MISC', 'expense');
    CatalogueAccountsService::mapAccount($conn, $all, $lic, $c1);
    CatalogueAccountsService::mapAccount($conn, $all, $svc, $c1);     // many to one
    CatalogueAccountsService::mapAccount($conn, $all, $kit, $c2);
    $map = CatalogueAccountsService::mapFor($conn, [$lic, $svc, $kit, $misc]);
    check('mapped: two accounts to one catalogue account, one to another, one left unmapped',
        ($map[$lic]['id'] ?? 0) === $c1 && ($map[$svc]['id'] ?? 0) === $c1 && ($map[$kit]['id'] ?? 0) === $c2 && !isset($map[$misc]));
    $list = array_column(CatalogueAccountsService::listForCompany($conn, $all, $T1), 'mapped', 'id');
    check('the list counts what maps to each', ($list[$c1] ?? -1) === 2 && ($list[$c2] ?? -1) === 1);
    check('refused: deleting one that accounts map to', str_contains((string)refusal(fn() => CatalogueAccountsService::delete($conn, $all, $c1)), 'switch it off'));
    check('refused: mapping to a catalogue account that does not exist', refusal(fn() => CatalogueAccountsService::mapAccount($conn, $all, $misc, 999999999)) !== null);

    // ---- The breakdown, regrouped --------------------------------------------------------
    $pid = $projects[] = ProjectsService::createProject($conn, $ctx, ['name' => 'ZZSC catalogue test', 'methodology' => 'staged'], null);
    $line = fn(array $in) => ProjectToolsService::saveBudgetLine($conn, $ctx, $pid, $in);
    $line(['title' => 'ZZSC integration', 'planned' => '10000', 'actual' => '4000', 'account_split' => 'percent', 'accounts' => [['account_id' => $svc, 'percent' => 70], ['account_id' => $lic, 'percent' => 30]]]);
    $line(['title' => 'ZZSC firewall', 'planned' => '9000', 'actual' => '1000', 'accounts' => [['account_id' => $kit]]]);
    $line(['title' => 'ZZSC sundries', 'planned' => '500', 'accounts' => [['account_id' => $misc]]]);
    $proj = $conn->query("SELECT * FROM projects WHERE id = " . (int)$pid)->fetch(PDO::FETCH_ASSOC);
    $b = projectAccountBreakdown($conn, $proj);
    $c = projectBreakdownByCatalogue($conn, $b);
    $rowsOf = function (array $x) { $o = []; foreach ($x['sections'] as $k => $s) foreach ($s['rows'] as $r) $o[] = [$k, $r['account']['code'] ?? '-', !empty($r['account']['not_mapped']), $r['planned'], $r['actual']]; return $o; };
    $rows = $rowsOf($c);
    check('licences and services land together on ZZSC-2.1 (10000 planned, 4000 spent)', in_array(['expense', 'ZZSC-2.1', false, 10000.0, 4000.0], $rows, true), json_encode($rows));
    check('the firewall lands on ZZSC-6.1', in_array(['fixed_asset', 'ZZSC-6.1', false, 9000.0, 1000.0], $rows, true));
    check('the unmapped account lands on "not mapped", last in its section - shown, never hidden',
        in_array(['expense', '', true, 500.0, 0.0], $rows, true) && end($c['sections']['expense']['rows'])['account']['not_mapped'] === true, json_encode($c['sections']['expense']['rows']));
    $same = true;
    foreach ($b['sections'] as $k => $s) foreach (['planned', 'actual', 'forecast', 'minutes'] as $f) if (abs($s[$f] - $c['sections'][$k][$f]) > 0.001) $same = false;
    check('every section total is the accounts view\'s', $same);
    check('...and the costs, income and net are identical', $b['costs'] === $c['costs'] && $b['income'] === $c['income'] && $b['net'] === $c['net'] && $b['unassigned'] === $c['unassigned']);
    $sumRows = fn($x) => round(array_sum(array_map(fn($s) => array_sum(array_column($s['rows'], 'planned')), $x['sections'])), 2);
    check('CONTROL: the rows add up to the same amount in both views', $sumRows($b) === $sumRows($c) && $sumRows($c) === 19500.0, $sumRows($b) . ' / ' . $sumRows($c));
    check('it says which view it is', ($c['by'] ?? '') === 'catalogue');

    // ---- The portfolio by catalogue ------------------------------------------------------
    $pid2 = $projects[] = ProjectsService::createProject($conn, $ctx, ['name' => 'ZZSC catalogue test 2', 'methodology' => 'staged'], null);
    ProjectToolsService::saveBudgetLine($conn, $ctx, $pid2, ['title' => 'ZZSC licences 2', 'planned' => '2000', 'accounts' => [['account_id' => $lic]]]);
    $rowsFor = $conn->query("SELECT * FROM projects WHERE id IN (" . (int)$pid . ',' . (int)$pid2 . ")")->fetchAll(PDO::FETCH_ASSOC);
    $port = projectAccountPortfolio($conn, $rowsFor, true);
    $cur = array_key_first($port);
    $byCode = [];
    foreach ($port[$cur]['sections']['expense']['rows'] as $r) $byCode[!empty($r['account']['not_mapped']) ? 'not-mapped' : $r['account']['code']] = $r['planned'];
    check('the portfolio adds both projects on ZZSC-2.1 (10000 + 2000)', ($byCode['ZZSC-2.1'] ?? 0) == 12000 && ($byCode['not-mapped'] ?? 0) == 500, json_encode($byCode));
    $portA = projectAccountPortfolio($conn, $rowsFor, false);
    check('...and its totals equal the accounts portfolio\'s', $portA[$cur]['costs'] === $port[$cur]['costs'] && ($port[$cur]['by'] ?? '') === 'catalogue');

    // ---- Over HTTP: the System -> Chart of Accounts page's own calls (forged admin session) ----
    if ($base) {
        $sid = 'zzsc' . bin2hex(random_bytes(8));
        file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_username|s:5:"admin";analyst_name|s:5:"Admin";csrf_token|s:1:"x";');
        $http = function (string $method, string $query, ?array $json = null, bool $token = true) use ($base, $sid) {
            $ch = curl_init("$base/api/system/accounts.php$query");
            $h = ['Cookie: PHPSESSID=' . $sid, 'Sec-Fetch-Site: same-origin'];
            if ($token) $h[] = 'X-CSRF-Token: x';
            $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 30];
            if ($method === 'POST') { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = json_encode($json); $o[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json'; }
            curl_setopt_array($ch, $o);
            $raw = (string)curl_exec($ch);
            return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($raw, true) ?: ['raw' => substr($raw, 0, 200)]];
        };
        [$code, $d] = $http('GET', '?action=list&company_id=' . $T1);
        $mine = array_values(array_filter($d['accounts'] ?? [], fn($a) => $a['id'] === $lic));
        check('HTTP list: the catalogue\'s name and accounts, and each account\'s mapping',
            $code === 200 && ($d['catalogue']['name'] ?? '') === 'ZZSC Public budget codes' && ($mine[0]['catalogue_account_id'] ?? 0) === $c1
            && in_array($c1, array_column($d['catalogue']['accounts'] ?? [], 'id'), true), $code . ' ' . json_encode($mine));
        [$code, $d] = $http('POST', '', ['action' => 'catalogue_save', 'company_id' => $T1, 'code' => 'ZZSC-7.7', 'name' => 'ZZSC Over HTTP']);
        $c3 = (int)($d['id'] ?? 0);
        if ($c3) $cats[] = $c3;
        check('HTTP: a catalogue account added', $code === 200 && !empty($d['success']) && $c3 > 0, json_encode($d));
        [$code, $d] = $http('POST', '', ['action' => 'save', 'id' => $misc, 'company_id' => $T1, 'code' => 'ZZSC-A-MISC', 'name' => 'ZZSC ZZSC-A-MISC', 'kind' => 'expense', 'catalogue_account_id' => $c3]);
        check('HTTP: an account saved with its mapping', !empty($d['success']) && (CatalogueAccountsService::mapFor($conn, [$misc])[$misc]['id'] ?? 0) === $c3, json_encode($d));
        [$code, $d] = $http('POST', '', ['action' => 'catalogue_delete', 'id' => $c3]);
        check('HTTP: deleting a mapped catalogue account is refused, with the reason', empty($d['success']) && str_contains((string)($d['error'] ?? ''), 'switch it off'), json_encode($d));
        [$code, $d] = $http('POST', '', ['action' => 'catalogue_name', 'name' => 'ZZSC Hacked'], false);
        check('CONTROL: without the security token nothing is changed', empty($d['success']) && CatalogueAccountsService::name($conn) === 'ZZSC Public budget codes', $code . ' ' . json_encode($d));
        CatalogueAccountsService::mapAccount($conn, $all, $misc, null);
    } else {
        echo "  (HTTP checks skipped: pass the base URL)\n";
    }

    // ---- Unmapping, then deleting ---------------------------------------------------------
    CatalogueAccountsService::mapAccount($conn, $all, $kit, null);
    check('unmapped: the firewall moves to "not mapped"', count(array_filter(projectBreakdownByCatalogue($conn, projectAccountBreakdown($conn, $proj))['sections']['fixed_asset']['rows'], fn($r) => !empty($r['account']['not_mapped']))) === 1);
    CatalogueAccountsService::delete($conn, $all, $c2);
    $cats = array_values(array_diff($cats, [$c2]));
    check('a catalogue account nothing maps to can be deleted', refusal(fn() => CatalogueAccountsService::load($conn, $all, $c2)) === 'Catalogue account not found.');
} catch (Throwable $e) {
    check('no unexpected error', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($projects as $pid) { try { ProjectsService::deleteProject($conn, $ctx, $pid); } catch (Throwable $e) { echo "  cleanup project $pid: " . $e->getMessage() . "\n"; } }
    if ($accounts) $conn->exec("DELETE FROM accounts WHERE id IN (" . implode(',', array_map('intval', $accounts)) . ")");
    if ($cats) $conn->exec("DELETE FROM catalogue_accounts WHERE id IN (" . implode(',', array_map('intval', $cats)) . ")");
    CatalogueAccountsService::setName($conn, $nameBefore);
    if ($sid) @unlink("$sessDir/sess_$sid");
    $left = (int)$conn->query("SELECT (SELECT COUNT(*) FROM accounts WHERE code LIKE 'ZZSC%') + (SELECT COUNT(*) FROM catalogue_accounts WHERE code LIKE 'ZZSC%') + (SELECT COUNT(*) FROM projects WHERE name LIKE 'ZZSC %')")->fetchColumn();
    check('cleaned up', $left === 0, "$left left");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
