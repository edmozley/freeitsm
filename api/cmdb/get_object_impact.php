<?php
/**
 * API: Compute the "blast radius" for an object — what would be affected if
 * this object went offline / was deleted.
 *
 * Returns two views of the same estate, computed by includes/cmdb_impact.php:
 *
 *   impact.*        — the three one-hop buckets (descendants,
 *                     referenced_by_property, referenced_by_relationship).
 *                     Shape frozen; the REST API publishes it.
 *   blast_radius.*  — the TRANSITIVE view: everything ultimately affected,
 *                     following only edges configured to carry impact, with
 *                     each object's shortest hop count and how it was reached.
 *
 * Used by:
 *   - The Impact panel on the object detail page
 *   - The AI summary generator (so the prose can say "X databases depend on this")
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/cmdb_impact.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

requireModuleAccessJson('cmdb');

try {
    $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    if ($id <= 0) throw new Exception('id is required');

    $conn = connectToDatabase();

    // Company gate — impact walks descendants and inbound references, so an
    // ungated call here would enumerate another company's estate through the
    // blast-radius panel.
    if (!analystCanAccessCmdbObject($conn, (int) $_SESSION['analyst_id'], $id)) {
        echo json_encode(['success' => false, 'error' => 'Object not found']);
        exit;
    }

    // GH #523: "If these failed" - ?also=12,15 adds CIs that fail at the same time. Each
    // must be readable by this analyst AND in the same company as this one: the walk
    // stays inside one company, so a CI from another would be a scenario it cannot follow.
    $scope = cmdbImpactTenantScope($conn, $id);
    $also = [];
    $exists = $conn->prepare('SELECT 1 FROM cmdb_objects WHERE id = ?');
    foreach (array_filter(array_map('intval', explode(',', (string)($_GET['also'] ?? '')))) as $a) {
        if ($a === $id || in_array($a, $also, true) || count($also) >= 20) continue;
        // TRAP: check it EXISTS too - analystCanAccessCmdbObject() lets an administrator
        // through for any id, so a mistyped or deleted one would otherwise vanish from the
        // scenario without a word (found by tests/cmdb-impact-scenario.php).
        $exists->execute([$a]);
        if (!$exists->fetchColumn() || !analystCanAccessCmdbObject($conn, (int) $_SESSION['analyst_id'], $a) || cmdbImpactTenantScope($conn, $a) !== $scope) {
            echo json_encode(['success' => false, 'error' => 'Object not found']);
            exit;
        }
        $also[] = $a;
    }

    // Both views come from the shared engine so this endpoint, the REST API and
    // the AI summary can never drift apart.
    $impact = cmdbDirectImpact($conn, $id);
    $blast  = $also ? cmdbBlastRadiusMany($conn, array_merge([$id], $also), $scope) : cmdbBlastRadius($conn, $id, $scope);

    // The CIs in the scenario, for the panel's first column (names read here, never trusted from the URL).
    $scenario = [];
    if ($also) {
        $ph = implode(',', array_fill(0, count($also), '?'));
        $st = $conn->prepare("SELECT o.id, o.name, c.name AS class_name FROM cmdb_objects o JOIN cmdb_classes c ON c.id = o.class_id WHERE o.id IN ($ph)");
        $st->execute($also);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $scenario[] = ['id' => (int)$r['id'], 'name' => $r['name'], 'class_name' => $r['class_name']]; }
    }

    echo json_encode([
        'success'      => true,
        'impact'       => $impact,
        'blast_radius' => $blast,
        'also'         => $scenario,
    ]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
