<?php
/**
 * Domains — one domain (#154): everything known about it, what is wrong with
 * it and how to fix it, what it looks like to the outside world, and every
 * change ever made to it. Behaviour in assets/js/domains-view.js.
 *
 * ⚠️ Reads ONLY ?id= — the value entityLink('domain', …) produces, so the
 * notification bell, search, the recent trail and alert e-mails all land here.
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/i18n.php';
require_once '../includes/theme.php';
require_once '../includes/timezone.php';
require_once '../includes/money.php';
require_once '../includes/tenancy.php';
I18n::initFromSession();
Tz::init();

requireModuleAccess('domains');

$domainId = (int)($_GET['id'] ?? 0);
$conn = connectToDatabase();
$exists = false;
if ($domainId > 0) {
    $st = $conn->prepare("SELECT id FROM domains WHERE id = ?");
    $st->execute([$domainId]);
    $exists = (bool)$st->fetchColumn() && analystCanAccessDomain($conn, (int)$_SESSION['analyst_id'], $domainId);
}
if ($exists) {
    require_once '../includes/recent_trail.php';
    entityVisit('domain', $domainId, $conn);
}

$current_page = 'register';
$path_prefix = '../';
$translationNamespaces = ['common', 'domains'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo BASE_URL; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('domains')); ?></title>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <?php echo Money::scriptTag(); ?>
    <script src="../assets/js/money.js?v=1"></script>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../assets/css/domains.css?v=12">
    <link rel="stylesheet" href="../assets/css/mobile.css?v=222">
</head>
<body data-mobile-module="domains" data-mobile-page="domains-view">
    <?php include 'includes/header.php'; ?>

    <div class="dom-shell">
    <div class="dom-shell-pad">
        <div class="dom-back-row" style="margin-bottom:10px"><a href="./" id="domBack" class="dom-sub" style="text-decoration:none">← <?php echo htmlspecialchars(t('domains.page.back')); ?></a></div>

        <?php if (!$exists): ?>
            <div class="dom-card"><div class="dom-empty"><h3><?php echo htmlspecialchars(t('domains.page.not_found')); ?></h3></div></div>
        <?php else: ?>
        <div class="dom-card dom-hero" id="hero"><div class="dom-sub"><?php echo htmlspecialchars(t('common.loading')); ?></div></div>

        <div class="dom-actions">
            <button type="button" class="dom-btn" id="btnRefresh" title="<?php echo htmlspecialchars(t('domains.page.refresh_title')); ?>">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg>
                <?php echo htmlspecialchars(t('domains.page.refresh')); ?>
            </button>
            <button type="button" class="dom-btn" id="btnCheck" title="<?php echo htmlspecialchars(t('domains.page.check_title')); ?>">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><polyline points="9 12 11 14 15 10"/></svg>
                <?php echo htmlspecialchars(t('domains.page.check')); ?>
            </button>
            <button type="button" class="dom-btn primary" id="btnEdit"><?php echo htmlspecialchars(t('common.edit')); ?></button>
            <button type="button" class="dom-btn" id="btnMove" title="<?php echo htmlspecialchars(t('domains.move.title')); ?>" hidden><?php echo htmlspecialchars(t('domains.move.button')); ?></button>
            <span style="flex:1"></span>
            <button type="button" class="dom-btn danger" id="btnDelete"><?php echo htmlspecialchars(t('common.delete')); ?></button>
        </div>

        <div class="tabs" id="domTabs">
            <button type="button" class="tab active" data-tab="overview"><?php echo htmlspecialchars(t('domains.tab.overview')); ?></button>
            <button type="button" class="tab" data-tab="security"><?php echo htmlspecialchars(t('domains.tab.security')); ?> <span id="secBadge"></span></button>
            <button type="button" class="tab" data-tab="certs"><?php echo htmlspecialchars(t('domains.tab.certificates')); ?> <span id="certBadge"></span></button>
            <button type="button" class="tab" data-tab="lookalikes"><?php echo htmlspecialchars(t('domains.tab.lookalikes')); ?> <span id="laBadge"></span></button>
            <button type="button" class="tab" data-tab="history"><?php echo htmlspecialchars(t('domains.tab.history')); ?></button>
            <button type="button" class="tab" data-tab="documents"><?php echo htmlspecialchars(t('domains.tab.documents')); ?></button>
            <button type="button" class="tab" data-tab="connections"><?php echo htmlspecialchars(t('domains.tab.connections')); ?> <span id="connBadge"></span></button>
        </div>

        <div class="tab-content active" id="tab-overview" style="padding:0;background:none;box-shadow:none"><div class="dom-grid" id="overview"></div></div>
        <div class="tab-content" id="tab-security"><div id="security"></div></div>
        <div class="tab-content" id="tab-certs"><div id="certs"></div></div>
        <div class="tab-content" id="tab-lookalikes"><div id="lookalikes"></div></div>
        <div class="tab-content" id="tab-history"><div id="history" class="dom-timeline"></div></div>
        <div class="tab-content" id="tab-connections" style="padding:0;background:none;box-shadow:none"><div id="connections"><div class="dom-sub"><?php echo htmlspecialchars(t('common.loading')); ?></div></div></div>
        <div class="tab-content" id="tab-documents">
            <?php require_once '../includes/documents_panel.php'; renderDocumentsPanel('domain', $domainId, '../'); ?>
        </div>
        <?php endif; ?>
    </div>
    </div>

    <?php if ($exists): ?>
    <!-- Edit -->
    <div class="modal" id="mEdit">
        <div class="modal-content" style="max-width:860px">
            <div class="modal-header"><?php echo htmlspecialchars(t('domains.edit.title')); ?></div>
            <div class="modal-body">
                <div class="dom-form-grid" id="editForm">
                    <div class="dom-section-title"><?php echo htmlspecialchars(t('domains.edit.s_basics')); ?></div>
                    <div class="form-group"><label for="eName"><?php echo htmlspecialchars(t('domains.field.domain_name')); ?></label><input type="text" id="eName" data-f="domain_name"></div>
                    <div class="form-group"><label for="eScope"><?php echo htmlspecialchars(t('domains.field.scope')); ?></label><select id="eScope" data-f="scope"></select><div class="dom-hint" id="eScopeHint" hidden><?php echo htmlspecialchars(t('domains.field.scope_hint')); ?></div></div>
                    <div class="form-group" id="ePurposeGroup"><label for="ePurpose"><?php echo htmlspecialchars(t('domains.field.purpose')); ?></label><select id="ePurpose" data-f="purpose"></select><div class="dom-hint" id="ePurposeHint"></div></div>
                    <div class="form-group"><label for="eStatus"><?php echo htmlspecialchars(t('domains.field.status')); ?></label><select id="eStatus" data-f="status_id"></select></div>
                    <div class="form-group"><label for="eOwner"><?php echo htmlspecialchars(t('domains.field.owner')); ?></label><select id="eOwner" data-f="owner_analyst_id"></select></div>
                    <div class="form-group full"><label for="eTags"><?php echo htmlspecialchars(t('domains.field.tags')); ?></label><input type="text" id="eTags" data-f="tags" placeholder="<?php echo htmlspecialchars(t('domains.field.tags_hint')); ?>"></div>

                    <div class="form-group full" id="eParentGroup" hidden><label for="eParent"><?php echo htmlspecialchars(t('domains.field.parent')); ?></label><select id="eParent" data-f="parent_domain_id"></select><div class="dom-hint"><?php echo htmlspecialchars(t('domains.field.parent_hint')); ?></div></div>

                    <div class="dom-section-title"><?php echo htmlspecialchars(t('domains.edit.s_registration')); ?></div>
                    <div class="form-group reg-only"><label for="eRegistrar"><?php echo htmlspecialchars(t('domains.field.registrar')); ?></label><select id="eRegistrar" data-f="registrar_supplier_id"></select><div class="dom-hint"><?php echo htmlspecialchars(t('domains.edit.registrar_hint')); ?></div></div>
                    <div class="form-group reg-only"><label for="eAccount"><?php echo htmlspecialchars(t('domains.field.registrar_account')); ?></label><select id="eAccount" data-f="registrar_account_id"></select></div>
                    <div class="form-group reg-only"><label for="eRegName"><?php echo htmlspecialchars(t('domains.field.registrar_name')); ?></label><input type="text" id="eRegName" data-f="registrar_name"></div>
                    <div class="form-group reg-only"><label for="eRenewal"><?php echo htmlspecialchars(t('domains.field.renewal_mode')); ?></label><select id="eRenewal" data-f="renewal_mode"></select></div>
                    <div class="form-group reg-only"><label for="eReg"><?php echo htmlspecialchars(t('domains.field.registration_date')); ?></label><input type="date" id="eReg" data-f="registration_date"></div>
                    <div class="form-group reg-only"><label for="eExp"><?php echo htmlspecialchars(t('domains.field.expiry_date')); ?></label><input type="date" id="eExp" data-f="expiry_date"></div>
                    <div class="form-group reg-only"><label for="eRenewed"><?php echo htmlspecialchars(t('domains.field.last_renewed_date')); ?></label><input type="date" id="eRenewed" data-f="last_renewed_date"></div>
                    <?php /* GH #551: the registrar's own expiry, when it differs from the registry's. */ ?>
                    <div class="form-group reg-only full"><label for="eRegistrarExp"><?php echo htmlspecialchars(t('domains.field.registrar_expiry_date')); ?></label><input type="date" id="eRegistrarExp" data-f="registrar_expiry_date"><div class="dom-hint"><?php echo htmlspecialchars(t('domains.field.registrar_expiry_hint')); ?></div></div>
                    <div class="form-group reg-only"><label for="eRegistrant"><?php echo htmlspecialchars(t('domains.field.registrant_name')); ?></label><input type="text" id="eRegistrant" data-f="registrant_name"></div>
                    <div class="form-group reg-only"><label for="eTLock"><?php echo htmlspecialchars(t('domains.field.transfer_lock')); ?></label><select id="eTLock" data-f="transfer_lock" data-tri="1"></select></div>
                    <div class="form-group"><label for="eTech"><?php echo htmlspecialchars(t('domains.field.tech_contact')); ?></label><select id="eTech"></select><div class="dom-hint"><?php echo htmlspecialchars(t('domains.field.tech_contact_hint')); ?></div></div>
                    <div class="form-group"><label for="eCustomer"><?php echo htmlspecialchars(t('domains.field.customer')); ?></label>
                        <div class="dom-person">
                            <input type="text" id="eCustomer" autocomplete="off" placeholder="<?php echo htmlspecialchars(t('domains.field.customer_ph')); ?>">
                            <input type="hidden" id="eCustomerId">
                            <button type="button" class="dom-person-clear" id="eCustomerClear" title="<?php echo htmlspecialchars(t('domains.field.customer_clear')); ?>" aria-label="<?php echo htmlspecialchars(t('domains.field.customer_clear')); ?>" hidden>&times;</button>
                            <ul class="dom-person-results" id="eCustomerResults" role="listbox" hidden></ul>
                        </div>
                        <div class="dom-hint"><?php echo htmlspecialchars(t('domains.field.customer_hint')); ?></div>
                    </div>

                    <div class="dom-section-title"><?php echo htmlspecialchars(t('domains.edit.s_dns')); ?></div>
                    <div class="form-group"><label for="eNs"><?php echo htmlspecialchars(t('domains.field.nameservers')); ?></label><textarea id="eNs" data-f="nameservers" rows="3"></textarea></div>
                    <div class="form-group"><label for="eSsl"><?php echo htmlspecialchars(t('domains.field.ssl_hosts')); ?></label><textarea id="eSsl" data-f="ssl_hosts" rows="3"></textarea><div class="dom-hint"><?php echo htmlspecialchars(t('domains.field.ssl_hosts_hint')); ?></div></div>
                    <div class="form-group"><label for="eDns"><?php echo htmlspecialchars(t('domains.field.dns_provider')); ?></label><input type="text" id="eDns" data-f="dns_provider"></div>
                    <div class="form-group"><label for="eHost"><?php echo htmlspecialchars(t('domains.field.hosting_provider')); ?></label><input type="text" id="eHost" data-f="hosting_provider"></div>
                    <div class="form-group full"><label for="eDkim"><?php echo htmlspecialchars(t('domains.field.dkim_selectors')); ?></label><input type="text" id="eDkim" data-f="dkim_selectors"><div class="dom-hint"><?php echo htmlspecialchars(t('domains.field.dkim_selectors_hint')); ?></div></div>

                    <div class="dom-section-title"><?php echo htmlspecialchars(t('domains.edit.s_money')); ?></div>
                    <div class="form-group"><label for="eCost"><?php echo htmlspecialchars(t('domains.field.cost')); ?></label><input type="number" step="0.01" min="0" id="eCost" data-f="cost"></div>
                    <div class="form-group"><label for="eCur"><?php echo htmlspecialchars(t('domains.field.currency')); ?></label><select id="eCur" data-f="currency"></select></div>
                    <div class="form-group"><label for="eYears"><?php echo htmlspecialchars(t('domains.field.billing_years')); ?></label><input type="number" min="1" max="10" id="eYears" data-f="billing_years"></div>
                    <div class="form-group"><label for="eCc"><?php echo htmlspecialchars(t('domains.field.cost_centre')); ?></label><select id="eCc" data-f="cost_centre_id"></select><div class="dom-sub" id="eCcOld" hidden></div></div>
                    <div class="form-group full"><label for="eContract"><?php echo htmlspecialchars(t('domains.field.contract')); ?></label><select id="eContract" data-f="contract_id"></select></div>

                    <div class="dom-section-title"><?php echo htmlspecialchars(t('domains.edit.s_other')); ?></div>
                    <div class="form-group full"><label for="eNotes"><?php echo htmlspecialchars(t('domains.field.notes')); ?></label><textarea id="eNotes" data-f="notes" rows="3"></textarea></div>
                    <div class="form-group full">
                        <label class="toggle-label"><span class="toggle-switch"><input type="checkbox" id="eMon" data-f="monitoring_enabled" data-bool="1"><span class="toggle-slider"></span></span>
                        <?php echo htmlspecialchars(t('domains.edit.monitoring')); ?></label>
                        <div class="dom-hint"><?php echo htmlspecialchars(t('domains.edit.monitoring_hint')); ?></div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close="mEdit"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                <button type="button" class="btn btn-primary" id="eSave"><?php echo htmlspecialchars(t('common.save')); ?></button>
            </div>
        </div>
    </div>

    <!-- GH #551: accept a security finding on purpose -->
    <div class="modal" id="mAccept">
        <div class="modal-content" style="max-width:560px">
            <div class="modal-header"><?php echo htmlspecialchars(t('domains.accept.title')); ?></div>
            <div class="modal-body">
                <p style="margin-top:0;font-size:var(--font-size-md, 13px);color:var(--text-muted, #555)"><?php echo htmlspecialchars(t('domains.accept.intro')); ?></p>
                <input type="hidden" id="accKey"><input type="hidden" id="accMatch">
                <div class="form-group"><label for="accReason"><?php echo htmlspecialchars(t('domains.accept.reason')); ?></label><textarea id="accReason" rows="3"></textarea></div>
                <div class="form-group"><label for="accReview"><?php echo htmlspecialchars(t('domains.accept.review')); ?></label><input type="date" id="accReview"><div class="dom-hint"><?php echo htmlspecialchars(t('domains.accept.review_hint')); ?></div></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close="mAccept"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                <button type="button" class="btn btn-primary" id="accSave"><?php echo htmlspecialchars(t('domains.accept.button')); ?></button>
            </div>
        </div>
    </div>

    <!-- Auth code -->
    <div class="modal" id="mCode">
        <div class="modal-content" style="max-width:480px">
            <div class="modal-header"><?php echo htmlspecialchars(t('domains.code.title')); ?></div>
            <div class="modal-body">
                <p class="dom-hint" style="font-size:var(--font-size-md, 13px)"><?php echo htmlspecialchars(t('domains.code.intro')); ?></p>
                <div class="form-group"><label for="cCode"><?php echo htmlspecialchars(t('domains.field.auth_code')); ?></label><input type="text" id="cCode" autocomplete="off" spellcheck="false"></div>
                <div class="dom-hint"><?php echo htmlspecialchars(t('domains.code.blank_clears')); ?></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close="mCode"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                <button type="button" class="btn btn-primary" id="cSave"><?php echo htmlspecialchars(t('common.save')); ?></button>
            </div>
        </div>
    </div>
    <!-- GH #635: link a record to this domain (Connections). A dialog, not a list under the card's
         search box: the card clips anything that hangs below it (.dom-card is overflow: hidden). -->
    <div class="modal" id="mLink">
        <div class="modal-content" style="max-width:560px">
            <div class="modal-header" id="lkTitle"></div>
            <div class="modal-body">
                <p class="dom-hint" style="font-size:var(--font-size-md, 13px)" id="lkHint"></p>
                <div class="form-group"><input type="text" id="lkSearch" autocomplete="off" placeholder="<?php echo htmlspecialchars(t('domains.links.search_ph')); ?>"></div>
                <ul class="dom-link-results" id="lkResults" role="listbox"></ul>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close="mLink"><?php echo htmlspecialchars(t('common.close')); ?></button>
            </div>
        </div>
    </div>
    <!-- GH #384: move to another company - DomainsService::moveToCompany() holds the rules -->
    <div class="modal" id="mMove">
        <div class="modal-content" style="max-width:520px">
            <div class="modal-header"><?php echo htmlspecialchars(t('domains.move.title')); ?></div>
            <div class="modal-body">
                <p class="dom-hint" style="font-size:var(--font-size-md, 13px)" id="mvIntro"></p>
                <div class="form-group"><label for="mvCompany"><?php echo htmlspecialchars(t('domains.move.company')); ?></label><select id="mvCompany"></select></div>
                <div class="dom-hint" id="mvWith"></div>
                <div class="dom-hint"><?php echo htmlspecialchars(t('domains.move.cleared')); ?></div>
                <div class="dom-hint"><?php echo htmlspecialchars(t('domains.move.refused')); ?></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close="mMove"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                <button type="button" class="btn btn-primary" id="mvSave"><?php echo htmlspecialchars(t('domains.move.button')); ?></button>
            </div>
        </div>
    </div>
    <!-- A certificate recorded by hand -->
    <div class="modal" id="mCert">
        <div class="modal-content" style="max-width:620px">
            <div class="modal-header" id="mcTitle"></div>
            <div class="modal-body">
                <div class="dom-form-grid">
                    <div class="form-group full"><label for="mcPurpose"><?php echo htmlspecialchars(t('domains.cert.m_purpose')); ?></label><input type="text" id="mcPurpose" maxlength="255" placeholder="<?php echo htmlspecialchars(t('domains.cert.m_purpose_ph')); ?>"></div>
                    <div class="form-group"><label for="mcType"><?php echo htmlspecialchars(t('domains.cert.m_type')); ?></label><select id="mcType"></select></div>
                    <div class="form-group"><label for="mcExpiry"><?php echo htmlspecialchars(t('domains.cert.m_expiry')); ?></label><input type="date" id="mcExpiry"></div>
                    <div class="form-group"><label for="mcSupplier"><?php echo htmlspecialchars(t('domains.cert.m_provider')); ?></label><select id="mcSupplier"></select></div>
                    <div class="form-group" id="mcProviderGroup"><label for="mcProvider"><?php echo htmlspecialchars(t('domains.cert.m_provider_other')); ?></label><input type="text" id="mcProvider" maxlength="255" placeholder="<?php echo htmlspecialchars(t('domains.cert.m_provider_ph')); ?>"></div>
                    <div class="form-group full"><label for="mcUrl"><?php echo htmlspecialchars(t('domains.cert.m_url')); ?></label><input type="url" id="mcUrl" maxlength="500" placeholder="<?php echo htmlspecialchars(t('domains.cert.m_url_ph')); ?>"></div>
                    <div class="form-group full"><label for="mcNotes"><?php echo htmlspecialchars(t('domains.cert.m_notes')); ?></label><textarea id="mcNotes" rows="3"></textarea></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close="mCert"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                <button type="button" class="btn btn-primary" id="mcSave"><?php echo htmlspecialchars(t('common.save')); ?></button>
            </div>
        </div>
    </div>
    <!-- An HTTPS endpoint on an internal domain (GH #203 slice 2) -->
    <div class="modal" id="mEndpoint">
        <div class="modal-content" style="max-width:560px">
            <div class="modal-header" id="epTitle"></div>
            <div class="modal-body">
                <div class="dom-form-grid">
                    <div class="form-group full"><label for="epHost"><?php echo htmlspecialchars(t('domains.endpoint.host')); ?></label><input type="text" id="epHost" maxlength="253" autocomplete="off"><div class="dom-hint" id="epHostHint"></div></div>
                    <div class="form-group"><label for="epPort"><?php echo htmlspecialchars(t('domains.endpoint.port')); ?></label><select id="epPort"></select></div>
                    <div class="form-group"><label for="epWarn"><?php echo htmlspecialchars(t('domains.endpoint.warn_days')); ?></label><input type="number" id="epWarn" min="1" max="120" value="21"></div>
                    <div class="form-group full"><label for="epTrust"><?php echo htmlspecialchars(t('domains.endpoint.trust')); ?></label><select id="epTrust"></select><div class="dom-hint"><?php echo htmlspecialchars(t('domains.endpoint.trust_hint')); ?></div></div>
                    <?php /* GH #243: the optional HTTP check. */ ?>
                    <div class="form-group"><label for="epPath"><?php echo htmlspecialchars(t('domains.endpoint.http_path')); ?></label><input type="text" id="epPath" maxlength="500" placeholder="/health" autocomplete="off"></div>
                    <div class="form-group"><label for="epExpect"><?php echo htmlspecialchars(t('domains.endpoint.http_expect')); ?></label><input type="text" id="epExpect" maxlength="100" placeholder="200" autocomplete="off"></div>
                    <div class="form-group full"><div class="dom-hint"><?php echo htmlspecialchars(t('domains.endpoint.http_hint')); ?></div></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close="mEndpoint"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                <button type="button" class="btn btn-primary" id="epSave"><?php echo htmlspecialchars(t('common.save')); ?></button>
            </div>
        </div>
    </div>
    <?php /* GH #243: what a name of an internal domain should hold. */ ?>
    <div class="modal" id="mExpected">
        <div class="modal-content" style="max-width:520px">
            <div class="modal-header" id="exTitle"></div>
            <div class="modal-body">
                <div class="dom-form-grid">
                    <div class="form-group full"><label for="exHost"><?php echo htmlspecialchars(t('domains.expected.host')); ?></label><input type="text" id="exHost" maxlength="253" autocomplete="off"><div class="dom-hint" id="exHostHint"></div></div>
                    <div class="form-group full"><label for="exType"><?php echo htmlspecialchars(t('domains.expected.type')); ?></label><select id="exType"><option value="A">A</option><option value="AAAA">AAAA</option><option value="CNAME">CNAME</option><option value="NS">NS</option><option value="SOA">SOA</option></select><div class="dom-hint"><?php echo htmlspecialchars(t('domains.expected.type_hint')); ?></div></div>
                    <div class="form-group full"><label for="exValues"><?php echo htmlspecialchars(t('domains.expected.values')); ?></label><textarea id="exValues" rows="4"></textarea><div class="dom-hint"><?php echo htmlspecialchars(t('domains.expected.values_hint')); ?></div></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close="mExpected"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                <button type="button" class="btn btn-primary" id="exSave"><?php echo htmlspecialchars(t('common.save')); ?></button>
            </div>
        </div>
    </div>
    <script>window.DOMAIN_ID = <?php echo (int)$domainId; ?>;
    // The customer links to their People page (#153), for analysts who can open People.
    window.DOM_PEOPLE = <?php echo json_encode(analystCanAccessModule($conn, (int)$_SESSION['analyst_id'], 'people') ? BASE_URL . 'people/' : null); ?>;
    // Supplier and contact pages in People (#162) also need Contracts, which owns those records.
    window.DOM_PEOPLE_SUPPLIERS = <?php echo json_encode(analystCanAccessModule($conn, (int)$_SESSION['analyst_id'], 'people') && analystCanAccessModule($conn, (int)$_SESSION['analyst_id'], 'contracts')); ?>;</script>
    <script src="../assets/js/domains.js?v=5"></script>
    <script src="../assets/js/domains-view.js?v=22"></script>
    <?php endif; ?>
    <script src="../assets/js/mobile.js?v=106"></script>
</body>
</html>
