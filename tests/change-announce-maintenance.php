<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Changes: announce a change's outage on Service Status as planned maintenance.
 *
 *   php tests/change-announce-maintenance.php      (run from a TEST install, never a real one)
 *
 * ChangesService::announce() / withdrawAnnouncement() / announcements():
 *   - announcing makes a scheduled status_planned row that names the change and
 *     carries its services, and records it in the change's history;
 *   - the change's section lists it and another change's does not; the Service
 *     Status list says which change it came from; an edit there keeps the change;
 *   - withdrawing cancels it and records that; another change cannot withdraw it;
 *   - refused: no start, no service, read-only Changes, and no Service Status -
 *     which also gets no section at all.
 *
 * Writes, and removes in a finally block by the ids it got back: one ZZ service,
 * two ZZ changes, their planned maintenance and three ZZ analysts.
 * Control: drop the change_id UPDATE in statusPlannedSave() and the checks that
 * the row names the change fail.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/tenancy.php';
require_once __DIR__ . '/../includes/services/changes.php';
require_once __DIR__ . '/../includes/service_status_planned.php';

$pass = 0; $fail = 0;
/**
 * Records and prints one PASS or FAIL line.
 *
 * @param string $what  what is being checked, in a few words
 * @param bool $cond  true when the check passed
 * @param string $detail  shown after a failure - the values that disagreed
 */
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}

/**
 * Runs $fn and returns the ServiceError message it refused with, or null when it went through.
 *
 * @param callable $fn  the call that should be refused
 */
function refusal(callable $fn): ?string {
    try { $fn(); return null; }
    catch (ServiceError $e) { return $e->getMessage(); }
}

echo "\nChanges: announce maintenance on Service Status\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
if (!statusPlannedReady($conn) || !statusPlannedChangeReady($conn)) { echo "  SKIP  run Database Verification first\n"; exit(0); }

$made = ['analysts' => [], 'changes' => [], 'planned' => []];
$serviceId = 0;
try {
    // A fresh analyst per case: analystModuleLevel() caches per analyst and module.
    $analyst = function (string $name, ?array $modules) use ($conn, &$made): ActorContext {
        $conn->prepare("INSERT INTO analysts (username, full_name, email, password_hash, is_active, can_access_all_tenants, can_access_all_modules) VALUES (?, ?, ?, '!', 1, 1, ?)")
             ->execute([$name, $name, $name . '@example.invalid', $modules === null ? 1 : 0]);
        $id = $made['analysts'][] = (int)$conn->lastInsertId();
        foreach ($modules ?? [] as $key => $level) {
            $conn->prepare("INSERT INTO analyst_modules (analyst_id, module_key, access_level) VALUES (?, ?, ?)")->execute([$id, $key, $level]);
        }
        return new ActorContext(actorId: $id, companyScope: null);
    };
    $ctx = $analyst('zz_ann_all', null);
    $default = (int)getDefaultTenantId($conn);
    $changeId = $made['changes'][] = ChangesService::createChange($conn, $ctx, $default, ['title' => 'ZZ announce']);
    $other    = $made['changes'][] = ChangesService::createChange($conn, $ctx, $default, ['title' => 'ZZ announce other']);
    $conn->prepare("INSERT INTO status_services (name) VALUES ('ZZ Announce phones')")->execute();
    $serviceId = (int)$conn->lastInsertId();
    $impact = $conn->query("SELECT id FROM service_impact_levels WHERE is_active = 1 ORDER BY severity_order LIMIT 1")->fetchColumn();
    $services = [['service_id' => $serviceId, 'impact_level_id' => $impact === false ? null : (int)$impact]];
    // Tomorrow, so it stays upcoming: a start already passed would start it at once.
    $start = gmdate('Y-m-d H:i:s', time() + 86400);
    $end   = gmdate('Y-m-d H:i:s', time() + 86400 + 7200);
    $lastAudit = function (int $cid) use ($conn): array {
        $s = $conn->prepare("SELECT action_type, field_name, old_value, new_value FROM change_audit WHERE change_id = ? ORDER BY id DESC LIMIT 1");
        $s->execute([$cid]);
        return $s->fetch(PDO::FETCH_ASSOC) ?: [];
    };

    echo "\nAnnouncing\n";
    $pid = $made['planned'][] = ChangesService::announce($conn, $ctx, $changeId, ['title' => 'ZZ Phones down', 'start' => $start, 'end' => $end, 'services' => $services]);
    $row = statusPlannedLoad($conn, $pid);
    ok('it is upcoming planned maintenance, not yet an incident', $row['state'] === 'scheduled' && $row['incident_id'] === null, json_encode($row));
    ok('it names the change', (int)$row['change_id'] === $changeId, (string)$row['change_id']);
    ok('it has the window it was given', $row['planned_start_datetime'] === $start && $row['planned_end_datetime'] === $end);
    $n = $conn->prepare("SELECT COUNT(*) FROM status_planned_services WHERE planned_id = ? AND service_id = ?");
    $n->execute([$pid, $serviceId]);
    ok('it carries the service', (int)$n->fetchColumn() === 1);
    $a = $lastAudit($changeId);
    ok("the change's history records it", ($a['action_type'] ?? '') === 'announcement' && ($a['new_value'] ?? '') === 'ZZ Phones down', json_encode($a));

    echo "\nWhere it shows\n";
    $mine = ChangesService::announcements($conn, $ctx->actorId, $changeId);
    ok("the change's section lists it", $mine !== null && array_column($mine['list'], 'id') === [$pid], json_encode($mine['list'] ?? null));
    ok('...with the services and impact levels for the dialog', $mine !== null && in_array($serviceId, array_map('intval', array_column($mine['services'], 'id')), true) && isset($mine['impacts']));
    $theirs = ChangesService::announcements($conn, $ctx->actorId, $other);
    ok("another change's section does not", $theirs !== null && $theirs['list'] === []);
    $board = array_values(array_filter(statusPlannedList($conn, ['states' => STATUS_PLANNED_STATES]), fn($p) => $p['id'] === $pid));
    ok('the Service Status list says which change it came from', ($board[0]['change_id'] ?? null) === $changeId, json_encode($board));
    statusPlannedSave($conn, $ctx, ['id' => $pid, 'title' => 'ZZ Phones down (moved)', 'start' => $start, 'end' => $end, 'services' => $services]);
    ok('an edit on Service Status keeps the change', (int)statusPlannedLoad($conn, $pid)['change_id'] === $changeId);

    echo "\nWithdrawing\n";
    $r = refusal(fn() => ChangesService::withdrawAnnouncement($conn, $ctx, $other, $pid));
    ok('another change cannot withdraw it', $r !== null && str_contains($r, 'not found'), (string)$r);
    ok('...and it is still upcoming', statusPlannedLoad($conn, $pid)['state'] === 'scheduled');
    ChangesService::withdrawAnnouncement($conn, $ctx, $changeId, $pid);
    ok('withdrawn, it is cancelled', statusPlannedLoad($conn, $pid)['state'] === 'cancelled');
    $a = $lastAudit($changeId);
    ok("the change's history records that, with the title", ($a['action_type'] ?? '') === 'announcement' && ($a['old_value'] ?? '') === 'ZZ Phones down (moved)' && $a['new_value'] === null, json_encode($a));

    echo "\nRefusals\n";
    $r = refusal(fn() => ChangesService::announce($conn, $ctx, $changeId, ['title' => 'ZZ no start', 'services' => $services]));
    ok('no start is refused', $r !== null && str_contains($r, 'starts'), (string)$r);
    $r = refusal(fn() => ChangesService::announce($conn, $ctx, $changeId, ['title' => 'ZZ no service', 'start' => $start, 'services' => []]));
    ok('no service is refused', $r !== null && str_contains($r, 'service'), (string)$r);
    $readOnly = $analyst('zz_ann_chg_read', ['changes' => 'read', 'service-status' => 'full']);
    $r = refusal(fn() => ChangesService::announce($conn, $readOnly, $changeId, ['title' => 'ZZ read', 'start' => $start, 'services' => $services]));
    ok('read-only Changes is refused', $r !== null && str_contains($r, 'read-only'), (string)$r);
    $noStatus = $analyst('zz_ann_no_status', ['changes' => 'full']);
    $r = refusal(fn() => ChangesService::announce($conn, $noStatus, $changeId, ['title' => 'ZZ none', 'start' => $start, 'services' => $services]));
    ok('no Service Status is refused', $r !== null && str_contains($r, 'Service Status'), (string)$r);
    ok('...and gets no section at all', ChangesService::announcements($conn, $noStatus->actorId, $changeId) === null);
    $c = $conn->prepare("SELECT COUNT(*) FROM status_planned WHERE change_id = ?");
    $c->execute([$changeId]);
    ok('nothing refused was saved', (int)$c->fetchColumn() === 1);
} catch (Throwable $e) {
    $fail++;
    echo "  FAIL  unexpected: " . $e->getMessage() . "\n";
} finally {
    // By id too: a row that failed to name its change is not found by change_id.
    foreach ($made['planned'] as $id) $conn->prepare("DELETE FROM status_planned WHERE id = ?")->execute([$id]);
    foreach ($made['changes'] as $cid) {
        $conn->prepare("DELETE FROM status_planned WHERE change_id = ?")->execute([$cid]);
        $conn->prepare("DELETE FROM change_audit WHERE change_id = ?")->execute([$cid]);
        $conn->prepare("DELETE FROM changes WHERE id = ?")->execute([$cid]);
    }
    if ($serviceId) $conn->prepare("DELETE FROM status_services WHERE id = ?")->execute([$serviceId]);
    foreach ($made['analysts'] as $aid) {
        $conn->prepare("DELETE FROM analyst_modules WHERE analyst_id = ?")->execute([$aid]);
        $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$aid]);
    }
}

echo "\n" . str_repeat('=', 70) . "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
