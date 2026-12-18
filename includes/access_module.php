<?php
/**
 * The Access module (Access-Module-Design): the one-time upgrade that moves access
 * services out of Forms without anybody losing them.
 *
 * Until this module, access services were the "Access services" tab on Forms -> Settings,
 * behind the capability 'forms.access_services', reached by anyone with the Forms module.
 * Now they are the Access module's, behind 'access.services'. The DATA does not move -
 * the same access_* tables - so the only things that can be lost are permissions:
 *
 *   1. Roles. A role holding 'forms.access_services' is rewritten to 'access.services'; a
 *      role holding the Forms umbrella ('forms.manage', which used to cover access
 *      services) is given 'access.services' too. (The alias in capAliases() covers the
 *      old key between the code update and this step; nothing covers the umbrella.)
 *   2. Module access. An analyst or team restricted to a list of modules gets 'access'
 *      beside 'forms' - with the same access level - when they hold the permission, so
 *      a restricted analyst who managed services in Forms can still reach them.
 *      All-access analysts and teams need nothing. Analysts and teams without the
 *      permission are left alone: they could never see access services anyway.
 *
 * Run once by Database Verification (api/system/db_verify.php), guarded by the marker
 * setting 'access_module_upgraded'. TRAP: guarded by the marker, not by "is there still
 * an old key?" - an administrator who later takes Access away from a team must never be
 * overruled by a re-run.
 */

/**
 * GH #566: what this analyst may do with access services - the one place the five grants
 * are read. "Manage access services and who has them" (and the Access umbrella) is all of
 * it; each "_high" grant includes low and medium.
 *
 * @return array{full:bool, configure:bool, configure_high:bool, members:bool, members_high:bool, any:bool, emergency:bool}
 */
function accessRights(PDO $conn, int $analystId): array
{
    static $memo = [];
    if (isset($memo[$analystId])) return $memo[$analystId];
    // Written out, one guard call per grant: tests/cap-enum-usage.php wants every check
    // handed a Cap::X directly, never through a helper closure.
    $on = $analystId > 0;
    $full = $on && analystHasCapability($conn, $analystId, Cap::ACCESS_SERVICES);
    $cfgHigh = $full || ($on && analystHasCapability($conn, $analystId, Cap::ACCESS_CONFIGURE_HIGH));
    $memHigh = $full || ($on && analystHasCapability($conn, $analystId, Cap::ACCESS_MEMBERS_HIGH));
    $cfg = $cfgHigh || ($on && analystHasCapability($conn, $analystId, Cap::ACCESS_CONFIGURE));
    $mem = $memHigh || ($on && analystHasCapability($conn, $analystId, Cap::ACCESS_MEMBERS));
    // GH #574: an emergency add past "Changes need an approved request" - the Access umbrella only.
    $emergency = $on && analystHasCapability($conn, $analystId, Cap::ACCESS_MANAGE);
    return $memo[$analystId] = ['full' => $full, 'configure' => $cfg, 'configure_high' => $cfgHigh,
                                'members' => $mem, 'members_high' => $memHigh, 'any' => $cfg || $mem, 'emergency' => $emergency];
}

/** GH #566: may these rights set up a service of this sensitivity? High needs the _high grant. */
function accessMayConfigure(array $rights, ?string $sensitivity): bool
{
    return $sensitivity === 'high' ? $rights['configure_high'] : $rights['configure'];
}

/** GH #566: may these rights add or remove people on a service of this sensitivity? */
function accessMayChangeMembers(array $rights, ?string $sensitivity): bool
{
    return $sensitivity === 'high' ? $rights['members_high'] : $rights['members'];
}

/** The marker setting: present = the upgrade has run on this install. */
const ACCESS_MODULE_UPGRADE_MARKER = 'access_module_upgraded';

/**
 * Run the upgrade if it has not run. Returns human-readable lines for Database
 * Verification's results (empty when there was nothing to do or it ran before).
 *
 * @return string[]
 */
function accessModuleUpgrade(PDO $conn): array
{
    try {
        $done = $conn->prepare("SELECT 1 FROM system_settings WHERE setting_key = ?");
        $done->execute([ACCESS_MODULE_UPGRADE_MARKER]);
        if ($done->fetchColumn()) return [];
        // Needs the RBAC and module tables; on a database that predates them, the next run.
        $conn->query("SELECT 1 FROM rbac_role_capabilities LIMIT 1");
        $conn->query("SELECT 1 FROM analyst_modules LIMIT 1");
    } catch (Throwable $e) {
        return [];
    }

    $lines = [];
    $conn->beginTransaction();
    try {
        // 1. Roles: the old key becomes the new one; the Forms umbrella also gets it.
        $ins = $conn->exec(
            "INSERT IGNORE INTO rbac_role_capabilities (role_id, capability_key, is_demo)
             SELECT role_id, 'access.services', MAX(is_demo)
               FROM rbac_role_capabilities
              WHERE capability_key IN ('forms.access_services', 'forms.manage')
              GROUP BY role_id"
        );
        $conn->exec("DELETE FROM rbac_role_capabilities WHERE capability_key = 'forms.access_services'");
        if ($ins) $lines[] = "Gave $ins role(s) the Access permission 'Manage access services and who has them' (it was on Forms)";

        // Who holds it now, through a role: analysts directly, teams through team roles.
        $holder = "SELECT rc.role_id FROM rbac_role_capabilities rc JOIN rbac_roles r ON r.id = rc.role_id AND r.is_active = 1
                    WHERE rc.capability_key IN ('access.services', 'access.manage')";
        $analysts = $conn->query(
            "SELECT DISTINCT am.analyst_id, am.access_level
               FROM analyst_modules am
              WHERE am.module_key = 'forms'
                AND (am.analyst_id IN (SELECT ar.analyst_id FROM rbac_analyst_roles ar WHERE ar.role_id IN ($holder))
                  OR am.analyst_id IN (SELECT at.analyst_id FROM analyst_teams at JOIN rbac_team_roles tr ON tr.team_id = at.team_id
                                        WHERE tr.role_id IN ($holder)))"
        )->fetchAll(PDO::FETCH_ASSOC);
        $addA = $conn->prepare("INSERT IGNORE INTO analyst_modules (analyst_id, module_key, access_level) VALUES (?, 'access', ?)");
        $nA = 0;
        foreach ($analysts as $a) { $addA->execute([(int)$a['analyst_id'], $a['access_level']]); $nA += $addA->rowCount(); }

        $teams = $conn->query(
            "SELECT DISTINCT tm.team_id, tm.access_level, tm.is_demo
               FROM team_modules tm
              WHERE tm.module_key = 'forms'
                AND tm.team_id IN (SELECT tr.team_id FROM rbac_team_roles tr WHERE tr.role_id IN ($holder))"
        )->fetchAll(PDO::FETCH_ASSOC);
        $addT = $conn->prepare("INSERT IGNORE INTO team_modules (team_id, module_key, access_level, is_demo) VALUES (?, 'access', ?, ?)");
        $nT = 0;
        foreach ($teams as $t) { $addT->execute([(int)$t['team_id'], $t['access_level'], (int)$t['is_demo']]); $nT += $addT->rowCount(); }
        if ($nA || $nT) $lines[] = "Gave the Access module to $nA analyst(s) and $nT team(s) restricted to a list of modules who manage access services";

        $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)")
             ->execute([ACCESS_MODULE_UPGRADE_MARKER, gmdate('Y-m-d H:i:s')]);
        $conn->commit();
    } catch (Throwable $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        error_log('accessModuleUpgrade: ' . $e->getMessage());
        return ['Could not move access services permissions to the Access module yet: ' . $e->getMessage() . ' - it will be tried again on the next run'];
    }
    return $lines;
}
