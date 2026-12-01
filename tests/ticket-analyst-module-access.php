<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #497: an analyst who cannot open Tickets - a manager given Forms only, to approve -
 * was listed in the Tickets inbox as a folder and offered in every assign list.
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/ticket-analyst-module-access.php
 *
 * Through the real endpoints:
 *   1. get_analysts.php?with_access=1 says can_use_tickets per analyst (the assign lists' filter);
 *   2. get_ticket_counts.php gives no folder to an analyst without Tickets access...
 *   3. ...unless they still hold a ticket, when the folder stays, marked no_tickets_access.
 *
 * One ZZ analyst is made and deleted in `finally`; one existing ticket is borrowed for
 * step 3 and its assignee put back exactly as it was.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/tenancy.php';

$pass = 0; $fail = 0;
/** Records and prints one PASS or FAIL line. */
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}

/** Runs an endpoint in this process with the session and query given, and returns its decoded answer. */
function callEndpoint(string $file, array $session, array $get = []): array {
    $endpoint = realpath(__DIR__ . '/../api/tickets/' . $file);
    $_SESSION = $session;
    $_GET = $get;
    $cwd = getcwd();
    set_error_handler(function ($no, $msg) {
        return stripos($msg, 'session') !== false || stripos($msg, 'headers already sent') !== false;
    });
    ob_start();
    try {
        chdir(dirname($endpoint));
        include $endpoint;
    } finally {
        $raw = (string)ob_get_clean();
        chdir($cwd);
        restore_error_handler();
    }
    $d = json_decode(trim($raw), true);
    if (!is_array($d) || empty($d['success'])) {
        echo "  FAIL  {$file} did not answer: " . substr(trim($raw), 0, 300) . "\n";
        exit(1);
    }
    return $d;
}

$conn = connectToDatabase();
if (!$expected = getenv('FREEITSM_TEST_DATABASE')) { echo "Set FREEITSM_TEST_DATABASE.\n"; exit(1); }
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "Wrong database.\n"; exit(1); }

// TRAP: print first. Once output has started, the endpoints' session_start() cannot run,
// so the $_SESSION set below survives (as in tests/ticket-team-folders.php).
echo "Tickets analysts and module access (GH #497)\n";
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$session = ['analyst_id' => $admin, 'is_admin' => 1];
$zz = 0; $borrowed = null;
try {
    $tag = 'zz497' . bin2hex(random_bytes(3));
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules) VALUES (?, '!', ?, ?, 1, 0, 0)")
         ->execute([$tag, 'ZZ Forms-only manager', $tag . '@example.invalid']);
    $zz = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO analyst_modules (analyst_id, module_key) VALUES (?, 'forms')")->execute([$zz]);

    $list = callEndpoint('get_analysts.php', $session, ['with_access' => '1'])['analysts'];
    $byId = array_column($list, null, 'id');
    ok('the Forms-only analyst is marked as unable to use Tickets', isset($byId[$zz]) && $byId[$zz]['can_use_tickets'] === false);
    ok('an administrator is marked as able to', isset($byId[$admin]) && $byId[$admin]['can_use_tickets'] === true);
    $plain = callEndpoint('get_analysts.php', $session)['analysts'];
    ok('the shared list (other modules\' pickers) is unchanged - no flag, nobody removed',
       !array_key_exists('can_use_tickets', $plain[0] ?? []) && in_array($zz, array_map('intval', array_column($plain, 'id')), true));

    $folders = array_column(callEndpoint('get_ticket_counts.php', $session)['analysts'], null, 'id');
    ok('no Tickets folder for an analyst who cannot open Tickets', !isset($folders[$zz]));
    ok('the viewer still has a folder', isset($folders[$admin]) && $folders[$admin]['no_tickets_access'] === false);

    $borrowed = $conn->query("SELECT id, assigned_analyst_id FROM tickets ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($borrowed) {
        $conn->prepare("UPDATE tickets SET assigned_analyst_id = ? WHERE id = ?")->execute([$zz, $borrowed['id']]);
        $folders = array_column(callEndpoint('get_ticket_counts.php', $session)['analysts'], null, 'id');
        ok('holding a ticket, they keep a folder - the ticket is not hidden', isset($folders[$zz]) && $folders[$zz]['count'] >= 1);
        ok('...marked as having no Tickets access', isset($folders[$zz]) && $folders[$zz]['no_tickets_access'] === true);
    } else {
        ok('a ticket to borrow exists on the test install', false);
    }
} finally {
    if ($borrowed) $conn->prepare("UPDATE tickets SET assigned_analyst_id = ? WHERE id = ?")->execute([$borrowed['assigned_analyst_id'], $borrowed['id']]);
    if ($zz) {
        $conn->prepare("DELETE FROM analyst_modules WHERE analyst_id = ?")->execute([$zz]);
        $conn->prepare("DELETE FROM analysts WHERE id = ? AND username LIKE 'zz497%'")->execute([$zz]);
    }
}
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
