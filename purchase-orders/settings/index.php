<?php
/**
 * Purchase orders -> Settings (7.0.0, discussion #559): General, Numbering, Statuses,
 * Approvals and Categories (stage 2), Tax rates and Budgets (stage 3), AI (stage 4).
 *
 * Built the way every module's settings page is (UI-Style-Guide, Settings-One-Page):
 *  - the tab bar comes from the manifest (renderSettingsTabBar), so the Tabs / One page
 *    switch, the index and the search work here as everywhere else;
 *  - each tab is a .tab-content panel, emitted only for someone holding its permission
 *    (purchase-orders/settings/manifest.php) - api/purchase-orders/settings.php checks it again;
 *  - a setting is a row: its name and what it does on the left, the control and its
 *    default on the right; on/off is a switch; Save sits under the rows;
 *  - a list of records (statuses, numbering lists) is a table or list with Add at the top
 *    right, a pencil and a bin per row, and a dialog to edit.
 * Numbering mirrors Projects -> Settings -> Numbering, which shares the NumberingEngine.
 *
 * Drawn and saved by assets/js/purchase-orders-settings.js.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/money.php';   // the currency list (favourites, then every current currency) - assets/js/money.js
require_once '../../includes/i18n.php';
require_once '../../includes/timezone.php';
require_once '../../includes/theme.php';
require_once '../../includes/rbac.php';
require_once '../../includes/settings_manifest.php';
require_once '../../includes/ai_settings_panel.php';   // 7.0.0 stage 4: the AI tab's provider panel
I18n::initFromSession();
Tz::init();

requireModuleAccess('purchase-orders');
$conn = connectToDatabase();
$settingsManifest = settingsManifestFor('purchase-orders');
$visibleTabs = settingsVisibleTabs($conn, (int)$_SESSION['analyst_id'], $settingsManifest);
if (!$visibleTabs) { header('Location: ../'); exit; }
$activeTabId = settingsFirstTabId($visibleTabs);
if (!empty($_GET['tab']) && settingsTabVisible($visibleTabs, (string)$_GET['tab'])) $activeTabId = (string)$_GET['tab'];

$current_page = 'settings';
$path_prefix = '../../';
$translationNamespaces = ['common', 'purchase-orders'];
$S = function (string $k, array $p = []) { return htmlspecialchars(t('purchase-orders.settings.' . $k, $p)); };
$C = function (string $k) { return htmlspecialchars(t('common.' . $k)); };
/** One setting: name and description on the left, the control on the right. */
$row = function (string $label, string $desc, string $control, string $for = '') {
    $lbl = $for !== '' ? '<label class="lbl" for="' . $for . '">' . $label . '</label>' : '<div class="lbl">' . $label . '</div>';
    echo '<div class="set-row"><div>' . $lbl . '<div class="desc">' . $desc . '</div></div><div>' . $control . '</div></div>';
};
$panel = function (string $id) use ($activeTabId) {
    return 'class="tab-content' . ($activeTabId === $id ? ' active' : '') . '" id="' . $id . '-tab"';
};
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('purchase-orders', t('purchase-orders.nav.settings'))); ?></title>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../../assets/css/purchase-orders.css?v=32">
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=216">
    <link rel="stylesheet" href="../../assets/css/page-shell.css?v=1">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <?php echo Money::scriptTag(); ?>
    <script src="../../assets/js/money.js?v=1"></script>
    <script>window.PO_SETTINGS_API = '../../api/purchase-orders/settings.php';</script>
</head>
<body class="page-shell" data-mobile-page="settings">
    <?php include '../includes/header.php'; ?>
    <div class="page-shell-main container po-settings">
        <?php renderSettingsTabBar($visibleTabs, $activeTabId); ?>

        <?php if (settingsTabVisible($visibleTabs, 'general')): ?>
        <div <?php echo $panel('general'); ?> data-capability="<?php echo capKey(Cap::PURCHASE_ORDERS_GENERAL); ?>">
            <div class="section-header"><div><h2><?php echo $S('tab_general'); ?></h2><p class="po-set-intro"><?php echo $S('general_intro'); ?></p></div></div>
            <?php
            $row($S('lines_enabled'), $S('lines_hint'),
                '<label class="toggle-label"><span class="toggle-switch"><input type="checkbox" id="gLines" aria-label="' . $S('lines_enabled') . '"><span class="toggle-slider"></span></span></label>'
                . '<div class="dflt">' . $S('default_is', ['v' => t('purchase-orders.settings.off')]) . '</div>');
            $row($S('default_currency'), $S('default_currency_hint'),
                '<select id="gCur"><option value="">' . $S('install_currency') . '</option></select>'
                . '<div class="dflt">' . $S('default_is', ['v' => t('purchase-orders.settings.install_currency')]) . '</div>', 'gCur');
            $row($S('dir_codes'), $S('dir_codes_hint'),
                '<div class="po-set-pair"><label>' . htmlspecialchars(t('purchase-orders.direction.received')) . ' <input type="text" id="gRcv" maxlength="8"></label>'
                . '<label>' . htmlspecialchars(t('purchase-orders.direction.issued')) . ' <input type="text" id="gIss" maxlength="8"></label></div>'
                . '<div class="dflt">' . $S('default_is', ['v' => t('purchase-orders.settings.dir_codes_default')]) . '</div>');
            // 7.0.0: off - the Calendar is open to people without Purchase orders (Ed, 19 Dec 2026).
            // 7.0.0 stage 3: how many of each line arrived - off: a PO is delivered or it is not.
            $row($S('received_qty'), $S('received_qty_desc'),
                '<label class="toggle-label"><span class="toggle-switch"><input type="checkbox" id="gRecv" aria-label="' . $S('received_qty') . '"><span class="toggle-slider"></span></span></label>'
                . '<div class="dflt">' . $S('default_is', ['v' => t('purchase-orders.settings.off')]) . '</div>');
            // #603: when a PO stops counting as open - Delivered (as before) or only once Completed.
            $row($S('finished_at'), $S('finished_at_desc'),
                '<select id="gFinished"><option value="delivered">' . $S('finished_delivered') . '</option><option value="closed">' . $S('finished_closed') . '</option></select>'
                . '<div class="dflt">' . $S('default_is', ['v' => $S('finished_delivered')]) . '</div>', 'gFinished');
            // #603: the Dashboard tiles to show - the install's choice, and with several companies each one's own.
            $row($S('dashboard_tiles'), $S('dashboard_tiles_desc'),
                '<div class="po-set-row" id="gTilesForRow" hidden><label for="gTilesFor">' . $S('dashboard_tiles_for') . '</label> <select id="gTilesFor"></select></div>'
                . '<label class="po-set-check" id="gTilesFollowRow" hidden><input type="checkbox" id="gTilesFollow"> ' . $S('dashboard_tiles_follow') . '</label>'
                . '<div class="po-set-checks po-set-tiles" id="gTiles"></div>'
                . '<div class="dflt">' . $S('default_is', ['v' => $S('dashboard_tiles_all')]) . '</div>');
            // #603: other organisations on a PO - a reseller, the manufacturer, an installer.
            $row($S('other_orgs'), $S('other_orgs_desc'),
                '<label class="toggle-label"><span class="toggle-switch"><input type="checkbox" id="gOtherOrgs" aria-label="' . $S('other_orgs') . '"><span class="toggle-slider"></span></span></label>'
                . '<div class="dflt">' . $S('default_is', ['v' => t('purchase-orders.settings.on')]) . '</div>');
            $row($S('calendar_deliveries'), $S('calendar_deliveries_desc'),
                '<label class="toggle-label"><span class="toggle-switch"><input type="checkbox" id="gCal" aria-label="' . $S('calendar_deliveries') . '"><span class="toggle-slider"></span></span></label>'
                . '<div class="dflt">' . $S('default_is', ['v' => t('purchase-orders.settings.off')]) . '</div>');
            // 7.0.0 stage 3: an issued PO sent to its supplier - from where, with your logo and terms.
            $row($S('send_mailbox'), $S('send_mailbox_desc'),
                '<select id="gSendMb"><option value="0">' . $S('send_mailbox_none') . '</option></select>'
                . '<div class="dflt">' . $S('default_is', ['v' => t('purchase-orders.settings.send_mailbox_none')]) . '</div>', 'gSendMb');
            $row($S('send_logo'), $S('send_logo_desc'),
                '<label class="toggle-label"><span class="toggle-switch"><input type="checkbox" id="gSendLogo" aria-label="' . $S('send_logo') . '"><span class="toggle-slider"></span></span></label>'
                . '<div class="dflt">' . $S('default_is', ['v' => t('purchase-orders.settings.on')]) . '</div>');
            $row($S('send_terms'), $S('send_terms_desc'),
                '<textarea id="gSendTerms" rows="4" maxlength="4000" placeholder="' . $S('send_terms_ph') . '"></textarea>'
                . '<div class="dflt">' . $S('default_is', ['v' => t('purchase-orders.settings.send_terms_none')]) . '</div>', 'gSendTerms');
            // Several companies (Ed, 19 Dec 2026): each company's own mailbox and terms - drawn by the script only
            // when there is more than one company.
            echo '<div id="gCompanies" hidden><div class="set-row po-set-companies"><div><div class="lbl">' . $S('send_companies') . '</div><div class="desc">' . $S('send_companies_desc') . '</div></div>'
               . '<div><table class="po-set-table"><thead><tr><th>' . $S('col_company') . '</th><th>' . $S('send_mailbox') . '</th><th>' . $S('send_terms') . '</th></tr></thead><tbody id="gCompaniesBody"></tbody></table></div></div></div>';
            $row($S('overdue_days'), $S('overdue_hint'),
                '<div class="po-set-pair"><input type="number" id="gDays" min="1" max="90"> <span>' . $S('working_days') . '</span></div>'
                . '<div class="dflt">' . $S('default_is', ['v' => '5']) . '</div>', 'gDays');
            ?>
            <div class="set-actions"><button type="button" class="btn btn-primary" id="gSave"><?php echo $C('save'); ?></button></div>
        </div>
        <?php endif; ?>

        <?php if (settingsTabVisible($visibleTabs, 'numbering')): ?>
        <div <?php echo $panel('numbering'); ?> data-capability="<?php echo capKey(Cap::PURCHASE_ORDERS_NUMBERING); ?>">
            <div class="section-header"><div><h2><?php echo $S('tab_numbering'); ?></h2><p class="po-set-intro"><?php echo $S('numbering_intro'); ?></p></div></div>
            <?php
            $row($S('format'), $S('format_desc'),
                '<div class="po-pn-parts" id="pnParts"></div>'
                . '<div class="po-pn-add"><button type="button" class="btn btn-secondary" data-pn-add="text">' . $S('part_text') . '</button>'
                . '<button type="button" class="btn btn-secondary" data-pn-add="dir">' . $S('part_dir') . '</button>'
                . '<select id="pnAddList" aria-label="' . $S('add_list') . '"></select>'
                . '<button type="button" class="btn btn-secondary" data-pn-add="year">' . $S('part_year') . '</button>'
                . '<button type="button" class="btn btn-secondary" data-pn-add="seq">' . $S('part_seq') . '</button></div>');
            $row($S('separator'), $S('separator_desc'), '<select id="pnSeparator"></select>', 'pnSeparator');
            $row($S('scope'), $S('scope_desc'), '<div id="pnScope" class="po-pn-scope"></div>');
            $row($S('reset'), $S('reset_desc'), '<select id="pnReset"><option value="yearly">' . $S('reset_yearly') . '</option><option value="never">' . $S('reset_never') . '</option></select>', 'pnReset');
            $row($S('year'), $S('year_desc'), '<select id="pnYear"><option value="issued">' . $S('year_issued') . '</option><option value="start">' . $S('year_start') . '</option></select>', 'pnYear');
            $row($S('example'), '<span id="pnIssued"></span>', '<code class="po-pn-example" id="pnExample"></code>');
            ?>
            <div class="set-actions"><button type="button" class="btn btn-primary" id="pnSave"><?php echo $C('save'); ?></button></div>

            <div class="section-header po-set-sub">
                <div><h3><?php echo $S('lists'); ?></h3><p class="po-set-intro"><?php echo $S('lists_desc'); ?></p></div>
                <button type="button" class="btn btn-primary" id="pnListAdd"><?php echo $C('add'); ?></button>
            </div>
            <div id="pnLists"></div>
        </div>
        <?php endif; ?>

        <?php if (settingsTabVisible($visibleTabs, 'statuses')): ?>
        <div <?php echo $panel('statuses'); ?> data-capability="<?php echo capKey(Cap::PURCHASE_ORDERS_STATUSES); ?>">
            <div class="section-header">
                <div><h2><?php echo $S('tab_statuses'); ?></h2><p class="po-set-intro"><?php echo $S('statuses_intro'); ?></p></div>
                <button type="button" class="btn btn-primary" id="stAdd"><?php echo $C('add'); ?></button>
            </div>
            <?php /* Discussion #603: several companies - whose list this is (assets/js/purchase-orders-settings.js) */ ?>
            <div class="po-set-row" id="stCompanyRow" hidden>
                <div class="form-group"><label for="stCompany"><?php echo $S('status_company'); ?></label><select id="stCompany"></select>
                <p class="po-set-hint" id="stCompanyHint"></p></div>
            </div>
            <table class="po-set-table">
                <thead><tr>
                    <th><?php echo $S('status_name'); ?></th><th><?php echo $S('status_stage'); ?></th><th><?php echo $S('status_order'); ?></th>
                    <th><?php echo $S('status_pos'); ?></th><th><?php echo $S('status_state'); ?></th><th><?php echo $S('col_actions'); ?></th>
                </tr></thead>
                <tbody id="stBody"></tbody>
            </table>
        </div>
        <?php endif; ?>

        <?php if (settingsTabVisible($visibleTabs, 'approvals')): /* 7.0.0 stage 2 */ ?>
        <div <?php echo $panel('approvals'); ?> data-capability="<?php echo capKey(Cap::PURCHASE_ORDERS_APPROVALS); ?>">
            <div class="section-header"><div><h2><?php echo $S('tab_approvals'); ?></h2><p class="po-set-intro"><?php echo $S('approvals_intro'); ?></p></div></div>
            <div id="apNotReady" class="po-hint warn" hidden><?php echo $S('approvals_not_ready'); ?></div>
            <?php
            $row($S('restart'), $S('restart_desc'),
                '<select id="apRestart"><option value="0">' . $S('restart_carry') . '</option><option value="1">' . $S('restart_first') . '</option></select>'
                . '<div class="dflt">' . $S('default_is', ['v' => t('purchase-orders.settings.restart_carry')]) . '</div>', 'apRestart');
            // Ed, 19 Dec 2026 (slice 6): both settings, not choices made for every team.
            $row($S('after_approval'), $S('after_approval_desc'),
                '<select id="apAfter"><option value="lock">' . $S('after_lock') . '</option><option value="warn">' . $S('after_warn') . '</option></select>'
                . '<div class="dflt">' . $S('default_is', ['v' => t('purchase-orders.settings.after_lock')]) . '</div>', 'apAfter');
            $row($S('record_on_reject'), $S('record_on_reject_desc'),
                '<label class="toggle-label"><span class="toggle-switch"><input type="checkbox" id="apRecReject" aria-label="' . $S('record_on_reject') . '"><span class="toggle-slider"></span></span></label>'
                . '<div class="dflt">' . $S('default_is', ['v' => t('purchase-orders.settings.on')]) . '</div>');
            // Ed, 19 Dec 2026: whether portal approvers see the documents is a setting - off by default.
            $row($S('portal_documents'), $S('portal_documents_desc'),
                '<label class="toggle-label"><span class="toggle-switch"><input type="checkbox" id="apPortalDocs" aria-label="' . $S('portal_documents') . '"><span class="toggle-slider"></span></span></label>'
                . '<div class="dflt">' . $S('default_is', ['v' => t('purchase-orders.settings.off')]) . '</div>');
            ?>
            <div class="set-actions"><button type="button" class="btn btn-primary" id="apSaveSettings"><?php echo $C('save'); ?></button></div>
            <div class="section-header po-set-sub">
                <div><h3><?php echo $S('chains'); ?></h3></div>
                <button type="button" class="btn btn-primary" id="apAdd"><?php echo $C('add'); ?></button>
            </div>
            <table class="po-set-table">
                <thead><tr>
                    <th><?php echo $S('col_chain'); ?></th><th><?php echo $S('col_when'); ?></th><th><?php echo $S('col_steps'); ?></th>
                    <th><?php echo $S('status_order'); ?></th><th><?php echo $S('status_state'); ?></th><th><?php echo $S('col_actions'); ?></th>
                </tr></thead>
                <tbody id="apBody"></tbody>
            </table>
        </div>
        <?php endif; ?>

        <?php if (settingsTabVisible($visibleTabs, 'categories')): ?>
        <div <?php echo $panel('categories'); ?> data-capability="<?php echo capKey(Cap::PURCHASE_ORDERS_CATEGORIES); ?>">
            <div class="section-header">
                <div><h2><?php echo $S('tab_categories'); ?></h2><p class="po-set-intro"><?php echo $S('categories_intro'); ?></p></div>
                <button type="button" class="btn btn-primary" id="caAdd"><?php echo $C('add'); ?></button>
            </div>
            <table class="po-set-table">
                <thead><tr>
                    <th><?php echo $S('category_name'); ?></th><th><?php echo $S('status_order'); ?></th><th><?php echo $S('col_in_use'); ?></th>
                    <th><?php echo $S('status_state'); ?></th><th><?php echo $S('col_actions'); ?></th>
                </tr></thead>
                <tbody id="caBody"></tbody>
            </table>
        </div>
        <?php endif; ?>

        <?php if (settingsTabVisible($visibleTabs, 'org-roles')): /* #603: what another organisation does on a PO */ ?>
        <div <?php echo $panel('org-roles'); ?> data-capability="<?php echo capKey(Cap::PURCHASE_ORDERS_ORG_ROLES); ?>">
            <div class="section-header">
                <div><h2><?php echo $S('tab_org_roles'); ?></h2><p class="po-set-intro"><?php echo $S('org_roles_intro'); ?></p></div>
                <button type="button" class="btn btn-primary" id="orAdd"><?php echo $C('add'); ?></button>
            </div>
            <table class="po-set-table">
                <thead><tr>
                    <th><?php echo $S('org_role_name'); ?></th><th><?php echo $S('status_order'); ?></th><th><?php echo $S('col_in_use'); ?></th>
                    <th><?php echo $S('status_state'); ?></th><th><?php echo $S('col_actions'); ?></th>
                </tr></thead>
                <tbody id="orBody"></tbody>
            </table>
        </div>
        <?php endif; ?>

        <?php if (settingsTabVisible($visibleTabs, 'tax')): /* 7.0.0 stage 3 */ ?>
        <div <?php echo $panel('tax'); ?> data-capability="<?php echo capKey(Cap::PURCHASE_ORDERS_TAX); ?>">
            <div class="section-header"><div><h2><?php echo $S('tab_tax'); ?></h2><p class="po-set-intro"><?php echo $S('tax_intro'); ?></p></div></div>
            <div id="txNotReady" class="po-hint warn" hidden><?php echo $S('tax_not_ready'); ?></div>
            <?php
            $row($S('amounts_entered'), $S('amounts_entered_desc'),
                '<select id="txEntered"><option value="net">' . $S('amounts_net') . '</option><option value="gross">' . $S('amounts_gross') . '</option></select>'
                . '<div class="dflt">' . $S('default_is', ['v' => t('purchase-orders.settings.amounts_net')]) . '</div>', 'txEntered');
            ?>
            <div class="set-actions"><button type="button" class="btn btn-primary" id="txSaveSettings"><?php echo $C('save'); ?></button></div>
            <div class="section-header po-set-sub">
                <div><h3><?php echo $S('tab_tax'); ?></h3></div>
                <button type="button" class="btn btn-primary" id="txAdd"><?php echo $C('add'); ?></button>
            </div>
            <table class="po-set-table">
                <thead><tr>
                    <th><?php echo $S('tax_name'); ?></th><th class="num"><?php echo $S('tax_percent'); ?></th><th><?php echo $S('status_order'); ?></th>
                    <th><?php echo $S('col_in_use'); ?></th><th><?php echo $S('status_state'); ?></th><th><?php echo $S('col_actions'); ?></th>
                </tr></thead>
                <tbody id="txBody"></tbody>
            </table>
        </div>
        <?php endif; ?>

        <?php if (settingsTabVisible($visibleTabs, 'budgets')): /* 7.0.0 stage 3 (#533) */ ?>
        <div <?php echo $panel('budgets'); ?> data-capability="<?php echo capKey(Cap::PURCHASE_ORDERS_BUDGET_SETTINGS); ?>">
            <div class="section-header"><div><h2><?php echo $S('tab_budgets'); ?></h2><p class="po-set-intro"><?php echo $S('budgets_intro'); ?></p></div></div>
            <div id="bdNotReady" class="po-hint warn" hidden><?php echo $S('budgets_not_ready'); ?></div>
            <?php
            $months = ['january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december'];
            $monthOpts = '';
            foreach ($months as $i => $m) $monthOpts .= '<option value="' . ($i + 1) . '">' . htmlspecialchars(t('common.calendar.months.' . $m)) . '</option>';
            $dayOpts = '';
            for ($d = 1; $d <= 31; $d++) $dayOpts .= '<option value="' . $d . '">' . $d . '</option>';
            $row($S('bd_year_start'), $S('bd_year_start_desc'),
                '<div class="po-set-pair"><select id="bdDay" aria-label="' . $S('bd_day') . '">' . $dayOpts . '</select>'
                . '<select id="bdMonth" aria-label="' . $S('bd_month') . '">' . $monthOpts . '</select></div>'
                . '<div class="dflt">' . $S('default_is', ['v' => '1 ' . t('common.calendar.months.january')]) . '</div>');
            $row($S('bd_over'), $S('bd_over_desc'),
                '<select id="bdOver"><option value="warn">' . $S('bd_over_warn') . '</option><option value="block">' . $S('bd_over_block') . '</option></select>'
                . '<div class="dflt">' . $S('default_is', ['v' => t('purchase-orders.settings.bd_over_warn')]) . '</div>', 'bdOver');
            $row($S('bd_commit'), $S('bd_commit_desc'),
                '<select id="bdCommit"><option value="approved">' . $S('bd_commit_approved') . '</option><option value="ordered">' . $S('bd_commit_ordered') . '</option></select>'
                . '<div class="dflt">' . $S('default_is', ['v' => t('purchase-orders.settings.bd_commit_approved')]) . '</div>', 'bdCommit');
            $row($S('bd_counts'), $S('bd_counts_desc'),
                '<select id="bdCounts"><option value="net">' . $S('amounts_net') . '</option><option value="gross">' . $S('amounts_gross') . '</option></select>'
                . '<div class="dflt">' . $S('default_is', ['v' => t('purchase-orders.settings.amounts_net')]) . '</div>', 'bdCounts');
            ?>
            <div class="set-actions"><button type="button" class="btn btn-primary" id="bdSave"><?php echo $C('save'); ?></button></div>

            <div class="section-header po-set-sub"><div><h3><?php echo $S('bn_title'); ?></h3><p class="po-set-intro"><?php echo $S('bn_intro'); ?></p></div></div>
            <?php
            // The same numbering editor as the Numbering tab (purchase-orders-settings.js,
            // numberingEditor()) with ids bn*; no Direction part - budgets have none.
            $row($S('format'), $S('bn_format_desc'),
                '<div class="po-pn-parts" id="bnParts"></div>'
                . '<div class="po-pn-add"><button type="button" class="btn btn-secondary" data-pn-add="text">' . $S('part_text') . '</button>'
                . '<select id="bnAddList" aria-label="' . $S('add_list') . '"></select>'
                . '<button type="button" class="btn btn-secondary" data-pn-add="year">' . $S('part_year') . '</button>'
                . '<button type="button" class="btn btn-secondary" data-pn-add="seq">' . $S('part_seq') . '</button></div>');
            $row($S('separator'), $S('separator_desc'), '<select id="bnSeparator"></select>', 'bnSeparator');
            $row($S('scope'), $S('scope_desc'), '<div id="bnScope" class="po-pn-scope"></div>');
            $row($S('reset'), $S('reset_desc'), '<select id="bnReset"><option value="yearly">' . $S('reset_yearly') . '</option><option value="never">' . $S('reset_never') . '</option></select>', 'bnReset');
            $row($S('year'), $S('year_desc'), '<select id="bnYear"><option value="start">' . $S('bn_year_budget') . '</option><option value="issued">' . $S('year_issued') . '</option></select>', 'bnYear');
            $row($S('example'), '<span id="bnIssued"></span>', '<code class="po-pn-example" id="bnExample"></code>');
            ?>
            <div class="set-actions"><button type="button" class="btn btn-primary" id="bnSave"><?php echo $C('save'); ?></button></div>
            <div class="section-header po-set-sub">
                <div><h3><?php echo $S('lists'); ?></h3><p class="po-set-intro"><?php echo $S('bn_lists_desc'); ?></p></div>
                <button type="button" class="btn btn-primary" id="bnListAdd"><?php echo $C('add'); ?></button>
            </div>
            <div id="bnLists"></div>
        </div>
        <?php endif; ?>

        <?php if (settingsTabVisible($visibleTabs, 'ai')): /* 7.0.0 stage 4: the PO assistant */ ?>
        <div <?php echo $panel('ai'); ?> data-capability="<?php echo capKey(Cap::PURCHASE_ORDERS_AI); ?>">
            <div class="section-header"><div><h2><?php echo $S('tab_ai'); ?></h2><p class="po-set-intro"><?php echo $S('ai_intro'); ?></p></div></div>
            <?php renderAiSettingsPanel('purchase_orders_ai'); ?>
            <div class="section-header po-set-sub"><div><h3><?php echo $S('ai_assistant'); ?></h3></div></div>
            <?php
            // Ed, 19 Dec 2026: reading a supplier's document is a setting, OFF - sending one to an AI provider is a disclosure.
            $row($S('ai_documents'), $S('ai_documents_desc'),
                '<label class="toggle-label"><span class="toggle-switch"><input type="checkbox" id="aiDocs" aria-label="' . $S('ai_documents') . '"><span class="toggle-slider"></span></span></label>'
                . '<div class="dflt">' . $S('default_is', ['v' => t('purchase-orders.settings.off')]) . '</div>');
            $row($S('ai_memory'), $S('ai_memory_desc'),
                '<select id="aiMemory"><option value="person">' . $S('ai_memory_person') . '</option><option value="po">' . $S('ai_memory_po') . '</option></select>'
                . '<div class="dflt">' . $S('default_is', ['v' => t('purchase-orders.settings.ai_memory_person')]) . '</div>', 'aiMemory');
            ?>
            <div class="set-actions"><button type="button" class="btn btn-primary" id="aiSave"><?php echo $C('save'); ?></button></div>
        </div>
        <?php endif; ?>
    </div>

    <!-- An approval chain (7.0.0 stage 2) - drawn by approvalChainDialog() -->
    <div class="modal" id="poChainModal" aria-hidden="true">
        <div class="modal-content po-set-modal po-chain-modal">
            <div class="modal-header" id="cmTitle"></div>
            <div class="modal-body">
                <input type="hidden" id="cmId">
                <div class="form-group"><label for="cmName"><?php echo $S('chain_name'); ?></label><input type="text" id="cmName" maxlength="100" placeholder="<?php echo $S('chain_name_ph'); ?>"></div>
                <label class="po-set-check"><input type="checkbox" id="cmActive" checked> <?php echo $S('chain_active'); ?></label>
                <div class="form-group"><label><?php echo $S('chain_when'); ?></label><div id="cmWhen"></div><p class="po-set-hint"><?php echo $S('chain_when_hint'); ?></p></div>
                <div class="form-group"><label><?php echo $S('steps'); ?></label><div id="cmSteps"></div>
                    <button type="button" class="btn btn-secondary" id="cmAddStep"><?php echo $S('add_step'); ?></button></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-po-close="poChainModal"><?php echo $C('cancel'); ?></button>
                <button type="button" class="btn btn-primary" id="cmSave"><?php echo $C('save'); ?></button>
            </div>
        </div>
    </div>

    <!-- A category -->
    <div class="modal" id="poCategoryModal" aria-hidden="true">
        <div class="modal-content po-set-modal">
            <div class="modal-header" id="kmTitle"></div>
            <div class="modal-body">
                <input type="hidden" id="kmId">
                <div class="form-group"><label for="kmName"><?php echo $S('category_name'); ?></label><input type="text" id="kmName" maxlength="80"></div>
                <label class="po-set-check"><input type="checkbox" id="kmActive" checked> <?php echo $S('category_active'); ?></label>
                <p class="po-set-hint"><?php echo $S('category_active_hint'); ?></p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-po-close="poCategoryModal"><?php echo $C('cancel'); ?></button>
                <button type="button" class="btn btn-primary" id="kmSave"><?php echo $C('save'); ?></button>
            </div>
        </div>
    </div>

    <!-- An organisation role (#603) -->
    <div class="modal" id="poOrgRoleModal" aria-hidden="true">
        <div class="modal-content po-set-modal">
            <div class="modal-header" id="omTitle"></div>
            <div class="modal-body">
                <input type="hidden" id="omId">
                <div class="form-group"><label for="omName"><?php echo $S('org_role_name'); ?></label><input type="text" id="omName" maxlength="60"></div>
                <label class="po-set-check"><input type="checkbox" id="omActive" checked> <?php echo $S('category_active'); ?></label>
                <p class="po-set-hint"><?php echo $S('org_role_active_hint'); ?></p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-po-close="poOrgRoleModal"><?php echo $C('cancel'); ?></button>
                <button type="button" class="btn btn-primary" id="omSave"><?php echo $C('save'); ?></button>
            </div>
        </div>
    </div>

    <!-- A tax rate (7.0.0 stage 3) -->
    <div class="modal" id="poTaxModal" aria-hidden="true">
        <div class="modal-content po-set-modal">
            <div class="modal-header" id="xmTitle"></div>
            <div class="modal-body">
                <input type="hidden" id="xmId">
                <div class="form-group"><label for="xmName"><?php echo $S('tax_name'); ?></label><input type="text" id="xmName" maxlength="80" placeholder="<?php echo $S('tax_name_ph'); ?>"></div>
                <div class="form-group"><label for="xmPercent"><?php echo $S('tax_percent'); ?></label><input type="number" id="xmPercent" min="0" max="100" step="0.001"></div>
                <label class="po-set-check"><input type="checkbox" id="xmDefault"> <?php echo $S('tax_default'); ?></label>
                <p class="po-set-hint"><?php echo $S('tax_default_hint'); ?></p>
                <div class="form-group" id="xmCompaniesBox" hidden><label><?php echo $S('tax_companies'); ?></label><div id="xmCompanies" class="po-set-checks"></div><p class="po-set-hint"><?php echo $S('tax_companies_hint'); ?></p></div>
                <label class="po-set-check"><input type="checkbox" id="xmActive" checked> <?php echo $S('tax_active'); ?></label>
                <p class="po-set-hint"><?php echo $S('tax_active_hint'); ?></p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-po-close="poTaxModal"><?php echo $C('cancel'); ?></button>
                <button type="button" class="btn btn-primary" id="xmSave"><?php echo $C('save'); ?></button>
            </div>
        </div>
    </div>

    <!-- A status -->
    <div class="modal" id="poStatusModal" aria-hidden="true">
        <div class="modal-content po-set-modal">
            <div class="modal-header" id="smTitle"></div>
            <div class="modal-body">
                <input type="hidden" id="smId">
                <div class="form-group"><label for="smName"><?php echo $S('status_name'); ?></label><input type="text" id="smName" maxlength="60"></div>
                <div class="form-group"><label for="smStage"><?php echo $S('status_stage'); ?></label><select id="smStage"></select><p class="po-set-hint"><?php echo $S('status_stage_hint'); ?></p></div>
                <div class="form-group"><label for="smColour"><?php echo $S('status_colour'); ?></label><input type="color" id="smColour" class="po-set-colour"></div>
                <label class="po-set-check" id="smDefaultRow"><input type="checkbox" id="smDefault"> <?php echo $S('status_default'); ?></label>
                <label class="po-set-check"><input type="checkbox" id="smActive"> <?php echo $S('status_active'); ?></label>
                <p class="po-set-hint"><?php echo $S('status_active_hint'); ?></p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-po-close="poStatusModal"><?php echo $C('cancel'); ?></button>
                <button type="button" class="btn btn-primary" id="smSave"><?php echo $C('save'); ?></button>
            </div>
        </div>
    </div>

    <!-- Numbering: a list -->
    <div class="modal" id="poListModal" aria-hidden="true">
        <div class="modal-content po-set-modal">
            <div class="modal-header" id="lmTitle"></div>
            <div class="modal-body">
                <input type="hidden" id="lmId">
                <div class="form-group"><label for="lmName"><?php echo $S('list_name'); ?></label><input type="text" id="lmName" maxlength="60" placeholder="<?php echo $S('list_name_ph'); ?>"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary po-set-left" id="lmDelete" hidden><?php echo $C('delete'); ?></button>
                <button type="button" class="btn btn-secondary" data-po-close="poListModal"><?php echo $C('cancel'); ?></button>
                <button type="button" class="btn btn-primary" id="lmSave"><?php echo $C('save'); ?></button>
            </div>
        </div>
    </div>

    <!-- Numbering: a list's value -->
    <div class="modal" id="poValueModal" aria-hidden="true">
        <div class="modal-content po-set-modal">
            <div class="modal-header" id="vmTitle"></div>
            <div class="modal-body">
                <input type="hidden" id="vmId"><input type="hidden" id="vmList">
                <div class="form-group"><label for="vmCode"><?php echo $S('value_code'); ?></label><input type="text" id="vmCode" maxlength="20" placeholder="<?php echo $S('value_code_ph'); ?>"><p class="po-set-hint"><?php echo $S('value_code_desc'); ?></p></div>
                <div class="form-group"><label for="vmLabel"><?php echo $S('value_label'); ?></label><input type="text" id="vmLabel" maxlength="100" placeholder="<?php echo $S('value_label_ph'); ?>"></div>
                <label class="po-set-check"><input type="checkbox" id="vmActive" checked> <?php echo $S('value_active'); ?></label>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary po-set-left" id="vmDelete" hidden><?php echo $C('delete'); ?></button>
                <button type="button" class="btn btn-secondary" data-po-close="poValueModal"><?php echo $C('cancel'); ?></button>
                <button type="button" class="btn btn-primary" id="vmSave"><?php echo $C('save'); ?></button>
            </div>
        </div>
    </div>

    <script src="../../assets/js/ai-settings.js?v=6"></script>
    <script src="../../assets/js/purchase-orders-settings.js?v=18"></script>
    <script src="../../assets/js/mobile.js?v=100"></script>
</body>
</html>
