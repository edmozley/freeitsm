<?php
/**
 * System — Roles (RBAC Layer 2).
 *
 * Create roles that grant specific modules' SETTINGS to non-administrators, and
 * assign those roles to analysts and teams. System administrators don't need a
 * role — they bypass the whole layer — so this page is about delegating slices
 * of administration to people who aren't full admins. See docs/design/rbac.md.
 *
 * Admin-only: the System header bounces non-admins, and every write API is
 * behind admin_api_guard.php.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/theme.php';
require_once '../../includes/rbac.php';
I18n::initFromSession();

if (!isset($_SESSION['analyst_id'])) {
    header('Location: ../../auth/login.php');
    exit;
}

$current_page = 'roles';
require_once __DIR__ . '/../includes/page_gate.php';
$path_prefix = '../../';
$translationNamespaces = ['common'];

$conn = connectToDatabase();

// Picker data, embedded rather than fetched — the page is admin-only and these
// lists are small. Analysts flagged is_admin are shown as already-covered.
$analysts = $conn->query("SELECT id, full_name, username, is_admin FROM analysts WHERE is_active = 1 ORDER BY full_name, username")->fetchAll(PDO::FETCH_ASSOC);
$teams    = $conn->query("SELECT id, name FROM teams WHERE is_active = 1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$capabilityGroups = capGroups();   // generated from the registry — add a Cap:: constant, the tick-box appears
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('system', t('system.landing.roles_title'))); ?></title>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <style>
        /* Pin the shared accent trio to the System blue-grey (as the other System
           pages do): --on-accent must be pinned too, because in dark mode the
           System accent is a LIGHT colour and text on an accent fill goes dark. */
        body {
            --accent: var(--sys-accent, #546e7a);
            --accent-hover: var(--sys-accent-hover, #37474f);
            --on-accent: var(--sys-on-accent, #fff);
        }
        .settings-shell { display: flex; flex-direction: column; height: 100vh; }
        /* Page layout, title and subtitle: assets/css/system-page.css (.sys-page). */
        .roles-scroll { flex: 1 1 auto; min-height: 0; overflow-y: auto; }
        .roles-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: var(--space-3, 12px); }
        .roles-head h2 { margin: 0; font-size: 1.05rem; }

        table.roles-table { width: 100%; border-collapse: collapse; }
        .roles-table th, .roles-table td { text-align: left; padding: 10px var(--space-3, 12px); border-bottom: 1px solid var(--border-soft, #ececf1); font-size: var(--font-size-lg, 14px); vertical-align: middle; }
        .roles-table th { color: var(--text, #1f2330); font-weight: 600; background: var(--surface-2, #f9fafb); }
        .roles-table td { color: var(--text-muted, #4b5563); }
        .roles-chip { display: inline-block; padding: 2px var(--space-2, 8px); border-radius: 20px; font-size: var(--font-size-sm, 12px); background: var(--surface-3, #eef2f7); color: var(--text-muted, #6b7280); }
        .roles-empty { padding: 40px; text-align: center; color: var(--text-muted, #6b7280); }

        /* Capability + assignment pickers inside the modal. Box, head, body and
           footer: the System modal (system-page.css). */
        .rl-section { margin-top: 18px; }
        .rl-section > h4 { margin: 0 0 var(--space-1, 4px); font-size: var(--font-size-md, 13px); }
        .rl-section > p { margin: 0 0 10px; font-size: var(--font-size-sm, 12px); color: var(--text-muted, #6b7280); line-height: 1.5; }
        .rl-cap-group { border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-lg, 8px); padding: var(--space-3, 12px) 14px; margin-bottom: 10px; background: var(--surface, #fff); }
        .rl-cap-group h5 { margin: 0 0 var(--space-2, 8px); font-size: var(--font-size-sm, 12px); text-transform: uppercase; letter-spacing: 0.5px; color: var(--text-dim, #9aa); }
        .rl-check { display: flex; align-items: flex-start; gap: 9px; padding: 5px 0; font-size: var(--font-size-lg, 14px); color: var(--text, #374151); line-height: 1.45; }
        .rl-check input { margin-top: 2px; flex-shrink: 0; }
        /* The umbrella ("manage everything in this module") reads as the headline choice. */
        .rl-cap-subhead { font-size: var(--font-size-xs, 11px); font-weight: 600; text-transform: uppercase; letter-spacing: 0.4px; color: var(--text-muted, #6b7280); margin: var(--space-2, 8px) 0 2px; }
        .rl-cap-umbrella { font-weight: 600; padding-bottom: 7px; margin-bottom: 3px; border-bottom: 1px dashed var(--border, #e5e7eb); }
        /* Sensitive = reaches credentials, email or money. Badge it; granting it should make you pause. */
        .rl-cap-sensitive { display: inline-block; margin-left: 5px; padding: 1px 6px; border-radius: 9px; font-size: var(--font-size-xs, 11px); font-weight: 600; text-transform: uppercase; letter-spacing: 0.4px; vertical-align: 1px;
            background: var(--danger-bg, #fee2e2); color: var(--danger-text, #991b1b); }
        .rl-picker { max-height: 200px; overflow-y: auto; border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-lg, 8px); padding: var(--space-2, 8px) var(--space-3, 12px); background: var(--surface, #fff); }
        .rl-picker .rl-check .rl-admin-note { color: var(--text-dim, #9aa); font-size: var(--font-size-sm, 12px); }
    </style>
    <!-- Mobile layer LAST, after this page's own <style> (Techniques §9). -->
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=222">
</head>
<body data-mobile-module="system" data-mobile-page="settings" data-mobile-shell="own">
    <div class="settings-shell">
    <?php include '../includes/header.php'; ?>

    <div class="roles-scroll sys-page">
        <div class="sys-page-head"><div>
            <h1 class="sys-title"><?php echo htmlspecialchars(t('system.landing.roles_title')); ?></h1>
            <p class="sys-subtitle">
                Roles let you hand a slice of administration to someone who isn't a full System administrator —
                for example, letting a training lead manage the LMS without giving them the run of System.
                <?php echo strtr(htmlspecialchars(t('system.interface_labels.roles_help'), ENT_QUOTES, 'UTF-8'), ['&lt;strong&gt;' => '<strong>', '&lt;/strong&gt;' => '</strong>']); ?>
                System administrators already have everything, so they don't need a role.
            </p>
        </div></div>

        <div class="roles-head">
            <h2><?php echo htmlspecialchars(t('system.interface_labels.roles'), ENT_QUOTES, 'UTF-8'); ?></h2>
            <button class="btn btn-primary" onclick="Roles.openCreate()"><?php echo htmlspecialchars(t('system.interface_labels.add'), ENT_QUOTES, 'UTF-8'); ?></button>
        </div>

        <table class="roles-table">
            <thead>
                <tr>
                    <th><?php echo htmlspecialchars(t('system.interface_labels.name'), ENT_QUOTES, 'UTF-8'); ?></th>
                    <th><?php echo htmlspecialchars(t('system.interface_labels.grants'), ENT_QUOTES, 'UTF-8'); ?></th>
                    <th><?php echo htmlspecialchars(t('system.interface_labels.assigned_to'), ENT_QUOTES, 'UTF-8'); ?></th>
                    <th><?php echo htmlspecialchars(t('system.interface_labels.status'), ENT_QUOTES, 'UTF-8'); ?></th>
                    <th style="width: 110px;"><?php echo htmlspecialchars(t('system.interface_labels.actions'), ENT_QUOTES, 'UTF-8'); ?></th>
                </tr>
            </thead>
            <tbody id="rolesBody">
                <tr><td colspan="5" class="roles-empty"><?php echo htmlspecialchars(t('system.interface_labels.loading'), ENT_QUOTES, 'UTF-8'); ?></td></tr>
            </tbody>
        </table>
    </div>
    </div><!-- /.settings-shell -->

    <!-- Create modal (name only; capabilities/assignments set on edit) -->
    <div class="modal" id="createModal">
        <div class="modal-content sys-modal">
            <div class="modal-header sys-modal-head"><?php echo htmlspecialchars(t('system.interface_labels.add_role'), ENT_QUOTES, 'UTF-8'); ?></div>
            <form id="createForm" class="sys-modal-form">
                <div class="sys-modal-body">
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('system.interface_labels.name_more'), ENT_QUOTES, 'UTF-8'); ?></label>
                    <input type="text" id="cName" required placeholder="e.g. LMS Manager">
                </div>
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('system.interface_labels.description'), ENT_QUOTES, 'UTF-8'); ?></label>
                    <input type="text" id="cDescription" placeholder="<?php echo htmlspecialchars(t('system.interface_labels.what_is_this_role_for'), ENT_QUOTES, 'UTF-8'); ?>">
                </div>
                </div>
                <div class="modal-actions sys-modal-foot">
                    <button type="button" class="btn btn-secondary" onclick="Roles.close('createModal')"><?php echo htmlspecialchars(t('system.interface_labels.cancel'), ENT_QUOTES, 'UTF-8'); ?></button>
                    <button type="submit" class="btn btn-primary"><?php echo htmlspecialchars(t('system.interface_labels.create'), ENT_QUOTES, 'UTF-8'); ?></button>
                </div>
            </form>
        </div>
    </div>

    <!-- Edit modal (identity + capabilities + assignments, saved as a unit) -->
    <div class="modal" id="editModal">
        <div class="modal-content sys-modal">
            <div class="modal-header sys-modal-head" id="editTitle"><?php echo htmlspecialchars(t('system.interface_labels.edit_role'), ENT_QUOTES, 'UTF-8'); ?></div>
            <form id="editForm" class="sys-modal-form">
                <input type="hidden" id="eId">
                <div class="rl-modal-body sys-modal-body">
                    <div class="form-group">
                        <label><?php echo htmlspecialchars(t('system.interface_labels.name_more'), ENT_QUOTES, 'UTF-8'); ?></label>
                        <input type="text" id="eName" required>
                    </div>
                    <div class="form-group">
                        <label><?php echo htmlspecialchars(t('system.interface_labels.description'), ENT_QUOTES, 'UTF-8'); ?></label>
                        <input type="text" id="eDescription">
                    </div>
                    <div class="form-group">
                        <label><input type="checkbox" id="eActive" checked> <?php echo htmlspecialchars(t('system.interface_labels.active'), ENT_QUOTES, 'UTF-8'); ?></label>
                    </div>

                    <div class="rl-section">
                        <h4><?php echo htmlspecialchars(t('system.interface_labels.grants'), ENT_QUOTES, 'UTF-8'); ?></h4>
                        <p><?php echo htmlspecialchars(t('system.interface_labels.the_settings_this_role_lets_its_holders_mana'), ENT_QUOTES, 'UTF-8'); ?></p>
                        <div id="capGroups"></div>
                    </div>

                    <div class="rl-section">
                        <h4><?php echo htmlspecialchars(t('system.interface_labels.analysts'), ENT_QUOTES, 'UTF-8'); ?></h4>
                        <p>People who hold this role directly.</p>
                        <div class="rl-picker" id="analystPicker"></div>
                    </div>

                    <div class="rl-section">
                        <h4>Teams</h4>
                        <p>Every member of a chosen team inherits this role.</p>
                        <div class="rl-picker" id="teamPicker"></div>
                    </div>
                </div>
                <div class="modal-actions sys-modal-foot">
                    <button type="button" class="btn btn-secondary" onclick="Roles.close('editModal')">Cancel</button>
                    <button type="submit" class="btn btn-primary">Save</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        window.RBAC_CAPS     = <?php echo json_encode($capabilityGroups, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        window.RBAC_ANALYSTS = <?php echo json_encode(array_map(fn($a) => ['id' => (int)$a['id'], 'name' => $a['full_name'] ?: $a['username'], 'is_admin' => (int)$a['is_admin']], $analysts), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        window.RBAC_TEAMS    = <?php echo json_encode(array_map(fn($t) => ['id' => (int)$t['id'], 'name' => $t['name']], $teams), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    </script>
    <script src="../../assets/js/toast.js"></script>
    <script src="../../assets/js/confirm.js?v=7"></script>
    <script src="../../assets/js/system-roles.js?v=5"></script>
    <script src="../../assets/js/mobile.js?v=106"></script>
</body>
</html>
