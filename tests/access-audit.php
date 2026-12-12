<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The Access audit trail (access_audit) - every change to a service's own settings, and to
 * Access -> Settings, with who made it and when.
 *
 *   - a new service is one 'created' row; an edit is one row per field that changed, in the
 *     words a person reads (the owner's name, not their id); a save that changes nothing and a
 *     save that is refused write nothing
 *   - deleting a service leaves a 'deleted' row, and its earlier rows stay (no foreign key)
 *   - Access -> Settings changes land in the trail with service_id NULL, fallback reviewers by name
 *   - over HTTP: the service page's ?action=history and the settings page's ?view=history
 *
 * ZZ fixtures (people, a team, services) removed afterwards with their audit rows; settings put back.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest php tests/access-audit.php
 *
 * @wiki Access-Services-Developer-Guide
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/service_context.php';
require_once 'includes/services/access_reviews.php';

$pass = 0; $fail = 0;
/** Prints one PASS or FAIL line and counts it. */
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 300) : '') . "\n"; }
}

echo "\nAccess audit trail\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes ZZ rows.\n");
if (!AccessServicesService::auditReady($conn) || !AccessReviewsService::ready($conn)) exit("Run Database Verification first.\n");
$url = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
$sessDir = rtrim(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp', '/');

$tag = 'ZZaud' . bin2hex(random_bytes(3));
$tenant = (int)getDefaultTenantId($conn);
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$actor = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$made = ['users' => [], 'teams' => [], 'services' => []];
$savedSettings = [];
foreach (array_keys(AccessReviewsService::DEFAULTS) as $k) {
    $s = $conn->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?'); $s->execute([$k]);
    $v = $s->fetchColumn(); $savedSettings[$k] = $v === false ? null : $v;
}
$settingsAuditFrom = (int)$conn->query('SELECT COALESCE(MAX(id), 0) FROM access_audit')->fetchColumn();
$logsFrom = (int)$conn->query('SELECT COALESCE(MAX(id), 0) FROM system_logs')->fetchColumn();
$session = null;

try {
    $person = function (string $n) use ($conn, $tag, $tenant, &$made): int {
        $conn->prepare("INSERT INTO users (email, display_name, is_active, tenant_id) VALUES (?, ?, 1, ?)")->execute(["$tag.$n@example.invalid", "$tag $n", $tenant]);
        return $made['users'][] = (int)$conn->lastInsertId();
    };
    $ann = $person('ann'); $ben = $person('ben');
    $conn->prepare("INSERT INTO teams (name, is_active) VALUES (?, 1)")->execute(["$tag team"]);
    $team = $made['teams'][] = (int)$conn->lastInsertId();
    $rows = function (int $sid) use ($conn): array {
        $s = $conn->prepare('SELECT field_name, old_value, new_value, analyst_id FROM access_audit WHERE service_id = ? ORDER BY id');
        $s->execute([$sid]);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    };
    $groups = [['method' => 'manual', 'label' => "$tag share", 'manual_team_id' => $team]];

    echo "\nA service\n";
    $sid = $made['services'][] = AccessServicesService::save($conn, $actor, ['name' => "$tag Finance", 'tenant_id' => $tenant, 'owner_user_id' => $ann, 'groups' => $groups]);
    $r = $rows($sid);
    ok("a new service is one 'created' row, by the analyst", count($r) === 1 && $r[0]['field_name'] === 'created' && (int)$r[0]['analyst_id'] === $admin, $r);

    AccessServicesService::save($conn, $actor, ['id' => $sid, 'owner_user_id' => $ben, 'review_months' => 6, 'min_members' => 2]);
    $r = array_slice($rows($sid), 1);
    $by = []; foreach ($r as $x) $by[$x['field_name']] = $x;
    ok('an edit is one row per field that changed (owner, review, keep at least)', count($r) === 3 && isset($by['owner'], $by['review_months'], $by['min_members']), $r);
    ok('...in words a person reads: the owner by name, not id', ($by['owner']['old_value'] ?? '') === "$tag ann" && ($by['owner']['new_value'] ?? '') === "$tag ben", $by['owner'] ?? null);
    ok('...with what it was before', ($by['review_months']['old_value'] ?? '') === '3' && ($by['review_months']['new_value'] ?? '') === '6');

    $n = count($rows($sid));
    AccessServicesService::save($conn, $actor, ['id' => $sid, 'owner_user_id' => $ben]);
    ok('a save that changes nothing writes nothing', count($rows($sid)) === $n);
    try { AccessServicesService::save($conn, $actor, ['id' => $sid, 'name' => '']); } catch (Throwable $e) { /* refused, as it should be */ }
    ok('a refused save writes nothing', count($rows($sid)) === $n);
    AccessServicesService::save($conn, $actor, ['id' => $sid, 'groups' => [['method' => 'manual', 'label' => "$tag share two", 'manual_team_id' => $team]]]);
    $last = array_slice($rows($sid), -1)[0];
    ok('changing the groups is recorded with the group names', $last['field_name'] === 'groups' && str_contains((string)$last['new_value'], 'share two') && str_contains((string)$last['old_value'], "$tag share"), $last);

    $sid2 = $made['services'][] = AccessServicesService::save($conn, $actor, ['name' => "$tag Spare", 'tenant_id' => $tenant, 'owner_user_id' => $ann, 'groups' => $groups]);
    AccessServicesService::delete($conn, $actor, $sid2);
    $r = $rows($sid2);
    ok("deleting leaves a 'deleted' row, and the earlier rows stay", count($r) === 2 && $r[1]['field_name'] === 'deleted' && $r[1]['old_value'] === "$tag Spare", $r);
    $tr = AccessServicesService::auditTrail($conn, $sid);
    ok('auditTrail() reads newest first, with the analyst\'s name', $tr && $tr[0]['field'] === 'groups' && $tr[0]['by'] !== null, $tr[0] ?? null);

    echo "\nAccess -> Settings\n";
    AccessReviewsService::saveSettings($conn, ['access_review_days' => (string)((int)AccessReviewsService::settings($conn)['access_review_days'] === 21 ? 22 : 21),
        'access_review_fallback' => json_encode([$tenant => $ann])], $admin);
    $s = $conn->prepare('SELECT field_name, old_value, new_value FROM access_audit WHERE service_id IS NULL AND id > ? ORDER BY id');
    $s->execute([$settingsAuditFrom]);
    $set = []; foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $x) $set[$x['field_name']] = $x;
    ok('a settings change lands in the trail, with no service', isset($set['access_review_days']), array_keys($set));
    ok('...and the fallback reviewer by name, not id', str_contains((string)($set['access_review_fallback']['new_value'] ?? ''), "$tag ann"), $set['access_review_fallback'] ?? null);

    if ($url === '') {
        echo "  SKIP  the HTTP checks (set FREEITSM_TEST_URL)\n";
    } else {
        echo "\nOver HTTP\n";
        $session = 'zzaud' . bin2hex(random_bytes(6));
        file_put_contents("$sessDir/sess_$session", 'analyst_id|i:' . $admin . ';analyst_name|s:2:"zz";is_admin|i:1;csrf_token|s:64:"' . str_repeat('a', 64) . '";');
        $get = function (string $path) use ($url, $session): array {
            $ch = curl_init("$url/$path");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => 'PHPSESSID=' . $session, CURLOPT_TIMEOUT => 30]);
            $b = (string)curl_exec($ch);
            return json_decode($b, true) ?: ['raw' => substr($b, 0, 200)];
        };
        $d = $get("api/forms/access_services.php?action=history&id=$sid");
        ok("the service page's Audit trail tab gets the rows", ($d['success'] ?? false) && count($d['history'] ?? []) === count($rows($sid)), $d);
        $d = $get('api/access/settings.php?view=history');
        ok('Access -> Settings gets its History', ($d['success'] ?? false) && (bool)array_filter($d['history'] ?? [], fn($h) => $h['field'] === 'access_review_days'), $d['history'][0] ?? $d);
        $d = $get('api/forms/access_services.php?action=history&id=999999999');
        ok('a service that does not exist is refused, not an empty trail', ($d['success'] ?? true) === false);
    }
} finally {
    if ($session) @unlink("$sessDir/sess_$session");
    $in = fn(array $ids) => implode(',', array_map('intval', $ids ?: [0]));
    $svcs = $in($made['services']);
    $conn->exec("DELETE FROM access_audit WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_audit WHERE service_id IS NULL AND id > $settingsAuditFrom");
    $conn->exec("DELETE FROM access_grants WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_service_groups WHERE service_id IN ($svcs)");
    $conn->exec("DELETE FROM access_services WHERE id IN ($svcs)");
    $conn->exec('DELETE FROM teams WHERE id IN (' . $in($made['teams']) . ')');
    $conn->exec('DELETE FROM users WHERE id IN (' . $in($made['users']) . ')');
    foreach ($savedSettings as $k => $v) {
        if ($v === null) $conn->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$k]);
        else $conn->prepare('UPDATE system_settings SET setting_value = ? WHERE setting_key = ?')->execute([$v, $k]);
    }
    $conn->exec("DELETE FROM system_logs WHERE log_type = 'access_review_settings' AND id > $logsFrom");
}

echo "\n" . str_repeat('=', 70) . "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
