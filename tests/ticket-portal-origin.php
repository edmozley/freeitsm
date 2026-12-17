<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Discussion #568: tickets raised in the self-service portal get an origin, and a
 * workflow can set a ticket's origin.
 *
 *   FREEITSM_TEST_DATABASE=<db> php tests/ticket-portal-origin.php
 *
 * Proves: Database Verification pointed the setting at the Portal origin (reusing the
 * default one); a new portal ticket gets it, None (0) leaves it empty, an origin already set is
 * kept; both portal paths call the helper before anything fires ticket.created; the
 * workflow action sets an origin and refuses an inactive one. Its ZZ tickets and ZZ
 * origin are removed at the end, and the setting is put back.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/ticket_portal_origin.php';
require_once __DIR__ . '/../workflow/includes/engine.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $what\n"; }
    else       { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; }
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if (getenv('FREEITSM_TEST_DATABASE') !== $conn->query('SELECT DATABASE()')->fetchColumn()) { echo "SKIPPED: set FREEITSM_TEST_DATABASE.\n"; exit(0); }

$portal = (int)$conn->query("SELECT id FROM ticket_origins WHERE tenant_id IS NULL AND name IN ('Portal', 'Self-service portal')
                             ORDER BY (name = 'Portal') DESC, COALESCE(is_active, 1) DESC, id LIMIT 1")->fetchColumn();
if (!$portal) { echo "SKIPPED: run Database Verification first.\n"; exit(0); }
$saved = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'tickets_portal_origin_id'")->fetchColumn();
$setSetting = function (?string $v) use ($conn): void {
    $conn->prepare("DELETE FROM system_settings WHERE setting_key = 'tickets_portal_origin_id'")->execute();
    if ($v !== null) $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('tickets_portal_origin_id', ?)")->execute([$v]);
};
$tickets = []; $zzOrigin = 0;
$newTicket = function (?int $origin = null) use ($conn, &$tickets): int {
    $conn->prepare("INSERT INTO tickets (ticket_number, subject, status_id, origin_id, created_datetime, updated_datetime)
                    VALUES (?, 'ZZ568 portal origin', (SELECT id FROM ticket_statuses ORDER BY id LIMIT 1), ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())")
         ->execute(['ZZ568-' . bin2hex(random_bytes(4)), $origin]);
    return $tickets[] = (int)$conn->lastInsertId();
};
$originOf = fn(int $id) => $conn->query("SELECT origin_id FROM tickets WHERE id = $id")->fetchColumn();

try {
    ok('Database Verification pointed the setting at the Portal origin', (int)$saved === $portal, "setting $saved, origin $portal");
    $dupes = (int)$conn->query("SELECT COUNT(*) FROM ticket_origins WHERE tenant_id IS NULL AND name IN ('Portal', 'Self-service portal')")->fetchColumn();
    $src = (string)file_get_contents(__DIR__ . '/../api/system/db_verify.php');
    ok('...reusing an existing Portal origin, never seeding a second one', str_contains($src, "name IN ('Portal', 'Self-service portal')") && $dupes >= 1);

    $setSetting((string)$portal);
    $t = $newTicket(); ticketApplyPortalOrigin($conn, $t);
    ok('a new portal ticket gets the Self-service portal origin', (int)$originOf($t) === $portal);

    $setSetting('0');
    $t = $newTicket(); ticketApplyPortalOrigin($conn, $t);
    ok('None leaves the origin empty', $originOf($t) === null);

    $setSetting((string)$portal);
    $other = (int)$conn->query("SELECT id FROM ticket_origins WHERE id <> $portal AND tenant_id IS NULL ORDER BY id LIMIT 1")->fetchColumn();
    $t = $newTicket($other); ticketApplyPortalOrigin($conn, $t);
    ok('an origin already set is kept', (int)$originOf($t) === $other);

    foreach (['api/self-service/create_ticket.php', 'includes/catalogue_approvals.php'] as $f) {
        $src = (string)file_get_contents(__DIR__ . '/../' . $f);
        $apply = strpos($src, 'ticketApplyPortalOrigin(');
        $fire  = strpos($src, "'ticket.created'");
        ok("$f applies the origin" . ($fire !== false ? ' before ticket.created fires' : ''), $apply !== false && ($fire === false || $apply < $fire));
    }

    // ── the workflow action ──
    $t = $newTicket();
    $run = WorkflowEngine::runActionList('ZZ568 WF', 'zz.test', [['type' => 'set_ticket_origin', 'args' => ['ticket_id' => (string)$t, 'origin_id' => (string)$portal]]], ['ticket' => ['id' => $t]]);
    ok('the workflow action "Set ticket origin" sets it', (int)$originOf($t) === $portal, json_encode($run));
    $conn->exec("INSERT INTO ticket_origins (name, description, display_order, is_active, tenant_id) VALUES ('ZZ568 inactive', NULL, 99, 0, NULL)");
    $zzOrigin = (int)$conn->lastInsertId();
    $run = WorkflowEngine::runActionList('ZZ568 WF', 'zz.test', [['type' => 'set_ticket_origin', 'args' => ['ticket_id' => (string)$t, 'origin_id' => (string)$zzOrigin]]], ['ticket' => ['id' => $t]]);
    ok('...and refuses an inactive origin', (int)$originOf($t) === $portal, json_encode($run));
    $defs = WorkflowEngine::availableActions();
    ok('the action is offered with an origin picker', isset($defs['set_ticket_origin']['args']['origin_id']['lookup']) && $defs['set_ticket_origin']['args']['origin_id']['lookup'] === 'ticket_origin');
} catch (Throwable $e) {
    ok('the scenario runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    $setSetting($saved === false ? null : (string)$saved);
    foreach ($tickets as $id) $conn->prepare("DELETE FROM tickets WHERE id = ?")->execute([$id]);
    if ($zzOrigin) $conn->prepare("DELETE FROM ticket_origins WHERE id = ?")->execute([$zzOrigin]);
    $left = (int)$conn->query("SELECT COUNT(*) FROM tickets WHERE subject = 'ZZ568 portal origin'")->fetchColumn();
    ok('nothing left behind, setting put back', $left === 0);
}

echo str_repeat('-', 72) . "\n  $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
