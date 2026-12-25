<?php
/**
 * FreeITSM REST API v1 — reference data: the lookups an integration needs to
 * build valid ticket writes (statuses, priorities, ticket types, origins,
 * departments), plus the analysts list. Companies are in companies.php.
 */

require_once __DIR__ . '/../../../includes/ticket_priorities.php';

// GET /analysts — active analysts (assignment targets).
// 3.5.0 (PR #174): ?email= finds one by address (case-insensitive) and
// ?include_inactive=1 adds deactivated ones, so a provisioning client can find
// someone it deactivated and switch them back on. is_active is in every row.
function apiAnalystsList(PDO $conn, array $apiKey, array $params, array $body): void {
    $where = [];
    $args  = [];
    if (empty($_GET['include_inactive'])) {
        $where[] = 'is_active = 1';
    }
    if (isset($_GET['email']) && trim((string)$_GET['email']) !== '') {
        $where[] = 'LOWER(email) = ?';
        $args[]  = strtolower(trim((string)$_GET['email']));
    }
    $stmt = $conn->prepare("SELECT id, full_name, email, is_active FROM analysts"
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY full_name ASC");
    $stmt->execute($args);
    apiRespond(array_map(function ($a) {
        return [
            'id'        => (int)$a['id'],
            'name'      => $a['full_name'],
            'email'     => $a['email'],
            'is_active' => (int)$a['is_active'] === 1,
        ];
    }, $stmt->fetchAll(PDO::FETCH_ASSOC)));
}

// GET /companies is in companies.php (GH #279), with the company writes.

// GET /statuses
function apiStatusesList(PDO $conn, array $apiKey, array $params, array $body): void {
    $rows = $conn->query(
        "SELECT id, name, is_closed, is_default, pauses_sla, colour FROM ticket_statuses ORDER BY display_order, name"
    )->fetchAll(PDO::FETCH_ASSOC);
    apiRespond(array_map(function ($s) {
        return [
            'id'         => (int)$s['id'],
            'name'       => $s['name'],
            'is_closed'  => (bool)$s['is_closed'],
            'is_default' => (bool)$s['is_default'],
            'pauses_sla' => (bool)$s['pauses_sla'],
            'colour'     => $s['colour'],
        ];
    }, $rows));
}

// GET /priorities (?company_id= gives that company's: its own and the shared ones it has not hidden)
function apiPrioritiesList(PDO $conn, array $apiKey, array $params, array $body): void {
    if (isset($_GET['company_id']) && $_GET['company_id'] !== '') {
        $cid = (int)$_GET['company_id'];
        if (!apiKeyCanAccessTenant($conn, $apiKey, $cid)) {
            apiError(403, 'forbidden', 'This API key is not scoped to that company.');
        }
        $rows = ticketPrioritiesFor($conn, $cid, false);
    } else {
        $rows = $conn->query(
            "SELECT id, name, sla_response_minutes, sla_resolution_minutes FROM ticket_priorities ORDER BY display_order, name"
        )->fetchAll(PDO::FETCH_ASSOC);
    }
    apiRespond(array_map(function ($p) {
        return [
            'id'                     => (int)$p['id'],
            'name'                   => $p['name'],
            'sla_response_minutes'   => $p['sla_response_minutes'] !== null ? (int)$p['sla_response_minutes'] : null,
            'sla_resolution_minutes' => $p['sla_resolution_minutes'] !== null ? (int)$p['sla_resolution_minutes'] : null,
        ];
    }, $rows));
}

// GET /ticket-types (?company_id= applies the per-company add/hide overrides)
function apiTicketTypesList(PDO $conn, array $apiKey, array $params, array $body): void {
    apiTenantConfigList($conn, $apiKey, 'ticket_types', 'ticket_type');
}

// GET /origins (?company_id= applies the per-company add/hide overrides)
function apiOriginsList(PDO $conn, array $apiKey, array $params, array $body): void {
    apiTenantConfigList($conn, $apiKey, 'ticket_origins', 'ticket_origin');
}

/**
 * Shared list for the tenant-overridable config tables (add/hide model).
 *
 * @param string $table  the config table to list (e.g. 'ticket_types') - a fixed name from the caller, never input
 * @param string $entityType  its key in tenant_config_hidden (e.g. 'ticket_type'), for the per-company overrides
 */
function apiTenantConfigList(PDO $conn, array $apiKey, string $table, string $entityType): void {
    if (isset($_GET['company_id']) && $_GET['company_id'] !== '') {
        $cid = (int)$_GET['company_id'];
        if (!apiKeyCanAccessTenant($conn, $apiKey, $cid)) {
            apiError(403, 'forbidden', 'This API key is not scoped to that company.');
        }
        $rows = getTenantConfigRows($conn, $table, $entityType, $cid, 'id, name, is_active');
    } else {
        $rows = $conn->query("SELECT id, name, is_active FROM {$table} ORDER BY display_order, name")->fetchAll(PDO::FETCH_ASSOC);
    }
    apiRespond(array_map(function ($r) {
        return [
            'id'        => (int)$r['id'],
            'name'      => $r['name'],
            'is_active' => (bool)$r['is_active'],
        ];
    }, $rows));
}

// GET /departments - ?name= finds one by name (ignoring case), so a migration script
// re-run finds what it made last time instead of creating it again.
function apiDepartmentsList(PDO $conn, array $apiKey, array $params, array $body): void {
    $byName = isset($_GET['name']) && trim((string)$_GET['name']) !== '';
    $st = $conn->prepare("SELECT id, name, description, is_active FROM departments"
        . ($byName ? " WHERE LOWER(name) = LOWER(?)" : '') . " ORDER BY display_order, name");
    $st->execute($byName ? [trim((string)$_GET['name'])] : []);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    apiRespond(array_map(function ($d) {
        return [
            'id'          => (int)$d['id'],
            'name'        => $d['name'],
            'description' => $d['description'],
            'is_active'   => (bool)$d['is_active'],
        ];
    }, $rows));
}
