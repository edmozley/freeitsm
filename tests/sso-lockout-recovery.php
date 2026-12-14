<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The ways back in when single sign-on locks everyone out (GH #561).
 *
 *   1. ANALYST GROUP BEFORE ANY GROUPS: saving an Analyst group on a provider
 *      that has never sent a group is refused (the usual cause: an Entra app
 *      registration with no groups claim). Controls: once a group has been seen
 *      it saves; re-saving an unchanged value is never blocked; clearing it is
 *      allowed.
 *   2. THE RECOVERY SWITCH (FREEITSM_FORCE_LOCAL_LOGIN): an administrator moved
 *      onto single sign-on is refused at the password form without it (the
 *      control) and gets in with it; a non-administrator on single sign-on is
 *      still refused with it; the password form shows without ?local=1 while it
 *      is on, with local login off.
 *   3. SYSTEM -> SINGLE SIGN-ON: the "how to get back in" note carries the
 *      ?local=1 address, and says so plainly when no administrator can use a
 *      FreeITSM password.
 *   4. SECURITY OVERVIEW: warns while the switch is on, and when local login is
 *      off with no administrator able to use a password; neither warning
 *      without the cause (controls).
 *
 * 🔴 Never touches the install's own database: imports database/freeitsm.sql into
 * a throwaway zz_ssorec_* database and drops it at the end, pass or fail. Every
 * call is its own process (endpoints exit), so the switch can be on in one and
 * off in the next.
 *
 * Run: php tests/sso-lockout-recovery.php
 *
 * @wiki Locked-Out-Of-FreeITSM
 */

$ROOT = dirname(__DIR__);

// Child: the Security overview's analyst sign-in door.   --secover <db> <force 0|1>
if (($argv[1] ?? '') === '--secover') {
    define('DB_NAME', $argv[2]);
    if ($argv[3] === '1') define('FREEITSM_FORCE_LOCAL_LOGIN', true);
    require "$ROOT/config.php";
    require_once "$ROOT/includes/functions.php";
    require_once "$ROOT/includes/i18n.php";
    require_once "$ROOT/includes/security_overview.php";
    echo json_encode(secoverAnalystLogin(connectToDatabase()));
    exit;
}

// Child: one endpoint or page.   --run <db> <analyst|anon> <id> <force 0|1> <script> [query]   body on STDIN
// A body starting with "form:" is posted as a form ($_POST), otherwise as JSON.
if (($argv[1] ?? '') === '--run') {
    [, , $db, $who, $id, $force, $script] = $argv;
    $query = $argv[7] ?? '';
    define('DB_NAME', $db);
    if ($force === '1') define('FREEITSM_FORCE_LOCAL_LOGIN', true);
    ini_set('display_errors', 'stderr');
    $body = stream_get_contents(STDIN);
    $_POST = [];
    if (str_starts_with($body, 'form:')) { parse_str(substr($body, 5), $_POST); }
    class ZzInput {
        public static string $data = '';
        private int $pos = 0;
        public $context;
        public function stream_open($path, $m, $o, &$p): bool { return $path === 'php://input'; }
        public function stream_read(int $n): string { $c = substr(self::$data, $this->pos, $n); $this->pos += strlen($c); return $c; }
        public function stream_eof(): bool { return $this->pos >= strlen(self::$data); }
        public function stream_stat() { return ['size' => strlen(self::$data)]; }
    }
    ZzInput::$data = $_POST ? '' : $body;
    stream_wrapper_unregister('php');
    stream_wrapper_register('php', 'ZzInput');
    parse_str($query, $_GET);
    $_SERVER['REQUEST_METHOD'] = $body !== '' ? 'POST' : 'GET';
    $_SERVER['SCRIPT_FILENAME'] = "$ROOT/$script";
    $_SERVER['SCRIPT_NAME'] = '/freeitsm-app/' . $script;
    $_SERVER['REQUEST_URI'] = '/freeitsm-app/' . $script . ($query !== '' ? "?$query" : '');
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    session_id('zzssorec' . $who . $id . bin2hex(random_bytes(3)));
    @session_start();
    $_SESSION = $who === 'analyst' ? ['analyst_id' => (int)$id, 'analyst_name' => 'ZZ', 'is_admin' => 1, 'csrf_token' => 'zz'] : [];
    if ($who === 'analyst') $_SERVER['HTTP_X_CSRF_TOKEN'] = 'zz';
    session_write_close();
    chdir(dirname("$ROOT/$script"));
    require "$ROOT/$script";
    exit;
}

$pass = 0; $fail = 0;
function ok(string $label, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; printf("  PASS %-78s\n", $label); }
    else       { $fail++; printf("  FAIL %-78s %s\n", $label, substr($detail, 0, 400)); }
}
/** Runs a script; returns [decoded JSON or null, raw output]. */
function run(string $db, string $who, int $id, string $script, $body = null, bool $force = false, string $query = ''): array {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --run ' . escapeshellarg($db) . " $who $id " . ($force ? '1' : '0') . ' ' . escapeshellarg($script) . ($query !== '' ? ' ' . escapeshellarg($query) : '');
    $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fwrite($pipes[0], $body === null ? '' : (is_string($body) ? $body : json_encode($body))); fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
    $start = strpos($out, '{');
    $j = $start === false ? null : json_decode(substr($out, $start), true);
    return [is_array($j) ? $j : null, $out . ($err !== '' ? ' | ' . $err : '')];
}

require "$ROOT/config.php";
$mysql = getenv('MYSQL_BIN') ?: (glob('C:/wamp64/bin/mysql/*/bin/mysql.exe')[0] ?? 'mysql');
$db = 'zz_ssorec_' . getmypid();
echo "\nWays back in when single sign-on locks everyone out (GH #561)\n" . str_repeat('=', 86) . "\nScratch database: $db\n";
$admin = new PDO('mysql:host=' . DB_SERVER . ';charset=utf8mb4', DB_USERNAME, DB_PASSWORD, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$admin->exec("CREATE DATABASE `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try {
    putenv('MYSQL_PWD=' . DB_PASSWORD);
    $out = shell_exec(sprintf('"%s" -u %s -h %s %s < "%s/database/freeitsm.sql" 2>&1', $mysql, escapeshellarg(DB_USERNAME), escapeshellarg(DB_SERVER), escapeshellarg($db), $ROOT));
    if (trim((string)$out) !== '') echo "import said: " . substr(trim($out), 0, 300) . "\n";
    $c = new PDO('mysql:host=' . DB_SERVER . ";dbname=$db;charset=utf8mb4", DB_USERNAME, DB_PASSWORD, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $c->exec("INSERT INTO system_settings (setting_key, setting_value) VALUES ('sso_enabled', '1') ON DUPLICATE KEY UPDATE setting_value = '1'");
    $password = 'Zz-' . bin2hex(random_bytes(8)) . '!9a';
    $addAnalyst = function (string $user, int $isAdmin) use ($c, $password): int {
        $c->prepare('INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_tenants, can_access_all_modules, password_changed_datetime)
                     VALUES (?, ?, ?, ?, 1, ?, 1, 1, UTC_TIMESTAMP())')
          ->execute([$user, password_hash($password, PASSWORD_DEFAULT), "ZZ $user", "$user@zz.invalid", $isAdmin]);
        return (int)$c->lastInsertId();
    };
    $adm = $addAnalyst('zzadmin', 1);
    $save = 'api/system/save_sso_provider.php';
    $oidc = fn(array $extra = []) => $extra + ['display_name' => 'ZZ Entra', 'protocol' => 'oidc', 'enabled' => 1,
        'issuer_url' => 'https://login.zz.invalid/v2.0', 'client_id' => 'zz', 'oidc_group_claim' => 'groups'];
    $guid = '46910524-0000-4878-ba9a-000000000016';

    echo "\n1. An Analyst group before the provider has sent any groups\n";
    [$r, $raw] = run($db, 'analyst', $adm, $save, $oidc(['oidc_analyst_group' => $guid]));
    ok('a NEW provider with an Analyst group is refused', ($r['success'] ?? null) === false && str_contains((string)($r['error'] ?? ''), 'not sent any groups'), $raw);
    [$r, $raw] = run($db, 'analyst', $adm, $save, $oidc());
    $pid = (int)($r['id'] ?? 0);
    ok('...the same provider without one saves (the control)', $pid > 0, $raw);
    [$r, $raw] = run($db, 'analyst', $adm, $save, $oidc(['id' => $pid, 'oidc_analyst_group' => $guid]));
    ok('setting an Analyst group while no group has ever arrived is refused', ($r['success'] ?? null) === false && str_contains((string)($r['error'] ?? ''), 'Add groups claim'), $raw);
    ok('...and nothing was stored', $c->query("SELECT oidc_analyst_group FROM auth_providers WHERE id = $pid")->fetchColumn() === null);
    $c->prepare('INSERT INTO sso_groups_seen (provider_id, group_name, first_seen_datetime, last_seen_datetime) VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())')->execute([$pid, $guid]);
    [$r, $raw] = run($db, 'analyst', $adm, $save, $oidc(['id' => $pid, 'oidc_analyst_group' => $guid]));
    ok('once a sign-in has sent groups, it saves', ($r['success'] ?? null) === true
       && $c->query("SELECT oidc_analyst_group FROM auth_providers WHERE id = $pid")->fetchColumn() === $guid, $raw);
    $c->exec("DELETE FROM sso_groups_seen WHERE provider_id = $pid");
    [$r, $raw] = run($db, 'analyst', $adm, $save, $oidc(['id' => $pid, 'oidc_analyst_group' => $guid, 'display_name' => 'ZZ Entra renamed']));
    ok('an UNCHANGED Analyst group is never blocked on re-save', ($r['success'] ?? null) === true, $raw);
    [$r, $raw] = run($db, 'analyst', $adm, $save, $oidc(['id' => $pid, 'oidc_analyst_group' => '']));
    ok('clearing the Analyst group is allowed', ($r['success'] ?? null) === true
       && $c->query("SELECT oidc_analyst_group FROM auth_providers WHERE id = $pid")->fetchColumn() === null, $raw);

    echo "\n2. The recovery switch (FREEITSM_FORCE_LOCAL_LOGIN)\n";
    $c->exec("INSERT INTO system_settings (setting_key, setting_value) VALUES ('local_login_enabled', '0') ON DUPLICATE KEY UPDATE setting_value = '0'");
    $ssoAdmin = $addAnalyst('zzssoadmin', 1);
    $ssoUser  = $addAnalyst('zzssouser', 0);
    $c->exec("UPDATE analysts SET auth_provider_id = $pid WHERE id IN ($ssoAdmin, $ssoUser)");
    $signIn = function (string $user, bool $force) use ($db, $password): array {
        return run($db, 'anon', 0, 'auth/login.php', 'form:' . http_build_query(['username' => $user, 'password' => $password]), $force);
    };
    $lastLogin = fn(int $id) => $c->query("SELECT last_login_datetime FROM analysts WHERE id = $id")->fetchColumn();
    [, $raw] = $signIn('zzssoadmin', false);
    ok('without the switch, an administrator on single sign-on is refused (the control)', $lastLogin($ssoAdmin) === null && str_contains($raw, 'single sign-on'), $raw);
    [, $raw] = $signIn('zzssoadmin', true);
    ok('with the switch, the same administrator signs in with their FreeITSM password', $lastLogin($ssoAdmin) !== null, $raw);
    [, $raw] = $signIn('zzssouser', true);
    ok('...but a non-administrator on single sign-on is still refused', $lastLogin($ssoUser) === null, $raw);
    $c->exec("UPDATE analysts SET failed_login_count = 0, locked_until = NULL");
    [, $html] = run($db, 'anon', 0, 'auth/login.php', null, true);
    ok('with the switch, the password form opens without ?local=1', str_contains($html, 'break-glass ?local=1) — open straight'), substr($html, 0, 200));
    [, $html] = run($db, 'anon', 0, 'auth/login.php', null, false);
    ok('...and without it, it does not (the control)', !str_contains($html, 'break-glass ?local=1) — open straight'));

    echo "\n3. System -> Single Sign-On: how to get back in\n";
    [, $html] = run($db, 'analyst', $adm, 'system/sso/index.php');
    ok('the note gives the ?local=1 address', str_contains($html, 'id="localOffNote"') && str_contains($html, 'login?local=1'), substr($html, 0, 300));
    ok('...with the count of administrators who can use a password', str_contains($html, 'not moved onto single sign-on'));
    // Every administrator onto single sign-on (the schema's own admin account too).
    $c->exec("UPDATE analysts SET auth_provider_id = $pid WHERE is_admin = 1 AND auth_provider_id IS NULL");
    [, $html] = run($db, 'analyst', $adm, 'system/sso/index.php');
    ok('with no such administrator, it says nobody could get in', str_contains($html, 'local-off-note none') && str_contains($html, 'nobody can get in'));

    echo "\n4. Security overview\n";
    $secover = fn(bool $force): string => (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --secover ' . escapeshellarg($db) . ' ' . ($force ? '1' : '0') . ' 2>&1');
    $o = $secover(false);
    ok('local login off with no administrator able to use a password: warned', str_contains($o, 'no active administrator can sign in'), $o);
    ok('...the switch is off, so no switch warning (the control)', !str_contains($o, 'FREEITSM_FORCE_LOCAL_LOGIN is on'), $o);
    $o = $secover(true);
    ok('the switch on: warned', str_contains($o, 'FREEITSM_FORCE_LOCAL_LOGIN is on'), $o);
    $c->exec("UPDATE analysts SET auth_provider_id = NULL WHERE id = $adm");
    $o = $secover(false);
    ok('an administrator with a password again: no lock-out warning (the control)', !str_contains($o, 'no active administrator can sign in'), $o);
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$db`");
}
echo "\n" . str_repeat('=', 86) . "\nPassed: $pass   Failed: $fail\n";
exit($fail ? 1 : 0);
