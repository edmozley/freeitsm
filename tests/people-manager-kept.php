<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * A manager set by hand on an imported person, kept by later imports (GH #658, from
 * discussion #646). A setting per import source, auth_providers.sync_manager_mode.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> php tests/people-manager-kept.php
 *
 * The real manager pass (dsyncResolveManagers(), shared by the Entra ID and LDAP imports) on a
 * ZZ source and ZZ people: with the default the directory's manager is set (positive control)
 * and the field stays directory-owned; under keep_manual the field is editable, a protected
 * manager is kept and the directory's is recorded beside it; switched back to the directory,
 * the directory wins and the protection goes. ZZ rows removed in `finally`.
 * Control: with the 7.13.0 manager pass (includes/directory_sync.php) 4 checks fail - the
 * hand-set manager is overwritten and nothing is recorded.
 *
 * @wiki People-Manager-Kept-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/users.php';
require_once __DIR__ . '/../includes/directory_sync.php';

$want = getenv('FREEITSM_TEST_DATABASE');
if (!$want || !defined('DB_NAME') || DB_NAME !== $want) {
    fwrite(STDERR, "Refusing to run: set FREEITSM_TEST_DATABASE to this install's database, a throwaway one.\n");
    exit(2);
}
$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}
$conn = connectToDatabase();
if (!userManagerModeReady($conn)) { echo "Run Database Verification first (sync_manager_mode, user_protected_fields).\n"; exit(1); }

echo "\nA manager set by hand on an imported person (GH #658)\n" . str_repeat('=', 70) . "\n";
$provId = 0; $ids = [];
try {
    $conn->prepare("INSERT INTO auth_providers (display_name, protocol, issuer_url, client_id, enabled) VALUES ('ZZ658 Directory', 'ldap', '', '', 0)")->execute();
    $provId = (int)$conn->lastInsertId();
    $mk = function (string $name) use ($conn, $provId, &$ids): int {
        $conn->prepare("INSERT INTO users (email, display_name, is_managed, auth_provider_id, created_at) VALUES (?, ?, 1, ?, UTC_TIMESTAMP())")
             ->execute([strtolower(str_replace(' ', '.', $name)) . '@example.invalid', $name, $provId]);
        return $ids[] = (int)$conn->lastInsertId();
    };
    $alex = $mk('ZZ658 Alex Home'); $dirMgr = $mk('ZZ658 Directory Manager'); $handMgr = $mk('ZZ658 Real Manager');
    $people = [['dn' => 'zz658-alex', 'manager_dn' => 'zz658-dirmgr', 'username' => 'alex', 'name' => 'ZZ658 Alex Home']];
    $map = ['zz658-alex' => $alex, 'zz658-dirmgr' => $dirMgr];
    $mgrOf = fn(int $id): ?int => ($v = $conn->query("SELECT manager_id FROM users WHERE id = $id")->fetchColumn()) === null ? null : (int)$v;
    $setMode = fn(string $m) => $conn->prepare('UPDATE auth_providers SET sync_manager_mode = ? WHERE id = ?')->execute([$m, $provId]);

    // Default: the directory's manager wins, and the field is directory-owned.
    dsyncResolveManagers($conn, $people, $map, 0, false, 'directory');
    ok('1. POSITIVE CONTROL: by default the import sets the directory\'s manager', $mgrOf($alex) === $dirMgr);
    ok('...and the manager cannot be set by hand', in_array('manager_id', userDirectoryOwnedFields('ldap', false, 'directory'), true));

    // Keep the one set by hand.
    $setMode(USER_MANAGER_KEEP_MANUAL);
    ok('2. under Keep the one set by hand, the manager can be set by hand', !in_array('manager_id', userDirectoryOwnedFields('ldap', false, 'keep_manual'), true)
        && in_array('job_title', userDirectoryOwnedFields('ldap', false, 'keep_manual'), true));
    $conn->prepare('UPDATE users SET manager_id = ? WHERE id = ?')->execute([$handMgr, $alex]);
    userManagerProtect($conn, $alex, true, 1);
    dsyncResolveManagers($conn, $people, $map, 0, false, 'keep_manual');
    ok('3. the next import keeps the manager set by hand', $mgrOf($alex) === $handMgr, (string)$mgrOf($alex));
    $prot = userManagerProtection($conn, $alex);
    ok('4. ...and records what the directory says beside it', $prot !== null && $prot['reported_manager_id'] === $dirMgr, json_encode($prot));
    $unprotected = $mk('ZZ658 Other Person');
    $people2 = array_merge($people, [['dn' => 'zz658-other', 'manager_dn' => 'zz658-dirmgr', 'username' => 'other', 'name' => 'ZZ658 Other Person']]);
    $map2 = $map + ['zz658-other' => $unprotected];
    dsyncResolveManagers($conn, $people2, $map2, 0, false, 'keep_manual');
    ok('...while someone with no hand-set manager still follows the directory', $mgrOf($unprotected) === $dirMgr && $mgrOf($alex) === $handMgr);

    // Back to the directory: it wins, and the protection goes.
    $setMode('directory');
    dsyncResolveManagers($conn, $people, $map, 0, false, 'directory');
    ok('5. switched back to the directory, the directory\'s manager wins again', $mgrOf($alex) === $dirMgr, (string)$mgrOf($alex));
    ok('...and the protection is gone, so it never sticks silently', userManagerProtection($conn, $alex) === null);

    // A preview writes nothing.
    $setMode(USER_MANAGER_KEEP_MANUAL);
    $conn->prepare('UPDATE users SET manager_id = ? WHERE id = ?')->execute([$handMgr, $alex]);
    userManagerProtect($conn, $alex, true, 1);
    dsyncResolveManagers($conn, $people, $map, 0, true, 'directory');
    ok('6. a preview changes nothing - not the manager, not the protection', $mgrOf($alex) === $handMgr && userManagerProtection($conn, $alex) !== null);
    ok('7. an unknown mode is the directory\'s', userManagerModeClean('whatever') === 'directory' && userManagerModeClean(null) === 'directory');
} finally {
    foreach (array_reverse($ids) as $id) {
        $conn->prepare('UPDATE users SET manager_id = NULL WHERE manager_id = ?')->execute([$id]);
    }
    foreach ($ids as $id) $conn->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
    if ($provId) $conn->prepare('DELETE FROM auth_providers WHERE id = ?')->execute([$provId]);
}
$left = (int)$conn->query("SELECT COUNT(*) FROM users WHERE display_name LIKE 'ZZ658%'")->fetchColumn()
      + (int)$conn->query("SELECT COUNT(*) FROM auth_providers WHERE display_name LIKE 'ZZ658%'")->fetchColumn();
ok('nothing left behind', $left === 0, "$left rows");
echo str_repeat('-', 70) . "\n  {$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
