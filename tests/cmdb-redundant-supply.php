<?php
/* 🔴 NEVER OVER THE WEB. A test writes to the real tables and only tidies up if it runs
   to the end. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #523: redundant supplies, and "If these failed" with several CIs at once.
 *
 * The requester's own example and acceptance cases, on CIs drawn by hand:
 *
 *   SERVER-A is powered by UPS-A and UPS-B (redundant supply)   SERVER-B is powered by UPS-A
 *   VM-A depends on SERVER-A                                    SERVER-A depends on SWITCH
 *   SERVER-C is powered by PDU-1 and PDU-2, both of which depend on UPS-C (a shared upstream)
 *
 *   | Failed          | SERVER-A           | SERVER-B        |
 *   | UPS-A           | redundancy reduced | affected        |
 *   | UPS-B           | redundancy reduced | (not reached)   |
 *   | UPS-A and UPS-B | affected           | affected        |
 *
 * Plus: the combined walk is not the union of single failures; the outage travels on to
 * VM-A; a shared upstream supply is counted by what is actually lost; other dependencies
 * stay mandatory; unknown stays visible under the strict setting; the "switching" limit is
 * listed; and with no type marked as a supply, everything is as before.
 * Everything is ZZRS-prefixed and removed in `finally`.
 *
 * Run:  php tests/cmdb-redundant-supply.php
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/tenancy.php';
require_once __DIR__ . '/../includes/cmdb_impact.php';
require_once __DIR__ . '/../includes/services/cmdb.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}
echo "\nRedundant supplies and combined failures (GH #523)\n" . str_repeat('=', 70) . "\n";

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$ctx = new ActorContext(1, null, 'ui', 'en', 'Administrator');
$cis = []; $types = [];
$setting = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'cmdb_impact_unknown_members'")->fetchColumn();

try {
    $classId = (int)$conn->query("SELECT c.id FROM cmdb_classes c WHERE c.is_active = 1 AND NOT EXISTS (SELECT 1 FROM cmdb_class_properties p
        WHERE p.class_id = c.id AND p.is_required = 1 AND p.property_type = 'object_ref') ORDER BY c.id LIMIT 1")->fetchColumn();
    $req = [];
    foreach ($conn->query("SELECT id, property_key, property_type FROM cmdb_class_properties WHERE class_id = $classId AND is_required = 1")->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $o = $conn->prepare('SELECT option_value FROM cmdb_class_property_options WHERE property_id = ? LIMIT 1');
        $o->execute([$p['id']]);
        $req[$p['property_key']] = match ($p['property_type']) { 'number' => 1, 'date' => gmdate('Y-m-d'), 'boolean' => false, 'dropdown' => $o->fetchColumn() ?: 'x', default => 'ZZRS' };
    }
    $ci = function (string $name) use ($conn, $ctx, $classId, $req, &$cis): int {
        return $cis[$name] = (int)CmdbService::saveObject($conn, $ctx, ['name' => "ZZRS $name", 'class_id' => $classId, 'properties' => $req])['id'];
    };
    $type = function (string $verb, string $direction, string $redundancy) use ($conn, &$types): int {
        $conn->prepare("INSERT INTO cmdb_relationship_types (verb, inverse_verb, impact_direction, redundancy, is_active) VALUES (?, ?, ?, ?, 1)")
            ->execute(["ZZRS $verb " . bin2hex(random_bytes(2)), "ZZRS inverse $verb " . bin2hex(random_bytes(2)), $direction, $redundancy]);
        return $types[] = (int)$conn->lastInsertId();
    };
    $powered = $type('is powered by', 'to_from', 'supply');
    $depends = $type('depends on', 'to_from', 'none');
    $rel = fn(int $from, int $to, int $t) => CmdbService::createRelationship($conn, $ctx, $from, ['to_object_id' => $to, 'relationship_type_id' => $t]);

    foreach (['UPS-A', 'UPS-B', 'UPS-C', 'PDU-1', 'PDU-2', 'SERVER-A', 'SERVER-B', 'SERVER-C', 'VM-A', 'SWITCH'] as $n) { $ci($n); }
    $rel($cis['SERVER-A'], $cis['UPS-A'], $powered);
    $rel($cis['SERVER-A'], $cis['UPS-B'], $powered);
    $rel($cis['SERVER-B'], $cis['UPS-A'], $powered);
    $rel($cis['VM-A'], $cis['SERVER-A'], $depends);
    $rel($cis['SERVER-A'], $cis['SWITCH'], $depends);
    $rel($cis['PDU-1'], $cis['UPS-C'], $depends);
    $rel($cis['PDU-2'], $cis['UPS-C'], $depends);
    $rel($cis['SERVER-C'], $cis['PDU-1'], $powered);
    $rel($cis['SERVER-C'], $cis['PDU-2'], $powered);

    $grades = function (array $roots) use ($conn, $cis): array {
        $ids = array_map(fn($r) => $cis[$r], $roots);
        $b = cmdbBlastRadiusMany($conn, $ids, cmdbImpactTenantScope($conn, $ids[0]));
        $g = [];
        foreach ($b['nodes'] as $n) { $g[substr($n['name'], 5)] = $n['grade']; }
        return [$g, $b];
    };
    $conn->exec("DELETE FROM system_settings WHERE setting_key = 'cmdb_impact_unknown_members'");

    // ---- The table ------------------------------------------------------------------------------
    [$g, $b] = $grades(['UPS-A']);
    ok('UPS-A fails: SERVER-A has redundancy reduced (UPS-B remains)', ($g['SERVER-A'] ?? null) === 'redundancy_reduced', json_encode($g));
    ok('UPS-A fails: SERVER-B is affected (its only feed)', ($g['SERVER-B'] ?? null) === 'affected');
    [$g] = $grades(['UPS-B']);
    ok('UPS-B fails: SERVER-A has redundancy reduced', ($g['SERVER-A'] ?? null) === 'redundancy_reduced', json_encode($g));
    ok('UPS-B fails: SERVER-B is not touched', !isset($g['SERVER-B']));
    [$g, $b] = $grades(['UPS-A', 'UPS-B']);
    ok('🔴 UPS-A and UPS-B fail together: SERVER-A is affected', ($g['SERVER-A'] ?? null) === 'affected', json_encode($g));
    ok('UPS-A and UPS-B fail together: SERVER-B is affected', ($g['SERVER-B'] ?? null) === 'affected');
    ok('🔴 the failed CIs themselves are not listed as affected', !isset($g['UPS-A']) && !isset($g['UPS-B']));

    // ---- Combined, not the union ------------------------------------------------------------------
    [$ga] = $grades(['UPS-A']); [$gb] = $grades(['UPS-B']);
    ok('🔴 the union of the two single failures would only say "redundancy reduced" - the combined walk says affected',
        $ga['SERVER-A'] === 'redundancy_reduced' && $gb['SERVER-A'] === 'redundancy_reduced' && $g['SERVER-A'] === 'affected');

    // ---- Case 1: the outage travels on --------------------------------------------------------------
    ok('case 1: with both supplies lost, the VM on SERVER-A is affected', ($g['VM-A'] ?? null) === 'affected', json_encode($g));
    [$g] = $grades(['UPS-A']);
    ok('...and with one lost, it only carries the reduced redundancy', ($g['VM-A'] ?? null) === 'redundancy_reduced', json_encode($g));

    // ---- Case 2: a shared upstream supply ------------------------------------------------------------
    [$g] = $grades(['UPS-C']);
    ok('🔴 case 2: two PDUs on one UPS are not independent - SERVER-C is affected when UPS-C fails', ($g['SERVER-C'] ?? null) === 'affected', json_encode($g));
    [$g] = $grades(['PDU-1']);
    ok('...while losing one PDU only reduces its redundancy', ($g['SERVER-C'] ?? null) === 'redundancy_reduced', json_encode($g));

    // ---- Case 3: other dependencies stay mandatory ----------------------------------------------------
    [$g] = $grades(['SWITCH']);
    ok('🔴 case 3: SERVER-A depends on the switch - affected, whatever its power', ($g['SERVER-A'] ?? null) === 'affected', json_encode($g));

    // ---- Limits --------------------------------------------------------------------------------------
    [$g, $b] = $grades(['UPS-A']);
    $codes = array_map(fn($l) => is_array($l) ? $l['code'] : $l, $b['limits']);
    ok('the analysis says a remaining feed is no proof it can carry the load (supply_switching)', in_array('supply_switching', $codes, true), json_encode($codes));
    $assumed = array_values(array_filter($b['limits'], fn($l) => is_array($l) && $l['code'] === 'assumed_available'))[0]['names'] ?? [];
    ok('...and names UPS-B as assumed available (no recorded state)', $assumed === ['ZZRS UPS-B'], json_encode($assumed));

    // ---- Case 4: unknown stays visible -----------------------------------------------------------------
    $conn->exec("INSERT INTO system_settings (setting_key, setting_value) VALUES ('cmdb_impact_unknown_members', 'unknown') ON DUPLICATE KEY UPDATE setting_value = 'unknown'");
    [$g] = $grades(['UPS-A']);
    ok('🔴 case 4: treat as unknown - SERVER-A is unknown, not quietly "reduced"', ($g['SERVER-A'] ?? null) === 'unknown', json_encode($g));
    $conn->exec("DELETE FROM system_settings WHERE setting_key = 'cmdb_impact_unknown_members'");

    // ---- Case 5: nothing marked, nothing changes ------------------------------------------------------
    $conn->exec("UPDATE cmdb_relationship_types SET redundancy = 'none' WHERE id = $powered");
    [$g, $b] = $grades(['UPS-A']);
    ok('🔴 case 5: with no supply type marked, one UPS failing affects SERVER-A, as before', ($g['SERVER-A'] ?? null) === 'affected' && $b['grades_used'] === false, json_encode($g));
    $one = cmdbBlastRadius($conn, $cis['UPS-A'], cmdbImpactTenantScope($conn, $cis['UPS-A']));
    ok('the single-CI call is unchanged: the same CIs as the list call with one CI',
        array_column($one['nodes'], 'id') == array_column($b['nodes'], 'id'));
} catch (Throwable $e) {
    $fail++;
    echo "  FAIL  unexpected: " . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
} finally {
    foreach ($cis as $id) { try { CmdbService::deleteObject($conn, $ctx, $id); } catch (Throwable $e) {} }
    foreach ($types as $t) { try { $conn->prepare('DELETE FROM cmdb_relationship_types WHERE id = ?')->execute([$t]); } catch (Throwable $e) {} }
    try {
        if ($setting === false) { $conn->exec("DELETE FROM system_settings WHERE setting_key = 'cmdb_impact_unknown_members'"); }
        else { $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('cmdb_impact_unknown_members', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$setting]); }
    } catch (Throwable $e) {}
    echo '  cleanup: ' . (int)$conn->query("SELECT COUNT(*) FROM cmdb_objects WHERE name LIKE 'ZZRS %'")->fetchColumn() . ' ZZRS CIs, '
        . (int)$conn->query("SELECT COUNT(*) FROM cmdb_relationship_types WHERE verb LIKE 'ZZRS %'")->fetchColumn() . " ZZRS types left\n";
}
echo str_repeat('-', 70) . "\n  {$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
