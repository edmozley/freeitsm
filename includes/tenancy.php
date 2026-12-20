<?php
/**
 * Multi-tenancy helper — the single choke-point for tenant logic.
 *
 * A FreeITSM install can host multiple client companies ("tenants"). On a
 * single-company install everything lives inside one silent "Default" tenant,
 * so multi-tenancy stays completely invisible until a second tenant is created
 * (see isMultiTenant()).
 *
 * These functions are deliberately defensive: if the `tenants` table does not
 * exist yet (an install that hasn't run Database Verify), they degrade to
 * "single tenant, id 1" rather than throwing — so the file is safe to include
 * anywhere, at any point in the rollout.
 *
 * All functions take the caller's PDO connection (matching the rest of the
 * codebase). Per-request results are cached in statics.
 *
 * These ARE wired in: 40-odd call sites across the modules, and the company
 * switcher is live in the waffle menu. (The comment that used to sit here said
 * "foundation only, nothing wires these into queries yet" — true when it was
 * written, badly wrong by the time a security review read it and reasonably
 * concluded these guards were inert.)
 */

require_once __DIR__ . '/db_errors.php';

/** Fallback tenant id used when the tenants table doesn't exist yet. */
if (!defined('TENANCY_FALLBACK_TENANT_ID')) {
    define('TENANCY_FALLBACK_TENANT_ID', 1);
}

/**
 * May an analystCanAccess*() guard degrade to "yes" after a database error?
 *
 * ⚠️ Every one of those guards used to end with a bare:
 *
 *     } catch (Exception $e) {
 *         return true; // tenant_id column missing on a part-migrated install.
 *     }
 *
 * The intent was right — an install that has not run Database Verify has no
 * tenant_id column, and must keep working exactly as it did before multi-tenancy.
 * The catch was the problem: it was untyped, so a lock-wait timeout, a dropped
 * connection, a permissions error or a deadlock all looked identical to "not
 * migrated yet", and every one of them GRANTED cross-tenant access. A transient
 * database blip was an authorisation bypass.
 *
 * Only the two errors that genuinely mean "the schema hasn't caught up" are
 * forgiven. Anything else denies and is logged, because a guard that cannot say
 * no under load is not a guard.
 *
 * @param Exception $e  the exception a tenancy guard's query threw
 */
function tenancyDegradeAllowed(Exception $e): bool {
    if ($e instanceof PDOException && dbErrorIsMissingSchema($e)) {
        return true;   // genuinely a part-migrated install
    }
    error_log('tenancy: denying access after an unexpected database error: ' . $e->getMessage());
    return false;
}

/**
 * Does the tenants table exist? (Cached.) Lets every other function degrade
 * gracefully on an install that hasn't been migrated yet.
 *
 * ⚠️ THIS IS THE MASTER SWITCH, SO IT FAILS CLOSED. Every guard below begins with
 * `if (!isMultiTenant($conn)) return true;`, and isMultiTenant() is this function
 * two calls down. A bare `catch { $ready = false; }` therefore did not degrade one
 * guard — it turned off ALL of them, for the whole request, from a single failed
 * `SELECT 1 FROM tenants`. That is the exact fail-open F9 set out to remove, sitting
 * one frame above the seven catches F9 actually fixed; found by Erlend Volden when
 * he re-reviewed those fixes.
 *
 * So: only a genuinely missing table means "single-company install". Anything else —
 * lock-wait timeout, dropped connection, permissions — is not evidence about how many
 * companies exist, so we say "ready" and let the real queries fail into
 * tenancyDegradeAllowed(), which denies. Not cached in that case: a transient error
 * must not pin the answer for the rest of the request.
 */
function tenancyTablesReady(PDO $conn): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $conn->query("SELECT 1 FROM tenants LIMIT 1");
        return $ready = true;
    } catch (PDOException $e) {
        if (dbErrorIsMissingTable($e)) {
            return $ready = false;   // genuinely not migrated yet
        }
        error_log('tenancy: tenants table unreadable (' . $e->getMessage()
                  . ') — assuming multi-company so the guards still run');
        return true;
    }
}

/**
 * Number of tenants on this install. Returns 1 if the table isn't ready.
 *
 * ⚠️ Same rule as above: the COUNT can itself fail transiently, and answering 1 would
 * switch every guard off. A count we cannot take is reported as 2 — "assume more than
 * one company" — which engages the guards rather than bypassing them. Uncached, for
 * the same reason.
 */
function tenantCount(PDO $conn): int {
    static $count = null;
    if ($count !== null) return $count;
    if (!tenancyTablesReady($conn)) {
        return $count = 1;
    }
    try {
        $n = (int) $conn->query("SELECT COUNT(*) FROM tenants")->fetchColumn();
        return $count = ($n < 1 ? 1 : $n);
    } catch (PDOException $e) {
        error_log('tenancy: could not count tenants (' . $e->getMessage()
                  . ') — assuming multi-company so the guards still run');
        return 2;
    }
}

/**
 * Is multi-tenancy "awake"? True only once a second tenant exists. This is the
 * master switch: while false, switchers/scoping/triage all stay dormant and the
 * app behaves exactly as a single-company install.
 */
function isMultiTenant(PDO $conn): bool {
    return tenantCount($conn) > 1;
}

/**
 * The id of the silent Default tenant (the one that owns everything on a
 * single-company install). Falls back to the lowest tenant id, then to
 * TENANCY_FALLBACK_TENANT_ID. (Cached.)
 */
function getDefaultTenantId(PDO $conn): int {
    static $id = null;
    if ($id === null) {
        if (!tenancyTablesReady($conn)) {
            $id = TENANCY_FALLBACK_TENANT_ID;
        } else {
            $val = $conn->query("SELECT id FROM tenants WHERE is_default = 1 ORDER BY id LIMIT 1")->fetchColumn();
            if ($val === false) {
                $val = $conn->query("SELECT id FROM tenants ORDER BY id LIMIT 1")->fetchColumn();
            }
            $id = $val === false ? TENANCY_FALLBACK_TENANT_ID : (int) $val;
        }
    }
    return $id;
}

/**
 * All tenants as rows [id, name, slug, is_default, is_active].
 * @param bool $activeOnly only return tenants with is_active = 1
 */
function getAllTenants(PDO $conn, bool $activeOnly = false): array {
    if (!tenancyTablesReady($conn)) return [];
    $sql = "SELECT id, name, slug, is_default, is_active FROM tenants";
    if ($activeOnly) $sql .= " WHERE is_active = 1";
    $sql .= " ORDER BY is_default DESC, name ASC";
    $rows = $conn->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['id']         = (int) $r['id'];
        $r['is_default'] = (bool) $r['is_default'];
        $r['is_active']  = (bool) $r['is_active'];
    }
    return $rows;
}

/**
 * A single tenant row, or null if not found.
 */
function getTenantById(PDO $conn, int $tenantId): ?array {
    if (!tenancyTablesReady($conn)) return null;
    $stmt = $conn->prepare("SELECT id, name, slug, is_default, is_active FROM tenants WHERE id = ?");
    $stmt->execute([$tenantId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $row['id']         = (int) $row['id'];
    $row['is_default'] = (bool) $row['is_default'];
    $row['is_active']  = (bool) $row['is_active'];
    return $row;
}

/**
 * The tenant ids an analyst may access. Company access is ADDITIVE from two
 * sources, unioned:
 *   1. the analyst's own grant (can_access_all_tenants flag / analyst_tenant_access);
 *   2. the teams they belong to (a team flagged can_access_all_tenants grants
 *      every company; otherwise its team_tenant_access rows).
 * So an analyst can reach a company if their own access OR any of their teams
 * grants it. A team grants nothing until explicitly configured, so this only
 * ever widens access once an admin sets it up. (Cached per analyst per request.)
 */
function getAccessibleTenantIds(PDO $conn, int $analystId): array {
    static $cache = [];
    if (array_key_exists($analystId, $cache)) return $cache[$analystId];

    if (!tenancyTablesReady($conn)) {
        return $cache[$analystId] = [TENANCY_FALLBACK_TENANT_ID];
    }

    $allTenantIds = function () use ($conn) {
        return array_map('intval', $conn->query("SELECT id FROM tenants")->fetchAll(PDO::FETCH_COLUMN));
    };

    // Analyst all-access flag → every tenant.
    $stmt = $conn->prepare("SELECT can_access_all_tenants FROM analysts WHERE id = ?");
    $stmt->execute([$analystId]);
    if ((int) $stmt->fetchColumn() === 1) {
        return $cache[$analystId] = $allTenantIds();
    }

    // Member of an all-access team → every tenant. (Guarded: teams may predate
    // the can_access_all_tenants column on an un-verified DB.)
    try {
        $stmt = $conn->prepare(
            "SELECT 1 FROM analyst_teams at
             JOIN teams t ON at.team_id = t.id
             WHERE at.analyst_id = ? AND t.can_access_all_tenants = 1 AND COALESCE(t.is_active, 1) = 1 LIMIT 1"
        );
        $stmt->execute([$analystId]);
        if ($stmt->fetchColumn()) {
            return $cache[$analystId] = $allTenantIds();
        }
    } catch (Exception) { /* column not migrated yet — ignore team all-access */ }

    // Otherwise: the analyst's own granted tenants, unioned with the specific
    // companies granted by any team they belong to.
    try {
        $stmt = $conn->prepare(
            "SELECT tenant_id FROM analyst_tenant_access WHERE analyst_id = :aid
             UNION
             SELECT tta.tenant_id FROM team_tenant_access tta
               JOIN analyst_teams at ON at.team_id = tta.team_id
               JOIN teams t ON t.id = tta.team_id AND COALESCE(t.is_active, 1) = 1   -- a retired team grants no company
              WHERE at.analyst_id = :aid"
        );
        $stmt->execute([':aid' => $analystId]);
        return $cache[$analystId] = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    } catch (Exception) {
        // team_tenant_access not migrated yet — fall back to analyst-only grants.
        $stmt = $conn->prepare("SELECT tenant_id FROM analyst_tenant_access WHERE analyst_id = ?");
        $stmt->execute([$analystId]);
        return $cache[$analystId] = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
}

/**
 * May this analyst access this tenant?
 */
function analystCanAccessTenant(PDO $conn, int $analystId, int $tenantId): bool {
    return in_array($tenantId, getAccessibleTenantIds($conn, $analystId), true);
}

/**
 * May this analyst access this *ticket* (by its owning company)?
 *
 * The isolation gate for detail-by-id and mutation-by-id endpoints: a ticket
 * belongs to a company, and an analyst may only see/act on a ticket whose
 * company is in their accessible set (all-access analysts see every company).
 * A ticket with tenant_id NULL is treated as Default-owned (an un-routed ticket
 * that surfaces under Default), so access follows Default.
 *
 * Deliberately defensive:
 *   - Single-company install → always true (nothing to isolate).
 *   - Unknown ticket id → false (don't reveal another company's row).
 *   - Part-migrated table (no tenant_id column) → true, so it never blocks an
 *     install mid-rollout (isMultiTenant is false there anyway).
 *
 * @param mixed $ticketId  the ticket id, any form; cast to int, and 0 or less is false
 */
function analystCanAccessTicket(PDO $conn, int $analystId, $ticketId): bool {
    // The department rule (team -> departments) applies on EVERY install, single
    // company included - see includes/ticket_department_scope.php.
    require_once __DIR__ . '/ticket_department_scope.php';
    if (!ticketDepartmentAllows($conn, $analystId, $ticketId)) {
        return false;
    }
    if (!isMultiTenant($conn)) {
        return true;
    }
    $ticketId = (int) $ticketId;
    if ($ticketId <= 0) {
        return false;
    }
    try {
        $stmt = $conn->prepare("SELECT tenant_id FROM tickets WHERE id = ?");
        $stmt->execute([$ticketId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }
        $tid = ($row['tenant_id'] === null) ? getDefaultTenantId($conn) : (int) $row['tenant_id'];
        return analystCanAccessTenant($conn, $analystId, $tid);
    } catch (Exception $e) {
        return tenancyDegradeAllowed($e);
    }
}

/**
 * May this analyst act on this *end user / requester* (by their owning company)?
 *
 * ⚠️ This was the missing half of a real cross-company hole. api/tickets/save_user.php
 * validated the DESTINATION company an account was being moved into, but never
 * checked whether the account being edited was one the caller could reach at all —
 * so an analyst scoped to company A could set the email address and password on
 * company B's portal account, and then sign in as them. Guarding the destination
 * without guarding the subject guards nothing.
 *
 * Same rules as analystCanAccessTicket(): single-company install → true; NULL
 * tenant is Default-owned; unknown id → false.
 *
 * @param mixed $userId  the portal user / requester (users.id), any form; cast to int, and 0 or less is false
 */
function analystCanAccessUser(PDO $conn, int $analystId, $userId): bool {
    if (!isMultiTenant($conn)) {
        return true;
    }
    $userId = (int) $userId;
    if ($userId <= 0) {
        return false;
    }
    try {
        $stmt = $conn->prepare("SELECT tenant_id FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }
        $tid = ($row['tenant_id'] === null) ? getDefaultTenantId($conn) : (int) $row['tenant_id'];
        return analystCanAccessTenant($conn, $analystId, $tid);
    } catch (Exception $e) {
        return tenancyDegradeAllowed($e);
    }
}

/**
 * May this analyst access this *problem* (by its owning company)? The Problem
 * Management twin of analystCanAccessTicket() — same rules (single-company → always
 * true; NULL tenant treated as Default-owned; unknown id → false; part-migrated
 * table → true).
 *
 * @param mixed $problemId  the problem (problems.id), any form; cast to int, and 0 or less is false
 */
function analystCanAccessProblem(PDO $conn, int $analystId, $problemId): bool {
    if (!isMultiTenant($conn)) {
        return true;
    }
    $problemId = (int) $problemId;
    if ($problemId <= 0) {
        return false;
    }
    try {
        $stmt = $conn->prepare("SELECT tenant_id FROM problems WHERE id = ?");
        $stmt->execute([$problemId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }
        $tid = ($row['tenant_id'] === null) ? getDefaultTenantId($conn) : (int) $row['tenant_id'];
        return analystCanAccessTenant($conn, $analystId, $tid);
    } catch (Exception $e) {
        return tenancyDegradeAllowed($e);
    }
}

/**
 * May this analyst access this *change* (by its owning company)? The Change
 * Management twin of analystCanAccessProblem() — same rules (single-company →
 * always true; NULL tenant treated as Default-owned; unknown id → false;
 * part-migrated table → true).
 *
 * @param mixed $changeId  the change (changes.id), any form; cast to int, and 0 or less is false
 */
function analystCanAccessChange(PDO $conn, int $analystId, $changeId): bool {
    if (!isMultiTenant($conn)) {
        return true;
    }
    $changeId = (int) $changeId;
    if ($changeId <= 0) {
        return false;
    }
    try {
        $stmt = $conn->prepare("SELECT tenant_id FROM changes WHERE id = ?");
        $stmt->execute([$changeId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }
        $tid = ($row['tenant_id'] === null) ? getDefaultTenantId($conn) : (int) $row['tenant_id'];
        return analystCanAccessTenant($conn, $analystId, $tid);
    } catch (Exception $e) {
        return tenancyDegradeAllowed($e);
    }
}

/**
 * May this analyst access this *project* (by its company)? The same rules as a
 * change: single-company -> yes; NULL company = the Default one; unknown id -> no.
 * Added for documents on projects (3.3.0).
 *
 * @param mixed $projectId  the project id, any form; cast to int, and 0 or less is false
 */
function analystCanAccessProject(PDO $conn, int $analystId, $projectId): bool {
    $projectId = (int) $projectId;
    if ($projectId <= 0) return false;
    // Members-only projects (3.3.0) - checked before the company, on every install.
    require_once __DIR__ . '/projects/visibility.php';
    try { if (!projectIdVisibleTo($conn, $analystId, $projectId)) return false; } catch (Throwable $e) { /* table not ready */ }
    if (!isMultiTenant($conn)) return true;
    try {
        $stmt = $conn->prepare("SELECT tenant_id FROM projects WHERE id = ?");
        $stmt->execute([$projectId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return false;
        $tid = ($row['tenant_id'] === null) ? getDefaultTenantId($conn) : (int) $row['tenant_id'];
        return analystCanAccessTenant($conn, $analystId, $tid);
    } catch (Exception $e) {
        return tenancyDegradeAllowed($e);
    }
}

/**
 * May this analyst access this *CMDB configuration item* (by its owning
 * company)? The CMDB twin of analystCanAccessAsset() — same rules
 * (single-company → always true; NULL tenant treated as Default-owned; unknown
 * id → false; part-migrated table → true).
 *
 * A CI belongs to exactly one company (there are no shared CIs), so this is
 * also the gate for the same-company invariant on parent/child links,
 * relationships and object_ref properties: both ends must pass.
 *
 * @param mixed $objectId  the CMDB item (cmdb_objects.id), any form; cast to int, and 0 or less is false
 */
function analystCanAccessCmdbObject(PDO $conn, int $analystId, $objectId): bool {
    if (!isMultiTenant($conn)) {
        return true;
    }
    $objectId = (int) $objectId;
    if ($objectId <= 0) {
        return false;
    }
    try {
        $stmt = $conn->prepare("SELECT tenant_id FROM cmdb_objects WHERE id = ?");
        $stmt->execute([$objectId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }
        $tid = ($row['tenant_id'] === null) ? getDefaultTenantId($conn) : (int) $row['tenant_id'];
        return analystCanAccessTenant($conn, $analystId, $tid);
    } catch (Exception $e) {
        return tenancyDegradeAllowed($e);
    }
}

/**
 * May this analyst administer this *messaging channel* (WhatsApp number, web
 * chat widget) by its owning company?
 *
 * ⚠️ NULL tenant_id does NOT mean "Default-owned" here — unlike tickets,
 * changes and assets. A channel mirrors a MAILBOX: NULL = **shared intake**, a
 * channel serving every company whose inbound messages are routed per-sender by
 * resolveTicketTenantForChannel(). A shared channel is nobody's private
 * property, so anyone holding the messaging capability may administer it; only
 * a channel PINNED to a company is restricted to analysts who can reach that
 * company.
 *
 * This gates WRITES only. The channel *list* is deliberately install-wide (the
 * same tier as mailbox connections — MSP-global settings), and it returns no
 * credentials, only a has_credentials flag.
 *
 * Single-company install → always true; unknown id → false; part-migrated table
 * → true.
 *
 * @param mixed $channelId  the messaging channel (messaging_channels.id), any form; cast to int, and 0 or less is false
 */
function analystCanAccessChannel(PDO $conn, int $analystId, $channelId): bool {
    if (!isMultiTenant($conn)) {
        return true;
    }
    $channelId = (int) $channelId;
    if ($channelId <= 0) {
        return false;
    }
    try {
        $stmt = $conn->prepare("SELECT tenant_id FROM messaging_channels WHERE id = ?");
        $stmt->execute([$channelId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }
        if ($row['tenant_id'] === null) {
            return true; // shared intake — not owned by any one company.
        }
        return analystCanAccessTenant($conn, $analystId, (int) $row['tenant_id']);
    } catch (Exception $e) {
        return tenancyDegradeAllowed($e);
    }
}

/**
 * May this analyst PIN a channel (or anything else) to this company?
 *
 * Write-side counterpart to the guard above, for a company id supplied by the
 * client. NULL is allowed through — it means "shared intake", not a company.
 * Single-company install → always true (there is only one company to pick).
 *
 * @param mixed $tenantId  the company id the client sent; null, '' or 0 means shared / unassigned and is allowed
 */
function analystCanAssignTenant(PDO $conn, int $analystId, $tenantId): bool {
    if (!isMultiTenant($conn)) {
        return true;
    }
    if ($tenantId === null || $tenantId === '' || (int) $tenantId <= 0) {
        return true; // shared / unassigned
    }
    return analystCanAccessTenant($conn, $analystId, (int) $tenantId);
}

/**
 * May this analyst access this *domain* (#154)? The Domains-module twin of
 * analystCanAccessAsset() below: single-company → always true; NULL tenant =
 * the Default company; unknown id → false; part-migrated table → true. A domain
 * is SCOPED DATA, never shared between companies.
 *
 * @param mixed $domainId  the domain (domains.id), any form; cast to int, and 0 or less is false
 */
function analystCanAccessDomain(PDO $conn, int $analystId, $domainId): bool {
    if (!isMultiTenant($conn)) {
        return true;
    }
    $domainId = (int) $domainId;
    if ($domainId <= 0) {
        return false;
    }
    try {
        $stmt = $conn->prepare("SELECT tenant_id FROM domains WHERE id = ?");
        $stmt->execute([$domainId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }
        $tid = ($row['tenant_id'] === null) ? getDefaultTenantId($conn) : (int) $row['tenant_id'];
        return analystCanAccessTenant($conn, $analystId, $tid);
    } catch (Exception $e) {
        return tenancyDegradeAllowed($e);
    }
}

/**
 * May this analyst access this *asset* (by its owning company)? The Asset
 * Management twin of analystCanAccessChange() — same rules (single-company →
 * always true; NULL tenant treated as Default-owned; unknown id → false;
 * part-migrated table → true).
 *
 * @param mixed $assetId  the asset id, any form; cast to int, and 0 or less is false
 */
function analystCanAccessAsset(PDO $conn, int $analystId, $assetId): bool {
    if (!isMultiTenant($conn)) {
        return true;
    }
    $assetId = (int) $assetId;
    if ($assetId <= 0) {
        return false;
    }
    try {
        $stmt = $conn->prepare("SELECT tenant_id FROM assets WHERE id = ?");
        $stmt->execute([$assetId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }
        $tid = ($row['tenant_id'] === null) ? getDefaultTenantId($conn) : (int) $row['tenant_id'];
        return analystCanAccessTenant($conn, $analystId, $tid);
    } catch (Exception $e) {
        return tenancyDegradeAllowed($e);
    }
}

/**
 * May this analyst see/act on this task? (GH #83 groundwork.)
 *
 * Same shape as the asset/problem/change twins: single-company → true, unknown
 * id → false, NULL tenant → the Default company. A task is SCOPED DATA, so NULL
 * means "the Default company's", never "shared with everyone".
 *
 * ⚠️ Guard the CHILD writes with this too, not just get/save — a task's comments
 * and subtasks are addressed by task id, and were reachable across companies
 * until each got the gate. That is exactly how the asset disks/software/history
 * endpoints were missed the first time round.
 *
 * @param mixed $taskId  the task id, any form; cast to int, and 0 or less is false
 */
function analystCanAccessTask(PDO $conn, int $analystId, $taskId): bool {
    // GH #585: a members-only project's tasks, when Projects -> Settings limits them to its
    // team (plus the task's assignee and collaborators). Checked before the company rule and
    // on single-company installs too - every task read and write that asks this gate (26
    // files: previews, the recent trail, the task endpoints) gets it. Not found, as a hidden
    // project is. Off by default: taskVisibleTo() is then true and nothing changes.
    if ((int) $taskId > 0 && $analystId > 0) {
        require_once __DIR__ . '/projects/task_visibility.php';
        if (!taskVisibleTo($conn, $analystId, (int) $taskId)) {
            return false;
        }
    }
    if (!isMultiTenant($conn)) {
        return true;
    }
    $taskId = (int) $taskId;
    if ($taskId <= 0) {
        return false;
    }
    try {
        $stmt = $conn->prepare("SELECT tenant_id FROM tasks WHERE id = ?");
        $stmt->execute([$taskId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }
        $tid = ($row['tenant_id'] === null) ? getDefaultTenantId($conn) : (int) $row['tenant_id'];
        return analystCanAccessTenant($conn, $analystId, $tid);
    } catch (Exception $e) {
        return tenancyDegradeAllowed($e);
    }
}

/**
 * The analyst's current working company context.
 *
 * - Single-company install → always the Default tenant.
 * - Multi-tenant → the session's active tenant if the analyst may access it,
 *   otherwise the Default tenant (if accessible), otherwise their first
 *   accessible tenant.
 *
 * @param int|null $analystId omit to skip access checks (returns the session
 *                            value or the default tenant).
 */
function getActiveTenantId(PDO $conn, ?int $analystId = null): int {
    if (!isMultiTenant($conn)) {
        return getDefaultTenantId($conn);
    }
    tenancyRestoreRememberedCompany($conn);

    $sessionId = isset($_SESSION['active_tenant_id']) ? (int) $_SESSION['active_tenant_id'] : 0;
    if ($sessionId > 0 && ($analystId === null || analystCanAccessTenant($conn, $analystId, $sessionId))) {
        return $sessionId;
    }

    $defaultId = getDefaultTenantId($conn);
    if ($analystId === null || analystCanAccessTenant($conn, $analystId, $defaultId)) {
        return $defaultId;
    }

    $accessible = getAccessibleTenantIds($conn, $analystId);
    return $accessible[0] ?? $defaultId;
}

/**
 * Set the analyst's active company context. The caller must have a writable
 * session (i.e. session_start() without read_and_close).
 */
function setActiveTenantId(int $tenantId): void {
    $_SESSION['active_tenant_id'] = $tenantId;
    // Picking a specific company always leaves the consolidated view. Without
    // this, choosing a school from the switcher would appear to do nothing.
    $_SESSION['active_tenant_all'] = false;
    $_SESSION['active_tenant_restored'] = (int)($_SESSION['analyst_id'] ?? 0);   // an explicit pick: never overwrite it with the remembered one
}

// ─── The consolidated view: "All companies" (#1554) ─────────────────────────
//
// 🔴 A SEPARATE FLAG, NEVER A MAGIC TENANT ID.
//
// The obvious shortcut is to put 0 or -1 in `active_tenant_id` to mean "all".
// Do not. `getActiveTenantId()` is declared `: int` and is read by 28
// ticketTenantFilter() call sites and ~61 files through activeTenantFilter() —
// every one of which would silently change meaning at once, and the direction
// they would fail in is SHOWING MORE THAN YOU SHOULD.
//
// So `getActiveTenantId()` is left exactly as it was: it still answers "which
// ONE company am I working in", and in the consolidated view it answers with
// the company a WRITE would land in. Only the readers that opt in — currently
// ticketTenantFilter() — widen to the whole accessible set. Every other module
// stays scoped to one company and needs no changes at all.

/** Is the analyst looking at every company they may see, rather than just one? */
function isActiveTenantAll(PDO $conn): bool {
    if (!isMultiTenant($conn)) {
        return false;   // meaningless at N=1, and never worth rendering there
    }
    tenancyRestoreRememberedCompany($conn);
    return !empty($_SESSION['active_tenant_all']);
}

// ─── The company switcher can remember the last pick across sign-ins ────────
//
// The switcher's choice lives in the session, so every sign-in starts at the
// Default company (or the first one the analyst may see). Someone who works in
// one company, or in "All companies", switches again on every sign-in.
//
// OPT-IN, per analyst: My preferences -> "Start in the company I last used"
// (remember_company = 'on'). Off by default, so nothing changes until somebody
// turns it on - which matters, because the company also decides where a new
// ticket is filed. The pick itself is always kept (one row per analyst), so
// turning the preference on works from the very next sign-in.
//
// ⚠️ It only fills an EMPTY session: once anything sets the company in this
// session the session wins. And it grants nothing: the restored company must
// still be one the analyst may access AND an active company; otherwise nothing
// is restored and the usual fallback applies. "All companies" is only ever the
// companies the analyst may already see. (The row can be written by the
// analyst through set_user_preference.php - which is why it is checked here.)

const TENANCY_REMEMBERED_COMPANY_PREF = 'active_company';
const TENANCY_REMEMBER_COMPANY_OPTIN  = 'remember_company';

/**
 * Keep the switcher's pick for the next sign-in. Best effort, logged: failing
 * to remember must never fail the switch itself.
 *
 * @param int  $tenantId the company now active (also the write target under "All companies")
 * @param bool $all      true when the "All companies" view is on
 */
function tenancyRememberCompany(PDO $conn, int $analystId, int $tenantId, bool $all): void {
    if ($analystId < 1) {
        return;
    }
    try {
        $conn->prepare(
            "INSERT INTO user_preferences (analyst_id, preference_key, preference_value, updated_datetime)
             VALUES (?, ?, ?, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE preference_value = VALUES(preference_value), updated_datetime = UTC_TIMESTAMP()"
        )->execute([$analystId, TENANCY_REMEMBERED_COMPANY_PREF, json_encode(['tenant_id' => $tenantId, 'all' => $all])]);
    } catch (Exception $e) {
        error_log('tenancyRememberCompany: ' . $e->getMessage());
    }
}

/**
 * Put the remembered pick into a session that has no company set yet, for an
 * analyst who opted in. Read once per session and analyst (a flag holding the
 * analyst id stops it re-reading); a session opened read-only cannot keep the
 * flag, so such a request may read it again - one indexed lookup.
 */
function tenancyRestoreRememberedCompany(PDO $conn): void {
    $analystId = (int)($_SESSION['analyst_id'] ?? 0);
    if ($analystId < 1 || isset($_SESSION['active_tenant_id'])
        || (int)($_SESSION['active_tenant_restored'] ?? 0) === $analystId) {
        return;
    }
    try {
        $stmt = $conn->prepare(
            "SELECT preference_key, preference_value FROM user_preferences
             WHERE analyst_id = ? AND preference_key IN (?, ?)"
        );
        $stmt->execute([$analystId, TENANCY_REMEMBERED_COMPANY_PREF, TENANCY_REMEMBER_COMPANY_OPTIN]);
        $prefs = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (Exception $e) {
        return;   // not pinned: a later request tries again; meanwhile, today's behaviour
    }
    $_SESSION['active_tenant_restored'] = $analystId;

    if (($prefs[TENANCY_REMEMBER_COMPANY_OPTIN] ?? '') !== 'on') {
        return;
    }
    $saved = json_decode((string)($prefs[TENANCY_REMEMBERED_COMPANY_PREF] ?? ''), true);
    $tenantId = is_array($saved) ? (int)($saved['tenant_id'] ?? 0) : 0;
    if ($tenantId < 1) {
        return;
    }
    // Checked here as well as in getActiveTenantId(): some callers ask that one to
    // skip the check. A company the analyst has lost, or one since deactivated,
    // must not come back - and then nothing of the old pick is restored.
    $tenant = getTenantById($conn, $tenantId);
    if (!$tenant || !$tenant['is_active'] || !analystCanAccessTenant($conn, $analystId, $tenantId)) {
        return;
    }
    $_SESSION['active_tenant_id']  = $tenantId;
    $_SESSION['active_tenant_all'] = !empty($saved['all']);
}

/**
 * Turn the consolidated view on or off. Needs a writable session.
 *
 * @param bool $on  true for the "All companies" view, false for one company
 */
function setActiveTenantAll(bool $on): void {
    $_SESSION['active_tenant_all'] = $on;
    $_SESSION['active_tenant_restored'] = (int)($_SESSION['analyst_id'] ?? 0);   // an explicit pick: never overwrite it with the remembered one
}

/**
 * The same config list resolved SEPARATELY FOR EVERY COMPANY the analyst may see.
 *
 * ---------------------------------------------------------------------------
 * WHY THIS IS NOT JUST "getTenantConfigRows WITHOUT THE FILTER"
 * ---------------------------------------------------------------------------
 * Ticket types, origins and categories are a "global default + the company's own
 * + the company may HIDE a global" model. A union across companies therefore
 * cannot be expressed as one flat list: School A may have hidden a global type
 * that School B still uses, so the same row belongs in one company's list and
 * not the other's. Flattening loses that and would offer a type on a ticket
 * whose company had deliberately hidden it.
 *
 * So this resolves the list once per company and returns a map keyed by company
 * id. The reading pane picks the entry for the TICKET's company — which is the
 * whole point: in the consolidated view the lists cannot be a property of the
 * page any more, because the page holds several companies' tickets at once.
 *
 * Only worth calling in the consolidated view. One query per company, once per
 * page load; at the three or four companies this feature exists for, that is
 * cheaper than the alternative of re-fetching every time a ticket is opened.
 *
 * @param string $table  the config table, e.g. 'ticket_types' - a developer literal
 * @param string $entityType  the key used in tenant_config_hidden, e.g. 'ticket_type'
 * @param string $cols  the columns to select (default '*')
 * @param string $activeWhere  an extra filter with no leading AND, e.g. 'is_active = 1'; '' for none
 * @param string $orderBy  the ORDER BY body, no keyword
 * @return array<int, array<int, array>> company id => rows
 */
function getTenantConfigRowsByCompany(
    PDO $conn, int $analystId, string $table, string $entityType,
    string $cols = '*', string $activeWhere = '', string $orderBy = 'display_order, name'
): array {
    $out = [];
    foreach (getAccessibleTenantIds($conn, $analystId) as $tid) {
        $out[(int) $tid] = getTenantConfigRows($conn, $table, $entityType, (int) $tid, $cols, $activeWhere, $orderBy);
    }
    return $out;
}

/**
 * Build a SQL predicate that scopes ticket rows to the analyst's active company.
 *
 * Returns ['', []] when multi-tenancy is dormant (single company) — i.e. NO
 * filtering at N=1, so single-company installs are unaffected.
 *
 * The Default company also "owns" any ticket whose tenant_id is NULL (e.g. an
 * email/self-service/workflow ticket not yet routed to a company) — so nothing
 * is ever hidden from view; an un-routed ticket simply shows under Default.
 *
 * @param string $alias the tickets table alias used in the query (e.g. 't')
 * @return array [sqlFragment, params] — append the fragment to a WHERE/ON clause
 *               and merge the params into the statement's bound values.
 */
/**
 * Builds the SQL fragment that scopes ticket rows to the analyst's active
 * company, or to every company they may see when the consolidated view is on.
 *
 * Returns ['', []] when multi-tenancy is dormant; the Default company also owns
 * tickets with a NULL tenant_id.
 *
 * @param string $alias  the tickets table's alias in the calling query; '' for none
 * @param bool $forceSingle ignore the consolidated view and scope to the ONE
 *                          active company. For destructive endpoints — see the
 *                          note in api/tickets/empty_trash.php. Reading wider is
 *                          the point of the combined board; DELETING wider is not.
 */
function ticketTenantFilter(PDO $conn, int $analystId, string $alias = 't', bool $forceSingle = false): array {
    if (!isMultiTenant($conn)) {
        return ['', []];
    }
    $col = $alias === '' ? 'tenant_id' : "$alias.tenant_id";

    // The consolidated view (#1554).
    //
    // 🔴 "ALL" MEANS "EVERY COMPANY I MAY SEE", NEVER "NO FILTER".
    // Returning ['', []] here would read as "multi-tenancy is dormant" and hand
    // every company's tickets to everybody — a one-line change with the same
    // shape as the requester-picker leak, where the COUNT was scoped and the
    // LIST was not. The clause below always names an explicit id list.
    if (!$forceSingle && isActiveTenantAll($conn)) {
        return allAccessibleTenantsFilter($conn, $analystId, $col);
    }

    $active  = getActiveTenantId($conn, $analystId);
    if (!analystCanAccessTenant($conn, $analystId, $active)) {
        return [' AND 1 = 0', []];   // no company at all - see activeTenantFilter()
    }
    $default = getDefaultTenantId($conn);
    if ($active === $default) {
        return [" AND ($col = ? OR $col IS NULL)", [$active]];
    }
    return [" AND $col = ?", [$active]];
}

/**
 * Generic active-company list filter for any tenant-scoped table (Change
 * Management onward). Same semantics as ticketTenantFilter but the table alias
 * and column are parameterised so each Phase-3 module can reuse it: scopes to
 * the analyst's ACTIVE company, and the Default company also owns NULL-tenant
 * rows (so nothing is hidden at N=1 or from Default). Returns ['', []] at N=1.
 *
 * @param string $alias  the table's alias in the calling query; '' for none
 * @param string $col  the company column on that table (default 'tenant_id')
 * @return array [sqlFragment, params] — append to a WHERE/ON clause, merge params.
 */
function activeTenantFilter(PDO $conn, int $analystId, string $alias = 't', string $col = 'tenant_id'): array {
    if (!isMultiTenant($conn)) {
        return ['', []];
    }
    $active  = getActiveTenantId($conn, $analystId);
    // 🔴 An analyst with NO company access is shown nothing, not the Default
    // company. getActiveTenantId() ends with "first accessible, else Default", so
    // an analyst who may reach no company at all - a new SSO user under "no
    // company until granted", or one whose last company was unticked - fell back
    // to Default and saw its tickets, tasks and changes in every list and search.
    // The All companies view already failed closed (allAccessibleTenantsFilter).
    // Reported privately, October 2026.
    if (!analystCanAccessTenant($conn, $analystId, $active)) {
        return [' AND 1 = 0', []];
    }
    $default = getDefaultTenantId($conn);
    $qualified = $alias === '' ? $col : "$alias.$col";
    if ($active === $default) {
        return [" AND ($qualified = ? OR $qualified IS NULL)", [$active]];
    }
    return [" AND $qualified = ?", [$active]];
}

/**
 * The consolidated-view predicate: every company this analyst may see. The ONE
 * copy of it, shared by ticketTenantFilter() and activeTenantReadFilter().
 *
 * 🔴 "ALL" MEANS "EVERY COMPANY I MAY SEE", NEVER "NO FILTER". The clause always
 * names an explicit id list — returning ['', []] would read as "multi-tenancy is
 * dormant" and hand every company's rows to everybody.
 *
 * @param string $qualified the already-qualified column, e.g. "t.tenant_id"
 */
function allAccessibleTenantsFilter(PDO $conn, int $analystId, string $qualified): array {
    return tenantIdsFilter($conn, getAccessibleTenantIds($conn, $analystId), $qualified);
}

/**
 * The companies a READER may reach: an analyst, optionally narrowed (an API key's
 * own list). The one rule behind apiEffectiveCompanyScope() (REST, MCP) and the
 * service read functions (MCP expansion design, "who decides what").
 *
 *   single-company install              -> null (nothing to narrow)
 *   analyst who may see every company   -> $narrowTo (null = all)
 *   analyst limited to some companies   -> $narrowTo ∩ theirs (no list = theirs)
 *
 * TRAP: a list passed in NARROWS, never widens - it is always cut back to the
 * analyst's own companies here, so no caller can hand a service more.
 * An empty result reaches no company: reads find nothing.
 *
 * @param int $analystId  the analyst the reader is (for an API key, the key's analyst)
 * @param ?array $narrowTo  company ids to narrow to; null = no narrowing of its own
 */
function readerCompanyScope(PDO $conn, int $analystId, ?array $narrowTo): ?array {
    if (!isMultiTenant($conn)) {
        return null;
    }
    $theirs = array_values(array_unique(array_map('intval', getAccessibleTenantIds($conn, $analystId))));
    $all = array_map('intval', $conn->query("SELECT id FROM tenants")->fetchAll(PDO::FETCH_COLUMN));
    $analystAll = !array_diff($all, $theirs);   // reaches every company (directly or through a team)
    if ($narrowTo === null) {
        return $analystAll ? null : $theirs;
    }
    $narrowTo = array_values(array_map('intval', $narrowTo));
    return $analystAll ? $narrowTo : array_values(array_intersect($narrowTo, $theirs));
}

/**
 * SQL limiting $qualified (e.g. "t.tenant_id") to a reader's companies - readerCompanyScope()
 * rendered: nothing on a single-company install or for an all-companies reader, else
 * tenantIdsFilter() (NULL rows = the Default company's).
 *
 * @param array $reader  ['analyst_id' => int, 'company_scope' => ?int[]] - company_scope narrows
 */
function readerCompanySql(PDO $conn, array $reader, string $qualified): array {
    $scope = readerCompanyScope($conn, (int)($reader['analyst_id'] ?? 0), $reader['company_scope'] ?? null);
    return $scope === null ? ['', []] : tenantIdsFilter($conn, $scope, $qualified);
}

/**
 * The same predicate for an explicit list of companies: rows of those companies,
 * plus NULL-company rows when the Default company is one of them. For a caller
 * that already holds the list (an API key's company scope, a search across
 * every company the analyst may see).
 *
 * @param int[] $ids  the companies; an empty list matches nothing
 * @param string $qualified the already-qualified column, e.g. "t.tenant_id"
 */
function tenantIdsFilter(PDO $conn, array $ids, string $qualified): array {
    $ids = array_values(array_unique(array_map('intval', $ids)));

    // 🔴 FAIL CLOSED. An empty scope is not "everything" — it is an analyst
    // with no companies at all, and `IN ()` is not even valid SQL. Match
    // nothing rather than falling through to no filter.
    if (!$ids) {
        return [" AND 1 = 0", []];
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    // A NULL tenant (an unrouted ticket, a requester never given a company, a
    // task from before companies existed) belongs to Default, so it is included
    // only when Default is actually in scope. Same rule as the single-company
    // branch, not a relaxation of it.
    if (in_array(getDefaultTenantId($conn), $ids, true)) {
        return [" AND ($qualified IN ($placeholders) OR $qualified IS NULL)", $ids];
    }
    return [" AND $qualified IN ($placeholders)", $ids];
}

/**
 * activeTenantFilter() for a LIST READ that should widen in the "All companies"
 * view — the opt-in the note above isActiveTenantAll() describes.
 *
 * 🔴 READS ONLY. Never use this to scope an UPDATE, DELETE or reorder: in the
 * consolidated view it widens to every accessible company, and "act on every
 * company at once" is not what anybody pressing a button in that view means.
 * Writes keep activeTenantFilter(), which always answers with ONE company.
 *
 * Opted in so far: Tickets → Users (api/tickets/get_users.php) and the task
 * list (api/tasks/list.php) — the two a customer reported showing "the last
 * selected company" under All companies — and, since GH #356 (5.4.0), Assets
 * -> People, the list of who holds equipment and a person's panel
 * (tests/assets-all-companies.php). Since GH #373 (5.5.0): the Change Management
 * list and calendar, and Watchtower's Domains and Projects cards
 * (tests/all-companies-lists.php). The ASSET LIST, its lookup and its widgets
 * deliberately stay on one company until an asset's type/status/location
 * dropdowns follow the asset's own company (wiki Assets-and-All-Companies-Design);
 * so do CMDB and Starters & leavers, for the same reason - their pages say which
 * company they show (oneCompanyNoteName()).
 *
 * TRAP: a new LIST READ that keeps activeTenantFilter() quietly shows only the
 * last company picked under "All companies" - GH #356 was Assets -> People
 * listing 4 people where Tickets -> Users listed 7.
 *
 * @param string $alias  the table's alias in the calling query; '' for none
 * @param string $col  the company column on that table (default 'tenant_id')
 */
function activeTenantReadFilter(PDO $conn, int $analystId, string $alias = 't', string $col = 'tenant_id'): array {
    if (isMultiTenant($conn) && isActiveTenantAll($conn)) {
        return allAccessibleTenantsFilter($conn, $analystId, $alias === '' ? $col : "$alias.$col");
    }
    return activeTenantFilter($conn, $analystId, $alias, $col);
}

/**
 * For a page that deliberately stays on ONE company under "All companies" (the
 * asset list, CMDB, Starters & leavers - their pickers still follow the selected
 * company): the name of the company it shows, so the page can say so. '' when the
 * All companies view is off (nothing to explain) or on a single-company install.
 * GH #356 started it for Assets; GH #373 found CMDB and Starters doing it silently.
 */
function oneCompanyNoteName(PDO $conn, int $analystId): string {
    try {
        if (!isActiveTenantAll($conn)) return '';
        return (string)(getTenantById($conn, getActiveTenantId($conn, $analystId))['name'] ?? '');
    } catch (Exception $e) {
        return '';   // no note is better than a broken page
    }
}

/**
 * Can this analyst reach EVERY company on the install?
 *
 * The gate for anything that affects all companies at once, such as a shared
 * asset location: editing one changes what every client sees, so only someone
 * who can already see every client may do it. Compared against the real tenant
 * list rather than the all-access flag alone, because access can also arrive
 * through teams (see getAccessibleTenantIds).
 */
function analystHasAllTenantAccess(PDO $conn, int $analystId): bool {
    if (!isMultiTenant($conn)) {
        return true;
    }
    $mine = getAccessibleTenantIds($conn, $analystId);
    foreach (getAllTenants($conn) as $t) {
        if (!in_array((int)$t['id'], $mine, true)) {
            return false;
        }
    }
    return true;
}

/**
 * The company a request is FOR: `?for_tenant=` when it names a company this
 * analyst may reach, otherwise the active company.
 *
 * Lets one screen ask about a company other than the active one without
 * switching, such as the New asset form's Company picker loading that company's
 * types and locations. 🔴 An id the analyst cannot reach is IGNORED, not
 * honoured, so the worst a crafted request gets is the active company's lists.
 *
 * @param string $param  the query-string parameter that names the company (default 'for_tenant') - untrusted
 */
function requestedTenantId(PDO $conn, int $analystId, string $param = 'for_tenant'): int {
    $raw = isset($_GET[$param]) ? (int)$_GET[$param] : 0;
    if ($raw > 0 && isMultiTenant($conn) && analystCanAccessTenant($conn, $analystId, $raw)) {
        return $raw;
    }
    return getActiveTenantId($conn, $analystId);
}

/**
 * activeTenantFilter()'s clause for ONE NAMED company instead of the active one.
 * Same Default-owns-NULL rule. ['', []] on a single-company install.
 *
 * @param string $qualified the already-qualified column, e.g. "l.tenant_id"
 */
function tenantScopeSqlFor(PDO $conn, int $tenantId, string $qualified): array {
    if (!isMultiTenant($conn)) {
        return ['', []];
    }
    if ($tenantId === getDefaultTenantId($conn)) {
        return [" AND ($qualified = ? OR $qualified IS NULL)", [$tenantId]];
    }
    return [" AND $qualified = ?", [$tenantId]];
}

/**
 * Does $table have $column? Cached per request; false if the table is missing.
 *
 * ⚠️ Callers read `false` as "not migrated yet, so allow" — analystCanAccessArticle()
 * returns true outright on it. That makes a bare catch fail open, so only a genuinely
 * missing table answers false here. On any other error we answer true, which sends the
 * caller into its own try/catch, where the query fails and tenancyDegradeAllowed()
 * denies. Uncached in that case, so a blip does not pin the answer.
 *
 * @param string $table  the table name - a developer literal (backticks are stripped)
 * @param string $column  the column to look for
 */
function tenancyColumnExists(PDO $conn, string $table, string $column): bool {
    static $cache = [];
    $key = $table . '.' . $column;
    if (array_key_exists($key, $cache)) return $cache[$key];
    try {
        $stmt = $conn->prepare("SHOW COLUMNS FROM `" . str_replace('`', '', $table) . "` LIKE ?");
        $stmt->execute([$column]);
        return $cache[$key] = (bool)$stmt->fetch();
    } catch (PDOException $e) {
        if (dbErrorIsMissingTable($e)) {
            return $cache[$key] = false;   // no table, so no column
        }
        error_log('tenancy: could not inspect ' . $key . ' (' . $e->getMessage()
                  . ') — assuming the column is present so the guards still run');
        return true;
    }
}

/**
 * Scope a Knowledge query to the articles a given COMPANY may see.
 *
 * ⚠️ READ THIS BEFORE "SIMPLIFYING" IT INTO activeTenantFilter(). ⚠️
 *
 * The SQL looks almost identical to activeTenantFilter() and means something
 * materially different, because NULL means something different in Knowledge:
 *
 *   tickets / assets / changes:  tenant_id IS NULL = "unassigned, treat as the
 *                                DEFAULT company's" — so a NULL row is visible
 *                                only while Default is the active company.
 *   knowledge_articles:          tenant_id IS NULL = "SHARED WITH EVERY COMPANY"
 *                                — an MSP's generic "how to reset your password"
 *                                serves every client, so NULL is visible to ALL.
 *
 * Feed a non-Default company through activeTenantFilter() and every shared
 * article silently disappears from it. Hence this exists.
 *
 * $tenantId is the company whose view we want (e.g. a web chat widget's), NOT an
 * analyst. NULL means "no company context": only shared articles are in scope,
 * which is the safe reading.
 *
 * Returns ['', []] — no filtering — on a single-company install (invisible at
 * N=1), and on an install that has not run Database Verify yet, where the column
 * does not exist and every article is shared by definition.
 *
 * @param string $alias  the knowledge_articles alias in the calling query; '' for none
 * @return array [sqlFragment, params]
 */
function knowledgeTenantFilterForCompany(PDO $conn, ?int $tenantId, string $alias = 'a'): array {
    if (!isMultiTenant($conn)) return ['', []];
    if (!tenancyColumnExists($conn, 'knowledge_articles', 'tenant_id')) return ['', []];

    $qualified = $alias === '' ? 'tenant_id' : "$alias.tenant_id";
    if ($tenantId === null) {
        return [" AND $qualified IS NULL", []];
    }
    return [" AND ($qualified = ? OR $qualified IS NULL)", [$tenantId]];
}

/**
 * Scope a Knowledge query to what an ANALYST should see right now: the company
 * they have switched to, plus everything shared.
 *
 * The Knowledge counterpart of activeTenantFilter() — it follows the header's
 * company switcher exactly as tickets/assets/changes do, so switching company
 * means the same thing everywhere. It differs only in that NULL stays visible
 * from every company rather than only from Default (see
 * knowledgeTenantFilterForCompany above for why).
 *
 * @param string $alias  the knowledge_articles alias in the calling query; '' for none
 * @return array [sqlFragment, params]
 */
function knowledgeTenantFilter(PDO $conn, int $analystId, string $alias = 'a'): array {
    if (!isMultiTenant($conn)) return ['', []];
    $active = getActiveTenantId($conn, $analystId);
    // No company at all: shared articles only (see activeTenantFilter()).
    return knowledgeTenantFilterForCompany($conn, analystCanAccessTenant($conn, $analystId, $active) ? $active : null, $alias);
}

/**
 * May this analyst act on this article? Mirrors analystCanAccessAsset(), except
 * a SHARED article (tenant_id IS NULL) belongs to everybody, so everybody may
 * reach it — that is what "shared" means.
 *
 * Permissive when multi-tenancy is off or the column does not exist yet, so a
 * single-company or un-migrated install behaves exactly as before.
 *
 * @param mixed $articleId  the Knowledge article (knowledge_articles.id)
 */
function analystCanAccessArticle(PDO $conn, int $analystId, $articleId): bool {
    if (!isMultiTenant($conn)) return true;
    if (!tenancyColumnExists($conn, 'knowledge_articles', 'tenant_id')) return true;
    try {
        $stmt = $conn->prepare("SELECT tenant_id FROM knowledge_articles WHERE id = ?");
        $stmt->execute([$articleId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        // ⚠️ A missing row used to return true, which meant this guard could not
        // deny anything for an id that did not resolve — "let the caller's own 404
        // handle it" is only safe if every caller HAS a 404, and that is not a
        // property this function can check. Denying is correct and indistinguishable
        // to a legitimate user, who gets the same not-found either way.
        if (!$row) return false;
        if ($row['tenant_id'] === null) return true;  // shared with everyone
        return analystCanAccessTenant($conn, $analystId, (int)$row['tenant_id']);
    } catch (Exception $e) {
        return tenancyDegradeAllowed($e);
    }
}

/**
 * Suggest the company for a NEW portal/requester account from its email address.
 *
 * This is a PRE-FILL, not a rule: the answer is written once to users.tenant_id
 * and thereafter that column is the truth. We deliberately do NOT re-derive it
 * when the person raises a ticket, so editing a company's registered domains can
 * never silently re-file people who already exist.
 *
 *   1. Single-company install → the Default company. Storing the real id (rather
 *      than NULL) means that if a second company is added later, everyone who
 *      already existed stays correctly on Default instead of falling into triage.
 *   2. Registered domain (tenant_domains) → that company.
 *   3. Anything else — including every freemail address — → NULL, "not known".
 *      Freemail is never guessed: two customers share gmail.com, so a domain
 *      match there would be worse than no answer. An admin sets those by hand.
 *
 * Note this is stricter than resolveTenantIdForAddress(), which also consults
 * the per-address override list. That list exists to route inbound MAIL, and an
 * address being on it doesn't establish that the person belongs to the company.
 *
 * @param string $email  the new account's email address
 * @return int|null a tenant id, or NULL meaning "company not known".
 */
function resolveTenantForNewUser(PDO $conn, string $email): ?int {
    if (!isMultiTenant($conn)) {
        return getDefaultTenantId($conn);
    }

    $addr = strtolower(trim($email));
    if ($addr === '' || !str_contains($addr, '@')) return null;

    $domain = strtolower(trim(substr(strrchr($addr, '@'), 1)));
    if ($domain === '') return null;

    // Freemail is never mapped by domain — see (3) above.
    try {
        if (isFreemailDomain($conn, $domain)) return null;
    } catch (Exception) {
        return null;   // can't prove it's safe → don't guess.
    }

    try {
        $stmt = $conn->prepare("SELECT tenant_id FROM tenant_domains WHERE domain = ? LIMIT 1");
        $stmt->execute([$domain]);
        $val = $stmt->fetchColumn();
        if ($val !== false && $val !== null) return (int) $val;
    } catch (Exception) { /* table missing → no answer */ }

    return null;
}

/**
 * Decide which company (tenant) a NEW inbound-email ticket belongs to.
 *
 * This implements the design's inbound routing for the "no existing ticket"
 * case only — a reply to an existing ticket inherits that ticket's tenant
 * upstream (the email is attached to the found ticket) and never reaches here:
 *
 *   1. Single-company install (!isMultiTenant) → always the Default company.
 *   2. Pinned mailbox (target_mailboxes.tenant_id set) → that company; the
 *      sender is ignored. (A pinned mailbox is also the outbound reply identity.)
 *   3. Shared-intake mailbox (tenant_id NULL) → most-specific-match wins:
 *        (a) the exact sender address is on a company's "specific senders" list
 *            (tenant_sender_addresses) → that company. This is how a personal /
 *            freemail address (jane@gmail.com) reaches the right company even
 *            though its domain can never be mapped (two clients share gmail.com).
 *        (b) otherwise match the sender's domain against the companies'
 *            registered domains (tenant_domains) → that company.
 *        (c) otherwise a person whose main address it is, with a company set
 *            → that company (GH #279).
 *        - no match (including freemail not on any list) → NULL, meaning
 *          "triage": the ticket is left un-companied and, because
 *          ticketTenantFilter() treats NULL as Default-owned, surfaces under
 *          the Default company until an analyst files it. Nothing is ever lost.
 *
 * Deliberately defensive (try/catch around the mailbox/domain lookups) so it is
 * safe to call on a part-migrated install.
 *
 * @param int|string|null $mailboxId  the importing mailbox's id
 * @param string          $fromAddress the sender's email address
 * @return int|null a tenant id, or NULL meaning "send to triage".
 */
function resolveTicketTenantForEmail(PDO $conn, $mailboxId, string $fromAddress): ?int {
    // Single-company install: everything belongs to the silent Default company.
    if (!isMultiTenant($conn)) {
        return getDefaultTenantId($conn);
    }

    // (2) Pinned mailbox decides the company outright — sender ignored.
    if ($mailboxId !== null && $mailboxId !== '') {
        try {
            $stmt = $conn->prepare("SELECT tenant_id FROM target_mailboxes WHERE id = ?");
            $stmt->execute([(int) $mailboxId]);
            $val = $stmt->fetchColumn();
            if ($val !== false && $val !== null) {
                return (int) $val;
            }
        } catch (Exception) {
            // tenant_id column missing on a part-migrated install → treat as shared.
        }
    }

    // (3a) Shared intake → exact sender-address match (most specific wins).
    // A personal/freemail address (jane@gmail.com) can be filed to a company
    // even though its domain is never mappable — this is that override.
    $addr = strtolower(trim($fromAddress));
    if ($addr !== '') {
        try {
            $stmt = $conn->prepare("SELECT tenant_id FROM tenant_sender_addresses WHERE email = ? LIMIT 1");
            $stmt->execute([$addr]);
            $val = $stmt->fetchColumn();
            if ($val !== false && $val !== null) {
                return (int) $val;
            }
        } catch (Exception) {
            // tenant_sender_addresses missing → fall through to domain routing.
        }
        // (3a') GH #308: an address LINKED to a person reaches the company through that
        // person - a private jane@gmail.com, linked to Jane, files with Jane's company.
        // Only a linked address: a person's main address is routed by its domain as always.
        try {
            require_once __DIR__ . '/user_emails.php';
            $owner = userEmailOwner($conn, $addr);
            if ($owner && $owner['kind'] === 'linked') {
                $stmt = $conn->prepare("SELECT tenant_id FROM users WHERE id = ?");
                $stmt->execute([$owner['user_id']]);
                $val = $stmt->fetchColumn();
                if ($val !== false && $val !== null) return (int) $val;
            }
        } catch (Throwable) { /* no linked addresses yet - domain routing as before */ }
    }

    // (3b) Shared intake → route by the sender's domain.
    $domain = '';
    if (str_contains($fromAddress, '@')) {
        $domain = strtolower(trim(substr(strrchr($fromAddress, '@'), 1)));
    }
    if ($domain !== '') {
        try {
            $stmt = $conn->prepare("SELECT tenant_id FROM tenant_domains WHERE domain = ? LIMIT 1");
            $stmt->execute([$domain]);
            $val = $stmt->fetchColumn();
            if ($val !== false && $val !== null) {
                return (int) $val;
            }
        } catch (Exception) {
            // tenant_domains missing → fall through to triage.
        }
    }

    // (3c) GH #279: a PERSON we already know, whose main address matched nothing
    // above (a Gmail address, say), files with that person's company. Before this,
    // filing jane@gmail.com under Acme on her People page did nothing for her mail -
    // it went to triage until someone also typed the address into Acme's specific
    // senders. Last, so a company's sender list and a mapped domain still win, as
    // #308 decided for main addresses; it only rescues mail that would be triaged.
    if ($addr !== '') {
        try {
            // users.email is unique, so this is one person or nobody.
            $stmt = $conn->prepare("SELECT tenant_id FROM users WHERE LOWER(email) = ? AND tenant_id IS NOT NULL LIMIT 1");
            $stmt->execute([$addr]);
            $val = $stmt->fetchColumn();
            if ($val !== false && $val !== null) return (int)$val;
        } catch (Exception) { /* users.tenant_id missing - triage as before */ }
    }

    // No match → triage (NULL).
    return null;
}

/**
 * Decide which company a NEW inbound messaging-channel ticket (WhatsApp etc.)
 * belongs to. The channel twin of resolveTicketTenantForEmail():
 *
 *   1. Single-company install → the Default company.
 *   2. Pinned channel (messaging_channels.tenant_id set) → that company; the
 *      sender phone is ignored. (A pinned channel is also the reply identity.)
 *   3. Shared channel (tenant_id NULL) → the exact sender phone is mapped to a
 *      company (tenant_channel_senders) → that company. Phone numbers have no
 *      domain, so there is no domain-match step — an unmapped sender goes to
 *      triage (NULL), exactly like an unmatched email, and surfaces under Default.
 *
 * Defensive (try/catch) so it is safe on a part-migrated install.
 *
 * @param int|string|null $channelId    the receiving channel's id
 * @param string          $fromIdentifier the sender's phone, normalised ('+digits')
 * @return int|null a tenant id, or NULL meaning "triage".
 */
function resolveTicketTenantForChannel(PDO $conn, $channelId, string $fromIdentifier): ?int {
    if (!isMultiTenant($conn)) {
        return getDefaultTenantId($conn);
    }

    // (2) Pinned channel decides the company outright — sender ignored.
    if ($channelId !== null && $channelId !== '') {
        try {
            $stmt = $conn->prepare("SELECT tenant_id FROM messaging_channels WHERE id = ?");
            $stmt->execute([(int) $channelId]);
            $val = $stmt->fetchColumn();
            if ($val !== false && $val !== null) {
                return (int) $val;
            }
        } catch (Exception) {
            // tenant_id column missing on a part-migrated install → treat as shared.
        }
    }

    // (3) Shared channel → exact sender-phone match, else triage.
    $id = trim($fromIdentifier);
    if ($id !== '') {
        try {
            $stmt = $conn->prepare("SELECT tenant_id FROM tenant_channel_senders WHERE identifier = ? LIMIT 1");
            $stmt->execute([$id]);
            $val = $stmt->fetchColumn();
            if ($val !== false && $val !== null) {
                return (int) $val;
            }
        } catch (Exception) {
            // table missing → fall through to triage.
        }
    }

    // No match → triage (NULL).
    return null;
}

/**
 * Resolve an email address to the tenant that owns it, for LOGIN routing
 * (which IdP should this person be sent to). Mirrors the email-routing rule
 * (exact sender address → registered domain), but without the mailbox step.
 *
 * Returns the tenant id, or null if the address maps to no company (unknown
 * domain, or a freemail address) → caller falls back to local login.
 *
 * @param string $email  the email address typed at sign-in
 */
function resolveTenantIdForAddress(PDO $conn, string $email): ?int {
    $addr = strtolower(trim($email));
    if ($addr === '' || !str_contains($addr, '@')) return null;

    // (1) Exact sender-address override (lets a freemail address map to a company).
    try {
        $stmt = $conn->prepare("SELECT tenant_id FROM tenant_sender_addresses WHERE email = ? LIMIT 1");
        $stmt->execute([$addr]);
        $val = $stmt->fetchColumn();
        if ($val !== false && $val !== null) return (int) $val;
    } catch (Exception) { /* table missing → fall through */ }

    // (2) Registered domain → tenant.
    $domain = strtolower(trim(substr(strrchr($addr, '@'), 1)));
    if ($domain !== '') {
        try {
            $stmt = $conn->prepare("SELECT tenant_id FROM tenant_domains WHERE domain = ? LIMIT 1");
            $stmt->execute([$domain]);
            $val = $stmt->fetchColumn();
            if ($val !== false && $val !== null) return (int) $val;
        } catch (Exception) { /* table missing → fall through */ }
    }

    return null;
}

/**
 * The built-in list of public free-email / consumer domains. These are ALWAYS
 * treated as freemail; an admin can ADD to the list (the freemail_domains
 * table, see getCustomFreemailDomains) but never remove a built-in — so
 * gmail.com and friends can't be accidentally un-protected.
 */
function freemailBuiltinDomains(): array {
    return [
        'gmail.com', 'googlemail.com', 'outlook.com', 'hotmail.com', 'hotmail.co.uk',
        'live.com', 'live.co.uk', 'msn.com', 'yahoo.com', 'yahoo.co.uk', 'ymail.com',
        'icloud.com', 'me.com', 'mac.com', 'aol.com', 'protonmail.com', 'proton.me',
        'gmx.com', 'gmx.co.uk', 'mail.com', 'zoho.com', 'yandex.com', 'fastmail.com',
        'btinternet.com', 'sky.com', 'talktalk.net', 'virginmedia.com', 'ntlworld.com',
    ];
}

/**
 * Admin-added custom freemail domains (the freemail_domains table), lower-cased.
 * Cached per request; degrades to [] if the table doesn't exist yet — so the
 * file is safe on a part-migrated install.
 */
function getCustomFreemailDomains(PDO $conn): array {
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        try {
            foreach ($conn->query("SELECT domain FROM freemail_domains ORDER BY domain") as $row) {
                $d = strtolower(trim($row['domain']));
                if ($d !== '') $cache[] = $d;
            }
        } catch (Exception) {
            $cache = [];
        }
    }
    return $cache;
}

/**
 * Is this a public free-email / consumer domain (gmail.com, outlook.com, …)?
 *
 * Such domains must NEVER be registered to a company for shared-intake routing
 * (two different clients can both send from gmail.com, so a mapping would
 * mis-route one of them). They still reach support fine — they simply land in
 * triage and are filed by hand. Used to guard domain registration and to flag
 * triage rows.
 *
 * Matches the built-in list (freemailBuiltinDomains) plus any admin-added
 * custom domains (getCustomFreemailDomains).
 *
 * @param string $domain  a bare domain such as 'gmail.com' (any case)
 */
function isFreemailDomain(PDO $conn, string $domain): bool {
    $d = strtolower(trim($domain));
    if ($d === '') return false;
    if (in_array($d, freemailBuiltinDomains(), true)) return true;
    return in_array($d, getCustomFreemailDomains($conn), true);
}

/**
 * Normalise a user-entered email domain for storage/matching: lower-cased,
 * trimmed, with any leading "@", scheme or "www." stripped. Returns '' if what
 * remains isn't a plausible domain.
 *
 * @param string $raw  the domain as typed - may carry '@', 'https://', 'www.', a path or a whole address
 */
function normaliseEmailDomain(string $raw): string {
    $d = strtolower(trim($raw));
    $d = preg_replace('#^https?://#', '', $d);
    $d = ltrim($d, '@');
    $d = preg_replace('#^www\.#', '', $d);
    $d = explode('/', $d)[0];           // drop any path
    $d = explode('@', $d);              // if they pasted a full address, keep the domain
    $d = end($d);
    // A plausible domain: labels of letters/digits/hyphens, at least one dot, valid TLD.
    if (!preg_match('/^(?=.{1,253}$)([a-z0-9](-?[a-z0-9])*\.)+[a-z]{2,}$/', $d)) {
        return '';
    }
    return $d;
}

/**
 * Normalise a user-entered email address for storage/matching: lower-cased,
 * trimmed, with any "mailto:" prefix or surrounding angle brackets stripped.
 * Returns '' if what remains isn't a valid email address.
 *
 * Used for the per-company "specific senders" list (tenant_sender_addresses),
 * which matches on the exact sender address — unlike domains, freemail
 * addresses are allowed here (that's the whole point: route an individual
 * personal address even when its domain can't be mapped).
 *
 * @param string $raw  the address as typed - may carry 'mailto:' or angle brackets
 */
function normaliseEmailAddress(string $raw): string {
    $a = strtolower(trim($raw));
    $a = preg_replace('#^mailto:#', '', $a);
    $a = trim($a, '<> ');
    if ($a === '' || filter_var($a, FILTER_VALIDATE_EMAIL) === false) {
        return '';
    }
    return $a;
}

/**
 * Resolve a per-company config list under the "add + hide" override model
 * (design §7) — the single primitive every overridable list-setting routes
 * through (ticket types, ticket origins, departments, …).
 *
 * Returns the rows of $table that should be visible to $tenantId:
 *   - global defaults (`tenant_id IS NULL`) that this company has NOT hidden
 *     (via tenant_config_hidden), PLUS
 *   - the company's own added rows (`tenant_id = $tenantId`).
 *
 * Deliberately defensive:
 *   - **Single-company install** (or a part-migrated table that lacks the
 *     `tenant_id` column / the hidden table) → degrades to "all rows", i.e.
 *     EXACTLY today's behaviour. So this is safe to call anywhere during rollout.
 *   - Identifiers ($table, $entityType) are developer-supplied literals; they're
 *     still regex-guarded so this can never become an injection vector.
 *
 * @param string $table       the config table (e.g. 'ticket_types')
 * @param string $entityType  key used in tenant_config_hidden (e.g. 'ticket_type')
 * @param int    $tenantId    the company to resolve for (usually the active tenant)
 * @param string $cols        columns to select (default '*')
 * @param string $activeWhere extra always-applied filter, no leading AND
 *                            (e.g. 'is_active = 1'); must be unambiguous (no alias)
 * @param string $orderBy     ORDER BY body, no keyword (default 'display_order, name')
 * @return array rows as associative arrays
 */
function getTenantConfigRows(PDO $conn, string $table, string $entityType, int $tenantId, string $cols = '*', string $activeWhere = '', string $orderBy = 'display_order, name'): array {
    if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $table) || !preg_match('/^[a-zA-Z_]+$/', $entityType)) {
        return [];
    }
    $tail = ($activeWhere !== '' ? " WHERE $activeWhere" : '') . ($orderBy !== '' ? " ORDER BY $orderBy" : '');

    // Single-company (or tables not ready): behave exactly as today — all rows.
    if (!isMultiTenant($conn)) {
        try {
            return $conn->query("SELECT $cols FROM $table$tail")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception) {
            return [];
        }
    }

    // Multi-company: global-not-hidden + this company's own.
    $sql = "SELECT $cols FROM $table
            WHERE ( ( tenant_id IS NULL
                      AND id NOT IN (SELECT entity_id FROM tenant_config_hidden
                                     WHERE tenant_id = ? AND entity_type = ?) )
                    OR tenant_id = ? )";
    if ($activeWhere !== '') $sql .= " AND ($activeWhere)";
    if ($orderBy !== '')     $sql .= " ORDER BY $orderBy";

    try {
        $stmt = $conn->prepare($sql);
        $stmt->execute([$tenantId, $entityType, $tenantId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception) {
        // Part-migrated (no tenant_id column / no hidden table) → fall back to all.
        try {
            return $conn->query("SELECT $cols FROM $table$tail")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception) {
            return [];
        }
    }
}

/**
 * What has to follow a ticket when it changes company: the tasks raised from it
 * (and their subtasks), its priority if the new company cannot use it, and its search entries.
 *
 * 🔴 Moving a ticket, or routing it out of triage, wrote tickets.tenant_id and
 * nothing else. Its tasks stayed in the old company - visible there, disagreeing
 * with their ticket, until somebody moved each one by hand - and its search
 * entries kept the old company until
 * a later reply happened to re-index it. Reported privately, October 2026.
 * includes/search/search.php also judges ticket rows by the live company, so
 * search is right even for a path that forgets to call this.
 *
 * @param int[] $ticketIds  tickets whose company has just changed
 * @param ?int $tenantId  their new company (null = triage)
 */
function ticketsFollowCompanyMove(PDO $conn, array $ticketIds, ?int $tenantId): void {
    $ticketIds = array_values(array_unique(array_filter(array_map('intval', $ticketIds))));
    if (!$ticketIds) return;
    $ph = implode(',', array_fill(0, count($ticketIds), '?'));
    try {
        $ids = $conn->prepare("SELECT id FROM tasks WHERE ticket_id IN ($ph)");
        $ids->execute($ticketIds);
        $taskIds = array_map('intval', $ids->fetchAll(PDO::FETCH_COLUMN));
        // Subtasks inherit their parent's company, at any depth.
        for ($depth = 0, $level = $taskIds; $level && $depth < 10; $depth++) {
            $lp = implode(',', array_fill(0, count($level), '?'));
            $sub = $conn->prepare("SELECT id FROM tasks WHERE parent_task_id IN ($lp)");
            $sub->execute($level);
            $level = array_values(array_diff(array_map('intval', $sub->fetchAll(PDO::FETCH_COLUMN)), $taskIds));
            $taskIds = array_merge($taskIds, $level);
        }
        if ($taskIds) {
            $tp = implode(',', array_fill(0, count($taskIds), '?'));
            $conn->prepare("UPDATE tasks SET tenant_id = ? WHERE id IN ($tp)")->execute(array_merge([$tenantId], $taskIds));
            // Global Search: the moved tasks' rows carry the company they had.
            require_once __DIR__ . '/search/records.php';
            foreach ($taskIds as $tid) searchIndexRecordSafe($conn, SEARCH_SOURCE_TASK, $tid);
        }
    } catch (Exception $e) {
        error_log('ticketsFollowCompanyMove (tasks): ' . $e->getMessage());
    }
    try {
        require_once __DIR__ . '/ticket_priorities.php';
        ticketPriorityFollowCompanyMove($conn, $ticketIds, $tenantId);
    } catch (Throwable $e) {
        error_log('ticketsFollowCompanyMove (priority): ' . $e->getMessage());
    }
    try {
        require_once __DIR__ . '/search/indexer.php';
        foreach ($ticketIds as $tid) searchIndexTicket($conn, $tid);
    } catch (Throwable $e) {
        error_log('ticketsFollowCompanyMove (search): ' . $e->getMessage());
    }
}

// The department rule beside the company rule (ticketScopeFilter, analystCanAccessTicket).
require_once __DIR__ . '/ticket_department_scope.php';
