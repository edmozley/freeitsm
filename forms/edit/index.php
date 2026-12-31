<?php
/**
 * Forms — dedicated edit page (replaces the old inline editor in
 * forms/index.php and the now-deleted forms/builder.php). Pretty URL:
 *
 *   /forms/edit/         → create a new form
 *   /forms/edit/?id=42   → edit form #42
 *
 * Mounted at its own path so an edit session is a real URL the user can
 * bookmark, share, refresh, and back/forward through cleanly. The
 * inline editor in forms/index.php stays as-is for now per the
 * "don't delete anything yet" instruction — once this page is
 * confirmed good we'll cut it over.
 *
 * Includes the versioning metadata panel from #434 (which never made
 * it into the inline editor in forms/index.php — that was the bug we
 * spotted).
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/branding.php';   // the organisation's logo (GH #87)
require_once '../../includes/i18n.php';
require_once '../../includes/theme.php';
require_once '../../includes/timezone.php';
require_once '../../includes/money.php';
require_once '../../includes/catalogue_card.php';
I18n::initFromSession();
Tz::init();
requireModuleAccess('forms');
// The designer is design (#180 Part 3): Read only access, or "Design forms" restricted and
// not held, goes back to the list. Its endpoints refuse the saves regardless.
require_once __DIR__ . '/../../includes/rbac.php';
$edConn = connectToDatabase();
if (analystModuleLevel($edConn, (int)$_SESSION['analyst_id'], 'forms') !== 'full'
    || !analystMayAct($edConn, (int)$_SESSION['analyst_id'], Cap::FORMS_DESIGN)) {
    header('Location: ' . BASE_URL . 'forms/');
    exit;
}
// The Catalogue tab (GH #348) works once Database Verification has added its columns.
$cardReady = catalogueCardAvailable($edConn);
// GH #348 slice 3: where an approved request's ticket goes - the lists to choose from.
$routingReady = $cardReady && catalogueRoutingAvailable($edConn);
$routeTeams = $routeAnalysts = $routeTypes = [];
if ($routingReady) {
    try {
        $routeTeams    = $edConn->query("SELECT id, name FROM teams WHERE is_active = 1 ORDER BY display_order, name")->fetchAll(PDO::FETCH_ASSOC);
        $routeAnalysts = $edConn->query("SELECT id, full_name FROM analysts WHERE is_active = 1 ORDER BY full_name")->fetchAll(PDO::FETCH_ASSOC);
        $routeTypes    = $edConn->query("SELECT t.id, t.name, tn.name AS company FROM ticket_types t LEFT JOIN tenants tn ON tn.id = t.tenant_id
                                          WHERE t.is_active = 1 ORDER BY t.display_order, t.name")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $__e) { $routingReady = false; }
}

$current_page = 'forms';
$path_prefix = '../../';
$translationNamespaces = ['common', 'forms'];

// ---------------------------------------------------------------------------
// "What happens next" (#95) — the action catalogue, taken straight from the
// workflow engine rather than described a second time here. A form's actions
// ARE workflow actions, so the list of what exists, each one's arguments and
// each argument's widget must come from one place; a second copy would drift
// the first time an action gains an option, and the two editors would then
// disagree about what the same feature can do.
require_once '../../workflow/includes/engine.php';
$formActionDefs = WorkflowEngine::availableActions();
// GH #217. Only switched-on modules' actions are offered - except the ones this form
// already uses, so a form with an action on a switched-off module still opens, shows
// what it was, and saves. Mirrors workflow/editor.php.
try {
    $keepActions = [];
    $editId = (int)($_GET['id'] ?? 0);
    if ($editId > 0) {
        $own = $edConn->prepare('SELECT submission_actions FROM forms WHERE id = ?');
        $own->execute([$editId]);
        foreach ((json_decode((string)$own->fetchColumn(), true) ?: []) as $list) {
            if (is_array($list)) $keepActions = array_merge($keepActions, array_column($list, 'type'));
        }
    }
    $allActions = $formActionDefs;
    $formActionDefs = WorkflowEngine::withoutSwitchedOff($edConn, $formActionDefs, true);
    foreach ($keepActions as $k) {
        if (is_string($k) && isset($allActions[$k])) $formActionDefs[$k] = $allActions[$k];
    }
} catch (Throwable $e) { /* the full list - the engine still refuses a switched-off module */ }

// Values for every `lookup` argument, resolved once so the dropdowns work
// without a round trip. Mirrors workflow/editor.php's own export.
$formActionLookups = [];
foreach ($formActionDefs as $def) {
    foreach (($def['args'] ?? []) as $argSpec) {
        if (is_array($argSpec) && ($argSpec['type'] ?? '') === 'lookup' && !empty($argSpec['lookup'])) {
            $lk = $argSpec['lookup'];
            if (!isset($formActionLookups[$lk])) {
                $formActionLookups[$lk] = WorkflowEngine::availableActionLookup($lk) ?? [];
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('forms', t('forms.editor.page_title'))); ?></title>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php
    // Discussion #330: a CMDB lookup can be narrowed to one class. Names only - a form
    // builder may not have the CMDB module, and the name of a class is no secret.
    $cmdbClassList = [];
    try { $cmdbClassList = connectToDatabase()->query("SELECT id, name FROM cmdb_classes WHERE COALESCE(is_active, 1) = 1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $__e) { $cmdbClassList = []; }
    ?>
    <script>window.FORMS_CMDB_CLASSES = <?php echo json_encode(array_map(fn($c) => ['id' => (int)$c['id'], 'name' => $c['name']], $cmdbClassList), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <script src="<?php echo BASE_URL; ?>assets/js/i18n.js?v=4"></script>
    <script>window.GROUPS_HELP_URL = <?php echo json_encode(BASE_URL . 'tickets/help.php#groups-from-directory'); ?>;   // the (?) on Chosen people groups</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="<?php echo BASE_URL; ?>assets/js/tz.js?v=5"></script>
    <?php echo Money::scriptTag(); ?>
    <script src="<?php echo BASE_URL; ?>assets/js/money.js?v=1"></script>
    <!-- The builder did NOT load these, which is why it kept its own copy of the
         width list — a third hand-maintained list of the same six numbers. The
         preview now shares the walk with the filler and the portal. -->
    <script src="<?php echo BASE_URL; ?>assets/js/form-logic.js?v=15"></script>
    <script src="<?php echo BASE_URL; ?>assets/js/form-files.js?v=1"></script>
    <script src="<?php echo BASE_URL; ?>assets/js/form-render.js?v=3"></script>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/help-q.css?v=1">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/forms.css?v=<?= time() ?>">
    <!-- Blocks (notes) - shared with the filler and the portal. -->
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/form-shared.css?v=9">
    <style>
        /* Module accent (teal). */
        body { --accent: var(--forms-accent, #00897b); --accent-hover: var(--forms-accent-hover, #00695c); }

        /* The dedicated edit page doesn't use the sidebar/list layout
           of forms/index.php — it's a single full-width main panel
           laid out as a flex column so the sticky footer pins at the
           bottom and only .forms-main scrolls. */
        .forms-edit-page {
            display: flex;
            flex-direction: column;
            height: calc(100vh - 48px);
        }
        .forms-edit-page .forms-main {
            flex: 1;
            min-height: 0;
            overflow-y: auto;
        }

        /* Versions dropdown — opens below the Versions button in the
           top toolbar. Each row is a version in chain order with a
           "current" badge on the leaf. */
        .versions-wrap { position: relative; }
        .versions-dropdown {
            position: absolute;
            top: calc(100% + 6px);
            right: 0;
            min-width: 340px;
            max-width: 420px;
            max-height: 380px;
            overflow-y: auto;
            background: var(--surface, white);
            border: 1px solid var(--border, #e5e7eb);
            border-radius: var(--radius-md, 6px);
            box-shadow: 0 8px 24px var(--shadow, rgba(0,0,0,0.12));
            z-index: 100;
        }
        .versions-dropdown .vd-loading,
        .versions-dropdown .vd-empty {
            padding: var(--space-5, 20px) var(--space-4, 16px);
            text-align: center;
            color: var(--text-faint, #9ca3af);
            font-size: var(--font-size-md, 13px);
        }
        .versions-dropdown .vd-row {
            display: flex;
            flex-direction: column;
            gap: 2px;
            padding: 10px 14px;
            border-bottom: 1px solid var(--border-soft, #f3f4f6);
            cursor: pointer;
            text-decoration: none;
            color: inherit;
        }
        .versions-dropdown .vd-row:last-child { border-bottom: 0; }
        .versions-dropdown .vd-row:hover { background: var(--forms-accent-soft, #e0f2f1); }
        .versions-dropdown .vd-row.active { background: var(--forms-accent-soft, #e0f2f1); }
        .versions-dropdown .vd-row-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: var(--space-2, 8px);
        }
        .versions-dropdown .vd-row-title {
            font-weight: 600;
            color: var(--text, #111827);
            font-size: var(--font-size-md, 13px);
        }
        .versions-dropdown .vd-row-meta {
            font-size: var(--font-size-xs, 11px);
            color: var(--text-muted, #6b7280);
        }
        .versions-dropdown .vd-pill {
            display: inline-block;
            padding: 1px 7px;
            border-radius: var(--radius-xl, 10px);
            font-size: var(--font-size-xs, 11px);
            font-weight: 600;
            background: var(--forms-accent, #00897b);
            color: white;
        }
        .versions-dropdown .vd-pill.current {
            background: #16a34a;
        }

        /* Read-only banner under the toolbar for frozen versions. */
        .readonly-banner {
            margin: 0 0 var(--space-3, 12px) 0;
            padding: 10px 14px;
            background: var(--warning-bg, #fff7ed);
            border: 1px solid var(--warning-border, #fed7aa);
            border-radius: var(--radius-md, 6px);
            font-size: var(--font-size-md, 13px);
            color: var(--warning-text, #9a3412);
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .readonly-banner a {
            color: var(--warning-text, #9a3412);
            text-decoration: underline;
            font-weight: 600;
        }

        /* Sticky footer for the form-completion actions (Cancel + Save).
           Pinned via flex-shrink: 0 so the scrollbar inside .forms-main
           stops at this strip's top edge. */
        .editor-footer {
            flex-shrink: 0;
            display: flex;
            justify-content: flex-end;
            gap: 10px;
            padding: var(--space-3, 12px) 30px 19px;   /* +3px bottom for breathing room */
            border-top: 1px solid var(--border, #e0e0e0);
            background: var(--app-bg, #f5f7fa);
        }

        /* Properties drawer — right-side slide-out. Holds the version
           metadata (#434). Hidden off-screen by default, slides in
           when toggled via the Properties button in the top toolbar.
           Backdrop dims the rest of the screen and closes on click. */
        .properties-backdrop {
            position: fixed; inset: 0;
            background: rgba(0,0,0,0.25);
            opacity: 0; pointer-events: none;
            transition: opacity 0.18s;
            z-index: 2400;
        }
        .properties-backdrop.open { opacity: 1; pointer-events: auto; }
        .properties-drawer {
            position: fixed;
            /* top is set inline by openPropertiesDrawer() to the
               actual measured .header height — assuming a fixed value
               here would mean any header restyle (e.g. nav-btn font
               change) leaves the drawer overlapping the navbar.
               Sensible fallback of 62px in case JS fails. */
            top: 62px;
            right: 0; bottom: 0;
            width: 360px;
            max-width: 90vw;
            background: var(--surface, white);
            box-shadow: -4px 0 16px var(--shadow, rgba(0,0,0,0.08));
            transform: translateX(100%);
            transition: transform 0.22s ease;
            z-index: 2450;
            display: flex;
            flex-direction: column;
        }
        .properties-drawer.open { transform: translateX(0); }
        .properties-drawer-header {
            padding: 14px 18px;
            border-bottom: 1px solid var(--border-soft, #eee);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-shrink: 0;
        }
        .properties-drawer-header h3 {
            margin: 0; font-size: var(--font-size-xl, 16px); color: var(--text, #333);
        }
        .properties-close {
            background: none; border: none;
            font-size: var(--font-size-4xl, 24px); line-height: 1;
            color: var(--text-faint, #999); cursor: pointer; padding: 0 var(--space-1, 4px);
        }
        .properties-close:hover { color: var(--text, #333); }
        .properties-drawer-body {
            padding: 18px;
            overflow-y: auto;
            flex: 1;
        }
        .properties-empty {
            font-size: var(--font-size-md, 13px); color: var(--text-dim, #888); line-height: 1.6;
        }
        .properties-empty p { margin: 0; }

        /* Versioning metadata panel (#434). Lives in the drawer now;
           visible whenever the drawer is open and the form has been
           saved at least once. */
        .form-meta {
            padding: var(--space-1, 4px) 0;
            font-size: var(--font-size-md, 13px);
            color: var(--text-muted, #555);
            line-height: 1.7;
            display: grid;
            grid-template-columns: max-content 1fr;
            column-gap: 14px;
            row-gap: var(--space-1, 4px);
            margin: 0;
        }
        .form-meta dt { color: var(--text-dim, #888); font-weight: 500; margin: 0; }
        .form-meta dd { margin: 0; color: var(--text, #333); }
        .form-meta .form-meta-version {
            display: inline-block;
            padding: 2px 10px;
            border-radius: var(--radius-xl, 10px);
            background: var(--forms-accent, #00897b);
            color: white;
            font-weight: 600;
            font-size: var(--font-size-sm, 12px);
        }

        /* AI Assist — copied from forms/index.php so this page is
           self-contained and we don't have to chase css across files
           if we later modify the AI modal. */
        .btn-ai-assist {
            background: linear-gradient(135deg, #6366f1, #4f46e5);
            color: white;
        }
        .btn-ai-assist:hover { background: linear-gradient(135deg, #4f46e5, #4338ca); }

        .ai-modal-overlay {
            position: fixed; inset: 0; background: rgba(0,0,0,0.45);
            display: none; align-items: center; justify-content: center; z-index: 2500;
        }
        .ai-modal-overlay.active { display: flex; }
        .ai-modal {
            background: var(--surface, #fff); border-radius: var(--radius-lg, 8px); box-shadow: 0 10px 40px var(--shadow, rgba(0,0,0,0.2));
            width: 640px; max-width: calc(100vw - 40px); max-height: calc(100vh - 40px); overflow: hidden;
            display: flex; flex-direction: column;
        }
        .ai-modal-header {
            padding: var(--space-4, 16px) var(--space-5, 20px); border-bottom: 1px solid var(--border-soft, #eee);
            display: flex; justify-content: space-between; align-items: center;
        }
        .ai-modal-header h3 {
            margin: 0; font-size: var(--font-size-xl, 16px); color: var(--text, #333);
            display: flex; align-items: center; gap: var(--space-2, 8px);
        }
        .ai-sparkle {
            display: inline-block; font-size: var(--font-size-xl, 16px);
            background: linear-gradient(135deg, #6366f1, #ec4899);
            -webkit-background-clip: text; -webkit-text-fill-color: transparent;
            background-clip: text;
        }
        .ai-modal-close {
            background: none; border: none; font-size: var(--font-size-4xl, 24px); line-height: 1;
            color: var(--text-faint, #999); cursor: pointer; padding: 0;
        }
        .ai-modal-close:hover { color: var(--text, #333); }
        .ai-modal-body { padding: var(--space-5, 20px); overflow-y: auto; flex: 1; }
        .ai-modal-body label {
            display: block; margin-bottom: 6px; font-weight: 500;
            font-size: var(--font-size-md, 13px); color: var(--text, #333);
        }
        .ai-modal-body textarea {
            width: 100%; padding: 10px var(--space-3, 12px); border: 1px solid var(--border, #ddd); border-radius: 5px;
            font-size: var(--font-size-md, 13px); box-sizing: border-box; font-family: inherit;
            min-height: 110px; resize: vertical;
        }
        .ai-modal-body textarea:focus {
            outline: none; border-color: #6366f1; box-shadow: 0 0 0 2px rgba(99,102,241,0.12);
        }
        .ai-modal-body .ai-hint {
            color: var(--text-dim, #888); font-size: var(--font-size-sm, 12px); margin-top: 6px;
        }
        .ai-modal-body .ai-examples {
            font-size: var(--font-size-sm, 12px); color: var(--text-muted, #6b7280); margin-top: 14px;
        }
        .ai-modal-body .ai-examples strong { color: var(--text-muted, #4b5563); }
        .ai-modal-body .ai-examples ul { margin: 6px 0 0 0; padding-left: 18px; }
        .ai-modal-body .ai-examples li { margin-bottom: 3px; cursor: pointer; }
        .ai-modal-body .ai-examples li:hover { color: #4f46e5; text-decoration: underline; }

        .ai-progress {
            margin-top: var(--space-4, 16px); padding: 14px;
            background: var(--surface-2, #f8fafc); border: 1px solid var(--border, #e2e8f0); border-radius: var(--radius-md, 6px);
            font-size: var(--font-size-sm, 12px); color: var(--text-muted, #475569);
        }
        .ai-progress .ai-progress-status {
            display: flex; align-items: center; gap: var(--space-2, 8px); font-weight: 500; margin-bottom: var(--space-2, 8px);
        }
        .ai-progress .ai-spinner {
            width: 12px; height: 12px; border-radius: 50%;
            border: 2px solid #c7d2fe; border-top-color: #4f46e5;
            animation: ai-spin 0.8s linear infinite;
        }
        @keyframes ai-spin { to { transform: rotate(360deg); } }
        .ai-progress .ai-progress-counters {
            display: flex; gap: 14px; font-size: var(--font-size-xs, 11px); color: var(--text-muted, #6b7280); margin-bottom: var(--space-2, 8px);
        }
        .ai-progress .ai-progress-counters span strong { color: var(--text, #1f2937); }
        .ai-progress pre.ai-stream {
            margin: 0; max-height: 180px; overflow: auto;
            background: #0f172a; color: #cbd5e1; padding: 10px;
            border-radius: var(--radius-sm, 4px); font-size: var(--font-size-xs, 11px); line-height: 1.45;
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            white-space: pre-wrap; word-break: break-word;
        }
        .ai-progress.error {
            background: var(--danger-bg, #fef2f2); border-color: #fecaca; color: var(--danger-text, #991b1b);
        }

        .ai-modal-footer {
            padding: 14px var(--space-5, 20px); border-top: 1px solid var(--border-soft, #eee);
            display: flex; justify-content: flex-end; gap: var(--space-2, 8px);
        }
        .ai-modal-footer .btn:disabled { opacity: 0.5; cursor: not-allowed; }

        /* Proposal panel — shown after the AI streaming completes. Lists
           the proposed fields with a colour-coded badge per row
           (added / changed / unchanged / removed) so the user can see
           exactly what's about to happen before clicking Apply. */
        .ai-proposal {
            margin-top: 14px;
            padding: 14px;
            background: #f0f9ff;
            border: 1px solid #bae6fd;
            border-radius: var(--radius-md, 6px);
            font-size: var(--font-size-md, 13px);
            color: #0c4a6e;
        }
        .ai-proposal .ai-prop-head {
            font-size: var(--font-size-md, 13px);
            margin-bottom: 10px;
            color: #0c4a6e;
        }
        .ai-proposal .ai-prop-list {
            list-style: none;
            margin: 0 0 var(--space-3, 12px) 0;
            padding: 0;
            max-height: 220px;
            overflow-y: auto;
            background: var(--surface, white);
            border: 1px solid var(--border, #e2e8f0);
            border-radius: var(--radius-sm, 4px);
        }
        .ai-proposal .ai-prop-list li {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: var(--space-2, 8px) var(--space-3, 12px);
            border-bottom: 1px solid var(--border-soft, #f1f5f9);
            font-size: var(--font-size-md, 13px);
            color: var(--text, #1e293b);
        }
        .ai-proposal .ai-prop-list li:last-child { border-bottom: none; }
        .ai-proposal .ai-prop-badge {
            display: inline-block;
            padding: 1px var(--space-2, 8px);
            border-radius: var(--radius-xl, 10px);
            color: white;
            font-weight: 600;
            font-size: var(--font-size-xs, 11px);
            text-transform: uppercase;
            letter-spacing: 0.3px;
            flex-shrink: 0;
            min-width: 70px;
            text-align: center;
        }
        .ai-proposal .ai-prop-meta {
            color: var(--text-muted, #64748b);
            font-size: var(--font-size-xs, 11px);
            margin-left: auto;
        }
        .ai-proposal .ai-prop-note {
            font-size: var(--font-size-sm, 12px);
            color: var(--text-muted, #475569);
        }

        /* Sits with the Required toggle in the field header. Deliberately
           quiet: it is a layout detail, not a property of the question. */
        /* Same treatment as the width picker beside it - consistency over bespoke. */
        .field-labelpos-picker,
        .field-width-picker {
            display: inline-flex; align-items: center; gap: 6px;
            font-size: var(--font-size-sm, 12px); color: var(--text-muted, #666); white-space: nowrap;
        }
        .field-labelpos-picker select,
        .field-width-picker select {
            padding: 3px 6px; font-size: var(--font-size-sm, 12px); font-family: inherit;
            border: 1px solid var(--border, #ddd); border-radius: var(--radius-sm, 4px);
            background: var(--surface, #fff); color: var(--text, #333);
        }
        /* ── The Catalogue tab (GH #348): the card's settings, and the card beside them ── */
        .cc-intro { margin: 0 0 18px; font-size: var(--font-size-md, 13px); color: var(--text-muted, #666); }
        /* The same field look as the title and description above (.form-settings-card in forms.css). */
        #tabContentCatalogue .field-group { margin-bottom: 18px; }
        #tabContentCatalogue .field-group > label { display: block; font-size: var(--font-size-sm, 12px); font-weight: 600; color: var(--text-muted, #666);
            margin-bottom: 6px; text-transform: uppercase; letter-spacing: 0.3px; }
        #tabContentCatalogue input[type="text"], #tabContentCatalogue input[type="number"], #tabContentCatalogue select {
            padding: 10px var(--space-3, 12px); border: 1px solid var(--border, #ddd); border-radius: 5px; font-size: var(--font-size-lg, 14px); font-family: inherit;
            box-sizing: border-box; background: var(--surface, #fff); color: var(--text, #333); }
        #tabContentCatalogue input[type="text"] { width: 100%; }
        #tabContentCatalogue input:focus, #tabContentCatalogue select:focus { outline: none; border-color: var(--forms-accent, var(--accent, #0078d4)); }
        #tabContentCatalogue .cc-count { text-transform: none; letter-spacing: 0; }
        .cc-layout { display: grid; grid-template-columns: minmax(0, 1fr) 300px; gap: 28px; align-items: start; }
        .cc-side { position: sticky; top: 0; }
        .cc-side-label { font-size: var(--font-size-xs, 11px); text-transform: uppercase; letter-spacing: 0.05em; color: var(--text-faint, #999); margin-bottom: var(--space-2, 8px); }
        .cc-count { float: right; font-size: var(--font-size-xs, 11px); font-weight: 400; color: var(--text-faint, #999); }
        .cc-count.over { color: var(--danger, #c62828); }
        .cc-price-row { display: flex; gap: var(--space-2, 8px); align-items: center; flex-wrap: wrap; }
        .cc-price-row input { flex: 0 0 140px; width: 140px; }
        .cc-price-row select { flex: 0 0 auto; width: auto; }
        /* GH #348 slice 3: who an approved request's ticket goes to - label beside each picker. */
        .cc-route { display: grid; grid-template-columns: auto 1fr; gap: 6px 10px; align-items: center; }
        .cc-route label { font-weight: normal; margin: 0; }
        .cc-currency { font-size: var(--font-size-md, 13px); color: var(--text-muted, #666); margin-top: 6px; }
        .cc-currency button { background: none; border: none; padding: 0; color: var(--accent, #0078d4); cursor: pointer; font: inherit; text-decoration: underline; }
        .cc-currency select { margin-top: 6px; max-width: 100%; }
        .cc-hint { display: block; margin-top: 6px; font-size: var(--font-size-sm, 12px); color: var(--text-faint, #999); }
        /* The picture: one zone to click, drop a file on or paste into - 16:9, as the card draws it. */
        .cc-drop { position: relative; aspect-ratio: 16 / 9; max-width: 420px; border: 2px dashed var(--border, #d0d5da); border-radius: var(--radius-lg, 8px);
            display: flex; align-items: center; justify-content: center; text-align: center; padding: var(--space-3, 12px); box-sizing: border-box;
            font-size: var(--font-size-md, 13px); color: var(--text-muted, #666); cursor: pointer; overflow: hidden; background: var(--surface-2, #f7f8fa); }
        .cc-drop:hover, .cc-drop.dragover { border-color: var(--accent, #0078d4); color: var(--accent, #0078d4); }
        .cc-drop.is-off { cursor: not-allowed; opacity: 0.7; }
        .cc-drop img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
        .cc-drop.has-image { border-style: solid; padding: 0; }
        .cc-drop-remove { position: absolute; top: 8px; right: 8px; z-index: 1; padding: 5px 10px; border-radius: 5px; border: none;
            background: rgba(0,0,0,0.6); color: #fff; font-size: var(--font-size-sm, 12px); cursor: pointer; }
        .cc-note { margin: 0 0 var(--space-4, 16px); padding: 9px var(--space-3, 12px); border-radius: var(--radius-md, 6px); font-size: var(--font-size-md, 13px); background: var(--warning-bg, #fef3c7); color: var(--warning-text, #92400e); }
        .cc-card { background: var(--surface, #fff); border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-lg, 8px); overflow: hidden; }
        .cc-card-img { display: block; width: 100%; aspect-ratio: 16 / 9; object-fit: cover; }
        .cc-card-body { padding: 14px var(--space-4, 16px); }
        .cc-card-title { font-size: var(--font-size-xl, 16px); font-weight: 600; margin-bottom: var(--space-1, 4px); color: var(--text, #333); }
        .cc-card-desc { font-size: var(--font-size-md, 13px); color: var(--text-muted, #666); line-height: 1.45; }
        .cc-card-price { margin-top: 10px; font-size: var(--font-size-xl, 16px); font-weight: 600; color: var(--accent, #0078d4); }
        @media (max-width: 900px) { .cc-layout { grid-template-columns: 1fr; } .cc-side { position: static; } }
    </style>
    <!-- Mobile layer. Linked AFTER this page's inline <style> on purpose: the
         mobile rules must win on equal specificity, and a link placed above it
         would silently lose to the desktop block below (the load-order trap). -->
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/mobile.css?v=222">
</head>
<body>
    <?php include '../includes/header.php'; ?>

    <div class="forms-container forms-edit-page">
        <div class="forms-main">
            <!-- Top toolbar holds INSPECTION tools — AI Assist, Versions
                 dropdown, Save as new version, Properties. Regular
                 Save + Cancel sit in the sticky footer where the eye
                 naturally lands after finishing the form. -->
            <div class="editor-toolbar">
                <div style="display: flex; align-items: center; gap: var(--space-3, 12px);">
                    <h2 id="editorTitle"><?php echo htmlspecialchars(t('forms.editor.title_new')); ?></h2>
                    <!-- v-pill from #434 — quick at-a-glance version
                         indicator next to the title. Click to open the
                         full properties drawer. -->
                    <span id="versionPill" class="form-meta-version" style="display:none; cursor:pointer;" onclick="togglePropertiesDrawer()" title="<?php echo htmlspecialchars(t('forms.editor.open_properties')); ?>"></span>
                    <div class="unsaved-indicator" id="unsavedIndicator">
                        <span class="unsaved-dot"></span>
                        <?php echo htmlspecialchars(t('forms.editor.unsaved')); ?>
                    </div>
                </div>
                <div class="editor-toolbar-actions">
                    <button class="btn btn-ai-assist" onclick="openAiModal()" title="<?php echo htmlspecialchars(t('forms.editor.ai_assist_title')); ?>">
                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2l1.9 5.8L20 10l-5.8 1.9L12 18l-1.9-5.8L4 10l6.1-2.2z"></path><path d="M19 14l1 3 3 1-3 1-1 3-1-3-3-1 3-1z"></path><path d="M5 16l.6 1.8L7.5 18l-1.9.6L5 20l-.6-1.4L2.5 18l2-.2z"></path></svg>
                        <?php echo htmlspecialchars(t('forms.editor.ai_assist')); ?>
                    </button>
                    <!-- Versions dropdown — hidden for brand-new forms,
                         populated on first open via list_versions.php. -->
                    <div class="versions-wrap" id="versionsWrap" style="display:none;">
                        <button class="btn btn-secondary" id="versionsBtn" onclick="toggleVersionsDropdown(event)" title="<?php echo htmlspecialchars(t('forms.editor.versions_title')); ?>">
                            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 8v4l3 3"></path><circle cx="12" cy="12" r="10"></circle></svg>
                            <?php echo htmlspecialchars(t('forms.editor.versions')); ?> <span id="versionsBtnCount" style="opacity:0.7;"></span>
                        </button>
                        <div class="versions-dropdown" id="versionsDropdown" style="display:none;"></div>
                    </div>
                    <!-- Save as new version — only shown for the leaf
                         (current) version; hidden for frozen snapshots
                         (the read-only banner explains how to fork from
                         the current version instead). -->
                    <button class="btn btn-secondary" id="newVersionBtn" onclick="createNewVersion()" style="display:none;" title="<?php echo htmlspecialchars(t('forms.editor.new_version_title')); ?>">
                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path><polyline points="17 21 17 13 7 13 7 21"></polyline><polyline points="7 3 7 8 15 8"></polyline><line x1="12" y1="11" x2="12" y2="17"></line><line x1="9" y1="14" x2="15" y2="14"></line></svg>
                        <?php echo htmlspecialchars(t('forms.editor.new_version')); ?>
                    </button>
                    <button class="btn btn-secondary" id="propertiesBtn" onclick="togglePropertiesDrawer()" title="<?php echo htmlspecialchars(t('forms.editor.properties_title')); ?>">
                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="16" x2="12" y2="12"></line><line x1="12" y1="8" x2="12.01" y2="8"></line></svg>
                        <?php echo htmlspecialchars(t('forms.editor.properties')); ?>
                    </button>
                </div>
            </div>

            <!-- Read-only banner — shown when viewing a frozen (non-leaf)
                 version. Tells the user how to either edit the current
                 version or fork from it into a new one. -->
            <div class="readonly-banner" id="readonlyBanner" style="display:none;">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
                <span><?php echo t('forms.editor.readonly_banner'); ?></span>
            </div>

            <!-- Title & description. Versioning metadata moved to the
                 Properties drawer (slides in from the right via the
                 toolbar button) so the main editor stays uncluttered. -->
            <div class="form-settings-card">
                <div class="field-group">
                    <label><?php echo htmlspecialchars(t('forms.editor.form_title_label')); ?></label>
                    <input type="text" id="formTitle" placeholder="<?php echo htmlspecialchars(t('forms.editor.form_title_ph')); ?>">
                </div>
                <div class="field-group">
                    <label><?php echo htmlspecialchars(t('forms.editor.description_label')); ?></label>
                    <textarea id="formDesc" rows="2" placeholder="<?php echo htmlspecialchars(t('forms.editor.description_ph')); ?>"></textarea>
                </div>
            </div>

            <!-- Tabs: Fields | Preview -->
            <div class="form-tabs">
                <button class="form-tab active" onclick="switchFormTab('fields')" id="tabFields"><?php echo htmlspecialchars(t('forms.editor.tab_fields')); ?></button>
                <button class="form-tab" onclick="switchFormTab('preview')" id="tabPreview"><?php echo htmlspecialchars(t('forms.editor.tab_preview')); ?></button>
                <button class="form-tab" onclick="switchFormTab('actions')" id="tabActions"><?php echo htmlspecialchars(t('forms.actions.tab')); ?></button>
                <button class="form-tab" onclick="switchFormTab('catalogue')" id="tabCatalogue"><?php echo htmlspecialchars(t('forms.card.tab')); ?></button>
            </div>

            <!-- Fields tab -->
            <div class="form-tab-content active" id="tabContentFields">
                <div class="fields-header">
                    <h3><?php echo htmlspecialchars(t('forms.editor.fields_heading')); ?></h3>
                    <div class="add-field-btn">
                        <button class="btn btn-secondary" onclick="toggleAddMenu()" id="addFieldBtn">
                            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
                            <?php echo htmlspecialchars(t('forms.editor.add')); ?>
                        </button>
                        <div class="add-field-menu" id="addFieldMenu">
                            <button onclick="addField('text')"><span class="field-type-badge text">Abc</span> <?php echo htmlspecialchars(t('forms.fieldtypes.text')); ?></button>
                            <button onclick="addField('textarea')"><span class="field-type-badge textarea">Txt</span> <?php echo htmlspecialchars(t('forms.fieldtypes.textarea')); ?></button>
                            <button onclick="addField('email')"><span class="field-type-badge email">@</span> <?php echo htmlspecialchars(t('forms.fieldtypes.email')); ?></button>
                            <button onclick="addField('number')"><span class="field-type-badge number">123</span> <?php echo htmlspecialchars(t('forms.fieldtypes.number')); ?></button>
                            <button onclick="addField('dropdown')"><span class="field-type-badge dropdown">Sel</span> <?php echo htmlspecialchars(t('forms.fieldtypes.dropdown')); ?></button>
                            <button onclick="addField('radio')"><span class="field-type-badge radio">&#9673;</span> <?php echo htmlspecialchars(t('forms.fieldtypes.radio')); ?></button>
                            <button onclick="addField('checkbox')"><span class="field-type-badge checkbox">Chk</span> <?php echo htmlspecialchars(t('forms.fieldtypes.checkbox')); ?></button>
                            <button onclick="addField('checkboxes')"><span class="field-type-badge checkboxes">&#9745;</span> <?php echo htmlspecialchars(t('forms.fieldtypes.checkboxes')); ?></button>
                            <!-- ONE date field with a mode (date / time / date and time),
                                 not three types: field_type can't be changed after a field
                                 exists, so a wrong guess would mean retiring it. -->
                            <button onclick="addField('datetime')"><span class="field-type-badge datetime">&#128197;</span> <?php echo htmlspecialchars(t('forms.fieldtypes.datetime')); ?></button>
                            <!-- A heading rather than a question: it groups everything
                                 below it until the next one, and a condition on it
                                 hides that whole group at once. -->
                            <!-- Asks "which one?" against records we already hold —
                                 assets, CMDB objects, people. ONE type with a source in
                                 config, for the same reason the date field has a mode. -->
                            <button onclick="addField('lookup')"><span class="field-type-badge lookup">&#128269;</span> <?php echo htmlspecialchars(t('forms.fieldtypes.lookup')); ?></button>
                            <button onclick="addField('section')"><span class="field-type-badge section">&#9647;</span> <?php echo htmlspecialchars(t('forms.fieldtypes.section')); ?></button>
                            <!-- Standing text: an instruction, or a warning that has to
                                 be read before the next question is answered. Like a
                                 section it collects nothing, but it does NOT own the
                                 fields below it — it is just there to be read.
                                 Its appearance is a NAMED style, never a colour. -->
                            <button onclick="addField('note')"><span class="field-type-badge note">&#9432;</span> <?php echo htmlspecialchars(t('forms.fieldtypes.note')); ?></button>
                            <!-- A picture on the form: a logo, a diagram, a floor
                                 plan. Presentational like a note; the file itself
                                 goes through includes/uploads.php, which is the one
                                 place the upload rules live. SVG is not accepted. -->
                            <button onclick="addField('image')"><span class="field-type-badge image">&#128247;</span> <?php echo htmlspecialchars(t('forms.fieldtypes.image')); ?></button>
                            <!-- ⭐ THE LAST STEP OF THE TABLE QUESTION, added only
                                 once it could be defined, filled in AND read back
                                 out. It was deliberately absent from here through
                                 #1808 and #1826-#1828: a table you can define and
                                 fill but cannot read on a submission, a PDF or an
                                 export takes real answers from real people and
                                 then loses them. The button is what makes the
                                 feature exist, so it goes on last. -->
                            <button onclick="addField('grid')"><span class="field-type-badge grid">&#9638;</span> <?php echo htmlspecialchars(t('forms.fieldtypes.grid')); ?></button>
                            <!-- GH #160 Part D: a total worked out from other answers. -->
                            <button onclick="addField('calculated')"><span class="field-type-badge calculated">&#931;</span> <?php echo htmlspecialchars(t('forms.fieldtypes.calculated')); ?></button>
                            <!-- #625: files the person attaches - includes/form_files.php. -->
                            <button onclick="addField('file')"><span class="field-type-badge file">&#128206;</span> <?php echo htmlspecialchars(t('forms.fieldtypes.file')); ?></button>
                        </div>
                    </div>
                </div>
                <ul class="field-list" id="fieldList">
                    <li class="no-fields"><?php echo htmlspecialchars(t('forms.editor.no_fields')); ?></li>
                </ul>
            </div>

            <!-- Preview tab -->
            <div class="form-tab-content" id="tabContentPreview">
                <div id="previewContent">
                    <p class="preview-empty"><?php echo htmlspecialchars(t('forms.editor.preview_empty')); ?></p>
                </div>
            </div>

            <!-- The Catalogue tab (GH #348): how this item looks in the portal - a picture,
                 one line and a price - with the card beside it. Saved with the form. -->
            <div class="form-tab-content" id="tabContentCatalogue">
                <p class="cc-intro"><?php echo htmlspecialchars(t('forms.card.intro')); ?></p>
                <?php if (!$cardReady): ?>
                <p class="cc-note"><?php echo htmlspecialchars(t('forms.card.needs_verify')); ?></p>
                <?php else: ?>
                <p class="cc-note" id="cardPortalNote" style="display:none;"><?php echo htmlspecialchars(t('forms.card.not_portal_note')); ?></p>
                <div class="cc-layout">
                    <div>
                        <div class="field-group">
                            <label><?php echo htmlspecialchars(t('forms.card.picture_label')); ?></label>
                            <div class="cc-drop" id="cardDrop" tabindex="0" role="button" aria-label="<?php echo htmlspecialchars(t('forms.card.picture_drop')); ?>">
                                <span id="cardDropText"><?php echo htmlspecialchars(t('forms.card.picture_drop')); ?></span>
                                <img id="cardDropImg" alt="" style="display:none;">
                                <button type="button" class="cc-drop-remove" id="cardDropRemove" style="display:none;"><?php echo htmlspecialchars(t('forms.card.picture_remove')); ?></button>
                            </div>
                            <input type="file" id="cardPictureInput" accept="image/png,image/jpeg,image/gif,image/webp" style="display:none;">
                            <small class="cc-hint"><?php echo htmlspecialchars(t('forms.card.picture_hint')); ?></small>
                        </div>
                        <?php /* #628: the card's section of the portal catalogue, and its place there - shown once the categories load. */ ?>
                        <div class="field-group" id="cardCategoryGroup" style="display:none;">
                            <label for="cardCategory"><?php echo htmlspecialchars(t('forms.catcat.category')); ?></label>
                            <select id="cardCategory" onchange="markDirty()"></select>
                            <small class="cc-hint"><?php echo htmlspecialchars(t('forms.catcat.category_hint')); ?></small>
                        </div>
                        <div class="field-group" id="cardOrderGroup" style="display:none;">
                            <label for="cardOrder"><?php echo htmlspecialchars(t('forms.catcat.order')); ?></label>
                            <input type="number" id="cardOrder" min="-9999" max="9999" step="1" value="0" oninput="markDirty()" style="max-width: 120px;">
                            <small class="cc-hint"><?php echo htmlspecialchars(t('forms.catcat.order_hint')); ?></small>
                        </div>
                        <div class="field-group">
                            <label for="cardSummary"><?php echo htmlspecialchars(t('forms.card.summary_label')); ?> <span class="cc-count" id="cardSummaryCount"></span></label>
                            <input type="text" id="cardSummary" maxlength="255" placeholder="<?php echo htmlspecialchars(t('forms.card.summary_ph')); ?>">
                            <small class="cc-hint"><?php echo htmlspecialchars(t('forms.card.summary_hint')); ?></small>
                        </div>
                        <div class="field-group">
                            <label for="cardPrice"><?php echo htmlspecialchars(t('forms.card.price_label')); ?></label>
                            <div class="cc-price-row">
                                <input type="number" id="cardPrice" min="0" step="0.01" inputmode="decimal" placeholder="<?php echo htmlspecialchars(t('forms.card.price_ph')); ?>">
                                <select id="cardPeriod" aria-label="<?php echo htmlspecialchars(t('forms.card.period_label')); ?>">
                                    <option value="once"><?php echo htmlspecialchars(t('forms.card.period_once')); ?></option>
                                    <option value="month"><?php echo htmlspecialchars(t('forms.card.period_month')); ?></option>
                                </select>
                            </div>
                            <?php /* The install's currency unless somebody says otherwise -
                                     a long list nobody needs most of the time, behind a link. */ ?>
                            <div class="cc-currency">
                                <span id="cardCurrencyText"></span>
                                <button type="button" id="cardCurrencyChange"><?php echo htmlspecialchars(t('forms.card.currency_change')); ?></button>
                                <div><select id="cardCurrency" style="display:none;" aria-label="<?php echo htmlspecialchars(t('forms.card.currency_label')); ?>"></select></div>
                            </div>
                            <small class="cc-hint"><?php echo htmlspecialchars(t('forms.card.price_hint')); ?></small>
                        </div>
                        <?php if ($routingReady): ?>
                        <?php /* GH #348 slice 3: who the ticket an approval raises goes to. */ ?>
                        <div class="field-group">
                            <label><?php echo htmlspecialchars(t('forms.card.route_label')); ?></label>
                            <div class="cc-route">
                                <label for="cardRouteTeam"><?php echo htmlspecialchars(t('forms.card.route_team')); ?></label>
                                <select id="cardRouteTeam">
                                    <option value=""><?php echo htmlspecialchars(t('forms.card.route_nobody')); ?></option>
                                    <?php foreach ($routeTeams as $__r): ?><option value="<?php echo (int)$__r['id']; ?>"><?php echo htmlspecialchars($__r['name']); ?></option><?php endforeach; ?>
                                </select>
                                <label for="cardRouteAnalyst"><?php echo htmlspecialchars(t('forms.card.route_analyst')); ?></label>
                                <select id="cardRouteAnalyst">
                                    <option value=""><?php echo htmlspecialchars(t('forms.card.route_nobody')); ?></option>
                                    <?php foreach ($routeAnalysts as $__r): ?><option value="<?php echo (int)$__r['id']; ?>"><?php echo htmlspecialchars($__r['full_name']); ?></option><?php endforeach; ?>
                                </select>
                                <label for="cardRouteType"><?php echo htmlspecialchars(t('forms.card.route_type')); ?></label>
                                <select id="cardRouteType">
                                    <option value=""><?php echo htmlspecialchars(t('forms.card.route_type_rules')); ?></option>
                                    <?php foreach ($routeTypes as $__r): ?><option value="<?php echo (int)$__r['id']; ?>"><?php echo htmlspecialchars($__r['name'] . ($__r['company'] ? ' (' . $__r['company'] . ')' : '')); ?></option><?php endforeach; ?>
                                </select>
                            </div>
                            <small class="cc-hint"><?php echo htmlspecialchars(t('forms.card.route_hint')); ?></small>
                        </div>
                        <?php endif; ?>
                    </div>
                    <div class="cc-side">
                        <div class="cc-side-label"><?php echo htmlspecialchars(t('forms.card.preview')); ?></div>
                        <div class="cc-card">
                            <img class="cc-card-img" id="cardPreviewImg" alt="" style="display:none;">
                            <div class="cc-card-body">
                                <div class="cc-card-title" id="cardPreviewTitle"></div>
                                <div class="cc-card-desc" id="cardPreviewDesc"></div>
                                <div class="cc-card-price" id="cardPreviewPrice"></div>
                            </div>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
            </div>

            <!-- "What happens next" tab (#95). Three moments, each holding an
                 ordered list of actions. Rendered entirely by JS from
                 FA_ACTION_DEFS so this markup stays a shell. -->
            <div class="form-tab-content" id="tabContentActions">
                <p class="fa-intro"><?php echo htmlspecialchars(t('forms.actions.intro')); ?></p>

                <!-- Submitted. The heading changes when the form is gated,
                     because "when submitted" and "when submitted, BEFORE the
                     approver has seen it" are very different promises. -->
                <section class="fa-section" data-when="submitted">
                    <div class="fa-section-head">
                        <h3 id="faHeadSubmitted"><?php echo htmlspecialchars(t('forms.actions.when_submitted')); ?></h3>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="faAddAction('submitted')"><?php echo htmlspecialchars(t('forms.actions.add')); ?></button>
                    </div>
                    <p class="fa-note fa-gate-warning" id="faGateWarning" style="display:none;">
                        <?php echo htmlspecialchars(t('forms.actions.gate_warning')); ?>
                    </p>
                    <div class="fa-list" id="faListSubmitted"></div>
                </section>

                <!-- Approved / Rejected. Shown always, but marked inert when the
                     form has no approval gate — hiding them would leave no clue
                     the capability exists, and silently dropping configuration
                     when a gate is switched off is worse still. -->
                <section class="fa-section" data-when="approved">
                    <div class="fa-section-head">
                        <h3><?php echo htmlspecialchars(t('forms.actions.when_approved')); ?></h3>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="faAddAction('approved')"><?php echo htmlspecialchars(t('forms.actions.add')); ?></button>
                    </div>
                    <p class="fa-note fa-inert" style="display:none;"><?php echo htmlspecialchars(t('forms.actions.needs_gate')); ?></p>
                    <p class="fa-note fa-default-note" id="faApprovedDefault" style="display:none;"><?php echo htmlspecialchars(t('forms.actions.approved_default')); ?></p>
                    <?php /* GH #505: approval gives the requester an access service. */ ?>
                    <div class="fa-access" id="faAccessRow" style="display:none;">
                        <label for="faAccessService"><?php echo htmlspecialchars(t('forms.actions.access_label')); ?></label>
                        <select id="faAccessService">
                            <option value=""><?php echo htmlspecialchars(t('forms.actions.access_none')); ?></option>
                        </select>
                        <small class="fa-note" id="faAccessHint"></small>
                        <?php /* GH #572: who gets it - the requester, or the person chosen in a People question. */ ?>
                        <div class="fa-access-to" id="faAccessToRow" style="display:none;">
                            <label for="faAccessTo"><?php echo htmlspecialchars(t('forms.actions.access_to_label')); ?></label>
                            <select id="faAccessTo">
                                <option value=""><?php echo htmlspecialchars(t('forms.actions.access_to_requester')); ?></option>
                            </select>
                            <small class="fa-note" id="faAccessToHint"></small>
                        </div>
                    </div>
                    <div class="fa-list" id="faListApproved"></div>
                </section>

                <section class="fa-section" data-when="rejected">
                    <div class="fa-section-head">
                        <h3><?php echo htmlspecialchars(t('forms.actions.when_rejected')); ?></h3>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="faAddAction('rejected')"><?php echo htmlspecialchars(t('forms.actions.add')); ?></button>
                    </div>
                    <p class="fa-note fa-inert" style="display:none;"><?php echo htmlspecialchars(t('forms.actions.needs_gate')); ?></p>
                    <div class="fa-list" id="faListRejected"></div>
                </section>
            </div>
        </div>

        <!-- Sticky footer with the form-completion actions. .forms-edit-page
             is a flex column so this pins at the bottom; the scrollbar in
             .forms-main stops at the footer's top edge. -->
        <div class="editor-footer">
            <button class="btn btn-secondary" onclick="cancelEdit()"><?php echo htmlspecialchars(t('forms.editor.cancel')); ?></button>
            <button class="btn btn-primary save-btn" id="saveBtn" onclick="saveForm()">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path><polyline points="17 21 17 13 7 13 7 21"></polyline><polyline points="7 3 7 8 15 8"></polyline></svg>
                <?php echo htmlspecialchars(t('forms.editor.save')); ?>
            </button>
        </div>
    </div>

    <!-- Properties drawer (right-side slide-out). Hidden by default;
         toggled via the Properties button in the top toolbar. ESC and
         backdrop click close it. -->
    <div class="properties-backdrop" id="propertiesBackdrop" onclick="closePropertiesDrawer()"></div>
    <aside class="properties-drawer" id="propertiesDrawer" aria-hidden="true">
        <div class="properties-drawer-header">
            <h3><?php echo htmlspecialchars(t('forms.editor.properties_heading')); ?></h3>
            <button class="properties-close" onclick="closePropertiesDrawer()" title="<?php echo htmlspecialchars(t('forms.editor.close')); ?>" aria-label="<?php echo htmlspecialchars(t('forms.editor.close')); ?>">&times;</button>
        </div>
        <div class="properties-drawer-body">
            <!-- Populated by renderFormMeta() on load + after every save.
                 Shows a placeholder message until the form has been saved
                 at least once (and therefore has a version + author). -->
            <div id="propertiesEmpty" class="properties-empty">
                <p><?php echo htmlspecialchars(t('forms.editor.properties_unsaved')); ?></p>
            </div>
            <dl class="form-meta" id="formMeta" style="display:none;">
                <dt><?php echo htmlspecialchars(t('forms.editor.meta_version')); ?></dt>
                <dd><span class="form-meta-version" id="formMetaVersion">v1</span></dd>
                <dt><?php echo htmlspecialchars(t('forms.editor.meta_author')); ?></dt>
                <dd id="formMetaAuthor">&mdash;</dd>
                <dt><?php echo htmlspecialchars(t('forms.editor.meta_created')); ?></dt>
                <dd id="formMetaCreated">&mdash;</dd>
                <dt><?php echo htmlspecialchars(t('forms.editor.meta_modified')); ?></dt>
                <dd id="formMetaModified">&mdash;</dd>
                <dt><?php echo htmlspecialchars(t('forms.editor.meta_modified_by')); ?></dt>
                <dd id="formMetaModifiedBy">&mdash;</dd>
            </dl>
        </div>
    </aside>

    <!-- Toast notification -->
    <script>
        const API_BASE = '<?php echo BASE_URL; ?>api/forms/';
        // Resolve the form id from the URL once on load. Saved into a
        // mutable variable so a successful create can pick up the new id.
        let currentFormId = (() => {
            const v = new URLSearchParams(window.location.search).get('id');
            const n = v ? parseInt(v, 10) : NaN;
            return Number.isFinite(n) && n > 0 ? n : null;
        })();
        let fields = [];
        let isDirty = false;
        let logoAlignment = 'center';

        // ===== "What happens next" (#95) =====
        // The catalogue comes from the workflow engine so there is one source of
        // truth for what an action is and what it takes.
        window.FA_ACTION_DEFS    = <?php echo json_encode($formActionDefs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
        window.FA_ACTION_LOOKUPS = <?php echo json_encode($formActionLookups, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;

        // null means "never configured" and is NOT the same as []. The server
        // reads NULL as "keep behaving the way you always did" — including
        // raising a ticket on approval — so turning an untouched section into an
        // empty array on load would silently switch that off the next time
        // somebody pressed Save on an unrelated part of the form.
        let faActions = { submitted: null, approved: null, rejected: null };
        // Whether this form has an approval gate; drives the headings and which
        // sections can actually fire. Set from get_form.php on load.
        let faGated = false;

        // Client-side identity for a field, handed out on load and on add. Conditions
        // point at a _key rather than at an id or an index: an id doesn't exist yet for
        // a field added in this session, and an index changes the moment anything is
        // dragged. _key is never sent — buildRulesForSave() converts it at the last
        // moment into either the real field id or "idx:N".
        let nextFieldKey = 1;
        function newFieldKey() { return nextFieldKey++; }

        // Track which element initiated a drag — the drag handle on a
        // field row vs an option row — so dragstart on the wrong target
        // doesn't fire.
        let fieldDragAllowed = false;
        let optDragAllowed = false;
        document.addEventListener('mousedown', function(e) {
            fieldDragAllowed = !!e.target.closest('.field-drag');
            optDragAllowed = !!e.target.closest('.option-drag');
        });

        document.addEventListener('DOMContentLoaded', function() {
            loadSettings();

            if (currentFormId) {
                document.getElementById('editorTitle').textContent = window.t('forms.editor.title_edit');
                loadFormForEdit(currentFormId);
            } else {
                document.getElementById('editorTitle').textContent = window.t('forms.editor.title_new');
                accessLoad({ access_ready: true, access_recipient_ready: true });   // GH #505 / #572: a new item can give access too (the list says if it is ready)
                renderFields();
                updatePreview();
            }

            // Close the add-field popup on outside click
            document.addEventListener('click', function(e) {
                const menu = document.getElementById('addFieldMenu');
                if (menu && !e.target.closest('.add-field-btn')) {
                    menu.classList.remove('open');
                }
            });

            document.getElementById('formTitle').addEventListener('input', function() {
                markDirty(); updatePreview(); cardRender();
            });
            document.getElementById('formDesc').addEventListener('input', function() {
                markDirty(); updatePreview(); cardRender();
            });
            cardWire();   // GH #348

            // Warn before navigating away with unsaved work
            window.addEventListener('beforeunload', function(e) {
                if (isDirty) { e.preventDefault(); e.returnValue = ''; }
            });
        });

        // ===== Dirty state =====
        function markDirty() {
            if (isDirty) return;
            isDirty = true;
            document.getElementById('unsavedIndicator').classList.add('visible');
            document.getElementById('saveBtn').classList.add('has-changes');
        }
        function clearDirty() {
            isDirty = false;
            document.getElementById('unsavedIndicator').classList.remove('visible');
            document.getElementById('saveBtn').classList.remove('has-changes');
        }

        // ===== Load & versioning metadata =====
        async function loadFormForEdit(id) {
            try {
                const res = await fetch(API_BASE + 'get_form.php?id=' + id);
                const data = await res.json();
                if (!data.success) {
                    showToast(data.error || window.t('forms.toast.form_not_found'), 'error');
                    return;
                }
                document.getElementById('formTitle').value = data.form.title;
                document.getElementById('formDesc').value = data.form.description || '';
                // `id` is carried through the whole edit and sent back on save. It is
                // what keeps each answer attached to the question it was given for:
                // without it the server can only match fields by position, so dragging
                // one silently re-pointed every historical submission.
                fields = data.form.fields.map(f => ({
                    id: f.id ? parseInt(f.id, 10) : null,
                    _key: newFieldKey(),
                    field_type: f.field_type,
                    label: f.label,
                    options: f.options ? JSON.parse(f.options) : [],
                    is_required: f.is_required == 1,
                    config: f.config ? (typeof f.config === 'string' ? JSON.parse(f.config) : f.config) : null
                }));
                // Stored conditions reference field IDs; the builder works in _key.
                rehydrateRuleRefs(fields);
                rehydrateCalcRefs(fields);   // GH #160 Part D: and so do a total's lines
                if (fields.some(f => f.field_type === 'calculated')) ensureCalcItems();

                // #95. A section absent from the stored object stays null —
                // "never configured" — rather than becoming an empty list, which
                // would be a different instruction entirely.
                // The server's one rule (GH #160): a person, a team, or steps / a chain.
                faGated = data.form.is_gated !== undefined ? !!data.form.is_gated : !!(data.form.requires_approval && data.form.approver_id);
                faRequiresApproval = !!data.form.requires_approval;   // GH #505: the Give access to hint
                const stored = data.form.submission_actions || {};
                FA_WHENS.forEach(w => {
                    faActions[w] = Array.isArray(stored[w]) ? stored[w] : null;
                });
                faRenderAll();

                renderFields();
                updatePreview();
                renderFormMeta(data.form);
                cardLoad(data.form.catalogue);   // GH #348
            } catch (e) {
                showToast(window.t('forms.toast.load_failed', { message: e.message }), 'error');
            }
        }

        // Versioning state (#442). currentForm holds the most recent
        // get_form.php response so we know whether to enable Save (only
        // when is_leaf is true) and which versions chain to show.
        let currentForm = null;

        // Populate the Properties drawer's version metadata section.
        // Called after a successful load + after a save (so the new
        // version_number / modified_by show up immediately). Also
        // updates the toolbar v-pill + Versions dropdown count.
        function renderFormMeta(form) {
            currentForm = form || null;
            const meta  = document.getElementById('formMeta');
            const empty = document.getElementById('propertiesEmpty');
            const pill  = document.getElementById('versionPill');
            const wrap  = document.getElementById('versionsWrap');
            const newBtn = document.getElementById('newVersionBtn');
            const banner = document.getElementById('readonlyBanner');
            const saveBtn = document.getElementById('saveBtn');

            if (!form || !form.id) {
                if (meta)   meta.style.display = 'none';
                if (empty)  empty.style.display = '';
                if (pill)   pill.style.display = 'none';
                if (wrap)   wrap.style.display = 'none';
                if (newBtn) newBtn.style.display = 'none';
                if (banner) banner.style.display = 'none';
                if (saveBtn) { saveBtn.disabled = false; saveBtn.title = ''; }
                return;
            }
            // created_date / modified_date are server-stamped UTC (kind 1):
            // parse as UTC, show in the analyst's zone.
            const fmt = (s) => {
                if (!s) return '—';
                const d = parseUTCDate(s);
                if (!d || isNaN(d.getTime())) return s;
                return fmtDateTime(d);
            };
            const vLabel = 'v' + (form.version_number || 1);
            document.getElementById('formMetaVersion').textContent    = vLabel;
            document.getElementById('formMetaAuthor').textContent     = form.created_by_name || '—';
            document.getElementById('formMetaCreated').textContent    = fmt(form.created_date);
            document.getElementById('formMetaModified').textContent   = fmt(form.modified_date);
            document.getElementById('formMetaModifiedBy').textContent = form.modified_by_name || '—';
            if (meta)  meta.style.display = '';
            if (empty) empty.style.display = 'none';

            // Toolbar v-pill + read-only state vs leaf
            if (pill) { pill.textContent = vLabel; pill.style.display = ''; }
            if (wrap) wrap.style.display = '';

            const isLeaf = form.is_leaf !== false;
            if (newBtn) newBtn.style.display = isLeaf ? '' : 'none';
            if (banner) banner.style.display = isLeaf ? 'none' : '';
            if (saveBtn) {
                saveBtn.disabled = !isLeaf;
                saveBtn.title = isLeaf ? '' : window.t('forms.editor.readonly_save_title');
            }

            // Refresh the version dropdown's cached count + (if open)
            // its rows. Loaded lazily — the API call only fires when
            // the dropdown is opened OR after a chain-mutating action.
            cachedVersions = null;
            const dd = document.getElementById('versionsDropdown');
            if (dd && dd.style.display !== 'none') loadVersions();
        }

        // ===== Versions dropdown =====
        // Cached so flicking it open + closed doesn't re-fetch each
        // time. Invalidated by renderFormMeta() after any chain change.
        let cachedVersions = null;

        function toggleVersionsDropdown(e) {
            if (e) e.stopPropagation();
            const dd = document.getElementById('versionsDropdown');
            if (!dd) return;
            const willOpen = dd.style.display === 'none';
            dd.style.display = willOpen ? 'block' : 'none';
            if (willOpen) loadVersions();
        }

        // Close the dropdown if you click outside it.
        document.addEventListener('click', function(e) {
            const wrap = document.getElementById('versionsWrap');
            if (wrap && !wrap.contains(e.target)) {
                const dd = document.getElementById('versionsDropdown');
                if (dd) dd.style.display = 'none';
            }
        });

        async function loadVersions() {
            const dd = document.getElementById('versionsDropdown');
            if (!dd) return;
            if (!currentFormId) { dd.innerHTML = '<div class="vd-empty">' + esc(window.t('forms.versions.save_first_history')) + '</div>'; return; }
            if (cachedVersions) {
                renderVersionsList(cachedVersions);
                return;
            }
            dd.innerHTML = '<div class="vd-loading">' + esc(window.t('forms.versions.loading')) + '</div>';
            try {
                const res = await fetch(API_BASE + 'list_versions.php?id=' + currentFormId);
                const data = await res.json();
                if (!data.success) throw new Error(data.error || window.t('forms.versions.failed'));
                cachedVersions = data.versions || [];
                // Update the count next to the toolbar Versions button
                const countEl = document.getElementById('versionsBtnCount');
                if (countEl) countEl.textContent = '(' + cachedVersions.length + ')';
                renderVersionsList(cachedVersions);
            } catch (e) {
                dd.innerHTML = '<div class="vd-empty">' + escHtml(window.t('forms.versions.load_failed', { message: e.message })) + '</div>';
            }
        }

        function renderVersionsList(versions) {
            const dd = document.getElementById('versionsDropdown');
            if (!dd) return;
            if (!versions.length) { dd.innerHTML = '<div class="vd-empty">' + esc(window.t('forms.versions.none')) + '</div>'; return; }
            // modified_date is server-stamped UTC (kind 1): parse as UTC,
            // show in the analyst's zone.
            const fmt = (s) => {
                if (!s) return '';
                const d = parseUTCDate(s);
                if (!d || isNaN(d.getTime())) return s;
                return fmtDateTime(d);
            };
            // Most recent first reads more naturally in a dropdown
            // (you'd expect "current" + recent forks at the top).
            const sorted = versions.slice().sort((a, b) => b.version_number - a.version_number);
            dd.innerHTML = sorted.map(v => {
                const isActive = v.id === currentFormId;
                const pillClass = v.is_current ? 'vd-pill current' : 'vd-pill';
                const pillText  = v.is_current ? window.t('forms.versions.current') : ('v' + v.version_number);
                return `<a href="?id=${v.id}" class="vd-row ${isActive ? 'active' : ''}">
                    <div class="vd-row-top">
                        <span class="vd-row-title">v${v.version_number} &middot; ${escHtml(v.title || window.t('forms.versions.untitled'))}</span>
                        <span class="${pillClass}">${escHtml(pillText)}</span>
                    </div>
                    <div class="vd-row-meta">
                        ${escHtml(window.t('forms.versions.edited_by', { name: v.modified_by_name || window.t('forms.versions.unknown'), date: fmt(v.modified_date) }))}
                    </div>
                </a>`;
            }).join('');
        }

        // Jump to the leaf (current) version from the read-only banner link.
        function jumpToCurrentVersion(e) {
            if (e) e.preventDefault();
            (async () => {
                if (!cachedVersions) await loadVersions();
                const cur = (cachedVersions || []).find(v => v.is_current);
                if (cur) window.location.href = '?id=' + cur.id;
            })();
        }

        // ===== Save as new version =====
        async function createNewVersion() {
            if (!currentFormId) {
                showToast(window.t('forms.toast.save_first'), 'error');
                return;
            }
            if (isDirty) {
                const proceed = await showConfirm({
                    title: window.t('forms.newversion.unsaved_title'),
                    message: window.t('forms.newversion.unsaved_message'),
                    okLabel: window.t('forms.newversion.unsaved_ok'),
                    okClass: 'primary'
                });
                if (!proceed) return;
            }
            // If the user has unsaved changes, persist them first so
            // the new version snapshot reflects what they see.
            if (isDirty) {
                const ok = await saveForm();
                if (!ok) return;
            }
            if (!(await showConfirm({ title: window.t('forms.newversion.confirm_title'), message: window.t('forms.newversion.confirm_message'), okLabel: window.t('forms.newversion.confirm_ok'), okClass: 'primary' }))) return;
            try {
                const res = await fetch(API_BASE + 'create_version.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ parent_form_id: currentFormId })
                });
                const data = await res.json();
                if (!data.success) {
                    showToast(data.error || window.t('forms.toast.version_failed'), 'error');
                    return;
                }
                showToast(window.t('forms.toast.version_created', { n: data.version_number }));
                // Jump to the new version
                window.location.href = '?id=' + data.id;
            } catch (e) {
                showToast(window.t('forms.toast.version_failed'), 'error');
            }
        }

        // Properties drawer — slide-in from the right with the form's
        // version metadata. Toggled by the Properties button in the
        // top toolbar. Closed by the X, the backdrop, or ESC.
        function togglePropertiesDrawer() {
            const drawer   = document.getElementById('propertiesDrawer');
            const backdrop = document.getElementById('propertiesBackdrop');
            const open = drawer.classList.contains('open');
            if (open) closePropertiesDrawer();
            else openPropertiesDrawer();
        }
        function openPropertiesDrawer() {
            const drawer = document.getElementById('propertiesDrawer');
            // Measure the global header so the drawer always tucks
            // under it, regardless of how tall the navbar actually
            // renders (it's ~60px today but I'd rather not bake that
            // in — see #415 for the same trap we hit on morning-checks).
            const header = document.querySelector('.header');
            if (header) drawer.style.top = header.offsetHeight + 'px';
            drawer.classList.add('open');
            document.getElementById('propertiesBackdrop').classList.add('open');
            drawer.setAttribute('aria-hidden', 'false');
        }
        function closePropertiesDrawer() {
            document.getElementById('propertiesDrawer').classList.remove('open');
            document.getElementById('propertiesBackdrop').classList.remove('open');
            document.getElementById('propertiesDrawer').setAttribute('aria-hidden', 'true');
        }
        // ESC closes the drawer (but only if it's open and no other
        // modal owns the keypress — the AI modal handles its own).
        document.addEventListener('keydown', function(e) {
            if (e.key !== 'Escape') return;
            if (document.getElementById('aiModal').classList.contains('active')) return;
            if (document.getElementById('propertiesDrawer').classList.contains('open')) {
                closePropertiesDrawer();
            }
        });

        // ===== Cancel / back =====
        async function cancelEdit() {
            if (isDirty) {
                const ok = await showConfirm({
                    title: window.t('forms.cancel.title'),
                    message: window.t('forms.cancel.message'),
                    okLabel: window.t('forms.cancel.ok'),
                    okClass: 'danger'
                });
                if (!ok) return;
            }
            isDirty = false;   // skip the beforeunload warning
            window.location.href = '<?php echo BASE_URL; ?>forms/';
        }

        // ===== Tabs =====
        function switchFormTab(tab) {
            document.getElementById('tabFields').classList.toggle('active', tab === 'fields');
            document.getElementById('tabPreview').classList.toggle('active', tab === 'preview');
            document.getElementById('tabActions').classList.toggle('active', tab === 'actions');
            document.getElementById('tabCatalogue').classList.toggle('active', tab === 'catalogue');
            document.getElementById('tabContentCatalogue').classList.toggle('active', tab === 'catalogue');
            document.getElementById('tabContentFields').classList.toggle('active', tab === 'fields');
            document.getElementById('tabContentPreview').classList.toggle('active', tab === 'preview');
            document.getElementById('tabContentActions').classList.toggle('active', tab === 'actions');
            if (tab === 'preview') updatePreview();
            if (tab === 'actions') faRenderAll();
            if (tab === 'catalogue') cardRender();
        }

        // ===== The Catalogue tab (GH #348) =====
        // The card is part of the form: loaded with it, saved by the same Save. Only
        // the picture is stored at once (it needs the form's id, as an image block's does).
        const CARD_READY = <?php echo $cardReady ? 'true' : 'false'; ?>;
        const ROUTING_READY = <?php echo $routingReady ? 'true' : 'false'; ?>;   // GH #348 slice 3
        // Sent on Save only once known - a new form, or a card that loaded - so a failed
        // load can never save an empty card over the real one.
        let cardLoaded = !currentFormId;
        let cardCurrency = '';        // '' = the install's, read when the item is requested
        let cardImagePath = null;     // the stored picture, or null for none
        let cardImageSrc = '';        // what the tab and the preview draw

        // #628: the portal catalogue category - sent with Save only once it loaded (null = untouched).
        let cardCategoriesReady = false;
        function cardCategoryLoad(c) {
            cardCategoriesReady = !!c.categories_ready;
            document.getElementById('cardCategoryGroup').style.display = cardCategoriesReady ? '' : 'none';
            document.getElementById('cardOrderGroup').style.display = cardCategoriesReady ? '' : 'none';
            if (!cardCategoriesReady) return;
            const sel = document.getElementById('cardCategory');
            const cur = c.category_id ? String(c.category_id) : '';
            sel.innerHTML = '<option value="">' + faEsc(window.t('forms.catcat.category_none')) + '</option>'
                + (c.categories || []).filter(x => x.is_active || String(x.id) === cur)
                    .map(x => '<option value="' + faEsc(x.id) + '"' + (String(x.id) === cur ? ' selected' : '') + '>' + faEsc(x.name) + '</option>').join('');
            document.getElementById('cardOrder').value = String(c.sort_order || 0);
        }

        function cardLoad(c) {
            if (!CARD_READY) return;
            c = c || {};
            cardCategoryLoad(c);   // #628
            document.getElementById('cardSummary').value = c.summary || '';
            document.getElementById('cardPrice').value = (c.price !== null && c.price !== undefined) ? c.price : '';
            document.getElementById('cardPeriod').value = c.period === 'month' ? 'month' : 'once';
            cardCurrency = c.currency || '';
            document.getElementById('cardCurrency').style.display = 'none';
            cardImagePath = c.image_path || null;
            cardImageSrc = cardImagePath ? API_BASE + 'card_image.php?form=' + encodeURIComponent(currentFormId) + '&t=' + Date.now() : '';
            document.getElementById('cardPortalNote').style.display = c.is_portal_visible ? 'none' : '';
            accessLoad(c);   // GH #505
            if (ROUTING_READY) {
                // A team or analyst made inactive since is not in the list: it shows as "Nobody"
                // and is dropped when the ticket is raised anyway (catalogueRoutingOverrides()).
                const pick = (id, v) => { const sel = document.getElementById(id); sel.value = v ? String(v) : ''; if (sel.value !== (v ? String(v) : '')) sel.value = ''; };
                pick('cardRouteTeam', c.ticket_team_id);
                pick('cardRouteAnalyst', c.ticket_analyst_id);
                pick('cardRouteType', c.ticket_type_id);
            }
            cardLoaded = true;
            cardRender();
        }

        function cardPriceLabel() {
            const raw = document.getElementById('cardPrice').value.trim();
            if (raw === '' || isNaN(Number(raw))) return '';
            if (Number(raw) === 0) return window.t('common.catalogue_price.free');
            const amount = Money.format(Number(raw), cardCurrency || Money.def());
            return document.getElementById('cardPeriod').value === 'month' ? window.t('common.catalogue_price.month', { price: amount }) : amount;
        }

        // The tab and the card beside it, from what is on screen now.
        function cardRender() {
            if (!CARD_READY) return;
            const summary = document.getElementById('cardSummary').value;
            const count = document.getElementById('cardSummaryCount');
            count.textContent = window.t('forms.card.summary_count', { n: summary.length });
            count.classList.toggle('over', summary.length >= 255);
            const code = cardCurrency || Money.def();
            document.getElementById('cardCurrencyText').textContent = window.t('forms.card.currency_is', { code: code + ' - ' + Money.name(code) });

            const drop = document.getElementById('cardDrop');
            drop.classList.toggle('has-image', !!cardImageSrc);
            drop.classList.toggle('is-off', !currentFormId);
            document.getElementById('cardDropText').textContent = window.t(currentFormId ? 'forms.card.picture_drop' : 'forms.card.picture_save_first');
            document.getElementById('cardDropText').style.display = cardImageSrc ? 'none' : '';
            const img = document.getElementById('cardDropImg');
            img.style.display = cardImageSrc ? '' : 'none';
            if (cardImageSrc) img.src = cardImageSrc; else img.removeAttribute('src');
            document.getElementById('cardDropRemove').style.display = cardImageSrc ? '' : 'none';

            // The card as the portal draws it: the one line, or the description when there is none.
            document.getElementById('cardPreviewTitle').textContent = document.getElementById('formTitle').value.trim() || window.t('forms.card.preview_untitled');
            document.getElementById('cardPreviewDesc').textContent = summary.trim() || document.getElementById('formDesc').value.trim();
            document.getElementById('cardPreviewPrice').textContent = cardPriceLabel();
            const pimg = document.getElementById('cardPreviewImg');
            pimg.style.display = cardImageSrc ? '' : 'none';
            if (cardImageSrc) pimg.src = cardImageSrc; else pimg.removeAttribute('src');
        }

        // Stored at once (upload_image.php, the image-block rules); on the item at Save.
        async function cardUpload(file) {
            if (!file || !CARD_READY) return;
            if (!currentFormId) { showToast(window.t('forms.card.picture_save_first'), 'error'); return; }
            if (!/^image\//.test(file.type || '')) { showToast(window.t('forms.card.picture_not_image'), 'error'); return; }
            const body = new FormData();
            body.append('form_id', currentFormId);
            body.append('image', file, file.name || 'picture.png');
            const drop = document.getElementById('cardDrop');
            drop.classList.add('is-off');
            try {
                const res = await fetch(API_BASE + 'upload_image.php', { method: 'POST', body });
                const data = await res.json();
                if (!data.success) { showToast(data.error || window.t('forms.card.picture_failed'), 'error'); return; }
                cardImagePath = data.image.path;
                cardImageSrc = URL.createObjectURL(file);
                markDirty();
            } catch (e) {
                showToast(window.t('forms.card.picture_failed'), 'error');
            } finally {
                drop.classList.remove('is-off');
                cardRender();
            }
        }

        // What Save sends - null when the card is not to be touched.
        function cardPayload() {
            if (!CARD_READY || !cardLoaded) return null;
            return {
                catalogue_summary: document.getElementById('cardSummary').value.trim(),
                catalogue_price: document.getElementById('cardPrice').value.trim(),
                catalogue_currency: cardCurrency,
                catalogue_price_period: document.getElementById('cardPeriod').value,
                catalogue_image_path: cardImagePath || '',
                ...(accessReady ? { access_service_id: document.getElementById('faAccessService').value || null } : {}),   // GH #505
                ...(accessToReady ? { access_recipient_question: document.getElementById('faAccessTo').value } : {}),   // GH #572
                ...(cardCategoriesReady ? {   // #628
                    catalogue_category_id: document.getElementById('cardCategory').value,
                    catalogue_sort_order: parseInt(document.getElementById('cardOrder').value || '0', 10) || 0,
                } : {}),
                ...(ROUTING_READY ? {
                    catalogue_ticket_team_id: document.getElementById('cardRouteTeam').value,
                    catalogue_ticket_analyst_id: document.getElementById('cardRouteAnalyst').value,
                    catalogue_ticket_type_id: document.getElementById('cardRouteType').value,
                } : {}),
            };
        }

        // GH #505: "Give access to" in When approved - the access services from Forms ->
        // Settings -> Access services. Sent with Save only once the item and the list loaded.
        let accessReady = false;
        let faRequiresApproval = false;
        let accessWanted = null;
        let accessServices = [];   // the options list, for each service's "Give it without approval"
        // GH #572: "To" - '' = the requester, else the LABEL of a People question (a lookup
        // whose source is People). Labels, like a step's cost-centre question: field ids
        // change with every version. Refilled from the questions on screen each time it opens.
        let accessToReady = false;
        let accessToWanted = '';
        function accessToFill() {
            const sel = document.getElementById('faAccessTo');
            const keep = sel.value || accessToWanted;
            const labels = (fields || []).filter(f => f.field_type === 'lookup' && f.config && f.config.lookup_source === 'user' && String(f.label || '').trim())
                .map(f => String(f.label).trim()).filter((l, i, all) => all.indexOf(l) === i);
            // A question named before but no longer on the form stays visible, so it is not lost silently.
            if (keep && labels.indexOf(keep) === -1) labels.push(keep);
            sel.innerHTML = '<option value="">' + escHtml(window.t('forms.actions.access_to_requester')) + '</option>'
                + labels.map(l => '<option value="' + escHtml(l) + '">' + escHtml(window.t('forms.actions.access_to_question', { q: l })) + '</option>').join('');
            sel.value = keep || '';
            document.getElementById('faAccessToHint').textContent = window.t(sel.value ? 'forms.actions.access_to_hint'
                : labels.length ? 'forms.actions.access_to_hint_requester' : 'forms.actions.access_to_hint_none');
        }
        function accessToShow() {
            if (!accessToReady) return;
            document.getElementById('faAccessToRow').style.display = document.getElementById('faAccessService').value ? '' : 'none';
        }
        async function accessLoad(c) {
            const row = document.getElementById('faAccessRow');
            if (!row || !c || !c.access_ready) return;
            accessWanted = c.access_service_id || null;
            if (c.access_recipient_ready) {
                accessToWanted = c.access_recipient_question || '';
                accessToReady = true;
                accessToFill();
                const to = document.getElementById('faAccessTo');
                to.addEventListener('focus', accessToFill);
                to.addEventListener('mousedown', accessToFill);
                to.addEventListener('change', () => { accessToWanted = to.value; markDirty(); accessToFill(); accessHint(); });
            }
            try {
                const d = await (await fetch(API_BASE + 'access_services.php?action=options')).json();
                if (!d.success || !d.ready) return;
                accessServices = d.services || [];
                const sel = document.getElementById('faAccessService');
                sel.innerHTML = '<option value="">' + escHtml(window.t('forms.actions.access_none')) + '</option>'
                    + d.services.filter(s => s.is_active || s.id === accessWanted)
                        .map(s => '<option value="' + s.id + '">' + escHtml(s.name + (s.company_name && d.services.some(o => o.company_name !== s.company_name) ? ' (' + s.company_name + ')' : '')) + '</option>').join('');
                sel.value = accessWanted ? String(accessWanted) : '';
                row.style.display = '';
                accessReady = true;
                accessHint();
                accessToShow();
                sel.addEventListener('change', () => { markDirty(); accessHint(); accessToShow(); });
            } catch (e) { /* the row stays hidden - nothing is sent, nothing is lost */ }
        }
        function accessHint() {
            const v = document.getElementById('faAccessService').value;
            const toQ = accessToReady ? document.getElementById('faAccessTo').value : '';
            document.getElementById('faAccessHint').textContent = !v ? window.t('forms.actions.access_hint_none')
                : (faGated && toQ) ? window.t('forms.actions.access_hint_for', { q: toQ })   // GH #572
                : window.t(faGated ? 'forms.actions.access_hint'
                    : faRequiresApproval ? 'forms.actions.access_hint_no_approver'
                    : (accessServices.find(s => String(s.id) === String(v)) || {}).grant_without_approval ? 'forms.actions.access_hint_at_once'
                    : 'forms.actions.access_hint_ungated');
        }

        function cardWire() {
            if (!CARD_READY) return;
            ['cardSummary', 'cardPrice'].forEach(id => document.getElementById(id).addEventListener('input', () => { markDirty(); cardRender(); }));
            document.getElementById('cardPeriod').addEventListener('change', () => { markDirty(); cardRender(); });
            if (ROUTING_READY) ['cardRouteTeam', 'cardRouteAnalyst', 'cardRouteType'].forEach(id => document.getElementById(id).addEventListener('change', markDirty));
            document.getElementById('cardCurrencyChange').addEventListener('click', () => {
                const sel = document.getElementById('cardCurrency');
                Money.fill(sel, cardCurrency || Money.def());
                sel.style.display = '';
                sel.focus();
            });
            document.getElementById('cardCurrency').addEventListener('change', e => {
                cardCurrency = e.target.value === Money.def() && !cardCurrency ? '' : e.target.value;
                markDirty(); cardRender();
            });
            const drop = document.getElementById('cardDrop');
            const input = document.getElementById('cardPictureInput');
            const choose = () => { if (currentFormId) input.click(); };
            drop.addEventListener('click', choose);
            drop.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); choose(); } });
            input.addEventListener('change', () => { cardUpload(input.files && input.files[0]); input.value = ''; });
            drop.addEventListener('dragover', e => { e.preventDefault(); drop.classList.add('dragover'); });
            drop.addEventListener('dragleave', () => drop.classList.remove('dragover'));
            drop.addEventListener('drop', e => {
                e.preventDefault();
                drop.classList.remove('dragover');
                cardUpload(e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0]);
            });
            document.getElementById('cardDropRemove').addEventListener('click', e => {
                e.stopPropagation();
                cardImagePath = null; cardImageSrc = '';
                markDirty(); cardRender();
            });
            // A picture pasted while the tab is open - a screenshot, or one copied from a shop's page.
            document.addEventListener('paste', e => {
                if (!document.getElementById('tabContentCatalogue').classList.contains('active')) return;
                const item = Array.from((e.clipboardData && e.clipboardData.items) || []).find(i => i.kind === 'file' && /^image\//.test(i.type));
                if (!item) return;
                e.preventDefault();
                cardUpload(item.getAsFile());
            });
            cardRender();
        }

        // ===== "What happens next" (#95) =====

        const FA_WHENS = ['submitted', 'approved', 'rejected'];

        function faListEl(when) {
            return document.getElementById('faList' + when.charAt(0).toUpperCase() + when.slice(1));
        }

        // Adding the first action to a section is what turns it from "never
        // configured" (null) into a real list.
        /**
         * A new action's starting args, from the engine's spec: new_default first (GH #268 -
         * it applies only to a NEWLY added action), then default. The same rule as the
         * Workflows canvas (argDefault in workflow-editor.js).
         *
         * TRAP: the engine does NOT fill in a missing arg from its spec at run time. Until
         * 5.1.0 this editor added actions with empty args and only SHOWED the defaults, so
         * a form's "Add a note" saved as History only, and a Ticket ID box showing
         * {{ticket.id}} saved nothing at all.
         */
        function faNewArgs(type) {
            const def = window.FA_ACTION_DEFS[type] || {};
            const args = {};
            Object.entries(def.args || {}).forEach(([name, spec]) => {
                const v = (spec && spec.new_default != null) ? spec.new_default : (spec ? spec.default : undefined);
                if (v !== undefined && v !== null) args[name] = v;
            });
            return args;
        }

        function faAddAction(when) {
            if (!faActions[when]) faActions[when] = [];
            const firstType = Object.keys(window.FA_ACTION_DEFS)[0];
            faActions[when].push({ type: firstType, args: faNewArgs(firstType) });
            faRenderSection(when);
            markDirty();
        }

        function faRemoveAction(when, index) {
            if (!faActions[when]) return;
            faActions[when].splice(index, 1);
            // Deliberately left as [] rather than reset to null. Removing the last
            // action is somebody saying "do nothing here", which is a different
            // instruction from never having configured it — and on the approved
            // section it is the difference between "raise no ticket" and "raise
            // the default one".
            faRenderSection(when);
            markDirty();
        }

        function faMove(when, index, delta) {
            const list = faActions[when];
            if (!list) return;
            const to = index + delta;
            if (to < 0 || to >= list.length) return;
            [list[index], list[to]] = [list[to], list[index]];
            faRenderSection(when);
            markDirty();
        }

        function faSetType(when, index, type) {
            // Args belong to the action they were written for, so changing the
            // type clears them rather than leaving values under names the new
            // handler has never heard of. A new type is a new action, so it starts
            // from that type's own starting values.
            faActions[when][index] = { type: type, args: faNewArgs(type) };
            faRenderSection(when);
            markDirty();
        }

        function faSetArg(when, index, argName, value) {
            faActions[when][index].args[argName] = value;
            // #624: picking another question means another set of answers to map.
            if (argName === 'priority_question') {
                faActions[when][index].args.priority_map = {};
                faRenderSection(when);
                markDirty();
                return;
            }
            // Typing an email must not re-render the list (focus would be lost), so
            // the "who is this ticket for?" warning is toggled in place instead.
            if (argName === 'requester_question' || argName === 'from_email') {
                const w = document.getElementById(`fa-req-warn-${when}-${index}`);
                if (w) w.style.display = faRequesterMissing(when, faActions[when][index]) ? '' : 'none';
            }
            markDirty();
        }

        /* GH #420: a "Raise a ticket" that cannot know who the ticket is for.
           When staff fill a form in, the requester comes ONLY from "Requester is
           the person picked in" or a requester email - the analyst is never the
           requester. With neither set the ticket is quietly not raised, and the
           form still says "submitted". Approved/rejected run only for portal
           requests, where the portal user is the requester, so they never warn.
           {{ticket.requester_email}} (the canvas default) counts as unset: a form
           submission carries no ticket, so it resolves to nothing. */
        function faRequesterMissing(when, action) {
            if (when !== 'submitted' || !action || action.type !== 'create_ticket') return false;
            const a = action.args || {};
            if (String(a.requester_question || '').trim() !== '') return false;
            const email = String(a.from_email || '').trim();
            return email === '' || email === '{{ticket.requester_email}}';
        }

        /* #624: one answer's priority in an answer_map arg (e.g. priority_map). Blank = not mapped,
           so that answer keeps the step's fixed Priority (or the default). */
        function faSetMap(when, index, argName, answer, value) {
            const args = faActions[when][index].args;
            const map = (args[argName] && typeof args[argName] === 'object' && !Array.isArray(args[argName])) ? args[argName] : {};
            if (value === '') delete map[answer]; else map[answer] = value;
            args[argName] = map;
            markDirty();
        }

        /* #624: the dropdown and radio questions of THIS form, read live - their answers are what a
           mapping maps. The value saved is the question's label, the key of submission.fields. */
        function faChoiceQuestions() {
            return fields.filter(f => (f.field_type === 'dropdown' || f.field_type === 'radio') && (f.label || '').trim() !== '');
        }

        function faEsc(s) {
            return String(s === null || s === undefined ? '' : s)
                .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }

        // One argument's control, chosen from the engine's own arg spec — the
        // same spec the Workflows canvas renders from, so an action looks and
        // behaves the same in both places.
        function faArgControl(when, index, argName, spec, value) {
            const id = `fa-${when}-${index}-${argName}`;
            const onInput = `faSetArg('${when}',${index},'${faEsc(argName)}',this.value)`;
            const label = faEsc(spec.label || argName);
            let control;

            if (spec.type === 'lookup') {
                // GH #420: "the person picked in <question>" lists THIS form's own
                // pick-a-person questions, read live so a question added a moment ago
                // is offered. The value saved is the question's label - the same key
                // the engine's submission.lookups map is built on.
                const list = spec.lookup === 'form_person_question'
                    ? fields.filter(f => f.field_type === 'lookup' && lookupSourceOf(f) === 'user' && (f.label || '').trim() !== '')
                            .map(f => ({ id: f.label.trim(), label: f.label.trim() }))
                    : spec.lookup === 'form_choice_question'   // #624
                    ? faChoiceQuestions().map(f => ({ id: f.label.trim(), label: f.label.trim() }))
                    : (window.FA_ACTION_LOOKUPS[spec.lookup] || []);
                const opts = list
                    .map(o => `<option value="${faEsc(o.id)}"${String(o.id) === String(value) ? ' selected' : ''}>${faEsc(o.label)}</option>`)
                    .join('');
                control = `<select id="${id}" onchange="${onInput}"><option value="">${faEsc(window.t('forms.actions.arg_unset'))}</option>${opts}</select>`;
            } else if (spec.type === 'answer_map') {
                // #624: each answer of the question chosen in spec.question_arg, with a choice from
                // spec.lookup (the ticket priorities). Nothing until a question is chosen.
                const action = faActions[when][index];
                const qLabel = String((action.args || {})[spec.question_arg] || '').trim();
                const q = faChoiceQuestions().find(f => f.label.trim() === qLabel);
                if (!q) return '';
                const map = (value && typeof value === 'object' && !Array.isArray(value)) ? value : {};
                const choices = window.FA_ACTION_LOOKUPS[spec.lookup] || [];
                const rows = (q.options || []).filter(o => String(o || '').trim() !== '').map((o, k) => {
                    const ans = String(o).trim();
                    const opts = choices.map(c => `<option value="${faEsc(c.id)}"${String(c.id) === String(map[ans] ?? '') ? ' selected' : ''}>${faEsc(c.label)}</option>`).join('');
                    return `<tr><td>${faEsc(ans)}</td><td><select id="${id}-${k}" aria-label="${faEsc(ans)}" onchange="faSetMap(${jsArg(when)},${index},${jsArg(argName)},${jsArg(ans)},this.value)"><option value="">${faEsc(window.t('forms.actions.map_keep'))}</option>${opts}</select></td></tr>`;
                }).join('');
                control = `<table class="fa-map"><thead><tr><th>${faEsc(window.t('forms.actions.map_answer'))}</th><th>${faEsc(window.t('forms.actions.map_priority'))}</th></tr></thead><tbody>${rows}</tbody></table>`
                        + `<span class="fa-arg-hint">${faEsc(window.t('forms.actions.map_hint'))}</span>`;
            } else if (spec.type === 'select') {
                // Fixed choices ({value, label}) - the same shape the workflow editor reads (3.3.0).
                const opts = (spec.options || [])
                    .map(o => `<option value="${faEsc(o.value)}"${String(o.value) === String(value ?? spec.default ?? '') ? ' selected' : ''}>${faEsc(o.label)}</option>`)
                    .join('');
                control = `<select id="${id}" onchange="${onInput}">${opts}</select>`;
            } else if (spec.type === 'textarea') {
                control = `<textarea id="${id}" rows="3" oninput="${onInput}">${faEsc(value)}</textarea>`;
            } else if (spec.type === 'number' || spec.type === 'numeric') {
                control = `<input type="number" id="${id}" value="${faEsc(value)}" oninput="${onInput}">`;
            } else if (spec.type === 'checkbox' || spec.type === 'bool') {
                // TRAP: the engine's tick-box args are type 'bool' (argBool() reads a real
                // true/false); this read only 'checkbox' until 5.1.0, so they fell through
                // to a text box holding the word "false".
                const checked = (value === true || value === '1' || value === 1 || value === 'true') ? ' checked' : '';
                control = `<input type="checkbox" id="${id}"${checked} onchange="faSetArg('${when}',${index},${jsArg(argName)},this.checked)">`;
            } else {
                control = `<input type="text" id="${id}" value="${faEsc(value)}" oninput="${onInput}">`;
            }

            // The merge-code hint only appears where variables actually work,
            // rather than on every field as decoration.
            const hint = spec.supports_vars
                ? `<span class="fa-arg-hint">${faEsc(window.t('forms.actions.vars_hint'))}</span>`
                : '';
            return `<div class="fa-arg"><label for="${id}">${label}${spec.required ? ' *' : ''}</label>${control}${hint}</div>`;
        }

        function faRenderSection(when) {
            const host = faListEl(when);
            if (!host) return;
            const list = faActions[when];

            if (!list || list.length === 0) {
                host.innerHTML = `<p class="fa-empty">${faEsc(window.t('forms.actions.none'))}</p>`;
                faRenderNotes();
                return;
            }

            host.innerHTML = list.map((action, i) => {
                const def = window.FA_ACTION_DEFS[action.type] || {};
                // What is shown is what is saved: an arg with a `default` but no saved value
                // gets the default stored, as the Workflows canvas does when it draws an
                // action. Never new_default - that is for a NEW action only (GH #268), and
                // a saved one's missing value keeps meaning what it always meant.
                action.args = action.args || {};
                Object.entries(def.args || {}).forEach(([name, spec]) => {
                    if (!(name in action.args) && spec && spec.default !== undefined && spec.default !== null) action.args[name] = spec.default;
                });
                const typeOpts = Object.keys(window.FA_ACTION_DEFS).map(k =>
                    `<option value="${faEsc(k)}"${k === action.type ? ' selected' : ''}>${faEsc(window.FA_ACTION_DEFS[k].label || k)}</option>`
                ).join('');
                const args = Object.entries(def.args || {})
                    .map(([name, spec]) => faArgControl(when, i, name, spec, (action.args || {})[name] ?? (spec.default ?? '')))
                    .join('');
                return `
                    <div class="fa-action">
                        <div class="fa-action-head">
                            <span class="fa-action-num">${i + 1}</span>
                            <select onchange="faSetType('${when}',${i},this.value)">${typeOpts}</select>
                            <div class="fa-action-tools">
                                <button type="button" onclick="faMove('${when}',${i},-1)" title="${faEsc(window.t('forms.actions.move_up'))}" ${i === 0 ? 'disabled' : ''}>&uarr;</button>
                                <button type="button" onclick="faMove('${when}',${i},1)" title="${faEsc(window.t('forms.actions.move_down'))}" ${i === list.length - 1 ? 'disabled' : ''}>&darr;</button>
                                <button type="button" class="fa-remove" onclick="faRemoveAction('${when}',${i})" title="${faEsc(window.t('forms.actions.remove'))}">&times;</button>
                            </div>
                        </div>
                        ${def.description ? `<p class="fa-action-desc">${faEsc(def.description)}</p>` : ''}
                        <div class="fa-args">${args}</div>
                        ${action.type === 'create_ticket' && when === 'submitted'
                            ? `<p class="fa-note fa-gate-warning" id="fa-req-warn-${when}-${i}"${faRequesterMissing(when, action) ? '' : ' style="display:none;"'}>${faEsc(window.t('forms.actions.requester_warning'))}</p>`
                            : ''}
                    </div>`;
            }).join('');

            faRenderNotes();
        }

        // The explanatory notes that depend on the approval gate.
        function faRenderNotes() {
            document.getElementById('faHeadSubmitted').textContent =
                faGated ? window.t('forms.actions.when_submitted_gated')
                        : window.t('forms.actions.when_submitted');

            // Warn only when it actually matters: a ticket-raising action sitting
            // in the SUBMITTED list of a gated form runs before the approver has
            // seen it, which is the one configuration that defeats the gate.
            const raisesTicket = (faActions.submitted || []).some(a => a.type === 'create_ticket');
            const warn = document.getElementById('faGateWarning');
            if (warn) warn.style.display = (faGated && raisesTicket) ? '' : 'none';

            document.querySelectorAll('.fa-section[data-when="approved"], .fa-section[data-when="rejected"]').forEach(sec => {
                sec.classList.toggle('fa-section-inert', !faGated);
                const note = sec.querySelector('.fa-inert');
                if (note) note.style.display = faGated ? 'none' : '';
            });

            // On a gated form with nothing configured for approval, say what will
            // happen anyway — otherwise an empty section reads as "nothing", when
            // in fact a ticket gets raised.
            const dflt = document.getElementById('faApprovedDefault');
            if (dflt) dflt.style.display = (faGated && faActions.approved === null) ? '' : 'none';
        }

        function faRenderAll() {
            FA_WHENS.forEach(faRenderSection);
            faRenderNotes();
        }

        // What goes back to the server. A section left untouched stays null so
        // the service keeps its "never configured" meaning.
        function faPayload() {
            const out = {};
            FA_WHENS.forEach(w => { if (faActions[w] !== null) out[w] = faActions[w]; });
            return Object.keys(out).length ? out : null;
        }

        // ===== Fields =====
        function toggleAddMenu() {
            document.getElementById('addFieldMenu').classList.toggle('open');
        }
        // The four "list" types (dropdown, radio, checkboxes — and the
        // legacy single 'checkbox' is NOT in this set, it's just yes/no)
        // share the editable options list in the field row and produce
        // selectable items in the preview / fill flows.
        const FIELD_TYPES_WITH_OPTIONS = ['dropdown', 'radio', 'checkboxes'];
        function hasOptions(type) { return FIELD_TYPES_WITH_OPTIONS.includes(type); }

        // Multi-value field types — the user can pick more than one
        // answer, so the submitted value is an array (serialised as
        // JSON before saving). Drives the fill page + submissions
        // display.
        const FIELD_TYPES_MULTI_VALUE = ['checkboxes'];
        function isMultiValue(type) { return FIELD_TYPES_MULTI_VALUE.includes(type); }

        /* A presentational item is there to be read: no options, no "required"
           toggle, and nothing may depend on what was typed into it — because
           nothing is.

           🔴 This was `type === 'section'`. Asked of FormLogic now, so a second
           presentational type cannot arrive in the builder still offering a
           required toggle for an answer it will never collect. The name is kept
           short because it appears in a dozen conditions below. */
        function isSection(type) { return !FormLogic.isAnswerable(type); }

        // ===== Date / time fields =====
        // One field type carrying a mode, rather than three separate types. field_type
        // cannot be changed once a field exists, so three types would force an
        // irreversible guess at add-time: realising later that you needed the time too
        // would mean deleting the field, which retires it and strands every answer
        // already given to it under a separate column. A mode is just a setting.
        const DATE_MODES = ['date', 'time', 'datetime'];
        function isDateField(type) { return type === 'datetime'; }
        function isLookupField(type) { return type === 'lookup'; }
        // Keep in step with FormsService::LOOKUP_SOURCES. `portalSafe` mirrors the
        // server's flag: the tickbox is hidden for a source a customer must never
        // browse, so it cannot even be asked for.
        const LOOKUP_SOURCES = [
            { key: 'asset', portalSafe: true },
            { key: 'cmdb',  portalSafe: true },
            { key: 'location', portalSafe: true },   // GH #311
            { key: 'consumable', portalSafe: true },   // Assets -> Consumables (5.8.0)
            { key: 'cost_centre', portalSafe: true },   // GH #160 Part A
            // Discussion #330 / GH #572: People only for the chosen people groups (`portalGroups`).
            { key: 'user',  portalSafe: false, portalGroups: true },
            { key: 'company', portalSafe: false }   // GH #367
        ];
        function lookupSourceOf(f) {
            const s = f.config && f.config.lookup_source;
            return LOOKUP_SOURCES.some(x => x.key === s) ? s : '';
        }
        function setLookupSource(i, src) {
            fields[i].config = fields[i].config || {};
            fields[i].config.lookup_source = src;
            // Changing source can invalidate the portal tick (user is never
            // portal-safe), so drop it rather than leave a tick that does nothing.
            const meta = LOOKUP_SOURCES.find(x => x.key === src);
            if (!meta || !(meta.portalSafe || meta.portalGroups)) delete fields[i].config.portal_lookup;
            if (!meta || !meta.portalGroups) delete fields[i].config.portal_groups;
            if (src !== 'cmdb') delete fields[i].config.lookup_filters;
            if (src !== 'cost_centre') delete fields[i].config.lookup_start_own;
            renderFields(); markDirty();
        }
        // "Only objects of this kind" (discussion #330): the first of a LIST of filters
        // (config.lookup_filters), so later ones - "positions in the department picked
        // above", say - are added beside it without changing how this one is stored.
        // Keep the kinds in step with FormsService::LOOKUP_FILTER_TYPES.
        function lookupClassOf(f) {
            const list = (f.config && Array.isArray(f.config.lookup_filters)) ? f.config.lookup_filters : [];
            const c = list.find(x => x && x.type === 'cmdb_class');
            return c ? String(c.class_id) : '';
        }
        function setLookupClass(i, classId) {
            fields[i].config = fields[i].config || {};
            const rest = (Array.isArray(fields[i].config.lookup_filters) ? fields[i].config.lookup_filters : []).filter(x => x && x.type !== 'cmdb_class');
            if (classId) rest.push({ type: 'cmdb_class', class_id: parseInt(classId, 10) });
            if (rest.length) fields[i].config.lookup_filters = rest; else delete fields[i].config.lookup_filters;
            markDirty();
        }
        /** GH #160 Part A: start a cost centre lookup on the requester's own cost centre. */
        function setLookupStartOwn(i, on) {
            fields[i].config = fields[i].config || {};
            if (on) fields[i].config.lookup_start_own = true; else delete fields[i].config.lookup_start_own;
            markDirty();
        }
        function setLookupPortal(i, on) {
            fields[i].config = fields[i].config || {};
            if (on) fields[i].config.portal_lookup = true; else delete fields[i].config.portal_lookup;
            markDirty();
            if (lookupSourceOf(fields[i]) === 'user') renderFields();   // the group picker follows the tick
        }
        // Discussion #330 / GH #572: the people groups that may use a People question on the
        // portal. Loaded once from the audience endpoint (the same people groups).
        let peopleGroupsForPortal = null;
        async function loadPeopleGroupsForPortal() {
            if (peopleGroupsForPortal !== null) return;
            peopleGroupsForPortal = [];
            try {
                const d = await (await fetch(API_BASE + 'audience.php?form_id=' + encodeURIComponent(currentFormId || 0))).json();
                peopleGroupsForPortal = (d.groups || []).map(g => ({ id: Number(g.id), name: g.name }));
            } catch (e) { /* no list = nothing to tick; the question stays staff-only */ }
            renderFields();
        }
        function toggleLookupPortalGroup(i, gid, on) {
            fields[i].config = fields[i].config || {};
            const set = new Set((fields[i].config.portal_groups || []).map(Number));
            if (on) set.add(Number(gid)); else set.delete(Number(gid));
            if (set.size) fields[i].config.portal_groups = Array.from(set); else delete fields[i].config.portal_groups;
            markDirty();
        }
        function portalGroupsHtml(i, f) {
            if (peopleGroupsForPortal === null) { loadPeopleGroupsForPortal(); return ''; }
            const on = new Set(((f.config && f.config.portal_groups) || []).map(Number));
            return `<div class="field-portal-groups">
                        <div class="field-options-label">${esc(window.t('forms.field.lookup_portal_groups'))}<a class="help-q" href="${esc(window.GROUPS_HELP_URL || '')}" target="_blank" rel="noopener" title="${esc(window.t('common.groups_help'))}" aria-label="${esc(window.t('common.groups_help'))}">?</a></div>
                        ${peopleGroupsForPortal.length ? peopleGroupsForPortal.map(g => `
                            <label class="field-required-toggle"><input type="checkbox" ${on.has(g.id) ? 'checked' : ''}
                                   onchange="toggleLookupPortalGroup(${i}, ${g.id}, this.checked)"> ${esc(g.name)}</label>`).join('')
                          : `<p class="field-hint">${esc(window.t('forms.field.lookup_portal_groups_none'))}</p>`}
                        <p class="field-hint">${esc(window.t('forms.field.lookup_portal_people_hint'))}</p>
                    </div>`;
        }
        function dateModeOf(f) {
            const m = f.config && f.config.date_mode;
            return DATE_MODES.includes(m) ? m : 'date';
        }
        /* #625: a File question's settings. Defaults are not written down (the server drops
           them too): one file, any kind the install accepts, the install's size limit, copied. */
        const FILE_KINDS = ['any', 'documents', 'pdf', 'images', 'spreadsheets'];
        function setFileSetting(i, key, value) {
            if (!fields[i].config) fields[i].config = {};
            const c = fields[i].config;
            if (key === 'file_max') { const n = Math.max(1, Math.min(10, parseInt(value, 10) || 1)); if (n === 1) delete c.file_max; else c.file_max = n; }
            if (key === 'file_types') { if (value === 'any' || !FILE_KINDS.includes(value)) delete c.file_types; else c.file_types = value; }
            if (key === 'file_max_mb') { const n = Math.max(0, Math.min(1024, parseInt(value, 10) || 0)); if (n === 0) delete c.file_max_mb; else c.file_max_mb = n; }
            if (key === 'file_copy') { if (value) delete c.file_copy; else c.file_copy = false; }
            markDirty();
            updatePreview();
        }
        function fileSettingsHtml(f, i) {
            const c = f.config || {};
            const max = parseInt(c.file_max, 10) || 1;
            const kind = FILE_KINDS.includes(c.file_types) ? c.file_types : 'any';
            const mb = parseInt(c.file_max_mb, 10) || 0;
            return `
                <div class="field-options">
                    <div class="field-options-label">${esc(window.t('forms.files.settings'))}</div>
                    <label class="file-set-row">${esc(window.t('forms.files.max'))}
                        <input type="number" min="1" max="10" value="${max}" onchange="setFileSetting(${i}, 'file_max', this.value)"></label>
                    <label class="file-set-row">${esc(window.t('forms.files.kinds'))}
                        <select onchange="setFileSetting(${i}, 'file_types', this.value)">
                            ${FILE_KINDS.map(k => `<option value="${k}" ${k === kind ? 'selected' : ''}>${esc(window.t('forms.files.kind_' + k))}</option>`).join('')}
                        </select></label>
                    <label class="file-set-row">${esc(window.t('forms.files.max_mb'))}
                        <input type="number" min="0" max="1024" value="${mb}" onchange="setFileSetting(${i}, 'file_max_mb', this.value)"></label>
                    <div class="file-set-hint">${esc(window.t('forms.files.max_mb_hint'))}</div>
                    <label class="file-set-row"><input type="checkbox" ${c.file_copy === false ? '' : 'checked'} onchange="setFileSetting(${i}, 'file_copy', this.checked)">
                        ${esc(window.t('forms.files.copy'))}</label>
                </div>`;
        }
        function setDateMode(i, mode) {
            if (!DATE_MODES.includes(mode)) return;
            if (!fields[i].config) fields[i].config = {};
            fields[i].config.date_mode = mode;
            // Any condition testing THIS field holds a value in the old shape (a date
            // where a time is now wanted), so those rules are cleared rather than left
            // pointing at something that can never match again.
            const key = fields[i]._key;
            fields.forEach(other => {
                const vif = other.config && other.config.visible_if;
                if (!vif) return;
                vif.rules.forEach(r => { if (r._ref === key) r.value = ''; });
            });
            markDirty(); renderFields(); updatePreview();
        }

        // ===== Conditional visibility =====
        // Stored shape (server + API):  rules[].field = form_fields.id
        // Builder shape (this file):    rules[]._ref  = a field's _key
        // The two conversions live in rehydrateRuleRefs() and buildRulesForSave().

        const CONDITION_OPS = ['equals', 'not_equals', 'contains', 'is_empty', 'is_not_empty', 'greater_than', 'less_than', 'is_after', 'is_before'];
        function opNeedsValue(op) { return op !== 'is_empty' && op !== 'is_not_empty'; }

        /**
         * The operators worth offering for a given trigger field.
         *
         * All of them are valid on anything — the server accepts the full list — but a
         * menu that offers "is more than" against a date, or "is after" against a
         * dropdown, is a menu that invites nonsense. This narrows the CHOICE without
         * narrowing what the engine can do.
         */
        function opsFor(trigger) {
            if (!trigger) return CONDITION_OPS;
            if (isDateField(trigger.field_type)) {
                return ['equals', 'not_equals', 'is_after', 'is_before', 'is_empty', 'is_not_empty'];
            }
            if (trigger.field_type === 'number') {
                return ['equals', 'not_equals', 'greater_than', 'less_than', 'is_empty', 'is_not_empty'];
            }
            if (hasOptions(trigger.field_type) || trigger.field_type === 'checkbox') {
                return ['equals', 'not_equals', 'is_empty', 'is_not_empty'];
            }
            return ['equals', 'not_equals', 'contains', 'is_empty', 'is_not_empty'];
        }

        /** Stored field ids -> builder _keys, once after a load. */
        function rehydrateRuleRefs(list) {
            const keyById = {};
            list.forEach(f => { if (f.id) keyById[f.id] = f._key; });
            list.forEach(f => {
                const rules = (f.config && f.config.visible_if && f.config.visible_if.rules) || [];
                rules.forEach(r => { r._ref = keyById[parseInt(r.field, 10)]; });
            });
        }

        /**
         * Builder _keys -> what the server stores. A rule pointing at a field that
         * already exists sends its id; one pointing at a field being created by this
         * same save sends "idx:N", which syncFields resolves once the ids exist.
         * A rule whose trigger has since been deleted (or left unlabelled, so it never
         * reaches the payload) is dropped rather than sent as a dangling reference.
         */
        function buildRulesForSave(f, payloadFields) {
            /* 🔴 PRESERVE what this function does not manage, do not enumerate
               what to keep. This used to start from {} and copy across the four
               keys it knew about, so any other key — `width` was the first —
               was silently dropped on the next save. A field would lose a
               setting because somebody opened the form and pressed Save.

               Inverted: everything survives by default, and only the keys
               rebuilt below are taken over. A key added tomorrow needs no
               change here and cannot be lost. */
            const MANAGED = ['date_mode', 'lookup_source', 'portal_lookup', 'portal_groups', 'lookup_filters', 'visible_if', 'calc_lines'];
            const prev = (f.config && typeof f.config === 'object') ? f.config : {};
            const out = {};
            Object.keys(prev).forEach(function (k) {
                if (MANAGED.indexOf(k) === -1) out[k] = prev[k];
            });
            if (isDateField(f.field_type)) out.date_mode = dateModeOf(f);
            if (f.field_type === 'calculated') out.calc_lines = calcLinesForSave(f, payloadFields);   // GH #160 Part D
            if (isLookupField(f.field_type)) {
                out.lookup_source = lookupSourceOf(f);
                if (f.config && f.config.portal_lookup) out.portal_lookup = true;
                // Discussion #330 / GH #572: who may use a People question on the portal.
                if (out.lookup_source === 'user' && f.config && Array.isArray(f.config.portal_groups) && f.config.portal_groups.length) out.portal_groups = f.config.portal_groups;
                if (f.config && Array.isArray(f.config.lookup_filters) && f.config.lookup_filters.length) out.lookup_filters = f.config.lookup_filters;
            }

            const vif = f.config && f.config.visible_if;
            if (vif && Array.isArray(vif.rules) && vif.rules.length) {
                const posByKey = {};
                payloadFields.forEach((pf, i) => { posByKey[pf._key] = i; });

                const rules = [];
                vif.rules.forEach(r => {
                    const pos = posByKey[r._ref];
                    if (pos === undefined) return;
                    const target = payloadFields[pos];
                    rules.push({
                        field: target.id ? target.id : ('idx:' + pos),
                        op: r.op || 'equals',
                        value: opNeedsValue(r.op) ? (r.value || '') : ''
                    });
                });
                if (rules.length) {
                    out.visible_if = { match: vif.match === 'any' ? 'any' : 'all', rules: rules };
                }
            }
            return Object.keys(out).length ? out : null;
        }

        /**
         * The fields a condition on `index` may point at: earlier ones only, and only
         * ones that collect an answer. Restricting it to earlier fields is what makes
         * a circular condition impossible to build in the first place — the server
         * enforces the same rule, so a hand-crafted API call can't sneak one in.
         */
        function availableTriggers(index) {
            return fields.slice(0, index)
                .map((f, i) => ({ f: f, i: i }))
                .filter(x => !isSection(x.f.field_type) && x.f.label.trim());
        }

        function conditionRules(i) {
            const f = fields[i];
            return (f.config && f.config.visible_if && f.config.visible_if.rules) || [];
        }
        function ensureCondition(i) {
            const f = fields[i];
            if (!f.config) f.config = {};
            if (!f.config.visible_if) f.config.visible_if = { match: 'all', rules: [] };
            return f.config.visible_if;
        }
        function addCondition(i) {
            const triggers = availableTriggers(i);
            if (!triggers.length) {
                showToast(window.t('forms.cond.needs_earlier_field'), 'error');
                return;
            }
            ensureCondition(i).rules.push({ _ref: triggers[0].f._key, op: 'equals', value: '' });
            markDirty(); renderFields(); updatePreview();
        }
        function removeCondition(i, ri) {
            const vif = fields[i].config && fields[i].config.visible_if;
            if (!vif) return;
            vif.rules.splice(ri, 1);
            if (!vif.rules.length) delete fields[i].config.visible_if;
            markDirty(); renderFields(); updatePreview();
        }
        function updateConditionMatch(i, val) {
            ensureCondition(i).match = val === 'any' ? 'any' : 'all';
            markDirty(); updatePreview();
        }
        function updateConditionRef(i, ri, key) {
            conditionRules(i)[ri]._ref = parseInt(key, 10);
            conditionRules(i)[ri].value = '';   // the old value belonged to another question
            markDirty(); renderFields(); updatePreview();
        }
        function updateConditionOp(i, ri, op) {
            conditionRules(i)[ri].op = op;
            markDirty(); renderFields(); updatePreview();
        }
        function updateConditionValue(i, ri, val) {
            conditionRules(i)[ri].value = val;
            markDirty(); updatePreview();
        }

        /** The value control matches the TRIGGER field's type — a list for a list, Yes/No for a tickbox. */
        function conditionValueControl(i, ri, rule) {
            if (!opNeedsValue(rule.op)) return '';
            const trigger = fields.find(f => f._key === rule._ref);
            const onchange = `onchange="updateConditionValue(${i}, ${ri}, this.value)"`;
            if (trigger && hasOptions(trigger.field_type)) {
                const opts = (trigger.options || []).filter(o => o && o.trim());
                return `<select ${onchange}>
                    <option value="">${esc(window.t('forms.cond.pick_value'))}</option>
                    ${opts.map(o => `<option value="${escAttr(o)}" ${rule.value === o ? 'selected' : ''}>${esc(o)}</option>`).join('')}
                </select>`;
            }
            if (trigger && trigger.field_type === 'checkbox') {
                return `<select ${onchange}>
                    <option value="1" ${rule.value === '1' ? 'selected' : ''}>${esc(window.t('forms.cond.yes'))}</option>
                    <option value="0" ${rule.value === '0' ? 'selected' : ''}>${esc(window.t('forms.cond.no'))}</option>
                </select>`;
            }
            if (trigger && isDateField(trigger.field_type)) {
                // The same picker the person filling the form will see, so the value
                // stored in the rule is in exactly the shape their answer will be.
                const t = dateModeOf(trigger) === 'time' ? 'time'
                        : (dateModeOf(trigger) === 'datetime' ? 'datetime-local' : 'date');
                return `<input type="${t}" value="${escAttr(rule.value || '')}" ${onchange}>`;
            }
            return `<input type="text" value="${escAttr(rule.value || '')}"
                           placeholder="${escAttr(window.t('forms.cond.value_ph'))}" ${onchange}>`;
        }

        function renderConditionEditor(f, i) {
            const rules = conditionRules(i);
            const triggers = availableTriggers(i);
            // The first field on a form has nothing earlier to depend on, so the
            // control would only ever be able to say no.
            if (!triggers.length && !rules.length) return '';

            const vif = f.config && f.config.visible_if;
            const matchSel = rules.length > 1
                ? `<select class="cond-match" onchange="updateConditionMatch(${i}, this.value)">
                       <option value="all" ${(!vif || vif.match !== 'any') ? 'selected' : ''}>${esc(window.t('forms.cond.match_all'))}</option>
                       <option value="any" ${(vif && vif.match === 'any') ? 'selected' : ''}>${esc(window.t('forms.cond.match_any'))}</option>
                   </select>` : '';

            const rows = rules.map((rule, ri) => {
                const trigger = fields.find(x => x._key === rule._ref);
                // Keep whatever op is stored in the list even if it isn't one this
                // trigger would normally be offered (an op set before the field's type
                // or date mode changed), so switching a field never silently rewrites
                // a rule the author wrote deliberately.
                const ops = opsFor(trigger);
                if (rule.op && !ops.includes(rule.op)) ops.push(rule.op);
                return `
                <div class="cond-row">
                    <select onchange="updateConditionRef(${i}, ${ri}, this.value)">
                        ${triggers.map(x => `<option value="${x.f._key}" ${x.f._key === rule._ref ? 'selected' : ''}>${esc(x.f.label)}</option>`).join('')}
                    </select>
                    <select onchange="updateConditionOp(${i}, ${ri}, this.value)">
                        ${ops.map(op => `<option value="${op}" ${rule.op === op ? 'selected' : ''}>${esc(window.t('forms.cond.op.' + op))}</option>`).join('')}
                    </select>
                    ${conditionValueControl(i, ri, rule)}
                    <button class="option-remove" onclick="removeCondition(${i}, ${ri})" title="${escAttr(window.t('forms.cond.remove'))}">&times;</button>
                </div>`;
            }).join('');

            return `
                <div class="field-conditions">
                    <div class="field-options-label">
                        ${esc(isSection(f.field_type) ? window.t('forms.cond.show_section_when') : window.t('forms.cond.show_when'))}
                        ${matchSel}
                    </div>
                    ${rows}
                    <button class="add-option-btn" onclick="addCondition(${i})">${esc(window.t('forms.cond.add'))}</button>
                </div>`;
        }

        function addField(type) {
            document.getElementById('addFieldMenu').classList.remove('open');
            fields.push({
                // No id yet — the server mints one on save and hands it back.
                id: null,
                _key: newFieldKey(),
                field_type: type,
                label: '',
                options: hasOptions(type) ? [window.t('forms.field.default_option')] : [],
                is_required: false,
                // GH #160 Part D: a total starts with one line and the install's currency.
                config: type === 'calculated' ? { calc_lines: [{ kind: 'fixed', amount: '' }], calc_currency: Money.def() } : null
            });
            if (type === 'calculated') ensureCalcItems();
            markDirty();
            renderFields();
            updatePreview();
            setTimeout(() => {
                const inputs = document.querySelectorAll('.field-label-input');
                if (inputs.length) inputs[inputs.length - 1].focus();
            }, 50);
        }
        function renderFields() {
            const list = document.getElementById('fieldList');
            if (fields.length === 0) {
                list.innerHTML = '<li class="no-fields">' + esc(window.t('forms.editor.no_fields')) + '</li>';
                return;
            }
            list.innerHTML = fields.map((f, i) => {
                let optionsHtml = '';
                if (hasOptions(f.field_type)) {
                    const optsLabel = f.field_type === 'dropdown' ? window.t('forms.field.options_dropdown')
                                    : f.field_type === 'radio'    ? window.t('forms.field.options_radio')
                                    :                               window.t('forms.field.options_checkbox');
                    optionsHtml = `
                        <div class="field-options">
                            <div class="field-options-label">${optsLabel}</div>
                            ${(f.options || []).map((opt, oi) => `
                                <div class="option-item" draggable="true"
                                     ondragstart="onOptDragStart(event, ${i}, ${oi})"
                                     ondragend="onOptDragEnd(event)"
                                     ondragover="onOptDragOver(event, ${i}, ${oi})"
                                     ondrop="onOptDrop(event, ${i}, ${oi})">
                                    <span class="option-drag" title="${escAttr(window.t('forms.field.drag_reorder'))}">⠿</span>
                                    <input type="text" value="${esc(opt)}"
                                           onchange="updateOption(${i}, ${oi}, this.value)"
                                           onkeydown="onOptionKeydown(event, ${i}, ${oi})"
                                           placeholder="${escAttr(window.t('forms.field.option_ph', { n: oi + 1 }))}">
                                    ${FormCalcBuilder.valueTypes.indexOf(f.field_type) !== -1 ? `<input type="text" class="option-value" inputmode="decimal" value="${escAttr(FormLogic.optionValues(f)[opt] || '')}" placeholder="${escAttr(window.t('forms.calc.value_ph'))}" title="${escAttr(window.t('forms.calc.value_title'))}" onchange="setOptionValue(${i}, ${oi}, this.value)">` : ''}
                                    <label class="option-exc" title="${escAttr(window.t('forms.field.exception_title'))}"><input type="checkbox" ${isExceptionOption(f, opt) ? 'checked' : ''} onchange="setExceptionOption(${i}, ${oi}, this.checked)"> ${esc(window.t('forms.field.exception'))}</label>
                                    <button class="option-remove" onclick="removeOption(${i}, ${oi})">&times;</button>
                                </div>
                            `).join('')}
                            <button class="add-option-btn" onclick="addOption(${i})">${esc(window.t('forms.field.add_option'))}</button>
                        </div>`;
                }
                // What this date field actually asks for. Sits with the field rather
                // than in the add menu, so it stays changeable.
                let dateModeHtml = '';
                if (isDateField(f.field_type)) {
                    const mode = dateModeOf(f);
                    dateModeHtml = `
                        <div class="field-options">
                            <div class="field-options-label">${esc(window.t('forms.field.date_mode'))}</div>
                            <div class="date-mode-row">
                                ${DATE_MODES.map(m => `
                                    <label class="date-mode-opt">
                                        <input type="radio" name="dm_${i}" value="${m}" ${mode === m ? 'checked' : ''}
                                               onchange="setDateMode(${i}, this.value)">
                                        ${esc(window.t('forms.field.date_mode_' + m))}
                                    </label>`).join('')}
                            </div>
                        </div>`;
                }

                // Which records this lookup searches, and whether a customer may
                // use it. Both live with the field so they stay changeable.
                let lookupHtml = '';
                if (isLookupField(f.field_type)) {
                    const src = lookupSourceOf(f);
                    const meta = LOOKUP_SOURCES.find(x => x.key === src);
                    lookupHtml = `
                        <div class="field-options">
                            <div class="field-options-label">${esc(window.t('forms.field.lookup_source'))}</div>
                            <select onchange="setLookupSource(${i}, this.value)">
                                <option value="">${esc(window.t('forms.field.lookup_pick'))}</option>
                                ${LOOKUP_SOURCES.map(o => `<option value="${o.key}" ${src === o.key ? 'selected' : ''}>`
                                    + esc(window.t('forms.field.lookup_src_' + o.key)) + `</option>`).join('')}
                            </select>
                            ${src === 'cmdb' && (window.FORMS_CMDB_CLASSES || []).length ? `
                                <div class="field-options-label" style="margin-top:var(--space-2, 8px);">${esc(window.t('forms.field.lookup_class'))}</div>
                                <select onchange="setLookupClass(${i}, this.value)">
                                    <option value="">${esc(window.t('forms.field.lookup_class_any'))}</option>
                                    ${window.FORMS_CMDB_CLASSES.map(c => `<option value="${c.id}" ${lookupClassOf(f) === String(c.id) ? 'selected' : ''}>${esc(c.name)}</option>`).join('')}
                                </select>` : ''}
                            ${src === 'cost_centre' ? `
                                <label class="field-required-toggle" style="margin-top:var(--space-2, 8px);" title="${escAttr(window.t('forms.field.lookup_start_own_hint'))}">
                                    <input type="checkbox" ${f.config && f.config.lookup_start_own ? 'checked' : ''}
                                           onchange="setLookupStartOwn(${i}, this.checked)">
                                    ${esc(window.t('forms.field.lookup_start_own'))}
                                </label>` : ''}
                            ${meta && (meta.portalSafe || meta.portalGroups) ? `
                                <label class="field-required-toggle" style="margin-top:var(--space-2, 8px);">
                                    <input type="checkbox" ${f.config && f.config.portal_lookup ? 'checked' : ''}
                                           onchange="setLookupPortal(${i}, this.checked)">
                                    ${esc(window.t(meta.portalGroups ? 'forms.field.lookup_portal_people' : 'forms.field.lookup_portal'))}
                                </label>
                                ${meta.portalGroups && f.config && f.config.portal_lookup ? portalGroupsHtml(i, f) : ''}` : ''}
                            ${/* #659: a lookup the portal cannot use is left off the portal form
                                 altogether - and a condition that "shows" it then shows nothing,
                                 which looks exactly like a broken condition. Said here, where it
                                 is decided. */ ''}
                            ${!(meta && (meta.portalSafe || meta.portalGroups))
                                ? `<p class="field-hint field-portal-off">${esc(window.t('forms.field.lookup_portal_never'))}</p>`
                                : (!(f.config && f.config.portal_lookup)
                                    ? `<p class="field-hint field-portal-off">${esc(window.t('forms.field.lookup_portal_off'))}</p>` : '')}
                        </div>`;
                }

                // A heading has no answer, so "required" would mean nothing — the
                // server rejects it outright, and the toggle is left off here.
                const requiredToggle = (isSection(f.field_type) || f.field_type === 'calculated') ? '' : `
                                <label class="field-required-toggle">
                                    <input type="checkbox" ${f.is_required ? 'checked' : ''} onchange="toggleRequired(${i}, this.checked)">
                                    ${esc(window.t('forms.field.required'))}
                                </label>`;

                /* A note's appearance and its optional longer text.
                   🔴 A NAMED STYLE, never a colour picker. Each name resolves to
                   theme tokens defined for light AND dark; a hex an author typed
                   can only be right in one of them, and in dark mode the pair
                   inverts rather than shifting. It also keeps every form looking
                   like FreeITSM and survives a re-skin. */
                const noteHtml = f.field_type !== 'note' ? '' : `
                        <div class="field-note-settings">
                            <label class="field-note-style">
                                ${esc(window.t('forms.field.note_style'))}
                                <select onchange="setNoteStyle(${i}, this.value)">
                                    ${FormLogic.NOTE_STYLES.map(s => `<option value="${esc(s)}"${FormLogic.noteStyle(f) === s ? ' selected' : ''}>${esc(window.t('forms.field.note_style_' + s))}</option>`).join('')}
                                </select>
                            </label>
                            <textarea class="field-note-body" rows="2"
                                placeholder="${escAttr(window.t('forms.field.note_body_ph'))}"
                                onchange="setNoteBody(${i}, this.value)">${esc(FormLogic.noteBody(f))}</textarea>
                        </div>`;

                /* A table question's columns.
                   🔑 Identified by a STABLE ID, never by position or label. That
                   is what lets a column be reordered, renamed AND retired without
                   orphaning a single value ever stored against it — the same rule
                   form_fields already follows for questions, one level down.
                   🔴 Retiring is a SOFT delete. A retired column is still shown
                   here, greyed, because its old answers still carry its label and
                   an author needs to know the id is spoken for. */
                const gridHtml = f.field_type !== 'grid' ? '' : (() => {
                    const cols = FormLogic.gridColumns(f);
                    const live = cols.filter(c => !c.deleted).length;
                    const rows = cols.map((c, n) => {
                        /* ⚠️ An EMPTY PLACEHOLDER when the type takes no choices,
                           not nothing at all. The row is a fixed six-track grid,
                           so an absent cell would pull the Retire button left
                           into the choices track and only on the rows without
                           one — which is the ragged alignment this replaced. */
                        const opts = FormLogic.GRID_CELL_TYPES_WITH_OPTIONS.indexOf(c.type) === -1
                            ? '<span class="grid-col-options is-na"></span>'
                            : `<input type="text" class="grid-col-options"
                                       value="${escAttr((c.options || []).join(', '))}"
                                       placeholder="${escAttr(window.t('forms.grid.options_ph'))}"
                                       onchange="setGridColumnOptions(${i}, ${c.id}, this.value)">`;
                        return `
                            <div class="grid-col-row${c.deleted ? ' is-retired' : ''}">
                                <span class="grid-col-move">
                                    <button type="button" onclick="moveGridColumn(${i}, ${c.id}, -1)" ${n === 0 ? 'disabled' : ''} title="${escAttr(window.t('forms.grid.move_up'))}">&#9650;</button>
                                    <button type="button" onclick="moveGridColumn(${i}, ${c.id}, 1)" ${n === cols.length - 1 ? 'disabled' : ''} title="${escAttr(window.t('forms.grid.move_down'))}">&#9660;</button>
                                </span>
                                <input type="text" class="grid-col-label" value="${escAttr(c.label || '')}"
                                       placeholder="${escAttr(window.t('forms.grid.label_ph'))}"
                                       ${c.deleted ? 'disabled' : ''}
                                       onchange="setGridColumnLabel(${i}, ${c.id}, this.value)">
                                <select class="grid-col-type" ${c.deleted ? 'disabled' : ''} onchange="setGridColumnType(${i}, ${c.id}, this.value)">
                                    ${FormLogic.GRID_CELL_TYPES.map(t => `<option value="${esc(t)}"${c.type === t ? ' selected' : ''}>${esc(window.t('forms.grid.celltype_' + t))}</option>`).join('')}
                                </select>
                                <label class="grid-col-required">
                                    <input type="checkbox" ${c.required ? 'checked' : ''} ${c.deleted ? 'disabled' : ''}
                                           onchange="toggleGridColumnRequired(${i}, ${c.id}, this.checked)">
                                    ${esc(window.t('forms.grid.required'))}
                                </label>
                                ${opts}
                                <button type="button" class="grid-col-retire"
                                        onclick="${c.deleted ? `restoreGridColumn(${i}, ${c.id})` : `retireGridColumn(${i}, ${c.id})`}"
                                        title="${escAttr(window.t(c.deleted ? 'forms.grid.restore' : 'forms.grid.retire'))}">
                                    ${esc(window.t(c.deleted ? 'forms.grid.restore' : 'forms.grid.retire'))}
                                </button>
                            </div>`;
                    }).join('');

                    return `
                        <div class="field-grid-settings">
                            <div class="grid-col-head">${esc(window.t('forms.grid.columns'))}</div>
                            ${rows || `<div class="grid-col-empty">${esc(window.t('forms.grid.no_columns'))}</div>`}
                            <div class="grid-col-actions">
                                <button type="button" class="btn btn-secondary btn-sm" onclick="addGridColumn(${i})">${esc(window.t('forms.grid.add_column'))}</button>
                                <span class="grid-col-count">${esc(window.t('forms.grid.count', { n: live }))}</span>
                            </div>
                        </div>`;
                })();

                /* The picture, and how wide it may draw. The file uploads on
                   choosing it rather than on Save, because an author needs to see
                   what they picked — but what is STORED is only the reference the
                   upload returned, and that is saved with the field like any
                   other setting. */
                const imageHtml = f.field_type !== 'image' ? '' : `
                        <div class="field-image-settings">
                            <div class="field-image-row">
                                <input type="file" accept="image/*" onchange="uploadFieldImage(${i}, this)">
                                <label class="field-imagemax-picker">
                                    ${esc(window.t('forms.field.image_max'))}
                                    <select onchange="setImageMax(${i}, this.value)">
                                        ${FormLogic.IMAGE_MAX_WIDTHS.map(p => `<option value="${p}"${FormLogic.imageMaxWidth(f) === p ? ' selected' : ''}>${esc(window.t('forms.field.image_max_' + p))}</option>`).join('')}
                                    </select>
                                </label>
                            </div>
                            <div class="field-image-name">${(f.config && f.config.image_path)
                                ? esc(f.config.image_name || window.t('forms.image.chosen'))
                                : esc(window.t('forms.image.none'))}</div>
                        </div>`;

                /* Where the label sits. Offered only on questions: a block has no
                   control for its text to sit beside, and a picker that does
                   nothing is worse than no picker. */
                const labelPosSel = !FormLogic.isAnswerable(f.field_type) ? '' : `
                                <label class="field-labelpos-picker" title="${escAttr(window.t('forms.field.label_pos_hint'))}">
                                    ${esc(window.t('forms.field.label_pos'))}
                                    <select onchange="setLabelPosition(${i}, this.value)">
                                        ${FormLogic.LABEL_POSITIONS.map(p => `<option value="${esc(p)}"${FormLogic.labelPosition(f) === p ? ' selected' : ''}>${esc(window.t('forms.field.label_pos_' + p))}</option>`).join('')}
                                    </select>
                                </label>`;

                /* Width applies to everything, including a heading — a heading
                   spanning half a row beside another is a real layout. */
                const widthSel = `
                                <label class="field-width-picker" title="${escAttr(window.t('forms.field.width_hint'))}">
                                    ${esc(window.t('forms.field.width'))}
                                    <select onchange="setFieldWidth(${i}, this.value)">
                                        ${FIELD_WIDTHS.map(w => `<option value="${w}"${widthOf(f) === w ? ' selected' : ''}>${esc(window.t('forms.field.width_' + w))}</option>`).join('')}
                                    </select>
                                </label>`;

                return `
                    <li class="field-item${isSection(f.field_type) ? ' field-item-section' : ''}" data-index="${i}" draggable="true"
                        ondragstart="onFieldDragStart(event, ${i})"
                        ondragend="onFieldDragEnd(event)"
                        ondragover="onFieldDragOver(event, ${i})"
                        ondrop="onFieldDrop(event, ${i})">
                        <div class="field-item-header">
                            <span class="field-drag" title="${escAttr(window.t('forms.field.drag_reorder'))}">
                                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="8" y1="6" x2="21" y2="6"></line><line x1="8" y1="12" x2="21" y2="12"></line><line x1="8" y1="18" x2="21" y2="18"></line><line x1="3" y1="6" x2="3.01" y2="6"></line><line x1="3" y1="12" x2="3.01" y2="12"></line><line x1="3" y1="18" x2="3.01" y2="18"></line></svg>
                            </span>
                            <span class="field-type-badge ${f.field_type}">${isDateField(f.field_type) ? esc(window.t('forms.typename.date_' + dateModeOf(f))) : typeName(f.field_type)}</span>
                            <input type="text" class="field-label-input" value="${esc(f.label)}" placeholder="${escAttr(isSection(f.field_type) ? window.t('forms.field.section_ph') : window.t('forms.field.label_ph'))}" onchange="updateLabel(${i}, this.value)">
                            <div class="field-controls">
                                ${widthSel}
                                ${labelPosSel}
                                ${requiredToggle}
                                <button class="field-delete-btn" onclick="deleteField(${i})" title="${escAttr(window.t('forms.field.remove_field'))}">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
                                </button>
                            </div>
                        </div>
                        ${optionsHtml}
                        ${noteHtml}
                        ${imageHtml}
                        ${gridHtml}
                        ${f.field_type === 'calculated' ? calcSettingsHtml(f, i) : ''}
                        ${f.field_type === 'file' ? fileSettingsHtml(f, i) : ''}
                        ${dateModeHtml}${lookupHtml}
                        ${renderConditionEditor(f, i)}
                    </li>`;
            }).join('');
            fillCalcCurrencies();   // GH #160 Part D
        }
        function typeName(type) {
            const known = ['text', 'textarea', 'checkbox', 'dropdown', 'email', 'number', 'checkboxes', 'radio', 'datetime', 'lookup', 'section', 'note', 'image', 'grid', 'calculated', 'file'];
            return known.includes(type) ? window.t('forms.typename.' + type) : type;
        }
        /* ⭐ THIS WAS A THIRD COPY of the same six numbers, alongside
           FormsService::FIELD_WIDTHS and FormLogic's. Three hand-maintained lists
           that must agree is the shape that produced the index-list drift three
           times; the builder now reads FormLogic's, so there are two — the service
           (what may be saved) and FormLogic (what every surface renders). The test
           still asserts those two agree. */
        const FIELD_WIDTHS = FormLogic.FIELD_WIDTHS;

        /** A field's width, defaulting to full. Absent is every pre-existing field. */
        function widthOf(f) {
            return FormLogic.fieldWidth(f);
        }

        function setFieldWidth(i, val) {
            const w = parseInt(val, 10);
            if (!fields[i].config || typeof fields[i].config !== 'object') fields[i].config = {};
            /* Full width is the DEFAULT, so it is removed rather than stored —
               which keeps `config` empty for a form that never asked for a
               width, and keeps the default in one place. The service does the
               same on the way in. */
            if (w === 12) delete fields[i].config.width;
            else fields[i].config.width = w;
            markDirty(); renderFields(); updatePreview();
        }
        /* A note's named style and its optional longer text.
           ⭐ Neither is listed in buildRulesForSave()'s MANAGED array, and that is
           correct: since #1806 that function PRESERVES every config key it does
           not rebuild, so a setting added here survives a save without anything
           being added there. That inversion is exactly what stops a key added
           tomorrow being deleted by somebody opening a form and pressing Save. */
        /* ══ A table question's columns ═════════════════════════════════════
           🔑 EVERY ONE OF THESE FINDS ITS COLUMN BY ID, never by index. The
           array order is the display order and changes when somebody reorders;
           the id is what a stored answer points at. Looking one up by position
           would work perfectly until the first drag, then quietly edit the
           wrong column — and the damage would only surface when an old
           submission was read back under a heading that had moved. */

        /** The columns array, created on demand so an untouched grid stores nothing. */
        function gridConfigOf(i) {
            if (!fields[i].config || typeof fields[i].config !== 'object') fields[i].config = {};
            if (!Array.isArray(fields[i].config.columns)) fields[i].config.columns = [];
            return fields[i].config;
        }

        function gridColumnById(i, cid) {
            const cfg = gridConfigOf(i);
            return cfg.columns.find(c => Number(c.id) === Number(cid)) || null;
        }

        function addGridColumn(i) {
            const cfg = gridConfigOf(i);
            const live = cfg.columns.filter(c => !c.deleted).length;
            if (live >= 12) {
                showToast(window.t('forms.grid.too_many'), 'error');
                return;
            }
            /* 🔴 next_column_id NEVER GOES BACKWARDS. Reusing a retired column's
               id would make its old answers reappear under a new heading — the
               one failure a soft delete exists to prevent. The server enforces
               the same rule on save; this keeps the two in step so the builder
               does not propose an id the service will bump past. */
            const maxId = cfg.columns.reduce((m, c) => Math.max(m, Number(c.id) || 0), 0);
            const next  = Math.max(Number(cfg.next_column_id) || 0, maxId + 1);
            cfg.columns.push({ id: next, label: '', type: 'text', required: false });
            cfg.next_column_id = next + 1;
            markDirty(); renderFields(); updatePreview();
        }

        function setGridColumnLabel(i, cid, val) {
            const col = gridColumnById(i, cid);
            if (!col) return;
            col.label = val;
            markDirty(); updatePreview();
        }

        function setGridColumnType(i, cid, val) {
            const col = gridColumnById(i, cid);
            if (!col) return;
            col.type = FormLogic.GRID_CELL_TYPES.indexOf(val) !== -1 ? val : 'text';
            // Options belong to a dropdown or a radio and nowhere else; dropped
            // rather than left behind looking meaningful on a text column.
            if (FormLogic.GRID_CELL_TYPES_WITH_OPTIONS.indexOf(col.type) === -1) delete col.options;
            markDirty(); renderFields(); updatePreview();
        }

        function toggleGridColumnRequired(i, cid, val) {
            const col = gridColumnById(i, cid);
            if (!col) return;
            col.required = !!val;
            markDirty(); updatePreview();
        }

        function setGridColumnOptions(i, cid, val) {
            const col = gridColumnById(i, cid);
            if (!col) return;
            col.options = String(val || '').split(',').map(s => s.trim()).filter(Boolean);
            markDirty(); updatePreview();
        }

        /**
         * Retire a column — a SOFT delete.
         *
         * 🔴 The row is kept, marked, and keeps its id forever. Answers already
         * given to it still carry that id, and reading one back needs the label
         * to say what was asked. Hard-deleting the definition would leave those
         * values pointing at nothing, which is how "a removed question destroyed
         * every past respondent's answer" happened once already.
         */
        async function retireGridColumn(i, cid) {
            const cfg = gridConfigOf(i);
            const col = gridColumnById(i, cid);
            if (!col) return;
            if (cfg.columns.filter(c => !c.deleted).length <= 1) {
                showToast(window.t('forms.grid.need_one'), 'error');
                return;
            }
            const ok = await showConfirm({
                title:   window.t('forms.grid.retire_title'),
                message: window.t('forms.grid.retire_message', { label: col.label || '' }),
                okLabel: window.t('forms.grid.retire'),
                okClass: 'danger'
            });
            if (!ok) return;
            col.deleted = true;
            markDirty(); renderFields(); updatePreview();
        }

        function restoreGridColumn(i, cid) {
            const col = gridColumnById(i, cid);
            if (!col) return;
            const live = gridConfigOf(i).columns.filter(c => !c.deleted).length;
            if (live >= 12) {
                showToast(window.t('forms.grid.too_many'), 'error');
                return;
            }
            delete col.deleted;
            markDirty(); renderFields(); updatePreview();
        }

        /** Reorder. Position is display only — the id is what answers point at. */
        function moveGridColumn(i, cid, delta) {
            const cfg = gridConfigOf(i);
            const at  = cfg.columns.findIndex(c => Number(c.id) === Number(cid));
            const to  = at + delta;
            if (at === -1 || to < 0 || to >= cfg.columns.length) return;
            const [moved] = cfg.columns.splice(at, 1);
            cfg.columns.splice(to, 0, moved);
            markDirty(); renderFields(); updatePreview();
        }

        /**
         * Upload a picture for an image block.
         *
         * ⚠️ The file goes up immediately rather than waiting for Save, because
         * an author has to see what they chose. What is STORED on the field is
         * only the reference the endpoint returns, and that is saved with the
         * field like any other setting — so a form abandoned without saving
         * leaves a few hundred unreferenced kilobytes on disk, which is the
         * right way round: the opposite is a field pointing at a file that was
         * never written, which is a broken form.
         */
        async function uploadFieldImage(i, input) {
            const file = input.files && input.files[0];
            if (!file) return;
            if (!currentFormId) {
                showToast(window.t('forms.toast.save_first'), 'error');
                input.value = '';
                return;
            }
            const body = new FormData();
            body.append('form_id', currentFormId);
            body.append('image', file);
            try {
                const res  = await fetch(API_BASE + 'upload_image.php', { method: 'POST', body });
                const data = await res.json();
                if (!data.success) {
                    /* The endpoint's message is written for the person choosing
                       the file ("That file type is not allowed. Accepted: …"),
                       so show it rather than something vaguer. */
                    showToast(data.error || window.t('forms.image.failed'), 'error');
                    input.value = '';
                    return;
                }
                if (!fields[i].config || typeof fields[i].config !== 'object') fields[i].config = {};
                fields[i].config.image_path = data.image.path;
                fields[i].config.image_name = data.image.name;
                markDirty(); renderFields(); updatePreview();
                showToast(window.t('forms.image.uploaded'), 'success');
            } catch (e) {
                showToast(window.t('forms.image.failed'), 'error');
                input.value = '';
            }
        }

        function setImageMax(i, val) {
            if (!fields[i].config || typeof fields[i].config !== 'object') fields[i].config = {};
            const p = parseInt(val, 10);
            // 100% is the default, so it stores nothing — same rule as full width.
            if (p === FormLogic.IMAGE_MAX_DEFAULT || FormLogic.IMAGE_MAX_WIDTHS.indexOf(p) === -1) {
                delete fields[i].config.image_max;
            } else {
                fields[i].config.image_max = p;
            }
            markDirty(); renderFields(); updatePreview();
        }

        function setLabelPosition(i, val) {
            if (!fields[i].config || typeof fields[i].config !== 'object') fields[i].config = {};
            /* 'above' is the DEFAULT, so it is removed rather than stored — the
               same rule full width follows, and for the same reasons: `config`
               stays empty for a form that never asked, and the default lives in
               one place instead of copied into every row. */
            if (val === FormLogic.LABEL_POSITION_DEFAULT || FormLogic.LABEL_POSITIONS.indexOf(val) === -1) {
                delete fields[i].config.label_position;
            } else {
                fields[i].config.label_position = val;
            }
            markDirty(); renderFields(); updatePreview();
        }
        function setNoteStyle(i, val) {
            if (!fields[i].config || typeof fields[i].config !== 'object') fields[i].config = {};
            fields[i].config.note_style = FormLogic.NOTE_STYLES.indexOf(val) !== -1
                ? val : FormLogic.NOTE_STYLE_DEFAULT;
            markDirty(); renderFields(); updatePreview();
        }
        function setNoteBody(i, val) {
            if (!fields[i].config || typeof fields[i].config !== 'object') fields[i].config = {};
            // Empty is absent, not an empty string — the service does the same on
            // the way in, so a one-line note keeps a small config.
            const body = String(val == null ? '' : val).trim();
            if (body === '') delete fields[i].config.note_body;
            else fields[i].config.note_body = body;
            markDirty(); updatePreview();
        }
        function updateLabel(i, val)    { fields[i].label = val;       markDirty(); updatePreview(); }
        function toggleRequired(i, val) { fields[i].is_required = val; markDirty(); updatePreview(); }
        // #1290 — Ed: "if you delete something it would be good if there was a
        // confirm box". Nothing is committed until Save, which is why there was
        // no confirmation here; but a mis-tap still loses the field's label,
        // its options and its visibility rule, and on a phone the delete icon
        // sits a few pixels from the Required checkbox. The dialog says both of
        // the things that make it safe to answer: existing answers are KEPT
        // (save_form retires a removed field rather than deleting it), and
        // nothing is written until you save.
        async function deleteField(i) {
            const goneKey = fields[i]._key;
            const label   = (fields[i].label || '').trim() || window.t('forms.field.untitled_field');

            // Count the rules on OTHER fields that point at this one. They are
            // silently dropped below, and until now nothing ever said so —
            // which is the part of this action a person cannot see coming.
            let refs = 0;
            fields.forEach((f, fi) => {
                if (fi === i) return;
                const vif = f.config && f.config.visible_if;
                if (!vif || !vif.rules) return;
                refs += vif.rules.filter(r => r._ref === goneKey).length;
            });

            const message = refs === 0
                ? window.t('forms.field.remove_confirm_message', { label })
                : window.t(refs === 1 ? 'forms.field.remove_confirm_refs'
                                      : 'forms.field.remove_confirm_refs_plural', { label, n: refs });

            const ok = await showConfirm({
                title:   window.t('forms.field.remove_confirm_title'),
                message: message,
                okLabel: window.t('forms.field.remove_confirm_ok'),
                okClass: 'danger'
            });
            if (!ok) return;

            fields.splice(i, 1);
            // Drop any condition that pointed at it, so nothing is left referring to a
            // question that is no longer on the form.
            fields.forEach(f => {
                const vif = f.config && f.config.visible_if;
                if (!vif) return;
                vif.rules = vif.rules.filter(r => r._ref !== goneKey);
                if (!vif.rules.length) delete f.config.visible_if;
            });
            markDirty(); renderFields(); updatePreview();
        }
        /* GH #190 phase 4: an answer that COUNTS AS AN EXCEPTION in a task's evidence -
           "Warning" or "Failure" on a check. Held in config.exception_values, by the
           option's text, and kept in step when an option is renamed or removed. */
        function isExceptionOption(f, opt) {
            const ev = f.config && Array.isArray(f.config.exception_values) ? f.config.exception_values : [];
            return opt !== '' && ev.indexOf(opt) !== -1;
        }
        function setExceptionOption(fi, oi, on) {
            const f = fields[fi];
            const opt = f.options[oi] || '';
            if (!opt) return;
            if (!f.config || typeof f.config !== 'object') f.config = {};
            const ev = Array.isArray(f.config.exception_values) ? f.config.exception_values.filter(v => v !== opt) : [];
            if (on) ev.push(opt);
            if (ev.length) f.config.exception_values = ev; else delete f.config.exception_values;
            markDirty();
        }
        /* ══ GH #160 Part D: option values and Calculated questions ═══════════
           A line points at another question by its builder _key (_field, _times),
           exactly as a condition does (_ref): ids change when a question is new,
           and calcLinesForSave() turns them into ids or "idx:N" on the way out. */
        const FormCalcBuilder = { valueTypes: ['dropdown', 'radio'], kinds: ['fixed', 'option', 'grid', 'item', 'chosen'] };
        let calcItems = null;   // catalogue items with a price, for a bundle line

        function setOptionValue(fi, oi, val) {
            const f = fields[fi];
            const opt = f.options[oi] || '';
            if (!opt) return;
            if (!f.config || typeof f.config !== 'object') f.config = {};
            const ov = (f.config.option_values && typeof f.config.option_values === 'object') ? f.config.option_values : {};
            val = String(val || '').trim().replace(',', '.');
            if (val === '') delete ov[opt]; else ov[opt] = val;
            if (Object.keys(ov).length) f.config.option_values = ov; else delete f.config.option_values;
            markDirty(); updatePreview();
        }

        async function ensureCalcItems() {
            if (calcItems !== null) return;
            calcItems = [];
            try {
                const data = await (await fetch(API_BASE + 'get_forms.php')).json();
                calcItems = (data.forms || data.data || []).filter(x => x.catalogue_price !== null && x.catalogue_price !== undefined && x.catalogue_price !== '')
                    .map(x => ({ id: Number(x.id), title: x.title, label: x.catalogue_price_label || '', currency: x.catalogue_currency || Money.def() }))
                    .sort((a, b) => String(a.title).localeCompare(String(b.title)));
            } catch (e) { calcItems = []; }
            renderFields();
        }

        function calcLines(f) {
            if (!f.config || typeof f.config !== 'object') f.config = {};
            if (!Array.isArray(f.config.calc_lines)) f.config.calc_lines = [];
            return f.config.calc_lines;
        }

        /** The questions a line may point at: of the right types, labelled, not the total itself. */
        function calcQuestionOptions(self, types, selKey, blankLabel) {
            const opts = fields.filter(x => x !== self && types.indexOf(x.field_type) !== -1 && x.label.trim())
                .map(x => `<option value="${escAttr(x._key)}"${x._key === selKey ? ' selected' : ''}>${esc(x.label)}</option>`).join('');
            return (blankLabel !== null ? `<option value="">${esc(blankLabel)}</option>` : '') + opts;
        }

        function calcSettingsHtml(f, i) {
            if (calcItems === null) ensureCalcItems();
            const cfg = f.config || {};
            const lines = calcLines(f).map((l, n) => {
                const kindSel = `<select onchange="setCalcLine(${i}, ${n}, 'kind', this.value)">${FormCalcBuilder.kinds.map(k =>
                    `<option value="${k}"${l.kind === k ? ' selected' : ''}>${esc(window.t('forms.calc.kind_' + k))}</option>`).join('')}</select>`;
                const times = `<span class="calc-x">&times;</span><select title="${escAttr(window.t('forms.calc.times_title'))}" onchange="setCalcLine(${i}, ${n}, '_times', this.value)">${calcQuestionOptions(f, ['number'], l._times || '', window.t('forms.calc.times_one'))}</select>`;
                let body = '';
                if (l.kind === 'fixed') {
                    body = `<input type="text" inputmode="decimal" class="calc-amount" value="${escAttr(l.amount || '')}" placeholder="${escAttr(window.t('forms.calc.amount_ph'))}" onchange="setCalcLine(${i}, ${n}, 'amount', this.value)">${times}`;
                } else if (l.kind === 'option') {
                    body = `<select onchange="setCalcLine(${i}, ${n}, '_field', this.value)">${calcQuestionOptions(f, FormCalcBuilder.valueTypes, l._field || '', window.t('forms.calc.choose_question'))}</select>${times}`;
                } else if (l.kind === 'grid') {
                    const grid = fields.find(x => x._key === l._field);
                    const numCols = grid ? FormLogic.gridLiveColumns(grid).filter(c => c.type === 'number') : [];
                    const colOpts = (sel, blank) => (blank !== null ? `<option value="">${esc(blank)}</option>` : '')
                        + numCols.map(c => `<option value="${c.id}"${String(c.id) === String(sel || '') ? ' selected' : ''}>${esc(c.label)}</option>`).join('');
                    body = `<select onchange="setCalcLine(${i}, ${n}, '_field', this.value)">${calcQuestionOptions(f, ['grid'], l._field || '', window.t('forms.calc.choose_table'))}</select>`
                         + `<select title="${escAttr(window.t('forms.calc.value_col'))}" onchange="setCalcLine(${i}, ${n}, 'value_col', this.value)">${colOpts(l.value_col, window.t('forms.calc.value_col'))}</select>`
                         + `<span class="calc-x">&times;</span><select title="${escAttr(window.t('forms.calc.qty_col'))}" onchange="setCalcLine(${i}, ${n}, 'qty_col', this.value)">${colOpts(l.qty_col, window.t('forms.calc.qty_col_none'))}</select>`;
                } else if (l.kind === 'chosen') {
                    // GH #647: no question to pick - the price of the catalogue item the request came through.
                    body = `<span class="calc-chosen-note">${esc(window.t('forms.calc.chosen_note'))}</span>${times}`;
                } else if (l.kind === 'item') {
                    const items = calcItems || [];
                    const known = items.some(x => x.id === Number(l.form_id));
                    body = `<select onchange="setCalcLine(${i}, ${n}, 'form_id', this.value)"><option value="">${esc(window.t('forms.calc.choose_item'))}</option>`
                         + (l.form_id && !known ? `<option value="${Number(l.form_id)}" selected>#${Number(l.form_id)}</option>` : '')
                         + items.map(x => `<option value="${x.id}"${x.id === Number(l.form_id) ? ' selected' : ''}>${esc(x.title)}${x.label ? ' - ' + esc(x.label) : ''}</option>`).join('')
                         + `</select><span class="calc-x">&times;</span><input type="text" inputmode="decimal" class="calc-qty" value="${escAttr(l.qty || '1')}" title="${escAttr(window.t('forms.calc.qty'))}" onchange="setCalcLine(${i}, ${n}, 'qty', this.value)">${times}`;
                }
                return `<div class="calc-line">${kindSel}${body}<button type="button" class="option-remove" onclick="removeCalcLine(${i}, ${n})" title="${escAttr(window.t('forms.calc.remove_line'))}"${calcLines(f).length === 1 ? ' disabled' : ''}>&times;</button></div>`;
            }).join('');
            return `
                <div class="field-options field-calc-settings">
                    <div class="field-options-label">${esc(window.t('forms.calc.adds_up'))}</div>
                    ${lines}
                    <button class="add-option-btn" onclick="addCalcLine(${i})">${esc(window.t('forms.calc.add_line'))}</button>
                    <div class="calc-foot">
                        <label>${esc(window.t('forms.calc.currency'))} <select class="calc-currency" data-calc-currency="${i}" onchange="setCalcCurrency(${i}, this.value)"></select></label>
                        <label class="field-required-toggle"><input type="checkbox" ${cfg.calc_hide ? '' : 'checked'} onchange="setCalcShown(${i}, this.checked)"> ${esc(window.t('forms.calc.show'))}</label>
                    </div>
                    <small class="calc-hint">${esc(window.t('forms.calc.hint'))}</small>
                </div>`;
        }

        /** Fill the currency selects once the cards are on the page (Money.fill needs the element). */
        function fillCalcCurrencies() {
            document.querySelectorAll('select[data-calc-currency]').forEach(sel => {
                const f = fields[Number(sel.dataset.calcCurrency)];
                if (f) Money.fill(sel, (f.config && f.config.calc_currency) || Money.def());
            });
        }

        function setCalcLine(i, n, key, val) {
            const l = calcLines(fields[i])[n];
            if (!l) return;
            if (key === 'kind') {
                calcLines(fields[i])[n] = { kind: val };
                if (val === 'item') calcLines(fields[i])[n].qty = '1';
                markDirty(); renderFields(); updatePreview();
                return;
            }
            if (key === 'amount' || key === 'qty') val = String(val || '').trim().replace(',', '.');
            if (val === '' || val === null) delete l[key]; else l[key] = val;
            if (key === '_field' && l.kind === 'grid') { delete l.value_col; delete l.qty_col; }
            markDirty();
            if (key === '_field') renderFields();
            updatePreview();
        }
        function addCalcLine(i) { calcLines(fields[i]).push({ kind: 'fixed', amount: '' }); markDirty(); renderFields(); }
        function removeCalcLine(i, n) { const ls = calcLines(fields[i]); if (ls.length > 1) ls.splice(n, 1); markDirty(); renderFields(); updatePreview(); }
        function setCalcCurrency(i, code) { fields[i].config.calc_currency = code; markDirty(); updatePreview(); }
        function setCalcShown(i, on) { if (on) delete fields[i].config.calc_hide; else fields[i].config.calc_hide = true; markDirty(); updatePreview(); }

        /** Stored ids -> builder _keys, on load (the twin of rehydrateRuleRefs). */
        function rehydrateCalcRefs(list) {
            const keyById = {};
            list.forEach(f => { if (f.id) keyById[f.id] = f._key; });
            list.forEach(f => {
                const ls = (f.config && Array.isArray(f.config.calc_lines)) ? f.config.calc_lines : [];
                ls.forEach(l => {
                    if (l.field) { l._field = keyById[parseInt(l.field, 10)]; delete l.field; }
                    if (l.times) { l._times = keyById[parseInt(l.times, 10)]; delete l.times; }
                });
            });
        }

        /** Builder _keys -> ids, or "idx:N" for a question created by this same save. A line pointing nowhere keeps its kind, so the server says what is missing. */
        function calcLinesForSave(f, payloadFields) {
            const posByKey = {};
            payloadFields.forEach((pf, n) => { posByKey[pf._key] = n; });
            const ref = key => { const pos = posByKey[key]; if (pos === undefined) return null; const t = payloadFields[pos]; return t.id ? t.id : ('idx:' + pos); };
            return calcLines(f).map(l => {
                const out = {};
                Object.keys(l).forEach(k => { if (k !== '_field' && k !== '_times') out[k] = l[k]; });
                if (l._field) out.field = ref(l._field);
                if (l._times) { const t = ref(l._times); if (t !== null) out.times = t; }
                if (out.value_col) out.value_col = Number(out.value_col);
                if (out.qty_col) out.qty_col = Number(out.qty_col);
                if (out.form_id) out.form_id = Number(out.form_id);
                return out;
            });
        }

        function addOption(fi) {
            fields[fi].options.push('');
            markDirty(); renderFields();
            setTimeout(() => {
                const items = document.querySelectorAll(`.field-item[data-index="${fi}"] .option-item input[type="text"]:not(.option-value)`);
                if (items.length) items[items.length - 1].focus();
            }, 50);
        }
        function updateOption(fi, oi, val) {
            const was = fields[fi].options[oi];
            const ev = fields[fi].config && fields[fi].config.exception_values;
            if (Array.isArray(ev) && ev.indexOf(was) !== -1) ev[ev.indexOf(was)] = val;   // the tick follows a renamed option
            // GH #160 Part D: and so does its value - option values are keyed by the option's text.
            const ov = fields[fi].config && fields[fi].config.option_values;
            if (ov && was !== val && Object.prototype.hasOwnProperty.call(ov, was)) { ov[val] = ov[was]; delete ov[was]; }
            fields[fi].options[oi] = val;
            markDirty(); updatePreview();
        }
        // #1290 — Ed asked for the confirm on dropdown options too.
        // ⚠️ NOT on a blank one. Adding an option creates an empty row, and
        // "+ Add option" then "×" is a normal thing to do a second after
        // doing it by accident — a dialog there is a nag guarding nothing,
        // and a dialog people learn to dismiss without reading stops
        // protecting the case that matters. An option with text typed into
        // it is the one worth asking about.
        async function removeOption(fi, oi) {
            const opt = (fields[fi].options[oi] || '').trim();
            if (opt) {
                const ok = await showConfirm({
                    title:   window.t('forms.field.remove_option_confirm_title'),
                    message: window.t('forms.field.remove_option_confirm_message', { label: opt }),
                    okLabel: window.t('forms.field.remove_confirm_ok'),
                    okClass: 'danger'
                });
                if (!ok) return;
            }
            const ev = fields[fi].config && fields[fi].config.exception_values;
            if (Array.isArray(ev)) fields[fi].config.exception_values = ev.filter(v => v !== opt);
            const ovr = fields[fi].config && fields[fi].config.option_values;
            if (ovr) delete ovr[opt];   // GH #160 Part D
            fields[fi].options.splice(oi, 1);
            markDirty(); renderFields(); updatePreview();
        }
        function onOptionKeydown(e, fi, oi) {
            if (e.key === 'Enter') {
                e.preventDefault();
                fields[fi].options[oi] = e.target.value;
                addOption(fi);
            }
        }

        // ===== Field drag & drop =====
        let dragFieldIndex = null;
        function onFieldDragStart(e, i) {
            if (!fieldDragAllowed) { e.preventDefault(); return; }
            dragFieldIndex = i;
            e.dataTransfer.effectAllowed = 'move';
            e.dataTransfer.setData('text/plain', 'field');
            requestAnimationFrame(() => {
                const item = document.querySelector(`.field-item[data-index="${i}"]`);
                if (item) item.classList.add('dragging');
            });
        }
        function onFieldDragEnd(e) {
            dragFieldIndex = null;
            document.querySelectorAll('.field-item').forEach(el => {
                el.classList.remove('dragging', 'drag-over-top', 'drag-over-bottom');
            });
        }
        function onFieldDragOver(e, i) {
            if (dragFieldIndex === null || dragFieldIndex === i) return;
            e.preventDefault();
            e.dataTransfer.dropEffect = 'move';
            const rect = e.currentTarget.getBoundingClientRect();
            const midY = rect.top + rect.height / 2;
            document.querySelectorAll('.field-item').forEach(el => {
                el.classList.remove('drag-over-top', 'drag-over-bottom');
            });
            e.currentTarget.classList.add(e.clientY < midY ? 'drag-over-top' : 'drag-over-bottom');
        }
        function onFieldDrop(e, i) {
            e.preventDefault();
            if (dragFieldIndex === null || dragFieldIndex === i) return;
            const rect = e.currentTarget.getBoundingClientRect();
            const midY = rect.top + rect.height / 2;
            let targetIndex = e.clientY < midY ? i : i + 1;
            if (dragFieldIndex < targetIndex) targetIndex--;
            const [moved] = fields.splice(dragFieldIndex, 1);
            fields.splice(targetIndex, 0, moved);
            dragFieldIndex = null;
            pruneInvalidConditions();
            markDirty(); renderFields(); updatePreview();
        }

        /**
         * Drop any condition that now points at a LATER question.
         *
         * Dragging is the only way to create one: a condition can only ever be built
         * against an earlier field, but moving either field can invert that. The
         * server rejects a forwards reference, so without this a reorder would fail
         * to save with a message about a question the user wasn't thinking about.
         * Dropping it is the honest outcome — the rule genuinely can't be answered
         * before it is needed.
         */
        function pruneInvalidConditions() {
            const posByKey = {};
            fields.forEach((f, i) => { posByKey[f._key] = i; });
            let dropped = 0;
            fields.forEach((f, i) => {
                const vif = f.config && f.config.visible_if;
                if (!vif) return;
                const before = vif.rules.length;
                vif.rules = vif.rules.filter(r => {
                    const pos = posByKey[r._ref];
                    return pos !== undefined && pos < i;
                });
                dropped += before - vif.rules.length;
                if (!vif.rules.length) delete f.config.visible_if;
            });
            if (dropped) showToast(window.t('forms.cond.dropped_forward', { count: dropped }), 'error');
        }

        // ===== Option drag & drop =====
        let dragOptFieldIndex = null;
        let dragOptIndex = null;
        function onOptDragStart(e, fi, oi) {
            if (!optDragAllowed) { e.preventDefault(); return; }
            e.stopPropagation();
            dragOptFieldIndex = fi;
            dragOptIndex = oi;
            e.dataTransfer.effectAllowed = 'move';
            e.dataTransfer.setData('text/plain', 'option');
            requestAnimationFrame(() => e.currentTarget.classList.add('dragging'));
        }
        function onOptDragEnd(e) {
            dragOptFieldIndex = null;
            dragOptIndex = null;
            document.querySelectorAll('.option-item').forEach(el => {
                el.classList.remove('dragging', 'drag-over-top', 'drag-over-bottom');
            });
        }
        function onOptDragOver(e, fi, oi) {
            if (dragOptFieldIndex !== fi || dragOptIndex === null || dragOptIndex === oi) return;
            e.preventDefault();
            e.stopPropagation();
            e.dataTransfer.dropEffect = 'move';
            const rect = e.currentTarget.getBoundingClientRect();
            const midY = rect.top + rect.height / 2;
            e.currentTarget.closest('.field-options').querySelectorAll('.option-item').forEach(el => {
                el.classList.remove('drag-over-top', 'drag-over-bottom');
            });
            e.currentTarget.classList.add(e.clientY < midY ? 'drag-over-top' : 'drag-over-bottom');
        }
        function onOptDrop(e, fi, oi) {
            e.preventDefault();
            e.stopPropagation();
            if (dragOptFieldIndex !== fi || dragOptIndex === null || dragOptIndex === oi) return;
            const rect = e.currentTarget.getBoundingClientRect();
            const midY = rect.top + rect.height / 2;
            let targetIndex = e.clientY < midY ? oi : oi + 1;
            if (dragOptIndex < targetIndex) targetIndex--;
            const opts = fields[fi].options;
            const [moved] = opts.splice(dragOptIndex, 1);
            opts.splice(targetIndex, 0, moved);
            dragOptFieldIndex = null;
            dragOptIndex = null;
            markDirty(); renderFields(); updatePreview();
        }

        // ===== Preview =====
        function updatePreview() {
            const title = document.getElementById('formTitle').value || window.t('forms.preview.untitled_form');
            const desc = document.getElementById('formDesc').value;
            const preview = document.getElementById('previewContent');
            if (fields.length === 0) {
                preview.innerHTML = '<p class="preview-empty">' + esc(window.t('forms.editor.preview_empty')) + '</p>';
                return;
            }
            const alignClass = 'align-' + logoAlignment;
            let html = `<img src="<?php echo htmlspecialchars(brandingLogoUrl()); ?>" alt="${escAttr(window.t('forms.preview.logo_alt'))}" class="preview-logo ${alignClass}">`;
            html += `<p class="preview-title">${esc(title)}</p>`;
            if (desc) html += `<p class="preview-desc">${esc(desc)}</p>`;
            /* 🔑 ONE wrap for every field type, the same trick forms/fill.php uses:
               the width is applied HERE, once, so it covers all eleven types and
               any added later. Applying it inside the switch would be eleven edits
               and the twelfth type would silently render full width. */
            /* ⚠️ NO LAYOUT ARGUMENT, deliberately. The other two surfaces render
               a form as saved; this one renders what is being edited right now —
               a field dragged, added or re-widthed a second ago is in `fields`
               and cannot be in a layout the server resolved before the edit. The
               pool IS the layout while the simple builder is open.

               🔴 When the full-screen designer lands and forms start carrying
               explicit layouts, this builder must not open one it cannot
               represent — see docs/design/form-designer.md §6. Passing the stored
               layout here would paper over that and show an author a layout their
               next Save would destroy. */
            html += '<div class="preview-grid">' + FormRender.render(fields, {
                name: 'builder preview',
                /* ctx.width, not ctx.wrapAttrs: the preview has no conditional
                   visibility to drive, so it takes the shared width decision
                   without the data-wrap-id the two live surfaces need. */
                field: (f, ctx) => {
                    const body = previewBody(f);
                    /* data-label-pos, but still not data-wrap-id: the preview has
                       no conditional visibility to drive, and it DOES have to show
                       the author where their labels will sit. */
                    const pos = ctx.labelPosition === 'above' ? '' : ` data-label-pos="${escAttr(ctx.labelPosition)}"`;
                    return body ? `<div class="preview-slot" data-width="${ctx.width}"${pos}>${body}</div>` : null;
                }
            }) + '</div>';
            preview.innerHTML = html;
        }

        /** One disabled cell in the preview's sample row, by column type. */
        function gridPreviewCell(c) {
            switch (c.type) {
                case 'number':   return '<input type="number" disabled>';
                case 'datetime': return '<input type="date" disabled>';
                case 'checkbox': return '<input type="checkbox" disabled>';
                case 'dropdown': return '<select disabled><option></option>'
                                      + (c.options || []).map(o => `<option>${esc(o)}</option>`).join('') + '</select>';
                case 'radio':    return (c.options || []).map(o =>
                                        `<label class="grid-radio"><input type="radio" disabled> ${esc(o)}</label>`).join('');
                default:         return '<input type="text" disabled>';
            }
        }

        /* The markup for one field in the preview, WITHOUT its width wrapper.
           Every branch returns; none of them touches anything outside itself. */
        function previewBody(f) {
            const reqStar = f.is_required ? '<span class="required-star">*</span>' : '';
            const label = esc(f.label || window.t('forms.field.untitled_field'));
            // Conditional fields are SHOWN here, with a marker, rather than
            // evaluated. Nothing has been answered in a preview, so every
            // condition would be false and the form would look broken — the
            // author needs to see what they have built, not an empty page.
            const condFlag = (f.config && f.config.visible_if && f.config.visible_if.rules.length)
                ? `<span class="preview-cond" title="${escAttr(window.t('forms.preview.conditional_hint'))}">${esc(window.t('forms.preview.conditional'))}</span>` : '';
            switch (f.field_type) {
                case 'section':
                    return `<div class="preview-section"><h3>${label}</h3>${condFlag}</div>`;
                case 'grid': {
                    /* A table question in the preview: the headings and ONE
                       empty row, so an author sees the shape without the preview
                       pretending somebody has started filling it in. Retired
                       columns are not drawn — nobody will be asked them again. */
                    const gcols = FormLogic.gridLiveColumns(f);
                    if (!gcols.length) {
                        return `<div class="preview-field"><label>${label}${condFlag}</label>
                            <div class="form-table-empty">${esc(window.t('forms.grid.no_columns'))}</div></div>`;
                    }
                    return `<div class="preview-field"><label>${label}${condFlag}</label>
                        <div class="form-table-wrap">
                            <table class="form-table">
                                <thead><tr>${gcols.map(c => `<th>${esc(c.label)}${c.required ? '<span class="required-star">*</span>' : ''}</th>`).join('')}</tr></thead>
                                <tbody><tr>${gcols.map(c => `<td>${gridPreviewCell(c)}</td>`).join('')}</tr></tbody>
                            </table>
                        </div>
                        <div class="form-table-actions"><button type="button" class="btn btn-secondary btn-sm" disabled>${esc(window.t('forms.grid.add_row'))}</button></div>
                    </div>`;
                }
                case 'image': {
                    /* The builder sits two levels down, hence the different
                       base. An image with nothing uploaded yet shows its empty
                       state rather than a broken picture — which is the normal
                       state of a block the author has just added. */
                    const imgSrc = FormLogic.imageUrl(f, '<?php echo BASE_URL; ?>');
                    if (!imgSrc) {
                        return `<div class="form-image is-empty">${esc(window.t('forms.image.none'))}${condFlag}</div>`;
                    }
                    const imgPct = FormLogic.imageMaxWidth(f);
                    return `<div class="form-image"${imgPct === 100 ? '' : ` data-image-max="${imgPct}"`}>
                        <img src="${escAttr(imgSrc)}" alt="${escAttr(f.label || '')}">${condFlag}
                    </div>`;
                }
                case 'note': {
                    /* The same markup and the same shared stylesheet the two
                       live surfaces use, so an author previewing a note sees
                       what a customer will actually see — not an approximation
                       of it drawn by a third set of rules. */
                    const noteBody = FormLogic.noteBody(f);
                    return `<div class="form-note" data-note-style="${escAttr(FormLogic.noteStyle(f))}">
                        <p class="form-note-title">${label}${condFlag}</p>
                        ${noteBody ? `<p class="form-note-body">${esc(noteBody)}</p>` : ''}
                    </div>`;
                }
                case 'file':
                    // #625: the control as the person will see it, switched off.
                    return `<div class="preview-field"><label>${label}${reqStar}${condFlag}</label>`
                         + FormFiles.html(f).replace('class="form-files-add"', 'class="form-files-add" disabled') + `</div>`;
                case 'calculated':
                    // GH #160 Part D: worked out as the person answers; the preview has no answers yet.
                    return `<div class="preview-field"><label>${label}${condFlag}</label><output class="form-calc">-</output>`
                         + (FormLogic.calcShown(f) ? '' : `<small style="color:var(--text-faint, #999)">${esc(window.t('forms.calc.hidden_note'))}</small>`) + `</div>`;
                case 'text':
                    return `<div class="preview-field"><label>${label}${reqStar}${condFlag}</label><input type="text" disabled placeholder="${escAttr(window.t('forms.preview.text_ph'))}"></div>`;
                case 'textarea':
                    return `<div class="preview-field"><label>${label}${reqStar}${condFlag}</label><textarea disabled placeholder="${escAttr(window.t('forms.preview.textarea_ph'))}"></textarea></div>`;
                case 'email':
                    return `<div class="preview-field"><label>${label}${reqStar}${condFlag}</label><input type="email" disabled placeholder="${escAttr(window.t('forms.preview.email_ph'))}"></div>`;
                case 'number':
                    return `<div class="preview-field"><label>${label}${reqStar}${condFlag}</label><input type="number" disabled placeholder="${escAttr(window.t('forms.preview.number_ph'))}"></div>`;
                case 'lookup':
                    // Preview only — the real control searches live records.
                    // ⚠️ This branch used to do `html += ...; break;` inside a
                    // .map() where every other branch returns — so a lookup was
                    // INVISIBLE in the preview. `html += fields.map(...)` reads
                    // html BEFORE running the map, so the append made during it
                    // was overwritten by the assignment that followed. The field
                    // did not move or render wrong; it silently vanished.
                    return `<div class="preview-field"><label>${label}${reqStar}${condFlag}</label><input type="text" disabled placeholder="${escAttr(window.t('forms.fill.lookup_placeholder'))}"></div>`;
                case 'datetime': {
                    const m = dateModeOf(f);
                    const t = m === 'time' ? 'time' : (m === 'datetime' ? 'datetime-local' : 'date');
                    return `<div class="preview-field"><label>${label}${reqStar}${condFlag}</label><input type="${t}" disabled></div>`;
                }
                case 'checkbox':
                    return `<div class="preview-field"><div class="checkbox-row"><input type="checkbox" disabled> <label>${label}${reqStar}${condFlag}</label></div></div>`;
                case 'dropdown': {
                    const opts = (f.options || []).filter(o => o).map(o => `<option>${esc(o)}</option>`).join('');
                    return `<div class="preview-field"><label>${label}${reqStar}${condFlag}</label><select disabled><option value="">${esc(window.t('forms.preview.select_ph'))}</option>${opts}</select></div>`;
                }
                case 'radio': {
                    const items = (f.options || []).filter(o => o).map(o =>
                        `<div class="checkbox-row"><input type="radio" disabled> <label>${esc(o)}</label></div>`).join('');
                    return `<div class="preview-field"><label>${label}${reqStar}${condFlag}</label>${items || '<small style="color:var(--text-faint, #999)">' + esc(window.t('forms.preview.no_options')) + '</small>'}</div>`;
                }
                case 'checkboxes': {
                    const items = (f.options || []).filter(o => o).map(o =>
                        `<div class="checkbox-row"><input type="checkbox" disabled> <label>${esc(o)}</label></div>`).join('');
                    return `<div class="preview-field"><label>${label}${reqStar}${condFlag}</label>${items || '<small style="color:var(--text-faint, #999)">' + esc(window.t('forms.preview.no_options')) + '</small>'}</div>`;
                }
                default:
                    return '';
            }
        }

        // ===== Save =====
        // Returns a Promise<boolean> indicating success — callers like
        // createNewVersion() chain a save before forking so the new
        // version snapshot reflects exactly what the user sees.
        async function saveForm() {
            const title = document.getElementById('formTitle').value.trim();
            if (!title) { showToast(window.t('forms.save.need_title'), 'error'); return false; }
            const validFields = fields.filter(f => f.label.trim());
            // The catalogue card (GH #348).
            const cardOut = cardPayload();
            // A catalogue item - a mouse at a price - may ask nothing: requesting it IS
            // the request. A form that is not an item still needs a question, so an
            // empty form is not saved by mistake.
            const isItem = !!cardOut && (cardOut.catalogue_price !== '' || cardOut.catalogue_summary !== '' || cardOut.catalogue_image_path !== '');
            if (validFields.length === 0 && !isItem) {
                showToast(window.t(CARD_READY ? 'forms.save.need_field_or_item' : 'forms.save.need_field'), 'error');
                return false;
            }
            // A price the server would refuse, said here.
            if (cardOut && cardOut.catalogue_price !== '' && (isNaN(Number(cardOut.catalogue_price)) || Number(cardOut.catalogue_price) < 0)) {
                switchFormTab('catalogue');
                showToast(window.t('forms.card.price_invalid'), 'error');
                return false;
            }
            const payload = {
                title: title,
                description: document.getElementById('formDesc').value.trim(),
                fields: validFields.map(f => ({
                    // THE important line. Sending the id back is what lets the server
                    // update this exact field instead of whatever now sits in this
                    // position — which is how a reorder used to re-point every
                    // historical answer at the wrong question. null = a new field.
                    id: f.id || null,
                    field_type: f.field_type,
                    label: f.label.trim(),
                    // hasOptions() covers dropdown + radio + checkboxes
                    // (the legacy single 'checkbox' has no options).
                    // Without this the new types from #441 would lose
                    // their options on save.
                    options: hasOptions(f.field_type) ? f.options.filter(o => o && o.trim()) : null,
                    is_required: (f.is_required && !isSection(f.field_type)) ? 1 : 0,
                    config: buildRulesForSave(f, validFields)
                }))
            };
            if (currentFormId) payload.id = currentFormId;
            // #95. Only sent when something has actually been configured — the
            // service treats an absent key as "leave whatever is stored alone",
            // so a form whose action lists were never opened is never rewritten.
            const faOut = faPayload();
            if (faOut !== null) payload.submission_actions = faOut;
            if (cardOut) Object.assign(payload, cardOut);
            try {
                const res = await fetch(API_BASE + 'save_form.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload)
                });
                const data = await res.json();
                if (data.success) {
                    if (!currentFormId) {
                        currentFormId = data.form_id;
                        // Promote the URL from /forms/edit/ to /forms/edit/?id=N
                        // so a refresh keeps the user in the same form.
                        history.replaceState(null, '', './?id=' + currentFormId);
                        document.getElementById('editorTitle').textContent = window.t('forms.editor.title_edit');
                    }
                    clearDirty();
                    showToast(window.t('forms.toast.form_saved'));
                    // Reload so the version pill / modified-by reflect
                    // the latest values from the DB.
                    loadFormForEdit(currentFormId);
                    return true;
                }
                showToast(window.t('forms.toast.error_prefix', { message: data.error }), 'error');
                return false;
            } catch (e) {
                showToast(window.t('forms.toast.save_failed'), 'error');
                return false;
            }
        }

        // ===== Settings (logo alignment for preview) =====
        async function loadSettings() {
            try {
                const res = await fetch(API_BASE + 'get_settings.php');
                const data = await res.json();
                if (data.success && data.settings) {
                    logoAlignment = data.settings.logo_alignment || 'center';
                }
            } catch (e) {
                // Defaults stand
            }
        }

        // ===== Utility =====
        function esc(text) {
            if (!text) return '';
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }

        // ===== AI Assist (streaming SSE) =====
        // Two flavours, switched at modal-open time based on whether
        // there's already a form to modify:
        //  - NEW mode: user describes the form they want, AI builds
        //    it from scratch.
        //  - EDIT mode: user describes a CHANGE, AI receives the
        //    current form as context and returns an updated copy.
        // The backend (ai_generate.php) keys off whether current_form
        // is sent in the payload — see #439.
        let aiAbortController = null;

        // True when there's enough form content to treat the AI call
        // as an edit rather than a fresh build.
        function isEditingExistingForm() {
            const hasFields = fields.length > 0;
            const hasTitle  = (document.getElementById('formTitle').value || '').trim() !== '';
            return hasFields || hasTitle;
        }

        // Suggested-prompt lists shown inside the modal. Swapped at
        // open-time so the user sees relevant ideas for the mode
        // they're in.
        const AI_EXAMPLES_NEW = [
            { label: window.t('forms.ai.ex_new1_label'), text: window.t('forms.ai.ex_new1_text') },
            { label: window.t('forms.ai.ex_new2_label'), text: window.t('forms.ai.ex_new2_text') },
            { label: window.t('forms.ai.ex_new3_label'), text: window.t('forms.ai.ex_new3_text') },
        ];
        const AI_EXAMPLES_EDIT = [
            { label: window.t('forms.ai.ex_edit1_label'), text: window.t('forms.ai.ex_edit1_text') },
            { label: window.t('forms.ai.ex_edit2_label'), text: window.t('forms.ai.ex_edit2_text') },
            { label: window.t('forms.ai.ex_edit3_label'), text: window.t('forms.ai.ex_edit3_text') },
            { label: window.t('forms.ai.ex_edit4_label'), text: window.t('forms.ai.ex_edit4_text') },
            { label: window.t('forms.ai.ex_edit5_label'), text: window.t('forms.ai.ex_edit5_text') },
        ];

        function openAiModal() {
            const editing = isEditingExistingForm();

            // Toggle modal copy to match the mode.
            document.getElementById('aiModalTitle').innerHTML = '<span class="ai-sparkle">&#10024;</span> ' + escHtml(editing
                ? window.t('forms.ai.title_edit')
                : window.t('forms.ai.title_new'));
            document.getElementById('aiPromptLabel').textContent = editing
                ? window.t('forms.ai.prompt_edit')
                : window.t('forms.ai.prompt_new');
            const ta = document.getElementById('aiDescription');
            ta.placeholder = editing
                ? window.t('forms.ai.ta_ph_edit')
                : window.t('forms.ai.ta_ph_new');
            document.getElementById('aiHint').textContent = editing
                ? window.t('forms.ai.hint_edit')
                : window.t('forms.ai.hint_new');

            // Swap the suggested-prompt list.
            const list = document.getElementById('aiExamplesList');
            const examples = editing ? AI_EXAMPLES_EDIT : AI_EXAMPLES_NEW;
            list.innerHTML = examples.map(e =>
                `<li class="ai-example" data-text="${escAttr(e.text)}">${escHtml(e.label)}</li>`
            ).join('');
            // (Re-)wire each example. We re-bind on every open because
            // the list contents change between modes.
            document.querySelectorAll('.ai-example').forEach(el => {
                el.addEventListener('click', () => {
                    document.getElementById('aiDescription').value = el.dataset.text || '';
                    document.getElementById('aiDescription').focus();
                });
            });

            document.getElementById('aiModal').classList.add('active');
            ta.value = '';
            setTimeout(() => ta.focus(), 50);
            resetAiProgress();
        }

        // Small attribute escape helper for the example data-text values
        // (the existing esc() is fine for inner-text but we need quote
        // escaping for attribute values).
        function escAttr(s) {
            return String(s == null ? '' : s)
                .replace(/&/g, '&amp;')
                .replace(/"/g, '&quot;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;');
        }
        function escHtml(s) {
            const d = document.createElement('div');
            d.textContent = s == null ? '' : String(s);
            return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }
        function closeAiModal() {
            if (aiAbortController) { aiAbortController.abort(); aiAbortController = null; }
            document.getElementById('aiModal').classList.remove('active');
        }
        function resetAiProgress() {
            const prog = document.getElementById('aiProgress');
            prog.style.display = 'none';
            prog.classList.remove('error');
            document.getElementById('aiStream').textContent = '';
            document.getElementById('aiStatus').textContent = '';
            document.getElementById('aiTokensIn').textContent = '0';
            document.getElementById('aiTokensOut').textContent = '0';
            document.getElementById('aiCacheRead').textContent = '0';
            document.getElementById('aiFieldCount').textContent = '0';
            // Hide the proposal panel + reset buttons to default state
            const prop = document.getElementById('aiProposal');
            if (prop) prop.style.display = 'none';
            const applyBtn = document.getElementById('aiApplyBtn');
            const genBtn   = document.getElementById('aiGenerateBtn');
            if (applyBtn) applyBtn.style.display = 'none';
            if (genBtn)   { genBtn.style.display = ''; genBtn.disabled = false; }
            aiProposedForm = null;
        }

        // Holds the AI's most recent proposal so the Apply button can
        // commit it without making another request. Cleared by
        // resetAiProgress (on modal open/close) and after Apply.
        let aiProposedForm = null;

        // Render a summary of what the AI is proposing — title, field
        // count, brief field-by-field diff against the current form so
        // the user can see at-a-glance whether the change matches what
        // they asked for. User must click Apply to commit.
        function showAiProposal(proposedForm, editing, seconds) {
            aiProposedForm = proposedForm;
            const prop = document.getElementById('aiProposal');
            const summary = document.getElementById('aiProposalSummary');
            const fieldsCount = (proposedForm.fields || []).length;
            const fw = fieldsCount === 1 ? window.t('forms.ai.prop_field') : window.t('forms.ai.prop_fields');

            // Build a tiny diff view: list each proposed field with a
            // colour-coded badge (added / changed / unchanged / removed
            // compared to the current state).
            const currentByLabel = new Map();
            if (editing) {
                fields.forEach(f => currentByLabel.set((f.label || '').trim().toLowerCase(), f));
            }
            const seen = new Set();
            const rows = (proposedForm.fields || []).map(f => {
                const labelKey = (f.label || '').trim().toLowerCase();
                seen.add(labelKey);
                const cur = currentByLabel.get(labelKey);
                let badge, badgeBg;
                if (!editing) { badge = window.t('forms.ai.badge_new'); badgeBg = '#3b82f6'; }
                else if (!cur) { badge = window.t('forms.ai.badge_added'); badgeBg = '#16a34a'; }
                else if (cur.field_type !== f.field_type || !!cur.is_required !== !!f.is_required) {
                    badge = window.t('forms.ai.badge_changed'); badgeBg = '#f59e0b';
                } else {
                    badge = window.t('forms.ai.badge_unchanged'); badgeBg = '#94a3b8';
                }
                return `<li>
                    <span class="ai-prop-badge" style="background:${badgeBg};">${escHtml(badge)}</span>
                    <strong>${escHtml(f.label || window.t('forms.field.untitled_field'))}</strong>
                    <span class="ai-prop-meta">${escHtml(typeName(f.field_type))}${f.is_required ? ' · ' + escHtml(window.t('forms.ai.prop_required')) : ''}</span>
                </li>`;
            });
            // Removed fields — present in the current form but not in
            // the proposal.
            if (editing) {
                fields.forEach(f => {
                    const labelKey = (f.label || '').trim().toLowerCase();
                    if (!seen.has(labelKey)) {
                        rows.push(`<li>
                            <span class="ai-prop-badge" style="background:#dc2626;">${escHtml(window.t('forms.ai.badge_removed'))}</span>
                            <strong>${escHtml(f.label || window.t('forms.field.untitled_field'))}</strong>
                            <span class="ai-prop-meta">${escHtml(typeName(f.field_type))}</span>
                        </li>`);
                    }
                });
            }

            const propHead = window.t('forms.ai.prop_head', {
                what: editing ? window.t('forms.ai.prop_head_change') : window.t('forms.ai.prop_head_new'),
                seconds: seconds
            });
            const propCount = window.t('forms.ai.prop_count', { count: fieldsCount, fields: fw });
            summary.innerHTML = `
                <div class="ai-prop-head">
                    ${escHtml(propHead)}
                    <strong>${escHtml(proposedForm.title || window.t('forms.preview.untitled_form'))}</strong>
                    ${escHtml(propCount)}
                </div>
                <ul class="ai-prop-list">${rows.join('')}</ul>
                <div class="ai-prop-note">${window.t('forms.ai.prop_note')}</div>
            `;
            prop.style.display = 'block';
            // Swap buttons: hide Generate, show Apply
            document.getElementById('aiGenerateBtn').style.display = 'none';
            const applyBtn = document.getElementById('aiApplyBtn');
            applyBtn.style.display = '';
            applyBtn.disabled = false;
            applyBtn.focus();
        }

        // Commit the previously-proposed form. Only enabled after the
        // AI's done event populates aiProposedForm via showAiProposal().
        function applyProposedForm() {
            if (!aiProposedForm) return;
            applyGeneratedForm(aiProposedForm);
            switchFormTab('preview');
            closeAiModal();
            showToast(isEditingExistingForm() ? window.t('forms.toast.form_updated') : window.t('forms.toast.form_built'), 'success');
            aiProposedForm = null;
        }
        async function runAiGeneration() {
            const description = document.getElementById('aiDescription').value.trim();
            const editing = isEditingExistingForm();
            if (!description) {
                showToast(editing ? window.t('forms.ai.need_change') : window.t('forms.ai.need_describe'), 'error');
                return;
            }
            if (description.length > 2000) {
                showToast(window.t('forms.ai.too_long'), 'error');
                return;
            }
            // No destructive-replace warning in edit mode — the backend
            // (ai_generate.php #439) preserves the existing form and
            // applies the user's modification, so this isn't a nuke.
            // For brand-new forms there's nothing to lose either.

            const generateBtn = document.getElementById('aiGenerateBtn');
            generateBtn.disabled = true;
            const prog = document.getElementById('aiProgress');
            prog.style.display = 'block';
            prog.classList.remove('error');
            const status = document.getElementById('aiStatus');
            const stream = document.getElementById('aiStream');
            stream.textContent = '';
            status.textContent = editing ? window.t('forms.ai.status_applying') : window.t('forms.ai.status_designing');
            aiAbortController = new AbortController();

            // Snapshot the current form to send as context when editing.
            // Same shape as the request payload we send to save_form so
            // the AI sees clean, normalised data.
            const payload = { description: description };
            if (editing) {
                payload.current_form = {
                    title:       document.getElementById('formTitle').value.trim(),
                    description: document.getElementById('formDesc').value.trim(),
                    fields:      fields.map(f => ({
                        field_type:  f.field_type,
                        label:       (f.label || '').trim(),
                        options:     f.field_type === 'dropdown' ? (f.options || []).filter(o => o && o.trim()) : [],
                        is_required: !!f.is_required,
                    })),
                };
            }

            try {
                const resp = await fetch(API_BASE + 'ai_generate.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload),
                    signal: aiAbortController.signal
                });
                if (!resp.body) throw new Error(window.t('forms.ai.streaming_unsupported'));
                const reader = resp.body.getReader();
                const decoder = new TextDecoder();
                let buffer = '';
                let acc = '';
                let detectedFields = 0;
                const handleEvent = (eventName, dataStr) => {
                    if (!dataStr) return;
                    let data;
                    try { data = JSON.parse(dataStr); } catch (e) { return; }
                    switch (eventName) {
                        case 'text': {
                            const delta = data.delta || '';
                            acc += delta;
                            stream.textContent = acc;
                            stream.scrollTop = stream.scrollHeight;
                            const matches = acc.match(/"field_type"\s*:/g);
                            const newCount = matches ? matches.length : 0;
                            if (newCount !== detectedFields) {
                                detectedFields = newCount;
                                document.getElementById('aiFieldCount').textContent = String(detectedFields);
                            }
                            break;
                        }
                        case 'usage':
                            if (data.tokens_in != null)  document.getElementById('aiTokensIn').textContent  = String(data.tokens_in);
                            if (data.tokens_out != null) document.getElementById('aiTokensOut').textContent = String(data.tokens_out);
                            if (data.cache_read != null) document.getElementById('aiCacheRead').textContent  = String(data.cache_read);
                            break;
                        case 'done': {
                            // Don't auto-apply — show a preview of what
                            // changed and let the user click Apply. This
                            // is the "nuked without warning" safety net
                            // from #440: the user always sees the
                            // proposed form before it lands in the
                            // editor, and can Discard if it's wrong.
                            const seconds = data.duration_ms ? (data.duration_ms / 1000).toFixed(1) : '?';
                            showAiProposal(data.form, editing, seconds);
                            break;
                        }
                        case 'error':
                            throw new Error(data.message || window.t('forms.ai.request_failed'));
                    }
                };
                while (true) {
                    const { value, done } = await reader.read();
                    if (done) break;
                    buffer += decoder.decode(value, { stream: true });
                    let idx;
                    while ((idx = buffer.indexOf('\n\n')) !== -1) {
                        const block = buffer.slice(0, idx);
                        buffer = buffer.slice(idx + 2);
                        let eventName = '';
                        let dataStr = '';
                        for (const line of block.split('\n')) {
                            if (line.startsWith('event: ')) eventName = line.slice(7).trim();
                            else if (line.startsWith('data: ')) dataStr += line.slice(6);
                        }
                        if (eventName) handleEvent(eventName, dataStr);
                    }
                }
            } catch (err) {
                if (err.name === 'AbortError') {
                    // user cancelled
                } else {
                    prog.classList.add('error');
                    document.getElementById('aiStatus').textContent = window.t('forms.ai.error_status', { message: err.message });
                    showToast(window.t('forms.ai.failed', { message: err.message }), 'error');
                }
            } finally {
                generateBtn.disabled = false;
                aiAbortController = null;
            }
        }
        /**
         * The author's existing config wins on everything except date_mode, which only
         * the generator has an opinion about. Returns null rather than an empty object
         * so a field with nothing to say still stores NULL config.
         */
        function mergeGeneratedConfig(prevConfig, generated) {
            const out = Object.assign({}, prevConfig || {});
            if (generated.field_type === 'datetime') {
                const m = generated.config && generated.config.date_mode;
                out.date_mode = DATE_MODES.includes(m) ? m : (out.date_mode || 'date');
            } else {
                delete out.date_mode;
            }
            return Object.keys(out).length ? out : null;
        }

        function applyGeneratedForm(form) {
            document.getElementById('formTitle').value = form.title || '';
            document.getElementById('formDesc').value  = form.description || '';

            // Carry existing field ids across by label, the same way the proposal diff
            // decides what counts as "unchanged". Without this, asking the AI to tweak
            // a live form would hand back a list with no ids — and the server would
            // read that as "retire every question and create new ones", quietly
            // detaching the form from every answer already given to it.
            const prevByLabel = new Map();
            const prevByKey   = new Map();
            fields.forEach(f => {
                const key = (f.label || '').trim().toLowerCase();
                if (key) prevByLabel.set(key, f);
                prevByKey.set(f._key, f);
            });

            fields = (form.fields || []).map(f => {
                const prev = prevByLabel.get((f.label || '').trim().toLowerCase());
                return {
                    id:          prev ? prev.id : null,
                    _key:        newFieldKey(),
                    field_type:  f.field_type || 'text',
                    label:       f.label || '',
                    options:     Array.isArray(f.options) ? f.options.slice() : [],
                    is_required: !!f.is_required,
                    // The generator doesn't propose conditions, so a field it kept keeps
                    // the rule the author had already put on it. It DOES propose a
                    // date_mode, which has to survive onto the field or every generated
                    // date question would silently fall back to a plain date.
                    config:      mergeGeneratedConfig(prev ? prev.config : null, f)
                };
            });

            // Every field object was just replaced, so a carried-over rule's _ref
            // points at a _key that no longer exists. Re-point it via the LABEL of the
            // field it used to mean, which works for rules loaded from the server and
            // for ones the author added in this session but hasn't saved yet.
            const newKeyByLabel = new Map();
            fields.forEach(f => {
                const key = (f.label || '').trim().toLowerCase();
                if (key) newKeyByLabel.set(key, f._key);
            });
            fields.forEach(f => {
                const vif = f.config && f.config.visible_if;
                if (!vif) return;
                vif.rules = vif.rules
                    .map(r => {
                        const oldTrigger = prevByKey.get(r._ref);
                        const label = oldTrigger ? (oldTrigger.label || '').trim().toLowerCase() : '';
                        return Object.assign({}, r, { _ref: newKeyByLabel.get(label) });
                    })
                    .filter(r => r._ref !== undefined);   // the AI removed the trigger
                if (!vif.rules.length) delete f.config.visible_if;
            });

            pruneInvalidConditions();
            renderFields();
            updatePreview();
            markDirty();
        }
    </script>

    <!-- AI Assist Modal — copy + examples swap between New and Edit
         modes when the modal opens (see openAiModal). -->
    <div class="ai-modal-overlay" id="aiModal">
        <div class="ai-modal">
            <div class="ai-modal-header">
                <h3 id="aiModalTitle"><span class="ai-sparkle">&#10024;</span> <?php echo htmlspecialchars(t('forms.ai.title_new')); ?></h3>
            </div>
            <div class="ai-modal-body">
                <label for="aiDescription" id="aiPromptLabel"><?php echo htmlspecialchars(t('forms.ai.prompt_new')); ?></label>
                <textarea id="aiDescription"></textarea>
                <div class="ai-hint" id="aiHint"><?php echo htmlspecialchars(t('forms.ai.hint_new')); ?></div>

                <div class="ai-examples">
                    <strong><?php echo htmlspecialchars(t('forms.ai.try')); ?></strong>
                    <ul id="aiExamplesList"></ul>
                </div>

                <div class="ai-progress" id="aiProgress" style="display:none;">
                    <div class="ai-progress-status">
                        <div class="ai-spinner"></div>
                        <span id="aiStatus"><?php echo htmlspecialchars(t('forms.ai.status_designing')); ?></span>
                    </div>
                    <div class="ai-progress-counters">
                        <span><?php echo htmlspecialchars(t('forms.ai.fields_detected')); ?> <strong id="aiFieldCount">0</strong></span>
                        <span><?php echo htmlspecialchars(t('forms.ai.tokens_in')); ?> <strong id="aiTokensIn">0</strong></span>
                        <span><?php echo htmlspecialchars(t('forms.ai.tokens_out')); ?> <strong id="aiTokensOut">0</strong></span>
                        <span><?php echo htmlspecialchars(t('forms.ai.cached')); ?> <strong id="aiCacheRead">0</strong></span>
                    </div>
                    <pre class="ai-stream" id="aiStream"></pre>
                </div>

                <!-- Proposal panel — populated by showAiProposal() once
                     the AI's done event arrives. Nothing touches the
                     editor until the user clicks Apply (#440). -->
                <div class="ai-proposal" id="aiProposal" style="display:none;">
                    <div id="aiProposalSummary"></div>
                </div>
            </div>
            <div class="ai-modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeAiModal()"><?php echo htmlspecialchars(t('forms.ai.cancel')); ?></button>
                <button type="button" class="btn btn-ai-assist" id="aiGenerateBtn" onclick="runAiGeneration()">
                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2l1.9 5.8L20 10l-5.8 1.9L12 18l-1.9-5.8L4 10l6.1-2.2z"></path></svg>
                    <?php echo htmlspecialchars(t('forms.ai.generate')); ?>
                </button>
                <button type="button" class="btn btn-primary" id="aiApplyBtn" onclick="applyProposedForm()" style="display:none;">
                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg>
                    <?php echo htmlspecialchars(t('forms.ai.apply')); ?>
                </button>
            </div>
        </div>
    </div>
    <!-- Mobile layer. Adds the views hamburger and the module drawer on a phone.
         Loaded last so it can wrap the page's own globals rather than edit them. -->
    <script src="<?php echo BASE_URL; ?>assets/js/mobile.js?v=106"></script>
</body>
</html>
