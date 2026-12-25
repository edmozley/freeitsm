<?php
/**
 * System -> Portal home page: read, save and remove a portal home page design
 * (the portal designer, stage 2 - wiki Portal-Designer-Design, GH #604).
 *
 *   GET  ?tenant=N                       the design to edit for company N (0 = the default)
 *   POST {action:'save',   tenant, design}   store it (checked by portalDesignValidate)
 *   POST {action:'remove', tenant}           remove it, so the company falls back
 *
 * Administrators only (admin_api_guard), as the rest of System -> Self-service portal.
 * CSRF is checked for every state-changing request before this file runs (csrf.js
 * sends the token). Every rule about what a design may hold lives in
 * includes/portal_designer.php - this endpoint only carries it.
 *
 * TRAP: the tenant is checked against the tenants table before anything is stored,
 * so a design can never be saved for a company that does not exist (it would be
 * invisible, and would quietly apply if a company with that id were made later).
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/admin_api_guard.php';
require_once '../../includes/functions.php';
require_once '../../includes/portal_designer.php';

header('Content-Type: application/json');

/** The companies a design can belong to - only when there is more than one. */
function portalDesignCompanies(PDO $conn): array
{
    try {
        $rows = $conn->query('SELECT id, name, is_active FROM tenants ORDER BY is_default DESC, name')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
    if (count($rows) < 2) return [];
    return array_map(function ($r) { return ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'active' => (bool)$r['is_active']]; }, $rows);
}

/** The open, active ticket statuses - id, name and flags - in their order. */
function portalDesignOpenStatuses(PDO $conn): array
{
    try {
        $rows = $conn->query('SELECT id, name, is_default, pauses_sla FROM ticket_statuses WHERE is_active = 1 AND is_closed = 0 ORDER BY display_order, id')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
    return array_map(function ($r) {
        return ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'is_default' => (int)$r['is_default'], 'pauses_sla' => (int)$r['pauses_sla']];
    }, $rows);
}

/** True when $tenant is 0 (the default) or a company that exists. */
function portalDesignTenantOk(PDO $conn, int $tenant): bool
{
    if ($tenant === 0) return true;
    try {
        $q = $conn->prepare('SELECT 1 FROM tenants WHERE id = ?');
        $q->execute([$tenant]);
        return (bool)$q->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

try {
    $conn = connectToDatabase();
    $ready = portalDesignReady($conn);

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $tenant = max(0, (int)($_GET['tenant'] ?? 0));
        if (!portalDesignTenantOk($conn, $tenant)) {
            echo json_encode(['success' => false, 'error' => 'Unknown company']);
            exit;
        }
        $settings = selfServicePortalSettings($conn);
        $own = $ready ? portalDesignLoad($conn, $tenant) : null;
        // What this company sees today when it has none of its own: the default
        // design if one is stored, else the Appearance template.
        $inherits = $own ? null : ($tenant > 0 && $ready && portalDesignLoad($conn, 0) ? 'default' : 'template');
        $design = $own ?? portalDesignFor($conn, $tenant, $settings);
        $widgets = [];
        foreach (portalDesignWidgets() as $key => $w) {
            $widgets[$key] = ['widths' => $w['widths'], 'module' => $w['module'],
                'options' => $w['options'] + (in_array($key, PORTAL_DESIGN_TALL, true) ? ['height' => 'auto'] : [])];
        }
        echo json_encode([
            'success'   => true,
            'ready'     => $ready,
            'tenant'    => $tenant,
            'stored'    => (bool)$own,
            'inherits'  => $inherits,
            'design'    => $design,
            'templates' => [
                'classic' => portalDesignTemplate('classic', $settings),
                'cards'   => portalDesignTemplate('cards', $settings),
            ],
            'layouts'   => PORTAL_DESIGN_LAYOUTS,
            'style_options' => PORTAL_DESIGN_STYLE,   // stage 3: each option's choices, the first the default
            'menu_items'    => PORTAL_DESIGN_MENU,    // the portal menu, in order
            'heights'       => PORTAL_DESIGN_HEIGHTS,
            // The open statuses, for the Tiles captions (GH #604): one line of your own each.
            'statuses'      => portalDesignOpenStatuses($conn),
            'looks'     => PORTAL_DESIGN_LOOKS,
            'widgets'   => $widgets,
            'companies' => portalDesignCompanies($conn),
            // The preview draws the portal's own branding (both validated hex or '').
            'appearance' => [
                'header_colour'       => (string)($settings['header_colour'] ?? ''),
                'table_header_colour' => (string)($settings['table_header_colour'] ?? ''),
            ],
        ]);
        exit;
    }

    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) {
        echo json_encode(['success' => false, 'error' => 'Invalid request']);
        exit;
    }
    $tenant = max(0, (int)($in['tenant'] ?? 0));
    if (!portalDesignTenantOk($conn, $tenant)) {
        echo json_encode(['success' => false, 'error' => 'Unknown company']);
        exit;
    }
    if (!$ready) {
        echo json_encode(['success' => false, 'error' => 'Run System -> Database Verification first.']);
        exit;
    }

    $action = (string)($in['action'] ?? '');
    if ($action === 'save') {
        $design = is_array($in['design'] ?? null) ? $in['design'] : [];
        $errors = portalDesignSave($conn, $tenant, $design, (int)($_SESSION['analyst_id'] ?? 0) ?: null);
        echo json_encode($errors ? ['success' => false, 'error' => $errors[0], 'errors' => $errors] : ['success' => true]);
        exit;
    }
    if ($action === 'remove') {
        portalDesignDelete($conn, $tenant);
        echo json_encode(['success' => true]);
        exit;
    }
    echo json_encode(['success' => false, 'error' => 'Unknown action']);
} catch (Throwable $e) {
    error_log('portal_design: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'The design could not be saved.']);
}
