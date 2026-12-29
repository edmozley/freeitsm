<?php
/**
 * Forms -> Catalogue items (#598, includes/services/catalogue_items.php).
 *
 * GET  ?action=list                    -> {items, forms, ready}
 * GET  ?action=fields&form_id=N        -> {fields: [label, ...], price_fields: [label, ...]}  the form's free-text fields an item may fill with its name, and its number/text fields it may fill with its price (GH #647)
 * POST {action: "save", id, name, form_id, summary, price, currency, price_period, image_path,
 *       fill_field_label, fill_price_field_label, is_active, sort_order, groups[], dir_groups[]}  -> {id}
 * POST {action: "delete", id}
 * POST {action: "show_form", form_id, show}   "show the form itself too" once items use it
 *
 * Reading needs the Forms module; changing needs write access and the "Design forms"
 * permission - checked here and again in the service. The groups come from
 * api/forms/audience.php?form_id=0, as a form's own audience does.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/services/forms.php';
require_once '../../includes/services/catalogue_items.php';
header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('forms');

try {
    $conn = connectToDatabase();
    $ready = CatalogueItemsService::ready($conn);
    $isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    $in = $isPost ? (json_decode(file_get_contents('php://input'), true) ?: []) : $_GET;
    $action = (string)($in['action'] ?? 'list');

    if (!$isPost) {
        if ($action === 'fields') {
            $fid = (int)($in['form_id'] ?? 0);
            echo json_encode(['success' => true, 'fields' => $ready ? CatalogueItemsService::fillableFields($conn, $fid) : [],
                'price_ready' => $ready && CatalogueItemsService::priceFillReady($conn),
                // GH #647: the number and text fields an item may fill with its price.
                'price_fields' => $ready && CatalogueItemsService::priceFillReady($conn) ? CatalogueItemsService::fillableFields($conn, $fid, CatalogueItemsService::PRICE_FILL_TYPES) : []]);
            exit;
        }
        $forms = $conn->query(
            "SELECT f.id, f.title, f.is_active, f.is_portal_visible" . ($ready ? ', f.catalogue_show_with_items' : '') . "
               FROM forms f
              WHERE NOT EXISTS (SELECT 1 FROM forms ch WHERE ch.parent_form_id = f.id)
              ORDER BY f.title"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($forms as &$f) {
            $f['id'] = (int)$f['id'];
            $f['is_active'] = (bool)$f['is_active'];
            $f['is_portal_visible'] = (bool)$f['is_portal_visible'];
            $f['show_with_items'] = !empty($f['catalogue_show_with_items']);
            unset($f['catalogue_show_with_items']);
        }
        unset($f);
        require_once __DIR__ . '/../../includes/services/catalogue_categories.php';   // #628
        $cats = CatalogueCategoriesService::ready($conn) ? array_map(fn($c) => ['id' => $c['id'], 'name' => $c['name'], 'is_active' => $c['is_active']], CatalogueCategoriesService::all($conn)) : null;
        echo json_encode(['success' => true, 'ready' => $ready, 'items' => CatalogueItemsService::listForScreen($conn), 'forms' => $forms, 'categories' => $cats,
                          'can_design' => analystMayAct($conn, (int)$_SESSION['analyst_id'], Cap::FORMS_DESIGN)
                                          && analystModuleLevel($conn, (int)$_SESSION['analyst_id'], 'forms') !== 'read']);
        exit;
    }

    csrfRequireWriteMethod();
    requireModuleWriteJson('forms');
    requireActionJson(Cap::FORMS_DESIGN);
    $ctx = new ActorContext((int)$_SESSION['analyst_id'], null, 'ui', 'en', (string)($_SESSION['analyst_name'] ?? ''));

    if ($action === 'save') {
        echo json_encode(['success' => true, 'id' => CatalogueItemsService::save($conn, $ctx, $in)]);
    } elseif ($action === 'delete') {
        CatalogueItemsService::delete($conn, $ctx, (int)($in['id'] ?? 0));
        echo json_encode(['success' => true]);
    } elseif ($action === 'show_form') {
        if (!$ready) throw new ServiceError('conflict', 'not_ready', 'Catalogue items need Database Verification to be run first.');
        $leaf = CatalogueItemsService::leafFormId($conn, (int)($in['form_id'] ?? 0));
        if ($leaf === null) throw new ServiceError('not_found', 'not_found', 'Form not found.');
        $conn->prepare('UPDATE forms SET catalogue_show_with_items = ? WHERE id = ?')->execute([!empty($in['show']) ? 1 : 0, $leaf]);
        echo json_encode(['success' => true]);
    } else {
        throw new ServiceError('validation', 'invalid_field', 'Unknown action.');
    }
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('[forms/catalogue_items] ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Something went wrong.']);
}
